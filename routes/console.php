<?php

use App\Jobs\ProcessStripeWebhook;
use App\Models\StripeWebhookEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('stripe:retry-failed', function () {
    $failed = StripeWebhookEvent::where('status', StripeWebhookEvent::FAILED)->get();

    $failed->each(fn (StripeWebhookEvent $event) => ProcessStripeWebhook::dispatch($event->id));

    $this->info("Re-queued {$failed->count()} failed Stripe event(s).");
})->purpose('Re-queue Stripe webhook events whose processing failed');
