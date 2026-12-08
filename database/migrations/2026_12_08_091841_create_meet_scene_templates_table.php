<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Studio's scene templates: a scene (its sources and where they sit) an
 * account saved to reuse in any of its rooms. Column names keep the meet
 * tables' camelCase style (`usersId` = the owner's users.id); `scene` is the
 * scene's JSON ({n, items: [...]}, see public/meet-app/js/meet-scenes.js).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meet_scene_templates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('name', 80);
            $table->mediumText('scene');
            $table->timestamps();
            $table->index(['usersId', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meet_scene_templates');
    }
};
