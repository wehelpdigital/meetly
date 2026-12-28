<?php

namespace App\Services\Crm;

use App\Models\CrmContact;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer analytics (Contacts › Analytics, Starter): how the owner's contacts behave across their meetings and
 * webinars, from what each one did (CrmTracker's activities) and their engagement score (Engagement).
 *
 * Filters: range (7, 30 or 90 days, or all time: what they did in it counts), tag, meeting (one meeting or webinar)
 * and source (where they first came from). The sections: key numbers, new contacts per day by source, the funnel
 * (registered → came → stayed half or more → clicked a product → typed a code), when people arrive and how the
 * audience goes over a run (the meeting picked, or the latest run), the spread of scores, the most engaged, how
 * many came back, the best meetings and webinars, product interest by product and by tag, and segments that open
 * the Contacts list with the same people (ContactSearch, so the numbers match).
 *
 * Grouped in SQL on the crm_activities indexes; days are made in PHP, in Philippine time, so it reads the same on
 * SQLite and MySQL.
 */
final class CustomerAnalytics
{
    public const RANGES = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'All time'];

    public const DEFAULT_RANGE = '30';

    /** The chart of new contacts shows days up to this many, then weeks, then months. */
    public const DAILY_UP_TO = 92;

    public const WEEKLY_UP_TO = 731;

    /** The most engaged, the best meetings, products and tags: this many each. */
    public const TOP = 10;

    /** Arrivals and product events read at most this many of the latest rows. */
    public const SCAN = 20000;

    /** When people first came in, against the start: key => [words, from seconds (inclusive), to seconds (exclusive)]. */
    public const ARRIVALS = [
        'veryEarly' => ['More than 5 min early', PHP_INT_MIN, -300],
        'early' => ['Up to 5 min early', -300, 0],
        'onTime' => ['On time (first 5 min)', 0, 301],
        'late' => ['5 to 15 min late', 301, 901],
        'veryLate' => ['More than 15 min late', 901, PHP_INT_MAX],
    ];

    /**
     * The filters a request asks for, cleaned: a tag and a meeting only of the owner's own.
     *
     * @return array{range: string, tag: ?int, meeting: ?int, source: ?string}
     */
    public static function filters(Request $request, User $owner): array
    {
        $range = (string) $request->query('range', self::DEFAULT_RANGE);
        $tag = $request->integer('tag') ?: null;
        $meeting = $request->integer('meeting') ?: null;
        $source = (string) $request->query('source', '');

        return [
            'range' => array_key_exists($range, self::RANGES) ? $range : self::DEFAULT_RANGE,
            'tag' => $tag && CrmTag::where('user_id', $owner->id)->whereKey($tag)->exists() ? $tag : null,
            'meeting' => $meeting && MeetRoom::where('usersId', $owner->id)->whereKey($meeting)->exists() ? $meeting : null,
            'source' => array_key_exists($source, CrmContact::SOURCES) ? $source : null,
        ];
    }

    /**
     * Everything the page shows.
     *
     * @param  array{range: string, tag: ?int, meeting: ?int, source: ?string}  $filters
     * @return array<string, mixed>
     */
    public static function for(User $owner, array $filters): array
    {
        $days = $filters['range'] === 'all' ? null : (int) $filters['range'];
        $since = ContactSearch::since($days);
        $contacts = self::contacts($owner, $filters);
        $narrow = $filters['tag'] || $filters['source'] || $filters['meeting'];
        $scope = ['since' => $since, 'room' => $filters['meeting'], 'contacts' => $narrow ? $contacts : null];
        $facts = Engagement::facts($owner->id, $scope);
        $stats = Engagement::score($facts);
        $period = self::period($owner, $since);
        $list = ['tag' => $filters['tag'], 'meeting' => $filters['meeting'], 'source' => $filters['source'], 'days' => $days];

        return [
            'period' => $period,
            'totals' => self::totals($contacts, $since, $stats, $facts),
            'newContacts' => self::newContacts($contacts, $period),
            'funnel' => self::funnel($stats, $list),
            'arrivals' => self::arrivals($owner->id, $scope),
            'timeline' => self::timeline($owner, $scope, $narrow ? $contacts : null),
            'scores' => self::scores($stats),
            'top' => self::top($stats),
            'returning' => self::returning($stats, $list),
            'meetings' => self::meetings($facts),
            'products' => self::products($owner->id, $scope),
            'productTags' => self::productTags($owner->id, $scope, $contacts),
            'segments' => self::segments($owner->id, $stats, $list),
            'list' => $list,
        ];
    }

    /**
     * The owner's contacts the filters pick (not the period: that is what they did).
     *
     * @param  array{range: string, tag: ?int, meeting: ?int, source: ?string}  $filters
     * @return Builder<CrmContact>
     */
    public static function contacts(User $owner, array $filters): Builder
    {
        return CrmContact::forUser($owner->id)
            ->when($filters['tag'], fn (Builder $q, int $tag) => $q->whereHas('tags', fn (Builder $q) => $q->where('crm_tags.id', $tag)))
            ->when($filters['source'], fn (Builder $q, string $source) => $q->where('crm_contacts.source', $source))
            ->when($filters['meeting'], fn (Builder $q, int $room) => $q->whereHas('activities', fn (Builder $q) => $q->where('room_id', $room)));
    }

    /**
     * The time covered, in Philippine days, and how the chart of new contacts groups it.
     *
     * @return array{from: Carbon, days: int, group: string, label: string}
     */
    private static function period(User $owner, ?Carbon $since): array
    {
        $today = now(MeetTime::HOME)->startOfDay();
        if ($since) {
            $days = (int) $since->diffInDays($today) + 1;

            return ['from' => $since->copy(), 'days' => $days, 'group' => self::group($days), 'label' => self::RANGES[(string) $days] ?? $days.' days'];
        }
        $first = CrmContact::forUser($owner->id)->min('first_seen_at') ?? CrmContact::forUser($owner->id)->min('created_at');
        $from = $first ? Engagement::time($first)->timezone(MeetTime::HOME)->startOfDay() : $today->copy();
        $from = $from->min($today->copy()->subDays(6));
        $days = (int) $from->diffInDays($today) + 1;

        return ['from' => $from, 'days' => $days, 'group' => self::group($days), 'label' => self::RANGES['all']];
    }

    private static function group(int $days): string
    {
        return $days <= self::DAILY_UP_TO ? 'day' : ($days <= self::WEEKLY_UP_TO ? 'week' : 'month');
    }

    /**
     * @param  Builder<CrmContact>  $contacts
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<string, mixed>  $facts
     * @return array{contacts: int, new: int, came: int, showRate: ?int, showBase: int, stay: ?int, clicked: int, coded: int, repeat: int, active: int}
     */
    private static function totals(Builder $contacts, ?Carbon $since, array $stats, array $facts): array
    {
        $showed = $missed = 0;
        foreach ($stats as $s) {
            $showed += $s['showed'];
            $missed += $s['missed'];
        }
        $known = array_filter($facts['events'], fn (array $e) => $e['known'] && isset($stats[$e['contact']]));
        $came = array_filter($stats, fn (array $s) => $s['events'] > 0);

        return [
            'contacts' => (clone $contacts)->count(),
            'new' => $since ? self::firstSeenSince(clone $contacts, $since)->count() : (clone $contacts)->count(),
            'came' => count($came),
            'showRate' => $showed + $missed > 0 ? (int) round($showed * 100 / ($showed + $missed)) : null,
            'showBase' => $showed + $missed,
            'stay' => $known ? (int) round(array_sum(array_column($known, 'share')) * 100 / count($known)) : null,
            'clicked' => count(array_filter($stats, fn (array $s) => $s['clicks'] > 0)),
            'coded' => count(array_filter($stats, fn (array $s) => $s['codes'] > 0)),
            'repeat' => count(array_filter($stats, fn (array $s) => $s['events'] >= 2)),
            'active' => count($stats),
        ];
    }

    /**
     * @param  Builder<CrmContact>  $contacts
     * @return Builder<CrmContact>
     */
    private static function firstSeenSince(Builder $contacts, Carbon $since): Builder
    {
        $at = $since->copy()->timezone(config('app.timezone'));

        return $contacts->where(fn (Builder $q) => $q->where('crm_contacts.first_seen_at', '>=', $at)
            ->orWhere(fn (Builder $q) => $q->whereNull('crm_contacts.first_seen_at')->where('crm_contacts.created_at', '>=', $at)));
    }

    /**
     * New contacts per day (week, month), split by where they came from: every day of the period, none left out.
     *
     * @param  Builder<CrmContact>  $contacts
     * @param  array{from: Carbon, days: int, group: string}  $period
     * @return array{buckets: list<array{label: string, title: string, total: int, sources: array<string, int>}>, sources: list<string>, max: int, total: int}
     */
    private static function newContacts(Builder $contacts, array $period): array
    {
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
                'label' => $period['group'] === 'month' ? $at->format('M Y') : $at->format('M j'),
                'title' => match ($period['group']) {
                    'week' => 'Week of '.$at->format('M j, Y'),
                    'month' => $at->format('F Y'),
                    default => $at->format('D, M j, Y'),
                },
                'total' => 0,
                'sources' => [],
            ];
        }
        $seen = [];
        $rows = self::firstSeenSince(clone $contacts, $period['from'])->reorder()->toBase()->get(['crm_contacts.source', 'crm_contacts.first_seen_at', 'crm_contacts.created_at']);
        foreach ($rows as $row) {
            $day = Engagement::time($row->first_seen_at ?? $row->created_at)->timezone(MeetTime::HOME)->startOfDay();
            $key = $start($day)->toDateString();
            if (! isset($buckets[$key])) {
                continue;
            }
            $source = array_key_exists((string) $row->source, CrmContact::SOURCES) ? (string) $row->source : 'manual';
            $buckets[$key]['total']++;
            $buckets[$key]['sources'][$source] = ($buckets[$key]['sources'][$source] ?? 0) + 1;
            $seen[$source] = true;
        }

        return [
            'buckets' => array_values($buckets),
            // in their fixed order, so a source keeps its colour whatever the filters
            'sources' => array_values(array_filter(array_keys(CrmContact::SOURCES), fn (string $s) => isset($seen[$s]))),
            'max' => (int) max(array_column($buckets, 'total') ?: [0]),
            'total' => (int) array_sum(array_column($buckets, 'total')),
        ];
    }

    /**
     * Each step, counting people who did it and every step before it, with its share of the first.
     *
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<string, mixed>  $list
     * @return list<array{key: string, label: string, count: int, percent: int, list: array<string, mixed>}>
     */
    private static function funnel(array $stats, array $list): array
    {
        $steps = [];
        foreach (ContactSearch::STAGES as $key => $label) {
            $count = count(array_filter($stats, fn (array $s) => ContactSearch::passes(['stage' => $key], $s)));
            $steps[] = ['key' => $key, 'label' => $label, 'count' => $count, 'list' => array_filter($list + ['stage' => $key])];
        }
        $first = max(1, $steps[0]['count']);

        return array_map(fn (array $step) => $step + ['percent' => (int) round($step['count'] * 100 / $first)], $steps);
    }

    /**
     * When people first came in to each run, against its start (data.after_s, CrmTracker): how many in each band.
     *
     * @param  array<string, mixed>  $scope
     * @return array{bands: list<array{key: string, label: string, count: int}>, total: int, early: int, onTime: int, late: int}
     */
    private static function arrivals(int $ownerId, array $scope): array
    {
        $counts = array_fill_keys(array_keys(self::ARRIVALS), 0);
        $seen = [];
        $rows = Engagement::activities($ownerId, $scope)->where('kind', 'joined')->orderByDesc('id')->limit(self::SCAN)->get(['contact_id', 'session_id', 'at', 'data']);
        foreach ($rows->sortBy('at') as $row) {
            $data = json_decode((string) $row->data, true) ?: [];
            $key = $row->contact_id.':'.$row->session_id;
            if (isset($seen[$key]) || ! empty($data['again']) || ! is_numeric($data['after_s'] ?? null)) {
                $seen[$key] = true;

                continue;
            }
            $seen[$key] = true;
            $after = (int) $data['after_s'];
            foreach (self::ARRIVALS as $band => [, $from, $to]) {
                if ($after >= $from && $after < $to) {
                    $counts[$band]++;
                }
            }
        }
        $bands = [];
        foreach (self::ARRIVALS as $key => [$label]) {
            $bands[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key]];
        }

        return [
            'bands' => $bands,
            'total' => array_sum($counts),
            'early' => $counts['veryEarly'] + $counts['early'],
            'onTime' => $counts['onTime'],
            'late' => $counts['late'] + $counts['veryLate'],
        ];
    }

    /**
     * The audience over the latest run in the scope (the meeting picked, or any).
     *
     * @param  array<string, mixed>  $scope
     * @param  Builder<CrmContact>|null  $contacts
     * @return ?array<string, mixed>
     */
    private static function timeline(User $owner, array $scope, ?Builder $contacts): ?array
    {
        $latest = Engagement::activities($owner->id, $scope)->where('kind', 'joined')->whereNotNull('session_id')->orderByDesc('at')->orderByDesc('id')->first(['room_id', 'session_id']);
        $room = $latest ? MeetRoom::where('usersId', $owner->id)->find($latest->room_id) : null;
        $session = $room ? MeetSession::where('roomId', $room->id)->find($latest->session_id) : null;
        $timeline = $session ? SessionTimeline::for($room, $session, $contacts, false) : null;

        return $timeline ? $timeline + ['room' => ['id' => (int) $room->id, 'title' => (string) $room->title, 'webinar' => $room->isWebinar(), 'url' => route('meetings.show', $room->id).'#people']] : null;
    }

    /**
     * The spread of scores in bins of 5, and how many in each band.
     *
     * @param  array<int, array<string, mixed>>  $stats
     * @return array{bins: list<array{from: int, to: int, count: int, band: string}>, bands: array<string, int>, max: int, people: int, average: ?int}
     */
    private static function scores(array $stats): array
    {
        $bins = [];
        for ($from = 0; $from < 100; $from += 5) {
            $bins[] = ['from' => $from, 'to' => $from === 95 ? 100 : $from + 4, 'count' => 0, 'band' => Engagement::band($from)];
        }
        $bands = array_fill_keys(array_keys(Engagement::BANDS), 0);
        foreach ($stats as $s) {
            $bins[min(19, intdiv($s['score'], 5))]['count']++;
            $bands[$s['band']]++;
        }

        return [
            'bins' => $bins,
            'bands' => $bands,
            'max' => (int) max(array_column($bins, 'count') ?: [0]),
            'people' => count($stats),
            'average' => $stats ? (int) round(array_sum(array_column($stats, 'score')) / count($stats)) : null,
        ];
    }

    /**
     * The most engaged contacts.
     *
     * @param  array<int, array<string, mixed>>  $stats
     * @return list<array<string, mixed>>
     */
    private static function top(array $stats): array
    {
        $ranked = $stats;
        uksort($ranked, fn (int $a, int $b) => ($ranked[$b]['score'] <=> $ranked[$a]['score']) ?: ($ranked[$b]['events'] <=> $ranked[$a]['events']) ?: ($b <=> $a));
        $ranked = array_slice($ranked, 0, self::TOP, true);
        $people = $ranked ? CrmContact::whereIntegerInRaw('id', array_keys($ranked))->get()->keyBy('id') : collect();
        $rows = [];
        foreach ($ranked as $id => $s) {
            if ($contact = $people->get($id)) {
                $rows[] = [
                    'id' => (int) $id,
                    'name' => $contact->displayName(),
                    'email' => (string) $contact->email,
                    'url' => route('contacts.show', $id),
                    'stay' => $s['shareCount'] ? (int) round($s['shareSum'] * 100 / $s['shareCount']) : null,
                ] + $s;
            }
        }

        return $rows;
    }

    /**
     * How many came to 1, 2, and 3 or more events.
     *
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<string, mixed>  $list
     * @return list<array{times: int, label: string, count: int, list: array<string, mixed>}>
     */
    private static function returning(array $stats, array $list): array
    {
        $rows = [];
        foreach (ContactSearch::TIMES as $times => $label) {
            $count = count(array_filter($stats, fn (array $s) => ContactSearch::passes(['times' => $times], $s)));
            $rows[] = ['times' => $times, 'label' => $label, 'count' => $count, 'list' => array_filter($list + ['times' => $times])];
        }

        return $rows;
    }

    /**
     * The meetings and webinars with the most people who came, with how they did.
     *
     * @param  array<string, mixed>  $facts
     * @return list<array{id: int, title: string, webinar: bool, url: string, came: int, registered: int, showRate: ?int, stay: ?int, clicks: int, codes: int, actions: int}>
     */
    private static function meetings(array $facts): array
    {
        $rows = [];
        $blank = ['came' => [], 'shares' => [], 'registered' => 0, 'showed' => 0, 'missed' => 0, 'clicks' => 0, 'codes' => 0, 'actions' => 0];
        foreach ($facts['events'] as $e) {
            $rows[$e['room']] ??= $blank;
            $rows[$e['room']]['came'][$e['contact']] = true;
            if ($e['known']) {
                $rows[$e['room']]['shares'][] = $e['share'];
            }
        }
        foreach ($facts['registrations'] as $r) {
            $rows[$r['room']] ??= $blank;
            $rows[$r['room']]['registered']++;
            $rows[$r['room']]['showed'] += $r['showed'] ? 1 : 0;
            $rows[$r['room']]['missed'] += $r['missed'] ? 1 : 0;
        }
        foreach ($facts['counts'] as $c) {
            if ($c['room']) {
                $rows[$c['room']] ??= $blank;
                $field = ['clicked_product' => 'clicks', 'typed_code' => 'codes'][$c['kind']] ?? 'actions';
                $rows[$c['room']][$field] += $c['n'];
            }
        }
        $out = [];
        foreach ($rows as $id => $r) {
            $room = $facts['rooms'][$id] ?? null;
            if (! $room || ! $r['came']) {
                continue;
            }
            $out[] = [
                'id' => (int) $id,
                'title' => (string) $room->title,
                'webinar' => $room->isWebinar(),
                'url' => route('meetings.show', $id),
                'came' => count($r['came']),
                'registered' => $r['registered'],
                'showRate' => $r['showed'] + $r['missed'] > 0 ? (int) round($r['showed'] * 100 / ($r['showed'] + $r['missed'])) : null,
                'stay' => $r['shares'] ? (int) round(array_sum($r['shares']) * 100 / count($r['shares'])) : null,
                'clicks' => $r['clicks'],
                'codes' => $r['codes'],
                'actions' => $r['actions'],
            ];
        }
        usort($out, fn (array $a, array $b) => ($b['came'] <=> $a['came']) ?: (($b['stay'] ?? 0) <=> ($a['stay'] ?? 0)) ?: ($b['id'] <=> $a['id']));

        return array_slice($out, 0, self::TOP);
    }

    /**
     * Product clicks and codes by product: how many and how many people.
     *
     * @param  array<string, mixed>  $scope
     * @return array{rows: list<array{name: string, clicks: int, codes: int, people: int}>, max: int}
     */
    private static function products(int $ownerId, array $scope): array
    {
        $rows = [];
        $events = Engagement::activities($ownerId, $scope)->whereIn('kind', ['clicked_product', 'typed_code'])->orderByDesc('id')->limit(self::SCAN)->get(['contact_id', 'kind', 'data']);
        foreach ($events as $e) {
            $data = json_decode((string) $e->data, true) ?: [];
            $name = trim((string) ($data['product'] ?? '')) ?: 'A product';
            $key = ($data['product_id'] ?? null) ? 'id:'.$data['product_id'] : 'name:'.mb_strtolower($name);
            $rows[$key] ??= ['name' => $name, 'clicks' => 0, 'codes' => 0, 'people' => []];
            $rows[$key][$e->kind === 'typed_code' ? 'codes' : 'clicks']++;
            $rows[$key]['people'][(int) $e->contact_id] = true;
        }
        // a product named the same without its id (from before ids were kept) joins the one with its id
        foreach ($rows as $key => $r) {
            if (str_starts_with($key, 'name:') && ($same = array_key_first(array_filter($rows, fn (array $o, string $k) => str_starts_with($k, 'id:') && mb_strtolower($o['name']) === substr($key, 5), ARRAY_FILTER_USE_BOTH)))) {
                $rows[$same]['clicks'] += $r['clicks'];
                $rows[$same]['codes'] += $r['codes'];
                $rows[$same]['people'] += $r['people'];
                unset($rows[$key]);
            }
        }
        $rows = array_map(fn (array $r) => ['people' => count($r['people'])] + $r, array_values($rows));
        usort($rows, fn (array $a, array $b) => ($b['clicks'] + $b['codes']) <=> ($a['clicks'] + $a['codes']) ?: strcmp($a['name'], $b['name']));
        $rows = array_slice($rows, 0, self::TOP);

        return ['rows' => $rows, 'max' => (int) max(array_map(fn (array $r) => $r['clicks'] + $r['codes'], $rows) ?: [0])];
    }

    /**
     * For each tag: how many of its people clicked a product or typed a code, of how many have it.
     *
     * @param  array<string, mixed>  $scope
     * @param  Builder<CrmContact>  $contacts
     * @return list<array{id: int, name: string, color: string, people: int, tagged: int, percent: int}>
     */
    private static function productTags(int $ownerId, array $scope, Builder $contacts): array
    {
        $buyers = Engagement::activities($ownerId, $scope)->whereIn('kind', ['clicked_product', 'typed_code'])->distinct()->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
        if ($buyers === []) {
            return [];
        }
        $universe = (clone $contacts)->reorder()->select('crm_contacts.id')->toBase();
        $tagged = DB::table('crm_contact_tag')->join('crm_tags', 'crm_tags.id', '=', 'crm_contact_tag.tag_id')
            ->where('crm_tags.user_id', $ownerId)->whereIn('crm_contact_tag.contact_id', $universe)
            ->groupBy('crm_contact_tag.tag_id')->selectRaw('crm_contact_tag.tag_id as tag, count(distinct crm_contact_tag.contact_id) as n')->pluck('n', 'tag');
        $clicked = [];
        foreach (array_chunk($buyers, 1000) as $chunk) {
            $rows = DB::table('crm_contact_tag')->join('crm_tags', 'crm_tags.id', '=', 'crm_contact_tag.tag_id')
                ->where('crm_tags.user_id', $ownerId)->whereIntegerInRaw('crm_contact_tag.contact_id', $chunk)
                ->groupBy('crm_contact_tag.tag_id')->selectRaw('crm_contact_tag.tag_id as tag, count(distinct crm_contact_tag.contact_id) as n')->pluck('n', 'tag');
            foreach ($rows as $tag => $n) {
                $clicked[(int) $tag] = ($clicked[(int) $tag] ?? 0) + (int) $n;
            }
        }
        $tags = CrmTag::where('user_id', $ownerId)->whereIn('id', array_keys($clicked))->get()->keyBy('id');
        $out = [];
        foreach ($clicked as $id => $people) {
            if ($tag = $tags->get($id)) {
                $of = max($people, (int) ($tagged[$id] ?? 0));
                $out[] = ['id' => $id, 'name' => (string) $tag->name, 'color' => (string) $tag->color, 'people' => $people, 'tagged' => $of, 'percent' => (int) round($people * 100 / max(1, $of))];
            }
        }
        usort($out, fn (array $a, array $b) => ($b['people'] <=> $a['people']) ?: ($b['percent'] <=> $a['percent']) ?: strcmp($a['name'], $b['name']));

        return array_slice($out, 0, self::TOP);
    }

    /**
     * Groups of people worth reaching, each opening the Contacts list with the same people (counted by the list's
     * own search, so the numbers match).
     *
     * @param  array<int, array<string, mixed>>  $stats
     * @param  array<string, mixed>  $list
     * @return list<array{key: string, label: string, hint: string, icon: string, count: int, list: array<string, mixed>}>
     */
    private static function segments(int $ownerId, array $stats, array $list): array
    {
        $segments = [
            ['hot', 'Very engaged', 'A score of 75 or more: your fans. Thank them, ask for a review.', 'flame', ['score' => 'hot']],
            ['noshow', 'Registered, didn’t come', 'Send them the recording or the next date.', 'calendar-x', ['did' => 'noshow']],
            ['clicked', 'Clicked a product', 'They looked: a follow-up with the link may close it.', 'mouse-pointer-click', ['did' => 'clicked']],
            ['back', 'Came to 3 or more', 'Your regulars.', 'repeat', ['times' => 3]],
            ['quiet', 'Quiet', 'Came or registered but did little: a friendly nudge.', 'moon', ['score' => 'quiet']],
            ['new', 'First seen in the period', 'Welcome them.', 'sparkles', ['did' => 'new']],
        ];
        $base = ['q' => '', 'tag' => null, 'meeting' => null, 'source' => null, 'did' => null, 'days' => null, 'score' => null, 'times' => null, 'stage' => null, 'sort' => 'recent'];
        $out = [];
        foreach ($segments as [$key, $label, $hint, $icon, $extra]) {
            if ($key === 'new' && ! $list['days']) {
                continue;
            }
            $filters = array_merge($base, $list, $extra);
            $out[] = [
                'key' => $key, 'label' => $label, 'hint' => $hint, 'icon' => $icon,
                'count' => ContactSearch::query($ownerId, $filters, $stats)->reorder()->count(),
                'list' => array_filter(array_merge($list, $extra)),
            ];
        }

        return $out;
    }
}
