<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI credits bought (App\Models\AiCreditLot): one row per pack or grant. A plan's
 * own credits renew each month and are used first; these are used after them,
 * the one ending soonest first (used counts what is gone), until expires_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_credit_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('credits');
            $table->unsignedInteger('used')->default(0);
            $table->string('source', 20);
            $table->string('title', 150)->nullable();
            $table->string('reference', 60)->nullable()->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_credit_lots');
    }
};
