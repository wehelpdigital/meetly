<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Meetly's copy of a checkout made in DS AXIS. DS AXIS owns the money and the
 * status; `applied_at` records that a paid payment's plan, credits or (retired)
 * hours were given. item_type: plan | credits | hours.
 */
class Payment extends Model
{
    public const OPEN = ['pending', 'review'];

    protected $fillable = [
        'user_id', 'token', 'item_type', 'plan', 'months', 'packs', 'hours', 'credits', 'title', 'amount', 'currency', 'status',
        'method', 'reference', 'note', 'data', 'paid_at', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'months' => 'integer',
            'packs' => 'integer',
            'hours' => 'integer',
            'credits' => 'integer',
            'amount' => 'decimal:2',
            'data' => 'array',
            'paid_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'Waiting for payment',
            'review' => 'Being checked',
            'paid' => 'Paid',
            'rejected' => 'Not accepted',
            'cancelled' => 'Cancelled',
            'expired' => 'Expired',
            default => ucfirst((string) $this->status),
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'paid' => 'green',
            'review' => 'amber',
            'pending' => 'brand',
            'rejected' => 'red',
            default => 'gray',
        };
    }
}
