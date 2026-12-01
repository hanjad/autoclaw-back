<?php

use App\Mail\ShopReviewed;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('emails the vendor the result of the review', function (string $before, string $decision) {
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $vendor = User::factory()->create();
    $shop = $this->createShop($vendor, ['verification_status' => $before]);

    $payload = $decision === 'approve'
        ? ['decision' => $decision]
        : ['decision' => $decision, 'reason' => 'Documents require correction.'];

    $this->putJson("/api/admin/shops/{$shop->id}/verification", $payload)->assertOk();

    Mail::assertSent(ShopReviewed::class, fn (ShopReviewed $mail) => $mail->hasTo($vendor->email)
        && $mail->decision === $decision);
})->with([
    'approve' => [Shop::PENDING, 'approve'],
    'reject' => [Shop::PENDING, 'reject'],
    'suspend' => [Shop::APPROVED, 'suspend'],
]);

it('sends nothing when the decision is refused', function () {
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $shop = $this->createShop(User::factory()->create(), ['verification_status' => Shop::APPROVED]);

    $this->putJson("/api/admin/shops/{$shop->id}/verification", ['decision' => 'approve'])->assertUnprocessable();

    Mail::assertNothingSent();
});

it('renders the email with the reason and a link to the shop page', function () {
    $shop = new Shop(['name' => 'Ahmed Auto Parts']);

    $html = (new ShopReviewed($shop, 'reject', 'The ID photo is blurry.'))->render();

    expect($html)->toContain('Ahmed Auto Parts')
        ->toContain('The ID photo is blurry.')
        ->toContain('/vendor/shop');
});
