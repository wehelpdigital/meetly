<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the admin audit log: who (a Meetly admin, or DS AXIS / the
 * console in details.by), what, on which account, and from where.
 * Passwords and sign-in links are never written here.
 */
class AdminAction extends Model
{
    public const UPDATED_AT = null;

    /** @var array<string, string> what each action is called on the audit page */
    public const LABELS = [
        'password.reset_link' => 'Sent a password reset link',
        'password.set' => 'Set a new password',
        'signin.link' => 'Sent a one-time sign-in link',
        'email.verified' => 'Marked the e-mail verified',
        'plan.set' => 'Changed the plan',
        'credits.changed' => 'Changed credits',
        'webinar-time.changed' => 'Changed webinar time',
        'status.suspended' => 'Suspended the account',
        'status.active' => 'Reactivated the account',
        'admin.granted' => 'Made an admin',
        'admin.revoked' => 'Revoked admin',
        'account.deleted' => 'Deleted the account',
        'order.approved' => 'Approved a payment',
        'order.rejected' => 'Rejected a payment',
        'order.rechecked' => 'Had a receipt read again',
        'ticket.replied' => 'Replied to a ticket',
        'ticket.updated' => 'Updated a ticket',
        'cloud-app.saved' => 'Set up saving to Google Drive or Dropbox',
        'cloud-app.removed' => 'Switched off saving to Google Drive or Dropbox',
    ];

    protected $fillable = ['admin_id', 'action', 'target_user_id', 'target_email', 'details', 'ip'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }

    /** "Ana Cruz", "DS AXIS (Rey Santos)" or "Console". */
    public function actorLabel(): string
    {
        if ($this->admin) {
            return $this->admin->name;
        }
        $by = (array) ($this->details['by'] ?? []);
        $name = trim((string) ($by['name'] ?? ''));

        return match ($by['via'] ?? null) {
            'axis' => 'DS AXIS'.($name !== '' ? ' ('.$name.')' : ''),
            'console' => 'Console',
            default => $name !== '' ? $name : 'Unknown',
        };
    }
}
