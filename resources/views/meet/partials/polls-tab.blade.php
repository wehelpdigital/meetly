{{-- The meeting page's "Polls & Q&A" tab (MeetingPollsController): polls prepared ahead (launched from the room's
     Studio › Polls & quizzes), the results of the ones that ran, and the questions people asked the hosts. --}}
@php
    use App\Services\Meet\MeetPolls;
    $pollErrors = $errors->getBag('polls');
    $limitLabel = fn (int $s) => $s === 0 ? 'No time limit' : ($s < 60 ? $s . ' seconds' : ($s % 60 === 0 ? ($s / 60) . ' minute' . ($s === 60 ? '' : 's') : floor($s / 60) . ' min ' . ($s % 60) . ' s'));
    $statusLabel = ['new' => 'Not answered yet', 'answered' => 'Answered', 'dismissed' => 'Dismissed'];
    $oldPoll = $pollErrors->any() ? [
        'id' => old('id'), 'question' => (string) old('question', ''), 'optionsText' => (string) old('options', ''), 'multi' => (bool) old('multi'),
        'quiz' => (bool) old('quiz'), 'hosts' => (bool) old('hosts'), 'correct' => array_map('intval', (array) old('correct', [])), 'seconds' => (int) old('seconds', 0),
    ] : null;
@endphp
<section id="polls" x-show="tab === 'polls'" x-cloak class="scroll-mt-24 space-y-6">
    @if (isset($setup['polls']))
        @include('meet.partials.setup-steps', ['here' => 'polls'])
    @endif
    <x-ui.card>
        <div x-data="pollDrafts(@js($oldPoll), @js(route('meetings.polls.store', $room->id)), @js(url('/meetings/' . $room->id . '/polls')))">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex items-start gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-vote class="size-5" /></span>
                    <div>
                        <h2 class="text-lg font-bold text-ink-900">Polls &amp; quizzes</h2>
                        <p class="mt-1 text-sm text-ink-600">Get them ready now. In the {{ $what }}, open <strong>Studio › Polls &amp; quizzes</strong> and press Launch: everyone answers on their own screen{{ $room->isWebinar() ? ', the audience too' : '' }}.</p>
                    </div>
                </div>
                <button type="button" class="btn btn-primary btn-sm" x-on:click="startNew()" x-show="!open"><x-lucide-plus class="size-4" /> New poll</button>
            </div>

            @if ($pollErrors->any())
                <p class="mt-4 rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $pollErrors->first() }}</p>
            @endif

            <form method="POST" :action="draft.id ? updateBase + '/' + draft.id : storeUrl" class="mt-5 space-y-4 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-show="open" x-cloak>
                @csrf
                <template x-if="draft.id"><input type="hidden" name="_method" value="PUT"></template>
                <input type="hidden" name="id" :value="draft.id || ''">
                <div>
                    <label for="pl-question" class="text-sm font-semibold text-ink-800">Question</label>
                    <input id="pl-question" name="question" class="field mt-1" maxlength="{{ MeetPolls::MAX_QUESTION }}" required x-model="draft.question" placeholder="e.g. Which topic should we cover next?">
                </div>
                <div>
                    <label for="pl-options" class="text-sm font-semibold text-ink-800">Answers <span class="font-normal text-ink-500">(one per line, 2 to {{ MeetPolls::MAX_OPTIONS }})</span></label>
                    <textarea id="pl-options" name="options" rows="4" class="field mt-1" required x-model="draft.optionsText" placeholder="Pricing&#10;Getting started&#10;Tips and tricks"></textarea>
                </div>
                <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                    <label class="flex items-center gap-2"><input type="checkbox" name="multi" value="1" class="rounded border-ink-300" x-model="draft.multi"> People can pick more than one</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="quiz" value="1" class="rounded border-ink-300" x-model="draft.quiz"> It’s a quiz (has a right answer)</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="hosts" value="1" class="rounded border-ink-300" x-model="draft.hosts"> Hosts can answer too <span class="text-ink-500">(you and your co-hosts answer like everyone, once each)</span></label>
                </div>
                <div x-show="draft.quiz" x-cloak>
                    <p class="text-sm font-semibold text-ink-800">The right answer<span x-show="draft.multi">s</span></p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <template x-for="row in lines()" :key="row.i + row.text">
                            <label class="flex cursor-pointer items-center gap-2 rounded-xl bg-white px-3 py-2 text-sm ring-1 ring-ink-200" :class="draft.correct.includes(row.i) ? 'ring-2 ring-emerald-500 text-emerald-800' : ''">
                                <input :type="draft.multi ? 'checkbox' : 'radio'" name="correct[]" :value="row.i" class="border-ink-300" :checked="draft.correct.includes(row.i)" x-on:change="pick(row.i, $event.target.checked)">
                                <span x-text="row.text"></span>
                            </label>
                        </template>
                        <p class="text-sm text-ink-500" x-show="lines().length < 2">Type the answers first.</p>
                    </div>
                </div>
                <div class="max-w-xs">
                    <label for="pl-seconds" class="text-sm font-semibold text-ink-800">Time to answer</label>
                    <select id="pl-seconds" name="seconds" class="field mt-1" x-model.number="draft.seconds">
                        @foreach (MeetPolls::TIME_LIMITS as $s)
                            <option value="{{ $s }}">{{ $limitLabel($s) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm"><x-lucide-check class="size-4" /> Save poll</button>
                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="open = false">Cancel</button>
                </div>
            </form>

            @if (empty($polls['drafts']))
                <p class="mt-5 rounded-2xl bg-ink-50 p-6 text-center text-sm text-ink-600 ring-1 ring-ink-100" x-show="!open">No polls ready yet. Add one now, or make one in the {{ $what }} itself.</p>
            @else
                <ul class="mt-5 divide-y divide-ink-100">
                    @foreach ($polls['drafts'] as $poll)
                        <li class="flex flex-col gap-3 py-3 sm:flex-row sm:items-start">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-ink-900">{{ $poll['question'] }}</p>
                                <p class="mt-1 text-xs text-ink-500">
                                    {{ $poll['quiz'] ? 'Quiz' : 'Poll' }} · {{ count($poll['options']) }} answers{{ $poll['multi'] ? ' · more than one allowed' : '' }}{{ $poll['hostsAnswer'] ? ' · hosts answer too' : '' }} · {{ $limitLabel((int) $poll['seconds']) }}
                                </p>
                                <p class="mt-1 text-xs text-ink-600">
                                    @foreach ($poll['options'] as $i => $option)
                                        <span class="mr-2 inline-flex items-center gap-1 {{ $poll['quiz'] && in_array($i, (array) $poll['correct'], true) ? 'font-semibold text-emerald-700' : '' }}">@if ($poll['quiz'] && in_array($i, (array) $poll['correct'], true))<x-lucide-check class="size-3" />@endif{{ $option }}</span>
                                    @endforeach
                                </p>
                            </div>
                            <div class="flex shrink-0 gap-2">
                                <button type="button" class="btn btn-light btn-sm" x-on:click="edit(@js($poll))"><x-lucide-pencil class="size-4" /> Edit</button>
                                <form method="POST" action="{{ route('meetings.polls.destroy', [$room->id, $poll['id']]) }}" data-confirm="Delete this poll?" data-confirm-ok="Delete poll">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-ghost btn-sm text-red-700"><x-lucide-trash-2 class="size-4" /> Delete</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </x-ui.card>

    {{-- the last step of setting it up: start it, or back to the list --}}
    @include('meet.partials.setup-done', ['here' => 'polls'])

    <x-ui.card padding="p-0">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
            <div>
                <h2 class="text-base font-bold text-ink-900">Results</h2>
                <p class="text-sm text-ink-600">Every poll and quiz that ran, newest first. The CSV has who answered what.</p>
            </div>
            @if (! empty($polls['ran']))
                <a href="{{ route('meetings.export.polls', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Export CSV</a>
            @endif
        </div>
        @if (empty($polls['ran']))
            <p class="px-5 py-8 text-center text-sm text-ink-500">Nothing yet. Results show here once you launch a poll in the {{ $what }}.</p>
        @else
            <ul class="divide-y divide-ink-100">
                @foreach ($polls['ran'] as $poll)
                    @php($most = max(1, max($poll['counts'] ?: [0])))
                    <li class="px-5 py-4">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <p class="font-semibold text-ink-900">{{ $poll['question'] }}</p>
                            <p class="text-xs text-ink-500">{{ $poll['quiz'] ? 'Quiz' : 'Poll' }} · {{ number_format($poll['voters']) }} {{ $poll['voters'] === 1 ? 'answer' : 'answers' }}@if ($poll['openedAt']) · {{ \Illuminate\Support\Carbon::createFromTimestampMs($poll['openedAt'])->timezone(\App\Support\MeetTime::HOME)->format('M j, g:i A') }}@endif</p>
                        </div>
                        <div class="mt-3 space-y-2">
                            @foreach ($poll['options'] as $i => $option)
                                @php($n = $poll['counts'][$i] ?? 0)
                                @php($right = $poll['quiz'] && in_array($i, (array) $poll['correct'], true))
                                <div>
                                    <div class="flex items-center justify-between gap-3 text-sm">
                                        <span class="inline-flex items-center gap-1.5 {{ $right ? 'font-semibold text-emerald-700' : 'text-ink-800' }}">@if ($right)<x-lucide-check class="size-3.5" />@endif{{ $option }}</span>
                                        <span class="shrink-0 text-xs font-semibold text-ink-600">{{ $n }} · {{ $poll['voters'] > 0 ? round($n / $poll['voters'] * 100) : 0 }}%</span>
                                    </div>
                                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full {{ $right ? 'bg-emerald-500' : 'bg-brand-500' }}" style="width: {{ round($n / $most * 100) }}%"></div></div>
                                </div>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    <x-ui.card padding="p-0">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
            <div>
                <h2 class="text-base font-bold text-ink-900">Questions people asked</h2>
                <p class="text-sm text-ink-600">From the Q&amp;A in the {{ $what }} ({{ number_format($polls['questionCount']) }} in all). You pick which one shows on the screen in Studio › Questions.</p>
            </div>
            @if ($polls['questionCount'] > 0)
                <a href="{{ route('meetings.export.questions', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Export CSV</a>
            @endif
        </div>
        @if (empty($polls['questions']))
            <p class="px-5 py-8 text-center text-sm text-ink-500">No questions yet. People ask them from the Q&amp;A button in the chat.</p>
        @else
            <ul class="divide-y divide-ink-100">
                @foreach ($polls['questions'] as $q)
                    <li class="flex items-start gap-3 px-5 py-3">
                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-brand-50 text-xs font-bold text-brand-700">{{ mb_strtoupper(mb_substr($q['name'], 0, 1)) }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm [overflow-wrap:anywhere] text-ink-900">{{ $q['body'] }}</p>
                            <p class="mt-0.5 text-xs text-ink-500">{{ $q['name'] }} · {{ $statusLabel[$q['status']] ?? $q['status'] }}</p>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</section>

<script>
    document.addEventListener('alpine:init', () => {
        /** The poll being prepared: its answers (one per line; the right ones point at their line) and its options. */
        window.Alpine.data('pollDrafts', (old, storeUrl, updateBase) => ({
            storeUrl,
            updateBase,
            open: !!old,
            draft: old || { id: null, question: '', optionsText: '', multi: false, quiz: false, hosts: false, correct: [], seconds: 0 },
            lines() {
                return this.draft.optionsText.split(/\r?\n/).map((text, i) => ({ text: text.trim(), i })).filter((row) => row.text !== '');
            },
            pick(i, on) {
                if (!this.draft.multi) this.draft.correct = on ? [i] : [];
                else this.draft.correct = on ? Array.from(new Set(this.draft.correct.concat(i))) : this.draft.correct.filter((n) => n !== i);
            },
            startNew() {
                this.draft = { id: null, question: '', optionsText: '', multi: false, quiz: false, hosts: false, correct: [], seconds: 0 };
                this.open = true;
                this.$nextTick(() => document.getElementById('pl-question').focus());
            },
            edit(poll) {
                this.draft = { id: poll.id, question: poll.question, optionsText: poll.options.join('\n'), multi: poll.multi, quiz: poll.quiz, hosts: !!poll.hostsAnswer, correct: (poll.correct || []).slice(), seconds: poll.seconds || 0 };
                this.open = true;
                this.$nextTick(() => document.getElementById('pl-question').focus());
            },
        }));
    });
</script>
