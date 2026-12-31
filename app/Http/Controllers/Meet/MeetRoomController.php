<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Services\Ai\AiConnection;
use App\Services\Cloud\CloudSave;
use App\Services\Crm\GuestPass;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetNotes;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSetup;
use App\Services\Meet\MeetThemes;
use App\Services\Meet\RecordedWebinars;
use App\Services\Meet\WebinarStage;
use App\Services\Teams\TeamContext;
use App\Support\BannedWords;
use App\Support\JoinBrand;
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
 * The page follows the poll's room.engine in place (meet-engine.js): everyone
 * is connected to everyone else, except a webinar's audience, which watches
 * the broadcast. Webinars carry how many the stage holds (webinar.seats).
 *
 * A room with a join form sends guests to it first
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

    public function show(Request $request, string $code, CloudSave $cloud): Response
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
        $setup = $isOwner ? MeetSetup::status($room, MeetSetup::pollCounts([$room->id])[$room->id] ?? 0) : [];

        $config = [
            'code' => $room->code,
            'prettyCode' => $room->prettyCode(),
            'joinUrl' => $room->joinUrl(),
            'title' => $room->title,
            'description' => $room->description,
            'mode' => $room->mode,
            'engine' => 'p2p',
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
                'stage' => route('meet-api.stage'),
                'cast' => route('meet-api.cast'),
                'board' => route('meet-api.board'),
                'fileUpload' => route('meet-api.file-upload'),
                'polls' => route('meet-api.polls'),
                'vote' => route('meet-api.vote'),
                'ask' => route('meet-api.ask'),
                'questions' => route('meet-api.questions'),
                'breakout' => route('meet-api.breakout'),
                'notes' => route('meet-api.notes'),
            ],
            'ticket' => $isOwner ? MeetRooms::ticket($room, (int) $user->id) : null,
            'isAdmin' => $isOwner,
            'isOwner' => $isOwner,
            'signedIn' => $user !== null,
            // someone signed in opening another host's meeting that keeps contacts: joining with it shares their
            // name and e-mail with the host, which the join screen says (App\Services\Crm\GuestPass)
            'guestPass' => $isOwner ? null : GuestPass::forPage($room, $user),
            // their own name, also when they host a team's meeting (team accounts: the signed-in user is then the owner)
            'me' => $user ? ['name' => (string) app(TeamContext::class)->person()?->name, 'headline' => null] : null,
            'brand' => [
                'name' => (string) ($brand['name'] ?? $owner->name),
                'logoUrl' => MediaStorage::assetUrl($brand['logoPath'] ?? null),
            ],
            'themeId' => 1,
            'themes' => $themes,
            'fonts' => MeetThemes::FONTS,
            'settings' => array_merge($room->settingsArray(), ['maxPeople' => MeetRooms::maxPeople($room)]),
            // the owner's banned words (Settings > Chat): every page covers them in the chat, the server does too
            'bannedWords' => BannedWords::forUser($owner),
            'plan' => ['key' => $plan['key'], 'name' => $plan['name'], 'maxMeetingMinutes' => (int) $plan['maxMeetingMinutes']],
            'watermark' => MeetRooms::carriesMark($room),
            // AI notes (meet-notes.js): hosts may turn them on when the owner's plan has the AI features; the
            // languages people speak and what the notes are written in
            'aiNotes' => [
                'allowed' => (bool) $plan['aiClips'],
                'speech' => MeetNotes::SPEECH,
                'writeIn' => MeetNotes::WRITE_IN,
                'perCredit' => MeetNotes::MINUTES_PER_CREDIT,
                'local' => AiConnection::mode($owner) === AiConnection::LOCAL,
            ],
            'segmenter' => [
                'wasm' => 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14/wasm',
                'model' => 'https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite',
            ],
            'faces' => [
                'model' => 'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task',
            ],
            // a webinar: the size of its stage, and when it starts (the audience's "starts soon" screen); a
            // pre-recorded one: the video it plays by itself (meet-watch.js, meet-replay.js)
            'webinar' => $room->isWebinar() ? [
                'seats' => WebinarStage::SEATS,
                'startsAt' => $room->scheduledAt?->getTimestampMs(),
                'recorded' => RecordedWebinars::isRecorded($room) ? RecordedWebinars::forPage($room, $isOwner) : null,
            ] : null,
            'joinBrand' => JoinBrand::for($owner),
            // the Windows app that lets someone control a screen shared here, once its owner allows it (meet-remote.js)
            'remote' => [
                'download' => asset((string) config('meetly.remote.app_file')).'?v='.config('meetly.remote.app_version'),
                'version' => (string) config('meetly.remote.app_version'),
            ],
            'registration' => $registration ? ['token' => $registration->token, 'name' => $registration->name, 'email' => $registration->email] : null,
            'homeUrl' => url('/'),
            'upgradeUrl' => $isOwner ? route('billing.index').'#plans' : null,
            'webinarTimeUrl' => $isOwner ? route('billing.index').'#webinar-time' : null,
            // the owner sees what is set up before starting (its join form, e-mails, certificates and polls, or a
            // pre-recorded webinar's Auto-pilot): [key, label, status, on]. Each opens in a window over the start
            // screen (window: the step alone, &step=…); url: the room's own page, with every step as a tab
            'setup' => $isOwner ? [
                'url' => route('meetings.show', $room->id),
                'window' => MeetSetup::window($room),
                'steps' => array_map(fn (string $key, array $step) => [$key, $step['label'], $step['status'], $step['on']], array_keys($setup), $setup),
                // what the form that just made it said ("Meeting scheduled…", or a live video that wasn't made)
                'notice' => array_filter(['success' => session('success'), 'error' => session('error')]),
            ] : null,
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
                    // Sound effects › Make your own sound (its sounds show on the board as "Made in the Sound editor")
                    'soundEditor' => route('sounds.editor'),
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
                'settingsUrl' => route('streaming.index'),
                'upgradeUrl' => route('billing.index').'#plans',
            ];
            // the account's products, shown on the stage with their links (meet-products.js; paid plans)
            $config['products'] = [
                'list' => route('products.list'),
                'store' => route('products.store'),
                'one' => route('products.index'),
                'page' => route('products.index'),
                'reports' => route('products.reports', ['room' => $room->id, 'range' => 'all']),
                'upgradeUrl' => route('billing.index').'#plans',
            ];
            // the account's presentation decks, shown on the stage as a Studio source (meet-decks.js; every plan)
            $config['decks'] = [
                'list' => route('decks.list'),
                'page' => route('decks.index'),
            ];
            // the live video's comments from Facebook and YouTube (meet-comments.js)
            $config['comments'] = [
                'url' => route('meet.comments', $room->code),
                'window' => route('meet.comments.window', $room->code),
            ];
            // the host's Google Drive or Dropbox, where finished recordings go too (meet-cloud.js)
            $config['cloud'] = $cloud->forRoom($user);
            $config['roomsUrl'] = route($room->isWebinar() ? 'webinars.index' : 'meetings.index');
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
