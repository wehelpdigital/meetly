<?php

namespace App\Models;

use Database\Factories\StreamAppFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The account's own Facebook app or Google project (platform facebook |
 * youtube): its Pages and channels are connected through it. config_id is
 * Facebook Login for Business's "Configuration ID", when the app uses that.
 */
class StreamApp extends Model
{
    /** @use HasFactory<StreamAppFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'platform', 'client_id', 'client_secret', 'config_id'];

    protected $hidden = ['client_secret'];

    protected function casts(): array
    {
        return ['client_secret' => 'encrypted'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
