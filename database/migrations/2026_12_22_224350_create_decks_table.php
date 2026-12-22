<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Presentation decks made in Meetly (App\Models\Deck): the slides are one
 * JSON document, drawn by public/deck-app/js/deck-render.js in the deck
 * editor, the meeting room's stage and the video editor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->longText('doc');
            $table->unsignedSmallInteger('slide_count')->default(1);
            $table->unsignedInteger('version')->default(1);
            // the room's guests read the deck with this (no login): /deck/{play_token}
            $table->string('play_token', 40)->unique();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decks');
    }
};
