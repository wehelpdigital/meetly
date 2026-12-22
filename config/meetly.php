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

    // Going live on other platforms (App\Services\Streaming), sent by Meetly Streamer, the Windows app.
    'streaming' => [
        'facebook_version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
        // Built from resources/streamer (build.ps1); its version is in App.cs.
        'app_version' => '1.0.0',
        'app_file' => 'downloads/MeetlyStreamer.exe',
    ],

    'support_email' => env('SUPPORT_EMAIL', 'support@meetly.ph'),

    // Who sells Meetly, as customers' receipts show it (/billing/receipts/{token}); the note under the total.
    'seller' => [
        'name' => env('MEETLY_SELLER_NAME', 'Dragon Scale Web Company'),
        'address' => env('MEETLY_SELLER_ADDRESS', 'Philippines'),
        'tin' => env('MEETLY_SELLER_TIN'),
        'note' => env('MEETLY_RECEIPT_NOTE', 'This receipt confirms your payment to Meetly. It is not a BIR official receipt.'),
    ],

    // Ask new accounts to confirm their e-mail before using the app. Leave off until mail is set up
    // (MAIL_MAILER): with it off, new accounts count as verified straight away.
    'verify_email' => (bool) env('MEETLY_VERIFY_EMAIL', false),
];
