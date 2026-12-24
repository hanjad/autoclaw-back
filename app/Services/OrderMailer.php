<?php

namespace App\Services;

use App\Mail\OrderUpdate;
use App\Models\Order;
use App\Models\OrderItem;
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

    public static function cancelled(OrderItem $item): void
    {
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
