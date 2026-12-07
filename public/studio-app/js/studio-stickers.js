/*
 * Meetly Studio compositor (ported from DS AXIS Studio): stickers for the video editor (Studio.R.STICKERS), loaded
 * after studio-fx.js.
 *
 * A sticker is an item of type 'sticker' on an overlay track:
 *   { type: 'sticker', sticker: { key, colors?: [hex...], text?, speed? }, box: { x, y, w, rot },
 *     enter, exit, loop, opacity, shadow, outline, flipX, flipY }
 * Each is drawn in code (no image files), so it is sharp at any size, takes
 * the brand's colours (or its own), and most move on their own: a parol's
 * lights run, a candle flickers, a lantern swings. key 'emoji' draws
 * sticker.text in the colour emoji font; the badges (burst, ribbon, price
 * tag...) write sticker.text; 'baybayin' writes what is typed in baybayin.
 *
 * Every random thing follows the sticker's own time (R.rnd), so the preview
 * and the MP4 export draw the same frames.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const rnd = R.rnd;
    const D = R.deco = R.deco || {};

    // ------------------------------------------------------------------
    // Shapes (also used by the frames and the falling things, studio-decor.js)
    // ------------------------------------------------------------------

    const S = R.shapes = {};

    S.star = function (g, x, y, r, n, inner, rot) {
        n = n || 5;
        inner = inner === undefined ? 0.45 : inner;
        rot = rot === undefined ? -Math.PI / 2 : rot;
        g.beginPath();
        for (let i = 0; i < n * 2; i++) {
            const rr = i % 2 ? r * inner : r;
            const a = rot + (i * Math.PI) / n;
            if (i) g.lineTo(x + Math.cos(a) * rr, y + Math.sin(a) * rr);
            else g.moveTo(x + Math.cos(a) * rr, y + Math.sin(a) * rr);
        }
        g.closePath();
    };
    S.circle = function (g, x, y, r) {
        g.beginPath();
        g.arc(x, y, Math.max(0.01, r), 0, TAU);
    };
    S.dot = function (g, x, y, r, col) {
        g.fillStyle = col;
        S.circle(g, x, y, r);
        g.fill();
    };
    S.heart = function (g, x, y, s) {
        g.beginPath();
        g.moveTo(x, y + s * 0.38);
        g.bezierCurveTo(x - s * 1.05, y - s * 0.28, x - s * 0.5, y - s * 1.02, x, y - s * 0.45);
        g.bezierCurveTo(x + s * 0.5, y - s * 1.02, x + s * 1.05, y - s * 0.28, x, y + s * 0.38);
        g.closePath();
    };
    S.star4 = function (g, x, y, s) {
        g.beginPath();
        g.moveTo(x, y - s);
        g.quadraticCurveTo(x + s * 0.14, y - s * 0.14, x + s, y);
        g.quadraticCurveTo(x + s * 0.14, y + s * 0.14, x, y + s);
        g.quadraticCurveTo(x - s * 0.14, y + s * 0.14, x - s, y);
        g.quadraticCurveTo(x - s * 0.14, y - s * 0.14, x, y - s);
        g.closePath();
    };
    S.glow = function (g, x, y, r, col, a) {
        const rgb = R.hexA(col, 1);
        const gr = g.createRadialGradient(x, y, 0, x, y, r);
        gr.addColorStop(0, R.hexA(col, a === undefined ? 0.6 : a));
        gr.addColorStop(1, typeof rgb === 'string' && rgb.indexOf('rgba(') === 0 ? rgb.replace(/,1\)$/, ',0)') : 'rgba(255,255,255,0)');
        g.fillStyle = gr;
        S.circle(g, x, y, r);
        g.fill();
    };
    S.lin = function (g, x0, y0, x1, y1, stops) {
        const gr = g.createLinearGradient(x0, y0, x1, y1);
        stops.forEach((s, i) => gr.addColorStop(Array.isArray(s) ? s[0] : i / Math.max(1, stops.length - 1), Array.isArray(s) ? s[1] : s));
        return gr;
    };
    S.rad = function (g, x, y, r, stops) {
        const gr = g.createRadialGradient(x, y, 0, x, y, r);
        stops.forEach((s, i) => gr.addColorStop(Array.isArray(s) ? s[0] : i / Math.max(1, stops.length - 1), Array.isArray(s) ? s[1] : s));
        return gr;
    };

    /** An arc from a0 to a1 that goes round through angle via. */
    function arcVia(g, cx, cy, r, a0, a1, via) {
        const norm = (a) => ((a % TAU) + TAU) % TAU;
        const cw = norm(via - a0) < norm(a1 - a0);
        g.arc(cx, cy, r, a0, a1, !cw);
    }
    /** A crescent moon: the lit part of a circle of radius r, cut by a second circle off to one side (dir 1: opening right). */
    S.crescent = function (g, x, y, r, dir, thin) {
        dir = dir || 1;
        const r2 = r * 0.84;
        const cx2 = x + dir * r * (thin || 0.42), cy2 = y - r * 0.16;
        const dx = cx2 - x, dy = cy2 - y, d = Math.hypot(dx, dy);
        const a = (r * r - r2 * r2 + d * d) / (2 * d);
        const h = Math.sqrt(Math.max(0, r * r - a * a));
        const mx = x + (a * dx) / d, my = y + (a * dy) / d;
        const p1 = [mx + (h * dy) / d, my - (h * dx) / d], p2 = [mx - (h * dy) / d, my + (h * dx) / d];
        const away = Math.atan2(-dy, -dx);
        g.beginPath();
        arcVia(g, x, y, r, Math.atan2(p1[1] - y, p1[0] - x), Math.atan2(p2[1] - y, p2[0] - x), away);
        arcVia(g, cx2, cy2, r2, Math.atan2(p2[1] - cy2, p2[0] - cx2), Math.atan2(p1[1] - cy2, p1[0] - cx2), away);
        g.closePath();
    };
    /** A leaf pointing along angle a from (x, y). */
    S.leaf = function (g, x, y, len, wid, a) {
        g.save();
        g.translate(x, y);
        g.rotate(a || 0);
        g.beginPath();
        g.moveTo(0, 0);
        g.quadraticCurveTo(len * 0.45, -wid, len, 0);
        g.quadraticCurveTo(len * 0.45, wid, 0, 0);
        g.closePath();
        g.restore();
    };
    /** A flower of n round petals. */
    S.flower = function (g, x, y, r, n, petal, center, rot) {
        n = n || 5;
        g.fillStyle = petal;
        for (let i = 0; i < n; i++) {
            const a = (rot || 0) + (i * TAU) / n;
            g.beginPath();
            g.ellipse(x + Math.cos(a) * r * 0.55, y + Math.sin(a) * r * 0.55, r * 0.48, r * 0.34, a, 0, TAU);
            g.fill();
        }
        if (center) S.dot(g, x, y, r * 0.3, center);
    };
    S.snowflake = function (g, x, y, r, lw) {
        g.save();
        g.translate(x, y);
        g.lineCap = 'round';
        g.lineWidth = lw || r * 0.12;
        g.beginPath();
        for (let i = 0; i < 6; i++) {
            const a = (i * TAU) / 6;
            const c = Math.cos(a), s = Math.sin(a);
            g.moveTo(0, 0);
            g.lineTo(c * r, s * r);
            for (const [k, l] of [[0.5, 0.3], [0.75, 0.22]]) {
                const bx = c * r * k, by = s * r * k;
                for (const side of [-1, 1]) {
                    const b = a + side * 0.75;
                    g.moveTo(bx, by);
                    g.lineTo(bx + Math.cos(b) * r * l, by + Math.sin(b) * r * l);
                }
            }
        }
        g.stroke();
        g.restore();
    };
    /** A parol (the Filipino Christmas star lantern) of radius r at (x, y). P: [star, inner, tails]; t runs its lights. */
    S.parol = function (g, x, y, r, P, t, tails) {
        const pts = [];
        for (let i = 0; i < 10; i++) {
            const a = -Math.PI / 2 + (i * Math.PI) / 5;
            pts.push([x + Math.cos(a) * r * (i % 2 ? 0.5 : 1), y + Math.sin(a) * r * (i % 2 ? 0.5 : 1)]);
        }
        if (tails !== false) {
            g.lineCap = 'round';
            [[pts[4], -1], [pts[6], 1]].forEach(([p, side], j) => {
                for (let k = 0; k < 2; k++) {
                    const sway = Math.sin(t * 2 + j + k) * r * 0.12;
                    g.strokeStyle = k ? P[2] : P[1];
                    g.lineWidth = r * 0.07;
                    g.beginPath();
                    g.moveTo(p[0], p[1]);
                    g.bezierCurveTo(p[0] + side * r * 0.1, p[1] + r * 0.5, p[0] + sway - side * r * 0.2, p[1] + r * 0.8, p[0] + sway + side * r * (0.05 + k * 0.12), p[1] + r * 1.35);
                    g.stroke();
                }
            });
        }
        g.lineWidth = r * 0.08;
        g.strokeStyle = P[1];
        S.circle(g, x, y, r * 1.08);
        g.stroke();
        S.star(g, x, y, r, 5, 0.5);
        g.fillStyle = S.lin(g, x, y - r, x, y + r, [R.shade(P[0], 1.25), P[0], R.shade(P[0], 0.7)]);
        g.fill();
        g.lineWidth = r * 0.05;
        g.strokeStyle = '#fff6d8';
        g.stroke();
        S.star(g, x, y, r * 0.55, 5, 0.5);
        g.fillStyle = P[1];
        g.fill();
        S.glow(g, x, y, r * 0.42, '#fff6c8', 0.95);
        pts.forEach((p, i) => {
            const on = 0.35 + 0.65 * (0.5 + 0.5 * Math.sin(t * 6 - i * 1.3));
            g.globalAlpha *= on;
            S.dot(g, p[0], p[1], r * 0.075, i % 2 ? '#fff8c4' : P[1]);
            g.globalAlpha /= on;
        });
    };
    /** A hanging lantern: dome, glowing panes, finial (x, y the hook). */
    S.lantern = function (g, x, y, s, P, t, seed) {
        const fl = 0.75 + 0.25 * Math.sin(t * 9 + (seed || 0)) * Math.sin(t * 5.3 + 1);
        S.glow(g, x, y + s * 0.62, s * 0.62, P[1], 0.45 * fl);
        g.strokeStyle = P[0];
        g.lineWidth = s * 0.04;
        S.circle(g, x, y + s * 0.03, s * 0.05);
        g.stroke();
        g.fillStyle = P[0];
        g.beginPath();
        g.moveTo(x - s * 0.06, y + s * 0.18);
        g.quadraticCurveTo(x, y + s * 0.02, x + s * 0.06, y + s * 0.18);
        g.fill();
        g.beginPath();
        g.ellipse(x, y + s * 0.3, s * 0.2, s * 0.14, 0, Math.PI, 0);
        g.lineTo(x + s * 0.24, y + s * 0.33);
        g.lineTo(x - s * 0.24, y + s * 0.33);
        g.closePath();
        g.fill();
        const top = y + s * 0.33, mid = y + s * 0.5, low = y + s * 0.86, bot = y + s * 0.98;
        g.beginPath();
        g.moveTo(x - s * 0.2, top);
        g.lineTo(x + s * 0.2, top);
        g.lineTo(x + s * 0.3, mid);
        g.lineTo(x + s * 0.3, low);
        g.lineTo(x + s * 0.14, bot);
        g.lineTo(x - s * 0.14, bot);
        g.lineTo(x - s * 0.3, low);
        g.lineTo(x - s * 0.3, mid);
        g.closePath();
        g.fillStyle = S.rad(g, x, y + s * 0.66, s * 0.4, ['#fffbe6', R.hexA(P[1], 0.95), R.hexA(R.shade(P[1], 0.6), 0.95)].map((c, i) => [i / 2, c]));
        g.globalAlpha *= 0.85 + 0.15 * fl;
        g.fill();
        g.globalAlpha /= 0.85 + 0.15 * fl;
        g.lineWidth = s * 0.035;
        g.strokeStyle = P[0];
        g.stroke();
        g.beginPath();
        for (const k of [-0.1, 0.1]) {
            g.moveTo(x + s * k, top);
            g.lineTo(x + s * k * 1.4, mid);
            g.lineTo(x + s * k * 1.4, low);
            g.lineTo(x + s * k * 0.8, bot);
        }
        g.moveTo(x - s * 0.3, mid);
        g.lineTo(x + s * 0.3, mid);
        g.moveTo(x - s * 0.3, low);
        g.lineTo(x + s * 0.3, low);
        g.stroke();
        g.fillStyle = P[0];
        g.beginPath();
        g.moveTo(x - s * 0.08, bot);
        g.lineTo(x, bot + s * 0.12);
        g.lineTo(x + s * 0.08, bot);
        g.fill();
    };
    /** A round red Chinese lantern hanging from (x, y). */
    S.cnLantern = function (g, x, y, s, P, t, seed) {
        const fl = 0.8 + 0.2 * Math.sin(t * 7 + (seed || 0));
        g.strokeStyle = P[1];
        g.lineWidth = s * 0.03;
        g.beginPath();
        g.moveTo(x, y);
        g.lineTo(x, y + s * 0.14);
        g.stroke();
        S.glow(g, x, y + s * 0.5, s * 0.6, P[0], 0.35 * fl);
        g.fillStyle = P[1];
        R.roundRect(g, x - s * 0.17, y + s * 0.13, s * 0.34, s * 0.08, s * 0.02);
        g.fill();
        g.fillStyle = S.rad(g, x - s * 0.08, y + s * 0.42, s * 0.48, [[0, R.shade(P[0], 1.45)], [0.55, P[0]], [1, R.shade(P[0], 0.62)]]);
        g.beginPath();
        g.ellipse(x, y + s * 0.47, s * 0.4, s * 0.28, 0, 0, TAU);
        g.fill();
        g.strokeStyle = R.hexA(P[1], 0.75);
        g.lineWidth = s * 0.018;
        for (const k of [0.15, 0.55, 0.85]) {
            g.beginPath();
            g.ellipse(x, y + s * 0.47, s * 0.4 * k, s * 0.28, 0, 0, TAU);
            g.stroke();
        }
        g.fillStyle = P[1];
        R.roundRect(g, x - s * 0.17, y + s * 0.73, s * 0.34, s * 0.08, s * 0.02);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = s * 0.025;
        const sw = Math.sin(t * 2.2 + (seed || 0)) * s * 0.04;
        g.beginPath();
        for (let k = -2; k <= 2; k++) {
            g.moveTo(x + k * s * 0.02, y + s * 0.8);
            g.lineTo(x + k * s * 0.03 + sw, y + s * 1.05);
        }
        g.stroke();
    };
    /** A bulb of a string of lights (on: 0..1). */
    S.bulb = function (g, x, y, r, col, on, a) {
        if (on > 0.05) S.glow(g, x, y + r * 0.6, r * 3.2, col, 0.5 * on);
        g.save();
        g.translate(x, y);
        g.rotate(a || 0);
        g.fillStyle = '#3d4a3d';
        g.fillRect(-r * 0.45, -r * 0.4, r * 0.9, r * 0.7);
        g.fillStyle = on > 0.5 ? R.mix(col, '#ffffff', 0.25 * on) : R.shade(col, 0.7 + 0.3 * on);
        g.beginPath();
        g.ellipse(0, r * 1.05, r * 0.62, r * 0.9, 0, 0, TAU);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,' + (0.25 + 0.5 * on).toFixed(2) + ')';
        g.beginPath();
        g.ellipse(-r * 0.2, r * 0.8, r * 0.14, r * 0.32, 0, 0, TAU);
        g.fill();
        g.restore();
    };
    /** A fiesta pennant (banderita) hanging from (x, y). */
    S.pennant = function (g, x, y, w, h, col, a) {
        g.save();
        g.translate(x, y);
        g.rotate(a || 0);
        g.fillStyle = col;
        g.beginPath();
        g.moveTo(-w / 2, 0);
        g.lineTo(w / 2, 0);
        g.lineTo(0, h);
        g.closePath();
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.18)';
        g.beginPath();
        g.moveTo(-w / 2, 0);
        g.lineTo(0, 0);
        g.lineTo(0, h);
        g.closePath();
        g.fill();
        g.restore();
    };
    /** A candle on a dish; its flame flickers. */
    S.candle = function (g, x, y, w, h, t, wax, seed) {
        const sd = seed || 0;
        const fl = 1 + 0.12 * Math.sin(t * 13 + sd) + 0.08 * Math.sin(t * 23.7 + sd * 2);
        const sway = Math.sin(t * 3.1 + sd) * w * 0.12;
        S.glow(g, x, y - h * 0.08, h * 0.9, '#ffb347', 0.38 * fl);
        g.fillStyle = S.lin(g, x - w / 2, 0, x + w / 2, 0, [R.shade(wax, 0.82), wax, R.shade(wax, 0.88)]);
        R.roundRect(g, x - w / 2, y, w, h, w * 0.18);
        g.fill();
        g.fillStyle = R.mix(wax, '#ffffff', 0.4);
        g.beginPath();
        g.ellipse(x, y + w * 0.04, w / 2, w * 0.14, 0, 0, TAU);
        g.fill();
        g.strokeStyle = '#3a2a1a';
        g.lineWidth = w * 0.07;
        g.beginPath();
        g.moveTo(x, y);
        g.lineTo(x, y - w * 0.22);
        g.stroke();
        S.flame(g, x + sway, y - w * 0.2, w * 0.36, w * 1.05 * fl);
    };
    /** A flame standing on (x, y), fw wide and fh tall. */
    S.flame = function (g, fx, fy, fw, fh) {
        g.fillStyle = S.lin(g, fx, fy - fh, fx, fy, [[0, 'rgba(255,240,180,.0)'], [0.15, '#ffe38a'], [0.6, '#ffb02e'], [1, '#ff6a00']]);
        g.beginPath();
        g.moveTo(fx, fy - fh);
        g.bezierCurveTo(fx + fw, fy - fh * 0.45, fx + fw, fy, fx, fy);
        g.bezierCurveTo(fx - fw, fy, fx - fw, fy - fh * 0.45, fx, fy - fh);
        g.fill();
        g.fillStyle = 'rgba(255,255,240,.85)';
        g.beginPath();
        g.ellipse(fx, fy - fh * 0.22, fw * 0.32, fh * 0.2, 0, 0, TAU);
        g.fill();
    };
    /** A bat, wings at flap (-1..1). */
    S.bat = function (g, x, y, s, flap, col) {
        g.save();
        g.translate(x, y);
        g.fillStyle = col;
        for (const side of [-1, 1]) {
            g.save();
            g.scale(side, 1);
            g.beginPath();
            const wy = -flap * s * 0.35;
            g.moveTo(s * 0.08, -s * 0.05);
            g.quadraticCurveTo(s * 0.35, wy - s * 0.25, s * 0.95, wy - s * 0.1);
            g.quadraticCurveTo(s * 0.8, wy + s * 0.05, s * 0.72, wy + s * 0.2);
            g.quadraticCurveTo(s * 0.6, wy + s * 0.05, s * 0.48, wy + s * 0.22);
            g.quadraticCurveTo(s * 0.38, wy + s * 0.08, s * 0.25, wy + s * 0.2);
            g.quadraticCurveTo(s * 0.18, s * 0.05, s * 0.08, s * 0.12);
            g.closePath();
            g.fill();
            g.restore();
        }
        g.beginPath();
        g.ellipse(0, 0, s * 0.12, s * 0.2, 0, 0, TAU);
        g.fill();
        S.dot(g, -s * 0.045, -s * 0.06, s * 0.025, '#ffd27a');
        S.dot(g, s * 0.045, -s * 0.06, s * 0.025, '#ffd27a');
        g.fillStyle = col;
        g.beginPath();
        g.moveTo(-s * 0.1, -s * 0.12);
        g.lineTo(-s * 0.07, -s * 0.3);
        g.lineTo(-s * 0.02, -s * 0.16);
        g.lineTo(s * 0.02, -s * 0.16);
        g.lineTo(s * 0.07, -s * 0.3);
        g.lineTo(s * 0.1, -s * 0.12);
        g.fill();
        g.restore();
    };
    /** A dove in flight (flap -1..1), facing right. */
    S.dove = function (g, x, y, s, flap, col, branch) {
        g.save();
        g.translate(x, y);
        const line = R.shade(col, 0.82);
        g.fillStyle = col;
        g.strokeStyle = line;
        g.lineWidth = s * 0.025;
        // far wing
        g.save();
        g.globalAlpha *= 0.85;
        g.beginPath();
        g.moveTo(-s * 0.05, -s * 0.05);
        g.quadraticCurveTo(s * 0.05, -s * 0.5 - flap * s * 0.15, s * 0.3, -s * 0.62 - flap * s * 0.2);
        g.quadraticCurveTo(s * 0.2, -s * 0.25, s * 0.12, -s * 0.02);
        g.closePath();
        g.fill();
        g.stroke();
        g.restore();
        // body and tail
        g.beginPath();
        g.moveTo(s * 0.5, -s * 0.12);
        g.quadraticCurveTo(s * 0.35, s * 0.16, -s * 0.15, s * 0.12);
        g.lineTo(-s * 0.62, s * 0.26);
        g.lineTo(-s * 0.55, s * 0.08);
        g.lineTo(-s * 0.66, -s * 0.02);
        g.quadraticCurveTo(-s * 0.2, -s * 0.08, s * 0.25, -s * 0.2);
        g.quadraticCurveTo(s * 0.42, -s * 0.3, s * 0.5, -s * 0.12);
        g.closePath();
        g.fill();
        g.stroke();
        // head and beak
        S.circle(g, s * 0.42, -s * 0.18, s * 0.11);
        g.fill();
        g.fillStyle = '#f2a541';
        g.beginPath();
        g.moveTo(s * 0.52, -s * 0.2);
        g.lineTo(s * 0.64, -s * 0.16);
        g.lineTo(s * 0.52, -s * 0.13);
        g.fill();
        S.dot(g, s * 0.44, -s * 0.2, s * 0.022, '#1b1f2e');
        // near wing
        g.fillStyle = col;
        g.beginPath();
        g.moveTo(-s * 0.1, -s * 0.02);
        g.quadraticCurveTo(-s * 0.05, -s * 0.55 + flap * s * 0.3, -s * 0.42, -s * 0.72 + flap * s * 0.45);
        g.quadraticCurveTo(-s * 0.3, -s * 0.38, -s * 0.38, -s * 0.28 + flap * s * 0.1);
        g.quadraticCurveTo(-s * 0.15, -s * 0.2, -s * 0.22, -s * 0.06);
        g.quadraticCurveTo(s * 0.05, -s * 0.12, s * 0.2, -s * 0.08);
        g.closePath();
        g.fill();
        g.stroke();
        if (branch) {
            g.strokeStyle = '#4f7a28';
            g.lineWidth = s * 0.025;
            g.beginPath();
            g.moveTo(s * 0.58, -s * 0.14);
            g.quadraticCurveTo(s * 0.72, -s * 0.02, s * 0.86, s * 0.02);
            g.stroke();
            g.fillStyle = '#6a9a3a';
            for (const [px, py, a] of [[0.66, -0.08, 0.9], [0.74, -0.02, -0.5], [0.8, 0.0, 1.1], [0.86, 0.02, -0.2]]) {
                S.leaf(g, s * px, s * py, s * 0.12, s * 0.035, a);
                g.fill();
            }
        }
        g.restore();
    };
    /** A rice stalk (palay) from (x, y) up h, bending by sway, its grains heavy at the top. */
    S.palay = function (g, x, y, h, sway, stem, grain) {
        g.save();
        g.translate(x, y);
        g.rotate(sway);
        g.strokeStyle = stem;
        g.lineCap = 'round';
        g.lineWidth = h * 0.025;
        g.beginPath();
        g.moveTo(0, 0);
        g.quadraticCurveTo(h * 0.02, -h * 0.5, h * 0.05, -h * 0.8);
        g.stroke();
        g.fillStyle = stem;
        S.leaf(g, 0, -h * 0.15, h * 0.5, h * 0.04, -1.25);
        g.fill();
        S.leaf(g, h * 0.01, -h * 0.3, h * 0.45, h * 0.035, -1.95);
        g.fill();
        // the drooping head of grain
        g.strokeStyle = R.shade(grain, 0.8);
        g.lineWidth = h * 0.015;
        g.beginPath();
        g.moveTo(h * 0.05, -h * 0.8);
        g.quadraticCurveTo(h * 0.18, -h * 1.0, h * 0.3, -h * 0.72);
        g.stroke();
        g.fillStyle = grain;
        for (let i = 0; i < 9; i++) {
            const q = i / 8;
            const px = h * (0.05 + 0.25 * q), py = -h * (0.8 + 0.2 * Math.sin(q * Math.PI) - 0.08 * q);
            for (const side of [-1, 1]) {
                g.beginPath();
                g.ellipse(px + side * h * 0.025, py + h * 0.01, h * 0.022, h * 0.012, 0.9 + side * 0.5 + q, 0, TAU);
                g.fill();
            }
        }
        g.restore();
    };
    /** A starburst badge outline (n points). */
    S.burst = function (g, x, y, r, n, inner) {
        S.star(g, x, y, r, n || 16, inner || 0.82, 0);
    };

    // ------------------------------------------------------------------
    // Text on stickers
    // ------------------------------------------------------------------

    /** Writes text to fit maxW × maxH centred on (x, y). lines: up to 2 (split at the middle space). */
    function fitText(g, text, x, y, maxW, maxH, o, col, weight, lines) {
        text = String(text || '').trim();
        if (!text) return;
        const family = (o && o.font) || 'Poppins';
        let rows = [text];
        if ((lines || 1) > 1 && text.indexOf(' ') > 0) {
            g.font = R.font(weight || 900, 40, family);
            if (g.measureText(text).width > maxW * 1.1) {
                const sp = [...text.matchAll(/ /g)].map((m) => m.index);
                const mid = sp.reduce((b, i) => (Math.abs(i - text.length / 2) < Math.abs(b - text.length / 2) ? i : b), sp[0]);
                rows = [text.slice(0, mid), text.slice(mid + 1)];
            }
        }
        let px = maxH / rows.length / 1.08;
        g.font = R.font(weight || 900, px, family);
        const widest = Math.max(...rows.map((r) => g.measureText(r).width));
        if (widest > maxW) {
            px *= maxW / widest;
            g.font = R.font(weight || 900, px, family);
        }
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillStyle = col;
        rows.forEach((r, i) => g.fillText(r, x, y + (i - (rows.length - 1) / 2) * px * 1.05));
    }

    // ------------------------------------------------------------------
    // Baybayin: what is typed, written in the old Tagalog script
    // ------------------------------------------------------------------

    const BAY = { k: 'ᜃ', g: 'ᜄ', ng: 'ᜅ', t: 'ᜆ', d: 'ᜇ', r: 'ᜇ', n: 'ᜈ', p: 'ᜉ', b: 'ᜊ', m: 'ᜋ', y: 'ᜌ', l: 'ᜎ', w: 'ᜏ', s: 'ᜐ', h: 'ᜑ' };
    const BAY_V = { a: 'ᜀ', e: 'ᜁ', i: 'ᜁ', o: 'ᜂ', u: 'ᜂ' };
    const KUDLIT = { e: 'ᜒ', i: 'ᜒ', o: 'ᜓ', u: 'ᜓ' };
    const VIRAMA = '᜔';
    /**
     * "Wika" -> ᜏᜒᜃ: each consonant and the vowel after it are one letter; e/i
     * and o/u take a kudlit above or below; a consonant on its own takes the
     * virama. Letters not in Tagalog are written as they sound (f -> p,
     * v -> b, c -> k or s, j -> dy, z -> s, q -> k, x -> ks); "ng" is one letter.
     */
    R.toBaybayin = function (text) {
        let s = String(text || '').toLowerCase()
            .replace(/ñ/g, 'ny').replace(/f/g, 'p').replace(/v/g, 'b').replace(/z/g, 's').replace(/q/g, 'k').replace(/x/g, 'ks').replace(/j/g, 'dy')
            .replace(/c(?=[ei])/g, 's').replace(/c/g, 'k').replace(/ch/g, 'ts');
        let out = '';
        let i = 0;
        while (i < s.length) {
            const ch = s[i];
            if (ch === 'n' && s[i + 1] === 'g') {
                const v = s[i + 2];
                if (v && 'aeiou'.indexOf(v) >= 0) {
                    out += BAY.ng + (KUDLIT[v] || '');
                    i += 3;
                } else {
                    out += BAY.ng + VIRAMA;
                    i += 2;
                }
                continue;
            }
            if (BAY[ch]) {
                const v = s[i + 1];
                if (v && 'aeiou'.indexOf(v) >= 0) {
                    out += BAY[ch] + (KUDLIT[v] || '');
                    i += 2;
                } else {
                    out += BAY[ch] + VIRAMA;
                    i += 1;
                }
                continue;
            }
            if (BAY_V[ch]) {
                out += BAY_V[ch];
                i += 1;
                continue;
            }
            if (ch === ',') out += '᜵';
            else if (ch === '.' || ch === '!' || ch === '?') out += '᜶';
            else if (ch === ' ' || ch === '\n') out += ch;
            i += 1;
        }
        return out.replace(/ {2,}/g, ' ').trim();
    };
    R.BAYBAYIN_FONT = 'Noto Sans Tagalog';

    // ------------------------------------------------------------------
    // The stickers
    // ------------------------------------------------------------------

    /** Groups, in the order the panel shows them. */
    R.STICKER_CATS = {
        christmas: 'Christmas', newyear: 'New Year', lunar: 'Chinese New Year', love: 'Love', faith: 'Lent & Easter', islam: 'Ramadan & Eid',
        pinoy: 'Filipino', farm: 'Farm & nature', spooky: 'Undas & Halloween', party: 'Party & school', badge: 'Badges & social',
    };

    // def: { label, cat, ar (width / height), colors (hex or @primary...), text (a default when it writes one), draw(g, t, P, o) }
    // draw works in a box 100 high (and 100 × ar wide) around (0, 0).
    const ST = R.STICKERS = {};
    function add(key, label, cat, ar, colors, draw, more) {
        ST[key] = Object.assign({ key, label, cat, ar, colors, draw }, more || {});
    }

    // ---- Christmas ----------------------------------------------------

    add('parol', 'Parol', 'christmas', 0.78, ['#d62839', '#f4b41a', '#1f8a4c'], (g, t, P) => S.parol(g, 0, -14, 30, P, t));

    add('xmas-tree', 'Christmas tree', 'christmas', 0.8, ['#1f8a4c', '#f4b41a', '#d62839'], (g, t, P) => {
        g.fillStyle = '#7a4a26';
        g.fillRect(-6, 34, 12, 14);
        const tiers = [[-6, 38, 38], [-24, 16, 30], [-40, -6, 21]];
        tiers.forEach(([top, base, hw], i) => {
            g.fillStyle = S.lin(g, 0, top, 0, base, [R.shade(P[0], 1.2), P[0], R.shade(P[0], 0.72)]);
            g.beginPath();
            g.moveTo(0, top - 6);
            g.quadraticCurveTo(hw * 0.4, (top + base) / 2, hw, base);
            g.quadraticCurveTo(0, base + 5, -hw, base);
            g.quadraticCurveTo(-hw * 0.4, (top + base) / 2, 0, top - 6);
            g.fill();
            g.strokeStyle = P[1];
            g.lineWidth = 1.8;
            g.beginPath();
            g.moveTo(-hw * 0.78, base - 4 - i);
            g.quadraticCurveTo(0, base - 14 + i * 2, hw * 0.7, base - 10 - i);
            g.stroke();
        });
        const balls = [[-22, 30], [14, 32], [-4, 22], [24, 26], [-14, 10], [10, 6], [-6, -8], [6, -20], [-30, 34], [30, 35]];
        balls.forEach(([x, y], i) => {
            const on = (Math.floor(t * 2.2) + i) % 3 !== 0;
            if (on) S.glow(g, x, y, 7, '#fff3b0', 0.5);
            S.dot(g, x, y, 3.4, [P[2], P[1], '#4cc9f0', '#ffffff'][i % 4]);
        });
        g.save();
        g.translate(0, -44);
        g.rotate(Math.sin(t * 1.5) * 0.08);
        const s = 1 + 0.08 * Math.sin(t * 4);
        g.scale(s, s);
        S.glow(g, 0, 0, 16, '#fff3b0', 0.55);
        S.star(g, 0, 0, 9, 5, 0.45);
        g.fillStyle = P[1];
        g.fill();
        g.restore();
    });

    add('gift', 'Gift', 'christmas', 1, ['#d62839', '#f4b41a'], (g, t, P) => {
        const ph = t % 2.4;
        const hop = ph < 0.45 ? Math.sin((Math.PI * ph) / 0.45) * 9 : 0;
        g.fillStyle = S.lin(g, -34, 0, 34, 0, [P[0], R.shade(P[0], 0.8)]);
        g.fillRect(-32, -6, 64, 50);
        g.fillStyle = R.shade(P[0], 0.6);
        g.fillRect(-32, -6, 64, 5);
        g.fillStyle = P[1];
        g.fillRect(-6, -6, 12, 50);
        g.save();
        g.translate(0, -hop);
        g.rotate(hop * 0.01);
        g.fillStyle = R.shade(P[0], 1.12);
        g.fillRect(-37, -20, 74, 15);
        g.fillStyle = P[1];
        g.fillRect(-6, -20, 12, 15);
        g.fillStyle = P[1];
        g.strokeStyle = R.shade(P[1], 0.75);
        g.lineWidth = 2;
        for (const side of [-1, 1]) {
            g.beginPath();
            g.ellipse(side * 12, -27, 13, 8, side * -0.45, 0, TAU);
            g.fill();
            g.stroke();
        }
        S.dot(g, 0, -22, 6, R.shade(P[1], 0.9));
        g.restore();
        if (hop > 1) {
            g.fillStyle = '#fff6c2';
            for (let i = 0; i < 3; i++) {
                S.star4(g, -30 + i * 30, -40 - hop * 1.5 + i * 4, 3 + hop * 0.3);
                g.fill();
            }
        }
    });

    add('santa-hat', 'Santa hat', 'christmas', 1.1, ['#d62839', '#ffffff'], (g, t, P) => {
        g.save();
        g.translate(0, 30);
        g.rotate(Math.sin(t * 2) * 0.06);
        g.fillStyle = S.lin(g, -40, 0, 40, -60, [R.shade(P[0], 0.75), P[0], R.shade(P[0], 1.15)]);
        g.beginPath();
        g.moveTo(-40, 0);
        g.bezierCurveTo(-36, -40, -10, -66, 18, -62);
        g.bezierCurveTo(34, -60, 44, -46, 46, -30);
        g.bezierCurveTo(36, -42, 26, -44, 22, -40);
        g.bezierCurveTo(30, -28, 38, -14, 40, 0);
        g.closePath();
        g.fill();
        g.fillStyle = P[1];
        R.roundRect(g, -48, -10, 96, 22, 11);
        g.fill();
        g.fillStyle = 'rgba(0,0,0,.08)';
        for (let i = 0; i < 9; i++) S.circle(g, -40 + i * 10, 6, 3), g.fill();
        S.dot(g, 46, -30, 11, P[1]);
        g.restore();
    });

    add('bells', 'Bells', 'christmas', 1.15, ['#f4b41a', '#d62839', '#1f8a4c'], (g, t, P) => {
        [[-1, 0], [1, 1]].forEach(([side, k]) => {
            g.save();
            g.translate(side * 14, -24);
            g.rotate(side * 0.22 + Math.sin(t * 3 + k * Math.PI) * 0.22);
            g.fillStyle = S.lin(g, -18, 0, 18, 0, [R.shade(P[0], 0.75), R.shade(P[0], 1.25), P[0]]);
            g.beginPath();
            g.moveTo(-4, 0);
            g.bezierCurveTo(-16, 2, -14, 26, -24, 40);
            g.lineTo(24, 40);
            g.bezierCurveTo(14, 26, 16, 2, 4, 0);
            g.closePath();
            g.fill();
            g.fillStyle = R.shade(P[0], 0.7);
            g.fillRect(-25, 38, 50, 5);
            S.dot(g, Math.sin(t * 3 + k) * 4, 46, 5, R.shade(P[0], 0.6));
            g.restore();
        });
        g.fillStyle = P[2];
        S.leaf(g, 0, -26, 26, 9, -2.6);
        g.fill();
        S.leaf(g, 0, -26, 26, 9, -0.5);
        g.fill();
        g.fillStyle = P[1];
        for (const side of [-1, 1]) {
            g.beginPath();
            g.ellipse(side * 9, -30, 10, 6, side * -0.5, 0, TAU);
            g.fill();
        }
        S.dot(g, -3, -26, 4, P[1]);
        S.dot(g, 3, -24, 4, R.shade(P[1], 0.8));
    });

    add('candy-cane', 'Candy cane', 'christmas', 0.62, ['#d62839', '#ffffff'], (g, t, P) => {
        g.save();
        g.rotate(Math.sin(t * 1.4) * 0.06);
        const path = () => {
            g.beginPath();
            g.moveTo(8, 46);
            g.lineTo(8, -22);
            g.arc(-8, -22, 16, 0, Math.PI, true);
            g.lineTo(-24, -10);
        };
        g.lineCap = 'round';
        g.lineWidth = 14;
        g.strokeStyle = P[1];
        path();
        g.stroke();
        g.setLineDash([7, 8]);
        g.lineDashOffset = -t * 6;
        g.strokeStyle = P[0];
        path();
        g.stroke();
        g.setLineDash([]);
        g.lineWidth = 3;
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.beginPath();
        g.moveTo(4, 40);
        g.lineTo(4, -20);
        g.stroke();
        g.restore();
    });

    add('snowflake', 'Snowflake', 'christmas', 1, ['#ffffff', '#9ad1ff'], (g, t, P) => {
        g.save();
        g.rotate(t * 0.35);
        g.shadowColor = P[1];
        g.shadowBlur = 8;
        g.strokeStyle = P[0];
        S.snowflake(g, 0, 0, 44, 5);
        g.restore();
    });

    add('ornament', 'Ornament', 'christmas', 0.85, ['#d62839', '#f4b41a'], (g, t, P) => {
        g.save();
        g.translate(0, -46);
        g.rotate(Math.sin(t * 1.6) * 0.1);
        g.strokeStyle = P[1];
        g.lineWidth = 2;
        S.circle(g, 0, 2, 4);
        g.stroke();
        g.fillStyle = P[1];
        g.fillRect(-8, 6, 16, 9);
        g.fillStyle = S.rad(g, -12, 40, 46, [R.shade(P[0], 1.5), P[0], R.shade(P[0], 0.55)]);
        S.circle(g, 0, 50, 35);
        g.fill();
        g.save();
        S.circle(g, 0, 50, 35);
        g.clip();
        g.strokeStyle = P[1];
        g.lineWidth = 3;
        g.beginPath();
        for (let i = 0; i <= 10; i++) g.lineTo(-35 + i * 7, 48 + (i % 2 ? -6 : 6));
        g.stroke();
        g.fillStyle = P[1];
        for (let i = 0; i < 5; i++) S.dot(g, -24 + i * 12, 64, 2.4, P[1]);
        const sx = -30 + ((t * 30) % 90);
        g.fillStyle = 'rgba(255,255,255,.35)';
        g.beginPath();
        g.moveTo(sx, 10);
        g.lineTo(sx + 12, 10);
        g.lineTo(sx - 6, 90);
        g.lineTo(sx - 18, 90);
        g.fill();
        g.restore();
        g.fillStyle = 'rgba(255,255,255,.6)';
        g.beginPath();
        g.ellipse(-13, 38, 7, 11, 0.5, 0, TAU);
        g.fill();
        g.restore();
    });

    add('bibingka', 'Bibingka', 'christmas', 1.3, ['#e9a23b', '#4f8a2b'], (g, t, P) => {
        g.fillStyle = P[1];
        S.star(g, 0, 8, 56, 12, 0.86, 0.2);
        g.fill();
        g.fillStyle = S.rad(g, -10, -4, 50, [R.shade(P[0], 1.25), P[0], R.shade(P[0], 0.6)]);
        g.beginPath();
        g.ellipse(0, 4, 46, 28, 0, 0, TAU);
        g.fill();
        g.fillStyle = 'rgba(80,40,10,.35)';
        for (let i = 0; i < 14; i++) S.dot(g, -36 + rnd(i * 3.1) * 72, -12 + rnd(i * 5.7) * 30, 2, 'rgba(80,40,10,.35)');
        for (const [x, y] of [[-16, -2], [14, 6]]) {
            g.fillStyle = '#fbf6ec';
            g.beginPath();
            g.ellipse(x, y, 10, 7, 0.2, 0, TAU);
            g.fill();
            S.dot(g, x, y, 4, '#e67e22');
        }
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = 2.4;
        g.lineCap = 'round';
        for (let i = 0; i < 3; i++) {
            const p = (t * 0.6 + i / 3) % 1;
            g.globalAlpha = Math.sin(Math.PI * p) * 0.8;
            g.beginPath();
            const x = -16 + i * 16;
            g.moveTo(x, -26 - p * 18);
            g.bezierCurveTo(x + 6, -32 - p * 18, x - 6, -38 - p * 18, x, -44 - p * 18);
            g.stroke();
        }
        g.globalAlpha = 1;
    });

    // ---- New Year ----------------------------------------------------

    add('firework', 'Firework', 'newyear', 1, ['#f5c542', '#ff4f86', '#22d3ee'], (g, t, P) => {
        for (let b = 0; b < 2; b++) {
            const T = 1.9, p = ((t + b * 0.95) % T) / T;
            const r = (b ? 30 : 44) * R.ease.out(Math.min(1, p / 0.55));
            const al = 1 - Math.max(0, (p - 0.45) / 0.55);
            const cx = b ? 16 : -4, cy = b ? 14 : -6;
            const n = b ? 12 : 16;
            g.globalAlpha = al;
            g.lineCap = 'round';
            for (let i = 0; i < n; i++) {
                const a = (i * TAU) / n + b * 0.3;
                const col = P[(i + b) % P.length];
                g.strokeStyle = col;
                g.lineWidth = 2.6;
                g.beginPath();
                g.moveTo(cx + Math.cos(a) * r * 0.45, cy + Math.sin(a) * r * 0.45 + p * p * 6);
                g.lineTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r + p * p * 10);
                g.stroke();
                S.dot(g, cx + Math.cos(a) * r * 1.08, cy + Math.sin(a) * r * 1.08 + p * p * 12, 2.6, col);
            }
            g.globalAlpha = al * (p < 0.2 ? 1 : 0.5);
            S.glow(g, cx, cy, 16, '#fff6c8', 0.9);
        }
        g.globalAlpha = 1;
    });

    add('party-popper', 'Party popper', 'newyear', 1, ['#f5c542', '#ff4f86', '#22d3ee', '#8b5cf6'], (g, t, P) => {
        const T = 1.7, p = (t % T) / T;
        for (let i = 0; i < 18; i++) {
            const a = -Math.PI / 4 + (rnd(i * 2.3) - 0.5) * 1.5;
            const d = 62 * R.ease.out(Math.min(1, p * 1.6)) * (0.5 + rnd(i * 5.1) * 0.6);
            const x = -8 + Math.cos(a) * d, y = 2 + Math.sin(a) * d + p * p * 26;
            g.save();
            g.globalAlpha = 1 - Math.max(0, (p - 0.65) / 0.35);
            g.translate(x, y);
            g.rotate(t * 8 + i);
            g.fillStyle = P[i % P.length];
            if (i % 3) g.fillRect(-3.5, -1.8, 7, 3.6);
            else S.circle(g, 0, 0, 2.6), g.fill();
            g.restore();
        }
        g.save();
        g.beginPath();
        g.moveTo(-40, 42);
        g.lineTo(-18, -12);
        g.lineTo(12, 18);
        g.closePath();
        g.clip();
        for (let i = 0; i < 7; i++) {
            g.fillStyle = i % 2 ? P[0] : P[1];
            g.save();
            g.translate(-40, 42);
            g.rotate(-Math.PI / 4);
            g.fillRect(i * 9, -40, 9, 80);
            g.restore();
        }
        g.restore();
        g.fillStyle = R.shade(P[1], 0.75);
        g.beginPath();
        g.ellipse(-3, 3, 21, 7, Math.PI / 4, 0, TAU);
        g.fill();
    });

    add('clock', 'Midnight clock', 'newyear', 1, ['#f5c542', '#ffffff', '#d62839'], (g, t, P) => {
        g.fillStyle = S.rad(g, -8, -8, 50, [P[1], R.shade('#e9edf5', 0.98)]);
        S.circle(g, 0, 0, 40);
        g.fill();
        g.lineWidth = 6;
        g.strokeStyle = P[0];
        g.stroke();
        g.strokeStyle = '#1b1f2e';
        for (let i = 0; i < 12; i++) {
            const a = (i * TAU) / 12;
            g.lineWidth = i % 3 ? 1.6 : 3;
            g.beginPath();
            g.moveTo(Math.sin(a) * 31, -Math.cos(a) * 31);
            g.lineTo(Math.sin(a) * 36, -Math.cos(a) * 36);
            g.stroke();
        }
        g.fillStyle = '#1b1f2e';
        g.font = '700 11px Poppins, sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('12', 0, -23);
        const hand = (a, len, w, col) => {
            g.strokeStyle = col;
            g.lineWidth = w;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(Math.sin(a) * len, -Math.cos(a) * len);
            g.stroke();
        };
        const tick = Math.floor(t % 6);
        hand(-0.06 + tick * 0.01, 20, 4, '#1b1f2e');
        hand(-0.1 * (5 - tick) / 5, 29, 3, '#1b1f2e');
        hand((t % 6) / 6 * TAU, 32, 1.4, P[2]);
        S.dot(g, 0, 0, 3.2, P[2]);
    });

    add('balloons', 'Balloons', 'newyear', 0.78, ['#ff4f86', '#f5c542', '#22d3ee'], (g, t, P) => {
        const b = [[-15, -18, 0], [15, -24, 1], [0, -6, 2]];
        g.strokeStyle = 'rgba(255,255,255,.75)';
        g.lineWidth = 1.2;
        b.forEach(([x, y, i]) => {
            const by = y + Math.sin(t * 1.6 + i * 2) * 3;
            const bx = x + Math.sin(t * 1.1 + i) * 2;
            g.beginPath();
            g.moveTo(bx, by + 19);
            g.quadraticCurveTo(bx * 0.5 + Math.sin(t * 2 + i) * 4, 30, 0, 48);
            g.stroke();
        });
        b.forEach(([x, y, i]) => {
            const by = y + Math.sin(t * 1.6 + i * 2) * 3;
            const bx = x + Math.sin(t * 1.1 + i) * 2;
            const col = P[i % P.length];
            g.fillStyle = S.rad(g, bx - 5, by - 7, 24, [R.shade(col, 1.4), col, R.shade(col, 0.72)]);
            g.beginPath();
            g.ellipse(bx, by, 14, 17, 0, 0, TAU);
            g.fill();
            g.fillStyle = R.shade(col, 0.8);
            g.beginPath();
            g.moveTo(bx - 3, by + 19);
            g.lineTo(bx + 3, by + 19);
            g.lineTo(bx, by + 15);
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.55)';
            g.beginPath();
            g.ellipse(bx - 5, by - 7, 3, 5, 0.5, 0, TAU);
            g.fill();
        });
    });

    add('round-fruits', '12 round fruits', 'newyear', 1.3, ['#f39c12', '#8e44ad', '#7cb342'], (g, t, P) => {
        const tw = 0.5 + 0.5 * Math.sin(t * 3);
        const fruit = (x, y, r, col) => {
            g.fillStyle = S.rad(g, x - r * 0.35, y - r * 0.4, r * 1.3, [R.shade(col, 1.35), col, R.shade(col, 0.7)]);
            S.circle(g, x, y, r);
            g.fill();
        };
        fruit(-30, -2, 15, P[2]);
        fruit(26, -4, 13, '#e74c3c');
        for (let i = 0; i < 9; i++) fruit(-6 + (i % 3) * 8 + (Math.floor(i / 3) % 2) * 4, -18 + Math.floor(i / 3) * 7, 5, P[1]);
        fruit(-12, 4, 13, P[0]);
        fruit(10, 6, 12, R.mix(P[0], '#ffe082', 0.4));
        fruit(36, 10, 9, P[0]);
        g.fillStyle = S.lin(g, 0, 8, 0, 40, ['#c98b4a', '#7a4a26']);
        g.beginPath();
        g.moveTo(-58, 10);
        g.quadraticCurveTo(0, 62, 58, 10);
        g.closePath();
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.18)';
        g.fillRect(-58, 10, 116, 3);
        g.globalAlpha = tw;
        g.fillStyle = '#fff6c2';
        S.star4(g, -44, -24, 6);
        g.fill();
        g.globalAlpha = 1 - tw;
        S.star4(g, 46, -22, 5);
        g.fill();
        g.globalAlpha = 1;
    });

    add('torotot', 'Torotot (horn)', 'newyear', 1.45, ['#ff4f86', '#f5c542', '#22d3ee'], (g, t, P) => {
        g.save();
        g.rotate(-0.18 + Math.sin(t * 30) * 0.015);
        g.save();
        g.beginPath();
        g.moveTo(-60, -3);
        g.lineTo(28, -20);
        g.lineTo(28, 20);
        g.lineTo(-60, 3);
        g.closePath();
        g.clip();
        for (let i = 0; i < 12; i++) {
            g.fillStyle = [P[0], P[1], P[2]][i % 3];
            g.beginPath();
            g.moveTo(-60 + i * 9, -30);
            g.lineTo(-52 + i * 9, -30);
            g.lineTo(-62 + i * 9, 30);
            g.lineTo(-70 + i * 9, 30);
            g.fill();
        }
        g.restore();
        g.fillStyle = R.shade(P[1], 1.1);
        g.beginPath();
        g.ellipse(28, 0, 5, 20, 0, 0, TAU);
        g.fill();
        g.fillStyle = '#ffffff';
        g.fillRect(-66, -3, 8, 6);
        g.strokeStyle = '#ffffff';
        g.lineCap = 'round';
        g.lineWidth = 2.6;
        for (let i = 0; i < 3; i++) {
            const p = (t * 1.8 + i / 3) % 1;
            g.globalAlpha = 1 - p;
            g.beginPath();
            g.arc(36, 0, 8 + p * 24, -0.6, 0.6);
            g.stroke();
        }
        g.restore();
    });

    add('peso-coin', 'Gold coin (₱)', 'newyear', 1, ['#f5c542', '#b8860b'], (g, t, P) => {
        const sx = Math.cos(t * 2.4);
        const k = Math.max(0.08, Math.abs(sx));
        g.save();
        g.scale(k, 1);
        g.fillStyle = P[1];
        S.circle(g, 3 * Math.sign(sx || 1), 0, 40);
        g.fill();
        g.fillStyle = S.rad(g, -14, -14, 60, [R.shade(P[0], 1.3), P[0], R.shade(P[0], 0.75)]);
        S.circle(g, 0, 0, 40);
        g.fill();
        g.strokeStyle = R.shade(P[0], 0.7);
        g.lineWidth = 3;
        S.circle(g, 0, 0, 32);
        g.stroke();
        if (k > 0.25) {
            g.fillStyle = R.shade(P[0], 0.62);
            g.font = '900 44px Poppins, sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText('₱', 0, 2);
        }
        g.restore();
    });

    // ---- Chinese New Year --------------------------------------------

    add('cn-lantern', 'Red lantern', 'lunar', 0.72, ['#c8102e', '#ffd34e'], (g, t, P) => {
        g.save();
        g.translate(0, -50);
        g.rotate(Math.sin(t * 1.4) * 0.09);
        S.cnLantern(g, 0, 0, 92, P, t);
        g.restore();
    });

    add('ang-pao', 'Ampao (red envelope)', 'lunar', 0.72, ['#c8102e', '#ffd34e'], (g, t, P) => {
        g.save();
        g.rotate(Math.sin(t * 1.8) * 0.05);
        g.fillStyle = S.lin(g, -30, -40, 30, 40, [R.shade(P[0], 1.15), P[0], R.shade(P[0], 0.8)]);
        R.roundRect(g, -32, -44, 64, 88, 6);
        g.fill();
        g.fillStyle = R.shade(P[0], 0.82);
        g.beginPath();
        g.moveTo(-32, -38);
        g.quadraticCurveTo(0, -6, 32, -38);
        g.lineTo(32, -44);
        g.lineTo(-32, -44);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = 1.6;
        R.roundRect(g, -27, -39, 54, 78, 4);
        g.stroke();
        g.fillStyle = P[1];
        S.circle(g, 0, 10, 15);
        g.fill();
        g.fillStyle = P[0];
        g.fillRect(-4.5, 5.5, 9, 9);
        const sp = (t * 0.8) % 1;
        g.fillStyle = '#fff6c2';
        g.globalAlpha = Math.sin(Math.PI * sp);
        S.star4(g, 18, -8, 5);
        g.fill();
        g.globalAlpha = 1;
        g.restore();
    });

    add('gold-coin', 'Lucky coin', 'lunar', 1, ['#ffd34e', '#b8860b'], (g, t, P) => {
        const sx = Math.cos(t * 2.2);
        g.save();
        g.scale(Math.max(0.08, Math.abs(sx)), 1);
        g.fillStyle = P[1];
        S.circle(g, 3 * Math.sign(sx || 1), 0, 40);
        g.fill();
        g.fillStyle = S.rad(g, -14, -14, 60, [R.shade(P[0], 1.25), P[0], R.shade(P[0], 0.72)]);
        g.beginPath();
        g.arc(0, 0, 40, 0, TAU);
        g.rect(-10, -10, 20, 20);
        g.fill('evenodd');
        g.strokeStyle = R.shade(P[0], 0.68);
        g.lineWidth = 2.5;
        S.circle(g, 0, 0, 33);
        g.stroke();
        g.strokeRect(-14, -14, 28, 28);
        g.restore();
    });

    add('plum', 'Plum blossoms', 'lunar', 1.3, ['#ff8fab', '#ffd34e', '#6b3b2a'], (g, t, P) => {
        g.strokeStyle = P[2];
        g.lineCap = 'round';
        g.lineWidth = 5;
        g.beginPath();
        g.moveTo(-62, 40);
        g.bezierCurveTo(-30, 20, -20, 0, 10, -6);
        g.bezierCurveTo(30, -10, 44, -24, 60, -40);
        g.stroke();
        g.lineWidth = 3;
        g.beginPath();
        g.moveTo(-14, 4);
        g.quadraticCurveTo(-10, -20, -22, -36);
        g.moveTo(26, -14);
        g.quadraticCurveTo(36, 4, 50, 8);
        g.stroke();
        [[-22, -36, 9], [-6, -2, 11], [22, -10, 10], [50, 8, 8], [58, -38, 8], [-40, 24, 9], [36, -26, 7]].forEach(([x, y, r], i) => {
            const s = 1 + 0.08 * Math.sin(t * 2.5 + i);
            S.flower(g, x, y, r * s, 5, i % 2 ? P[0] : R.mix(P[0], '#ffffff', 0.45), P[1], i);
        });
        const p = (t * 0.35) % 1;
        g.globalAlpha = 1 - p;
        g.fillStyle = P[0];
        g.beginPath();
        g.ellipse(10 + Math.sin(t * 2) * 10, -6 + p * 50, 3.5, 2.2, t * 3, 0, TAU);
        g.fill();
        g.globalAlpha = 1;
    });

    // ---- Love ----------------------------------------------------------

    add('heart', 'Heart', 'love', 1.1, ['#ff4d6d', '#ff8fab'], (g, t, P) => {
        const x = t % 1.1;
        const beat = 1 + 0.1 * (Math.max(0, 1 - Math.abs(x - 0.08) / 0.09) + 0.7 * Math.max(0, 1 - Math.abs(x - 0.34) / 0.09));
        g.save();
        g.translate(0, 6);
        g.scale(beat, beat);
        g.fillStyle = S.lin(g, -40, -40, 40, 40, [P[1], P[0], R.shade(P[0], 0.7)]);
        S.heart(g, 0, 0, 52);
        g.fill();
        g.strokeStyle = 'rgba(255,255,255,.6)';
        g.lineWidth = 4;
        g.lineCap = 'round';
        g.beginPath();
        g.arc(-20, -16, 12, Math.PI * 1.05, Math.PI * 1.5);
        g.stroke();
        g.restore();
    });

    add('love-letter', 'Love letter', 'love', 1.35, ['#ff4d6d', '#fff4e6'], (g, t, P) => {
        for (let i = 0; i < 3; i++) {
            const p = (t * 0.45 + i / 3) % 1;
            g.globalAlpha = Math.sin(Math.PI * p);
            g.fillStyle = P[0];
            S.heart(g, -18 + i * 18 + Math.sin(t * 2 + i) * 4, -20 - p * 30, 8);
            g.fill();
        }
        g.globalAlpha = 1;
        g.fillStyle = P[1];
        g.strokeStyle = R.shade(P[1], 0.85);
        g.lineWidth = 2;
        R.roundRect(g, -46, -24, 92, 60, 5);
        g.fill();
        g.stroke();
        g.beginPath();
        g.moveTo(-46, 36);
        g.lineTo(-6, 6);
        g.moveTo(46, 36);
        g.lineTo(6, 6);
        g.stroke();
        g.fillStyle = R.shade(P[1], 0.96);
        g.beginPath();
        g.moveTo(-46, -24);
        g.lineTo(0, 12);
        g.lineTo(46, -24);
        g.closePath();
        g.fill();
        g.stroke();
        const b = 1 + 0.08 * Math.sin(t * 5);
        g.fillStyle = P[0];
        S.heart(g, 0, 14, 13 * b);
        g.fill();
    });

    add('rose', 'Rose', 'love', 0.62, ['#e63946', '#2e7d32'], (g, t, P) => {
        g.save();
        g.rotate(Math.sin(t * 1.3) * 0.05);
        g.strokeStyle = P[1];
        g.lineWidth = 4;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(2, 48);
        g.quadraticCurveTo(-6, 14, 0, -12);
        g.stroke();
        g.fillStyle = P[1];
        S.leaf(g, -2, 22, 22, 7, -2.6);
        g.fill();
        S.leaf(g, 0, 10, 20, 7, -0.4);
        g.fill();
        g.fillStyle = R.shade(P[0], 0.72);
        g.beginPath();
        g.moveTo(-20, -26);
        g.quadraticCurveTo(-22, -2, 0, -6);
        g.quadraticCurveTo(22, -2, 20, -26);
        g.closePath();
        g.fill();
        g.fillStyle = P[0];
        g.beginPath();
        g.ellipse(0, -28, 19, 15, 0, 0, TAU);
        g.fill();
        g.strokeStyle = R.shade(P[0], 0.6);
        g.lineWidth = 2;
        g.beginPath();
        g.arc(0, -30, 10, 0.2, Math.PI * 1.4);
        g.arc(2, -29, 5, Math.PI * 1.3, Math.PI * 2.6);
        g.stroke();
        g.beginPath();
        g.arc(-4, -26, 14, Math.PI * 0.55, Math.PI * 1.05);
        g.arc(4, -26, 14, Math.PI * -0.05, Math.PI * 0.45);
        g.stroke();
        g.restore();
    });

    // ---- Lent & Easter -----------------------------------------------

    add('cross', 'Cross with light', 'faith', 0.75, ['#f4d58d', '#ffffff'], (g, t, P) => {
        g.save();
        g.translate(0, -12);
        g.rotate(t * 0.12);
        g.fillStyle = R.hexA(P[0], 0.22);
        for (let i = 0; i < 16; i++) {
            g.rotate(TAU / 16);
            g.beginPath();
            g.moveTo(0, 0);
            g.lineTo(-3, -52);
            g.lineTo(3, -52);
            g.fill();
        }
        g.restore();
        S.glow(g, 0, -12, 40, P[0], 0.55 + 0.15 * Math.sin(t * 1.5));
        g.fillStyle = S.lin(g, -8, -46, 8, 46, [P[1], P[0], R.shade(P[0], 0.85)]);
        g.shadowColor = R.hexA(P[0], 0.8);
        g.shadowBlur = 10;
        g.fillRect(-6, -46, 12, 94);
        g.fillRect(-27, -26, 54, 12);
        g.shadowBlur = 0;
    }, { quiet: true });

    add('palaspas', 'Palaspas (palm)', 'faith', 0.5, ['#cfc56a', '#8f8a3a'], (g, t, P) => {
        g.save();
        g.translate(0, 48);
        g.rotate(Math.sin(t * 1.2) * 0.04);
        g.strokeStyle = P[1];
        g.lineWidth = 3;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(0, 0);
        g.quadraticCurveTo(2, -50, 0, -96);
        g.stroke();
        for (let i = 0; i < 10; i++) {
            const y = -22 - i * 7.6, len = 21 - i * 1.4;
            for (const side of [-1, 1]) {
                g.fillStyle = i % 2 ? P[0] : R.shade(P[0], 0.9);
                S.leaf(g, side * 1, y, len, 3.2, side > 0 ? -0.55 : Math.PI + 0.55);
                g.fill();
            }
        }
        g.fillStyle = R.shade(P[0], 0.85);
        for (let i = 0; i < 5; i++) {
            g.save();
            g.translate(0, -14 - i * 5);
            g.rotate(Math.PI / 4);
            g.fillRect(-3, -3, 6, 6);
            g.restore();
        }
        g.restore();
    }, { quiet: true });

    add('candle', 'Candle', 'faith', 0.45, ['#fbf6ec', '#f2c14e'], (g, t, P) => {
        g.fillStyle = P[1];
        g.beginPath();
        g.ellipse(0, 44, 20, 5, 0, 0, TAU);
        g.fill();
        S.candle(g, 0, -8, 22, 52, t, P[0]);
    }, { quiet: true });

    add('dove', 'Dove', 'faith', 1.3, ['#ffffff'], (g, t, P) => {
        S.dove(g, 0, 8 + Math.sin(t * 1.6) * 3, 62, Math.sin(t * 4.5), P[0], true);
    });

    add('lily', 'Easter lily', 'faith', 0.85, ['#ffffff', '#f4c430', '#4f8a2b'], (g, t, P) => {
        g.save();
        g.rotate(Math.sin(t * 1.2) * 0.04);
        g.strokeStyle = P[2];
        g.lineWidth = 3.5;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(0, 48);
        g.quadraticCurveTo(-4, 20, 0, -2);
        g.stroke();
        g.fillStyle = P[2];
        S.leaf(g, 0, 30, 28, 6, -2.4);
        g.fill();
        S.leaf(g, -1, 22, 26, 6, -0.6);
        g.fill();
        for (let i = 0; i < 6; i++) {
            const a = -Math.PI / 2 + (i - 2.5) * 0.48;
            g.save();
            g.translate(0, -6);
            g.rotate(a + Math.PI / 2);
            g.fillStyle = S.lin(g, 0, 0, 0, -40, [R.mix(P[0], P[1], 0.35), P[0], P[0]]);
            g.strokeStyle = 'rgba(0,0,0,.08)';
            g.lineWidth = 1;
            g.beginPath();
            g.moveTo(0, 0);
            g.quadraticCurveTo(-11, -20, -3, -38);
            g.quadraticCurveTo(3, -44, 6, -36);
            g.quadraticCurveTo(10, -18, 0, 0);
            g.fill();
            g.stroke();
            g.restore();
        }
        g.strokeStyle = '#c98b2a';
        g.lineWidth = 1.2;
        for (const a of [-0.35, 0, 0.35]) {
            g.beginPath();
            g.moveTo(0, -8);
            g.lineTo(Math.sin(a) * 22, -8 - Math.cos(a) * 22);
            g.stroke();
            S.dot(g, Math.sin(a) * 22, -8 - Math.cos(a) * 22, 2.2, '#e07a1f');
        }
        g.restore();
    });

    add('easter-egg', 'Easter egg', 'faith', 0.78, ['#a0c4ff', '#ffd166', '#ff8fab'], (g, t, P) => {
        g.save();
        g.translate(0, 40);
        g.rotate(Math.sin(t * 2.4) * 0.08);
        g.translate(0, -40);
        const egg = () => {
            g.beginPath();
            g.moveTo(0, -44);
            g.bezierCurveTo(28, -44, 36, 10, 34, 18);
            g.bezierCurveTo(32, 40, 16, 44, 0, 44);
            g.bezierCurveTo(-16, 44, -32, 40, -34, 18);
            g.bezierCurveTo(-36, 10, -28, -44, 0, -44);
            g.closePath();
        };
        egg();
        g.fillStyle = S.rad(g, -10, -12, 60, [R.shade(P[0], 1.25), P[0], R.shade(P[0], 0.8)]);
        g.fill();
        g.save();
        egg();
        g.clip();
        g.fillStyle = P[1];
        g.beginPath();
        g.moveTo(-40, 0);
        for (let i = 0; i <= 10; i++) g.lineTo(-40 + i * 8, i % 2 ? -8 : 0);
        g.lineTo(40, 10);
        for (let i = 10; i >= 0; i--) g.lineTo(-40 + i * 8, i % 2 ? 2 : 10);
        g.fill();
        for (let i = 0; i < 6; i++) S.dot(g, -25 + i * 10, 24, 3, P[2]);
        for (let i = 0; i < 4; i++) S.dot(g, -15 + i * 10, -24, 2.6, P[2]);
        g.restore();
        g.fillStyle = 'rgba(255,255,255,.45)';
        g.beginPath();
        g.ellipse(-14, -20, 5, 11, 0.4, 0, TAU);
        g.fill();
        g.restore();
    });

    add('sunrise', 'Sunrise', 'faith', 1.5, ['#ffc94a', '#ff8c42'], (g, t, P) => {
        const up = (1 - R.ease.out(Math.min(1, t / 1.6))) * 18;
        g.save();
        g.beginPath();
        g.rect(-75, -50, 150, 66);
        g.clip();
        g.translate(0, 16 + up);
        g.save();
        g.rotate(t * 0.15);
        g.fillStyle = R.hexA(P[0], 0.55);
        for (let i = 0; i < 14; i++) {
            g.rotate(TAU / 14);
            g.beginPath();
            g.moveTo(-4, -38);
            g.lineTo(0, -62);
            g.lineTo(4, -38);
            g.fill();
        }
        g.restore();
        S.glow(g, 0, 0, 58, P[0], 0.5);
        g.fillStyle = S.lin(g, 0, -32, 0, 10, [R.shade(P[0], 1.15), P[1]]);
        S.circle(g, 0, 0, 32);
        g.fill();
        g.restore();
        g.fillStyle = S.lin(g, 0, 16, 0, 40, [R.hexA(P[1], 0.9), R.hexA(P[1], 0)]);
        g.fillRect(-75, 16, 150, 3);
    });

    // ---- Ramadan & Eid -----------------------------------------------

    add('crescent-star', 'Crescent and star', 'islam', 1, ['#c9a227', '#fff3c4'], (g, t, P) => {
        S.glow(g, -6, 0, 50, P[0], 0.3);
        g.fillStyle = S.lin(g, -40, -40, 30, 40, [R.shade(P[0], 1.35), P[0], R.shade(P[0], 0.75)]);
        S.crescent(g, -6, 2, 38, 1, 0.46);
        g.fill();
        const s = 1 + 0.12 * Math.sin(t * 3);
        g.save();
        g.translate(22, -10);
        g.scale(s, s);
        g.rotate(Math.sin(t) * 0.15);
        S.star(g, 0, 0, 11, 5, 0.45);
        g.fillStyle = P[0];
        g.fill();
        g.restore();
        [[34, 18, 0], [16, -38, 1.7], [40, -30, 3.1]].forEach(([x, y, ph]) => {
            const tw = Math.sin(t * 2.2 + ph);
            if (tw <= 0) return;
            g.globalAlpha = tw;
            g.fillStyle = P[1];
            S.star4(g, x, y, 5 * tw);
            g.fill();
        });
        g.globalAlpha = 1;
    });

    add('lantern', 'Hanging lantern', 'islam', 0.55, ['#c9a227', '#ffcc66'], (g, t, P) => {
        g.save();
        g.translate(0, -50);
        g.rotate(Math.sin(t * 1.3) * 0.08);
        S.lantern(g, 0, 0, 92, P, t);
        g.restore();
    });

    add('mosque', 'Mosque', 'islam', 1.5, ['#f5ecd7', '#c9a227', '#0e6b4f'], (g, t, P) => {
        const dome = (x, base, w, h) => {
            g.beginPath();
            g.moveTo(x - w / 2, base);
            g.bezierCurveTo(x - w * 0.62, base - h * 0.55, x - w * 0.2, base - h * 0.82, x, base - h);
            g.bezierCurveTo(x + w * 0.2, base - h * 0.82, x + w * 0.62, base - h * 0.55, x + w / 2, base);
            g.closePath();
        };
        const gold = (x0, y0, x1, y1) => S.lin(g, x0, y0, x1, y1, [R.shade(P[1], 1.3), P[1], R.shade(P[1], 0.72)]);
        for (const side of [-1, 1]) {
            const x = side * 60;
            g.fillStyle = P[0];
            g.fillRect(x - 4.5, -26, 9, 72);
            g.fillStyle = R.shade(P[0], 0.85);
            g.fillRect(x - 6.5, -8, 13, 4);
            g.fillRect(x - 6.5, 14, 13, 4);
            g.fillStyle = gold(x - 6, -40, x + 6, -24);
            dome(x, -24, 13, 18);
            g.fill();
            g.fillStyle = P[1];
            g.fillRect(x - 0.8, -48, 1.6, 7);
        }
        g.fillStyle = P[0];
        g.fillRect(-48, 6, 96, 40);
        g.fillRect(-30, -6, 60, 14);
        for (const side of [-1, 1]) {
            g.fillStyle = gold(side * 34 - 10, -14, side * 34 + 10, 8);
            dome(side * 34, 8, 22, 20);
            g.fill();
        }
        g.fillStyle = gold(-26, -40, 26, -4);
        dome(0, -4, 48, 46);
        g.fill();
        g.fillStyle = P[1];
        g.fillRect(-0.9, -58, 1.8, 10);
        S.crescent(g, 0, -60, 4.5, 1, 0.5);
        g.fill();
        const glow = 0.75 + 0.25 * Math.sin(t * 2.2);
        for (let i = 0; i < 5; i++) {
            const x = -36 + i * 18, h = i === 2 ? 24 : 16;
            g.fillStyle = i === 2 ? P[2] : R.mix(P[2], '#ffcc66', 0.55 * glow);
            g.beginPath();
            g.moveTo(x - 5, 46);
            g.lineTo(x - 5, 46 - h + 5);
            g.quadraticCurveTo(x, 46 - h - 3, x + 5, 46 - h + 5);
            g.lineTo(x + 5, 46);
            g.fill();
        }
        g.fillStyle = R.shade(P[0], 0.8);
        g.fillRect(-56, 44, 112, 4);
    });

    add('okir', 'Okir-style scroll', 'islam', 1.7, ['#c9a227', '#a0306e', '#0e6b4f'], (g, t, P) => {
        const reveal = Math.min(1, t / 1.4);
        const spiral = (x, y, r0, turns, dir) => {
            g.beginPath();
            for (let i = 0; i <= 40; i++) {
                const q = i / 40;
                const a = dir * q * turns * TAU;
                const r = r0 * (1 - q * 0.85);
                const px = x + Math.cos(a) * r, py = y + Math.sin(a) * r;
                if (i) g.lineTo(px, py);
                else g.moveTo(px, py);
            }
            g.stroke();
        };
        g.save();
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.setLineDash([400 * reveal, 400]);
        for (const side of [-1, 1]) {
            g.save();
            g.scale(side, 1);
            g.strokeStyle = P[0];
            g.lineWidth = 4.5;
            g.beginPath();
            g.moveTo(0, 22);
            g.bezierCurveTo(18, 24, 26, 2, 44, 0);
            g.bezierCurveTo(60, -2, 70, 14, 62, 24);
            g.stroke();
            spiral(56, 14, 9, 1.2, 1);
            g.beginPath();
            g.moveTo(24, 10);
            g.bezierCurveTo(26, -14, 46, -26, 56, -18);
            g.stroke();
            spiral(50, -14, 7, 1.1, -1);
            g.strokeStyle = P[1];
            g.lineWidth = 3;
            g.beginPath();
            g.moveTo(10, 22);
            g.bezierCurveTo(18, 36, 34, 38, 44, 30);
            g.stroke();
            g.fillStyle = P[2];
            S.leaf(g, 30, 4, 14, 4, -1.1);
            g.fill();
            S.leaf(g, 40, 2, 12, 3.5, -0.4);
            g.fill();
            g.restore();
        }
        g.restore();
        g.fillStyle = P[1];
        g.beginPath();
        g.moveTo(0, -28);
        g.bezierCurveTo(12, -10, 10, 14, 0, 22);
        g.bezierCurveTo(-10, 14, -12, -10, 0, -28);
        g.fill();
        g.fillStyle = P[0];
        g.beginPath();
        g.moveTo(0, -16);
        g.bezierCurveTo(6, -4, 5, 8, 0, 14);
        g.bezierCurveTo(-5, 8, -6, -4, 0, -16);
        g.fill();
    });

    add('geo-star', 'Geometric star', 'islam', 1, ['#c9a227', '#0e6b4f', '#f5ecd7'], (g, t, P) => {
        g.save();
        g.rotate(t * 0.15);
        g.fillStyle = P[1];
        g.strokeStyle = P[0];
        g.lineWidth = 3;
        for (const a of [0, Math.PI / 4]) {
            g.save();
            g.rotate(a);
            g.fillRect(-30, -30, 60, 60);
            g.restore();
        }
        for (const a of [0, Math.PI / 4]) {
            g.save();
            g.rotate(a);
            g.strokeRect(-30, -30, 60, 60);
            g.restore();
        }
        g.strokeStyle = P[2];
        g.lineWidth = 1.6;
        S.star(g, 0, 0, 26, 8, 0.7, 0);
        g.stroke();
        S.flower(g, 0, 0, 16, 8, R.hexA(P[0], 0.9), P[2], t * 0.1);
        g.restore();
        const sh = ((t * 0.5) % 1.6) - 0.3;
        g.globalAlpha = Math.max(0, 1 - Math.abs(sh - 0.5) * 2) * 0.8;
        g.fillStyle = '#fff6d8';
        S.star4(g, -30 + sh * 60, -30 + sh * 60, 6);
        g.fill();
        g.globalAlpha = 1;
    });

    add('dates', 'Dates', 'islam', 1.3, ['#c9a227', '#6b3b1f'], (g, t, P) => {
        const date = (x, y, a) => {
            g.save();
            g.translate(x, y);
            g.rotate(a);
            g.fillStyle = S.rad(g, -3, -3, 14, [R.shade(P[1], 1.6), P[1], R.shade(P[1], 0.6)]);
            g.beginPath();
            g.ellipse(0, 0, 13, 7.5, 0, 0, TAU);
            g.fill();
            g.strokeStyle = 'rgba(0,0,0,.25)';
            g.lineWidth = 1;
            g.beginPath();
            g.moveTo(-8, -2);
            g.quadraticCurveTo(0, 2, 8, -1);
            g.stroke();
            g.restore();
        };
        [[-24, -4, 0.3], [0, -10, -0.2], [22, -4, 0.4], [-12, -16, -0.5], [12, -18, 0.2], [-30, 6, -0.1], [30, 6, 0.1]].forEach(([x, y, a]) => date(x, y, a));
        g.fillStyle = S.lin(g, -50, 0, 50, 0, [R.shade(P[0], 0.7), R.shade(P[0], 1.3), P[0]]);
        g.beginPath();
        g.moveTo(-52, 2);
        g.quadraticCurveTo(0, 56, 52, 2);
        g.closePath();
        g.fill();
        g.fillStyle = R.shade(P[0], 0.62);
        g.fillRect(-16, 30, 32, 6);
        g.strokeStyle = R.shade(P[0], 0.6);
        g.lineWidth = 1.5;
        g.beginPath();
        g.moveTo(-40, 14);
        g.quadraticCurveTo(0, 30, 40, 14);
        g.stroke();
    });

    add('goat', 'Goat', 'islam', 1.25, ['#f4efe6', '#8d6e63'], (g, t, P) => {
        const bob = Math.sin(t * 2) * 2;
        g.fillStyle = R.shade(P[0], 0.8);
        for (const x of [-22, -12, 14, 24]) g.fillRect(x - 3, 10, 6, 32);
        g.fillStyle = '#5d4037';
        for (const x of [-22, -12, 14, 24]) g.fillRect(x - 3, 38, 6, 5);
        g.fillStyle = P[0];
        g.beginPath();
        g.ellipse(0, 4, 34, 18, 0, 0, TAU);
        g.fill();
        g.fillStyle = R.hexA(P[1], 0.5);
        g.beginPath();
        g.ellipse(-12, 0, 10, 7, 0.3, 0, TAU);
        g.fill();
        g.strokeStyle = P[0];
        g.lineWidth = 3;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(-33, -2);
        g.quadraticCurveTo(-42, -8, -40, -14 + Math.sin(t * 6) * 2);
        g.stroke();
        g.save();
        g.translate(30, -12 + bob);
        g.fillStyle = P[0];
        g.beginPath();
        g.ellipse(4, -2, 10, 13, 0.6, 0, TAU);
        g.fill();
        g.fillStyle = '#b0a597';
        g.beginPath();
        g.moveTo(-4, -12);
        g.quadraticCurveTo(-10, -30, 4, -32);
        g.quadraticCurveTo(-4, -26, 2, -12);
        g.fill();
        g.fillStyle = R.shade(P[0], 0.85);
        g.beginPath();
        g.ellipse(-8, -6, 9, 4, -0.4, 0, TAU);
        g.fill();
        S.dot(g, 6, -6, 2, '#1b1f2e');
        g.fillStyle = R.shade(P[0], 0.8);
        g.beginPath();
        g.moveTo(8, 8);
        g.lineTo(14, 20);
        g.lineTo(4, 10);
        g.fill();
        g.restore();
    });

    // ---- Filipino ----------------------------------------------------

    add('banderitas', 'Banderitas', 'pinoy', 2.6, ['#e63946', '#fcd116', '#0038a8', '#2a9d8f', '#ff8fab'], (g, t, P) => {
        const W = 124, n = 9;
        const yAt = (x) => -34 + 16 * (1 - (x / W) * (x / W));
        g.strokeStyle = '#fff3d6';
        g.lineWidth = 1.6;
        g.beginPath();
        for (let i = 0; i <= 30; i++) {
            const x = -W + (i * 2 * W) / 30;
            if (i) g.lineTo(x, yAt(x));
            else g.moveTo(x, yAt(x));
        }
        g.stroke();
        for (let i = 0; i < n; i++) {
            const x = -W + ((i + 0.5) * 2 * W) / n;
            S.pennant(g, x, yAt(x), 22, 34, P[i % P.length], Math.sin(t * 2.6 + i * 0.9) * 0.12);
        }
    });

    add('baybayin', 'Baybayin word', 'pinoy', 1.7, ['#3b2a1a', '#f3e2b8', '#c1121f'], (g, t, P, o) => {
        const latin = String(o.text || 'Wika');
        const bay = R.toBaybayin(latin) || 'ᜏᜒᜃ';
        const cap = o.caption !== false;
        // on a card like banig, so it reads on any picture
        g.fillStyle = S.lin(g, 0, -46, 0, 46, [R.shade(P[1], 1.06), P[1], R.shade(P[1], 0.9)]);
        R.roundRect(g, -82, -46, 164, 92, 14);
        g.fill();
        g.strokeStyle = R.hexA(P[2], 0.85);
        g.lineWidth = 3;
        R.roundRect(g, -76, -40, 152, 80, 10);
        g.stroke();
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        let px = cap ? 50 : 64;
        g.font = '400 ' + px + 'px "' + R.BAYBAYIN_FONT + '", sans-serif';
        const w = g.measureText(bay).width;
        if (w > 136) {
            px *= 136 / w;
            g.font = '400 ' + px + 'px "' + R.BAYBAYIN_FONT + '", sans-serif';
        }
        g.fillStyle = P[0];
        g.fillText(bay, 0, cap ? -9 : 0);
        if (cap) fitText(g, latin.toUpperCase(), 0, 26, 130, 15, o, P[2], 800, 1);
    }, { text: 'Wika' });

    add('salakot', 'Salakot', 'pinoy', 2, ['#c9a46a', '#8b5a2b'], (g, t, P) => {
        g.save();
        g.rotate(Math.sin(t * 1.4) * 0.03);
        g.fillStyle = S.lin(g, -80, 0, 80, 0, [R.shade(P[0], 0.8), R.shade(P[0], 1.15), R.shade(P[0], 0.85)]);
        g.beginPath();
        g.moveTo(-86, 18);
        g.quadraticCurveTo(-40, -18, 0, -36);
        g.quadraticCurveTo(40, -18, 86, 18);
        g.quadraticCurveTo(0, 34, -86, 18);
        g.fill();
        g.save();
        g.clip();
        g.strokeStyle = R.hexA(P[1], 0.45);
        g.lineWidth = 1.4;
        for (let i = -8; i <= 8; i++) {
            g.beginPath();
            g.moveTo(0, -36);
            g.lineTo(i * 12, 30);
            g.stroke();
        }
        for (let k = 1; k <= 3; k++) {
            g.beginPath();
            g.ellipse(0, -36 + k * 15, k * 26, k * 5, 0, 0, Math.PI);
            g.stroke();
        }
        g.restore();
        g.fillStyle = P[1];
        g.beginPath();
        g.ellipse(0, -36, 7, 4, 0, 0, TAU);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = 3;
        g.beginPath();
        g.moveTo(-86, 18);
        g.quadraticCurveTo(0, 34, 86, 18);
        g.stroke();
        g.restore();
    });

    add('jeepney', 'Jeepney', 'pinoy', 1.9, ['#e63946', '#cfd8dc', '#fcd116', '#0038a8'], (g, t, P) => {
        const b = Math.abs(Math.sin(t * 7)) * 1.4;
        g.save();
        g.translate(0, -b);
        g.fillStyle = P[1];
        R.roundRect(g, 50, -8, 42, 30, 6);
        g.fill();
        g.fillStyle = S.lin(g, 0, -40, 0, 24, [R.shade(P[0], 1.15), P[0], R.shade(P[0], 0.75)]);
        R.roundRect(g, -88, -34, 144, 56, 8);
        g.fill();
        g.fillStyle = P[1];
        g.fillRect(-92, -40, 152, 8);
        g.fillStyle = '#1b2a3a';
        for (let i = 0; i < 6; i++) R.roundRect(g, -80 + i * 21, -26, 16, 18, 3), g.fill();
        g.fillStyle = '#1b2a3a';
        R.roundRect(g, 58, -2, 18, 12, 2);
        g.fill();
        g.fillStyle = P[2];
        g.fillRect(-88, -4, 144, 5);
        g.fillStyle = P[3];
        g.fillRect(-88, 4, 144, 4);
        g.fillStyle = '#fff6c2';
        S.circle(g, 89, 8, 3.5);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = 2;
        for (let i = 0; i < 4; i++) {
            g.beginPath();
            g.moveTo(80 + i * 2.5, 2);
            g.lineTo(80 + i * 2.5, 18);
            g.stroke();
        }
        g.restore();
        for (const x of [-56, 58]) {
            g.fillStyle = '#1b1f2e';
            S.circle(g, x, 26, 14);
            g.fill();
            g.fillStyle = P[1];
            S.circle(g, x, 26, 6);
            g.fill();
            g.strokeStyle = '#1b1f2e';
            g.lineWidth = 1.6;
            for (let k = 0; k < 3; k++) {
                const a = t * 8 + (k * TAU) / 3;
                g.beginPath();
                g.moveTo(x, 26);
                g.lineTo(x + Math.cos(a) * 6, 26 + Math.sin(a) * 6);
                g.stroke();
            }
        }
    });

    add('bahay-kubo', 'Bahay kubo', 'pinoy', 1.05, ['#d9b26f', '#9c6b30'], (g, t, P) => {
        g.strokeStyle = R.shade(P[1], 0.7);
        g.lineWidth = 4;
        for (const x of [-30, -10, 10, 30]) {
            g.beginPath();
            g.moveTo(x, 20);
            g.lineTo(x, 48);
            g.stroke();
        }
        g.fillStyle = S.lin(g, -36, 0, 36, 0, [R.shade(P[0], 0.85), P[0], R.shade(P[0], 0.9)]);
        g.fillRect(-36, -8, 72, 30);
        g.strokeStyle = R.hexA(P[1], 0.5);
        g.lineWidth = 1;
        for (let i = 0; i < 12; i++) {
            g.beginPath();
            g.moveTo(-34 + i * 6, -8);
            g.lineTo(-34 + i * 6, 22);
            g.stroke();
        }
        g.fillStyle = '#3e2a14';
        g.fillRect(-26, -2, 16, 12);
        g.fillRect(8, 0, 14, 22);
        g.strokeStyle = R.shade(P[1], 0.7);
        g.lineWidth = 2.2;
        g.beginPath();
        g.moveTo(10, 22);
        g.lineTo(6, 48);
        g.moveTo(20, 22);
        g.lineTo(24, 48);
        for (let k = 0; k < 4; k++) {
            g.moveTo(9 - k, 28 + k * 6);
            g.lineTo(21 + k, 28 + k * 6);
        }
        g.stroke();
        g.fillStyle = S.lin(g, 0, -50, 0, -6, [R.shade(P[1], 1.25), P[1]]);
        g.beginPath();
        g.moveTo(0, -50);
        g.lineTo(50, -4);
        g.lineTo(-50, -4);
        g.closePath();
        g.fill();
        g.strokeStyle = R.shade(P[1], 0.7);
        g.lineWidth = 1;
        for (let i = 0; i < 18; i++) {
            const x = -48 + i * 5.6;
            const sway = Math.sin(t * 2 + i) * 0.8;
            g.beginPath();
            g.moveTo(x, -6);
            g.lineTo(x + sway, -1);
            g.stroke();
        }
    });

    add('sampaguita', 'Sampaguita', 'pinoy', 1.25, ['#ffffff', '#3f8f4a', '#f4e6a6'], (g, t, P) => {
        g.fillStyle = P[1];
        for (const [x, y, a] of [[-34, 22, -2.6], [30, 24, -0.4], [0, 30, -1.6], [-10, 18, 2.4]]) {
            S.leaf(g, x * 0.4, y * 0.5, 40, 12, a);
            g.fill();
        }
        [[-22, -4, 16], [18, -10, 18], [0, 16, 13]].forEach(([x, y, r], i) => {
            const s = 1 + 0.05 * Math.sin(t * 2 + i);
            g.save();
            g.translate(x, y);
            g.scale(s, s);
            g.rotate(i * 0.3 + Math.sin(t * 0.8 + i) * 0.05);
            for (let k = 0; k < 9; k++) {
                const a = (k * TAU) / 9;
                g.fillStyle = k % 2 ? P[0] : R.shade(P[0], 0.95);
                g.beginPath();
                g.ellipse(Math.cos(a) * r * 0.55, Math.sin(a) * r * 0.55, r * 0.5, r * 0.2, a, 0, TAU);
                g.fill();
            }
            S.dot(g, 0, 0, r * 0.22, P[2]);
            g.restore();
        });
        g.fillStyle = R.shade(P[0], 0.96);
        g.beginPath();
        g.ellipse(44, -30, 5, 9, 0.6, 0, TAU);
        g.fill();
    });

    add('vinta', 'Vinta', 'pinoy', 1.2, ['#e63946', '#fcd116', '#2a9d8f', '#0038a8', '#8b5a2b'], (g, t, P) => {
        const bob = Math.sin(t * 1.8) * 2;
        g.save();
        g.translate(0, bob);
        g.rotate(Math.sin(t * 1.8 + 0.6) * 0.03);
        g.strokeStyle = '#5d4037';
        g.lineWidth = 2.4;
        g.beginPath();
        g.moveTo(-2, 28);
        g.lineTo(-2, -46);
        g.stroke();
        g.save();
        g.beginPath();
        const bil = Math.sin(t * 2.2) * 3;
        g.moveTo(-2, -44);
        g.quadraticCurveTo(26 + bil, -36, 40, -42);
        g.lineTo(46, 18);
        g.quadraticCurveTo(22 + bil, 22, -2, 20);
        g.closePath();
        g.clip();
        const cols = P.slice(0, 4);
        for (let i = 0; i < 8; i++) {
            g.fillStyle = cols[i % cols.length];
            g.fillRect(-2 + i * 6.2, -50, 6.4, 80);
        }
        g.restore();
        g.fillStyle = S.lin(g, 0, 22, 0, 40, [R.shade(P[4], 1.2), P[4]]);
        g.beginPath();
        g.moveTo(-50, 22);
        g.quadraticCurveTo(-10, 42, 52, 20);
        g.quadraticCurveTo(40, 34, 0, 36);
        g.quadraticCurveTo(-36, 36, -50, 22);
        g.fill();
        g.strokeStyle = '#5d4037';
        g.lineWidth = 1.6;
        g.beginPath();
        g.moveTo(-42, 30);
        g.lineTo(-52, 40);
        g.lineTo(48, 40);
        g.lineTo(40, 30);
        g.stroke();
        g.restore();
        g.strokeStyle = 'rgba(160,210,255,.8)';
        g.lineWidth = 2;
        g.lineCap = 'round';
        for (let i = 0; i < 2; i++) {
            g.beginPath();
            for (let x = -56; x <= 56; x += 4) {
                const y = 44 + i * 5 + Math.sin(x * 0.18 + t * 3 + i) * 2;
                if (x === -56) g.moveTo(x, y);
                else g.lineTo(x, y);
            }
            g.stroke();
        }
    });

    add('ph-ribbon', 'Blue, red & yellow ribbons', 'pinoy', 2, ['#0038a8', '#ce1126', '#fcd116'], (g, t, P) => {
        [0, 1, 2].forEach((i) => {
            g.fillStyle = P[i];
            g.beginPath();
            const y0 = -22 + i * 16;
            for (let x = -96; x <= 96; x += 4) {
                const y = y0 + Math.sin(x * 0.045 + t * 2.4 + i * 0.7) * 10;
                if (x === -96) g.moveTo(x, y);
                else g.lineTo(x, y);
            }
            for (let x = 96; x >= -96; x -= 4) g.lineTo(x, y0 + 11 + Math.sin(x * 0.045 + t * 2.4 + i * 0.7 + 0.25) * 10);
            g.closePath();
            g.fill();
        });
    });

    // ---- Farm & nature -----------------------------------------------

    add('palay', 'Palay (rice)', 'farm', 0.6, ['#e1b12c', '#4c9a2a'], (g, t, P) => {
        S.palay(g, -6, 48, 88, Math.sin(t * 1.5) * 0.05, P[1], P[0]);
        S.palay(g, 8, 48, 74, Math.sin(t * 1.5 + 0.8) * 0.06 + 0.12, R.shade(P[1], 0.9), R.shade(P[0], 0.92));
    });

    add('sprout', 'Sprout', 'farm', 1, ['#4c9a2a', '#7b4b2a'], (g, t, P) => {
        const grow = R.ease.back(Math.min(1, t / 1.2));
        g.fillStyle = S.lin(g, 0, 24, 0, 46, [R.shade(P[1], 1.2), P[1]]);
        g.beginPath();
        g.ellipse(0, 40, 40, 12, 0, Math.PI, 0);
        g.fill();
        g.save();
        g.translate(0, 34);
        g.scale(Math.max(0.01, grow), Math.max(0.01, grow));
        g.rotate(Math.sin(t * 1.6) * 0.06);
        g.strokeStyle = P[0];
        g.lineWidth = 5;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(0, 0);
        g.quadraticCurveTo(-3, -24, 0, -44);
        g.stroke();
        g.fillStyle = S.lin(g, -30, -40, 30, -40, [R.shade(P[0], 1.25), P[0]]);
        S.leaf(g, 0, -40, 34, 13, Math.PI + 0.45);
        g.fill();
        S.leaf(g, 0, -44, 36, 14, -0.4);
        g.fill();
        g.restore();
    });

    add('mango', 'Mango', 'farm', 1, ['#f9c22e', '#ef8d22', '#3f8f4a'], (g, t, P) => {
        g.save();
        g.rotate(-0.35 + Math.sin(t * 1.5) * 0.04);
        g.fillStyle = S.rad(g, -10, -10, 56, [R.shade(P[0], 1.2), P[0], P[1]]);
        g.beginPath();
        g.moveTo(-4, -38);
        g.bezierCurveTo(30, -44, 44, 0, 26, 28);
        g.bezierCurveTo(10, 48, -30, 44, -34, 16);
        g.bezierCurveTo(-38, -10, -24, -34, -4, -38);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.4)';
        g.beginPath();
        g.ellipse(-14, -14, 6, 12, 0.5, 0, TAU);
        g.fill();
        g.strokeStyle = '#5d4037';
        g.lineWidth = 3;
        g.beginPath();
        g.moveTo(-4, -38);
        g.lineTo(-2, -46);
        g.stroke();
        g.fillStyle = P[2];
        S.leaf(g, -2, -44, 30, 9, -0.3);
        g.fill();
        g.restore();
    });

    add('sun', 'Sun', 'farm', 1, ['#ffc94a', '#ff8c42'], (g, t, P) => {
        g.save();
        g.rotate(t * 0.3);
        g.fillStyle = P[1];
        for (let i = 0; i < 12; i++) {
            g.rotate(TAU / 12);
            g.beginPath();
            g.moveTo(-6, -32);
            g.lineTo(0, -48 - (i % 2) * 2);
            g.lineTo(6, -32);
            g.fill();
        }
        g.restore();
        g.fillStyle = S.rad(g, -8, -8, 40, [R.shade(P[0], 1.2), P[0], P[1]]);
        S.circle(g, 0, 0, 29);
        g.fill();
    });

    add('kiping', 'Kiping (Pahiyas)', 'farm', 1.3, ['#e63946', '#e9c46a', '#2a9d8f', '#f4a261', '#ff8fab'], (g, t, P) => {
        [[-34, 8, 0.4], [-12, -10, -0.3], [12, 6, 0.2], [34, -8, -0.5], [0, 22, 0.9], [-26, -22, 1.2], [28, 24, -0.9]].forEach(([x, y, a], i) => {
            g.save();
            g.translate(x, y);
            g.rotate(a + Math.sin(t * 1.8 + i) * 0.08);
            g.globalAlpha = 0.9;
            g.fillStyle = P[i % P.length];
            g.beginPath();
            g.moveTo(0, -24);
            g.quadraticCurveTo(14, -6, 0, 22);
            g.quadraticCurveTo(-14, -6, 0, -24);
            g.fill();
            g.globalAlpha = 1;
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.lineWidth = 1;
            g.beginPath();
            g.moveTo(0, -20);
            g.lineTo(0, 18);
            for (let k = 0; k < 4; k++) {
                g.moveTo(0, -12 + k * 8);
                g.lineTo(-6, -16 + k * 8);
                g.moveTo(0, -12 + k * 8);
                g.lineTo(6, -16 + k * 8);
            }
            g.stroke();
            g.restore();
        });
    });

    // ---- Undas & Halloween -------------------------------------------

    add('pumpkin', 'Pumpkin', 'spooky', 1.15, ['#ff7518', '#3f8f4a'], (g, t, P) => {
        const fl = 0.7 + 0.3 * Math.sin(t * 11) * Math.sin(t * 6.3);
        g.fillStyle = P[1];
        g.fillRect(-4, -46, 8, 14);
        for (const [x, rx] of [[-26, 22], [26, 22], [-12, 22], [12, 22], [0, 20]]) {
            g.fillStyle = S.rad(g, x - 6, -8, 46, [R.shade(P[0], 1.2), P[0], R.shade(P[0], 0.7)]);
            g.beginPath();
            g.ellipse(x, 2, rx, 36, 0, 0, TAU);
            g.fill();
        }
        g.fillStyle = 'rgba(255,214,90,' + (0.75 + 0.25 * fl).toFixed(2) + ')';
        for (const side of [-1, 1]) {
            g.beginPath();
            g.moveTo(side * 22, -12);
            g.lineTo(side * 8, -12);
            g.lineTo(side * 15, -24);
            g.fill();
        }
        g.beginPath();
        g.moveTo(-26, 8);
        for (let i = 0; i <= 6; i++) g.lineTo(-26 + i * 8.6, i % 2 ? 14 : 8);
        g.lineTo(24, 18);
        g.quadraticCurveTo(0, 32, -24, 18);
        g.closePath();
        g.fill();
    });

    add('bat', 'Bat', 'spooky', 1.8, ['#1b1530'], (g, t, P) => {
        S.bat(g, 0, Math.sin(t * 3) * 4, 80, Math.sin(t * 9), P[0]);
    });

    add('bouquet', 'White & yellow flowers', 'spooky', 0.9, ['#ffffff', '#f2c14e', '#3f8f4a'], (g, t, P) => {
        g.fillStyle = P[2];
        for (const a of [-2.2, -1.6, -1.0, -2.6, -0.6]) {
            S.leaf(g, 0, 30, 34, 7, a);
            g.fill();
        }
        g.strokeStyle = R.shade(P[2], 0.8);
        g.lineWidth = 2;
        for (const x of [-22, -8, 6, 20]) {
            g.beginPath();
            g.moveTo(0, 40);
            g.lineTo(x, -6);
            g.stroke();
        }
        [[-22, -14, 0], [-6, -24, 1], [10, -14, 0], [24, -26, 1], [0, -6, 0], [-28, -30, 1]].forEach(([x, y, k], i) => {
            const col = k ? P[1] : P[0];
            for (let ring = 0; ring < 2; ring++) {
                for (let j = 0; j < 12; j++) {
                    const a = (j * TAU) / 12 + ring * 0.26 + Math.sin(t + i) * 0.04;
                    g.fillStyle = ring ? col : R.shade(col, 0.9);
                    g.beginPath();
                    g.ellipse(x + Math.cos(a) * (8 - ring * 3), y + Math.sin(a) * (8 - ring * 3), 4.5 - ring, 1.8, a, 0, TAU);
                    g.fill();
                }
            }
            S.dot(g, x, y, 2.6, k ? R.shade(P[1], 0.75) : P[1]);
        });
        g.fillStyle = S.lin(g, -26, 20, 26, 20, ['#e8dcc8', '#fbf6ec', '#d9cbb3']);
        g.beginPath();
        g.moveTo(-26, 14);
        g.lineTo(26, 14);
        g.lineTo(6, 50);
        g.lineTo(-6, 50);
        g.closePath();
        g.fill();
    }, { quiet: true });

    // ---- Party & school ----------------------------------------------

    add('cake', 'Birthday cake', 'party', 1, ['#ff8fab', '#fff1e6', '#8b5cf6'], (g, t, P) => {
        g.fillStyle = S.lin(g, 0, 0, 0, 44, [P[0], R.shade(P[0], 0.8)]);
        R.roundRect(g, -40, 6, 80, 38, 6);
        g.fill();
        g.fillStyle = S.lin(g, 0, -20, 0, 8, [R.shade(P[2], 1.2), P[2]]);
        R.roundRect(g, -28, -18, 56, 28, 6);
        g.fill();
        g.fillStyle = P[1];
        for (const [x0, w, y] of [[-40, 80, 6], [-28, 56, -18]]) {
            g.beginPath();
            g.moveTo(x0, y);
            g.lineTo(x0 + w, y);
            for (let i = 8; i >= 0; i--) {
                const x = x0 + (i * w) / 8;
                g.quadraticCurveTo(x + w / 16, y + (i % 2 ? 9 : 4), x, y + 3);
            }
            g.fill();
        }
        ['#22d3ee', '#f5c542', '#ffffff', '#3fbf7f'].forEach((c, i) => {
            for (let k = 0; k < 3; k++) S.dot(g, -32 + rnd(i * 7 + k) * 64, 22 + rnd(i * 3 + k * 5) * 16, 1.8, c);
        });
        for (const x of [-14, 0, 14]) {
            g.fillStyle = x ? '#a0c4ff' : '#ffd166';
            g.fillRect(x - 2.5, -34, 5, 16);
            const fl = 1 + 0.15 * Math.sin(t * 13 + x) + 0.08 * Math.sin(t * 21 + x * 2);
            S.glow(g, x, -40, 9, '#ffb347', 0.4);
            S.flame(g, x + Math.sin(t * 3 + x) * 0.8, -34, 3.4, 10 * fl);
        }
    });

    add('grad-cap', 'Graduation cap', 'party', 1.3, ['#1b1f2e', '#d4af37'], (g, t, P) => {
        g.fillStyle = R.shade(P[0], 1.3);
        g.beginPath();
        g.moveTo(-28, 2);
        g.lineTo(-28, 22);
        g.quadraticCurveTo(0, 34, 28, 22);
        g.lineTo(28, 2);
        g.fill();
        g.fillStyle = S.lin(g, -60, -20, 60, 20, [R.shade(P[0], 1.6), P[0]]);
        g.beginPath();
        g.moveTo(0, -30);
        g.lineTo(62, -6);
        g.lineTo(0, 14);
        g.lineTo(-62, -6);
        g.closePath();
        g.fill();
        g.strokeStyle = 'rgba(255,255,255,.4)';
        g.lineWidth = 1.6;
        g.stroke();
        S.dot(g, 0, -8, 4, P[1]);
        const sw = Math.sin(t * 2.6) * 0.18;
        g.save();
        g.translate(0, -8);
        g.strokeStyle = P[1];
        g.lineWidth = 2.5;
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(42, 6);
        g.stroke();
        g.translate(42, 6);
        g.rotate(sw);
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(0, 26);
        g.stroke();
        g.fillStyle = P[1];
        g.beginPath();
        g.moveTo(-4, 24);
        g.lineTo(4, 24);
        g.lineTo(6, 40);
        g.lineTo(-6, 40);
        g.fill();
        g.restore();
    });

    add('trophy', 'Trophy', 'party', 0.85, ['#f5c542', '#5d4037'], (g, t, P) => {
        const gold = S.lin(g, -30, 0, 30, 0, [R.shade(P[0], 0.75), R.shade(P[0], 1.3), P[0], R.shade(P[0], 0.7)]);
        g.strokeStyle = P[0];
        g.lineWidth = 5;
        for (const side of [-1, 1]) {
            g.beginPath();
            g.arc(side * 28, -18, 11, side > 0 ? -1.4 : Math.PI + 1.4, side > 0 ? 1.4 : Math.PI - 1.4, side < 0);
            g.stroke();
        }
        g.fillStyle = gold;
        g.beginPath();
        g.moveTo(-30, -36);
        g.lineTo(30, -36);
        g.quadraticCurveTo(30, 6, 0, 10);
        g.quadraticCurveTo(-30, 6, -30, -36);
        g.fill();
        g.fillRect(-5, 8, 10, 14);
        g.fillRect(-18, 20, 36, 7);
        g.fillStyle = P[1];
        R.roundRect(g, -24, 27, 48, 16, 3);
        g.fill();
        g.fillStyle = R.shade(P[0], 1.25);
        S.star(g, 0, -16, 10, 5, 0.45);
        g.fill();
        const sh = ((t * 0.6) % 1.6) - 0.3;
        g.save();
        g.beginPath();
        g.moveTo(-30, -36);
        g.lineTo(30, -36);
        g.quadraticCurveTo(30, 6, 0, 10);
        g.quadraticCurveTo(-30, 6, -30, -36);
        g.clip();
        g.fillStyle = 'rgba(255,255,255,.45)';
        g.beginPath();
        g.moveTo(-40 + sh * 80, -40);
        g.lineTo(-30 + sh * 80, -40);
        g.lineTo(-50 + sh * 80, 12);
        g.lineTo(-60 + sh * 80, 12);
        g.fill();
        g.restore();
    });

    add('crown', 'Crown', 'party', 1.4, ['#f5c542', '#e63946', '#22d3ee'], (g, t, P) => {
        g.fillStyle = S.lin(g, 0, -40, 0, 30, [R.shade(P[0], 1.3), P[0], R.shade(P[0], 0.72)]);
        g.beginPath();
        g.moveTo(-56, 30);
        g.lineTo(-62, -26);
        g.lineTo(-30, 0);
        g.lineTo(0, -40);
        g.lineTo(30, 0);
        g.lineTo(62, -26);
        g.lineTo(56, 30);
        g.closePath();
        g.fill();
        g.fillStyle = R.shade(P[0], 0.8);
        g.fillRect(-56, 22, 112, 10);
        [[-62, -26], [0, -40], [62, -26]].forEach(([x, y]) => S.dot(g, x, y, 5.5, R.shade(P[0], 1.25)));
        [[-30, 12, P[1]], [0, 8, P[2]], [30, 12, P[1]]].forEach(([x, y, c], i) => {
            S.dot(g, x, y, 7, c);
            const tw = Math.sin(t * 3 + i * 2);
            if (tw > 0) {
                g.globalAlpha = tw;
                g.fillStyle = '#ffffff';
                S.star4(g, x + 3, y - 3, 5 * tw);
                g.fill();
                g.globalAlpha = 1;
            }
        });
    });

    add('pancit', 'Pancit (long life)', 'party', 1.3, ['#f2d16b', '#ffffff', '#0038a8'], (g, t, P) => {
        g.strokeStyle = 'rgba(255,255,255,.6)';
        g.lineWidth = 2.4;
        g.lineCap = 'round';
        for (let i = 0; i < 3; i++) {
            const p = (t * 0.55 + i / 3) % 1;
            g.globalAlpha = Math.sin(Math.PI * p) * 0.8;
            const x = -20 + i * 20;
            g.beginPath();
            g.moveTo(x, -16 - p * 20);
            g.bezierCurveTo(x + 6, -22 - p * 20, x - 6, -28 - p * 20, x, -34 - p * 20);
            g.stroke();
        }
        g.globalAlpha = 1;
        g.fillStyle = P[0];
        g.beginPath();
        g.ellipse(0, -2, 52, 14, 0, 0, TAU);
        g.fill();
        g.strokeStyle = R.shade(P[0], 0.82);
        g.lineWidth = 1.4;
        for (let i = 0; i < 9; i++) {
            g.beginPath();
            for (let x = -44; x <= 44; x += 4) {
                const y = -4 + (i - 4) * 2 + Math.sin(x * 0.3 + i) * 2;
                if (x === -44) g.moveTo(x, y);
                else g.lineTo(x, y);
            }
            g.stroke();
        }
        for (const [x, y, c] of [[-20, -6, '#e67e22'], [8, -8, '#3f8f4a'], [24, -2, '#e67e22'], [-4, 0, '#c0392b'], [34, -6, '#3f8f4a']]) {
            g.fillStyle = c;
            g.fillRect(x - 3, y - 1.5, 6, 3);
        }
        S.dot(g, 40, -10, 5, '#9bd54a');
        g.fillStyle = S.lin(g, 0, 0, 0, 40, [P[1], R.shade(P[1], 0.86)]);
        g.beginPath();
        g.moveTo(-56, -2);
        g.quadraticCurveTo(-52, 40, 0, 42);
        g.quadraticCurveTo(52, 40, 56, -2);
        g.quadraticCurveTo(0, 12, -56, -2);
        g.fill();
        g.strokeStyle = P[2];
        g.lineWidth = 2.5;
        g.beginPath();
        g.moveTo(-50, 14);
        g.quadraticCurveTo(0, 30, 50, 14);
        g.stroke();
    });

    // ---- Badges & social (they write sticker.text) ----------------------

    add('burst', 'Burst badge', 'badge', 1, ['#ff4f86', '#ffffff'], (g, t, P, o) => {
        g.save();
        g.scale(1 + 0.04 * Math.sin(t * 4), 1 + 0.04 * Math.sin(t * 4));
        g.save();
        g.rotate(t * 0.25);
        S.burst(g, 0, 0, 48, 18, 0.84);
        g.fillStyle = P[0];
        g.fill();
        g.restore();
        g.strokeStyle = R.hexA(P[1], 0.6);
        g.lineWidth = 1.6;
        g.setLineDash([3, 3]);
        S.circle(g, 0, 0, 34);
        g.stroke();
        g.setLineDash([]);
        g.rotate(-0.12);
        fitText(g, o.text, 0, 1, 60, 34, o, P[1], 900, 2);
        g.restore();
    }, { text: 'SALE!' });

    add('ribbon', 'Ribbon banner', 'badge', 2.6, ['@primary', '#ffffff'], (g, t, P, o) => {
        g.save();
        g.rotate(Math.sin(t * 2) * 0.02);
        g.fillStyle = R.shade(P[0], 0.7);
        for (const side of [-1, 1]) {
            g.beginPath();
            g.moveTo(side * 96, -20);
            g.lineTo(side * 128, -20);
            g.lineTo(side * 114, 8);
            g.lineTo(side * 128, 36);
            g.lineTo(side * 96, 36);
            g.closePath();
            g.fill();
        }
        g.fillStyle = R.shade(P[0], 0.5);
        for (const side of [-1, 1]) {
            g.beginPath();
            g.moveTo(side * 108, 26);
            g.lineTo(side * 96, 38);
            g.lineTo(side * 96, 26);
            g.fill();
        }
        g.fillStyle = S.lin(g, 0, -36, 0, 30, [R.shade(P[0], 1.15), P[0]]);
        g.fillRect(-108, -36, 216, 64);
        fitText(g, o.text, 0, -3, 184, 42, o, P[1], 900, 1);
        g.restore();
    }, { text: 'NEW!' });

    add('circle-badge', 'Circle badge', 'badge', 1, ['@accent', '#1b1f2e'], (g, t, P, o) => {
        g.fillStyle = P[0];
        S.circle(g, 0, 0, 46);
        g.fill();
        g.save();
        g.rotate(t * 0.5);
        g.strokeStyle = P[1];
        g.lineWidth = 2;
        g.setLineDash([5, 4]);
        S.circle(g, 0, 0, 39);
        g.stroke();
        g.restore();
        fitText(g, o.text, 0, 0, 58, 40, o, P[1], 900, 2);
    }, { text: '50% OFF' });

    add('price-tag', 'Price tag', 'badge', 1.7, ['#f5c542', '#1b1f2e'], (g, t, P, o) => {
        g.save();
        g.translate(-64, -16);
        g.rotate(0.12 + Math.sin(t * 2) * 0.08);
        g.strokeStyle = 'rgba(255,255,255,.85)';
        g.lineWidth = 1.6;
        g.beginPath();
        g.moveTo(0, 0);
        g.quadraticCurveTo(-10, -30, 6, -34);
        g.stroke();
        g.fillStyle = P[0];
        g.beginPath();
        g.moveTo(-8, 0);
        g.lineTo(18, -26);
        g.lineTo(140, -26);
        g.lineTo(140, 26);
        g.lineTo(18, 26);
        g.closePath();
        g.fill();
        g.fillStyle = 'rgba(0,0,0,.25)';
        S.circle(g, 10, 0, 5);
        g.fill();
        fitText(g, o.text, 80, 1, 100, 36, o, P[1], 900, 1);
        g.restore();
    }, { text: '₱99' });

    add('live', 'LIVE', 'badge', 2.6, ['#e8193c', '#ffffff'], (g, t, P, o) => {
        g.fillStyle = P[0];
        R.roundRect(g, -128, -36, 256, 72, 36);
        g.fill();
        const on = Math.floor(t * 1.6) % 2 === 0;
        S.dot(g, -88, 0, 13, on ? P[1] : R.hexA(P[1], 0.35));
        fitText(g, o.text, 22, 2, 160, 44, o, P[1], 900, 1);
    }, { text: 'LIVE' });

    add('pill', 'Label', 'badge', 3.6, ['@primary', '#ffffff'], (g, t, P, o) => {
        g.fillStyle = P[0];
        R.roundRect(g, -176, -40, 352, 80, 40);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.14)';
        R.roundRect(g, -168, -35, 336, 30, 15);
        g.fill();
        fitText(g, o.text, 0, 2, 300, 42, o, P[1], 800, 1);
    }, { text: 'Link in bio' });

    add('speech', 'Speech bubble', 'badge', 1.4, ['#ffffff', '#1b1f2e'], (g, t, P, o) => {
        const s = 1 + 0.03 * Math.sin(t * 3);
        g.save();
        g.scale(s, s);
        g.fillStyle = P[0];
        R.roundRect(g, -66, -42, 132, 68, 26);
        g.fill();
        g.beginPath();
        g.moveTo(-30, 22);
        g.lineTo(-44, 46);
        g.lineTo(-10, 24);
        g.fill();
        fitText(g, o.text, 0, -8, 108, 40, o, P[1], 800, 2);
        g.restore();
    }, { text: 'Wow!' });

    add('arrow', 'Curvy arrow', 'badge', 1.7, ['@accent'], (g, t, P) => {
        const n = Math.sin(t * 4) * 4;
        g.save();
        g.translate(n, -n * 0.4);
        g.strokeStyle = P[0];
        g.lineWidth = 7;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.beginPath();
        g.moveTo(-74, 26);
        g.bezierCurveTo(-40, -30, 10, 30, 62, -14);
        g.stroke();
        g.beginPath();
        g.moveTo(40, -20);
        g.lineTo(64, -15);
        g.lineTo(54, 8);
        g.stroke();
        g.restore();
    });

    add('arrow-down', 'Arrow down', 'badge', 0.7, ['@accent'], (g, t, P) => {
        const b = Math.abs(Math.sin(t * 3.2)) * 10;
        g.fillStyle = P[0];
        g.beginPath();
        g.moveTo(-12, -46 + b);
        g.lineTo(12, -46 + b);
        g.lineTo(12, 4 + b);
        g.lineTo(30, 4 + b);
        g.lineTo(0, 40 + b);
        g.lineTo(-30, 4 + b);
        g.lineTo(-12, 4 + b);
        g.closePath();
        g.fill();
    });

    add('pin', 'Location pin', 'badge', 0.75, ['#e8193c', '#ffffff'], (g, t, P) => {
        const b = Math.abs(Math.sin(t * 2.8)) * 8;
        g.fillStyle = 'rgba(0,0,0,' + (0.3 - b * 0.015).toFixed(3) + ')';
        g.beginPath();
        g.ellipse(0, 44, 14 - b * 0.4, 4, 0, 0, TAU);
        g.fill();
        g.save();
        g.translate(0, -b);
        g.fillStyle = S.lin(g, -30, -40, 30, 30, [R.shade(P[0], 1.2), P[0], R.shade(P[0], 0.75)]);
        g.beginPath();
        g.moveTo(0, 42);
        g.bezierCurveTo(-8, 22, -32, 6, -32, -14);
        g.arc(0, -14, 32, Math.PI, 0);
        g.bezierCurveTo(32, 6, 8, 22, 0, 42);
        g.fill();
        S.dot(g, 0, -14, 12, P[1]);
        g.restore();
    });

    add('like', 'Likes bubble', 'badge', 1.6, ['#ff3b5c', '#ffffff'], (g, t, P, o) => {
        const x = t % 2.2;
        const s = x < 0.4 ? 1 + 0.15 * Math.sin((Math.PI * x) / 0.4) : 1;
        g.save();
        g.scale(s, s);
        g.fillStyle = P[0];
        R.roundRect(g, -76, -34, 152, 60, 18);
        g.fill();
        g.beginPath();
        g.moveTo(-8, 26);
        g.lineTo(0, 40);
        g.lineTo(8, 26);
        g.fill();
        g.fillStyle = P[1];
        S.heart(g, -42, 0, 22);
        g.fill();
        fitText(g, o.text, 18, -3, 72, 36, o, P[1], 800, 1);
        g.restore();
    }, { text: '1.2K' });

    add('stars-rating', '5-star rating', 'badge', 4.2, ['#f5c542', '#5b6275'], (g, t, P) => {
        for (let i = 0; i < 5; i++) {
            const x = -168 + i * 84;
            const q = clamp((t - i * 0.22) / 0.4, 0, 1);
            S.star(g, x, 2, 36, 5, 0.45);
            g.fillStyle = P[1];
            g.fill();
            if (q > 0) {
                const s = Math.max(0.01, R.ease.back(q));
                g.save();
                g.translate(x, 2);
                g.scale(s, s);
                S.star(g, 0, 0, 36, 5, 0.45);
                g.fillStyle = S.lin(g, 0, -36, 0, 36, [R.shade(P[0], 1.25), P[0], R.shade(P[0], 0.82)]);
                g.fill();
                g.restore();
            }
        }
    });

    add('check', 'Check mark', 'badge', 1, ['#34c38f', '#ffffff'], (g, t, P) => {
        const q = R.ease.out(Math.min(1, t / 0.7));
        g.fillStyle = P[0];
        S.circle(g, 0, 0, 44);
        g.fill();
        g.strokeStyle = P[1];
        g.lineWidth = 10;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.setLineDash([95 * q, 200]);
        g.beginPath();
        g.moveTo(-22, 2);
        g.lineTo(-6, 18);
        g.lineTo(24, -14);
        g.stroke();
        g.setLineDash([]);
    });

    // ---- Emoji ---------------------------------------------------------

    ST.emoji = { key: 'emoji', label: 'Emoji', cat: 'emoji', ar: 1, colors: [], text: '🎉', draw: (g, t, P, o) => {
        g.font = '84px ' + R.EMOJI_FONT;
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillStyle = '#000';
        g.fillText(String(o.text || '🎉'), 0, 4);
    } };

    /** Emoji to pick from, in groups. */
    R.EMOJI_SETS = {
        Celebrate: ['🎉', '🎊', '🥳', '🎈', '🎁', '🎂', '🍰', '🎆', '🎇', '✨', '🎀', '🪅'],
        Christmas: ['🎄', '🎅', '🤶', '⛄', '❄️', '🦌', '🔔', '🕯️', '⭐', '🌟', '🧦', '🍪'],
        Love: ['❤️', '💛', '💖', '💕', '💌', '🌹', '💐', '😍', '🥰', '🤗', '🤝', '💝'],
        Faith: ['✝️', '⛪', '🙏', '🕊️', '🕯️', '🌅', '🐣', '🥚', '🌷', '📿', '🤍', '💜'],
        'Ramadan & Eid': ['🌙', '☪️', '🕌', '⭐', '🤲', '🐐', '🐄', '🍽️', '💫', '🌟', '🤍', '💚'],
        'Lunar New Year': ['🧧', '🏮', '🐉', '🐐', '🍊', '💰', '🥮', '🎋', '🐎', '🐒', '🍵', '🀄'],
        'Food & farm': ['🍚', '🍜', '🥭', '🍌', '🥥', '🍍', '🌾', '🌱', '🌿', '🐃', '🐓', '🚜'],
        'School & work': ['🎓', '📚', '✏️', '🏫', '🍎', '🏆', '🥇', '💼', '📈', '💡', '✅', '📌'],
        Games: ['🎮', '🕹️', '🎲', '♟️', '🃏', '🏆', '🎖️', '⚔️', '🛡️', '👑', '🔥', '💥'],
        Reactions: ['😂', '😍', '😮', '😢', '😎', '🤩', '🤔', '👏', '👍', '🙌', '💯', '🔥'],
        'Weather & sea': ['☀️', '🌤️', '🌧️', '⛈️', '🌈', '🌊', '🌴', '🏖️', '🌸', '🌻', '🍂', '🌙'],
        Pointers: ['👉', '👈', '👇', '👆', '➡️', '⬇️', '❗', '❓', '✔️', '❌', '📍', '🔔'],
    };

    // ------------------------------------------------------------------
    // Drawing a sticker item
    // ------------------------------------------------------------------

    /** A sticker's colours: its own, else the sticker's (brand tokens filled in). */
    function palette(def, st) {
        const c = R.fx && R.fx.colors ? R.fx.colors() : { primary: '#556ee6', accent: '#f1b44c', label: '#ff4f86', stroke: '#1b1f2e' };
        const own = (st && st.colors && typeof st.colors === 'object') ? st.colors : {};
        return (def.colors || []).map((col, i) => {
            const v = own[i] || col;
            return typeof v === 'string' && v.charAt(0) === '@' ? (c[v.slice(1)] || '#888888') : v;
        });
    }
    D.palette = palette;
    /** The colours a sticker starts with (brand tokens filled in), for the colour pickers. */
    D.stickerColors = (key) => palette(ST[key] || { colors: [] }, null);

    const arOf = (def) => def.ar || 1;
    D.arOf = (st) => arOf(ST[(st || {}).key] || ST.emoji);

    /** Draws def at its natural size into g, centred on the origin, box w × h. */
    function paintDef(g, def, w, h, t, P, o) {
        g.save();
        const s = h / 100;
        g.scale(s, s);
        g.lineJoin = 'round';
        def.draw(g, t, P, o);
        g.restore();
    }

    // a layer for a sticker with a shadow or an outline (one shadow under the whole sticker)
    const layers = [];
    function stickerLayer(i, w, h) {
        if (!layers[i]) {
            const c = document.createElement('canvas');
            c.g = c.getContext('2d');
            layers[i] = c;
        }
        const c = layers[i];
        w = Math.max(1, Math.min(4096, Math.ceil(w)));
        h = Math.max(1, Math.min(4096, Math.ceil(h)));
        if (c.width !== w || c.height !== h) {
            c.width = w;
            c.height = h;
        }
        c.g.setTransform(1, 0, 0, 1, 0, 0);
        c.g.globalAlpha = 1;
        c.g.globalCompositeOperation = 'source-over';
        c.g.shadowColor = 'transparent';
        c.g.clearRect(0, 0, w, h);
        return c;
    }

    /** One sticker item at time t (preview and export). */
    D.drawSticker = function (ctx, item, t, W, H, env) {
        const st = item.sticker || {};
        const def = ST[st.key];
        if (!def) return;
        const box = item.box || { x: 0.5, y: 0.5, w: 0.3, rot: 0 };
        const w = box.w * W, h = w / arOf(def);
        const cx = box.x * W, cy = box.y * H;
        if (env && env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        const local = (Math.max(0, t - item.start) + (Number(st.t0) || 0)) * (st.speed === undefined || st.speed === null ? 1 : clamp(Number(st.speed), 0, 4));
        const P = palette(def, st);
        let font = 'Poppins';
        try {
            const p = R.current, th = p && env && env.theme ? env.theme(p.themeId) : null;
            if (th && th.headingFont) font = th.headingFont;
        } catch (e) { /* the default font then */ }
        const o = { text: st.text === undefined || st.text === null ? def.text : st.text, caption: st.caption, font };
        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        R.withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        R.revealClip(ctx, a, -w * 0.6, -h * 0.6, w * 1.2, h * 1.2);
        R.flip(ctx, item);
        const fl = [];
        if (a.bright > 0.01) fl.push('brightness(' + (1 + a.bright).toFixed(2) + ')');
        if (a.blur > 0.1) fl.push('blur(' + a.blur.toFixed(1) + 'px)');
        if (!item.shadow && !item.outline) {
            if (fl.length) ctx.filter = fl.join(' ');
            paintDef(ctx, def, w, h, local, P, o);
            ctx.restore();
            return;
        }
        // on a layer first: one shadow and one outline round the whole sticker
        const m = ctx.getTransform();
        const k = clamp(Math.hypot(m.a, m.b), 0.05, 3);
        const pad = h * 0.16;
        const lw = (w + 2 * pad) * k, lh = (h + 2 * pad) * k;
        const L = stickerLayer(0, lw, lh);
        L.g.setTransform(k, 0, 0, k, (w / 2 + pad) * k, (h / 2 + pad) * k);
        paintDef(L.g, def, w, h, local, P, o);
        let out = L;
        if (item.outline) {
            const O = stickerLayer(1, lw, lh);
            const r = Math.max(1.5, h * 0.035 * k);
            for (let i = 0; i < 12; i++) {
                const ang = (i * TAU) / 12;
                O.g.drawImage(L, Math.cos(ang) * r, Math.sin(ang) * r);
            }
            O.g.globalCompositeOperation = 'source-in';
            O.g.fillStyle = typeof item.outline === 'string' ? item.outline : '#ffffff';
            O.g.fillRect(0, 0, O.width, O.height);
            O.g.globalCompositeOperation = 'source-over';
            O.g.drawImage(L, 0, 0);
            out = O;
        }
        if (item.shadow) {
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = h * 0.08 * k;
            ctx.shadowOffsetY = h * 0.035 * k;
        }
        if (fl.length) ctx.filter = fl.join(' ');
        ctx.drawImage(out, -w / 2 - pad, -h / 2 - pad, w + 2 * pad, h + 2 * pad);
        ctx.restore();
    };

    /** A sticker (key, or { key, text, colors }) for a panel tile: fits w × h of g at time t. */
    D.paintSticker = function (g, spec, w, h, t) {
        const st = typeof spec === 'string' ? { key: spec } : spec;
        const def = ST[st.key];
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, w, h);
        if (def) {
            const ar = arOf(def);
            let bh = h * 0.8, bw = bh * ar;
            if (bw > w * 0.86) {
                bw = w * 0.86;
                bh = bw / ar;
            }
            g.translate(w / 2, h / 2);
            try {
                paintDef(g, def, bw, bh, t || 0, palette(def, st), { text: st.text === undefined ? def.text : st.text, caption: st.caption, font: 'Poppins' });
            } catch (e) { /* preview only */ }
        }
        g.restore();
    };
})();
