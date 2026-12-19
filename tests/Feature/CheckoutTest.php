<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.paystack.secret' => 'sk_test_secret',
        'services.paystack.webhook_secret' => null,
        'app.frontend_url' => 'https://shop.example.com',
    ]);

    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'access_code' => 'abc123', 'reference' => 'x'],
        ]),
    ]);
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

    expect($product->fresh()->stock)->toBe(3);

    $order = Order::first();
    expect($order->user_id)->toBe($buyer->id)->and($order->items)->toHaveCount(1);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
        && $request['amount'] === 3000000
        && $request['email'] === $buyer->email
        && $request['reference'] === $order->reference
        && $request['callback_url'] === 'https://shop.example.com/checkout/complete');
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

    expect($product->fresh()->stock)->toBe(5)->and(Order::first()->status)->toBe(Order::CANCELLED);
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

it('keeps the order unpaid when the amount does not match or the payment did not succeed', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct();
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 1]]));
    $order = Order::first();

    Http::fake(['api.paystack.co/transaction/verify/*' => Http::sequence()
        ->push(['status' => true, 'data' => paystackPaid($order, ['amount' => 100])])          // wrong amount
        ->push(['status' => true, 'data' => paystackPaid($order, ['status' => 'abandoned'])]), // not paid
    ]);

    $this->postJson("/api/orders/{$order->reference}/verify")->assertOk()->assertJsonPath('data.status', 'pending_payment');
    $this->postJson("/api/orders/{$order->reference}/verify")->assertOk()->assertJsonPath('data.status', 'pending_payment');

    expect($order->fresh()->status)->toBe(Order::PENDING_PAYMENT);
});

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

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'forged'], $body)
        ->assertStatus(400);
    expect($order->fresh()->status)->toBe(Order::PENDING_PAYMENT);

    $signature = hash_hmac('sha512', $body, 'sk_test_secret');
    foreach ([1, 2] as $attempt) {
        $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature], $body)
            ->assertOk();
    }

    expect($order->fresh()->status)->toBe(Order::PAID)->and($product->fresh()->stock)->toBe(4);
});

it('frees the stock of unpaid orders after the payment window', function () {
    Sanctum::actingAs(User::factory()->create());
    $product = sellerProduct(['stock' => 2]);
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))->assertCreated();
    expect($product->fresh()->stock)->toBe(0);

    Order::first()->forceFill(['expires_at' => now()->subMinute()])->save();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/checkout', checkoutPayload([['product_id' => $product->id, 'quantity' => 2]]))->assertCreated();

    expect(Order::where('status', Order::CANCELLED)->count())->toBe(1)->and($product->fresh()->stock)->toBe(0);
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
