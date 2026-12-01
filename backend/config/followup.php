<?php

return [
    // Minutes after the order before each step becomes due.
    'due_minutes' => [
        '1h' => (int) env('FOLLOWUP_1H_MINUTES', 60),
        '1d' => (int) env('FOLLOWUP_1D_MINUTES', 24 * 60),
    ],

    // An order older than this is never followed up automatically; a late message reads like spam.
    'max_age_hours' => (int) env('FOLLOWUP_MAX_AGE_HOURS', 72),

    // Default WhatsApp template names; the admin can change them in Pengaturan.
    // Definitions to submit to Meta are in docs/followup-whatsapp-templates.md.
    'templates' => [
        '1h' => env('FOLLOWUP_TEMPLATE_1H', 'academy_pesanan_1jam'),
        '1d' => env('FOLLOWUP_TEMPLATE_1D', 'academy_pesanan_1hari'),
        '1d_voucher' => env('FOLLOWUP_TEMPLATE_1D_VOUCHER', 'academy_pesanan_1hari_voucher'),
    ],

    // The team's WhatsApp for "butuh bantuan" in the email. Same number as the landing site's contact.
    'help_whatsapp' => env('FOLLOWUP_HELP_WHATSAPP', '6285190950381'),

    // Attempts per message before the panel shows it as failed.
    'max_attempts' => 3,

    // Bulk sends from the order list: a buyer is not messaged on the same channel twice within this many hours.
    'bulk_cooldown_hours' => (int) env('FOLLOWUP_BULK_COOLDOWN_HOURS', 24),

    // Most orders one bulk send may take, so a mis-click cannot message the whole history.
    'bulk_max_orders' => 300,
];
