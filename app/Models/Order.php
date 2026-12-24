<?php

namespace App\Models;

use App\Services\OrderMailer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Order extends Model
{
    public const PENDING_PAYMENT = 'pending_payment';
    public const PAID = 'paid';
    public const CANCELLED = 'cancelled';
    public const NEEDS_REFUND = 'needs_refund';

    protected $casts = [
        'subtotal' => 'integer',
        'total' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'previous_references' => 'array',
        'duplicate_payment_references' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Replace an initialization whose Paystack URL was never persisted or exposed to the buyer.
     * The old provider transaction has no customer-facing link; a fresh unique reference avoids
     * Paystack's duplicate-reference rejection while keeping the same order and reservation.
     */
    public function renewPendingPaymentReference(): ?string
    {
        return DB::transaction(function () {
            $order = static::whereKey($this->id)->lockForUpdate()->first();

            if (!$order || $order->status !== self::PENDING_PAYMENT || $order->payment_url || !$order->expires_at?->isFuture()) {
                return null;
            }

            if ($order->reference !== $this->reference) {
                return null;
            }

            $previousReferences = $order->previous_references ?? [];
            $previousReferences[] = $order->reference;
            $order->previous_references = array_values(array_unique($previousReferences));
            $order->reference = 'ACL-' . strtoupper((string) Str::ulid());
            $order->save();

            return $order->reference;
        });
    }

    // Put the items of an unpaid order back on the shelf. Safe to call twice.
    public function cancelAndRestock(bool $onlyIfNoPaymentUrl = false, ?string $expectedReference = null): bool
    {
        return DB::transaction(function () use ($onlyIfNoPaymentUrl, $expectedReference) {
            $order = static::whereKey($this->id)->lockForUpdate()->with('items')->first();

            if (!$order || $order->status !== self::PENDING_PAYMENT || ($onlyIfNoPaymentUrl && $order->payment_url)
                || ($expectedReference !== null && $order->reference !== $expectedReference)) {
                return false;
            }

            $products = Product::withTrashed()
                ->whereIn('id', $order->items->pluck('product_id')->filter())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $product = $products->get($item->product_id);
                    if ($product) { $product->reserved_stock = max(0, $product->reserved_stock - $item->quantity); $product->save(); }
                }
            }

            $order->status = self::CANCELLED;
            $order->cancelled_at = now();
            $order->save();

            return true;
        });
    }

    // Cancel orders nobody paid for in time, so their stock can be bought by someone else
    public static function releaseExpired(int $limit = 100): int
    {
        $released = 0;
        $processed = 0;
        $limit = max(1, $limit);

        do {
        $orders = static::where('status', self::PENDING_PAYMENT)
            ->where('expires_at', '<', now())
            ->limit(min(100, $limit - $processed))
            ->get();
        $fetched = $orders->count();
        $orders->each(function (Order $order) use (&$released) {
                if ($order->cancelAndRestock()) {
                    $released++;
                }
            });
            $processed += $fetched;
        } while ($fetched > 0 && $processed < $limit);

        return $released;
    }

    /**
     * Apply what Paystack says about this order's payment (a transaction object from the verify
     * call or the charge.success webhook). Returns paid | needs_refund | unpaid | invalid.
     * Safe to call many times: the second call changes nothing.
     */
    public function applyPayment(array $payment): string
    {
        return DB::transaction(function () use ($payment) {
            $order = static::whereKey($this->id)->lockForUpdate()->with('items')->first();

            $paymentReference = (string) ($payment['reference'] ?? '');
            if (!in_array($paymentReference, array_merge([(string) $order->reference], $order->previous_references ?? []), true)) {
                return 'invalid';
            }

            if (($payment['status'] ?? null) !== 'success') {
                return 'unpaid';
            }

            // Never trust a payment for a different amount or currency, including when an
            // earlier reference has already paid this order.
            if ((int) ($payment['amount'] ?? 0) !== $order->total * 100
                || strtoupper((string) ($payment['currency'] ?? '')) !== $order->currency) {
                return 'invalid';
            }

            if (in_array($order->status, [self::PAID, self::NEEDS_REFUND], true)) {
                if ($order->paid_reference === null) {
                    $order->paid_reference = $paymentReference;
                    $order->save();
                    return $order->status === self::PAID ? 'paid' : 'needs_refund';
                }

                if ($order->paid_reference === $paymentReference) {
                    return $order->status === self::PAID ? 'paid' : 'needs_refund';
                }

                if (in_array($paymentReference, $order->duplicate_payment_references ?? [], true)) {
                    return 'needs_refund';
                }

                $duplicates = $order->duplicate_payment_references ?? [];
                $duplicates[] = $paymentReference;
                $order->duplicate_payment_references = array_values(array_unique($duplicates));
                $order->save();
                DB::afterCommit(fn () => OrderMailer::refundDue($order->id, 'We received a second payment for this order.'));

                Log::critical('Duplicate successful Paystack payment requires refund.', [
                    'order_id' => $order->id,
                    'order_reference' => $order->reference,
                    'paid_reference' => $order->paid_reference,
                    'duplicate_payment_reference' => $paymentReference,
                    'paystack_mode' => $order->paystack_mode,
                ]);

                return 'needs_refund';
            }

            if ($order->status === self::PENDING_PAYMENT) {
                $products = Product::withTrashed()->whereIn('id', $order->items->pluck('product_id')->filter())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $required = $order->items->groupBy('product_id')->map(fn ($items) => $items->sum('quantity'));
                foreach ($required as $productId => $quantity) {
                    $product = $products->get($productId);
                    if (!$product || $product->stock < $quantity || $product->reserved_stock < $quantity) {
                        foreach ($order->items as $heldItem) {
                            $heldProduct = $products->get($heldItem->product_id);
                            if ($heldProduct) {
                                $heldProduct->reserved_stock = max(0, $heldProduct->reserved_stock - $heldItem->quantity);
                                $heldProduct->save();
                            }
                        }
                        $order->status = self::NEEDS_REFUND;
                        $order->paid_at = now();
                        $order->paid_reference = $paymentReference;
                        $order->save();
                        DB::afterCommit(fn () => OrderMailer::refundDue($order->id, 'We could not fill your order.'));
                        return 'needs_refund';
                    }
                }
                foreach ($order->items as $item) {
                    $product = $products->get($item->product_id);
                    if ($product) { $product->stock -= $item->quantity; $product->reserved_stock -= $item->quantity; $product->save(); }
                }
            }

            if ($order->status === self::CANCELLED) {
                // The reservation ran out before the money arrived: take the stock back if it is still there
                $products = Product::withTrashed()
                    ->whereIn('id', $order->items->pluck('product_id')->filter())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $required = $order->items->groupBy('product_id')->map(fn ($items) => $items->sum('quantity'));
                foreach ($required as $productId => $quantity) {
                    $product = $productId ? $products->get($productId) : null;
                    if (!$product || ($product->stock - $product->reserved_stock) < $quantity) {
                        $order->status = self::NEEDS_REFUND;
                        $order->paid_at = now();
                        $order->paid_reference = $paymentReference;
                        $order->save();
                        DB::afterCommit(fn () => OrderMailer::refundDue($order->id, 'We could not fill your order.'));

                        return 'needs_refund';
                    }
                }

                foreach ($required as $productId => $quantity) {
                    $products[$productId]->stock -= $quantity;
                    $products[$productId]->save();
                }
            }

            $order->status = self::PAID;
            $order->paid_at = now();
            $order->paid_reference = $paymentReference;
            $order->save();

            // Only reached the first time an order becomes paid, and sent only once that is committed
            DB::afterCommit(fn () => OrderMailer::paid($order->id));

            return 'paid';
        });
    }
}
