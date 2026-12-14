<?php

use App\Http\Controllers\StripeWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// CSRF is skipped for this route in bootstrap/app.php: Stripe signs the payload instead.
Route::post('/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');
