<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Mother\ClientSync;
use App\Services\Mother\MotherClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one account to DS AXIS's client registry (retried a few times when DS AXIS is away). */
class SyncClientToAxis implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $uniqueFor = 60;

    public function __construct(public int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    /** @return int[] */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    public function handle(ClientSync $sync): void
    {
        $user = User::find($this->userId);
        if ($user && ! $sync->push($user) && app(MotherClient::class)->configured()) {
            $this->release($this->backoff()[min($this->attempts() - 1, 2)]);
        }
    }
}
