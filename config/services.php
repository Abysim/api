<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'flickr' => [
        'key' => env('FLICKR_KEY'),
        'hash_threshold' => env('FLICKR_PHOTO_HASH_THRESHOLD', 10),
    ],

    'ifttt' => [
        'webhook_key' => env('IFTTT_WEBHOOK_KEY'),
    ],

    'bluesky' => [
        'handle' => env('BLUESKY_HANDLE'),
        'english_handle' => env('BLUESKY_ENGLISH_HANDLE'),
    ],

    'news' => [
        'driver' => env('NEWS_DRIVER', 'newscatcher3'),
        'max_enrich' => env('NEWS_MAX_ENRICH', 30),
        'inter_species_delay' => env('NEWS_INTER_SPECIES_DELAY', 2),
        'alert_cooldown' => env('NEWS_ALERT_COOLDOWN', 3600),
    ],

    'newscatcher' => [
        'key' => env('NEWSCATCHER_KEY'),
    ],

    'newscatcher3' => [
        'key' => env('NEWSCATCHER_3_KEY'),
    ],

    'bigcats' => [
        'url' => env('BIGCATS_URL'),
        'key' => env('BIGCATS_KEY'),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        'api_endpoint' => env('OPENROUTER_API_ENDPOINT'),
        'api_timeout' => env('OPENROUTER_API_TIMEOUT', 30),
    ],

    'nebius' => [
        'api_key' => env('NEBIUS_API_KEY'),
        'api_endpoint' => env('NEBIUS_API_ENDPOINT'),
        'api_timeout' => env('NEBIUS_API_TIMEOUT', 30),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'api_endpoint' => env('GEMINI_API_ENDPOINT'),
        'api_timeout' => env('GEMINI_API_TIMEOUT', 30),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'api_endpoint' => env('ANTHROPIC_API_ENDPOINT'),
        'api_timeout' => env('ANTHROPIC_API_TIMEOUT', 30),
    ],

    // Shared bearer token for the translation-QA internal API endpoints
    // (GET/POST /api/news/{id}/translation). Same value lives in the local
    // shell env so the haiku agents can send it; never committed.
    'tqa' => [
        'token' => env('TQA_API_TOKEN'),
    ],

    'photo_filter' => [
        'token' => env('PHOTO_FILTER_API_TOKEN'),
    ],

    // MCP server OAuth: hosts allowed as redirect_uri in dynamic client registration (exact match, https only).
    'mcp' => [
        // Exact OAuth redirect URIs a client may register for /mcp (Claude's connector callbacks).
        'redirect_uris' => array_filter(explode(',', env('MCP_REDIRECT_URIS', 'https://claude.ai/api/mcp/auth_callback,https://claude.com/api/mcp/auth_callback'))),
    ],
];
