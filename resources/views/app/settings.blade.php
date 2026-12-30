@php
    use App\Services\Media\MediaStorage;
    use App\Support\BannedWords;
    use App\Support\JoinBrand;
    $logoUrl = ! empty($brand['logoPath']) ? MediaStorage::assetUrl($brand['logoPath']) : null;
    $tabs = ['profile' => ['Profile', 'user-round'], 'appearance' => ['Appearance', 'sun-moon'], 'password' => ['Password', 'key-round'], 'security' => ['Security', 'shield-check'], 'brand' => ['Brand', 'palette'], 'chat' => ['Chat', 'message-square-warning'], 'ai' => ['AI', 'sparkles'], 'recordings' => ['Recordings', 'cloud-upload'], 'delete' => ['Delete account', 'trash-2']];
    $firstError = collect(array_keys($tabs))->first(fn ($bag) => $errors->getBag($bag)->any());
    // Settings › Security's forms have bags of their own (SecurityController); new recovery codes show there too.
    $securityBags = ['app', 'email', 'emailCode', 'recovery', 'google', 'off-app', 'off-email'];
    if (! $firstError && (session('recoveryCodes') || collect($securityBags)->contains(fn ($bag) => $errors->getBag($bag)->any()))) {
        $firstError = 'security';
    }
    $tab = $tab ?? 'profile';
@endphp
<x-layouts.app title="Settings" heading="Settings" subheading="Your profile, light or dark look, password and sign-in security, your brand, the chat's banned words, how the AI works for you, and where your recordings are saved.">
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[220px_minmax(0,1fr)]"
        x-data="{ tab: @js($firstError ?? $tab) }"
        x-init="if (@js(array_keys($tabs)).includes(location.hash.slice(1))) tab = location.hash.slice(1)"
        x-on:hashchange.window="if (@js(array_keys($tabs)).includes(location.hash.slice(1))) tab = location.hash.slice(1)">
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:px-0" aria-label="Settings sections">
            @foreach ($tabs as $key => [$label, $icon])
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'"
                    class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition"
                    :class="tab === '{{ $key }}' ? '{{ $key === 'delete' ? 'bg-red-50 text-red-700' : 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' }}' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900'">
                    <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                </a>
                @if ($key === 'recordings')
                    <a href="{{ route('streaming.index') }}" class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold text-ink-600 transition hover:bg-white/70 hover:text-ink-900" data-streaming-link>
                        <x-lucide-radio class="size-4" /> Live streaming
                    </a>
                @endif
            @endforeach
        </nav>

        <div>
            {{-- Profile --}}
            <section id="profile" x-show="tab === 'profile'" @if ($tab !== 'profile' && ! $firstError) x-cloak @endif class="scroll-mt-24">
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

            {{-- Appearance: light, dark or the device's own (App\Support\Theme) --}}
            <section id="appearance" x-show="tab === 'appearance'" @if ($tab !== 'appearance') x-cloak @endif class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Appearance</h2>
                    <p class="mt-1 text-sm text-ink-600">Light or dark, on every page and on the website when you are signed in. System follows your phone or computer. Meetings, the Studio and the editors stay dark, so videos look their best.</p>
                    <x-ui.theme-picker class="mt-6 max-w-md" />
                </x-ui.card>
            </section>

            {{-- Password --}}
            <section id="password" x-show="tab === 'password'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    @if ($user->password_unset)
                        <h2 class="text-lg font-bold text-ink-900">Choose a password</h2>
                        <p class="mt-1 text-sm text-ink-600">You signed up with Google. Choose a password too, so you can also sign in with your e-mail. Use at least 8 characters.</p>
                    @else
                        <h2 class="text-lg font-bold text-ink-900">Change password</h2>
                        <p class="mt-1 text-sm text-ink-600">Use at least 8 characters. A short sentence is easy to remember and hard to guess.</p>
                    @endif
                    <form method="POST" action="{{ route('settings.password') }}" class="mt-6 max-w-md space-y-5">
                        @csrf @method('PUT')
                        @unless ($user->password_unset)
                            <x-ui.input name="current_password" type="password" label="Current password" bag="password" required autocomplete="current-password" />
                        @endunless
                        <x-ui.input name="password" type="password" label="New password" bag="password" required autocomplete="new-password" minlength="8" />
                        <x-ui.input name="password_confirmation" type="password" label="Type the new password again" bag="password" required autocomplete="new-password" />
                        <x-ui.button type="submit" icon="key-round">{{ $user->password_unset ? 'Save password' : 'Change password' }}</x-ui.button>
                    </form>
                </x-ui.card>
            </section>

            {{-- Security: two-step sign-in and Google --}}
            @include('app.partials.settings-security')

            {{-- Studio brand --}}
            <section id="brand" x-show="tab === 'brand'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Brand</h2>
                    <p class="mt-1 text-sm text-ink-600">Your Live Studio uses these for name tags, lower thirds, banners and your logo bug — on every meeting and recording. Your join, registration and booking pages and their e-mails can wear them too.</p>
                    <form method="POST" action="{{ route('settings.brand') }}" enctype="multipart/form-data" class="mt-6 grid gap-8 xl:grid-cols-[minmax(0,1fr)_340px]"
                        x-data="{ name: @js(old('brand_name', $brand['name'])), tagline: @js(old('tagline', $brand['tagline'])), primary: @js(old('primary', $brand['primary'])), accent: @js(old('accent', $brand['accent'])), logo: @js($logoUrl), removeLogo: false,
                            theme: @js(old('theme', $brand['theme'])), style: @js(old('page_style', $brand['pageStyle'])), joinPages: @js((bool) old('join_pages', $brand['joinPages'])), themes: @js(JoinBrand::THEMES), goodbye: @js(old('goodbye', $brand['goodbye'])),
                            pick(key) { this.theme = key; this.primary = this.themes[key][1]; this.accent = this.themes[key][2]; },
                            ink(hex) { const c = (hex || '').replace('#', ''); if (!/^[0-9a-fA-F]{6}$/.test(c)) return '#ffffff'; const l = [0, 2, 4].map((i) => { const v = parseInt(c.substr(i, 2), 16) / 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2] > 0.45 ? '#1c1d16' : '#ffffff'; },
                            onWhite(hex) { return this.ink(hex) === '#ffffff' ? hex : '#1c1d16'; } }"
                        x-effect="if (theme !== 'custom' && themes[theme] && (themes[theme][1] !== primary.toUpperCase() || themes[theme][2] !== accent.toUpperCase())) theme = 'custom'">
                        @csrf @method('PUT')
                        <div class="space-y-5">
                            <x-ui.input name="brand_name" label="Name shown on screen" :value="$brand['name']" bag="brand" maxlength="60" x-model="name" />
                            <x-ui.input name="tagline" label="Tagline" :value="$brand['tagline']" bag="brand" maxlength="80" placeholder="e.g. Weekly team sync" x-model="tagline" />
                            <div>
                                <span class="field-label">Colour theme</span>
                                <input type="hidden" name="theme" :value="theme">
                                <div class="flex flex-wrap gap-2">
                                    @foreach (JoinBrand::THEMES as $key => [$themeName, $themePrimary, $themeAccent])
                                        <button type="button" class="inline-flex items-center gap-2 rounded-xl px-2.5 py-1.5 text-xs font-semibold ring-1 transition" :class="theme === '{{ $key }}' ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" x-on:click="pick('{{ $key }}')" data-theme="{{ $key }}">
                                            <span class="flex"><span class="size-4 rounded-full ring-2 ring-white" style="background: {{ $themePrimary }}"></span><span class="-ml-1.5 size-4 rounded-full ring-2 ring-white" style="background: {{ $themeAccent }}"></span></span>{{ $themeName }}
                                        </button>
                                    @endforeach
                                    <span class="inline-flex items-center rounded-xl px-2.5 py-1.5 text-xs font-semibold text-ink-500 border border-dashed border-ink-300" x-show="theme === 'custom'">Custom</span>
                                </div>
                            </div>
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
                            <fieldset>
                                <legend class="field-label">Goodbye screen</legend>
                                <div class="flex flex-wrap gap-2">
                                    <label class="inline-flex h-11 cursor-pointer items-center gap-2 rounded-xl px-3 text-xs font-semibold ring-1 transition focus-within:ring-2 focus-within:ring-brand-500" :class="goodbye === 'logo' ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" data-goodbye="logo">
                                        <input type="radio" name="goodbye" value="logo" class="sr-only" x-model="goodbye">
                                        <x-lucide-image class="size-5" aria-hidden="true" /> Your logo
                                    </label>
                                    @foreach (JoinBrand::GOODBYE_ICONS as $iconKey => [$iconName, $iconSvg])
                                        <label class="grid size-11 cursor-pointer place-items-center rounded-xl ring-1 transition focus-within:ring-2 focus-within:ring-brand-500" :class="goodbye === '{{ $iconKey }}' ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300'" title="{{ $iconName }}" data-goodbye="{{ $iconKey }}">
                                            <input type="radio" name="goodbye" value="{{ $iconKey }}" class="sr-only" x-model="goodbye">
                                            <x-dynamic-component :component="'lucide-'.$iconSvg" class="size-5" aria-hidden="true" />
                                            <span class="sr-only">{{ $iconName }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <p class="field-hint">What everyone sees when they leave or you end the meeting.<span x-show="goodbye === 'logo' && (!logo || removeLogo)" x-cloak> Upload a logo above, or people see the door.</span></p>
                                @if ($errors->brand->first('goodbye'))<p class="field-error">{{ $errors->brand->first('goodbye') }}</p>@endif
                            </fieldset>
                            <div class="rounded-2xl p-4 ring-1 ring-ink-200">
                                <label class="flex items-start gap-3">
                                    <input type="checkbox" name="join_pages" value="1" class="checkbox mt-0.5" x-model="joinPages">
                                    <span class="text-sm">
                                        <span class="font-semibold text-ink-900">Use it on my join, registration and booking pages</span>
                                        <span class="block text-ink-600">Guests see your logo and colours before they join, and in the e-mails LemonJuice sends them.</span>
                                    </span>
                                </label>
                                <div class="mt-3 flex flex-wrap items-center gap-3 pl-7" x-show="joinPages">
                                    <span class="text-sm font-semibold text-ink-800">Page style</span>
                                    @foreach (JoinBrand::STYLES as $styleKey => $styleName)
                                        <label class="inline-flex items-center gap-1.5 text-sm text-ink-700"><input type="radio" name="page_style" value="{{ $styleKey }}" class="radio" x-model="style"> {{ $styleName }}</label>
                                    @endforeach
                                </div>
                            </div>
                            <x-ui.button type="submit" icon="check">Save brand</x-ui.button>
                        </div>

                        {{-- Live preview --}}
                        <div>
                            <p class="field-label">Preview</p>
                            <div class="relative aspect-video overflow-hidden rounded-2xl bg-ink-900 ring-1 ring-ink-200">
                                <div class="absolute inset-0 bg-[radial-gradient(circle_at_30%_30%,#4a4834,#15160f_70%)]"></div>
                                <div class="absolute inset-0 grid place-items-center"><div class="grid size-24 place-items-center rounded-full bg-white/10 text-white/70 ring-1 ring-white/15"><x-lucide-user-round class="size-12" /></div></div>
                                <template x-if="logo && !removeLogo"><img :src="logo" alt="Your logo" class="absolute top-3 right-3 h-8 max-w-24 object-contain drop-shadow"></template>
                                <div class="absolute bottom-4 left-4 max-w-[85%] overflow-hidden rounded-lg shadow-lift">
                                    <div class="px-3 py-1.5 text-sm font-bold" :style="`background:${primary};color:${ink(primary)}`" x-text="name || 'Your name'"></div>
                                    <div class="px-3 py-1 text-xs font-semibold" :style="`background:${accent};color:${ink(accent)}`" x-show="tagline" x-text="tagline"></div>
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-ink-500">Name tag and logo bug as people see them in your meeting.</p>

                            <p class="field-label mt-6">Join page</p>
                            <div class="stay-light overflow-hidden rounded-2xl ring-1 ring-ink-200" :style="style === 'dark' ? 'background:#0e0f0a' : (style === 'brand' ? `background:${primary}` : 'background:#f8f8f2')">
                                <div class="flex items-center justify-center gap-2 pt-4">
                                    <template x-if="logo && !removeLogo"><img :src="logo" alt="" class="h-6 max-w-20 object-contain"></template>
                                    <span class="text-xs font-extrabold" :class="style === 'light' ? 'text-ink-900' : (style === 'brand' ? '' : 'text-white')" :style="style === 'brand' ? `color:${ink(primary)}` : ''" x-text="name || 'Your brand'"></span>
                                </div>
                                <div class="m-4 rounded-xl bg-white p-3 shadow-soft">
                                    <div class="h-1 rounded-full" :style="`background:${primary}`"></div>
                                    <p class="mt-2 text-[11px] font-bold uppercase" :style="`color:${onWhite(primary)}`">Register for the webinar</p>
                                    <div class="mt-2 h-2 w-3/4 rounded bg-ink-100"></div>
                                    <div class="mt-1.5 h-2 w-1/2 rounded bg-ink-100"></div>
                                    <div class="mt-3 rounded-lg py-1.5 text-center text-[11px] font-bold" :style="`background:${primary};color:${ink(primary)}`">Register</div>
                                </div>
                            </div>

                            <p class="field-label mt-6">Goodbye screen</p>
                            <div class="rounded-2xl bg-[#0e0f0a] px-4 py-7 text-center ring-1 ring-ink-200" data-goodbye-preview>
                                <template x-if="goodbye === 'logo' && logo && !removeLogo"><img :src="logo" alt="Your logo" class="mx-auto mb-3 max-h-14 max-w-36 object-contain"></template>
                                <div x-show="!(goodbye === 'logo' && logo && !removeLogo)" class="mx-auto mb-3 grid size-12 place-items-center rounded-2xl" :style="joinPages ? `background:color-mix(in srgb, ${primary} 24%, transparent);color:color-mix(in srgb, ${primary} 45%, #fff)` : 'background:rgba(255,212,59,.18);color:#ffd43b'">
                                    @foreach (JoinBrand::GOODBYE_ICONS as $iconKey => [$iconName, $iconSvg])
                                        <x-dynamic-component :component="'lucide-'.$iconSvg" class="size-6" aria-hidden="true" x-show="(goodbye === 'logo' ? 'door' : goodbye) === '{{ $iconKey }}'" />
                                    @endforeach
                                </div>
                                <p class="text-sm font-bold text-white">The meeting has ended</p>
                                <p class="mt-1 text-xs text-white/60">Thanks for joining!</p>
                            </div>
                            <p class="mt-2 text-xs text-ink-500">Everyone sees it when they leave or you end the meeting.</p>
                        </div>
                    </form>
                </x-ui.card>
            </section>

            {{-- Chat: the banned words of every meeting's and webinar's chat --}}
            <section id="chat" x-show="tab === 'chat'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-lg font-bold text-ink-900">Banned words</h2>
                        @if ($bannedStarter)
                            <span class="rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-semibold text-brand-700 ring-1 ring-brand-100">LemonJuice’s starter list</span>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-ink-600">In all your meetings and webinars these words are covered in the chat (<span class="font-mono">****</span>), and Facebook or YouTube comments with them stay off the screen and out of the chat.</p>
                    @if ($bannedStarter)
                        <p class="mt-2 text-sm text-ink-600">We filled it in for you: swear words and insults in English and Filipino, and the usual money-scam phrases. Change it any way you like.</p>
                    @endif
                    @php $bannedError = $errors->getBag('chat')->first('banned_words'); @endphp
                    <form method="POST" action="{{ route('settings.chat') }}" class="mt-6 space-y-4">
                        @csrf @method('PUT')
                        <div>
                            <label for="banned_words" class="field-label">Words and phrases <span class="font-normal text-ink-500">(one per line, or with commas)</span></label>
                            <textarea id="banned_words" name="banned_words" rows="10" class="field font-mono text-sm{{ $bannedError ? ' ring-red-400' : '' }}" spellcheck="false" @if ($bannedError) aria-invalid="true" aria-describedby="banned_words-error" @endif>{{ old('banned_words', implode("\n", $bannedWords)) }}</textarea>
                            @if ($bannedError)
                                <p id="banned_words-error" class="field-error">{{ $bannedError }}</p>
                            @else
                                <p class="field-hint">Whole words only: “ass” doesn’t cover “class”. Capitals don’t matter. Up to {{ BannedWords::MAX }}, {{ BannedWords::LENGTH }} letters each. A meeting can add its own in the room, under Comments › Banned words.</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button type="submit" icon="check">Save banned words</x-ui.button>
                            @unless ($bannedStarter)
                                <x-ui.button type="submit" variant="ghost" icon="rotate-ccw" name="reset" value="1" formnovalidate>Reset to the starter list</x-ui.button>
                            @endunless
                        </div>
                    </form>
                </x-ui.card>
            </section>

            {{-- AI: who does the AI work (App\Services\Ai\AiConnection) --}}
            <section id="ai" x-show="tab === 'ai'" x-cloak class="scroll-mt-24">
                @php
                    $aiErrors = $errors->getBag('ai');
                    $aiPaid = (bool) $user->currentPlan()['aiClips'];
                    $siteOrigin = request()->getSchemeAndHttpHost();
                @endphp
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">How the AI works for you</h2>
                    <p class="mt-1 text-sm text-ink-600">The AI finds the best clips in your videos and writes their captions, in the video editor. Choose who does that work. Everything else stays the same.</p>

                    @if ($user->hasNoLimits())
                        <div class="mt-6 flex items-start gap-3 rounded-2xl bg-brand-50 p-4 text-sm text-brand-900 ring-1 ring-brand-100">
                            <x-lucide-shield-check class="mt-0.5 size-5 shrink-0" />
                            <p>You’re a LemonJuice admin: your AI features always use LemonJuice’s own AI, with no limit and no credits.</p>
                        </div>
                    @elseif (! $aiPaid)
                        <div class="mt-6 flex flex-col items-start gap-3 rounded-2xl bg-ink-50 p-4 text-sm text-ink-700 ring-1 ring-ink-100">
                            <p class="flex items-start gap-2"><x-lucide-lock class="mt-0.5 size-4 shrink-0 text-ink-500" /> AI clips and AI captions come with a paid plan.</p>
                            <a href="{{ route('billing.index') }}#plans" class="btn btn-primary"><x-lucide-arrow-up class="size-4" /> See the plans</a>
                        </div>
                    @else
                        <form method="POST" action="{{ route('settings.ai') }}" class="mt-6 space-y-6"
                            x-data="{
                                mode: @js(old('mode', $ai['chosen'])),
                                provider: @js(old('provider', $ai['provider'])),
                                local: { kind: 'ollama', url: '', model: '' },
                                models: [],
                                testing: false,
                                said: '',
                                ok: false,
                                init() { if (window.MeetlyLocalAI) { this.local = MeetlyLocalAI.get(); } },
                                pickKind(kind) { this.local.kind = kind; this.local.url = MeetlyLocalAI.KINDS[kind].url; this.local.model = ''; this.models = []; this.said = ''; this.keep(); },
                                keep() { if (window.MeetlyLocalAI) MeetlyLocalAI.put(this.local); },
                                async test() {
                                    this.testing = true; this.said = ''; this.ok = false;
                                    try {
                                        this.local.url = MeetlyLocalAI.clean(this.local.url);
                                        this.models = await MeetlyLocalAI.test(this.local);
                                        if (!this.models.includes(this.local.model)) this.local.model = this.models[0];
                                        this.ok = true;
                                        this.said = 'Connected: ' + this.models.length + (this.models.length === 1 ? ' model' : ' models') + ' found. Choose the one to use.';
                                        this.keep();
                                    } catch (e) { this.said = e.message; }
                                    this.testing = false;
                                },
                            }">
                            @csrf @method('PUT')
                            <fieldset>
                                <legend class="field-label">Who does the AI work</legend>
                                <div class="mt-2 grid gap-3 md:grid-cols-3">
                                    @foreach ([
                                        'credits' => ['sparkles', 'LemonJuice AI', 'The easiest: nothing to set up. Uses your AI credits (' . number_format($aiCredits['left']) . ' left).'],
                                        'own' => ['key-round', 'My own AI key', 'Your own Claude or Gemini key. They bill you for what you use; no AI credits.'],
                                        'local' => ['laptop', 'AI on my computer', 'Free and private: Ollama or LM Studio on this computer. Slower, and it reads words only.'],
                                    ] as $value => [$icon, $label, $hint])
                                        <label class="flex cursor-pointer flex-col gap-2 rounded-2xl p-4 ring-1 transition" :class="mode === '{{ $value }}' ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-white ring-ink-200 hover:ring-ink-400'">
                                            <span class="flex items-center gap-2">
                                                <input type="radio" name="mode" value="{{ $value }}" x-model="mode" class="size-4 text-brand-600 focus:ring-brand-500">
                                                <x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-brand-600" />
                                                <span class="font-bold text-ink-900">{{ $label }}</span>
                                            </span>
                                            <span class="text-xs leading-5 text-ink-600">{{ $hint }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @if ($aiErrors->has('mode'))<p class="field-error mt-2">{{ $aiErrors->first('mode') }}</p>@endif
                            </fieldset>

                            {{-- LemonJuice AI: the credits --}}
                            <div x-show="mode === 'credits'" class="rounded-2xl bg-ink-50 p-4 text-sm text-ink-700 ring-1 ring-ink-100">
                                <p><strong class="text-ink-900">{{ number_format($aiCredits['left']) }} AI credits left</strong>: {{ number_format($aiCredits['month']) }} of your plan’s {{ number_format($aiCredits['cap']) }} this month (back on {{ $aiCredits['renews'] }}){{ $aiCredits['bought'] > 0 ? ' and ' . number_format($aiCredits['bought']) . ' bought' : '' }}.</p>
                                <p class="mt-1 text-xs text-ink-500">AI clips use 1 credit for each minute of video; captions 1 credit for every {{ \App\Services\Ai\AiCredits::CLIPS_PER_CREDIT }} clips.</p>
                                <a href="{{ route('billing.index') }}#ai-credits" class="mt-3 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline"><x-lucide-plus class="size-3.5" /> Buy more AI credits</a>
                            </div>

                            {{-- Their own key --}}
                            <div x-show="mode === 'own'" x-cloak class="space-y-4">
                                <fieldset>
                                    <legend class="field-label">Your AI</legend>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @foreach (\App\Services\Ai\AiConnection::PROVIDERS as $value => $label)
                                            <label class="cursor-pointer rounded-full px-3.5 py-1.5 text-sm font-semibold ring-1 transition" :class="provider === '{{ $value }}' ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'">
                                                <input type="radio" name="provider" value="{{ $value }}" x-model="provider" class="sr-only"> {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </fieldset>
                                <div>
                                    <label for="ai-key" class="field-label">Your API key</label>
                                    <input id="ai-key" name="key" type="password" autocomplete="off" spellcheck="false" class="field font-mono text-sm{{ $aiErrors->has('key') ? ' ring-red-400' : '' }}"
                                        :placeholder="@js($ai['keySet']) && provider === @js($ai['provider']) ? @js('Saved key ending in ' . $ai['keyEnd'] . ': leave empty to keep it') : 'Paste your key here'">
                                    @if ($aiErrors->has('key'))
                                        <p class="field-error">{{ $aiErrors->first('key') }}</p>
                                    @else
                                        <p class="field-hint" x-show="provider === 'claude'">Get one at <a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">console.anthropic.com</a> › API keys.</p>
                                        <p class="field-hint" x-show="provider === 'gemini'" x-cloak>Get one at <a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">aistudio.google.com</a> › Get API key.</p>
                                    @endif
                                    <p class="mt-2 text-xs text-ink-500">We check it with Anthropic or Google first, keep it encrypted, and use it only for your AI features. It is never shown again.</p>
                                </div>
                                @if ($ai['keySet'])
                                    <button type="submit" name="forget" value="1" formnovalidate class="inline-flex items-center gap-1.5 text-xs font-bold text-red-700 hover:underline"><x-lucide-trash-2 class="size-3.5" /> Remove my saved key</button>
                                @endif
                            </div>

                            {{-- The AI on this computer: kept in this browser --}}
                            <div x-show="mode === 'local'" x-cloak class="space-y-4">
                                <fieldset>
                                    <legend class="field-label">The app on your computer</legend>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <template x-for="(k, key) in (window.MeetlyLocalAI ? MeetlyLocalAI.KINDS : {})" :key="key">
                                            <button type="button" class="rounded-full px-3.5 py-1.5 text-sm font-semibold ring-1 transition" :class="local.kind === key ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" x-on:click="pickKind(key)" x-text="k.name"></button>
                                        </template>
                                    </div>
                                </fieldset>
                                <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                                    <div class="grow">
                                        <label for="ai-local-url" class="field-label">Its address</label>
                                        <input id="ai-local-url" type="text" class="field font-mono text-sm" x-model="local.url" x-on:change="keep()" spellcheck="false" autocomplete="off">
                                    </div>
                                    <button type="button" class="btn btn-light" x-on:click="test()" :disabled="testing"><x-lucide-plug-zap class="size-4" /> <span x-text="testing ? 'Trying…' : 'Test the connection'">Test the connection</span></button>
                                </div>
                                <p x-show="said" x-cloak class="flex items-start gap-2 rounded-xl p-3 text-sm ring-1" :class="ok ? 'bg-brand-50 text-brand-900 ring-brand-100' : 'bg-amber-50 text-amber-900 ring-amber-200'"><span x-text="said"></span></p>
                                <fieldset x-show="models.length" x-cloak>
                                    <legend class="field-label">The model to use</legend>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <template x-for="m in models" :key="m">
                                            <button type="button" class="rounded-full px-3 py-1.5 font-mono text-xs font-semibold ring-1 transition" :class="local.model === m ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" x-on:click="local.model = m; keep()" x-text="m"></button>
                                        </template>
                                    </div>
                                </fieldset>
                                <p x-show="!models.length && local.model" x-cloak class="text-sm text-ink-600">Model: <span class="font-mono font-semibold" x-text="local.model"></span></p>
                                <div class="rounded-2xl bg-ink-50 p-4 text-sm text-ink-700 ring-1 ring-ink-100">
                                    <p class="font-bold text-ink-900" x-show="local.kind === 'ollama'">Setting up Ollama (free)</p>
                                    <ol class="mt-2 list-decimal space-y-1.5 pl-5" x-show="local.kind === 'ollama'">
                                        <li>Install it from <a href="https://ollama.com/download" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">ollama.com</a>.</li>
                                        <li>Get a model: in a terminal, run <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs ring-1 ring-ink-200">ollama pull qwen2.5:7b</code> (or <span class="font-mono text-xs">llama3.2</span> on a smaller computer).</li>
                                        <li>Let LemonJuice ask it. On Windows run <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs ring-1 ring-ink-200">setx OLLAMA_ORIGINS "{{ $siteOrigin }}"</code>, on a Mac <code class="rounded bg-white px-1.5 py-0.5 font-mono text-xs ring-1 ring-ink-200">launchctl setenv OLLAMA_ORIGINS "{{ $siteOrigin }}"</code>. Then quit Ollama and open it again.</li>
                                        <li>Press <strong>Test the connection</strong>. If your browser asks to let this site reach apps on your device, allow it.</li>
                                    </ol>
                                    <p class="font-bold text-ink-900" x-show="local.kind === 'lmstudio'" x-cloak>Setting up LM Studio (free)</p>
                                    <ol class="mt-2 list-decimal space-y-1.5 pl-5" x-show="local.kind === 'lmstudio'" x-cloak>
                                        <li>Install it from <a href="https://lmstudio.ai" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">lmstudio.ai</a>, and download a model such as Qwen 2.5 7B Instruct.</li>
                                        <li>In its Developer tab, start the server and turn on <strong>Enable CORS</strong>. Load the model.</li>
                                        <li>Press <strong>Test the connection</strong>. If your browser asks to let this site reach apps on your device, allow it.</li>
                                    </ol>
                                    <p class="mt-3 text-xs text-ink-500">What you choose here is kept in this browser. The words of your videos go only to the app on your computer; pictures are not used. A bigger model writes better clips and captions, a smaller one answers faster.</p>
                                </div>
                            </div>

                            <x-ui.button type="submit" icon="check">Save</x-ui.button>
                        </form>
                    @endif
                </x-ui.card>
            </section>
            <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-localai.js') }}"></script>

            {{-- Recordings: saved to Google Drive or Dropbox too --}}
            <section id="recordings" x-show="tab === 'recordings'" x-cloak class="scroll-mt-24">
                <div class="mb-4">
                    <h2 class="text-lg font-bold text-ink-900">Save recordings to Google Drive or Dropbox</h2>
                    <p class="mt-1 text-sm text-ink-600">Every recording is saved on your computer. Connect your Google Drive or Dropbox and a copy goes there too.</p>
                </div>
                @include('app.partials.cloud-save')
            </section>

            {{-- Delete account --}}
            <section id="delete" x-show="tab === 'delete'" x-cloak class="scroll-mt-24">
                <x-ui.card class="ring-red-200">
                    <h2 class="text-lg font-bold text-red-700">Delete account</h2>
                    <p class="mt-1 text-sm text-ink-600">This removes your meetings, recordings and files and signs you out. It can't be undone. Paid time left on your plan is not refunded.</p>
                    <form method="POST" action="{{ route('settings.destroy') }}" class="mt-6 max-w-md space-y-5">
                        @csrf @method('DELETE')
                        @unless ($user->password_unset)
                            <x-ui.input name="password" type="password" id="delete-password" label="Your password" bag="delete" required autocomplete="current-password" />
                        @endunless
                        <x-ui.input name="confirm" label="Type DELETE to confirm" bag="delete" required autocomplete="off" />
                        <x-ui.button type="submit" variant="danger" icon="trash-2">Delete my account</x-ui.button>
                    </form>
                </x-ui.card>
            </section>
        </div>
    </div>
</x-layouts.app>
