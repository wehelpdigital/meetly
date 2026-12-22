<?php

namespace App\Services\Meet;

use App\Models\LiveComment;
use App\Models\LiveStream;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Support\MeetTime;
use App\Support\StreamPlatforms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How a meeting or webinar went, for its page's Report tab: who registered
 * and came, how many watched at once and for how long, what they did (chat,
 * raised hands, files, product clicks and codes), and its live videos on
 * Facebook, YouTube and the rest (viewers at the peak, comments, codes asked).
 * Counted over every time the room ran, with one row per run.
 */
class MeetReport
{
    /** Runs listed one by one (the newest). */
    public const SESSIONS_SHOWN = 20;

    /** People listed under a product as having clicked it (the newest). */
    public const CLICKERS_SHOWN = 30;

    /**
     * @return array{
     *     people: array{registered: int, came: int, rate: ?int, visits: int, peak: int, minutes: int, averageMinutes: int, hosts: int},
     *     engagement: array{chat: int, chatters: int, hands: int, files: int, social: int, clicks: int, codes: int, interacted: int},
     *     sessions: list<array{started: string, minutes: int, peak: int, people: int}>,
     *     streams: list<array{title: string, started: ?string, minutes: int, status: string, places: list<array{name: string, platform: string, peak: int, comments: int}>, comments: int, codes: int}>,
     *     products: list<array{name: string, code: ?string, clicks: int, people: int, codes: int, sources: array<string, int>, clickers: list<array{name: string, email: ?string, at: string, source: string}>}>,
     *     orders: array{all: int, new: int},
     *     ran: bool
     * }
     */
    public static function for(MeetRoom $room): array
    {
        $sessions = MeetSession::where('roomId', $room->id)->orderByDesc('startedAt')->get(['id', 'startedAt', 'endedAt', 'peakPeople', 'attendeeSeconds']);
        $visits = MeetParticipant::inRoom($room->id)->whereNotIn('status', ['waiting', 'denied'])->get(['id', 'sessionId', 'role', 'seconds', 'handAt', 'viaHand', 'registrationId']);
        $guests = $visits->whereNotIn('role', ['host', 'cohost']);
        $registered = MeetRegistration::where('roomId', $room->id)->whereNull('cancelledAt')->count();
        $came = MeetRegistration::where('roomId', $room->id)->whereNull('cancelledAt')->whereNotNull('joinedAt')->count();

        $messages = MeetMessage::where('roomId', $room->id);
        $chat = (clone $messages)->where('kind', 'chat')->count();
        $chatters = (clone $messages)->where('kind', 'chat')->whereNotNull('participantId')->distinct()->count('participantId');
        $events = ProductEvent::where('room_id', $room->id)->get(['product_id', 'kind', 'source', 'participant_id', 'registration_id', 'name', 'email', 'visitor', 'created_at']);

        $interacted = collect()
            ->merge((clone $messages)->where('kind', 'chat')->whereNotNull('participantId')->distinct()->pluck('participantId'))
            ->merge($visits->filter(fn (MeetParticipant $p) => $p->handAt !== null || $p->viaHand)->pluck('id'))
            ->merge($events->pluck('participant_id')->filter())
            ->unique()->count();
        $minutes = (int) round($guests->sum('seconds') / 60);

        return [
            'people' => [
                'registered' => $registered,
                'came' => $came,
                'rate' => $registered > 0 ? (int) round($came / $registered * 100) : null,
                'visits' => $guests->count(),
                'peak' => (int) $sessions->max('peakPeople'),
                'minutes' => $minutes,
                'averageMinutes' => $guests->count() > 0 ? (int) round($guests->sum('seconds') / 60 / $guests->count()) : 0,
                'hosts' => $visits->whereIn('role', ['host', 'cohost'])->count(),
            ],
            'engagement' => [
                'chat' => $chat,
                'chatters' => $chatters,
                'hands' => $visits->filter(fn (MeetParticipant $p) => $p->handAt !== null || $p->viaHand)->count(),
                'files' => (clone $messages)->where('kind', 'file')->count(),
                'social' => LiveComment::where('room_id', $room->id)->count(),
                'clicks' => $events->where('kind', 'click')->count(),
                'codes' => $events->where('kind', 'code')->count(),
                'interacted' => $interacted,
            ],
            'sessions' => $sessions->take(self::SESSIONS_SHOWN)->map(function (MeetSession $s) use ($visits) {
                $start = $s->startedAt ? Carbon::parse($s->startedAt) : null;
                $end = $s->endedAt ? Carbon::parse($s->endedAt) : null;

                return [
                    'started' => $start ? $start->copy()->timezone(MeetTime::HOME)->format('M j, Y · g:i A') : '—',
                    'minutes' => $start ? (int) round($start->diffInSeconds($end ?? now()) / 60) : 0,
                    'peak' => (int) $s->peakPeople,
                    'people' => $visits->where('sessionId', $s->id)->whereNotIn('role', ['host', 'cohost'])->count(),
                    'running' => $end === null,
                ];
            })->values()->all(),
            'streams' => self::streams($room),
            'products' => self::products($events),
            'orders' => ['all' => Order::where('room_id', $room->id)->count(), 'new' => Order::where('room_id', $room->id)->where('status', 'new')->count()],
            'ran' => $sessions->isNotEmpty(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function streams(MeetRoom $room): array
    {
        $streams = LiveStream::where('room_id', $room->id)->whereNotNull('started_at')->orderByDesc('id')->limit(10)->get();
        if ($streams->isEmpty()) {
            return [];
        }
        $comments = LiveComment::whereIn('live_stream_id', $streams->pluck('id'))
            ->selectRaw('live_stream_id, target, count(*) as n, sum(case when product_code is not null then 1 else 0 end) as codes')
            ->groupBy('live_stream_id', 'target')->get()->groupBy('live_stream_id');

        return $streams->map(function (LiveStream $stream) use ($comments) {
            $mine = $comments->get($stream->id, collect())->keyBy('target');
            $viewers = (array) ($stream->viewers ?? []);
            $places = collect((array) ($stream->targets ?? []))->map(fn (array $t) => [
                'name' => (string) ($t['name'] ?? ''),
                'platform' => StreamPlatforms::name((string) ($t['platform'] ?? '')),
                'peak' => (int) ($viewers[$t['id'] ?? '']['peak'] ?? 0),
                'comments' => (int) ($mine[$t['id'] ?? '']->n ?? 0),
            ])->values()->all();
            $start = $stream->started_at;
            $end = $stream->ended_at ?? ($stream->status === 'live' ? now() : $stream->seen_at);

            return [
                'title' => (string) $stream->title,
                'started' => $start?->copy()->timezone(MeetTime::HOME)->format('M j, Y · g:i A'),
                'minutes' => $start && $end ? (int) round($start->diffInSeconds($end) / 60) : 0,
                'status' => (string) $stream->status,
                'places' => $places,
                'comments' => (int) $mine->sum('n'),
                'codes' => (int) $mine->sum('codes'),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, ProductEvent>  $events
     * @return list<array<string, mixed>>
     */
    private static function products($events): array
    {
        if ($events->isEmpty()) {
            return [];
        }
        $products = Product::withTrashed()->whereIn('id', $events->pluck('product_id')->unique())->get(['id', 'name', 'code'])->keyBy('id');

        return $events->groupBy('product_id')->map(function ($list, $id) use ($products) {
            $clicks = $list->where('kind', 'click');

            return [
                'name' => (string) ($products[$id]->name ?? 'A deleted product'),
                'code' => $products[$id]->code ?? null,
                'clicks' => $clicks->count(),
                'people' => $clicks->pluck('visitor')->filter()->unique()->count(),
                'codes' => $list->where('kind', 'code')->count(),
                'sources' => $clicks->countBy('source')->sortDesc()->all(),
                'clickers' => $list->filter(fn (ProductEvent $e) => $e->name || $e->email)->sortByDesc('created_at')
                    ->unique(fn (ProductEvent $e) => ($e->registration_id ?: $e->participant_id ?: $e->name).'|'.$e->kind)
                    ->take(self::CLICKERS_SHOWN)
                    ->map(fn (ProductEvent $e) => [
                        'name' => (string) ($e->name ?: $e->email),
                        'email' => $e->email,
                        'at' => $e->created_at?->copy()->timezone(MeetTime::HOME)->format('M j, g:i A') ?? '',
                        'source' => $e->kind === 'code' ? 'typed the code' : 'clicked',
                    ])->values()->all(),
            ];
        })->sortByDesc('clicks')->values()->all();
    }
}
