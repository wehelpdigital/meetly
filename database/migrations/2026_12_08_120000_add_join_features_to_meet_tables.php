<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paid join features (Dec 2026): a join form, e-mail reminders, a webhook and bookings.
 *
 *   meet_rooms.joinForm        {enabled, intro, phone: off|optional|required, fields: [{id, label, type, required, options}],
 *                              redirectUrl}: guests fill it in before they join (a scheduled meeting: they register ahead)
 *   meet_rooms.reminders       {offsets: [minutes before], host: bool}: e-mails before a scheduled meeting
 *   meet_rooms.remindersSent   the host's reminders already sent (offsets)
 *   meet_rooms.webhookUrl      where to POST registration.created / participant.joined (signed with webhookSecret)
 *   meet_rooms.webhookLog      the last delivery: {at, event, status, error}
 *   meet_rooms.bookingId       the booking that made this room (booking pages)
 *   meet_participants.registrationId  the join form answers of this visit
 *   meet_registrations         one person's join form answers, their personal link (token) and reminders sent
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('joinForm')->nullable()->after('settings');
            $table->json('reminders')->nullable()->after('joinForm');
            $table->json('remindersSent')->nullable()->after('reminders');
            $table->string('webhookUrl', 500)->nullable()->after('remindersSent');
            $table->string('webhookSecret', 64)->nullable()->after('webhookUrl');
            $table->json('webhookLog')->nullable()->after('webhookSecret');
            $table->unsignedBigInteger('bookingId')->nullable()->after('webhookLog');
            $table->index('scheduledAt');
            $table->index('bookingId');
        });

        Schema::table('meet_participants', function (Blueprint $table) {
            $table->unsignedBigInteger('registrationId')->nullable()->after('usersId');
            $table->index('registrationId');
        });

        Schema::create('meet_registrations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->string('token', 40)->unique();
            $table->string('name', 80);
            $table->string('email', 190);
            $table->string('phone', 40)->nullable();
            $table->json('answers')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('source', 20)->default('form'); // form | booking
            $table->json('remindersSent')->nullable();
            $table->dateTime('joinedAt')->nullable();
            $table->dateTime('cancelledAt')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('userAgent', 255)->nullable();
            $table->timestamps();
            $table->index(['roomId', 'email']);
            $table->index(['roomId', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meet_registrations');

        Schema::table('meet_participants', function (Blueprint $table) {
            $table->dropIndex(['registrationId']);
            $table->dropColumn('registrationId');
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropIndex(['scheduledAt']);
            $table->dropIndex(['bookingId']);
            $table->dropColumn(['joinForm', 'reminders', 'remindersSent', 'webhookUrl', 'webhookSecret', 'webhookLog', 'bookingId']);
        });
    }
};
