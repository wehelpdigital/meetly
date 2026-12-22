<?php

namespace App\Models;

use App\Services\Media\MediaStorage;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * A chat message in a room: chat (text), system ("Ana joined"), file (a
 * file someone shared: body is its name, mediaId the room owner's library
 * file, downloaded through a signed link that lasts a day) or social (a
 * comment under the room's live video, source: facebook | youtube, shown in
 * the chat when the host chose so: App\Services\Streaming\LiveComments).
 */
class MeetMessage extends MeetModel
{
    protected $table = 'meet_messages';

    /** How long a shared file's download link works (hours); every poll hands out a fresh one. */
    public const FILE_LINK_HOURS = 24;

    protected $fillable = ['roomId', 'participantId', 'peerId', 'name', 'body', 'kind', 'mediaId', 'uid', 'source', 'delete_status'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'participantId' => 'integer', 'mediaId' => 'integer'];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MeetMedia::class, 'mediaId');
    }

    public function toClient(): array
    {
        $out = [
            'id' => $this->id,
            'uid' => $this->uid,
            'peerId' => $this->peerId,
            'name' => $this->name,
            'body' => $this->body,
            'kind' => $this->kind,
            'at' => $this->created_at?->getTimestampMs(),
        ];
        if ($this->kind === 'file') {
            $out['file'] = $this->fileForClient();
        }
        if ($this->kind === 'social') {
            $out['source'] = $this->source;
        }

        return $out;
    }

    /**
     * The shared file: {id, name, size, sizeLabel, mime, image, url}, or {name, removed: true} once the
     * owner deleted it.
     *
     * @return array<string, mixed>
     */
    private function fileForClient(): array
    {
        $media = $this->mediaId ? $this->media : null;
        if (! $media || $media->delete_status !== 'active' || $media->status !== 'ready') {
            return ['name' => (string) $this->body, 'removed' => true];
        }
        $ext = strtolower(pathinfo((string) $media->name, PATHINFO_EXTENSION));
        $slug = Str::slug(pathinfo((string) $media->name, PATHINFO_FILENAME)) ?: 'file';

        return [
            'id' => (int) $media->id,
            'name' => (string) $media->name,
            'size' => (int) $media->sizeBytes,
            'sizeLabel' => MediaStorage::humanBytes((int) $media->sizeBytes),
            'mime' => (string) $media->mime,
            'image' => in_array($media->mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true),
            'url' => URL::temporarySignedRoute('meet-api.file', now()->addHours(self::FILE_LINK_HOURS), [
                'id' => $media->id,
                'name' => $slug.($ext !== '' ? '.'.$ext : ''),
            ]),
        ];
    }
}
