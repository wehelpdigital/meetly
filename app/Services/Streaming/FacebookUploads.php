<?php

namespace App\Services\Streaming;

use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Videos from the video editor posted on the person's own Facebook Page, now
 * or at a set time, on every plan. The Page is one connected in Settings ›
 * Live streaming. Its token never goes to the browser, so the browser sends
 * the file to Meetly in pieces and each piece goes straight on to Facebook:
 * Meetly keeps none of it (meet-cloud.js, kind relay).
 *
 *   pages   the connected Pages a video can go to
 *   start   opens Facebook's upload on one Page; it is remembered (in the cache) until it is finished
 *   piece   one piece of the file, passed on; Facebook says which bytes it wants next
 *   done    the video put on the Page (or scheduled), and kept in the post calendar
 *   failed  the upload let go
 */
final class FacebookUploads
{
    /** Facebook takes Page videos of up to 10 GB. */
    public const MAX_BYTES = 10 * 1024 * 1024 * 1024;

    /** The most one piece may be (the browser sends less when Facebook asks for less). */
    public const PIECE_BYTES = 4 * 1024 * 1024;

    public function __construct(private FacebookLive $facebook) {}

    /** @return list<array{id: int, name: string, picture: ?string}> */
    public function pages(User $user): array
    {
        if (! $this->app($user)) {
            return [];
        }

        return StreamDestination::where('user_id', $user->id)->where('platform', 'facebook')->where('kind', 'account')->orderBy('name')->get()
            ->map(fn (StreamDestination $page) => ['id' => $page->id, 'name' => (string) $page->name, 'picture' => $page->picture_url])
            ->values()->all();
    }

    /**
     * @param  array{title: string, description: string, publishAt: ?Carbon}  $video
     * @return array{kind: string, where: string, name: string, start: int, end: int, piece: int} what meet-cloud.js needs to send the file
     */
    public function start(User $user, int $pageId, string $upload, array $video, int $bytes): array
    {
        [$page, $app] = $this->page($user, $pageId);
        if ($bytes < 1 || $bytes > self::MAX_BYTES) {
            throw new RuntimeException('That file can’t go to Facebook: it is empty or bigger than 10 GB.');
        }
        $open = $this->facebook->openVideo($page, $app, $bytes);
        Cache::put(self::key($user, $upload), [
            'page' => $page->id,
            'session' => $open['session'],
            'video' => $open['video'],
            'bytes' => $bytes,
            'title' => $video['title'],
            'description' => $video['description'],
            'publishAt' => $video['publishAt']?->getTimestamp(),
        ], now()->addDays(2));

        return ['kind' => 'relay', 'where' => 'Facebook', 'name' => (string) $page->name, 'start' => $open['start'], 'end' => $open['end'], 'piece' => self::PIECE_BYTES];
    }

    /** @return array{start: int, end: int} the bytes Facebook wants next (start = end = the size: all there) */
    public function piece(User $user, string $upload, int $start, string $bytes): array
    {
        $sent = $this->sent($user, $upload);
        if ($bytes === '' || strlen($bytes) > self::PIECE_BYTES || $start < 0 || $start + strlen($bytes) > $sent['bytes']) {
            throw new RuntimeException('That piece of the video does not fit. Start the upload again.');
        }
        [$page, $app] = $this->page($user, (int) $sent['page']);

        return $this->facebook->sendVideoPiece($page, $app, (string) $sent['session'], $start, $bytes);
    }

    /** @return array{id: string, post: int, url: string, name: string, publishAt: ?string} */
    public function done(User $user, string $upload): array
    {
        $sent = $this->sent($user, $upload);
        [$page, $app] = $this->page($user, (int) $sent['page']);
        $at = $sent['publishAt'] ? Carbon::createFromTimestamp($sent['publishAt'], config('app.timezone')) : null;
        $this->facebook->finishVideo($page, $app, (string) $sent['session'], [
            'title' => (string) $sent['title'],
            'description' => (string) $sent['description'],
            'publishAt' => $at,
        ]);
        Cache::forget(self::key($user, $upload));
        $url = 'https://www.facebook.com/'.rawurlencode((string) $page->external_id).'/videos/'.rawurlencode((string) $sent['video']).'/';
        $post = SocialPost::create([
            'user_id' => $user->id,
            'destination_id' => $page->id,
            'platform' => 'facebook',
            'kind' => 'video',
            'where_name' => (string) $page->name,
            'title' => mb_substr((string) $sent['title'], 0, 150),
            'external_id' => (string) $sent['video'],
            'url' => $url,
            'status' => $at ? 'scheduled' : 'processing',
            'publish_at' => $at ?? now(),
            'checked_at' => now(),
        ]);

        return ['id' => (string) $sent['video'], 'post' => $post->id, 'url' => $url, 'name' => (string) $page->name, 'publishAt' => $at ? $post->toCalendar()['whenLabel'] : null];
    }

    /** Lets go of an upload that will not be finished (nothing is said when Facebook has let go already). */
    public function failed(User $user, string $upload): void
    {
        $sent = Cache::pull(self::key($user, $upload));
        if (! is_array($sent)) {
            return;
        }
        try {
            [$page, $app] = $this->page($user, (int) $sent['page']);
            $this->facebook->cancelVideo($page, $app, (string) $sent['session']);
        } catch (RuntimeException) {
            // it lapses by itself
        }
    }

    /** @return array<string, mixed> */
    private function sent(User $user, string $upload): array
    {
        $sent = Cache::get(self::key($user, $upload));
        if (! is_array($sent)) {
            throw new RuntimeException('Start posting the video first.');
        }

        return $sent;
    }

    /** @return array{0: StreamDestination, 1: StreamApp} */
    private function page(User $user, int $pageId): array
    {
        $app = $this->app($user);
        $page = $app ? StreamDestination::where('user_id', $user->id)->where('platform', 'facebook')->where('kind', 'account')->whereKey($pageId)->first() : null;
        if (! $page) {
            throw new RuntimeException('That Facebook Page is not connected any more. Connect it again in Settings › Live streaming.');
        }

        return [$page, $app];
    }

    private function app(User $user): ?StreamApp
    {
        return StreamApp::where('user_id', $user->id)->where('platform', 'facebook')->first();
    }

    private static function key(User $user, string $upload): string
    {
        return 'facebook-upload:'.$user->id.':'.$upload;
    }
}
