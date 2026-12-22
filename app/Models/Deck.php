<?php

namespace App\Models;

use App\Services\Decks\DeckDocument;
use Database\Factories\DeckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A presentation deck made in Meetly, on every plan. Its slides are one JSON
 * document (App\Services\Decks\DeckDocument says what it holds), drawn by
 * public/deck-app/js/deck-render.js wherever the deck shows: the deck editor
 * (/decks/{id}/edit), the Decks page's cards, the meeting room's stage (a
 * Studio source, meet-decks.js) and the video editor (a layer).
 *
 *   width, height   the deck's own size in pixels (Desktop 1920 × 1080, Mobile 1080 × 1920, ...)
 *   version         goes up with every save: the editor's saves are checked against it, and the
 *                   room's link carries it so everyone loads the latest one
 *   play_token      the room's guests read the deck with it, without a login (/deck/{play_token})
 *
 * Pictures and GIFs on its slides are library files (MeetMedia, source "deck") that count
 * toward the account's storage.
 */
class Deck extends Model
{
    /** @use HasFactory<DeckFactory> */
    use HasFactory;

    /** How many decks one account may keep. */
    public const MAX_PER_ACCOUNT = 300;

    protected $fillable = ['user_id', 'name', 'width', 'height', 'doc', 'slide_count', 'version', 'play_token'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'doc' => 'array',
            'slide_count' => 'integer',
            'version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function newToken(): string
    {
        do {
            $token = Str::random(40);
        } while (self::where('play_token', $token)->exists());

        return $token;
    }

    /** "Desktop", "Mobile", "Square"... or "1600 × 900". */
    public function sizeLabel(): string
    {
        foreach (DeckDocument::SIZES as $size) {
            if ($size['width'] === $this->width && $size['height'] === $this->height) {
                return $size['label'];
            }
        }

        return $this->width.' × '.$this->height;
    }

    /**
     * The link the meeting room's guests read the deck with (its version keeps browsers from an old copy).
     * Without the site's address: the stage draws only this site's own, whatever address the room was opened at.
     */
    public function playUrl(): string
    {
        return route('decks.play', ['token' => $this->play_token, 'v' => $this->version], false);
    }

    /**
     * The deck as the pages list it (the Decks page, the Studio and the video
     * editor's pickers). $withFirst: its first slide too, for a picture of it.
     *
     * @return array{id: int, name: string, width: int, height: int, size: string, slides: int, version: int, updatedAt: string, updatedHuman: string, editUrl: string, playUrl: string, first?: array<string, mixed>|null}
     */
    public function toClient(bool $withFirst = false): array
    {
        $out = [
            'id' => $this->id,
            'name' => $this->name,
            'width' => $this->width,
            'height' => $this->height,
            'size' => $this->sizeLabel(),
            'slides' => $this->slide_count,
            'version' => $this->version,
            'updatedAt' => $this->updated_at?->toIso8601String() ?? '',
            'updatedHuman' => $this->updated_at?->diffForHumans() ?? '',
            'editUrl' => route('decks.edit', $this->id),
            'playUrl' => $this->playUrl(),
        ];
        if ($withFirst) {
            $out['first'] = ((array) ($this->doc['slides'] ?? []))[0] ?? null;
        }

        return $out;
    }
}
