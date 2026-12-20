<?php

/*
 * Meetly plans and credits (defaults). DS AXIS (the mother app) is the
 * authority for prices and may override any field through
 * GET /api/meetly/v1/site; the merged catalogue is App\Support\Plans and the
 * credit math is App\Support\Credits.
 *
 * What is on sale (Dec 2026):
 *
 *   Free     PHP 0: 3 people, 90-minute meetings, 500 MB storage. No webinars, no credits.
 *   Starter  PHP 200 a month / PHP 2,000 a year: 10 people, 4-hour meetings, 1 GB storage.
 *            A paid subscription unlocks webinars, credits and the paid features
 *            (App\Support\PaidFeatures: branding, join forms, reminders, webhooks,
 *            attendance exports, booking pages, more storage with credits).
 *   Credits  webinars of more than 10 people: 1 credit = 10 viewers for 1
 *            hour while the broadcast is on (the audience watches it from the
 *            media storage). Charged per second
 *            (meet_participants.livekitSeconds), kept as minutes in
 *            hour_credits and spent oldest-expiring first. Meetings stop at
 *            10 people while LiveKit is off (config('meetly.livekit.enabled'));
 *            with it on they grow to 100, at 1 credit per person for 1 hour.
 *
 * Pro and Business are retired (`active => false`): never shown or sold, but
 * the keys stay so anyone who still holds one keeps it until it ends. Hour
 * packs are retired the same way: not offered, but lots already bought still
 * count as credit minutes until they expire.
 *
 * Plan limits:
 *
 *   maxParticipants       people in one meeting (host included) without credits
 *   maxMeetingMinutes     how long one meeting may run (credit rooms: credits.maxSessionMinutes)
 *   largeRoomMinutes      LiveKit attendee-minutes included per monthly cycle (legacy plans only;
 *                         0 on every plan on sale: large rooms are paid with credits)
 *   storageMb             the library: the Studio's pictures, videos, music, logos and slides, files
 *                         shared in meetings, and older recordings uploaded before recordings stayed
 *                         on the host's computer (paid plans add more with credits: storage_packs)
 *   transcriptionMinutes  no longer used (AI transcripts are gone); kept because DS AXIS syncs it
 *   aiClips               no longer used (AI clips are gone); kept because DS AXIS syncs it
 *   watermark             recordings carry a small Meetly mark
 *
 * Cost model (Dec 2026). Meetings, LiveKit Cloud ($50/month plan + $0.0005
 * per participant-minute + about $0.12/GB): about PHP 5-6.5 per person-hour,
 * so PHP 8-10 per credit keeps a 35-60% margin before payment fees. Webinars,
 * Laravel Cloud's object storage ($0.0005 per 1,000 reads, $0.005 per 1,000
 * writes, downloads free): about PHP 22 an hour for 200 viewers (20 credits).
 */
return [

    'currency' => 'PHP',

    'standard_room_max' => 10,

    'plans' => [
        'free' => [
            'name' => 'Free',
            'tagline' => 'For quick calls with a friend or client',
            'price' => 0,
            'yearlyPrice' => 0,
            'maxParticipants' => 3,
            'maxMeetingMinutes' => 90,
            'largeRoomMinutes' => 0,
            'storageMb' => 500,
            'transcriptionMinutes' => 30,
            'aiClips' => false,
            'watermark' => true,
            'active' => true,
        ],
        'starter' => [
            'name' => 'Starter',
            'tagline' => 'For small teams, classes and coaching',
            'price' => 200,
            'yearlyPrice' => 2000,
            'maxParticipants' => 10,
            'maxMeetingMinutes' => 240,
            'largeRoomMinutes' => 0,
            'storageMb' => 1024,
            'transcriptionMinutes' => 120,
            'aiClips' => true,
            'watermark' => false,
            'active' => true,
        ],
        // Retired: never shown or sold; kept for anyone who still holds it until it ends.
        'pro' => [
            'name' => 'Pro',
            'tagline' => 'For webinars, big classes and town halls',
            'price' => 899,
            'yearlyPrice' => 8990,
            'maxParticipants' => 50,
            'maxMeetingMinutes' => 480,
            'largeRoomMinutes' => 6000,
            'storageMb' => 51200,
            'transcriptionMinutes' => 600,
            'aiClips' => true,
            'watermark' => false,
            'active' => false,
        ],
        // Retired, like Pro.
        'business' => [
            'name' => 'Business',
            'tagline' => 'For organisations running events every week',
            'price' => 2499,
            'yearlyPrice' => 24990,
            'maxParticipants' => 100,
            'maxMeetingMinutes' => 720,
            'largeRoomMinutes' => 18000,
            'storageMb' => 204800,
            'transcriptionMinutes' => 1500,
            'aiClips' => true,
            'watermark' => false,
            'active' => false,
        ],
    ],

    // Credits (App\Support\Credits): 1 credit = 1 person for 1 hour in a big meeting, or 10 webinar viewers for 1 hour.
    // DS AXIS may override enabled, price, tiers, min, max and validDays through /site.
    'credits' => [
        'enabled' => true,
        'price' => 10,
        'tiers' => [
            ['from' => 200, 'price' => 9],
            ['from' => 1000, 'price' => 8],
        ],
        'min' => 20,
        'max' => 10000,
        'validDays' => 365,
        // Up to this many people a room is peer-to-peer and never uses credits.
        'freePeople' => 10,
        // The most people a credit room may hold: a meeting (only while LiveKit is on), and a webinar (stage and audience).
        'maxPeople' => 100,
        'maxWebinarPeople' => 200,
        // Viewers one credit pays for during one hour of a webinar.
        'viewersPerCredit' => 10,
        // A room that may use credits can run this long, whatever the plan's meeting length.
        'maxSessionMinutes' => 480,
    ],

    // More storage for paid plans, paid with credits (App\Services\Usage\StorageBoosts): each pack adds its
    // space for `days` days and renews itself from the credit balance unless switched off. Cloud storage costs
    // about PHP 1 per GB a month (Cloudflare R2), so a credit (PHP 8-10) buys a lot of room.
    'storage_packs' => [
        'days' => 30,
        'packs' => [
            '5gb' => ['mb' => 5120, 'credits' => 3],
            '20gb' => ['mb' => 20480, 'credits' => 10],
            '50gb' => ['mb' => 51200, 'credits' => 20],
        ],
    ],

    // Hour packs (retired: not offered; lots already bought still count as credit minutes until they expire).
    'hour_pack' => [
        'hours' => 50,
        'price' => 399,
        'validDays' => 90,
    ],

    // Plans that may buy hour packs: none (retired).
    'hour_pack_plans' => [],
];
