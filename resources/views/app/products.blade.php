{{-- Products to show in meetings, webinars and live videos (paid plans): add, change, delete, and how each is doing. --}}
<x-layouts.app title="Products" heading="Products" subheading="Show what you sell in your meetings, webinars and live videos, with a link people can click.">
    <div x-data="productsPage(@js(['products' => $products, 'paid' => $paid, 'urls' => ['store' => route('products.store'), 'one' => url('/products')]]))" class="space-y-6">
        @include('app.partials.selling-tabs', ['current' => 'products', 'newOrders' => $newOrders])

        @unless ($paid)
            <x-ui.card class="border border-amber-200 bg-amber-50">
                <div class="flex flex-wrap items-center gap-4">
                    <x-lucide-shopping-bag class="size-8 shrink-0 text-amber-600" />
                    <div class="min-w-0 flex-1">
                        <h2 class="text-base font-bold text-ink-900">Selling is on the Starter plan</h2>
                        <p class="mt-1 text-sm text-ink-700">Show products on the screen with their price and a link, and let people type a code in the chat or in a Facebook or YouTube comment to get the link.</p>
                    </div>
                    <x-ui.button :href="route('billing.index').'#plans'" icon="sparkles">See plans</x-ui.button>
                </div>
            </x-ui.card>
        @endunless

        <x-ui.card>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0">
                    <h2 class="text-lg font-bold text-ink-900">How it works</h2>
                    <ol class="mt-2 space-y-1.5 text-sm text-ink-700">
                        <li><b class="text-ink-900">1.</b> Add a product: a picture, its name, price, a few words, the link where people buy it, and a short code (like <code class="rounded bg-ink-100 px-1">SHOES1</code>).</li>
                        <li><b class="text-ink-900">2.</b> In a meeting, open <b>Studio › Sell</b> and press <b>Show</b> next to a product. It slides onto the screen. People in the meeting can click it; webinar viewers can too.</li>
                        <li><b class="text-ink-900">3.</b> Anyone who types the code in the chat, or in a comment on your Facebook or YouTube live video, gets the link back by themselves.</li>
                        <li><b class="text-ink-900">4.</b> Everyone who typed a code lands on <a href="{{ route('products.orders') }}" class="font-semibold text-brand-700 hover:underline">Orders</a>: mark them paid and shipped, and download the list.</li>
                    </ol>
                </div>
                <button type="button" class="btn btn-primary" x-on:click="edit(null)" :disabled="!paid"><x-lucide-plus class="size-4" /> Add a product</button>
            </div>
        </x-ui.card>

        <template x-if="items.length === 0">
            <x-ui.card class="text-center">
                <x-lucide-package-open class="mx-auto size-10 text-ink-300" />
                <p class="mt-3 text-sm text-ink-600">No products yet. Add your first one: it takes a minute.</p>
            </x-ui.card>
        </template>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3" x-show="items.length">
            <template x-for="p in items" :key="p.id">
                <article class="flex flex-col overflow-hidden rounded-3xl bg-white shadow-soft ring-1 ring-ink-100" data-product>
                    <div class="flex gap-4 p-5">
                        <div class="grid size-20 shrink-0 place-items-center overflow-hidden rounded-2xl bg-ink-50 ring-1 ring-ink-100">
                            <template x-if="p.image"><img :src="p.image" alt="" class="size-full object-cover"></template>
                            <template x-if="!p.image"><x-lucide-image class="size-7 text-ink-300" /></template>
                        </div>
                        <div class="min-w-0 flex-1">
                            <h3 class="truncate text-base font-bold text-ink-900" x-text="p.name"></h3>
                            <p class="text-sm font-bold text-brand-700" x-text="p.price || ''"></p>
                            <p class="mt-1 line-clamp-2 text-sm text-ink-600" x-text="p.description || ''"></p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 px-5 text-xs">
                        <template x-if="p.code"><span class="rounded-lg bg-brand-50 px-2 py-1 font-mono font-bold text-brand-700 ring-1 ring-brand-100" x-text="'Code ' + p.code"></span></template>
                        <template x-if="p.stock !== null && p.stock !== undefined"><span class="rounded-lg px-2 py-1 font-bold ring-1" :class="p.stock === 0 ? 'bg-red-50 text-red-700 ring-red-100' : 'bg-emerald-50 text-emerald-700 ring-emerald-100'" x-text="p.stock === 0 ? 'Sold out' : p.stock + ' left'" data-stock></span></template>
                        <span class="rounded-lg bg-ink-50 px-2 py-1 font-semibold text-ink-700 ring-1 ring-ink-100" x-text="p.clicks + (p.clicks === 1 ? ' click' : ' clicks') + (p.people ? ' · ' + p.people + (p.people === 1 ? ' person' : ' people') : '')"></span>
                        <span class="rounded-lg bg-ink-50 px-2 py-1 font-semibold text-ink-700 ring-1 ring-ink-100" x-text="p.codes + (p.codes === 1 ? ' asked by code' : ' asked by code')"></span>
                    </div>
                    <div class="mt-auto flex items-center gap-2 border-t border-ink-100 px-5 py-3">
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(p.url, 'Link copied')" title="Copy its link through Meetly (clicks are counted)"><x-lucide-link class="size-3.5" /> Copy link</button>
                        <span class="flex-1"></span>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="edit(p)" :disabled="!paid"><x-lucide-pencil class="size-3.5" /> Change</button>
                        <button type="button" class="btn btn-ghost btn-sm text-red-600" x-on:click="remove(p)" :aria-label="'Delete ' + p.name"><x-lucide-trash-2 class="size-3.5" /></button>
                    </div>
                </article>
            </template>
        </div>

        <x-ui.modal name="product" title="Product" max-width="max-w-xl">
            <form class="space-y-4" x-on:submit.prevent="save()">
                <div class="flex items-center gap-4">
                    <div class="grid size-24 shrink-0 place-items-center overflow-hidden rounded-2xl bg-ink-50 ring-1 ring-ink-100">
                        <template x-if="form.preview"><img :src="form.preview" alt="" class="size-full object-cover"></template>
                        <template x-if="!form.preview"><x-lucide-image class="size-8 text-ink-300" /></template>
                    </div>
                    <div class="space-y-2">
                        <label class="btn btn-light btn-sm cursor-pointer"><x-lucide-upload class="size-3.5" /> <span x-text="form.preview ? 'Change the picture' : 'Add a picture'"></span>
                            <input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" x-on:change="pick($event)">
                        </label>
                        <button type="button" class="btn btn-ghost btn-sm" x-show="form.preview" x-on:click="form.preview = null; form.image = null; form.removeImage = true">Remove it</button>
                        <p class="text-xs text-ink-500">A square picture looks best.</p>
                    </div>
                </div>
                <div>
                    <label class="field-label" for="productName">Name</label>
                    <input id="productName" class="field" x-model="form.name" maxlength="120" required placeholder="e.g. Running shoes">
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label class="field-label" for="productPrice">Price</label>
                        <input id="productPrice" class="field" x-model="form.price" maxlength="40" placeholder="e.g. ₱1,299">
                    </div>
                    <div>
                        <label class="field-label" for="productCode">Code <span class="font-normal text-ink-500">(optional)</span></label>
                        <input id="productCode" class="field font-mono uppercase" x-model="form.code" maxlength="20" placeholder="e.g. SHOES1" autocomplete="off" spellcheck="false">
                    </div>
                </div>
                <p class="-mt-2 text-xs text-ink-500">When someone types the code in the chat or a Facebook or YouTube comment, they get the link. One code per product: letters and numbers, no spaces.</p>
                <div>
                    <label class="field-label" for="productStock">How many are left <span class="font-normal text-ink-500">(optional)</span></label>
                    <input id="productStock" type="number" min="0" max="1000000" step="1" inputmode="numeric" class="field sm:w-48" x-model="form.stock" placeholder="Not counted">
                    <p class="field-hint">The card on the screen can say how many are left, then <b>Sold out</b>. Orders you mark paid take from it. Leave it empty not to count.</p>
                </div>
                <div>
                    <label class="field-label" for="productText">A few words <span class="font-normal text-ink-500">(optional)</span></label>
                    <textarea id="productText" class="field" rows="2" x-model="form.description" maxlength="300" placeholder="e.g. Light, comfy, in 5 colours"></textarea>
                </div>
                <div>
                    <label class="field-label" for="productLink">Link to buy it</label>
                    <input id="productLink" type="url" class="field" x-model="form.link" maxlength="1000" required placeholder="https://shopee.ph/your-product">
                </div>
                <p class="text-sm text-red-600" x-show="error" x-text="error" role="alert"></p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', 'product')">Cancel</button>
                    <button type="submit" class="btn btn-primary" :disabled="busy"><x-lucide-check class="size-4" /> <span x-text="busy ? 'Saving…' : 'Save'"></span></button>
                </div>
            </form>
        </x-ui.modal>
    </div>

    <script>
        window.productsPage = (initial) => ({
            items: initial.products,
            paid: initial.paid,
            form: {},
            editing: null,
            busy: false,
            error: '',
            edit(p) {
                this.editing = p ? p.id : null;
                this.error = '';
                this.form = p
                    ? { name: p.name, price: p.price || '', description: p.description || '', link: p.link, code: p.code || '', stock: p.stock === null || p.stock === undefined ? '' : String(p.stock), preview: p.image, image: null, removeImage: false }
                    : { name: '', price: '', description: '', link: '', code: '', stock: '', preview: null, image: null, removeImage: false };
                this.$dispatch('open-modal', 'product');
            },
            /** The picture made small in the browser (800 px at most), sent with the rest. */
            async pick(e) {
                const file = e.target.files && e.target.files[0];
                e.target.value = '';
                if (!file) return;
                try {
                    const bmp = await createImageBitmap(file);
                    const k = Math.min(1, 800 / Math.max(bmp.width, bmp.height));
                    const cv = document.createElement('canvas');
                    cv.width = Math.max(1, Math.round(bmp.width * k));
                    cv.height = Math.max(1, Math.round(bmp.height * k));
                    cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
                    bmp.close();
                    const png = file.type === 'image/png';
                    this.form.image = cv.toDataURL(png ? 'image/png' : 'image/jpeg', 0.86);
                    if (this.form.image.length > 1900000) this.form.image = cv.toDataURL('image/jpeg', 0.8);
                    this.form.preview = this.form.image;
                    this.form.removeImage = false;
                } catch (err) {
                    Meetly.toast('That picture could not be opened. Try a JPG or PNG.', 'error');
                }
            },
            async send(method, url, body) {
                const res = await fetch(url, {
                    method,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: body ? JSON.stringify(body) : undefined,
                });
                const data = await res.json().catch(() => null);
                if (!res.ok || !data || data.success === false) throw new Error((data && data.message) || 'Something went wrong. Try again.');
                return data;
            },
            async save() {
                this.busy = true;
                this.error = '';
                try {
                    const stock = String(this.form.stock === null || this.form.stock === undefined ? '' : this.form.stock).trim();
                    const body = { name: this.form.name, price: this.form.price, description: this.form.description, link: this.form.link, code: this.form.code, stock: stock === '' ? null : Number(stock), image: this.form.image, removeImage: this.form.removeImage };
                    const data = this.editing
                        ? await this.send('PUT', initial.urls.one + '/' + this.editing, body)
                        : await this.send('POST', initial.urls.store, body);
                    const i = this.items.findIndex((x) => x.id === data.data.id);
                    if (i >= 0) this.items.splice(i, 1, data.data);
                    else this.items.push(data.data);
                    this.$dispatch('close-modal', 'product');
                    Meetly.toast('Saved.');
                } catch (err) {
                    this.error = err.message;
                } finally {
                    this.busy = false;
                }
            },
            async remove(p) {
                if (!confirm('Delete “' + p.name + '”? Its code stops working; its clicks stay in your reports.')) return;
                try {
                    await this.send('DELETE', initial.urls.one + '/' + p.id);
                    this.items = this.items.filter((x) => x.id !== p.id);
                    Meetly.toast('Product deleted.');
                } catch (err) {
                    Meetly.toast(err.message, 'error');
                }
            },
        });
    </script>
</x-layouts.app>
