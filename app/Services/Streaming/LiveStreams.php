<?php

namespace App\Services\Streaming;

use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Models\User;
use App\Support\SafeErrors;
use App\Support\StreamPlatforms;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Live videos from a meeting to other platforms. The meeting's video goes
 * browser → Meetly Streamer (the Windows app on the host's computer) →
 * platforms; only its bookkeeping is here:
 *
 *   begin   the host's page asks: the live video is made on each platform and a one-time ticket
 *           given to the page, which hands it to the app on 127.0.0.1
 *   claim   the app trades the ticket for the servers and keys (they never pass through the page)
 *   report  the app says how each platform is doing, when that changes and once a minute
 *   finish  the live video is ended on each platform (the app, the page or meet:prune, whoever is first)
 *
 * A platform that can't be started is marked failed with its reason; the others go on.
 * A Page or channel with a live made ahead for this meeting (LivesAhead) goes live on that one.
 */
final class LiveStreams
{
    /** Platforms in one live video: each is one more upload from the host's computer. */
    public const MAX_TARGETS = 6;

    /** A ticket the app did not use in this time no longer works (minutes). */
    public const TICKET_MINUTES = 5;

    /** A live video the app has not reported on for this long is over (minutes). */
    public const SILENT_MINUTES = 5;

    private const TARGET_STATUSES = ['connecting', 'live', 'retrying', 'failed', 'ended'];

    public function __construct(private FacebookLive $facebook, private YouTubeLive $youtube, private LivesAhead $ahead) {}

    public function platform(string $platform): LivePlatform
    {
        return match ($platform) {
            'facebook' => $this->facebook,
            'youtube' => $this->youtube,
            default => throw new RuntimeException('That platform can’t be connected.'),
        };
    }

    /**
     * @param  array{title: string, description: ?string, privacy: string, forKids: bool, destinations: list<int>, keys: array<int, array{server: string, key: string}>}  $input
     * @return array{stream: LiveStream, ticket: ?string} no ticket when every platform failed
     */
    public function begin(User $user, MeetRoom $room, array $input): array
    {
        $destinations = StreamDestination::where('user_id', $user->id)->whereIn('id', $input['destinations'])->orderBy('id')->get();
        if ($destinations->isEmpty()) {
            throw new RuntimeException('Choose where to go live.');
        }
        $this->endEarlier($user, $room);

        $stream = LiveStream::create([
            'user_id' => $user->id,
            'room_id' => $room->id,
            'title' => $input['title'],
            'description' => $input['description'],
            'privacy' => $input['privacy'],
            'status' => 'starting',
            'targets' => [],
            'seen_at' => now(),
        ]);
        $targets = [];
        foreach ($destinations as $destination) {
            $targets[] = $this->target($stream, $destination, $input['keys'][$destination->id] ?? null, $input['forKids']);
            $stream->forceFill(['targets' => $targets])->save(); // kept as they are made: an interrupted start can still be ended
        }

        $ticket = null;
        if (collect($targets)->contains(fn (array $t) => $t['status'] !== 'failed')) {
            $ticket = Str::random(48);
            $stream->forceFill(['ticket_hash' => hash('sha256', $ticket)])->save();
        } else {
            $stream->forceFill(['status' => 'failed', 'ended_at' => now()])->save();
        }

        return ['stream' => $stream, 'ticket' => $ticket];
    }

    /** The app takes the live video: once, from the same account, while the ticket is fresh. */
    public function claim(StreamLicense $license, string $ticket): ?LiveStream
    {
        $stream = LiveStream::where('ticket_hash', hash('sha256', $ticket))->where('user_id', $license->user_id)
            ->where('status', 'starting')->where('created_at', '>=', now()->subMinutes(self::TICKET_MINUTES))->first();
        if (! $stream) {
            return null;
        }
        $taken = LiveStream::whereKey($stream->id)->where('status', 'starting')->whereNotNull('ticket_hash')
            ->update(['status' => 'live', 'ticket_hash' => null, 'started_at' => now(), 'seen_at' => now(), 'updated_at' => now()]);

        return $taken ? $stream->refresh() : null;
    }

    /**
     * What the app says about each platform.
     *
     * @param  list<array{id: string, status: string, error?: ?string}>  $reports
     */
    public function report(LiveStream $stream, array $reports, bool $ended): void
    {
        if ($stream->isRunning()) {
            $reports = collect($reports)->keyBy('id');
            $targets = $stream->targets ?? [];
            foreach ($targets as $i => $target) {
                $report = $reports->get($target['id']);
                if (! $report || ! in_array($report['status'], self::TARGET_STATUSES, true) || $target['status'] === 'failed') {
                    continue;
                }
                $error = mb_substr(trim((string) ($report['error'] ?? '')), 0, 300) ?: null;
                if ($target['status'] !== $report['status'] && in_array($report['status'], ['live', 'failed'], true)) {
                    StreamDestination::whereKey($target['destinationId'])->where('user_id', $stream->user_id)
                        ->update($report['status'] === 'live' ? ['last_error' => null, 'last_used_at' => now()] : ['last_error' => $error]);
                }
                $targets[$i]['status'] = $report['status'];
                $targets[$i]['error'] = $error;
            }
            $stream->forceFill(['targets' => $targets, 'seen_at' => now()])->save();
        }
        if ($ended) {
            $this->finish($stream);
        }
    }

    /** Ends the live video on every platform, once. */
    public function finish(LiveStream $stream): void
    {
        $mine = LiveStream::whereKey($stream->id)->running()
            ->update(['status' => 'ended', 'ticket_hash' => null, 'ended_at' => now(), 'updated_at' => now()]);
        $stream->refresh();
        if (! $mine) {
            return;
        }
        $targets = $stream->targets ?? [];
        foreach ($targets as $i => $target) {
            if (! empty($target['broadcastId'])) {
                $this->end($stream, $target);
            }
            if (! empty($target['aheadId'])) {
                SocialPost::whereKey($target['aheadId'])->where('status', 'live')->update(['status' => 'published', 'updated_at' => now()]);
            }
            unset($targets[$i]['server'], $targets[$i]['key']);
            if ($target['status'] !== 'failed') {
                $targets[$i]['status'] = 'ended';
                $targets[$i]['error'] = null;
            }
        }
        $stream->forceFill(['targets' => $targets])->save();
    }

    /** Live videos whose app went quiet (the computer slept, lost power or its internet), and ones never picked up. */
    public function endAbandoned(): int
    {
        $silent = LiveStream::running()->where('seen_at', '<', now()->subMinutes(self::SILENT_MINUTES))->limit(50)->get();
        $silent->each(fn (LiveStream $stream) => $this->finish($stream));

        return $silent->count();
    }

    /**
     * The room's live video as everyone in it sees it, or null.
     *
     * @return array{since: int, on: list<string>}|null
     */
    public static function onAir(int $roomId): ?array
    {
        $stream = LiveStream::where('room_id', $roomId)->where('status', 'live')->latest('id')->first(['id', 'targets', 'started_at']);
        if (! $stream) {
            return null;
        }

        return [
            'since' => (int) $stream->started_at?->getTimestampMs(),
            'on' => collect($stream->targets ?? [])->whereNotIn('status', ['failed', 'ended'])
                ->map(fn (array $t) => $t['platform'] === 'custom' ? (string) $t['name'] : StreamPlatforms::name((string) $t['platform']))
                ->unique()->values()->all(),
        ];
    }

    // ------------------------------------------------------------------

    /** One live video at a time per account: the app sends one. A running one elsewhere is not cut off. */
    private function endEarlier(User $user, MeetRoom $room): void
    {
        foreach (LiveStream::where('user_id', $user->id)->running()->get() as $earlier) {
            if ($earlier->status === 'live' && $earlier->room_id !== (int) $room->id && $earlier->seen_at?->gt(now()->subMinutes(2))) {
                throw new RuntimeException('You are already live from another meeting (“'.$earlier->title.'”). Stop that live video first.');
            }
            $this->finish($earlier);
        }
    }

    /**
     * @param  array{server: string, key: string}|null  $fresh  the server and key typed for this live video (TikTok)
     * @return array<string, mixed>
     */
    private function target(LiveStream $stream, StreamDestination $destination, ?array $fresh, bool $forKids): array
    {
        $target = [
            'id' => 'd'.$destination->id,
            'destinationId' => (int) $destination->id,
            'platform' => (string) $destination->platform,
            'name' => (string) $destination->name,
            'server' => null,
            'key' => null,
            'broadcastId' => null,
            'watchUrl' => null,
            'status' => 'connecting',
            'error' => null,
        ];
        try {
            if ($destination->isAccount()) {
                $app = StreamApp::where('user_id', $destination->user_id)->where('platform', $destination->platform)->first()
                    ?? throw new RuntimeException('Connect '.StreamPlatforms::name($destination->platform).' again in Settings › Live streaming.');

                return $this->fromAhead($stream, $destination, $app, $target)
                    ?? array_merge($target, $this->platform($destination->platform)->start($destination, $app, $stream, $forKids));
            }
            if ($fresh !== null) {
                $destination->forceFill(['server_url' => $fresh['server'], 'stream_key' => $fresh['key']])->save();
            }
            if (! $destination->server_url || ! $destination->stream_key) {
                throw new RuntimeException('The stream key is missing. Add it in Settings › Live streaming.');
            }
            $target['server'] = $destination->server_url;
            $target['key'] = $destination->stream_key;
        } catch (Throwable $e) {
            $target['status'] = 'failed';
            $target['error'] = SafeErrors::say($e, StreamPlatforms::name($destination->platform).' could not be started. Try again in a moment.');
            $destination->forceFill(['last_error' => mb_substr($target['error'], 0, 500)])->save();
        }

        return $target;
    }

    /**
     * Going live on the video made ahead for this meeting, when there is one that still works.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>|null
     */
    private function fromAhead(LiveStream $stream, StreamDestination $destination, StreamApp $app, array $target): ?array
    {
        $ahead = $this->ahead->claim($stream, $destination);
        if (! $ahead) {
            return null;
        }
        try {
            $made = $this->ahead->platform($destination->platform)->startScheduled($destination, $app, $stream, (string) $ahead->external_id);
            $ahead->forceFill(['status' => 'live', 'error' => null])->save();

            return array_merge($target, $made, ['aheadId' => (int) $ahead->id]);
        } catch (Throwable $e) {
            // a new live video instead
            $ahead->forceFill(['status' => 'failed', 'error' => mb_substr(SafeErrors::say($e, 'The live video made ahead could not be used.'), 0, 500)])->save();

            return null;
        }
    }

    /** @param  array<string, mixed>  $target */
    private function end(LiveStream $stream, array $target): void
    {
        $destination = StreamDestination::where('user_id', $stream->user_id)->find($target['destinationId']);
        $app = StreamApp::where('user_id', $stream->user_id)->where('platform', $target['platform'])->first();
        if (! $destination || ! $app) {
            return; // disconnected meanwhile: the platform ends it by itself when the video stops
        }
        try {
            $this->platform($target['platform'])->stop($destination, $app, (string) $target['broadcastId']);
        } catch (Throwable $e) {
            if (! SafeErrors::isOwn($e)) { // a platform's own "no" needs nothing: it ends by itself when the video stops
                report($e);
            }
        }
    }
}
