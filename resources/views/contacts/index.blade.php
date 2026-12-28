{{-- The contacts list (Contacts\ContactsController@index): search and filters (a tag, a meeting, where they came from,
     what they did, the period, the engagement band; the analytics page's funnel steps and "came N times" arrive as
     chips), sorting (most engaged first too), 50 a page, each with their engagement score; tick people (or all that match) to tag them, take a tag off or delete them;
     the spreadsheet of what is shown; import a spreadsheet (which column is what, in a window); add one by hand.
     Every choice opens as a window (meet-choices.js turns the selects into windows). --}}
@php
    use App\Models\CrmContact;
    use App\Models\CrmField;
    use App\Services\Crm\ContactSearch;
    use App\Services\Crm\Engagement;
    $keep = array_filter(['q' => $filters['q'], 'tag' => $filters['tag'], 'meeting' => $filters['meeting'], 'source' => $filters['source'], 'did' => $filters['did'], 'days' => $filters['days'], 'score' => $filters['score'], 'times' => $filters['times'], 'stage' => $filters['stage'], 'sort' => $filters['sort'] !== 'recent' ? $filters['sort'] : null]);
    $chips = array_filter(['times' => $filters['times'] ? ContactSearch::TIMES[$filters['times']] : null, 'stage' => $filters['stage'] ? 'Funnel: ' . mb_strtolower(ContactSearch::STAGES[$filters['stage']]) : null]);
    $tagClients = $tags->map->toClient()->all();
    $importErrors = $errors->getBag('import');
    $contactErrors = $errors->getBag('contact');
@endphp
<x-layouts.app title="Contacts" heading="Contacts" subheading="The people of your meetings, webinars and bookings, and what each one did.">
    <x-slot:actions>
        <button type="button" class="btn btn-ghost" x-on:click="$dispatch('open-modal', 'contacts-import')" data-contacts-import><x-lucide-import class="size-4" /> Import</button>
        <a href="{{ route('contacts.export', $keep) }}" class="btn btn-light" data-contacts-export data-keeps-query><x-lucide-file-down class="size-4" /> Spreadsheet</a>
        <button type="button" class="btn btn-primary" x-on:click="$dispatch('open-modal', 'contacts-add')" data-contacts-add><x-lucide-user-plus class="size-4" /> Add a contact</button>
    </x-slot:actions>

    <div class="space-y-6">
        @include('contacts.partials.tabs', ['current' => 'contacts'])

        @if ($total === 0)
            <x-ui.card data-contacts-empty>
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                    <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-lemon-100 text-lemon-800"><x-lucide-contact-round class="size-6" /></span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-lg font-bold text-ink-900">Your contacts fill in by themselves</h2>
                        <p class="mt-1 text-sm text-ink-600">Everyone who registers on a join form, books a time on your booking page or joins signed in to LemonJuice is saved here, tagged with the meeting or webinar they came to, with their answers. Then you see what each one did: when they came and left, what they clicked, their poll answers.</p>
                        <ul class="mt-3 space-y-1.5 text-sm text-ink-700">
                            <li class="flex gap-2"><x-lucide-clipboard-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> Turn on a meeting’s or webinar’s join form to save everyone who comes. Guests who only type a name can’t be saved: there is no e-mail to know them by.</li>
                            <li class="flex gap-2"><x-lucide-tags class="mt-0.5 size-4 shrink-0 text-brand-600" /> Each meeting’s Contacts step says which tags its people get, and where their answers go.</li>
                            <li class="flex gap-2"><x-lucide-import class="mt-0.5 size-4 shrink-0 text-brand-600" /> Already have a list? Import it from a spreadsheet.</li>
                        </ul>
                    </div>
                </div>
            </x-ui.card>
        @else
            <x-ui.live-list name="contacts" class="space-y-6">
                {{-- Search and filters: the list follows as one types or picks (in place: App\Support\LiveList); Show sends them without the script --}}
                <x-ui.card padding="p-4 sm:p-5">
                    <form method="GET" action="{{ route('contacts.index') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(4,minmax(0,1fr))]" data-live-form x-data="{ more: @js((bool) ($filters['tag'] || $filters['meeting'] || $filters['did'] || $filters['source'] || $filters['days'] || $filters['score'] || $chips || $filters['sort'] !== 'recent')) }" data-contacts-filters>
                        <div class="sm:col-span-2 lg:col-span-1">
                            <label for="ct-q" class="field-label">Search</label>
                            <div class="flex gap-2">
                                <input id="ct-q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name, e-mail or phone" autocomplete="off" data-live-search>
                                {{-- on a phone the filters fold away under this --}}
                                <button type="button" class="btn btn-light shrink-0 sm:hidden" x-on:click="more = ! more" :aria-expanded="more" data-contacts-more><x-lucide-sliders-horizontal class="size-4" /> Filters</button>
                            </div>
                        </div>
                        <div x-bind:class="{ 'max-sm:hidden': ! more }">
                            <label for="ct-tag" class="field-label">Tag</label>
                            <select id="ct-tag" name="tag" class="field">
                                <option value="">Any tag</option>
                                @foreach ($tags as $tag)
                                    <option value="{{ $tag->id }}" @selected($filters['tag'] === $tag->id)>{{ $tag->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div x-bind:class="{ 'max-sm:hidden': ! more }">
                            <label for="ct-meeting" class="field-label">Meeting or webinar</label>
                            <select id="ct-meeting" name="meeting" class="field">
                                <option value="">Any</option>
                                @foreach ($meetings as $m)
                                    <option value="{{ $m->id }}" @selected($filters['meeting'] === $m->id)>{{ $m->title }}{{ $m->scheduledAt ? ' · ' . $m->scheduledAt->format('M j') : '' }}{{ $m->delete_status !== 'active' ? ' (deleted)' : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div x-bind:class="{ 'max-sm:hidden': ! more }">
                            <label for="ct-did" class="field-label">What they did</label>
                            <select id="ct-did" name="did" class="field">
                                <option value="">Anything</option>
                                @foreach (ContactSearch::DID as $key => $label)
                                    <option value="{{ $key }}" @selected($filters['did'] === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div x-bind:class="{ 'max-sm:hidden': ! more }">
                            <label for="ct-source" class="field-label">Came from</label>
                            <select id="ct-source" name="source" class="field">
                                <option value="">Anywhere</option>
                                @foreach (CrmContact::SOURCES as $key => $label)
                                    <option value="{{ $key }}" @selected($filters['source'] === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="flex flex-wrap items-end justify-between gap-3 sm:col-span-2 lg:col-span-5">
                            <div class="grid w-full gap-3 sm:w-auto sm:grid-cols-3" x-bind:class="{ 'max-sm:hidden': ! more }">
                                <div class="sm:w-48">
                                    <label for="ct-days" class="field-label">When</label>
                                    <select id="ct-days" name="days" class="field">
                                        <option value="">Any time</option>
                                        @foreach (ContactSearch::DAYS as $key => $label)
                                            <option value="{{ $key }}" @selected($filters['days'] === $key)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="sm:w-48">
                                    <label for="ct-score" class="field-label">Engagement</label>
                                    <select id="ct-score" name="score" class="field">
                                        <option value="">Any score</option>
                                        @foreach (Engagement::BANDS as $key => [$label])
                                            @php([$lo, $hi] = Engagement::bandRange($key))
                                            <option value="{{ $key }}" @selected($filters['score'] === $key)>{{ $label }} ({{ $lo }}–{{ $hi }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="sm:w-48">
                                    <label for="ct-sort" class="field-label">Order</label>
                                    <select id="ct-sort" name="sort" class="field">
                                        @foreach (ContactSearch::SORTS as $key => $label)
                                            <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            @if ($chips)
                                <div class="flex w-full flex-wrap gap-2" data-contacts-chips>
                                    @foreach ($chips as $key => $label)
                                        <input type="hidden" name="{{ $key }}" value="{{ $filters[$key] }}">
                                        <a href="{{ route('contacts.index', array_diff_key($keep, [$key => true])) }}" class="inline-flex items-center gap-1.5 rounded-full bg-lemon-100 px-3 py-1 text-xs font-semibold text-ink-800 ring-1 ring-lemon-300 hover:bg-lemon-200" title="Show without this">{{ $label }} <x-lucide-x class="size-3.5" /></a>
                                    @endforeach
                                </div>
                            @endif
                            <div class="flex gap-2">
                                @if ($narrowed)<a href="{{ route('contacts.index') }}" class="btn btn-ghost">Clear</a>@endif
                                <x-ui.button type="submit" icon="search">Show</x-ui.button>
                            </div>
                        </div>
                    </form>
                </x-ui.card>

                {{-- The list, with what to do to the ticked ones --}}
                <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
                    @fragment('contacts')
                    <form method="POST" action="{{ route('contacts.bulk') }}" x-data="{ picked: [], all: false, page: @js($contacts->pluck('id')->all()) }" data-contacts-list>
                        @csrf
                        @foreach ($keep as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <template x-for="id in picked" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                        <input type="hidden" name="all" :value="all ? 1 : 0">

                        <x-ui.card padding="p-0">
                            <div class="flex flex-wrap items-center gap-3 px-5 pt-5 pb-3 sm:px-6">
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" class="checkbox" aria-label="Tick everyone on this page"
                                        :checked="page.length && page.every((id) => picked.includes(id))"
                                        x-on:change="picked = $event.target.checked ? [...new Set([...picked, ...page])] : picked.filter((id) => ! page.includes(id)); all = false">
                                </label>
                                <h2 class="min-w-0 flex-1 text-base font-bold text-ink-900">
                                    {{ number_format($contacts->total()) }} {{ \Illuminate\Support\Str::plural('contact', $contacts->total()) }}
                                    @if ($narrowed)<span class="font-medium text-ink-500">of {{ number_format($total) }}</span>@endif
                                </h2>
                                <div class="flex flex-wrap items-center gap-2" x-show="picked.length || all" x-cloak data-contacts-bulk>
                                    <span class="text-sm font-semibold text-ink-700" x-text="all ? @js('All ' . number_format($contacts->total()) . ' that match') : picked.length + ' ticked'"></span>
                                    @if ($contacts->total() > $contacts->count())
                                        <button type="button" class="text-sm font-semibold text-brand-700 hover:underline" x-show="! all" x-on:click="all = true">Tick all {{ number_format($contacts->total()) }}</button>
                                    @endif
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="$dispatch('open-modal', 'contacts-bulk-tag')"><x-lucide-tag class="size-3.5" /> Add tags</button>
                                    @if ($tags->isNotEmpty())
                                        <button type="button" class="btn btn-light btn-sm" x-on:click="$dispatch('open-modal', 'contacts-bulk-untag')"><x-lucide-x class="size-3.5" /> Take a tag off</button>
                                    @endif
                                    <button type="submit" name="action" value="delete" class="btn btn-ghost btn-sm text-red-600"
                                        data-confirm="Delete these contacts?" data-confirm-body="They and what they did in your meetings are deleted for good. Registrations, bookings and reports stay." data-confirm-ok="Delete"><x-lucide-trash-2 class="size-3.5" /> Delete</button>
                                </div>
                            </div>

                            @if ($contacts->isEmpty())
                                <p class="border-t border-ink-100 px-5 py-8 text-sm text-ink-500 sm:px-6">Nobody matches. <a href="{{ route('contacts.index') }}" class="font-semibold text-brand-700 hover:underline">Show everyone</a></p>
                            @else
                                <ul class="divide-y divide-ink-100 border-t border-ink-100" data-contacts-rows>
                                    @foreach ($contacts as $contact)
                                        <li class="flex items-start gap-3 px-5 py-3 hover:bg-ink-50 sm:px-6" data-contact="{{ $contact->id }}">
                                            <input type="checkbox" class="checkbox mt-2.5" value="{{ $contact->id }}" aria-label="Tick {{ $contact->displayName() }}"
                                                :checked="all || picked.includes({{ $contact->id }})" x-on:change="all = false; picked = $event.target.checked ? [...picked, {{ $contact->id }}] : picked.filter((id) => id !== {{ $contact->id }})">
                                            <a href="{{ route('contacts.show', $contact->id) }}" class="grid min-w-0 flex-1 gap-x-4 gap-y-1 md:grid-cols-[minmax(0,2fr)_minmax(0,2fr)_minmax(0,1fr)_8.5rem_7rem]">
                                                <span class="flex min-w-0 items-center gap-3">
                                                    <span class="grid size-9 shrink-0 place-items-center rounded-full bg-lemon-100 text-xs font-bold text-lemon-900">{{ $contact->initials() }}</span>
                                                    <span class="min-w-0">
                                                        <span class="block truncate font-semibold text-ink-900">{{ $contact->displayName() }}</span>
                                                        <span class="block truncate text-xs text-ink-500">{{ $contact->email }}</span>
                                                    </span>
                                                </span>
                                                <span class="flex min-w-0 flex-wrap items-center gap-1 md:py-1.5">
                                                    @foreach ($contact->tags->take(3) as $tag)
                                                        <x-crm.tag :tag="$tag" size="xs" />
                                                    @endforeach
                                                    @if ($contact->tags->count() > 3)<span class="text-xs font-semibold text-ink-500">+{{ $contact->tags->count() - 3 }}</span>@endif
                                                </span>
                                                <span class="text-xs text-ink-600 md:py-2">{{ CrmContact::SOURCES[$contact->source] ?? $contact->source }}@if ($contact->visits_count) · {{ $contact->visits_count }} {{ \Illuminate\Support\Str::plural('visit', $contact->visits_count) }}@endif</span>
                                                <span class="md:py-1.5"><x-crm.score :stats="$scores[$contact->id] ?? Engagement::blank()" /></span>
                                                <span class="text-xs text-ink-500 md:py-2 md:text-right">{{ $contact->last_seen_at?->diffForHumans() ?? '—' }}</span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                                <x-ui.pager :items="$contacts" noun="contact" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
                            @endif
                        </x-ui.card>

                        <x-ui.modal name="contacts-bulk-tag" title="Add tags" max-width="sm:max-w-md">
                            <p class="-mt-2 mb-3 text-sm text-ink-600">The tags go on every ticked contact.</p>
                            <x-crm.tag-picker :tags="$tagClients" inline />
                            <div class="mt-5 flex justify-end gap-2">
                                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'contacts-bulk-tag')">Cancel</button>
                                <button type="submit" name="action" value="tag" class="btn btn-primary" data-bulk-tag><x-lucide-check class="size-4" /> Add them</button>
                            </div>
                        </x-ui.modal>
                        @if ($tags->isNotEmpty())
                            <x-ui.modal name="contacts-bulk-untag" title="Take a tag off" max-width="sm:max-w-md">
                                {{-- not "tag": that is the list's tag filter, sent along for "all that match" --}}
                                <label for="ct-untag" class="field-label">Tag</label>
                                <select id="ct-untag" name="untag" class="field">
                                    @foreach ($tags as $tag)
                                        <option value="{{ $tag->id }}">{{ $tag->name }}</option>
                                    @endforeach
                                </select>
                                <div class="mt-5 flex justify-end gap-2">
                                    <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'contacts-bulk-untag')">Cancel</button>
                                    <button type="submit" name="action" value="untag" class="btn btn-primary"><x-lucide-check class="size-4" /> Take it off</button>
                                </div>
                            </x-ui.modal>
                        @endif
                    </form>
                    @endfragment
                </div>
            </x-ui.live-list>
        @endif
    </div>

    {{-- Add one by hand --}}
    <x-ui.modal name="contacts-add" title="Add a contact" max-width="sm:max-w-lg">
        <form method="POST" action="{{ route('contacts.store') }}" class="space-y-4" data-contacts-add-form>
            @csrf
            @if ($contactErrors->any())
                <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $contactErrors->first() }}</div>
            @endif
            <div>
                <label for="ca-email" class="field-label">E-mail</label>
                <input id="ca-email" name="email" type="email" class="field" maxlength="190" required value="{{ old('email') }}" placeholder="ana@example.com">
                <p class="field-hint">The e-mail is how LemonJuice knows them again: one already here gets what’s new.</p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="ca-name" class="field-label">Name</label>
                    <input id="ca-name" name="name" class="field" maxlength="120" value="{{ old('name') }}">
                </div>
                <div>
                    <label for="ca-phone" class="field-label">Phone</label>
                    <input id="ca-phone" name="phone" type="tel" class="field" maxlength="40" value="{{ old('phone') }}">
                </div>
            </div>
            <div>
                <p class="field-label">Tags</p>
                <x-crm.tag-picker :tags="$tagClients" inline />
            </div>
            <div>
                <label for="ca-notes" class="field-label">Notes</label>
                <textarea id="ca-notes" name="notes" rows="3" class="field" maxlength="5000">{{ old('notes') }}</textarea>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'contacts-add')">Cancel</button>
                <button type="submit" class="btn btn-primary"><x-lucide-user-plus class="size-4" /> Add</button>
            </div>
        </form>
    </x-ui.modal>

    {{-- Import a spreadsheet: the page reads its first lines, then asks what each column is --}}
    <x-ui.modal name="contacts-import" title="Import contacts" max-width="sm:max-w-2xl">
        <form method="POST" action="{{ route('contacts.import') }}" enctype="multipart/form-data" class="space-y-4" x-data="contactsImport(@js($fields->pluck('label', 'key')->all()))" data-contacts-import-form>
            @csrf
            @if ($importErrors->any())
                <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $importErrors->first() }}</div>
            @endif
            <p class="-mt-2 text-sm text-ink-600">A spreadsheet saved as CSV, with an e-mail column. People already here are brought up to date, never wiped.</p>
            <div>
                <label for="ci-file" class="field-label">File</label>
                <input id="ci-file" name="file" type="file" accept=".csv,text/csv" class="field" required x-on:change="read($event.target.files[0])">
            </div>
            <label class="flex items-center gap-2 text-sm text-ink-800">
                <input type="hidden" name="header" value="0">
                <input type="checkbox" name="header" value="1" class="checkbox" x-model="header" x-on:change="guess()"> The first row has the column names
            </label>
            <p class="text-sm text-red-600" x-show="problem" x-text="problem"></p>
            <p class="text-sm text-red-600" x-show="columns.length && ! columns.some((c) => c.to === 'email')" x-cloak>Say which column has the e-mails: it is how LemonJuice knows people again.</p>
            <div class="divide-y divide-ink-100 rounded-xl ring-1 ring-ink-100" x-show="columns.length" x-cloak data-import-columns>
                <template x-for="(col, i) in columns" :key="i">
                    <div class="grid gap-2 px-4 py-3 sm:grid-cols-2 sm:items-center">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-ink-900" x-text="col.name"></p>
                            <p class="truncate text-xs text-ink-500" x-text="col.sample || '(empty)'"></p>
                        </div>
                        <select class="field" :name="'map[' + i + ']'" x-model="col.to" :aria-label="'What “' + col.name + '” is'">
                            <option value="skip">Skip it</option>
                            <option value="email">E-mail</option>
                            <option value="name">Name</option>
                            <option value="phone">Phone</option>
                            <option value="tags">Tags (split by commas)</option>
                            <option value="notes">Notes</option>
                            <option value="new" x-text="'A new field: ' + col.name"></option>
                            <template x-for="(label, key) in fields" :key="key">
                                <option :value="'field:' + key" x-text="'Field: ' + label"></option>
                            </template>
                        </select>
                    </div>
                </template>
            </div>
            <div x-show="columns.length" x-cloak>
                <p class="field-label">Tag everyone imported</p>
                <x-crm.tag-picker :tags="$tagClients" inline />
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'contacts-import')">Cancel</button>
                <button type="submit" class="btn btn-primary" :disabled="! columns.some((c) => c.to === 'email')" data-import-go><x-lucide-import class="size-4" /> Import</button>
            </div>
        </form>
    </x-ui.modal>

    <x-slot:scripts>
        <script>
            /**
             * The import window: reads the first lines of the picked CSV (comma or semicolon, quotes) to show each
             * column with a sample, and guesses what it is from its name; the server reads the whole file.
             */
            window.contactsImport = (fields) => ({
                fields,
                header: true,
                rows: [],
                columns: [],
                problem: '',
                read(file) {
                    this.problem = '';
                    this.columns = [];
                    if (! file) return;
                    const reader = new FileReader();
                    reader.onload = () => {
                        const text = String(reader.result || '').replace(/^\uFEFF/, '');
                        const first = text.split(/\r?\n/, 1)[0] || '';
                        const sep = (first.match(/;/g) || []).length > (first.match(/,/g) || []).length ? ';' : ',';
                        this.rows = this.parse(text, sep, 4);
                        if (! this.rows.length) {
                            this.problem = 'That file looks empty.';
                            return;
                        }
                        this.guess();
                    };
                    reader.readAsText(file.slice(0, 65536));
                },
                parse(text, sep, max) {
                    const rows = [];
                    let row = [], cell = '', quoted = false;
                    for (let i = 0; i < text.length && rows.length < max; i++) {
                        const ch = text[i];
                        if (quoted) {
                            if (ch === '"' && text[i + 1] === '"') { cell += '"'; i++; }
                            else if (ch === '"') quoted = false;
                            else cell += ch;
                        } else if (ch === '"') quoted = true;
                        else if (ch === sep) { row.push(cell); cell = ''; }
                        else if (ch === '\n' || ch === '\r') {
                            if (ch === '\r' && text[i + 1] === '\n') i++;
                            row.push(cell); rows.push(row); row = []; cell = '';
                        } else cell += ch;
                    }
                    if ((cell !== '' || row.length) && rows.length < max) { row.push(cell); rows.push(row); }
                    return rows.filter((r) => r.some((c) => c.trim() !== ''));
                },
                guess() {
                    const names = this.header ? this.rows[0] || [] : [];
                    const body = this.header ? this.rows.slice(1) : this.rows;
                    const width = Math.max(0, ...this.rows.map((r) => r.length));
                    const taken = new Set();
                    this.columns = Array.from({ length: width }, (_, i) => {
                        const name = (names[i] || '').trim() || 'Column ' + (i + 1);
                        const sample = (body.find((r) => (r[i] || '').trim() !== '') || [])[i] || '';
                        const n = name.toLowerCase();
                        let to = 'new';
                        if (/e-?mail/.test(n) || (/@/.test(sample) && ! taken.has('email'))) to = 'email';
                        else if (/^(full )?name$|^pangalan$/.test(n)) to = 'name';
                        else if (/phone|mobile|cell|number/.test(n)) to = 'phone';
                        else if (/^tags?$|labels?/.test(n)) to = 'tags';
                        else if (/notes?|remarks?/.test(n)) to = 'notes';
                        else {
                            const key = Object.keys(this.fields).find((k) => this.fields[k].toLowerCase() === n);
                            if (key) to = 'field:' + key;
                        }
                        if (['email', 'name', 'phone', 'tags', 'notes'].includes(to)) {
                            if (taken.has(to)) to = 'skip';
                            taken.add(to);
                        }
                        return { name, sample: sample.trim(), to };
                    });
                },
            });
        </script>
        @if ($importErrors->any())
            <script>document.addEventListener('alpine:initialized', () => window.dispatchEvent(new CustomEvent('open-modal', { detail: 'contacts-import' })));</script>
        @endif
        @if ($contactErrors->any())
            <script>document.addEventListener('alpine:initialized', () => window.dispatchEvent(new CustomEvent('open-modal', { detail: 'contacts-add' })));</script>
        @endif
    </x-slot:scripts>
</x-layouts.app>
