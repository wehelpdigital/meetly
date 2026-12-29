<?php

namespace App\Services\Crm;

use App\Models\CrmContact;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How engaged a contact is, from 0 to 100, from what they did in the owner's meetings and webinars (their
 * activities, CrmTracker). The points, added up and kept between 0 and 100:
 *
 *   stayed   up to 35   35 × the average share of each event they came to that they stayed for (an event is one run
 *                       of a meeting or webinar; when its length isn't known, 30 minutes counts as all of it)
 *   back     up to 15   came to 2 events: 10; to 3 or more: 15
 *   part     up to 20   4 for each chat message, poll answer, question asked or hand raised
 *   clicked  15         clicked a product shown to them
 *   code     15         typed a product's code in the chat
 *   missed   down to −20   −10 for each meeting they registered or booked for, that has run since, and they never came
 *
 * Aggregated in SQL (grouped per contact, meeting and run, on the crm_activities indexes), the rest in PHP, so it
 * reads the same on SQLite and MySQL. A scope narrows what counts: since (activities from then on), room (one
 * meeting or webinar), contacts (ids, or a query of the contacts to look at).
 */
final class Engagement
{
    /** The most each part adds (missed: the most it takes away). */
    public const WEIGHTS = ['stayed' => 35, 'back' => 15, 'part' => 20, 'clicked' => 15, 'code' => 15, 'missed' => -20];

    /** Came to exactly 2 events (3 or more: WEIGHTS['back']). */
    public const BACK_TWICE = 10;

    /** Each chat message, poll answer, question or raised hand. */
    public const PER_ACTION = 4;

    /** Each meeting registered for and missed. */
    public const PER_MISSED = 10;

    /** An event of unknown length: staying this long counts as staying for all of it. */
    public const UNKNOWN_LENGTH = 1800;

    /** Score bands: key => [label, lowest score, badge colour]. */
    public const BANDS = [
        'quiet' => ['Quiet', 0, 'gray'],
        'warm' => ['Interested', 25, 'amber'],
        'engaged' => ['Engaged', 50, 'success'],
        'hot' => ['Very engaged', 75, 'brand'],
    ];

    /** The activity kinds that count as taking part. */
    public const ACTION_KINDS = ['chat', 'poll_answer', 'question', 'raised_hand'];

    /**
     * What each contact in the scope did, and their score: only contacts who registered, came or did something.
     *
     * @param  array{since?: ?CarbonInterface, room?: ?int, contacts?: list<int>|Builder<CrmContact>|null}  $scope
     * @return array<int, array{events: int, seconds: int, shareSum: float, shareCount: int, half: bool, registered: int, showed: int, missed: int, actions: int, clicks: int, codes: int, points: array<string, int>, score: int, band: string}>
     */
    public static function stats(int $ownerId, array $scope = []): array
    {
        return self::score(self::facts($ownerId, $scope));
    }

    /** One contact's score over everything they did (their page). */
    public static function forContact(CrmContact $contact): array
    {
        return self::stats((int) $contact->user_id, ['contacts' => [(int) $contact->id]])[(int) $contact->id] ?? self::blank();
    }

    /**
     * The grouped facts the score and the analytics are made from:
     *   events         one per contact, meeting and run they came to: seconds stayed, its length (0: not known), share
     *   counts         per contact, meeting and kind (chat, polls, questions, hands, clicks, codes): how many
     *   registrations  per contact and meeting they registered or booked for: whether they came, whether they missed it
     *   rooms          the meetings named, by id
     *
     * @param  array{since?: ?CarbonInterface, room?: ?int, contacts?: list<int>|Builder<CrmContact>|null}  $scope
     * @return array{events: list<array{contact: int, room: int, session: int, seconds: int, length: int, share: float, known: bool}>, counts: list<array{contact: int, room: int, kind: string, n: int}>, registrations: list<array{contact: int, room: int, showed: bool, missed: bool}>, rooms: array<int, MeetRoom>}
     */
    public static function facts(int $ownerId, array $scope = []): array
    {
        $visits = self::activities($ownerId, $scope)->where('kind', 'joined')
            ->groupBy('contact_id', 'room_id', 'session_id')
            ->selectRaw('contact_id, room_id, session_id, sum(seconds) as stayed')
            ->get();
        // people still in: their visit counts up to now
        $open = [];
        foreach (self::activities($ownerId, $scope)->where('kind', 'joined')->whereNull('ended_at')->get(['contact_id', 'room_id', 'session_id', 'at']) as $row) {
            $key = $row->contact_id.':'.(int) $row->room_id.':'.(int) $row->session_id;
            $open[$key] = ($open[$key] ?? 0) + max(0, (int) self::time($row->at)->diffInSeconds(now()));
        }
        $counts = self::activities($ownerId, $scope)->whereIn('kind', [...self::ACTION_KINDS, 'clicked_product', 'typed_code'])
            ->groupBy('contact_id', 'room_id', 'kind')
            ->selectRaw('contact_id, room_id, kind, count(*) as n, sum(quantity) as q')
            ->get();
        $registered = self::activities($ownerId, $scope)->whereIn('kind', ['registered', 'booked'])->whereNotNull('room_id')
            ->groupBy('contact_id', 'room_id')
            ->selectRaw('contact_id, room_id, min(at) as first_at')
            ->get();

        $roomIds = $visits->pluck('room_id')->merge($registered->pluck('room_id'))->merge($counts->pluck('room_id'))->filter()->unique()->values()->all();
        $rooms = $roomIds ? MeetRoom::whereIn('id', $roomIds)->get()->keyBy('id')->all() : [];
        $sessionIds = $visits->pluck('session_id')->filter()->unique()->values()->all();
        $sessions = $sessionIds ? MeetSession::whereIn('id', $sessionIds)->get()->keyBy('id') : collect();

        $events = [];
        $lengths = [];
        $came = [];
        foreach ($visits as $row) {
            $contact = (int) $row->contact_id;
            $room = (int) $row->room_id;
            $session = (int) $row->session_id;
            $key = $contact.':'.$room.':'.$session;
            $seconds = (int) $row->stayed + ($open[$key] ?? 0);
            $length = $lengths[$room.':'.$session] ??= isset($rooms[$room]) ? Involvement::length($rooms[$room], $sessions->get($session)) : 0;
            $events[] = [
                'contact' => $contact,
                'room' => $room,
                'session' => $session,
                'seconds' => $seconds,
                'length' => $length,
                'share' => min(1.0, $seconds / ($length > 0 ? $length : self::UNKNOWN_LENGTH)),
                'known' => $length > 0,
            ];
            $came[$contact.':'.$room] = true;
        }

        // a meeting has run since they registered when one of its runs started after they did
        $lastRun = $registered->isEmpty() ? collect() : MeetSession::whereIn('roomId', $registered->pluck('room_id')->unique()->values()->all())
            ->groupBy('roomId')->selectRaw('roomId, max(startedAt) as last')->pluck('last', 'roomId');
        $registrations = [];
        foreach ($registered as $row) {
            $showed = isset($came[$row->contact_id.':'.$row->room_id]);
            $ran = ($last = $lastRun->get($row->room_id)) && self::time($last)->gte(self::time($row->first_at));
            $registrations[] = ['contact' => (int) $row->contact_id, 'room' => (int) $row->room_id, 'showed' => $showed, 'missed' => ! $showed && $ran];
        }

        return [
            'events' => $events,
            'counts' => $counts->map(fn ($row) => [
                'contact' => (int) $row->contact_id,
                'room' => (int) $row->room_id,
                'kind' => (string) $row->kind,
                'n' => $row->kind === 'chat' ? (int) $row->q : (int) $row->n,
            ])->all(),
            'registrations' => $registrations,
            'rooms' => $rooms,
        ];
    }

    /**
     * Each contact's numbers and score from the facts.
     *
     * @param  array{events: list<array<string, mixed>>, counts: list<array<string, mixed>>, registrations: list<array<string, mixed>>}  $facts
     * @return array<int, array{events: int, seconds: int, shareSum: float, shareCount: int, half: bool, registered: int, showed: int, missed: int, actions: int, clicks: int, codes: int, points: array<string, int>, score: int, band: string}>
     */
    public static function score(array $facts): array
    {
        $people = [];
        $stay = [];
        foreach ($facts['events'] as $e) {
            $p = &$people[$e['contact']];
            $p ??= self::blank();
            $p['events']++;
            $p['seconds'] += $e['seconds'];
            if ($e['known']) {
                $p['shareSum'] += $e['share'];
                $p['shareCount']++;
            }
            $p['half'] = $p['half'] || $e['share'] >= 0.5;
            $stay[$e['contact']][] = $e['share'];
            unset($p);
        }
        foreach ($facts['counts'] as $c) {
            $p = &$people[$c['contact']];
            $p ??= self::blank();
            match ($c['kind']) {
                'clicked_product' => $p['clicks'] += $c['n'],
                'typed_code' => $p['codes'] += $c['n'],
                default => $p['actions'] += $c['n'],
            };
            unset($p);
        }
        foreach ($facts['registrations'] as $r) {
            $p = &$people[$r['contact']];
            $p ??= self::blank();
            $p['registered']++;
            $p['showed'] += $r['showed'] ? 1 : 0;
            $p['missed'] += $r['missed'] ? 1 : 0;
            unset($p);
        }
        foreach ($people as $contact => $p) {
            $shares = $stay[$contact] ?? [];
            $points = [
                'stayed' => $shares ? (int) round(self::WEIGHTS['stayed'] * array_sum($shares) / count($shares)) : 0,
                'back' => $p['events'] >= 3 ? self::WEIGHTS['back'] : ($p['events'] === 2 ? self::BACK_TWICE : 0),
                'part' => min(self::WEIGHTS['part'], self::PER_ACTION * $p['actions']),
                'clicked' => $p['clicks'] > 0 ? self::WEIGHTS['clicked'] : 0,
                'code' => $p['codes'] > 0 ? self::WEIGHTS['code'] : 0,
                'missed' => max(self::WEIGHTS['missed'], -self::PER_MISSED * $p['missed']),
            ];
            $people[$contact]['points'] = $points;
            $people[$contact]['score'] = max(0, min(100, array_sum($points)));
            $people[$contact]['band'] = self::band($people[$contact]['score']);
        }

        return $people;
    }

    /** The band a score falls in (BANDS key). */
    public static function band(int $score): string
    {
        $band = 'quiet';
        foreach (self::BANDS as $key => [, $from]) {
            if ($score >= $from) {
                $band = $key;
            }
        }

        return $band;
    }

    /** The lowest and highest score of a band. */
    public static function bandRange(string $band): array
    {
        $keys = array_keys(self::BANDS);
        $i = array_search($band, $keys, true);
        $next = $keys[$i + 1] ?? null;

        return [self::BANDS[$band][1], $next ? self::BANDS[$next][1] - 1 : 100];
    }

    /**
     * How the score works, in words, for the pages that show it.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function explained(): array
    {
        return [
            ['Up to '.self::WEIGHTS['stayed'], 'for staying: '.self::WEIGHTS['stayed'].' × the average share of each event they came to that they stayed for'],
            ['Up to '.self::WEIGHTS['back'], 'for coming back: '.self::BACK_TWICE.' for 2 events, '.self::WEIGHTS['back'].' for 3 or more'],
            ['Up to '.self::WEIGHTS['part'], 'for taking part: '.self::PER_ACTION.' for each chat message, poll answer, question or raised hand'],
            [(string) self::WEIGHTS['clicked'], 'for clicking a product'],
            [(string) self::WEIGHTS['code'], 'for typing a product code'],
            ['Down to '.self::WEIGHTS['missed'], self::PER_MISSED.' off for each meeting they registered for, that ran, and they didn’t come to'],
        ];
    }

    /** @return array{events: int, seconds: int, shareSum: float, shareCount: int, half: bool, registered: int, showed: int, missed: int, actions: int, clicks: int, codes: int, points: array<string, int>, score: int, band: string} */
    public static function blank(): array
    {
        return [
            'events' => 0, 'seconds' => 0, 'shareSum' => 0.0, 'shareCount' => 0, 'half' => false,
            'registered' => 0, 'showed' => 0, 'missed' => 0, 'actions' => 0, 'clicks' => 0, 'codes' => 0,
            'points' => array_fill_keys(array_keys(self::WEIGHTS), 0), 'score' => 0, 'band' => 'quiet',
        ];
    }

    /**
     * The owner's activities in the scope.
     *
     * @param  array{since?: ?CarbonInterface, room?: ?int, contacts?: list<int>|Builder<CrmContact>|null}  $scope
     */
    public static function activities(int $ownerId, array $scope): QueryBuilder
    {
        $query = DB::table('crm_activities')->where('user_id', $ownerId);
        if ($scope['since'] ?? null) {
            $query->where('at', '>=', $scope['since']->copy()->timezone(config('app.timezone')));
        }
        if ($scope['room'] ?? null) {
            $query->where('room_id', (int) $scope['room']);
        }
        $contacts = $scope['contacts'] ?? null;
        if (is_array($contacts)) {
            $query->whereIntegerInRaw('contact_id', $contacts);
        } elseif ($contacts instanceof Builder) {
            $query->whereIn('contact_id', (clone $contacts)->reorder()->select('crm_contacts.id')->toBase());
        }

        return $query;
    }

    /** A time read from the database, in the app's time zone. */
    public static function time(mixed $value): Carbon
    {
        return Carbon::parse((string) $value, config('app.timezone'));
    }
}
