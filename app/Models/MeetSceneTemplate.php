<?php

namespace App\Models;

use Database\Factories\MeetSceneTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scene an account saved in the room's Studio to reuse in its other rooms:
 * a name and the scene's JSON ({n, items: [...]}, the format in
 * public/meet-app/js/meet-scenes.js). Library pictures and clips keep their
 * mediaId (`mid`), so the room asks for fresh links when the template is used.
 */
class MeetSceneTemplate extends MeetModel
{
    /** @use HasFactory<MeetSceneTemplateFactory> */
    use HasFactory;

    /** How many templates one account may keep. */
    public const MAX_PER_ACCOUNT = 50;

    protected $table = 'meet_scene_templates';

    protected $fillable = ['usersId', 'name', 'scene'];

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
     * What the room's Studio reads: {id, name, scene, updatedAt}.
     *
     * @return array{id: int, name: string, scene: mixed, updatedAt: ?string}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'scene' => json_decode((string) $this->scene, false, 64),
            'updatedAt' => $this->updated_at?->format('M j, Y g:i A'),
        ];
    }
}
