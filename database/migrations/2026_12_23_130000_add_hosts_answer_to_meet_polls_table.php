<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Polls the hosts answer too (Dec 2026).
 *
 *   meet_polls.hostsAnswer   the hosts and co-hosts get the answer card as well and their answers count (one each,
 *                            like everyone's); false: only the guests (and a webinar's audience) answer, as before
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_polls', function (Blueprint $table) {
            $table->boolean('hostsAnswer')->default(false)->after('quiz');
        });
    }

    public function down(): void
    {
        Schema::table('meet_polls', function (Blueprint $table) {
            $table->dropColumn('hostsAnswer');
        });
    }
};
