<?php

use Illuminate\Support\Facades\Schedule;

/*
 * The scheduler (Laravel Cloud: enable the scheduler on the environment).
 *
 *   meetly:sync            open payments + queued support tickets with DS AXIS
 *   meetly:sync --clients  the client registry in DS AXIS (accounts, plans, usage)
 *   meet:prune             meetings: old signals, people who left without saying, stale sessions, expired uploads,
 *                          recordings stuck saving / uploading for hours (marked not uploaded)
 *   meet:repeats           repeating meetings and webinars: on to the next date once one has passed (before the reminders)
 *   meet:reminders         e-mail reminders before scheduled meetings (join forms and bookings)
 *   meet:lives-ahead       live videos scheduled on Facebook for meetings more than a week away, made once they are that close
 *   meet:certificates      certificates of attendance for the sessions that just ended
 *   queue:work             queued e-mails and jobs (sign-in links, support replies, the client sync to DS AXIS):
 *                          Cloud runs no queue worker here, so each minute empties the queue, for at most 50 s
 */
Schedule::command('meetly:sync')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('meetly:sync --clients')->dailyAt('03:15')->withoutOverlapping()->onOneServer();
Schedule::command('meet:prune')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('meet:repeats')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('meet:reminders')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('meet:lives-ahead')->hourly()->withoutOverlapping(30)->onOneServer();
Schedule::command('meet:certificates')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping(5)->onOneServer()->runInBackground();
