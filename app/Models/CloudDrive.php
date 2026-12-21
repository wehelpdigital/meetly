<?php

namespace App\Models;

use App\Services\Cloud\CloudSave;
use Database\Factories\CloudDriveFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Google Drive or Dropbox an account saves its recordings to (one per
 * account; connecting another replaces it). client_id is the Meetly app it
 * was connected through: when an admin changes that app, the connection goes.
 * folder_id is Google's "Meetly recordings" folder; Dropbox keeps them in the
 * app's own folder.
 */
class CloudDrive extends Model
{
    /** @use HasFactory<CloudDriveFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'provider', 'client_id', 'access_token', 'refresh_token', 'token_expires_at',
        'account_name', 'account_email', 'folder_id', 'auto_save', 'last_error', 'last_saved_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'auto_save' => 'boolean',
            'last_saved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "Google Drive" or "Dropbox". */
    public function label(): string
    {
        return CloudSave::name($this->provider);
    }

    /** Whose it is: the e-mail address, else the name. */
    public function account(): string
    {
        return (string) ($this->account_email ?: $this->account_name ?: $this->label());
    }
}
