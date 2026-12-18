<?php

use App\Models\PageVisit;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pull recent Scalev orders: completed ones feed the sales popup and open the
// class in the LMS, unpaid ones go on the follow-up list. Hourly so that list
// is fresh; also runs manually via `php artisan scalev:sync-purchases`.
// No-ops gracefully when SCALEV_API_KEY is not configured.
Schedule::command('scalev:sync-purchases')->hourly()->withoutOverlapping();

// DOKU's notification is not enough on its own: virtual account payments have
// gone unannounced. Every pending order is checked with DOKU each minute, which
// opens the class soon after payment and closes orders that ran out of time.
Schedule::command('lms:settle-orders')->everyMinute()->withoutOverlapping();

// Class-access WhatsApp messages that hit a kirimdev outage or rate limit get
// another try here. The first try happens right when the payment lands.
Schedule::command('lms:send-whatsapp-access')->everyMinute()->withoutOverlapping();

// Buyers who ordered a class and never paid get an email and a WhatsApp message
// an hour and a day later. Every step and channel is off until an admin turns it
// on in Pengaturan › Follow-up pesanan belum dibayar.
Schedule::command('lms:send-unpaid-follow-ups')->everyFiveMinutes()->withoutOverlapping();

// Meta reports spend and purchases late and revises the last few days, so the
// last three days are pulled again every hour. No-ops until an admin saves the
// ad account and token (Pengaturan › Iklan Meta).
Schedule::command('meta:sync-ads --days=3')->hourly()->withoutOverlapping();

// Page views are kept 13 months, enough to compare a month with the same month last year.
Schedule::call(fn () => PageVisit::where('visit_date', '<', now()->subMonths(13)->toDateString())->delete())
    ->daily()->name('analytics:prune-visits');
