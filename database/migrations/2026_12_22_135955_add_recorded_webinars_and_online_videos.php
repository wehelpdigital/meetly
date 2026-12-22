<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-recorded webinars (App\Services\Meet\RecordedWebinars) and videos put
 * online (/v/{token}, App\Http\Controllers\Recordings\VideoPageController).
 *
 *   meet_rooms.webinarKind       live (the owner goes on air from the room) | recorded (a video from the owner's
 *                                library plays by itself at scheduledAt, for everyone at the same moment)
 *   meet_rooms.videoMediaId      recorded: the video it plays (meet_media.id, the owner's)
 *   meet_rooms.videoSeconds      recorded: how long that video is, as the owner's browser read it
 *   meet_sessions.castWrittenAt  recorded: when the server last wrote the audience's feed (live/{castKey}/feed.json)
 *   meet_sessions.castDueAt      recorded: something changed, so the feed is written again at this time (chat at
 *                                once, who is here at most every 10 seconds); null when it is up to date
 *   meet_media.shareToken        the video is online: anyone with /v/{shareToken} can watch it, and other
 *                                websites can show it (/embed/v/{shareToken}); null: only its owner sees it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->string('webinarKind', 10)->default('live');
            $table->unsignedBigInteger('videoMediaId')->nullable()->index();
            $table->unsignedInteger('videoSeconds')->nullable();
        });

        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dateTime('castWrittenAt')->nullable();
            $table->dateTime('castDueAt')->nullable();
        });

        Schema::table('meet_media', function (Blueprint $table) {
            $table->string('shareToken', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('meet_media', function (Blueprint $table) {
            $table->dropUnique(['shareToken']);
            $table->dropColumn('shareToken');
        });

        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dropColumn(['castWrittenAt', 'castDueAt']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropIndex(['videoMediaId']);
            $table->dropColumn(['webinarKind', 'videoMediaId', 'videoSeconds']);
        });
    }
};
