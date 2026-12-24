<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// An order as its buyer sees it
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'subtotal' => $this->subtotal,
            'total' => $this->total,
            'currency' => $this->currency,
            'shipping' => [
                'name' => $this->shipping_name,
                'phone' => $this->shipping_phone,
                'address' => $this->shipping_address,
                'city' => $this->shipping_city,
                'state' => $this->shipping_state,
            ],
            'notes' => $this->notes,
            // Only while the buyer can still pay
            'payment_url' => $this->status === Order::PENDING_PAYMENT && $this->expires_at?->isFuture() ? $this->payment_url : null,
            'expires_at' => $this->expires_at,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'brand' => $item->brand,
                'shop' => $item->relationLoaded('shop') ? $item->shop?->name : null,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => $item->line_total,
                'fulfillment_status' => $item->fulfillment_status,
                'shipped_at' => $item->shipped_at,
                'delivered_at' => $item->delivered_at,
                'cancelled_at' => $item->cancelled_at,
                'cancel_reason' => $item->cancel_reason,
            ])),
        ];
    }
}
