{{-- A meeting's join form (/m/{code}/register, MeetRegistrationController@show): the host's questions (every type the
     form builder has, meet.partials.form-question), in their brand. A scheduled meeting registers people ahead (personal
     link by e-mail, reminders); a meeting with no date asks right before people join. tz is filled in from the browser
     so e-mails show their own time. --}}
@php
    $scheduled = $room->scheduledAt !== null;
    $straightIn = \App\Services\Meet\MeetJoinForms::goesStraightIn($room);
    $what = $room->isWebinar() ? 'webinar' : 'meeting';
@endphp
<x-layouts.guest-page :title="($straightIn ? 'Join ' : 'Register for ') . $room->title" :brand="$brand" fit>
    {{-- The card never grows past the window: the questions scroll inside it (long forms, phones, the 720 px embed) and
         the button stays at the bottom, with a line over it while there is more to see. --}}
    <div class="card flex max-h-full min-h-0 flex-col overflow-hidden p-0">
        <div class="h-1.5 shrink-0 bg-(--brand)"></div>
        <form method="POST" action="{{ ! empty($embed) ? route('room.embed.register', $room->code) : route('room.register.store', $room->code) }}" class="flex min-h-0 flex-col" novalidate
            x-data="{ more: false, check() { const b = this.$refs.body; this.more = b.scrollHeight - b.scrollTop - b.clientHeight > 2; } }"
            x-init="$nextTick(() => { const err = $el.querySelector('.field-error'), box = $refs.body.getBoundingClientRect(); if (err && err.getBoundingClientRect().bottom > box.bottom) { $refs.body.scrollTop += err.getBoundingClientRect().top - box.top - 110; } check(); })"
            x-on:resize.window="check()">
            @csrf
            <input type="hidden" name="tz" value="">
            <div class="absolute -left-[9999px]" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

            <div x-ref="body" x-on:scroll.passive="check()" class="min-h-0 overflow-y-auto overscroll-contain px-5 pt-5 pb-4 sm:px-8 sm:pt-8 short:sm:px-7 short:sm:pt-7 shorter:sm:px-6 shorter:sm:pt-6">
                <p class="text-xs font-bold tracking-wide text-(--brand-text) dark:text-(--brand-text-dark) uppercase">{{ $straightIn ? 'Join the ' . $what : 'Register for the ' . $what }}</p>
                <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl shorter:sm:text-2xl">{{ $room->title }}</h1>
                <p class="mt-1 text-sm text-ink-600">Hosted by {{ $hostName }}</p>

                @if ($scheduled)
                    <div class="mt-4 flex flex-wrap gap-x-5 gap-y-1.5 text-sm text-ink-700 shorter:mt-3">
                        <span class="inline-flex items-center gap-1.5"><x-lucide-calendar-days class="size-4 shrink-0 text-ink-400" /> {{ $whenLabel }}</span>
                        @if ($lengthLabel)<span class="inline-flex items-center gap-1.5"><x-lucide-clock class="size-4 shrink-0 text-ink-400" /> {{ $lengthLabel }}</span>@endif
                        @if ($repeatLabel ?? null)<span class="inline-flex items-center gap-1.5" data-repeat-label><x-lucide-repeat class="size-4 shrink-0 text-ink-400" /> {{ $repeatLabel }}</span>@endif
                    </div>
                    <p class="mt-1 hidden text-sm font-semibold text-ink-900" data-local-time="{{ $startsAtMs }}">Your time: <span></span></p>
                @endif

                @if ($room->description)
                    <p class="mt-4 text-sm whitespace-pre-line text-ink-700 shorter:mt-3">{{ $room->description }}</p>
                @endif

                @if ($form['intro'])
                    <p class="mt-5 rounded-xl bg-ink-50 p-3 text-sm whitespace-pre-line text-ink-700 ring-1 ring-ink-100 shorter:mt-4 shorter:py-2.5">{{ $form['intro'] }}</p>
                @endif

                @if ($already && ! $straightIn)
                    <p class="mt-5 rounded-xl bg-brand-50 p-3 text-sm text-brand-800 ring-1 ring-brand-100 shorter:mt-4 shorter:py-2.5">
                        You already registered as <strong>{{ $already->email }}</strong>.
                        <a href="{{ route('room.registered', ['code' => $room->code, 'token' => $already->token]) }}" class="font-semibold underline">See your link</a>, or send the form again to change your details.
                    </p>
                @endif

                <div class="mt-6 space-y-4 short:mt-5 shorter:mt-4 shorter:space-y-3">
                    @if ($errors->any())
                        <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">Please check the form below.</div>
                    @endif

                    <div @class(['grid gap-4 sm:grid-cols-2 shorter:gap-3', 'lg:grid-cols-3' => $form['phone'] !== 'off'])>
                        <div>
                            <label for="rf-name" class="field-label">Your name <span class="text-red-600">*</span></label>
                            <input id="rf-name" name="name" class="field" maxlength="80" required autocomplete="name" value="{{ old('name', $already?->name) }}">
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="rf-email" class="field-label">E-mail <span class="text-red-600">*</span></label>
                            <input id="rf-email" name="email" type="email" class="field" maxlength="190" required autocomplete="email" value="{{ old('email', $already?->email) }}">
                            @error('email')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        @if ($form['phone'] !== 'off')
                            <div>
                                <label for="rf-phone" class="field-label">Mobile number @if ($form['phone'] === 'required')<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                                <input id="rf-phone" name="phone" class="field" maxlength="40" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" value="{{ old('phone', $already?->phone) }}" @required($form['phone'] === 'required')>
                                @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>

                    @foreach ($form['fields'] as $field)
                        @php
                            $key = 'answers.' . $field['id'];
                            $previous = $already ? ($already->answers[$field['id']]['value'] ?? null) : null;
                        @endphp
                        @include('meet.partials.form-question', [
                            'field' => $field,
                            'value' => old($key, $previous),
                            'error' => $errors->first($key) ?: $errors->first($key . '.*'),
                        ])
                    @endforeach
                </div>
            </div>

            <div class="shrink-0 border-t px-5 pt-3 pb-5 transition-colors sm:px-8 sm:pb-8 short:sm:px-7 short:sm:pb-7 shorter:pb-4 shorter:sm:px-6 shorter:sm:pb-6" :class="more ? 'border-ink-100 shadow-[0_-10px_18px_-14px_rgb(0_0_0/0.25)]' : 'border-transparent'">
                <button type="submit" class="btn btn-lg w-full bg-(--brand) text-(--brand-ink) shadow-lift hover:opacity-90 shorter:py-2.5">
                    @if ($straightIn)
                        <x-lucide-log-in class="size-5" /> Continue to the {{ $what }}
                    @else
                        <x-lucide-check class="size-5" /> Register
                    @endif
                </button>
                <p class="mt-3 text-center text-xs text-ink-500 shorter:mt-2">
                    {{ $hostName }} will see what you share here.
                    @if (! $straightIn) We’ll e-mail you your personal link. @endif
                </p>
            </div>
        </form>
    </div>

    <x-slot:scripts>
        <script>
            (function () {
                const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
                document.querySelectorAll('input[name="tz"]').forEach((el) => (el.value = tz));
                document.querySelectorAll('[data-local-time]').forEach((el) => {
                    if (!tz || tz === 'Asia/Manila') return;
                    const at = new Date(Number(el.dataset.localTime));
                    el.querySelector('span').textContent = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).format(at);
                    el.classList.remove('hidden');
                });
            })();
        </script>
    </x-slot:scripts>
</x-layouts.guest-page>
