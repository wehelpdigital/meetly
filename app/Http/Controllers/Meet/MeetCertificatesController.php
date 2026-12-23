<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Certificates\Certificates;
use App\Services\Meet\MeetSetup;
use App\Support\MeetTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * A meeting's or webinar's certificates of attendance (its page's Certificates tab, the owner's):
 *
 *   save     on or off, the design, who gets one (at least N minutes, or N% of the time it ran) and whether
 *            they are e-mailed; from then on each session that ends gives them (meet:certificates)
 *   give     one by hand: a name, an e-mail (optional) and the day
 *   session  certificates now for a session that has already ended (one from before they were switched on)
 *   print    all of them (or one day's), one per sheet, for "Print" or "Save as PDF"
 *   send     the e-mail again;  revoke  takes one back (its page then says so)
 */
class MeetCertificatesController extends Controller
{
    /**
     * What the tab shows: the settings, the designs to pick from, the certificates given and the sessions.
     *
     * @return array<string, mixed>
     */
    public static function forPage(MeetRoom $room): array
    {
        $settings = Certificates::settings($room);
        $given = Certificate::where('room_id', $room->id)->orderByDesc('held_on')->orderBy('name')->limit(500)->get();

        return [
            'settings' => $settings,
            'ruleLabel' => Certificates::ruleLabel($settings),
            'designs' => CertificateDesign::where('user_id', $room->usersId)->orderBy('name')->get(['id', 'name', 'paper', 'orientation', 'width_mm', 'height_mm']),
            'design' => Certificates::designFor($room),
            'given' => $given,
            'days' => $given->whereNull('revoked_at')->groupBy(fn (Certificate $c) => $c->held_on->format('Y-m-d'))->map->count(),
            'sessions' => MeetSession::where('roomId', $room->id)->whereNotNull('endedAt')->latest('startedAt')->limit(15)
                ->get(['id', 'startedAt', 'endedAt', 'certificatesAt', 'peakPeople']),
        ];
    }

    public function save(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $data = $request->validateWithBag('certificates', [
            'on' => ['nullable', 'boolean'],
            'designId' => ['nullable', 'required_if_accepted:on', 'integer', Rule::exists('certificate_designs', 'id')->where('user_id', $model->usersId)->whereNull('deleted_at')],
            'rule' => ['required', Rule::in(Certificates::RULES)],
            'minutes' => ['exclude_unless:rule,minutes', 'required', 'integer', 'min:1', 'max:720'],
            'percent' => ['exclude_unless:rule,percent', 'required', 'integer', 'min:1', 'max:100'],
            'email' => ['nullable', 'boolean'],
        ], [
            'designId.required_if_accepted' => 'Pick the design the certificates use.',
            'designId.exists' => 'Pick one of your own designs.',
            'minutes.required' => 'Say how many minutes someone has to stay.',
            'minutes.min' => 'Someone has to stay at least 1 minute.',
            'minutes.max' => 'Pick 720 minutes (12 hours) at most.',
            'percent.required' => 'Say how much of the time someone has to stay.',
            'percent.max' => 'Pick 100% at most.',
        ]);
        $before = Certificates::settings($model);
        $on = $request->boolean('on');
        $model->forceFill(['certificates' => [
            'on' => $on,
            'designId' => isset($data['designId']) ? (int) $data['designId'] : $before['designId'],
            'rule' => $data['rule'],
            'minutes' => (int) ($data['minutes'] ?? $before['minutes']),
            'percent' => (int) ($data['percent'] ?? $before['percent']),
            'email' => $request->boolean('email'),
            // only sessions that end from now on give them by themselves
            'since' => $on ? ($before['on'] && $before['since'] ? $before['since'] : now()->toIso8601String()) : null,
        ]])->save();

        return MeetSetup::after($request, $model, 'certificates')->with('success', $on
            ? 'Certificates are on: after each session, everyone who stayed long enough gets one.'
            : 'Certificates are off. The ones already given stay.');
    }

    public function give(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $data = $request->validateWithBag('certificate', [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(MeetTime::HOME)->format('Y-m-d')],
            'minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'send' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Type the name that goes on the certificate.',
            'email.email' => 'That e-mail doesn’t look right.',
            'date.required' => 'Pick the day it was for.',
            'date.before_or_equal' => 'Pick a day that has already come.',
        ]);
        $design = Certificates::designFor($model);
        if (! $design) {
            return $this->back($model)->with('error', 'Pick a design under Certificates first.');
        }
        $name = trim($data['name']);
        $email = isset($data['email']) ? mb_strtolower(trim($data['email'])) : null;
        $certificate = Certificates::give($model, $design, [
            'person_key' => 'm:'.mb_substr($email ?: mb_strtolower($name), 0, 120),
            'name' => $name,
            'email' => $email,
            'minutes' => (int) ($data['minutes'] ?? $model->durationMinutes ?? 0),
        ], Carbon::createFromFormat('Y-m-d', $data['date'], MeetTime::HOME));
        if (! $certificate) {
            return $this->back($model)->with('error', $name.' already has a certificate for that day.');
        }
        $sent = $request->boolean('send') && Certificates::send($certificate);

        return $this->back($model)->with('success', 'Certificate given to '.$name.($sent ? ' and e-mailed.' : '.'));
    }

    public function session(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $data = $request->validate(['session' => ['required', 'integer']]);
        $session = MeetSession::where('roomId', $model->id)->whereNotNull('endedAt')->findOrFail($data['session']);
        $done = Certificates::forSession($model, $session);
        if (! $done['design']) {
            return $this->back($model)->with('error', 'Pick a design under Certificates first.');
        }

        return $this->back($model)->with('success', $done['given']
            ? $done['given'].' '.($done['given'] === 1 ? 'certificate' : 'certificates').' given'.($done['emailed'] ? ', '.$done['emailed'].' e-mailed' : '').'.'
            : 'Nobody new stayed long enough in that session ('.mb_strtolower(Certificates::ruleLabel(Certificates::settings($model))).').');
    }

    public function print(Request $request, int $room): Response
    {
        $model = $this->room($request, $room);
        $day = $request->query('date');
        $certificates = Certificate::with('user')->where('room_id', $model->id)->whereNull('revoked_at')
            ->when(is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day), fn ($q) => $q->whereDate('held_on', $day))
            ->orderBy('held_on')->orderBy('name')->limit(500)->get();
        abort_if($certificates->isEmpty(), 404);

        return response()->view('certificates.print', [
            'title' => 'Certificates · '.$model->title,
            'sheets' => $certificates->map(fn (Certificate $c) => Certificates::sheet($c->snapshot, Certificates::values($c)))->all(),
            'back' => route('meetings.show', $model->id).'#certificates',
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function send(Request $request, int $room, int $certificate): RedirectResponse
    {
        $model = $this->room($request, $room);
        $row = Certificate::where('room_id', $model->id)->whereNull('revoked_at')->findOrFail($certificate);
        if (! $row->email) {
            return $this->back($model)->with('error', $row->name.' has no e-mail. Copy the link and send it to them.');
        }

        return Certificates::send($row)
            ? $this->back($model)->with('success', 'Sent to '.$row->email.' again.')
            : $this->back($model)->with('error', 'The e-mail didn’t go out. Please try again in a minute.');
    }

    public function revoke(Request $request, int $room, int $certificate): RedirectResponse
    {
        $model = $this->room($request, $room);
        $row = Certificate::where('room_id', $model->id)->whereNull('revoked_at')->findOrFail($certificate);
        $row->forceFill(['revoked_at' => now()])->save();

        return $this->back($model)->with('success', $row->name.'’s certificate was taken back. Its page now says so.');
    }

    // ------------------------------------------------------------------

    private function room(Request $request, int $id): MeetRoom
    {
        return MeetRoom::active()->forUser($request->user()->id)->findOrFail($id);
    }

    private function back(MeetRoom $room): RedirectResponse
    {
        return redirect()->to(route('meetings.show', $room->id).'#certificates');
    }
}
