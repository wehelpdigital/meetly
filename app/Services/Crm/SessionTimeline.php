<?php

namespace App\Services\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Support\MeetTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One run of a meeting or webinar along its timeline, from its contacts' visits (CrmTracker): how many were in at
 * each moment (the average audience of each slice of time), when it started and ended, and, for its People tab,
 * each person's visits as bars from when they came in to when they left, with what they did on the way (product
 * clicks, codes typed, poll answers) as marks. Positions are percentages of the timeline; times are Philippine time.
 */
final class SessionTimeline
{
    /** The audience is told in about this many slices of time, each a whole number of minutes. */
    public const SLICES = 60;

    /** A meeting's People tab shows this many people's bars. */
    public const MAX_PEOPLE = 200;

    /** The runs a meeting's People tab offers to look at. */
    public const MAX_RUNS = 12;

    /** Marks on a person's bar: activity kind => [key, words]. */
    public const MARKS = [
        'clicked_product' => ['click', 'Clicked'],
        'typed_code' => ['code', 'Typed'],
        'poll_answer' => ['poll', 'Answered'],
    ];

    /**
     * The runs of a meeting that its contacts came to, the latest first, and the one asked for (or the latest) on
     * its timeline.
     *
     * @return array{runs: list<array{id: int, label: string}>, current: ?int, timeline: ?array<string, mixed>}
     */
    public static function forRoom(MeetRoom $room, ?int $sessionId = null): array
    {
        $ids = CrmActivity::where('user_id', $room->usersId)->where('room_id', $room->id)->where('kind', 'joined')->whereNotNull('session_id')
            ->distinct()->pluck('session_id')->map(fn ($id) => (int) $id)->all();
        $sessions = $ids ? MeetSession::whereIn('id', $ids)->where('roomId', $room->id)->orderByDesc('startedAt')->orderByDesc('id')->limit(self::MAX_RUNS)->get() : collect();
        $current = $sessions->firstWhere('id', $sessionId) ?? $sessions->first();

        return [
            'runs' => $sessions->map(fn (MeetSession $s) => ['id' => (int) $s->id, 'label' => self::local($s->startedAt ?? $s->created_at)->format('M j · g:i A')])->values()->all(),
            'current' => $current ? (int) $current->id : null,
            'timeline' => $current ? self::for($room, $current) : null,
        ];
    }

    /**
     * One run on its timeline. With $contacts, only those contacts count (the analytics page's filters); without
     * $people, only the audience and the summary are worked out.
     *
     * @param  Builder<CrmContact>|null  $contacts
     * @return ?array{from: string, to: string, startAt: ?float, endAt: ?float, start: ?string, end: ?string, running: bool, ticks: list<array{at: float, label: string}>, audience: list<array{at: float, width: float, average: float, label: string}>, peak: float, people: int, early: int, onTime: int, late: int, stayedToEnd: int, rows: list<array<string, mixed>>, more: int}
     */
    public static function for(MeetRoom $room, MeetSession $session, ?Builder $contacts = null, bool $people = true): ?array
    {
        $only = fn ($q) => $contacts ? $q->whereIn('contact_id', (clone $contacts)->reorder()->select('crm_contacts.id')->toBase()) : $q;
        $visits = $only(CrmActivity::where('user_id', $room->usersId)->where('session_id', $session->id)->where('kind', 'joined'))
            ->orderBy('at')->orderBy('id')->get(['id', 'contact_id', 'at', 'ended_at', 'seconds', 'data']);
        if ($visits->isEmpty()) {
            return null;
        }
        $now = now();
        $start = CrmTracker::startOf($room, $session) ?? $session->startedAt;
        $running = $session->endedAt === null;
        $end = $session->endedAt;
        $outOf = fn (CrmActivity $v) => $v->ended_at ?? $now;
        $from = $visits->min('at')->copy();
        $to = $visits->map($outOf)->max()->copy();
        if ($start && $start->lt($from)) {
            $from = $start->copy();
        }
        if ($end && $end->gt($to)) {
            $to = $end->copy();
        }
        $span = max(60, (int) $from->diffInSeconds($to));
        $pct = fn (CarbonInterface $at) => round(max(0, min(100, $from->diffInSeconds($at, false) * 100 / $span)), 3);

        // the average audience in each slice: the time everyone was in during it, over its length
        $slice = 60 * max(1, (int) ceil($span / 60 / self::SLICES));
        $count = (int) ceil($span / $slice);
        $inside = array_fill(0, $count, 0);
        foreach ($visits as $v) {
            $a = (int) $from->diffInSeconds($v->at);
            $b = (int) $from->diffInSeconds($outOf($v));
            for ($i = intdiv($a, $slice); $i < $count && $i * $slice < $b; $i++) {
                $inside[$i] += max(0, min($b, ($i + 1) * $slice) - max($a, $i * $slice));
            }
        }
        $audience = [];
        foreach ($inside as $i => $seconds) {
            $at = $from->copy()->addSeconds($i * $slice);
            $audience[] = [
                'at' => round($i * $slice * 100 / $span, 3),
                'width' => round(min($slice, $span - $i * $slice) * 100 / $span, 3),
                'average' => round($seconds / max(1, min($slice, $span - $i * $slice)), 1),
                'label' => self::local($at)->format('g:i A').($slice > 60 ? '–'.self::local($at->copy()->addSeconds($slice))->format('g:i A') : ''),
            ];
        }

        // when each person first came in, against the start
        $first = $visits->groupBy('contact_id')->map(fn ($vs) => $vs->first());
        $early = $onTime = $late = 0;
        foreach ($first as $v) {
            if (! $start) {
                continue;
            }
            $after = $start->diffInSeconds($v->at, false);
            $after < 0 ? $early++ : ($after <= 300 ? $onTime++ : $late++);
        }
        $stayedToEnd = $end ? $visits->groupBy('contact_id')->filter(fn ($vs) => $vs->contains(fn (CrmActivity $v) => $v->ended_at && $v->ended_at->gte($end->copy()->subMinutes(2))))->count() : 0;

        $result = [
            'from' => self::local($from)->format('g:i A'),
            'to' => self::local($to)->format('g:i A'),
            'startAt' => $start ? $pct($start) : null,
            'endAt' => $end ? $pct($end) : null,
            'start' => $start ? self::local($start)->format('g:i A') : null,
            'end' => $end ? self::local($end)->format('g:i A') : null,
            'running' => $running,
            'day' => self::local($session->startedAt ?? $from)->format('D, M j, Y'),
            'ticks' => self::ticks($from, $span, $pct),
            'audience' => $audience,
            'peak' => (float) max(array_column($audience, 'average') ?: [0]),
            'people' => $first->count(),
            'early' => $early,
            'onTime' => $onTime,
            'late' => $late,
            'stayedToEnd' => $stayedToEnd,
            'rows' => [],
            'more' => 0,
        ];
        if (! $people) {
            return $result;
        }

        $marks = $only(CrmActivity::where('user_id', $room->usersId)->where('session_id', $session->id)->whereIn('kind', array_keys(self::MARKS)))
            ->orderBy('at')->get(['contact_id', 'kind', 'at', 'data'])->groupBy('contact_id');
        $byContact = $visits->groupBy('contact_id');
        $names = CrmContact::whereIn('id', $byContact->keys()->take(self::MAX_PEOPLE)->all())->get()->keyBy('id');
        foreach ($byContact->take(self::MAX_PEOPLE) as $contactId => $vs) {
            $contact = $names->get((int) $contactId);
            if (! $contact) {
                continue;
            }
            $seconds = (int) $vs->sum(fn (CrmActivity $v) => $v->ended_at ? (int) $v->seconds : (int) $v->at->diffInSeconds($now));
            $result['rows'][] = [
                'contact' => ['id' => (int) $contact->id, 'name' => $contact->displayName(), 'url' => route('contacts.show', $contact->id)],
                'minutes' => intdiv($seconds + 30, 60),
                'visits' => $vs->map(function (CrmActivity $v) use ($pct, $outOf) {
                    $at = $pct($v->at);
                    $minutes = intdiv((int) $v->at->diffInSeconds($outOf($v)) + 30, 60);

                    return [
                        'at' => $at,
                        'width' => round(max(0.6, $pct($outOf($v)) - $at), 3),
                        'label' => self::local($v->at)->format('g:i A').' → '.($v->ended_at ? self::local($v->ended_at)->format('g:i A') : 'still in').' · '.Involvement::minutes($minutes * 60),
                    ];
                })->values()->all(),
                'marks' => ($marks->get((int) $contactId) ?? collect())->map(fn (CrmActivity $m) => [
                    'at' => $pct($m->at),
                    'kind' => self::MARKS[$m->kind][0],
                    'label' => self::MARKS[$m->kind][1].' '.match ($m->kind) {
                        'clicked_product' => ($m->data['product'] ?? '') ?: 'a product',
                        'typed_code' => (($m->data['code'] ?? '') ?: 'a code').(($m->data['product'] ?? '') ? ' ('.$m->data['product'].')' : ''),
                        default => '“'.Str::limit((string) ($m->data['question'] ?? 'a poll'), 60).'”',
                    }.' at '.self::local($m->at)->format('g:i A'),
                ])->values()->all(),
            ];
        }
        $result['more'] = max(0, $byContact->count() - self::MAX_PEOPLE);

        return $result;
    }

    /**
     * Clock times along the timeline, every 5, 10, 15, 30 or 60 minutes (or more), so about 4 to 7 show.
     *
     * @return list<array{at: float, label: string}>
     */
    private static function ticks(CarbonInterface $from, int $span, callable $pct): array
    {
        $minutes = $span / 60;
        $step = 5;
        foreach ([5, 10, 15, 30, 60, 120, 240, 480] as $step) {
            if ($minutes / $step <= 7) {
                break;
            }
        }
        $at = Carbon::createFromTimestamp((int) (ceil($from->getTimestamp() / ($step * 60)) * $step * 60), $from->getTimezone());
        $ticks = [];
        for (; $at->lte($from->copy()->addSeconds($span)); $at->addMinutes($step)) {
            $ticks[] = ['at' => $pct($at), 'label' => self::local($at)->format('g:i A')];
        }

        return $ticks;
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->timezone(MeetTime::HOME);
    }
}
