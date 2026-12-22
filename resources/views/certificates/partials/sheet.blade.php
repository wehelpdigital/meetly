{{-- One certificate page (App\Services\Certificates\Certificates::sheet): $sheet; $scaled: drawn to the width of the
     .cert-box around it (else at its true size in mm). --}}
<div class="cert-sheet {{ ($scaled ?? false) ? 'cert-scaled' : '' }}" style="{{ $sheet['style'] }}" data-cert-sheet>
    <div class="cert-frame" aria-hidden="true">{!! $sheet['frame'] !!}</div>
    @foreach ($sheet['elements'] as $element)
        <div class="cert-el cert-{{ $element['kind'] }}" style="{{ $element['style'] }}">
            @if ($element['kind'] === 'text')
                <div class="cert-tx">{!! $element['html'] !!}</div>
            @else
                {!! $element['html'] !!}
            @endif
        </div>
    @endforeach
</div>
