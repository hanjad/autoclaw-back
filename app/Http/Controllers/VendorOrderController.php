<?php

namespace App\Http\Controllers;

use App\Http\Resources\VendorOrderItemResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Services\OrderMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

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

    // The seller ships a line, or says it cannot be supplied (the buyer is then owed a refund)
    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => 'required|in:shipped,cancelled',
            'reason' => 'required_if:status,cancelled|nullable|string|max:255',
        ]);

        $item = OrderItem::whereKey($id)
            ->whereIn('shop_id', Shop::where('vendor_id', $request->user()->id)->select('id'))
            ->whereHas('order', fn ($q) => $q->where('status', Order::PAID))
            ->with('order')
            ->firstOrFail();

        if (!$item->moveTo($data['status'], $data['reason'] ?? null)) {
            return response()->json(['message' => "This item is already {$item->fulfillment_status}."], 409);
        }

        $item->fulfillment_status === OrderItem::SHIPPED
            ? OrderMailer::shipped($item)
            : OrderMailer::cancelled($item);

        if ($item->fulfillment_status === OrderItem::CANCELLED) {
            Log::critical('Vendor cancelled a paid item; the buyer is owed a refund.', [
                'order_id' => $item->order_id,
                'order_item_id' => $item->id,
                'amount' => $item->line_total,
            ]);
        }

        return new VendorOrderItemResource($item);
    }
}
