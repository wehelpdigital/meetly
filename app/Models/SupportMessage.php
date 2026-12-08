<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply in a support thread (the ticket's first message is the ticket's own
 * `message`). Staff replies come from DS AXIS (event ticket.message, `axis_id`
 * set); customer replies are written here and sent to DS AXIS ("queued" until
 * DS AXIS has them).
 */
class SupportMessage extends Model
{
    protected $fillable = ['support_ticket_id', 'author', 'name', 'body', 'axis_id', 'status'];

    protected function casts(): array
    {
        return ['axis_id' => 'integer'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function isStaff(): bool
    {
        return $this->author === 'staff';
    }
}
