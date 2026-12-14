<?php

namespace App\Jobs;

use App\Services\Meet\MeetPost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes one recording's AI summary (App\Services\Meet\MeetPost::summarize):
 * the transcript first when there is none yet, then the summary, key points,
 * decisions and action items. Does nothing when the recording is no longer
 * queued for it (another runner took it, or recordings:run did it already).
 * One try: a failure is written on the recording for its page to show.
 */
class SummarizeRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** A transcript first (long recordings take a while at the providers), then the summary. */
    public int $timeout = 1500;

    public function __construct(public int $recordingId) {}

    public function handle(): void
    {
        $rec = MeetPost::claim('summaryStatus', $this->recordingId);
        if ($rec) {
            MeetPost::summarize($rec);
        }
    }
}
