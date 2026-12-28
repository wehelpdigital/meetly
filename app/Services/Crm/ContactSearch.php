<?php

namespace App\Services\Crm;

use App\Models\CrmContact;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The contacts list's search, filters and order, the same for the page, its spreadsheet and "all that match":
 *
 *   q        name, e-mail or phone
 *   tag      one of the account's tags (id)
 *   meeting  one of its meetings or webinars (room id): people who registered for it, came, booked it…
 *   source   where they first came from (CrmContact::SOURCES)
 *   did      came (joined), noshow (registered but never came), clicked (a product), code (typed one), booked,
 *            new (first seen in the period); with a meeting: in that meeting
 *   days     7, 30 or 90: only what they did in the last so many days counts (with nothing else: did anything then)
 *   score    an engagement band (Engagement::BANDS), of what they did in the period and meeting
 *   times    came to 1, 2, or 3 or more events (3)
 *   stage    a step of the customer analytics funnel (STAGES): they did it and every step before it
 *   sort     recent (last seen, the default) | newest (added) | name | email | score (most engaged first)
 *
 * score, times, stage and the score order come from Engagement::stats, worked out for the account's contacts.
 */
final class ContactSearch
{
    public const DID = [
        'came' => 'Came in',
        'noshow' => 'Registered, didn’t come',
        'clicked' => 'Clicked a product',
        'code' => 'Typed a product code',
        'booked' => 'Booked a time',
        'new' => 'First seen in the period',
    ];

    public const SORTS = ['recent' => 'Last seen', 'newest' => 'Newest', 'name' => 'Name', 'email' => 'E-mail', 'score' => 'Most engaged'];

    public const DAYS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    public const TIMES = [1 => 'Came to 1 event', 2 => 'Came to 2 events', 3 => 'Came to 3 or more'];

    /** The funnel, each step counting people who did it and every step before it. */
    public const STAGES = [
        'signed' => 'Registered or came',
        'came' => 'Came in',
        'half' => 'Stayed half or more',
        'clicked' => 'Clicked a product',
        'code' => 'Typed a product code',
    ];

    /**
     * The filters a request asks for, cleaned.
     *
     * @return array{q: string, tag: ?int, meeting: ?int, source: ?string, did: ?string, days: ?int, score: ?string, times: ?int, stage: ?string, sort: string}
     */
    public static function filters(Request $request): array
    {
        $q = mb_substr(trim((string) $request->input('q', '')), 0, 120);
        $source = (string) $request->input('source', '');
        $did = (string) $request->input('did', '');
        $score = (string) $request->input('score', '');
        $stage = (string) $request->input('stage', '');
        $sort = (string) $request->input('sort', '');

        return [
            'q' => $q,
            'tag' => $request->integer('tag') ?: null,
            'meeting' => $request->integer('meeting') ?: null,
            'source' => array_key_exists($source, CrmContact::SOURCES) ? $source : null,
            'did' => array_key_exists($did, self::DID) ? $did : null,
            'days' => array_key_exists($request->integer('days'), self::DAYS) ? $request->integer('days') : null,
            'score' => array_key_exists($score, Engagement::BANDS) ? $score : null,
            'times' => array_key_exists($request->integer('times'), self::TIMES) ? $request->integer('times') : null,
            'stage' => array_key_exists($stage, self::STAGES) ? $stage : null,
            'sort' => array_key_exists($sort, self::SORTS) ? $sort : 'recent',
        ];
    }

    /** The start of the period of the last so many days, in Philippine days (today is one of them); null: all time. */
    public static function since(?int $days): ?Carbon
    {
        return $days ? now(MeetTime::HOME)->startOfDay()->subDays($days - 1) : null;
    }

    /**
     * What the engagement numbers of a list count: the period and the meeting.
     *
     * @param  array<string, mixed>  $filters
     * @return array{since: ?Carbon, room: ?int}
     */
    public static function scope(array $filters): array
    {
        return ['since' => self::since($filters['days'] ?? null), 'room' => $filters['meeting'] ?? null];
    }

    /**
     * Whether a contact's numbers (Engagement::stats) pass the score, times and stage filters.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $s
     */
    public static function passes(array $filters, array $s): bool
    {
        $stage = match ($filters['stage'] ?? null) {
            'signed' => $s['registered'] > 0 || $s['events'] > 0,
            'came' => $s['events'] > 0,
            'half' => $s['events'] > 0 && $s['half'],
            'clicked' => $s['events'] > 0 && $s['half'] && $s['clicks'] > 0,
            'code' => $s['events'] > 0 && $s['half'] && $s['clicks'] > 0 && $s['codes'] > 0,
            default => true,
        };
        $times = match ($filters['times'] ?? null) {
            1, 2 => $s['events'] === $filters['times'],
            3 => $s['events'] >= 3,
            default => true,
        };

        return $stage && $times && (! ($filters['score'] ?? null) || $s['band'] === $filters['score']);
    }

    /**
     * The account's contacts that match, in order.
     *
     * @param  array{q: string, tag: ?int, meeting: ?int, source: ?string, did: ?string, days: ?int, score: ?string, times: ?int, stage: ?string, sort: string}  $filters
     * @param  array<int, array<string, mixed>>|null  $stats  the contacts' Engagement::stats for the filters' scope, when already worked out
     * @return Builder<CrmContact>
     */
    public static function query(int $ownerId, array $filters, ?array $stats = null): Builder
    {
        $query = CrmContact::query()->forUser($ownerId);
        if ($filters['q'] !== '') {
            $like = '%'.addcslashes(mb_strtolower($filters['q']), '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereRaw('lower(crm_contacts.email) like ?', [$like])
                ->orWhereRaw('lower(crm_contacts.name) like ?', [$like])
                ->orWhere('crm_contacts.phone', 'like', $like));
        }
        if ($filters['tag']) {
            $query->whereHas('tags', fn (Builder $q) => $q->where('crm_tags.id', $filters['tag']));
        }
        if ($filters['source']) {
            $query->where('crm_contacts.source', $filters['source']);
        }
        $meeting = $filters['meeting'];
        $since = self::since($filters['days'] ?? null)?->timezone(config('app.timezone'));
        $did = fn (array $kinds) => fn (Builder $q) => $q->whereIn('kind', $kinds)->when($meeting, fn (Builder $q) => $q->where('room_id', $meeting))
            ->when($since, fn (Builder $q) => $q->where('at', '>=', $since));
        if (($meeting || $since) && (! $filters['did'] || $filters['did'] === 'new')) {
            $query->whereHas('activities', fn (Builder $q) => $q->when($meeting, fn (Builder $q) => $q->where('room_id', $meeting))
                ->when($since && $filters['did'] !== 'new', fn (Builder $q) => $q->where('at', '>=', $since)));
        }
        if ($filters['did'] === 'new' && $since) {
            $query->where(fn (Builder $q) => $q->where('crm_contacts.first_seen_at', '>=', $since)
                ->orWhere(fn (Builder $q) => $q->whereNull('crm_contacts.first_seen_at')->where('crm_contacts.created_at', '>=', $since)));
        }
        if (self::byStats($filters)) {
            $stats ??= Engagement::stats($ownerId, self::scope($filters));
            $ids = array_keys(array_filter($stats, fn (array $s) => self::passes($filters, $s)));
            $query->whereIntegerInRaw('crm_contacts.id', $ids ?: [0]);
        }
        match ($filters['did']) {
            'came' => $query->whereHas('activities', $did(['joined'])),
            'noshow' => $query->whereHas('activities', $did(['registered', 'booked']))->whereDoesntHave('activities', $did(['joined'])),
            'clicked' => $query->whereHas('activities', $did(['clicked_product'])),
            'code' => $query->whereHas('activities', $did(['typed_code'])),
            'booked' => $query->whereHas('activities', $did(['booked'])),
            default => null,
        };
        match ($filters['sort']) {
            'newest' => $query->orderByDesc('crm_contacts.created_at')->orderByDesc('crm_contacts.id'),
            'name' => $query->orderByRaw('lower(coalesce(nullif(crm_contacts.name, \'\'), crm_contacts.email))')->orderBy('crm_contacts.id'),
            'email' => $query->orderBy('crm_contacts.email'),
            default => $query->orderByDesc('crm_contacts.last_seen_at')->orderByDesc('crm_contacts.id'),
        };

        return $query;
    }

    /** @param  array<string, mixed>  $filters  whether the score, times or stage filters narrow the list */
    public static function byStats(array $filters): bool
    {
        return (bool) (($filters['score'] ?? null) || ($filters['times'] ?? null) || ($filters['stage'] ?? null));
    }

    /**
     * The ids of the contacts that match, the most engaged first (then the last seen): the list's score order.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int, array<string, mixed>>|null  $stats
     * @return list<int>
     */
    public static function byScore(int $ownerId, array $filters, ?array $stats = null): array
    {
        $stats ??= Engagement::stats($ownerId, self::scope($filters));
        $ids = self::query($ownerId, ['sort' => 'recent'] + $filters, $stats)->pluck('crm_contacts.id')->map(fn ($id) => (int) $id)->all();
        $rank = array_flip($ids); // already the last seen first
        usort($ids, fn (int $a, int $b) => (($stats[$b]['score'] ?? 0) <=> ($stats[$a]['score'] ?? 0)) ?: ($rank[$a] <=> $rank[$b]));

        return $ids;
    }

    /** @param  array<string, mixed>  $filters  whether anything narrows the list */
    public static function narrowed(array $filters): bool
    {
        return $filters['q'] !== '' || $filters['tag'] || $filters['meeting'] || $filters['source'] || $filters['did']
            || ($filters['days'] ?? null) || self::byStats($filters);
    }
}
