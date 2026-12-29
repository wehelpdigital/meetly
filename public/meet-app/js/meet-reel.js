/*
 * Meetly meeting room: a picture reel on the stage (a Studio source, type "reel").
 *
 * The host adds pictures (screenshots of comments and questions from social
 * media, photos, the points of an argument) and the reel shows them animated:
 * one by one, piling up, scattered over the page, as a comment feed, all at
 * once or scrolling by, each coming in the way picked, on a background and in
 * a frame of the host's choosing. Studio › Scenes › Picture reel makes a scene
 * that holds one; Sources & layers › Add a source › Picture reel puts one in
 * any scene.
 *
 * It runs on the stage clock from when its scene went live (or from "Play it
 * again"), so everyone sees the same picture at the same moment, and it is
 * drawn into the stage: recordings, live videos and a webinar's broadcast
 * show it.
 *
 * Playing it: while it is on air, hosts get a player bar over the stage
 * (Previous, Play/Pause, which picture, Next, Play it again; Space and the
 * arrow keys too), and its settings have the same buttons. Pause lets the
 * picture coming in finish and holds it, so the host can read a comment out;
 * Next while paused brings the next one in and holds that. The state is the
 * item's ck, so everyone sees the same; it counts for the showing it was made
 * in, so each time the scene comes on the reel starts from the first picture
 * (paused there with hp).
 *
 * Music: its settings give the scene its own music from a YouTube link
 * (meet-scenes.js keeps it with the scene and plays it while the scene is
 * live), started over each time the scene comes on (music.fs, from music.s0).
 *
 *   item {t: 'reel', pics: [{mid, src, w?, h?}], md: how they show, an: how each comes in,
 *         sec: seconds each, bk: background, bkc?: its colour, fr: frame,
 *         kb?: 0 (no slow zoom), tl?: 1|0 (tilt), lp?: 0 (once), st?: stage s it starts over at,
 *         sd?: a new shuffle of the places (pile, scatter), hp?: 1 (starts paused), pb?: 0 (no player bar),
 *         ck?: {a: stage s, e: seconds into the reel then, p?: held there (paused), f?: where it was before a jump back}}
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    const SC = Meet && Meet.scenes;
    if (!S || !SC || !SC.register) return;
    const esc = Meet.esc;
    const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
    const round = SC.round;
    const RL = Meet.reel = {};

    const MAX_PICS = 20;
    const MODES = [['one', 'One by one'], ['pile', 'Pile up'], ['scatter', 'Scattered'], ['feed', 'Comment feed'], ['all', 'All at once'], ['scroll', 'Scroll by']];
    const STEPPED = ['one', 'pile', 'scatter', 'feed']; // one picture after another: Next and Previous go by them
    const INS = [['pop', 'Pop'], ['fade', 'Fade'], ['rise', 'Rise up'], ['drop', 'Drop and bounce'], ['slide', 'Slide in'], ['zoom', 'Zoom out'], ['flip', 'Flip'], ['spin', 'Spin'], ['swing', 'Swing'], ['none', 'Just appear']];
    const BACKS = [['blur', 'Blurred picture'], ['brand', 'Brand colours'], ['dark', 'Night'], ['light', 'Paper'], ['color', 'One colour'], ['none', 'None (the scene shows)']];
    const FRAMES = [['shadow', 'Shadow'], ['card', 'White card'], ['polaroid', 'Photo print'], ['phone', 'Phone'], ['round', 'Rounded'], ['none', 'Plain']];
    const SECS = [[2, '2 seconds'], [3, '3 seconds'], [4, '4 seconds'], [5, '5 seconds'], [6, '6 seconds'], [8, '8 seconds'], [10, '10 seconds'], [15, '15 seconds']];
    const HEX = /^#[0-9a-f]{6}$/i;
    const keys = (list) => list.map(([k]) => k);
    const pick = (list, v, def) => (keys(list).includes(v) ? v : def);
    Object.assign(RL, { MODES, STEPPED, INS, BACKS, FRAMES, MAX_PICS });

    const canLib = () => !!(Meet.studio && Meet.studio.canLibrary && Meet.studio.canLibrary());
    const secOf = (it) => (keys(SECS).includes(Number(it.sec)) ? Number(it.sec) : 4);
    const runSec = (it) => (Number(it.sec) > 0 ? Number(it.sec) : 4);
    const tiltOf = (it) => (it.tl === 1 ? true : it.tl === 0 ? false : it.md === 'pile' || it.md === 'scatter');
    const picsOf = (it) => (Array.isArray(it.pics) ? it.pics : []).filter((p) => p && (p._el || typeof p.src === 'string')).slice(0, MAX_PICS);

    // ------------------------------------------------------------------
    // Motion: how a picture comes in and (one by one) goes out
    // ------------------------------------------------------------------

    const easeOut = (p) => 1 - Math.pow(1 - p, 3);
    const spring = (p) => 1 + 2.2 * Math.pow(p - 1, 3) + 1.2 * Math.pow(p - 1, 2); // overshoots a little
    function bounceOut(p) {
        const n = 7.5625, d = 2.75;
        if (p < 1 / d) return n * p * p;
        if (p < 2 / d) return n * (p -= 1.5 / d) * p + 0.75;
        if (p < 2.5 / d) return n * (p -= 2.25 / d) * p + 0.9375;
        return n * (p -= 2.625 / d) * p + 0.984375;
    }
    const STILL = { dx: 0, dy: 0, s: 1, sx: 1, rot: 0, a: 1 };
    /** k: 0..1 of the way in → {dx, dy (in the box's size), s, sx (flip), rot, a}. */
    function comeIn(an, k) {
        if (k >= 1 || an === 'none') return STILL;
        k = Math.max(0, k);
        const e = easeOut(k);
        const m = { dx: 0, dy: 0, s: 1, sx: 1, rot: 0, a: 1 };
        switch (an) {
            case 'fade': m.a = e; break;
            case 'rise': m.dy = (1 - e) * 0.3; m.a = e; break;
            case 'drop': m.dy = -(1 - bounceOut(k)) * 0.8; m.a = Math.min(1, k * 4); break;
            case 'slide': m.dx = (1 - e) * 0.9; m.a = Math.min(1, k * 2.5); break;
            case 'zoom': m.s = 1 + (1 - e) * 0.7; m.a = e; break;
            case 'flip': m.sx = Math.max(0.02, Math.sin(e * Math.PI / 2)); m.a = Math.min(1, k * 3); break;
            case 'spin': m.rot = -(1 - e) * Math.PI; m.s = 0.15 + 0.85 * e; m.a = Math.min(1, k * 2); break;
            case 'swing': m.rot = Math.cos(k * Math.PI * 3) * (1 - k) * (1 - k) * 0.5; m.dy = -(1 - e) * 0.08; m.a = Math.min(1, k * 4); break;
            default: m.s = Math.max(0.05, spring(k)); m.a = Math.min(1, k * 2.5); // pop
        }
        return m;
    }
    /** k: 0..1 of the way out (the next picture is coming in meanwhile). */
    function goOut(an, k) {
        if (k <= 0) return STILL;
        k = Math.min(1, k);
        const e = k * k;
        const m = { dx: 0, dy: 0, s: 1, sx: 1, rot: 0, a: 1 - k };
        switch (an) {
            case 'none': m.a = 0; break;
            case 'fade': break;
            case 'rise': m.dy = -e * 0.3; break;
            case 'drop': m.dy = e * 0.9; m.rot = k * 0.2; m.a = 1 - e; break;
            case 'slide': m.dx = -e * 0.9; m.a = 1 - e; break; // on to the left, like a carousel
            case 'zoom': m.s = 1 + e * 0.4; break;
            case 'flip': m.sx = Math.max(0.02, Math.cos(e * Math.PI / 2)); m.a = 1 - e; break;
            case 'spin': m.rot = e * Math.PI; m.s = 1 - 0.85 * e; break;
            case 'swing': m.rot = e * 0.4; m.dy = e * 0.5; break;
            default: m.s = 1 - 0.7 * e; // pop: shrinks away
        }
        return m;
    }
    /** The same "random" number (-1..1) in every browser for a picture (its place in a pile). */
    function rnd(seed, i, k) {
        const s = String(seed) + ':' + i + ':' + k;
        let h = 2166136261;
        for (let j = 0; j < s.length; j++) {
            h ^= s.charCodeAt(j);
            h = Math.imul(h, 16777619);
        }
        return ((h >>> 0) % 2001) / 1000 - 1;
    }
    /** The biggest a × 1 shape inside mw × mh: [w, h]. */
    function fitIn(a, mw, mh) {
        a = a > 0 && isFinite(a) ? a : 1;
        let w = mw, h = mw / a;
        if (h > mh) {
            h = mh;
            w = mh * a;
        }
        return [w, h];
    }

    // ------------------------------------------------------------------
    // The reel's clock: when each picture comes in, where a pause holds,
    // where Next and Previous go, and how far into the reel it is now
    // ------------------------------------------------------------------

    /** For the ways that show them one after another (else null): IN to come in, OUT to go, total: one round of a loop (0: no loop). */
    function timing(md, n, sec, loop) {
        if (!n || !STEPPED.includes(md)) return null;
        if (md === 'one') {
            const IN = Math.min(0.7, sec * 0.3), OUT = Math.min(0.5, sec * 0.2);
            return { md, n, sec, IN, OUT, lead: OUT * 0.4, total: loop && n > 1 ? n * sec : 0 };
        }
        // they gather, stay a while, fade and start again
        const IN = md === 'feed' ? Math.min(0.6, sec * 0.3) : Math.min(0.8, sec * 0.35);
        const fadeAt = (n - 1) * sec + IN + Math.max(2, sec * 1.5);
        return { md, n, sec, IN, OUT: 0, lead: 0, fadeAt, total: loop && n > 1 ? fadeAt + 1 : 0 };
    }
    /** The picture on at e: {c: round of the loop, j: picture, end?: gathered ones fading to start again}. */
    function where(T, e) {
        e = Math.max(0, e);
        const c = T.total ? Math.floor(e / T.total) : 0, u = e - c * T.total;
        if (T.md === 'one') {
            const j = Math.floor((u + T.lead) / T.sec);
            if (j < T.n) return { c, j };
            return T.total ? { c: c + 1, j: 0 } : { c, j: T.n - 1 };
        }
        if (T.total && u > T.fadeAt) return { c, j: T.n - 1, end: true };
        return { c, j: clamp(Math.floor(u / T.sec), 0, T.n - 1) };
    }
    const fullyIn = (T, c, j) => c * T.total + j * T.sec + T.IN;
    /** Where a pause holds: the picture coming in finishes coming in (fading ones start again first). */
    function holdAt(T, e) {
        if (!T) return e;
        const w = where(T, e);
        return w.end ? fullyIn(T, w.c + 1, 0) : Math.max(e, fullyIn(T, w.c, w.j));
    }
    /** The next (d 1) or previous (d -1) picture from e: {from: where to jump, hold: where it is fully in, back?}, null: none. */
    function stepTo(T, e, d) {
        if (!T) return null;
        const w = where(T, e);
        if (d > 0 && w.end) return { from: Math.max(0, e), hold: fullyIn(T, w.c + 1, 0) };
        let c = w.c, j = w.j + d;
        if (j >= T.n) {
            if (!T.total) return null;
            c++;
            j = 0;
        } else if (j < 0) {
            if (!T.total || c < 1) return null;
            c--;
            j = T.n - 1;
        }
        const s = c * T.total + j * T.sec, hold = s + T.IN;
        // back: the one before comes in again (one by one) or is the newest again
        if (d < 0) return { from: T.md === 'one' ? s + T.OUT * 0.6 + 0.02 : hold, hold, back: true };
        // on: the one on screen goes the way it would (gathered ones fade first when a loop starts again)
        if (T.md === 'one') return { from: s - T.lead, hold };
        return { from: j === 0 ? (c - 1) * T.total + T.fadeAt : s, hold };
    }
    /** Seconds into the reel at stage time t (base: when its scene came on): {e, paused, ck: the play state that counts}. */
    function clockOf(it, t, base, T) {
        const b = Math.max(Number(base) || 0, Number(it.st) || 0);
        const ck = it.ck;
        if (ck && typeof ck === 'object' && Number(ck.a) >= b - 0.05) {
            const p = ck.p === undefined || ck.p === null ? null : Number(ck.p);
            const e = (Number(ck.e) || 0) + t - Number(ck.a);
            return { e: p === null ? e : Math.min(e, p), paused: p !== null, ck };
        }
        if (it.hp && T) return { e: Math.min(t - b, T.IN + 0.05), paused: true, ck: null };
        return { e: t - b, paused: false, ck: null };
    }

    // ------------------------------------------------------------------
    // Where each picture is at a moment, for each way of showing them.
    // e: seconds since the reel started; o: {an, sec, loop, kb, tilt, portrait, seed}.
    // → {draws: [{i, cx, cy, w, h, s, sx, rot, a}] bottom first, bg: [[picture, alpha]]}
    // ------------------------------------------------------------------

    function placer(bw, bh) {
        return (i, cx, cy, w, h, m, x) => ({
            i, cx: cx + m.dx * bw, cy: cy + m.dy * bh, w, h,
            s: m.s * ((x && x.s) || 1), sx: m.sx, rot: m.rot + ((x && x.rot) || 0), a: m.a * (x && x.a !== undefined ? x.a : 1),
        });
    }
    /** The blurred background follows the newest picture, fading in over the one before. */
    function newestBg(top, k, n, wrapped) {
        if (top < 0) return [];
        const prev = top > 0 ? top - 1 : wrapped ? n - 1 : -1;
        return prev >= 0 ? [[prev, 1], [top, k]] : [[top, k]];
    }

    function layOne(list, e, o, bw, bh) {
        const n = list.length, sec = o.sec, T = timing('one', n, sec, o.loop), IN = T.IN, OUT = T.OUT;
        const total = n * sec, exitAt = sec - T.lead;
        const [aw, ah] = o.portrait ? [bw * 0.88, bh * 0.66] : [bw * 0.8, bh * 0.8];
        const put = placer(bw, bh);
        const leaving = [], coming = [];
        let bgOld = -1, bgNew = -1, bgK = 1;
        for (let i = 0; i < n; i++) {
            let u = e - i * sec;
            if (u < 0) continue;
            const stays = n === 1 || (i === n - 1 && !o.loop);
            if (!stays && o.loop) u %= total;
            if (!stays && u >= exitAt + OUT) continue;
            const [w, h] = fitIn(list[i].a, aw, ah);
            const out = !stays && u > exitAt;
            const m = out ? goOut(o.an, (u - exitAt) / OUT) : comeIn(o.an, u / IN);
            const zoom = o.kb ? 1 + 0.05 * clamp(u / (stays ? sec * 1.5 : sec + OUT), 0, 1) : 1;
            const d = put(i, bw / 2, bh / 2, w, h, m, { s: zoom });
            if (out) {
                leaving.push(d);
                bgOld = i;
            } else {
                coming.push(d);
                bgNew = i;
                bgK = clamp(u / IN, 0, 1);
            }
        }
        const bg = [];
        if (bgOld >= 0) bg.push([bgOld, 1]);
        if (bgNew >= 0) bg.push([bgNew, bgK]);
        return { draws: leaving.concat(coming), bg };
    }

    /** Pile, scattered and feed: each arrives `sec` after the one before; looping, they hold, fade and start again. */
    function cycle(T, e) {
        if (!T.total) return { u: e, a: 1, wrapped: false };
        const u = e % T.total;
        return { u, a: u > T.fadeAt ? clamp(1 - (u - T.fadeAt) / 0.6, 0, 1) : 1, wrapped: e >= T.total };
    }

    function layPile(list, e, o, bw, bh) {
        const n = list.length, sec = o.sec, T = timing('pile', n, sec, o.loop), IN = T.IN;
        const { u, a, wrapped } = cycle(T, e);
        const [aw, ah] = o.portrait ? [bw * 0.8, bh * 0.5] : [bw * 0.52, bh * 0.62];
        const put = placer(bw, bh);
        const draws = [];
        let top = -1;
        for (let i = 0; i < n; i++) {
            const s0 = i * sec;
            if (u < s0) break;
            const [w, h] = fitIn(list[i].a, aw, ah);
            const spread = i === 0 ? 0.35 : 1;
            const cx = bw / 2 + rnd(o.seed, i, 1) * bw * (o.portrait ? 0.07 : 0.15) * spread;
            const cy = bh / 2 + rnd(o.seed, i, 2) * bh * (o.portrait ? 0.12 : 0.09) * spread;
            draws.push(put(i, cx, cy, w, h, comeIn(o.an, (u - s0) / IN), { rot: o.tilt ? rnd(o.seed, i, 3) * 0.13 : 0, a }));
            top = i;
        }
        return { draws, bg: newestBg(top, top >= 0 ? clamp((u - top * sec) / IN, 0, 1) : 0, n, wrapped) };
    }

    /** Scattered: the page split into a few more spots than pictures, each picture in a spot of its own (the same in every browser). */
    function scatterSpots(list, o, bw, bh) {
        const n = list.length, slots = n + (n > 2 ? 1 : 0);
        const aw = bw * 0.94, ah = bh * 0.9;
        let best = null;
        for (let cols = 1; cols <= slots; cols++) {
            const rows = Math.ceil(slots / cols), cw = aw / cols, ch = ah / rows;
            let area = 0;
            for (const x of list) {
                const [w, h] = fitIn(x.a, cw * 0.86, ch * 0.86);
                area += w * h;
            }
            if (!best || area > best.area * 1.0001) best = { cols, rows, cw, ch, area };
        }
        const { cols, rows, cw, ch } = best;
        const cells = [];
        for (let i = 0; i < cols * rows; i++) cells.push(i);
        for (let i = cells.length - 1; i > 0; i--) {
            const k = Math.floor(((rnd(o.seed, i, 9) + 1) / 2) * (i + 1)) % (i + 1);
            [cells[i], cells[k]] = [cells[k], cells[i]];
        }
        const x0 = (bw - aw) / 2, y0 = (bh - ah) / 2, mx = bw * 0.015, my = bh * 0.02;
        return list.map((x, i) => {
            const cell = cells[i], r = Math.floor(cell / cols), c = cell % cols;
            const sz = 0.92 + 0.12 * rnd(o.seed, i, 5);
            const [w, h] = fitIn(x.a, Math.min(cw * 0.94 * sz, bw * 0.8), Math.min(ch * 0.94 * sz, bh * 0.8));
            // rows a little apart from each other and every spot a little off its place: no grid to see
            const stagger = cols > 1 && rows > 1 ? (r % 2 ? 0.1 : -0.1) * cw : 0;
            let cx = x0 + (c + 0.5) * cw + stagger + rnd(o.seed, i, 6) * cw * 0.1;
            let cy = y0 + (r + 0.5) * ch + rnd(o.seed, i, 7) * ch * 0.1;
            cx = w + 2 * mx >= bw ? bw / 2 : clamp(cx, mx + w / 2, bw - mx - w / 2);
            cy = h + 2 * my >= bh ? bh / 2 : clamp(cy, my + h / 2, bh - my - h / 2);
            return { cx, cy, w, h, rot: rnd(o.seed, i, 8) * 0.12 };
        });
    }
    function layScatter(list, e, o, bw, bh) {
        const n = list.length, sec = o.sec, T = timing('scatter', n, sec, o.loop), IN = T.IN;
        const { u, a, wrapped } = cycle(T, e);
        const spots = scatterSpots(list, o, bw, bh);
        const put = placer(bw, bh);
        const draws = [];
        let top = -1;
        for (let i = 0; i < n; i++) {
            const s0 = i * sec;
            if (u < s0) break;
            const p = spots[i];
            draws.push(put(i, p.cx, p.cy, p.w, p.h, comeIn(o.an, (u - s0) / IN), { rot: o.tilt ? p.rot : 0, a }));
            top = i;
        }
        return { draws, bg: newestBg(top, top >= 0 ? clamp((u - top * sec) / IN, 0, 1) : 0, n, wrapped) };
    }

    function layFeed(list, e, o, bw, bh) {
        const n = list.length, sec = o.sec, T = timing('feed', n, sec, o.loop), IN = T.IN;
        const { u, a, wrapped } = cycle(T, e);
        const newest = Math.min(n, Math.floor(u / sec) + 1) - 1;
        if (newest < 0) return { draws: [], bg: [] };
        const p = clamp((u - newest * sec) / IN, 0, 1);
        const colW = o.portrait ? bw * 0.86 : bw * 0.46, maxH = bh * (o.portrait ? 0.3 : 0.4), gap = Math.min(bw, bh) * 0.03;
        const put = placer(bw, bh);
        const sizes = [];
        for (let i = 0; i <= newest; i++) sizes.push(fitIn(list[i].a, colW, maxH));
        // the newest comes in at the bottom and pushes the others up
        let y = bh * 0.94 + (1 - easeOut(p)) * (sizes[newest][1] + gap);
        const draws = [];
        for (let i = newest; i >= 0; i--) {
            const [w, h] = sizes[i];
            y -= h;
            const top = y;
            y -= gap;
            if (top + h < 0) break;
            const fade = clamp((top + h * 0.5) / (bh * 0.12), 0, 1); // the oldest fade out at the top
            draws.push(put(i, bw / 2, top + h / 2, w, h, i === newest ? comeIn(o.an, p) : STILL, { rot: o.tilt ? (i % 2 ? 0.025 : -0.025) : 0, a: a * fade }));
        }
        return { draws: draws.reverse(), bg: newestBg(newest, p, n, wrapped) };
    }

    /** All at once: the grid that shows them biggest, each a moment after the one before. */
    function layAll(list, e, o, bw, bh) {
        const n = list.length, IN = 0.7, step = Math.min(0.15, 1.6 / n);
        const aw = bw * 0.92, ah = bh * (o.portrait ? 0.84 : 0.86), gap = Math.min(bw, bh) * 0.035;
        let best = null;
        for (let cols = 1; cols <= n; cols++) {
            const rows = Math.ceil(n / cols);
            const cw = (aw - gap * (cols - 1)) / cols, ch = (ah - gap * (rows - 1)) / rows;
            if (cw <= 0 || ch <= 0) continue;
            let area = 0;
            for (const x of list) {
                const [w, h] = fitIn(x.a, cw * 0.94, ch * 0.94);
                area += w * h;
            }
            if (!best || area > best.area * 1.0001) best = { cols, rows, cw, ch, area };
        }
        if (!best) return { draws: [], bg: [] };
        const { cols, rows, cw, ch } = best;
        const put = placer(bw, bh);
        const y0 = (bh - (rows * ch + (rows - 1) * gap)) / 2;
        const draws = [];
        for (let i = 0; i < n; i++) {
            const k = (e - i * step) / IN;
            if (k <= 0) continue;
            const r = Math.floor(i / cols), c = i % cols;
            const inRow = r === rows - 1 ? n - r * cols : cols;
            const x0 = (bw - (inRow * cw + (inRow - 1) * gap)) / 2;
            const [w, h] = fitIn(list[i].a, cw * 0.94, ch * 0.94);
            draws.push(put(i, x0 + c * (cw + gap) + cw / 2, y0 + r * (ch + gap) + ch / 2, w, h, comeIn(o.an, k), { rot: o.tilt ? rnd(o.seed, i, 3) * 0.06 : 0 }));
        }
        return { draws, bg: [[0, clamp(e / IN, 0, 1)]] };
    }

    /** Scroll by: a row moving right to left, endless unless it plays once. */
    function layScroll(list, e, o, bw, bh) {
        const rowH = bh * (o.portrait ? 0.3 : 0.44), gap = rowH * 0.14;
        const sizes = list.map((x) => fitIn(x.a, bw * (o.portrait ? 0.8 : 0.56), rowH));
        const L = sizes.reduce((sum, [w]) => sum + w + gap, 0);
        const off = bw - e * (bw / (o.sec * 1.5));
        const put = placer(bw, bh);
        const draws = [];
        let k = o.loop ? Math.max(0, Math.floor(-off / L)) : 0;
        for (let guard = 0; guard < 40 && off + k * L < bw; guard++, k++) {
            if (!o.loop && k > 0) break;
            let x = off + k * L;
            sizes.forEach(([w, h], i) => {
                if (x + w > 0 && x < bw) {
                    const alt = i % 2 ? 1 : -1;
                    draws.push(put(i, x + w / 2, bh / 2 + (o.tilt ? alt * rowH * 0.05 : 0), w, h, STILL, { rot: o.tilt ? alt * 0.035 : 0 }));
                }
                x += w + gap;
            });
        }
        return { draws, bg: [[0, clamp(e / 0.6, 0, 1)]] };
    }
    const LAY = { one: layOne, pile: layPile, scatter: layScatter, feed: layFeed, all: layAll, scroll: layScroll };

    // ------------------------------------------------------------------
    // Frames and backgrounds, drawn once per picture and size (then reused)
    // ------------------------------------------------------------------

    function frameSpec(fr, w, h) {
        const m = Math.min(w, h);
        const z = { l: 0, t: 0, r: 0, b: 0, or: 0, ir: 0, fill: null, shadow: false, phone: false };
        switch (fr) {
            case 'card': {
                const b = m * 0.045;
                return Object.assign(z, { l: b, t: b, r: b, b, or: m * 0.06, ir: m * 0.025, fill: '#ffffff', shadow: true });
            }
            case 'polaroid': {
                const b = m * 0.05;
                return Object.assign(z, { l: b, t: b, r: b, b: m * 0.2, or: m * 0.01, fill: '#fbfaf5', shadow: true });
            }
            case 'phone': return Object.assign(z, { l: m * 0.04, t: m * 0.1, r: m * 0.04, b: m * 0.08, or: m * 0.14, ir: m * 0.05, fill: '#15161b', shadow: true, phone: true });
            case 'round': return Object.assign(z, { ir: m * 0.07 });
            case 'none': return z;
            default: return Object.assign(z, { ir: m * 0.03, shadow: true }); // shadow
        }
    }
    function renderFrame(el, fr, w, h) {
        const F = frameSpec(fr, w, h), m = Math.min(w, h);
        const pad = F.shadow ? Math.ceil(m * 0.14) + 2 : 2;
        const ow = w + F.l + F.r, oh = h + F.t + F.b;
        const cv = document.createElement('canvas');
        cv.width = Math.ceil(ow + pad * 2);
        cv.height = Math.ceil(oh + pad * 2);
        const g = cv.getContext('2d');
        // the picture with its corners rounded (a transparent PNG keeps its shape: the shadow follows it)
        const pic = document.createElement('canvas');
        pic.width = w;
        pic.height = h;
        const pg = pic.getContext('2d');
        pg.imageSmoothingQuality = 'high';
        if (F.ir) {
            S.rr(pg, 0, 0, w, h, F.ir);
            pg.clip();
        }
        pg.drawImage(el, 0, 0, w, h);
        const shade = () => {
            g.shadowColor = 'rgba(0,0,0,.4)';
            g.shadowBlur = Math.max(3, m * 0.07);
            g.shadowOffsetY = Math.max(1, m * 0.028);
        };
        if (F.fill) {
            g.save();
            if (F.shadow) shade();
            S.rr(g, pad, pad, ow, oh, F.or);
            g.fillStyle = F.fill;
            g.fill();
            g.restore();
            if (F.phone) {
                // a thin light edge and the speaker slot at the top
                g.save();
                const lw = Math.max(1, m * 0.006);
                g.strokeStyle = 'rgba(255,255,255,.18)';
                g.lineWidth = lw;
                S.rr(g, pad + lw / 2, pad + lw / 2, ow - lw, oh - lw, F.or);
                g.stroke();
                const sw = Math.min(ow * 0.24, m * 0.3), sh = Math.max(2, F.t * 0.18);
                g.fillStyle = 'rgba(255,255,255,.16)';
                S.rr(g, pad + ow / 2 - sw / 2, pad + F.t * 0.45 - sh / 2, sw, sh, sh / 2);
                g.fill();
                g.restore();
            }
            g.drawImage(pic, pad + F.l, pad + F.t);
        } else {
            g.save();
            if (F.shadow) shade();
            g.drawImage(pic, pad, pad);
            g.restore();
        }
        return { cv, cx: pad + F.l + w / 2, cy: pad + F.t + h / 2, px: cv.width * cv.height };
    }
    const frames = new Map(); // picture|frame|size -> {cv, cx, cy, px}, the oldest dropped past FRAME_PX pixels
    let framePx = 0;
    const FRAME_PX = 18e6;
    function framedPic(el, key, fr, w, h) {
        w = Math.max(4, Math.round(w));
        h = Math.max(4, Math.round(h));
        const ck = key + '|' + fr + '|' + w + 'x' + h;
        let c = frames.get(ck);
        if (c) {
            frames.delete(ck);
            frames.set(ck, c);
            return c;
        }
        c = renderFrame(el, fr, w, h);
        frames.set(ck, c);
        framePx += c.px;
        while (framePx > FRAME_PX && frames.size > 1) {
            const [k0, v0] = frames.entries().next().value;
            frames.delete(k0);
            framePx -= v0.px;
        }
        return c;
    }
    const dimsOf = (el) => (el ? [el.naturalWidth || el.videoWidth || el.width || 0, el.naturalHeight || el.videoHeight || el.height || 0] : [0, 0]);
    const blurs = new Map(); // picture -> a small, soft copy for the background
    function blurOf(el, key) {
        let c = blurs.get(key);
        if (c) return c;
        const [w, h] = dimsOf(el);
        if (!w || !h) return null;
        const a = w / h;
        const step = (src, W, blur) => {
            const cv = document.createElement('canvas');
            cv.width = W;
            cv.height = Math.max(1, Math.round(W / a));
            const g = cv.getContext('2d');
            g.imageSmoothingEnabled = true;
            g.imageSmoothingQuality = 'high';
            if (blur && 'filter' in g) g.filter = 'blur(' + blur + 'px)';
            g.drawImage(src, 0, 0, cv.width, cv.height);
            return cv;
        };
        // small, then up in steps: soft even where the canvas has no blur filter
        c = step(step(step(el, 20, 0), 80, 2), 320, 6);
        blurs.set(key, c);
        if (blurs.size > 40) blurs.delete(blurs.keys().next().value);
        return c;
    }
    function drawBack(g, it, box, bg, list) {
        const [x, y, w, h] = box;
        const bk = pick(BACKS, it.bk, 'blur');
        if (bk === 'none') return;
        if (bk === 'blur') {
            g.fillStyle = '#121318';
            g.fillRect(x, y, w, h);
            for (const [i, a] of bg) {
                const p = list[i];
                const b = p && p.el && a > 0 ? blurOf(p.el, p.key) : null;
                if (!b) continue;
                g.save();
                g.globalAlpha *= clamp(a, 0, 1);
                S.drawFit(g, b, x - w * 0.05, y - h * 0.05, w * 1.1, h * 1.1, 'cover');
                g.restore();
            }
            g.fillStyle = 'rgba(14,14,20,.34)';
            g.fillRect(x, y, w, h);
            return;
        }
        let fill;
        if (bk === 'brand') {
            const b = Meet.brandColors();
            fill = g.createLinearGradient(x, y, x + w, y + h);
            fill.addColorStop(0, b.primary);
            fill.addColorStop(1, b.accent);
        } else if (bk === 'dark' || bk === 'light') {
            fill = g.createRadialGradient(x + w / 2, y + h * 0.42, 0, x + w / 2, y + h / 2, Math.max(w, h) * 0.75);
            fill.addColorStop(0, bk === 'dark' ? '#2c2e3b' : '#fffdf7');
            fill.addColorStop(1, bk === 'dark' ? '#0e0f14' : '#e9e2d0');
        } else {
            fill = HEX.test(it.bkc || '') ? it.bkc : Meet.brandColors().primary;
        }
        g.fillStyle = fill;
        g.fillRect(x, y, w, h);
    }

    // ------------------------------------------------------------------
    // Drawing the reel
    // ------------------------------------------------------------------

    function drawReel(g, it, box, ctx) {
        const [bx, by, bw, bh] = box;
        if (bw < 4 || bh < 4) return;
        const pics = picsOf(it);
        const list = pics.map((p, i) => {
            const el = p._el || SC.imageFor({ id: it.id + ':' + (p.mid || i), src: p.src });
            const [w, h] = dimsOf(el);
            return { el, key: 'p' + (p._key || p.mid || p.src), a: w && h ? w / h : Number(p.w) > 0 && Number(p.h) > 0 ? p.w / p.h : 1 };
        });
        if (!list.some((x) => x.el)) {
            if (ctx.f) ctx.f.missing.add(it.id); // no pictures yet, or none has loaded
            return;
        }
        const md = pick(MODES, it.md, 'one');
        const o = { an: pick(INS, it.an, 'pop'), sec: runSec(it), loop: it.lp !== 0, kb: it.kb !== 0, tilt: tiltOf(it), portrait: bh > bw * 1.05, seed: it.id + (it.sd ? '~' + it.sd : '') };
        const t = Number(ctx.t) || 0;
        const clock = clockOf(it, t, ctx.base, timing(md, list.length, o.sec, o.loop));
        const e = clock.e;
        const plan = e >= 0 ? LAY[md](list, e, o, bw, bh) : { draws: [], bg: [] };
        // a jump back: what was on screen fades away over it
        let ghost = [], ghostA = 0;
        const ck = clock.ck;
        if (ck && ck.f !== undefined && Number(ck.f) >= 0) {
            const k = (t - Number(ck.a)) / 0.4;
            if (k >= 0 && k < 1) {
                const now = new Map(plan.draws.map((d) => [d.i, d]));
                ghost = LAY[md](list, Number(ck.f), o, bw, bh).draws.filter((d) => {
                    const n = now.get(d.i);
                    return !n || Math.abs(n.cx - d.cx) > 0.5 || Math.abs(n.cy - d.cy) > 0.5 || Math.abs(n.s - d.s) > 0.01;
                });
                ghostA = 1 - easeOut(k);
            }
        }
        const fr = pick(FRAMES, it.fr, 'shadow');
        const full = ctx.tile || (bx <= 0.5 && by <= 0.5 && bw >= S.W - 1 && bh >= S.H - 1);
        g.save();
        S.rr(g, bx, by, bw, bh, full ? 0 : Math.min(bw, bh) * 0.03);
        g.clip();
        drawBack(g, it, box, plan.bg, list);
        g.translate(bx, by);
        const paint = (draws, alpha) => {
            for (const d of draws) {
                const p = list[d.i];
                if (!p || !p.el || d.a * alpha <= 0.004 || d.w < 2 || d.h < 2 || d.s <= 0.01) continue;
                const fp = framedPic(p.el, p.key, fr, d.w, d.h);
                g.save();
                g.globalAlpha *= Math.min(1, d.a) * alpha;
                g.translate(d.cx, d.cy);
                if (d.rot) g.rotate(d.rot);
                if (d.s !== 1 || d.sx !== 1) g.scale(d.s * d.sx, d.s);
                g.drawImage(fp.cv, -fp.cx, -fp.cy);
                g.restore();
            }
        };
        paint(plan.draws, 1);
        if (ghost.length) paint(ghost, ghostA);
        g.restore();
    }
    RL.draw = drawReel;

    // ------------------------------------------------------------------
    // The Studio: its settings, with each choice as a small moving picture
    // ------------------------------------------------------------------

    let samples = null;
    /** Stand-in pictures for the choices while the reel has none: comment cards and a photo. */
    function samplePics() {
        if (samples) return samples;
        const card = (avatar, nameW, lines, heart) => {
            const cv = document.createElement('canvas');
            cv.width = 260;
            cv.height = 60 + lines.length * 18;
            const g = cv.getContext('2d');
            g.fillStyle = '#ffffff';
            S.rr(g, 0, 0, cv.width, cv.height, 18);
            g.fill();
            g.fillStyle = avatar;
            g.beginPath();
            g.arc(32, 32, 17, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#1c1d16';
            S.rr(g, 60, 20, nameW, 11, 5.5);
            g.fill();
            g.fillStyle = '#cfcabd';
            lines.forEach((lw, i) => {
                S.rr(g, 60, 42 + i * 18, lw, 9, 4.5);
                g.fill();
            });
            if (heart) {
                g.fillStyle = '#ff4d6d';
                const hx = 234, hy = cv.height - 20;
                g.beginPath();
                g.moveTo(hx, hy + 6);
                g.bezierCurveTo(hx - 12, hy - 2, hx - 6, hy - 11, hx, hy - 4);
                g.bezierCurveTo(hx + 6, hy - 11, hx + 12, hy - 2, hx, hy + 6);
                g.fill();
            }
            return cv;
        };
        const photo = () => {
            const cv = document.createElement('canvas');
            cv.width = 300;
            cv.height = 200;
            const g = cv.getContext('2d');
            const sky = g.createLinearGradient(0, 0, 0, 200);
            sky.addColorStop(0, '#7cc4ff');
            sky.addColorStop(1, '#ffe7a3');
            g.fillStyle = sky;
            g.fillRect(0, 0, 300, 200);
            g.fillStyle = '#ffd43b';
            g.beginPath();
            g.arc(214, 70, 30, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#e9a15b';
            g.beginPath();
            g.moveTo(0, 200);
            g.quadraticCurveTo(80, 110, 170, 160);
            g.quadraticCurveTo(240, 120, 300, 150);
            g.lineTo(300, 200);
            g.fill();
            g.fillStyle = '#c4703a';
            g.beginPath();
            g.moveTo(0, 200);
            g.quadraticCurveTo(130, 150, 300, 190);
            g.lineTo(300, 200);
            g.fill();
            return cv;
        };
        samples = [
            { _el: card('#ff7a59', 92, [170, 120], true), _key: 'sample1' },
            { _el: photo(), _key: 'sample2' },
            { _el: card('#4c8dff', 70, [180, 150, 90], false), _key: 'sample3' },
            { _el: card('#b06bff', 110, [140], true), _key: 'sample4' },
        ];
        return samples;
    }
    /** The reel's own pictures that have loaded (up to 4), else the stand-ins. */
    function tilePics(it) {
        const out = [];
        picsOf(it).forEach((p, i) => {
            const el = out.length < 4 && SC.imageFor({ id: it.id + ':' + (p.mid || i), src: p.src });
            if (el) out.push({ _el: el, _key: p.mid || p.src });
        });
        return out.length ? out : samplePics();
    }

    let tileId = null, tileRaf = 0, tileLast = 0;
    const tilesSoon = () => {
        if (!tileRaf) tileRaf = requestAnimationFrame(paintTiles);
    };
    function paintTiles(now) {
        tileRaf = 0;
        const list = document.querySelectorAll('canvas[data-rl-tile]');
        const f = list.length && tileId && Meet.studio && Meet.studio.findItem ? Meet.studio.findItem(tileId) : null;
        if (!f) return;
        if (now - tileLast >= 40) {
            tileLast = now;
            const pics = tilePics(f.item);
            for (const cv of list) {
                try {
                    paintTile(cv, f.item, pics, now);
                } catch (e) { /* a picture that will not draw: the next frame tries again */ }
            }
        }
        tileRaf = requestAnimationFrame(paintTiles);
    }
    function paintTile(cv, base, pics, now) {
        const w = cv.clientWidth, h = cv.clientHeight;
        if (!w || !h) return;
        const f = cv.dataset.f, k = cv.dataset.k;
        const moving = f === 'md' || f === 'an';
        const sig = [w, h, base.md, base.an, base.bk, base.bkc, base.fr, base.tl, pics.map((p) => p._key).join()].join('|');
        if (!moving && cv._sig === sig) return;
        cv._sig = sig;
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        const W = Math.round(w * dpr), H = Math.round(h * dpr);
        if (cv.width !== W || cv.height !== H) {
            cv.width = W;
            cv.height = H;
        }
        const g = cv.getContext('2d');
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, W, H);
        const it = { id: 'tile', md: base.md, an: base.an, bk: base.bk, bkc: base.bkc, fr: base.fr, tl: base.tl, kb: 0, sec: 1, pics };
        it[f] = k;
        let t = now / 1000;
        if (f === 'an') {
            it.md = 'one';
            it.sec = 1.5;
            it.pics = pics.length > 1 ? pics.slice(0, 2) : [pics[0], pics[0]];
        } else if (f === 'md') {
            it.sec = k === 'scroll' ? 1.6 : 1;
            if (k === 'all') t %= 3.2;
        } else {
            it.md = 'one';
            it.lp = 0;
            it.pics = pics.slice(0, 1);
            t = 3;
        }
        if (it.bk === 'none') {
            // what a scene might show behind it
            const bg = g.createLinearGradient(0, 0, W, H);
            bg.addColorStop(0, '#3a3f7a');
            bg.addColorStop(1, '#17182f');
            g.fillStyle = bg;
            g.fillRect(0, 0, W, H);
        }
        drawReel(g, it, [0, 0, W, H], { t, base: 0, now, f: { missing: new Set() }, tile: true });
    }

    function tiles(f, label, list, cur) {
        const ar = clamp((S.W / S.H) || 16 / 9, 0.56, 1.8).toFixed(3);
        return '<div class="mt-pro-sub">' + esc(label) + '</div><div class="mt-lk-looks mt-rl-tiles" role="radiogroup" aria-label="' + esc(label) + '">'
            + list.map(([k, l]) => '<button type="button" role="radio" aria-checked="' + (cur === k) + '" class="' + (cur === k ? 'active' : '') + '" data-pro="rl-pick" data-f="' + f + '" data-k="' + k + '" title="' + esc(l) + '"><canvas data-rl-tile data-f="' + f + '" data-k="' + k + '" style="aspect-ratio:' + ar + '" aria-hidden="true"></canvas><span>' + esc(l) + '</span></button>').join('')
            + '</div>';
    }
    const safeSrc = (src) => (/^https?:\/\//i.test(String(src || '')) ? String(src) : '');

    /** The edited scene's own music (the reel's settings change it). */
    function sceneMusic() {
        const v = Meet.lookView ? Meet.lookView() : S.scene;
        const m = v && v.music;
        return m && (m.yt || m.url) ? m : null;
    }
    function musicHtml() {
        const m = sceneMusic();
        let h = '<div class="mt-pro-sub">Music while this scene shows</div>';
        if (m) {
            const vol = Math.round((m.volume === undefined ? 0.35 : Number(m.volume)) * 100);
            const title = m.title && m.title !== 'YouTube' ? m.title : m.yt ? 'A YouTube song (its name shows once it plays)' : 'A song';
            h += '<div class="mt-rl-song"><i class="bx ' + (m.yt ? 'bxl-youtube' : 'bx-music') + '"></i><span>' + esc(title) + '</span><button type="button" class="mt-icon-btn" data-pro="rl-song-off" title="Remove the music"><i class="bx bx-x"></i></button></div>'
                + '<label class="mt-pro-range"><span>Music volume <b data-rl-vol>' + vol + '%</b></span><input type="range" class="form-range" data-rl-music="vol" min="0" max="100" value="' + vol + '" aria-label="Music volume"></label>'
                + '<label class="form-check form-switch mt-pro-check"><input type="checkbox" class="form-check-input" data-rl-music="fs"' + (m.fs ? ' checked' : '') + '><span>Start the song over each time this scene comes on</span></label>';
        }
        h += '<div class="mt-rl-yt"><input class="form-control form-control-sm" data-rl-yt maxlength="300" inputmode="url" autocomplete="off" placeholder="' + (m ? 'Paste a YouTube link to change it' : 'Paste a YouTube link') + '" aria-label="YouTube link for the music"><button type="button" class="btn btn-sm btn-outline-light" data-pro="rl-yt">' + (m ? 'Change' : 'Add') + '</button></div>'
            + '<div class="mt-pro-note">It plays for everyone in the meeting while this scene is on, in YouTube’s own small player in the corner. YouTube sound can’t be recorded, so it isn’t in recordings, live videos or what a webinar audience hears; a song from your library under Background music is.</div>';
        return h;
    }

    function props(it, H) {
        tileId = it.id;
        const pics = picsOf(it);
        const md = pick(MODES, it.md, 'one'), an = pick(INS, it.an, 'pop'), bk = pick(BACKS, it.bk, 'blur'), fr = pick(FRAMES, it.fr, 'shadow');
        const lib = canLib();
        let h = '<div class="mt-pro-sub">Pictures <span class="mt-hint">(' + pics.length + ' of ' + MAX_PICS + ', shown in this order)</span></div><div class="mt-rl-pics">'
            + pics.map((p, i) => {
                const src = safeSrc(p.src);
                return '<div class="mt-rl-pic">' + (src ? '<img src="' + esc(src) + '" alt="Picture ' + (i + 1) + '" loading="lazy">' : '<i class="bx bx-image"></i>') + '<span class="mt-rl-num">' + (i + 1) + '</span>'
                    + '<div class="mt-rl-bar"><button type="button" data-pro="rl-move" data-i="' + i + '" data-d="-1" title="Show it earlier" aria-label="Show picture ' + (i + 1) + ' earlier"' + (i ? '' : ' disabled') + '><i class="bx bx-chevron-left"></i></button>'
                    + '<button type="button" data-pro="rl-del" data-i="' + i + '" title="Take it out of the reel" aria-label="Take picture ' + (i + 1) + ' out"><i class="bx bx-x"></i></button>'
                    + '<button type="button" data-pro="rl-move" data-i="' + i + '" data-d="1" title="Show it later" aria-label="Show picture ' + (i + 1) + ' later"' + (i < pics.length - 1 ? '' : ' disabled') + '><i class="bx bx-chevron-right"></i></button></div></div>';
            }).join('')
            + (lib && pics.length < MAX_PICS ? '<button type="button" class="mt-rl-add" data-pro="rl-add"><i class="bx bx-plus"></i><span>Add pictures</span></button>' : '')
            + '</div>';
        if (!lib) h += '<div class="mt-pro-note">The pictures come from the room owner’s library, so the owner adds them.</div>';
        else if (!pics.length) h += '<div class="mt-pro-note">Add screenshots of comments and questions, photos or the points you want to make (PNG, JPG, WebP or GIF), several at once if you like.</div>';
        const stepped = STEPPED.includes(md);
        if (pics.length) {
            h += '<div class="mt-pro-sub">Play</div><div class="mt-pro-row mt-pro-quick mt-sl-flip mt-rl-play" data-rl-ctl="' + esc(it.id) + '">'
                + (stepped ? '<button type="button" data-pro="rl-ctl" data-rl-do="prev" title="Previous picture"><i class="bx bx-chevron-left"></i>Previous</button>' : '')
                + '<button type="button" data-pro="rl-ctl" data-rl-do="toggle" title="Pause"><i class="bx bx-pause"></i><span data-rl-lab>Pause</span></button>'
                + '<span data-rl-pos></span>'
                + (stepped ? '<button type="button" data-pro="rl-ctl" data-rl-do="next" title="Next picture">Next<i class="bx bx-chevron-right"></i></button>' : '')
                + '</div>';
        }
        if (stepped) h += H.check('hp', 'Wait for me: start paused on the first picture, go on with Next or Play', !!it.hp);
        h += H.check('pb', 'Player bar over the stage for hosts', it.pb !== 0);
        if (pics.length) h += '<div class="mt-pro-note">' + (stepped ? 'Pause holds the picture on screen for everyone, so you can read it out; Next brings the next one in. ' : '') + 'While this scene is live, hosts play and pause with the bar over the stage' + (stepped ? ', or Space and the arrow keys' : ' or Space') + '. Each time the scene comes on, the reel starts from the first picture.</div>';
        h += tiles('md', 'How they show', MODES, md);
        if (md !== 'scroll') h += tiles('an', 'How each one comes in', INS, an);
        if (md !== 'all') h += H.select('sec', md === 'scroll' ? 'Seconds each picture takes to cross' : md === 'one' ? 'Seconds for each picture' : 'Seconds before the next one', String(secOf(it)), SECS);
        h += tiles('bk', 'Background', BACKS, bk);
        if (bk === 'color') h += H.colour('bkc', 'Background colour', HEX.test(it.bkc || '') ? it.bkc : Meet.brandColors().primary);
        else if (bk === 'none') h += '<div class="mt-pro-note">The scene’s own backdrop (and anything under the reel) shows behind the pictures.</div>';
        h += tiles('fr', 'Frame', FRAMES, fr);
        if (md === 'one') h += H.check('kb', 'Slow zoom while each one shows', it.kb !== 0);
        else h += H.check('tl', 'Tilt them a little', tiltOf(it));
        if (md !== 'all') h += H.check('lp', md === 'scroll' ? 'Keep scrolling (the first comes round again)' : 'Start again after the last one', it.lp !== 0);
        h += '<div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="rl-again">Play it again</button>'
            + (md === 'pile' || md === 'scatter' ? '<button type="button" data-pro="rl-shuffle" title="Put the pictures in new places">Shuffle the places</button>' : '')
            + '</div>'
            + musicHtml()
            + '<div class="mt-pro-note">The reel is drawn into the stage, so recordings, live videos and webinars show it. To stay on screen while it plays, add a Camera source above it.</div>';
        tilesSoon();
        syncSoon();
        return h;
    }

    /** New music for the reel's scene from a YouTube link: it starts over each time the scene comes on. */
    function useSong(text) {
        const id = Meet.yt && Meet.yt.parse(text);
        if (!id) {
            Meet.toast('error', 'That does not look like a YouTube link. Copy it from the address bar or the Share button.');
            return false;
        }
        const start = Math.max(0, Number(Meet.yt.startOf(text)) || 0);
        Meet.editLook((st) => {
            const was = st.music || {};
            const m = { yt: id, title: 'YouTube', startedAt: round(Meet.stageT() - start, 100), volume: was.volume !== undefined ? was.volume : 0.35, loop: true, duck: was.duck !== false, fs: 1 };
            if (start > 0) m.s0 = start;
            st.music = m;
        });
        return true;
    }

    let volTimer = null;
    document.addEventListener('input', (e) => {
        const el = e.target;
        if (!el || !el.dataset || el.dataset.rlMusic !== 'vol') return;
        const v = clamp(Number(el.value) / 100, 0, 1);
        const lab = el.closest('label') && el.closest('label').querySelector('[data-rl-vol]');
        if (lab) lab.textContent = Math.round(v * 100) + '%';
        clearTimeout(volTimer);
        volTimer = setTimeout(() => Meet.editLook((st) => {
            if (st.music) st.music.volume = round(v, 100);
        }), 200);
    });
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (!el || !el.dataset || el.dataset.rlMusic !== 'fs') return;
        Meet.editLook((st) => {
            if (!st.music) return;
            if (el.checked) st.music.fs = 1;
            else delete st.music.fs;
        });
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' || !e.target || !e.target.matches || !e.target.matches('[data-rl-yt]')) return;
        e.preventDefault();
        const b = e.target.parentNode && e.target.parentNode.querySelector('[data-pro="rl-yt"]');
        if (b) b.click();
    });

    // ------------------------------------------------------------------
    // Playing it: Play, Pause, Next, Previous, Play it again (the bar over
    // the stage, the settings' buttons and the keys all come here)
    // ------------------------------------------------------------------

    const presenter = () => Meet.isHost() && !!Meet.me && Meet.me.status === 'in';
    /** The reel with this id and the scene it is in. */
    function findReel(id) {
        if (!SC.has(S.scene)) return null;
        for (const s of SC.list(S.scene)) for (const it of s.items || []) if (it.id === id && it.t === 'reel') return { item: it, scene: s };
        return null;
    }
    /** The reel the bar plays: the picked one of the live scene, else its top one (not when its bar is turned off). */
    function onAir() {
        const live = SC.has(S.scene) ? SC.live(S.scene) : null;
        const items = ((live && live.items) || []).filter((it) => it.t === 'reel' && !it.hide && it.pb !== 0 && picsOf(it).length);
        if (!items.length) return null;
        const ST = Meet.studio;
        return { item: (ST && ST.sel && items.find((x) => x.id === ST.sel)) || items[items.length - 1], scene: live };
    }
    /** How a reel is playing now: which picture, paused, whether there is one before and after. */
    function stateOf(it, sceneId, t) {
        const n = picsOf(it).length, md = pick(MODES, it.md, 'one');
        const T = timing(md, n, runSec(it), it.lp !== 0);
        let base = sceneId && SC.baseOf ? SC.baseOf(sceneId) : null;
        if (base === null || base === undefined) base = t; // not on screen: it would start from the first
        const c = clockOf(it, t, base, T);
        const w = T ? where(T, c.e) : null;
        return { n, md, T, e: c.e, paused: c.paused, ck: c.ck, j: w ? w.j : -1, prev: !!stepTo(T, c.e, -1), next: !!stepTo(T, c.e, 1) };
    }
    /** what: toggle, play, pause, next, prev or again, for everyone. */
    function control(id, what) {
        const f = findReel(id);
        if (!f || !Meet.isHost()) return;
        if (what === 'again') {
            again(id);
            return;
        }
        const t = round(Meet.stageT(), 100);
        const s = stateOf(f.item, f.scene.id, t);
        if (!s.n) return;
        if (what === 'toggle') what = s.paused ? 'play' : 'pause';
        let ck;
        if (what === 'pause') ck = { a: t, e: s.e, p: holdAt(s.T, s.e + 0.25) }; // a moment ahead: it stops in step on the others' screens
        else if (what === 'play') ck = { a: t, e: s.e };
        else if (what === 'next' || what === 'prev') {
            const to = stepTo(s.T, s.e, what === 'next' ? 1 : -1);
            if (!to) return;
            ck = { a: t, e: to.from };
            if (s.paused) ck.p = to.hold;
            if (to.back) ck.f = Math.max(0, s.e);
        } else return;
        for (const k of Object.keys(ck)) ck[k] = round(ck[k], 100);
        Meet.editScene((sc) => {
            for (const sn of sc.scenes || []) for (const x of sn.items || []) if (x.id === id) x.ck = Object.assign({}, ck);
        });
        syncSoon();
    }
    /** Play it again: from the first picture, and on air the song that starts with the scene starts again with it. */
    function again(id) {
        const f = findReel(id);
        if (!f || !Meet.isHost()) return;
        const at = round(Meet.stageT() + 0.2, 100);
        const live = !!(SC.isLive && SC.isLive(S.scene, f.scene.id));
        Meet.editScene((sc) => {
            for (const sn of sc.scenes || []) {
                for (const x of sn.items || []) {
                    if (x.id !== id) continue;
                    x.st = at;
                    delete x.ck;
                }
            }
            const m = live ? sc.music : null;
            if (m && m.fs) {
                m.startedAt = round(at - (Number(m.s0) || 0), 100);
                m.pausedAt = null;
            }
        });
        syncSoon();
    }
    /** A setting that changes how the reel starts: the one on screen carries on as it is. */
    function keepGoing(it) {
        const f = findReel(it.id);
        const t = round(Meet.stageT(), 100);
        const s = stateOf(it, f ? f.scene.id : null, t);
        if (!s.n || s.ck) return;
        const e = round(s.e, 100);
        it.ck = s.paused ? { a: t, e, p: e } : { a: t, e };
    }
    Object.assign(RL, { control, stateOf });

    let bar = null, uiAt = 0, uiTimer = 0;
    function ensureBar() {
        if (bar) return bar;
        const box = document.getElementById('mtStageBox');
        if (!box) return null;
        bar = document.createElement('div');
        bar.className = 'mt-present-bar mt-rl-player';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Picture reel');
        bar.hidden = true;
        bar.innerHTML = '<button type="button" data-rl-do="prev" title="Previous picture (←)" aria-label="Previous picture"><i class="bx bx-chevron-left"></i></button>'
            + '<button type="button" data-rl-do="toggle" title="Pause (Space)" aria-label="Pause"><i class="bx bx-pause"></i></button>'
            + '<span class="mt-pb-pos" data-rl-pos aria-live="polite"></span>'
            + '<button type="button" data-rl-do="next" title="Next picture (→)" aria-label="Next picture"><i class="bx bx-chevron-right"></i></button>'
            + '<i class="mt-pb-sep" aria-hidden="true"></i>'
            + '<button type="button" data-rl-do="again" title="Play it again from the first picture" aria-label="Play it again"><i class="bx bx-revision"></i></button>';
        box.appendChild(bar);
        bar.addEventListener('click', (e) => {
            e.stopPropagation();
            const b = e.target.closest('[data-rl-do]');
            const on = onAir();
            if (b && on && !b.disabled) control(on.item.id, b.dataset.rlDo);
        });
        return bar;
    }
    /** The buttons of the bar or the settings, as the reel plays now. */
    function fill(root, it, sceneId, t) {
        const s = stateOf(it, sceneId, t);
        const stepped = !!s.T;
        const layer = root === bar ? document.querySelector('.mt-studio-layer') : null; // the Studio's preview is up: say this is the live one
        const pos = (layer && !layer.hidden ? 'Live · ' : '') + (stepped ? 'Picture ' + (s.j + 1) + ' of ' + s.n : s.n === 1 ? '1 picture' : s.n + ' pictures');
        const posEl = root.querySelector('[data-rl-pos]');
        if (posEl && posEl.textContent !== pos) posEl.textContent = pos;
        for (const [k, ok] of [['prev', s.prev], ['next', s.next]]) {
            const b = root.querySelector('[data-rl-do="' + k + '"]');
            if (!b) continue;
            b.hidden = !stepped;
            b.disabled = !ok;
        }
        const tg = root.querySelector('[data-rl-do="toggle"]');
        const lab = s.paused ? 'Play' : 'Pause';
        if (tg && tg.dataset.state !== lab) {
            tg.dataset.state = lab;
            const i = tg.querySelector('i');
            if (i) i.className = 'bx ' + (s.paused ? 'bx-play' : 'bx-pause');
            const l = tg.querySelector('[data-rl-lab]');
            if (l) l.textContent = lab;
            tg.setAttribute('aria-label', lab);
            tg.title = lab + (root === bar ? ' (Space)' : '');
        }
        root.classList.toggle('is-paused', s.paused);
    }
    function syncUi() {
        uiAt = performance.now();
        const t = Meet.stageT();
        const el = ensureBar();
        if (el) {
            const ST = Meet.studio;
            const on = presenter() && !(ST && ST.editing) ? onAir() : null;
            el.hidden = !on;
            if (on) {
                fill(el, on.item, on.scene.id, t);
                // the slides' and the deck's bars sit at the bottom too: this one goes above them
                let up = 0;
                for (const x of document.querySelectorAll('.mt-present-bar:not(.mt-rl-player)')) if (!x.hidden) up = Math.max(up, x.classList.contains('is-raised') ? 2 : 1);
                el.classList.toggle('is-raised', up === 1);
                el.classList.toggle('is-raised-2', up > 1);
            }
        }
        for (const row of document.querySelectorAll('[data-rl-ctl]')) {
            const f = findReel(row.dataset.rlCtl);
            if (f) fill(row, f.item, f.scene.id, t);
        }
    }
    const syncSoon = () => {
        clearTimeout(uiTimer);
        uiTimer = setTimeout(syncUi, 30);
    };
    Meet.on('rendered', () => {
        if (performance.now() - uiAt > 200) syncUi();
    });
    Meet.on('scene-applied', () => syncSoon());

    const isTyping = (el) => {
        const tag = ((el && el.tagName) || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || !!(el && el.isContentEditable);
    };
    let lastKey = 0;
    document.addEventListener('keydown', (e) => {
        // a deck on air takes the arrows first (meet-decks.js)
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
        const fwd = e.key === 'ArrowRight' || e.key === 'PageDown', back = e.key === 'ArrowLeft' || e.key === 'PageUp', space = e.key === ' ';
        if ((!fwd && !back && !space) || (space && e.repeat)) return;
        const ST = Meet.studio;
        if (!presenter() || (ST && ST.editing) || isTyping(e.target) || document.querySelector('.modal.show')) return;
        const inside = '.dropdown-menu, [role="menu"], [role="listbox"], [role="tablist"], [role="dialog"]' + (space ? ', button, a, summary, [role="button"], [role="radio"], [role="checkbox"]' : '');
        if (e.target && e.target.closest && e.target.closest(inside)) return;
        if (Meet.expand && Meet.expand.current && Meet.expand.current()) return;
        const on = onAir();
        if (!on || (!space && !STEPPED.includes(pick(MODES, on.item.md, 'one')))) return;
        e.preventDefault();
        const now = performance.now();
        if (now - lastKey < 140) return;
        lastKey = now;
        control(on.item.id, space ? 'toggle' : fwd ? 'next' : 'prev');
    });

    SC.register('reel', {
        label: 'Picture reel',
        icon: 'bx-images',
        add: canLib,
        waiting: 'no pictures yet, or they are loading',
        defaults: () => ({ x: 0, y: 0, w: 1, h: 1, pics: [], md: 'one', an: 'pop', sec: 4, bk: 'blur', fr: 'shadow', st: round(Meet.stageT(), 100) }),
        draw: drawReel,
        onAdd(ST) {
            if (!canLib()) return;
            const id = ST.addItem('reel');
            if (id) ST.openPicker('image', null, id);
        },
        props,
        setField(it, key, raw, checked) {
            if (key === 'sec') {
                const n = Number(raw);
                if (keys(SECS).includes(n)) it.sec = n;
            } else if (key === 'bkc') {
                if (HEX.test(String(raw))) it.bkc = String(raw).toLowerCase();
            } else if (key === 'kb') {
                if (checked) delete it.kb;
                else it.kb = 0;
            } else if (key === 'tl') {
                it.tl = checked ? 1 : 0;
            } else if (key === 'lp') {
                if (checked) delete it.lp;
                else it.lp = 0;
            } else if (key === 'pb') {
                if (checked) delete it.pb;
                else it.pb = 0;
            } else if (key === 'hp') {
                keepGoing(it); // it is for the next start: the reel on screen does not jump
                if (checked) it.hp = 1;
                else delete it.hp;
            }
        },
        /** The Studio's picker adds a picture from the library: '' when added, else why not. */
        append(it, p) {
            if (!Array.isArray(it.pics)) it.pics = [];
            if (it.pics.length >= MAX_PICS) return 'A reel holds ' + MAX_PICS + ' pictures. Take one out to add another.';
            if (p.mid && it.pics.some((x) => x && x.mid === p.mid)) return 'That picture is in the reel already.';
            const o = { mid: p.mid, src: p.src };
            if (Number(p.w) > 0 && Number(p.h) > 0) {
                o.w = Number(p.w);
                o.h = Number(p.h);
            }
            it.pics.push(o);
            return '';
        },
        /** The library pictures already in it (the picker marks them). */
        picked(it) {
            return new Set(picsOf(it).map((p) => p.mid).filter(Boolean));
        },
        action(name, it, b, ST) {
            if (name === 'rl-add') {
                ST.openPicker('image', null, it.id);
            } else if (name === 'rl-move' || name === 'rl-del') {
                const i = Number(b.dataset.i), d = Number(b.dataset.d) || 0;
                ST.pushUndo();
                ST.mutate(it.id, (x) => {
                    const list = Array.isArray(x.pics) ? x.pics : [];
                    if (name === 'rl-del') list.splice(i, 1);
                    else if (list[i] && list[i + d]) [list[i], list[i + d]] = [list[i + d], list[i]];
                }, true);
                ST.renderProps();
            } else if (name === 'rl-pick') {
                const lists = { md: MODES, an: INS, bk: BACKS, fr: FRAMES };
                const f = b.dataset.f, k = b.dataset.k;
                if (!lists[f] || !keys(lists[f]).includes(k)) return;
                ST.pushUndo();
                ST.mutate(it.id, (x) => {
                    x[f] = k;
                    if (f === 'md') {
                        // a new way of showing them starts from the first
                        x.st = round(Meet.stageT() + 0.1, 100);
                        delete x.ck;
                    }
                }, true);
                ST.renderProps();
            } else if (name === 'rl-ctl') {
                if (!b.disabled) control(it.id, b.dataset.rlDo);
            } else if (name === 'rl-again') {
                again(it.id);
            } else if (name === 'rl-shuffle') {
                ST.pushUndo();
                ST.mutate(it.id, (x) => {
                    x.sd = 1 + Math.floor(Math.random() * 9998);
                }, true);
            } else if (name === 'rl-yt') {
                const input = b.parentNode && b.parentNode.querySelector('[data-rl-yt]');
                if (useSong(input ? input.value.trim() : '')) {
                    if (input) input.value = '';
                    ST.renderProps();
                }
            } else if (name === 'rl-song-off') {
                Meet.editLook((st) => {
                    st.music = null;
                });
                ST.renderProps();
            }
        },
    });
})();
