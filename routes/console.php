<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The scheduler (Laravel Cloud: enable the scheduler on the environment).
 *
 *   meetly:sync            open payments + queued support tickets with DS AXIS
 *   meetly:sync --clients  the client registry in DS AXIS (accounts, plans, usage)
 *   meet:prune             meetings: old signals, people who left without saying, stale sessions, expired uploads
 *   recordings:run         recordings: queued transcripts and AI highlights a queue worker did not take, stuck ones again
 */
Schedule::command('meetly:sync')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('meetly:sync --clients')->dailyAt('03:15')->withoutOverlapping()->onOneServer();
Schedule::command('meet:prune')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('recordings:run')->everyMinute()->withoutOverlapping(15)->onOneServer()->runInBackground();
