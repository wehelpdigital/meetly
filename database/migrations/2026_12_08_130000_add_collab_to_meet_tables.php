<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Working together in a room: the whiteboard and files in the chat.
 *
 *   meet_board_ops           the whiteboard's drawing, one row per op: stroke (a piece of a pen line;
 *                            the pieces of one pen-down share g), undo (someone took back a line: its
 *                            strokes are deleted, the undo stays so open pages drop them too) and
 *                            clear (a host wiped the board: every older op is deleted)
 *   meet_rooms.boardOn       the whiteboard is on the stage for everyone
 *   meet_rooms.boardOpId     the newest op's id: the poll sends ops only when a page is behind it
 *   meet_messages.mediaId    a file shared in the chat (kind "file"): the room owner's library file
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meet_board_ops', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->string('uid', 40);
            $table->string('g', 40)->nullable();
            $table->string('peerId', 36)->nullable();
            $table->string('kind', 10); // stroke | undo | clear
            $table->text('data')->nullable();
            $table->dateTime('createdAt', 3)->nullable();
            $table->unique(['roomId', 'uid']);
            $table->index(['roomId', 'id']);
            $table->index(['roomId', 'g']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->boolean('boardOn')->default(false)->after('epochMs');
            $table->unsignedBigInteger('boardOpId')->default(0)->after('boardOn');
        });

        Schema::table('meet_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('mediaId')->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('meet_messages', function (Blueprint $table) {
            $table->dropColumn('mediaId');
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn(['boardOn', 'boardOpId']);
        });

        Schema::dropIfExists('meet_board_ops');
    }
};
