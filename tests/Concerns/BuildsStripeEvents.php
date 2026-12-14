<?php

namespace Tests\Concerns;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Builds Stripe-shaped event payloads and signs them exactly as Stripe does
 * (HMAC-SHA256 of "timestamp.payload"), so tests exercise real signature
 * verification without a Stripe account or network access.
 */
trait BuildsStripeEvents
{
    protected function stripeEvent(string $type, array $object, ?int $created = null, ?string $id = null): array
    {
        return [
            'id' => $id ?? 'evt_'.Str::random(24),
            'object' => 'event',
            'api_version' => '2025-03-31.basil',
            'created' => $created ?? now()->timestamp,
            'livemode' => false,
            'type' => $type,
            'data' => ['object' => $object],
        ];
    }

    protected function subscriptionObject(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'sub_123',
            'object' => 'subscription',
            'customer' => 'cus_123',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => ['data' => [[
                'price' => ['id' => 'price_pro_monthly'],
                'current_period_end' => now()->addMonth()->timestamp,
            ]]],
        ], $overrides);
    }

    protected function checkoutSessionObject(int $userId, string $customer = 'cus_123'): array
    {
        return [
            'id' => 'cs_test_123',
            'object' => 'checkout.session',
            'client_reference_id' => (string) $userId,
            'customer' => $customer,
            'subscription' => 'sub_123',
            'mode' => 'subscription',
        ];
    }

    protected function signature(string $payload, string $secret = 'whsec_test_secret', ?int $time = null): string
    {
        $time ??= time();

        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$payload}", $secret);
    }

    protected function postStripeEvent(array $event, ?string $signature = null): TestResponse
    {
        $payload = json_encode($event);

        return $this->call('POST', '/stripe/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature ?? $this->signature($payload),
        ], content: $payload);
    }
}
