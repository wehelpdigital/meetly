<?php

namespace App\Models;

use App\Services\Meet\MeetJoinForms;
use App\Support\MeetTime;
use Database\Factories\BookingPageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A booking page: one kind of meeting clients can book at
 * /book/{slug}, in the host's brand. Times are offered from the host's weekly
 * availability in the host's time zone (timezone, Philippine time by default)
 * and shown to each visitor in their own; a booking makes a scheduled meeting
 * in the host's time (App\Services\Bookings\BookingMaker).
 *
 *   availability  {mon..sun: {on: bool, ranges: [["09:00", "17:00"], ...up to 2]}} in the host's time zone
 *   reminders     {offsets: minutes before (MeetJoinForms::REMINDER_OFFSETS)}: copied to each booked meeting,
 *                 which also reminds the host
 *   questions     {phone: off|optional|required, fields: [...]} in the join form's format (MeetJoinForms)
 *   webhookUrl    copied with its secret to each booked meeting (booking.created, booking.cancelled, participant.joined)
 *   crm           whether bookers are kept in the host's contacts, with which tags and fields (App\Services\Crm\Crm);
 *                 the meetings it books follow it
 */
class BookingPage extends MeetModel
{
    /** @use HasFactory<BookingPageFactory> */
    use HasFactory;

    protected $table = 'booking_pages';

    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    public const DURATIONS = [15 => '15 minutes', 30 => '30 minutes', 45 => '45 minutes', 60 => '1 hour', 90 => '1½ hours', 120 => '2 hours'];

    public const BUFFERS = [0 => 'No break', 5 => '5 minutes', 10 => '10 minutes', 15 => '15 minutes', 30 => '30 minutes'];

    /** Minimum notice before a booking, in minutes. */
    public const NOTICES = [0 => 'Any time', 60 => '1 hour', 120 => '2 hours', 240 => '4 hours', 720 => '12 hours', 1440 => '1 day', 2880 => '2 days'];

    public const AHEAD = [7 => '1 week', 14 => '2 weeks', 30 => '30 days', 60 => '60 days', 90 => '90 days'];

    /** Slugs a page can't take (they are other addresses under /book). */
    public const RESERVED_SLUGS = ['manage', 'slots', 'new', 'create', 'edit'];

    /** Time zones offered in the pickers (any real zone is accepted). */
    public const TIMEZONES = [
        'Asia/Manila', 'Asia/Singapore', 'Asia/Hong_Kong', 'Asia/Taipei', 'Asia/Shanghai', 'Asia/Tokyo', 'Asia/Seoul',
        'Asia/Bangkok', 'Asia/Ho_Chi_Minh', 'Asia/Jakarta', 'Asia/Kuala_Lumpur', 'Asia/Kolkata', 'Asia/Dubai',
        'Asia/Riyadh', 'Asia/Qatar', 'Asia/Kuwait', 'Europe/London', 'Europe/Dublin', 'Europe/Paris', 'Europe/Berlin',
        'Europe/Madrid', 'Europe/Rome', 'Europe/Amsterdam', 'Africa/Johannesburg', 'America/New_York', 'America/Toronto',
        'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'America/Vancouver',
        'America/Anchorage', 'Pacific/Honolulu', 'America/Mexico_City', 'America/Sao_Paulo', 'Australia/Perth',
        'Australia/Brisbane', 'Australia/Sydney', 'Australia/Melbourne', 'Pacific/Auckland', 'Pacific/Guam', 'UTC',
    ];

    protected $fillable = [
        'usersId', 'slug', 'title', 'description', 'durationMinutes', 'timezone', 'availability', 'bufferMinutes',
        'minNoticeMinutes', 'maxDaysAhead', 'reminders', 'questions', 'redirectUrl', 'webhookUrl', 'webhookSecret',
        'isActive', 'delete_status', 'crm',
    ];

    protected $hidden = ['webhookSecret'];

    protected function casts(): array
    {
        return [
            'usersId' => 'integer',
            'durationMinutes' => 'integer',
            'bufferMinutes' => 'integer',
            'minNoticeMinutes' => 'integer',
            'maxDaysAhead' => 'integer',
            'availability' => 'array',
            'reminders' => 'array',
            'questions' => 'array',
            'isActive' => 'boolean',
            'crm' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'bookingPageId');
    }

    /** Weekdays 9 AM to 5 PM. */
    public static function defaultAvailability(): array
    {
        $out = [];
        foreach (array_keys(self::DAYS) as $day) {
            $out[$day] = ['on' => ! in_array($day, ['sat', 'sun'], true), 'ranges' => [['09:00', '17:00']]];
        }

        return $out;
    }

    /**
     * The weekly availability with every day present and each range valid (start before end, in order).
     *
     * @return array<string, array{on: bool, ranges: list<array{0: string, 1: string}>}>
     */
    public function availabilityArray(): array
    {
        return self::cleanAvailability((array) ($this->availability ?? self::defaultAvailability()));
    }

    /**
     * @return array<string, array{on: bool, ranges: list<array{0: string, 1: string}>}>
     */
    public static function cleanAvailability(array $input): array
    {
        $time = fn (mixed $v) => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : null;
        $out = [];
        foreach (array_keys(self::DAYS) as $day) {
            $row = is_array($input[$day] ?? null) ? $input[$day] : [];
            $ranges = [];
            $last = null;
            foreach (array_slice(array_values(array_filter((array) ($row['ranges'] ?? []), 'is_array')), 0, 2) as $range) {
                [$start, $end] = [$time($range[0] ?? null), $time($range[1] ?? null)];
                if ($start && $end && $start < $end && ($last === null || $start >= $last)) {
                    $ranges[] = [$start, $end];
                    $last = $end;
                }
            }
            $out[$day] = ['on' => filter_var($row['on'] ?? false, FILTER_VALIDATE_BOOLEAN) && $ranges !== [], 'ranges' => $ranges ?: [['09:00', '17:00']]];
        }

        return $out;
    }

    /** @return list<int> reminder offsets (minutes before) */
    public function reminderOffsets(): array
    {
        $offsets = array_values(array_filter(array_map('intval', (array) (((array) $this->reminders)['offsets'] ?? [])), fn (int $m) => array_key_exists($m, MeetJoinForms::REMINDER_OFFSETS)));
        rsort($offsets);

        return array_values(array_unique($offsets));
    }

    /**
     * The questions as a join form (always "enabled": name and e-mail are always asked).
     *
     * @return array{enabled: bool, intro: ?string, phone: string, fields: list<array{id: string, label: string, type: string, required: bool, options: list<string>}>, redirectUrl: ?string}
     */
    public function form(): array
    {
        $questions = (array) $this->questions;

        return MeetJoinForms::normalize(['enabled' => true, 'phone' => $questions['phone'] ?? 'off', 'fields' => $questions['fields'] ?? []]);
    }

    public function zone(): string
    {
        return MeetTime::validZone($this->timezone) ?? MeetTime::HOME;
    }

    /** Takes bookings: switched on, not deleted, and the owner's account is not on hold. */
    public function isOpen(): bool
    {
        return $this->isActive && $this->delete_status === 'active' && $this->owner && ! $this->owner->isSuspended();
    }

    public function publicUrl(): string
    {
        return route('book.show', $this->slug);
    }
}
