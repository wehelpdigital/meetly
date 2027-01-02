@php
    use App\Support\Plans;
    use App\Support\WebinarTime;
    $me = auth()->user();
    $isMe = $me->is($client);
    $plan = $summary['plan'];
    $webinar = $summary['webinar'];
    $meeting = $summary['meeting'];
@endphp
<x-layouts.admin :title="$client->name">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            <a href="{{ route('admin.clients.index') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-ink-500 hover:text-ink-800"><x-lucide-arrow-left class="size-4" /> All clients</a>
            <h1 class="mt-2 flex flex-wrap items-center gap-2 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">
                <span class="min-w-0 break-words">{{ $client->name }}</span>
                @if ($client->is_admin)<x-ui.badge color="dark">Admin</x-ui.badge>@endif
                @if ($isDeleted)<x-ui.badge color="gray">Deleted</x-ui.badge>
                @elseif ($client->isSuspended())<x-ui.badge color="red">On hold</x-ui.badge>
                @else<x-ui.badge color="success">Active</x-ui.badge>@endif
            </h1>
            <p class="mt-1 text-sm break-all text-ink-600">{{ $client->email }} · <span class="font-mono text-xs">{{ $client->axisRef() }}</span>
                @if ($client->hasVerifiedEmail())<span class="ml-1 inline-flex items-center gap-1 text-brand-700"><x-lucide-badge-check class="size-4" /> verified</span>
                @else<span class="ml-1 text-amber-700">e-mail not verified</span>@endif
            </p>
        </div>
    </div>

    @if ($client->isSuspended() && $client->status_reason)
        <div class="mb-6 flex items-start gap-3 rounded-2xl bg-red-50 p-4 text-sm text-red-800 ring-1 ring-red-200">
            <x-lucide-shield-alert class="mt-0.5 size-5 shrink-0" /><p><strong>On hold:</strong> {{ $client->status_reason }}</p>
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
        <div class="min-w-0 space-y-6">
            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Profile &amp; plan</h2>
                <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-4 text-sm sm:grid-cols-3">
                    <div><dt class="text-xs text-ink-500">Plan</dt><dd class="font-semibold text-ink-900">{{ $plan['name'] }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Plan ends</dt><dd class="font-semibold text-ink-900">{{ $client->planEndsAt()?->format('M j, Y') ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Webinar time left</dt><dd class="font-semibold text-ink-900">{{ $webinar['left'] > 0 ? Plans::minutesLabel($webinar['left']) : 'None' }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Phone</dt><dd class="font-semibold text-ink-900">{{ $client->phone ?: '—' }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Joined</dt><dd class="font-semibold text-ink-900">{{ $client->created_at?->format('M j, Y') }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Last seen</dt><dd class="font-semibold text-ink-900">{{ $client->last_seen_at?->diffForHumans() ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Synced to DS AXIS</dt><dd class="font-semibold text-ink-900">{{ $client->axis_synced_at?->diffForHumans() ?? 'Not yet' }}</dd></div>
                    <div><dt class="text-xs text-ink-500">Usage period</dt><dd class="font-semibold text-ink-900">{{ $summary['periodStart']->format('M j') }} – {{ $summary['periodEnd']->format('M j') }}</dd></div>
                </dl>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Usage this period</h2>
                <div class="mt-4 space-y-4 text-sm">
                    @foreach (array_filter([
                        $meeting['cap'] !== null ? ['Meeting minutes', number_format($meeting['used']), number_format($meeting['cap']), $meeting['percent']] : null,
                        ['Storage', Plans::storageLabel((int) round($summary['storage']['used'] / 1048576)), Plans::storageLabel((int) round($summary['storage']['cap'] / 1048576)), $summary['storage']['percent']],
                    ]) as [$label, $used, $cap, $percent])
                        <div>
                            <div class="flex justify-between"><span class="font-semibold text-ink-800">{{ $label }}</span><span class="text-ink-500">{{ $used }} of {{ $cap }}</span></div>
                            <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full {{ $percent >= 100 ? 'bg-accent-500' : 'bg-brand-500' }}" style="width: {{ $percent }}%"></div></div>
                        </div>
                    @endforeach
                    <p class="text-ink-600">Webinar time used this period: <strong class="text-ink-900">{{ Plans::minutesLabel($webinar['used']) }}</strong>.</p>
                </div>
            </x-ui.card>

            <x-ui.card padding="p-0">
                <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Webinar time</h2>
                @if (empty($webinar['lots']))
                    <p class="px-5 py-5 text-sm text-ink-500 sm:px-6">No unused webinar time.</p>
                @else
                    <div class="relative mt-3 overflow-x-auto">
                        {{-- on a phone the time given sits under what is left, so the table fits without scrolling sideways --}}
                        <table class="w-full text-left text-sm">
                            <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="px-5 py-2.5 sm:px-6">From</th><th class="hidden px-3 py-2.5 sm:table-cell">Time</th><th class="px-3 py-2.5">Left</th><th class="px-5 py-2.5 sm:px-6">Expires</th></tr></thead>
                            <tbody class="divide-y divide-ink-100">
                                @foreach ($webinar['lots'] as $lot)
                                    <tr>
                                        <td class="px-5 py-3 sm:px-6"><span class="font-semibold text-ink-800">{{ $lot['source'] === 'payment' ? 'Bought' : 'Given by support' }}</span>@if ($lot['note'])<p class="text-xs text-ink-500">{{ $lot['note'] }}</p>@endif</td>
                                        <td class="hidden px-3 py-3 text-ink-700 sm:table-cell">{{ Plans::minutesLabel($lot['minutes']) }}</td>
                                        <td class="px-3 py-3 font-semibold whitespace-nowrap text-ink-900">{{ Plans::minutesLabel($lot['left']) }}<span class="block text-xs font-normal text-ink-500 sm:hidden">of {{ Plans::minutesLabel($lot['minutes']) }}</span></td>
                                        <td class="px-5 py-3 whitespace-nowrap text-ink-600 sm:px-6">{{ $lot['expiresAt']->format('M j, Y') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card padding="p-0">
                <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Recent meetings</h2>
                @if ($meetings->isEmpty())
                    <p class="px-5 py-5 text-sm text-ink-500 sm:px-6">No meetings yet.</p>
                @else
                    <ul class="mt-3 divide-y divide-ink-100">
                        @foreach ($meetings as $session)
                            <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm sm:px-6">
                                <div class="min-w-0"><p class="truncate font-semibold text-ink-900">{{ $session->room?->title ?? 'Meeting' }}</p><p class="text-xs text-ink-500">{{ $session->startedAt?->format('M j, Y g:i A') }} · {{ $session->minutes() }} min · up to {{ $session->peakPeople }} people</p></div>
                                <x-ui.badge :color="$session->endedAt ? 'gray' : 'accent'">{{ $session->endedAt ? (\App\Models\MeetRoom::ENGINES[$session->engine] ?? $session->engine) : 'Live now' }}</x-ui.badge>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>

            <x-ui.card padding="p-0">
                <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Payments</h2>
                @if ($payments->isEmpty())
                    <p class="px-5 py-5 text-sm text-ink-500 sm:px-6">No checkouts yet.</p>
                @else
                    <ul class="mt-3 divide-y divide-ink-100">
                        @foreach ($payments as $payment)
                            <li>
                                <a href="{{ route('admin.orders.show', $payment->token) }}" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm hover:bg-ink-50 sm:px-6">
                                    <div class="min-w-0"><p class="truncate font-semibold text-ink-900">{{ $payment->title }}</p><p class="text-xs text-ink-500">{{ $payment->created_at->format('M j, Y') }} · {{ Plans::money($payment->amount, $payment->currency) }}{{ $payment->method ? ' · ' . ucfirst($payment->method) : '' }}</p></div>
                                    <x-ui.badge :color="$payment->statusColor()">{{ $payment->statusLabel() }}</x-ui.badge>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>

            <div class="grid gap-6 lg:grid-cols-2">
                <x-ui.card padding="p-0">
                    <h2 class="px-5 pt-5 text-base font-bold text-ink-900">Plan history</h2>
                    @if ($subscriptions->isEmpty())
                        <p class="px-5 py-5 text-sm text-ink-500">No plan changes yet.</p>
                    @else
                        <ul class="mt-3 divide-y divide-ink-100">
                            @foreach ($subscriptions as $sub)
                                <li class="px-5 py-3 text-sm">
                                    <p class="font-semibold text-ink-900">{{ Plans::get($sub->plan)['name'] }} <span class="font-normal text-ink-500">· {{ ['payment' => 'paid', 'refund' => 'after a refund'][$sub->source] ?? 'by support' }}</span></p>
                                    <p class="text-xs text-ink-500">{{ $sub->starts_at->format('M j, Y') }} – {{ $sub->ends_at?->format('M j, Y') ?? 'no end' }}@if ($sub->note) · {{ $sub->note }}@endif</p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
                <x-ui.card padding="p-0">
                    <h2 class="px-5 pt-5 text-base font-bold text-ink-900">Support tickets</h2>
                    @if ($tickets->isEmpty())
                        <p class="px-5 py-5 text-sm text-ink-500">No tickets.</p>
                    @else
                        <ul class="mt-3 divide-y divide-ink-100">
                            @foreach ($tickets as $ticket)
                                <li>
                                    <a href="{{ $ticket->axis_id ? route('admin.tickets.show', $ticket->axis_id) : route('admin.tickets.index', ['q' => $ticket->number ?: $ticket->subject, 'status' => 'all']) }}" class="flex items-center justify-between gap-2 px-5 py-3 text-sm hover:bg-ink-50">
                                        <div class="min-w-0"><p class="truncate font-semibold text-ink-900">{{ $ticket->subject }}</p><p class="text-xs text-ink-500">{{ $ticket->number ?? 'not sent yet' }} · {{ $ticket->created_at->format('M j, Y') }}</p></div>
                                        <x-ui.badge :color="$ticket->statusColor()">{{ $ticket->statusLabel() }}</x-ui.badge>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </div>

            <x-ui.card padding="p-0">
                <div class="flex items-center justify-between px-5 pt-5 sm:px-6">
                    <h2 class="text-base font-bold text-ink-900">What admins did here</h2>
                    <a href="{{ route('admin.audit', ['q' => $client->email]) }}" class="text-sm font-semibold text-brand-700 hover:underline">Audit log</a>
                </div>
                @if ($audit->isEmpty())
                    <p class="px-5 py-5 text-sm text-ink-500 sm:px-6">Nothing yet.</p>
                @else
                    <ul class="mt-3 divide-y divide-ink-100">
                        @foreach ($audit as $row)
                            <li class="px-5 py-3 text-sm sm:px-6"><p class="font-semibold text-ink-900">{{ $row->label() }}</p><p class="text-xs text-ink-500">{{ $row->actorLabel() }} · {{ $row->created_at?->format('M j, Y g:i A') }}@if (! empty($row->details['reason'])) · “{{ $row->details['reason'] }}”@endif</p></li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </div>

        {{-- Actions --}}
        <div class="space-y-6">
            @if ($isDeleted)
                <x-ui.card><p class="text-sm text-ink-600">This account was deleted, so there is nothing more to do here.</p></x-ui.card>
            @else
                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Help them sign in</h2>
                    <p class="mt-1 text-sm text-ink-600">Links always go to {{ $client->email }}. You never see them.</p>
                    <div class="mt-4 grid gap-2">
                        <form method="POST" action="{{ route('admin.clients.reset-link', $client) }}">@csrf
                            <button type="submit" class="btn btn-light w-full justify-start"><x-lucide-key-round class="size-4" /> Send a password reset link</button>
                        </form>
                        <form method="POST" action="{{ route('admin.clients.sign-in-link', $client) }}">@csrf
                            <button type="submit" class="btn btn-light w-full justify-start"><x-lucide-link class="size-4" /> E-mail a one-time sign-in link</button>
                        </form>
                        <button type="button" class="btn btn-light w-full justify-start" x-on:click="$dispatch('open-modal', 'set-password')" @disabled($isMe)><x-lucide-lock-keyhole class="size-4" /> Set a new password</button>
                        @if ($client->hasTwoFactor())
                            <form method="POST" action="{{ route('admin.clients.two-factor-off', $client) }}" data-confirm="Turn off two-step sign-in?" data-confirm-body="Only do this when you are sure it is {{ $client->firstName() }} asking, for example from the e-mail on the account. Their password alone will sign them in." data-confirm-ok="Turn it off">@csrf
                                <button type="submit" class="btn btn-light w-full justify-start"><x-lucide-shield-off class="size-4" /> Turn off two-step sign-in</button>
                            </form>
                        @endif
                        @unless ($client->hasVerifiedEmail())
                            <form method="POST" action="{{ route('admin.clients.verify-email', $client) }}">@csrf
                                <button type="submit" class="btn btn-light w-full justify-start"><x-lucide-mail-check class="size-4" /> Mark the e-mail verified</button>
                            </form>
                        @endunless
                    </div>
                    <p class="mt-3 text-xs text-ink-500">Reset and sign-in e-mails: up to {{ \App\Services\Admin\AccountActions::SEND_LIMIT }} every 10 minutes per account. A sign-in link works once, for 30 minutes.</p>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Plan</h2>
                    <form method="POST" action="{{ route('admin.clients.plan', $client) }}" class="mt-4 space-y-3">
                        @csrf
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="plan-key" class="field-label">Plan</label>
                                <select id="plan-key" name="plan" class="field">
                                    @foreach ($plans as $key => $option)
                                        @continue(\App\Support\Plans::isRetired($key))
                                        <option value="{{ $key }}" @selected(old('plan', $client->planKey()) === $key)>{{ $option['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-ui.input name="ends_at" type="date" label="Ends on" bag="plan" :value="old('ends_at', $client->planEndsAt()?->toDateString())" />
                        </div>
                        <x-ui.input name="reason" id="plan-reason" label="Reason" bag="plan" required maxlength="250" placeholder="e.g. One month free for the outage" :value="old('reason')" />
                        @error('plan', 'plan')<p class="field-error">{{ $message }}</p>@enderror
                        <p class="text-xs text-ink-500">No charge. Free ends a paid plan now. Extend by picking the same plan and a later date.</p>
                        <x-ui.button type="submit" icon="repeat">Save plan</x-ui.button>
                    </form>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Webinar time</h2>
                    <p class="mt-1 text-sm text-ink-600">Balance: <strong class="text-ink-900">{{ $webinar['left'] > 0 ? Plans::minutesLabel($webinar['left']) : 'none' }}</strong></p>
                    <form method="POST" action="{{ route('admin.clients.webinar-time', $client) }}" class="mt-4 space-y-3">
                        @csrf
                        <div class="grid grid-cols-2 gap-3">
                            <x-ui.input name="hours" type="number" label="Hours" bag="time" required min="-1000" max="1000" step="0.5" placeholder="e.g. 2 or -0.5" :value="old('hours')" />
                            <x-ui.input name="valid_days" type="number" label="Valid for (days)" bag="time" min="1" max="3650" :value="old('valid_days', WebinarTime::pricing()['validDays'])" />
                        </div>
                        <x-ui.input name="reason" id="time-reason" label="Reason" bag="time" required maxlength="250" placeholder="e.g. Webinar dropped for 20 minutes" :value="old('reason')" />
                        <p class="text-xs text-ink-500">A minus number takes unused time off, starting with what ends first.</p>
                        <x-ui.button type="submit" icon="hourglass">Change webinar time</x-ui.button>
                    </form>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">{{ $client->isSuspended() ? 'Reactivate' : 'Put on hold' }}</h2>
                    <p class="mt-1 text-sm text-ink-600">{{ $client->isSuspended() ? 'They can host meetings again.' : 'They can still sign in, but can\'t host meetings.' }}</p>
                    <form method="POST" action="{{ route('admin.clients.status', $client) }}" class="mt-4 space-y-3">
                        @csrf
                        <input type="hidden" name="status" value="{{ $client->isSuspended() ? 'active' : 'suspended' }}">
                        <x-ui.input name="reason" id="status-reason" label="Reason" bag="status" required maxlength="250" :value="old('reason')" />
                        <button type="submit" class="btn {{ $client->isSuspended() ? 'btn-primary' : 'btn-danger' }}" @disabled($isMe && ! $client->isSuspended())>
                            <x-dynamic-component :component="$client->isSuspended() ? 'lucide-circle-play' : 'lucide-circle-pause'" class="size-4" /> {{ $client->isSuspended() ? 'Reactivate account' : 'Put account on hold' }}
                        </button>
                    </form>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Admin rights</h2>
                    <p class="mt-1 text-sm text-ink-600">{{ $client->is_admin ? 'This person can open the admin area.' : 'Admins can open this area and act on every account.' }}</p>
                    <form method="POST" action="{{ route('admin.clients.admin', $client) }}" class="mt-4">
                        @csrf
                        <input type="hidden" name="make" value="{{ $client->is_admin ? 0 : 1 }}">
                        <button type="submit" class="btn btn-light" @disabled($isMe)>
                            <x-dynamic-component :component="$client->is_admin ? 'lucide-shield-off' : 'lucide-shield-check'" class="size-4" /> {{ $client->is_admin ? 'Revoke admin' : 'Make admin' }}
                        </button>
                        @if ($isMe)<p class="mt-2 text-xs text-ink-500">You can't change your own admin rights.</p>@endif
                    </form>
                </x-ui.card>

                <x-ui.card class="ring-red-200">
                    <h2 class="text-base font-bold text-red-700">Delete account</h2>
                    <p class="mt-1 text-sm text-ink-600">Removes their recordings and library and anonymises the profile. Payments stay for the records. This can't be undone.</p>
                    <button type="button" class="btn btn-danger mt-4" x-on:click="$dispatch('open-modal', 'delete-account')" @disabled($isMe)><x-lucide-trash-2 class="size-4" /> Delete account…</button>
                </x-ui.card>
            @endif
        </div>
    </div>

    @unless ($isDeleted)
        <x-ui.modal name="set-password" title="Set a new password">
            <form method="POST" action="{{ route('admin.clients.password', $client) }}" class="space-y-4" x-data x-init="@if ($errors->password->any()) $nextTick(() => $dispatch('open-modal', 'set-password')) @endif">
                @csrf
                <x-ui.input name="password" type="password" label="New password" bag="password" required minlength="8" autocomplete="new-password" />
                <x-ui.input name="password_confirmation" type="password" label="Type it again" bag="password" required minlength="8" autocomplete="new-password" />
                <label class="flex items-start gap-2 text-sm text-ink-700"><input type="checkbox" name="notify" value="1" class="checkbox mt-0.5" checked> E-mail {{ $client->firstName() }} that the password changed (the password itself is never sent)</label>
                <p class="text-xs text-ink-500">They are signed out everywhere. Tell them the new password yourself, in a safe way.</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn btn-ghost" x-on:click="$dispatch('close-modal', 'set-password')">Cancel</button>
                    <x-ui.button type="submit" icon="lock-keyhole">Set password</x-ui.button>
                </div>
            </form>
        </x-ui.modal>

        <x-ui.modal name="delete-account" title="Delete this account?">
            <form method="POST" action="{{ route('admin.clients.destroy', $client) }}" class="space-y-4" x-data x-init="@if ($errors->delete->any()) $nextTick(() => $dispatch('open-modal', 'delete-account')) @endif">
                @csrf
                @method('DELETE')
                <p class="text-sm text-ink-700">Type <strong class="break-all">{{ $client->email }}</strong> to confirm.</p>
                <x-ui.input name="confirm_email" label="E-mail" bag="delete" required autocomplete="off" />
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn btn-ghost" x-on:click="$dispatch('close-modal', 'delete-account')">Cancel</button>
                    <button type="submit" class="btn btn-danger"><x-lucide-trash-2 class="size-4" /> Delete for good</button>
                </div>
            </form>
        </x-ui.modal>
    @endunless
</x-layouts.admin>
