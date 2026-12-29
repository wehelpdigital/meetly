@props(['tags' => [], 'selected' => [], 'name' => 'tags', 'newName' => 'newTags', 'modal' => 'crm-tags', 'label' => 'Tags', 'empty' => 'No tags picked.', 'inline' => false])
{{-- Picks tags of the account and makes new ones (never a dropdown). The form gets {name}[] (the picked tags' ids) and
     {newName}[] (the names of tags to make when it is saved). $tags: the account's tags as CrmTag::toClient();
     $selected: the ids picked now. On a page: the picked tags, and a button that opens the list in a window ($modal:
     its name, one per page). $inline: the list itself, for a window that is already open (no window over a window). --}}
@php
    $colorClasses = [
        'lemon' => 'bg-lemon-100 text-lemon-900 ring-lemon-300',
        'leaf' => 'bg-green-50 text-green-800 ring-green-200',
        'sky' => 'bg-sky-50 text-sky-800 ring-sky-200',
        'violet' => 'bg-violet-50 text-violet-800 ring-violet-200',
        'rose' => 'bg-rose-50 text-rose-800 ring-rose-200',
        'orange' => 'bg-orange-50 text-orange-800 ring-orange-200',
        'teal' => 'bg-teal-50 text-teal-800 ring-teal-200',
        'ink' => 'bg-ink-100 text-ink-800 ring-ink-200',
    ];
@endphp
<div {{ $attributes->merge(['class' => 'space-y-2']) }}
    x-data="{
        all: @js(array_values($tags)),
        picked: @js(array_values(array_map('intval', $selected))),
        fresh: [],
        find: '',
        colors: @js($colorClasses),
        get chosen() { return this.all.filter((t) => this.picked.includes(t.id)); },
        get matches() { const f = this.find.trim().toLowerCase(); return this.all.filter((t) => ! f || t.name.toLowerCase().includes(f)); },
        get canMake() {
            const f = this.find.trim().toLowerCase();
            return f !== '' && ! this.all.some((t) => t.name.toLowerCase() === f) && ! this.fresh.some((n) => n.toLowerCase() === f);
        },
        toggle(id) { this.picked = this.picked.includes(id) ? this.picked.filter((x) => x !== id) : [...this.picked, id]; },
        make() { if (this.canMake) { this.fresh.push(this.find.trim().replace(/\s+/g, ' ').slice(0, 60)); this.find = ''; } },
    }"
    data-tag-picker>
    <template x-for="id in picked" :key="'p' + id"><input type="hidden" name="{{ $name }}[]" :value="id"></template>
    <template x-for="n in fresh" :key="'n' + n"><input type="hidden" name="{{ $newName }}[]" :value="n"></template>

    @if ($inline)
        <div class="flex flex-wrap items-center gap-1.5" x-show="fresh.length" x-cloak>
            <template x-for="n in fresh" :key="n">
                <span class="inline-flex max-w-full items-center gap-1 rounded-full border border-dashed border-ink-300 bg-white py-0.5 pr-1 pl-2.5 text-xs font-semibold text-ink-800">
                    <x-lucide-sparkles class="size-3 shrink-0 text-lemon-700" /><span class="truncate" x-text="n"></span>
                    <button type="button" class="grid size-5 place-items-center rounded-full hover:bg-black/10" x-on:click="fresh = fresh.filter((x) => x !== n)" :aria-label="'Take off ' + n"><x-lucide-x class="size-3" /></button>
                </span>
            </template>
        </div>
        @include('components.crm.partials.tag-list')
    @else
        <div class="flex flex-wrap items-center gap-1.5">
            <template x-for="t in chosen" :key="t.id">
                <span class="inline-flex max-w-full items-center gap-1 rounded-full py-0.5 pr-1 pl-2.5 text-xs font-semibold ring-1 ring-inset" :class="colors[t.color] || colors.lemon">
                    <span class="truncate" x-text="t.name"></span>
                    <button type="button" class="grid size-5 place-items-center rounded-full hover:bg-black/10" x-on:click="toggle(t.id)" :aria-label="'Take off ' + t.name"><x-lucide-x class="size-3" /></button>
                </span>
            </template>
            <template x-for="n in fresh" :key="n">
                <span class="inline-flex max-w-full items-center gap-1 rounded-full border border-dashed border-ink-300 bg-white py-0.5 pr-1 pl-2.5 text-xs font-semibold text-ink-800">
                    <x-lucide-sparkles class="size-3 shrink-0 text-lemon-700" /><span class="truncate" x-text="n"></span>
                    <button type="button" class="grid size-5 place-items-center rounded-full hover:bg-black/10" x-on:click="fresh = fresh.filter((x) => x !== n)" :aria-label="'Take off ' + n"><x-lucide-x class="size-3" /></button>
                </span>
            </template>
            <span class="text-xs text-ink-500" x-show="! picked.length && ! fresh.length">{{ $empty }}</span>
            <button type="button" class="btn btn-light btn-sm" x-on:click="$dispatch('open-modal', @js($modal))" aria-haspopup="dialog" data-tag-picker-open>
                <x-lucide-tags class="size-3.5" /> Pick or make tags
            </button>
        </div>

        <x-ui.modal :name="$modal" :title="$label" max-width="sm:max-w-md">
            <p class="-mt-2 mb-3 text-sm text-ink-600">Tick your tags, or type a new one and make it.</p>
            @include('components.crm.partials.tag-list')
            <div class="mt-4 flex justify-end">
                <button type="button" class="btn btn-primary" x-on:click="$dispatch('close-modal', @js($modal))">Done</button>
            </div>
        </x-ui.modal>
    @endif
</div>
