<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra storage bought with credits (paid plans, config plans.storage_packs):
 * mb more library space from starts_at until expires_at, paid with `minutes`
 * of credit (1 credit = 60). auto_renew buys the same pack again from the
 * credit balance when it ends (storage:renew); renewed_at marks one already renewed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_boosts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('pack', 20);
            $table->unsignedInteger('mb');
            $table->unsignedInteger('minutes');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->boolean('auto_renew')->default(true);
            $table->timestamp('renewed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_boosts');
    }
};
