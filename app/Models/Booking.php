<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One booked time on a booking page: the meeting it made (roomId), the
 * booker's registration (their personal join link), start and end (stored in
 * the app's time zone; shown in the host's page time zone or the booker's own
 * timezone), the token of the booker's manage / cancel link, and the event it made in the host's
 * Google Calendar (calendarEventId).
 */
class Booking extends Model
{
    protected $table = 'bookings';

    public const STATUSES = ['confirmed', 'cancelled'];

    protected $fillable = [
        'bookingPageId', 'usersId', 'roomId', 'registrationId', 'name', 'email', 'notes', 'startsAt', 'endsAt',
        'timezone', 'status', 'cancelToken', 'cancelledAt', 'cancelledBy', 'calendarEventId',
    ];

    protected function casts(): array
    {
        return [
            'bookingPageId' => 'integer',
            'usersId' => 'integer',
            'roomId' => 'integer',
            'registrationId' => 'integer',
            'startsAt' => 'datetime',
            'endsAt' => 'datetime',
            'cancelledAt' => 'datetime',
        ];
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(BookingPage::class, 'bookingPageId');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(MeetRegistration::class, 'registrationId');
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', 'confirmed');
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    /** Still ahead and not cancelled: it can be cancelled. */
    public function isCancellable(): bool
    {
        return $this->isConfirmed() && $this->endsAt->isFuture();
    }

    public static function newToken(): string
    {
        return Str::random(40);
    }

    /** The booker's page: details, join link, add to calendar, cancel. */
    public function manageUrl(): string
    {
        return route('book.manage', $this->cancelToken);
    }
}
