<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function soldItem(string $orderStatus = Order::PAID): array
{
    $buyer = User::factory()->create(['role' => 'user']);
    $vendor = User::factory()->create(['role' => 'vendor']);
    $shop = Shop::forceCreate([
        'vendor_id' => $vendor->id, 'name' => 'State Shop ' . uniqid(), 'address' => '12 Market Road',
        'city' => 'Ikeja', 'state' => 'Lagos', 'country' => 'Nigeria',
    ]);
    $order = Order::forceCreate([
        'reference' => 'ACL-' . uniqid(), 'user_id' => $buyer->id, 'status' => $orderStatus,
        'subtotal' => 5000, 'total' => 5000, 'shipping_name' => 'Ada', 'shipping_phone' => '08012345678',
        'shipping_address' => '1 Road', 'shipping_city' => 'Ikeja', 'shipping_state' => 'Lagos',
    ]);
    $item = OrderItem::forceCreate([
        'order_id' => $order->id, 'shop_id' => $shop->id, 'product_name' => 'Brake Pad',
        'unit_price' => 5000, 'quantity' => 1, 'line_total' => 5000,
    ]);

    return [$item, $order, $vendor, $buyer];
}

it('goes from pending to shipped to delivered', function () {
    [$item, $order, $vendor, $buyer] = soldItem();

    Sanctum::actingAs($vendor);
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])
        ->assertOk()->assertJsonPath('data.fulfillment_status', 'shipped');

    Sanctum::actingAs($buyer);
    $this->postJson("/api/orders/{$order->reference}/items/{$item->id}/received")
        ->assertOk()->assertJsonPath('data.items.0.fulfillment_status', 'delivered');

    expect($item->fresh()->shipped_at)->not->toBeNull()
        ->and($item->fresh()->delivered_at)->not->toBeNull();
});

it('does not let states be skipped or reversed', function () {
    [$item, $order, $vendor, $buyer] = soldItem();

    Sanctum::actingAs($buyer);
    $this->postJson("/api/orders/{$order->reference}/items/{$item->id}/received")->assertStatus(409);

    Sanctum::actingAs($vendor);
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])->assertOk();
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'cancelled', 'reason' => 'Late'])->assertStatus(409);
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'delivered'])->assertStatus(422);
});

it('needs a reason to cancel', function () {
    [$item, , $vendor] = soldItem();
    Sanctum::actingAs($vendor);

    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'cancelled'])->assertStatus(422);
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'cancelled', 'reason' => 'Out of stock'])->assertOk();

    expect($item->fresh()->cancel_reason)->toBe('Out of stock');
});

it('keeps other people away from an item', function () {
    [$item, $order] = soldItem();
    [, , $otherVendor, $otherBuyer] = soldItem();

    Sanctum::actingAs($otherVendor);
    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])->assertNotFound();

    Sanctum::actingAs($otherBuyer);
    $this->postJson("/api/orders/{$order->reference}/items/{$item->id}/received")->assertNotFound();
});

it('cannot ship an unpaid order', function () {
    [$item, , $vendor] = soldItem(Order::PENDING_PAYMENT);
    Sanctum::actingAs($vendor);

    $this->patchJson("/api/vendor/orders/{$item->id}", ['status' => 'shipped'])->assertNotFound();
});
