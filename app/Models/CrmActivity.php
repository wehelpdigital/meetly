<?php

namespace App\Models;

use Database\Factories\CrmActivityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a contact did, at a moment (App\Services\Crm\CrmTracker writes them; crm:backfill builds them from
 * what happened before the CRM).
 *
 *   kind        KINDS
 *   at          when it happened (a visit: when they came in)
 *   ended_at    a visit (joined): when they left; null while they are still in
 *   seconds     a visit: how long they stayed; watched: how much of the video they saw
 *   quantity    chat: how many messages in that visit; else 1
 *   data        what else is known, by kind (see CrmTracker)
 *   room_id, session_id, participant_id   the meeting or webinar, its run and the visit
 *   ref         where it came from ("pe:12" a product event, "join:5:1735371200" a visit…), so nothing is kept twice
 */
class CrmActivity extends Model
{
    /** @use HasFactory<CrmActivityFactory> */
    use HasFactory;

    public const KINDS = [
        'registered' => 'Registered',
        'joined' => 'Joined',
        'left' => 'Left',
        'watched' => 'Watched',
        'clicked_product' => 'Clicked a product',
        'typed_code' => 'Typed a code',
        'poll_answer' => 'Answered a poll',
        'question' => 'Asked a question',
        'chat' => 'Chatted',
        'raised_hand' => 'Raised a hand',
        'certificate' => 'Got a certificate',
        'booked' => 'Booked',
        'booking_cancelled' => 'Cancelled a booking',
    ];

    protected $fillable = ['user_id', 'contact_id', 'room_id', 'session_id', 'participant_id', 'kind', 'at', 'ended_at', 'seconds', 'quantity', 'data', 'ref'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'contact_id' => 'integer',
            'room_id' => 'integer',
            'session_id' => 'integer',
            'participant_id' => 'integer',
            'at' => 'datetime',
            'ended_at' => 'datetime',
            'seconds' => 'integer',
            'quantity' => 'integer',
            'data' => 'array',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'room_id');
    }
}
