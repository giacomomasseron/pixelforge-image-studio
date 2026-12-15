<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pixelforge API
    |--------------------------------------------------------------------------
    |
    | Use one API key per environment: each key has its own webhook URL and
    | signing secret, and GET /v1/usage reports each key separately.
    |
    */

    'base_url' => rtrim((string) env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'), '/'),

    'api_key' => env('PIXELFORGE_API_KEY'),

    'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),

    // Webhooks signed longer ago than this are rejected, to stop replays.
    'webhook_tolerance_seconds' => 300,

    'timeout_seconds' => 15,

    /*
    |--------------------------------------------------------------------------
    | What a generation can be asked for
    |--------------------------------------------------------------------------
    */

    'sizes' => ['1024x1024', '1536x1024', '1024x1536'],

    'qualities' => ['low', 'medium', 'high'],

    'max_prompt_characters' => 4000,

    'max_reference_images' => 4,

    /*
    |--------------------------------------------------------------------------
    | Submitting and reconciling
    |--------------------------------------------------------------------------
    */

    // Pixelforge runs at most this many of our generations at once, across the whole
    // account. We hold the rest in our own queue instead of spending requests on 429s.
    'max_concurrent_generations' => (int) env('PIXELFORGE_MAX_CONCURRENT', 3),

    // Overloads and rate limits are retried with a growing delay, then we give up.
    'max_submit_attempts' => 5,

    // How long a generation may wait in our queue for a free slot before it fails.
    'submit_deadline_minutes' => 15,

    // Webhook delivery isn't guaranteed: poll a generation we haven't heard about for this long.
    'poll_after_seconds' => (int) env('PIXELFORGE_POLL_AFTER_SECONDS', 45),

    'pricing_cache_seconds' => 300,

];
