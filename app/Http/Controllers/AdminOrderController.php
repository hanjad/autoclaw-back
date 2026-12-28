<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OrderMailer;
use App\Services\RefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminOrderController extends Controller
{
    public function index(Request $request)
    {
        $search = strtolower(trim((string) $request->query('search', '')));
        $status = (string) $request->query('status', '');

        $orders = Order::with('user', 'items.shop', 'refunds')
            ->when($search !== '', fn ($q) => $q->whereRaw('lower(reference) like ?', ["%{$search}%"]))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => $orders->getCollection()->map(fn ($order) => $this->present($order)),
            'meta' => ['current_page' => $orders->currentPage(), 'last_page' => $orders->lastPage()],
        ]);
    }

    // Every order that still owes the buyer money, oldest first
    public function refunds()
    {
        $orders = Order::with('user', 'items.shop', 'refunds')
            ->where(fn ($q) => $q
                ->where('status', Order::NEEDS_REFUND)
                ->orWhereNotNull('duplicate_payment_references')
                ->orWhereHas('items', fn ($items) => $items->where('fulfillment_status', OrderItem::CANCELLED)))
            ->oldest('id')
            ->get()
            ->map(fn ($order) => $this->present($order))
            ->filter(fn ($order) => $order['refunds_due'] !== [])
            ->values();

        return response()->json(['data' => $orders]);
    }

    // Records a refund already made in the Paystack dashboard. No money moves here.
    public function refund(Request $request, int $id)
    {
        $data = $request->validate([
            'key' => 'required|string|max:200',
            'reference' => 'required|string|max:100',
        ]);

        [$order, $refund] = DB::transaction(function () use ($request, $id, $data) {
            $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();
            $order->load('items', 'refunds');
            $due = collect(RefundService::due($order))->firstWhere('key', $data['key']);
            if (!$due) return [$order, null];

            return [$order, $order->refunds()->create([
                'due_key' => $due['key'],
                'amount' => $due['amount'],
                'paystack_reference' => $data['reference'],
                'recorded_by' => $request->user()->id,
            ])];
        });

        if (!$refund) {
            return response()->json(['message' => 'That refund is not due or was already recorded.'], 409);
        }

        OrderMailer::refunded($order, $refund);

        return response()->json(['data' => $this->present($order->load('user', 'items.shop', 'refunds'))]);
    }

    // For a buyer who never confirms: shipped becomes delivered
    public function delivered(int $itemId)
    {
        $item = OrderItem::whereKey($itemId)
            ->whereHas('order', fn ($q) => $q->where('status', Order::PAID))
            ->firstOrFail();

        if (!$item->moveTo(OrderItem::DELIVERED)) {
            return response()->json(['message' => 'Only a shipped item can be marked as delivered.'], 409);
        }

        OrderMailer::delivered($item, byAdmin: true);

        return response()->json(['data' => $this->present($item->order->load('user', 'items.shop', 'refunds'))]);
    }

    private function present(Order $order): array
    {
        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status,
            'total' => $order->total,
            'created_at' => $order->created_at,
            'paystack_mode' => $order->paystack_mode,
            'buyer' => ['email' => $order->user?->email, 'phone' => $order->shipping_phone, 'name' => $order->shipping_name],
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'line_total' => $item->line_total,
                'shop' => $item->shop?->name,
                'fulfillment_status' => $item->fulfillment_status,
                'cancel_reason' => $item->cancel_reason,
            ])->values(),
            'refunds_due' => RefundService::due($order),
            'refunds' => $order->refunds->map->only(['due_key', 'amount', 'paystack_reference', 'created_at'])->values(),
        ];
    }
}
