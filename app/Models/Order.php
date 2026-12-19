<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    // Put the items of an unpaid order back on the shelf. Safe to call twice.
    public function cancelAndRestock(): bool
    {
        return DB::transaction(function () {
            $order = static::whereKey($this->id)->lockForUpdate()->with('items')->first();

            if (!$order || $order->status !== self::PENDING_PAYMENT) {
                return false;
            }

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    Product::withTrashed()->whereKey($item->product_id)->increment('stock', $item->quantity);
                }
            }

            $order->status = self::CANCELLED;
            $order->cancelled_at = now();
            $order->save();

            return true;
        });
    }

    // Cancel orders nobody paid for in time, so their stock can be bought by someone else
    public static function releaseExpired(): int
    {
        $released = 0;

        static::where('status', self::PENDING_PAYMENT)
            ->where('expires_at', '<', now())
            ->limit(100)
            ->get()
            ->each(function (Order $order) use (&$released) {
                if ($order->cancelAndRestock()) {
                    $released++;
                }
            });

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

            if (in_array($order->status, [self::PAID, self::NEEDS_REFUND], true)) {
                return $order->status === self::PAID ? 'paid' : 'needs_refund';
            }

            if (($payment['status'] ?? null) !== 'success') {
                return 'unpaid';
            }

            // Never trust a payment for a different amount or currency
            if ((int) ($payment['amount'] ?? 0) !== $order->total * 100
                || strtoupper((string) ($payment['currency'] ?? '')) !== $order->currency) {
                return 'invalid';
            }

            if ($order->status === self::CANCELLED) {
                // The reservation ran out before the money arrived: take the stock back if it is still there
                $products = Product::withTrashed()
                    ->whereIn('id', $order->items->pluck('product_id')->filter())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($order->items as $item) {
                    $product = $item->product_id ? $products->get($item->product_id) : null;

                    if (!$product || $product->stock < $item->quantity) {
                        $order->status = self::NEEDS_REFUND;
                        $order->paid_at = now();
                        $order->save();

                        return 'needs_refund';
                    }
                }

                foreach ($order->items as $item) {
                    $products[$item->product_id]->decrement('stock', $item->quantity);
                }
            }

            $order->status = self::PAID;
            $order->paid_at = now();
            $order->save();

            return 'paid';
        });
    }
}
