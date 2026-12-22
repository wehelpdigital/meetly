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
 * Videos from the video editor uploaded to the person's own YouTube channel,
 * on every plan. The channel is one connected in Settings › Live streaming
 * (through the account's own Google project). Meetly opens the upload and
 * checks the video once YouTube has it; the browser sends the file itself
 * (meet-cloud.js), so Meetly never holds the video.
 *
 *   channels   the connected channels a video can go to
 *   start      opens the upload on one channel; it is remembered (in the cache) until it arrives
 *   done       the video YouTube made, checked on that channel, with its links; kept in the post calendar
 *              (with publishAt it stays private until YouTube makes it public at that time)
 */
final class YouTubeUploads
{
    /** YouTube takes files of up to 256 GB. */
    public const MAX_BYTES = 256 * 1024 * 1024 * 1024;

    /** YouTube's own choices for who can watch. */
    public const PRIVACY = ['private', 'unlisted', 'public'];

    public function __construct(private YouTubeLive $youtube) {}

    /** @return list<array{id: int, name: string, picture: ?string}> */
    public function channels(User $user): array
    {
        if (! $this->app($user)) {
            return [];
        }

        return StreamDestination::where('user_id', $user->id)->where('platform', 'youtube')->where('kind', 'account')->orderBy('name')->get()
            ->map(fn (StreamDestination $channel) => ['id' => $channel->id, 'name' => (string) $channel->name, 'picture' => $channel->picture_url])
            ->values()->all();
    }

    /**
     * @param  array{title: string, description: string, privacy: string, forKids: bool, publishAt: ?\DateTimeInterface}  $video
     * @return array{kind: string, url: string, where: string, name: string} what meet-cloud.js needs to send the file
     */
    public function start(User $user, int $channelId, string $upload, array $video, int $bytes, string $origin): array
    {
        [$channel, $app] = $this->channel($user, $channelId);
        if ($bytes < 1 || $bytes > self::MAX_BYTES) {
            throw new RuntimeException('That file can’t go to YouTube: it is empty or bigger than 256 GB.');
        }
        $url = $this->youtube->openUpload($channel, $app, $video, 'video/*', $bytes, $origin);
        Cache::put(self::key($user, $upload), [
            'channel' => $channel->id,
            'bytes' => $bytes,
            'forKids' => $video['forKids'],
            'publishAt' => $video['publishAt']?->getTimestamp(),
        ], now()->addDays(2));

        return ['kind' => 'google', 'url' => $url, 'where' => 'YouTube', 'name' => (string) $channel->name];
    }

    /** @return array{id: string, title: string, privacy: string, url: string, studioUrl: string, channel: string, post: int, publishAt: ?string} */
    public function done(User $user, string $upload, string $videoId): array
    {
        $sent = Cache::get(self::key($user, $upload));
        if (! is_array($sent)) {
            throw new RuntimeException('Start uploading the video first.');
        }
        [$channel, $app] = $this->channel($user, (int) $sent['channel']);
        $video = $this->youtube->uploaded($channel, $app, $videoId);
        Cache::forget(self::key($user, $upload));
        $at = ! empty($sent['publishAt']) ? Carbon::createFromTimestamp($sent['publishAt'], config('app.timezone')) : null;
        $post = SocialPost::create([
            'user_id' => $user->id,
            'destination_id' => $channel->id,
            'platform' => 'youtube',
            'kind' => 'video',
            'where_name' => (string) $channel->name,
            'title' => mb_substr($video['title'] ?: 'Video', 0, 150),
            'external_id' => $video['id'],
            'url' => $video['url'],
            'status' => $at ? 'scheduled' : 'processing',
            'publish_at' => $at ?? now(),
            'privacy' => $video['privacy'] ?: null,
            'meta' => ['forKids' => (bool) ($sent['forKids'] ?? false)],
            'checked_at' => now(),
        ]);

        return $video + ['channel' => (string) $channel->name, 'post' => $post->id, 'publishAt' => $at ? $post->toCalendar()['whenLabel'] : null];
    }

    /** @return array{0: StreamDestination, 1: StreamApp} */
    private function channel(User $user, int $channelId): array
    {
        $app = $this->app($user);
        $channel = $app ? StreamDestination::where('user_id', $user->id)->where('platform', 'youtube')->where('kind', 'account')->whereKey($channelId)->first() : null;
        if (! $channel) {
            throw new RuntimeException('That YouTube channel is not connected any more. Connect it again in Settings › Live streaming.');
        }

        return [$channel, $app];
    }

    private function app(User $user): ?StreamApp
    {
        return StreamApp::where('user_id', $user->id)->where('platform', 'youtube')->first();
    }

    private static function key(User $user, string $upload): string
    {
        return 'youtube-upload:'.$user->id.':'.$upload;
    }
}
