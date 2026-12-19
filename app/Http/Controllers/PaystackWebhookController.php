<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\PaystackService;
use Illuminate\Http\Request;

// Paystack calls this when a payment succeeds, even if the buyer closed the browser before coming back
class PaystackWebhookController extends Controller
{
    public function handle(Request $request, PaystackService $paystack)
    {
        $payload = $request->getContent();

        if (!$paystack->validSignature($payload, $request->header('x-paystack-signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);

        if (is_array($event) && ($event['event'] ?? null) === 'charge.success') {
            $data = (array) ($event['data'] ?? []);
            $order = Order::where('reference', (string) ($data['reference'] ?? ''))->first();

            if ($order) {
                $order->applyPayment($data);
            }
        }

        // Always answer 200 for a genuine call, so Paystack doesn't keep retrying
        return response()->json(['received' => true]);
    }
}
