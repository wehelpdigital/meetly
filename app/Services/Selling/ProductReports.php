<?php

namespace App\Services\Selling;

use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Products › Reports (paid plans): how an account's products did, from what Meetly can see for itself.
 *
 * A product's link goes to a shop somewhere else, so Meetly never learns whether anybody bought. What it
 * does see is every click on the product's button (through /go/{token}) and every code typed in a chat
 * or a Facebook or YouTube comment (product_events). This turns those into:
 *
 *   totals    clicks, different people who clicked (one browser counted once a day), codes typed, and
 *             the people Meetly knows by name; with the same numbers for the period just before
 *   series    clicks and codes per day (per week past 92 days, per month past two years)
 *   products  each product's clicks, people and codes
 *   sources   where the clicks came from (the meeting, a webinar's video, the chat's answer, an e-mail,
 *             a Facebook or YouTube reply, a shared link) and where the codes were typed
 *   rooms     each meeting or webinar's clicks and codes
 *   people    who clicked or asked, when Meetly knows them (a meeting's guest, someone who registered,
 *             a commenter's name): one row per person and product
 *
 * Every part follows the same filters: a time range, one product, one meeting.
 */
final class ProductReports
{
    /** @var array<string, string> */
    public const RANGES = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];

    public const DEFAULT_RANGE = '30';

    /** Rows on one page of the people list. */
    public const PEOPLE_PER_PAGE = 50;

    /** The newest events of known people read for the people list (enough for any account so far). */
    public const PEOPLE_SCAN = 20000;

    /** Days a chart shows one column each; past this a column is a week, past two years a month. */
    public const DAILY_UP_TO = 92;

    public const WEEKLY_UP_TO = 731;

    /** Where a click came from, or a code was typed, in the owner's words. */
    public const SOURCE_NAMES = [
        'stage' => 'In the meeting',
        'watch' => 'Webinar video',
        'popup' => 'Chat answer',
        'email' => 'E-mail',
        'chat' => 'LemonJuice chat',
        'facebook' => 'Facebook',
        'youtube' => 'YouTube',
        'page' => 'Page',
        'link' => 'Shared link',
    ];

    /**
     * The filters a request asks for, kept to what belongs to this owner.
     *
     * @return array{range: string, product: ?int, room: ?int}
     */
    public static function filters(Request $request, User $owner): array
    {
        $range = (string) $request->query('range', self::DEFAULT_RANGE);
        $id = fn (string $key) => ctype_digit((string) $request->query($key)) ? (int) $request->query($key) : null;
        $product = $id('product');
        $room = $id('room');

        return [
            'range' => array_key_exists($range, self::RANGES) ? $range : self::DEFAULT_RANGE,
            'product' => $product && Product::withTrashed()->where('user_id', $owner->id)->whereKey($product)->exists() ? $product : null,
            'room' => $room && MeetRoom::where('usersId', $owner->id)->whereKey($room)->exists() ? $room : null,
        ];
    }

    /**
     * The whole report but the people list.
     *
     * @param  array{range: string, product: ?int, room: ?int}  $filters
     * @return array<string, mixed>
     */
    public static function for(User $owner, array $filters): array
    {
        $period = self::period($owner, $filters);
        $events = self::events($owner, $filters, $period['from'], null);
        $totals = self::totals(clone $events);
        $before = $period['before'] ? self::totals(self::events($owner, $filters, $period['before'], $period['from'])) : null;

        return [
            'period' => $period,
            'totals' => $totals,
            'before' => $before,
            'series' => self::series(clone $events, $period),
            'products' => self::products(clone $events),
            'sources' => self::sources(clone $events),
            'rooms' => self::rooms(clone $events, $owner),
            'anonymous' => (clone $events)->where('kind', 'click')->whereNull('name')->whereNull('email')->count(),
        ];
    }

    /**
     * Who clicked or typed a code, when Meetly knows them: one row per person and product, the latest first.
     *
     * @param  array{range: string, product: ?int, room: ?int}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public static function people(User $owner, array $filters): Collection
    {
        $period = self::period($owner, $filters);
        $rows = self::events($owner, $filters, $period['from'], null)
            ->where(fn (Builder $q) => $q->whereNotNull('name')->orWhereNotNull('email'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PEOPLE_SCAN)
            ->get(['id', 'product_id', 'room_id', 'kind', 'source', 'participant_id', 'registration_id', 'name', 'email', 'created_at']);
        if ($rows->isEmpty()) {
            return collect();
        }
        $products = Product::withTrashed()->whereIn('id', $rows->pluck('product_id')->unique())->get(['id', 'name', 'code', 'deleted_at'])->keyBy('id');
        $rooms = MeetRoom::whereIn('id', $rows->pluck('room_id')->filter()->unique())->get(['id', 'title'])->keyBy('id');
        $at = fn (?Carbon $time) => $time?->copy()->timezone(MeetTime::HOME);

        return $rows->groupBy(fn (ProductEvent $e) => self::personKey($e).'|'.$e->product_id)
            ->map(function (Collection $list) use ($products, $rooms, $at) {
                /** @var ProductEvent $last */
                $last = $list->first();
                $named = $list->first(fn (ProductEvent $e) => (string) $e->name !== '');
                $product = $products->get($last->product_id);
                $room = $last->room_id ? $rooms->get($last->room_id) : null;

                return [
                    'name' => (string) ($named?->name ?: $list->first(fn (ProductEvent $e) => $e->email)?->email ?: 'Someone'),
                    'email' => $list->first(fn (ProductEvent $e) => (string) $e->email !== '')?->email,
                    'product' => $product ? ['id' => (int) $product->id, 'name' => (string) $product->name, 'code' => $product->code, 'gone' => $product->trashed()] : null,
                    'clicks' => $list->where('kind', 'click')->count(),
                    'codes' => $list->where('kind', 'code')->count(),
                    'where' => $list->pluck('source')->unique()->map(fn (string $s) => self::SOURCE_NAMES[$s] ?? $s)->values()->all(),
                    'room' => $room ? (string) $room->title : null,
                    'first' => $at($list->last()->created_at),
                    'last' => $at($last->created_at),
                ];
            })->values();
    }

    /** "12 clicks" and the like. */
    public static function plural(int $n, string $one, string $many): string
    {
        return number_format($n).' '.($n === 1 ? $one : $many);
    }

    /**
     * How a number moved against the period before, in words (tone: up, down or same); null for All time.
     *
     * @return array{text: string, tone: string}|null
     */
    public static function change(int $now, ?int $before, string $period): ?array
    {
        if ($before === null) {
            return null;
        }
        if ($now === $before) {
            return ['text' => 'Same as the '.$period.' before', 'tone' => 'same'];
        }
        if ($before === 0) {
            return ['text' => 'None in the '.$period.' before', 'tone' => 'up'];
        }
        $percent = (int) round(abs($now - $before) / $before * 100);

        return ['text' => max(1, $percent).'% '.($now > $before ? 'more' : 'fewer').' than the '.$period.' before', 'tone' => $now > $before ? 'up' : 'down'];
    }

    /**
     * Rounded axis steps that hold $max: [0, step, 2·step, …], a step of 1, 2 or 5 times a power of ten, at most 5 steps.
     *
     * @return list<int>
     */
    public static function ticks(int $max): array
    {
        $max = max(1, $max);
        for ($magnitude = 1; ; $magnitude *= 10) {
            foreach ([1, 2, 5] as $base) {
                $step = $base * $magnitude;
                if ($max / $step <= 5) {
                    return range(0, (int) ceil($max / $step) * $step, $step);
                }
            }
        }
    }

    // ------------------------------------------------------------------

    /**
     * The time the report covers, in Philippine time: from (start of the first day), the period before it
     * (same length, for the comparison; none for All time) and how the chart groups it.
     *
     * @param  array{range: string, product: ?int, room: ?int}  $filters
     * @return array{key: string, label: string, from: Carbon, before: ?Carbon, days: int, group: string, compare: ?string}
     */
    private static function period(User $owner, array $filters): array
    {
        $today = now(MeetTime::HOME)->startOfDay();
        if ($filters['range'] === 'all') {
            $first = self::events($owner, $filters, null, null)->min('created_at');
            $from = $first ? Carbon::parse($first, MeetTime::HOME)->startOfDay() : $today->copy();
            $from = $from->min($today->copy()->subDays(6)); // a week at least, so the chart has a shape
            $days = (int) $from->diffInDays($today) + 1;

            return ['key' => 'all', 'label' => self::RANGES['all'], 'from' => $from, 'before' => null, 'days' => $days, 'group' => self::group($days), 'compare' => null];
        }
        $days = (int) $filters['range'];
        $from = $today->copy()->subDays($days - 1);

        return [
            'key' => $filters['range'],
            'label' => self::RANGES[$filters['range']],
            'from' => $from,
            'before' => $from->copy()->subDays($days),
            'days' => $days,
            'group' => self::group($days),
            'compare' => $days.' days',
        ];
    }

    private static function group(int $days): string
    {
        return $days <= self::DAILY_UP_TO ? 'day' : ($days <= self::WEEKLY_UP_TO ? 'week' : 'month');
    }

    /**
     * The owner's events, narrowed by the filters and the time ($from inclusive, $to exclusive).
     *
     * @param  array{range: string, product: ?int, room: ?int}  $filters
     * @return Builder<ProductEvent>
     */
    private static function events(User $owner, array $filters, ?Carbon $from, ?Carbon $to): Builder
    {
        return ProductEvent::where('user_id', $owner->id)
            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from->copy()->timezone(config('app.timezone'))))
            ->when($to, fn (Builder $q) => $q->where('created_at', '<', $to->copy()->timezone(config('app.timezone'))))
            ->when($filters['product'], fn (Builder $q, int $id) => $q->where('product_id', $id))
            ->when($filters['room'], fn (Builder $q, int $id) => $q->where('room_id', $id));
    }

    /**
     * @param  Builder<ProductEvent>  $events
     * @return array{clicks: int, people: int, codes: int, known: int}
     */
    private static function totals(Builder $events): array
    {
        $byKind = (clone $events)->selectRaw('kind, count(*) as n, count(distinct visitor) as people')->groupBy('kind')->get()->keyBy('kind');
        $known = (clone $events)->where(fn (Builder $q) => $q->whereNotNull('name')->orWhereNotNull('email'))
            ->orderByDesc('id')->limit(self::PEOPLE_SCAN)
            ->get(['participant_id', 'registration_id', 'name', 'email', 'source'])
            ->map(fn (ProductEvent $e) => self::personKey($e))->unique()->count();

        return [
            'clicks' => (int) ($byKind->get('click')->n ?? 0),
            'people' => (int) ($byKind->get('click')->people ?? 0),
            'codes' => (int) ($byKind->get('code')->n ?? 0),
            'known' => $known,
        ];
    }

    /**
     * One entry per day (or week, or month) from the first day to today, with nothing left out.
     *
     * @param  Builder<ProductEvent>  $events
     * @param  array{from: Carbon, group: string}  $period
     * @return list<array{key: string, label: string, title: string, clicks: int, codes: int}>
     */
    private static function series(Builder $events, array $period): array
    {
        $counts = $events->selectRaw('date(created_at) as d, kind, count(*) as n')->groupBy('d', 'kind')->get();
        $today = now(MeetTime::HOME)->startOfDay();
        $start = fn (Carbon $day) => match ($period['group']) {
            'week' => $day->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $day->copy()->startOfMonth(),
            default => $day->copy(),
        };
        $next = fn (Carbon $at) => match ($period['group']) {
            'week' => $at->copy()->addWeek(),
            'month' => $at->copy()->addMonthNoOverflow(),
            default => $at->copy()->addDay(),
        };
        $buckets = [];
        for ($at = $start($period['from']); $at->lte($today); $at = $next($at)) {
            $buckets[$at->toDateString()] = [
                'key' => $at->toDateString(),
                'label' => $period['group'] === 'month' ? $at->format('M Y') : $at->format('M j'),
                'title' => match ($period['group']) {
                    'week' => 'Week of '.$at->format('M j, Y'),
                    'month' => $at->format('F Y'),
                    default => $at->format('D, M j, Y'),
                },
                'clicks' => 0,
                'codes' => 0,
            ];
        }
        foreach ($counts as $row) {
            $key = $start(Carbon::parse((string) $row->d, MeetTime::HOME))->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key][$row->kind === 'code' ? 'codes' : 'clicks'] += (int) $row->n;
            }
        }

        return array_values($buckets);
    }

    /**
     * @param  Builder<ProductEvent>  $events
     * @return list<array{id: int, name: string, code: ?string, gone: bool, clicks: int, people: int, codes: int}>
     */
    private static function products(Builder $events): array
    {
        $rows = $events->selectRaw('product_id, kind, count(*) as n, count(distinct visitor) as people')->groupBy('product_id', 'kind')->get()->groupBy('product_id');
        if ($rows->isEmpty()) {
            return [];
        }
        $products = Product::withTrashed()->whereIn('id', $rows->keys())->get(['id', 'name', 'code', 'deleted_at'])->keyBy('id');

        return $rows->map(function (Collection $list, $id) use ($products) {
            $mine = $list->keyBy('kind');
            $product = $products->get($id);

            return [
                'id' => (int) $id,
                'name' => $product ? (string) $product->name : 'A deleted product',
                'code' => $product?->code,
                'gone' => $product === null || $product->trashed(),
                'clicks' => (int) ($mine->get('click')->n ?? 0),
                'people' => (int) ($mine->get('click')->people ?? 0),
                'codes' => (int) ($mine->get('code')->n ?? 0),
            ];
        })->sortBy([['clicks', 'desc'], ['codes', 'desc'], ['name', 'asc']])->values()->all();
    }

    /**
     * Clicks by where they came from, and codes by where they were typed, most first.
     *
     * @param  Builder<ProductEvent>  $events
     * @return array{clicks: list<array{key: string, name: string, n: int}>, codes: list<array{key: string, name: string, n: int}>}
     */
    private static function sources(Builder $events): array
    {
        $rows = $events->selectRaw('kind, source, count(*) as n')->groupBy('kind', 'source')->get();
        $list = fn (string $kind) => $rows->where('kind', $kind)->sortByDesc('n')
            ->map(fn ($r) => ['key' => (string) $r->source, 'name' => self::SOURCE_NAMES[$r->source] ?? (string) $r->source, 'n' => (int) $r->n])->values()->all();

        return ['clicks' => $list('click'), 'codes' => $list('code')];
    }

    /**
     * Each meeting or webinar's clicks and codes, most first; null id: a link shared outside any meeting.
     *
     * @param  Builder<ProductEvent>  $events
     * @return list<array{id: ?int, title: string, url: ?string, clicks: int, codes: int}>
     */
    private static function rooms(Builder $events, User $owner): array
    {
        $rows = $events->selectRaw('room_id, kind, count(*) as n')->groupBy('room_id', 'kind')->get()->groupBy(fn ($r) => (int) $r->room_id);
        if ($rows->isEmpty()) {
            return [];
        }
        $rooms = MeetRoom::where('usersId', $owner->id)->whereIn('id', $rows->keys()->filter())->get(['id', 'title', 'delete_status'])->keyBy('id');

        return $rows->map(function (Collection $list, int $id) use ($rooms) {
            $mine = $list->keyBy('kind');
            $room = $id ? $rooms->get($id) : null;

            return [
                'id' => $id ?: null,
                'title' => $id ? ($room ? (string) $room->title : 'A deleted meeting') : 'Outside a meeting (a shared link)',
                'url' => $room && $room->delete_status === 'active' ? route('meetings.show', $room->id).'#report' : null,
                'clicks' => (int) ($mine->get('click')->n ?? 0),
                'codes' => (int) ($mine->get('code')->n ?? 0),
            ];
        })->sortBy([['clicks', 'desc'], ['codes', 'desc']])->values()->all();
    }

    /** Who an event was, as well as Meetly can tell: a registration, a visit, an e-mail, or a name on a platform. */
    private static function personKey(ProductEvent $e): string
    {
        if ($e->registration_id) {
            return 'r:'.$e->registration_id;
        }
        if ($e->participant_id) {
            return 'p:'.$e->participant_id;
        }
        if ((string) $e->email !== '') {
            return 'e:'.mb_strtolower((string) $e->email);
        }

        return 'n:'.$e->source.':'.mb_strtolower(trim((string) $e->name));
    }
}
