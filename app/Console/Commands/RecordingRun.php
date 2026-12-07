<?php

namespace App\Console\Commands;

use App\Services\Meet\MeetPost;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every minute (routes/console.php): recordings whose transcript or AI pass
 * is queued but no queue worker took it (or whose run died half-way) are done
 * here, one transcript and one AI pass per run (App\Services\Meet\MeetPost::run).
 */
#[Signature('recordings:run')]
#[Description('Transcribe recordings and find AI highlights that no queue worker picked up')]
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
