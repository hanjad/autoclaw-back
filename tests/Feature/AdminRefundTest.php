<?php

use App\Mail\OrderUpdate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function refundOrder(string $status, string $itemState = 'pending'): array
{
    $buyer = User::factory()->create(['role' => 'user']);
    $shop = Shop::forceCreate([
        'vendor_id' => User::factory()->create(['role' => 'vendor'])->id, 'name' => 'Refund Shop ' . uniqid(),
        'address' => '12 Market Road', 'city' => 'Ikeja', 'state' => 'Lagos', 'country' => 'Nigeria',
    ]);
    $order = Order::forceCreate([
        'reference' => 'ACL-' . uniqid(), 'user_id' => $buyer->id, 'status' => $status,
        'subtotal' => 5000, 'total' => 5000, 'currency' => 'NGN', 'shipping_name' => 'Ada',
        'shipping_phone' => '08012345678', 'shipping_address' => '1 Road',
        'shipping_city' => 'Ikeja', 'shipping_state' => 'Lagos',
    ]);
    $item = OrderItem::forceCreate([
        'order_id' => $order->id, 'shop_id' => $shop->id, 'product_name' => 'Brake Pad',
        'unit_price' => 5000, 'quantity' => 1, 'line_total' => 5000, 'fulfillment_status' => $itemState,
    ]);
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    return [$order, $item, $buyer];
}

it('lists a cancelled item as due and records its refund only once', function () {
    Mail::fake();
    [$order, $item, $buyer] = refundOrder(Order::PAID, 'cancelled');

    $this->getJson('/api/admin/refunds')->assertOk()->assertJsonPath('data.0.refunds_due.0.amount', 5000);

    $body = ['key' => "item:{$item->id}", 'reference' => 'RF-1'];
    $this->postJson("/api/admin/orders/{$order->id}/refunds", $body)->assertOk();
    $this->postJson("/api/admin/orders/{$order->id}/refunds", $body)->assertStatus(409);

    $this->getJson('/api/admin/refunds')->assertJsonCount(0, 'data');
    Mail::assertSent(OrderUpdate::class, 1);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($buyer->email));
});

it('lists unfilled and double payments', function () {
    [$order] = refundOrder(Order::NEEDS_REFUND);
    $order->forceFill(['duplicate_payment_references' => ['SECOND']])->save();

    $this->getJson('/api/admin/refunds')->assertOk()->assertJsonCount(2, 'data.0.refunds_due');
});

it('alerts the buyer and admin about a second payment, once', function () {
    Mail::fake();
    config(['services.orders.alert_email' => 'ops@example.com']);
    [$order] = refundOrder(Order::PAID);
    $order->forceFill(['paid_reference' => $order->reference, 'previous_references' => ['OLD']])->save();
    $payment = ['reference' => 'OLD', 'status' => 'success', 'amount' => 500000, 'currency' => 'NGN'];

    $order->applyPayment($payment);
    $order->applyPayment($payment);

    Mail::assertSent(OrderUpdate::class, 2);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo('ops@example.com'));
});

it('lets an admin mark only shipped items delivered', function () {
    [, $item] = refundOrder(Order::PAID, 'shipped');

    $this->postJson("/api/admin/order-items/{$item->id}/delivered")->assertOk();
    $this->postJson("/api/admin/order-items/{$item->id}/delivered")->assertStatus(409);
});

it('keeps non-admins out', function () {
    [, , $buyer] = refundOrder(Order::PAID);
    Sanctum::actingAs($buyer);

    $this->getJson('/api/admin/orders')->assertForbidden();
    $this->getJson('/api/admin/refunds')->assertForbidden();
});
