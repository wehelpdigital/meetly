<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Crm\ContactSearch;
use App\Services\Crm\Crm;
use App\Services\Crm\Engagement;
use App\Services\Crm\Involvement;
use App\Services\Selling\Products;
use App\Support\LiveList;
use App\Support\MeetTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The host's contacts (every plan): people kept from their join forms, webinars, bookings and visits
 * (App\Services\Crm\Crm), imported from a spreadsheet, or added by hand.
 *
 *   index    the list: search, filter by tag, meeting, where they came from, what they did, the period, their
 *            engagement (ContactSearch); sort (by engagement: Engagement::stats); 50 a page, each with their score;
 *            the search, the filters and the pages load only the list, in place (LiveList, fragment "contacts")
 *   store    one added by hand (an e-mail already there: what's new is added to that contact)
 *   show     one person: details, fields, tags, notes, their engagement score, and what they did in each meeting
 *            (Involvement)
 *   update   their details, fields, tags and notes
 *   destroy  deletes them and what they did
 *   bulk     the ticked ones (ids[]), or all that match the list's filters (all=1, with q, tag, meeting…): add tags
 *            (tags[], newTags[]), take one off (untag), delete
 *   export   the list as it is filtered, as a spreadsheet (CSV)
 */
class ContactsController extends Controller
{
    public const PER_PAGE = 50;

    public function index(Request $request): View|Response
    {
        $user = $request->user();
        $filters = ContactSearch::filters($request);
        $stats = $filters['sort'] === 'score' || ContactSearch::byStats($filters) ? Engagement::stats($user->id, ContactSearch::scope($filters)) : null;
        $load = fn (Builder $q) => $q->with(['tags' => fn ($q) => $q->orderBy('name')])
            ->withCount(['activities as visits_count' => fn ($q) => $q->where('kind', 'joined')]);
        if ($filters['sort'] === 'score') {
            // the score isn't a column: the matching ids in its order, then the page of them
            $ids = ContactSearch::byScore($user->id, $filters, $stats);
            $page = LengthAwarePaginator::resolveCurrentPage();
            $slice = array_slice($ids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
            $rows = $load(CrmContact::forUser($user->id)->whereIntegerInRaw('id', $slice ?: [0]))->get()->sortBy(fn (CrmContact $c) => array_search((int) $c->id, $slice, true))->values();
            $contacts = (new LengthAwarePaginator($rows, count($ids), self::PER_PAGE, $page, ['path' => $request->url()]))->withQueryString();
        } else {
            $contacts = $load(ContactSearch::query($user->id, $filters, $stats))->paginate(self::PER_PAGE)->withQueryString();
        }
        $ids = $contacts->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $scores = $ids ? ($stats ?? Engagement::stats($user->id, ContactSearch::scope($filters) + ['contacts' => $ids])) : [];
        $roomIds = CrmActivity::where('user_id', $user->id)->whereNotNull('room_id')->distinct()->pluck('room_id');

        return LiveList::respond($request, view('contacts.index', [
            'contacts' => $contacts,
            'filters' => $filters,
            'scores' => array_intersect_key($scores, array_flip($ids)),
            'narrowed' => ContactSearch::narrowed($filters),
            'total' => CrmContact::forUser($user->id)->count(),
            'tags' => CrmTag::where('user_id', $user->id)->orderBy('name')->get(),
            'meetings' => MeetRoom::where('usersId', $user->id)->whereIn('id', $roomIds)->latest('id')->limit(300)->get(['id', 'title', 'mode', 'scheduledAt', 'delete_status']),
            'fields' => CrmField::where('user_id', $user->id)->orderBy('position')->orderBy('label')->get(),
        ]), 'contacts');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validateWithBag('contact', [
            'email' => ['required', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'max:50'],
            'tags.*' => ['integer'],
            'newTags' => ['nullable', 'array', 'max:20'],
            'newTags.*' => ['string', 'max:'.CrmTag::MAX_NAME],
        ], [
            'email.required' => 'Type their e-mail: it is how LemonJuice knows them again.',
            'email.email' => 'That e-mail doesn’t look right.',
        ]);
        $had = CrmContact::forUser($user->id)->where('email', mb_strtolower(trim($data['email'])))->exists();
        $contact = Crm::remember($user->id, $data, 'manual');
        if (! $contact) {
            return back()->withErrors(['email' => 'That e-mail doesn’t look right.'], 'contact')->withInput();
        }
        if (! empty($data['notes']) && trim((string) $contact->notes) === '') {
            $contact->forceFill(['notes' => trim($data['notes'])])->save();
        }
        Crm::addTags($contact, $this->tagIds($request, $user));

        return redirect()->route('contacts.show', $contact->id)->with('success', $had
            ? 'They were already in your contacts: what was new is added.'
            : 'Contact added.');
    }

    public function show(Request $request, int $contact): View
    {
        $user = $request->user();
        $model = $this->contact($request, $contact);
        $model->load(['tags' => fn ($q) => $q->orderBy('name')]);
        $kinds = CrmActivity::where('contact_id', $model->id)->selectRaw('kind, count(*) as n, sum(quantity) as q')->groupBy('kind')->get()->keyBy('kind');

        return view('contacts.show', [
            'contact' => $model,
            'fields' => CrmField::where('user_id', $user->id)->orderBy('position')->orderBy('label')->get(),
            'tags' => CrmTag::where('user_id', $user->id)->orderBy('name')->get(),
            'meetings' => Involvement::forContact($model),
            'counts' => [
                'meetings' => CrmActivity::where('contact_id', $model->id)->whereNotNull('room_id')->distinct()->count('room_id'),
                'visits' => (int) ($kinds['joined']->n ?? 0),
                'minutes' => intdiv((int) CrmActivity::where('contact_id', $model->id)->where('kind', 'joined')->sum('seconds') + 30, 60),
                'clicks' => (int) ($kinds['clicked_product']->n ?? 0) + (int) ($kinds['typed_code']->n ?? 0),
            ],
            'engagement' => Engagement::forContact($model),
            'paid' => Products::allowed($user),
        ]);
    }

    public function update(Request $request, int $contact): RedirectResponse
    {
        $user = $request->user();
        $model = $this->contact($request, $contact);
        $keys = CrmField::where('user_id', $user->id)->pluck('key')->all();
        $data = $request->validateWithBag('contact', [
            'email' => ['required', 'email', 'max:190', Rule::unique('crm_contacts', 'email')->where('user_id', $user->id)->ignore($model->id)],
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array', 'max:100'],
            'tags.*' => ['integer'],
            'newTags' => ['nullable', 'array', 'max:20'],
            'newTags.*' => ['string', 'max:'.CrmTag::MAX_NAME],
        ], [
            'email.unique' => 'Another of your contacts has that e-mail.',
            'email.email' => 'That e-mail doesn’t look right.',
        ]);
        $values = (array) $model->fields;
        foreach ((array) ($data['fields'] ?? []) as $key => $value) {
            if (in_array((string) $key, $keys, true)) {
                $value = trim((string) $value);
                if ($value === '') {
                    unset($values[$key]);
                } else {
                    $values[$key] = $value;
                }
            }
        }
        $model->forceFill([
            'email' => mb_strtolower(trim($data['email'])),
            'name' => trim((string) ($data['name'] ?? '')) ?: null,
            'phone' => trim((string) ($data['phone'] ?? '')) ?: null,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'fields' => $values ?: null,
        ])->save();
        if ($request->has('tagsSent')) {
            $wanted = $this->tagIds($request, $user);
            $model->tags()->detach(array_diff($model->tags()->pluck('crm_tags.id')->map(fn ($id) => (int) $id)->all(), $wanted));
            Crm::addTags($model, $wanted);
        }

        return redirect()->route('contacts.show', $model->id)->with('success', 'Saved.');
    }

    public function destroy(Request $request, int $contact): RedirectResponse
    {
        $model = $this->contact($request, $contact);
        self::forget(CrmContact::whereKey($model->id));

        return redirect()->route('contacts.index')->with('success', '“'.$model->displayName().'” and what they did are deleted.');
    }

    public function bulk(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', Rule::in(['tag', 'untag', 'delete'])],
            'ids' => ['nullable', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'all' => ['nullable', 'boolean'],
            'untag' => ['nullable', 'integer'],
            'tags' => ['nullable', 'array', 'max:50'],
            'tags.*' => ['integer'],
            'newTags' => ['nullable', 'array', 'max:20'],
            'newTags.*' => ['string', 'max:'.CrmTag::MAX_NAME],
        ]);
        $query = $request->boolean('all')
            ? ContactSearch::query($user->id, ContactSearch::filters($request))->reorder()
            : CrmContact::forUser($user->id)->whereIn('id', array_map('intval', (array) ($data['ids'] ?? [])));
        $ids = $query->pluck('crm_contacts.id')->map(fn ($id) => (int) $id)->all();
        $back = redirect()->route('contacts.index', $request->only(['q', 'tag', 'meeting', 'source', 'did', 'days', 'score', 'times', 'stage', 'sort']));
        if ($ids === []) {
            return $back->with('error', 'Tick the contacts first.');
        }
        $n = count($ids);
        $people = $n.' '.($n === 1 ? 'contact' : 'contacts');

        switch ($data['action']) {
            case 'tag':
                $tagIds = $this->tagIds($request, $user);
                if ($tagIds === []) {
                    return $back->with('error', 'Pick or make the tags to add.');
                }
                foreach (array_chunk($ids, 500) as $chunk) {
                    $have = DB::table('crm_contact_tag')->whereIn('contact_id', $chunk)->whereIn('tag_id', $tagIds)->get(['contact_id', 'tag_id'])
                        ->map(fn ($r) => $r->contact_id.':'.$r->tag_id)->all();
                    $rows = [];
                    foreach ($chunk as $contactId) {
                        foreach ($tagIds as $tagId) {
                            if (! in_array($contactId.':'.$tagId, $have, true)) {
                                $rows[] = ['contact_id' => $contactId, 'tag_id' => $tagId, 'auto' => false, 'room_id' => null, 'created_at' => now()];
                            }
                        }
                    }
                    DB::table('crm_contact_tag')->insert($rows);
                }

                return $back->with('success', 'Tagged '.$people.'.');

            case 'untag':
                $tag = CrmTag::where('user_id', $user->id)->find((int) ($data['untag'] ?? 0));
                if (! $tag) {
                    return $back->with('error', 'Pick the tag to take off.');
                }
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::table('crm_contact_tag')->where('tag_id', $tag->id)->whereIn('contact_id', $chunk)->delete();
                }

                return $back->with('success', '“'.$tag->name.'” taken off '.$people.'.');

            default:
                foreach (array_chunk($ids, 500) as $chunk) {
                    self::forget(CrmContact::forUser($user->id)->whereIn('id', $chunk));
                }

                return $back->with('success', 'Deleted '.$people.' and what they did.');
        }
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $filters = ContactSearch::filters($request);
        $query = ContactSearch::query($user->id, $filters)->with(['tags' => fn ($q) => $q->orderBy('name')]);
        // most engaged first: the ids in that order, 500 at a time
        $order = $filters['sort'] === 'score' ? ContactSearch::byScore($user->id, $filters) : null;
        $fields = CrmField::where('user_id', $user->id)->orderBy('position')->orderBy('label')->get(['key', 'label']);
        $name = 'contacts-'.now(MeetTime::HOME)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($query, $fields, $order, $user) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with ñ and é right
            fputcsv($out, array_merge(['E-mail', 'Name', 'Phone', 'Tags', 'Came from', 'First seen', 'Last seen', 'Notes'], $fields->pluck('label')->all()));
            $write = function ($contacts) use ($out, $fields) {
                foreach ($contacts as $c) {
                    $values = (array) $c->fields;
                    fputcsv($out, array_map([$this, 'cell'], array_merge([
                        $c->email, $c->name, $c->phone, $c->tags->pluck('name')->implode(', '), CrmContact::SOURCES[$c->source] ?? $c->source,
                        $c->first_seen_at?->timezone(MeetTime::HOME)->format('Y-m-d H:i'), $c->last_seen_at?->timezone(MeetTime::HOME)->format('Y-m-d H:i'), $c->notes,
                    ], $fields->map(fn ($f) => $values[$f->key] ?? '')->all())));
                }
            };
            if ($order === null) {
                $query->chunk(500, $write);
            } else {
                foreach (array_chunk($order, 500) as $chunk) {
                    $write(CrmContact::forUser($user->id)->whereIntegerInRaw('id', $chunk)->with(['tags' => fn ($q) => $q->orderBy('name')])->get()
                        ->sortBy(fn (CrmContact $c) => array_search((int) $c->id, $chunk, true)));
                }
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    /** A spreadsheet cell that can't run as a formula (CSV injection). */
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * Deletes contacts with their tags and what they did.
     *
     * @param  Builder<CrmContact>  $contacts
     */
    public static function forget($contacts): void
    {
        $ids = $contacts->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            CrmActivity::whereIn('contact_id', $chunk)->delete();
            DB::table('crm_contact_tag')->whereIn('contact_id', $chunk)->delete();
            CrmContact::whereIn('id', $chunk)->delete();
        }
    }

    /**
     * The tags a form picked (the account's own) and made (tags[], newTags[]).
     *
     * @return list<int>
     */
    private function tagIds(Request $request, User $user): array
    {
        $ids = CrmTag::where('user_id', $user->id)->whereIn('id', array_map('intval', array_filter((array) $request->input('tags', []), 'is_numeric')))->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ((array) $request->input('newTags', []) as $name) {
            if (is_string($name) && ($tag = Crm::tag($user->id, $name))) {
                $ids[] = (int) $tag->id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function contact(Request $request, int $id): CrmContact
    {
        return CrmContact::forUser($request->user()->id)->findOrFail($id);
    }
}
