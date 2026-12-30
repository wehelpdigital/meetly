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
 *   mode           how it ran (App\Services\Ai\AiConnection): credits (minutes are AI credits), own (the
 *                  person's own key), local (the AI on their computer) or admin; only credits runs count
 *   bought         of its credits, how many come from packs bought (taken when the AI first answers);
 *                  the rest come from the plan's credits for the month
 *
 * Captions are runs too: subject "captions…", seconds 0, settings.kind captions.
 */
class AiClipRun extends Model
{
    /** @use HasFactory<AiClipRunFactory> */
    use HasFactory;

    /** How long a run's token may be used: a long video is read on the computer first. */
    public const HOURS = 6;

    protected $fillable = ['user_id', 'token', 'subject', 'seconds', 'minutes', 'calls', 'calls_allowed', 'answered', 'platform', 'settings', 'provider', 'mode', 'bought'];

    protected function casts(): array
    {
        return [
            'seconds' => 'integer',
            'minutes' => 'integer',
            'calls' => 'integer',
            'calls_allowed' => 'integer',
            'answered' => 'integer',
            'bought' => 'integer',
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
