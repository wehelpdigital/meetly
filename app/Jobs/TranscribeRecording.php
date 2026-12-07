<?php

namespace App\Jobs;

use App\Services\Meet\MeetPost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes one recording's transcript (App\Services\Meet\MeetPost::transcribe):
 * AI while the plan's minutes cover it, else the live captions. Does nothing
 * when the recording is no longer queued (another runner took it, or
 * recordings:run did it already). One try: a failure is written on the
 * recording for its page to show, and the owner can press Transcribe again.
 */
class TranscribeRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Long recordings take a while at the providers (upload, then the answer). */
    public int $timeout = 1200;

    public function __construct(public int $recordingId) {}

    public function handle(): void
    {
        $rec = MeetPost::claim('transcriptStatus', $this->recordingId);
        if ($rec) {
            MeetPost::transcribe($rec);
        }
    }
}
