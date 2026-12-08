<?php

namespace App\Services\Admin;

use App\Models\AdminAction;
use App\Models\User;

/** Writes the admin audit log (admin_actions). Never give it a password or a link. */
class AdminAudit
{
    /** @param  array<string, mixed>  $details */
    public function record(AdminActor $by, string $action, ?User $target = null, array $details = []): AdminAction
    {
        if ($by->user === null) {
            $details['by'] = ['name' => $by->name, 'email' => $by->email, 'via' => $by->via];
        }

        return AdminAction::create([
            'admin_id' => $by->user?->id,
            'action' => $action,
            'target_user_id' => $target?->id,
            'target_email' => $target?->email,
            'details' => $details ?: null,
            'ip' => $by->ip,
        ]);
    }
}
