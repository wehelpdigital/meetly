<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Webinars and the dynamic engine (Meetly v2).
 *
 * The server now decides a room's engine: every room starts peer-to-peer and
 * moves to LiveKit when the 11th person comes in (only for rooms that may use
 * credits), then back after 120 seconds with 10 or fewer people.
 *
 *   meet_rooms.engineAt          when the room last changed engine (null: never in this run)
 *   meet_rooms.smallSince        while on LiveKit: since when 10 or fewer people were in (the
 *                                120-second countdown back to peer-to-peer); null otherwise
 *   meet_participants.stage      webinars: audience (watch, chat, react, raise a hand) | invited
 *                                (asked to the stage, not answered yet) | on (on the stage: may talk,
 *                                show a camera, share a screen). Hosts and co-hosts are always speakers.
 *   meet_participants.handAt     when this person raised a hand (null: hand down); the hosts' queue order
 *
 * Old rooms that were made as "large rooms" (engine livekit) become rooms
 * that may use credits (settings.useCredits = true, maxPeople = their old
 * plan's size), and the ones not running right now start peer-to-peer again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dateTime('engineAt')->nullable()->after('engine');
            $table->dateTime('smallSince')->nullable()->after('engineAt');
        });

        Schema::table('meet_participants', function (Blueprint $table) {
            $table->string('stage', 10)->default('audience')->after('role');
            $table->dateTime('handAt')->nullable()->after('stage');
        });

        $this->upgradeLargeRooms();
    }

    public function down(): void
    {
        Schema::table('meet_participants', function (Blueprint $table) {
            $table->dropColumn(['stage', 'handAt']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn(['engineAt', 'smallSince']);
        });
    }

    /** "Large rooms" of v1 → rooms that may use credits, sized like the plan they were made on. */
    private function upgradeLargeRooms(): void
    {
        DB::table('meet_rooms')
            ->leftJoin('users', 'users.id', '=', 'meet_rooms.usersId')
            ->where('meet_rooms.engine', 'livekit')
            ->select(['meet_rooms.id', 'meet_rooms.settings', 'meet_rooms.status', 'users.plan'])
            ->orderBy('meet_rooms.id')
            ->chunk(200, function ($rooms) {
                foreach ($rooms as $room) {
                    $settings = json_decode((string) $room->settings, true);
                    $settings = is_array($settings) ? $settings : [];
                    $planMax = (int) config('plans.plans.'.($room->plan ?: 'free').'.maxParticipants', 50);
                    $settings['useCredits'] = true;
                    $settings['maxPeople'] = min(100, max(11, (int) ($settings['maxPeople'] ?? 0), $planMax));

                    $fields = ['settings' => json_encode($settings)];
                    if ($room->status !== 'live') {
                        $fields['engine'] = 'p2p';
                    }
                    DB::table('meet_rooms')->where('id', $room->id)->update($fields);
                }
            });
    }
};
