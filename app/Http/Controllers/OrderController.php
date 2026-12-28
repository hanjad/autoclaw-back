<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OrderMailer;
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

    // The buyer confirms that a shipped line has arrived
    public function received(Request $request, string $reference, int $itemId)
    {
        $order = $this->own($request, $reference);
        abort_unless($order->status === Order::PAID, 404);
        $item = $order->items()->whereKey($itemId)->firstOrFail();

        if (!$item->moveTo(OrderItem::DELIVERED)) {
            return response()->json(['message' => 'Only a shipped item can be marked as received.'], 409);
        }

        OrderMailer::delivered($item);

        return new OrderResource($order->load('items.shop'));
    }

    // The buyer came back from Paystack: ask Paystack what happened and update the order
    public function verify(Request $request, string $reference, PaystackService $paystack)
    {
        $order = $this->own($request, $reference);
        $statusBeforeLookup = $order->status;

        if ($order->status === Order::PENDING_PAYMENT || $order->status === Order::CANCELLED) {
            try {
                if (!$order->paystack_mode) {
                    return response()->json(['message' => 'This legacy order needs operator reconciliation because its Paystack mode was not recorded.'], 409);
                }
                $paymentResult = null;
                $referencesToCheck = array_values(array_unique(array_merge(
                    [$reference],
                    $order->previous_references ?? [],
                    [$order->reference],
                )));
                foreach ($referencesToCheck as $candidateReference) {
                    $candidatePayment = $paystack->findFor($candidateReference, $order->paystack_mode);
                    if (!$candidatePayment) {
                        continue;
                    }

                    $candidateStatus = $order->applyPayment($candidatePayment);
                    if ($candidateReference === $order->reference) {
                        $paymentResult = $candidatePayment;
                    }

                    // Only a successful payment changes the ledger. Keep checking the current
                    // reference as well so a duplicate successful transaction can be surfaced.
                    if ($candidateStatus === 'paid' || $candidateStatus === 'needs_refund') {
                        continue;
                    }
                }
                if ($paymentResult) {
                    $paymentStatus = $order->applyPayment($paymentResult);
                    if ($paymentStatus === 'unpaid' && $order->status === Order::PENDING_PAYMENT && !$order->payment_url && $order->expires_at?->isFuture()) {
                        // The original URL was not persisted or exposed. Start a fresh provider
                        // transaction with a new reference so a duplicate-reference rejection
                        // cannot strand the buyer without a checkout link.
                        $retryReference = $order->renewPendingPaymentReference();
                        if ($retryReference) {
                            $payment = $paystack->initialize($request->user()->email, $order->total * 100, $retryReference, rtrim((string) config('app.frontend_url'), '/') . '/checkout/complete', ['order_id' => $order->id, 'user_id' => $order->user_id], $order->paystack_mode);
                            Order::whereKey($order->id)->where('reference', $retryReference)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->update(['payment_url' => $payment['authorization_url']]);
                        }
                    } elseif ($paymentStatus === 'unpaid' && in_array($paymentResult['status'] ?? null, ['failed', 'abandoned'], true)) {
                        $order->cancelAndRestock();
                    } elseif ($paymentStatus === 'unpaid' && $order->status === Order::PENDING_PAYMENT && $order->expires_at?->isPast()) {
                        $order->cancelAndRestock();
                    }
                } elseif (!$order->payment_url && $order->status === Order::PENDING_PAYMENT && $order->expires_at?->isFuture()) {
                    $initializationReference = $order->reference;
                    $payment = $paystack->initialize($request->user()->email, $order->total * 100, $initializationReference, rtrim((string) config('app.frontend_url'), '/') . '/checkout/complete', ['order_id' => $order->id, 'user_id' => $order->user_id], $order->paystack_mode);
                    Order::whereKey($order->id)->where('reference', $initializationReference)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->update(['payment_url' => $payment['authorization_url']]);
                } elseif ($order->status === Order::PENDING_PAYMENT && $order->expires_at?->isPast()) {
                    $order->cancelAndRestock();
                }
            } catch (PaystackException $e) {
                Order::whereKey($order->id)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->increment('initialization_attempts');
                report($e);
                $order->refresh();
                if ($order->payment_url || $order->status !== $statusBeforeLookup) {
                    return new OrderResource($order->load('items.shop'));
                }

                return response()->json(['message' => 'We could not check the payment right now. Please try again in a moment.'], 502);
            }

            $order->refresh();
        }

        return new OrderResource($order->load('items.shop'));
    }

    private function own(Request $request, string $reference): Order
    {
        return Order::where('user_id', $request->user()->id)
            ->where(function ($query) use ($reference) {
                $query->where('reference', $reference)->orWhereJsonContains('previous_references', $reference);
            })
            ->firstOrFail();
    }
}
