<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Meetly posted or scheduled on the account's Facebook Pages and YouTube
 * channels (App\Models\SocialPost): videos from the video editor, and live
 * videos made ahead for a meeting or webinar. The post calendar lists them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('destination_id')->nullable()->constrained('stream_destinations')->nullOnDelete();
            $table->unsignedBigInteger('room_id')->nullable()->index();
            $table->string('platform', 20);
            $table->string('kind', 10);
            $table->string('where_name', 150);
            $table->string('title', 150);
            $table->string('external_id', 120)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('status', 20)->index();
            $table->timestamp('publish_at')->nullable();
            $table->string('privacy', 20)->nullable();
            $table->json('meta')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'publish_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
    }
};
