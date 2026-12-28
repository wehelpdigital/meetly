<?php

namespace App\Models;

use Database\Factories\CrmContactFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the host's contacts (CRM): someone who registered for, booked or came to their meetings and webinars,
 * or who was added by hand or from a spreadsheet. The e-mail (lower case) finds the same person again, so one
 * account has one contact per e-mail (App\Services\Crm\Crm::remember merges into it and never wipes anything).
 *
 *   fields         contact field key (crm_fields.key) => value, most kept from join-form answers
 *   source         where they first came from: form (a meeting's join form), webinar (a webinar's), booking,
 *                  join (signed in to LemonJuice when they joined), import (a spreadsheet), manual
 *   first_seen_at  their first registration, booking or visit; last_seen_at: the latest
 */
class CrmContact extends Model
{
    /** @use HasFactory<CrmContactFactory> */
    use HasFactory;

    public const SOURCES = [
        'form' => 'Meeting join form',
        'webinar' => 'Webinar join form',
        'booking' => 'Booking page',
        'join' => 'Joined while signed in',
        'import' => 'Imported',
        'manual' => 'Added by hand',
    ];

    protected $fillable = ['user_id', 'email', 'name', 'phone', 'fields', 'source', 'notes', 'first_seen_at', 'last_seen_at'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'fields' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(CrmTag::class, 'crm_contact_tag', 'contact_id', 'tag_id')
            ->withPivot(['auto', 'room_id', 'created_at']);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(CrmActivity::class, 'contact_id');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('crm_contacts.user_id', $userId);
    }

    /** The name to show: theirs, else the part of the e-mail before the @. */
    public function displayName(): string
    {
        $name = trim((string) $this->name);

        return $name !== '' ? $name : (string) strstr((string) $this->email, '@', true);
    }

    /** Up to two capitals for their round picture. */
    public function initials(): string
    {
        return collect(preg_split('/\s+/', $this->displayName()) ?: [])->filter()->take(2)
            ->map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('') ?: '?';
    }
}
