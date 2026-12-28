<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\SocialPost;
use App\Models\StreamDestination;
use App\Models\StreamLicense;
use App\Services\Meet\MeetRooms;
use App\Services\Streaming\LiveStreams;
use App\Support\SafeErrors;
use App\Support\StreamPlatforms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Going live from the meeting room (the room's owner, signed in, on a paid plan). The page
 * (public/meet-app/js/meet-live.js) encodes the stage and
 * hands it to Meetly Streamer on the same computer, which sends it to the
 * platforms (App\Services\Streaming\LiveStreams).
 *
 *   setup   GET   /meet/live?code=          is the app ready, and where can this account go live (ahead: the link of
 *                                           the room's live video made ahead there, which going live uses)
 *   begin   POST  /meet/live                {code, title, description?, privacy?, forKids?, destinations: [ids],
 *                                           keys?: {id: {server, key}}} → {stream, ticket, port}
 *   show    GET   /meet/live/{stream}       how each platform is doing
 *   stop    POST  /meet/live/{stream}/stop  ends it on every platform (again is fine)
 *
 * Stream keys and tokens are never sent to the page, only to the app.
 */
class MeetLiveController extends Controller
{
    use JsonEnvelope;

    public const PAID_ONLY = 'Going live on Facebook, YouTube and other platforms is on the Starter plan. Upgrade in Billing to use it.';

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        $license = StreamLicense::where('user_id', $user->id)->first();
        $room = $request->filled('code') ? MeetRoom::active()->forUser($user->id)->where('code', (string) $request->query('code'))->first() : null;
        $ahead = $room ? SocialPost::where('room_id', $room->id)->where('kind', 'live')->where('status', 'scheduled')->pluck('url', 'destination_id') : collect();

        return $this->ok([
            'paid' => $user->isPaying(),
            'app' => [
                'connected' => (bool) $license?->isActivated(),
                'ready' => (bool) $license?->isReady(),
                'port' => $license?->port,
                'device' => $license?->device_name,
            ],
            'destinations' => StreamDestination::where('user_id', $user->id)->orderBy('platform')->orderBy('name')->get()
                ->map(fn (StreamDestination $d) => $d->toClient() + ['ahead' => $ahead[$d->id] ?? null])->all(),
            'max' => LiveStreams::MAX_TARGETS,
        ]);
    }

    public function begin(Request $request, LiveStreams $streams): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:16'],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:4000'],
            'privacy' => ['nullable', Rule::in(LiveStream::PRIVACY)],
            'forKids' => ['nullable', 'boolean'],
            'destinations' => ['required', 'array', 'min:1', 'max:'.LiveStreams::MAX_TARGETS],
            'destinations.*' => ['integer'],
            'keys' => ['nullable', 'array', 'max:'.LiveStreams::MAX_TARGETS],
            'keys.*.server' => ['required', 'string', 'max:500'],
            'keys.*.key' => ['required', 'string', 'max:1000'],
        ], [
            'title.required' => 'Give the live video a title.',
            'destinations.required' => 'Choose where to go live.',
            'destinations.max' => 'You can go live on up to '.LiveStreams::MAX_TARGETS.' places at once.',
            'keys.*.server.required' => 'Paste the server address from the platform.',
            'keys.*.key.required' => 'Paste the stream key from the platform.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so you can’t go live right now.', 403);
        }
        if (! $user->isPaying()) {
            return $this->fail(self::PAID_ONLY, 402);
        }
        $room = MeetRoom::active()->forUser($user->id)->where('code', (string) $request->input('code'))->first();
        if (! $room) {
            return $this->fail('That meeting was not found among yours (its link may have been replaced).', 404);
        }
        $license = StreamLicense::where('user_id', $user->id)->first();
        if (! $license?->isReady()) {
            return $this->fail('LemonJuice Streamer isn’t running on this computer. Open it from the Start menu, then try again. If your antivirus removed it, Settings › Live streaming shows how to get it back.', 409);
        }
        $title = MeetRooms::clean($request->input('title'), 150);
        if ($title === '') {
            return $this->fail('Give the live video a title.');
        }
        $keys = [];
        foreach ($v->validated()['keys'] ?? [] as $id => $typed) {
            $server = trim($typed['server']);
            if (! StreamPlatforms::isServerUrl($server)) {
                return $this->fail('A server address starts with rtmp:// or rtmps://. Copy it again from the platform.');
            }
            $keys[(int) $id] = ['server' => $server, 'key' => trim($typed['key'])];
        }
        try {
            $begun = $streams->begin($user, $room, [
                'title' => $title,
                'description' => MeetRooms::clean($request->input('description'), 4000, true) ?: null,
                'privacy' => (string) ($request->input('privacy') ?? 'public'),
                'forKids' => $request->boolean('forKids'),
                'destinations' => array_map('intval', $v->validated()['destinations']),
                'keys' => $keys,
            ]);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The live video could not be started. Try again in a moment.'), SafeErrors::isOwn($e) ? 409 : 500);
        }

        return $this->ok(['stream' => $begun['stream']->toClient(), 'ticket' => $begun['ticket'], 'port' => $license->port]);
    }

    public function show(Request $request, int $stream): JsonResponse
    {
        $row = $this->own($request, $stream);

        return $row ? $this->ok($row->toClient()) : $this->fail('That live video was not found.', 404);
    }

    public function stop(Request $request, int $stream, LiveStreams $streams): JsonResponse
    {
        $row = $this->own($request, $stream);
        if (! $row) {
            return $this->fail('That live video was not found.', 404);
        }
        $streams->finish($row);

        return $this->ok($row->toClient(), 'The live video has ended.');
    }

    private function own(Request $request, int $id): ?LiveStream
    {
        return LiveStream::where('user_id', $request->user()->id)->find($id);
    }
}
