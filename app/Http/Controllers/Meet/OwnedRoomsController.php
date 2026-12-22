<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Bookings\BookingMaker;
use App\Services\Meet\MeetRepeats;
use App\Services\Meet\MeetRooms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as RoomValidator;

/**
 * What the Meetings page and the Webinars page share: the owner's rooms (each
 * a link that can be used again and again) as cards, upcoming and recent, and
 * one form to make or change one. Each page lists and changes only its own
 * kind (MODES); what a room may hold is decided when people join (MeetRooms).
 *
 *   store    make one (title, agenda, date/time in Asia/Manila, duration, how it repeats (MeetRepeats), passcode,
 *            waiting room, mute guests on entry, guests may share their screen, and the page's own fields)
 *   update   the same form for an existing one
 *   destroy  delete (soft: delete_status); its link stops working, its recordings stay
 *
 * Suspended accounts cannot create or host.
 */
abstract class OwnedRoomsController extends Controller
{
    /** @var list<string> the kinds of room this page is for */
    protected const MODES = [];

    /** The page's route names: {AREA}.index, .store, .update, .destroy. */
    protected const AREA = '';

    /** What one is called: "Meeting". */
    protected const NOUN = '';

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $noun = mb_strtolower(static::NOUN);
        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold, so you can’t create '.$noun.'s right now.');
        }
        $room = MeetRoom::create($this->validated($request) + [
            'usersId' => $user->id,
            'code' => MeetRoom::newCode(),
            'engine' => 'p2p',
            'status' => 'idle',
            'delete_status' => 'active',
        ]);

        return redirect()->route(static::AREA.'.index')
            ->with('success', static::NOUN.($room->scheduledAt ? ' scheduled' : ' created').'. Copy its link and send it to your guests.')
            ->with('created', $room->code);
    }

    public function update(Request $request, int $room): RedirectResponse
    {
        $model = $this->own($request, $room);
        if ($request->user()->isSuspended()) {
            return back()->with('error', 'Your account is on hold, so you can’t change '.mb_strtolower(static::NOUN).'s right now.');
        }
        $fields = $this->validated($request, $model);
        if ($model->bookingId) {
            // A booked meeting keeps the time it was booked for: moving it means cancelling and booking again.
            unset($fields['scheduledAt'], $fields['durationMinutes']);
        }
        $model->forceFill($fields)->save();

        return redirect()->route(static::AREA.'.index')->with('success', static::NOUN.' saved.');
    }

    public function destroy(Request $request, int $room): RedirectResponse
    {
        $model = $this->own($request, $room);
        $booking = $model->bookingId ? Booking::find($model->bookingId) : null;
        if ($booking && app(BookingMaker::class)->cancel($booking, 'host')) {
            return redirect()->route(static::AREA.'.index')->with('success', 'Booking with '.$booking->name.' cancelled. We e-mailed them, and the time is free again.');
        }
        if ($model->status === 'live' && MeetRooms::presentCount((int) $model->id) > 0) {
            MeetRooms::end($model, 'host');
        }
        $model->forceFill(['delete_status' => 'deleted'])->save();

        return redirect()->route(static::AREA.'.index')->with('success', '“'.$model->title.'” deleted. Its link no longer works; its recordings stay under Recordings.');
    }

    // ------------------------------------------------------------------

    /**
     * The page's own fields: their rules and messages (they win over the shared ones).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    abstract protected function rules(): array;

    /**
     * The room's mode and settings from the page's own fields.
     *
     * @param  array<string, mixed>  $settings  the settings so far
     * @return array{mode: string, settings: array<string, mixed>, durationMinutes?: int}
     */
    abstract protected function kind(Request $request, array $settings): array;

    /**
     * The page's own checks of the whole form, once the rules passed ($v->after(...)). None by default.
     */
    protected function checks(Request $request, RoomValidator $v, ?MeetRoom $room): void {}

    /**
     * What the page's cards and form show on top of the shared fields.
     *
     * @return array{card: array<string, mixed>, form: array<string, mixed>}
     */
    abstract protected function extra(MeetRoom $room): array;

    /** @return array{upcoming: Collection, recent: Collection} the owner's rooms of this kind, as cards */
    protected function cards(User $user): array
    {
        $rooms = MeetRoom::active()->forUser($user->id)->whereIn('mode', static::MODES)
            ->orderByDesc('lastActiveAt')->orderByDesc('id')->limit(200)
            ->get(['id', 'usersId', 'code', 'title', 'description', 'mode', 'engine', 'passcode', 'settings', 'joinForm', 'bookingId', 'status', 'lockedAt', 'scheduledAt', 'durationMinutes', 'repeatRule', 'lastActiveAt', 'created_at', 'webinarKind', 'videoMediaId', 'videoSeconds']);
        $ids = $rooms->pluck('id')->all();
        $present = $ids ? MeetParticipant::whereIn('roomId', $ids)->present()->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $recordings = $ids ? MeetRecording::active()->whereIn('roomId', $ids)->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $cards = $rooms->toBase()->map(fn (MeetRoom $r) => $this->card($r, (int) ($present[$r->id] ?? 0), (int) ($recordings[$r->id] ?? 0)));

        return [
            'upcoming' => $cards->filter(fn ($c) => $c['upcoming'])->sortBy('scheduledTs')->values(),
            'recent' => $cards->reject(fn ($c) => $c['upcoming'])->sortByDesc(fn ($c) => [$c['live'] > 0 ? 1 : 0, $c['activeTs']])->values()->take(40),
        ];
    }

    private function own(Request $request, int $id): MeetRoom
    {
        return MeetRoom::active()->forUser($request->user()->id)->whereIn('mode', static::MODES)->findOrFail($id);
    }

    /**
     * The room's fields from the form. Validation errors go back to the form, which opens again as it was.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?MeetRoom $room = null): array
    {
        $noun = mb_strtolower(static::NOUN);
        [$rules, $messages] = $this->rules();
        $v = Validator::make($request->all(), $rules + [
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'date' => 'nullable|required_with:time|date_format:Y-m-d',
            'time' => 'nullable|required_with:date|date_format:H:i',
            'passcode' => ['nullable', 'string', 'min:4', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'lobby' => 'nullable|boolean',
            'muteOnEntry' => 'nullable|boolean',
            'guestsScreen' => 'nullable|boolean',
            'repeat' => 'nullable|array',
            'repeat.freq' => ['nullable', Rule::in(array_merge(['none'], array_keys(MeetRepeats::FREQS)))],
            'repeat.days' => 'exclude_unless:repeat.freq,weekly,biweekly|nullable|array|max:7',
            'repeat.days.*' => 'integer|between:0,6',
            'repeat.monthly' => 'nullable|in:date,weekday',
            'repeat.ends' => 'nullable|in:'.implode(',', MeetRepeats::ENDS),
            'repeat.count' => 'exclude_unless:repeat.ends,count|exclude_if:repeat.freq,none|required|integer|min:2|max:'.MeetRepeats::MAX_COUNT,
            'repeat.until' => 'exclude_unless:repeat.ends,until|exclude_if:repeat.freq,none|required|date_format:Y-m-d',
        ], $messages + [
            'title.required' => 'Give the '.$noun.' a name.',
            'title.max' => 'The name can be 150 characters at most.',
            'date.date_format' => 'Pick the date from the calendar.',
            'time.date_format' => 'Pick a time like 09:30.',
            'date.required_with' => 'Pick a date for the time you chose (or clear both for a '.$noun.' with no date).',
            'time.required_with' => 'Pick a time for that date (or clear both for a '.$noun.' with no date).',
            'passcode.min' => 'A passcode is 4 to 20 letters or numbers.',
            'passcode.regex' => 'A passcode has only letters and numbers.',
            'repeat.freq.in' => 'Pick how often it repeats.',
            'repeat.count.required' => 'Say how many times it happens.',
            'repeat.count.min' => 'A repeating '.$noun.' happens at least 2 times.',
            'repeat.count.max' => 'A '.$noun.' can repeat up to '.MeetRepeats::MAX_COUNT.' times. Pick “Never” to keep it going.',
            'repeat.until.required' => 'Pick the last date it happens.',
            'repeat.until.date_format' => 'Pick the last date from the calendar.',
        ]);
        $v->after(fn (RoomValidator $v) => $this->checkRepeat($request, $v, $room));
        $this->checks($request, $v, $room);
        $this->orBack($v, $room);

        $scheduledAt = $request->filled('date') && $request->filled('time')
            ? Carbon::createFromFormat('Y-m-d H:i', $request->input('date').' '.$request->input('time'), 'Asia/Manila')->timezone(config('app.timezone'))
            : null;
        $settings = MeetRooms::cleanSettings([
            'lobby' => $request->boolean('lobby'),
            'muteOnEntry' => $request->boolean('muteOnEntry'),
            'guestsScreen' => $request->boolean('guestsScreen'),
        ], $room ? $room->settingsArray() : []);

        // the page's own fields come first: they may decide the length too (a pre-recorded webinar's video)
        return $this->kind($request, $settings) + [
            'title' => MeetRooms::clean($request->input('title'), 150) ?: static::NOUN,
            'description' => MeetRooms::clean($request->input('description'), 2000, true) ?: null,
            'passcode' => $request->filled('passcode') ? (string) $request->input('passcode') : null,
            'scheduledAt' => $scheduledAt,
            'durationMinutes' => $request->filled('duration') ? (int) $request->input('duration') : ($scheduledAt ? 60 : null),
            'repeatRule' => $scheduledAt && ! $room?->bookingId ? MeetRepeats::fromForm((array) $request->input('repeat', []), $scheduledAt, $room?->repeatRule) : null,
        ];
    }

    /** A repeating one needs its first date, and that date has to be one of the days it repeats on. */
    private function checkRepeat(Request $request, RoomValidator $v, ?MeetRoom $room): void
    {
        $freq = (string) $request->input('repeat.freq', 'none');
        if ($freq === 'none' || $freq === '' || $v->errors()->isNotEmpty() || $room?->bookingId) {
            return;
        }
        $noun = mb_strtolower(static::NOUN);
        if (! $request->filled('date') || ! $request->filled('time')) {
            $v->errors()->add('repeat.freq', 'A repeating '.$noun.' needs the date and time of the first one.');

            return;
        }
        $first = Carbon::createFromFormat('Y-m-d H:i', $request->input('date').' '.$request->input('time'), 'Asia/Manila');
        $day = MeetRepeats::DAYS[$first->dayOfWeek];
        if ($freq === 'weekdays' && ! $first->isWeekday()) {
            $v->errors()->add('repeat.freq', 'The first date is a '.$day.': pick a weekday, or “Every week” to repeat on weekends.');
        }
        if (in_array($freq, ['weekly', 'biweekly'], true)) {
            $days = array_map('intval', (array) $request->input('repeat.days', []));
            if ($days === []) {
                $v->errors()->add('repeat.days', 'Pick the days it repeats on.');
            } elseif (! in_array($first->dayOfWeek, $days, true)) {
                $v->errors()->add('repeat.days', 'The first date is a '.$day.': tick '.$day.' too, or pick another date.');
            }
        }
        if ($request->input('repeat.ends') === 'until' && $request->input('repeat.until') < $request->input('date')) {
            $v->errors()->add('repeat.until', 'The last date can’t be before the first one.');
        }
    }

    private function orBack(RoomValidator $v, ?MeetRoom $room): void
    {
        if ($v->fails()) {
            redirect()->back()->withErrors($v)->withInput()->with('form', $room ? 'edit-'.$room->id : 'new')->throwResponse();
        }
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
        $repeat = MeetRepeats::repeats($r) ? MeetRepeats::rule($r) : null;
        $ends = $local ? $local->copy()->addMinutes($r->durationMinutes ?: 60) : null;
        $extra = $this->extra($r);

        return $extra['card'] + [
            'id' => $r->id,
            'code' => $r->code,
            'prettyCode' => $r->prettyCode(),
            'title' => $r->title,
            'mode' => (string) ($r->mode ?: 'meeting'),
            'live' => $live,
            'recordings' => $recordings,
            'joinUrl' => $r->joinUrl(),
            'upcoming' => $ends !== null && $ends->isFuture(),
            'scheduledTs' => $local ? $local->getTimestamp() : 0,
            'activeTs' => ($r->lastActiveAt ?? $r->created_at)?->getTimestamp() ?? 0,
            'whenLabel' => $local ? $local->format('D, M j · g:i A').($r->durationMinutes ? ' – '.$ends->format('g:i A') : '') : null,
            'monthLabel' => $local ? ($local->isToday() ? 'Today' : $local->format('M')) : null,
            'dayNumber' => $local ? $local->format('j') : null,
            'hasPasscode' => $r->passcode !== null && $r->passcode !== '',
            'lobby' => (bool) $settings['lobby'],
            'joinForm' => (bool) (((array) $r->joinForm)['enabled'] ?? false),
            'booked' => $r->bookingId !== null,
            'repeatLabel' => $repeat ? MeetRepeats::label($repeat) : null,
            'repeatShort' => $repeat ? MeetRepeats::SHORT[$repeat['freq']] : null,
            'manageUrl' => route('meetings.show', $r->id),
            'deleteUrl' => route(static::AREA.'.destroy', $r->id),
            'lastLabel' => $r->lastActiveAt ? 'Last used '.$r->lastActiveAt->diffForHumans() : 'Created '.$r->created_at?->diffForHumans(),
            'form' => $extra['form'] + [
                'id' => $r->id,
                'title' => $r->title,
                'description' => (string) $r->description,
                'date' => $local ? $local->format('Y-m-d') : '',
                'time' => $local ? $local->format('H:i') : '',
                'duration' => (int) ($r->durationMinutes ?: 60),
                'passcode' => (string) $r->passcode,
                'lobby' => (bool) $settings['lobby'],
                'muteOnEntry' => (bool) $settings['muteOnEntry'],
                'guestsScreen' => (bool) $settings['guestsScreen'],
                'booked' => $r->bookingId !== null,
                'repeat' => MeetRepeats::formFields($r),
                'action' => route(static::AREA.'.update', $r->id),
            ],
        ];
    }
}
