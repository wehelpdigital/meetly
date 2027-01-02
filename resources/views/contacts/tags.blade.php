{{-- The contact tags (Contacts\ContactTagsController): each with how many people have it; make one, rename it, change
     its colour, merge it into another, delete it (its people stay). Each change opens in a window. --}}
@php
    use App\Models\CrmTag;
    $tagErrors = $errors->getBag('tag');
@endphp
<x-layouts.app area="contacts" title="Contact tags" heading="Contacts" subheading="Tags sort your contacts: by meeting, interest, what they bought.">
    <x-slot:actions>
        <button type="button" class="btn btn-primary" x-on:click="$dispatch('open-modal', 'tag-new')"><x-lucide-plus class="size-4" /> New tag</button>
    </x-slot:actions>

    <div class="space-y-6">
        @include('contacts.partials.tabs', ['current' => 'tags'])
        @if ($tagErrors->any())
            <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $tagErrors->first() }}</div>
        @endif

        <x-ui.card padding="p-0">
            @if ($tags->isEmpty())
                <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">No tags yet. Each meeting tags its people with its name by itself, or make your own.</p>
            @else
                <ul class="divide-y divide-ink-100" data-tags>
                    @foreach ($tags as $tag)
                        <li class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6" data-tag="{{ $tag->id }}">
                            <div class="min-w-40 flex-1">
                                <x-crm.tag :tag="$tag" />
                            </div>
                            <a href="{{ route('contacts.index', ['tag' => $tag->id]) }}" class="text-sm font-semibold text-ink-600 hover:text-brand-700">{{ number_format($tag->contacts_count) }} {{ \Illuminate\Support\Str::plural('contact', $tag->contacts_count) }}</a>
                            <div class="flex gap-1">
                                <button type="button" class="btn btn-ghost btn-sm" x-on:click="$dispatch('open-modal', 'tag-edit-{{ $tag->id }}')" aria-label="Change {{ $tag->name }}"><x-lucide-pencil class="size-3.5" /> Change</button>
                                @if ($tags->count() > 1)
                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="$dispatch('open-modal', 'tag-merge-{{ $tag->id }}')" aria-label="Merge {{ $tag->name }}"><x-lucide-merge class="size-3.5" /> Merge</button>
                                @endif
                                <form method="POST" action="{{ route('contacts.tags.destroy', $tag->id) }}" data-confirm="Delete the tag “{{ $tag->name }}”?" data-confirm-body="It comes off {{ number_format($tag->contacts_count) }} {{ \Illuminate\Support\Str::plural('contact', $tag->contacts_count) }}; they stay in your contacts. Meetings that put it on their people stop." data-confirm-ok="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost btn-sm text-red-600" aria-label="Delete {{ $tag->name }}"><x-lucide-trash-2 class="size-3.5" /></button>
                                </form>
                            </div>

                            <x-ui.modal name="tag-edit-{{ $tag->id }}" title="Change the tag" max-width="sm:max-w-md">
                                <form method="POST" action="{{ route('contacts.tags.update', $tag->id) }}" class="space-y-4">
                                    @csrf
                                    @method('PUT')
                                    @include('contacts.partials.tag-fields', ['tag' => $tag, 'uid' => 'te' . $tag->id])
                                    <div class="flex justify-end gap-2">
                                        <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'tag-edit-{{ $tag->id }}')">Cancel</button>
                                        <button type="submit" class="btn btn-primary"><x-lucide-check class="size-4" /> Save</button>
                                    </div>
                                </form>
                            </x-ui.modal>
                            @if ($tags->count() > 1)
                                <x-ui.modal name="tag-merge-{{ $tag->id }}" title="Merge “{{ $tag->name }}”" max-width="sm:max-w-md">
                                    <form method="POST" action="{{ route('contacts.tags.merge', $tag->id) }}" class="space-y-4">
                                        @csrf
                                        <p class="-mt-2 text-sm text-ink-600">Its people get the tag you pick, and “{{ $tag->name }}” goes.</p>
                                        <div>
                                            <label for="tm-{{ $tag->id }}" class="field-label">Into</label>
                                            <select id="tm-{{ $tag->id }}" name="into" class="field">
                                                @foreach ($tags->where('id', '!=', $tag->id) as $other)
                                                    <option value="{{ $other->id }}">{{ $other->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="flex justify-end gap-2">
                                            <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'tag-merge-{{ $tag->id }}')">Cancel</button>
                                            <button type="submit" class="btn btn-primary"><x-lucide-merge class="size-4" /> Merge</button>
                                        </div>
                                    </form>
                                </x-ui.modal>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="tag-new" title="New tag" max-width="sm:max-w-md">
        <form method="POST" action="{{ route('contacts.tags.store') }}" class="space-y-4">
            @csrf
            @include('contacts.partials.tag-fields', ['tag' => null, 'uid' => 'tn'])
            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'tag-new')">Cancel</button>
                <button type="submit" class="btn btn-primary"><x-lucide-plus class="size-4" /> Make it</button>
            </div>
        </form>
    </x-ui.modal>
</x-layouts.app>
