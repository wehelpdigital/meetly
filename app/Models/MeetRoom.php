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
 *   engine  the engine the room runs on NOW, decided by the server (MeetRooms::balanceEngine),
 *           never by the host: every live run starts on p2p (peer-to-peer, free, up to 10 people);
 *           a room that may use credits (settings.useCredits, a paid owner with credits) moves to
 *           livekit when the 11th person comes in, and back to p2p after 120 seconds with 10 or
 *           fewer (smallSince). Every person present spends credits while it is on livekit.
 *           A webinar always stays on p2p: only its stage is connected, the audience watches.
 *
 *   settings.useCredits  may grow past 10 people on credits (default on for webinars, off for meetings;
 *                        rooms made as v1 "large rooms" count as on)
 *   settings.maxPeople   the host's cap when useCredits is on (11–100; webinars up to 200); otherwise the plan decides
 *   settings.autoStage   webinars: raised hands come to the stage by themselves, in order, as seats free up
 *   settings.guestsDraw  guests may draw on the whiteboard (webinars: only people on the stage)
 *   settings.guestsFiles guests may share files in the chat (they count toward the owner's storage)
 *
 * Paid plans (App\Support\PaidFeatures) add a join form (joinForm: fields, phone, intro, redirect link),
 * e-mail reminders before a scheduled meeting (reminders: offsets in minutes, host), a webhook when someone
 * registers or joins (webhookUrl + webhookSecret, last delivery in webhookLog) and bookings (bookingId: the
 * booking that made this room). The whiteboard's state is boardOn + boardOpId (the last drawing op).
 */
class MeetRoom extends MeetModel
{
    protected $table = 'meet_rooms';

    public const MODES = ['meeting' => 'Meeting', 'webinar' => 'Webinar', 'talk' => 'Talk / podcast'];

    public const ENGINES = ['p2p' => 'Peer-to-peer', 'livekit' => 'LiveKit', 'watch' => 'Webinar broadcast'];

    public const DEFAULT_SETTINGS = [
        'lobby' => false,         // guests wait until a host lets them in
        'guestsScreen' => true,   // guests may share their screen
        'guestsSfx' => false,     // guests may play sound effects for everyone
        'guestsChat' => true,
        'maxPeople' => 10,        // the host's cap when useCredits is on (11–100, webinars 11–200)
        'captions' => false,      // live captions were removed (2026-12-14); kept so stored settings stay valid
        'captionLang' => 'en-US',
        'autoClips' => false,     // retired (2026-12-14): nothing is transcribed or sent to AI unless the owner asks; kept so stored settings stay valid
        'publicSeries' => false,  // the room's public episode list
        'muteOnEntry' => false,   // guests join with their microphone off
        'useCredits' => false,    // may grow past 10 people, paid with credits (webinars: on)
        'openFloor' => false,     // retired (2026-12-21): a webinar's stage holds 10 people; kept so stored settings stay valid
        'autoStage' => false,     // webinars: raised hands come to the stage by themselves as seats free up
        'guestsDraw' => true,     // guests may draw on the whiteboard
        'guestsFiles' => true,    // guests may share files in the chat
    ];

    protected $fillable = [
        'usersId', 'code', 'title', 'description', 'mode', 'engine', 'engineAt', 'smallSince', 'passcode', 'settings',
        'scene', 'sceneVersion', 'epochMs', 'status', 'sessionId', 'lockedAt', 'scheduledAt', 'durationMinutes',
        'seriesToken', 'lastActiveAt', 'delete_status', 'joinForm', 'reminders', 'remindersSent', 'webhookUrl',
        'webhookSecret', 'webhookLog', 'bookingId', 'boardOn', 'boardOpId',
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
            'scheduledAt' => 'datetime',
            'lastActiveAt' => 'datetime',
            'joinForm' => 'array',
            'reminders' => 'array',
            'remindersSent' => 'array',
            'webhookLog' => 'array',
            'bookingId' => 'integer',
            'boardOn' => 'boolean',
            'boardOpId' => 'integer',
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

    /** Running on LiveKit right now (more than 10 people, or less than 120 seconds since there were). */
    public function isLarge(): bool
    {
        return $this->engine === 'livekit';
    }

    public function isWebinar(): bool
    {
        return $this->mode === 'webinar';
    }

    public function isLive(): bool
    {
        return $this->status === 'live';
    }

    /**
     * The settings with every default filled in. A room saved before useCredits
     * existed counts as using credits when it is a webinar or was made as a
     * v1 "large room" (engine livekit).
     *
     * @return array<string, mixed>
     */
    public function settingsArray(): array
    {
        $stored = (array) $this->settings;
        $settings = array_merge(self::DEFAULT_SETTINGS, array_intersect_key($stored, self::DEFAULT_SETTINGS));
        if (! array_key_exists('useCredits', $stored)) {
            $settings['useCredits'] = $this->mode === 'webinar' || $this->engine === 'livekit';
        }

        return $settings;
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
