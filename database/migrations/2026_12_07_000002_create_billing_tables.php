<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing (money is handled by DS AXIS; these are Meetly's copies):
 *
 *   payments       checkouts made through DS AXIS, and whether a paid one was applied
 *   subscriptions  every plan period a user got (from a payment or from an admin)
 *   hour_credits   extra large-room minutes (hour packs, admin grants)
 *   axis_events    DS AXIS event ids already handled (idempotency)
 *   support_tickets messages sent to the support desk in DS AXIS
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->string('item_type', 10); // plan | hours
            $table->string('plan', 20)->nullable();
            $table->unsignedSmallInteger('months')->nullable();
            $table->unsignedSmallInteger('packs')->nullable();
            $table->unsignedInteger('hours')->nullable();
            $table->string('title');
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('currency', 3)->default('PHP');
            $table->string('status', 20)->default('pending'); // pending | review | paid | rejected | cancelled | expired
            $table->string('method', 10)->nullable(); // gcash | paypal
            $table->string('reference', 64)->nullable();
            $table->text('note')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('plan', 20);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->string('source', 20); // payment | admin
            $table->string('payment_token', 64)->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
        });

        Schema::create('hour_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('minutes');
            $table->unsignedInteger('used_minutes')->default(0);
            $table->timestamp('expires_at');
            $table->string('source', 20); // payment | admin
            $table->string('payment_token', 64)->nullable()->unique();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('axis_events', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('type', 40);
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('email');
            $table->string('category', 20);
            $table->string('subject', 160);
            $table->text('message');
            $table->string('number', 30)->nullable();
            $table->string('status', 20)->default('queued'); // queued | sent
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('axis_events');
        Schema::dropIfExists('hour_credits');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('payments');
    }
};
