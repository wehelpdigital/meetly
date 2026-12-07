<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A meeting room: its link (code), title, settings, engine and the live stage
 * ("scene") the host and co-hosts control. A room can be used again and again
 * (a weekly "Friday Team Sync" keeps one link).
 *
 *   engine  p2p      standard room: peer-to-peer mesh, up to 10 people, unlimited
 *           livekit  large room: LiveKit SFU, up to the plan's max, uses large-room minutes
 */
class MeetRoom extends MeetModel
{
    protected $table = 'meet_rooms';

    public const MODES = ['meeting' => 'Meeting', 'talk' => 'Talk / podcast'];

    public const ENGINES = ['p2p' => 'Standard room', 'livekit' => 'Large room'];

    public const DEFAULT_SETTINGS = [
        'lobby' => false,         // guests wait until a host lets them in
        'guestsScreen' => true,   // guests may share their screen
        'guestsSfx' => false,     // guests may play sound effects for everyone
        'guestsChat' => true,
        'maxPeople' => 10,
        'captions' => true,       // live captions (each browser captions its own speaker)
        'captionLang' => 'en-US',
        'autoClips' => true,      // transcribe and find highlight clips after each recording
        'publicSeries' => false,  // the room's public episode list
        'muteOnEntry' => false,   // guests join with their microphone off
    ];

    protected $fillable = [
        'usersId', 'code', 'title', 'description', 'mode', 'engine', 'passcode', 'settings', 'scene', 'sceneVersion',
        'epochMs', 'status', 'sessionId', 'lockedAt', 'scheduledAt', 'durationMinutes', 'seriesToken', 'lastActiveAt',
        'delete_status',
    ];

    protected $hidden = ['passcode'];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
            'settings' => 'array',
            'sceneVersion' => 'integer',
            'epochMs' => 'integer',
            'sessionId' => 'integer',
            'durationMinutes' => 'integer',
            'lockedAt' => 'datetime',
            'scheduledAt' => 'datetime',
            'lastActiveAt' => 'datetime',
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

    public function isLarge(): bool
    {
        return $this->engine === 'livekit';
    }

    public function isLive(): bool
    {
        return $this->status === 'live';
    }

    /** The settings with every default filled in. */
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
