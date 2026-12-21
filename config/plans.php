<?php

/*
 * Meetly's price list (defaults). DS AXIS (the mother app) is the authority for
 * prices and may override any field through GET /api/meetly/v1/site; the merged
 * catalogue is App\Support\Plans, webinar time is App\Support\WebinarTime.
 *
 * What is on sale (since 22 Dec 2026):
 *
 *   Free          PHP 0: 1-on-1 meetings, 600 minutes a month, no limit per meeting, every feature.
 *   Starter       PHP 199 a month / PHP 1,990 a year: meetings of up to 10 people, no monthly limit.
 *   Webinar time  PHP 150 for 2 hours: up to 200 people watch a webinar inside Meetly. Anyone can buy it,
 *                 on Free too. It is a balance, kept as minutes in hour_credits and spent by the minute
 *                 while an audience bigger than the plan's own size watches (MeetMeter).
 *   Storage       more room for logos, slides, pictures and shared files, per 30 days.
 *
 * Every feature is in every plan; recordings and live streams made on Free carry a small Meetly mark.
 *
 * Pro and Business are retired (`active => false`): never shown or sold, but
 * the keys stay so anyone who still holds one keeps it until it ends. Credits
 * are retired too: what people had became webinar time of the same value.
 *
 * Plan limits:
 *
 *   maxParticipants       people in one meeting, host included
 *   maxMeetingMinutes     how long one meeting may run; a whole day (1440) is shown as "no time limit"
 *   monthlyMinutes        minutes of meeting a month while two or more people are in; 0 = no limit. A meeting
 *                         that started before they ran out can finish
 *   storageMb             the library: pictures, videos, music, logos and slides, and files shared in meetings
 *   transcriptionMinutes  no longer used (AI transcripts are gone); kept because DS AXIS syncs it
 *   aiClips               no longer used (AI clips are gone); kept because DS AXIS syncs it
 *   watermark             recordings and live streams carry a small Meetly mark
 *
 * Cost (Dec 2026): meetings connect the people in them directly, so they cost
 * next to nothing. A webinar is read from the object storage ($0.0005 per
 * 1,000 reads, $0.005 per 1,000 writes, downloads free): about PHP 22 an hour
 * for 200 viewers, against PHP 75 an hour of webinar time.
 */
return [

    'currency' => 'PHP',

    // The most people a meeting, or a webinar's stage, can hold: they are all connected to each other.
    'standard_room_max' => 10,

    'plans' => [
        'free' => [
            'name' => 'Free',
            'tagline' => 'For 1-on-1 calls with a client or friend',
            'price' => 0,
            'yearlyPrice' => 0,
            'maxParticipants' => 2,
            'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 600,
            'storageMb' => 500,
            'transcriptionMinutes' => 30,
            'aiClips' => false,
            'watermark' => true,
            'active' => true,
        ],
        'starter' => [
            'name' => 'Starter',
            'tagline' => 'For small teams, classes and coaching',
            'price' => 199,
            'yearlyPrice' => 1990,
            'maxParticipants' => 10,
            'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 0,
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
            'maxParticipants' => 10,
            'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 0,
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
            'maxParticipants' => 10,
            'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 0,
            'storageMb' => 204800,
            'transcriptionMinutes' => 1500,
            'aiClips' => true,
            'watermark' => false,
            'active' => false,
        ],
    ],

    // Free accounts made before the new price list keep the old Free limits until this day, so nobody's
    // weekly call changes without notice (Plans::freeFor; a notice on their pages says so). Manila dates.
    'early_accounts' => [
        'before' => '2026-12-22',
        'until' => '2027-01-05',
        'maxParticipants' => 3,
        'monthlyMinutes' => 0,
    ],

    // Webinar time (App\Support\WebinarTime). DS AXIS may override enabled, hours, price and validDays
    // through /site ("hourPack"); maxPacks is the most one checkout takes.
    'webinar' => [
        'enabled' => true,
        'hours' => 2,
        'price' => 150,
        'validDays' => 365,
        'maxPacks' => 50,
        // The most people in one webinar, stage and audience.
        'maxPeople' => 200,
        // A webinar can run this long: shorter than the addresses its audience reads the video from last.
        'maxSessionMinutes' => 480,
    ],

    // Extra storage (App\Services\Usage\StorageBoosts). DS AXIS may override the prices through /site ("storagePacks").
    'storage_packs' => [
        'days' => 30,
        'packs' => [
            '5gb' => ['mb' => 5120, 'price' => 30],
            '20gb' => ['mb' => 20480, 'price' => 100],
            '50gb' => ['mb' => 51200, 'price' => 200],
        ],
    ],
];
