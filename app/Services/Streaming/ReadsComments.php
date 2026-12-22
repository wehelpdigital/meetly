<?php

namespace App\Services\Streaming;

use App\Models\StreamApp;
use App\Models\StreamDestination;

/**
 * A platform whose live videos' comments Meetly reads while they are live,
 * and answers (App\Services\Streaming\LiveComments). Problems are
 * RuntimeExceptions written for people.
 */
interface ReadsComments
{
    /**
     * The comments since $state (where the last read got to), the seconds to wait before reading again, and how
     * many watch now when the platform says. own: written by the Page or channel itself.
     *
     * @param  array<string, mixed>  $state
     * @return array{comments: list<array{id: string, author: string, authorId: ?string, picture: ?string, body: string, at: ?string, own: bool}>, state: array<string, mixed>, wait: int, viewers: ?int}
     */
    public function comments(StreamDestination $destination, StreamApp $app, string $broadcastId, array $state): array;

    /**
     * Answers one comment with $text: privately where the platform allows it ("dm"), or under it ("reply").
     *
     * @param  array<string, mixed>  $state
     */
    public function reply(StreamDestination $destination, StreamApp $app, array $state, string $commentId, string $text): string;
}
