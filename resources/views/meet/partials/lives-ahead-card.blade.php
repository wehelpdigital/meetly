{{-- A meeting's page, Share: its live videos made ahead on Facebook and YouTube ($livesAhead, LivesAhead::forRoom),
     with their links to share early. They are chosen in the meeting's own form. --}}
@if ($livesAhead)
    <x-ui.card data-lives-ahead-card>
        <div class="flex items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-red-50 text-red-600"><x-lucide-radio class="size-5" /></span>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-ink-900">Its live videos, scheduled ahead</h2>
                <p class="mt-1 text-sm text-ink-600">Share these links early: followers can set a reminder. When you go live from the {{ $what }}, it goes live on these.</p>
            </div>
        </div>
        <ul class="mt-4 divide-y divide-ink-100">
            @foreach ($livesAhead as $live)
                <li class="flex flex-wrap items-center gap-3 py-3" data-live-ahead="{{ $live['id'] }}">
                    <span class="grid size-8 shrink-0 place-items-center rounded-lg text-white {{ $live['platform'] === 'facebook' ? 'bg-[#1877F2]' : 'bg-[#FF0033]' }}">
                        <x-dynamic-component :component="'lucide-'.$live['platform']" class="size-4" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink-900">{{ $live['where'] }}</p>
                        <p class="text-xs {{ $live['status'] === 'failed' ? 'text-red-700' : 'text-ink-500' }}">
                            {{ $live['statusLabel'] }}@if ($live['status'] === 'waiting') — Facebook takes it a week before @endif
                            @if ($live['error']) · {{ $live['error'] }} @endif
                        </p>
                    </div>
                    @if ($live['url'] && in_array($live['status'], ['scheduled', 'live'], true))
                        <a href="{{ $live['url'] }}" target="_blank" rel="noopener" class="btn btn-light btn-sm"><x-lucide-external-link class="size-3.5" /> Open</a>
                        <button type="button" class="btn btn-primary btn-sm" x-on:click="Meetly.copy(@js($live['url']), 'Link copied')"><x-lucide-copy class="size-3.5" /> Copy link</button>
                    @endif
                </li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-ink-500">To add or remove one, edit the {{ $what }} on the <a href="{{ route($area . '.index') }}" class="font-semibold text-brand-700 hover:underline">{{ ucfirst($area) }}</a> page. All of them: <a href="{{ route('posts.index') }}" class="font-semibold text-brand-700 hover:underline">Post calendar</a>.</p>
    </x-ui.card>
@endif
