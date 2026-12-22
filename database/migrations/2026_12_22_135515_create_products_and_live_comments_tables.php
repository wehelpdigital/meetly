<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Selling in a meeting, webinar or live video (paid plans), and the comments
 * of live videos on Facebook and YouTube:
 *
 *   products        the account's products: picture, name, price, a few words, the link to buy it and its
 *                   code (one per product: typed in a chat or a comment, it brings the link)
 *   product_events  every click on a product's link (/go/{token}) and every code someone typed
 *   live_comments   what people wrote under a live video on Facebook or YouTube, read while it is live
 *
 * live_streams gains where reading its comments got to on each platform, and
 * how many watched there; meet_messages gains the platform of a comment shown
 * in the meeting's chat (kind social).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('price', 40)->nullable();
            $table->string('description', 300)->nullable();
            $table->string('link', 1000);
            $table->string('code', 20)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('token', 16)->unique();
            $table->unsignedSmallInteger('position')->default(0);
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['user_id', 'code']);
        });

        Schema::create('product_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('kind', 10);
            $table->string('source', 20);
            $table->unsignedBigInteger('participant_id')->nullable();
            $table->unsignedBigInteger('registration_id')->nullable();
            $table->string('name', 120)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('sent', 60)->nullable();
            $table->string('visitor', 64)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
            $table->index(['room_id', 'kind']);
            $table->index(['product_id', 'kind']);
        });

        Schema::create('live_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_stream_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->string('platform', 20);
            $table->string('target', 20);
            $table->string('external_id', 190);
            $table->string('author', 120);
            $table->string('author_id', 120)->nullable();
            $table->string('picture_url', 1000)->nullable();
            $table->text('body');
            $table->boolean('banned')->default(false);
            $table->string('product_code', 20)->nullable();
            $table->string('sent', 20)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['live_stream_id', 'external_id']);
            $table->index(['room_id', 'id']);
        });

        Schema::table('live_streams', function (Blueprint $table) {
            $table->json('chat_state')->nullable();
            $table->timestamp('chat_checked_at')->nullable();
            $table->json('viewers')->nullable();
        });

        Schema::table('meet_messages', function (Blueprint $table) {
            $table->string('source', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meet_messages', function (Blueprint $table) {
            $table->dropColumn('source');
        });
        Schema::table('live_streams', function (Blueprint $table) {
            $table->dropColumn(['chat_state', 'chat_checked_at', 'viewers']);
        });
        Schema::dropIfExists('live_comments');
        Schema::dropIfExists('product_events');
        Schema::dropIfExists('products');
    }
};
