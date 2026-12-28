<?php

namespace App\Services;

use App\Mail\OrderUpdate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Refund;
use Illuminate\Support\Facades\Mail;
use Throwable;

// Order emails. A mail failure is reported and never breaks a payment or an order update.
class OrderMailer
{
    // Receipt for the buyer, and each vendor gets only their own lines
    public static function paid(int $orderId): void
    {
        $order = self::safely(fn () => Order::with('user', 'items.shop.vendor')->find($orderId));
        if (!$order) return;

        self::send($order->user?->email, fn () => new OrderUpdate(
            "Payment received for order {$order->reference}",
            'Thank you. We have received your payment and told the seller.',
            self::lines($order->items),
            $order->total,
            '/orders',
        ));

        foreach ($order->items->groupBy('shop_id') as $items) {
            self::send($items->first()->shop?->vendor?->email, fn () => new OrderUpdate(
                "New paid order {$order->reference}",
                'You have items to ship.',
                self::lines($items),
                (int) $items->sum('line_total'),
                '/vendor/orders',
                [
                    'name' => $order->shipping_name,
                    'phone' => $order->shipping_phone,
                    'address' => $order->shipping_address,
                    'city' => $order->shipping_city,
                    'state' => $order->shipping_state,
                    'notes' => $order->notes,
                ],
            ));
        }
    }

    public static function shipped(OrderItem $item): void
    {
        self::toBuyer($item, 'Your item is on the way', 'The seller has shipped this item.');
    }

    // The whole payment has to go back: tell the buyer, and alert the admin
    public static function refundDue(int $orderId, string $why): void
    {
        $order = self::safely(fn () => Order::with('user', 'items')->find($orderId));
        if (!$order) return;

        self::send($order->user?->email, fn () => new OrderUpdate(
            "A refund is due on order {$order->reference}",
            "{$why} You are due a refund of the amount below.",
            self::lines($order->items),
            $order->total,
            '/orders',
        ));
        self::alertAdmin($order, $why, $order->items, $order->total);
    }

    public static function refunded(Order $order, Refund $refund): void
    {
        $order->loadMissing('user');

        self::send($order->user?->email, fn () => new OrderUpdate(
            "Your refund for order {$order->reference}",
            "We have sent your refund. Refund reference: {$refund->paystack_reference}. Your bank may take some days to show it.",
            [],
            $refund->amount,
            '/orders',
        ));
    }

    private static function alertAdmin(Order $order, string $why, $items, int $amount): void
    {
        self::send(config('services.orders.alert_email'), fn () => new OrderUpdate(
            "Refund needed: {$order->reference}",
            $why,
            self::lines($items),
            $amount,
            '/admin/orders',
        ));
    }

    public static function paidOut(Payout $payout, $items): void
    {
        $shop = self::safely(fn () => $payout->shop()->with('vendor')->first());

        self::send($shop?->vendor?->email, fn () => new OrderUpdate(
            'Your Autoclaw payout has been sent',
            "We have sent your payout. Transfer reference: {$payout->reference}. Commission: ₦" . number_format($payout->commission) . '.',
            self::lines($items),
            $payout->amount,
            '/vendor/orders',
        ));
    }

    // Starts the buyer's problem window and the vendor's payout clock
    public static function delivered(OrderItem $item, bool $byAdmin = false): void
    {
        $order = self::safely(fn () => $item->order()->with('user')->first());
        if (!$order) return;
        $shop = self::safely(fn () => $item->shop()->with('vendor')->first());

        self::send($shop?->vendor?->email, fn () => new OrderUpdate(
            "Item delivered ({$order->reference})",
            'This item was delivered. Payment follows within 3 working days after the 3-day problem reporting period ends, unless a problem is reported.',
            self::lines(collect([$item])),
            $item->line_total,
            '/vendor/orders',
        ));

        // A buyer who confirmed receipt themselves needs no notice
        if ($byAdmin) {
            self::toBuyer(
                $item,
                'Your item was marked as delivered',
                'We marked this item as delivered. If it is missing, damaged or wrong, tell us within 3 days. This does not limit your legal rights.',
            );
        }
    }

    public static function cancelled(OrderItem $item): void
    {
        $order = self::safely(fn () => $item->order()->first());
        if ($order) self::alertAdmin($order, "A seller cancelled an item: {$item->cancel_reason}", collect([$item]), $item->line_total);

        self::toBuyer(
            $item,
            'An item in your order was cancelled',
            "The seller cannot supply this item. Reason: {$item->cancel_reason}. You are due a refund of the amount below.",
        );
    }

    private static function toBuyer(OrderItem $item, string $heading, string $intro): void
    {
        $order = self::safely(fn () => $item->order()->with('user')->first());
        if (!$order) return;

        self::send($order->user?->email, fn () => new OrderUpdate(
            "{$heading} ({$order->reference})",
            $intro,
            self::lines(collect([$item])),
            $item->line_total,
            '/orders',
        ));
    }

    private static function lines($items): array
    {
        return $items->map(fn ($item) => [
            'name' => $item->product_name,
            'quantity' => $item->quantity,
            'total' => $item->line_total,
        ])->values()->all();
    }

    private static function send(?string $to, callable $mail): void
    {
        if ($to) self::safely(fn () => Mail::to($to)->send($mail()));
    }

    private static function safely(callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
