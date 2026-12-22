{{-- How a meeting / webinar repeats (App\Services\Meet\MeetRepeats): every day, weekday, week (on chosen days), 2 weeks
     or month (the same date, or the same weekday), until never / after N times / a date. form.repeat = {freq, days,
     monthly, ends, count, until}; the page's x-data has form and dated. --}}
<div class="mt-3 space-y-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-show="dated" x-cloak data-repeat
    x-init="$watch('form.date', () => meetlyRepeat.dateChanged(form))">
    <div class="grid gap-3 sm:grid-cols-2">
        <div>
            <label for="mf-repeat" class="field-label text-xs">Repeats</label>
            <select id="mf-repeat" name="repeat[freq]" class="field" x-model="form.repeat.freq" :disabled="!dated" x-on:change="meetlyRepeat.dateChanged(form, true)">
                <option value="none">Does not repeat</option>
                @foreach (\App\Services\Meet\MeetRepeats::FREQS as $freqKey => $freqLabel)
                    <option value="{{ $freqKey }}">{{ $freqLabel }}</option>
                @endforeach
            </select>
        </div>
        <div x-show="form.repeat.freq !== 'none'" x-cloak>
            <label for="mf-repeat-ends" class="field-label text-xs">Ends</label>
            <select id="mf-repeat-ends" name="repeat[ends]" class="field" x-model="form.repeat.ends" :disabled="!dated || form.repeat.freq === 'none'">
                <option value="never">Never</option>
                <option value="count">After a number of times</option>
                <option value="until">On a date</option>
            </select>
        </div>
    </div>

    <fieldset x-show="['weekly', 'biweekly'].includes(form.repeat.freq)" x-cloak>
        <legend class="field-label text-xs">On these days</legend>
        <div class="flex flex-wrap gap-1.5">
            @foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'] as $dayNumber => $dayName)
                <label class="cursor-pointer">
                    <input type="checkbox" name="repeat[days][]" value="{{ $dayNumber }}" class="peer sr-only" x-model.number="form.repeat.days"
                        :disabled="!dated || !['weekly', 'biweekly'].includes(form.repeat.freq)">
                    <span class="grid h-9 w-11 place-items-center rounded-xl bg-white text-xs font-bold text-ink-700 ring-1 ring-ink-200 transition peer-checked:bg-brand-600 peer-checked:text-white peer-checked:ring-brand-600 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500">{{ $dayName }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>

    <fieldset x-show="form.repeat.freq === 'monthly'" x-cloak>
        <legend class="field-label text-xs">Each month on</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            <label class="flex items-center gap-2 rounded-xl bg-white px-3 py-2 text-sm ring-1 ring-ink-200">
                <input type="radio" name="repeat[monthly]" value="date" class="radio" x-model="form.repeat.monthly" :disabled="!dated || form.repeat.freq !== 'monthly'">
                <span x-text="meetlyRepeat.monthDay(form.date)">The same date</span>
            </label>
            <label class="flex items-center gap-2 rounded-xl bg-white px-3 py-2 text-sm ring-1 ring-ink-200">
                <input type="radio" name="repeat[monthly]" value="weekday" class="radio" x-model="form.repeat.monthly" :disabled="!dated || form.repeat.freq !== 'monthly'">
                <span x-text="meetlyRepeat.monthWeekday(form.date)">The same weekday</span>
            </label>
        </div>
    </fieldset>

    <div class="grid gap-3 sm:grid-cols-2" x-show="form.repeat.freq !== 'none' && form.repeat.ends !== 'never'" x-cloak>
        <div x-show="form.repeat.ends === 'count'">
            <label for="mf-repeat-count" class="field-label text-xs">How many times in all</label>
            <input id="mf-repeat-count" type="number" name="repeat[count]" min="2" max="{{ \App\Services\Meet\MeetRepeats::MAX_COUNT }}" class="field" x-model.number="form.repeat.count"
                :disabled="!dated || form.repeat.freq === 'none' || form.repeat.ends !== 'count'">
        </div>
        <div x-show="form.repeat.ends === 'until'">
            <label for="mf-repeat-until" class="field-label text-xs">Last date</label>
            <input id="mf-repeat-until" type="date" name="repeat[until]" class="field" :min="form.date" x-model="form.repeat.until"
                :disabled="!dated || form.repeat.freq === 'none' || form.repeat.ends !== 'until'">
        </div>
    </div>

    <p class="flex items-start gap-2 text-sm text-ink-700" x-show="form.repeat.freq !== 'none'" x-cloak data-repeat-summary>
        <x-lucide-repeat class="mt-0.5 size-4 shrink-0 text-brand-600" />
        <span><strong x-text="meetlyRepeat.summary(form)"></strong>. The same link every time, and the reminders go before each date.</span>
    </p>
</div>

@once
    <script>
        // The words of the repeat block (the server says the same: App\Services\Meet\MeetRepeats::label).
        window.meetlyRepeat = window.meetlyRepeat || (() => {
            const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            const day = (date) => {
                const d = date ? new Date(date + 'T12:00:00') : null;
                return d && !isNaN(d) ? d : null;
            };
            const ord = (n) => n + (n % 10 === 1 && n % 100 !== 11 ? 'st' : n % 10 === 2 && n % 100 !== 12 ? 'nd' : n % 10 === 3 && n % 100 !== 13 ? 'rd' : 'th');
            const nth = (d) => {
                const n = Math.floor((d.getDate() - 1) / 7) + 1;
                return n >= 5 ? 'last' : ord(n);
            };
            const time = (t) => {
                const m = /^(\d{1,2}):(\d{2})/.exec(t || '');
                if (!m) return '';
                const h = +m[1];
                return ((h % 12) || 12) + ':' + m[2] + ' ' + (h < 12 ? 'AM' : 'PM');
            };
            const list = (days) => {
                const sorted = [...new Set(days.map(Number))].sort((a, b) => ((a + 6) % 7) - ((b + 6) % 7));
                const names = sorted.map((n) => (sorted.length > 2 ? DAYS[n].slice(0, 3) : DAYS[n]));
                return names.length <= 1 ? (names[0] || 'week') : names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1];
            };
            return {
                monthDay(date) {
                    const d = day(date);
                    return d ? 'Day ' + d.getDate() + ' (the ' + ord(d.getDate()) + ')' : 'The same date';
                },
                monthWeekday(date) {
                    const d = day(date);
                    return d ? 'The ' + nth(d) + ' ' + DAYS[d.getDay()] : 'The same weekday';
                },
                /** a new date (or a new choice of weekly): its weekday becomes the day, unless several were picked */
                dateChanged(form, picked) {
                    const d = day(form.date);
                    if (!d || !form.repeat || !['weekly', 'biweekly'].includes(form.repeat.freq)) return;
                    if (!Array.isArray(form.repeat.days) || form.repeat.days.length <= 1 || (picked && !form.repeat.days.length)) form.repeat.days = [d.getDay()];
                },
                summary(form) {
                    const r = form.repeat || {};
                    const d = day(form.date);
                    if (!d) return 'Pick the first date';
                    const what = {
                        daily: 'Every day',
                        weekdays: 'Every weekday',
                        weekly: 'Every ' + list(r.days || []),
                        biweekly: 'Every 2 weeks on ' + list(r.days || []),
                        monthly: 'Every month on the ' + (r.monthly === 'weekday' ? nth(d) + ' ' + DAYS[d.getDay()] : ord(d.getDate())),
                    }[r.freq] || '';
                    let out = what + ' at ' + time(form.time);
                    if (r.ends === 'count' && r.count) out += ', ' + r.count + ' times';
                    if (r.ends === 'until' && r.until) out += ', until ' + new Date(r.until + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
                    return out;
                },
            };
        })();
    </script>
@endonce
