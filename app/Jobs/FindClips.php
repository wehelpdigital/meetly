<?php

namespace App\Jobs;

use App\Services\Meet\MeetPost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Finds one recording's AI highlight clips and writes its notes
 * (App\Services\Meet\MeetPost::findClips; plans with AI clips only). Does
 * nothing when the recording is no longer queued for it.
 */
class FindClips implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $recordingId) {}

    public function handle(): void
    {
        $rec = MeetPost::claim('aiStatus', $this->recordingId);
        if ($rec) {
            MeetPost::findClips($rec);
        }
    }
}
