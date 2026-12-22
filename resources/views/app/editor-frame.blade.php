{{--
    An editor in the app's page (Concerns\EditorFrame): the side menu and the top bar stay where they are on
    every other page, and the editor (decks/edit, recordings/edit: full-window pages of their own) fills the
    rest, in a frame at the same address plus ?frame=1.

    This page keeps the two in step: the tab shows the editor's title, a link in the editor opens in the whole
    window, a page in the frame that isn't the editor (signed out, say) takes the whole window, presenting a
    deck covers the whole window (the deck editor says so), and a file dropped beside the editor isn't opened
    by the browser, which would leave the editor.
--}}
<x-layouts.app :title="$title" fill>
    <iframe src="{{ $src }}" title="{{ $title }}" data-editor-frame
        allow="fullscreen; clipboard-read; clipboard-write; autoplay; camera; microphone; display-capture"
        class="block min-h-0 w-full flex-1 border-0 bg-[#0c0d1c] data-[whole]:fixed data-[whole]:inset-0 data-[whole]:z-[60] data-[whole]:h-dvh"></iframe>

    <x-slot:scripts>
        <script>
            (() => {
                const frame = document.querySelector('[data-editor-frame]');
                const origin = location.origin;
                // ?present=1 started presenting in the frame: a reload of this page shouldn't again
                const own = new URL(location.href);
                if (own.searchParams.has('present')) {
                    own.searchParams.delete('present');
                    history.replaceState(history.state, '', own.pathname + own.search + own.hash);
                }

                const files = (e) => Array.from((e.dataTransfer && e.dataTransfer.types) || []).includes('Files');
                addEventListener('dragover', (e) => { if (files(e)) { e.preventDefault(); e.dataTransfer.dropEffect = 'none'; } });
                addEventListener('drop', (e) => { if (files(e)) e.preventDefault(); });

                addEventListener('message', (e) => {
                    if (e.origin !== origin || e.source !== frame.contentWindow || !e.data || e.data.meetlyEditor !== 'presenting') return;
                    frame.toggleAttribute('data-whole', !!e.data.on);
                });

                const seen = new WeakSet();
                const ready = () => {
                    let win, doc;
                    try {
                        win = frame.contentWindow;
                        doc = win.document;
                        if (win.location.origin !== origin || seen.has(doc)) return;
                    } catch (e) {
                        return;
                    }
                    seen.add(doc);
                    const at = new URL(win.location.href);
                    if (at.searchParams.get('frame') !== '1') {
                        location.replace(at.href);
                        return;
                    }
                    frame.removeAttribute('data-whole');
                    const title = () => { if (doc.title) document.title = doc.title; };
                    title();
                    new MutationObserver(title).observe(doc.head, { childList: true, characterData: true, subtree: true });
                    doc.addEventListener('click', (e) => {
                        const link = e.target.closest && e.target.closest('a[href]');
                        if (!link || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
                        if ((link.target && link.target !== '_self') || link.hasAttribute('download')) return;
                        const to = new URL(link.href, win.location.href);
                        if (to.origin !== origin || to.searchParams.get('frame') === '1') return;
                        e.preventDefault();
                        location.assign(to.href);
                    });
                    if (!document.activeElement || document.activeElement === document.body) win.focus();
                };
                frame.addEventListener('load', ready);
                try {
                    if (frame.contentDocument && frame.contentDocument.readyState === 'complete' && frame.contentWindow.location.href !== 'about:blank') ready();
                } catch (e) {}
            })();
        </script>
    </x-slot:scripts>
</x-layouts.app>
