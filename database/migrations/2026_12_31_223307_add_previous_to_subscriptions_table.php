<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * subscriptions.previous: the plan as it was just before this period ({plan, startedAt, endsAt}), so a refund can put
 * the account back on the plan it would otherwise have (App\Services\Billing\Refunds).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->json('previous')->nullable()->after('payment_token');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('previous');
        });
    }
};
