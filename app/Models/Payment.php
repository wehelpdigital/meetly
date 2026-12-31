<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Meetly's copy of a checkout made in DS AXIS. DS AXIS owns the money and the
 * status; `applied_at` records that what a paid payment bought was given, and
 * `refunded_at` that a refund (status refunded) was handled here, and `refunded_amount` how much of a refund was
 * (DS AXIS can send part of a payment back: it stays paid, with data.refundedAmount).
 * item_type: plan | hours (webinar time) | ai (AI credits) | team (team accounts, months) | storage | credits (retired).
 */
class Payment extends Model
{
    public const OPEN = ['pending', 'review'];

    /** The ways to pay DS AXIS offers (Settings > Payments there): a transfer with a receipt screenshot, or PayPal. */
    public const METHODS = ['gcash' => 'GCash', 'bank' => 'Bank transfer', 'paypal' => 'PayPal'];

    protected $fillable = [
        'user_id', 'token', 'item_type', 'plan', 'months', 'packs', 'hours', 'credits', 'storage_pack', 'storage_mb', 'title', 'amount', 'currency', 'status',
        'method', 'reference', 'note', 'data', 'paid_at', 'applied_at', 'refunded_at', 'refunded_amount',
    ];

    protected function casts(): array
    {
        return [
            'months' => 'integer',
            'packs' => 'integer',
            'hours' => 'integer',
            'credits' => 'integer',
            'storage_mb' => 'integer',
            'amount' => 'decimal:2',
            'data' => 'array',
            'paid_at' => 'datetime',
            'applied_at' => 'datetime',
            'refunded_at' => 'datetime',
            'refunded_amount' => 'decimal:2',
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

    /** The part of the billing page that sells what this payment is for. */
    public function billingSection(): string
    {
        return match ($this->item_type) {
            'hours', 'credits' => 'webinar-time',
            'ai' => 'ai-credits',
            'team' => 'team',
            'storage' => 'storage',
            default => 'plans',
        };
    }

    /** "GCash", "Bank transfer", "PayPal"; null before a way to pay was chosen. */
    public static function methodName(?string $method): ?string
    {
        if ($method === null || $method === '') {
            return null;
        }

        return self::METHODS[$method] ?? ucfirst($method);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'Waiting for payment',
            'review' => $this->method === 'paypal' ? 'Waiting for PayPal' : 'Being checked',
            'paid' => (float) ($this->data['refundedAmount'] ?? 0) > 0 ? 'Partly refunded' : 'Paid',
            'rejected' => 'Not accepted',
            'cancelled' => 'Cancelled',
            'expired' => 'Expired',
            'refunded' => 'Refunded',
            default => ucfirst((string) $this->status),
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'paid' => 'success',
            'review' => 'amber',
            'pending' => 'brand',
            'rejected' => 'red',
            default => 'gray',
        };
    }
}
