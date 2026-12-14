<?php

namespace App\Models;

use App\Jobs\FindClips;
use App\Jobs\SummarizeRecording;
use App\Jobs\TranscribeRecording;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A recording of a room, made in the host's browser. The video (and an
 * audio-only copy for transcription) are library files (meet_media); the
 * speaker timeline, layout, transcript, AI notes / summary and the edit draft
 * live here.
 *
 * status (the host's browser drives it, see public/meet-app/js/meet-recorder.js):
 *   recording  the browser is recording
 *   saving     stopped; the browser is finishing the file on its own disk
 *   local      saved on the host's computer only, not uploaded (yet): the host
 *              was asked whether to upload it, or an upload failed (`error`
 *              says why), or meet:prune found it stuck
 *   uploading  the host said Upload and it is on its way
 *   ready      the video is in the library
 *   failed     discarded on the host's computer, or lost
 *
 * Nothing is transcribed or sent to AI by itself: the owner asks for it (the
 * recording page's Transcribe / Find clips / Summarize, or the room's "Make an
 * AI summary after it uploads").
 */
class MeetRecording extends MeetModel
{
    public const STATUSES = ['recording', 'saving', 'local', 'uploading', 'ready', 'failed'];

    protected $table = 'meet_recordings';

    protected $fillable = [
        'roomId', 'usersId', 'title', 'status', 'startedAtMs', 'durationMs', 'width', 'height', 'mediaId',
        'audioMediaId', 'speakers', 'layout', 'transcriptStatus', 'transcriptSource', 'transcript',
        'transcriptError', 'transcribedSeconds', 'transcribedAt', 'aiStatus', 'aiError', 'summaryStatus', 'summaryError', 'notes', 'isPublic',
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

    /** Is the host's browser still recording, saving or uploading it right now? */
    public function isSaving(): bool
    {
        return in_array($this->status, ['recording', 'saving', 'uploading'], true);
    }

    /** Saved only on the host's computer: not uploaded (the host kept it there, or the upload failed). */
    public function isLocal(): bool
    {
        return $this->status === 'local';
    }

    /** Is a transcript, an AI pass or a summary on its way? */
    public function isWorking(): bool
    {
        return in_array($this->transcriptStatus, ['queued', 'running'], true)
            || in_array($this->aiStatus, ['queued', 'running'], true)
            || in_array($this->summaryStatus, ['queued', 'running'], true);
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
     * Only when the owner asks (the recording page's Transcribe).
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

    /**
     * Queues the AI summary (App\Jobs\SummarizeRecording, which makes the
     * transcript first when there is none yet). False when it is being written
     * right now. The callers check the plan (MeetPost::summaryRefusal).
     */
    public function queueSummary(): bool
    {
        if ($this->summaryStatus === 'running') {
            return false;
        }
        $fields = ['summaryStatus' => 'queued', 'summaryError' => null];
        if (! $this->hasTranscript() && ! in_array($this->transcriptStatus, ['queued', 'running'], true)) {
            // the summary's job makes it (no TranscribeRecording of its own)
            $fields += ['transcriptStatus' => 'queued', 'transcriptError' => null];
        }
        $this->forceFill($fields)->save();
        SummarizeRecording::dispatch($this->id);

        return true;
    }

    /** Is there a finished transcript with something in it? */
    public function hasTranscript(): bool
    {
        return $this->transcriptStatus === 'done' && $this->transcriptLines() !== [];
    }

    /** The transcript lines ([{s, e, text, speaker, words?}]), [] when there is none. */
    public function transcriptLines(): array
    {
        return array_values(array_filter((array) ($this->json('transcript') ?: []), 'is_array'));
    }
}
