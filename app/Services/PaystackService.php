<?php

namespace App\Services;

use App\Exceptions\PaystackException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

// The Paystack calls the shop needs. Card details never reach our server: the buyer pays on Paystack's page.
class PaystackService
{
    public function configured(): bool
    {
        return (bool) config('services.paystack.secret');
    }

    // Start a payment. $amountKobo is naira x 100. Returns Paystack's data, including authorization_url.
    public function initialize(string $email, int $amountKobo, string $reference, string $callbackUrl, array $metadata = []): array
    {
        $response = $this->client()->post('/transaction/initialize', [
            'email' => $email,
            'amount' => $amountKobo,
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => $metadata,
        ]);

        if (!$response->successful() || $response->json('status') !== true || !$response->json('data.authorization_url')) {
            throw new PaystackException('Paystack refused to start the payment: ' . $response->json('message', 'HTTP ' . $response->status()));
        }

        return $response->json('data');
    }

    // Ask Paystack what really happened to a transaction
    public function verify(string $reference): array
    {
        $response = $this->client()->get('/transaction/verify/' . rawurlencode($reference));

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

    private function client(): PendingRequest
    {
        return Http::withToken((string) config('services.paystack.secret'))
            ->baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->acceptJson()
            ->timeout(15);
    }
}
