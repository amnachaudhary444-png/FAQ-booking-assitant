<?php

return [

    // Claude model and reasoning effort for chat replies.
    'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),
    'effort' => env('ASSISTANT_EFFORT', 'low'),
    'max_tokens' => (int) env('ASSISTANT_MAX_TOKENS', 4096),

    // Safety stop for the tool loop (model calls per visitor message).
    'max_tool_rounds' => 6,

    // "google" = real Google Calendar (production).
    // "fake"   = in-app calendar kept in the cache, for local demo/tests/evals.
    'calendar_driver' => env('CALENDAR_DRIVER', 'google'),

    // Optional Slack/Teams/Discord-style incoming webhook. Each callback
    // request (human handover) is POSTed here as {"text": "..."}.
    'handover_webhook_url' => env('HANDOVER_WEBHOOK_URL'),

    // Basic-auth login for /admin (appointments + callback queue).
    // Leave ADMIN_PASSWORD empty to disable the admin pages.
    'admin_user' => env('ADMIN_USER', 'admin'),
    'admin_password' => env('ADMIN_PASSWORD'),

    // Max chat messages per visitor (IP) per minute.
    'rate_limit_per_minute' => (int) env('ASSISTANT_RATE_LIMIT', 15),
];
