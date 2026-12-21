/*
 * Meetly Studio compositor (ported from DS AXIS Studio): the video editor's effects (Studio.R.fx), loaded after
 * studio-render.js, which calls these hooks:
 *
 *   - filters: the looks' colour tints and duotones (R.LOOKS tint / duo), and
 *     the warmth and fade adjustments (item.filters.warmth / fade);
 *   - effects (item.fx = { key: amount 0..1 }, R.FX): vignette, film grain,
 *     soft glow, light leak, RGB split, glitch, VHS, old film, camera shake,
 *     pixelate, cinema bars, snow, confetti, sparkles, bokeh, hearts;
 *   - effect layers (items of type 'fx' on an overlay track): the same
 *     filters and effects over everything drawn under that track; one made
 *     for a clip (item.on: the clip's root or id) changes only that clip, while
 *     both are on (F.clipLayers, F.onClip);
 *   - transitions between main-track clips (clip.trans = { type, dur }, from
 *     the clip before into this one; R.TRANSITIONS). The clip before shows on
 *     under the next one for the transition's length (R.tailOf), playing on
 *     when its file has more, else holding its last frame.
 *
 * The preview and the MP4 export draw the same frames: every random thing
 * follows the frame time (R.rnd), never Math.random().
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const rnd = R.rnd;
    const TAU = Math.PI * 2;
    const F = R.fx = {};

    R.FX = {
        vignette: { label: 'Vignette', def: 0.6 },
        grain: { label: 'Film grain', def: 0.45 },
        glow: { label: 'Soft glow', def: 0.5 },
        lightleak: { label: 'Light leak', def: 0.6 },
        rgb: { label: 'RGB split', def: 0.4 },
        glitch: { label: 'Glitch', def: 0.5 },
        vhs: { label: 'VHS', def: 0.6 },
        film: { label: 'Old film', def: 0.65 },
        shake: { label: 'Camera shake', def: 0.4 },
        pixelate: { label: 'Pixelate', def: 0.3 },
        letterbox: { label: 'Cinema bars', def: 0.5 },
        // falling and floating things (more in studio-decor.js); sit: the situations they suit
        snow: { label: 'Snow', def: 0.5, group: 'particles', sit: 'christmas' },
        confetti: { label: 'Confetti', def: 0.6, group: 'particles', sit: 'party' },
        sparkles: { label: 'Sparkles', def: 0.6, group: 'particles', sit: 'party' },
        bokeh: { label: 'Bokeh lights', def: 0.5, group: 'particles', sit: 'christmas' },
        hearts: { label: 'Hearts', def: 0.5, group: 'particles', sit: 'love' },
    };

    R.TRANSITIONS = {
        none: { label: 'None (straight cut)' },
        fade: { label: 'Crossfade', dur: 0.6 },
        black: { label: 'Dip to black', dur: 0.8 },
        white: { label: 'Dip to white', dur: 0.8 },
        flash: { label: 'Flash', dur: 0.5 },
        blur: { label: 'Blur dissolve', dur: 0.7 },
        'push-left': { label: 'Push left', dur: 0.5 },
        'push-right': { label: 'Push right', dur: 0.5 },
        'push-up': { label: 'Push up', dur: 0.5 },
        'push-down': { label: 'Push down', dur: 0.5 },
        'cover-left': { label: 'Slide over', dur: 0.55 },
        'cover-up': { label: 'Slide up over', dur: 0.55 },
        whip: { label: 'Whip pan', dur: 0.4 },
        'wipe-left': { label: 'Wipe left', dur: 0.6 },
        'wipe-right': { label: 'Wipe right', dur: 0.6 },
        'wipe-up': { label: 'Wipe up', dur: 0.6 },
        'wipe-down': { label: 'Wipe down', dur: 0.6 },
        circle: { label: 'Circle reveal', dur: 0.7 },
        diamond: { label: 'Diamond reveal', dur: 0.7 },
        clock: { label: 'Clock wipe', dur: 0.8 },
        stripes: { label: 'Stripes', dur: 0.7 },
        'zoom-in': { label: 'Zoom in', dur: 0.6 },
        'zoom-out': { label: 'Zoom out', dur: 0.6 },
        spin: { label: 'Spin', dur: 0.7 },
        glitch: { label: 'Glitch', dur: 0.5 },
    };

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Reused offscreen canvases (one per name), cleared and reset on every use. */
    const pool = new Map();
    function layer(name, w, h) {
        w = Math.max(1, Math.min(4096, Math.round(w)));
        h = Math.max(1, Math.min(4096, Math.round(h)));
        let c = pool.get(name);
        if (!c) {
            c = document.createElement('canvas');
            c.g = c.getContext('2d');
            pool.set(name, c);
        }
        if (c.width !== w || c.height !== h) {
            c.width = w;
            c.height = h;
        }
        const g = c.g;
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalAlpha = 1;
        g.globalCompositeOperation = 'source-over';
        g.filter = 'none';
        g.imageSmoothingEnabled = true;
        g.clearRect(0, 0, w, h);
        return c;
    }
    F.layer = layer;

    const wrap = (v, m) => ((v % m) + m) % m;

    /** The brand colours of the project being drawn. */
    function colors() {
        let c = null;
        try {
            const p = R.current, env = R.currentEnv;
            c = p && env && env.theme ? (env.theme(p.themeId) || {}).colors : null;
        } catch (e) {
            c = null;
        }
        return Object.assign({ primary: '#556ee6', accent: '#f1b44c', label: '#ff4f86', stroke: '#1b1f2e' }, c || {});
    }
    F.colors = colors;

    const resolve = (col, c) => (typeof col === 'string' && col.charAt(0) === '@' ? c[col.slice(1)] || '#888888' : col);

    function rgbOf(hex) {
        const h = String(hex || '#888888').replace('#', '');
        const n = parseInt(h.length === 3 ? h.split('').map((x) => x + x).join('') : h.slice(0, 6), 16) || 0;
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }
    const lum = (hex) => {
        const [r, g, b] = rgbOf(hex);
        return (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
    };

    /** A small tile of grey noise (made once, the same every time). */
    let noiseTile = null;
    function noise() {
        if (noiseTile) return noiseTile;
        const n = 160;
        noiseTile = document.createElement('canvas');
        noiseTile.width = noiseTile.height = n;
        const g = noiseTile.getContext('2d');
        const img = g.createImageData(n, n);
        let s = 20261201;
        for (let i = 0; i < n * n; i++) {
            s = (s * 1103515245 + 12345) & 0x7fffffff;
            const v = s % 256;
            img.data[i * 4] = img.data[i * 4 + 1] = img.data[i * 4 + 2] = v;
            img.data[i * 4 + 3] = 255;
        }
        g.putImageData(img, 0, 0);
        return noiseTile;
    }

    /** Thin dark lines, like an old TV. */
    let lineTile = null;
    function scanlines() {
        if (lineTile) return lineTile;
        lineTile = document.createElement('canvas');
        lineTile.width = 4;
        lineTile.height = 4;
        const g = lineTile.getContext('2d');
        g.fillStyle = 'rgba(0,0,0,.55)';
        g.fillRect(0, 2, 4, 2);
        return lineTile;
    }

    function pattern(g, tile, ox, oy, scale) {
        const pat = g.createPattern(tile, 'repeat');
        if (pat && pat.setTransform && window.DOMMatrix) pat.setTransform(new DOMMatrix().translate(ox, oy).scale(scale));
        return pat;
    }

    const amtOf = (fx, k) => clamp(Number((fx || {})[k]) || 0, 0, 1);

    function joinFilter(a, b) {
        const parts = [a, b].filter((x) => x && x !== 'none');
        return parts.length ? parts.join(' ') : 'none';
    }

    /** CSS filter parts some effects add (VHS colour, old film's sepia and flicker). */
    function cssExtra(fx, t) {
        const parts = [];
        const vhs = amtOf(fx, 'vhs'), film = amtOf(fx, 'film');
        if (vhs) parts.push('saturate(' + (1 + 0.3 * vhs).toFixed(3) + ') contrast(' + (1 + 0.06 * vhs).toFixed(3) + ') blur(' + (0.6 * vhs).toFixed(2) + 'px)');
        if (film) {
            const f = Math.floor(t * 18);
            parts.push('sepia(' + (0.45 * film).toFixed(3) + ') contrast(' + (1 + 0.08 * film).toFixed(3) + ') brightness(' + (1 + (rnd(f * 1.9) - 0.5) * 0.16 * film).toFixed(3) + ')');
        }
        return parts.join(' ');
    }

    /** How the camera shakes (and old film weaves) at t: { dx, dy, s (grow to hide the edges) } or null. */
    function jitter(fx, t, u) {
        const sh = amtOf(fx, 'shake'), film = amtOf(fx, 'film');
        if (!sh && !film) return null;
        let dx = 0, dy = 0;
        if (sh) {
            dx += (Math.sin(t * 7.3) + Math.sin(t * 13.1 + 1.7) * 0.6 + Math.sin(t * 29.7) * 0.25) * 9 * u * sh;
            dy += (Math.sin(t * 6.1 + 0.9) + Math.sin(t * 15.3) * 0.5 + Math.sin(t * 31.1) * 0.25) * 7 * u * sh;
        }
        if (film) {
            const f = Math.floor(t * 12);
            dy += (rnd(f * 4.1) - 0.5) * 5 * u * film;
            dx += (rnd(f * 6.2) - 0.5) * 2 * u * film;
        }
        return { dx, dy, s: 1 + sh * 0.06 + film * 0.015 };
    }

    /** A glitch at t: { k (strength), seed } or null (most frames are clean). */
    function glitchAt(amount, t) {
        if (!(amount > 0)) return null;
        const f = Math.floor(t * 10);
        if (rnd(f * 1.731 + 0.5) > 0.12 + 0.5 * amount) return null;
        return { k: amount * (0.5 + rnd(f * 2.9) * 0.5), seed: f * 13.37 };
    }

    /** Red one way, green and blue the other. */
    function splitRGB(L, dx, dy) {
        const w = L.width, h = L.height;
        const red = layer('red', w, h), cyan = layer('cyan', w, h);
        for (const [c, col] of [[red, '#ff0000'], [cyan, '#00ffff']]) {
            c.g.drawImage(L, 0, 0);
            c.g.globalCompositeOperation = 'multiply';
            c.g.fillStyle = col;
            c.g.fillRect(0, 0, w, h);
            c.g.globalCompositeOperation = 'destination-in';
            c.g.drawImage(L, 0, 0);
            c.g.globalCompositeOperation = 'source-over';
        }
        // both a touch bigger, so the edges stay covered
        const m = Math.abs(dx) + Math.abs(dy);
        const g = L.g;
        g.clearRect(0, 0, w, h);
        g.drawImage(cyan, -m - dx, -m - dy, w + 2 * m, h + 2 * m);
        g.globalCompositeOperation = 'lighter';
        g.drawImage(red, -m + dx, -m + dy, w + 2 * m, h + 2 * m);
        g.globalCompositeOperation = 'source-over';
    }

    /** Bands of the picture slipped sideways. */
    function slices(L, gs) {
        const w = L.width, h = L.height;
        const T = layer('tmp', w, h);
        T.g.drawImage(L, 0, 0);
        const n = 3 + Math.floor(rnd(gs.seed * 1.3) * 5);
        for (let i = 0; i < n; i++) {
            const y = rnd(gs.seed + i * 3.7) * h;
            const sh = (0.015 + rnd(gs.seed + i * 5.1) * 0.07) * h;
            const shift = (rnd(gs.seed + i * 9.3) - 0.5) * 0.18 * w * gs.k;
            L.g.drawImage(T, 0, y, w, sh, shift, y, w, sh);
        }
    }

    function heart(g, x, y, s) {
        g.beginPath();
        g.moveTo(x, y + s * 0.35);
        g.bezierCurveTo(x - s * 0.95, y - s * 0.25, x - s * 0.45, y - s * 0.95, x, y - s * 0.42);
        g.bezierCurveTo(x + s * 0.45, y - s * 0.95, x + s * 0.95, y - s * 0.25, x, y + s * 0.35);
        g.fill();
    }
    function star4(g, x, y, s) {
        g.beginPath();
        g.moveTo(x, y - s);
        g.quadraticCurveTo(x, y, x + s, y);
        g.quadraticCurveTo(x, y, x, y + s);
        g.quadraticCurveTo(x, y, x - s, y);
        g.quadraticCurveTo(x, y, x, y - s);
        g.fill();
    }

    /**
     * The falling and floating things: key -> draw(g, amount, w, h, t, u, brand colours),
     * drawn over the picture by post() (studio-decor.js adds more).
     */
    F.particles = {};

    /** Falling snow and confetti, twinkling sparkles, drifting bokeh, rising hearts. */
    function particles(g, type, k, w, h, t, u, c) {
        const n = Math.round(14 + 56 * k);
        g.save();
        if (type === 'snow') {
            g.fillStyle = '#ffffff';
            const span = h + 40 * u;
            for (let i = 0; i < n; i++) {
                const sz = (1.5 + rnd(i * 1.31) * 4.5) * u;
                const sp = (0.05 + rnd(i * 7.77) * 0.09) * h;
                const y = wrap(rnd(i * 5.3) * span + t * sp, span) - 20 * u;
                const x = rnd(i * 3.1) * w + Math.sin(t * (0.6 + rnd(i * 2.2)) + i) * 14 * u;
                g.globalAlpha = 0.55 + rnd(i * 9.1) * 0.4;
                g.beginPath();
                g.arc(x, y, sz, 0, TAU);
                g.fill();
            }
        } else if (type === 'confetti') {
            const cols = [c.primary, c.accent, c.label, '#ffffff', '#ffd166'];
            const span = h + 60 * u;
            for (let i = 0; i < n; i++) {
                const sp = (0.12 + rnd(i * 7.7) * 0.16) * h;
                const y = wrap(rnd(i * 5.3) * span + t * sp, span) - 30 * u;
                const x = rnd(i * 3.1) * w + Math.sin(t * 1.7 + i * 1.3) * 22 * u;
                const cw = (7 + rnd(i * 1.9) * 7) * u, ch = cw * 0.45;
                g.save();
                g.translate(x, y);
                g.rotate(t * (2 + rnd(i * 4.4) * 5) + i);
                g.scale(1, Math.cos(t * 3 + i));
                g.fillStyle = cols[i % cols.length];
                g.globalAlpha = 0.95;
                g.fillRect(-cw / 2, -ch / 2, cw, ch);
                g.restore();
            }
        } else if (type === 'sparkles') {
            const cols = ['#ffffff', c.accent, '#fff6c2'];
            for (let i = 0; i < Math.round(n * 0.6); i++) {
                const tw = Math.sin(t * (1.5 + rnd(i * 2.3) * 2.5) + i * 1.7);
                if (tw <= 0) continue;
                const s = (6 + rnd(i * 4.9) * 14) * u * tw;
                g.globalAlpha = tw;
                g.fillStyle = cols[i % cols.length];
                star4(g, rnd(i * 3.7) * w, rnd(i * 8.1) * h, s);
            }
        } else if (type === 'bokeh') {
            const cols = [[255, 236, 200], [255, 214, 160], rgbOf(c.accent), rgbOf(c.primary)];
            for (let i = 0; i < Math.round(n * 0.45); i++) {
                const r = (18 + rnd(i * 2.7) * 46) * u;
                const sp = (0.015 + rnd(i * 6.6) * 0.03) * h;
                const span = h + 2 * r;
                const y = h + r - wrap(rnd(i * 5.9) * span + t * sp, span);
                const x = rnd(i * 1.7) * w + Math.sin(t * 0.3 + i) * 20 * u;
                const col = cols[i % cols.length].join(',');
                const gr = g.createRadialGradient(x, y, 0, x, y, r);
                gr.addColorStop(0, 'rgba(' + col + ',' + (0.1 + 0.32 * k).toFixed(3) + ')');
                gr.addColorStop(0.7, 'rgba(' + col + ',' + (0.18 * k).toFixed(3) + ')');
                gr.addColorStop(1, 'rgba(' + col + ',0)');
                g.fillStyle = gr;
                g.beginPath();
                g.arc(x, y, r, 0, TAU);
                g.fill();
            }
        } else if (type === 'hearts') {
            const cols = ['#ff4d6d', '#ff8fab', '#ffb3c6', c.accent];
            const span = h + 60 * u;
            for (let i = 0; i < Math.round(n * 0.5); i++) {
                const sp = (0.06 + rnd(i * 7.1) * 0.08) * h;
                const up = wrap(rnd(i * 5.5) * span + t * sp, span);
                const y = h + 30 * u - up;
                const x = rnd(i * 3.3) * w + Math.sin(t * 1.2 + i) * 18 * u;
                g.globalAlpha = 0.9 * clamp(y / (h * 0.3), 0, 1);
                g.fillStyle = cols[i % cols.length];
                heart(g, x, y, (10 + rnd(i * 2.1) * 16) * u);
            }
        }
        g.restore();
    }

    ['snow', 'confetti', 'sparkles', 'bokeh', 'hearts'].forEach((k) => (F.particles[k] = (g, amount, w, h, t, u, c) => particles(g, k, amount, w, h, t, u, c)));
    F.wrap = wrap;

    // ------------------------------------------------------------------
    // The effects on one picture
    // ------------------------------------------------------------------

    /** True when the item needs more than a plain CSS filter. */
    F.wants = function (item, a) {
        const L = R.LOOKS[item.look];
        const amount = item.lookAmount === undefined || item.lookAmount === null ? 1 : Number(item.lookAmount);
        if (L && (L.tint || L.duo) && amount > 0) return true;
        const f = item.filters || {};
        if (Number(f.warmth) || Number(f.fade)) return true;
        if (a && a.glitch > 0) return true;
        const fx = item.fx;
        if (fx) for (const k in fx) if (R.FX[k] && Number(fx[k]) > 0) return true;
        return false;
    };

    /**
     * Everything after the picture is drawn into L (the size of its box): pixels,
     * glitches, colour, glow, then paint on top. mask(g) draws the picture again
     * so its own shape (a PNG's see-through parts) is kept.
     */
    function post(L, spec, t, u, mask) {
        const g = L.g;
        const w = L.width, h = L.height;
        const fx = spec.fx || {};
        const amt = (k) => amtOf(fx, k);
        const c = colors();

        // pixels
        if (amt('pixelate') > 0) {
            const b = Math.max(2, (3 + amt('pixelate') * 45) * u);
            const tw = Math.max(1, Math.round(w / b)), th = Math.max(1, Math.round(h / b));
            const P = layer('px', tw, th);
            P.g.drawImage(L, 0, 0, tw, th);
            g.clearRect(0, 0, w, h);
            g.imageSmoothingEnabled = false;
            g.drawImage(P, 0, 0, w, h);
            g.imageSmoothingEnabled = true;
        }
        const gs = spec.glitch > 0 ? { k: spec.glitch, seed: Math.floor(t * 24) * 3.3 } : glitchAt(amt('glitch'), t);
        const off = amt('rgb') * 16 * u + amt('vhs') * 5 * u + (gs ? gs.k * 28 * u : 0);
        if (off > 0.4) splitRGB(L, off, gs ? (rnd(gs.seed) - 0.5) * off : 0);
        if (gs) slices(L, gs);
        const vhs = amt('vhs');
        let band = null;
        if (vhs) {
            // the tracking band rolling down
            band = { y: (wrap(t * 0.18, 1.4) - 0.2) * h, h: 0.07 * h };
            const T = layer('tmp', w, h);
            T.g.drawImage(L, 0, 0);
            g.drawImage(T, 0, band.y, w, band.h, 10 * u * vhs, band.y, w, band.h);
        }

        // colour: tints, duotone, warmth, fade, light leak, grain
        const fills = [];
        const look = spec.look;
        if (look && look.tint) for (const [col, al, mode] of look.tint) fills.push([resolve(col, c), al * spec.amount, mode]);
        if (look && look.duo) {
            const duo = look.duo === 'brand' ? [c.stroke, lum(c.primary) > 0.45 ? c.primary : c.accent] : look.duo;
            fills.push([duo[1], spec.amount, 'multiply'], [duo[0], spec.amount, 'screen']);
        }
        const warmth = clamp(Number((spec.filters || {}).warmth) || 0, -1, 1);
        if (warmth) fills.push([warmth > 0 ? '#ff9a3c' : '#3c8cff', Math.abs(warmth) * 0.45, 'soft-light']);
        const fade = clamp(Number((spec.filters || {}).fade) || 0, 0, 1);
        if (fade) fills.push(['#5a5a5a', fade * 0.55, 'lighten']);
        for (const [col, al, mode] of fills) {
            if (!(al > 0.001)) continue;
            g.globalCompositeOperation = mode;
            g.globalAlpha = clamp(al, 0, 1);
            g.fillStyle = col;
            g.fillRect(0, 0, w, h);
        }
        g.globalAlpha = 1;
        if (amt('lightleak')) {
            const k = amt('lightleak');
            const ph = t * 0.35;
            const spots = [
                [(0.15 + 0.7 * (0.5 + 0.5 * Math.sin(ph))) * w, (0.2 + 0.25 * Math.sin(ph * 1.3 + 1)) * h, Math.max(w, h) * 0.6, [255, 170, 80], [255, 80, 120]],
                [(0.85 - 0.6 * (0.5 + 0.5 * Math.sin(ph * 0.8 + 2))) * w, (0.85 + 0.1 * Math.sin(ph * 1.7)) * h, Math.max(w, h) * 0.45, [255, 120, 60], [255, 220, 140]],
            ];
            g.globalCompositeOperation = 'screen';
            for (const [x, y, r, c1, c2] of spots) {
                const gr = g.createRadialGradient(x, y, 0, x, y, r);
                gr.addColorStop(0, 'rgba(' + c1.join(',') + ',.9)');
                gr.addColorStop(0.45, 'rgba(' + c2.join(',') + ',.45)');
                gr.addColorStop(1, 'rgba(' + c2.join(',') + ',0)');
                g.globalAlpha = k * (0.55 + 0.25 * Math.sin(ph * 2.1 + x));
                g.fillStyle = gr;
                g.fillRect(0, 0, w, h);
            }
        }
        const grain = amt('grain') + amt('film') * 0.6 + vhs * 0.35;
        if (grain > 0) {
            const f = Math.floor(t * 24);
            g.globalCompositeOperation = 'overlay';
            g.globalAlpha = clamp(grain * 0.55, 0, 0.8);
            g.fillStyle = pattern(g, noise(), rnd(f) * 160, rnd(f + 0.5) * 160, Math.max(1, u * 1.2));
            g.fillRect(0, 0, w, h);
        }
        g.globalCompositeOperation = 'source-over';
        g.globalAlpha = 1;
        if (mask) {
            g.globalCompositeOperation = 'destination-in';
            mask(g);
            g.globalCompositeOperation = 'source-over';
        }

        // glow
        if (amt('glow')) {
            const T = layer('tmp', w, h);
            T.g.filter = 'blur(' + Math.max(2, 14 * u).toFixed(1) + 'px) brightness(1.15)';
            T.g.drawImage(L, 0, 0);
            T.g.filter = 'none';
            g.globalCompositeOperation = 'screen';
            g.globalAlpha = amt('glow') * 0.75;
            g.drawImage(T, 0, 0);
            g.globalCompositeOperation = 'source-over';
            g.globalAlpha = 1;
        }

        // paint on top, inside the picture's shape
        g.globalCompositeOperation = mask ? 'source-atop' : 'source-over';
        const vig = clamp(amt('vignette') + amt('film') * 0.5 + vhs * 0.25, 0, 1);
        if (vig) {
            const gr = g.createRadialGradient(w / 2, h / 2, Math.min(w, h) * 0.3, w / 2, h / 2, Math.hypot(w, h) / 2);
            gr.addColorStop(0, 'rgba(0,0,0,0)');
            gr.addColorStop(1, 'rgba(0,0,0,' + (0.85 * vig).toFixed(3) + ')');
            g.fillStyle = gr;
            g.fillRect(0, 0, w, h);
        }
        if (vhs) {
            g.globalAlpha = 0.35 * vhs;
            g.fillStyle = pattern(g, scanlines(), 0, 0, Math.max(1, u * 1.5));
            g.fillRect(0, 0, w, h);
            const f = Math.floor(t * 24);
            g.globalAlpha = 0.45 * vhs;
            g.fillStyle = pattern(g, noise(), rnd(f * 2.3) * 160, 0, Math.max(1, u));
            g.fillRect(0, band.y, w, band.h);
            g.globalAlpha = 1;
        }
        if (amt('film')) {
            const k = amt('film');
            const f = Math.floor(t * 18);
            g.fillStyle = 'rgba(255,250,235,' + (0.35 * k).toFixed(3) + ')';
            const lines = 1 + Math.floor(rnd(f * 2.1) * 3);
            for (let i = 0; i < lines; i++) {
                if (rnd(f * 5.7 + i) < 0.35) continue;
                g.fillRect(rnd(f * 3.3 + i * 1.9) * w, 0, Math.max(1, 1.4 * u), h);
            }
            g.fillStyle = 'rgba(20,14,8,' + (0.55 * k).toFixed(3) + ')';
            for (let i = 0; i < 10; i++) {
                if (rnd(f * 7.1 + i * 2.3) < 0.5) continue;
                g.beginPath();
                g.arc(rnd(f * 1.7 + i * 3.1) * w, rnd(f * 4.3 + i * 1.1) * h, (0.8 + rnd(f + i) * 2.4) * u, 0, TAU);
                g.fill();
            }
        }
        for (const p in F.particles) {
            if (amt(p)) F.particles[p](g, amt(p), w, h, t, u, c);
        }
        if (amt('letterbox')) {
            const bar = h * (0.05 + 0.09 * amt('letterbox'));
            g.fillStyle = '#000';
            g.fillRect(0, 0, w, bar);
            g.fillRect(0, h - bar, w, bar);
        }
        g.globalCompositeOperation = 'source-over';
        g.globalAlpha = 1;
    }

    function specOf(item, a) {
        const amount = item.lookAmount === undefined || item.lookAmount === null ? 1 : clamp(Number(item.lookAmount), 0, 1);
        return { look: R.LOOKS[item.look] || null, amount, filters: item.filters || {}, fx: item.fx || {}, glitch: a ? a.glitch || 0 : 0 };
    }

    const unit = () => (R.current ? Math.min(R.current.width, R.current.height) / 1080 : 1);

    /**
     * Draws a picture with its filter and effects into the box area (local
     * coordinates of ctx). (x, y, dw, dh) is where the picture goes.
     */
    F.drawSource = function (ctx, item, src, x, y, dw, dh, filter, area, t, a) {
        const spec = specOf(item, a);
        const u = area.u || unit();
        const L = layer('src', area.w, area.h);
        const kx = L.width / area.w, ky = L.height / area.h;
        let sx = (x - area.x) * kx, sy = (y - area.y) * ky, sw = dw * kx, sh = dh * ky;
        const j = jitter(spec.fx, t, u);
        if (j) {
            sx += -sw * (j.s - 1) / 2 + j.dx;
            sy += -sh * (j.s - 1) / 2 + j.dy;
            sw *= j.s;
            sh *= j.s;
        }
        L.g.filter = joinFilter(filter, cssExtra(spec.fx, t));
        L.g.drawImage(src.el, sx, sy, sw, sh);
        L.g.filter = 'none';
        // a picture that does not fill its box keeps its own shape
        const covers = sx <= 0.5 && sy <= 0.5 && sx + sw >= L.width - 0.5 && sy + sh >= L.height - 0.5;
        post(L, spec, t, u, area.mask || !covers ? (g) => g.drawImage(src.el, sx, sy, sw, sh) : null);
        ctx.filter = 'none';
        ctx.drawImage(L, area.x, area.y, area.w, area.h);
    };

    /** How strongly an effect layer acts at t: its strength, faded in and out. */
    function strengthOf(item, t) {
        const local = t - item.start, len = R.len(item);
        let k = item.opacity === undefined ? 1 : clamp(Number(item.opacity), 0, 1);
        if (item.fadeIn > 0 && local < item.fadeIn) k *= clamp(local / item.fadeIn, 0, 1);
        if (item.fadeOut > 0 && len - local < item.fadeOut) k *= clamp((len - local) / item.fadeOut, 0, 1);
        return k;
    }

    /**
     * The effect layers made for one clip that are on at t: Map(the clip's root or id -> [{ l, k }]), or null.
     * R.renderFrame keeps it in R.clipFx while it draws the frame.
     */
    F.clipLayers = function (project, t) {
        let map = null;
        for (const track of project.tracks) {
            if (track.type !== 'overlay' || track.hidden) continue;
            for (const raw of track.items) {
                if (raw.type !== 'fx' || !raw.on || !R.isActive(raw, t)) continue;
                const l = R.keyed(raw, t), k = strengthOf(l, t);
                if (k <= 0.002) continue;
                map = map || new Map();
                if (!map.has(l.on)) map.set(l.on, []);
                map.get(l.on).push({ l, k });
            }
        }
        return map;
    };

    /** A clip as it is drawn now: with the filter, colours and effects of the layers made for it (R.clipFx). */
    F.onClip = function (item) {
        const map = R.clipFx;
        if (!map) return item;
        const list = (map.get(item.id) || []).concat(item.root && item.root !== item.id ? map.get(item.root) || [] : []);
        if (!list.length) return item;
        const n = Object.assign({}, item, { fx: Object.assign({}, item.fx) });
        for (const { l, k } of list) {
            for (const q in l.fx || {}) if (R.FX[q]) n.fx[q] = Math.max(amtOf(n.fx, q), amtOf(l.fx, q) * k);
            // colours in steps while it fades: each new mix of colours is a table to work out (studio-grade.js)
            const kc = Math.round(k * 20) / 20;
            if (l.look && l.look !== 'none' && R.LOOKS[l.look]) {
                n.look = l.look;
                n.lookAmount = clamp((l.lookAmount === undefined || l.lookAmount === null ? 1 : Number(l.lookAmount)) * kc, 0, 1);
            }
            if (l.lut && l.lut.id) n.lut = { id: l.lut.id, amount: clamp((l.lut.amount === undefined ? 1 : Number(l.lut.amount)) * kc, 0, 1) };
            if (l.adj && R.ADJ) {
                n.adj = Object.assign({}, n.adj);
                for (const q in l.adj) if (R.ADJ[q]) n.adj[q] = clamp((Number(n.adj[q]) || 0) + (Number(l.adj[q]) || 0) * kc, R.ADJ[q].min === undefined ? -1 : R.ADJ[q].min, 1);
            }
            if (l.filters && Number(l.filters.blur) > 0) n.filters = Object.assign({}, n.filters, { blur: (Number((n.filters || {}).blur) || 0) + Number(l.filters.blur) * k });
        }
        return n;
    };

    /** An effect layer: its filter and effects over everything drawn so far. */
    F.drawLayer = function (ctx, item, t) {
        const k = strengthOf(item, t);
        if (k <= 0.002) return;
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        const cw = ctx.canvas.width, ch = ctx.canvas.height;
        const u = Math.min(cw, ch) / 1080;
        const spec = specOf(item, null);
        // only falling and floating things: drawn straight over the frame (nothing under them changes)
        const keys = Object.keys(spec.fx).filter((q) => amtOf(spec.fx, q) > 0);
        const graded = R.prep ? R.prep(item, { el: ctx.canvas, w: cw, h: ch }).el : ctx.canvas; // its colours (studio-grade.js)
        if (keys.length && graded === ctx.canvas && keys.every((q) => F.particles[q]) && !(spec.look && spec.look !== R.LOOKS.none) && R.filterString(item) === 'none' && !Number((spec.filters || {}).warmth) && !Number((spec.filters || {}).fade)) {
            ctx.globalAlpha = k;
            const c = colors();
            for (const q of keys) F.particles[q](ctx, amtOf(spec.fx, q), cw, ch, t, u, c);
            ctx.restore();
            return;
        }
        const L = layer('frame', cw, ch);
        const j = jitter(spec.fx, t, u);
        L.g.filter = joinFilter(R.filterString(item), cssExtra(spec.fx, t));
        if (j) L.g.drawImage(graded, -cw * (j.s - 1) / 2 + j.dx, -ch * (j.s - 1) / 2 + j.dy, cw * j.s, ch * j.s);
        else L.g.drawImage(graded, 0, 0, cw, ch);
        L.g.filter = 'none';
        post(L, spec, t, u, null);
        ctx.globalAlpha = k;
        ctx.globalCompositeOperation = 'source-over';
        ctx.filter = 'none';
        ctx.drawImage(L, 0, 0);
        ctx.restore();
    };

    /** The whole frame glitched (the glitch transition). */
    function glitchFrame(ctx, k, t) {
        if (k <= 0.01) return;
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        const cw = ctx.canvas.width, ch = ctx.canvas.height, u = Math.min(cw, ch) / 1080;
        const L = layer('frame', cw, ch);
        L.g.drawImage(ctx.canvas, 0, 0);
        const seed = Math.floor(t * 24) * 7.13;
        splitRGB(L, 30 * u * k, (rnd(seed) - 0.5) * 10 * u * k);
        slices(L, { k, seed });
        ctx.drawImage(L, 0, 0);
        ctx.restore();
    }

    // ------------------------------------------------------------------
    // Transitions
    // ------------------------------------------------------------------

    /** The transition under way on the main track at t: { A, B, p, type, dur } or null. */
    F.transitionAt = function (project, track, t) {
        const items = track.items;
        for (let i = 1; i < items.length; i++) {
            const B = items[i];
            if (!R.isActive(B, t)) continue;
            const tr = B.trans;
            if (!tr || !tr.type || tr.type === 'none' || !(tr.dur > 0) || !R.TRANSITIONS[tr.type]) return null;
            const dur = Math.min(Number(tr.dur), R.len(B) * 0.9);
            const local = t - B.start;
            if (local >= dur) return null;
            return { A: items[i - 1], B, p: clamp(local / dur, 0, 1), type: tr.type, dur };
        }
        return null;
    };

    const smooth = (a, b, x) => {
        const q = clamp((x - a) / (b - a), 0, 1);
        return q * q * (3 - 2 * q);
    };

    F.drawTransition = function (ctx, tr, t, W, H, env) {
        const { type, p } = tr;
        // where their keyframes have them now
        const A = R.keyed(tr.A, Math.min(t, R.end(tr.A))), B = R.keyed(tr.B, t);
        const e = R.ease.inOut(p);
        const u = Math.min(W, H) / 1080;
        const sA = env.getSource(A), sB = env.getSource(B);
        const quiet = Object.assign({}, env, { bounds: null });
        // the clip before is drawn as at its end, without its own exit effect
        const tA = Math.min(t, R.end(A) - 0.0005);
        const A0 = Object.assign({}, A, { exit: null });
        const drawA = (mod) => {
            if (sA && sA.w && sA.h) R.drawMain(ctx, A0, sA, tA, W, H, quiet, mod);
        };
        const drawB = (mod) => {
            if (sB && sB.w && sB.h) R.drawMain(ctx, B, sB, t, W, H, env, mod);
            else if (env.bounds) env.bounds.set(B.id, { cx: W / 2, cy: H / 2, w: W, h: H, rot: 0, main: true });
        };
        const fill = (col, al) => {
            if (al <= 0.001) return;
            ctx.save();
            ctx.globalAlpha = clamp(al, 0, 1);
            ctx.fillStyle = col;
            ctx.fillRect(0, 0, W, H);
            ctx.restore();
        };
        switch (type) {
            case 'fade': drawA(); drawB({ alpha: e }); break;
            case 'black':
            case 'white': {
                const col = type === 'black' ? '#000000' : '#ffffff';
                if (p < 0.5) {
                    drawA();
                    fill(col, R.ease.inOut(p * 2));
                } else {
                    drawB();
                    fill(col, 1 - R.ease.inOut((p - 0.5) * 2));
                }
                break;
            }
            case 'flash': drawA(); drawB({ alpha: smooth(0.35, 0.65, p) }); fill('#ffffff', Math.pow(1 - Math.abs(2 * p - 1), 1.6) * 0.95); break;
            case 'blur': drawA({ blur: e * 34 * u }); drawB({ alpha: e, blur: (1 - e) * 34 * u }); break;
            case 'push-left': drawA({ dx: -e * W }); drawB({ dx: (1 - e) * W }); break;
            case 'push-right': drawA({ dx: e * W }); drawB({ dx: -(1 - e) * W }); break;
            case 'push-up': drawA({ dy: -e * H }); drawB({ dy: (1 - e) * H }); break;
            case 'push-down': drawA({ dy: e * H }); drawB({ dy: -(1 - e) * H }); break;
            case 'cover-left': drawA({ dx: -0.3 * e * W }); fill('#000000', 0.35 * e); drawB({ dx: (1 - e) * W }); break;
            case 'cover-up': drawA({ dy: -0.3 * e * H }); fill('#000000', 0.35 * e); drawB({ dy: (1 - e) * H }); break;
            case 'whip': {
                const blur = Math.sin(Math.PI * p) * 36 * u;
                drawA({ dx: -e * W, blur });
                drawB({ dx: (1 - e) * W, blur });
                break;
            }
            case 'wipe-left': drawA(); drawB({ clip: (g) => g.rect(W * (1 - e), 0, W * e + 1, H) }); break;
            case 'wipe-right': drawA(); drawB({ clip: (g) => g.rect(0, 0, W * e, H) }); break;
            case 'wipe-up': drawA(); drawB({ clip: (g) => g.rect(0, H * (1 - e), W, H * e + 1) }); break;
            case 'wipe-down': drawA(); drawB({ clip: (g) => g.rect(0, 0, W, H * e) }); break;
            case 'circle': drawA(); drawB({ clip: (g) => g.arc(W / 2, H / 2, Math.max(0.01, e * Math.hypot(W, H) / 2), 0, TAU) }); break;
            case 'diamond':
                drawA();
                drawB({
                    clip: (g) => {
                        const r = Math.max(0.01, e * (W + H) / 2);
                        g.moveTo(W / 2, H / 2 - r);
                        g.lineTo(W / 2 + r, H / 2);
                        g.lineTo(W / 2, H / 2 + r);
                        g.lineTo(W / 2 - r, H / 2);
                        g.closePath();
                    },
                });
                break;
            case 'clock':
                drawA();
                drawB({
                    clip: (g) => {
                        g.moveTo(W / 2, H / 2);
                        g.arc(W / 2, H / 2, Math.hypot(W, H), -Math.PI / 2, -Math.PI / 2 + Math.max(0.0001, e) * TAU);
                        g.closePath();
                    },
                });
                break;
            case 'stripes':
                drawA();
                drawB({
                    clip: (g) => {
                        const n = 9, bh = H / n;
                        for (let i = 0; i < n; i++) {
                            const q = clamp(e * 1.6 - (i * 0.6) / n, 0, 1);
                            g.rect(0, i * bh, W, Math.max(0.01, bh * q + (q >= 1 ? 1 : 0)));
                        }
                    },
                });
                break;
            case 'zoom-in': drawB({ scale: 0.85 + 0.15 * e }); drawA({ scale: 1 + 0.6 * e, alpha: 1 - e }); break;
            case 'zoom-out': drawB({ scale: 1.3 - 0.3 * e }); drawA({ scale: Math.max(0.01, 1 - 0.4 * e), alpha: 1 - e }); break;
            case 'spin': drawB({ scale: 0.7 + 0.3 * e, alpha: Math.min(1, e * 1.5) }); drawA({ rot: e * 200, scale: Math.max(0.01, 1 - e), alpha: 1 - e }); break;
            case 'glitch':
                if (p < 0.5) drawA();
                else drawB();
                glitchFrame(ctx, 1 - Math.abs(2 * p - 1), t);
                break;
            default: drawB();
        }
    };

    // ------------------------------------------------------------------
    // Small previews for the editor's panels
    // ------------------------------------------------------------------

    const samples = new Map();
    /** A made-up landscape (a) or a picture in the brand's colours (b), w×h. */
    F.sample = function (kind, w, h) {
        const c0 = colors();
        const key = kind + w + 'x' + h + (kind === 'b' ? c0.primary + c0.accent : '');
        if (samples.has(key)) return samples.get(key);
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        const g = c.getContext('2d');
        if (kind === 'b') {
            const gr = g.createLinearGradient(0, 0, w, h);
            gr.addColorStop(0, c0.primary);
            gr.addColorStop(1, c0.accent);
            g.fillStyle = gr;
            g.fillRect(0, 0, w, h);
            g.fillStyle = 'rgba(255,255,255,.85)';
            g.beginPath();
            g.arc(w * 0.62, h * 0.48, h * 0.24, 0, TAU);
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.35)';
            g.beginPath();
            g.arc(w * 0.28, h * 0.7, h * 0.14, 0, TAU);
            g.fill();
        } else {
            const sky = g.createLinearGradient(0, 0, 0, h);
            sky.addColorStop(0, '#4f9ee8');
            sky.addColorStop(0.62, '#ffd3a1');
            g.fillStyle = sky;
            g.fillRect(0, 0, w, h);
            g.fillStyle = '#fff1c1';
            g.beginPath();
            g.arc(w * 0.7, h * 0.42, h * 0.13, 0, TAU);
            g.fill();
            g.fillStyle = '#3f8f4a';
            g.beginPath();
            g.moveTo(0, h * 0.7);
            g.quadraticCurveTo(w * 0.3, h * 0.52, w * 0.6, h * 0.68);
            g.quadraticCurveTo(w * 0.85, h * 0.78, w, h * 0.62);
            g.lineTo(w, h);
            g.lineTo(0, h);
            g.fill();
            g.fillStyle = '#2b6e36';
            g.beginPath();
            g.moveTo(0, h * 0.86);
            g.quadraticCurveTo(w * 0.45, h * 0.7, w, h * 0.88);
            g.lineTo(w, h);
            g.lineTo(0, h);
            g.fill();
            g.fillStyle = '#e94f37';
            g.fillRect(w * 0.2, h * 0.6, w * 0.08, h * 0.12);
        }
        const src = { el: c, w, h };
        samples.set(key, src);
        return src;
    };

    /** A picture (src) through an item's look and effects at time t, filling w×h of g. */
    F.paint = function (g, src, item, w, h, t) {
        if (R.prep) src = R.prep(item, src);
        const s = Math.max(w / src.w, h / src.h);
        const dw = src.w * s, dh = src.h * s;
        const x = (w - dw) / 2, y = (h - dh) / 2;
        const filter = R.filterString(item);
        g.save();
        g.clearRect(0, 0, w, h);
        if (F.wants(item, null)) {
            F.drawSource(g, item, src, x, y, dw, dh, filter, { x: 0, y: 0, w, h, u: Math.min(w, h) / 360 }, t || 0, null);
        } else {
            g.filter = filter;
            g.drawImage(src.el, x, y, dw, dh);
        }
        g.restore();
    };

    /** A transition between the two samples at p (0..1). */
    F.paintTransition = function (g, type, p, w, h) {
        const A = { id: 'pa', type: 'image', start: 0, in: 0, out: 2, speed: 1, fit: 'cover' };
        const B = { id: 'pb', type: 'image', start: 2, in: 0, out: 2, speed: 1, fit: 'cover', trans: { type, dur: 1 } };
        const sa = F.sample('a', w, h), sb = F.sample('b', w, h);
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.fillStyle = '#000';
        g.fillRect(0, 0, w, h);
        if (type === 'none' || !R.TRANSITIONS[type]) {
            g.drawImage((p < 0.5 ? sa : sb).el, 0, 0, w, h);
        } else {
            F.drawTransition(g, { A, B, p: clamp(p, 0, 1), type, dur: 1 }, 2 + p, w, h, { getSource: (it) => (it.id === 'pa' ? sa : sb), bounds: null });
        }
        g.restore();
    };
})();
