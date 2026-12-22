<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host's own e-mails for a meeting's registrants (Dec 2026).
 *
 *   meet_rooms.emails                     {confirmation: {subject, body}, reminders: {"<minutes>": {subject, body}},
 *                                         thanks: {on, hours, subject, body}, missed: {on, hours, subject, body}}:
 *                                         null subject / body = Meetly's standard text (App\Services\Meet\MeetEmails)
 *   meet_registrations.followUpSentAt     when the after-the-meeting e-mail ("Thanks for coming" or "Sorry we
 *                                         missed you") went to this person: it never goes twice
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('emails')->nullable()->after('remindersSent');
        });

        Schema::table('meet_registrations', function (Blueprint $table) {
            $table->dateTime('followUpSentAt')->nullable()->after('remindersSent');
        });
    }

    public function down(): void
    {
        Schema::table('meet_registrations', function (Blueprint $table) {
            $table->dropColumn('followUpSentAt');
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn('emails');
        });
    }
};
