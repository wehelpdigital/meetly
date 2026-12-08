<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking pages (paid plans, Dec 2026): a host's public page (/book/{slug})
 * where clients pick a time in their own time zone; each booking makes a
 * scheduled meeting in the host's time.
 *
 *   booking_pages  one kind of meeting people can book: title, length, the host's time zone, weekly
 *                  availability, buffer, notice, how far ahead, reminders, questions (join form format),
 *                  a thank-you link and a webhook
 *   bookings       one booked time: the page, the meeting it made (roomId), the booker's registration
 *                  (their personal link), start/end in the app's time zone, their time zone, status and the
 *                  token of their manage / cancel link
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_pages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('slug', 60)->unique();
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('durationMinutes')->default(30);
            $table->string('timezone', 64)->default('Asia/Manila');
            $table->json('availability')->nullable();
            $table->unsignedSmallInteger('bufferMinutes')->default(0);
            $table->unsignedInteger('minNoticeMinutes')->default(240);
            $table->unsignedSmallInteger('maxDaysAhead')->default(30);
            $table->json('reminders')->nullable();
            $table->json('questions')->nullable();
            $table->string('redirectUrl', 500)->nullable();
            $table->string('webhookUrl', 500)->nullable();
            $table->string('webhookSecret', 64)->nullable();
            $table->boolean('isActive')->default(true);
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->index(['usersId', 'delete_status']);
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('bookingPageId');
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('roomId')->nullable();
            $table->unsignedBigInteger('registrationId')->nullable();
            $table->string('name', 80);
            $table->string('email', 190);
            $table->text('notes')->nullable();
            $table->dateTime('startsAt');
            $table->dateTime('endsAt');
            $table->string('timezone', 64)->nullable();
            $table->string('status', 20)->default('confirmed'); // confirmed | cancelled
            $table->string('cancelToken', 40)->unique();
            $table->dateTime('cancelledAt')->nullable();
            $table->string('cancelledBy', 10)->nullable(); // guest | host
            $table->timestamps();
            $table->index(['usersId', 'status', 'startsAt']);
            $table->index(['bookingPageId', 'startsAt']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('booking_pages');
    }
};
