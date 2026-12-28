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

function emailOrder(string $status): array
{
    $buyer = User::factory()->create(['role' => 'user']);
    $vendor = User::factory()->create(['role' => 'vendor']);
    $shop = Shop::forceCreate([
        'vendor_id' => $vendor->id, 'name' => 'Mail Shop', 'address' => '12 Market Road',
        'city' => 'Ikeja', 'state' => 'Lagos', 'country' => 'Nigeria',
    ]);
    $order = Order::forceCreate([
        'reference' => 'ACL-' . uniqid(), 'user_id' => $buyer->id, 'status' => $status,
        'subtotal' => 5000, 'total' => 5000, 'currency' => 'NGN', 'shipping_name' => 'Ada',
        'shipping_phone' => '08012345678', 'shipping_address' => '1 Road',
        'shipping_city' => 'Ikeja', 'shipping_state' => 'Lagos',
    ]);
    // No product row: the stock rules are covered by the checkout tests
    $item = OrderItem::forceCreate([
        'order_id' => $order->id, 'shop_id' => $shop->id, 'product_name' => 'Brake Pad',
        'unit_price' => 5000, 'quantity' => 1, 'line_total' => 5000,
    ]);

    return [$order, $item, $buyer, $vendor];
}

it('emails the buyer and the vendor once when an order is paid', function () {
    Mail::fake();
    [$order, , $buyer, $vendor] = emailOrder(Order::CANCELLED);
    $order->items()->delete();
    OrderItem::forceCreate([
        'order_id' => $order->id, 'shop_id' => Shop::first()->id, 'product_name' => 'Brake Pad',
        'unit_price' => 5000, 'quantity' => 1, 'line_total' => 5000,
    ]);
    $order->forceFill(['status' => Order::PENDING_PAYMENT])->save();
    $product = App\Models\Product::forceCreate([
        'shop_id' => Shop::first()->id, 'name' => 'Brake Pad', 'brand' => 'Bosch', 'category' => 'Brakes',
        'description' => 'Pads', 'initial_price' => 5000, 'stock' => 3, 'reserved_stock' => 1,
    ]);
    $order->items()->update(['product_id' => $product->id]);
    $payment = ['reference' => $order->reference, 'status' => 'success', 'amount' => 500000, 'currency' => 'NGN'];

    $order->applyPayment($payment);
    $order->applyPayment($payment); // the webhook and the return page both report it

    Mail::assertSent(OrderUpdate::class, 2);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($buyer->email) && $m->delivery === null);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($vendor->email) && $m->delivery['phone'] === '08012345678');
});

it('emails the buyer when an item is shipped', function () {
    Mail::fake();
    [, $item, $buyer, $vendor] = emailOrder(Order::PAID);
    Sanctum::actingAs($vendor);

    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])->assertOk();

    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($buyer->email));
});

it('renders the email with the cancellation reason', function () {
    $mail = new OrderUpdate('Cancelled', 'Reason: Out of stock.', [['name' => 'Brake Pad', 'quantity' => 1, 'total' => 5000]], 5000, '/orders');

    $mail->assertSeeInHtml('Out of stock')->assertSeeInHtml('₦5,000')->assertSeeInHtml('/orders');
});

it('still ships the item when mail fails', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail is down'));
    [, $item, , $vendor] = emailOrder(Order::PAID);
    Sanctum::actingAs($vendor);

    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])->assertOk();

    expect($item->fresh()->fulfillment_status)->toBe('shipped');
});

it('tells the vendor about delivery, and the buyer only when an admin marked it', function (bool $byAdmin) {
    Mail::fake();
    [$order, $item, $buyer, $vendor] = emailOrder(Order::PAID);
    $item->forceFill(['fulfillment_status' => 'shipped'])->save();

    Sanctum::actingAs($byAdmin ? User::factory()->create(['role' => 'admin']) : $buyer);
    $this->postJson($byAdmin
        ? "/api/admin/order-items/{$item->id}/delivered"
        : "/api/orders/{$order->reference}/items/{$item->id}/received")->assertOk();

    Mail::assertSent(OrderUpdate::class, $byAdmin ? 2 : 1);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($vendor->email));
})->with([true, false]);
