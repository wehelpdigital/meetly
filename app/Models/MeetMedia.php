<?php

namespace App\Models;

use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * One file in a user's library (port of DS AXIS's StudioMedia): a meeting
 * recording, its audio copy, an edited copy, a clip, a brand logo, a
 * presentation (kind "document": a PDF uploaded or imported from Google Slides,
 * shown on the stage by public/meet-app/js/meet-slides.js), a file
 * someone shared in a meeting's chat (kind "file", source "chat": counted in
 * the owner's storage, kept out of the Studio's pickers), a picture on a Meetly deck's
 * slide (source "deck": its path is in the deck, served by route('media.asset')), a sound made in the
 * sound editor (kind "audio", source "sound": the Studio's sound board offers it). The bytes
 * live on the media disk (local in development, the bucket in production)
 * under media/{usersId}/...; the browser always reads them through
 * route('media.file') (same origin, so canvases are never tainted).
 *
 * A video the owner put online has a shareToken: anyone with its link can
 * watch it (/v/{shareToken}) and other websites can show it
 * (/embed/v/{shareToken}); it counts toward the owner's storage like any file.
 */
class MeetMedia extends MeetModel
{
    protected $table = 'meet_media';

    public const KINDS = ['video', 'image', 'audio', 'document'];

    public const SOURCES = [
        'record' => 'Recorded', 'upload' => 'Uploaded', 'export' => 'Export', 'clip' => 'Clip',
        'edit' => 'Edited copy', 'brand' => 'Brand', 'meet' => 'Meeting', 'chat' => 'Shared in a meeting',
        'google' => 'Google Slides',
        'deck' => 'Deck picture',
        'sound' => 'My sound',
    ];

    protected $fillable = [
        'usersId', 'kind', 'source', 'name', 'path', 'mime', 'sizeBytes', 'width', 'height', 'durationMs',
        'thumbPath', 'status', 'meta', 'delete_status', 'shareToken',
    ];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
            'sizeBytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'durationMs' => 'integer',
            'meta' => 'array',
        ];
    }

    public function scopeReady($query)
    {
        return $query->where('status', 'ready');
    }

    /** The videos put online (they have a link anyone can watch). */
    public function scopeOnline($query)
    {
        return $query->whereNotNull('shareToken');
    }

    public function fileUrl(): string
    {
        return route('media.file', ['id' => $this->id]);
    }

    public function thumbUrl(): ?string
    {
        if ($this->thumbPath) {
            return route('media.file', ['id' => $this->id, 'thumb' => 1]);
        }

        return $this->kind === 'image' && $this->status === 'ready' ? $this->fileUrl() : null;
    }

    /** A link anyone can fetch for $hours (share pages, downloads). */
    public function publicUrl(int $hours = 6): string
    {
        return URL::temporarySignedRoute('media.public', now()->addHours($hours), [
            'id' => $this->id,
            'name' => Str::slug(pathinfo($this->name, PATHINFO_FILENAME) ?: 'media').'.'.$this->extension(),
        ]);
    }

    public function extension(): string
    {
        $ext = strtolower(pathinfo((string) $this->path, PATHINFO_EXTENSION));
        if ($ext !== '') {
            return $ext;
        }

        return match (true) {
            str_contains((string) $this->mime, 'mp4') => 'mp4',
            str_contains((string) $this->mime, 'webm') => 'webm',
            str_contains((string) $this->mime, 'jpeg') => 'jpg',
            str_contains((string) $this->mime, 'png') => 'png',
            str_contains((string) $this->mime, 'mpeg') => 'mp3',
            str_contains((string) $this->mime, 'ogg') => 'ogg',
            default => 'bin',
        };
    }

    public function exists(): bool
    {
        return $this->path && MediaStorage::disk()->exists($this->path);
    }

    public function durationSeconds(): ?float
    {
        return $this->durationMs ? round($this->durationMs / 1000, 2) : null;
    }

    public function humanSize(): string
    {
        return MediaStorage::humanBytes((int) $this->sizeBytes);
    }

    /** What the library and the editors' JavaScript know about a file. */
    public function toLibrary(): array
    {
        $meta = (array) $this->meta;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'source' => $this->source,
            'sourceLabel' => self::SOURCES[$this->source] ?? $this->source,
            'name' => $this->name,
            'mime' => $this->mime,
            'size' => (int) $this->sizeBytes,
            'sizeLabel' => $this->humanSize(),
            'width' => $this->width,
            'height' => $this->height,
            'duration' => $this->durationSeconds(),
            'status' => $this->status,
            'url' => $this->status === 'ready' ? $this->fileUrl() : null,
            'thumb' => $this->thumbUrl(),
            'error' => $meta['error'] ?? null,
            'createdAt' => $this->created_at?->format('M j, Y g:i A'),
        ];
    }

    /** Its page anyone with the link can watch it on, once it is online. */
    public function watchUrl(): ?string
    {
        return $this->shareToken ? route('video.show', $this->shareToken) : null;
    }

    /** The player alone, for an <iframe> on another website. */
    public function embedUrl(): ?string
    {
        return $this->shareToken ? route('video.embed', $this->shareToken) : null;
    }

    /** Its file for anyone with the link (the watch page, the player on other websites). */
    public function watchFileUrl(): ?string
    {
        return $this->shareToken ? route('video.file', $this->shareToken) : null;
    }

    /**
     * What the Recordings page's Online list knows about a video put online.
     *
     * @return array{id: int, name: string, size: int, sizeLabel: string, duration: ?float, width: ?int, height: ?int, thumb: ?string, recordingId: ?int, date: ?string, watchUrl: ?string, embedUrl: ?string, fileUrl: ?string}
     */
    public function toOnline(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'size' => (int) $this->sizeBytes,
            'sizeLabel' => $this->humanSize(),
            'duration' => $this->durationSeconds(),
            'width' => $this->width,
            'height' => $this->height,
            'thumb' => $this->thumbUrl(),
            'recordingId' => isset($this->meta['recordingId']) ? (int) $this->meta['recordingId'] : null,
            'date' => $this->created_at?->timezone('Asia/Manila')->format('M j, Y'),
            'watchUrl' => $this->watchUrl(),
            'embedUrl' => $this->embedUrl(),
            'fileUrl' => $this->watchFileUrl(),
        ];
    }

    /** The file as a download (the owner's link; same origin). */
    public function downloadUrl(): string
    {
        return route('media.file', ['id' => $this->id, 'download' => 1]);
    }

    /**
     * Takes the file out of the library for good: the row is marked deleted
     * and the bytes (and thumbnail) are removed from storage, so the plan's
     * storage is freed at once.
     */
    public function removeFromLibrary(): void
    {
        $this->forceFill(['delete_status' => 'deleted'])->save();
        MediaStorage::delete($this->path);
        MediaStorage::delete($this->thumbPath);
    }
}
