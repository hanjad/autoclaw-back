<?php

use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function editableProduct(array $attributes = []): Product
{
    $vendor = User::factory()->create(['role' => 'vendor']);
    $shop = Shop::forceCreate([
        'vendor_id' => $vendor->id,
        'name' => 'Stock Shop ' . uniqid(),
        'address' => '12 Market Road',
        'city' => 'Ikeja',
        'state' => 'Lagos',
        'country' => 'Nigeria',
    ]);
    Sanctum::actingAs($vendor);

    return Product::forceCreate(array_replace([
        'shop_id' => $shop->id,
        'name' => 'Brake Pad Set',
        'brand' => 'Bosch',
        'category' => 'Brakes',
        'description' => 'Front pads',
        'initial_price' => 15000,
        'stock' => 5,
    ], $attributes));
}

it('refuses a stock edit made from a stale number', function () {
    $product = editableProduct();
    $product->forceFill(['stock' => 3])->save(); // two sold while the form was open

    $this->putJson("/api/products/{$product->id}", ['stock' => 8, 'expected_stock' => 5])
        ->assertStatus(409)
        ->assertJsonPath('current_stock', 3);

    expect($product->fresh()->stock)->toBe(3);
});

it('counts reservations when checking and saving stock', function () {
    $product = editableProduct();
    $product->forceFill(['reserved_stock' => 2])->save();

    $this->putJson("/api/products/{$product->id}", ['stock' => 10, 'expected_stock' => 3])->assertOk();

    expect($product->fresh()->stock)->toBe(12)
        ->and($product->fresh()->reserved_stock)->toBe(2);
});

it('requires expected_stock when stock is sent', function () {
    $product = editableProduct();

    $this->putJson("/api/products/{$product->id}", ['stock' => 8])
        ->assertStatus(422)
        ->assertJsonValidationErrors('expected_stock');
});

it('saves other changes without touching stock', function () {
    $product = editableProduct();

    $this->putJson("/api/products/{$product->id}", ['initial_price' => 16000])->assertOk();

    expect($product->fresh()->stock)->toBe(5);
});
