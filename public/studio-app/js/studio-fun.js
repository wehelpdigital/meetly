/*
 * Meetly Studio compositor: fun screen effects, for the meeting's Studio
 * (Occasions & effects) and the video editor. Loaded after studio-decor.js
 * (its frames R.FRAMES and falling things R.FX), and adds 100 more:
 *
 *   - frames over the whole picture (R.FRAMES, drawn by R.deco.drawFrame):
 *     comic book and manga (dramatic lines, speed lines, POW!, gloom lines...),
 *     funny worlds (hell, heaven, under the sea, jail, a wanted poster...),
 *     game show and TV, live selling (Mine!, flash sale, add to cart...),
 *     screens and games, and moods (kilig, sleepy, thinking...);
 *   - falling and floating things (R.FX, group 'particles'): funny faces,
 *     food, shopping, sky and magic.
 *
 * Each one is drawn in the frame's own pixels and sized by its short side
 * (u = min(W, H) / 1080), so it fits 16:9, 9:16 and 1:1 alike. Everything
 * random follows the time (R.rnd): the preview and the MP4 export draw the
 * same pictures. Text uses the room's display font (Lilita One).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio && Studio.R;
    if (!R || !R.FRAMES || !R.fx || !R.shapes) return;
    const F = R.fx;
    const S = R.shapes;
    const FR = R.FRAMES;
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const rnd = R.rnd;
    const wrap = (v, m) => ((v % m) + m) % m;
    const ease = R.ease;
    const FONT = 'Lilita One';

    Object.assign(R.FRAME_CATS, {
        comic: 'Comic & drama', worlds: 'Funny worlds', show: 'Game show & TV', sell: 'Live selling', tech: 'Screens & games', mood: 'Moods',
    });
    Object.assign(R.SITUATIONS, { funny: 'Funny faces', shop: 'Shopping & likes', food: 'Food', sky: 'Sky & magic' });

    function frame(key, label, cat, colors, draw) {
        FR[key] = { key, label, cat, colors, draw };
    }
    function add(key, label, def, sit, draw) {
        R.FX[key] = { label, def, group: 'particles', sit };
        F.particles[key] = function (g, k, w, h, t, u, c) {
            g.save();
            try {
                draw(g, k, w, h, t, u, c);
            } finally {
                g.restore();
            }
        };
    }
    /** How many of a falling thing for amount k (0 … 1.5). */
    const many = (base, more, k) => Math.round(base + more * clamp(k, 0, 1.5));

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Asks the browser for a web font once, so canvas text gets it (not a fallback) after the first moments. */
    const asked = new Set();
    function ensureFont(family) {
        if (asked.has(family) || !document.fonts || !document.fonts.load) return;
        asked.add(family);
        document.fonts.load('40px "' + family + '"').catch(() => null);
    }

    /** Comic lettering: thick outline, a hard drop shadow, then the fill. o: {fill, stroke, shadow, rot, skew, font, maxW, sw, align}. */
    function letters(g, text, x, y, px, o) {
        o = o || {};
        const fam = o.font || FONT;
        ensureFont(fam);
        g.save();
        g.translate(x, y);
        if (o.rot) g.rotate(o.rot);
        if (o.skew) g.transform(1, 0, o.skew, 1, 0, 0);
        g.font = R.font(900, px, fam);
        if (o.maxW) {
            const w = g.measureText(text).width;
            if (w > o.maxW) {
                px *= o.maxW / w;
                g.font = R.font(900, px, fam);
            }
        }
        g.textAlign = o.align || 'center';
        g.textBaseline = 'middle';
        g.lineJoin = 'round';
        g.lineWidth = px * (o.sw === undefined ? 0.18 : o.sw);
        if (o.shadow !== false) {
            g.fillStyle = g.strokeStyle = o.shadow || '#000000';
            g.strokeText(text, px * 0.07, px * 0.09);
            g.fillText(text, px * 0.07, px * 0.09);
        }
        if (g.lineWidth > 0) {
            g.strokeStyle = o.stroke || '#000000';
            g.strokeText(text, 0, 0);
        }
        g.fillStyle = o.fill || '#ffffff';
        g.fillText(text, 0, 0);
        g.restore();
    }

    /** A rounded rectangle path. */
    function rr(g, x, y, w, h, r) {
        r = Math.min(r, w / 2, h / 2);
        g.beginPath();
        g.moveTo(x + r, y);
        g.arcTo(x + w, y, x + w, y + h, r);
        g.arcTo(x + w, y + h, x, y + h, r);
        g.arcTo(x, y + h, x, y, r);
        g.arcTo(x, y, x + w, y, r);
        g.closePath();
    }

    /** A label on a rounded plate: {bg, fg, font, pad, r, stroke}. Says how wide it was. */
    function plate(g, text, x, y, px, o) {
        o = o || {};
        const fam = o.font || FONT;
        ensureFont(fam);
        g.save();
        g.font = R.font(900, px, fam);
        const w = g.measureText(text).width + px * (o.pad === undefined ? 1.1 : o.pad);
        const h = px * 1.45;
        const x0 = o.align === 'left' ? x : o.align === 'right' ? x - w : x - w / 2;
        rr(g, x0, y - h / 2, w, h, o.r === undefined ? h * 0.28 : o.r);
        g.fillStyle = o.bg || '#e11d48';
        g.fill();
        if (o.stroke) {
            g.lineWidth = px * 0.1;
            g.strokeStyle = o.stroke;
            g.stroke();
        }
        g.fillStyle = o.fg || '#ffffff';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(text, x0 + w / 2, y + px * 0.04);
        g.restore();
        return w;
    }

    /**
     * Manga focus lines: thin wedges from beyond the edges toward an empty middle (an ellipse rx × ry
     * around cx, cy, as parts of W and H), drawn anew fps times a second so they flicker like ink.
     */
    function focusLines(g, W, H, t, o) {
        const cx = W * (o.cx === undefined ? 0.5 : o.cx), cy = H * (o.cy === undefined ? 0.5 : o.cy);
        const far = Math.hypot(W, H);
        const f = Math.floor(t * (o.fps || 10));
        const n = o.n || 160;
        const rx = W * (o.rx || 0.3), ry = H * (o.ry || 0.34);
        g.fillStyle = o.col;
        g.beginPath();
        for (let i = 0; i < n; i++) {
            const s = f * 7.31 + i * 1.97;
            const a = ((i + rnd(s) * 0.85) / n) * TAU;
            const wA = (o.w || 0.012) * (0.35 + rnd(s + 1.3) * 1.3);
            const reach = 1 + rnd(s + 2.7) * (o.spread === undefined ? 0.6 : o.spread);
            const ix = cx + Math.cos(a) * rx * reach, iy = cy + Math.sin(a) * ry * reach;
            g.moveTo(ix, iy);
            g.lineTo(cx + Math.cos(a - wA) * far, cy + Math.sin(a - wA) * far);
            g.lineTo(cx + Math.cos(a + wA) * far, cy + Math.sin(a + wA) * far);
            g.closePath();
        }
        g.fill();
    }

    /** A jagged comic burst (an explosion bubble) around (x, y): r tall, ax times as wide, n points. */
    function burstPath(g, x, y, r, n, ax, seed) {
        g.beginPath();
        for (let i = 0; i < n * 2; i++) {
            const a = (i / (n * 2)) * TAU - Math.PI / 2;
            const k = i % 2 ? 0.62 + rnd(seed + i * 1.3) * 0.12 : 0.9 + rnd(seed + i * 1.7) * 0.22;
            const px = x + Math.cos(a) * r * k * (ax || 1.3), py = y + Math.sin(a) * r * k;
            if (i) g.lineTo(px, py);
            else g.moveTo(px, py);
        }
        g.closePath();
    }
    /** A burst bubble with a word in it, popping in at the start then breathing. */
    function bang(g, word, x, y, r, t, cols, seed, rot) {
        const k = t < 0.5 ? ease.back(clamp(t / 0.5, 0, 1)) : 1 + Math.sin(t * 3.2 + seed) * 0.035;
        if (k <= 0) return;
        g.save();
        g.translate(x, y);
        g.rotate(rot || 0);
        g.scale(k, k);
        burstPath(g, 0, 0, r * 1.12, 13, 1.32, seed);
        g.fillStyle = '#111111';
        g.fill();
        burstPath(g, 0, 0, r, 13, 1.32, seed);
        g.fillStyle = cols[0];
        g.fill();
        burstPath(g, 0, 0, r * 0.74, 11, 1.32, seed + 5);
        g.fillStyle = cols[1];
        g.fill();
        letters(g, word, 0, r * 0.02, r * 0.62, { fill: cols[2] || '#ffffff', stroke: '#111111', maxW: r * 2.1, rot: -0.06 });
        g.restore();
    }

    /** Pop-art dots around a corner (cx, cy), big at the corner and gone at reach. */
    function halftone(g, cx, cy, reach, col, step) {
        g.fillStyle = col;
        g.beginPath();
        let row = 0;
        for (let y = cy - reach; y <= cy + reach; y += step, row++) {
            for (let x = cx - reach + (row % 2 ? step / 2 : 0); x <= cx + reach; x += step) {
                const d = Math.hypot(x - cx, y - cy);
                if (d >= reach) continue;
                const r = step * 0.5 * (1 - d / reach);
                if (r < 0.7) continue;
                g.moveTo(x + r, y);
                g.arc(x, y, r, 0, TAU);
            }
        }
        g.fill();
    }

    /** A soft colour at the edges, clear in the middle. */
    function vignette(g, W, H, col, a, inner) {
        const gr = g.createRadialGradient(W / 2, H / 2, Math.min(W, H) * (inner === undefined ? 0.35 : inner), W / 2, H / 2, Math.hypot(W, H) / 2);
        gr.addColorStop(0, R.hexA(col, 0));
        gr.addColorStop(1, R.hexA(col, a));
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
    }
    /** A colour wash over everything (a mood tint). */
    function tint(g, W, H, col, a, mode) {
        g.save();
        if (mode) g.globalCompositeOperation = mode;
        g.globalAlpha = a;
        g.fillStyle = col;
        g.fillRect(0, 0, W, H);
        g.restore();
    }
    /** A band of colour fading in from one edge (side: top, bottom, left, right). */
    function edgeFade(g, W, H, side, size, col, a) {
        const gr = side === 'top' ? g.createLinearGradient(0, 0, 0, size) : side === 'bottom' ? g.createLinearGradient(0, H, 0, H - size)
            : side === 'left' ? g.createLinearGradient(0, 0, size, 0) : g.createLinearGradient(W, 0, W - size, 0);
        gr.addColorStop(0, R.hexA(col, a));
        gr.addColorStop(1, R.hexA(col, 0));
        g.fillStyle = gr;
        if (side === 'top') g.fillRect(0, 0, W, size);
        else if (side === 'bottom') g.fillRect(0, H - size, W, size);
        else if (side === 'left') g.fillRect(0, 0, size, H);
        else g.fillRect(W - size, 0, size, H);
    }

    /**
     * Flames standing on y = 0 along x in [0, len], licking up to hMax (toward negative y).
     * cols: [outer, middle, core]. The caller turns the canvas so y = 0 is the edge they stand on.
     */
    function flames(g, len, hMax, t, u, cols, seed) {
        const step = 52 * u;
        const glow = g.createLinearGradient(0, 0, 0, -hMax * 1.25);
        glow.addColorStop(0, R.hexA(cols[0], 0.75));
        glow.addColorStop(1, R.hexA(cols[0], 0));
        g.fillStyle = glow;
        g.fillRect(-step, -hMax * 1.25, len + step * 2, hMax * 1.25);
        const layers = [[1, cols[0]], [0.7, cols[1]], [0.42, cols[2]]];
        for (const [k, col] of layers) {
            g.fillStyle = col;
            g.beginPath();
            for (let x = -step, i = -1; x < len + step; x += step, i++) {
                const ph = rnd(seed + i * 3.3) * TAU;
                const fl = 0.62 + 0.22 * Math.sin(t * (6 + rnd(seed + i) * 4) + ph) + 0.16 * Math.sin(t * 13.7 + ph * 2);
                const h = hMax * fl * k * (0.55 + rnd(seed + i * 1.7) * 0.55);
                const w = step * (0.55 + k * 0.45);
                const sway = Math.sin(t * 3.4 + ph) * w * 0.4;
                g.moveTo(x - w, 0);
                g.quadraticCurveTo(x - w * 0.55, -h * 0.5, x + sway, -h);
                g.quadraticCurveTo(x + w * 0.55, -h * 0.5, x + w, 0);
                g.closePath();
            }
            g.fill();
        }
    }
    /** Runs draw(len) with the canvas turned so y = 0 is that edge and negative y points into the picture. */
    function onEdge(g, W, H, side, draw) {
        g.save();
        if (side === 'bottom') {
            g.translate(0, H);
            draw(W);
        } else if (side === 'top') {
            g.translate(W, 0);
            g.rotate(Math.PI);
            draw(W);
        } else if (side === 'left') {
            g.rotate(Math.PI / 2);
            draw(H);
        } else {
            g.translate(W, H);
            g.rotate(-Math.PI / 2);
            draw(H);
        }
        g.restore();
    }

    /** A puffy cloud centred on (x, y), r its size; shade is the colour under it. */
    function cloud(g, x, y, r, col, shade) {
        const puffs = [[-0.95, 0.18, 0.5], [-0.5, -0.12, 0.66], [0.05, -0.32, 0.78], [0.62, -0.08, 0.64], [1.02, 0.2, 0.46], [0, 0.22, 0.7]];
        if (shade) {
            g.fillStyle = shade;
            g.beginPath();
            for (const [dx, dy, pr] of puffs) {
                g.moveTo(x + dx * r + pr * r, y + dy * r + r * 0.12);
                g.arc(x + dx * r, y + dy * r + r * 0.12, pr * r, 0, TAU);
            }
            g.fill();
        }
        g.fillStyle = col;
        g.beginPath();
        for (const [dx, dy, pr] of puffs) {
            g.moveTo(x + dx * r + pr * r, y + dy * r);
            g.arc(x + dx * r, y + dy * r, pr * r, 0, TAU);
        }
        g.fill();
    }

    /** n light rays from (cx, cy), turned by rot, from r0 to r1, each half its gap wide. */
    function rays(g, cx, cy, n, r0, r1, rot, fill) {
        g.fillStyle = fill;
        g.beginPath();
        for (let i = 0; i < n; i++) {
            const a = rot + (i / n) * TAU, w = (Math.PI / n) * 0.5;
            g.moveTo(cx + Math.cos(a - w) * r0, cy + Math.sin(a - w) * r0);
            g.lineTo(cx + Math.cos(a - w) * r1, cy + Math.sin(a - w) * r1);
            g.lineTo(cx + Math.cos(a + w) * r1, cy + Math.sin(a + w) * r1);
            g.lineTo(cx + Math.cos(a + w) * r0, cy + Math.sin(a + w) * r0);
            g.closePath();
        }
        g.fill();
    }

    /** Emoji are drawn once into little pictures (one per size step) and stamped from there. */
    const sprites = new Map();
    function sprite(ch, px) {
        const b = px <= 40 ? 40 : px <= 80 ? 80 : 160;
        const key = ch + '@' + b;
        let c = sprites.get(key);
        if (!c) {
            c = document.createElement('canvas');
            c.width = c.height = Math.ceil(b * 1.3);
            const g2 = c.getContext('2d');
            g2.font = b + 'px ' + R.EMOJI_FONT;
            g2.textAlign = 'center';
            g2.textBaseline = 'middle';
            g2.fillText(ch, c.width / 2, c.height / 2 + b * 0.07);
            sprites.set(key, c);
        }
        return c;
    }
    function emoji(g, ch, x, y, px, rot) {
        const c = sprite(ch, px), s = px * 1.3;
        if (!rot) {
            g.drawImage(c, x - s / 2, y - s / 2, s, s);
            return;
        }
        g.save();
        g.translate(x, y);
        g.rotate(rot);
        g.drawImage(c, -s / 2, -s / 2, s, s);
        g.restore();
    }

    /** Where falling thing i is at t: from just above the top to just below the bottom, swaying. */
    function fall(i, t, w, h, m, speed, sway) {
        const span = h + 2 * m;
        return [rnd(i * 3.1) * w + Math.sin(t * (0.6 + rnd(i * 2.2) * 0.7) + i * 1.7) * sway, wrap(rnd(i * 5.3) * span + t * speed, span) - m];
    }
    /** Where rising thing i is at t: from just below the bottom up past the top. */
    function rise(i, t, w, h, m, speed, sway) {
        const span = h + 2 * m;
        return [rnd(i * 3.7) * w + Math.sin(t * (0.7 + rnd(i * 2.9) * 0.6) + i * 2.3) * sway, h + m - wrap(rnd(i * 6.1) * span + t * speed, span)];
    }
    /** A 0 … 1 … 0 blink, period T seconds, on for the part `on` of it. */
    const blink = (t, T, on) => (wrap(t, T) < T * (on === undefined ? 0.5 : on) ? 1 : 0);
    /** A smooth 0 … 1 pulse. */
    const pulse = (t, hz, ph) => 0.5 + 0.5 * Math.sin(t * hz * TAU + (ph || 0));

    /** Corner marks like a camera's: L shapes len long, inset from the edges. */
    function brackets(g, W, H, inset, len, lw, col) {
        g.strokeStyle = col;
        g.lineWidth = lw;
        g.lineCap = 'square';
        g.beginPath();
        for (const [x, y, dx, dy] of [[inset, inset, 1, 1], [W - inset, inset, -1, 1], [inset, H - inset, 1, -1], [W - inset, H - inset, -1, -1]]) {
            g.moveTo(x, y + dy * len);
            g.lineTo(x, y);
            g.lineTo(x + dx * len, y);
        }
        g.stroke();
    }

    /** A clock reading for t (mm:ss), counting from the frame's start. */
    const clock = (t) => {
        const s = Math.max(0, Math.floor(t));
        return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
    };

    // ------------------------------------------------------------------
    // Comic & drama
    // ------------------------------------------------------------------

    frame('comic-lines', 'Dramatic lines', 'comic', ['#111111'], (g, W, H, t, P) => {
        vignette(g, W, H, '#ffffff', 0.28, 0.42);
        focusLines(g, W, H, t, { col: P[0], n: 170, rx: 0.3, ry: 0.36, fps: 9 });
    });

    frame('comic-lines-white', 'White dramatic lines', 'comic', ['#ffffff', '#0b0b14'], (g, W, H, t, P) => {
        vignette(g, W, H, P[1], 0.75, 0.3);
        focusLines(g, W, H, t, { col: P[0], n: 150, rx: 0.32, ry: 0.38, fps: 9 });
    });

    frame('comic-lines-red', 'Red alert lines', 'comic', ['#ff1f3d', '#ffd23f'], (g, W, H, t, P) => {
        const p = pulse(t, 1.6);
        vignette(g, W, H, P[0], 0.35 + 0.3 * p, 0.32);
        g.globalAlpha = 0.85;
        focusLines(g, W, H, t, { col: P[0], n: 130, rx: 0.32, ry: 0.38, fps: 12, w: 0.014 });
        g.globalAlpha = 0.7;
        focusLines(g, W, H, t + 0.37, { col: P[1], n: 50, rx: 0.42, ry: 0.46, fps: 12, w: 0.006 });
        g.globalAlpha = 1;
    });

    frame('comic-speed', 'Speed lines', 'comic', ['#ffffff', '#111111'], (g, W, H, t, P, u) => {
        // streaks racing to the left, thick near the top and bottom, few across the middle
        const n = 90;
        for (let i = 0; i < n; i++) {
            const y = rnd(i * 2.17) * H;
            const mid = Math.abs(y / H - 0.5) * 2; // 0 in the middle … 1 at the edges
            if (rnd(i * 4.4) > 0.25 + mid * 0.9) continue;
            const len = (0.15 + rnd(i * 1.3) * 0.45) * W;
            const sp = (1.8 + rnd(i * 3.9) * 2.2) * W;
            const x = wrap(rnd(i * 5.1) * W * 2 - t * sp, W * 2 + len) - len;
            g.globalAlpha = 0.35 + mid * 0.55;
            g.fillStyle = i % 4 ? P[0] : P[1];
            const th = (1.5 + rnd(i * 6.6) * 4 + mid * 4) * u;
            g.beginPath();
            g.moveTo(x, y);
            g.lineTo(x + len, y - th / 2);
            g.lineTo(x + len, y + th / 2);
            g.closePath();
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('comic-shock', 'Shocked!', 'comic', ['#ffe14d', '#111111', '#ff2e63'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.55, 0.3);
        focusLines(g, W, H, t, { col: P[1], n: 120, rx: 0.33, ry: 0.4, fps: 14, w: 0.01 });
        // lightning bolts shaking in the top corners
        const bolt = (x, y, s, flip) => {
            g.save();
            g.translate(x + Math.sin(t * 40) * 3 * u, y);
            g.scale(flip ? -s : s, s);
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(34, 0);
            g.lineTo(18, 34);
            g.lineTo(36, 34);
            g.lineTo(4, 96);
            g.lineTo(12, 48);
            g.lineTo(-6, 48);
            g.closePath();
            g.fillStyle = P[0];
            g.fill();
            g.lineWidth = 4;
            g.strokeStyle = P[1];
            g.stroke();
            g.restore();
        };
        bolt(W * 0.08, H * 0.06, 1.5 * u, false);
        bolt(W * 0.92, H * 0.06, 1.5 * u, true);
        letters(g, '!!', W * 0.5, H * 0.1, 120 * u, { fill: P[2], stroke: P[1], rot: Math.sin(t * 30) * 0.03 });
    });

    frame('comic-pow', 'POW!', 'comic', ['#ffe14d', '#ff3b3b', '#ffffff', '#1d4ed8'], (g, W, H, t, P, u) => {
        halftone(g, 0, H, 420 * u, R.hexA(P[3], 0.55), 26 * u);
        halftone(g, W, 0, 420 * u, R.hexA(P[1], 0.5), 26 * u);
        bang(g, 'POW!', W * 0.17, H * 0.2, 120 * u, t, [P[0], P[1], P[2]], 3, -0.12);
    });

    frame('comic-boom', 'BOOM!', 'comic', ['#ff7a00', '#ffd23f', '#ffffff', '#111111'], (g, W, H, t, P, u) => {
        halftone(g, W, H, 460 * u, R.hexA(P[0], 0.5), 26 * u);
        // smoke puffs behind the bubble
        for (let i = 0; i < 6; i++) {
            const a = (i / 6) * TAU + t * 0.4;
            g.globalAlpha = 0.5;
            S.dot(g, W * 0.8 + Math.cos(a) * 150 * u, H * 0.24 + Math.sin(a) * 90 * u, (40 + 10 * Math.sin(t * 2 + i)) * u, '#9aa0a6');
        }
        g.globalAlpha = 1;
        bang(g, 'BOOM!', W * 0.8, H * 0.24, 130 * u, t, [P[0], P[1], P[2]], 11, 0.1);
    });

    frame('comic-wow', 'WOW!', 'comic', ['#22d3ee', '#ffe14d', '#ff2e63', '#ffffff'], (g, W, H, t, P, u) => {
        for (let i = 0; i < 12; i++) {
            const tw = Math.sin(t * 3 + i * 1.3);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = i % 2 ? P[1] : P[3];
            S.star4(g, W * (0.06 + rnd(i * 2.3) * 0.25), H * (0.08 + rnd(i * 4.1) * 0.84), (12 + 14 * tw) * u);
            g.fill();
        }
        g.globalAlpha = 1;
        bang(g, 'WOW!', W * 0.82, H * 0.78, 115 * u, t, [P[0], P[1], P[2]], 21, -0.08);
    });

    frame('comic-halftone', 'Pop art dots', 'comic', ['#ff2e63', '#1d4ed8', '#ffe14d', '#111111'], (g, W, H, t, P, u) => {
        halftone(g, 0, 0, 380 * u, R.hexA(P[0], 0.7), 24 * u);
        halftone(g, W, H, 380 * u, R.hexA(P[1], 0.7), 24 * u);
        halftone(g, W, 0, 240 * u, R.hexA(P[2], 0.8), 22 * u);
        halftone(g, 0, H, 240 * u, R.hexA(P[2], 0.8), 22 * u);
        g.lineWidth = 14 * u;
        g.strokeStyle = P[3];
        g.strokeRect(18 * u, 18 * u, W - 36 * u, H - 36 * u);
    });

    frame('comic-panel', 'Comic panel', 'comic', ['#111111', '#ffe98a', '#ffffff'], (g, W, H, t, P, u) => {
        const m = 22 * u;
        g.lineWidth = 16 * u;
        g.strokeStyle = P[0];
        g.strokeRect(m, m, W - 2 * m, H - 2 * m);
        g.lineWidth = 5 * u;
        g.strokeStyle = P[2];
        g.strokeRect(m - 12 * u, m - 12 * u, W - 2 * m + 24 * u, H - 2 * m + 24 * u);
        // the narrator's caption box, and a "later" one at the bottom right
        const cap = (text, x, y, right) => {
            g.save();
            g.font = R.font(900, 40 * u, FONT);
            ensureFont(FONT);
            const w = g.measureText(text).width + 44 * u, h = 70 * u;
            const x0 = right ? x - w : x;
            g.fillStyle = P[1];
            g.fillRect(x0, y, w, h);
            g.lineWidth = 6 * u;
            g.strokeStyle = P[0];
            g.strokeRect(x0, y, w, h);
            g.fillStyle = P[0];
            g.textBaseline = 'middle';
            g.fillText(text, x0 + 22 * u, y + h / 2 + 2 * u);
            g.restore();
        };
        cap('MEANWHILE…', m + 8 * u, m + 8 * u, false);
        if (wrap(t, 10) > 5) cap('LATER THAT DAY…', W - m - 8 * u, H - m - 78 * u, true);
    });

    frame('comic-gloom', 'Gloom lines', 'comic', ['#2b2f77', '#7c83db'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[0], 0.22);
        edgeFade(g, W, H, 'top', H * 0.55, P[0], 0.75);
        // the anime "so sad" lines hanging from the top, wavering a little
        for (let i = 0; i < 46; i++) {
            const x = (i + 0.5) / 46 * W + Math.sin(t * 0.8 + i) * 3 * u;
            const len = H * (0.18 + rnd(i * 3.3) * 0.32);
            g.globalAlpha = 0.45 + rnd(i * 1.9) * 0.4;
            g.strokeStyle = i % 3 ? P[0] : P[1];
            g.lineWidth = (2 + rnd(i * 5.1) * 4) * u;
            g.beginPath();
            g.moveTo(x, 0);
            g.lineTo(x, len);
            g.stroke();
        }
        g.globalAlpha = 1;
    });

    frame('comic-sparkle', 'Anime sparkles', 'comic', ['#ff8fd1', '#ffffff', '#ffd6f0', '#b58cff'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[2], 0.5, 0.35);
        // bubbles and four-point sparkles round the edges, twinkling
        for (let i = 0; i < 40; i++) {
            const side = i % 4;
            const along = rnd(i * 2.7);
            const inset = (30 + rnd(i * 5.5) * 170) * u;
            const x = side === 0 ? along * W : side === 1 ? W - inset : side === 2 ? along * W : inset;
            const y = side === 0 ? inset : side === 1 ? along * H : H - inset;
            const tw = 0.5 + 0.5 * Math.sin(t * (2 + rnd(i) * 2) + i);
            if (i % 3 === 0) {
                g.globalAlpha = 0.35 + 0.3 * tw;
                g.strokeStyle = P[1];
                g.lineWidth = 3 * u;
                S.circle(g, x, y, (10 + rnd(i * 7.7) * 26) * u);
                g.stroke();
            } else {
                g.globalAlpha = tw;
                g.fillStyle = i % 2 ? P[1] : P[0];
                S.star4(g, x, y, (8 + rnd(i * 3.1) * 22) * u * (0.6 + 0.4 * tw));
                g.fill();
            }
        }
        g.globalAlpha = 1;
    });

    frame('comic-anger', 'So angry', 'comic', ['#ff1f1f', '#ffffff', '#c1121f'], (g, W, H, t, P, u) => {
        const p = pulse(t, 2.2);
        vignette(g, W, H, P[2], 0.45 + 0.25 * p, 0.3);
        // the cross-shaped anger mark, throbbing
        const mark = (x, y, s) => {
            g.save();
            g.translate(x, y);
            g.scale(s, s);
            g.lineCap = 'round';
            for (let q = 0; q < 4; q++) {
                g.save();
                g.rotate(q * Math.PI / 2);
                g.beginPath();
                g.moveTo(7, -28);
                g.quadraticCurveTo(7, -7, 28, -7);
                g.strokeStyle = P[0];
                g.lineWidth = 9;
                g.stroke();
                g.restore();
            }
            g.restore();
        };
        mark(W * 0.88, H * 0.14, (2.3 + 0.35 * p) * u);
        mark(W * 0.12, H * 0.2, (1.6 + 0.25 * pulse(t, 2.2, 1.5)) * u);
        // steam puffing up from the bottom corners
        for (let i = 0; i < 10; i++) {
            const ph = wrap(t * 0.8 + i / 5, 2) / 2;
            const side = i % 2;
            const x = side ? W - (90 + ph * 60) * u : (90 + ph * 60) * u;
            const y = H - ph * 300 * u;
            g.globalAlpha = (1 - ph) * 0.75;
            S.dot(g, x, y, (26 + ph * 46) * u, P[1]);
        }
        g.globalAlpha = 1;
    });

    frame('comic-dizzy', 'Dizzy', 'comic', ['#ffd23f', '#ffffff', '#8b5cf6'], (g, W, H, t, P, u) => {
        // stars circling above the middle, as in a cartoon knock-out
        const cx = W / 2, cy = H * 0.14, rx = 220 * u, ry = 46 * u;
        for (let i = 0; i < 5; i++) {
            const a = t * 2.4 + (i / 5) * TAU;
            const z = Math.sin(a);
            g.globalAlpha = 0.55 + 0.45 * (z + 1) / 2;
            g.fillStyle = P[0];
            S.star(g, cx + Math.cos(a) * rx, cy + z * ry, (20 + 10 * (z + 1) / 2) * u, 5, 0.45, t * 3 + i);
            g.fill();
            g.lineWidth = 3 * u;
            g.strokeStyle = '#7a5200';
            g.stroke();
        }
        g.globalAlpha = 1;
        // spirals in the corners
        const spiral = (x, y, r, dir) => {
            g.beginPath();
            for (let k = 0; k <= 80; k++) {
                const a = dir * (k / 80) * TAU * 3 + t * 3 * dir;
                const rr2 = (k / 80) * r;
                const px = x + Math.cos(a) * rr2, py = y + Math.sin(a) * rr2;
                if (k) g.lineTo(px, py);
                else g.moveTo(px, py);
            }
            g.lineWidth = 6 * u;
            g.strokeStyle = P[2];
            g.stroke();
        };
        spiral(110 * u, H - 110 * u, 80 * u, 1);
        spiral(W - 110 * u, H - 110 * u, 80 * u, -1);
    });

    // ------------------------------------------------------------------
    // Funny worlds
    // ------------------------------------------------------------------

    /** Embers flying up from the bottom. */
    function embers(g, W, H, t, u, n, cols) {
        for (let i = 0; i < n; i++) {
            const [x, y] = rise(i + 40, t, W, H, 20 * u, (0.12 + rnd(i * 4.7) * 0.18) * H, 30 * u);
            g.globalAlpha = clamp((H - y) / (H * 0.2), 0, 1) * clamp(y / (H * 0.5), 0, 1) * (0.6 + 0.4 * Math.sin(t * 9 + i));
            S.dot(g, x, y, (2.5 + rnd(i * 2.1) * 4) * u, cols[i % cols.length]);
        }
        g.globalAlpha = 1;
    }
    /** A wooden sign hanging from two strings at the top, swaying. */
    function hangingSign(g, W, text, y, px, t, u, wood, ink, edge) {
        g.save();
        g.font = R.font(900, px, FONT);
        ensureFont(FONT);
        const w = g.measureText(text).width + px * 1.4, h = px * 1.6;
        g.translate(W / 2, 0);
        g.rotate(Math.sin(t * 1.3) * 0.03);
        g.strokeStyle = edge;
        g.lineWidth = 3 * u;
        g.beginPath();
        g.moveTo(-w * 0.35, 0);
        g.lineTo(-w * 0.35, y);
        g.moveTo(w * 0.35, 0);
        g.lineTo(w * 0.35, y);
        g.stroke();
        rr(g, -w / 2, y, w, h, 10 * u);
        g.fillStyle = wood;
        g.fill();
        g.lineWidth = 5 * u;
        g.stroke();
        g.fillStyle = ink;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(text, 0, y + h / 2 + px * 0.05);
        g.restore();
    }

    frame('hell', 'Hell', 'worlds', ['#ff2a00', '#ff8c00', '#ffe066', '#3a0000'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.7, 0.25);
        tint(g, W, H, P[0], 0.16);
        onEdge(g, W, H, 'bottom', (len) => flames(g, len, 200 * u, t, u, [P[0], P[1], P[2]], 1));
        onEdge(g, W, H, 'left', (len) => flames(g, len, 150 * u, t + 3, u, [P[0], P[1], P[2]], 7));
        onEdge(g, W, H, 'right', (len) => flames(g, len, 150 * u, t + 6, u, [P[0], P[1], P[2]], 13));
        embers(g, W, H, t, u, 36, [P[2], P[1], '#ffffff']);
        hangingSign(g, W, 'WELCOME TO HELL', 36 * u, 56 * u, t, u, '#2b0b05', P[1], '#120402');
    });

    frame('heaven', 'Heaven', 'worlds', ['#fff7d6', '#ffd76a', '#ffffff', '#cfe8ff'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.55, 0.35);
        // golden light pouring down from the top
        g.save();
        g.globalAlpha = 0.35;
        const rg = g.createRadialGradient(W / 2, -H * 0.1, 0, W / 2, -H * 0.1, H * 1.2);
        rg.addColorStop(0, R.hexA(P[1], 0.9));
        rg.addColorStop(1, R.hexA(P[1], 0));
        rays(g, W / 2, -H * 0.1, 18, 0, H * 1.3, Math.PI / 2 + Math.sin(t * 0.3) * 0.08, rg);
        g.restore();
        // a halo floating at the top
        g.save();
        g.translate(W / 2, H * 0.08 + Math.sin(t * 1.6) * 8 * u);
        g.scale(1, 0.28);
        g.lineWidth = 26 * u;
        g.strokeStyle = R.hexA(P[1], 0.35);
        S.circle(g, 0, 0, 120 * u);
        g.stroke();
        g.lineWidth = 12 * u;
        g.strokeStyle = P[1];
        S.circle(g, 0, 0, 120 * u);
        g.stroke();
        g.restore();
        // clouds along the bottom and in the bottom corners, drifting
        const n = Math.ceil(W / (260 * u)) + 2;
        for (let i = 0; i < n; i++) {
            const x = wrap(i * 260 * u + t * 12 * u, n * 260 * u) - 130 * u;
            cloud(g, x, H - 30 * u + Math.sin(t + i) * 6 * u, (110 + rnd(i * 3.1) * 40) * u, P[2], P[3]);
        }
        cloud(g, 60 * u, H * 0.55, 130 * u, P[2], P[3]);
        cloud(g, W - 60 * u, H * 0.6, 140 * u, P[2], P[3]);
        // sparkles
        for (let i = 0; i < 18; i++) {
            const tw = Math.sin(t * 2.2 + i * 1.7);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = i % 2 ? P[1] : '#ffffff';
            S.star4(g, rnd(i * 4.3) * W, rnd(i * 8.9) * H * 0.7, (8 + 10 * tw) * u);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('heaven-gates', 'Pearly gates', 'worlds', ['#ffffff', '#ffd76a', '#dfe9f5'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#fffaf0', 0.5, 0.35);
        const gate = (x0, dir) => {
            const w = Math.min(W * 0.17, 300 * u);
            g.save();
            g.translate(x0, 0);
            g.scale(dir, 1);
            // the post and its golden ball
            g.fillStyle = S.lin(g, 0, 0, 60 * u, 0, ['#ffffff', P[2], '#ffffff']);
            g.fillRect(0, H * 0.12, 60 * u, H);
            S.dot(g, 30 * u, H * 0.1, 36 * u, P[1]);
            // bars with spear tips, under an arch
            g.strokeStyle = P[0];
            g.lineWidth = 9 * u;
            for (let i = 1; i <= 4; i++) {
                const x = 60 * u + (i / 4.5) * w;
                const top = H * 0.2 + Math.sin((i / 4.5) * Math.PI * 0.5) * 60 * u;
                g.beginPath();
                g.moveTo(x, H);
                g.lineTo(x, top);
                g.stroke();
                g.fillStyle = P[1];
                g.beginPath();
                g.moveTo(x, top - 30 * u);
                g.lineTo(x + 12 * u, top + 4 * u);
                g.lineTo(x - 12 * u, top + 4 * u);
                g.closePath();
                g.fill();
            }
            g.lineWidth = 7 * u;
            g.beginPath();
            g.moveTo(60 * u, H * 0.42);
            g.quadraticCurveTo(60 * u + w * 0.5, H * 0.38, 60 * u + w, H * 0.48);
            g.stroke();
            g.restore();
        };
        gate(0, 1);
        gate(W, -1);
        for (let i = 0; i < Math.ceil(W / (240 * u)) + 1; i++) cloud(g, i * 240 * u, H - 10 * u + Math.sin(t * 0.8 + i) * 5 * u, 120 * u, '#ffffff', P[2]);
    });

    frame('underwater', 'Under the sea', 'worlds', ['#0e7490', '#22d3ee', '#16a34a', '#f97316'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[0], 0.25);
        edgeFade(g, W, H, 'bottom', H * 0.4, '#043b4a', 0.6);
        // light ripples from the surface
        g.globalAlpha = 0.18;
        g.strokeStyle = '#ffffff';
        g.lineWidth = 6 * u;
        for (let i = 0; i < 7; i++) {
            g.beginPath();
            for (let x = 0; x <= W; x += 40 * u) {
                const y = 30 * u + i * 34 * u + Math.sin(x / (120 * u) + t * 1.4 + i) * 10 * u;
                if (x) g.lineTo(x, y);
                else g.moveTo(x, y);
            }
            g.stroke();
        }
        g.globalAlpha = 1;
        // seaweed swaying in the bottom corners
        const weed = (x, h, ph) => {
            g.strokeStyle = P[2];
            g.lineWidth = 16 * u;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(x, H);
            for (let k = 1; k <= 12; k++) {
                const y = H - (k / 12) * h;
                g.lineTo(x + Math.sin(t * 1.5 + k * 0.6 + ph) * 22 * u * (k / 12), y);
            }
            g.stroke();
        };
        [0.03, 0.07, 0.11, 0.89, 0.93, 0.97].forEach((fx, i) => weed(fx * W, (220 + rnd(i * 3.3) * 180) * u, i));
        // fish swimming across
        for (let i = 0; i < 4; i++) {
            const dir = i % 2 ? -1 : 1;
            const span = W + 300 * u;
            const x = dir > 0 ? wrap(t * (90 + i * 30) * u + i * 500 * u, span) - 150 * u : W + 150 * u - wrap(t * (80 + i * 25) * u + i * 400 * u, span);
            const y = H * (0.18 + rnd(i * 5.7) * 0.6) + Math.sin(t * 2 + i) * 14 * u;
            const s = (30 + rnd(i * 2.2) * 20) * u;
            g.save();
            g.translate(x, y);
            g.scale(dir, 1);
            g.fillStyle = i % 2 ? P[3] : '#facc15';
            g.beginPath();
            g.ellipse(0, 0, s, s * 0.55, 0, 0, TAU);
            g.fill();
            g.beginPath();
            g.moveTo(-s * 0.8, 0);
            g.lineTo(-s * 1.5, -s * 0.5 + Math.sin(t * 10 + i) * s * 0.15);
            g.lineTo(-s * 1.5, s * 0.5 + Math.sin(t * 10 + i) * s * 0.15);
            g.closePath();
            g.fill();
            S.dot(g, s * 0.45, -s * 0.12, s * 0.12, '#111111');
            g.restore();
        }
        // bubbles
        for (let i = 0; i < 26; i++) {
            const [x, y] = rise(i, t, W, H, 30 * u, (0.06 + rnd(i * 4.4) * 0.08) * H, 14 * u);
            g.globalAlpha = 0.6;
            g.strokeStyle = '#e0faff';
            g.lineWidth = 2.5 * u;
            S.circle(g, x, y, (5 + rnd(i * 2.9) * 12) * u);
            g.stroke();
        }
        g.globalAlpha = 1;
    });

    frame('space', 'Outer space', 'worlds', ['#0b0820', '#f59e0b', '#a78bfa', '#ef4444'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.85, 0.3);
        for (let i = 0; i < 90; i++) {
            const x = rnd(i * 3.7) * W, y = rnd(i * 9.1) * H;
            const mid = Math.hypot(x / W - 0.5, y / H - 0.5);
            if (mid < 0.28) continue;
            g.globalAlpha = 0.4 + 0.6 * pulse(t, 0.3 + rnd(i) * 0.8, i);
            S.dot(g, x, y, (1 + rnd(i * 5.5) * 2.4) * u, '#ffffff');
        }
        g.globalAlpha = 1;
        // a ringed planet in the top right
        const px = W - 170 * u, py = 160 * u, pr = 90 * u;
        g.fillStyle = S.lin(g, px - pr, py - pr, px + pr, py + pr, [P[1], '#b45309']);
        S.circle(g, px, py, pr);
        g.fill();
        g.save();
        g.translate(px, py);
        g.rotate(-0.35);
        g.scale(1, 0.28);
        g.lineWidth = 16 * u;
        g.strokeStyle = R.hexA(P[2], 0.9);
        g.beginPath();
        g.arc(0, 0, pr * 1.6, 0, Math.PI);
        g.stroke();
        g.restore();
        // a little rocket crossing now and then
        const T = 9, p = wrap(t, T) / T;
        if (p < 0.5) {
            const q = p / 0.5;
            const x = -120 * u + q * (W + 240 * u), y = H * 0.85 - q * H * 0.35;
            g.save();
            g.translate(x, y);
            g.rotate(-0.33);
            g.fillStyle = '#e5e7eb';
            g.beginPath();
            g.moveTo(60 * u, 0);
            g.quadraticCurveTo(20 * u, -22 * u, -40 * u, -18 * u);
            g.lineTo(-40 * u, 18 * u);
            g.quadraticCurveTo(20 * u, 22 * u, 60 * u, 0);
            g.fill();
            S.dot(g, 18 * u, 0, 8 * u, '#38bdf8');
            g.translate(-40 * u, 0);
            g.rotate(-Math.PI / 2);
            S.flame(g, 0, 0, 14 * u, (34 + 10 * Math.sin(t * 30)) * u);
            g.restore();
        }
    });

    frame('jail', 'Behind bars', 'worlds', ['#4b5563', '#9ca3af', '#1f2937'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#000000', 0.55, 0.3);
        const n = Math.max(6, Math.round(W / (170 * u)));
        const bw = 26 * u;
        for (let i = 0; i < n; i++) {
            const x = ((i + 0.5) / n) * W - bw / 2;
            g.fillStyle = 'rgba(0,0,0,.35)';
            g.fillRect(x + 12 * u, 0, bw, H);
            g.fillStyle = S.lin(g, x, 0, x + bw, 0, [P[2], P[1], P[0]]);
            g.fillRect(x, 0, bw, H);
        }
        for (const y of [H * 0.08, H * 0.92]) {
            g.fillStyle = S.lin(g, 0, y - 18 * u, 0, y + 18 * u, [P[1], P[0], P[2]]);
            g.fillRect(0, y - 18 * u, W, 36 * u);
        }
        plate(g, 'JAIL', W - 150 * u, H * 0.08, 52 * u, { bg: '#facc15', fg: '#111111', stroke: '#111111' });
    });

    frame('wanted', 'Wanted poster', 'worlds', ['#e8d3a3', '#6b4423', '#2a1a0e', '#b91c1c'], (g, W, H, t, P, u) => {
        const b = 90 * u;
        // the paper border, burnt at the edges, with a clear window in the middle
        g.beginPath();
        g.rect(0, 0, W, H);
        g.rect(b, b * 1.9, W - 2 * b, H - b * 3.4);
        g.fillStyle = P[0];
        g.fill('evenodd');
        vignette(g, W, H, P[1], 0.55, 0.42);
        g.lineWidth = 6 * u;
        g.strokeStyle = P[2];
        g.strokeRect(b, b * 1.9, W - 2 * b, H - b * 3.4);
        letters(g, 'WANTED', W / 2, b, 110 * u, { fill: P[2], stroke: P[0], shadow: false, sw: 0, font: FONT });
        letters(g, 'REWARD ₱1,000,000', W / 2, H - b * 0.75, 58 * u, { fill: P[3], stroke: P[0], shadow: false, sw: 0 });
        for (const [x, y] of [[30, 30], [W / u - 30, 30], [30, H / u - 30], [W / u - 30, H / u - 30]]) S.dot(g, x * u, y * u, 9 * u, '#555555');
    });

    frame('jungle', 'Jungle', 'worlds', ['#166534', '#22c55e', '#84cc16', '#14532d'], (g, W, H, t, P, u) => {
        edgeFade(g, W, H, 'top', H * 0.3, P[3], 0.5);
        const bigLeaf = (x, y, len, a, col) => {
            g.save();
            g.translate(x, y);
            g.rotate(a + Math.sin(t * 1.2 + x) * 0.04);
            g.fillStyle = col;
            g.beginPath();
            g.moveTo(0, 0);
            g.quadraticCurveTo(len * 0.5, -len * 0.32, len, 0);
            g.quadraticCurveTo(len * 0.5, len * 0.32, 0, 0);
            g.fill();
            g.strokeStyle = 'rgba(0,0,0,.25)';
            g.lineWidth = 3 * u;
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(len * 0.95, 0);
            g.stroke();
            g.restore();
        };
        const corners = [[0, 0, 0.2], [W, 0, Math.PI - 0.2], [0, H, -0.5], [W, H, Math.PI + 0.5]];
        corners.forEach(([x, y, a], c) => {
            for (let i = 0; i < 6; i++) bigLeaf(x, y, (220 + rnd(c * 9 + i) * 140) * u, a + (i - 2.5) * 0.28 * (c % 2 ? -1 : 1), [P[0], P[1], P[2]][i % 3]);
        });
        // vines hanging from the top
        for (let i = 0; i < 5; i++) {
            const x = W * (0.2 + i * 0.15);
            const len = H * (0.18 + rnd(i * 3.1) * 0.2);
            g.strokeStyle = P[3];
            g.lineWidth = 6 * u;
            g.beginPath();
            g.moveTo(x, 0);
            for (let k = 1; k <= 10; k++) g.lineTo(x + Math.sin(t * 1.1 + k * 0.5 + i) * 10 * u * (k / 10), (k / 10) * len);
            g.stroke();
            g.fillStyle = P[1];
            for (let k = 2; k <= 10; k += 2) {
                S.leaf(g, x + Math.sin(t * 1.1 + k * 0.5 + i) * 10 * u * (k / 10), (k / 10) * len, 34 * u, 16 * u, k % 4 ? 0.6 : 2.5);
                g.fill();
            }
        }
    });

    frame('haunted', 'Haunted', 'worlds', ['#1e1033', '#a3e635', '#f5f5f5', '#6b21a8'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.75, 0.28);
        // green fog rolling along the bottom
        for (let i = 0; i < 9; i++) {
            const x = wrap(i * W / 6 + t * 25 * u * (i % 2 ? 1 : -1), W + 400 * u) - 200 * u;
            g.globalAlpha = 0.22;
            S.glow(g, x, H - 20 * u, (220 + rnd(i) * 120) * u, P[1], 0.8);
        }
        g.globalAlpha = 1;
        // ghosts drifting up and down at the sides
        const ghost = (x, y, s, ph) => {
            g.save();
            g.translate(x, y + Math.sin(t * 1.4 + ph) * 18 * u);
            g.globalAlpha = 0.85;
            g.fillStyle = P[2];
            g.beginPath();
            g.arc(0, 0, s, Math.PI, 0);
            g.lineTo(s, s * 1.3);
            for (let k = 0; k <= 3; k++) g.quadraticCurveTo(s - (k + 0.5) * s * 0.5, s * (1.3 + (k % 2 ? 0.25 : -0.05) + Math.sin(t * 5 + k) * 0.08), s - (k + 1) * s * 0.5, s * 1.3);
            g.closePath();
            g.fill();
            S.dot(g, -s * 0.35, -s * 0.1, s * 0.16, '#111111');
            S.dot(g, s * 0.35, -s * 0.1, s * 0.16, '#111111');
            g.beginPath();
            g.ellipse(0, s * 0.35, s * 0.16, s * 0.24, 0, 0, TAU);
            g.fillStyle = '#111111';
            g.fill();
            g.restore();
        };
        ghost(W * 0.08, H * 0.35, 50 * u, 0);
        ghost(W * 0.92, H * 0.5, 60 * u, 2);
        ghost(W * 0.82, H * 0.15, 36 * u, 4);
        // cobwebs in the top corners
        const web = (x, y, dir) => {
            g.strokeStyle = 'rgba(255,255,255,.5)';
            g.lineWidth = 2 * u;
            for (let k = 0; k <= 5; k++) {
                const a = (k / 5) * Math.PI / 2;
                g.beginPath();
                g.moveTo(x, y);
                g.lineTo(x + dir * Math.cos(a) * 220 * u, y + Math.sin(a) * 220 * u);
                g.stroke();
            }
            for (let r = 50; r <= 200; r += 50) {
                g.beginPath();
                for (let k = 0; k <= 5; k++) {
                    const a = (k / 5) * Math.PI / 2;
                    const px = x + dir * Math.cos(a) * r * u, py = y + Math.sin(a) * r * u;
                    if (k) g.quadraticCurveTo(x + dir * Math.cos(a - 0.15) * r * 0.85 * u, y + Math.sin(a - 0.15) * r * 0.85 * u, px, py);
                    else g.moveTo(px, py);
                }
                g.stroke();
            }
        };
        web(0, 0, 1);
        web(W, 0, -1);
    });

    frame('disco', 'Disco', 'worlds', ['#ff2bd6', '#22d3ee', '#facc15', '#a3e635'], (g, W, H, t, P, u) => {
        tint(g, W, H, '#1a0533', 0.25);
        // light spots sweeping round the room
        for (let i = 0; i < 9; i++) {
            const a = t * (0.5 + rnd(i) * 0.6) + i * 2.1;
            const x = W / 2 + Math.cos(a) * W * 0.45, y = H * 0.55 + Math.sin(a * 1.3) * H * 0.42;
            g.globalAlpha = 0.28;
            S.glow(g, x, y, (90 + rnd(i * 3.3) * 80) * u, P[i % 4], 0.9);
        }
        g.globalAlpha = 1;
        // the mirror ball turning at the top
        const bx = W / 2, by = 110 * u, br = 70 * u;
        g.strokeStyle = '#d1d5db';
        g.lineWidth = 3 * u;
        g.beginPath();
        g.moveTo(bx, 0);
        g.lineTo(bx, by - br);
        g.stroke();
        g.save();
        S.circle(g, bx, by, br);
        g.clip();
        g.fillStyle = '#9ca3af';
        g.fillRect(bx - br, by - br, br * 2, br * 2);
        const tile = 14 * u;
        for (let yy = -br; yy < br; yy += tile) {
            for (let xx = -br; xx < br; xx += tile) {
                const k = rnd(Math.floor((xx + t * 40 * u) / tile) * 7.1 + Math.floor(yy / tile) * 3.3);
                g.fillStyle = k > 0.8 ? '#ffffff' : k > 0.5 ? '#e5e7eb' : '#6b7280';
                g.fillRect(bx + xx + 1, by + yy + 1, tile - 2, tile - 2);
            }
        }
        g.restore();
        for (let i = 0; i < 6; i++) {
            const tw = Math.sin(t * 6 + i * 2);
            if (tw <= 0.3) continue;
            g.globalAlpha = tw;
            g.fillStyle = '#ffffff';
            S.star4(g, bx + Math.cos(i) * br * 0.8, by + Math.sin(i * 2) * br * 0.7, 16 * u * tw);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('raincloud', 'My own rain cloud', 'worlds', ['#6b7280', '#4b5563', '#93c5fd'], (g, W, H, t, P, u) => {
        tint(g, W, H, '#1e293b', 0.25);
        const cx = W / 2 + Math.sin(t * 0.5) * 30 * u, cy = 90 * u;
        // the rain falls in a column under the cloud
        g.strokeStyle = R.hexA(P[2], 0.8);
        g.lineWidth = 3 * u;
        g.beginPath();
        for (let i = 0; i < 60; i++) {
            const x = cx + (rnd(i * 2.3) - 0.5) * 300 * u;
            const y = wrap(rnd(i * 5.1) * H + t * H * 1.1, H) + cy;
            g.moveTo(x, y);
            g.lineTo(x - 4 * u, y + 30 * u);
        }
        g.stroke();
        cloud(g, cx, cy, 140 * u, P[0], P[1]);
    });

    frame('dream', 'Dreamy', 'worlds', ['#ffffff', '#c4b5fd', '#fde68a'], (g, W, H, t, P, u) => {
        // a scalloped cloud border, like a dream bubble, with a soft glow inside
        vignette(g, W, H, P[1], 0.55, 0.3);
        const r = 70 * u;
        const ring = [];
        for (let x = 0; x <= W; x += r * 1.3) ring.push([x, 0], [x, H]);
        for (let y = 0; y <= H; y += r * 1.3) ring.push([0, y], [W, y]);
        g.fillStyle = P[0];
        g.beginPath();
        ring.forEach(([x, y], i) => {
            const rr2 = r * (0.9 + 0.25 * Math.sin(t * 1.2 + i));
            g.moveTo(x + rr2, y);
            g.arc(x, y, rr2, 0, TAU);
        });
        g.fill();
        for (let i = 0; i < 14; i++) {
            const tw = Math.sin(t * 1.8 + i * 1.3);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = i % 2 ? P[2] : P[1];
            S.star(g, (0.1 + rnd(i * 3.7) * 0.8) * W, (0.12 + rnd(i * 5.9) * 0.2) * H, (8 + 8 * tw) * u, 5, 0.45, 0);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('desert', 'Desert heat', 'worlds', ['#f59e0b', '#fde047', '#15803d', '#c2410c'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[0], 0.14);
        vignette(g, W, H, P[3], 0.4, 0.4);
        S.glow(g, W - 150 * u, 140 * u, 200 * u, P[1], 0.8);
        S.dot(g, W - 150 * u, 140 * u, 70 * u, P[1]);
        // heat shimmer lines rising
        g.strokeStyle = 'rgba(255,255,255,.35)';
        g.lineWidth = 3 * u;
        for (let i = 0; i < 8; i++) {
            const x = rnd(i * 3.3) * W;
            g.beginPath();
            for (let k = 0; k <= 10; k++) {
                const y = H - (k / 10) * H * 0.35 - wrap(t * 60 * u, 40 * u);
                const xx = x + Math.sin(k * 1.2 + t * 4 + i) * 8 * u;
                if (k) g.lineTo(xx, y);
                else g.moveTo(xx, y);
            }
            g.stroke();
        }
        const cactus = (x, h) => {
            g.fillStyle = P[2];
            rr(g, x - 22 * u, H - h, 44 * u, h + 10 * u, 22 * u);
            g.fill();
            rr(g, x - 70 * u, H - h * 0.7, 30 * u, h * 0.35, 15 * u);
            g.fill();
            rr(g, x - 70 * u, H - h * 0.45, 60 * u, 26 * u, 13 * u);
            g.fill();
            rr(g, x + 40 * u, H - h * 0.85, 30 * u, h * 0.4, 15 * u);
            g.fill();
            rr(g, x + 10 * u, H - h * 0.55, 60 * u, 26 * u, 13 * u);
            g.fill();
        };
        cactus(110 * u, 260 * u);
        cactus(W - 120 * u, 200 * u);
    });

    frame('royal', 'Royal court', 'worlds', ['#7f1d1d', '#d4af37', '#fde68a', '#450a0a'], (g, W, H, t, P, u) => {
        // velvet curtains tied back at the sides, a gold border and a crown
        const curtain = (dir) => {
            g.save();
            if (dir < 0) {
                g.translate(W, 0);
                g.scale(-1, 1);
            }
            const w = Math.min(W * 0.16, 260 * u);
            g.fillStyle = S.lin(g, 0, 0, w, 0, [P[3], P[0], R.shade(P[0], 1.3), P[0]]);
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(w, 0);
            g.quadraticCurveTo(w * 0.35, H * 0.45, w * 0.55, H * 0.62);
            g.quadraticCurveTo(w * 0.2, H * 0.8, w * 0.45, H);
            g.lineTo(0, H);
            g.closePath();
            g.fill();
            g.fillStyle = P[1];
            rr(g, w * 0.3, H * 0.6, w * 0.5, 22 * u, 11 * u);
            g.fill();
            g.restore();
        };
        curtain(1);
        curtain(-1);
        g.strokeStyle = P[1];
        g.lineWidth = 8 * u;
        g.strokeRect(14 * u, 14 * u, W - 28 * u, H - 28 * u);
        g.lineWidth = 2 * u;
        g.strokeRect(28 * u, 28 * u, W - 56 * u, H - 56 * u);
        // the crown
        const cx = W / 2, cy = 80 * u, s = 70 * u;
        g.fillStyle = S.lin(g, 0, cy - s, 0, cy + s * 0.5, [P[2], P[1]]);
        g.beginPath();
        g.moveTo(cx - s, cy + s * 0.5);
        g.lineTo(cx - s, cy - s * 0.3);
        g.lineTo(cx - s * 0.5, cy + s * 0.05);
        g.lineTo(cx, cy - s * 0.6);
        g.lineTo(cx + s * 0.5, cy + s * 0.05);
        g.lineTo(cx + s, cy - s * 0.3);
        g.lineTo(cx + s, cy + s * 0.5);
        g.closePath();
        g.fill();
        for (const [dx, col] of [[-0.5, '#dc2626'], [0, '#2563eb'], [0.5, '#16a34a']]) S.dot(g, cx + dx * s, cy + s * 0.25, 8 * u, col);
        const tw = Math.sin(t * 3);
        if (tw > 0) {
            g.globalAlpha = tw;
            g.fillStyle = '#ffffff';
            S.star4(g, cx + s * 0.8, cy - s * 0.4, 14 * u * tw);
            g.fill();
            g.globalAlpha = 1;
        }
    });

    frame('zombie', 'Zombie hands', 'worlds', ['#65a30d', '#3f6212', '#a3e635', '#1a2e05'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.6, 0.3);
        edgeFade(g, W, H, 'bottom', H * 0.25, P[2], 0.25);
        const hand = (x, s, ph) => {
            const up = 0.5 + 0.5 * Math.sin(t * 1.2 + ph);
            g.save();
            g.translate(x, H + 20 * u - up * 60 * u);
            g.rotate(Math.sin(t * 2 + ph) * 0.12);
            g.scale(s, s);
            g.fillStyle = P[0];
            g.strokeStyle = P[1];
            g.lineWidth = 4;
            rr(g, -26, -150, 52, 160, 18);
            g.fill();
            g.stroke();
            const fingers = [[-26, -150, 12, 60, -0.25], [-10, -165, 12, 70, -0.08], [6, -165, 12, 68, 0.08], [20, -150, 12, 56, 0.28]];
            for (const [fx, fy, fw, fh, a] of fingers) {
                g.save();
                g.translate(fx + fw / 2, fy + 10);
                g.rotate(a + Math.sin(t * 4 + ph + fx) * 0.1);
                rr(g, -fw / 2, -fh, fw, fh, fw / 2);
                g.fill();
                g.stroke();
                g.restore();
            }
            g.restore();
        };
        // the dirt they dig out of, along the bottom
        g.fillStyle = '#3b2a1a';
        g.beginPath();
        g.moveTo(0, H);
        for (let x = 0; x <= W; x += 60 * u) g.lineTo(x, H - (18 + 22 * rnd(x / u)) * u);
        g.lineTo(W, H);
        g.closePath();
        g.fill();
        hand(W * 0.1, 1.4 * u, 0);
        hand(W * 0.24, 1.1 * u, 1.7);
        hand(W * 0.78, 1.2 * u, 3.1);
        hand(W * 0.92, 1.45 * u, 4.4);
        for (const x of [W * 0.1, W * 0.24, W * 0.78, W * 0.92]) {
            g.fillStyle = '#4a3420';
            g.beginPath();
            g.ellipse(x, H, 110 * u, 44 * u, 0, Math.PI, 0);
            g.fill();
        }
    });

    frame('ufo', 'UFO beam', 'worlds', ['#a3e635', '#94a3b8', '#22d3ee', '#0f172a'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.6, 0.3);
        const x = W / 2 + Math.sin(t * 0.7) * 40 * u, y = 90 * u + Math.sin(t * 1.9) * 8 * u;
        // the beam of light down the middle
        g.save();
        g.globalAlpha = 0.22 + 0.06 * Math.sin(t * 8);
        g.fillStyle = S.lin(g, 0, y, 0, H, [R.hexA(P[0], 0.9), R.hexA(P[0], 0.15)]);
        g.beginPath();
        g.moveTo(x - 60 * u, y + 20 * u);
        g.lineTo(x + 60 * u, y + 20 * u);
        g.lineTo(x + W * 0.28, H);
        g.lineTo(x - W * 0.28, H);
        g.closePath();
        g.fill();
        g.restore();
        // the saucer
        g.fillStyle = R.hexA(P[2], 0.8);
        g.beginPath();
        g.ellipse(x, y - 14 * u, 60 * u, 46 * u, 0, Math.PI, 0);
        g.fill();
        g.fillStyle = S.lin(g, 0, y - 20 * u, 0, y + 30 * u, ['#e2e8f0', P[1]]);
        g.beginPath();
        g.ellipse(x, y + 8 * u, 150 * u, 36 * u, 0, 0, TAU);
        g.fill();
        for (let i = 0; i < 7; i++) S.dot(g, x + (i - 3) * 38 * u, y + 12 * u, 7 * u, blink(t + i * 0.12, 0.84) ? P[0] : '#fde047');
    });

    // ------------------------------------------------------------------
    // Game show & TV
    // ------------------------------------------------------------------

    /** Light bulbs all round the edge, chasing (every third one lit, moving). */
    function bulbBorder(g, W, H, t, u, inset, gap, cols, speed) {
        const pts = [];
        const nx = Math.max(4, Math.round((W - 2 * inset) / gap)), ny = Math.max(3, Math.round((H - 2 * inset) / gap));
        for (let i = 0; i < nx; i++) pts.push([inset + (i / nx) * (W - 2 * inset), inset]);
        for (let i = 0; i < ny; i++) pts.push([W - inset, inset + (i / ny) * (H - 2 * inset)]);
        for (let i = 0; i < nx; i++) pts.push([W - inset - (i / nx) * (W - 2 * inset), H - inset]);
        for (let i = 0; i < ny; i++) pts.push([inset, H - inset - (i / ny) * (H - 2 * inset)]);
        const step = Math.floor(t * (speed || 8));
        pts.forEach(([x, y], i) => S.bulb(g, x, y, 9 * u, cols[i % cols.length], (i + step) % 3 === 0 ? 1 : 0.15));
    }

    frame('curtains', 'Red curtains', 'show', ['#b91c1c', '#7f1d1d', '#d4af37'], (g, W, H, t, P, u) => {
        // closed at first, then they open to the sides and sway a little
        const open = ease.inOut(clamp(t / 1.2, 0, 1));
        const side = Math.min(W * 0.13, 220 * u);
        const cw = W / 2 + 4 * u - open * (W / 2 + 4 * u - side);
        const drape = (dir) => {
            g.save();
            if (dir < 0) {
                g.translate(W, 0);
                g.scale(-1, 1);
            }
            const folds = 6;
            for (let i = 0; i < folds; i++) {
                const x0 = (i / folds) * cw, x1 = ((i + 1) / folds) * cw + 1;
                const sw = Math.sin(t * 1.3 + i * 0.7) * 6 * u;
                g.fillStyle = S.lin(g, x0, 0, x1, 0, [P[1], P[0], R.shade(P[0], 1.3), P[0], P[1]]);
                g.beginPath();
                g.moveTo(x0, 0);
                g.lineTo(x1, 0);
                g.quadraticCurveTo(x1 + sw, H * 0.5, x1 + sw * 1.6, H);
                g.lineTo(x0 + sw * 1.6, H);
                g.quadraticCurveTo(x0 + sw, H * 0.5, x0, 0);
                g.fill();
            }
            g.restore();
        };
        drape(1);
        drape(-1);
        // the pelmet along the top, scalloped, with a gold trim
        const vh = 64 * u, sc = Math.max(4, Math.round(W / (190 * u)));
        const scallops = () => {
            g.moveTo(W, vh);
            for (let i = sc; i > 0; i--) g.quadraticCurveTo(((i - 0.5) / sc) * W, vh * 1.7, ((i - 1) / sc) * W, vh);
        };
        g.fillStyle = S.lin(g, 0, 0, 0, vh * 1.4, [P[1], P[0]]);
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(W, 0);
        scallops();
        g.closePath();
        g.fill();
        g.strokeStyle = P[2];
        g.lineWidth = 7 * u;
        g.beginPath();
        scallops();
        g.stroke();
    });

    frame('spotlight', 'Spotlight', 'show', ['#000000', '#fff6d5'], (g, W, H, t, P, u) => {
        const x = W / 2 + Math.sin(t * 0.55) * W * 0.07, y = H * 0.5 + Math.sin(t * 0.8) * H * 0.04;
        const r = Math.min(W, H) * 0.46;
        // a beam from the top, then dark everywhere outside the round light
        g.save();
        g.globalAlpha = 0.16;
        g.fillStyle = S.lin(g, 0, 0, 0, y, [P[1], R.hexA(P[1], 0)]);
        g.beginPath();
        g.moveTo(W / 2 - 40 * u, 0);
        g.lineTo(W / 2 + 40 * u, 0);
        g.lineTo(x + r * 0.9, y);
        g.lineTo(x - r * 0.9, y);
        g.closePath();
        g.fill();
        g.restore();
        g.save();
        g.translate(x, y);
        g.scale(W > H ? 1.15 : 0.85, 1);
        const gr = g.createRadialGradient(0, 0, r * 0.72, 0, 0, r * 1.25);
        gr.addColorStop(0, R.hexA(P[0], 0));
        gr.addColorStop(1, R.hexA(P[0], 0.82));
        g.fillStyle = gr;
        g.fillRect(-W * 2, -H * 2, W * 4, H * 4);
        g.restore();
    });

    frame('winner', 'Winner!', 'show', ['#f5c542', '#fff4c2', '#b45309', '#e11d48'], (g, W, H, t, P, u) => {
        // golden rays turning behind the edges
        g.save();
        g.globalAlpha = 0.22;
        rays(g, W / 2, H / 2, 24, Math.min(W, H) * 0.45, Math.hypot(W, H), t * 0.15, P[0]);
        g.restore();
        vignette(g, W, H, P[2], 0.45, 0.35);
        // falling gold confetti
        for (let i = 0; i < 46; i++) {
            const [x, y] = fall(i, t, W, H, 30 * u, (0.12 + rnd(i * 6.1) * 0.12) * H, 30 * u);
            g.save();
            g.translate(x, y);
            g.rotate(t * (2 + rnd(i) * 3) + i);
            g.scale(1, Math.abs(Math.cos(t * 3 + i)));
            g.fillStyle = [P[0], P[1], P[3], '#ffffff'][i % 4];
            g.fillRect(-9 * u, -5 * u, 18 * u, 10 * u);
            g.restore();
        }
        // a ribbon banner across the top saying WINNER!
        const bw = Math.min(W * 0.62, 760 * u), bh = 110 * u, by = 40 * u, bx = W / 2 - bw / 2;
        const k = ease.back(clamp(t / 0.6, 0, 1));
        g.save();
        g.translate(W / 2, by + bh / 2);
        g.scale(k, k);
        g.translate(-W / 2, -(by + bh / 2));
        g.fillStyle = R.shade(P[3], 0.7);
        for (const dir of [-1, 1]) {
            const ex = dir < 0 ? bx : bx + bw;
            g.beginPath();
            g.moveTo(ex, by + bh * 0.25);
            g.lineTo(ex + dir * 90 * u, by + bh * 0.25);
            g.lineTo(ex + dir * 60 * u, by + bh * 0.75);
            g.lineTo(ex + dir * 90 * u, by + bh * 1.2);
            g.lineTo(ex, by + bh * 1.2);
            g.closePath();
            g.fill();
        }
        g.fillStyle = S.lin(g, 0, by, 0, by + bh, [R.shade(P[3], 1.2), P[3]]);
        rr(g, bx, by, bw, bh, 12 * u);
        g.fill();
        letters(g, 'WINNER!', W / 2, by + bh / 2, 80 * u, { fill: P[0], stroke: '#3b0a0a', maxW: bw * 0.9 });
        g.restore();
    });

    frame('quiz', 'Quiz show', 'show', ['#4f46e5', '#facc15', '#ffffff', '#ef4444'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#0b0730', 0.55, 0.38);
        bulbBorder(g, W, H, t, u, 22 * u, 46 * u, [P[1], '#ffffff'], 7);
        plate(g, 'QUIZ TIME!', W / 2, 74 * u, 54 * u, { bg: P[0], fg: P[1], stroke: P[1] });
        // a ten-second timer in the top right, starting again each time
        const left = 10 - wrap(t, 10);
        const cx = W - 110 * u, cy = 130 * u, r = 54 * u;
        S.dot(g, cx, cy, r + 8 * u, '#111111');
        g.strokeStyle = left < 3 ? P[3] : P[1];
        g.lineWidth = 12 * u;
        g.beginPath();
        g.arc(cx, cy, r - 2 * u, -Math.PI / 2, -Math.PI / 2 + (left / 10) * TAU);
        g.stroke();
        letters(g, String(Math.ceil(left)), cx, cy + 2 * u, 50 * u, { fill: P[2], shadow: false, sw: 0 });
    });

    frame('red-carpet', 'Red carpet', 'show', ['#b91c1c', '#d4af37', '#ffffff'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#000000', 0.5, 0.35);
        // the carpet coming toward us along the bottom
        const ch = H * 0.16;
        g.fillStyle = S.lin(g, 0, H - ch, 0, H, [R.shade(P[0], 0.7), P[0]]);
        g.beginPath();
        g.moveTo(W * 0.3, H - ch);
        g.lineTo(W * 0.7, H - ch);
        g.lineTo(W * 0.92, H);
        g.lineTo(W * 0.08, H);
        g.closePath();
        g.fill();
        // posts with velvet ropes on both sides
        const post = (x, s) => {
            g.fillStyle = S.lin(g, x - 8 * s, 0, x + 8 * s, 0, [R.shade(P[1], 0.7), P[1], R.shade(P[1], 1.3)]);
            g.fillRect(x - 7 * s, H - 200 * s, 14 * s, 200 * s);
            S.dot(g, x, H - 206 * s, 16 * s, P[1]);
            g.beginPath();
            g.ellipse(x, H - 4 * s, 36 * s, 10 * s, 0, 0, TAU);
            g.fill();
        };
        for (const dir of [-1, 1]) {
            const x0 = W / 2 + dir * W * 0.36, x1 = W / 2 + dir * W * 0.47;
            g.strokeStyle = P[0];
            g.lineWidth = 12 * u;
            g.beginPath();
            g.moveTo(x0, H - 180 * u);
            g.quadraticCurveTo((x0 + x1) / 2, H - 120 * u, x1, H - 180 * u);
            g.stroke();
            post(x0, u);
            post(x1, u);
        }
        // camera flashes popping round the edges
        for (let i = 0; i < 10; i++) {
            const T = 1.6 + rnd(i * 2.2) * 1.8;
            const p = wrap(t + rnd(i * 7.7) * T, T) / T;
            if (p > 0.12) continue;
            const slot = Math.floor((t + rnd(i * 7.7) * T) / T);
            const edge = rnd(i * 3.3 + slot * 1.1);
            const x = edge < 0.5 ? (edge < 0.25 ? 0.05 : 0.95) * W : rnd(i + slot * 4.1) * W;
            const y = edge < 0.5 ? rnd(i * 5.1 + slot) * H * 0.8 : 0.06 * H;
            const k = 1 - p / 0.12;
            g.globalAlpha = k;
            S.glow(g, x, y, 120 * u, '#ffffff', 0.85);
            g.fillStyle = '#ffffff';
            S.star4(g, x, y, 46 * u * k);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('boxing', 'Boxing ring', 'show', ['#dc2626', '#ffffff', '#2563eb', '#111111'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.5, 0.36);
        // three ropes across the bottom, between two corner posts
        const ys = [H - 230 * u, H - 160 * u, H - 90 * u];
        ys.forEach((y, i) => {
            g.strokeStyle = [P[0], P[1], P[2]][i];
            g.lineWidth = 16 * u;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(40 * u, y);
            g.quadraticCurveTo(W / 2, y + 26 * u + Math.sin(t * 2 + i) * 6 * u, W - 40 * u, y);
            g.stroke();
        });
        for (const x of [40 * u, W - 40 * u]) {
            g.fillStyle = S.lin(g, x - 20 * u, 0, x + 20 * u, 0, ['#9ca3af', '#f3f4f6', '#6b7280']);
            g.fillRect(x - 18 * u, H - 270 * u, 36 * u, 270 * u);
            for (let i = 0; i < 3; i++) {
                g.fillStyle = [P[0], P[1], P[2]][i];
                g.fillRect(x - 24 * u, ys[i] - 16 * u, 48 * u, 32 * u);
            }
        }
        // ROUND 1 card, held up at the start, then a smaller sign at the top
        const k = ease.back(clamp(t / 0.5, 0, 1));
        g.save();
        g.translate(W / 2, 70 * u);
        g.scale(k, k);
        plate(g, 'ROUND 1', 0, 0, 56 * u, { bg: P[3], fg: '#facc15', stroke: '#facc15' });
        g.restore();
    });

    frame('breaking', 'Breaking news', 'show', ['#dc2626', '#ffffff', '#111827', '#facc15'], (g, W, H, t, P, u) => {
        const bh = 80 * u, y = H - bh - 48 * u;
        // the moving ticker
        g.fillStyle = P[1];
        g.fillRect(0, y + bh, W, 48 * u);
        g.save();
        g.beginPath();
        g.rect(0, y + bh, W, 48 * u);
        g.clip();
        g.font = R.font(700, 28 * u, 'Inter');
        g.fillStyle = P[2];
        g.textBaseline = 'middle';
        const line = 'STAY TUNED FOR MORE  •  THIS IS HAPPENING RIGHT NOW  •  WE ARE LIVE  •  ';
        const lw = g.measureText(line).width;
        for (let x = -wrap(t * 140 * u, lw); x < W; x += lw) g.fillText(line, x, y + bh + 25 * u);
        g.restore();
        // the red headline bar with BREAKING NEWS on its left
        g.fillStyle = S.lin(g, 0, y, 0, y + bh, [R.shade(P[0], 1.15), R.shade(P[0], 0.8)]);
        g.fillRect(0, y, W, bh);
        const lab = 'BREAKING NEWS';
        g.font = R.font(900, 42 * u, FONT);
        ensureFont(FONT);
        const lwid = g.measureText(lab).width + 50 * u;
        g.fillStyle = P[3];
        g.beginPath();
        g.moveTo(0, y);
        g.lineTo(lwid + 30 * u, y);
        g.lineTo(lwid, y + bh);
        g.lineTo(0, y + bh);
        g.closePath();
        g.fill();
        g.fillStyle = P[2];
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(lab, 24 * u, y + bh / 2 + 2 * u);
        // LIVE and the clock in the top left
        plate(g, '● LIVE', 30 * u, 50 * u, 28 * u, { bg: P[0], align: 'left', font: 'Inter' });
        const d = new Date(Date.UTC(2000, 0, 1, 20, 0, 0) + t * 1000);
        plate(g, String(d.getUTCHours()).padStart(2, '0') + ':' + String(d.getUTCMinutes()).padStart(2, '0'), 160 * u, 50 * u, 28 * u, { bg: 'rgba(17,24,39,.85)', align: 'left', font: 'Inter' });
    });

    frame('applause-sign', 'Applause sign', 'show', ['#ef4444', '#fde047', '#111111'], (g, W, H, t, P, u) => {
        const on = blink(t, 0.9, 0.6);
        const w = Math.min(W * 0.7, 760 * u), h = 140 * u, x = W / 2 - w / 2, y = 30 * u;
        g.fillStyle = P[2];
        rr(g, x, y, w, h, 18 * u);
        g.fill();
        if (on) {
            g.save();
            g.shadowColor = P[0];
            g.shadowBlur = 40 * u;
            letters(g, 'APPLAUSE', W / 2, y + h / 2, 92 * u, { fill: P[0], stroke: '#7f1d1d', shadow: false, sw: 0.06, maxW: w * 0.85 });
            g.restore();
        } else letters(g, 'APPLAUSE', W / 2, y + h / 2, 92 * u, { fill: '#8b1c1c', shadow: false, sw: 0, maxW: w * 0.85 });
        const step = Math.floor(t * 6);
        const nb = 14;
        for (let i = 0; i < nb; i++) {
            const bx = x + 14 * u + (i / (nb - 1)) * (w - 28 * u);
            S.bulb(g, bx, y + 12 * u, 7 * u, P[1], (i + step) % 2 === 0 ? 1 : 0.15);
            S.bulb(g, bx, y + h - 12 * u, 7 * u, P[1], (i + step + 1) % 2 === 0 ? 1 : 0.15);
        }
        // clapping hands popping in the bottom corners
        for (const [cx, ph] of [[0.1, 0], [0.9, 0.5]]) {
            const k = 1 + 0.15 * Math.abs(Math.sin(t * 9 + ph * 3));
            emoji(g, '👏', W * cx, H - 110 * u, 120 * u * k, Math.sin(t * 9 + ph) * 0.1);
        }
    });

    frame('on-air', 'On air', 'show', ['#ef4444', '#ffffff'], (g, W, H, t, P, u) => {
        brackets(g, W, H, 36 * u, 80 * u, 6 * u, 'rgba(255,255,255,.9)');
        const w = 230 * u, h = 78 * u, x = W - w - 60 * u, y = 56 * u;
        const glowOn = 0.75 + 0.25 * Math.sin(t * 3);
        g.save();
        g.shadowColor = P[0];
        g.shadowBlur = 36 * u * glowOn;
        g.fillStyle = R.hexA(P[0], 0.92);
        rr(g, x, y, w, h, 14 * u);
        g.fill();
        g.restore();
        g.lineWidth = 4 * u;
        g.strokeStyle = '#7f1d1d';
        rr(g, x, y, w, h, 14 * u);
        g.stroke();
        letters(g, 'ON AIR', x + w / 2, y + h / 2, 46 * u, { fill: P[1], shadow: false, sw: 0 });
        // REC dot and a running time code
        if (blink(t, 1.2)) S.dot(g, 80 * u, 82 * u, 14 * u, P[0]);
        g.font = R.font(700, 30 * u, 'Inter');
        g.fillStyle = P[1];
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText('REC', 104 * u, 84 * u);
        g.textAlign = 'right';
        g.fillText(clock(t) + ':' + String(Math.floor(wrap(t, 1) * 30)).padStart(2, '0'), W - 70 * u, H - 70 * u);
    });

    frame('star-show', 'Star of the show', 'show', ['#facc15', '#ffffff', '#7c3aed'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[2], 0.5, 0.36);
        // a ring of stars all round the edge, twinkling one after the other
        const gap = 90 * u, inset = 40 * u;
        const pts = [];
        for (let x = inset; x <= W - inset; x += gap) pts.push([x, inset], [x, H - inset]);
        for (let y = inset + gap; y < H - inset; y += gap) pts.push([inset, y], [W - inset, y]);
        pts.forEach(([x, y], i) => {
            const k = 0.65 + 0.35 * Math.sin(t * 4 + i * 0.9);
            g.fillStyle = i % 3 ? P[0] : P[1];
            S.star(g, x, y, 22 * u * k, 5, 0.45, -Math.PI / 2 + Math.sin(t + i) * 0.2);
            g.fill();
        });
        // the ribbon at the bottom
        const by = H - 140 * u;
        plate(g, '★ STAR OF THE SHOW ★', W / 2, by, 46 * u, { bg: P[2], fg: P[0], stroke: P[0] });
    });

    // ------------------------------------------------------------------
    // Live selling
    // ------------------------------------------------------------------

    /** A lightning bolt (x, y its top), s tall. */
    function bolt(g, x, y, s, col) {
        g.fillStyle = col;
        g.beginPath();
        g.moveTo(x + s * 0.12, y);
        g.lineTo(x + s * 0.42, y);
        g.lineTo(x + s * 0.27, y + s * 0.4);
        g.lineTo(x + s * 0.5, y + s * 0.4);
        g.lineTo(x + s * 0.05, y + s);
        g.lineTo(x + s * 0.18, y + s * 0.55);
        g.lineTo(x - s * 0.02, y + s * 0.55);
        g.closePath();
        g.fill();
    }
    /** A speech bubble with a word, its tail pointing down-left or down-right. */
    function bubble(g, text, x, y, px, bg, fg, tail) {
        g.save();
        g.font = R.font(900, px, FONT);
        ensureFont(FONT);
        const w = g.measureText(text).width + px * 1.1, h = px * 1.55;
        rr(g, x - w / 2, y - h / 2, w, h, h * 0.45);
        g.fillStyle = bg;
        g.fill();
        g.lineWidth = px * 0.1;
        g.strokeStyle = '#111111';
        g.stroke();
        const tx = x + (tail || 1) * w * 0.2;
        g.beginPath();
        g.moveTo(tx - px * 0.3, y + h / 2 - 2);
        g.lineTo(tx + (tail || 1) * px * 0.5, y + h / 2 + px * 0.6);
        g.lineTo(tx + px * 0.3, y + h / 2 - 2);
        g.fill();
        g.stroke();
        g.fillStyle = bg;
        g.fillRect(tx - px * 0.26, y + h / 2 - px * 0.12, px * 0.52, px * 0.14);
        g.fillStyle = fg;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(text, x, y + px * 0.05);
        g.restore();
    }
    /** A hanging price tag swinging from a string at (x, 0). */
    function tag(g, text, x, len, t, u, bg, fg, ph) {
        g.save();
        g.translate(x, 0);
        g.rotate(Math.sin(t * 1.6 + ph) * 0.12);
        g.strokeStyle = '#e5e7eb';
        g.lineWidth = 2.5 * u;
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(0, len);
        g.stroke();
        g.translate(0, len);
        g.font = R.font(900, 40 * u, FONT);
        ensureFont(FONT);
        const w = Math.max(110 * u, g.measureText(text).width + 50 * u), h = 70 * u;
        g.fillStyle = bg;
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(w / 2, h * 0.3);
        g.lineTo(w / 2, h * 1.3);
        g.lineTo(-w / 2, h * 1.3);
        g.lineTo(-w / 2, h * 0.3);
        g.closePath();
        g.fill();
        S.dot(g, 0, h * 0.28, 7 * u, '#ffffff');
        g.fillStyle = fg;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(text, 0, h * 0.86);
        g.restore();
    }

    frame('flash-sale', 'Flash sale', 'sell', ['#ef4444', '#facc15', '#ffffff', '#111111'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.4, 0.38);
        const k = ease.back(clamp(t / 0.5, 0, 1));
        g.save();
        g.translate(W / 2, 80 * u);
        g.scale(k, k);
        const sh = Math.sin(t * 30) * (blink(t, 2, 0.12) ? 4 : 0) * u;
        letters(g, 'FLASH SALE', sh, 0, 86 * u, { fill: P[1], stroke: P[3], skew: -0.12, maxW: W * 0.7 });
        g.restore();
        const fl = blink(t, 0.5, 0.7);
        if (fl) {
            bolt(g, W / 2 - Math.min(W * 0.36, 380 * u), 20 * u, 120 * u, P[1]);
            bolt(g, W / 2 + Math.min(W * 0.36, 380 * u) - 50 * u, 20 * u, 120 * u, P[1]);
        }
        // a countdown from 59:59 at the bottom
        const left = Math.max(0, 3599 - t);
        const txt = 'ENDS IN 00:' + String(Math.floor(left / 60)).padStart(2, '0') + ':' + String(Math.floor(left % 60)).padStart(2, '0');
        plate(g, txt, W / 2, H - 80 * u, 40 * u, { bg: P[3], fg: P[1], stroke: P[1] });
    });

    frame('mine', 'Mine! bubbles', 'sell', ['#facc15', '#111111', '#ffffff', '#f472b6'], (g, W, H, t, P, u) => {
        // MINE! bubbles popping up round the edges, like comments flooding in
        const words = ['MINE!', 'MINE PO!', 'MINE 2', 'MINE!!', 'M!', 'MINE 3', 'GRAB!'];
        for (let i = 0; i < 9; i++) {
            const T = 2.2 + rnd(i * 3.9) * 1.4;
            const local = t + rnd(i * 8.3) * T;
            const p = wrap(local, T) / T, slot = Math.floor(local / T);
            if (p > 0.7) continue;
            const s = rnd(i * 1.7 + slot * 2.9);
            const left = (i + slot) % 2 === 0;
            const x = left ? (0.06 + s * 0.16) * W : (0.78 + s * 0.16) * W;
            const y = (0.16 + ((i * 5) % 9) / 9 * 0.68 + rnd(i * 4.1 + slot * 1.3) * 0.04) * H;
            const k = p < 0.1 ? ease.back(p / 0.1) : p > 0.6 ? 1 - (p - 0.6) / 0.1 : 1;
            g.save();
            g.translate(x, y - p * 40 * u);
            g.scale(k, k);
            bubble(g, words[(i + slot) % words.length], 0, 0, 40 * u, i % 3 ? P[0] : i % 2 ? P[3] : P[2], P[1], left ? 1 : -1);
            g.restore();
        }
    });

    frame('price-tags', 'Price tags', 'sell', ['#ef4444', '#facc15', '#16a34a', '#ffffff'], (g, W, H, t, P, u) => {
        const items = [['₱99', P[0], P[3]], ['SALE', P[1], '#111111'], ['50% OFF', P[2], P[3]], ['₱199', P[0], P[3]], ['BUY 1 TAKE 1', P[1], '#111111']];
        const n = W > H ? 5 : 3;
        for (let i = 0; i < n; i++) {
            const [txt, bg, fg] = items[i];
            const x = n === 3 ? W * [0.14, 0.5, 0.86][i] : W * [0.08, 0.24, 0.5, 0.76, 0.92][i];
            const len = (i === Math.floor(n / 2) ? 20 : 50 + rnd(i * 3.3) * 70) * u;
            tag(g, txt, x, len, t, u, bg, fg, i * 1.3);
        }
    });

    frame('free-shipping', 'Free shipping', 'sell', ['#16a34a', '#facc15', '#ffffff', '#111111'], (g, W, H, t, P, u) => {
        // a delivery truck crossing the bottom, then again
        const span = W + 700 * u;
        const x = wrap(t * 300 * u, span) - 420 * u, y = H - 50 * u;
        g.save();
        g.translate(x, y + Math.abs(Math.sin(t * 14)) * -3 * u);
        g.scale(1.4, 1.4);
        g.fillStyle = P[0];
        rr(g, 0, -150 * u, 200 * u, 120 * u, 10 * u);
        g.fill();
        g.fillStyle = P[1];
        g.beginPath();
        g.moveTo(206 * u, -110 * u);
        g.lineTo(260 * u, -110 * u);
        g.lineTo(290 * u, -70 * u);
        g.lineTo(290 * u, -30 * u);
        g.lineTo(206 * u, -30 * u);
        g.closePath();
        g.fill();
        g.fillStyle = '#93c5fd';
        g.fillRect(218 * u, -100 * u, 36 * u, 30 * u);
        g.fillStyle = P[2];
        g.font = R.font(900, 30 * u, FONT);
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('FREE', 100 * u, -90 * u);
        for (const wx of [50, 240]) {
            S.dot(g, wx * u, -26 * u, 26 * u, P[3]);
            S.dot(g, wx * u, -26 * u, 11 * u, '#d1d5db');
        }
        // speed puffs behind it
        g.fillStyle = 'rgba(255,255,255,.7)';
        for (let i = 0; i < 3; i++) {
            const k = wrap(t * 3 + i / 3, 1);
            g.globalAlpha = 1 - k;
            S.circle(g, -20 * u - k * 90 * u, -40 * u - i * 18 * u, (10 + k * 16) * u);
            g.fill();
        }
        g.restore();
        plate(g, 'FREE SHIPPING', W / 2, 70 * u, 50 * u, { bg: P[0], fg: P[2], stroke: P[1] });
    });

    frame('limited', 'Limited stocks', 'sell', ['#ef4444', '#facc15', '#111111', '#ffffff'], (g, W, H, t, P, u) => {
        const p = pulse(t, 1.2);
        g.strokeStyle = R.hexA(P[0], 0.5 + 0.5 * p);
        g.lineWidth = (12 + 8 * p) * u;
        g.strokeRect(0, 0, W, H);
        // the stock bar running low
        const w = Math.min(W * 0.7, 700 * u), h = 34 * u, x = W / 2 - w / 2, y = H - 90 * u;
        const left = 3 - Math.min(2, Math.floor(t / 6));
        const k = 0.06 + 0.06 * left + 0.02 * Math.sin(t * 6);
        g.fillStyle = 'rgba(0,0,0,.55)';
        rr(g, x - 6 * u, y - 6 * u, w + 12 * u, h + 12 * u, h);
        g.fill();
        g.fillStyle = S.lin(g, x, 0, x + w, 0, [P[0], P[1]]);
        rr(g, x, y, Math.max(h, w * k), h, h / 2);
        g.fill();
        if (blink(t, 0.8, 0.65)) plate(g, '🔥 ONLY ' + left + ' LEFT!', W / 2, y - 60 * u, 44 * u, { bg: P[0], fg: P[3], stroke: P[1] });
        plate(g, 'LIMITED STOCKS', W / 2, 70 * u, 46 * u, { bg: P[2], fg: P[1] });
    });

    frame('add-to-cart', 'Add to cart', 'sell', ['#f97316', '#ffffff', '#111111', '#22c55e'], (g, W, H, t, P, u) => {
        const T = 2.4, p = wrap(t, T) / T;
        const bw = Math.min(W * 0.5, 480 * u), bh = 96 * u, bx = W / 2 - bw / 2, by = H - bh - 60 * u;
        const press = p > 0.45 && p < 0.55 ? 0.94 : 1;
        g.save();
        g.translate(W / 2, by + bh / 2);
        g.scale(press, press);
        g.fillStyle = 'rgba(0,0,0,.35)';
        rr(g, -bw / 2 + 6 * u, -bh / 2 + 8 * u, bw, bh, bh / 2);
        g.fill();
        g.fillStyle = p > 0.5 && p < 0.9 ? P[3] : P[0];
        rr(g, -bw / 2, -bh / 2, bw, bh, bh / 2);
        g.fill();
        letters(g, p > 0.5 && p < 0.9 ? '✓ ADDED!' : '🛒 ADD TO CART', 0, 2 * u, 44 * u, { fill: P[1], shadow: false, sw: 0, maxW: bw * 0.86 });
        g.restore();
        // a hand pointer coming to tap the button
        const reach = p < 0.5 ? ease.out(p / 0.5) : 1 - ease.inOut(clamp((p - 0.6) / 0.4, 0, 1));
        const hx = bx + bw * 0.78 + (1 - reach) * 160 * u, hy = by + bh * 0.7 + (1 - reach) * 120 * u;
        emoji(g, '👆', hx, hy, 90 * u, -0.3);
        // a little cart counter in the top right, going up with each tap
        const count = 1 + Math.floor(t / T);
        emoji(g, '🛒', W - 120 * u, 100 * u, 96 * u);
        S.dot(g, W - 76 * u, 60 * u, 26 * u, '#ef4444');
        letters(g, String(Math.min(99, count)), W - 76 * u, 61 * u, 30 * u, { fill: '#ffffff', shadow: false, sw: 0 });
    });

    frame('mega-sale', 'Mega sale', 'sell', ['#7c3aed', '#facc15', '#ec4899', '#22d3ee'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.45, 0.36);
        halftone(g, 0, 0, 340 * u, R.hexA(P[2], 0.55), 26 * u);
        halftone(g, W, H, 340 * u, R.hexA(P[3], 0.55), 26 * u);
        bang(g, 'MEGA SALE', W / 2, 130 * u, 120 * u, t, [P[1], P[2], '#ffffff'], 3, -0.04);
        for (const [x, y, s, ph] of [[0.1, 0.8, 1, 0], [0.9, 0.22, 0.8, 1], [0.88, 0.82, 0.9, 2]]) {
            const k = 1 + 0.08 * Math.sin(t * 4 + ph);
            letters(g, '%', W * x, H * y, 110 * u * s * k, { fill: [P[1], P[3], P[2]][ph], rot: Math.sin(t + ph) * 0.2 });
        }
        bang(g, '70% OFF', W / 2, H - 110 * u, 90 * u, t - 0.25, ['#ffffff', P[1], P[0]], 9, 0.03);
    });

    frame('payday', 'Payday sale', 'sell', ['#16a34a', '#facc15', '#ffffff', '#14532d'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.45, 0.36);
        for (let i = 0; i < 22; i++) {
            const [x, y] = fall(i, t, W, H, 80 * u, (0.1 + rnd(i * 4.9) * 0.08) * H, 50 * u);
            const mid = Math.abs(x / W - 0.5);
            if (mid < 0.2 && y > H * 0.15 && y < H * 0.85) continue;
            emoji(g, i % 3 ? '💸' : i % 2 ? '🪙' : '💰', x, y, (64 + rnd(i * 2.6) * 40) * u, Math.sin(t * 2 + i) * 0.4);
        }
        letters(g, 'PAYDAY SALE!', W / 2, 80 * u, 76 * u, { fill: P[1], stroke: P[3], maxW: W * 0.8 });
    });

    frame('vip', 'VIP gold', 'sell', ['#d4af37', '#111111', '#fde68a'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[1], 0.55, 0.36);
        const gold = S.lin(g, 0, 0, W, H, [R.shade(P[0], 0.7), P[2], P[0], R.shade(P[0], 0.75), P[2]]);
        g.strokeStyle = gold;
        g.lineWidth = 14 * u;
        g.strokeRect(22 * u, 22 * u, W - 44 * u, H - 44 * u);
        g.lineWidth = 3 * u;
        g.strokeRect(46 * u, 46 * u, W - 92 * u, H - 92 * u);
        // a corner flourish in each corner
        for (const [x, y, sx, sy] of [[46, 46, 1, 1], [W / u - 46, 46, -1, 1], [46, H / u - 46, 1, -1], [W / u - 46, H / u - 46, -1, -1]]) {
            g.save();
            g.translate(x * u, y * u);
            g.scale(sx, sy);
            g.fillStyle = gold;
            S.star4(g, 0, 0, 34 * u);
            g.fill();
            g.restore();
        }
        // the VIP badge with a crown, top middle, catching the light
        const cx = W / 2, cy = 46 * u;
        g.fillStyle = P[1];
        rr(g, cx - 110 * u, cy - 34 * u, 220 * u, 76 * u, 38 * u);
        g.fill();
        g.lineWidth = 5 * u;
        g.strokeStyle = gold;
        g.stroke();
        letters(g, '👑 VIP', cx, cy + 4 * u, 44 * u, { fill: P[2], shadow: false, sw: 0 });
        const sh = wrap(t * 0.5, 1);
        g.save();
        rr(g, cx - 110 * u, cy - 34 * u, 220 * u, 76 * u, 38 * u);
        g.clip();
        g.globalAlpha = 0.5;
        g.fillStyle = S.lin(g, cx - 160 * u + sh * 320 * u, 0, cx - 100 * u + sh * 320 * u, 0, ['rgba(255,255,255,0)', '#ffffff', 'rgba(255,255,255,0)']);
        g.fillRect(cx - 200 * u, cy - 40 * u, 400 * u, 90 * u);
        g.restore();
    });

    frame('new-arrival', 'New arrival', 'sell', ['#0ea5e9', '#ffffff', '#facc15'], (g, W, H, t, P, u) => {
        // a sash across the top-left corner
        g.save();
        g.translate(0, 0);
        g.rotate(-Math.PI / 4);
        const d = 300 * u;
        g.fillStyle = P[0];
        g.fillRect(-d, d * 0.62, d * 2, 92 * u);
        g.fillStyle = P[1];
        g.font = R.font(900, 46 * u, FONT);
        ensureFont(FONT);
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('NEW ARRIVAL', 0, d * 0.62 + 48 * u);
        g.restore();
        // sparkles around the edges
        for (let i = 0; i < 16; i++) {
            const tw = Math.sin(t * 2.6 + i * 1.9);
            if (tw <= 0) continue;
            const e = rnd(i * 3.1);
            const x = e < 0.5 ? rnd(i * 5.3) * W : (e < 0.75 ? 0.05 : 0.95) * W;
            const y = e < 0.5 ? (rnd(i * 7.9) < 0.5 ? 0.06 : 0.94) * H : rnd(i * 2.3) * H;
            g.globalAlpha = tw;
            g.fillStyle = i % 2 ? P[2] : P[1];
            S.star4(g, x, y, (12 + 14 * tw) * u);
            g.fill();
        }
        g.globalAlpha = 1;
        plate(g, 'JUST IN!', W - 150 * u, H - 80 * u, 40 * u, { bg: P[2], fg: '#111111' });
    });

    frame('sold-out', 'Sold out stamp', 'sell', ['#dc2626', '#ffffff'], (g, W, H, t, P, u) => {
        // the stamp thumps down in the bottom right, then stays
        const p = clamp(t / 0.35, 0, 1);
        const k = 1 + (1 - ease.out(p)) * 1.8;
        const cx = W - 250 * u, cy = H - 190 * u;
        g.save();
        g.translate(cx + (p < 1 ? 0 : Math.sin(t * 50) * Math.max(0, 0.5 - (t - 0.35)) * 6 * u), cy);
        g.rotate(-0.22);
        g.scale(k, k);
        g.globalAlpha = 0.3 + 0.62 * p;
        g.strokeStyle = P[0];
        g.lineWidth = 12 * u;
        rr(g, -200 * u, -70 * u, 400 * u, 140 * u, 16 * u);
        g.stroke();
        g.lineWidth = 4 * u;
        rr(g, -184 * u, -56 * u, 368 * u, 112 * u, 10 * u);
        g.stroke();
        letters(g, 'SOLD OUT', 0, 4 * u, 84 * u, { fill: P[0], shadow: false, sw: 0, maxW: 340 * u });
        // ink speckles where the stamp did not touch
        g.globalCompositeOperation = 'destination-out';
        for (let i = 0; i < 40; i++) S.dot(g, (rnd(i * 3.3) - 0.5) * 400 * u, (rnd(i * 7.1) - 0.5) * 140 * u, (2 + rnd(i) * 5) * u, '#000000');
        g.restore();
    });

    frame('live-badge', 'Live now', 'sell', ['#ef4444', '#ffffff', '#f472b6', '#3b82f6'], (g, W, H, t, P, u) => {
        plate(g, 'LIVE', 36 * u, 60 * u, 42 * u, { bg: P[0], align: 'left' });
        const views = 1200 + Math.floor(t * 7) + Math.floor(Math.sin(t) * 20);
        plate(g, '👁 ' + (views / 1000).toFixed(1) + 'K', 176 * u, 60 * u, 34 * u, { bg: 'rgba(0,0,0,.55)', align: 'left', font: 'Inter' });
        // hearts and likes floating up from the bottom right
        for (let i = 0; i < 18; i++) {
            const T = 2.6 + rnd(i * 2.1) * 1.6;
            const p = wrap(t + rnd(i * 5.5) * T, T) / T;
            const x = W - 110 * u + Math.sin(p * 7 + i) * 40 * u * p - rnd(i * 3.3) * 60 * u;
            const y = H - 80 * u - p * H * 0.55;
            g.globalAlpha = p < 0.1 ? p / 0.1 : 1 - (p - 0.1) / 0.9;
            const s = (30 + rnd(i * 4.4) * 20) * u * (p < 0.1 ? ease.back(p / 0.1) : 1);
            if (i % 4 === 3) emoji(g, '👍', x, y, s * 1.3);
            else {
                g.fillStyle = [P[0], P[2], '#fb923c'][i % 3];
                S.heart(g, x, y, s);
                g.fill();
            }
        }
        g.globalAlpha = 1;
    });

    // ------------------------------------------------------------------
    // Screens & games
    // ------------------------------------------------------------------

    const MONO = '"Courier New", ui-monospace, monospace';
    /** Text in a plain typewriter or pixel-ish font. */
    function mono(g, text, x, y, px, col, align, weight) {
        g.font = (weight || 700) + ' ' + Math.round(px) + 'px ' + MONO;
        g.fillStyle = col;
        g.textAlign = align || 'left';
        g.textBaseline = 'middle';
        g.fillText(text, x, y);
    }
    /** TV scan lines over everything. */
    function scanlines(g, W, H, u, a, gap) {
        g.fillStyle = 'rgba(0,0,0,' + a + ')';
        const step = Math.max(2, (gap || 4) * u);
        for (let y = 0; y < H; y += step) g.fillRect(0, y, W, step / 2);
    }
    /** A pixel heart made of blocks (s each), top left at (x, y). */
    const HEART = ['01100110', '11111111', '11111111', '01111110', '00111100', '00011000'];
    function pixelHeart(g, x, y, s, col) {
        g.fillStyle = col;
        HEART.forEach((row, r) => {
            for (let c = 0; c < row.length; c++) if (row[c] === '1') g.fillRect(x + c * s, y + r * s, s, s);
        });
    }

    frame('retro-game', 'Retro game', 'tech', ['#22d3ee', '#f43f5e', '#facc15', '#111827'], (g, W, H, t, P, u) => {
        // a chunky pixel border, the score counting up and three lives
        const b = 16 * u;
        g.fillStyle = P[3];
        g.fillRect(0, 0, W, b * 2);
        g.fillRect(0, H - b * 2, W, b * 2);
        g.fillRect(0, 0, b * 2, H);
        g.fillRect(W - b * 2, 0, b * 2, H);
        for (let x = 0; x < W; x += b * 2) {
            g.fillStyle = (x / (b * 2)) % 2 ? P[0] : P[1];
            g.fillRect(x, b * 2, b, b);
            g.fillRect(x + b, H - b * 3, b, b);
        }
        mono(g, '1UP', 70 * u, 90 * u, 40 * u, P[1]);
        mono(g, String(Math.floor(t * 137) * 10).padStart(7, '0'), 70 * u, 132 * u, 40 * u, '#ffffff');
        mono(g, 'HI ' + String(9999990).padStart(7, '0'), W - 70 * u, 90 * u, 34 * u, P[2], 'right');
        for (let i = 0; i < 3; i++) pixelHeart(g, W - 70 * u - (3 - i) * 66 * u + 8 * u, 118 * u, 7 * u, P[1]);
        if (blink(t, 1.1)) mono(g, 'PRESS START', W / 2, H - 80 * u, 40 * u, P[2], 'center');
    });

    frame('game-over', 'Game over', 'tech', ['#ef4444', '#ffffff', '#000000'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[2], 0.75, 0.3);
        scanlines(g, W, H, u, 0.18, 6);
        const k = ease.bounce(clamp(t / 0.9, 0, 1));
        g.save();
        g.translate(W / 2, 40 * u + k * 70 * u);
        g.shadowColor = P[0];
        g.shadowBlur = 24 * u;
        mono(g, 'GAME OVER', 0, 0, 92 * u, P[0], 'center', 900);
        g.restore();
        const left = 9 - Math.floor(wrap(t, 10));
        if (blink(t, 1, 0.7)) mono(g, 'CONTINUE? ' + left, W / 2, H - 90 * u, 44 * u, P[1], 'center');
    });

    frame('loading', 'Loading 99%', 'tech', ['#22c55e', '#ffffff', '#111827'], (g, W, H, t, P, u) => {
        const w = Math.min(W * 0.66, 720 * u), h = 34 * u, x = W / 2 - w / 2, y = H - 100 * u;
        const pct = Math.min(99, Math.floor(ease.out(clamp(t / 3, 0, 1)) * 99));
        g.fillStyle = 'rgba(17,24,39,.75)';
        rr(g, x - 20 * u, y - 70 * u, w + 40 * u, h + 100 * u, 18 * u);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = 3 * u;
        rr(g, x, y, w, h, 8 * u);
        g.stroke();
        g.fillStyle = P[0];
        rr(g, x + 5 * u, y + 5 * u, Math.max(1, (w - 10 * u) * (pct / 100)), h - 10 * u, 5 * u);
        g.fill();
        g.font = R.font(700, 26 * u, 'Inter');
        g.fillStyle = P[1];
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText('Loading awesomeness' + '...'.slice(0, 1 + (Math.floor(t * 2) % 3)), x, y - 32 * u);
        g.textAlign = 'right';
        g.fillText(pct + '%', x + w, y - 32 * u);
        // the spinner in the top right
        g.save();
        g.translate(W - 80 * u, 80 * u);
        for (let i = 0; i < 10; i++) {
            g.rotate(TAU / 10);
            g.globalAlpha = wrap(i / 10 + t * 1.5, 1);
            g.fillStyle = P[1];
            rr(g, -5 * u, -40 * u, 10 * u, 20 * u, 5 * u);
            g.fill();
        }
        g.restore();
    });

    frame('low-battery', 'Low battery', 'tech', ['#ef4444', '#ffffff', '#111827'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#000000', 0.45 + 0.1 * Math.sin(t * 2), 0.36);
        const x = W - 210 * u, y = 50 * u, w = 140 * u, h = 64 * u;
        g.strokeStyle = P[1];
        g.lineWidth = 6 * u;
        rr(g, x, y, w, h, 12 * u);
        g.stroke();
        g.fillStyle = P[1];
        g.fillRect(x + w + 4 * u, y + h * 0.3, 12 * u, h * 0.4);
        if (blink(t, 0.9, 0.6)) {
            g.fillStyle = P[0];
            rr(g, x + 10 * u, y + 10 * u, 16 * u, h - 20 * u, 4 * u);
            g.fill();
        }
        mono(g, '1%', x - 20 * u, y + h / 2, 40 * u, P[0], 'right', 900);
        // the warning card at the bottom
        const cw = Math.min(W * 0.7, 640 * u), ch = 110 * u, cy = H - ch - 50 * u;
        const k = ease.back(clamp((t - 0.3) / 0.5, 0, 1));
        g.save();
        g.translate(W / 2, cy + ch / 2);
        g.scale(k, k);
        g.fillStyle = 'rgba(17,24,39,.9)';
        rr(g, -cw / 2, -ch / 2, cw, ch, 22 * u);
        g.fill();
        g.font = R.font(800, 34 * u, 'Inter');
        g.fillStyle = P[1];
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('🔋 Low battery', 0, -18 * u);
        g.font = R.font(500, 24 * u, 'Inter');
        g.fillStyle = '#d1d5db';
        g.fillText('Energy left for this meeting: 1%', 0, 24 * u);
        g.restore();
    });

    frame('error', 'Error box', 'tech', ['#2563eb', '#c0c0c0', '#ffffff', '#111111'], (g, W, H, t, P, u) => {
        // a retro error dialog popping up in the bottom right, a few times over
        const boxes = [['Error', 'Too much awesome detected.'], ['Warning', 'Cuteness overload.'], ['Error', 'Brain.exe has stopped.']];
        for (let i = 0; i < boxes.length; i++) {
            const at = i * 0.6;
            if (t < at) break;
            const k = ease.back(clamp((t - at) / 0.25, 0, 1));
            const w = 460 * u, h = 190 * u;
            const x = W - w - 50 * u - i * 34 * u, y = H - h - 50 * u - i * 34 * u;
            g.save();
            g.translate(x + w / 2, y + h / 2);
            g.scale(k, k);
            g.translate(-w / 2, -h / 2);
            g.fillStyle = 'rgba(0,0,0,.35)';
            g.fillRect(8 * u, 8 * u, w, h);
            g.fillStyle = P[1];
            g.fillRect(0, 0, w, h);
            g.fillStyle = S.lin(g, 0, 0, w, 0, [P[0], R.shade(P[0], 1.5)]);
            g.fillRect(4 * u, 4 * u, w - 8 * u, 40 * u);
            g.font = R.font(700, 24 * u, 'Inter');
            g.fillStyle = P[2];
            g.textAlign = 'left';
            g.textBaseline = 'middle';
            g.fillText(boxes[i][0], 16 * u, 25 * u);
            g.fillStyle = P[1];
            g.fillRect(w - 40 * u, 10 * u, 28 * u, 28 * u);
            mono(g, 'x', w - 26 * u, 24 * u, 26 * u, P[3], 'center', 900);
            S.dot(g, 50 * u, 92 * u, 26 * u, '#dc2626');
            mono(g, 'x', 50 * u, 92 * u, 34 * u, P[2], 'center', 900);
            g.font = R.font(500, 24 * u, 'Inter');
            g.fillStyle = P[3];
            g.textAlign = 'left';
            g.fillText(boxes[i][1], 92 * u, 92 * u);
            g.strokeStyle = P[3];
            g.lineWidth = 2 * u;
            g.fillStyle = P[1];
            g.fillRect(w / 2 - 60 * u, h - 56 * u, 120 * u, 40 * u);
            g.strokeRect(w / 2 - 60 * u, h - 56 * u, 120 * u, 40 * u);
            g.font = R.font(600, 22 * u, 'Inter');
            g.fillStyle = P[3];
            g.textAlign = 'center';
            g.fillText('OK', w / 2, h - 36 * u);
            g.restore();
        }
    });

    frame('old-tv', 'Old TV', 'tech', ['#3f2a1d', '#a3e635', '#ffffff'], (g, W, H, t, P, u) => {
        // static flickering now and then, scan lines, a curved glass edge and the wooden set
        scanlines(g, W, H, u, 0.1, 5);
        if (blink(t, 4, 0.08)) {
            const f = Math.floor(t * 30);
            for (let i = 0; i < 500; i++) {
                const v = rnd(f * 13.1 + i) > 0.5 ? 255 : 30;
                g.fillStyle = 'rgba(' + v + ',' + v + ',' + v + ',.35)';
                g.fillRect(rnd(f + i * 1.3) * W, rnd(f * 2 + i * 2.7) * H, 6 * u, 3 * u);
            }
        }
        const b = 50 * u;
        g.beginPath();
        g.rect(0, 0, W, H);
        g.moveTo(b + 60 * u, b);
        g.arcTo(W - b, b, W - b, H - b, 60 * u);
        g.arcTo(W - b, H - b, b, H - b, 60 * u);
        g.arcTo(b, H - b, b, b, 60 * u);
        g.arcTo(b, b, W - b, b, 60 * u);
        g.closePath();
        g.fillStyle = S.lin(g, 0, 0, W, H, [R.shade(P[0], 1.3), P[0], R.shade(P[0], 0.7)]);
        g.fill('evenodd');
        vignette(g, W, H, '#000000', 0.5, 0.4);
        mono(g, 'CH 03', W - b - 40 * u, b + 50 * u, 44 * u, P[1], 'right', 900);
    });

    frame('cctv', 'Security camera', 'tech', ['#ffffff', '#ef4444'], (g, W, H, t, P, u) => {
        // grey picture, scan lines, the camera's labels and a running date
        tint(g, W, H, '#808080', 1, 'saturation');
        tint(g, W, H, '#9fd3a5', 0.12, 'multiply');
        scanlines(g, W, H, u, 0.12, 4);
        vignette(g, W, H, '#000000', 0.55, 0.38);
        mono(g, 'CAM 01', 50 * u, 60 * u, 36 * u, P[0]);
        if (blink(t, 1)) S.dot(g, W - 160 * u, 60 * u, 12 * u, P[1]);
        mono(g, 'REC', W - 140 * u, 60 * u, 36 * u, P[0]);
        const d = new Date(Date.UTC(2026, 11, 24, 2, 13, 0) + t * 1000);
        const p2 = (n) => String(n).padStart(2, '0');
        mono(g, d.getUTCFullYear() + '-' + p2(d.getUTCMonth() + 1) + '-' + p2(d.getUTCDate()) + ' ' + p2(d.getUTCHours()) + ':' + p2(d.getUTCMinutes()) + ':' + p2(d.getUTCSeconds()), 50 * u, H - 60 * u, 32 * u, P[0]);
        // a roll bar drifting down
        const ry = wrap(t * 90 * u, H + 200 * u) - 100 * u;
        g.fillStyle = 'rgba(255,255,255,.05)';
        g.fillRect(0, ry, W, 100 * u);
    });

    frame('viewfinder', 'Camera viewfinder', 'tech', ['#ffffff', '#ef4444', '#facc15'], (g, W, H, t, P, u) => {
        brackets(g, W, H, 50 * u, 90 * u, 5 * u, P[0]);
        // the thirds grid, faint
        g.strokeStyle = 'rgba(255,255,255,.25)';
        g.lineWidth = 1.5 * u;
        g.beginPath();
        for (const k of [1 / 3, 2 / 3]) {
            g.moveTo(W * k, 0);
            g.lineTo(W * k, H);
            g.moveTo(0, H * k);
            g.lineTo(W, H * k);
        }
        g.stroke();
        // a focus square that hunts, then locks green
        const lock = t > 1.2;
        const s = (lock ? 160 : 160 + 40 * Math.sin(t * 9)) * u;
        g.strokeStyle = lock ? '#4ade80' : P[2];
        g.lineWidth = 3 * u;
        g.strokeRect(W / 2 - s / 2, H * 0.42 - s / 2, s, s);
        if (blink(t, 1)) S.dot(g, 80 * u, 90 * u, 13 * u, P[1]);
        mono(g, 'REC ' + clock(t), 104 * u, 92 * u, 30 * u, P[0]);
        mono(g, '4K  60fps', W - 80 * u, 92 * u, 28 * u, P[0], 'right');
        mono(g, 'ISO 400   1/120   f2.8', W / 2, H - 80 * u, 26 * u, P[0], 'center');
        // battery in the bottom right
        g.strokeStyle = P[0];
        g.lineWidth = 3 * u;
        g.strokeRect(W - 150 * u, H - 96 * u, 64 * u, 30 * u);
        g.fillStyle = P[0];
        g.fillRect(W - 146 * u, H - 92 * u, 42 * u, 22 * u);
        g.fillRect(W - 86 * u, H - 87 * u, 6 * u, 12 * u);
    });

    frame('code-rain', 'Code rain', 'tech', ['#22c55e', '#bbf7d0', '#000000'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[2], 0.75, 0.28);
        const px = 26 * u;
        const cols = Math.floor(W / px);
        const chars = '01アイウエオカキクケコサシスセソ<>/{}=+$#';
        g.font = '700 ' + Math.round(px) + 'px ' + MONO;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        for (let c = 0; c < cols; c++) {
            const mid = Math.abs((c + 0.5) / cols - 0.5) * 2; // 0 middle … 1 edge
            if (mid < 0.45 && rnd(c * 3.3) > 0.12) continue;
            const speed = (6 + rnd(c * 1.7) * 10) * px;
            const len = 8 + Math.floor(rnd(c * 4.9) * 14);
            const head = wrap(rnd(c * 2.3) * H * 2 + t * speed, H + len * px * 2);
            for (let k = 0; k < len; k++) {
                const y = head - k * px;
                if (y < -px || y > H + px) continue;
                const ch = chars[Math.floor(rnd(c * 7 + k + Math.floor(t * 8 + c)) * chars.length)];
                g.globalAlpha = (1 - k / len) * (0.5 + 0.5 * mid);
                g.fillStyle = k === 0 ? P[1] : P[0];
                g.fillText(ch, (c + 0.5) * px, y);
            }
        }
        g.globalAlpha = 1;
    });

    frame('phone-ui', 'Short video', 'tech', ['#ffffff', '#fe2c55', '#25f4ee'], (g, W, H, t, P, u) => {
        // the buttons down the right side, a caption at the bottom, a turning music disc
        edgeFade(g, W, H, 'bottom', H * 0.3, '#000000', 0.55);
        const x = W - 80 * u;
        let y = H * 0.42;
        const icon = (draw, label) => {
            draw(x, y);
            g.font = R.font(700, 22 * u, 'Inter');
            g.fillStyle = P[0];
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(label, x, y + 46 * u);
            y += 130 * u;
        };
        const liked = blink(t, 3, 0.5);
        const likes = 12400 + Math.floor(t * 23);
        icon((cx, cy) => {
            g.fillStyle = liked ? P[1] : P[0];
            S.heart(g, cx, cy + 4 * u, 34 * u * (liked ? 1 + 0.1 * Math.sin(t * 10) : 1));
            g.fill();
        }, (likes / 1000).toFixed(1) + 'K');
        icon((cx, cy) => emoji(g, '💬', cx, cy, 58 * u), '892');
        icon((cx, cy) => emoji(g, '↗️', cx, cy, 54 * u), 'Share');
        g.save();
        g.translate(x, H - 140 * u);
        g.rotate(t * 1.6);
        S.dot(g, 0, 0, 36 * u, '#111111');
        S.dot(g, 0, 0, 18 * u, P[2]);
        S.dot(g, 0, 0, 5 * u, '#111111');
        g.restore();
        g.font = R.font(800, 32 * u, 'Inter');
        g.fillStyle = P[0];
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText('@you', 40 * u, H - 150 * u);
        g.font = R.font(500, 26 * u, 'Inter');
        g.fillText('Watch until the end 😂  #fyp #live', 40 * u, H - 108 * u);
        g.font = R.font(500, 22 * u, 'Inter');
        const song = '♫  original sound – you  ·  ';
        g.save();
        g.beginPath();
        g.rect(40 * u, H - 86 * u, Math.min(W * 0.5, 420 * u), 40 * u);
        g.clip();
        const sw = g.measureText(song).width;
        for (let sx = 40 * u - wrap(t * 60 * u, sw); sx < W; sx += sw) g.fillText(song, sx, H - 66 * u);
        g.restore();
    });

    // ------------------------------------------------------------------
    // Moods
    // ------------------------------------------------------------------

    frame('kilig', 'Kilig', 'mood', ['#ff4f9a', '#ffb3d1', '#ffffff'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.5, 0.32);
        tint(g, W, H, P[1], 0.1);
        for (let i = 0; i < 26; i++) {
            const [x, y] = rise(i, t, W, H, 50 * u, (0.06 + rnd(i * 3.1) * 0.08) * H, 40 * u);
            const mid = Math.abs(x / W - 0.5);
            if (mid < 0.18 && y > H * 0.2 && y < H * 0.8) continue;
            const s = (16 + rnd(i * 2.7) * 26) * u * (1 + 0.12 * Math.sin(t * 6 + i));
            g.globalAlpha = 0.85;
            g.fillStyle = [P[0], P[1], P[2]][i % 3];
            S.heart(g, x, y, s);
            g.fill();
        }
        g.globalAlpha = 1;
        letters(g, 'KILIG!', W / 2, 80 * u, 80 * u, { fill: P[2], stroke: P[0], rot: Math.sin(t * 2) * 0.05 });
    });

    frame('on-fire', 'On fire', 'mood', ['#ff3d00', '#ff9100', '#ffea00'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#5a0a00', 0.4, 0.38);
        onEdge(g, W, H, 'bottom', (len) => flames(g, len, 180 * u, t, u, [P[0], P[1], P[2]], 21));
        const k = 1 + 0.06 * Math.sin(t * 8);
        letters(g, '🔥 ON FIRE! 🔥', W / 2, 80 * u, 72 * u * k, { fill: P[2], stroke: '#7f1d1d', maxW: W * 0.86 });
    });

    frame('sad', 'So sad', 'mood', ['#3b82f6', '#93c5fd', '#1e3a8a'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[0], 0.22, 'multiply');
        vignette(g, W, H, P[2], 0.6, 0.32);
        g.strokeStyle = R.hexA(P[1], 0.7);
        g.lineWidth = 2.5 * u;
        g.beginPath();
        for (let i = 0; i < 90; i++) {
            const x = rnd(i * 2.9) * W + 40 * u, y = wrap(rnd(i * 6.1) * H + t * H * 1.3, H + 60 * u) - 30 * u;
            g.moveTo(x, y);
            g.lineTo(x - 8 * u, y + 34 * u);
        }
        g.stroke();
        cloud(g, 90 * u, 40 * u, 110 * u, '#64748b', '#475569');
        cloud(g, W - 100 * u, 30 * u, 120 * u, '#64748b', '#475569');
    });

    frame('sleepy', 'Sleepy', 'mood', ['#1e1b4b', '#fde68a', '#c7d2fe'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.75, 0.3);
        g.fillStyle = P[1];
        S.crescent(g, W - 130 * u, 130 * u, 70 * u, -1, 0.42);
        g.fill();
        for (let i = 0; i < 24; i++) {
            const x = rnd(i * 3.3) * W, y = rnd(i * 7.7) * H * 0.35;
            g.globalAlpha = 0.3 + 0.7 * pulse(t, 0.4 + rnd(i) * 0.5, i);
            g.fillStyle = '#ffffff';
            S.star4(g, x, y, (4 + rnd(i * 2.2) * 6) * u);
            g.fill();
        }
        // Zzz floating up from the top left, growing as they go
        for (let i = 0; i < 4; i++) {
            const p = wrap(t * 0.35 + i / 4, 1);
            g.globalAlpha = p < 0.15 ? p / 0.15 : 1 - (p - 0.15) / 0.85;
            letters(g, 'Z', 120 * u + p * 160 * u + Math.sin(p * 9) * 16 * u, 300 * u - p * 230 * u, (44 + p * 90) * u, { fill: P[2], stroke: P[0], rot: -0.2 });
        }
        g.globalAlpha = 1;
    });

    frame('thinking', 'Thinking...', 'mood', ['#ffffff', '#111111', '#facc15'], (g, W, H, t, P, u) => {
        // a thought bubble in the top right with dots that think, and question marks drifting
        const bx = W - 220 * u, by = 130 * u;
        for (const [dx, dy, r] of [[-150, 150, 14], [-110, 112, 22]]) {
            S.dot(g, bx + dx * u, by + dy * u, (r + 3) * u, P[1]);
            S.dot(g, bx + dx * u, by + dy * u, r * u, P[0]);
        }
        cloud(g, bx, by, 110 * u, P[1]);
        cloud(g, bx, by, 100 * u, P[0]);
        for (let i = 0; i < 3; i++) S.dot(g, bx + (i - 1) * 44 * u, by - 10 * u - Math.max(0, Math.sin(t * 5 - i * 0.8)) * 16 * u, 13 * u, P[1]);
        for (let i = 0; i < 7; i++) {
            const [x, y] = rise(i + 9, t, W, H, 60 * u, (0.05 + rnd(i * 2.1) * 0.05) * H, 30 * u);
            const mid = Math.abs(x / W - 0.5);
            if (mid < 0.22) continue;
            g.globalAlpha = 0.9;
            letters(g, '?', x, y, (80 + rnd(i * 3.7) * 60) * u, { fill: i % 2 ? P[2] : P[0], stroke: P[1], rot: Math.sin(t + i) * 0.3 });
        }
        g.globalAlpha = 1;
    });

    frame('mind-blown', 'Mind blown', 'mood', ['#f97316', '#facc15', '#ef4444', '#7c3aed'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[3], 0.5, 0.3);
        // a blast going off at the start, then pieces flying outward round the edges
        const p = clamp(t / 0.7, 0, 1);
        if (p < 1) {
            g.globalAlpha = 1 - p;
            S.glow(g, W / 2, H * 0.35, Math.hypot(W, H) * (0.2 + p * 0.6), P[1], 0.9);
            g.globalAlpha = 1;
        }
        g.save();
        g.globalAlpha = 0.17;
        rays(g, W / 2, H * 0.35, 20, Math.min(W, H) * 0.45, Math.hypot(W, H), t * 0.2, P[0]);
        g.restore();
        for (let i = 0; i < 40; i++) {
            const a = rnd(i * 3.1) * TAU, sp = 0.35 + rnd(i * 5.7) * 0.5;
            const q = wrap(t * sp * 0.6 + rnd(i * 2.2), 1);
            const r = Math.min(W, H) * (0.4 + q * 0.8);
            const x = W / 2 + Math.cos(a) * r * (W / Math.min(W, H)) * 0.6, y = H * 0.35 + Math.sin(a) * r;
            g.globalAlpha = 1 - q;
            g.fillStyle = [P[0], P[1], P[2], '#ffffff'][i % 4];
            S.star(g, x, y, (10 + rnd(i) * 14) * u, 5, 0.45, t * 3 + i);
            g.fill();
        }
        g.globalAlpha = 1;
        letters(g, 'MIND = BLOWN', W / 2, H - 90 * u, 70 * u, { fill: P[1], stroke: '#111111', maxW: W * 0.86 });
    });

    frame('retro80s', 'Retro 80s', 'mood', ['#ff2bd6', '#22d3ee', '#fbbf24', '#1a0533'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[3], 0.18);
        // a neon grid racing toward us along the bottom, under a striped sunset
        const hz = H * 0.78;
        const sr = Math.min(W * 0.2, 230 * u);
        g.save();
        g.beginPath();
        g.rect(0, 0, W, hz);
        g.clip();
        S.circle(g, W / 2, hz, sr);
        g.clip();
        // the sun in bands, with see-through gaps that widen toward the horizon
        g.fillStyle = S.lin(g, 0, hz - sr, 0, hz, [P[2], P[0]]);
        let top = hz - sr;
        for (let i = 0; i < 5; i++) {
            const gy = hz - sr * 0.55 + i * sr * 0.11, gh = (3 + i * 2.5) * u;
            g.fillRect(W / 2 - sr, top, sr * 2, gy - top);
            top = gy + gh;
        }
        g.fillRect(W / 2 - sr, top, sr * 2, hz - top);
        g.restore();
        g.fillStyle = R.hexA(P[3], 0.7);
        g.fillRect(0, hz, W, H - hz);
        g.strokeStyle = P[0];
        g.lineWidth = 3 * u;
        g.shadowColor = P[0];
        g.shadowBlur = 10 * u;
        g.beginPath();
        for (let i = -12; i <= 12; i++) {
            g.moveTo(W / 2 + i * 30 * u, hz);
            g.lineTo(W / 2 + i * W * 0.14, H);
        }
        const mv = wrap(t * 0.8, 1);
        for (let k = 0; k < 8; k++) {
            const q = (k + mv) / 8;
            const y = hz + (H - hz) * q * q;
            g.moveTo(0, y);
            g.lineTo(W, y);
        }
        g.stroke();
        g.shadowBlur = 0;
        g.strokeStyle = P[1];
        g.lineWidth = 6 * u;
        g.shadowColor = P[1];
        g.shadowBlur = 18 * u;
        g.strokeRect(20 * u, 20 * u, W - 40 * u, H - 40 * u);
        g.shadowBlur = 0;
    });

    frame('lofi', 'Lo-fi chill', 'mood', ['#f4a261', '#2a9d8f', '#e9c46a', '#264653'], (g, W, H, t, P, u) => {
        tint(g, W, H, P[0], 0.12, 'soft-light');
        tint(g, W, H, '#ffe8c2', 0.08);
        vignette(g, W, H, P[3], 0.45, 0.38);
        // film grain
        const f = Math.floor(t * 12);
        g.fillStyle = 'rgba(255,255,255,.06)';
        for (let i = 0; i < 260; i++) g.fillRect(rnd(f * 3.1 + i) * W, rnd(f * 7.3 + i * 1.9) * H, 2 * u, 2 * u);
        // a steaming cup in the bottom right and a plant in the bottom left
        const cx = W - 140 * u, cy = H - 80 * u;
        g.fillStyle = P[2];
        rr(g, cx - 50 * u, cy - 70 * u, 100 * u, 90 * u, 14 * u);
        g.fill();
        g.strokeStyle = P[2];
        g.lineWidth = 10 * u;
        g.beginPath();
        g.arc(cx + 56 * u, cy - 26 * u, 22 * u, -Math.PI / 2, Math.PI / 2);
        g.stroke();
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = 5 * u;
        g.lineCap = 'round';
        for (let i = 0; i < 3; i++) {
            const x0 = cx + (i - 1) * 26 * u, q = wrap(t * 0.5 + i / 3, 1);
            g.globalAlpha = 1 - q;
            g.beginPath();
            for (let k = 0; k <= 8; k++) {
                const yy = cy - 80 * u - k * 10 * u - q * 30 * u;
                const xx = x0 + Math.sin(k * 0.9 + t * 2 + i) * 8 * u;
                if (k) g.lineTo(xx, yy);
                else g.moveTo(xx, yy);
            }
            g.stroke();
        }
        g.globalAlpha = 1;
        const px = 110 * u, py = H - 30 * u;
        g.fillStyle = '#b5651d';
        g.beginPath();
        g.moveTo(px - 50 * u, py - 80 * u);
        g.lineTo(px + 50 * u, py - 80 * u);
        g.lineTo(px + 38 * u, py + 30 * u);
        g.lineTo(px - 38 * u, py + 30 * u);
        g.closePath();
        g.fill();
        g.fillStyle = P[1];
        for (let i = 0; i < 7; i++) {
            S.leaf(g, px, py - 80 * u, (110 + rnd(i * 2.1) * 60) * u, 26 * u, -Math.PI / 2 + (i - 3) * 0.35 + Math.sin(t * 0.8 + i) * 0.04);
            g.fill();
        }
        g.font = R.font(600, 34 * u, 'Inter');
        g.fillStyle = 'rgba(255,255,255,.85)';
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText('lo-fi beats to chill to ♪', 40 * u, 60 * u);
    });

    // ------------------------------------------------------------------
    // Falling & floating things
    // ------------------------------------------------------------------

    /**
     * Emoji that fall (or rise, o.up) for amount k. o: {base, more, size (px at 1080), speed (part of the
     * height a second), sway (px), spin (turns), wobble (radians), pop (they swell as they go)}.
     */
    function emojiRain(chars, o) {
        return (g, k, w, h, t, u) => {
            for (let i = 0, N = many(o.base || 4, o.more || 16, k); i < N; i++) {
                let s = (o.size || 66) * (0.7 + rnd(i * 2.3) * 0.6) * u;
                const sp = (o.speed || 0.08) * (0.7 + rnd(i * 6.1) * 0.6) * h;
                const [x, y] = (o.up ? rise : fall)(i, t, w, h, s, sp, (o.sway === undefined ? 30 : o.sway) * u);
                const rot = o.spin ? t * o.spin * (rnd(i * 4.4) - 0.5) * 2 + i : Math.sin(t * 1.5 + i) * (o.wobble === undefined ? 0.25 : o.wobble);
                if (o.pop) s *= 1 + 0.12 * Math.sin(t * 7 + i * 1.3);
                emoji(g, chars[i % chars.length], x, y, s, rot);
            }
        };
    }
    /** Big lettering (?, !, Z) floating up and turning a little. */
    function glyphRain(text, cols, o) {
        return (g, k, w, h, t, u) => {
            for (let i = 0, N = many(o.base || 4, o.more || 12, k); i < N; i++) {
                const s = (o.size || 84) * (0.6 + rnd(i * 2.9) * 0.8) * u;
                const [x, y] = rise(i + 3, t, w, h, s, (o.speed || 0.07) * (0.7 + rnd(i * 5.1) * 0.6) * h, 34 * u);
                const p = 1 - clamp((y + s) / (h + 2 * s), 0, 1);
                g.globalAlpha = clamp(p * 6, 0, 1) * clamp((1 - p) * 4, 0, 1);
                letters(g, text, x, y, s * (o.grow ? 0.6 + p * 0.8 : 1), { fill: cols[i % cols.length], stroke: o.stroke || '#111111', rot: Math.sin(t * 1.3 + i) * 0.3 });
            }
            g.globalAlpha = 1;
        };
    }

    // funny faces
    add('laugh-faces', 'Laughing faces', 0.5, 'funny', emojiRain(['😂', '🤣'], { up: true, speed: 0.1, wobble: 0.4, pop: true }));
    add('shock-faces', 'Shocked faces', 0.5, 'funny', emojiRain(['😱', '😲', '😳'], { speed: 0.09, wobble: 0.3, pop: true }));
    add('heart-eyes', 'Heart eyes', 0.5, 'funny', emojiRain(['😍', '🥰', '😘'], { up: true, speed: 0.07, pop: true }));
    add('cry-faces', 'Crying faces', 0.5, 'funny', emojiRain(['😭', '😢', '🥹'], { speed: 0.08 }));
    add('skulls', "I'm dead (skulls)", 0.5, 'funny', emojiRain(['💀', '☠️'], { speed: 0.1, spin: 1.2 }));
    add('cool-faces', 'Cool faces', 0.5, 'funny', emojiRain(['😎', '🤙'], { speed: 0.07, wobble: 0.2 }));
    add('mind-blown-faces', 'Mind blown faces', 0.5, 'funny', emojiRain(['🤯', '💥'], { up: true, speed: 0.09, pop: true }));
    add('question-marks', 'Question marks', 0.5, 'funny', glyphRain('?', ['#facc15', '#ffffff', '#38bdf8'], { speed: 0.06 }));
    add('exclaims', 'Exclamation marks', 0.5, 'funny', glyphRain('!', ['#ef4444', '#facc15', '#ffffff'], { speed: 0.09, size: 96 }));
    add('zzz', 'Sleepy Zzz', 0.5, 'funny', glyphRain('Z', ['#c7d2fe', '#ffffff', '#a5b4fc'], { speed: 0.05, grow: true, stroke: '#1e1b4b' }));

    // shopping & likes
    add('like-thumbs', 'Thumbs up', 0.5, 'shop', emojiRain(['👍'], { up: true, speed: 0.12, wobble: 0.3, pop: true }));
    add('live-hearts', 'Live hearts (corner)', 0.6, 'shop', (g, k, w, h, t, u) => {
        // hearts streaming up from the bottom right, like reactions on a live video
        const cols = ['#ef4444', '#f472b6', '#fb923c', '#facc15', '#a78bfa', '#38bdf8'];
        for (let i = 0, N = many(6, 22, k); i < N; i++) {
            const T = 2.4 + rnd(i * 2.1) * 1.8;
            const p = wrap(t + rnd(i * 5.5) * T, T) / T;
            const x = w - 90 * u - rnd(i * 3.3) * 50 * u + Math.sin(p * 6 + i) * 46 * u * p;
            const y = h - 60 * u - p * h * 0.6;
            const s = (22 + rnd(i * 4.4) * 18) * u * (p < 0.12 ? ease.back(p / 0.12) : 1);
            g.globalAlpha = p < 0.1 ? p / 0.1 : 1 - (p - 0.1) / 0.9;
            g.fillStyle = cols[i % cols.length];
            S.heart(g, x, y, s);
            g.fill();
            g.strokeStyle = 'rgba(255,255,255,.8)';
            g.lineWidth = 2.5 * u;
            g.stroke();
        }
        g.globalAlpha = 1;
    });
    add('shopping-bags', 'Shopping bags', 0.5, 'shop', emojiRain(['🛍️'], { speed: 0.08 }));
    add('carts', 'Shopping carts', 0.5, 'shop', emojiRain(['🛒'], { speed: 0.08, wobble: 0.15 }));
    add('tags', 'Sale tags', 0.5, 'shop', emojiRain(['🏷️'], { speed: 0.07, spin: 0.8 }));
    add('gifts', 'Gift boxes', 0.5, 'shop', emojiRain(['🎁'], { speed: 0.07, wobble: 0.3 }));
    add('diamonds', 'Diamonds', 0.5, 'shop', (g, k, w, h, t, u) => {
        const draw = emojiRain(['💎'], { speed: 0.07, spin: 0.6, size: 56 });
        draw(g, k, w, h, t, u);
        // a glint now and then
        for (let i = 0, N = many(3, 8, k); i < N; i++) {
            const tw = Math.sin(t * 3 + i * 2.3);
            if (tw < 0.6) continue;
            g.globalAlpha = (tw - 0.6) / 0.4;
            g.fillStyle = '#ffffff';
            S.star4(g, rnd(i * 4.7 + Math.floor(t / 2)) * w, rnd(i * 8.3 + Math.floor(t / 2)) * h, 18 * u);
            g.fill();
        }
        g.globalAlpha = 1;
    });
    add('gold-stars', 'Gold stars', 0.5, 'shop', emojiRain(['⭐', '🌟'], { speed: 0.07, spin: 0.9, pop: true }));

    // food
    add('pizza', 'Pizza', 0.5, 'food', emojiRain(['🍕'], { speed: 0.09, spin: 1 }));
    add('burgers', 'Burgers', 0.5, 'food', emojiRain(['🍔'], { speed: 0.09, spin: 0.6 }));
    add('donuts', 'Donuts', 0.5, 'food', emojiRain(['🍩'], { speed: 0.08, spin: 1 }));
    add('milk-tea', 'Milk tea', 0.5, 'food', emojiRain(['🧋'], { speed: 0.08, wobble: 0.3 }));
    add('fries', 'Fries', 0.5, 'food', emojiRain(['🍟'], { speed: 0.09, spin: 0.8 }));
    add('ice-cream', 'Ice cream', 0.5, 'food', emojiRain(['🍦', '🍨'], { speed: 0.07, wobble: 0.3 }));

    // sky & magic
    add('feathers', 'Feathers', 0.5, 'sky', (g, k, w, h, t, u) => {
        for (let i = 0, N = many(4, 14, k); i < N; i++) {
            const s = (40 + rnd(i * 2.2) * 30) * u;
            const [x, y] = fall(i, t, w, h, s * 1.5, (0.03 + rnd(i * 5.9) * 0.03) * h, 70 * u);
            g.save();
            g.translate(x, y);
            g.rotate(0.6 + Math.sin(t * 1.4 + i) * 0.7);
            g.globalAlpha = 0.9;
            g.fillStyle = i % 4 ? '#ffffff' : '#fde68a';
            g.beginPath();
            g.moveTo(0, -s);
            g.quadraticCurveTo(s * 0.32, -s * 0.3, s * 0.06, s);
            g.lineTo(-s * 0.06, s);
            g.quadraticCurveTo(-s * 0.32, -s * 0.3, 0, -s);
            g.fill();
            g.strokeStyle = 'rgba(148,163,184,.8)';
            g.lineWidth = Math.max(1, s * 0.04);
            g.beginPath();
            g.moveTo(0, -s * 0.9);
            g.lineTo(0, s * 1.15);
            g.stroke();
            g.restore();
        }
    });
    add('clouds', 'Drifting clouds', 0.5, 'sky', (g, k, w, h, t, u) => {
        for (let i = 0, N = many(2, 6, k); i < N; i++) {
            const r = (60 + rnd(i * 3.1) * 60) * u;
            const span = w + r * 5;
            const x = wrap(rnd(i * 7.7) * span + t * (14 + rnd(i * 2.2) * 20) * u, span) - r * 2.5;
            const y = (0.06 + rnd(i * 4.4) * 0.2) * h;
            g.globalAlpha = 0.9;
            cloud(g, x, y, r, '#ffffff', 'rgba(203,213,225,.9)');
        }
        g.globalAlpha = 1;
    });
    add('meteors', 'Shooting stars', 0.5, 'sky', (g, k, w, h, t, u) => {
        for (let i = 0, N = many(2, 7, k); i < N; i++) {
            const T = 2 + rnd(i * 3.7) * 2.5;
            const local = t + rnd(i * 9.1) * T;
            const p = wrap(local, T) / T, slot = Math.floor(local / T);
            if (p > 0.35) continue;
            const q = p / 0.35;
            const x0 = rnd(i * 2.1 + slot * 1.7) * w * 1.1, y0 = -40 * u + rnd(i * 5.3 + slot) * h * 0.3;
            const len = (200 + rnd(i) * 200) * u;
            const x = x0 - q * w * 0.5, y = y0 + q * w * 0.25;
            g.globalAlpha = q < 0.8 ? 1 : (1 - q) / 0.2;
            const gr = g.createLinearGradient(x, y, x + len, y - len * 0.5);
            gr.addColorStop(0, '#ffffff');
            gr.addColorStop(1, 'rgba(255,255,255,0)');
            g.strokeStyle = gr;
            g.lineWidth = 4 * u;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(x, y);
            g.lineTo(x + len, y - len * 0.5);
            g.stroke();
            S.glow(g, x, y, 22 * u, '#ffffff', 0.9);
        }
        g.globalAlpha = 1;
    });
    add('lightning', 'Lightning', 0.5, 'sky', (g, k, w, h, t, u) => {
        // a bolt now and then near an edge, with a flash
        for (let i = 0, N = many(1, 3, k); i < N; i++) {
            const T = 2.6 + rnd(i * 4.1) * 2;
            const local = t + rnd(i * 6.3) * T;
            const p = wrap(local, T) / T, slot = Math.floor(local / T);
            if (p > 0.09) continue;
            const a = 1 - p / 0.09;
            g.globalAlpha = a * 0.25;
            g.fillStyle = '#e0e7ff';
            g.fillRect(0, 0, w, h);
            g.globalAlpha = a;
            const left = rnd(i + slot * 3.3) < 0.5;
            let x = (left ? 0.04 + rnd(slot * 1.9) * 0.16 : 0.8 + rnd(slot * 2.7) * 0.16) * w, y = 0;
            const pts = [[x, y]];
            for (let s = 0; s < 9; s++) {
                x += (rnd(slot * 7 + s * 1.3 + i) - 0.5) * 120 * u;
                y += h * (0.05 + rnd(slot + s * 2.1) * 0.05);
                pts.push([x, y]);
            }
            g.lineJoin = 'round';
            g.lineCap = 'round';
            g.shadowColor = '#a5b4fc';
            g.shadowBlur = 30 * u;
            for (const [lw, col] of [[16 * u, 'rgba(199,210,254,.75)'], [6 * u, '#ffffff']]) {
                g.strokeStyle = col;
                g.lineWidth = lw;
                g.beginPath();
                pts.forEach(([px, py], j) => (j ? g.lineTo(px, py) : g.moveTo(px, py)));
                g.stroke();
            }
            g.shadowBlur = 0;
        }
        g.globalAlpha = 1;
    });
    add('paper-planes', 'Paper planes', 0.5, 'sky', (g, k, w, h, t, u) => {
        for (let i = 0, N = many(1, 5, k); i < N; i++) {
            const s = (40 + rnd(i * 2.6) * 24) * u;
            const span = w + s * 6;
            const dir = i % 2 ? -1 : 1;
            const xr = wrap(rnd(i * 5.1) * span + t * (120 + rnd(i * 3.3) * 80) * u, span) - s * 3;
            const x = dir > 0 ? xr : w - xr;
            const base = (0.12 + rnd(i * 7.3) * 0.7) * h;
            const y = base + Math.sin(xr / (180 * u) + i) * 50 * u;
            const slope = Math.cos(xr / (180 * u) + i) * 50 * u / (180 * u);
            g.save();
            g.translate(x, y);
            g.scale(dir, 1);
            g.rotate(Math.atan(slope * dir) * dir);
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.moveTo(s, 0);
            g.lineTo(-s, -s * 0.55);
            g.lineTo(-s * 0.55, 0);
            g.closePath();
            g.fill();
            g.fillStyle = '#cbd5e1';
            g.beginPath();
            g.moveTo(s, 0);
            g.lineTo(-s * 0.55, 0);
            g.lineTo(-s * 0.8, s * 0.4);
            g.closePath();
            g.fill();
            g.restore();
        }
    });
    add('magic-dust', 'Magic dust', 0.6, 'sky', (g, k, w, h, t, u) => {
        // glitter swirling in loops, leaving a little trail
        const cols = ['#fde68a', '#f0abfc', '#a5f3fc', '#ffffff'];
        for (let i = 0, N = many(10, 40, k); i < N; i++) {
            const cx = rnd(i * 3.3) * w, cy = rnd(i * 7.1) * h;
            const r = (40 + rnd(i * 2.2) * 120) * u, sp = (0.4 + rnd(i * 5.5) * 0.8) * (i % 2 ? 1 : -1);
            for (let j = 0; j < 4; j++) {
                const a = (t - j * 0.06) * sp + i;
                const x = cx + Math.cos(a) * r, y = cy + Math.sin(a * 1.3) * r * 0.6;
                const tw = 0.5 + 0.5 * Math.sin(t * 6 + i);
                g.globalAlpha = (1 - j / 4) * (0.4 + 0.6 * tw);
                g.fillStyle = cols[i % cols.length];
                if (j === 0) {
                    S.star4(g, x, y, (9 + 13 * tw) * u);
                    g.fill();
                } else S.dot(g, x, y, (5 - j) * u, cols[i % cols.length]);
            }
        }
        g.globalAlpha = 1;
    });
})();
