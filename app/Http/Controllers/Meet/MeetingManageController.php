<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Contacts\RoomContactsController;
use App\Http\Controllers\Controller;
use App\Mail\MeetCustomMail;
use App\Models\MeetMedia;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Product;
use App\Services\Ai\AiConnection;
use App\Services\Ai\AiCredits;
use App\Services\Crm\Involvement;
use App\Services\Crm\SessionTimeline;
use App\Services\Meet\Autopilot;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetPolls;
use App\Services\Meet\MeetRepeats;
use App\Services\Meet\MeetReport;
use App\Services\Meet\MeetSetup;
use App\Services\Meet\MeetWebhooks;
use App\Services\Meet\RecordedWebinars;
use App\Services\Selling\Products;
use App\Services\Streaming\LivesAhead;
use App\Support\MeetTime;
use App\Support\Plans;
use App\Support\PublicUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * One meeting's or webinar's own page (/meetings/{room}, the owner's):
 *
 *   show                 People (who registered and who came in, by session), the join form, the e-mails, the webhook,
 *                        a repeating one's dates to come, and its certificates of attendance (MeetCertificatesController);
 *                        with ?frame=1&step=…, one step of setting it up alone, for the window on the start screen
 *   skipDate             leaves one date of a repeating one out (or brings it back)
 *   saveForm             the join form (on/off, intro, phone, questions and blocks), the thank-you link
 *                        (and reminder times, when sent: the booking-era form did)
 *   saveEmails           reminder times and the e-mails' own words: confirmation, each reminder, after the meeting
 *                        (both, like the certificates, can go on to the next step of setting it up: MeetSetup)
 *   previewEmail         one e-mail as it would look, filled in with made-up answers (JSON: subject, html)
 *   sendTestEmail        the same e-mail to the signed-in owner, "[Test]" in the subject
 *   saveWebhook          the webhook URL (public https only) and its signing secret
 *   testWebhook          sends a "test" event now and says how it went
 *   exportRegistrations  registrations as CSV (answers as columns)
 *   exportAttendance     everyone who came in, per session, as CSV
 *   cancelRegistration   takes someone off the list (their personal link stops working)
 *   deleteFile           deletes a file shared in the meeting's chat (frees the owner's storage)
 *   saveAutopilot        a pre-recorded webinar's auto-pilot: products, calls to action, comments and banners at set
 *                        moments of its video (JSON {cues}; App\Services\Meet\Autopilot)
 */
class MeetingManageController extends Controller
{
    public function show(Request $request, int $room): Response
    {
        $model = $this->room($request, $room);
        $form = MeetJoinForms::config($model);
        $reminders = MeetJoinForms::reminders($model);
        $emails = MeetEmails::config($model);
        $registrations = $model->registrations()->whereNull('cancelledAt')->orderByDesc('id')->limit(300)->get();
        $local = $model->scheduledAt?->copy()->timezone(MeetTime::HOME);
        $polls = MeetPolls::page($model);
        $setup = MeetSetup::status($model, count($polls['drafts']));
        // ?frame=1: one step alone, in the window over the start screen (MeetSetup::window)
        $step = $request->query('step');
        $frame = $request->boolean('frame') ? (is_string($step) && isset($setup[$step]) ? $step : array_key_first($setup)) : null;

        $page = response()->view('meet.manage', [
            'room' => $model,
            'whenLabel' => $local ? $local->format('D, M j, Y · g:i A').($model->durationMinutes ? ' · '.Plans::minutesLabel((int) $model->durationMinutes) : '') : null,
            'repeat' => MeetRepeats::repeats($model) ? [
                'label' => MeetRepeats::labelFor($model),
                'dates' => MeetRepeats::upcoming($model, 10),
                'previous' => $model->previousAt?->copy()->timezone(MeetTime::HOME)->format('D, M j, Y · g:i A'),
            ] : null,
            'form' => array_merge($form, ['fields' => array_map(fn (array $f) => $f + ['optionsText' => implode("\n", $f['options'])], $form['fields'])]),
            'reminders' => $reminders,
            'emails' => $emails,
            'emailDefaults' => collect(array_keys(MeetEmails::KINDS))->mapWithKeys(fn (string $kind) => [$kind => MeetEmails::defaults($model, $kind)])->all(),
            'mergeFields' => MeetEmails::fields($model),
            'registrations' => $registrations,
            'registeredCount' => $model->registrations()->whereNull('cancelledAt')->count(),
            'joinedCount' => $model->registrations()->whereNull('cancelledAt')->whereNotNull('joinedAt')->count(),
            'attendance' => $this->attendance($model, 300),
            'sessionsCount' => MeetSession::where('roomId', $model->id)->count(),
            'webhookLog' => (array) $model->webhookLog,
            'webhookSecret' => (string) $model->webhookSecret,
            'files' => $this->sharedFiles($model)->limit(200)->get(),
            'report' => MeetReport::for($model),
            // its live videos made ahead on Facebook and YouTube, with their links to share
            'livesAhead' => LivesAhead::forRoom($model),
            'autopilot' => $this->autopilotState($request, $model),
            'certificates' => MeetCertificatesController::forPage($model),
            'crm' => RoomContactsController::forPage($model),
            'involvement' => Involvement::forRoom($model),
            // one run along its timeline: the audience over time and each person's visits (?run= picks another)
            'runTimeline' => SessionTimeline::forRoom($model, $request->integer('run') ?: null),
            'polls' => $polls,
            // AI notes: each run that had them on, what was said and the notes made from it (a paid plan's AI feature)
            'notes' => $model->isRecordedWebinar() ? [] : MeetingNotesController::forPage($model),
            'notesAi' => $this->notesAi($request),
            // setting it up before it starts: the join form, e-mails, certificates and polls, one step after another
            'setup' => $setup,
            'frame' => $frame,
        ]);

        // only Meetly's own start screen may show a step in a window
        return $frame === null ? $page : $page->header('X-Frame-Options', 'SAMEORIGIN')->header('Content-Security-Policy', "frame-ancestors 'self'");
    }

    /**
     * What the AI notes tab says about the owner's AI: allowed (a paid plan), which AI makes them, and the credits left.
     *
     * @return array{allowed: bool, local: bool, own: bool, unlimited: bool, left: int}
     */
    private function notesAi(Request $request): array
    {
        $user = $request->user();
        $mode = AiConnection::mode($user);
        $credits = app(AiCredits::class)->summary($user);

        return [
            'allowed' => (bool) $user->currentPlan()['aiClips'],
            'local' => $mode === AiConnection::LOCAL,
            'own' => $mode === AiConnection::OWN,
            'unlimited' => (bool) $credits['unlimited'],
            'left' => (int) $credits['left'],
        ];
    }

    public function saveAutopilot(Request $request, int $room): JsonResponse
    {
        $model = $this->room($request, $room);
        if (! $model->isRecordedWebinar()) {
            return response()->json(['success' => false, 'message' => 'Auto-pilot is for pre-recorded webinars.'], 422);
        }
        if (! Products::allowed($request->user())) {
            return response()->json(['success' => false, 'message' => 'Pre-recorded webinars are on the Starter plan. Upgrade in Billing to use them.'], 402);
        }
        $v = Validator::make($request->all(), ['cues' => ['present', 'array', 'max:'.Autopilot::MAX_CUES]], [
            'cues.max' => 'A webinar can have up to '.Autopilot::MAX_CUES.' moments.',
        ]);
        if ($v->fails()) {
            return response()->json(['success' => false, 'message' => $v->errors()->first()], 422);
        }
        $cues = Autopilot::clean((array) $request->input('cues'), $model);
        $model->forceFill(['autopilot' => $cues ?: null])->save();
        RecordedWebinars::cuesChanged($model);

        return response()->json(['success' => true, 'message' => $cues ? 'Auto-pilot saved.' : 'Auto-pilot is off.', 'data' => ['cues' => $cues]]);
    }

    /**
     * What the Auto-pilot tab works with (a pre-recorded webinar only): its video, the owner's products and the cues.
     *
     * @return array<string, mixed>|null
     */
    private function autopilotState(Request $request, MeetRoom $room): ?array
    {
        if (! $room->isRecordedWebinar()) {
            return null;
        }
        $video = RecordedWebinars::video($room);

        return [
            'paid' => Products::allowed($request->user()),
            'video' => $video ? ['url' => $video->fileUrl(), 'name' => $video->name, 'poster' => $video->thumbUrl()] : null,
            'seconds' => (int) $room->videoSeconds,
            'cues' => is_array($room->autopilot) ? $room->autopilot : [],
            'products' => Product::where('user_id', $room->usersId)->orderBy('position')->orderBy('id')->get()->map(fn (Product $p) => [
                'id' => (int) $p->id, 'name' => (string) $p->name, 'price' => $p->price, 'code' => $p->code, 'stock' => $p->stock, 'image' => $p->toClient()['image'],
            ])->values()->all(),
            'save' => route('meetings.autopilot', $room->id),
            'productsPage' => route('products.index'),
        ];
    }

    public function skipDate(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $back = redirect()->to(route('meetings.show', $model->id).'#dates');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'skip' => ['required', 'boolean'],
        ]);
        $date = collect(MeetRepeats::upcoming($model, 60))->firstWhere('date', $data['date']);
        if (! MeetRepeats::repeats($model) || ! $date || $date['at']->isPast()) {
            return $back->with('error', 'That date isn’t one still to come.');
        }
        if (! MeetRepeats::skip($model, $data['date'], $request->boolean('skip'))) {
            return $back->with('error', 'That’s the only date left. To cancel it, delete the '.($model->isWebinar() ? 'webinar' : 'meeting').' instead.');
        }
        $label = $date['at']->copy()->timezone(MeetTime::HOME)->format('D, M j');

        return $back->with('success', $request->boolean('skip') ? $label.' is skipped: no reminders go for it.' : $label.' is back on.');
    }

    public function deleteFile(Request $request, int $room, int $media): RedirectResponse
    {
        $model = $this->room($request, $room);
        $file = $this->sharedFiles($model)->findOrFail($media);
        $file->removeFromLibrary();

        return redirect()->to(route('meetings.show', $model->id).'#files')->with('success', $file->name.' was deleted. Links to it in the chat stop working.');
    }

    public function saveForm(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $data = Validator::make($request->all(), [
            'enabled' => ['nullable', 'boolean'],
            'intro' => ['nullable', 'string', 'max:300'],
            'phone' => ['required', Rule::in(array_keys(MeetJoinForms::PHONE))],
            'fields' => ['nullable', 'array', 'max:'.MeetJoinForms::MAX_FIELDS],
            'fields.*.id' => ['nullable', 'string', 'max:40'],
            'fields.*.label' => ['nullable', 'string', 'max:120'],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.type' => ['nullable', Rule::in(array_keys(MeetJoinForms::TYPES))],
            'fields.*.options' => ['nullable', 'string', 'max:2000'],
            'fields.*.help' => ['nullable', 'string', 'max:1000'],
            'fields.*.placeholder' => ['nullable', 'string', 'max:120'],
            'redirectUrl' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'reminders' => ['nullable', 'array', 'max:'.MeetJoinForms::MAX_REMINDERS],
            'reminders.*' => ['integer', 'between:'.MeetJoinForms::MIN_REMINDER_MINUTES.','.MeetJoinForms::MAX_REMINDER_MINUTES],
        ], [
            'fields.max' => 'A form can have up to '.MeetJoinForms::MAX_FIELDS.' questions and blocks.',
            'fields.*.label.max' => 'A question can be up to 120 characters. Put the rest in its help text.',
            'fields.*.help.max' => 'Help text and text blocks can be up to 1,000 characters.',
            'redirectUrl.url' => 'The thank-you link must be a full address starting with https://.',
        ])->validateWithBag('form');

        $form = MeetJoinForms::normalize([
            'enabled' => $request->boolean('enabled'),
            'intro' => $data['intro'] ?? null,
            'phone' => $data['phone'],
            'fields' => $data['fields'] ?? [],
            'redirectUrl' => $data['redirectUrl'] ?? null,
        ]);
        $fields = ['joinForm' => $form];
        if ($request->has('reminders')) {
            $fields['reminders'] = ['offsets' => MeetJoinForms::cleanOffsets($data['reminders'] ?? []), 'host' => MeetJoinForms::reminders($model)['host']];
        }
        $model->forceFill($fields)->save();

        return MeetSetup::after($request, $model, 'form')->with('success', $form['enabled'] ? 'Join form saved and switched on.' : 'Join form saved. It’s off: guests join without it.');
    }

    public function saveEmails(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $texts = fn (string $prefix) => [
            $prefix.'subject' => ['nullable', 'string', 'max:'.MeetEmails::MAX_SUBJECT],
            $prefix.'body' => ['nullable', 'string', 'max:'.MeetEmails::MAX_BODY],
        ];
        $data = Validator::make($request->all(), [
            'reminders' => ['nullable', 'array', 'max:'.MeetJoinForms::MAX_REMINDERS],
            'reminders.*.minutes' => ['required', 'integer', 'between:'.MeetJoinForms::MIN_REMINDER_MINUTES.','.MeetJoinForms::MAX_REMINDER_MINUTES],
            'confirmation' => ['nullable', 'array'],
            'thanks' => ['nullable', 'array'],
            'thanks.on' => ['nullable', 'boolean'],
            'thanks.hours' => ['nullable', 'integer', Rule::in(array_keys(MeetEmails::AFTER_HOURS))],
            'missed' => ['nullable', 'array'],
            'missed.on' => ['nullable', 'boolean'],
            'missed.hours' => ['nullable', 'integer', Rule::in(array_keys(MeetEmails::AFTER_HOURS))],
        ] + $texts('confirmation.') + $texts('reminders.*.') + $texts('thanks.') + $texts('missed.'), [
            'reminders.max' => 'A '.($model->isWebinar() ? 'webinar' : 'meeting').' can have up to '.MeetJoinForms::MAX_REMINDERS.' reminders.',
            'reminders.*.minutes.between' => 'A reminder can go from 5 minutes to 30 days before the start.',
            'reminders.*.minutes.required' => 'Pick when each reminder goes.',
            'reminders.*.minutes.integer' => 'Pick when each reminder goes.',
            '*.subject.max' => 'A subject can be up to '.MeetEmails::MAX_SUBJECT.' characters.',
            '*.body.max' => 'An e-mail can be up to '.number_format(MeetEmails::MAX_BODY).' characters.',
            'reminders.*.subject.max' => 'A subject can be up to '.MeetEmails::MAX_SUBJECT.' characters.',
            'reminders.*.body.max' => 'An e-mail can be up to '.number_format(MeetEmails::MAX_BODY).' characters.',
        ])->validateWithBag('emails');

        $reminders = array_values((array) ($data['reminders'] ?? []));
        $offsets = MeetJoinForms::cleanOffsets(array_column($reminders, 'minutes'));
        $model->forceFill([
            'reminders' => ['offsets' => $offsets, 'host' => MeetJoinForms::reminders($model)['host']],
            'emails' => MeetEmails::normalize([
                'confirmation' => (array) ($data['confirmation'] ?? []),
                'reminders' => $reminders,
                'thanks' => ['on' => $request->boolean('thanks.on')] + (array) ($data['thanks'] ?? []),
                'missed' => ['on' => $request->boolean('missed.on')] + (array) ($data['missed'] ?? []),
            ], $model, $offsets),
        ])->save();

        return MeetSetup::after($request, $model, 'emails')->with('success', 'E-mails saved.');
    }

    public function previewEmail(Request $request, int $room): JsonResponse
    {
        $model = $this->room($request, $room);
        [$kind, $minutes, $template] = $this->draft($request, $model);
        $rendered = MeetEmails::render($model, $template, MeetEmails::sampleValues($model, $kind, $minutes));

        return response()->json([
            'subject' => $rendered['subject'],
            'html' => (string) (new MeetCustomMail($model, $kind, $rendered))->render(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function sendTestEmail(Request $request, int $room): JsonResponse
    {
        $model = $this->room($request, $room);
        [$kind, $minutes, $template] = $this->draft($request, $model);
        $user = $request->user();
        $rendered = MeetEmails::render($model, $template, MeetEmails::sampleValues($model, $kind, $minutes));
        try {
            Mail::to($user->email, $user->name)->send(new MeetCustomMail($model, $kind, $rendered, test: true));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'The test e-mail didn’t go out. Please try again in a minute.'], 503);
        }

        return response()->json(['message' => 'Test sent to '.$user->email.'.']);
    }

    public function saveWebhook(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        $data = $request->validateWithBag('webhook', [
            'webhookUrl' => ['nullable', 'string', 'max:500'],
            'regenerate' => ['nullable', 'boolean'],
        ]);
        $url = trim((string) ($data['webhookUrl'] ?? ''));
        if ($url === '') {
            $model->forceFill(['webhookUrl' => null, 'webhookSecret' => null, 'webhookLog' => null])->save();

            return redirect()->to(route('meetings.show', $model->id).'#webhook')->with('success', 'Webhook removed.');
        }
        $check = PublicUrl::check($url);
        if (! $check['ok']) {
            return redirect()->to(route('meetings.show', $model->id).'#webhook')->withErrors(['webhookUrl' => $check['error']], 'webhook')->withInput();
        }
        $secret = $request->boolean('regenerate') || ! $model->webhookSecret ? Str::random(40) : $model->webhookSecret;
        $model->forceFill(['webhookUrl' => $url, 'webhookSecret' => $secret])->save();

        return redirect()->to(route('meetings.show', $model->id).'#webhook')->with('success', 'Webhook saved. Send a test to check it.');
    }

    public function testWebhook(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        if (! $model->webhookUrl) {
            return redirect()->to(route('meetings.show', $model->id).'#webhook')->with('error', 'Save a webhook URL first.');
        }
        $result = MeetWebhooks::deliver($model, 'test', [
            'participant' => ['id' => 'test', 'name' => 'Ana Santos', 'headline' => 'Test guest', 'role' => 'guest', 'joinedAt' => now()->toIso8601String()],
            'registration' => ['id' => 0, 'name' => 'Ana Santos', 'email' => 'ana@example.com', 'phone' => null, 'answers' => (object) [], 'timezone' => 'Asia/Manila', 'source' => 'form', 'registeredAt' => now()->toIso8601String()],
        ]);

        return redirect()->to(route('meetings.show', $model->id).'#webhook')
            ->with($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Test sent: your server answered '.$result['status'].'.' : 'The test didn’t go through. '.$result['error']);
    }

    public function exportRegistrations(Request $request, int $room): StreamedResponse
    {
        $model = $this->room($request, $room);
        $fields = MeetJoinForms::questions(MeetJoinForms::config($model)['fields']);

        return $this->csv('registrations', $model, function ($out) use ($model, $fields) {
            fputcsv($out, array_merge(['Name', 'E-mail', 'Phone', 'Registered (PH time)', 'Joined (PH time)', 'Time zone', 'Source'], array_column($fields, 'label')));
            $model->registrations()->whereNull('cancelledAt')->orderBy('id')->chunk(500, function (Collection $rows) use ($out, $fields) {
                foreach ($rows as $r) {
                    $answers = (array) $r->answers;
                    fputcsv($out, array_map([$this, 'cell'], array_merge([
                        $r->name, $r->email, $r->phone,
                        $r->created_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'),
                        $r->joinedAt?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'),
                        $r->timezone, $r->source,
                    ], array_map(fn (array $f) => $answers[$f['id']]['value'] ?? '', $fields))));
                }
            });
        });
    }

    public function exportAttendance(Request $request, int $room): StreamedResponse
    {
        $model = $this->room($request, $room);

        return $this->csv('attendance', $model, function ($out) use ($model) {
            fputcsv($out, ['Session (PH time)', 'Name', 'E-mail', 'Phone', 'Role', 'Status', 'First came in (PH time)', 'Left (PH time)', 'Minutes in the room']);
            foreach ($this->attendance($model) as $row) {
                fputcsv($out, array_map([$this, 'cell'], [
                    $row['session'], $row['name'], $row['email'], $row['phone'], $row['role'], $row['status'], $row['joined'], $row['left'], $row['minutes'],
                ]));
            }
        });
    }

    public function cancelRegistration(Request $request, int $room, int $registration): RedirectResponse
    {
        $model = $this->room($request, $room);
        $row = MeetRegistration::where('roomId', $model->id)->whereNull('cancelledAt')->findOrFail($registration);
        $row->forceFill(['cancelledAt' => now()])->save();

        return redirect()->to(route('meetings.show', $model->id).'#people')->with('success', $row->name.' was taken off the list. Their personal link no longer works.');
    }

    // ------------------------------------------------------------------

    /**
     * The e-mail being edited, from the page (not saved yet): which kind, the reminder's minutes, subject and body.
     * An empty subject or body is the standard one.
     *
     * @return array{0: string, 1: int, 2: array{subject: string, body: string}}
     */
    private function draft(Request $request, MeetRoom $room): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(MeetEmails::KINDS))],
            'minutes' => ['nullable', 'integer', 'between:'.MeetJoinForms::MIN_REMINDER_MINUTES.','.MeetJoinForms::MAX_REMINDER_MINUTES],
            'subject' => ['nullable', 'string', 'max:'.MeetEmails::MAX_SUBJECT],
            'body' => ['nullable', 'string', 'max:'.MeetEmails::MAX_BODY],
        ]);
        $defaults = MeetEmails::defaults($room, $data['kind']);

        return [$data['kind'], (int) ($data['minutes'] ?? 60), [
            'subject' => trim((string) ($data['subject'] ?? '')) ?: $defaults['subject'],
            'body' => trim((string) ($data['body'] ?? '')) ?: $defaults['body'],
        ]];
    }

    private function room(Request $request, int $id): MeetRoom
    {
        return MeetRoom::active()->forUser($request->user()->id)->findOrFail($id);
    }

    /** Files shared in this meeting's chat (kept in the owner's library), newest first. */
    private function sharedFiles(MeetRoom $room): Builder
    {
        return MeetMedia::active()->where('usersId', $room->usersId)->where('source', 'chat')
            ->where('meta->roomId', $room->id)->orderByDesc('id');
    }

    /**
     * Everyone who came to the room (or waited at the door), newest session first.
     *
     * @return list<array{session: string, name: string, email: ?string, phone: ?string, role: string, status: string, joined: ?string, left: ?string, minutes: int}>
     */
    private function attendance(MeetRoom $room, ?int $limit = null): array
    {
        $sessions = MeetSession::where('roomId', $room->id)->pluck('startedAt', 'id');
        $query = MeetParticipant::inRoom($room->id)->with('registration')
            ->orderByDesc('sessionId')->orderBy('created_at')->orderBy('id');
        if ($limit) {
            $query->limit($limit);
        }
        $owner = $room->owner;
        $statuses = ['in' => 'In the room', 'left' => 'Left', 'waiting' => 'Waiting', 'denied' => 'Not let in', 'removed' => 'Removed'];

        return $query->get()->map(function (MeetParticipant $p) use ($sessions, $owner, $statuses) {
            $started = $p->sessionId && isset($sessions[$p->sessionId]) ? Carbon::parse($sessions[$p->sessionId]) : null;
            $left = $p->leftAt ?? ($p->status === 'in' ? null : $p->lastSeenAt);

            return [
                'session' => $started ? $started->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i') : '—',
                'name' => $p->name,
                'email' => $p->registration?->email ?? ($p->role === 'host' ? $owner?->email : null),
                'phone' => $p->registration?->phone,
                'role' => ['host' => 'Host', 'cohost' => 'Co-host'][$p->role] ?? 'Guest',
                'status' => $statuses[$p->status] ?? ucfirst((string) $p->status),
                'joined' => $p->created_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'),
                'left' => $left?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'),
                'minutes' => (int) round($p->seconds / 60),
            ];
        })->all();
    }

    /** @param  callable(resource): void  $write */
    private function csv(string $what, MeetRoom $room, callable $write): StreamedResponse
    {
        $name = Str::slug($room->title ?: 'meeting').'-'.$what.'-'.now(MeetTime::HOME)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($write) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with ñ and é right
            $write($out);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    /** A spreadsheet cell that can't run as a formula (CSV injection). */
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
