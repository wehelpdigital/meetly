<?php

namespace App\Services\Streaming;

use App\Models\LiveComment;
use App\Models\LiveStream;
use App\Models\MeetMessage;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Selling\Products;
use App\Support\BannedWords;
use App\Support\SafeErrors;
use App\Support\StreamPlatforms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The comments under a meeting's live video on Facebook and YouTube, so the
 * host reads them in the meeting (and in a window of their own), puts one on
 * the screen, and, when they choose, everyone in the meeting sees them in
 * its chat.
 *
 * Nothing runs in the background: while the host's page is live it asks
 * (MeetCommentsController) every few seconds, and each platform is read when
 * its turn comes (YouTube says how long to wait; Facebook about every 8
 * seconds), one read at a time per live video.
 *
 * The room's stage keeps the host's choices (scene.social, meet-comments.js):
 *   toChat  show the comments in the meeting's chat
 *   banned  words that keep a comment off the screen and out of the chat (it stays in the host's list, greyed);
 *           the owner's own list (Settings > Chat, App\Support\BannedWords) counts too
 *
 * A comment that is a product's code (App\Services\Selling\Products) gets the
 * product's link back: a private message on Facebook where the app may send
 * one, otherwise a reply under it (on YouTube in the live chat), once per
 * person and product.
 */
final class LiveComments
{
    /** Banned words a room keeps at most, and how long one may be. */
    public const BANNED_MAX = 200;

    public const BANNED_LENGTH = 40;

    /** Answers to product codes in one read at most (each is a call to the platform). */
    private const REPLIES_PER_READ = 8;

    /** How long a comment shown in the meeting's chat may be. */
    private const IN_CHAT = 500;

    public function __construct(private LiveStreams $streams, private Products $products) {}

    /** The room's live video now, or else its latest one. */
    public static function streamOf(MeetRoom $room): ?LiveStream
    {
        return LiveStream::where('room_id', $room->id)->whereIn('status', ['live', 'starting', 'ended'])->latest('id')->first();
    }

    /**
     * The host's choices from the room's stage; the banned words are the room's and its owner's (Settings > Chat).
     *
     * @return array{toChat: bool, banned: list<string>}
     */
    public static function settings(?MeetRoom $room): array
    {
        $social = $room?->sceneArray()['social'] ?? null;
        $social = is_array($social) ? $social : [];
        $banned = [];
        foreach (array_slice(is_array($social['banned'] ?? null) ? $social['banned'] : [], 0, self::BANNED_MAX) as $word) {
            $word = is_string($word) ? mb_strtolower(trim($word)) : '';
            if ($word !== '' && mb_strlen($word) <= self::BANNED_LENGTH) {
                $banned[] = $word;
            }
        }

        $banned = array_merge(BannedWords::forUser($room?->owner), $banned);

        return ['toChat' => (bool) ($social['toChat'] ?? false), 'banned' => array_values(array_unique($banned))];
    }

    /** Has $text one of the banned words (or phrases), as a whole word, whatever its capitals? */
    public static function hasBanned(string $text, array $banned): bool
    {
        return BannedWords::has($text, $banned);
    }

    /** Reads each platform whose turn it is, while the live video is on. */
    public function refresh(LiveStream $stream): void
    {
        if ($stream->status !== 'live') {
            return;
        }
        Cache::lock('live-comments:'.$stream->id, 40)->get(function () use ($stream) {
            $this->read($stream->fresh());
        });
    }

    /**
     * What the host's pages show: the live video's comments after $after (the last 150 at first), how many
     * watch on each platform, and why a platform's comments can't be read.
     *
     * @return array{stream: ?array{id: int, status: string, title: string}, comments: list<array<string, mixed>>, viewers: list<array{name: string, platform: string, now: int, peak: int}>, problems: list<string>}
     */
    public function forRoom(MeetRoom $room, int $after): array
    {
        $stream = self::streamOf($room);
        if (! $stream) {
            return ['stream' => null, 'comments' => [], 'viewers' => [], 'problems' => []];
        }
        $rows = LiveComment::where('live_stream_id', $stream->id);
        $rows = $after > 0
            ? $rows->where('id', '>', $after)->orderBy('id')->limit(200)->get()
            : $rows->orderByDesc('id')->limit(150)->get()->reverse()->values();

        $banned = self::settings($room)['banned'];
        $targets = collect($stream->targets ?? [])->keyBy('id');
        $problems = [];
        foreach ((array) ($stream->chat_state ?? []) as $id => $state) {
            if (! empty($state['error']) && $targets->has($id)) {
                $problems[] = $targets[$id]['name'].' ('.StreamPlatforms::name((string) $targets[$id]['platform']).'): '.$state['error'];
            }
        }

        return [
            'stream' => ['id' => (int) $stream->id, 'status' => (string) $stream->status, 'title' => (string) $stream->title],
            // hidden: a banned word when it came, or one the host added since
            'comments' => $rows->map(function (LiveComment $comment) use ($banned) {
                $client = $comment->toClient();
                $client['hidden'] = $client['hidden'] || self::hasBanned((string) $comment->body, $banned);

                return $client;
            })->values()->all(),
            'viewers' => collect((array) ($stream->viewers ?? []))->filter(fn ($v, $id) => $targets->has($id))->map(fn ($v, $id) => [
                'name' => (string) $targets[$id]['name'],
                'platform' => (string) $targets[$id]['platform'],
                'now' => (int) ($v['now'] ?? 0),
                'peak' => (int) ($v['peak'] ?? 0),
            ])->values()->all(),
            'problems' => $problems,
        ];
    }

    // ------------------------------------------------------------------

    private function read(?LiveStream $stream): void
    {
        if (! $stream || $stream->status !== 'live') {
            return;
        }
        $room = MeetRoom::find($stream->room_id);
        $owner = User::find($stream->user_id);
        if (! $room || ! $owner) {
            return;
        }
        $settings = self::settings($room);
        $state = (array) ($stream->chat_state ?? []);
        $viewers = (array) ($stream->viewers ?? []);
        $replies = self::REPLIES_PER_READ;

        foreach ($stream->targets ?? [] as $target) {
            if (! in_array($target['platform'], ['facebook', 'youtube'], true) || empty($target['broadcastId']) || in_array($target['status'], ['failed', 'ended'], true)) {
                continue;
            }
            $mine = (array) ($state[$target['id']] ?? []);
            if ((int) ($mine['next'] ?? 0) > now()->getTimestamp()) {
                continue;
            }
            $destination = StreamDestination::where('user_id', $stream->user_id)->find($target['destinationId']);
            $app = StreamApp::where('user_id', $stream->user_id)->where('platform', $target['platform'])->first();
            if (! $destination || ! $app) {
                $state[$target['id']] = ['error' => 'It was disconnected from LemonJuice.', 'next' => now()->getTimestamp() + 600] + $mine;

                continue;
            }
            $platform = $this->streams->platform($target['platform']);
            if (! $platform instanceof ReadsComments) {
                continue;
            }
            try {
                $got = $platform->comments($destination, $app, (string) $target['broadcastId'], (array) ($mine['read'] ?? []));
                $mine['read'] = $got['state'];
                $mine['next'] = now()->getTimestamp() + max(3, $got['wait']);
                $mine['error'] = null;
                if ($got['viewers'] !== null) {
                    $viewers[$target['id']] = ['now' => $got['viewers'], 'peak' => max($got['viewers'], (int) ($viewers[$target['id']]['peak'] ?? 0))];
                }
                $this->keep($stream, $room, $owner, $target, $got['comments'], $settings, $platform, $destination, $app, $mine['read'], $replies);
            } catch (Throwable $e) {
                $mine['error'] = SafeErrors::say($e, 'The comments could not be read just now.');
                $mine['next'] = now()->getTimestamp() + (str_contains($mine['error'], 'closed') ? 600 : 60);
            }
            $state[$target['id']] = $mine;
        }

        $stream->forceFill(['chat_state' => $state, 'viewers' => $viewers, 'chat_checked_at' => now()])->save();
    }

    /**
     * The comments read from one platform: kept once each, into the meeting's chat when the host wants that,
     * and product codes answered.
     *
     * @param  array<string, mixed>  $target
     * @param  list<array{id: string, author: string, authorId: ?string, picture: ?string, body: string, at: ?string, own: bool}>  $comments
     * @param  array{toChat: bool, banned: list<string>}  $settings
     * @param  array<string, mixed>  $readState
     */
    private function keep(LiveStream $stream, MeetRoom $room, User $owner, array $target, array $comments, array $settings, ReadsComments $platform,
        StreamDestination $destination, StreamApp $app, array $readState, int &$replies): void
    {
        if (! $comments) {
            return;
        }
        $known = LiveComment::where('live_stream_id', $stream->id)->whereIn('external_id', array_column($comments, 'id'))->pluck('external_id')->flip();
        $selling = Products::allowed($owner);
        foreach ($comments as $c) {
            $body = MeetRooms::clean($c['body'], 2000, true);
            if ($known->has($c['id']) || $body === '' || ($c['own'] && str_contains($body, '/go/'))) {
                continue; // read before, empty, or one of LemonJuice's own answers
            }
            $author = MeetRooms::clean($c['author'], 120) ?: 'Viewer';
            $hidden = $settings['banned'] && (self::hasBanned($body, $settings['banned']) || self::hasBanned($author, $settings['banned']));
            $comment = LiveComment::create([
                'live_stream_id' => $stream->id,
                'room_id' => $room->id,
                'platform' => $target['platform'],
                'target' => $target['id'],
                'external_id' => mb_substr($c['id'], 0, 190),
                'author' => $author,
                'author_id' => $c['authorId'] !== null ? mb_substr($c['authorId'], 0, 120) : null,
                'picture_url' => $c['picture'] && str_starts_with($c['picture'], 'https://') && strlen($c['picture']) <= 1000 ? $c['picture'] : null,
                'body' => $body,
                'banned' => $hidden,
                'posted_at' => $this->when($c['at']),
            ]);
            if ($hidden) {
                continue;
            }
            if ($settings['toChat']) {
                MeetMessage::create([
                    'roomId' => $room->id,
                    'name' => mb_substr($author, 0, 80),
                    'body' => mb_substr($body, 0, self::IN_CHAT),
                    'kind' => 'social',
                    'source' => $target['platform'],
                    'delete_status' => 'active',
                ]);
            }
            $product = $selling && ! $c['own'] ? $this->products->byCode((int) $owner->id, $body) : null;
            if ($product) {
                $this->answer($stream, $room, $comment, $product, $platform, $destination, $app, $readState, $replies);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $readState
     */
    private function answer(LiveStream $stream, MeetRoom $room, LiveComment $comment, Product $product, ReadsComments $platform,
        StreamDestination $destination, StreamApp $app, array $readState, int &$replies): void
    {
        $asked = LiveComment::where('live_stream_id', $stream->id)->where('product_code', $product->code)->whereKeyNot($comment->id)
            ->where(fn ($q) => $comment->author_id !== null ? $q->where('author_id', $comment->author_id) : $q->where('author', $comment->author))->exists();
        if ($asked || $replies <= 0) {
            $comment->forceFill(['product_code' => $product->code, 'sent' => $asked ? 'again' : null])->save();
            if (! $asked) {
                // no replies left this time: it still asked, so it counts in the reports
                $this->products->recordComment($product, $room, (string) $comment->platform, (string) $comment->author, null);
            }

            return;
        }
        $replies--;
        try {
            $sent = $platform->reply($destination, $app, $readState, (string) $comment->external_id,
                Products::replyText($product, (string) $comment->author, $room, (string) $comment->platform));
        } catch (Throwable $e) {
            if (! SafeErrors::isOwn($e)) {
                report($e);
            }
            $sent = 'failed';
        }
        $comment->forceFill(['product_code' => $product->code, 'sent' => $sent])->save();
        $this->products->recordComment($product, $room, (string) $comment->platform, (string) $comment->author, $sent === 'failed' ? null : $sent);
    }

    private function when(?string $at): ?Carbon
    {
        if (! $at) {
            return now();
        }
        try {
            return Carbon::parse($at)->timezone(config('app.timezone'));
        } catch (Throwable) {
            return now();
        }
    }
}
