<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessStripeWebhook;
use App\Models\StripeWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Verify, record, queue, respond. No business logic runs in the request,
 * so Stripe gets a fast 2xx and slow work can't cause timeouts and resends.
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->getContent();

        try {
            $event = Webhook::constructEvent(
                $payload,
                $request->header('Stripe-Signature', ''),
                config('services.stripe.webhook_secret'),
            );
        } catch (UnexpectedValueException|SignatureVerificationException) {
            return response()->json(['error' => 'Invalid payload or signature.'], 400);
        }

        try {
            $record = StripeWebhookEvent::create([
                'stripe_event_id' => $event->id,
                'type' => $event->type,
                'payload' => json_decode($payload, true),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->duplicate($event->id);
        }

        ProcessStripeWebhook::dispatch($record->id);

        return response()->json(['status' => 'queued']);
    }

    /**
     * A repeat delivery of an event we already have. Acknowledge it, and only
     * re-queue it if our earlier attempts gave up (for example, a manual resend
     * from the Stripe dashboard after fixing a bug).
     */
    private function duplicate(string $stripeEventId): JsonResponse
    {
        $record = StripeWebhookEvent::where('stripe_event_id', $stripeEventId)->firstOrFail();

        if ($record->status === StripeWebhookEvent::FAILED) {
            ProcessStripeWebhook::dispatch($record->id);

            return response()->json(['status' => 'requeued']);
        }

        return response()->json(['status' => 'duplicate']);
    }
}
