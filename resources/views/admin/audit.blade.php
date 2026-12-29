{{-- Admin › Audit log (Admin\AuditLogController@index), 40 a page. The search and the filters load only the list, in
     place (App\Support\LiveList, fragment "audit"); Filter sends them without the script. --}}
@php
    use App\Models\AdminAction;
    $skip = ['by', 'reason', 'before', 'after'];
@endphp
<x-layouts.admin title="Audit log" heading="Audit log" subheading="Everything done from this area, from DS AXIS and from the server console. Passwords and links are never recorded.">
    <x-ui.live-list name="audit">
        <x-ui.card class="mb-6">
            <form method="GET" action="{{ route('admin.audit') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(2,minmax(0,1fr))_auto] lg:items-end" role="search" data-live-form>
                <div><label for="q" class="field-label">Account</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name or e-mail" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" data-live-search></div>
                <div>
                    <label for="action" class="field-label">Action</label>
                    <select id="action" name="action" class="field">
                        <option value="">Any action</option>
                        @foreach (AdminAction::LABELS as $key => $label)<option value="{{ $key }}" @selected($filters['action'] === $key)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="admin" class="field-label">Done by</label>
                    <select id="admin" name="admin" class="field">
                        <option value="">Anyone</option>
                        @foreach ($admins as $admin)<option value="{{ $admin->id }}" @selected($filters['admin'] === $admin->id)>{{ $admin->name }}</option>@endforeach
                    </select>
                </div>
                <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
            </form>
        </x-ui.card>

        <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
            @fragment('audit')
            <x-ui.card padding="p-0">
                @if ($actions->isEmpty())
                    <p class="px-5 py-8 text-sm text-ink-500 sm:px-6" data-no-match>{{ array_filter($filters) ? 'Nothing matches.' : 'Nothing recorded yet.' }}</p>
                @else
                    <ul class="divide-y divide-ink-100">
                        @foreach ($actions as $row)
                            @php($details = (array) $row->details)
                            <li class="px-5 py-3 text-sm sm:px-6">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                    <p class="font-semibold text-ink-900">{{ $row->label() }}
                                        @if ($row->target)<span class="font-normal text-ink-500">·</span> <a href="{{ route('admin.clients.show', $row->target) }}" class="text-brand-700 hover:underline">{{ $row->target->name }}</a>
                                        @elseif ($row->target_email)<span class="font-normal text-ink-500">· {{ $row->target_email }}</span>@endif
                                    </p>
                                    <p class="text-xs text-ink-500">{{ $row->created_at?->format('M j, Y g:i A') }}</p>
                                </div>
                                <p class="mt-0.5 text-xs text-ink-500">
                                    By {{ $row->actorLabel() }}@if ($row->ip) · {{ $row->ip }}@endif
                                    @if (! empty($details['before']) && ! empty($details['after'])) · {{ $details['before']['plan'] ?? '' }} → {{ $details['after']['plan'] ?? '' }}{{ ! empty($details['after']['endsAt']) ? ' until ' . $details['after']['endsAt'] : '' }}@endif
                                    @foreach (array_diff_key($details, array_flip($skip)) as $key => $value)
                                        @if (is_scalar($value) && $value !== '') · {{ $key }}: {{ is_bool($value) ? ($value ? 'yes' : 'no') : $value }}@endif
                                    @endforeach
                                    @if (! empty($details['reason'])) · “{{ $details['reason'] }}”@endif
                                </p>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <x-ui.pager :items="$actions" noun="entry" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
            </x-ui.card>
            @endfragment
        </div>
    </x-ui.live-list>
</x-layouts.admin>
