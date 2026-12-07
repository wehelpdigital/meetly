<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a live run of a room ended, and the grace period of a large room whose
 * owner ran out of large-room hours:
 *
 *   endReason  host (ended for everyone) | empty (the last person left / timed out)
 *              | time (the plan's meeting-length cap) | hours (large-room hours ran out)
 *   graceAt    when the owner's large-room minutes reached 0; the meeting ends 5 minutes later
 *              (cleared again when hours are bought in the meantime)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->string('endReason', 20)->nullable()->after('endedAt');
            $table->dateTime('graceAt')->nullable()->after('endReason');
        });
    }

    public function down(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dropColumn(['endReason', 'graceAt']);
        });
    }
};
