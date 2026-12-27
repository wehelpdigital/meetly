<x-layouts.marketing
    title="Contact LemonJuice.io Support & Sales"
    description="Questions about LemonJuice, billing, GCash or PayPal payments, your account or a partnership? Send us a message and a real person will get back to you."
    :canonical="route('contact')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Contact" eyebrow="Contact"
        title="We're here to help"
        lead="Questions about a payment, a meeting or a partnership? Send us a message. A real person reads every one." />

    <section class="pb-16 sm:pb-24">
        <div class="container-page grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,0.75fr)] lg:gap-10">
            {{-- Form --}}
            <div class="self-start rounded-[2rem] bg-white p-6 shadow-lift ring-1 ring-ink-100 sm:p-10">
                <h2 class="text-2xl font-extrabold tracking-tight text-ink-900">Send us a message</h2>
                <p class="mt-1 text-sm text-ink-500">All fields are required.</p>

                @if (session('status') || session('success'))
                    <div class="mt-6 flex items-start gap-3 rounded-2xl bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">
                        <x-lucide-circle-check class="mt-0.5 size-5 shrink-0" />
                        <p>{{ session('status') ?? session('success') }}</p>
                    </div>
                @endif

                @if ($formAction)
                    <form method="POST" action="{{ $formAction }}" class="mt-8 space-y-5" x-data="{ sending: false }" x-on:submit="sending = true">
                        @csrf
                @else
                    <div class="mt-6 flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
                        <x-lucide-info class="mt-0.5 size-5 shrink-0" />
                        <p>Our contact form is being set up. Meanwhile, e-mail us at <a href="mailto:{{ $supportEmail }}" class="font-bold underline">{{ $supportEmail }}</a>.</p>
                    </div>
                    <form class="mt-8 space-y-5" aria-disabled="true" onsubmit="return false">
                @endif
                        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                            <x-ui.input name="name" label="Your name" autocomplete="name" required maxlength="100" :value="auth()->user()?->name" />
                            <x-ui.input name="email" type="email" label="E-mail" autocomplete="email" required maxlength="190" :value="auth()->user()?->email" />
                        </div>
                        <div>
                            <label for="f-category" class="field-label">What is it about?</label>
                            <select id="f-category" name="category" required class="field" @error('category') aria-invalid="true" aria-describedby="f-category-error" @enderror>
                                @foreach ($categories as $value => $label)
                                    <option value="{{ $value }}" @selected(old('category', request('topic')) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('category')<p id="f-category-error" class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <x-ui.input name="subject" label="Subject" required maxlength="150" />
                        <div>
                            <label for="f-message" class="field-label">Message</label>
                            <textarea id="f-message" name="message" rows="6" required minlength="10" maxlength="5000" class="field resize-y" placeholder="Tell us what happened, and include your payment reference number if it's about a payment."
                                @error('message') aria-invalid="true" aria-describedby="f-message-error" @enderror>{{ old('message') }}</textarea>
                            @error('message')<p id="f-message-error" class="field-error">{{ $message }}</p>@enderror
                        </div>
                        {{-- Honeypot: people never see or fill this --}}
                        <div class="absolute -left-[9999px] size-px overflow-hidden" aria-hidden="true">
                            <label for="f-website">Website</label>
                            <input id="f-website" type="text" name="website" tabindex="-1" autocomplete="off" value="">
                        </div>
                        <div class="flex flex-col-reverse items-start justify-between gap-4 pt-2 sm:flex-row sm:items-center">
                            <p class="text-xs text-ink-500">By sending, you agree to our <a href="{{ route('privacy') }}" class="font-semibold text-brand-700 hover:underline">privacy policy</a>.</p>
                            <button type="submit" class="btn btn-lg btn-primary w-full sm:w-auto" @if (! $formAction) disabled @else x-bind:disabled="sending" @endif>
                                <x-lucide-send class="size-5" /> <span @if ($formAction) x-text="sending ? 'Sending…' : 'Send message'" @endif>Send message</span>
                            </button>
                        </div>
                    </form>
            </div>

            {{-- Side --}}
            <aside class="space-y-5">
                <div class="relative overflow-hidden rounded-3xl shadow-soft ring-1 ring-ink-100">
                    <x-marketing.photo src="images/marketing/happy-video-call-wave.webp" alt="A smiling woman waving during a video call" sizes="(min-width: 1024px) 400px, 100vw" :eager="true" class="aspect-[16/10] w-full" />
                </div>
                <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                    <h2 class="font-extrabold text-ink-900">E-mail</h2>
                    <a href="mailto:{{ $supportEmail }}" class="mt-2 inline-flex items-center gap-2 font-semibold text-brand-700 hover:underline"><x-lucide-mail class="size-4" /> {{ $supportEmail }}</a>
                </div>
                <div class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                    <h2 class="font-extrabold text-ink-900">Before you write</h2>
                    <ul class="mt-3 space-y-3 text-sm text-ink-600">
                        <li class="flex gap-2.5"><x-lucide-receipt class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>About a payment? Include the GCash reference number or PayPal e-mail, and the amount.</span></li>
                        <li class="flex gap-2.5"><x-lucide-monitor class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>About a meeting? Tell us your device and browser, and when it happened.</span></li>
                        <li class="flex gap-2.5"><x-lucide-life-buoy class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>Signed in? You can also open a ticket from <a href="{{ auth()->check() ? route('support.index') : route('login') }}" class="font-semibold text-brand-700 hover:underline">Help & support</a> in your dashboard.</span></li>
                    </ul>
                </div>
                <div class="rounded-3xl bg-ink-950 p-6 text-white">
                    <h2 class="font-extrabold">Quick answers</h2>
                    <ul class="mt-3 space-y-2 text-sm">
                        <li><a href="{{ route('pricing') }}#webinar-time" class="text-ink-300 hover:text-white">How webinar time works →</a></li>
                        <li><a href="{{ route('refunds') }}" class="text-ink-300 hover:text-white">Refund policy →</a></li>
                        <li><a href="{{ route('compare') }}" class="text-ink-300 hover:text-white">LemonJuice vs Zoom and others →</a></li>
                    </ul>
                </div>
            </aside>
        </div>
    </section>
</x-layouts.marketing>
