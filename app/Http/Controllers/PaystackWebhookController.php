<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Models\Order;
use App\Services\PaystackService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

// Paystack calls this when a payment succeeds, even if the buyer closed the browser before coming back
class PaystackWebhookController extends Controller
{
    public function handle(Request $request, PaystackService $paystack)
    {
        $payload = $request->getContent();
        $signature = $request->header('x-paystack-signature');
        $validTestSignature = $paystack->validOrderSignature($payload, $signature, 'test');
        $validLiveSignature = $paystack->validOrderSignature($payload, $signature, 'live');
        if (!$validTestSignature && !$validLiveSignature) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);
        $reference = is_array($event) ? data_get($event, 'data.reference') : null;
        $order = is_string($reference) && $reference !== '' ? Order::where(function ($query) use ($reference) {
            $query->where('reference', $reference)->orWhereJsonContains('previous_references', $reference);
        })->first() : null;

        if ($order && $order->paystack_mode && !$paystack->validOrderSignature($payload, $signature, $order->paystack_mode)) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        // Paystack retries any non-200 response. Authenticated events without an order are ignored.
        if (!$order) return response()->json(['received' => true]);

        if (is_array($event) && ($event['event'] ?? null) === 'charge.success') {
            if (!$order->paystack_mode) {
                Log::warning('Ignoring Paystack webhook for an order without a recorded mode.', [
                    'order_id' => $order->id,
                    'order_reference' => $order->reference,
                    'payment_reference' => $reference,
                ]);

                return response()->json(['received' => true, 'reconciliation_required' => true]);
            }

            try {
                // The signature can be shared across modes. Confirm the transaction with
                // the API credentials belonging to this order before applying any payment.
                $payment = $paystack->verifyFor($reference, $order->paystack_mode);
            } catch (PaystackException $exception) {
                report($exception);

                return response()->json(['message' => 'Payment verification is temporarily unavailable.'], 502);
            }

            $order->applyPayment($payment);
        }

        // Always answer 200 for a genuine call, so Paystack doesn't keep retrying
        return response()->json(['received' => true]);
    }
}
