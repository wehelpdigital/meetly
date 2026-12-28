{{-- The tag picker's list (x-crm.tag-picker's Alpine state): find or make a tag, tick the ones to pick. --}}
<div class="flex gap-2">
    <input type="text" class="field" x-model="find" maxlength="60" placeholder="Find or make a tag" aria-label="Find or make a tag"
        x-on:keydown.enter.prevent="canMake ? make() : (matches.length === 1 && toggle(matches[0].id))">
    <button type="button" class="btn btn-primary shrink-0" x-show="canMake" x-on:click="make()" data-tag-make>
        <x-lucide-plus class="size-4" /> Make it
    </button>
</div>
<div class="mt-3 grid max-h-72 gap-0.5 overflow-y-auto">
    <template x-for="t in matches" :key="t.id">
        <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-xl px-2.5 py-2 hover:bg-ink-50">
            <input type="checkbox" class="checkbox" :checked="picked.includes(t.id)" x-on:change="toggle(t.id)">
            <span class="inline-flex max-w-full items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset" :class="colors[t.color] || colors.lemon">
                <x-lucide-tag class="size-3 shrink-0 opacity-70" /><span class="truncate" x-text="t.name"></span>
            </span>
        </label>
    </template>
    <p class="px-2.5 py-3 text-sm text-ink-500" x-show="! all.length">You have no tags yet. Type a name above to make one.</p>
    <p class="px-2.5 py-3 text-sm text-ink-500" x-show="all.length && ! matches.length && ! canMake">No tag has that name.</p>
</div>
