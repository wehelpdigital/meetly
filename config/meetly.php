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

    // AI clips in the video editor (App\Services\Ai): the keys are the operator's, set here only. Claude goes
    // first, up to the budget set in DS AXIS (Meetly > Settings > AI clips, read from GET /site with the
    // models), then Gemini. Each call has to answer inside the host's 20 s request time limit.
    'ai' => [
        'anthropic_key' => env('ANTHROPIC_API_KEY'),
        'gemini_key' => env('GEMINI_API_KEY'),
        // used until DS AXIS says otherwise
        'claude_model' => env('MEETLY_CLAUDE_MODEL', 'claude-opus-5-6'),
        'gemini_model' => env('MEETLY_GEMINI_MODEL', 'gemini-flash-latest'),
    ],

    // Going live on other platforms (App\Services\Streaming), sent by LemonJuice Streamer, the Windows app.
    'streaming' => [
        'facebook_version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
        // Built from resources/streamer (build.ps1); its version is in App.cs.
        'app_version' => '1.2.0',
        'app_file' => 'downloads/windows/MeetlyStreamer.exe',
    ],

    // Controlling someone's shared screen in a meeting (meet-remote.js), done on their Windows computer by
    // LemonJuice Remote Control. Built from resources/remote (build.ps1); its version is in App.cs.
    'remote' => [
        'app_version' => '1.0.0',
        'app_file' => 'downloads/windows/LemonJuiceRemote.exe',
    ],

    'support_email' => env('SUPPORT_EMAIL', 'support@meetly.ph'),

    // Who sells Meetly, as customers' receipts show it (/billing/receipts/{token}); the note under the total.
    'seller' => [
        'name' => env('MEETLY_SELLER_NAME', 'Dragon Scale Web Company'),
        'address' => env('MEETLY_SELLER_ADDRESS', 'Philippines'),
        'tin' => env('MEETLY_SELLER_TIN'),
        'note' => env('MEETLY_RECEIPT_NOTE', 'This receipt confirms your payment to LemonJuice.io. It is not a BIR official receipt.'),
    ],

    // Ask new accounts to confirm their e-mail before using the app. Leave off until mail is set up
    // (MAIL_MAILER): with it off, new accounts count as verified straight away.
    'verify_email' => (bool) env('MEETLY_VERIFY_EMAIL', false),
];
