<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;

class PayoutService
{
    // Money is owed to a vendor once a paid item is delivered and not yet paid out
    public static function due(): Builder
    {
        return OrderItem::query()
            ->where('fulfillment_status', OrderItem::DELIVERED)
            ->whereNull('payout_id')
            ->whereHas('order', fn ($q) => $q->where('status', Order::PAID));
    }

    public static function split(int $gross): array
    {
        $commission = (int) round($gross * (float) config('services.orders.commission_percent') / 100);

        return ['gross' => $gross, 'commission' => $commission, 'amount' => $gross - $commission];
    }
}
