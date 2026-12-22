{{-- One e-mail's editor on a meeting's page (inside meetEmails): subject, a message box with a small toolbar (bold,
     italic, link, button, heading, list), the merge fields to click in, Preview and "Send me a test". All JavaScript
     expressions: $state (the {subject, body} being edited), $names (the inputs' name prefix), $minutes (a reminder's
     minutes, or null), $uid (a unique id prefix); $kind is the e-mail (MeetEmails::KINDS). --}}
@php
    use App\Services\Meet\MeetEmails;
@endphp
<div data-editor class="space-y-4">
    <div>
        <label class="field-label" :for="{{ $uid }} + '-subject'">Subject</label>
        <input class="field" maxlength="{{ MeetEmails::MAX_SUBJECT }}" :id="{{ $uid }} + '-subject'" :name="{{ $names }} + '[subject]'" x-model="{{ $state }}.subject" x-on:focus="focused = $el">
    </div>
    <div>
        <label class="field-label" :for="{{ $uid }} + '-body'">Message</label>
        <div class="overflow-hidden rounded-xl bg-white ring-1 ring-ink-200 focus-within:ring-2 focus-within:ring-brand-500">
            <div class="flex flex-wrap items-center gap-0.5 border-b border-ink-100 bg-ink-50 px-1.5 py-1" role="toolbar" aria-label="Formatting">
                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="wrap($el, '**', '**', 'bold words')" title="Bold" aria-label="Bold"><x-lucide-bold class="size-3.5" /></button>
                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="wrap($el, '_', '_', 'slanted words')" title="Italic" aria-label="Italic"><x-lucide-italic class="size-3.5" /></button>
                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="link($el)" title="Link" aria-label="Link"><x-lucide-link class="size-3.5" /></button>
                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="lines($el, '# ', 'Big heading')" title="Heading" aria-label="Heading"><x-lucide-heading class="size-3.5" /></button>
                <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="lines($el, '- ', 'A point')" title="List" aria-label="List"><x-lucide-list class="size-3.5" /></button>
                <button type="button" class="btn btn-ghost btn-sm gap-1 px-2" x-on:click="button($el)" title="A big button with a link"><x-lucide-mouse-pointer-click class="size-3.5" /> Button</button>
                <details class="relative ml-auto">
                    <summary class="btn btn-ghost btn-sm cursor-pointer list-none px-2 text-ink-600" title="How it works"><x-lucide-circle-help class="size-3.5" /><span class="sr-only">How formatting works</span></summary>
                    <div class="absolute right-0 z-10 mt-1 w-72 rounded-xl bg-white p-3 text-xs text-ink-700 shadow-lift ring-1 ring-ink-100">
                        <p><code>**bold**</code> · <code>_italic_</code> · <code>[words](https://…)</code> a link</p>
                        <p class="mt-1"><code>[[Join now]]({join_link})</code> on its own line: a big button</p>
                        <p class="mt-1"><code># Heading</code> · <code>- a list item</code> · a blank line starts a new paragraph</p>
                    </div>
                </details>
            </div>
            <textarea data-body rows="12" maxlength="{{ MeetEmails::MAX_BODY }}" class="block w-full resize-y border-0 px-3 py-2.5 text-sm leading-relaxed text-ink-900 focus:ring-0"
                :id="{{ $uid }} + '-body'" :name="{{ $names }} + '[body]'" x-model="{{ $state }}.body" x-on:focus="focused = $el"></textarea>
        </div>
        <p class="mt-3 text-xs font-semibold text-ink-600">Click to add a detail (each person gets their own):</p>
        <div class="mt-1.5 flex flex-wrap gap-1.5">
            @foreach ($mergeFields as $token => $label)
                <button type="button" class="rounded-full bg-brand-50 px-2.5 py-1 text-xs font-semibold text-brand-700 ring-1 ring-brand-100 hover:bg-brand-100" x-on:click="insertField($el, '{{ $token }}')" title="Adds {{ '{' . $token . '}' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" class="btn btn-light btn-sm" x-on:click="preview('{{ $kind }}', {{ $state }}, {{ $minutes }})" :disabled="busy"><x-lucide-eye class="size-3.5" /> Preview</button>
        <button type="button" class="btn btn-light btn-sm" x-on:click="test('{{ $kind }}', {{ $state }}, {{ $minutes }})" :disabled="busy"><x-lucide-send class="size-3.5" /> Send me a test</button>
        <button type="button" class="btn btn-ghost btn-sm ml-auto" x-show="custom({{ $state }}, '{{ $kind }}')" x-on:click="reset({{ $state }}, '{{ $kind }}')"><x-lucide-rotate-ccw class="size-3.5" /> Use the standard e-mail</button>
    </div>
</div>
