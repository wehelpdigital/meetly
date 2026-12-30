<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How someone's AI features run (Settings › AI, App\Services\Ai\AiConnection): ai_mode
 * credits (LemonJuice's AI, paid with AI credits; null is the same), own (their own Claude
 * or Gemini key: ai_provider, ai_key kept encrypted) or local (an AI on their computer,
 * which the browser talks to; its address stays in that browser).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('ai_mode', 10)->nullable();
            $table->string('ai_provider', 10)->nullable();
            $table->text('ai_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ai_mode', 'ai_provider', 'ai_key']);
        });
    }
};
