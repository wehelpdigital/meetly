<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A message to the support desk (kept here; forwarded to DS AXIS, which keeps
 * the thread). Status: queued (DS AXIS hasn't got it yet), sent / open,
 * answered (staff replied), closed.
 */
class SupportTicket extends Model
{
    public const CATEGORIES = [
        'technical' => 'Technical problem',
        'billing' => 'Billing & payments',
        'account' => 'My account',
        'sales' => 'Sales, plans & webinar time',
        'other' => 'Something else',
    ];

    public const STATUSES = ['queued', 'sent', 'open', 'answered', 'closed'];

    protected $fillable = ['user_id', 'name', 'email', 'category', 'subject', 'message', 'number', 'axis_id', 'status', 'replied_at'];

    protected function casts(): array
    {
        return ['axis_id' => 'integer', 'replied_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->orderBy('created_at')->orderBy('id');
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'queued' => 'Sending',
            'answered' => 'Answered',
            'closed' => 'Closed',
            default => 'Received',
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'queued' => 'amber',
            'answered' => 'brand',
            'closed' => 'gray',
            default => 'green',
        };
    }
}
