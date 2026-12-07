<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\LiveKit;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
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
 *   index    upcoming (scheduled) and recent rooms, who is in them now
 *   instant  a standard room named "{first name}'s meeting", straight into it
 *   store    schedule a meeting (title, date/time in Asia/Manila, duration, room type,
 *            lobby, passcode, mute guests on entry, guests may share their screen)
 *   update   the same form for an existing room
 *   destroy  delete (soft: delete_status); its link stops working, its recordings stay
 *
 * Room types: standard (peer-to-peer, at most 10 people, unlimited) or large
 * (LiveKit, up to the plan's max, spends large-room hours), offered only
 * when UsageMeter::canUseLargeRooms(). Suspended accounts cannot create or host.
 */
class MeetingsController extends Controller
{
    public function __construct(private UsageMeter $usage, private LiveKit $liveKit) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $now = now();
        $rooms = MeetRoom::active()->forUser($user->id)
            ->orderByDesc('lastActiveAt')->orderByDesc('id')->limit(200)
            ->get(['id', 'usersId', 'code', 'title', 'description', 'engine', 'passcode', 'settings', 'status', 'lockedAt', 'scheduledAt', 'durationMinutes', 'lastActiveAt', 'created_at']);
        $ids = $rooms->pluck('id')->all();
        $present = $ids ? MeetParticipant::whereIn('roomId', $ids)->present()->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $recordings = $ids ? MeetRecording::active()->whereIn('roomId', $ids)->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];

        $cards = $rooms->map(fn (MeetRoom $r) => $this->card($r, (int) ($present[$r->id] ?? 0), (int) ($recordings[$r->id] ?? 0)));
        $upcoming = $cards->filter(fn ($c) => $c['upcoming'])->sortBy('scheduledTs')->values();
        $recent = $cards->reject(fn ($c) => $c['upcoming'])->sortByDesc(fn ($c) => [$c['live'] > 0 ? 1 : 0, $c['activeTs']])->values()->take(40);

        return view('meet.index', [
            'upcoming' => $upcoming,
            'recent' => $recent,
            'large' => $this->largeRoomOffer($user),
            'plan' => $user->currentPlan(),
            'standardMax' => $this->usage->maxPeople($user, 'p2p'),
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
            'mode' => 'meeting',
            'status' => 'idle',
            'delete_status' => 'active',
        ]);

        return redirect()->route('meetings.index')
            ->with('success', $room->scheduledAt ? 'Meeting scheduled. Copy its link and send it to your guests.' : 'Meeting created. Copy its link and send it to your guests.')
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
        $model->forceFill($fields)->save();

        return redirect()->route('meetings.index')->with('success', 'Meeting saved.');
    }

    public function destroy(Request $request, int $room): RedirectResponse
    {
        $model = MeetRoom::active()->forUser($request->user()->id)->findOrFail($room);
        if ($model->status === 'live' && MeetRooms::presentCount((int) $model->id) > 0) {
            MeetRooms::end($model, 'host');
        }
        $model->forceFill(['delete_status' => 'deleted'])->save();

        return redirect()->route('meetings.index')->with('success', '“'.$model->title.'” deleted. Its link no longer works; its recordings stay under Recordings.');
    }

    // ------------------------------------------------------------------

    /** The room's fields from the form (validation errors go back to the form, with ?edit= kept). */
    private function validated(Request $request, User $user, ?MeetRoom $room = null): array
    {
        $large = $this->largeRoomOffer($user);
        $v = Validator::make($request->all(), [
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'date' => 'nullable|required_with:time|date_format:Y-m-d',
            'time' => 'nullable|required_with:date|date_format:H:i',
            'duration' => 'nullable|integer|min:15|max:720',
            'engine' => ['required', Rule::in(['p2p', 'livekit'])],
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
            'duration.min' => 'A meeting is at least 15 minutes.',
            'duration.max' => 'A meeting is at most 12 hours.',
            'passcode.min' => 'A passcode is 4 to 20 letters or numbers.',
            'passcode.regex' => 'A passcode has only letters and numbers.',
        ]);
        $v->after(function ($validator) use ($request, $large, $room) {
            if ($request->input('engine') === 'livekit' && ! $large['available'] && ! ($room && $room->engine === 'livekit')) {
                $validator->errors()->add('engine', $large['reason'] ?: 'Large rooms are not available on your plan.');
            }
        });
        if ($v->fails()) {
            redirect()->back()->withErrors($v)->withInput()->with('form', $room ? 'edit-'.$room->id : 'new')->throwResponse();
        }

        $title = MeetRooms::clean($request->input('title'), 150) ?: 'Meeting';
        $scheduledAt = null;
        if ($request->filled('date') && $request->filled('time')) {
            $scheduledAt = Carbon::createFromFormat('Y-m-d H:i', $request->input('date').' '.$request->input('time'), 'Asia/Manila')
                ->timezone(config('app.timezone'));
        }
        $current = $room ? $room->settingsArray() : MeetRoom::DEFAULT_SETTINGS;

        return [
            'title' => $title,
            'description' => MeetRooms::clean($request->input('description'), 2000, true) ?: null,
            'engine' => $request->input('engine') === 'livekit' ? 'livekit' : 'p2p',
            'passcode' => $request->filled('passcode') ? (string) $request->input('passcode') : null,
            'scheduledAt' => $scheduledAt,
            'durationMinutes' => $request->filled('duration') ? (int) $request->input('duration') : ($scheduledAt ? 60 : null),
            'settings' => MeetRooms::cleanSettings([
                'lobby' => $request->boolean('lobby'),
                'muteOnEntry' => $request->boolean('muteOnEntry'),
                'guestsScreen' => $request->boolean('guestsScreen'),
            ], $current),
        ];
    }

    /**
     * Whether this user may make large rooms now, and if not why:
     * {available, planAllows, configured, hoursLeft (minutes), max, reason}.
     */
    private function largeRoomOffer(User $user): array
    {
        $planMax = (int) $user->currentPlan()['maxParticipants'];
        $planAllows = $planMax > (int) config('plans.standard_room_max', 10);
        $configured = $this->liveKit->configured();
        $allowed = $this->usage->canUseLargeRooms($user);
        $left = $allowed ? $this->usage->largeRoomMinutesLeft($user) : 0;
        $available = $allowed && $left > 0;
        $reason = null;
        if (! $planAllows) {
            $reason = 'Large rooms (up to 50 or 100 people) come with the Pro and Business plans.';
        } elseif (! $configured) {
            $reason = 'Large rooms are switched off on Meetly right now (the large-room server is not set up). Standard rooms work as usual.';
        } elseif ($left <= 0) {
            $reason = 'You have used all your large-room hours this cycle. Add hours under Billing, or use a standard room (up to '.(int) config('plans.standard_room_max', 10).' people).';
        }

        return [
            'available' => $available,
            'planAllows' => $planAllows,
            'configured' => $configured,
            'hoursLeft' => $left,
            'max' => $planMax,
            'reason' => $reason,
        ];
    }

    /** One room as the page lists it (and as the edit form is filled). */
    private function card(MeetRoom $r, int $live, int $recordings): array
    {
        $settings = $r->settingsArray();
        $local = $r->scheduledAt ? $r->scheduledAt->copy()->timezone('Asia/Manila') : null;
        $ends = $local ? $local->copy()->addMinutes($r->durationMinutes ?: 60) : null;

        return [
            'id' => $r->id,
            'code' => $r->code,
            'prettyCode' => $r->prettyCode(),
            'title' => $r->title,
            'description' => $r->description,
            'engine' => $r->engine,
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
            'lastLabel' => $r->lastActiveAt ? 'Last used '.$r->lastActiveAt->diffForHumans() : 'Created '.$r->created_at?->diffForHumans(),
            'form' => [
                'id' => $r->id,
                'title' => $r->title,
                'description' => (string) $r->description,
                'date' => $local ? $local->format('Y-m-d') : '',
                'time' => $local ? $local->format('H:i') : '',
                'duration' => (string) ($r->durationMinutes ?: 60),
                'engine' => $r->engine,
                'passcode' => (string) $r->passcode,
                'lobby' => (bool) $settings['lobby'],
                'muteOnEntry' => (bool) $settings['muteOnEntry'],
                'guestsScreen' => (bool) $settings['guestsScreen'],
                'action' => route('meetings.update', $r->id),
            ],
        ];
    }
}
