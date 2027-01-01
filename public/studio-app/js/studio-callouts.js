/*
 * Meetly video editor: promo cards (Studio.R.callouts), loaded after studio-layers.js.
 *
 * A promo card is an item of type 'callout' on an overlay track:
 *   { type: 'callout', callout: { kind, look, f: { its words }, o: { its options }, col?: { bg, fg, ac }, font?,
 *     pic? (a picture opened in Media: a logo, a face), t0? }, box: { x, y, w, rot }, enter, exit, loop, opacity }
 *
 *   kind  what it is (R.CALLOUT_KINDS): Sponsored by, Subscribe with its bell, a comment, moving words, Like &
 *         share, Follow, a button to press, a phone notification, a LIVE badge, stars, Up next;
 *   look  how it looks (R.CALLOUT_LOOKS): the same 20 for every kind.
 *
 * Each is drawn in code in a box 1000 wide (and 1000 / ar high), so it is sharp at any size and its height
 * follows its width. What moves inside it (the pointer pressing Subscribe, the bell ringing, the words going by,
 * the stars lighting up) follows the card's own time, so the preview and the MP4 export draw the same frames.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio && Studio.R;
    if (!R) return;
    const CO = R.callouts = {};
    // drawn on the picture, with a sound when it comes in (like a sticker)
    const wasVisual = R.isVisual;
    R.isVisual = (item) => wasVisual(item) || item.type === 'callout';
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const ease = (p) => 1 - Math.pow(1 - clamp(p, 0, 1), 3);
    const lerp = (a, b, p) => a + (b - a) * p;
    const DW = 1000;

    // ------------------------------------------------------------------
    // The looks (the same 20 for every kind)
    // ------------------------------------------------------------------

    /*
     * bg: the card (a colour, [from, to] for a gradient, or 'none'); fg / sub: its words; hi: small words and icons
     * on the card; ac / acFg: buttons and badges and the words on them; done / doneFg: a button once pressed;
     * font / font2: big and small words; r: round corners (a share of the short side); line / lw: an edge;
     * shadow: soft | hard (hard / hd: its colour and offset); extrude / ex: a 3D bottom; glow: a neon light;
     * glass: see-through with a shine; deco: double | hud | tape | bar; tfx: glow | gold (the big words);
     * tsh: a shadow under the words (no card behind them); upper / ls: capitals and letter spacing; tilt: degrees;
     * star: the stars' colour. '@primary', '@accent' and '@heading' are the project's brand look; 'auto' reads on bg.
     */
    const LOOKS = R.CALLOUT_LOOKS = [
        { key: 'classic', label: 'Classic', bg: '#ffffff', fg: '#0f0f0f', sub: '#606060', hi: '#e8002d', ac: '#ff0033', acFg: '#ffffff', done: '#ececec', doneFg: '#0f0f0f', font: 'Poppins', r: 0.22, shadow: 'soft' },
        { key: 'dark', label: 'Dark', bg: '#121212', fg: '#ffffff', sub: '#aaaaaa', hi: '#ff5470', ac: '#ff0033', acFg: '#ffffff', done: '#303030', doneFg: '#ffffff', font: 'Poppins', r: 0.22, shadow: 'soft' },
        { key: 'lemon', label: 'Lemon', bg: '#fffdf5', fg: '#1c1d16', sub: '#6b6a5c', hi: '#b45309', ac: '#ffd43b', acFg: '#1c1d16', done: '#f1ecd9', doneFg: '#1c1d16', font: 'Plus Jakarta Sans', r: 0.3, shadow: 'soft', line: '#ffd43b', lw: 6, star: '#f59f00' },
        { key: 'brand', label: 'Your brand', bg: '@primary', fg: 'auto', sub: 'auto', hi: 'auto', ac: '@accent', acFg: 'auto', done: 'rgba(255,255,255,0.24)', doneFg: 'auto', font: '@heading', font2: '@body', r: 0.25, shadow: 'soft' },
        { key: 'glass', label: 'Glass', bg: 'rgba(255,255,255,0.16)', glass: true, fg: '#ffffff', sub: 'rgba(255,255,255,0.82)', hi: '#ffe14d', ac: '#ffffff', acFg: '#111111', done: 'rgba(255,255,255,0.26)', doneFg: '#ffffff', font: 'Inter', r: 0.3, shadow: 'soft', tsh: true },
        { key: 'neon', label: 'Neon', bg: 'rgba(10,6,28,0.9)', fg: '#ffffff', sub: '#cdbfff', hi: '#22e7ff', ac: '#ff2bd6', acFg: '#ffffff', done: '#2a1d55', doneFg: '#ffffff', font: 'Righteous', font2: 'Inter', r: 0.3, line: '#22e7ff', lw: 4, glow: '#22e7ff', tfx: 'glow', star: '#ff2bd6' },
        { key: 'violet', label: 'Violet', bg: ['#7c3aed', '#ec4899'], fg: '#ffffff', sub: 'rgba(255,255,255,0.86)', hi: '#ffe14d', ac: '#ffffff', acFg: '#7c3aed', done: 'rgba(255,255,255,0.24)', doneFg: '#ffffff', font: 'Montserrat', r: 0.28, shadow: 'soft', star: '#ffe14d' },
        { key: 'sunset', label: 'Sunset', bg: ['#ff8a00', '#ff2d55'], fg: '#ffffff', sub: 'rgba(255,255,255,0.88)', hi: '#fff3b0', ac: '#ffffff', acFg: '#ff2d55', done: 'rgba(255,255,255,0.26)', doneFg: '#ffffff', font: 'Poppins', r: 0.5, shadow: 'soft', star: '#fff3b0' },
        { key: 'ocean', label: 'Ocean', bg: ['#1d4ed8', '#06b6d4'], fg: '#ffffff', sub: 'rgba(255,255,255,0.86)', hi: '#b9f3ff', ac: '#ffffff', acFg: '#1d4ed8', done: 'rgba(255,255,255,0.24)', doneFg: '#ffffff', font: 'Nunito', r: 0.35, shadow: 'soft', star: '#ffe14d' },
        { key: 'comic', label: 'Comic', bg: '#ffe14d', fg: '#111111', sub: '#3a3a3a', hi: '#e11d48', ac: '#e11d48', acFg: '#ffffff', done: '#ffffff', doneFg: '#111111', font: 'Bangers', font2: 'Nunito', r: 0.08, line: '#111111', lw: 7, shadow: 'hard', hard: '#111111', hd: 12, upper: true, ls: 0.03, star: '#e11d48' },
        { key: 'retro', label: 'Retro', bg: '#fff1d6', fg: '#3b2314', sub: '#7a4e2d', hi: '#d9480f', ac: '#d9480f', acFg: '#fff1d6', done: '#f4dcb0', doneFg: '#3b2314', font: 'Abril Fatface', font2: 'Courier Prime', r: 0.14, line: '#3b2314', lw: 4, deco: 'double', shadow: 'hard', hard: '#d9480f', hd: 10, star: '#d9480f' },
        { key: 'minimal', label: 'Minimal', bg: 'none', fg: '#ffffff', sub: 'rgba(255,255,255,0.86)', hi: '#ffd43b', ac: '#ffffff', acFg: '#111111', done: 'rgba(255,255,255,0.22)', doneFg: '#ffffff', font: 'Inter', r: 0.2, deco: 'bar', tsh: true, star: '#ffd43b' },
        { key: 'outline', label: 'Outline', bg: 'rgba(0,0,0,0.2)', fg: '#ffffff', sub: 'rgba(255,255,255,0.86)', hi: '#ffd43b', ac: '#ffffff', acFg: '#111111', done: 'rgba(255,255,255,0.22)', doneFg: '#ffffff', font: 'Montserrat', r: 0.5, line: '#ffffff', lw: 5, tsh: true, star: '#ffd43b' },
        { key: 'block', label: 'Bold block', bg: '#111111', fg: '#ffd43b', sub: '#ffffff', hi: '#ffffff', ac: '#ffd43b', acFg: '#111111', done: '#2b2b2b', doneFg: '#ffd43b', font: 'Anton', font2: 'Oswald', r: 0, shadow: 'hard', hard: '#ffd43b', hd: 12, upper: true, ls: 0.02, star: '#ffd43b' },
        { key: 'paper', label: 'Paper note', bg: '#fffdf7', fg: '#262626', sub: '#555555', hi: '#e03131', ac: '#ff6b6b', acFg: '#ffffff', done: '#f1efe6', doneFg: '#262626', font: 'Permanent Marker', font2: 'Caveat', r: 0.04, shadow: 'soft', deco: 'tape', tilt: -1.6, star: '#f59f00' },
        { key: 'luxe', label: 'Gold luxe', bg: '#0d0b08', fg: '#f3e2b3', sub: '#cdb77e', hi: '#d4af37', ac: ['#f6d365', '#b8860b'], acFg: '#1a1204', done: '#2a2418', doneFg: '#f3e2b3', font: 'Playfair Display', font2: 'Montserrat', r: 0.12, line: ['#f6d365', '#8a6414'], lw: 3, tfx: 'gold', shadow: 'soft', star: '#e6c15a' },
        { key: 'pastel', label: 'Pastel', bg: '#ffe4f0', fg: '#4a2b3f', sub: '#8a5a78', hi: '#8b5cf6', ac: '#b794f6', acFg: '#ffffff', done: '#f3d3e3', doneFg: '#4a2b3f', font: 'Fredoka', r: 0.45, shadow: 'soft', star: '#f59f00' },
        { key: 'tech', label: 'Tech', bg: 'rgba(3,20,30,0.86)', fg: '#dffbff', sub: '#7fdfff', hi: '#00e5ff', ac: '#00e5ff', acFg: '#00131a', done: '#0f3b4a', doneFg: '#dffbff', font: 'Space Grotesk', font2: 'Courier Prime', r: 0, line: 'rgba(0,229,255,0.5)', lw: 2, deco: 'hud', upper: true, ls: 0.06, star: '#00e5ff' },
        { key: 'pop3d', label: '3D pop', bg: '#3b82f6', fg: '#ffffff', sub: '#dbeafe', hi: '#facc15', ac: '#facc15', acFg: '#111111', done: '#1e40af', doneFg: '#ffffff', font: 'Lilita One', font2: 'Nunito', r: 0.32, extrude: '#1e3a8a', ex: 16, star: '#facc15' },
        { key: 'sticker', label: 'Sticker', bg: '#ff4f86', fg: '#ffffff', sub: '#ffe3ee', hi: '#fff3b0', ac: '#ffffff', acFg: '#ff4f86', done: '#c2185b', doneFg: '#ffffff', font: 'Luckiest Guy', font2: 'Nunito', r: 0.5, line: '#ffffff', lw: 12, shadow: 'soft', star: '#fff3b0' },
    ];
    const LOOK = Object.fromEntries(LOOKS.map((l) => [l.key, l]));

    const HEX = /^#([0-9a-f]{6})$/i;
    function luma(hex) {
        const m = HEX.exec(String(hex || ''));
        if (!m) return 0.5;
        const n = parseInt(m[1], 16);
        return (0.299 * ((n >> 16) & 255) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255)) / 255;
    }
    const first = (c) => (Array.isArray(c) ? c[0] : c);
    const ink = (bg) => (luma(first(bg)) > 0.62 ? '#111111' : '#ffffff');
    const faded = (hex, a) => {
        const m = HEX.exec(String(hex || ''));
        if (!m) return hex;
        const n = parseInt(m[1], 16);
        return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    };

    /** The brand colours and fonts of the project being drawn. */
    function brand() {
        const c = R.fx && R.fx.colors ? R.fx.colors() : { primary: '#556ee6', accent: '#f1b44c' };
        let heading = 'Poppins', body = 'Inter';
        try {
            const p = R.current, env = R.currentEnv, th = p && env && env.theme ? env.theme(p.themeId) : null;
            if (th) (heading = th.headingFont || heading), (body = th.bodyFont || body);
        } catch (e) { /* the defaults then */ }
        return { primary: c.primary, accent: c.accent, heading, body };
    }

    /** The look of a card, with the brand filled in and its own colours and font on top. */
    function lookOf(c) {
        const L = Object.assign({}, LOOK[c.look] || LOOKS[0]);
        if (Object.values(L).some((v) => typeof v === 'string' && v.charAt(0) === '@')) {
            const b = brand();
            for (const k of Object.keys(L)) {
                if (L[k] === '@primary') L[k] = b.primary;
                else if (L[k] === '@accent') L[k] = b.accent;
                else if (L[k] === '@heading') L[k] = b.heading;
                else if (L[k] === '@body') L[k] = b.body;
            }
        }
        const col = c.col || {};
        if (HEX.test(col.bg || '')) {
            L.bg = col.bg;
            L.glass = false;
            // words that would not read on the new colour turn dark or light (until their own colour is chosen)
            const near = (c, d) => HEX.test(c || '') && Math.abs(luma(c) - luma(col.bg)) < d;
            if (!HEX.test(col.fg || '') && near(L.fg, 0.4)) (L.fg = ink(col.bg)), (L.sub = faded(L.fg, 0.8));
            if (near(L.hi, 0.25)) L.hi = HEX.test(L.fg) ? L.fg : ink(col.bg);
        }
        if (HEX.test(col.fg || '')) (L.fg = col.fg), (L.sub = faded(col.fg, 0.8));
        if (HEX.test(col.ac || '')) (L.ac = col.ac), (L.acFg = ink(col.ac)), (L.hi = col.ac);
        const plate = L.bg === 'none' ? '#333333' : first(L.bg);
        if (L.fg === 'auto') L.fg = ink(plate);
        if (L.sub === 'auto') L.sub = faded(ink(plate), 0.8);
        if (L.hi === 'auto') L.hi = luma(first(L.ac)) > 0.5 === luma(plate) > 0.5 ? ink(plate) : first(L.ac);
        if (L.acFg === 'auto') L.acFg = ink(L.ac);
        if (L.doneFg === 'auto') L.doneFg = ink(plate);
        if (c.font) L.font = L.font2 = c.font;
        if (!L.font2) L.font2 = L.font;
        return L;
    }

    // ------------------------------------------------------------------
    // Drawing helpers (in the card's own units: 1000 wide)
    // ------------------------------------------------------------------

    function rr(g, x, y, w, h, r) {
        r = Math.max(0, Math.min(r, w / 2, h / 2));
        g.beginPath();
        g.moveTo(x + r, y);
        g.arcTo(x + w, y, x + w, y + h, r);
        g.arcTo(x + w, y + h, x, y + h, r);
        g.arcTo(x, y + h, x, y, r);
        g.arcTo(x, y, x + w, y, r);
        g.closePath();
    }
    function paintOf(g, spec, x, y, w, h) {
        if (!Array.isArray(spec)) return spec;
        const gr = g.createLinearGradient(x, y, x + w, y + h);
        spec.forEach((c, i) => gr.addColorStop(i / Math.max(1, spec.length - 1), c));
        return gr;
    }
    const noShadow = (g) => {
        g.shadowColor = 'transparent';
        g.shadowBlur = 0;
        g.shadowOffsetX = 0;
        g.shadowOffsetY = 0;
    };

    /**
     * A card or a button in the look. o: { fill (instead of the look's card), line ('none': no edge), r (round
     * corners, a share of the short side), flat (no shadow), plain (no decoration) }.
     */
    function plate(g, k, x, y, w, h, o) {
        o = o || {};
        const L = k.L, px = k.px;
        const bg = o.fill !== undefined ? o.fill : L.bg;
        const r = (o.r !== undefined ? o.r : L.r) * Math.min(w, h);
        const line = o.line !== undefined ? o.line : L.line;
        g.save();
        if (bg && bg !== 'none') {
            if (!o.flat && L.extrude) {
                g.fillStyle = L.extrude;
                rr(g, x, y + (L.ex || 12), w, h, r);
                g.fill();
            }
            if (!o.flat && L.shadow === 'hard') {
                g.fillStyle = L.hard;
                rr(g, x + L.hd, y + L.hd, w, h, r);
                g.fill();
            }
            if (!o.flat && L.shadow === 'soft') {
                g.shadowColor = 'rgba(0,0,0,0.32)';
                g.shadowBlur = 34 * px;
                g.shadowOffsetY = 10 * px;
            }
            if (!o.flat && L.glow) {
                g.shadowColor = L.glow;
                g.shadowBlur = 30 * px;
                g.shadowOffsetY = 0;
            }
            g.fillStyle = paintOf(g, bg, x, y, w, h);
            rr(g, x, y, w, h, r);
            g.fill();
            noShadow(g);
            if (L.glass && !o.plain) {
                const gr = g.createLinearGradient(0, y, 0, y + h);
                gr.addColorStop(0, 'rgba(255,255,255,0.34)');
                gr.addColorStop(0.5, 'rgba(255,255,255,0.06)');
                gr.addColorStop(1, 'rgba(255,255,255,0)');
                g.fillStyle = gr;
                rr(g, x, y, w, h, r);
                g.fill();
                g.strokeStyle = 'rgba(255,255,255,0.55)';
                g.lineWidth = 3;
                rr(g, x + 1.5, y + 1.5, w - 3, h - 3, Math.max(0, r - 1.5));
                g.stroke();
            }
            if (L.deco === 'hud' && !o.plain) {
                g.save();
                rr(g, x, y, w, h, r);
                g.clip();
                g.fillStyle = 'rgba(0,229,255,0.07)';
                for (let yy = y; yy < y + h; yy += 9) g.fillRect(x, yy, w, 3);
                g.restore();
            }
        }
        if (line && line !== 'none') {
            const lw = L.lw || 4;
            g.lineWidth = lw;
            g.strokeStyle = paintOf(g, line, x, y, w, h);
            if (L.glow) {
                g.shadowColor = L.glow;
                g.shadowBlur = 18 * px;
            }
            rr(g, x + lw / 2, y + lw / 2, w - lw, h - lw, Math.max(0, r - lw / 2));
            g.stroke();
            noShadow(g);
            if (L.deco === 'double' && !o.plain) {
                g.lineWidth = lw * 0.5;
                rr(g, x + lw * 2.6, y + lw * 2.6, w - lw * 5.2, h - lw * 5.2, Math.max(0, r - lw * 2.6));
                g.stroke();
            }
        }
        if (!o.plain) {
            if (L.deco === 'hud') {
                const s = Math.min(w, h) * 0.2;
                g.strokeStyle = L.hi;
                g.lineWidth = 5;
                g.lineCap = 'square';
                [[x, y, 1, 1], [x + w, y, -1, 1], [x, y + h, 1, -1], [x + w, y + h, -1, -1]].forEach(([cx, cy, sx, sy]) => {
                    g.beginPath();
                    g.moveTo(cx + sx * 2.5, cy + sy * s);
                    g.lineTo(cx + sx * 2.5, cy + sy * 2.5);
                    g.lineTo(cx + sx * s, cy + sy * 2.5);
                    g.stroke();
                });
            } else if (L.deco === 'tape') {
                g.fillStyle = 'rgba(236,222,180,0.82)';
                [[x + 24, y - 6, -0.5], [x + w - 24, y - 6, 0.5]].forEach(([tx, ty, a]) => {
                    g.save();
                    g.translate(tx, ty);
                    g.rotate(a);
                    g.fillRect(-46, -16, 92, 32);
                    g.restore();
                });
            } else if (L.deco === 'bar') {
                g.fillStyle = L.hi;
                rr(g, x, y + h * 0.14, 9, h * 0.72, 4.5);
                g.fill();
            }
        }
        g.restore();
    }

    /** Sets the font of some words in the look: role head | body | label. */
    function fontFor(g, k, size, o) {
        const L = k.L, role = o.role || 'head';
        const fam = role === 'head' ? L.font : L.font2;
        const wt = o.weight || (role === 'body' ? 500 : role === 'label' ? 700 : 800);
        g.font = R.font(wt, size, fam);
        const ls = o.ls !== undefined ? o.ls : role === 'label' ? 0.1 : role === 'head' ? L.ls || 0 : 0;
        if ('letterSpacing' in g) g.letterSpacing = (ls * size).toFixed(2) + 'px';
    }
    const wordsOf = (k, s, o) => {
        let str = String(s === undefined || s === null ? '' : s);
        if (o.upper === true || (o.upper !== false && (o.role === 'label' || ((o.role || 'head') === 'head' && k.L.upper)))) str = str.toUpperCase();
        return str;
    };
    const unspace = (g) => {
        if ('letterSpacing' in g) g.letterSpacing = '0px';
    };

    /** How wide some words are (shrunk to maxW as say() would). */
    function measure(g, k, s, size, o) {
        o = o || {};
        const str = wordsOf(k, s, o);
        fontFor(g, k, size, o);
        let w = g.measureText(str).width;
        if (o.maxW && w > o.maxW) w = o.maxW;
        unspace(g);
        return w;
    }

    /**
     * Writes words in the look, middle-aligned on y. o: { role, weight, color, align, maxW (shrinks, then cuts
     * with …), min (how far it may shrink), upper, ls, plain (no glow or gold) }. Gives back their width.
     */
    function say(g, k, s, x, y, size, o) {
        o = o || {};
        const L = k.L, role = o.role || 'head';
        let str = wordsOf(k, s, o);
        if (!str) return 0;
        let px = size;
        fontFor(g, k, px, o);
        let w = g.measureText(str).width;
        if (o.maxW && w > o.maxW) {
            // smaller first (fonts come in whole pixels, so a step at a time to the last that fits), then cut
            const least = Math.max(1, Math.floor(size * (o.min || 0.6)));
            px = Math.max(least, Math.floor((px * o.maxW) / w));
            fontFor(g, k, px, o);
            w = g.measureText(str).width;
            while (w > o.maxW && px > least) {
                fontFor(g, k, --px, o);
                w = g.measureText(str).width;
            }
            while (w > o.maxW && str.length > 1) {
                str = str.slice(0, -2).trimEnd() + '…';
                w = g.measureText(str).width;
            }
        }
        g.textAlign = o.align || 'left';
        g.textBaseline = 'middle';
        const col = o.color || (role === 'body' ? L.sub : role === 'label' ? L.hi : L.fg);
        g.save();
        if (L.tsh && !o.noSh) {
            g.shadowColor = 'rgba(0,0,0,0.6)';
            g.shadowBlur = px * 0.28 * k.px;
            g.shadowOffsetY = px * 0.05 * k.px;
        }
        let fill = col;
        if (!o.plain && role === 'head' && !o.color) {
            if (L.tfx === 'glow') {
                g.shadowColor = L.glow || col;
                g.shadowBlur = px * 0.45 * k.px;
            } else if (L.tfx === 'gold') {
                fill = g.createLinearGradient(0, y - px / 2, 0, y + px / 2);
                fill.addColorStop(0, '#fff3c8');
                fill.addColorStop(0.5, '#e6c15a');
                fill.addColorStop(1, '#a87a1c');
            }
        }
        g.fillStyle = Array.isArray(fill) ? paintOf(g, fill, x, y - px / 2, w, px) : fill;
        g.fillText(str, x, y + px * 0.04);
        g.restore();
        unspace(g);
        return w;
    }

    /** Words broken into at most max lines of maxW (the last one cut with …), in the font set last. */
    function lines(g, str, maxW, max) {
        const out = [];
        let line = '';
        for (const word of String(str || '').split(/\s+/).filter(Boolean)) {
            const next = line ? line + ' ' + word : word;
            if (!line || g.measureText(next).width <= maxW) line = next;
            else {
                out.push(line);
                line = word;
            }
        }
        if (line) out.push(line);
        if (out.length > max) {
            const keep = out.slice(0, max);
            let last = keep[max - 1] + '…';
            while (g.measureText(last).width > maxW && last.length > 1) last = last.slice(0, -2).trimEnd() + '…';
            keep[max - 1] = last;
            return keep;
        }
        return out;
    }

    /** Words in up to max lines, as big as fits between size and min. Gives back the lines' size and count. */
    function para(g, k, s, x, y, size, min, maxW, max, o) {
        o = o || {};
        let px = size, list = [];
        for (; px >= min; px -= 2) {
            fontFor(g, k, px, o);
            list = lines(g, wordsOf(k, s, o), maxW, 99);
            if (list.length <= max) break;
        }
        px = Math.max(px, min);
        fontFor(g, k, px, o);
        list = lines(g, wordsOf(k, s, o), maxW, max);
        unspace(g);
        const lh = px * (o.lh || 1.22);
        list.forEach((l, i) => say(g, k, l, x, y + i * lh, px, Object.assign({}, o, { upper: false, maxW })));
        return { px, n: list.length, lh };
    }

    // Icons: lucide's shapes (24 × 24), drawn centred on x, y, s wide
    const ICON = {
        bell: ['M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326', 'M10.268 21a2 2 0 0 0 3.464 0'],
        rays: ['M22 8c0-2.3-.8-4.3-2-6', 'M4 2C2.8 3.7 2 5.7 2 8'],
        thumb: ['M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88', 'M7 10v12'],
        thumbDown: ['M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.76a2 2 0 0 0-1.79 1.11L12 22a3.13 3.13 0 0 1-3-3.88', 'M17 14V2'],
        share: ['m15 17 5-5-5-5', 'M4 18v-2a4 4 0 0 1 4-4h12'],
        heart: ['M2 9.5a5.5 5.5 0 0 1 9.591-3.676.56.56 0 0 0 .818 0A5.49 5.49 0 0 1 22 9.5c0 2.29-1.5 4-3 5.5l-5.492 5.313a2 2 0 0 1-3 .019L5 15c-1.5-1.5-3-3.2-3-5.5'],
        chat: ['M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719'],
        save: ['M17 3a2 2 0 0 1 2 2v15a1 1 0 0 1-1.496.868l-4.512-2.578a2 2 0 0 0-1.984 0l-4.512 2.578A1 1 0 0 1 5 20V5a2 2 0 0 1 2-2z'],
        userPlus: ['M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2', 'M5 7a4 4 0 1 0 8 0a4 4 0 1 0-8 0', 'M19 8v6', 'M22 11h-6'],
        check: ['M20 6 9 17l-5-5'],
        badge: ['M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76', 'm16 9-5.5 5.5L8 12'],
        play: ['M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z'],
        link: ['m11 6 1.5-1.5a5 5 0 0 1 8.415 3.51A5 5 0 0 1 19.5 11.5L18 13', 'm13 18-1.5 1.5a5 5 0 0 1-8.415-3.51A5 5 0 0 1 4.5 12.5L6 11', 'm9 15 6-6'],
        cart: ['m2.05 2.05 1.099-.028a1 1 0 0 1 1.008.815l2.69 14.347A1 1 0 0 0 7.83 18H18', 'M4.563 5h16.435a1 1 0 0 1 .981 1.204l-1.026 6.226A2 2 0 0 1 18.962 14H6.25', 'M16 20a2 2 0 1 0 4 0a2 2 0 1 0-4 0', 'M6 20a2 2 0 1 0 4 0a2 2 0 1 0-4 0'],
        download: ['M12 15V3', 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4', 'm7 10 5 5 5-5'],
        calendar: ['M8 2v3', 'M16 2v3', 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z', 'M3 9h18'],
        phone: ['M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384'],
        mail: ['m22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7', 'M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z'],
        arrow: ['M5 12h14', 'm12 5 7 7-7 7'],
        chevron: ['m9 18 6-6-6-6'],
        globe: ['M2 12a10 10 0 1 0 20 0a10 10 0 1 0-20 0', 'M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20', 'M2 12h20'],
        eye: ['M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0', 'M9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0'],
        star: ['M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.12 2.12 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.12 2.12 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.12 2.12 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.12 2.12 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.12 2.12 0 0 0 1.597-1.16z'],
        pointer: ['M13.97 15.76a3 3 0 0 1 1.8-1.8l5.71-2.08a1 1 0 0 0-.1-1.8l-17-7a1 1 0 0 0-1.3 1.3l7 17a1 1 0 0 0 1.86-.04z'],
        note: ['M9 18V5l12-2v13', 'M3 18a3 3 0 1 0 6 0a3 3 0 1 0-6 0', 'M15 16a3 3 0 1 0 6 0a3 3 0 1 0-6 0'],
    };
    const shapes = new Map();
    const pathOf = (d) => {
        if (!shapes.has(d)) shapes.set(d, new Path2D(d));
        return shapes.get(d);
    };
    /** o: { filled (the first shape), fill (its colour), lw, rot (turned about the pivot py, 0–24) } */
    function icon(g, name, x, y, s, col, o) {
        o = o || {};
        const u = s / 24, py = o.py === undefined ? 12 : o.py;
        g.save();
        g.translate(x, y + (py - 12) * u);
        if (o.rot) g.rotate(o.rot);
        g.translate(-12 * u, -py * u);
        g.scale(u, u);
        g.lineWidth = o.lw || 2;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.strokeStyle = col;
        g.fillStyle = o.fill || col;
        (ICON[name] || []).forEach((d, i) => {
            const p = pathOf(d);
            if (o.filled && (i === 0 || o.all)) g.fill(p);
            g.stroke(p);
        });
        g.restore();
    }

    /** The mouse pointer with its tip on x, y (pressing: a little smaller). */
    function pointer(g, x, y, s, press, alpha) {
        if (alpha <= 0.01) return;
        g.save();
        g.globalAlpha *= clamp(alpha, 0, 1);
        const u = (s / 24) * (press ? 0.9 : 1);
        g.translate(x - 3 * u, y - 3 * u);
        g.scale(u, u);
        g.shadowColor = 'rgba(0,0,0,0.35)';
        g.shadowBlur = 3;
        g.shadowOffsetY = 1;
        g.fillStyle = '#ffffff';
        g.strokeStyle = '#111111';
        g.lineWidth = 1.5;
        g.lineJoin = 'round';
        const p = pathOf(ICON.pointer[0]);
        g.fill(p);
        noShadow(g);
        g.stroke(p);
        g.restore();
    }
    /** A ring spreading from a press at time at. */
    function ripple(g, x, y, t, at, size) {
        const p = (t - at) / 0.5;
        if (p < 0 || p > 1) return;
        g.save();
        g.globalAlpha *= 1 - p;
        g.strokeStyle = '#ffffff';
        g.lineWidth = 6;
        g.beginPath();
        g.arc(x, y, (size || 70) * ease(p), 0, TAU);
        g.stroke();
        g.restore();
    }
    /** Where a pointer is along stops [[t, x, y], ...] at t (eased between them), or null before and after. */
    function along(stops, t) {
        if (t < stops[0][0] || t > stops[stops.length - 1][0]) return null;
        for (let i = 1; i < stops.length; i++) {
            const [t1, x1, y1] = stops[i], [t0, x0, y0] = stops[i - 1];
            if (t <= t1) {
                const p = t1 > t0 ? ease((t - t0) / (t1 - t0)) : 1;
                return [lerp(x0, x1, p), lerp(y0, y1, p)];
            }
        }
        return null;
    }
    const press = (t, at) => t >= at - 0.1 && t < at + 0.08;
    /** A pop for a moment at time at: 1 → bigger → 1. */
    const pop = (t, at, much) => {
        const p = (t - at) / 0.35;
        return p < 0 || p > 1 ? 1 : 1 + (much || 0.18) * Math.sin(Math.PI * p);
    };
    const initialOf = (name) => {
        const w = String(name || '').replace(/^[@#\s]+/, '').trim();
        return w ? Array.from(w)[0].toUpperCase() : '?';
    };

    /** A picture (cover) in a rounded box, or the first letter of name on a colour when there is none. */
    function picture(g, k, x, y, w, h, r, name, fill) {
        g.save();
        rr(g, x, y, w, h, r);
        g.clip();
        const src = k.pic;
        if (src && src.el && src.w && src.h) {
            const sc = Math.max(w / src.w, h / src.h), dw = src.w * sc, dh = src.h * sc;
            g.drawImage(src.el, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh);
        } else {
            const bg = fill || k.L.ac;
            g.fillStyle = paintOf(g, bg, x, y, w, h);
            g.fillRect(x, y, w, h);
            say(g, k, initialOf(name), x + w / 2, y + h / 2, h * 0.5, { color: ink(bg), align: 'center', upper: true, plain: true, noSh: true, ls: 0 });
        }
        g.restore();
    }

    /** A shine going across the card every few seconds. */
    function shine(g, k, x, y, w, h, t, every) {
        if (!k.L.bg || k.L.bg === 'none') return;
        const p = ((t + 0.4) % (every || 3.4)) / 0.9;
        if (p > 1) return;
        g.save();
        rr(g, x, y, w, h, k.L.r * Math.min(w, h));
        g.clip();
        const cx = x - w * 0.25 + p * w * 1.5;
        const gr = g.createLinearGradient(cx - 140, 0, cx + 180, 0);
        gr.addColorStop(0, 'rgba(255,255,255,0)');
        gr.addColorStop(0.5, 'rgba(255,255,255,0.42)');
        gr.addColorStop(1, 'rgba(255,255,255,0)');
        g.fillStyle = gr;
        g.beginPath();
        g.moveTo(cx - 100, y + h);
        g.lineTo(cx + 20, y);
        g.lineTo(cx + 150, y);
        g.lineTo(cx + 30, y + h);
        g.closePath();
        g.fill();
        g.restore();
    }

    /** A round button of a colour with an icon on it. */
    function roundIcon(g, k, name, x, y, d, fill, col, o) {
        g.fillStyle = paintOf(g, fill, x - d / 2, y - d / 2, d, d);
        g.beginPath();
        g.arc(x, y, d / 2, 0, TAU);
        g.fill();
        icon(g, name, x, y, d * 0.5, col, o);
    }

    /** The mark of where to follow (drawn simply, in their colours), in a circle d wide. */
    function netMark(g, k, net, x, y, d) {
        const r = d / 2;
        g.save();
        g.beginPath();
        g.arc(x, y, r, 0, TAU);
        g.clip();
        if (net === 'facebook') {
            g.fillStyle = '#1877f2';
            g.fillRect(x - r, y - r, d, d);
            g.fillStyle = '#ffffff';
            g.font = '800 ' + Math.round(d * 0.8) + 'px "Poppins", sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'alphabetic';
            g.fillText('f', x + d * 0.06, y + r * 0.78);
        } else if (net === 'instagram') {
            const gr = g.createLinearGradient(x - r, y + r, x + r, y - r);
            gr.addColorStop(0, '#feda75');
            gr.addColorStop(0.35, '#fa7e1e');
            gr.addColorStop(0.65, '#d62976');
            gr.addColorStop(1, '#4f5bd5');
            g.fillStyle = gr;
            g.fillRect(x - r, y - r, d, d);
            g.strokeStyle = '#ffffff';
            g.lineWidth = d * 0.07;
            rr(g, x - r * 0.52, y - r * 0.52, r * 1.04, r * 1.04, r * 0.3);
            g.stroke();
            g.beginPath();
            g.arc(x, y, r * 0.24, 0, TAU);
            g.stroke();
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.arc(x + r * 0.3, y - r * 0.3, r * 0.06, 0, TAU);
            g.fill();
        } else if (net === 'tiktok') {
            g.fillStyle = '#010101';
            g.fillRect(x - r, y - r, d, d);
            icon(g, 'note', x - d * 0.02, y, d * 0.56, '#25f4ee', { lw: 3 });
            icon(g, 'note', x + d * 0.02, y + d * 0.015, d * 0.56, '#fe2c55', { lw: 3 });
            icon(g, 'note', x, y + d * 0.007, d * 0.56, '#ffffff', { lw: 2.4 });
        } else if (net === 'youtube') {
            g.fillStyle = '#ffffff';
            g.fillRect(x - r, y - r, d, d);
            g.fillStyle = '#ff0033';
            rr(g, x - r * 0.62, y - r * 0.42, r * 1.24, r * 0.84, r * 0.24);
            g.fill();
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.moveTo(x - r * 0.14, y - r * 0.22);
            g.lineTo(x + r * 0.24, y);
            g.lineTo(x - r * 0.14, y + r * 0.22);
            g.closePath();
            g.fill();
        } else if (net === 'x') {
            g.fillStyle = '#000000';
            g.fillRect(x - r, y - r, d, d);
            g.strokeStyle = '#ffffff';
            g.lineWidth = d * 0.08;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(x - r * 0.38, y - r * 0.42);
            g.lineTo(x + r * 0.38, y + r * 0.42);
            g.moveTo(x + r * 0.38, y - r * 0.42);
            g.lineTo(x - r * 0.38, y + r * 0.42);
            g.stroke();
        } else {
            g.fillStyle = paintOf(g, k.L.ac, x - r, y - r, d, d);
            g.fillRect(x - r, y - r, d, d);
            icon(g, net === 'web' ? 'globe' : 'userPlus', x, y, d * 0.52, k.L.acFg);
        }
        g.restore();
    }

    /** Room to leave at the sides of a card w high for its round corners (a pill's ends curve in). */
    const sideOf = (L, h, least) => (least || 40) + Math.max(0, Math.min(0.5, L.r) - 0.3) * h * 0.6;

    /** A button's round corners in the look. */
    const btnR = (L) => (L.r >= 0.45 ? 0.5 : L.r === 0 ? 0 : Math.max(0.16, L.r));

    /**
     * A button: its fill, words (with an icon before them) in a box, bigger for a moment with scale.
     * o: { fill, color, icon, filled, words, size, scale }
     */
    function button(g, k, x, y, w, h, o) {
        const L = k.L, sc = o.scale || 1;
        g.save();
        g.translate(x + w / 2, y + h / 2);
        g.scale(sc, sc);
        g.translate(-(x + w / 2), -(y + h / 2));
        plate(g, k, x, y, w, h, { fill: o.fill, line: o.line || 'none', r: btnR(L), plain: true, flat: o.flat });
        const size = o.size || h * 0.4, isz = o.icon ? size * 1.05 : 0, gap = o.icon && o.words ? size * 0.4 : 0;
        const tw = o.words ? measure(g, k, o.words, size, { maxW: w - h * 0.5 - isz - gap }) : 0;
        let cx = x + (w - (isz + gap + tw)) / 2;
        if (o.icon) icon(g, o.icon, cx + isz / 2, y + h / 2, isz, o.color, { filled: o.filled, lw: 2.4 });
        cx += isz + gap;
        if (o.words) say(g, k, o.words, cx, y + h / 2, size, { color: o.color, maxW: w - h * 0.5 - isz - gap, plain: true, noSh: true });
        g.restore();
    }

    // ------------------------------------------------------------------
    // The kinds
    // ------------------------------------------------------------------

    /*
     * def: { label, icon (lucide, for the panel), len (seconds), ar(f, o) (width / height), at(tall) (where it
     * starts: { x, y, w }), enter / exit ([type, seconds]), pic (what a picture from Media is, when it takes one),
     * still (the moment a panel tile shows at rest), tall (options for a tall video), fields [[key, label, max, long]], def (their words),
     * opts [[check|slide|pick|seg|color, key, label, ...]] (the last is the default), draw(g, k) }
     * k: { f (words), o (options), L (look), t (its own time), len, pic, px (screen pixels per unit), DH (height) }
     */
    const KINDS = R.CALLOUT_KINDS = {};
    function kind(key, def) {
        KINDS[key] = Object.assign({ key, len: 5, enter: ['pop', 0.45], exit: ['fade', 0.35], still: 1.2, fields: [], def: {}, opts: [] }, def);
    }

    kind('sponsor', {
        label: 'Sponsored by', icon: 'badge-check', len: 6, pic: 'Logo', still: 0.2,
        ar: () => 4,
        at: (tall) => (tall ? { x: 0.5, y: 0.16, w: 0.88 } : { x: 0.27, y: 0.14, w: 0.44 }),
        enter: ['slide-right', 0.6], exit: ['slide-left', 0.45],
        fields: [['label', 'Small line', 40], ['name', 'Sponsor', 60], ['line', 'Under it', 90]],
        def: { label: 'Sponsored by', name: 'Your sponsor', line: 'Use code LEMON for 10% off' },
        opts: [['check', 'logo', 'Show the logo', true], ['check', 'shine', 'A shine goes across it', true]],
        draw(g, k) {
            const { f, o, L } = k, H = k.DH;
            plate(g, k, 0, 0, DW, H);
            let x = 52;
            if (o.logo) {
                picture(g, k, 34, 34, 182, 182, Math.min(0.5, L.r) * 182, f.name);
                x = 252;
            }
            const mw = DW - x - 48;
            if (f.line) {
                say(g, k, f.label, x, 64, 36, { role: 'label', maxW: mw });
                say(g, k, f.name, x, 128, 78, { maxW: mw });
                say(g, k, f.line, x, 192, 36, { role: 'body', maxW: mw });
            } else {
                say(g, k, f.label, x, 84, 38, { role: 'label', maxW: mw });
                say(g, k, f.name, x, 156, 84, { maxW: mw });
            }
            if (o.shine) shine(g, k, 0, 0, DW, H, k.t);
        },
    });

    kind('subscribe', {
        label: 'Subscribe', icon: 'bell', len: 5, pic: 'Channel picture', still: 0,
        ar: (f, o) => (o.channel ? 4 : 3),
        at: (tall) => (tall ? { x: 0.5, y: 0.78, w: 0.84 } : { x: 0.5, y: 0.8, w: 0.44 }),
        enter: ['rise-up', 0.5], exit: ['fade', 0.4],
        fields: [['text', 'Button', 24], ['done', 'Once it is pressed', 24], ['channel', 'Channel name', 50], ['count', 'Under the name', 40]],
        def: { text: 'Subscribe', done: 'Subscribed', channel: 'Your channel', count: '12.4K subscribers' },
        opts: [['check', 'channel', 'Show the channel', true], ['check', 'bell', 'Show the bell', true], ['check', 'press', 'It gets pressed', true], ['check', 'cursor', 'A pointer presses it', true], ['slide', 'at', 'Pressed after', 0.3, 4, 0.1, 1.4, 's']],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH, tc = o.at;
            const tb = tc + (o.cursor ? 1 : 0.55);
            const done = o.press && t >= tc;
            const rung = o.press && o.bell && t >= tb;
            let bx, by, bw, bh, qs, qx;
            if (o.channel) {
                plate(g, k, 0, 0, DW, H);
                picture(g, k, 36, 45, 160, 160, 80, f.channel);
                qs = o.bell ? 120 : 0;
                bw = 300;
                bh = 120;
                qx = DW - 36 - qs;
                bx = o.bell ? qx - 22 - bw : DW - 36 - bw;
                by = (H - bh) / 2;
                const tw = bx - 222 - 24;
                say(g, k, f.channel, 222, f.count ? 100 : 125, 50, { maxW: tw });
                if (f.count) say(g, k, f.count, 222, 158, 34, { role: 'body', maxW: tw });
            } else {
                bh = 180;
                qs = o.bell ? 180 : 0;
                bw = DW - 60 - (o.bell ? qs + 34 : 0);
                bx = 30;
                by = (H - bh) / 2;
                qx = bx + bw + 34;
            }
            const idle = o.press ? 1 : 1 + 0.025 * Math.sin(t * 4);
            button(g, k, bx, by, bw, bh, {
                fill: done ? L.done : L.ac, color: done ? L.doneFg : L.acFg, words: done ? f.done : f.text, icon: done ? 'check' : null,
                size: bh * 0.36, scale: (o.cursor && press(t, tc) ? 0.93 : 1) * idle * (done ? pop(t, tc, 0.06) : 1), flat: done,
            });
            if (o.bell) {
                const sc = o.cursor && press(t, tb) ? 0.9 : 1, cy = by + bh / 2, cx = qx + qs / 2;
                g.save();
                g.translate(cx, cy);
                g.scale(sc, sc);
                plate(g, k, -qs / 2, -qs / 2, qs, qs, { fill: rung ? L.ac : L.done, line: 'none', r: 0.5, plain: true, flat: true });
                const ts = t - tb, ring = rung && ts < 1.6 ? Math.sin(ts * 20) * 0.5 * (1 - ts / 1.6) : !o.press && t % 2.6 < 0.6 ? Math.sin((t % 2.6) * 30) * 0.25 : 0;
                const col = rung ? L.acFg : L.doneFg;
                icon(g, 'bell', 0, 0, qs * 0.52, col, { filled: rung, rot: ring, py: 3, lw: 2.2 });
                if (rung && ts < 1.3) {
                    g.globalAlpha *= 1 - ts / 1.3;
                    icon(g, 'rays', 0, 0, qs * 0.78, col, { lw: 2 });
                }
                g.restore();
            }
            if (o.press && o.cursor) {
                const B = [bx + bw * 0.62, by + bh * 0.62], Q = [qx + qs * 0.56, by + bh * 0.66], S = [DW + 60, H + 140];
                const stops = o.bell ? [[tc - 0.95, S[0], S[1]], [tc - 0.12, B[0], B[1]], [tc + 0.35, B[0], B[1]], [tb - 0.1, Q[0], Q[1]], [tb + 0.45, Q[0], Q[1]], [tb + 0.95, Q[0] + 90, Q[1] + 110]]
                    : [[tc - 0.95, S[0], S[1]], [tc - 0.12, B[0], B[1]], [tc + 0.4, B[0], B[1]], [tc + 0.9, B[0] + 90, B[1] + 110]];
                const at = along(stops, t), end = stops[stops.length - 1][0];
                ripple(g, B[0], B[1], t, tc, 80);
                if (o.bell) ripple(g, Q[0], Q[1], t, tb, 70);
                if (at) pointer(g, at[0], at[1], 96, press(t, tc) || press(t, tb), Math.min((t - stops[0][0]) / 0.2, (end - t) / 0.35));
            }
        },
    });

    kind('comment', {
        label: 'Comment', icon: 'message-circle', len: 6, pic: 'Their picture', still: 2.4,
        ar: () => 1000 / 300,
        at: (tall) => (tall ? { x: 0.5, y: 0.7, w: 0.9 } : { x: 0.3, y: 0.72, w: 0.5 }),
        enter: ['slide-up', 0.5], exit: ['fade', 0.4],
        fields: [['name', 'Name', 40], ['text', 'Comment', 240, true], ['time', 'When', 24], ['likes', 'Likes', 12]],
        def: { name: 'Juan Dela Cruz', text: 'This is so helpful, thank you! Watching from Cebu 🙌', time: '2 hours ago', likes: '128' },
        opts: [['check', 'tick', 'A check after the name', false], ['check', 'typing', 'The words appear as if typed', false], ['check', 'heart', 'A heart from you', true], ['check', 'reply', 'Show Reply', true], ['color', 'av', 'Picture colour (with no picture)', '#8b5cf6']],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH;
            plate(g, k, 0, 0, DW, H);
            picture(g, k, 36, 36, 108, 108, 54, f.name, o.av || L.ac);
            const x = 172;
            const nw = say(g, k, f.name, x, 66, 40, { weight: 700, maxW: 500, upper: false });
            let nx = x + nw + 14;
            if (o.tick) {
                icon(g, 'badge', nx + 17, 66, 36, L.bg === 'none' ? '#ffffff' : first(L.bg), { filled: true, fill: L.hi, lw: 2 });
                nx += 44;
            }
            if (f.time) say(g, k, f.time, nx + 4, 67, 32, { role: 'body', maxW: Math.max(40, DW - 48 - nx) });
            const all = Array.from(String(f.text || ''));
            const n = o.typing ? Math.floor(clamp((t - 0.35) / Math.max(0.8, Math.min(2.4, all.length * 0.045)), 0, 1) * all.length) : all.length;
            let words = all.slice(0, n).join('');
            if (o.typing && n < all.length && Math.floor(t * 2.4) % 2 === 0) words += '|';
            para(g, k, words, x, 132, 44, 30, DW - x - 44, 2, { role: 'body', color: L.fg, weight: 500 });
            const y = 252;
            let bx = x;
            icon(g, 'thumb', bx + 18, y, 36, L.sub, { lw: 2 });
            bx += 44;
            if (f.likes) bx += say(g, k, f.likes, bx, y, 32, { role: 'body', maxW: 140 }) + 30;
            icon(g, 'thumbDown', bx + 18, y + 2, 36, L.sub, { lw: 2 });
            bx += 70;
            if (o.reply) say(g, k, 'Reply', bx, y, 30, { role: 'label', color: L.sub, ls: 0.02, upper: false });
            if (o.heart) {
                const p = clamp((t - 1.4) / 0.45, 0, 1);
                if (p > 0) {
                    const sc = p < 1 ? R.ease.back(p) : 1, cx = DW - sideOf(L, H, 60) - 30, cy = y - 4;
                    g.save();
                    g.translate(cx, cy);
                    g.scale(sc, sc);
                    g.fillStyle = paintOf(g, L.ac, -28, -28, 56, 56);
                    g.beginPath();
                    g.arc(0, 0, 28, 0, TAU);
                    g.fill();
                    icon(g, 'heart', 22, 18, 36, '#ffffff', { filled: true, fill: '#ff2d55', lw: 2.6 });
                    g.restore();
                }
            }
        },
    });

    kind('marquee', {
        label: 'Moving words', icon: 'move-horizontal', len: 10, still: 0,
        ar: (f, o) => 1000 / clamp(Number(o.h) || 56, 36, 140),
        at: (tall) => ({ x: 0.5, y: tall ? 0.9 : 0.94, w: 1 }),
        tall: { h: 84 },
        enter: ['wipe', 0.6], exit: ['fade', 0.4],
        fields: [['tag', 'Tag on the left', 16], ['text', 'Words', 300, true]],
        def: { tag: 'LIVE', text: 'New videos every Friday  •  Like and subscribe  •  Thank you for watching!' },
        opts: [['check', 'tagOn', 'Show the tag', true], ['check', 'dot', 'A blinking dot in the tag', true], ['slide', 'speed', 'Speed', 0.2, 3, 0.05, 1, 'x'], ['slide', 'h', 'Height', 36, 140, 1, 56, 'n'], ['seg', 'dir', 'Goes', { left: 'Left', right: 'Right' }, 'left'],
            ['pick', 'sep', 'Between repeats', { '•': '•  Dot', '★': '★  Star', '|': '|  Line', '◆': '◆  Diamond', '✦': '✦  Sparkle', '—': '—  Dash', none: 'Just space' }, '★']],
        draw(g, k) {
            // sizes as drawn 72 high, then as high as it is set
            const { f, o, L, t } = k, H = k.DH, u = H / 72, r = Math.min(L.r, 0.5), sz = 34 * u;
            plate(g, k, 0, 0, DW, H, { r });
            let x0 = 0;
            if (o.tagOn && f.tag) {
                const tw = measure(g, k, f.tag, sz, { weight: 800, upper: true }) + (o.dot ? 46 * u : 0) + 48 * u;
                plate(g, k, 0, 0, tw, H, { fill: L.ac, line: 'none', r, plain: true, flat: true });
                if (o.dot) {
                    g.save();
                    g.fillStyle = luma(first(L.ac)) > 0.6 ? '#e11d48' : '#ffffff';
                    g.globalAlpha *= Math.sin(t * 6) > -0.3 ? 1 : 0.3;
                    g.beginPath();
                    g.arc(32 * u, H / 2, 9 * u, 0, TAU);
                    g.fill();
                    g.restore();
                }
                say(g, k, f.tag, (o.dot ? 52 : 24) * u, H / 2, sz, { color: L.acFg, weight: 800, upper: true, plain: true, noSh: true });
                x0 = tw;
            }
            const sep = o.sep && o.sep !== 'none' ? '     ' + o.sep + '     ' : '          ';
            const unit = String(f.text || '').trim() + sep;
            const uw = measure(g, k, unit, sz, { weight: 700 });
            if (uw < 1) return;
            g.save();
            g.beginPath();
            g.rect(x0 + 4, 0, DW - x0 - 4, H);
            g.clip();
            // the words go by at the same pace whatever their size: 130 of the card's 1000 a second (× speed)
            const off = (t * 130 * o.speed) % uw;
            let x = o.dir === 'right' ? x0 + 24 * u - uw + off : x0 + 24 * u - off;
            while (x > x0) x -= uw;
            for (; x < DW; x += uw) say(g, k, unit, x, H / 2, sz, { weight: 700 });
            g.restore();
        },
    });

    kind('like', {
        label: 'Like & share', icon: 'thumbs-up', len: 5, still: 0,
        ar: () => 1000 / 230,
        at: (tall) => (tall ? { x: 0.5, y: 0.8, w: 0.86 } : { x: 0.5, y: 0.82, w: 0.46 }),
        enter: ['rise-up', 0.5], exit: ['fade', 0.4],
        fields: [['like', 'Like', 16], ['comment', 'Comment', 16], ['share', 'Share', 16], ['save', 'Save', 16]],
        def: { like: 'Like', comment: 'Comment', share: 'Share', save: 'Save' },
        opts: [['check', 'commentOn', 'Comment button', false], ['check', 'saveOn', 'Save button', false], ['check', 'press', 'Like gets pressed', true], ['check', 'cursor', 'A pointer presses it', true], ['slide', 'at', 'Pressed after', 0.3, 4, 0.1, 1.3, 's']],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH, tc = o.at, ts = tc + 1.2;
            const list = [['like', 'thumb'], o.commentOn ? ['comment', 'chat'] : null, ['share', 'share'], o.saveOn ? ['save', 'save'] : null].filter(Boolean);
            const bh = 150, size = 52, gap = 26;
            const ws = list.map(([key]) => 60 + 20 + measure(g, k, f[key], size, { maxW: 300 }) + 90);
            const total = ws.reduce((a, b) => a + b, 0) + gap * (list.length - 1);
            const sc = Math.min(1, 960 / total);
            g.save();
            g.translate(DW / 2, H / 2);
            g.scale(sc, sc);
            g.translate(-total / 2, -bh / 2);
            let x = 0;
            const at = {};
            list.forEach(([key, ic], i) => {
                const w = ws[i], liked = key === 'like' && o.press && t >= tc;
                const s = key === 'like' ? (o.cursor && press(t, tc) ? 0.93 : 1) * (liked ? pop(t, tc, 0.16) : 1) : key === 'share' && o.press ? (o.cursor && press(t, ts) ? 0.93 : 1) * pop(t, ts, 0.1) : 1;
                g.save();
                g.translate(x + w / 2, bh / 2);
                g.scale(s, s);
                g.translate(-(x + w / 2), -bh / 2);
                plate(g, k, x, 0, w, bh, liked ? { fill: L.ac, line: 'none', r: btnR(L) } : { r: btnR(L) });
                const col = liked ? L.acFg : L.fg;
                icon(g, ic, x + 45 + 30, bh / 2, 60, col, { filled: liked, lw: 2.2 });
                say(g, k, f[key], x + 45 + 80, bh / 2, size, { color: col, maxW: 300, plain: liked });
                g.restore();
                at[key] = [x + w * 0.42, bh * 0.66];
                x += w + gap;
            });
            if (o.press && at.like) {
                const p = (t - tc) / 1;
                if (p > 0 && p < 1) {
                    g.save();
                    g.globalAlpha *= 1 - p;
                    say(g, k, '+1', at.like[0] + 30, -30 - p * 80, 54, { color: L.hi, weight: 800, plain: true });
                    for (let i = 0; i < 6; i++) {
                        const a = -Math.PI / 2 + (i - 2.5) * 0.45, d = 60 + ease(p) * 120;
                        icon(g, 'heart', at.like[0] + Math.cos(a) * d, bh / 2 + Math.sin(a) * d, 30, '#ff2d55', { filled: true, lw: 1 });
                    }
                    g.restore();
                }
            }
            if (o.press && o.cursor && at.like) {
                const S = [total + 80, bh + 160], A = at.like, B = at.share;
                const stops = [[tc - 0.95, S[0], S[1]], [tc - 0.12, A[0], A[1]], [tc + 0.4, A[0], A[1]], [ts - 0.12, B[0], B[1]], [ts + 0.4, B[0], B[1]], [ts + 0.9, B[0] + 90, B[1] + 110]];
                const p = along(stops, t);
                ripple(g, A[0], A[1], t, tc, 80);
                ripple(g, B[0], B[1], t, ts, 70);
                if (p) pointer(g, p[0], p[1], 96, press(t, tc) || press(t, ts), Math.min((t - stops[0][0]) / 0.2, (stops[5][0] - t) / 0.35));
            }
            g.restore();
        },
    });

    kind('follow', {
        label: 'Follow', icon: 'user-plus', len: 5, pic: 'Picture', still: 0.2,
        ar: () => 1000 / 230,
        at: (tall) => (tall ? { x: 0.5, y: 0.2, w: 0.86 } : { x: 0.27, y: 0.16, w: 0.44 }),
        enter: ['slide-right', 0.55], exit: ['slide-left', 0.45],
        fields: [['label', 'Small line', 30], ['handle', 'Name or handle', 40], ['btn', 'Button', 16], ['done', 'Once it is pressed', 16]],
        def: { label: 'Follow us', handle: '@yourname', btn: 'Follow', done: 'Following' },
        opts: [['pick', 'net', 'Where', { none: 'Anywhere', facebook: 'Facebook', instagram: 'Instagram', tiktok: 'TikTok', youtube: 'YouTube', x: 'X', web: 'Website' }, 'instagram'], ['check', 'btnOn', 'Show the button', true], ['check', 'press', 'It gets pressed', true], ['slide', 'at', 'Pressed after', 0.3, 4, 0.1, 1.4, 's']],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH;
            plate(g, k, 0, 0, DW, H);
            if (k.pic) picture(g, k, 34, 34, 162, 162, 81, f.handle);
            else netMark(g, k, o.net, 115, H / 2, 162);
            const x = 228, bw = o.btnOn ? 250 : 0, mw = DW - x - 40 - (bw ? bw + 24 : 0);
            say(g, k, f.label, x, 78, 38, { role: 'label', maxW: mw });
            say(g, k, f.handle, x, 146, 68, { maxW: mw, upper: false });
            if (o.btnOn) {
                const done = o.press && t >= o.at, bx = DW - 36 - bw, by = (H - 104) / 2;
                button(g, k, bx, by, bw, 104, { fill: done ? L.done : L.ac, color: done ? L.doneFg : L.acFg, words: done ? f.done : f.btn, icon: done ? 'check' : 'userPlus', size: 42, scale: done ? pop(t, o.at, 0.1) : 1, flat: true });
                if (o.press) ripple(g, bx + bw / 2, by + 52, t, o.at, 90);
            }
        },
    });

    kind('cta', {
        label: 'Button', icon: 'mouse-pointer-click', len: 5, still: 0.6,
        ar: () => 1000 / 230,
        at: (tall) => (tall ? { x: 0.5, y: 0.78, w: 0.84 } : { x: 0.5, y: 0.8, w: 0.44 }),
        enter: ['pop', 0.45], exit: ['fade', 0.35],
        fields: [['small', 'Small line', 40], ['text', 'Button', 40]],
        def: { small: 'Don’t miss it', text: 'Link in bio' },
        opts: [['pick', 'icon', 'Icon', { link: 'Link', arrow: 'Arrow', cart: 'Cart', download: 'Download', calendar: 'Calendar', play: 'Play', phone: 'Phone', mail: 'E-mail', none: 'None' }, 'link'], ['check', 'pulse', 'Rings spread from it', true], ['check', 'chevrons', 'Moving arrows', true], ['check', 'hand', 'A pointer taps it', false]],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH;
            if (o.pulse && L.bg !== 'none') {
                const p = (t % 1.8) / 1.2;
                if (p < 1) {
                    g.save();
                    g.globalAlpha *= 0.55 * (1 - p);
                    g.strokeStyle = paintOf(g, L.ac, 0, 0, DW, H);
                    g.lineWidth = 8;
                    const e = ease(p) * 34;
                    rr(g, -e, -e, DW + 2 * e, H + 2 * e, L.r * H + e);
                    g.stroke();
                    g.restore();
                }
            }
            const tap = o.hand && t % 1.8 > 1.2 && t % 1.8 < 1.32;
            g.save();
            if (tap) {
                g.translate(DW / 2, H / 2);
                g.scale(0.97, 0.97);
                g.translate(-DW / 2, -H / 2);
            }
            plate(g, k, 0, 0, DW, H);
            let x = 52;
            if (o.icon !== 'none') {
                plate(g, k, 34, 34, 162, 162, { fill: L.ac, line: 'none', r: Math.min(0.5, Math.max(0.2, L.r)), plain: true, flat: true });
                icon(g, o.icon, 115, H / 2, 84, L.acFg, { filled: o.icon === 'play', lw: 2.2 });
                x = 232;
            }
            const mw = DW - x - (o.chevrons ? 150 : 48);
            if (f.small) {
                say(g, k, f.small, x, 80, 36, { role: 'label', maxW: mw });
                say(g, k, f.text, x, 148, 72, { maxW: mw });
            } else say(g, k, f.text, x, H / 2, 80, { maxW: mw });
            if (o.chevrons) {
                for (let i = 0; i < 3; i++) {
                    const a = 0.25 + 0.75 * Math.max(0, Math.sin(t * 5 - i * 0.9));
                    g.save();
                    g.globalAlpha *= a;
                    icon(g, 'chevron', DW - 140 + i * 34, H / 2, 64, L.hi, { lw: 3.2 });
                    g.restore();
                }
            }
            g.restore();
            if (o.hand) {
                const q = t % 1.8, bob = q < 1.2 ? Math.sin(q * 6) * 10 : 0;
                ripple(g, DW * 0.7, H * 0.7, q, 1.24, 80);
                pointer(g, DW * 0.7 + bob * 0.6, H * 0.7 + bob, 100, tap, 1);
            }
        },
    });

    kind('notify', {
        label: 'Notification', icon: 'smartphone', len: 5, pic: 'App picture', still: 1.5,
        ar: () => 1000 / 250,
        at: (tall) => (tall ? { x: 0.5, y: 0.1, w: 0.92 } : { x: 0.5, y: 0.11, w: 0.44 }),
        enter: ['slide-down', 0.55], exit: ['slide-up', 0.45],
        fields: [['app', 'App name', 30], ['time', 'When', 16], ['title', 'Title', 60], ['body', 'Message', 120]],
        def: { app: 'LemonJuice', time: 'now', title: 'New video is out!', body: 'Tap to watch the full episode' },
        opts: [['check', 'shake', 'The bell shakes', true]],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH;
            plate(g, k, 0, 0, DW, H, { r: Math.max(L.r, 0.2) });
            if (k.pic) picture(g, k, 36, 36, 110, 110, 28, f.app);
            else {
                plate(g, k, 36, 36, 110, 110, { fill: L.ac, line: 'none', r: 0.26, plain: true, flat: true });
                const q = t % 3, rot = o.shake && q < 0.9 ? Math.sin(q * 26) * 0.4 * (1 - q / 0.9) : 0;
                icon(g, 'bell', 91, 91, 62, L.acFg, { rot, py: 3, lw: 2.2 });
            }
            const x = 172, mw = DW - x - 44;
            const tw = f.time ? measure(g, k, f.time, 30, { role: 'body' }) : 0;
            say(g, k, f.app, x, 70, 30, { role: 'label', color: L.sub, maxW: mw - tw - 30 });
            if (f.time) say(g, k, f.time, DW - 44, 70, 30, { role: 'body', align: 'right' });
            say(g, k, f.title, x, 128, 46, { maxW: mw, upper: false });
            say(g, k, f.body, x, 188, 38, { role: 'body', color: L.fg, maxW: mw });
        },
    });

    kind('badge', {
        label: 'LIVE badge', icon: 'radio', len: 6, still: 0.3,
        ar: (f, o) => (o.smallOn && f.small ? 1000 / 250 : 1000 / 330),
        at: (tall) => (tall ? { x: 0.5, y: 0.1, w: 0.56 } : { x: 0.13, y: 0.1, w: 0.2 }),
        enter: ['pop', 0.4], exit: ['fade', 0.35],
        fields: [['text', 'Words', 20], ['small', 'Beside it', 24]],
        def: { text: 'LIVE', small: '1.2K watching' },
        opts: [['check', 'dot', 'A blinking dot', true], ['check', 'smallOn', 'Show the small words', true], ['check', 'eye', 'An eye before them', true]],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH, small = o.smallOn && f.small;
            const mh = small ? 170 : 240, sz = mh * 0.5, dot = o.dot ? sz * 0.9 : 0;
            const mw = measure(g, k, f.text, sz, { weight: 800, upper: true }) + dot + mh * 0.7;
            const ssz = 54, sw = small ? measure(g, k, f.small, ssz, { role: 'body', weight: 700 }) + (o.eye ? 80 : 0) + 90 : 0;
            const total = mw + (small ? sw + 24 : 0), sc = Math.min(1, 960 / total);
            g.save();
            g.translate(DW / 2, H / 2);
            g.scale(sc, sc);
            g.translate(-total / 2, -mh / 2);
            plate(g, k, 0, 0, mw, mh, { fill: L.ac, line: 'none', r: btnR(L) });
            if (o.dot) {
                g.save();
                g.fillStyle = luma(first(L.ac)) > 0.6 ? '#e11d48' : '#ffffff';
                g.globalAlpha *= Math.sin(t * 5) > -0.35 ? 1 : 0.3;
                g.beginPath();
                g.arc(mh * 0.35 + dot * 0.3, mh / 2, sz * 0.26, 0, TAU);
                g.fill();
                g.restore();
            }
            say(g, k, f.text, mh * 0.35 + dot, mh / 2, sz, { color: L.acFg, weight: 800, upper: true, plain: true, noSh: true });
            if (small) {
                const x = mw + 24;
                plate(g, k, x, mh * 0.12, sw, mh * 0.76, { r: btnR(L) });
                let tx = x + 45;
                if (o.eye) {
                    icon(g, 'eye', tx + 26, mh / 2, 56, L.fg, { lw: 2.2 });
                    tx += 80;
                }
                say(g, k, f.small, tx, mh / 2, ssz, { role: 'body', weight: 700, color: L.fg });
            }
            g.restore();
        },
    });

    kind('rating', {
        label: 'Stars', icon: 'star', len: 5, still: 2.4,
        ar: () => 1000 / 270,
        at: (tall) => (tall ? { x: 0.5, y: 0.76, w: 0.86 } : { x: 0.5, y: 0.78, w: 0.44 }),
        enter: ['pop', 0.45], exit: ['fade', 0.35],
        fields: [['score', 'Score', 8], ['text', 'Words', 90], ['by', 'Who said it', 40]],
        def: { score: '4.9', text: 'Loved by 2,000+ happy customers', by: '' },
        opts: [['slide', 'stars', 'Stars', 0, 5, 0.5, 5, 'n'], ['check', 'fill', 'They light up one by one', true]],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH, gold = L.star || '#ffc83d';
            plate(g, k, 0, 0, DW, H);
            const n = clamp(Number(o.stars) || 0, 0, 5), side = sideOf(L, H, 48);
            for (let i = 0; i < 5; i++) {
                const at = 0.25 + i * 0.16, p = o.fill ? clamp((t - at) / 0.3, 0, 1) : 1;
                const part = clamp(n - i, 0, 1), cx = side + 48 + i * 100, cy = 98, sc = p > 0 && p < 1 ? R.ease.back(p) : 1;
                g.save();
                g.translate(cx, cy);
                g.scale(Math.max(0.01, sc), Math.max(0.01, sc));
                icon(g, 'star', 0, 0, 92, faded(L.fg === '#ffffff' || luma(L.fg) > 0.6 ? '#ffffff' : '#000000', 0.22), { filled: true, fill: faded(luma(L.fg) > 0.6 ? '#ffffff' : '#000000', 0.14), lw: 1.5 });
                if (part > 0 && p > 0) {
                    g.save();
                    g.beginPath();
                    g.rect(-48, -48, 96 * part, 96);
                    g.clip();
                    icon(g, 'star', 0, 0, 92, gold, { filled: true, lw: 1.5 });
                    g.restore();
                }
                g.restore();
            }
            if (f.score) say(g, k, f.score, side + 548, 100, 96, { maxW: DW - side * 2 - 548 });
            const line = [f.text, f.by ? '— ' + f.by : ''].filter(Boolean).join('  ');
            say(g, k, line, side, 208, 40, { role: 'body', color: L.fg, maxW: DW - side * 2 });
        },
    });

    kind('next', {
        label: 'Up next', icon: 'skip-forward', len: 6, pic: 'Picture', still: 1.5,
        ar: () => 1000 / 260,
        at: (tall) => (tall ? { x: 0.5, y: 0.8, w: 0.9 } : { x: 0.74, y: 0.8, w: 0.42 }),
        enter: ['slide-left', 0.55], exit: ['slide-right', 0.45],
        fields: [['label', 'Small line', 30], ['title', 'Title', 90], ['small', 'On the picture', 16]],
        def: { label: 'Up next', title: 'How to edit your first video', small: '8:24' },
        opts: [['check', 'bar', 'A bar fills up', true]],
        draw(g, k) {
            const { f, o, L, t } = k, H = k.DH;
            plate(g, k, 0, 0, DW, H);
            const side = sideOf(L, H, 30), tx = side, ty = 30, tw = 340, th = 200, tr = Math.min(0.5, Math.max(0.06, L.r)) * th * 0.5;
            if (k.pic) picture(g, k, tx, ty, tw, th, tr, f.title);
            else {
                g.save();
                rr(g, tx, ty, tw, th, tr);
                g.clip();
                const ac = first(L.ac);
                g.fillStyle = paintOf(g, [R.shade ? R.shade(HEX.test(ac) ? ac : '#556ee6', 1.15) : ac, R.shade ? R.shade(HEX.test(ac) ? ac : '#556ee6', 0.55) : ac], tx, ty, tw, th);
                g.fillRect(tx, ty, tw, th);
                g.restore();
            }
            roundIcon(g, k, 'play', tx + tw / 2, ty + th / 2, 86, 'rgba(0,0,0,0.55)', '#ffffff', { filled: true, lw: 1.5 });
            if (f.small) {
                g.font = R.font(700, 28, 'Inter');
                const cw = g.measureText(f.small).width + 22;
                g.fillStyle = 'rgba(0,0,0,0.78)';
                rr(g, tx + tw - cw - 12, ty + th - 50, cw, 38, 8);
                g.fill();
                g.fillStyle = '#ffffff';
                g.textAlign = 'left';
                g.textBaseline = 'middle';
                g.fillText(f.small, tx + tw - cw - 1, ty + th - 30);
            }
            const x = tx + 374, mw = DW - x - sideOf(L, H, 40);
            say(g, k, f.label, x, 68, 34, { role: 'label', maxW: mw });
            para(g, k, f.title, x, 124, 46, 32, mw, 2, { upper: false, lh: 1.16 });
            if (o.bar) {
                const p = clamp(t / Math.max(0.5, k.len), 0, 1);
                g.fillStyle = faded(luma(L.fg) > 0.6 ? '#ffffff' : '#000000', 0.18);
                rr(g, x, 214, mw, 12, 6);
                g.fill();
                g.fillStyle = paintOf(g, L.hi, x, 214, mw, 12);
                rr(g, x, 214, Math.max(12, mw * p), 12, 6);
                g.fill();
            }
        },
    });

    // ------------------------------------------------------------------
    // A card
    // ------------------------------------------------------------------

    /** An option's default: a slider's is its 7th part ([slide, key, label, min, max, step, default, format]), the others' their last. */
    const defaultOf = CO.defaultOf = (x) => (x[0] === 'slide' ? x[6] : x[x.length - 1]);
    const defaultsOf = (K) => Object.fromEntries(K.opts.map((x) => [x[1], defaultOf(x)]));
    CO.fieldsOf = (c) => Object.assign({}, (KINDS[c.kind] || { def: {} }).def, c.f || {});
    CO.optsOf = (c) => Object.assign(defaultsOf(KINDS[c.kind] || { opts: [] }), c.o || {});
    CO.lookOf = lookOf;
    /** Width / height of a card. */
    CO.ar = (c) => {
        const K = KINDS[c.kind];
        return K ? K.ar(CO.fieldsOf(c), CO.optsOf(c)) : 4;
    };
    /** What a card is called on the timeline: its kind and its main words. */
    const MAIN = { sponsor: 'name', subscribe: 'channel', comment: 'text', marquee: 'text', follow: 'handle', cta: 'text', notify: 'title', badge: 'text', rating: 'text', next: 'title' };
    CO.nameOf = (c) => {
        const K = KINDS[c.kind];
        if (!K) return 'Promo';
        const words = String(CO.fieldsOf(c)[MAIN[c.kind]] || '').trim();
        return words ? K.label + ': ' + words : K.label;
    };
    /** The fonts a card draws with. */
    CO.fonts = (c) => {
        const L = lookOf(c || {});
        return [L.font, L.font2].filter(Boolean);
    };
    /** A new card's settings: its words and options (name: the account's name for a channel or an app; tall: for a tall video). */
    CO.make = (kind, look, name, tall) => {
        const K = KINDS[kind];
        if (!K) return null;
        const f = Object.assign({}, K.def), o = Object.assign(defaultsOf(K), tall && K.tall ? K.tall : {});
        if (name) {
            if (kind === 'subscribe') f.channel = name;
            if (kind === 'follow') f.handle = '@' + String(name).toLowerCase().replace(/[^a-z0-9._]+/g, '');
        }
        return { kind, look: LOOK[look] ? look : LOOKS[0].key, f, o };
    };

    /** Draws a card at its own time t, centred on the origin, w wide (px: screen pixels per unit of the box's 1000). */
    function card(g, c, t, len, pic, w) {
        const K = KINDS[c.kind];
        if (!K) return;
        const f = CO.fieldsOf(c), o = CO.optsOf(c), L = lookOf(c);
        const DH = DW / K.ar(f, o), s = w / DW;
        g.save();
        g.scale(s, s);
        g.translate(-DW / 2, -DH / 2);
        const m = g.getTransform();
        const px = Math.max(0.05, Math.hypot(m.a, m.b));
        if (L.tilt) {
            g.translate(DW / 2, DH / 2);
            g.rotate((L.tilt * Math.PI) / 180);
            g.translate(-DW / 2, -DH / 2);
        }
        g.lineJoin = 'round';
        try {
            K.draw(g, { f, o, L, t: Math.max(0, t), len: len || K.len, pic, px, DH });
        } finally {
            if ('letterSpacing' in g) g.letterSpacing = '0px';
            g.restore();
        }
    }

    /** One card item at time t (preview and export). */
    CO.draw = function (ctx, item, t, W, H, env) {
        const c = item.callout || {};
        if (!KINDS[c.kind]) return;
        const box = item.box || { x: 0.5, y: 0.5, w: 0.4, rot: 0 };
        const w = box.w * W, h = w / CO.ar(c);
        const cx = box.x * W, cy = box.y * H;
        if (env && env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        const t0 = Number(c.t0) || 0, local = Math.max(0, t - item.start) + t0;
        let pic = null;
        if (c.pic && env && env.getSource) {
            try {
                pic = env.getSource({ id: item.id + ':pic', type: 'image', mediaId: c.pic, start: item.start });
            } catch (e) {
                pic = null;
            }
        }
        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        R.withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate((box.rot * Math.PI) / 180);
        R.revealClip(ctx, a, -w * 0.6, -h * 0.6, w * 1.2, h * 1.2);
        R.flip(ctx, item);
        const fl = [];
        if (a.bright > 0.01) fl.push('brightness(' + (1 + a.bright).toFixed(2) + ')');
        if (a.blur > 0.1) fl.push('blur(' + a.blur.toFixed(1) + 'px)');
        if (fl.length) ctx.filter = fl.join(' ');
        card(ctx, c, local, R.len(item) + t0, pic, w);
        ctx.restore();
    };

    /** A card for a panel tile or a look to pick: on a picture like a video's, fitting w × h of g at time t. */
    CO.paint = function (g, c, w, h, t) {
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        const bg = g.createLinearGradient(0, 0, w, h);
        bg.addColorStop(0, '#3a4356');
        bg.addColorStop(0.55, '#5c4a6e');
        bg.addColorStop(1, '#a0705a');
        g.fillStyle = bg;
        g.fillRect(0, 0, w, h);
        const K = KINDS[c.kind];
        if (K) {
            const ar = CO.ar(c);
            let cw = c.kind === 'marquee' ? w : w * 0.86;
            if (cw / ar > h * 0.78) cw = h * 0.78 * ar;
            g.translate(w / 2, h / 2);
            try {
                card(g, c, t || 0, K.len, null, cw);
            } catch (e) { /* only a preview */ }
        }
        g.restore();
    };
})();
