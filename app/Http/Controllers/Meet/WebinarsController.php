<?php

namespace App\Http\Controllers\Meet;

use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\WebinarStage;
use App\Services\Usage\WebinarMinutes;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Webinars: up to 10 people on the stage, and an audience that watches them
 * in Meetly (up to 200 people together), chats, reacts and raises hands.
 *
 *   index    upcoming and recent webinars, and the webinar time left
 *   store / update / destroy  see OwnedRoomsController; a webinar also has the most people at once
 *            (maxPeople), a planned length in steps of 30 minutes, and "raised hands come up by themselves"
 *
 * Webinar time is spent only while an audience bigger than the plan watches
 * (MeetMeter). A webinar can be planned without enough of it: the page says
 * how much more it needs, since it may be bought any time before it starts.
 */
class WebinarsController extends OwnedRoomsController
{
    protected const MODES = ['webinar'];

    protected const AREA = 'webinars';

    protected const NOUN = 'Webinar';

    /** The planned length and the number of people go in these steps. */
    private const LENGTH_STEP = 30;

    private const PEOPLE_STEP = 10;

    private int $minutesLeft = 0;

    public function index(Request $request): View
    {
        $user = $request->user();
        $this->minutesLeft = WebinarMinutes::left($user);
        $pricing = WebinarTime::pricing();

        return view('meet.webinars', $this->cards($user) + [
            'plan' => $user->currentPlan(),
            'people' => min((int) $user->currentPlan()['maxParticipants'], Plans::largestMeeting()),
            'seats' => WebinarStage::SEATS,
            'time' => [
                'left' => $this->minutesLeft,
                'canBuy' => WebinarMinutes::canBuy($user),
                'packMinutes' => WebinarTime::packMinutes(),
                'packPrice' => $pricing['price'],
                'maxPacks' => $pricing['maxPacks'],
                'maxPeople' => $pricing['maxPeople'],
                'maxLength' => $pricing['maxSessionMinutes'],
                'buyUrl' => route('billing.index'),
            ],
            'suspended' => $user->isSuspended(),
        ]);
    }

    protected function rules(): array
    {
        $pricing = WebinarTime::pricing();

        return [[
            'duration' => ['required', 'integer', 'min:'.self::LENGTH_STEP, 'max:'.$pricing['maxSessionMinutes'], 'multiple_of:'.self::LENGTH_STEP],
            'maxPeople' => ['required', 'integer', 'min:'.self::PEOPLE_STEP, 'max:'.$pricing['maxPeople']],
            'autoStage' => 'nullable|boolean',
        ], [
            'duration.required' => 'Pick how long it will run.',
            'duration.min' => 'A webinar is planned for at least '.self::LENGTH_STEP.' minutes.',
            'duration.max' => 'A webinar can run up to '.Plans::minutesLabel($pricing['maxSessionMinutes']).'.',
            'duration.multiple_of' => 'Pick the length in steps of '.self::LENGTH_STEP.' minutes.',
            'maxPeople.required' => 'Pick how many people may come in.',
            'maxPeople.min' => 'A webinar holds '.self::PEOPLE_STEP.' to '.$pricing['maxPeople'].' people.',
            'maxPeople.max' => 'A webinar holds '.self::PEOPLE_STEP.' to '.$pricing['maxPeople'].' people.',
        ]];
    }

    protected function kind(Request $request, array $settings): array
    {
        return ['mode' => 'webinar', 'settings' => array_merge($settings, [
            'autoStage' => $request->boolean('autoStage'),
            'maxPeople' => (int) $request->input('maxPeople'),
        ])];
    }

    protected function extra(MeetRoom $room): array
    {
        $settings = $room->settingsArray();
        $pricing = WebinarTime::pricing();
        $people = min($pricing['maxPeople'], max(self::PEOPLE_STEP, (int) $settings['maxPeople']));
        $length = min($pricing['maxSessionMinutes'], max(self::LENGTH_STEP, (int) round(($room->durationMinutes ?: 60) / self::LENGTH_STEP) * self::LENGTH_STEP));

        return [
            'card' => [
                'maxPeople' => $people,
                // minutes of webinar time this one still needs, if the whole audience stays to the end
                'short' => MeetRooms::wantsAudience($room) ? max(0, $length - $this->minutesLeft) : 0,
            ],
            'form' => ['duration' => $length, 'maxPeople' => $people, 'autoStage' => (bool) $settings['autoStage']],
        ];
    }
}
