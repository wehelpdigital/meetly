<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * How a webinar reaches its audience. The host's browser (meet-cast.js) makes
 * one video of the stage and puts it in the media storage in pieces of about
 * two seconds; the audience's pages (meet-watch.js) read them from there,
 * some seconds later. 200 people watching cost the host no extra upload and
 * the app's server almost nothing.
 *
 * Files of one run (meet_sessions.castKey), all through signed addresses (the
 * bucket stays private):
 *
 *   live/{castKey}/feed.json          rewritten about every 2 seconds by the host's page: what is on
 *                                     (soon | live | paused | ended), the newest pieces and their
 *                                     addresses, the chat's last lines, who is on the stage, the line
 *   live/{castKey}/{take}/init.mp4    what a player needs before the first piece
 *   live/{castKey}/{take}/{n}.m4s     the pieces (fragmented MP4: H.264 + AAC)
 *   live/{castKey}/{take}/list.m3u8   the same pieces as an HLS playlist, for Safari
 *
 * A take is one stretch of sending by one page: the host's page starts a new
 * one when it starts, comes back after a reload, or has to start over.
 *
 * Nothing is kept: pieces are deleted some minutes after they were shown, and
 * the folder once the webinar is over (sweep()).
 */
final class WebinarCast
{
    public const FOLDER = 'live';

    /** Pieces whose addresses the host's page gets at a time (two minutes). */
    public const BATCH = 60;

    /** Pieces kept behind the newest batch before they are deleted (about five minutes). */
    public const KEEP = 150;

    /** How long an address to write to works: the host's page asks for the next ones long before. */
    private const WRITE_MINUTES = 20;

    /** How long an address to read from works: longer than the longest webinar. */
    private const READ_HOURS = 12;

    /** A run nobody closed (every browser just went away) counts as over this long after it began: longer than any may last. */
    private const ABANDONED_HOURS = 12;

    /** A finished broadcast's files stay this long (seconds): the audience is some seconds behind, and a host who reloads carries on. */
    private const LINGER = 120;

    private const MIMES = ['json' => 'application/json', 'mp4' => 'video/mp4', 'm4s' => 'video/mp4', 'm3u8' => 'application/vnd.apple.mpegurl'];

    /**
     * The owner's page is in the webinar: it can put up the feed ("starting
     * soon"). Says whether it was live before (a reload), so it goes on.
     *
     * @return array{state: string, take: int, startedAt: int|null, feed: array{put: string, get: string}}
     */
    public static function open(MeetSession $s): array
    {
        $state = self::state($s);
        if ($state === null || $state === 'ended') {
            $state = $s->castStartedAt ? 'paused' : 'soon';
        }
        $s->forceFill(['castKey' => $s->castKey ?: Str::random(32), 'castState' => $state, 'castEndedAt' => null, 'castPurgedAt' => null])->save();

        return ['state' => $state, 'take' => (int) $s->castTake, 'startedAt' => $s->castStartedAt?->getTimestampMs(), 'feed' => self::file($s, 'feed.json')];
    }

    /**
     * $peerId's page starts sending: a new take, live for the audience.
     *
     * @return array<string, mixed>
     */
    public static function start(MeetSession $s, string $peerId): array
    {
        $s->forceFill([
            'castKey' => $s->castKey ?: Str::random(32),
            'castState' => 'live',
            'castTake' => (int) $s->castTake + 1,
            'castPeer' => $peerId,
            'castStartedAt' => $s->castStartedAt ?? now(),
            'castEndedAt' => null,
            'castPurgedAt' => null,
        ])->save();

        return [
            'take' => (int) $s->castTake,
            'startedAt' => $s->castStartedAt->getTimestampMs(),
            'init' => self::file($s, $s->castTake.'/init.mp4'),
        ] + self::pieces($s, 0);
    }

    /**
     * Addresses for the next pieces, from $from on (and fresh ones for the two files that are rewritten).
     *
     * @return array{pieces: list<array{n: int, put: string, get: string}>, feed: array{put: string, get: string}, list: array{put: string, get: string}}
     */
    public static function pieces(MeetSession $s, int $from): array
    {
        $pieces = [];
        for ($n = $from; $n < $from + self::BATCH; $n++) {
            $pieces[] = ['n' => $n] + self::file($s, $s->castTake.'/'.$n.'.m4s');
        }

        return ['pieces' => $pieces, 'feed' => self::file($s, 'feed.json'), 'list' => self::file($s, $s->castTake.'/list.m3u8')];
    }

    /** Is $take still the one that is live, sent by $peerId's page (not taken over by another tab, not over)? */
    public static function sends(MeetSession $s, string $peerId, int $take): bool
    {
        return $s->castState === 'live' && $s->castPeer === $peerId && (int) $s->castTake === $take;
    }

    /** What the broadcast is doing now: a "live" one whose page is gone (a browser that crashed) waits for its owner. */
    public static function state(MeetSession $s): ?string
    {
        return $s->castState === 'live' && ! self::senderIsHere($s) ? 'paused' : $s->castState;
    }

    /** The host stepped out: the audience waits (and spends no webinar time). */
    public static function pause(MeetSession $s, string $peerId): void
    {
        MeetSession::whereKey($s->id)->where('castState', 'live')->where('castPeer', $peerId)
            ->update(['castState' => 'paused', 'updated_at' => now()]);
        $s->refresh();
    }

    /** The run is over (MeetSessions::close): its files go once everyone has seen the end. */
    public static function end(MeetSession $s): void
    {
        MeetSession::whereKey($s->id)->whereNotNull('castKey')->whereNull('castEndedAt')
            ->update(['castState' => 'ended', 'castEndedAt' => now(), 'updated_at' => now()]);
        $s->refresh();
    }

    /**
     * Where an audience page finds the broadcast, or null while no host has opened the webinar yet.
     *
     * @return array{state: string, url: string}|null
     */
    public static function forViewer(?MeetSession $s): ?array
    {
        return $s && $s->castKey && $s->castState ? ['state' => $s->castState, 'url' => self::read($s, 'feed.json')] : null;
    }

    /** Is the broadcast on, with the page that sends it here? */
    public static function isOnAir(MeetRoom $room, ?MeetSession $s): bool
    {
        if (RecordedWebinars::isRecorded($room)) {
            return $s !== null && RecordedWebinars::state($room) === 'live'; // the video plays by itself, by the clock
        }

        return $room->isWebinar() && $s !== null && $s->castState === 'live' && self::senderIsHere($s);
    }

    /** Deletes the pieces that were shown some minutes ago: the $from'th and later are about to be made. */
    public static function forgetBefore(MeetSession $s, int $from): void
    {
        $until = $from - self::KEEP;
        $paths = [];
        for ($n = max(0, $until - self::BATCH); $n < $until; $n++) {
            $paths[] = self::path($s, $s->castTake.'/'.$n.'.m4s');
        }
        try {
            MediaStorage::deleteMany($paths);
        } catch (Throwable $e) {
            report($e); // the whole folder goes at the end anyway
        }
    }

    /** Deletes a finished broadcast's folder. */
    public static function purge(MeetSession $s): void
    {
        if (! $s->castKey || ! $s->castEndedAt || $s->castPurgedAt) {
            return;
        }
        if (! MediaStorage::disk()->deleteDirectory(self::FOLDER.'/'.$s->castKey)) {
            Log::warning('A webinar\'s video pieces could not be deleted yet', ['session' => $s->id]);

            return;
        }
        $s->forceFill(['castPurgedAt' => now()])->save();
    }

    /**
     * Deletes what finished broadcasts left in the storage (meet:prune, and
     * whenever a webinar is opened, so it does not depend on the scheduler).
     */
    public static function sweep(): int
    {
        MeetSession::whereNotNull('castKey')->whereNull('castEndedAt')->where('startedAt', '<', now()->subHours(self::ABANDONED_HOURS))
            ->limit(20)->get()->each(fn (MeetSession $s) => self::end($s));

        $sessions = MeetSession::whereBetween('castEndedAt', [now()->subDays(30), now()->subSeconds(self::LINGER)])
            ->whereNull('castPurgedAt')->orderBy('castEndedAt')->limit(20)->get();
        $sessions->each(fn (MeetSession $s) => rescue(fn () => self::purge($s)));

        return $sessions->count();
    }

    // ------------------------------------------------------------------

    private static function senderIsHere(MeetSession $s): bool
    {
        return MeetParticipant::where('peerId', $s->castPeer)->present()->exists();
    }

    private static function path(MeetSession $s, string $file): string
    {
        return self::FOLDER.'/'.$s->castKey.'/'.$file;
    }

    /** @return array{put: string, get: string} */
    private static function file(MeetSession $s, string $file): array
    {
        $signed = MediaStorage::disk()->temporaryUploadUrl(self::path($s, $file), now()->addMinutes(self::WRITE_MINUTES), [
            'ContentType' => self::MIMES[pathinfo($file, PATHINFO_EXTENSION)],
        ]);

        return ['put' => (string) (is_array($signed) ? $signed['url'] : $signed), 'get' => self::read($s, $file)];
    }

    private static function read(MeetSession $s, string $file): string
    {
        return MediaStorage::disk()->temporaryUrl(self::path($s, $file), now()->addHours(self::READ_HOURS));
    }
}
