<?php

namespace App\Services\Crm;

use App\Models\Certificate;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use App\Models\MeetQuestion;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\ProductEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the host's contacts did in their meetings and webinars, kept as activities (crm_activities), when the
 * room keeps contacts (Crm::settings). Only people the room can put an e-mail to are followed: a registration
 * (a join form, a personal link, a booking), or someone signed in to LemonJuice who joined with a guest pass
 * (GuestPass). The host is never one of their own contacts.
 *
 * Activities and what their data holds:
 *   registered         source (form | booking), registration_id, title
 *   joined             one row per visit (coming back counts as another): at = in, ended_at = out, seconds = stayed;
 *                      data: title, mode, recorded (a pre-recorded webinar), start (when the meeting started or was
 *                      due, ISO), after_s (seconds after that start they came in; negative: early), role, again
 *                      (an earlier visit in the same run)
 *   left               at = out; data: visit_id (the joined row), seconds
 *   watched            a pre-recorded webinar, per visit: seconds of the video seen; data: visit_id, video_seconds,
 *                      from_s, to_s, percent
 *   clicked_product    data: product_id, product, source (ProductEvent::SOURCES), event_id
 *   typed_code         data: product_id, product, code, source, event_id
 *   poll_answer        data: poll_id, question, quiz, correct (quiz: bool, else null), answer (the picked options)
 *   question           data: question_id, text (the first 200 characters)
 *   chat               one row per visit: at = their first message, quantity = how many (their text is not kept)
 *   raised_hand        data: webinar (bool)
 *   certificate        data: certificate_id, code, minutes, held_on
 *   booked             data: booking_id, page_id, title, starts_at, notes
 *   booking_cancelled  data: booking_id, by (guest | host), title
 *
 * Every row carries room_id, and session_id + participant_id when it happened in a live run. ref keeps a row from
 * being written twice (pe:{product event}, vote:{id}, q:{id}, cert:{id}, reg:{registration}, booking:{id},
 * booking-cancel:{id}, join:{participant}:{unix time}, left:{visit}, watch:{visit}, chat:{participant}:{session},
 * hand:{participant}:{unix time}), so crm:backfill can run again safely.
 */
final class CrmTracker
{
    /** Someone who went quiet this long before being marked gone left when they were last seen (seconds). */
    private const QUIET_SECONDS = 60;

    /** The model events that become activities (AppServiceProvider). */
    public static function listen(): void
    {
        ProductEvent::created(fn (ProductEvent $event) => Crm::later(fn () => self::productEvent($event)));
        MeetPollVote::created(fn (MeetPollVote $vote) => Crm::later(fn () => self::pollAnswer($vote)));
        MeetQuestion::created(fn (MeetQuestion $question) => Crm::later(fn () => self::question($question)));
        Certificate::created(fn (Certificate $certificate) => Crm::later(fn () => self::certificate($certificate)));
        MeetMessage::created(function (MeetMessage $message) {
            if ($message->participantId && in_array($message->kind, ['chat', 'file'], true)) {
                Crm::later(fn () => self::chat($message));
            }
        });
    }

    /**
     * Keeps one activity (a row with the same ref is kept as it is and returned).
     *
     * @param  array{room_id?: ?int, session_id?: ?int, participant_id?: ?int, ended_at?: ?CarbonInterface, seconds?: int, quantity?: int, data?: ?array, ref?: ?string}  $extra
     */
    public static function record(CrmContact $contact, string $kind, CarbonInterface $at, array $extra = []): ?CrmActivity
    {
        $ref = isset($extra['ref']) ? mb_substr((string) $extra['ref'], 0, 80) : null;
        if ($ref !== null && ($have = CrmActivity::where('user_id', $contact->user_id)->where('ref', $ref)->first())) {
            return $have;
        }
        try {
            $activity = CrmActivity::create([
                'user_id' => $contact->user_id,
                'contact_id' => $contact->id,
                'room_id' => $extra['room_id'] ?? null,
                'session_id' => $extra['session_id'] ?? null,
                'participant_id' => $extra['participant_id'] ?? null,
                'kind' => $kind,
                'at' => $at,
                'ended_at' => $extra['ended_at'] ?? null,
                'seconds' => max(0, (int) ($extra['seconds'] ?? 0)),
                'quantity' => max(1, (int) ($extra['quantity'] ?? 1)),
                'data' => $extra['data'] ?? null,
                'ref' => $ref,
            ]);
        } catch (QueryException $e) {
            if ($ref === null) {
                throw $e;
            }

            return CrmActivity::where('user_id', $contact->user_id)->where('ref', $ref)->first(); // kept at the same moment
        }
        self::seen($contact, $at);

        return $activity;
    }

    /** The contact was seen then: last seen moves up to it (first seen back to it). */
    public static function seen(CrmContact $contact, CarbonInterface $at): void
    {
        CrmContact::whereKey($contact->id)->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $at))->update(['last_seen_at' => $at]);
        CrmContact::whereKey($contact->id)->where(fn ($q) => $q->whereNull('first_seen_at')->orWhere('first_seen_at', '>', $at))->update(['first_seen_at' => $at]);
    }

    /**
     * The contact a visit belongs to: the one it was already linked to, else its registration's e-mail, else the
     * LemonJuice account it joined with. Made (merged by e-mail) when the room keeps contacts; null when it doesn't,
     * for the host, and for a guest the room has no e-mail for.
     */
    public static function contactFor(MeetRoom $room, MeetParticipant $p): ?CrmContact
    {
        if ($p->role === 'host' || ($p->usersId && (int) $p->usersId === (int) $room->usersId)) {
            return null;
        }
        if (! Crm::settings($room)['on']) {
            return null;
        }
        $linked = CrmActivity::where('participant_id', $p->id)->where('user_id', $room->usersId)->latest('id')->value('contact_id');
        if ($linked && ($contact = CrmContact::find($linked))) {
            return $contact;
        }
        if ($p->registrationId && ($registration = MeetRegistration::find($p->registrationId))) {
            $known = CrmContact::where('user_id', $room->usersId)->where('email', mb_strtolower(trim((string) $registration->email)))->first();
            // already kept when they registered (or booked): their answers are not kept again over newer ones
            $kept = $known && CrmActivity::where('user_id', $room->usersId)
                ->whereIn('ref', array_filter(['reg:'.$registration->id, $room->bookingId ? 'booking:'.$room->bookingId : null]))->exists();

            return $kept ? $known : (Crm::registered($room, $registration) ?? $known);
        }
        if ($p->usersId && ($user = User::find($p->usersId))) {
            $contact = Crm::remember((int) $room->usersId, ['email' => $user->email, 'name' => $p->name ?: $user->name], 'join', $p->joinedAt ?? now());
            if ($contact) {
                $settings = Crm::settings($room);
                Crm::addTags($contact, Crm::tagIds((int) $room->usersId, $settings, Crm::tagName($room)), true, (int) $room->id);
            }

            return $contact;
        }

        return null;
    }

    /** Someone came into a meeting (not back from a reload): a new visit. */
    public static function entered(MeetRoom $room, MeetParticipant $p): void
    {
        $contact = self::contactFor($room, $p);
        if (! $contact) {
            return;
        }
        $at = $p->joinedAt ?? now();
        foreach (CrmActivity::where('participant_id', $p->id)->where('kind', 'joined')->whereNull('ended_at')->get() as $open) {
            self::close($room, $open, $p, $at); // a visit nobody saw end
        }
        $session = $p->sessionId ? MeetSession::find($p->sessionId) : null;
        $start = self::startOf($room, $session);
        self::record($contact, 'joined', $at, [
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
                'again' => $p->sessionId && CrmActivity::where('participant_id', $p->id)->where('kind', 'joined')->where('session_id', $p->sessionId)->exists(),
            ],
            'ref' => 'join:'.$p->id.':'.Crm::stamp($at),
        ]);
    }

    /**
     * When a run of the meeting began, to say how late someone came: the time it was due when it began near it
     * (within 6 hours), else when the run began.
     */
    public static function startOf(MeetRoom $room, ?MeetSession $session): ?Carbon
    {
        $began = $session?->startedAt;
        if ($room->scheduledAt && (! $began || abs($room->scheduledAt->diffInSeconds($began, false)) < 6 * 3600)) {
            return $room->scheduledAt->copy();
        }

        return $began?->copy();
    }

    /** Closes the visits of people no longer in the room (they left, were removed, or the meeting ended). */
    public static function settle(MeetRoom $room): void
    {
        $open = CrmActivity::where('room_id', $room->id)->where('kind', 'joined')->whereNull('ended_at')->get();
        self::closeGone($open, fn () => $room);
    }

    /** The same for every room (meet:prune, every minute): visits whose person is gone are closed. */
    public static function settleAll(): int
    {
        $open = CrmActivity::where('kind', 'joined')->whereNull('ended_at')->orderBy('id')->limit(2000)->get();
        $rooms = [];

        return self::closeGone($open, fn (CrmActivity $visit) => $rooms[(int) $visit->room_id] ??= MeetRoom::find($visit->room_id));
    }

    /**
     * @param  Collection<int, CrmActivity>  $open
     * @param  callable(CrmActivity): ?MeetRoom  $roomOf
     */
    private static function closeGone($open, callable $roomOf): int
    {
        if ($open->isEmpty()) {
            return 0;
        }
        $people = MeetParticipant::whereIn('id', $open->pluck('participant_id')->filter()->unique())->get()->keyBy('id');
        $closed = 0;
        foreach ($open as $visit) {
            $p = $people->get((int) $visit->participant_id);
            $stillIn = $p && $p->status === 'in' && (int) $p->sessionId === (int) $visit->session_id
                && (! $p->joinedAt || $p->joinedAt->lte($visit->at->copy()->addSeconds(5)));
            if ($stillIn) {
                continue;
            }
            $room = $roomOf($visit);
            if ($room && self::close($room, $visit, $p)) {
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * Ends a visit: when the person left (or was last seen, when they went quiet first), how long they stayed, a
     * "left" row, and for a pre-recorded webinar how much of the video they saw.
     */
    public static function close(MeetRoom $room, CrmActivity $visit, ?MeetParticipant $p, ?CarbonInterface $at = null): bool
    {
        $end = $at ? Carbon::instance($at) : ($p?->leftAt ?? $p?->lastSeenAt ?? now())->copy();
        if (! $at && $p?->lastSeenAt && $end->gt($p->lastSeenAt->copy()->addSeconds(self::QUIET_SECONDS))) {
            $end = $p->lastSeenAt->copy();
        }
        if ($end->lt($visit->at)) {
            $end = $visit->at->copy();
        }
        $seconds = (int) $visit->at->diffInSeconds($end);
        if (! CrmActivity::whereKey($visit->id)->whereNull('ended_at')->update(['ended_at' => $end, 'seconds' => $seconds, 'updated_at' => now()])) {
            return false; // closed by another request just now
        }
        $contact = CrmContact::find($visit->contact_id);
        if (! $contact) {
            return false;
        }
        $base = ['room_id' => $visit->room_id, 'session_id' => $visit->session_id, 'participant_id' => $visit->participant_id];
        self::record($contact, 'left', $end, $base + ['seconds' => $seconds, 'data' => ['visit_id' => (int) $visit->id, 'seconds' => $seconds], 'ref' => 'left:'.$visit->id]);
        if ($room->isRecordedWebinar() && $room->scheduledAt && (int) $room->videoSeconds > 0) {
            $length = (int) $room->videoSeconds;
            $from = max(0, min($length, (int) $room->scheduledAt->diffInSeconds($visit->at, false)));
            $to = max(0, min($length, (int) $room->scheduledAt->diffInSeconds($end, false)));
            if ($to > $from) {
                self::record($contact, 'watched', $visit->at, $base + [
                    'seconds' => $to - $from,
                    'data' => ['visit_id' => (int) $visit->id, 'video_seconds' => $length, 'from_s' => $from, 'to_s' => $to, 'percent' => (int) round(($to - $from) * 100 / $length)],
                    'ref' => 'watch:'.$visit->id,
                ]);
            }
        }

        return true;
    }

    /** Someone raised a hand (a meeting's hand, or a webinar's to come up on the stage). */
    public static function hand(MeetRoom $room, MeetParticipant $p): void
    {
        $contact = self::contactFor($room, $p);
        if ($contact) {
            $at = now();
            self::record($contact, 'raised_hand', $at, [
                'room_id' => $room->id, 'session_id' => $p->sessionId, 'participant_id' => $p->id,
                'data' => ['webinar' => $room->isWebinar()],
                'ref' => 'hand:'.$p->id.':'.Crm::stamp($at),
            ]);
        }
    }

    /** A chat message (or a shared file): counted on one row per visit, the text is not kept. */
    public static function chat(MeetMessage $message): void
    {
        $room = MeetRoom::find($message->roomId);
        $p = $message->participantId ? MeetParticipant::find($message->participantId) : null;
        $contact = $room && $p ? self::contactFor($room, $p) : null;
        if (! $contact) {
            return;
        }
        $activity = self::record($contact, 'chat', $message->created_at ?? now(), [
            'room_id' => $room->id, 'session_id' => $p->sessionId, 'participant_id' => $p->id,
            'ref' => 'chat:'.$p->id.':'.((int) $p->sessionId),
        ]);
        if ($activity && ! $activity->wasRecentlyCreated) {
            CrmActivity::whereKey($activity->id)->increment('quantity');
        }
    }

    /** A product's link was clicked, or its code typed. */
    public static function productEvent(ProductEvent $event): void
    {
        $room = $event->room_id ? MeetRoom::find($event->room_id) : null;
        if ($room && ! Crm::settings($room)['on']) {
            return;
        }
        $contact = null;
        $p = $event->participant_id ? MeetParticipant::find($event->participant_id) : null;
        if ($room && $p) {
            $contact = self::contactFor($room, $p);
        }
        if (! $contact && $event->registration_id && ($registration = MeetRegistration::find($event->registration_id))) {
            $contact = $room && (int) $registration->roomId === (int) $room->id
                ? Crm::registered($room, $registration)
                : CrmContact::where('user_id', $event->user_id)->where('email', mb_strtolower((string) $registration->email))->first();
        }
        if (! $contact && $event->email) {
            $contact = CrmContact::where('user_id', $event->user_id)->where('email', mb_strtolower((string) $event->email))->first();
        }
        if (! $contact || (int) $contact->user_id !== (int) $event->user_id) {
            return;
        }
        $product = $event->product;
        $data = ['product_id' => (int) $event->product_id, 'product' => (string) ($product?->name ?? ''), 'source' => (string) $event->source, 'event_id' => (int) $event->id];
        if ($event->kind === 'code') {
            $data['code'] = (string) ($product?->code ?? '');
        }
        self::record($contact, $event->kind === 'code' ? 'typed_code' : 'clicked_product', $event->created_at ?? now(), [
            'room_id' => $event->room_id, 'session_id' => $event->session_id, 'participant_id' => $event->participant_id,
            'data' => $data,
            'ref' => 'pe:'.$event->id,
        ]);
    }

    /** Someone answered a poll or a quiz. */
    public static function pollAnswer(MeetPollVote $vote): void
    {
        $poll = MeetPoll::find($vote->pollId);
        $room = $poll ? MeetRoom::find($poll->roomId) : null;
        $p = MeetParticipant::find($vote->participantId);
        $contact = $room && $p ? self::contactFor($room, $p) : null;
        if (! $contact) {
            return;
        }
        $options = array_values((array) $poll->options);
        $picked = array_values(array_filter(array_map(fn ($i) => $options[(int) $i] ?? null, (array) $vote->choices), fn ($o) => $o !== null));
        self::record($contact, 'poll_answer', $vote->created_at ?? now(), [
            'room_id' => $room->id, 'session_id' => $poll->sessionId ?? $p->sessionId, 'participant_id' => $p->id,
            'data' => [
                'poll_id' => (int) $poll->id,
                'question' => mb_substr((string) $poll->question, 0, 200),
                'quiz' => (bool) $poll->quiz,
                'correct' => $poll->quiz ? (bool) $vote->correct : null,
                'answer' => array_map(fn ($o) => mb_substr(is_array($o) ? (string) ($o['text'] ?? $o['label'] ?? '') : (string) $o, 0, 120), $picked),
            ],
            'ref' => 'vote:'.$vote->id,
        ]);
    }

    /** Someone asked the hosts a question (Q&A). */
    public static function question(MeetQuestion $question): void
    {
        $room = MeetRoom::find($question->roomId);
        $p = $question->participantId ? MeetParticipant::find($question->participantId) : null;
        $contact = $room && $p ? self::contactFor($room, $p) : null;
        if ($contact) {
            self::record($contact, 'question', $question->created_at ?? now(), [
                'room_id' => $room->id, 'session_id' => $question->sessionId ?? $p->sessionId, 'participant_id' => $p->id,
                'data' => ['question_id' => (int) $question->id, 'text' => mb_substr((string) $question->body, 0, 200)],
                'ref' => 'q:'.$question->id,
            ]);
        }
    }

    /** Someone got a certificate of attendance. */
    public static function certificate(Certificate $certificate): void
    {
        $room = $certificate->room_id ? MeetRoom::find($certificate->room_id) : null;
        if (! $room || ! $certificate->email || ! Crm::settings($room)['on']) {
            return;
        }
        $contact = Crm::remember((int) $room->usersId, ['email' => $certificate->email, 'name' => $certificate->name], 'join', $certificate->created_at ?? now());
        if ($contact) {
            self::record($contact, 'certificate', $certificate->created_at ?? now(), [
                'room_id' => $room->id, 'session_id' => $certificate->session_id,
                'data' => ['certificate_id' => (int) $certificate->id, 'code' => (string) $certificate->code, 'minutes' => (int) $certificate->minutes, 'held_on' => (string) $certificate->held_on?->toDateString()],
                'ref' => 'cert:'.$certificate->id,
            ]);
        }
    }
}
