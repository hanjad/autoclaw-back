<?php

use App\Models\AdminInvite;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeInvite(string $email): string
{
    $token = Str::random(64);

    AdminInvite::create([
        'email' => $email,
        'token_hash' => hash('sha256', $token),
        'invited_by' => User::factory()->create(['role' => 'admin'])->id,
        'expires_at' => now()->addDay(),
    ]);

    return $token;
}

it('lets an admin invite someone who already has an account', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $person = User::factory()->create(['role' => 'user']);

    $this->postJson('/api/admin/invites', ['email' => $person->email])
        ->assertCreated()
        ->assertJsonPath('existing_user', true);

    expect(AdminInvite::where('email', $person->email)->count())->toBe(1);
});

it('refuses to invite an admin or a vendor with a shop', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    $admin = User::factory()->create(['role' => 'admin']);
    $this->postJson('/api/admin/invites', ['email' => $admin->email])->assertUnprocessable();

    $vendor = User::factory()->create(['role' => 'vendor']);
    Shop::forceCreate(['vendor_id' => $vendor->id, 'name' => 'Has Shop', 'address' => 'x', 'city' => 'x', 'state' => 'x', 'country' => 'Nigeria']);
    $this->postJson('/api/admin/invites', ['email' => $vendor->email])->assertUnprocessable();
});

it('tells the accept page whether the invited person already has an account', function () {
    $person = User::factory()->create(['role' => 'user']);

    $this->getJson('/api/admin/invites/check/' . makeInvite($person->email))
        ->assertOk()
        ->assertJsonPath('existing_user', true);

    $this->getJson('/api/admin/invites/check/' . makeInvite('brand-new@example.com'))
        ->assertOk()
        ->assertJsonPath('existing_user', false);
});

it('makes an existing user an admin when they confirm with their password', function () {
    $person = User::factory()->create(['role' => 'user', 'password' => 'Right-pass-1!']);
    $token = makeInvite($person->email);

    $this->postJson('/api/admin/invites/accept', ['token' => $token, 'password' => 'Right-pass-1!'])
        ->assertOk()
        ->assertJsonPath('user.role', 'admin')
        ->assertJsonStructure(['token']);

    expect($person->fresh()->role)->toBe('admin');
    expect(AdminInvite::first()->accepted_at)->not->toBeNull();
});

it('keeps the role when the password is wrong and locks the invite after five tries', function () {
    $person = User::factory()->create(['role' => 'user', 'password' => 'Right-pass-1!']);
    $token = makeInvite($person->email);

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/admin/invites/accept', ['token' => $token, 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'That password is not correct.');
    }

    $this->postJson('/api/admin/invites/accept', ['token' => $token, 'password' => 'Right-pass-1!'])
        ->assertStatus(429);

    expect($person->fresh()->role)->toBe('user');
});

it('still creates a brand new admin account for a new email', function () {
    $token = makeInvite('fresh@example.com');

    $this->postJson('/api/admin/invites/accept', [
        'token' => $token,
        'firstname' => 'Ada',
        'surname' => 'Obi',
        'phone' => '08031234567',
        'password' => 'StrongPass1!',
        'password_confirmation' => 'StrongPass1!',
    ])->assertCreated()->assertJsonPath('user.role', 'admin');

    expect(Hash::check('StrongPass1!', User::where('email', 'fresh@example.com')->first()->password))->toBeTrue();
});
