{{-- On a meeting's People tab: one run along its timeline (App\Services\Crm\SessionTimeline): how many were in over
     time, then each contact's visits as bars from when they came in to when they left, with marks where they clicked
     a product (diamond), typed a code (circle) or answered a poll (square), and dashed lines at the start and end.
     Wider than a phone: the bars scroll sideways, the names stay put. $runTimeline, $room.
     Colours (validated together; the shapes and a 2px ring tell the marks apart for colour blindness too): bars
     brand-600, clicks accent-600, codes sky-600, polls violet-500, the same in the light and dark looks. --}}
@php
    $rt = $runTimeline;
    $t = $rt['timeline'];
    $markShape = ['click' => 'rotate-45 rounded-[2px] bg-accent-600', 'code' => 'rounded-full bg-sky-600', 'poll' => 'rounded-[2px] bg-violet-500'];
    $markWords = ['click' => 'Clicked a product', 'code' => 'Typed a code', 'poll' => 'Answered a poll'];
@endphp
@if ($t)
    <x-ui.card padding="p-0" data-run-timeline>
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-ink-100 px-5 py-4">
            <div class="min-w-0">
                <h2 class="text-base font-bold text-ink-900">Along the run</h2>
                <p class="text-sm text-ink-600">{{ $t['day'] }}{{ $t['start'] ? ' · started ' . $t['start'] : '' }}{{ $t['end'] ? ' · ended ' . $t['end'] : ($t['running'] ? ' · on now' : '') }}. People in your contacts; Philippine time.</p>
            </div>
            @if (count($rt['runs']) > 1)
                <nav class="flex max-w-full gap-1 overflow-x-auto rounded-xl bg-ink-50 p-1" aria-label="Runs">
                    @foreach ($rt['runs'] as $run)
                        <a href="{{ route('meetings.show', ['room' => $room->id, 'run' => $run['id']]) }}#people" @if ($run['id'] === $rt['current']) aria-current="true" @endif
                            class="shrink-0 rounded-lg px-2.5 py-1 text-xs font-semibold whitespace-nowrap {{ $run['id'] === $rt['current'] ? 'bg-ink-900 text-white' : 'text-ink-600 hover:bg-white hover:text-ink-900' }}" data-run="{{ $run['id'] }}">{{ $run['label'] }}</a>
                    @endforeach
                </nav>
            @endif
        </div>

        <div class="px-5 pt-5 pb-4">
            <p class="mb-8 text-sm font-semibold text-ink-800">In at once, on average <span class="font-normal text-ink-500">· at most {{ rtrim(rtrim(number_format($t['peak'], 1), '0'), '.') }}</span></p>
            <x-crm.audience :timeline="$t" height="h-32" />
        </div>

        <div class="border-t border-ink-100 px-5 py-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm font-semibold text-ink-800">Each person</p>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs font-semibold text-ink-700" data-legend>
                    <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-4 rounded-sm bg-brand-600"></span> In the {{ $room->isWebinar() ? 'webinar' : 'meeting' }}</span>
                    @foreach ($markShape as $kind => $shape)
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 {{ $shape }}"></span> {{ $markWords[$kind] }}</span>
                    @endforeach
                </div>
            </div>
            <div class="relative mt-3 overflow-x-auto">
                <div class="min-w-[38rem]">
                    <ul class="divide-y divide-ink-100" data-run-people>
                        @foreach ($t['rows'] as $row)
                            <li class="grid grid-cols-[9rem_minmax(0,1fr)] items-center gap-3 py-1.5 sm:grid-cols-[12rem_minmax(0,1fr)]" data-run-person="{{ $row['contact']['id'] }}">
                                <div class="sticky left-0 z-10 min-w-0 bg-(--lj-surface) pr-2">
                                    <a href="{{ $row['contact']['url'] }}" class="block truncate text-sm font-semibold text-ink-900 hover:text-brand-700">{{ $row['contact']['name'] }}</a>
                                    <p class="text-xs text-ink-500 tabular-nums">{{ \App\Services\Crm\Involvement::minutes($row['minutes'] * 60) }}</p>
                                </div>
                                <div class="relative h-7">
                                    @foreach (array_filter([$t['startAt'], $t['endAt']], fn ($at) => $at !== null) as $at)
                                        <div class="absolute inset-y-0 border-l border-dashed border-ink-300" style="left: {{ $at }}%" aria-hidden="true"></div>
                                    @endforeach
                                    <div class="absolute inset-x-0 top-1/2 h-px bg-ink-100" aria-hidden="true"></div>
                                    @foreach ($row['visits'] as $visit)
                                        <div class="absolute top-1/2 h-2.5 -translate-y-1/2 rounded-full bg-brand-600" style="left: {{ $visit['at'] }}%; width: {{ $visit['width'] }}%" title="{{ $visit['label'] }}" data-visit-bar>
                                            <span class="sr-only">{{ $visit['label'] }}</span>
                                        </div>
                                    @endforeach
                                    @foreach ($row['marks'] as $mark)
                                        <span class="absolute top-1/2 size-2.5 -translate-x-1/2 -translate-y-1/2 ring-2 ring-(--lj-surface) {{ $markShape[$mark['kind']] }}" style="left: {{ $mark['at'] }}%" title="{{ $mark['label'] }}" data-mark="{{ $mark['kind'] }}"><span class="sr-only">{{ $mark['label'] }}</span></span>
                                    @endforeach
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <div class="grid grid-cols-[9rem_minmax(0,1fr)] gap-3 sm:grid-cols-[12rem_minmax(0,1fr)]" aria-hidden="true">
                        <span></span>
                        <div class="relative h-4 text-[11px] text-ink-500">
                            @foreach ($t['ticks'] as $i => $tick)
                                <span class="absolute -translate-x-1/2 whitespace-nowrap" style="left: {{ $tick['at'] }}%">{{ $tick['label'] }}</span>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
            @if ($t['more'])
                <p class="mt-2 text-xs text-ink-500">And {{ number_format($t['more']) }} more: see them below.</p>
            @endif
            <details class="mt-4 border-t border-ink-100 pt-4">
                <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                <div class="mt-3 max-h-96 overflow-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 bg-white text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Person</th><th class="px-3 py-2">In and out</th><th class="py-2 pl-3">What they did</th></tr></thead>
                        <tbody class="divide-y divide-ink-100 align-top">
                            @foreach ($t['rows'] as $row)
                                <tr>
                                    <td class="py-1.5 pr-3 font-semibold text-ink-800">{{ $row['contact']['name'] }}</td>
                                    <td class="px-3 py-1.5 text-ink-700 tabular-nums">{!! implode('<br>', array_map('e', array_column($row['visits'], 'label'))) !!}</td>
                                    <td class="py-1.5 pl-3 text-ink-700">{!! implode('<br>', array_map('e', array_column($row['marks'], 'label'))) ?: '—' !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    </x-ui.card>
@endif
