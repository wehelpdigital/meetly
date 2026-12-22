<?php

namespace App\Models;

use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A certificate of attendance given to one person (App\Services\Certificates\Certificates): for a meeting or
 * webinar they stayed in long enough, or given by hand. Its code is how anyone checks it (/c/{code}); snapshot is
 * the page as it was given (size, design, logo), so it prints the same forever. One per person per meeting per day
 * (person_key: their registration, their account, or their name). A certificate taken back (revoked_at) says so.
 */
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'design_id', 'room_id', 'session_id', 'registration_id', 'person_key', 'name', 'email', 'event', 'held_on',
        'minutes', 'code', 'snapshot', 'emailed_at', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'room_id' => 'integer',
            'session_id' => 'integer',
            'registration_id' => 'integer',
            'held_on' => 'date',
            'minutes' => 'integer',
            'snapshot' => 'array',
            'emailed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(CertificateDesign::class, 'design_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'room_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** Its page: anyone with the code sees it is genuine, and can print it. */
    public function url(): string
    {
        return route('certificates.show', $this->code);
    }

    public function printUrl(): string
    {
        return route('certificates.print', $this->code);
    }
}
