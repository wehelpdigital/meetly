{{-- Products | Orders, at the top of both pages. $current: products | orders; $newOrders: orders not yet worked on (a count, optional). --}}
@php($tabs = ['products' => ['Products', 'products.index', 'shopping-bag'], 'orders' => ['Orders', 'products.orders', 'clipboard-list']])
<nav class="flex gap-2" aria-label="Selling">
    @foreach ($tabs as $key => [$label, $route, $icon])
        <a href="{{ route($route) }}" @if ($current === $key) aria-current="page" @endif
            class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition {{ $current === $key ? 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900' }}">
            <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
            @if ($key === 'orders' && ($newOrders ?? 0) > 0)
                <span class="rounded-full bg-accent-500 px-1.5 text-[11px] font-bold text-white tabular-nums">{{ $newOrders > 99 ? '99+' : $newOrders }}</span>
            @endif
        </a>
    @endforeach
</nav>
