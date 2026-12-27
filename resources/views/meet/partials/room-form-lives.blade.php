{{-- The meeting / webinar form: its live video made ahead on Facebook and YouTube (LivesAhead; paid plans), for the date
     and time above. $livePlaces and $livesPaid come from the view composer (AppServiceProvider). Without a date, or for a
     pre-recorded webinar, there is nothing to make. --}}
<div class="space-y-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-show="dated && form.webinarKind !== 'recorded'" data-lives-ahead
    x-effect="if (!Array.isArray(form.lives)) form.lives = []; if (!form.livePrivacy) form.livePrivacy = 'public'"
    @if (session('form')) x-init="form.lives = @js(array_values(array_map('intval', (array) old('lives', [])))); form.livePrivacy = @js((string) old('livePrivacy', 'public'))" @endif>
    <div class="flex items-start gap-3">
        <x-lucide-radio class="mt-0.5 size-5 shrink-0 text-brand-600" />
        <div class="min-w-0 flex-1 text-sm">
            <p class="font-semibold text-ink-900">Schedule its live video on Facebook or YouTube <span class="font-normal text-ink-500">(optional)</span></p>
            <p class="text-ink-600">Made now for this date and time, so your followers get a reminder and a link to share early. When you go live from the {{ $noun }}, it goes live on that same video.</p>
        </div>
    </div>
    @if (! $livesPaid)
        <p class="flex flex-wrap items-center gap-2 text-sm text-ink-700" data-lives-upsell>
            Going live and scheduling lives is on the Starter plan.
            <a href="{{ route('billing.index') }}#plans" class="font-semibold text-brand-700 hover:underline">See the plans</a>
        </p>
    @elseif (! $livePlaces)
        <p class="text-sm text-ink-700">First connect your Facebook Page or YouTube channel in <a href="{{ route('streaming.index') }}" class="font-semibold text-brand-700 hover:underline">Settings › Live streaming</a>.</p>
    @else
        <input type="hidden" name="livesForm" value="1">
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach ($livePlaces as $place)
                <label class="flex items-center gap-2.5 rounded-xl bg-white px-3 py-2 text-sm ring-1 ring-ink-200 has-checked:ring-2 has-checked:ring-brand-500">
                    <input type="checkbox" name="lives[]" value="{{ $place['id'] }}" class="checkbox" x-model.number="form.lives">
                    <span class="grid size-6 shrink-0 place-items-center rounded-lg text-white {{ $place['platform'] === 'facebook' ? 'bg-[#1877F2]' : 'bg-[#FF0033]' }}">
                        <x-dynamic-component :component="'lucide-'.$place['platform']" class="size-3.5" />
                    </span>
                    <span class="min-w-0 truncate font-semibold text-ink-900">{{ $place['name'] }}</span>
                </label>
            @endforeach
        </div>
        @php($youtubeIds = collect($livePlaces)->where('platform', 'youtube')->pluck('id')->values()->all())
        @if ($youtubeIds)
            <div x-show="form.lives.some((id) => @js($youtubeIds).includes(Number(id)))">
                <label for="mf-live-privacy" class="field-label">Who can watch on YouTube</label>
                <select id="mf-live-privacy" name="livePrivacy" class="field" x-model="form.livePrivacy">
                    <option value="public">Everyone (public)</option>
                    <option value="unlisted">Anyone with the link (unlisted)</option>
                    <option value="private">Only you (private)</option>
                </select>
            </div>
        @endif
        @if (collect($livePlaces)->contains('platform', 'facebook'))
            <p class="field-hint">Facebook takes a scheduled live at most a week ahead: for a later date LemonJuice makes it when the day is near. The links show on the {{ $noun }}’s page and in the Post calendar.</p>
        @else
            <p class="field-hint">Its link shows on the {{ $noun }}’s page and in the Post calendar.</p>
        @endif
    @endif
</div>
