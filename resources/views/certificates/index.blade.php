{{-- Certificates of attendance (every plan; CertificatesController@index): the account's designs, a new one from a
     ready-made design on any paper (or a custom size), and the certificates given lately. A meeting's own
     certificates (who gets one, the list, print all) are on its page, under Certificates. --}}
@php
    $designErrors = $errors->getBag('design');
    $paperGroups = [
        'Common' => ['a4', 'letter', 'long', 'legal'],
        'Bigger' => ['a3', 'b4', 'tabloid'],
        'Smaller' => ['a5', 'b5', 'halfletter', 'executive', 'a6'],
        'Other' => ['square', 'custom'],
    ];
@endphp
<x-layouts.app title="Certificates" heading="Certificates" subheading="Give a certificate of attendance to everyone who stayed long enough. Free on every plan.">
    <x-slot:head>
        @include('certificates.partials.assets')
    </x-slot:head>
    <x-slot:actions>
        @if ($canAdd)
            <x-ui.button icon="plus" x-data x-on:click="$dispatch('open-modal', 'new-design')" data-new-design>New design</x-ui.button>
        @endif
    </x-slot:actions>

    <div class="space-y-8">
        <x-ui.card>
            <h2 class="text-lg font-bold text-ink-900">How it works</h2>
            <ol class="mt-2 grid gap-3 text-sm text-ink-700 sm:grid-cols-3">
                <li class="flex gap-3"><span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand-50 text-sm font-extrabold text-brand-700">1</span><span><b class="text-ink-900">Make a design.</b> Start from a ready-made one, on the paper you print on. Change the words, colours and pictures, and add your signature.</span></li>
                <li class="flex gap-3"><span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand-50 text-sm font-extrabold text-brand-700">2</span><span><b class="text-ink-900">Turn it on for a meeting.</b> Open a meeting or webinar, go to <b>Certificates</b>, pick the design and how long people must stay.</span></li>
                <li class="flex gap-3"><span class="grid size-7 shrink-0 place-items-center rounded-full bg-brand-50 text-sm font-extrabold text-brand-700">3</span><span><b class="text-ink-900">They get it by themselves.</b> After each session, everyone who stayed long enough gets a link to print it or save it as a PDF. Anyone can check it is real.</span></li>
            </ol>
        </x-ui.card>

        <section aria-labelledby="designs-title">
            <h2 id="designs-title" class="mb-3 text-lg font-bold text-ink-900">Your designs</h2>
            @if ($designs->isEmpty())
                <x-ui.card class="text-center" data-no-designs>
                    <x-lucide-award class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                    <p class="mt-3 text-sm text-ink-600">No designs yet. Pick a ready-made one to start: it takes a minute.</p>
                    <x-ui.button class="mt-4" icon="plus" x-data x-on:click="$dispatch('open-modal', 'new-design')">New design</x-ui.button>
                </x-ui.card>
            @else
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($designs as $item)
                        @php($d = $item['model'])
                        <article class="flex flex-col overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100" data-design="{{ $d->id }}">
                            <a href="{{ route('certificates.designs.edit', $d->id) }}" class="grid place-items-center bg-ink-100/70 p-4" aria-label="Change {{ $d->name }}">
                                <div class="cert-box overflow-hidden rounded shadow-md ring-1 ring-ink-200" style="max-width: {{ $item['sheet']['w'] >= $item['sheet']['h'] ? '100%' : round(100 * $item['sheet']['w'] / $item['sheet']['h'] * 0.72, 2) . '%' }}">
                                    @include('certificates.partials.sheet', ['sheet' => $item['sheet'], 'scaled' => true])
                                </div>
                            </a>
                            <div class="flex items-start gap-3 px-5 pt-4">
                                <div class="min-w-0 flex-1">
                                    <h3 class="truncate text-base font-bold text-ink-900">{{ $d->name }}</h3>
                                    <p class="text-sm text-ink-500">{{ $item['paper'] }}</p>
                                </div>
                            </div>
                            <div class="mt-auto flex flex-wrap items-center gap-1 px-4 py-3">
                                <x-ui.button size="sm" icon="pencil" :href="route('certificates.designs.edit', $d->id)">Change</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" icon="eye" :href="route('certificates.designs.preview', $d->id)" target="_blank" rel="noopener">Preview</x-ui.button>
                                <span class="flex-1"></span>
                                <form method="POST" action="{{ route('certificates.designs.copy', $d->id) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-ghost btn-sm" title="Make a copy to change"><x-lucide-copy class="size-3.5" /><span class="sr-only">Copy</span></button>
                                </form>
                                <form method="POST" action="{{ route('certificates.designs.destroy', $d->id) }}" data-confirm="Delete “{{ $d->name }}”?" data-confirm-body="Certificates already given with it stay as they are." data-confirm-ok="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost btn-sm text-red-600" title="Delete"><x-lucide-trash-2 class="size-3.5" /><span class="sr-only">Delete</span></button>
                                </form>
                            </div>
                        </article>
                    @endforeach
                </div>
                @unless ($canAdd)
                    <p class="mt-3 text-sm text-ink-500">You have {{ \App\Models\CertificateDesign::MAX_PER_ACCOUNT }} designs, the most one account can keep. Delete one to make another.</p>
                @endunless
            @endif
        </section>

        <section aria-labelledby="given-title">
            <x-ui.live-list name="given">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 id="given-title" class="text-lg font-bold text-ink-900">Certificates given @if ($given->total() > 0)<span class="font-semibold text-ink-500">({{ number_format($given->total()) }})</span>@endif</h2>
                    @if ($anyGiven)
                        <form method="GET" action="{{ route('certificates.index') }}" class="w-full sm:w-72" role="search" data-live-form>
                            <x-ui.list-search :value="$search" placeholder="Search by name, meeting or code" label="Search certificates given" />
                        </form>
                    @endif
                </div>
                <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
                    @fragment('given')
                        @if ($given->isEmpty() && $search !== '')
                            <x-ui.card data-no-match>
                                <p class="text-sm text-ink-600">No certificates match “{{ $search }}”. <a href="{{ route('certificates.index') }}" class="font-semibold text-brand-700 hover:underline" x-on:click.prevent="clearSearch()">Clear the search</a></p>
                                <p class="sr-only" data-list-status>No certificates match.</p>
                            </x-ui.card>
                        @elseif ($given->isEmpty())
                            <x-ui.card>
                                <p class="text-sm text-ink-600">None yet. Turn certificates on in a meeting or webinar (its page › Certificates), and they appear here after it ends.</p>
                            </x-ui.card>
                        @else
                            <x-ui.card padding="p-0" class="overflow-hidden">
                                <div class="relative overflow-x-auto">
                                    <table class="w-full text-left text-sm" data-recent-certificates>
                                        <thead class="bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                                            <tr>
                                                <th class="px-5 py-3">Name</th>
                                                <th class="px-5 py-3">For</th>
                                                <th class="px-5 py-3">Date</th>
                                                <th class="px-5 py-3">Code</th>
                                                <th class="px-5 py-3"><span class="sr-only">Open</span></th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-ink-100">
                                            @foreach ($given as $c)
                                                <tr>
                                                    <td class="px-5 py-3 font-semibold text-ink-900">{{ $c->name }}@if ($c->isRevoked()) <x-ui.badge color="red" class="ml-1">Taken back</x-ui.badge>@endif</td>
                                                    <td class="max-w-56 truncate px-5 py-3 text-ink-600">
                                                        @if ($c->room_id)<a href="{{ route('meetings.show', $c->room_id) }}#certificates" class="hover:underline">{{ $c->event }}</a>@else{{ $c->event }}@endif
                                                    </td>
                                                    <td class="px-5 py-3 whitespace-nowrap text-ink-600">{{ $c->held_on->format('M j, Y') }}</td>
                                                    <td class="px-5 py-3 font-mono text-xs whitespace-nowrap text-ink-600">{{ $c->code }}</td>
                                                    <td class="px-5 py-3 text-right"><a href="{{ $c->url() }}" target="_blank" rel="noopener" class="btn btn-ghost btn-sm"><x-lucide-external-link class="size-3.5" /> Open</a></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <x-ui.pager :items="$given" noun="certificate" class="border-t border-ink-100 px-5 py-3" />
                            </x-ui.card>
                        @endif
                    @endfragment
                </div>
            </x-ui.live-list>
        </section>
    </div>

    {{-- A new design: a ready-made one, then the paper --}}
    <x-ui.modal name="new-design" title="New certificate design" max-width="max-w-4xl">
        <form method="POST" action="{{ route('certificates.designs.store') }}" class="space-y-5"
            x-data="{
                template: @js(old('template', 'classic-gold')),
                paper: @js(old('paper', 'a4')),
                orientation: @js(old('orientation', 'landscape')),
                unit: @js(old('unit', 'mm')),
                width: @js(old('width', '200')),
                height: @js(old('height', '150')),
                pick(key, orientation) { this.template = key; if (this.paper !== 'custom') this.orientation = orientation; },
            }"
            @if ($designErrors->any()) x-init="$nextTick(() => $dispatch('open-modal', 'new-design'))" @endif>
            @csrf
            @if ($designErrors->any())
                <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $designErrors->first() }}</div>
            @endif
            <fieldset>
                <legend class="text-sm font-bold text-ink-900">1. Pick a design to start from</legend>
                <p class="text-sm text-ink-500">You can change everything on it after.</p>
                <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                    @foreach ($templates as $t)
                        <label class="group cursor-pointer rounded-2xl p-2 ring-2 transition" :class="template === @js($t['key']) ? 'ring-brand-500 bg-brand-50' : 'ring-transparent hover:bg-ink-50'" data-template="{{ $t['key'] }}">
                            <input type="radio" name="template" value="{{ $t['key'] }}" class="sr-only" x-model="template" x-on:change="pick(@js($t['key']), @js($t['orientation']))">
                            <span class="grid h-28 place-items-center">
                                <span class="cert-box block overflow-hidden rounded-sm shadow ring-1 ring-ink-200" style="width: {{ $t['orientation'] === 'portrait' ? '52%' : '100%' }}">
                                    @include('certificates.partials.sheet', ['sheet' => $t['sheet'], 'scaled' => true])
                                </span>
                            </span>
                            <span class="mt-2 block text-center text-xs font-semibold text-ink-700">{{ $t['name'] }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <fieldset class="grid gap-4 sm:grid-cols-2">
                <legend class="mb-2 text-sm font-bold text-ink-900 sm:col-span-2">2. The paper you print on</legend>
                <div>
                    <label for="newPaper" class="field-label">Paper size</label>
                    <select id="newPaper" name="paper" class="field" x-model="paper">
                        @foreach ($paperGroups as $group => $keys)
                            <optgroup label="{{ $group }}">
                                @foreach ($keys as $key)
                                    @php([$label, $short, $long] = $papers[$key])
                                    <option value="{{ $key }}">{{ $label }}{{ $key !== 'custom' && ! str_contains($label, '×') ? ' (' . rtrim(rtrim(number_format($short, 1), '0'), '.') . ' × ' . rtrim(rtrim(number_format($long, 1), '0'), '.') . ' mm)' : '' }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div x-show="paper !== 'custom'">
                    <span class="field-label">Which way</span>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (['landscape' => ['Lying down', 'rectangle-horizontal'], 'portrait' => ['Standing up', 'rectangle-vertical']] as $value => [$label, $icon])
                            <label class="flex cursor-pointer items-center justify-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold ring-1 transition" :class="orientation === @js($value) ? 'bg-brand-50 text-brand-700 ring-brand-300' : 'text-ink-700 ring-ink-200 hover:bg-ink-50'">
                                <input type="radio" name="orientation" value="{{ $value }}" class="sr-only" x-model="orientation">
                                <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </div>
                <template x-if="paper === 'custom'">
                    <div class="grid grid-cols-3 gap-2">
                        <input type="hidden" name="orientation" :value="Number(width) >= Number(height) ? 'landscape' : 'portrait'">
                        <div>
                            <label for="newWidth" class="field-label">Width</label>
                            <input id="newWidth" name="width" type="number" step="0.1" min="1" class="field" x-model="width" required>
                        </div>
                        <div>
                            <label for="newHeight" class="field-label">Height</label>
                            <input id="newHeight" name="height" type="number" step="0.1" min="1" class="field" x-model="height" required>
                        </div>
                        <div>
                            <label for="newUnit" class="field-label">In</label>
                            <select id="newUnit" name="unit" class="field" x-model="unit">
                                <option value="mm">mm</option>
                                <option value="in">inches</option>
                            </select>
                        </div>
                        <p class="col-span-3 text-xs text-ink-500">From {{ \App\Services\Certificates\Certificates::MIN_MM }} mm (2 in) to {{ \App\Services\Certificates\Certificates::MAX_MM }} mm (23.6 in) each way.</p>
                    </div>
                </template>
            </fieldset>

            <div class="flex flex-col-reverse gap-2 border-t border-ink-100 pt-4 sm:flex-row sm:justify-end">
                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'new-design')">Cancel</button>
                <button type="submit" class="btn btn-primary"><x-lucide-arrow-right class="size-4" /> Make it</button>
            </div>
        </form>
    </x-ui.modal>
</x-layouts.app>
