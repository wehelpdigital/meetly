<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI clips in the video editor (App\Models\AiClipRun): one row each time the AI
 * reads a video. minutes is what it counts toward the plan's monthly minutes
 * once the AI has answered (answered > 0), 0 when the same edit was read
 * already this cycle; calls are the AI calls it made, at most calls_allowed,
 * so one run can't spend more than its video needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_clip_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->char('subject', 64);
            $table->unsignedInteger('seconds');
            $table->unsignedInteger('minutes');
            $table->unsignedSmallInteger('calls')->default(0);
            $table->unsignedSmallInteger('calls_allowed');
            $table->unsignedSmallInteger('answered')->default(0);
            $table->string('platform', 20);
            $table->json('settings');
            $table->string('provider', 10)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_clip_runs');
    }
};
