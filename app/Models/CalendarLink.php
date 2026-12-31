<?php

namespace App\Models;

use Database\Factories\CalendarLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A host's Google Calendar for their booking pages (one per account; connecting again replaces it). The pages skip
 * the times it is busy (check_busy; only free/busy is read, never what the events are) and each booking is added to
 * it (add_events, when Google gave that permission: can_add_events). client_id is the Google project it was
 * connected through: when an admin changes that project, the connection goes.
 */
class CalendarLink extends Model
{
    /** @use HasFactory<CalendarLinkFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'provider', 'client_id', 'account_email', 'access_token', 'refresh_token', 'token_expires_at',
        'can_add_events', 'check_busy', 'add_events', 'last_error', 'last_error_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'can_add_events' => 'boolean',
            'check_busy' => 'boolean',
            'add_events' => 'boolean',
            'last_error_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Are bookings added to the calendar (wanted and allowed by Google)? */
    public function addsEvents(): bool
    {
        return $this->add_events && $this->can_add_events;
    }
}
