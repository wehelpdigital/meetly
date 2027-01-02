{{-- Certificates ready to print or save as a PDF (CertificatesController@print|preview, MeetCertificatesController@print):
     $sheets, one per sheet of paper, each page sized to its paper (@page, a named page per size); on the screen they
     are shown to fit the window, on paper at their true size. $title, $back (the page to go back to). Never in search. --}}
@php
    $sizes = collect($sheets)->map(fn (array $s) => $s['w'] . 'x' . $s['h'])->unique()->values();
    $pageOf = fn (array $s) => 'cert-p' . $sizes->search($s['w'] . 'x' . $s['h']);
@endphp
<!DOCTYPE html>
<html lang="en-PH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    @include('certificates.partials.assets')
    <style>
        html, body { margin: 0; padding: 0; }
        body { background: #e5e7eb; font-family: 'Plus Jakarta Sans', system-ui, sans-serif; color: #111827; }
        .toolbar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 16px; background: #fff; box-shadow: 0 1px 0 #e5e7eb, 0 6px 20px -12px rgb(0 0 0 / 0.25); }
        .toolbar .grow { flex: 1; min-width: 0; }
        .toolbar h1 { margin: 0; font-size: 15px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .toolbar p { margin: 2px 0 0; font-size: 12px; color: #6b7280; }
        .toolbar a, .toolbar button { display: inline-flex; align-items: center; gap: 6px; border: 0; border-radius: 12px; padding: 9px 14px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; }
        .toolbar .back { background: transparent; color: #374151; }
        .toolbar .back:hover { background: #f3f4f6; }
        .toolbar .print { background: #ffd43b; color: #1c1d16; }
        .toolbar .print:hover { background: #ffe15e; }
        .toolbar svg { width: 16px; height: 16px; }
        /* a phone: Back and Print on one row, the title and the help under them across the width */
        @media (max-width: 640px) { .toolbar .grow { order: 3; flex-basis: 100%; } .toolbar .print { margin-left: auto; } }
        /* a phone: Back and the button share the top row, the title and the help get the whole row under them */
        @media (max-width: 639px) {
            .toolbar .grow { order: 3; flex-basis: 100%; }
            .toolbar .print { margin-left: auto; }
        }
        .sheets { display: flex; flex-direction: column; align-items: center; gap: 24px; padding: 24px 16px 48px; }
        .sheet-wrap { width: 100%; }
        .sheet-wrap .cert-box { margin: 0 auto; box-shadow: 0 10px 30px -12px rgb(0 0 0 / 0.35); background: #fff; }
        @foreach ($sizes as $i => $size)
            @php([$w, $h] = explode('x', $size))
            .cert-p{{ $i }} .cert-box { max-width: min(100%, {{ $w }}mm, calc((100vh - 120px) * {{ $w }} / {{ $h }})); }
            @page cert-p{{ $i }} { size: {{ $w }}mm {{ $h }}mm; margin: 0; }
        @endforeach
        @if ($sizes->count() === 1)
            @php([$w, $h] = explode('x', $sizes[0]))
            @page { size: {{ $w }}mm {{ $h }}mm; margin: 0; }
        @endif
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheets { display: block; padding: 0; }
            .sheet-wrap { width: auto; overflow: hidden; break-inside: avoid; }
            .sheet-wrap:not(:last-child) { break-after: page; }
            .sheet-wrap .cert-box { max-width: none !important; width: auto; box-shadow: none; container-type: normal; }
            .cert-scaled { --u: 1mm; }
            @foreach ($sizes as $i => $size)
                @php([$w, $h] = explode('x', $size))
                .cert-p{{ $i }} { page: cert-p{{ $i }}; width: {{ $w }}mm; height: {{ $h }}mm; }
            @endforeach
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="{{ $back }}" class="back"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg> Back</a>
        <div class="grow">
            <h1>{{ $title }}</h1>
            <p>{{ count($sheets) === 1 ? 'One page' : count($sheets) . ' pages, one certificate on each' }}. In the print window, pick your printer, or <b>Save as PDF</b>. Set the margins to <b>None</b> if it asks.</p>
        </div>
        <button type="button" class="print" onclick="window.print()" data-print><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg> Print or save as PDF</button>
    </div>
    <div class="sheets">
        @foreach ($sheets as $sheet)
            <div class="sheet-wrap {{ $pageOf($sheet) }}">
                <div class="cert-box">
                    @include('certificates.partials.sheet', ['sheet' => $sheet, 'scaled' => true])
                </div>
            </div>
        @endforeach
    </div>
</body>
</html>
