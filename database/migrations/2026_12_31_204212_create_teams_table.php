<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team accounts (App\Services\Teams\Teams): an upgrade that lets an account's owner add people who work in the account.
 *
 *   teams               one per owner: the name members see when they switch to it
 *   team_members        who was invited (e-mail, a hashed link until they join), who joined (user_id), which parts of
 *                       the account each may open (sections), when they last worked in it
 *   users.team_ends_at  until when the account's team accounts are paid for
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('email', 190);
            $table->json('sections')->nullable();
            $table->string('status', 10)->default('invited');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'email']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('team_ends_at')->nullable()->after('plan_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('team_ends_at');
        });
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
    }
};
