<?php

namespace App\Models;

use App\Support\StreamPlatforms;
use Database\Factories\StreamDestinationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somewhere an account can go live (platform: App\Support\StreamPlatforms):
 *
 *   kind account  a Facebook Page or a YouTube channel connected through the account's own app:
 *                 Meetly makes the live video there (external_id = the Page's or channel's id)
 *   kind key      a server address and stream key copied from the platform
 *
 * Tokens and keys never go to the browser (toClient).
 */
class StreamDestination extends Model
{
    /** @use HasFactory<StreamDestinationFactory> */
    use HasFactory;

    /** How many one account may keep. */
    public const MAX_PER_ACCOUNT = 40;

    protected $fillable = [
        'user_id', 'platform', 'kind', 'name', 'external_id', 'picture_url', 'access_token', 'refresh_token',
        'token_expires_at', 'server_url', 'stream_key', 'last_error', 'last_used_at',
    ];

    protected $hidden = ['access_token', 'refresh_token', 'stream_key'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'stream_key' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isAccount(): bool
    {
        return $this->kind === 'account';
    }

    /**
     * What the meeting page reads to offer it: never a token or a key. A
     * TikTok key works for one live video, so it is asked for every time.
     *
     * @return array{id: int, platform: string, platformName: string, name: string, kind: string, picture: ?string, askKey: bool, server: ?string, privacy: bool, error: ?string}
     */
    public function toClient(): array
    {
        $askKey = $this->platform === 'tiktok';

        return [
            'id' => (int) $this->id,
            'platform' => (string) $this->platform,
            'platformName' => StreamPlatforms::name((string) $this->platform),
            'name' => (string) $this->name,
            'kind' => (string) $this->kind,
            'picture' => $this->picture_url,
            'askKey' => $askKey,
            'server' => $askKey ? $this->server_url : null,
            'privacy' => $this->platform === 'youtube' && $this->isAccount(),
            'error' => $this->last_error,
        ];
    }
}
