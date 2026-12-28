<?php

namespace App\Models;

use Database\Factories\CrmTagFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One of the account's contact tags, with its colour (COLORS). A meeting or booking page can put tags on the
 * people it saves (App\Services\Crm\Crm), and the owner puts them on by hand.
 */
class CrmTag extends Model
{
    /** @use HasFactory<CrmTagFactory> */
    use HasFactory;

    /** colour => its name (the badge's classes are in components/crm/tag.blade.php, where Tailwind finds them) */
    public const COLORS = [
        'lemon' => 'Lemon',
        'leaf' => 'Leaf',
        'sky' => 'Sky',
        'violet' => 'Violet',
        'rose' => 'Rose',
        'orange' => 'Orange',
        'teal' => 'Teal',
        'ink' => 'Grey',
    ];

    /** A tag's name is at most this long. */
    public const MAX_NAME = 60;

    /** One account keeps at most this many tags. */
    public const MAX_PER_ACCOUNT = 500;

    protected $fillable = ['user_id', 'name', 'color'];

    protected function casts(): array
    {
        return ['user_id' => 'integer'];
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(CrmContact::class, 'crm_contact_tag', 'tag_id', 'contact_id')->withPivot(['auto', 'room_id', 'created_at']);
    }

    /** @return array{id: int, name: string, color: string} */
    public function toClient(): array
    {
        return ['id' => (int) $this->id, 'name' => (string) $this->name, 'color' => (string) $this->color];
    }
}
