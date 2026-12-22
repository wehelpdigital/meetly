<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificates of attendance (Dec 2026, every plan):
 *
 *   certificate_designs      the account's designs, made in the builder: the paper (a4, letter, long... or custom),
 *                            portrait or landscape, its size in mm, and the page (background, frame, colours) with
 *                            its elements (text with merge fields, pictures, the logo, signatures, seals, shapes)
 *   certificates             one given to one person: who (name, e-mail), for what (the meeting's title, the day,
 *                            their minutes), its code (/c/{code} shows it is genuine) and the design as it was then
 *                            (snapshot); one per person per meeting per day (person_key: their registration, account or name)
 *   meet_rooms.certificates  {on, designId, rule: minutes|percent, minutes, percent, email, since}: who gets one
 *                            automatically once a session ends (App\Services\Certificates\Certificates)
 *   meet_sessions.certificatesAt  when that session's certificates were given
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_designs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('paper', 20);
            $table->string('orientation', 10);
            $table->decimal('width_mm', 6, 1);
            $table->decimal('height_mm', 6, 1);
            $table->json('design');
            $table->softDeletes();
            $table->timestamps();
            $table->index(['user_id', 'deleted_at']);
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('design_id')->nullable()->constrained('certificate_designs')->nullOnDelete();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->unsignedBigInteger('registration_id')->nullable();
            $table->string('person_key', 140);
            $table->string('name', 120);
            $table->string('email', 190)->nullable();
            $table->string('event', 150);
            $table->date('held_on');
            $table->unsignedInteger('minutes')->default(0);
            $table->string('code', 20)->unique();
            $table->json('snapshot');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['room_id', 'held_on', 'person_key']);
            $table->index(['user_id', 'id']);
        });

        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->json('certificates')->nullable()->after('emails');
        });

        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dateTime('certificatesAt')->nullable()->after('endReason');
        });
    }

    public function down(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dropColumn('certificatesAt');
        });
        Schema::table('meet_rooms', function (Blueprint $table) {
            $table->dropColumn('certificates');
        });
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('certificate_designs');
    }
};
