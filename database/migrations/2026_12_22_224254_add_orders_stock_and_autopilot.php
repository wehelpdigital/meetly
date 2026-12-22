<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live selling (paid plans):
 *
 *   orders       one row per person, product and run of a meeting: everyone who typed a product's code in the
 *                meeting's chat or in a Facebook or YouTube comment ("mine" lists), how many times, and what the
 *                seller did about it (new → paid → shipped, or cancelled); stock_taken is what marking it paid
 *                took from the product's stock, so undoing it puts back exactly that
 *   products     gain an optional stock count: the card on the screen says how many are left, then "Sold out"
 *   meet_rooms   gain autopilot: a pre-recorded webinar's cues (products, calls to action, comments and banners
 *                at set moments of its video), so nobody has to be there to press Show
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('stock')->nullable()->after('code');
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->unsignedBigInteger('session_id')->default(0);
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->string('person_key', 190);
            $table->string('name', 120);
            $table->string('email', 190)->nullable();
            $table->string('profile_url', 500)->nullable();
            $table->unsignedBigInteger('participant_id')->nullable();
            $table->unsignedBigInteger('registration_id')->nullable();
            $table->unsignedInteger('times')->default(1);
            $table->unsignedInteger('quantity')->default(1);
            $table->string('status', 12)->default('new');
            $table->unsignedInteger('stock_taken')->default(0);
            $table->string('note', 500)->nullable();
            $table->string('last_message', 500)->nullable();
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamps();
            $table->unique(['room_id', 'session_id', 'product_id', 'person_key']);
            $table->index(['user_id', 'last_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('autopilot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn('autopilot');
        });
        Schema::dropIfExists('orders');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('stock');
        });
    }
};
