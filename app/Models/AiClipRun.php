<?php

namespace App\Models;

use Database\Factories\AiClipRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time the AI read a video for AI clips (App\Services\Ai\AiClipFinder), from
 * the video editor:
 *
 *   token          the run's key in the browser's calls (window, pick)
 *   subject        the browser's fingerprint of the edit: read again in the same cycle, it costs no minutes
 *   seconds        how long the video is; minutes: what the run counts toward the plan's monthly minutes,
 *                  once the AI has answered it (answered: its good answers so far)
 *   calls          AI calls made so far; calls_allowed: as many as the video needs, with a few tries over
 *   platform       where the clips go (AiClipFinder::PLATFORMS); settings: their lengths, how many, the language
 *   provider       gemini once Claude failed in this run, so the rest of it does not wait on Claude again
 */
class AiClipRun extends Model
{
    /** @use HasFactory<AiClipRunFactory> */
    use HasFactory;

    /** How long a run's token may be used: a long video is read on the computer first. */
    public const HOURS = 6;

    protected $fillable = ['user_id', 'token', 'subject', 'seconds', 'minutes', 'calls', 'calls_allowed', 'answered', 'platform', 'settings', 'provider'];

    protected function casts(): array
    {
        return [
            'seconds' => 'integer',
            'minutes' => 'integer',
            'calls' => 'integer',
            'calls_allowed' => 'integer',
            'answered' => 'integer',
            'settings' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->created_at !== null && $this->created_at->greaterThan(now()->subHours(self::HOURS));
    }
}
