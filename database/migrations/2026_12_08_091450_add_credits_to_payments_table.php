<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credits can be bought (1 credit = 1 person for 1 hour in a room over 10
 * people): payments.item_type is now plan | hours | credits, and `credits`
 * holds how many a credits checkout bought.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('credits')->nullable()->after('hours');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('credits');
        });
    }
};
