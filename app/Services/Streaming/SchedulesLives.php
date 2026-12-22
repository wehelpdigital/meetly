<?php

namespace App\Services\Streaming;

use App\Models\LiveStream;
use App\Models\StreamApp;
use App\Models\StreamDestination;

/**
 * A platform where a live video can be made ahead of time, for a meeting's
 * date (App\Services\Streaming\LivesAhead): followers see it coming, can set
 * a reminder and share its link, and going live later uses that same video.
 * Problems are RuntimeExceptions written for people.
 *
 * $live = {title, description, privacy, startsAt: \DateTimeInterface}
 */
interface SchedulesLives
{
    /**
     * @param  array{title: string, description: string, privacy: string, startsAt: \DateTimeInterface}  $live
     * @return array{id: string, url: string} the live video's id and the link to share
     */
    public function scheduleLive(StreamDestination $destination, StreamApp $app, array $live): array;

    /** @param  array{title: string, description: string, privacy: string, startsAt: \DateTimeInterface}  $live */
    public function moveLive(StreamDestination $destination, StreamApp $app, string $broadcastId, array $live): void;

    public function removeLive(StreamDestination $destination, StreamApp $app, string $broadcastId): void;

    /**
     * Going live now with the video made ahead.
     *
     * @return array{server: string, key: string, broadcastId: string, watchUrl: ?string}
     */
    public function startScheduled(StreamDestination $destination, StreamApp $app, LiveStream $stream, string $broadcastId): array;
}
