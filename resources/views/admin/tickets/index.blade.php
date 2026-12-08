@php
    use Illuminate\Support\Carbon;
    $colors = ['open' => 'accent', 'answered' => 'brand', 'closed' => 'gray'];
    $items = $result['items'] ?? [];
    $counts = $result['counts'] ?? [];
@endphp
<x-layouts.admin title="Support tickets" heading="Support tickets" subheading="Messages from the Help page and the website. Replies reach the customer by e-mail and in the app.">
    @if ($axisMessage)
        <x-admin.axis-notice :message="$axisMessage" class="mb-6" />
    @endif

    <div class="mb-4 flex gap-2 overflow-x-auto pb-1">
        @foreach ($statuses + ['all' => 'All'] as $key => $label)
            <a href="{{ route('admin.tickets.index', array_filter(['status' => $key, 'category' => $filters['category'], 'q' => $filters['q']])) }}"
                class="inline-flex shrink-0 items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold ring-1 {{ $filters['status'] === $key ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300' }}">
                {{ $label }}
                @if (isset($counts[$key]))<span class="rounded-full px-2 py-0.5 text-xs {{ $filters['status'] === $key ? 'bg-white/20' : ($key === 'open' && $counts[$key] > 0 ? 'bg-accent-100 text-accent-700' : 'bg-ink-100') }}">{{ number_format($counts[$key]) }}</span>@endif
            </a>
        @endforeach
    </div>

    <x-ui.card class="mb-6">
        <form method="GET" action="{{ route('admin.tickets.index') }}" class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] sm:items-end">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="MTL-000123, subject, name or e-mail"></div>
            <div>
                <label for="category" class="field-label">About</label>
                <select id="category" name="category" class="field">
                    <option value="">Anything</option>
                    @foreach ($categories as $key => $label)<option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
        </form>
    </x-ui.card>

    @if ($result !== null)
        <x-ui.card padding="p-0">
            @if (empty($items))
                <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">No tickets here. Nice.</p>
            @else
                <ul class="divide-y divide-ink-100">
                    @foreach ($items as $ticket)
                        <li>
                            <a href="{{ route('admin.tickets.show', $ticket['id']) }}" class="flex flex-col gap-2 px-5 py-3 hover:bg-ink-50 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-ink-900">{{ $ticket['subject'] ?? '' }}</p>
                                    <p class="truncate text-xs text-ink-500"><span class="font-mono">{{ $ticket['number'] ?? '' }}</span> · {{ $ticket['name'] ?? '' }} · {{ $categories[$ticket['category'] ?? ''] ?? ($ticket['category'] ?? '') }}</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-3 text-xs text-ink-500">
                                    <span>{{ (int) ($ticket['replies'] ?? 0) }} {{ Str::plural('reply', (int) ($ticket['replies'] ?? 0)) }}</span>
                                    <span>{{ Carbon::parse($ticket['lastActivityAt'] ?? $ticket['createdAt'])->diffForHumans() }}</span>
                                    <x-ui.badge :color="$colors[$ticket['status'] ?? ''] ?? 'gray'">{{ $statuses[$ticket['status'] ?? ''] ?? ucfirst((string) ($ticket['status'] ?? '')) }}</x-ui.badge>
                                </div>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
            <x-admin.pager :page="(int) ($result['page'] ?? 1)" :pages="(int) ($result['pages'] ?? 1)" :total="$result['total'] ?? null" />
        </x-ui.card>
    @endif
</x-layouts.admin>
