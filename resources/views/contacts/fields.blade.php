{{-- The contact fields (Contacts\ContactFieldsController): each with its type and how many contacts have it filled in;
     add one, change its name, type or choices (its key stays, so nothing kept in it moves), delete it (with what it
     holds). Most are made by join forms by themselves. --}}
@php
    use App\Models\CrmField;
    $fieldErrors = $errors->getBag('field');
@endphp
<x-layouts.app area="contacts" title="Contact fields" heading="Contacts" subheading="What you keep about each person besides their name, e-mail and phone.">
    <x-slot:actions>
        <button type="button" class="btn btn-primary" x-on:click="$dispatch('open-modal', 'field-new')"><x-lucide-plus class="size-4" /> New field</button>
    </x-slot:actions>

    <div class="space-y-6">
        @include('contacts.partials.tabs', ['current' => 'fields'])
        @if ($fieldErrors->any())
            <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $fieldErrors->first() }}</div>
        @endif

        <x-ui.card padding="p-0">
            @if ($fields->isEmpty())
                <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">No fields yet. When someone answers a join form’s question, a field of its name is made by itself, or add your own.</p>
            @else
                <ul class="divide-y divide-ink-100" data-fields>
                    @foreach ($fields as $field)
                        <li class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6" data-field="{{ $field->key }}">
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-semibold text-ink-900">{{ $field->label }}</p>
                                <p class="text-xs text-ink-500">{{ CrmField::TYPES[$field->type] ?? $field->type }}@if ($field->options) · {{ implode(', ', array_slice($field->options, 0, 6)) }}{{ count($field->options) > 6 ? '…' : '' }}@endif · filled in for {{ number_format($filled[$field->key] ?? 0) }}</p>
                            </div>
                            <div class="flex gap-1">
                                <button type="button" class="btn btn-ghost btn-sm" x-on:click="$dispatch('open-modal', 'field-edit-{{ $field->id }}')" aria-label="Change {{ $field->label }}"><x-lucide-pencil class="size-3.5" /> Change</button>
                                <form method="POST" action="{{ route('contacts.fields.destroy', $field->id) }}" data-confirm="Delete the field “{{ $field->label }}”?" data-confirm-body="What it holds for {{ number_format($filled[$field->key] ?? 0) }} {{ \Illuminate\Support\Str::plural('contact', $filled[$field->key] ?? 0) }} is deleted. Meetings that kept a question in it keep it in a field of the question’s name again." data-confirm-ok="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost btn-sm text-red-600" aria-label="Delete {{ $field->label }}"><x-lucide-trash-2 class="size-3.5" /></button>
                                </form>
                            </div>
                            <x-ui.modal name="field-edit-{{ $field->id }}" title="Change the field" max-width="sm:max-w-md">
                                <form method="POST" action="{{ route('contacts.fields.update', $field->id) }}" class="space-y-4">
                                    @csrf
                                    @method('PUT')
                                    @include('contacts.partials.field-fields', ['field' => $field, 'uid' => 'fe' . $field->id])
                                    <div class="flex justify-end gap-2">
                                        <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'field-edit-{{ $field->id }}')">Cancel</button>
                                        <button type="submit" class="btn btn-primary"><x-lucide-check class="size-4" /> Save</button>
                                    </div>
                                </form>
                            </x-ui.modal>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="field-new" title="New field" max-width="sm:max-w-md">
        <form method="POST" action="{{ route('contacts.fields.store') }}" class="space-y-4">
            @csrf
            @include('contacts.partials.field-fields', ['field' => null, 'uid' => 'fn'])
            <div class="flex justify-end gap-2">
                <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'field-new')">Cancel</button>
                <button type="submit" class="btn btn-primary"><x-lucide-plus class="size-4" /> Add it</button>
            </div>
        </form>
    </x-ui.modal>
</x-layouts.app>
