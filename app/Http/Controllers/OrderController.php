<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\PaystackService;
use Illuminate\Http\Request;

// A buyer's own orders
class OrderController extends Controller
{
    public function index(Request $request)
    {
        Order::releaseExpired();

        $orders = Order::where('user_id', $request->user()->id)
            ->with('items.shop')
            ->latest('id')
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, string $reference)
    {
        return new OrderResource($this->own($request, $reference)->load('items.shop'));
    }

    // The buyer came back from Paystack: ask Paystack what happened and update the order
    public function verify(Request $request, string $reference, PaystackService $paystack)
    {
        $order = $this->own($request, $reference);

        if ($order->status === Order::PENDING_PAYMENT || $order->status === Order::CANCELLED) {
            try {
                $order->applyPayment($paystack->verify($order->reference));
            } catch (PaystackException $e) {
                report($e);

                return response()->json(['message' => 'We could not check the payment right now. Please try again in a moment.'], 502);
            }

            $order->refresh();
        }

        return new OrderResource($order->load('items.shop'));
    }

    private function own(Request $request, string $reference): Order
    {
        return Order::where('user_id', $request->user()->id)
            ->where('reference', $reference)
            ->firstOrFail();
    }
}
