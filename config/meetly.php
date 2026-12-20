<?php

return [

    // DS AXIS, the company's admin ("mother app"): plans, payments, client registry.
    'mother' => [
        'url' => rtrim((string) env('MOTHER_API_URL', 'https://dragonscale-axis-production-3mf0e4.laravel.cloud'), '/'),
        'token' => env('MOTHER_API_TOKEN'),
        'timeout' => (int) env('MOTHER_API_TIMEOUT', 20),
        // How long the plan catalogue from GET /site is cached (seconds).
        'site_cache' => 600,
        // Accepted clock difference for signed calls (seconds).
        'max_skew' => 300,
    ],

    // LiveKit SFU for meetings of 11-100 people who all talk. Switched off since Dec 2026: a meeting holds 10 people
    // and anything bigger is a webinar, whose audience watches the broadcast. Nothing calls LiveKit while this is off,
    // even with the keys set. To bring big meetings back: LIVEKIT_ENABLED=true and the three keys; the meeting form
    // and the room follow, the marketing pages need their copy changed.
    'livekit' => [
        'enabled' => (bool) env('LIVEKIT_ENABLED', false),
        'url' => env('LIVEKIT_URL'),
        'api_key' => env('LIVEKIT_API_KEY'),
        'api_secret' => env('LIVEKIT_API_SECRET'),
        'token_ttl' => 6 * 3600,
    ],

    // Cloudflare Realtime TURN for peer-to-peer rooms behind strict firewalls.
    'turn' => [
        'key_id' => env('CLOUDFLARE_TURN_KEY_ID'),
        'api_token' => env('CLOUDFLARE_TURN_API_TOKEN'),
    ],

    // Library files (the Studio's pictures, videos and music, slides, logos, chat files): the "media" disk.
    'media' => [
        // null = the default disk (Laravel Cloud attaches the private bucket as the default disk).
        'disk' => env('MEDIA_DISK'),
        // One upload request's piece. Each must arrive within the host's request
        // time limit (20 s on Laravel Cloud), so they are small: 5 MiB on the
        // bucket (the least an S3 multipart part may be), 2 MiB on a local disk.
        'chunk_mb' => 5,
        'local_chunk_mb' => 2,
    ],

    // Going live on other platforms (App\Services\Streaming), sent by Meetly Streamer, the Windows app.
    'streaming' => [
        'facebook_version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
        // Built from resources/streamer (build.ps1); its version is in App.cs.
        'app_version' => '1.0.0',
        'app_file' => 'downloads/MeetlyStreamer.exe',
    ],

    'support_email' => env('SUPPORT_EMAIL', 'support@meetly.ph'),

    // Ask new accounts to confirm their e-mail before using the app. Leave off until mail is set up
    // (MAIL_MAILER): with it off, new accounts count as verified straight away.
    'verify_email' => (bool) env('MEETLY_VERIFY_EMAIL', false),
];
