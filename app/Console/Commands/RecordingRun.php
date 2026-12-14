<?php

namespace App\Console\Commands;

use App\Services\Meet\MeetPost;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every minute (routes/console.php): recordings whose transcript, AI pass or
 * summary the owner asked for is queued but no queue worker took it (or whose
 * run died half-way) are done here, one of each per run
 * (App\Services\Meet\MeetPost::run). It never picks a recording up by itself:
 * only what was queued.
 */
#[Signature('recordings:run')]
#[Description('Transcribe recordings, find AI highlights and write summaries the owner queued that no queue worker picked up')]
class RecordingRun extends Command
{
    public function handle(): int
    {
        try {
            MeetPost::run($this);
        } catch (\Throwable $e) {
            report($e);
            $this->error('Transcripts / highlights failed: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
