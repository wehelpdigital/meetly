{{-- A certificate's own page (/c/{code}, CertificatesController@show; no login, never in search): anyone with the
     code sees it is genuine, who it is for and what for, and can print it. A certificate taken back says so, and one
     that is not found says that. $certificate (or null), $brand (the host's, JoinBrand), $issuer, $sheet, $code. --}}
@php
    $revoked = $certificate?->isRevoked();
@endphp
<x-layouts.guest-page :title="$certificate ? 'Certificate · ' . $certificate->name : 'Certificate not found'" :brand="$brand" width="max-w-4xl">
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
        <div class="card overflow-hidden p-0">
            @if ($revoked)
                <div class="flex items-start gap-3 bg-red-50 p-5 text-red-800 sm:p-6" data-cert-status="revoked">
                    <x-lucide-shield-x class="mt-0.5 size-6 shrink-0" />
                    <div>
                        <h1 class="text-xl font-extrabold tracking-tight">This certificate was taken back</h1>
                        <p class="mt-1 text-sm">{{ $issuer }} withdrew it on {{ $certificate->revoked_at->timezone(\App\Support\MeetTime::HOME)->format('F j, Y') }}. It is no longer valid.</p>
                    </div>
                </div>
            @else
                <div class="flex items-start gap-3 bg-emerald-50 p-5 text-emerald-900 sm:p-6" data-cert-status="valid">
                    <x-lucide-badge-check class="mt-0.5 size-6 shrink-0 text-emerald-600" />
                    <div>
                        <h1 class="text-xl font-extrabold tracking-tight">This certificate is genuine</h1>
                        <p class="mt-1 text-sm">It was given by {{ $issuer }} through LemonJuice.</p>
                    </div>
                </div>
            @endif
            <dl class="grid gap-x-6 gap-y-3 p-5 text-sm sm:grid-cols-2 sm:p-6">
                <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Given to</dt><dd class="mt-0.5 text-base font-bold text-ink-900">{{ $certificate->name }}</dd></div>
                <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">For</dt><dd class="mt-0.5 font-semibold text-ink-900">{{ $certificate->event }}</dd></div>
                <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Date</dt><dd class="mt-0.5 text-ink-800">{{ $certificate->held_on->format('F j, Y') }}</dd></div>
                @if ($certificate->minutes > 0)
                    <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Time attended</dt><dd class="mt-0.5 text-ink-800">{{ \App\Services\Certificates\Certificates::duration($certificate->minutes) }}</dd></div>
                @endif
                <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Given by</dt><dd class="mt-0.5 text-ink-800">{{ $issuer }}</dd></div>
                <div><dt class="text-xs font-bold tracking-wide text-ink-500 uppercase">Code</dt><dd class="mt-0.5 font-mono font-bold text-ink-900">{{ $certificate->code }}</dd></div>
            </dl>
            @if ($sheet)
                <div class="border-t border-ink-100 bg-ink-100/60 p-4 sm:p-6">
                    <div class="cert-box mx-auto overflow-hidden rounded shadow-lg ring-1 ring-ink-200" style="max-width: {{ $sheet['w'] >= $sheet['h'] ? '100%' : '70%' }}">
                        @include('certificates.partials.sheet', ['sheet' => $sheet, 'scaled' => true])
                    </div>
                    <div class="mt-5 flex flex-wrap justify-center gap-2">
                        <x-ui.button icon="printer" :href="$certificate->printUrl()" target="_blank" rel="noopener" data-cert-print>Print or save as PDF</x-ui.button>
                        <button type="button" class="btn btn-light" x-data x-on:click="Meetly.copy(@js($certificate->url()), 'Link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                    </div>
                </div>
            @endif
        </div>
    @endif
</x-layouts.guest-page>
