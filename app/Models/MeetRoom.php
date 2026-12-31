<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A meeting room: its link (code), title, mode, settings, engine and the live
 * stage ("scene") the host and co-hosts control. A room can be used again and
 * again (a weekly "Friday Team Sync" keeps one link).
 *
 *   mode    meeting  everyone may talk and show a camera
 *           webinar  up to 10 people on the stage talk (hosts, co-hosts and guests brought up);
 *                    everyone else is audience: they watch the broadcast the host's browser makes
 *                    (App\Services\Meet\WebinarCast), chat, react and raise a hand
 *           talk     a talk / podcast (like a meeting)
 *
 *   engine  always p2p: the people in a meeting, or on a webinar's stage, are connected to each other.
 *           (A webinar's audience is on "watch": MeetRooms::engineFor.)
 *
 *   settings.maxPeople   webinars: how many people may come in, stage and audience (up to 200); more than the
 *                        owner's plan holds needs webinar time
 *   settings.autoStage   webinars: raised hands come to the stage by themselves, in order, as seats free up
 *   settings.guestsDraw  guests may draw on the whiteboard (webinars: only people on the stage)
 *   settings.guestsFiles guests may share files in the chat (they count toward the owner's storage)
 *   settings.guestsControl guests may ask to control someone's shared screen (the person sharing still has to allow
 *                        it; their page checks this, as control goes browser to browser: meet-remote.js)
 *
 * A room can have a join form (joinForm: fields, phone, intro, redirect link),
 * e-mail reminders before a scheduled meeting (reminders: offsets in minutes, host), the host's own wording for
 * the e-mails registrants get and the ones after the meeting (emails: MeetEmails), a webhook when someone
 * registers or joins (webhookUrl + webhookSecret, last delivery in webhookLog) and bookings (bookingId: the
 * booking that made this room). The whiteboard's state is boardOn + boardOpId (the last drawing op).
 *
 * A webinar is live (webinarKind "live": the owner goes on air from the room) or pre-recorded ("recorded", paid
 * plans): videoMediaId, a video in the owner's library of videoSeconds, plays by itself at scheduledAt, for everyone
 * at the same moment, with no host needed (App\Services\Meet\RecordedWebinars).
 *
 * A room with a date can repeat (repeatRule: every day, weekday, week, 2 weeks or month, App\Services\Meet\MeetRepeats):
 * the link stays the same and scheduledAt moves on to the next date once one has passed (meet:repeats); previousAt
 * is the date before it, for the e-mails after the meeting.
 *
 * certificates: who gets a certificate of attendance once a session ends (App\Services\Certificates\Certificates).
 *
 * crm: whether the people who register or come in are kept in the owner's contacts, with which tags and fields
 * (App\Services\Crm\Crm; nothing set: they are, tagged with the room's title).
 *
 * A meeting's breakout rooms (JSON, App\Services\Meet\MeetBreakouts) are in breakout; notesAt (and notesLang, the
 * language people speak) says a host has the AI notes on (App\Services\Meet\MeetNotes). The meeting's end clears both.
 */
class MeetRoom extends MeetModel
{
    protected $table = 'meet_rooms';

    public const MODES = ['meeting' => 'Meeting', 'webinar' => 'Webinar', 'talk' => 'Talk / podcast'];

    public const ENGINES = ['p2p' => 'Direct', 'watch' => 'Webinar broadcast', 'livekit' => 'LiveKit (until Dec 2026)'];

    /** What a webinar's audience sees: the stage, live, or a video that plays by itself. */
    public const WEBINAR_KINDS = ['live' => 'Live', 'recorded' => 'Pre-recorded video'];

    public const DEFAULT_SETTINGS = [
        'lobby' => false,         // guests wait until a host lets them in
        'guestsScreen' => true,   // guests may share their screen
        'guestsSfx' => false,     // guests may play sound effects for everyone
        'guestsChat' => true,
        'maxPeople' => 10,        // webinars: stage and audience (up to 200)
        'captions' => false,      // live captions were removed (2026-12-14); kept so stored settings stay valid
        'captionLang' => 'en-US',
        'autoClips' => false,     // retired (2026-12-14): nothing is transcribed or sent to AI unless the owner asks; kept so stored settings stay valid
        'publicSeries' => false,  // the room's public episode list
        'muteOnEntry' => false,   // guests join with their microphone off
        'openFloor' => false,     // retired (2026-12-21): a webinar's stage holds 10 people; kept so stored settings stay valid
        'autoStage' => false,     // webinars: raised hands come to the stage by themselves as seats free up
        'guestsDraw' => true,     // guests may draw on the whiteboard
        'guestsFiles' => true,    // guests may share files in the chat
        'guestsUnmute' => true,   // guests may turn their microphone on (off: theirs goes off and stays off)
        'guestsCamera' => true,   // guests may turn their camera on (off: theirs goes off and stays off)
        'guestsReact' => true,    // guests may send reactions
        'guestsHand' => true,     // guests may raise their hand
        'guestsRename' => true,   // guests may change their own name
        'guestsPrivate' => true,  // guests may write privately to other guests (to the hosts they always may; not in webinars)
        'guestsAsk' => true,      // guests may send the hosts questions (Q&A)
        'guestsControl' => true,  // guests may ask to control a shared screen (whoever shares still decides)
    ];

    protected $fillable = [
        'usersId', 'code', 'title', 'description', 'mode', 'engine', 'engineAt', 'smallSince', 'passcode', 'settings',
        'scene', 'sceneVersion', 'epochMs', 'status', 'sessionId', 'lockedAt', 'scheduledAt', 'durationMinutes',
        'seriesToken', 'lastActiveAt', 'delete_status', 'joinForm', 'reminders', 'remindersSent', 'emails', 'webhookUrl',
        'webhookSecret', 'webhookLog', 'bookingId', 'boardOn', 'boardOpId', 'webinarKind', 'videoMediaId', 'videoSeconds',
        'autopilot',
        'repeatRule', 'previousAt', 'certificates', 'crm',
    ];

    protected $hidden = ['passcode', 'webhookSecret'];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
            'settings' => 'array',
            'sceneVersion' => 'integer',
            'epochMs' => 'integer',
            'sessionId' => 'integer',
            'durationMinutes' => 'integer',
            'engineAt' => 'datetime',
            'smallSince' => 'datetime',
            'lockedAt' => 'datetime',
            'notesAt' => 'datetime',
            'scheduledAt' => 'datetime',
            'lastActiveAt' => 'datetime',
            'joinForm' => 'array',
            'reminders' => 'array',
            'remindersSent' => 'array',
            'emails' => 'array',
            'webhookLog' => 'array',
            'bookingId' => 'integer',
            'boardOn' => 'boolean',
            'boardOpId' => 'integer',
            'videoMediaId' => 'integer',
            'videoSeconds' => 'integer',
            'autopilot' => 'array',
            'repeatRule' => 'array',
            'previousAt' => 'datetime',
            'certificates' => 'array',
            'crm' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetParticipant::class, 'roomId');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(MeetSession::class, 'roomId');
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(MeetRecording::class, 'roomId');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(MeetRegistration::class, 'roomId');
    }

    public function isWebinar(): bool
    {
        return $this->mode === 'webinar';
    }

    /** A webinar whose audience watches a video from the library, played by itself at the set time. */
    public function isRecordedWebinar(): bool
    {
        return $this->isWebinar() && $this->webinarKind === 'recorded';
    }

    public function isLive(): bool
    {
        return $this->status === 'live';
    }

    /**
     * The settings with every default filled in.
     *
     * @return array<string, mixed>
     */
    public function settingsArray(): array
    {
        return array_merge(self::DEFAULT_SETTINGS, array_intersect_key((array) $this->settings, self::DEFAULT_SETTINGS));
    }

    public function sceneArray(): ?array
    {
        $scene = $this->scene ? json_decode($this->scene, true) : null;

        return is_array($scene) ? $scene : null;
    }

    /** A new unguessable join code: 10 letters/digits without look-alikes. */
    public static function newCode(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }

    public static function newToken(): string
    {
        return Str::random(32);
    }

    /** The code as people read it: abc-defg-hjk. */
    public function prettyCode(): string
    {
        return substr($this->code, 0, 3).'-'.substr($this->code, 3, 4).'-'.substr($this->code, 7);
    }

    public function joinUrl(): string
    {
        return route('room', $this->code);
    }
}
