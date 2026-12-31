{{-- A meeting's or webinar's AI notes tab (MeetingNotesController; a paid plan's AI feature): every run that had AI notes
     on, with what was said and the notes the owner's AI made from it (make them, make them again, copy, download, delete).
     Long meetings are made in steps, one request after another; the AI on the owner's computer is asked by this page
     (meet-localai.js) and its answer sent back. $room, $what, $notes (MeetingNotesController::forPage), $notesAi. --}}
<section id="notes" x-show="tab === 'notes'" x-cloak class="scroll-mt-24 space-y-6">
    <x-ui.card>
        <div class="flex items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-notebook-pen class="size-5" /></span>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-ink-900">AI notes</h2>
                <p class="mt-0.5 text-sm text-ink-600">Turn on AI notes in the {{ $what }} (the Notes tab beside the chat). While they are on, each person’s browser writes down what they say, and your AI turns it into notes: a summary, the topics, decisions, things to do and open questions.</p>
                <p class="mt-2 text-xs text-ink-500">
                    @if ($notesAi['local'])
                        Your AI is the one on your computer (Settings › AI): no AI credits are used.
                    @elseif ($notesAi['own'])
                        Your own AI key makes them (Settings › AI): no AI credits are used.
                    @else
                        {{ \App\Http\Controllers\Meet\MeetingNotesController::priceLine() }}{{ $notesAi['unlimited'] ? '' : ' · ' . number_format($notesAi['left']) . ' left' }}. Making them again only costs the minutes not paid for yet.
                    @endif
                </p>
            </div>
        </div>
        @unless ($notesAi['allowed'])
            <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
                <x-lucide-lock class="size-5 shrink-0" />
                <p class="min-w-0 flex-1">AI notes come with a paid plan, like the other AI features.</p>
                <x-ui.button size="sm" :href="route('billing.index') . '#plans'">See the plans</x-ui.button>
            </div>
        @endunless
    </x-ui.card>

    @forelse ($notes as $run)
        {{-- x-data on a plain element: a component's attributes don't run Blade's @js --}}
        <div x-data="meetlyNotes(@js($run + ['make' => route('meetings.notes.make', [$room->id, $run['id']])]))" data-notes-run="{{ $run['id'] }}">
        <x-ui.card>
            <div class="flex flex-wrap items-start gap-3">
                <div class="min-w-0 flex-1">
                    <h3 class="text-base font-bold text-ink-900">{{ $run['when'] }}</h3>
                    <p class="mt-0.5 text-sm text-ink-600">
                        {{ number_format($run['lines']) }} {{ $run['lines'] === 1 ? 'line' : 'lines' }} written down{{ $run['minutes'] ? ' · ' . $run['minutes'] . ' min of talk' : '' }}<span x-show="madeAt" x-cloak> · notes made <span x-text="madeAt"></span></span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button size="sm" variant="light" icon="download" :href="route('meetings.notes.download', [$room->id, $run['id']])">Download</x-ui.button>
                    <form method="POST" action="{{ route('meetings.notes.destroy', [$room->id, $run['id']]) }}" data-confirm="Delete what was said and its notes?" data-confirm-body="What was written down in this run and the notes made from it are deleted for good." data-confirm-ok="Delete">
                        @csrf
                        @method('DELETE')
                        <x-ui.button size="sm" variant="ghost" type="submit" icon="trash-2">Delete</x-ui.button>
                    </form>
                </div>
            </div>

            @if ($notesAi['allowed'] && $run['lines'] > 0)
                <div class="mt-4 flex flex-wrap items-end gap-3">
                    <label class="min-w-[220px] flex-1">
                        <span class="field-label">Write them in</span>
                        <select class="field" x-model="writeIn">
                            @foreach (\App\Services\Meet\MeetNotes::WRITE_IN as $code => $label)
                                <option value="{{ $code }}">{{ ucfirst($label) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-ui.button x-on:click="make()" x-bind:disabled="busy" icon="notebook-pen">
                        <span x-text="busy ? (progress || 'Writing the notes…') : (notes ? 'Make them again' : 'Make the notes')"></span>
                    </x-ui.button>
                </div>
                <p class="mt-2 text-xs text-ink-500" x-show="run.credits > 0 && !@js($notesAi['local'] || $notesAi['own'] || $notesAi['unlimited'])" x-cloak>
                    <span x-text="run.credits"></span> AI <span x-text="run.credits === 1 ? 'credit' : 'credits'"></span> for the talk not paid for yet.
                </p>
            @endif

            <template x-if="notes">
                <div class="mt-5 space-y-4 rounded-2xl bg-ink-50 p-5 text-sm text-ink-800 ring-1 ring-ink-100" data-notes-made>
                    <div class="flex flex-wrap items-start gap-3">
                        <h4 class="min-w-0 flex-1 text-base font-bold text-ink-900" x-text="notes.title || 'Notes'"></h4>
                        <x-ui.button size="sm" variant="light" icon="copy" x-on:click="copy()">Copy</x-ui.button>
                    </div>
                    <p x-show="notes.summary" x-text="notes.summary"></p>
                    <template x-for="(t, i) in notes.topics" :key="'t' + i">
                        <div>
                            <h5 class="font-semibold text-ink-900" x-text="t.title"></h5>
                            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                                <template x-for="(p, j) in t.points" :key="'p' + j"><li x-text="p"></li></template>
                            </ul>
                        </div>
                    </template>
                    <div x-show="notes.decisions.length">
                        <h5 class="text-xs font-bold tracking-wide text-ink-500 uppercase">Decisions</h5>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5"><template x-for="(d, i) in notes.decisions" :key="'d' + i"><li x-text="d"></li></template></ul>
                    </div>
                    <div x-show="notes.actions.length">
                        <h5 class="text-xs font-bold tracking-wide text-ink-500 uppercase">To do</h5>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5"><template x-for="(a, i) in notes.actions" :key="'a' + i"><li><span x-text="a.task"></span><span class="text-ink-500" x-show="a.who || a.when" x-text="' (' + [a.who, a.when].filter(Boolean).join(', ') + ')'"></span></li></template></ul>
                    </div>
                    <div x-show="notes.questions.length">
                        <h5 class="text-xs font-bold tracking-wide text-ink-500 uppercase">Open questions</h5>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5"><template x-for="(q, i) in notes.questions" :key="'q' + i"><li x-text="q"></li></template></ul>
                    </div>
                </div>
            </template>
        </x-ui.card>
        </div>
    @empty
        <x-ui.card>
            <div class="py-6 text-center">
                <x-lucide-notebook-pen class="mx-auto size-8 text-ink-300" />
                <p class="mt-2 text-sm font-semibold text-ink-800">No AI notes yet</p>
                <p class="mt-1 text-sm text-ink-600">Start the {{ $what }}, open the Notes tab beside the chat and turn them on. What was said and its notes show here afterwards.</p>
            </div>
        </x-ui.card>
    @endforelse
</section>

@if ($notesAi['local'])
    <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-localai.js') }}"></script>
@endif
<script>
    /** One run's notes on the meeting's page: made step by step (MeetingNotesController@make). */
    function meetlyNotes(run) {
        return {
            run,
            notes: run.notes,
            madeAt: run.madeAt,
            writeIn: '',
            busy: false,
            progress: '',
            async make() {
                if (this.busy) return;
                this.busy = true;
                this.progress = 'Reading what was said…';
                let step = { step: 'start', part: 0 }, answer = null, credits = 0;
                try {
                    for (let guard = 0; guard < 80; guard++) {
                        const res = await Meetly.api('POST', run.make, { step: step.step, part: step.part || 0, writeIn: this.writeIn, answer });
                        const d = (res && res.data) || {};
                        if (d.ask) {
                            if (!window.MeetlyLocalAI) throw new Error('Reload the page to use the AI on your computer.');
                            this.progress = 'The AI on your computer is writing…';
                            answer = await window.MeetlyLocalAI.ask(d.ask);
                            continue;
                        }
                        answer = null;
                        credits += d.credits || 0;
                        if (d.notes) {
                            this.notes = d.notes;
                            this.madeAt = 'just now';
                            this.run.credits = 0;
                            Meetly.toast(credits ? 'The notes are ready (' + credits + ' AI credit' + (credits === 1 ? '' : 's') + ').' : 'The notes are ready.');
                            break;
                        }
                        if (!d.next) break;
                        step = d.next;
                        this.progress = step.step === 'final' ? 'Putting the notes together…' : 'Reading part ' + ((step.part || 0) + 1) + '…';
                    }
                } catch (e) {
                    Meetly.toast(e.message || 'The notes could not be made just now.', 'error');
                } finally {
                    this.busy = false;
                    this.progress = '';
                }
            },
            copy() {
                const n = this.notes, out = [];
                if (n.title) out.push(n.title, '');
                if (n.summary) out.push(n.summary, '');
                for (const t of n.topics) out.push(t.title, ...t.points.map((p) => '  - ' + p), '');
                const sec = (title, items) => items.length && out.push(title, ...items.map((x) => '  - ' + x), '');
                sec('Decisions', n.decisions);
                sec('To do', n.actions.map((a) => a.task + (a.who || a.when ? ' (' + [a.who, a.when].filter(Boolean).join(', ') + ')' : '')));
                sec('Open questions', n.questions);
                Meetly.copy(out.join('\n').trim() + '\n', 'Notes copied');
            },
        };
    }
</script>
