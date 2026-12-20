<?php

namespace App\Models;

use Database\Factories\StreamLicenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account's licence code for Meetly Streamer, the Windows app, and the one
 * computer that uses it (App\Services\Streaming\StreamLicenses). ready_at and
 * port say Start is pressed there: the meeting page connects to
 * 127.0.0.1:port on that computer.
 */
class StreamLicense extends Model
{
    /** @use HasFactory<StreamLicenseFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'code', 'code_hash', 'token_hash', 'device_id', 'device_name', 'app_version', 'port', 'activated_at', 'ready_at'];

    protected $hidden = ['code', 'code_hash', 'token_hash'];

    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'port' => 'integer',
            'activated_at' => 'datetime',
            'ready_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A computer is signed in with this code. */
    public function isActivated(): bool
    {
        return $this->token_hash !== null;
    }

    /** Start is pressed in the app, as far as Meetly knows (a computer that lost power can't say it stopped). */
    public function isReady(): bool
    {
        return $this->isActivated() && $this->ready_at !== null && $this->port !== null;
    }
}
