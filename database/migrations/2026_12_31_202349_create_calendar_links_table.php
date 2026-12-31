<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A host's Google Calendar, for their booking pages (App\Services\Calendar\CalendarLinks):
 *
 *   calendar_links            one per account: the Google account, its tokens (encrypted), skip busy times
 *                             (check_busy), add each booking as an event (add_events), the last problem
 *   bookings.calendarEventId  the event a booking made in the host's calendar (deleted when it is cancelled)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider', 20)->default('google');
            $table->string('client_id', 190);
            $table->string('account_email', 190)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token');
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('can_add_events')->default(false);
            $table->boolean('check_busy')->default(true);
            $table->boolean('add_events')->default(true);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('calendarEventId', 200)->nullable()->after('cancelledBy');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('calendarEventId');
        });
        Schema::dropIfExists('calendar_links');
    }
};
