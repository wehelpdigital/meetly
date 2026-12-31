<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account's team (team accounts, App\Services\Teams\Teams): the people its owner added, who switch to the account
 * to work in it. One per owner; it stays when the upgrade ends (its members just can't switch to it until it is
 * paid for again: the owner's team_ends_at).
 */
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    protected $fillable = ['owner_id', 'name'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(TeamMember::class);
    }

    /** Are its team accounts paid for, and is the owner's account in good standing? */
    public function isRunning(): bool
    {
        $owner = $this->owner;

        return $owner !== null && ! $owner->isSuspended() && $owner->team_ends_at?->isFuture() === true;
    }
}
