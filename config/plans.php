<?php

/*
 * Meetly plans (defaults). DS AXIS (the mother app) is the authority for
 * prices and may override any field through GET /api/meetly/v1/site; the
 * merged catalogue is App\Support\Plans. Limits:
 *
 *   maxParticipants       people in one meeting (host included)
 *   maxMeetingMinutes     how long one meeting may run
 *   largeRoomMinutes      attendee-minutes per monthly cycle in LiveKit "large rooms"
 *                         (people x minutes). Standard rooms (<= 10 people,
 *                         peer-to-peer) never use them.
 *   storageMb             recordings + edited copies kept in the library
 *   transcriptionMinutes  AI transcripts per monthly cycle
 *
 * Cost model (Dec 2026, LiveKit Cloud "Ship": $0.0005 per participant-minute +
 * $0.12/GB downstream; large rooms publish <= 540p with simulcast and at most
 * 16 tiles): about $0.084 (~PHP 5) per attendee-hour. Worst case (every hour
 * used, all transcripts, full storage) Pro costs ~PHP 650 of PHP 899 and
 * Business ~PHP 1,940 of PHP 2,499; typical use is far below that.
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
            'maxMeetingMinutes' => 45,
            'largeRoomMinutes' => 0,
            'storageMb' => 1024,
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
            'storageMb' => 10240,
            'transcriptionMinutes' => 120,
            'aiClips' => true,
            'watermark' => false,
            'active' => true,
        ],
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
            'active' => true,
        ],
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
            'active' => true,
        ],
    ],

    // Extra large-room hours for Pro and Business.
    'hour_pack' => [
        'hours' => 50,
        'price' => 399,
        'validDays' => 90,
    ],

    // Plans that may buy hour packs.
    'hour_pack_plans' => ['pro', 'business'],
];
