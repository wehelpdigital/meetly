<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin audit log: every action taken on an account from /admin, from
 * DS AXIS (direct calls) or from the console. Passwords are never written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_actions', function (Blueprint $table) {
            $table->id();
            // The Meetly admin who did it; null when it came from DS AXIS or the console (see details.by).
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40)->index();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            // The target's e-mail at the time (accounts are anonymised when deleted).
            $table->string('target_email')->nullable();
            $table->json('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_actions');
    }
};
