<?php

namespace App\Models;

use App\Jobs\FindClips;
use App\Jobs\TranscribeRecording;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A recording of a room, made in the host's browser. The video (and an
 * audio-only copy for transcription) are library files (meet_media); the
 * speaker timeline, layout, transcript, AI notes and the edit draft live here.
 */
class MeetRecording extends MeetModel
{
    protected $table = 'meet_recordings';

    protected $fillable = [
        'roomId', 'usersId', 'title', 'status', 'startedAtMs', 'durationMs', 'width', 'height', 'mediaId',
        'audioMediaId', 'speakers', 'layout', 'transcriptStatus', 'transcriptSource', 'transcript',
        'transcriptError', 'transcribedSeconds', 'transcribedAt', 'aiStatus', 'aiError', 'notes', 'isPublic',
        'publicToken', 'isIndexable', 'edit', 'editedMediaId', 'editedAt', 'episodeUsesEdit', 'error', 'delete_status',
    ];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'usersId' => 'integer',
            'startedAtMs' => 'integer',
            'durationMs' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'mediaId' => 'integer',
            'audioMediaId' => 'integer',
            'transcribedSeconds' => 'integer',
            'transcribedAt' => 'datetime',
            'isPublic' => 'boolean',
            'isIndexable' => 'boolean',
            'editedMediaId' => 'integer',
            'editedAt' => 'datetime',
            'episodeUsesEdit' => 'boolean',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MeetMedia::class, 'mediaId');
    }

    public function audioMedia(): BelongsTo
    {
        return $this->belongsTo(MeetMedia::class, 'audioMediaId');
    }

    public function editedMedia(): BelongsTo
    {
        return $this->belongsTo(MeetMedia::class, 'editedMediaId');
    }

    public function clips(): HasMany
    {
        return $this->hasMany(MeetClip::class, 'recordingId');
    }

    /** One of the JSON text columns (speakers, layout, transcript, notes, edit) as an array. */
    public function json(string $column): ?array
    {
        $raw = $this->getAttribute($column);
        if (is_array($raw)) {
            return $raw;
        }
        $value = $raw ? json_decode($raw, true) : null;

        return is_array($value) ? $value : null;
    }

    public function durationLabel(): string
    {
        $seconds = (int) round($this->durationMs / 1000);

        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    // ------------------------------------------------------------------
    // Recordings area (library, recording page, share page, transcripts)
    // ------------------------------------------------------------------

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    /** When the recording started (the browser's clock), else when its row was made. */
    public function startedAt(): ?CarbonInterface
    {
        return $this->startedAtMs > 0
            ? Carbon::createFromTimestampMs((int) $this->startedAtMs)->timezone(config('app.timezone', 'Asia/Manila'))
            : $this->created_at;
    }

    /** Is the host's browser still recording or saving it? */
    public function isSaving(): bool
    {
        return in_array($this->status, ['recording', 'saving', 'uploading'], true);
    }

    /** Is a transcript or an AI pass on its way? */
    public function isWorking(): bool
    {
        return in_array($this->transcriptStatus, ['queued', 'running'], true) || in_array($this->aiStatus, ['queued', 'running'], true);
    }

    public function isShared(): bool
    {
        return (bool) $this->isPublic && (bool) $this->publicToken;
    }

    /** The share page (/r/{token}) while sharing is on, else null. */
    public function shareUrl(): ?string
    {
        return $this->isShared() ? route('recordings.public', ['token' => $this->publicToken]) : null;
    }

    /** The share token, made the first time the owner shares (it stays the same when sharing is turned off and on). */
    public function ensurePublicToken(): string
    {
        if (! $this->publicToken) {
            do {
                $token = Str::random(32);
            } while (self::where('publicToken', $token)->exists());
            $this->publicToken = $token;
        }

        return $this->publicToken;
    }

    /**
     * Queues the transcript (App\Jobs\TranscribeRecording; recordings:run picks
     * up anything a queue worker did not). False when it is being made right now.
     * The room's recorder can call this once the video (or audio) is attached.
     */
    public function queueTranscript(): bool
    {
        if ($this->transcriptStatus === 'running') {
            return false;
        }
        $this->forceFill(['transcriptStatus' => 'queued', 'transcriptError' => null])->save();
        TranscribeRecording::dispatch($this->id);

        return true;
    }

    /** Queues the AI highlight clips + notes (App\Jobs\FindClips). False when they are being made right now. */
    public function queueAi(): bool
    {
        if ($this->aiStatus === 'running') {
            return false;
        }
        $this->forceFill(['aiStatus' => 'queued', 'aiError' => null])->save();
        FindClips::dispatch($this->id);

        return true;
    }

    /** The transcript lines ([{s, e, text, speaker, words?}]), [] when there is none. */
    public function transcriptLines(): array
    {
        return array_values(array_filter((array) ($this->json('transcript') ?: []), 'is_array'));
    }
}
