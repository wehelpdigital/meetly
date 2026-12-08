<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetBoardOp;
use App\Models\MeetCaption;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSignal;
use App\Services\Meet\LiveKit;
use App\Services\Meet\LiveKitRooms;
use App\Services\Meet\MeetIce;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetScenes;
use App\Services\Meet\MeetSessions;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The meeting page's live calls, /api/meet/v1 (no login, no session; port of
 * DS AXIS's MeetApiController): join, then about once a second poll; WebRTC
 * offers/answers/ICE go through signal, plus chat, the host's stage (scene)
 * and controls, captions, profile, leave, ICE servers and, in large rooms,
 * the LiveKit access token.
 *
 * After join every call carries X-Meet-Peer + X-Meet-Secret (the secret's
 * sha256 is stored). leave also takes a raw JSON body {peer, secret}, since
 * navigator.sendBeacon sends text/plain without headers.
 * Answers are {success: true, data: {...}} or {success: false, message} with a 4xx.
 *
 * The room runs on its OWNER's plan and credits: how many people may be in
 * it (MeetRooms::maxPeople), how long one live run may last
 * (meet_sessions.endsAt) and, while it runs on LiveKit, the owner's credits.
 * The server picks the engine (MeetRooms::balanceEngine) on every join and
 * poll; the poll's room.engine tells each browser which one to be on. Every
 * poll keeps the person's seconds in the room up to date (meet_participants.seconds,
 * and livekitSeconds by the same amount while the room runs on LiveKit).
 *
 * Webinars (stage): the audience raises / lowers a hand, answers an invite to
 * the stage (accept / decline) or steps back; hosts and co-hosts invite, send
 * back to the audience, lower hands and open the floor. Who may publish is
 * checked here and, on LiveKit, enforced by LiveKit itself (token grants and
 * UpdateParticipant, see LiveKitRooms).
 */
class MeetApiController extends Controller
{
    use JsonEnvelope;

    private const ROOM_COLUMNS = ['id', 'usersId', 'code', 'title', 'description', 'mode', 'engine', 'engineAt',
        'smallSince', 'settings', 'sceneVersion', 'epochMs', 'status', 'sessionId', 'lockedAt', 'scheduledAt',
        'lastActiveAt', 'delete_status', 'created_at', 'updated_at', 'boardOn', 'boardOpId'];

    private const SIGNAL_MAX = 65536;

    /** Whiteboard ops one poll sends at most (a page that just opened the board gets a bigger first batch). */
    private const BOARD_OPS = 300;

    private const BOARD_OPS_FIRST = 3000;

    private const META_MAX = 8192;

    /** A participant's own browser may not send these events: only the server sends them for a host. */
    private const HOST_EVENTS = ['mute', 'removed', 'ended', 'role', 'kick'];

    public function __construct(private LiveKit $liveKit) {}

    // ------------------------------------------------------------------
    // join
    // ------------------------------------------------------------------

    public function join(Request $request): JsonResponse
    {
        try {
            $code = MeetRooms::normalizeCode($request->input('code'));
            $room = $code ? MeetRoom::active()->where('code', $code)->first() : null;
            if (! $room) {
                return $this->fail('This meeting link does not work any more. Ask the host for the current link.', 404);
            }
            $owner = MeetRooms::owner($room);
            if (! $owner || $owner->isSuspended()) {
                return $this->fail('This meeting can’t start right now: the host’s account is on hold.', 403);
            }

            $host = MeetRooms::ticketUser($request->input('ticket'), $room);

            $name = MeetRooms::clean($request->input('name'), 80);
            if ($name === '' && $host) {
                $name = MeetRooms::clean($host->name, 80) ?: 'Host';
            }
            if ($name === '') {
                return $this->fail('Type your name to join.');
            }
            $headline = MeetRooms::clean($request->input('headline'), 120) ?: null;

            // Back after a reload (or a dropped connection): the same row, the same peer id,
            // as long as it was in this live run (or waiting at the door).
            $p = null;
            $wasIn = false;
            $rejoin = $request->input('rejoin');
            if (is_array($rejoin) && is_string($rejoin['peerId'] ?? null) && is_string($rejoin['secret'] ?? null)) {
                $old = MeetParticipant::where('peerId', $rejoin['peerId'])->where('roomId', $room->id)->first();
                if ($old && $old->checkSecret($rejoin['secret'])) {
                    if (in_array($old->status, ['removed', 'denied'], true)) {
                        // still this meeting: the host said no; a later session starts afresh
                        if ($old->updated_at && $old->updated_at->gt(now()->subHours(3)) && $room->status !== 'ended') {
                            return $this->fail($old->status === 'removed' ? 'The host removed you from this meeting.' : 'The host did not let you in.', 403);
                        }
                    } else {
                        $resumable = MeetSessions::resumable($room);
                        if ($old->sessionId === null || ($resumable && $old->sessionId === $resumable->id)) {
                            $p = $old;
                            $wasIn = $old->status === 'in' && $resumable && ! $resumable->endedAt;
                        }
                    }
                }
            }

            $role = $host ? 'host' : ($p ? $p->role : 'guest');
            $isHost = in_array($role, ['host', 'cohost'], true);

            if (! $host && ! $p && $room->passcode !== null && $room->passcode !== '') {
                $given = trim((string) $request->input('passcode', ''));
                if ($given === '') {
                    return $this->fail('This meeting has a passcode. Type it to join.', 401);
                }
                if (! hash_equals(mb_strtolower($room->passcode), mb_strtolower($given))) {
                    return $this->fail('That passcode is not right. Check it with the host.', 403);
                }
            }

            // a join form or a booking (paid plans): the page sends the registration it came with (the form's,
            // or a personal link's); a room whose join form is on lets nobody else in
            $registrationId = $p?->registrationId;
            $token = $request->input('registration');
            if (! $host && is_string($token) && $token !== '') {
                $registrationId = MeetRegistration::where('roomId', $room->id)->where('token', $token)->whereNull('cancelledAt')->value('id') ?? $registrationId;
            }
            if (! $host && ! $registrationId && MeetJoinForms::active($room)) {
                return $this->fail('Fill in the join form first: open the meeting link again.', 403);
            }

            if (MeetSessions::current($room) === null) {
                MeetSessions::credits($room, true); // a new run reads the owner's credits fresh
            }

            if (! $isHost && $room->lockedAt && ! $wasIn) {
                return $this->fail('The host locked this meeting: nobody new can join right now.', 423);
            }
            if ($role !== 'host' && ! $wasIn && MeetRooms::isFull($room, $p ? $p->id : null)) {
                $max = MeetRooms::maxPeople($room);
                $what = $room->isWebinar() ? 'This webinar' : 'This meeting';

                return $this->fail(MeetRooms::canGrow($room)
                    ? $what.' is full ('.$max.' people). Try again in a little while.'
                    : $what.' is full ('.$max.' people on the host’s plan). Try again in a little while.', 409);
            }

            $secret = $p ? $rejoin['secret'] : Str::random(40);
            $status = ($isHost || $wasIn || ! $room->settingsArray()['lobby']) ? 'in' : 'waiting';
            $fields = [
                'name' => $name,
                'headline' => $headline,
                'role' => $role,
                'usersId' => $host ? $host->id : ($p ? $p->usersId : null),
                'registrationId' => $registrationId,
                'ip' => $request->ip(),
                'userAgent' => mb_substr((string) $request->userAgent(), 0, 255),
                'lastSeenAt' => now(),
                'leftAt' => null,
                'engine' => $room->engine,
            ];
            if ($p) {
                $p->forceFill($fields + ($status === 'waiting' ? ['status' => 'waiting', 'joinedAt' => $p->status === 'waiting' ? $p->joinedAt : now()] : []))->save();
            } else {
                $p = MeetParticipant::create($fields + [
                    'roomId' => $room->id,
                    'peerId' => (string) Str::uuid(),
                    'secretHash' => hash('sha256', $secret),
                    'status' => $status === 'waiting' ? 'waiting' : 'left',
                    'joinedAt' => now(),
                ]);
            }
            if ($status === 'in') {
                MeetRooms::enter($room, $p, $wasIn);
            }
            $room->refresh();
            $p->refresh();

            return $this->ok([
                'peerId' => $p->peerId,
                'secret' => $secret,
                'role' => $p->role,
                'status' => $p->status,
                'stage' => $this->stageOf($room, $p),
                'room' => [
                    'code' => $room->code,
                    'title' => $room->title,
                    'description' => $room->description,
                    'mode' => $room->mode,
                    'engine' => $room->engine,
                    'settings' => MeetRooms::state($room)['settings'],
                    'locked' => $room->lockedAt !== null,
                    'status' => $room->status,
                ],
                // TURN too, even on LiveKit: the room may go back to peer-to-peer during the meeting
                'ice' => MeetIce::servers(),
                'scene' => self::decode($room->scene),
                'sceneVersion' => (int) $room->sceneVersion,
                'epochMs' => (int) $room->epochMs,
                'now' => MeetRooms::nowMs(),
            ]);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'Could not join the meeting. Try again in a moment.'), 500);
        }
    }

    // ------------------------------------------------------------------
    // poll: about once a second per person (every few seconds in large
    // rooms); kept to a handful of queries
    // ------------------------------------------------------------------

    public function poll(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        $now = now();
        $nowMs = MeetRooms::nowMs();

        $touch = ['lastSeenAt' => $now];
        $meta = $request->input('meta');
        if (is_array($meta)) {
            $json = json_encode($meta, JSON_UNESCAPED_UNICODE);
            if ($json === false || strlen($json) > self::META_MAX) {
                return $this->fail('Too much about you to send (8 KB at most).', 413);
            }
            $touch['meta'] = $json;
        }

        if ($p->status === 'waiting') {
            MeetParticipant::whereKey($p->id)->update($touch);

            return $this->ok(['now' => $nowMs, 'status' => 'waiting', 'room' => ['title' => $room->title]]);
        }
        if ($p->status !== 'in') {
            return $this->ok($this->outcome($p, $room, $nowMs));
        }

        // seconds actually in the room since the last poll (at most the "gone" gap); on LiveKit they also cost credits
        $gap = $p->lastSeenAt ? max(0, $now->getTimestamp() - $p->lastSeenAt->getTimestamp()) : 0;
        $delta = (int) min($gap, MeetParticipant::GONE_AFTER);
        $touch['seconds'] = DB::raw('seconds + '.$delta);
        if ($room->isLarge()) {
            $touch['livekitSeconds'] = DB::raw('livekitSeconds + '.$delta);
        }
        MeetParticipant::whereKey($p->id)->update($touch);
        if (isset($touch['meta'])) {
            $p->meta = $meta;
        }

        // the plan's and the credits' limits on this live run
        $limits = ['ended' => null, 'limit' => null, 'credits' => null];
        $session = MeetSessions::current($room);
        if ($session) {
            $limits = MeetSessions::check($room, $session);
            if ($limits['ended']) {
                return $this->ok($this->outcome($p->fresh(), $room->fresh(), $nowMs));
            }
        }

        $sig = max(0, (int) $request->input('sig', 0));
        $chat = max(0, (int) $request->input('chat', 0));
        $sv = (int) $request->input('sv', 0);

        // who is here, and (for hosts) who waits at the door: one query
        $people = MeetParticipant::inRoom($room->id)
            ->whereIn('status', ['in', 'waiting'])
            ->where('lastSeenAt', '>=', $now->copy()->subSeconds(MeetParticipant::GONE_AFTER))
            ->orderBy('joinedAt')->orderBy('id')
            ->get(['id', 'peerId', 'name', 'headline', 'role', 'stage', 'handAt', 'status', 'meta', 'joinedAt']);
        $participants = [];
        $waiting = [];
        $webinar = $room->isWebinar();
        foreach ($people as $x) {
            if ($x->status === 'in') {
                $participants[] = [
                    'peerId' => $x->peerId,
                    'name' => $x->name,
                    'headline' => $x->headline,
                    'role' => $x->role,
                    'stage' => $webinar ? ($x->isHost() ? 'host' : (string) $x->stage) : null,
                    'hand' => $webinar && $x->handAt ? $x->handAt->getTimestampMs() : null,
                    'speaker' => MeetRooms::canPublish($room, $x),
                    'meta' => $x->id === $p->id ? $p->meta : $x->meta,
                    'joinedAt' => $x->joinedAt ? $x->joinedAt->getTimestampMs() : null,
                ];
            } elseif ($p->isHost()) {
                $waiting[] = ['peerId' => $x->peerId, 'name' => $x->name, 'headline' => $x->headline, 'since' => $x->joinedAt ? $x->joinedAt->getTimestampMs() : null];
            }
        }
        if ($session) {
            MeetSessions::countPeak($session, count($participants));
            // the engine for the people in now: every browser follows room.engine on this poll
            MeetRooms::balanceEngine($room, count($participants));
        }

        // signals for me or for everyone, not my own; on the first poll only those since I came in
        $signals = MeetSignal::where('roomId', $room->id)
            ->where('id', '>', $sig)
            ->where('fromPeer', '!=', $p->peerId)
            ->where(fn ($q) => $q->whereNull('toPeer')->orWhere('toPeer', $p->peerId))
            ->when($sig === 0 && $p->joinedAt, fn ($q) => $q->where('createdAt', '>=', $p->joinedAt->copy()->subSeconds(2)))
            ->orderBy('id')->limit(200)
            ->get(['id', 'fromPeer', 'kind', 'payload'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'from' => $s->fromPeer, 'kind' => $s->kind, 'data' => self::decode($s->payload)])
            ->all();

        // chat: what is new; on the first poll the last 50 of this session (files with their library row)
        if ($chat > 0) {
            $messages = MeetMessage::active()->with('media')->where('roomId', $room->id)->where('id', '>', $chat)->orderBy('id')->limit(100)->get();
        } else {
            $messages = MeetMessage::active()->with('media')->where('roomId', $room->id)
                ->when($room->epochMs > 0, fn ($q) => $q->where('created_at', '>=', Carbon::createFromTimestampMs((int) $room->epochMs)->timezone(config('app.timezone'))->startOfSecond()))
                ->orderByDesc('id')->limit(50)->get()->reverse()->values();
        }

        $scene = null;
        if ((int) $room->sceneVersion > $sv) {
            $scene = self::decode(MeetRoom::whereKey($room->id)->value('scene'));
        }

        // the whiteboard: only for a page that asks (wb = the last op it has, -1 = not watching) and is behind
        $boardOps = null;
        $wb = $request->input('wb');
        if (is_numeric($wb) && (int) $wb >= 0 && (int) $room->boardOpId > (int) $wb) {
            $boardOps = MeetBoardOp::where('roomId', $room->id)->where('id', '>', (int) $wb)->orderBy('id')
                ->limit((int) $wb === 0 ? self::BOARD_OPS_FIRST : self::BOARD_OPS)->get()
                ->map->toClient()->all();
        }

        return $this->ok([
            'boardOps' => $boardOps,
            'now' => $nowMs,
            'status' => 'in',
            'role' => $p->role,
            'epochMs' => (int) $room->epochMs,
            'participants' => $participants,
            'waiting' => $waiting,
            'signals' => $signals,
            'chat' => $messages->map->toClient()->values()->all(),
            'scene' => $scene,
            'sceneVersion' => (int) $room->sceneVersion,
            'room' => MeetRooms::state($room),
            'recording' => MeetRecording::where('roomId', $room->id)->where('status', 'recording')->where('delete_status', 'active')->exists(),
            'limit' => $limits['limit'],
            'credits' => $p->isHost() ? $limits['credits'] : null,
            'stage' => $this->stageOf($room, $p),
        ]);
    }

    // ------------------------------------------------------------------
    // signal: WebRTC offers/answers/ICE candidates and events between browsers
    // ------------------------------------------------------------------

    public function signal(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        $list = $this->body($request, 'signals');
        if (! is_array($list) || ! $list || ! array_is_list($list)) {
            return $this->fail('No signals to send.');
        }
        if (count($list) > 50) {
            return $this->fail('At most 50 signals at a time.', 413);
        }
        $rows = [];
        foreach ($list as $s) {
            $kind = self::field($s, 'kind');
            if (! in_array($kind, ['sdp', 'ice', 'event'], true)) {
                return $this->fail('A signal is sdp, ice or event.');
            }
            $to = self::field($s, 'to');
            if ($to !== null && (! is_string($to) || strlen($to) > 36 || $to === '')) {
                return $this->fail('A signal goes to one peer or to everyone (null).');
            }
            $data = self::field($s, 'data');
            if ($kind === 'event' && ! $p->isHost() && in_array(self::field($data, 'type'), self::HOST_EVENTS, true)) {
                return $this->fail('Only a host can send that.', 403);
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || strlen($json) > self::SIGNAL_MAX) {
                return $this->fail('A signal is too big (64 KB at most).', 413);
            }
            $rows[] = ['to' => $to, 'kind' => $kind, 'json' => $json];
        }

        $ids = DB::transaction(function () use ($rows, $room, $p) {
            $ids = [];
            foreach ($rows as $r) {
                $ids[] = (int) MeetSignal::create([
                    'roomId' => $room->id,
                    'fromPeer' => $p->peerId,
                    'toPeer' => $r['to'],
                    'kind' => $r['kind'],
                    'payload' => $r['json'],
                    'createdAt' => now(),
                ])->id;
            }

            return $ids;
        });

        return $this->ok(['ids' => $ids]);
    }

    // ------------------------------------------------------------------
    // chat
    // ------------------------------------------------------------------

    public function chat(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        if (! $p->isHost() && ! $room->settingsArray()['guestsChat']) {
            return $this->fail('The host turned the chat off for guests.', 403);
        }
        $raw = $request->input('body');
        if (is_string($raw) && mb_strlen($raw) > 2000) {
            return $this->fail('A message can be 2000 characters at most.', 413);
        }
        $body = MeetRooms::clean($raw, 2000, true);
        if ($body === '') {
            return $this->fail('Type a message first.');
        }
        $uid = is_string($request->input('uid')) ? mb_substr(preg_replace('/[^A-Za-z0-9_\-:.]/', '', $request->input('uid')), 0, 40) : '';
        if ($uid !== '') {
            // a retry of a message that did arrive
            $same = MeetMessage::where('roomId', $room->id)->where('uid', $uid)->where('peerId', $p->peerId)->first();
            if ($same) {
                return $this->ok(['message' => $same->toClient()]);
            }
        }
        $m = MeetMessage::create([
            'roomId' => $room->id,
            'participantId' => $p->id,
            'peerId' => $p->peerId,
            'name' => $p->name,
            'body' => $body,
            'kind' => 'chat',
            'uid' => $uid !== '' ? $uid : null,
            'delete_status' => 'active',
        ]);

        return $this->ok(['message' => $m->toClient()]);
    }

    // ------------------------------------------------------------------
    // scene: the stage (layout, lower thirds, music...), host and co-hosts only
    // ------------------------------------------------------------------

    public function scene(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts change the stage.', 403);
        }
        $scene = $this->body($request, 'scene');
        if ($scene !== null && ! is_array($scene) && ! is_object($scene)) {
            return $this->fail('The stage is a JSON object.');
        }
        $json = $scene === null ? null : json_encode($scene, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return $this->fail('The stage is not valid JSON.');
        }
        $error = MeetScenes::roomError($scene, $json);
        if ($error !== null) {
            return $this->fail($error, MeetScenes::isTooBig($error) ? 413 : 422);
        }
        // the version the host's browser already sent to everyone over the data channels (Studio), so a
        // latecomer's poll and the browsers' instant updates count the same way; never backwards
        $wanted = max(0, (int) $request->input('v', 0));
        $version = DB::transaction(function () use ($room, $json, $wanted) {
            $current = (int) MeetRoom::whereKey($room->id)->lockForUpdate()->value('sceneVersion');
            $next = max($current + 1, min($wanted, $current + 10000));
            MeetRoom::whereKey($room->id)->update(['scene' => $json, 'sceneVersion' => $next, 'updated_at' => now()]);

            return $next;
        });

        return $this->ok(['sceneVersion' => $version]);
    }

    // ------------------------------------------------------------------
    // host: the host's and co-hosts' controls
    // ------------------------------------------------------------------

    public function host(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts can do that.', 403);
        }
        $action = is_string($request->input('action')) ? $request->input('action') : '';
        $target = null;
        if (in_array($action, ['admit', 'deny', 'remove', 'mute', 'cohost', 'uncohost', 'renamePerson'], true)) {
            $peerId = $request->input('peerId');
            $target = is_string($peerId) && $peerId !== '' ? MeetParticipant::inRoom($room->id)->where('peerId', $peerId)->first() : null;
            if (! $target) {
                return $this->fail('That person is not in this meeting.', 404);
            }
        }
        $extra = [];

        switch ($action) {
            case 'admit':
                if ($target->status !== 'waiting') {
                    return $this->fail($target->name.' is not waiting to come in.');
                }
                if (MeetRooms::isFull($room, $target->id)) {
                    return $this->fail('The meeting is full ('.MeetRooms::maxPeople($room).' people'.(MeetRooms::canGrow($room) ? '' : ' on your plan').').', 409);
                }
                MeetRooms::enter($room, $target);
                break;

            case 'deny':
                if ($target->status !== 'waiting') {
                    return $this->fail($target->name.' is not waiting to come in.');
                }
                $target->forceFill(['status' => 'denied', 'leftAt' => now()])->save();
                break;

            case 'admitAll':
                $n = 0;
                $waiting = MeetParticipant::inRoom($room->id)->where('status', 'waiting')
                    ->where('lastSeenAt', '>=', now()->subSeconds(MeetParticipant::GONE_AFTER))->orderBy('joinedAt')->get();
                foreach ($waiting as $w) {
                    if (MeetRooms::isFull($room, $w->id)) {
                        break;
                    }
                    MeetRooms::enter($room, $w);
                    $n++;
                }
                $extra['admitted'] = $n;
                $extra['left'] = $waiting->count() - $n;
                break;

            case 'remove':
                if ($target->id === $p->id || $target->role === 'host') {
                    return $this->fail('The host cannot be removed.', 403);
                }
                $wasIn = $target->status === 'in';
                $target->forceFill(['status' => 'removed', 'leftAt' => now()])->save();
                $this->event($room, $p, $target->peerId, ['type' => 'removed']);
                if ($wasIn) {
                    MeetRooms::system($room->id, $target->name.' was removed');
                    if ($room->isLarge()) {
                        LiveKitRooms::remove($room, $target);
                    }
                }
                break;

            case 'mute':
                $this->event($room, $p, $target->peerId, ['type' => 'mute']);
                break;

            case 'muteAll':
                $ids = MeetParticipant::inRoom($room->id)->present()->where('id', '!=', $p->id)->pluck('peerId');
                foreach ($ids as $peerId) {
                    $this->event($room, $p, $peerId, ['type' => 'mute']);
                }
                $extra['muted'] = $ids->count();
                break;

            case 'cohost':
            case 'uncohost':
                if ($p->role !== 'host') {
                    return $this->fail('Only the meeting’s owner can choose co-hosts.', 403);
                }
                if ($target->role === 'host') {
                    return $this->fail('That is the host.');
                }
                $target->forceFill($action === 'cohost' ? ['role' => 'cohost', 'handAt' => null] : ['role' => 'guest', 'stage' => 'audience'])->save();
                LiveKitRooms::syncPermissions($room, [$target]);
                break;

            case 'lock':
                $room->forceFill(['lockedAt' => now()])->save();
                break;

            case 'unlock':
                $room->forceFill(['lockedAt' => null])->save();
                break;

            case 'end':
                $full = MeetRoom::find($room->id);
                $extra['ended'] = MeetRooms::end($full, 'host');
                break;

            case 'settings':
                $in = $request->input('settings');
                if (is_array($in)) {
                    unset($in['publicSeries'], $in['openFloor']); // the open floor has its own action (stage: openFloor)
                }
                $room->forceFill(['settings' => MeetRooms::cleanSettings($in, $room->settingsArray())])->save();
                break;

            case 'rename':
                $title = MeetRooms::clean($request->input('name', $request->input('title')), 150);
                if ($title === '') {
                    return $this->fail('Give the meeting a name.');
                }
                $room->forceFill(['title' => $title])->save();
                break;

            case 'renamePerson':
                // a host fixes someone's name or title (what shows on their picture and name bar)
                $renamed = $this->rename($room, $target, $request, $p);
                if ($renamed !== null) {
                    return $renamed;
                }
                break;

            default:
                return $this->fail('Unknown action.');
        }

        return $this->ok(['room' => MeetRooms::state(MeetRoom::whereKey($room->id)->first(self::ROOM_COLUMNS))] + $extra);
    }

    // ------------------------------------------------------------------
    // stage: a webinar's raised hands, invites to the stage and open floor
    // ------------------------------------------------------------------

    /**
     * Anyone in a webinar: hand (raise), lower, accept / decline (an invite to
     * the stage), leave (back to the audience). Hosts and co-hosts: invite,
     * back (send someone back to the audience), lowerHand (someone else's),
     * openFloor {on} (everyone may use their mic and camera).
     */
    public function stage(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        if (! $room->isWebinar()) {
            return $this->fail('This meeting has no stage: everyone can talk.', 409);
        }
        $action = is_string($request->input('action')) ? $request->input('action') : '';
        $hostActions = ['invite', 'back', 'lowerHand', 'openFloor'];
        if (in_array($action, $hostActions, true) && ! $p->isHost()) {
            return $this->fail('Only the host and co-hosts can do that.', 403);
        }
        $target = $p;
        if (in_array($action, ['invite', 'back', 'lowerHand'], true)) {
            $peerId = $request->input('peerId');
            $target = is_string($peerId) && $peerId !== '' ? MeetParticipant::inRoom($room->id)->where('peerId', $peerId)->where('status', 'in')->first() : null;
            if (! $target) {
                return $this->fail('That person is not in this webinar.', 404);
            }
        }

        switch ($action) {
            case 'hand':
                if (MeetRooms::canPublish($room, $p)) {
                    return $this->fail('You can already talk: no need to raise your hand.', 409);
                }
                if (! $p->handAt) {
                    $p->forceFill(['handAt' => now()])->save();
                }
                break;

            case 'lower':
            case 'lowerHand':
                $target->forceFill(['handAt' => null])->save();
                break;

            case 'invite':
                if ($target->isHost()) {
                    return $this->fail($target->name.' is a host and can already talk.', 409);
                }
                if ($target->stage === 'on') {
                    return $this->fail($target->name.' is already on the stage.', 409);
                }
                if ($this->stageCount($room, $target) >= MeetRooms::STAGE_MAX) {
                    return $this->fail('The stage is full ('.MeetRooms::STAGE_MAX.' people besides the hosts). Send someone back to the audience first.', 409);
                }
                $target->forceFill(['stage' => 'invited'])->save();
                break;

            case 'accept':
                if ($p->stage !== 'invited') {
                    return $this->fail($p->stage === 'on' ? 'You are already on the stage.' : 'Nobody invited you to the stage (or the invite was taken back).', 409);
                }
                if ($this->stageCount($room, $p, ['on']) >= MeetRooms::STAGE_MAX) {
                    $p->forceFill(['stage' => 'audience'])->save();

                    return $this->fail('The stage filled up before you said yes. Raise your hand to ask again.', 409);
                }
                $p->forceFill(['stage' => 'on', 'handAt' => null])->save();
                LiveKitRooms::syncPermissions($room, [$p]);
                MeetRooms::system($room->id, $p->name.' joined the stage');
                break;

            case 'decline':
                if ($p->stage === 'invited') {
                    $p->forceFill(['stage' => 'audience'])->save();
                }
                break;

            case 'leave':
            case 'back':
                if ($target->stage === 'audience' && $target->role === 'guest') {
                    break;
                }
                if ($target->isHost()) {
                    return $this->fail('Hosts and co-hosts are always on the stage.', 409);
                }
                $wasOn = $target->stage === 'on';
                $target->forceFill(['stage' => 'audience', 'handAt' => null])->save();
                LiveKitRooms::syncPermissions($room, [$target]);
                if ($wasOn) {
                    MeetRooms::system($room->id, $target->name.' went back to the audience');
                }
                break;

            case 'openFloor':
                $on = $request->has('on') ? filter_var($request->input('on'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
                if ($on === null) {
                    return $this->fail('Say whether the floor is open (on: true or false).');
                }
                $settings = $room->settingsArray();
                if ((bool) $settings['openFloor'] !== $on) {
                    $settings['openFloor'] = $on;
                    $room->forceFill(['settings' => $settings])->save();
                    LiveKitRooms::syncPermissions($room, MeetParticipant::inRoom($room->id)->present()->where('role', 'guest')->get());
                    MeetRooms::system($room->id, $on ? 'The floor is open: everyone can use their mic and camera' : 'The floor is closed: only the stage can talk now');
                }
                break;

            default:
                return $this->fail('Unknown action.');
        }

        $fresh = MeetRoom::whereKey($room->id)->first(self::ROOM_COLUMNS);

        return $this->ok(['stage' => $this->stageOf($fresh, $p->fresh()), 'room' => MeetRooms::state($fresh)]);
    }

    /**
     * People on a webinar's stage (or invited to it) besides the hosts, not counting $except.
     *
     * @param  list<string>  $stages
     */
    private function stageCount(MeetRoom $room, MeetParticipant $except, array $stages = ['on', 'invited']): int
    {
        return MeetParticipant::inRoom($room->id)->present()->where('role', 'guest')
            ->whereIn('stage', $stages)->where('id', '!=', $except->id)->count();
    }

    /**
     * What a person is told about themselves in a webinar: {stage: host|on|invited|audience|null
     * (not a webinar), hand (raised at, ms) , canPublish}.
     *
     * @return array{stage: string|null, hand: int|null, canPublish: bool}
     */
    private function stageOf(MeetRoom $room, MeetParticipant $p): array
    {
        $webinar = $room->isWebinar();

        return [
            'stage' => $webinar ? ($p->isHost() ? 'host' : (string) ($p->stage ?: 'audience')) : null,
            'hand' => $webinar && $p->handAt ? $p->handAt->getTimestampMs() : null,
            'canPublish' => MeetRooms::canPublish($room, $p),
        ];
    }

    // ------------------------------------------------------------------
    // profile: change my own name and title after joining
    // ------------------------------------------------------------------

    public function profile(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        if (! in_array($p->status, ['in', 'waiting'], true)) {
            return $this->fail('You are not in this meeting.', 403);
        }
        $failed = $this->rename($room, $p, $request, $p);

        return $failed ?? $this->ok(['name' => $p->name, 'headline' => $p->headline]);
    }

    /**
     * New name (and title, when sent) for $who; a chat line says so when the
     * name changed. Returns an error answer, or null when it went well.
     */
    private function rename(MeetRoom $room, MeetParticipant $who, Request $request, MeetParticipant $by): ?JsonResponse
    {
        $name = MeetRooms::clean($request->input('name'), 80);
        if ($name === '') {
            return $this->fail('Type a name.');
        }
        $old = $who->name;
        $fields = ['name' => $name];
        if ($request->has('headline')) {
            $fields['headline'] = MeetRooms::clean($request->input('headline'), 120) ?: null;
        }
        $who->forceFill($fields)->save();
        if ($old !== $name && $who->status === 'in') {
            MeetRooms::system($room->id, $by->id === $who->id ? $old.' is now '.$name : $by->name.' renamed '.$old.' to '.$name);
        }

        return null;
    }

    // ------------------------------------------------------------------
    // caption: live caption lines a browser made of its own speaker
    // ------------------------------------------------------------------

    public function caption(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        $segments = $request->input('segments');
        if (! is_array($segments) || ! array_is_list($segments)) {
            return $this->fail('No captions to save.');
        }
        if (count($segments) > 20) {
            return $this->fail('At most 20 captions at a time.', 413);
        }
        $rows = [];
        $now = now();
        foreach ($segments as $s) {
            if (! is_array($s)) {
                continue;
            }
            $text = MeetRooms::clean($s['text'] ?? '', 2000);
            $start = (int) ($s['startMs'] ?? 0);
            $end = (int) ($s['endMs'] ?? 0);
            if ($text === '' || $start <= 0) {
                continue;
            }
            $lang = is_string($s['lang'] ?? null) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?$/', $s['lang']) ? $s['lang'] : null;
            $rows[] = [
                'roomId' => $room->id,
                'participantId' => $p->id,
                'peerId' => $p->peerId,
                'name' => $p->name,
                'text' => $text,
                'startMs' => $start,
                'endMs' => max($start, $end),
                'lang' => $lang,
                'created_at' => $now,
            ];
        }
        if ($rows) {
            MeetCaption::insert($rows);
        }

        return $this->ok(['saved' => count($rows)]);
    }

    // ------------------------------------------------------------------
    // leave (also by navigator.sendBeacon: raw JSON {peer, secret})
    // ------------------------------------------------------------------

    public function leave(Request $request): JsonResponse
    {
        $peerId = (string) $request->header('X-Meet-Peer', '');
        $secret = (string) $request->header('X-Meet-Secret', '');
        if ($peerId === '' || $secret === '') {
            $body = json_decode((string) $request->getContent(), true);
            if (is_array($body)) {
                $peerId = is_string($body['peer'] ?? null) ? $body['peer'] : (is_string($body['peerId'] ?? null) ? $body['peerId'] : '');
                $secret = is_string($body['secret'] ?? null) ? $body['secret'] : '';
            }
        }
        $p = $this->find($peerId, $secret);
        if (! $p) {
            return $this->fail('Join the meeting first.', 401);
        }
        if (in_array($p->status, ['in', 'waiting'], true)) {
            $wasIn = $p->status === 'in';
            $fields = ['status' => 'left', 'leftAt' => now()];
            if ($wasIn && $p->lastSeenAt) {
                $delta = (int) min(max(0, now()->getTimestamp() - $p->lastSeenAt->getTimestamp()), MeetParticipant::GONE_AFTER);
                $fields['seconds'] = DB::raw('seconds + '.$delta);
                if (MeetRoom::whereKey($p->roomId)->value('engine') === 'livekit') {
                    $fields['livekitSeconds'] = DB::raw('livekitSeconds + '.$delta);
                }
                $fields['lastSeenAt'] = now();
            }
            MeetParticipant::whereKey($p->id)->update($fields + ['updated_at' => now()]);
            $p->refresh();
            if ($wasIn) {
                MeetRooms::system($p->roomId, $p->name.' left');
                $room = MeetRoom::find($p->roomId);
                if ($room) {
                    $room->forceFill(['lastActiveAt' => now()])->save();
                    MeetRooms::left($room);
                }
            }
        }

        return $this->ok(['status' => $p->status]);
    }

    // ------------------------------------------------------------------
    // ice: fresh ICE servers (TURN credentials only for someone in a meeting)
    // ------------------------------------------------------------------

    public function ice(Request $request): JsonResponse
    {
        $p = $this->find((string) $request->header('X-Meet-Peer', ''), (string) $request->header('X-Meet-Secret', ''));
        if ($p && in_array($p->status, ['in', 'waiting'], true)) {
            return $this->ok(MeetIce::servers());
        }

        return $this->ok(['iceServers' => [MeetIce::stunOnly()], 'ttl' => 86400]);
    }

    // ------------------------------------------------------------------
    // livekit-token: the LiveKit access token while the room runs on LiveKit (only for someone in it)
    // ------------------------------------------------------------------

    public function liveKitToken(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request, true);
        if (! $p) {
            return $room;
        }
        if (! $room->isLarge()) {
            return $this->fail('This meeting is on direct connections right now: there is nothing to connect to.', 409);
        }
        if (! $this->liveKit->configured()) {
            return $this->fail('Big meetings are switched off on Meetly right now.', 503);
        }
        $access = LiveKitRooms::access($room, $p);
        if (! $access) {
            return $this->fail('This meeting is not live any more.', 409);
        }

        return $this->ok($access + ['now' => MeetRooms::nowMs()]);
    }

    // ------------------------------------------------------------------

    /**
     * What someone no longer in the room is told: left, removed, denied, or
     * ended (with the reason when a plan limit ended it).
     */
    private function outcome(MeetParticipant $p, MeetRoom $room, int $nowMs): array
    {
        $status = in_array($p->status, ['removed', 'denied'], true) ? $p->status : ($room->status === 'ended' ? 'ended' : 'left');
        $out = ['now' => $nowMs, 'status' => $status];
        if ($status === 'ended' && ($message = MeetSessions::endMessage($room))) {
            $out['message'] = $message;
        }

        return $out;
    }

    /**
     * [participant, room] from X-Meet-Peer + X-Meet-Secret, or [null, error response].
     * The room is read without its stage (scene), which can be 160 KB.
     */
    private function peer(Request $request, bool $mustBeIn = false): array
    {
        $p = $this->find((string) $request->header('X-Meet-Peer', ''), (string) $request->header('X-Meet-Secret', ''));
        if (! $p) {
            return [null, $this->fail('Join the meeting first.', 401)];
        }
        $room = MeetRoom::whereKey($p->roomId)->first(self::ROOM_COLUMNS);
        if (! $room || $room->delete_status !== 'active') {
            return [null, $this->fail('This meeting was removed.', 410)];
        }
        if ($mustBeIn && $p->status !== 'in') {
            return [null, $this->fail($p->status === 'waiting' ? 'Wait until the host lets you in.' : 'You are not in the meeting any more.', 403)];
        }

        return [$p, $room];
    }

    /**
     * A field of the JSON body read as JSON objects (stdClass), so the stage
     * and the signals keep {} apart from [] on their way back to the browsers;
     * a form-encoded body falls back to the request's input.
     */
    private function body(Request $request, string $key): mixed
    {
        if ($request->isJson()) {
            $raw = json_decode((string) $request->getContent(), false, 64);
            if (is_object($raw)) {
                return property_exists($raw, $key) ? $raw->{$key} : null;
            }
        }

        return $request->input($key);
    }

    private static function field(mixed $from, string $key): mixed
    {
        if (is_object($from)) {
            return $from->{$key} ?? null;
        }

        return is_array($from) ? ($from[$key] ?? null) : null;
    }

    /** Stored JSON back as it came (objects stay objects). */
    private static function decode(?string $json): mixed
    {
        return ($json === null || $json === '') ? null : json_decode($json, false, 128);
    }

    private function find(string $peerId, string $secret): ?MeetParticipant
    {
        if ($peerId === '' || $secret === '' || strlen($peerId) > 36 || strlen($secret) > 200) {
            return null;
        }
        $p = MeetParticipant::where('peerId', $peerId)->first();

        return $p && $p->checkSecret($secret) ? $p : null;
    }

    /** An event from the host's controls to one browser ({type: 'mute'} / {type: 'removed'}). */
    private function event(MeetRoom $room, MeetParticipant $from, ?string $to, array $data): void
    {
        MeetSignal::create([
            'roomId' => $room->id,
            'fromPeer' => $from->peerId,
            'toPeer' => $to,
            'kind' => 'event',
            'payload' => json_encode($data),
            'createdAt' => now(),
        ]);
    }
}
