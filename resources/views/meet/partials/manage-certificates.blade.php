{{-- A meeting's or webinar's Certificates tab (MeetCertificatesController; every plan): who gets one (on, the design,
     at least N minutes or N% of the time, e-mail them), the certificates given (open, send again, take back, print all),
     one given by hand, and certificates for a session that already ended. $room, $what, $certificates (forPage()).
     It is also a step of setting it up before it starts ($setup, $setupNext: MeetSetup). --}}
@php
    $cs = $certificates['settings'];
    $certErrors = $errors->getBag('certificates');
    $giveErrors = $errors->getBag('certificate');
    $given = $certificates['given'];
    $valid = $given->whereNull('revoked_at');
    $today = now(\App\Support\MeetTime::HOME)->format('Y-m-d');
    $was = fn (string $key) => $certErrors->any() ? old($key, $cs[$key]) : $cs[$key];
@endphp
<section id="certificates" x-show="tab === 'certificates'" x-cloak class="scroll-mt-24 space-y-6">
    @include('meet.partials.setup-steps', ['here' => 'certificates'])
    {{-- Who gets one --}}
    <x-ui.card>
        <form method="POST" action="{{ route('meetings.certificates', $room->id) }}" class="space-y-5"
            x-data="{ on: @js((bool) $was('on')), rule: @js($was('rule')) }" data-certificate-settings>
            @csrf
            @method('PUT')
            <div class="flex items-start gap-3">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-award class="size-5" /></span>
                <div class="min-w-0 flex-1">
                    <h2 class="text-base font-bold text-ink-900">Certificates of attendance</h2>
                    <p class="mt-0.5 text-sm text-ink-600">After each session, everyone who stayed long enough gets a certificate with their name, to print or save as a PDF. Free on every plan.</p>
                </div>
            </div>
            @if ($certErrors->any())
                <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $certErrors->first() }}</div>
            @endif

            @if ($certificates['designs']->isEmpty())
                <div class="flex flex-wrap items-center gap-3 rounded-xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200" data-no-designs>
                    <x-lucide-palette class="size-5 shrink-0" />
                    <p class="min-w-0 flex-1">First, make a certificate design. Start from a ready-made one: it takes a minute.</p>
                    <x-ui.button size="sm" icon="plus" :href="route('certificates.index')">Make a design</x-ui.button>
                </div>
            @else
                <label class="flex cursor-pointer items-center gap-3 rounded-xl bg-ink-50 px-4 py-3 ring-1 ring-ink-100">
                    <input type="hidden" name="on" value="0">
                    <input type="checkbox" name="on" value="1" class="checkbox" x-model="on" data-certificates-on>
                    <span class="text-sm font-semibold text-ink-900">Give certificates for this {{ $what }}</span>
                </label>

                <div class="grid gap-5 sm:grid-cols-2" :class="on ? '' : 'opacity-60'">
                    <div>
                        <label for="certDesign" class="field-label">Design</label>
                        <select id="certDesign" name="designId" class="field">
                            @foreach ($certificates['designs'] as $d)
                                <option value="{{ $d->id }}" @selected((int) ($was('designId') ?? $certificates['designs']->first()->id) === $d->id)>{{ $d->name }} · {{ \App\Services\Certificates\Certificates::paperLabel($d) }}</option>
                            @endforeach
                        </select>
                        <p class="field-hint"><a href="{{ route('certificates.index') }}" class="font-semibold text-brand-700 underline">See or change your designs</a></p>
                    </div>
                    <fieldset>
                        <legend class="field-label">Who gets one</legend>
                        <div class="space-y-2 text-sm text-ink-800">
                            <label class="flex flex-wrap items-center gap-2">
                                <input type="radio" name="rule" value="minutes" class="radio" x-model="rule">
                                Stayed at least
                                <input type="number" name="minutes" min="1" max="720" value="{{ $was('minutes') }}" class="field w-20 px-2 py-1.5" :disabled="rule !== 'minutes'" aria-label="Minutes">
                                minutes
                            </label>
                            <label class="flex flex-wrap items-center gap-2">
                                <input type="radio" name="rule" value="percent" class="radio" x-model="rule">
                                Stayed at least
                                <input type="number" name="percent" min="1" max="100" value="{{ $was('percent') }}" class="field w-20 px-2 py-1.5" :disabled="rule !== 'percent'" aria-label="Percent">
                                % of the time it ran
                            </label>
                        </div>
                    </fieldset>
                </div>
                <label class="flex items-start gap-3 text-sm text-ink-800">
                    <input type="hidden" name="email" value="0">
                    <input type="checkbox" name="email" value="1" class="checkbox mt-0.5" @checked($was('email'))>
                    <span><b>E-mail it to them.</b> <span class="text-ink-600">We use the e-mail from the join form, or their Meetly account. Everyone can also get theirs from you by link.</span></span>
                </label>
                <p class="text-xs text-ink-500">Only guests count: you and your co-hosts don’t get one. A session counts once it has ended for 3 minutes. Time in more than one visit adds up.</p>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="submit" class="btn {{ $setupNext('certificates') ? 'btn-light' : 'btn-primary' }}"><x-lucide-check class="size-4" /> Save</button>
                    @if ($nextStep = $setupNext('certificates'))
                        <button type="submit" name="next" value="{{ $nextStep }}" class="btn btn-primary" data-save-next>Save &amp; next: {{ $setup[$nextStep]['label'] }} <x-lucide-arrow-right class="size-4" /></button>
                    @endif
                </div>
            @endif
        </form>
    </x-ui.card>

    {{-- the last step of setting it up: start it, or back to the list --}}
    @include('meet.partials.setup-done', ['here' => 'certificates'])

    {{-- Given --}}
    <x-ui.card padding="p-0">
        <div class="flex flex-wrap items-center gap-3 border-b border-ink-100 px-5 py-4">
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-ink-900">Given <span class="text-ink-500">({{ $valid->count() }})</span></h2>
                <p class="text-sm text-ink-600">Each one has its own link and code, so anyone can check it is real.</p>
            </div>
            @if ($valid->isNotEmpty())
                @if ($certificates['days']->count() > 1)
                    {{-- the days to choose from open as a window, like every menu --}}
                    <button type="button" class="btn btn-light btn-sm" x-on:click="$dispatch('open-modal', 'print-one-day')" aria-haspopup="dialog"><x-lucide-calendar-days class="size-3.5" /> Print one day</button>
                    <x-ui.modal name="print-one-day" title="Print one day" max-width="sm:max-w-sm">
                        <p class="-mt-2 mb-3 text-sm text-ink-600">The certificates given on the day you pick open in a new tab, ready to print.</p>
                        <div class="grid gap-0.5">
                            @foreach ($certificates['days'] as $day => $count)
                                <a href="{{ route('meetings.certificates.print', ['room' => $room->id, 'date' => $day]) }}" target="_blank" rel="noopener" x-on:click="$dispatch('close-modal', 'print-one-day')" class="flex min-h-12 items-center justify-between gap-3 rounded-2xl px-3 py-2.5 text-[15px] font-semibold text-ink-700 hover:bg-ink-50">
                                    <span>{{ \Illuminate\Support\Carbon::parse($day)->format('D, M j, Y') }}</span><span class="text-sm font-medium text-ink-500">{{ $count }} {{ \Illuminate\Support\Str::plural('certificate', $count) }}</span>
                                </a>
                            @endforeach
                        </div>
                    </x-ui.modal>
                @endif
                <x-ui.button size="sm" icon="printer" :href="route('meetings.certificates.print', $room->id)" target="_blank" rel="noopener" data-print-all>Print all</x-ui.button>
            @endif
        </div>
        @if ($given->isEmpty())
            <p class="px-5 py-6 text-sm text-ink-600">None yet. They appear here after a session ends, or give one by hand below.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm" data-certificates>
                    <thead class="bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                        <tr>
                            <th class="px-5 py-3">Name</th>
                            <th class="px-5 py-3">Date</th>
                            <th class="px-5 py-3">Stayed</th>
                            <th class="px-5 py-3">E-mail</th>
                            <th class="px-5 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100">
                        @foreach ($given as $c)
                            <tr data-certificate="{{ $c->id }}" class="{{ $c->isRevoked() ? 'text-ink-400' : '' }}">
                                <td class="px-5 py-3">
                                    <span class="font-semibold {{ $c->isRevoked() ? 'line-through' : 'text-ink-900' }}">{{ $c->name }}</span>
                                    @if ($c->isRevoked())<x-ui.badge color="red" class="ml-1">Taken back</x-ui.badge>@endif
                                    <span class="block font-mono text-xs text-ink-500">{{ $c->code }}</span>
                                </td>
                                <td class="px-5 py-3 whitespace-nowrap">{{ $c->held_on->format('M j, Y') }}</td>
                                <td class="px-5 py-3 whitespace-nowrap">{{ $c->minutes ? \App\Services\Certificates\Certificates::duration($c->minutes) : '—' }}</td>
                                <td class="max-w-52 px-5 py-3">
                                    @if ($c->email)
                                        <span class="block truncate">{{ $c->email }}</span>
                                        <span class="text-xs {{ $c->emailed_at ? 'text-emerald-700' : 'text-ink-500' }}">{{ $c->emailed_at ? 'Sent ' . $c->emailed_at->timezone(\App\Support\MeetTime::HOME)->format('M j, g:i A') : 'Not sent' }}</span>
                                    @else
                                        <span class="text-xs text-ink-500">No e-mail</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex items-center justify-end gap-1">
                                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(@js($c->url()), 'Link copied')" title="Copy its link"><x-lucide-link class="size-3.5" /><span class="sr-only">Copy link</span></button>
                                        <a href="{{ $c->url() }}" target="_blank" rel="noopener" class="btn btn-ghost btn-sm" title="Open"><x-lucide-external-link class="size-3.5" /><span class="sr-only">Open</span></a>
                                        @unless ($c->isRevoked())
                                            @if ($c->email)
                                                <form method="POST" action="{{ route('meetings.certificates.send', [$room->id, $c->id]) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-ghost btn-sm" title="{{ $c->emailed_at ? 'Send again' : 'Send it' }}"><x-lucide-send class="size-3.5" /><span class="sr-only">Send</span></button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('meetings.certificates.revoke', [$room->id, $c->id]) }}" data-confirm="Take back {{ $c->name }}’s certificate?" data-confirm-body="Its page will say it is no longer valid. You can give a new one after." data-confirm-ok="Take it back">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-ghost btn-sm text-red-600" title="Take it back"><x-lucide-ban class="size-3.5" /><span class="sr-only">Take back</span></button>
                                            </form>
                                        @endunless
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>

    @if ($certificates['designs']->isNotEmpty())
        <div class="grid gap-6 xl:grid-cols-2">
            {{-- By hand --}}
            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Give one by hand</h2>
                <p class="mt-0.5 text-sm text-ink-600">For someone who joined on another device, or under another name.</p>
                @if (! $certificates['design'])
                    <p class="mt-3 text-sm text-amber-800">Pick a design above and save first.</p>
                @else
                    <form method="POST" action="{{ route('meetings.certificates.give', $room->id) }}" class="mt-4 space-y-3" data-give-certificate>
                        @csrf
                        @if ($giveErrors->any())
                            <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $giveErrors->first() }}</div>
                        @endif
                        <div>
                            <label for="giveName" class="field-label">Name on the certificate</label>
                            <input id="giveName" name="name" class="field" maxlength="120" required value="{{ $giveErrors->any() ? old('name') : '' }}">
                        </div>
                        <div class="grid gap-3 sm:grid-cols-[1fr_10rem]">
                            <div>
                                <label for="giveEmail" class="field-label">E-mail <span class="font-normal text-ink-500">(optional)</span></label>
                                <input id="giveEmail" name="email" type="email" class="field" maxlength="190" value="{{ $giveErrors->any() ? old('email') : '' }}">
                            </div>
                            <div>
                                <label for="giveDate" class="field-label">Date</label>
                                <input id="giveDate" name="date" type="date" class="field" required max="{{ $today }}" value="{{ $giveErrors->any() ? old('date', $today) : $today }}">
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <label class="flex items-center gap-2 text-sm text-ink-800"><input type="checkbox" name="send" value="1" class="checkbox" checked> E-mail it to them</label>
                            <button type="submit" class="btn btn-primary btn-sm"><x-lucide-award class="size-4" /> Give it</button>
                        </div>
                    </form>
                @endif
            </x-ui.card>

            {{-- Past sessions --}}
            <x-ui.card padding="p-0">
                <div class="px-5 pt-5 pb-3">
                    <h2 class="text-base font-bold text-ink-900">Sessions that ended</h2>
                    <p class="mt-0.5 text-sm text-ink-600">Give certificates for one now, as the rule above says ({{ mb_strtolower($certificates['ruleLabel']) }}). Nobody gets two for the same day.</p>
                </div>
                @if ($certificates['sessions']->isEmpty())
                    <p class="px-5 pb-5 text-sm text-ink-500">No sessions yet.</p>
                @else
                    <ul class="divide-y divide-ink-100 border-t border-ink-100" data-cert-sessions>
                        @foreach ($certificates['sessions'] as $s)
                            <li class="flex items-center justify-between gap-3 px-5 py-3">
                                <span class="min-w-0 text-sm">
                                    <span class="font-semibold text-ink-900">{{ $s->startedAt->copy()->timezone(\App\Support\MeetTime::HOME)->format('D, M j · g:i A') }}</span>
                                    <span class="block text-xs text-ink-500">{{ \App\Services\Certificates\Certificates::duration(max(1, intdiv((int) $s->startedAt->diffInSeconds($s->endedAt, true), 60))) }}@if ($s->peakPeople) · up to {{ $s->peakPeople }} people @endif @if ($s->certificatesAt) · certificates given @endif</span>
                                </span>
                                <form method="POST" action="{{ route('meetings.certificates.session', $room->id) }}" class="shrink-0">
                                    @csrf
                                    <input type="hidden" name="session" value="{{ $s->id }}">
                                    <button type="submit" class="btn btn-light btn-sm" @disabled(! $certificates['design'])><x-lucide-award class="size-3.5" /> {{ $s->certificatesAt ? 'Check again' : 'Give certificates' }}</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </div>
    @endif
</section>
