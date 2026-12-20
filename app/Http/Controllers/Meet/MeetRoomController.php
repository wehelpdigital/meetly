<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetThemes;
use App\Services\Meet\WebinarStage;
use App\Support\Credits;
use App\Support\JoinBrand;
use App\Support\PaidFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The meeting room and the way in (port of DS AXIS's MeetRoomController):
 *
 *   join  /join            type a code or paste a link (abc-defg-hjk, with or without dashes)
 *   show  /m/{code}        the room: no login needed. Its script (resources/views/meet/room.blade.php,
 *                          public/meet-app/js/meet-*.js) reads window.MEET, built here.
 *   csrf  /meet/csrf       a fresh CSRF token for a long meeting (and keeps the host's session awake)
 *
 * The room's owner, signed in, also gets a ticket that makes them the host,
 * and the library's upload and recording addresses, since the host's
 * browser records the meeting. The room's looks come from the owner's brand.
 *
 * engine is where the room runs right now; the page follows the poll's
 * room.engine in place (meet-engine.js). While LiveKit is switched on, a meeting
 * that may use credits carries its client's address (livekit.clientUrl, loaded
 * when the room grows past 10); webinars carry how many the stage holds (webinar.seats).
 *
 * Paid plans: a room with a join form sends guests to it first
 * (MeetRegistrationController) unless they come back with their personal
 * link (?r=) or this browser already filled it in (cookie); the page then
 * carries registration {token, name, email} so the join is tied to it. The
 * join screen wears the host's brand (joinBrand, App\Support\JoinBrand).
 */
class MeetRoomController extends Controller
{
    public function join(Request $request): View|RedirectResponse
    {
        $typed = $request->query('code');
        $error = null;
        if (is_string($typed) && trim($typed) !== '') {
            $code = MeetRooms::normalizeCode($typed);
            $room = $code ? MeetRoom::active()->where('code', $code)->first() : null;
            if ($room) {
                return redirect()->route('room', $room->code);
            }
            $error = $code
                ? 'We couldn’t find a meeting with that code. Check it with the host — the link may have changed.'
                : 'That doesn’t look like a meeting code. Codes look like abc-defg-hjk.';
        }

        return view('meet.join', ['typed' => is_string($typed) ? $typed : '', 'error' => $error]);
    }

    public function show(Request $request, string $code): Response
    {
        $normal = MeetRooms::normalizeCode($code);
        $room = $normal ? MeetRoom::active()->where('code', $normal)->first() : null;
        if (! $room) {
            return response()->view('meet.missing', ['reason' => 'missing'], 404);
        }
        if ($normal !== $code) {
            return redirect()->route('room', $room->code);
        }
        $owner = MeetRooms::owner($room);
        if (! $owner || $owner->isSuspended()) {
            return response()->view('meet.missing', ['reason' => 'suspended'], 403);
        }

        $user = $request->user();
        $isOwner = $user !== null && (int) $user->id === (int) $room->usersId;

        // a personal link (?r=, a join form's or a booking's) or this browser's earlier registration; with the join
        // form on, nobody comes in without one: fill it in first
        $registration = $isOwner ? null : MeetRegistrationController::remembered($request, $room);
        if (! $isOwner && ! $registration && MeetJoinForms::active($room)) {
            return redirect()->route('room.register', $room->code);
        }

        $plan = $owner->currentPlan();
        $brand = $owner->brandSettings();
        $themes = MeetThemes::forOwner($owner);
        $liveKit = MeetRooms::growsWithCredits(false) && ! $room->isWebinar();

        $config = [
            'code' => $room->code,
            'prettyCode' => $room->prettyCode(),
            'joinUrl' => $room->joinUrl(),
            'title' => $room->title,
            'description' => $room->description,
            'mode' => $room->mode,
            'engine' => $room->isLarge() && $liveKit ? 'livekit' : 'p2p',
            'hasPasscode' => ! $isOwner && $room->passcode !== null && $room->passcode !== '',
            'api' => [
                'join' => route('meet-api.join'),
                'poll' => route('meet-api.poll'),
                'signal' => route('meet-api.signal'),
                'chat' => route('meet-api.chat'),
                'scene' => route('meet-api.scene'),
                'host' => route('meet-api.host'),
                'profile' => route('meet-api.profile'),
                'leave' => route('meet-api.leave'),
                'ice' => route('meet-api.ice'),
                'livekitToken' => route('meet-api.livekit-token'),
                'stage' => route('meet-api.stage'),
                'cast' => route('meet-api.cast'),
                'board' => route('meet-api.board'),
                'fileUpload' => route('meet-api.file-upload'),
            ],
            'ticket' => $isOwner ? MeetRooms::ticket($room, (int) $user->id) : null,
            'isAdmin' => $isOwner,
            'isOwner' => $isOwner,
            'signedIn' => $user !== null,
            'me' => $user ? ['name' => (string) $user->name, 'headline' => null] : null,
            'brand' => [
                'name' => (string) ($brand['name'] ?? $owner->name),
                'logoUrl' => MediaStorage::assetUrl($brand['logoPath'] ?? null),
            ],
            'themeId' => 1,
            'themes' => $themes,
            'fonts' => MeetThemes::FONTS,
            'settings' => array_merge($room->settingsArray(), ['maxPeople' => MeetRooms::maxPeople($room)]),
            'plan' => ['key' => $plan['key'], 'name' => $plan['name'], 'maxMeetingMinutes' => (int) $plan['maxMeetingMinutes']],
            'watermark' => (bool) $plan['watermark'],
            'segmenter' => [
                'wasm' => 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14/wasm',
                'model' => 'https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite',
            ],
            'faces' => [
                'model' => 'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task',
            ],
            'freePeople' => MeetRooms::freePeople(),
            // a webinar: the size of its stage, and when it starts (the audience's "starts soon" screen)
            'webinar' => $room->isWebinar() ? [
                'seats' => WebinarStage::SEATS,
                'startsAt' => $room->scheduledAt?->getTimestampMs(),
                'viewersPerCredit' => Credits::pricing()['viewersPerCredit'],
            ] : null,
            'livekit' => $liveKit && ($room->isLarge() || $room->settingsArray()['useCredits']) ? [
                'clientUrl' => MediaStorage::versioned('meet-app/vendor/livekit-client.umd.js'),
                'configured' => true,
                'maxTiles' => 16,
            ] : null,
            'joinBrand' => JoinBrand::for($owner),
            'registration' => $registration ? ['token' => $registration->token, 'name' => $registration->name, 'email' => $registration->email] : null,
            'homeUrl' => url('/'),
            'upgradeUrl' => $isOwner ? route('billing.index').'#plans' : null,
            'creditsUrl' => $isOwner ? route('billing.index').'#credits' : null,
        ];

        if ($isOwner) {
            $config['roomId'] = $room->id;
            $config['csrfUrl'] = route('meet.csrf');
            $config['studio'] = [
                'routes' => [
                    'uploadStart' => route('media.upload.start'),
                    'uploadChunk' => route('media.upload.chunk'),
                    'uploadFinish' => route('media.upload.finish'),
                    'uploadAbort' => route('media.upload.abort'),
                    'library' => route('meet.library'),
                    // the account's scene templates (GET/POST here, PUT/DELETE at /{id})
                    'templates' => route('meet.templates.index'),
                    // the account's Studio presets (GET/POST here, DELETE at /{id})
                    'presets' => route('meet.presets.index'),
                    // presentations: a Google Slides link → a PDF in the library (meet-slides.js)
                    'slidesGoogle' => route('meet.slides.google'),
                ],
                'mediabunnyUrl' => asset('studio-app/vendor/mediabunny.min.js'),
                'aacEncoderUrl' => asset('studio-app/vendor/mediabunny-aac-encoder.min.js'),
            ];
            $config['rec'] = [
                'begin' => route('meet-rec.begin'),
                'update' => route('meet-rec.update'),
                'mediaLink' => route('meet.media-link'),
                'recordingsUrl' => route('recordings.index'),
            ];
            $config['live'] = [
                'url' => route('meet.live.setup'),
                'allowed' => PaidFeatures::allows($owner, 'liveStream'),
                'planName' => PaidFeatures::planName(),
                'settingsUrl' => route('streaming.index'),
            ];
            $config['roomsUrl'] = route('meetings.index');
        }

        $response = response()->view('meet.room', ['config' => $config, 'room' => $room, 'fontsUrl' => MeetThemes::fontsUrl(), 'goodbye' => JoinBrand::goodbye($owner)]);
        if ($registration) {
            $response->withCookie(cookie(MeetRegistrationController::cookieName($room), $registration->token, MeetRegistrationController::COOKIE_DAYS * 24 * 60));
        }

        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'same-origin')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** A fresh CSRF token (the room page asks now and then: uploads after a long meeting still pass). */
    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store, private');
    }
}
