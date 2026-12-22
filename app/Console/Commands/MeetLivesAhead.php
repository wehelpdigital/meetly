<?php

namespace App\Console\Commands;

use App\Services\Streaming\LivesAhead;
use Illuminate\Console\Command;

/**
 * Live videos made ahead for meetings (hourly on the scheduler): Facebook
 * takes a scheduled live only a week ahead, so one for a later meeting waits
 * (status waiting) and is made here once its meeting is that close.
 */
class MeetLivesAhead extends Command
{
    protected $signature = 'meet:lives-ahead';

    protected $description = 'Make the live videos scheduled for meetings that Facebook can take by now';

    public function handle(LivesAhead $lives): int
    {
        $this->info($lives->makeDue().' live video(s) tried.');

        return self::SUCCESS;
    }
}
