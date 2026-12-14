<?php

namespace App\Billing;

use RuntimeException;

/**
 * Thrown when an event can't yet be matched to a local user.
 *
 * Usually temporary: Stripe doesn't guarantee delivery order, so a subscription
 * event can arrive before the checkout event that links the customer to the user.
 * The job retries with backoff, and the event is processed once the link exists.
 */
class UnresolvableStripeCustomer extends RuntimeException {}
