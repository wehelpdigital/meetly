{{-- Contacts | Analytics | Tags | Fields, at the top of each. $current: contacts | analytics | tags | fields. --}}
@php($tabs = ['contacts' => ['Contacts', 'contacts.index', 'contact-round'], 'analytics' => ['Analytics', 'contacts.analytics', 'chart-no-axes-combined'], 'tags' => ['Tags', 'contacts.tags.index', 'tags'], 'fields' => ['Fields', 'contacts.fields.index', 'list-plus']])
<nav class="flex gap-2 overflow-x-auto" aria-label="Contacts">
    @foreach ($tabs as $key => [$label, $route, $icon])
        <a href="{{ route($route) }}" @if ($current === $key) aria-current="page" @endif
            class="inline-flex shrink-0 items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition {{ $current === $key ? 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900' }}">
            <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
        </a>
    @endforeach
</nav>
