<?php

namespace App\Billing;

use App\Models\User;

/**
 * Builds the params for Stripe Checkout so that every later webhook can be
 * matched back to the user, whatever order the events arrive in.
 *
 * Usage: $stripe->checkout->sessions->create(CheckoutSessionParams::forUser(...));
 */
class CheckoutSessionParams
{
    public static function forUser(User $user, string $priceId, string $successUrl, string $cancelUrl): array
    {
        $params = [
            'mode' => 'subscription',
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            // Identifies the user on checkout.session.completed.
            'client_reference_id' => (string) $user->id,
            // Copied onto the subscription itself, so customer.subscription.* events
            // can be matched even if they arrive before checkout.session.completed.
            'subscription_data' => ['metadata' => ['user_id' => (string) $user->id]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ];

        // Reuse the existing Stripe customer, so one user never ends up with two.
        if ($user->stripe_customer_id) {
            $params['customer'] = $user->stripe_customer_id;
        } else {
            $params['customer_email'] = $user->email;
        }

        return $params;
    }
}
