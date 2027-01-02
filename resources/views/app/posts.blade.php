{{-- The post calendar (/posts, PostCalendarController): what Meetly posted or scheduled on the account's Facebook Pages
     and YouTube channels (videos from the video editor, lives made ahead for meetings), on a month calendar and in a
     list. Once open it asks the platforms how the open ones are doing (posts.refresh). --}}
@php
    $setup = ['posts' => $posts, 'today' => now('Asia/Manila')->format('Y-m-d'), 'urls' => ['refresh' => route('posts.refresh'), 'one' => url('/posts')]];
@endphp
<x-layouts.app title="Post calendar" heading="Post calendar" subheading="Videos you post on Facebook and YouTube from LemonJuice, and the live videos you scheduled for your meetings.">
    <x-slot:actions>
        <a href="{{ route('editor') }}" class="btn btn-light"><x-lucide-scissors class="size-4" /> Video editor</a>
        <a href="{{ route('meetings.index', ['schedule' => 1]) }}" class="btn btn-primary"><x-lucide-calendar-plus class="size-4" /> Schedule a meeting</a>
    </x-slot:actions>

    <div x-data="postCalendar(@js($setup))" x-init="refresh()" class="space-y-6" data-post-calendar>
        @unless ($connected)
            <x-ui.card class="border border-brand-100 bg-brand-50">
                <div class="flex flex-wrap items-center gap-4">
                    <x-lucide-plug class="size-8 shrink-0 text-brand-600" />
                    <div class="min-w-0 flex-[1_1_14rem]">
                        <h2 class="text-base font-bold text-ink-900">Connect your Facebook Page or YouTube channel</h2>
                        <p class="mt-1 text-sm text-ink-700">Do it once in Settings › Live streaming. Then post videos from the Video editor, and schedule live videos when you make a meeting.</p>
                    </div>
                    <a href="{{ route('streaming.index') }}" class="btn btn-primary"><x-lucide-settings class="size-4" /> Open Settings</a>
                </div>
            </x-ui.card>
        @endunless

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
            {{-- The month --}}
            <x-ui.card padding="p-4 sm:p-5">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h2 class="text-lg font-bold text-ink-900" x-text="monthLabel()"></h2>
                    <div class="flex items-center gap-1">
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(-1)" aria-label="Last month"><x-lucide-chevron-left class="size-4" /></button>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="goToday()">Today</button>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(1)" aria-label="Next month"><x-lucide-chevron-right class="size-4" /></button>
                    </div>
                </div>
                <div class="grid grid-cols-7 gap-1 text-center text-[11px] font-bold tracking-wide text-ink-500 uppercase">
                    <template x-for="d in ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']"><div class="py-1" x-text="d"></div></template>
                </div>
                <div class="grid grid-cols-7 gap-1">
                    <template x-for="cell in cells()" :key="cell.key">
                        <button type="button" class="flex min-h-20 flex-col items-stretch gap-1 rounded-xl p-1.5 text-left ring-1 transition sm:min-h-24"
                            :class="[cell.inMonth ? 'bg-white ring-ink-100 hover:ring-brand-300' : 'bg-ink-50/60 ring-transparent text-ink-500', picked === cell.day ? 'ring-2 ring-brand-500' : '']"
                            x-on:click="picked = picked === cell.day ? null : cell.day" :aria-label="cell.day" :data-day="cell.day">
                            <span class="grid size-6 place-items-center rounded-full text-xs font-bold"
                                :class="cell.day === today ? 'bg-brand-600 text-white' : (cell.inMonth ? 'text-ink-800' : 'text-ink-500')" x-text="cell.n"></span>
                            <template x-for="p in cell.posts.slice(0, 3)" :key="p.id">
                                <span class="flex items-center gap-1 truncate rounded-md px-1 py-0.5 text-[10px] leading-tight font-semibold"
                                    :class="chip(p)" :title="p.title + ' · ' + p.where + ' · ' + p.statusLabel">
                                    <span class="size-1.5 shrink-0 rounded-full" :class="p.platform === 'facebook' ? 'bg-[#1877F2]' : 'bg-[#FF0033]'"></span>
                                    <span class="truncate" x-text="p.time + ' ' + p.title"></span>
                                </span>
                            </template>
                            <span class="text-[10px] font-semibold text-ink-500" x-show="cell.posts.length > 3" x-text="'+' + (cell.posts.length - 3) + ' more'"></span>
                        </button>
                    </template>
                </div>
                <p class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-ink-500">
                    <span class="flex items-center gap-1.5"><span class="size-2 rounded-full bg-[#1877F2]"></span> Facebook</span>
                    <span class="flex items-center gap-1.5"><span class="size-2 rounded-full bg-[#FF0033]"></span> YouTube</span>
                    <span>Times are Philippine time.</span>
                </p>
            </x-ui.card>

            {{-- The list --}}
            <div class="space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-base font-bold text-ink-900" x-text="picked ? dayLabel(picked) : 'Coming up and recent'"></h2>
                    <div class="flex items-center gap-2">
                        <span class="flex items-center gap-1 text-xs text-ink-500" x-show="checking"><x-lucide-loader-circle class="size-3.5 animate-spin" /> Checking…</span>
                        <button type="button" class="btn btn-ghost btn-sm" x-show="picked" x-on:click="picked = null">Show all</button>
                    </div>
                </div>
                <template x-if="shown().length === 0">
                    <x-ui.card class="text-center">
                        <x-lucide-calendar-days class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                        <p class="mt-3 text-sm text-ink-600" x-text="picked ? 'Nothing on this day.' : 'Nothing posted yet. In the Video editor, save a video, then press Post to Facebook or Upload to YouTube. When you schedule a meeting, choose a Page or channel to make its live video ahead.'"></p>
                    </x-ui.card>
                </template>
                <template x-for="p in shown()" :key="p.id">
                    <article class="rounded-2xl bg-white p-4 shadow-soft ring-1 ring-ink-100" :data-post="p.id">
                        <div class="flex items-start gap-3">
                            <span class="grid size-9 shrink-0 place-items-center rounded-xl text-white" :class="p.platform === 'facebook' ? 'bg-[#1877F2]' : 'bg-[#FF0033]'">
                                <template x-if="p.platform === 'facebook'"><x-lucide-facebook class="size-4" /></template>
                                <template x-if="p.platform !== 'facebook'"><x-lucide-youtube class="size-4" /></template>
                            </span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-bold text-ink-900" x-text="p.title"></p>
                                <p class="truncate text-xs text-ink-500" x-text="(p.kind === 'live' ? 'Live video · ' : 'Video · ') + p.where"></p>
                                <p class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                                    <span class="badge" :class="badge(p)" x-text="p.statusLabel"></span>
                                    <span class="text-ink-600" x-text="p.whenLabel"></span>
                                    <template x-if="p.privacy && p.platform === 'youtube'"><span class="text-ink-500" x-text="'· ' + privacyLabel(p.privacy)"></span></template>
                                </p>
                                <p class="mt-1 text-xs text-red-700" x-show="p.error" x-text="p.error"></p>
                            </div>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-1.5" x-show="p.url || p.meetingUrl || p.canChange">
                            <template x-if="p.url && !['cancelled', 'deleted'].includes(p.status)">
                                <a :href="p.url" target="_blank" rel="noopener" class="btn btn-light btn-sm"><x-lucide-external-link class="size-3.5" /> Open</a>
                            </template>
                            <template x-if="p.url && p.kind === 'live' && p.status === 'scheduled'">
                                <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(p.url, 'Link copied')"><x-lucide-copy class="size-3.5" /> Copy link</button>
                            </template>
                            <template x-if="p.meetingUrl">
                                <a :href="p.meetingUrl" class="btn btn-ghost btn-sm"><x-lucide-video class="size-3.5" /> Meeting</a>
                            </template>
                            <template x-if="p.canChange">
                                <button type="button" class="btn btn-ghost btn-sm" x-on:click="editing = editing === p.id ? null : p.id; when = p.local"><x-lucide-calendar-clock class="size-3.5" /> Change time</button>
                            </template>
                            <template x-if="p.canChange">
                                <button type="button" class="btn btn-ghost btn-sm text-red-700" x-on:click="cancel(p)"><x-lucide-x class="size-3.5" /> Cancel</button>
                            </template>
                        </div>
                        <div class="mt-3 flex flex-wrap items-end gap-2 rounded-xl bg-ink-50 p-3 ring-1 ring-ink-100" x-show="editing === p.id" x-cloak>
                            <label class="min-w-0 flex-1 text-xs font-semibold text-ink-700">New time (Philippine time)
                                <input type="datetime-local" class="field mt-1" x-model="when" :min="soonest()">
                            </label>
                            <button type="button" class="btn btn-primary btn-sm" x-on:click="reschedule(p)" :disabled="busy"><x-lucide-check class="size-3.5" /> Save</button>
                        </div>
                    </article>
                </template>
            </div>
        </div>
    </div>

    <script>
        window.postCalendar = (setup) => ({
            posts: setup.posts,
            today: setup.today,
            year: Number(setup.today.slice(0, 4)),
            month: Number(setup.today.slice(5, 7)) - 1,
            picked: null,
            editing: null,
            when: '',
            busy: false,
            checking: false,
            async refresh() {
                this.checking = true;
                try {
                    const data = await Meetly.api('POST', setup.urls.refresh);
                    this.posts = data.data.posts;
                } catch (e) {
                    // the list as it was
                } finally {
                    this.checking = false;
                }
            },
            pad: (n) => String(n).padStart(2, '0'),
            monthLabel() {
                return new Date(this.year, this.month, 1).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' });
            },
            dayLabel(day) {
                const [y, m, d] = day.split('-').map(Number);
                return new Date(y, m - 1, d).toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric' });
            },
            move(step) {
                const at = new Date(this.year, this.month + step, 1);
                this.year = at.getFullYear();
                this.month = at.getMonth();
            },
            goToday() {
                this.year = Number(this.today.slice(0, 4));
                this.month = Number(this.today.slice(5, 7)) - 1;
                this.picked = null;
            },
            cells() {
                const first = new Date(this.year, this.month, 1);
                const start = new Date(this.year, this.month, 1 - first.getDay());
                const byDay = {};
                for (const p of this.posts) (byDay[p.day] = byDay[p.day] || []).push(p);
                const out = [];
                for (let i = 0; i < 42; i++) {
                    const at = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
                    const day = at.getFullYear() + '-' + this.pad(at.getMonth() + 1) + '-' + this.pad(at.getDate());
                    out.push({ key: day, day, n: at.getDate(), inMonth: at.getMonth() === this.month, posts: (byDay[day] || []).slice().sort((a, b) => a.ts - b.ts) });
                }
                return out;
            },
            shown() {
                if (this.picked) return this.posts.filter((p) => p.day === this.picked).sort((a, b) => a.ts - b.ts);
                const now = Date.now() / 1000;
                const coming = this.posts.filter((p) => p.ts >= now - 3600).sort((a, b) => a.ts - b.ts);
                const past = this.posts.filter((p) => p.ts < now - 3600).sort((a, b) => b.ts - a.ts);
                return coming.concat(past).slice(0, 60);
            },
            chip(p) {
                if (['failed'].includes(p.status)) return 'bg-red-50 text-red-700';
                if (['cancelled', 'deleted'].includes(p.status)) return 'bg-ink-100 text-ink-500 line-through';
                return p.platform === 'facebook' ? 'bg-[#1877F2]/10 text-[#0b4fb3]' : 'bg-[#FF0033]/10 text-[#b0001f]';
            },
            badge(p) {
                return {
                    scheduled: 'bg-lemon-100 text-ink-800 ring-1 ring-lemon-300',
                    waiting: 'bg-lemon-100 text-ink-800 ring-1 ring-lemon-300',
                    processing: 'bg-amber-50 text-amber-800 ring-1 ring-amber-200',
                    uploading: 'bg-amber-50 text-amber-800 ring-1 ring-amber-200',
                    published: 'bg-brand-50 text-brand-700 ring-1 ring-brand-100',
                    live: 'bg-red-600 text-white',
                    failed: 'bg-red-50 text-red-700 ring-1 ring-red-100',
                }[p.status] || 'bg-ink-100 text-ink-700 ring-1 ring-ink-200';
            },
            privacyLabel: (v) => ({ public: 'Public', unlisted: 'Unlisted', private: 'Private' })[v] || v,
            // Philippine time (UTC+8, no summer time), whatever the computer's own
            soonest: () => new Date(Date.now() + (8 * 60 + 11) * 60000).toISOString().slice(0, 16),
            replace(row) {
                const i = this.posts.findIndex((x) => x.id === row.id);
                if (i >= 0) this.posts.splice(i, 1, row);
            },
            async reschedule(p) {
                if (!this.when) return Meetly.toast('Pick the new date and time.', 'error');
                this.busy = true;
                try {
                    const data = await Meetly.api('PUT', setup.urls.one + '/' + p.id, { publishAt: this.when + ':00+08:00' });
                    this.replace(data.data.post);
                    this.editing = null;
                    Meetly.toast(data.message);
                } catch (e) {
                    Meetly.toast(e.message, 'error');
                } finally {
                    this.busy = false;
                }
            },
            async cancel(p) {
                const ok = await Meetly.confirm({
                    title: 'Cancel “' + p.title + '”?',
                    body: p.platform === 'facebook' ? 'The video is removed from your Page before it goes up.' : 'It won’t go public: the video stays private on your channel.',
                    ok: 'Cancel it', cancel: 'Keep it',
                });
                if (!ok) return;
                try {
                    const data = await Meetly.api('DELETE', setup.urls.one + '/' + p.id);
                    this.replace(data.data.post);
                    Meetly.toast(data.message);
                } catch (e) {
                    Meetly.toast(e.message, 'error');
                }
            },
        });
    </script>
</x-layouts.app>
