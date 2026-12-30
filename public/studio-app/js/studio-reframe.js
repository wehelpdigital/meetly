/*
 * LemonJuice video editor: Auto reframe (Studio.Reframe).
 *
 * A wide video made tall (or a tall one wide) with every person still in view: a call recording's
 * boxes (LemonJuice, Zoom, Meet...) are found and stacked to fill the new shape, each cropped around
 * the face in it; one person is followed by a crop around the face; two people sitting together get a
 * screen each; a bumper on a blurred backdrop is cut out whole; anything else shows whole on a blurred
 * copy of itself. It all runs on this computer: the faces by MediaPipe's face finder (BlazeFace, full
 * range, from Google's servers, cached by the browser), the boxes by the straight lines that stay put
 * while the people in them move.
 *
 *   RF.analyze(read, times, o)  studies a picture over time. read(times, each) calls `each(t, canvas)` for
 *                               every time asked, in order (any size: it is made RF.SIZE across here);
 *                               o: { signal, onProgress(done, of) }. Resolves with a plan:
 *                               { v, w, h (the shape studied), parts: [{ a, b (s), tiles: [{ x, y, w, h,
 *                               face: { x, y, w, h } | null, kind: 'person' | 'screen', open (a part of a
 *                               shared picture, not a box of its own) }], bg (the colour around them),
 *                               sharp: { x, y, w, h } | null (the clear part of a picture on a blur) }] }
 *                               (fractions of the picture)
 *   RF.partAt(plan, t)          the part on at t
 *   RF.cells(part, W, H, look)  where each tile goes in a frame of W × H, and which part of it shows:
 *                               { cells: [{ s (source fractions), d (px), r, ti (its tile in part.tiles) }],
 *                               whole (show it all, on a blur) }
 *   RF.draw(ctx, el, sw, sh, part, W, H, look, ghost)   draws a picture (sw × sh) reframed into W × H;
 *                               ghost: a tile whose whole picture shows dimmed behind its box (while it is
 *                               cropped in the editor)
 *   RF.LOOK                     the default look: { bg: 'auto' | 'blur' | 'black' | '#hex', round, gap }
 *
 * A part's tiles may be changed by hand before they are drawn: hidden: true, their order, and a box
 * placed like a layer (tile.hand = { d: where it goes, in fractions of the frame; s: the part of the
 * tile it shows, in fractions of the tile, past its edges as far as the picture goes; z: on top of the
 * others when higher }), from the editor (studio-autoframe.js).
 *
 * Classic script (no build step).
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const RF = Studio.Reframe = {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    RF.VISION = 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.5.0';
    RF.FACE_MODEL = 'https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_full_range/float16/1/blaze_face_full_range.tflite';
    /** Pixels across the longer side of the pictures studied. */
    RF.SIZE = 640;
    RF.LOOK = { bg: 'auto', round: true, gap: true };

    const KEEP = 14; // pictures of a shot kept for its lines
    const CUT = 24; // how different (of 255, on average) two small grey pictures are when a new shot starts
    const DRIFT = 40; // ... or a picture and the first of its shot (a slow change, a fade)
    const EDGE = 14; // how sharp a line must be
    const SEEN = 0.12; // of a shot's pictures, how many a face must be in to count as a person there (twice at least)

    // ------------------------------------------------------------------
    // Faces: MediaPipe's face finder, loaded once
    // ------------------------------------------------------------------

    let finder = null;
    RF.faces = function () {
        if (!finder) {
            finder = (async () => {
                const vision = await import(RF.VISION + '/vision_bundle.mjs');
                const files = await vision.FilesetResolver.forVisionTasks(RF.VISION + '/wasm');
                return vision.FaceDetector.createFromOptions(files, {
                    baseOptions: { modelAssetPath: RF.FACE_MODEL, delegate: 'CPU' },
                    runningMode: 'IMAGE',
                    minDetectionConfidence: 0.5,
                });
            })();
            finder.catch(() => (finder = null));
        }
        return finder;
    };

    function facesIn(det, canvas) {
        try {
            const r = det.detect(canvas);
            const W = canvas.width, H = canvas.height;
            return (r.detections || []).map((d) => ({
                x: d.boundingBox.originX / W, y: d.boundingBox.originY / H, w: d.boundingBox.width / W, h: d.boundingBox.height / H,
                p: d.categories && d.categories[0] ? d.categories[0].score : 0.5,
            })).filter((f) => f.w > 0.012 && f.h > 0.012);
        } catch (e) {
            return [];
        }
    }

    // ------------------------------------------------------------------
    // The pictures
    // ------------------------------------------------------------------

    const work = { c: null, g: null };
    /** A picture made RF.SIZE across its longer side: { canvas, img (ImageData) }. */
    function sized(src) {
        const sw = src.videoWidth || src.naturalWidth || src.width, sh = src.videoHeight || src.naturalHeight || src.height;
        const k = RF.SIZE / Math.max(sw, sh);
        const w = Math.max(16, Math.round(sw * k)), h = Math.max(16, Math.round(sh * k));
        if (!work.c) {
            work.c = document.createElement('canvas');
            work.g = work.c.getContext('2d', { willReadFrequently: true });
        }
        if (work.c.width !== w || work.c.height !== h) {
            work.c.width = w;
            work.c.height = h;
        }
        // made small properly: a thin border or gap must not break up
        work.g.imageSmoothingEnabled = true;
        work.g.imageSmoothingQuality = 'high';
        work.g.drawImage(src, 0, 0, w, h);
        return { canvas: work.c, img: work.g.getImageData(0, 0, w, h) };
    }

    /** A small grey copy: 32 across. */
    function thumb(img) {
        const tw = 32, th = Math.max(8, Math.round((32 * img.height) / img.width));
        const out = new Float32Array(tw * th), d = img.data, bw = img.width / tw, bh = img.height / th;
        for (let ty = 0; ty < th; ty++) {
            for (let tx = 0; tx < tw; tx++) {
                let s = 0, n = 0;
                for (let y = Math.floor(ty * bh); y < Math.floor((ty + 1) * bh); y += 2) {
                    for (let x = Math.floor(tx * bw); x < Math.floor((tx + 1) * bw); x += 2) {
                        const p = (y * img.width + x) * 4;
                        s += d[p] * 0.3 + d[p + 1] * 0.59 + d[p + 2] * 0.11;
                        n++;
                    }
                }
                out[ty * tw + tx] = n ? s / n : 0;
            }
        }
        return out;
    }
    const differ = (a, b) => {
        if (!a || !b || a.length !== b.length) return 255;
        let s = 0;
        for (let i = 0; i < a.length; i++) s += Math.abs(a[i] - b[i]);
        return s / a.length;
    };

    // ------------------------------------------------------------------
    // Lines that stay put, and the boxes they make
    // ------------------------------------------------------------------

    /** Where a shot's pictures have sharp edges in most of them: across (H) and up and down (V). */
    function steadyEdges(frames) {
        const w = frames[0].width, h = frames[0].height, n = w * h;
        const ch = new Uint8Array(n), cv = new Uint8Array(n);
        for (const f of frames) {
            const d = f.data;
            for (let y = 1; y < h - 1; y++) {
                for (let x = 1; x < w - 1; x++) {
                    const i = y * w + x, p = i * 4, up = p - w * 4, dn = p + w * 4, lf = p - 4, rt = p + 4;
                    const gy = Math.max(Math.abs(d[dn] - d[up]), Math.abs(d[dn + 1] - d[up + 1]), Math.abs(d[dn + 2] - d[up + 2]));
                    const gx = Math.max(Math.abs(d[rt] - d[lf]), Math.abs(d[rt + 1] - d[lf + 1]), Math.abs(d[rt + 2] - d[lf + 2]));
                    if (gy > EDGE) ch[i]++;
                    if (gx > EDGE) cv[i]++;
                }
            }
        }
        const need = frames.length <= 3 ? frames.length : Math.ceil(frames.length * 0.6);
        const H = new Uint8Array(n), V = new Uint8Array(n);
        for (let i = 0; i < n; i++) {
            H[i] = ch[i] >= need ? 1 : 0;
            V[i] = cv[i] >= need ? 1 : 0;
        }
        return { w, h, H, V };
    }

    /** The rows (or columns) with a long straight run of edges. */
    function lineSpots(map, w, h, horizontal, minLen) {
        const A = horizontal ? h : w, B = horizontal ? w : h, out = [];
        for (let a = 1; a < A - 1; a++) {
            let s = -1, last = -1, best = 0;
            for (let b = 0; b <= B; b++) {
                const on = b < B && (horizontal ? map[a * w + b] : map[b * w + a]);
                if (on) {
                    if (s < 0) s = b;
                    last = b;
                } else if (s >= 0 && b - last > 3) {
                    best = Math.max(best, last - s + 1);
                    s = -1;
                }
            }
            if (best >= minLen) out.push([a, best]);
        }
        // a line two or three pixels thick is one line: its longest row (or column) stands for it
        const spots = [];
        let group = [];
        const flush = () => {
            if (group.length) spots.push(group.reduce((m, g) => (g[1] > m[1] ? g : m))[0]);
            group = [];
        };
        for (const g of out) {
            if (group.length && g[0] - group[0][0] > 3) flush();
            group.push(g);
        }
        flush();
        return spots;
    }

    /**
     * Every box with four straight sides that meet at their corners and end there (a person's box, a
     * shared screen, but also a window or a picture on a wall: the faces sort them out). In pixels.
     */
    function boxes(frames) {
        const { w, h, H, V } = steadyEdges(frames);
        // prefix sums along rows and columns, a line a pixel off still counting
        const rowSum = new Uint32Array((w + 1) * h), colSum = new Uint32Array((h + 1) * w);
        for (let y = 0; y < h; y++) {
            let acc = 0;
            for (let x = 0; x < w; x++) {
                const i = y * w + x;
                acc += H[i] || (y > 0 && H[i - w]) || (y < h - 1 && H[i + w]) ? 1 : 0;
                rowSum[y * (w + 1) + x + 1] = acc;
            }
        }
        for (let x = 0; x < w; x++) {
            let acc = 0;
            for (let y = 0; y < h; y++) {
                const i = y * w + x;
                acc += V[i] || (x > 0 && V[i - 1]) || (x < w - 1 && V[i + 1]) ? 1 : 0;
                colSum[x * (h + 1) + y + 1] = acc;
            }
        }
        const along = (y, a, b) => {
            a = clamp(Math.round(a), 0, w);
            b = clamp(Math.round(b), 0, w);
            return b <= a ? 0 : (rowSum[y * (w + 1) + b] - rowSum[y * (w + 1) + a]) / (b - a);
        };
        const down = (x, a, b) => {
            a = clamp(Math.round(a), 0, h);
            b = clamp(Math.round(b), 0, h);
            return b <= a ? 0 : (colSum[x * (h + 1) + b] - colSum[x * (h + 1) + a]) / (b - a);
        };
        const ys = lineSpots(H, w, h, true, Math.round(w * 0.06)), xs = lineSpots(V, w, h, false, Math.round(h * 0.08));
        // how busy the picture is anywhere (the least of three moments, so a passing snowflake does not count)
        const busySum = new Float64Array((w + 1) * (h + 1));
        {
            const some = [frames[0], frames[frames.length >> 1], frames[frames.length - 1]].map((f) => f.data);
            for (let y = 0; y < h; y++) {
                let acc = 0;
                for (let x = 0; x < w; x++) {
                    let g = 0;
                    if (x > 0 && x < w - 1 && y > 0 && y < h - 1) {
                        g = 1e9;
                        for (const d of some) {
                            const p = (y * w + x) * 4;
                            let m = 0;
                            for (let k = 0; k < 3; k++) m = Math.max(m, Math.abs(d[p + 4 + k] - d[p - 4 + k]) + Math.abs(d[p + w * 4 + k] - d[p - w * 4 + k]));
                            g = Math.min(g, m);
                        }
                    }
                    acc += g;
                    busySum[(y + 1) * (w + 1) + x + 1] = busySum[y * (w + 1) + x + 1] + acc;
                }
            }
        }
        const busy = (x0, y0, x1, y1) => {
            x0 = clamp(Math.round(x0), 0, w); x1 = clamp(Math.round(x1), 0, w); y0 = clamp(Math.round(y0), 0, h); y1 = clamp(Math.round(y1), 0, h);
            const a = (x1 - x0) * (y1 - y0);
            return a <= 0 ? 0 : (busySum[y1 * (w + 1) + x1] - busySum[y0 * (w + 1) + x1] - busySum[y1 * (w + 1) + x0] + busySum[y0 * (w + 1) + x0]) / a;
        };
        const holes = (y, a, b, most, across) => {
            const out = [];
            let s = -1;
            for (let p = a; p <= b; p++) {
                const on = p < b && (across ? rowSum[y * (w + 1) + p + 1] - rowSum[y * (w + 1) + p] : colSum[y * (h + 1) + p + 1] - colSum[y * (h + 1) + p]) > 0;
                if (!on && s < 0) s = p;
                if ((on || p === b) && s >= 0) {
                    if (p - s >= 3 && p - s <= most) out.push([s, p]);
                    s = -1;
                }
            }
            return out;
        };
        const meet = (A, B) => A.some(([a0, a1]) => B.some(([b0, b1]) => Math.min(a1, b1) - Math.max(a0, b0) >= 2));
        const out = [];
        for (let i = 0; i < xs.length && out.length < 20000; i++) {
            for (let j = i + 1; j < xs.length; j++) {
                const x0 = xs[i], x1 = xs[j], bw = x1 - x0;
                if (bw < w * 0.08) continue;
                const ex = Math.max(2, Math.round(bw * 0.03)), bx = Math.max(ex + 3, Math.round(bw * 0.09));
                for (let k = 0; k < ys.length; k++) {
                    const y0 = ys[k], top = along(y0, x0 + ex, x1 - ex);
                    if (top < 0.4) continue;
                    for (let m = k + 1; m < ys.length; m++) {
                        const y1 = ys[m], bh = y1 - y0;
                        if (bh < h * 0.08) continue;
                        const bottom = along(y1, x0 + ex, x1 - ex);
                        if (bottom < 0.3) continue;
                        const ey = Math.max(2, Math.round(bh * 0.03)), by = Math.max(ey + 3, Math.round(bh * 0.09));
                        const left = down(x0, y0 + ey, y1 - ey), right = down(x1, y0 + ey, y1 - ey);
                        if (left < 0.3 || right < 0.3) continue;
                        const score = (top + bottom + left + right) / 4;
                        if (score < 0.6) continue;
                        // the sides reach every corner (a rounded one leaves its very tip out)...
                        const corner = (hy, vx, fromLeft, fromTop) => (fromLeft ? along(hy, x0 + ex, x0 + bx) : along(hy, x1 - bx, x1 - ex)) > 0.5
                            && (fromTop ? down(vx, y0 + ey, y0 + by) : down(vx, y1 - by, y1 - ey)) > 0.5;
                        const corners = (corner(y0, x0, true, true) ? 1 : 0) + (corner(y0, x1, false, true) ? 1 : 0) + (corner(y1, x0, true, false) ? 1 : 0) + (corner(y1, x1, false, false) ? 1 : 0);
                        if (corners < 3) continue;
                        // ... and stop there: a line running on past a corner belongs to something else
                        const rx = Math.max(4, Math.round(w * 0.012)), ry = Math.max(4, Math.round(h * 0.02));
                        const past = (along(y0, x0 - 2 - rx, x0 - 2) > 0.7) + (along(y0, x1 + 3, x1 + 3 + rx) > 0.7) + (along(y1, x0 - 2 - rx, x0 - 2) > 0.7) + (along(y1, x1 + 3, x1 + 3 + rx) > 0.7)
                            + (down(x0, y0 - 2 - ry, y0 - 2) > 0.7) + (down(x1, y0 - 2 - ry, y0 - 2) > 0.7) + (down(x0, y1 + 3, y1 + 3 + ry) > 0.7) + (down(x1, y1 + 3, y1 + 3 + ry) > 0.7);
                        if (past > 1) continue;
                        // two boxes side by side: the gap between them is a hole in both the top and the bottom
                        const cx = Math.round(bw * 0.1), cy = Math.round(bh * 0.1);
                        if (meet(holes(y0, x0 + cx, x1 - cx, w * 0.06, true), holes(y1, x0 + cx, x1 - cx, w * 0.06, true))) continue;
                        if (meet(holes(x0, y0 + cy, y1 - cy, h * 0.08, false), holes(x1, y0 + cy, y1 - cy, h * 0.08, false))) continue;
                        // one above the other: the bottom of one and the top of the next run across, close together
                        //   with a plain strip between them (two lines inside a picture have the picture between them)
                        const rows = ys.filter((y) => y > y0 + cy && y < y1 - cy && along(y, x0 + ex, x1 - ex) > 0.85);
                        if (rows.length > 1) {
                            const inside = busy(x0 + ex, y0 + ey, x1 - ex, y1 - ey);
                            // ... where a side stops too (a shelf runs across a picture whose sides go on past it)
                            const stops = (y, z) => holes(x0, y - 2, z + 3, h * 0.08, false).length > 0 || holes(x1, y - 2, z + 3, h * 0.08, false).length > 0;
                            if (rows.some((y, i) => rows.slice(i + 1).some((z) => z - y >= 3 && z - y <= h * 0.06 && (z - y < 6 || busy(x0 + ex, y + 2, x1 - ex, z - 1) < inside * 0.45) && stops(y, z)))) continue;
                        }
                        // a side on the very edge of the picture is a border or a string of lights more often than a box
                        const edgy = (x0 < w * 0.02) + (x1 > w * 0.98) + (y0 < h * 0.02) + (y1 > h * 0.98);
                        out.push({ x0, y0, x1, y1, score: score + corners * 0.02 - edgy * 0.12 });
                    }
                }
            }
        }
        // the same box a pixel or two off: the best drawn one stands for it
        out.sort((a, b) => b.score - a.score);
        const list = [];
        for (const c of out) {
            if (!list.some((k) => Math.abs(k.x0 - c.x0) <= 4 && Math.abs(k.x1 - c.x1) <= 4 && Math.abs(k.y0 - c.y0) <= 4 && Math.abs(k.y1 - c.y1) <= 4)) list.push(c);
        }
        return { list, xs, ys, along, down, w, h };
    }

    // ------------------------------------------------------------------
    // Faces seen across a shot: its people
    // ------------------------------------------------------------------

    function people(lists) {
        const groups = [];
        for (const faces of lists) {
            for (const f of faces) {
                const cx = f.x + f.w / 2, cy = f.y + f.h / 2;
                let g = groups.find((q) => Math.abs(q.cx - cx) < Math.max(q.w, f.w) * 0.9 && Math.abs(q.cy - cy) < Math.max(q.h, f.h) * 0.9);
                if (!g) groups.push((g = { list: [], cx, cy, w: f.w, h: f.h }));
                g.list.push(f);
                const n = g.list.length;
                g.cx += (cx - g.cx) / n;
                g.cy += (cy - g.cy) / n;
                g.w += (f.w - g.w) / n;
                g.h += (f.h - g.h) / n;
            }
        }
        const med = (a) => {
            const s = a.slice().sort((p, q) => p - q);
            return s[Math.floor(s.length / 2)];
        };
        const need = Math.max(Math.min(2, lists.length), Math.round(lists.length * SEEN));
        const spread = (a) => {
            const m = a.reduce((x, y) => x + y, 0) / a.length;
            return Math.sqrt(a.reduce((x, y) => x + (y - m) * (y - m), 0) / a.length);
        };
        const found = groups.filter((g) => g.list.length >= need).map((g) => {
            const w = med(g.list.map((f) => f.w)), h = med(g.list.map((f) => f.h));
            const xs = g.list.map((f) => f.x + f.w / 2), ys = g.list.map((f) => f.y + f.h / 2);
            // a face that never moves at all is a picture on a wall (a person always moves a little)
            const still = g.list.length >= 6 && spread(xs) < w * 0.01 && spread(ys) < h * 0.01;
            return { cx: med(xs), cy: med(ys), w, h, seen: g.list.length / lists.length, still };
        }).filter((f) => !f.still);
        // ... and one much smaller than everyone else's, when there are a few: someone far behind, a poster
        const usual = found.length >= 3 ? med(found.map((f) => f.w)) : 0;
        return found.filter((f) => f.w >= usual * 0.45).sort((a, b) => b.seen - a.seen);
    }

    // ------------------------------------------------------------------
    // A shot: its people's boxes, a shared screen, the colour around them
    // ------------------------------------------------------------------

    function study(shot) {
        const frames = shot.frames;
        const W = frames[0].width, H = frames[0].height;
        const crowd = people(shot.faces);
        // a long shot's first and last pictures may still be changing from the shot before or to the next
        const B = boxes(frames.length > 6 ? frames.slice(1, -1) : frames);
        const area = (c) => (c.x1 - c.x0) * (c.y1 - c.y0);
        const overlap = (a, b) => Math.max(0, Math.min(a.x1, b.x1) - Math.max(a.x0, b.x0)) * Math.max(0, Math.min(a.y1, b.y1) - Math.max(a.y0, b.y0));
        const holds = (c, f) => f.cx * W >= c.x0 && f.cx * W <= c.x1 && f.cy * H >= c.y0 && f.cy * H <= c.y1;
        const med = (a) => a.slice().sort((p, q) => p - q)[Math.floor(a.length / 2)];
        const near = (a, b, k) => Math.abs(a - b) <= Math.max(a, b) * k;
        // a face just outside a box: the box is part of that person's (a dark corner of their room), not a place of its own
        const hugs = (c, f) => {
            const mx = (c.x1 - c.x0) * 0.2, my = (c.y1 - c.y0) * 0.2;
            return f.cx * W >= c.x0 - mx && f.cx * W <= c.x1 + mx && f.cy * H >= c.y0 - my && f.cy * H <= c.y1 + my;
        };
        const tiles = [];
        const placed = (t) => t.x1 > t.x0;
        const free = (c) => !tiles.some((t) => t !== c && placed(t) && overlap(t, c) > 0.04 * Math.min(area(t), area(c)));

        // 1 each person's box: the best drawn one holding that face and no other (a bigger one if as good);
        //   the surest people choose first, so a doubtful box never takes the place a clear one needs
        const options = crowd.map((f) => {
            const fa = f.w * W * f.h * H;
            return {
                // (a person's box is well taller and wider than their face: a window or a lit frame just behind
                //   the head is not it)
                f, list: B.list.filter((c) => holds(c, f) && area(c) >= fa * 3 && c.y1 - c.y0 >= f.h * H * 1.6 && c.x1 - c.x0 >= f.w * W * 1.5
                    && !crowd.some((o) => o !== f && holds(c, o)))
                    .map((c) => ({ c, s: c.score * 2 + 0.5 * Math.sqrt(area(c) / (W * H)) })).sort((x, y) => y.s - x.s),
            };
        });
        //   call layouts give everyone a box of the same size: the size most people have a box of goes first
        const same = (c, d) => near(c.x1 - c.x0, d.x1 - d.x0, 0.05) && near(c.y1 - c.y0, d.y1 - d.y0, 0.05);
        //   (the size that does most good: everyone's best box of that size, a box without a face of it too)
        const best0 = options.reduce((a, o) => a + (o.list.length ? o.list[0].s : 0), 0);
        let common = null, commonValue = best0 + 0.01;
        const tried = [];
        for (const o of options) {
            for (const { c } of o.list.slice(0, 8)) {
                if (tried.some((d) => same(d, c))) continue;
                tried.push(c);
                let n = 0, v = 0;
                for (const q of options) {
                    const m = q.list.find((x) => same(x.c, c));
                    if (m) n++;
                    v += m ? m.s + 0.4 : q.list.length ? q.list[0].s : 0;
                }
                const empty = [];
                for (const d of B.list) {
                    if (d.score >= 0.75 && same(d, c) && !crowd.some((f) => hugs(d, f)) && !empty.some((e) => overlap(e, d) > 0)) empty.push(d);
                }
                v += empty.length * 0.4;
                if (n + empty.length >= 2 && v > commonValue) {
                    common = c;
                    commonValue = v;
                    common.empty = empty;
                }
            }
        }
        if (common) {
            // boxes of that size without a face: someone with the camera off, their place kept
            for (const d of common.empty) tiles.push(Object.assign({}, d, { face: null, kind: 'person' }));
            const lone = new Set(options.filter((o) => !o.list.some((x) => same(x.c, common))).map((o) => o.f));
            for (const o of options) {
                if (!lone.has(o.f)) {
                    o.list = o.list.filter((x) => same(x.c, common)).map((x) => ({ c: x.c, s: x.s + 1 }));
                    continue;
                }
                // two people in one box (a child on a lap): a box of that size holding a smaller face with no box of its own
                const shared = B.list.filter((c) => same(c, common) && holds(c, o.f) && crowd.some((q) => q !== o.f && holds(c, q))
                    && crowd.every((q) => q === o.f || !holds(c, q) || (lone.has(q) && q.w * q.h < o.f.w * o.f.h)));
                if (shared.length) o.list = shared.map((c) => ({ c, s: c.score * 2 + 1, takes: crowd.filter((q) => q !== o.f && holds(c, q)) })).concat(o.list);
            }
        }
        while (options.length) {
            let at = -1, top = null;
            options.forEach((o, i) => {
                const c = o.list.find((x) => free(x.c));
                if (c && (!top || c.s > top.s)) {
                    top = c;
                    at = i;
                }
            });
            if (at < 0) {
                options.forEach((o) => tiles.push({ x0: 0, y0: 0, x1: 0, y1: 0, face: o.f, kind: 'person' }));
                break;
            }
            tiles.push(Object.assign({}, top.c, { face: options[at].f, kind: 'person' }));
            options.splice(at, 1);
            // a face inside someone's box is theirs
            for (const q of top.takes || []) {
                const i = options.findIndex((o) => o.f === q);
                if (i >= 0) options.splice(i, 1);
            }
        }

        // 2 a box without a face as big as a person's: someone with the camera off (or looking away)
        const sized = () => tiles.filter(placed);
        if (crowd.length) {
            // the nearest to a person's size first, then the best drawn
            const ref = sized();
            const gapTo = (c) => Math.min(...ref.map((t) => Math.abs(Math.log((c.x1 - c.x0) / (t.x1 - t.x0))) + Math.abs(Math.log((c.y1 - c.y0) / (t.y1 - t.y0)))));
            const list = ref.length ? B.list.filter((x) => x.score >= 0.72).map((c) => ({ c, d: Math.round(gapTo(c) * 20) })).sort((x, y) => x.d - y.d || y.c.score - x.c.score) : [];
            for (const { c } of list) {
                if (!free(c) || crowd.some((f) => hugs(c, f))) continue;
                if (sized().some((t) => near(c.x1 - c.x0, t.x1 - t.x0, 0.12) && near(c.y1 - c.y0, t.y1 - t.y0, 0.12))) tiles.push(Object.assign({}, c, { face: null, kind: 'person' }));
            }
        }

        // 3 a person with no box, or one unlike everyone else's while theirs agree (a window or a frame behind
        //   them, a corner hidden by a logo): the others' size, snapped to the lines near the face
        let sure = new Set();
        const fit = (t, tw, th, others) => {
            const f = t.face, fx = f.cx * W, fy = f.cy * H;
            // another face in the box: only one without a sure box of its own, and smaller (it joins this one)
            const blocks = (c) => crowd.some((o) => o !== f && holds(c, o) && (sure.has(o) || o.w * o.h >= f.w * f.h));
            const pairs = (spots, centre, size, lo, hi) => {
                const out = [];
                for (const a of spots) for (const b of spots) if (b > a && Math.abs(b - a - size) <= size * 0.06 && centre > a && centre < b) out.push([a, b]);
                // none drawn: the size, around the face
                const a = clamp(Math.round(centre - size / 2), lo, hi - size);
                out.push([a, a + size, true]);
                return out;
            };
            // in a row with another box: its top and bottom
            const row = others.find((c) => fy > c.y0 && fy < c.y1 && near(c.y1 - c.y0, th, 0.12));
            const rows = row ? [[row.y0, row.y1]] : pairs(B.ys, fy + th * 0.1, th, 0, H);
            let best = null;
            for (const [x0, x1, xGuess] of pairs(B.xs, fx, tw, 0, W)) {
                for (const [y0, y1, yGuess] of rows) {
                    const c = { x0, y0, x1, y1 };
                    if (!free(c) || blocks(c)) continue;
                    // one side may not show at all (a dark room on a dark backdrop): the best three sides count
                    const sides = [B.down(x0, y0, y1), B.down(x1, y0, y1), B.along(y0, x0, x1), B.along(y1, x0, x1)].sort((p, q) => q - p);
                    let sure = (sides[0] + sides[1] + sides[2]) / 3 - (xGuess ? 0.15 : 0) - (yGuess ? 0.15 : 0)
                        - ((x0 < W * 0.02) + (x1 > W * 0.98)) * 0.1;
                    // call layouts keep their boxes in the middle: as much room on the left of a row as on its right
                    const mates = others.filter((o) => Math.min(o.y1, y1) - Math.max(o.y0, y0) > (y1 - y0) * 0.5);
                    if (mates.length) {
                        const left = Math.min(x0, ...mates.map((o) => o.x0)), right = Math.max(x1, ...mates.map((o) => o.x1));
                        if (Math.abs(left - (W - right)) < W * 0.015) sure += 0.15;
                    }
                    if (!best || sure > best.sure) best = Object.assign(c, { sure });
                }
            }
            return best;
        };
        //   (in line with the others too: a box in a row of its own sits in the middle, or under another's column)
        const centred = (t, list) => {
            const mates = list.filter((o) => Math.min(o.y1, t.y1) - Math.max(o.y0, t.y0) > (t.y1 - t.y0) * 0.5);
            const left = Math.min(t.x0, ...mates.map((o) => o.x0)), right = Math.max(t.x1, ...mates.map((o) => o.x1));
            return Math.abs(left - (W - right)) < W * 0.015;
        };
        const judge = (t) => {
            const others = sized().filter((o) => o !== t);
            if (!others.length) return { others, missing: !placed(t), odd: false };
            const tw = med(others.map((o) => o.x1 - o.x0)), th = med(others.map((o) => o.y1 - o.y0));
            const alike = others.filter((o) => near(o.x1 - o.x0, tw, 0.1) && near(o.y1 - o.y0, th, 0.1));
            const agree = alike.length >= 2;
            const missing = !placed(t);
            const sized0 = near(t.x1 - t.x0, tw, 0.12) && near(t.y1 - t.y0, th, 0.12);
            const lined = centred(t, others) || alike.some((o) => Math.abs(o.x0 - t.x0) < W * 0.015 || Math.abs(o.x1 - t.x1) < W * 0.015);
            return { others, tw, th, missing, odd: !missing && agree && (!sized0 || (!t.open && !lined)) };
        };
        const withFaces = tiles.filter((x) => x.face).sort((a, b) => b.face.w * b.face.h - a.face.w * a.face.h);
        sure = new Set(withFaces.filter((t) => { const j = judge(t); return !j.missing && !j.odd && !t.open; }).map((t) => t.face));
        for (const t of withFaces) {
            if (!tiles.includes(t)) continue;
            const { others, tw, th, missing, odd } = judge(t);
            if (!others.length) {
                if (missing) Object.assign(t, around(t.face, W, H, crowd));
                continue;
            }
            if (!missing && !odd) continue;
            const was = missing ? null : { x0: t.x0, y0: t.y0, x1: t.x1, y1: t.y1 };
            if (was) Object.assign(t, { x0: 0, y0: 0, x1: 0, y1: 0 }); // out of the way while its place is looked for
            const g = fit(t, tw, th, others);
            if (g && (!was || g.sure >= 0.6)) {
                Object.assign(t, { x0: g.x0, y0: g.y0, x1: g.x1, y1: g.y1, open: false });
                sure.add(t.face);
                // a smaller face inside it is part of this box
                for (const o of tiles.slice()) if (o !== t && o.face && holds(t, o.face)) tiles.splice(tiles.indexOf(o), 1);
            } else Object.assign(t, was || around(t.face, W, H, crowd));
        }

        // 3b the grid's empty places: a box of everyone's size in their rows and columns, drawn well enough (a
        //    camera that is off, a face the finder missed)
        {
            const grid = sized().filter((t) => !t.open && t.kind === 'person');
            if (grid.length >= 2) {
                const tw = med(grid.map((o) => o.x1 - o.x0)), th = med(grid.map((o) => o.y1 - o.y0));
                const alike = grid.filter((o) => near(o.x1 - o.x0, tw, 0.06) && near(o.y1 - o.y0, th, 0.06));
                if (alike.length >= 2) {
                    const cols = [...new Set(alike.map((o) => o.x0))], rows = [...new Set(alike.map((o) => o.y0))];
                    for (const x0 of cols) {
                        for (const y0 of rows) {
                            const c = { x0, y0, x1: x0 + tw, y1: y0 + th };
                            if (c.x1 > W + 2 || c.y1 > H + 2 || !free(c) || crowd.some((f) => holds(c, f))) continue;
                            const sides = [B.down(c.x0, c.y0, c.y1), B.down(c.x1, c.y0, c.y1), B.along(c.y0, c.x0, c.x1), B.along(c.y1, c.x0, c.x1)].sort((p, q) => q - p);
                            if ((sides[0] + sides[1] + sides[2]) / 3 >= 0.6) tiles.push(Object.assign(c, { face: null, kind: 'person' }));
                        }
                    }
                }
            }
        }

        // 4 a big box with nobody in it, unlike the people's: a shared screen
        const persons = sized().filter((t) => !t.open);
        for (const c of B.list.filter((x) => x.score >= 0.78 && area(x) >= W * H * 0.18).sort((x, y) => area(y) - area(x))) {
            if (!free(c) || crowd.some((f) => holds(c, f))) continue;
            if (persons.some((t) => near(c.x1 - c.x0, t.x1 - t.x0, 0.15) && near(c.y1 - c.y0, t.y1 - t.y0, 0.15))) continue;
            tiles.push(Object.assign({}, c, { face: null, kind: 'screen' }));
        }

        // in reading order: top to bottom, then left to right
        const rowOf = (t) => (t.y0 + t.y1) / 2;
        tiles.sort((a, b) => (Math.abs(rowOf(a) - rowOf(b)) < Math.min(a.y1 - a.y0, b.y1 - b.y0) * 0.5 ? a.x0 - b.x0 : rowOf(a) - rowOf(b)));
        const frac = (t) => ({
            x: +(t.x0 / W).toFixed(4), y: +(t.y0 / H).toFixed(4), w: +((t.x1 - t.x0) / W).toFixed(4), h: +((t.y1 - t.y0) / H).toFixed(4),
            face: t.face ? { x: +(t.face.cx - t.face.w / 2).toFixed(4), y: +(t.face.cy - t.face.h / 2).toFixed(4), w: +t.face.w.toFixed(4), h: +t.face.h.toFixed(4) } : null,
            kind: t.kind, open: !!t.open,
        });
        // a clear picture on a blur (a tall bumper, a phone video) wins over a face with no box of its own
        const sharp = tiles.some((t) => !t.open) ? null : clearPart(frames);
        const kept = sharp ? [] : tiles.filter(placed);
        return { tiles: kept.map(frac), bg: around0(frames[frames.length >> 1], kept), sharp, crowd: shot.debug ? crowd : undefined };
    }

    /**
     * A person in a picture with no boxes: the whole picture for one, a share of it for each when there
     * are more (two people sitting together each get theirs).
     */
    function around(f, W, H, crowd) {
        const others = crowd.filter((o) => o !== f).map((o) => o.cx).sort((a, b) => a - b);
        if (!others.length) return { x0: 0, y0: 0, x1: W, y1: H, open: true };
        const left = others.filter((x) => x < f.cx).pop(), right = others.find((x) => x > f.cx);
        const x0 = left === undefined ? 0 : Math.round(((left + f.cx) / 2) * W), x1 = right === undefined ? W : Math.round(((right + f.cx) / 2) * W);
        return { x0, y0: 0, x1, y1: H, open: true };
    }

    /** The colour around the boxes (the middle one of a few hundred spots outside them). */
    function around0(img, tiles) {
        const W = img.width, H = img.height, d = img.data, rs = [], gs = [], bs = [];
        for (let y = 2; y < H - 2; y += 6) {
            for (let x = 2; x < W - 2; x += 6) {
                if (tiles.some((t) => x >= t.x0 - 3 && x <= t.x1 + 3 && y >= t.y0 - 3 && y <= t.y1 + 3)) continue;
                const p = (y * W + x) * 4;
                rs.push(d[p]);
                gs.push(d[p + 1]);
                bs.push(d[p + 2]);
            }
        }
        if (rs.length < 30) return '#0b0b10';
        const med = (a) => a.sort((p, q) => p - q)[a.length >> 1];
        // never brighter than a dark grey: the boxes should stand out
        const k = Math.min(1, 46 / Math.max(1, Math.max(med(rs), med(gs), med(bs))));
        const hex = (v) => Math.round(v * k).toString(16).padStart(2, '0');
        return '#' + hex(med(rs)) + hex(med(gs)) + hex(med(bs));
    }

    /**
     * The clear part of a picture shown on a blurred copy of itself (a tall bumper in a wide video): the
     * columns (or rows) with sharp detail, when the sides have none. Fractions, or null.
     */
    function clearPart(frames) {
        const W = frames[0].width, H = frames[0].height;
        const cols = new Float64Array(W), rows = new Float64Array(H);
        for (const f of frames) {
            const d = f.data;
            for (let y = 1; y < H - 1; y += 2) {
                for (let x = 1; x < W - 1; x += 1) {
                    const p = (y * W + x) * 4;
                    const g = Math.abs(d[p + 4] - d[p - 4]) + Math.abs(d[p + W * 4] - d[p - W * 4]) + Math.abs(d[p + 5] - d[p - 3]);
                    if (g > 18) {
                        cols[x]++;
                        rows[y]++;
                    }
                }
            }
        }
        const span = (a) => {
            const n = a.length, sm = new Float64Array(n), r = Math.max(2, Math.round(n * 0.01));
            for (let i = 0; i < n; i++) {
                let s = 0, c = 0;
                for (let j = Math.max(0, i - r); j <= Math.min(n - 1, i + r); j++) {
                    s += a[j];
                    c++;
                }
                sm[i] = s / c;
            }
            const top = Math.max(...sm);
            if (top <= 0) return null;
            let s = -1, best = null;
            for (let i = 0; i <= n; i++) {
                const on = i < n && sm[i] > top * 0.18;
                if (on && s < 0) s = i;
                if (!on && s >= 0) {
                    if (!best || i - s > best[1] - best[0]) best = [s, i];
                    s = -1;
                }
            }
            if (!best) return null;
            const len = best[1] - best[0];
            if (len < n * 0.15 || len > n * 0.85) return null;
            let inside = 0, outside = 0;
            for (let i = 0; i < n; i++) (i >= best[0] && i < best[1] ? (inside += sm[i]) : (outside += sm[i]));
            const ki = inside / len, ko = outside / Math.max(1, n - len);
            return ko < ki * 0.2 ? best : null;
        };
        const c = span(cols);
        if (c) return { x: c[0] / W, y: 0, w: (c[1] - c[0]) / W, h: 1 };
        const r = span(rows);
        if (r) return { x: 0, y: r[0] / H, w: 1, h: (r[1] - r[0]) / H };
        return null;
    }

    // ------------------------------------------------------------------
    // Studying a picture over time
    // ------------------------------------------------------------------

    class Stop extends Error {}
    RF.Stop = Stop;

    RF.analyze = async function (read, times, o) {
        o = o || {};
        const signal = o.signal || { aborted: false };
        const det = await RF.faces();
        const shots = [];
        let shot = null, prev = null, done = 0, shape = null;
        const total = times.length;
        const close = () => {
            if (shot && shot.frames.length) shots.push(shot);
            shot = null;
        };
        await read(times, async (t, src) => {
            if (signal.aborted) throw new Stop('Stopped');
            const { canvas, img } = sized(src);
            shape = shape || { w: img.width, h: img.height };
            const small = thumb(img);
            const faces = facesIn(det, canvas);
            if (shot && (differ(small, prev) > CUT || differ(small, shot.first) > DRIFT)) close();
            if (!shot) shot = { a: t, b: t, frames: [], faces: [], n: 0, stride: 1, first: small, last: small, lastT: t };
            if (shot.n % shot.stride === 0) {
                shot.frames.push(img);
                if (shot.frames.length > KEEP * 2) {
                    shot.frames = shot.frames.filter((_, i) => i % 2 === 0);
                    shot.stride *= 2;
                }
            }
            shot.n++;
            shot.faces.push(faces);
            shot.last = small;
            shot.lastT = t;
            prev = small;
            done++;
            if (o.onProgress) o.onProgress(done, total);
        });
        close();
        if (!shots.length) return { v: 1, w: 16, h: 9, parts: [] };

        // what each shot holds; then shots that look the same in a row become one part
        let parts = shots.map((s) => {
            const frames = s.frames.length > KEEP ? s.frames.filter((_, i) => i % Math.ceil(s.frames.length / KEEP) === 0) : s.frames;
            return Object.assign({ a: s.a, lastT: s.lastT, first: s.first, last: s.last, count: s.n }, study({ frames, faces: s.faces, debug: o.debug }));
        });
        const seen = o.debug ? parts.map((p) => ({ a: p.a, b: p.lastT, n: p.count, tiles: p.tiles.map((t) => [t.x, t.y, t.w, t.h].map((v) => Math.round(v * 100)).join(',')).join(' ') })) : null;
        parts = settle(join(parts));
        // where exactly each new part starts: every frame between the two pictures looked at
        const step = o.fps ? 1 / o.fps : 0;
        if (step && read && parts.length > 1) {
            const gaps = [];
            for (let i = 1; i < parts.length; i++) {
                const from = parts[i - 1].lastT, to = parts[i].a;
                if (to - from > step * 1.5) for (let t = from + step; t < to - step * 0.5; t += step) gaps.push({ i, t });
            }
            if (gaps.length && gaps.length < 4000) {
                const near = new Map();
                await read(gaps.map((g) => g.t), async (t, src) => {
                    if (signal.aborted) throw new Stop('Stopped');
                    const g = gaps.find((x) => Math.abs(x.t - t) < step * 0.25 && !x.seen);
                    if (!g) return;
                    g.seen = true;
                    const small = thumb(sized(src).img);
                    // the first frame nearer the new part than the old one starts it
                    if (!near.has(g.i) && differ(small, parts[g.i].first) < differ(small, parts[g.i - 1].last)) near.set(g.i, t);
                });
                for (let i = 1; i < parts.length; i++) parts[i].a = near.has(i) ? near.get(i) : parts[i].a;
            }
        }
        const end = times.length ? times[times.length - 1] + (step || 0.5) : 0;
        return {
            v: 1, w: shape.w, h: shape.h,
            parts: parts.map((p, i) => Object.assign({ a: +p.a.toFixed(3), b: +(i + 1 < parts.length ? parts[i + 1].a : end).toFixed(3), w: shape.w, h: shape.h, tiles: p.tiles, bg: p.bg, sharp: p.sharp }, o.debug ? { crowd: p.crowd } : {})),
            shots: seen || undefined,
        };
    };

    /** Shots that hold the same boxes, one after the other, become one part; a moment between two is swallowed. */
    function join(parts) {
        const same = (a, b) => a.tiles.length === b.tiles.length && a.tiles.every((t, i) => {
            const u = b.tiles[i];
            const ix = Math.max(0, Math.min(t.x + t.w, u.x + u.w) - Math.max(t.x, u.x)), iy = Math.max(0, Math.min(t.y + t.h, u.y + u.h) - Math.max(t.y, u.y));
            return ix * iy > 0.8 * Math.max(t.w * t.h, u.w * u.h) && t.kind === u.kind;
        }) && (a.tiles.length || (!a.sharp) === (!b.sharp));
        const out = [];
        for (const p of parts) {
            const last = out[out.length - 1];
            if (last && same(last, p)) {
                last.lastT = p.lastT;
                last.last = p.last;
                last.count += p.count;
            } else out.push(Object.assign({}, p));
        }
        // a moment of one or two pictures between two parts that are alike: part of them
        for (let i = 1; i < out.length - 1; i++) {
            if (out[i].count <= 2 && same(out[i - 1], out[i + 1])) {
                out[i - 1].lastT = out[i + 1].lastT;
                out[i - 1].last = out[i + 1].last;
                out[i - 1].count += out[i].count + out[i + 1].count;
                out.splice(i, 2);
                i--;
            }
        }
        return out;
    }

    /** A shot of a moment (a change from one part to the next) joins the neighbour it looks most like. */
    function settle(parts) {
        for (let i = 0; i < parts.length && parts.length > 1; i++) {
            const p = parts[i];
            if (p.count > 2) continue;
            const before = parts[i - 1], after = parts[i + 1];
            const toBefore = before ? differ(p.first, before.last) : Infinity, toAfter = after ? differ(p.last, after.first) : Infinity;
            if (toBefore <= toAfter) {
                before.lastT = p.lastT;
                before.last = p.last;
                before.count += p.count;
            } else {
                after.a = p.a;
                after.first = p.first;
                after.count += p.count;
            }
            parts.splice(i, 1);
            i--;
        }
        return join(parts);
    }

    /** Plans of a few stretches of one video (in time order) as one. */
    RF.merge = function (plans) {
        const list = plans.filter((p) => p && p.parts && p.parts.length);
        if (!list.length) return null;
        return { v: 1, w: list[0].w, h: list[0].h, parts: list.flatMap((p) => p.parts.map((x) => Object.assign({ w: p.w, h: p.h }, x))).sort((a, b) => a.a - b.a) };
    };

    /** A plan's parts between a and b (s), for a clip of that stretch. */
    RF.slice = function (plan, a, b) {
        if (!plan || !plan.parts) return null;
        let parts = plan.parts.filter((p) => p.b > a + 0.01 && p.a < b - 0.01);
        if (!parts.length) parts = plan.parts.filter((p) => p.b > a - 0.01 && p.a < b + 0.01).slice(0, 1);
        // each part cut to the stretch, so a clip's plan starts at its in point and ends at its out point
        parts = parts.map((p) => Object.assign({}, p, { a: Math.max(p.a, a), b: Math.min(p.b, b) }));
        return parts.length ? { v: 1, w: plan.w, h: plan.h, parts } : null;
    };

    RF.partAt = function (plan, t) {
        const parts = plan && plan.parts;
        if (!parts || !parts.length) return null;
        let lo = 0, hi = parts.length - 1;
        while (lo < hi) {
            const mid = (lo + hi + 1) >> 1;
            if (parts[mid].a <= t) lo = mid;
            else hi = mid - 1;
        }
        const part = parts[lo];
        if (!part.w) {
            part.w = plan.w;
            part.h = plan.h;
        }
        return part;
    };

    // ------------------------------------------------------------------
    // Where everything goes in the new shape
    // ------------------------------------------------------------------

    /** A part of tile t (source px) of the shape `aim` (w/h), around its face. */
    function cropTo(t, aim, face) {
        const ta = t.w / t.h;
        if (Math.abs(ta - aim) < 0.01) return { x: t.x, y: t.y, w: t.w, h: t.h };
        if (aim < ta) {
            const w = t.h * aim, cx = face ? face.x + face.w / 2 : t.x + t.w / 2;
            return { x: clamp(cx - w / 2, t.x, t.x + t.w - w), y: t.y, w, h: t.h };
        }
        const h = t.w / aim, cy = face ? face.y + face.h / 2 : t.y + t.h * 0.4;
        return { x: t.x, y: clamp(cy - h * 0.42, t.y, t.y + t.h - h), w: t.w, h };
    }

    /** The best rows and columns for n boxes of shape ta inside a frame w × h: big, little cropped. */
    function grid(n, ta, w, h, gap) {
        let best = null;
        for (let cols = 1; cols <= n; cols++) {
            const rows = Math.ceil(n / cols);
            if (rows * cols - n >= cols) continue;
            const cw = (w - (cols - 1) * gap) / cols, chh = (h - (rows - 1) * gap) / rows;
            if (cw < 8 || chh < 8) continue;
            const ca = cw / chh, keep = Math.min(ca / ta, ta / ca);
            const score = cw * chh * Math.pow(keep, 1.6);
            if (!best || score > best.score) best = { cols, rows, cw, ch: chh, score };
        }
        return best;
    }

    const cache = new Map();
    RF.cells = function (part, W, H, look) {
        look = Object.assign({}, RF.LOOK, look || {});
        if (!part) return { cells: [], whole: true };
        const key = JSON.stringify([part.tiles, part.sharp, W, H, look.round, look.gap]);
        if (cache.has(key)) return cache.get(key);
        const out = layout(part, W, H, look);
        byHand(part, out, W, H, look);
        if (cache.size > 400) cache.clear();
        cache.set(key, out);
        return out;
    };

    /** Boxes placed by hand (tile.hand) go where they were put, showing what was chosen, the last one changed on top. */
    function byHand(part, out, W, H, look) {
        const k = (part.w || 16) / (part.h || 9);
        let any = false;
        for (const c of out.cells) {
            const t = part.tiles[c.ti], hand = t && t.hand;
            if (!hand || !hand.d || !hand.s || !(hand.d.w > 0) || !(hand.d.h > 0) || !(hand.s.w > 0) || !(hand.s.h > 0)) continue;
            any = true;
            const d = { x: hand.d.x * W, y: hand.d.y * H, w: hand.d.w * W, h: hand.d.h * H };
            c.d = d;
            c.s = cover({ x: t.x + hand.s.x * t.w, y: t.y + hand.s.y * t.h, w: hand.s.w * t.w, h: hand.s.h * t.h }, d.w / d.h / k);
            c.z = Number(hand.z) || 1;
            const full = d.x <= 0.5 && d.y <= 0.5 && d.x + d.w >= W - 0.5 && d.y + d.h >= H - 0.5;
            c.r = look.round && !full ? Math.round(Math.min(d.w, d.h) * 0.035) : 0;
        }
        if (any) out.cells.sort((a, b) => (a.z || 0) - (b.z || 0));
    }

    /** The middle of s (fractions) in the shape aim (its width over its height, in fractions): what fills a box unstretched. */
    function cover(s, aim) {
        if (!(aim > 0) || Math.abs(s.w / s.h - aim) < 1e-4) return s;
        if (s.w / s.h > aim) {
            const w = s.h * aim;
            return { x: s.x + (s.w - w) / 2, y: s.y, w, h: s.h };
        }
        const h = s.w / aim;
        return { x: s.x, y: s.y + (s.h - h) / 2, w: s.w, h };
    }

    /** Where the boxes go by themselves. */
    function layout(part, W, H, look) {
        const out = { cells: [], whole: false };
        const tiles = (part.tiles || []).filter((t) => !t.hidden);
        const shown = (t) => ({ x: t.x, y: t.y, w: t.w, h: t.h });
        const short = Math.min(W, H), pad = look.gap ? Math.round(short * 0.018) : 0, gap = look.gap ? Math.round(short * 0.014) : 0;
        const radius = (w, h) => (look.round ? Math.round(Math.min(w, h) * 0.035) : 0);
        const people = tiles.filter((t) => t.kind !== 'screen'), screens = tiles.filter((t) => t.kind === 'screen');
        const srcAspect = (t) => (t.w * (part.w || 16)) / (t.h * (part.h || 9));
        if (!tiles.length) {
            // a picture with nobody in it: its clear part when it fits the new shape, else all of it on a blur
            const s = part.sharp;
            if (s) {
                const sa = srcAspect(s);
                if (Math.abs(sa - W / H) / (W / H) < 0.2) {
                    const c = cropTo(shown(s), (W / H) / ((part.w || 16) / (part.h || 9)), null);
                    out.cells.push({ s: c, d: { x: 0, y: 0, w: W, h: H }, r: 0 });
                    return out;
                }
            }
            out.whole = true;
            return out;
        }
        const k = (part.w || 16) / (part.h || 9); // source fractions to source shape
        // one person filling the picture (no box of their own): the new shape cut around the face
        if (people.length === 1 && !screens.length && people[0].open) {
            const t = people[0];
            out.cells.push({ s: cropTo(shown(t), (W / H) / k, t.face), d: { x: 0, y: 0, w: W, h: H }, r: 0, ti: part.tiles.indexOf(t) });
            return out;
        }
        let area = { x: pad, y: pad, w: W - pad * 2, h: H - pad * 2 };
        // a shared screen whole, at the top (or on the left of a wide frame), the people in what is left
        if (screens.length) {
            const s = screens[0], sa = srcAspect(s), wide = W / H > 1.2;
            let sw, sh;
            if (!people.length) {
                const f = Math.min(area.w / sa, area.h);
                sh = f;
                sw = f * sa;
            } else if (wide) {
                sh = area.h;
                sw = Math.min(area.w * 0.7, sh * sa);
                sh = sw / sa;
            } else {
                sw = area.w;
                sh = Math.min(area.h * 0.55, sw / sa);
                sw = sh * sa;
            }
            const d = people.length ? (wide ? { x: area.x, y: area.y + (area.h - sh) / 2, w: sw, h: sh } : { x: area.x + (area.w - sw) / 2, y: area.y, w: sw, h: sh })
                : { x: (W - sw) / 2, y: (H - sh) / 2, w: sw, h: sh };
            out.cells.push({ s: shown(s), d, r: radius(sw, sh), ti: part.tiles.indexOf(s) });
            if (!people.length) {
                out.whole = false;
                out.behind = true;
                return out;
            }
            area = wide ? { x: area.x + sw + gap, y: area.y, w: area.w - sw - gap, h: area.h } : { x: area.x, y: area.y + sh + gap, w: area.w, h: area.h - sh - gap };
        }
        const ta = people.map(srcAspect).sort((a, b) => a - b)[people.length >> 1];
        const g = grid(people.length, ta, area.w, area.h, gap);
        if (!g) {
            out.whole = true;
            return out;
        }
        // one person in a box of their own fills it (no edge), the others share
        const lone = people.length === 1 && !screens.length;
        people.forEach((t, i) => {
            const row = Math.floor(i / g.cols), col = i % g.cols;
            const inRow = Math.min(g.cols, people.length - row * g.cols);
            const left = area.x + (area.w - (inRow * g.cw + (inRow - 1) * gap)) / 2;
            const totalH = g.rows * g.ch + (g.rows - 1) * gap;
            let d = lone ? { x: 0, y: 0, w: W, h: H } : { x: left + col * (g.cw + gap), y: area.y + (area.h - totalH) / 2 + row * (g.ch + gap), w: g.cw, h: g.ch };
            // a box nearly the shape of its place shows whole (its name stays), a little smaller
            const sa = srcAspect(t), da = d.w / d.h;
            if (!lone && !t.open && Math.min(sa / da, da / sa) >= 0.88) {
                const w = sa > da ? d.w : d.h * sa, h = sa > da ? d.w / sa : d.h;
                d = { x: d.x + (d.w - w) / 2, y: d.y + (d.h - h) / 2, w, h };
                out.cells.push({ s: shown(t), d, r: radius(w, h), ti: part.tiles.indexOf(t) });
                return;
            }
            out.cells.push({ s: cropTo(shown(t), (d.w / d.h) / k, t.face), d, r: lone ? 0 : radius(d.w, d.h), ti: part.tiles.indexOf(t) });
        });
        return out;
    }

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    const soft = { a: null, b: null };
    /** A blurred, darker copy of the picture over the whole frame (drawn small, then large: no canvas filter). */
    function blurred(ctx, el, sw, sh, W, H, dark) {
        const a = soft.a || (soft.a = document.createElement('canvas')), b = soft.b || (soft.b = document.createElement('canvas'));
        const k = 24 / Math.max(W, H);
        a.width = Math.max(2, Math.round(W * k));
        a.height = Math.max(2, Math.round(H * k));
        b.width = a.width * 4;
        b.height = a.height * 4;
        const ga = a.getContext('2d'), gb = b.getContext('2d');
        ga.imageSmoothingQuality = gb.imageSmoothingQuality = 'high';
        const cover = Math.max(W / sw, H / sh), cw = W / cover, ch = H / cover;
        ga.drawImage(el, (sw - cw) / 2, (sh - ch) / 2, cw, ch, 0, 0, a.width, a.height);
        gb.drawImage(a, 0, 0, b.width, b.height);
        ctx.drawImage(b, 0, 0, W, H);
        ctx.fillStyle = 'rgba(0, 0, 0, ' + (dark === undefined ? 0.38 : dark) + ')';
        ctx.fillRect(0, 0, W, H);
    }

    function roundRect(ctx, x, y, w, h, r) {
        r = Math.max(0, Math.min(r || 0, w / 2, h / 2));
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }

    RF.draw = function (ctx, el, sw, sh, part, W, H, look, ghost) {
        look = Object.assign({}, RF.LOOK, look || {});
        if (!sw || !sh) return;
        const plan = RF.cells(part, W, H, look);
        ctx.save();
        if (plan.whole || look.bg === 'blur' || plan.behind) blurred(ctx, el, sw, sh, W, H, plan.whole ? 0.38 : 0.55);
        else {
            ctx.fillStyle = look.bg === 'black' ? '#000' : /^#[0-9a-f]{6}$/i.test(look.bg) ? look.bg : (part && part.bg) || '#0b0b10';
            ctx.fillRect(0, 0, W, H);
        }
        // a box being cropped: all of the picture, dimmed, at that box's size, so what can still be shown is seen
        const g = ghost === null || ghost === undefined ? null : plan.cells.find((c) => c.ti === ghost);
        if (g && g.s.w > 0 && g.s.h > 0) {
            const kx = g.d.w / (g.s.w * sw), ky = g.d.h / (g.s.h * sh);
            ctx.save();
            ctx.globalAlpha *= 0.4;
            ctx.drawImage(el, g.d.x - g.s.x * sw * kx, g.d.y - g.s.y * sh * ky, sw * kx, sh * ky);
            ctx.restore();
        }
        if (plan.whole) {
            const f = Math.min(W / sw, H / sh), dw = sw * f, dh = sh * f;
            ctx.drawImage(el, (W - dw) / 2, (H - dh) / 2, dw, dh);
        }
        for (const c of plan.cells) {
            const sx = c.s.x * sw, sy = c.s.y * sh, cw = c.s.w * sw, chh = c.s.h * sh;
            if (cw < 1 || chh < 1) continue;
            if (c.r > 0) {
                ctx.save();
                roundRect(ctx, c.d.x, c.d.y, c.d.w, c.d.h, c.r);
                ctx.clip();
                ctx.drawImage(el, sx, sy, cw, chh, c.d.x, c.d.y, c.d.w, c.d.h);
                ctx.restore();
            } else ctx.drawImage(el, sx, sy, cw, chh, c.d.x, c.d.y, c.d.w, c.d.h);
        }
        ctx.restore();
    };

    // for checking the finder on its own
    RF.inner = { boxes, study, people, clearPart, facesIn, sized, thumb, differ };

    /** How many people a plan found, at most at one time (for the words shown). */
    RF.count = (plan) => (plan && plan.parts ? Math.max(0, ...plan.parts.map((p) => (p.tiles || []).filter((t) => t.kind === 'person').length)) : 0);
})();
