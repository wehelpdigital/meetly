<?php

namespace App\Services\Meet;

use App\Models\MeetMedia;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Streaming\LiveStreams;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pre-recorded webinars (paid plans): at the set time a video from the
 * owner's library plays for the whole audience, at the same moment for
 * everyone (someone who comes in late joins in the middle), and the webinar
 * ends with the video. Nobody has to host it.
 *
 * The audience's pages work as in a live webinar (meet-watch.js): they read
 * the feed from the storage every few seconds and ask this server only every
 * half minute, so 200 people watching cost the app's one small server almost
 * nothing. Here the server writes the feed, since no host page makes one. It
 * has the shape of meet-cast.js's describe(), with `recorded` in place of a
 * take:
 *
 *   recorded  {url, startAt, duration, until, poster}: a signed address of the video file
 *             itself (read straight from the storage, with range requests), when it starts (ms,
 *             the server's clock), how long it is (seconds), until when the address works (ms)
 *             and a picture of it
 *   cues      the auto-pilot's products, calls to action, comments and banners at set moments of the video
 *             (Autopilot::forPages): the pages show each one at its moment, the same for everyone
 *   onscreen  {epochMs, product, comment} or null: the product card and the live video comment the
 *             hosts put on the screen (the stage's scene.product / scene.comment, times in seconds of
 *             the stage's clock from epochMs). A live webinar's pictures have them drawn in already;
 *             here the audience's pages draw them over the video (meet-watch.js)
 *
 * The feed (live/{castKey}/feed.json) is written when a run opens, when what
 * is on changes (soon → live → ended: looked at on every poll), after each
 * chat line and after the hosts show or hide a product or a comment (at once,
 * then at most every 2 seconds: the storage takes about one write a second per
 * file) and when people come or go (at most every 10 seconds). A change that has to wait is noted on the run (castDueAt) and
 * written by the next request that comes along.
 *
 * Webinar time is spent exactly as in a live webinar: while the video plays
 * with more people in than the plan holds (MeetMeter, through
 * WebinarCast::isOnAir). The video is the owner's library file: it is never
 * deleted here, only the feed is (WebinarCast::sweep).
 */
final class RecordedWebinars
{
    /** Videos every phone and computer plays (an iPhone plays no WebM). */
    public const MIMES = ['video/mp4', 'video/x-m4v', 'video/quicktime'];

    /** Seconds between two writes of the feed: after a chat line or a new state, and after people come or go. */
    public const SOON = 2;

    public const PEOPLE = 10;

    /** The video's address works this long from when the feed is written (a webinar runs 8 hours at most). */
    private const READ_HOURS = 12;

    /** A feed this old is written again, so the address in it never runs out. */
    private const RENEW_HOURS = 6;

    /** The run ends this many seconds after the video (its last frame gets everywhere first). */
    private const END_AFTER = 3;

    /** The chat's last lines in the feed, about 12 KB of them at most (as meet-cast.js). */
    private const CHAT_LINES = 30;

    private const CHAT_BYTES = 12000;

    /** A product or a comment taken off the screen longer ago than this (seconds) is left out of the feed. */
    private const GONE_AFTER = 60;

    /** What of scene.product and scene.comment the audience's pages draw (meet-products.js, meet-comments.js). */
    private const PRODUCT_KEYS = ['id', 'name', 'price', 'desc', 'code', 'img', 'url', 'short', 'at', 'until', 'out', 'style', 'look', 'anim', 'pos', 'size', 'stock', 'showStock', 'stockAnim', 'sale', 'box'];

    private const COMMENT_KEYS = ['key', 'src', 'name', 'body', 'pic', 'at', 'until', 'out', 'style', 'look', 'anim', 'pos', 'size'];

    /** Is this a webinar that plays a video by itself, with everything it needs to? */
    public static function isRecorded(MeetRoom $room): bool
    {
        return $room->isRecordedWebinar() && $room->videoMediaId && $room->scheduledAt !== null && (int) $room->videoSeconds > 0;
    }

    public static function startsAt(MeetRoom $room): ?Carbon
    {
        return $room->scheduledAt?->copy();
    }

    public static function endsAt(MeetRoom $room): ?Carbon
    {
        return $room->scheduledAt?->copy()->addSeconds((int) $room->videoSeconds);
    }

    /** What is on, by the clock: soon | live | ended. */
    public static function state(MeetRoom $room): string
    {
        if (now()->lt(self::startsAt($room))) {
            return 'soon';
        }

        return now()->lt(self::endsAt($room)) ? 'live' : 'ended';
    }

    /**
     * Is it over for its audience: the video ended, or a host ended it for everyone once it had started (so
     * nobody new comes in to watch the rest).
     */
    public static function isOver(MeetRoom $room): bool
    {
        if (! self::isRecorded($room)) {
            return false;
        }
        if (self::state($room) === 'ended') {
            return true;
        }
        if ($room->status !== 'ended' || ! $room->sessionId) {
            return false;
        }
        $last = MeetSession::whereKey($room->sessionId)->first(['endedAt', 'endReason']);

        return $last?->endedAt !== null && $last->endReason === 'host' && $last->endedAt->gte(self::startsAt($room));
    }

    // ------------------------------------------------------------------
    // The video
    // ------------------------------------------------------------------

    /** The owner's video this webinar plays, while it is in their library. */
    public static function video(MeetRoom $room): ?MeetMedia
    {
        return $room->videoMediaId ? self::videoFor((int) $room->usersId, (int) $room->videoMediaId) : null;
    }

    /** One of the user's ready videos a webinar can play, or null. */
    public static function videoFor(int $userId, int $mediaId): ?MeetMedia
    {
        return MeetMedia::active()->forUser($userId)->ready()->where('kind', 'video')->whereIn('mime', self::MIMES)->whereKey($mediaId)->first();
    }

    /**
     * The videos the user can pick for a webinar, newest first.
     *
     * @return Collection<int, array{id: int, name: string, seconds: ?float, size: string, thumb: ?string, url: string, date: ?string}>
     */
    public static function library(User $user): Collection
    {
        return MeetMedia::active()->forUser($user->id)->ready()->where('kind', 'video')->whereIn('mime', self::MIMES)
            ->orderByDesc('id')->limit(100)->get()
            ->map(fn (MeetMedia $m) => [
                'id' => (int) $m->id,
                'name' => $m->name,
                'seconds' => $m->durationSeconds(),
                'size' => $m->humanSize(),
                'thumb' => $m->thumbUrl(),
                'url' => $m->fileUrl(),
                'date' => $m->created_at?->format('M j, Y'),
            ])->values();
    }

    /** A webinar still to come (or on now) that plays this video, so it may not be deleted yet; null when none does. */
    public static function usedBy(MeetMedia $media): ?MeetRoom
    {
        return MeetRoom::active()->where('usersId', $media->usersId)->where('mode', 'webinar')->where('webinarKind', 'recorded')
            ->where('videoMediaId', $media->id)->orderBy('scheduledAt')->get()
            ->first(fn (MeetRoom $room) => $room->scheduledAt === null || self::endsAt($room)->isFuture());
    }

    /** "Your webinar “Launch” on Dec 24 at 7:00 PM plays this video." for a refusal to delete it. */
    public static function usedByMessage(MeetRoom $room): string
    {
        $when = $room->scheduledAt?->copy()->timezone('Asia/Manila')->format('M j \a\t g:i A');

        return 'Your webinar “'.$room->title.'”'.($when ? ' on '.$when : '').' plays this video. Pick another video for it, or delete that webinar, first.';
    }

    // ------------------------------------------------------------------
    // What the room's pages are told
    // ------------------------------------------------------------------

    /**
     * What the room page knows of it at once (window.MEET.webinar.recorded): when the video starts, how long it
     * is and its picture. The owner's page also gets the video's address (through this app, so their stage can
     * draw it, and record it or send it live from their computer). The audience gets its address from the feed.
     *
     * @return array{startAt: int, duration: int, poster: ?string, cues: list<array<string, mixed>>, name?: string, url?: string, mediaId?: int}
     */
    public static function forPage(MeetRoom $room, bool $owner): array
    {
        $media = self::video($room);
        $out = [
            'startAt' => (int) self::startsAt($room)->getTimestampMs(),
            'duration' => (int) $room->videoSeconds,
            'poster' => $media ? MediaStorage::assetUrl($media->thumbPath) : null,
            'cues' => Autopilot::forPages($room),
        ];
        if ($owner && $media) {
            $out += ['name' => $media->name, 'url' => $media->publicUrl(self::READ_HOURS), 'mediaId' => (int) $media->id];
        }

        return $out;
    }

    /**
     * What the people on the stage are told on every poll (meet-cast.js: Cast.onAir, the clock in its bar).
     *
     * @return array{state: string, startedAt: int|null, take: int, mine: bool, recorded: bool}
     */
    public static function forStage(MeetRoom $room): array
    {
        $state = self::state($room);

        return ['state' => $state, 'startedAt' => $state === 'soon' ? null : (int) self::startsAt($room)->getTimestampMs(), 'take' => 0, 'mine' => false, 'recorded' => true];
    }

    // ------------------------------------------------------------------
    // A run (meet_sessions) and its feed
    // ------------------------------------------------------------------

    /**
     * How long a new run may last: the plan's length, or longer when the video would be cut off otherwise
     * (someone came in hours before it starts). The run ends with the video anyway (finished()).
     */
    public static function lastsUntil(MeetRoom $room, ?Carbon $endsAt): ?Carbon
    {
        $videoEnds = self::isRecorded($room) ? self::endsAt($room) : null;
        if ($endsAt === null || $videoEnds === null || $videoEnds->isPast()) {
            return $endsAt;
        }

        return $endsAt->max($videoEnds->addMinutes(10));
    }

    /** Someone came in: the run's feed is made (or made again), or told who is here. */
    public static function entered(MeetRoom $room, MeetSession $s): void
    {
        if (! $s->castKey || $s->castEndedAt !== null) {
            self::open($room, $s);
        } else {
            self::changed($room, $s, self::PEOPLE);
        }
    }

    /** Someone left: the feed says so within a few seconds. */
    public static function left(MeetRoom $room, MeetSession $s): void
    {
        if ($s->castKey) {
            self::changed($room, $s, self::PEOPLE);
        }
    }

    /**
     * A chat line: the audience reads it within a few seconds. When the feed was written a moment ago, the line
     * goes in as soon as the storage takes the next write: this request waits for that after its answer (one
     * request a run at a time does).
     */
    public static function chatted(MeetRoom $room, MeetSession $s): void
    {
        self::soon($room, $s);
    }

    /** The auto-pilot's cues changed (the owner saved them): a run on now gets them in its feed within a few seconds. */
    public static function cuesChanged(MeetRoom $room): void
    {
        if (self::isRecorded($room) && ($s = MeetSessions::current($room)) && $s->castKey) {
            self::soon($room, $s);
        }
    }

    /** The hosts showed or hid a product or a comment (the stage was saved): the audience sees it within a few seconds. */
    public static function staged(MeetRoom $room, MeetSession $s): void
    {
        self::soon($room, $s);
    }

    /** Something the audience reads changed: written at once, or as soon as the storage takes the next write. */
    private static function soon(MeetRoom $room, MeetSession $s): void
    {
        if (! $s->castKey) {
            self::open($room, $s);

            return;
        }
        if (! self::changed($room, $s, self::SOON) || $s->castDueAt === null) {
            return;
        }
        $due = $s->castDueAt->copy();
        defer(function () use ($room, $s, $due) {
            $wait = (int) now()->diffInMilliseconds($due, false);
            if ($wait > 0 && $wait <= (self::SOON + 1) * 1000) {
                usleep($wait * 1000);
            }
            $fresh = MeetSession::find($s->id);
            if ($fresh && $fresh->endedAt === null) {
                self::flush($room, $fresh);
            }
        });
    }

    /**
     * Every poll: the video started or ended (the feed says so at once), the feed is getting old (a fresh
     * address for the video), or a change waits to be written.
     */
    public static function tick(MeetRoom $room, MeetSession $s): void
    {
        if (! $s->castKey || $s->castEndedAt !== null) {
            self::open($room, $s);

            return;
        }
        $old = $s->castWrittenAt === null || $s->castWrittenAt->lt(now()->subHours(self::RENEW_HOURS));
        if ($old || $s->castState !== self::state($room)) {
            self::changed($room, $s, self::SOON);
        } else {
            self::flush($room, $s);
        }
    }

    /** Should this run end now: the video is over, and the run was on while it played. */
    public static function finished(MeetRoom $room, MeetSession $s): bool
    {
        $end = self::endsAt($room);

        return $end !== null && $s->startedAt->lt($end) && now()->gte($end->addSeconds(self::END_AFTER));
    }

    /** The run closed (the video ended, a host ended it): its last feed says so, and an audience still there stops. */
    public static function closed(MeetSession $s, string $reason): void
    {
        if (! $s->castKey || $reason === 'empty') {
            return;
        }
        $room = MeetRoom::find($s->roomId);
        if ($room && self::isRecorded($room)) {
            self::write($room, $s, 'ended');
        }
    }

    /**
     * Something the audience should see changed: the feed is written now, or once $gap seconds have passed since
     * the last write (by whichever request comes next). Says whether this call moved the next write earlier.
     */
    public static function changed(MeetRoom $room, MeetSession $s, int $gap): bool
    {
        $due = $s->castWrittenAt ? $s->castWrittenAt->copy()->addSeconds($gap)->max(now()) : now();
        $moved = false;
        if ($s->castDueAt === null || $due->lt($s->castDueAt)) {
            // only ever earlier: a chat line due now is not put off by someone coming in
            $moved = MeetSession::whereKey($s->id)
                ->where(fn ($q) => $q->whereNull('castDueAt')->orWhere('castDueAt', '>', $due))
                ->update(['castDueAt' => $due]) > 0;
            $s->forceFill(['castDueAt' => $due])->syncOriginalAttribute('castDueAt');
        }
        self::flush($room, $s);

        return $moved;
    }

    /** Writes the feed when a change is due, unless another request is writing it this very moment. */
    public static function flush(MeetRoom $room, MeetSession $s): void
    {
        if ($s->castDueAt === null || $s->castDueAt->gt(now())) {
            return;
        }
        $won = MeetSession::whereKey($s->id)->whereNotNull('castDueAt')->where('castDueAt', '<=', now())
            ->update(['castDueAt' => null, 'castWrittenAt' => now()]) > 0;
        $s->forceFill(['castDueAt' => null])->syncOriginalAttribute('castDueAt');
        if ($won) {
            self::write($room, $s);
        }
    }

    /** The run's feed, made for the first time (or again, for a run carried on after everyone had left). */
    private static function open(MeetRoom $room, MeetSession $s): void
    {
        $s->forceFill(['castKey' => $s->castKey ?: Str::random(32), 'castEndedAt' => null, 'castPurgedAt' => null, 'castDueAt' => null])->save();
        self::write($room, $s);
    }

    /** Puts the feed in the storage. $state: what it tells (null: by the clock). */
    private static function write(MeetRoom $room, MeetSession $s, ?string $state = null): void
    {
        $state ??= self::state($room);
        try {
            $json = json_encode(self::feed($room, $s, $state), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            MediaStorage::putBytes(WebinarCast::FOLDER.'/'.$s->castKey.'/feed.json', $json, 'application/json');
        } catch (Throwable $e) {
            report($e);
            // the next request that comes along tries again
            MeetSession::whereKey($s->id)->whereNull('castDueAt')->update(['castDueAt' => now()->addSeconds(5)]);

            return;
        }
        $fields = ['castState' => $state, 'castWrittenAt' => now(), 'castStartedAt' => $state === 'soon' ? null : self::startsAt($room)];
        MeetSession::whereKey($s->id)->when($state !== 'ended', fn ($q) => $q->whereNull('castEndedAt'))->update($fields);
        $s->forceFill($fields)->syncOriginalAttributes(array_keys($fields));
    }

    /**
     * What the audience's pages read (meet-watch.js): the shape of meet-cast.js's describe().
     *
     * @return array<string, mixed>
     */
    public static function feed(MeetRoom $room, MeetSession $s, string $state): array
    {
        $media = self::video($room);
        $startAt = (int) self::startsAt($room)->getTimestampMs();
        $until = now()->addHours(self::READ_HOURS);
        $here = MeetParticipant::inRoom((int) $room->id)->present()->orderBy('joinedAt')->orderBy('id')
            ->get(['id', 'peerId', 'name', 'headline', 'role', 'stage', 'meta', 'joinedAt']);
        $stage = $here->filter(fn (MeetParticipant $p) => MeetRooms::canPublish($room, $p))->values();

        return [
            'v' => 1,
            'at' => MeetRooms::nowMs(),
            'state' => $state,
            'startedAt' => $state === 'soon' ? null : $startAt,
            'take' => null,
            'recorded' => [
                'url' => $media ? self::videoUrl($media, $until) : null,
                'startAt' => $startAt,
                'duration' => (int) $room->videoSeconds,
                'until' => (int) $until->getTimestampMs(),
                'poster' => $media ? MediaStorage::assetUrl($media->thumbPath) : null,
            ],
            'message' => null,
            'count' => $here->count() - $stage->count(),
            'people' => $stage->map(fn (MeetParticipant $p) => [
                'peerId' => $p->peerId,
                'name' => $p->name,
                'headline' => $p->headline,
                'role' => $p->role,
                'stage' => $p->isHost() ? 'host' : (string) $p->stage,
                'joinedAt' => $p->joinedAt?->getTimestampMs(),
                'meta' => ['mic' => (bool) ($p->meta['mic'] ?? false), 'cam' => (bool) ($p->meta['cam'] ?? false), 'sharing' => (bool) ($p->meta['sharing'] ?? false)],
            ])->all(),
            'hands' => array_map(fn (array $q) => [$q['peerId'], $q['stage'] === 'audience' ? 'hand' : $q['stage']], WebinarStage::queue((int) $room->id)),
            'wake' => [],
            'chat' => self::recentChat($room, $s),
            'onscreen' => self::onScreen($room),
            'cues' => Autopilot::forPages($room),
            'recording' => MeetRecording::where('roomId', $room->id)->where('status', 'recording')->where('delete_status', 'active')->exists(),
            'live' => LiveStreams::onAir((int) $room->id),
            'room' => ['title' => $room->title, 'locked' => $room->lockedAt !== null, 'settings' => MeetRooms::state($room)['settings']],
        ];
    }

    /**
     * The product and the comment on the screen now, or just taken off (they leave with their animation), as
     * the stage has them; null when there is neither.
     *
     * @return array{epochMs: int, product: ?array<string, mixed>, comment: ?array<string, mixed>}|null
     */
    public static function onScreen(MeetRoom $room): ?array
    {
        $fresh = MeetRoom::whereKey($room->id)->first(['id', 'scene', 'epochMs']);
        $scene = $fresh && is_string($fresh->scene) ? json_decode($fresh->scene, true) : null;
        $epochMs = (int) ($fresh?->epochMs ?? 0);
        if (! is_array($scene) || $epochMs <= 0) {
            return null;
        }
        $t = (MeetRooms::nowMs() - $epochMs) / 1000;
        $pick = function (mixed $item, array $keys, string $needs) use ($t): ?array {
            if (! is_array($item) || empty($item[$needs])) {
                return null;
            }
            $ends = array_filter([(float) ($item['out'] ?? 0), (float) ($item['until'] ?? 0), ($item['sale']['after'] ?? null) === 'hide' ? (float) ($item['sale']['until'] ?? 0) : 0.0]);
            $end = $ends ? min($ends) : 0.0;

            return $end > 0 && $t > $end + self::GONE_AFTER ? null : array_intersect_key($item, array_flip($keys));
        };
        $product = $pick($scene['product'] ?? null, self::PRODUCT_KEYS, 'id');
        $comment = $pick($scene['comment'] ?? null, self::COMMENT_KEYS, 'body');

        return $product || $comment ? ['epochMs' => $epochMs, 'product' => $product, 'comment' => $comment] : null;
    }

    /**
     * The video's address for the audience: straight from the bucket, never through this app (200 people at once),
     * signed until $until. On a local disk (development) it goes through the app, which answers range requests.
     */
    private static function videoUrl(MeetMedia $media, Carbon $until): string
    {
        if (! MediaStorage::onBucket()) {
            return $media->publicUrl(self::READ_HOURS);
        }

        return MediaStorage::disk()->temporaryUrl((string) $media->path, $until, ['ResponseContentType' => $media->mime ?: 'video/mp4']);
    }

    /**
     * The chat of this run (not the private messages): its last lines, about 12 KB at most.
     *
     * @return list<array<string, mixed>>
     */
    private static function recentChat(MeetRoom $room, MeetSession $s): array
    {
        $lines = MeetMessage::active()->forEveryone()->with('media')->where('roomId', $room->id)
            ->where('created_at', '>=', $s->startedAt->copy()->subSecond())
            ->orderByDesc('id')->limit(self::CHAT_LINES)->get();
        $out = [];
        $size = 0;
        foreach ($lines as $line) {
            $one = $line->toClient();
            $size += strlen((string) json_encode($one));
            if ($size > self::CHAT_BYTES && $out) {
                break;
            }
            array_unshift($out, $one);
        }

        return $out;
    }
}
