<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product's discount and its button (Dec 2026).
 *
 *   products.old_price     the price before the discount, as written ("₱1,599"): shown struck through next to
 *                          the price; null: no discount. It is higher than the price (both read as numbers)
 *   products.show_percent  the "−20%" badge next to it (worked out from both prices)
 *   products.button_text   the words on the product's button ("Buy now", "Get it"...); null: "Buy now"
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('old_price', 40)->nullable()->after('price');
            $table->boolean('show_percent')->default(true)->after('old_price');
            $table->string('button_text', 24)->nullable()->after('link');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['old_price', 'show_percent', 'button_text']);
        });
    }
};
