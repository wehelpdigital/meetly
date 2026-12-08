<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support tickets become threads. DS AXIS keeps the ticket and its messages;
 * Meetly keeps a copy to show the customer:
 *
 *   support_messages           replies after the first message (staff replies arrive as the
 *                              DS AXIS event ticket.message; customer replies are sent to DS AXIS)
 *   support_tickets.axis_id    the ticket's id in DS AXIS (admin links)
 *   support_tickets.replied_at when the last staff reply arrived
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('author', 10); // customer | staff
            $table->string('name', 150)->nullable();
            $table->text('body');
            // The message's id in DS AXIS (unique: a redelivered event is stored once).
            $table->unsignedBigInteger('axis_id')->nullable()->unique();
            $table->string('status', 10)->default('sent'); // queued | sent
            $table->timestamps();
            $table->index(['support_ticket_id', 'created_at']);
        });

        Schema::table('support_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('axis_id')->nullable()->after('number')->index();
            $table->timestamp('replied_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropIndex(['axis_id']);
            $table->dropColumn(['axis_id', 'replied_at']);
        });
        Schema::dropIfExists('support_messages');
    }
};
