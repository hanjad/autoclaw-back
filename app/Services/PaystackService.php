<?php

namespace App\Services;

use App\Exceptions\PaystackException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

// The Paystack calls the shop needs. Card details never reach our server: the buyer pays on Paystack's page.
class PaystackService
{
    public function configured(): bool
    {
        return $this->secretFor($this->mode()) !== null;
    }

    public function mode(): string { return config('services.paystack.active_mode') === 'live' ? 'live' : 'test'; }
    public function verifyFor(string $reference, string $mode): array {
        $secret = $this->secretFor($mode);
        if (!$secret) throw new PaystackException("Paystack {$mode} credentials are not configured.");
        try { $response = Http::withToken((string) $secret)->baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))->acceptJson()->timeout(15)->get('/transaction/verify/' . rawurlencode($reference)); }
        catch (ConnectionException $e) { throw new PaystackException('Paystack could not be reached.', 0, $e); }
        if (!$response->successful() || $response->json('status') !== true) throw new PaystackException('Paystack could not verify the payment.');
        return (array) $response->json('data');
    }
    public function findFor(string $reference, string $mode): ?array {
        $secret = $this->secretFor($mode);
        if (!$secret) throw new PaystackException("Paystack {$mode} credentials are not configured.");
        try { $response = Http::withToken((string) $secret)->baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))->acceptJson()->timeout(15)->get('/transaction/verify/' . rawurlencode($reference)); }
        catch (ConnectionException $e) { throw new PaystackException('Paystack could not be reached.', 0, $e); }
        if ($response->status() === 404 || ($response->status() === 400 && str_contains(strtolower((string) $response->json('message')), 'not found'))) return null;
        if (!$response->successful() || $response->json('status') !== true) throw new PaystackException('Paystack could not verify the payment.');
        return (array) $response->json('data');
    }
    public function validOrderSignature(string $payload, ?string $signature, string $mode): bool {
        if (!$signature) {
            return false;
        }

        // A shared secret may belong to the currently active Paystack mode. Still check
        // the originating mode's API key so switching modes does not strand old callbacks.
        $secrets = array_unique(array_filter([
            config("services.paystack.{$mode}_webhook_secret"),
            config('services.paystack.webhook_secret'),
            $this->secretFor($mode),
        ]));

        foreach ($secrets as $secret) {
            if (is_string($secret) && hash_equals(hash_hmac('sha512', $payload, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    // Start a payment. $amountKobo is naira x 100. Returns Paystack's data, including authorization_url.
    public function initialize(string $email, int $amountKobo, string $reference, string $callbackUrl, array $metadata = [], ?string $mode = null): array
    {
        try { $response = $this->client($mode)->post('/transaction/initialize', [
            'email' => $email,
            'amount' => $amountKobo,
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => $metadata,
        ]); } catch (ConnectionException $e) { throw new PaystackException('Paystack could not be reached.', 0, $e, true); }

        if (!$response->successful() || $response->json('status') !== true || !$response->json('data.authorization_url')) {
            throw new PaystackException('Paystack refused to start the payment: ' . $response->json('message', 'HTTP ' . $response->status()), 0, null, $response->serverError());
        }

        if (!hash_equals($reference, (string) $response->json('data.reference'))) {
            throw new PaystackException('Paystack returned a mismatched transaction reference.', 0, null, true);
        }

        return $response->json('data');
    }

    // Ask Paystack what really happened to a transaction
    public function verify(string $reference): array
    {
        try { $response = $this->client()->get('/transaction/verify/' . rawurlencode($reference)); } catch (ConnectionException $e) { throw new PaystackException('Paystack could not be reached.', 0, $e); }

        if (!$response->successful() || $response->json('status') !== true) {
            throw new PaystackException('Paystack could not verify the payment: ' . $response->json('message', 'HTTP ' . $response->status()));
        }

        return (array) $response->json('data');
    }

    // Is this webhook really from Paystack? It signs the raw body (HMAC SHA512) with your secret key.
    public function validSignature(string $payload, ?string $signature): bool
    {
        $secret = config('services.paystack.webhook_secret') ?: config('services.paystack.secret');

        if (!$secret || !$signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $payload, $secret), $signature);
    }

    private function client(?string $mode = null): PendingRequest
    {
        $secret = $this->secretFor($mode ?: $this->mode());
        if (!$secret) throw new PaystackException('Paystack credentials are not configured for this mode.');
        return Http::withToken((string) $secret)
            ->baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->acceptJson()
            ->timeout(15);
    }

    private function secretFor(string $mode): ?string
    {
        $secret = config("services.paystack.{$mode}_secret");
        if ($secret) return $secret;
        $legacy = config('services.paystack.secret');
        $prefix = $mode === 'live' ? 'sk_live_' : 'sk_test_';
        return is_string($legacy) && str_starts_with($legacy, $prefix) ? $legacy : null;
    }
}
