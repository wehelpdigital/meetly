<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message to the support desk (kept here; forwarded to DS AXIS). */
class SupportTicket extends Model
{
    public const CATEGORIES = [
        'technical' => 'Technical problem',
        'billing' => 'Billing & payments',
        'account' => 'My account',
        'sales' => 'Sales & business plans',
        'other' => 'Something else',
    ];

    protected $fillable = ['user_id', 'name', 'email', 'category', 'subject', 'message', 'number', 'status'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
