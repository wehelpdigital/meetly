/*
 * Meetly meeting room: fun camera filters (window.Meet.filters).
 *
 *   Meet.filters.list            the 120 filters in picker order: [{ key, label, cat, face, screen, look, hint?, frame? }]
 *   Meet.filters.cats            the picker tabs: [{ key, label }]
 *   Meet.filters.get(key)        one filter, or null
 *   Meet.filters.needsFace(f)    true when it follows a face (a hat, glasses, ears...), so the face model loads
 *   Meet.filters.load()          loads MediaPipe's FaceLandmarker (the same tasks-vision bundle as the backgrounds)
 *   Meet.filters.ready()         true once it has loaded
 *   Meet.filters.warm(video)     loads it and has it look at the camera twice, out of sight: the first look takes
 *                                a second or two while the graphics card gets ready (meet-media.js does this before
 *                                a face filter or skin smoothing shows, so the picture that is sent never stalls)
 *   Meet.filters.warmed()        true once that is done
 *
 * The face model runs in a worker (meet-vision.js) when the browser can: it never freezes the page, and the
 * faces come back a frame later (the tracking carries the props on at the speed the face moves). Else it runs
 * in the page, as before.
 *   Meet.filters.tracker()       finds and follows the faces on one camera: { update(video, W, H) → tracks, frame }
 *                                (the skin smoothing in meet-beauty.js and a fun filter share one)
 *   Meet.filters.runner()        a renderer for one camera: { draw(g, video, W, H, filter, src, tracker?), reset() }
 *   Meet.filters.thumb(c, key)   paints a picker tile: the filter on a drawn face
 *   Meet.filters.thumbAsync(key, w, h)  the same, painted in a worker when the browser can (a Promise of an
 *                                ImageBitmap, kept): the first time, a tabful took a third of a second in
 *                                the page and froze it
 *
 * Everything is drawn in code: no image files, no licences. A face prop is drawn
 * in the face's own frame (origin between the eyes, x along the eyes, y down the
 * face, 100 units = the distance between the eyes), so one drawing fits every face
 * size, tilt and distance. Up to three faces on one camera get the filter.
 * The picture that is sent is not mirrored; the self view mirrors it like a mirror.
 *
 * Classic script (no build step).
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const SELF_URL = typeof document !== 'undefined' && document.currentScript ? document.currentScript.src : '';
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const lerp = (a, b, k) => a + (b - a) * k;
    const hash = (n) => {
        const x = Math.sin(n * 127.1 + 311.7) * 43758.5453;
        return x - Math.floor(x);
    };
    const SKIN = 'rgb(232,180,143)';

    // ------------------------------------------------------------------
    // Drawing helpers
    // ------------------------------------------------------------------

    function lin(g, x0, y0, x1, y1, stops) {
        const gr = g.createLinearGradient(x0, y0, x1, y1);
        for (const [o, c] of stops) gr.addColorStop(o, c);
        return gr;
    }
    function rad(g, x, y, r0, r1, stops) {
        const gr = g.createRadialGradient(x, y, Math.max(0, r0), x, y, Math.max(0.01, r1));
        for (const [o, c] of stops) gr.addColorStop(o, c);
        return gr;
    }
    function ell(g, x, y, rx, ry, rot) {
        g.beginPath();
        g.ellipse(x, y, Math.abs(rx), Math.abs(ry), rot || 0, 0, TAU);
    }
    function circ(g, x, y, r) {
        g.beginPath();
        g.arc(x, y, Math.abs(r), 0, TAU);
    }
    function rrect(g, x, y, w, h, r) {
        g.beginPath();
        r = Math.min(r, w / 2, h / 2);
        g.moveTo(x + r, y);
        g.arcTo(x + w, y, x + w, y + h, r);
        g.arcTo(x + w, y + h, x, y + h, r);
        g.arcTo(x, y + h, x, y, r);
        g.arcTo(x, y, x + w, y, r);
        g.closePath();
    }
    function heart(g, x, y, s) {
        g.beginPath();
        g.moveTo(x, y + 0.42 * s);
        g.bezierCurveTo(x - 0.62 * s, y - 0.02 * s, x - 0.42 * s, y - 0.62 * s, x, y - 0.24 * s);
        g.bezierCurveTo(x + 0.42 * s, y - 0.62 * s, x + 0.62 * s, y - 0.02 * s, x, y + 0.42 * s);
        g.closePath();
    }
    function star(g, x, y, r, n, inner, rot) {
        g.beginPath();
        for (let i = 0; i < n * 2; i++) {
            const rr = i % 2 ? r * inner : r, a = rot + (i * Math.PI) / n;
            g.lineTo(x + Math.cos(a) * rr, y + Math.sin(a) * rr);
        }
        g.closePath();
    }
    function star4(g, x, y, r) {
        g.beginPath();
        g.moveTo(x, y - r);
        g.quadraticCurveTo(x, y, x + r, y);
        g.quadraticCurveTo(x, y, x, y + r);
        g.quadraticCurveTo(x, y, x - r, y);
        g.quadraticCurveTo(x, y, x, y - r);
        g.closePath();
    }
    function moon(g, x, y, r) {
        g.beginPath();
        g.moveTo(x, y - r);
        g.bezierCurveTo(x - 1.35 * r, y - r, x - 1.35 * r, y + r, x, y + r);
        g.bezierCurveTo(x - 0.75 * r, y + 0.6 * r, x - 0.75 * r, y - 0.6 * r, x, y - r);
        g.closePath();
    }
    /** A closed, smooth line through the points, added to the current path. */
    function loop(g, pts, kx, ky, cx, cy) {
        kx = kx || 1;
        ky = ky || kx;
        cx = cx || 0;
        cy = cy || 0;
        const P = pts.map((p) => ({ x: cx + (p.x - cx) * kx, y: cy + (p.y - cy) * ky }));
        const n = P.length, m = (a, b) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
        const s = m(P[n - 1], P[0]);
        g.moveTo(s.x, s.y);
        for (let i = 0; i < n; i++) {
            const q = m(P[i], P[(i + 1) % n]);
            g.quadraticCurveTo(P[i].x, P[i].y, q.x, q.y);
        }
        g.closePath();
    }
    function shade(g, F, a, blur, dy) {
        g.shadowColor = 'rgba(0,0,0,' + a + ')';
        g.shadowBlur = blur * F.s;
        g.shadowOffsetY = (dy || 0) * F.s;
    }
    function noShade(g) {
        g.shadowColor = 'transparent';
        g.shadowBlur = 0;
        g.shadowOffsetY = 0;
    }
    function at(g, x, y, rot, fn) {
        g.save();
        g.translate(x, y);
        if (rot) g.rotate(rot);
        fn();
        g.restore();
    }
    /** A colour made lighter (f > 1) or darker (f < 1); takes #rrggbb or rgb(). */
    function tone(c, f) {
        const hex = /^#?([0-9a-f]{6})$/i.exec(c || ''), rgb = /rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec(c || '');
        let v = hex ? [0, 2, 4].map((i) => parseInt(hex[1].slice(i, i + 2), 16)) : rgb ? [+rgb[1], +rgb[2], +rgb[3]] : [232, 180, 143];
        v = v.map((x) => clamp(Math.round(f > 1 ? x + (255 - x) * (f - 1) : x * f), 0, 255));
        return 'rgb(' + v.join(',') + ')';
    }
    function sparkle(g, x, y, r, t, ph, col) {
        const a = 0.5 + 0.5 * Math.sin(t * 5 + ph);
        if (a < 0.08) return;
        g.save();
        g.globalAlpha *= a;
        g.fillStyle = col || '#fff';
        star4(g, x, y, r * (0.6 + 0.4 * a));
        g.fill();
        g.restore();
    }
    function pom(g, x, y, r, col) {
        g.fillStyle = col;
        for (let i = 0; i < 9; i++) {
            const a = (i * TAU) / 9;
            circ(g, x + Math.cos(a) * r * 0.5, y + Math.sin(a) * r * 0.5, r * 0.52);
            g.fill();
        }
        g.fillStyle = 'rgba(0,0,0,.08)';
        circ(g, x + r * 0.25, y + r * 0.3, r * 0.45);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.4)';
        circ(g, x - r * 0.3, y - r * 0.3, r * 0.3);
        g.fill();
    }
    function fluff(g, x, y, r) {
        g.fillStyle = '#f4f4f6';
        for (let i = 0; i < 7; i++) {
            const a = (i * TAU) / 7;
            circ(g, x + Math.cos(a) * r * 0.45, y + Math.sin(a) * r * 0.45, r * 0.6);
            g.fill();
        }
        g.fillStyle = 'rgba(190,196,210,.6)';
        circ(g, x + r * 0.25, y + r * 0.3, r * 0.4);
        g.fill();
        g.fillStyle = '#fff';
        circ(g, x - r * 0.12, y - r * 0.15, r * 0.55);
        g.fill();
    }
    function flower(g, x, y, r, petal, center, n) {
        n = n || 5;
        g.fillStyle = petal;
        for (let i = 0; i < n; i++) {
            const a = (i * TAU) / n;
            ell(g, x + Math.cos(a) * r * 0.55, y + Math.sin(a) * r * 0.55, r * 0.5, r * 0.36, a);
            g.fill();
        }
        circ(g, x, y, r * 0.32);
        g.fillStyle = center;
        g.fill();
    }
    function cloud(g, x, y, k, col) {
        g.fillStyle = col;
        for (const [dx, dy, r] of [[-62, 10, 34], [-26, -14, 44], [22, -20, 48], [62, 4, 36], [0, 14, 40]]) {
            circ(g, x + dx * k, y + dy * k, r * k);
            g.fill();
        }
        g.fillStyle = 'rgba(255,255,255,.18)';
        circ(g, x - 30 * k, y - 26 * k, 22 * k);
        g.fill();
    }
    function note(g, dbl, col) {
        g.fillStyle = col;
        g.strokeStyle = col;
        g.lineWidth = 4;
        g.lineCap = 'round';
        ell(g, 0, 0, 11, 8, -0.4);
        g.fill();
        g.beginPath();
        g.moveTo(9, -3);
        g.lineTo(9, -42);
        g.stroke();
        if (dbl) {
            ell(g, 30, -6, 11, 8, -0.4);
            g.fill();
            g.beginPath();
            g.moveTo(39, -9);
            g.lineTo(39, -48);
            g.stroke();
            g.lineWidth = 7;
            g.beginPath();
            g.moveTo(9, -42);
            g.lineTo(39, -48);
            g.stroke();
        } else {
            g.beginPath();
            g.moveTo(9, -42);
            g.quadraticCurveTo(24, -34, 20, -18);
            g.stroke();
        }
    }
    const GOLD = [[0, '#fff4bf'], [0.3, '#f7cf4f'], [0.65, '#d9a21f'], [1, '#8f6512']];
    const SILVER = [[0, '#ffffff'], [0.4, '#d9e0ea'], [0.75, '#9aa6b8'], [1, '#6b7587']];
    const mid = (a, b) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });

    /** Where a hat sits: over the middle of the head, at the top of the forehead. */
    function head(F) {
        return { x: (F.faceL.x + F.faceR.x) * 0.3 + F.top.x * 0.4, y: F.top.y };
    }
    /** Runs fn once per side in a frame at the side of the head; x grows outwards. */
    function ears(g, F, spread, lift, tilt, fn) {
        const h = head(F);
        for (const s of [-1, 1]) {
            g.save();
            g.translate(h.x + s * spread, h.y + 12 - lift);
            g.rotate(s * tilt);
            g.scale(s, 1);
            fn(s);
            g.restore();
        }
    }
    /** Runs fn at each eye; x grows outwards. */
    function lensAt(g, F, fn) {
        for (const [e, s] of [[F.eyeL, -1], [F.eyeR, 1]]) {
            g.save();
            g.translate(e.x, e.y);
            g.scale(s, 1);
            fn(s, e);
            g.restore();
        }
    }
    function temples(g, F, col, w) {
        g.strokeStyle = col;
        g.lineWidth = w || 5;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(F.eyeL.x - 38, F.eyeL.y - 6);
        g.lineTo(F.faceL.x + 2, F.faceL.y - 10);
        g.moveTo(F.eyeR.x + 38, F.eyeR.y - 6);
        g.lineTo(F.faceR.x - 2, F.faceR.y - 10);
        g.stroke();
    }
    function bridge(g, F, col, w, r) {
        g.strokeStyle = col;
        g.lineWidth = w;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(F.eyeL.x + r, F.eyeL.y - 2);
        g.quadraticCurveTo((F.eyeL.x + F.eyeR.x) / 2, (F.eyeL.y + F.eyeR.y) / 2 - 16, F.eyeR.x - r, F.eyeR.y - 2);
        g.stroke();
    }
    /** The jaw line: one cheek, round the chin, the other cheek. */
    function jaw(F) {
        return F.oval.slice(8, 29);
    }

    // ------------------------------------------------------------------
    // Face parts: D.name(g, F, options, seconds, state), drawn in the face's frame
    // ------------------------------------------------------------------

    const D = {};

    // ---- hats ----

    D.partyHat = (g, F, o) => {
        const h = head(F);
        at(g, h.x + 26, h.y - 22, 0.24, () => {
            const w = 60, ht = 170;
            const cone = () => {
                g.beginPath();
                g.moveTo(-w, 0);
                g.lineTo(0, -ht);
                g.lineTo(w, 0);
                g.ellipse(0, 0, w, 13, 0, 0, Math.PI);
                g.closePath();
            };
            cone();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = o.c1 || '#ff4d8d';
            g.fill();
            noShade(g);
            g.save();
            cone();
            g.clip();
            g.rotate(-0.55);
            g.fillStyle = o.c2 || '#ffd23f';
            for (let i = -9; i <= 9; i++) g.fillRect(i * 32, -340, 14, 680);
            g.restore();
            cone();
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, 'rgba(0,0,0,.28)'], [0.42, 'rgba(255,255,255,.2)'], [1, 'rgba(0,0,0,.34)']]);
            g.fill();
            g.fillStyle = '#fff';
            for (let i = 0; i < 9; i++) {
                const x = -w + 6 + i * ((2 * w - 12) / 8);
                circ(g, x, Math.sqrt(Math.max(0, 1 - (x / w) ** 2)) * 12, 9);
                g.fill();
            }
            pom(g, 0, -ht, 18, o.c3 || '#5ce1e6');
        });
    };

    D.crown = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y - 4, 0, () => {
            const w = 96;
            g.beginPath();
            g.moveTo(-w, 0);
            g.lineTo(-w - 6, -86);
            g.lineTo(-w * 0.74, -40);
            g.lineTo(-w * 0.5, -100);
            g.lineTo(-w * 0.25, -44);
            g.lineTo(0, -122);
            g.lineTo(w * 0.25, -44);
            g.lineTo(w * 0.5, -100);
            g.lineTo(w * 0.74, -40);
            g.lineTo(w + 6, -86);
            g.lineTo(w, 0);
            g.quadraticCurveTo(0, 20, -w, 0);
            g.closePath();
            shade(g, F, 0.35, 10, 4);
            g.fillStyle = lin(g, 0, -122, 0, 20, GOLD);
            g.fill();
            noShade(g);
            g.lineWidth = 3;
            g.lineJoin = 'round';
            g.strokeStyle = '#8a5d0c';
            g.stroke();
            g.beginPath();
            g.moveTo(-w, 0);
            g.quadraticCurveTo(0, 20, w, 0);
            g.lineTo(w + 1, -26);
            g.quadraticCurveTo(0, -8, -w - 1, -26);
            g.closePath();
            g.fillStyle = lin(g, 0, -26, 0, 20, [[0, '#f9d65c'], [0.5, '#c88d16'], [1, '#7c540a']]);
            g.fill();
            g.stroke();
            for (const [x, c] of [[-w * 0.55, '#e0115f'], [0, '#1e6bff'], [w * 0.55, '#12b76a']]) {
                const y = -12 + 9 * (1 - (x / w) ** 2);
                ell(g, x, y, 12, 9);
                g.fillStyle = rad(g, x - 3, y - 3, 1, 13, [[0, '#fff'], [0.25, c], [1, tone(c, 0.45)]]);
                g.fill();
                g.lineWidth = 2;
                g.stroke();
            }
            for (const [x, y] of [[-w - 6, -86], [-w * 0.5, -100], [w * 0.5, -100], [w + 6, -86]]) {
                circ(g, x, y, 8);
                g.fillStyle = rad(g, x - 2, y - 3, 1, 9, GOLD);
                g.fill();
            }
            circ(g, 0, -126, 10);
            g.fillStyle = rad(g, -3, -129, 1, 11, [[0, '#fff'], [0.6, '#f3e6ff'], [1, '#b9a7d6']]);
            g.fill();
            sparkle(g, -w * 0.5 + 6, -104, 13, t, 0);
            sparkle(g, w + 2, -90, 10, t, 2.5);
        });
    };

    D.tiara = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 14, 0, () => {
            const pt = (k) => ({ x: -95 + 190 * k, y: 10 - 34 * Math.sin(Math.PI * k) });
            const metal = lin(g, 0, -90, 0, 20, SILVER);
            shade(g, F, 0.3, 6, 2);
            for (let i = 1; i < 10; i++) {
                const k = i / 10, p = pt(k), hgt = 16 + 34 * Math.sin(Math.PI * k) ** 2;
                g.beginPath();
                g.moveTo(p.x - 9, p.y);
                g.quadraticCurveTo(p.x - 2, p.y - hgt * 0.6, p.x, p.y - hgt);
                g.quadraticCurveTo(p.x + 2, p.y - hgt * 0.6, p.x + 9, p.y);
                g.closePath();
                g.fillStyle = metal;
                g.fill();
                circ(g, p.x, p.y - hgt - 4, 4.5);
                g.fillStyle = i % 2 ? '#bfe6ff' : '#ffd1ec';
                g.fill();
            }
            g.strokeStyle = metal;
            g.lineWidth = 9;
            g.lineCap = 'round';
            g.beginPath();
            for (let i = 0; i <= 20; i++) {
                const p = pt(i / 20);
                if (i) g.lineTo(p.x, p.y);
                else g.moveTo(p.x, p.y);
            }
            g.stroke();
            noShade(g);
            const c = pt(0.5);
            g.beginPath();
            g.moveTo(c.x, c.y - 64);
            g.lineTo(c.x + 15, c.y - 42);
            g.lineTo(c.x, c.y - 20);
            g.lineTo(c.x - 15, c.y - 42);
            g.closePath();
            g.fillStyle = lin(g, c.x - 15, c.y - 64, c.x + 15, c.y - 20, [[0, '#ffe3f3'], [0.5, '#ff4fa3'], [1, '#a3125e']]);
            g.fill();
            g.lineWidth = 2.5;
            g.strokeStyle = '#eef3f9';
            g.stroke();
            sparkle(g, c.x + 8, c.y - 58, 13, t, 0);
            sparkle(g, pt(0.2).x, pt(0.2).y - 30, 9, t, 2);
            sparkle(g, pt(0.8).x, pt(0.8).y - 30, 9, t, 4);
        });
    };

    D.topHat = (g, F, o) => {
        const h = head(F);
        at(g, h.x, h.y - 6, -0.06, () => {
            ell(g, 0, 0, 132, 26);
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -26, 0, 26, [[0, '#3a3a46'], [1, '#0e0e14']]);
            g.fill();
            noShade(g);
            const crown = () => {
                g.beginPath();
                g.moveTo(-74, -2);
                g.lineTo(-80, -188);
                g.ellipse(0, -188, 80, 16, 0, Math.PI, 0);
                g.lineTo(74, -2);
                g.ellipse(0, -2, 74, 15, 0, 0, Math.PI);
                g.closePath();
            };
            crown();
            g.fillStyle = lin(g, -80, 0, 80, 0, [[0, '#0b0b10'], [0.28, '#3d3d4a'], [0.5, '#1a1a22'], [1, '#07070b']]);
            g.fill();
            g.save();
            crown();
            g.clip();
            g.fillStyle = o.band || '#c1121f';
            g.fillRect(-90, -36, 180, 56);
            g.fillStyle = 'rgba(0,0,0,.3)';
            g.fillRect(-90, -36, 180, 4);
            g.restore();
            if (o.holly) holly(g, 52, -22, 0.9, -0.25);
            ell(g, 0, -188, 80, 16);
            g.fillStyle = '#25252e';
            g.fill();
            g.strokeStyle = 'rgba(255,255,255,.14)';
            g.lineWidth = 3;
            g.beginPath();
            g.ellipse(0, 0, 128, 23, 0, 0.15, Math.PI - 0.15);
            g.stroke();
        });
    };

    D.cowboy = (g, F, o) => {
        const h = head(F), c = o.c1 || '#a0672f';
        at(g, h.x, h.y - 2, 0, () => {
            g.beginPath();
            g.moveTo(-160, -34);
            g.quadraticCurveTo(-130, 20, 0, 22);
            g.quadraticCurveTo(130, 20, 160, -34);
            g.quadraticCurveTo(110, -2, 0, 0);
            g.quadraticCurveTo(-110, -2, -160, -34);
            g.closePath();
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -34, 0, 22, [[0, tone(c, 1.2)], [1, tone(c, 0.55)]]);
            g.fill();
            noShade(g);
            g.beginPath();
            g.moveTo(-72, -4);
            g.lineTo(-68, -98);
            g.quadraticCurveTo(-36, -132, 0, -108);
            g.quadraticCurveTo(36, -132, 68, -98);
            g.lineTo(72, -4);
            g.quadraticCurveTo(0, 8, -72, -4);
            g.closePath();
            g.fillStyle = lin(g, -72, 0, 72, 0, [[0, tone(c, 0.6)], [0.35, tone(c, 1.15)], [1, tone(c, 0.5)]]);
            g.fill();
            g.strokeStyle = tone(c, 0.45);
            g.lineWidth = 3;
            g.beginPath();
            g.moveTo(0, -108);
            g.quadraticCurveTo(-4, -96, 0, -80);
            g.stroke();
            g.beginPath();
            g.moveTo(-72, -8);
            g.quadraticCurveTo(0, 4, 72, -8);
            g.lineTo(71, -28);
            g.quadraticCurveTo(0, -16, -71, -28);
            g.closePath();
            g.fillStyle = tone(c, 0.35);
            g.fill();
            ell(g, 0, -15, 9, 7);
            g.fillStyle = lin(g, 0, -22, 0, -8, SILVER);
            g.fill();
        });
    };

    D.beanie = (g, F, o) => {
        const h = head(F), c1 = o.c1 || '#2f6fed', c2 = o.c2 || '#ffffff';
        at(g, h.x, h.y + 26, 0, () => {
            const w = 118;
            const dome = () => {
                g.beginPath();
                g.moveTo(-w, 0);
                g.bezierCurveTo(-w * 1.02, -175, w * 1.02, -175, w, 0);
                g.closePath();
            };
            dome();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = c1;
            g.fill();
            noShade(g);
            g.save();
            dome();
            g.clip();
            g.fillStyle = c2;
            for (const y of [-64, -100]) g.fillRect(-w - 10, y, 2 * w + 20, 14);
            g.strokeStyle = 'rgba(0,0,0,.12)';
            g.lineWidth = 3;
            for (let x = -w; x <= w; x += 12) {
                g.beginPath();
                g.moveTo(x, 0);
                g.quadraticCurveTo(x * 0.7, -90, x * 0.2, -140);
                g.stroke();
            }
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, 'rgba(0,0,0,.28)'], [0.4, 'rgba(255,255,255,.12)'], [1, 'rgba(0,0,0,.3)']]);
            g.fillRect(-w, -180, 2 * w, 190);
            g.restore();
            g.beginPath();
            g.moveTo(-w - 6, -6);
            g.quadraticCurveTo(0, -26, w + 6, -6);
            g.lineTo(w + 4, 30);
            g.quadraticCurveTo(0, 12, -w - 4, 30);
            g.closePath();
            g.fillStyle = tone(c1, 0.75);
            g.fill();
            g.save();
            g.clip();
            g.strokeStyle = 'rgba(0,0,0,.22)';
            g.lineWidth = 4;
            for (let x = -w; x <= w; x += 11) {
                g.beginPath();
                g.moveTo(x, -30);
                g.lineTo(x, 34);
                g.stroke();
            }
            g.restore();
            pom(g, 0, -132, 28, c2);
        });
    };

    D.santaHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 20, 0, () => {
            const sw = Math.sin(t * 2) * 6;
            g.beginPath();
            g.moveTo(-112, 0);
            g.bezierCurveTo(-104, -150, 40, -205, 150 + sw, -84);
            g.bezierCurveTo(70, -128, 60, -50, 114, 0);
            g.closePath();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = lin(g, -110, -150, 110, 0, [[0, '#ff4b4b'], [0.55, '#d61f26'], [1, '#8f0d12']]);
            g.fill();
            noShade(g);
            fluff(g, 156 + sw, -78, 26);
            for (let i = 0; i < 12; i++) fluff(g, -118 + i * 21.5, 8 + Math.sin(i * 1.7) * 2, 19);
        });
    };

    D.witch = (g, F, o) => {
        const h = head(F);
        at(g, h.x, h.y - 4, 0.04, () => {
            ell(g, 0, 0, 168, 30);
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -30, 0, 30, [[0, '#4a3266'], [1, '#160d22']]);
            g.fill();
            noShade(g);
            const cone = () => {
                g.beginPath();
                g.moveTo(-80, -4);
                g.quadraticCurveTo(-52, -118, 6, -186);
                g.quadraticCurveTo(44, -232, 96, -214);
                g.quadraticCurveTo(48, -198, 36, -150);
                g.quadraticCurveTo(46, -76, 80, -4);
                g.quadraticCurveTo(0, 12, -80, -4);
                g.closePath();
            };
            cone();
            g.fillStyle = lin(g, -80, 0, 80, 0, [[0, '#1d1229'], [0.4, '#4b3168'], [1, '#150c1f']]);
            g.fill();
            g.save();
            cone();
            g.clip();
            g.fillStyle = o.band || '#8e44ad';
            g.fillRect(-100, -40, 200, 56);
            g.restore();
            g.lineWidth = 5;
            g.strokeStyle = '#f4c542';
            rrect(g, -16, -34, 32, 26, 4);
            g.stroke();
        });
    };

    D.wizard = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y - 6, 0, () => {
            ell(g, 0, 0, 122, 22);
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = '#1b2f80';
            g.fill();
            noShade(g);
            const cone = () => {
                g.beginPath();
                g.moveTo(-82, -2);
                g.quadraticCurveTo(-30, -120, -4, -250);
                g.quadraticCurveTo(14, -262, 34, -244);
                g.quadraticCurveTo(14, -240, 10, -226);
                g.quadraticCurveTo(30, -110, 82, -2);
                g.quadraticCurveTo(0, 12, -82, -2);
                g.closePath();
            };
            cone();
            g.fillStyle = lin(g, -82, 0, 82, 0, [[0, '#13227a'], [0.4, '#3657d6'], [1, '#0f1a5e']]);
            g.fill();
            g.save();
            cone();
            g.clip();
            g.fillStyle = '#ffd84d';
            for (const [x, y, r] of [[-30, -40, 12], [24, -86, 10], [-8, -150, 9], [36, -24, 7], [-44, -100, 6], [6, -196, 6]]) {
                star(g, x, y, r, 5, 0.45, -Math.PI / 2);
                g.fill();
            }
            moon(g, 22, -128, 15);
            g.fill();
            g.restore();
            sparkle(g, 34, -244, 12, t, 1, '#ffe98a');
        });
    };

    D.gradCap = (g, F, o, t) => {
        const h = head(F), gold = o.c1 || '#f2c230';
        at(g, h.x, h.y + 6, 0, () => {
            g.beginPath();
            g.moveTo(-98, 0);
            g.bezierCurveTo(-98, -64, 98, -64, 98, 0);
            g.quadraticCurveTo(0, 18, -98, 0);
            g.closePath();
            g.fillStyle = '#16161d';
            g.fill();
            const board = () => {
                g.beginPath();
                g.moveTo(0, -108);
                g.lineTo(168, -60);
                g.lineTo(0, -14);
                g.lineTo(-168, -60);
                g.closePath();
            };
            g.beginPath();
            g.moveTo(-168, -60);
            g.lineTo(0, -14);
            g.lineTo(168, -60);
            g.lineTo(168, -51);
            g.lineTo(0, -4);
            g.lineTo(-168, -51);
            g.closePath();
            shade(g, F, 0.35, 10, 6);
            g.fillStyle = '#0c0c11';
            g.fill();
            noShade(g);
            board();
            g.fillStyle = '#1e1e27';
            g.fill();
            g.fillStyle = lin(g, -120, -100, 120, -20, [[0, 'rgba(255,255,255,.14)'], [0.5, 'rgba(255,255,255,0)'], [1, 'rgba(255,255,255,.06)']]);
            g.fill();
            g.strokeStyle = gold;
            g.lineWidth = 4;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(0, -61);
            g.lineTo(122, -50);
            g.stroke();
            at(g, 122, -50, Math.sin(t * 2.4) * 0.18, () => {
                g.beginPath();
                g.moveTo(0, 0);
                g.lineTo(0, 44);
                g.stroke();
                g.fillStyle = gold;
                rrect(g, -7, 40, 14, 10, 3);
                g.fill();
                g.lineWidth = 2.5;
                for (let i = -3; i <= 3; i++) {
                    g.beginPath();
                    g.moveTo(i * 2, 48);
                    g.lineTo(i * 3.2, 88);
                    g.stroke();
                }
            });
            circ(g, 0, -61, 8);
            g.fillStyle = gold;
            g.fill();
        });
    };

    D.chef = (g, F) => {
        const h = head(F);
        at(g, h.x, h.y + 12, 0, () => {
            shade(g, F, 0.22, 10, 4);
            for (const [x, y, r] of [[-72, -92, 46], [72, -92, 46], [-34, -128, 54], [34, -128, 54], [0, -100, 56]]) {
                circ(g, x, y, r);
                g.fillStyle = rad(g, x - r * 0.35, y - r * 0.4, r * 0.1, r * 1.1, [[0, '#ffffff'], [0.7, '#f1f2f5'], [1, '#d5d8df']]);
                g.fill();
            }
            noShade(g);
            g.beginPath();
            g.moveTo(-94, -52);
            g.quadraticCurveTo(0, -66, 94, -52);
            g.lineTo(96, 0);
            g.quadraticCurveTo(0, 14, -96, 0);
            g.closePath();
            g.fillStyle = lin(g, -96, 0, 96, 0, [[0, '#dcdfe6'], [0.4, '#ffffff'], [1, '#d3d6de']]);
            g.fill();
            g.strokeStyle = 'rgba(120,130,150,.25)';
            g.lineWidth = 2.5;
            for (let x = -80; x <= 80; x += 20) {
                g.beginPath();
                g.moveTo(x, -54);
                g.lineTo(x * 1.02, 4);
                g.stroke();
            }
        });
    };

    D.cap = (g, F, o) => {
        const h = head(F), c = o.c1 || '#e63946';
        at(g, h.x, h.y + 18, 0, () => {
            g.beginPath();
            g.moveTo(-114, 0);
            g.bezierCurveTo(-114, -150, 114, -150, 114, 0);
            g.closePath();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = lin(g, -114, 0, 114, 0, [[0, tone(c, 0.6)], [0.4, tone(c, 1.1)], [1, tone(c, 0.55)]]);
            g.fill();
            noShade(g);
            g.strokeStyle = 'rgba(0,0,0,.25)';
            g.lineWidth = 3;
            for (const x of [-56, 0, 56]) {
                g.beginPath();
                g.moveTo(0, -112);
                g.quadraticCurveTo(x * 0.9, -60, x, 0);
                g.stroke();
            }
            ell(g, 0, -112, 10, 6);
            g.fillStyle = tone(c, 0.7);
            g.fill();
            star(g, -28, -52, 16, 5, 0.45, -Math.PI / 2);
            g.fillStyle = 'rgba(255,255,255,.9)';
            g.fill();
            g.beginPath();
            g.moveTo(-122, -4);
            g.quadraticCurveTo(0, 14, 122, -4);
            g.quadraticCurveTo(132, 26, 64, 40);
            g.quadraticCurveTo(0, 50, -64, 40);
            g.quadraticCurveTo(-132, 26, -122, -4);
            g.closePath();
            g.fillStyle = lin(g, 0, -4, 0, 46, [[0, tone(c, 0.85)], [1, tone(c, 0.5)]]);
            g.fill();
            g.strokeStyle = 'rgba(255,255,255,.18)';
            g.lineWidth = 2;
            g.beginPath();
            g.moveTo(-110, 8);
            g.quadraticCurveTo(0, 26, 110, 8);
            g.stroke();
        });
    };

    D.pirateHat = (g, F) => {
        const h = head(F);
        at(g, h.x, h.y + 2, 0, () => {
            g.beginPath();
            g.moveTo(-168, -4);
            g.quadraticCurveTo(-118, -140, 0, -124);
            g.quadraticCurveTo(118, -140, 168, -4);
            g.quadraticCurveTo(84, -34, 0, 10);
            g.quadraticCurveTo(-84, -34, -168, -4);
            g.closePath();
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -130, 0, 10, [[0, '#3a2a20'], [1, '#120c08']]);
            g.fill();
            noShade(g);
            g.strokeStyle = '#d9a632';
            g.lineWidth = 6;
            g.beginPath();
            g.moveTo(-164, -8);
            g.quadraticCurveTo(-118, -134, 0, -118);
            g.quadraticCurveTo(118, -134, 164, -8);
            g.stroke();
            g.strokeStyle = '#f2efe6';
            g.lineWidth = 9;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(-26, -34);
            g.lineTo(26, -82);
            g.moveTo(26, -34);
            g.lineTo(-26, -82);
            g.stroke();
            g.fillStyle = '#f2efe6';
            circ(g, 0, -66, 21);
            g.fill();
            rrect(g, -11, -52, 22, 14, 4);
            g.fill();
            g.fillStyle = '#120c08';
            circ(g, -8, -68, 6);
            g.fill();
            circ(g, 8, -68, 6);
            g.fill();
        });
    };

    D.eyePatch = (g, F) => {
        const e = F.eyeR;
        g.strokeStyle = '#111';
        g.lineWidth = 6;
        g.beginPath();
        g.moveTo(e.x - 26, e.y - 16);
        g.lineTo(F.faceL.x + 10, -90);
        g.moveTo(e.x + 28, e.y - 4);
        g.lineTo(F.faceR.x + 4, -10);
        g.stroke();
        ell(g, e.x, e.y + 2, 34, 28, -0.1);
        shade(g, F, 0.4, 6, 2);
        g.fillStyle = lin(g, 0, e.y - 28, 0, e.y + 30, [[0, '#2b2b2b'], [1, '#050505']]);
        g.fill();
        noShade(g);
    };

    D.viking = (g, F) => {
        const h = head(F);
        at(g, h.x, h.y + 12, 0, () => {
            for (const s of [-1, 1]) {
                g.save();
                g.scale(s, 1);
                g.beginPath();
                g.moveTo(82, -36);
                g.bezierCurveTo(140, -46, 172, -104, 150, -176);
                g.bezierCurveTo(146, -126, 118, -96, 74, -80);
                g.closePath();
                g.fillStyle = lin(g, 80, -40, 150, -170, [[0, '#d8c9a0'], [0.5, '#fffaf0'], [1, '#c9b88c']]);
                g.fill();
                g.strokeStyle = 'rgba(120,100,60,.45)';
                g.lineWidth = 2;
                for (let k = 1; k < 5; k++) {
                    const y = -50 - k * 24;
                    g.beginPath();
                    g.moveTo(84 + k * 12, y + 10);
                    g.lineTo(104 + k * 10, y - 2);
                    g.stroke();
                }
                g.restore();
            }
            g.beginPath();
            g.moveTo(-106, 0);
            g.bezierCurveTo(-106, -150, 106, -150, 106, 0);
            g.closePath();
            shade(g, F, 0.35, 10, 4);
            g.fillStyle = lin(g, -106, 0, 106, 0, [[0, '#5b6370'], [0.35, '#e9edf2'], [0.6, '#9aa4b2'], [1, '#4d5562']]);
            g.fill();
            noShade(g);
            g.fillStyle = '#b07a3a';
            rrect(g, -10, -112, 20, 112, 6);
            g.fill();
            rrect(g, -110, -16, 220, 26, 8);
            g.fillStyle = lin(g, 0, -16, 0, 10, [[0, '#d39b52'], [1, '#7d531f']]);
            g.fill();
            g.fillStyle = '#f3d9a4';
            for (let x = -92; x <= 92; x += 23) {
                circ(g, x, -3, 4);
                g.fill();
            }
        });
    };

    D.salakot = (g, F) => {
        const h = head(F);
        at(g, h.x, h.y - 2, 0, () => {
            const hat = () => {
                g.beginPath();
                g.moveTo(-190, 12);
                g.quadraticCurveTo(-70, -64, 0, -98);
                g.quadraticCurveTo(70, -64, 190, 12);
                g.quadraticCurveTo(0, 44, -190, 12);
                g.closePath();
            };
            hat();
            shade(g, F, 0.35, 12, 6);
            g.fillStyle = lin(g, -190, 0, 190, 0, [[0, '#9a6b24'], [0.4, '#eccb83'], [0.7, '#c99a45'], [1, '#86591c']]);
            g.fill();
            noShade(g);
            g.save();
            hat();
            g.clip();
            g.strokeStyle = 'rgba(90,55,15,.35)';
            g.lineWidth = 2;
            for (let i = -12; i <= 12; i++) {
                g.beginPath();
                g.moveTo(0, -98);
                g.lineTo(i * 18, 44);
                g.stroke();
            }
            for (let k = 1; k < 7; k++) {
                g.beginPath();
                g.ellipse(0, -94 + k * 18, 30 * k, 6 + 3.6 * k, 0, 0, Math.PI);
                g.stroke();
            }
            g.restore();
            g.strokeStyle = '#6b4512';
            g.lineWidth = 6;
            g.beginPath();
            g.moveTo(-190, 12);
            g.quadraticCurveTo(0, 44, 190, 12);
            g.stroke();
            g.fillStyle = lin(g, -10, -128, 10, -96, GOLD);
            rrect(g, -7, -114, 14, 18, 3);
            g.fill();
            circ(g, 0, -120, 9);
            g.fill();
        });
    };

    D.sunHat = (g, F, o) => {
        const h = head(F), rib = o.c1 || '#ff6fa5';
        at(g, h.x, h.y + 4, -0.05, () => {
            g.beginPath();
            for (let i = 0; i <= 48; i++) {
                const a = (i / 48) * TAU, r = 1 + Math.sin(a * 7) * 0.03;
                const x = Math.cos(a) * 182 * r, y = -6 + Math.sin(a) * 44 * r;
                if (i) g.lineTo(x, y);
                else g.moveTo(x, y);
            }
            g.closePath();
            shade(g, F, 0.3, 12, 6);
            g.fillStyle = lin(g, 0, -50, 0, 40, [[0, '#f7e1a1'], [1, '#c99a45']]);
            g.fill();
            noShade(g);
            g.beginPath();
            g.moveTo(-82, -12);
            g.bezierCurveTo(-82, -124, 82, -124, 82, -12);
            g.quadraticCurveTo(0, 2, -82, -12);
            g.closePath();
            g.fillStyle = lin(g, -82, 0, 82, 0, [[0, '#c99a45'], [0.4, '#f6dc96'], [1, '#b8862f']]);
            g.fill();
            g.save();
            g.clip();
            g.fillStyle = rib;
            g.fillRect(-90, -40, 180, 28);
            g.restore();
            flower(g, 60, -26, 22, '#fff4f8', '#ffd166');
            flower(g, 84, -12, 15, rib, '#fff3b0');
        });
    };

    D.beret = (g, F, o) => {
        const h = head(F), c = o.c1 || '#c81d3a';
        at(g, h.x - 12, h.y - 6, -0.2, () => {
            ell(g, 0, -18, 138, 58);
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = rad(g, -30, -50, 10, 150, [[0, tone(c, 1.25)], [0.7, c], [1, tone(c, 0.6)]]);
            g.fill();
            noShade(g);
            g.strokeStyle = tone(c, 0.55);
            g.lineWidth = 7;
            g.beginPath();
            g.ellipse(0, -10, 108, 30, 0, 0.1, Math.PI - 0.1);
            g.stroke();
            g.fillStyle = tone(c, 0.7);
            rrect(g, 4, -86, 8, 14, 3);
            g.fill();
        });
    };

    D.flowerCrown = (g, F) => {
        const h = head(F), cols = ['#ff8fb1', '#fff3f8', '#ffd166', '#c77dff', '#ff5d8f', '#9bf6ff'];
        const pt = (k) => ({ x: h.x - Math.cos(k * Math.PI) * 114, y: h.y + 30 - Math.sin(k * Math.PI) * 44 });
        for (let i = 0; i <= 12; i++) {
            const p = pt(i / 12 + 0.04);
            ell(g, p.x, p.y, 17, 7, i * 0.9);
            g.fillStyle = i % 2 ? '#5fae4e' : '#3f8f3a';
            g.fill();
        }
        shade(g, F, 0.25, 5, 2);
        for (let i = 0; i <= 10; i++) {
            const p = pt(i / 10);
            flower(g, p.x, p.y, i % 3 === 1 ? 25 : 19, cols[i % cols.length], '#ffcf33', 5 + (i % 2));
        }
        noShade(g);
    };

    D.halo = (g, F, o, t) => {
        const h = head(F), y = h.y - 74 + Math.sin(t * 2) * 6;
        g.save();
        g.shadowColor = 'rgba(255,214,90,.9)';
        g.shadowBlur = 22 * F.s;
        g.lineWidth = 13;
        g.strokeStyle = lin(g, h.x - 96, 0, h.x + 96, 0, GOLD);
        g.beginPath();
        g.ellipse(h.x, y, 96, 22, 0, 0, TAU);
        g.stroke();
        g.restore();
        g.lineWidth = 3;
        g.strokeStyle = 'rgba(255,255,255,.8)';
        g.beginPath();
        g.ellipse(h.x, y - 3, 92, 19, 0, Math.PI * 1.1, Math.PI * 1.9);
        g.stroke();
    };

    D.devilHorns = (g, F) => {
        const h = head(F);
        for (const s of [-1, 1]) {
            at(g, h.x + s * 56, h.y + 20, 0, () => {
                g.scale(s, 1);
                g.beginPath();
                g.moveTo(-22, 0);
                g.bezierCurveTo(-26, -42, -4, -82, 26, -98);
                g.bezierCurveTo(10, -70, 20, -30, 24, 0);
                g.quadraticCurveTo(0, 8, -22, 0);
                g.closePath();
                shade(g, F, 0.3, 6, 2);
                g.fillStyle = lin(g, -20, 0, 20, -96, [[0, '#7a0000'], [0.5, '#e01b1b'], [1, '#ff6b5b']]);
                g.fill();
                noShade(g);
                g.strokeStyle = 'rgba(255,255,255,.35)';
                g.lineWidth = 3;
                g.beginPath();
                g.moveTo(-12, -8);
                g.quadraticCurveTo(-12, -50, 14, -84);
                g.stroke();
            });
        }
    };

    D.propeller = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 22, 0, () => {
            const w = 112;
            const dome = () => {
                g.beginPath();
                g.moveTo(-w, 0);
                g.bezierCurveTo(-w, -150, w, -150, w, 0);
                g.closePath();
            };
            dome();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = '#e63946';
            g.fill();
            noShade(g);
            g.save();
            dome();
            g.clip();
            const cols = ['#e63946', '#ffd166', '#118ab2', '#06d6a0'];
            for (let i = 0; i < 7; i++) {
                g.beginPath();
                g.moveTo(0, -112);
                g.lineTo(-w - 40 + i * 44, 10);
                g.lineTo(-w - 40 + (i + 1) * 44, 10);
                g.closePath();
                g.fillStyle = cols[i % 4];
                g.fill();
            }
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, 'rgba(0,0,0,.28)'], [0.4, 'rgba(255,255,255,.15)'], [1, 'rgba(0,0,0,.3)']]);
            g.fillRect(-w, -120, 2 * w, 130);
            g.restore();
            rrect(g, -w - 4, -8, 2 * w + 8, 16, 8);
            g.fillStyle = '#ffd166';
            g.fill();
            g.fillStyle = '#555';
            rrect(g, -3, -140, 6, 30, 2);
            g.fill();
            const a = t * 14;
            for (const b of [0, Math.PI]) {
                const c = Math.cos(a + b);
                ell(g, c * 40, -142, Math.abs(c) * 40 + 2, 7);
                g.fillStyle = b ? '#118ab2' : '#e63946';
                g.fill();
            }
            circ(g, 0, -142, 7);
            g.fillStyle = '#ffd166';
            g.fill();
        });
    };

    D.hardHat = (g, F) => {
        const h = head(F);
        at(g, h.x, h.y + 20, 0, () => {
            g.beginPath();
            g.moveTo(-110, 0);
            g.bezierCurveTo(-110, -152, 110, -152, 110, 0);
            g.closePath();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = lin(g, -110, 0, 110, 0, [[0, '#d99a00'], [0.4, '#ffe55c'], [1, '#c98800']]);
            g.fill();
            noShade(g);
            g.beginPath();
            g.moveTo(-16, 0);
            g.bezierCurveTo(-18, -80, -12, -112, 0, -114);
            g.bezierCurveTo(12, -112, 18, -80, 16, 0);
            g.closePath();
            g.fillStyle = 'rgba(255,255,255,.28)';
            g.fill();
            rrect(g, -130, -8, 260, 20, 10);
            g.fillStyle = lin(g, 0, -8, 0, 12, [[0, '#ffd23a'], [1, '#c48a00']]);
            g.fill();
        });
    };

    D.headphones = (g, F, o) => {
        const h = head(F), c = o.c1 || '#e5484d';
        const L = { x: F.faceL.x - 6, y: F.faceL.y + 14 }, R = { x: F.faceR.x + 6, y: F.faceR.y + 14 };
        g.lineCap = 'round';
        g.strokeStyle = '#2a2d34';
        g.lineWidth = 18;
        g.beginPath();
        g.moveTo(L.x, L.y - 20);
        g.bezierCurveTo(L.x - 10, h.y - 110, R.x + 10, h.y - 110, R.x, R.y - 20);
        g.stroke();
        g.strokeStyle = '#4a4f5a';
        g.lineWidth = 6;
        g.stroke();
        for (const p of [L, R]) {
            rrect(g, p.x - 24, p.y - 42, 48, 84, 22);
            shade(g, F, 0.35, 8, 3);
            g.fillStyle = lin(g, p.x - 24, 0, p.x + 24, 0, [[0, tone(c, 0.6)], [0.4, tone(c, 1.15)], [1, tone(c, 0.55)]]);
            g.fill();
            noShade(g);
            rrect(g, p.x - 12, p.y - 30, 24, 60, 12);
            g.fillStyle = 'rgba(0,0,0,.2)';
            g.fill();
        }
    };

    D.bow = (g, F, o) => {
        const h = head(F), c = o.c1 || '#ff5fa2';
        at(g, h.x + 64, h.y - 6, 0.32, () => {
            for (const s of [-1, 1]) {
                g.save();
                g.scale(s, 1);
                g.beginPath();
                g.moveTo(0, 0);
                g.bezierCurveTo(30, -56, 100, -46, 86, 0);
                g.bezierCurveTo(100, 46, 30, 56, 0, 0);
                g.closePath();
                shade(g, F, 0.3, 8, 3);
                g.fillStyle = lin(g, 0, -50, 0, 50, [[0, tone(c, 1.2)], [1, tone(c, 0.65)]]);
                g.fill();
                noShade(g);
                g.clip();
                g.fillStyle = 'rgba(255,255,255,.75)';
                for (let i = 0; i < 6; i++) {
                    circ(g, 24 + (i % 3) * 22, -22 + Math.floor(i / 3) * 36 + (i % 2) * 6, 5);
                    g.fill();
                }
                g.restore();
            }
            rrect(g, -16, -18, 32, 36, 10);
            g.fillStyle = tone(c, 0.8);
            g.fill();
        });
    };

    D.astronaut = (g, F) => {
        const cx = (F.faceL.x + F.faceR.x) / 2, cy = 30, R = 210;
        circ(g, cx, cy, R);
        g.fillStyle = rad(g, cx, cy, R * 0.5, R, [[0, 'rgba(190,225,255,.05)'], [1, 'rgba(160,205,255,.32)']]);
        g.fill();
        g.lineWidth = 20;
        g.strokeStyle = lin(g, cx - R, 0, cx + R, 0, [[0, '#9aa3b2'], [0.4, '#ffffff'], [1, '#8a93a2']]);
        g.stroke();
        g.lineCap = 'round';
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = 11;
        g.beginPath();
        g.arc(cx, cy, R * 0.84, -2.55, -1.95);
        g.stroke();
        g.lineWidth = 6;
        g.beginPath();
        g.arc(cx, cy, R * 0.84, -1.8, -1.62);
        g.stroke();
        rrect(g, cx - 180, cy + R - 14, 360, 70, 26);
        g.fillStyle = lin(g, 0, cy + R - 14, 0, cy + R + 56, [[0, '#f4f6fa'], [1, '#aab3c2']]);
        g.fill();
        circ(g, cx + 96, cy + R + 20, 16);
        g.fillStyle = '#1d4ed8';
        g.fill();
        star(g, cx + 96, cy + R + 20, 9, 5, 0.45, -Math.PI / 2);
        g.fillStyle = '#fff';
        g.fill();
    };

    D.elfHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 18, 0, () => {
            const sw = Math.sin(t * 2.4) * 10;
            g.beginPath();
            g.moveTo(-110, 0);
            g.bezierCurveTo(-90, -120, 10, -150, 130 + sw, -190);
            g.bezierCurveTo(40, -110, 80, -50, 110, 0);
            g.closePath();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = lin(g, -110, 0, 110, -150, [[0, '#0f7a3a'], [0.5, '#1fae55'], [1, '#0b5e2c']]);
            g.fill();
            noShade(g);
            g.beginPath();
            g.moveTo(-118, -10);
            g.quadraticCurveTo(0, -30, 118, -10);
            g.lineTo(118, 22);
            g.quadraticCurveTo(0, 6, -118, 22);
            g.closePath();
            g.fillStyle = '#fff';
            g.fill();
            g.save();
            g.clip();
            g.fillStyle = '#e63946';
            for (let x = -150; x < 130; x += 24) {
                g.beginPath();
                g.moveTo(x, 30);
                g.lineTo(x + 12, 30);
                g.lineTo(x + 32, -34);
                g.lineTo(x + 20, -34);
                g.closePath();
                g.fill();
            }
            g.restore();
            circ(g, 132 + sw, -190, 13);
            g.fillStyle = rad(g, 128 + sw, -194, 1, 14, GOLD);
            g.fill();
            g.strokeStyle = '#8a5d0c';
            g.lineWidth = 2;
            g.beginPath();
            g.moveTo(126 + sw, -186);
            g.lineTo(138 + sw, -186);
            g.stroke();
        });
    };

    D.elfEars = (g, F) => {
        const skin = F.skin || SKIN;
        for (const [p, s] of [[F.faceL, -1], [F.faceR, 1]]) {
            g.save();
            g.translate(p.x + s * 2, p.y + 18);
            g.scale(s, 1);
            g.beginPath();
            g.moveTo(-6, -26);
            g.quadraticCurveTo(30, -50, 66, -86);
            g.quadraticCurveTo(46, -30, 20, 26);
            g.quadraticCurveTo(4, 36, -6, 20);
            g.closePath();
            g.fillStyle = lin(g, 0, -40, 40, 20, [[0, tone(skin, 1.08)], [1, tone(skin, 0.85)]]);
            g.fill();
            g.strokeStyle = tone(skin, 0.7);
            g.lineWidth = 2;
            g.stroke();
            g.beginPath();
            g.moveTo(6, -14);
            g.quadraticCurveTo(30, -36, 50, -62);
            g.strokeStyle = tone(skin, 0.75);
            g.lineWidth = 3;
            g.stroke();
            g.restore();
        }
    };

    D.antlers = (g, F) => {
        const h = head(F);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        for (const s of [-1, 1]) {
            g.save();
            g.translate(h.x + s * 54, h.y + 14);
            g.scale(s, 1);
            shade(g, F, 0.3, 6, 2);
            g.strokeStyle = '#7a4a22';
            g.lineWidth = 14;
            g.beginPath();
            g.moveTo(0, 0);
            g.quadraticCurveTo(10, -60, 46, -120);
            g.stroke();
            g.lineWidth = 10;
            g.beginPath();
            g.moveTo(16, -60);
            g.quadraticCurveTo(46, -66, 66, -90);
            g.moveTo(32, -96);
            g.quadraticCurveTo(20, -120, 22, -146);
            g.moveTo(40, -110);
            g.quadraticCurveTo(70, -118, 84, -140);
            g.stroke();
            noShade(g);
            g.strokeStyle = 'rgba(255,255,255,.18)';
            g.lineWidth = 4;
            g.beginPath();
            g.moveTo(-2, -6);
            g.quadraticCurveTo(8, -60, 42, -118);
            g.stroke();
            g.restore();
        }
    };

    // ---- Christmas and other occasions ----

    /** The year New Year looks show: the coming one from November, else this one. */
    function partyYear() {
        const d = new Date();
        return String(d.getFullYear() + (d.getMonth() >= 10 ? 1 : 0));
    }
    /** Adds a digit's lines to the path, in a box w wide and h tall from (x, y), its top left. */
    function digitPath(g, d, x, y, w, h) {
        const X = (u) => x + u * w, Y = (v) => y + v * h;
        const M = (u, v) => g.moveTo(X(u), Y(v)), L = (u, v) => g.lineTo(X(u), Y(v));
        const C = (a, b, c, e, u, v) => g.bezierCurveTo(X(a), Y(b), X(c), Y(e), X(u), Y(v));
        const O = (u, v, ru, rv) => {
            M(u + ru, v);
            g.ellipse(X(u), Y(v), ru * w, rv * h, 0, 0, TAU);
        };
        if (d === '0') O(0.5, 0.5, 0.5, 0.5);
        else if (d === '1') {
            M(0.16, 0.24);
            L(0.6, 0);
            L(0.6, 1);
        } else if (d === '2') {
            M(0.04, 0.26);
            C(0.08, -0.08, 0.98, -0.08, 0.94, 0.3);
            C(0.9, 0.56, 0.2, 0.74, 0.02, 1);
            L(1, 1);
        } else if (d === '3') {
            M(0.06, 0.12);
            C(0.3, -0.06, 0.95, -0.04, 0.9, 0.24);
            C(0.88, 0.42, 0.62, 0.47, 0.4, 0.47);
            C(1.04, 0.47, 1.02, 0.84, 0.82, 0.93);
            C(0.6, 1.04, 0.2, 1.02, 0.02, 0.86);
        } else if (d === '4') {
            M(0.74, 1);
            L(0.74, 0);
            L(0, 0.68);
            L(1, 0.68);
        } else if (d === '5') {
            M(0.92, 0);
            L(0.16, 0);
            L(0.08, 0.46);
            C(0.5, 0.3, 1.02, 0.42, 0.96, 0.72);
            C(0.9, 1.04, 0.24, 1.06, 0.02, 0.86);
        } else if (d === '6') {
            M(0.86, 0.06);
            C(0.5, -0.06, 0.04, 0.12, 0.04, 0.64);
            O(0.5, 0.68, 0.46, 0.32);
        } else if (d === '7') {
            M(0, 0);
            L(1, 0);
            L(0.36, 1);
        } else if (d === '8') {
            O(0.5, 0.25, 0.38, 0.25);
            O(0.5, 0.73, 0.46, 0.27);
        } else if (d === '9') {
            O(0.5, 0.32, 0.46, 0.32);
            M(0.96, 0.32);
            C(0.96, 0.9, 0.6, 1.04, 0.14, 0.94);
        }
    }
    /** Writes digits centred on (x, y), h tall, in gold (a dark edge, the gold, a shine) or in ink. */
    function digits(g, F, text, x, y, h, ink) {
        const w = h * 0.56, gap = h * 0.24, lw = h * (ink ? 0.17 : 0.2), total = text.length * w + (text.length - 1) * gap;
        const path = () => {
            g.beginPath();
            for (let i = 0; i < text.length; i++) digitPath(g, text[i], x - total / 2 + i * (w + gap), y - h / 2, w, h);
        };
        g.lineCap = 'round';
        g.lineJoin = 'round';
        path();
        if (ink) {
            g.strokeStyle = ink;
            g.lineWidth = lw;
            g.stroke();
            return;
        }
        shade(g, F, 0.4, 6, 3);
        g.strokeStyle = '#5a3d06';
        g.lineWidth = lw + h * 0.1;
        g.stroke();
        noShade(g);
        g.strokeStyle = lin(g, 0, y - h / 2, 0, y + h / 2, GOLD);
        g.lineWidth = lw;
        g.stroke();
        g.save();
        g.translate(-lw * 0.1, -lw * 0.16);
        path();
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = lw * 0.22;
        g.stroke();
        g.restore();
    }
    /** Glitter: n fine dots over a box (clip it to the shape first), the same dots every frame. */
    function speckle(g, x, y, w, h, n, seed, cols, r) {
        for (let c = 0; c < cols.length; c++) {
            g.beginPath();
            for (let i = c; i < n; i += cols.length) {
                const px = x + hash(seed + i * 3) * w, py = y + hash(seed + i * 3 + 1) * h, rr = r * (0.5 + hash(seed + i * 3 + 2));
                g.moveTo(px + rr, py);
                g.arc(px, py, rr, 0, TAU);
            }
            g.fillStyle = cols[c];
            g.fill();
        }
    }
    /** A spiky holly leaf along +x from (0, 0), len long. */
    function hollyLeaf(g, len, wid) {
        const prof = (u) => Math.sin(Math.PI * u) * wid, n = 4;
        g.beginPath();
        g.moveTo(0, 0);
        for (let i = 1; i <= n; i++) {
            const um = (i - 0.5) / n;
            g.quadraticCurveTo(um * len, -prof(um) * 0.55, (i / n) * len, i < n ? -prof(i / n) * 1.2 : 0);
        }
        for (let i = n; i >= 1; i--) {
            const um = (i - 0.5) / n;
            g.quadraticCurveTo(um * len, prof(um) * 0.55, ((i - 1) / n) * len, i > 1 ? prof((i - 1) / n) * 1.2 : 0);
        }
        g.closePath();
    }
    /** A sprig of holly at (x, y): two spiky leaves and three red berries. */
    function holly(g, x, y, s, rot) {
        g.save();
        g.translate(x, y);
        g.rotate(rot || 0);
        g.scale(s, s);
        for (const a of [-2.55, -0.6]) {
            g.save();
            g.rotate(a);
            hollyLeaf(g, 48, 13);
            g.fillStyle = lin(g, 0, -15, 0, 15, [[0, '#37a84f'], [0.5, '#1b7a32'], [1, '#0d4d1f']]);
            g.fill();
            g.strokeStyle = 'rgba(220,255,220,.4)';
            g.lineWidth = 2;
            g.beginPath();
            g.moveTo(4, 0);
            g.lineTo(42, 0);
            g.stroke();
            g.restore();
        }
        for (const [bx, by] of [[-6, -2], [6, -5], [0, 7]]) {
            circ(g, bx, by, 7.5);
            g.fillStyle = rad(g, bx - 2.5, by - 3, 0.5, 8.5, [[0, '#ff9b9b'], [0.35, '#e01e2a'], [1, '#7d0a10']]);
            g.fill();
        }
        g.restore();
    }
    /** A six-armed snowflake, stroked with the current stroke style. */
    function snowflake(g, x, y, r, rot) {
        g.beginPath();
        for (let i = 0; i < 6; i++) {
            const a = (rot || 0) + (i * Math.PI) / 3, ca = Math.cos(a), sa = Math.sin(a);
            g.moveTo(x, y);
            g.lineTo(x + ca * r, y + sa * r);
            const bx = x + ca * r * 0.56, by = y + sa * r * 0.56;
            for (const s of [-1, 1]) {
                g.moveTo(bx, by);
                g.lineTo(bx + Math.cos(a + s * 0.85) * r * 0.36, by + Math.sin(a + s * 0.85) * r * 0.36);
            }
        }
        g.stroke();
    }
    function jingleBell(g, x, y, r) {
        circ(g, x, y, r);
        g.fillStyle = rad(g, x - r * 0.35, y - r * 0.4, r * 0.1, r * 1.15, GOLD);
        g.fill();
        g.strokeStyle = '#7c540a';
        g.lineWidth = Math.max(1, r * 0.13);
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(x - r * 0.72, y + r * 0.08);
        g.lineTo(x + r * 0.72, y + r * 0.08);
        g.moveTo(x, y + r * 0.42);
        g.lineTo(x, y + r * 0.86);
        g.stroke();
        circ(g, x, y + r * 0.42, r * 0.18);
        g.fillStyle = '#5a3d06';
        g.fill();
    }
    /** A point on a headband over the top of the head (u: 0 at its left end, 1 at its right). */
    function bandAt(F, u) {
        const h = head(F), v = 1 - u;
        const A = { x: F.faceL.x + 8, y: F.faceL.y - 34 }, E = { x: F.faceR.x - 8, y: F.faceR.y - 34 };
        const B = { x: A.x - 8, y: h.y - 62 }, C = { x: E.x + 8, y: h.y - 62 };
        return {
            x: v * v * v * A.x + 3 * v * v * u * B.x + 3 * v * u * u * C.x + u * u * u * E.x,
            y: v * v * v * A.y + 3 * v * v * u * B.y + 3 * v * u * u * C.y + u * u * u * E.y,
        };
    }
    /** A headband (an Alice band) over the top of the head. */
    function headband(g, F, col, w) {
        const path = (dy) => {
            g.beginPath();
            for (let i = 0; i <= 24; i++) {
                const p = bandAt(F, i / 24);
                if (i) g.lineTo(p.x, p.y + dy);
                else g.moveTo(p.x, p.y + dy);
            }
        };
        g.lineCap = 'round';
        g.lineJoin = 'round';
        path(0);
        shade(g, F, 0.3, 6, 2);
        g.strokeStyle = tone(col, 0.55);
        g.lineWidth = w + 4;
        g.stroke();
        noShade(g);
        g.strokeStyle = col;
        g.lineWidth = w;
        g.stroke();
        path(-w * 0.2);
        g.strokeStyle = 'rgba(255,255,255,.35)';
        g.lineWidth = w * 0.22;
        g.stroke();
    }
    /**
     * A part on a spring (st keeps it): its lean in radians, kicked when the head moves sideways
     * and pulled back to rest. hang: it hangs, so it rests straight down however the head tilts.
     */
    function wobble(st, F, key, hang, stiff) {
        const dt = clamp(F.dt || 1 / 30, 0.005, 0.1), v = F.vel, cr = Math.cos(F.rot), sr = Math.sin(F.rot);
        const lvx = v ? (v.cx * cr + v.cy * sr) / F.s : 0, rest = hang ? -F.rot : -F.rot * 0.25;
        const w = st[key] || (st[key] = { a: rest, v: 0, hx: lvx });
        w.v += clamp(lvx - w.hx, -500, 500) * (hang ? 0.012 : -0.009);
        w.hx = lvx;
        const n = Math.ceil(dt * 120), h = dt / n;
        for (let i = 0; i < n; i++) {
            w.v += (-stiff * (w.a - rest) - 3.4 * w.v) * h;
            w.a += w.v * h;
        }
        w.a = clamp(w.a, rest - 0.9, rest + 0.9);
        return w.a;
    }
    /** A coiled spring's path from (x0, y0) to (x1, y1). */
    function coil(g, x0, y0, x1, y1, turns, r) {
        const dx = x1 - x0, dy = y1 - y0, len = Math.hypot(dx, dy) || 1, nx = -dy / len, ny = dx / len, n = turns * 10;
        g.beginPath();
        for (let i = 0; i <= n; i++) {
            const u = i / n, o = Math.sin(u * turns * TAU) * r * Math.min(1, u * 8, (1 - u) * 8);
            if (i) g.lineTo(x0 + dx * u + nx * o, y0 + dy * u + ny * o);
            else g.moveTo(x0, y0);
        }
    }
    /** A little Christmas tree standing on (0, 0), s times its own size. */
    function miniTree(g, s) {
        g.save();
        g.scale(s, s);
        g.fillStyle = '#7a4a22';
        g.fillRect(-5, -10, 10, 12);
        for (const [y, w, top] of [[-6, 28, -34], [-22, 22, -48], [-36, 16, -62]]) {
            g.beginPath();
            g.moveTo(-w, y);
            g.lineTo(0, top);
            g.lineTo(w, y);
            g.quadraticCurveTo(0, y + 6, -w, y);
            g.closePath();
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, '#0b5d2a'], [0.45, '#2fb35a'], [1, '#0a4f24']]);
            g.fill();
        }
        for (const [x, y, c] of [[-11, -12, '#e63946'], [10, -24, '#ffd60a'], [-5, -38, '#4cc9f0'], [12, -10, '#ff8fd8']]) {
            circ(g, x, y, 4);
            g.fillStyle = c;
            g.fill();
        }
        star(g, 0, -64, 10, 5, 0.45, -Math.PI / 2);
        g.fillStyle = rad(g, 0, -64, 1, 10, GOLD);
        g.fill();
        g.restore();
    }

    D.treeHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 22, 0, () => {
            // [its bottom, half its width, its top], the bottom tier first so each higher one sits over it
            const tiers = [[0, 122, -112], [-56, 96, -146], [-104, 68, -178]];
            const bulbs = ['#ff3b3b', '#ffd60a', '#4cc9f0', '#ff8fd8', '#80ed99'];
            tiers.forEach(([y, w, top], ti) => {
                const tier = () => {
                    g.beginPath();
                    g.moveTo(-w, y);
                    g.quadraticCurveTo(-w * 0.42, (y + top) / 2 + 8, 0, top);
                    g.quadraticCurveTo(w * 0.42, (y + top) / 2 + 8, w, y);
                    const n = Math.max(3, Math.round(w / 22));
                    for (let i = n - 1; i >= 0; i--) {
                        const x0 = -w + (2 * w * (i + 1)) / n, x1 = -w + (2 * w * i) / n;
                        g.quadraticCurveTo((x0 + x1) / 2, y + 15, x1, y);
                    }
                    g.closePath();
                };
                tier();
                shade(g, F, 0.32, 10, 4);
                g.fillStyle = lin(g, -w, 0, w, 0, [[0, '#0a4f24'], [0.32, '#22a34a'], [0.62, '#178a3c'], [1, '#08401d']]);
                g.fill();
                noShade(g);
                g.save();
                tier();
                g.clip();
                // a gold garland draped across, with lights on it
                const P0 = { x: -w * 0.95, y: lerp(y, top, 0.42) }, P1 = { x: w * 0.95, y: lerp(y, top, 0.1) }, Cq = { x: 0, y: y + 4 };
                g.beginPath();
                g.moveTo(P0.x, P0.y);
                g.quadraticCurveTo(Cq.x, Cq.y, P1.x, P1.y);
                g.strokeStyle = '#c88d16';
                g.lineWidth = 8;
                g.stroke();
                g.setLineDash([3, 5]);
                g.strokeStyle = '#fff1a8';
                g.lineWidth = 6;
                g.stroke();
                g.setLineDash([]);
                g.restore();
                for (let i = 0; i < 4; i++) {
                    const s = 0.14 + i * 0.24, q = 1 - s;
                    const bx = q * q * P0.x + 2 * q * s * Cq.x + s * s * P1.x, by = q * q * P0.y + 2 * q * s * Cq.y + s * s * P1.y;
                    const c = bulbs[(i + ti * 2) % bulbs.length], on = (Math.floor(t * 2.5) + i + ti) % 3 !== 0;
                    if (on) {
                        g.save();
                        g.globalCompositeOperation = 'lighter';
                        circ(g, bx, by + 2, 17);
                        g.fillStyle = rad(g, bx, by + 2, 1, 17, [[0, c], [1, 'rgba(0,0,0,0)']]);
                        g.fill();
                        g.restore();
                    }
                    circ(g, bx, by + 2, 6.5);
                    g.fillStyle = on ? c : tone(c, 0.5);
                    g.fill();
                    circ(g, bx - 2, by, 2);
                    g.fillStyle = 'rgba(255,255,255,.75)';
                    g.fill();
                }
                // baubles
                for (const [u, v, c] of [[[-0.6, 0.2, '#e63946'], [0.06, 0.5, '#f1c40f'], [0.58, 0.18, '#3a86ff']], [[-0.48, 0.22, '#f1f3f5'], [0.46, 0.32, '#e63946']], [[-0.02, 0.4, '#ff8fd8']]][ti]) {
                    const bx = u * w, by = lerp(y, top, v), r = 11 - ti;
                    g.fillStyle = '#c9ccd3';
                    g.fillRect(bx - 3, by - r - 4, 6, 5);
                    circ(g, bx, by, r);
                    g.fillStyle = rad(g, bx - r * 0.35, by - r * 0.4, r * 0.1, r * 1.1, [[0, '#fff'], [0.3, c], [1, tone(c, 0.45)]]);
                    g.fill();
                }
            });
            // a white fur brim, and a gold star on top
            for (let i = 0; i < 12; i++) fluff(g, -122 + i * 22.2, 8 + Math.sin(i * 1.7) * 2, 18);
            g.save();
            g.shadowColor = 'rgba(255,214,90,.95)';
            g.shadowBlur = 18 * F.s;
            star(g, 0, -184, 26, 5, 0.46, -Math.PI / 2);
            g.fillStyle = rad(g, -4, -190, 2, 28, GOLD);
            g.fill();
            g.restore();
            g.strokeStyle = '#8f6512';
            g.lineWidth = 2.5;
            g.lineJoin = 'round';
            g.stroke();
            sparkle(g, 20, -204, 13, t, 0.5);
        });
    };

    D.reindeerBand = (g, F, o, t) => {
        headband(g, F, '#8a4f24', 12);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        for (const [u, s] of [[0.27, -1], [0.73, 1]]) {
            const p = bandAt(F, u);
            g.save();
            g.translate(p.x, p.y + 4);
            g.scale(s, 1);
            g.rotate(0.22);
            const path = () => {
                g.beginPath();
                g.moveTo(0, 0);
                g.quadraticCurveTo(4, -52, 24, -98);
                g.moveTo(6, -40);
                g.quadraticCurveTo(32, -46, 46, -72);
                g.moveTo(16, -74);
                g.quadraticCurveTo(0, -92, -2, -116);
            };
            path();
            shade(g, F, 0.3, 6, 2);
            g.strokeStyle = '#9b6232';
            g.lineWidth = 25;
            g.stroke();
            noShade(g);
            g.strokeStyle = '#c99263';
            g.lineWidth = 18;
            g.stroke();
            g.translate(-3, -3);
            path();
            g.strokeStyle = 'rgba(255,240,220,.4)';
            g.lineWidth = 5;
            g.stroke();
            g.restore();
        }
        // soft ears out to the sides, a bell at each antler's foot
        for (const [u, s] of [[0.13, -1], [0.87, 1]]) {
            const p = bandAt(F, u);
            g.save();
            g.translate(p.x, p.y);
            g.scale(s, 1);
            g.rotate(-0.6);
            ell(g, 24, 0, 30, 13);
            shade(g, F, 0.25, 5, 2);
            g.fillStyle = '#8a4f24';
            g.fill();
            noShade(g);
            ell(g, 26, 0, 20, 6.5);
            g.fillStyle = '#f2a8b8';
            g.fill();
            g.restore();
        }
        for (const u of [0.27, 0.73]) {
            const p = bandAt(F, u);
            jingleBell(g, p.x, p.y + 12, 11);
        }
        holly(g, bandAt(F, 0.5).x, bandAt(F, 0.5).y + 2, 0.85, 0);
    };

    D.xmasBeanie = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 26, 0, () => {
            const w = 118;
            const dome = () => {
                g.beginPath();
                g.moveTo(-w, 0);
                g.bezierCurveTo(-w * 1.02, -175, w * 1.02, -175, w, 0);
                g.closePath();
            };
            dome();
            shade(g, F, 0.3, 10, 4);
            g.fillStyle = '#c1121f';
            g.fill();
            noShade(g);
            g.save();
            dome();
            g.clip();
            g.fillStyle = '#f8f9fa';
            g.fillRect(-w - 10, -96, 2 * w + 20, 44);
            g.strokeStyle = '#c1121f';
            g.lineWidth = 3.4;
            g.lineCap = 'round';
            for (let i = -4; i <= 4; i++) snowflake(g, i * 30, -74, 13, 0);
            g.strokeStyle = '#1b7a32';
            g.lineWidth = 6;
            g.lineJoin = 'miter';
            for (const y0 of [-108, -40]) {
                g.beginPath();
                for (let i = 0, x = -w - 10; x <= w + 10; i++, x += 13) g.lineTo(x, y0 + (i % 2 ? -6 : 6));
                g.stroke();
            }
            g.strokeStyle = 'rgba(0,0,0,.1)';
            g.lineWidth = 3;
            for (let x = -w; x <= w; x += 12) {
                g.beginPath();
                g.moveTo(x, 0);
                g.quadraticCurveTo(x * 0.7, -90, x * 0.2, -140);
                g.stroke();
            }
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, 'rgba(0,0,0,.28)'], [0.4, 'rgba(255,255,255,.12)'], [1, 'rgba(0,0,0,.3)']]);
            g.fillRect(-w, -180, 2 * w, 190);
            g.restore();
            g.beginPath();
            g.moveTo(-w - 6, -6);
            g.quadraticCurveTo(0, -26, w + 6, -6);
            g.lineTo(w + 4, 30);
            g.quadraticCurveTo(0, 12, -w - 4, 30);
            g.closePath();
            g.fillStyle = '#eef0f3';
            g.fill();
            g.save();
            g.clip();
            g.strokeStyle = 'rgba(0,0,0,.13)';
            g.lineWidth = 4;
            for (let x = -w; x <= w; x += 11) {
                g.beginPath();
                g.moveTo(x, -30);
                g.lineTo(x, 34);
                g.stroke();
            }
            g.restore();
            fluff(g, 0, -134, 32);
        });
    };

    D.hollyCrown = (g, F, o, t) => {
        const h = head(F);
        const pt = (k) => ({ x: h.x - Math.cos(k * Math.PI) * 116, y: h.y + 26 - Math.sin(k * Math.PI) * 46 });
        g.lineCap = 'round';
        for (const [col, len, seed] of [['#123f22', 17, 1], ['#2b7a3f', 13, 9]]) {
            g.strokeStyle = col;
            g.lineWidth = 3;
            g.beginPath();
            for (let i = 0; i <= 44; i++) {
                const p = pt(i / 44);
                for (let j = 0; j < 3; j++) {
                    const a = hash(seed + i * 5 + j) * TAU;
                    g.moveTo(p.x, p.y);
                    g.lineTo(p.x + Math.cos(a) * len, p.y + Math.sin(a) * len * 0.7);
                }
            }
            g.stroke();
        }
        shade(g, F, 0.25, 5, 2);
        for (let i = 0; i <= 8; i++) {
            const k = i / 8, p = pt(k);
            holly(g, p.x, p.y, 0.95, (k - 0.5) * 1.3 + (i % 2 ? 0.35 : -0.35));
        }
        noShade(g);
        for (const k of [0.3, 0.7]) {
            const p = pt(k);
            jingleBell(g, p.x, p.y + 10, 11);
        }
        sparkle(g, h.x + 40, h.y - 30, 12, t, 1.2);
    };

    D.giftBow = (g, F, o, t) => {
        const h = head(F), c = o.c1 || '#d90429', edge = '#f7cf4f';
        at(g, h.x - 6, h.y - 34, -0.1, () => {
            const satin = (y0, y1) => lin(g, 0, y0, 0, y1, [[0, tone(c, 1.3)], [0.5, c], [1, tone(c, 0.55)]]);
            // two tails
            for (const s of [-1, 1]) {
                g.beginPath();
                g.moveTo(s * 6, 6);
                g.quadraticCurveTo(s * 34, 30, s * 62, 52);
                g.lineTo(s * 70, 40);
                g.lineTo(s * 84, 60);
                g.quadraticCurveTo(s * 50, 24, s * 18, -2);
                g.closePath();
                g.fillStyle = satin(0, 60);
                g.fill();
                g.strokeStyle = edge;
                g.lineWidth = 2.5;
                g.stroke();
            }
            // four loops, the back two first
            for (const [s, len, hgt, rot] of [[-1, 72, 46, 0.7], [1, 72, 46, -0.7], [-1, 104, 60, 0.12], [1, 104, 60, -0.12]]) {
                g.save();
                g.rotate(rot);
                g.beginPath();
                g.moveTo(0, 0);
                g.bezierCurveTo(s * len * 0.3, -hgt, s * len * 1.1, -hgt * 0.9, s * len, -hgt * 0.1);
                g.bezierCurveTo(s * len * 1.05, hgt * 0.5, s * len * 0.4, hgt * 0.45, 0, 0);
                g.closePath();
                shade(g, F, 0.3, 8, 3);
                g.fillStyle = satin(-hgt, hgt * 0.5);
                g.fill();
                noShade(g);
                g.strokeStyle = edge;
                g.lineWidth = 3;
                g.stroke();
                ell(g, s * len * 0.42, -hgt * 0.05, len * 0.22, hgt * 0.26, s * 0.2);
                g.fillStyle = 'rgba(60,0,10,.28)';
                g.fill();
                g.beginPath();
                g.moveTo(s * len * 0.2, -hgt * 0.5);
                g.quadraticCurveTo(s * len * 0.6, -hgt * 0.92, s * len * 0.92, -hgt * 0.45);
                g.strokeStyle = 'rgba(255,255,255,.5)';
                g.lineWidth = 5;
                g.lineCap = 'round';
                g.stroke();
                g.restore();
            }
            rrect(g, -19, -21, 38, 42, 13);
            g.fillStyle = satin(-21, 21);
            g.fill();
            g.strokeStyle = edge;
            g.lineWidth = 3;
            g.stroke();
            sparkle(g, 70, -52, 12, t, 0.3);
        });
    };

    D.carrotNose = (g, F) => {
        const n = F.nose;
        at(g, n.x, n.y - 4, -0.12, () => {
            g.beginPath();
            g.moveTo(0, -15);
            g.quadraticCurveTo(62, -8, 106, 0);
            g.quadraticCurveTo(62, 9, 0, 15);
            g.quadraticCurveTo(-12, 0, 0, -15);
            g.closePath();
            shade(g, F, 0.35, 8, 4);
            g.fillStyle = lin(g, 0, -15, 0, 15, [[0, '#ffb066'], [0.45, '#f76707'], [1, '#b8400a']]);
            g.fill();
            noShade(g);
            g.strokeStyle = 'rgba(120,40,0,.5)';
            g.lineWidth = 2.5;
            g.lineCap = 'round';
            g.beginPath();
            for (const [x, hh] of [[22, 10], [44, 8], [66, 6], [86, 4]]) {
                g.moveTo(x, -hh);
                g.quadraticCurveTo(x + 4, 0, x - 1, hh * 0.4);
            }
            g.stroke();
        });
    };

    D.mistletoe = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y - 150, Math.sin(t * 1.6) * 0.08, () => {
            g.scale(1.4, 1.4);
            g.strokeStyle = '#c1121f';
            g.lineWidth = 5;
            g.beginPath();
            g.moveTo(0, -12);
            g.lineTo(0, -2000);
            g.stroke();
            shade(g, F, 0.25, 6, 3);
            for (const [a, d, rx] of [[0.25, 30, 30], [-0.25, 30, 30], [0.85, 26, 27], [-0.85, 26, 27], [1.35, 20, 22], [-1.35, 20, 22]]) {
                const ang = Math.PI / 2 + a, x = Math.cos(ang) * d, y = Math.sin(ang) * d;
                ell(g, x, y, rx, 11, ang);
                g.fillStyle = lin(g, x - 10, y - 10, x + 10, y + 10, [[0, '#9cc26a'], [1, '#4f7a2c']]);
                g.fill();
            }
            noShade(g);
            for (const [x, y] of [[-8, 10], [7, 12], [0, 2], [-2, 20], [12, 3], [-13, 2]]) {
                circ(g, x, y, 6.5);
                g.fillStyle = rad(g, x - 2, y - 2, 0.5, 7, [[0, '#ffffff'], [0.6, '#eef2e2'], [1, '#b9c4a4']]);
                g.fill();
            }
            for (const s of [-1, 1]) {
                g.beginPath();
                g.moveTo(0, -14);
                g.bezierCurveTo(s * 14, -34, s * 34, -26, s * 26, -12);
                g.bezierCurveTo(s * 20, -4, s * 8, -8, 0, -14);
                g.closePath();
                g.fillStyle = '#d61f26';
                g.fill();
                g.beginPath();
                g.moveTo(s * 2, -12);
                g.quadraticCurveTo(s * 10, 2, s * 14, 14);
                g.strokeStyle = '#d61f26';
                g.lineWidth = 5;
                g.lineCap = 'round';
                g.stroke();
            }
            circ(g, 0, -14, 6);
            g.fillStyle = '#a4161a';
            g.fill();
        });
    };

    D.boppers = (g, F, o, t, st) => {
        const hearts = o.kind === 'heart';
        headband(g, F, hearts ? '#e5383b' : '#1b7a32', 11);
        const lean = wobble(st, F, 'bop', false, 46);
        for (const [u, s] of [[0.3, -1], [0.7, 1]]) {
            const b = bandAt(F, u), a = s * 0.3 + lean + Math.sin(t * 3 + s) * 0.04, L = 92;
            const tx = b.x + Math.sin(a) * L, ty = b.y - Math.cos(a) * L;
            g.lineCap = 'round';
            coil(g, b.x, b.y, tx, ty, 7, 6);
            g.strokeStyle = '#4a4f5a';
            g.lineWidth = 6;
            g.stroke();
            g.strokeStyle = '#d5dae2';
            g.lineWidth = 3;
            g.stroke();
            at(g, tx, ty, a, () => {
                if (hearts) {
                    shade(g, F, 0.3, 6, 3);
                    heart(g, 0, -22, 66);
                    g.fillStyle = rad(g, -10, -34, 2, 44, [[0, '#ff8fa3'], [0.45, '#e5383b'], [1, '#8d0b1f']]);
                    g.fill();
                    noShade(g);
                    g.save();
                    heart(g, 0, -22, 66);
                    g.clip();
                    speckle(g, -30, -52, 60, 56, 30, s * 7 + 3, ['rgba(255,255,255,.75)', 'rgba(255,214,90,.8)'], 1.6);
                    g.restore();
                    ell(g, -12, -36, 7, 4.5, -0.6);
                    g.fillStyle = 'rgba(255,255,255,.7)';
                    g.fill();
                } else {
                    shade(g, F, 0.3, 6, 3);
                    miniTree(g, 1.45);
                    noShade(g);
                }
            });
        }
    };

    D.yearGlasses = (g, F, o, t) => {
        const c = mid(F.eyeL, F.eyeR);
        temples(g, F, '#b07f12', 6);
        lensAt(g, F, () => {
            circ(g, 0, 0, 40);
            g.fillStyle = 'rgba(40,20,70,.4)';
            g.fill();
            shade(g, F, 0.35, 6, 3);
            g.strokeStyle = '#5a3d06';
            g.lineWidth = 15;
            g.stroke();
            noShade(g);
            g.strokeStyle = lin(g, 0, -44, 0, 44, GOLD);
            g.lineWidth = 10;
            g.stroke();
            ell(g, -12, -14, 12, 6, -0.6);
            g.fillStyle = 'rgba(255,255,255,.3)';
            g.fill();
        });
        bridge(g, F, '#d9a21f', 8, 40);
        // the year standing on the frame
        at(g, c.x, c.y - 86, 0, () => {
            g.strokeStyle = '#b07f12';
            g.lineWidth = 5;
            g.beginPath();
            for (const s of [-1, 1]) {
                g.moveTo(s * 40, 20);
                g.lineTo(s * 44, 46);
            }
            g.stroke();
            digits(g, F, partyYear(), 0, 0, 50);
            sparkle(g, -86, -22, 13, t, 0);
            sparkle(g, 88, 12, 11, t, 2.2);
        });
        for (const s of [-1, 1]) {
            const e = s < 0 ? F.eyeL : F.eyeR, x = e.x + s * 36, y = e.y - 36;
            star(g, x, y, 15, 5, 0.45, -Math.PI / 2);
            g.fillStyle = rad(g, x - 3, y - 4, 1, 16, GOLD);
            g.fill();
            g.strokeStyle = '#8f6512';
            g.lineWidth = 2;
            g.stroke();
        }
    };

    D.nyHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x + 8, h.y - 4, 0.12, () => {
            ell(g, 0, 0, 118, 23);
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -23, 0, 23, [[0, '#3a3a46'], [1, '#0e0e14']]);
            g.fill();
            noShade(g);
            const crown = () => {
                g.beginPath();
                g.moveTo(-68, -2);
                g.lineTo(-74, -150);
                g.ellipse(0, -150, 74, 14, 0, Math.PI, 0);
                g.lineTo(68, -2);
                g.ellipse(0, -2, 68, 13, 0, 0, Math.PI);
                g.closePath();
            };
            crown();
            g.fillStyle = lin(g, -74, 0, 74, 0, [[0, '#0b0b10'], [0.3, '#3d3d4a'], [0.5, '#1a1a22'], [1, '#07070b']]);
            g.fill();
            g.save();
            crown();
            g.clip();
            speckle(g, -76, -166, 152, 170, 90, 17, ['rgba(255,255,255,.55)', 'rgba(255,214,90,.6)'], 1.4);
            g.fillStyle = lin(g, 0, -62, 0, -10, GOLD);
            g.fillRect(-90, -62, 180, 50);
            speckle(g, -90, -62, 180, 50, 50, 41, ['rgba(255,255,255,.8)', 'rgba(143,101,18,.6)'], 1.3);
            g.restore();
            digits(g, F, partyYear(), 0, -37, 30, '#16161d');
            ell(g, 0, -150, 74, 14);
            g.fillStyle = '#25252e';
            g.fill();
            // a gold tinsel edge on the brim
            g.strokeStyle = '#e0b02c';
            g.lineWidth = 5;
            g.setLineDash([2, 4]);
            g.beginPath();
            g.ellipse(0, 0, 116, 21, 0, 0.1, Math.PI - 0.1);
            g.stroke();
            g.setLineDash([]);
            // a spray of stars on wires out of the top
            g.lineCap = 'round';
            for (const [a, len, r, ph] of [[0.15, 52, 12, 0], [0.55, 66, 15, 1.3], [0.95, 58, 13, 2.6], [1.35, 46, 11, 3.9]]) {
                const bob = Math.sin(t * 2.4 + ph) * 0.05, x = 56 + Math.sin(a + bob) * len, y = -128 - Math.cos(a + bob) * len;
                g.strokeStyle = '#d9a21f';
                g.lineWidth = 2.5;
                g.beginPath();
                g.moveTo(56, -128);
                g.quadraticCurveTo(56 + Math.sin(a) * len * 0.3, -128 - len * 0.6, x, y);
                g.stroke();
                star(g, x, y, r, 5, 0.45, -Math.PI / 2 + bob * 4);
                g.fillStyle = rad(g, x - 3, y - 3, 1, r, GOLD);
                g.fill();
            }
            sparkle(g, -50, -120, 12, t, 0.7);
        });
    };

    D.nyTiara = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 14, 0, () => {
            const pt = (k) => ({ x: -98 + 196 * k, y: 10 - 36 * Math.sin(Math.PI * k) });
            g.lineCap = 'round';
            g.lineJoin = 'round';
            const arc = () => {
                g.beginPath();
                for (let i = 0; i <= 24; i++) {
                    const p = pt(i / 24);
                    if (i) g.lineTo(p.x, p.y);
                    else g.moveTo(p.x, p.y);
                }
            };
            arc();
            shade(g, F, 0.35, 6, 3);
            g.strokeStyle = '#5a3d06';
            g.lineWidth = 15;
            g.stroke();
            noShade(g);
            g.strokeStyle = lin(g, 0, -30, 0, 14, GOLD);
            g.lineWidth = 10;
            g.stroke();
            // little gold points along it, stars at the sides
            for (const k of [0.12, 0.24, 0.76, 0.88]) {
                const p = pt(k), r = k < 0.2 || k > 0.8 ? 9 : 13;
                star(g, p.x, p.y - r - 2, r, 5, 0.45, -Math.PI / 2);
                g.fillStyle = rad(g, p.x - 2, p.y - r - 4, 1, r, GOLD);
                g.fill();
            }
            // the year in the middle, between two stars
            const top = pt(0.5);
            g.strokeStyle = '#b07f12';
            g.lineWidth = 4;
            g.beginPath();
            for (const x of [-30, 30]) {
                g.moveTo(x, top.y);
                g.lineTo(x, top.y - 20);
            }
            g.stroke();
            digits(g, F, partyYear(), 0, top.y - 44, 46);
            for (const s of [-1, 1]) {
                const x = s * 84, y = top.y - 58;
                g.save();
                g.shadowColor = 'rgba(255,214,90,.9)';
                g.shadowBlur = 12 * F.s;
                star(g, x, y, 17, 5, 0.45, -Math.PI / 2 + s * 0.2);
                g.fillStyle = rad(g, x - 3, y - 4, 1, 18, GOLD);
                g.fill();
                g.restore();
            }
            sparkle(g, -50, top.y - 86, 12, t, 0.4);
            sparkle(g, 60, top.y - 80, 10, t, 2.9);
        });
    };

    D.partyHorn = (g, F, o, t, st) => {
        const want = clamp((F.open - 0.12) / 0.45, 0, 1), dt = clamp(F.dt || 1 / 30, 0.005, 0.1);
        st.horn = st.horn === undefined ? want : st.horn + (want - st.horn) * (1 - Math.pow(0.002, dt));
        const k = st.horn, m = mid(F.mouthL, F.mouthR), total = 230, straight = 16 + k * (total - 36);
        at(g, m.x + 4, m.y + 6, 0.3 - 0.12 * k, () => {
            g.beginPath();
            let x = 30, y = 0, a = 0;
            g.moveTo(x, y);
            for (let d = 0; d < total; d += 4) {
                if (d > straight) a -= (4 / Math.max(5, 28 * (1 - ((d - straight) / (total - straight)) * 0.86)));
                x += Math.cos(a) * 4;
                y += Math.sin(a) * 4;
                g.lineTo(x, y);
            }
            g.lineCap = 'round';
            g.lineJoin = 'round';
            shade(g, F, 0.3, 6, 3);
            g.strokeStyle = '#7a0a3a';
            g.lineWidth = 25;
            g.stroke();
            noShade(g);
            g.strokeStyle = '#ff4d8d';
            g.lineWidth = 20;
            g.stroke();
            g.setLineDash([9, 11]);
            g.strokeStyle = '#ffd60a';
            g.stroke();
            g.setLineDash([]);
            g.strokeStyle = 'rgba(255,255,255,.4)';
            g.lineWidth = 4;
            g.save();
            g.translate(0, -5);
            g.stroke();
            g.restore();
            if (k > 0.7) {
                g.lineWidth = 3;
                for (let i = 0; i < 5; i++) {
                    const fa = a + (i - 2) * 0.32;
                    g.strokeStyle = ['#ffd60a', '#4cc9f0', '#ff4d8d', '#80ed99', '#c77dff'][i];
                    g.beginPath();
                    g.moveTo(x, y);
                    g.lineTo(x + Math.cos(fa) * 26 * (k - 0.7) / 0.3, y + Math.sin(fa) * 26 * (k - 0.7) / 0.3);
                    g.stroke();
                }
            }
            rrect(g, -6, -10, 42, 20, 7);
            g.fillStyle = lin(g, 0, -10, 0, 10, [[0, '#9be7ff'], [0.5, '#3a86ff'], [1, '#1d4ed8']]);
            g.fill();
        });
    };

    D.lanterns = (g, F, o, t, st) => {
        headband(g, F, '#c1121f', 12);
        const top = bandAt(F, 0.5);
        circ(g, top.x, top.y, 15);
        g.fillStyle = rad(g, top.x - 4, top.y - 5, 1, 16, GOLD);
        g.fill();
        g.fillStyle = '#8d0b1f';
        g.fillRect(top.x - 4.5, top.y - 4.5, 9, 9);
        for (const [u, s, key] of [[0, -1, 'lanL'], [1, 1, 'lanR']]) {
            const p = bandAt(F, u), a = wobble(st, F, key, true, 24);
            at(g, p.x + s * 26, p.y - 6, a, () => {
                const cy = 54;
                g.strokeStyle = '#d9a21f';
                g.lineWidth = 3;
                g.beginPath();
                g.moveTo(0, 0);
                g.lineTo(0, cy - 30);
                g.stroke();
                g.save();
                g.globalCompositeOperation = 'lighter';
                circ(g, 0, cy, 58);
                g.fillStyle = rad(g, 0, cy, 8, 58, [[0, 'rgba(255,120,60,.32)'], [1, 'rgba(255,60,0,0)']]);
                g.fill();
                g.restore();
                ell(g, 0, cy, 32, 28);
                shade(g, F, 0.3, 6, 3);
                g.fillStyle = rad(g, -6, cy - 6, 4, 36, [[0, '#ffb3a1'], [0.35, '#ef233c'], [1, '#8d0b1f']]);
                g.fill();
                noShade(g);
                g.strokeStyle = 'rgba(255,214,90,.55)';
                g.lineWidth = 2;
                for (const rx of [11, 22]) {
                    ell(g, 0, cy, rx, 28);
                    g.stroke();
                }
                g.fillStyle = lin(g, -16, 0, 16, 0, GOLD);
                rrect(g, -16, cy - 33, 32, 9, 3);
                g.fill();
                rrect(g, -16, cy + 24, 32, 9, 3);
                g.fill();
                g.strokeStyle = '#d61f26';
                g.lineWidth = 3;
                g.lineCap = 'round';
                g.beginPath();
                for (let i = -2; i <= 2; i++) {
                    g.moveTo(i * 2.5, cy + 34);
                    g.lineTo(i * 4 + Math.sin(t * 2 + i) * 1.5, cy + 66);
                }
                g.stroke();
                circ(g, 0, cy + 37, 4.5);
                g.fillStyle = '#f7cf4f';
                g.fill();
            });
        }
    };

    D.cakeHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 8, 0, () => {
            const w = 94, ry = 20, top = -86;
            ell(g, 0, 6, w + 24, ry + 8);
            shade(g, F, 0.35, 10, 5);
            g.fillStyle = lin(g, 0, -20, 0, 34, SILVER);
            g.fill();
            noShade(g);
            const body = () => {
                g.beginPath();
                g.moveTo(-w, top);
                g.lineTo(-w, 0);
                g.ellipse(0, 0, w, ry, 0, Math.PI, 0, true);
                g.lineTo(w, top);
                g.ellipse(0, top, w, ry, 0, 0, Math.PI, true);
                g.closePath();
            };
            body();
            g.fillStyle = lin(g, -w, 0, w, 0, [[0, '#d97a9b'], [0.35, '#ffb3cc'], [0.7, '#f78fb3'], [1, '#c8628a']]);
            g.fill();
            g.save();
            body();
            g.clip();
            // a cream layer through the middle, sprinkles on the sides
            g.beginPath();
            g.ellipse(0, top / 2, w + 2, ry, 0, 0, Math.PI);
            g.strokeStyle = '#fff4e6';
            g.lineWidth = 9;
            g.stroke();
            const cols = ['#ffd60a', '#4cc9f0', '#80ed99', '#ffffff', '#c77dff'];
            for (let i = 0; i < 34; i++) {
                const x = -w + hash(i + 70) * 2 * w, y = top + 24 + hash(i + 71) * 70;
                g.save();
                g.translate(x, y);
                g.rotate(hash(i + 72) * TAU);
                g.fillStyle = cols[i % cols.length];
                g.fillRect(-4, -1.5, 8, 3);
                g.restore();
            }
            g.restore();
            // white icing on top, dripping down the front
            g.beginPath();
            g.moveTo(-w - 3, top);
            g.ellipse(0, top, w + 3, ry + 2, 0, Math.PI, 0, false);
            for (let i = 0; i <= 12; i++) {
                const a = (i / 12) * Math.PI, x = Math.cos(a) * (w + 3), y = top + Math.sin(a) * (ry + 2), d = 10 + hash(i + 90) * 22;
                g.lineTo(x, y + (i % 2 ? d : 4));
            }
            g.closePath();
            g.fillStyle = '#fffaf2';
            g.fill();
            ell(g, 0, top, w, ry);
            g.fillStyle = lin(g, 0, top - ry, 0, top + ry, [[0, '#ffffff'], [1, '#ffe8f0']]);
            g.fill();
            // three candles
            for (const [x, c] of [[-40, '#4cc9f0'], [0, '#ff4d8d'], [40, '#ffd60a']]) {
                const y = top + (x ? 2 : -4), hgt = 48;
                g.fillStyle = c;
                rrect(g, x - 5.5, y - hgt, 11, hgt, 3);
                g.fill();
                g.save();
                rrect(g, x - 5.5, y - hgt, 11, hgt, 3);
                g.clip();
                g.strokeStyle = 'rgba(255,255,255,.75)';
                g.lineWidth = 3;
                g.beginPath();
                for (let k = 0; k < 6; k++) {
                    g.moveTo(x - 7, y - k * 10);
                    g.lineTo(x + 7, y - k * 10 - 8);
                }
                g.stroke();
                g.restore();
                const fl = 1 + Math.sin(t * 13 + x) * 0.08 + Math.sin(t * 7.3 + x * 2) * 0.06, fy = y - hgt - 4;
                g.save();
                g.globalCompositeOperation = 'lighter';
                circ(g, x, fy - 10, 26);
                g.fillStyle = rad(g, x, fy - 10, 1, 26, [[0, 'rgba(255,200,80,.55)'], [1, 'rgba(255,140,0,0)']]);
                g.fill();
                g.restore();
                g.beginPath();
                g.moveTo(x, fy - 26 * fl);
                g.quadraticCurveTo(x + 10, fy - 8, x, fy);
                g.quadraticCurveTo(x - 10, fy - 8, x, fy - 26 * fl);
                g.closePath();
                g.fillStyle = rad(g, x, fy - 6, 1, 18, [[0, '#ffffff'], [0.35, '#ffe066'], [1, '#ff7b00']]);
                g.fill();
            }
        });
    };

    D.easterBonnet = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 6, -0.05, () => {
            const straw = (x0, y0, x1, y1) => lin(g, x0, y0, x1, y1, [[0, '#f6dc97'], [0.5, '#e3b961'], [1, '#b78a3c']]);
            const weave = () => {
                g.strokeStyle = 'rgba(120,80,20,.25)';
                g.lineWidth = 2;
                g.beginPath();
                for (let i = -14; i <= 14; i++) {
                    g.moveTo(i * 14 - 60, -150);
                    g.lineTo(i * 14 + 60, 40);
                    g.moveTo(i * 14 + 60, -150);
                    g.lineTo(i * 14 - 60, 40);
                }
                g.stroke();
            };
            ell(g, 0, 0, 168, 34);
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = straw(0, -34, 0, 34);
            g.fill();
            noShade(g);
            g.save();
            ell(g, 0, 0, 168, 34);
            g.clip();
            weave();
            g.restore();
            const crown = () => {
                g.beginPath();
                g.moveTo(-82, -4);
                g.bezierCurveTo(-86, -118, 86, -118, 82, -4);
                g.quadraticCurveTo(0, 12, -82, -4);
                g.closePath();
            };
            crown();
            g.fillStyle = straw(-82, 0, 82, 0);
            g.fill();
            g.save();
            crown();
            g.clip();
            weave();
            g.fillStyle = '#b197fc';
            g.beginPath();
            g.moveTo(-90, -34);
            g.quadraticCurveTo(0, -16, 90, -34);
            g.lineTo(90, 0);
            g.quadraticCurveTo(0, 14, -90, 0);
            g.closePath();
            g.fill();
            g.restore();
            // a bow at the side of the ribbon
            for (const s of [-1, 1]) {
                g.beginPath();
                g.moveTo(66, -16);
                g.bezierCurveTo(66 + s * 20, -44, 66 + s * 46, -30, 66 + s * 36, -10);
                g.bezierCurveTo(66 + s * 30, 2, 66 + s * 12, -4, 66, -16);
                g.closePath();
                g.fillStyle = '#9775fa';
                g.fill();
            }
            g.strokeStyle = '#9775fa';
            g.lineWidth = 7;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(66, -14);
            g.quadraticCurveTo(80, 14, 96, 40);
            g.moveTo(66, -14);
            g.quadraticCurveTo(64, 18, 70, 46);
            g.stroke();
            // flowers along the ribbon, eggs on the brim
            for (const [x, y, r, c] of [[-70, -22, 17, '#ffc9de'], [-40, -26, 13, '#fff3bf'], [-12, -22, 16, '#c5f6fa'], [18, -25, 12, '#ffd8a8'], [42, -22, 15, '#ffc9de']]) {
                flower(g, x, y, r, c, '#ffd43b', 5);
            }
            for (const [x, y, rot, c, c2] of [[-128, -6, -0.3, '#a5d8ff', '#ffffff'], [-104, 8, 0.2, '#ffc9de', '#fff3bf'], [-148, 10, 0.5, '#d3f9d8', '#b197fc']]) {
                g.save();
                g.translate(x, y);
                g.rotate(rot);
                ell(g, 0, 0, 13, 17);
                shade(g, F, 0.25, 4, 2);
                g.fillStyle = c;
                g.fill();
                noShade(g);
                g.save();
                ell(g, 0, 0, 13, 17);
                g.clip();
                g.strokeStyle = c2;
                g.lineWidth = 3.5;
                g.beginPath();
                for (let i = 0, x2 = -14; x2 <= 14; i++, x2 += 5) g.lineTo(x2, (i % 2 ? -4 : 2));
                g.stroke();
                g.restore();
                g.restore();
            }
        });
    };

    D.pumpkinHat = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y + 18, 0, () => {
            const cy = -72, ry = 80;
            g.strokeStyle = '#2f6b2a';
            g.lineWidth = 4;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(6, cy - ry + 4);
            g.bezierCurveTo(40, cy - ry - 30, 70, cy - ry + 10, 52, cy - ry + 22);
            g.bezierCurveTo(40, cy - ry + 30, 34, cy - ry + 6, 50, cy - ry + 4);
            g.stroke();
            shade(g, F, 0.35, 12, 5);
            for (const [x, rx] of [[-72, 52], [72, 52], [-38, 58], [38, 58], [0, 58]]) {
                ell(g, x, cy, rx, ry);
                g.fillStyle = rad(g, x - rx * 0.3, cy - ry * 0.35, 4, rx * 1.5, [[0, '#ffb45c'], [0.5, '#f57c00'], [1, '#a84300']]);
                g.fill();
                if (!x) noShade(g);
                g.strokeStyle = 'rgba(110,40,0,.35)';
                g.lineWidth = 2.5;
                g.stroke();
            }
            noShade(g);
            g.fillStyle = lin(g, -8, 0, 8, 0, [[0, '#3f5f1f'], [0.5, '#6f8f3a'], [1, '#2f4a15']]);
            g.beginPath();
            g.moveTo(-9, cy - ry + 6);
            g.quadraticCurveTo(-12, cy - ry - 26, 6, cy - ry - 34);
            g.lineTo(14, cy - ry - 26);
            g.quadraticCurveTo(4, cy - ry - 16, 9, cy - ry + 6);
            g.closePath();
            g.fill();
            // a carved face, lit from inside
            const glow = 0.75 + 0.25 * Math.sin(t * 9) * Math.sin(t * 5.3 + 1);
            const lit = rad(g, 0, cy + 10, 4, 70, [[0, 'rgba(255,250,200,' + glow + ')'], [0.5, 'rgba(255,200,40,' + glow + ')'], [1, 'rgba(230,110,0,' + glow + ')']]);
            const carve = () => {
                g.beginPath();
                for (const s of [-1, 1]) {
                    g.moveTo(s * 20, cy - 2);
                    g.lineTo(s * 54, cy - 2);
                    g.lineTo(s * 36, cy - 30);
                    g.closePath();
                }
                g.moveTo(0, cy + 2);
                g.lineTo(9, cy + 16);
                g.lineTo(-9, cy + 16);
                g.closePath();
                g.moveTo(-62, cy + 26);
                g.quadraticCurveTo(0, cy + 44, 62, cy + 26);
                g.quadraticCurveTo(54, cy + 60, 0, cy + 64);
                g.quadraticCurveTo(-54, cy + 60, -62, cy + 26);
                g.closePath();
            };
            carve();
            g.fillStyle = '#3a1500';
            g.fill();
            g.save();
            g.clip();
            g.translate(0, 4);
            carve();
            g.fillStyle = lit;
            g.fill();
            g.restore();
            g.fillStyle = '#f57c00';
            for (const x of [-30, 0, 30]) {
                g.beginPath();
                g.moveTo(x - 9, cy + 34 + Math.abs(x) * 0.12);
                g.lineTo(x, cy + 50);
                g.lineTo(x + 9, cy + 34 + Math.abs(x) * 0.12);
                g.closePath();
                g.fill();
            }
        });
    };

    D.leprechaun = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x, h.y - 4, -0.08, () => {
            ell(g, 0, 0, 142, 27);
            shade(g, F, 0.35, 12, 5);
            g.fillStyle = lin(g, 0, -27, 0, 27, [[0, '#3fae5a'], [1, '#14532d']]);
            g.fill();
            noShade(g);
            const crown = () => {
                g.beginPath();
                g.moveTo(-70, -2);
                g.lineTo(-84, -134);
                g.ellipse(0, -134, 84, 16, 0, Math.PI, 0);
                g.lineTo(70, -2);
                g.ellipse(0, -2, 70, 14, 0, 0, Math.PI);
                g.closePath();
            };
            crown();
            g.fillStyle = lin(g, -84, 0, 84, 0, [[0, '#14532d'], [0.3, '#2f9e44'], [0.55, '#1f7a36'], [1, '#0f3d20']]);
            g.fill();
            g.save();
            crown();
            g.clip();
            g.fillStyle = '#121212';
            g.fillRect(-100, -44, 200, 40);
            g.restore();
            ell(g, 0, -134, 84, 16);
            g.fillStyle = '#2b8a3e';
            g.fill();
            rrect(g, -22, -46, 44, 40, 5);
            g.lineWidth = 7;
            g.strokeStyle = lin(g, 0, -46, 0, -6, GOLD);
            g.stroke();
            // a shamrock tucked in the band
            at(g, 58, -40, 0.3, () => {
                g.strokeStyle = '#1b5e20';
                g.lineWidth = 4;
                g.lineCap = 'round';
                g.beginPath();
                g.moveTo(0, 6);
                g.quadraticCurveTo(6, 22, 2, 34);
                g.stroke();
                for (let i = 0; i < 3; i++) {
                    g.save();
                    g.rotate(-Math.PI / 2 + ((i - 1) * TAU) / 3 + Math.PI / 2);
                    heart(g, 0, -14, 30);
                    g.fillStyle = lin(g, 0, -30, 0, 0, [[0, '#69db7c'], [1, '#2b8a3e']]);
                    g.fill();
                    g.restore();
                }
            });
            sparkle(g, -48, -96, 12, t, 1.6, '#fff3b0');
        });
    };

    D.feathers = (g, F, o, t) => {
        const h = head(F), cols = [['#ff006e', '#ffb3d1'], ['#ffbe0b', '#fff3b0'], ['#fb5607', '#ffd0a8'], ['#3a86ff', '#bcd7ff'], ['#8338ec', '#dcc6ff'], ['#06d6a0', '#b7f5e2']];
        at(g, h.x, h.y + 8, 0, () => {
            const n = 9, order = [];
            for (let i = 0; i < n; i++) order.push(i);
            order.sort((a, b) => Math.abs(b - (n - 1) / 2) - Math.abs(a - (n - 1) / 2));
            for (const i of order) {
                const u = i / (n - 1) - 0.5, a = u * 1.9 + Math.sin(t * 2 + i) * 0.03, L = 200 - Math.abs(u) * 110, [c1, c2] = cols[i % cols.length], w = 20;
                at(g, u * 80, 0, a, () => {
                    g.beginPath();
                    g.moveTo(0, 0);
                    g.bezierCurveTo(-w, -L * 0.3, -w * 0.9, -L * 0.82, 0, -L);
                    g.bezierCurveTo(w * 0.9, -L * 0.82, w, -L * 0.3, 0, 0);
                    g.closePath();
                    shade(g, F, 0.25, 5, 2);
                    g.fillStyle = lin(g, 0, 0, 0, -L, [[0, c1], [1, c2]]);
                    g.fill();
                    noShade(g);
                    g.strokeStyle = 'rgba(255,255,255,.35)';
                    g.lineWidth = 1.5;
                    g.beginPath();
                    for (let k = 1; k < 9; k++) {
                        const y = -L * k * 0.1, sp = w * 0.8 * Math.sin(Math.PI * k * 0.1);
                        g.moveTo(0, y);
                        g.lineTo(-sp, y + 10);
                        g.moveTo(0, y);
                        g.lineTo(sp, y + 10);
                    }
                    g.stroke();
                    g.strokeStyle = 'rgba(255,255,255,.75)';
                    g.lineWidth = 2.5;
                    g.beginPath();
                    g.moveTo(0, 0);
                    g.lineTo(0, -L * 0.94);
                    g.stroke();
                });
            }
            // the band across the top of the forehead: gold, with jewels and sequins
            const band = () => {
                g.beginPath();
                g.moveTo(-112, 16);
                g.quadraticCurveTo(0, -36, 112, 16);
                g.lineTo(108, 36);
                g.quadraticCurveTo(0, -14, -108, 36);
                g.closePath();
            };
            band();
            shade(g, F, 0.35, 8, 3);
            g.fillStyle = lin(g, 0, -20, 0, 36, GOLD);
            g.fill();
            noShade(g);
            g.save();
            band();
            g.clip();
            speckle(g, -112, -24, 224, 64, 70, 5, ['rgba(255,255,255,.85)', 'rgba(143,101,18,.55)'], 1.4);
            g.restore();
            for (const [x, c] of [[-74, '#06d6a0'], [-38, '#3a86ff'], [0, '#ff006e'], [38, '#3a86ff'], [74, '#06d6a0']]) {
                const y = 26 - 50 * (1 - (x / 112) ** 2) * 0.5 - 2, r = x ? 8 : 11;
                circ(g, x, y, r);
                g.fillStyle = rad(g, x - r * 0.3, y - r * 0.35, 0.5, r, [[0, '#fff'], [0.35, c], [1, tone(c, 0.45)]]);
                g.fill();
            }
            sparkle(g, 0, -10, 12, t, 0.9);
        });
    };

    // ---- animals ----

    D.catEars = (g, F, o) => ears(g, F, 72, 0, 0.3, () => {
        g.beginPath();
        g.moveTo(-32, 8);
        g.lineTo(-2, -74);
        g.quadraticCurveTo(4, -84, 10, -74);
        g.lineTo(36, 8);
        g.quadraticCurveTo(2, -4, -32, 8);
        g.closePath();
        shade(g, F, 0.3, 6, 2);
        g.fillStyle = o.c1 || '#3a3a3a';
        g.fill();
        noShade(g);
        g.beginPath();
        g.moveTo(-18, 2);
        g.lineTo(4, -56);
        g.lineTo(22, 2);
        g.closePath();
        g.fillStyle = o.c2 || '#ffb3c7';
        g.fill();
    });

    D.catNose = (g, F, o) => {
        const n = F.nose;
        g.beginPath();
        g.moveTo(n.x - 15, n.y - 6);
        g.quadraticCurveTo(n.x, n.y - 12, n.x + 15, n.y - 6);
        g.quadraticCurveTo(n.x + 4, n.y + 12, n.x, n.y + 12);
        g.quadraticCurveTo(n.x - 4, n.y + 12, n.x - 15, n.y - 6);
        g.closePath();
        g.fillStyle = o.c1 || '#ff8fab';
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.5)';
        ell(g, n.x - 4, n.y - 5, 5, 2.5);
        g.fill();
    };

    D.whiskers = (g, F, o) => {
        const n = F.nose;
        g.strokeStyle = o.c1 || 'rgba(40,40,40,.85)';
        g.lineWidth = 2.6;
        g.lineCap = 'round';
        for (const s of [-1, 1]) {
            for (const k of [-1, 0, 1]) {
                g.beginPath();
                g.moveTo(n.x + s * 30, n.y + 16 + k * 8);
                g.quadraticCurveTo(n.x + s * 90, n.y + 6 + k * 16, n.x + s * 150, n.y + k * 28 - 4);
                g.stroke();
            }
        }
    };

    D.blackNose = (g, F, o) => {
        const n = F.nose, r = o.r || 1;
        ell(g, n.x, n.y + 2, 28 * r, 19 * r);
        g.fillStyle = rad(g, n.x - 8 * r, n.y - 6 * r, 2, 30 * r, [[0, o.c2 || '#555'], [1, o.c1 || '#111']]);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.55)';
        ell(g, n.x - 9 * r, n.y - 5 * r, 8 * r, 4 * r, -0.3);
        g.fill();
    };

    D.dogEars = (g, F, o, t) => {
        const h = head(F), c = o.c1 || '#8b5a2b';
        for (const s of [-1, 1]) {
            at(g, h.x + s * 104, h.y + 22, s * Math.sin(t * 3) * 0.04, () => {
                g.scale(s, 1);
                g.beginPath();
                g.moveTo(-14, -14);
                g.bezierCurveTo(40, -36, 74, 40, 56, 132);
                g.bezierCurveTo(44, 166, 2, 146, -4, 96);
                g.bezierCurveTo(-12, 52, -26, 12, -14, -14);
                g.closePath();
                shade(g, F, 0.35, 8, 3);
                g.fillStyle = lin(g, -10, -20, 50, 140, [[0, tone(c, 1.15)], [1, tone(c, 0.6)]]);
                g.fill();
                noShade(g);
            });
        }
    };

    D.tongue = (g, F) => {
        if (F.open < 0.15) return;
        const m = F.mouthB, len = 36 + 70 * F.open;
        at(g, m.x, m.y - 6, 0, () => {
            g.beginPath();
            g.moveTo(-24, 0);
            g.lineTo(-24, len - 22);
            g.quadraticCurveTo(-24, len + 4, 0, len + 4);
            g.quadraticCurveTo(24, len + 4, 24, len - 22);
            g.lineTo(24, 0);
            g.closePath();
            g.fillStyle = lin(g, 0, 0, 0, len, [[0, '#d94a6a'], [0.3, '#ff7896'], [1, '#ff5d84']]);
            g.fill();
            g.strokeStyle = 'rgba(150,20,50,.5)';
            g.lineWidth = 3;
            g.beginPath();
            g.moveTo(0, 8);
            g.lineTo(0, len - 12);
            g.stroke();
        });
    };

    D.bunnyEars = (g, F, o, t) => ears(g, F, 48, 6, 0.14, (s) => {
        g.rotate(Math.sin(t * 2.2 + s) * 0.05);
        g.beginPath();
        g.moveTo(-20, 4);
        g.bezierCurveTo(-38, -80, -26, -178, 2, -184);
        g.bezierCurveTo(30, -178, 38, -80, 20, 4);
        g.closePath();
        shade(g, F, 0.3, 8, 3);
        g.fillStyle = o.c1 || '#fbfbfd';
        g.fill();
        noShade(g);
        g.strokeStyle = 'rgba(160,165,180,.6)';
        g.lineWidth = 2;
        g.stroke();
        g.beginPath();
        g.moveTo(-9, -6);
        g.bezierCurveTo(-20, -70, -14, -150, 2, -156);
        g.bezierCurveTo(18, -150, 22, -70, 10, -6);
        g.closePath();
        g.fillStyle = '#ffb3c7';
        g.fill();
    });

    D.buckTeeth = (g, F) => {
        const m = F.mouthT;
        g.fillStyle = '#fff';
        g.strokeStyle = 'rgba(120,120,130,.7)';
        g.lineWidth = 1.6;
        for (const s of [-1, 1]) {
            rrect(g, m.x + (s < 0 ? -15 : 0.5), m.y - 3, 14.5, 22, 4);
            g.fill();
            g.stroke();
        }
    };

    D.roundEars = (g, F, o) => {
        const h = head(F), sp = o.spread || 88, r = o.r || 34, c = o.c1 || '#7a4b2a';
        for (const s of [-1, 1]) {
            const x = h.x + s * sp, y = h.y + (o.y === undefined ? 4 : o.y);
            if (o.fluffy) {
                g.fillStyle = tone(c, 1.15);
                for (let i = 0; i < 14; i++) {
                    const a = (i * TAU) / 14;
                    circ(g, x + Math.cos(a) * r * 0.95, y + Math.sin(a) * r * 0.95, r * 0.22);
                    g.fill();
                }
            }
            circ(g, x, y, r);
            shade(g, F, 0.3, 6, 2);
            g.fillStyle = rad(g, x - r * 0.3, y - r * 0.3, 2, r * 1.1, [[0, tone(c, 1.2)], [1, tone(c, 0.8)]]);
            g.fill();
            noShade(g);
            if (o.c2) {
                circ(g, x - s * 2, y + 3, r * 0.58);
                g.fillStyle = o.c2;
                g.fill();
            }
        }
    };

    D.pandaPatches = (g, F) => {
        for (const [e, s] of [[F.eyeL, -1], [F.eyeR, 1]]) {
            g.beginPath();
            g.ellipse(e.x + s * 4, e.y + 6, 40, 31, s * 0.55, 0, TAU);
            g.moveTo(e.x + 22, e.y);
            g.ellipse(e.x, e.y, 22, 13, 0, 0, TAU);
            g.fillStyle = 'rgba(20,20,24,.82)';
            g.fill('evenodd');
        }
    };

    D.foxEars = (g, F, o) => ears(g, F, 70, 4, 0.36, () => {
        const ear = () => {
            g.beginPath();
            g.moveTo(-34, 10);
            g.quadraticCurveTo(-12, -60, 6, -100);
            g.quadraticCurveTo(26, -50, 38, 10);
            g.quadraticCurveTo(2, -2, -34, 10);
            g.closePath();
        };
        ear();
        shade(g, F, 0.3, 6, 2);
        g.fillStyle = o.c1 || '#f07a2a';
        g.fill();
        noShade(g);
        g.save();
        ear();
        g.clip();
        g.fillStyle = '#2a1a12';
        g.fillRect(-60, -120, 120, 46);
        g.restore();
        g.beginPath();
        g.moveTo(-18, 4);
        g.quadraticCurveTo(-4, -44, 6, -68);
        g.quadraticCurveTo(18, -36, 24, 4);
        g.closePath();
        g.fillStyle = o.c2 || '#fff1e0';
        g.fill();
    });

    D.tigerStripes = (g, F) => {
        g.globalAlpha *= 0.6;
        g.strokeStyle = '#1b1208';
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.lineWidth = 9;
        const tp = F.top;
        for (const k of [0, 1, 2]) {
            g.beginPath();
            g.moveTo(tp.x - 22, tp.y + 22 + k * 18);
            g.lineTo(tp.x, tp.y + 34 + k * 18);
            g.lineTo(tp.x + 22, tp.y + 22 + k * 18);
            g.stroke();
        }
        for (const [s, p] of [[-1, F.faceL], [1, F.faceR]]) {
            for (const k of [0, 1, 2]) {
                const y = p.y + 30 + k * 24;
                g.beginPath();
                g.moveTo(p.x - s * 2, y);
                g.quadraticCurveTo(p.x - s * 26, y - 6, p.x - s * 46, y + 4 - k * 2);
                g.stroke();
            }
        }
    };

    D.koalaNose = (g, F) => {
        const n = F.nose;
        ell(g, n.x, n.y - 8, 24, 34);
        g.fillStyle = rad(g, n.x - 8, n.y - 22, 3, 40, [[0, '#6a6a74'], [1, '#2a2a30']]);
        g.fill();
        g.fillStyle = 'rgba(255,255,255,.4)';
        ell(g, n.x - 8, n.y - 24, 6, 9, -0.2);
        g.fill();
    };

    D.pigEars = (g, F) => ears(g, F, 76, 0, 0.5, () => {
        g.beginPath();
        g.moveTo(-30, 8);
        g.quadraticCurveTo(-10, -60, 30, -70);
        g.quadraticCurveTo(30, -20, 34, 8);
        g.closePath();
        shade(g, F, 0.3, 6, 2);
        g.fillStyle = '#ffb0c4';
        g.fill();
        noShade(g);
        g.beginPath();
        g.moveTo(-16, 2);
        g.quadraticCurveTo(-2, -40, 22, -48);
        g.quadraticCurveTo(22, -16, 22, 2);
        g.closePath();
        g.fillStyle = '#ff86a6';
        g.fill();
    });

    D.snout = (g, F) => {
        const n = F.nose;
        ell(g, n.x, n.y + 4, 32, 23);
        shade(g, F, 0.25, 6, 2);
        g.fillStyle = rad(g, n.x - 8, n.y - 6, 3, 34, [[0, '#ffc6d4'], [1, '#f78fab']]);
        g.fill();
        noShade(g);
        g.strokeStyle = '#e3708f';
        g.lineWidth = 2.5;
        g.stroke();
        g.fillStyle = '#b8466a';
        ell(g, n.x - 10, n.y + 5, 5, 8, 0.2);
        g.fill();
        ell(g, n.x + 10, n.y + 5, 5, 8, -0.2);
        g.fill();
    };

    D.frogEyes = (g, F, o, t) => {
        const h = head(F), blink = t % 4 > 3.85;
        for (const s of [-1, 1]) {
            const x = h.x + s * 62, y = h.y - 14;
            circ(g, x, y, 42);
            shade(g, F, 0.3, 8, 3);
            g.fillStyle = rad(g, x - 12, y - 14, 4, 46, [[0, '#9be86b'], [1, '#3e9e2f']]);
            g.fill();
            noShade(g);
            circ(g, x, y - 4, 27);
            g.fillStyle = blink ? '#4fb83f' : '#fff';
            g.fill();
            if (!blink) {
                circ(g, x - s * 6, y - 2, 13);
                g.fillStyle = '#111';
                g.fill();
                circ(g, x - s * 6 - 4, y - 7, 4);
                g.fillStyle = '#fff';
                g.fill();
            }
        }
    };

    D.frogCheeks = (g, F) => {
        for (const c of [F.cheekL, F.cheekR]) {
            ell(g, c.x, c.y, 22, 14);
            g.fillStyle = 'rgba(120,210,90,.45)';
            g.fill();
        }
    };

    D.fawnEars = (g, F) => ears(g, F, 92, -20, 0.1, () => {
        g.beginPath();
        g.moveTo(0, 0);
        g.bezierCurveTo(26, -42, 88, -40, 104, -12);
        g.bezierCurveTo(84, 18, 30, 20, 0, 0);
        g.closePath();
        shade(g, F, 0.3, 6, 2);
        g.fillStyle = '#b5733a';
        g.fill();
        noShade(g);
        g.beginPath();
        g.moveTo(12, -2);
        g.bezierCurveTo(32, -28, 76, -26, 88, -10);
        g.bezierCurveTo(72, 8, 34, 10, 12, -2);
        g.closePath();
        g.fillStyle = '#f3d1b0';
        g.fill();
    });

    D.spots = (g, F, o) => {
        const tp = F.top;
        g.fillStyle = o.c1 || 'rgba(255,248,235,.85)';
        for (const [x, y, r] of [[-30, 46, 6], [-12, 30, 4], [14, 38, 5], [34, 52, 4], [0, 60, 3.5]]) {
            circ(g, tp.x + x, tp.y + y, r);
            g.fill();
        }
        for (const [c, s] of [[F.cheekL, -1], [F.cheekR, 1]]) {
            for (const [x, y, r] of [[0, -10, 5], [s * 14, -24, 3.5], [s * -10, 4, 3]]) {
                circ(g, c.x + x, c.y + y, r);
                g.fill();
            }
        }
    };

    D.mane = (g, F) => {
        const cx = (F.faceL.x + F.faceR.x) / 2, cy = 30, pts = [];
        for (let i = 0; i < 44; i++) {
            const a = -Math.PI / 2 + (i * TAU) / 44, r = i % 2 ? 228 : 262 + Math.sin(i * 1.3) * 10;
            pts.push({ x: cx + Math.cos(a) * r * 0.92, y: cy - 10 + Math.sin(a) * r });
        }
        g.beginPath();
        loop(g, pts);
        loop(g, F.oval, 1.08, 1.06, cx, cy);
        shade(g, F, 0.3, 10, 3);
        g.fillStyle = rad(g, cx, cy, 120, 270, [[0, '#f2b450'], [0.6, '#d9862e'], [1, '#8f4e17']]);
        g.fill('evenodd');
        noShade(g);
        g.save();
        g.clip('evenodd');
        g.strokeStyle = 'rgba(110,55,12,.35)';
        g.lineWidth = 4;
        g.lineCap = 'round';
        for (let i = 0; i < 40; i++) {
            const a = (i * TAU) / 40;
            g.beginPath();
            g.moveTo(cx + Math.cos(a) * 170, cy + Math.sin(a) * 190);
            g.lineTo(cx + Math.cos(a + 0.08) * 240, cy + Math.sin(a + 0.08) * 262);
            g.stroke();
        }
        g.restore();
    };

    D.butterfly = (g, F, o, t) => {
        const h = head(F);
        at(g, h.x + 78, h.y - 30 + Math.sin(t * 3) * 4, -0.35, () => {
            g.scale(1.5, 1.5);
            const sx = 0.3 + 0.7 * Math.abs(Math.cos(t * 7));
            for (const s of [-1, 1]) {
                g.save();
                g.scale(s * sx, 1);
                g.beginPath();
                g.moveTo(0, -4);
                g.bezierCurveTo(20, -60, 78, -56, 66, -14);
                g.bezierCurveTo(60, 4, 20, 4, 0, 0);
                g.closePath();
                g.fillStyle = lin(g, 0, -50, 60, 0, [[0, '#4cc9f0'], [0.6, '#7b2ff7'], [1, '#3a0ca3']]);
                g.fill();
                g.beginPath();
                g.moveTo(0, 2);
                g.bezierCurveTo(30, 6, 54, 30, 38, 46);
                g.bezierCurveTo(24, 56, 6, 30, 0, 6);
                g.closePath();
                g.fillStyle = lin(g, 0, 0, 40, 50, [[0, '#f72585'], [1, '#b5179e']]);
                g.fill();
                g.fillStyle = 'rgba(255,255,255,.8)';
                circ(g, 46, -30, 6);
                g.fill();
                circ(g, 30, 30, 4);
                g.fill();
                g.restore();
            }
            g.fillStyle = '#222';
            rrect(g, -4, -26, 8, 64, 4);
            g.fill();
            g.strokeStyle = '#222';
            g.lineWidth = 2;
            g.beginPath();
            g.moveTo(-2, -24);
            g.quadraticCurveTo(-10, -44, -16, -48);
            g.moveTo(2, -24);
            g.quadraticCurveTo(10, -44, 16, -48);
            g.stroke();
        });
    };

    D.duckBill = (g, F) => {
        const top = F.mouthT, bot = F.mouthB, w = Math.max(56, (F.mouthR.x - F.mouthL.x) * 0.5 + 26);
        at(g, top.x, top.y, 0, () => {
            g.beginPath();
            g.moveTo(-w, 4);
            g.quadraticCurveTo(-w * 0.9, -40, 0, -44);
            g.quadraticCurveTo(w * 0.9, -40, w, 4);
            g.quadraticCurveTo(0, 16, -w, 4);
            g.closePath();
            shade(g, F, 0.3, 6, 3);
            g.fillStyle = lin(g, 0, -44, 0, 12, [[0, '#ffc14d'], [1, '#f08c00']]);
            g.fill();
            noShade(g);
            g.fillStyle = '#b86200';
            ell(g, -12, -26, 4, 2.5);
            g.fill();
            ell(g, 12, -26, 4, 2.5);
            g.fill();
        });
        at(g, bot.x, bot.y, 0, () => {
            g.beginPath();
            g.moveTo(-w * 0.86, 0);
            g.quadraticCurveTo(0, -10, w * 0.86, 0);
            g.quadraticCurveTo(w * 0.8, 34, 0, 38);
            g.quadraticCurveTo(-w * 0.8, 34, -w * 0.86, 0);
            g.closePath();
            g.fillStyle = lin(g, 0, 0, 0, 38, [[0, '#e07b00'], [1, '#ffb02e']]);
            g.fill();
        });
    };

    // ---- glasses ----

    D.roundGlasses = (g, F, o) => {
        const col = o.c1 || '#c9a227';
        temples(g, F, tone(col, 0.7), 4);
        lensAt(g, F, () => {
            circ(g, 0, 2, 34);
            g.fillStyle = 'rgba(210,235,255,.14)';
            g.fill();
            g.lineWidth = 5;
            g.strokeStyle = col;
            g.stroke();
            g.strokeStyle = 'rgba(255,255,255,.5)';
            g.lineWidth = 3;
            g.beginPath();
            g.arc(0, 2, 26, -2.6, -1.9);
            g.stroke();
        });
        bridge(g, F, col, 4, 34);
    };

    D.aviators = (g, F) => {
        const a = F.eyeL, b = F.eyeR;
        temples(g, F, '#b8912f', 3.5);
        lensAt(g, F, () => {
            g.beginPath();
            g.moveTo(-36, -18);
            g.quadraticCurveTo(0, -30, 40, -20);
            g.quadraticCurveTo(48, 12, 18, 34);
            g.quadraticCurveTo(-8, 44, -28, 26);
            g.quadraticCurveTo(-42, 8, -36, -18);
            g.closePath();
            g.fillStyle = lin(g, 0, -28, 0, 40, [[0, 'rgba(20,30,45,.92)'], [1, 'rgba(70,100,130,.78)']]);
            g.fill();
            g.lineWidth = 3.5;
            g.strokeStyle = '#d4af37';
            g.stroke();
            g.strokeStyle = 'rgba(255,255,255,.35)';
            g.lineWidth = 4;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(-20, -14);
            g.lineTo(6, -18);
            g.stroke();
        });
        g.strokeStyle = '#d4af37';
        g.lineWidth = 3;
        g.beginPath();
        g.moveTo(a.x + 36, a.y - 18);
        g.quadraticCurveTo((a.x + b.x) / 2, (a.y + b.y) / 2 - 26, b.x - 36, b.y - 18);
        g.moveTo(a.x + 34, a.y - 6);
        g.lineTo(b.x - 34, b.y - 6);
        g.stroke();
    };

    D.heartGlasses = (g, F, o) => {
        const col = o.c1 || '#ff2e7e';
        temples(g, F, col, 4);
        lensAt(g, F, () => {
            heart(g, 0, 4, 84);
            g.fillStyle = 'rgba(255,60,130,.5)';
            g.fill();
            g.lineWidth = 6;
            g.lineJoin = 'round';
            g.strokeStyle = col;
            g.stroke();
        });
        bridge(g, F, col, 5, 36);
    };

    D.starGlasses = (g, F, o) => {
        const col = o.c1 || '#ffb800';
        temples(g, F, col, 4);
        lensAt(g, F, () => {
            star(g, 0, 2, 46, 5, 0.52, -Math.PI / 2);
            g.fillStyle = 'rgba(255,214,60,.45)';
            g.fill();
            g.lineWidth = 5;
            g.lineJoin = 'round';
            g.strokeStyle = col;
            g.stroke();
        });
        bridge(g, F, col, 5, 30);
    };

    D.shutterShades = (g, F, o) => {
        const col = o.c1 || '#ff3cac';
        temples(g, F, col, 5);
        lensAt(g, F, () => {
            rrect(g, -38, -24, 80, 50, 12);
            g.lineWidth = 6;
            g.strokeStyle = col;
            g.stroke();
            g.save();
            g.clip();
            g.fillStyle = col;
            for (let y = -16; y < 26; y += 10) g.fillRect(-40, y, 84, 4.5);
            g.restore();
        });
        bridge(g, F, col, 6, 38);
    };

    const PIX = [
        'XXXXXXXXXXXXXXXXXXXXXXXXXX',
        ' XWWXXXXXXX    XWWXXXXXXX ',
        ' XXWWXXXXXX    XXWWXXXXXX ',
        ' XXXXXXXXXX    XXXXXXXXXX ',
        '  XXXXXXXX      XXXXXXXX  ',
        '   XXXXXX        XXXXXX   ',
    ];
    D.pixelShades = (g, F, o, t) => {
        const c = mid(F.eyeL, F.eyeR), p = Math.max(7, (F.eyeR.x - F.eyeL.x) / 13);
        const drop = t < 0.9 ? Math.pow(1 - t / 0.9, 2) * -320 : 0;
        const x0 = c.x - 13 * p, y0 = c.y - 1.8 * p + drop;
        temples(g, F, '#0b0b0b', 6);
        for (let r = 0; r < PIX.length; r++) {
            for (let k = 0; k < 26; k++) {
                const ch = PIX[r][k];
                if (ch === ' ') continue;
                g.fillStyle = ch === 'W' ? '#fff' : '#0b0b0b';
                g.fillRect(x0 + k * p, y0 + r * p, p + 0.5, p + 0.5);
            }
        }
    };

    D.glasses3d = (g, F) => {
        temples(g, F, '#f2f2f2', 6);
        lensAt(g, F, (s) => {
            rrect(g, -38, -26, 80, 54, 10);
            // red over the wearer's left eye (the right of the unmirrored picture)
            g.fillStyle = s > 0 ? 'rgba(255,40,40,.5)' : 'rgba(0,200,255,.5)';
            g.fill();
            g.lineWidth = 9;
            g.strokeStyle = '#f7f7f7';
            g.stroke();
        });
        bridge(g, F, '#f7f7f7', 9, 38);
    };

    D.nerdGlasses = (g, F) => {
        temples(g, F, '#111', 7);
        lensAt(g, F, () => {
            rrect(g, -40, -28, 84, 60, 14);
            g.fillStyle = 'rgba(220,235,255,.12)';
            g.fill();
            g.lineWidth = 11;
            g.strokeStyle = '#141414';
            g.stroke();
        });
        bridge(g, F, '#141414', 10, 40);
        const c = mid(F.eyeL, F.eyeR);
        at(g, c.x, c.y - 6, 0, () => {
            rrect(g, -9, -10, 18, 20, 3);
            g.fillStyle = '#f5f2e8';
            g.fill();
            g.strokeStyle = 'rgba(0,0,0,.25)';
            g.lineWidth = 1.5;
            for (const y of [-5, 0, 5]) {
                g.beginPath();
                g.moveTo(-8, y);
                g.lineTo(8, y);
                g.stroke();
            }
        });
    };

    D.catEye = (g, F, o) => {
        const col = o.c1 || '#1b1b1b';
        temples(g, F, col, 5);
        lensAt(g, F, () => {
            g.beginPath();
            g.moveTo(-36, -12);
            g.quadraticCurveTo(0, -26, 40, -32);
            g.quadraticCurveTo(52, -30, 46, -12);
            g.quadraticCurveTo(40, 26, 2, 28);
            g.quadraticCurveTo(-34, 26, -38, 4);
            g.closePath();
            g.fillStyle = 'rgba(255,200,230,.16)';
            g.fill();
            g.lineWidth = 8;
            g.lineJoin = 'round';
            g.strokeStyle = col;
            g.stroke();
            g.fillStyle = '#fff';
            for (const [x, y] of [[38, -26], [30, -24], [44, -20]]) {
                circ(g, x, y, 2.4);
                g.fill();
            }
        });
        bridge(g, F, col, 6, 36);
    };

    D.monocle = (g, F, o, t) => {
        const e = F.eyeR, sw = Math.sin(t * 1.5) * 6;
        g.strokeStyle = '#b8912f';
        g.lineWidth = 2.5;
        g.beginPath();
        g.moveTo(e.x + 26, e.y + 26);
        g.quadraticCurveTo(e.x + 50 + sw, e.y + 150, e.x + 20 + sw, e.y + 210);
        g.stroke();
        circ(g, e.x, e.y + 1, 36);
        g.fillStyle = 'rgba(220,240,255,.16)';
        g.fill();
        g.lineWidth = 7;
        g.strokeStyle = lin(g, e.x - 40, e.y - 40, e.x + 40, e.y + 40, GOLD);
        g.stroke();
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = 3;
        g.beginPath();
        g.arc(e.x, e.y + 1, 28, -2.5, -1.8);
        g.stroke();
    };

    D.skiGoggles = (g, F, o) => {
        const a = F.eyeL, b = F.eyeR, c = mid(a, b);
        g.strokeStyle = '#222';
        g.lineWidth = 26;
        g.beginPath();
        g.moveTo(F.faceL.x - 4, c.y - 4);
        g.lineTo(F.faceR.x + 4, c.y - 4);
        g.stroke();
        g.strokeStyle = o.c1 || '#ff5c8a';
        g.lineWidth = 6;
        g.stroke();
        g.beginPath();
        g.moveTo(a.x - 58, c.y - 30);
        g.quadraticCurveTo(c.x, c.y - 52, b.x + 58, c.y - 30);
        g.quadraticCurveTo(b.x + 70, c.y + 8, b.x + 44, c.y + 38);
        g.quadraticCurveTo(c.x + 30, c.y + 46, c.x + 14, c.y + 30);
        g.quadraticCurveTo(c.x, c.y + 20, c.x - 14, c.y + 30);
        g.quadraticCurveTo(c.x - 30, c.y + 46, a.x - 44, c.y + 38);
        g.quadraticCurveTo(a.x - 70, c.y + 8, a.x - 58, c.y - 30);
        g.closePath();
        shade(g, F, 0.35, 8, 3);
        g.fillStyle = lin(g, a.x - 60, c.y - 40, b.x + 60, c.y + 40, [[0, 'rgba(255,138,0,.85)'], [0.5, 'rgba(229,46,113,.82)'], [1, 'rgba(123,47,247,.85)']]);
        g.fill();
        noShade(g);
        g.lineWidth = 7;
        g.lineJoin = 'round';
        g.strokeStyle = '#f4f4f4';
        g.stroke();
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = 6;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(a.x - 30, c.y - 22);
        g.lineTo(a.x + 10, c.y - 30);
        g.stroke();
    };

    D.vr = (g, F, o, t) => {
        const c = mid(F.eyeL, F.eyeR), h = head(F);
        g.strokeStyle = '#1d1f24';
        g.lineWidth = 20;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(F.faceL.x, c.y - 4);
        g.bezierCurveTo(F.faceL.x - 6, h.y - 60, F.faceR.x + 6, h.y - 60, F.faceR.x, c.y - 4);
        g.stroke();
        rrect(g, c.x - 116, c.y - 52, 232, 104, 28);
        shade(g, F, 0.4, 12, 5);
        g.fillStyle = lin(g, 0, c.y - 52, 0, c.y + 52, [[0, '#4a4e58'], [1, '#17181c']]);
        g.fill();
        noShade(g);
        rrect(g, c.x - 104, c.y - 42, 208, 80, 22);
        g.fillStyle = lin(g, c.x - 104, 0, c.x + 104, 0, [[0, '#23252b'], [0.5, '#3a3e47'], [1, '#23252b']]);
        g.fill();
        const on = 0.5 + 0.5 * Math.sin(t * 3);
        g.fillStyle = 'rgba(80,200,255,' + (0.5 + 0.5 * on) + ')';
        for (const x of [-60, -40, 40, 60]) {
            circ(g, c.x + x, c.y + 22, 3.5);
            g.fill();
        }
        g.fillStyle = 'rgba(255,255,255,.12)';
        rrect(g, c.x - 96, c.y - 38, 120, 16, 8);
        g.fill();
    };

    D.rainbowShades = (g, F) => {
        temples(g, F, '#111', 6);
        lensAt(g, F, () => {
            g.beginPath();
            g.moveTo(-38, -24);
            g.lineTo(44, -26);
            g.quadraticCurveTo(44, 20, 18, 28);
            g.quadraticCurveTo(-30, 30, -36, 6);
            g.closePath();
            g.fillStyle = lin(g, -38, -26, 44, 28, [[0, 'rgba(255,0,80,.75)'], [0.2, 'rgba(255,140,0,.75)'], [0.4, 'rgba(255,230,0,.75)'], [0.6, 'rgba(0,200,90,.75)'], [0.8, 'rgba(0,140,255,.75)'], [1, 'rgba(140,60,255,.75)']]);
            g.fill();
            g.lineWidth = 7;
            g.lineJoin = 'round';
            g.strokeStyle = '#111';
            g.stroke();
        });
        bridge(g, F, '#111', 7, 38);
    };

    D.disguise = (g, F) => {
        const n = F.nose;
        D.mustache(g, F, { c1: '#151515', big: 1.15 });
        ell(g, n.x, n.y - 6, 26, 36);
        g.fillStyle = rad(g, n.x - 8, n.y - 20, 4, 40, [[0, tone(F.skin, 1.25)], [1, tone(F.skin, 0.8)]]);
        g.fill();
        D.nerdGlasses(g, F);
        g.fillStyle = '#151515';
        for (const e of [F.eyeL, F.eyeR]) {
            g.beginPath();
            g.ellipse(e.x, e.y - 44, 44, 15, 0, Math.PI, 0);
            g.quadraticCurveTo(e.x, e.y - 40, e.x - 44, e.y - 44);
            g.fill();
        }
    };

    // ---- face ----

    D.mustache = (g, F, o) => {
        const nb = F.noseBottom, lt = F.lipTop, k = o.big || 1, c = o.c1 || '#3b2414';
        at(g, lerp(nb.x, lt.x, 0.5), lerp(nb.y, lt.y, 0.55), 0, () => {
            g.scale(k, k);
            for (const s of [-1, 1]) {
                g.save();
                g.scale(s, 1);
                g.beginPath();
                g.moveTo(0, -8);
                g.bezierCurveTo(18, -18, 44, -14, 56, -2);
                g.bezierCurveTo(64, 6, 76, 2, 80, -12);
                g.bezierCurveTo(84, 8, 66, 22, 48, 16);
                g.bezierCurveTo(34, 12, 14, 12, 0, 10);
                g.closePath();
                shade(g, F, 0.3, 4, 2);
                g.fillStyle = lin(g, 0, -16, 0, 18, [[0, tone(c, 1.35)], [1, tone(c, 0.7)]]);
                g.fill();
                noShade(g);
                if (o.curl) {
                    g.strokeStyle = tone(c, 1.1);
                    g.lineWidth = 7;
                    g.lineCap = 'round';
                    g.beginPath();
                    g.arc(80, -22, 11, Math.PI * 0.55, Math.PI * 2.2);
                    g.stroke();
                }
                g.restore();
            }
        });
    };

    D.beard = (g, F, o) => {
        const c = o.c1 || '#4a2e1a', mc = mid(F.mouthL, F.mouthR), nb = F.noseBottom;
        const line = jaw(F).map((p) => ({ x: mc.x + (p.x - mc.x) * 1.06, y: p.y + 4 + Math.max(0, p.y - mc.y) * 0.22 }));
        const a = line[line.length - 1], b = line[0];
        const near = (p) => (Math.abs(p.x - F.mouthL.x) < Math.abs(p.x - F.mouthR.x) ? F.mouthL : F.mouthR);
        const ma = near(a), mb = near(b), out = (m) => m.x + (m.x < mc.x ? -6 : 6);
        g.beginPath();
        line.forEach((p, i) => (i ? g.lineTo(p.x, p.y) : g.moveTo(p.x, p.y)));
        g.quadraticCurveTo((a.x + ma.x) / 2, nb.y + 18, out(ma), nb.y + 12);
        g.quadraticCurveTo(mc.x, nb.y + 2, out(mb), nb.y + 12);
        g.quadraticCurveTo((b.x + mb.x) / 2, nb.y + 18, b.x, b.y);
        g.closePath();
        const lc = mid(F.lipTop, F.lipBottom);
        loop(g, F.lipsOuter, 1.16, 1.3, lc.x, lc.y);
        shade(g, F, 0.25, 8, 2);
        g.fillStyle = lin(g, 0, nb.y, 0, F.chin.y + 40, [[0, tone(c, 1.12)], [1, tone(c, 0.78)]]);
        g.fill('evenodd');
        noShade(g);
        g.save();
        g.clip('evenodd');
        g.lineWidth = 2;
        g.lineCap = 'round';
        for (let i = 0; i < 150; i++) {
            const x = lerp(F.faceL.x, F.faceR.x, hash(i)), y = lerp(nb.y, F.chin.y + 34, hash(i + 99));
            g.strokeStyle = i % 3 ? 'rgba(0,0,0,.16)' : 'rgba(255,255,255,.14)';
            g.beginPath();
            g.moveTo(x, y);
            g.lineTo(x + (hash(i + 7) - 0.5) * 6, y + 9);
            g.stroke();
        }
        g.restore();
    };

    D.goatee = (g, F, o) => {
        const c = o.c1 || '#3b2414', lb = F.lipBottom, ch = F.chin, mL = F.mouthL, mR = F.mouthR;
        g.beginPath();
        g.moveTo(mL.x + 10, lb.y + 2);
        g.quadraticCurveTo(mL.x + 2, ch.y - 6, ch.x, ch.y + 16);
        g.quadraticCurveTo(mR.x - 2, ch.y - 6, mR.x - 10, lb.y + 2);
        g.quadraticCurveTo(lb.x, lb.y + 14, mL.x + 10, lb.y + 2);
        g.closePath();
        shade(g, F, 0.25, 5, 2);
        g.fillStyle = lin(g, 0, lb.y, 0, ch.y + 16, [[0, tone(c, 1.2)], [1, tone(c, 0.7)]]);
        g.fill();
        noShade(g);
        D.mustache(g, F, { c1: c, big: 0.8 });
    };

    D.clownNose = (g, F, o, t) => {
        const n = F.nose, r = 27 * (o.pulse ? 1 + 0.05 * Math.sin(t * 4) : 1);
        if (o.glow) {
            g.save();
            g.globalCompositeOperation = 'lighter';
            circ(g, n.x, n.y, r * 2.2);
            g.fillStyle = rad(g, n.x, n.y, r * 0.6, r * 2.2, [[0, 'rgba(255,40,40,' + (0.3 + 0.2 * Math.sin(t * 4)) + ')'], [1, 'rgba(255,0,0,0)']]);
            g.fill();
            g.restore();
        }
        circ(g, n.x, n.y, r);
        shade(g, F, 0.35, 8, 3);
        g.fillStyle = rad(g, n.x - r * 0.35, n.y - r * 0.4, 1, r * 1.1, [[0, '#ff8a8a'], [0.45, o.c1 || '#e5141f'], [1, '#7a0008']]);
        g.fill();
        noShade(g);
        g.fillStyle = 'rgba(255,255,255,.75)';
        ell(g, n.x - r * 0.35, n.y - r * 0.42, r * 0.28, r * 0.17, -0.5);
        g.fill();
    };

    D.blush = (g, F, o) => {
        const col = o.c1 || 'rgba(255,100,140,.5)';
        for (const c of [F.cheekL, F.cheekR]) {
            circ(g, c.x, c.y + 4, 40);
            g.fillStyle = rad(g, c.x, c.y + 4, 2, 40, [[0, col], [1, 'rgba(255,100,140,0)']]);
            g.fill();
        }
        if (o.lines === false) return;
        g.strokeStyle = 'rgba(230,60,100,.7)';
        g.lineWidth = 3;
        g.lineCap = 'round';
        for (const c of [F.cheekL, F.cheekR]) {
            for (let i = -1; i <= 1; i++) {
                g.beginPath();
                g.moveTo(c.x + i * 12 - 4, c.y + 10);
                g.lineTo(c.x + i * 12 + 4, c.y - 2);
                g.stroke();
            }
        }
    };

    D.freckles = (g, F) => {
        g.fillStyle = 'rgba(120,70,40,.55)';
        for (const [c, s] of [[F.cheekL, -1], [F.cheekR, 1]]) {
            for (let i = 0; i < 16; i++) {
                const a = hash(i * 3 + (s > 0 ? 50 : 0)) * TAU, r = Math.sqrt(hash(i * 7 + 3 + (s > 0 ? 9 : 0)));
                circ(g, lerp(c.x, F.nose.x, 0.25) + Math.cos(a) * r * 34, c.y - 16 + Math.sin(a) * r * 16, 1.6 + hash(i + 11) * 2);
                g.fill();
            }
        }
        for (let i = 0; i < 6; i++) {
            circ(g, F.nose.x + (hash(i + 70) - 0.5) * 26, F.nose.y - 26 + hash(i + 80) * 14, 1.6);
            g.fill();
        }
    };

    D.lips = (g, F, o) => {
        g.save();
        g.beginPath();
        loop(g, F.lipsOuter);
        loop(g, F.lipsInner);
        g.globalCompositeOperation = 'multiply';
        g.fillStyle = o.c1 || 'rgba(205,20,60,.7)';
        g.fill('evenodd');
        g.globalCompositeOperation = 'soft-light';
        g.fillStyle = o.c2 || 'rgba(255,40,90,.6)';
        g.fill('evenodd');
        g.restore();
        const lb = F.lipBottom, lt = F.lipTop;
        g.fillStyle = 'rgba(255,255,255,.22)';
        ell(g, lerp(lt.x, lb.x, 0.5) + 6, lb.y - 7, 12, 3.5);
        g.fill();
    };

    D.fangs = (g, F) => {
        const m = F.mouthT, w = (F.mouthR.x - F.mouthL.x) / 2, len = 18 + 22 * F.open;
        g.fillStyle = '#fff';
        g.strokeStyle = 'rgba(140,140,150,.8)';
        g.lineWidth = 1.5;
        for (const s of [-1, 1]) {
            const x = m.x + s * w * 0.42;
            g.beginPath();
            g.moveTo(x - 6.5, m.y - 4);
            g.quadraticCurveTo(x - 3, m.y + len * 0.6, x + s, m.y + len);
            g.quadraticCurveTo(x + 4, m.y + len * 0.6, x + 6.5, m.y - 4);
            g.closePath();
            g.fill();
            g.stroke();
        }
    };

    D.phFlag = (g, F) => {
        const c = F.cheekR;
        at(g, c.x + 4, c.y - 2, -0.12, () => {
            g.scale(1.25, 1.25);
            const w = 62, h = 31, sx = -w / 2 + h * 0.3;
            g.globalAlpha *= 0.88;
            g.fillStyle = '#0038a8';
            g.fillRect(-w / 2, -h / 2, w, h / 2);
            g.fillStyle = '#ce1126';
            g.fillRect(-w / 2, 0, w, h / 2);
            g.beginPath();
            g.moveTo(-w / 2, -h / 2);
            g.lineTo(-w / 2 + h * 0.866, 0);
            g.lineTo(-w / 2, h / 2);
            g.closePath();
            g.fillStyle = '#fff';
            g.fill();
            g.fillStyle = '#fcd116';
            circ(g, sx, 0, 3.4);
            g.fill();
            g.strokeStyle = '#fcd116';
            g.lineWidth = 1.2;
            for (let i = 0; i < 8; i++) {
                const a = (i * TAU) / 8;
                g.beginPath();
                g.moveTo(sx + Math.cos(a) * 4.4, Math.sin(a) * 4.4);
                g.lineTo(sx + Math.cos(a) * 7, Math.sin(a) * 7);
                g.stroke();
            }
            for (const [x, y] of [[-w / 2 + 3, -h / 2 + 4], [-w / 2 + 3, h / 2 - 4], [-w / 2 + h * 0.866 - 4.5, 0]]) {
                star(g, x, y, 2.4, 5, 0.45, -Math.PI / 2);
                g.fill();
            }
        });
    };

    D.butterflyPaint = (g, F, o, t) => {
        const c = mid(F.eyeL, F.eyeR);
        for (const s of [-1, 1]) {
            const e = s < 0 ? F.eyeL : F.eyeR;
            g.save();
            g.translate(c.x, c.y);
            g.scale(s, 1);
            const A = g.globalAlpha;
            g.globalAlpha = A * 0.6;
            g.beginPath();
            g.moveTo(0, -6);
            g.bezierCurveTo(20, -90, 120, -110, 124, -40);
            g.bezierCurveTo(126, 0, 70, 14, 4, 6);
            g.closePath();
            g.moveTo(4, 10);
            g.bezierCurveTo(50, 20, 96, 40, 78, 76);
            g.bezierCurveTo(60, 100, 20, 60, 4, 14);
            g.closePath();
            const ex = Math.abs(e.x - c.x), ey = e.y - c.y;
            g.moveTo(ex + 30, ey);
            g.ellipse(ex, ey, 30, 17, 0, 0, TAU);
            g.fillStyle = lin(g, 0, -100, 120, 80, [[0, '#ff4fd8'], [0.5, '#8f5bff'], [1, '#2ec5ff']]);
            g.fill('evenodd');
            g.globalAlpha = A * 0.8;
            g.strokeStyle = '#3b1060';
            g.lineWidth = 2.5;
            g.stroke();
            g.restore();
        }
        for (let i = 0; i < 10; i++) {
            const s = i % 2 ? 1 : -1;
            sparkle(g, c.x + s * (40 + hash(i) * 70), c.y - 70 + hash(i + 5) * 120, 6, t, i, '#fff');
        }
    };

    function maskShape(g, c, F, tips) {
        g.beginPath();
        g.moveTo(-122, -14 - tips);
        g.quadraticCurveTo(-64, -50, 0, -26);
        g.quadraticCurveTo(64, -50, 122, -14 - tips);
        g.quadraticCurveTo(120, 30, 70, 36);
        g.quadraticCurveTo(26, 38, 0, 18);
        g.quadraticCurveTo(-26, 38, -70, 36);
        g.quadraticCurveTo(-120, 30, -122, -14 - tips);
        g.closePath();
        for (const e of [F.eyeL, F.eyeR]) {
            const x = e.x - c.x, y = e.y - c.y;
            g.moveTo(x + 30, y);
            g.ellipse(x, y, 30, 17, 0, 0, TAU);
        }
    }

    D.heroMask = (g, F, o) => {
        const col = o.c1 || '#d62828', c = mid(F.eyeL, F.eyeR);
        at(g, c.x, c.y, 0, () => {
            g.strokeStyle = tone(col, 0.7);
            g.lineWidth = 7;
            g.lineCap = 'round';
            for (const s of [-1, 1]) {
                g.beginPath();
                g.moveTo(s * 116, -8);
                g.quadraticCurveTo(s * 150, 0, s * 170, 30);
                g.moveTo(s * 116, -2);
                g.quadraticCurveTo(s * 146, 18, s * 156, 52);
                g.stroke();
            }
            maskShape(g, c, F, 0);
            shade(g, F, 0.35, 8, 3);
            g.fillStyle = lin(g, 0, -50, 0, 40, [[0, tone(col, 1.2)], [1, tone(col, 0.6)]]);
            g.fill('evenodd');
            noShade(g);
        });
    };

    D.masquerade = (g, F, o, t) => {
        const c = mid(F.eyeL, F.eyeR);
        at(g, c.x, c.y, 0, () => {
            for (const [a, col] of [[-0.5, '#7b2ff7'], [-0.25, '#00b4d8'], [0, '#c77dff']]) {
                at(g, 112, -26, a, () => {
                    g.beginPath();
                    g.moveTo(0, 0);
                    g.quadraticCurveTo(26, -60, 14, -150);
                    g.quadraticCurveTo(-8, -70, 0, 0);
                    g.closePath();
                    g.fillStyle = lin(g, 0, 0, 14, -150, [[0, tone(col, 0.6)], [1, col]]);
                    g.fill();
                    g.strokeStyle = 'rgba(255,255,255,.5)';
                    g.lineWidth = 1.5;
                    g.beginPath();
                    g.moveTo(2, -4);
                    g.quadraticCurveTo(12, -70, 12, -140);
                    g.stroke();
                });
            }
            maskShape(g, c, F, 18);
            shade(g, F, 0.35, 8, 3);
            g.fillStyle = lin(g, -130, -40, 130, 40, GOLD);
            g.fill('evenodd');
            noShade(g);
            g.strokeStyle = '#8a5d0c';
            g.lineWidth = 2.5;
            g.stroke();
            g.fillStyle = '#fff';
            for (let i = 0; i < 9; i++) {
                const x = -100 + i * 25;
                circ(g, x, 30 - Math.abs(x) * 0.08, 2.2);
                g.fill();
            }
            sparkle(g, -96, -26, 10, t, 0);
            sparkle(g, 60, 26, 8, t, 2);
        });
    };

    D.tears = (g, F, o, t) => {
        for (const [e, s] of [[F.eyeL, -1], [F.eyeR, 1]]) {
            const x0 = e.x + s * 8, y0 = e.y + 12, y1 = 215, wob = Math.sin(t * 5 + s) * 4;
            g.beginPath();
            g.moveTo(x0 - 4, y0);
            g.bezierCurveTo(x0 - 4 + s * 14 + wob, y0 + 50, x0 - 10 + s * 2 - wob, y1 - 70, x0 - 9 + s * 18, y1);
            g.lineTo(x0 + 9 + s * 18, y1);
            g.bezierCurveTo(x0 + 10 + s * 2 - wob, y1 - 70, x0 + 4 + s * 14 + wob, y0 + 50, x0 + 4, y0);
            g.closePath();
            g.fillStyle = lin(g, 0, y0, 0, y1, [[0, 'rgba(140,210,255,.9)'], [1, 'rgba(140,210,255,.2)']]);
            g.fill();
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.lineWidth = 2;
            g.stroke();
            g.fillStyle = 'rgba(255,255,255,.65)';
            for (let i = 0; i < 3; i++) {
                const k = (t * 0.9 + i / 3) % 1;
                circ(g, x0 + s * 18 * k, lerp(y0 + 10, y1 - 10, k), 4);
                g.fill();
            }
        }
    };

    D.ninja = (g, F, o) => {
        const col = o.c1 || '#17171d', band = o.c2 || '#c1121f';
        const line = jaw(F).map((p) => ({ x: p.x * 1.05, y: p.y + 6 }));
        const topY = lerp(0, F.nose.y, 0.42), a = line[0], b = line[line.length - 1];
        g.beginPath();
        g.moveTo(a.x, topY);
        g.quadraticCurveTo(F.nose.x, topY - 14, b.x, topY);
        for (let i = line.length - 1; i >= 0; i--) if (line[i].y > topY) g.lineTo(line[i].x, line[i].y);
        g.closePath();
        shade(g, F, 0.3, 8, 3);
        g.fillStyle = lin(g, 0, topY, 0, F.chin.y + 20, [[0, tone(col, 1.18)], [1, col]]);
        g.fill();
        noShade(g);
        g.strokeStyle = 'rgba(255,255,255,.08)';
        g.lineWidth = 3;
        for (let i = 1; i < 4; i++) {
            g.beginPath();
            g.moveTo(a.x * 0.7, topY + i * 34);
            g.quadraticCurveTo(0, topY + i * 34 + 14, b.x * 0.7, topY + i * 34);
            g.stroke();
        }
        const ty = lerp(F.top.y, 0, 0.45), kx = F.faceR.x + 6;
        g.beginPath();
        g.moveTo(F.faceL.x - 10, ty - 6);
        g.quadraticCurveTo(0, ty - 26, F.faceR.x + 10, ty - 6);
        g.lineTo(F.faceR.x + 10, ty + 18);
        g.quadraticCurveTo(0, ty - 2, F.faceL.x - 10, ty + 18);
        g.closePath();
        g.fillStyle = band;
        g.fill();
        g.fillStyle = tone(band, 0.8);
        g.beginPath();
        g.moveTo(kx, ty + 4);
        g.quadraticCurveTo(kx + 40, ty + 10, kx + 56, ty + 50);
        g.lineTo(kx + 40, ty + 54);
        g.quadraticCurveTo(kx + 30, ty + 24, kx, ty + 12);
        g.closePath();
        g.fill();
        g.beginPath();
        g.moveTo(kx, ty + 6);
        g.quadraticCurveTo(kx + 50, ty - 4, kx + 74, ty + 22);
        g.lineTo(kx + 62, ty + 32);
        g.quadraticCurveTo(kx + 40, ty + 10, kx, ty + 14);
        g.closePath();
        g.fill();
    };

    D.clownHair = (g, F) => {
        const h = head(F), cols = ['#ff4d6d', '#ffd60a', '#3a86ff', '#8338ec', '#06d6a0', '#fb5607'];
        for (const s of [-1, 1]) {
            for (let i = 0; i < 14; i++) {
                const x = h.x + s * (130 + (hash(i + (s > 0 ? 40 : 0)) - 0.5) * 64), y = h.y + 6 + (hash(i + 20 + (s > 0 ? 40 : 0)) - 0.5) * 96;
                circ(g, x, y, 22 + hash(i + 7) * 10);
                g.fillStyle = cols[(i + (s > 0 ? 3 : 0)) % cols.length];
                g.fill();
            }
        }
    };

    D.glitter = (g, F, o, t) => {
        const cols = ['#fff', '#ffe066', '#ff8fd8', '#9be7ff'];
        for (let i = 0; i < 28; i++) {
            const s = i % 2 ? 1 : -1, c = s < 0 ? F.cheekL : F.cheekR;
            const x = c.x + s * (hash(i) * 44 - 8), y = c.y - 36 + hash(i + 40) * 58;
            if (i % 3) sparkle(g, x, y, 4 + hash(i + 9) * 7, t, i * 1.7, cols[i % 4]);
            else {
                circ(g, x, y, 1.8);
                g.fillStyle = cols[i % 4];
                g.fill();
            }
        }
    };

    // ---- fun ----

    D.laserEyes = (g, F, o, t) => {
        const fl = 0.85 + 0.15 * Math.sin(t * 40);
        g.globalCompositeOperation = 'lighter';
        g.lineCap = 'round';
        for (const [e, s] of [[F.eyeL, -1], [F.eyeR, 1]]) {
            const x1 = e.x + s * 0.94 * 2400, y1 = e.y + 0.34 * 2400;
            for (const [w, c] of [[30, 'rgba(255,0,0,' + 0.25 * fl + ')'], [14, 'rgba(255,40,40,' + 0.7 * fl + ')'], [5, 'rgba(255,230,230,' + fl + ')']]) {
                g.strokeStyle = c;
                g.lineWidth = w;
                g.beginPath();
                g.moveTo(e.x, e.y);
                g.lineTo(x1, y1);
                g.stroke();
            }
            circ(g, e.x, e.y, 40);
            g.fillStyle = rad(g, e.x, e.y, 2, 40, [[0, 'rgba(255,255,255,.95)'], [0.3, 'rgba(255,40,40,.8)'], [1, 'rgba(255,0,0,0)']]);
            g.fill();
        }
    };

    D.heartEyes = (g, F, o, t) => {
        const k = 1 + 0.09 * Math.sin(t * 8);
        for (const e of [F.eyeL, F.eyeR]) {
            heart(g, e.x, e.y + 2, 74 * k);
            shade(g, F, 0.3, 6, 2);
            g.fillStyle = rad(g, e.x - 12, e.y - 12, 2, 50, [[0, '#ff8fab'], [0.5, '#ff2e63'], [1, '#b0003a']]);
            g.fill();
            noShade(g);
            g.fillStyle = 'rgba(255,255,255,.7)';
            ell(g, e.x - 14, e.y - 10, 7, 4, -0.6);
            g.fill();
        }
    };

    D.starEyes = (g, F, o, t) => {
        for (const [e, s] of [[F.eyeL, -1], [F.eyeR, 1]]) {
            star(g, e.x, e.y + 1, 40, 5, 0.48, -Math.PI / 2 + s * t * 1.2);
            shade(g, F, 0.3, 6, 2);
            g.fillStyle = rad(g, e.x - 10, e.y - 10, 2, 44, [[0, '#fff6b0'], [0.6, '#ffc61a'], [1, '#e08a00']]);
            g.fill();
            noShade(g);
            g.lineWidth = 3;
            g.lineJoin = 'round';
            g.strokeStyle = '#b86b00';
            g.stroke();
        }
    };

    /**
     * Googly eyes: the pupils fall with gravity and swing when the head moves. The head's speed is
     * the tracker's smoothed one (F.vel, pixels a second): worked out from two noisy positions a
     * frame apart, it made the pupils shiver on a still face, and more so at a higher frame rate.
     */
    D.googly = (g, F, o, t, st) => {
        const dt = clamp(F.dt || 1 / 30, 0.005, 0.1), cr = Math.cos(F.rot), sr = Math.sin(F.rot), v = F.vel;
        const vx = v ? v.cx / F.s : 0, vy = v ? v.cy / F.s : 0;
        const lvx = vx * cr + vy * sr, lvy = -vx * sr + vy * cr;
        st.p = st.p || [{ x: 0, y: 8, vx: 0, vy: 0 }, { x: 0, y: 8, vx: 0, vy: 0 }];
        const R = 34, pr = 15, lim = R - pr - 2, damp = Math.pow(0.9, dt * 30); // the same drag a second at any frame rate
        [F.eyeL, F.eyeR].forEach((e, i) => {
            const p = st.p[i];
            // the head speeding up leaves the pupil behind by that much
            const kx = clamp(lvx - (p.hx || 0), -300, 300), ky = clamp(lvy - (p.hy || 0), -300, 300);
            p.hx = lvx;
            p.hy = lvy;
            p.vx = (p.vx + sr * 900 * dt - kx * 0.6) * damp;
            p.vy = (p.vy + cr * 900 * dt - ky * 0.6) * damp;
            p.x += p.vx * dt;
            p.y += p.vy * dt;
            const d = Math.hypot(p.x, p.y);
            if (d > lim) {
                const nx = p.x / d, ny = p.y / d, vn = p.vx * nx + p.vy * ny;
                p.x = nx * lim;
                p.y = ny * lim;
                if (vn > 0) {
                    p.vx -= 1.6 * vn * nx;
                    p.vy -= 1.6 * vn * ny;
                }
            }
            circ(g, e.x, e.y, R);
            shade(g, F, 0.3, 6, 2);
            g.fillStyle = '#fff';
            g.fill();
            noShade(g);
            g.lineWidth = 3;
            g.strokeStyle = '#222';
            g.stroke();
            circ(g, e.x + p.x, e.y + p.y, pr);
            g.fillStyle = '#111';
            g.fill();
            circ(g, e.x + p.x - 4, e.y + p.y - 5, 4);
            g.fillStyle = '#fff';
            g.fill();
        });
    };

    // (parts that fade their own bits multiply the opacity they are given, A: setting it outright
    // undid the fade as they arrive, leave, or as a face goes out of sight)
    D.floatHearts = (g, F, o, t) => {
        const h = head(F), cols = ['#ff2e63', '#ff6b9a', '#ff9ec4', '#e01e5a'], A = g.globalAlpha;
        for (let i = 0; i < 12; i++) {
            const s = i % 2 ? 1 : -1, ph = (t * 0.32 + hash(i)) % 1;
            const x = h.x + s * (112 + hash(i + 3) * 90) + Math.sin(ph * 7 + i) * 16, y = 170 - ph * 520;
            g.globalAlpha = A * Math.sin(ph * Math.PI) * 0.95;
            heart(g, x, y, 30 + hash(i + 5) * 28);
            g.fillStyle = cols[i % 4];
            g.fill();
        }
        g.globalAlpha = A;
    };

    D.dizzy = (g, F, o, t) => {
        const h = head(F), list = [];
        for (let i = 0; i < 5; i++) {
            const a = t * 3 + (i * TAU) / 5;
            list.push({ a, x: h.x + Math.cos(a) * 118, y: h.y - 34 + Math.sin(a) * 26, z: Math.sin(a) });
        }
        list.sort((p, q) => p.z - q.z).forEach((p) => {
            star(g, p.x, p.y, 22 * (0.75 + 0.3 * p.z), 5, 0.48, p.a);
            g.fillStyle = '#ffd60a';
            g.fill();
            g.lineWidth = 2.5;
            g.lineJoin = 'round';
            g.strokeStyle = '#d98e04';
            g.stroke();
        });
    };

    D.rainCloud = (g, F, o, t) => {
        const h = head(F), cx = h.x, cy = h.y - 120, flash = t % 5 < 0.14, A = g.globalAlpha;
        g.strokeStyle = 'rgba(120,180,255,.85)';
        g.lineWidth = 3;
        g.lineCap = 'round';
        for (let i = 0; i < 16; i++) {
            const ph = (t * 1.6 + hash(i)) % 1, x = cx - 90 + hash(i + 2) * 180, y = cy + 30 + ph * 230;
            g.globalAlpha = A * (1 - ph);
            g.beginPath();
            g.moveTo(x, y);
            g.lineTo(x - 3, y + 16);
            g.stroke();
        }
        g.globalAlpha = A;
        if (flash) {
            g.beginPath();
            g.moveTo(cx + 10, cy + 20);
            g.lineTo(cx - 12, cy + 70);
            g.lineTo(cx + 6, cy + 70);
            g.lineTo(cx - 14, cy + 120);
            g.lineTo(cx + 26, cy + 58);
            g.lineTo(cx + 8, cy + 58);
            g.lineTo(cx + 24, cy + 20);
            g.closePath();
            g.fillStyle = '#ffe14d';
            g.fill();
        }
        cloud(g, cx, cy, 1, flash ? '#d9dde6' : '#8d97a8');
    };

    D.music = (g, F, o, t) => {
        const h = head(F), cols = ['#ff4d6d', '#4cc9f0', '#ffd60a', '#80ed99', '#c77dff'];
        for (let i = 0; i < 8; i++) {
            const s = i % 2 ? 1 : -1, ph = (t * 0.4 + hash(i)) % 1;
            g.save();
            g.globalAlpha *= Math.sin(ph * Math.PI);
            g.translate(h.x + s * (110 + ph * 70 + Math.sin(ph * 9 + i) * 10), h.y + 60 - ph * 260);
            g.rotate(Math.sin(ph * 6 + i) * 0.3);
            note(g, i % 2, cols[i % 5]);
            g.restore();
        }
    };

    D.sleepy = (g, F, o, t) => {
        const h = head(F);
        for (let i = 0; i < 3; i++) {
            const ph = (t * 0.35 + i / 3) % 1, k = 0.6 + ph * 0.9;
            g.save();
            g.globalAlpha *= Math.sin(ph * Math.PI);
            g.translate(h.x + 90 + ph * 90 + Math.sin(ph * 6) * 10, h.y - 10 - ph * 180);
            g.scale(k, k);
            g.beginPath();
            g.moveTo(-14, -14);
            g.lineTo(14, -14);
            g.lineTo(-14, 14);
            g.lineTo(14, 14);
            g.lineJoin = 'round';
            g.lineCap = 'round';
            g.strokeStyle = '#1e3a8a';
            g.lineWidth = 11;
            g.stroke();
            g.strokeStyle = '#a5c8ff';
            g.lineWidth = 6;
            g.stroke();
            g.restore();
        }
    };

    D.onFire = (g, F, o, t) => {
        const h = head(F), y = h.y + 6;
        g.globalCompositeOperation = 'lighter';
        for (let i = 0; i < 7; i++) {
            const x = h.x - 96 + i * 32, hgt = 80 + 50 * Math.abs(Math.sin(t * 7 + i * 1.7)) + (i === 3 ? 40 : 0), w = 34;
            g.beginPath();
            g.moveTo(x - w, y);
            g.quadraticCurveTo(x - w * 0.9, y - hgt * 0.5, x + Math.sin(t * 9 + i) * 10, y - hgt);
            g.quadraticCurveTo(x + w * 0.9, y - hgt * 0.5, x + w, y);
            g.closePath();
            g.fillStyle = lin(g, 0, y, 0, y - hgt, [[0, 'rgba(255,240,150,0)'], [0.14, 'rgba(255,240,150,.85)'], [0.45, 'rgba(255,150,30,.75)'], [1, 'rgba(230,40,0,0)']]);
            g.fill();
        }
    };

    D.rainbow = (g, F, o, t) => {
        const k = clamp((F.open - 0.12) / 0.4, 0, 1);
        if (k <= 0) return;
        const m = mid(F.mouthT, F.mouthB), cols = ['#ff004d', '#ff8a00', '#ffe600', '#00c853', '#0091ff', '#8e24ff'];
        const w = (F.mouthR.x - F.mouthL.x) * 0.36 * (0.5 + 0.5 * k), wob = Math.sin(t * 6) * 16, A = g.globalAlpha;
        g.globalAlpha = A * 0.9 * k;
        for (let i = 0; i < 6; i++) {
            const x0 = m.x - w + (2 * w * i) / 6, x1 = x0 + (2 * w) / 6;
            g.beginPath();
            g.moveTo(x0, m.y);
            g.bezierCurveTo(x0, m.y + 120, (x0 - m.x) * 2.6 + m.x + wob, m.y + 260, (x0 - m.x) * 4.2 + m.x, m.y + 900);
            g.lineTo((x1 - m.x) * 4.2 + m.x, m.y + 900);
            g.bezierCurveTo((x1 - m.x) * 2.6 + m.x + wob, m.y + 260, x1, m.y + 120, x1, m.y);
            g.closePath();
            g.fillStyle = cols[i];
            g.fill();
        }
        g.globalAlpha = A;
    };

    D.lightbulb = (g, F, o, t) => {
        const h = head(F), x = h.x, y = h.y - 120 + Math.sin(t * 2) * 5;
        const on = 0.6 + 0.4 * Math.max(Math.sin(t * 3), F.open > 0.3 ? 1 : 0);
        g.save();
        g.globalCompositeOperation = 'lighter';
        circ(g, x, y, 90);
        g.fillStyle = rad(g, x, y, 10, 90, [[0, 'rgba(255,230,120,' + 0.55 * on + ')'], [1, 'rgba(255,200,60,0)']]);
        g.fill();
        g.restore();
        g.strokeStyle = 'rgba(255,214,60,' + on + ')';
        g.lineWidth = 5;
        g.lineCap = 'round';
        for (let i = 0; i < 7; i++) {
            const a = -Math.PI + ((i + 0.5) * Math.PI) / 7;
            g.beginPath();
            g.moveTo(x + Math.cos(a) * 50, y + Math.sin(a) * 50);
            g.lineTo(x + Math.cos(a) * 68, y + Math.sin(a) * 68);
            g.stroke();
        }
        circ(g, x, y, 34);
        g.fillStyle = rad(g, x - 10, y - 12, 4, 40, [[0, '#fffbe0'], [0.6, '#ffe066'], [1, '#f4b400']]);
        g.fill();
        g.fillStyle = '#ffd43b';
        g.fillRect(x - 14, y + 24, 28, 16);
        g.fillStyle = '#9aa3b2';
        rrect(g, x - 14, y + 40, 28, 18, 4);
        g.fill();
        g.strokeStyle = '#6b7385';
        g.lineWidth = 2;
        for (const k of [46, 52]) {
            g.beginPath();
            g.moveTo(x - 14, y + k);
            g.lineTo(x + 14, y + k);
            g.stroke();
        }
        g.strokeStyle = 'rgba(200,120,0,.7)';
        g.lineWidth = 2.5;
        g.beginPath();
        g.moveTo(x - 8, y + 24);
        g.lineTo(x - 4, y + 2);
        g.lineTo(x, y + 10);
        g.lineTo(x + 4, y + 2);
        g.lineTo(x + 8, y + 24);
        g.stroke();
    };

    D.bubbleGum = (g, F, o, t) => {
        const T = 3.4, ph = (t % T) / T, m = mid(F.lipTop, F.lipBottom);
        if (ph < 0.82) {
            const r = 8 + 92 * Math.pow(ph / 0.82, 1.4), y = m.y - r * 0.15;
            circ(g, m.x, y, r);
            g.fillStyle = rad(g, m.x - r * 0.35, y - r * 0.4, r * 0.05, r, [[0, 'rgba(255,220,235,.95)'], [0.6, 'rgba(255,120,180,.9)'], [1, 'rgba(230,70,140,.92)']]);
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.6)';
            ell(g, m.x - r * 0.4, y - r * 0.45, r * 0.18, r * 0.1, -0.6);
            g.fill();
        } else {
            const k = (ph - 0.82) / 0.18;
            g.fillStyle = 'rgba(240,90,160,' + (1 - k) + ')';
            for (let i = 0; i < 10; i++) {
                const a = (i * TAU) / 10, r = 30 + k * 110;
                ell(g, m.x + Math.cos(a) * r, m.y + Math.sin(a) * r * 0.8, 12 * (1 - k) + 3, 7 * (1 - k) + 2, a);
                g.fill();
            }
            ell(g, m.x, m.y + 4, 30, 12);
            g.fill();
        }
    };

    // ------------------------------------------------------------------
    // Screen parts: S.name(g, W, H, seconds, k) over the whole picture (k: 1 at 720p)
    // ------------------------------------------------------------------

    const S = {};

    S.snow = (g, W, H, t, k) => {
        const A = g.globalAlpha; // the fade-in it is given
        g.fillStyle = '#fff';
        for (let i = 0; i < 90; i++) {
            const sp = 0.04 + hash(i + 1) * 0.07, y = ((hash(i + 2) + t * sp) % 1) * (H + 20) - 10;
            const x = (((hash(i + 3) * W + Math.sin(t * 0.8 + i) * 18 * k) % W) + W) % W;
            g.globalAlpha = A * (0.55 + hash(i + 5) * 0.45);
            circ(g, x, y, (1.4 + hash(i + 4) * 3.2) * k);
            g.fill();
            g.strokeStyle = 'rgba(110,130,160,.45)';
            g.lineWidth = 0.8 * k;
            g.stroke();
        }
        g.globalAlpha = A * 0.95;
        g.strokeStyle = '#fff';
        g.shadowColor = 'rgba(60,80,110,.5)';
        g.shadowBlur = 2 * k;
        g.lineWidth = 1.8 * k;
        g.lineCap = 'round';
        for (let i = 0; i < 10; i++) {
            const y = ((hash(i + 50) + t * 0.05) % 1) * (H + 40) - 20, x = hash(i + 51) * W, r = (7 + hash(i + 52) * 6) * k, a = t * 0.6 + i;
            g.beginPath();
            for (let j = 0; j < 3; j++) {
                const b = a + (j * Math.PI) / 3;
                g.moveTo(x - Math.cos(b) * r, y - Math.sin(b) * r);
                g.lineTo(x + Math.cos(b) * r, y + Math.sin(b) * r);
            }
            g.stroke();
        }
        g.globalAlpha = A;
    };

    S.confetti = (g, W, H, t, k) => {
        const cols = ['#ff4d6d', '#ffd60a', '#3a86ff', '#06d6a0', '#ff8fab', '#8338ec', '#fb5607'];
        for (let i = 0; i < 110; i++) {
            const sp = 0.08 + hash(i + 1) * 0.1, y = ((hash(i + 2) + t * sp) % 1) * (H + 30) - 15;
            const x = (((hash(i + 3) * W + Math.sin(t * 1.3 + i) * 26 * k) % W) + W) % W;
            g.save();
            g.translate(x, y);
            g.rotate(t * (1 + hash(i + 4) * 3) + i);
            g.scale(Math.cos(t * (3 + hash(i + 5) * 4) + i), 1);
            g.fillStyle = cols[i % cols.length];
            g.fillRect(-5 * k, -3 * k, 10 * k, 6 * k);
            g.restore();
        }
    };

    S.lights = (g, W, H, t, k) => {
        const n = 3, cols = ['#ff3b3b', '#ffd60a', '#2ecc71', '#3a86ff', '#ff8fd8'], sag = 46 * k;
        const pt = (u) => {
            const seg = Math.min(n - 1, Math.floor(u * n)), f = u * n - seg;
            return { x: u * W, y: 6 * k + Math.sin(f * Math.PI) * sag };
        };
        g.strokeStyle = '#1f3d1f';
        g.lineWidth = 2.5 * k;
        g.beginPath();
        for (let i = 0; i <= 90; i++) {
            const p = pt(i / 90);
            if (i) g.lineTo(p.x, p.y);
            else g.moveTo(p.x, p.y);
        }
        g.stroke();
        const count = 24;
        for (let i = 0; i < count; i++) {
            const p = pt((i + 0.5) / count), on = (Math.floor(t * 2) + i) % 3 !== 0, c = cols[i % cols.length];
            g.save();
            g.translate(p.x, p.y + 3 * k);
            g.rotate(Math.sin(i * 1.9) * 0.3);
            if (on) {
                g.save();
                g.globalCompositeOperation = 'lighter';
                g.globalAlpha *= 0.55;
                circ(g, 0, 12 * k, 22 * k);
                g.fillStyle = rad(g, 0, 12 * k, 1, 22 * k, [[0, c], [1, 'rgba(0,0,0,0)']]);
                g.fill();
                g.restore();
            }
            g.fillStyle = '#2a3a2a';
            g.fillRect(-3.5 * k, -2 * k, 7 * k, 6 * k);
            ell(g, 0, 12 * k, 6.5 * k, 10 * k);
            g.fillStyle = on ? c : tone(c, 0.45);
            g.fill();
            g.fillStyle = 'rgba(255,255,255,.55)';
            ell(g, -2 * k, 8 * k, 2 * k, 3.5 * k);
            g.fill();
            g.restore();
        }
    };

    function parol(g, x, y, r, t, seed) {
        g.save();
        g.translate(x, y + Math.sin(t * 1.2 + seed) * r * 0.03);
        g.rotate(Math.sin(t * 0.9 + seed) * 0.05);
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.lineWidth = Math.max(1, r * 0.02);
        g.beginPath();
        g.moveTo(0, -r);
        g.lineTo(0, -r - 2000);
        g.stroke();
        for (const s of [-1, 1]) {
            g.save();
            g.translate(s * r * 0.36, r * 0.5);
            g.strokeStyle = s < 0 ? '#ffd60a' : '#ff3b3b';
            g.lineWidth = r * 0.08;
            g.lineCap = 'round';
            g.beginPath();
            g.moveTo(0, 0);
            for (let i = 1; i <= 12; i++) g.lineTo(Math.sin(i * 0.8 + t * 3 + s) * r * 0.06, i * r * 0.07);
            g.stroke();
            g.restore();
        }
        g.save();
        g.globalCompositeOperation = 'lighter';
        circ(g, 0, 0, r * 1.6);
        g.fillStyle = rad(g, 0, 0, r * 0.2, r * 1.6, [[0, 'rgba(255,200,80,.35)'], [1, 'rgba(255,120,0,0)']]);
        g.fill();
        g.restore();
        star(g, 0, 0, r, 5, 0.45, -Math.PI / 2);
        g.fillStyle = rad(g, 0, 0, r * 0.1, r, [[0, '#fff3b0'], [0.5, '#ff9f1c'], [1, '#d62828']]);
        g.fill();
        g.lineWidth = r * 0.05;
        g.strokeStyle = '#fff1c1';
        g.stroke();
        star(g, 0, 0, r * 0.5, 5, 0.45, -Math.PI / 2);
        g.fillStyle = '#ffe14d';
        g.fill();
        for (let i = 0; i < 14; i++) {
            const a = (i * TAU) / 14, on = (Math.floor(t * 3) + i) % 2;
            circ(g, Math.cos(a) * r * 1.12, Math.sin(a) * r * 1.12, r * 0.055);
            g.fillStyle = on ? (i % 3 ? '#fffbe0' : '#7cf') : 'rgba(255,255,255,.3)';
            g.fill();
        }
        g.restore();
    }
    S.parol = (g, W, H, t) => {
        parol(g, W * 0.86, H * 0.22, H * 0.12, t, 0);
        parol(g, W * 0.13, H * 0.16, H * 0.075, t, 2);
    };

    S.fiesta = (g, W, H, t, k) => {
        const cols = ['#e63946', '#ffd60a', '#3a86ff', '#06d6a0', '#ff8fab', '#fb5607', '#ffffff', '#8338ec'];
        for (const [row, y0, sag, n] of [[0, 4, 40, 18], [1, 30, 56, 16]]) {
            const pt = (u) => ({ x: -10 + u * (W + 20), y: (y0 + Math.sin(u * Math.PI) * sag) * k });
            g.strokeStyle = 'rgba(255,255,255,.8)';
            g.lineWidth = 1.5 * k;
            g.beginPath();
            for (let i = 0; i <= 60; i++) {
                const p = pt(i / 60);
                if (i) g.lineTo(p.x, p.y);
                else g.moveTo(p.x, p.y);
            }
            g.stroke();
            for (let i = 0; i < n; i++) {
                const p = pt((i + 0.5) / n), w = 13 * k, h = 34 * k;
                g.save();
                g.translate(p.x, p.y);
                g.rotate(Math.sin(t * 2.6 + i * 0.9 + row) * 0.12);
                g.beginPath();
                g.moveTo(-w, 0);
                g.lineTo(w, 0);
                g.lineTo(0, h);
                g.closePath();
                g.fillStyle = cols[(i + row * 3) % cols.length];
                g.fill();
                g.beginPath();
                g.moveTo(0, 0);
                g.lineTo(w, 0);
                g.lineTo(0, h);
                g.closePath();
                g.fillStyle = 'rgba(0,0,0,.12)';
                g.fill();
                g.restore();
            }
        }
    };

    S.fireworks = (g, W, H, t, k) => {
        const cols = ['#ff4d6d', '#ffd60a', '#4cc9f0', '#80ed99', '#c77dff', '#ff9f1c'], A = g.globalAlpha;
        g.globalCompositeOperation = 'lighter';
        for (let j = 0; j < 3; j++) {
            const T = 2.6, tt = t + j * 0.9, cyc = Math.floor(tt / T), ph = (tt % T) / T;
            const seed = cyc * 7 + j * 31, x = W * (0.15 + hash(seed) * 0.7), y = H * (0.12 + hash(seed + 1) * 0.28);
            if (ph < 0.25) {
                const q = ph / 0.25;
                circ(g, x, lerp(H, y, 1 - Math.pow(1 - q, 2)), 3 * k);
                g.fillStyle = '#fff3c4';
                g.fill();
                continue;
            }
            const p = (ph - 0.25) / 0.75, R = (60 + hash(seed + 3) * 60) * k * Math.pow(p, 0.5) * 2.2;
            g.globalAlpha = A * (1 - p);
            g.fillStyle = cols[Math.floor(hash(seed + 2) * cols.length)];
            for (let i = 0; i < 36; i++) {
                const a = (i * TAU) / 36;
                circ(g, x + Math.cos(a) * R, y + Math.sin(a) * R + p * p * 60 * k, 3.2 * k * (1 - p * 0.5));
                g.fill();
            }
            g.globalAlpha = A;
        }
    };

    // ------------------------------------------------------------------
    // Looks: a colour grade (CSS filter, applied while the camera is drawn) and a finish on top
    // ------------------------------------------------------------------

    const LOOK = {
        noir: { css: 'grayscale(1) contrast(1.2) brightness(1.03)', vignette: 0.45 },
        vintage: { css: 'sepia(.55) saturate(.85) contrast(1.06) brightness(1.04)', vignette: 0.4, grain: 0.16 },
        warm: { css: 'sepia(.2) saturate(1.28) brightness(1.04) hue-rotate(-6deg)', tint: 'rgba(255,150,60,.08)' },
        cool: { css: 'saturate(1.05) brightness(1.03) hue-rotate(10deg)', tint: 'rgba(60,140,255,.12)' },
        vivid: { css: 'saturate(1.6) contrast(1.12)' },
        dreamy: { css: 'brightness(1.07) saturate(1.15) contrast(.94)', glow: 0.4, tint: 'rgba(255,170,220,.08)' },
        retro: { css: 'saturate(1.3) contrast(1.15)', scan: 0.22, vignette: 0.55, roll: true },
        pixel: { pixel: true },
    };

    function post(g, src, W, H, L, t, R, k) {
        if (L.pixel) {
            const b = Math.max(4, Math.round(W / 96)), c = R.canvas('px', Math.max(1, Math.round(W / b)), Math.max(1, Math.round(H / b)));
            c.g.drawImage(src, 0, 0, c.c.width, c.c.height);
            g.save();
            g.imageSmoothingEnabled = false;
            g.drawImage(c.c, 0, 0, W, H);
            g.restore();
        }
        if (L.glow) {
            const c = R.canvas('glow', Math.max(1, W >> 2), Math.max(1, H >> 2));
            c.g.drawImage(src, 0, 0, c.c.width, c.c.height);
            g.save();
            g.globalCompositeOperation = 'screen';
            g.globalAlpha = L.glow;
            g.drawImage(c.c, 0, 0, W, H);
            g.restore();
        }
        if (L.tint) {
            g.save();
            g.fillStyle = L.tint;
            g.fillRect(0, 0, W, H);
            g.restore();
        }
        if (L.scan) {
            const c = R.canvas('scan', 1, 3);
            if (!c.ready) {
                c.g.fillStyle = '#000';
                c.g.fillRect(0, 2, 1, 1);
                c.ready = true;
            }
            g.save();
            g.globalAlpha = L.scan;
            g.fillStyle = g.createPattern(c.c, 'repeat');
            g.fillRect(0, 0, W, H);
            g.restore();
            if (L.roll) {
                const y = ((t * 0.18) % 1) * H * 1.3 - H * 0.15, hh = 40 * k;
                g.save();
                g.fillStyle = lin(g, 0, y - hh, 0, y + hh, [[0, 'rgba(255,255,255,0)'], [0.5, 'rgba(255,255,255,.08)'], [1, 'rgba(255,255,255,0)']]);
                g.fillRect(0, y - hh, W, hh * 2);
                g.restore();
            }
        }
        if (L.grain) {
            const c = R.canvas('grain', 128, 128);
            if (!c.ready) {
                const d = c.g.createImageData(128, 128);
                for (let i = 0; i < d.data.length; i += 4) {
                    const v = Math.random() * 255;
                    d.data[i] = d.data[i + 1] = d.data[i + 2] = v;
                    d.data[i + 3] = 255;
                }
                c.g.putImageData(d, 0, 0);
                c.ready = true;
            }
            const f = Math.floor(t * 24);
            g.save();
            g.globalAlpha = L.grain;
            g.globalCompositeOperation = 'overlay';
            g.translate(-hash(f) * 128, -hash(f + 1) * 128);
            g.fillStyle = g.createPattern(c.c, 'repeat');
            g.fillRect(0, 0, W + 128, H + 128);
            g.restore();
        }
        if (L.vignette) {
            const r = Math.hypot(W, H) / 2;
            g.save();
            g.fillStyle = rad(g, W / 2, H / 2, r * 0.45, r, [[0, 'rgba(0,0,0,0)'], [1, 'rgba(0,0,0,' + L.vignette + ')']]);
            g.fillRect(0, 0, W, H);
            g.restore();
        }
    }

    // ------------------------------------------------------------------
    // The 120 filters
    // ------------------------------------------------------------------

    const CATS = [
        { key: 'hats', label: 'Hats' },
        { key: 'christmas', label: 'Christmas' },
        { key: 'occasions', label: 'Occasions' },
        { key: 'animals', label: 'Animals' },
        { key: 'glasses', label: 'Glasses' },
        { key: 'face', label: 'Face' },
        { key: 'fun', label: 'Fun' },
        { key: 'looks', label: 'Looks' },
    ];

    // [key, label, group, face parts, screen parts, look, extra]; a part is 'name' or ['name', options].
    // extra: demoOpen (how open the tile's mouth is), hint (a note when it is picked), frame (the tile's FRAME)
    const LIST = [
        ['party-hat', 'Party hat', 'hats', ['partyHat']],
        ['crown', 'Crown', 'hats', ['crown']],
        ['tiara', 'Tiara', 'hats', ['tiara']],
        ['top-hat', 'Top hat', 'hats', ['topHat']],
        ['cowboy', 'Cowboy hat', 'hats', ['cowboy']],
        ['beanie', 'Beanie', 'hats', ['beanie']],
        ['witch', 'Witch hat', 'hats', ['witch']],
        ['wizard', 'Wizard hat', 'hats', ['wizard']],
        ['grad-cap', 'Grad cap', 'hats', ['gradCap']],
        ['chef', 'Chef’s hat', 'hats', ['chef']],
        ['cap', 'Baseball cap', 'hats', ['cap']],
        ['pirate', 'Pirate', 'hats', ['eyePatch', 'pirateHat']],
        ['viking', 'Viking helmet', 'hats', ['viking']],
        ['salakot', 'Salakot', 'hats', ['salakot']],
        ['sun-hat', 'Sun hat', 'hats', ['sunHat']],
        ['beret', 'Beret', 'hats', ['beret']],
        ['flower-crown', 'Flower crown', 'hats', ['flowerCrown']],
        ['halo', 'Halo', 'hats', ['halo']],
        ['devil', 'Devil horns', 'hats', ['devilHorns']],
        ['propeller', 'Propeller cap', 'hats', ['propeller']],
        ['hard-hat', 'Hard hat', 'hats', ['hardHat']],
        ['headphones', 'Headphones', 'hats', ['headphones']],
        ['bow', 'Big bow', 'hats', ['bow']],
        ['astronaut', 'Astronaut', 'hats', ['astronaut']],

        ['santa-hat', 'Santa hat', 'christmas', ['santaHat']],
        ['santa', 'Santa', 'christmas', [['beard', { c1: '#f4f4f4' }], ['blush', { lines: false }], 'santaHat']],
        ['elf', 'Elf', 'christmas', ['elfEars', 'elfHat']],
        ['reindeer', 'Reindeer', 'christmas', ['antlers', ['clownNose', { glow: true, pulse: true }]]],
        ['reindeer-band', 'Reindeer band', 'christmas', ['reindeerBand']],
        ['tree-hat', 'Tree hat', 'christmas', ['treeHat']],
        ['xmas-beanie', 'Festive beanie', 'christmas', ['xmasBeanie']],
        ['holly-crown', 'Holly crown', 'christmas', ['hollyCrown']],
        ['gift-bow', 'Gift bow', 'christmas', ['giftBow']],
        ['snowman', 'Snowman', 'christmas', [['topHat', { holly: true }], 'carrotNose', ['blush', { lines: false }]]],
        ['mistletoe', 'Mistletoe', 'christmas', ['mistletoe']],
        ['xmas-boppers', 'Tree boppers', 'christmas', [['boppers', { kind: 'tree' }]], null, null, { hint: 'Shake your head!' }],
        ['snow', 'Snowfall', 'christmas', null, ['snow']],
        ['christmas-lights', 'Christmas lights', 'christmas', null, ['lights']],
        ['parol', 'Parol', 'christmas', null, ['parol']],

        ['ny-hat', 'New Year hat', 'occasions', ['nyHat'], null, null, { hint: 'You see yourself as in a mirror, so the year reads backwards to you. Everyone else sees it the right way.' }],
        ['ny-glasses', partyYear() + ' glasses', 'occasions', ['yearGlasses'], null, null, { frame: [420, 0.56], hint: 'You see yourself as in a mirror, so the year reads backwards to you. Everyone else sees it the right way.' }],
        ['ny-tiara', 'New Year tiara', 'occasions', ['nyTiara'], null, null, { hint: 'You see yourself as in a mirror, so the year reads backwards to you. Everyone else sees it the right way.' }],
        ['party-horn', 'Party horn', 'occasions', [['partyHat', { c1: '#1d1d2b', c2: '#e0b02c', c3: '#f7cf4f' }], 'partyHorn'], null, null, { demoOpen: 0.8, hint: 'Open your mouth to blow the party horn.' }],
        ['fireworks', 'Fireworks', 'occasions', null, ['fireworks']],
        ['confetti', 'Confetti', 'occasions', null, ['confetti']],
        ['lanterns', 'Lunar New Year', 'occasions', ['lanterns']],
        ['heart-boppers', 'Heart boppers', 'occasions', [['boppers', { kind: 'heart' }]], null, null, { hint: 'Shake your head!' }],
        ['leprechaun', 'Leprechaun', 'occasions', ['leprechaun']],
        ['easter-bonnet', 'Easter bonnet', 'occasions', ['easterBonnet']],
        ['birthday-cake', 'Birthday cake', 'occasions', ['cakeHat']],
        ['pumpkin', 'Pumpkin head', 'occasions', ['pumpkinHat']],
        ['festival', 'Feathers', 'occasions', ['feathers']],
        ['fiesta', 'Fiesta', 'occasions', null, ['fiesta']],

        ['cat', 'Cat', 'animals', ['catEars', 'catNose', 'whiskers']],
        ['dog', 'Puppy', 'animals', ['dogEars', 'tongue', 'blackNose'], null, null, { demoOpen: 0.7, hint: 'Open your mouth to stick your tongue out.' }],
        ['bunny', 'Bunny', 'animals', ['bunnyEars', ['catNose', { c1: '#ff9eb8' }], 'buckTeeth', ['whiskers', { c1: 'rgba(80,80,80,.7)' }]]],
        ['bear', 'Bear', 'animals', [['roundEars', { c1: '#7a4b2a', c2: '#d9a46c' }], ['blackNose', { c1: '#3b2414', c2: '#7a4b2a' }]]],
        ['panda', 'Panda', 'animals', [['roundEars', { c1: '#1b1b1f', r: 32 }], 'pandaPatches', 'blackNose']],
        ['fox', 'Fox', 'animals', ['foxEars', ['blackNose', { r: 0.75 }], 'whiskers']],
        ['tiger', 'Tiger', 'animals', [['roundEars', { c1: '#f08a24', c2: '#fff3e0', r: 30 }], 'tigerStripes', ['catNose', { c1: '#c96b5c' }], 'whiskers']],
        ['koala', 'Koala', 'animals', [['roundEars', { c1: '#a7adb6', c2: '#efe3e6', r: 48, spread: 122, y: 0, fluffy: true }], 'koalaNose']],
        ['mouse', 'Mouse', 'animals', [['roundEars', { c1: '#9aa0a8', c2: '#ffb3c7', r: 46, spread: 98, y: -8 }], 'catNose', 'whiskers']],
        ['pig', 'Piglet', 'animals', ['pigEars', 'snout']],
        ['frog', 'Frog', 'animals', ['frogEyes', 'frogCheeks']],
        ['fawn', 'Fawn', 'animals', ['fawnEars', 'spots', ['blackNose', { c1: '#3b2414', c2: '#6b4a30', r: 0.8 }]]],
        ['lion', 'Lion', 'animals', ['mane', ['roundEars', { c1: '#c9772a', c2: '#f2c48d', r: 28, spread: 132, y: -80 }], ['catNose', { c1: '#5a3a22' }], 'whiskers']],
        ['butterfly', 'Butterfly', 'animals', ['butterfly']],
        ['duck', 'Duck', 'animals', ['duckBill']],

        ['round-glasses', 'Round glasses', 'glasses', ['roundGlasses']],
        ['aviators', 'Aviators', 'glasses', ['aviators']],
        ['heart-glasses', 'Heart glasses', 'glasses', ['heartGlasses']],
        ['star-glasses', 'Star glasses', 'glasses', ['starGlasses']],
        ['shutter-shades', 'Shutter shades', 'glasses', ['shutterShades']],
        ['pixel-shades', 'Pixel shades', 'glasses', ['pixelShades']],
        ['3d-glasses', '3D glasses', 'glasses', ['glasses3d']],
        ['nerd-glasses', 'Nerd glasses', 'glasses', ['nerdGlasses']],
        ['cat-eye', 'Cat-eye glasses', 'glasses', ['catEye']],
        ['monocle', 'Monocle', 'glasses', ['monocle']],
        ['ski-goggles', 'Ski goggles', 'glasses', ['skiGoggles']],
        ['vr', 'VR headset', 'glasses', ['vr']],
        ['rainbow-shades', 'Rainbow shades', 'glasses', ['rainbowShades']],
        ['disguise', 'Disguise', 'glasses', ['disguise']],

        ['mustache', 'Mustache', 'face', ['mustache']],
        ['curly-mustache', 'Curly mustache', 'face', [['mustache', { curl: true, c1: '#1f1410' }]]],
        ['beard', 'Beard', 'face', ['beard']],
        ['goatee', 'Goatee', 'face', ['goatee']],
        ['clown-nose', 'Clown nose', 'face', ['clownNose']],
        ['blush', 'Blush', 'face', ['blush']],
        ['freckles', 'Freckles', 'face', ['freckles']],
        ['red-lips', 'Red lips', 'face', ['lips']],
        ['fangs', 'Vampire fangs', 'face', ['fangs'], null, null, { demoOpen: 0.5 }],
        ['ph-flag', 'Flag face paint', 'face', ['phFlag']],
        ['butterfly-paint', 'Butterfly paint', 'face', ['butterflyPaint']],
        ['hero-mask', 'Hero mask', 'face', ['heroMask']],
        ['masquerade', 'Masquerade', 'face', ['masquerade']],
        ['tears', 'Happy tears', 'face', ['tears']],
        ['ninja', 'Ninja', 'face', ['ninja']],
        ['clown', 'Clown', 'face', ['clownHair', ['blush', { lines: false, c1: 'rgba(255,40,60,.55)' }], 'clownNose']],
        ['glitter', 'Glitter', 'face', ['glitter']],

        ['laser-eyes', 'Laser eyes', 'fun', ['laserEyes']],
        ['heart-eyes', 'Heart eyes', 'fun', ['heartEyes']],
        ['star-eyes', 'Star eyes', 'fun', ['starEyes']],
        ['googly-eyes', 'Googly eyes', 'fun', ['googly'], null, null, { hint: 'Shake your head!' }],
        ['hearts', 'Floating hearts', 'fun', ['floatHearts']],
        ['dizzy', 'Dizzy stars', 'fun', ['dizzy']],
        ['rain-cloud', 'Rain cloud', 'fun', ['rainCloud']],
        ['music', 'Music notes', 'fun', ['music']],
        ['sleepy', 'Sleepy', 'fun', ['sleepy']],
        ['on-fire', 'On fire', 'fun', ['onFire']],
        ['rainbow', 'Rainbow mouth', 'fun', ['rainbow'], null, null, { demoOpen: 0.8, hint: 'Open your mouth wide.' }],
        ['lightbulb', 'Bright idea', 'fun', ['lightbulb']],
        ['bubble-gum', 'Bubble gum', 'fun', ['bubbleGum']],


        ['noir', 'Noir', 'looks', null, null, 'noir'],
        ['vintage', 'Vintage', 'looks', null, null, 'vintage'],
        ['warm', 'Golden hour', 'looks', null, null, 'warm'],
        ['cool', 'Cool blue', 'looks', null, null, 'cool'],
        ['vivid', 'Vivid', 'looks', null, null, 'vivid'],
        ['dreamy', 'Dreamy', 'looks', null, null, 'dreamy'],
        ['retro-tv', 'Retro TV', 'looks', null, null, 'retro'],
        ['pixel', '8-bit', 'looks', null, null, 'pixel'],
    ];

    const parts = (list, reg) => (list || []).map((p) => (Array.isArray(p) ? [p[0], p[1] || {}] : [p, {}])).filter(([name]) => typeof reg[name] === 'function');
    const FILTERS = LIST.map(([key, label, cat, face, screen, look, extra]) => Object.assign({
        key, label, cat, face: parts(face, D), screen: parts(screen, S), look: look ? LOOK[look] : null,
    }, extra || {}));
    const BY = {};
    for (const f of FILTERS) BY[f.key] = f;

    // ------------------------------------------------------------------
    // Motion: parts arrive with a bounce (one after another), hats and ears
    // swing as the head moves, little sparkles twinkle, a burst of confetti
    // marks a new filter, and a wide-open mouth lets out a surprise
    // ------------------------------------------------------------------

    const easeOutBack = (p) => 1 + 2.70158 * Math.pow(p - 1, 3) + 1.70158 * Math.pow(p - 1, 2);
    const easeOutElastic = (p) => (p <= 0 ? 0 : p >= 1 ? 1 : Math.pow(2, -10 * p) * Math.sin((p * 10 - 0.75) * (TAU / 3)) + 1);
    function easeOutBounce(p) {
        const n = 7.5625, d = 2.75;
        if (p < 1 / d) return n * p * p;
        if (p < 2 / d) return n * (p -= 1.5 / d) * p + 0.75;
        if (p < 2.5 / d) return n * (p -= 2.25 / d) * p + 0.9375;
        return n * (p -= 2.625 / d) * p + 0.984375;
    }
    const names = (s) => new Set(s.split(' '));
    // how each part arrives: drop (hats fall on and bounce), sprout (ears and horns spring up),
    // slide (glasses come down onto the eyes), float (things above the head drift in),
    // paint (face paint fades on), pop (the rest grow from their spot with a wobble)
    const ARRIVE = {};
    for (const n of names('partyHat crown tiara topHat cowboy beanie santaHat witch wizard gradCap chef cap pirateHat viking salakot sunHat beret flowerCrown propeller hardHat headphones bow astronaut elfHat clownHair treeHat reindeerBand xmasBeanie hollyCrown giftBow nyHat nyTiara lanterns cakeHat easterBonnet pumpkinHat leprechaun')) ARRIVE[n] = 'drop';
    for (const n of names('catEars dogEars bunnyEars roundEars foxEars pigEars fawnEars elfEars antlers devilHorns frogEyes boppers feathers')) ARRIVE[n] = 'sprout';
    for (const n of names('roundGlasses aviators heartGlasses starGlasses shutterShades pixelShades glasses3d nerdGlasses catEye monocle skiGoggles vr rainbowShades disguise yearGlasses eyePatch heroMask masquerade heartEyes starEyes googly laserEyes')) ARRIVE[n] = 'slide';
    for (const n of names('halo mistletoe rainCloud lightbulb dizzy music sleepy floatHearts onFire butterfly')) ARRIVE[n] = 'float';
    for (const n of names('blush freckles lips phFlag butterflyPaint glitter tigerStripes pandaPatches spots tears frogCheeks ninja mane')) ARRIVE[n] = 'paint';
    const MOUTH = names('mustache beard goatee tongue buckTeeth fangs bubbleGum duckBill snout rainbow lips partyHorn');
    const ARRIVE_S = { drop: 0.8, sprout: 0.75, slide: 0.65, float: 0.8, paint: 0.55, pop: 0.6 };
    // each group's burst and sparkle colours
    const THEME = {
        hats: ['#ffd60a', '#fff3b0', '#ffffff', '#ffb703'], animals: ['#ff8fab', '#ffd6e0', '#ffe066', '#ffffff'],
        glasses: ['#7df9ff', '#ffffff', '#a0c4ff', '#ffd60a'], face: ['#ff4d6d', '#ff8fab', '#c77dff', '#ffffff'],
        fun: ['#ff4d6d', '#ffd60a', '#3a86ff', '#06d6a0', '#8338ec'], christmas: ['#ff3b3b', '#2ecc71', '#ffd60a', '#ffffff'],
        occasions: ['#ffd60a', '#ff4d6d', '#4cc9f0', '#c77dff', '#ffffff'],
        looks: ['#ffffff', '#fff3b0', '#cde7ff'],
    };
    const SHAPES = { hats: 'star', animals: 'heart', glasses: 'spark', face: 'heart', fun: 'mix', christmas: 'star', occasions: 'conf', looks: 'spark' };

    /** Where a part grows from, in the face's frame. */
    function pivotFor(name, style, F) {
        if (style === 'drop' || style === 'sprout' || style === 'float') {
            const h = head(F);
            return { x: h.x, y: h.y + 12 };
        }
        if (style === 'slide') return { x: (F.eyeL.x + F.eyeR.x) / 2, y: (F.eyeL.y + F.eyeR.y) / 2 };
        if (MOUTH.has(name)) return mid(F.mouthL, F.mouthR);
        return F.nose;
    }
    /**
     * Moves g so a part arrives (p: 0 → 1 over its arrival) and swings with
     * the head (m: the track's springs). Returns the part's opacity.
     */
    function arrive(g, name, F, p, m) {
        const style = ARRIVE[name] || 'pop', pv = pivotFor(name, style, F);
        const sway = m ? m.ang : 0, lag = m ? m.lag : 0;
        // p keeps growing once the part has landed, so everything here uses q (0 → 1): the
        // wobble that settles a hat used p, and grew with time until the hat spun round the head
        const q = clamp(p, 0, 1);
        g.translate(pv.x, pv.y);
        if (style === 'drop') {
            const e = easeOutBounce(q), land = Math.max(0, 1 - Math.abs(q - 0.42) / 0.14);
            g.translate(0, -(1 - e) * 340);
            g.rotate(sway + Math.sin(q * 9) * (1 - q) * 0.22);
            g.scale(1 + 0.08 * land, 1 - 0.1 * land);
        } else if (style === 'sprout') {
            const e = easeOutElastic(q);
            g.rotate(sway * 1.3);
            g.scale(e, e * (1 + clamp(lag * 0.004, -0.12, 0.12)));
        } else if (style === 'slide') {
            const e = easeOutBack(q);
            g.translate(0, -(1 - e) * 170);
            g.rotate((1 - q) * -0.35);
        } else if (style === 'float') {
            const e = easeOutBack(q);
            g.translate(0, -(1 - e) * 220 - lag * 0.5);
            g.rotate(sway * 0.8);
            g.scale(0.4 + 0.6 * e, 0.4 + 0.6 * e);
        } else if (style === 'paint') {
            const e = easeOutBack(q);
            g.scale(0.82 + 0.18 * e, 0.82 + 0.18 * e);
        } else {
            const e = easeOutElastic(q);
            g.scale(e, e);
        }
        g.translate(-pv.x, -pv.y);
        return style === 'paint' ? clamp(p * 1.6, 0, 1) : clamp(p * 5, 0, 1);
    }

    /** An angle brought into -π..π (a difference of two angles). */
    const turn = (a) => Math.atan2(Math.sin(a), Math.cos(a));

    /**
     * The head's motion → two springs: m.ang (a swing, radians) and m.lag (a bounce, face units).
     * Each look for faces kicks them by how much the head's (smoothed) speed changed, and they
     * run in real time in small steps: a move swings things the same at 15 fps as at 60, and
     * landmark noise doesn't make them shiver. (They used to be kicked by an acceleration
     * guessed from two noisy positions, which grew with the frame rate.)
     */
    function springs(tr, now) {
        const F = tr.F, m = tr.mo || (tr.mo = { ang: 0, av: 0, lag: 0, lv: 0, vx: 0, vy: 0, F: null, tick: now });
        let dt = clamp((now - m.tick) / 1000, 0, 0.25);
        m.tick = now;
        if (m.F !== F) {
            // the head's speed in face units a second, along the face's own axes
            const v = tr.vel, c = Math.cos(F.rot), s = Math.sin(F.rot);
            const vx = v ? (v.cx * c + v.cy * s) / F.s : 0, vy = v ? (-v.cx * s + v.cy * c) / F.s : 0;
            if (m.F) {
                m.av = clamp(m.av - (vx - m.vx) * 0.0016 - turn(F.rot - m.F.rot) * 2.2, -9, 9); // a tilt swings things the other way
                m.lv = clamp(m.lv + (vy - m.vy) * 0.07, -600, 600);
            }
            m.vx = vx;
            m.vy = vy;
            m.F = F;
        }
        while (dt > 0) {
            const h = Math.min(dt, 1 / 120);
            m.av += (-60 * m.ang - 5.5 * m.av) * h;
            m.ang = clamp(m.ang + m.av * h, -0.4, 0.4);
            m.lv += (-70 * m.lag - 6 * m.lv) * h;
            m.lag = clamp(m.lag + m.lv * h, -60, 60);
            dt -= h;
        }
        return m;
    }

    /** Confetti, hearts, stars or sparkles flying out from (x, y): [{x, y, vx, vy, ...}]. */
    function burst(list, x, y, n, speed, cat, opts) {
        const cols = THEME[cat] || THEME.fun, shape = SHAPES[cat] || 'mix';
        opts = opts || {};
        for (let i = 0; i < n; i++) {
            const a = (opts.up ? -Math.PI / 2 + (Math.random() - 0.5) * 1.8 : Math.random() * TAU), v = speed * (0.55 + Math.random() * 0.7);
            const kind = shape === 'mix' ? ['star', 'heart', 'conf', 'spark'][i % 4] : shape;
            list.push({ x, y, vx: Math.cos(a) * v, vy: Math.sin(a) * v, r: (opts.r || 10) * (0.7 + Math.random() * 0.7), rot: Math.random() * TAU, vr: (Math.random() - 0.5) * 10, col: cols[i % cols.length], kind, age: 0, life: 0.9 + Math.random() * 0.6 });
        }
        // clicking through filters quickly piles bursts up: the oldest bits go first
        if (list.length > 240) list.splice(0, list.length - 240);
    }
    /** Moves and draws the flying bits (units: whatever g is in); gravity pulls them down. */
    function particles(g, list, dt, grav) {
        for (let i = list.length - 1; i >= 0; i--) {
            const q = list[i];
            q.age += dt;
            if (q.age >= q.life) {
                list.splice(i, 1);
                continue;
            }
            q.vx *= 1 - 1.6 * dt;
            q.vy = q.vy * (1 - 1.6 * dt) + grav * dt;
            q.x += q.vx * dt;
            q.y += q.vy * dt;
            q.rot += q.vr * dt;
            const k = q.age / q.life, a = k < 0.7 ? 1 : 1 - (k - 0.7) / 0.3, s = q.age < 0.12 ? q.age / 0.12 : 1;
            g.save();
            g.globalAlpha *= a;
            g.translate(q.x, q.y);
            g.rotate(q.rot);
            g.fillStyle = q.col;
            if (q.kind === 'heart') {
                heart(g, 0, 0, q.r * 1.6 * s);
                g.fill();
            } else if (q.kind === 'star') {
                star(g, 0, 0, q.r * s, 5, 0.48, 0);
                g.fill();
            } else if (q.kind === 'conf') {
                g.scale(Math.cos(q.age * 9 + q.rot), 1);
                g.fillRect(-q.r * 0.6, -q.r * 0.35, q.r * 1.2 * s, q.r * 0.7 * s);
            } else {
                star4(g, 0, 0, q.r * 1.2 * s);
                g.fill();
            }
            g.restore();
        }
    }
    /** A soft ring that spreads out once (a filter switching on). */
    function flash(g, x, y, r, p, col) {
        if (p >= 1) return;
        g.save();
        g.globalAlpha *= (1 - p) * 0.8;
        g.strokeStyle = col || '#fff';
        g.lineWidth = r * 0.08 * (1 - p) + 1;
        circ(g, x, y, r * (0.3 + easeOutBack(Math.min(1, p * 1.2)) * 0.9));
        g.stroke();
        g.restore();
    }
    /** Where sparkles twinkle for a group (face units), once everything has arrived. */
    function twinkleSpots(cat, F) {
        const h = head(F);
        if (cat === 'glasses') return [{ x: F.eyeL.x - 20, y: F.eyeL.y - 16 }, { x: F.eyeR.x + 14, y: F.eyeR.y - 18 }];
        if (cat === 'hats' || cat === 'christmas' || cat === 'occasions') return [{ x: h.x - 96, y: h.y - 40 }, { x: h.x + 104, y: h.y - 74 }, { x: h.x + 20, y: h.y - 150 }];
        if (cat === 'animals') return [{ x: F.cheekL.x - 30, y: F.cheekL.y - 10 }, { x: F.cheekR.x + 34, y: F.cheekR.y - 24 }];
        if (cat === 'face') return [{ x: F.faceL.x - 10, y: F.faceL.y - 60 }, { x: F.faceR.x + 6, y: F.faceR.y + 20 }];
        return [{ x: h.x - 110, y: h.y + 10 }, { x: h.x + 112, y: h.y - 30 }];
    }
    function twinkles(g, cat, F, t, seed) {
        const spots = twinkleSpots(cat, F), col = (THEME[cat] || THEME.fun)[0];
        spots.forEach((p, i) => {
            const cyc = 2.4 + i * 0.7, ph = ((t + seed * 3.1 + i * 1.3) % cyc) / cyc;
            if (ph > 0.22) return;
            const k = Math.sin((ph / 0.22) * Math.PI);
            g.save();
            g.globalAlpha *= k;
            g.translate(p.x, p.y);
            g.rotate(ph * 3);
            g.fillStyle = '#fff';
            g.shadowColor = col;
            g.shadowBlur = 14 * F.s;
            star4(g, 0, 0, 16 * k);
            g.fill();
            g.restore();
        });
    }

    // ------------------------------------------------------------------
    // Face tracking: MediaPipe FaceLandmarker, smoothed, turned into a face frame
    // ------------------------------------------------------------------

    const OVAL = [10, 338, 297, 332, 284, 251, 389, 356, 454, 323, 361, 288, 397, 365, 379, 378, 400, 377, 152, 148, 176, 149, 150, 136, 172, 58, 132, 93, 234, 127, 162, 21, 54, 103, 67, 109];
    const LIPS_OUT = [61, 185, 40, 39, 37, 0, 267, 269, 270, 409, 291, 375, 321, 405, 314, 17, 84, 181, 91, 146];
    const LIPS_IN = [78, 191, 80, 81, 82, 13, 312, 311, 310, 415, 308, 324, 318, 402, 317, 14, 87, 178, 88, 95];

    /** p: smoothed landmarks in pixels [x0, y0, x1, y1, ...] → the face's frame and its named points in face units. */
    function frameFrom(p) {
        const X = (i) => p[i * 2], Y = (i) => p[i * 2 + 1];
        const eLx = (X(33) + X(133)) / 2, eLy = (Y(33) + Y(133)) / 2, eRx = (X(263) + X(362)) / 2, eRy = (Y(263) + Y(362)) / 2;
        let ux = eRx - eLx, uy = eRy - eLy;
        const ed = Math.hypot(ux, uy) || 1;
        ux /= ed;
        uy /= ed;
        const cx = (eLx + eRx) / 2, cy = (eLy + eRy) / 2;
        let vx = -uy, vy = ux;
        // y must run down the face, towards the chin
        const flip = vx * (X(152) - cx) + vy * (Y(152) - cy) < 0;
        if (flip) {
            ux = -ux;
            uy = -uy;
            vx = -vx;
            vy = -vy;
        }
        // a turned head shortens the eye line but not the face: the larger of the two keeps props their size
        const u = Math.max(ed, Math.hypot(X(152) - X(10), Y(152) - Y(10)) / 2.7), k = 100 / u;
        const L = (i) => {
            const dx = X(i) - cx, dy = Y(i) - cy;
            return { x: (dx * ux + dy * uy) * k, y: (dx * vx + dy * vy) * k };
        };
        const M = (a, b) => mid(L(a), L(b));
        const lr = (a, b) => (flip ? [L(b), L(a)] : [L(a), L(b)]);
        const [eyeL, eyeR] = flip ? [M(263, 362), M(33, 133)] : [M(33, 133), M(263, 362)];
        const [mouthL, mouthR] = lr(61, 291), [faceL, faceR] = lr(234, 454), [cheekL, cheekR] = lr(50, 280);
        const mouthT = L(13), mouthB = L(14), nose = L(1);
        const mw = Math.hypot(mouthR.x - mouthL.x, mouthR.y - mouthL.y) || 1;
        return {
            cx, cy, rot: Math.atan2(uy, ux), s: u / 100,
            eyeL, eyeR, nose, noseBottom: L(2),
            lipTop: L(0), lipBottom: L(17), mouthT, mouthB, mouthL, mouthR,
            chin: L(152), top: L(10), faceL, faceR, cheekL, cheekR,
            lipsOuter: LIPS_OUT.map(L), lipsInner: LIPS_IN.map(L), oval: OVAL.map(L),
            open: clamp((Math.hypot(mouthB.x - mouthT.x, mouthB.y - mouthT.y) / mw - 0.08) / 0.32, 0, 1),
            yaw: clamp((nose.x - (faceL.x + faceR.x) / 2) / Math.max(1, (faceR.x - faceL.x) / 2), -1, 1),
        };
    }

    // faces: the face model, in a worker (facesInWorker: a Meet.vision model) or in the page (MediaPipe's own)
    let faces = null, facesInWorker = false, facesLoading = null, lastTs = 0;
    function load() {
        if (faces && faces.dead) {
            faces = null; // its worker stopped (a lost graphics card): a new one
            facesInWorker = warmed = false;
        }
        if (faces) return Promise.resolve(faces);
        if (facesLoading) return facesLoading;
        const C = Meet.C || window.MEET || {};
        const cfg = C.faces || {}, seg = C.segmenter || {};
        const wasm = cfg.wasm || seg.wasm || 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14/wasm';
        const bundle = cfg.bundle || wasm.replace(/\/wasm\/?$/, '/vision_bundle.mjs');
        const model = cfg.model || 'https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task';
        facesLoading = (async () => {
            if (Meet.vision && Meet.vision.supported()) {
                try {
                    faces = await Meet.vision.open('faces', { bundle, wasm, model, w: 480, h: 270 });
                    facesInWorker = true;
                    warmed = true; // it looked twice in the worker as it loaded
                    return faces;
                } catch (e) {
                    console.warn('Meet: the face model could not run in a worker, so it runs in the page', e);
                }
            }
            const vision = await import(bundle);
            const files = await vision.FilesetResolver.forVisionTasks(wasm);
            const make = (delegate) => vision.FaceLandmarker.createFromOptions(files, {
                baseOptions: { modelAssetPath: model, delegate },
                runningMode: 'VIDEO', numFaces: 3,
                outputFaceBlendshapes: false, outputFacialTransformationMatrixes: false,
            });
            try {
                faces = await make('GPU');
            } catch (e) {
                faces = await make('CPU');
            }
            return faces;
        })();
        facesLoading.catch(() => (facesLoading = null));
        return facesLoading;
    }

    /** A time for the next look: the model wants them always rising. */
    function stamp() {
        let ts = performance.now();
        if (ts <= lastTs) ts = lastTs + 1;
        lastTs = ts;
        return ts;
    }

    let warmed = false, warming = null;
    /**
     * Loads the face model and has it look at the camera (a still of it, the size detect() uses)
     * twice: the first look is when the graphics card builds what it needs, a second or two.
     */
    function warm(video) {
        if (warmed) return Promise.resolve(faces);
        if (warming) return warming;
        warming = (async () => {
            await load();
            if (warmed) return faces; // the worker warmed it as it loaded
            // a frame for the page to show "Getting … ready" before the graphics card is busy
            await new Promise((res) => requestAnimationFrame(() => setTimeout(res, 0)));
            const vw = (video && video.videoWidth) || 640, vh = (video && video.videoHeight) || 360;
            const c = document.createElement('canvas');
            c.width = Math.min(480, vw);
            c.height = Math.max(2, Math.round((c.width * vh) / vw));
            const g = c.getContext('2d');
            g.fillStyle = '#808080';
            g.fillRect(0, 0, c.width, c.height);
            try {
                if (video && video.readyState >= 2) g.drawImage(video, 0, 0, c.width, c.height);
            } catch (e) { /* the grey will do */ }
            for (let i = 0; i < 2; i++) faces.detectForVideo(c, stamp());
            warmed = true;
            return faces;
        })();
        warming.catch(() => null).then(() => (warming = null));
        return warming;
    }

    /** list: each face's landmarks, flat (x0, y0, x1, y1, ... as 0..1 of the frame). */
    function track(R, list, W, H, now) {
        for (const tr of R.tracks) tr.hit = false;
        for (const lm of list) {
            if (!lm || lm.length < 468 * 2) continue;
            const n = lm.length / 2, nx = lm[2] * W, ny = lm[3] * H;
            if (!Number.isFinite(nx) || !Number.isFinite(ny)) continue;
            const ed = Math.hypot((lm[66] - lm[526]) * W, (lm[67] - lm[527]) * H) || 1;
            let best = null, bd = Infinity;
            for (const tr of R.tracks) {
                if (tr.hit) continue;
                // matched to where the face should be by now, at the speed it was moving
                const lead = tr.vel ? clamp((now - tr.at) / 1000, 0, 0.15) : 0;
                const d = Math.hypot(tr.nx + (lead ? tr.vel.cx * lead : 0) - nx, tr.ny + (lead ? tr.vel.cy * lead : 0) - ny);
                if (d < bd) {
                    bd = d;
                    best = tr;
                }
            }
            if (!best || bd > ed * 1.5) {
                best = { pts: new Float32Array(n * 2), st: {}, fresh: true, miss: 0 };
                R.tracks.push(best);
            }
            // a face found again after a moment out of sight jumps to where it is now (no slide from where it was)
            if (best.miss > 3) best.fresh = true;
            // smoothed: steady when still, quick to follow a fast move. In real time (the move in eye
            // widths a second), so the props are as steady and as quick whether faces are looked
            // for 30 times a second or 10: a third of the way a look at 30 a second when still,
            // all but all of it in a quick move
            const gap = clamp((now - (best.at || now)) / 1000, 0.001, 0.5);
            const speed = Math.hypot(best.nx - nx, best.ny - ny) / ed / gap;
            const m = best.fresh ? 1 : Math.min(0.95, 1 - Math.exp(-gap * (12 + 4 * speed + 6 * speed * speed))), p = best.pts;
            for (let i = 0; i < n && i * 2 + 1 < p.length; i++) {
                p[i * 2] += (lm[i * 2] * W - p[i * 2]) * m;
                p[i * 2 + 1] += (lm[i * 2 + 1] * H - p[i * 2 + 1]) * m;
            }
            const F = frameFrom(p), was = best.F;
            if (was && !best.fresh && gap < 0.4) {
                // how fast the face moves (pixels, radians a second), smoothed: it carries the props on between looks
                const v = best.vel || (best.vel = { cx: 0, cy: 0, rot: 0, s: 0 }), k = 1 - Math.exp(-gap / 0.06);
                v.cx += ((F.cx - was.cx) / gap - v.cx) * k;
                v.cy += ((F.cy - was.cy) / gap - v.cy) * k;
                v.rot += (turn(F.rot - was.rot) / gap - v.rot) * k;
                v.s += ((F.s - was.s) / gap - v.s) * k;
            } else {
                best.vel = null;
            }
            best.fresh = false;
            best.hit = true;
            best.miss = 0;
            best.at = now;
            best.nx = p[2];
            best.ny = p[3];
            best.F = F;
        }
        for (const tr of R.tracks) if (!tr.hit) tr.miss++;
        // a face out of sight for a moment (turned away, a hand in front) keeps its track for a
        // second and a half, so its props come back without a fresh entrance and burst
        R.tracks = R.tracks.filter((tr) => tr.miss < 10 || now - tr.at < 1500);
        if (R.tracks.length > 6) R.tracks = R.tracks.sort((a, b) => a.miss - b.miss).slice(0, 6);
    }

    /**
     * A track's face as it is now. A slow computer looks for faces every other or third frame;
     * in between, the face frame carries on at the speed it was moving (for a moment at most),
     * so props glide along with the face instead of stopping and then jumping after it.
     */
    function poseNow(tr, now) {
        const F = tr.F, v = tr.vel, lead = v ? clamp((now - tr.at) / 1000, 0, 0.1) : 0;
        if (lead <= 0) return F;
        return Object.assign({}, F, { cx: F.cx + v.cx * lead, cy: F.cy + v.cy * lead, rot: F.rot + v.rot * lead, s: Math.max(0.01, F.s + v.s * lead) });
    }

    /** The cheek's colour, for parts that should look like skin (elf ears, a big nose). */
    function sampleSkin(tr, c, sc) {
        try {
            const x = Math.round(tr.pts[100] * sc), y = Math.round(tr.pts[101] * sc);
            const d = c.g.getImageData(Math.max(0, x - 2), Math.max(0, y - 2), 5, 5).data;
            let r = 0, gg = 0, b = 0, n = 0;
            for (let i = 0; i < d.length; i += 4) {
                r += d[i];
                gg += d[i + 1];
                b += d[i + 2];
                n++;
            }
            if (n) tr.skin = 'rgb(' + Math.round(r / n) + ',' + Math.round(gg / n) + ',' + Math.round(b / n) + ')';
        } catch (e) { /* keep the last one */ }
    }

    /** Flat landmarks (see track) from MediaPipe's own result. */
    const flat = (res) => ((res && res.faceLandmarks) || []).map((lm) => {
        const f = new Float32Array(lm.length * 2);
        for (let i = 0; i < lm.length; i++) {
            f[i * 2] = lm[i].x;
            f[i * 2 + 1] = lm[i].y;
        }
        return f;
    });

    function detect(R, video, W, H, now) {
        R.n++;
        if (facesInWorker) {
            // the worker looks at a copy of this frame; the faces come back a frame later and are
            // tracked then (at the time the frame was taken). One look at a time: a slow computer
            // simply looks less often
            if (R.busy) return;
            if (faces.dead) {
                load().catch(() => null); // a lost graphics card: loaded again (in the worker, so without a freeze)
                return;
            }
            const iw = Math.min(480, W), ih = Math.max(2, Math.round((iw * H) / W)), c = R.canvas('in', iw, ih);
            c.g.drawImage(video, 0, 0, iw, ih);
            R.busy = true;
            const model = faces, ts = stamp();
            createImageBitmap(c.c).then((frame) => model.look(frame, ts)).then((d) => {
                R.busy = false;
                if (!d || !d.faces) return;
                track(R, d.faces, W, H, now);
                // the copy is still that frame: nothing draws into it while a look is out
                if (++R.looks % 45 === 1) for (const tr of R.tracks) sampleSkin(tr, c, iw / W);
            }, () => (R.busy = false));
            return;
        }
        if (R.tracks.length && R.n % R.every) return;
        const iw = Math.min(480, W), ih = Math.max(2, Math.round((iw * H) / W)), c = R.canvas('in', iw, ih);
        c.g.drawImage(video, 0, 0, iw, ih);
        const ts = stamp();
        const t0 = performance.now();
        let res = null;
        try {
            res = faces.detectForVideo(c.c, ts);
        } catch (e) {
            res = null; // a lost GPU context or a bad frame: the props wait for the next one
        }
        // one slow look (the graphics card busy elsewhere) counts as a little slow, not as the new normal:
        // taken whole it had faces looked for every third frame for seconds after
        const cost = Math.min(performance.now() - t0, 3 * Math.max(R.avg || 0, 15));
        R.avg = R.avg ? R.avg * 0.9 + cost * 0.1 : cost;
        // a slow computer looks for faces every other (or third) frame
        R.every = R.avg > 40 ? 3 : R.avg > 20 ? 2 : 1;
        track(R, flat(res), W, H, now);
        // counted in looks, not frames: counted in frames it fell on a skipped frame and a slow computer never sampled
        if (++R.looks % 45 === 1) for (const tr of R.tracks) sampleSkin(tr, c, iw / W);
    }

    // Safari draws no canvas filters: the colour looks are mixed in with blend modes there (paintLook)
    const CAN_FILTER = (function () {
        try {
            const x = newCanvas().getContext('2d');
            x.filter = 'blur(2px)';
            return x.filter === 'blur(2px)';
        } catch (e) {
            return false;
        }
    })();

    /**
     * A CSS filter look (grayscale, sepia, saturate, brightness, contrast) mixed into an area of a canvas with
     * blend modes, for browsers without canvas filters (Safari): close to the filter, not the same. A hue
     * turn and more colour (saturate above 1) are left out.
     */
    function paintLook(g, x, y, w, h, css) {
        const v = {};
        String(css || '').replace(/([a-z-]+)\(\s*(-?[\d.]+)/g, (m, name, n) => {
            v[name] = parseFloat(n);
            return m;
        });
        const fill = (op, colour, alpha) => {
            if (!(alpha > 0.004)) return;
            g.globalCompositeOperation = op;
            g.globalAlpha = Math.min(1, alpha);
            g.fillStyle = colour;
            g.fillRect(x, y, w, h);
        };
        g.save();
        fill('saturation', '#808080', Math.max(v.grayscale || 0, v.sepia || 0, v.saturate !== undefined && v.saturate < 1 ? 1 - v.saturate : 0));
        if (v.sepia) fill('color', 'rgb(112,66,20)', v.sepia * 0.75);
        if (v.contrast > 1) {
            // the picture over itself, overlaid: darks darker, lights lighter
            g.globalCompositeOperation = 'overlay';
            g.globalAlpha = Math.min(1, (v.contrast - 1) * 2.5);
            g.drawImage(g.canvas, x, y, w, h, x, y, w, h);
        } else if (v.contrast < 1) {
            fill('source-over', '#808080', 1 - v.contrast);
        }
        if (v.brightness > 1) fill('screen', '#ffffff', (v.brightness - 1) * 1.2);
        else if (v.brightness < 1) fill('source-over', '#000000', 1 - v.brightness);
        g.restore();
    }

    /** A canvas; in the tile worker one painted by the processor (on the graphics card it held up the page's frames). */
    function newCanvas() {
        if (typeof document !== 'undefined') return document.createElement('canvas');
        const c = new OffscreenCanvas(1, 1), get = c.getContext.bind(c);
        c.getContext = (type, opts) => get(type, Object.assign({ willReadFrequently: true }, opts));
        return c;
    }

    function canvasCache() {
        const cv = {};
        return (name, w, h) => {
            let c = cv[name];
            if (!c) {
                const el = newCanvas();
                c = cv[name] = { c: el, g: el.getContext('2d') };
            }
            if (c.c.width !== w || c.c.height !== h) {
                c.c.width = w;
                c.c.height = h;
                c.ready = false;
            }
            return c;
        };
    }

    /**
     * Finds and follows the faces on one camera. Whoever draws the frames counts them in
     * frame, and update() looks for faces at most once a frame however many parts ask,
     * so the skin smoothing and a fun filter pay for one look between them.
     */
    function tracker() {
        const T = { tracks: [], frame: 0, done: -1, n: 0, looks: 0, seen: 0, avg: 0, every: 1, canvas: canvasCache() };
        T.update = (video, W, H) => {
            if (faces && T.done !== T.frame) {
                const now = performance.now();
                // nobody looked for a while (the filter and the smoothing were off): the faces from then are
                // stale, and kept they showed props where the faces used to be until they timed out
                if (T.tracks.length && now - T.seen > 1000) T.tracks = [];
                T.done = T.frame;
                detect(T, video, W, H, now);
                T.seen = performance.now();
            }
            return T.tracks;
        };
        return T;
    }

    /** A band of light sweeping across the picture (a look switching on). */
    function shine(g, W, H, p) {
        if (p >= 1) return;
        const x = -W * 0.4 + p * W * 1.8, w = W * 0.28;
        g.save();
        g.globalCompositeOperation = 'lighter';
        g.globalAlpha *= Math.sin(p * Math.PI) * 0.32;
        g.fillStyle = lin(g, x - w, 0, x + w, H * 0.35, [[0, 'rgba(255,255,255,0)'], [0.5, 'rgba(255,255,255,.75)'], [1, 'rgba(255,255,255,0)']]);
        g.fillRect(0, 0, W, H);
        g.restore();
    }
    /** Where a filter's burst starts on a face: over the head for hats, the eyes for glasses, else the nose. */
    function burstAt(f, F) {
        const styles = f.face.map(([name]) => ARRIVE[name] || 'pop');
        if (f.cat === 'hats' || styles.includes('drop') || styles.includes('sprout')) return head(F);
        if (f.cat === 'glasses' || styles[0] === 'slide') return { x: (F.eyeL.x + F.eyeR.x) / 2, y: (F.eyeL.y + F.eyeR.y) / 2 };
        return F.nose;
    }
    const EXIT = 0.28; // seconds the last filter takes to shrink away
    const PAUSE = 500; // ms without drawing after which a runner starts afresh (the filter was off)
    /** What a runner keeps on a face's track; forgotten when it starts afresh. */
    const MINE = ['st', 'out', 'fx', 'born', 'seed', 'mo', 'flashAt', 'openAt', 'popAt', 'vis'];
    const forget = (T) => {
        for (const tr of T.tracks) for (const n of MINE) delete tr[n];
    };

    function runner() {
        const R = { T: tracker(), used: null, key: null, f: null, t0: 0, wait: 0, outUntil: 0, last: 0, idle: 0, frame: 0, sfx: [], canvas: canvasCache() };
        R.reset = () => {
            if (R.used) forget(R.used);
            R.T.tracks = [];
            R.key = null;
            R.f = null;
            R.outUntil = 0;
            R.last = 0;
            R.sfx = [];
        };
        /**
         * One face's parts, arriving (age: seconds since the filter started on this face) or leaving
         * (out: 0 → 1; age is where its arrival had got to, so a part that had not shown yet stays
         * away instead of popping up whole to shrink), swinging with the head (m: springs()).
         */
        function faceParts(g, f, F, st, age, out, m, t) {
            f.face.forEach(([name, o], i) => {
                const style = ARRIVE[name] || 'pop';
                const p = (age - i * 0.12) / ARRIVE_S[style];
                if (p <= 0) return;
                g.save();
                try {
                    const a = arrive(g, name, F, p, m);
                    if (out !== undefined) {
                        const pv = pivotFor(name, style, F), k = 1 - out * out;
                        g.translate(pv.x, pv.y);
                        g.scale(k, k);
                        g.translate(-pv.x, -pv.y);
                        g.globalAlpha *= 1 - out;
                    }
                    g.globalAlpha *= a;
                    D[name](g, F, o, t, st);
                } catch (e) { /* this part skips a frame */ }
                g.restore();
            });
        }
        /**
         * Draws the filter over the camera picture already in g (src: that picture's canvas).
         * shared: the camera's own tracker(), when it counts the frames itself; else the runner's.
         */
        R.draw = (g, video, W, H, f, src, shared) => {
            const now = performance.now();
            const k = H / 720;
            const T = shared || R.T;
            if (!shared) T.frame++;
            // back after a pause (the filter was off, or the camera stopped): nothing from before is on
            // screen, so the last filter must not come back to shrink away, nor old confetti finish flying.
            // The camera counts its frames in a shared tracker, so a filter switched off and on between
            // two of them shows as frames this runner missed
            const fresh = !R.idle || now - R.idle > PAUSE || R.used !== T || (shared && T.frame - R.frame > 3);
            if (fresh && R.used) {
                forget(R.used);
                R.sfx = [];
                R.outUntil = 0;
            }
            R.used = T;
            R.frame = T.frame;
            if (fresh || R.key !== f.key) {
                // the last filter shrinks away from wherever it had got to while the new one arrives with a burst
                const was = fresh ? null : R.f, outgoing = !!(was && was.face.length), start = R.t0 + R.wait * 1000;
                for (const tr of T.tracks) {
                    if (outgoing && tr.born && tr.st) {
                        tr.out = (tr.out || []).filter((o) => now - o.at < EXIT * 1000);
                        tr.out.push({ f: was, st: tr.st, at: now, t0: R.t0, age: (now - Math.max(tr.born, start)) / 1000 });
                    }
                    tr.st = {};
                    tr.fx = tr.fx || [];
                    // (a face not drawn yet gets its burst when it is: see born below)
                    if (tr.born && tr.F && tr.vis !== 0 && f.face.length) {
                        const b = burstAt(f, tr.F);
                        burst(tr.fx, b.x, b.y, 30, 620, f.cat, { r: 15 });
                        tr.flashAt = now;
                    }
                }
                R.key = f.key;
                R.f = f;
                R.t0 = now;
                // the new parts wait for the old ones to get out of the way: fixed for this filter (it used
                // to end with the old filter, and the new parts jumped a fifth of a second ahead)
                R.wait = outgoing ? EXIT * 0.6 : 0;
                R.outUntil = outgoing ? now + EXIT * 1000 : 0;
                if (!f.face.length) burst(R.sfx, W / 2, H * 0.45, 46, 1000 * k, f.cat, { r: 13 * k });
            }
            const t = (now - R.t0) / 1000, dt = fresh || !R.last ? 1 / 30 : clamp((now - R.last) / 1000, 0, 0.1);
            R.last = now;
            if (f.look) post(g, src, W, H, f.look, t, R, k);
            const leaving = now < R.outUntil;
            if (f.face.length || leaving) {
                T.update(video, W, H);
                for (const tr of T.tracks) {
                    if (!tr.F) continue;
                    // a face out of sight fades away over a moment (it used to freeze, then vanish) and back when it returns
                    tr.vis = clamp((tr.vis === undefined ? 1 : tr.vis) + (tr.miss > 1 ? -dt : dt) / 0.18, 0, 1);
                    if (!tr.vis) continue;
                    const F = poseNow(tr, now);
                    F.skin = tr.skin || SKIN;
                    F.dt = dt;
                    F.vel = tr.vel || null;
                    tr.fx = tr.fx || [];
                    tr.st = tr.st || {};
                    if (!tr.born) {
                        // a face that just came into view gets its filter with a burst
                        tr.born = now;
                        tr.seed = Math.random();
                        if (f.face.length) {
                            const b = burstAt(f, F);
                            burst(tr.fx, b.x, b.y, 26, 580, f.cat, { r: 15 });
                            tr.flashAt = now;
                        }
                    }
                    const age = (now - Math.max(tr.born, R.t0 + R.wait * 1000)) / 1000;
                    const m = springs(tr, now);
                    g.save();
                    g.globalAlpha *= tr.vis;
                    g.translate(F.cx, F.cy);
                    g.rotate(F.rot);
                    g.scale(F.s, F.s);
                    if (tr.out) {
                        tr.out = tr.out.filter((o) => now - o.at < EXIT * 1000);
                        // the leaving filter keeps its own clock, or its moving parts jumped back to their start
                        for (const o of tr.out) faceParts(g, o.f, F, o.st, o.age, (now - o.at) / 1000 / EXIT, m, (now - o.t0) / 1000);
                    }
                    if (f.face.length) {
                        faceParts(g, f, F, tr.st, age, undefined, m, t);
                        if (age > f.face.length * 0.12 + 0.9) twinkles(g, f.cat, F, t, tr.seed || 0);
                        // a wide-open mouth (for a moment, not one noisy look) lets out a little surprise
                        // (not where the mouth already does something)
                        if (!f.demoOpen) {
                            if (F.open > 0.72) tr.openAt = tr.openAt || now;
                            else if (F.open < 0.5) tr.openAt = 0;
                            if (tr.openAt && now - tr.openAt > 80 && now - (tr.popAt || 0) > 1400 && age > 1) {
                                const mo = mid(F.mouthL, F.mouthR);
                                burst(tr.fx, mo.x, mo.y + 10, 18, 520, f.cat, { up: true, r: 13 });
                                tr.popAt = now;
                            }
                        }
                    }
                    if (tr.flashAt && f.face.length) {
                        const b = burstAt(f, F);
                        flash(g, b.x, b.y, 230, (now - tr.flashAt) / 600, (THEME[f.cat] || THEME.fun)[0]);
                    }
                    if (tr.fx.length) particles(g, tr.fx, dt, 700);
                    g.restore();
                }
            }
            const fade = clamp(t / 0.6, 0, 1);
            for (const [name, o] of f.screen) {
                g.save();
                g.globalAlpha *= fade;
                try {
                    S[name](g, W, H, t, k, o);
                } catch (e) { /* skipped */ }
                g.restore();
            }
            if (f.look) shine(g, W, H, t / 0.75);
            if (R.sfx.length) particles(g, R.sfx, dt, 1300 * k);
            R.idle = performance.now(); // a pause is counted from the end of a frame, so one slow frame is not one
        };
        return R;
    }

    // ------------------------------------------------------------------
    // Picker tiles: the filter on a drawn face
    // ------------------------------------------------------------------

    function ring(cx, cy, rx, ry, n) {
        const out = [];
        for (let i = 0; i < n; i++) {
            const a = -Math.PI / 2 + (i * TAU) / n;
            out.push({ x: cx + Math.cos(a) * rx, y: cy + Math.sin(a) * ry });
        }
        return out;
    }
    function dummy(open) {
        const o = open || 0;
        return {
            eyeL: { x: -50, y: 0 }, eyeR: { x: 50, y: 0 }, nose: { x: 0, y: 66 }, noseBottom: { x: 0, y: 80 },
            lipTop: { x: 0, y: 102 }, lipBottom: { x: 0, y: 130 + 34 * o }, mouthT: { x: 0, y: 114 }, mouthB: { x: 0, y: 116 + 34 * o },
            mouthL: { x: -40, y: 115 }, mouthR: { x: 40, y: 115 }, chin: { x: 0, y: 182 }, top: { x: 0, y: -122 },
            faceL: { x: -106, y: 14 }, faceR: { x: 106, y: 14 }, cheekL: { x: -60, y: 56 }, cheekR: { x: 60, y: 56 },
            lipsOuter: ring(0, 116 + 17 * o, 40, 15 + 17 * o, 20), lipsInner: ring(0, 115 + 17 * o, 30, 2 + 17 * o, 20),
            oval: ring(0, 30, 108, 152, 36), open: o, yaw: 0, skin: '#f0c095', rot: 0, s: 1, cx: 0, cy: 0, dt: 1 / 30,
        };
    }
    function drawDummy(g, F) {
        const skin = F.skin;
        g.fillStyle = '#5b6cf0';
        g.beginPath();
        g.moveTo(-300, 420);
        g.quadraticCurveTo(-270, 230, -96, 214);
        g.lineTo(96, 214);
        g.quadraticCurveTo(270, 230, 300, 420);
        g.closePath();
        g.fill();
        g.fillStyle = tone(skin, 0.86);
        g.fillRect(-44, 130, 88, 96);
        g.fillStyle = tone(skin, 0.92);
        ell(g, -108, 26, 16, 30);
        g.fill();
        ell(g, 108, 26, 16, 30);
        g.fill();
        ell(g, 0, 30, 108, 152);
        g.fillStyle = rad(g, -30, -20, 20, 190, [[0, tone(skin, 1.06)], [1, tone(skin, 0.86)]]);
        g.fill();
        g.beginPath();
        g.moveTo(-112, 0);
        g.bezierCurveTo(-130, -190, 130, -190, 112, 0);
        g.quadraticCurveTo(100, -96, 0, -116);
        g.quadraticCurveTo(-100, -96, -112, 0);
        g.closePath();
        g.fillStyle = '#3b2a20';
        g.fill();
        g.strokeStyle = '#3b2a20';
        g.lineWidth = 8;
        g.lineCap = 'round';
        for (const s of [-1, 1]) {
            g.beginPath();
            g.moveTo(s * 78, -26);
            g.quadraticCurveTo(s * 50, -40, s * 22, -30);
            g.stroke();
        }
        for (const s of [-1, 1]) {
            circ(g, s * 50, 0, 11);
            g.fillStyle = '#2b2b2b';
            g.fill();
            circ(g, s * 50 - 3, -4, 3.5);
            g.fillStyle = '#fff';
            g.fill();
        }
        g.strokeStyle = tone(skin, 0.7);
        g.lineWidth = 5;
        g.beginPath();
        g.moveTo(-10, 74);
        g.quadraticCurveTo(0, 82, 10, 74);
        g.stroke();
        if (F.open > 0.2) {
            ell(g, 0, 116 + 17 * F.open, 30, 4 + 17 * F.open);
            g.fillStyle = '#7a2230';
            g.fill();
        } else {
            g.strokeStyle = '#b0485a';
            g.lineWidth = 7;
            g.beginPath();
            g.moveTo(-36, 110);
            g.quadraticCurveTo(0, 136, 36, 110);
            g.stroke();
        }
    }

    // how a tile frames the drawn face: [face units across the tile's height, where the eyes sit]
    const FRAME = { hats: [520, 0.62], animals: [470, 0.6], glasses: [330, 0.42], face: [380, 0.42], fun: [460, 0.56], christmas: [520, 0.62], occasions: [520, 0.62], looks: [400, 0.5] };
    const scenes = {}, tileCanvas = canvasCache();
    function scene(w, h, open, fr) {
        const key = w + 'x' + h + ':' + open + ':' + fr.join();
        if (scenes[key]) return scenes[key];
        const c = newCanvas();
        c.width = w;
        c.height = h;
        const g = c.getContext('2d');
        g.fillStyle = lin(g, 0, 0, w, h, [[0, '#33456f'], [1, '#191f33']]);
        g.fillRect(0, 0, w, h);
        g.fillStyle = rad(g, w * 0.8, h * 0.15, 2, w * 0.6, [[0, 'rgba(255,200,140,.35)'], [1, 'rgba(255,200,140,0)']]);
        g.fillRect(0, 0, w, h);
        const s = h / fr[0];
        g.save();
        g.translate(w / 2, h * fr[1]);
        g.scale(s, s);
        drawDummy(g, dummy(open));
        g.restore();
        return (scenes[key] = c);
    }

    function thumb(c, key) {
        const f = key ? BY[key] : null, w = c.width, h = c.height, g = c.getContext('2d');
        const open = (f && f.demoOpen) || 0, fr = (f && f.frame) || FRAME[f ? f.cat : 'looks'] || FRAME.looks;
        g.save();
        g.clearRect(0, 0, w, h);
        if (f && f.look && f.look.css && CAN_FILTER) g.filter = f.look.css;
        g.drawImage(scene(w, h, open, fr), 0, 0);
        g.restore();
        if (f && f.look && f.look.css && !CAN_FILTER) paintLook(g, 0, 0, w, h, f.look.css);
        if (!f) return;
        const t = 1.4, R = { canvas: tileCanvas };
        if (f.look) post(g, c, w, h, f.look, t, R, h / 260);
        const F = dummy(open);
        F.s = h / fr[0];
        F.cx = w / 2;
        F.cy = h * fr[1];
        g.save();
        g.translate(F.cx, F.cy);
        g.scale(F.s, F.s);
        for (const [name, o] of f.face) {
            g.save();
            try {
                D[name](g, F, o, t, {});
            } catch (e) { /* no tile for this part */ }
            g.restore();
        }
        g.restore();
        for (const [name, o] of f.screen) {
            g.save();
            try {
                S[name](g, w, h, t, h / 260, o);
            } catch (e) { /* no tile for this part */ }
            g.restore();
        }
    }

    // ---- picker tiles painted in a worker ----

    let painter = null, painterDead = false, painted = 0, pageQueue = Promise.resolve();
    const waiting = new Map(), tiles = new Map(); // tiles: key@w×h → Promise of the finished tile
    function startPainter() {
        if (painter || painterDead) return painter;
        try {
            if (!SELF_URL || typeof Worker !== 'function' || typeof OffscreenCanvas !== 'function') throw new Error('no worker');
            const src = 'self.window = self; self.MEET_FX_PAINTER = 1; importScripts(' + JSON.stringify(SELF_URL) + ');';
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
    /** In the page: one tile a frame, so a tabful never holds it up for long. */
    function inPage(key, w, h) {
        const run = pageQueue.then(() => new Promise((res) => requestAnimationFrame(() => {
            const c = newCanvas();
            c.width = w;
            c.height = h;
            thumb(c, key);
            res(c);
        })));
        pageQueue = run.catch(() => null);
        return run;
    }
    function thumbAsync(key, w, h) {
        w = Math.round(w) || 120;
        h = Math.round(h) || 90;
        const id = (key || '') + '@' + w + 'x' + h;
        if (tiles.has(id)) return tiles.get(id);
        const job = (async () => {
            const worker = startPainter();
            const bm = worker ? await new Promise((res) => {
                const msg = { id: ++painted, key, w, h };
                waiting.set(msg.id, res);
                worker.postMessage(msg);
            }) : null;
            return bm || inPage(key, w, h);
        })();
        tiles.set(id, job);
        job.then((out) => out || tiles.delete(id), () => tiles.delete(id));
        return job;
    }

    /** The worker's side: it loaded this file, so it paints with the same code. */
    if (typeof document === 'undefined' && typeof self !== 'undefined' && self.MEET_FX_PAINTER) {
        self.onmessage = async (e) => {
            const d = e.data;
            try {
                const c = newCanvas();
                c.width = d.w;
                c.height = d.h;
                thumb(c, d.key);
                const bm = await createImageBitmap(c);
                self.postMessage({ id: d.id, bm }, [bm]);
            } catch (err) {
                self.postMessage({ id: d.id, bm: null, error: String((err && err.message) || err) });
            }
        };
    }

    Meet.filters = {
        list: FILTERS,
        cats: CATS,
        get: (key) => BY[key] || null,
        needsFace: (f) => !!(f && f.face && f.face.length),
        load,
        ready: () => !!faces,
        warm,
        warmed: () => warmed,
        tracker,
        runner,
        thumb,
        thumbAsync,
        paintLook,
        canFilter: CAN_FILTER,
    };
})();
