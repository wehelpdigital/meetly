<?php

namespace App\Services\Crm;

use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\Certificate;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetPollVote;
use App\Models\MeetQuestion;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\ProductEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Builds contacts and their activities from what happened before the CRM kept them (crm:backfill), for the
 * meetings, webinars and booking pages that keep contacts (Crm::settings: on unless the owner turned it off):
 *
 *   registrations   their contact, tags, answers (filling only empty fields, the newest answers first) and
 *                   "registered"
 *   bookings        "booked", and "booking_cancelled" for the cancelled ones
 *   visits          one per participant row with an e-mail (a registration, or a LemonJuice account that is not
 *                   the owner's) and no visit kept yet: in at joinedAt, out at leftAt (or when last seen), and for
 *                   a pre-recorded webinar how much they watched
 *   product clicks and codes, poll answers, questions, certificates
 *   chat            how many messages each one sent (their text is not kept)
 *
 * Raised hands were never stored, so none are made. Every activity has a ref (CrmTracker), and chat counts are
 * set rather than added, so running it again adds only what is new.
 */
final class Backfill
{
    /** @var array<string, int> what was made: contacts, and activities by kind */
    private array $made = [];

    /** @var callable(string): void */
    private $say;

    /** @param  callable(string): void|null  $say  where to tell progress (the command's output) */
    public function __construct(?callable $say = null)
    {
        $this->say = $say ?? fn (string $line) => null;
    }

    /**
     * Runs for every account (or one).
     *
     * @return array<string, int> contacts made, and activities made by kind
     */
    public function run(?int $ownerId = null): array
    {
        $before = $this->counts($ownerId);
        $owners = MeetRoom::query()->when($ownerId, fn ($q) => $q->where('usersId', $ownerId))->distinct()->orderBy('usersId')->pluck('usersId')
            ->merge(BookingPage::query()->when($ownerId, fn ($q) => $q->where('usersId', $ownerId))->distinct()->pluck('usersId'))
            ->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values();
        foreach ($owners as $owner) {
            try {
                $this->owner($owner);
            } catch (Throwable $e) {
                report($e);
                ($this->say)('  account '.$owner.': stopped ('.$e->getMessage().')');
            }
        }
        $after = $this->counts($ownerId);
        foreach ($after as $what => $n) {
            $this->made[$what] = $n - ($before[$what] ?? 0);
        }

        return array_filter($this->made);
    }

    /** One account's meetings and booking pages. */
    private function owner(int $ownerId): void
    {
        $rooms = MeetRoom::where('usersId', $ownerId)->orderBy('id')->get()->filter(fn (MeetRoom $room) => Crm::settings($room)['on'])->keyBy('id');
        $pages = BookingPage::where('usersId', $ownerId)->orderBy('id')->get()->filter(fn (BookingPage $page) => Crm::pageSettings($page)['on'])->keyBy('id');
        if ($rooms->isEmpty() && $pages->isEmpty()) {
            return;
        }
        ($this->say)('  account '.$ownerId.': '.$rooms->count().' meeting(s), '.$pages->count().' booking page(s)');
        $roomIds = $rooms->keys()->all();

        // join forms, the newest first: a newer answer fills a field before an older one could
        MeetRegistration::whereIn('roomId', $rooms->filter(fn (MeetRoom $room) => ! $room->bookingId)->keys()->all())
            ->lazyByIdDesc(500)
            ->each(function (MeetRegistration $registration) use ($rooms, $ownerId) {
                if (! CrmActivity::where('user_id', $ownerId)->where('ref', 'reg:'.$registration->id)->exists()) {
                    Crm::registered($rooms->get((int) $registration->roomId), $registration, true);
                }
            });

        if ($pages->isNotEmpty()) {
            Booking::whereIn('bookingPageId', $pages->keys()->all())->lazyByIdDesc(500)->each(function (Booking $booking) use ($pages, $ownerId) {
                $page = $pages->get((int) $booking->bookingPageId);
                $registration = $booking->registrationId ? MeetRegistration::find($booking->registrationId) : null;
                if ($registration && ! CrmActivity::where('user_id', $ownerId)->where('ref', 'booking:'.$booking->id)->exists()) {
                    Crm::booked($page, $booking, $registration, true);
                }
                if ($booking->status === 'cancelled') {
                    Crm::bookingCancelled($booking);
                }
            });
        }
        if ($roomIds === []) {
            return;
        }

        $this->visits($rooms, $ownerId);
        ProductEvent::where('user_id', $ownerId)->lazyById(500)->each(fn (ProductEvent $event) => CrmTracker::productEvent($event));
        MeetPollVote::whereIn('roomId', $roomIds)->lazyById(500)->each(fn (MeetPollVote $vote) => CrmTracker::pollAnswer($vote));
        MeetQuestion::whereIn('roomId', $roomIds)->lazyById(500)->each(fn (MeetQuestion $question) => CrmTracker::question($question));
        Certificate::whereIn('room_id', $roomIds)->lazyById(500)->each(fn (Certificate $certificate) => CrmTracker::certificate($certificate));
        $this->chat($rooms);
    }

    /**
     * A visit for each participant with an e-mail that has none yet.
     *
     * @param  Collection<int, MeetRoom>  $rooms
     */
    private function visits(Collection $rooms, int $ownerId): void
    {
        MeetParticipant::whereIn('roomId', $rooms->keys()->all())
            ->where('role', '!=', 'host')
            ->where(fn ($q) => $q->whereNotNull('registrationId')->orWhere(fn ($q) => $q->whereNotNull('usersId')->where('usersId', '!=', $ownerId)))
            ->lazyById(500)
            ->each(function (MeetParticipant $p) use ($rooms) {
                if (CrmActivity::where('participant_id', $p->id)->where('kind', 'joined')->exists()) {
                    return; // kept as it happened
                }
                $room = $rooms->get((int) $p->roomId);
                $contact = $room ? CrmTracker::contactFor($room, $p) : null;
                $at = $p->joinedAt ?? $p->created_at;
                if (! $contact || ! $at) {
                    return;
                }
                $session = $p->sessionId ? MeetSession::find($p->sessionId) : null;
                $start = CrmTracker::startOf($room, $session);
                $visit = CrmTracker::record($contact, 'joined', $at, [
                    'room_id' => $room->id,
                    'session_id' => $p->sessionId,
                    'participant_id' => $p->id,
                    'data' => [
                        'title' => (string) $room->title,
                        'mode' => (string) $room->mode,
                        'recorded' => $room->isRecordedWebinar(),
                        'start' => $start?->toIso8601String(),
                        'after_s' => $start ? (int) $start->diffInSeconds($at, false) : null,
                        'role' => (string) $p->role,
                        'again' => false,
                        'backfilled' => true,
                    ],
                    'ref' => 'join:'.$p->id.':'.Crm::stamp($at),
                ]);
                if ($visit && ! $visit->ended_at && $p->status !== 'in') {
                    CrmTracker::close($room, $visit, $p);
                }
            });
    }

    /**
     * How many chat messages (and shared files) each contact sent per visit: one row each, its count set to what
     * the meeting's chat holds.
     *
     * @param  Collection<int, MeetRoom>  $rooms
     */
    private function chat(Collection $rooms): void
    {
        $counts = MeetMessage::whereIn('roomId', $rooms->keys()->all())
            ->whereNotNull('participantId')
            ->whereIn('kind', ['chat', 'file'])
            ->selectRaw('participantId, count(*) as n, min(created_at) as first_at')
            ->groupBy('participantId')
            ->get();
        $people = MeetParticipant::whereIn('id', $counts->pluck('participantId'))->get()->keyBy('id');
        foreach ($counts as $row) {
            $p = $people->get((int) $row->participantId);
            $room = $p ? $rooms->get((int) $p->roomId) : null;
            $contact = $room ? CrmTracker::contactFor($room, $p) : null;
            if (! $contact) {
                continue;
            }
            $n = (int) $row->n;
            $activity = CrmTracker::record($contact, 'chat', Carbon::parse($row->first_at), [
                'room_id' => $room->id, 'session_id' => $p->sessionId, 'participant_id' => $p->id, 'quantity' => $n,
                'ref' => 'chat:'.$p->id.':'.((int) $p->sessionId),
            ]);
            if ($activity && ! $activity->wasRecentlyCreated && (int) $activity->quantity < $n) {
                CrmActivity::whereKey($activity->id)->update(['quantity' => $n]);
            }
        }
    }

    /** @return array<string, int> contacts, and activities by kind */
    private function counts(?int $ownerId): array
    {
        $kinds = CrmActivity::query()->when($ownerId, fn ($q) => $q->where('user_id', $ownerId))
            ->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n)->all();

        return ['contacts' => CrmContact::query()->when($ownerId, fn ($q) => $q->where('user_id', $ownerId))->count()]
            + $kinds + array_fill_keys(array_keys(CrmActivity::KINDS), 0);
    }
}
