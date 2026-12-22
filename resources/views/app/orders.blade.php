{{-- Products › Orders (OrdersController): everyone who typed a product's code ("mine") in a meeting's chat or a
     Facebook or YouTube comment, one row per person, product and run of the meeting. Mark paid, shipped or
     cancelled (paid takes from the product's stock), how many, a note; tick several to mark them at once; CSV. --}}
@php
    $statusNames = ['new' => 'New', 'paid' => 'Paid', 'shipped' => 'Shipped', 'cancelled' => 'Cancelled'];
    $sourceNames = ['chat' => 'Meetly chat', 'facebook' => 'Facebook', 'youtube' => 'YouTube'];
    $filtered = collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
    $newCount = $counts['new']['n'] ?? 0;
@endphp
<x-layouts.app title="Orders" heading="Orders" subheading="Everyone who typed a product’s code in your chat or in a Facebook or YouTube comment.">
    <div class="space-y-6"
        x-data="ordersPage(@js(['rows' => $rows, 'urls' => ['one' => url('/products/orders'), 'bulk' => route('products.orders.bulk')], 'statuses' => $statusNames]))">
        @include('app.partials.selling-tabs', ['current' => 'orders', 'newOrders' => $newCount])

        @unless ($paid)
            <x-ui.card class="border border-amber-200 bg-amber-50">
                <div class="flex flex-wrap items-center gap-4">
                    <x-lucide-shopping-bag class="size-8 shrink-0 text-amber-600" />
                    <div class="min-w-0 flex-1">
                        <h2 class="text-base font-bold text-ink-900">Selling is on the Starter plan</h2>
                        <p class="mt-1 text-sm text-ink-700">On a paid plan, everyone who types a product’s code in your chat or in a Facebook or YouTube comment lands on this list, ready to mark paid and shipped. Orders you already have stay here.</p>
                    </div>
                    <x-ui.button :href="route('billing.index').'#plans'" icon="sparkles">See plans</x-ui.button>
                </div>
            </x-ui.card>
        @endunless

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            @foreach ($statusNames as $key => $label)
                <a href="{{ route('products.orders', array_filter(['status' => $key] + $filters)) }}"
                    class="card block p-4 transition hover:ring-brand-200 {{ ($filters['status'] ?? null) === $key ? 'ring-2 ring-brand-500' : '' }}">
                    <p class="text-xs font-semibold text-ink-500">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-extrabold text-ink-900 tabular-nums">{{ number_format($counts[$key]['n'] ?? 0) }}</p>
                    <p class="text-xs text-ink-500 tabular-nums">{{ number_format($counts[$key]['q'] ?? 0) }} {{ ($counts[$key]['q'] ?? 0) === 1 ? 'piece' : 'pieces' }}</p>
                </a>
            @endforeach
            <div class="card col-span-2 p-4 sm:col-span-1">
                <p class="text-xs font-semibold text-ink-500">Paid so far</p>
                <p class="mt-1 text-2xl font-extrabold text-emerald-700 tabular-nums">{{ $paidAmount !== null ? '₱' . number_format($paidAmount, fmod($paidAmount, 1.0) ? 2 : 0) : '—' }}</p>
                <p class="text-xs text-ink-500">{{ $paidAmount !== null ? 'paid and shipped, at the prices on your products' : 'some prices are not plain numbers' }}</p>
            </div>
        </div>

        <x-ui.card padding="p-4 sm:p-5">
            <form method="GET" action="{{ route('products.orders') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.4fr)_repeat(4,minmax(0,1fr))_auto]">
                <div>
                    <label class="sr-only" for="ordersQ">Search</label>
                    <input id="ordersQ" name="q" value="{{ $filters['q'] }}" class="field" placeholder="Search a name or e-mail" maxlength="80">
                </div>
                <div>
                    <label class="sr-only" for="ordersRoom">Meeting</label>
                    <select id="ordersRoom" name="room" class="field">
                        <option value="">Every meeting</option>
                        @foreach ($rooms as $r)<option value="{{ $r->id }}" @selected($filters['room'] === $r->id)>{{ $r->title }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="sr-only" for="ordersProduct">Product</label>
                    <select id="ordersProduct" name="product" class="field">
                        <option value="">Every product</option>
                        @foreach ($products as $p)<option value="{{ $p->id }}" @selected($filters['product'] === $p->id)>{{ $p->name }}{{ $p->code ? ' (' . $p->code . ')' : '' }}{{ $p->deleted_at ? ' · deleted' : '' }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="sr-only" for="ordersStatus">Status</label>
                    <select id="ordersStatus" name="status" class="field">
                        <option value="">Any status</option>
                        @foreach ($statusNames as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="sr-only" for="ordersSource">From</label>
                    <select id="ordersSource" name="source" class="field">
                        <option value="">From anywhere</option>
                        @foreach ($sourceNames as $key => $label)<option value="{{ $key }}" @selected($filters['source'] === $key)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="btn btn-primary flex-1"><x-lucide-search class="size-4" /> Show</button>
                    @if ($filtered)<a href="{{ route('products.orders') }}" class="btn btn-ghost" title="Show every order"><x-lucide-x class="size-4" /></a>@endif
                </div>
            </form>
        </x-ui.card>

        <x-ui.card padding="p-0">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
                <div class="flex items-center gap-3">
                    <input type="checkbox" class="checkbox" aria-label="Tick every order on this page" x-on:change="tickAll($event.target.checked)" :checked="rows.length && picked.length === rows.length">
                    <h2 class="text-base font-bold text-ink-900">{{ number_format($page->total()) }} {{ $page->total() === 1 ? 'order' : 'orders' }}@if ($filtered) <span class="font-normal text-ink-500">· filtered</span>@endif</h2>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <template x-if="picked.length">
                        <div class="flex flex-wrap items-center gap-2" data-bulk>
                            <span class="text-sm font-semibold text-ink-700" x-text="picked.length + ' ticked:'"></span>
                            <button type="button" class="btn btn-light btn-sm" x-on:click="bulk('paid')" :disabled="busy"><x-lucide-badge-check class="size-3.5 text-emerald-600" /> Paid</button>
                            <button type="button" class="btn btn-light btn-sm" x-on:click="bulk('shipped')" :disabled="busy"><x-lucide-truck class="size-3.5 text-brand-600" /> Shipped</button>
                            <button type="button" class="btn btn-light btn-sm" x-on:click="bulk('cancelled')" :disabled="busy"><x-lucide-ban class="size-3.5 text-red-600" /> Cancelled</button>
                        </div>
                    </template>
                    <a href="{{ route('products.orders.export', array_filter($filters)) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Download (CSV)</a>
                </div>
            </div>

            @if (! $rows)
                <div class="px-5 py-12 text-center">
                    <x-lucide-clipboard-list class="mx-auto size-10 text-ink-300" />
                    <p class="mt-3 text-sm text-ink-600">{{ $filtered ? 'No orders match.' : 'No orders yet. When someone types a product’s code in your meeting’s chat or in a comment on your live video, they show up here.' }}</p>
                    @unless ($filtered)<a href="{{ route('products.index') }}" class="btn btn-light btn-sm mt-4"><x-lucide-shopping-bag class="size-3.5" /> Your products and their codes</a>@endunless
                </div>
            @else
                <ul class="divide-y divide-ink-100">
                    <template x-for="o in rows" :key="o.id">
                        <li class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-3 px-5 py-4 lg:grid-cols-[auto_minmax(0,1.3fr)_minmax(0,1fr)_auto_minmax(0,1.2fr)] lg:items-center" data-order :data-id="o.id"
                            :class="o.status === 'cancelled' ? 'bg-ink-50/60' : ''">
                            <input type="checkbox" class="checkbox mt-1 lg:mt-0" :value="o.id" x-model.number="picked" :aria-label="'Tick ' + o.name">
                            <div class="min-w-0">
                                <p class="flex flex-wrap items-center gap-2">
                                    <span class="truncate font-semibold text-ink-900" :class="o.status === 'cancelled' && 'line-through decoration-ink-400'" x-text="o.name"></span>
                                    <span class="badge" :class="sourceClass(o.source)" x-text="sourceName(o.source)"></span>
                                    <template x-if="o.times > 1"><span class="badge bg-amber-50 text-amber-800 ring-1 ring-amber-200" x-text="'typed ' + o.times + ' times'"></span></template>
                                </p>
                                <p class="mt-0.5 truncate text-xs text-ink-500">
                                    <template x-if="o.email"><a class="hover:underline" :href="'mailto:' + o.email" x-text="o.email"></a></template>
                                    <template x-if="o.profile"><a class="font-semibold text-brand-700 hover:underline" :href="o.profile" target="_blank" rel="noopener">Their channel</a></template>
                                    <span x-text="(o.email || o.profile ? ' · ' : '') + (o.last || '')"></span>
                                </p>
                                <p class="mt-1 line-clamp-2 text-sm text-ink-600" x-show="o.message" x-text="'“' + o.message + '”'"></p>
                            </div>
                            <div class="col-start-2 min-w-0 lg:col-start-auto">
                                <p class="truncate text-sm font-semibold text-ink-900">
                                    <span x-text="o.product ? o.product.name : 'A deleted product'"></span>
                                    <template x-if="o.product && o.product.code"><span class="ml-1 rounded-md bg-ink-50 px-1.5 py-0.5 font-mono text-xs text-ink-600" x-text="o.product.code"></span></template>
                                </p>
                                <p class="truncate text-xs text-ink-500">
                                    <span x-text="o.product && o.product.price ? o.product.price : ''"></span>
                                    <template x-if="o.product && o.product.stock !== null"><span :class="o.product.stock === 0 ? 'font-bold text-red-600' : ''" x-text="(o.product.price ? ' · ' : '') + (o.product.stock === 0 ? 'Sold out' : o.product.stock + ' left')"></span></template>
                                    <span x-show="o.room" x-text="o.room ? ' · ' + o.room.title : ''"></span>
                                </p>
                            </div>
                            <div class="col-start-2 flex items-center gap-1 lg:col-start-auto" :aria-label="'How many for ' + o.name">
                                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="save(o, { quantity: Math.max(1, o.quantity - 1) })" :disabled="o.quantity <= 1 || o.busy" aria-label="One less"><x-lucide-minus class="size-3.5" /></button>
                                <span class="w-9 text-center text-sm font-bold text-ink-900 tabular-nums" x-text="o.quantity" title="How many"></span>
                                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="save(o, { quantity: o.quantity + 1 })" :disabled="o.busy" aria-label="One more"><x-lucide-plus class="size-3.5" /></button>
                            </div>
                            <div class="col-start-2 min-w-0 space-y-2 lg:col-start-auto">
                                <div class="flex flex-wrap gap-1" role="group" :aria-label="'Status of ' + o.name">
                                    <template x-for="[key, label] in statusList" :key="key">
                                        <button type="button" class="rounded-lg px-2.5 py-1 text-xs font-semibold ring-1 transition" :disabled="o.busy"
                                            :class="o.status === key ? statusOn(key) : 'bg-white text-ink-600 ring-ink-200 hover:bg-ink-50'"
                                            :aria-pressed="o.status === key" x-on:click="o.status !== key && save(o, { status: key })" x-text="label"></button>
                                    </template>
                                </div>
                                <input class="field py-1.5 text-xs" maxlength="500" placeholder="Note (address, size, colour…)" :value="o.note || ''" :aria-label="'Note for ' + o.name"
                                    x-on:change="save(o, { note: $event.target.value })" x-on:keydown.enter.prevent="$event.target.blur()">
                            </div>
                        </li>
                    </template>
                </ul>
                @if ($page->hasPages())
                    <div class="border-t border-ink-100 px-5 py-3">{{ $page->links() }}</div>
                @endif
            @endif
        </x-ui.card>

        <p class="text-xs text-ink-500">Marking an order <b>Paid</b> takes its pieces from the product’s stock (when you count it on the product); taking it back puts them back. Typing the code again counts on the same order.</p>
    </div>

    <script>
        window.ordersPage = (initial) => ({
            rows: initial.rows.map((o) => Object.assign(o, { busy: false })),
            picked: [],
            busy: false,
            statusList: Object.entries(initial.statuses),
            sourceName: (s) => ({ chat: 'Chat', facebook: 'Facebook', youtube: 'YouTube' })[s] || s,
            sourceClass: (s) => ({ chat: 'bg-brand-50 text-brand-700 ring-1 ring-brand-100', facebook: 'bg-blue-50 text-blue-700 ring-1 ring-blue-100', youtube: 'bg-red-50 text-red-700 ring-1 ring-red-100' })[s] || 'bg-ink-100 text-ink-700',
            statusOn: (s) => ({ new: 'bg-ink-900 text-white ring-ink-900', paid: 'bg-emerald-600 text-white ring-emerald-600', shipped: 'bg-brand-600 text-white ring-brand-600', cancelled: 'bg-red-600 text-white ring-red-600' })[s],
            tickAll(on) {
                this.picked = on ? this.rows.map((o) => o.id) : [];
            },
            async send(method, url, body) {
                const res = await fetch(url, {
                    method,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: JSON.stringify(body),
                });
                const data = await res.json().catch(() => null);
                if (!res.ok || !data || data.success === false) throw new Error((data && data.message) || 'Something went wrong. Try again.');
                return data;
            },
            /** The product's stock changed: every row of it says so. */
            stockOf(fresh) {
                if (!fresh.product) return;
                this.rows.forEach((o) => {
                    if (o.product && o.product.id === fresh.product.id) o.product.stock = fresh.product.stock;
                });
            },
            async save(o, changes) {
                o.busy = true;
                try {
                    const fresh = (await this.send('PUT', initial.urls.one + '/' + o.id, changes)).data;
                    Object.assign(o, fresh);
                    this.stockOf(fresh);
                    if (changes.status) Meetly.toast(fresh.status === 'paid' ? 'Marked paid.' : fresh.status === 'shipped' ? 'Marked shipped.' : fresh.status === 'cancelled' ? 'Cancelled.' : 'Back to new.');
                } catch (err) {
                    Meetly.toast(err.message, 'error');
                } finally {
                    o.busy = false;
                }
            },
            async bulk(status) {
                if (!this.picked.length) return;
                this.busy = true;
                try {
                    const d = await this.send('POST', initial.urls.bulk, { ids: this.picked, status });
                    for (const fresh of d.data) {
                        const o = this.rows.find((x) => x.id === fresh.id);
                        if (o) Object.assign(o, fresh);
                        this.stockOf(fresh);
                    }
                    this.picked = [];
                    Meetly.toast(d.message);
                } catch (err) {
                    Meetly.toast(err.message, 'error');
                } finally {
                    this.busy = false;
                }
            },
        });
    </script>
</x-layouts.app>
