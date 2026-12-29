<?php

namespace App\Http\Controllers\Meet;

use App\Models\MeetMedia;
use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\RecordedWebinars;
use App\Services\Meet\WebinarStage;
use App\Services\Usage\UsageMeter;
use App\Services\Usage\WebinarMinutes;
use App\Support\Currency;
use App\Support\LiveList;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator as RoomValidator;
use Illuminate\View\View;

/**
 * Webinars: up to 10 people on the stage, and an audience that watches them
 * in Meetly (up to 200 people together), chats, reacts and raises hands.
 *
 *   index    upcoming and recent webinars (a page of each, one search, in place), and the webinar time left
 *   store / update / destroy  see OwnedRoomsController; a webinar also has the most people at once
 *            (maxPeople), a planned length in steps of 30 minutes, and "raised hands come up by themselves"
 *
 * A webinar is live (the hosts are on the stage) or, on a paid plan, a
 * pre-recorded video (webinarKind "recorded"): one of the owner's library
 * videos plays by itself at the set time, and its length is the webinar's
 * (RecordedWebinars). Such a webinar needs a date and time, and a video every
 * phone plays (MP4).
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

    /** @var array<int, string> the names of the videos the pre-recorded webinars play, by id */
    private array $videoNames = [];

    public function __construct(private UsageMeter $usage) {}

    public function index(Request $request): View|Response
    {
        $user = $request->user();
        $this->minutesLeft = WebinarMinutes::left($user);
        $pricing = WebinarTime::pricing();
        $used = MeetRoom::active()->forUser($user->id)->where('mode', 'webinar')->where('webinarKind', 'recorded')->whereNotNull('videoMediaId')->pluck('videoMediaId')->all();
        $this->videoNames = $used ? MeetMedia::active()->forUser($user->id)->whereIn('id', $used)->pluck('name', 'id')->all() : [];

        return LiveList::respond($request, view('meet.webinars', $this->cards($user, $request) + [
            'plan' => $user->currentPlan(),
            'people' => min((int) $user->currentPlan()['maxParticipants'], Plans::largestMeeting()),
            'seats' => WebinarStage::SEATS,
            'time' => [
                'left' => $this->minutesLeft,
                'canBuy' => WebinarMinutes::canBuy($user),
                'packMinutes' => WebinarTime::packMinutes(),
                'packPrice' => Currency::amount($pricing),
                'symbol' => Currency::forScript()['symbol'],
                'maxPacks' => $pricing['maxPacks'],
                'maxPeople' => $pricing['maxPeople'],
                'maxLength' => $pricing['maxSessionMinutes'],
                'buyUrl' => route('billing.index'),
            ],
            // a pre-recorded webinar: the videos to pick from, room for a new one, and where to upload it
            'recorded' => [
                'allowed' => $user->isPaying(),
                'videos' => $user->isPaying() ? RecordedWebinars::library($user)->all() : [],
                'used' => $this->usage->storageUsedBytes($user),
                'cap' => $this->usage->storageCapBytes($user),
                'maxSeconds' => $pricing['maxSessionMinutes'] * 60,
                'mimes' => RecordedWebinars::MIMES,
                'storageUrl' => route('billing.index').'#storage',
                'plansUrl' => route('billing.index'),
                'routes' => [
                    'uploadStart' => route('media.upload.start'),
                    'uploadChunk' => route('media.upload.chunk'),
                    'uploadFinish' => route('media.upload.finish'),
                    'uploadAbort' => route('media.upload.abort'),
                ],
                'csrfUrl' => route('meet.csrf'),
            ],
            'suspended' => $user->isSuspended(),
        ]), 'rooms');
    }

    protected function rules(): array
    {
        $pricing = WebinarTime::pricing();
        $longest = Plans::minutesLabel($pricing['maxSessionMinutes']);

        return [[
            'webinarKind' => 'nullable|in:live,recorded',
            'duration' => ['exclude_if:webinarKind,recorded', 'required', 'integer', 'min:'.self::LENGTH_STEP, 'max:'.$pricing['maxSessionMinutes'], 'multiple_of:'.self::LENGTH_STEP],
            'maxPeople' => ['required', 'integer', 'min:'.self::PEOPLE_STEP, 'max:'.$pricing['maxPeople']],
            'autoStage' => 'nullable|boolean',
            'videoMediaId' => 'exclude_unless:webinarKind,recorded|required|integer',
            'videoSeconds' => 'exclude_unless:webinarKind,recorded|required|numeric|min:1|max:'.($pricing['maxSessionMinutes'] * 60),
            // a pre-recorded webinar plays at a set time
            'date' => 'nullable|required_with:time|required_if:webinarKind,recorded|date_format:Y-m-d',
            'time' => 'nullable|required_with:date|required_if:webinarKind,recorded|date_format:H:i',
        ], [
            'webinarKind.in' => 'Pick Live or Pre-recorded video.',
            'duration.required' => 'Pick how long it will run.',
            'duration.min' => 'A webinar is planned for at least '.self::LENGTH_STEP.' minutes.',
            'duration.max' => 'A webinar can run up to '.$longest.'.',
            'duration.multiple_of' => 'Pick the length in steps of '.self::LENGTH_STEP.' minutes.',
            'maxPeople.required' => 'Pick how many people may come in.',
            'maxPeople.min' => 'A webinar holds '.self::PEOPLE_STEP.' to '.$pricing['maxPeople'].' people.',
            'maxPeople.max' => 'A webinar holds '.self::PEOPLE_STEP.' to '.$pricing['maxPeople'].' people.',
            'videoMediaId.required' => 'Pick the video the webinar plays, or upload one.',
            'videoMediaId.integer' => 'Pick the video the webinar plays, or upload one.',
            'videoSeconds.required' => 'LemonJuice could not read how long that video is. Pick it again.',
            'videoSeconds.numeric' => 'LemonJuice could not read how long that video is. Pick it again.',
            'videoSeconds.min' => 'LemonJuice could not read how long that video is. Pick it again.',
            'videoSeconds.max' => 'A webinar can run up to '.$longest.': pick a shorter video.',
            'date.required_if' => 'A pre-recorded webinar plays at a set time: pick its date and time.',
            'time.required_if' => 'A pre-recorded webinar plays at a set time: pick its date and time.',
        ]];
    }

    /** A pre-recorded webinar: a paid plan, one of the owner's own videos, and a time to come (unless it stays as it was). */
    protected function checks(Request $request, RoomValidator $v, ?MeetRoom $room): void
    {
        if ($request->input('webinarKind') !== 'recorded') {
            return;
        }
        $v->after(function (RoomValidator $v) use ($request, $room) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $user = $request->user();
            if (! $user->isPaying()) {
                $v->errors()->add('webinarKind', 'Pre-recorded webinars come with the Starter plan and up. Upgrade under Billing to schedule one.');

                return;
            }
            $video = RecordedWebinars::videoFor((int) $user->id, (int) $request->input('videoMediaId'));
            if (! $video) {
                $v->errors()->add('videoMediaId', 'Pick one of your own videos (an MP4 file, so it plays on every phone).');

                return;
            }
            $seconds = $this->videoSeconds($request, $video);
            if ($seconds > WebinarTime::pricing()['maxSessionMinutes'] * 60) {
                $v->errors()->add('videoSeconds', 'A webinar can run up to '.Plans::minutesLabel(WebinarTime::pricing()['maxSessionMinutes']).': pick a shorter video.');

                return;
            }
            $startsAt = Carbon::createFromFormat('Y-m-d H:i', $request->input('date').' '.$request->input('time'), 'Asia/Manila');
            $same = $room && $room->isRecordedWebinar() && $room->scheduledAt?->eq($startsAt)
                && (int) $room->videoMediaId === (int) $video->id && (int) $room->videoSeconds === $seconds;
            if ($same) {
                return;
            }
            if ($room && RecordedWebinars::isRecorded($room) && RecordedWebinars::state($room) === 'live') {
                $v->errors()->add('date', 'This webinar is playing now: change its video or time once it ends.');

                return;
            }
            if ($startsAt->lt(now()->subMinute())) {
                $v->errors()->add('date', 'That time has passed: pick when the video should play.');
            }
        });
    }

    protected function kind(Request $request, array $settings): array
    {
        $settings = array_merge($settings, [
            'autoStage' => $request->boolean('autoStage'),
            'maxPeople' => (int) $request->input('maxPeople'),
        ]);
        if ($request->input('webinarKind') !== 'recorded') {
            return ['mode' => 'webinar', 'settings' => $settings, 'webinarKind' => 'live', 'videoMediaId' => null, 'videoSeconds' => null];
        }
        $video = RecordedWebinars::videoFor((int) $request->user()->id, (int) $request->input('videoMediaId'));
        $seconds = $this->videoSeconds($request, $video);

        // nobody hosts it: nobody to let people in from a waiting room, or to bring them up to talk
        return [
            'mode' => 'webinar',
            'settings' => array_merge($settings, ['lobby' => false, 'autoStage' => false]),
            'webinarKind' => 'recorded',
            'videoMediaId' => $video?->id,
            'videoSeconds' => $seconds,
            'durationMinutes' => max(1, (int) ceil($seconds / 60)),
        ];
    }

    protected function extra(MeetRoom $room): array
    {
        $settings = $room->settingsArray();
        $pricing = WebinarTime::pricing();
        $people = min($pricing['maxPeople'], max(self::PEOPLE_STEP, (int) $settings['maxPeople']));
        $recorded = $room->isRecordedWebinar();
        $length = min($pricing['maxSessionMinutes'], max(self::LENGTH_STEP, (int) round(($room->durationMinutes ?: 60) / self::LENGTH_STEP) * self::LENGTH_STEP));
        $needs = $recorded ? (int) ceil((int) $room->videoSeconds / 60) : $length;
        $videoName = $recorded && $room->videoMediaId ? ($this->videoNames[$room->videoMediaId] ?? null) : null;

        return [
            'card' => [
                'maxPeople' => $people,
                // minutes of webinar time this one still needs, if the whole audience stays to the end
                'short' => MeetRooms::wantsAudience($room) ? max(0, $needs - $this->minutesLeft) : 0,
                'recorded' => $recorded,
                'videoName' => $videoName,
                // its video was deleted after all (or the account's): it can't play until another is picked
                'videoMissing' => $recorded && $videoName === null,
            ],
            'form' => [
                'duration' => $length,
                'maxPeople' => $people,
                'autoStage' => (bool) $settings['autoStage'],
                'webinarKind' => $recorded ? 'recorded' : 'live',
                'videoMediaId' => $recorded ? $room->videoMediaId : null,
                'videoSeconds' => $recorded ? (int) $room->videoSeconds : null,
                'videoName' => $videoName,
            ],
        ];
    }

    /** The video's length in whole seconds: the library's, when it knows it; what the page read otherwise. */
    private function videoSeconds(Request $request, ?MeetMedia $video): int
    {
        $known = $video?->durationSeconds();

        return (int) ceil($known && $known > 0 ? $known : (float) $request->input('videoSeconds'));
    }
}
