<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetBoardOp;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\MeetSignal;
use App\Services\Crm\Crm;
use App\Services\Crm\CrmTracker;
use App\Services\Crm\GuestPass;
use App\Services\Meet\MeetBreakouts;
use App\Services\Meet\MeetIce;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetMeter;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetScenes;
use App\Services\Meet\MeetSessions;
use App\Services\Meet\RecordedWebinars;
use App\Services\Meet\WebinarCast;
use App\Services\Meet\WebinarStage;
use App\Services\Selling\Products;
use App\Services\Streaming\LiveStreams;
use App\Support\BannedWords;
use App\Support\Plans;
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
 * and controls, profile, leave and ICE servers.
 *
 * After join every call carries X-Meet-Peer + X-Meet-Secret (the secret's
 * sha256 is stored). leave also takes a raw JSON body {peer, secret}, since
 * navigator.sendBeacon sends text/plain without headers.
 * Answers are {success: true, data: {...}} or {success: false, message} with a 4xx.
 *
 * The room runs on its OWNER's plan: how many people may be in it
 * (MeetRooms::maxPeople) and how long one live run may last
 * (meet_sessions.endsAt). Every poll counts what the run uses (MeetMeter):
 * webinar time while an audience watches, minutes on a plan with a monthly
 * limit; and keeps the person's seconds in the room up to date
 * (meet_participants.seconds). The poll's room.engine tells each browser how
 * it is connected.
 *
 * Webinars: the audience's page plays the broadcast (WebinarCast) and gets the
 * chat and everything that changes from its feed, so it polls only every half
 * minute (presence, time) and gets a short answer. On the stage
 * (WebinarStage) the audience raises / lowers a hand, answers an invite
 * (accept / decline) or steps back; hosts and co-hosts bring people up, send
 * them back and lower hands. Who may publish is checked here.
 *
 * Chat: a message may be private (to: a peerId), for its sender and that one
 * person only; guests write privately to the hosts, and to other guests in a
 * meeting while settings.guestsPrivate is on. The owner's banned words and the
 * room's own are covered ("****", App\Support\BannedWords). What guests may
 * do (settings.guestsHand, guestsReact, guestsRename) is checked here too.
 */
class MeetApiController extends Controller
{
    use JsonEnvelope;

    private const ROOM_COLUMNS = ['id', 'usersId', 'code', 'title', 'description', 'mode', 'engine', 'settings',
        'sceneVersion', 'epochMs', 'status', 'sessionId', 'lockedAt', 'scheduledAt',
        'lastActiveAt', 'delete_status', 'created_at', 'updated_at', 'boardOn', 'boardOpId', 'webinarKind', 'videoMediaId', 'videoSeconds', 'breakout', 'notesAt', 'notesLang'];

    private const SIGNAL_MAX = 65536;

    /** Whiteboard ops one poll sends at most (a page that just opened the board gets a bigger first batch). */
    private const BOARD_OPS = 300;

    private const BOARD_OPS_FIRST = 3000;

    private const META_MAX = 8192;

    /** A participant's own browser may not send these events: only the server sends them for a host. */
    private const HOST_EVENTS = ['mute', 'removed', 'ended', 'role', 'kick', 'quiet'];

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
            // someone signed in to LemonJuice, whose page said the host keeps their name and e-mail (GuestPass)
            $who = $host ? null : GuestPass::user($request->input('who'), $room);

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

            // a join form or a booking: the page sends the registration it came with (the form's,
            // or a personal link's); a room whose join form is on lets nobody else in
            $registrationId = $p?->registrationId;
            $token = $request->input('registration');
            if (! $host && is_string($token) && $token !== '') {
                $registrationId = MeetRegistration::where('roomId', $room->id)->where('token', $token)->whereNull('cancelledAt')->value('id') ?? $registrationId;
            }
            if (! $host && ! $registrationId && MeetJoinForms::active($room)) {
                return $this->fail('Fill in the join form first: open the meeting link again.', 403);
            }

            if (! $isHost && $room->lockedAt && ! $wasIn) {
                return $this->fail('The host locked this meeting: nobody new can join right now.', 423);
            }
            if (! $isHost && RecordedWebinars::isOver($room)) {
                return $this->fail('This webinar has ended. Thanks for coming!', 410);
            }
            if (! $isHost && ! $wasIn && MeetMeter::outOfMinutes($room)) {
                return $this->fail('The host’s free meeting time for this month is used up, so this '.($room->isWebinar() ? 'webinar' : 'meeting').' can’t start. Ask them for another time or link.', 402);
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
            if ($p && ! $isHost && ! $wasIn && $room->isWebinar() && ! WebinarStage::keepsPlace($room, $p)) {
                WebinarStage::toAudience($p);
            }
            $fields = [
                'name' => $name,
                'headline' => $headline,
                'role' => $role,
                'usersId' => $host ? $host->id : ($who?->id ?? ($p ? $p->usersId : null)),
                'registrationId' => $registrationId,
                'ip' => $request->ip(),
                'userAgent' => mb_substr((string) $request->userAgent(), 0, 255),
                'lastSeenAt' => now(),
                'leftAt' => null,
                'engine' => MeetRooms::engineFor($room, $p ?? new MeetParticipant(['role' => $role, 'stage' => 'audience'])),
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
            $watching = MeetRooms::engineFor($room, $p) === 'watch';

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
                    'engine' => MeetRooms::engineFor($room, $p),
                    'settings' => MeetRooms::state($room)['settings'],
                    'locked' => $room->lockedAt !== null,
                    'status' => $room->status,
                ],
                'ice' => MeetIce::servers(),
                // a webinar's audience sees the stage in the broadcast; it gets the scene when it comes up
                'scene' => $watching ? null : self::decode($room->scene),
                'sceneVersion' => $watching ? 0 : (int) $room->sceneVersion,
                'cast' => $watching && $p->status === 'in' ? WebinarCast::forViewer(MeetSessions::current($room)) : null,
                'epochMs' => (int) $room->epochMs,
                'now' => MeetRooms::nowMs(),
            ]);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'Could not join the meeting. Try again in a moment.'), 500);
        }
    }

    // ------------------------------------------------------------------
    // poll: about once a second per person; kept to a handful of queries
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
        if (is_array($meta) && ! empty($meta['hand']) && ! $p->isHost() && ! $room->settingsArray()['guestsHand']) {
            $meta['hand'] = false; // the host turned raised hands off
        }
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

        $webinar = $room->isWebinar();
        $session = MeetSessions::current($room);
        $present = $webinar ? MeetRooms::presentCount((int) $room->id) : null;

        MeetParticipant::whereKey($p->id)->update($touch + ['seconds' => DB::raw('seconds + '.$p->secondsSinceSeen())]);
        if (isset($touch['meta'])) {
            if (! empty($meta['hand']) && empty(((array) $p->meta)['hand'])) {
                Crm::later(fn () => CrmTracker::hand($room, $p)); // a meeting's raised hand
            }
            $p->meta = $meta;
        }

        // what this live run uses, and its limits
        $limits = ['ended' => null, 'limit' => null, 'meter' => null];
        if ($session) {
            $limits = MeetSessions::check($room, $session, $present);
            if ($limits['ended']) {
                return $this->ok($this->outcome($p->fresh(), $room->fresh(), $nowMs));
            }
        }

        if ($session && $webinar) {
            MeetSessions::countPeak($session, $present);
        }
        if ($p->isWatching()) {
            return $this->ok($this->watcherAnswer($request, $room, $session, $p, $present, $limits['limit'], $nowMs));
        }

        $sig = max(0, (int) $request->input('sig', 0));
        $sv = (int) $request->input('sv', 0);
        if ($webinar && $p->isHost()) {
            WebinarStage::fill($room);
        }

        // who is here (in a webinar: on the stage), and (for hosts) who waits at the door: one query
        $people = MeetParticipant::inRoom($room->id)
            ->whereIn('status', ['in', 'waiting'])->seenLately()
            ->when($webinar, fn ($q) => $q->where(fn ($q) => $q->where('role', '!=', 'guest')->orWhere('stage', 'on')->orWhere('status', 'waiting')))
            ->orderBy('joinedAt')->orderBy('id')
            ->get(['id', 'peerId', 'name', 'headline', 'role', 'stage', 'stageAt', 'viaHand', 'handAt', 'status', 'meta', 'joinedAt']);
        $participants = [];
        $waiting = [];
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
                ] + ($webinar ? ['viaHand' => $x->viaHand, 'onStageAt' => $x->stageAt?->getTimestampMs()] : []);
            } elseif ($p->isHost()) {
                $waiting[] = ['peerId' => $x->peerId, 'name' => $x->name, 'headline' => $x->headline, 'since' => $x->joinedAt ? $x->joinedAt->getTimestampMs() : null];
            }
        }
        if ($session && ! $webinar) {
            MeetSessions::countPeak($session, count($participants));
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
            'chat' => $this->newMessages($room, $p, max(0, (int) $request->input('chat', 0))),
            'scene' => $scene,
            'sceneVersion' => (int) $room->sceneVersion,
            'room' => MeetRooms::state($room, $p),
            'recording' => MeetRecording::where('roomId', $room->id)->where('status', 'recording')->where('delete_status', 'active')->exists(),
            'live' => LiveStreams::onAir((int) $room->id),
            'limit' => $limits['limit'],
            'meter' => $p->isHost() ? $limits['meter'] : null,
            // the "Made with Meetly" mark on the stage: off once a webinar runs on webinar time
            'mark' => MeetRooms::carriesMark($room),
            'stage' => $this->stageOf($room, $p),
            'audience' => $webinar ? $this->audienceFor($request, $room, $p, max(0, $present - count($participants))) : null,
            // is the audience seeing the stage now; and the owner's page: is it (still) the one sending
            'cast' => $webinar && $session ? (RecordedWebinars::isRecorded($room) ? RecordedWebinars::forStage($room) : [
                'state' => $session->castPeer === $p->peerId ? $session->castState : WebinarCast::state($session),
                'startedAt' => $session->castStartedAt?->getTimestampMs(),
                'take' => (int) $session->castTake,
                'mine' => $session->castPeer === $p->peerId,
            ]) : null,
        ]);
    }

    /**
     * A webinar's audience: where the broadcast is, their place, the limits, and the chat in case the feed
     * is not there (the host's page writes it). Who is on the stage, reactions and the rest come with the feed.
     *
     * @param  array<string, mixed>|null  $limit
     * @return array<string, mixed>
     */
    private function watcherAnswer(Request $request, MeetRoom $room, ?MeetSession $session, MeetParticipant $p, int $present, ?array $limit, int $nowMs): array
    {
        return [
            'now' => $nowMs,
            'status' => 'in',
            'role' => $p->role,
            'epochMs' => (int) $room->epochMs,
            'chat' => $this->newMessages($room, $p, max(0, (int) $request->input('chat', 0))),
            'room' => MeetRooms::state($room, $p),
            'limit' => $limit,
            'stage' => $this->stageOf($room, $p),
            'present' => $present,
            'cast' => WebinarCast::forViewer($session),
            // the newest signal: when they come up, the stage's earlier ones are skipped
            'sig' => (int) MeetSignal::where('roomId', $room->id)->max('id'),
        ];
    }

    /**
     * A webinar's audience as its stage sees it: how many are watching, and for hosts the line for the stage
     * and (when their page asks: the People panel is open) everyone in it.
     *
     * @return array{count: int, queue?: list<array<string, mixed>>, list?: list<array<string, mixed>>}
     */
    private function audienceFor(Request $request, MeetRoom $room, MeetParticipant $p, int $count): array
    {
        $out = ['count' => $count];
        if ($p->isHost()) {
            $out['queue'] = WebinarStage::queue((int) $room->id);
            if ($request->boolean('audience')) {
                $out['list'] = MeetParticipant::inRoom($room->id)->present()->where('role', 'guest')->where('stage', 'audience')->whereNull('handAt')
                    ->orderBy('joinedAt')->orderBy('id')->limit(500)->get(['peerId', 'name', 'headline'])
                    ->map->only(['peerId', 'name', 'headline'])->all();
            }
        }

        return $out;
    }

    /**
     * The chat after message $after that $p may read (everyone's, and their own private ones); on the first
     * poll (0) the last 50 of this session (files with their library row).
     *
     * @return list<array<string, mixed>>
     */
    private function newMessages(MeetRoom $room, MeetParticipant $p, int $after): array
    {
        $messages = MeetMessage::active()->with('media')->where('roomId', $room->id)->visibleTo((string) $p->peerId)
            ->inGroup(MeetBreakouts::chatGroup($room, $p)); // a breakout room's chat stays in that room
        if ($after > 0) {
            $messages = $messages->where('id', '>', $after)->orderBy('id')->limit(100)->get();
        } else {
            $messages = $messages
                ->when($room->epochMs > 0, fn ($q) => $q->where('created_at', '>=', Carbon::createFromTimestampMs((int) $room->epochMs)->timezone(config('app.timezone'))->startOfSecond()))
                ->orderByDesc('id')->limit(50)->get()->reverse()->values();
        }

        return $messages->map->toClient()->values()->all();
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
            if ($kind === 'event' && ! $p->isHost() && self::field($data, 'type') === 'react' && ! $room->settingsArray()['guestsReact']) {
                return $this->fail('The host turned off reactions.', 403);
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
        // a private message: only its sender and this person get it
        $to = null;
        if ($request->filled('to')) {
            $to = $this->privateTo($room, $p, $request->input('to'));
            if ($to instanceof JsonResponse) {
                return $to;
            }
        }
        // the owner's banned words (Settings > Chat) and the room's own are covered: "****"
        $body = BannedWords::mask($body, BannedWords::forRoom($room));
        $m = MeetMessage::create([
            'roomId' => $room->id,
            'participantId' => $p->id,
            'peerId' => $p->peerId,
            'toPeerId' => $to?->peerId,
            'toName' => $to?->name,
            'name' => $p->name,
            'body' => $body,
            'kind' => 'chat',
            'uid' => $uid !== '' ? $uid : null,
            // written in a breakout room: for that room (a private message is for its two people, wherever they are)
            'grp' => $to ? null : MeetBreakouts::chatGroup($room, $p),
            'delete_status' => 'active',
        ]);
        if ($to) {
            return $this->ok(['message' => $m->toClient()]); // private: no feed, no product link
        }
        $this->passChatOn($room);

        // a product's code (paid plans): the sender's page shows its card with the link
        $product = app(Products::class)->answerChat($room, $p, $body);

        return $this->ok(['message' => $m->toClient()] + ($product ? ['product' => $product] : []));
    }

    /**
     * Who a private message from $p goes to: someone in the room now. Guests write to the hosts; to another
     * guest only in a meeting, and while the host allows it (settings.guestsPrivate).
     */
    private function privateTo(MeetRoom $room, MeetParticipant $p, mixed $peerId): MeetParticipant|JsonResponse
    {
        $to = is_string($peerId) && strlen($peerId) <= 36 && $peerId !== $p->peerId
            ? MeetParticipant::inRoom($room->id)->present()->where('peerId', $peerId)->first()
            : null;
        if (! $to) {
            return $this->fail('That person is not here any more, so the message was not sent.', 404);
        }
        if (! $p->isHost() && ! $to->isHost()) {
            if ($room->isWebinar()) {
                return $this->fail('In a webinar you can write privately to the hosts only.', 403);
            }
            if (! $room->settingsArray()['guestsPrivate']) {
                return $this->fail('The host turned off private messages between guests. You can still write to the hosts.', 403);
            }
        }

        return $to;
    }

    /** A pre-recorded webinar has no host page to pass the chat on to its audience: the server writes their feed. */
    private function passChatOn(MeetRoom $room): void
    {
        if (RecordedWebinars::isRecorded($room) && ($session = MeetSessions::current($room))) {
            RecordedWebinars::chatted($room, $session);
        }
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
        // a pre-recorded webinar's audience reads the product and the comment on the screen from its feed
        if (RecordedWebinars::isRecorded($room) && ($session = MeetSessions::current($room))) {
            RecordedWebinars::staged($room, $session);
        }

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
                    $max = MeetRooms::maxPeople($room);
                    if (! $room->isWebinar() && $max >= Plans::largestMeeting()) {
                        return $this->fail('The meeting is full ('.$max.' people). For more, make a webinar on your Webinars page.', 409);
                    }

                    return $this->fail('The '.($room->isWebinar() ? 'webinar' : 'meeting').' is full ('.$max.' people'.(MeetRooms::canGrow($room) ? '' : ' on your plan').').', 409);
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
                    ->seenLately()->orderBy('joinedAt')->get();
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
                Crm::later(fn () => CrmTracker::settle($room));
                $this->event($room, $p, $target->peerId, ['type' => 'removed']);
                if ($wasIn) {
                    if (MeetRooms::announces($room, $target)) {
                        MeetRooms::system($room->id, $target->name.' was removed');
                    }
                }
                break;

            case 'mute':
                $this->event($room, $p, $target->peerId, ['type' => 'mute']);
                break;

            case 'muteAll':
                $ids = MeetParticipant::inRoom($room->id)->present()->where('id', '!=', $p->id)
                    ->where('engine', '!=', 'watch')->pluck('peerId'); // a webinar's audience has no microphone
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
                if ($action === 'cohost' && $room->isWebinar() && WebinarStage::isFull((int) $room->id, $target->id)) {
                    return $this->fail('The stage is full ('.WebinarStage::SEATS.' people), and a co-host is always on it. Send someone back to the audience first.', 409);
                }
                $target->forceFill($action === 'cohost' ? ['role' => 'cohost', 'handAt' => null] : ['role' => 'guest', 'stage' => 'audience', 'stageAt' => null, 'viaHand' => false]);
                $target->forceFill(['engine' => MeetRooms::engineFor($room, $target)])->save();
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
                    unset($in['publicSeries'], $in['openFloor']);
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

        return $this->ok(['room' => MeetRooms::state(MeetRoom::whereKey($room->id)->first(self::ROOM_COLUMNS), $p)] + $extra);
    }

    // ------------------------------------------------------------------
    // stage: a webinar's raised hands, the line for the stage and who is on it
    // ------------------------------------------------------------------

    /**
     * Anyone in a webinar: hand (raise), lower, accept / decline (an invite to
     * the stage), leave (back to the audience). Hosts and co-hosts: invite
     * (bring someone up: next in line when the stage is full), back (send
     * someone back to the audience, or take an invite back), lowerHand
     * (someone else's).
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
        if (in_array($action, ['hand', 'invite'], true) && RecordedWebinars::isRecorded($room)) {
            return $this->fail('This webinar plays a video, so nobody comes up to talk. Write in the chat instead.', 409);
        }
        $target = $p;
        if (in_array($action, ['invite', 'back', 'lowerHand'], true)) {
            if (! $p->isHost()) {
                return $this->fail('Only the host and co-hosts can do that.', 403);
            }
            $peerId = $request->input('peerId');
            $target = is_string($peerId) && $peerId !== '' ? MeetParticipant::inRoom($room->id)->where('peerId', $peerId)->where('status', 'in')->first() : null;
            if (! $target) {
                return $this->fail('That person is not in this webinar.', 404);
            }
        }

        switch ($action) {
            case 'hand':
                if (! $p->isHost() && ! $room->settingsArray()['guestsHand']) {
                    return $this->fail('The host turned off raised hands.', 403);
                }
                if (MeetRooms::canPublish($room, $p)) {
                    return $this->fail('You can already talk: no need to raise your hand.', 409);
                }
                if (! $p->handAt) {
                    $p->forceFill(['handAt' => now()])->save();
                    Crm::later(fn () => CrmTracker::hand($room, $p));
                }
                break;

            case 'lower':
            case 'lowerHand':
                $target->stage === 'next' ? WebinarStage::toAudience($target) : $target->forceFill(['handAt' => null])->save();
                break;

            case 'invite':
                if ($target->isHost()) {
                    return $this->fail($target->name.' is a host and can already talk.', 409);
                }
                if ($target->stage === 'on') {
                    return $this->fail($target->name.' is already on the stage.', 409);
                }
                if (! in_array($target->stage, ['invited', 'next'], true)) {
                    WebinarStage::bringUp($room, $target);
                }
                break;

            case 'accept':
                if ($p->stage !== 'invited') {
                    return $this->fail($p->stage === 'on' ? 'You are already on the stage.' : 'Nobody invited you to the stage (or the invite was taken back).', 409);
                }
                if (! WebinarStage::comeUp($room, $p)) {
                    return $this->fail('The stage filled up before you said yes. Raise your hand to ask again.', 409);
                }
                MeetRooms::system($room->id, $p->name.' joined the stage');
                break;

            case 'decline':
                if (in_array($p->stage, ['invited', 'next'], true)) {
                    WebinarStage::toAudience($p);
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
                WebinarStage::toAudience($target);
                if ($wasOn) {
                    MeetRooms::system($room->id, $target->name.' went back to the audience');
                }
                break;

            default:
                return $this->fail('Unknown action.');
        }
        WebinarStage::fill($room); // a seat may be free now, or a raised hand may go up by itself

        $fresh = $p->fresh();
        $answer = ['stage' => $this->stageOf($room, $fresh), 'room' => MeetRooms::state($room, $fresh)];
        if ($target->id !== $p->id) {
            $answer['place'] = (string) $target->fresh()->stage; // "next" when the stage was full
        }

        return $this->ok($answer);
    }

    /**
     * What a person is told about themselves in a webinar: {stage: host|on|invited|next|audience|null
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
        if (! $p->isHost() && ! $room->settingsArray()['guestsRename'] && MeetRooms::clean($request->input('name'), 80) !== $p->name) {
            return $this->fail('The host turned off name changes for guests.', 403);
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
            $room = MeetRoom::find($p->roomId);
            $session = $room ? MeetSessions::current($room) : null;
            if ($wasIn && $p->lastSeenAt && $room) {
                $fields += ['seconds' => DB::raw('seconds + '.$p->secondsSinceSeen()), 'lastSeenAt' => now()];
            }
            MeetParticipant::whereKey($p->id)->update($fields + ['updated_at' => now()]);
            $p->refresh();
            if ($wasIn && $room) {
                if (MeetRooms::announces($room, $p)) {
                    MeetRooms::system($p->roomId, $p->name.' left');
                }
                if ($session && $session->castPeer === $p->peerId) {
                    WebinarCast::pause($session, $p->peerId); // the page that sent the broadcast
                }
                $room->forceFill(['lastActiveAt' => now()])->save();
                MeetRooms::left($room);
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
