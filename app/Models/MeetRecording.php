<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recording of a room, made in the host's browser and saved on the host's
 * computer, in the folder chosen there: Meetly keeps this row (title, length,
 * speaker timeline, layout) so the Recordings page lists it, never the video.
 *
 * status (the host's browser drives it, see public/meet-app/js/meet-recorder.js):
 *   recording  the browser is recording
 *   saving     stopped; the browser is finishing the file on its own disk
 *   local      saved on the host's computer (`error` says why when it is not in
 *              its folder yet), or meet:prune found it stuck
 *   uploading  (older recordings) an upload was on its way
 *   ready      (older recordings) uploaded before recordings stayed on the
 *              host's computer: mediaId was its video in the library
 *   failed     discarded on the host's computer, or lost
 *
 * The transcript, AI notes / summary, clip, share and edit columns are from
 * those older recordings' features, which are gone.
 *
 * cloud* columns: its copy in the host's Google Drive or Dropbox, sent from the
 * host's browser (App\Services\Cloud\CloudSave): cloudStatus uploading | saved | failed.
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
            'cloudBytes' => 'integer',
            'cloudSavedAt' => 'datetime',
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
    // The Recordings page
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
}
