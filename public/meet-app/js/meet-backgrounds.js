/*
 * Meetly meeting room (ported from DS AXIS Meet): virtual backgrounds (window.Meet.BACKGROUNDS).
 *
 *   Meet.BACKGROUNDS                         every background, in picker order:
 *                                            { key: { label, group, draw(g, w, h, o) } }
 *   Meet.BACKGROUND_GROUPS                   the picker headings for those groups
 *   Meet.paintBackground(key, w, h, o)       the finished background as a canvas (softly out of
 *                                            focus, like a real room behind a person); cached
 *   Meet.paintBackgroundThumb(key, w, h, o)  a small picker tile (160×90 or so)
 *   Meet.paintBackgroundAsync(key, w, h, o)  the same as paintBackground, painted in a worker
 *                                            when the browser can (a Promise of an ImageBitmap,
 *                                            cached): a scene takes about 0.2 s to paint, and
 *                                            in the page that held up everything else
 *   Meet.paintBackgroundThumbAsync(...)      the same for a picker tile (a pickerful painted in
 *                                            the page held it up for half a second)
 *
 * Drawn behind a person whose real background is cut out. o = { primary: '#hex',
 * accent: '#hex', name: 'Company name', logo: HTMLImageElement|null } — the brand
 * colours and name/logo, used by the 'brand' group and as small touches elsewhere.
 *
 * Every scene is drawn in code on a 1280×720 design stage that is scaled to cover
 * w×h (any size, any aspect). Seeded random, system fonts only: no image, no
 * network, no licence. draw() paints the scene sharp; paintBackground() adds the
 * depth of field (per-layer blur plus a final soft focus) and a whisper of grain.
 *
 * Classic script (no build step). The painting worker loads this same file
 * (window is the worker there, and canvases are OffscreenCanvases).
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const SELF_URL = typeof document !== 'undefined' && document.currentScript ? document.currentScript.src : '';

    const W = 1280, H = 720, TAU = Math.PI * 2;
    const DEFAULTS = { primary: '#1f4fd1', accent: '#f5a524' };
    const SANS = "'Segoe UI', Arial, sans-serif";
    const MONO = "Consolas, 'Courier New', monospace";

    Meet.BACKGROUND_GROUPS = { office: 'Office', studio: 'Studio', nature: 'Nature', festive: 'Festive', brand: 'Brand', simple: 'Simple' };

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    function seeded(seed) {
        let a = seed >>> 0;
        return function () {
            a = (a + 0x6D2B79F5) | 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    function hashKey(text) {
        let h = 2166136261;
        for (let i = 0; i < text.length; i++) {
            h ^= text.charCodeAt(i);
            h = Math.imul(h, 16777619);
        }
        return h >>> 0;
    }

    const clamp = (v, a, b) => (v < a ? a : v > b ? b : v);
    const rand = (rnd, a, b) => a + (b - a) * rnd();
    const pick = (rnd, list) => list[Math.floor(rnd() * list.length)];

    // ---- colour ----

    function parseHex(c) {
        if (typeof c !== 'string') return null;
        let s = c.trim().replace(/^#/, '');
        if (/^[0-9a-f]{3}$/i.test(s)) s = s.split('').map((ch) => ch + ch).join('');
        if (!/^[0-9a-f]{6}$/i.test(s)) return null;
        return [parseInt(s.slice(0, 2), 16), parseInt(s.slice(2, 4), 16), parseInt(s.slice(4, 6), 16)];
    }
    const toHex = (rgb) => '#' + rgb.map((v) => clamp(Math.round(v), 0, 255).toString(16).padStart(2, '0')).join('');
    const normHex = (c) => {
        const p = parseHex(c);
        return p ? toHex(p) : null;
    };
    function mix(a, b, t) {
        const x = parseHex(a), y = parseHex(b);
        return toHex([0, 1, 2].map((i) => x[i] + (y[i] - x[i]) * t));
    }
    /** amt > 0 lightens towards white, amt < 0 darkens towards black. */
    const shade = (c, amt) => (amt >= 0 ? mix(c, '#ffffff', amt) : mix(c, '#000000', -amt));
    function rgba(c, a) {
        const p = parseHex(c);
        return 'rgba(' + p[0] + ',' + p[1] + ',' + p[2] + ',' + clamp(a, 0, 1).toFixed(3) + ')';
    }
    function lum(c) {
        const p = parseHex(c).map((v) => {
            v /= 255;
            return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * p[0] + 0.7152 * p[1] + 0.0722 * p[2];
    }
    function toHsl(c) {
        const [r, g, b] = parseHex(c).map((v) => v / 255);
        const mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2;
        if (mx === mn) return [0, 0, l];
        const d = mx - mn, s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
        let h;
        if (mx === r) h = (g - b) / d + (g < b ? 6 : 0);
        else if (mx === g) h = (b - r) / d + 2;
        else h = (r - g) / d + 4;
        return [h / 6, s, l];
    }
    function fromHsl(h, s, l) {
        const f = (n) => {
            const k = (n + h * 12) % 12, a = s * Math.min(l, 1 - l);
            return l - a * Math.max(-1, Math.min(k - 3, 9 - k, 1));
        };
        return toHex([f(0) * 255, f(8) * 255, f(4) * 255]);
    }

    // ---- canvas ----

    function makeCanvas(w, h) {
        w = Math.max(1, Math.round(w));
        h = Math.max(1, Math.round(h));
        if (typeof document === 'undefined') {
            // in the painting worker: painted by the processor. On the graphics card its drawing and
            // read-backs (the grain) held up the browser's one GPU thread, and with it the page's frames
            const c = new OffscreenCanvas(w, h), get = c.getContext.bind(c);
            c.getContext = (type, opts) => get(type, Object.assign({ willReadFrequently: true }, opts));
            return c;
        }
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        return c;
    }

    const CAN_FILTER = (function () {
        try {
            const x = makeCanvas(2, 2).getContext('2d');
            x.filter = 'blur(2px)';
            return x.filter === 'blur(2px)';
        } catch (e) {
            return false;
        }
    })();

    /** Draws `src` blurred by px at (x, y); a down-and-up scale stands in where ctx.filter is missing. */
    function drawBlurred(g, src, px, x, y) {
        if (px < 0.4) {
            g.drawImage(src, x, y);
            return;
        }
        if (CAN_FILTER) {
            g.filter = 'blur(' + px.toFixed(2) + 'px)';
            g.drawImage(src, x, y);
            g.filter = 'none';
            return;
        }
        const k = Math.max(1, px / 1.2);
        const small = makeCanvas(src.width / k, src.height / k);
        const s = small.getContext('2d');
        s.imageSmoothingQuality = 'high';
        s.drawImage(src, 0, 0, small.width, small.height);
        g.save();
        g.imageSmoothingQuality = 'high';
        g.drawImage(small, x, y, src.width, src.height);
        g.restore();
    }

    /**
     * Draws fn's shapes through a blur of `blur` design px (depth of field for one
     * layer). Shapes may run past the stage: the margin is kept so edges stay full.
     */
    function layer(g, blur, fn) {
        const T = g.getTransform();
        const px = blur * (Math.hypot(T.a, T.b) || 1);
        if (px < 0.4) {
            fn(g);
            return;
        }
        const pad = Math.ceil(px * 3) + 2;
        const tmp = makeCanvas(g.canvas.width + pad * 2, g.canvas.height + pad * 2);
        const t = tmp.getContext('2d');
        t.setTransform(T.a, T.b, T.c, T.d, T.e + pad, T.f + pad);
        fn(t);
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        drawBlurred(g, tmp, px, -pad, -pad);
        g.restore();
    }

    /** The whole canvas thrown softly out of focus (edges clamped, so no dark rim). */
    function softFocus(src, px) {
        const w = src.width, h = src.height, p = Math.ceil(px * 3) + 2;
        const big = makeCanvas(w + 2 * p, h + 2 * p);
        const b = big.getContext('2d');
        b.drawImage(src, p, p);
        b.drawImage(src, 0, 0, 1, h, 0, p, p, h);
        b.drawImage(src, w - 1, 0, 1, h, w + p, p, p, h);
        b.drawImage(src, 0, 0, w, 1, p, 0, w, p);
        b.drawImage(src, 0, h - 1, w, 1, p, h + p, w, p);
        b.drawImage(src, 0, 0, 1, 1, 0, 0, p, p);
        b.drawImage(src, w - 1, 0, 1, 1, w + p, 0, p, p);
        b.drawImage(src, 0, h - 1, 1, 1, 0, h + p, p, p);
        b.drawImage(src, w - 1, h - 1, 1, 1, w + p, h + p, p, p);
        const out = makeCanvas(w, h);
        drawBlurred(out.getContext('2d'), big, px, -p, -p);
        return out;
    }

    let grainTile = null;
    function addGrain(cv, amount) {
        if (!amount) return;
        if (!grainTile) {
            grainTile = makeCanvas(128, 128);
            const x = grainTile.getContext('2d');
            const img = x.createImageData(128, 128);
            const r = seeded(777);
            for (let i = 0; i < img.data.length; i += 4) {
                const v = 128 + (r() + r() + r() - 1.5) * 90;
                img.data[i] = img.data[i + 1] = img.data[i + 2] = v;
                img.data[i + 3] = 255;
            }
            x.putImageData(img, 0, 0);
        }
        const g = cv.getContext('2d');
        g.save();
        g.globalCompositeOperation = 'overlay';
        g.globalAlpha = amount;
        g.fillStyle = g.createPattern(grainTile, 'repeat');
        g.fillRect(0, 0, cv.width, cv.height);
        g.restore();
    }

    // ---- drawing ----

    function lin(g, x0, y0, x1, y1, stops) {
        const gr = g.createLinearGradient(x0, y0, x1, y1);
        stops.forEach((s) => gr.addColorStop(s[0], s[1]));
        return gr;
    }
    function rad(g, x, y, r0, r1, stops) {
        const gr = g.createRadialGradient(x, y, r0, x, y, r1);
        stops.forEach((s) => gr.addColorStop(s[0], s[1]));
        return gr;
    }
    function fill(g, style) {
        g.fillStyle = style;
        g.fillRect(-60, -60, W + 120, H + 120);
    }
    /** A soft pool of light (op: composite to use, e.g. 'lighter' or 'screen'). */
    function glow(g, x, y, r, color, alpha, op) {
        g.save();
        if (op) g.globalCompositeOperation = op;
        g.fillStyle = rad(g, x, y, 0, r, [[0, rgba(color, alpha)], [0.35, rgba(color, alpha * 0.5)], [0.7, rgba(color, alpha * 0.14)], [1, rgba(color, 0)]]);
        g.fillRect(x - r, y - r, r * 2, r * 2);
        g.restore();
    }
    /** An out-of-focus point of light: an even disc with a soft rim. */
    function bokeh(g, x, y, r, color, alpha) {
        g.fillStyle = rad(g, x, y, 0, r, [[0, rgba(color, alpha * 0.7)], [0.75, rgba(color, alpha * 0.85)], [0.9, rgba(color, alpha)], [1, rgba(color, 0)]]);
        g.beginPath();
        g.arc(x, y, r, 0, TAU);
        g.fill();
    }
    function vignette(g, strength, cx, cy) {
        g.fillStyle = rad(g, cx === undefined ? W / 2 : cx, cy === undefined ? H * 0.45 : cy, H * 0.35, W * 0.78,
            [[0, 'rgba(0,0,0,0)'], [0.6, 'rgba(0,0,0,' + (strength * 0.35).toFixed(3) + ')'], [1, 'rgba(0,0,0,' + strength.toFixed(3) + ')']]);
        g.fillRect(-60, -60, W + 120, H + 120);
    }
    function roundRect(g, x, y, w, h, r) {
        r = Math.min(r, w / 2, h / 2);
        g.beginPath();
        g.moveTo(x + r, y);
        g.arcTo(x + w, y, x + w, y + h, r);
        g.arcTo(x + w, y + h, x, y + h, r);
        g.arcTo(x, y + h, x, y, r);
        g.arcTo(x, y, x + w, y, r);
        g.closePath();
    }
    function poly(g, pts) {
        g.beginPath();
        pts.forEach((p, i) => (i ? g.lineTo(p[0], p[1]) : g.moveTo(p[0], p[1])));
        g.closePath();
    }
    function circle(g, x, y, r) {
        g.beginPath();
        g.arc(x, y, r, 0, TAU);
    }
    /** A wall shadow under a ledge (shelf board, frame …). */
    function ledgeShadow(g, x, y, w, depth, alpha) {
        g.fillStyle = lin(g, 0, y, 0, y + depth, [[0, 'rgba(25,15,8,' + alpha + ')'], [1, 'rgba(25,15,8,0)']]);
        g.fillRect(x, y, w, depth);
    }

    /** A mountain ridge by midpoint displacement, filled down to the bottom. */
    function ridge(g, rnd, baseY, amp, color, rough, x0, x1) {
        x0 = x0 === undefined ? -60 : x0;
        x1 = x1 === undefined ? W + 60 : x1;
        const n = 129, pts = new Float64Array(n);
        pts[0] = rnd();
        pts[n - 1] = rnd();
        let step = n - 1, scale = 1;
        while (step > 1) {
            for (let i = step / 2; i < n; i += step) pts[i] = (pts[i - step / 2] + pts[i + step / 2]) / 2 + (rnd() - 0.5) * scale;
            step /= 2;
            scale *= rough;
        }
        g.beginPath();
        g.moveTo(x0, H + 60);
        for (let i = 0; i < n; i++) g.lineTo(x0 + i * (x1 - x0) / (n - 1), baseY - pts[i] * amp);
        g.lineTo(x1, H + 60);
        g.closePath();
        g.fillStyle = lin(g, 0, baseY - amp, 0, baseY + 160, [[0, shade(color, 0.06)], [1, shade(color, -0.1)]]);
        g.fill();
    }

    /** A band of mist lying across at y. */
    function mist(g, y, depth, alpha, color) {
        g.fillStyle = lin(g, 0, y - depth, 0, y + depth, [[0, rgba(color || '#ffffff', 0)], [0.5, rgba(color || '#ffffff', alpha)], [1, rgba(color || '#ffffff', 0)]]);
        g.fillRect(-60, y - depth, W + 120, depth * 2);
    }

    // ------------------------------------------------------------------
    // Furniture and props shared by the rooms
    // ------------------------------------------------------------------

    const BOOK_COLOURS = ['#7a2e2a', '#2f4858', '#264653', '#3f5e4a', '#b08d3c', '#e4d6bd', '#2b2b2e', '#5e5a57',
        '#8c4a32', '#41507a', '#a7896a', '#6d2f48', '#c9b28e', '#355c7d', '#9c3d2e', '#4b6b5d', '#d8cfc0', '#1f2c3d'];

    function spine(g, rnd, x, y, w, h, c) {
        g.fillStyle = lin(g, x, 0, x + w, 0, [[0, shade(c, -0.3)], [0.25, shade(c, 0.12)], [0.6, c], [1, shade(c, -0.4)]]);
        g.fillRect(x, y, w, h);
        const band = lum(c) > 0.4 ? 'rgba(60,40,20,0.45)' : 'rgba(225,200,140,0.55)';
        if (rnd() < 0.7) {
            g.fillStyle = band;
            g.fillRect(x + 1, y + h * rand(rnd, 0.06, 0.12), w - 2, rand(rnd, 1.5, 4));
            g.fillRect(x + 1, y + h * rand(rnd, 0.84, 0.9), w - 2, rand(rnd, 1.5, 4));
        }
        if (rnd() < 0.45) {
            g.fillStyle = lum(c) > 0.4 ? 'rgba(40,30,20,0.35)' : 'rgba(240,228,200,0.45)';
            g.fillRect(x + w * 0.3, y + h * rand(rnd, 0.25, 0.4), Math.max(1.5, w * 0.4), h * rand(rnd, 0.25, 0.4));
        }
    }

    /** Fills a shelf from x0 to x1 standing on baseY: books, stacks, the odd object. */
    function shelfBooks(g, rnd, x0, x1, baseY, maxH, accent) {
        let x = x0 + rand(rnd, 2, 14);
        while (x < x1 - 10) {
            const r = rnd(), room = x1 - x;
            if (r < 0.07 && room > 80) { // a stack lying flat
                const n = 3 + Math.floor(rnd() * 4), bw = rand(rnd, 56, Math.min(84, room - 8));
                let y = baseY;
                for (let k = 0; k < n; k++) {
                    const bh = rand(rnd, 9, 15), off = rand(rnd, -4, 4);
                    const c = pick(rnd, BOOK_COLOURS);
                    g.fillStyle = lin(g, 0, y - bh, 0, y, [[0, shade(c, 0.12)], [1, shade(c, -0.3)]]);
                    g.fillRect(x + off, y - bh, bw, bh);
                    g.fillStyle = 'rgba(240,230,210,0.5)';
                    g.fillRect(x + off + bw - 3, y - bh + 2, 2, bh - 4);
                    y -= bh;
                }
                x += bw + rand(rnd, 6, 14);
            } else if (r < 0.12 && room > 60) { // a small object
                const kind = rnd();
                if (kind < 0.4) vase(g, x + 22, baseY, rand(rnd, 0.7, 1.1) * maxH * 0.55, rnd() < 0.5 && accent ? mix(accent, '#e8e0d4', 0.35) : pick(rnd, ['#e9e4da', '#5b6b73', '#b9734a', '#2c2c2c']));
                else if (kind < 0.7) pottedPlant(g, rnd, x + 24, baseY, maxH * 0.6);
                else smallFrame(g, rnd, x + 4, baseY, maxH * 0.62);
                x += rand(rnd, 52, 64);
            } else if (r < 0.17) {
                x += rand(rnd, 5, 16);
            } else {
                const run = 3 + Math.floor(rnd() * 9);
                for (let k = 0; k < run && x < x1 - 10; k++) {
                    const bw = Math.min(rand(rnd, 9, 24), x1 - x - 2), bh = maxH * rand(rnd, 0.7, 0.97);
                    spine(g, rnd, x, baseY - bh, bw, bh, pick(rnd, BOOK_COLOURS));
                    x += bw + (rnd() < 0.25 ? 1 : 0);
                }
                if (rnd() < 0.25 && x < x1 - 30) { // one leaning on the end
                    const bw = rand(rnd, 10, 18), bh = maxH * rand(rnd, 0.7, 0.9), lean = rand(rnd, 0.12, 0.3);
                    g.save();
                    g.translate(x + Math.sin(lean) * bh, baseY);
                    g.rotate(lean);
                    spine(g, rnd, -bw, -bh, bw, bh, pick(rnd, BOOK_COLOURS));
                    g.restore();
                    x += Math.sin(lean) * bh + bw + 6;
                }
            }
        }
    }

    function vase(g, cx, base, h, c) {
        const w = h * 0.55;
        g.beginPath();
        g.moveTo(cx - w * 0.22, base - h);
        g.bezierCurveTo(cx - w * 0.2, base - h * 0.75, cx - w * 0.62, base - h * 0.6, cx - w * 0.5, base - h * 0.25);
        g.quadraticCurveTo(cx - w * 0.42, base, cx - w * 0.3, base);
        g.lineTo(cx + w * 0.3, base);
        g.quadraticCurveTo(cx + w * 0.42, base, cx + w * 0.5, base - h * 0.25);
        g.bezierCurveTo(cx + w * 0.62, base - h * 0.6, cx + w * 0.2, base - h * 0.75, cx + w * 0.22, base - h);
        g.closePath();
        g.fillStyle = lin(g, cx - w / 2, 0, cx + w / 2, 0, [[0, shade(c, -0.25)], [0.35, shade(c, 0.18)], [1, shade(c, -0.35)]]);
        g.fill();
    }

    function pottedPlant(g, rnd, cx, base, h) {
        const pw = h * 0.42, ph = h * 0.34;
        for (let k = 0; k < 14; k++) {
            const a = -Math.PI / 2 + rand(rnd, -1.1, 1.1), len = h * rand(rnd, 0.4, 0.75);
            const lx = cx + Math.cos(a) * len * 0.6, ly = base - ph - Math.sin(-a) * len * 0.75;
            g.fillStyle = pick(rnd, ['#3d6b3a', '#4f7f44', '#2f5530', '#5f8f4f']);
            g.beginPath();
            g.ellipse(lx, ly, len * 0.28, len * 0.11, a, 0, TAU);
            g.fill();
        }
        poly(g, [[cx - pw / 2, base - ph], [cx + pw / 2, base - ph], [cx + pw * 0.38, base], [cx - pw * 0.38, base]]);
        g.fillStyle = lin(g, cx - pw / 2, 0, cx + pw / 2, 0, [[0, '#8a5a3c'], [0.4, '#b77b52'], [1, '#6f4630']]);
        g.fill();
    }

    function smallFrame(g, rnd, x, base, h) {
        const w = h * 0.8;
        g.save();
        g.translate(x + w * 0.1, base);
        g.rotate(-0.08);
        g.fillStyle = '#2b2622';
        g.fillRect(0, -h, w, h);
        g.fillStyle = '#efe9df';
        g.fillRect(w * 0.08, -h * 0.93, w * 0.84, h * 0.86);
        g.fillStyle = lin(g, 0, -h, 0, 0, [[0, pick(rnd, ['#9fb7c9', '#d9b38c', '#a9b89a'])], [1, pick(rnd, ['#5d6d5a', '#7d5a48', '#46566a'])]]);
        g.fillRect(w * 0.18, -h * 0.82, w * 0.64, h * 0.64);
        g.restore();
    }

    /** A wooden shelving unit with books (rows = y of each board, top to bottom). */
    function shelfUnit(g, rnd, x, w, rows, o) {
        const board = 14, side = 16;
        g.fillStyle = lin(g, x, 0, x + w, 0, [[0, shade(o.back, -0.15)], [0.5, o.back], [1, shade(o.back, -0.2)]]);
        g.fillRect(x, rows[0], w, rows[rows.length - 1] - rows[0] + board);
        for (let i = 0; i < rows.length - 1; i++) {
            const top = rows[i] + board, bottom = rows[i + 1];
            shelfBooks(g, rnd, x + side + 2, x + w - side - 2, bottom, bottom - top - 12, o.accent);
            ledgeShadow(g, x + side, top, w - side * 2, 42, 0.55);
        }
        rows.forEach((y) => {
            g.fillStyle = lin(g, 0, y, 0, y + board, [[0, shade(o.wood, 0.22)], [0.3, shade(o.wood, 0.08)], [1, shade(o.wood, -0.25)]]);
            g.fillRect(x, y, w, board);
        });
        [x, x + w - side].forEach((sx) => {
            g.fillStyle = lin(g, sx, 0, sx + side, 0, [[0, shade(o.wood, -0.2)], [0.4, shade(o.wood, 0.12)], [1, shade(o.wood, -0.25)]]);
            g.fillRect(sx, rows[0], side, rows[rows.length - 1] - rows[0] + board);
        });
    }

    /** A framed picture on the wall, with mat, glass glare and a cast shadow. */
    function framed(g, rnd, x, y, w, h, kind, accent, frameColour) {
        g.save();
        g.shadowColor = 'rgba(40,25,10,0.35)';
        g.shadowBlur = 16;
        g.shadowOffsetX = 4;
        g.shadowOffsetY = 8;
        g.fillStyle = frameColour || '#2a2420';
        g.fillRect(x, y, w, h);
        g.restore();
        const b = Math.max(4, Math.min(w, h) * 0.05);
        g.fillStyle = '#f1ede5';
        g.fillRect(x + b, y + b, w - 2 * b, h - 2 * b);
        const m = Math.min(w, h) * 0.11;
        const ix = x + b + m, iy = y + b + m, iw = w - 2 * (b + m), ih = h - 2 * (b + m);
        g.save();
        g.beginPath();
        g.rect(ix, iy, iw, ih);
        g.clip();
        if (kind === 'landscape') {
            g.fillStyle = lin(g, 0, iy, 0, iy + ih, [[0, '#9db9cf'], [0.55, '#e6d9bf'], [0.56, '#7e9a86'], [1, '#4d6656']]);
            g.fillRect(ix, iy, iw, ih);
            g.fillStyle = '#8aa3a6';
            poly(g, [[ix, iy + ih * 0.56], [ix + iw * 0.25, iy + ih * 0.33], [ix + iw * 0.45, iy + ih * 0.48], [ix + iw * 0.7, iy + ih * 0.28], [ix + iw, iy + ih * 0.5], [ix + iw, iy + ih * 0.56]]);
            g.fill();
            g.fillStyle = '#5f7d6c';
            poly(g, [[ix, iy + ih * 0.7], [ix + iw * 0.4, iy + ih * 0.58], [ix + iw, iy + ih * 0.72], [ix + iw, iy + ih], [ix, iy + ih]]);
            g.fill();
        } else if (kind === 'abstract') {
            g.fillStyle = '#ece3d3';
            g.fillRect(ix, iy, iw, ih);
            g.fillStyle = accent ? mix(accent, '#d9c7a8', 0.25) : '#d08a4a';
            circle(g, ix + iw * 0.38, iy + ih * 0.38, iw * 0.3);
            g.fill();
            g.fillStyle = '#2f4858';
            g.fillRect(ix + iw * 0.45, iy + ih * 0.5, iw * 0.4, ih * 0.38);
            g.strokeStyle = '#a24b37';
            g.lineWidth = Math.max(2, iw * 0.05);
            g.beginPath();
            g.arc(ix + iw * 0.3, iy + ih * 0.95, iw * 0.35, -Math.PI, 0);
            g.stroke();
        } else {
            g.fillStyle = lin(g, ix, iy, ix + iw, iy + ih, [[0, '#d7d2ca'], [1, '#77726b']]);
            g.fillRect(ix, iy, iw, ih);
            g.fillStyle = 'rgba(40,36,32,0.55)';
            g.beginPath();
            g.ellipse(ix + iw * 0.5, iy + ih * 0.95, iw * 0.38, ih * 0.38, 0, 0, TAU);
            g.fill();
            circle(g, ix + iw * 0.5, iy + ih * 0.45, iw * 0.18);
            g.fill();
        }
        g.restore();
        g.fillStyle = lin(g, x, y, x + w, y + h, [[0, 'rgba(255,255,255,0.18)'], [0.45, 'rgba(255,255,255,0)'], [1, 'rgba(255,255,255,0.05)']]);
        g.fillRect(x + b, y + b, w - 2 * b, h - 2 * b);
    }

    /** A table lamp with a glowing fabric shade; the light pools on the wall. */
    function tableLamp(g, cx, base, s) {
        glow(g, cx, base - 170 * s, 520 * s, '#ffcf8a', 0.55, 'screen');
        glow(g, cx, base - 150 * s, 170 * s, '#ffe7bd', 0.6, 'screen');
        g.fillStyle = lin(g, cx - 30 * s, 0, cx + 30 * s, 0, [[0, '#5a4a3c'], [0.4, '#a58b6c'], [1, '#3f342b']]);
        g.beginPath();
        g.ellipse(cx, base - 45 * s, 34 * s, 46 * s, 0, 0, TAU);
        g.fill();
        g.fillRect(cx - 4 * s, base - 120 * s, 8 * s, 40 * s);
        g.fillRect(cx - 20 * s, base - 6 * s, 40 * s, 6 * s);
        poly(g, [[cx - 46 * s, base - 205 * s], [cx + 46 * s, base - 205 * s], [cx + 72 * s, base - 120 * s], [cx - 72 * s, base - 120 * s]]);
        g.fillStyle = lin(g, 0, base - 205 * s, 0, base - 120 * s, [[0, '#f9e6c4'], [0.7, '#fff3dc'], [1, '#ffe2b0']]);
        g.fill();
        g.fillStyle = 'rgba(255,240,205,0.9)';
        g.fillRect(cx - 72 * s, base - 124 * s, 144 * s, 4 * s);
    }

    /** A plant in a pot, leaves backlit where they overlap the light. */
    function floorPlant(g, rnd, cx, base, s) {
        const stems = [[-0.5, 380], [0.15, 430], [0.55, 330], [-0.15, 300]];
        stems.forEach(([lean, hgt]) => {
            const tx = cx + lean * 160 * s, ty = base - hgt * s;
            g.strokeStyle = '#4a3a28';
            g.lineWidth = 5 * s;
            g.beginPath();
            g.moveTo(cx, base - 100 * s);
            g.quadraticCurveTo(cx + lean * 40 * s, base - hgt * 0.5 * s, tx, ty);
            g.stroke();
            for (let k = 0; k < 9; k++) {
                const u = 0.35 + k * 0.08 + rnd() * 0.03;
                const px = cx + (tx - cx) * u * u + lean * 40 * s * 2 * u * (1 - u);
                const py = base - 100 * s + (ty - base + 100 * s) * u;
                const side = k % 2 ? 1 : -1;
                const ang = -Math.PI / 2 + side * rand(rnd, 0.5, 1.1) + lean * 0.4;
                const len = rand(rnd, 46, 70) * s;
                const lx = px + Math.cos(ang) * len * 0.55, ly = py + Math.sin(ang) * len * 0.55;
                const c = pick(rnd, ['#2c4a27', '#355a2e', '#3f6a35', '#27401f']);
                g.fillStyle = lin(g, lx - len / 2, ly, lx + len / 2, ly, [[0, shade(c, -0.15)], [0.6, c], [1, shade(c, 0.35)]]);
                g.beginPath();
                g.ellipse(lx, ly, len * 0.55, len * 0.36, ang, 0, TAU);
                g.fill();
                g.strokeStyle = 'rgba(160,190,120,0.35)';
                g.lineWidth = 1.5 * s;
                g.beginPath();
                g.moveTo(px, py);
                g.lineTo(px + Math.cos(ang) * len, py + Math.sin(ang) * len);
                g.stroke();
            }
        });
        const pw = 130 * s, ph = 120 * s;
        poly(g, [[cx - pw / 2, base - ph], [cx + pw / 2, base - ph], [cx + pw * 0.4, base], [cx - pw * 0.4, base]]);
        g.fillStyle = lin(g, cx - pw / 2, 0, cx + pw / 2, 0, [[0, '#bdb4a7'], [0.35, '#ece6dc'], [1, '#a39a8d']]);
        g.fill();
    }

    // ------------------------------------------------------------------
    // Office
    // ------------------------------------------------------------------

    function towers(t, rnd, x0, x1, base, hr, wr, color, lines) {
        let x = x0;
        while (x < x1) {
            const w = rand(rnd, wr[0], wr[1]), h = rand(rnd, hr[0], hr[1]), top = base - h;
            t.fillStyle = lin(t, x, 0, x + w, 0, [[0, shade(color, 0.16)], [0.5, color], [1, shade(color, -0.1)]]);
            t.fillRect(x, top, w, H - top + 60);
            if (rnd() < 0.35) t.fillRect(x + w * 0.3, top - rand(rnd, 8, 26), w * 0.28, 30);
            t.fillStyle = rgba('#ffffff', lines);
            for (let y = top + 6; y < H; y += 7) t.fillRect(x + 2, y, w - 4, 1.3);
            t.fillStyle = rgba('#20303f', lines * 0.6);
            for (let xx = x + 7; xx < x + w - 4; xx += 10) t.fillRect(xx, top + 4, 1.2, H - top);
            x += w + rand(rnd, 3, 16);
        }
    }

    function office(g, o, rnd) {
        fill(g, lin(g, 0, 0, W, 0, [[0, '#ebe7e1'], [0.62, '#e2ded7'], [1, '#c6c0b7']]));
        fill(g, lin(g, 0, 0, 0, H, [[0, 'rgba(0,0,0,0.06)'], [0.15, 'rgba(0,0,0,0)'], [0.8, 'rgba(0,0,0,0)'], [1, 'rgba(0,0,0,0.05)']]));
        g.fillStyle = lin(g, 0, 0, 0, 44, [[0, '#cbc6bf'], [1, '#dedad4']]);
        g.fillRect(-60, -60, W + 120, 102);

        const wx0 = -40, wx1 = 744, wy0 = 44, wy1 = 606;
        g.save();
        g.beginPath();
        g.rect(wx0, wy0, wx1 - wx0, wy1 - wy0);
        g.clip();
        layer(g, 7, (t) => {
            t.fillStyle = lin(t, 0, wy0, 0, wy1, [[0, '#84acd6'], [0.42, '#b9d1e6'], [0.7, '#e2eaef'], [1, '#efede6']]);
            t.fillRect(wx0 - 40, wy0 - 40, wx1 - wx0 + 80, wy1 - wy0 + 80);
            glow(t, 140, 90, 560, '#fff6df', 0.6);
            towers(t, rnd, wx0 - 60, wx1 + 60, 455, [120, 260], [40, 90], '#b5c3d1', 0.1);
            towers(t, rnd, wx0 - 60, wx1 + 60, 500, [130, 330], [60, 120], '#93a4b7', 0.14);
            towers(t, rnd, wx0 - 60, wx1 + 60, 565, [80, 220], [80, 150], '#728599', 0.2);
            for (let k = 0; k < 46; k++) {
                t.fillStyle = pick(rnd, ['#5e7d4e', '#6c8b57', '#4e6c44', '#7a9660']);
                circle(t, rand(rnd, wx0, wx1), rand(rnd, 560, 612), rand(rnd, 18, 44));
                t.fill();
            }
        });
        g.fillStyle = lin(g, 0, wy0, 520, wy1, [[0, 'rgba(255,255,255,0.12)'], [0.5, 'rgba(255,255,255,0)'], [1, 'rgba(255,255,255,0.07)']]);
        g.fillRect(wx0, wy0, wx1 - wx0, wy1 - wy0);
        g.restore();

        g.fillStyle = '#25272a';
        [170, 366, 562].forEach((x) => g.fillRect(x, wy0, 9, wy1 - wy0));
        g.fillRect(wx1 - 10, wy0, 12, wy1 - wy0);
        g.fillRect(wx0, wy0 - 6, wx1 - wx0 + 2, 10);
        g.fillRect(wx0, wy1 - 4, wx1 - wx0 + 2, 12);
        g.fillStyle = 'rgba(255,255,255,0.18)';
        [170, 366, 562].forEach((x) => g.fillRect(x + 1, wy0, 1.5, wy1 - wy0));

        g.fillStyle = lin(g, 0, wy1 + 8, 0, H, [[0, '#bf9f7c'], [1, '#9a7b5b']]);
        g.fillRect(-60, wy1 + 8, W + 120, H);
        g.fillStyle = 'rgba(255,244,222,0.38)';
        poly(g, [[-40, wy1 + 8], [wx1, wy1 + 8], [wx1 + 300, H + 40], [80, H + 40]]);
        g.fill();
        glow(g, 800, 320, 560, '#fffaf0', 0.4, 'screen');

        // floating oak shelves on the right
        const oak = '#b78d62';
        [[250, 890, 1250], [410, 870, 1262]].forEach(([y, x0, x1], i) => {
            ledgeShadow(g, x0 + 8, y + 12, x1 - x0 - 8, 34, 0.28);
            if (i === 0) {
                shelfBooks(g, seeded(11), x0 + 10, x0 + 150, y, 120);
                pottedPlant(g, rnd, x0 + 205, y, 110);
                smallFrame(g, rnd, x0 + 262, y, 96);
            } else {
                shelfBooks(g, seeded(23), x0 + 6, x0 + 120, y, 110);
                vase(g, x0 + 185, y, 96, mix(o.accent, '#e9e2d6', 0.3));
                vase(g, x0 + 232, y, 66, '#e7e1d6');
                shelfBooks(g, seeded(37), x0 + 268, x1 - 14, y, 116);
            }
            g.fillStyle = lin(g, 0, y, 0, y + 14, [[0, shade(oak, 0.25)], [1, shade(oak, -0.2)]]);
            g.fillRect(x0, y, x1 - x0, 14);
        });
        // low credenza with a lamp
        g.fillStyle = lin(g, 0, 548, 0, H, [[0, '#f0ede8'], [1, '#d5d0c8']]);
        g.fillRect(860, 548, 460, 200);
        g.fillStyle = 'rgba(0,0,0,0.12)';
        [1010, 1160].forEach((x) => g.fillRect(x, 560, 2, 160));
        g.fillStyle = lin(g, 0, 536, 0, 550, [[0, shade(oak, 0.2)], [1, shade(oak, -0.15)]]);
        g.fillRect(852, 536, 476, 14);
        tableLamp(g, 1180, 536, 0.8);
        layer(g, 3, (t) => floorPlant(t, rnd, 120, 712, 1.05));
        vignette(g, 0.2);
    }

    function homeoffice(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#c4a98a'], [0.55, '#cfb595'], [1, '#b39677']]));
        fill(g, lin(g, 0, 0, W, 0, [[0, 'rgba(60,35,15,0.12)'], [0.5, 'rgba(60,35,15,0)'], [1, 'rgba(60,35,15,0.05)']]));
        // the wall's slightly uneven plaster
        for (let k = 0; k < 40; k++) glow(g, rand(rnd, 0, W), rand(rnd, 0, H), rand(rnd, 60, 200), pick(rnd, ['#e0c8a8', '#a88a6a']), 0.06);
        glow(g, 1150, 330, 760, '#ffd49a', 0.5, 'screen');

        framed(g, rnd, 790, 104, 220, 158, 'landscape');
        framed(g, rnd, 1040, 124, 100, 132, 'abstract', o.accent, '#7a5a3e');
        framed(g, rnd, 404, 120, 108, 146, 'photo');

        // sideboard on the right
        g.fillStyle = lin(g, 0, 530, 0, H, [[0, '#6b4a33'], [1, '#4e3424']]);
        g.fillRect(760, 530, 600, 220);
        g.fillStyle = 'rgba(0,0,0,0.25)';
        [920, 1080, 1240].forEach((x) => g.fillRect(x, 548, 2, 170));
        g.fillStyle = 'rgba(255,220,170,0.25)';
        [900, 1060, 1220].forEach((x) => g.fillRect(x, 610, 10, 3));
        g.fillStyle = lin(g, 0, 516, 0, 532, [[0, '#9a7356'], [1, '#5e412d']]);
        g.fillRect(750, 516, 620, 16);
        tableLamp(g, 1160, 516, 1);
        pottedPlant(g, rnd, 860, 516, 150);
        // a short stack of books on the sideboard
        let y = 516;
        ['#2f4858', '#c9b28e', '#7a2e2a'].forEach((c) => {
            g.fillStyle = lin(g, 0, y - 14, 0, y, [[0, shade(c, 0.15)], [1, shade(c, -0.3)]]);
            g.fillRect(950, y - 14, 96, 14);
            y -= 14;
        });

        layer(g, 2.5, (t) => {
            shelfUnit(t, rnd, 18, 300, [24, 168, 312, 456, 600, 744], { wood: '#5d3f2c', back: '#3a281d', accent: o.accent });
        });
        glow(g, 200, 200, 420, '#ffcf96', 0.12, 'screen');
        vignette(g, 0.3);
    }

    function bookshelf(g, o, rnd) {
        fill(g, '#2a1c14');
        const cols = [-24, 300, 628, 956, 1284];
        const rows = [-6, 140, 286, 432, 578, 724];
        const wood = '#5a3b27';
        for (let c = 0; c < cols.length - 1; c++) {
            const x0 = cols[c] + 18, x1 = cols[c + 1];
            g.fillStyle = lin(g, x0, 0, x1, 0, [[0, '#1d130d'], [0.5, '#2b1d14'], [1, '#1d130d']]);
            g.fillRect(x0, rows[0], x1 - x0, rows[rows.length - 1] - rows[0]);
            for (let r = 0; r < rows.length - 1; r++) {
                const top = rows[r] + 16, bottom = rows[r + 1];
                shelfBooks(g, rnd, x0 + 2, x1 - 2, bottom, bottom - top - 14, o.accent);
                ledgeShadow(g, x0, top, x1 - x0, 48, 0.6);
            }
        }
        rows.forEach((y) => {
            g.fillStyle = lin(g, 0, y, 0, y + 16, [[0, shade(wood, 0.3)], [0.25, shade(wood, 0.1)], [1, shade(wood, -0.3)]]);
            g.fillRect(-60, y, W + 120, 16);
        });
        cols.forEach((x) => {
            g.fillStyle = lin(g, x, 0, x + 18, 0, [[0, shade(wood, -0.3)], [0.4, shade(wood, 0.15)], [1, shade(wood, -0.35)]]);
            g.fillRect(x, -60, 18, H + 120);
        });
        // warm light from above, falling off to the sides
        g.fillStyle = rad(g, W * 0.5, -120, 100, 1000, [[0, 'rgba(255,214,160,0.22)'], [1, 'rgba(255,214,160,0)']]);
        g.fillRect(-60, -60, W + 120, H + 120);
        vignette(g, 0.42);
    }

    function meetingroom(g, o, rnd) {
        // the open office seen through the glass
        layer(g, 8, (t) => {
            t.fillStyle = lin(t, 0, 0, 0, H, [[0, '#d9dad8'], [0.3, '#e9e8e4'], [0.58, '#e6e3dd'], [0.6, '#b8b2a8'], [1, '#a39d93']]);
            t.fillRect(-60, -60, W + 120, H + 120);
            for (let i = 0; i < 7; i++) { // rows of ceiling lights in perspective
                const y = 70 + i * 26 + i * i * 1.5, inset = 160 + i * 52;
                t.fillStyle = 'rgba(255,255,255,0.95)';
                t.fillRect(inset, y, W - inset * 2, 6 - i * 0.6);
                glow(t, W / 2, y, 260 - i * 20, '#ffffff', 0.25);
            }
            // the far wall: windows, and a slatted timber section
            t.fillStyle = '#f2efe9';
            t.fillRect(-60, 236, W + 120, 178);
            for (let x = 400; x < 1240; x += 112) {
                t.fillStyle = lin(t, 0, 250, 0, 400, [[0, '#d4e5f1'], [1, '#f4f3ee']]);
                t.fillRect(x, 252, 92, 150);
            }
            t.fillStyle = '#b88c62';
            t.fillRect(40, 236, 300, 178);
            t.fillStyle = 'rgba(70,45,25,0.35)';
            for (let x = 48; x < 340; x += 14) t.fillRect(x, 236, 4, 178);
            // two rows of desks (the nearer row bigger), monitors, chairs, a few people
            [[432, 1, 0.7], [496, 1.35, 1]].forEach(([y, s, near]) => {
                t.fillStyle = '#f7f6f2';
                for (let x = -20; x < W; x += 330 * s) t.fillRect(x, y, 290 * s, 9 * s);
                for (let x = 30; x < W; x += 82 * s) {
                    if (rnd() < 0.2) continue;
                    t.fillStyle = '#41454d';
                    t.fillRect(x, y - 30 * s, 44 * s, 27 * s);
                    t.fillStyle = '#8d9097';
                    t.fillRect(x + 20 * s, y - 4 * s, 4 * s, 4 * s);
                    const chairX = x + rand(rnd, -6, 10) * s, chairY = y + 12 * s;
                    if (rnd() < 0.3) { // someone working
                        t.fillStyle = pick(rnd, ['#4a5a78', '#7a4f45', '#5b6b55', '#3d3f46', '#9a8f80']);
                        roundRect(t, chairX - 4 * s, chairY - 16 * s, 40 * s, 40 * s, 14 * s);
                        t.fill();
                        t.fillStyle = pick(rnd, ['#3a2a22', '#5a4030', '#20181a']);
                        circle(t, chairX + 16 * s, chairY - 24 * s, 10 * s);
                        t.fill();
                    } else {
                        t.fillStyle = rnd() < 0.2 ? mix(o.accent, '#7d7f84', 0.45) : mix('#6c7079', '#e9e6e0', 0.25 * (1 - near));
                        roundRect(t, chairX, chairY, 32 * s, 34 * s, 9 * s);
                        t.fill();
                    }
                }
            });
            for (const x of [380, 760, 1150]) { // planters
                t.fillStyle = '#e9e6df';
                t.fillRect(x - 40, 452, 80, 40);
                t.fillStyle = pick(rnd, ['#5a7d4a', '#4b6e40']);
                for (let k = 0; k < 4; k++) {
                    circle(t, x + rand(rnd, -30, 30), 440 - rand(rnd, 0, 30), rand(rnd, 18, 28));
                    t.fill();
                }
            }
        });
        // the glass: a faint tint, reflections, a frosted band
        g.fillStyle = 'rgba(190,215,225,0.12)';
        g.fillRect(-60, 40, 1020, 600);
        g.save();
        g.globalCompositeOperation = 'screen';
        [[60, 0.1], [420, 0.07], [700, 0.08]].forEach(([x, a]) => {
            g.fillStyle = lin(g, x, 0, x + 200, 0, [[0, 'rgba(255,255,255,0)'], [0.5, 'rgba(255,255,255,' + a + ')'], [1, 'rgba(255,255,255,0)']]);
            poly(g, [[x, 40], [x + 120, 40], [x + 260, 640], [x + 140, 640]]);
            g.fill();
        });
        g.restore();
        g.fillStyle = 'rgba(250,250,250,0.62)';
        g.fillRect(-60, 318, 1020, 46);
        if (o.name) {
            g.save();
            g.font = '600 22px ' + SANS;
            g.fillStyle = 'rgba(255,255,255,0.75)';
            g.textBaseline = 'middle';
            const label = o.name.toUpperCase();
            for (let x = 30; x < 940; x += g.measureText(label).width + 120) g.fillText(label, x, 341);
            g.restore();
        }
        // aluminium framing
        const alu = (x, y, w, h) => {
            g.fillStyle = lin(g, x, y, x + w, y, [[0, '#8e959c'], [0.4, '#d5d9dd'], [1, '#7f868d']]);
            g.fillRect(x, y, w, h);
        };
        [-10, 310, 640].forEach((x) => alu(x, 40, 9, 600));
        alu(612, 250, 7, 190); // the glass door's pull handle
        g.fillStyle = 'rgba(0,0,0,0.12)';
        g.fillRect(620, 254, 3, 190);
        g.fillStyle = lin(g, 0, 30, 0, 50, [[0, '#b9bec3'], [1, '#8e959c']]);
        g.fillRect(-60, 32, 1030, 14);
        g.fillRect(-60, 632, 1030, 12);
        // ceiling of the room
        g.fillStyle = lin(g, 0, 0, 0, 34, [[0, '#dcdcda'], [1, '#ecebe8']]);
        g.fillRect(-60, -60, W + 120, 94);
        g.fillStyle = 'rgba(255,255,255,0.95)';
        g.fillRect(200, 10, 760, 8);
        glow(g, 580, 18, 300, '#ffffff', 0.25);

        // the solid wall on the right with the whiteboard
        g.fillStyle = lin(g, 960, 0, W, 0, [[0, '#d6d4cf'], [0.08, '#e7e5e0'], [1, '#d3d0ca']]);
        g.fillRect(960, 34, 400, 700);
        alu(956, 34, 10, 610);
        const bx = 1000, by = 150, bw = 260, bh = 250;
        g.save();
        g.shadowColor = 'rgba(0,0,0,0.2)';
        g.shadowBlur = 12;
        g.shadowOffsetY = 5;
        g.fillStyle = '#c9ced3';
        g.fillRect(bx - 6, by - 6, bw + 12, bh + 12);
        g.restore();
        g.fillStyle = lin(g, bx, by, bx + bw, by + bh, [[0, '#ffffff'], [0.6, '#f4f6f7'], [1, '#e8ebed']]);
        g.fillRect(bx, by, bw, bh);
        g.fillStyle = '#b8bec4';
        g.fillRect(bx + 10, by + bh + 6, bw - 20, 7);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        const ink = (c, w) => {
            g.strokeStyle = c;
            g.lineWidth = w;
        };
        ink('rgba(30,80,170,0.8)', 3);
        g.strokeRect(bx + 22, by + 26, 70, 40);
        g.strokeRect(bx + 150, by + 26, 80, 40);
        g.strokeRect(bx + 88, by + 120, 80, 40);
        g.beginPath();
        g.moveTo(bx + 92, by + 46);
        g.lineTo(bx + 146, by + 46);
        g.moveTo(bx + 190, by + 66);
        g.lineTo(bx + 140, by + 116);
        g.moveTo(bx + 140, by + 116);
        g.lineTo(bx + 140, by + 104);
        g.moveTo(bx + 140, by + 116);
        g.lineTo(bx + 152, by + 114);
        g.stroke();
        const scrawl = (x, y, len, c) => {
            ink(c, 2);
            g.beginPath();
            g.moveTo(x, y);
            for (let k = 0; k < len; k += 4) g.lineTo(x + k, y + Math.sin(k * 0.9 + x) * 3 + rnd() * 2);
            g.stroke();
        };
        scrawl(bx + 30, by + 46, 46, 'rgba(30,30,35,0.7)');
        scrawl(bx + 160, by + 46, 56, 'rgba(30,30,35,0.7)');
        scrawl(bx + 96, by + 140, 60, 'rgba(30,30,35,0.7)');
        for (let k = 0; k < 4; k++) scrawl(bx + 26, by + 190 + k * 14, 80 + rnd() * 120, k === 0 ? 'rgba(200,40,40,0.75)' : 'rgba(30,30,35,0.55)');
        ink('rgba(200,40,40,0.7)', 2.5);
        g.beginPath();
        g.ellipse(bx + 128, by + 140, 58, 32, 0, 0, TAU);
        g.stroke();

        // the table and the chair backs in the foreground
        layer(g, 3, (t) => {
            t.fillStyle = lin(t, 0, 620, 0, H, [[0, '#4a3326'], [0.15, '#3a281d'], [1, '#22170f']]);
            poly(t, [[-60, 640], [W + 60, 640], [W + 60, H + 60], [-60, H + 60]]);
            t.fill();
            t.fillStyle = 'rgba(255,240,220,0.16)';
            t.fillRect(-60, 640, W + 120, 4);
            glow(t, 400, 680, 300, '#ffffff', 0.07);
            [[40, 584], [1210, 594]].forEach(([x, y]) => { // mesh chair backs
                t.fillStyle = lin(t, x - 110, 0, x + 110, 0, [[0, '#1d1e22'], [0.45, '#3a3d44'], [1, '#1a1b1e']]);
                roundRect(t, x - 110, y, 220, 200, 48);
                t.fill();
                t.strokeStyle = 'rgba(200,205,215,0.25)';
                t.lineWidth = 3;
                roundRect(t, x - 104, y + 4, 208, 200, 44);
                t.stroke();
            });
        });
        vignette(g, 0.18);
    }

    // ------------------------------------------------------------------
    // Studio
    // ------------------------------------------------------------------

    function foamTile(g, x, y, s, c) {
        const cx = x + s / 2, cy = y + s / 2;
        const faces = [
            [[x, y], [x + s, y], [cx, cy], 0.09],
            [[x + s, y], [x + s, y + s], [cx, cy], -0.1],
            [[x + s, y + s], [x, y + s], [cx, cy], -0.22],
            [[x, y + s], [x, y], [cx, cy], -0.02],
        ];
        faces.forEach(([a, b, m, k]) => {
            poly(g, [a, b, m]);
            g.fillStyle = shade(c, k);
            g.fill();
        });
        g.strokeStyle = 'rgba(0,0,0,0.5)';
        g.lineWidth = 2.5;
        g.strokeRect(x + 1, y + 1, s - 2, s - 2);
    }

    function podcast(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#18171a'], [0.6, '#1e1c1f'], [1, '#121113']]));
        glow(g, 640, 200, 700, '#ff9a4a', 0.12, 'screen');
        const foamB = mix(mix(o.accent, '#6b6b6b', 0.5), '#1e1c20', 0.8);
        const panel = (x0, y0, cols, rowsN, s) => {
            for (let r = 0; r < rowsN; r++) {
                for (let c = 0; c < cols; c++) foamTile(g, x0 + c * s, y0 + r * s, s, (r + c) % 2 ? '#2a292d' : foamB);
            }
        };
        panel(24, 180, 4, 5, 86);
        panel(912, 180, 4, 5, 86);
        // the bulbs' light on the foam
        g.save();
        g.globalCompositeOperation = 'screen';
        g.fillStyle = rad(g, 640, 160, 50, 780, [[0, 'rgba(255,170,90,0.2)'], [1, 'rgba(255,170,90,0)']]);
        g.fillRect(-60, -60, W + 120, H + 120);
        g.restore();
        // desk
        g.fillStyle = lin(g, 0, 640, 0, H, [[0, '#3b2a20'], [1, '#1d140f']]);
        g.fillRect(-60, 640, W + 120, 140);
        g.fillStyle = 'rgba(255,190,120,0.22)';
        g.fillRect(-60, 640, W + 120, 3);
        // Edison bulbs on cords
        const bulbs = [[452, 150], [548, 232], [708, 190], [806, 118], [360, 96], [900, 250]];
        layer(g, 2, (t) => {
            bulbs.forEach(([x, y]) => {
                t.strokeStyle = '#0c0b0c';
                t.lineWidth = 2.5;
                t.beginPath();
                t.moveTo(x, -20);
                t.lineTo(x, y - 30);
                t.stroke();
                t.fillStyle = '#2b2522';
                t.fillRect(x - 7, y - 34, 14, 14);
            });
        });
        g.save();
        g.globalCompositeOperation = 'lighter';
        bulbs.forEach(([x, y]) => {
            glow(g, x, y, 230, '#ff9a3c', 0.28);
            glow(g, x, y, 70, '#ffc27a', 0.55);
        });
        g.restore();
        bulbs.forEach(([x, y]) => {
            g.fillStyle = rad(g, x, y, 2, 22, [[0, 'rgba(255,248,215,1)'], [0.35, 'rgba(255,200,110,0.95)'], [1, 'rgba(190,110,40,0.55)']]);
            g.beginPath();
            g.moveTo(x - 8, y - 20);
            g.bezierCurveTo(x - 24, y - 4, x - 22, y + 24, x, y + 26);
            g.bezierCurveTo(x + 22, y + 24, x + 24, y - 4, x + 8, y - 20);
            g.closePath();
            g.fill();
            g.strokeStyle = 'rgba(255,250,230,0.95)';
            g.lineWidth = 1.5;
            g.beginPath();
            g.moveTo(x - 6, y + 8);
            g.lineTo(x - 3, y - 6);
            g.lineTo(x, y + 8);
            g.lineTo(x + 3, y - 6);
            g.lineTo(x + 6, y + 8);
            g.stroke();
        });
        vignette(g, 0.45);
    }

    function neonColour(o) {
        if (o.accentGiven) {
            const [h, s] = toHsl(o.accent);
            if (s > 0.35) return fromHsl(h, Math.max(s, 0.9), 0.6);
        }
        return '#ff2d40';
    }

    /** The ON AIR sign (drawn after the soft focus: it stays nearly crisp). */
    function podcastSign(g, o) {
        const c = neonColour(o);
        const x = 948, y = 52, w = 268, h = 96;
        glow(g, x + w / 2, y + h / 2, 300, c, 0.3, 'screen');
        g.save();
        g.shadowColor = 'rgba(0,0,0,0.6)';
        g.shadowBlur = 18;
        g.shadowOffsetY = 6;
        roundRect(g, x, y, w, h, 16);
        g.fillStyle = '#0c0b0d';
        g.fill();
        g.restore();
        g.save();
        g.lineJoin = 'round';
        g.font = '800 54px ' + SANS;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        for (const [blur, width, alpha] of [[34, 10, 0.5], [16, 5, 0.75], [6, 3, 0.95]]) {
            g.shadowColor = c;
            g.shadowBlur = blur;
            g.strokeStyle = rgba(c, alpha);
            g.lineWidth = width;
            roundRect(g, x + 10, y + 10, w - 20, h - 20, 10);
            g.stroke();
            g.strokeText('ON AIR', x + w / 2, y + h / 2 + 2);
        }
        g.shadowBlur = 0;
        g.fillStyle = shade(c, 0.72);
        g.fillText('ON AIR', x + w / 2, y + h / 2 + 2);
        g.strokeStyle = shade(c, 0.6);
        g.lineWidth = 2;
        roundRect(g, x + 10, y + 10, w - 20, h - 20, 10);
        g.stroke();
        g.restore();
    }

    function tube(g, pts, c, wd, closed) {
        const path = () => {
            g.beginPath();
            pts.forEach((p, i) => (i ? g.lineTo(p[0], p[1]) : g.moveTo(p[0], p[1])));
            if (closed) g.closePath();
        };
        g.save();
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.globalCompositeOperation = 'lighter';
        for (const [k, a] of [[9, 0.05], [5, 0.1], [2.4, 0.28], [1.2, 0.6]]) {
            path();
            g.strokeStyle = rgba(c, a);
            g.lineWidth = wd * k;
            g.stroke();
        }
        path();
        g.strokeStyle = rgba(shade(c, 0.75), 0.95);
        g.lineWidth = wd * 0.5;
        g.stroke();
        g.restore();
    }

    function neon(g, o, rnd) {
        const floorY = 540;
        fill(g, lin(g, 0, 0, 0, H, [[0, '#05060e'], [0.55, '#0b0f24'], [0.75, '#070912'], [1, '#030408']]));
        for (let x = -40; x < W + 40; x += 216) { // wall panels catching a little of the light
            g.fillStyle = lin(g, x, 0, x + 204, 0, [[0, 'rgba(120,140,255,0.035)'], [0.5, 'rgba(120,140,255,0.01)'], [1, 'rgba(255,80,220,0.035)']]);
            g.fillRect(x + 6, 30, 204, floorY - 46);
            g.strokeStyle = 'rgba(140,160,255,0.08)';
            g.lineWidth = 2;
            g.strokeRect(x + 6, 30, 204, floorY - 46);
        }
        glow(g, 200, 300, 520, '#00e5ff', 0.14, 'lighter');
        glow(g, 1080, 300, 520, '#ff2bd6', 0.14, 'lighter');
        const cyan = '#19e6ff', magenta = '#ff2bd6';
        const tubes = [
            [[[60, 450], [1220, 450]], cyan, 4],
            [[[150, 70], [150, 520]], magenta, 4],
            [[[1130, 70], [1130, 520]], magenta, 4],
            [[[40, 150], [320, 40]], cyan, 3.5],
            [[[1240, 150], [960, 40]], cyan, 3.5],
            [[[380, 110], [900, 110], [900, 400], [380, 400]], magenta, 3, true],
        ];
        const hex = (cx, cy, r) => Array.from({ length: 6 }, (_, k) => [cx + Math.cos(k * Math.PI / 3) * r, cy + Math.sin(k * Math.PI / 3) * r]);
        tubes.push([hex(1010, 290, 58), cyan, 3, true], [hex(268, 300, 44), magenta, 3, true]);
        tubes.forEach(([pts, c, wd, closed]) => tube(g, pts, c, wd, closed));
        // glossy floor: the reflection and a grid
        g.fillStyle = lin(g, 0, floorY, 0, H, [[0, '#0c0f1e'], [1, '#04050a']]);
        g.fillRect(-60, floorY, W + 120, H);
        g.save();
        g.beginPath();
        g.rect(-60, floorY, W + 120, H);
        g.clip();
        layer(g, 6, (t) => {
            t.globalAlpha = 0.35;
            t.translate(0, floorY * 2);
            t.scale(1, -1);
            tubes.forEach(([pts, c, wd, closed]) => tube(t, pts, c, wd, closed));
        });
        g.strokeStyle = 'rgba(25,230,255,0.13)';
        g.lineWidth = 1.5;
        for (let k = 1; k < 12; k++) {
            const y = floorY + Math.pow(k / 11, 2) * (H - floorY + 20);
            g.beginPath();
            g.moveTo(-60, y);
            g.lineTo(W + 60, y);
            g.stroke();
        }
        for (let k = -16; k <= 16; k++) {
            g.beginPath();
            g.moveTo(640 + k * 40, floorY);
            g.lineTo(640 + k * 260, H + 40);
            g.stroke();
        }
        g.restore();
        g.fillStyle = 'rgba(25,230,255,0.25)';
        g.fillRect(-60, floorY, W + 120, 2);
        mist(g, floorY, 70, 0.07, '#7a8cff');
        vignette(g, 0.4);
    }

    const CODE = {
        kw: ['const', 'let', 'return', 'await', 'async', 'new', 'export'],
        id: ['room', 'stream', 'peer', 'track', 'frame', 'canvas', 'mask', 'user', 'session', 'config', 'result', 'items', 'layout', 'video', 'audio', 'state', 'event', 'socket', 'queue', 'scene'],
        fn: ['render', 'connect', 'update', 'fetchData', 'applyMask', 'drawFrame', 'join', 'publish', 'subscribe', 'encode', 'resolve', 'schedule', 'compose', 'notify', 'measure'],
        prop: ['width', 'height', 'id', 'status', 'length', 'ready', 'name', 'value', 'time', 'tracks', 'options'],
        str: ["'ready'", "'active'", "'video/webm'", "'meet'", "'live'", "'host'", "'guest'", "'#0f172a'"],
        cmt: ['keep the layout stable', 'retry once on timeout', 'scale to the device ratio', 'draw the mask, then the person', 'cached per room', 'smooth the edges', 'one frame behind is fine'],
        colour: { kw: '#c792ea', fn: '#82aaff', str: '#c3e88d', num: '#f78c6c', cmt: '#5f7e97', id: '#d6deeb', prop: '#7fdbca', p: '#89a4bb' },
    };

    function codeLine(rnd, depth) {
        const id = () => ['id', pick(rnd, CODE.id)], fn = () => ['fn', pick(rnd, CODE.fn)], pr = () => ['prop', pick(rnd, CODE.prop)];
        const p = (s) => ['p', s], kw = (s) => ['kw', s];
        const r = rnd();
        if (depth > 0 && r < 0.16) return { tokens: [p('}')], delta: -1, closer: true };
        if (r < 0.26 && depth < 3) return { tokens: [kw('if'), p(' ('), id(), p('.'), pr(), p(' === '), ['str', pick(rnd, CODE.str)], p(') {')], delta: 1 };
        if (r < 0.34 && depth < 3) return { tokens: [kw('async function '), fn(), p('('), id(), p(', '), id(), p(') {')], delta: 1 };
        if (r < 0.4 && depth < 3) return { tokens: [kw('for'), p(' ('), kw('const '), id(), p(' of '), id(), p('.'), pr(), p(') {')], delta: 1 };
        if (r < 0.5) return { tokens: [['cmt', '// ' + pick(rnd, CODE.cmt)]], delta: 0 };
        if (r < 0.64) return { tokens: [kw('const '), id(), p(' = '), kw('await '), fn(), p('('), id(), p(');')], delta: 0 };
        if (r < 0.74) return { tokens: [id(), p('.'), pr(), p(' = '), ['num', String(Math.floor(rnd() * 1920))], p(';')], delta: 0 };
        if (r < 0.84) return { tokens: [kw('return '), id(), p('.map(('), id(), p(') => '), fn(), p('('), id(), p('));')], delta: 0 };
        if (r < 0.92) return { tokens: [fn(), p('('), id(), p(', { '), pr(), p(': '), ['num', (rnd() * 4).toFixed(2)], p(' });')], delta: 0 };
        return { tokens: [], delta: 0 };
    }

    function codewall(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#0b0f17'], [1, '#0e1420']]));
        glow(g, 1120, 60, 760, o.accent, 0.12, 'screen');
        glow(g, 120, 700, 700, o.primary, 0.14, 'screen');
        g.font = '17px ' + MONO;
        g.textBaseline = 'alphabetic';
        const charW = g.measureText('m').width;
        [[30, 1], [672, 140]].forEach(([x0, startNo]) => {
            let depth = 0, no = startNo;
            for (let y = 34; y < H + 20; y += 25) {
                const line = codeLine(rnd, depth);
                if (line.closer) depth = Math.max(0, depth - 1);
                const fade = 0.55 + 0.45 * Math.sin(Math.PI * clamp(y / H, 0, 1));
                g.fillStyle = rgba('#5f7e97', 0.35 * fade);
                g.fillText(String(no++).padStart(3, ' '), x0, y);
                let x = x0 + charW * 5 + depth * charW * 4;
                line.tokens.forEach(([kind, text]) => {
                    g.fillStyle = rgba(CODE.colour[kind], (kind === 'cmt' ? 0.5 : 0.62) * fade);
                    g.fillText(text, x, y);
                    x += charW * text.length;
                });
                if (!line.closer) depth = clamp(depth + line.delta, 0, 3);
            }
        });
        // a cursor and a selected line, as on a real screen
        g.fillStyle = 'rgba(130,170,255,0.07)';
        g.fillRect(672, 34 + 25 * 9 - 18, 600, 24);
        g.fillStyle = 'rgba(214,222,235,0.6)';
        g.fillRect(1020, 34 + 25 * 9 - 16, 2, 20);
        vignette(g, 0.5);
    }

    // ------------------------------------------------------------------
    // Nature
    // ------------------------------------------------------------------

    function frond(g, x, y, ang, len, droop) {
        const ex = x + Math.cos(ang) * len, ey = y + Math.sin(ang) * len * 0.55 + droop * len * 0.6;
        const cx = x + Math.cos(ang) * len * 0.5, cy = y + Math.sin(ang) * len * 0.5 - len * 0.16;
        g.lineWidth = len * 0.02;
        g.beginPath();
        g.moveTo(x, y);
        g.quadraticCurveTo(cx, cy, ex, ey);
        g.stroke();
        g.lineWidth = Math.max(1.2, len * 0.011);
        g.beginPath();
        for (let t = 0.07; t <= 1; t += 0.026) {
            const it = 1 - t;
            const px = it * it * x + 2 * it * t * cx + t * t * ex, py = it * it * y + 2 * it * t * cy + t * t * ey;
            let dx = 2 * it * (cx - x) + 2 * t * (ex - cx), dy = 2 * it * (cy - y) + 2 * t * (ey - cy);
            const dl = Math.hypot(dx, dy) || 1;
            dx /= dl;
            dy /= dl;
            const ll = len * (0.06 + 0.17 * Math.pow(Math.sin(Math.PI * Math.min(1, t * 1.1)), 0.7));
            for (const side of [-1, 1]) {
                let vx = dx * 0.5 - dy * side, vy = dy * 0.5 + dx * side + 0.85;
                const vl = Math.hypot(vx, vy) || 1;
                vx /= vl;
                vy /= vl;
                g.moveTo(px, py);
                g.quadraticCurveTo(px + vx * ll * 0.55, py + vy * ll * 0.35, px + vx * ll, py + vy * ll + ll * 0.15);
            }
        }
        g.stroke();
    }

    function palm(g, rnd, bx, by, tx, ty, size, colour) {
        g.fillStyle = colour;
        g.strokeStyle = colour;
        const mx = (bx + tx) / 2 + (bx < tx ? -1 : 1) * size * 0.25, my = (by + ty) / 2;
        const left = [], right = [];
        for (let k = 0; k <= 24; k++) {
            const t = k / 24, it = 1 - t;
            const px = it * it * bx + 2 * it * t * mx + t * t * tx, py = it * it * by + 2 * it * t * my + t * t * ty;
            let dx = 2 * it * (mx - bx) + 2 * t * (tx - mx), dy = 2 * it * (my - by) + 2 * t * (ty - my);
            const dl = Math.hypot(dx, dy) || 1;
            const wd = size * (0.06 - 0.025 * t);
            left.push([px - dy / dl * wd, py + dx / dl * wd]);
            right.push([px + dy / dl * wd, py - dx / dl * wd]);
        }
        poly(g, left.concat(right.reverse()));
        g.fill();
        for (let k = 0; k < 12; k++) {
            const ang = -Math.PI / 2 + (k / 11 - 0.5) * Math.PI * 1.75 + rand(rnd, -0.1, 0.1);
            frond(g, tx, ty, ang, size * rand(rnd, 0.72, 1.02), 0.3 + Math.abs(Math.cos(ang)) * 0.45);
        }
        for (let k = 0; k < 4; k++) {
            circle(g, tx + rand(rnd, -14, 14) * size / 300, ty + rand(rnd, 6, 18) * size / 300, size * 0.035);
            g.fill();
        }
    }

    /** Limestone karst islands on the horizon (El Nido style). */
    function karsts(g, rnd, x0, x1, base, hgt, colour) {
        g.fillStyle = colour;
        let x = x0;
        while (x < x1) {
            const w = rand(rnd, 50, 150), h = hgt * rand(rnd, 0.45, 1);
            g.beginPath();
            g.moveTo(x - 10, base + 2);
            g.bezierCurveTo(x + w * 0.05, base - h * 0.7, x + w * 0.15, base - h, x + w * 0.45, base - h);
            g.bezierCurveTo(x + w * 0.75, base - h, x + w * 0.85, base - h * 0.75, x + w + 10, base + 2);
            g.closePath();
            g.fill();
            x += w * rand(rnd, 0.55, 0.95);
        }
    }

    function beach(g, o, rnd) {
        const hz = 430, sunX = 770, sunY = 398;
        fill(g, lin(g, 0, 0, 0, hz, [[0, '#272a63'], [0.3, '#5d3f7e'], [0.58, '#c4607a'], [0.8, '#f2955f'], [0.94, '#fbc27a'], [1, '#fde0a6']]));
        glow(g, sunX, sunY, 640, '#ff9a5a', 0.45, 'screen');
        layer(g, 5, (t) => {
            for (let k = 0; k < 16; k++) {
                const y = rand(rnd, 70, 340), rx = rand(rnd, 120, 380), ry = rand(rnd, 6, 18), x = rand(rnd, -100, W + 100);
                const lit = y / 340;
                t.fillStyle = rgba(lit > 0.6 ? '#ffb07a' : '#e88a8f', 0.2 + 0.25 * lit);
                t.beginPath();
                t.ellipse(x, y, rx, ry, 0, 0, TAU);
                t.fill();
                t.fillStyle = rgba('#4a3266', 0.18);
                t.beginPath();
                t.ellipse(x + 20, y - ry * 0.6, rx * 0.8, ry * 0.6, 0, 0, TAU);
                t.fill();
            }
        });
        glow(g, sunX, sunY, 150, '#ffe9b0', 0.9, 'lighter');
        circle(g, sunX, sunY, 40);
        g.fillStyle = '#fff6dc';
        g.fill();
        karsts(g, rnd, -40, 470, hz, 90, '#7d4f78');
        karsts(g, rnd, 980, 1340, hz, 70, '#8a5a7c');
        karsts(g, rnd, 300, 420, hz, 46, '#a5667e');
        // the sea
        g.fillStyle = lin(g, 0, hz, 0, 640, [[0, '#f4ab74'], [0.25, '#c87a7f'], [1, '#433660']]);
        g.fillRect(-60, hz, W + 120, 260);
        g.fillStyle = 'rgba(255,255,255,0.06)';
        for (let k = 0; k < 60; k++) {
            const y = hz + Math.pow(rnd(), 1.5) * 200;
            g.fillRect(rand(rnd, -100, W), y, rand(rnd, 60, 300), 1 + (y - hz) / 90);
        }
        g.save();
        g.globalCompositeOperation = 'lighter';
        for (let k = 0; k < 170; k++) { // the sun's road across the water
            const u = Math.pow(rnd(), 1.3), y = hz + 3 + u * 200;
            const spread = 26 + u * 160, x = sunX + (rnd() + rnd() + rnd() - 1.5) * spread;
            g.fillStyle = rgba('#ffd9a0', 0.5 * (1 - u * 0.7));
            g.fillRect(x - rand(rnd, 10, 50) * (0.5 + u), y, rand(rnd, 20, 100) * (0.5 + u), 1.5 + u * 3);
        }
        g.restore();
        // shore
        g.fillStyle = lin(g, 0, 600, 0, H, [[0, '#7a4f5e'], [0.3, '#4c3443'], [1, '#2a1c27']]);
        g.beginPath();
        g.moveTo(-60, 612);
        for (let x = -60; x <= W + 60; x += 40) g.lineTo(x, 606 + Math.sin(x / 170) * 8);
        g.lineTo(W + 60, H + 60);
        g.lineTo(-60, H + 60);
        g.closePath();
        g.fill();
        g.strokeStyle = 'rgba(255,225,200,0.4)';
        g.lineWidth = 2.5;
        g.beginPath();
        for (let x = -60; x <= W + 60; x += 40) g.lineTo(x, 604 + Math.sin(x / 170) * 8);
        g.stroke();
        layer(g, 3, (t) => {
            palm(t, rnd, 1232, 620, 1150, 330, 170, '#2a1a2d');
            palm(t, rnd, 60, 760, 236, 168, 300, '#1b1220');
            palm(t, rnd, 1290, 780, 1068, 216, 280, '#1b1220');
        });
        vignette(g, 0.25);
    }

    function riceterraces(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, 340, [[0, '#b6c9d1'], [0.6, '#dbe4e2'], [1, '#eef0e6']]));
        glow(g, 930, 120, 560, '#fff6e2', 0.65, 'screen');
        [[196, 74, '#a6b8bc'], [236, 84, '#8ca5a1'], [272, 70, '#728f86'], [304, 58, '#5c7d68']].forEach(([y, amp, c], i) => {
            ridge(g, rnd, y, amp, c, 0.55);
            mist(g, y + 16, 34 + i * 6, 0.42);
        });
        // Terraces are contour lines of the hill: spurs (lines bow towards us) on the
        // left and right, a valley (lines bow away) in the middle, curving more as they near.
        const N = 34, xs = [];
        for (let x = -60; x <= W + 60; x += 10) xs.push(x);
        const bump = (x, c, w) => Math.exp(-((x - c) / w) * ((x - c) / w));
        const shapeAt = (x) => 0.95 * bump(x, 220, 190) + 0.85 * bump(x, 1040, 210) - 0.8 * bump(x, 640, 170) + 0.12 * Math.sin(x / 63);
        const contours = [];
        let y = 300;
        for (let i = 0; i <= N; i++) {
            const k = i / N, amp = 12 + 125 * k, drift = i * 2.5;
            contours.push(xs.map((x) => y + shapeAt(x + drift) * amp));
            y += 7 + 30 * k * k + rnd() * 3;
        }
        g.fillStyle = '#5f9236';
        g.beginPath();
        xs.forEach((x, q) => g.lineTo(x, contours[N][q]));
        g.lineTo(W + 60, H + 60);
        g.lineTo(-60, H + 60);
        g.closePath();
        g.fill();
        const edge = (ys, off) => {
            g.beginPath();
            xs.forEach((x, q) => (q ? g.lineTo(x, ys[q] + off) : g.moveTo(x, ys[q] + off)));
        };
        const greens = ['#7aa843', '#6c9d3b', '#86b34e', '#5f9236', '#8fb955', '#73a540'];
        for (let i = 0; i < N; i++) {
            const top = contours[i], bot = contours[i + 1], k = i / N, haze = (1 - k) * 0.5;
            const wallH = 2 + 11 * k;
            let j = 0;
            while (j < xs.length - 1) { // the band, paddy by paddy
                const jn = Math.min(xs.length - 1, j + Math.max(3, Math.round(rand(rnd, 7, 22) * (0.5 + k))));
                const r = rnd(), kind = r < 0.09 ? 'water' : r < 0.18 ? 'ripe' : 'green';
                const base = kind === 'water' ? '#94aea6' : kind === 'ripe' ? pick(rnd, ['#a8a45c', '#9c9a50']) : pick(rnd, greens);
                g.beginPath();
                for (let q = j; q <= jn; q++) g.lineTo(xs[q], top[q] - 0.5);
                for (let q = jn; q >= j; q--) g.lineTo(xs[q], bot[q] + 0.5);
                g.closePath();
                g.fillStyle = lin(g, 0, top[j], 0, bot[j] + 4, [
                    [0, mix(shade(base, 0.06), '#e3e9e2', haze * 0.8)],
                    [1, mix(shade(base, kind === 'water' ? -0.15 : -0.12), '#e3e9e2', haze * 0.8)],
                ]);
                g.fill();
                if (jn < xs.length - 1) { // the little dike to the next paddy
                    g.strokeStyle = rgba(mix('#b5cc7c', '#e3e9e2', haze), 0.75);
                    g.lineWidth = 0.8 + 1.4 * k;
                    g.beginPath();
                    g.moveTo(xs[jn], top[jn] + wallH);
                    g.lineTo(xs[jn] + rand(rnd, -6, 6) * k, bot[jn]);
                    g.stroke();
                }
                j = jn;
            }
            g.beginPath(); // the terrace wall under the paddies above
            xs.forEach((x, q) => (q ? g.lineTo(x, top[q]) : g.moveTo(x, top[q])));
            for (let q = xs.length - 1; q >= 0; q--) g.lineTo(xs[q], top[q] + wallH);
            g.closePath();
            g.fillStyle = mix('#3e5a2b', '#d2dad0', haze);
            g.fill();
            if (k > 0.4) { // rows of rice
                g.strokeStyle = rgba(mix('#3f6b2a', '#d2dad0', haze), 0.16);
                g.lineWidth = 1;
                for (let r = 1; r < 4; r++) {
                    edge(top, wallH + r * (5 + 9 * k));
                    g.stroke();
                }
            }
            edge(top, 0);
            g.strokeStyle = rgba(mix('#cfe08f', '#eef0e6', haze), 0.95);
            g.lineWidth = 1 + 2 * k;
            g.stroke();
        }
        // trees standing on the upper terraces, mostly on the spurs at the sides
        layer(g, 1.2, (t) => {
            for (let n = 0; n < 34; n++) {
                const i = Math.floor(Math.pow(rnd(), 1.4) * N * 0.55);
                const x = rnd() < 0.5 ? rand(rnd, -40, 360) : rand(rnd, 900, 1320);
                const q = clamp(Math.round((x + 60) / 10), 0, xs.length - 1);
                const yb = contours[i][q], s = 0.45 + (i / N) * 1.4;
                const c = mix(pick(rnd, ['#2f5a2a', '#3a6a30', '#24481f', '#41702f']), '#d2dad0', (1 - i / N) * 0.45);
                t.fillStyle = shade(c, -0.3);
                t.fillRect(x - 1.5 * s, yb - 14 * s, 3 * s, 14 * s);
                for (let b = 0; b < 5; b++) {
                    t.fillStyle = b < 2 ? shade(c, -0.12) : c;
                    circle(t, x + rand(rnd, -9, 9) * s, yb - (16 + rand(rnd, 0, 16)) * s, rand(rnd, 8, 13) * s);
                    t.fill();
                }
            }
        });
        mist(g, 318, 34, 0.5);
        vignette(g, 0.18);
    }

    /** A craggy mountain: a sunlit face on the left of its ridge, the shade on the right. */
    function peak(t, rnd, cx, top, base, half, lit, dark) {
        const pts = [];
        let summit = [cx, base];
        for (let k = 0; k <= 64; k++) {
            const u = k / 64, x = cx - half + u * half * 2, tri = 1 - Math.abs(u * 2 - 1);
            const y = base - (base - top) * Math.pow(tri, 1.3) + ((rnd() - 0.5) * 22 + Math.sin(u * 23) * 7) * tri;
            pts.push([x, y]);
            if (y < summit[1]) summit = [x, y];
        }
        const outline = () => {
            t.beginPath();
            t.moveTo(cx - half, base + 4);
            pts.forEach((p) => t.lineTo(p[0], p[1]));
            t.lineTo(cx + half, base + 4);
            t.closePath();
        };
        outline();
        t.fillStyle = lin(t, 0, top, 0, base, [[0, dark], [1, shade(dark, -0.12)]]);
        t.fill();
        t.save();
        outline();
        t.clip();
        const ridgeLine = [summit];
        for (let k = 1; k <= 12; k++) ridgeLine.push([summit[0] + k * half * 0.035 + (rnd() - 0.5) * 18, summit[1] + (base - summit[1]) * k / 12]);
        t.beginPath();
        t.moveTo(cx - half - 40, base + 10);
        t.lineTo(cx - half - 40, top - 40);
        ridgeLine.forEach((p) => t.lineTo(p[0], p[1]));
        t.closePath();
        t.fillStyle = lin(t, cx - half, top, summit[0], base, [[0, shade(lit, -0.05)], [0.7, lit], [1, shade(lit, 0.08)]]);
        t.fill();
        t.strokeStyle = rgba(shade(dark, -0.2), 0.35); // gullies down the sunlit face
        t.lineWidth = 2;
        for (let k = 0; k < 7; k++) {
            const sx = summit[0] - rand(rnd, 10, half * 0.6), sy = summit[1] + rand(rnd, 20, 80);
            t.beginPath();
            t.moveTo(sx, sy);
            t.lineTo(sx - rand(rnd, 20, 60), sy + rand(rnd, 60, 160));
            t.stroke();
        }
        t.restore();
    }

    function lakeScene(t) {
        const rnd = seeded(4242);
        const hz = 452;
        t.fillStyle = lin(t, 0, 0, 0, hz, [[0, '#5f8fc4'], [0.6, '#a9c6df'], [1, '#dde8ee']]);
        t.fillRect(-60, -60, W + 120, hz + 60);
        glow(t, 260, 110, 520, '#fff8e8', 0.55, 'screen');
        for (let k = 0; k < 9; k++) {
            t.fillStyle = 'rgba(255,255,255,0.35)';
            t.beginPath();
            t.ellipse(rand(rnd, -60, W + 60), rand(rnd, 50, 190), rand(rnd, 90, 220), rand(rnd, 14, 30), 0, 0, TAU);
            t.fill();
        }
        ridge(t, rnd, 300, 150, '#9fb1c6', 0.5);
        mist(t, 330, 40, 0.3);
        peak(t, rnd, 980, 236, hz, 250, '#a4b3c4', '#7a8a9e');
        peak(t, rnd, 650, 150, hz, 310, '#97a8bb', '#56677b');
        mist(t, 400, 40, 0.25);
        ridge(t, rnd, 372, 90, '#5c7470', 0.5);
        ridge(t, rnd, 410, 50, '#3f5a50', 0.55);
        for (let x = -60; x < W + 60; x += rand(rnd, 4, 9)) { // the pine line along the shore
            const h = rand(rnd, 22, 58) * (1 + 0.6 * Math.abs(Math.sin(x / 240)));
            t.fillStyle = pick(rnd, ['#1d3528', '#22402f', '#18301f', '#2a4a36']);
            poly(t, [[x, hz - h], [x - h * 0.2, hz + 2], [x + h * 0.2, hz + 2]]);
            t.fill();
        }
    }

    function mountainlake(g, o, rnd) {
        const hz = 452;
        lakeScene(g);
        g.save();
        g.beginPath();
        g.rect(-60, hz, W + 120, H);
        g.clip();
        layer(g, 3, (t) => {
            t.translate(0, hz * 2);
            t.scale(1, -1);
            lakeScene(t);
        });
        g.fillStyle = lin(g, 0, hz, 0, H, [[0, 'rgba(30,60,80,0.25)'], [1, 'rgba(15,35,50,0.65)']]);
        g.fillRect(-60, hz, W + 120, H);
        g.fillStyle = 'rgba(255,255,255,0.14)';
        for (let k = 0; k < 90; k++) {
            const y = hz + Math.pow(rnd(), 1.4) * (H - hz);
            g.fillRect(rand(rnd, -100, W), y, rand(rnd, 30, 220), 0.8 + (y - hz) / 140);
        }
        g.restore();
        g.fillStyle = 'rgba(230,240,245,0.5)';
        g.fillRect(-60, hz, W + 120, 1.5);
        layer(g, 5, (t) => {
            t.fillStyle = '#1e2a22';
            [[-40, 700, 220, 90], [130, 730, 160, 70], [1180, 710, 200, 100]].forEach(([x, yy, rx, ry]) => {
                t.beginPath();
                t.ellipse(x, yy, rx, ry, 0, 0, TAU);
                t.fill();
            });
        });
        vignette(g, 0.22);
    }

    function forest(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#2c4f30'], [0.5, '#1e3a24'], [1, '#101f14']]));
        glow(g, 1010, 60, 900, '#d9ec9e', 0.5, 'screen');
        layer(g, 9, (t) => {
            for (let k = 0; k < 110; k++) {
                t.fillStyle = rgba(pick(rnd, ['#4c7a3d', '#6f9a4f', '#3b6532', '#88ad5c']), rand(rnd, 0.3, 0.7));
                circle(t, rand(rnd, -60, W + 60), rand(rnd, -40, 380), rand(rnd, 30, 90));
                t.fill();
            }
            for (let k = 0; k < 18; k++) {
                const x = rand(rnd, -40, W + 40), w = rand(rnd, 10, 26);
                t.fillStyle = rgba('#5f7d5a', 0.55);
                t.fillRect(x, -60, w, H + 120);
            }
        });
        layer(g, 4, (t) => {
            for (let k = 0; k < 9; k++) {
                const x = rand(rnd, 0, W), w = rand(rnd, 28, 60), lean = rand(rnd, -30, 30);
                t.fillStyle = lin(t, x, 0, x + w, 0, [[0, '#1a2419'], [0.65, '#2c3a28'], [1, '#55684a']]);
                poly(t, [[x + lean, -60], [x + w + lean, -60], [x + w * 1.08, H + 60], [x - w * 0.08, H + 60]]);
                t.fill();
            }
        });
        g.save();
        g.globalCompositeOperation = 'screen';
        for (let k = 0; k < 6; k++) {
            const x = rand(rnd, 500, 1300), w = rand(rnd, 50, 140);
            g.fillStyle = lin(g, x, 0, x - 500, H, [[0, 'rgba(240,250,200,0.16)'], [1, 'rgba(240,250,200,0)']]);
            poly(g, [[x, -60], [x + w, -60], [x - 520 + w * 1.6, H + 60], [x - 560, H + 60]]);
            g.fill();
        }
        g.restore();
        g.save();
        g.globalCompositeOperation = 'lighter';
        for (let k = 0; k < 70; k++) {
            const x = Math.pow(rnd(), 0.7) * W, yy = Math.pow(rnd(), 1.6) * H * 0.85;
            bokeh(g, x, yy, rand(rnd, 8, 46), pick(rnd, ['#fff6c8', '#e9f5a8', '#c9e88a', '#ffe08a']), rand(rnd, 0.08, 0.32));
        }
        g.restore();
        layer(g, 12, (t) => {
            t.fillStyle = '#0c140d';
            t.fillRect(-60, -60, 150, H + 120);
            t.fillRect(1190, -60, 160, H + 120);
            t.fillStyle = lin(t, 0, 600, 0, H, [[0, 'rgba(20,35,20,0)'], [1, 'rgba(10,20,10,0.9)']]);
            t.fillRect(-60, 560, W + 120, 220);
        });
        vignette(g, 0.3);
    }

    // ------------------------------------------------------------------
    // Festive
    // ------------------------------------------------------------------

    function starPath(g, x, y, R, r, rot) {
        g.beginPath();
        for (let k = 0; k < 10; k++) {
            const a = rot - Math.PI / 2 + k * Math.PI / 5, rr = k % 2 ? r : R;
            const px = x + Math.cos(a) * rr, py = y + Math.sin(a) * rr;
            if (k) g.lineTo(px, py);
            else g.moveTo(px, py);
        }
        g.closePath();
    }

    function parolTail(g, x, y, len, wd, sway, c) {
        const cx = x - sway * 0.6, cy = y + len * 0.5, ex = x + sway, ey = y + len;
        const left = [], right = [];
        for (let k = 0; k <= 20; k++) {
            const t = k / 20, it = 1 - t;
            const px = it * it * x + 2 * it * t * cx + t * t * ex, py = it * it * y + 2 * it * t * cy + t * t * ey;
            let dx = 2 * it * (cx - x) + 2 * t * (ex - cx), dy = 2 * it * (cy - y) + 2 * t * (ey - cy);
            const dl = Math.hypot(dx, dy) || 1, w = wd * (1 - 0.55 * t) / 2;
            left.push([px - dy / dl * w, py + dx / dl * w]);
            right.push([px + dy / dl * w, py - dx / dl * w]);
        }
        poly(g, left.concat(right.reverse()));
        g.fillStyle = lin(g, x, y, ex, ey, [[0, rgba(c, 0.95)], [1, rgba(c, 0.35)]]);
        g.fill();
        g.strokeStyle = rgba(c, 0.5);
        g.lineWidth = Math.max(1, wd * 0.08);
        g.beginPath();
        for (let k = -2; k <= 2; k++) {
            g.moveTo(ex + k * wd * 0.1, ey);
            g.lineTo(ex + k * wd * 0.16 + sway * 0.1, ey + wd * 0.9);
        }
        g.stroke();
    }

    /** A parol: the Filipino Christmas star lantern, lit from inside, with its tails. */
    function parol(g, x, y, R, c1, c2, rot) {
        glow(g, x, y, R * 3, c1, 0.35, 'lighter');
        glow(g, x, y, R * 1.3, '#fff1c9', 0.3, 'lighter');
        const tips = [54, 126].map((d) => (d * Math.PI / 180) + rot);
        tips.forEach((a, i) => parolTail(g, x + Math.cos(a) * R * 0.95, y + Math.sin(a) * R * 0.95, R * 1.9, R * 0.16, (i ? -1 : 1) * R * 0.18, i ? c2 : c1));
        parolTail(g, x + Math.cos(Math.PI / 2 + rot) * R * 0.42, y + Math.sin(Math.PI / 2 + rot) * R * 0.42, R * 1.4, R * 0.12, R * 0.05, '#fff3c4');
        g.strokeStyle = 'rgba(255,220,150,0.85)';
        g.lineWidth = R * 0.05;
        circle(g, x, y, R * 1.08);
        g.stroke();
        for (let k = 0; k < 20; k++) {
            const a = k / 20 * TAU;
            g.fillStyle = k % 2 ? '#fff3c4' : rgba(c1, 1);
            circle(g, x + Math.cos(a) * R * 1.08, y + Math.sin(a) * R * 1.08, R * 0.04);
            g.fill();
        }
        starPath(g, x, y, R, R * 0.44, rot);
        g.fillStyle = rad(g, x, y, 0, R, [[0, '#fffdf2'], [0.25, '#fff0b8'], [0.62, c1], [1, shade(c1, -0.3)]]);
        g.fill();
        g.strokeStyle = rgba(shade(c1, -0.4), 0.8);
        g.lineWidth = R * 0.035;
        g.stroke();
        starPath(g, x, y, R * 0.56, R * 0.25, rot);
        g.fillStyle = rad(g, x, y, 0, R * 0.56, [[0, '#fffbe6'], [0.45, shade(c2, 0.45)], [1, c2]]);
        g.fill();
        g.strokeStyle = 'rgba(255,240,200,0.55)';
        g.lineWidth = R * 0.02;
        g.beginPath();
        for (let k = 0; k < 5; k++) {
            const a = rot - Math.PI / 2 + k * TAU / 5;
            g.moveTo(x, y);
            g.lineTo(x + Math.cos(a) * R, y + Math.sin(a) * R);
        }
        g.stroke();
        circle(g, x, y, R * 0.1);
        g.fillStyle = '#fffdf5';
        g.fill();
    }

    function christmas(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#040a26'], [0.55, '#0b1c50'], [1, '#172d66']]));
        for (let k = 0; k < 90; k++) {
            g.fillStyle = 'rgba(255,255,255,' + rand(rnd, 0.15, 0.5).toFixed(2) + ')';
            g.fillRect(rand(rnd, 0, W), Math.pow(rnd(), 1.5) * 380, 1.6, 1.6);
        }
        layer(g, 3, (t) => { // rooftops with warm windows
            t.fillStyle = '#050a1d';
            let x = -60;
            while (x < W + 60) {
                const w = rand(rnd, 120, 220), top = rand(rnd, 560, 620);
                poly(t, [[x, H + 60], [x, top + 40], [x + w / 2, top], [x + w, top + 40], [x + w, H + 60]]);
                t.fill();
                for (let k = 0; k < 2; k++) {
                    if (rnd() < 0.7) {
                        const wx = x + w * (0.25 + k * 0.35), wy = top + 70;
                        glow(t, wx + 14, wy + 12, 60, '#ffb347', 0.25, 'lighter');
                        t.fillStyle = '#ffc56b';
                        t.fillRect(wx, wy, 28, 24);
                        t.fillStyle = '#050a1d';
                    }
                }
                x += w - 10;
            }
        });
        g.save();
        g.globalCompositeOperation = 'lighter';
        for (let k = 0; k < 60; k++) {
            bokeh(g, rand(rnd, -40, W + 40), rand(rnd, 0, 640), rand(rnd, 8, 40), pick(rnd, ['#ffcf70', '#ff8a3d', '#fff2c0', '#ffd98a', '#ff5a5a', '#7dff9a']), rand(rnd, 0.06, 0.26));
        }
        g.restore();
        layer(g, 1.5, (t) => { // a string of lights across
            t.strokeStyle = 'rgba(20,20,30,0.9)';
            t.lineWidth = 2;
            const sy = (x) => 470 + 70 * Math.sin(Math.PI * (x + 60) / (W + 120)) - 40 * Math.sin(Math.PI * 2 * (x + 60) / (W + 120));
            t.beginPath();
            for (let x = -60; x <= W + 60; x += 20) t.lineTo(x, sy(x));
            t.stroke();
            t.save();
            t.globalCompositeOperation = 'lighter';
            for (let x = -40, k = 0; x <= W + 40; x += 34, k++) {
                const c = ['#ffd27a', '#ff5a5a', '#7dff9a', '#7ab8ff'][k % 4];
                glow(t, x, sy(x) + 8, 26, c, 0.6);
                circle(t, x, sy(x) + 8, 4);
                t.fillStyle = shade(c, 0.6);
                t.fill();
            }
            t.restore();
        });
        layer(g, 4, (t) => {
            parol(t, 560, 70, 30, '#ffb52e', '#e23b3b', 0.1);
            parol(t, 1230, 420, 34, '#ff5a5a', '#ffd35a', -0.1);
            parol(t, 40, 470, 30, '#5ad1ff', '#ffd35a', 0.12);
        });
        layer(g, 1.5, (t) => {
            parol(t, 214, 210, 112, '#ffb52e', '#d7263d', -0.08);
            parol(t, 1072, 196, 102, '#e8323f', '#ffd35a', 0.07);
            parol(t, 848, 86, 50, '#33c4ff', '#fff2b0', 0.12);
            parol(t, 430, 104, 46, '#3ccf7a', '#ffd35a', -0.15);
        });
        vignette(g, 0.3);
    }

    function fiesta(g, o, rnd) {
        fill(g, lin(g, 0, 0, 0, H, [[0, '#f08f4a'], [0.4, '#f8b56c'], [0.75, '#fcd79a'], [1, '#fde9c2']]));
        glow(g, 1040, 110, 620, '#fff3c8', 0.65, 'screen');
        layer(g, 3, (t) => { // the town and its church far behind, hazy in the warm air
            const far = '#d79a72', mid = '#c4876a', near = '#ad735c';
            palm(t, rnd, 160, 640, 200, 430, 130, far);
            palm(t, rnd, 1210, 640, 1180, 450, 120, far);
            const cx = 950; // the church: bell tower, facade, pediment
            t.fillStyle = '#cd916f';
            t.fillRect(cx - 190, 330, 74, 400);
            t.fillRect(cx - 198, 330, 90, 14);
            t.beginPath();
            t.arc(cx - 153, 330, 37, Math.PI, 0);
            t.fill();
            t.fillRect(cx - 155, 266, 4, 28);
            t.fillRect(cx - 163, 274, 20, 4);
            t.fillRect(cx - 120, 440, 240, 300);
            poly(t, [[cx - 130, 442], [cx, 372], [cx + 130, 442]]);
            t.fill();
            t.fillStyle = 'rgba(255,232,196,0.55)';
            circle(t, cx, 418, 13);
            t.fill();
            t.fillRect(cx - 18, 600, 36, 80);
            t.fillRect(cx - 160, 360, 14, 26);
            const houses = (y0, colour, s) => {
                let x = -60;
                while (x < W + 60) {
                    const w = rand(rnd, 60, 140) * s, top = y0 - rand(rnd, 30, 90) * s;
                    t.fillStyle = colour;
                    t.fillRect(x, top, w, H - top + 60);
                    if (rnd() < 0.6) poly(t, [[x - 6 * s, top + 1], [x + w / 2, top - rand(rnd, 16, 32) * s], [x + w + 6 * s, top + 1]]);
                    else poly(t, [[x - 5 * s, top + 1], [x + w * 0.22, top - 15 * s], [x + w * 0.78, top - 15 * s], [x + w + 5 * s, top + 1]]);
                    t.fill();
                    t.fillStyle = 'rgba(255,226,186,0.35)';
                    for (let wx = x + 10 * s; wx < x + w - 18 * s; wx += 26 * s) t.fillRect(wx, top + 14 * s, 12 * s, 16 * s);
                    x += w + rand(rnd, -6, 26) * s;
                }
            };
            houses(600, mid, 0.85);
            houses(680, near, 1.1);
        });
        const palette = ['#e63946', '#f4a261', '#ffd166', '#06d6a0', '#118ab2', '#8338ec', '#ff70a6', o.primary, o.accent];
        const strings = [
            { a: [-60, 92], b: [W + 60, 150], sag: 70, s: 0.55, blur: 1 },
            { a: [-60, 230], b: [W + 60, 120], sag: 110, s: 0.7, blur: 1 },
            { a: [-60, 330], b: [W + 60, 360], sag: 80, s: 0.8, blur: 1.5 },
            { a: [-80, -20], b: [W + 80, 30], sag: 150, s: 1.3, blur: 4 },
        ];
        strings.forEach((st) => {
            layer(g, st.blur, (t) => {
                const at = (u) => [st.a[0] + (st.b[0] - st.a[0]) * u, st.a[1] + (st.b[1] - st.a[1]) * u + st.sag * 4 * u * (1 - u)];
                t.strokeStyle = 'rgba(70,50,40,0.75)';
                t.lineWidth = 1.5 * st.s;
                t.beginPath();
                for (let u = 0; u <= 1.0001; u += 0.02) {
                    const p = at(u);
                    t.lineTo(p[0], p[1]);
                }
                t.stroke();
                const step = 46 * st.s / (W + 160);
                const triangles = rnd() < 0.5;
                for (let u = 0.004; u < 1; u += step) {
                    const p = at(u), q = at(u + 0.001);
                    const ang = Math.atan2(q[1] - p[1], q[0] - p[0]) + rand(rnd, -0.14, 0.14);
                    const c = pick(rnd, palette), fw = 34 * st.s, fh = 44 * st.s;
                    t.save();
                    t.translate(p[0], p[1]);
                    t.rotate(ang);
                    if (triangles) poly(t, [[-fw / 2, 0], [fw / 2, 0], [0, fh]]);
                    else poly(t, [[-fw / 2, 0], [fw / 2, 0], [fw / 2, fh], [fw / 4, fh * 0.82], [0, fh], [-fw / 4, fh * 0.82], [-fw / 2, fh]]);
                    t.fillStyle = lin(t, 0, 0, 0, fh, [[0, shade(c, 0.12)], [1, shade(c, -0.12)]]);
                    t.globalAlpha = 0.92;
                    t.fill();
                    t.restore();
                }
            });
        });
        vignette(g, 0.15);
    }

    // ------------------------------------------------------------------
    // Brand
    // ------------------------------------------------------------------

    const logoIds = new WeakMap();
    let nextLogoId = 1;
    const tintCache = new WeakMap();

    function logoSize(l) {
        return [l.naturalWidth || l.videoWidth || l.width || 0, l.naturalHeight || l.videoHeight || l.height || 0];
    }

    /**
     * The logo as one flat colour (when its background is transparent), null when it
     * is opaque (drawn as it is), or false when it can't be used: a cross-origin image
     * without CORS would taint the canvas and break the recording, so it is left out.
     */
    function tintedLogo(logo, colour) {
        let byColour = tintCache.get(logo);
        if (!byColour) tintCache.set(logo, (byColour = {}));
        if (colour in byColour) return byColour[colour];
        const [lw, lh] = logoSize(logo);
        const h = 160, w = Math.max(1, Math.round(lw / lh * h));
        const c = makeCanvas(w, h), x = c.getContext('2d');
        let out = null;
        try {
            x.drawImage(logo, 0, 0, w, h);
            const d = x.getImageData(0, 0, w, h).data;
            const corner = (px, py) => d[(py * w + px) * 4 + 3];
            const edges = [corner(0, 0), corner(w - 1, 0), corner(0, h - 1), corner(w - 1, h - 1), corner(w >> 1, 0), corner(w >> 1, h - 1)];
            if (edges.reduce((a, b) => a + b, 0) / edges.length < 128) {
                x.globalCompositeOperation = 'source-in';
                x.fillStyle = colour;
                x.fillRect(0, 0, w, h);
                out = c;
            }
        } catch (e) {
            out = false;
        }
        byColour[colour] = out;
        return out;
    }

    function drawLogo(g, logo, cx, cy, maxW, maxH, ink, alpha, dark) {
        const [lw, lh] = logoSize(logo);
        if (!lw || !lh) return;
        const k = Math.min(maxW / lw, maxH / lh), w = lw * k, h = lh * k;
        const flat = tintedLogo(logo, ink);
        if (flat === false) return;
        g.save();
        if (flat) {
            g.globalAlpha = alpha;
            g.drawImage(flat, cx - w / 2, cy - h / 2, w, h);
        } else {
            g.globalAlpha = dark ? 0.45 : 0.55;
            g.globalCompositeOperation = 'multiply';
            g.drawImage(logo, cx - w / 2, cy - h / 2, w, h);
        }
        g.restore();
    }

    function brandwall(g, o, rnd) {
        const p = o.primary, dark = lum(p) < 0.4;
        fill(g, lin(g, 0, 0, 0, H, [[0, shade(p, dark ? 0.08 : 0.04)], [0.55, p], [1, shade(p, -0.14)]]));
        const ink = dark ? '#ffffff' : '#000000', alpha = dark ? 0.2 : 0.13;
        const tw = 300, th = 124;
        g.font = '700 26px ' + SANS;
        const name = o.name;
        const logo = o.logo && tintedLogo(o.logo, ink) !== false ? o.logo : null;
        let size = 26;
        if (name) {
            const wd = g.measureText(name).width;
            if (wd > tw - 50) size = Math.max(13, Math.floor(26 * (tw - 50) / wd));
        }
        for (let r = -1, row = 0; r * th < H + th; r++, row++) {
            for (let c = -1; c * tw < W + tw; c++) {
                const cx = c * tw + (row % 2 ? tw / 2 : 0) + tw / 2, cy = r * th + th / 2 + 20;
                const showLogo = logo && (!name || (c + row) % 2 === 0);
                if (showLogo) drawLogo(g, logo, cx, cy, tw * 0.5, th * 0.48, ink, alpha * 1.3, dark);
                else if (name) {
                    g.font = '700 ' + size + 'px ' + SANS;
                    g.textAlign = 'center';
                    g.textBaseline = 'middle';
                    g.fillStyle = rgba(ink, alpha);
                    g.fillText(name, cx, cy);
                } else {
                    g.strokeStyle = rgba(ink, alpha);
                    g.lineWidth = 3;
                    starPath(g, cx, cy, 16, 7, 0);
                    g.stroke();
                }
            }
        }
        // a soft spotlight on the wall, falling off to the edges
        g.save();
        g.globalCompositeOperation = 'screen';
        g.fillStyle = rad(g, W / 2, H * 0.38, 40, 760, [[0, 'rgba(255,255,255,0.16)'], [1, 'rgba(255,255,255,0)']]);
        g.fillRect(-60, -60, W + 120, H + 120);
        g.restore();
        vignette(g, 0.35);
    }

    /**
     * A colour between two brand colours that goes round the colour wheel (blue → violet
     * → pink → amber) instead of straight through the muddy grey in the middle.
     */
    function midColour(p, a) {
        const [h1, s1, l1] = toHsl(p), [h2, s2, l2] = toHsl(a);
        if (s1 < 0.15 || s2 < 0.15) return mix(p, a, 0.5);
        const fwd = (h2 - h1 + 1) % 1;
        const m1 = (h1 + fwd / 2) % 1, m2 = (h1 - (1 - fwd) / 2 + 1) % 1;
        const nice = (h) => (h > 0.72 && h < 0.99) || (h > 0.42 && h < 0.56);
        const short = fwd <= 0.5 ? m1 : m2;
        let h = short;
        if (Math.min(fwd, 1 - fwd) > 0.25) h = nice(m1) && !nice(m2) ? m1 : nice(m2) && !nice(m1) ? m2 : short;
        return fromHsl(h, Math.max(0.55, (s1 + s2) / 2), clamp((l1 + l2) / 2, 0.42, 0.58));
    }

    function brandgradient(g, o, rnd) {
        const p = o.primary, a = o.accent, m = midColour(p, a);
        fill(g, shade(p, -0.45));
        const blobs = [
            [150, 140, 700, p, 0.95],
            [300, 720, 600, shade(p, -0.2), 0.9],
            [1010, 560, 640, m, 0.85],
            [1210, 60, 520, a, 0.85],
            [680, 300, 420, shade(p, 0.25), 0.35],
        ];
        blobs.forEach(([x, y, r, c, al]) => {
            g.fillStyle = rad(g, x, y, 0, r, [[0, rgba(c, al)], [0.5, rgba(c, al * 0.55)], [1, rgba(c, 0)]]);
            g.fillRect(-60, -60, W + 120, H + 120);
        });
        g.fillStyle = 'rgba(255,255,255,0.07)';
        circle(g, 1010, 250, 250);
        g.fill();
        g.save();
        g.translate(260, 430);
        g.rotate(0.5);
        g.fillStyle = 'rgba(255,255,255,0.05)';
        roundRect(g, -180, -180, 360, 360, 70);
        g.fill();
        g.restore();
        g.fillStyle = lin(g, 0, 0, W, H, [[0.3, 'rgba(255,255,255,0)'], [0.45, 'rgba(255,255,255,0.08)'], [0.6, 'rgba(255,255,255,0)']]);
        g.fillRect(-60, -60, W + 120, H + 120);
        vignette(g, 0.25);
    }

    // ------------------------------------------------------------------
    // Simple
    // ------------------------------------------------------------------

    function softgradient(g) {
        fill(g, '#e6e2dc');
        [[160, 80, 760, '#f7f4ef', 0.95], [1180, 640, 760, '#cdc6bd', 0.9], [1120, 120, 520, '#dfe3e6', 0.7], [300, 680, 520, '#ddd6cd', 0.7]].forEach(([x, y, r, c, a]) => {
            g.fillStyle = rad(g, x, y, 0, r, [[0, rgba(c, a)], [1, rgba(c, 0)]]);
            g.fillRect(-60, -60, W + 120, H + 120);
        });
        vignette(g, 0.1);
    }

    function darkstudio(g) {
        fill(g, '#141518');
        g.save();
        g.translate(W / 2, H * 0.42);
        g.scale(1.5, 1);
        g.fillStyle = rad(g, 0, 0, 0, 560, [[0, '#5a5d63'], [0.35, '#3d3f44'], [0.75, '#242529'], [1, '#141518']]);
        g.fillRect(-W, -H, W * 2, H * 2);
        g.restore();
        g.fillStyle = lin(g, 0, 560, 0, H, [[0, 'rgba(0,0,0,0)'], [0.5, 'rgba(255,255,255,0.03)'], [1, 'rgba(0,0,0,0.35)']]);
        g.fillRect(-60, 560, W + 120, 220);
        vignette(g, 0.5);
    }

    function whiteminimal(g) {
        fill(g, lin(g, 0, 0, W, H, [[0, '#fbfbfa'], [0.6, '#f3f3f1'], [1, '#e7e6e2']]));
        g.save();
        g.globalCompositeOperation = 'screen';
        [[860, 80], [1060, 80]].forEach(([x, y]) => { // window light falling on the wall
            g.fillStyle = 'rgba(255,253,245,0.55)';
            poly(g, [[x, y], [x + 150, y], [x + 230, y + 360], [x + 80, y + 360]]);
            g.fill();
        });
        g.restore();
        g.fillStyle = lin(g, 0, 640, 0, H, [[0, '#e9e8e4'], [1, '#dddbd6']]);
        g.fillRect(-60, 640, W + 120, 120);
        g.fillStyle = 'rgba(0,0,0,0.05)';
        g.fillRect(-60, 638, W + 120, 3);
        vignette(g, 0.08);
    }

    // ------------------------------------------------------------------
    // The catalogue
    // ------------------------------------------------------------------

    // blur: the final soft focus (design px at 1280 wide); post: drawn after it, kept nearly crisp
    const SCENES = {
        office: { label: 'Modern office', group: 'office', blur: 5, fn: office },
        homeoffice: { label: 'Home office', group: 'office', blur: 5, fn: homeoffice },
        bookshelf: { label: 'Bookshelf', group: 'office', blur: 3, fn: bookshelf },
        meetingroom: { label: 'Meeting room', group: 'office', blur: 4, fn: meetingroom },
        podcast: { label: 'Podcast studio', group: 'studio', blur: 4, fn: podcast, post: podcastSign, postBlur: 1.2 },
        neon: { label: 'Neon tech', group: 'studio', blur: 3, fn: neon },
        codewall: { label: 'Code wall', group: 'studio', blur: 1.6, fn: codewall },
        beach: { label: 'Sunset beach', group: 'nature', blur: 3.5, fn: beach },
        riceterraces: { label: 'Rice terraces', group: 'nature', blur: 3, fn: riceterraces },
        mountainlake: { label: 'Mountain lake', group: 'nature', blur: 3.5, fn: mountainlake },
        forest: { label: 'Forest bokeh', group: 'nature', blur: 5, fn: forest },
        christmas: { label: 'Christmas parols', group: 'festive', blur: 3, fn: christmas },
        fiesta: { label: 'Fiesta', group: 'festive', blur: 2.5, fn: fiesta },
        brandwall: { label: 'Brand wall', group: 'brand', blur: 1.1, fn: brandwall },
        brandgradient: { label: 'Brand gradient', group: 'brand', blur: 24, fn: brandgradient },
        softgradient: { label: 'Soft gradient', group: 'simple', blur: 24, fn: softgradient },
        darkstudio: { label: 'Dark studio', group: 'simple', blur: 10, fn: darkstudio },
        whiteminimal: { label: 'White minimal', group: 'simple', blur: 16, fn: whiteminimal },
        // flat key colours: a cut-out person on pure green or blue, so a video editor can key them out later (no blur, no grain)
        greenscreen: { label: 'Green screen', group: 'simple', blur: 0, flat: true, fn: (g) => flatFill(g, '#00b140') },
        bluescreen: { label: 'Blue screen', group: 'simple', blur: 0, flat: true, fn: (g) => flatFill(g, '#0047bb') },
    };
    function flatFill(g, colour) {
        g.fillStyle = colour;
        g.fillRect(-80, -80, W + 160, H + 160);
    }

    function options(o) {
        o = o || {};
        const accent = normHex(o.accent);
        let logo = o.logo || null;
        if (logo) {
            const [lw, lh] = logoSize(logo);
            if (!lw || !lh || logo.complete === false) logo = null;
        }
        return {
            primary: normHex(o.primary) || DEFAULTS.primary,
            accent: accent || DEFAULTS.accent,
            accentGiven: !!accent,
            name: String(o.name || '').replace(/\s+/g, ' ').trim().slice(0, 48),
            logo,
        };
    }

    /** Sets up the 1280×720 design stage covering w×h (centred, cropped) and runs fn on it. */
    function onStage(g, w, h, fn) {
        const s = Math.max(w / W, h / H);
        g.save();
        g.beginPath();
        g.rect(0, 0, w, h);
        g.clip();
        g.translate((w - W * s) / 2, (h - H * s) / 2);
        g.scale(s, s);
        fn(g);
        g.restore();
        return s;
    }

    Meet.BACKGROUNDS = {};
    Object.keys(SCENES).forEach((key) => {
        const sc = SCENES[key];
        Meet.BACKGROUNDS[key] = {
            label: sc.label,
            group: sc.group,
            /** The scene, sharp (no depth-of-field pass), on g at w×h. */
            draw(g, w, h, o) {
                const opt = options(o);
                onStage(g, w, h, (st) => {
                    sc.fn(st, opt, seeded(hashKey(key)));
                    if (sc.post) sc.post(st, opt, seeded(hashKey(key + ':post')));
                });
            },
        };
    });

    function render(key, w, h, o) {
        const sc = SCENES[key], opt = options(o);
        w = Math.max(16, Math.round(w) || W);
        h = Math.max(9, Math.round(h) || H);
        const base = makeCanvas(w, h);
        const s = onStage(base.getContext('2d'), w, h, (st) => sc.fn(st, opt, seeded(hashKey(key))));
        const out = sc.blur * s >= 0.4 ? softFocus(base, sc.blur * s) : base;
        if (sc.post) {
            onStage(out.getContext('2d'), w, h, (st) => layer(st, sc.postBlur || 0, (t) => sc.post(t, opt, seeded(hashKey(key + ':post')))));
        }
        if (!sc.flat) addGrain(out, 0.06);
        return out;
    }

    function cacheKey(key, w, h, o) {
        const opt = options(o);
        let logo = '';
        if (opt.logo) {
            if (!logoIds.has(opt.logo)) logoIds.set(opt.logo, nextLogoId++);
            const src = String(opt.logo.currentSrc || opt.logo.src || '');
            logo = logoIds.get(opt.logo) + ':' + logoSize(opt.logo).join('x') + ':' + src.length + src.slice(-32);
        }
        return [key, Math.round(w), Math.round(h), opt.primary, opt.accent, opt.accentGiven ? 1 : 0, opt.name, logo].join('|');
    }

    const known = (key) => typeof key === 'string' && Object.prototype.hasOwnProperty.call(SCENES, key);
    const paintCache = new Map(), thumbCache = new Map();
    function remember(map, id, value, max) {
        map.set(id, value);
        while (map.size > max) map.delete(map.keys().next().value);
        return value;
    }

    /** The finished background at w×h as a canvas (shared: draw from it, don't draw on it). */
    Meet.paintBackground = function (key, w, h, o) {
        if (!known(key)) return null;
        const id = cacheKey(key, w, h, o);
        if (paintCache.has(id)) {
            const hit = paintCache.get(id);
            paintCache.delete(id);
            paintCache.set(id, hit);
            return hit;
        }
        return remember(paintCache, id, render(key, w, h, o), 8);
    };

    /** A picker tile (default 160×90): painted at twice the size and scaled down. */
    Meet.paintBackgroundThumb = function (key, w, h, o) {
        if (!known(key)) return null;
        w = Math.round(w) || 160;
        h = Math.round(h) || 90;
        const id = cacheKey(key, w, h, o);
        if (thumbCache.has(id)) return thumbCache.get(id);
        const big = render(key, w * 2, h * 2, o);
        const tile = makeCanvas(w, h), t = tile.getContext('2d');
        t.imageSmoothingQuality = 'high';
        t.drawImage(big, 0, 0, w, h);
        return remember(thumbCache, id, tile, 64);
    };

    // ---- painted in a worker ----

    /** The worker's side: it loaded this file, so it paints with the same code. */
    if (typeof document === 'undefined' && typeof self !== 'undefined' && self.MEET_PAINTER) {
        const logos = new Map(); // logo id → ImageBitmap, sent once
        self.onmessage = async (e) => {
            const d = e.data;
            try {
                if (d.logo) logos.set(d.logoId, d.logo);
                const o = Object.assign({}, d.o, { logo: d.logoId ? logos.get(d.logoId) || null : null });
                const c = d.thumb ? Meet.paintBackgroundThumb(d.key, d.w, d.h, o) : Meet.paintBackground(d.key, d.w, d.h, o);
                const bm = c ? await createImageBitmap(c) : null;
                self.postMessage({ id: d.id, bm }, bm ? [bm] : []);
            } catch (err) {
                self.postMessage({ id: d.id, bm: null, error: String((err && err.message) || err) });
            }
        };
        return;
    }

    let painter = null, painterDead = false, painted = 0;
    const waiting = new Map(), asyncCache = new Map(), asyncThumbs = new Map(), sentLogos = new Map(); // sentLogos: logo element → id
    function startPainter() {
        if (painter || painterDead) return painter;
        try {
            if (!SELF_URL || typeof Worker !== 'function' || typeof OffscreenCanvas !== 'function') throw new Error('no worker');
            const src = 'self.window = self; self.MEET_PAINTER = 1; importScripts(' + JSON.stringify(SELF_URL) + ');';
            painter = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            painter.onmessage = (e) => {
                const res = waiting.get(e.data.id);
                waiting.delete(e.data.id);
                if (res) res(e.data.bm || null);
            };
            painter.onerror = (e) => {
                e.preventDefault();
                painterDead = true; // from now on in the page
                painter.terminate();
                painter = null;
                for (const res of waiting.values()) res(null);
                waiting.clear();
            };
        } catch (e) {
            painterDead = true;
            painter = null;
        }
        return painter;
    }

    /** No worker: the page paints them one a frame, so a picker full of tiles never holds it up. */
    let pageQueue = Promise.resolve();
    function inPage(fn) {
        const run = pageQueue.then(() => new Promise((res) => requestAnimationFrame(() => res(fn()))));
        pageQueue = run.catch(() => null);
        return run;
    }

    function paintAsync(key, w, h, o, thumb) {
        if (!known(key)) return Promise.resolve(null);
        const cache = thumb ? asyncThumbs : asyncCache, id = cacheKey(key, w, h, o);
        if (cache.has(id)) return cache.get(id);
        const job = (async () => {
            const opt = options(o), worker = startPainter();
            let bm = null;
            if (worker) {
                const msg = { id: ++painted, key, w, h, thumb: !!thumb, o: { primary: opt.primary, accent: opt.accentGiven ? opt.accent : null, name: opt.name } };
                const give = [];
                if (opt.logo) {
                    let lid = sentLogos.get(opt.logo);
                    if (!lid) {
                        try {
                            msg.logo = await createImageBitmap(opt.logo);
                            lid = sentLogos.size + 1;
                            sentLogos.set(opt.logo, lid);
                            give.push(msg.logo);
                        } catch (e) {
                            lid = 0; // a logo it cannot copy (cross-origin): the scene is painted in the page
                        }
                    }
                    msg.logoId = lid;
                }
                if (!opt.logo || msg.logoId) {
                    bm = await new Promise((res) => {
                        waiting.set(msg.id, res);
                        worker.postMessage(msg, give);
                    });
                }
            }
            return bm || inPage(() => (thumb ? Meet.paintBackgroundThumb(key, w, h, o) : Meet.paintBackground(key, w, h, o)));
        })();
        remember(cache, id, job, thumb ? 64 : 8);
        job.then((out) => out || cache.delete(id), () => cache.delete(id));
        return job;
    }
    /** paintBackground, in the worker when it can be (an ImageBitmap); in the page (a frame at a time) when not. */
    Meet.paintBackgroundAsync = (key, w, h, o) => paintAsync(key, w, h, o, false);
    /** paintBackgroundThumb, the same way. */
    Meet.paintBackgroundThumbAsync = (key, w, h, o) => paintAsync(key, w, h, o, true);
})();
