<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an AI run was done (App\Models\AiClipRun): mode credits (LemonJuice's AI, its minutes
 * are AI credits), own (the person's own key), local (the AI on their computer) or admin
 * (LemonJuice's own, no credits); bought: of its credits, how many came from packs bought
 * (taken when the AI first answered). Captions are runs too (platform as asked, kind in settings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_clip_runs', function (Blueprint $table) {
            $table->string('mode', 10)->default('credits');
            $table->unsignedInteger('bought')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_clip_runs', function (Blueprint $table) {
            $table->dropColumn(['mode', 'bought']);
        });
    }
};
