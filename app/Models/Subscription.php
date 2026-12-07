<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One plan period a user got: from a payment, or set by an admin in DS AXIS. */
class Subscription extends Model
{
    protected $fillable = ['user_id', 'plan', 'starts_at', 'ends_at', 'source', 'payment_token', 'note'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
