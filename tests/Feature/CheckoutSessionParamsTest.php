<?php

namespace Tests\Feature;

use App\Billing\CheckoutSessionParams;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutSessionParamsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_tags_both_the_session_and_the_subscription_with_the_user(): void
    {
        $user = User::factory()->create();

        $params = CheckoutSessionParams::forUser($user, 'price_pro', 'https://app.test/ok', 'https://app.test/cancel');

        $this->assertSame((string) $user->id, $params['client_reference_id']);
        $this->assertSame((string) $user->id, $params['subscription_data']['metadata']['user_id']);
        $this->assertSame($user->email, $params['customer_email']);
        $this->assertArrayNotHasKey('customer', $params);
    }

    public function test_it_reuses_an_existing_stripe_customer(): void
    {
        $user = User::factory()->create(['stripe_customer_id' => 'cus_existing']);

        $params = CheckoutSessionParams::forUser($user, 'price_pro', 'https://app.test/ok', 'https://app.test/cancel');

        $this->assertSame('cus_existing', $params['customer']);
        $this->assertArrayNotHasKey('customer_email', $params);
    }
}
