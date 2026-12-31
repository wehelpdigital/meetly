<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan period a user got: from a payment, set by an admin in DS AXIS, or what a refund left (source refund).
 * previous: the plan just before it ({plan, startedAt, endsAt}), so a refund can put it back.
 */
class Subscription extends Model
{
    protected $fillable = ['user_id', 'plan', 'starts_at', 'ends_at', 'source', 'payment_token', 'previous', 'note'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'previous' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
