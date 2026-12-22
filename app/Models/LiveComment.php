<?php

namespace App\Models;

use Database\Factories\LiveCommentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment under a live video on Facebook or YouTube, read while it is live
 * (App\Services\Streaming\LiveComments).
 *
 *   target        the live video's platform entry it came from (live_streams.targets[].id)
 *   banned        it has one of the host's banned words: never on screen or in the chat
 *   product_code  it asked for a product by its code; sent: how the link went back (dm, reply), or failed
 */
class LiveComment extends Model
{
    /** @use HasFactory<LiveCommentFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'live_stream_id', 'room_id', 'platform', 'target', 'external_id', 'author', 'author_id', 'picture_url', 'body', 'banned', 'product_code', 'sent', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'live_stream_id' => 'integer',
            'room_id' => 'integer',
            'banned' => 'boolean',
            'posted_at' => 'datetime',
        ];
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(LiveStream::class, 'live_stream_id');
    }

    /**
     * What the host's pages read.
     *
     * @return array{id: int, platform: string, name: string, picture: ?string, body: string, at: ?int, hidden: bool, code: ?string, sent: ?string}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'platform' => (string) $this->platform,
            'name' => (string) $this->author,
            'picture' => $this->picture_url,
            'body' => (string) $this->body,
            'at' => ($this->posted_at ?? $this->created_at)?->getTimestampMs(),
            'hidden' => (bool) $this->banned,
            'code' => $this->product_code,
            'sent' => $this->sent,
        ];
    }
}
