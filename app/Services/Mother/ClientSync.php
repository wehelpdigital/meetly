<?php

namespace App\Services\Mother;

use App\Models\MeetRecording;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Services\Usage\WebinarMinutes;

/**
 * Keeps DS AXIS's client registry in step with Meetly (POST /clients): on
 * sign-up, plan changes and once a day. DS AXIS answers with the status it
 * holds (an admin may have suspended the account there).
 */
class ClientSync
{
    public function __construct(private MotherClient $mother, private UsageMeter $usage) {}

    public function stats(User $user): array
    {
        $sessions = MeetSession::query()->where('usersId', $user->id);

        return [
            'meetings' => (clone $sessions)->count(),
            'meetingMinutes' => (int) ceil((clone $sessions)->whereNotNull('endedAt')->get(['startedAt', 'endedAt'])->sum(fn ($s) => $s->startedAt->diffInSeconds($s->endedAt, true)) / 60),
            'webinarMinutes' => WebinarMinutes::spentThisCycle($user),
            'recordings' => MeetRecording::query()->where('usersId', $user->id)->where('delete_status', 'active')->count(),
            'storageBytes' => $this->usage->storageUsedBytes($user),
        ];
    }

    /** Sends the account to DS AXIS; true when DS AXIS took it. */
    public function push(User $user): bool
    {
        if (! $this->mother->configured()) {
            return false;
        }

        $answer = $this->mother->syncClient($user, $this->stats($user));
        if (! $answer['ok']) {
            return false;
        }

        $status = $answer['data']['status'] ?? null;
        $fill = ['axis_synced_at' => now()];
        if (in_array($status, ['active', 'suspended'], true) && $status !== $user->status) {
            $fill['status'] = $status;
            $fill['status_reason'] = $answer['data']['note'] ?? null;
        }
        $user->forceFill($fill)->saveQuietly();

        return true;
    }
}
