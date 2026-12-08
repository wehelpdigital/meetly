{{-- A meeting's join form (/m/{code}/register, MeetRegistrationController@show): the host's questions, in their brand.
     A scheduled meeting registers people ahead (personal link by e-mail, reminders); a meeting with no date asks right
     before people join. tz is filled in from the browser so e-mails show their own time. --}}
@php
    $scheduled = $room->scheduledAt !== null;
    $straightIn = \App\Services\Meet\MeetJoinForms::goesStraightIn($room);
    $what = $room->isWebinar() ? 'webinar' : 'meeting';
@endphp
<x-layouts.guest-page :title="($straightIn ? 'Join ' : 'Register for ') . $room->title" :brand="$brand">
    <div class="card overflow-hidden p-0">
        <div class="h-1.5 bg-(--brand)"></div>
        <div class="p-6 sm:p-8">
            <p class="text-xs font-bold tracking-wide text-(--brand) uppercase">{{ $straightIn ? 'Join the ' . $what : 'Register for the ' . $what }}</p>
            <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $room->title }}</h1>
            <p class="mt-1 text-sm text-ink-600">Hosted by {{ $hostName }}</p>

            @if ($scheduled)
                <div class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm text-ink-700">
                    <span class="inline-flex items-center gap-1.5"><x-lucide-calendar-days class="size-4 text-ink-400" /> {{ $whenLabel }}</span>
                    @if ($lengthLabel)<span class="inline-flex items-center gap-1.5"><x-lucide-clock class="size-4 text-ink-400" /> {{ $lengthLabel }}</span>@endif
                </div>
                <p class="mt-1 hidden text-sm font-semibold text-ink-900" data-local-time="{{ $startsAtMs }}">Your time: <span></span></p>
            @endif

            @if ($room->description)
                <p class="mt-4 text-sm whitespace-pre-line text-ink-700">{{ $room->description }}</p>
            @endif

            @if ($form['intro'])
                <p class="mt-5 rounded-xl bg-ink-50 p-3 text-sm whitespace-pre-line text-ink-700 ring-1 ring-ink-100">{{ $form['intro'] }}</p>
            @endif

            @if ($already && ! $straightIn)
                <p class="mt-5 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800 ring-1 ring-emerald-100">
                    You already registered as <strong>{{ $already->email }}</strong>.
                    <a href="{{ route('room.registered', ['code' => $room->code, 'token' => $already->token]) }}" class="font-semibold underline">See your link</a>, or send the form again to change your details.
                </p>
            @endif

            <form method="POST" action="{{ route('room.register.store', $room->code) }}" class="mt-6 space-y-4" novalidate>
                @csrf
                <input type="hidden" name="tz" value="">
                <div class="absolute -left-[9999px]" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                @if ($errors->any())
                    <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">Please check the form below.</div>
                @endif

                <div class="grid gap-4 sm:grid-cols-2">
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
                </div>
                @if ($form['phone'] !== 'off')
                    <div>
                        <label for="rf-phone" class="field-label">Mobile number @if ($form['phone'] === 'required')<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                        <input id="rf-phone" name="phone" class="field" maxlength="40" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" value="{{ old('phone', $already?->phone) }}" @required($form['phone'] === 'required')>
                        @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @endif

                @foreach ($form['fields'] as $field)
                    @php
                        $key = 'answers.' . $field['id'];
                        $previous = $already ? (($already->answers[$field['id']]['value'] ?? null)) : null;
                        $value = old($key, $previous);
                    @endphp
                    <div>
                        @if ($field['type'] === 'checkbox')
                            <label class="flex items-start gap-3 text-sm text-ink-800">
                                <input type="checkbox" name="answers[{{ $field['id'] }}]" value="1" class="checkbox mt-0.5" @checked($value === '1' || $value === 'Yes' || $value === true)>
                                <span>{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@endif</span>
                            </label>
                        @else
                            <label for="rf-{{ $field['id'] }}" class="field-label">{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                            @if ($field['type'] === 'textarea')
                                <textarea id="rf-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" rows="3" class="field" maxlength="2000" @required($field['required'])>{{ $value }}</textarea>
                            @elseif ($field['type'] === 'select')
                                <select id="rf-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field" @required($field['required'])>
                                    <option value="">Choose…</option>
                                    @foreach ($field['options'] as $option)
                                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                                    @endforeach
                                </select>
                            @else
                                <input id="rf-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field" maxlength="300" value="{{ $value }}" @required($field['required'])>
                            @endif
                        @endif
                        @error($key)<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @endforeach

                <button type="submit" class="btn btn-lg w-full bg-(--brand) text-(--brand-ink) shadow-lift hover:opacity-90">
                    @if ($straightIn)
                        <x-lucide-log-in class="size-5" /> Continue to the {{ $what }}
                    @else
                        <x-lucide-check class="size-5" /> Register
                    @endif
                </button>
                <p class="text-center text-xs text-ink-500">
                    {{ $hostName }} will see what you share here.
                    @if (! $straightIn) We’ll e-mail you your personal link. @endif
                </p>
            </form>
        </div>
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
