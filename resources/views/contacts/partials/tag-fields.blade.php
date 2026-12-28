{{-- A tag's name and colour (the colours as round swatches). $tag: the tag, or null for a new one; $uid: unique ids. --}}
@php($color = $tag?->color ?? 'lemon')
<div>
    <label for="{{ $uid }}-name" class="field-label">Name</label>
    <input id="{{ $uid }}-name" name="name" class="field" maxlength="{{ \App\Models\CrmTag::MAX_NAME }}" required value="{{ $tag?->name }}" placeholder="VIP, Bought the course, Webinar Dec 28">
</div>
<fieldset>
    <legend class="field-label">Colour</legend>
    <div class="flex flex-wrap gap-2">
        @foreach (\App\Models\CrmTag::COLORS as $key => $label)
            <label class="cursor-pointer">
                <input type="radio" name="color" value="{{ $key }}" class="peer sr-only" @checked($color === $key)>
                <span class="block rounded-full ring-2 ring-transparent ring-offset-2 peer-checked:ring-ink-900 peer-focus-visible:ring-brand-500">
                    <x-crm.tag :tag="['name' => $label, 'color' => $key]" />
                </span>
            </label>
        @endforeach
    </div>
</fieldset>
