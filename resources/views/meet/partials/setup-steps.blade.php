{{-- Setting it up before it starts (App\Services\Meet\MeetSetup): the bar on top of each step's tab on the meeting's
     page (its join form, e-mails, certificates, polls), with what each step holds now and the way on.
     $setup (MeetSetup::status), $here (this step), $what ("meeting" / "webinar"), $room (its Start link).
     Not in the window over the start screen ($frame): the window shows the steps itself. --}}
@if (! ($frame ?? null))
@php
    $setupKeys = array_keys($setup);
    $setupAt = (int) array_search($here, $setupKeys, true);
    $skipTo = $setupKeys[$setupAt + 1] ?? null;
@endphp
<nav class="rounded-2xl bg-white p-3 shadow-soft ring-1 ring-ink-100" aria-label="Set it up before it starts" data-setup-bar="{{ $here }}">
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-1">
        <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Before the {{ $what }} · Step {{ $setupAt + 1 }} of {{ count($setupKeys) }}</p>
        <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
            @if ($skipTo)
                <a href="#{{ $skipTo }}" x-on:click="tab = '{{ $skipTo }}'" class="text-xs font-semibold text-brand-700 hover:underline" data-setup-skip>Skip to {{ $setup[$skipTo]['label'] }} <x-lucide-arrow-right class="inline size-3" /></a>
            @endif
            {{-- the page's own Start is above, out of sight once a step is opened --}}
            <a href="{{ route('room', $room->code) }}" class="text-xs font-semibold text-ink-600 hover:text-ink-900 hover:underline" data-setup-start>{{ $room->isRecordedWebinar() ? 'Open' : 'Start' }} the {{ $what }} now <x-lucide-play class="inline size-3" /></a>
        </span>
    </div>
    <ol class="mt-2 flex gap-1.5 overflow-x-auto sm:grid {{ match (count($setupKeys)) { 3 => 'sm:grid-cols-3', 4 => 'sm:grid-cols-4', default => 'sm:grid-cols-3 xl:grid-cols-5' } }}">
        @foreach ($setup as $key => $step)
            <li class="shrink-0">
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'" data-setup-step="{{ $key }}" @if ($key === $here) aria-current="step" @endif
                    class="flex items-center gap-2.5 rounded-xl px-2.5 py-2 transition {{ $key === $here ? 'bg-brand-50 ring-1 ring-brand-200' : 'hover:bg-ink-50' }}">
                    <span class="grid size-7 shrink-0 place-items-center rounded-full text-xs font-bold {{ $key === $here ? 'bg-brand-600 text-white' : ($step['on'] ? 'bg-emerald-100 text-emerald-700' : 'bg-ink-100 text-ink-600') }}">
                        @if ($step['on'] && $key !== $here)
                            <x-lucide-check class="size-3.5" />
                        @else
                            {{ $loop->iteration }}
                        @endif
                    </span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-semibold text-ink-900">{{ $step['label'] }}</span>
                        <span class="block truncate text-xs {{ $step['on'] ? 'text-emerald-700' : 'text-ink-500' }}">{{ $step['status'] }}</span>
                    </span>
                </a>
            </li>
        @endforeach
    </ol>
</nav>
@endif
