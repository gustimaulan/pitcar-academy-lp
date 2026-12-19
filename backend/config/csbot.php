<?php

/*
 * Pitcar CS Bot: answers social media comments and DMs of every Pitcar branch
 * through Tebar. Separate from the Pitcar Academy AI on purpose: its own key,
 * its own models, its own tables (csbot_*), its own code (app/CsBot).
 */
return [
    // Master switch. The panel (CS Bot Pitcar > Pengaturan) overrides it without a deploy.
    'enabled' => (bool) env('CSBOT_ENABLED', false),

    // The bot's own Anthropic key, so its cost is billed and capped apart from the Academy AI.
    'anthropic' => [
        'key' => env('CSBOT_ANTHROPIC_API_KEY'),
        'base_url' => env('CSBOT_ANTHROPIC_BASE_URL'),
    ],

    'models' => [
        'triage' => env('CSBOT_MODEL_TRIAGE') ?: 'claude-haiku-5-5',
        'answer' => env('CSBOT_MODEL_ANSWER') ?: 'claude-haiku-5-5',
        'technical' => env('CSBOT_MODEL_TECHNICAL') ?: 'claude-sonnet-5-5',
        // Drafts of Knowledge and promo items a person asks for from Sokasistem.
        'draft' => env('CSBOT_MODEL_DRAFT') ?: 'claude-sonnet-5-5',
    ],

    // The models a person may pick in Sokasistem (CS Bot > Pengaturan bot > Model & batas), separated by commas.
    'model_options' => array_values(array_filter(array_map('trim', explode(',', (string) (env('CSBOT_MODEL_OPTIONS') ?: 'claude-haiku-5-5,claude-sonnet-5-5,claude-opus-5-5'))))),

    // One key for "Semua workspace" with "Izinkan menulis", from the Tebar dashboard.
    'tebar' => [
        'api_key' => env('CSBOT_TEBAR_API_KEY'),
        'mcp_url' => env('CSBOT_TEBAR_MCP_URL') ?: 'https://api.tebar.app/mcp',
        'timeout' => (int) env('CSBOT_TEBAR_TIMEOUT', 30),
    ],

    // A reply goes out only when the model is at least this sure. The panel overrides it.
    'min_confidence' => (float) env('CSBOT_MIN_CONFIDENCE', 0.7),

    // Sent replies per social account per hour, so the account does not look like a spammer.
    'max_replies_per_account_per_hour' => (int) env('CSBOT_MAX_REPLIES_PER_ACCOUNT_HOUR', 30),

    // Seconds to wait before answering, picked at random between the two, so replies do not read as a bot.
    'delay' => [
        'comment' => [(int) env('CSBOT_DELAY_COMMENT_MIN', 120), (int) env('CSBOT_DELAY_COMMENT_MAX', 480)],
        'dm' => [(int) env('CSBOT_DELAY_DM_MIN', 60), (int) env('CSBOT_DELAY_DM_MAX', 180)],
    ],

    // Sokasistem (Odoo) reads and answers messages through /api/csbot/v1 with this token. Empty: the API is off.
    'desk' => ['token' => env('CSBOT_DESK_TOKEN')],

    // A message older than this many days is left alone: a late answer in public looks odd. 0 = no limit.
    'max_age_days' => (int) env('CSBOT_MAX_AGE_DAYS', 3),

    // Pages of 50 fetched per kind in one poll.
    'max_pages' => 5,

    // What the customer reads when a message is handed to the branch's CS and the model wrote nothing usable.
    'templates' => [
        'comment' => 'Mincar bantu cek dulu ya kak, nanti admin cabang hubungi via DM 🙏',
        'dm' => 'Mincar teruskan ke admin cabang dulu ya kak, mohon ditunggu sebentar 🙏',
    ],
];
