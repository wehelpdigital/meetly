<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Extra large-room minutes (an hour pack, or a grant from DS AXIS), used after the plan's own minutes. */
class HourCredit extends Model
{
    protected $fillable = ['user_id', 'minutes', 'used_minutes', 'expires_at', 'source', 'payment_token', 'note'];

    protected function casts(): array
    {
        return ['minutes' => 'integer', 'used_minutes' => 'integer', 'expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
