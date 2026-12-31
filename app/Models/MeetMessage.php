<?php

namespace App\Models;

use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetBreakouts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * A chat message in a room: chat (text), system ("Ana joined"), file (a
 * file someone shared: body is its name, mediaId the room owner's library
 * file, downloaded through a signed link that lasts a day) or social (a
 * comment under the room's live video, source: facebook | youtube, shown in
 * the chat when the host chose so: App\Services\Streaming\LiveComments).
 *
 * A private message (toPeerId) reaches only its sender and that one person:
 * not the other hosts, not the webinar's feed, never the stage.
 *
 * Breakout rooms (App\Services\Meet\MeetBreakouts): grp is the room a message was
 * written in while they were open, and only that room reads it; "*" is a host's
 * message to every room (kind broadcast); null is the main room's.
 */
class MeetMessage extends MeetModel
{
    protected $table = 'meet_messages';

    /** How long a shared file's download link works (hours); every poll hands out a fresh one. */
    public const FILE_LINK_HOURS = 24;

    protected $fillable = ['roomId', 'participantId', 'peerId', 'toPeerId', 'toName', 'name', 'body', 'kind', 'mediaId', 'uid', 'source', 'grp', 'delete_status'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'participantId' => 'integer', 'mediaId' => 'integer'];
    }

    /** The messages $peerId may read: everyone's, and the private ones they sent or got. */
    public function scopeVisibleTo(Builder $query, string $peerId): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('toPeerId')->orWhere('toPeerId', $peerId)->orWhere('peerId', $peerId));
    }

    /**
     * What someone in breakout room $group reads (null: the main room): that room's messages and the hosts'
     * messages to every room; in a breakout room also the private ones (they are for their two people).
     */
    public function scopeInGroup(Builder $query, ?string $group): Builder
    {
        return $query->where(function (Builder $q) use ($group) {
            $q->where('grp', MeetBreakouts::EVERY_ROOM);
            if ($group === null) {
                $q->orWhereNull('grp');
            } else {
                $q->orWhere('grp', $group)->orWhere(fn (Builder $q) => $q->whereNull('grp')->whereNotNull('toPeerId'));
            }
        });
    }

    /** The messages for everyone (no private ones). */
    public function scopeForEveryone(Builder $query): Builder
    {
        return $query->whereNull('toPeerId');
    }

    public function isPrivate(): bool
    {
        return $this->toPeerId !== null;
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
        if ($this->isPrivate()) {
            $out['to'] = $this->toPeerId;
            $out['toName'] = $this->toName;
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
