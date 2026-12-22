{{-- The webinar form's first choice: Live, or a Pre-recorded video (paid plans) that plays by itself at the set time,
     with the video picked from the library or uploaded here. The page's x-data is webinarForm() (meet-webinar-form.js);
     $recorded comes from WebinarsController@index. --}}
<fieldset>
    <legend class="field-label">What kind of webinar</legend>
    <div class="grid gap-2 sm:grid-cols-2">
        <label class="flex cursor-pointer items-start gap-3 rounded-xl p-3 ring-1" :class="!isRecorded ? 'bg-brand-50 ring-brand-300' : 'ring-ink-200 hover:bg-ink-50'">
            <input type="radio" name="webinarKind" value="live" class="mt-0.5" x-model="form.webinarKind">
            <span class="text-sm"><span class="flex items-center gap-1.5 font-semibold text-ink-900"><x-lucide-radio class="size-4" /> Live</span><span class="block text-ink-600">You and your guests talk on the stage.</span></span>
        </label>
        <label class="flex cursor-pointer items-start gap-3 rounded-xl p-3 ring-1" :class="isRecorded ? 'bg-brand-50 ring-brand-300' : 'ring-ink-200 hover:bg-ink-50'">
            <input type="radio" name="webinarKind" value="recorded" class="mt-0.5" x-model="form.webinarKind">
            <span class="text-sm">
                <span class="flex flex-wrap items-center gap-1.5 font-semibold text-ink-900"><x-lucide-clapperboard class="size-4" /> Pre-recorded video
                    @unless ($recorded['allowed'])<x-ui.badge color="amber">Starter plan</x-ui.badge>@endunless
                </span>
                <span class="block text-ink-600">A video plays by itself at the set time. Nobody needs to be there.</span>
            </span>
        </label>
    </div>
</fieldset>

<div x-show="isRecorded" x-cloak class="space-y-3 rounded-2xl p-4 ring-1 ring-ink-200" data-recorded-video>
    @unless ($recorded['allowed'])
        <p class="flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
            <x-lucide-lock class="mt-0.5 size-4 shrink-0" />
            <span>Pre-recorded webinars come with the Starter plan and up. <a href="{{ $recorded['plansUrl'] }}" class="font-semibold underline">See plans under Billing</a></span>
        </p>
    @else
        <input type="hidden" name="videoMediaId" :value="form.videoMediaId || ''">
        <input type="hidden" name="videoSeconds" :value="form.videoSeconds || ''">

        <div class="flex items-baseline justify-between gap-4">
            <p class="text-sm font-semibold text-ink-800">The video</p>
            <p class="text-xs text-ink-500" x-show="form.videoSeconds">Runs for <strong class="text-ink-800" x-text="clock(form.videoSeconds)"></strong>, the video's length</p>
        </div>

        {{-- the one picked --}}
        <div class="flex items-center gap-3 rounded-xl bg-ink-50 p-2.5 ring-1 ring-ink-100" x-show="form.videoMediaId && !picking">
            <span class="grid h-10 w-16 shrink-0 place-items-center overflow-hidden rounded-lg bg-ink-900 text-white/70">
                <template x-if="chosen && chosen.thumb"><img :src="chosen.thumb" alt="" class="h-full w-full object-cover"></template>
                <template x-if="!chosen || !chosen.thumb"><x-lucide-film class="size-5" /></template>
            </span>
            <span class="min-w-0 flex-1 text-sm">
                <span class="block truncate font-semibold text-ink-900" x-text="form.videoName || 'Your video'"></span>
                <span class="block text-xs text-ink-500" x-text="clock(form.videoSeconds) + (chosen ? ' · ' + chosen.size : '')"></span>
            </span>
            <button type="button" class="btn btn-light btn-sm" x-on:click="picking = true">Change</button>
        </div>

        {{-- picking one: from the library, or a new upload --}}
        <div x-show="!form.videoMediaId || picking" class="space-y-2">
            <template x-if="rec.videos.length">
                <ul class="max-h-64 space-y-1 overflow-y-auto rounded-xl p-1 ring-1 ring-ink-100">
                    <template x-for="video in rec.videos" :key="video.id">
                        <li>
                            <button type="button" class="flex w-full items-center gap-3 rounded-lg p-1.5 text-left hover:bg-ink-50" :class="Number(form.videoMediaId) === video.id ? 'bg-brand-50' : ''" x-on:click="pick(video)">
                                <span class="grid h-10 w-16 shrink-0 place-items-center overflow-hidden rounded-md bg-ink-900 text-white/70">
                                    <template x-if="video.thumb"><img :src="video.thumb" alt="" class="h-full w-full object-cover" loading="lazy"></template>
                                    <template x-if="!video.thumb"><x-lucide-film class="size-4" /></template>
                                </span>
                                <span class="min-w-0 flex-1 text-sm">
                                    <span class="block truncate font-semibold text-ink-900" x-text="video.name"></span>
                                    <span class="block text-xs text-ink-500" x-text="(video.seconds ? clock(video.seconds) + ' · ' : '') + video.size + (video.date ? ' · ' + video.date : '')"></span>
                                </span>
                            </button>
                        </li>
                    </template>
                </ul>
            </template>
            <p class="text-sm text-ink-600" x-show="!rec.videos.length">No videos in your library yet. Upload the one the webinar plays.</p>

            <div class="flex flex-wrap items-center gap-2">
                <label class="btn btn-light btn-sm cursor-pointer" :class="upload ? 'pointer-events-none opacity-60' : ''">
                    <x-lucide-upload class="size-3.5" /> Upload a video
                    <input type="file" class="sr-only" accept="video/mp4,video/quicktime,video/x-m4v,.mp4,.m4v,.mov" x-on:change="chooseFile($event)" :disabled="upload">
                </label>
                <button type="button" class="btn btn-ghost btn-sm" x-show="form.videoMediaId && picking" x-on:click="picking = false">Keep the one I picked</button>
                <span class="text-xs text-ink-500">MP4, so it plays on every phone.</span>
            </div>

            <div x-show="upload" class="rounded-xl bg-ink-50 p-3 ring-1 ring-ink-100" aria-live="polite">
                <p class="flex items-center justify-between gap-3 text-sm"><span class="truncate font-semibold text-ink-900" x-text="upload ? 'Uploading ' + upload.name : ''"></span><span class="tabular-nums text-ink-600" x-text="upload ? Math.round(upload.progress * 100) + '%' : ''"></span></p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-ink-200"><div class="h-full rounded-full bg-brand-600 transition-all" :style="'width:' + (upload ? Math.round(upload.progress * 100) : 0) + '%'"></div></div>
                <p class="mt-1 text-xs text-ink-500">Keep this page open until it's done.</p>
            </div>
        </div>

        <p class="flex items-start gap-2 rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" x-show="videoError" role="alert">
            <x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" />
            <span><span x-text="videoError"></span> <a href="{{ $recorded['storageUrl'] }}" class="font-semibold underline" x-show="tooBig">Add more storage under Billing</a></span>
        </p>

        <p class="text-xs text-ink-500" data-storage-left>
            Your storage: <span x-text="bytes(rec.used)"></span> of <span x-text="bytes(rec.cap)"></span> used, <strong class="text-ink-700" x-text="bytes(left)"></strong> left.
            <a href="{{ $recorded['storageUrl'] }}" class="font-semibold text-brand-700 hover:underline">Add storage</a>
        </p>
        <p class="text-xs text-ink-500">At the set time the video plays for everyone from the start; people who come late join in the middle. The webinar ends with the video. Delete the video once it's over to free the space.</p>
    @endunless
</div>
