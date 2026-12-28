<?php

namespace App\Services\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Support\MeetTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a contact did, told in words, from their activities (CrmTracker): on their page, one group per meeting
 * ("Registered Dec 22 via join form · Joined 7:02 PM (2 min after start) · Left 7:48 PM · stayed 46 of 50 min
 * (92%) · Clicked Vlog Camera Kit at 7:30 PM · Typed CAM · Answered 2 polls"), and on a meeting's People tab one
 * row per person (each visit, how long of the run, what they clicked).
 */
final class Involvement
{
    /** A contact's page shows this many of their latest activities. */
    public const MAX_ACTIVITIES = 2000;

    /**
     * A contact's meetings, the latest first: what happened in each, in order.
     *
     * @return list<array{room: ?array{id: int, title: string, mode: string, url: string}, title: string, at: CarbonInterface, summary: list<string>, lines: list<array{icon: string, text: string, at: string, kind: string}>}>
     */
    public static function forContact(CrmContact $contact): array
    {
        $activities = CrmActivity::where('contact_id', $contact->id)->orderBy('at')->orderBy('id')->limit(self::MAX_ACTIVITIES)->get();
        $rooms = MeetRoom::whereIn('id', $activities->pluck('room_id')->filter()->unique())->get()->keyBy('id');
        $sessions = MeetSession::whereIn('id', $activities->pluck('session_id')->filter()->unique())->get()->keyBy('id');
        $groups = [];
        foreach ($activities->groupBy(fn (CrmActivity $a) => (string) ($a->room_id ?? 0)) as $roomId => $items) {
            $room = $rooms->get((int) $roomId);
            $groups[] = self::group($room, $items, $sessions);
        }
        usort($groups, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return $groups;
    }

    /**
     * @param  Collection<int, CrmActivity>  $items
     * @param  Collection<int, MeetSession>  $sessions
     * @return array{room: ?array{id: int, title: string, mode: string, url: string}, title: string, at: CarbonInterface, summary: list<string>, lines: list<array{icon: string, text: string, at: string, kind: string}>}
     */
    private static function group(?MeetRoom $room, Collection $items, Collection $sessions): array
    {
        $title = $room?->title ?? (string) ($items->first()->data['title'] ?? 'Elsewhere');
        $came = [];   // registered, booked, cancelled
        $visits = []; // in and out
        $did = [];    // watched, clicked, typed
        $lines = [];
        $polls = 0;
        foreach ($items as $a) {
            $at = self::local($a->at);
            $line = match ($a->kind) {
                'registered' => ['clipboard-check', 'Registered '.$at->format('M j').' via '.(($a->data['source'] ?? '') === 'booking' ? 'a booking' : 'the join form')],
                'booked' => ['calendar-check', 'Booked '.(($a->data['starts_at'] ?? null) ? self::local(Carbon::parse($a->data['starts_at']))->format('D, M j · g:i A') : 'a time').(($a->data['notes'] ?? null) ? ' · “'.Str::limit((string) $a->data['notes'], 80).'”' : '')],
                'booking_cancelled' => ['calendar-x', 'Cancelled the booking'.(($a->data['by'] ?? '') === 'host' ? ' (you cancelled it)' : '')],
                'joined' => ($a->data['again'] ?? false)
                    ? ['log-in', 'Came back '.$at->format('g:i A')]
                    : ['log-in', 'Joined '.$at->format('g:i A').self::lateness($a->data['after_s'] ?? null)],
                'left' => ['log-out', 'Left '.$at->format('g:i A').' · stayed '.self::minutes((int) $a->seconds)],
                'watched' => ['circle-play', 'Watched '.self::minutes((int) $a->seconds).' of the '.self::minutes((int) ($a->data['video_seconds'] ?? 0)).' video ('.(int) ($a->data['percent'] ?? 0).'%)'],
                'clicked_product' => ['mouse-pointer-click', 'Clicked '.(($a->data['product'] ?? '') ?: 'a product').' at '.$at->format('g:i A')],
                'typed_code' => ['message-square-text', 'Typed '.(($a->data['code'] ?? '') ?: 'a code').(($a->data['product'] ?? '') ? ' ('.$a->data['product'].')' : '').' at '.$at->format('g:i A')],
                'poll_answer' => ['vote', 'Answered “'.Str::limit((string) ($a->data['question'] ?? ''), 80).'”: '.implode(', ', (array) ($a->data['answer'] ?? [])).(($a->data['quiz'] ?? false) ? (($a->data['correct'] ?? false) ? ' (right)' : ' (wrong)') : '')],
                'question' => ['message-circle-question', 'Asked “'.Str::limit((string) ($a->data['text'] ?? ''), 120).'”'],
                'chat' => ['messages-square', 'Sent '.$a->quantity.' chat '.Str::plural('message', $a->quantity)],
                'raised_hand' => ['hand', 'Raised a hand at '.$at->format('g:i A')],
                'certificate' => ['award', 'Got a certificate'.(($a->data['minutes'] ?? 0) ? ' ('.self::minutes(60 * (int) $a->data['minutes']).')' : '')],
                default => ['circle', CrmActivity::KINDS[$a->kind] ?? $a->kind],
            };
            $lines[] = ['icon' => $line[0], 'text' => $line[1], 'at' => $at->format('D, M j, Y · g:i A'), 'kind' => $a->kind];
            match ($a->kind) {
                'registered', 'booked', 'booking_cancelled' => $came[] = $line[1],
                'joined' => $visits[] = $line[1],
                'left' => $visits[] = 'Left '.$at->format('g:i A'),
                'clicked_product', 'typed_code', 'watched' => $did[] = $line[1],
                'poll_answer' => $polls++,
                default => null,
            };
        }
        $summary = array_merge($came, $visits, self::stays($room, $items, $sessions), $did);
        if ($polls) {
            $summary[] = 'Answered '.$polls.' '.Str::plural('poll', $polls);
        }
        $chat = (int) $items->where('kind', 'chat')->sum('quantity');
        if ($chat) {
            $summary[] = $chat.' chat '.Str::plural('message', $chat);
        }

        return [
            'room' => $room ? ['id' => (int) $room->id, 'title' => (string) $room->title, 'mode' => (string) $room->mode, 'url' => route('meetings.show', $room->id)] : null,
            'title' => $title,
            'at' => $items->max('at'),
            'summary' => $summary,
            'lines' => $lines,
        ];
    }

    /**
     * How long they stayed in each run of the meeting, of how long it ran: "stayed 46 of 50 min (92%)", with the
     * time away between visits ("away 4 min").
     *
     * @param  Collection<int, CrmActivity>  $items
     * @param  Collection<int, MeetSession>  $sessions
     * @return list<string>
     */
    private static function stays(?MeetRoom $room, Collection $items, Collection $sessions): array
    {
        $out = [];
        foreach ($items->where('kind', 'joined')->groupBy(fn (CrmActivity $a) => (string) ($a->session_id ?? 0)) as $sessionId => $visits) {
            $stayed = (int) $visits->sum('seconds');
            $length = $room ? self::length($room, $sessions->get((int) $sessionId)) : 0;
            $text = 'stayed '.self::minutes($stayed);
            if ($length > 0) {
                // "46 of 50 min" while both are under an hour, "1 h 15 min of 1 h 30 min" past it
                $text = 'stayed '.self::minutes(min($stayed, $length), $length >= 3570).' of '.self::minutes($length).' ('.min(100, (int) round($stayed * 100 / $length)).'%)';
            }
            $away = 0;
            $previous = null;
            foreach ($visits as $visit) {
                if ($previous?->ended_at && $visit->at->gt($previous->ended_at)) {
                    $away += (int) $previous->ended_at->diffInSeconds($visit->at);
                }
                $previous = $visit;
            }
            if ($visits->count() > 1) {
                $text .= ' · '.$visits->count().' visits, away '.self::minutes($away);
            }
            $out[] = $text;
        }

        return $out;
    }

    /** How long a run of the meeting lasted (a pre-recorded webinar: its video), in seconds; 0 when unknown. */
    public static function length(MeetRoom $room, ?MeetSession $session): int
    {
        if ($room->isRecordedWebinar() && (int) $room->videoSeconds > 0) {
            return (int) $room->videoSeconds;
        }
        if (! $session) {
            return 0;
        }
        $start = CrmTracker::startOf($room, $session) ?? $session->startedAt;
        $end = $session->endedAt ?? now();

        return $start && $end->gt($start) ? (int) $start->diffInSeconds($end) : 0;
    }

    /**
     * A meeting's people as its People tab shows them: each contact with their visits, minutes, share of the
     * run and what they clicked, the latest visitor first.
     *
     * @return list<array{contact: array{id: int, name: string, email: string, url: string}, visits: list<array{in: string, out: ?string, minutes: int}>, minutes: int, percent: ?int, clicks: list<array{product: string, at: string}>, codes: int, polls: int, chat: int, hands: int, registered: bool}>
     */
    public static function forRoom(MeetRoom $room, int $limit = 300): array
    {
        $activities = CrmActivity::where('user_id', $room->usersId)->where('room_id', $room->id)->orderBy('at')->orderBy('id')->limit(20000)->get();
        if ($activities->isEmpty()) {
            return [];
        }
        $contacts = CrmContact::whereIn('id', $activities->pluck('contact_id')->unique())->get()->keyBy('id');
        $sessions = MeetSession::whereIn('id', $activities->pluck('session_id')->filter()->unique())->get()->keyBy('id');
        $rows = [];
        foreach ($activities->groupBy('contact_id') as $contactId => $items) {
            $contact = $contacts->get((int) $contactId);
            if (! $contact) {
                continue;
            }
            $visits = $items->where('kind', 'joined');
            $seconds = (int) $visits->sum('seconds');
            $length = 0;
            foreach ($visits->pluck('session_id')->unique() as $sessionId) {
                $length += self::length($room, $sessions->get((int) $sessionId));
            }
            $rows[] = [
                'contact' => ['id' => (int) $contact->id, 'name' => $contact->displayName(), 'email' => (string) $contact->email, 'url' => route('contacts.show', $contact->id)],
                'visits' => $visits->map(fn (CrmActivity $v) => [
                    'in' => self::local($v->at)->format('M j · g:i A'),
                    'out' => $v->ended_at ? self::local($v->ended_at)->format('g:i A') : null,
                    'minutes' => intdiv((int) $v->seconds + 30, 60),
                ])->values()->all(),
                'minutes' => intdiv($seconds + 30, 60),
                'percent' => $length > 0 && $visits->isNotEmpty() ? min(100, (int) round($seconds * 100 / $length)) : null,
                'clicks' => $items->where('kind', 'clicked_product')->map(fn (CrmActivity $c) => ['product' => (string) ($c->data['product'] ?? 'A product'), 'at' => self::local($c->at)->format('g:i A')])->values()->all(),
                'codes' => $items->where('kind', 'typed_code')->count(),
                'polls' => $items->where('kind', 'poll_answer')->count(),
                'chat' => (int) $items->where('kind', 'chat')->sum('quantity'),
                'hands' => $items->where('kind', 'raised_hand')->count(),
                'registered' => $items->whereIn('kind', ['registered', 'booked'])->isNotEmpty(),
                'last' => $items->max('at'),
            ];
        }
        usort($rows, fn (array $a, array $b) => $b['last'] <=> $a['last']);

        return array_slice(array_map(function (array $row) {
            unset($row['last']);

            return $row;
        }, $rows), 0, $limit);
    }

    /** "(2 min after start)", "(5 min early)", "(on time)". */
    public static function lateness(mixed $afterSeconds): string
    {
        if (! is_numeric($afterSeconds)) {
            return '';
        }
        $minutes = (int) round(((int) $afterSeconds) / 60);

        return match (true) {
            $minutes === 0 => ' (on time)',
            $minutes > 0 => ' ('.self::minutes($minutes * 60).' after start)',
            default => ' ('.self::minutes(-$minutes * 60).' early)',
        };
    }

    /** "46 min", "1 h 5 min", "under a minute". */
    public static function minutes(int $seconds, bool $unit = true): string
    {
        $minutes = (int) round($seconds / 60);
        if ($seconds > 0 && $minutes === 0) {
            return 'under a minute';
        }
        if ($minutes < 60 || ! $unit) {
            return $minutes.($unit ? ' min' : '');
        }

        return intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : '');
    }

    private static function local(CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->timezone(MeetTime::HOME);
    }
}
