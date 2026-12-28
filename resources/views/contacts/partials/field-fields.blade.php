{{-- A contact field's name, type and choices. $field: the field, or null for a new one; $uid: unique ids. --}}
<div x-data="{ type: @js($field?->type ?? 'text') }" class="space-y-4">
    <div>
        <label for="{{ $uid }}-label" class="field-label">Name</label>
        <input id="{{ $uid }}-label" name="label" class="field" maxlength="120" required value="{{ $field?->label }}" placeholder="Company, Shop link, Size">
    </div>
    <div>
        <label for="{{ $uid }}-type" class="field-label">Type</label>
        <select id="{{ $uid }}-type" name="type" class="field" x-model="type">
            @foreach (\App\Models\CrmField::TYPES as $key => $label)
                <option value="{{ $key }}" @selected(($field?->type ?? 'text') === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div x-show="type === 'choice'" x-cloak>
        <label for="{{ $uid }}-options" class="field-label">Choices <span class="font-normal text-ink-500">(one per line)</span></label>
        <textarea id="{{ $uid }}-options" name="options" rows="4" class="field">{{ implode("\n", (array) ($field?->options ?? [])) }}</textarea>
    </div>
</div>
