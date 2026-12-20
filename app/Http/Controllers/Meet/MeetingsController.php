<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Bookings\BookingMaker;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
use App\Support\Credits;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Meetings: the owner's rooms (each a link that can be used again and again)
 * and how they are made (port of DS AXIS's Meet > Meetings, as a Meetly page):
 *
 *   index    upcoming (scheduled) and recent rooms, who is in them now, the credit balance
 *   instant  a meeting named "{first name}'s meeting", straight into it
 *   store    schedule a meeting (title, date/time in Asia/Manila, duration, mode meeting | webinar
 *            | talk, "let more than 10 people in" with its size and planned length, raised
 *            hands up by themselves (webinars), lobby, passcode, mute guests on entry, guests may share their screen)
 *   update   the same form for an existing room
 *   destroy  delete (soft: delete_status); its link stops working, its recordings stay
 *
 * There is no engine to choose any more: every room starts peer-to-peer and
 * a webinar's audience watches its broadcast (WebinarCast). A meeting holds 10
 * people; only while LiveKit is switched on can it be made bigger (up to 100).
 * Webinars and credits come with a paid plan. A webinar that lets more than 10
 * people in (useCredits) needs its size (11–200) and planned length (30–480
 * minutes, step 30, kept as durationMinutes), and saving it needs a credit
 * balance at least as big as the estimate (Credits::estimate) — the "estimate
 * gate"; otherwise the form offers to buy the difference. At runtime only
 * real use is charged. Suspended accounts cannot create or host.
 */
class MeetingsController extends Controller
{
    /** The planned length of a room that lets more than 10 people in: 30 to 480 minutes, in steps of 30. */
    public const LENGTH_STEP = 30;

    public function __construct(private UsageMeter $usage) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $now = now();
        $rooms = MeetRoom::active()->forUser($user->id)
            ->orderByDesc('lastActiveAt')->orderByDesc('id')->limit(200)
            ->get(['id', 'usersId', 'code', 'title', 'description', 'mode', 'engine', 'passcode', 'settings', 'joinForm', 'bookingId', 'status', 'lockedAt', 'scheduledAt', 'durationMinutes', 'lastActiveAt', 'created_at']);
        $ids = $rooms->pluck('id')->all();
        $present = $ids ? MeetParticipant::whereIn('roomId', $ids)->present()->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $recordings = $ids ? MeetRecording::active()->whereIn('roomId', $ids)->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];

        $cards = $rooms->map(fn (MeetRoom $r) => $this->card($r, (int) ($present[$r->id] ?? 0), (int) ($recordings[$r->id] ?? 0)));
        $upcoming = $cards->filter(fn ($c) => $c['upcoming'])->sortBy('scheduledTs')->values();
        $recent = $cards->reject(fn ($c) => $c['upcoming'])->sortByDesc(fn ($c) => [$c['live'] > 0 ? 1 : 0, $c['activeTs']])->values()->take(40);

        return view('meet.index', [
            'upcoming' => $upcoming,
            'recent' => $recent,
            'credits' => $this->creditOffer($user),
            'plan' => $user->currentPlan(),
            'standardMax' => min((int) $user->currentPlan()['maxParticipants'], MeetRooms::freePeople()),
            'today' => $now->format('Y-m-d'),
            'suspended' => $user->isSuspended(),
        ]);
    }

    public function instant(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold, so you can’t host meetings right now.');
        }
        $room = MeetRoom::create([
            'usersId' => $user->id,
            'code' => MeetRoom::newCode(),
            'title' => mb_substr($user->firstName().'’s meeting', 0, 150),
            'mode' => 'meeting',
            'engine' => 'p2p',
            'settings' => MeetRooms::cleanSettings([]),
            'status' => 'idle',
            'delete_status' => 'active',
        ]);

        return redirect()->route('room', $room->code);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold, so you can’t create meetings right now.');
        }
        $fields = $this->validated($request, $user);
        $room = MeetRoom::create($fields + [
            'usersId' => $user->id,
            'code' => MeetRoom::newCode(),
            'engine' => 'p2p',
            'status' => 'idle',
            'delete_status' => 'active',
        ]);
        $what = $room->isWebinar() ? 'Webinar' : 'Meeting';

        return redirect()->route('meetings.index')
            ->with('success', $room->scheduledAt ? $what.' scheduled. Copy its link and send it to your guests.' : $what.' created. Copy its link and send it to your guests.')
            ->with('created', $room->code);
    }

    public function update(Request $request, int $room): RedirectResponse
    {
        $user = $request->user();
        $model = MeetRoom::active()->forUser($user->id)->findOrFail($room);
        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold, so you can’t change meetings right now.');
        }
        $fields = $this->validated($request, $user, $model);
        if ($model->bookingId) {
            // A booked meeting keeps the time it was booked for: moving it means cancelling and booking again.
            unset($fields['scheduledAt'], $fields['durationMinutes']);
        }
        $model->forceFill($fields)->save();

        return redirect()->route('meetings.index')->with('success', ($model->isWebinar() ? 'Webinar' : 'Meeting').' saved.');
    }

    public function destroy(Request $request, int $room): RedirectResponse
    {
        $model = MeetRoom::active()->forUser($request->user()->id)->findOrFail($room);
        $booking = $model->bookingId ? Booking::find($model->bookingId) : null;
        if ($booking && app(BookingMaker::class)->cancel($booking, 'host')) {
            return redirect()->route('meetings.index')->with('success', 'Booking with '.$booking->name.' cancelled. We e-mailed them, and the time is free again.');
        }
        if ($model->status === 'live' && MeetRooms::presentCount((int) $model->id) > 0) {
            MeetRooms::end($model, 'host');
        }
        $model->forceFill(['delete_status' => 'deleted'])->save();

        return redirect()->route('meetings.index')->with('success', '“'.$model->title.'” deleted. Its link no longer works; its recordings stay under Recordings.');
    }

    // ------------------------------------------------------------------

    /**
     * The room's fields from the form (validation errors go back to the form,
     * with ?edit= kept, and "buy N more credits" when the estimate gate said no).
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, User $user, ?MeetRoom $room = null): array
    {
        $offer = $this->creditOffer($user);
        $pricing = Credits::pricing();
        $useCredits = $request->boolean('useCredits');
        $webinar = $request->input('mode', $room->mode ?? 'meeting') === 'webinar';
        $largest = MeetRooms::largest($webinar);
        $short = 0;
        $v = Validator::make($request->all(), [
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'date' => 'nullable|required_with:time|date_format:Y-m-d',
            'time' => 'nullable|required_with:date|date_format:H:i',
            'duration' => $useCredits
                ? ['required', 'integer', 'min:'.self::LENGTH_STEP, 'max:'.$pricing['maxSessionMinutes'], 'multiple_of:'.self::LENGTH_STEP]
                : 'nullable|integer|min:15|max:720',
            'mode' => ['nullable', Rule::in(array_keys(MeetRoom::MODES))],
            'useCredits' => 'nullable|boolean',
            'maxPeople' => $useCredits ? ['required', 'integer', 'min:'.(MeetRooms::freePeople() + 1), 'max:'.$largest] : 'nullable|integer',
            'autoStage' => 'nullable|boolean',
            'passcode' => ['nullable', 'string', 'min:4', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'lobby' => 'nullable|boolean',
            'muteOnEntry' => 'nullable|boolean',
            'guestsScreen' => 'nullable|boolean',
        ], [
            'title.required' => 'Give the meeting a name.',
            'title.max' => 'The name can be 150 characters at most.',
            'date.date_format' => 'Pick the date from the calendar.',
            'time.date_format' => 'Pick a time like 09:30.',
            'date.required_with' => 'Pick a date for the time you chose (or clear both for a meeting with no date).',
            'time.required_with' => 'Pick a time for that date (or clear both for a meeting with no date).',
            'duration.required' => 'Pick how long it will run.',
            'duration.min' => $useCredits ? 'A room for more than '.MeetRooms::freePeople().' people is planned for at least 30 minutes.' : 'A meeting is at least 15 minutes.',
            'duration.max' => $useCredits ? 'A room for more than '.MeetRooms::freePeople().' people can run up to '.Plans::minutesLabel((int) $pricing['maxSessionMinutes']).'.' : 'A meeting is at most 12 hours.',
            'duration.multiple_of' => 'Pick the length in steps of 30 minutes.',
            'maxPeople.required' => 'Pick how many people may come in.',
            'maxPeople.min' => 'With credits a '.($webinar ? 'webinar' : 'meeting').' holds '.(MeetRooms::freePeople() + 1).' to '.$largest.' people.',
            'maxPeople.max' => 'With credits a '.($webinar ? 'webinar' : 'meeting').' holds '.(MeetRooms::freePeople() + 1).' to '.$largest.' people.',
            'passcode.min' => 'A passcode is 4 to 20 letters or numbers.',
            'passcode.regex' => 'A passcode has only letters and numbers.',
        ]);
        $v->after(function ($validator) use ($request, $offer, $room, $useCredits, $webinar, &$short) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($request->input('mode') === 'webinar' && ! $offer['webinars'] && ! ($room && $room->isWebinar())) {
                $validator->errors()->add('mode', 'Webinars come with the '.Plans::get('starter')['name'].' plan.');
            }
            if (! $useCredits) {
                return;
            }
            if (! $offer[$webinar ? 'availableWebinar' : 'available']) {
                $validator->errors()->add('useCredits', $offer['reason'] ?: 'Rooms of more than '.MeetRooms::freePeople().' people are not available on your plan.');

                return;
            }
            $estimate = Credits::estimate((int) $request->input('maxPeople'), (int) $request->input('duration'), $webinar);
            if ($offer['balance'] < $estimate) {
                $short = $this->toBuy($estimate, $offer['balance']);
                $validator->errors()->add('useCredits', 'This could use up to '.Credits::label($estimate).' ('.(int) $request->input('maxPeople').' people for '.Plans::minutesLabel((int) $request->input('duration')).') and you have '.Credits::label($offer['balance']).'. Buy '.number_format($short).' more '.($short === 1 ? 'credit' : 'credits').' to save it — you only pay for what is really used.');
            }
        });
        if ($v->fails()) {
            $back = redirect()->back()->withErrors($v)->withInput()->with('form', $room ? 'edit-'.$room->id : 'new');
            if ($short > 0) {
                $back->with('buyCredits', $short);
            }
            $back->throwResponse();
        }

        $title = MeetRooms::clean($request->input('title'), 150) ?: 'Meeting';
        $scheduledAt = null;
        if ($request->filled('date') && $request->filled('time')) {
            $scheduledAt = Carbon::createFromFormat('Y-m-d H:i', $request->input('date').' '.$request->input('time'), 'Asia/Manila')
                ->timezone(config('app.timezone'));
        }
        $current = $room ? $room->settingsArray() : MeetRoom::DEFAULT_SETTINGS;
        $mode = in_array($request->input('mode'), array_keys(MeetRoom::MODES), true) ? $request->input('mode') : ($room->mode ?? 'meeting');
        $settings = MeetRooms::cleanSettings([
            'lobby' => $request->boolean('lobby'),
            'muteOnEntry' => $request->boolean('muteOnEntry'),
            'guestsScreen' => $request->boolean('guestsScreen'),
            'autoStage' => $mode === 'webinar' && $request->boolean('autoStage'),
        ], $current);
        $settings['useCredits'] = $useCredits;
        $settings['maxPeople'] = $useCredits ? (int) $request->input('maxPeople') : MeetRoom::DEFAULT_SETTINGS['maxPeople'];

        return [
            'title' => $title,
            'description' => MeetRooms::clean($request->input('description'), 2000, true) ?: null,
            'mode' => $mode,
            'passcode' => $request->filled('passcode') ? (string) $request->input('passcode') : null,
            'scheduledAt' => $scheduledAt,
            'durationMinutes' => $request->filled('duration') ? (int) $request->input('duration') : ($scheduledAt ? 60 : null),
            'settings' => $settings,
        ];
    }

    /** Credits to buy so the balance covers $estimate: at least the smallest purchase, at most the largest. */
    private function toBuy(int $estimate, float $balance): int
    {
        $pricing = Credits::pricing();

        return (int) min($pricing['max'], max($pricing['min'], (int) ceil($estimate - $balance)));
    }

    /**
     * What this user may do with webinars and credits, for the page and the form:
     * {webinars (a paid plan), bigMeetings (a meeting can hold more than 10: only while LiveKit is on),
     *  available (this user's meetings can: bigMeetings, a paid plan, credits on sale), availableWebinar (the
     *  same for webinars, which need no LiveKit), balance (credits), balanceLabel, reason (why not), pricing
     *  (for the live estimate), buyUrl, upgradeUrl, buyCredits (credits to buy after a refused save)}.
     *
     * @return array<string, mixed>
     */
    private function creditOffer(User $user): array
    {
        $pricing = Credits::pricing();
        $paying = $user->isPaying();
        $bigMeetings = MeetRooms::growsWithCredits(false);
        $balance = $paying ? $this->usage->creditsLeft($user) : 0.0;
        $reason = null;
        if (! $paying) {
            $reason = 'Webinars, for up to '.$pricing['maxWebinarPeople'].' people, come with the '.Plans::get('starter')['name'].' plan.';
        } elseif (! $pricing['enabled']) {
            $reason = 'Credits are switched off on Meetly right now. Rooms of up to '.MeetRooms::freePeople().' people work as usual.';
        } elseif (! $bigMeetings) {
            $reason = 'A meeting holds up to '.MeetRooms::freePeople().' people. For more, make it a webinar: up to '.$pricing['maxWebinarPeople'].' people can join.';
        }

        return [
            'webinars' => $paying,
            'available' => $paying && $bigMeetings && $pricing['enabled'],
            'bigMeetings' => $bigMeetings,
            'availableWebinar' => $paying && $pricing['enabled'],
            'balance' => $balance,
            'balanceLabel' => Credits::label($balance),
            'reason' => $reason,
            'pricing' => Credits::forCalculator(),
            'buyUrl' => route('billing.index'),
            'upgradeUrl' => route('billing.index').'#plans',
            'buyCredits' => (int) session('buyCredits', 0),
            'starterName' => Plans::get('starter')['name'],
        ];
    }

    /**
     * One room as the page lists it (and as the edit form is filled).
     *
     * @return array<string, mixed>
     */
    private function card(MeetRoom $r, int $live, int $recordings): array
    {
        $settings = $r->settingsArray();
        $local = $r->scheduledAt ? $r->scheduledAt->copy()->timezone('Asia/Manila') : null;
        $ends = $local ? $local->copy()->addMinutes($r->durationMinutes ?: 60) : null;
        $useCredits = MeetRooms::usesCredits($r);
        $wanted = $settings['useCredits'] ? min(MeetRooms::largest($r->isWebinar()), max(MeetRooms::freePeople() + 1, (int) $settings['maxPeople'])) : 30;
        $length = (int) ($r->durationMinutes ?: 60);
        $plannedLength = min((int) Credits::pricing()['maxSessionMinutes'], max(self::LENGTH_STEP, (int) (round($length / self::LENGTH_STEP) * self::LENGTH_STEP)));

        return [
            'id' => $r->id,
            'code' => $r->code,
            'prettyCode' => $r->prettyCode(),
            'title' => $r->title,
            'description' => $r->description,
            'mode' => (string) ($r->mode ?: 'meeting'),
            'modeLabel' => MeetRoom::MODES[$r->mode] ?? 'Meeting',
            'useCredits' => $useCredits,
            'maxPeople' => $useCredits ? $wanted : null,
            'outgrown' => $settings['useCredits'] && ! $useCredits, // saved as a big meeting, which are off now
            'live' => $live,
            'recordings' => $recordings,
            'joinUrl' => $r->joinUrl(),
            'upcoming' => $ends !== null && $ends->isFuture(),
            'scheduledTs' => $local ? $local->getTimestamp() : 0,
            'activeTs' => ($r->lastActiveAt ?? $r->created_at)?->getTimestamp() ?? 0,
            'whenLabel' => $local ? $local->format('D, M j · g:i A').($r->durationMinutes ? ' – '.$ends->format('g:i A') : '') : null,
            'dayLabel' => $local ? ($local->isToday() ? 'Today' : ($local->isTomorrow() ? 'Tomorrow' : $local->format('D, M j'))) : null,
            'timeLabel' => $local ? $local->format('g:i A') : null,
            'monthLabel' => $local ? ($local->isToday() ? 'Today' : $local->format('M')) : null,
            'dayNumber' => $local ? $local->format('j') : null,
            'hasPasscode' => $r->passcode !== null && $r->passcode !== '',
            'lobby' => (bool) $settings['lobby'],
            'joinForm' => (bool) (((array) $r->joinForm)['enabled'] ?? false),
            'booked' => $r->bookingId !== null,
            'manageUrl' => route('meetings.show', $r->id),
            'lastLabel' => $r->lastActiveAt ? 'Last used '.$r->lastActiveAt->diffForHumans() : 'Created '.$r->created_at?->diffForHumans(),
            'form' => [
                'id' => $r->id,
                'title' => $r->title,
                'description' => (string) $r->description,
                'date' => $local ? $local->format('Y-m-d') : '',
                'time' => $local ? $local->format('H:i') : '',
                'duration' => (string) $length,
                'mode' => (string) ($r->mode ?: 'meeting'),
                'useCredits' => $useCredits,
                'maxPeople' => $wanted,
                'length' => $plannedLength,
                'autoStage' => (bool) $settings['autoStage'],
                'passcode' => (string) $r->passcode,
                'lobby' => (bool) $settings['lobby'],
                'muteOnEntry' => (bool) $settings['muteOnEntry'],
                'guestsScreen' => (bool) $settings['guestsScreen'],
                'booked' => $r->bookingId !== null,
                'action' => route('meetings.update', $r->id),
            ],
        ];
    }
}
