@php
    use App\Services\Media\MediaStorage;
    $logoUrl = ! empty($brand['logoPath']) ? MediaStorage::assetUrl($brand['logoPath']) : null;
    $tabs = ['profile' => ['Profile', 'user-round'], 'password' => ['Password', 'key-round'], 'brand' => ['Studio brand', 'palette'], 'delete' => ['Delete account', 'trash-2']];
    $firstError = collect(array_keys($tabs))->first(fn ($bag) => $errors->getBag($bag)->any());
@endphp
<x-layouts.app title="Settings" heading="Settings" subheading="Your profile, password and the brand your Live Studio uses.">
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[220px_minmax(0,1fr)]"
        x-data="{ tab: @js($firstError ?? 'profile') }"
        x-init="if (['profile','password','brand','delete'].includes(location.hash.slice(1))) tab = location.hash.slice(1)">
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:px-0" aria-label="Settings sections">
            @foreach ($tabs as $key => [$label, $icon])
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'"
                    class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition"
                    :class="tab === '{{ $key }}' ? '{{ $key === 'delete' ? 'bg-red-50 text-red-700' : 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' }}' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900'">
                    <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                </a>
            @endforeach
        </nav>

        <div>
            {{-- Profile --}}
            <section id="profile" x-show="tab === 'profile'" class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Profile</h2>
                    <p class="mt-1 text-sm text-ink-600">This is how you appear to people in your meetings.</p>
                    <form method="POST" action="{{ route('settings.profile') }}" enctype="multipart/form-data" class="mt-6 space-y-5"
                        x-data="{ preview: @js($user->avatarUrl()), remove: false }">
                        @csrf @method('PUT')
                        <div class="flex flex-wrap items-center gap-5">
                            <div class="relative">
                                <template x-if="preview && !remove"><img :src="preview" alt="Your photo" class="size-20 rounded-2xl object-cover ring-1 ring-ink-200"></template>
                                <template x-if="!preview || remove"><div class="grid size-20 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-accent-500 text-2xl font-extrabold text-white">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</div></template>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <label class="btn btn-light btn-sm cursor-pointer">
                                    <x-lucide-upload class="size-4" /> Upload photo
                                    <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" class="sr-only" x-on:change="const f = $event.target.files[0]; if (f) { preview = URL.createObjectURL(f); remove = false }">
                                </label>
                                @if ($user->avatar_path)
                                    <label class="btn btn-ghost btn-sm cursor-pointer"><input type="checkbox" name="remove_avatar" value="1" class="checkbox" x-model="remove"> Remove</label>
                                @endif
                            </div>
                            @if ($errors->profile->first('avatar'))<p class="field-error w-full">{{ $errors->profile->first('avatar') }}</p>@endif
                        </div>
                        <div class="grid gap-5 sm:grid-cols-2">
                            <x-ui.input name="name" label="Full name" :value="$user->name" bag="profile" required maxlength="80" autocomplete="name" />
                            <x-ui.input name="email" type="email" label="Email" :value="$user->email" bag="profile" required autocomplete="email" />
                            <x-ui.input name="phone" label="Mobile number" :value="$user->phone" bag="profile" hint="Optional. Helps us find your GCash payments." inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" />
                        </div>
                        <div class="flex justify-end"><x-ui.button type="submit" icon="check">Save profile</x-ui.button></div>
                    </form>
                </x-ui.card>
            </section>

            {{-- Password --}}
            <section id="password" x-show="tab === 'password'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Change password</h2>
                    <p class="mt-1 text-sm text-ink-600">Use at least 8 characters. A short sentence is easy to remember and hard to guess.</p>
                    <form method="POST" action="{{ route('settings.password') }}" class="mt-6 max-w-md space-y-5">
                        @csrf @method('PUT')
                        <x-ui.input name="current_password" type="password" label="Current password" bag="password" required autocomplete="current-password" />
                        <x-ui.input name="password" type="password" label="New password" bag="password" required autocomplete="new-password" minlength="8" />
                        <x-ui.input name="password_confirmation" type="password" label="Type the new password again" bag="password" required autocomplete="new-password" />
                        <x-ui.button type="submit" icon="key-round">Change password</x-ui.button>
                    </form>
                </x-ui.card>
            </section>

            {{-- Studio brand --}}
            <section id="brand" x-show="tab === 'brand'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Studio brand</h2>
                    <p class="mt-1 text-sm text-ink-600">Your Live Studio uses these for name tags, lower thirds, banners and your logo bug — on every meeting and recording.</p>
                    <form method="POST" action="{{ route('settings.brand') }}" enctype="multipart/form-data" class="mt-6 grid gap-8 xl:grid-cols-[minmax(0,1fr)_340px]"
                        x-data="{ name: @js(old('brand_name', $brand['name'])), tagline: @js(old('tagline', $brand['tagline'])), primary: @js(old('primary', $brand['primary'])), accent: @js(old('accent', $brand['accent'])), logo: @js($logoUrl), removeLogo: false }">
                        @csrf @method('PUT')
                        <div class="space-y-5">
                            <x-ui.input name="brand_name" label="Name shown on screen" :value="$brand['name']" bag="brand" maxlength="60" x-model="name" />
                            <x-ui.input name="tagline" label="Tagline" :value="$brand['tagline']" bag="brand" maxlength="80" placeholder="e.g. Weekly team sync" x-model="tagline" />
                            <div class="grid grid-cols-2 gap-5">
                                <div>
                                    <label class="field-label" for="primary">Main colour</label>
                                    <div class="flex items-center gap-2"><input type="color" x-model="primary" class="h-11 w-14 cursor-pointer rounded-xl border-0 bg-transparent p-0"><input id="primary" name="primary" x-model="primary" class="field font-mono uppercase" maxlength="7" pattern="#[0-9A-Fa-f]{6}" required></div>
                                    @if ($errors->brand->first('primary'))<p class="field-error">{{ $errors->brand->first('primary') }}</p>@endif
                                </div>
                                <div>
                                    <label class="field-label" for="accent">Accent colour</label>
                                    <div class="flex items-center gap-2"><input type="color" x-model="accent" class="h-11 w-14 cursor-pointer rounded-xl border-0 bg-transparent p-0"><input id="accent" name="accent" x-model="accent" class="field font-mono uppercase" maxlength="7" pattern="#[0-9A-Fa-f]{6}" required></div>
                                    @if ($errors->brand->first('accent'))<p class="field-error">{{ $errors->brand->first('accent') }}</p>@endif
                                </div>
                            </div>
                            <div>
                                <span class="field-label">Logo</span>
                                <div class="flex flex-wrap items-center gap-3">
                                    <label class="btn btn-light btn-sm cursor-pointer">
                                        <x-lucide-image-up class="size-4" /> Upload logo
                                        <input type="file" name="logo" accept="image/jpeg,image/png,image/webp" class="sr-only" x-on:change="const f = $event.target.files[0]; if (f) { logo = URL.createObjectURL(f); removeLogo = false }">
                                    </label>
                                    @if ($logoUrl)
                                        <label class="btn btn-ghost btn-sm cursor-pointer"><input type="checkbox" name="remove_logo" value="1" class="checkbox" x-model="removeLogo"> Remove logo</label>
                                    @endif
                                </div>
                                <p class="field-hint">A PNG with a transparent background looks best.</p>
                                @if ($errors->brand->first('logo'))<p class="field-error">{{ $errors->brand->first('logo') }}</p>@endif
                            </div>
                            <x-ui.button type="submit" icon="check">Save brand</x-ui.button>
                        </div>

                        {{-- Live preview --}}
                        <div>
                            <p class="field-label">Preview</p>
                            <div class="relative aspect-video overflow-hidden rounded-2xl bg-ink-900 ring-1 ring-ink-200">
                                <div class="absolute inset-0 bg-[radial-gradient(circle_at_30%_30%,#3b2f8f,#0f1024_70%)]"></div>
                                <div class="absolute inset-0 grid place-items-center"><div class="grid size-24 place-items-center rounded-full bg-white/10 text-white/70 ring-1 ring-white/15"><x-lucide-user-round class="size-12" /></div></div>
                                <template x-if="logo && !removeLogo"><img :src="logo" alt="Your logo" class="absolute top-3 right-3 h-8 max-w-24 object-contain drop-shadow"></template>
                                <div class="absolute bottom-4 left-4 max-w-[85%] overflow-hidden rounded-lg shadow-lift">
                                    <div class="px-3 py-1.5 text-sm font-bold text-white" :style="`background:${primary}`" x-text="name || 'Your name'"></div>
                                    <div class="px-3 py-1 text-xs font-semibold text-white" :style="`background:${accent}`" x-show="tagline" x-text="tagline"></div>
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-ink-500">Name tag and logo bug as people see them in your meeting.</p>
                        </div>
                    </form>
                </x-ui.card>
            </section>

            {{-- Delete account --}}
            <section id="delete" x-show="tab === 'delete'" x-cloak class="scroll-mt-24">
                <x-ui.card class="ring-red-200">
                    <h2 class="text-lg font-bold text-red-700">Delete account</h2>
                    <p class="mt-1 text-sm text-ink-600">This removes your meetings, recordings and files and signs you out. It can't be undone. Paid time left on your plan is not refunded.</p>
                    <form method="POST" action="{{ route('settings.destroy') }}" class="mt-6 max-w-md space-y-5">
                        @csrf @method('DELETE')
                        <x-ui.input name="password" type="password" id="delete-password" label="Your password" bag="delete" required autocomplete="current-password" />
                        <x-ui.input name="confirm" label="Type DELETE to confirm" bag="delete" required autocomplete="off" />
                        <x-ui.button type="submit" variant="danger" icon="trash-2">Delete my account</x-ui.button>
                    </form>
                </x-ui.card>
            </section>
        </div>
    </div>
</x-layouts.app>
