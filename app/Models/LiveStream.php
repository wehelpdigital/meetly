<?php

namespace App\Models;

use Database\Factories\LiveStreamFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One live video from a meeting (App\Services\Streaming\LiveStreams).
 *
 *   status   starting (made, the Windows app has not taken it yet) → live → ended;
 *            failed when no platform could be started
 *   targets  encrypted list, one per platform: {id, destinationId, platform, name, server, key,
 *            broadcastId, watchUrl, status, error}; server and key are removed when it ends
 *   seen_at  the app's last report (meet:prune ends a live video nobody reports on)
 *
 * Its comments on Facebook and YouTube (App\Services\Streaming\LiveComments, live_comments):
 *   chat_state       per platform entry (targets[].id): where reading got to, when to read again, its last problem
 *   chat_checked_at  the last time they were read
 *   viewers          per platform entry: {now, peak} people watching there
 */
class LiveStream extends Model
{
    /** @use HasFactory<LiveStreamFactory> */
    use HasFactory;

    public const PRIVACY = ['public', 'unlisted', 'private'];

    protected $fillable = [
        'user_id', 'room_id', 'title', 'description', 'privacy', 'status', 'ticket_hash', 'targets', 'started_at', 'ended_at', 'seen_at',
        'chat_state', 'chat_checked_at', 'viewers',
    ];

    protected $hidden = ['ticket_hash', 'targets', 'chat_state'];

    protected function casts(): array
    {
        return [
            'room_id' => 'integer',
            'targets' => 'encrypted:array',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'seen_at' => 'datetime',
            'chat_state' => 'array',
            'chat_checked_at' => 'datetime',
            'viewers' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'room_id');
    }

    public function scopeRunning(Builder $query): Builder
    {
        return $query->whereIn('status', ['starting', 'live']);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['starting', 'live'], true);
    }

    /**
     * What the host's page reads: never a server address or a key.
     *
     * @return array{id: int, status: string, title: string, startedAt: ?int, targets: list<array{id: string, platform: string, name: string, status: string, error: ?string, watchUrl: ?string}>}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'status' => (string) $this->status,
            'title' => (string) $this->title,
            'startedAt' => $this->started_at?->getTimestampMs(),
            'targets' => array_map(fn (array $t) => [
                'id' => (string) $t['id'],
                'platform' => (string) $t['platform'],
                'name' => (string) $t['name'],
                'status' => (string) $t['status'],
                'error' => $t['error'] ?? null,
                'watchUrl' => $t['watchUrl'] ?? null,
            ], array_values($this->targets ?? [])),
        ];
    }
}
