<?php

namespace App\Services\Streaming;

use App\Models\LiveStream;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;

/**
 * A platform whose Pages or channels an account connects through its own app
 * (App\Models\StreamApp). Problems are RuntimeExceptions written for people.
 */
interface LivePlatform
{
    /**
     * Where the browser goes to sign in and allow the app. $videos: also ask to post videos, where
     * that is a permission of its own the app may not have (Facebook's publish_video).
     */
    public function connectUrl(StreamApp $app, string $redirect, string $state, bool $videos = false): string;

    /**
     * Trades the code the platform sent back for the Pages or channels it opens.
     *
     * @return list<string> the names connected
     */
    public function connect(User $user, StreamApp $app, string $code, string $redirect): array;

    /**
     * Makes the live video on the Page or channel.
     *
     * @return array{server: string, key: string, broadcastId: string, watchUrl: ?string}
     */
    public function start(StreamDestination $destination, StreamApp $app, LiveStream $stream, bool $forKids): array;

    /** Ends it (one that never got any video is removed, where the platform allows it). */
    public function stop(StreamDestination $destination, StreamApp $app, string $broadcastId): void;
}
