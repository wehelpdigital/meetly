/*
 * Meetly choices: every dropdown (<select>) opens a window of its choices instead of the browser's own list,
 * which looks different, and often poor, on each phone and computer. Loaded on every page (partials/head,
 * the meeting room, the editors, the comments window); it listens on the page, so selects made later count too.
 *
 * The <select> stays where it is and in its form, showing the choice as before. Picking in the window sets it
 * and sends 'input' and 'change', as the browser's list would. A list box (multiple, or size above 1) is not a
 * dropdown and is left alone, and so is a select inside [data-native-select].
 *
 * The window: the field's label as its title, a search box when there are more than 8 choices, groups
 * (<optgroup>) with headings, choices that can't be picked greyed out, the current one ticked. Arrow keys move,
 * Enter picks, Esc or a click beside it closes. Dark pages (the meeting room, the editors) get a dark window,
 * and a phone gets it as a sheet from the bottom of the screen. Events inside the window never reach the
 * page, so an editor's shortcuts or a menu's "click outside" don't react to them.
 *
 *   window.MeetlyChoices.open(select)   opens it from code
 */
(() => {
    if (window.MeetlyChoices) return;

    const SEARCH_FROM = 9;
    const SHIELDED = ['pointerdown', 'pointerup', 'mousedown', 'mouseup', 'click', 'dblclick', 'contextmenu', 'keydown', 'keyup', 'keypress', 'input', 'change', 'focusin', 'focusout', 'touchstart', 'touchend'];
    let dlg = null, card, title, find, findInput, list, none;
    let current = null; // { sel, touch }
    let downOn = null, downInDlg = null, tap = null, lastTouch = { el: null, at: 0 };

    const isDropdown = (el) => el instanceof HTMLSelectElement && !el.multiple && el.size <= 1 && !el.disabled && !el.closest('[data-native-select]');
    const clean = (s) => String(s || '').replace(/\s+/g, ' ').trim();
    const fold = (s) => clean(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

    function labelOf(sel) {
        if (sel.getAttribute('aria-label')) return clean(sel.getAttribute('aria-label'));
        const by = sel.getAttribute('aria-labelledby');
        if (by) {
            const text = clean(by.split(/\s+/).map((id) => (document.getElementById(id) || {}).textContent || '').join(' '));
            if (text) return text;
        }
        for (const label of Array.from(sel.labels || [])) {
            const copy = label.cloneNode(true);
            copy.querySelectorAll('select, option, input, textarea, button, [hidden], .sr-only').forEach((n) => n.remove());
            if (clean(copy.textContent)) return clean(copy.textContent);
        }
        if (sel.title) return clean(sel.title);
        const before = sel.previousElementSibling;
        if (before && !before.matches('select, input, textarea, button') && clean(before.textContent) && clean(before.textContent).length <= 60) return clean(before.textContent);
        return 'Choose one';
    }

    function isDark(sel) {
        const css = getComputedStyle(sel);
        if (/\bdark\b/.test(css.colorScheme) && !/\blight\b/.test(css.colorScheme)) return true;
        const rgb = (css.color.match(/[\d.]+/g) || []).map(Number);
        return rgb.length >= 3 && (0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2]) / 255 > 0.6;
    }

    const STYLE = `
.mc-dlg{position:fixed;inset:0;width:100%;height:100%;max-width:none;max-height:none;margin:0;padding:16px;border:0;background:transparent;color:#1c1d16;
 font:500 15px/1.4 'Outfit','Plus Jakarta Sans',system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;-webkit-font-smoothing:antialiased;color-scheme:light;overflow:hidden;box-sizing:border-box}
.mc-dlg[open]{display:flex;align-items:center;justify-content:center}
.mc-dlg::backdrop{background:rgba(18,19,14,.55)}
.mc-dlg *,.mc-dlg *::before,.mc-dlg *::after{box-sizing:border-box}
.mc-dlg [hidden]{display:none!important}
.mc-card{display:flex;flex-direction:column;width:min(440px,100%);max-height:min(640px,calc(100dvh - 32px));margin:0;padding:0;border-radius:20px;background:#fff;
 box-shadow:0 0 0 1px rgba(28,29,22,.06),0 30px 70px -20px rgba(28,29,22,.45);overflow:hidden;animation:mc-in .16s ease-out}
.mc-head{display:flex;align-items:flex-start;gap:12px;margin:0;padding:18px 14px 10px 20px}
.mc-title{flex:1;min-width:0;margin:0;padding:3px 0 0;font:inherit;font-size:16px;font-weight:800;line-height:1.35;letter-spacing:-.01em;color:inherit;overflow-wrap:anywhere}
.mc-x{display:grid;place-items:center;flex:none;width:34px;height:34px;margin:0;padding:0;border:0;border-radius:10px;background:transparent;color:#6f6c5a;cursor:pointer}
.mc-x:hover{background:#f8f8f2;color:#1c1d16}
.mc-x svg{width:18px;height:18px;display:block}
.mc-find{position:relative;margin:0;padding:0 14px 8px}
.mc-find svg{position:absolute;left:27px;top:12px;width:17px;height:17px;color:#97947f;pointer-events:none;display:block}
.mc-find input{display:block;width:100%;height:42px;margin:0;padding:0 12px 0 38px;border:1px solid #dfdecf;border-radius:12px;background:#fff;color:inherit;font:inherit;font-size:16px;outline:none;box-shadow:none;-webkit-appearance:none;appearance:none}
.mc-find input:focus{border-color:#2f9e44;box-shadow:0 0 0 3px rgba(47,158,68,.2)}
.mc-list{flex:1;min-height:0;margin:0;padding:2px 8px 10px;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch}
.mc-group{margin:0;padding:12px 12px 4px;font-size:11.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#97947f}
.mc-opt{display:flex;align-items:center;gap:12px;width:100%;min-height:46px;margin:0;padding:10px 12px;border:0;border-radius:12px;background:transparent;color:inherit;
 font:inherit;font-weight:600;text-align:left;text-transform:none;letter-spacing:normal;cursor:pointer;box-shadow:none;outline:none}
.mc-opt:hover:not(:disabled),.mc-opt:focus-visible{background:#f8f8f2}
.mc-opt:focus-visible{box-shadow:inset 0 0 0 2px #2f9e44}
.mc-opt[aria-selected=true]{background:#eefaf0;color:#1f7032}
.mc-opt:disabled{opacity:.42;cursor:default}
.mc-opt span{flex:1;min-width:0;overflow-wrap:anywhere}
.mc-opt svg{flex:none;width:18px;height:18px;display:block;color:#278a3b;visibility:hidden}
.mc-opt[aria-selected=true] svg{visibility:visible}
.mc-none{margin:0;padding:22px 12px;text-align:center;color:#6f6c5a;font-size:14px}
.mc-dlg.is-dark{color:#eeede2;color-scheme:dark}
.mc-dlg.is-dark::backdrop{background:rgba(5,5,3,.65)}
.mc-dlg.is-dark .mc-card{background:#1a1b14;box-shadow:0 0 0 1px #34352a,0 30px 80px -20px rgba(0,0,0,.8)}
.mc-dlg.is-dark .mc-x{color:#b5b29d}
.mc-dlg.is-dark .mc-x:hover{background:#25261c;color:#fff}
.mc-dlg.is-dark .mc-find input{background:#15160f;border-color:#3e3f33}
.mc-dlg.is-dark .mc-find input:focus{border-color:#ffe066}
.mc-dlg.is-dark .mc-opt:hover:not(:disabled),.mc-dlg.is-dark .mc-opt:focus-visible{background:#25261c}
.mc-dlg.is-dark .mc-opt[aria-selected=true]{background:rgba(255,212,59,.2);color:#ffe066}
.mc-dlg.is-dark .mc-opt svg{color:#ffd43b}
.mc-dlg.is-dark .mc-group,.mc-dlg.is-dark .mc-none{color:#8a8772}
@media (max-width:640px){
 .mc-dlg{padding:0}
 .mc-dlg[open]{align-items:flex-end}
 .mc-card{width:100%;max-height:85dvh;border-radius:22px 22px 0 0;padding-bottom:env(safe-area-inset-bottom);animation-name:mc-up}
 .mc-head::before{content:'';position:absolute;left:50%;top:7px;width:40px;height:4px;margin-left:-20px;border-radius:4px;background:currentColor;opacity:.18}
 .mc-head{position:relative;padding-top:22px}
}
@keyframes mc-in{from{opacity:0;transform:translateY(6px) scale(.98)}}
@keyframes mc-up{from{transform:translateY(40%)}}
@media (prefers-reduced-motion:reduce){.mc-card{animation:none}}`;

    const svg = (d) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + d + '</svg>';
    const TICK = svg('<path d="M20 6 9 17l-5-5"/>');

    function build() {
        const style = document.createElement('style');
        style.textContent = STYLE;
        document.head.appendChild(style);
        dlg = document.createElement('dialog');
        dlg.className = 'mc-dlg';
        dlg.setAttribute('aria-labelledby', 'mcTitle');
        dlg.innerHTML = '<div class="mc-card"><div class="mc-head"><h2 class="mc-title" id="mcTitle"></h2>'
            + '<button type="button" class="mc-x" aria-label="Close">' + svg('<path d="M18 6 6 18M6 6l12 12"/>') + '</button></div>'
            + '<div class="mc-find">' + svg('<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>') + '<input type="search" placeholder="Search" aria-label="Search the choices" autocomplete="off" enterkeyhint="go"></div>'
            + '<div class="mc-list" role="listbox"></div><p class="mc-none" hidden>Nothing matches.</p></div>';
        card = dlg.querySelector('.mc-card');
        title = dlg.querySelector('.mc-title');
        find = dlg.querySelector('.mc-find');
        findInput = find.querySelector('input');
        list = dlg.querySelector('.mc-list');
        none = dlg.querySelector('.mc-none');
        list.setAttribute('aria-labelledby', 'mcTitle');
        dlg.addEventListener('cancel', (e) => { e.preventDefault(); close(); });
        document.body.appendChild(dlg);
    }

    function open(sel, how) {
        if (!isDropdown(sel)) return;
        if (!dlg || !dlg.isConnected) build();
        if (dlg.open) close();
        const touch = how === 'touch';
        current = { sel, touch };
        dlg.classList.toggle('is-dark', isDark(sel));
        title.textContent = labelOf(sel);
        list.textContent = '';
        let count = 0;
        const add = (opt, groupOff) => {
            if (opt.hidden) return;
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'mc-opt';
            b.setAttribute('role', 'option');
            b.setAttribute('aria-selected', opt.selected ? 'true' : 'false');
            b.disabled = opt.disabled || groupOff;
            b.innerHTML = '<span></span>' + TICK;
            b.firstChild.textContent = clean(opt.label || opt.textContent) || '—';
            if (opt.style.fontFamily) b.firstChild.style.fontFamily = opt.style.fontFamily;
            b._opt = opt;
            b._words = fold(opt.label || opt.textContent);
            list.appendChild(b);
            count++;
        };
        for (const node of Array.from(sel.children)) {
            if (node.tagName === 'OPTGROUP') {
                if (node.hidden) continue;
                const head = document.createElement('p');
                head.className = 'mc-group';
                head.textContent = clean(node.label);
                list.appendChild(head);
                Array.from(node.children).forEach((opt) => opt.tagName === 'OPTION' && add(opt, node.disabled));
            } else if (node.tagName === 'OPTION') {
                add(node, false);
            }
        }
        const searching = count >= SEARCH_FROM;
        find.hidden = !searching;
        findInput.value = '';
        none.hidden = true;
        if (!touch && document.activeElement !== sel) sel.focus({ preventScroll: true });
        dlg.showModal();
        const chosen = list.querySelector('.mc-opt[aria-selected=true]') || list.querySelector('.mc-opt:not(:disabled)');
        if (chosen) chosen.scrollIntoView({ block: 'center' });
        if (searching && !touch) findInput.focus();
        else if (chosen) chosen.focus({ preventScroll: true });
    }

    function close() {
        if (!dlg || !dlg.open) return;
        const was = current;
        current = null;
        dlg.close();
        if (was && !was.touch && was.sel.isConnected) was.sel.focus({ preventScroll: true });
        else if (was && was.touch && document.activeElement === was.sel) was.sel.blur();
    }

    function pick(button) {
        const sel = current && current.sel;
        const opt = button._opt;
        close();
        if (!sel || !opt || opt.selected) return;
        opt.selected = true;
        sel.dispatchEvent(new Event('input', { bubbles: true }));
        sel.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function filter() {
        const words = fold(findInput.value);
        let shown = 0;
        let head = null, headShown = false;
        const settle = () => { if (head) head.hidden = !headShown; };
        for (const el of Array.from(list.children)) {
            if (el.classList.contains('mc-group')) {
                settle();
                head = el;
                headShown = false;
                continue;
            }
            const hit = !words || el._words.includes(words);
            el.hidden = !hit;
            if (hit) {
                shown++;
                headShown = true;
            }
        }
        settle();
        none.hidden = shown > 0;
    }

    const options = () => Array.from(list.querySelectorAll('.mc-opt')).filter((b) => !b.hidden && !b.disabled);

    function move(by, edge) {
        const all = options();
        if (!all.length) return;
        // from the search box, the steps start at the current choice (when it is in the list)
        let at = all.indexOf(document.activeElement);
        if (at < 0) at = all.findIndex((b) => b.getAttribute('aria-selected') === 'true');
        let next;
        if (edge) next = by < 0 ? all[0] : all[all.length - 1];
        else next = at < 0 ? all[by > 0 ? 0 : all.length - 1] : all[Math.max(0, Math.min(all.length - 1, at + by))];
        next.focus();
        next.scrollIntoView({ block: 'nearest' });
    }

    /** Everything that happens inside the window: handled here, and kept from the page. */
    function inside(e) {
        const t = e.target;
        if (e.type === 'pointerdown' || e.type === 'mousedown') downInDlg = t;
        if (e.type === 'click') {
            const b = t.closest('.mc-opt');
            if (b && !b.disabled) pick(b);
            else if (t.closest('.mc-x')) close();
            else if (t === dlg && downInDlg === dlg) close();
        } else if (e.type === 'input' && t === findInput) {
            filter();
        } else if (e.type === 'keydown') {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                move(e.key === 'ArrowDown' ? 1 : -1);
            } else if ((e.key === 'Home' || e.key === 'End') && t !== findInput) {
                e.preventDefault();
                move(e.key === 'Home' ? -1 : 1, true);
            } else if (e.key === 'Enter' && t === findInput) {
                e.preventDefault();
                const first = options()[0];
                if (first) pick(first);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                close();
            } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && t !== findInput) {
                if (!find.hidden) {
                    findInput.focus();
                } else if (e.key !== ' ') {
                    const k = fold(e.key);
                    const all = options();
                    const from = all.indexOf(document.activeElement);
                    const next = all.slice(from + 1).concat(all.slice(0, from + 1)).find((b) => b._words.startsWith(k));
                    if (next) {
                        e.preventDefault();
                        next.focus();
                        next.scrollIntoView({ block: 'nearest' });
                    }
                }
            }
        }
    }

    SHIELDED.forEach((type) => window.addEventListener(type, (e) => {
        if (!dlg || !dlg.open || !(e.target instanceof Node) || !dlg.contains(e.target)) return;
        e.stopPropagation();
        inside(e);
    }, { capture: true, passive: type.startsWith('touch') }));

    // ---- opening, in place of the browser's list ----
    document.addEventListener('mousedown', (e) => {
        downOn = null;
        if (e.button !== 0 || !isDropdown(e.target)) return;
        e.preventDefault();
        downOn = e.target;
    }, true);
    document.addEventListener('click', (e) => {
        const sel = e.target;
        if (!isDropdown(sel)) return;
        e.preventDefault();
        if (downOn === sel) open(sel, 'mouse');
        downOn = null;
    }, true);
    document.addEventListener('keydown', (e) => {
        const sel = e.target;
        if (!isDropdown(sel) || e.ctrlKey || e.metaKey) return;
        if ([' ', 'Enter', 'ArrowDown', 'ArrowUp', 'F4'].includes(e.key)) {
            e.preventDefault();
            open(sel, 'key');
        }
    }, true);
    // a tap: the phone's own list never opens (it would on the touch's end)
    document.addEventListener('touchstart', (e) => {
        const sel = e.target;
        tap = isDropdown(sel) && e.touches.length === 1 ? { sel, x: e.touches[0].clientX, y: e.touches[0].clientY, at: Date.now() } : null;
        if (tap) lastTouch = { el: sel, at: Date.now() };
    }, { capture: true, passive: true });
    document.addEventListener('touchend', (e) => {
        const was = tap;
        tap = null;
        if (!was || e.target !== was.sel || !e.changedTouches.length) return;
        const p = e.changedTouches[0];
        if (Math.abs(p.clientX - was.x) > 10 || Math.abs(p.clientY - was.y) > 10 || Date.now() - was.at > 900) return;
        e.preventDefault();
        open(was.sel, 'touch');
    }, { capture: true, passive: false });
    // a browser that still gives the select the focus from a tap: its list is closed and ours opens
    document.addEventListener('focusin', (e) => {
        const sel = e.target;
        if (!isDropdown(sel) || lastTouch.el !== sel || Date.now() - lastTouch.at > 1000 || (dlg && dlg.open)) return;
        sel.blur();
        open(sel, 'touch');
    }, true);

    window.MeetlyChoices = { open: (sel) => open(sel, 'key'), close };
})();
