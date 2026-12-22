<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings and webinars that repeat (Dec 2026): one link, a new date each time.
 *
 *   meet_rooms.repeatRule   {freq: daily|weekdays|weekly|biweekly|monthly, days: [0-6] (weekly, biweekly; 0 = Sunday),
 *                           monthly: date|weekday (the same day of the month, or the same weekday: "the 2nd Tuesday"),
 *                           ends: never|count|until, count: how many dates in all, until: the last day (Y-m-d),
 *                           from: the first date (Y-m-d H:i, Philippine time), skips: [Y-m-d, ...]}
 *                           or null: it happens once. scheduledAt is always the next date (App\Services\Meet\MeetRepeats).
 *   meet_rooms.previousAt   the date before scheduledAt, once it has passed: the e-mails after the meeting go for it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('repeatRule')->nullable()->after('durationMinutes');
            $table->dateTime('previousAt')->nullable()->after('repeatRule');
        });
    }

    public function down(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn(['repeatRule', 'previousAt']);
        });
    }
};
