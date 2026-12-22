<?php

namespace App\Services\Streaming;

use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use App\Support\SafeErrors;
use App\Support\StreamPlatforms;
use RuntimeException;
use Throwable;

/**
 * Live videos made ahead of time for a meeting or webinar (paid plans, like
 * going live): when the owner saves a dated meeting with Pages or channels
 * chosen, the live video is scheduled there for the meeting's time, so
 * followers see it coming, get a reminder and can share its link early.
 * Going live from the meeting then uses that video (LiveStreams::begin)
 * instead of making a new one. Each is a SocialPost of kind live (room_id).
 *
 *   sync     the form's choice: new ones made, moved with the meeting's time or name, the others removed
 *   remove   all of a meeting's (it was deleted, or lost its date)
 *   makeDue  the scheduler: Facebook makes them only a week ahead, so a later one waits until then
 *   claim    the one a meeting going live now on a Page or channel uses
 *
 * A platform's problem does not stop the meeting being saved: it is said, and
 * the live is marked "Not made" (the host can still go live as usual).
 */
final class LivesAhead
{
    public const PRIVACY = ['public', 'unlisted', 'private'];

    /** A live this soon is not made ahead (minutes): going live as usual is the same. */
    public const SOONEST = 10;

    public function __construct(private FacebookLive $facebook, private YouTubeLive $youtube) {}

    /**
     * The Pages and channels a live can be made ahead on.
     *
     * @return list<array{id: int, platform: string, name: string}>
     */
    public static function places(User $user): array
    {
        $apps = StreamApp::where('user_id', $user->id)->whereIn('platform', SocialPost::PLATFORMS)->pluck('platform')->all();
        if (! $apps) {
            return [];
        }

        return StreamDestination::where('user_id', $user->id)->where('kind', 'account')->whereIn('platform', $apps)
            ->orderBy('platform')->orderBy('name')->get()
            ->map(fn (StreamDestination $d) => ['id' => (int) $d->id, 'platform' => (string) $d->platform, 'name' => (string) $d->name])
            ->values()->all();
    }

    /**
     * The form's part (meet.partials.room-form-lives).
     *
     * @return array{livePlaces: list<array{id: int, platform: string, name: string}>, livesPaid: bool}
     */
    public static function formData(?User $user): array
    {
        $paid = (bool) $user?->isPaying();

        return ['livePlaces' => $user && $paid ? self::places($user) : [], 'livesPaid' => $paid];
    }

    /**
     * What each of these rooms has chosen, for the form.
     *
     * @param  list<int>  $roomIds
     * @return array<int, array{lives: list<int>, livePrivacy: string}>
     */
    public static function chosen(array $roomIds): array
    {
        if (! $roomIds) {
            return [];
        }

        return SocialPost::whereIn('room_id', $roomIds)->ahead()->whereNotNull('destination_id')->get()
            ->groupBy('room_id')
            ->map(fn ($posts) => [
                'lives' => $posts->pluck('destination_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                'livePrivacy' => (string) ($posts->firstWhere('platform', 'youtube')?->privacy ?? 'public'),
            ])->all();
    }

    /**
     * The room's lives made ahead, for its page.
     *
     * @return list<array<string, mixed>>
     */
    public static function forRoom(MeetRoom $room): array
    {
        return SocialPost::where('room_id', $room->id)->where('kind', 'live')->whereNotIn('status', ['cancelled', 'deleted'])
            ->orderBy('platform')->orderBy('where_name')->get()
            ->map(fn (SocialPost $p) => $p->toCalendar())->values()->all();
    }

    /**
     * Brings the room's lives ahead in step with the form.
     *
     * @param  list<int>  $destinationIds
     * @return list<string> what did not work, for the page to say
     */
    public function sync(MeetRoom $room, User $user, array $destinationIds, string $privacy): array
    {
        $existing = SocialPost::where('room_id', $room->id)->ahead()->get();
        $starts = $room->scheduledAt;
        if (! $starts || $room->isRecordedWebinar()) {
            $this->removeEach($existing);

            return [];
        }
        if (! $user->isPaying()) {
            return []; // what was made stays; nothing new on Free
        }
        $places = StreamDestination::where('user_id', $user->id)->where('kind', 'account')->whereIn('platform', SocialPost::PLATFORMS)
            ->whereIn('id', $destinationIds)->get()->keyBy('id');
        $privacy = in_array($privacy, self::PRIVACY, true) ? $privacy : 'public';

        $this->removeEach($existing->reject(fn (SocialPost $p) => $places->has($p->destination_id)));
        $problems = [];
        foreach ($places as $place) {
            $post = $existing->firstWhere('destination_id', $place->id) ?? new SocialPost([
                'user_id' => $user->id,
                'destination_id' => $place->id,
                'room_id' => $room->id,
                'platform' => $place->platform,
                'kind' => 'live',
                'status' => 'waiting',
            ]);
            $moved = ! $post->exists || ! $post->publish_at?->equalTo($starts) || $post->title !== $this->title($room) || ($place->platform === 'youtube' && $post->privacy !== $privacy);
            if (! $moved && $post->status !== 'failed') {
                continue;
            }
            $post->fill([
                'where_name' => (string) $place->name,
                'title' => $this->title($room),
                'publish_at' => $starts,
                'privacy' => $place->platform === 'youtube' ? $privacy : null,
            ]);
            $problem = $this->make($post, $room, $place);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /** Removes all of the room's lives ahead (the meeting was deleted). */
    public function remove(MeetRoom $room): void
    {
        $this->removeEach(SocialPost::where('room_id', $room->id)->ahead()->get());
    }

    /** Lives waiting for Facebook's week: made once their meeting is that close. @return int how many were tried */
    public function makeDue(): int
    {
        $due = SocialPost::where('kind', 'live')->where('status', 'waiting')
            ->where('publish_at', '<=', now()->addDays(FacebookLive::AHEAD_DAYS)->subHour())
            ->where('publish_at', '>', now()->addMinutes(self::SOONEST))
            ->limit(50)->get();
        foreach ($due as $post) {
            $room = MeetRoom::active()->find($post->room_id);
            $place = StreamDestination::find($post->destination_id);
            if (! $room || ! $place) {
                $post->forceFill(['status' => 'cancelled'])->save();

                continue;
            }
            $this->make($post, $room, $place);
        }

        return $due->count();
    }

    /** The live made ahead that the room going live on this Page or channel uses now, if any. */
    public function claim(LiveStream $stream, StreamDestination $destination): ?SocialPost
    {
        return SocialPost::where('room_id', $stream->room_id)->where('destination_id', $destination->id)->where('kind', 'live')
            ->where('status', 'scheduled')->whereNotNull('external_id')
            ->where('publish_at', '>', now()->subHours(12))->where('publish_at', '<', now()->addDays(FacebookLive::AHEAD_DAYS))
            ->orderBy('publish_at')->first();
    }

    /** The platform, as one where lives can be made ahead. */
    public function platform(string $platform): SchedulesLives
    {
        return match ($platform) {
            'facebook' => $this->facebook,
            'youtube' => $this->youtube,
            default => throw new RuntimeException('Lives can be made ahead only on Facebook and YouTube.'),
        };
    }

    // ------------------------------------------------------------------

    /** Makes the live on the platform, or moves the one there. @return ?string what went wrong */
    private function make(SocialPost $post, MeetRoom $room, StreamDestination $place): ?string
    {
        $starts = $room->scheduledAt;
        $name = StreamPlatforms::name($place->platform).' (“'.$place->name.'”)';
        if ($starts->lt(now()->addMinutes(self::SOONEST))) {
            $post->forceFill(['status' => 'failed', 'error' => 'It starts too soon to make it ahead: go live as usual from the meeting.'])->save();

            return null;
        }
        $tooFar = $place->platform === 'facebook' && $starts->gt(now()->addDays(FacebookLive::AHEAD_DAYS)->subHour());
        $app = StreamApp::where('user_id', $place->user_id)->where('platform', $place->platform)->first();
        try {
            if (! $app) {
                throw new RuntimeException('Connect '.StreamPlatforms::name($place->platform).' again in Settings › Live streaming.');
            }
            $live = ['title' => $this->title($room), 'description' => (string) $room->description, 'privacy' => $post->privacy ?: 'public', 'startsAt' => $starts];
            if ($tooFar) {
                // Facebook makes it only a week ahead: one made already is taken back and made again then
                if ($post->external_id) {
                    $this->quietly(fn () => $this->platform($place->platform)->removeLive($place, $app, (string) $post->external_id));
                }
                $post->forceFill(['status' => 'waiting', 'external_id' => null, 'url' => null, 'error' => null])->save();

                return null;
            }
            if ($post->external_id && $post->status === 'scheduled') {
                $this->platform($place->platform)->moveLive($place, $app, (string) $post->external_id, $live);
            } else {
                $made = $this->platform($place->platform)->scheduleLive($place, $app, $live);
                $post->forceFill(['external_id' => $made['id'], 'url' => $made['url']]);
            }
            $post->forceFill(['status' => 'scheduled', 'error' => null, 'checked_at' => now()])->save();

            return null;
        } catch (Throwable $e) {
            $said = SafeErrors::say($e, StreamPlatforms::name($place->platform).' did not make the live video. Try again in a moment.');
            $post->forceFill(['status' => 'failed', 'error' => mb_substr($said, 0, 500)])->save();

            return 'The live video on '.$name.' was not made ahead: '.$said;
        }
    }

    /** @param  iterable<SocialPost>  $posts */
    private function removeEach(iterable $posts): void
    {
        foreach ($posts as $post) {
            $place = $post->destination_id ? StreamDestination::find($post->destination_id) : null;
            $app = $place ? StreamApp::where('user_id', $place->user_id)->where('platform', $place->platform)->first() : null;
            if ($post->external_id && $place && $app) {
                $this->quietly(fn () => $this->platform($place->platform)->removeLive($place, $app, (string) $post->external_id));
            }
            $post->forceFill(['status' => 'cancelled'])->save();
        }
    }

    private function title(MeetRoom $room): string
    {
        return mb_substr((string) $room->title, 0, 150);
    }

    /** @param  callable(): mixed  $call */
    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (! SafeErrors::isOwn($e)) {
                report($e);
            }
        }
    }
}
