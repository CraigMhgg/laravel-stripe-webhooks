<?php

namespace Tests\Feature;

use App\Billing\UnresolvableStripeCustomer;
use App\Jobs\ProcessStripeWebhook;
use App\Models\StripeWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsStripeEvents;
use Tests\TestCase;

class StripeEventProcessingTest extends TestCase
{
    use BuildsStripeEvents, RefreshDatabase;

    private function process(array $event): StripeWebhookEvent
    {
        $record = StripeWebhookEvent::firstOrCreate(
            ['stripe_event_id' => $event['id']],
            ['type' => $event['type'], 'payload' => $event],
        );

        ProcessStripeWebhook::dispatchSync($record->id);

        return $record->fresh();
    }

    public function test_subscription_is_matched_by_metadata_even_before_checkout_completes(): void
    {
        $user = User::factory()->create(); // no stripe_customer_id yet

        $record = $this->process($this->stripeEvent('customer.subscription.created', $this->subscriptionObject([
            'metadata' => ['user_id' => (string) $user->id],
        ])));

        $this->assertSame(StripeWebhookEvent::PROCESSED, $record->status);
        $this->assertTrue($user->fresh()->isSubscribed());
    }

    public function test_an_unmatched_subscription_fails_then_succeeds_once_checkout_links_the_customer(): void
    {
        $user = User::factory()->create();
        // No metadata and no linked customer: the subscription event arrived first.
        $subscriptionEvent = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());

        try {
            $this->process($subscriptionEvent);
            $this->fail('Expected the unmatched event to fail so the queue retries it.');
        } catch (UnresolvableStripeCustomer) {
        }

        $this->assertSame(
            StripeWebhookEvent::FAILED,
            StripeWebhookEvent::where('stripe_event_id', $subscriptionEvent['id'])->value('status'),
        );
        $this->assertFalse($user->fresh()->isSubscribed());

        // The checkout event arrives and links cus_123 to the user...
        $this->process($this->stripeEvent('checkout.session.completed', $this->checkoutSessionObject($user->id)));

        // ...and the queue's retry now succeeds.
        $retried = $this->process($subscriptionEvent);

        $this->assertSame(StripeWebhookEvent::PROCESSED, $retried->status);
        $this->assertSame(2, $retried->attempts);
        $this->assertTrue($user->fresh()->isSubscribed());
    }

    public function test_an_older_event_arriving_late_does_not_overwrite_newer_state(): void
    {
        $user = User::factory()->create(['stripe_customer_id' => 'cus_123']);
        $now = now()->timestamp;

        $newer = $this->stripeEvent('customer.subscription.updated', $this->subscriptionObject(['status' => 'active']), $now);
        $older = $this->stripeEvent('customer.subscription.updated', $this->subscriptionObject(['status' => 'past_due']), $now - 60);

        $this->process($newer);
        $record = $this->process($older);

        $this->assertSame(StripeWebhookEvent::STALE, $record->status);
        $this->assertSame('active', Subscription::firstOrFail()->status);
        $this->assertTrue($user->fresh()->isSubscribed());
    }

    public function test_processing_the_same_event_twice_changes_nothing(): void
    {
        User::factory()->create(['stripe_customer_id' => 'cus_123']);
        $event = $this->stripeEvent('customer.subscription.created', $this->subscriptionObject());

        $this->process($event);
        $record = $this->process($event);

        $this->assertSame(1, $record->attempts); // second run saw it was finished and stopped
        $this->assertSame(1, Subscription::count());
    }

    public function test_a_deleted_subscription_revokes_access(): void
    {
        $user = User::factory()->create(['stripe_customer_id' => 'cus_123']);
        $now = now()->timestamp;

        $this->process($this->stripeEvent('customer.subscription.created', $this->subscriptionObject(), $now - 10));
        $this->process($this->stripeEvent('customer.subscription.deleted', $this->subscriptionObject(['status' => 'canceled']), $now));

        $this->assertSame('canceled', Subscription::firstOrFail()->status);
        $this->assertFalse($user->fresh()->isSubscribed());
    }

    public function test_past_due_subscriptions_lose_access(): void
    {
        $user = User::factory()->create(['stripe_customer_id' => 'cus_123']);

        $this->process($this->stripeEvent('customer.subscription.updated', $this->subscriptionObject(['status' => 'past_due'])));

        $this->assertFalse($user->fresh()->isSubscribed());
    }

    public function test_period_end_is_read_from_either_api_version(): void
    {
        User::factory()->create(['stripe_customer_id' => 'cus_123']);
        $legacyEnd = now()->addDays(10)->startOfSecond();

        // Older API versions put current_period_end on the subscription itself.
        $this->process($this->stripeEvent('customer.subscription.created', $this->subscriptionObject([
            'current_period_end' => $legacyEnd->timestamp,
        ])));

        $this->assertTrue(Subscription::firstOrFail()->current_period_end->equalTo($legacyEnd));
    }

    public function test_unrelated_event_types_are_recorded_as_ignored(): void
    {
        $record = $this->process($this->stripeEvent('charge.refunded', ['id' => 'ch_123', 'object' => 'charge']));

        $this->assertSame(StripeWebhookEvent::IGNORED, $record->status);
    }
}
