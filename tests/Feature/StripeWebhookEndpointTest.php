<?php

namespace Tests\Feature;

use App\Jobs\ProcessStripeWebhook;
use App\Models\StripeWebhookEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsStripeEvents;
use Tests\TestCase;

class StripeWebhookEndpointTest extends TestCase
{
    use BuildsStripeEvents, RefreshDatabase;

    public function test_it_rejects_a_payload_signed_with_the_wrong_secret(): void
    {
        Queue::fake();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());
        $badSignature = $this->signature(json_encode($event), 'whsec_attacker');

        $this->postStripeEvent($event, $badSignature)->assertStatus(400);

        $this->assertDatabaseCount('stripe_webhook_events', 0);
        Queue::assertNothingPushed();
    }

    public function test_it_rejects_a_replayed_request_with_an_old_timestamp(): void
    {
        Queue::fake();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());
        $oldSignature = $this->signature(json_encode($event), time: time() - 3600);

        $this->postStripeEvent($event, $oldSignature)->assertStatus(400);

        Queue::assertNothingPushed();
    }

    public function test_a_valid_event_is_recorded_and_queued_without_processing_inline(): void
    {
        Queue::fake();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());

        $this->postStripeEvent($event)->assertOk()->assertJson(['status' => 'queued']);

        $this->assertDatabaseHas('stripe_webhook_events', [
            'stripe_event_id' => $event['id'],
            'status' => StripeWebhookEvent::PENDING,
        ]);
        Queue::assertPushed(ProcessStripeWebhook::class, 1);
    }

    public function test_a_duplicate_delivery_is_acknowledged_but_only_queued_once(): void
    {
        Queue::fake();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());

        $this->postStripeEvent($event)->assertOk();
        $this->postStripeEvent($event)->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertDatabaseCount('stripe_webhook_events', 1);
        Queue::assertPushed(ProcessStripeWebhook::class, 1);
    }

    public function test_a_redelivered_event_that_previously_failed_is_requeued(): void
    {
        Queue::fake();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());
        $this->postStripeEvent($event);
        StripeWebhookEvent::where('stripe_event_id', $event['id'])->update(['status' => StripeWebhookEvent::FAILED]);

        $this->postStripeEvent($event)->assertOk()->assertJson(['status' => 'requeued']);

        Queue::assertPushed(ProcessStripeWebhook::class, 2);
    }

    public function test_end_to_end_a_new_subscription_grants_access(): void
    {
        // phpunit.xml runs the queue synchronously, so this goes all the way through.
        $user = User::factory()->create();
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject([
            'metadata' => ['user_id' => (string) $user->id],
        ]));

        $this->postStripeEvent($event)->assertOk();

        $this->assertTrue($user->fresh()->isSubscribed());
        $this->assertSame('cus_123', $user->fresh()->stripe_customer_id);
        $this->assertDatabaseHas('stripe_webhook_events', [
            'stripe_event_id' => $event['id'],
            'status' => StripeWebhookEvent::PROCESSED,
            'attempts' => 1,
        ]);
    }
}
