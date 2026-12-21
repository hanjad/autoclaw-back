<?php

namespace App\Http\Controllers;

use App\Http\Resources\VendorOrderItemResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Illuminate\Http\Request;

// What a seller has sold: only paid orders, and only the lines from their own shop
class VendorOrderController extends Controller
{
    public function index(Request $request)
    {
        $shopIds = Shop::where('vendor_id', $request->user()->id)->pluck('id');

        $items = OrderItem::whereIn('shop_id', $shopIds)
            ->whereHas('order', fn ($q) => $q->where('status', Order::PAID))
            ->with('order')
            ->latest('id')
            ->paginate(20);

        return VendorOrderItemResource::collection($items);
    }
}
