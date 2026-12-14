# Reliable Stripe subscription webhooks in Laravel

A small Laravel 13 app that keeps local subscription state in sync with Stripe, and stays correct when webhooks arrive **twice, late, out of order, or before the user is linked**. These are the cases that break most "it mostly works" Stripe integrations.

**16 feature tests, 44 assertions, no Stripe account needed.** The tests sign payloads exactly as Stripe does, so signature verification is exercised for real.

## The problem

A typical integration handles `checkout.session.completed`, looks up the user and updates their plan inside the webhook request. In production that leads to:

| What happens | Symptom |
|---|---|
| Stripe retries a delivery (it's at-least-once) | Double-processing, duplicate rows, double emails |
| `customer.subscription.created` arrives **before** `checkout.session.completed` | "Paid but my account wasn't upgraded" |
| An older `subscription.updated` arrives after a newer one | Account flips back to `past_due` after the customer paid |
| Slow work inside the webhook request | Stripe times out and resends, which makes everything above worse |
| Unsigned or replayed requests | Anyone can upgrade an account by POSTing JSON |

## The approach

```
Stripe â”€â”€POSTâ”€â”€â–¶ /stripe/webhook
                   1. verify signature + timestamp (stripe-php)
                   2. INSERT event, unique on stripe_event_id  â—€â”€â”€ duplicates stop here
                   3. queue ProcessStripeWebhook, return 200 immediately
                              â”‚
                              â–¼
                 ProcessStripeWebhook (queued, 6 tries with backoff)
                   â€¢ skip if this event already finished
                   â€¢ StripeEventHandler applies it:
                       - match user via subscription metadata, then customer id
                       - not matchable yet? fail, and the queue retries later
                       - row lock + compare event time: older events can't win
                   â€¢ record outcome: processed / ignored / stale / failed
```

Key decisions:

- **Idempotency at two levels.** There's a unique index on the Stripe event id, so a duplicate delivery is acknowledged but not re-queued. The handler itself also only ever upserts, so even a forced re-run is harmless.
- **Order independence.** Checkout copies `user_id` into `subscription_data.metadata` (see `CheckoutSessionParams`). Every subscription event therefore identifies its user from the first delivery, without waiting for the checkout event.
- **Self-healing retries.** If an event genuinely can't be matched yet, it throws `UnresolvableStripeCustomer`. It's stored as `failed` with the reason, and the queue retries with backoff (10s â†’ 15m) until the linking event has landed.
- **No stale overwrites.** Each subscription row stores the Stripe `created` time of the last event applied. Under a row lock, anything older is recorded as `stale` and dropped.
- **Fast acknowledgement.** The request only verifies, stores and queues, so Stripe never times out.
- **Observability.** Every event is stored with its status, attempt count and last error. `php artisan stripe:retry-failed` re-queues failures after a fix, and a manual resend from the Stripe dashboard re-queues a failed event automatically.
- **API-version tolerant.** `current_period_end` is read from the subscription or its items, so it works on both older and newer Stripe API versions.

## What the tests prove

`tests/Feature/StripeWebhookEndpointTest.php`
- Rejects payloads signed with the wrong secret, and replayed requests with old timestamps
- Records and queues valid events without processing them inline
- A duplicate delivery is acknowledged but queued only once
- A redelivered event that previously failed is re-queued
- End to end: a signed `subscription.created` grants access

`tests/Feature/StripeEventProcessingTest.php`
- A subscription is matched via metadata even before checkout completes
- Without metadata, the event fails, then succeeds on retry once checkout links the customer
- An older event arriving late is marked `stale` and doesn't overwrite newer state
- Processing the same event twice changes nothing
- `deleted` and `past_due` revoke access
- Period end is read correctly from both API shapes
- Unrelated event types are recorded as `ignored`

## Run it

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan test
```

To try it against Stripe locally, set `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in `.env`, run `php artisan queue:work`, and forward events with the Stripe CLI:

```bash
stripe listen --forward-to localhost:8000/stripe/webhook
stripe trigger customer.subscription.created
```

## Where things are

- `app/Http/Controllers/StripeWebhookController.php`: verify, store, queue, respond
- `app/Jobs/ProcessStripeWebhook.php`: retries, outcome tracking
- `app/Billing/StripeEventHandler.php`: the sync logic (user matching, ordering, upserts)
- `app/Billing/CheckoutSessionParams.php`: tags checkout so every later event can be matched
- `database/migrations/`: `subscriptions`, `stripe_webhook_events`, `users.stripe_customer_id`

Built by Craig C., a UK-based senior Laravel and Vue developer.
