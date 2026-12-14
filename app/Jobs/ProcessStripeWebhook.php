<?php

namespace App\Jobs;

use App\Billing\StripeEventHandler;
use App\Models\StripeWebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessStripeWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public function __construct(public int $webhookEventId) {}

    /** Roughly 10s, 30s, 1m, 5m, 15m: covers an out-of-order checkout event comfortably. */
    public function backoff(): array
    {
        return [10, 30, 60, 300, 900];
    }

    public function handle(StripeEventHandler $handler): void
    {
        $record = StripeWebhookEvent::findOrFail($this->webhookEventId);

        if ($record->isFinished()) {
            return;
        }

        $record->increment('attempts');

        try {
            $outcome = $handler->handle($record->payload);
        } catch (Throwable $e) {
            $record->update(['status' => StripeWebhookEvent::FAILED, 'error' => $e->getMessage()]);

            throw $e; // let the queue retry with backoff
        }

        $record->update([
            'status' => $outcome,
            'error' => null,
            'processed_at' => now(),
        ]);
    }
}
