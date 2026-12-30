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
use App\Services\Meet\MeetSetup;
use App\Services\Streaming\LivesAhead;
use App\Services\Streaming\LiveStreams;
use App\Support\LiveList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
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
 *
 * A new one opens its start screen (camera, name), where its owner sets it up before it starts (its join form,
 * e-mails, certificates, polls, or a pre-recorded webinar's Auto-pilot: MeetSetup), each step in a window; the
 * step the form picked ("next") opens there at once. An edit goes back to the list, or opens the step it picked
 * on its own page.
 *   destroy  delete (soft: delete_status); its link stops working, its recordings stay
 *
 * A dated one can have its live video made ahead on the owner's Facebook Pages and YouTube channels
 * (LivesAhead, paid plans): kept in step with its time and name when it is saved, removed when it is deleted.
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

    /** The most rooms a page sorts into its two lists (the last used first): older ones are found by searching. */
    private const MOST_LISTED = 1000;

    private const UPCOMING_PER_PAGE = 8;

    private const RECENT_PER_PAGE = 10;

    /** What guests may do, switched in the form's "More guest controls" (MeetRoom::DEFAULT_SETTINGS). */
    private const GUEST_CONTROLS = ['guestsUnmute', 'guestsCamera', 'guestsHand', 'guestsReact', 'guestsRename', 'guestsPrivate', 'guestsControl'];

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

        // its start screen, with the step the form picked open in a window
        $to = MeetSetup::begin($room, MeetSetup::next($request, $room))
            ->with('success', static::NOUN.($room->scheduledAt ? ' scheduled' : ' created').'. Set it up here before it starts, then copy its link and send it to your guests.');

        return $this->livesAhead($request, $room, $to);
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

        $next = MeetSetup::next($request, $model);
        $to = $next ? MeetSetup::open($model, $next) : redirect()->route(static::AREA.'.index');

        return $this->livesAhead($request, $model, $to->with('success', static::NOUN.' saved.'));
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
        app(LivesAhead::class)->remove($model);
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

    /**
     * The owner's rooms of this kind as cards: those with a time still ahead (soonest first) and the others (live
     * ones first, then the last used), each a page of its own (?upcoming=2, ?recent=3), both narrowed by the search
     * (?q: every word in the name, the agenda or the code). Cards are made only for the rooms shown.
     *
     * @return array{upcoming: LengthAwarePaginator<int, array<string, mixed>>, recent: LengthAwarePaginator<int, array<string, mixed>>, search: string, hasRooms: bool}
     */
    protected function cards(User $user, Request $request): array
    {
        $search = LiveList::search($request);
        $mine = MeetRoom::active()->forUser($user->id)->whereIn('mode', static::MODES);
        $found = (clone $mine)->tap(fn (Builder $q) => LiveList::whereWords($q, $search, ['title', 'description', 'code']))
            ->orderByDesc('lastActiveAt')->orderByDesc('id')->limit(self::MOST_LISTED)
            ->get(['id', 'scheduledAt', 'durationMinutes', 'lastActiveAt', 'created_at']);
        $ids = $found->pluck('id')->all();
        $present = $ids ? MeetParticipant::whereIn('roomId', $ids)->present()->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        [$ahead, $others] = $found->toBase()->partition(fn (MeetRoom $r) => self::isAhead($r));
        $upcoming = LiveList::page($ahead->sortBy(fn (MeetRoom $r) => $r->scheduledAt->getTimestamp())->values(), self::UPCOMING_PER_PAGE, 'upcoming', $request);
        $recent = LiveList::page($others->sortByDesc(fn (MeetRoom $r) => [isset($present[$r->id]) ? 1 : 0, ($r->lastActiveAt ?? $r->created_at)?->getTimestamp() ?? 0])->values(), self::RECENT_PER_PAGE, 'recent', $request);

        $shown = array_merge($upcoming->getCollection()->pluck('id')->all(), $recent->getCollection()->pluck('id')->all());
        $rooms = $shown ? MeetRoom::whereIn('id', $shown)->get(['id', 'usersId', 'code', 'title', 'description', 'mode', 'engine', 'passcode', 'settings', 'joinForm', 'reminders', 'certificates', 'bookingId', 'status', 'lockedAt', 'scheduledAt', 'durationMinutes', 'repeatRule', 'lastActiveAt', 'created_at', 'webinarKind', 'videoMediaId', 'videoSeconds', 'autopilot'])->keyBy('id') : collect();
        $recordings = $shown ? MeetRecording::active()->whereIn('roomId', $shown)->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $lives = LivesAhead::chosen($shown);
        $polls = MeetSetup::pollCounts($shown);
        $card = fn (MeetRoom $r) => array_replace_recursive(
            $this->card($rooms[$r->id], (int) ($present[$r->id] ?? 0), (int) ($recordings[$r->id] ?? 0), (int) ($polls[$r->id] ?? 0)),
            ['form' => $lives[$r->id] ?? ['lives' => [], 'livePrivacy' => 'public']],
        );
        $upcoming->setCollection($upcoming->getCollection()->map($card));
        $recent->setCollection($recent->getCollection()->map($card));

        return [
            'upcoming' => $upcoming,
            'recent' => $recent,
            'search' => $search,
            'hasRooms' => $search === '' ? $found->isNotEmpty() : $mine->exists(),
        ];
    }

    /** Whether the room has a time that hasn't ended yet (it is listed under Upcoming). */
    private static function isAhead(MeetRoom $r): bool
    {
        return $r->scheduledAt !== null && $r->scheduledAt->copy()->addMinutes($r->durationMinutes ?: 60)->isFuture();
    }

    /**
     * The room's live videos made ahead, as the form chose them (only when the form showed that part).
     */
    private function livesAhead(Request $request, MeetRoom $room, RedirectResponse $to): RedirectResponse
    {
        if (! $request->boolean('livesForm')) {
            return $to;
        }
        $chosen = array_values(array_unique(array_filter(array_map('intval', array_filter((array) $request->input('lives', []), 'is_scalar')))));
        $problems = app(LivesAhead::class)->sync($room->refresh(), $request->user(), array_slice($chosen, 0, LiveStreams::MAX_TARGETS), (string) $request->input('livePrivacy', 'public'));

        return $problems ? $to->with('error', implode(' ', $problems)) : $to;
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
            'guestsUnmute' => 'nullable|boolean',
            'guestsCamera' => 'nullable|boolean',
            'guestsHand' => 'nullable|boolean',
            'guestsReact' => 'nullable|boolean',
            'guestsRename' => 'nullable|boolean',
            'guestsPrivate' => 'nullable|boolean',
            'guestsControl' => 'nullable|boolean',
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
        ] + $this->guestControls($request), $room ? $room->settingsArray() : []);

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

    /**
     * The form's "More guest controls" (each sends 0 or 1): what guests may do. One the form did not send keeps
     * what the room has (a new room: on).
     *
     * @return array<string, bool>
     */
    private function guestControls(Request $request): array
    {
        $out = [];
        foreach (self::GUEST_CONTROLS as $key) {
            if ($request->has($key)) {
                $out[$key] = $request->boolean($key);
            }
        }

        return $out;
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
    private function card(MeetRoom $r, int $live, int $recordings, int $polls): array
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
                'guestsUnmute' => (bool) $settings['guestsUnmute'],
                'guestsCamera' => (bool) $settings['guestsCamera'],
                'guestsHand' => (bool) $settings['guestsHand'],
                'guestsReact' => (bool) $settings['guestsReact'],
                'guestsRename' => (bool) $settings['guestsRename'],
                'guestsPrivate' => (bool) $settings['guestsPrivate'],
                'guestsControl' => (bool) $settings['guestsControl'],
                'booked' => $r->bookingId !== null,
                'repeat' => MeetRepeats::formFields($r),
                // what its join form, e-mails, certificates and polls hold now: the form's "Set up" steps
                'setup' => MeetSetup::status($r, $polls),
                'action' => route(static::AREA.'.update', $r->id),
            ],
        ];
    }
}
