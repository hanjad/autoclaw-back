<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\PaystackService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    // Turn a cart into an order, reserve the stock, and start a Paystack payment
    public function store(Request $request, PaystackService $paystack)
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1|max:30',
            'items.*.product_id' => 'required|integer|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:20',
            'shipping_name' => 'required|string|max:120',
            'shipping_phone' => ['required', 'string', 'regex:/^0[789][01]\d{8}$/'],
            'shipping_address' => 'required|string|max:255',
            'shipping_city' => 'required|string|max:100',
            'shipping_state' => 'required|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!config('services.paystack.checkout_enabled') || !$paystack->configured()) {
            return response()->json(['message' => 'Payments are not set up yet. Please try again later.'], 503);
        }

        // Free the stock of orders nobody paid for, so it can be bought now
        Order::releaseExpired();

        $user = $request->user();

        // Prices come from the database, never from the browser. Stock is locked while we reserve it.
        $order = DB::transaction(function () use ($request, $user, $paystack) {
            $wanted = collect($request->input('items'))->keyBy('product_id');

            $products = Product::visible()
                ->with('shop')
                ->whereIn('id', $wanted->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            $subtotal = 0;

            foreach ($wanted as $productId => $row) {
                $product = $products->get((int) $productId);
                $quantity = (int) $row['quantity'];

                if (!$product) {
                    throw ValidationException::withMessages(['items' => ['One of the items is no longer available.']]);
                }

                if ($product->shop->vendor_id === $user->id) {
                    throw ValidationException::withMessages(['items' => ["You can't buy your own product ({$product->name})."]]);
                }

                $available = max(0, $product->stock - (int) $product->reserved_stock);
                if ($available < $quantity) {
                    $message = $available > 0
                        ? "Only {$available} of {$product->name} left."
                        : "{$product->name} is out of stock.";

                    throw ValidationException::withMessages(['items' => [$message]]);
                }

                $unitPrice = $product->effective_price;
                $subtotal += $unitPrice * $quantity;
                $lines[] = [$product, $quantity, $unitPrice];
            }

            if ($subtotal < 5000) {
                throw ValidationException::withMessages(['items' => ['The order total must be at least NGN 50 to use Paystack. Add items or quantities to continue.']]);
            }

            $order = new Order();
            $order->forceFill([
                'reference' => 'ACL-' . strtoupper((string) Str::ulid()),
                'user_id' => $user->id,
                'status' => Order::PENDING_PAYMENT,
                'subtotal' => $subtotal,
                'total' => $subtotal,
                'currency' => 'NGN',
                'paystack_mode' => $paystack->mode(),
                'shipping_name' => $request->input('shipping_name'),
                'shipping_phone' => $request->input('shipping_phone'),
                'shipping_address' => $request->input('shipping_address'),
                'shipping_city' => $request->input('shipping_city'),
                'shipping_state' => $request->input('shipping_state'),
                'notes' => $request->input('notes'),
                'expires_at' => now()->addMinutes((int) config('marketplace.order_payment_window_minutes', 30)),
            ])->save();

            foreach ($lines as [$product, $quantity, $unitPrice]) {
                $item = new OrderItem();
                $item->forceFill([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'shop_id' => $product->shop_id,
                    'product_name' => $product->name,
                    'brand' => $product->brand,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'line_total' => $unitPrice * $quantity,
                ])->save();

                $product->reserved_stock += $quantity;
                $product->save();
            }

            return $order;
        });

        // The slow call to Paystack happens after the stock locks are released
        $initializationReference = $order->reference;
        try {
            $payment = $paystack->initialize(
                $user->email,
                $order->total * 100,
                $initializationReference,
                rtrim((string) config('app.frontend_url'), '/') . '/checkout/complete',
                ['order_id' => $order->id, 'user_id' => $user->id],
                $order->paystack_mode,
            );
        } catch (PaystackException $e) {
            report($e);
            if (!$e->uncertain) {
                $cancelled = $order->cancelAndRestock(onlyIfNoPaymentUrl: true, expectedReference: $initializationReference);
                $order->refresh();
                if (!$cancelled && $order->payment_url) {
                    return (new OrderResource($order->load('items.shop')))
                        ->additional(['authorization_url' => $order->payment_url, 'message' => 'Order created. Complete the payment to confirm it.'])
                        ->response()
                        ->setStatusCode(201);
                }
                return response()->json(['message' => 'We could not start the payment. Please try again.'], 502);
            }
            $order->increment('initialization_attempts');
            return response()->json(['message' => 'Payment setup is still being reconciled. Check your orders shortly.', 'reference' => $order->reference], 202);
        }

        Order::whereKey($order->id)
            ->where('reference', $initializationReference)
            ->where('status', Order::PENDING_PAYMENT)
            ->whereNull('payment_url')
            ->update(['payment_url' => $payment['authorization_url']]);
        $order->refresh();

        if (!$order->payment_url) {
            if ($order->status !== Order::PENDING_PAYMENT) {
                return new OrderResource($order->load('items.shop'));
            }

            return response()->json([
                'message' => 'Payment setup is still being reconciled. Check your orders shortly.',
                'reference' => $order->reference,
            ], 202);
        }

        return (new OrderResource($order->load('items.shop')))
            ->additional([
                'authorization_url' => $order->payment_url,
                'message' => 'Order created. Complete the payment to confirm it.',
            ])
            ->response()
            ->setStatusCode(201);
    }
}
