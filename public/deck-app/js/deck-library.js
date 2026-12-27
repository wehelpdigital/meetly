/*
 * Meetly presentation decks: ready-made slides (MeetlyDeck.library).
 *
 *   layouts(W, H)    200 layouts: 25 arrangements (title, bullets, picture and text, timeline...) in 8 ways each
 *                    (left or centred / mirrored, with or without an accent, roomy or tight). They take the
 *                    colours and fonts of the slide they go on: make(style) → slide.
 *   templates(W, H)  200 designed slides: 20 looks (themes) × 10 kinds of slide (title, section, agenda, picture
 *                    and text, three points, quote, numbers, timeline, team, thank you), with their own background,
 *                    decoration, fonts, and the way their words come in: make() → slide.
 *   THEMES, BACKGROUNDS (colours, gradients, patterns, moving ones), starter(theme, W, H) (a new deck's slides),
 *   styleOf(slide, W, H) (the colours a layout takes from a slide).
 *
 * Every size works: a tall (mobile) or square deck stacks what a wide one puts side by side.
 */
(function () {
    'use strict';

    const D = window.MeetlyDeck;
    if (!D) return;
    const L = D.library = {};
    const hexA = D.hexA;

    let n = 0;
    const uid = L.uid = (p) => (p || 'e') + Date.now().toString(36).slice(-4) + (n++).toString(36) + Math.random().toString(36).slice(2, 6);
    const R = Math.round;

    // ------------------------------------------------------------------
    // Looks
    // ------------------------------------------------------------------

    const brand = window.MEETLY_DECK_BRAND || { primary: '#FFD43B', accent: '#2F9E44' };
    // a light main colour (such as the lemon) fills the section slides; words and marks on white use the accent
    const brandLight = D.isLight(brand.primary);
    const brandAcc = brandLight ? brand.accent : brand.primary;
    const brandAcc2 = brandLight ? shade(brand.accent, -0.25) : brand.accent;
    /**
     * A theme: its backgrounds (bg: most slides, bg2: section and closing slides), ink (words), sub (quieter words),
     * acc and acc2 (accents), card + cardInk (boxes), hf / bf (heading and body fonts), hw (heading weight),
     * cs ('u': headings in capitals), rad (corners), deco (its decoration), tr (how its slides come in), an (its words).
     */
    const THEMES = L.THEMES = [
        { key: 'brand', name: 'Your brand', bg: { t: 'color', c: '#ffffff' }, bg2: { t: 'grad', c: brand.primary, c2: shade(brand.primary, brandLight ? -0.12 : -0.35), ang: 135 }, ink: '#1c1d16', sub: '#6f6c5a', acc: brandAcc, acc2: brandAcc2, card: '#f8f8f2', cardInk: '#1c1d16', hf: 'Plus Jakarta Sans', bf: 'Inter', hw: 800, rad: 28, deco: 'blobs', tr: 'fade', an: 'rise' },
        { key: 'violet', name: 'Violet', bg: { t: 'grad', c: '#f7f5ff', c2: '#ece8ff', ang: 160 }, bg2: { t: 'grad', c: '#5b45f2', c2: '#2a1d8f', ang: 135 }, ink: '#1a1442', sub: '#5a5585', acc: '#6e5bff', acc2: '#ff5c4d', card: '#ffffff', cardInk: '#1a1442', hf: 'Plus Jakarta Sans', bf: 'Plus Jakarta Sans', hw: 800, rad: 32, deco: 'circles', tr: 'push-l', an: 'rise' },
        { key: 'midnight', name: 'Midnight', bg: { t: 'grad', c: '#0b0d22', c2: '#1b1f45', ang: 150 }, bg2: { t: 'anim', a: 'stars', c: '#070817', c2: '#22d3ee' }, ink: '#ffffff', sub: '#a7adda', acc: '#22d3ee', acc2: '#a78bfa', card: 'rgba(255,255,255,0.08)', cardInk: '#ffffff', hf: 'Montserrat', bf: 'Inter', hw: 800, rad: 24, deco: 'glow', tr: 'zoom-in', an: 'blur' },
        { key: 'fiesta', name: 'Fiesta', bg: { t: 'color', c: '#fff7ed' }, bg2: { t: 'grad', c: '#f97316', c2: '#ec4899', ang: 120 }, ink: '#2b1a12', sub: '#7c5a48', acc: '#f97316', acc2: '#ec4899', card: '#ffffff', cardInk: '#2b1a12', hf: 'Lilita One', bf: 'Fredoka', hw: 400, rad: 30, deco: 'confetti', tr: 'spin', an: 'pop' },
        { key: 'forest', name: 'Forest', bg: { t: 'color', c: '#f3f7f1' }, bg2: { t: 'grad', c: '#166534', c2: '#14532d', ang: 160 }, ink: '#14281d', sub: '#4b6455', acc: '#15803d', acc2: '#eab308', card: '#ffffff', cardInk: '#14281d', hf: 'Poppins', bf: 'Poppins', hw: 700, rad: 22, deco: 'leaves', tr: 'wipe-l', an: 'rise' },
        { key: 'ocean', name: 'Ocean', bg: { t: 'grad', c: '#ecfeff', c2: '#e0f2fe', ang: 180 }, bg2: { t: 'anim', a: 'bubbles', c: '#0c4a6e', c2: '#38bdf8', c3: '#67e8f9' }, ink: '#0c2a43', sub: '#3d6a88', acc: '#0284c7', acc2: '#06b6d4', card: '#ffffff', cardInk: '#0c2a43', hf: 'Raleway', bf: 'Open Sans', hw: 800, rad: 26, deco: 'waves', tr: 'slide-u', an: 'rise' },
        { key: 'sunset', name: 'Sunset', bg: { t: 'grad', c: '#fff1e6', c2: '#ffe4e6', ang: 135 }, bg2: { t: 'grad', c: '#fb7185', c2: '#f59e0b', c3: '#f97316', ang: 120 }, ink: '#3b1424', sub: '#8a4a5e', acc: '#f43f5e', acc2: '#f59e0b', card: '#ffffff', cardInk: '#3b1424', hf: 'Playfair Display', bf: 'Inter', hw: 700, rad: 24, deco: 'sun', tr: 'fade', an: 'fade' },
        { key: 'minimal', name: 'Clean white', bg: { t: 'color', c: '#ffffff' }, bg2: { t: 'color', c: '#111827' }, ink: '#111827', sub: '#6b7280', acc: '#111827', acc2: '#6b7280', card: '#f3f4f6', cardInk: '#111827', hf: 'Inter', bf: 'Inter', hw: 800, rad: 12, deco: 'line', tr: 'fade', an: 'fade' },
        { key: 'mono', name: 'Bold black', bg: { t: 'color', c: '#0a0a0a' }, bg2: { t: 'color', c: '#facc15' }, ink: '#ffffff', sub: '#a3a3a3', acc: '#facc15', acc2: '#ffffff', card: '#1c1c1c', cardInk: '#ffffff', hf: 'Anton', bf: 'Inter', hw: 400, cs: 'u', rad: 6, deco: 'stripe', tr: 'push-u', an: 'left' },
        { key: 'pastel', name: 'Pastel dream', bg: { t: 'grad', c: '#fdf2f8', c2: '#eef2ff', ang: 135 }, bg2: { t: 'grad', c: '#c4b5fd', c2: '#fbcfe8', ang: 135 }, ink: '#3b2f5c', sub: '#7d6f9e', acc: '#a78bfa', acc2: '#f472b6', card: '#ffffff', cardInk: '#3b2f5c', hf: 'Fredoka', bf: 'Poppins', hw: 600, rad: 36, deco: 'bubbles', tr: 'zoom-out', an: 'pop' },
        { key: 'corporate', name: 'Corporate blue', bg: { t: 'color', c: '#ffffff' }, bg2: { t: 'grad', c: '#1e3a8a', c2: '#1e40af', ang: 135 }, ink: '#0f172a', sub: '#475569', acc: '#1d4ed8', acc2: '#0ea5e9', card: '#eff6ff', cardInk: '#0f172a', hf: 'Montserrat', bf: 'Open Sans', hw: 700, rad: 10, deco: 'band', tr: 'push-l', an: 'rise' },
        { key: 'gold', name: 'Gold luxe', bg: { t: 'grad', c: '#0f0f14', c2: '#1c1a14', ang: 160 }, bg2: { t: 'grad', c: '#1c1a14', c2: '#3a2f12', ang: 135, vig: 0.6 }, ink: '#fdf6e3', sub: '#c9b88a', acc: '#d4af37', acc2: '#f5e6a8', card: 'rgba(212,175,55,0.10)', cardInk: '#fdf6e3', hf: 'Playfair Display', bf: 'Raleway', hw: 700, rad: 4, deco: 'frame', tr: 'black', an: 'fade' },
        { key: 'neon', name: 'Neon night', bg: { t: 'color', c: '#0d0221' }, bg2: { t: 'anim', a: 'flow', c: '#0d0221', c2: '#ff2fd6', c3: '#00e5ff' }, ink: '#ffffff', sub: '#c4b5fd', acc: '#ff2fd6', acc2: '#00e5ff', card: 'rgba(255,255,255,0.06)', cardInk: '#ffffff', hf: 'Righteous', bf: 'Space Grotesk', hw: 400, rad: 20, deco: 'neon', tr: 'zoom-in', an: 'zoom' },
        { key: 'coral', name: 'Coral reef', bg: { t: 'color', c: '#fff5f3' }, bg2: { t: 'grad', c: '#ff6b5b', c2: '#ff8e72', ang: 120 }, ink: '#3a1712', sub: '#8c5148', acc: '#ff5c4d', acc2: '#0f766e', card: '#ffffff', cardInk: '#3a1712', hf: 'Poppins', bf: 'Inter', hw: 800, rad: 40, deco: 'blobs', tr: 'slide-l', an: 'rise' },
        { key: 'lavender', name: 'Lavender', bg: { t: 'pat', p: 'dots', c: '#f6f3ff', pc: '#e4dcff', sc: 0.9 }, bg2: { t: 'grad', c: '#7c3aed', c2: '#4c1d95', ang: 150 }, ink: '#2e1065', sub: '#6d5a9e', acc: '#7c3aed', acc2: '#f59e0b', card: '#ffffff', cardInk: '#2e1065', hf: 'Raleway', bf: 'Raleway', hw: 800, rad: 24, deco: 'dots', tr: 'circle', an: 'rise' },
        { key: 'earth', name: 'Terracotta', bg: { t: 'color', c: '#f8efe6' }, bg2: { t: 'color', c: '#9a3412' }, ink: '#3b2416', sub: '#86614a', acc: '#c2410c', acc2: '#65a30d', card: '#fffaf5', cardInk: '#3b2416', hf: 'Abril Fatface', bf: 'Open Sans', hw: 400, rad: 18, deco: 'arches', tr: 'wipe-u', an: 'rise' },
        { key: 'mint', name: 'Mint fresh', bg: { t: 'grad', c: '#f0fdf4', c2: '#ecfeff', ang: 135 }, bg2: { t: 'grad', c: '#10b981', c2: '#0d9488', ang: 135 }, ink: '#063b2f', sub: '#3f7a6a', acc: '#10b981', acc2: '#0ea5e9', card: '#ffffff', cardInk: '#063b2f', hf: 'Space Grotesk', bf: 'Inter', hw: 700, rad: 28, deco: 'corners', tr: 'push-l', an: 'rise' },
        { key: 'retro', name: 'Retro pop', bg: { t: 'color', c: '#fef3c7' }, bg2: { t: 'pat', p: 'checks', c: '#ef4444', pc: '#b91c1c', sc: 1.4 }, ink: '#1c1917', sub: '#57534e', acc: '#ef4444', acc2: '#2563eb', card: '#ffffff', cardInk: '#1c1917', hf: 'Bangers', bf: 'Fredoka', hw: 400, cs: 'u', rad: 14, deco: 'retro', tr: 'checker', an: 'bounce' },
        { key: 'tech', name: 'Tech grid', bg: { t: 'pat', p: 'grid', c: '#0b1220', pc: '#16233b', sc: 1.2 }, bg2: { t: 'grad', c: '#0b1220', c2: '#0e3a5c', ang: 135 }, ink: '#e6f1ff', sub: '#8aa4c8', acc: '#38bdf8', acc2: '#34d399', card: 'rgba(56,189,248,0.08)', cardInk: '#e6f1ff', hf: 'Space Grotesk', bf: 'Space Grotesk', hw: 700, rad: 8, deco: 'circuit', tr: 'split', an: 'wipe' },
        { key: 'paper', name: 'Warm paper', bg: { t: 'color', c: '#f5efe3', grain: 0.5 }, bg2: { t: 'color', c: '#2f2a24', grain: 0.4 }, ink: '#2f2a24', sub: '#7a6f60', acc: '#b45309', acc2: '#2f2a24', card: '#fffaf0', cardInk: '#2f2a24', hf: 'Playfair Display', bf: 'Courier Prime', hw: 700, rad: 6, deco: 'tape', tr: 'uncover-l', an: 'fade' },
    ];
    L.theme = (key) => THEMES.find((t) => t.key === key) || THEMES[0];

    /** A colour made lighter (k > 0) or darker (k < 0). */
    function shade(hex, k) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return hex;
        const v = parseInt(m[1], 16);
        const ch = (c) => Math.round(k < 0 ? c * (1 + k) : c + (255 - c) * k);
        return '#' + [v >> 16 & 255, v >> 8 & 255, v & 255].map((c) => Math.max(0, Math.min(255, ch(c))).toString(16).padStart(2, '0')).join('');
    }
    L.shade = shade;

    /** A background's main colour (for picking ink that reads on it). */
    function baseColour(bg) {
        if (!bg) return '#ffffff';
        if (bg.t === 'img') return bg.dim > 0.3 ? '#000000' : (bg.c || '#333333');
        return bg.c || '#ffffff';
    }
    L.baseColour = baseColour;

    /** The geometry every layout works in, with a look (theme or the colours of a slide). */
    function geo(W, H, look) {
        const ar = W / H;
        const u = Math.min(W, H) / 1080;
        const wide = ar >= 1.2, tall = ar <= 0.85;
        const m = R(wide ? W * 0.068 : W * 0.085);
        return Object.assign({ W, H, u, wide, tall, sq: !wide && !tall, m, cw: W - 2 * m, ch: H - 2 * m }, look);
    }
    /** The colours and fonts a layout takes from the slide it goes on. */
    L.styleOf = function (slide, W, H) {
        const base = baseColour(slide && slide.bg);
        const light = D.isLight(base.indexOf('rgba') === 0 ? '#ffffff' : base);
        const firstText = ((slide && slide.els) || []).find((e) => e.t === 'text');
        return geo(W, H, {
            ink: light ? '#0f1024' : '#ffffff', sub: light ? '#5f6590' : 'rgba(255,255,255,0.78)',
            acc: brand.primary || '#6e5bff', acc2: brand.accent || '#ff5c4d',
            card: light ? 'rgba(15,16,36,0.05)' : 'rgba(255,255,255,0.10)', cardInk: light ? '#0f1024' : '#ffffff',
            hf: (firstText && firstText.f) || 'Plus Jakarta Sans', bf: 'Inter', hw: 800, rad: 24,
        });
    };

    // ------------------------------------------------------------------
    // Elements
    // ------------------------------------------------------------------

    const text = (S, o) => Object.assign({ id: uid(), t: 'text', f: S.bf, fs: R(36 * S.u), fw: 400, c: S.ink, al: 'l', va: 't', lh: 1.32 }, o);
    const head = (S, o) => text(S, Object.assign({ f: S.hf, fw: S.hw || 800, lh: 1.08, c: S.ink, cs: S.cs }, o));
    const shape = (S, o) => Object.assign({ id: uid(), t: 'shape', sh: 'rect', c: S.acc }, o);
    const pic = (S, o) => Object.assign({ id: uid(), t: 'img', fit: 'cover', rad: R((S.rad || 0) * S.u) }, o);
    const box = (S, o) => shape(S, Object.assign({ sh: 'rect', rad: R((S.rad || 0) * S.u), c: S.card }, o));
    /** A title's height for `lines` lines of size fs. */
    const th = (fs, lines, lh) => R(fs * (lh || 1.08) * (lines || 1) + fs * 0.12);
    const anim = (S, el, i) => (S.an ? Object.assign(el, { an: { t: S.an, d: 0.7, dl: Math.round((i || 0) * 15) / 100 } }) : el);

    function accentBar(S, x, y, w) {
        return shape(S, { x, y, w: w || R(110 * S.u), h: R(10 * S.u), sh: 'pill', c: S.acc });
    }

    // ------------------------------------------------------------------
    // The 25 arrangements. v (0..7): bit 1 mirrored / centred, bit 2 an accent, bit 4 roomy or tight
    // ------------------------------------------------------------------

    const SAMPLE = {
        title: 'Your big idea', sub: 'A short line that says what this is about', body: 'Say one thing per slide, in a few words. Keep it short: people listen to you, and read only the big words.',
        bullets: 'The first thing to know\nA second point, short and clear\nA third one that makes them act',
    };

    const STRUCTS = [
        ['title', 'Title', 'Title', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R((S.tall ? 104 : 112) * S.u), w = S.cw;
            const y = R(S.H * (tight ? 0.36 : 0.3));
            const out = [];
            if (acc) out.push(accentBar(S, c ? R(S.W / 2 - 60 * S.u) : S.m, y - R(44 * S.u)));
            out.push(head(S, { x: S.m, y, w, h: th(fs, S.tall ? 3 : 2), fs, al: c ? 'c' : 'l', tx: SAMPLE.title }));
            out.push(text(S, { x: S.m, y: y + th(fs, S.tall ? 3 : 2) + R(24 * S.u), w, h: R(120 * S.u), fs: R(42 * S.u), c: S.sub, al: c ? 'c' : 'l', tx: SAMPLE.sub }));
            return out;
        }],
        ['statement', 'Big statement', 'Title', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R((S.tall ? 120 : 140) * S.u * (tight ? 0.85 : 1));
            const out = [];
            if (acc) out.push(shape(S, { x: c ? R(S.W / 2 - 40 * S.u) : S.m, y: R(S.H * 0.22), w: R(80 * S.u), h: R(80 * S.u), sh: 'ellipse', c: S.acc2 }));
            out.push(head(S, { x: S.m, y: R(S.H * 0.22 + (acc ? 120 : 0) * S.u), w: S.cw, h: R(S.H * 0.5), fs, al: c ? 'c' : 'l', va: 'm', tx: 'One clear message that people remember' }));
            return out;
        }],
        ['section', 'Section', 'Section', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const out = [];
            const nfs = R((tight ? 150 : 220) * S.u);
            const y = R(S.H * 0.28);
            out.push(head(S, { x: S.m, y, w: S.cw, h: th(nfs, 1), fs: nfs, c: acc ? S.acc : S.sub, al: c ? 'c' : 'l', tx: '01' }));
            out.push(head(S, { x: S.m, y: y + th(nfs, 1), w: S.cw, h: th(R(88 * S.u), 2), fs: R(88 * S.u), al: c ? 'c' : 'l', tx: 'Section title' }));
            if (acc) out.push(accentBar(S, c ? R(S.W / 2 - 55 * S.u) : S.m, y + th(nfs, 1) + th(R(88 * S.u), 2) + R(20 * S.u)));
            return out;
        }],
        ['body', 'Title and text', 'Text', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const out = [];
            const fs = R(80 * S.u), y = S.m + (tight ? 0 : R(30 * S.u));
            if (acc) out.push(shape(S, { x: c ? R(S.W / 2 - 4 * S.u) : S.m, y, w: R(8 * S.u), h: th(fs, 1), c: S.acc, sh: 'pill', hide: c ? 1 : 0 }));
            out.push(head(S, { x: S.m + (acc && !c ? R(32 * S.u) : 0), y, w: S.cw, h: th(fs, 2), fs, al: c ? 'c' : 'l', tx: 'A title that says it' }));
            out.push(text(S, { x: S.m, y: y + th(fs, 2) + R(36 * S.u), w: c ? S.cw : R(S.cw * (S.wide ? 0.72 : 1)), h: R(S.H * 0.4), fs: R(40 * S.u), lh: 1.45, c: S.sub, al: c ? 'c' : 'l', tx: SAMPLE.body }));
            return out.filter((e) => !e.hide);
        }],
        ['bullets', 'Points', 'Text', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R(76 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 2), fs, al: c ? 'c' : 'l', tx: 'What you will learn' })];
            const y = S.m + th(fs, 2) + R(40 * S.u);
            if (acc) out.push(box(S, { x: S.m, y, w: S.cw, h: S.H - y - S.m }));
            out.push(text(S, { x: S.m + (acc ? R(44 * S.u) : 0), y: y + (acc ? R(40 * S.u) : 0), w: S.cw - (acc ? R(88 * S.u) : 0), h: R(S.H * 0.45), fs: R((tight ? 36 : 44) * S.u), lh: tight ? 1.6 : 1.8, list: v & 4 ? 'n' : 'b', lc: S.acc, c: acc ? S.cardInk : S.ink, tx: SAMPLE.bullets }));
            return out;
        }],
        ['twocol', 'Two columns', 'Text', (S, v) => {
            const c = v & 1, acc = v & 2;
            const fs = R(72 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Two sides of it' })];
            const y = S.m + th(fs, 1) + R(50 * S.u), gap = R(48 * S.u);
            const cols = S.tall ? [[S.m, y, S.cw, R((S.H - y - S.m - gap) / 2)], [S.m, y + R((S.H - y - S.m - gap) / 2) + gap, S.cw, R((S.H - y - S.m - gap) / 2)]]
                : [[S.m, y, R((S.cw - gap) / 2), S.H - y - S.m], [S.m + R((S.cw - gap) / 2) + gap, y, R((S.cw - gap) / 2), S.H - y - S.m]];
            cols.forEach(([x, yy, w, h], i) => {
                const p = acc ? R(36 * S.u) : 0;
                if (acc) out.push(box(S, { x, y: yy, w, h }));
                out.push(head(S, { x: x + p, y: yy + p, w: w - 2 * p, h: th(R(46 * S.u), 1), fs: R(46 * S.u), c: i ? S.acc2 : S.acc, tx: i ? 'The second' : 'The first' }));
                out.push(text(S, { x: x + p, y: yy + p + th(R(46 * S.u), 1) + R(16 * S.u), w: w - 2 * p, h: h - th(R(46 * S.u), 1) - 2 * p, fs: R(34 * S.u), lh: 1.45, c: acc ? S.cardInk : S.sub, tx: v & 4 ? 'Short point one\nShort point two\nShort point three' : 'A few words about this side. Keep it to two or three lines.', list: v & 4 ? 'b' : undefined }));
            });
            return out;
        }],
        ['textpic', 'Text and picture', 'Picture', (S, v) => {
            const flip = v & 1, acc = v & 2, big = v & 4;
            const out = [];
            if (S.tall) {
                const ph = R(S.H * (big ? 0.5 : 0.4));
                const py = flip ? S.H - ph : 0;
                out.push(pic(S, { x: 0, y: py, w: S.W, h: ph, rad: 0 }));
                const ty = flip ? S.m : ph + S.m;
                out.push(head(S, { x: S.m, y: ty, w: S.cw, h: th(R(84 * S.u), 2), fs: R(84 * S.u), tx: 'Show and tell' }));
                if (acc) out.push(accentBar(S, S.m, ty + th(R(84 * S.u), 2) + R(10 * S.u)));
                out.push(text(S, { x: S.m, y: ty + th(R(84 * S.u), 2) + R(50 * S.u), w: S.cw, h: R(S.H * 0.25), fs: R(40 * S.u), lh: 1.45, c: S.sub, tx: SAMPLE.body }));
                return out;
            }
            const pw = R(S.W * (big ? 0.5 : 0.42));
            const px = flip ? 0 : S.W - pw;
            out.push(pic(S, acc ? { x: flip ? S.m : S.W - pw - S.m + R(40 * S.u), y: S.m, w: pw - R(40 * S.u), h: S.ch } : { x: px, y: 0, w: pw, h: S.H, rad: 0 }));
            const tx = flip ? pw + S.m : S.m, tw = S.W - pw - 2 * S.m;
            out.push(head(S, { x: tx, y: R(S.H * 0.26), w: tw, h: th(R(80 * S.u), 2), fs: R(80 * S.u), tx: 'Show and tell' }));
            if (acc) out.push(accentBar(S, tx, R(S.H * 0.26) + th(R(80 * S.u), 2) + R(10 * S.u)));
            out.push(text(S, { x: tx, y: R(S.H * 0.26) + th(R(80 * S.u), 2) + R(50 * S.u), w: tw, h: R(S.H * 0.35), fs: R(36 * S.u), lh: 1.5, c: S.sub, tx: SAMPLE.body }));
            return out;
        }],
        ['picfull', 'Big picture', 'Picture', (S, v) => {
            const top = v & 1, acc = v & 2, card = v & 4;
            const out = [pic(S, { x: 0, y: 0, w: S.W, h: S.H, rad: 0 })];
            const bw = S.tall ? S.cw : R(S.W * 0.46), bh = R((S.tall ? 0.22 : 0.3) * S.H);
            const by = top ? S.m : S.H - S.m - bh;
            if (card) out.push(box(S, { x: S.m, y: by, w: bw, h: bh, c: hexA(S.ink === '#ffffff' ? '#000000' : '#ffffff', 0.86) }));
            else out.push(shape(S, { x: 0, y: top ? 0 : R(S.H * 0.5), w: S.W, h: R(S.H * 0.5), c: top ? 'rgba(0,0,0,0.65)' : 'rgba(0,0,0,0)', c2: top ? 'rgba(0,0,0,0)' : 'rgba(0,0,0,0.65)', gang: 180 }));
            const ink = card ? S.cardInk : '#ffffff';
            const p = card ? R(40 * S.u) : 0;
            out.push(head(S, { x: S.m + p, y: by + p, w: bw - 2 * p, h: th(R(64 * S.u), 2), fs: R(64 * S.u), c: ink, tx: 'A moment worth showing' }));
            if (acc) out.push(accentBar(S, S.m + p, by + p + th(R(64 * S.u), 2) + R(8 * S.u)));
            out.push(text(S, { x: S.m + p, y: by + p + th(R(64 * S.u), 2) + R(36 * S.u), w: bw - 2 * p, h: R(80 * S.u), fs: R(30 * S.u), c: card ? S.sub : 'rgba(255,255,255,0.86)', tx: 'Where and when it was taken' }));
            return out;
        }],
        ['pichalf', 'Picture and title', 'Picture', (S, v) => {
            const flip = v & 1, acc = v & 2, circle = v & 4;
            const out = [];
            const size = R(Math.min(S.W, S.H) * (S.tall ? 0.7 : 0.62));
            const px = S.tall ? R((S.W - size) / 2) : flip ? S.m : S.W - S.m - size;
            const py = S.tall ? S.m : R((S.H - size) / 2);
            if (acc) out.push(shape(S, { x: px + R(28 * S.u), y: py + R(28 * S.u), w: size, h: size, sh: circle ? 'ellipse' : 'round', c: S.acc }));
            out.push(pic(S, { x: px, y: py, w: size, h: size, mask: circle ? 'ellipse' : undefined, rad: circle ? 0 : R(36 * S.u) }));
            const tx = S.tall ? S.m : flip ? px + size + S.m : S.m, tw = S.tall ? S.cw : S.W - size - 3 * S.m;
            const ty = S.tall ? py + size + R(70 * S.u) : R(S.H * 0.34);
            out.push(head(S, { x: tx, y: ty, w: tw, h: th(R(88 * S.u), 2), fs: R(88 * S.u), al: S.tall ? 'c' : 'l', tx: 'Meet our star' }));
            out.push(text(S, { x: tx, y: ty + th(R(88 * S.u), 2) + R(24 * S.u), w: tw, h: R(110 * S.u), fs: R(38 * S.u), c: S.sub, al: S.tall ? 'c' : 'l', tx: 'One line about the picture' }));
            return out;
        }],
        ['three', 'Three points', 'Columns', (S, v) => {
            const c = v & 1, acc = v & 2, nums = v & 4;
            const fs = R(72 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Three things' })];
            const y0 = S.m + th(fs, 1) + R(56 * S.u), gap = R(36 * S.u);
            const n = 3;
            for (let i = 0; i < n; i++) {
                let x, y, w, h;
                if (S.tall) {
                    h = R((S.H - y0 - S.m - gap * (n - 1)) / n);
                    w = S.cw;
                    x = S.m;
                    y = y0 + i * (h + gap);
                } else {
                    w = R((S.cw - gap * (n - 1)) / n);
                    h = S.H - y0 - S.m;
                    x = S.m + i * (w + gap);
                    y = y0;
                }
                const p = R(36 * S.u);
                if (acc) out.push(box(S, { x, y, w, h }));
                const badge = R(84 * S.u);
                out.push(shape(S, { x: x + p, y: y + p, w: badge, h: badge, sh: nums ? 'ellipse' : 'round', c: [S.acc, S.acc2, S.acc][i] }));
                out.push(head(S, { x: x + p, y: y + p + R(14 * S.u), w: badge, h: badge, fs: R(40 * S.u), al: 'c', c: '#ffffff', tx: String(i + 1), cs: undefined }));
                const tx = S.tall ? x + p + badge + R(30 * S.u) : x + p, ty = S.tall ? y + p : y + p + badge + R(28 * S.u), tw = S.tall ? w - badge - 3 * p : w - 2 * p;
                out.push(head(S, { x: tx, y: ty, w: tw, h: th(R(42 * S.u), 1), fs: R(42 * S.u), tx: ['Plan', 'Build', 'Grow'][i] }));
                out.push(text(S, { x: tx, y: ty + th(R(42 * S.u), 1) + R(12 * S.u), w: tw, h: R(140 * S.u), fs: R(30 * S.u), lh: 1.4, c: acc ? S.cardInk : S.sub, tx: 'A line or two about this step.' }));
            }
            return out;
        }],
        ['four', 'Four boxes', 'Columns', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Four parts' })];
            const y0 = S.m + th(fs, 1) + R(48 * S.u), gap = R(tight ? 20 : 32) * S.u;
            const cols = S.tall ? 1 : 2, rows = S.tall ? 4 : 2;
            const w = R((S.cw - gap * (cols - 1)) / cols), h = R((S.H - y0 - S.m - gap * (rows - 1)) / rows);
            for (let i = 0; i < 4; i++) {
                const x = S.m + (i % cols) * (w + gap), y = y0 + Math.floor(i / cols) * (h + gap);
                out.push(box(S, { x, y, w, h, c: acc && i === 0 ? S.acc : S.card }));
                const ink = acc && i === 0 ? '#ffffff' : S.cardInk;
                const p = R(32 * S.u);
                out.push(head(S, { x: x + p, y: y + p, w: w - 2 * p, h: th(R(40 * S.u), 1), fs: R(40 * S.u), c: ink, tx: ['Who', 'What', 'When', 'Why'][i] }));
                out.push(text(S, { x: x + p, y: y + p + th(R(40 * S.u), 1) + R(10 * S.u), w: w - 2 * p, h: h - th(R(40 * S.u), 1) - 2 * p, fs: R(28 * S.u), lh: 1.4, c: acc && i === 0 ? 'rgba(255,255,255,0.88)' : S.sub, tx: 'A short answer.' }));
            }
            return out;
        }],
        ['compare', 'Compare', 'Columns', (S, v) => {
            const acc = v & 2, vs = v & 1, tick = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: 'c', tx: 'Before and after' })];
            const y0 = S.m + th(fs, 1) + R(50 * S.u), gap = R(60 * S.u);
            const two = S.tall ? [[S.m, y0, S.cw, R((S.H - y0 - S.m - gap) / 2)], [S.m, y0 + R((S.H - y0 - S.m - gap) / 2) + gap, S.cw, R((S.H - y0 - S.m - gap) / 2)]]
                : [[S.m, y0, R((S.cw - gap) / 2), S.H - y0 - S.m], [S.m + R((S.cw - gap) / 2) + gap, y0, R((S.cw - gap) / 2), S.H - y0 - S.m]];
            two.forEach(([x, y, w, h], i) => {
                const p = R(36 * S.u);
                out.push(box(S, { x, y, w, h, c: acc ? (i ? S.acc : S.card) : S.card }));
                const ink = acc && i ? '#ffffff' : S.cardInk;
                out.push(head(S, { x: x + p, y: y + p, w: w - 2 * p, h: th(R(46 * S.u), 1), fs: R(46 * S.u), c: ink, tx: i ? 'After' : 'Before' }));
                out.push(text(S, { x: x + p, y: y + p + th(R(46 * S.u), 1) + R(18 * S.u), w: w - 2 * p, h: h - 2 * p - th(R(46 * S.u), 1), fs: R(32 * S.u), lh: 1.6, c: ink, list: tick ? 'b' : undefined, lc: ink, tx: i ? 'Faster\nSimpler\nCheaper' : 'Slow\nHard to use\nCostly' }));
            });
            if (vs) {
                const d = R(110 * S.u);
                const cx = S.tall ? S.W / 2 : S.m + S.cw / 2, cy = S.tall ? two[1][1] - gap / 2 : y0 + (S.H - y0 - S.m) / 2;
                out.push(shape(S, { x: R(cx - d / 2), y: R(cy - d / 2), w: d, h: d, sh: 'ellipse', c: S.acc2 }));
                out.push(head(S, { x: R(cx - d / 2), y: R(cy - d / 2 + d * 0.27), w: d, h: R(d * 0.5), fs: R(40 * S.u), al: 'c', c: '#ffffff', tx: 'VS', cs: undefined }));
            }
            return out;
        }],
        ['quote', 'Quote', 'Quote', (S, v) => {
            const c = v & 1, acc = v & 2, big = v & 4;
            const out = [];
            const q = R((big ? 340 : 240) * S.u);
            out.push(head(S, { x: c ? R(S.W / 2 - q * 0.3) : S.m, y: R(S.H * 0.12), w: R(q * 0.7), h: R(q * 0.8), fs: q, c: acc ? S.acc : hexA(S.sub.indexOf('#') === 0 ? S.sub : '#888888', 0.35), tx: '“', f: 'Playfair Display', cs: undefined, lh: 1 }));
            const fs = R((S.tall ? 64 : 72) * S.u);
            out.push(text(S, { x: S.m, y: R(S.H * 0.12 + q * 0.62), w: S.cw, h: th(fs, 4, 1.25), fs, fw: 600, lh: 1.25, f: S.hf, al: c ? 'c' : 'l', it: 1, tx: 'The best way to get started is to quit talking and begin doing.' }));
            out.push(text(S, { x: S.m, y: R(S.H * 0.12 + q * 0.62) + th(fs, 4, 1.25) + R(30 * S.u), w: S.cw, h: R(60 * S.u), fs: R(34 * S.u), fw: 700, c: acc ? S.acc : S.sub, al: c ? 'c' : 'l', tx: '— Walt Disney' }));
            return out;
        }],
        ['stat', 'Big number', 'Numbers', (S, v) => {
            const c = v & 1, acc = v & 2, ring = v & 4;
            const out = [];
            const fs = R((S.tall ? 240 : 300) * S.u);
            const y = R(S.H * (S.tall ? 0.28 : 0.2));
            if (ring) {
                const d = R(Math.min(S.W, S.H) * 0.62);
                out.push(shape(S, { x: c || S.tall ? R((S.W - d) / 2) : S.m, y: R((S.H - d) / 2), w: d, h: d, sh: 'ring', c: acc ? S.acc : hexA('#888888', 0.18) }));
            }
            out.push(head(S, { x: S.m, y, w: S.cw, h: th(fs, 1), fs, al: c || ring ? 'c' : 'l', c: acc ? S.acc : S.ink, tx: '87%' }));
            out.push(text(S, { x: S.m, y: y + th(fs, 1), w: S.cw, h: R(140 * S.u), fs: R(44 * S.u), fw: 600, al: c || ring ? 'c' : 'l', c: S.sub, tx: 'of people said it saved them time' }));
            return out;
        }],
        ['stats', 'Three numbers', 'Numbers', (S, v) => {
            const c = v & 1, acc = v & 2, cards = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'By the numbers' })];
            const y0 = S.m + th(fs, 1) + R(60 * S.u), gap = R(36 * S.u);
            const vals = [['12K', 'happy users'], ['4.9', 'star rating'], ['24/7', 'always on']];
            vals.forEach(([big, lab], i) => {
                const w = S.tall ? S.cw : R((S.cw - gap * 2) / 3), h = S.tall ? R((S.H - y0 - S.m - gap * 2) / 3) : R(S.H * 0.42);
                const x = S.tall ? S.m : S.m + i * (w + gap), y = S.tall ? y0 + i * (h + gap) : y0;
                if (cards) out.push(box(S, { x, y, w, h }));
                const nf = R((S.tall ? 120 : 130) * S.u);
                out.push(head(S, { x: x + R(20 * S.u), y: y + R(h / 2 - nf * 0.75), w: w - R(40 * S.u), h: th(nf, 1), fs: nf, al: 'c', c: acc ? [S.acc, S.acc2, S.acc][i] : S.ink, tx: big, cs: undefined }));
                out.push(text(S, { x: x + R(20 * S.u), y: y + R(h / 2 + nf * 0.45), w: w - R(40 * S.u), h: R(70 * S.u), fs: R(32 * S.u), fw: 600, al: 'c', c: cards ? S.cardInk : S.sub, tx: lab }));
            });
            return out;
        }],
        ['timeline', 'Timeline', 'Steps', (S, v) => {
            const c = v & 1, acc = v & 2, five = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'How we got here' })];
            const n = five ? 5 : 4;
            const years = ['2022', '2023', '2024', '2025', '2026'].slice(5 - n);
            const dot = R(40 * S.u);
            if (S.tall) {
                const x = S.m + R(20 * S.u), y0 = S.m + th(fs, 1) + R(80 * S.u), y1 = S.H - S.m;
                out.push(shape(S, { x: x + dot / 2 - R(4 * S.u), y: y0, w: R(8 * S.u), h: y1 - y0, c: acc ? S.acc : hexA('#888888', 0.3), sh: 'pill' }));
                for (let i = 0; i < n; i++) {
                    const y = y0 + R(((y1 - y0 - dot) * i) / (n - 1));
                    out.push(shape(S, { x, y, w: dot, h: dot, sh: 'ellipse', c: i % 2 ? S.acc2 : S.acc }));
                    out.push(head(S, { x: x + dot + R(30 * S.u), y: y - R(8 * S.u), w: S.cw - dot - R(60 * S.u), h: th(R(40 * S.u), 1), fs: R(40 * S.u), tx: years[i] }));
                    out.push(text(S, { x: x + dot + R(30 * S.u), y: y + R(44 * S.u), w: S.cw - dot - R(60 * S.u), h: R(80 * S.u), fs: R(28 * S.u), c: S.sub, tx: 'What happened' }));
                }
                return out;
            }
            const y = R(S.H * 0.55), x0 = S.m, x1 = S.W - S.m;
            out.push(shape(S, { x: x0, y: y + dot / 2 - R(4 * S.u), w: x1 - x0, h: R(8 * S.u), c: acc ? S.acc : hexA('#888888', 0.3), sh: 'pill' }));
            for (let i = 0; i < n; i++) {
                const cx = x0 + R(((x1 - x0) * (i + 0.5)) / n);
                const w = R((x1 - x0) / n) - R(20 * S.u);
                out.push(shape(S, { x: cx - dot / 2, y, w: dot, h: dot, sh: 'ellipse', c: i % 2 ? S.acc2 : S.acc }));
                const up = i % 2 === 0;
                out.push(head(S, { x: cx - w / 2, y: up ? y - R(150 * S.u) : y + R(80 * S.u), w, h: th(R(44 * S.u), 1), fs: R(44 * S.u), al: 'c', tx: years[i] }));
                out.push(text(S, { x: cx - w / 2, y: up ? y - R(90 * S.u) : y + R(136 * S.u), w, h: R(70 * S.u), fs: R(28 * S.u), al: 'c', c: S.sub, tx: 'What happened' }));
            }
            return out;
        }],
        ['process', 'Steps', 'Steps', (S, v) => {
            const c = v & 1, acc = v & 2, chev = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Three easy steps' })];
            const y0 = S.m + th(fs, 1) + R(70 * S.u), n = 3, gap = R(26 * S.u);
            for (let i = 0; i < n; i++) {
                const w = S.tall ? S.cw : R((S.cw - gap * (n - 1)) / n), h = S.tall ? R((S.H - y0 - S.m - gap * (n - 1)) / n) : R(S.H * 0.38);
                const x = S.tall ? S.m : S.m + i * (w + gap), y = S.tall ? y0 + i * (h + gap) : y0;
                out.push(shape(S, { x, y, w, h, sh: chev && !S.tall ? (i ? 'chevron' : 'tag') : 'round', c: acc ? [S.acc, shade(S.acc, -0.2), shade(S.acc, -0.38)][i] : S.card }));
                const ink = acc ? '#ffffff' : S.cardInk;
                const pad = chev && !S.tall ? R(w * 0.16) : R(36 * S.u);
                out.push(head(S, { x: x + pad, y: y + R(h * 0.22), w: w - pad * 1.6, h: th(R(44 * S.u), 1), fs: R(44 * S.u), c: ink, tx: 'Step ' + (i + 1), cs: undefined }));
                out.push(text(S, { x: x + pad, y: y + R(h * 0.22) + th(R(44 * S.u), 1) + R(10 * S.u), w: w - pad * 1.6, h: R(h * 0.5), fs: R(28 * S.u), lh: 1.4, c: acc ? 'rgba(255,255,255,0.88)' : S.sub, tx: ['Sign up', 'Set it up', 'Go live'][i] }));
                if (!chev && i < n - 1 && !S.tall) out.push(shape(S, { x: x + w - R(8 * S.u), y: y + R(h / 2 - 18 * S.u), w: gap + R(16 * S.u), h: R(36 * S.u), sh: 'arrow', c: S.acc2 }));
            }
            return out;
        }],
        ['agenda', 'Agenda', 'Agenda', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R(80 * S.u);
            const out = [];
            const side = S.wide && !c;
            if (side) out.push(head(S, { x: S.m, y: R(S.H * 0.3), w: R(S.cw * 0.34), h: th(fs, 2), fs, tx: 'Today’s agenda' }));
            else out.push(head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Agenda' }));
            const items = ['Welcome', 'Where we are', 'What’s new', 'Your questions', 'Next steps'].slice(0, tight ? 4 : 5);
            const x0 = side ? S.m + R(S.cw * 0.4) : S.m, w = side ? R(S.cw * 0.6) : S.cw;
            const y0 = side ? S.m : S.m + th(fs, 1) + R(50 * S.u);
            const rowH = R((S.H - y0 - S.m) / items.length);
            items.forEach((t, i) => {
                const y = y0 + i * rowH;
                const d = R(Math.min(rowH * 0.62, 76 * S.u));
                if (acc) out.push(box(S, { x: x0, y: y + R(rowH * 0.1), w, h: R(rowH * 0.8) }));
                out.push(shape(S, { x: x0 + R(16 * S.u), y: y + R((rowH - d) / 2), w: d, h: d, sh: 'ellipse', c: i % 2 ? S.acc2 : S.acc }));
                out.push(head(S, { x: x0 + R(16 * S.u), y: y + R((rowH - d) / 2 + d * 0.22), w: d, h: R(d * 0.6), fs: R(d * 0.44), al: 'c', c: '#ffffff', tx: String(i + 1), cs: undefined }));
                out.push(text(S, { x: x0 + d + R(46 * S.u), y: y + R(rowH / 2 - 26 * S.u), w: w - d - R(70 * S.u), h: R(60 * S.u), fs: R(40 * S.u), fw: 600, c: acc ? S.cardInk : S.ink, tx: t }));
            });
            return out;
        }],
        ['team', 'Team', 'Team', (S, v) => {
            const c = v & 1, acc = v & 2, four = v & 4;
            const fs = R(68 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Meet the team' })];
            const n = four ? 4 : 3;
            const cols = S.tall ? 2 : n, rows = Math.ceil(n / cols);
            const y0 = S.m + th(fs, 1) + R(60 * S.u);
            const cw = R(S.cw / cols), rh = R((S.H - y0 - S.m) / rows);
            const d = R(Math.min(cw * 0.66, rh * 0.56));
            for (let i = 0; i < n; i++) {
                const x = S.m + (i % cols) * cw, y = y0 + Math.floor(i / cols) * rh;
                if (acc) out.push(box(S, { x: x + R(12 * S.u), y, w: cw - R(24 * S.u), h: rh - R(24 * S.u) }));
                out.push(pic(S, { x: x + R((cw - d) / 2), y: y + R(24 * S.u), w: d, h: d, mask: 'ellipse', bc: S.acc, bw: R(8 * S.u) }));
                out.push(head(S, { x, y: y + d + R(44 * S.u), w: cw, h: th(R(36 * S.u), 1), fs: R(36 * S.u), al: 'c', tx: ['Ana Cruz', 'Ben Reyes', 'Carla Lim', 'Dan Santos'][i], cs: undefined }));
                out.push(text(S, { x, y: y + d + R(44 * S.u) + th(R(36 * S.u), 1), w: cw, h: R(50 * S.u), fs: R(26 * S.u), al: 'c', c: S.sub, tx: ['Founder', 'Design', 'Sales', 'Support'][i] }));
            }
            return out;
        }],
        ['gallery', 'Pictures', 'Picture', (S, v) => {
            const c = v & 1, four = v & 2, gaps = v & 4;
            const fs = R(64 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'In pictures' })];
            const y0 = S.m + th(fs, 1) + R(40 * S.u), gap = gaps ? R(24 * S.u) : R(8 * S.u);
            const n = four ? 4 : 3;
            const cols = S.tall ? (four ? 2 : 1) : n, rows = Math.ceil(n / cols);
            const w = R((S.cw - gap * (cols - 1)) / cols), h = R((S.H - y0 - S.m - gap * (rows - 1)) / rows);
            for (let i = 0; i < n; i++) out.push(pic(S, { x: S.m + (i % cols) * (w + gap), y: y0 + Math.floor(i / cols) * (h + gap), w, h, rad: gaps ? R((S.rad || 0) * S.u) : 0 }));
            return out;
        }],
        ['chart', 'Chart', 'Chart', (S, v) => {
            const flip = v & 1, pie = v & 2, line = v & 4;
            const fs = R(64 * S.u);
            const out = [];
            const kind = pie ? (line ? 'donut' : 'pie') : line ? 'line' : 'col';
            const data = [{ l: 'Jan', v: 32 }, { l: 'Feb', v: 45 }, { l: 'Mar', v: 41 }, { l: 'Apr', v: 63 }, { l: 'May', v: 78 }].slice(0, pie ? 4 : 5);
            if (S.tall) {
                out.push(head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 2), fs, tx: 'Growing every month' }));
                out.push({ id: uid(), t: 'chart', kind, x: S.m, y: S.m + th(fs, 2) + R(40 * S.u), w: S.cw, h: R(S.H * 0.5), data, pal: [S.acc, S.acc2, shade(S.acc, 0.4), shade(S.acc2, 0.4), shade(S.acc, -0.3)], c: S.ink, f: S.bf, val: 1, grid: 1, an: { t: 'grow', d: 1.2, dl: 0.2 } });
                return out;
            }
            const cw = R(S.cw * 0.58);
            const cx = flip ? S.m : S.W - S.m - cw;
            const tx = flip ? S.m + cw + R(60 * S.u) : S.m, tw = S.cw - cw - R(60 * S.u);
            out.push(head(S, { x: tx, y: R(S.H * 0.28), w: tw, h: th(fs, 3), fs, tx: 'Growing every month' }));
            out.push(text(S, { x: tx, y: R(S.H * 0.28) + th(fs, 3) + R(20 * S.u), w: tw, h: R(160 * S.u), fs: R(32 * S.u), c: S.sub, lh: 1.45, tx: 'Say what the chart shows in one line.' }));
            out.push({ id: uid(), t: 'chart', kind, x: cx, y: S.m, w: cw, h: S.ch, data, pal: [S.acc, S.acc2, shade(S.acc, 0.4), shade(S.acc2, 0.4), shade(S.acc, -0.3)], c: S.ink, f: S.bf, val: 1, grid: 1, an: { t: 'grow', d: 1.2, dl: 0.2 } });
            return out;
        }],
        ['table', 'Table', 'Chart', (S, v) => {
            const c = v & 1, zebra = v & 2, big = v & 4;
            const fs = R(64 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Side by side' })];
            const y = S.m + th(fs, 1) + R(40 * S.u);
            const rows = big ? [['Plan', 'Price', 'People'], ['Free', '₱0', '2'], ['Starter', '₱199', '10'], ['Webinar', '₱150', '200'], ['Extra', 'Ask', 'More']] : [['Plan', 'Price', 'People'], ['Free', '₱0', '2'], ['Starter', '₱199', '10'], ['Webinar', '₱150', '200']];
            out.push({ id: uid(), t: 'table', x: S.m, y, w: S.cw, h: Math.min(S.H - y - S.m, R(rows.length * 110 * S.u)), rows, hdr: 1, f: S.bf, fs: R(32 * S.u), c: S.ink, hc: S.acc, hcc: '#ffffff', zc: zebra ? hexA('#888888', 0.1) : undefined, bc: hexA('#888888', 0.3), al: c ? 'c' : 'l' });
            return out;
        }],
        ['checklist', 'Checklist', 'Text', (S, v) => {
            const c = v & 1, acc = v & 2, tight = v & 4;
            const fs = R(72 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: c ? 'c' : 'l', tx: 'Before you start' })];
            const items = ['A good internet connection', 'Your camera and mic on', 'Your slides ready', 'A glass of water'].slice(0, tight ? 3 : 4);
            const y0 = S.m + th(fs, 1) + R(50 * S.u), rowH = R(Math.min(130 * S.u, (S.H - y0 - S.m) / items.length));
            items.forEach((t, i) => {
                const y = y0 + i * rowH, d = R(58 * S.u);
                const x = c && !S.tall ? R(S.W * 0.22) : S.m;
                out.push(shape(S, { x, y, w: d, h: d, sh: acc ? 'ellipse' : 'round', c: S.acc }));
                out.push(shape(S, { x: x + R(d * 0.22), y: y + R(d * 0.26), w: R(d * 0.56), h: R(d * 0.46), sh: 'check', c: '#ffffff' }));
                out.push(text(S, { x: x + d + R(32 * S.u), y: y + R(4 * S.u), w: S.W - x - d - S.m - R(32 * S.u), h: R(60 * S.u), fs: R(38 * S.u), fw: 600, tx: t }));
            });
            return out;
        }],
        ['pricing', 'Prices', 'Numbers', (S, v) => {
            const c = v & 1, acc = v & 2, two = v & 4;
            const fs = R(64 * S.u);
            const out = [head(S, { x: S.m, y: S.m, w: S.cw, h: th(fs, 1), fs, al: 'c', tx: c ? 'Pick a plan' : 'Plans and prices' })];
            const tiers = two ? [['Basic', '₱199'], ['Plus', '₱499']] : [['Basic', '₱199'], ['Plus', '₱499'], ['Pro', '₱999']];
            const n = tiers.length, gap = R(30 * S.u), y0 = S.m + th(fs, 1) + R(50 * S.u);
            tiers.forEach(([name, price], i) => {
                const w = S.tall ? S.cw : R((S.cw - gap * (n - 1)) / n), h = S.tall ? R((S.H - y0 - S.m - gap * (n - 1)) / n) : S.H - y0 - S.m;
                const x = S.tall ? S.m : S.m + i * (w + gap), y = S.tall ? y0 + i * (h + gap) : y0;
                const hot = acc && i === n - 1 - (n === 3 ? 1 : 0);
                out.push(box(S, { x, y, w, h, c: hot ? S.acc : S.card }));
                const ink = hot ? '#ffffff' : S.cardInk;
                const p = R(36 * S.u);
                out.push(head(S, { x: x + p, y: y + p, w: w - 2 * p, h: th(R(40 * S.u), 1), fs: R(40 * S.u), c: ink, al: S.tall ? 'l' : 'c', tx: name }));
                out.push(head(S, { x: x + p, y: y + p + th(R(40 * S.u), 1) + R(10 * S.u), w: w - 2 * p, h: th(R(84 * S.u), 1), fs: R(84 * S.u), c: hot ? '#ffffff' : S.acc, al: S.tall ? 'l' : 'c', tx: price, cs: undefined }));
                if (!S.tall) out.push(text(S, { x: x + p, y: y + p + th(R(40 * S.u), 1) + th(R(84 * S.u), 1) + R(40 * S.u), w: w - 2 * p, h: R(220 * S.u), fs: R(28 * S.u), lh: 1.7, c: hot ? 'rgba(255,255,255,0.9)' : S.sub, al: 'c', tx: 'What you get\nOne more thing\nAnd another' }));
            });
            return out;
        }],
        ['closing', 'Thank you', 'Closing', (S, v) => {
            const c = v & 1, acc = v & 2, qa = v & 4;
            const fs = R((S.tall ? 130 : 150) * S.u);
            const out = [];
            const y = R(S.H * (S.tall ? 0.32 : 0.28));
            out.push(head(S, { x: S.m, y, w: S.cw, h: th(fs, S.tall ? 2 : 1), fs, al: c || S.tall ? 'c' : 'l', tx: qa ? 'Questions?' : 'Thank you!' }));
            const y2 = y + th(fs, S.tall ? 2 : 1) + R(30 * S.u);
            if (acc) out.push(accentBar(S, c || S.tall ? R(S.W / 2 - 55 * S.u) : S.m, y2));
            out.push(text(S, { x: S.m, y: y2 + R(50 * S.u), w: S.cw, h: R(160 * S.u), fs: R(38 * S.u), lh: 1.5, c: S.sub, al: c || S.tall ? 'c' : 'l', tx: 'hello@yourbusiness.ph\nfacebook.com/yourpage' }));
            return out;
        }],
    ];

    const VARIANT = ['', 'centred', 'with an accent', 'centred, with an accent', 'roomy', 'centred, roomy', 'with an accent, roomy', 'centred, with an accent, roomy'];
    const VARIANT_SIDE = ['', 'mirrored', 'with an accent', 'mirrored, with an accent', 'big', 'mirrored, big', 'with an accent, big', 'mirrored, with an accent, big'];
    const SIDED = new Set(['textpic', 'picfull', 'pichalf', 'chart', 'compare', 'gallery']);

    /** The categories layouts and templates are sorted in. */
    L.CATEGORIES = ['Title', 'Section', 'Text', 'Picture', 'Columns', 'Quote', 'Numbers', 'Steps', 'Agenda', 'Team', 'Chart', 'Closing'];

    /** The 200 layouts for a W x H deck: [{key, name, cat, make(style) → elements}]. */
    L.layouts = function (W, H) {
        const out = [];
        STRUCTS.forEach(([key, name, cat, fn]) => {
            for (let v = 0; v < 8; v++) {
                const label = (SIDED.has(key) ? VARIANT_SIDE : VARIANT)[v];
                out.push({
                    key: key + '-' + v, name: name + (label ? ' · ' + label : ''), cat,
                    make: (look) => fn(look && look.W ? look : geo(W, H, look || L.styleOf(null, W, H)), v),
                });
            }
        });
        return out;
    };

    // ------------------------------------------------------------------
    // Decoration (templates): shapes behind the words, in a theme's colours
    // ------------------------------------------------------------------

    function deco(S, kind, alt) {
        const W = S.W, H = S.H, u = S.u, M = Math.max(W, H), out = [];
        const add = (o) => out.push(Object.assign({ id: uid(), t: 'shape', lock: 1 }, o));
        const a = alt ? '#ffffff' : S.acc, b = alt ? '#ffffff' : S.acc2;
        switch (kind) {
            case 'blobs':
                add({ sh: 'blob1', x: R(W - M * 0.34), y: R(-M * 0.12), w: R(M * 0.46), h: R(M * 0.46), c: hexA(a, alt ? 0.14 : 0.16) });
                add({ sh: 'blob2', x: R(-M * 0.14), y: R(H - M * 0.26), w: R(M * 0.36), h: R(M * 0.36), c: hexA(b, alt ? 0.12 : 0.14) });
                break;
            case 'circles':
                add({ sh: 'ellipse', x: R(W - M * 0.22), y: R(-M * 0.1), w: R(M * 0.32), h: R(M * 0.32), c: hexA(a, 0.14) });
                add({ sh: 'ring', x: R(W - M * 0.12), y: R(M * 0.12), w: R(M * 0.16), h: R(M * 0.16), c: hexA(b, 0.4) });
                add({ sh: 'ellipse', x: R(-M * 0.06), y: R(H - M * 0.12), w: R(M * 0.16), h: R(M * 0.16), c: hexA(b, 0.16) });
                break;
            case 'glow':
                add({ sh: 'ellipse', x: R(W * 0.55), y: R(-H * 0.35), w: R(M * 0.6), h: R(M * 0.6), c: hexA(a, 0.18), fx: { bl: R(90 * u) } });
                add({ sh: 'ellipse', x: R(-W * 0.15), y: R(H * 0.55), w: R(M * 0.45), h: R(M * 0.45), c: hexA(b, 0.16), fx: { bl: R(90 * u) } });
                break;
            case 'confetti':
                for (let i = 0; i < 14; i++) {
                    const sx = (Math.sin(i * 12.9898) * 43758.5453) % 1, sy = (Math.sin(i * 78.233) * 12345.678) % 1;
                    const edge = i % 2 ? Math.abs(sx) * 0.18 : 0.82 + Math.abs(sx) * 0.18;
                    add({ sh: ['rect', 'ellipse', 'triangle', 'sparkle'][i % 4], x: R(W * edge), y: R(H * Math.abs(sy)), w: R(26 * u), h: R((i % 4 === 0 ? 12 : 26) * u), r: R(Math.abs(sx) * 180), c: [S.acc, S.acc2, '#facc15', '#22c55e'][i % 4], o: alt ? 0.9 : 0.85 });
                }
                break;
            case 'leaves':
                add({ sh: 'drop', x: R(W - 220 * u), y: R(-60 * u), w: R(200 * u), h: R(300 * u), r: 200, c: hexA(a, 0.18) });
                add({ sh: 'drop', x: R(W - 120 * u), y: R(40 * u), w: R(130 * u), h: R(200 * u), r: 230, c: hexA(b, 0.28) });
                add({ sh: 'drop', x: R(-40 * u), y: R(H - 240 * u), w: R(170 * u), h: R(260 * u), r: 40, c: hexA(a, 0.14) });
                break;
            case 'waves':
                add({ sh: 'wave', x: 0, y: R(H - H * 0.22), w: W, h: R(H * 0.22), c: hexA(a, 0.16) });
                add({ sh: 'wave', x: R(-W * 0.1), y: R(H - H * 0.14), w: R(W * 1.2), h: R(H * 0.14), c: hexA(b, 0.2), fh: 1 });
                break;
            case 'sun':
                add({ sh: 'half', x: R(W - M * 0.34), y: R(H - M * 0.17), w: R(M * 0.34), h: R(M * 0.17), c: hexA(a, 0.22) });
                add({ sh: 'half', x: R(W - M * 0.26), y: R(H - M * 0.13), w: R(M * 0.26), h: R(M * 0.13), c: hexA(b, 0.3) });
                break;
            case 'line':
                add({ sh: 'rect', x: S.m, y: R(S.m * 0.5), w: R(60 * u), h: R(6 * u), c: a });
                break;
            case 'stripe':
                add({ sh: 'rect', x: 0, y: 0, w: R(24 * u), h: H, c: a });
                break;
            case 'bubbles':
                [[0.86, 0.12, 0.16], [0.94, 0.32, 0.08], [0.06, 0.82, 0.12], [0.16, 0.94, 0.05]].forEach(([x, y, s], i) => add({ sh: 'ellipse', x: R(W * x - M * s / 2), y: R(H * y - M * s / 2), w: R(M * s), h: R(M * s), c: hexA(i % 2 ? b : a, 0.22) }));
                break;
            case 'band':
                add({ sh: 'rect', x: 0, y: 0, w: W, h: R(18 * u), c: a });
                add({ sh: 'rect', x: 0, y: R(18 * u), w: R(W * 0.3), h: R(6 * u), c: b });
                break;
            case 'frame':
                add({ sh: 'rect', x: R(28 * u), y: R(28 * u), w: R(W - 56 * u), h: R(H - 56 * u), c: 'none', st: hexA(a, 0.7), sw: R(3 * u) });
                add({ sh: 'diamond', x: R(W / 2 - 14 * u), y: R(14 * u), w: R(28 * u), h: R(28 * u), c: a });
                break;
            case 'neon':
                add({ sh: 'ring', x: R(W - M * 0.2), y: R(-M * 0.06), w: R(M * 0.26), h: R(M * 0.26), c: a, fx: { gl: { c: a, b: R(40 * u) } }, o: 0.8 });
                add({ sh: 'triangle', x: R(M * 0.02), y: R(H - M * 0.14), w: R(M * 0.12), h: R(M * 0.1), c: 'none', st: b, sw: R(6 * u), fx: { gl: { c: b, b: R(30 * u) } } });
                break;
            case 'dots':
                add({ sh: 'ellipse', x: R(W - 180 * u), y: R(70 * u), w: R(90 * u), h: R(90 * u), c: hexA(b, 0.85) });
                break;
            case 'arches':
                add({ sh: 'half', x: R(W - 360 * u), y: R(H - 180 * u), w: R(360 * u), h: R(180 * u), c: hexA(a, 0.85) });
                add({ sh: 'half', x: R(W - 270 * u), y: R(H - 135 * u), w: R(180 * u), h: R(135 * u), c: hexA(b, 0.85) });
                break;
            case 'corners':
                add({ sh: 'quarter', x: 0, y: R(H - 260 * u), w: R(260 * u), h: R(260 * u), c: hexA(a, 0.22) });
                add({ sh: 'quarter', x: R(W - 200 * u), y: 0, w: R(200 * u), h: R(200 * u), r: 180, c: hexA(b, 0.22) });
                break;
            case 'retro':
                add({ sh: 'burst', x: R(W - 300 * u), y: R(-80 * u), w: R(360 * u), h: R(360 * u), c: hexA(b, 0.9), lp: { t: 'spin', s: 0.15 } });
                add({ sh: 'star', x: R(50 * u), y: R(H - 170 * u), w: R(120 * u), h: R(120 * u), c: hexA(a, 0.9) });
                break;
            case 'circuit':
                add({ sh: 'rect', x: R(W - 360 * u), y: R(80 * u), w: R(280 * u), h: R(3 * u), c: hexA(a, 0.6) });
                add({ sh: 'ellipse', x: R(W - 90 * u), y: R(72 * u), w: R(18 * u), h: R(18 * u), c: a, fx: { gl: { c: a, b: R(20 * u) } } });
                add({ sh: 'rect', x: R(80 * u), y: R(H - 100 * u), w: R(220 * u), h: R(3 * u), c: hexA(b, 0.6) });
                break;
            case 'tape':
                add({ sh: 'rect', x: R(W - 260 * u), y: R(40 * u), w: R(200 * u), h: R(50 * u), r: 14, c: hexA(a, 0.35) });
                break;
            default:
        }
        return out;
    }

    // ------------------------------------------------------------------
    // Templates: 20 looks × 10 kinds of slide
    // ------------------------------------------------------------------

    const KINDS = [
        ['title', 'Title', 'Title', 0], ['section', 'Section', 'Section', 3], ['agenda', 'Agenda', 'Agenda', 0], ['textpic', 'Text and picture', 'Picture', 0],
        ['three', 'Three points', 'Columns', 2], ['quote', 'Quote', 'Quote', 2], ['stats', 'Numbers', 'Numbers', 6], ['timeline', 'Timeline', 'Steps', 2],
        ['team', 'Team', 'Team', 2], ['closing', 'Thank you', 'Closing', 3],
    ];
    const byKey = new Map(STRUCTS.map((s) => [s[0], s[3]]));

    /** One theme's slide of a kind, for a W x H deck. */
    function templateSlide(theme, kind, W, H, variant) {
        const alt = kind === 'section' || kind === 'closing';
        const look = Object.assign({}, theme);
        if (alt) {
            const base = baseColour(theme.bg2);
            const light = D.isLight(base);
            const darkInk = !D.isLight(theme.ink);
            look.ink = light ? (darkInk ? theme.ink : '#111111') : '#ffffff';
            look.sub = light ? (darkInk ? theme.sub : 'rgba(0,0,0,0.66)') : 'rgba(255,255,255,0.8)';
            if (String(theme.acc).toLowerCase() === String(base).toLowerCase()) look.acc = look.ink;
        }
        const S = geo(W, H, look);
        const els = byKey.get(kind)(S, variant);
        // the words come in one after another, the way the theme does it
        let i = 0;
        for (const el of els) {
            if (el.t === 'text') anim(S, el, i++);
            else if (el.t === 'chart' && theme.an) el.an = { t: 'grow', d: 1.2, dl: 0.3 };
        }
        return { id: uid('s'), bg: JSON.parse(JSON.stringify(alt ? theme.bg2 : theme.bg)), tr: { t: theme.tr || 'fade', d: 0.7 }, els: deco(S, theme.deco, alt).concat(els) };
    }
    L.templateSlide = templateSlide;

    /** The 200 templates for a W x H deck: [{key, name, cat, theme, make() → slide}]. */
    L.templates = function (W, H) {
        const out = [];
        THEMES.forEach((theme) => {
            KINDS.forEach(([kind, name, cat, variant]) => {
                out.push({ key: theme.key + '-' + kind, name: theme.name + ' · ' + name, cat, theme: theme.key, make: () => templateSlide(theme, kind, W, H, variant) });
            });
        });
        return out;
    };

    /** A new deck's first slides in a theme (title, agenda, text and picture, thank you). */
    L.starter = function (themeKey, W, H) {
        const theme = L.theme(themeKey);
        return { v: 1, slides: ['title', 'agenda', 'textpic', 'closing'].map((k) => templateSlide(theme, k, W, H, (KINDS.find((x) => x[0] === k) || [])[3] || 0)) };
    };

    // ------------------------------------------------------------------
    // Backgrounds to pick from
    // ------------------------------------------------------------------

    const COLORS = ['#ffffff', '#f8fafc', '#f3f4f6', '#fef3c7', '#fff7ed', '#fdf2f8', '#f5f3ff', '#eef2ff', '#ecfeff', '#f0fdf4', '#f5efe3', '#e2e8f0',
        '#0f1024', '#111827', '#0a0a0a', '#1e1b4b', '#1e3a8a', '#0c4a6e', '#064e3b', '#3f1d0b', '#4c0519', '#6e5bff', '#ff5c4d', '#f97316',
        '#facc15', '#22c55e', '#06b6d4', '#ec4899', '#8b5cf6', '#14b8a6'];
    const GRADS = [['#6e5bff', '#ff5c4d'], ['#5b45f2', '#2a1d8f'], ['#f97316', '#ec4899'], ['#fb7185', '#f59e0b'], ['#10b981', '#0d9488'], ['#0284c7', '#06b6d4'],
        ['#7c3aed', '#db2777'], ['#1e3a8a', '#0ea5e9'], ['#0b0d22', '#1b1f45'], ['#111827', '#374151'], ['#fdf2f8', '#eef2ff'], ['#ecfeff', '#e0f2fe'],
        ['#fff1e6', '#ffe4e6'], ['#f0fdf4', '#ecfeff'], ['#fef3c7', '#fde68a'], ['#c4b5fd', '#fbcfe8'], ['#22d3ee', '#a78bfa'], ['#facc15', '#f97316'],
        ['#0f0f14', '#3a2f12'], ['#134e4a', '#065f46'], ['#be123c', '#7f1d1d'], ['#f43f5e', '#8b5cf6'], ['#a3e635', '#22c55e'], ['#e0e7ff', '#c7d2fe']];
    L.BACKGROUNDS = {
        colors: COLORS.map((c) => ({ t: 'color', c })),
        gradients: GRADS.map(([c, c2], i) => ({ t: 'grad', c, c2, ang: [135, 160, 120, 180][i % 4], rad: i % 6 === 5 ? 1 : undefined })),
        patterns: Object.keys(D.PATTERNS).flatMap((p) => [{ t: 'pat', p, c: '#ffffff', pc: '#e6e8f2' }, { t: 'pat', p, c: '#0f1024', pc: '#262a4c' }]),
        animated: Object.keys(D.ANIMATED).flatMap((a, i) => [
            { t: 'anim', a, c: '#0b0d22', c2: '#6e5bff', c3: '#ff5c4d' },
            { t: 'anim', a, c: ['#07263b', '#1a0b2e', '#0b1f14', '#2a0a12', '#0d0221', '#1c1206'][i], c2: ['#38bdf8', '#f472b6', '#34d399', '#fb7185', '#00e5ff', '#facc15'][i], c3: ['#67e8f9', '#a78bfa', '#facc15', '#f59e0b', '#ff2fd6', '#f97316'][i] },
        ]),
        brand: [{ t: 'grad', c: brand.primary, c2: brand.accent, ang: 135 }, { t: 'color', c: brand.primary }, { t: 'grad', c: brand.primary, c2: shade(brand.primary, -0.4), ang: 160 }],
    };
})();
