<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.paystack.secret' => 'sk_test_secret',
        'services.paystack.test_secret' => 'sk_test_secret',
        'services.paystack.test_webhook_secret' => null,
        'services.paystack.live_webhook_secret' => null,
        'services.paystack.checkout_enabled' => true,
        'services.paystack.active_mode' => 'test',
        'services.paystack.webhook_secret' => null,
        'app.frontend_url' => 'https://shop.example.com',
    ]);

    Http::fake(['api.paystack.co/transaction/initialize' => function ($request) {
        return Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'access_code' => 'abc123', 'reference' => $request['reference']],
        ]);
    }]);
});

function sellerProduct(array $product = [], array $shop = []): Product
{
    $vendor = User::factory()->create(['role' => 'vendor']);

    $shop = Shop::forceCreate(array_replace([
        'vendor_id' => $vendor->id,
        'name' => 'Eko Parts ' . uniqid(),
        'address' => '12 Market Road',
        'city' => 'Ikeja',
        'state' => 'Lagos',
        'country' => 'Nigeria',
    ], $shop));

    return Product::forceCreate(array_replace([
        'shop_id' => $shop->id,
        'name' => 'Brake Pad Set',
        'brand' => 'Bosch',
        'category' => 'Brakes',
        'description' => 'Front pads',
        'initial_price' => 15000,
        'stock' => 5,
    ], $product));
}

function checkoutPayload(array $items, array $extra = []): array
{
    return array_replace([
        'items' => $items,
        'shipping_name' => 'Ada Obi',
        'shipping_phone' => '08031234567',
        'shipping_address' => '5 Allen Avenue',
        'shipping_city' => 'Ikeja',
        'shipping_state' => 'Lagos',
    ], $extra);
}

function paystackPaid(Order $order, array $overrides = []): array
{
    return array_replace([
        'reference' => $order->reference,
        'status' => 'success',
        'amount' => $order->total * 100,
        'currency' => 'NGN',
    ], $overrides);
}

it('creates a pending order, reserves the stock and returns the Paystack page', function () {
    $buyer = User::factory()->create();
    Sanctum::actingAs($buyer);
    $product = sellerProduct();

    $response = $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))
        ->assertCreated()
        ->assertJsonPath('authorization_url', 'https://checkout.paystack.com/abc123')
        ->assertJsonPath('data.status', 'pending_payment')
        ->assertJsonPath('data.total', 30000);

    expect($product->fresh()->stock)->toBe(5)
        ->and($product->fresh()->reserved_stock)->toBe(2);

    $order = Order::first();
    expect($order->user_id)->toBe($buyer->id)->and($order->items)->toHaveCount(1);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
        && $request['amount'] === 3000000
        && $request['email'] === $buyer->email
        && $request['reference'] === $order->reference
        && $request['callback_url'] === 'https://shop.example.com/checkout/complete');
});

it('does not attach or return a stale payment URL when the order reference changes during initialization', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();
    Http::swap(new Factory());
    Http::fake(['api.paystack.co/transaction/initialize' => function ($request) {
        Order::firstOrFail()->renewPendingPaymentReference();

        return Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/obsolete', 'access_code' => 'obsolete', 'reference' => $request['reference']],
        ]);
    }]);

    $response = $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertStatus(202)
        ->assertJsonMissingPath('authorization_url');
    $order = Order::firstOrFail();

    expect($response->json('reference'))->toBe($order->reference)
        ->and($order->payment_url)->toBeNull()
        ->and($product->fresh()->reserved_stock)->toBe(1);
});

it('charges the real discounted price, not a price from the browser', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['discount_type' => 'fixed', 'discount_value' => 3000]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1, 'price' => 1]]))
        ->assertCreated()
        ->assertJsonPath('data.total', 12000)
        ->assertJsonPath('data.items.0.unit_price', 12000);
});

it('does not let sellers buy their own products', function () {
    $product = sellerProduct();
    Sanctum::actingAs($product->shop->vendor);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertUnprocessable();

    expect(Order::count())->toBe(0)->and($product->fresh()->stock)->toBe(5);
});

it('refuses more than the stock and leaves the stock alone', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['stock' => 2]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 3]]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', 'Only 2 of Brake Pad Set left.');

    expect($product->fresh()->stock)->toBe(2)->and(Order::count())->toBe(0);
});

it('does not sell products from suspended shops', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct([], ['verification_status' => Shop::SUSPENDED]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertUnprocessable();
});

it('needs shipping details and a signed-in buyer', function () {
    $product = sellerProduct();

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]], ['shipping_phone' => '123']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('shipping_phone');
});

it('cancels the order and puts the stock back if Paystack cannot start the payment', function () {
    // Start from a clean fake: the first matching stub wins, so the success stub from beforeEach must go
    Http::swap(new Factory());
    Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => false, 'message' => 'Invalid key'], 401)]);
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))
        ->assertStatus(502);

    expect($product->fresh()->stock)->toBe(5)
        ->and($product->fresh()->reserved_stock)->toBe(0)
        ->and(Order::first()->status)->toBe(Order::CANCELLED);
});

it('rejects Paystack checkouts below its NGN 50 minimum before reserving stock', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['initial_price' => 10, 'stock' => 3]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    expect(Order::count())->toBe(0)
        ->and($product->fresh()->reserved_stock)->toBe(0);
});

it('accepts a checkout total of exactly NGN 50', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['initial_price' => 50, 'stock' => 1]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertCreated();

    expect(Order::count())->toBe(1)
        ->and($product->fresh()->reserved_stock)->toBe(1);
});

it('rejects a checkout total of NGN 49', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['initial_price' => 49, 'stock' => 1]);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    expect(Order::count())->toBe(0)
        ->and($product->fresh()->reserved_stock)->toBe(0);
});

it('marks the order paid when Paystack confirms the right amount', function () {
    $buyer = User::factory()->create();
    Sanctum::actingAs($buyer);
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackPaid($order)])]);

    $this->postJson("/api/orders/{$order->reference}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.payment_url', null);

    expect($order->fresh()->paid_at)->not->toBeNull()->and($product->fresh()->stock)->toBe(4);
});

it('keeps amount mismatches pending and cancels terminal unpaid payment attempts', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    Http::fake(['api.paystack.co/transaction/verify/*' => Http::sequence()
        ->push(['status' => true, 'data' => paystackPaid($order, ['amount' => 100])])          // wrong amount
        ->push(['status' => true, 'data' => paystackPaid($order, ['status' => 'abandoned'])]), // not paid
    ]);

    $this->postJson("/api/orders/{$order->reference}/verify")->assertOk()->assertJsonPath('data.status', 'pending_payment');
    $this->postJson("/api/orders/{$order->reference}/verify")->assertOk()->assertJsonPath('data.status', Order::CANCELLED);

    expect($order->fresh()->status)->toBe(Order::CANCELLED)
        ->and($product->fresh()->reserved_stock)->toBe(0);
});

it('recovers a missing payment URL from an unpaid Paystack reference', function (string $providerStatus) {
    $buyer = User::factory()->create();
    Sanctum::actingAs($buyer);
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))->assertCreated();
    $order = Order::firstOrFail();
    $originalReference = $order->reference;
    $order->forceFill(['payment_url' => null])->save();

    Http::swap(new Factory());
    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackPaid($order, ['status' => $providerStatus])]),
        'api.paystack.co/transaction/initialize' => function ($request) {
            return Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/recovered', 'access_code' => 'recovered', 'reference' => $request['reference']],
            ]);
        },
    ]);

    $this->postJson("/api/orders/{$order->reference}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', Order::PENDING_PAYMENT)
        ->assertJsonPath('data.payment_url', 'https://checkout.paystack.com/recovered');

    expect($order->fresh()->payment_url)->toBe('https://checkout.paystack.com/recovered');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
        && $request['reference'] !== $originalReference);
    expect($order->fresh()->reference)->not->toBe($originalReference);
    $renewedOrder = $order->fresh();
    expect($renewedOrder->previous_references)->toContain($originalReference);
    $body = json_encode(['event' => 'charge.success', 'data' => paystackPaid($renewedOrder, ['reference' => $originalReference])]);
    Http::swap(new Factory());
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response([
        'status' => true,
        'data' => paystackPaid($renewedOrder, ['reference' => $originalReference]),
    ])]);
    $signature = hash_hmac('sha512', $body, 'sk_test_secret');
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature], $body)
        ->assertOk();
    expect($renewedOrder->fresh()->status)->toBe(Order::PAID);
})->with(['pending before payment' => 'pending', 'abandoned before opening saved URL' => 'abandoned']);

it('only lets buyers see their own orders', function () {
    $owner = User::factory()->create();
    Sanctum::actingAs($owner);
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    $this->getJson("/api/orders/{$order->reference}")->assertOk();
    $this->getJson('/api/orders')->assertOk()->assertJsonCount(1, 'data');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/orders/{$order->reference}")->assertNotFound();
    $this->postJson("/api/orders/{$order->reference}/verify")->assertNotFound();
    $this->getJson('/api/orders')->assertOk()->assertJsonCount(0, 'data');
});

it('accepts a signed Paystack webhook, ignores a forged one, and is safe to repeat', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    $body = json_encode(['event' => 'charge.success', 'data' => paystackPaid($order)]);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response([
        'status' => true,
        'data' => paystackPaid($order),
    ])]);

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'forged'], $body)
        ->assertStatus(400);
    expect($order->fresh()->status)->toBe(Order::PENDING_PAYMENT);

    $signature = hash_hmac('sha512', $body, 'sk_test_secret');
    foreach ([1, 2] as $attempt) {
        $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature], $body)
            ->assertOk();
    }

    Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/verify/')
        && $request->hasHeader('Authorization', 'Bearer sk_test_secret'));
    expect($order->fresh()->status)->toBe(Order::PAID)->and($product->fresh()->stock)->toBe(4);
});

it('does not settle a legacy order webhook without an originating mode', function () {
    $order = Order::forceCreate([
        'reference' => 'ACL-legacy-no-mode',
        'user_id' => User::factory()->create()->id,
        'status' => Order::PENDING_PAYMENT,
        'subtotal' => 15000,
        'total' => 15000,
        'currency' => 'NGN',
        'paystack_mode' => null,
        'shipping_name' => 'Ada Obi',
        'shipping_phone' => '08031234567',
        'shipping_address' => '5 Allen Avenue',
        'shipping_city' => 'Ikeja',
        'shipping_state' => 'Lagos',
        'expires_at' => now()->addMinutes(30),
    ]);
    $body = json_encode(['event' => 'charge.success', 'data' => paystackPaid($order)]);
    $signature = hash_hmac('sha512', $body, 'sk_test_secret');

    $this->call('POST', '/api/webhooks/paystack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
    ], $body)->assertOk()->assertJsonPath('reconciliation_required', true);

    expect($order->fresh()->status)->toBe(Order::PENDING_PAYMENT);
});

it('verifies a payment made against a retired reference from the buyer return route', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))->assertCreated();
    $order = Order::firstOrFail();
    $retiredReference = $order->reference;
    $order->forceFill(['payment_url' => null])->save();
    $order->renewPendingPaymentReference();
    $order->refresh();

    Http::swap(new Factory());
    Http::fake(['api.paystack.co/transaction/verify/*' => function ($request) use ($order, $retiredReference) {
        $isRetiredReference = str_ends_with($request->url(), rawurlencode($retiredReference));
        $payment = paystackPaid($order, [
            'reference' => $isRetiredReference ? $retiredReference : (string) $order->reference,
            'status' => $isRetiredReference ? 'success' : 'pending',
        ]);

        return Http::response(['status' => true, 'data' => $payment]);
    }]);

    $this->postJson("/api/orders/{$order->reference}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', Order::PAID);

    expect($order->fresh()->paid_reference)->toBe($retiredReference)
        ->and($product->fresh()->stock)->toBe(4);
});

it('flags a second successful payment reference for refund without consuming stock twice', function () {
    Log::spy();
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['stock' => 2]);
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]))->assertCreated();
    $order = Order::firstOrFail();
    $firstReference = $order->reference;
    $order->forceFill(['payment_url' => null])->save();
    $secondReference = $order->renewPendingPaymentReference();

    expect($order->fresh()->applyPayment(paystackPaid($order->fresh(), ['reference' => $firstReference])))->toBe('paid')
        ->and($order->fresh()->applyPayment(paystackPaid($order->fresh(), ['reference' => $secondReference])))->toBe('needs_refund')
        ->and($order->fresh()->applyPayment(paystackPaid($order->fresh(), ['reference' => $secondReference])))->toBe('needs_refund')
        ->and($order->fresh()->status)->toBe(Order::PAID)
        ->and($order->fresh()->duplicate_payment_references)->toContain($secondReference)
        ->and($product->fresh()->stock)->toBe(1);

    Log::shouldHaveReceived('critical')->once()->with('Duplicate successful Paystack payment requires refund.', \Mockery::on(
        fn ($context) => $context['order_id'] === $order->id
            && $context['duplicate_payment_reference'] === $secondReference
    ));
});

it('accepts an old order webhook signed with its mode key after the shared secret changes', function () {
    config([
        'services.paystack.live_secret' => 'sk_live_old_mode',
        'services.paystack.webhook_secret' => 'shared_new_mode_secret',
    ]);
    $order = Order::forceCreate([
        'reference' => 'ACL-old-live-order',
        'user_id' => User::factory()->create()->id,
        'status' => Order::PENDING_PAYMENT,
        'subtotal' => 15000,
        'total' => 15000,
        'currency' => 'NGN',
        'paystack_mode' => 'live',
        'shipping_name' => 'Ada Obi',
        'shipping_phone' => '08031234567',
        'shipping_address' => '5 Allen Avenue',
        'shipping_city' => 'Ikeja',
        'shipping_state' => 'Lagos',
        'expires_at' => now()->addMinutes(30),
    ]);
    $body = json_encode(['event' => 'charge.success', 'data' => paystackPaid($order)]);
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response([
        'status' => true,
        'data' => paystackPaid($order),
    ])]);
    $signature = hash_hmac('sha512', $body, 'sk_live_old_mode');

    $this->call('POST', '/api/webhooks/paystack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
    ], $body)->assertOk();

    expect($order->fresh()->status)->toBe(Order::PAID);
});

it('acknowledges signed Paystack events that do not belong to an order', function () {
    $body = json_encode(['event' => 'transfer.success', 'data' => ['reference' => 'unrelated-transfer']]);
    $signature = hash_hmac('sha512', $body, 'sk_test_secret');

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature], $body)
        ->assertOk()
        ->assertJsonPath('received', true);

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'forged'], $body)
        ->assertStatus(400);
});

it('frees the stock of unpaid orders after the payment window', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['stock' => 2]);
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))->assertCreated();
    expect($product->fresh()->stock)->toBe(2)
        ->and($product->fresh()->reserved_stock)->toBe(2);

    Order::first()->forceFill(['expires_at' => now()->subMinute()])->save();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))->assertCreated();

    expect(Order::where('status', Order::CANCELLED)->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(2)
        ->and($product->fresh()->reserved_stock)->toBe(2);
});

it('re-reserves the stock when a payment arrives after the window, or flags a refund if it sold out', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['stock' => 1]);
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    $order->cancelAndRestock();
    expect($product->fresh()->stock)->toBe(1);

    // Still in stock: the late payment is accepted
    expect($order->applyPayment(paystackPaid($order)))->toBe('paid');
    expect($product->fresh()->stock)->toBe(0);

    // Sold out while the payment was in flight: the buyer is owed a refund
    $second = Order::forceCreate([
        'reference' => 'ACL-LATE', 'user_id' => User::factory()->create()->id, 'status' => Order::CANCELLED,
        'subtotal' => 15000, 'total' => 15000, 'currency' => 'NGN', 'shipping_name' => 'x', 'shipping_phone' => '08031234567',
        'shipping_address' => 'x', 'shipping_city' => 'x', 'shipping_state' => 'x',
    ]);
    $second->items()->forceCreate(['shop_id' => $product->shop_id, 'product_id' => $product->id, 'product_name' => 'Brake Pad Set',
        'unit_price' => 15000, 'quantity' => 1, 'line_total' => 15000]);

    expect($second->applyPayment(paystackPaid($second)))->toBe('needs_refund');
    expect($second->fresh()->status)->toBe(Order::NEEDS_REFUND);
});

it('shows sellers only paid orders for their own shop, with where to send them', function () {
    $buyer = User::factory()->create();
    Sanctum::actingAs($buyer);
    $mine = sellerProduct(['name' => 'Mine']);
    $other = sellerProduct(['name' => 'Someone Else']);

    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $mine->id, 'quantity' => 1], ['product_id' => $other->id, 'quantity' => 1]]));
    $order = Order::first();

    Sanctum::actingAs($mine->shop->vendor);
    $this->getJson('/api/vendor/orders')->assertOk()->assertJsonCount(0, 'data'); // not paid yet

    $order->applyPayment(paystackPaid($order));

    $this->getJson('/api/vendor/orders')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_name', 'Mine')
        ->assertJsonPath('data.0.buyer.address', '5 Allen Avenue');
});
