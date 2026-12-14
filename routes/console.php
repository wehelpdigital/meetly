<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The scheduler (Laravel Cloud: enable the scheduler on the environment).
 *
 *   meetly:sync            open payments + queued support tickets with DS AXIS
 *   meetly:sync --clients  the client registry in DS AXIS (accounts, plans, usage)
 *   meet:prune             meetings: old signals, people who left without saying, stale sessions, expired uploads,
 *                          recordings stuck saving / uploading for hours (marked not uploaded)
 *   recordings:run         recordings: queued transcripts, AI highlights and summaries a queue worker did not take, stuck ones again
 *   meet:reminders         e-mail reminders before scheduled meetings (join forms and bookings, paid plans)
 *   storage:renew          storage packs ending within the hour, renewed from credits (auto-renew)
 */
Schedule::command('meetly:sync')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('meetly:sync --clients')->dailyAt('03:15')->withoutOverlapping()->onOneServer();
Schedule::command('meet:prune')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('recordings:run')->everyMinute()->withoutOverlapping(15)->onOneServer()->runInBackground();
Schedule::command('meet:reminders')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('storage:renew')->hourly()->withoutOverlapping()->onOneServer();
