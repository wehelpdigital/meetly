<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the account wants LemonJuice to look (Dec 2026).
 *
 *   users.theme   light | dark | system (follows the device). Light by default, so nobody's look changes
 *                 until they choose. App\Support\Theme reads it (and the lj_theme cookie for guests).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('theme', 10)->default('light')->after('brand');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('theme');
        });
    }
};
