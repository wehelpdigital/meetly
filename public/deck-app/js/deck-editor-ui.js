/*
 * Meetly deck editor: the page (#dk). Its top bar (name, undo, saving, zoom,
 * Present), the slides on the left, the bar of things to add, the slide being
 * changed in the middle (a canvas drawn by deck-render.js, with the selection,
 * its handles and the lining-up guides over it), the Edit / Slide / Layers tabs
 * on the right (deck-editor-panels.js), the speaker notes under the slide, and
 * presenting (full screen, arrow keys, notes and the next slide for the
 * presenter). On a phone (or a tablet held upright) the slides are a strip
 * along the top, the tabs sit under the slide and open by a tap (the notes are
 * a tab there), and two fingers zoom the slide.
 */
(function () {
    'use strict';

    const D = window.MeetlyDeck, L = D.library, E = window.DeckEditor;
    const { h, ic, tool, btn } = E.dom;
    const C = E.dom.controls;
    const P = E.panels;
    const R = Math.round;
    const clamp = D.clamp;
    const W = E.deck.w, H = E.deck.h;
    const clock = () => performance.now() / 1000;
    const typing = (t) => t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);

    const root = document.getElementById('dk');
    root.textContent = '';

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    const nameInput = h('input.dk-name', {
        value: E.deck.name, maxlength: 120, 'aria-label': 'The deck’s name', spellcheck: 'false',
        on: {
            change: async () => { nameInput.value = await E.rename(nameInput.value); },
            keydown: (e) => { if (e.key === 'Enter') nameInput.blur(); },
        },
    });
    const undoBtn = tool('undo-2', '', () => E.undo(), 'Undo (Ctrl+Z)');
    const redoBtn = tool('redo-2', '', () => E.redo(), 'Redo (Ctrl+Y)');
    const status = h('span.dk-status', { role: 'status', 'aria-live': 'polite' });
    // a phone's narrow bar keeps the name, undo, redo, the save state and Present (deck-editor.css .dk-hide-xs)
    const hideXs = (el) => (el.classList.add('dk-hide-xs'), el);
    const zoomOut = hideXs(tool('zoom-out', '', () => zoomBy(1 / 1.25), 'Smaller'));
    const zoomIn = hideXs(tool('zoom-in', '', () => zoomBy(1.25), 'Bigger'));
    const zoomLabel = h('button.dk-zoom.dk-hide-xs', { type: 'button', title: 'Fit the slide in the window', on: { click: () => { view.z = 1; view.px = view.py = 0; layout(); } } }, '100%');
    const sizeLabel = (() => {
        const known = { '1920x1080': 'Desktop', '1080x1920': 'Mobile', '1080x1080': 'Square', '1080x1350': 'Portrait', '1440x1080': 'Classic' }[W + 'x' + H];
        return h('span.dk-size', { title: W + ' × ' + H + ' pixels' }, ic(H > W ? 'smartphone' : 'monitor'), (known || 'Custom') + ' · ' + W + ' × ' + H);
    })();
    const top = h('header.dk-top', null,
        h('a.dk-back', { href: E.cfg.routes.back, title: 'Back to your decks' }, ic('arrow-left'), h('span', { text: 'Decks' })),
        nameInput, h('span.dk-sep'), undoBtn, redoBtn, status, h('span.sp'),
        sizeLabel, h('span.dk-sep.dk-hide-xs'), zoomOut, zoomLabel, zoomIn, h('span.dk-sep.dk-hide-xs'),
        hideXs(tool('circle-help', '', () => P.help(), 'Keyboard shortcuts (?)')),
        btn('play', 'Play this slide', () => preview(), 'dk-hide-sm', 'See this slide come in, with its animations'),
        btn('presentation', 'Present', () => present(E.cur), 'is-main', 'Show it full screen (F5)'));

    // ---------- the slides on the left ----------
    const slideList = h('ol.dk-list' + (H > W ? '.is-tall' : ''), { 'aria-label': 'Slides' });
    const slideCount = h('span.dk-count');
    const left = h('aside.dk-slides', null,
        h('div.dk-slideshead', null, h('b', { text: 'Slides' }), slideCount, h('span.sp'), tool('plus', '', (e) => newSlideMenu(e.currentTarget), 'Add a slide (Ctrl+M)')),
        slideList,
        h('div.dk-slidesfoot', null, btn('plus', 'New slide', (e) => newSlideMenu(e.currentTarget), 'is-wide is-main')));

    // ---------- the things to add ----------
    const fileInput = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp,image/gif', multiple: true, hidden: true });
    document.body.append(fileInput);
    const tools = h('div.dk-tools', { role: 'toolbar', 'aria-label': 'Add to the slide' },
        tool('type', 'Text', (e) => textMenu(e.currentTarget), 'Add words'),
        tool('image', 'Picture', (e) => pictureMenu(e.currentTarget), 'Add a picture from your computer'),
        tool('image-play', 'GIF', () => pickFiles({ gif: true }), 'Add a moving GIF from your computer'),
        tool('shapes', 'Shape', (e) => P.shapes(e.currentTarget, addShape), 'Add a shape'),
        tool('minus', 'Line', (e) => lineMenu(e.currentTarget), 'Add a line or an arrow'),
        tool('smile', 'Emoji', (e) => emojiPick(e.currentTarget), 'Add an emoji'),
        tool('star', 'Icon', () => P.icons(addIcon), 'Add an icon'),
        tool('table', 'Table', () => addTable(), 'Add a table'),
        tool('chart-column', 'Chart', () => addChart(), 'Add a chart'),
        h('span.dk-sep'),
        tool('layout-template', 'Ready-made', () => P.library('layouts'), '400 ready-made slides'),
        tool('paintbrush', 'Background', () => setTab('slide', true), 'The slide’s background and transition'),
        h('span.sp'),
        (() => {
            const b = tool('magnet', '', () => { snapOn = !snapOn; b.classList.toggle('is-on', snapOn); b.setAttribute('aria-pressed', String(snapOn)); }, 'Line things up as you move them');
            b.classList.add('is-on');
            b.setAttribute('aria-pressed', 'true');
            return b;
        })());

    // ---------- the slide ----------
    const canvas = h('canvas.dk-canvas', { 'aria-label': 'The slide' });
    const ov = h('div.dk-ov');
    const stage = h('div.dk-stage', { tabIndex: 0, 'aria-label': 'The slide: click something to select it' }, canvas, ov);
    const notes = h('textarea.dk-notes', {
        rows: 2, placeholder: 'Notes for this slide. Only you see them while you present.', 'aria-label': 'Speaker notes',
        on: { input: () => E.edit((d, s) => { if (notes.value) s.notes = notes.value.slice(0, 5000); else delete s.notes; }, 'notes:' + E.slide().id) },
    });
    const notesBar = h('div.dk-notesbar', null, ic('notebook-pen'), notes);
    const center = h('main.dk-center', null, tools, stage, notesBar);

    // ---------- the tabs on the right (on a phone or an upright tablet: under the slide, opened by a tap) ----------
    const tabBtns = {};
    const tabBodies = { edit: h('div.dk-tab'), slide: h('div.dk-tab'), layers: h('div.dk-tab'), notes: h('div.dk-tab') };
    let tab = 'edit', panelOpen = false;
    const tabList = h('div.dk-tablist', { role: 'tablist' }, [['edit', 'Edit', 'paintbrush'], ['slide', 'Slide', 'presentation'], ['layers', 'Layers', 'layers'], ['notes', 'Notes', 'notebook-pen']].map(([k, label, icon]) => {
        tabBtns[k] = h('button' + (k === 'notes' ? '.dk-tabnotes' : ''), {
            type: 'button', role: 'tab',
            on: { click: () => { if (panelOpen && tab === k) openPanel(false); else setTab(k, true); } },
        }, ic(icon), h('span', { text: label }));
        return tabBtns[k];
    }));
    const tabBar = h('div.dk-tabs', null, tabList,
        h('button.dk-tabsclose', { type: 'button', title: 'Close, to give the slide the room', 'aria-label': 'Close the panel', on: { click: () => openPanel(false) } }, ic('chevron-down')));
    const side = h('aside.dk-side', null, tabBar, tabBodies.edit, tabBodies.slide, tabBodies.layers, tabBodies.notes);

    const banner = h('div.dk-banner', { hidden: true, role: 'alert' });
    const toasts = h('div.dk-toasts', { 'aria-live': 'polite' });
    root.append(top, banner, h('div.dk-main', null, left, center, side), toasts);

    // a phone or an upright tablet (the same test as deck-editor.css): the speaker notes get a tab of their own, so the slide keeps the room
    const stacked = matchMedia('(max-width: 760px), (max-width: 1100px) and (orientation: portrait)');
    // a touch screen has no hovering: a tap on the slide already picked opens its menu (copy, move, delete)
    const noHover = matchMedia('(hover: none)');
    function placeNotes() {
        if (stacked.matches) tabBodies.notes.append(notesBar);
        else {
            center.append(notesBar);
            if (tab === 'notes') setTab('edit');
        }
    }
    stacked.addEventListener('change', placeNotes);

    /** Under the slide the tabs' panel opens over 40% of the editor and closes again; beside it, it always shows. */
    function openPanel(on) {
        panelOpen = !!on;
        root.classList.toggle('is-panel', panelOpen);
        side.querySelector('.dk-tabsclose').hidden = !panelOpen;
    }
    function setTab(k, show) {
        if (k === 'notes' && !stacked.matches) k = 'edit';
        tab = k;
        Object.keys(tabBodies).forEach((x) => {
            tabBodies[x].hidden = x !== k;
            tabBtns[x].classList.toggle('is-on', x === k);
            tabBtns[x].setAttribute('aria-selected', String(x === k));
        });
        if (show) openPanel(true);
        renderTab();
    }
    function renderTab() {
        if (tab === 'edit') P.inspector(tabBodies.edit);
        else if (tab === 'slide') P.slide(tabBodies.slide);
        else if (tab === 'layers') P.layers(tabBodies.layers);
    }
    E.on('tab', (d) => setTab(d.tab, true));

    function toast(text, kind) {
        const t = h('div.dk-toast' + (kind ? '.is-' + kind : ''), null, ic(kind === 'warn' ? 'triangle-alert' : 'check'), h('span', { text }));
        toasts.append(t);
        setTimeout(() => t.classList.add('is-out'), 3600);
        setTimeout(() => t.remove(), 4000);
    }
    E.toast = toast;
    E.on('status', (d) => {
        if (d.warn) toast(d.warn, 'warn');
        if (d.ok) toast(d.ok);
        drawStatus();
    });

    function drawStatus() {
        const s = E.state;
        status.textContent = '';
        status.className = 'dk-status is-' + s;
        if (s === 'saved') status.append(ic('cloud-check'), h('span', { text: 'Saved' }));
        else if (s === 'saving') status.append(ic('loader-circle', 'spin'), h('span', { text: 'Saving…' }));
        else if (s === 'dirty') status.append(ic('loader-circle'), h('span', { text: 'Not saved yet' }));
        else status.append(ic('triangle-alert'), h('span', { text: s === 'conflict' ? 'Not saved' : E.message || 'Not saved' }));
        undoBtn.disabled = !E.canUndo();
        redoBtn.disabled = !E.canRedo();
        banner.hidden = s !== 'conflict';
        if (s === 'conflict') {
            banner.textContent = '';
            banner.append(ic('triangle-alert'), h('span', { text: E.message + ' ' }),
                btn('refresh-cw', 'Load the latest', () => { window.onbeforeunload = null; E.unsaved = () => false; location.reload(); }, 'is-small'),
                btn('check', 'Keep this window’s slides', () => E.keepMine(), 'is-small'));
        }
    }

    // ------------------------------------------------------------------
    // The slide list
    // ------------------------------------------------------------------

    const thumbs = []; // canvases, by slide
    const stale = new Set();
    let thumbTimer = 0;
    const TW = H > W ? R(120 * W / H) : 164, TH = H > W ? 120 : R(164 * H / W);

    function drawList() {
        slideList.textContent = '';
        thumbs.length = 0;
        slideCount.textContent = E.slides().length;
        E.slides().forEach((s, i) => {
            // its size on screen comes from the list's width (deck-editor.css .dk-thpic): it never spills over the list
            const c = h('canvas', { width: TW * 2, height: TH * 2 });
            thumbs.push(c);
            const li = h('li.dk-th' + (i === E.cur ? '.is-on' : ''), {
                draggable: 'true', 'aria-current': i === E.cur ? 'true' : null, title: 'Slide ' + (i + 1),
                on: {
                    click: (e) => {
                        if (e.target.closest('button')) return;
                        if (i === E.cur && noHover.matches) slideMenu(li, i);
                        else E.go(i);
                    },
                    // a touch screen's second tap opens the slide's menu (it has Present from here)
                    dblclick: (e) => { if (!e.target.closest('button') && !noHover.matches) present(i); },
                    dragstart: (e) => { e.dataTransfer.setData('text/x-deck-slide', String(i)); e.dataTransfer.effectAllowed = 'move'; },
                    dragover: (e) => { if (e.dataTransfer.types.indexOf('text/x-deck-slide') >= 0) { e.preventDefault(); li.classList.add('is-drop'); } },
                    dragleave: () => li.classList.remove('is-drop'),
                    drop: (e) => {
                        e.preventDefault();
                        li.classList.remove('is-drop');
                        const from = Number(e.dataTransfer.getData('text/x-deck-slide'));
                        if (Number.isFinite(from)) E.moveSlide(from, i);
                    },
                    contextmenu: (e) => { e.preventDefault(); E.go(i); slideMenu(li, i); },
                },
            },
            h('span.dk-thn', { text: i + 1 }),
            h('span.dk-thpic', null, c, s.tr && s.tr.t && s.tr.t !== 'none' ? h('span.dk-thtr', { title: 'Comes in: ' + D.TRANSITIONS[s.tr.t] }, ic('sparkles')) : null, s.notes ? h('span.dk-thnote', { title: 'Has notes' }, ic('notebook-pen')) : null),
            h('span.dk-thact', null,
                tool('copy-plus', '', () => E.dupSlide(i), 'Copy this slide'),
                tool('trash-2', '', () => { if (E.slides().length > 1 || confirm('Empty this slide?')) E.delSlide(i); }, 'Delete this slide')));
            slideList.append(li);
            stale.add(i);
        });
        // a phone's strip of slides has no room for the Slides heading and its New slide button: a tile at its end adds one
        slideList.append(h('li.dk-thadd', null, h('button', { type: 'button', title: 'Add a slide', 'aria-label': 'Add a slide', on: { click: (e) => newSlideMenu(e.currentTarget) } }, ic('plus'))));
        drawThumbs();
        const on = slideList.children[E.cur];
        if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest' });
    }
    function drawThumbs() {
        thumbTimer = 0;
        stale.forEach((i) => {
            if (thumbs[i]) D.thumb(E.deck, i, Math.max(TW, TH) * 1.0, thumbs[i]);
        });
        stale.clear();
    }
    function thumbSoon(i, ms) {
        if (i === undefined) E.slides().forEach((s, n) => stale.add(n));
        else stale.add(i);
        if (!thumbTimer) thumbTimer = setTimeout(drawThumbs, ms || 300);
    }
    function markCurrent() {
        [...slideList.children].forEach((li, i) => {
            li.classList.toggle('is-on', i === E.cur);
            if (i === E.cur) li.setAttribute('aria-current', 'true');
            else li.removeAttribute('aria-current');
        });
        const on = slideList.children[E.cur];
        if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest' });
    }

    function slideMenu(anchor, i) {
        const pop = P.popover(anchor, h('div.dk-menu', null,
            menuItem('copy-plus', 'Copy this slide', () => E.dupSlide(i)),
            menuItem('plus', 'New slide after it', () => E.addSlide(null, i + 1)),
            menuItem('layout-template', 'Change its layout', () => P.library('layouts', true)),
            menuItem('arrow-up', 'Move it up', () => E.moveSlide(i, i - 1)),
            menuItem('arrow-down', 'Move it down', () => E.moveSlide(i, i + 1)),
            menuItem('presentation', 'Present from here', () => present(i)),
            menuItem('trash-2', 'Delete it', () => E.delSlide(i), 'is-red')), 'Slide ' + (i + 1));
        function menuItem(icon, label, fn, cls) {
            return h('button' + (cls ? '.' + cls : ''), { type: 'button', on: { click: () => { pop.close(); fn(); } } }, ic(icon), h('span', { text: label }));
        }
    }
    function menu(anchor, items, title) {
        const pop = P.popover(anchor, h('div.dk-menu', null, items.map(([icon, label, fn, hint]) => h('button', { type: 'button', on: { click: () => { pop.close(); fn(); } } }, ic(icon), h('span', null, label, hint ? h('small', { text: hint }) : null)))), title);
        return pop;
    }
    function newSlideMenu(anchor) {
        menu(anchor, [
            ['file-plus', 'Empty slide', () => E.addSlide(), 'Same background'],
            ['copy-plus', 'Copy of this slide', () => E.dupSlide()],
            ['layout-template', 'A layout', () => P.library('layouts'), '200, in this slide’s colours'],
            ['sparkles', 'A template', () => P.library('templates'), '200, each with its own look'],
        ], 'Add a slide');
    }

    // ------------------------------------------------------------------
    // Adding things
    // ------------------------------------------------------------------

    const k = () => E.u();
    function addText(kind) {
        const ink = E.ink(), font = E.headFont();
        const S = {
            title: { tx: 'Add a title', fs: 110, fw: 800, f: font },
            head: { tx: 'Add a heading', fs: 72, fw: 700, f: font },
            body: { tx: 'Add some words', fs: 40, fw: 400, f: 'Inter' },
            small: { tx: 'A small note', fs: 28, fw: 500, f: 'Inter' },
            bullets: { tx: 'The first point\nA second point\nA third point', fs: 40, fw: 400, f: 'Inter', list: 'b', lh: 1.45 },
            numbers: { tx: 'First step\nSecond step\nThird step', fs: 40, fw: 400, f: 'Inter', list: 'n', lh: 1.45 },
            quote: { tx: '“A short quote that sticks.”', fs: 64, fw: 600, f: 'Playfair Display', it: 1, al: 'c' },
            label: { tx: 'NEW', fs: 34, fw: 800, f: font, bg: '#ff5c4d', c: '#ffffff', rad: 14, pad: 16, al: 'c', ls: 2 },
        }[kind];
        const fs = R(S.fs * k());
        const width = R(Math.min(W * 0.8, Math.max(fs * 8, W * (kind === 'label' ? 0.14 : 0.5))));
        const el = Object.assign({ t: 'text', c: ink, al: 'l', lh: kind === 'title' || kind === 'head' ? 1.1 : 1.3, w: width, h: fs * 1.3 }, S, { fs, pad: S.pad ? R(S.pad * k()) : undefined, rad: S.rad ? R(S.rad * k()) : undefined });
        if (el.pad === undefined) delete el.pad;
        if (el.rad === undefined) delete el.rad;
        const added = E.add(el);
        if (added) setTimeout(() => startText(added, true), 30);
    }
    function textMenu(anchor) {
        menu(anchor, [
            ['heading', 'Title', () => addText('title')], ['type', 'Heading', () => addText('head')], ['type', 'Words', () => addText('body')],
            ['type', 'Small words', () => addText('small')], ['list', 'List with dots', () => addText('bullets')], ['list-ordered', 'Numbered list', () => addText('numbers')],
            ['sticky-note', 'Quote', () => addText('quote')], ['sticker', 'Label', () => addText('label'), 'Words on a coloured box'],
        ], 'Add words');
    }
    function pictureMenu(anchor) {
        const items = [['upload', 'From your computer', () => pickFiles({}), 'JPG, PNG, WebP or GIF']];
        if (E.cfg.brand && E.cfg.brand.logo) items.push(['badge-check', 'Your logo', () => E.addPicture({ src: E.cfg.brand.logo, width: 600, height: 600 }), 'From Settings › Branding']);
        items.push(['square', 'A place for a picture', () => E.add({ t: 'img', w: R(W * 0.4), h: R(H * 0.4), fit: 'cover', rad: R(24 * k()) }), 'Fill it in later']);
        menu(anchor, items, 'Add a picture');
    }
    function addShape(key) {
        const s = R(Math.min(W, H) * 0.3);
        const wide = ['rect', 'round', 'pill', 'banner', 'ribbon', 'tag', 'chevron', 'arrowR', 'arrowL'].indexOf(key) >= 0;
        E.add({ t: 'shape', sh: key, c: L.styleOf(E.slide(), W, H).acc, w: wide ? R(s * 1.6) : s, h: s });
    }
    function lineMenu(anchor) {
        const ink = E.ink();
        const line = (o) => E.add(Object.assign({ t: 'line', c: ink, sw: R(8 * k()) || 2, w: R(W * 0.3), h: R(40 * k()) || 20 }, o));
        menu(anchor, [
            ['minus', 'Line', () => line({})], ['arrow-right', 'Arrow', () => line({ a2: 'arrow' })], ['arrow-right', 'Arrow, both ends', () => line({ a1: 'arrow', a2: 'arrow' })],
            ['arrow-right', 'Pointer', () => line({ a2: 'tri' })], ['minus', 'Dashed line', () => line({ dash: 'dash' })], ['ellipsis', 'Dotted line', () => line({ dash: 'dot', sw: R(10 * k()) })],
        ], 'Add a line');
    }
    function emojiPick(anchor) {
        if (!(window.Meet && Meet.emoji)) return toast('The emojis did not load. Reload the page.', 'warn');
        Meet.emoji.open(anchor, (ch) => {
            const s = R(Math.min(W, H) * 0.22);
            E.add({ t: 'emoji', ch, w: s, h: s });
        }, { keepOpen: false, title: 'Add an emoji' });
    }
    function addIcon(name, svg) {
        const s = R(Math.min(W, H) * 0.18);
        E.add({ t: 'icon', name, svg, c: L.styleOf(E.slide(), W, H).acc, sw: 2, w: s, h: s });
    }
    function addTable() {
        const ink = E.ink(), st = L.styleOf(E.slide(), W, H);
        E.add({
            t: 'table', w: R(Math.min(W * 0.86, 1300 * k())), h: R(Math.min(W * 0.86, 1300 * k()) * 0.42), hdr: 1, f: 'Inter', fs: R(30 * k()), c: ink, hc: st.acc, hcc: '#ffffff', zc: D.isLight(L.baseColour(E.slide().bg)) ? 'rgba(15,16,36,0.05)' : 'rgba(255,255,255,0.08)',
            bc: D.isLight(L.baseColour(E.slide().bg)) ? 'rgba(15,16,36,0.15)' : 'rgba(255,255,255,0.2)',
            rows: [['Plan', 'Price', 'For'], ['Starter', '₱199', 'Small teams'], ['Pro', '₱499', 'Growing teams'], ['Business', '₱999', 'Big teams']],
        });
    }
    function addChart() {
        const cw = R(Math.min(W * 0.8, 1100 * k()));
        E.add({ t: 'chart', kind: 'col', w: cw, h: R(cw * 0.62), f: 'Inter', fs: R(26 * k()), c: E.ink(), val: 1, grid: 1,
            data: [{ l: 'Jan', v: 12 }, { l: 'Feb', v: 19 }, { l: 'Mar', v: 15 }, { l: 'Apr', v: 26 }], an: { t: 'grow', d: 1.2, dl: 0 } });
    }

    // pictures from the computer
    let fileTarget = null;
    function pickFiles(o) {
        fileTarget = o || {};
        fileInput.accept = o && o.gif ? 'image/gif' : 'image/png,image/jpeg,image/webp,image/gif';
        fileInput.multiple = !(o && (o.el || o.bg));
        fileInput.value = '';
        fileInput.click();
    }
    fileInput.addEventListener('change', () => {
        const files = [...(fileInput.files || [])];
        const o = fileTarget || {};
        fileTarget = null;
        uploadAll(files, o);
    });
    E.on('pick-picture', (d) => pickFiles({ el: d.el }));
    E.on('pick-background', () => pickFiles({ bg: true }));

    async function uploadAll(files, o) {
        for (const file of files.slice(0, 10)) {
            const note = h('div.dk-toast', null, ic('loader-circle', 'spin'), h('span', { text: 'Uploading ' + (file.name || 'the picture') + '…' }));
            toasts.append(note);
            try {
                const info = await E.upload(file, (p) => { note.lastChild.textContent = 'Uploading ' + (file.name || 'the picture') + '… ' + R(p * 100) + '%'; });
                if (o.el && E.find(o.el.id)) E.fillPicture(E.find(o.el.id), info);
                else if (o.bg) E.edit((d, s) => { s.bg = Object.assign({ t: 'img', fit: 'cover', c: '#0f1024' }, s.bg && s.bg.t === 'img' ? s.bg : {}, { t: 'img', src: info.src }); D.preload(info.src); }, null, {});
                else E.addPicture(info, o.at);
                if (o.bg) renderTab();
            } catch (e) {
                toast(e.message, 'warn');
            } finally {
                note.remove();
            }
        }
    }

    // ------------------------------------------------------------------
    // Drawing the slide
    // ------------------------------------------------------------------

    const view = { s: 1, ox: 0, oy: 0, z: 1, px: 0, py: 0, sw: 0, sh: 0 };
    const g = canvas.getContext('2d');
    let dpr = 1, frame = 0, moving = false, editingId = null, previewAt = -1, previewTr = null, snapOn = true;

    function layout() {
        const r = stage.getBoundingClientRect();
        view.sw = r.width;
        view.sh = r.height;
        // a phone's slide comes nearer the edges: there is little room around it
        const pad = Math.max(r.width < 560 ? 12 : 24, Math.min(r.width, r.height) * 0.06);
        const fit = Math.max(0.02, Math.min((r.width - pad * 2) / W, (r.height - pad * 2) / H));
        view.s = fit * view.z;
        const sw = W * view.s, sh = H * view.s;
        const maxX = Math.max(0, (sw - r.width) / 2 + pad), maxY = Math.max(0, (sh - r.height) / 2 + pad);
        view.px = clamp(view.px, -maxX, maxX);
        view.py = clamp(view.py, -maxY, maxY);
        view.ox = (r.width - sw) / 2 + view.px;
        view.oy = (r.height - sh) / 2 + view.py;
        dpr = Math.min(2.5, window.devicePixelRatio || 1);
        canvas.width = Math.max(2, R(r.width * dpr));
        canvas.height = Math.max(2, R(r.height * dpr));
        canvas.style.width = r.width + 'px';
        canvas.style.height = r.height + 'px';
        zoomLabel.textContent = R(view.z * 100) + '%';
        // a phone hides the zoom buttons; once it pinches, the size shows, and a tap on it fits the slide again
        root.classList.toggle('is-zoomed', Math.abs(view.z - 1) > 0.01);
        draw();
        drawOverlay();
    }
    function zoomBy(f, at) {
        const before = view.s;
        const z = clamp(view.z * f, 0.25, 6);
        if (at) {
            // keep the point under the pointer where it is
            const dx = at[0] - view.ox, dy = at[1] - view.oy;
            const k2 = z / view.z;
            view.px -= dx * k2 - dx;
            view.py -= dy * k2 - dy;
        }
        view.z = z;
        if (before) layout();
    }

    function draw() {
        cancelAnimationFrame(frame);
        frame = 0;
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, canvas.width, canvas.height);
        const rect = [view.ox * dpr, view.oy * dpr, W * view.s * dpr, H * view.s * dpr];
        g.save();
        g.shadowColor = 'rgba(0,0,0,0.45)';
        g.shadowBlur = 30 * dpr;
        g.shadowOffsetY = 8 * dpr;
        g.fillStyle = '#fff';
        g.fillRect(rect[0], rect[1], rect[2], rect[3]);
        g.restore();
        const now = clock();
        let busy;
        if (previewTr) {
            busy = previewTr.player.draw(g, rect, now, { dpr: 1, time: now }) || now - previewTr.at < 0.2;
            if (!busy) previewTr = null;
        } else {
            const t = previewAt >= 0 ? now - previewAt : undefined;
            busy = D.drawSlide(g, E.deck, E.cur, rect, { t, time: now, edit: previewAt < 0, skip: editingId ? new Set([editingId]) : null });
            if (previewAt >= 0 && t > D.settleTime(E.slide()) + 0.3) {
                previewAt = -1;
                ov.classList.remove('is-gone');
                busy = true;
            }
        }
        moving = busy;
        if (busy) frame = requestAnimationFrame(draw);
    }
    const drawSoon = () => {
        if (!frame) frame = requestAnimationFrame(draw);
    };
    D.onChange(() => {
        drawSoon();
        thumbSoon(undefined, 400);
    });
    new ResizeObserver(() => layout()).observe(stage);

    function preview() {
        previewTr = null;
        previewAt = clock();
        ov.classList.add('is-gone');
        draw();
    }
    E.on('preview', preview);
    E.on('preview-transition', () => {
        const n = E.slides().length;
        const from = E.cur > 0 ? E.cur - 1 : n > 1 ? n - 1 : E.cur;
        const player = D.player();
        const at = clock();
        player.show({ id: E.deck.id, w: W, h: H, version: 'e' + E.rev, doc: E.deck.doc }, E.cur, at, from === E.cur ? -1 : from);
        const tr = D.transitionOf(E.deck, E.cur);
        if (tr.d <= 0 || from === E.cur) return preview();
        previewTr = { player, at };
        previewAt = -1;
        ov.classList.add('is-gone');
        setTimeout(() => { if (!previewTr) ov.classList.remove('is-gone'); }, (tr.d + D.settleTime(E.slide()) + 0.6) * 1000);
        draw();
    });

    // ------------------------------------------------------------------
    // The selection over the slide
    // ------------------------------------------------------------------

    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
    const toScreen = (x, y) => [view.ox + x * view.s, view.oy + y * view.s];
    const toDeck = (cx, cy) => {
        const r = stage.getBoundingClientRect();
        return [(cx - r.left - view.ox) / view.s, (cy - r.top - view.oy) / view.s];
    };
    let hoverId = null, guides = [], marquee = null;

    function boxStyle(node, el) {
        const [x, y] = toScreen(el.x, el.y);
        node.style.left = x + 'px';
        node.style.top = y + 'px';
        node.style.width = Math.max(1, el.w * view.s) + 'px';
        node.style.height = Math.max(1, el.h * view.s) + 'px';
        node.style.transform = el.r ? 'rotate(' + el.r + 'deg)' : '';
    }
    function drawOverlay() {
        // the words being typed stay (taking a focused field out of the page would end the typing)
        [...ov.children].forEach((c) => { if (c !== textEditor) c.remove(); });
        const sel = E.selected();
        const hov = hoverId && E.sel.indexOf(hoverId) < 0 ? E.find(hoverId) : null;
        if (hov && !drag) {
            const b = h('div.dk-hov');
            boxStyle(b, hov);
            ov.append(b);
        }
        sel.forEach((el) => {
            if (el.id === editingId) return;
            const b = h('div.dk-sel' + (el.lock ? '.is-locked' : ''));
            boxStyle(b, el);
            if (sel.length === 1 && !el.lock) {
                const list = el.t === 'line' ? ['e', 'w'] : HANDLES;
                list.forEach((hd) => b.append(h('span.dk-hd.is-' + hd, { 'data-hd': hd })));
                b.append(h('span.dk-rot', { 'data-hd': 'rot', title: 'Turn it' }, ic('rotate-cw')));
                if (!drag) {
                    const size = h('span.dk-dim', { text: el.t === 'line' ? R(el.w) + ' px' : R(el.w) + ' × ' + R(el.h) });
                    b.append(size);
                }
            }
            if (el.lock && sel.length === 1) b.append(h('span.dk-lockbadge', { title: 'Locked' }, ic('lock')));
            ov.append(b);
        });
        if (sel.length > 1) {
            const u = E.unionOf(sel);
            const b = h('div.dk-group');
            boxStyle(b, { x: u[0], y: u[1], w: u[2], h: u[3] });
            ov.append(b);
        }
        guides.forEach((gd) => {
            const line = h('div.dk-guide.is-' + gd.d);
            if (gd.d === 'v') {
                line.style.left = toScreen(gd.at, 0)[0] + 'px';
                line.style.top = '0';
                line.style.bottom = '0';
            } else {
                line.style.top = toScreen(0, gd.at)[1] + 'px';
                line.style.left = '0';
                line.style.right = '0';
            }
            ov.append(line);
        });
        if (marquee) {
            const m = h('div.dk-marq');
            const [x1, y1] = toScreen(Math.min(marquee[0], marquee[2]), Math.min(marquee[1], marquee[3]));
            const [x2, y2] = toScreen(Math.max(marquee[0], marquee[2]), Math.max(marquee[1], marquee[3]));
            Object.assign(m.style, { left: x1 + 'px', top: y1 + 'px', width: (x2 - x1) + 'px', height: (y2 - y1) + 'px' });
            ov.append(m);
        }
        if (editingId && textEditor && textEditor.parentNode !== ov) ov.append(textEditor);
    }

    /** The element under a point of the slide, top first. */
    function hit(x, y) {
        const els = E.els();
        const tol = 6 / view.s;
        for (let i = els.length - 1; i >= 0; i--) {
            const el = els[i];
            const cx = el.x + el.w / 2, cy = el.y + el.h / 2;
            const a = (-(Number(el.r) || 0) * Math.PI) / 180;
            const dx = x - cx, dy = y - cy;
            const lx = dx * Math.cos(a) - dy * Math.sin(a), ly = dx * Math.sin(a) + dy * Math.cos(a);
            const hw = el.w / 2 + tol, hh = Math.max(el.h / 2, el.t === 'line' ? 10 / view.s : 0) + tol;
            if (Math.abs(lx) <= hw && Math.abs(ly) <= hh) return el;
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Moving, sizing and turning
    // ------------------------------------------------------------------

    let drag = null;

    // two fingers on a touch screen zoom (pinching) and move the slide around; one finger works as the mouse does
    const touches = new Map();
    let pinch = null;
    function startPinch(e) {
        if (drag && drag.kind === 'marq') {
            E.sel = drag.before;
            drawOverlay();
        } else if (drag && drag.started) {
            E.cut();
            E.touched({});
        }
        drag = null;
        guides = [];
        marquee = null;
        stage.setPointerCapture(e.pointerId);
        const [a, b] = [...touches.values()];
        const r = stage.getBoundingClientRect();
        const mx = (a[0] + b[0]) / 2 - r.left, my = (a[1] + b[1]) / 2 - r.top;
        pinch = { d0: Math.max(1, Math.hypot(a[0] - b[0], a[1] - b[1])), z0: view.z, at: [(mx - view.ox) / view.s, (my - view.oy) / view.s] };
    }
    function movePinch() {
        if (touches.size !== 2) return;
        const [a, b] = [...touches.values()];
        const r = stage.getBoundingClientRect();
        const mx = (a[0] + b[0]) / 2 - r.left, my = (a[1] + b[1]) / 2 - r.top;
        const z = clamp(pinch.z0 * Math.hypot(a[0] - b[0], a[1] - b[1]) / pinch.d0, 0.25, 6);
        const s = (view.s / view.z) * z;
        // the point of the slide first between the fingers stays between them
        view.z = z;
        view.px = mx - pinch.at[0] * s - (r.width - W * s) / 2;
        view.py = my - pinch.at[1] * s - (r.height - H * s) / 2;
        layout();
    }

    stage.addEventListener('pointerdown', (e) => {
        if (e.pointerType === 'touch') {
            touches.set(e.pointerId, [e.clientX, e.clientY]);
            if (touches.size === 2 && !pan) return startPinch(e);
            if (touches.size > 2 || pinch) return;
        }
        if (e.button === 1 || (e.button === 0 && spaceDown)) return startPan(e);
        if (e.button !== 0) return;
        if (textEditor && e.target === textEditor) return;
        if (editingId) stopText();
        stage.focus({ preventScroll: true });
        const handle = e.target.closest && e.target.closest('[data-hd]');
        const [x, y] = toDeck(e.clientX, e.clientY);
        if (handle) {
            const el = E.one();
            if (!el) return;
            e.preventDefault();
            return startHandle(e, el, handle.getAttribute('data-hd'));
        }
        const el = hit(x, y);
        if (!el) {
            if (!(e.shiftKey || e.ctrlKey || e.metaKey)) E.select([]);
            drag = { kind: 'marq', x0: x, y0: y, add: e.shiftKey || e.ctrlKey || e.metaKey, before: E.sel.slice() };
            stage.setPointerCapture(e.pointerId);
            return;
        }
        if (e.shiftKey || e.ctrlKey || e.metaKey) {
            E.select([el.id], true);
            return;
        }
        if (E.sel.indexOf(el.id) < 0) E.select([el.id]);
        const moving = E.selected().filter((x2) => !x2.lock);
        drag = { kind: 'move', x0: x, y0: y, els: moving.map((m) => ({ el: m, x: m.x, y: m.y })), started: false, id: el.id };
        stage.setPointerCapture(e.pointerId);
    });
    stage.addEventListener('pointermove', (e) => {
        if (touches.has(e.pointerId)) touches.set(e.pointerId, [e.clientX, e.clientY]);
        if (pinch) return movePinch();
        if (pan) return movePan(e);
        const [x, y] = toDeck(e.clientX, e.clientY);
        if (!drag) {
            const el = hit(x, y);
            const id = el ? el.id : null;
            stage.style.cursor = el ? (el.lock ? 'default' : 'move') : '';
            if (id !== hoverId) {
                hoverId = id;
                drawOverlay();
            }
            return;
        }
        if (drag.kind === 'marq') {
            marquee = [drag.x0, drag.y0, x, y];
            const box = [Math.min(drag.x0, x), Math.min(drag.y0, y), Math.max(drag.x0, x), Math.max(drag.y0, y)];
            const inside = E.els().filter((el) => {
                const b = E.bounds(el);
                return b[0] < box[2] && b[0] + b[2] > box[0] && b[1] < box[3] && b[1] + b[3] > box[1];
            }).map((el) => el.id);
            E.sel = drag.add ? [...new Set(drag.before.concat(inside))] : inside;
            drawOverlay();
            return;
        }
        if (drag.kind === 'move') {
            let dx = x - drag.x0, dy = y - drag.y0;
            if (!drag.started) {
                if (Math.hypot(dx * view.s, dy * view.s) < 3 || !drag.els.length) return;
                drag.started = true;
                E.edit(() => null, 'drag:' + Date.now(), { live: true });
            }
            if (e.shiftKey) {
                if (Math.abs(dx) > Math.abs(dy)) dy = 0;
                else dx = 0;
            }
            const snapped = snapMove(dx, dy, e.altKey);
            drag.els.forEach((m) => {
                m.el.x = R(m.x + snapped[0]);
                m.el.y = R(m.y + snapped[1]);
            });
            E.touched({ live: true });
            return;
        }
        if (drag.kind === 'handle') moveHandle(e, x, y);
    });
    const endDrag = (e) => {
        touches.delete(e.pointerId);
        if (pinch) {
            // the other finger still down does nothing until it lifts too
            if (!touches.size) pinch = null;
            return;
        }
        if (pan) return endPan(e);
        if (!drag) return;
        const was = drag;
        drag = null;
        guides = [];
        marquee = null;
        if (was.kind === 'marq') {
            E.emit('select');
        } else if (was.started) {
            E.cut();
            E.touched({});
        }
        drawOverlay();
    };
    stage.addEventListener('pointerup', endDrag);
    stage.addEventListener('pointercancel', endDrag);
    stage.addEventListener('pointerleave', (e) => {
        // a finger that was not held by the slide may lift somewhere else
        if (e.pointerType === 'touch') touches.delete(e.pointerId);
        if (!drag && hoverId) {
            hoverId = null;
            drawOverlay();
        }
    });

    /** Lines a move up with the slide's edges and middle, and with the other things on it. */
    function snapMove(dx, dy, off) {
        guides = [];
        if (!snapOn || off) return [dx, dy];
        const moved = drag.els.map((m) => Object.assign({}, m.el, { x: m.x + dx, y: m.y + dy }));
        const u = E.unionOf(moved);
        const ids = new Set(drag.els.map((m) => m.el.id));
        const xs = [0, W / 2, W], ys = [0, H / 2, H];
        E.els().forEach((el) => {
            if (ids.has(el.id) || el.hide) return;
            const b = E.bounds(el);
            xs.push(b[0], b[0] + b[2] / 2, b[0] + b[2]);
            ys.push(b[1], b[1] + b[3] / 2, b[1] + b[3]);
        });
        const tol = 7 / view.s;
        const best = (edges, lines) => {
            let found = null;
            edges.forEach((v) => lines.forEach((l) => {
                const d = l - v;
                if (Math.abs(d) <= tol && (!found || Math.abs(d) < Math.abs(found.d))) found = { d, at: l };
            }));
            return found;
        };
        const bx = best([u[0], u[0] + u[2] / 2, u[0] + u[2]], xs);
        const by = best([u[1], u[1] + u[3] / 2, u[1] + u[3]], ys);
        if (bx) {
            dx += bx.d;
            guides.push({ d: 'v', at: bx.at });
        }
        if (by) {
            dy += by.d;
            guides.push({ d: 'h', at: by.at });
        }
        return [dx, dy];
    }

    function startHandle(e, el, hd) {
        drag = { kind: 'handle', hd, el, start: { x: el.x, y: el.y, w: el.w, h: el.h, r: Number(el.r) || 0, fs: el.fs }, started: false };
        stage.setPointerCapture(e.pointerId);
    }
    function moveHandle(e, x, y) {
        const el = drag.el, s0 = drag.start;
        if (!drag.started) {
            drag.started = true;
            E.edit(() => null, 'size:' + Date.now(), { live: true });
        }
        const cx0 = s0.x + s0.w / 2, cy0 = s0.y + s0.h / 2;
        if (drag.hd === 'rot') {
            let a = (Math.atan2(y - cy0, x - cx0) * 180) / Math.PI + 90;
            a = ((a % 360) + 360) % 360;
            if (e.shiftKey) a = R(a / 15) * 15;
            else {
                const near = R(a / 45) * 45;
                if (Math.abs(a - near) < 3) a = near;
            }
            el.r = a % 360 ? R(a * 10) / 10 : 0;
            if (!el.r) delete el.r;
            E.touched({ live: true });
            return;
        }
        const hx = drag.hd.indexOf('e') >= 0 ? 1 : drag.hd.indexOf('w') >= 0 ? -1 : 0;
        const hy = drag.hd.indexOf('s') >= 0 ? 1 : drag.hd.indexOf('n') >= 0 ? -1 : 0;
        const th = (s0.r * Math.PI) / 180, cos = Math.cos(th), sin = Math.sin(th);
        // the corner or side that stays where it is
        const ax = cx0 + cos * (-hx * s0.w / 2) - sin * (-hy * s0.h / 2);
        const ay = cy0 + sin * (-hx * s0.w / 2) + cos * (-hy * s0.h / 2);
        const qx = cos * (x - ax) + sin * (y - ay), qy = -sin * (x - ax) + cos * (y - ay);
        const min = 8;
        let nw = hx ? Math.max(min, hx * qx) : s0.w;
        let nh = hy ? Math.max(min, hy * qy) : s0.h;
        const corner = hx && hy;
        const keep = corner && (e.shiftKey !== (['img', 'emoji', 'icon', 'text', 'chart'].indexOf(el.t) >= 0 && !(el.t === 'img' && !el.src)));
        if (keep) {
            const kk = Math.max(nw / s0.w, nh / s0.h);
            nw = s0.w * kk;
            nh = s0.h * kk;
        }
        if (el.t === 'text') {
            if (corner && keep && s0.fs) el.fs = Math.max(4, R(s0.fs * (nw / s0.w) * 10) / 10);
            if (hy && !corner) el.ah = 0;
        }
        // the middle moves with the handle (a side handle's anchor is on the middle line already)
        const cx = ax + cos * (hx * nw / 2) - sin * (hy * nh / 2);
        const cy = ay + sin * (hx * nw / 2) + cos * (hy * nh / 2);
        el.w = R(nw);
        el.h = R(nh);
        el.x = R(cx - nw / 2);
        el.y = R(cy - nh / 2);
        if (el.t === 'text' && el.ah !== 0) {
            E.fit(el);
            // growing taller keeps the top where it was (turned: near enough)
            if (!s0.r) el.y = R(hy < 0 ? s0.y + s0.h - el.h : s0.y);
        }
        E.touched({ live: true });
    }

    // panning when zoomed in (the middle button, or Space and drag)
    let pan = null, spaceDown = false;
    function startPan(e) {
        e.preventDefault();
        pan = { x: e.clientX, y: e.clientY, px: view.px, py: view.py };
        stage.setPointerCapture(e.pointerId);
        stage.classList.add('is-panning');
    }
    function movePan(e) {
        view.px = pan.px + e.clientX - pan.x;
        view.py = pan.py + e.clientY - pan.y;
        layout();
    }
    function endPan() {
        pan = null;
        stage.classList.remove('is-panning');
    }
    stage.addEventListener('wheel', (e) => {
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            const r = stage.getBoundingClientRect();
            zoomBy(e.deltaY < 0 ? 1.1 : 1 / 1.1, [e.clientX - r.left, e.clientY - r.top]);
        } else if (view.z > 1) {
            e.preventDefault();
            view.px -= e.shiftKey ? e.deltaY : e.deltaX;
            view.py -= e.shiftKey ? 0 : e.deltaY;
            layout();
        }
    }, { passive: false });

    stage.addEventListener('dblclick', (e) => {
        const [x, y] = toDeck(e.clientX, e.clientY);
        const el = hit(x, y);
        if (!el || el.lock) return;
        E.select([el.id]);
        if (el.t === 'text') startText(el, false);
        else if (el.t === 'img') pickFiles({ el });
        else if (el.t === 'emoji') {
            if (window.Meet && Meet.emoji) Meet.emoji.open(stage, (ch) => { E.set('ch', ch, [el]); renderTab(); }, { keepOpen: false, title: 'Change the emoji' });
        } else if (el.t === 'icon') P.icons((name, svg) => { E.set('name', name, [el]); E.set('svg', svg, [el]); renderTab(); });
        else setTab('edit', true);
    });
    stage.addEventListener('contextmenu', (e) => {
        const [x, y] = toDeck(e.clientX, e.clientY);
        const el = hit(x, y);
        e.preventDefault();
        if (el && E.sel.indexOf(el.id) < 0) E.select([el.id]);
        const anchor = h('span', { style: { position: 'fixed', left: e.clientX + 'px', top: e.clientY + 'px', width: '1px', height: '1px' } });
        document.body.append(anchor);
        const items = el ? [
            ['copy', 'Copy', () => E.copy(), 'Ctrl+C'], ['clipboard-paste', 'Paste', () => E.paste(), 'Ctrl+V'], ['copy-plus', 'Make a copy', () => E.duplicate(), 'Ctrl+D'],
            ['bring-to-front', 'Bring to front', () => E.order('front')], ['send-to-back', 'Send to back', () => E.order('back')],
            [el.lock ? 'lock-open' : 'lock', el.lock ? 'Unlock' : 'Lock', () => { E.set('lock', el.lock ? undefined : 1); renderTab(); drawOverlay(); }],
            ['trash-2', 'Delete', () => E.remove(), 'Delete'],
        ] : [
            ['clipboard-paste', 'Paste', () => E.paste(), 'Ctrl+V'], ['type', 'Add words here', () => addText('body')], ['paintbrush', 'Background', () => setTab('slide', true)],
            ['layout-template', 'Change the layout', () => P.library('layouts', true)],
        ];
        menu(anchor, items, el ? 'The picked item' : 'This slide');
        setTimeout(() => anchor.remove(), 0);
    });

    // files dropped on the slide
    stage.addEventListener('dragover', (e) => {
        if (e.dataTransfer && [...e.dataTransfer.types].indexOf('Files') >= 0) {
            e.preventDefault();
            stage.classList.add('is-drop');
        }
    });
    stage.addEventListener('dragleave', () => stage.classList.remove('is-drop'));
    stage.addEventListener('drop', (e) => {
        stage.classList.remove('is-drop');
        const files = [...((e.dataTransfer && e.dataTransfer.files) || [])].filter((f) => /^image\//.test(f.type));
        if (!files.length) return;
        e.preventDefault();
        const at = toDeck(e.clientX, e.clientY);
        const el = hit(at[0], at[1]);
        uploadAll(files, el && el.t === 'img' && files.length === 1 ? { el } : { at });
    });
    document.addEventListener('paste', (e) => {
        if (typing(e.target) || present.on) return;
        const files = [...((e.clipboardData && e.clipboardData.files) || [])].filter((f) => /^image\//.test(f.type));
        if (files.length) {
            e.preventDefault();
            uploadAll(files, {});
            return;
        }
        if (E.paste()) {
            e.preventDefault();
            return;
        }
        const text = e.clipboardData && e.clipboardData.getData('text/plain');
        if (text && text.trim()) {
            e.preventDefault();
            const fs = R(40 * k());
            E.add({ t: 'text', tx: text.trim().slice(0, 4000), f: 'Inter', fs, fw: 400, c: E.ink(), al: 'l', lh: 1.3, w: R(W * 0.6), h: fs });
        }
    });

    // ------------------------------------------------------------------
    // Changing words on the slide
    // ------------------------------------------------------------------

    let textEditor = null;
    function startText(el, selectAll) {
        if (!el || el.t !== 'text' || el.lock) return;
        stopText();
        editingId = el.id;
        E.cut();
        const ta = h('textarea.dk-texted', { spellcheck: 'true', 'aria-label': 'The words' });
        ta.value = el.tx || '';
        const style = () => {
            const s = view.s;
            const fs = (el.fs || 48) * s;
            const pad = (el.pad === undefined ? (el.bg ? (el.fs || 48) * 0.35 : 0) : el.pad) * s;
            const indent = el.list ? (el.fs || 48) * (el.list === 'n' ? 1.5 : 1.1) * s : 0;
            boxStyle(ta, el);
            const lines = Math.max(1, Math.round((D.textHeight(el) - pad * 2 / s) / ((el.fs || 48) * (el.lh || 1.22))));
            const total = lines * (el.fs || 48) * (el.lh || 1.22) * s;
            const top = el.va === 'm' ? (el.h * s - total) / 2 : el.va === 'b' ? el.h * s - pad - total : pad;
            Object.assign(ta.style, {
                font: (el.it ? 'italic ' : '') + (el.fw || 400) + ' ' + fs + 'px "' + (el.f || 'Plus Jakarta Sans') + '", "Plus Jakarta Sans", system-ui, sans-serif',
                lineHeight: (el.lh || 1.22) + '',
                letterSpacing: (Number(el.ls) || 0) * s + 'px',
                textAlign: el.al === 'c' ? 'center' : el.al === 'r' ? 'right' : 'left',
                color: el.c || '#0f1024',
                caretColor: el.c || '#0f1024',
                padding: Math.max(0, top) + 'px ' + pad + 'px 0 ' + (pad + indent) + 'px',
                textTransform: el.cs === 'u' ? 'uppercase' : el.cs === 'l' ? 'lowercase' : 'none',
                background: el.bg || 'transparent',
                borderRadius: (Number(el.rad) || 0) * s + 'px',
                height: Math.max(el.h * s, total + top + 4) + 'px',
            });
        };
        ta.addEventListener('input', () => {
            E.edit(() => {
                el.tx = ta.value;
                E.fit(el);
            }, 'text:' + el.id);
            style();
        });
        ta.addEventListener('keydown', (e) => {
            e.stopPropagation();
            if (e.key === 'Escape' || (e.key === 'Enter' && (e.ctrlKey || e.metaKey))) {
                e.preventDefault();
                stopText();
                stage.focus({ preventScroll: true });
            }
        });
        ta.addEventListener('blur', () => setTimeout(() => { if (textEditor === ta) stopText(); }, 0));
        ta.addEventListener('pointerdown', (e) => e.stopPropagation());
        textEditor = ta;
        textEditor.restyle = style;
        style();
        draw();
        drawOverlay();
        ta.focus();
        if (selectAll) ta.select();
        else ta.setSelectionRange(ta.value.length, ta.value.length);
    }
    function stopText() {
        if (!textEditor) return;
        const id = editingId;
        const ta = textEditor;
        textEditor = null;
        ta.remove();
        editingId = null;
        const el = E.find(id);
        if (el && !String(el.tx || '').trim()) E.remove([id]);
        E.cut();
        draw();
        drawOverlay();
        renderTab();
    }

    // ------------------------------------------------------------------
    // Keys
    // ------------------------------------------------------------------

    document.addEventListener('keydown', (e) => {
        if (present.on) return;
        if (e.key === ' ' && !typing(e.target)) spaceDown = true;
        if (typing(e.target) || P.isOpen() || document.querySelector('.mt-emoji:not([hidden])')) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                E.save();
            }
            return;
        }
        const mod = e.ctrlKey || e.metaKey;
        const key = e.key.toLowerCase();
        const step = e.shiftKey ? 10 : 1;
        let done = true;
        if (mod && key === 'z' && !e.shiftKey) E.undo();
        else if (mod && (key === 'y' || (key === 'z' && e.shiftKey))) E.redo();
        else if (mod && key === 'c') { if (!E.copy()) done = false; }
        else if (mod && key === 'x') { if (E.copy()) E.remove(); }
        else if (mod && key === 'd') E.duplicate();
        else if (mod && key === 'a') E.select(E.els().map((el) => el.id));
        else if (mod && key === 's') E.save();
        else if (mod && key === 'm') E.addSlide();
        else if (mod && e.key === ']') E.order(e.shiftKey ? 'front' : 'up');
        else if (mod && e.key === '[') E.order(e.shiftKey ? 'back' : 'down');
        else if (mod && e.key === '}') E.order('front');
        else if (mod && e.key === '{') E.order('back');
        else if (mod && (key === '=' || key === '+')) zoomBy(1.25);
        else if (mod && key === '-') zoomBy(1 / 1.25);
        else if (mod && key === '0') { view.z = 1; view.px = view.py = 0; layout(); }
        else if (e.key === 'F5' || (mod && e.key === 'Enter')) present(e.shiftKey ? 0 : E.cur);
        else if (e.key === 'Delete' || e.key === 'Backspace') { if (E.sel.length) E.remove(); else done = false; }
        else if (e.key === 'Escape') E.select([]);
        else if (e.key === 'Enter' && E.one() && E.one().t === 'text') startText(E.one(), false);
        else if (e.key === 'PageDown') E.go(E.cur + 1);
        else if (e.key === 'PageUp') E.go(E.cur - 1);
        else if (e.key.indexOf('Arrow') === 0 && E.sel.length) {
            E.nudge(e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0, e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0);
        } else if ((e.key === 'ArrowDown' || e.key === 'ArrowRight') && !E.sel.length) E.go(E.cur + 1);
        else if ((e.key === 'ArrowUp' || e.key === 'ArrowLeft') && !E.sel.length) E.go(E.cur - 1);
        else if (e.key === '?') P.help();
        else done = false;
        if (done) e.preventDefault();
    });
    document.addEventListener('keyup', (e) => {
        if (e.key === ' ') spaceDown = false;
        if (e.key.indexOf('Arrow') === 0) E.cut();
    });

    // ------------------------------------------------------------------
    // What happens on a change
    // ------------------------------------------------------------------

    let listShape = '';
    const shapeOfList = () => E.slides().map((s) => s.id + ':' + (s.tr ? s.tr.t : '') + ':' + (s.notes ? 1 : 0)).join(',');
    E.on('change', (d) => {
        drawSoon();
        drawOverlay();
        if (textEditor && textEditor.restyle) textEditor.restyle();
        const now = shapeOfList();
        if (d.slides || now !== listShape) {
            listShape = now;
            drawList();
        } else {
            thumbSoon(E.cur, d.live ? 500 : 250);
        }
        if (d.live) P.syncPosition();
        else if (tab === 'layers') renderTab();
        else P.syncPosition();
        drawStatus();
    });
    E.on('select', () => {
        if (editingId && E.sel.indexOf(editingId) < 0) stopText();
        if (tab === 'slide' && E.sel.length) setTab('edit');
        else renderTab();
        // a phone's closed panel shows on its Edit tab that something is picked
        tabBtns.edit.classList.toggle('has-sel', E.sel.length > 0);
        drawOverlay();
    });
    E.on('slide', () => {
        stopText();
        notes.value = E.slide().notes || '';
        previewAt = -1;
        previewTr = null;
        ov.classList.remove('is-gone');
        markCurrent();
        draw();
        drawOverlay();
        if (tab !== 'edit') renderTab();
    });

    // ------------------------------------------------------------------
    // Presenting
    // ------------------------------------------------------------------

    function present(from) {
        if (present.on) return;
        stopText();
        present.on = true;
        const deck = { id: E.deck.id, w: W, h: H, version: 'p' + E.rev + ':' + Date.now(), doc: E.deck.doc };
        const n = E.slides().length;
        let i = clamp(from || 0, 0, n - 1), side = false, idle = 0, raf = 0;
        const started = Date.now();
        const player = D.player();
        player.show(deck, i, clock(), -1);
        const cv = h('canvas.dk-showcv');
        const gg = cv.getContext('2d');
        const counter = h('span.dk-showcount');
        const timer = h('span.dk-showtime');
        const noteBox = h('div.dk-shownotes');
        const nextCv = h('canvas.dk-shownext');
        const panel = h('aside.dk-showside', { hidden: true }, h('p.dk-showlabel', { text: 'Next' }), nextCv, h('p.dk-showlabel', { text: 'Your notes' }), noteBox, h('p.dk-showlabel', null, ic('timer'), ' ', timer));
        const bar = h('div.dk-showbar', null,
            tool('chevron-left', '', () => go(i - 1), 'Back (←)'), counter, tool('chevron-right', '', () => go(i + 1), 'Next (→ or Space)'),
            h('span.dk-sep'),
            tool('notebook-pen', 'Notes', () => toggleSide(), 'Your notes and the next slide (N)'),
            tool('maximize', '', () => fullscreen(), 'Full screen (F)'),
            tool('x', 'Stop', () => stop(), 'Stop presenting (Esc)'));
        const box = h('div.dk-show', { role: 'dialog', 'aria-label': 'Presenting ' + E.deck.name, tabIndex: -1 }, h('div.dk-showstage', null, cv), panel, bar);
        document.body.append(box);
        whole(true);
        box.focus();
        fullscreen(true);

        function go(n2) {
            const next = clamp(n2, 0, n - 1);
            if (next === i) return;
            player.show(deck, next, clock(), i);
            i = next;
            info();
        }
        function info() {
            counter.textContent = (i + 1) + ' / ' + n;
            noteBox.textContent = E.slides()[i].notes || 'No notes on this slide.';
            if (i + 1 < n) D.thumb(deck, i + 1, 320, nextCv);
            else {
                nextCv.width = 320;
                nextCv.height = R(320 * H / W);
                const ng = nextCv.getContext('2d');
                ng.fillStyle = '#000';
                ng.fillRect(0, 0, nextCv.width, nextCv.height);
                ng.fillStyle = '#9aa0c8';
                ng.font = '600 22px "Plus Jakarta Sans", sans-serif';
                ng.textAlign = 'center';
                ng.fillText('The end', nextCv.width / 2, nextCv.height / 2);
            }
        }
        function toggleSide() {
            side = !side;
            panel.hidden = !side;
            box.classList.toggle('has-side', side);
        }
        function fullscreen(quiet) {
            const el = document.documentElement;
            if (document.fullscreenElement) {
                if (!quiet) document.exitFullscreen().catch(() => null);
                return;
            }
            if (el.requestFullscreen) el.requestFullscreen().catch(() => null);
        }
        function loop() {
            raf = requestAnimationFrame(loop);
            const area = cv.parentNode.getBoundingClientRect();
            const d2 = Math.min(2, window.devicePixelRatio || 1);
            const cw = Math.max(2, R(area.width * d2)), ch = Math.max(2, R(area.height * d2));
            if (cv.width !== cw || cv.height !== ch) {
                cv.width = cw;
                cv.height = ch;
                cv.style.width = area.width + 'px';
                cv.style.height = area.height + 'px';
            }
            gg.setTransform(1, 0, 0, 1, 0, 0);
            gg.fillStyle = '#000';
            gg.fillRect(0, 0, cw, ch);
            const kk = Math.min(cw / W, ch / H);
            const rw = W * kk, rh = H * kk;
            player.draw(gg, [(cw - rw) / 2, (ch - rh) / 2, rw, rh], clock(), { dpr: 1 });
            const t = Math.floor((Date.now() - started) / 1000);
            timer.textContent = Math.floor(t / 60) + ':' + String(t % 60).padStart(2, '0');
            if (Date.now() - idle > 2500) box.classList.add('is-idle');
        }
        const keys = (e) => {
            const kk = e.key;
            if (['ArrowRight', 'ArrowDown', 'PageDown', ' ', 'Enter', 'n', 'N', 'Home', 'End', 'ArrowLeft', 'ArrowUp', 'PageUp', 'Backspace', 'Escape', 'f', 'F'].indexOf(kk) < 0) return;
            e.preventDefault();
            e.stopPropagation();
            if (kk === 'Escape') stop();
            else if (kk === 'ArrowRight' || kk === 'ArrowDown' || kk === 'PageDown' || kk === ' ' || kk === 'Enter') go(i + 1);
            else if (kk === 'ArrowLeft' || kk === 'ArrowUp' || kk === 'PageUp' || kk === 'Backspace') go(i - 1);
            else if (kk === 'Home') go(0);
            else if (kk === 'End') go(n - 1);
            else if (kk === 'n' || kk === 'N') toggleSide();
            else if (kk === 'f' || kk === 'F') fullscreen();
        };
        const wake = () => {
            idle = Date.now();
            box.classList.remove('is-idle');
        };
        let touchX = null;
        cv.addEventListener('click', () => go(i + 1));
        cv.addEventListener('contextmenu', (e) => { e.preventDefault(); go(i - 1); });
        cv.addEventListener('touchstart', (e) => { touchX = e.touches[0].clientX; }, { passive: true });
        cv.addEventListener('touchend', (e) => {
            if (touchX === null) return;
            const dx = e.changedTouches[0].clientX - touchX;
            touchX = null;
            if (Math.abs(dx) > 40) go(dx < 0 ? i + 1 : i - 1);
        });
        document.addEventListener('keydown', keys, true);
        box.addEventListener('pointermove', wake);
        const onFs = () => { /* leaving full screen keeps presenting: Esc or Stop ends it */ };
        document.addEventListener('fullscreenchange', onFs);
        function stop() {
            cancelAnimationFrame(raf);
            document.removeEventListener('keydown', keys, true);
            document.removeEventListener('fullscreenchange', onFs);
            if (document.fullscreenElement) document.exitFullscreen().catch(() => null);
            box.remove();
            whole(false);
            present.on = false;
            E.go(i);
            stage.focus({ preventScroll: true });
        }
        wake();
        info();
        loop();
    }
    present.on = false;

    /** In the app's page (app/editor-frame) the editor is in a frame: presenting covers that whole page. */
    function whole(on) {
        if (window.parent !== window) window.parent.postMessage({ meetlyEditor: 'presenting', on }, location.origin);
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    placeNotes();
    // a tall editor (an upright tablet) has the room to start with the panel open
    openPanel(stacked.matches && innerHeight >= 800);
    setTab('edit');
    listShape = shapeOfList();
    drawList();
    notes.value = E.slide().notes || '';
    drawStatus();
    layout();
    // the deck's fonts, so its words are drawn in them from the start
    const seen = new Set();
    E.slides().forEach((s) => (s.els || []).forEach((el) => {
        if (el.f && !seen.has(el.f + el.fw)) {
            seen.add(el.f + el.fw);
            D.ensureFont(el.f, el.fw || 400, !!el.it);
        }
        if (el.t === 'img' && el.src) D.preload(el.src);
    }));
    if (/[?&]present=1/.test(location.search)) {
        const here = new URL(location.href);
        here.searchParams.delete('present');
        history.replaceState(null, '', here.pathname + here.search);
        setTimeout(() => present(0), 50);
    }
    window.DeckEditorUi = { present, draw, layout, view, startText, setTab };
})();
