<?php

namespace App\Services\Meet;

use App\Models\MeetPoll;
use App\Models\MeetRoom;
use App\Services\Certificates\Certificates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Setting a meeting or webinar up before it starts, one step after another on its own page (/meetings/{room}):
 * its join form, its e-mails and reminders, its certificates, and then the polls it will launch, or, for a
 * pre-recorded webinar (nobody there to launch polls), its Auto-pilot: products, calls to action, comments and
 * banners at set moments of its video. A new one opens its first step straight away, before anyone can start its
 * Studio: "New meeting" (MeetingsController@instant) and the Schedule form (OwnedRoomsController@store) both
 * go there; the Edit form saves and opens a step, and each step's "Save and next" saves and opens the one after
 * it: a form sends the step to open as "next".
 */
final class MeetSetup
{
    /** @var array<string, array{0: string, 1: string}> each step's tab on the meeting's page: its name and icon */
    public const STEPS = [
        'form' => ['Join form', 'clipboard-list'],
        'emails' => ['E-mails & reminders', 'mail'],
        'certificates' => ['Certificates', 'award'],
        'polls' => ['Polls & Q&A', 'vote'],
        'autopilot' => ['Auto-pilot', 'wand-sparkles'],
    ];

    /** @return list<string> the room's steps, in order */
    public static function steps(MeetRoom $room): array
    {
        return array_values(array_diff(array_keys(self::STEPS), [$room->isRecordedWebinar() ? 'polls' : 'autopilot']));
    }

    /** The step a form asks to open next ("next"), when it is one of the room's. */
    public static function next(Request $request, MeetRoom $room): ?string
    {
        $next = $request->input('next');

        return is_string($next) && in_array($next, self::steps($room), true) ? $next : null;
    }

    /** A room just made: its page at its first step. */
    public static function begin(MeetRoom $room): RedirectResponse
    {
        return self::open($room, self::steps($room)[0]);
    }

    /** The room's page at one of its tabs. */
    public static function open(MeetRoom $room, string $tab): RedirectResponse
    {
        return redirect()->to(route('meetings.show', $room->id).'#'.$tab);
    }

    /** Where a step's save goes: the step the form asked for next, else back to the tab it was saved on. */
    public static function after(Request $request, MeetRoom $room, string $here): RedirectResponse
    {
        return self::open($room, self::next($request, $room) ?? $here);
    }

    /**
     * What each of the room's steps holds now, as the steps bar and the Edit form show it.
     *
     * @param  int  $polls  how many polls are ready to launch (MeetSetup::pollCounts)
     * @return array<string, array{label: string, icon: string, status: string, on: bool}>
     */
    public static function status(MeetRoom $room, int $polls): array
    {
        $form = MeetJoinForms::config($room);
        $questions = count(array_filter($form['fields'], fn (array $field) => ! in_array($field['type'], MeetJoinForms::BLOCK_TYPES, true)));
        $reminders = count(MeetJoinForms::reminders($room)['offsets']);
        $certificates = Certificates::settings($room)['on'];
        $moments = is_array($room->autopilot) ? count($room->autopilot) : 0;
        $status = [
            'form' => [$form['enabled'], $form['enabled'] ? 'On'.($questions ? ' · '.$questions.' '.Str::plural('question', $questions) : '') : 'Off'],
            'emails' => [$room->scheduledAt !== null && $reminders > 0, match (true) {
                $room->scheduledAt === null => 'No date, no reminders',
                $reminders > 0 => $reminders.' '.Str::plural('reminder', $reminders),
                default => 'No reminders',
            }],
            'certificates' => [$certificates, $certificates ? 'On' : 'Off'],
            'polls' => [$polls > 0, $polls > 0 ? $polls.' ready' : 'None yet'],
            'autopilot' => [$moments > 0, $moments > 0 ? $moments.' '.Str::plural('moment', $moments) : 'None yet'],
        ];
        $out = [];
        foreach (self::steps($room) as $key) {
            [$on, $label] = $status[$key];
            $out[$key] = ['label' => self::STEPS[$key][0], 'icon' => self::STEPS[$key][1], 'status' => $label, 'on' => $on];
        }

        return $out;
    }

    /**
     * How many polls each room has ready to launch.
     *
     * @param  list<int>  $roomIds
     * @return array<int, int> room id => polls
     */
    public static function pollCounts(array $roomIds): array
    {
        if ($roomIds === []) {
            return [];
        }

        return MeetPoll::active()->whereIn('roomId', $roomIds)->where('status', 'draft')
            ->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')
            ->map(fn ($n) => (int) $n)->all();
    }
}
