<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Polls, quizzes and questions in a meeting or webinar:
 *
 *   meet_polls       a room's polls: drafts the owner prepares ahead, then launched (open) and closed. A quiz
 *                    has its right answer(s); a time limit closes it by itself
 *   meet_poll_votes  one answer per person per poll (the server refuses a second one), right or wrong for a quiz
 *   meet_questions   what the audience asked the hosts (Q&A, apart from the chat): new, answered or dismissed;
 *                    shownAt marks the one on the screen
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meet_polls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('sessionId')->nullable();
            $table->string('question', 300);
            $table->json('options');
            $table->boolean('multi')->default(false);
            $table->boolean('quiz')->default(false);
            $table->json('correct')->nullable();
            $table->unsignedSmallInteger('seconds')->nullable();
            $table->string('status', 10)->default('draft');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('openedAt')->nullable();
            $table->timestamp('closedAt')->nullable();
            $table->timestamp('revealedAt')->nullable();
            $table->string('delete_status', 10)->default('active');
            $table->timestamps();
            $table->index(['roomId', 'status']);
        });

        Schema::create('meet_poll_votes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pollId');
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('participantId');
            $table->string('peerId', 36);
            $table->string('name', 120);
            $table->json('choices');
            $table->boolean('correct')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['pollId', 'participantId']);
            $table->index(['roomId', 'participantId']);
        });

        Schema::create('meet_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('roomId');
            $table->unsignedBigInteger('sessionId')->nullable();
            $table->unsignedBigInteger('participantId');
            $table->string('peerId', 36);
            $table->string('name', 120);
            $table->string('body', 500);
            $table->string('status', 12)->default('new');
            $table->timestamp('shownAt')->nullable();
            $table->timestamp('answeredAt')->nullable();
            $table->timestamps();
            $table->index(['roomId', 'id']);
            $table->index(['participantId', 'sessionId']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meet_questions');
        Schema::dropIfExists('meet_poll_votes');
        Schema::dropIfExists('meet_polls');
    }
};
