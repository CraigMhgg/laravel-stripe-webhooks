<?php

namespace App\Billing;

use App\Models\StripeWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies a verified Stripe event (as a decoded array) to local state.
 *
 * Every branch is idempotent: running the same event twice leaves the
 * database exactly as running it once.
 */
class StripeEventHandler
{
    private const SUBSCRIPTION_EVENTS = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
    ];

    /** @return string one of the StripeWebhookEvent final statuses */
    public function handle(array $event): string
    {
        $type = $event['type'] ?? '';

        if ($type === 'checkout.session.completed') {
            return $this->linkCustomer($event['data']['object']);
        }

        if (in_array($type, self::SUBSCRIPTION_EVENTS, true)) {
            return $this->syncSubscription($event);
        }

        return StripeWebhookEvent::IGNORED;
    }

    /** Checkout tells us which Stripe customer belongs to which user. */
    private function linkCustomer(array $session): string
    {
        $user = User::find($session['client_reference_id'] ?? null);

        if (! $user) {
            throw new UnresolvableStripeCustomer(
                "Checkout session {$session['id']} has no matching user."
            );
        }

        if (! empty($session['customer']) && $user->stripe_customer_id !== $session['customer']) {
            $user->forceFill(['stripe_customer_id' => $session['customer']])->save();
        }

        return StripeWebhookEvent::PROCESSED;
    }

    private function syncSubscription(array $event): string
    {
        $sub = $event['data']['object'];
        $user = $this->resolveUser($sub);
        $eventTime = Carbon::createFromTimestamp($event['created']);

        return DB::transaction(function () use ($event, $sub, $user, $eventTime) {
            $existing = Subscription::where('stripe_subscription_id', $sub['id'])
                ->lockForUpdate()
                ->first();

            // Stripe may deliver an older event after a newer one. Never let it win.
            if ($existing?->last_event_at && $existing->last_event_at->gt($eventTime)) {
                return StripeWebhookEvent::STALE;
            }

            $status = $event['type'] === 'customer.subscription.deleted'
                ? 'canceled'
                : $sub['status'];

            Subscription::updateOrCreate(
                ['stripe_subscription_id' => $sub['id']],
                [
                    'user_id' => $user->id,
                    'stripe_price_id' => Arr::get($sub, 'items.data.0.price.id'),
                    'status' => $status,
                    'cancel_at_period_end' => (bool) ($sub['cancel_at_period_end'] ?? false),
                    'current_period_end' => $this->periodEnd($sub),
                    'last_event_at' => $eventTime,
                ],
            );

            return StripeWebhookEvent::PROCESSED;
        });
    }

    /**
     * Prefer the user id we put in subscription metadata at checkout: it's present
     * from the very first subscription event, even if checkout.session.completed
     * hasn't arrived yet. Fall back to the linked Stripe customer id.
     */
    private function resolveUser(array $sub): User
    {
        $userId = Arr::get($sub, 'metadata.user_id');
        $user = $userId ? User::find($userId) : null;

        $user ??= User::where('stripe_customer_id', $sub['customer'] ?? null)->first();

        if (! $user) {
            throw new UnresolvableStripeCustomer(
                "Subscription {$sub['id']} (customer {$sub['customer']}) has no matching user yet."
            );
        }

        if (! $user->stripe_customer_id && ! empty($sub['customer'])) {
            $user->forceFill(['stripe_customer_id' => $sub['customer']])->save();
        }

        return $user;
    }

    /** Newer Stripe API versions moved current_period_end onto subscription items. */
    private function periodEnd(array $sub): ?Carbon
    {
        $timestamp = $sub['current_period_end']
            ?? Arr::get($sub, 'items.data.0.current_period_end');

        return $timestamp ? Carbon::createFromTimestamp($timestamp) : null;
    }
}
