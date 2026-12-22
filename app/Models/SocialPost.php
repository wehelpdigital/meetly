<?php

namespace App\Models;

use App\Support\MeetTime;
use Database\Factories\SocialPostFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something Meetly posted or scheduled on a connected Facebook Page or YouTube
 * channel (the post calendar, App\Services\Streaming\SocialPosts):
 *
 *   kind video  a video from the video editor; external_id is the platform's video id
 *   kind live   a live video made ahead for a meeting or webinar (room_id; App\Services\Streaming\LivesAhead);
 *               external_id is the broadcast (YouTube) or live video (Facebook) id
 *
 *   status      waiting     (a live: Facebook takes them only a week ahead, so Meetly makes it then)
 *               processing  the platform is still getting the video ready
 *               scheduled   it goes public (or live) at publish_at
 *               published   it is up (a video), or a live is over
 *               live        a live made ahead that the meeting is using now
 *               failed      it could not be made (error says why)
 *               deleted     gone from the platform; cancelled: the owner took it back
 *
 * where_name is the Page's or channel's name when it was posted, so a post
 * still says where it went after the Page is disconnected.
 */
class SocialPost extends Model
{
    /** @use HasFactory<SocialPostFactory> */
    use HasFactory;

    public const PLATFORMS = ['facebook', 'youtube'];

    /** What may still change on the platform, so the calendar asks about it again. */
    public const OPEN = ['processing', 'scheduled', 'live'];

    protected $fillable = [
        'user_id', 'destination_id', 'room_id', 'platform', 'kind', 'where_name', 'title', 'external_id', 'url', 'status',
        'publish_at', 'privacy', 'meta', 'error', 'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'destination_id' => 'integer',
            'room_id' => 'integer',
            'publish_at' => 'datetime',
            'checked_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(StreamDestination::class, 'destination_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'room_id');
    }

    /** Lives made ahead (or about to be) that a meeting can still use. */
    public function scopeAhead(Builder $query): Builder
    {
        return $query->where('kind', 'live')->whereIn('status', ['waiting', 'scheduled', 'failed']);
    }

    public function isVideo(): bool
    {
        return $this->kind === 'video';
    }

    /** A video waiting for its time can be moved or taken back (a live follows its meeting's time). */
    public function canChange(): bool
    {
        return $this->isVideo() && $this->status === 'scheduled' && $this->publish_at?->isFuture() && $this->destination_id !== null;
    }

    /**
     * What the post calendar shows.
     *
     * @return array<string, mixed>
     */
    public function toCalendar(): array
    {
        $at = ($this->publish_at ?? $this->created_at)?->copy()->timezone(MeetTime::HOME);

        return [
            'id' => (int) $this->id,
            'platform' => (string) $this->platform,
            'kind' => (string) $this->kind,
            'where' => (string) $this->where_name,
            'title' => (string) $this->title,
            'url' => $this->url,
            'status' => (string) $this->status,
            'statusLabel' => $this->statusLabel(),
            'day' => $at?->format('Y-m-d'),
            'time' => $at?->format('g:i A'),
            'whenLabel' => $at?->format('D, M j · g:i A'),
            'local' => $at?->format('Y-m-d\TH:i'),
            'ts' => $at?->getTimestamp(),
            'privacy' => $this->privacy,
            'error' => $this->error,
            'canChange' => $this->canChange(),
            'meetingUrl' => $this->room_id ? route('meetings.show', $this->room_id) : null,
        ];
    }

    public function statusLabel(): string
    {
        $live = $this->kind === 'live';

        return match ($this->status) {
            'waiting' => 'Made a week before',
            'uploading' => 'Uploading',
            'processing' => 'Getting ready',
            'scheduled' => $live ? 'Scheduled live' : 'Scheduled',
            'published' => $live ? 'Live is over' : 'Posted',
            'live' => 'Live now',
            'failed' => 'Not made',
            'deleted' => 'Removed',
            'cancelled' => 'Cancelled',
            default => ucfirst((string) $this->status),
        };
    }
}
