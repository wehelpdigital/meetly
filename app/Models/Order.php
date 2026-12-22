<?php

namespace App\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone typed a product's code (a "mine") in a meeting's chat or in a comment on the live video
 * (App\Services\Selling\Orders): one row per person, product and run of the meeting.
 *
 *   source       chat | facebook | youtube
 *   person_key   who, within the run: a registration (r:id), a visit (p:id) or a platform's account (fb:id, yt:id),
 *                or their name when nothing better is known
 *   times        how many times they typed the code; quantity: how many the seller counts (1 at first)
 *   status       new → paid → shipped, or cancelled
 *   stock_taken  what marking it paid took from the product's stock (put back when it is undone)
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    public const STATUSES = ['new', 'paid', 'shipped', 'cancelled'];

    public const SOURCES = ['chat', 'facebook', 'youtube'];

    protected $fillable = [
        'user_id', 'room_id', 'session_id', 'product_id', 'source', 'person_key', 'name', 'email', 'profile_url', 'participant_id',
        'registration_id', 'times', 'quantity', 'status', 'stock_taken', 'note', 'last_message', 'first_at', 'last_at', 'paid_at', 'shipped_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'room_id' => 'integer',
            'session_id' => 'integer',
            'product_id' => 'integer',
            'participant_id' => 'integer',
            'registration_id' => 'integer',
            'times' => 'integer',
            'quantity' => 'integer',
            'stock_taken' => 'integer',
            'first_at' => 'datetime',
            'last_at' => 'datetime',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'room_id');
    }

    /** Paid or shipped: it holds its share of the stock. */
    public function holdsStock(): bool
    {
        return in_array($this->status, ['paid', 'shipped'], true);
    }
}
