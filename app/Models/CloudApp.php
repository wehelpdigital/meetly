<?php

namespace App\Models;

use Database\Factories\CloudAppFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Meetly's own Google project or Dropbox app (provider google | dropbox),
 * set up once by an admin (/admin/cloud): every account connects its Google
 * Drive or Dropbox through it, to save its recordings there. The Google
 * project can also sign people in to Meetly (sign_in: "Sign in with Google").
 */
class CloudApp extends Model
{
    /** @use HasFactory<CloudAppFactory> */
    use HasFactory;

    protected $fillable = ['provider', 'client_id', 'client_secret', 'sign_in'];

    protected $hidden = ['client_secret'];

    protected function casts(): array
    {
        return ['client_secret' => 'encrypted', 'sign_in' => 'boolean'];
    }

    public static function for(string $provider): ?self
    {
        return self::where('provider', $provider)->first();
    }
}
