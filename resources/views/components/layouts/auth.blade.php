@props(['title' => null, 'description' => null, 'noindex' => false])
<!DOCTYPE html>
<html lang="en-PH">
<head>
    @include('partials.head')
    <x-seo :title="$title" :description="$description" :noindex="$noindex" />
</head>
<body class="min-h-screen bg-white">
    <div class="grid min-h-screen lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
        <div class="flex flex-col px-5 py-6 sm:px-10 lg:px-16">
            <a href="{{ route('home') }}" class="self-start rounded-lg" aria-label="Meetly home"><x-brand.logo /></a>
            <div class="flex flex-1 items-center justify-center py-10">
                <div class="w-full max-w-md">
                    {{ $slot }}
                </div>
            </div>
            <p class="text-center text-xs text-ink-500 lg:text-left">
                © {{ now()->year }} Meetly · <a href="{{ route('privacy') }}" class="hover:text-ink-800">Privacy</a> · <a href="{{ route('terms') }}" class="hover:text-ink-800">Terms</a>
            </p>
        </div>
        <aside class="relative hidden overflow-hidden bg-ink-950 lg:block" aria-hidden="true">
            <img src="{{ asset('images/auth/side.webp') }}" alt="" class="absolute inset-0 size-full object-cover opacity-80" loading="eager">
            <div class="absolute inset-0 bg-gradient-to-t from-ink-950 via-ink-950/40 to-brand-900/20"></div>
            <div class="absolute inset-x-0 bottom-0 p-12 text-white">
                <span class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-bold tracking-wide uppercase ring-1 ring-white/20 backdrop-blur"><span class="live-dot"></span> Live Studio included</span>
                <p class="mt-5 max-w-lg text-4xl leading-tight font-extrabold tracking-tight">Zoom-style meetings.<br>Better, cheaper, easier.</p>
                <ul class="mt-6 space-y-2 text-sm text-white/85">
                    <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> Free for up to 3 people — no card needed</li>
                    <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> ₱200/month for meetings of up to 10</li>
                    <li class="flex items-center gap-2"><x-lucide-check class="size-4 text-emerald-400" /> Record, edit and share — all in your browser</li>
                </ul>
            </div>
        </aside>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
</body>
</html>
