@php($email = \App\Support\Plans::payments()['supportEmail'] ?? config('meetly.support_email'))
<x-layouts.app title="Help & support" heading="Help & support" subheading="Open a ticket for a question, a problem or an idea. Our support team answers it here and by e-mail.">
    @if ($ticketCount > 0)
        {{-- Your tickets, 8 a page; past 5 of them a search (subject, number, what you wrote), both in place (fragment "tickets") --}}
        <x-ui.card padding="p-0" class="mb-6" data-tickets>
            <x-ui.live-list name="tickets">
                <div class="flex flex-wrap items-end justify-between gap-3 px-6 pt-5">
                    <div>
                        <h2 class="text-base font-bold text-ink-900">Your tickets</h2>
                        <p class="text-sm text-ink-600">Choose a ticket to read our answers and reply.</p>
                    </div>
                    @if ($ticketCount > 5)
                        <form method="GET" action="{{ route('support.index') }}" class="w-full sm:w-64" role="search" data-live-form>
                            <x-ui.list-search :value="$search" placeholder="Search your tickets" label="Search your tickets" />
                        </form>
                    @endif
                </div>
                <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
                    @fragment('tickets')
                    @if ($tickets->isEmpty())
                        <p class="mt-3 border-t border-ink-100 px-6 py-5 text-sm text-ink-500" data-no-match>
                            No tickets match “{{ $search }}”.
                            <a href="{{ route('support.index') }}" class="font-semibold text-brand-700 hover:underline" x-on:click.prevent="clearSearch()">Clear the search</a>
                        </p>
                    @endif
                    <ul class="mt-3 divide-y divide-ink-100 empty:hidden">
                        @foreach ($tickets as $ticket)
                            @php($bag = 'reply' . $ticket->id)
                            <li id="ticket-{{ $ticket->id }}" class="scroll-mt-24" x-data="{ open: {{ $openTicket === $ticket->id || $errors->getBag($bag)->any() ? 'true' : 'false' }} }">
                                <button type="button" class="flex w-full flex-wrap items-center justify-between gap-2 px-6 py-3 text-left text-sm hover:bg-ink-50/60" x-on:click="open = !open" :aria-expanded="open" aria-controls="ticket-thread-{{ $ticket->id }}">
                                    <span class="min-w-0">
                                        <span class="block truncate font-semibold text-ink-900">{{ $ticket->subject }}</span>
                                        <span class="block text-xs text-ink-500">{{ $categories[$ticket->category] ?? $ticket->category }} · {{ $ticket->created_at->format('M j, Y g:i A') }}{{ $ticket->number ? ' · Ticket #' . $ticket->number : '' }}{{ $ticket->messages->isNotEmpty() ? ' · ' . $ticket->messages->count() . ' ' . str('reply')->plural($ticket->messages->count()) : '' }}</span>
                                    </span>
                                    <span class="flex items-center gap-2">
                                        <x-ui.badge :color="$ticket->statusColor()">{{ $ticket->statusLabel() }}</x-ui.badge>
                                        <x-lucide-chevron-down class="size-4 shrink-0 text-ink-400 transition" ::class="open && 'rotate-180'" />
                                    </span>
                                </button>
                                <div id="ticket-thread-{{ $ticket->id }}" class="space-y-3 px-6 pb-5" x-show="open" x-collapse x-cloak>
                                    <div class="rounded-2xl bg-ink-50 p-4">
                                        <p class="text-xs font-semibold text-ink-500">You · {{ $ticket->created_at->format('M j, g:i A') }}</p>
                                        <p class="mt-1 whitespace-pre-line break-words text-sm text-ink-800">{{ $ticket->message }}</p>
                                    </div>
                                    @foreach ($ticket->messages as $message)
                                        @if ($message->isStaff())
                                            <div class="rounded-2xl border border-brand-100 bg-brand-50 p-4 sm:mr-10">
                                                <p class="text-xs font-semibold text-brand-700">{{ $message->name ?: 'LemonJuice support' }} · LemonJuice support · {{ $message->created_at->format('M j, g:i A') }}</p>
                                                <p class="mt-1 whitespace-pre-line break-words text-sm text-ink-800">{{ $message->body }}</p>
                                            </div>
                                        @else
                                            <div class="rounded-2xl bg-ink-50 p-4 sm:ml-10">
                                                <p class="text-xs font-semibold text-ink-500">You · {{ $message->created_at->format('M j, g:i A') }}{{ $message->status === 'queued' ? ' · sending…' : '' }}</p>
                                                <p class="mt-1 whitespace-pre-line break-words text-sm text-ink-800">{{ $message->body }}</p>
                                            </div>
                                        @endif
                                    @endforeach

                                    <form method="POST" action="{{ route('support.reply', $ticket) }}" class="space-y-3 pt-1">
                                        @csrf
                                        <label for="reply-{{ $ticket->id }}" class="field-label">{{ $ticket->isClosed() ? 'Need more help? Reply to open this again' : 'Reply' }}</label>
                                        <textarea id="reply-{{ $ticket->id }}" name="body" rows="3" class="field" required minlength="2" maxlength="5000" placeholder="Write your reply…">{{ $errors->getBag($bag)->any() ? old('body') : '' }}</textarea>
                                        @if ($errors->getBag($bag)->has('body'))<p class="field-error">{{ $errors->getBag($bag)->first('body') }}</p>@endif
                                        <x-ui.button type="submit" size="sm" icon="send">Send reply</x-ui.button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <x-ui.pager :items="$tickets" noun="ticket" class="border-t border-ink-100 px-6 py-3" />
                    @endfragment
                </div>
            </x-ui.live-list>
        </x-ui.card>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
        <x-ui.card>
            <h2 class="text-lg font-bold text-ink-900">Open a ticket</h2>
            <p class="mt-1 text-sm text-ink-600">We usually answer within a day. You’ll see the answer under Your tickets on this page, and by e-mail to {{ auth()->user()->email }}.</p>
            <form method="POST" action="{{ route('support.store') }}" class="mt-6 space-y-5">
                @csrf
                <div>
                    <label for="category" class="field-label">What's it about?</label>
                    <select id="category" name="category" class="field" required>
                        @foreach ($categories as $key => $label)
                            <option value="{{ $key }}" @selected(old('category', request('category')) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('category')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <x-ui.input name="subject" label="Subject" required maxlength="160" placeholder="e.g. My recording has no sound" />
                <div>
                    <label for="message" class="field-label">Message</label>
                    <textarea id="message" name="message" rows="6" class="field" required minlength="10" maxlength="5000" placeholder="Tell us what happened, and what you expected. For payments, include the GCash Ref No.">{{ old('message') }}</textarea>
                    @error('message')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <x-ui.button type="submit" icon="send">Open ticket</x-ui.button>
            </form>
        </x-ui.card>

        <div class="space-y-6">
            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Quick answers</h2>
                <div class="mt-3 divide-y divide-ink-100" x-data="{ open: null }">
                    @foreach ([
                        ['People can\'t hear or see me', 'Allow camera and microphone for this site (the lock icon next to the address), then rejoin. On iPhone use Safari; on Android use Chrome.'],
                        ['How do I record?', 'In a meeting, open Studio and press Record. The recording is saved on your computer when you stop. Connect Google Drive or Dropbox under Settings, and it goes there by itself too.'],
                        ['My GCash payment is "being checked"', 'Our AI couldn\'t read everything on the receipt, so a person is checking. This usually takes a few hours (8am–10pm). Your plan starts automatically once confirmed.'],
                        ['What is webinar time?', 'Webinars with more people than your plan holds use webinar time: '.\App\Support\WebinarTime::offer().', for up to 200 people, counted only while you are on air. What you don\'t use stays for your next webinar. Buy it any time on the Billing page.'],
                        ['How do I meet with more than 10 people?', 'Make a webinar, on the Webinars page: up to 200 people can join, 10 at a time can talk, and anyone can raise a hand.'],
                    ] as $i => [$q, $a])
                        <div class="py-3">
                            <button type="button" class="flex w-full items-center justify-between gap-3 text-left text-sm font-semibold text-ink-900" x-on:click="open = open === {{ $i }} ? null : {{ $i }}" :aria-expanded="open === {{ $i }}">
                                {{ $q }} <x-lucide-chevron-down class="size-4 shrink-0 text-ink-400 transition" ::class="open === {{ $i }} && 'rotate-180'" />
                            </button>
                            <p class="mt-2 text-sm text-ink-600" x-show="open === {{ $i }}" x-collapse>{{ $a }}</p>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Email</h2>
                <a href="mailto:{{ $email }}" class="mt-2 inline-flex items-center gap-2 text-sm font-semibold text-brand-700 hover:underline"><x-lucide-mail class="size-4" /> {{ $email }}</a>
            </x-ui.card>
        </div>
    </div>

</x-layouts.app>
