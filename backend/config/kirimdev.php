<?php

return [
    // From the kirimdev dashboard: API key and the WhatsApp number's phone_number_id.
    'api_key' => env('KIRIMDEV_API_KEY'),
    'phone_number_id' => env('KIRIMDEV_PHONE_NUMBER_ID'),
    'base_url' => rtrim((string) env('KIRIMDEV_BASE_URL', 'https://api.kirimdev.com/v1'), '/'),

    /*
     * The buyer has never chatted with us, so WhatsApp only allows a template
     * Meta has approved. Body variables, in order:
     * {{1}} first name, {{2}} class title, {{3}} login link, {{4}} link lifetime, {{5}} email.
     */
    'access_template' => env('KIRIMDEV_ACCESS_TEMPLATE', 'academy_akses_kelas'),
    'template_language' => env('KIRIMDEV_TEMPLATE_LANGUAGE', 'id'),

    /*
     * Send the access message on its own after payment. Off until the template
     * is approved and the owner switches it on; until then access goes by email,
     * and the panel's manual buttons (kirimdev or wa.me) work either way.
     */
    'access_auto' => (bool) env('KIRIMDEV_ACCESS_AUTO', false),

    // Attempts per message before the panel shows it as failed.
    'max_attempts' => 3,

    /*
     * Signing secret(s) of the webhook subscription (the `initial_secret` kirimdev
     * shows once when the subscription is created). Several secrets may be given,
     * separated by commas, while a secret is being rotated. Empty = every webhook
     * is rejected.
     */
    'webhook_secret' => env('KIRIMDEV_WEBHOOK_SECRET'),

    // A delivery signed longer ago than this is refused (replay protection). 300 s is kirimdev's own default.
    'webhook_tolerance' => (int) env('KIRIMDEV_WEBHOOK_TOLERANCE', 300),

    /*
     * AI that answers WhatsApp messages. The values here are only defaults:
     * the panel (Pengaturan > WhatsApp AI) overrides them without a deploy.
     * The switch is OFF until the owner turns it on there or sets KIRIMDEV_AI_ENABLED=true.
     */
    'ai' => [
        'enabled' => (bool) env('KIRIMDEV_AI_ENABLED', false),
        // Empty = the same model as the student tutor (AI_MODEL). A cheaper model is fine for sales chat.
        'model' => env('KIRIMDEV_AI_MODEL'),
        // Wait this long after the buyer's last message, so a burst of short messages is answered once.
        'debounce_seconds' => (int) env('KIRIMDEV_AI_DEBOUNCE', 25),
        // The AI stays quiet this many hours after someone from the team replied in that chat.
        'human_silence_hours' => (int) env('KIRIMDEV_AI_HUMAN_SILENCE_HOURS', 6),
        // Cost guards.
        'max_replies_per_day' => (int) env('KIRIMDEV_AI_MAX_REPLIES_PER_DAY', 300),
        'max_replies_per_number_per_hour' => (int) env('KIRIMDEV_AI_MAX_PER_NUMBER_HOUR', 10),
        'handoff_label' => env('KIRIMDEV_AI_HANDOFF_LABEL', 'butuh-cs'),
    ],
];
