{{-- A certificate's own page (/c/{code}, CertificatesController@show; no login, never in search): anyone with the
     code sees it is genuine, who it is for and what for, and can print it. A certificate taken back says so, and one
     that is not found says that. $certificate (or null), $brand (the host's, JoinBrand), $issuer, $sheet, $code. --}}
@php
    $revoked = $certificate?->isRevoked();
@endphp
<x-layouts.guest-page :title="$certificate ? 'Certificate · ' . $certificate->name : 'Certificate not found'" :brand="$brand" :width="$certificate && $sheet ? 'max-w-4xl lg:max-w-6xl' : 'max-w-4xl'">
    <x-slot:head>
        @include('certificates.partials.assets')
    </x-slot:head>

    @if (! $certificate)
        <div class="card p-6 text-center sm:p-8" data-cert-status="missing">
            <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-amber-50 text-amber-600"><x-lucide-file-question class="size-7" /></span>
            <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900">We can’t find this certificate</h1>
            <p class="mt-2 text-sm text-ink-600">No certificate has the code <span class="font-mono font-bold text-ink-900">{{ $code }}</span>. Check the code on the paper, letter by letter, and try again.</p>
            <form method="GET" action="{{ route('certificates.find') }}" class="mx-auto mt-5 flex max-w-sm gap-2">
                <label for="certCode" class="sr-only">Certificate code</label>
                <input id="certCode" name="code" class="field font-mono uppercase" placeholder="ABCD-EFGH-JKLM" maxlength="20" autocomplete="off">
                <button type="submit" class="btn btn-primary">Check</button>
            </form>
        </div>
    @else
        {{-- A computer: who and what on the left with the buttons under them, the certificate on the right as big as the
             window's height allows (--cert-room: the page's space above and below it). Phones and tablets: one column, the certificate on a phone no taller than the window leaves room for
             (--cert-phone-room). --}}
        <div @class(['card overflow-hidden p-0', 'lg:grid lg:grid-cols-[22rem_minmax(0,1fr)] lg:grid-rows-[auto_minmax(0,1fr)]' => $sheet])>
            <div class="lg:col-start-1 lg:row-start-1">
                @if ($revoked)
                    <div class="flex items-start gap-3 bg-red-50 px-4 py-3.5 text-red-800 sm:p-6 lg:p-5 shorter:sm:py-4" data-cert-status="revoked">
                        <x-lucide-shield-x class="mt-0.5 size-6 shrink-0" />
                        <div>
                            <h1 class="text-lg font-extrabold tracking-tight sm:text-xl">This certificate was taken back</h1>
                            <p class="mt-1 text-sm">{{ $issuer }} withdrew it on {{ $certificate->revoked_at->timezone(\App\Support\MeetTime::HOME)->format('F j, Y') }}. It is no longer valid.</p>
                        </div>
                    </div>
                @else
                    <div class="flex items-start gap-3 bg-brand-50 px-4 py-3.5 text-brand-900 sm:p-6 lg:p-5 shorter:sm:py-4" data-cert-status="valid">
                        <x-lucide-badge-check class="mt-0.5 size-6 shrink-0 text-brand-600" />
                        <div>
                            <h1 class="text-lg font-extrabold tracking-tight sm:text-xl">This certificate is genuine</h1>
                            <p class="mt-1 text-sm shortest:hidden">It was given by {{ $issuer }} through LemonJuice.</p>
                        </div>
                    </div>
                @endif
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 px-4 py-3.5 text-sm sm:gap-x-6 sm:gap-y-3 sm:p-6 lg:gap-x-4 lg:p-5 shorter:sm:gap-y-2 shorter:sm:py-4 shortest:py-2.5">
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Given to</dt><dd class="mt-0.5 text-base font-bold break-words text-ink-900">{{ $certificate->name }}</dd></div>
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">For</dt><dd class="mt-0.5 font-semibold break-words text-ink-900">{{ $certificate->event }}</dd></div>
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Date</dt><dd class="mt-0.5 text-ink-800">{{ $certificate->held_on->format('F j, Y') }}</dd></div>
                    @if ($certificate->minutes > 0)
                        <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Time attended</dt><dd class="mt-0.5 text-ink-800">{{ \App\Services\Certificates\Certificates::duration($certificate->minutes) }}</dd></div>
                    @endif
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Given by</dt><dd class="mt-0.5 break-words text-ink-800">{{ $issuer }}</dd></div>
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Code</dt><dd class="mt-0.5 font-mono font-bold text-ink-900">{{ $certificate->code }}</dd></div>
                </dl>
            </div>
            @if ($sheet)
                <div class="border-t border-ink-100 bg-ink-100/60 p-3 pb-0 sm:p-6 sm:pb-0 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:flex lg:items-center lg:justify-center lg:border-t-0 lg:border-l lg:p-6 [--cert-phone-room:28.75rem] [--cert-room:17.5rem] short:[--cert-room:12.75rem] shorter:[--cert-room:11rem] shortest:[--cert-phone-room:24rem]">
                    <div class="cert-box mx-auto overflow-hidden rounded shadow-lg ring-1 ring-ink-200 {{ $sheet['w'] >= $sheet['h'] ? 'max-w-full' : 'max-w-[70%]' }} max-sm:max-w-[max(12rem,min(100%,calc((100dvh-var(--cert-phone-room))*var(--cert-ratio))))] md:max-lg:max-w-[max(18rem,min(100%,calc((100dvh-40rem)*var(--cert-ratio))))] lg:max-w-[min(100%,calc((100dvh-var(--cert-room))*var(--cert-ratio)))]" style="--cert-ratio: {{ round($sheet['w'] / max(1, $sheet['h']), 4) }}">
                        @include('certificates.partials.sheet', ['sheet' => $sheet, 'scaled' => true])
                    </div>
                </div>
                <div class="flex flex-wrap justify-center gap-2 bg-ink-100/60 p-3 sm:p-6 sm:pt-5 max-sm:[&_.btn]:px-3 shortest:[&_.btn]:py-2 lg:col-start-1 lg:row-start-2 lg:flex-col lg:justify-end lg:bg-transparent lg:p-5 lg:pt-0">
                    <x-ui.button icon="printer" :href="$certificate->printUrl()" target="_blank" rel="noopener" data-cert-print>Print or save as PDF</x-ui.button>
                    <button type="button" class="btn btn-light" x-data x-on:click="Meetly.copy(@js($certificate->url()), 'Link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                </div>
            @endif
        </div>
    @endif
</x-layouts.guest-page>
