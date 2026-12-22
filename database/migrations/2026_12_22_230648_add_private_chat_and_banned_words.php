<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Private messages in a meeting's chat, and the owner's banned words (Dec 2026).
 *
 *   meet_messages.toPeerId     a private message: only its sender and this person get it (null: everyone)
 *   meet_messages.toName       who it went to, as they were named then ("Private to Ana")
 *   users.chat_banned_words    the owner's banned words for the chat and live comments of every room
 *                              (null: Meetly's starter list, App\Support\BannedWords::STARTER)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_messages', function (Blueprint $table) {
            $table->string('toPeerId', 36)->nullable()->after('peerId');
            $table->string('toName', 80)->nullable()->after('toPeerId');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('chat_banned_words')->nullable()->after('brand');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('chat_banned_words');
        });

        Schema::table('meet_messages', function (Blueprint $table) {
            $table->dropColumn(['toPeerId', 'toName']);
        });
    }
};
