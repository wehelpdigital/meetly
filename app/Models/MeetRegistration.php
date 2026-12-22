<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Someone who filled in a meeting's join form (or booked a time on a booking
 * page): their name, e-mail, phone, answers to the host's questions, the time
 * zone their browser said, and their personal join link (/m/{code}?r={token}).
 * remindersSent lists the reminder offsets (minutes before) already handled;
 * followUpSentAt is when the after-the-meeting e-mail went (thanks / missed you).
 */
class MeetRegistration extends Model
{
    protected $table = 'meet_registrations';

    protected $fillable = [
        'roomId', 'token', 'name', 'email', 'phone', 'answers', 'timezone', 'source', 'remindersSent', 'followUpSentAt', 'joinedAt',
        'cancelledAt', 'ip', 'userAgent',
    ];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'answers' => 'array',
            'remindersSent' => 'array',
            'followUpSentAt' => 'datetime',
            'joinedAt' => 'datetime',
            'cancelledAt' => 'datetime',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetParticipant::class, 'registrationId');
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    /** The registrant's own way in: the room link with their token (the join form is skipped, the name filled in). */
    public function joinUrl(): string
    {
        return route('room', ['code' => $this->room->code, 'r' => $this->token]);
    }

    /**
     * The answers as question => answer, in the form's order.
     *
     * @return array<string, string>
     */
    public function answerList(): array
    {
        $out = [];
        foreach ((array) $this->answers as $answer) {
            if (is_array($answer) && isset($answer['label'])) {
                $out[(string) $answer['label']] = (string) ($answer['value'] ?? '');
            }
        }

        return $out;
    }

    public function isCancelled(): bool
    {
        return $this->cancelledAt !== null;
    }
}
