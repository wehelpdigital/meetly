<?php

namespace App\Http\Controllers\Meet;

use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSetup;
use App\Services\Usage\UsageMeter;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Meetings: everyone in them talks and shows their camera, so a meeting holds
 * what the owner's plan says (1-on-1 on Free, up to 10 people on Starter).
 * A talk is the same thing laid out for a podcast or an interview. Anything
 * bigger is a webinar, on its own page (WebinarsController).
 *
 *   index    upcoming (scheduled) and recent meetings, and who is in them now
 *   instant  a meeting named "{first name}'s meeting", opened at its set-up (MeetSetup), with Start right there
 *   store / update / destroy  see OwnedRoomsController
 */
class MeetingsController extends OwnedRoomsController
{
    protected const MODES = ['meeting', 'talk'];

    protected const AREA = 'meetings';

    protected const NOUN = 'Meeting';

    public function index(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();
        $plan = $user->currentPlan();

        return view('meet.index', $this->cards($user) + [
            'plan' => $plan,
            'people' => min((int) $plan['maxParticipants'], Plans::largestMeeting()),
            'minutes' => $usage->meetingMinutes($user),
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

        // set up before it starts (its Start button is right there for a quick call)
        return MeetSetup::begin($room)->with('success', 'Your meeting is ready. Set it up before it starts, or press Start to begin now.');
    }

    protected function rules(): array
    {
        return [[
            'duration' => 'nullable|integer|min:15|max:720',
            'mode' => ['nullable', Rule::in(self::MODES)],
        ], [
            'duration.min' => 'A meeting is at least 15 minutes.',
            'duration.max' => 'A meeting is at most 12 hours.',
            'mode.in' => 'Make webinars on the Webinars page.',
        ]];
    }

    protected function kind(Request $request, array $settings): array
    {
        return ['mode' => (string) ($request->input('mode') ?: 'meeting'), 'settings' => $settings];
    }

    protected function extra(MeetRoom $room): array
    {
        return ['card' => [], 'form' => ['mode' => (string) ($room->mode ?: 'meeting')]];
    }
}
