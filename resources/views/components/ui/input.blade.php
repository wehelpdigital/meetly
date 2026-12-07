@props(['name', 'label' => null, 'type' => 'text', 'value' => null, 'hint' => null, 'id' => null, 'bag' => 'default'])
@php
    $fieldId = $id ?? 'f-' . str_replace(['[', ']', '.'], '-', $name);
    $fieldError = $errors->getBag($bag)->first($name);
@endphp
<div {{ $attributes->only('class') }}>
    @if ($label)
        <label for="{{ $fieldId }}" class="field-label">{{ $label }}</label>
    @endif
    <input id="{{ $fieldId }}" name="{{ $name }}" type="{{ $type }}"
        @if ($type !== 'password') value="{{ old($name, $value) }}" @endif
        {{ $attributes->except('class')->merge(['class' => 'field' . ($fieldError ? ' ring-red-400 focus:ring-red-500' : '')]) }}
        @if ($fieldError) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
    @if ($fieldError)
        <p id="{{ $fieldId }}-error" class="field-error">{{ $fieldError }}</p>
    @elseif ($hint)
        <p class="field-hint">{{ $hint }}</p>
    @endif
</div>
