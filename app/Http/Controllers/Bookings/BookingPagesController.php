<?php

namespace App\Http\Controllers\Bookings;

use App\Http\Controllers\Contacts\RoomContactsController;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingPage;
use App\Models\User;
use App\Services\Bookings\BookingMaker;
use App\Services\Calendar\CalendarLinks;
use App\Services\Crm\Crm;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use App\Support\LiveList;
use App\Support\MeetTime;
use App\Support\Plans;
use App\Support\PublicUrl;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Bookings: the host's booking pages and the times people booked.
 *
 *   index    the pages (copy the link, open, edit) and upcoming bookings in each page's time zone, 10 a page,
 *            searched by who booked, their e-mail or the page (in place: LiveList, fragment "bookings")
 *   create   a new page / edit an existing one (title, link, length, the host's time zone, weekly
 *   edit     availability, break between meetings, notice, how far ahead, reminders, questions,
 *            thank-you link, webhook, on/off)
 *   store / update / destroy (soft: delete_status; booked meetings stay)
 *   cancel   the host cancels a booking (the booker is told)
 *
 * The host's Google Calendar (CalendarLinkController) shows on the index too.
 */
class BookingPagesController extends Controller
{
    /** Upcoming bookings a page. */
    private const PER_PAGE = 10;

    public function index(Request $request): View|Response
    {
        $user = $request->user();
        $search = LiveList::search($request);
        $pages = BookingPage::active()->forUser($user->id)->orderBy('title')->get();
        $ahead = Booking::query()->confirmed()->where('usersId', $user->id)->where('endsAt', '>=', now());
        $counts = (clone $ahead)->selectRaw('bookingPageId, count(*) as n')->groupBy('bookingPageId')->pluck('n', 'bookingPageId');
        $upcoming = (clone $ahead)
            ->tap(fn (Builder $q) => LiveList::whereWords($q, $search, ['name', 'email'], fn (Builder $q, string $like) => $q->orWhereHas('page', fn (Builder $p) => $p->where('title', 'like', $like))))
            ->with(['page', 'room', 'registration'])->orderBy('startsAt')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString()
            ->through(fn (Booking $b) => $this->row($b));
        $cancelled = Booking::query()->where('usersId', $user->id)->where('status', 'cancelled')->where('startsAt', '>=', now()->subDays(30))
            ->with('page')->orderByDesc('cancelledAt')->limit(10)->get();

        return LiveList::respond($request, view('bookings.index', [
            'pages' => $pages,
            'counts' => $counts,
            'upcoming' => $upcoming,
            'search' => $search,
            'anyUpcoming' => $search === '' ? $upcoming->total() > 0 : $counts->sum() > 0,
            'cancelled' => $cancelled->map(fn (Booking $b) => $this->row($b))->all(),
            'suspended' => $user->isSuspended(),
            // their Google Calendar: busy times skipped, bookings added (CalendarLinks)
            'calendar' => [
                'offered' => CalendarLinks::app() !== null,
                'link' => app(CalendarLinks::class)->link($user->id),
            ],
        ]), 'bookings');
    }

    public function create(Request $request): View|RedirectResponse
    {
        if ($blocked = $this->blocked($request->user())) {
            return $blocked;
        }

        return view('bookings.form', $this->formData(new BookingPage([
            'usersId' => $request->user()->id,
            'title' => '',
            'durationMinutes' => 30,
            'timezone' => MeetTime::HOME,
            'availability' => BookingPage::defaultAvailability(),
            'bufferMinutes' => 0,
            'minNoticeMinutes' => 240,
            'maxDaysAhead' => 30,
            'reminders' => ['offsets' => [1440, 60]],
            'questions' => ['phone' => 'off', 'fields' => []],
            'isActive' => true,
        ])));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($blocked = $this->blocked($user)) {
            return $blocked;
        }
        $page = BookingPage::create($this->validated($request, $user) + ['usersId' => $user->id, 'delete_status' => 'active']);

        return redirect()->route('bookings.index')->with('success', 'Booking page ready. Copy its link and share it: '.$page->publicUrl());
    }

    public function edit(Request $request, int $page): View|RedirectResponse
    {
        $model = BookingPage::active()->forUser($request->user()->id)->findOrFail($page);

        return view('bookings.form', $this->formData($model));
    }

    public function update(Request $request, int $page): RedirectResponse
    {
        $user = $request->user();
        $model = BookingPage::active()->forUser($user->id)->findOrFail($page);
        if ($blocked = $this->blocked($user)) {
            return $blocked;
        }
        $model->forceFill($this->validated($request, $user, $model))->save();

        return redirect()->route('bookings.index')->with('success', '“'.$model->title.'” saved.');
    }

    public function destroy(Request $request, int $page): RedirectResponse
    {
        $model = BookingPage::active()->forUser($request->user()->id)->findOrFail($page);
        $model->forceFill(['delete_status' => 'deleted', 'isActive' => false])->save();

        return redirect()->route('bookings.index')->with('success', '“'.$model->title.'” deleted. Its link no longer takes bookings; meetings already booked stay.');
    }

    public function cancel(Request $request, int $booking, BookingMaker $maker): RedirectResponse
    {
        $model = Booking::where('usersId', $request->user()->id)->findOrFail($booking);
        if (! $maker->cancel($model, 'host')) {
            return back()->with('error', 'That booking can’t be cancelled any more.');
        }

        return back()->with('success', 'Booking with '.$model->name.' cancelled. We e-mailed them.');
    }

    // ------------------------------------------------------------------

    private function blocked(User $user): ?RedirectResponse
    {
        return $user->isSuspended()
            ? redirect()->route('bookings.index')->with('error', 'Your account is on hold, so you can’t change booking pages right now.') : null;
    }

    /**
     * The page's fields from the form (errors go back to it).
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, User $user, ?BookingPage $page = null): array
    {
        $typed = trim((string) $request->input('slug'));
        $request->merge(['slug' => $typed !== '' ? mb_substr(Str::slug($typed) ?: $typed, 0, 60) : null]);
        $validator = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::notIn(BookingPage::RESERVED_SLUGS), Rule::unique('booking_pages', 'slug')->ignore($page?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'durationMinutes' => ['required', 'integer', Rule::in(array_keys(BookingPage::DURATIONS))],
            'timezone' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if (! MeetTime::validZone($value)) {
                    $fail('Pick your time zone from the list.');
                }
            }],
            'availability' => ['nullable', 'array'],
            'bufferMinutes' => ['required', 'integer', Rule::in(array_keys(BookingPage::BUFFERS))],
            'minNoticeMinutes' => ['required', 'integer', Rule::in(array_keys(BookingPage::NOTICES))],
            'maxDaysAhead' => ['required', 'integer', Rule::in(array_keys(BookingPage::AHEAD))],
            'reminders' => ['nullable', 'array'],
            'reminders.*' => ['integer', Rule::in(array_keys(MeetJoinForms::REMINDER_OFFSETS))],
            'phone' => ['nullable', Rule::in(array_keys(MeetJoinForms::PHONE))],
            'fields' => ['nullable', 'array', 'max:'.MeetJoinForms::MAX_FIELDS],
            'redirectUrl' => ['nullable', 'url:http,https', 'max:500'],
            'webhookUrl' => ['nullable', 'string', 'max:500'],
            'newSecret' => ['nullable', 'boolean'],
            'isActive' => ['nullable', 'boolean'],
        ] + RoomContactsController::rules(), RoomContactsController::messages() + [
            'title.required' => 'Give the booking page a name, like “30-minute consultation”.',
            'slug.regex' => 'The link can have only small letters, numbers and dashes.',
            'slug.unique' => 'That link is taken. Try another one.',
            'slug.not_in' => 'That link is taken. Try another one.',
            'slug.min' => 'Make the link at least 3 characters.',
            'redirectUrl.url' => 'Use a full address starting with https://',
            'fields.max' => 'Ask at most '.MeetJoinForms::MAX_FIELDS.' questions.',
        ]);

        $availability = $this->availability((array) $request->input('availability', []));
        $validator->after(function ($validator) use ($availability, $request) {
            if (! collect($availability)->contains(fn (array $day) => $day['on'])) {
                $validator->errors()->add('availability', 'Choose at least one day you’re available.');
            }
            $url = trim((string) $request->input('webhookUrl'));
            if ($url !== '') {
                $check = PublicUrl::check($url);
                if (! $check['ok']) {
                    $validator->errors()->add('webhookUrl', $check['error']);
                }
            }
        });
        if ($validator->fails()) {
            redirect()->back()->withErrors($validator)->withInput()->throwResponse();
        }
        $valid = $validator->validated();

        $slug = $valid['slug'] ?? null;
        if (! $slug) {
            $slug = $this->freeSlug(Str::slug($valid['title']) ?: 'meet', $page?->id);
        }
        $webhookUrl = trim((string) ($valid['webhookUrl'] ?? '')) ?: null;
        $secret = $page?->webhookSecret;
        if ($webhookUrl && (! $secret || $request->boolean('newSecret'))) {
            $secret = Str::random(40);
        }
        $questions = MeetJoinForms::normalize(['enabled' => true, 'phone' => $valid['phone'] ?? 'off', 'fields' => (array) $request->input('fields', [])]);

        return [
            'title' => MeetRooms::clean($valid['title'], 120),
            'slug' => $slug,
            'description' => MeetRooms::clean($valid['description'] ?? '', 2000, true) ?: null,
            'durationMinutes' => (int) $valid['durationMinutes'],
            'timezone' => MeetTime::validZone($valid['timezone']),
            'availability' => $availability,
            'bufferMinutes' => (int) $valid['bufferMinutes'],
            'minNoticeMinutes' => (int) $valid['minNoticeMinutes'],
            'maxDaysAhead' => (int) $valid['maxDaysAhead'],
            'reminders' => ['offsets' => array_values(array_unique(array_map('intval', (array) ($valid['reminders'] ?? []))))],
            'questions' => ['phone' => $questions['phone'], 'fields' => $questions['fields']],
            'redirectUrl' => $valid['redirectUrl'] ?? null,
            'webhookUrl' => $webhookUrl,
            'webhookSecret' => $webhookUrl ? $secret : null,
            'isActive' => $request->boolean('isActive'),
            // its bookers in the contacts: as the form says (a form without the section keeps what was set)
            'crm' => $request->has('crm') ? Crm::fromForm((array) $request->input('crm', []), $user) : $page?->crm,
        ];
    }

    /**
     * The form's availability (availability[mon][on|start|end|start2|end2]) as stored ranges.
     *
     * @return array<string, array{on: bool, ranges: list<array{0: string, 1: string}>}>
     */
    private function availability(array $input): array
    {
        $rows = [];
        foreach (array_keys(BookingPage::DAYS) as $day) {
            $row = (array) ($input[$day] ?? []);
            $ranges = [[$row['start'] ?? null, $row['end'] ?? null]];
            if (! empty($row['start2']) && ! empty($row['end2'])) {
                $ranges[] = [$row['start2'], $row['end2']];
            }
            $rows[$day] = ['on' => filter_var($row['on'] ?? false, FILTER_VALIDATE_BOOLEAN), 'ranges' => $ranges];
        }

        return BookingPage::cleanAvailability($rows);
    }

    private function freeSlug(string $base, ?int $ignoreId): string
    {
        $base = mb_substr(trim($base, '-'), 0, 52) ?: 'meet';
        if (mb_strlen($base) < 3) {
            $base .= '-call';
        }
        $slug = $base;
        $n = 2;
        while (in_array($slug, BookingPage::RESERVED_SLUGS, true) || BookingPage::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    /** @return array<string, mixed> */
    private function formData(BookingPage $page): array
    {
        $questions = (array) $page->questions;
        $fields = array_map(fn (array $f) => $f + ['optionsText' => implode("\n", $f['options'])], $page->exists ? $page->form()['fields'] : []);

        return [
            'page' => $page,
            'availability' => $page->availabilityArray(),
            'offsets' => $page->exists ? $page->reminderOffsets() : [1440, 60],
            'phone' => $questions['phone'] ?? 'off',
            'fields' => $fields,
            'zones' => in_array($page->zone(), BookingPage::TIMEZONES, true) ? BookingPage::TIMEZONES : array_merge([$page->zone()], BookingPage::TIMEZONES),
            'crm' => RoomContactsController::forPage($page) + ($page->title === '' ? ['tagName' => 'The page’s name'] : []),
        ];
    }

    /** @return array<string, mixed> one booking as the list shows it, in its page's time zone */
    private function row(Booking $b): array
    {
        $zone = $b->page?->zone() ?? MeetTime::HOME;
        $local = $b->startsAt->copy()->timezone($zone);
        $guestZone = MeetTime::validZone($b->timezone);

        return [
            'id' => $b->id,
            'name' => $b->name,
            'email' => $b->email,
            'phone' => $b->registration?->phone,
            'answers' => $b->registration ? $b->registration->answerList() : [],
            'notes' => $b->notes,
            'pageTitle' => $b->page?->title ?? 'Booking',
            'status' => $b->status,
            'cancelledBy' => $b->cancelledBy,
            'dayLabel' => $local->isToday() ? 'Today' : ($local->isTomorrow() ? 'Tomorrow' : $local->format('D, M j')),
            'monthLabel' => $local->isToday() ? 'Today' : $local->format('M'),
            'dayNumber' => $local->format('j'),
            'timeLabel' => $local->format('g:i A').' – '.$b->endsAt->copy()->timezone($zone)->format('g:i A'),
            'zoneLabel' => MeetTime::zoneName($zone),
            'guestTime' => $guestZone && $guestZone !== $zone ? MeetTime::label($b->startsAt, $guestZone) : null,
            'lengthLabel' => Plans::minutesLabel(max(1, (int) $b->startsAt->diffInMinutes($b->endsAt, true))),
            'roomUrl' => $b->room && $b->room->delete_status === 'active' ? route('room', $b->room->code) : null,
            'cancellable' => $b->isCancellable(),
        ];
    }
}
