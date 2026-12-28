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
beforeEach(fn () => config(['services.orders.commission_percent' => 0]));

function payoutItem(string $state = 'delivered'): array
{
    $vendor = User::factory()->create(['role' => 'vendor']);
    $shop = Shop::forceCreate([
        'vendor_id' => $vendor->id, 'name' => 'Payout Shop', 'address' => '12 Market Road',
        'city' => 'Ikeja', 'state' => 'Lagos', 'country' => 'Nigeria',
        'bank_name' => 'Test Bank', 'account_number' => '0123456789',
    ]);
    $order = Order::forceCreate([
        'reference' => 'ACL-' . uniqid(), 'user_id' => User::factory()->create()->id, 'status' => Order::PAID,
        'subtotal' => 10000, 'total' => 10000, 'currency' => 'NGN', 'shipping_name' => 'Ada',
        'shipping_phone' => '08012345678', 'shipping_address' => '1 Road',
        'shipping_city' => 'Ikeja', 'shipping_state' => 'Lagos',
    ]);
    $item = OrderItem::forceCreate([
        'order_id' => $order->id, 'shop_id' => $shop->id, 'product_name' => 'Brake Pad',
        'unit_price' => 10000, 'quantity' => 1, 'line_total' => 10000, 'fulfillment_status' => $state,
    ]);
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    return [$item, $shop, $vendor];
}

it('owes a vendor only for delivered items, less commission', function () {
    config(['services.orders.commission_percent' => 5]);
    payoutItem('shipped');
    $this->getJson('/api/admin/payouts')->assertOk()->assertJsonCount(0, 'data');

    payoutItem();
    $this->getJson('/api/admin/payouts')
        ->assertJsonPath('data.0.amount', 9500)
        ->assertJsonPath('data.0.account_number', '0123456789');
});

it('pays an item out only once and tells the vendor', function () {
    Mail::fake();
    [$item, $shop, $vendor] = payoutItem();
    $body = ['shop_id' => $shop->id, 'item_ids' => [$item->id], 'amount' => 10000, 'reference' => 'TRF-1'];

    $this->postJson('/api/admin/payouts', $body)->assertCreated();
    $this->postJson('/api/admin/payouts', $body)->assertStatus(409);

    $this->getJson('/api/admin/payouts')->assertJsonCount(0, 'data')->assertJsonCount(1, 'history');
    Mail::assertSent(OrderUpdate::class, 1);
    Mail::assertSent(OrderUpdate::class, fn ($m) => $m->hasTo($vendor->email));
});

it('refuses an amount that no longer matches', function () {
    [$item, $shop] = payoutItem();

    $this->postJson('/api/admin/payouts', [
        'shop_id' => $shop->id, 'item_ids' => [$item->id], 'amount' => 9000, 'reference' => 'TRF-1',
    ])->assertStatus(409);

    expect($item->fresh()->payout_id)->toBeNull();
});

it('keeps vendors out', function () {
    [, , $vendor] = payoutItem();
    Sanctum::actingAs($vendor);

    $this->getJson('/api/admin/payouts')->assertForbidden();
});
