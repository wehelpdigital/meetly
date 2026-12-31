<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI notes of a meeting (App\Services\Meet\MeetNotes):
 *
 *   meet_rooms.notesAt, notesLang   a host turned the notes on (null: off) and the language people speak
 *   meet_captions.sessionId         which run of the room a line was said in (each browser writes down its own speaker)
 *   meet_notes                      one run's notes: what the AI wrote, the parts of a long meeting on the way,
 *                                   the minutes of talk they cover and the AI credits they took
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->timestamp('notesAt')->nullable();
            $table->string('notesLang', 12)->nullable();
        });
        Schema::table('meet_captions', function (Blueprint $table) {
            $table->unsignedBigInteger('sessionId')->nullable();
            $table->index(['sessionId', 'startMs']);
        });
        Schema::create('meet_notes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('sessionId')->unique();
            $table->unsignedBigInteger('usersId');
            $table->string('lang', 12)->nullable();
            $table->string('status', 12)->default('none');
            $table->longText('notes')->nullable();
            $table->longText('parts')->nullable();
            $table->unsignedBigInteger('runId')->nullable();
            $table->unsignedInteger('minutes')->default(0);
            $table->unsignedInteger('creditsUsed')->default(0);
            $table->timestamp('madeAt')->nullable();
            $table->timestamps();
            $table->index(['roomId', 'sessionId']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meet_notes');
        Schema::table('meet_captions', function (Blueprint $table) {
            $table->dropIndex(['sessionId', 'startMs']);
            $table->dropColumn('sessionId');
        });
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn(['notesAt', 'notesLang']);
        });
    }
};
