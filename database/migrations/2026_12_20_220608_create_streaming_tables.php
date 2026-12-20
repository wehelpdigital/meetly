<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live streaming to Facebook, YouTube, TikTok and other platforms (paid
 * plans), sent by Meetly Streamer, the Windows app (resources/streamer):
 *
 *   stream_licenses      the account's licence code and the one computer that uses it
 *   stream_apps          the account's own Facebook app and Google project (one of each)
 *   stream_destinations  where it can go live: connected Pages and channels, or a server address + stream key
 *   live_streams         each live video: its platforms and how they are doing
 *
 * Codes, secrets, tokens and keys are encrypted (text columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('code');
            $table->string('code_hash', 64)->unique();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('device_id', 64)->nullable();
            $table->string('device_name', 100)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->unsignedSmallInteger('port')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stream_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('client_id', 190);
            $table->text('client_secret');
            $table->string('config_id', 60)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'platform']);
        });

        Schema::create('stream_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('kind', 10);
            $table->string('name', 150);
            $table->string('external_id', 120)->nullable();
            $table->string('picture_url', 1000)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('server_url', 500)->nullable();
            $table->text('stream_key')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'platform', 'external_id']);
        });

        Schema::create('live_streams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('privacy', 10)->default('public');
            $table->string('status', 10)->default('starting');
            $table->string('ticket_hash', 64)->nullable()->unique();
            $table->mediumText('targets')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->index(['room_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_streams');
        Schema::dropIfExists('stream_destinations');
        Schema::dropIfExists('stream_apps');
        Schema::dropIfExists('stream_licenses');
    }
};
