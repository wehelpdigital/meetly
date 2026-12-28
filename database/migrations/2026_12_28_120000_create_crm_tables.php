<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The host's contacts (CRM): the people who registered for, booked or came to their meetings and webinars.
 *
 *   crm_contacts     one person per account and e-mail (the e-mail is how the same person is found again):
 *                    name, phone, the answers kept as contact fields, where they came from, first and last seen
 *   crm_tags         the account's tags (name, colour)
 *   crm_contact_tag  which contact has which tag; auto: put on by a meeting's settings (room_id: which one)
 *   crm_fields       the account's contact fields (label, key, type), most made from join-form questions
 *   crm_activities   what each contact did, one row each (App\Services\Crm\CrmTracker): registered, joined (one row
 *                    per visit: at → ended_at, seconds), left, watched (a pre-recorded webinar), clicked_product,
 *                    typed_code, poll_answer, question, chat (one row per visit: quantity = messages), raised_hand,
 *                    certificate, booked, booking_cancelled. ref keeps a row from being written twice (backfill).
 *
 * meet_rooms and booking_pages gain crm: who goes to the contacts and with which tags (App\Services\Crm\Crm).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email', 190);
            $table->string('name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->json('fields')->nullable();
            $table->string('source', 20)->default('manual');
            $table->text('notes')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'email']);
            $table->index(['user_id', 'last_seen_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('crm_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('color', 20)->default('lemon');
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        Schema::create('crm_contact_tag', function (Blueprint $table) {
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('crm_tags')->cascadeOnDelete();
            $table->boolean('auto')->default(false);
            $table->unsignedBigInteger('room_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->primary(['contact_id', 'tag_id']);
            $table->index('tag_id');
        });

        Schema::create('crm_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('label', 120);
            $table->string('type', 20)->default('text');
            $table->json('options')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });

        Schema::create('crm_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->unsignedBigInteger('participant_id')->nullable();
            $table->string('kind', 24);
            $table->timestamp('at');
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('seconds')->default(0);
            $table->unsignedInteger('quantity')->default(1);
            $table->json('data')->nullable();
            $table->string('ref', 80)->nullable();
            $table->timestamps();
            $table->index(['contact_id', 'at']);
            $table->index(['room_id', 'kind']);
            $table->index(['session_id', 'kind']);
            $table->index(['participant_id', 'kind']);
            $table->index(['user_id', 'kind', 'at']);
            $table->index(['kind', 'ended_at']);
            $table->unique(['user_id', 'ref']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('crm')->nullable();
        });

        Schema::table('booking_pages', function (Blueprint $table) {
            $table->json('crm')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_pages', function (Blueprint $table) {
            $table->dropColumn('crm');
        });
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn('crm');
        });
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('crm_fields');
        Schema::dropIfExists('crm_contact_tag');
        Schema::dropIfExists('crm_tags');
        Schema::dropIfExists('crm_contacts');
    }
};
