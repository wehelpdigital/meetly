<?php

namespace App\Models;

use Database\Factories\MeetStudioPresetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A whole Studio setup an account saved to load into any of its rooms: every
 * scene with its sources and its own look, effects, music and banner, plus
 * the bumpers between scenes and the sponsors' logos. `preset` is its JSON
 * ({v, live, scenes: [{n, items, st, tin?}], sponsors?, sponsorSet?, ctas?,
 * bumpers?, bump?}, see public/meet-app/js/meet-studio.js). Library pictures
 * and videos keep their mediaId (`mid`), so a room renews their links.
 */
class MeetStudioPreset extends MeetModel
{
    /** @use HasFactory<MeetStudioPresetFactory> */
    use HasFactory;

    /** How many presets one account may keep. */
    public const MAX_PER_ACCOUNT = 30;

    protected $table = 'meet_studio_presets';

    protected $fillable = ['usersId', 'name', 'preset'];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    /**
     * What the room's Studio reads: {id, name, scenes (how many), preset, updatedAt}.
     *
     * @return array{id: int, name: string, scenes: int, preset: mixed, updatedAt: ?string}
     */
    public function toClient(): array
    {
        $preset = json_decode((string) $this->preset, false, 64);

        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'scenes' => is_object($preset) && is_array($preset->scenes ?? null) ? count($preset->scenes) : 0,
            'preset' => $preset,
            'updatedAt' => $this->updated_at?->format('M j, Y g:i A'),
        ];
    }
}
