<?php

namespace App\Models;

use Database\Factories\TeamMemberFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone added to a team: invited by e-mail (status invited, a link whose hash is token_hash), then joined with their
 * own LemonJuice account (status active, user_id). sections are the parts of the owner's account they may open
 * (App\Services\Teams\Teams::SECTIONS).
 */
class TeamMember extends Model
{
    /** @use HasFactory<TeamMemberFactory> */
    use HasFactory;

    public const INVITED = 'invited';

    public const ACTIVE = 'active';

    protected $fillable = ['team_id', 'user_id', 'email', 'sections', 'status', 'token_hash', 'invited_at', 'joined_at', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  Builder<TeamMember>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE)->whereNotNull('user_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE && $this->user_id !== null;
    }

    /** May they open this part of the owner's account? */
    public function may(string $section): bool
    {
        return in_array($section, (array) $this->sections, true);
    }
}
