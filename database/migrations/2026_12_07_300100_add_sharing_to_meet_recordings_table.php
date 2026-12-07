<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sharing a recording (the recordings build): `isPublic` + `publicToken`
 * already make the share page (/r/{token}) work for anyone with the link;
 * `isIndexable` is the owner's second switch, "show it in search engines".
 * Off (the default), the page answers noindex.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->boolean('isIndexable')->default(false)->after('publicToken');
        });
    }

    public function down(): void
    {
        Schema::table('meet_recordings', function (Blueprint $table) {
            $table->dropColumn('isIndexable');
        });
    }
};
