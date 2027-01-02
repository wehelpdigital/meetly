{{-- A booking page (/book/{slug}, PublicBookingController@show), in the host's brand. The visitor's browser asks for
     the free times of the month shown (book.slots: UTC ms, worked out in the host's time zone) and shows them in the
     visitor's own time zone, which they can change in a searchable picker; then the form. The host gets the booking
     in their time.
     It fits the window (guest-page fit): on a computer the card's two sides scroll inside when they must and the free
     times fill the calendar's height; on a phone the calendar and the day's times take turns (dayOpen), the times
     scroll in the space left, and only the details form scrolls the card. --}}
@php
    $hasErrors = $errors->any();
    $startError = $errors->first('start');
    $fieldRing = 'focus:ring-(--brand)';
    $errorRing = 'ring-red-300 bg-red-50/40';
@endphp
<x-layouts.guest-page :title="'Book ' . $page->title" :brand="$brand" width="max-w-5xl" fit :description="'Book a ' . $lengthLabel . ' ' . $page->title . ' with ' . $hostName . '.'">
    <div class="card flex max-h-full min-h-0 flex-col overflow-hidden p-0"
        x-data="booker(@js([
            'slotsUrl' => route('book.slots', $page->slug),
            'hostTz' => $page->zone(),
            'hostName' => $hostName,
            'zones' => $zones,
            'duration' => $page->durationMinutes,
            'maxDaysAhead' => $page->maxDaysAhead,
            'oldStart' => old('start') ? (int) old('start') : null,
            'oldTz' => old('tz'),
            'showForm' => $hasErrors && ! $startError && old('start'),
        ]))">
        <div class="h-1.5 shrink-0 bg-(--brand)"></div>
        {{-- Phones and tablets: one column that scrolls when it must. Computers: two sides, each scrolling inside. --}}
        <div class="flex min-h-0 flex-col overflow-y-auto overscroll-contain lg:flex-row lg:overflow-hidden" x-ref="scroller">
            {{-- About the meeting, and the time picked --}}
            <aside class="shrink-0 border-b border-ink-100 p-5 sm:p-8 max-md:shorter:p-4 lg:w-[19rem] lg:overflow-y-auto lg:border-r lg:border-b-0 short:lg:p-6 shorter:lg:p-5">
                <p class="text-sm font-semibold text-ink-500">{{ $hostName }}</p>
                <h1 class="mt-1 text-xl leading-tight font-extrabold tracking-tight text-ink-900 sm:text-2xl">{{ $page->title }}</h1>
                <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-1.5 text-sm text-ink-700 md:mt-5 md:block md:space-y-3 shorter:lg:mt-4">
                    <li class="flex items-center gap-2 md:gap-3">
                        <span class="grid size-6 shrink-0 place-items-center rounded-lg bg-(--brand)/10 text-(--brand-text) md:size-8 dark:text-(--brand-text-dark)"><x-lucide-clock class="size-3.5 md:size-4" /></span>
                        {{ $lengthLabel }}
                    </li>
                    <li class="flex items-center gap-2 md:gap-3">
                        <span class="grid size-6 shrink-0 place-items-center rounded-lg bg-(--brand)/10 text-(--brand-text) md:size-8 dark:text-(--brand-text-dark)"><x-lucide-video class="size-3.5 md:size-4" /></span>
                        <span>Online meeting<span class="max-[380px]:hidden">, link by e-mail</span></span>
                    </li>
                </ul>
                @if ($page->description)
                    {{-- three lines on a phone, the rest behind Read more --}}
                    <div class="mt-3 border-t border-ink-100 pt-3 md:mt-5 md:pt-5" x-data="{ wholeText: false }">
                        <p class="text-sm leading-6 whitespace-pre-line text-ink-700" :class="wholeText || 'max-md:line-clamp-3'">{{ $page->description }}</p>
                        @if (mb_strlen($page->description) > 110 || substr_count($page->description, "\n") >= 2)
                            <button type="button" class="mt-1 text-xs font-semibold text-ink-700 underline-offset-2 hover:underline md:hidden" x-on:click="wholeText = ! wholeText" x-text="wholeText ? 'Show less' : 'Read more'">Read more</button>
                        @endif
                    </div>
                @endif

                {{-- The time picked (on a phone only with the form, so the calendar keeps its room) --}}
                <div class="mt-5 rounded-2xl bg-(--brand)/[0.07] p-4 ring-1 ring-(--brand)/20 md:mt-6" :class="step !== 'form' && 'max-md:hidden'" x-show="start" x-cloak data-picked>
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Your time</p>
                        <button type="button" class="-my-1 rounded-lg px-2 py-1 text-xs font-semibold text-ink-700 hover:bg-white hover:text-ink-900" x-show="step === 'form'" x-on:click="back()">Change</button>
                    </div>
                    <p class="mt-2.5 flex items-start gap-2.5 text-sm font-bold text-ink-900">
                        <x-lucide-calendar-days class="mt-0.5 size-4 shrink-0 text-(--brand-text) dark:text-(--brand-text-dark)" />
                        <span x-text="start && dayLabel(ymd(start))"></span>
                    </p>
                    <p class="mt-1.5 flex items-start gap-2.5 text-sm text-ink-800">
                        <x-lucide-clock class="mt-0.5 size-4 shrink-0 text-(--brand-text) dark:text-(--brand-text-dark)" />
                        <span><span class="font-semibold whitespace-nowrap" x-text="start && rangeLabel(start)"></span> <span class="whitespace-nowrap text-ink-500" x-text="zoneShort(tz)"></span></span>
                    </p>
                    <p class="mt-3 border-t border-(--brand)/15 pt-3 text-xs leading-5 text-ink-600" x-show="tz !== cfg.hostTz">
                        That’s <strong class="font-semibold text-ink-800" x-text="start && hostLabel(start)"></strong> for {{ $hostName }}.
                    </p>
                </div>
            </aside>

            <section class="min-w-0 p-5 max-md:flex max-md:flex-col sm:p-8 max-md:shorter:p-4 lg:flex-1 lg:overflow-y-auto short:lg:p-6 shorter:lg:p-5" :class="step === 'pick' ? 'max-md:min-h-0 max-md:flex-1' : 'max-md:shrink-0'" x-ref="panel">
                {{-- Where the visitor is: 1. a time, 2. their details --}}
                <ol class="mb-4 flex shrink-0 items-center gap-3 text-xs font-semibold text-ink-500 sm:mb-6 short:lg:mb-4 shorter:mb-3" aria-label="Steps">
                    <li class="flex items-center gap-2" :class="step === 'pick' && 'text-ink-900'">
                        <span class="grid size-6 place-items-center rounded-full text-[11px]" :class="step === 'pick' ? 'bg-(--brand) text-(--brand-ink)' : 'bg-(--brand)/15 text-ink-800'">
                            <span x-show="step === 'pick'">1</span><x-lucide-check class="size-3.5" x-show="step !== 'pick'" x-cloak />
                        </span>
                        Date &amp; time
                    </li>
                    <li class="h-px w-8 bg-ink-200" aria-hidden="true"></li>
                    <li class="flex items-center gap-2" :class="step === 'form' && 'text-ink-900'">
                        <span class="grid size-6 place-items-center rounded-full text-[11px]" :class="step === 'form' ? 'bg-(--brand) text-(--brand-ink)' : 'bg-ink-100 text-ink-500'">2</span>
                        Your details
                    </li>
                </ol>

                {{-- 1. Pick a day and a time --}}
                <div class="max-md:flex max-md:min-h-0 max-md:flex-1 max-md:flex-col" x-show="step === 'pick'" x-ref="picker">
                    @if ($startError)
                        <p class="mb-5 flex shrink-0 items-start gap-2 rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800 ring-1 ring-red-200" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" /> {{ $startError }}</p>
                    @endif
                    {{-- the calendar, the time zone under it, the day's times beside both; on a phone the calendar, then the time zone and the times --}}
                    <div class="max-md:flex max-md:min-h-0 max-md:flex-1 max-md:flex-col md:grid md:grid-cols-[minmax(0,1fr)_14.5rem] md:gap-x-8 md:gap-y-5 shorter:md:gap-y-3">
                        <div class="md:col-start-1 md:row-start-1" :class="dayOpen && 'max-md:hidden'">
                            <div class="flex items-center justify-between gap-3">
                                <h2 class="text-lg font-bold text-ink-900" x-text="monthLabel"></h2>
                                <div class="flex gap-1.5">
                                    <button type="button" class="grid size-9 place-items-center rounded-full text-ink-700 ring-1 ring-ink-200 transition hover:bg-ink-50 hover:ring-ink-300 disabled:opacity-35 disabled:hover:bg-transparent" x-on:click="shift(-1)" :disabled="!canPrev" aria-label="Previous month"><x-lucide-chevron-left class="size-4" /></button>
                                    <button type="button" class="grid size-9 place-items-center rounded-full text-ink-700 ring-1 ring-ink-200 transition hover:bg-ink-50 hover:ring-ink-300 disabled:opacity-35 disabled:hover:bg-transparent" x-on:click="shift(1)" :disabled="!canNext" aria-label="Next month"><x-lucide-chevron-right class="size-4" /></button>
                                </div>
                            </div>
                            <div class="mt-3 grid grid-cols-7 text-center text-[11px] font-bold tracking-wide text-ink-500 uppercase sm:mt-4 shorter:mt-2">
                                <span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span>
                            </div>
                            <div class="mt-2 grid grid-cols-7 gap-y-1.5 transition-opacity shorter:gap-y-1" :class="loading && 'pointer-events-none opacity-40'">
                                <template x-for="(cell, i) in cells" :key="year + '-' + month + '-' + i">
                                    <div class="flex justify-center">
                                        <template x-if="cell">
                                            <button type="button" class="relative grid size-10 place-items-center rounded-full text-sm transition sm:size-11 short:size-10 shorter:size-9"
                                                :data-day="cell.date"
                                                :disabled="!days[cell.date]"
                                                :class="day === cell.date ? 'bg-(--brand) font-bold text-(--brand-ink) shadow-lift' : (days[cell.date] ? 'bg-(--brand)/10 font-bold text-ink-900 hover:bg-(--brand)/20' : 'text-ink-300')"
                                                :aria-label="dayLabel(cell.date) + (days[cell.date] ? ', ' + days[cell.date].length + ' free times' : ', no free times')" :aria-pressed="day === cell.date"
                                                x-on:click="pickDay(cell.date)">
                                                <span x-text="cell.n"></span>
                                                <span class="absolute bottom-1.5 size-1 rounded-full shorter:bottom-1" x-show="cell.date === today" :class="day === cell.date ? 'bg-(--brand-ink)' : 'bg-ink-400'"></span>
                                            </button>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            {{-- no free times this month: here on a phone, beside the calendar (in the times' place) on bigger screens --}}
                            <div class="mt-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl bg-ink-50 px-4 py-3 text-sm text-ink-600 md:hidden" x-show="!loading && !hasAny && !error" x-cloak>
                                <x-lucide-calendar-x class="size-4 shrink-0 text-ink-400" />
                                <span class="flex-1">No free times in <span x-text="monthName"></span>.</span>
                                <button type="button" class="font-semibold text-ink-900 underline-offset-2 hover:underline" x-show="canNext" x-on:click="shift(1)">See the next month <span aria-hidden="true">→</span></button>
                            </div>
                            <p class="mt-4 flex items-start gap-2 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200" x-show="error" x-cloak role="alert">
                                <x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" />
                                <span class="flex-1" x-text="error"></span>
                                <button type="button" class="font-semibold underline-offset-2 hover:underline" x-on:click="load().then(() => firstDay())">Try again</button>
                            </p>
                        </div>

                        {{-- The visitor's time zone: a button that opens the picker --}}
                        <div class="shrink-0 max-md:order-2 max-md:mt-4 md:col-start-1 md:row-start-2" :class="! dayOpen && 'max-md:hidden'">
                            <p class="field-label" id="bk-tz-label">Times are shown in</p>
                            <button type="button" id="bk-tz" class="group flex w-full items-center gap-3 rounded-xl bg-white px-3.5 py-2.5 text-left text-sm ring-1 ring-ink-200 transition hover:ring-(--brand)/60 focus-visible:ring-2 focus-visible:ring-(--brand) focus-visible:outline-none"
                                aria-labelledby="bk-tz-label bk-tz" aria-haspopup="dialog" x-on:click="openZones()">
                                <x-lucide-globe class="size-4 shrink-0 text-(--brand-text) dark:text-(--brand-text-dark)" />
                                <span class="min-w-0 flex-1 truncate"><span class="font-semibold text-ink-900" x-text="zoneCity(tz)"></span> <span class="text-ink-500" x-text="zoneShort(tz) + ' · ' + nowIn(tz)"></span></span>
                                <span class="shrink-0 text-xs font-semibold text-ink-500 group-hover:text-ink-900">Change</span>
                            </button>
                            <p class="field-hint max-md:hidden">We used your device’s time zone. {{ $hostName }} gets the booking in theirs.</p>
                        </div>

                        {{-- The free times of the day picked: as tall as the calendar beside them, scrolling inside --}}
                        <div class="min-w-0 max-md:order-1 max-md:flex max-md:min-h-0 max-md:flex-1 max-md:flex-col md:relative md:col-start-2 md:row-span-2 md:row-start-1" :class="! dayOpen && 'max-md:hidden'">
                            <div class="max-md:flex max-md:min-h-0 max-md:flex-1 max-md:flex-col md:absolute md:inset-0 md:flex md:flex-col">
                                <div class="flex shrink-0 items-center justify-between gap-2">
                                    <button type="button" class="-my-1 -ml-2 grid size-8 shrink-0 place-items-center rounded-full text-ink-700 hover:bg-ink-50 md:hidden" x-on:click="dayOpen = false" aria-label="Back to the calendar"><x-lucide-chevron-left class="size-5" /></button>
                                    <p class="min-w-0 flex-1 truncate text-sm font-bold text-ink-900" x-text="day ? dayLabel(day) : (! loading && ! hasAny && ! error ? 'Free times' : 'Pick a day')"></p>
                                    <p class="shrink-0 text-xs text-ink-500" x-show="day && times.length" x-text="times.length === 1 ? '1 time' : times.length + ' times'"></p>
                                </div>
                                <div class="relative mt-3 max-md:flex max-md:min-h-0 max-md:flex-1 max-md:flex-col md:flex md:min-h-0 md:flex-1 md:flex-col">
                                    <div class="-mx-1 min-h-0 flex-1 overflow-y-auto px-1 py-1" x-ref="list" x-on:scroll.passive="edges()"
                                        :class="{ '[mask-image:linear-gradient(to_bottom,#000_82%,transparent)]': more.below && !more.above, '[mask-image:linear-gradient(to_bottom,transparent,#000_14%,#000_82%,transparent)]': more.below && more.above, '[mask-image:linear-gradient(to_bottom,transparent,#000_14%)]': more.above && !more.below }">
                                        {{-- loading: a few grey pills --}}
                                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-1" x-show="loading" aria-hidden="true">
                                            <template x-for="n in 6" :key="n"><div class="h-11 animate-pulse rounded-xl bg-ink-100"></div></template>
                                        </div>
                                        <div class="rounded-xl border border-dashed border-ink-200 px-4 py-8 text-center text-sm text-ink-500" x-show="!loading && !day && (hasAny || error)" x-cloak>
                                            <x-lucide-calendar-days class="mx-auto mb-2 size-5 text-ink-300" aria-hidden="true" />
                                            Pick a day to see its free times.
                                        </div>
                                        <div class="rounded-xl bg-ink-50 px-4 py-8 text-center text-sm text-ink-600 max-md:hidden" x-show="!loading && !hasAny && !error" x-cloak>
                                            <x-lucide-calendar-x class="mx-auto mb-2 size-5 text-ink-400" aria-hidden="true" />
                                            No free times in <span x-text="monthName"></span>.
                                            <button type="button" class="mt-2 block w-full font-semibold text-ink-900 underline-offset-2 hover:underline" x-show="canNext" x-on:click="shift(1)">See the next month <span aria-hidden="true">→</span></button>
                                        </div>
                                        <template x-for="group in groups" :key="group.label">
                                            <div class="mb-4 last:mb-0" x-show="!loading">
                                                <p class="mb-2 text-[11px] font-bold tracking-wide text-ink-500 uppercase" x-show="groups.length > 1" x-text="group.label"></p>
                                                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-1">
                                                    <template x-for="ms in group.times" :key="ms">
                                                        <button type="button" data-slot
                                                            class="h-11 rounded-xl text-sm font-semibold whitespace-nowrap ring-1 transition"
                                                            :class="start === ms ? 'bg-(--brand) text-(--brand-ink) ring-(--brand)' : 'bg-white text-ink-900 ring-ink-200 hover:bg-(--brand)/5 hover:ring-2 hover:ring-(--brand)'"
                                                            :aria-label="'Book ' + dayLabel(day) + ' at ' + timeLabel(ms)"
                                                            x-on:click="choose(ms)" x-text="timeLabel(ms)"></button>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- 2. Who's booking --}}
                <form method="POST" action="{{ route('book.store', $page->slug) }}" class="space-y-5 short:lg:space-y-4" novalidate x-show="step === 'form'" x-cloak x-on:submit="busy = true">
                    @csrf
                    <input type="hidden" name="start" :value="start">
                    <input type="hidden" name="tz" :value="tz">
                    <div class="absolute -left-[9999px]" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-lg font-bold text-ink-900">Your details</h2>
                        <button type="button" class="btn btn-ghost btn-sm -mr-2" x-on:click="back()"><x-lucide-arrow-left class="size-4" /> Pick another time</button>
                    </div>

                    @if ($hasErrors && ! $startError)
                        <div class="flex items-start gap-2 rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" /> Please check the form below.</div>
                    @endif

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label for="bk-name" class="field-label">Your name <span class="text-red-600">*</span></label>
                            <input id="bk-name" name="name" class="field {{ $fieldRing }} @error('name') {{ $errorRing }} @enderror" maxlength="80" required autocomplete="name" value="{{ old('name') }}" @error('name') aria-invalid="true" @enderror>
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="bk-email" class="field-label">E-mail <span class="text-red-600">*</span></label>
                            <input id="bk-email" name="email" type="email" class="field {{ $fieldRing }} @error('email') {{ $errorRing }} @enderror" maxlength="190" required autocomplete="email" value="{{ old('email') }}" @error('email') aria-invalid="true" @enderror>
                            @error('email')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @if ($form['phone'] !== 'off')
                        <div>
                            <label for="bk-phone" class="field-label">Mobile number @if ($form['phone'] === 'required')<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                            <input id="bk-phone" name="phone" class="field {{ $fieldRing }} @error('phone') {{ $errorRing }} @enderror" maxlength="40" inputmode="tel" autocomplete="tel" value="{{ old('phone') }}" @required($form['phone'] === 'required')>
                            @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    @foreach ($form['fields'] as $field)
                        @php
                            $key = 'answers.' . $field['id'];
                            $value = old($key);
                            $bad = $errors->has($key);
                        @endphp
                        <div>
                            @if ($field['type'] === 'checkbox')
                                <label class="flex items-start gap-3 text-sm text-ink-800">
                                    <input type="checkbox" name="answers[{{ $field['id'] }}]" value="1" class="checkbox mt-0.5 text-(--brand) focus:ring-(--brand)" @checked($value)>
                                    <span>{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@endif</span>
                                </label>
                            @else
                                <label for="bk-{{ $field['id'] }}" class="field-label">{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                                @if ($field['type'] === 'textarea')
                                    <textarea id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" rows="3" class="field {{ $fieldRing }} {{ $bad ? $errorRing : '' }}" maxlength="2000">{{ $value }}</textarea>
                                @elseif ($field['type'] === 'select')
                                    <select id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field {{ $fieldRing }} {{ $bad ? $errorRing : '' }}">
                                        <option value="">Choose…</option>
                                        @foreach ($field['options'] as $option)
                                            <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field {{ $fieldRing }} {{ $bad ? $errorRing : '' }}" maxlength="300" value="{{ $value }}">
                                @endif
                            @endif
                            @error($key)<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    @endforeach

                    <div>
                        <label for="bk-notes" class="field-label">Anything to share before the meeting? <span class="font-normal text-ink-500">(optional)</span></label>
                        <textarea id="bk-notes" name="notes" rows="3" class="field {{ $fieldRing }} @error('notes') {{ $errorRing }} @enderror" maxlength="2000">{{ old('notes') }}</textarea>
                        @error('notes')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="pt-1">
                        <button type="submit" class="btn btn-lg w-full bg-(--brand) text-(--brand-ink) shadow-lift hover:opacity-90" :disabled="busy">
                            <x-lucide-calendar-check class="size-5" x-show="!busy" />
                            <x-lucide-loader-circle class="size-5 animate-spin" x-show="busy" x-cloak />
                            <span x-text="busy ? 'Booking…' : 'Confirm booking'">Confirm booking</span>
                        </button>
                        <p class="mt-3 text-center text-xs text-ink-500">You’ll get an e-mail with your meeting link{{ $page->reminderOffsets() ? ' and reminders' : '' }}.</p>
                    </div>
                </form>
            </section>
        </div>

        {{-- The time zone picker --}}
        <x-ui.modal name="booking-zone" title="Choose your time zone" max-width="max-w-md">
            <div class="relative">
                <x-lucide-search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" />
                <input type="search" class="field pl-10 {{ $fieldRing }}" placeholder="Search a city or country, e.g. Manila, Dubai, London" aria-label="Search time zones" autocomplete="off"
                    x-model.debounce.120ms="zoneQuery" x-effect="if (open && matchMedia('(pointer: fine)').matches) $nextTick(() => $el.focus())"
                    x-on:keydown.enter.prevent="zoneMatches[0] && pickZone(zoneMatches[0].zone)">
            </div>
            <div class="-mx-2 mt-4 max-h-[min(26rem,55vh)] overflow-y-auto px-2 pb-6 [mask-image:linear-gradient(to_bottom,#000_calc(100%-2.5rem),transparent)]" role="listbox" aria-label="Time zones">
                <template x-for="section in zoneSections" :key="section.label">
                    <div class="mb-4 last:mb-0">
                        <p class="mb-1.5 px-2 text-[11px] font-bold tracking-wide text-ink-500 uppercase" x-text="section.label"></p>
                        <template x-for="z in section.items" :key="section.label + z.zone">
                            <button type="button" role="option" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm transition"
                                :class="z.zone === tz ? 'bg-(--brand)/10 ring-1 ring-(--brand)/30' : 'hover:bg-ink-50'" :aria-selected="z.zone === tz" :data-zone="z.zone"
                                x-on:click="pickZone(z.zone)">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-semibold text-ink-900" x-text="z.city"></span>
                                    <span class="block truncate text-xs text-ink-500" x-text="z.note || z.region"></span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span class="block text-sm font-semibold text-ink-800" x-text="z.now"></span>
                                    <span class="block text-xs text-ink-500" x-text="z.offset"></span>
                                </span>
                                <x-lucide-check class="size-4 shrink-0 text-(--brand-text) dark:text-(--brand-text-dark)" x-show="z.zone === tz" />
                            </button>
                        </template>
                    </div>
                </template>
                <p class="px-2 py-6 text-center text-sm text-ink-500" x-show="!zoneSections.length">No time zone matches “<span x-text="zoneQuery"></span>”. Try a big city near you.</p>
            </div>
        </x-ui.modal>
    </div>

    <x-slot:scripts>
        <script>
            window.booker = function (cfg) {
                const DAY = 864e5;
                const pad = (n) => String(n).padStart(2, '0');
                const formats = new Map();
                /** Intl.DateTimeFormat objects are slow to make: one per locale, zone and options. */
                const fmt = (zone, opts, locale) => {
                    const key = (locale || '') + '|' + zone + '|' + JSON.stringify(opts);
                    if (!formats.has(key)) formats.set(key, new Intl.DateTimeFormat(locale || undefined, Object.assign({ timeZone: zone }, opts)));
                    return formats.get(key);
                };
                const parts = (f, ms) => {
                    const out = {};
                    f.formatToParts(new Date(ms)).forEach((p) => (out[p.type] = p.value));
                    return out;
                };
                const valid = (zone) => {
                    try {
                        new Intl.DateTimeFormat('en-US', { timeZone: zone });
                        return true;
                    } catch (e) {
                        return false;
                    }
                };
                const device = (() => {
                    try {
                        return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
                    } catch (e) {
                        return '';
                    }
                })();
                return {
                    cfg,
                    tz: (cfg.oldTz && valid(cfg.oldTz) && cfg.oldTz) || (device && valid(device) && device) || cfg.hostTz,
                    year: 0,
                    month: 0,
                    slots: [],
                    days: {},
                    loading: true,
                    error: '',
                    day: null,
                    start: cfg.oldStart,
                    step: 'pick',
                    // a phone shows the calendar or the day's times, not both
                    dayOpen: !! cfg.oldStart,
                    busy: false,
                    more: { above: false, below: false },
                    zoneQuery: '',
                    zoneAll: [],
                    init() {
                        const base = this.ymd(this.start || Date.now()).split('-').map(Number);
                        this.year = base[0];
                        this.month = base[1] - 1;
                        this.load().then(() => {
                            if (this.start) {
                                this.day = this.ymd(this.start);
                                if (cfg.showForm) this.step = 'form';
                            } else if (!this.hasAny && this.canNext && !this.error) {
                                // nothing left this month: show the next one
                                this.shift(1);
                                return;
                            } else {
                                this.firstDay();
                            }
                            this.edgesSoon();
                        });
                        this.$watch('tz', () => {
                            this.index();
                            if (this.start) this.day = this.ymd(this.start);
                            else this.firstDay();
                            this.edgesSoon();
                        });
                        // back from the next page (bfcache): the button works again
                        window.addEventListener('pageshow', () => (this.busy = false));
                    },
                    ymd(ms, zone) {
                        const p = parts(fmt(zone || this.tz, { year: 'numeric', month: '2-digit', day: '2-digit' }, 'en-CA'), ms);
                        return p.year + '-' + p.month + '-' + p.day;
                    },
                    /** The free times by day (in the zone shown). */
                    index() {
                        const out = {};
                        for (const ms of this.slots) (out[this.ymd(ms)] = out[this.ymd(ms)] || []).push(ms);
                        this.days = out;
                    },
                    get today() {
                        return this.ymd(Date.now());
                    },
                    get hasAny() {
                        const prefix = this.year + '-' + pad(this.month + 1) + '-';
                        return Object.keys(this.days).some((d) => d.startsWith(prefix));
                    },
                    get times() {
                        return (this.day && this.days[this.day]) || [];
                    },
                    /** The day's times as Morning / Afternoon / Evening. */
                    get groups() {
                        const names = ['Morning', 'Afternoon', 'Evening'];
                        const out = [];
                        for (const ms of this.times) {
                            const h = Number(parts(fmt(this.tz, { hour: '2-digit', hourCycle: 'h23' }, 'en-US'), ms).hour) % 24;
                            const label = names[h < 12 ? 0 : h < 17 ? 1 : 2];
                            let g = out.find((x) => x.label === label);
                            if (!g) out.push((g = { label, times: [] }));
                            g.times.push(ms);
                        }
                        return out;
                    },
                    get cells() {
                        const first = new Date(Date.UTC(this.year, this.month, 1));
                        const lead = (first.getUTCDay() + 6) % 7;
                        const count = new Date(Date.UTC(this.year, this.month + 1, 0)).getUTCDate();
                        const out = Array(lead).fill(null);
                        for (let n = 1; n <= count; n++) out.push({ n, date: this.year + '-' + pad(this.month + 1) + '-' + pad(n) });
                        return out;
                    },
                    get monthLabel() {
                        return fmt('UTC', { month: 'long', year: 'numeric' }).format(Date.UTC(this.year, this.month, 1));
                    },
                    get monthName() {
                        return fmt('UTC', { month: 'long' }).format(Date.UTC(this.year, this.month, 1));
                    },
                    get canPrev() {
                        const now = this.today.split('-').map(Number);
                        return this.year * 12 + this.month > now[0] * 12 + now[1] - 1;
                    },
                    get canNext() {
                        const last = this.ymd(Date.now() + (cfg.maxDaysAhead + 1) * DAY).split('-').map(Number);
                        return this.year * 12 + this.month < last[0] * 12 + last[1] - 1;
                    },
                    shift(by) {
                        const m = this.year * 12 + this.month + by;
                        this.year = Math.floor(m / 12);
                        this.month = m % 12;
                        this.day = null;
                        this.load().then(() => {
                            this.firstDay();
                            this.edgesSoon();
                        });
                    },
                    async load() {
                        this.loading = true;
                        this.error = '';
                        const from = new Date(Date.UTC(this.year, this.month, 1) - 2 * DAY).toISOString().slice(0, 10);
                        const to = new Date(Date.UTC(this.year, this.month + 1, 0) + 2 * DAY).toISOString().slice(0, 10);
                        try {
                            const res = await fetch(cfg.slotsUrl + '?from=' + from + '&to=' + to, { headers: { Accept: 'application/json' } });
                            const data = await res.json().catch(() => ({}));
                            if (!res.ok) throw new Error(data.message || 'Could not load the free times.');
                            this.slots = data.slots || [];
                        } catch (e) {
                            this.slots = [];
                            this.error = (e && e.message && e.message !== 'Failed to fetch') ? e.message : 'Could not load the free times. Check your connection and try again.';
                        } finally {
                            this.index();
                            this.loading = false;
                        }
                    },
                    firstDay() {
                        const prefix = this.year + '-' + pad(this.month + 1) + '-';
                        this.day = Object.keys(this.days).sort().find((d) => d.startsWith(prefix)) || null;
                    },
                    pickDay(date) {
                        this.day = date;
                        this.dayOpen = true;
                        this.edgesSoon(true);
                    },
                    /** Back to the top of the card (and of its side that scrolls), e.g. when the form comes in. */
                    toTop() {
                        this.$refs.scroller.scrollTop = 0;
                        this.$refs.panel.scrollTop = 0;
                    },
                    choose(ms) {
                        this.start = ms;
                        this.step = 'form';
                        this.$nextTick(() => {
                            this.toTop();
                            document.getElementById('bk-name')?.focus({ preventScroll: true });
                        });
                    },
                    back() {
                        this.step = 'pick';
                        if (this.start) this.day = this.ymd(this.start);
                        this.edgesSoon();
                        this.$nextTick(() => this.toTop());
                    },
                    /** Fades the list's edges when there is more to scroll to. */
                    edges() {
                        const el = this.$refs.list;
                        if (!el) return;
                        this.more = { above: el.scrollTop > 4, below: el.scrollTop + el.clientHeight < el.scrollHeight - 4 };
                    },
                    edgesSoon(top) {
                        this.$nextTick(() => {
                            if (top && this.$refs.list) this.$refs.list.scrollTop = 0;
                            this.edges();
                        });
                    },
                    timeLabel(ms) {
                        return fmt(this.tz, { hour: 'numeric', minute: '2-digit' }).format(ms);
                    },
                    rangeLabel(ms) {
                        const f = fmt(this.tz, { hour: 'numeric', minute: '2-digit' });
                        const end = ms + cfg.duration * 60000;
                        return f.formatRange ? f.formatRange(new Date(ms), new Date(end)) : f.format(ms) + ' – ' + f.format(end);
                    },
                    dayLabel(date) {
                        const [y, m, d] = date.split('-').map(Number);
                        return fmt('UTC', { weekday: 'long', month: 'long', day: 'numeric' }).format(Date.UTC(y, m - 1, d));
                    },
                    hostLabel(ms) {
                        return fmt(cfg.hostTz, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(ms)
                            + (cfg.hostTz === 'Asia/Manila' ? ' Philippine time' : ' (' + this.zoneCity(cfg.hostTz) + ' time)');
                    },

                    // ---- time zones ----
                    zoneCity(zone) {
                        if (zone === 'UTC' || zone === 'Etc/UTC') return 'UTC';
                        return zone.split('/').pop().replace(/_/g, ' ');
                    },
                    zoneShort(zone) {
                        try {
                            const name = parts(fmt(zone, { timeZoneName: 'shortOffset' }, 'en-US'), Date.now()).timeZoneName || '';
                            return name === 'GMT' ? 'GMT+0' : name;
                        } catch (e) {
                            return '';
                        }
                    },
                    nowIn(zone) {
                        return fmt(zone, { hour: 'numeric', minute: '2-digit' }).format(Date.now());
                    },
                    zoneInfo(zone) {
                        const bits = zone.split('/');
                        let region = bits.length > 1 ? bits.slice(0, -1).join(' · ').replace(/_/g, ' ') : 'Coordinated Universal Time';
                        if (zone === 'Asia/Manila') region = 'Philippines';
                        const offset = this.zoneShort(zone);
                        const m = /([+-])(\d+)(?::(\d+))?/.exec(offset);
                        const minutes = m ? (m[1] === '-' ? -1 : 1) * (Number(m[2]) * 60 + Number(m[3] || 0)) : 0;
                        return { zone, city: this.zoneCity(zone), region, offset, minutes, now: this.nowIn(zone), note: '', search: (zone + ' ' + region + ' ' + offset).toLowerCase().replace(/_/g, ' ') };
                    },
                    openZones() {
                        if (!this.zoneAll.length) {
                            let names = [];
                            try {
                                names = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : [];
                            } catch (e) { /* older browsers: the usual ones */ }
                            const seen = new Set();
                            this.zoneAll = [this.tz, device, cfg.hostTz, ...cfg.zones, ...names]
                                .filter((z) => z && !seen.has(z) && seen.add(z) && valid(z))
                                .map((z) => this.zoneInfo(z));
                        } else {
                            this.zoneAll.forEach((z) => (z.now = this.nowIn(z.zone)));
                        }
                        this.zoneQuery = '';
                        this.$dispatch('open-modal', 'booking-zone');
                    },
                    get zoneMatches() {
                        const q = this.zoneQuery.trim().toLowerCase().replace(/_/g, ' ');
                        if (!q) return [];
                        const words = q.split(/\s+/);
                        return this.zoneAll.filter((z) => words.every((w) => z.search.includes(w)))
                            .sort((a, b) => (b.city.toLowerCase().startsWith(words[0]) - a.city.toLowerCase().startsWith(words[0])) || a.minutes - b.minutes || a.city.localeCompare(b.city))
                            .slice(0, 60);
                    },
                    get zoneSections() {
                        if (this.zoneQuery.trim()) {
                            const found = this.zoneMatches;
                            return found.length ? [{ label: 'Results', items: found }] : [];
                        }
                        const by = new Map(this.zoneAll.map((z) => [z.zone, z]));
                        const tag = (zone, note) => (by.has(zone) ? Object.assign({}, by.get(zone), { note }) : null);
                        const top = [];
                        if (device) top.push(tag(device, 'Your device’s time zone'));
                        if (cfg.hostTz !== device) top.push(tag(cfg.hostTz, cfg.hostName + '’s time zone'));
                        if (this.tz !== device && this.tz !== cfg.hostTz) top.push(tag(this.tz, 'Picked'));
                        const used = new Set(top.filter(Boolean).map((z) => z.zone));
                        const popular = cfg.zones.filter((z) => !used.has(z) && by.has(z)).map((z) => by.get(z)).sort((a, b) => a.minutes - b.minutes || a.city.localeCompare(b.city));
                        return [{ label: 'Suggested', items: top.filter(Boolean) }, { label: 'Popular', items: popular }].filter((s) => s.items.length);
                    },
                    pickZone(zone) {
                        this.tz = zone;
                        this.$dispatch('close-modal', 'booking-zone');
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.guest-page>
