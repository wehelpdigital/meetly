<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credits are spent per person per minute while a room runs on LiveKit (more
 * than 10 people). A room can move between engines during one meeting, so a
 * visit keeps two clocks:
 *
 *   seconds         every second this person was in the room
 *   livekitSeconds  the seconds of those spent while the room ran on LiveKit (what credits pay for)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_participants', function (Blueprint $table) {
            $table->unsignedInteger('livekitSeconds')->default(0)->after('seconds');
        });
    }

    public function down(): void
    {
        Schema::table('meet_participants', function (Blueprint $table) {
            $table->dropColumn('livekitSeconds');
        });
    }
};
