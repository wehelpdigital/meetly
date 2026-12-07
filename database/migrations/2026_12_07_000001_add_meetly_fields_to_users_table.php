<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Meetly account: its plan (kept in step with DS AXIS), status (DS AXIS can
 * suspend), profile and the studio brand used in the meeting room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('email');
            $table->string('avatar_path')->nullable()->after('phone');
            $table->string('plan', 20)->default('free')->after('avatar_path');
            $table->timestamp('plan_started_at')->nullable()->after('plan');
            $table->timestamp('plan_ends_at')->nullable()->after('plan_started_at');
            $table->string('status', 20)->default('active')->after('plan_ends_at');
            $table->string('status_reason')->nullable()->after('status');
            $table->json('brand')->nullable()->after('status_reason');
            $table->timestamp('last_seen_at')->nullable()->after('brand');
            $table->timestamp('axis_synced_at')->nullable()->after('last_seen_at');
            // Large-room usage of every cycle before this moment has been charged to hour credits.
            $table->timestamp('usage_settled_at')->nullable()->after('axis_synced_at');
            $table->index(['plan', 'plan_ends_at']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['plan', 'plan_ends_at']);
            $table->dropColumn(['phone', 'avatar_path', 'plan', 'plan_started_at', 'plan_ends_at', 'status', 'status_reason', 'brand', 'last_seen_at', 'axis_synced_at', 'usage_settled_at']);
        });
    }
};
