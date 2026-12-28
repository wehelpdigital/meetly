<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Mail\MeetRegisteredMail;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Services\Crm\Crm;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRepeats;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetWebhooks;
use App\Support\JoinBrand;
use App\Support\MeetTime;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Illuminate\Support\defer;

/**
 * A meeting's join form (MeetJoinForms), no login:
 *
 *   show   GET  /m/{code}/register          the form, in the host's brand
 *   store  POST /m/{code}/register          keeps the answers (one registration per e-mail; filling it in again
 *                                            updates it), remembers this browser (cookie), then: straight into the
 *                                            room when the meeting has no date, is live or starts within 15 minutes;
 *                                            otherwise the host's thank-you link, or our "You're registered" page
 *   done   GET  /m/{code}/r/{token}          "You're registered": when (in their time zone), their personal link,
 *                                            add to calendar
 *   ics    GET  /m/{code}/r/{token}/ics      the meeting as a calendar file
 *
 * On another website, in a frame (the host's "Embed on your website"):
 *
 *   embed        GET  /embed/m/{code}            the join form, or straight to the room (/m/{code}?embed=1)
 *   embedStore   POST /embed/m/{code}/register   the same as store, without this site's session or cookies (a frame on
 *                                                another site gets none): mistakes show on the form at once, then the
 *                                                room with the personal link (?r=), or "You're registered"
 *
 * A scheduled meeting's registrant gets a confirmation e-mail (sent after the
 * response) and, when the host set them, reminders (meet:reminders). The
 * meeting's webhook gets registration.created.
 */
class MeetRegistrationController extends Controller
{
    public const COOKIE_DAYS = 60;

    public function show(Request $request, string $code): Response
    {
        [$room, $missing] = $this->room($code);
        if (! $room) {
            return $missing;
        }
        if (! MeetJoinForms::active($room)) {
            return redirect()->route('room', $room->code);
        }
        $registration = $this->remembered($request, $room);
        if ($registration && MeetJoinForms::goesStraightIn($room)) {
            return redirect()->route('room', ['code' => $room->code, 'r' => $registration->token]);
        }

        return response()->view('meet.register', $this->pageData($room) + [
            'form' => MeetJoinForms::config($room),
            'already' => $registration,
        ]);
    }

    public function store(Request $request, string $code): Response
    {
        [$room, $missing] = $this->room($code);
        if (! $room) {
            return $missing;
        }
        if (! MeetJoinForms::active($room)) {
            return redirect()->route('room', $room->code);
        }
        // a bot filled in the hidden field: say nothing, keep nothing
        if (filled($request->input('website'))) {
            return redirect()->route('room.register', $room->code);
        }

        $form = MeetJoinForms::config($room);
        [$messages, $attributes] = MeetJoinForms::messages($form);
        $data = Validator::make($request->all(), MeetJoinForms::rules($form), $messages, $attributes)->validate();
        [$registration, $isNew] = $this->keep($request, $room, $form, $data);

        $cookie = cookie(self::cookieName($room), $registration->token, self::COOKIE_DAYS * 24 * 60);
        if (MeetJoinForms::goesStraightIn($room)) {
            return redirect()->route('room', ['code' => $room->code, 'r' => $registration->token])->withCookie($cookie);
        }
        if ($form['redirectUrl']) {
            return redirect()->away($form['redirectUrl'])->withCookie($cookie);
        }

        return redirect()->route('room.registered', ['code' => $room->code, 'token' => $registration->token])
            ->with('success', $isNew ? 'You’re registered.' : 'Your details are updated.')
            ->withCookie($cookie);
    }

    public function embed(Request $request, string $code): Response
    {
        [$room, $missing] = $this->room($code);
        if (! $room) {
            return $missing;
        }
        if (! MeetJoinForms::active($room)) {
            return redirect()->route('room', ['code' => $room->code, 'embed' => 1]);
        }

        return response()->view('meet.register', $this->pageData($room) + ['form' => MeetJoinForms::config($room), 'already' => null, 'embed' => true])
            ->header('Cache-Control', 'no-store, private');
    }

    public function embedStore(Request $request, string $code): Response
    {
        [$room, $missing] = $this->room($code);
        if (! $room) {
            return $missing;
        }
        if (! MeetJoinForms::active($room) || filled($request->input('website'))) {
            return redirect()->route('room.embed', $room->code);
        }

        $form = MeetJoinForms::config($room);
        [$messages, $attributes] = MeetJoinForms::messages($form);
        $validator = Validator::make($request->all(), MeetJoinForms::rules($form), $messages, $attributes);
        if ($validator->fails()) {
            // no session to carry them to the next page: the form again, with its mistakes and what they typed
            $request->session()->flashInput($request->except(['_token', 'website']));

            return response()->view('meet.register', $this->pageData($room) + [
                'form' => $form, 'already' => null, 'embed' => true,
                'errors' => (new ViewErrorBag)->put('default', $validator->errors()),
            ], 422)->header('Cache-Control', 'no-store, private');
        }
        [$registration] = $this->keep($request, $room, $form, $validator->validated());

        return MeetJoinForms::goesStraightIn($room)
            ? redirect()->route('room', ['code' => $room->code, 'r' => $registration->token, 'embed' => 1])
            : redirect()->route('room.registered', ['code' => $room->code, 'token' => $registration->token, 'embed' => 1]);
    }

    /**
     * Keeps a filled-in join form: one registration per e-mail (filling it in again updates it); a new one
     * goes to the webhook and, for a scheduled meeting, gets its confirmation e-mail.
     *
     * @param  array<string, mixed>  $form
     * @param  array<string, mixed>  $data
     * @return array{0: MeetRegistration, 1: bool} the registration, and whether it is new
     */
    private function keep(Request $request, MeetRoom $room, array $form, array $data): array
    {
        $email = mb_strtolower(trim($data['email']));
        $fields = [
            'name' => MeetRooms::clean($data['name'], 80),
            'phone' => $form['phone'] === 'off' ? null : (MeetRooms::clean($data['phone'] ?? '', 40) ?: null),
            'answers' => MeetJoinForms::answers($form, (array) $request->input('answers', [])),
            'timezone' => MeetTime::validZone($data['tz'] ?? null),
            'ip' => $request->ip(),
            'userAgent' => mb_substr((string) $request->userAgent(), 0, 255),
        ];
        $registration = MeetRegistration::where('roomId', $room->id)->where('email', $email)->whereNull('cancelledAt')->first();
        $isNew = $registration === null;
        if ($registration) {
            $registration->forceFill($fields)->save();
        } else {
            $registration = MeetRegistration::create($fields + [
                'roomId' => $room->id,
                'token' => MeetRegistration::newToken(),
                'email' => $email,
                'source' => 'form',
            ]);
            MeetWebhooks::registered($room, $registration);
            if ($room->scheduledAt) {
                $this->confirm($room, $registration);
            }
        }
        Crm::later(fn () => Crm::registered($room, $registration)); // the host's contacts (merged by e-mail)

        return [$registration, $isNew];
    }

    public function done(Request $request, string $code, string $token): Response
    {
        [$room, $missing] = $this->room($code);
        if (! $room) {
            return $missing;
        }
        $registration = MeetRegistration::where('roomId', $room->id)->where('token', $token)->whereNull('cancelledAt')->first();
        if (! $registration) {
            return redirect()->route('room.register', $room->code);
        }
        $minutes = (int) ($room->durationMinutes ?: 60);
        $rrule = MeetRepeats::repeats($room) ? MeetRepeats::rrule(MeetRepeats::rule($room), $room->scheduledAt) : null;

        return response()->view('meet.registered', $this->pageData($room) + [
            'registration' => $registration,
            'joinUrl' => $registration->joinUrl(),
            'googleUrl' => $room->scheduledAt ? MeetTime::googleUrl($room->title, $room->scheduledAt, $minutes, 'Join: '.$registration->joinUrl(), $registration->joinUrl(), $rrule) : null,
            'icsUrl' => $room->scheduledAt ? route('room.registered.ics', ['code' => $room->code, 'token' => $registration->token]) : null,
            'reminders' => MeetJoinForms::remindersActive($room) ? MeetJoinForms::reminders($room)['offsets'] : [],
            'straightIn' => MeetJoinForms::goesStraightIn($room),
        ])->withCookie(cookie(self::cookieName($room), $registration->token, self::COOKIE_DAYS * 24 * 60));
    }

    public function ics(string $code, string $token): Response
    {
        $normal = MeetRooms::normalizeCode($code);
        $room = $normal ? MeetRoom::active()->where('code', $normal)->first() : null;
        $registration = $room ? MeetRegistration::where('roomId', $room->id)->where('token', $token)->whereNull('cancelledAt')->first() : null;
        if (! $room || ! $registration || ! $room->scheduledAt) {
            abort(404);
        }
        $rule = MeetRepeats::repeats($room) ? MeetRepeats::rule($room) : null;
        $body = MeetTime::ics(
            'meet-'.$room->id.'-'.$registration->id, $room->title, $room->scheduledAt, (int) ($room->durationMinutes ?: 60),
            'Join: '.$registration->joinUrl(), $registration->joinUrl(),
            $rule ? MeetRepeats::rrule($rule, $room->scheduledAt) : null, $rule ? MeetRepeats::exdates($rule, $room->scheduledAt) : [],
        );

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="meetly-'.$room->code.'.ics"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** The cookie that remembers a registrant's browser for this room. */
    public static function cookieName(MeetRoom $room): string
    {
        return 'meetly_reg_'.$room->id;
    }

    /** The registration this browser made (or came in with: ?r=), if it is still good. */
    public static function remembered(Request $request, MeetRoom $room): ?MeetRegistration
    {
        $token = $request->query('r') ?: $request->cookie(self::cookieName($room));

        return is_string($token) && $token !== ''
            ? MeetRegistration::where('roomId', $room->id)->where('token', $token)->whereNull('cancelledAt')->first()
            : null;
    }

    // ------------------------------------------------------------------

    /** @return array{0: ?MeetRoom, 1: ?Response} the room, or the page that says it is gone */
    private function room(string $code): array
    {
        $normal = MeetRooms::normalizeCode($code);
        $room = $normal ? MeetRoom::active()->where('code', $normal)->first() : null;
        if (! $room) {
            return [null, response()->view('meet.missing', ['reason' => 'missing'], 404)];
        }
        $owner = MeetRooms::owner($room);
        if (! $owner || $owner->isSuspended()) {
            return [null, response()->view('meet.missing', ['reason' => 'suspended'], 403)];
        }

        return [$room, null];
    }

    /** @return array<string, mixed> what both guest pages show about the meeting */
    private function pageData(MeetRoom $room): array
    {
        $owner = MeetRooms::owner($room);

        return [
            'room' => $room,
            'brand' => JoinBrand::for($owner),
            'hostName' => (string) ($owner->brandSettings()['name'] ?: $owner->name),
            'whenLabel' => $room->scheduledAt ? MeetTime::label($room->scheduledAt) : null,
            'repeatLabel' => MeetRepeats::labelFor($room),
            'startsAtMs' => $room->scheduledAt?->getTimestampMs(),
            'lengthLabel' => $room->durationMinutes ? Plans::minutesLabel((int) $room->durationMinutes) : null,
        ];
    }

    /** The "You're registered" e-mail, after the response (never holds the guest up). */
    private function confirm(MeetRoom $room, MeetRegistration $registration): void
    {
        defer(function () use ($room, $registration) {
            try {
                Mail::to($registration->email, $registration->name)->send(new MeetRegisteredMail($room, $registration));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
