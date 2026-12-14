<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Studio's presets: a whole Studio setup (every scene with its sources
 * and its own look, effects, music and banner) an account saved to load into
 * any of its rooms. Column names keep the meet tables' camelCase style
 * (`usersId` = the owner's users.id); `preset` is the setup's JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meet_studio_presets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('name', 80);
            $table->mediumText('preset');
            $table->timestamps();
            $table->index(['usersId', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meet_studio_presets');
    }
};
