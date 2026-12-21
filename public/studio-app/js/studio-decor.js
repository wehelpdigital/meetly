/*
 * Meetly Studio compositor (ported from DS AXIS Studio): falling and floating things, and animated frames, for the
 * video editor. Loaded after studio-stickers.js (its shapes, R.shapes).
 *
 *   - falling and floating things are effects (R.FX, group 'particles'):
 *     snowflakes, leaves, petals, rain, fireworks, balloons, sky lanterns,
 *     coins, peso bills, rice grains, baybayin letters... They go on an
 *     effect layer (or a clip) like any effect; sit says which situation
 *     each suits, for the panel's groups.
 *   - a frame is an item of type 'frame' on an overlay track, over the whole
 *     picture: { type: 'frame', frame: { key, colors?: [hex...], speed? },
 *     opacity, fadeIn, fadeOut }. Christmas lights, hanging lanterns, a
 *     banig border for Buwan ng Wika, an arch for Eid, candles for Undas...
 *     (R.FRAMES). Each one draws in the frame's own pixels, sized by its
 *     short side, so it fits 9:16, 1:1 and 16:9 alike.
 *
 * As everywhere in the compositor, every random thing follows the time
 * (R.rnd), so the preview and the MP4 export draw the same frames.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const F = R.fx;
    const S = R.shapes;
    const D = R.deco;
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const rnd = R.rnd;
    const wrap = F.wrap;

    // ------------------------------------------------------------------
    // Falling and floating things
    // ------------------------------------------------------------------

    /** The situations the falling things are grouped by in the panel. */
    R.SITUATIONS = {
        christmas: 'Christmas & cold', party: 'Party & New Year', love: 'Love & spring', nature: 'Nature & weather',
        harvest: 'Harvest & payday', faith: 'Faith & calm', islam: 'Ramadan & Eid', pinoy: 'Filipino', spooky: 'Spooky',
    };

    const PARTY = ['#f5c542', '#ff4f86', '#22d3ee', '#8b5cf6', '#ffffff', '#3fbf7f'];
    const n = (base, more, k) => Math.round(base + more * clamp(k, 0, 1.5));
    /** Where falling thing i is at t: wraps from just above the top to just below the bottom. */
    function fall(i, t, w, h, m, speed, sway, swayF) {
        const span = h + 2 * m;
        return [rnd(i * 3.1) * w + Math.sin(t * swayF + i * 1.7) * sway, wrap(rnd(i * 5.3) * span + t * speed, span) - m];
    }
    /** Where rising thing i is at t: from just below the bottom up past the top. */
    function rise(i, t, w, h, m, speed, sway, swayF) {
        const span = h + 2 * m;
        return [rnd(i * 3.7) * w + Math.sin(t * swayF + i * 2.3) * sway, h + m - wrap(rnd(i * 6.1) * span + t * speed, span)];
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

    add('snowflakes', 'Snowflakes', 0.5, 'christmas', (g, k, w, h, t, u) => {
        g.strokeStyle = '#ffffff';
        g.shadowColor = 'rgba(160,210,255,.8)';
        g.shadowBlur = 6 * u;
        for (let i = 0, N = n(6, 22, k); i < N; i++) {
            const s = (14 + rnd(i * 1.7) * 22) * u;
            const [x, y] = fall(i, t, w, h, s * 2, (0.04 + rnd(i * 7.7) * 0.05) * h, 26 * u, 0.5 + rnd(i * 2.2) * 0.6);
            g.globalAlpha = 0.6 + rnd(i * 9.1) * 0.4;
            g.save();
            g.translate(x, y);
            g.rotate(t * (0.3 + rnd(i * 4.4) * 0.8) + i);
            S.snowflake(g, 0, 0, s, Math.max(1, s * 0.13));
            g.restore();
        }
    });

    function leaves(cols) {
        return (g, k, w, h, t, u) => {
            for (let i = 0, N = n(5, 20, k); i < N; i++) {
                const s = (30 + rnd(i * 1.9) * 32) * u;
                const [x, y] = fall(i, t, w, h, s * 2, (0.05 + rnd(i * 7.1) * 0.07) * h, 46 * u, 0.6 + rnd(i * 2.9) * 0.7);
                const col = cols[i % cols.length];
                g.save();
                g.translate(x, y);
                g.rotate(t * (0.6 + rnd(i * 3.3) * 1.4) + i * 2);
                g.scale(1, 0.35 + 0.65 * Math.abs(Math.cos(t * (1.2 + rnd(i) * 1.5) + i)));
                g.fillStyle = col;
                S.leaf(g, -s / 2, 0, s, s * 0.34, 0);
                g.fill();
                g.strokeStyle = R.shade(col, 0.7);
                g.lineWidth = Math.max(1, s * 0.05);
                g.beginPath();
                g.moveTo(-s / 2, 0);
                g.lineTo(s / 2, 0);
                g.stroke();
                g.restore();
            }
        };
    }
    add('leaves', 'Autumn leaves', 0.5, 'nature', leaves(['#e76f51', '#f4a261', '#e9c46a', '#d62828', '#bc6c25']));
    add('greenleaves', 'Green leaves', 0.5, 'nature', leaves(['#3f8f4a', '#6a994e', '#a7c957', '#2d6a4f']));

    add('petals', 'Blossom petals', 0.55, 'love', (g, k, w, h, t, u) => {
        const cols = ['#ffb3c6', '#ff8fab', '#ffc8dd', '#fde2e4', '#ffffff'];
        for (let i = 0, N = n(8, 30, k); i < N; i++) {
            const s = (14 + rnd(i * 2.1) * 12) * u;
            const [x, y] = fall(i, t, w, h, s * 3, (0.05 + rnd(i * 6.7) * 0.06) * h, 50 * u, 0.7 + rnd(i * 2.5) * 0.8);
            g.save();
            g.translate(x, y);
            g.rotate(t * (1 + rnd(i * 3.9) * 2) + i);
            g.scale(1, 0.4 + 0.6 * Math.abs(Math.sin(t * 2 + i)));
            g.globalAlpha = 0.9;
            g.fillStyle = cols[i % cols.length];
            g.beginPath();
            g.moveTo(0, -s);
            g.quadraticCurveTo(s, -s * 0.4, s * 0.2, s);
            g.lineTo(0, s * 0.75);
            g.lineTo(-s * 0.2, s);
            g.quadraticCurveTo(-s, -s * 0.4, 0, -s);
            g.fill();
            g.restore();
        }
    });

    add('flowers', 'Little flowers', 0.5, 'love', (g, k, w, h, t, u) => {
        const cols = [['#ffffff', '#f4c430'], ['#fff3b0', '#e9a23b'], ['#ff8fab', '#ffd166'], ['#c77dff', '#ffffff']];
        for (let i = 0, N = n(5, 18, k); i < N; i++) {
            const s = (18 + rnd(i * 2.3) * 14) * u;
            const [x, y] = fall(i, t, w, h, s * 2, (0.04 + rnd(i * 5.9) * 0.05) * h, 34 * u, 0.6 + rnd(i * 1.3) * 0.5);
            const [p, cc] = cols[i % cols.length];
            S.flower(g, x, y, s, 5, p, cc, t * (0.5 + rnd(i * 4.1)) + i);
        }
    });

    add('butterflies', 'Butterflies', 0.4, 'love', (g, k, w, h, t, u) => {
        const cols = ['#ffd166', '#ff8fab', '#a0c4ff', '#c77dff', '#ffffff'];
        for (let i = 0, N = n(2, 9, k); i < N; i++) {
            const s = (24 + rnd(i * 2.7) * 18) * u;
            const dir = rnd(i * 8.1) > 0.5 ? 1 : -1;
            const span = w + 120 * u;
            const x = wrap(rnd(i * 3.3) * span + dir * t * (0.04 + rnd(i * 1.1) * 0.04) * w, span) - 60 * u;
            const y = (0.15 + rnd(i * 4.7) * 0.7) * h + Math.sin(t * 1.4 + i) * 40 * u + Math.sin(t * 3.1 + i * 2) * 12 * u;
            const flap = Math.abs(Math.cos(t * 11 + i * 3));
            const col = cols[i % cols.length];
            g.save();
            g.translate(x, y);
            g.rotate(dir * 0.3 + Math.sin(t * 2 + i) * 0.2);
            g.fillStyle = col;
            for (const side of [-1, 1]) {
                g.save();
                g.scale(side * (0.2 + 0.8 * flap), 1);
                g.beginPath();
                g.ellipse(s * 0.5, -s * 0.3, s * 0.55, s * 0.42, -0.5, 0, TAU);
                g.fill();
                g.beginPath();
                g.ellipse(s * 0.38, s * 0.3, s * 0.38, s * 0.28, 0.5, 0, TAU);
                g.fill();
                g.restore();
            }
            g.fillStyle = '#2b2b2b';
            g.fillRect(-s * 0.06, -s * 0.5, s * 0.12, s);
            g.restore();
        }
    });

    add('rain', 'Rain', 0.55, 'nature', (g, k, w, h, t, u) => {
        g.strokeStyle = 'rgba(205,225,255,.55)';
        g.lineCap = 'round';
        g.lineWidth = Math.max(1, 1.6 * u);
        const wind = 0.16;
        g.beginPath();
        for (let i = 0, N = n(30, 110, k); i < N; i++) {
            const len = (26 + rnd(i * 2.9) * 40) * u;
            const span = h + len * 2;
            const sp = (1.1 + rnd(i * 6.3) * 0.8) * h;
            const y = wrap(rnd(i * 5.1) * span + t * sp, span) - len;
            const x = wrap(rnd(i * 3.7) * (w + 200 * u) + y * wind, w + 200 * u) - 100 * u;
            g.moveTo(x, y);
            g.lineTo(x + len * wind, y + len);
        }
        g.stroke();
    });

    add('stars', 'Falling stars', 0.45, 'faith', (g, k, w, h, t, u) => {
        const cols = ['#ffe08a', '#ffffff', '#f5c542'];
        for (let i = 0, N = n(6, 22, k); i < N; i++) {
            const s = (10 + rnd(i * 2.2) * 14) * u;
            const [x, y] = fall(i, t, w, h, s * 2, (0.035 + rnd(i * 7.3) * 0.05) * h, 16 * u, 0.5);
            const tw = 0.55 + 0.45 * Math.sin(t * (2 + rnd(i) * 3) + i * 2);
            g.globalAlpha = tw;
            g.fillStyle = cols[i % cols.length];
            g.shadowColor = '#fff3b0';
            g.shadowBlur = 8 * u;
            S.star(g, x, y, s, 5, 0.45, t * (0.5 + rnd(i * 4.5)) + i);
            g.fill();
        }
    });

    add('fireworks', 'Fireworks', 0.55, 'party', (g, k, w, h, t, u) => {
        const bursts = n(2, 5, k);
        for (let j = 0; j < bursts; j++) {
            const T = 2.2 + rnd(j * 9.7) * 1.2;
            const tt = t + rnd(j * 4.3) * T;
            const cycle = Math.floor(tt / T), p = (tt % T) / T;
            const seed = j * 17.3 + cycle * 3.1;
            const cx = (0.12 + rnd(seed) * 0.76) * w, cy = (0.08 + rnd(seed + 1.3) * 0.38) * h;
            const col = PARTY[Math.floor(rnd(seed + 2.7) * 4)];
            const col2 = PARTY[Math.floor(rnd(seed + 5.1) * 6)];
            const R0 = (90 + rnd(seed + 3.3) * 110) * u;
            if (p < 0.18) {
                // the shell going up
                const q = p / 0.18;
                g.globalAlpha = 0.9;
                g.fillStyle = '#fff3c4';
                S.circle(g, cx, cy + (1 - R.ease.out(q)) * h * 0.4, 3 * u);
                g.fill();
                continue;
            }
            const q = (p - 0.18) / 0.82;
            const r = R0 * R.ease.out(Math.min(1, q * 1.6));
            const al = 1 - Math.pow(q, 1.6);
            const rays = 22;
            g.lineCap = 'round';
            for (let i = 0; i < rays; i++) {
                const a = (i * TAU) / rays + rnd(seed + i) * 0.1;
                const drop = q * q * 60 * u;
                const x1 = cx + Math.cos(a) * r, y1 = cy + Math.sin(a) * r + drop;
                g.globalAlpha = al * 0.55;
                g.strokeStyle = i % 2 ? col : col2;
                g.lineWidth = 2.4 * u;
                g.beginPath();
                g.moveTo(cx + Math.cos(a) * r * 0.7, cy + Math.sin(a) * r * 0.7 + drop * 0.7);
                g.lineTo(x1, y1);
                g.stroke();
                g.globalAlpha = al * (0.6 + 0.4 * Math.sin(t * 30 + i));
                g.fillStyle = i % 2 ? col : col2;
                S.circle(g, x1, y1, 3.2 * u);
                g.fill();
            }
            if (q < 0.25) {
                g.globalAlpha = (1 - q / 0.25) * 0.9;
                S.glow(g, cx, cy, R0 * 0.5, '#fff6c8', 0.9);
            }
        }
    });

    add('streamers', 'Streamers', 0.5, 'party', (g, k, w, h, t, u) => {
        g.lineCap = 'round';
        for (let i = 0, N = n(4, 14, k); i < N; i++) {
            const len = (80 + rnd(i * 2.3) * 60) * u;
            const [x, y] = fall(i, t, w, h, len, (0.08 + rnd(i * 6.1) * 0.06) * h, 30 * u, 0.8);
            g.strokeStyle = PARTY[i % 5];
            g.lineWidth = 6 * u;
            g.beginPath();
            for (let s = 0; s <= 16; s++) {
                const q = s / 16;
                const px = x + Math.sin(q * 9 + t * 4 + i) * 9 * u;
                const py = y + q * len;
                if (s) g.lineTo(px, py);
                else g.moveTo(px, py);
            }
            g.stroke();
        }
    });

    add('glitter', 'Gold glitter', 0.55, 'party', (g, k, w, h, t, u) => {
        const cols = ['#ffe08a', '#f5c542', '#ffffff', '#e8c36a'];
        for (let i = 0, N = n(30, 90, k); i < N; i++) {
            const s = (1.4 + rnd(i * 2.9) * 3.2) * u;
            const [x, y] = fall(i, t, w, h, 10 * u, (0.02 + rnd(i * 6.6) * 0.04) * h, 12 * u, 0.7);
            const tw = Math.sin(t * (3 + rnd(i * 1.7) * 5) + i * 1.3);
            g.globalAlpha = 0.35 + 0.65 * Math.max(0, tw);
            g.fillStyle = cols[i % cols.length];
            if (tw > 0.7) {
                S.star4(g, x, y, s * 3 * tw);
                g.fill();
            } else {
                S.circle(g, x, y, s * 0.7);
                g.fill();
            }
        }
    });

    add('polka', 'Polka dots', 0.45, 'party', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(6, 20, k); i < N; i++) {
            const r = (10 + rnd(i * 2.1) * 22) * u;
            const [x, y] = rise(i, t, w, h, r * 2, (0.025 + rnd(i * 5.3) * 0.03) * h, 30 * u, 0.5);
            g.globalAlpha = 0.85;
            g.fillStyle = PARTY[i % 4];
            S.circle(g, x, y, r * (1 + 0.06 * Math.sin(t * 3 + i)));
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.35)';
            S.circle(g, x - r * 0.3, y - r * 0.3, r * 0.28);
            g.fill();
        }
    });

    add('balloons', 'Balloons', 0.45, 'party', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(3, 12, k); i < N; i++) {
            const r = (32 + rnd(i * 2.7) * 22) * u;
            const [x, y] = rise(i, t, w, h, r * 4, (0.06 + rnd(i * 4.9) * 0.05) * h, 26 * u, 0.6);
            const col = PARTY[i % 4];
            g.strokeStyle = 'rgba(255,255,255,.6)';
            g.lineWidth = 1.2 * u;
            g.beginPath();
            g.moveTo(x, y + r * 1.15);
            g.quadraticCurveTo(x + Math.sin(t * 2 + i) * 12 * u, y + r * 2, x, y + r * 3);
            g.stroke();
            g.fillStyle = S.rad(g, x - r * 0.35, y - r * 0.4, r * 1.6, [R.shade(col, 1.35), col, R.shade(col, 0.72)]);
            g.beginPath();
            g.ellipse(x, y, r * 0.85, r, 0, 0, TAU);
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.45)';
            g.beginPath();
            g.ellipse(x - r * 0.3, y - r * 0.4, r * 0.16, r * 0.28, 0.5, 0, TAU);
            g.fill();
        }
    });

    add('bubbles', 'Bubbles', 0.5, 'nature', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(6, 24, k); i < N; i++) {
            const r = (12 + rnd(i * 2.3) * 28) * u;
            const [x, y] = rise(i, t, w, h, r * 2, (0.04 + rnd(i * 5.7) * 0.06) * h, 22 * u, 1.1);
            g.strokeStyle = 'rgba(255,255,255,.65)';
            g.lineWidth = Math.max(1, 1.6 * u);
            g.fillStyle = 'rgba(200,235,255,.12)';
            S.circle(g, x, y, r);
            g.fill();
            g.stroke();
            g.fillStyle = 'rgba(255,255,255,.7)';
            g.beginPath();
            g.ellipse(x - r * 0.38, y - r * 0.38, r * 0.18, r * 0.1, -0.7, 0, TAU);
            g.fill();
        }
    });

    add('lanterns', 'Floating lanterns', 0.45, 'faith', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(4, 14, k); i < N; i++) {
            const s = (24 + rnd(i * 2.9) * 22) * u;
            const [x, y] = rise(i, t, w, h, s * 3, (0.025 + rnd(i * 4.1) * 0.03) * h, 20 * u, 0.4);
            const fl = 0.8 + 0.2 * Math.sin(t * 7 + i * 3);
            S.glow(g, x, y, s * 2.6, '#ffb347', 0.35 * fl);
            g.fillStyle = S.lin(g, x, y - s, x, y + s, ['#fff1c1', '#ffb347', '#e0771f']);
            g.beginPath();
            g.moveTo(x - s * 0.55, y - s * 0.8);
            g.lineTo(x + s * 0.55, y - s * 0.8);
            g.lineTo(x + s * 0.42, y + s * 0.8);
            g.lineTo(x - s * 0.42, y + s * 0.8);
            g.closePath();
            g.fill();
            g.fillStyle = 'rgba(255,255,220,' + (0.6 * fl).toFixed(2) + ')';
            g.beginPath();
            g.ellipse(x, y + s * 0.75, s * 0.3, s * 0.12, 0, 0, TAU);
            g.fill();
        }
    });

    add('fireflies', 'Fireflies', 0.5, 'nature', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(8, 30, k); i < N; i++) {
            const x = rnd(i * 3.3) * w + Math.sin(t * 0.45 + i) * 70 * u + Math.sin(t * 1.3 + i * 2) * 20 * u;
            const y = rnd(i * 7.9) * h + Math.cos(t * 0.38 + i * 1.7) * 60 * u + Math.sin(t * 1.1 + i) * 16 * u;
            const b = Math.pow(0.5 + 0.5 * Math.sin(t * (1.6 + rnd(i) * 1.6) + i * 2.4), 2);
            if (b < 0.03) continue;
            g.globalAlpha = b;
            S.glow(g, x, y, 16 * u, '#e8ff8a', 0.7);
            S.dot(g, x, y, 2.4 * u, '#fbffd6');
        }
    });

    add('embers', 'Embers', 0.5, 'spooky', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(10, 40, k); i < N; i++) {
            const s = (1.5 + rnd(i * 2.2) * 3) * u;
            const [x, y] = rise(i, t, w, h, 20 * u, (0.08 + rnd(i * 5.1) * 0.12) * h, 30 * u, 1.3);
            g.globalAlpha = (0.5 + 0.5 * Math.sin(t * 9 + i * 3)) * clamp(y / (h * 0.5), 0, 1);
            S.glow(g, x, y, s * 5, '#ff8a1e', 0.6);
            S.dot(g, x, y, s, '#ffd27a');
        }
    });

    add('coins', 'Gold coins', 0.45, 'harvest', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(5, 18, k); i < N; i++) {
            const r = (20 + rnd(i * 2.1) * 14) * u;
            const [x, y] = fall(i, t, w, h, r * 2, (0.09 + rnd(i * 6.1) * 0.08) * h, 10 * u, 0.8);
            const sx = Math.cos(t * (3 + rnd(i * 4.3) * 3) + i);
            g.save();
            g.translate(x, y);
            g.rotate(rnd(i * 9.9) - 0.5);
            g.scale(Math.max(0.1, Math.abs(sx)), 1);
            g.fillStyle = '#b8860b';
            S.circle(g, 1.6 * u * Math.sign(sx || 1), 0, r);
            g.fill();
            g.fillStyle = S.rad(g, -r * 0.3, -r * 0.3, r * 1.4, ['#fff1a8', '#f5c542', '#c99a1a']);
            S.circle(g, 0, 0, r);
            g.fill();
            g.strokeStyle = 'rgba(150,100,10,.6)';
            g.lineWidth = r * 0.1;
            S.circle(g, 0, 0, r * 0.7);
            g.stroke();
            g.restore();
        }
    });

    add('money', 'Peso bills', 0.4, 'harvest', (g, k, w, h, t, u) => {
        const bills = [['#5b8fd9', '#dce8fa'], ['#e6c34a', '#fbf1cf'], ['#a77bca', '#efe4f7'], ['#7cbf6b', '#e2f3dc'], ['#d9534f', '#f8dcdb'], ['#f08a4b', '#fde5d6']];
        for (let i = 0, N = n(4, 14, k); i < N; i++) {
            const bw = (100 + rnd(i * 1.3) * 36) * u, bh = bw * 0.45;
            const [x, y] = fall(i, t, w, h, bw, (0.06 + rnd(i * 4.7) * 0.05) * h, 50 * u, 0.9);
            const [c1, c2] = bills[i % bills.length];
            g.save();
            g.translate(x, y);
            g.rotate(Math.sin(t * 1.3 + i) * 0.6 + i);
            g.scale(1, 0.3 + 0.7 * Math.abs(Math.cos(t * 2.2 + i * 1.7)));
            g.fillStyle = c1;
            g.fillRect(-bw / 2, -bh / 2, bw, bh);
            g.fillStyle = c2;
            g.fillRect(-bw / 2 + bw * 0.06, -bh / 2 + bh * 0.12, bw * 0.88, bh * 0.76);
            g.fillStyle = c1;
            S.circle(g, bw * 0.22, 0, bh * 0.26);
            g.fill();
            g.fillStyle = R.shade(c1, 0.7);
            g.font = '800 ' + Math.round(bh * 0.42) + 'px Poppins, sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText('₱', -bw * 0.2, 1);
            g.restore();
        }
    });

    add('rice', 'Rice grains', 0.5, 'harvest', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(20, 70, k); i < N; i++) {
            const s = (5 + rnd(i * 2.5) * 3) * u;
            const [x, y] = fall(i, t, w, h, 10 * u, (0.12 + rnd(i * 5.5) * 0.1) * h, 8 * u, 1);
            g.fillStyle = i % 5 ? '#fbf6ec' : '#e1b12c';
            g.beginPath();
            g.ellipse(x, y, s, s * 0.45, t * (2 + rnd(i * 3.1) * 4) + i, 0, TAU);
            g.fill();
        }
    });

    add('crescents', 'Moons & stars', 0.45, 'islam', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(6, 18, k); i < N; i++) {
            const s = (18 + rnd(i * 2.3) * 20) * u;
            const [x, y] = fall(i, t, w, h, s * 2, (0.02 + rnd(i * 6.3) * 0.025) * h, 18 * u, 0.4);
            const tw = 0.55 + 0.45 * Math.sin(t * (1.5 + rnd(i) * 2) + i * 2);
            g.globalAlpha = tw;
            g.fillStyle = i % 3 ? '#ffe08a' : '#f5ecd7';
            g.shadowColor = 'rgba(255,224,138,.9)';
            g.shadowBlur = 10 * u;
            if (i % 3 === 0) S.crescent(g, x, y, s, 1, 0.45);
            else S.star(g, x, y, s * 0.6, 5, 0.45, i);
            g.fill();
        }
    });

    const BAYBAYIN = ['ᜀ', 'ᜁ', 'ᜂ', 'ᜃ', 'ᜄ', 'ᜅ', 'ᜆ', 'ᜇ', 'ᜈ', 'ᜉ', 'ᜊ', 'ᜋ', 'ᜌ', 'ᜎ', 'ᜏ', 'ᜐ', 'ᜑ', 'ᜃᜒ', 'ᜋᜓ', 'ᜎᜒ', 'ᜏᜒ', 'ᜐᜓ'];
    add('baybayin', 'Baybayin letters', 0.45, 'pinoy', (g, k, w, h, t, u) => {
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        for (let i = 0, N = n(6, 20, k); i < N; i++) {
            const s = (44 + rnd(i * 2.7) * 40) * u;
            const [x, y] = fall(i, t, w, h, s, (0.035 + rnd(i * 4.1) * 0.04) * h, 24 * u, 0.6);
            g.save();
            g.translate(x, y);
            g.rotate(Math.sin(t * 0.9 + i) * 0.3);
            g.globalAlpha = 0.55 + rnd(i * 8.3) * 0.4;
            g.font = '400 ' + Math.round(s) + 'px "' + R.BAYBAYIN_FONT + '", sans-serif';
            g.fillStyle = i % 3 ? '#fff3d6' : '#fcd116';
            g.shadowColor = 'rgba(0,0,0,.35)';
            g.shadowBlur = 6 * u;
            g.fillText(BAYBAYIN[Math.floor(rnd(i * 5.9) * BAYBAYIN.length)], 0, 0);
            g.restore();
        }
    });

    add('motes', 'Floating light', 0.5, 'faith', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(14, 40, k); i < N; i++) {
            const r = (2 + rnd(i * 2.2) * 5) * u;
            const x = rnd(i * 3.9) * w + Math.sin(t * 0.25 + i) * 50 * u;
            const y = wrap(rnd(i * 6.7) * h - t * (0.01 + rnd(i) * 0.02) * h, h);
            g.globalAlpha = (0.25 + 0.35 * (0.5 + 0.5 * Math.sin(t * 1.2 + i * 2))) * Math.min(1, k * 1.6);
            S.glow(g, x, y, r * 3, '#fff1c8', 0.8);
        }
    });

    add('rays', 'Light rays', 0.5, 'faith', (g, k, w, h, t, u) => {
        const ox = w * (0.5 + Math.sin(t * 0.12) * 0.08), oy = -h * 0.12;
        const len = Math.hypot(w, h) * 1.1;
        for (let i = 0; i < 9; i++) {
            const a = Math.PI / 2 + (i - 4) * 0.16 + Math.sin(t * 0.3 + i) * 0.03;
            const wid = 0.035 + rnd(i * 2.9) * 0.05;
            const al = (0.1 + 0.12 * (0.5 + 0.5 * Math.sin(t * 0.7 + i * 1.9))) * clamp(k * 1.4, 0, 1.4);
            const gr = g.createLinearGradient(ox, oy, ox + Math.cos(a) * len, oy + Math.sin(a) * len);
            gr.addColorStop(0, 'rgba(255,244,214,' + al.toFixed(3) + ')');
            gr.addColorStop(0.7, 'rgba(255,244,214,' + (al * 0.4).toFixed(3) + ')');
            gr.addColorStop(1, 'rgba(255,244,214,0)');
            g.fillStyle = gr;
            g.beginPath();
            g.moveTo(ox, oy);
            g.lineTo(ox + Math.cos(a - wid) * len, oy + Math.sin(a - wid) * len);
            g.lineTo(ox + Math.cos(a + wid) * len, oy + Math.sin(a + wid) * len);
            g.closePath();
            g.fill();
        }
    });

    add('doves', 'Doves', 0.35, 'faith', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(1, 6, k); i < N; i++) {
            const s = (70 + rnd(i * 2.1) * 40) * u;
            const span = w + 4 * s;
            const x = wrap(rnd(i * 4.3) * span + t * (0.05 + rnd(i * 7.7) * 0.04) * w, span) - 2 * s;
            const y = (0.1 + rnd(i * 5.3) * 0.5) * h + Math.sin(t * 1.2 + i) * 20 * u;
            S.dove(g, x, y, s, Math.sin(t * 5 + i * 2), '#ffffff', false);
        }
    });

    add('bats', 'Bats', 0.4, 'spooky', (g, k, w, h, t, u) => {
        for (let i = 0, N = n(2, 9, k); i < N; i++) {
            const s = (50 + rnd(i * 2.9) * 34) * u;
            const dir = rnd(i * 6.1) > 0.5 ? 1 : -1;
            const span = w + 4 * s;
            const x = wrap(rnd(i * 3.1) * span + dir * t * (0.08 + rnd(i * 1.9) * 0.06) * w, span) - 2 * s;
            const y = (0.06 + rnd(i * 4.4) * 0.45) * h + Math.sin(t * 2 + i) * 30 * u;
            S.bat(g, x, y, s, Math.sin(t * 10 + i * 2), '#1b1530');
        }
    });

    add('notes', 'Music notes', 0.45, 'party', (g, k, w, h, t, u) => {
        const glyphs = ['♪', '♫', '♬', '♩'];
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        for (let i = 0, N = n(5, 16, k); i < N; i++) {
            const s = (44 + rnd(i * 2.3) * 32) * u;
            const [x, y] = rise(i, t, w, h, s, (0.05 + rnd(i * 5.5) * 0.05) * h, 30 * u, 1.2);
            g.save();
            g.translate(x, y);
            g.rotate(Math.sin(t * 2 + i) * 0.25);
            g.globalAlpha = 0.9 * clamp(y / (h * 0.3), 0, 1);
            g.font = '700 ' + Math.round(s) + 'px "Segoe UI Symbol", "Noto Sans Symbols 2", sans-serif';
            g.fillStyle = PARTY[i % 4];
            g.fillText(glyphs[i % glyphs.length], 0, 0);
            g.restore();
        }
    });

    // ------------------------------------------------------------------
    // Frames
    // ------------------------------------------------------------------

    R.FRAME_CATS = {
        christmas: 'Christmas', party: 'New Year & party', pinoy: 'Filipino', islam: 'Ramadan & Eid', lunar: 'Chinese New Year',
        faith: 'Lent, Easter & remembrance', love: 'Love & flowers', season: 'Seasons & harvest', spooky: 'Halloween', basic: 'Simple',
    };
    const FR = R.FRAMES = {};
    function frame(key, label, cat, colors, draw, more) {
        FR[key] = Object.assign({ key, label, cat, colors, draw }, more || {});
    }

    /** Points every `step` along a rectangle inset from the edges, clockwise from the top left: [x, y, angle of the edge]. */
    function around(W, H, inset, step) {
        const pts = [];
        const x0 = inset, y0 = inset, x1 = W - inset, y1 = H - inset;
        const edges = [[x0, y0, x1, y0], [x1, y0, x1, y1], [x1, y1, x0, y1], [x0, y1, x0, y0]];
        for (const [ax, ay, bx, by] of edges) {
            const len = Math.hypot(bx - ax, by - ay);
            const m = Math.max(1, Math.round(len / step));
            for (let i = 0; i < m; i++) pts.push([ax + ((bx - ax) * i) / m, ay + ((by - ay) * i) / m, Math.atan2(by - ay, bx - ax)]);
        }
        return pts;
    }
    /** A swag (a hanging curve) from x0 to x1 at y, sagging by sag: y at x. */
    const swag = (x0, x1, y, sag) => (x) => y + sag * Math.sin(Math.PI * clamp((x - x0) / (x1 - x0), 0, 1));
    function strokeFn(g, fn, x0, x1, steps) {
        g.beginPath();
        for (let i = 0; i <= steps; i++) {
            const x = x0 + ((x1 - x0) * i) / steps;
            if (i) g.lineTo(x, fn(x));
            else g.moveTo(x, fn(x));
        }
        g.stroke();
    }
    function vignette(g, W, H, col, a, inner) {
        const gr = g.createRadialGradient(W / 2, H / 2, Math.min(W, H) * (inner || 0.35), W / 2, H / 2, Math.hypot(W, H) / 2);
        gr.addColorStop(0, R.hexA(col, 0));
        gr.addColorStop(1, R.hexA(col, a));
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
    }
    /** A sticker's art at (x, y), h high (rot in radians). */
    function art(g, key, x, y, h, rot, t, P) {
        const def = R.STICKERS[key];
        if (!def) return;
        g.save();
        g.translate(x, y);
        if (rot) g.rotate(rot);
        g.scale(h / 100, h / 100);
        def.draw(g, t, P || D.palette(def, null), { text: def.text, font: 'Poppins' });
        g.restore();
    }
    /** A firework burst at (cx, cy) running every T seconds. */
    function burstAt(g, cx, cy, R0, t, T, cols, u, seed) {
        const p = ((t + seed) % T) / T;
        if (p > 0.8) return;
        const q = p / 0.8;
        const r = R0 * R.ease.out(Math.min(1, q * 1.5));
        const al = 1 - Math.pow(q, 1.5);
        g.lineCap = 'round';
        for (let i = 0; i < 18; i++) {
            const a = (i * TAU) / 18;
            const drop = q * q * 30 * u;
            g.globalAlpha = al;
            g.strokeStyle = cols[i % cols.length];
            g.lineWidth = 2.6 * u;
            g.beginPath();
            g.moveTo(cx + Math.cos(a) * r * 0.6, cy + Math.sin(a) * r * 0.6 + drop * 0.6);
            g.lineTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r + drop);
            g.stroke();
            g.fillStyle = cols[(i + 1) % cols.length];
            S.circle(g, cx + Math.cos(a) * r * 1.06, cy + Math.sin(a) * r * 1.06 + drop, 3 * u);
            g.fill();
        }
        g.globalAlpha = 1;
    }

    // ---- Christmas ------------------------------------------------------

    frame('xmas-lights', 'Christmas lights', 'christmas', ['#e63946', '#f4b41a', '#2a9d8f', '#4cc9f0'], (g, W, H, t, P, u) => {
        const step = 96 * u;
        const chase = (i) => {
            const ph = (t * 3 - i * 0.7) % 3;
            return ph < 0 ? 0.3 : clamp(1 - Math.abs(ph - 0.6) * 0.9, 0.3, 1);
        };
        g.strokeStyle = '#2f3d2f';
        g.lineWidth = 4 * u;
        const swags = Math.max(2, Math.round(W / (420 * u)));
        let i = 0;
        for (let s = 0; s < swags; s++) {
            const x0 = (s * W) / swags, x1 = ((s + 1) * W) / swags;
            const fn = swag(x0, x1, 12 * u, 64 * u);
            strokeFn(g, fn, x0, x1, 24);
            const m = Math.max(2, Math.round((x1 - x0) / step));
            for (let j = 0; j < m; j++, i++) {
                const x = x0 + ((j + 0.5) * (x1 - x0)) / m;
                S.bulb(g, x, fn(x), 17 * u, P[i % P.length], chase(i), Math.cos(Math.PI * ((x - x0) / (x1 - x0))) * -0.35);
            }
        }
        for (const side of [0, 1]) {
            const x = side ? W - 12 * u : 12 * u;
            g.beginPath();
            for (let y = 40 * u; y <= H; y += 12 * u) {
                const xx = x + Math.sin(y / (60 * u)) * 6 * u;
                if (y === 40 * u) g.moveTo(xx, y);
                else g.lineTo(xx, y);
            }
            g.stroke();
            for (let y = 110 * u; y < H - 20 * u; y += step, i++) {
                const xx = x + Math.sin(y / (60 * u)) * 6 * u;
                S.bulb(g, xx, y, 17 * u, P[i % P.length], chase(i), side ? Math.PI / 2 : -Math.PI / 2);
            }
        }
    });

    frame('parols', 'Hanging parols', 'christmas', ['#d62839', '#f4b41a', '#1f8a4c'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        g.strokeStyle = R.hexA(P[1], 0.75);
        g.lineWidth = 3 * u;
        g.strokeRect(24 * u, 24 * u, W - 48 * u, H - 48 * u);
        g.lineWidth = 1.2 * u;
        g.strokeRect(34 * u, 34 * u, W - 68 * u, H - 68 * u);
        const spots = W > H ? [[0.12, 0.2, 0.09], [0.32, 0.12, 0.06], [0.68, 0.12, 0.06], [0.88, 0.2, 0.09]] : [[0.18, 0.12, 0.11], [0.5, 0.07, 0.07], [0.82, 0.12, 0.11]];
        spots.forEach(([fx, fy, fr], i) => {
            const x = fx * W, top = 0, len = fy * H;
            const r = fr * m;
            const sw = Math.sin(t * 1.2 + i * 1.7) * 0.06;
            g.save();
            g.translate(x, top);
            g.rotate(sw);
            g.strokeStyle = 'rgba(255,255,255,.7)';
            g.lineWidth = 1.6 * u;
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(0, len - r * 1.1);
            g.stroke();
            S.parol(g, 0, len, r, [P[(i % 2) * 2 === 2 ? 2 : 0], P[1], P[2]], t + i);
            g.restore();
        });
        for (let i = 0; i < 14; i++) {
            const tw = Math.sin(t * 2 + i * 1.9);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = '#fff3b0';
            const side = i % 2;
            S.star4(g, side ? W - (40 + rnd(i) * 90) * u : (40 + rnd(i) * 90) * u, (0.3 + rnd(i * 3.3) * 0.65) * H, 7 * u * tw);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('garland', 'Garland', 'christmas', ['#1f6b3a', '#d62839', '#f4b41a'], (g, W, H, t, P, u) => {
        const swags = Math.max(2, Math.round(W / (380 * u)));
        const needles = (fn, x0, x1, seed) => {
            g.lineCap = 'round';
            for (let i = 0; i < 90; i++) {
                const x = x0 + rnd(seed + i * 1.3) * (x1 - x0);
                const y = fn(x) + (rnd(seed + i * 2.1) - 0.5) * 30 * u;
                const a = rnd(seed + i * 3.7) * TAU;
                g.strokeStyle = i % 3 ? P[0] : R.shade(P[0], 1.35);
                g.lineWidth = 4 * u;
                g.beginPath();
                g.moveTo(x, y);
                g.lineTo(x + Math.cos(a) * 18 * u, y + Math.sin(a) * 18 * u);
                g.stroke();
            }
        };
        for (let s = 0; s < swags; s++) {
            const x0 = (s * W) / swags, x1 = ((s + 1) * W) / swags;
            const fn = swag(x0, x1, 16 * u, 70 * u);
            g.strokeStyle = R.shade(P[0], 0.7);
            g.lineWidth = 30 * u;
            g.lineCap = 'round';
            strokeFn(g, fn, x0, x1, 24);
            needles(fn, x0, x1, s * 31.7);
            for (let j = 0; j < 7; j++) {
                const x = x0 + ((j + 0.5) * (x1 - x0)) / 7;
                const on = (Math.floor(t * 2) + j + s) % 2;
                if (on) S.glow(g, x, fn(x), 12 * u, '#fff3b0', 0.6);
                S.dot(g, x, fn(x) + 4 * u, 3.4 * u, on ? '#fff8d0' : '#d9c27a');
            }
            const mx = (x0 + x1) / 2;
            g.save();
            g.translate(mx, fn(mx) + 12 * u);
            g.rotate(Math.sin(t * 1.6 + s) * 0.12);
            g.strokeStyle = P[2];
            g.lineWidth = 2 * u;
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(0, 22 * u);
            g.stroke();
            g.fillStyle = S.rad(g, -8 * u, 34 * u, 30 * u, [R.shade(P[1], 1.4), P[1], R.shade(P[1], 0.6)]);
            S.circle(g, 0, 40 * u, 18 * u);
            g.fill();
            g.fillStyle = P[2];
            g.fillRect(-6 * u, 18 * u, 12 * u, 6 * u);
            g.restore();
        }
        for (let s = 0; s <= swags; s++) {
            const x = (s * W) / swags;
            g.fillStyle = P[1];
            for (const side of [-1, 1]) {
                g.beginPath();
                g.ellipse(x + side * 16 * u, 14 * u, 18 * u, 10 * u, side * -0.4, 0, TAU);
                g.fill();
            }
            S.dot(g, x, 16 * u, 8 * u, R.shade(P[1], 0.8));
        }
    });

    frame('frost', 'Snow and icicles', 'christmas', ['#ffffff', '#bde0fe'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#e8f4ff', 0.45, 0.42);
        g.fillStyle = S.lin(g, 0, 0, 0, 90 * u, [P[0], R.hexA(P[1], 0.9)]);
        for (let x = 0, i = 0; x < W; i++) {
            const wdt = (18 + rnd(i * 2.3) * 22) * u, len = (30 + rnd(i * 5.1) * 70) * u;
            g.beginPath();
            g.moveTo(x, 0);
            g.lineTo(x + wdt, 0);
            g.lineTo(x + wdt * 0.55, len);
            g.closePath();
            g.fill();
            const dp = (t * 0.5 + rnd(i * 7.3)) % 1;
            if (rnd(i * 4.4) > 0.7 && dp < 0.8) {
                g.globalAlpha = 1 - dp / 0.8;
                S.dot(g, x + wdt * 0.55, len + dp * 90 * u, 3 * u, '#e8f6ff');
                g.globalAlpha = 1;
            }
            x += wdt * 0.8;
        }
        g.fillRect(0, 0, W, 8 * u);
        const base = H - 70 * u;
        g.fillStyle = S.lin(g, 0, base - 30 * u, 0, H, [P[0], R.mix(P[1], '#ffffff', 0.4)]);
        g.beginPath();
        g.moveTo(0, H);
        for (let x = 0; x <= W; x += 10 * u) g.lineTo(x, base + Math.sin(x / (90 * u)) * 14 * u + Math.sin(x / (37 * u)) * 6 * u);
        g.lineTo(W, H);
        g.closePath();
        g.fill();
        g.strokeStyle = '#ffffff';
        for (let i = 0; i < 16; i++) {
            const s = (8 + rnd(i * 2.2) * 10) * u;
            const span = H + 40 * u;
            const y = wrap(rnd(i * 5.5) * span + t * (30 + rnd(i) * 30) * u, span) - 20 * u;
            const x = i % 2 ? (30 + rnd(i * 3.3) * 120) * u : W - (30 + rnd(i * 3.3) * 120) * u;
            g.globalAlpha = 0.85;
            S.snowflake(g, x + Math.sin(t + i) * 10 * u, y, s, Math.max(1, s * 0.14));
        }
        g.globalAlpha = 1;
    });

    // ---- New Year & party ----------------------------------------------

    frame('ny-gold', 'Gold, fireworks & polka dots', 'party', ['#f5c542', '#ff4f86', '#22d3ee', '#8b5cf6'], (g, W, H, t, P, u) => {
        g.strokeStyle = P[0];
        g.lineWidth = 10 * u;
        g.strokeRect(26 * u, 26 * u, W - 52 * u, H - 52 * u);
        g.lineWidth = 3 * u;
        g.strokeRect(46 * u, 46 * u, W - 92 * u, H - 92 * u);
        around(W, H, 26 * u, 44 * u).forEach(([x, y], i) => {
            const tw = Math.sin(t * 4 + i * 1.7);
            if (tw > 0.6) {
                g.globalAlpha = (tw - 0.6) / 0.4;
                g.fillStyle = '#fff8d6';
                S.star4(g, x, y, 15 * u);
                g.fill();
            }
        });
        g.globalAlpha = 1;
        const dots = [[0.06, 0.18, 26], [0.13, 0.08, 16], [0.94, 0.86, 28], [0.86, 0.94, 16], [0.94, 0.1, 18], [0.06, 0.9, 20], [0.17, 0.95, 12], [0.83, 0.05, 12]];
        dots.forEach(([fx, fy, r], i) => {
            g.fillStyle = P[1 + (i % 3)];
            S.circle(g, fx * W, fy * H + Math.sin(t * 1.5 + i) * 4 * u, 1.5 * r * u * (1 + 0.08 * Math.sin(t * 3 + i)));
            g.fill();
        });
        const m = Math.min(W, H);
        burstAt(g, 0.22 * W, 0.12 * H, 0.22 * m, t, 2.4, [P[0], P[1], '#ffffff'], u * 1.6, 0);
        burstAt(g, 0.78 * W, 0.17 * H, 0.18 * m, t, 2.4, [P[2], P[0], '#ffffff'], u * 1.6, 1.2);
    });

    frame('confetti', 'Confetti edges', 'party', ['#f5c542', '#ff4f86', '#22d3ee', '#8b5cf6', '#3fbf7f'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H), band = 0.2 * m;
        for (let i = 0; i < 110; i++) {
            const span = H + 60 * u;
            const y = wrap(rnd(i * 5.3) * span + t * (0.08 + rnd(i * 7.7) * 0.08) * H, span) - 30 * u;
            let x = rnd(i * 3.1) * W;
            const edge = Math.min(x, W - x, y < 0 ? 0 : y);
            if (edge > band) x = rnd(i * 3.1) < 0.5 ? rnd(i * 8.1) * band : W - rnd(i * 8.1) * band;
            const cw = (16 + rnd(i * 1.9) * 14) * u;
            g.save();
            g.translate(x + Math.sin(t * 1.7 + i) * 14 * u, y);
            g.rotate(t * (2 + rnd(i * 4.4) * 4) + i);
            g.scale(1, Math.cos(t * 3 + i));
            g.fillStyle = P[i % P.length];
            g.fillRect(-cw / 2, -cw * 0.22, cw, cw * 0.44);
            g.restore();
        }
        g.lineCap = 'round';
        for (const side of [0, 1]) {
            for (let k = 0; k < 3; k++) {
                g.strokeStyle = P[(k + side) % P.length];
                g.lineWidth = 7 * u;
                g.beginPath();
                const x0 = side ? W - (24 + k * 46) * u : (24 + k * 46) * u;
                for (let s = 0; s <= 20; s++) {
                    const q = s / 20;
                    const x = x0 + (side ? -1 : 1) * Math.sin(q * 10 + t * 3 + k) * 14 * u;
                    const y = q * (120 + k * 50) * u;
                    if (s) g.lineTo(x, y);
                    else g.moveTo(x, y);
                }
                g.stroke();
            }
        }
    });

    frame('birthday', 'Birthday bunting & balloons', 'party', ['#ff4f86', '#f5c542', '#22d3ee', '#8b5cf6', '#3fbf7f'], (g, W, H, t, P, u) => {
        for (const [y0, sag, sz] of [[0, 60, 1], [0, 120, 0.8]]) {
            const fn = swag(0, W, y0, sag * u);
            g.strokeStyle = '#ffffff';
            g.lineWidth = 2 * u;
            strokeFn(g, fn, 0, W, 30);
            const cnt = Math.round(W / (70 * u * sz));
            for (let i = 0; i < cnt; i++) {
                const x = ((i + 0.5) * W) / cnt;
                S.pennant(g, x, fn(x), 46 * u * sz, 60 * u * sz, P[(i + (sz < 1 ? 2 : 0)) % P.length], Math.sin(t * 2.4 + i) * 0.1);
            }
        }
        const m = Math.min(W, H);
        for (const side of [0, 1]) {
            [[0.07, 0.8, 0], [0.16, 0.74, 1], [0.1, 0.66, 2]].forEach(([fx, fy, j]) => {
                const x = side ? W - fx * W : fx * W;
                const y = fy * H + Math.sin(t * 1.5 + j + side * 2) * 8 * u;
                const r = 0.06 * m;
                g.strokeStyle = 'rgba(255,255,255,.7)';
                g.lineWidth = 1.5 * u;
                g.beginPath();
                g.moveTo(x, y + r * 1.15);
                g.quadraticCurveTo(x + Math.sin(t + j) * 10 * u, y + r * 2.2, side ? W - 0.12 * W : 0.12 * W, H);
                g.stroke();
                const col = P[(j + side * 2) % P.length];
                g.fillStyle = S.rad(g, x - r * 0.35, y - r * 0.4, r * 1.6, [R.shade(col, 1.35), col, R.shade(col, 0.72)]);
                g.beginPath();
                g.ellipse(x, y, r * 0.85, r, 0, 0, TAU);
                g.fill();
                g.fillStyle = 'rgba(255,255,255,.45)';
                g.beginPath();
                g.ellipse(x - r * 0.3, y - r * 0.4, r * 0.15, r * 0.26, 0.5, 0, TAU);
                g.fill();
            });
        }
    });

    frame('marquee', 'Marquee lights', 'party', ['#7a1020', '#fff1c1'], (g, W, H, t, P, u) => {
        const inset = 30 * u;
        g.strokeStyle = P[0];
        g.lineWidth = 44 * u;
        g.strokeRect(inset, inset, W - 2 * inset, H - 2 * inset);
        g.strokeStyle = R.shade(P[0], 1.5);
        g.lineWidth = 2 * u;
        g.strokeRect(inset - 22 * u, inset - 22 * u, W - 2 * inset + 44 * u, H - 2 * inset + 44 * u);
        g.strokeRect(inset + 22 * u, inset + 22 * u, W - 2 * inset - 44 * u, H - 2 * inset - 44 * u);
        const step = Math.floor(t * 6);
        around(W, H, inset, 52 * u).forEach(([x, y], i) => {
            const on = (i + step) % 3 !== 0;
            if (on) S.glow(g, x, y, 22 * u, P[1], 0.7);
            S.dot(g, x, y, 8 * u, on ? '#ffffff' : R.shade(P[1], 0.55));
        });
    });

    // ---- Filipino -------------------------------------------------------

    frame('banderitas', 'Banderitas', 'pinoy', ['#e63946', '#fcd116', '#0038a8', '#2a9d8f', '#ff8fab', '#f4a261'], (g, W, H, t, P, u) => {
        [[0, 70, 1, 0], [0, 140, 0.85, 3]].forEach(([y0, sag, sz, off]) => {
            const fn = swag(-10 * u, W + 10 * u, y0 + 6 * u, sag * u);
            g.strokeStyle = '#fff3d6';
            g.lineWidth = 2.4 * u;
            strokeFn(g, fn, -10 * u, W + 10 * u, 30);
            const cnt = Math.round(W / (64 * u * sz));
            for (let i = 0; i < cnt; i++) {
                const x = ((i + 0.5) * W) / cnt;
                S.pennant(g, x, fn(x), 50 * u * sz, 66 * u * sz, P[(i + off) % P.length], Math.sin(t * 2.6 + i * 0.9 + off) * 0.12);
            }
        });
    });

    frame('wika', 'Buwan ng Wika: banig & baybayin', 'pinoy', ['#d9b26f', '#8b5a2b', '#c1121f', '#2e4057', '#fcd116'], (g, W, H, t, P, u) => {
        const b = 30 * u;
        // the banig weave round the edges
        g.save();
        g.beginPath();
        g.rect(0, 0, W, H);
        g.rect(b, b, W - 2 * b, H - 2 * b);
        g.clip('evenodd');
        const cell = 15 * u;
        for (let y = -cell, r = 0; y < H + cell; y += cell, r++) {
            for (let x = -cell, c = 0; x < W + cell; x += cell, c++) {
                const k = (r + c) % 4;
                g.fillStyle = k === 0 ? P[2] : k === 2 ? P[3] : (r % 2 ? P[0] : R.shade(P[0], 0.85));
                g.beginPath();
                g.moveTo(x + cell / 2, y);
                g.lineTo(x + cell, y + cell / 2);
                g.lineTo(x + cell / 2, y + cell);
                g.lineTo(x, y + cell / 2);
                g.closePath();
                g.fill();
            }
        }
        g.restore();
        g.strokeStyle = P[4];
        g.lineWidth = 3 * u;
        g.strokeRect(b, b, W - 2 * b, H - 2 * b);
        // baybayin on a band at the bottom, moving slowly
        const bh = 78 * u, by = H - b - bh;
        g.fillStyle = R.hexA(P[1], 0.92);
        g.fillRect(b, by, W - 2 * b, bh);
        g.save();
        g.beginPath();
        g.rect(b, by, W - 2 * b, bh);
        g.clip();
        const text = R.toBaybayin('Buwan ng Wika') + '  ·  ' + R.toBaybayin('Wikang Filipino') + '  ·  ';
        g.font = '400 ' + Math.round(46 * u) + 'px "' + R.BAYBAYIN_FONT + '", sans-serif';
        g.textBaseline = 'middle';
        g.textAlign = 'left';
        g.fillStyle = '#fff3d6';
        const tw = Math.max(1, g.measureText(text).width);
        for (let x = -((t * 40 * u) % tw); x < W; x += tw) g.fillText(text, x, by + bh / 2 + 2 * u);
        g.restore();
        // banderitas across the top
        const fn = swag(b, W - b, b, 46 * u);
        g.strokeStyle = '#fff3d6';
        g.lineWidth = 2 * u;
        strokeFn(g, fn, b, W - b, 24);
        const cnt = Math.round((W - 2 * b) / (58 * u));
        for (let i = 0; i < cnt; i++) {
            const x = b + ((i + 0.5) * (W - 2 * b)) / cnt;
            S.pennant(g, x, fn(x), 40 * u, 54 * u, [P[2], P[4], P[3], P[0]][i % 4], Math.sin(t * 2.4 + i) * 0.1);
        }
    });

    frame('ph-ribbons', 'Blue, red & yellow ribbons', 'pinoy', ['#0038a8', '#ce1126', '#fcd116'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        const band = (cx, cy, ang, len, i) => {
            g.save();
            g.translate(cx, cy);
            g.rotate(ang);
            [0, 1, 2].forEach((k) => {
                g.fillStyle = P[k];
                g.beginPath();
                const y0 = (k - 1) * 50 * u;
                for (let x = -len; x <= len; x += 8 * u) {
                    const y = y0 + Math.sin(x / (150 * u) + t * 2 + k * 0.6 + i) * 26 * u;
                    if (x === -len) g.moveTo(x, y);
                    else g.lineTo(x, y);
                }
                for (let x = len; x >= -len; x -= 8 * u) g.lineTo(x, y0 + 40 * u + Math.sin(x / (150 * u) + t * 2 + k * 0.6 + i + 0.2) * 26 * u);
                g.closePath();
                g.fill();
            });
            g.restore();
        };
        band(0, 0.24 * m, -Math.PI / 4, 0.7 * m, 0);
        band(W, H - 0.24 * m, -Math.PI / 4, 0.7 * m, 2);
        const p = (t * 0.08 + 0.3) % 1.4;
        if (p < 1.25) S.dove(g, -0.15 * W + p * W, 0.16 * H + Math.sin(t * 1.4) * 12 * u, 0.16 * m, Math.sin(t * 5), '#ffffff', true);
    });

    // ---- Ramadan & Eid --------------------------------------------------

    frame('lanterns', 'Hanging lanterns', 'islam', ['#c9a227', '#ffcc66', '#f5ecd7'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        vignette(g, W, H, '#0b1a2e', 0.45, 0.4);
        g.strokeStyle = R.hexA(P[0], 0.85);
        g.lineWidth = 3 * u;
        g.strokeRect(22 * u, 22 * u, W - 44 * u, H - 44 * u);
        const spots = W > H ? [[0.08, 0.24], [0.2, 0.12], [0.8, 0.14], [0.92, 0.26]] : [[0.1, 0.16], [0.26, 0.08], [0.74, 0.1], [0.9, 0.18]];
        spots.forEach(([fx, fy], i) => {
            const x = fx * W, len = fy * H, s = 0.17 * m;
            g.save();
            g.translate(x, 0);
            g.rotate(Math.sin(t * 1.1 + i * 1.9) * 0.05);
            g.strokeStyle = R.hexA(P[0], 0.9);
            g.lineWidth = 1.6 * u;
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(0, len);
            g.stroke();
            S.lantern(g, 0, len, s, [P[0], i % 2 ? P[1] : '#ff9f68'], t, i * 2);
            g.restore();
        });
        S.glow(g, 0.5 * W, 0.07 * H, 70 * u, P[1], 0.3);
        g.fillStyle = P[1];
        S.crescent(g, 0.5 * W, 0.07 * H, 30 * u, 1, 0.45);
        g.fill();
        for (let i = 0; i < 16; i++) {
            const tw = Math.sin(t * 1.8 + i * 2.1);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = P[2];
            S.star4(g, rnd(i * 3.7) * W, rnd(i * 5.9) * 0.3 * H, 6 * u * tw);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('arch', 'Arch & geometric stars', 'islam', ['#c9a227', '#0e4a3a', '#f5ecd7'], (g, W, H, t, P, u) => {
        const a = 44 * u, spring = H * (W > H ? 0.42 : 0.3), apex = 40 * u;
        const opening = () => {
            g.moveTo(a, H - a);
            g.lineTo(a, spring);
            g.bezierCurveTo(a, spring - (spring - apex) * 0.62, W / 2 - (W / 2 - a) * 0.32, apex + (spring - apex) * 0.18, W / 2, apex);
            g.bezierCurveTo(W / 2 + (W / 2 - a) * 0.32, apex + (spring - apex) * 0.18, W - a, spring - (spring - apex) * 0.62, W - a, spring);
            g.lineTo(W - a, H - a);
            g.closePath();
        };
        g.save();
        g.beginPath();
        g.rect(0, 0, W, H);
        opening();
        g.clip('evenodd');
        g.fillStyle = S.lin(g, 0, 0, 0, H, [R.shade(P[1], 1.2), P[1], R.shade(P[1], 0.7)]);
        g.fillRect(0, 0, W, H);
        g.strokeStyle = R.hexA(P[0], 0.45);
        g.lineWidth = 1.4 * u;
        const cell = 64 * u;
        for (let y = 0; y < H + cell; y += cell) {
            for (let x = 0; x < W + cell; x += cell) {
                S.star(g, x, y, cell * 0.42, 8, 0.72, 0);
                g.stroke();
            }
        }
        g.restore();
        g.beginPath();
        opening();
        g.strokeStyle = P[0];
        g.lineWidth = 8 * u;
        g.stroke();
        g.save();
        g.beginPath();
        opening();
        g.setLineDash([60 * u, 2400 * u]);
        g.lineDashOffset = -t * 260 * u;
        g.strokeStyle = 'rgba(255,248,220,.9)';
        g.lineWidth = 8 * u;
        g.stroke();
        g.restore();
        g.save();
        g.translate(W / 2, apex);
        g.rotate(Math.sin(t * 1.2) * 0.05);
        g.strokeStyle = P[0];
        g.lineWidth = 1.5 * u;
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(0, 0.07 * H);
        g.stroke();
        S.lantern(g, 0, 0.07 * H, 0.12 * Math.min(W, H), [P[0], '#ffcc66'], t);
        g.restore();
    });

    frame('okir', 'Okir & langkit bands', 'islam', ['#c9a227', '#a0306e', '#0e6b4f', '#b22234', '#fcd116'], (g, W, H, t, P, u) => {
        const stripes = [P[3], P[4], P[2], P[1], P[0]];
        const bh = 9 * u;
        for (const top of [true, false]) {
            stripes.forEach((col, i) => {
                g.fillStyle = col;
                g.fillRect(0, top ? i * bh : H - (i + 1) * bh, W, bh);
            });
            const y = top ? stripes.length * bh + 10 * u : H - stripes.length * bh - 10 * u;
            g.strokeStyle = P[0];
            g.lineWidth = 2.4 * u;
            g.beginPath();
            for (let x = 0, i = 0; x <= W; x += 18 * u, i++) {
                if (i) g.lineTo(x, y + (i % 2 ? 8 : -8) * u * (top ? 1 : -1));
                else g.moveTo(x, y);
            }
            g.stroke();
        }
        const s = Math.min(W, H) * 0.2;
        const pal = [P[0], P[1], P[2]];
        art(g, 'okir', s * 0.95, 90 * u + s * 0.32, s, Math.PI / 4, t + 10, pal);
        art(g, 'okir', W - s * 0.95, 90 * u + s * 0.32, s, -Math.PI / 4, t + 10, pal);
        art(g, 'okir', s * 0.95, H - 90 * u - s * 0.32, s, -Math.PI / 4, t + 10, pal);
        art(g, 'okir', W - s * 0.95, H - 90 * u - s * 0.32, s, Math.PI / 4, t + 10, pal);
        const sh = ((t * 0.35) % 1.4) - 0.2;
        g.fillStyle = 'rgba(255,248,220,.5)';
        g.fillRect(sh * W, 0, 30 * u, stripes.length * bh);
        g.fillRect(W - sh * W, H - stripes.length * bh, 30 * u, stripes.length * bh);
    });

    // ---- Chinese New Year ----------------------------------------------

    frame('cny', 'Red lanterns & gold', 'lunar', ['#c8102e', '#ffd34e', '#ff8fab'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        g.strokeStyle = P[1];
        g.lineWidth = 5 * u;
        g.strokeRect(24 * u, 24 * u, W - 48 * u, H - 48 * u);
        g.lineWidth = 1.6 * u;
        g.strokeRect(36 * u, 36 * u, W - 72 * u, H - 72 * u);
        for (const [cx, cy, sx, sy] of [[36, 36, 1, 1], [W / u - 36, 36, -1, 1], [36, H / u - 36, 1, -1], [W / u - 36, H / u - 36, -1, -1]]) {
            g.save();
            g.translate(cx * u, cy * u);
            g.scale(sx, sy);
            g.strokeStyle = P[1];
            g.lineWidth = 3 * u;
            g.beginPath();
            for (let i = 0; i <= 30; i++) {
                const a = i * 0.32, r = (4 + i * 1.3) * u;
                const x = 40 * u - Math.cos(a) * r, y = 40 * u - Math.sin(a) * r;
                if (i) g.lineTo(x, y);
                else g.moveTo(x, y);
            }
            g.stroke();
            g.restore();
        }
        [[0.12, 0.1, 0.2], [0.27, 0.05, 0.15], [0.73, 0.06, 0.15], [0.88, 0.11, 0.2]].forEach(([fx, fy, fs], i) => {
            g.save();
            g.translate(fx * W, 0);
            g.rotate(Math.sin(t * 1.3 + i * 1.6) * 0.07);
            g.strokeStyle = P[1];
            g.lineWidth = 1.6 * u;
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(0, fy * H);
            g.stroke();
            S.cnLantern(g, 0, fy * H, fs * m, [P[0], P[1]], t, i * 2);
            g.restore();
        });
        art(g, 'plum', 0.16 * m, H - 0.12 * m, 0.22 * m, -0.3, t, [P[2], P[1], '#6b3b2a']);
    });

    // ---- Lent, Easter & remembrance ------------------------------------

    frame('lent', 'Lent: violet & palms', 'faith', ['#5b2a86', '#cfc56a', '#fff4d6'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        vignette(g, W, H, R.shade(P[0], 0.6), 0.55, 0.38);
        F.particles.rays(g, 0.45, W, H, t, u, {});
        g.strokeStyle = P[0];
        g.lineWidth = 12 * u;
        g.strokeRect(22 * u, 22 * u, W - 44 * u, H - 44 * u);
        g.strokeStyle = R.hexA(P[2], 0.6);
        g.lineWidth = 1.5 * u;
        g.strokeRect(38 * u, 38 * u, W - 76 * u, H - 76 * u);
        art(g, 'palaspas', 0.12 * m, H - 0.2 * m, 0.42 * m, 0.45, t, [P[1], R.shade(P[1], 0.7)]);
        art(g, 'palaspas', W - 0.12 * m, H - 0.2 * m, 0.42 * m, -0.45, t + 1, [P[1], R.shade(P[1], 0.7)]);
        F.particles.motes(g, 0.35, W, H, t, u, {});
    }, { quiet: true });

    frame('easter', 'Easter: lilies & sunrise', 'faith', ['#d4af37', '#ffffff', '#f4c430', '#4f8a2b'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        const gr = g.createRadialGradient(W / 2, 0, 0, W / 2, 0, H * 0.6);
        gr.addColorStop(0, 'rgba(255,226,150,.55)');
        gr.addColorStop(1, 'rgba(255,226,150,0)');
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
        vignette(g, W, H, '#ffffff', 0.35, 0.45);
        g.strokeStyle = P[0];
        g.lineWidth = 4 * u;
        g.strokeRect(26 * u, 26 * u, W - 52 * u, H - 52 * u);
        art(g, 'lily', 0.15 * m, H - 0.19 * m, 0.36 * m, 0.25, t, [P[1], P[2], P[3]]);
        art(g, 'lily', W - 0.15 * m, H - 0.19 * m, 0.36 * m, -0.25, t + 1, [P[1], P[2], P[3]]);
        for (let i = 0; i < 12; i++) {
            const tw = Math.sin(t * 2 + i * 2.3);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = '#fff3b0';
            S.star4(g, rnd(i * 3.3) * W, rnd(i * 7.1) * 0.35 * H, 8 * u * tw);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('candles', 'Candles (remembrance)', 'faith', ['#fbf6ec', '#ffb347'], (g, W, H, t, P, u) => {
        vignette(g, W, H, '#000000', 0.7, 0.3);
        const cnt = Math.max(5, Math.round(W / (110 * u)));
        for (let i = 0; i < cnt; i++) {
            const x = ((i + 0.5) * W) / cnt + (rnd(i * 3.3) - 0.5) * 30 * u;
            const h = (70 + rnd(i * 5.1) * 90) * u;
            S.candle(g, x, H - 20 * u - h, 30 * u, h, t, P[0], i * 2.1);
        }
        const gr = g.createLinearGradient(0, H - 260 * u, 0, H);
        gr.addColorStop(0, 'rgba(255,170,70,0)');
        gr.addColorStop(1, 'rgba(255,170,70,.22)');
        g.fillStyle = gr;
        g.fillRect(0, H - 260 * u, W, 260 * u);
    }, { quiet: true });

    // ---- Love & flowers --------------------------------------------------

    frame('hearts', 'Hearts', 'love', ['#ff4d6d', '#ff8fab', '#ffd6e0'], (g, W, H, t, P, u) => {
        const pts = around(W, H, 48 * u, 96 * u);
        const head = (t * 0.35) % 1;
        pts.forEach(([x, y], i) => {
            const q = i / pts.length;
            const d = Math.min(Math.abs(q - head), 1 - Math.abs(q - head));
            const bump = Math.max(0, 1 - d * 12);
            const s = (i % 2 ? 34 : 46) * u * (1 + 0.35 * bump);
            g.fillStyle = P[i % P.length];
            S.heart(g, x, y + s * 0.2, s);
            g.fill();
        });
    });

    frame('flowers', 'Flower corners', 'love', ['#ff8fab', '#ffd166', '#c77dff', '#ffffff', '#3f8f4a'], (g, W, H, t, P, u) => {
        const corner = (cx, cy, sx, sy, seed) => {
            g.save();
            g.translate(cx, cy);
            g.scale(sx * 1.7, sy * 1.7);
            g.fillStyle = P[4];
            for (let i = 0; i < 6; i++) {
                S.leaf(g, 0, 0, (90 + rnd(seed + i) * 70) * u, 20 * u, 0.1 + i * 0.25 + Math.sin(t + i) * 0.03);
                g.fill();
            }
            [[60, 40, 34], [120, 30, 26], [40, 110, 28], [100, 95, 22], [160, 70, 18], [70, 160, 18]].forEach(([x, y, r], i) => {
                const grow = R.ease.back(clamp((t - i * 0.12) / 0.8, 0, 1));
                if (grow <= 0) return;
                g.save();
                g.translate(x * u, y * u);
                g.scale(grow, grow);
                S.flower(g, 0, 0, r * u, i % 2 ? 6 : 5, P[(i + seed) % 4], P[1], t * 0.2 + i);
                g.restore();
            });
            g.restore();
        };
        corner(0, 0, 1, 1, 0);
        corner(W, 0, -1, 1, 1);
        corner(0, H, 1, -1, 2);
        corner(W, H, -1, -1, 3);
        F.particles.petals(g, 0.12, W, H, t, u, {});
    });

    // ---- Seasons & harvest ---------------------------------------------

    frame('harvest', 'Palay field', 'season', ['#e1b12c', '#4c9a2a', '#ffc94a'], (g, W, H, t, P, u) => {
        const gr = g.createLinearGradient(0, H - 300 * u, 0, H);
        gr.addColorStop(0, 'rgba(225,177,44,0)');
        gr.addColorStop(1, 'rgba(225,177,44,.35)');
        g.fillStyle = gr;
        g.fillRect(0, H - 300 * u, W, 300 * u);
        S.glow(g, W - 60 * u, 60 * u, 260 * u, P[2], 0.5);
        g.fillStyle = P[2];
        S.circle(g, W - 60 * u, 60 * u, 60 * u);
        g.fill();
        const cnt = Math.round(W / (42 * u));
        for (let i = 0; i < cnt; i++) {
            const x = ((i + 0.5) * W) / cnt + (rnd(i * 2.2) - 0.5) * 16 * u;
            const h = (230 + rnd(i * 4.1) * 140) * u;
            S.palay(g, x, H + 6 * u, h, Math.sin(t * 1.3 + i * 0.35) * 0.07 + 0.04, R.shade(P[1], 0.85 + rnd(i) * 0.3), R.shade(P[0], 0.9 + rnd(i * 3) * 0.2));
        }
    });

    frame('summer', 'Summer sun & waves', 'season', ['#ffc94a', '#00b4d8', '#0077b6', '#3f8f4a'], (g, W, H, t, P, u) => {
        g.save();
        g.translate(W - 30 * u, 30 * u);
        g.rotate(t * 0.25);
        g.fillStyle = R.hexA(P[0], 0.85);
        for (let i = 0; i < 16; i++) {
            g.rotate(TAU / 16);
            g.beginPath();
            g.moveTo(-16 * u, -150 * u);
            g.lineTo(0, -235 * u);
            g.lineTo(16 * u, -150 * u);
            g.fill();
        }
        g.restore();
        g.fillStyle = S.rad(g, W - 60 * u, 60 * u, 150 * u, ['#fff3b0', P[0]]);
        S.circle(g, W - 30 * u, 30 * u, 132 * u);
        g.fill();
        [[P[1], 0, 100], [P[2], 1.3, 56]].forEach(([col, ph, hgt]) => {
            g.fillStyle = col;
            g.beginPath();
            g.moveTo(0, H);
            for (let x = 0; x <= W; x += 10 * u) g.lineTo(x, H - hgt * u - Math.sin(x / (80 * u) + t * 2 + ph) * 12 * u);
            g.lineTo(W, H);
            g.closePath();
            g.fill();
        });
        g.save();
        g.translate(0, 0);
        g.rotate(Math.sin(t * 1.2) * 0.04);
        g.fillStyle = P[3];
        for (let i = 0; i < 6; i++) {
            S.leaf(g, -10 * u, -10 * u, (260 + i * 16) * u, 40 * u, 0.2 + i * 0.22);
            g.fill();
        }
        g.restore();
    });

    frame('rainy', 'Rainy day', 'season', ['#8aa1b8', '#5d7186'], (g, W, H, t, P, u) => {
        F.particles.rain(g, 0.5, W, H, t, u, {});
        const drift = (t * 12 * u) % (240 * u);
        for (let k = 0; k < 2; k++) {
            g.fillStyle = k ? P[1] : P[0];
            for (let x = -240 * u + drift * (k ? 0.6 : 1); x < W + 240 * u; x += 120 * u) {
                const r = (60 + rnd(Math.round(x / u) * 0.01 + k) * 30) * u;
                S.circle(g, x, (k ? 10 : 30) * u, r);
                g.fill();
            }
        }
    });

    // ---- Halloween --------------------------------------------------------

    frame('halloween', 'Cobwebs & bats', 'spooky', ['#2a1840', '#ffd27a', '#ffffff'], (g, W, H, t, P, u) => {
        vignette(g, W, H, P[0], 0.7, 0.35);
        const m = Math.min(W, H), r = 0.3 * m;
        for (const [cx, sx] of [[0, 1], [W, -1]]) {
            g.save();
            g.translate(cx, 0);
            g.scale(sx, 1);
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.lineWidth = 1.4 * u;
            const spokes = 6;
            for (let i = 0; i <= spokes; i++) {
                const a = (i / spokes) * (Math.PI / 2);
                g.beginPath();
                g.moveTo(0, 0);
                g.lineTo(Math.cos(a) * r, Math.sin(a) * r);
                g.stroke();
            }
            for (let k = 1; k <= 5; k++) {
                g.beginPath();
                for (let i = 0; i <= spokes; i++) {
                    const a = (i / spokes) * (Math.PI / 2);
                    const rr = (k / 5.5) * r;
                    const x = Math.cos(a) * rr, y = Math.sin(a) * rr;
                    if (i) {
                        const pa = ((i - 0.5) / spokes) * (Math.PI / 2);
                        g.quadraticCurveTo(Math.cos(pa) * rr * 0.88, Math.sin(pa) * rr * 0.88, x, y);
                    } else g.moveTo(x, y);
                }
                g.stroke();
            }
            g.restore();
        }
        const sy = 0.2 * H + Math.sin(t * 1.4) * 30 * u;
        g.strokeStyle = 'rgba(255,255,255,.6)';
        g.beginPath();
        g.moveTo(0.22 * m, 0);
        g.lineTo(0.22 * m, sy);
        g.stroke();
        S.dot(g, 0.22 * m, sy + 10 * u, 12 * u, '#111111');
        S.glow(g, W - 0.16 * m, 0.34 * m, 0.16 * m, P[1], 0.35);
        g.fillStyle = P[1];
        S.circle(g, W - 0.16 * m, 0.34 * m, 0.08 * m);
        g.fill();
        F.particles.bats(g, 0.35, W, H * 0.5, t, u, {});
    });

    // ---- Simple -----------------------------------------------------------

    frame('graduation', 'Gold laurels', 'basic', ['#d4af37', '#1b1f2e'], (g, W, H, t, P, u) => {
        g.strokeStyle = P[0];
        g.lineWidth = 5 * u;
        g.strokeRect(26 * u, 26 * u, W - 52 * u, H - 52 * u);
        g.lineWidth = 2 * u;
        g.strokeRect(42 * u, 42 * u, W - 84 * u, H - 84 * u);
        const m = Math.min(W, H);
        // a laurel branch up from each bottom corner, its leaves growing in
        for (const side of [-1, 1]) {
            const x0 = side < 0 ? 0.1 * W : 0.9 * W, y0 = H - 0.06 * m;
            const cx = side < 0 ? 0.04 * W : 0.96 * W, cy = H - 0.28 * m;
            const x1 = side < 0 ? 0.12 * W : 0.88 * W, y1 = H - 0.52 * m;
            const at = (q) => [(1 - q) * (1 - q) * x0 + 2 * (1 - q) * q * cx + q * q * x1, (1 - q) * (1 - q) * y0 + 2 * (1 - q) * q * cy + q * q * y1];
            g.strokeStyle = R.shade(P[0], 0.85);
            g.lineWidth = 5 * u;
            g.lineCap = 'round';
            g.beginPath();
            for (let i = 0; i <= 20; i++) {
                const [x, y] = at(i / 20);
                if (i) g.lineTo(x, y);
                else g.moveTo(x, y);
            }
            g.stroke();
            for (let i = 1; i <= 10; i++) {
                const q = i / 10.5;
                const [x, y] = at(q);
                const [nx, ny] = at(Math.min(1, q + 0.02));
                const dir = Math.atan2(ny - y, nx - x);
                const grow = clamp(t * 1.6 - i * 0.1, 0, 1);
                if (grow <= 0) continue;
                const len = (56 - i * 2.4) * u * grow;
                g.fillStyle = S.lin(g, x - len, y, x + len, y, [R.shade(P[0], 1.35), P[0], R.shade(P[0], 0.8)]);
                S.leaf(g, x, y, len, len * 0.3, dir - 0.75);
                g.fill();
                S.leaf(g, x, y, len, len * 0.3, dir + 0.75);
                g.fill();
            }
            const [tx, ty] = at(1);
            S.leaf(g, tx, ty, 40 * u * clamp(t * 1.6 - 1.1, 0, 1), 12 * u, Math.atan2(y1 - cy, x1 - cx));
            g.fill();
        }
        for (let i = 0; i < 10; i++) {
            const tw = Math.sin(t * 2.4 + i * 2);
            if (tw <= 0) continue;
            g.globalAlpha = tw;
            g.fillStyle = '#fff3b0';
            S.star4(g, rnd(i * 4.4) * W, rnd(i * 2.9) * H, 12 * u * tw);
            g.fill();
        }
        g.globalAlpha = 1;
    });

    frame('neon', 'Neon border', 'basic', ['#ff2fd6', '#22d3ee'], (g, W, H, t, P, u) => {
        let on = 1;
        if (t < 0.9) on = rnd(Math.floor(t * 20)) > 0.45 ? 1 : 0.15;
        else on = 0.85 + 0.15 * Math.sin(t * 3);
        const r = 40 * u, inset = 40 * u;
        g.globalAlpha = on;
        g.shadowColor = P[0];
        g.shadowBlur = 34 * u;
        g.strokeStyle = P[0];
        g.lineWidth = 9 * u;
        R.roundRect(g, inset, inset, W - 2 * inset, H - 2 * inset, r);
        g.stroke();
        g.shadowBlur = 0;
        g.strokeStyle = '#ffffff';
        g.lineWidth = 2.5 * u;
        g.stroke();
        g.shadowColor = P[1];
        g.shadowBlur = 20 * u;
        g.strokeStyle = P[1];
        g.lineWidth = 3 * u;
        R.roundRect(g, inset + 20 * u, inset + 20 * u, W - 2 * inset - 40 * u, H - 2 * inset - 40 * u, r * 0.7);
        g.stroke();
        g.shadowBlur = 0;
        g.globalAlpha = 1;
    });

    frame('brand', 'Brand colour border', 'basic', ['@primary', '@accent', '#ffffff'], (g, W, H, t, P, u) => {
        const inset = 20 * u;
        let stroke = P[0];
        if (g.createConicGradient) {
            const cg = g.createConicGradient(t * 0.8, W / 2, H / 2);
            cg.addColorStop(0, P[0]);
            cg.addColorStop(0.5, P[1]);
            cg.addColorStop(1, P[0]);
            stroke = cg;
        }
        g.strokeStyle = stroke;
        g.lineWidth = 18 * u;
        R.roundRect(g, inset, inset, W - 2 * inset, H - 2 * inset, 44 * u);
        g.stroke();
        g.strokeStyle = P[2];
        g.lineWidth = 6 * u;
        g.lineCap = 'round';
        const L = 70 * u, c = 60 * u;
        for (const [x, y, sx, sy] of [[c, c, 1, 1], [W - c, c, -1, 1], [c, H - c, 1, -1], [W - c, H - c, -1, -1]]) {
            g.beginPath();
            g.moveTo(x, y + sy * L);
            g.lineTo(x, y);
            g.lineTo(x + sx * L, y);
            g.stroke();
        }
    });

    frame('film', 'Film strip', 'basic', ['#111111', '#f5f0e6'], (g, W, H, t, P, u) => {
        const band = 64 * u, hole = 26 * u, gap = 54 * u;
        const vertical = H >= W;
        g.fillStyle = P[0];
        if (vertical) {
            g.fillRect(0, 0, band, H);
            g.fillRect(W - band, 0, band, H);
        } else {
            g.fillRect(0, 0, W, band);
            g.fillRect(0, H - band, W, band);
        }
        g.fillStyle = P[1];
        const off = (t * 120 * u) % gap;
        const len = vertical ? H : W;
        for (let p = -gap + off; p < len + gap; p += gap) {
            for (const side of [0, 1]) {
                if (vertical) R.roundRect(g, side ? W - band / 2 - hole / 2 : band / 2 - hole / 2, p, hole, hole * 1.3, 5 * u);
                else R.roundRect(g, p, side ? H - band / 2 - hole * 0.65 : band / 2 - hole * 0.65, hole * 1.3, hole, 5 * u);
                g.fill();
            }
        }
    });

    frame('polaroid', 'Polaroid', 'basic', ['#fbfaf7'], (g, W, H, t, P, u) => {
        const m = Math.min(W, H);
        const side = 0.05 * m, bottom = H > W ? 0.2 * H : 0.18 * H;
        g.save();
        g.beginPath();
        g.rect(0, 0, W, H);
        g.rect(side, side, W - 2 * side, H - side - bottom);
        g.clip('evenodd');
        g.fillStyle = P[0];
        g.fillRect(0, 0, W, H);
        g.restore();
        g.strokeStyle = 'rgba(0,0,0,.18)';
        g.lineWidth = 3 * u;
        g.strokeRect(side, side, W - 2 * side, H - side - bottom);
    });

    // ------------------------------------------------------------------
    // Drawing a frame item
    // ------------------------------------------------------------------

    /** A frame item at t: over everything drawn so far, with its strength and fades. */
    D.drawFrame = function (ctx, item, t, W, H) {
        const fr = item.frame || {};
        const def = FR[fr.key];
        if (!def) return;
        const local = t - item.start, len = R.len(item);
        let k = item.opacity === undefined ? 1 : clamp(Number(item.opacity), 0, 1);
        if (item.fadeIn > 0 && local < item.fadeIn) k *= clamp(local / item.fadeIn, 0, 1);
        if (item.fadeOut > 0 && len - local < item.fadeOut) k *= clamp((len - local) / item.fadeOut, 0, 1);
        if (k <= 0.002) return;
        const speed = fr.speed === undefined || fr.speed === null ? 1 : clamp(Number(fr.speed), 0, 4);
        ctx.save();
        const cw = ctx.canvas.width, ch = ctx.canvas.height;
        // mirrored (flipX / flipY): both = turned upside down
        ctx.setTransform(item.flipX ? -1 : 1, 0, 0, item.flipY ? -1 : 1, item.flipX ? cw : 0, item.flipY ? ch : 0);
        ctx.globalAlpha = k;
        ctx.globalCompositeOperation = 'source-over';
        ctx.filter = 'none';
        try {
            def.draw(ctx, cw, ch, (Math.max(0, local) + (Number(fr.t0) || 0)) * speed, D.palette(def, fr), Math.min(cw, ch) / 1080, F.colors());
        } finally {
            ctx.restore();
        }
    };
    /** The colours a frame starts with (brand tokens filled in). */
    D.frameColors = (key) => D.palette(FR[key] || { colors: [] }, null);

    /** A frame over a sample picture for a panel tile (w × h of g) at time t. */
    D.paintFrame = function (g, spec, w, h, t, src) {
        const fr = typeof spec === 'string' ? { key: spec } : spec;
        const def = FR[fr.key];
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        const s = src || F.sample('a', w, h);
        g.drawImage(s.el, 0, 0, w, h);
        if (def) {
            try {
                def.draw(g, w, h, t || 0, D.palette(def, fr), Math.min(w, h) / 1080 * 1.6, F.colors());
            } catch (e) { /* preview only */ }
        }
        g.restore();
    };
})();
