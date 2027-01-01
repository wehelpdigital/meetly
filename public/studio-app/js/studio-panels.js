/*
 * Meetly video editor: the panels on the left (Studio.Panels): Media, Text,
 * Elements, Promo, Decks, Filters, Effects, Transitions, Sound and Frame. Everything is a
 * picture to click; most of them move while the pointer is over them, and can
 * be dragged onto the timeline. Each effect is a layer on the timeline: over
 * the selected clip (and only that clip), else over everything under it.
 *
 *   P.show(tab, sub)   opens a tab
 *   P.sync()           after a change or another selection
 *   P.use(json, opts)  what a tile stands for ({ k, v }), at a time or on a clip (a drop)
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, esc } = Studio;
    const { st, ui, C, ic } = E;
    const P = Studio.Panels = { tab: null };
    const toast = (type, text) => ui.toast(type, text);
    const seconds = (v) => Number(v).toFixed(2).replace(/0$/, '') + ' s';

    P.TABS = {
        media: ['Media', 'folder-open'], text: ['Text', 'type'], elements: ['Elements', 'sticker'], promo: ['Promo', 'megaphone'], decks: ['Decks', 'gallery-horizontal-end'], filters: ['Filters', 'palette'],
        effects: ['Effects', 'sparkles'], transitions: ['Transitions', 'blend'], sound: ['Sound', 'music'], frame: ['Frame', 'proportions'],
    };
    const subs = { text: 'styles', elements: 'stickers', promo: 'sponsor', filters: 'all', effects: 'effects', sound: 'music' };
    let box = null, key = '';

    // ------------------------------------------------------------------
    // Tiles
    // ------------------------------------------------------------------

    let hover = null;
    function rest() {
        if (hover) cancelAnimationFrame(hover.raf);
        hover = null;
    }
    const seen = new IntersectionObserver((list) => list.forEach((x) => {
        if (!x.isIntersecting) return;
        seen.unobserve(x.target);
        queue.push(x.target);
        if (queue.length === 1) requestAnimationFrame(paintSome);
    }), { rootMargin: '160px' });
    const queue = [];
    /** Tiles are drawn as they come into view, a few at a time. */
    function paintSome() {
        const until = performance.now() + 9;
        while (queue.length && performance.now() < until) {
            const el = queue.shift();
            if (el.isConnected && el._still) el._still();
        }
        if (queue.length) requestAnimationFrame(paintSome);
    }
    /** A tile that draws itself: draw(ctx, seconds, canvas); still: the moment it shows at rest. */
    function live(el, draw, still) {
        const c = el.querySelector('canvas'), g = c.getContext('2d');
        const paint = (t) => {
            try {
                draw(g, t, c);
            } catch (e) { /* only a preview */ }
        };
        el._still = () => paint(still);
        seen.observe(el);
        el.addEventListener('mouseenter', () => {
            rest();
            const t0 = performance.now(), run = { raf: 0 };
            const tick = (now) => {
                paint(Math.max(0, now - t0) / 1000);
                run.raf = requestAnimationFrame(tick);
            };
            run.raf = requestAnimationFrame(tick);
            hover = run;
        });
        el.addEventListener('mouseleave', () => {
            rest();
            paint(still);
        });
    }
    const tile = (k, v, label, w, h, extra) => '<button type="button" class="ed-tile' + (extra || '') + '" draggable="true" data-use="' + esc(JSON.stringify({ k, v })) + '" title="' + esc(label) + '"><canvas width="' + (w || 160) + '" height="' + (h || 100) + '"></canvas><span>' + esc(label) + '</span></button>';
    const valueOf = (el) => JSON.parse(el.getAttribute('data-use')).v;
    const chips = (attr, list, on) => '<div class="ed-chips">' + Object.entries(list).map(([k, l]) => '<button type="button" data-' + attr + '="' + esc(k) + '"' + (k === on ? ' class="is-on"' : '') + '>' + esc(l) + '</button>').join('') + '</div>';
    const subtabs = (list) => '<div class="ed-subs" role="tablist">' + Object.entries(list).map(([k, l]) => '<button type="button" role="tab" data-sub="' + k + '"' + (subs[P.tab] === k ? ' class="is-on" aria-selected="true"' : '') + '>' + esc(l) + '</button>').join('') + '</div>';
    const target = (html) => '<div class="ed-target">' + html + '</div>';
    const onWhat = (name) => target(ic('crosshair') + '<span>On <b>' + esc(name) + '</b></span>');
    const each = (sel, fn) => box.querySelectorAll(sel).forEach(fn);
    const on = (sel, fn) => {
        const el = box.querySelector(sel);
        if (el) el.onclick = fn;
        return el;
    };

    /** Plays a stretch of the video, to show what was just put on. */
    P.playFor = function (from, secs) {
        E.pause();
        E.seek(Math.max(0, from));
        E.play(from + secs);
    };

    const isPic = (item) => !!item && (item.type === 'video' || item.type === 'image');
    function mainHere() {
        const track = E.main(), item = track.items.find((i) => R.isActive(i, Math.min(st.time, E.length() - 0.001)));
        return item ? { item, track } : null;
    }
    /** The cut a transition goes on: before the selected main clip, else the nearest one. */
    P.cutTarget = function () {
        const list = E.main().items;
        if (list.length < 2) return null;
        const f = E.selected(), i = f ? list.indexOf(f.item) : -1;
        if (i > 0) return { item: list[i], index: i };
        let best = 1;
        for (let k = 1; k < list.length; k++) if (Math.abs(list[k].start - st.time) < Math.abs(list[best].start - st.time)) best = k;
        return { item: list[best], index: best };
    };

    function shrink(src, most) {
        const k = Math.min(1, most / Math.max(src.w, src.h)), c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(src.w * k));
        c.height = Math.max(1, Math.round(src.h * k));
        c.getContext('2d').drawImage(src.el, 0, 0, c.width, c.height);
        return { el: c, w: c.width, h: c.height };
    }
    /** The clip's own picture for the previews, else a made-up one. */
    P.sourceOf = function (item) {
        try {
            if (item && item.type === 'video') {
                const p = E.players.get(item.id);
                if (p && p.el.readyState >= 2 && p.el.videoWidth) return shrink({ el: p.el, w: p.el.videoWidth, h: p.el.videoHeight }, 320);
                const s = M.has(item.mediaId) ? M.shot(item.mediaId, item.in, 1) : null;
                if (s) return { el: s, w: s.width, h: s.height };
            }
            if (item && item.type === 'image' && M.has(item.mediaId)) {
                const p = M.pictureAt(item.mediaId, 0);
                if (p) return shrink(p, 320);
            }
            if (E.length() > 0 && mainHere()) return shrink({ el: E.canvas(), w: E.canvas().width, h: E.canvas().height }, 320);
        } catch (e) { /* the made-up one */ }
        return R.fx.sample('a', 240, 150);
    };

    // ------------------------------------------------------------------
    // Media
    // ------------------------------------------------------------------

    function media() {
        const list = Array.from(M.items.values()), used = E.usedMedia();
        box.innerHTML = '<h2>Media</h2><button type="button" class="ed-btn is-main is-wide" id="edAdd">' + ic('plus') + 'Add videos, pictures, sounds</button>'
            + '<p class="ed-hint">Or drop files here or on the timeline. They stay on your computer.</p>'
            + (C.brand && C.brand.logoUrl ? '<button type="button" class="ed-btn is-wide" id="edLogo">' + ic('badge-check') + 'Add my logo</button>' : '')
            + (list.length ? '<div class="ed-media">' + list.map((m) => '<div class="ed-m' + (m.missing ? ' is-missing' : '') + '" draggable="' + (!m.missing) + '" data-m="' + m.id + '">'
                + '<div class="pic"' + (m.thumb ? ' style="background-image:url(&quot;' + esc(m.thumb) + '&quot;)"' : '') + '>' + (m.thumb ? '' : ic(m.kind === 'audio' ? 'music' : m.kind === 'image' ? 'image' : 'film'))
                + (m.duration ? '<i>' + Studio.time(m.duration) + '</i>' : '') + (used.has(m.id) ? '<em title="In the video">' + ic('check') + '</em>' : '') + '</div>'
                + '<div class="nm" title="' + esc(m.name) + '">' + esc(m.name) + '</div>'
                + (m.missing ? '<button type="button" data-do="find">' + ic('folder-search') + 'Find it</button>'
                    : '<div class="bts"><button type="button" data-do="add" title="' + (m.kind === 'audio' ? 'Put it at the playhead' : 'Put it at the end of the main video') + '">' + ic('plus') + 'Add</button>'
                        + (m.kind !== 'audio' ? '<button type="button" data-do="over" title="Lay it on top of the video, at the playhead">' + ic('layers') + 'On top</button>' : '')
                        + (used.has(m.id) ? '' : '<button type="button" class="x" data-do="gone" title="Take it out of this list">' + ic('x') + '</button>') + '</div>') + '</div>').join('') + '</div>'
                : '<div class="ed-none">' + ic('film') + '<p>Nothing here yet.</p></div>');
        on('#edAdd', () => ui.pick('any'));
        on('#edLogo', () => ui.logo());
        each('[data-m]', (el) => {
            const id = el.getAttribute('data-m');
            el.addEventListener('dragstart', (e) => {
                const m = M.items.get(id);
                ui.dragKind = m ? m.kind : null;
                e.dataTransfer.setData(E.DRAG_MEDIA, id);
                e.dataTransfer.effectAllowed = 'copy';
            });
            el.addEventListener('dragend', () => (ui.dragKind = null));
            el.onclick = (e) => {
                const b = e.target.closest('[data-do]'), act = b && b.getAttribute('data-do'), m = M.items.get(id);
                if (!m) return;
                if (act === 'find' || m.missing) return ui.relink(id);
                if (act === 'gone') {
                    M.remove(id);
                    E.dirty();
                    return media();
                }
                if (act === 'over') return E.main().items.length ? E.addMedia(id, { overlay: true }) : E.addMedia(id);
                if (act === 'add') return E.addMedia(id);
            };
            el.ondblclick = (e) => !e.target.closest('[data-do]') && !M.items.get(id).missing && E.addMedia(id);
        });
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    /** Ready-made looks for a text (R.VARIANTS follow the brand look; the others are their own). */
    const TEXTS = P.TEXTS = [
        { group: 'In your brand look' },
        { name: 'Big title', variant: 'title', body: 'Your *title*' },
        { name: 'Name tag', variant: 'lower' },
        { name: 'Caption', variant: 'caption', body: 'What is being said' },
        { name: 'Speech bubble', variant: 'bubble', body: 'Hello!' },
        { name: 'Fact card', variant: 'trivia' },
        { group: 'Titles' },
        { name: 'Clean', body: 'Clean title', text: { size: 1.6, font: 'Poppins', weight: 700, color: '#ffffff', fxShadow: 'soft' } },
        { name: 'Headline', body: 'Big *headline*', text: { size: 2.1, font: 'Anton', upper: true, color: '#ffffff', hl: '#ffd60a', ls: 0.01, fxShadow: 'soft' } },
        { name: 'Outline', body: 'Outline', text: { size: 2, font: 'Archivo Black', color: '#ffffff', stroke: '#111827', strokeW: 0.6 } },
        { name: 'Movie', body: 'The beginning', text: { size: 1.7, font: 'Bebas Neue', color: '#ffffff', ls: 0.22, upper: true }, tanim: { in: 'letters-blur', inDur: 1.4, out: 'letters-fade', outDur: 0.6, speed: 1, amount: 1 } },
        { name: 'Elegant', body: 'An *elegant* title', text: { size: 1.6, font: 'Playfair Display', weight: 600, italic: true, color: '#fffaf0', hl: '#e2b857', fxShadow: 'soft' } },
        { name: 'Neon', body: 'Neon light', text: { size: 1.7, font: 'Righteous', color: '#7df9ff', fxShadow: 'glow', shadowColor: '#00b8ff' }, loop: { type: 'flicker', speed: 0.6, amount: 0.4 } },
        { name: 'Pop', body: 'POP!', text: { size: 2.2, font: 'Lilita One', color: '#ffe14d', stroke: '#e11d74', strokeW: 0.7, fxShadow: 'hard', shadowColor: '#5b0f3a' }, enter: { type: 'elastic', dur: 0.8 } },
        { name: 'Comic', body: 'Boom!', text: { size: 2.2, font: 'Bangers', color: '#ffffff', hl: '#ffd60a', stroke: '#111111', strokeW: 0.55, fxShadow: 'hard', shadowColor: '#ef4444', ls: 0.03 }, enter: { type: 'punch', dur: 0.4 } },
        { name: 'Handwritten', body: 'With love', text: { size: 2, font: 'Caveat', weight: 700, color: '#ffffff', fxShadow: 'soft' }, tanim: { in: 'typewriter', inDur: 1.2, out: 'none', outDur: 0.5, speed: 1, amount: 1 } },
        { name: 'Script', body: 'Beautiful', text: { size: 1.8, font: 'Pacifico', color: '#ffffff', fxShadow: 'soft' } },
        { name: 'Marker', body: 'Do not miss it', text: { size: 1.6, font: 'Permanent Marker', color: '#ffffff', fxShadow: 'soft' } },
        { name: 'Retro game', body: 'LEVEL UP', text: { size: 1.1, font: 'Press Start 2P', color: '#a3ff12', fxShadow: 'hard', shadowColor: '#14532d' }, tanim: { in: 'typewriter', inDur: 1, out: 'none', outDur: 0.5, speed: 1, amount: 1 } },
        { name: 'Gold', body: 'Golden', text: { size: 1.9, font: 'Abril Fatface', color: '#f6d365', fxShadow: 'hard', shadowColor: '#7a4a00' } },
        { group: 'With a background' },
        { name: 'Strip', body: 'On a dark strip', text: { size: 1.1, font: 'Inter', weight: 700, color: '#ffffff', bg: '#1c1d16', bgA: 0.85, bgMode: 'lines', radius: 0.16 } },
        { name: 'Highlighter', body: 'Highlighted text', text: { size: 1.2, font: 'Inter', weight: 800, color: '#111111', bg: '#ffe600', bgMode: 'lines', radius: 0.04, pad: 0.22 } },
        { name: 'Label', body: 'NEW', text: { size: 1.1, font: 'Poppins', weight: 800, color: '#ffffff', bg: '#ef4444', radius: 0.5, pad: 0.42, ls: 0.06 }, enter: { type: 'pop', dur: 0.4 } },
        { name: 'White card', body: 'On a white card', text: { size: 1.1, font: 'Poppins', weight: 700, color: '#1c1d16', bg: '#ffffff', radius: 0.3, pad: 0.5 } },
        { name: 'Breaking news', body: 'Breaking news', text: { size: 1.2, font: 'Oswald', weight: 700, color: '#ffffff', bg: '#b91c1c', bgMode: 'lines', radius: 0, upper: true }, box: { x: 0.32, y: 0.84, w: 0.56 }, enter: { type: 'wipe', dur: 0.5 }, align: 'left' },
        { group: 'Captions' },
        { name: 'Bold caption', body: 'Say it *loud*', box: { x: 0.5, y: 0.82, w: 0.86 }, len: 3, text: { size: 1.1, font: 'Montserrat', weight: 800, color: '#ffffff', hl: '#22d3ee', stroke: '#000000', strokeW: 0.4 } },
        { name: 'Yellow caption', body: 'Easy to read', box: { x: 0.5, y: 0.84, w: 0.86 }, len: 3, text: { size: 1, font: 'Inter', weight: 700, color: '#ffeb3b', stroke: '#000000', strokeW: 0.35 } },
        { name: 'Boxed caption', body: 'What is being said', box: { x: 0.5, y: 0.86, w: 0.86 }, len: 3, text: { size: 0.85, font: 'Inter', weight: 600, color: '#ffffff', bg: '#000000', bgA: 0.72, bgMode: 'lines', radius: 0.12, pad: 0.28 } },
        { name: 'Word by word', body: 'One word at a time', box: { x: 0.5, y: 0.8, w: 0.86 }, len: 4, text: { size: 1.2, font: 'Montserrat', weight: 800, color: '#ffffff', stroke: '#000000', strokeW: 0.4 }, tanim: { in: 'words-pop', inDur: 1.6, out: 'none', outDur: 0.5, speed: 1, amount: 1 } },
    ];
    TEXTS.forEach((p) => p.align && (p.text.align = p.align));

    /** A text as it will look, on a small picture. */
    function paintText(g, c, item, t) {
        const W = 1280, H = Math.round((1280 * c.height) / c.width);
        g.setTransform(c.width / W, 0, 0, c.height / H, 0, 0);
        g.clearRect(0, 0, W, H);
        const id = st.p ? st.p.themeId : null;
        R.drawText(g, item, t, { width: W, height: H, themeId: id }, { theme: E.theme, logo: () => null, bounds: null });
    }
    function sampleText(p) {
        const v = p.variant || 'free';
        const body = p.body || (v === 'lower' ? 'What you do' : 'Did you know? *This!*');
        return {
            id: 'tp', type: 'text', start: 0, in: 0, out: 4, speed: 1, box: { x: 0.5, y: 0.5, w: v === 'lower' ? 0.7 : 0.92, rot: 0 },
            enter: p.enter, tanim: p.tanim, loop: p.loop,
            text: Object.assign({ variant: v, themeId: st.p.themeId, label: v === 'lower' ? 'Your name' : v === 'trivia' ? 'FACT' : '', body }, p.text, { size: (v === 'free' ? 1.5 : 1.3) * ((p.text && p.text.size) || 1) }),
        };
    }

    function text() {
        const sub = subs.text;
        let html = '<h2>Text</h2>' + subtabs({ styles: 'Styles', letters: 'Animate', subtitles: 'Subtitles' });
        if (sub === 'styles') {
            const themes = C.themes.map((t) => '<option value="' + t.id + '"' + (Number(st.p.themeId) === Number(t.id) ? ' selected' : '') + '>' + esc(t.name) + '</option>').join('');
            html += '<button type="button" class="ed-btn is-main is-wide" id="edText">' + ic('type') + 'Add a text</button>'
                + TEXTS.map((p, i) => (p.group ? (i ? '</div>' : '') + '<h3>' + esc(p.group) + '</h3>' + (i ? '' : '<label class="ed-row">Look<select id="edTheme">' + themes + '</select></label>') + '<div class="ed-grid is-two">' : tile('text', i, p.name, 200, 112, ' is-dark'))).join('') + '</div>';
        } else if (sub === 'letters') {
            const f = E.selected(), it = f && R.textAnimates(f.item) ? f.item : null;
            html += (it ? onWhat(E.nameOf(it)) : target(ic('info') + '<span>Click one to add a title that moves like that, or select a text first.</span>'))
                + [['in', 'Letters come in', R.TEXT_IN], ['loop', 'While it is there', R.TEXT_LOOP], ['out', 'Letters go', R.TEXT_OUT]].map(([k, l, list]) => '<h3>' + l + '</h3><div class="ed-grid is-two">'
                    + Object.keys(list).map((v) => tile('letters', [k, v], list[v], 200, 84, ' is-dark')).join('') + '</div>').join('');
        } else {
            html += '<p class="ed-hint">Have subtitles already (from YouTube, a transcript app or a translator)? Open the file: every line goes where it is said, all in the same look.</p>'
                + '<button type="button" class="ed-btn is-main is-wide" id="edSrt">' + ic('captions') + 'Open an .srt or .vtt file</button>'
                + '<h3>Or type them</h3><p class="ed-hint">Play the video, stop where someone speaks, and add a caption. Copy one and paste it (Ctrl C, Ctrl V) to keep its look.</p>'
                + '<button type="button" class="ed-btn is-wide" id="edCap">' + ic('plus') + 'Add a caption here</button>';
        }
        box.innerHTML = html;
        on('#edText', () => P.use({ k: 'text', v: TEXTS.findIndex((p) => p.name === 'Clean') }));
        on('#edCap', () => P.use({ k: 'text', v: TEXTS.findIndex((p) => p.name === 'Boxed caption') }));
        on('#edSrt', () => ui.subtitles());
        const theme = box.querySelector('#edTheme');
        if (theme) {
            theme.onchange = () => {
                const id = Number(theme.value);
                E.change(() => {
                    st.p.themeId = id;
                    // the texts in the old brand look go along
                    st.p.tracks.forEach((t) => t.items.forEach((i) => i.type === 'text' && i.text.variant !== 'free' && (i.text.themeId = id)));
                });
                E.fontsReady().then(() => P.tab === 'text' && text());
            };
        }
        each('[data-use]', (el) => {
            const { k, v } = JSON.parse(el.getAttribute('data-use'));
            if (k === 'text') {
                const p = TEXTS[v], item = sampleText(p);
                live(el, (g, t, c) => paintText(g, c, item, t % 3), 1.9);
                if (p.text && p.text.font) E.loadFont(p.text.font).then(() => el.isConnected && el._still());
            } else {
                const ta = { inDur: v[1] === 'karaoke' ? 2 : 1, outDur: 1, speed: 1, amount: 1 };
                ta[v[0]] = v[1];
                const item = { id: 'ta', type: 'text', start: 0, in: 0, out: 3, speed: 1, box: { x: 0.5, y: 0.5, w: 0.96, rot: 0 }, text: { variant: 'free', font: 'Poppins', weight: 700, size: 2, color: '#ffffff', hl: '#ffd60a', body: 'Hello *there*' }, tanim: ta };
                live(el, (g, t, c) => paintText(g, c, item, v[0] === 'in' ? t % 2.6 : v[0] === 'out' ? 1.4 + (t % 1.9) : t), v[0] === 'in' ? 0.55 : v[0] === 'out' ? 2.4 : 0.8);
            }
        });
    }

    function letters(kind, k) {
        let f = E.selected();
        if (!f || !R.textAnimates(f.item)) f = E.find(E.addText(TEXTS.find((p) => p.name === 'Clean')).id);
        const it = f.item;
        E.change(() => {
            it.tanim = Object.assign({ inDur: 1, outDur: 0.6, speed: 1, amount: 1 }, it.tanim, { [kind]: k });
            if (k === 'karaoke') it.tanim.inDur = Math.max(1, Math.round(R.len(it) * 7) / 10);
            // the whole text's own entrance makes way for the letters
            if (kind === 'in' && k !== 'none') it.enter = { type: 'none', dur: 0.5 };
            if (kind === 'out' && k !== 'none') it.exit = { type: 'none', dur: 0.4 };
        });
        if (kind === 'out') P.playFor(R.end(it) - (it.tanim.outDur || 0.6) - 0.8, (it.tanim.outDur || 0.6) + 0.8);
        else P.playFor(it.start, Math.min(kind === 'in' ? (it.tanim.inDur || 1) + 1 : 3, R.len(it)));
    }

    // ------------------------------------------------------------------
    // Elements: stickers, emoji, shapes, areas, frames, occasions
    // ------------------------------------------------------------------

    let occasion = null, occasionCat = 'soon';
    function elements() {
        const sub = subs.elements;
        let html = '<h2>Elements</h2>' + subtabs({ stickers: 'Stickers', emoji: 'Emoji', shapes: 'Shapes', areas: 'Blur & hide', frames: 'Frames', occasions: 'Occasions' });
        if (sub === 'stickers') {
            const cats = {};
            Object.keys(R.STICKERS).filter((k) => k !== 'emoji').forEach((k) => (cats[R.STICKERS[k].cat] = cats[R.STICKERS[k].cat] || []).push(k));
            const order = ['badge', ...Object.keys(R.STICKER_CATS).filter((k) => k !== 'badge')];
            html += order.filter((c) => cats[c]).map((c) => '<h3>' + esc(R.STICKER_CATS[c]) + '</h3><div class="ed-grid is-three">' + cats[c].map((k) => tile('sticker', { key: k }, R.STICKERS[k].label, 110, 96)).join('') + '</div>').join('');
        } else if (sub === 'emoji') {
            html += '<label class="ed-row">Any emoji<input id="edEmoji" maxlength="16" placeholder="Type or paste one, then Enter"></label>'
                + Object.entries(R.EMOJI_SETS).map(([n, l]) => '<h3>' + esc(n) + '</h3><div class="ed-emoji">' + l.map((e) => '<button type="button" draggable="true" data-use="' + esc(JSON.stringify({ k: 'sticker', v: { key: 'emoji', text: e } })) + '">' + e + '</button>').join('') + '</div>').join('');
        } else if (sub === 'shapes') {
            const lines = Object.keys(R.SHAPES).filter((k) => R.SHAPES[k].line), special = Object.keys(R.SHAPES).filter((k) => R.SHAPES[k].special || k === 'highlight');
            const plain = Object.keys(R.SHAPES).filter((k) => !lines.includes(k) && !special.includes(k));
            const grid = (l) => '<div class="ed-grid is-three">' + l.map((k) => tile('shape', k, R.SHAPES[k].label, 110, 84, ' is-dark')).join('') + '</div>';
            html += '<h3>Arrows and lines</h3>' + grid(lines) + '<h3>Helpful</h3>' + grid(special) + '<h3>Shapes</h3>' + grid(plain);
        } else if (sub === 'areas') {
            const icons = { blur: 'scan-eye', pixelate: 'grid-3x3', solid: 'square', spot: 'spotlight', focus: 'focus', magnify: 'zoom-in' };
            html += '<p class="ed-hint">Pick one, then drag its box over the part of the picture. It hides for as long as its bar is on the timeline.</p><div class="ed-list">'
                + Object.entries(R.layers.KINDS).map(([k, d]) => '<button type="button" draggable="true" data-use="' + esc(JSON.stringify({ k: 'area', v: k })) + '">' + ic(icons[k]) + '<span><b>' + esc(d.label) + '</b><small>' + esc(d.hint) + '</small></span></button>').join('') + '</div>'
                + '<p class="ed-hint">When what is hidden moves: put the box on it, press <b>Add a keyframe</b> on the right, go on a little, move the box again. It follows from one to the next.</p>';
        } else if (sub === 'frames') {
            const cats = {};
            Object.keys(R.FRAMES).forEach((k) => (cats[R.FRAMES[k].cat] = cats[R.FRAMES[k].cat] || []).push(k));
            const order = ['basic', ...Object.keys(R.FRAME_CATS).filter((k) => k !== 'basic')];
            const tall = st.p.height > st.p.width;
            html += order.filter((c) => cats[c]).map((c) => '<h3>' + esc(R.FRAME_CATS[c]) + '</h3><div class="ed-grid is-two">' + cats[c].map((k) => tile('frame', k, R.FRAMES[k].label, tall ? 108 : 200, tall ? 192 : 112)).join('') + '</div>').join('');
        } else {
            const tall = st.p.height > st.p.width;
            html += chips('occ-cat', R.OCCASION_CATS, occasionCat) + '<div id="edOcc"></div><div class="ed-grid is-two">' + R.occasionsSorted(occasionCat).map(({ o, w }) => '<button type="button" class="ed-tile" data-occ="' + o.key + '"><canvas width="' + (tall ? 108 : 200) + '" height="' + (tall ? 192 : 112) + '"></canvas><span>' + esc(o.name) + '<small>' + esc(w ? w.text : 'Any day') + '</small></span></button>').join('') + '</div>';
        }
        box.innerHTML = html;
        const src = sub === 'frames' || sub === 'occasions' ? P.sourceOf((mainHere() || {}).item) : null;
        each('[data-use]', (el) => {
            if (!el.querySelector('canvas')) return;
            const { k, v } = JSON.parse(el.getAttribute('data-use'));
            if (k === 'sticker') live(el, (g, t, c) => R.deco.paintSticker(g, v, c.width, c.height, t), 1.2);
            else if (k === 'frame') live(el, (g, t, c) => R.deco.paintFrame(g, v, c.width, c.height, t, src), 1.2);
            else if (k === 'shape') live(el, (g, t, c) => paintShape(g, c, v, t), 2);
        });
        const emoji = box.querySelector('#edEmoji');
        if (emoji) emoji.onkeydown = (e) => {
            if (e.key === 'Enter' && emoji.value.trim()) P.use({ k: 'sticker', v: { key: 'emoji', text: emoji.value.trim() } });
        };
        each('[data-occ-cat]', (b) => (b.onclick = () => {
            occasionCat = b.getAttribute('data-occ-cat');
            elements();
        }));
        each('[data-occ]', (el) => {
            const o = R.occasion(el.getAttribute('data-occ'));
            let pr = null;
            live(el, (g, t, c) => paintOccasion(g, (pr = pr || occasionProject(o, c.width, c.height, src)), t % 5), 1.8);
            el.onclick = () => {
                occasion = o.key;
                occasionCard(o, src);
                box.scrollTop = 0;
            };
        });
    }

    // ------------------------------------------------------------------
    // Promo: Sponsored by, Subscribe, a comment, moving words and more (studio-callouts.js), each in 20 looks
    // ------------------------------------------------------------------

    /** The promo card selected, if there is one. */
    const promoSelected = () => {
        const f = E.selected();
        return f && f.item.type === 'callout' && f.item.callout ? f.item : null;
    };
    let promoSeen = null;
    /** A card just selected shows its own kind's looks. */
    function promoFollow() {
        const sel = promoSelected();
        if (sel && sel.id !== promoSeen && R.CALLOUT_KINDS && R.CALLOUT_KINDS[sel.callout.kind]) subs.promo = sel.callout.kind;
        promoSeen = sel ? sel.id : null;
        return sel;
    }
    function promo() {
        const CO = R.callouts, kinds = R.CALLOUT_KINDS;
        if (!CO) return (box.innerHTML = '');
        promoFollow();
        if (!kinds[subs.promo]) subs.promo = 'sponsor';
        const kind = subs.promo, K = kinds[kind], sel = promoSelected(), mine = !!sel && sel.callout.kind === kind;
        box.innerHTML = '<h2>Promo</h2><div class="ed-chips is-big ed-kinds">' + Object.values(kinds).map((k) => '<button type="button" data-promo="' + k.key + '" aria-pressed="' + (k.key === kind) + '"' + (k.key === kind ? ' class="is-on"' : '') + '>' + ic(k.icon) + '<span>' + esc(k.label) + '</span></button>').join('') + '</div>'
            + '<h3>' + esc(K.label) + ': ' + R.CALLOUT_LOOKS.length + ' looks</h3>'
            + '<p class="ed-hint">' + (mine ? 'Click a look to give the selected one that look. Drag one onto the timeline to add another.' : 'Click a look to add it at the playhead, or drag it onto the timeline. Its words, picture, colours and what it does are on the right.') + '</p>'
            + '<div class="ed-grid is-two ed-promo">' + R.CALLOUT_LOOKS.map((l) => tile('callout', { kind, look: l.key }, l.label, 280, 124)).join('') + '</div>';
        each('[data-promo]', (b) => (b.onclick = () => {
            subs.promo = b.getAttribute('data-promo');
            P.draw();
        }));
        const shown = [];
        each('.ed-tile[data-use]', (el) => {
            const v = valueOf(el), c = CO.make(v.kind, v.look, C.brandName);
            live(el, (g, t, cv) => CO.paint(g, c, cv.width, cv.height, t), K.still);
            shown.push(el);
        });
        // the looks' fonts, then the tiles again with them
        const fams = new Set();
        R.CALLOUT_LOOKS.forEach((l) => CO.fonts({ kind, look: l.key }).forEach((x) => fams.add(x)));
        Promise.all(Array.from(fams).map(E.loadFont)).then(() => shown.forEach((el) => el.isConnected && el._still && el._still()));
        mark();
    }

    function paintShape(g, c, k, t) {
        const def = R.SHAPES[k], W = 540, H = (540 * c.height) / c.width;
        g.setTransform(c.width / W, 0, 0, c.height / H, 0, 0);
        g.clearRect(0, 0, W, H);
        let w = Math.min(0.74, def.w === 1 ? 0.8 : 0.74), h = (w * W) / def.ratio / H;
        if (h > 0.7) (w *= 0.7 / h, (h = 0.7));
        h = Math.max(h, 0.08);
        const s = { key: k, fill: def.fill || (def.line ? '#ff5c4d' : k === 'timer' ? '#1c1d16' : '#ffd43b'), stroke: '#ffffff', sw: def.line ? 26 : 0, radius: k === 'rect' ? 0.15 : 0.5 };
        if (def.line) s.drawIn = 0.7;
        R.layers.drawShape(g, { type: 'shape', start: 0, in: 0, out: 10, speed: 1, shape: s, box: { x: 0.5, y: 0.5, w, h, rot: 0 } }, def.special === 'progress' ? 3 + t : t, W, H, { bounds: null });
    }

    /** The layers of an occasion: { frame, fx, texts, sticker }. */
    function occasionItems(o, opt) {
        const tall = opt.tall, quiet = o.tone === 'quiet', brand = C.brandName || '', at = opt.at, len = opt.len, out = { frame: null, fx: null, texts: [], sticker: null };
        const base = () => ({ id: Studio.uid(), in: 0, speed: 1 });
        if (o.frame && R.FRAMES[o.frame]) {
            out.frame = Object.assign(base(), { type: 'frame', start: 0, out: opt.whole, whole: true, frame: { key: o.frame }, opacity: 1, fadeIn: 0.4, fadeOut: 0.4 });
            if (o.frameColors) out.frame.frame.colors = o.frameColors.slice();
        }
        if (o.fx && Object.keys(o.fx).length) out.fx = Object.assign(base(), { type: 'fx', start: 0, out: opt.whole, whole: true, fx: Object.assign({}, o.fx), fadeIn: 0.6, fadeOut: 0.6 });
        out.texts.push(Object.assign(base(), {
            type: 'text', start: at, out: len, box: { x: 0.5, y: tall ? 0.44 : 0.48, w: tall ? 0.86 : 0.7, rot: 0 }, enter: { type: 'none', dur: 0.5 }, exit: { type: 'none', dur: 0.4 }, sound: 'none',
            text: { variant: 'title', themeId: st.p.themeId, size: 1, label: opt.label !== undefined ? opt.label : R.occasionText(o, o.label, null, brand), body: opt.head !== undefined ? opt.head : R.occasionText(o, o.head, null, brand) },
            tanim: Object.assign({ inDur: quiet ? 1.6 : 1.1, out: quiet ? 'letters-fade' : 'letters-rise', outDur: 0.6, speed: 1, amount: 1 }, o.tanim || {}),
        }));
        if (o.sub) {
            out.texts.push(Object.assign(base(), {
                type: 'text', start: at + 0.6, out: Math.max(1, len - 0.6), box: { x: 0.5, y: tall ? 0.6 : 0.68, w: tall ? 0.8 : 0.6, rot: 0 }, enter: { type: 'none', dur: 0.5 }, exit: { type: 'none', dur: 0.4 }, sound: 'none',
                text: { variant: 'plain', themeId: st.p.themeId, size: 0.6, label: '', body: R.occasionText(o, o.sub, null, brand) }, tanim: { in: 'letters-fade', inDur: 1.2, out: 'letters-fade', outDur: 0.5 },
            }));
        }
        const first = (o.stickers || [])[0], s = first && (typeof first === 'string' ? { key: first } : JSON.parse(JSON.stringify(first))), def = s && R.STICKERS[s.key];
        if (def) {
            if (s.text) s.text = R.occasionText(o, s.text, null, brand);
            const ar = def.ar || 1, w = Math.min((tall ? 0.24 : 0.15) * Math.max(1, Math.min(2.2, ar)), ((tall ? 0.15 : 0.22) * ar) / opt.aspect);
            out.sticker = Object.assign(base(), { type: 'sticker', start: at, out: len, sticker: s, box: { x: 0.5, y: tall ? 0.25 : 0.22, w, rot: 0 }, enter: { type: quiet ? 'fade' : 'pop', dur: quiet ? 0.8 : 0.5 }, exit: { type: 'fade', dur: 0.4 }, sound: 'none' });
            if (!quiet) out.sticker.loop = { type: 'float', speed: 1, amount: 0.6 };
        }
        return out;
    }
    function occasionProject(o, w, h, src, words) {
        const made = occasionItems(o, Object.assign({ tall: h > w, aspect: w / h, at: 0, len: 5, whole: 5 }, words));
        const over = (items) => ({ id: Studio.uid('t'), type: 'overlay', items });
        return {
            p: { width: w, height: h, fps: 30, background: '#000000', themeId: st.p.themeId, tracks: [over(made.texts), over(made.sticker ? [made.sticker] : []), over(made.fx ? [made.fx] : []), over(made.frame ? [made.frame] : []), { id: 'pm', type: 'main', items: [{ id: 'pbg', type: 'image', start: 0, in: 0, out: 5, speed: 1, fit: 'cover' }] }] },
            env: { getSource: (i) => (i.id === 'pbg' ? src : null), theme: E.theme, logo: () => null, bounds: null },
        };
    }
    const paintOccasion = (g, pr, t) => R.renderFrame(g, pr.p, t, pr.env);

    function occasionCard(o, src) {
        const card = box.querySelector('#edOcc'), brand = C.brandName || '', w = R.occasionWhen(o), tall = st.p.height > st.p.width;
        const fx = Object.keys(o.fx || {}).filter((k) => R.FX[k]).map((k) => R.FX[k].label).join(', ');
        card.innerHTML = '<div class="ed-card"><div class="ed-tile is-big"><canvas width="' + (tall ? 216 : 384) + '" height="' + (tall ? 384 : 216) + '"></canvas></div><b>' + esc(o.name) + '</b> <small>' + esc(w ? w.text : 'Any day') + '</small>'
            + (o.note ? '<p class="ed-hint">' + esc(o.note) + '</p>' : '')
            + '<label class="ed-row">Greeting<input id="edOccHead" maxlength="120" value="' + esc(R.occasionText(o, o.head, null, brand)) + '"></label>'
            + '<label class="ed-row">Small line<input id="edOccLabel" maxlength="60" value="' + esc(R.occasionText(o, o.label, null, brand)) + '"></label>'
            + '<button type="button" class="ed-btn is-main is-wide" data-part="all">' + ic('party-popper') + 'Add it all</button><div class="ed-chips">'
            + (o.frame ? '<button type="button" data-part="frame">Only the frame</button>' : '') + (fx ? '<button type="button" data-part="fx">Only ' + esc(fx.toLowerCase()) + '</button>' : '') + '<button type="button" data-part="greeting">Only the greeting</button></div></div>';
        const words = () => ({ head: card.querySelector('#edOccHead').value, label: card.querySelector('#edOccLabel').value });
        const c = card.querySelector('canvas');
        let pr = occasionProject(o, c.width, c.height, src, words());
        live(card.querySelector('.ed-tile'), (g, t) => paintOccasion(g, pr, t % 5), 2.6);
        card.querySelectorAll('input').forEach((i) => (i.oninput = () => {
            pr = occasionProject(o, c.width, c.height, src, words());
            paintOccasion(c.getContext('2d'), pr, 2.6);
        }));
        card.querySelectorAll('[data-part]').forEach((b) => (b.onclick = () => {
            const part = b.getAttribute('data-part'), at = st.time >= E.length() - 0.5 ? 0 : st.time, whole = Math.max(E.length(), 5);
            const made = occasionItems(o, Object.assign({ tall, aspect: st.p.width / st.p.height, at, len: Math.min(5, Math.max(2, whole - at)), whole }, words()));
            const list = [part === 'all' || part === 'frame' ? made.frame : null, part === 'all' || part === 'fx' ? made.fx : null, part === 'all' ? made.sticker : null, ...(part === 'all' || part === 'greeting' ? made.texts : [])].filter(Boolean);
            if (!list.length) return;
            E.change(() => {
                list.forEach((i) => E.trackFor(i).items.push(i));
                st.sel = list[list.length - 1].id;
                st.also.clear();
            });
            E.fontsReady();
            toast('success', part === 'all' ? o.name + ' is on. One undo takes all of it off.' : 'Added.');
            P.playFor(part === 'frame' || part === 'fx' ? 0 : at, 4);
        }));
    }

    // ------------------------------------------------------------------
    // Filters
    // ------------------------------------------------------------------

    E.cubes = [];
    /** The filter files opened before (kept in this browser). */
    E.loadCubes = async function () {
        const list = (await Studio.Store.get('kv', 'cubes').catch(() => null)) || [];
        for (const c of list) {
            const data = await Studio.Store.get('kv', 'cube-' + c.id).catch(() => null);
            if (data) R.CUBES.set(c.id, data);
        }
        E.cubes = list.filter((c) => R.CUBES.has(c.id));
        E.redraw();
    };
    async function openCube() {
        const el = document.createElement('input');
        el.type = 'file';
        el.accept = '.cube';
        el.onchange = async () => {
            const f = el.files[0];
            if (!f) return;
            try {
                if (f.size > 40e6) throw new Error('This filter file is too big.');
                const cube = R.parseCube(await f.text()), id = Studio.uid('c');
                R.CUBES.set(id, cube);
                E.cubes.push({ id, name: f.name.replace(/\.cube$/i, '') });
                await Studio.Store.put('kv', 'cube-' + id, cube).catch(() => null);
                await Studio.Store.put('kv', 'cubes', E.cubes).catch(() => null);
                if (filterContext().span) P.use({ k: 'cube', v: id });
                filters();
            } catch (e) {
                toast('error', e.message);
            }
        };
        el.click();
    }

    /**
     * Where a filter goes: as for an effect (fxContext), but with nothing selected the main clip at the playhead.
     */
    function filterContext() {
        const c = fxContext();
        if (c.span) return c;
        const m = mainHere();
        return m ? { clip: m, layer: null, span: { start: m.item.start, len: R.len(m.item) } } : c;
    }
    const ownFilter = (i) => !!((i.look && i.look !== 'none' && R.LOOKS[i.look]) || (i.lut && i.lut.id));
    /** The filter layers there: the selected one, else those made for the clip, over it. */
    function filterLayers(c) {
        if (c.layer && E.isFilter(c.layer)) return [c.layer];
        return c.clip ? E.fxOver(c.clip.item).filter(E.isFilter) : [];
    }
    /** What holds the filter there now: a filter layer, the clip itself (an older edit) or the selected layer; or null. */
    function filterNow(c) {
        const l = filterLayers(c)[0];
        if (l) return l;
        if (c.clip && ownFilter(c.clip.item)) return c.clip.item;
        return c.layer && ownFilter(c.layer) ? c.layer : null;
    }
    const filterProps = (k, v) => (k === 'cube' ? { look: 'none', lut: { id: v, amount: 1 } } : { look: v, lookAmount: 1 });
    const filterName = (i) => (i.lut && i.lut.id && (!i.look || i.look === 'none') ? ((E.cubes || []).find((x) => x.id === i.lut.id) || { name: 'Filter file' }).name : (R.LOOKS[i.look] || { label: 'None' }).label);

    function filters() {
        const c = filterContext(), now = filterNow(c), cat = subs.filters;
        const cats = Object.assign({ all: 'All' }, R.LOOK_CATS, { brand: 'Brand', mine: 'My files' });
        const list = Object.keys(R.LOOKS).filter((k) => k === 'none' || (cat === 'all' ? true : cat === 'brand' ? /^(brand|duo)/.test(k) : R.LOOKS[k].cat === cat));
        const amount = now ? (now.lut && now.lut.id && (!now.look || now.look === 'none') ? now.lut.amount : now.lookAmount) : 1;
        const sel = E.selected();
        box.innerHTML = '<h2>Filters</h2>'
            + (c.clip ? target(ic('crosshair') + '<span>Only on <b>' + esc(E.nameOf(c.clip.item)) + '</b>' + (sel ? '' : ' (at the playhead)') + ': the filter is a layer over it, on the timeline.</span>')
                : c.layer && E.isFilter(c.layer) ? target(ic('palette') + '<span>Changes the filter layer <b>' + esc(E.nameOf(c.layer)) + '</b>.</span>')
                    : c.span ? target(ic('layers') + '<span>A layer over everything under it, at the time of <b>' + esc(E.nameOf(sel.item)) + '</b>.</span>')
                        : target(ic('info') + '<span>Put the playhead on the video, or select a clip.</span>'))
            + '<label class="ed-slide">Strength<output></output><input type="range" id="edLook" min="0" max="1" step="0.01" value="' + (amount === undefined ? 1 : amount) + '"' + (now ? '' : ' disabled') + '></label>'
            + '<button type="button" class="ed-btn is-wide" id="edLookTop">' + ic('layers') + 'On the whole video</button>'
            + chips('cat', cats, cat)
            + (cat === 'mine' ? '<p class="ed-hint">Filter files (.cube LUTs) from other editors or bought packs work here too.</p><button type="button" class="ed-btn is-wide" id="edCube">' + ic('plus') + 'Open a .cube file</button><div class="ed-grid is-three">' + E.cubes.map((x) => tile('cube', x.id, x.name, 120, 80)).join('') + '</div>'
                : '<div class="ed-grid is-three">' + list.map((k) => tile('look', k, R.LOOKS[k].label, 120, 80)).join('') + '</div>')
            + '<p class="ed-hint">Click again, or Original, to take it off. Move or stretch the layer on the timeline to change when. Light, colours and sharpness by hand: <b>Colour</b>, on the right.</p>';
        const src = P.sourceOf((c.clip || mainHere() || {}).item);
        each('[data-use]', (el) => {
            const { k, v } = JSON.parse(el.getAttribute('data-use'));
            el._still = () => {
                const cv = el.querySelector('canvas');
                R.fx.paint(cv.getContext('2d'), src, k === 'cube' ? { lut: { id: v, amount: 1 } } : { look: v, lookAmount: 1 }, cv.width, cv.height, 0);
            };
            seen.observe(el);
        });
        each('[data-cat]', (b) => (b.onclick = () => {
            subs.filters = b.getAttribute('data-cat');
            filters();
        }));
        on('#edCube', openCube);
        const range = box.querySelector('#edLook'), out = box.querySelector('output');
        out.textContent = Math.round(range.value * 100) + '%';
        range.oninput = () => {
            const t = filterNow(filterContext());
            if (!t) return;
            E.begin();
            if (t.lut && t.lut.id && (!t.look || t.look === 'none')) t.lut.amount = Number(range.value);
            else t.lookAmount = Number(range.value);
            out.textContent = Math.round(range.value * 100) + '%';
            E.redraw();
        };
        range.onchange = () => E.commit();
        on('#edLookTop', () => {
            const t = filterNow(filterContext());
            E.addFx(t ? (t.lut && t.lut.id && (!t.look || t.look === 'none') ? { look: 'none', lut: Object.assign({}, t.lut) } : { look: t.look, lookAmount: t.lookAmount === undefined ? 1 : t.lookAmount }) : { look: 'cinematic', lookAmount: 1 }, true);
            toast('success', 'A filter layer covers the whole video. Drag its ends on the timeline to use it on a part.');
        });
        mark();
    }

    // ------------------------------------------------------------------
    // Effects
    // ------------------------------------------------------------------

    /**
     * Where an effect goes: { clip: the picture it is only for ({ item, track }) or null, layer: the selected
     * effect layer or null, span: { start, len } the time it takes, or null for 5 seconds at the playhead }.
     */
    function fxContext() {
        const f = E.selected();
        if (!f) return { clip: null, layer: null, span: null };
        const span = { start: f.item.start, len: R.len(f.item) };
        if (f.item.type === 'fx') return { clip: E.fxClip(f.item), layer: f.item, span };
        return { clip: isPic(f.item) ? f : null, layer: null, span };
    }
    /** What has this effect on in that place: the clip itself (an older edit) and the layers over it, or the layer. */
    function fxHolders(c, k) {
        const has = (i) => !!i.fx && Number(i.fx[k]) > 0;
        if (c.clip) {
            const clip = c.clip.item;
            return [clip, ...E.fxOf(clip).filter((l) => l.start < R.end(clip) - 1e-3 && R.end(l) > clip.start + 1e-3)].filter(has);
        }
        return c.layer && has(c.layer) ? [c.layer] : [];
    }

    function effects() {
        const c = fxContext(), sub = subs.effects;
        const keys = Object.keys(R.FX).filter((k) => (sub === 'falling') === (R.FX[k].group === 'particles'));
        const grid = (l) => '<div class="ed-grid is-three">' + l.map((k) => tile('fx', k, R.FX[k].label, 120, 80)).join('') + '</div>';
        let html = '<h2>Effects</h2>' + subtabs({ effects: 'Picture', falling: 'Falling & floating' })
            + (c.clip ? target(ic('crosshair') + '<span>Only on <b>' + esc(E.nameOf(c.clip.item)) + '</b>: each effect is a layer over it, on the timeline.</span>')
                : c.span ? target(ic('layers') + '<span>A layer over everything under it, at the time of <b>' + esc(E.nameOf(E.selected().item)) + '</b>.</span>')
                    : target(ic('layers') + '<span>Nothing is selected: it goes on a layer over the video, at the playhead.</span>'));
        if (sub === 'falling') html += Object.keys(R.SITUATIONS).map((s) => [s, keys.filter((k) => R.FX[k].sit === s)]).filter((x) => x[1].length).map(([s, l]) => '<h3>' + esc(R.SITUATIONS[s]) + '</h3>' + grid(l)).join('');
        else html += grid(keys);
        box.innerHTML = html + '<p class="ed-hint">Click again to take one off. How strong it is: on the right. Move or stretch the layer on the timeline to change when.</p>';
        const src = P.sourceOf((c.clip || mainHere() || {}).item);
        each('[data-use]', (el) => {
            const k = valueOf(el);
            live(el, (g, t, c) => R.fx.paint(g, src, { fx: { [k]: R.FX[k].def } }, c.width, c.height, t), 1.3);
        });
        mark();
    }

    // ------------------------------------------------------------------
    // Transitions
    // ------------------------------------------------------------------

    function transitions() {
        const cut = P.cutTarget(), tr = cut && cut.item.trans;
        box.innerHTML = '<h2>Transitions</h2>' + (cut ? target(ic('crosshair') + '<span>On the cut at <b>' + Studio.time(cut.item.start) + '</b>, into ' + esc(E.nameOf(cut.item)) + '</span>') : target(ic('info') + '<span>A transition goes between two clips. Cut the video in two (S), or add another clip.</span>'))
            + '<label class="ed-slide">Length<output></output><input type="range" id="edTr" min="0.2" max="2.5" step="0.05" value="' + (tr && tr.dur ? tr.dur : 0.6) + '"' + (tr ? '' : ' disabled') + '></label>'
            + '<button type="button" class="ed-btn is-wide" id="edTrAll">' + ic('copy') + 'The same on every cut</button>'
            + '<div class="ed-grid is-three">' + Object.keys(R.TRANSITIONS).map((k) => tile('trans', k, R.TRANSITIONS[k].label, 120, 80)).join('') + '</div>';
        each('[data-use]', (el) => {
            const k = valueOf(el);
            live(el, (g, t, c) => R.fx.paintTransition(g, k, Math.min(1, (t % 1.7) / 1.2), c.width, c.height), 0.6);
        });
        const range = box.querySelector('#edTr'), out = box.querySelector('output');
        out.textContent = seconds(range.value);
        range.oninput = () => {
            const c = P.cutTarget();
            if (!c || !c.item.trans) return;
            E.begin();
            c.item.trans.dur = Number(range.value);
            out.textContent = seconds(range.value);
            E.redraw();
        };
        range.onchange = () => E.commit();
        on('#edTrAll', () => {
            const c = P.cutTarget();
            if (!c) return;
            const t = c.item.trans;
            if (!t) return toast('info', 'Click a transition first.');
            E.change(() => E.main().items.forEach((i, n) => n && (i.trans = Object.assign({}, t))));
            toast('success', R.TRANSITIONS[t.type].label + ' is on every cut.');
        });
        mark();
    }

    // ------------------------------------------------------------------
    // Sound: music, effects, voice
    // ------------------------------------------------------------------

    const beats = { seeds: {}, playing: null, busy: null };
    function stopBeat() {
        if (beats.playing) {
            try {
                beats.playing.src.stop();
            } catch (e) { /* over already */ }
        }
        beats.playing = null;
        each('[data-beat].is-on', (b) => (b.classList.remove('is-on'), (b.querySelector('.go').innerHTML = ic('play'))));
    }
    const seedOf = (k) => (beats.seeds[k] = beats.seeds[k] || Math.floor(Math.random() * 1e9) + 1);

    function sound() {
        const sub = subs.sound;
        let html = '<h2>Sound</h2>' + subtabs({ music: 'Music', effects: 'Sounds', voice: 'Record voice' });
        if (sub === 'music') {
            html += '<button type="button" class="ed-btn is-wide" id="edSong">' + ic('folder-open') + 'Use a song from my computer</button><h3>Made for your video</h3>'
                + '<p class="ed-hint">Written here on the spot, a new tune every time: free to use anywhere, no copyright claims.</p><div class="ed-list">'
                + Studio.Beats.STYLES.map((s) => '<div class="ed-beat" data-beat="' + s.key + '"><button type="button" class="go" data-do="play" title="Listen">' + ic('play') + '</button><span><b>' + esc(s.name) + '</b><small>' + esc(s.about) + '</small></span><button type="button" data-do="new" title="Another tune in this style">' + ic('dices') + '</button><button type="button" class="ed-btn is-small" data-do="add">Use</button></div>').join('') + '</div>';
        } else if (sub === 'effects') {
            html += '<p class="ed-hint">Click to put one at the playhead.</p><div class="ed-chips is-big">' + Object.keys(Studio.SFX).map((k) => '<button type="button" draggable="true" data-use="' + esc(JSON.stringify({ k: 'sfx', v: k })) + '">' + ic('bell') + esc(Studio.SFX[k].label) + '</button>').join('') + '</div>'
                + '<button type="button" class="ed-btn is-wide" id="edSong">' + ic('folder-open') + 'A sound from my computer</button>'
                + (C.routes && C.routes.soundEditor ? '<a class="ed-btn is-wide" href="' + esc(C.routes.soundEditor) + '" target="_blank" rel="noopener">' + ic('audio-waveform') + 'Make your own sound</a>' : '')
                + (C.routes && C.routes.mySounds ? '<h3>My sounds</h3><p class="ed-hint">Saved to your library from the sound editor.</p><div class="ed-list" id="edMySounds"><p class="ed-hint">Loading…</p></div>' : '');
        } else {
            const V = E.voice, o = V.opts, rows = st.p.tracks.filter((t) => t.type === 'audio');
            html += '<p class="ed-hint">Talk over the video, to fill a part with your own words. Put the red line where your voice should start, then record.</p>'
                + '<h3>Put it on</h3><div class="ed-seg is-col" id="edVoTo"><button type="button" data-to="">' + ic('square-plus') + 'A new voice layer</button>'
                + rows.map((t) => '<button type="button" data-to="' + esc(t.id) + '"' + (t.locked ? ' disabled title="Locked"' : '') + '>' + ic(t.items.some((i) => i.role === 'voice') ? 'mic' : 'music') + esc(t.name) + '</button>').join('') + '</div>'
                + '<label class="ed-row">Microphone<select id="edMic"><option value="">The usual one</option></select></label>'
                + '<label class="ed-check"><input type="checkbox" id="edVoPlay"' + (o.play ? ' checked' : '') + '> Play the video while I talk</label>'
                + '<label class="ed-check is-sub"><input type="checkbox" id="edVoHear"' + (o.hear ? ' checked' : '') + (o.play ? '' : ' disabled') + '> Hear its sound too (with headphones)</label>'
                + '<label class="ed-check"><input type="checkbox" id="edVoMute"' + (o.mute ? ' checked' : '') + '> Mute the video’s own sound where I talk</label>'
                + '<div class="ed-meter"><i></i></div><button type="button" class="ed-btn is-red is-wide" id="edVo"></button><p class="ed-hint" id="edVoSay" role="status"></p>'
                + '<p class="ed-hint">Afterwards drag the voice clip to move it, and pull its ends to cut it shorter. <kbd>R</kbd> records and stops; <kbd>Esc</kbd> stops too.</p>';
        }
        box.innerHTML = html;
        on('#edSong', () => ui.pick('audio', { role: sub === 'music' ? 'music' : 'sound' }));
        each('[data-beat]', (el) => (el.onclick = (e) => {
            const b = e.target.closest('[data-do]'), k = el.getAttribute('data-beat');
            const act = b ? b.getAttribute('data-do') : 'play';
            if (act === 'new') {
                delete beats.seeds[k];
                return listen(el, k);
            }
            if (act === 'add') return addBeat(el, k);
            if (beats.playing && beats.playing.k === k) return stopBeat();
            listen(el, k);
        }));
        if (sub === 'voice') voice();
        if (sub === 'effects' && C.routes && C.routes.mySounds) mySounds();
    }

    /** Sound › Sounds › My sounds: the sounds saved to the library from the sound editor, put at the playhead. */
    let myPlayer = null;
    async function mySounds() {
        const el = box.querySelector('#edMySounds');
        let rows = [];
        try {
            rows = ((await Studio.get(C.routes.mySounds)) || {}).data || [];
        } catch (e) {
            if (el.isConnected) el.innerHTML = '<p class="ed-hint">' + esc(e.message) + '</p>';
            return;
        }
        if (!el.isConnected) return;
        el.innerHTML = rows.length
            ? rows.map((r) => '<div class="ed-beat" data-mysound="' + esc(r.id) + '"><button type="button" class="go" data-do="play" title="Listen">' + ic('play') + '</button><span><b>' + esc(String(r.name).replace(/\.[a-z0-9]{2,4}$/i, '')) + '</b><small>' + (r.duration ? Number(r.duration).toFixed(1) + ' s · ' : '') + esc(r.sizeLabel || '') + '</small></span><button type="button" class="ed-btn is-small" data-do="add">Use</button></div>').join('')
            : '<p class="ed-hint">None yet. Make one in the sound editor and press Save to My sounds.</p>';
        el.onclick = async (e) => {
            const row = e.target.closest('[data-mysound]'), b = e.target.closest('[data-do]');
            const r = row && rows.find((x) => String(x.id) === row.getAttribute('data-mysound'));
            if (!r) return;
            if (!b || b.getAttribute('data-do') === 'play') {
                const again = myPlayer && myPlayer.dataset.id === String(r.id) && !myPlayer.paused;
                if (myPlayer) myPlayer.pause();
                if (again) return;
                myPlayer = new Audio(r.url);
                myPlayer.dataset.id = String(r.id);
                myPlayer.play().catch(() => null);
                return;
            }
            if (b.disabled) return;
            b.disabled = true;
            try {
                const res = await fetch(r.url, { credentials: 'same-origin' });
                if (!res.ok) throw new Error('The sound could not be fetched (' + res.status + ').');
                const blob = await res.blob();
                await ui.files(Promise.resolve([{ file: new File([blob], r.name, { type: blob.type }), handle: null }]), (m) => (m.kind === 'audio' ? { role: 'sound' } : null));
            } catch (err) {
                toast('error', err.message);
            }
            b.disabled = false;
        };
    }
    async function listen(el, k) {
        stopBeat();
        const ctx = E.audioCtx(), job = {};
        beats.busy = job;
        if (ctx.state === 'suspended') ctx.resume();
        E.pause();
        const go = el.querySelector('.go');
        el.classList.add('is-on');
        go.innerHTML = ic('loader-circle', 'spin');
        try {
            const buffer = await Studio.Beats.render(k, 24, { seed: seedOf(k) });
            if (beats.busy !== job || !el.isConnected) return;
            const src = ctx.createBufferSource();
            src.buffer = buffer;
            src.connect(ctx.destination);
            src.onended = () => beats.playing && beats.playing.src === src && stopBeat();
            src.start();
            beats.playing = { k, src };
            go.innerHTML = ic('square');
        } catch (e) {
            stopBeat();
            toast('error', 'The music could not be made: ' + e.message);
        }
    }
    async function addBeat(el, k) {
        stopBeat();
        beats.busy = null;
        const b = el.querySelector('[data-do="add"]');
        if (b.disabled) return;
        b.disabled = true;
        b.innerHTML = ic('loader-circle', 'spin');
        try {
            // up to 3 minutes of its own; a longer video hears it again
            const len = E.length() || 60, style = Studio.Beats.STYLES.find((s) => s.key === k);
            const buffer = await Studio.Beats.render(k, Math.max(8, Math.min(180, len)), { seed: seedOf(k) });
            const { blob, ext } = await Studio.Beats.encode(buffer);
            const m = await M.add(new File([blob], style.name.replace(/\s*\/\s*/g, ', ') + ' music.' + ext, { type: blob.type }), null);
            const item = E.addSound({ id: Studio.uid(), type: 'audio', mediaId: m.id, start: 0, in: 0, out: m.duration, speed: 1, volume: 1 }, m, { role: 'music', time: 0 });
            if (len > m.duration + 1) E.repeatSound(item);
            delete beats.seeds[k]; // the next one is another tune
            ui.media();
            toast('success', 'The music is on, and gets softer while people talk. Change that on the right.');
        } catch (e) {
            toast('error', 'The music could not be made: ' + e.message);
        }
        b.disabled = false;
        b.textContent = 'Use';
    }

    /** Sound › Record voice: where it goes, the microphone, and the button (the recording itself is studio-voice.js). */
    function voice() {
        const V = E.voice;
        if (navigator.mediaDevices && navigator.mediaDevices.enumerateDevices) {
            navigator.mediaDevices.enumerateDevices().then((l) => {
                const sel = box.querySelector('#edMic');
                if (!sel) return;
                l.filter((d) => d.kind === 'audioinput' && d.deviceId && d.deviceId !== 'default').forEach((d, i) => sel.add(new Option(d.label || 'Microphone ' + (i + 1), d.deviceId)));
                sel.value = Array.from(sel.options).some((x) => x.value === V.opts.mic) ? V.opts.mic : '';
            }).catch(() => null);
        }
        box.querySelector('#edMic').onchange = (e) => V.setOpt('mic', e.target.value);
        box.querySelector('#edVoPlay').onchange = (e) => {
            V.setOpt('play', e.target.checked);
            box.querySelector('#edVoHear').disabled = !e.target.checked;
        };
        box.querySelector('#edVoHear').onchange = (e) => V.setOpt('hear', e.target.checked);
        box.querySelector('#edVoMute').onchange = (e) => V.setOpt('mute', e.target.checked);
        each('#edVoTo [data-to]', (b) => (b.onclick = () => V.arm(b.getAttribute('data-to') || null)));
        box.querySelector('#edVo').onclick = () => V.toggle();
        voiceShown();
    }
    /** The panel follows the recording. */
    function voiceShown() {
        const V = E.voice, go = box && box.querySelector('#edVo');
        if (!go) return;
        const live = V.live() || { count: 3, seconds: 0 }, on = V.state === 'counting' || V.state === 'recording';
        const face = on ? ic('square') + 'Stop' : V.state === 'saving' ? ic('loader-circle', 'spin') + 'Saving…' : '<i class="vo-dot"></i>Start recording';
        if (go.getAttribute('data-face') !== V.state) { // not written again while it is being clicked
            go.setAttribute('data-face', V.state);
            go.innerHTML = face;
        }
        go.disabled = V.state === 'saving';
        go.classList.toggle('is-red', !on);
        go.classList.toggle('is-stop', on);
        each('#edVoTo [data-to]', (b) => b.classList.toggle('is-on', (b.getAttribute('data-to') || null) === (V.track() ? V.target : null)));
        const say = box.querySelector('#edVoSay');
        const words = V.state === 'counting' ? 'Get ready: <b>' + live.count + '</b>'
            : V.state === 'recording' ? '<i class="ed-dot"></i> Recording ' + Studio.time(live.seconds || 0) + ' onto ' + esc(V.rowName())
                : V.state === 'saving' ? 'Putting your voice on the timeline…'
                    : V.state === 'armed' ? 'Ready: it starts at ' + Studio.time(st.time, true) + ' on ' + esc(V.rowName()) + '.'
                        : '';
        if (say.innerHTML !== words) say.innerHTML = words;
        const bar = box.querySelector('.ed-meter i');
        if (bar) bar.style.width = (on ? Math.round(Math.min(1, V.level * 1.6) * 100) : 0) + '%';
    }
    E.voice.on('change', () => {
        if (P.tab === 'sound' && subs.sound === 'voice') {
            // the rows to choose from may have changed (a new voice layer)
            if (keyNow() !== key) P.draw();
            else voiceShown();
        }
    });
    E.voice.on('tick', () => P.tab === 'sound' && subs.sound === 'voice' && voiceShown());

    // ------------------------------------------------------------------
    // Frame: the shape of the video, its background, guides
    // ------------------------------------------------------------------

    P.SHAPES = [
        { w: 1920, h: 1080, name: 'Wide 16:9', for: 'YouTube, Facebook, TV' }, { w: 1080, h: 1920, name: 'Tall 9:16', for: 'Reels, TikTok, Shorts, Stories' },
        { w: 1080, h: 1080, name: 'Square 1:1', for: 'Facebook and Instagram posts' }, { w: 1080, h: 1350, name: 'Portrait 4:5', for: 'Instagram and Facebook feed' },
        { w: 1440, h: 1080, name: 'Classic 4:3', for: 'Slides, older screens' }, { w: 2560, h: 1080, name: 'Cinema 21:9', for: 'Very wide' },
    ];
    function frame() {
        const G = E.guides, main = E.main().items.map((i) => E.media(i)).find((m) => m && m.width), short = Math.min(st.p.width, st.p.height);
        const same = (s) => Math.abs(s.w / s.h - st.p.width / st.p.height) < 0.01;
        box.innerHTML = '<h2>Frame</h2>'
            // another shape with everyone in view (studio-autoframe.js)
            + (Studio.AutoFrame && main ? '<button type="button" class="ed-btn is-wide ed-afgo" data-autoframe>' + ic('sparkles') + '<span><b>Auto reframe</b><small>Another shape, everyone still in view</small></span></button>' : '')
            + '<h3>Shape</h3><div class="ed-list">'
            + (main && !P.SHAPES.some((s) => Math.abs(s.w / s.h - main.width / main.height) < 0.01) ? '<button type="button" data-own class="' + (Math.abs(main.width / main.height - st.p.width / st.p.height) < 0.01 ? 'is-on' : '') + '">' + ic('film') + '<span><b>Like the video</b><small>' + main.width + ' × ' + main.height + '</small></span></button>' : '')
            + P.SHAPES.map((s, i) => '<button type="button" data-shape="' + i + '" class="' + (same(s) ? 'is-on' : '') + '"><i class="shape"><em style="aspect-ratio:' + s.w + '/' + s.h + '"></em></i><span><b>' + s.name + '</b><small>' + s.for + '</small></span></button>').join('') + '</div>'
            + '<label class="ed-row">Sharpness<select id="edPx">' + [[720, '720p'], [1080, '1080p (Full HD)'], [1440, '1440p (2K)'], [2160, '2160p (4K)']].map(([v, l]) => '<option value="' + v + '"' + (Math.abs(short - v) < 40 ? ' selected' : '') + '>' + l + '</option>').join('') + (![720, 1080, 1440, 2160].some((v) => Math.abs(short - v) < 40) ? '<option value="0" selected>' + st.p.width + ' × ' + st.p.height + '</option>' : '') + '</select></label>'
            + '<label class="ed-row">Frames a second<select id="edFps">' + [24, 25, 30, 50, 60].map((f) => '<option' + (st.p.fps === f ? ' selected' : '') + '>' + f + '</option>').join('') + '</select></label>'
            + '<h3>Clips that do not fill it</h3><div class="ed-seg" id="edFit">' + [['blur', 'Blurred edges'], ['cover', 'Fill (crop)'], ['contain', 'Plain edges']].map(([k, l]) => '<button type="button" data-v="' + k + '">' + l + '</button>').join('') + '</div>'
            + '<label class="ed-row">Background colour<input type="color" id="edBg" value="' + esc(/^#[0-9a-f]{6}$/i.test(st.p.background) ? st.p.background : '#000000') + '"></label>'
            + '<h3>Helping lines <small>(never in the video)</small></h3><label class="ed-row">Grid<select id="edGrid">' + [[0, 'Off'], [8, 'Large'], [12, 'Medium'], [24, 'Small']].map(([v, l]) => '<option value="' + v + '"' + (Number(G.grid) === v ? ' selected' : '') + '>' + l + '</option>').join('') + '</select></label>'
            + [['centre', 'Middle lines'], ['thirds', 'Thirds'], ['safe', 'Safe area'], ['snap', 'Stick to edges, lines and other layers']].map(([k, l]) => '<label class="ed-check"><input type="checkbox" data-guide="' + k + '"' + (G[k] ? ' checked' : '') + '> ' + l + '</label>').join('');
        const scale = (s, px) => {
            const k = px / Math.min(s.w, s.h);
            return [Math.round((s.w * k) / 2) * 2, Math.round((s.h * k) / 2) * 2];
        };
        const px = () => Number(box.querySelector('#edPx').value) || short;
        const redo = () => frame();
        on('[data-own]', () => (E.resize(...scale({ w: main.width, h: main.height }, px())), redo()));
        on('[data-autoframe]', () => Studio.AutoFrame.open());
        each('[data-shape]', (b) => (b.onclick = () => (E.resize(...scale(P.SHAPES[b.getAttribute('data-shape')], px())), redo())));
        box.querySelector('#edPx').onchange = () => (E.resize(...scale({ w: st.p.width, h: st.p.height }, px())), redo());
        box.querySelector('#edFps').onchange = (e) => E.change(() => (st.p.fps = Number(e.target.value)));
        each('#edFit [data-v]', (b) => (b.onclick = () => {
            const v = b.getAttribute('data-v');
            E.change(() => E.main().items.forEach((i) => {
                const m = E.media(i);
                if (!m || !m.width || Math.abs(m.width / m.height - st.p.width / st.p.height) > 0.02) i.fit = v;
            }));
        }));
        const bg = box.querySelector('#edBg');
        bg.oninput = () => (E.begin(), (st.p.background = bg.value), E.redraw());
        bg.onchange = () => E.commit();
        box.querySelector('#edGrid').onchange = (e) => E.setGuide('grid', Number(e.target.value));
        each('[data-guide]', (c) => (c.onchange = () => E.setGuide(c.getAttribute('data-guide'), c.checked)));
    }

    // ------------------------------------------------------------------
    // Using a tile
    // ------------------------------------------------------------------

    P.use = function (what, opts) {
        const { k, v } = typeof what === 'string' ? JSON.parse(what) : what;
        opts = opts || {};
        if (opts.time !== undefined && !opts.clip) E.seek(Math.min(opts.time, E.length()));
        if (opts.clip && ['look', 'cube', 'fx', 'trans'].includes(k)) {
            E.select(opts.clip.item.id);
            if (!R.isActive(opts.clip.item, st.time)) E.seek(opts.clip.item.start + 0.01);
        }
        if (k === 'text') {
            const it = E.addText(TEXTS[v]);
            if (ui.focusText) ui.focusText();
            return it;
        }
        if (k === 'letters') return letters(v[0], v[1]);
        if (k === 'sticker') return E.addSticker(v);
        if (k === 'callout') {
            // a look clicked while a card of that kind is selected: that card gets it; else a new card
            const sel = promoSelected();
            if (sel && opts.time === undefined && sel.callout.kind === v.kind) {
                return E.change(() => {
                    sel.callout.look = v.look;
                    delete sel.callout.col;
                    delete sel.callout.font;
                    R.callouts.fonts(sel.callout).forEach(E.loadFont);
                });
            }
            return E.addCallout({ kind: v.kind, look: v.look, time: opts.time });
        }
        if (k === 'shape') return E.addShape(v);
        if (k === 'deck') return E.addDeck(v);
        if (k === 'area') return E.addArea(v);
        if (k === 'frame') return E.addFrame(v);
        if (k === 'sfx') return E.addSfx(v);
        if (k === 'look' || k === 'cube') {
            // a filter is a layer on the timeline: dropped on an empty place, one over everything at that time
            if (opts.time !== undefined && !opts.clip) return v === 'none' && k === 'look' ? null : E.addFx(filterProps(k, v));
            const c = filterContext();
            if (!c.span) return toast('info', 'Put the playhead on the video, or select a clip.');
            const have = filterLayers(c), now = filterNow(c);
            const same = !!now && (k === 'cube' ? !!now.lut && now.lut.id === v : (now.look || 'none') === v && !(now.lut && now.lut.id));
            if ((k === 'look' && v === 'none') || same) {
                if (opts.clip || !now) return null;
                // Original, or the one on already: it comes off, and a layer with nothing left goes
                return E.change(() => {
                    for (const i of new Set([...have, now])) {
                        i.look = 'none';
                        delete i.lookAmount;
                        delete i.lut;
                        if (i.type === 'fx' && E.fxEmpty(i)) E.dropLayer(i);
                    }
                });
            }
            const set = (i) => {
                Object.assign(i, filterProps(k, v));
                if (k === 'look') delete i.lut;
            };
            if (have.length || (now && now === c.layer)) {
                // the filter layer there gets this one
                const l = have[0] || now;
                return E.change(() => {
                    const amount = l.lookAmount;
                    set(l);
                    if (k === 'look' && amount !== undefined) l.lookAmount = amount;
                    st.sel = l.id;
                    st.also.clear();
                });
            }
            return E.change(() => {
                const item = Object.assign({ id: Studio.uid(), type: 'fx', start: c.span.start, in: 0, out: c.span.len, speed: 1, fx: {}, fadeIn: 0, fadeOut: 0 }, filterProps(k, v));
                if (c.clip) {
                    item.on = E.rootOf(c.clip.item);
                    // the clip's own filter (an older edit) gives way to it
                    if (ownFilter(c.clip.item)) ['look', 'lookAmount', 'lut'].forEach((x) => delete c.clip.item[x]);
                }
                E.trackFor(item).items.push(item);
                st.sel = item.id;
                st.also.clear();
            });
        }
        if (k === 'fx') {
            // dropped on an empty place: a layer at that time
            if (opts.time !== undefined && !opts.clip) return E.addFx({ fx: { [v]: R.FX[v].def } });
            const c = fxContext(), have = fxHolders(c, v);
            if (have.length) {
                if (opts.clip) return null; // dropped where it is on already
                // on already: off again, and a layer with nothing left goes
                return E.change(() => have.forEach((i) => {
                    i.fx = Object.assign({}, i.fx);
                    delete i.fx[v];
                    if (i.type !== 'fx' || !E.fxEmpty(i)) return;
                    const f = E.find(i.id);
                    if (f) f.track.items.splice(f.track.items.indexOf(i), 1);
                    if (st.sel === i.id) st.sel = c.clip ? c.clip.item.id : null;
                }));
            }
            const props = { fx: { [v]: R.FX[v].def } };
            if (c.span) Object.assign(props, { start: c.span.start, out: c.span.len });
            if (c.clip) Object.assign(props, { on: E.rootOf(c.clip.item), fadeIn: 0, fadeOut: 0 });
            return E.addFx(props);
        }
        if (k === 'trans') {
            const c = P.cutTarget();
            if (!c) return toast('info', 'A transition goes between two clips. Cut the video in two, or add another clip.');
            E.change(() => {
                if (v === 'none') delete c.item.trans;
                else c.item.trans = { type: v, dur: (c.item.trans && c.item.trans.dur) || R.TRANSITIONS[v].dur || 0.6 };
            });
            if (v !== 'none') P.playFor(c.item.start - 0.7, c.item.trans.dur + 1.4);
        }
    };

    // ------------------------------------------------------------------
    // Showing
    // ------------------------------------------------------------------

    // Decks: the account's decks made in Meetly, drawn by studio-decks.js
    const decks = () => (R.decks ? R.decks.panel(box) : (box.innerHTML = ''));
    const DRAW = { media, text, elements, promo, decks, filters, effects, transitions, sound, frame };
    P.show = function (tab, sub) {
        if (P.tab !== tab) stopBeat();
        P.tab = tab;
        if (sub) subs[tab] = sub;
        P.draw();
        box.scrollTop = 0;
        document.querySelectorAll('.ed-tabs [data-tab]').forEach((b) => {
            const mine = b.getAttribute('data-tab') === tab;
            b.classList.toggle('is-on', mine);
            b.setAttribute('aria-selected', mine);
        });
        if (ui.tabShown) ui.tabShown(tab);
    };
    P.draw = function () {
        if (!st.p || !P.tab) return;
        rest();
        DRAW[P.tab]();
        key = keyNow();
    };
    /** What a panel depends on: drawn again when it is another one. */
    function keyNow() {
        const f = E.selected();
        switch (P.tab) {
        case 'media': return [Array.from(M.items.values()).map((m) => m.id + (m.missing || '')).join(), Array.from(E.usedMedia()).join()].join('|');
        case 'filters': { const c = filterContext(); return [c.clip ? c.clip.item.id : '', c.layer ? c.layer.id : '', f ? f.item.id : '', subs.filters].join('|'); }
        case 'effects': return (f ? f.item.id : '') + subs.effects;
        case 'transitions': { const c = P.cutTarget(); return c ? c.item.id + JSON.stringify(c.item.trans || 0) : ''; }
        case 'text': return subs.text + (subs.text === 'letters' && f ? f.item.id : '') + st.p.themeId;
        case 'frame': return st.p.width + 'x' + st.p.height + st.p.fps;
        case 'elements': return subs.elements + (st.p.height > st.p.width);
        case 'promo': {
            const sel = promoFollow();
            return subs.promo + (sel && sel.callout.kind === subs.promo ? '|mine' : '');
        }
        case 'sound': return subs.sound + (subs.sound === 'voice' ? st.p.tracks.filter((t) => t.type === 'audio').map((t) => t.id + t.name + (t.locked ? 1 : 0)).join() : '');
        default: return subs[P.tab] || '';
        }
    }
    P.sync = function () {
        if (!P.tab || !st.p) return;
        if (box.contains(document.activeElement) && /INPUT|SELECT|TEXTAREA/.test(document.activeElement.tagName) && document.activeElement.type !== 'range') return mark();
        if (keyNow() !== key && !(P.tab === 'filters' && st.playing)) P.draw();
        else mark();
    };
    /** Which tiles are on. */
    function mark() {
        const c = P.tab === 'transitions' ? P.cutTarget() : null, fc = P.tab === 'effects' ? fxContext() : null;
        const lc = P.tab === 'filters' ? filterContext() : null, now = lc ? filterNow(lc) : null;
        each('.ed-tile[data-use]', (el) => {
            const { k, v } = JSON.parse(el.getAttribute('data-use'));
            let is = false;
            if (k === 'look') is = !!lc && (now ? (now.look || 'none') === v && !(now.lut && now.lut.id) : v === 'none' && !!lc.span);
            else if (k === 'cube') is = !!now && !!now.lut && now.lut.id === v;
            else if (k === 'fx') is = !!fc && fxHolders(fc, v).length > 0;
            else if (k === 'trans') is = !!c && ((c.item.trans && c.item.trans.type) || 'none') === v;
            else if (k === 'letters') {
                const s = E.selected();
                is = !!s && !!s.item.tanim && (s.item.tanim[v[0]] || 'none') === v[1];
            } else if (k === 'callout') {
                const s = promoSelected();
                is = !!s && s.callout.kind === v.kind && s.callout.look === v.look;
            }
            el.classList.toggle('is-on', is);
        });
        if (P.tab === 'sound' && subs.sound === 'voice') voiceShown(); // where the playhead is now
    }

    P.init = function (el) {
        box = el;
        box.addEventListener('click', (e) => {
            const sub = e.target.closest('[data-sub]');
            if (sub) {
                stopBeat();
                subs[P.tab] = sub.getAttribute('data-sub');
                P.draw();
                box.scrollTop = 0;
                return;
            }
            const t = e.target.closest('[data-use]');
            if (t) P.use(t.getAttribute('data-use'));
        });
        box.addEventListener('dragstart', (e) => {
            const t = e.target.closest && e.target.closest('[data-use]');
            if (!t) return;
            const { k } = JSON.parse(t.getAttribute('data-use'));
            ui.dragKind = { area: 'blur', letters: 'text', look: 'fx', cube: 'fx', trans: 'video' }[k] || k;
            e.dataTransfer.setData(E.DRAG_ADD, t.getAttribute('data-use'));
            e.dataTransfer.effectAllowed = 'copy';
        });
        box.addEventListener('dragend', () => (ui.dragKind = null));
    };
    ui.add = P.use;
    ui.transitions = () => P.show('transitions');
})();
