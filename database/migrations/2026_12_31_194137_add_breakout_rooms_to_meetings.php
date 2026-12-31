<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Breakout rooms (App\Services\Meet\MeetBreakouts): meet_rooms.breakout is the
 * rooms a host set up, who is in which and whether they are open (JSON, null:
 * none). meet_messages.grp is the room a chat message was written in while
 * they were open (null: the main room, "*": a host's message to every room).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->text('breakout')->nullable();
        });
        Schema::table('meet_messages', function (Blueprint $table) {
            $table->string('grp', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn('breakout');
        });
        Schema::table('meet_messages', function (Blueprint $table) {
            $table->dropColumn('grp');
        });
    }
};
