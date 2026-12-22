<?php

namespace App\Services\Streaming;

use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use App\Support\SafeErrors;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * The post calendar: everything Meetly posted or scheduled on the account's
 * Facebook Pages and YouTube channels (App\Models\SocialPost).
 *
 *   calendar    the posts of the last year and those coming up
 *   refresh     asks the platforms how the open ones are doing (processing, scheduled, live), at most once a
 *               minute per account and each post at most every few minutes
 *   publishAt   the time a person picked for a video, checked against what the platform allows
 *   reschedule  a scheduled video moved to another time; cancel: taken back (Facebook: deleted from the Page,
 *               YouTube: it stays private)
 */
final class SocialPosts
{
    /** Ask about one post at most this often (minutes). */
    public const CHECK_EVERY = 5;

    /** And about this many posts at a time. */
    public const CHECK_AT_ONCE = 25;

    /** A video can be scheduled this soon at the earliest (minutes): Facebook's own rule. */
    public const SOONEST = 10;

    public function __construct(private FacebookLive $facebook, private YouTubeLive $youtube) {}

    /** @return Collection<int, SocialPost> */
    public function calendar(User $user): Collection
    {
        return SocialPost::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('publish_at', '>=', now()->subYear())->orWhere('created_at', '>=', now()->subYear()))
            ->orderByRaw('coalesce(publish_at, created_at) desc')->limit(500)->get();
    }

    /**
     * Asks the platforms about the account's open posts.
     *
     * @return int how many were asked about (0: asked a moment ago)
     */
    public function refresh(User $user): int
    {
        if (! Cache::add('social-posts-checked:'.$user->id, 1, 60)) {
            return 0;
        }
        $posts = SocialPost::where('user_id', $user->id)->where('kind', 'video')->whereIn('status', SocialPost::OPEN)
            ->whereNotNull('destination_id')->whereNotNull('external_id')
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(self::CHECK_EVERY)))
            ->orderBy('checked_at')->limit(self::CHECK_AT_ONCE)->get();
        $this->overLives($user);

        foreach ($posts->groupBy('destination_id') as $destinationId => $group) {
            $destination = StreamDestination::where('user_id', $user->id)->find($destinationId);
            $app = $destination ? StreamApp::where('user_id', $user->id)->where('platform', $destination->platform)->first() : null;
            if (! $destination || ! $app) {
                continue;
            }
            try {
                $states = $destination->platform === 'youtube'
                    ? $this->youtube->videoStates($destination, $app, $group->pluck('external_id')->all())
                    : $group->mapWithKeys(fn (SocialPost $p) => [$p->external_id => $this->facebook->videoState($destination, $app, (string) $p->external_id)])->all();
            } catch (Throwable $e) {
                $group->each(fn (SocialPost $p) => $p->forceFill(['checked_at' => now()])->save());
                if (! SafeErrors::isOwn($e)) {
                    report($e);
                }

                continue;
            }
            foreach ($group as $post) {
                $state = $states[$post->external_id] ?? null;
                if (! $state) {
                    continue;
                }
                $post->forceFill(array_filter([
                    'status' => $state['status'],
                    'url' => $state['url'] ?? null,
                    'privacy' => $state['privacy'] ?? null,
                    'publish_at' => $state['publishAt'] ? Carbon::createFromTimestamp($state['publishAt'], config('app.timezone')) : null,
                ], fn ($v) => $v !== null) + ['error' => $state['error'], 'checked_at' => now()])->save();
            }
        }

        return $posts->count();
    }

    /**
     * The time a person picked for a video to go public, or null for now.
     *
     * @throws RuntimeException when the platform would not take it
     */
    public static function publishAt(?string $picked, string $platform): ?Carbon
    {
        if ($picked === null || trim($picked) === '') {
            return null;
        }
        try {
            $at = Carbon::parse($picked)->timezone(config('app.timezone')); // stored as the app keeps its times
        } catch (Throwable) {
            throw new RuntimeException('Pick the date and time it goes up.');
        }
        if ($at->lt(now()->addMinutes(self::SOONEST - 1))) {
            throw new RuntimeException('Pick a time at least '.self::SOONEST.' minutes from now, or post it now.');
        }
        $days = $platform === 'facebook' ? FacebookLive::VIDEO_DAYS : 365;
        if ($at->gt(now()->addDays($days))) {
            throw new RuntimeException(($platform === 'facebook' ? 'Facebook' : 'YouTube').' takes a scheduled video at most '.($platform === 'facebook' ? $days.' days' : 'a year').' ahead.');
        }

        return $at->second(0);
    }

    /** Moves a scheduled video to another time. */
    public function reschedule(SocialPost $post, Carbon $at): void
    {
        [$destination, $app] = $this->place($post);
        if ($post->platform === 'facebook') {
            $this->facebook->rescheduleVideo($destination, $app, (string) $post->external_id, $at);
        } else {
            $this->youtube->reschedule($destination, $app, (string) $post->external_id, $at, (bool) ($post->meta['forKids'] ?? false));
        }
        $post->forceFill(['publish_at' => $at, 'status' => 'scheduled', 'error' => null, 'checked_at' => now()])->save();
    }

    /** Takes a scheduled video back. @return string what happened, for the person */
    public function cancel(SocialPost $post): string
    {
        [$destination, $app] = $this->place($post);
        if ($post->platform === 'facebook') {
            $this->facebook->deleteVideo($destination, $app, (string) $post->external_id);
            $said = 'It won’t go up: the video is removed from “'.$post->where_name.'”.';
        } else {
            $this->youtube->reschedule($destination, $app, (string) $post->external_id, null, (bool) ($post->meta['forKids'] ?? false));
            $said = 'It won’t go public: the video stays private on “'.$post->where_name.'”.';
        }
        $post->forceFill(['status' => 'cancelled', 'error' => null, 'checked_at' => now()])->save();

        return $said;
    }

    /** Gives a posted video the picture the person chose (a JPG or PNG of 2 MB at most). */
    public function thumbnail(User $user, int $postId, string $bytes): void
    {
        $mime = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            default => null,
        };
        if ($mime === null) {
            throw new RuntimeException('Choose a JPG or PNG picture for the thumbnail.');
        }
        if (strlen($bytes) > YouTubeLive::THUMBNAIL_BYTES) {
            throw new RuntimeException('The thumbnail can be 2 MB at most. Choose a smaller picture.');
        }
        $post = SocialPost::where('user_id', $user->id)->where('kind', 'video')->find($postId);
        $destination = $post ? StreamDestination::where('user_id', $user->id)->find($post->destination_id) : null;
        $app = $destination ? StreamApp::where('user_id', $user->id)->where('platform', $destination->platform)->first() : null;
        if (! $post || ! $destination || ! $app) {
            throw new RuntimeException('That video is not one of yours on a connected Page or channel.');
        }
        if ($post->platform === 'facebook') {
            $this->facebook->videoThumbnail($destination, $app, (string) $post->external_id, $bytes, $mime);
        } else {
            $this->youtube->setThumbnail($destination, $app, (string) $post->external_id, $bytes, $mime);
        }
        $post->forceFill(['meta' => array_merge((array) $post->meta, ['thumbnail' => true])])->save();
    }

    /** Lives made ahead whose time is long past and were never used: over. */
    private function overLives(User $user): void
    {
        SocialPost::where('user_id', $user->id)->where('kind', 'live')->whereIn('status', ['scheduled', 'live'])
            ->where('publish_at', '<', now()->subHours(12))
            ->update(['status' => 'published', 'updated_at' => now()]);
    }

    /** @return array{0: StreamDestination, 1: StreamApp} */
    private function place(SocialPost $post): array
    {
        if (! $post->canChange()) {
            throw new RuntimeException('Only a video waiting for its time can be changed.');
        }
        $destination = StreamDestination::where('user_id', $post->user_id)->find($post->destination_id);
        $app = $destination ? StreamApp::where('user_id', $post->user_id)->where('platform', $destination->platform)->first() : null;
        if (! $destination || ! $app) {
            throw new RuntimeException('“'.$post->where_name.'” is not connected any more. Connect it again in Settings › Live streaming.');
        }

        return [$destination, $app];
    }
}
