<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webinars are broadcast (App\Services\Meet\WebinarCast): the host's browser
 * puts the stage in the media storage in pieces of about two seconds, and the
 * audience's pages read them from there. The stage holds 10 people, hosts
 * included, with a line for the next ones (App\Services\Meet\WebinarStage).
 *
 *   meet_sessions.castKey        the folder of this run's broadcast (live/{castKey}); unguessable
 *   meet_sessions.castState      soon (the host's page is ready) | live | paused (the host stepped out)
 *                                | ended; null: the host has not been here yet
 *   meet_sessions.castTake       counts up each time the host's page starts sending (after a reload too)
 *   meet_sessions.castPeer       the page that sends it (meet_participants.peerId)
 *   meet_sessions.castStartedAt  when the audience could first watch
 *   meet_sessions.castEndedAt    when it was over
 *   meet_sessions.castPurgedAt   when its folder was deleted from the storage
 *   meet_participants.stageAt    since when someone has their place (next | invited | on)
 *   meet_participants.viaHand    they came to the stage by raising a hand, so they go back to the
 *                                audience by themselves when they are quiet and others wait
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->string('castKey', 40)->nullable();
            $table->string('castState', 10)->nullable();
            $table->unsignedInteger('castTake')->default(0);
            $table->string('castPeer', 36)->nullable();
            $table->dateTime('castStartedAt')->nullable();
            $table->dateTime('castEndedAt')->nullable()->index();
            $table->dateTime('castPurgedAt')->nullable();
        });

        Schema::table('meet_participants', function (Blueprint $table) {
            $table->dateTime('stageAt')->nullable()->after('handAt');
            $table->boolean('viaHand')->default(false)->after('stageAt');
        });
    }

    public function down(): void
    {
        Schema::table('meet_participants', function (Blueprint $table) {
            $table->dropColumn(['stageAt', 'viaHand']);
        });

        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dropIndex(['castEndedAt']);
            $table->dropColumn(['castKey', 'castState', 'castTake', 'castPeer', 'castStartedAt', 'castEndedAt', 'castPurgedAt']);
        });
    }
};
