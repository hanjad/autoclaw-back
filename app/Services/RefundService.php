<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;

// What is still owed to the buyer of an order, worked out from the order itself
class RefundService
{
    public static function due(Order $order): array
    {
        $dues = [];

        if ($order->status === Order::NEEDS_REFUND) {
            $dues[] = ['key' => 'order', 'reason' => 'Order could not be filled', 'amount' => $order->total];
        }

        foreach ($order->duplicate_payment_references ?? [] as $reference) {
            $dues[] = ['key' => "payment:{$reference}", 'reason' => "Paid twice ({$reference})", 'amount' => $order->total];
        }

        if ($order->status === Order::PAID) {
            foreach ($order->items->where('fulfillment_status', OrderItem::CANCELLED) as $item) {
                $dues[] = ['key' => "item:{$item->id}", 'reason' => "Seller cancelled {$item->product_name}", 'amount' => $item->line_total];
            }
        }

        $done = $order->refunds->pluck('due_key')->all();

        return array_values(array_filter($dues, fn ($due) => !in_array($due['key'], $done, true)));
    }
}
