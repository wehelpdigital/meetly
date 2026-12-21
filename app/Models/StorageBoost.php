<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Extra library space bought for a while (App\Services\Usage\StorageBoosts). */
class StorageBoost extends Model
{
    protected $fillable = ['user_id', 'pack', 'mb', 'starts_at', 'expires_at', 'payment_token'];

    protected function casts(): array
    {
        return [
            'mb' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Adding space right now. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('starts_at', '<=', now())->where('expires_at', '>', now());
    }
}
