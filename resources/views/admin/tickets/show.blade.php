@php
    use Illuminate\Support\Carbon;
    $colors = ['open' => 'accent', 'answered' => 'brand', 'closed' => 'gray'];
    $when = fn ($value) => $value ? Carbon::parse($value)->format('M j, Y g:i A') : '';
@endphp
<x-layouts.admin :title="$ticket['number'] ?? 'Ticket'">
    <a href="{{ route('admin.tickets.index') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-ink-500 hover:text-ink-800"><x-lucide-arrow-left class="size-4" /> All tickets</a>

    @if (! $ticket)
        <x-admin.axis-notice :message="$axisMessage" class="mt-4" />
    @else
        <div class="mt-2 mb-6">
            <h1 class="flex flex-wrap items-center gap-2 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">
                <span class="min-w-0 break-words">{{ $ticket['subject'] ?? '' }}</span>
                <x-ui.badge :color="$colors[$ticket['status'] ?? ''] ?? 'gray'">{{ $statuses[$ticket['status'] ?? ''] ?? '' }}</x-ui.badge>
            </h1>
            <p class="mt-1 text-sm text-ink-600"><span class="font-mono text-xs">{{ $ticket['number'] ?? '' }}</span> · {{ $categories[$ticket['category'] ?? ''] ?? ($ticket['category'] ?? '') }} · {{ $when($ticket['createdAt'] ?? null) }}</p>
        </div>

        <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
            <div class="min-w-0 space-y-4">
                <ol class="space-y-4" aria-label="Conversation">
                    <li class="card p-5">
                        <p class="text-sm"><span class="font-bold text-ink-900">{{ $ticket['name'] ?? '' }}</span> <span class="text-ink-500">· {{ $when($ticket['createdAt'] ?? null) }}</span></p>
                        <div class="mt-2 text-sm whitespace-pre-line break-words text-ink-800">{{ $ticket['message'] ?? '' }}</div>
                    </li>
                    @foreach ($messages as $message)
                        @php($staff = ($message['author'] ?? '') === 'staff')
                        <li class="rounded-2xl p-5 ring-1 {{ $staff ? 'bg-brand-50 ring-brand-100 sm:ml-10' : 'bg-white shadow-soft ring-ink-100' }}">
                            <p class="text-sm">
                                <span class="font-bold text-ink-900">{{ $message['name'] ?? ($staff ? 'LemonJuice support' : $ticket['name']) }}</span>
                                @if ($staff)<x-ui.badge color="brand">Staff{{ ($message['via'] ?? '') === 'meetly' ? ' · LemonJuice admin' : ' · DS AXIS' }}</x-ui.badge>@endif
                                <span class="text-ink-500">· {{ $when($message['createdAt'] ?? null) }}</span>
                            </p>
                            <div class="mt-2 text-sm whitespace-pre-line break-words text-ink-800">{{ $message['body'] ?? '' }}</div>
                        </li>
                    @endforeach
                </ol>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Reply</h2>
                    <p class="mt-1 text-sm text-ink-600">{{ $ticket['name'] ?? 'The customer' }} gets it by e-mail{{ $customer ? ' and on their Help page' : '' }}. The ticket is marked answered.</p>
                    <form method="POST" action="{{ route('admin.tickets.reply', $id) }}" class="mt-4 space-y-3">
                        @csrf
                        <div>
                            <label for="reply-body" class="sr-only">Your reply</label>
                            <textarea id="reply-body" name="body" rows="6" required minlength="2" maxlength="10000" class="field" placeholder="Hi {{ explode(' ', trim((string) ($ticket['name'] ?? '')))[0] ?: 'there' }}, …">{{ old('body') }}</textarea>
                            @error('body', 'reply')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <x-ui.button type="submit" icon="send">Send reply</x-ui.button>
                    </form>
                </x-ui.card>
            </div>

            <div class="space-y-6">
                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">From</h2>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div><dt class="text-xs text-ink-500">Name</dt><dd class="font-semibold text-ink-900">{{ $ticket['name'] ?? '' }}</dd></div>
                        <div><dt class="text-xs text-ink-500">E-mail</dt><dd class="font-semibold break-all text-ink-900">{{ $ticket['email'] ?? '' }}</dd></div>
                        <div><dt class="text-xs text-ink-500">LemonJuice account</dt><dd class="font-semibold text-ink-900">
                            @if ($customer)<a href="{{ route('admin.clients.show', $customer) }}" class="text-brand-700 hover:underline">{{ $customer->name }}</a> · {{ $customer->currentPlan()['name'] }}
                            @else Not signed in (website form) @endif
                        </dd></div>
                    </dl>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Status &amp; internal notes</h2>
                    <form method="POST" action="{{ route('admin.tickets.status', $id) }}" class="mt-4 space-y-3">
                        @csrf
                        <div>
                            <label for="ticket-status" class="field-label">Status</label>
                            <select id="ticket-status" name="status" class="field">
                                @foreach ($statuses as $key => $label)<option value="{{ $key }}" @selected(($ticket['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label for="ticket-notes" class="field-label">Internal notes <span class="font-normal text-ink-500">(staff only, never sent)</span></label>
                            <textarea id="ticket-notes" name="internal_notes" rows="6" maxlength="20000" class="field">{{ old('internal_notes', $ticket['internalNotes'] ?? '') }}</textarea>
                        </div>
                        <x-ui.button type="submit" variant="dark" icon="sticky-note">Save</x-ui.button>
                    </form>
                    <p class="mt-3 text-xs text-ink-500">
                        @if (! empty($ticket['answeredAt']))Answered {{ $when($ticket['answeredAt']) }}. @endif
                        @if (! empty($ticket['closedAt']))Closed {{ $when($ticket['closedAt']) }}. @endif
                        @if (! empty($ticket['handledBy']))Last handled by {{ $ticket['handledBy'] }}.@endif
                    </p>
                </x-ui.card>
            </div>
        </div>
    @endif
</x-layouts.admin>
