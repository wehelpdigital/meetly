{{-- One block of a join form as guests see it (register page): a question of any MeetJoinForms::TYPES type, a heading
     or a text block. $field: the block; $value: what to show filled in (a string, or a list for checkboxes); $error: its
     message, if any. Help text and errors are tied to the input (aria-describedby) for screen readers. --}}
@php
    $id = 'rf-' . $field['id'];
    $name = 'answers[' . $field['id'] . ']';
    $helpId = $field['help'] ? $id . '-help' : null;
    $errorId = $error ? $id . '-error' : null;
    $describedBy = trim(($helpId ?? '') . ' ' . ($errorId ?? '')) ?: null;
    $required = (bool) $field['required'];
    $placeholder = $field['placeholder'] ?? null;
    $chosen = is_array($value) ? array_map('strval', $value) : (in_array($field['type'], ['checkboxes'], true) && is_string($value) && $value !== '' ? explode(', ', $value) : []);
    $text = is_array($value) ? '' : (string) ($value ?? '');
    $mark = $required ? '<span class="text-red-600" aria-hidden="true">*</span>' : '<span class="font-normal text-ink-500">(optional)</span>';
@endphp
@if ($field['type'] === 'heading')
    <div class="pt-2">
        <h2 class="text-lg font-bold text-ink-900">{{ $field['label'] }}</h2>
        @if ($field['help'])<p class="mt-1 text-sm whitespace-pre-line text-ink-600">{{ $field['help'] }}</p>@endif
    </div>
@elseif ($field['type'] === 'info')
    <p class="text-sm whitespace-pre-line text-ink-700">{{ $field['help'] }}</p>
@elseif ($field['type'] === 'checkbox')
    <div>
        <label class="flex items-start gap-3 text-sm text-ink-800">
            <input type="checkbox" id="{{ $id }}" name="{{ $name }}" value="1" class="checkbox mt-0.5 shrink-0" @checked($text === '1' || $text === 'Yes') @required($required)
                @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif>
            <span>{{ $field['label'] }} @if ($required)<span class="text-red-600" aria-hidden="true">*</span>@endif</span>
        </label>
        @if ($helpId)<p id="{{ $helpId }}" class="field-hint pl-7">{{ $field['help'] }}</p>@endif
        @if ($error)<p id="{{ $errorId }}" class="field-error">{{ $error }}</p>@endif
    </div>
@elseif (in_array($field['type'], ['radio', 'checkboxes'], true))
    <fieldset @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($field['type'] === 'radio') role="radiogroup" @if ($required) aria-required="true" @endif @endif>
        <legend class="field-label">{{ $field['label'] }} {!! $mark !!}</legend>
        @if ($helpId)<p id="{{ $helpId }}" class="-mt-1 mb-2 text-xs text-ink-500">{{ $field['help'] }}</p>@endif
        <div class="space-y-2">
            @foreach ($field['options'] as $i => $option)
                <label class="flex cursor-pointer items-start gap-3 rounded-xl px-3 py-2.5 text-sm text-ink-800 ring-1 ring-ink-200 hover:bg-ink-50">
                    @if ($field['type'] === 'radio')
                        <input type="radio" name="{{ $name }}" value="{{ $option }}" class="radio mt-0.5 shrink-0" @checked($text === $option) @if ($error) aria-invalid="true" @endif>
                    @else
                        <input type="checkbox" name="{{ $name }}[]" value="{{ $option }}" class="checkbox mt-0.5 shrink-0" @checked(in_array($option, $chosen, true)) @if ($error) aria-invalid="true" @endif>
                    @endif
                    <span>{{ $option }}</span>
                </label>
            @endforeach
        </div>
        @if ($error)<p id="{{ $errorId }}" class="field-error">{{ $error }}</p>@endif
    </fieldset>
@else
    <div>
        <label for="{{ $id }}" class="field-label">{{ $field['label'] }} {!! $mark !!}</label>
        @if ($field['type'] === 'textarea')
            <textarea id="{{ $id }}" name="{{ $name }}" rows="3" class="field" maxlength="2000" @required($required) @if ($placeholder) placeholder="{{ $placeholder }}" @endif
                @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif>{{ $text }}</textarea>
        @elseif ($field['type'] === 'select')
            <select id="{{ $id }}" name="{{ $name }}" class="field" @required($required) @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif>
                <option value="">Choose…</option>
                @foreach ($field['options'] as $option)
                    <option value="{{ $option }}" @selected($text === $option)>{{ $option }}</option>
                @endforeach
            </select>
        @else
            @php
                [$type, $mode, $max, $auto] = match ($field['type']) {
                    'email' => ['email', 'email', 190, 'off'],
                    'phone' => ['tel', 'tel', 40, 'tel'],
                    'number' => ['text', 'decimal', 30, 'off'],
                    'url' => ['url', 'url', 500, 'url'],
                    'date' => ['date', null, 10, 'off'],
                    default => ['text', null, 300, null],
                };
            @endphp
            <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" class="field" maxlength="{{ $max }}" value="{{ $text }}" @required($required)
                @if ($mode) inputmode="{{ $mode }}" @endif @if ($auto) autocomplete="{{ $auto }}" @endif
                @if ($placeholder) placeholder="{{ $placeholder }}" @elseif ($field['type'] === 'url') placeholder="https://" @endif
                @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif>
        @endif
        @if ($helpId)<p id="{{ $helpId }}" class="field-hint">{{ $field['help'] }}</p>@endif
        @if ($error)<p id="{{ $errorId }}" class="field-error">{{ $error }}</p>@endif
    </div>
@endif
