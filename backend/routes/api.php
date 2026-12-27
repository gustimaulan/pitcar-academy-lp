<?php

use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\DiscussionController;
use App\Http\Controllers\Api\DokuNotificationController;
use App\Http\Controllers\Api\KirimdevWebhookController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\LearnAiController;
use App\Http\Controllers\Api\LearnController;
use App\Http\Controllers\Api\LearnFeedbackController;
use App\Http\Controllers\Api\PurchaseFeedController;
use App\Http\Controllers\Api\VisitController;
use App\Http\Middleware\AuthenticateStudent;
use Illuminate\Support\Facades\Route;

Route::post('/leads', [LeadController::class, 'store'])
    ->middleware('throttle:leads')
    ->name('api.leads.store');

// Public social-proof feed for the sales popup. Masked data only; the
// throttle keeps scrapers from hammering it.
Route::get('/purchases/recent', [PurchaseFeedController::class, 'index'])
    ->middleware('throttle:30,1')
    ->name('api.purchases.recent');

Route::post('/checkout', [CheckoutController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('api.checkout.store');

// Own counter (third argument): without it every plain throttle shares one per-IP count,
// and a buyer polling their order status would run out of voucher checks.
Route::post('/checkout/voucher', [CheckoutController::class, 'voucher'])
    ->middleware('throttle:20,1,voucher')
    ->name('api.checkout.voucher');

Route::get('/checkout/courses/{slug}', [CheckoutController::class, 'course'])
    ->middleware('throttle:60,1')
    ->name('api.checkout.course');

Route::get('/checkout/orders/{number}', [CheckoutController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.checkout.show');

// Called by DOKU's servers, not by browsers. The signature is the gate.
Route::post('/payments/doku/notification', DokuNotificationController::class)
    ->name('api.doku.notification');

// Called by kirimdev's servers: inbound WhatsApp messages for the AI auto-reply. The HMAC signature is the gate.
Route::post('/webhooks/kirimdev', KirimdevWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('api.kirimdev.webhook');

Route::post('/checkout/orders/{number}/access', [CheckoutController::class, 'access'])
    ->middleware('throttle:20,1')
    ->name('api.checkout.access');

Route::post('/checkout/orders/{number}/password', [CheckoutController::class, 'password'])
    ->middleware('throttle:20,1')
    ->name('api.checkout.password');

Route::prefix('learn')->group(function () {
    Route::post('/login', [LearnController::class, 'login'])->middleware('throttle:20,1');
    Route::post('/login-link', [LearnController::class, 'requestLink'])->middleware('throttle:5,1');
    Route::post('/session', [LearnController::class, 'startSession'])->middleware('throttle:20,1');

    Route::middleware(AuthenticateStudent::class)->group(function () {
        Route::delete('/session', [LearnController::class, 'endSession']);
        Route::post('/password', [LearnController::class, 'changePassword'])->middleware('throttle:10,1');
        Route::get('/courses', [LearnController::class, 'courses']);
        Route::get('/courses/{slug}', [LearnController::class, 'course']);
        Route::post('/lessons/{lesson}/progress', [LearnController::class, 'progress'])->middleware('throttle:120,1');
        Route::get('/attachments/{attachment}', [LearnController::class, 'download']);
        Route::post('/courses/{slug}/review', [LearnFeedbackController::class, 'saveReview'])->middleware('throttle:10,1');
        Route::get('/requests', [LearnFeedbackController::class, 'requests']);
        Route::post('/requests', [LearnFeedbackController::class, 'storeRequest'])->middleware('throttle:5,1');

        // Class discussions.
        Route::get('/courses/{slug}/discussions', [DiscussionController::class, 'index']);
        Route::post('/courses/{slug}/discussions', [DiscussionController::class, 'store'])->middleware('throttle:6,1');
        Route::get('/discussions/{post}', [DiscussionController::class, 'show']);
        Route::post('/discussions/{post}/replies', [DiscussionController::class, 'reply'])->middleware('throttle:12,1');
        Route::post('/discussions/{post}/delete', [DiscussionController::class, 'destroy'])->middleware('throttle:20,1');
        Route::post('/discussions/{post}/report', [DiscussionController::class, 'report'])->middleware('throttle:10,1');

        // AI Pitcar Academy.
        Route::get('/courses/{slug}/ai', [LearnAiController::class, 'show']);
        Route::post('/courses/{slug}/ai', [LearnAiController::class, 'ask'])->middleware('throttle:10,1');
        Route::post('/courses/{slug}/ai/new', [LearnAiController::class, 'reset'])->middleware('throttle:10,1');
        Route::get('/courses/{slug}/ai/conversations', [LearnAiController::class, 'conversations']);
        Route::post('/courses/{slug}/ai/conversations', [LearnAiController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/courses/{slug}/ai/conversations/{conversation}', [LearnAiController::class, 'conversation'])->whereNumber('conversation');
        Route::patch('/courses/{slug}/ai/conversations/{conversation}', [LearnAiController::class, 'rename'])->whereNumber('conversation')->middleware('throttle:30,1');
        Route::delete('/courses/{slug}/ai/conversations/{conversation}', [LearnAiController::class, 'destroy'])->whereNumber('conversation')->middleware('throttle:30,1');
        Route::post('/courses/{slug}/ai/messages/{message}/motion', [LearnAiController::class, 'motion'])->whereNumber('message')->middleware('throttle:10,1');
    });
});

// Page views from the public site, for the analytics page in the admin.
Route::post('/visits', [VisitController::class, 'start'])->middleware('throttle:120,1');
Route::post('/visits/{id}/time', [VisitController::class, 'time'])->middleware('throttle:240,1');
