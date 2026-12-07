/*
 * Meetly: "Edit a copy" of a saved recording (window.MeetEdit). Port of DS
 * AXIS's meet-recording-edit.js: the same editor and render, without jQuery /
 * Bootstrap (Meetly's icons, toasts and dialog), and usable by touch on a
 * tablet (a drag on the timeline that does not start on the chosen piece
 * scrolls it; edges and boxes are easier to catch with a finger).
 *
 * The page (resources/views/recordings/edit.blade.php) works like a
 * normal video editor: the timeline is the COPY, its pieces laid end to end.
 * It starts as one piece (the whole recording); S splits the piece under the
 * player, a click chooses a piece, Delete removes it (the gap closes), a drag
 * moves it to another place, a drag on its edge trims it (up to the next
 * piece of the original on that side); a part chosen along the time ruler
 * (or with I / O) can be cut, muted or blurred. Each piece shows the pictures
 * (Mediabunny CanvasSink over UrlSource, a few dozen, from the nearest key
 * frames) and the sound's peaks (the recording's small Opus audio copy
 * streamed through AudioSampleSink, else the video's own sound when the file
 * is small) of the part of the original it keeps; muted parts are striped,
 * blurs are bars on their own lane. The side panel lists the pieces (move,
 * trim by typing, remove), the removed parts (put back), the muted parts and
 * the blurs; the transcript sits beside it: click a line to go there, tick
 * lines and "Cut these lines". The preview plays the original piece by piece
 * in the copy's order, the sound goes off inside muted parts, blur boxes are
 * drawn live over the picture (CSS backdrop-filter). The draft is saved by
 * itself (recordings.edit.save).
 *
 * Edit JSON (version 2, App\Services\Meet\MeetEdit), times in seconds of the
 * ORIGINAL recording, boxes as fractions of the frame:
 *   {version: 2, pieces: [{id, s, e}] (in the copy's order; no moment of the
 *    original in two pieces), mutes: [{s, e}],
 *    blurs: [{id, s, e, x, y, w, h, style: 'blur'|'pixelate', strength: 0..1, label?}]}
 * (a version 1 draft, cuts only, reads as the recording minus the cuts).
 * Mutes and blurs belong to the original's moments, so they move with their piece.
 *
 * "Make the copy", all in this browser and with constant memory however long
 * the recording is (a 1-hour meeting is ~2.5 GB):
 *   - Input(UrlSource) reads the original by HTTP ranges (never the whole file);
 *   - the pieces are decoded one by one in the copy's order (VideoSampleSink /
 *     AudioSampleSink over [start, end); pieces that run on in the original
 *     are read as one), each decoded frame goes straight to the H.264 encoder
 *     (VideoSampleSource, a key frame every 2 s) at its new time (where its
 *     piece starts on the copy + how far into the piece it is), with every blur
 *     on at that moment written into its planes (blur or pixelate); the sound
 *     is copied per piece with silence inside the muted parts (20 ms fades) and
 *     a tiny fade at each join, re-timed sample by sample and encoded as AAC
 *     (the AAC encoder extension when the browser has none); picture and sound
 *     are fed together so the file interleaves;
 *   - Mp4OutputFormat (moov at the end) writes through a StreamTarget into a
 *     file on the browser's private disk (OPFS) via a worker with a sync
 *     access handle (the meet-recorder.js pattern);
 *   - Studio.upload (chunked) puts the file in the library (source "edit"), the action
 *     `edited` links it to the recording, the private-disk file is removed.
 *
 * The pure parts (merge, normalize, layout, split, move, removeOut, segments,
 * gainAt, screenBlurs, silentEnds, bitrateFor...) and the render itself need
 * no page, so they can be checked on their own.
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const X = window.MeetEdit = window.MeetEdit || {};
    const C = window.MEET_EDIT || null;

    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const r3 = (n) => Math.round(n * 1000) / 1000;
    const r4 = (n) => Math.round(n * 10000) / 10000;
    const num = (v) => (v === null || v === undefined || v === '' ? NaN : Number(v));

    X.MIN_BOX = 0.02;
    X.MAX_ITEMS = 500;
    X.MUTE_FADE = 0.02;
    X.JOIN_FADE = 0.008;
    X.NO_BROWSER = 'Making the copy needs Google Chrome or Microsoft Edge on a computer: it uses the browser\'s video encoder (WebCodecs) and its private disk for the file.';

    class Stop extends Error {}
    X.Stop = Stop;

    // ------------------------------------------------------------------
    // Times and edits (pure)
    // ------------------------------------------------------------------

    X.fmt = (sec) => (Studio.time ? Studio.time(sec, true) : String(r3(sec)));

    /** "1:02.5", "62.5", "1:01:02" → seconds (null when it is not a time). */
    X.parseTime = function (v) {
        v = String(v === null || v === undefined ? '' : v).trim().replace(',', '.');
        if (!v) return null;
        if (/^\d+(\.\d+)?$/.test(v)) return Number(v);
        const m = /^(?:(\d+):)?(\d{1,3}):(\d{1,2}(?:\.\d+)?)$/.exec(v);
        if (!m) return null;
        return Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]);
    };

    X.uid = () => 'b' + Math.random().toString(36).slice(2, 10);

    /** [{s, e}] sorted, overlapping or touching ranges joined. */
    X.merge = function (ranges) {
        const list = (ranges || []).filter((r) => r && isFinite(r.s) && isFinite(r.e) && r.e > r.s)
            .map((r) => ({ s: Number(r.s), e: Number(r.e) }))
            .sort((a, b) => a.s - b.s || a.e - b.e);
        const out = [];
        for (const r of list) {
            const last = out[out.length - 1];
            if (last && r.s <= last.e + 0.001) last.e = Math.max(last.e, r.e);
            else out.push(r);
        }
        return out;
    };

    X.pid = () => 'p' + Math.random().toString(36).slice(2, 10);

    /** The shortest piece a split or a trim leaves, in seconds. */
    X.PIECE_MIN = 0.1;

    /** The recording (`end` seconds) minus the cuts, as pieces in order: [{id: p1.., s, e}]. */
    X.piecesFromCuts = function (cuts, end) {
        const out = [];
        let t = 0;
        for (const c of X.merge(cuts)) {
            const s = Math.max(0, c.s);
            if (s >= end) break;
            if (s - t >= 0.02) out.push({ s: r3(t), e: r3(Math.min(s, end)) });
            t = Math.max(t, c.e);
        }
        if (end - t >= 0.02) out.push({ s: r3(t), e: r3(end) });
        return out.map((p, i) => ({ id: 'p' + (i + 1), s: p.s, e: p.e }));
    };

    /** What no piece keeps of [0, end]: [{s, e}] sorted. */
    X.removed = function (pieces, end) {
        const out = [];
        let t = 0;
        for (const u of X.merge(pieces)) {
            if (u.s - t >= 0.02) out.push({ s: r3(t), e: r3(Math.min(u.s, end)) });
            t = Math.max(t, u.e);
            if (t >= end) break;
        }
        if (end - t >= 0.02) out.push({ s: r3(t), e: r3(end) });
        return out.filter((r) => r.e > r.s);
    };

    /** The pieces laid end to end on the copy: [{id, s, e, o, i}] (o: where it starts on the copy). */
    X.layout = function (pieces) {
        let o = 0;
        return pieces.map((p, i) => {
            const g = { id: p.id, s: p.s, e: p.e, o, i };
            o += p.e - p.s;
            return g;
        });
    };

    X.outLength = (pieces) => pieces.reduce((n, p) => n + p.e - p.s, 0);

    /** Index of the piece that keeps the original's moment t (no moment is in two pieces), else -1. */
    X.pieceAt = function (t, pieces) {
        for (let i = 0; i < pieces.length; i++) if (t >= pieces[i].s && t < pieces[i].e) return i;
        return -1;
    };

    /** The original's moment t on the copy (seq from X.layout); null when no piece keeps it. */
    X.toOut = function (t, seq) {
        for (const g of seq) if (t >= g.s && t < g.e) return g.o + t - g.s;
        return null;
    };

    /** Like toOut, but a removed moment lands where the next kept moment of the original starts on the copy. */
    X.snapOut = function (t, seq) {
        const at = X.toOut(t, seq);
        if (at !== null) return at;
        let next = null, last = null;
        for (const g of seq) {
            if (g.s >= t && (!next || g.s < next.s)) next = g;
            if (g.e <= t && (!last || g.e > last.e)) last = g;
        }
        if (next) return next.o;
        return last ? last.o + last.e - last.s : 0;
    };

    /** A time on the copy back on the original: {t, i} (i: the piece; the copy's end is the last piece's end). */
    X.toSrc = function (o, seq) {
        if (!seq.length) return { t: 0, i: -1 };
        for (const g of seq) {
            if (o < g.o + (g.e - g.s) - 1e-9) return { t: g.s + Math.max(0, o - g.o), i: g.i };
        }
        const g = seq[seq.length - 1];
        return { t: g.e, i: g.i };
    };

    /** Seconds of the original's [s, e] that some piece keeps. */
    X.keptOf = function (s, e, pieces) {
        let kept = 0;
        for (const p of pieces) {
            const a = Math.max(s, p.s), b = Math.min(e, p.e);
            if (b > a) kept += b - a;
        }
        return kept;
    };

    /** The pieces each cut by fn(piece, o) → [a, b] of the original to take out of it (or null). */
    function carve(pieces, fn) {
        const out = [];
        let o = 0;
        for (const p of pieces) {
            const len = p.e - p.s;
            const r = fn(p, o);
            o += len;
            if (!r || r[1] - r[0] <= 1e-6) {
                out.push(p);
                continue;
            }
            const left = { id: p.id, s: p.s, e: r3(r[0]) };
            const right = { id: X.pid(), s: r3(r[1]), e: p.e };
            if (left.e - left.s >= 0.02) out.push(left);
            else right.id = p.id;
            if (right.e - right.s >= 0.02) out.push(right);
        }
        return out;
    }

    /** The pieces with the copy's [a, b] taken out (a piece is split when the part is inside it). */
    X.removeOut = (pieces, a, b) => carve(pieces, (p, o) => {
        const pa = Math.max(a, o), pb = Math.min(b, o + p.e - p.s);
        return pb > pa ? [p.s + (pa - o), p.s + (pb - o)] : null;
    });

    /** The pieces with the original's [a, b] taken out, wherever those moments are on the copy. */
    X.removeSrc = (pieces, a, b) => carve(pieces, (p) => (b > p.s && a < p.e ? [Math.max(p.s, a), Math.min(p.e, b)] : null));

    /** Splits the piece under the copy's time o: {pieces, index (of the new right piece)}, or null (too near an edge, or no piece there). */
    X.split = function (pieces, o, min) {
        min = min === undefined ? X.PIECE_MIN : min;
        let at = 0;
        for (let i = 0; i < pieces.length; i++) {
            const p = pieces[i], len = p.e - p.s;
            if (o >= at && o < at + len) {
                const t = r3(p.s + (o - at));
                if (t - p.s < min || p.e - t < min) return null;
                const out = pieces.slice();
                out.splice(i, 1, { id: p.id, s: p.s, e: t }, { id: X.pid(), s: t, e: p.e });
                return { pieces: out, index: i + 1 };
            }
            at += len;
        }
        return null;
    };

    /** The pieces with piece `from` moved to index `to` (counted without it). */
    X.move = function (pieces, from, to) {
        const out = pieces.slice();
        const p = out.splice(from, 1)[0];
        out.splice(clamp(to, 0, out.length), 0, p);
        return out;
    };

    /** Where a removed part of the original goes back: after the piece that keeps what comes just before it, else before the one after it. */
    X.putBackAt = function (pieces, r) {
        let before = -1, after = -1;
        pieces.forEach((p, i) => {
            if (p.e <= r.s + 1e-3 && (before < 0 || p.e > pieces[before].e)) before = i;
            if (p.s >= r.e - 1e-3 && (after < 0 || p.s < pieces[after].s)) after = i;
        });
        if (before >= 0) return before + 1;
        return after >= 0 ? after : pieces.length;
    };

    /**
     * The copy's parts as the render reads them: [{a, b, o}] in the copy's
     * order. Pieces that run on in the original (a split that was not moved)
     * are joined; a piece that reaches the server's length (nominal) runs to
     * the file's real end (dur), so no sliver is lost there.
     */
    X.segments = function (pieces, dur, nominal) {
        const segs = [];
        for (const p of pieces) {
            const a = Math.max(0, p.s);
            let b = p.e;
            if (nominal > 0 && b >= nominal - 0.05) b = Math.max(b, dur);
            b = Math.min(b, dur);
            if (b - a < 0.02) continue;
            const last = segs[segs.length - 1];
            if (last && Math.abs(last.b - a) < 0.001) last.b = b;
            else segs.push({ a, b });
        }
        let o = 0;
        segs.forEach((g) => {
            g.o = r3(o);
            o += g.b - g.a;
        });
        return segs;
    };

    /** True when the pieces are just the whole recording in order (split points do not count). */
    X.untouched = function (pieces, end) {
        return !X.removed(pieces, end).length && pieces.every((p, i) => i === 0 || p.s >= pieces[i - 1].e - 0.001);
    };

    /**
     * An edit tidied the way the server keeps it: times inside [0, limit],
     * pieces in their order with no moment in two of them (an edit with no
     * pieces is the recording minus its cuts, `full` seconds long), mutes
     * merged, boxes on the picture.
     */
    X.normalize = function (edit, limit, full) {
        edit = edit || {};
        const L = limit > 0 ? limit : Infinity;
        const F = full > 0 ? Math.min(full, L) : L;
        const range = (r) => {
            if (!r) return null;
            let s = num(r.s), e = num(r.e);
            if (!isFinite(s) || !isFinite(e)) return null;
            s = r3(clamp(s, 0, L));
            e = r3(clamp(e, 0, L));
            return e - s >= 0.01 ? { s, e } : null;
        };
        let pieces;
        if (Array.isArray(edit.pieces) && edit.pieces.length) {
            const seen = {}, taken = [];
            pieces = [];
            for (const raw of edit.pieces) {
                const r = range(raw);
                if (!r) continue;
                // a moment already in an earlier piece is left out of this one
                let bits = [r];
                for (const u of taken) {
                    bits = bits.flatMap((b) => (u.e <= b.s || u.s >= b.e ? [b] : [{ s: b.s, e: u.s }, { s: u.e, e: b.e }].filter((x) => x.e - x.s >= 0.02)));
                }
                let id = typeof raw.id === 'string' && /^[A-Za-z0-9_-]{1,40}$/.test(raw.id) ? raw.id : X.pid();
                for (const b of bits) {
                    if (seen[id]) id = X.pid();
                    seen[id] = true;
                    pieces.push({ id, s: r3(b.s), e: r3(b.e) });
                    taken.push(b);
                }
            }
        } else {
            pieces = isFinite(F) ? X.piecesFromCuts((edit.cuts || []).map(range).filter(Boolean), F) : [];
        }
        pieces = pieces.slice(0, X.MAX_ITEMS);
        const mutes = X.merge((edit.mutes || []).map(range).filter(Boolean)).slice(0, X.MAX_ITEMS);
        const seen = {};
        const blurs = (edit.blurs || []).map((b) => {
            const r = range(b);
            if (!r) return null;
            const w = clamp(isFinite(num(b.w)) ? num(b.w) : 0.2, X.MIN_BOX, 1);
            const h = clamp(isFinite(num(b.h)) ? num(b.h) : 0.2, X.MIN_BOX, 1);
            const x = clamp(isFinite(num(b.x)) ? num(b.x) : 0, 0, 1 - w);
            const y = clamp(isFinite(num(b.y)) ? num(b.y) : 0, 0, 1 - h);
            const id = typeof b.id === 'string' && /^[A-Za-z0-9_-]{1,40}$/.test(b.id) && !seen[b.id] ? b.id : X.uid();
            seen[id] = true;
            const o = {
                id, s: r.s, e: r.e, x: r4(x), y: r4(y), w: r4(Math.min(w, 1 - r4(x))), h: r4(Math.min(h, 1 - r4(y))),
                style: b.style === 'pixelate' ? 'pixelate' : 'blur',
                strength: r3(clamp(isFinite(num(b.strength)) ? num(b.strength) : 0.7, 0, 1)),
            };
            const label = String(b.label || '').replace(/\s+/g, ' ').trim().slice(0, 60);
            if (label) o.label = label;
            return o;
        }).filter(Boolean).sort((a, b) => a.s - b.s || a.e - b.e).slice(0, X.MAX_ITEMS);
        return { version: 2, pieces, mutes, blurs };
    };

    /** Index of the range of `list` (sorted) that holds t, else -1. */
    X.find = function (t, list) {
        for (let i = 0; i < list.length; i++) {
            if (t < list[i].s) return -1;
            if (t < list[i].e) return i;
        }
        return -1;
    };

    /** The sound's gain at t: 0 inside a muted part, fading over `fade` seconds just outside it. */
    X.gainAt = function (t, mutes, fade) {
        fade = fade === undefined ? X.MUTE_FADE : fade;
        let g = 1;
        for (const m of mutes) {
            if (t >= m.s && t <= m.e) return 0;
            if (t > m.s - fade && t < m.s) g = Math.min(g, (m.s - t) / fade);
            else if (t > m.e && t < m.e + fade) g = Math.min(g, (t - m.e) / fade);
        }
        return g;
    };

    X.blursAt = (t, blurs) => blurs.filter((b) => t >= b.s && t < b.e);

    /** Blur radius (px, the CSS standard deviation) for a strength on a frame `H` tall. */
    X.blurPx = (strength, H) => Math.max(2, Math.round((4 + 36 * clamp(Number(strength) || 0, 0, 1)) * (H || 1080) / 1080));

    /** Pixel block size (px) for a strength on a frame `H` tall. */
    X.pixelPx = (strength, H) => Math.max(4, Math.round((8 + 56 * clamp(Number(strength) || 0, 0, 1)) * (H || 1080) / 1080));

    /**
     * The copy's video bitrate: ~6 Mbps at 1080p, ~3.5 Mbps at 720p (by
     * pixels in between), lowered when that would make the file bigger than
     * the library takes (maxBytes, 2 GB by default) — a long copy stays in.
     */
    X.bitrateFor = function (W, H, seconds, maxBytes, audioBps) {
        const px = W * H, p720 = 1280 * 720, p1080 = 1920 * 1080;
        let bps;
        if (px >= p1080) bps = 6000000 * Math.min(1.6, px / p1080);
        else if (px >= p720) bps = 3500000 + 2500000 * (px - p720) / (p1080 - p720);
        else bps = Math.max(1000000, 3500000 * px / p720);
        if (maxBytes > 0 && seconds > 0) {
            const room = (maxBytes * 0.94 - 4e6) * 8 / seconds - (audioBps || 160000);
            if (room < 800000) {
                throw new Error('The copy would be too long for your library (it takes up to ' + Math.round(maxBytes / 1073741824 * 10) / 10 + ' GB). Cut more, or make it in parts.');
            }
            bps = Math.min(bps, room);
        }
        return Math.round(bps);
    };

    const SHARED = /^(screen|media):/;
    const tileOk = (t) => Array.isArray(t) && t.length >= 4 && t.slice(0, 4).every((n) => isFinite(Number(n))) && Number(t[2]) > 0.01 && Number(t[3]) > 0.01;
    const sameTile = (a, b) => tileOk(b) && a.every((v, i) => Math.abs(v - Number(b[i])) < 0.005);

    /**
     * "Blur every screen share": the recording's layout log ([[tMs, {key: [x, y, w, h]}]])
     * as blur items over each shared screen or video ("screen:" / "media:" keys)
     * for as long as it is on the stage (a new item when its place changes).
     */
    X.screenBlurs = function (layout, dur, strength) {
        const rows = (layout || []).filter((r) => Array.isArray(r) && r[1] && typeof r[1] === 'object' && isFinite(Number(r[0])))
            .map((r) => [Number(r[0]) / 1000, r[1]]).sort((a, b) => a[0] - b[0]);
        const open = {};
        const spans = [];
        const close = (k, t) => {
            const o = open[k];
            if (o && t - o.s >= 0.3) spans.push({ s: o.s, e: t, rect: o.rect });
            delete open[k];
        };
        for (const [t, lay] of rows) {
            const keys = Object.keys(lay).filter((k) => SHARED.test(k) && tileOk(lay[k]));
            for (const k of Object.keys(open)) if (!keys.includes(k) || !sameTile(open[k].rect, lay[k])) close(k, t);
            for (const k of keys) if (!open[k]) open[k] = { s: t, rect: lay[k].slice(0, 4).map(Number) };
        }
        for (const k of Object.keys(open)) close(k, dur);
        return spans.map((sp) => {
            const x = clamp(sp.rect[0], 0, 1 - X.MIN_BOX), y = clamp(sp.rect[1], 0, 1 - X.MIN_BOX);
            return {
                id: X.uid(), s: r3(Math.max(0, sp.s)), e: r3(dur > 0 ? Math.min(dur, sp.e) : sp.e),
                x: r4(x), y: r4(y), w: r4(clamp(sp.rect[2], X.MIN_BOX, 1 - x)), h: r4(clamp(sp.rect[3], X.MIN_BOX, 1 - y)),
                style: 'blur', strength: strength === undefined ? 0.8 : strength, label: 'Screen',
            };
        }).filter((b) => b.e - b.s >= 0.3);
    };

    /**
     * Silence at the start and the end, from the sound's peaks ({bucket, peaks}):
     * {start, end} — cut [0, start] and [end, dur] (each null when there is none worth cutting).
     */
    X.silentEnds = function (wave, dur) {
        if (!wave || !wave.peaks || !wave.peaks.length) return null;
        const p = wave.peaks, n = p.length;
        let max = 0;
        for (let i = 0; i < n; i++) if (p[i] > max) max = p[i];
        if (max <= 0) return null;
        const thr = Math.max(0.012, max * 0.06);
        let a = -1, b = -1;
        for (let i = 0; i < n; i++) if (p[i] >= thr) { a = i; break; }
        for (let i = n - 1; i >= 0; i--) if (p[i] >= thr) { b = i; break; }
        if (a < 0) return null;
        const start = Math.max(0, a * wave.bucket - 0.5);
        const end = Math.min(dur, (b + 1) * wave.bucket + 0.8);
        return { start: start >= 1 ? r3(start) : null, end: dur - end >= 1 ? r3(end) : null };
    };

    // ------------------------------------------------------------------
    // The browser's private disk (OPFS), written by a worker with sync
    // access handles: the copy goes straight to a file, nothing waits in memory
    // ------------------------------------------------------------------

    const DIR = 'meet-edits';
    let worker = null, seq = 0;
    const waiting = new Map();
    function disk(op, name, buf, at) {
        if (!worker) {
            const src = [
                'const h = {};',
                'async function dir() { const r = await navigator.storage.getDirectory(); return r.getDirectoryHandle("' + DIR + '", { create: true }); }',
                'onmessage = async (e) => {',
                '  const { op, name, buf, at, id } = e.data;',
                '  try {',
                '    let out = null;',
                '    if (op === "open") { const fh = await (await dir()).getFileHandle(name, { create: true }); h[name] = await fh.createSyncAccessHandle(); h[name].truncate(0); }',
                '    else if (op === "writeAt") { h[name].write(new Uint8Array(buf), { at }); }',
                '    else if (op === "size") { out = h[name] ? h[name].getSize() : 0; }',
                '    else if (op === "close") { if (h[name]) { h[name].flush(); h[name].close(); delete h[name]; } }',
                '    else if (op === "put") { const fh = await (await dir()).getFileHandle(name, { create: true }); const a = await fh.createSyncAccessHandle(); a.truncate(0); a.write(new Uint8Array(buf), { at: 0 }); a.flush(); a.close(); }',
                '    postMessage({ id, ok: true, out });',
                '  } catch (err) { postMessage({ id, ok: false, error: String((err && err.message) || err) }); }',
                '};',
            ].join('\n');
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = (e) => {
                const w = waiting.get(e.data.id);
                if (!w) return;
                waiting.delete(e.data.id);
                if (e.data.ok) w.resolve(e.data.out);
                else w.reject(new Error(e.data.error));
            };
        }
        const id = ++seq;
        return new Promise((resolve, reject) => {
            waiting.set(id, { resolve, reject });
            const msg = { op, name, id, at };
            if (buf) {
                msg.buf = buf;
                worker.postMessage(msg, [buf]);
            } else {
                worker.postMessage(msg);
            }
        });
    }
    async function dirHandle() {
        const root = await navigator.storage.getDirectory();
        return root.getDirectoryHandle(DIR, { create: true });
    }
    X.opfsFile = async function (name) {
        const f = await (await (await dirHandle()).getFileHandle(name)).getFile();
        return new File([f], name, { type: 'video/mp4' }); // still read from the disk, not memory
    };
    X.opfsRemove = async function (name) {
        try {
            await (await dirHandle()).removeEntry(name);
        } catch (e) { /* already gone, or still open in another tab */ }
    };
    /** Copies left by a closed tab or a crash (older than `hours`) are removed. */
    X.opfsSweep = async function (hours) {
        try {
            const dir = await dirHandle();
            const old = Date.now() - (hours || 6) * 3600000;
            for await (const [name, h] of dir.entries()) {
                if (h.kind !== 'file') continue;
                try {
                    const f = await h.getFile();
                    if (f.lastModified < old) await dir.removeEntry(name);
                } catch (e) { /* in use */ }
            }
        } catch (e) { /* no private disk */ }
    };
    let opfsOk = null;
    X.opfsOk = async function () {
        if (opfsOk !== null) return opfsOk;
        try {
            if (!navigator.storage || !navigator.storage.getDirectory || typeof Worker !== 'function') throw new Error('no OPFS');
            await disk('put', '.probe', new TextEncoder().encode('{"ok":1}').buffer);
            await X.opfsRemove('.probe');
            opfsOk = true;
        } catch (e) {
            opfsOk = false;
        }
        return opfsOk;
    };

    /** null when this browser can make the copy; else what it lacks ('webcodecs' | 'disk'). */
    X.unsupported = async function () {
        if (typeof window.VideoEncoder !== 'function' || typeof window.VideoDecoder !== 'function'
            || typeof window.AudioEncoder !== 'function' || typeof window.AudioDecoder !== 'function') return 'webcodecs';
        if (!(await X.opfsOk())) return 'disk';
        return null;
    };

    /** Throws when the private disk has no room for `bytes`. */
    X.roomFor = async function (bytes) {
        try {
            const est = await navigator.storage.estimate();
            if (est && est.quota && est.quota - (est.usage || 0) < bytes * 1.05) {
                throw new Error('This computer does not have enough free disk space for the browser to hold the copy while it is made (about ' + Studio.bytes(bytes) + '). Free some space and try again.');
            }
        } catch (e) {
            if (/disk space/.test(e.message)) throw e;
        }
    };

    // ------------------------------------------------------------------
    // Blur boxes drawn into a frame (the render; the same maths as the preview)
    // ------------------------------------------------------------------

    function scratch(pool, key, w, h) {
        let c = pool[key];
        if (!c) c = pool[key] = document.createElement('canvas');
        if (c.width < w || c.height < h) {
            c.width = Math.max(c.width, w);
            c.height = Math.max(c.height, h);
        }
        return c;
    }

    /** Blurs [x, y, w, h] of the frame on `canvas` (already drawn) in place. */
    function blurBox(ctx, canvas, W, H, x, y, w, h, r, pool) {
        const pad = Math.ceil(r * 2.5);
        const cw = w + 2 * pad, ch = h + 2 * pad;
        const sc = scratch(pool, 'blur', cw, ch);
        const sg = sc.getContext('2d');
        const sx0 = Math.max(0, x - pad), sy0 = Math.max(0, y - pad);
        const sx1 = Math.min(W, x + w + pad), sy1 = Math.min(H, y + h + pad);
        const ox = sx0 - (x - pad), oy = sy0 - (y - pad), iw = sx1 - sx0, ih = sy1 - sy0;
        sg.clearRect(0, 0, cw, ch);
        sg.drawImage(canvas, sx0, sy0, iw, ih, ox, oy, iw, ih);
        // where the box meets the picture's edge, the edge is stretched outwards
        // (a blur would otherwise pull in nothing and darken that side)
        if (ox > 0) sg.drawImage(sc, ox, oy, 1, ih, 0, oy, ox, ih);
        if (ox + iw < cw) sg.drawImage(sc, ox + iw - 1, oy, 1, ih, ox + iw, oy, cw - ox - iw, ih);
        if (oy > 0) sg.drawImage(sc, 0, oy, cw, 1, 0, 0, cw, oy);
        if (oy + ih < ch) sg.drawImage(sc, 0, oy + ih - 1, cw, 1, 0, oy + ih, cw, ch - oy - ih);
        ctx.save();
        ctx.beginPath();
        ctx.rect(x, y, w, h);
        ctx.clip();
        ctx.filter = 'blur(' + r + 'px)';
        ctx.drawImage(sc, 0, 0, cw, ch, x - pad, y - pad, cw, ch);
        ctx.restore();
    }

    /**
     * A mosaic in place: every px x px block of the RGBA pixels (w x h) takes
     * the block's average colour (a real average, not one sampled pixel: a
     * scaled-down canvas samples, and fine patterns came out as sharp stripes).
     */
    X.mosaic = function (rgba, w, h, px) {
        px = Math.max(2, Math.round(px));
        for (let by = 0; by < h; by += px) {
            const bh = Math.min(px, h - by);
            for (let bx = 0; bx < w; bx += px) {
                const bw = Math.min(px, w - bx);
                let r = 0, g = 0, b = 0;
                for (let y = by; y < by + bh; y++) {
                    let i = (y * w + bx) * 4;
                    for (let x = 0; x < bw; x++, i += 4) {
                        r += rgba[i];
                        g += rgba[i + 1];
                        b += rgba[i + 2];
                    }
                }
                const n = bw * bh;
                r = r / n;
                g = g / n;
                b = b / n;
                for (let y = by; y < by + bh; y++) {
                    let i = (y * w + bx) * 4;
                    for (let x = 0; x < bw; x++, i += 4) {
                        rgba[i] = r;
                        rgba[i + 1] = g;
                        rgba[i + 2] = b;
                    }
                }
            }
        }
        return rgba;
    };

    /** Pixelates [x, y, w, h] of the frame on `canvas` in place. */
    function pixelBox(ctx, x, y, w, h, px) {
        const img = ctx.getImageData(x, y, w, h);
        X.mosaic(img.data, w, h, px);
        ctx.putImageData(img, x, y);
    }

    /** Every blur in `blurs` drawn over the frame on `canvas` (W x H). */
    X.drawBlurs = function (ctx, canvas, W, H, blurs, pool) {
        pool = pool || {};
        for (const b of blurs) {
            const x = clamp(Math.round(b.x * W), 0, W - 2), y = clamp(Math.round(b.y * H), 0, H - 2);
            const w = clamp(Math.round(b.w * W), 2, W - x), h = clamp(Math.round(b.h * H), 2, H - y);
            if (b.style === 'pixelate') pixelBox(ctx, x, y, w, h, X.pixelPx(b.strength, H));
            else blurBox(ctx, canvas, W, H, x, y, w, h, X.blurPx(b.strength, H), pool);
        }
    };

    // ------------------------------------------------------------------
    // Blur boxes written into a decoded frame's own planes (the render)
    //
    // The decoded picture goes to the encoder as it is (YUV in, YUV out: no
    // colour change, and faster); only the boxes are drawn on small canvases
    // and written back into the frame's Y/U/V planes with the frame's own
    // matrix and range. Drawing whole frames on a canvas instead lets the
    // browser turn RGB back into YUV its own way: in Chrome on Windows the
    // levels came out stretched (full range marked as limited), so blacks and
    // whites of the whole copy looked harsher than the original.
    // ------------------------------------------------------------------

    X.YUV_FORMATS = ['I420', 'NV12'];

    /** [kr, kb] of the frame's matrix (BT.601 when the file says nothing, as the browser assumes when it draws it). */
    function matrixOf(cs) {
        const m = cs && cs.matrix;
        if (m === 'bt709') return [0.2126, 0.0722];
        if (m === 'bt2020-ncl') return [0.2627, 0.0593];
        return [0.299, 0.114];
    }

    /** A box of the frame (even-aligned, for the half-size colour planes) as RGBA, blurred or pixelated. */
    function boxRgba(sample, W, H, b, pool) {
        const x = clamp(Math.round(b.x * W / 2) * 2, 0, W - 2), y = clamp(Math.round(b.y * H / 2) * 2, 0, H - 2);
        const w = clamp(Math.round(b.w * W / 2) * 2, 2, W - x), h = clamp(Math.round(b.h * H / 2) * 2, 2, H - y);
        let out = pool.out;
        if (!out) {
            out = pool.out = document.createElement('canvas');
            pool.outCtx = out.getContext('2d', { willReadFrequently: true });
        }
        if (out.width !== w || out.height !== h) {
            out.width = w;
            out.height = h;
        }
        const og = pool.outCtx;
        og.clearRect(0, 0, w, h);
        if (b.style === 'pixelate') {
            sample.draw(og, x, y, w, h, 0, 0, w, h);
            const img = og.getImageData(0, 0, w, h);
            return { x, y, w, h, rgba: X.mosaic(img.data, w, h, X.pixelPx(b.strength, H)) };
        } else {
            const r = X.blurPx(b.strength, H), pad = Math.ceil(r * 2.5);
            const cw = w + 2 * pad, ch = h + 2 * pad;
            const sc = scratch(pool, 'region', cw, ch);
            const sg = sc.getContext('2d');
            const sx0 = Math.max(0, x - pad), sy0 = Math.max(0, y - pad);
            const sx1 = Math.min(W, x + w + pad), sy1 = Math.min(H, y + h + pad);
            const ox = sx0 - (x - pad), oy = sy0 - (y - pad), iw = sx1 - sx0, ih = sy1 - sy0;
            sg.clearRect(0, 0, cw, ch);
            sample.draw(sg, sx0, sy0, iw, ih, ox, oy, iw, ih);
            if (ox > 0) sg.drawImage(sc, ox, oy, 1, ih, 0, oy, ox, ih);
            if (ox + iw < cw) sg.drawImage(sc, ox + iw - 1, oy, 1, ih, ox + iw, oy, cw - ox - iw, ih);
            if (oy > 0) sg.drawImage(sc, 0, oy, cw, 1, 0, 0, cw, oy);
            if (oy + ih < ch) sg.drawImage(sc, 0, oy + ih - 1, cw, 1, 0, oy + ih, cw, ch - oy - ih);
            og.filter = 'blur(' + r + 'px)';
            og.drawImage(sc, 0, 0, cw, ch, -pad, -pad, cw, ch);
            og.filter = 'none';
        }
        return { x, y, w, h, rgba: og.getImageData(0, 0, w, h).data };
    }

    /** RGBA (w x h) written into I420 / NV12 planes at (x, y), with the frame's matrix and range. */
    X.writeYuv = function (buf, layout, format, box, cs) {
        const { x, y, w, h, rgba } = box;
        const [kr, kb] = matrixOf(cs);
        const kg = 1 - kr - kb, full = !!(cs && cs.fullRange);
        const ys = (full ? 255 : 219) / 255, yo = full ? 0 : 16, cs2 = (full ? 255 : 224) / 255;
        const ub = cs2 / (2 * (1 - kb)), vr = cs2 / (2 * (1 - kr));
        const P = layout[0];
        for (let j = 0; j < h; j++) {
            let o = P.offset + (y + j) * P.stride + x, i = j * w * 4;
            for (let k = 0; k < w; k++, i += 4) {
                const v = yo + ys * (kr * rgba[i] + kg * rgba[i + 1] + kb * rgba[i + 2]) + 0.5;
                buf[o++] = v < 0 ? 0 : v > 255 ? 255 : v;
            }
        }
        const nv12 = format === 'NV12';
        const U = layout[1], V = nv12 ? layout[1] : layout[2];
        for (let j = 0; j < h; j += 2) {
            const cy = (y + j) >> 1;
            for (let k = 0; k < w; k += 2) {
                const i = (j * w + k) * 4, n = i + w * 4;
                const r = (rgba[i] + rgba[i + 4] + rgba[n] + rgba[n + 4]) / 4;
                const g = (rgba[i + 1] + rgba[i + 5] + rgba[n + 1] + rgba[n + 5]) / 4;
                const bb = (rgba[i + 2] + rgba[i + 6] + rgba[n + 2] + rgba[n + 6]) / 4;
                const l = kr * r + kg * g + kb * bb;
                const u = 128 + ub * (bb - l) + 0.5, v = 128 + vr * (r - l) + 0.5;
                const cx = (x + k) >> 1;
                if (nv12) {
                    const o = U.offset + cy * U.stride + cx * 2;
                    buf[o] = u < 0 ? 0 : u > 255 ? 255 : u;
                    buf[o + 1] = v < 0 ? 0 : v > 255 ? 255 : v;
                } else {
                    buf[U.offset + cy * U.stride + cx] = u < 0 ? 0 : u > 255 ? 255 : u;
                    buf[V.offset + cy * V.stride + cx] = v < 0 ? 0 : v > 255 ? 255 : v;
                }
            }
        }
    };

    /** The decoded frame with the blurs written in: a new VideoSample at tOut (the caller closes both). */
    async function blurredSample(MB, sample, W, H, blurs, pool, tOut, len) {
        const buf = new Uint8Array(sample.allocationSize());
        const layout = await sample.copyTo(buf);
        const c = sample.colorSpace || {};
        const cs = { primaries: c.primaries || null, transfer: c.transfer || null, matrix: c.matrix || null, fullRange: c.fullRange === true };
        for (const b of blurs) X.writeYuv(buf, layout, sample.format, boxRgba(sample, W, H, b, pool), cs);
        const frame = new VideoFrame(buf, {
            format: sample.format, codedWidth: W, codedHeight: H, layout,
            timestamp: Math.round(tOut * 1e6), duration: Math.round(len * 1e6), colorSpace: cs,
        });
        return new MB.VideoSample(frame);
    }

    // ------------------------------------------------------------------
    // Making the copy (Mediabunny, in this browser)
    // ------------------------------------------------------------------

    const read = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);

    let aacReady = null;
    async function ensureAac(MB, channels, rate) {
        let ok = false;
        try {
            ok = await MB.canEncodeAudio('aac', { numberOfChannels: channels || 2, sampleRate: rate || 48000 });
        } catch (e) {
            ok = false;
        }
        if (ok) return;
        if (!aacReady) {
            aacReady = import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => m.registerAacEncoder());
        }
        await aacReady;
    }

    /** Multiplies the planar samples by the edit's gain (muted parts, fades at joins), only where needed. */
    function applyGain(data, ch, count, rate, t0, mutes, seg) {
        const t1 = t0 + count / rate, F = X.MUTE_FADE, J = X.JOIN_FADE;
        const local = mutes.filter((m) => m.s - F < t1 && m.e + F > t0);
        const fadeIn = seg.fadeIn && t0 < seg.a + J;
        const fadeOut = seg.fadeOut && t1 > seg.b - J;
        if (!local.length && !fadeIn && !fadeOut) return;
        for (let i = 0; i < count; i++) {
            const t = t0 + i / rate;
            let g = local.length ? X.gainAt(t, local, F) : 1;
            if (fadeIn) g *= clamp((t - seg.a) / J, 0, 1);
            if (fadeOut) g *= clamp((seg.b - t) / J, 0, 1);
            if (g !== 1) for (let c = 0; c < ch; c++) data[c * count + i] *= g;
        }
    }

    /**
     * The copy's sound, piece by piece: {sample (an AudioSample at its new
     * time), end (seconds on the copy)}. Times come from a running sample
     * count, so the sound is seamless; a gap in the source is filled with
     * silence and an overlap dropped, so it stays in step with the picture.
     */
    async function* soundPieces(MB, track, segs, mutes, dur) {
        const sink = new MB.AudioSampleSink(track);
        let rate = 0, ch = 0, outFrames = 0;
        const silence = function* (frames) {
            while (frames > 0) {
                const n = Math.min(frames, rate);
                const sample = new MB.AudioSample({ data: new Float32Array(n * ch), format: 'f32-planar', numberOfChannels: ch, sampleRate: rate, timestamp: outFrames / rate });
                outFrames += n;
                frames -= n;
                yield { sample, end: outFrames / rate };
            }
        };
        for (let k = 0; k < segs.length; k++) {
            // a tiny fade at every join (and where the copy starts or ends inside the recording), so no click is heard
            const seg = Object.assign({}, segs[k], { fadeIn: k > 0 || segs[k].a > 0.001, fadeOut: k < segs.length - 1 || segs[k].b < dur - 0.001 });
            for await (const s of sink.samples(seg.a, seg.b)) {
                try {
                    if (!rate) {
                        rate = s.sampleRate;
                        ch = s.numberOfChannels;
                    }
                    if (s.sampleRate !== rate || s.numberOfChannels !== ch) continue;
                    const n = s.numberOfFrames, ts = s.timestamp;
                    const i0 = Math.max(0, Math.ceil((seg.a - ts) * rate - 1e-6));
                    const i1 = Math.min(n, Math.ceil((seg.b - ts) * rate - 1e-6));
                    if (i1 <= i0) continue;
                    const want = Math.round((seg.o + (ts + i0 / rate - seg.a)) * rate);
                    let from = i0;
                    if (want > outFrames + 2) yield* silence(want - outFrames);
                    else if (want < outFrames - 2) from += outFrames - want;
                    if (from >= i1) continue;
                    const count = i1 - from;
                    const data = new Float32Array(count * ch);
                    for (let c = 0; c < ch; c++) {
                        s.copyTo(data.subarray(c * count, (c + 1) * count), { planeIndex: c, format: 'f32-planar', frameOffset: from, frameCount: count });
                    }
                    applyGain(data, ch, count, rate, ts + from / rate, mutes, seg);
                    const sample = new MB.AudioSample({ data, format: 'f32-planar', numberOfChannels: ch, sampleRate: rate, timestamp: outFrames / rate });
                    outFrames += count;
                    yield { sample, end: outFrames / rate };
                } finally {
                    s.close();
                }
            }
        }
    }

    /**
     * Makes the edited copy of the recording at o.url into a file on the
     * private disk. o: {url, edit, id, duration (fallback), nominal (the
     * server's length: a cut reaching it runs to the real end), maxBytes,
     * onProgress({phase, p, done, total, speed, left}), signal}.
     * Resolves {file, name, width, height, duration, thumb, frames, elapsed, speed, bitrate}.
     */
    X.render = async function (o) {
        const progress = o.onProgress || function () {};
        const signal = o.signal || { aborted: false };
        if (await X.unsupported()) throw new Error(X.NO_BROWSER);
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(o.url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        const name = 'edit-' + (o.id || 0) + '-' + Date.now() + '.mp4';
        let output = null, opened = false, finished = false;
        try {
            progress({ phase: 'prepare', p: 0 });
            const vt = await input.getPrimaryVideoTrack();
            if (!vt) throw new Error('The recording has no picture to copy.');
            if (!(await vt.canDecode())) throw new Error('This browser cannot read the recording\'s video. ' + X.NO_BROWSER);
            let at = await input.getPrimaryAudioTrack();
            if (at && !(await at.canDecode())) at = null;
            const sw = await read(vt, 'getDisplayWidth', 'displayWidth');
            const sh = await read(vt, 'getDisplayHeight', 'displayHeight');
            const W = Math.max(2, sw - (sw % 2)), H = Math.max(2, sh - (sh % 2)); // H.264 wants even sizes
            let dur = 0;
            try {
                dur = await input.computeDuration();
            } catch (e) {
                dur = 0;
            }
            if (!(dur > 0)) dur = Number(o.duration) || 0;
            const edit = X.normalize(o.edit, 0, Number(o.nominal) || dur);
            const segs = X.segments(edit.pieces, dur, Number(o.nominal) || 0);
            const outDur = segs.reduce((n, g) => n + g.b - g.a, 0);
            if (!(outDur >= 0.5)) throw new Error('The edit leaves nothing of the recording to keep.');
            const channels = at ? await read(at, 'getNumberOfChannels', 'numberOfChannels') : 0;
            const rate = at ? await read(at, 'getSampleRate', 'sampleRate') : 0;
            const audioBps = at ? (channels > 1 ? 160000 : 128000) : 0;
            const bitrate = X.bitrateFor(W, H, outDur, Number(o.maxBytes) || 0, audioBps);
            await X.roomFor(Math.ceil((bitrate + audioBps) * outDur / 8 * 1.04) + 8e6);
            if (!(await MB.canEncodeVideo('avc', { width: W, height: H, bitrate }))) {
                throw new Error('This browser cannot encode H.264 video at ' + W + '×' + H + '. Update Chrome or Edge.');
            }
            if (at) await ensureAac(MB, channels, rate);

            // the picture: decoded frames straight to the encoder (blur boxes written into their planes);
            // a canvas only for an odd size or a frame the browser will not hand over as I420/NV12
            const canvas = document.createElement('canvas');
            canvas.width = W;
            canvas.height = H;
            const ctx = canvas.getContext('2d', { alpha: false });
            const direct = W === sw && H === sh;
            await disk('open', name);
            opened = true;
            const ws = new WritableStream({ write: (chunk) => disk('writeAt', name, chunk.data.slice().buffer, chunk.position) });
            output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: false }), target: new MB.StreamTarget(ws, { chunked: true, chunkSize: 8 * 1024 * 1024 }) });
            const vsrc = new MB.VideoSampleSource({ codec: 'avc', bitrate, keyFrameInterval: 2 });
            output.addVideoTrack(vsrc);
            let asrc = null;
            if (at) {
                asrc = new MB.AudioSampleSource({ codec: 'aac', bitrate: audioBps });
                output.addAudioTrack(asrc);
            }
            await output.start();

            // the sound runs at most half a second ahead of the picture, so the file interleaves and nothing piles up
            const sound = at ? soundPieces(MB, at, segs, edit.mutes, dur) : null;
            let soundAt = 0, soundDone = !sound;
            const feedSound = async (until) => {
                while (!soundDone && soundAt < until) {
                    if (signal.aborted) throw new Stop('Stopped');
                    const r = await sound.next();
                    if (r.done) {
                        soundDone = true;
                        break;
                    }
                    try {
                        await asrc.add(r.value.sample);
                    } finally {
                        r.value.sample.close();
                    }
                    soundAt = r.value.end;
                }
            };

            const vsink = new MB.VideoSampleSink(vt);
            const pool = {};
            const thumbAt = Math.min(1, outDur / 3);
            let thumb = null, last = -1, frames = 0, told = 0, viaCanvas = 0;
            const started = performance.now();
            for (const g of segs) {
                for await (const sample of vsink.samples(g.a, g.b)) {
                    let tOut = 0, len = 0, out = null;
                    try {
                        if (signal.aborted) throw new Stop('Stopped');
                        const ts = sample.timestamp;
                        if (ts >= g.b - 1e-4) continue;
                        const from = Math.max(ts, g.a);
                        tOut = g.o + (from - g.a);
                        if (tOut <= last + 1e-4) continue; // a frame that would not move the copy forward
                        len = Math.max(0.001, Math.min(g.b, ts + (sample.duration > 0 ? sample.duration : 1 / 30)) - from);
                        const on = edit.blurs.length ? X.blursAt(from, edit.blurs) : [];
                        if (direct && !on.length) {
                            sample.setTimestamp(tOut);
                            sample.setDuration(len);
                            out = sample;
                        } else if (direct && X.YUV_FORMATS.includes(sample.format) && sample.codedWidth === W && sample.codedHeight === H) {
                            out = await blurredSample(MB, sample, W, H, on, pool, tOut, len);
                        } else {
                            sample.draw(ctx, 0, 0, W, H);
                            if (on.length) X.drawBlurs(ctx, canvas, W, H, on, pool);
                            out = new MB.VideoSample(canvas, { timestamp: tOut, duration: len });
                            viaCanvas++;
                        }
                        if (!thumb && tOut >= thumbAt && Studio.snapshot) {
                            const img = out.toCanvasImageSource();
                            thumb = Studio.snapshot(img, W, H, 480);
                        }
                        await feedSound(tOut + 0.5);
                        await vsrc.add(out);
                    } finally {
                        if (out && out !== sample) out.close();
                        sample.close();
                    }
                    last = tOut;
                    frames++;
                    const now = performance.now();
                    if (now - told > 250) {
                        told = now;
                        const speed = tOut / Math.max(0.001, (now - started) / 1000);
                        progress({ phase: 'render', p: tOut / outDur, done: tOut, total: outDur, speed, left: (outDur - tOut) / Math.max(0.001, speed), frames });
                    }
                }
            }
            await feedSound(Infinity);
            if (signal.aborted) throw new Stop('Stopped');
            progress({ phase: 'finish', p: 1, done: outDur, total: outDur });
            await output.finalize();
            finished = true;
            await disk('close', name);
            opened = false;
            const elapsed = (performance.now() - started) / 1000;
            return { file: await X.opfsFile(name), name, width: W, height: H, duration: r3(outDur), thumb, frames, viaCanvas, elapsed, speed: outDur / Math.max(0.001, elapsed), bitrate };
        } catch (e) {
            if (output && !finished) {
                try {
                    await output.cancel();
                } catch (x) { /* already stopped */ }
            }
            if (opened) await disk('close', name).catch(() => null);
            await X.opfsRemove(name);
            throw e;
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (x) { /* gone */ }
        }
    };

    // ------------------------------------------------------------------
    // The timeline's pictures and sound (streamed, small)
    // ------------------------------------------------------------------

    /**
     * About `count` small pictures over the whole recording, each from the key
     * frame nearest its slot (one decode each), lazily: onThumb(i, t, canvas).
     */
    X.thumbnails = async function (url, count, size, onThumb, signal) {
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const vt = await input.getPrimaryVideoTrack();
            if (!vt || !(await vt.canDecode())) return 0;
            const dur = await input.computeDuration();
            if (!(dur > 0)) return 0;
            const packets = new MB.EncodedPacketSink(vt);
            const slot = dur / count;
            const want = [], times = [];
            for (let i = 0; i < count; i++) {
                const t = (i + 0.5) * slot;
                let at = t;
                try {
                    const k = await packets.getKeyPacket(t, { metadataOnly: true });
                    if (k && Math.abs(k.timestamp - t) <= slot * 0.75) at = Math.max(0, k.timestamp);
                } catch (e) { /* the exact time then */ }
                want.push(t);
                times.push(at);
                if (signal && signal.aborted) return 0;
            }
            const sink = new MB.CanvasSink(vt, { width: size.w, height: size.h, fit: 'cover', poolSize: 1 });
            let i = 0;
            for await (const w of sink.canvasesAtTimestamps(times)) {
                if (signal && signal.aborted) break;
                if (w && w.canvas) {
                    const c = document.createElement('canvas');
                    c.width = size.w;
                    c.height = size.h;
                    c.getContext('2d').drawImage(w.canvas, 0, 0);
                    onThumb(i, want[i], c, times[i]);
                }
                i++;
            }
            return i;
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /**
     * The sound's peaks: {bucket (seconds), peaks: Float32Array of 0..1}, by
     * streaming the file's audio track (AudioSampleSink) — no AudioBuffer of
     * the whole length is ever made. onProgress(fraction, partial).
     */
    X.peaks = async function (url, opts) {
        opts = opts || {};
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const at = await input.getPrimaryAudioTrack();
            if (!at || !(await at.canDecode())) return null;
            let dur = Number(opts.duration) || 0;
            if (!(dur > 0)) {
                try {
                    dur = await input.computeDuration();
                } catch (e) {
                    dur = 0;
                }
            }
            if (!(dur > 0)) return null;
            const bucket = Math.max(0.05, dur / 12000);
            const n = Math.ceil(dur / bucket) + 1;
            const peaks = new Float32Array(n);
            const sink = new MB.AudioSampleSink(at);
            let buf = null, rested = performance.now();
            for await (const s of sink.samples()) {
                try {
                    const frames = s.numberOfFrames, rate = s.sampleRate, t0 = s.timestamp;
                    if (!buf || buf.length < frames) buf = new Float32Array(frames);
                    const v = buf.subarray(0, frames);
                    s.copyTo(v, { planeIndex: 0, format: 'f32-planar' });
                    let i = 0;
                    while (i < frames) {
                        const bi = Math.floor((t0 + i / rate) / bucket);
                        if (bi >= n) break;
                        const end = Math.min(frames, Math.max(i + 1, Math.ceil(((bi + 1) * bucket - t0) * rate)));
                        if (bi >= 0) {
                            let m = peaks[bi];
                            for (let j = i; j < end; j++) {
                                const a = v[j] < 0 ? -v[j] : v[j];
                                if (a > m) m = a;
                            }
                            peaks[bi] = m;
                        }
                        i = end;
                    }
                } finally {
                    s.close();
                }
                if (opts.signal && opts.signal.aborted) return null;
                if (performance.now() - rested > 150) {
                    if (opts.onProgress) opts.onProgress(clamp(s.timestamp / dur, 0, 1), { bucket, peaks });
                    await new Promise((r) => setTimeout(r, 0));
                    rested = performance.now();
                }
            }
            return { bucket, peaks };
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /** A link to the same file on this page's origin (fetch and a canvas need same origin). */
    X.sameOrigin = function (url) {
        try {
            const u = new URL(url, location.href);
            return u.origin === location.origin ? u.href : u.pathname + u.search;
        } catch (e) {
            return url;
        }
    };

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    if (!C || typeof document === 'undefined' || !document.getElementById('meetEdit')) return;

    if (C.studio) {
        Studio.routes = Object.assign({}, Studio.routes || {}, C.studio.routes || {});
        Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
        Studio.aacEncoderUrl = C.studio.aacEncoderUrl;
        if (C.studio.csrfUrl) Studio.csrfUrl = C.studio.csrfUrl;
    }
    const esc = Studio.esc;
    const $id = (id) => document.getElementById(id);
    const $all = (sel) => Array.from(document.querySelectorAll(sel));
    const setText = (sel, text) => $all(sel).forEach((el) => (el.textContent = text));
    const setHtml = (sel, html) => $all(sel).forEach((el) => (el.innerHTML = html));
    const setDisabled = (sel, on) => $all(sel).forEach((el) => (el.disabled = !!on));
    const toggleClass = (sel, cls, on) => $all(sel).forEach((el) => el.classList.toggle(cls, !!on));
    /** A Lucide icon (the page's <template id="ico-NAME">) as markup. */
    const ico = (name, cls) => {
        const t = $id('ico-' + name);
        const html = t ? t.innerHTML.trim() : '';
        return cls ? html.replace('class="mr-ico', 'class="mr-ico ' + cls) : html;
    };
    // Meetly's toasts, not toastr
    Studio.toast = function (type, message) {
        if (window.Meetly) window.Meetly.toast(message, type === 'error' || type === 'warning' ? 'error' : 'success');
    };
    const els = {
        root: $id('meetEdit'), video: $id('reVideo'), stage: $id('reStage'), boxes: $id('reBoxes'), badge: $id('reBadge'), hint: $id('reHint'),
        tl: $id('reTl'), inner: $id('reTlInner'), canvas: $id('reTlCanvas'),
    };
    const video = els.video;
    const LIMIT_ITEMS = (C.limits && C.limits.items) || X.MAX_ITEMS;
    const st = {
        d: null, dur: 0, maxT: 0, nominal: 0, ready: false,
        edit: { version: 2, pieces: [], mutes: [], blurs: [] },
        // the pieces laid end to end on the copy ([{id, s, e, o, i}]), the copy's length, the blur bars
        seq: [], outDur: 0, cache: null,
        // sel and markIn are times on the copy; selPiece / selBlur: ids; curId: the piece the player is in
        sel: null, markIn: null, selBlur: null, selPiece: null, curId: null, outT: null, outShow: 0, drawing: false,
        undo: [], redo: [],
        dirty: false, saving: false, savedAt: null, saveTimer: null, saveError: null,
        asEdited: true, userMuted: false, splitTold: false,
        view: { pps: 1, start: 0, fit: true },
        thumbs: [], wave: null, waveNote: 'Loading the sound…', thumbNote: 'Loading pictures…',
        rendering: null, unsupported: null, checked: new Set(), trQuery: '',
        tlDirty: true, raf: 0, hover: null,
        // a finger (tablet / phone): bigger hit areas, a drag scrolls the timeline
        touch: !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches),
    };

    const toast = (type, msg) => Studio.toast(type, msg);
    const post = (url, body) => Studio.api('POST', url, body);
    /** The recording's length as the server knows it: what "removed" is counted against. */
    const fullEnd = () => st.nominal || st.dur;

    // ---------------- edits: change, undo, save ----------------

    const snap = () => JSON.stringify({ pieces: st.edit.pieces, mutes: st.edit.mutes, blurs: st.edit.blurs });
    /** After the pieces changed: where each sits on the copy, the copy's length; selections of things gone are dropped. */
    function refresh() {
        st.seq = X.layout(st.edit.pieces);
        st.outDur = X.outLength(st.edit.pieces);
        st.cache = null;
        if (st.selPiece && !st.edit.pieces.some((p) => p.id === st.selPiece)) st.selPiece = null;
        if (st.selBlur && !st.edit.blurs.some((b) => b.id === st.selBlur)) st.selBlur = null;
    }
    function restore(json) {
        st.edit = X.normalize(JSON.parse(json), st.maxT, st.nominal);
        refresh();
    }
    function tidy() {
        st.edit = X.normalize(st.edit, st.maxT, st.nominal);
        refresh();
    }
    function pushUndo() {
        st.undo.push(snap());
        if (st.undo.length > 200) st.undo.shift();
        st.redo = [];
    }
    /** Applies fn(edit) as one undoable change. */
    function change(fn) {
        if (st.rendering || !st.ready) return false;
        const before = snap();
        const piecesBefore = JSON.stringify(st.edit.pieces);
        fn(st.edit);
        if (!st.edit.pieces.length || X.outLength(st.edit.pieces) < 1) {
            toast('warning', 'The copy has to keep at least a second of the recording.');
            restore(before);
            return false;
        }
        tidy();
        for (const k of ['pieces', 'mutes', 'blurs']) {
            if (st.edit[k].length > LIMIT_ITEMS) {
                toast('warning', 'An edit can have at most ' + LIMIT_ITEMS + ' of each kind.');
                restore(before);
                return false;
            }
        }
        if (snap() === before) return false;
        if (JSON.stringify(st.edit.pieces) !== piecesBefore) {
            // the copy's times moved: a chosen part would point at something else now
            st.sel = null;
            st.markIn = null;
        }
        st.undo.push(before);
        if (st.undo.length > 200) st.undo.shift();
        st.redo = [];
        changed();
        return true;
    }
    function changed() {
        st.dirty = true;
        st.tlDirty = true;
        fitTimeline();
        renderAll();
        scheduleSave();
    }
    function undo() {
        if (st.rendering || !st.ready) return;
        if (!st.undo.length) {
            toast('info', 'Nothing to undo.');
            return;
        }
        st.redo.push(snap());
        restore(st.undo.pop());
        st.sel = null;
        changed();
    }
    function redo() {
        if (st.rendering || !st.ready) return;
        if (!st.redo.length) {
            toast('info', 'Nothing to redo.');
            return;
        }
        st.undo.push(snap());
        restore(st.redo.pop());
        st.sel = null;
        changed();
    }

    const payload = () => ({ version: 2, pieces: st.edit.pieces, mutes: st.edit.mutes, blurs: st.edit.blurs });

    function scheduleSave(delay) {
        clearTimeout(st.saveTimer);
        st.saveTimer = setTimeout(() => save(), delay === undefined ? 1200 : delay);
        renderSaved();
    }
    async function save() {
        clearTimeout(st.saveTimer);
        if (!st.dirty) return true;
        if (st.saving) {
            scheduleSave(600);
            return st.saving;
        }
        const sent = snap();
        st.saving = (async () => {
            try {
                await post(C.routes.save, { id: C.id, edit: payload() });
                if (snap() === sent) st.dirty = false;
                st.savedAt = new Date();
                st.saveError = null;
                return true;
            } catch (e) {
                st.saveError = e.message || 'Not saved';
                if (!e.status || e.status >= 500 || e.status === 429) scheduleSave(5000); // a dropped connection: try again
                return false;
            } finally {
                st.saving = false;
                renderSaved();
                if (st.dirty && !st.saveError) scheduleSave();
            }
        })();
        renderSaved();
        return st.saving;
    }
    function renderSaved() {
        const el = $id('reSaved');
        if (!el) return;
        let html;
        if (st.saving) html = ico('loader-circle', 'mr-spin-ico') + ' Saving the draft…';
        else if (st.saveError) html = '<span class="text-danger">' + ico('circle-alert') + ' Draft not saved: ' + esc(st.saveError) + '</span>';
        else if (st.dirty) html = ico('pencil') + ' Changes not saved yet';
        else if (st.savedAt) html = ico('check') + ' Draft saved ' + esc(st.savedAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        else html = ico('cloud') + ' The draft saves by itself';
        el.innerHTML = html;
    }
    function beacon() {
        try {
            const f = new FormData();
            const meta = document.querySelector('meta[name="csrf-token"]');
            f.append('_token', meta ? meta.getAttribute('content') : '');
            f.append('id', String(C.id));
            f.append('edit', JSON.stringify(payload()));
            navigator.sendBeacon(C.routes.save, f);
        } catch (e) { /* the next visit shows the last saved draft */ }
    }

    // ---------------- player: it plays the original, piece by piece in the copy's order ----------------

    function now() {
        return video.currentTime || 0;
    }
    /**
     * Index (in st.seq) of the piece on show: the one the player was sent to
     * while it is still in it (or just past its end while playing as edited:
     * the jump to the next piece is due), else the one that keeps this moment.
     */
    function curIndex(t) {
        const seq = st.seq;
        const i = st.curId ? seq.findIndex((g) => g.id === st.curId) : -1;
        if (i >= 0) {
            const g = seq[i];
            if (t >= g.s - 0.05 && t < g.e) return i;
            if (st.asEdited && !video.paused && t >= g.e && t < g.e + 0.75) return i;
        }
        const j = X.pieceAt(t, seq);
        st.curId = j >= 0 ? seq[j].id : null;
        return j;
    }
    /** The player's place on the copy (for a removed moment: where it would be). */
    function outNow() {
        return st.outT !== null ? st.outT : st.outShow;
    }
    /** To a time on the copy. */
    function seekOut(o) {
        if (!st.d || !st.d.video || !st.seq.length) return;
        o = clamp(Number(o) || 0, 0, st.outDur);
        const r = X.toSrc(o, st.seq);
        const g = st.seq[r.i];
        st.curId = g ? g.id : null;
        let t = r.t;
        if (g && t >= g.e - 0.005) t = Math.max(g.s, g.e - 0.02); // the copy's very end: the last piece's last frame
        video.currentTime = clamp(t, 0, Math.max(0, st.dur - 0.01));
        tick(true);
    }
    /** To a moment of the original (a transcript line, a muted part, a removed part). */
    function seekSrc(t) {
        if (!st.d || !st.d.video) return;
        t = clamp(Number(t) || 0, 0, Math.max(0, st.dur - 0.01));
        const i = X.pieceAt(t, st.seq);
        st.curId = i >= 0 ? st.seq[i].id : null;
        video.currentTime = t;
        tick(true);
    }
    function step(d) {
        seekOut(outNow() + d);
    }
    function togglePlay() {
        if (!st.d || !st.d.video) return;
        if (video.paused) {
            if (st.asEdited && st.outT !== null && st.outT >= st.outDur - 0.1) seekOut(0); // at the end: again from the start
            const p = video.play();
            if (p && p.catch) p.catch(() => null);
        } else {
            video.pause();
        }
    }
    /** Every frame while playing (and after a seek): on to the next piece at each piece's end, mutes, the boxes, the playhead. */
    function tick() {
        cancelAnimationFrame(st.raf);
        let t = now();
        const playing = !video.paused && !video.ended;
        const seq = st.seq;
        let i = curIndex(t);
        if (st.asEdited && playing && seq.length) {
            if (i < 0) {
                // a removed moment: on to the next kept moment of the original (after the last: the copy's start)
                let next = null;
                for (const g of seq) if (g.s >= t && (!next || g.s < next.s)) next = g;
                const g = next || seq[0];
                st.curId = g.id;
                i = g.i;
                video.currentTime = g.s + 0.001;
                t = video.currentTime;
            } else if (t >= seq[i].e - 0.02) {
                const g = seq[i], nx = seq[i + 1];
                if (!nx) {
                    video.pause();
                    video.currentTime = Math.max(g.s, g.e - 0.04);
                } else {
                    st.curId = nx.id;
                    i = nx.i;
                    // a next piece that runs on in the original (a split that was not moved) just keeps playing
                    if (Math.abs(nx.s - g.e) > 0.01 || t >= nx.e || t < nx.s - 0.05) video.currentTime = nx.s + 0.001;
                }
                t = video.currentTime;
            }
        }
        if (i >= 0 && seq[i]) {
            const g = seq[i];
            st.outT = g.o + clamp(t - g.s, 0, g.e - g.s);
            st.outShow = st.outT;
        } else {
            st.outT = null;
            st.outShow = X.snapOut(t, seq);
        }
        video.muted = st.userMuted || (st.asEdited && X.find(t, st.edit.mutes) >= 0);
        syncBoxes(t);
        drawTimeline();
        follow();
        renderClock(t, i);
        if (playing) st.raf = requestAnimationFrame(() => tick());
    }
    function renderClock(t, i) {
        const el = $id('reClock');
        if (el) el.textContent = (st.outT !== null ? X.fmt(st.outT) : '–') + ' / ' + X.fmt(st.outDur);
        const out = $id('reClockOut');
        if (out) out.textContent = (i >= 0 ? 'piece ' + (i + 1) + ' of ' + st.seq.length : 'not in the copy') + ' · original ' + X.fmt(t);
        const badge = els.badge;
        if (badge) {
            const removed = i < 0, inMute = X.find(t, st.edit.mutes) >= 0;
            badge.className = 're-badge' + (removed ? ' is-cut' : inMute ? ' is-mute' : ' d-none');
            badge.innerHTML = removed ? ico('scissors') + ' Removed: not in the copy' : inMute ? ico('volume-x') + ' Muted in the copy' : '';
        }
        const play = $id('rePlay');
        if (play) {
            const want = video.paused ? 'play' : 'pause';
            if (play.dataset.icon !== want) {
                play.dataset.icon = want;
                play.innerHTML = ico(want);
                play.setAttribute('aria-label', video.paused ? 'Play' : 'Pause');
            }
        }
    }

    // ---------------- blur boxes over the picture ----------------

    /** Where the picture sits inside the stage (the video is letterboxed). */
    function pictureRect() {
        const W = els.stage.clientWidth, H = els.stage.clientHeight;
        const vw = video.videoWidth || (st.d && st.d.recording.width) || 16;
        const vh = video.videoHeight || (st.d && st.d.recording.height) || 9;
        const s = Math.min(W / vw, H / vh);
        const w = vw * s, h = vh * s;
        return { x: (W - w) / 2, y: (H - h) / 2, w, h, vh };
    }
    function placeBoxLayer() {
        const r = pictureRect();
        Object.assign(els.boxes.style, { left: r.x + 'px', top: r.y + 'px', width: r.w + 'px', height: r.h + 'px' });
        return r;
    }
    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
    function boxStyle(el, b, r) {
        el.style.left = (b.x * 100) + '%';
        el.style.top = (b.y * 100) + '%';
        el.style.width = (b.w * 100) + '%';
        el.style.height = (b.h * 100) + '%';
        const scale = r.h / (r.vh || 1080);
        const px = b.style === 'pixelate' ? Math.max(2, X.pixelPx(b.strength, r.vh) * scale * 0.45) : Math.max(1, X.blurPx(b.strength, r.vh) * scale);
        el.style.setProperty('--re-blur', px.toFixed(1) + 'px');
        el.style.setProperty('--re-cell', Math.max(3, X.pixelPx(b.strength, r.vh) * scale).toFixed(1) + 'px');
    }
    function syncBoxes(t) {
        if (st.boxDrag) return; // the box being moved is drawn by the drag
        const r = placeBoxLayer();
        const on = st.edit.blurs.filter((b) => (t >= b.s && t < b.e) || b.id === st.selBlur);
        const keep = new Set(on.map((b) => b.id));
        els.boxes.querySelectorAll('.re-box').forEach((el) => {
            if (!keep.has(el.dataset.id)) el.remove();
        });
        for (const b of on) {
            let el = els.boxes.querySelector('.re-box[data-id="' + b.id + '"]');
            if (!el) {
                el = document.createElement('div');
                el.className = 're-box';
                el.dataset.id = b.id;
                el.innerHTML = '<span class="re-box-label"></span>' + HANDLES.map((h) => '<i class="re-h re-h-' + h + '" data-h="' + h + '"></i>').join('');
                els.boxes.appendChild(el);
            }
            const live = t >= b.s && t < b.e;
            el.classList.toggle('is-sel', b.id === st.selBlur);
            el.classList.toggle('is-pix', b.style === 'pixelate');
            el.classList.toggle('is-off', !live);
            el.querySelector('.re-box-label').textContent = (b.label || (b.style === 'pixelate' ? 'Pixelate' : 'Blur')) + (live ? '' : ' (not on now)');
            boxStyle(el, b, r);
        }
    }

    function startBlur() {
        if (!st.d || !st.d.video || st.rendering || !st.ready) return;
        st.drawing = true;
        els.boxes.classList.add('is-drawing');
        els.hint.innerHTML = ico('square-dashed') + ' Drag a box over what to blur' + (st.sel ? ' (it stays on for the chosen part)' : ' (on for 10 s from here)') + '. Esc to stop.';
        els.hint.classList.remove('d-none');
        video.pause();
    }
    function stopBlur() {
        st.drawing = false;
        els.boxes.classList.remove('is-drawing');
        els.hint.classList.add('d-none');
        const tmp = els.boxes.querySelector('.re-box-new');
        if (tmp) tmp.remove();
    }
    function selectBlur(id, goThere) {
        st.selBlur = id;
        if (id) st.selPiece = null;
        const b = st.edit.blurs.find((x) => x.id === id);
        if (b && goThere) {
            const t = now();
            if (t < b.s || t >= b.e) {
                // the first moment of it the copy shows, else its start
                let at = null;
                for (const g of st.seq) {
                    const a = Math.max(b.s, g.s), c = Math.min(b.e, g.e);
                    if (c > a) {
                        at = a + Math.min(0.05, (c - a) / 2);
                        break;
                    }
                }
                seekSrc(at !== null ? at : b.s + Math.min(0.05, (b.e - b.s) / 2));
            }
        }
        st.tlDirty = true;
        renderBlurList();
        renderPieces();
        tick(true);
    }

    /** The chosen part of the copy as parts of the original ([{s, e}], more than one when it spans pieces from different places). */
    function selRanges() {
        if (!st.sel) return [];
        const out = [];
        for (const g of st.seq) {
            const a = Math.max(st.sel.a, g.o), b = Math.min(st.sel.b, g.o + g.e - g.s);
            if (b - a > 0.005) out.push({ s: r3(g.s + a - g.o), e: r3(g.s + b - g.o) });
        }
        return X.merge(out);
    }

    // drawing a new box, moving and resizing boxes
    els.boxes.addEventListener('pointerdown', (e) => {
        if (st.rendering) return;
        const area = els.boxes.getBoundingClientRect();
        const fx = (e.clientX - area.left) / area.width, fy = (e.clientY - area.top) / area.height;
        if (st.drawing) {
            e.preventDefault();
            els.boxes.setPointerCapture(e.pointerId);
            const tmp = document.createElement('div');
            tmp.className = 're-box re-box-new';
            els.boxes.appendChild(tmp);
            st.boxDrag = { mode: 'new', x0: clamp(fx, 0, 1), y0: clamp(fy, 0, 1), el: tmp, area };
            return;
        }
        const boxEl = e.target.closest('.re-box');
        if (!boxEl || !boxEl.dataset.id) return;
        const b = st.edit.blurs.find((x) => x.id === boxEl.dataset.id);
        if (!b) return;
        e.preventDefault();
        e.stopPropagation();
        if (st.selBlur !== b.id) selectBlur(b.id, false);
        pushUndo();
        boxEl.setPointerCapture(e.pointerId);
        st.boxDrag = { mode: e.target.dataset.h || 'move', id: b.id, fx, fy, start: { x: b.x, y: b.y, w: b.w, h: b.h }, el: els.boxes.querySelector('.re-box[data-id="' + b.id + '"]'), area, before: st.undo[st.undo.length - 1] };
    });
    window.addEventListener('pointermove', (e) => {
        const d = st.boxDrag;
        if (!d) return;
        const fx = (e.clientX - d.area.left) / d.area.width, fy = (e.clientY - d.area.top) / d.area.height;
        if (d.mode === 'new') {
            const x = Math.min(d.x0, clamp(fx, 0, 1)), y = Math.min(d.y0, clamp(fy, 0, 1));
            const w = Math.abs(clamp(fx, 0, 1) - d.x0), h = Math.abs(clamp(fy, 0, 1) - d.y0);
            Object.assign(d.el.style, { left: x * 100 + '%', top: y * 100 + '%', width: w * 100 + '%', height: h * 100 + '%' });
            d.rect = { x, y, w, h };
            return;
        }
        const b = st.edit.blurs.find((x) => x.id === d.id);
        if (!b) return;
        const dx = fx - d.fx, dy = fy - d.fy, s = d.start, M = X.MIN_BOX;
        let { x, y, w, h } = s;
        if (d.mode === 'move') {
            x = clamp(s.x + dx, 0, 1 - s.w);
            y = clamp(s.y + dy, 0, 1 - s.h);
        } else {
            if (d.mode.includes('w')) {
                x = clamp(s.x + dx, 0, s.x + s.w - M);
                w = s.x + s.w - x;
            }
            if (d.mode.includes('e')) w = clamp(s.w + dx, M, 1 - s.x);
            if (d.mode.includes('n')) {
                y = clamp(s.y + dy, 0, s.y + s.h - M);
                h = s.y + s.h - y;
            }
            if (d.mode.includes('s')) h = clamp(s.h + dy, M, 1 - s.y);
        }
        Object.assign(b, { x: r4(x), y: r4(y), w: r4(w), h: r4(h) });
        if (d.el) boxStyle(d.el, b, pictureRect());
    });
    window.addEventListener('pointerup', () => {
        const d = st.boxDrag;
        if (!d) return;
        st.boxDrag = null;
        if (d.mode === 'new') {
            d.el.remove();
            const r = d.rect;
            if (!r || r.w < X.MIN_BOX || r.h < X.MIN_BOX) {
                toast('info', 'Drag a bigger box over what to blur.');
                return;
            }
            const t = now();
            let ranges = selRanges();
            if (!ranges.length) ranges = [{ s: t, e: Math.min(st.maxT || st.dur, t + 10) }];
            ranges = ranges.map((x) => (x.e - x.s < 0.1 ? { s: Math.max(0, x.e - 10), e: x.e } : x));
            const ids = ranges.map(() => X.uid());
            const ok = change((ed) => ranges.forEach((x, k) => ed.blurs.push({ id: ids[k], s: x.s, e: x.e, x: r.x, y: r.y, w: r.w, h: r.h, style: 'blur', strength: 0.7 })));
            stopBlur();
            if (ok) {
                selectBlur(ids[0], true);
                toast('success', ranges.length === 1
                    ? 'Blur added from ' + X.fmt(ranges[0].s) + ' to ' + X.fmt(ranges[0].e) + ' of the original. Drag it, pull its corners, or change its times on the right.'
                    : 'Blur added over the ' + ranges.length + ' pieces of the chosen part. Drag it, pull its corners, or change its times on the right.');
            }
            return;
        }
        // a moved/resized box: one undo step, or none when it did not move
        if (snap() === st.undo[st.undo.length - 1]) st.undo.pop();
        else changed();
    });
    video.addEventListener('click', () => {
        if (!st.drawing) togglePlay();
    });

    // ---------------- the timeline: the copy, piece after piece ----------------

    const TL = { ruler: 22, thumbs: 56, wave: 46, gap: 4, row: 16 };
    /** The blurs on the copy: a bar for each piece a blur is seen in, on rows that do not overlap. */
    function blurBars() {
        if (st.cache) return st.cache;
        const bars = [];
        for (const b of st.edit.blurs) {
            for (const g of st.seq) {
                const a = Math.max(b.s, g.s), c = Math.min(b.e, g.e);
                if (c - a > 1e-3) bars.push({ id: b.id, b, g, oa: g.o + a - g.s, ob: g.o + c - g.s });
            }
        }
        // a blur keeps its row from piece to piece when it can, so the bars do not swap rows at a join
        const order = new Map(st.edit.blurs.map((b, i) => [b.id, i]));
        bars.sort((p, q) => p.oa - q.oa || order.get(p.id) - order.get(q.id));
        const rows = [], last = new Map();
        for (const bar of bars) {
            const free = (r) => rows[r] === undefined || rows[r] <= bar.oa + 1e-3;
            let r = last.has(bar.id) && free(last.get(bar.id)) ? last.get(bar.id) : 0;
            while (!free(r)) r++;
            rows[r] = bar.ob;
            last.set(bar.id, r);
            bar.row = Math.min(7, r);
        }
        st.cache = { bars, count: Math.max(1, rows.length) };
        return st.cache;
    }
    function tlLayout() {
        const bb = blurBars();
        const thumbsY = TL.ruler + 2, waveY = thumbsY + TL.thumbs + TL.gap, blurY = waveY + TL.wave + TL.gap;
        const blurH = Math.min(8, bb.count) * TL.row + 6;
        return { thumbsY, waveY, blurY, blurH, h: blurY + blurH + 2, bars: bb.bars, trackH: waveY + TL.wave - thumbsY };
    }
    const MAX_PPS = 240;
    const tlLen = () => Math.max(0.001, st.outDur || st.dur || 1);
    function fitPps() {
        return Math.max(0.0005, (els.tl.clientWidth || 800) / tlLen());
    }
    function setZoom(pps, anchorX) {
        const w = els.tl.clientWidth || 800, len = tlLen();
        const fit = fitPps();
        const maxPps = Math.max(fit, Math.min(MAX_PPS, 8e6 / len));
        pps = clamp(pps, fit, maxPps);
        const ax = anchorX === undefined ? w / 2 : anchorX;
        const tAnchor = st.view.start + ax / st.view.pps;
        st.view.pps = pps;
        st.view.fit = Math.abs(pps - fit) < 1e-9;
        els.inner.style.width = Math.max(w, Math.round(len * pps)) + 'px';
        st.view.start = clamp(tAnchor - ax / pps, 0, Math.max(0, len - w / pps));
        els.tl.scrollLeft = st.view.start * pps;
        st.tlDirty = true;
        drawTimeline();
    }
    /** After the copy's length changed: the whole copy stays in view when it was, else the zoom stays. */
    function fitTimeline() {
        if (!st.dur) return;
        if (st.view.fit) setZoom(fitPps(), 0);
        else setZoom(st.view.pps);
    }
    function follow() {
        if (video.paused || st.tlDrag) return;
        const w = els.tl.clientWidth, o = outNow(), x = (o - st.view.start) * st.view.pps;
        if (x > w - 30 || x < 0) {
            els.tl.scrollLeft = Math.max(0, (o - (w * 0.15) / st.view.pps) * st.view.pps);
        }
    }

    let patterns = null;
    function themeColors() {
        const cs = getComputedStyle(els.root);
        const v = (n, d) => (cs.getPropertyValue(n) || '').trim() || d;
        return {
            lane: v('--re-lane', '#f1f3f9'), tick: v('--re-tick', '#a3a9bd'), text: v('--re-text', '#495057'),
            wave: v('--re-wave', '#556ee6'), cut: v('--re-cut', '#f46a6a'), mute: v('--re-mute', '#f1b44c'),
            blur: v('--re-blurbar', '#8b5cf6'), pix: v('--re-pixbar', '#0ea5a4'), sel: v('--re-sel', '#556ee6'), play: v('--re-play', '#e83e8c'),
            edge: v('--re-piece-edge', 'rgba(20, 22, 41, .38)'), bg: v('--re-bg', '#ffffff'),
        };
    }
    function makePatterns(g, col) {
        const mk = (color, a, gap) => {
            const c = document.createElement('canvas');
            c.width = c.height = gap;
            const x = c.getContext('2d');
            x.strokeStyle = color;
            x.globalAlpha = a;
            x.lineWidth = 2;
            x.beginPath();
            x.moveTo(-2, gap + 2);
            x.lineTo(gap + 2, -2);
            x.moveTo(-2, 2);
            x.lineTo(2, -2);
            x.moveTo(gap - 2, gap + 2);
            x.lineTo(gap + 2, gap - 2);
            x.stroke();
            return g.createPattern(c, 'repeat');
        };
        return { cut: mk(col.cut, 0.85, 8), mute: mk(col.mute, 0.95, 10), key: col.cut + col.mute };
    }
    const STEPS = [0.1, 0.2, 0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200];
    const tickLabel = (t, step) => {
        if (step < 1) return Studio.time(t, true);
        return Studio.time(t);
    };
    function pill(g, text, x, y, bg, fg) {
        const w = Math.ceil(g.measureText(text).width) + 10;
        g.fillStyle = bg;
        g.beginPath();
        if (g.roundRect) g.roundRect(x, y, w, 16, 4);
        else g.rect(x, y, w, 16);
        g.fill();
        g.fillStyle = fg;
        g.fillText(text, x + 5, y + 8.5);
        return w;
    }
    function roundBox(g, x, y, w, h, r) {
        g.beginPath();
        if (g.roundRect) g.roundRect(x, y, w, h, r);
        else g.rect(x, y, w, h);
    }

    function drawTimeline() {
        const cv = els.canvas, box = els.tl;
        if (!cv || !st.dur) return;
        const w = box.clientWidth || 800, L = tlLayout(), dpr = window.devicePixelRatio || 1;
        if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(L.h * dpr)) {
            cv.width = Math.round(w * dpr);
            cv.height = Math.round(L.h * dpr);
            cv.style.width = w + 'px';
            cv.style.height = L.h + 'px';
            els.inner.style.height = L.h + 'px';
        }
        const g = cv.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        const col = themeColors();
        if (!patterns || patterns.key !== col.cut + col.mute) patterns = makePatterns(g, col);
        const pps = st.view.pps, t0 = st.view.start, t1 = t0 + w / pps;
        const xOf = (o) => (o - t0) * pps;
        g.clearRect(0, 0, w, L.h);

        // the ruler: times on the copy
        let step = STEPS[STEPS.length - 1];
        for (const s of STEPS) if (s * pps >= 76) { step = s; break; }
        g.font = '11px system-ui, -apple-system, "Segoe UI", sans-serif';
        g.textBaseline = 'middle';
        g.fillStyle = col.text;
        g.strokeStyle = col.tick;
        g.lineWidth = 1;
        g.beginPath();
        for (let t = Math.floor(t0 / step) * step; t <= t1 + step; t += step) {
            const x = Math.round(xOf(t)) + 0.5;
            g.moveTo(x, TL.ruler - 7);
            g.lineTo(x, TL.ruler);
            if (x > -40 && x < w + 40) g.fillText(tickLabel(t, step), x + 3, 8);
            for (let k = 1; k < 5; k++) {
                const xs = Math.round(xOf(t + (step * k) / 5)) + 0.5;
                g.moveTo(xs, TL.ruler - 3);
                g.lineTo(xs, TL.ruler);
            }
        }
        g.stroke();

        const endX = xOf(st.outDur);
        g.fillStyle = col.lane;
        g.fillRect(0, L.blurY, Math.max(0, Math.min(w, endX)), L.blurH);

        // the pieces: each shows the pictures and the sound of the part of the original it keeps
        const drag = st.tlDrag && st.tlDrag.mode === 'move' ? st.tlDrag : null;
        const tw = Math.round(TL.thumbs * 16 / 9);
        const mid = L.waveY + TL.wave / 2;
        const off = -((t0 * pps) % 10);
        const shown = st.seq.filter((p) => xOf(p.o + p.e - p.s) >= 0 && xOf(p.o) <= w);
        for (const p of shown) {
            const x = xOf(p.o), x2 = xOf(p.o + p.e - p.s);
            const cx = Math.max(0, x), cx2 = Math.min(w, x2);
            g.save();
            g.beginPath();
            g.rect(x, L.thumbsY, x2 - x, L.trackH);
            g.clip();
            g.fillStyle = col.lane;
            g.fillRect(cx, L.thumbsY, cx2 - cx, L.trackH);
            if (st.thumbs.length) {
                for (let k = Math.max(0, Math.floor((cx - x) / tw)); x + k * tw < cx2; k++) {
                    const at = p.s + (k * tw + tw / 2) / pps;
                    let best = null, bd = Infinity;
                    for (const th of st.thumbs) {
                        const dd = Math.abs(th.t - at);
                        if (dd < bd) {
                            bd = dd;
                            best = th;
                        }
                    }
                    if (best) g.drawImage(best.c, x + k * tw, L.thumbsY, tw, TL.thumbs);
                }
            }
            if (st.wave) {
                const { bucket, peaks } = st.wave;
                const norm = st.wave.norm || 1;
                g.fillStyle = col.wave;
                for (let px = Math.floor(cx); px < cx2; px++) {
                    const ta = p.s + (px - x) / pps, tb = ta + 1 / pps;
                    const i0 = Math.max(0, Math.floor(ta / bucket)), i1 = Math.min(peaks.length - 1, Math.max(i0, Math.floor(tb / bucket)));
                    let m = 0;
                    for (let i = i0; i <= i1; i++) if (peaks[i] > m) m = peaks[i];
                    const hh = Math.max(0.5, Math.min(1, m / norm) * (TL.wave / 2 - 2));
                    g.fillRect(px, mid - hh, 1, hh * 2);
                }
            }
            // its muted parts
            for (const m of st.edit.mutes) {
                const a = Math.max(m.s, p.s), b = Math.min(m.e, p.e);
                if (b <= a) continue;
                const mx = xOf(p.o + a - p.s), mx2 = xOf(p.o + b - p.s);
                g.fillStyle = col.mute;
                g.globalAlpha = 0.18;
                g.fillRect(mx, L.waveY, mx2 - mx, TL.wave);
                g.globalAlpha = 1;
                if (patterns.mute.setTransform) patterns.mute.setTransform(new DOMMatrix().translate(off, 0));
                g.fillStyle = patterns.mute;
                g.fillRect(mx, L.waveY, mx2 - mx, TL.wave);
                g.fillStyle = col.mute;
                g.fillRect(mx, L.waveY, mx2 - mx, 3);
            }
            if (drag && drag.id === p.id) {
                g.fillStyle = col.bg;
                g.globalAlpha = 0.62;
                g.fillRect(cx, L.thumbsY, cx2 - cx, L.trackH);
                g.globalAlpha = 1;
            }
            g.restore();
        }
        // a gap between pieces, then each piece's frame and number
        g.fillStyle = col.bg;
        for (const p of shown) if (p.i > 0) g.fillRect(Math.round(xOf(p.o)) - 1, L.thumbsY - 1, 2, L.trackH + 2);
        g.font = '600 11px system-ui, sans-serif';
        for (const p of shown) {
            const x = xOf(p.o), x2 = xOf(p.o + p.e - p.s), sel = p.id === st.selPiece;
            g.lineWidth = sel ? 3 : 1.5;
            g.strokeStyle = sel ? col.sel : col.edge;
            roundBox(g, x + 1.5, L.thumbsY + 1.5, Math.max(1, x2 - x - 3), L.trackH - 3, 6);
            g.stroke();
            if (x2 - x > 24) {
                const label = String(p.i + 1) + (x2 - x > 120 ? ' · ' + Studio.time(p.s) : '');
                g.save();
                g.beginPath();
                g.rect(x, L.thumbsY, x2 - x, L.trackH);
                g.clip();
                pill(g, label, Math.max(x, 0) + 5, L.thumbsY + 5, sel ? col.sel : 'rgba(20, 22, 41, .78)', '#fff');
                g.restore();
            }
        }
        g.font = '11px system-ui, sans-serif';
        if (!st.thumbs.length && st.thumbNote) pill(g, st.thumbNote, 8, L.thumbsY + TL.thumbs - 22, 'rgba(255, 255, 255, .85)', '#3d4459');
        if (!st.wave && st.waveNote) pill(g, st.waveNote, 8, mid - 8, 'rgba(255, 255, 255, .85)', '#3d4459');

        // blurs: a bar for each piece they are seen in
        for (const bar of L.bars) {
            if (bar.ob < t0 || bar.oa > t1) continue;
            const b = bar.b;
            const y = L.blurY + 3 + bar.row * TL.row;
            const x = xOf(bar.oa), x2 = xOf(bar.ob);
            g.fillStyle = b.style === 'pixelate' ? col.pix : col.blur;
            g.globalAlpha = b.id === st.selBlur ? 1 : 0.78;
            roundBox(g, x, y, Math.max(3, x2 - x), TL.row - 3, 4);
            g.fill();
            g.globalAlpha = 1;
            if (b.id === st.selBlur) {
                g.strokeStyle = col.text;
                g.lineWidth = 2;
                g.stroke();
            }
            if (x2 - x > 50) {
                g.fillStyle = '#fff';
                g.save();
                g.beginPath();
                g.rect(Math.max(0, x), y, x2 - Math.max(0, x), TL.row);
                g.clip();
                g.fillText(b.label || (b.style === 'pixelate' ? 'Pixelate' : 'Blur'), Math.max(0, x) + 5, y + (TL.row - 3) / 2);
                g.restore();
            }
        }
        if (!st.edit.blurs.length) {
            g.fillStyle = col.text;
            g.fillText('Blurs show here (press B)', 8, L.blurY + L.blurH / 2);
        }

        // the chosen part, the mark-in
        if (st.sel) {
            const x = xOf(st.sel.a), x2 = xOf(st.sel.b);
            g.fillStyle = col.sel;
            g.globalAlpha = 0.2;
            g.fillRect(x, L.thumbsY, x2 - x, L.h - L.thumbsY);
            g.fillRect(x, 0, x2 - x, TL.ruler);
            g.globalAlpha = 1;
            g.fillRect(x - 1, 0, 2, L.h);
            g.fillRect(x2 - 1, 0, 2, L.h);
        }
        if (st.markIn !== null && !st.sel) {
            const x = xOf(st.markIn);
            g.fillStyle = col.sel;
            g.fillRect(x - 1, 0, 2, L.h);
            g.beginPath();
            g.moveTo(x, 0);
            g.lineTo(x + 8, 0);
            g.lineTo(x, 8);
            g.fill();
        }

        // moving a piece: where it would land
        if (drag && drag.to !== null && drag.to !== undefined) {
            const x = Math.round(xOf(drag.at));
            g.fillStyle = col.sel;
            g.fillRect(x - 2, L.thumbsY - 4, 4, L.trackH + 8);
            g.font = '600 11px system-ui, sans-serif';
            const text = 'Put piece ' + (drag.i + 1) + ' here';
            pill(g, text, clamp(drag.px + 14, 2, w - 130), L.thumbsY + L.trackH - 22, col.sel, '#fff');
        }

        // the playhead (faint when the player shows a moment the copy leaves out)
        const px = xOf(outNow());
        g.fillStyle = col.play;
        g.globalAlpha = st.outT === null ? 0.4 : 1;
        g.fillRect(Math.round(px) - 1, 0, 2, L.h);
        g.beginPath();
        g.moveTo(px - 6, 0);
        g.lineTo(px + 6, 0);
        g.lineTo(px, 8);
        g.fill();
        g.globalAlpha = 1;
        st.tlDirty = false;
    }

    function hitTest(x, y) {
        const L = tlLayout(), pps = st.view.pps;
        const raw = st.view.start + x / pps;
        const o = clamp(raw, 0, st.outDur);
        const tol = (st.touch ? 14 : 6) / pps;
        if (y < L.thumbsY) return { zone: 'ruler', o, head: Math.abs(x - (outNow() - st.view.start) * pps) <= (st.touch ? 18 : 8) };
        if (raw > st.outDur + tol) return { zone: 'lane', o };
        if (y >= L.blurY) {
            for (let i = L.bars.length - 1; i >= 0; i--) {
                const bar = L.bars[i];
                const ry = L.blurY + 3 + bar.row * TL.row;
                if (y >= ry && y <= ry + TL.row - 2 && o >= bar.oa - tol && o <= bar.ob + tol) {
                    const edge = Math.abs(o - bar.oa) <= tol ? 's' : Math.abs(o - bar.ob) <= tol ? 'e' : 'body';
                    return { zone: 'blur', id: bar.id, bar, edge, o };
                }
            }
            return { zone: 'lane', o };
        }
        for (const g of st.seq) {
            const end = g.o + g.e - g.s, et = Math.min(tol, (g.e - g.s) * 0.25);
            if (o <= end && end - o <= et) return { zone: 'piece', id: g.id, i: g.i, edge: 'e', o };
            if (o >= g.o && o - g.o <= et) return { zone: 'piece', id: g.id, i: g.i, edge: 's', o };
        }
        const r = X.toSrc(o, st.seq);
        if (r.i >= 0) return { zone: 'piece', id: st.seq[r.i].id, i: r.i, edge: 'body', o };
        return { zone: 'lane', o };
    }
    function canvasXY(e) {
        const r = els.canvas.getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    }
    /** How far a piece's edge may go: up to the next piece of the original on that side, never shorter than X.PIECE_MIN. */
    function trimBounds(pc, edge) {
        const others = st.edit.pieces.filter((q) => q.id !== pc.id);
        if (edge === 's') return { lo: others.reduce((m, q) => (q.e <= pc.s + 1e-6 ? Math.max(m, q.e) : m), 0), hi: pc.e - X.PIECE_MIN };
        return { lo: pc.s + X.PIECE_MIN, hi: others.reduce((m, q) => (q.s >= pc.e - 1e-6 ? Math.min(m, q.s) : m), st.maxT || st.dur) };
    }
    els.canvas.addEventListener('pointerdown', (e) => {
        if (!st.dur || st.rendering || !st.ready || e.button > 0) return;
        const wasTouch = st.touch;
        st.touch = e.pointerType === 'touch';
        if (wasTouch !== st.touch) renderSelection();
        const p = canvasXY(e);
        const h = hitTest(p.x, p.y);
        els.canvas.setPointerCapture(e.pointerId);
        if (st.touch && ((h.zone === 'piece' && h.edge === 'body' && h.id !== st.selPiece) || h.zone === 'lane')) {
            // a finger on a piece that is not chosen (or on the empty lane): a drag scrolls, a tap chooses
            st.tlDrag = { mode: 'pan', cx0: e.clientX, scroll0: els.tl.scrollLeft, moved: false, h };
        } else if (h.zone === 'ruler') {
            st.tlDrag = h.head ? { mode: 'scrub' } : { mode: 'range', a: h.o, x0: p.x, moved: false };
            if (h.head) seekOut(h.o);
        } else if (h.zone === 'piece' && h.edge !== 'body' && !e.shiftKey) {
            const pc = st.edit.pieces.find((q) => q.id === h.id);
            if (!pc) return;
            selectPiece(h.id);
            pushUndo();
            const b = trimBounds(pc, h.edge);
            st.tlDrag = { mode: 'trim', id: h.id, edge: h.edge, x0: p.x, s0: pc.s, e0: pc.e, lo: b.lo, hi: b.hi };
        } else if (h.zone === 'piece' && !e.shiftKey) {
            st.tlDrag = { mode: 'piece', id: h.id, i: h.i, x0: p.x, o: h.o, moved: false, to: null };
        } else if (h.zone === 'blur') {
            selectBlur(h.id, false);
            const b = st.edit.blurs.find((x) => x.id === h.id);
            pushUndo();
            st.tlDrag = { mode: 'blur', id: h.id, edge: h.edge, o0: h.o, s0: b.s, e0: b.e, g: h.bar.g };
        } else {
            st.tlDrag = { mode: 'range', a: h.o, x0: p.x, moved: false };
        }
    });
    els.canvas.addEventListener('pointermove', (e) => {
        const p = canvasXY(e);
        const d = st.tlDrag;
        if (!d) {
            const h = hitTest(p.x, p.y);
            els.canvas.style.cursor = h.zone === 'ruler' ? (h.head ? 'ew-resize' : 'text')
                : (h.edge === 's' || h.edge === 'e') ? 'ew-resize' : (h.zone === 'piece' || h.zone === 'blur') ? 'grab' : 'crosshair';
            return;
        }
        if (d.mode === 'pan') {
            const dx = e.clientX - d.cx0;
            if (Math.abs(dx) > 6) d.moved = true;
            if (d.moved) els.tl.scrollLeft = d.scroll0 - dx;
            return;
        }
        const o = clamp(st.view.start + p.x / st.view.pps, 0, st.outDur);
        if (d.mode === 'scrub') {
            seekOut(o);
        } else if (d.mode === 'trim') {
            const pc = st.edit.pieces.find((q) => q.id === d.id);
            if (!pc) return;
            const delta = (p.x - d.x0) / st.view.pps;
            if (d.edge === 's') pc.s = r3(clamp(d.s0 + delta, d.lo, d.hi));
            else pc.e = r3(clamp(d.e0 + delta, d.lo, d.hi));
            refresh();
            if (video.paused) {
                // the frame at the edge being moved
                st.curId = pc.id;
                video.currentTime = clamp(d.edge === 's' ? pc.s : pc.e - 0.04, 0, Math.max(0, st.dur - 0.01));
            }
            st.tlDirty = true;
            tick(true);
            renderStats();
        } else if (d.mode === 'piece' || d.mode === 'move') {
            if (d.mode === 'piece' && Math.abs(p.x - d.x0) > 5) {
                d.mode = 'move';
                selectPiece(d.id);
                els.canvas.style.cursor = 'grabbing';
            }
            if (d.mode !== 'move') return;
            // the nearest gap between pieces
            let best = 0, bd = Infinity;
            for (let k = 0; k <= st.seq.length; k++) {
                const at = k < st.seq.length ? st.seq[k].o : st.outDur;
                const dd = Math.abs(o - at);
                if (dd < bd) {
                    bd = dd;
                    best = k;
                }
            }
            const to = best > d.i ? best - 1 : best;
            d.to = to === d.i ? null : to;
            d.at = best < st.seq.length ? st.seq[best].o : st.outDur;
            d.px = p.x;
            const w = els.tl.clientWidth;
            if (p.x > w - 24) els.tl.scrollLeft += 14;
            else if (p.x < 24) els.tl.scrollLeft -= 14;
            st.tlDirty = true;
            drawTimeline();
        } else if (d.mode === 'blur') {
            const b = st.edit.blurs.find((x) => x.id === d.id);
            if (!b) return;
            const len = d.e0 - d.s0, max = st.maxT || st.dur;
            if (d.edge === 'body') {
                const s = clamp(d.s0 + (o - d.o0), 0, max - len);
                b.s = r3(s);
                b.e = r3(s + len);
            } else {
                // an edge moves inside the piece it is seen in
                const src = clamp(d.g.s + (o - d.g.o), d.g.s, d.g.e);
                if (d.edge === 's') b.s = r3(Math.min(src, b.e - 0.1));
                else b.e = r3(Math.max(src, b.s + 0.1));
            }
            st.cache = null;
            st.tlDirty = true;
            drawTimeline();
        } else if (d.mode === 'range') {
            if (Math.abs(p.x - d.x0) > 3) d.moved = true;
            if (d.moved) {
                st.sel = { a: r3(Math.min(d.a, o)), b: r3(Math.max(d.a, o)) };
                st.markIn = null;
                st.selPiece = null;
                st.tlDirty = true;
                drawTimeline();
                renderSelection();
            }
        }
    });
    function endTlDrag(e) {
        const d = st.tlDrag;
        if (!d) return;
        st.tlDrag = null;
        if (d.mode === 'pan') {
            if (!d.moved) {
                // a tap: choose the piece (or clear the chosen part) and go there
                if (d.h.zone === 'piece') selectPiece(d.h.id);
                else if (st.sel) {
                    st.sel = null;
                    renderSelection();
                }
                seekOut(d.h.o);
            }
        } else if (d.mode === 'trim' || d.mode === 'blur') {
            tidy();
            if (snap() === st.undo[st.undo.length - 1]) st.undo.pop();
            else changed();
        } else if (d.mode === 'piece') {
            selectPiece(d.id);
            seekOut(d.o);
        } else if (d.mode === 'move') {
            if (d.to !== null && d.to !== undefined) {
                const from = st.edit.pieces.findIndex((q) => q.id === d.id);
                if (from >= 0 && change((ed) => { ed.pieces = X.move(ed.pieces, from, d.to); })) {
                    selectPiece(d.id);
                    const g = st.seq.find((q) => q.id === d.id);
                    if (g) seekOut(g.o);
                }
            }
            st.tlDirty = true;
            drawTimeline();
        } else if (d.mode === 'range') {
            if (!d.moved) {
                st.sel = null;
                renderSelection();
                seekOut(d.a);
            } else if (st.sel && st.sel.b - st.sel.a < 0.05) {
                st.sel = null;
                renderSelection();
            }
            st.tlDirty = true;
            drawTimeline();
        }
        if (e && els.canvas.hasPointerCapture && els.canvas.hasPointerCapture(e.pointerId)) els.canvas.releasePointerCapture(e.pointerId);
    }
    els.canvas.addEventListener('pointerup', endTlDrag);
    els.canvas.addEventListener('pointercancel', endTlDrag);
    els.canvas.addEventListener('dblclick', (e) => {
        const p = canvasXY(e);
        const h = hitTest(p.x, p.y);
        const g = h.zone === 'piece' ? st.seq.find((q) => q.id === h.id) : null;
        if (g) {
            // the whole piece as the chosen part (to mute or blur all of it)
            st.sel = { a: r3(g.o), b: r3(g.o + g.e - g.s) };
            st.markIn = null;
            renderSelection();
            st.tlDirty = true;
            drawTimeline();
        }
    });
    els.tl.addEventListener('wheel', (e) => {
        if (!st.dur) return;
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            const p = canvasXY(e);
            setZoom(st.view.pps * (e.deltaY < 0 ? 1.25 : 0.8), p.x);
        } else if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && !e.shiftKey && els.tl.scrollWidth > els.tl.clientWidth + 1) {
            e.preventDefault();
            els.tl.scrollLeft += e.deltaY;
        }
    }, { passive: false });
    els.tl.addEventListener('scroll', () => {
        st.view.start = els.tl.scrollLeft / st.view.pps;
        st.tlDirty = true;
        drawTimeline();
    });
    window.addEventListener('resize', () => {
        if (!st.dur) return;
        fitTimeline();
        tick(true);
    });

    // ---------------- actions ----------------

    function needSel(what) {
        if (st.sel && st.sel.b - st.sel.a >= 0.05) return st.sel;
        toast('info', 'First choose a part: drag along the time ruler above the pictures, or press I at the start and O at the end. Then ' + what + '.');
        return null;
    }
    function selectPiece(id) {
        st.selPiece = id || null;
        if (id) {
            st.selBlur = null;
            st.sel = null;
            st.markIn = null;
        }
        st.tlDirty = true;
        renderPieces();
        renderBlurList();
        renderSelection();
        drawTimeline();
    }
    function splitHere() {
        if (!st.ready || !st.seq.length) return;
        if (st.outT === null) {
            toast('info', 'The player is on a part that is not in the copy. Move it onto a piece first.');
            return;
        }
        const at = st.outT;
        const r = X.split(st.edit.pieces, at);
        if (!r) {
            toast('info', 'Too close to the start or end of a piece to split here.');
            return;
        }
        video.pause();
        if (change((ed) => { ed.pieces = r.pieces; })) {
            selectPiece(null);
            seekOut(at);
            if (!st.splitTold) {
                st.splitTold = true;
                toast('success', 'Split. Click a piece to choose it: Delete removes it, drag it to move it, drag its edges to trim it.');
            }
        }
    }
    function deletePiece(id) {
        const i = st.edit.pieces.findIndex((p) => p.id === id);
        if (i < 0) return;
        if (st.edit.pieces.length < 2) {
            toast('info', 'This is the only piece. Split it first (S), then remove the part you do not want.');
            return;
        }
        const p = st.edit.pieces[i], at = st.seq[i] ? st.seq[i].o : 0;
        if (change((ed) => { ed.pieces = ed.pieces.filter((q) => q.id !== id); })) {
            toast('success', 'Piece removed (' + X.fmt(p.s) + ' – ' + X.fmt(p.e) + ' of the original). Undo with U, or put it back from the list.');
            seekOut(Math.min(at, st.outDur));
        }
    }
    function movePiece(id, dir) {
        const i = st.edit.pieces.findIndex((p) => p.id === id);
        const to = i + dir;
        if (i < 0 || to < 0 || to >= st.edit.pieces.length) return;
        if (change((ed) => { ed.pieces = X.move(ed.pieces, i, to); })) {
            selectPiece(id);
            const g = st.seq.find((q) => q.id === id);
            if (g) seekOut(g.o);
        }
    }
    function putBack(r) {
        const id = X.pid();
        if (change((ed) => { ed.pieces.splice(X.putBackAt(ed.pieces, r), 0, { id, s: r.s, e: r.e }); })) {
            selectPiece(id);
            const g = st.seq.find((q) => q.id === id);
            if (g) seekOut(g.o);
            toast('success', 'Put back: ' + X.fmt(r.s) + ' – ' + X.fmt(r.e) + ' of the original.');
        }
    }
    function resetOrder() {
        const inOrder = st.edit.pieces.every((p, i) => i === 0 || p.s >= st.edit.pieces[i - 1].s);
        if (inOrder) {
            toast('info', 'The pieces are in the recording\'s order already.');
            return;
        }
        if (change((ed) => ed.pieces.sort((a, b) => a.s - b.s))) toast('success', 'The pieces are back in the recording\'s order.');
    }
    function cutSel() {
        if (!st.sel && st.selPiece) {
            deletePiece(st.selPiece);
            return;
        }
        const s = needSel('press X to cut it');
        if (!s) return;
        const a = s.a, b = s.b;
        if (change((ed) => { ed.pieces = X.removeOut(ed.pieces, a, b); })) {
            toast('success', 'Cut ' + X.fmt(a) + ' – ' + X.fmt(b) + ' of the copy (' + r3(b - a) + ' s).');
            seekOut(Math.min(a, st.outDur));
        }
    }
    function muteSel() {
        const s = needSel('press M to mute it');
        if (!s) return;
        const ranges = selRanges();
        if (change((ed) => ed.mutes.push(...ranges))) {
            toast('success', 'Muted ' + X.fmt(s.a) + ' – ' + X.fmt(s.b) + ' of the copy.');
            st.sel = null;
            renderSelection();
            drawTimeline();
        }
    }
    function markIn() {
        const t = r3(outNow());
        st.markIn = t;
        if (st.sel && st.sel.b > t + 0.05) st.sel = { a: t, b: st.sel.b };
        else st.sel = null;
        renderSelection();
        st.tlDirty = true;
        drawTimeline();
    }
    function markOut() {
        const t = r3(outNow());
        const a = st.sel ? st.sel.a : st.markIn;
        if (a === null || a === undefined || t <= a + 0.05) {
            toast('info', 'Press I where the part starts, then O where it ends.');
            return;
        }
        st.sel = { a, b: t };
        st.markIn = null;
        st.selPiece = null;
        renderSelection();
        renderPieces();
        st.tlDirty = true;
        drawTimeline();
    }
    function trimStart() {
        const o = r3(outNow());
        if (o < 0.1) {
            toast('info', 'Move the player to where the copy should start, then press Trim start.');
            return;
        }
        if (change((ed) => { ed.pieces = X.removeOut(ed.pieces, 0, o); })) {
            toast('success', 'The copy now starts here.');
            seekOut(0);
        }
    }
    function trimEnd() {
        const o = r3(outNow());
        if (st.outDur - o < 0.1) {
            toast('info', 'Move the player to where the copy should end, then press Trim end.');
            return;
        }
        if (change((ed) => { ed.pieces = X.removeOut(ed.pieces, o, st.outDur + 1); })) toast('success', 'The copy now ends here.');
    }
    function blurScreens() {
        const list = X.screenBlurs(st.d.layout, st.maxT || st.dur);
        if (!list.length) {
            toast('info', 'No screen share or shared video was recorded in this meeting\'s layout.');
            return;
        }
        const has = (b) => st.edit.blurs.some((o) => Math.abs(o.s - b.s) < 0.05 && Math.abs(o.e - b.e) < 0.05 && Math.abs(o.x - b.x) < 0.005 && Math.abs(o.y - b.y) < 0.005);
        const fresh = list.filter((b) => !has(b));
        if (!fresh.length) {
            toast('info', 'Every screen share is blurred already.');
            return;
        }
        if (change((ed) => ed.blurs.push(...fresh))) {
            toast('success', fresh.length + ' screen share' + (fresh.length === 1 ? '' : 's') + ' blurred (' + fresh.reduce((n, b) => n + b.e - b.s, 0).toFixed(0) + ' s in all).');
        }
    }
    function silentEnds() {
        if (!st.wave) {
            toast('info', st.waveNote && !/Loading/.test(st.waveNote) ? 'There is no sound to read, so silence cannot be found.' : 'The sound is still loading. Try again in a moment.');
            return;
        }
        const r = X.silentEnds(st.wave, st.maxT || st.dur);
        if (!r || (r.start === null && r.end === null)) {
            toast('info', 'No silent start or end longer than a second was found.');
            return;
        }
        const end = st.maxT || st.dur;
        if (change((ed) => {
            if (r.start !== null) ed.pieces = X.removeSrc(ed.pieces, 0, r.start);
            if (r.end !== null) ed.pieces = X.removeSrc(ed.pieces, r.end, end + 1);
        })) {
            toast('success', 'Silence cut' + (r.start !== null ? ' at the start (' + X.fmt(r.start) + ')' : '') + (r.end !== null ? (r.start !== null ? ' and' : '') + ' at the end (from ' + X.fmt(r.end) + ')' : '') + '.');
        }
    }
    function deleteBlur(id) {
        change((ed) => {
            ed.blurs = ed.blurs.filter((b) => b.id !== id);
        });
        if (st.selBlur === id) st.selBlur = null;
        renderAll();
    }

    // ---------------- side panels ----------------

    const empty = (text) => '<div class="re-empty small text-secondary">' + text + '</div>';
    function renderSelection() {
        const el = $id('reSel');
        if (!el) return;
        const piece = st.selPiece ? st.seq.find((g) => g.id === st.selPiece) : null;
        if (st.sel) {
            el.innerHTML = ico('between-horizontal-start') + ' Chosen: <b>' + esc(X.fmt(st.sel.a)) + ' – ' + esc(X.fmt(st.sel.b)) + '</b> of the copy (' + esc((st.sel.b - st.sel.a).toFixed(1)) + ' s)'
                + ' <button type="button" class="re-link" id="reSelClear">clear</button>';
        } else if (st.markIn !== null) {
            el.innerHTML = ico('log-in') + ' From <b>' + esc(X.fmt(st.markIn)) + '</b>: press O at the end';
        } else if (piece) {
            el.innerHTML = ico('film') + ' Piece <b>' + (piece.i + 1) + '</b> chosen (' + esc(X.fmt(piece.s)) + ' – ' + esc(X.fmt(piece.e)) + ' of the original): <kbd>Delete</kbd> removes it, drag it to move it, drag its edges to trim it';
        } else {
            el.innerHTML = ico('info') + (st.touch
                ? ' Tap Split to split at the player · tap a piece to choose it · drag along the time ruler to choose a part · drag the timeline to scroll it'
                : ' <kbd>S</kbd> splits at the player · click a piece to choose it · drag along the time ruler (or press I and O) to choose a part');
        }
        setDisabled('#reCut, #reMute, #reSplit', !!st.rendering);
        toggleClass('#reCut', 'is-ready', !!(st.sel || st.selPiece));
        toggleClass('#reMute', 'is-ready', !!st.sel);
    }

    function renderPieces() {
        const list = st.seq;
        setText('#rePiecesN', list.length);
        setHtml('#rePieces', list.map((g) => '<div class="re-item re-piece' + (g.id === st.selPiece ? ' is-sel' : '') + '" data-kind="pieces" data-id="' + esc(g.id) + '">'
            + '<span class="re-pnum">' + (g.i + 1) + '</span>'
            + '<input class="form-control form-control-sm re-t" data-f="s" value="' + esc(X.fmt(g.s)) + '" aria-label="Starts at (in the original)">'
            + '<span class="text-secondary">–</span>'
            + '<input class="form-control form-control-sm re-t" data-f="e" value="' + esc(X.fmt(g.e)) + '" aria-label="Ends at (in the original)">'
            + '<span class="small text-secondary re-len">' + esc((g.e - g.s).toFixed(1)) + ' s</span>'
            + '<span class="re-acts">'
            + '<button type="button" class="btn btn-sm btn-light" data-act="up" title="Move earlier ([)" aria-label="Move earlier"' + (g.i === 0 ? ' disabled' : '') + '>' + ico('chevron-up') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="down" title="Move later (])" aria-label="Move later"' + (g.i === list.length - 1 ? ' disabled' : '') + '>' + ico('chevron-down') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="go" title="Go there" aria-label="Go there">' + ico('locate-fixed') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="del" title="Remove it from the copy" aria-label="Remove it from the copy"' + (list.length < 2 ? ' disabled' : '') + '>' + ico('trash-2') + '</button>'
            + '</span></div>').join(''));
    }
    function renderRemoved() {
        const list = X.removed(st.edit.pieces, fullEnd());
        setText('#reRemovedN', list.length);
        setHtml('#reRemoved', list.length ? list.map((r, k) => '<div class="re-item" data-kind="removed" data-k="' + k + '">'
            + '<span class="re-chip re-chip-cuts"></span>'
            + '<span class="text-dark re-rrange">' + esc(X.fmt(r.s)) + ' – ' + esc(X.fmt(r.e)) + '</span>'
            + '<span class="small text-secondary re-len">' + esc((r.e - r.s).toFixed(1)) + ' s</span>'
            + '<span class="re-acts">'
            + '<button type="button" class="btn btn-sm btn-light" data-act="view" title="Look at it (it is not in the copy)" aria-label="Look at it">' + ico('eye') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="back" title="Put it back in the copy">' + ico('undo-2') + ' Put back</button>'
            + '</span></div>').join('') : empty('Nothing is removed. Split at the player (S) and delete a piece, or choose a part and press X.'));
    }
    function rangeItem(kind, r, i) {
        return '<div class="re-item" data-kind="' + kind + '" data-i="' + i + '">'
            + '<span class="re-chip re-chip-' + kind + '"></span>'
            + '<input class="form-control form-control-sm re-t" data-f="s" value="' + esc(X.fmt(r.s)) + '" aria-label="Start">'
            + '<span class="text-secondary">–</span>'
            + '<input class="form-control form-control-sm re-t" data-f="e" value="' + esc(X.fmt(r.e)) + '" aria-label="End">'
            + '<span class="small text-secondary re-len">' + esc((r.e - r.s).toFixed(1)) + ' s</span>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="go" title="Go there" aria-label="Go there">' + ico('locate-fixed') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="del" title="Remove" aria-label="Remove">' + ico('trash-2') + '</button>'
            + '</div>';
    }
    function renderRanges() {
        setText('#reMutesN', st.edit.mutes.length);
        setHtml('#reMutes', st.edit.mutes.length ? st.edit.mutes.map((m, i) => rangeItem('mutes', m, i)).join('') : empty('Nothing is muted. Choose a part and press M to silence it (music, a slip of the tongue).'));
    }
    function renderBlurList() {
        setText('#reBlursN', st.edit.blurs.length);
        if (!st.edit.blurs.length) {
            setHtml('#reBlurs', empty('No blurs. Press B and drag a box over the picture, or blur every screen share at once.'));
            return;
        }
        setHtml('#reBlurs', st.edit.blurs.map((b) => {
            const pct = Math.round(b.strength * 100);
            const seen = X.keptOf(b.s, b.e, st.edit.pieces) > 0.01;
            return '<div class="re-item re-blur' + (b.id === st.selBlur ? ' is-sel' : '') + '" data-kind="blurs" data-id="' + esc(b.id) + '">'
                + '<div class="d-flex align-items-center gap-2">'
                + '<span class="re-chip re-chip-' + (b.style === 'pixelate' ? 'pix' : 'blur') + '"></span>'
                + '<input class="form-control form-control-sm" data-f="label" maxlength="60" placeholder="' + (b.style === 'pixelate' ? 'Pixelate' : 'Blur') + '" value="' + esc(b.label || '') + '" aria-label="Name">'
                + '<button type="button" class="btn btn-sm btn-light" data-act="go" title="Show it" aria-label="Show it">' + ico('locate-fixed') + '</button>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="del" title="Remove" aria-label="Remove">' + ico('trash-2') + '</button>'
                + '</div>'
                + (seen ? '' : '<div class="small text-secondary mt-1">' + ico('eye-off') + ' Its part is not in the copy.</div>')
                + '<div class="d-flex align-items-center gap-2 mt-2">'
                + '<input class="form-control form-control-sm re-t" data-f="s" value="' + esc(X.fmt(b.s)) + '" aria-label="Start">'
                + '<span class="text-secondary">–</span>'
                + '<input class="form-control form-control-sm re-t" data-f="e" value="' + esc(X.fmt(b.e)) + '" aria-label="End">'
                + '<select class="form-select form-select-sm re-style" data-f="style" aria-label="Look"><option value="blur"' + (b.style === 'blur' ? ' selected' : '') + '>Blur</option><option value="pixelate"' + (b.style === 'pixelate' ? ' selected' : '') + '>Pixelate</option></select>'
                + '</div>'
                + '<div class="d-flex align-items-center gap-2 mt-2"><span class="small text-secondary">Strength</span>'
                + '<input type="range" class="form-range" min="0" max="1" step="0.05" data-f="strength" value="' + b.strength + '" aria-label="Strength">'
                + '<span class="small text-dark re-pct">' + pct + '%</span></div>'
                + '</div>';
        }).join(''));
    }
    function renderStats() {
        setText('#reOrig', X.fmt(st.dur));
        setText('#reEdited', X.fmt(st.outDur));
        const gone = fullEnd() - st.outDur;
        setText('#reGone', gone > 0.05 ? '(' + X.fmt(gone) + ' removed)' : '');
        const n = st.seq.length, removed = X.removed(st.edit.pieces, fullEnd()).length;
        setText('#reCounts', n + ' piece' + (n === 1 ? '' : 's') + ' · ' + removed + ' removed · ' + st.edit.mutes.length + ' muted · ' + st.edit.blurs.length + ' blur' + (st.edit.blurs.length === 1 ? '' : 's'));
    }
    function renderTranscriptMarks() {
        document.querySelectorAll('#reTrList .re-line').forEach((el) => {
            const seg = st.d.transcript[Number(el.dataset.i)];
            if (!seg) return;
            const s = Number(seg.s), e = Math.max(s, Number(seg.e) || s);
            const kept = e > s ? X.keptOf(s, e, st.edit.pieces) : (X.pieceAt(s, st.edit.pieces) >= 0 ? 1 : 0);
            el.classList.toggle('is-cut', kept <= 0.05);
            el.classList.toggle('is-part', kept > 0.05 && kept < e - s - 0.05);
        });
    }
    function renderTranscript() {
        const list = (st.d && st.d.transcript) || [];
        if (!list.length) {
            setHtml('#reTrList', '<div class="re-empty text-center py-4">' + ico('file-text', 're-big-ico') + '<p class="text-dark mt-2 mb-1">No transcript.</p><small class="text-secondary">Make one on the recording page to cut by lines.</small></div>');
            toggleClass('#reTrTools', 'd-none', true);
            return;
        }
        toggleClass('#reTrTools', 'd-none', false);
        const q = st.trQuery.toLowerCase();
        const html = list.map((seg, i) => {
            if (q && !String(seg.text || '').toLowerCase().includes(q) && !String(seg.speaker || '').toLowerCase().includes(q)) return '';
            return '<div class="re-line" data-i="' + i + '"><input class="form-check-input" type="checkbox" data-i="' + i + '"' + (st.checked.has(i) ? ' checked' : '') + ' aria-label="Choose this line">'
                + '<button type="button" class="re-line-t" data-t="' + Number(seg.s) + '">' + esc(X.fmt(seg.s)) + '</button>'
                + '<div class="re-line-x text-dark" data-t="' + Number(seg.s) + '">' + (seg.speaker ? '<b>' + esc(seg.speaker) + '</b> ' : '') + esc(seg.text || '') + '</div></div>';
        }).join('');
        setHtml('#reTrList', html || '<div class="re-empty small text-secondary">Nothing matches.</div>');
        renderTranscriptMarks();
        renderTicks();
    }
    function renderTicks() {
        const n = st.checked.size;
        setDisabled('#reTrCut', !n || !!st.rendering);
        setHtml('#reTrCut', ico('scissors') + ' Cut ' + (n ? n + ' line' + (n === 1 ? '' : 's') : 'these lines'));
        toggleClass('#reTrClear', 'd-none', !n);
    }
    function cutLines() {
        const lines = [...st.checked].sort((a, b) => a - b).map((i) => st.d.transcript[i]).filter(Boolean)
            .map((s) => ({ s: Number(s.s), e: Math.max(Number(s.s) + 0.1, Number(s.e) || Number(s.s)) }));
        if (!lines.length) return;
        // lines next to each other are cut with the pause between them
        const joined = [];
        for (const l of lines) {
            const last = joined[joined.length - 1];
            if (last && l.s - last.e < 0.6) last.e = Math.max(last.e, l.e);
            else joined.push({ s: l.s, e: l.e });
        }
        if (change((ed) => joined.forEach((r) => { ed.pieces = X.removeSrc(ed.pieces, r.s, r.e); }))) {
            toast('success', lines.length + ' line' + (lines.length === 1 ? '' : 's') + ' cut.');
            st.checked.clear();
            renderTranscript();
        }
    }

    function renderAll() {
        renderStats();
        renderPieces();
        renderRemoved();
        renderRanges();
        renderBlurList();
        renderSelection();
        renderTranscriptMarks();
        renderSaved();
        setDisabled('#reUndo', !st.undo.length);
        setDisabled('#reRedo', !st.redo.length);
        st.tlDirty = true;
        tick(true);
    }

    // list edits (one listener per kind of event on the list, by delegation)
    const editsRoot = $id('reEdits');
    const itemOf = (el) => el.closest('.re-item');
    editsRoot.addEventListener('change', (e) => {
        const input = e.target.closest('input, select');
        if (!input || !editsRoot.contains(input) || input.type === 'checkbox') return;
        const it = itemOf(input);
        if (!it) return;
        const kind = it.dataset.kind, f = input.dataset.f;
        if (!kind || !f) return;
        if (kind === 'blurs') {
            const id = String(it.dataset.id);
            if (f === 'label' || f === 'style' || f === 'strength') {
                const v = f === 'strength' ? Number(input.value) : String(input.value);
                change((ed) => {
                    const b = ed.blurs.find((x) => x.id === id);
                    if (b) b[f] = v;
                });
                if (f === 'style') renderBlurList();
                return;
            }
        }
        const t = X.parseTime(input.value);
        if (t === null) {
            toast('warning', 'Write times like 12:03.5 (minutes:seconds).');
            renderAll();
            return;
        }
        let ok;
        if (kind === 'pieces') {
            const id = String(it.dataset.id);
            ok = change((ed) => {
                const pc = ed.pieces.find((q) => q.id === id);
                if (!pc) return;
                const b = trimBounds(pc, f);
                if (f === 's') pc.s = r3(clamp(t, b.lo, b.hi));
                else pc.e = r3(clamp(t, b.lo, b.hi));
            });
        } else {
            ok = change((ed) => {
                const row = kind === 'blurs' ? ed.blurs.find((x) => x.id === String(it.dataset.id)) : ed[kind][Number(it.dataset.i)];
                if (!row) return;
                row[f] = t;
                if (row.e - row.s < 0.05) {
                    if (f === 's') row.e = Math.min(st.maxT || st.dur, t + 1);
                    else row.s = Math.max(0, t - 1);
                }
            });
        }
        if (!ok) renderAll();
    });
    editsRoot.addEventListener('input', (e) => {
        const range = e.target.closest('input[type="range"]');
        if (!range) return;
        const it = itemOf(range);
        const b = it && st.edit.blurs.find((x) => x.id === String(it.dataset.id));
        const pct = it && it.querySelector('.re-pct');
        if (pct) pct.textContent = Math.round(Number(range.value) * 100) + '%';
        if (b) {
            const el = els.boxes.querySelector('.re-box[data-id="' + b.id + '"]');
            if (el) boxStyle(el, Object.assign({}, b, { strength: Number(range.value) }), pictureRect());
        }
    });
    editsRoot.addEventListener('click', (e) => {
        const actBtn = e.target.closest('[data-act]');
        if (actBtn && editsRoot.contains(actBtn)) {
            e.stopPropagation();
            const it = itemOf(actBtn);
            if (!it) return;
            const kind = it.dataset.kind, act = actBtn.dataset.act;
            if (kind === 'blurs') {
                const id = String(it.dataset.id);
                if (act === 'del') deleteBlur(id);
                else if (act === 'go') selectBlur(id, true);
                return;
            }
            if (kind === 'pieces') {
                const id = String(it.dataset.id);
                if (act === 'del') deletePiece(id);
                else if (act === 'up') movePiece(id, -1);
                else if (act === 'down') movePiece(id, 1);
                else if (act === 'go') {
                    selectPiece(id);
                    const g = st.seq.find((q) => q.id === id);
                    if (g) seekOut(g.o);
                }
                return;
            }
            if (kind === 'removed') {
                const r = X.removed(st.edit.pieces, fullEnd())[Number(it.dataset.k)];
                if (!r) return;
                if (act === 'back') putBack(r);
                else if (act === 'view') {
                    video.pause();
                    seekSrc(r.s + Math.min(0.05, (r.e - r.s) / 2));
                }
                return;
            }
            const i = Number(it.dataset.i);
            const row = st.edit[kind] && st.edit[kind][i];
            if (!row) return;
            if (act === 'del') {
                change((ed) => ed[kind].splice(i, 1));
            } else if (act === 'go') {
                const k = X.pieceAt(row.s, st.seq);
                seekSrc(k >= 0 && row.s - 1 >= st.seq[k].s ? row.s - 1 : row.s);
            }
            return;
        }
        if (e.target.closest('input, select, button')) return;
        const piece = e.target.closest('.re-piece');
        if (piece) {
            const id = String(piece.dataset.id);
            selectPiece(id);
            const g = st.seq.find((q) => q.id === id);
            if (g) seekOut(g.o);
            return;
        }
        const blur = e.target.closest('.re-blur');
        if (blur) selectBlur(String(blur.dataset.id), true);
    });
    editsRoot.addEventListener('focusin', (e) => {
        const input = e.target.closest('.re-blur input, .re-blur select');
        if (!input) return;
        const row = input.closest('.re-blur');
        const id = String(row.dataset.id);
        if (st.selBlur !== id) {
            st.selBlur = id;
            document.querySelectorAll('.re-blur.is-sel').forEach((el) => el.classList.remove('is-sel'));
            row.classList.add('is-sel');
            st.tlDirty = true;
            tick(true);
        }
    });

    // transcript
    const trList = $id('reTrList');
    trList.addEventListener('click', (e) => {
        const line = e.target.closest('.re-line-t, .re-line-x');
        if (line) seekSrc(Number(line.dataset.t));
    });
    trList.addEventListener('change', (e) => {
        const box = e.target.closest('input[type="checkbox"]');
        if (!box) return;
        const i = Number(box.dataset.i);
        if (box.checked) st.checked.add(i);
        else st.checked.delete(i);
        renderTicks();
    });
    $id('reTrSearch').addEventListener('input', function () {
        st.trQuery = String(this.value || '').trim();
        renderTranscript();
    });
    $id('reTrCut').addEventListener('click', cutLines);
    $id('reTrClear').addEventListener('click', () => {
        st.checked.clear();
        renderTranscript();
    });

    // buttons
    const btn = (id, fn) => {
        const el = $id(id);
        if (el) el.addEventListener('click', (e) => {
            e.preventDefault();
            fn();
            el.blur();
        });
    };
    btn('rePlay', togglePlay);
    btn('reBack', () => step(-5));
    btn('reFwd', () => step(5));
    btn('reStart', () => seekOut(0));
    btn('reEnd', () => seekOut(st.outDur));
    btn('reIn', markIn);
    btn('reOut', markOut);
    btn('reSplit', splitHere);
    btn('reCut', cutSel);
    btn('reMute', muteSel);
    btn('reBlur', startBlur);
    btn('reTrimStart', trimStart);
    btn('reTrimEnd', trimEnd);
    btn('reUndo', undo);
    btn('reRedo', redo);
    btn('reScreens', blurScreens);
    btn('reSilence', silentEnds);
    btn('reOrder', resetOrder);
    btn('reZoomIn', () => setZoom(st.view.pps * 1.6));
    btn('reZoomOut', () => setZoom(st.view.pps / 1.6));
    btn('reZoomFit', () => setZoom(fitPps(), 0));
    btn('reMake', makeCopy);
    document.addEventListener('click', (e) => {
        if (!e.target.closest('#reSelClear')) return;
        st.sel = null;
        st.markIn = null;
        renderSelection();
        drawTimeline();
    });
    $id('reAsEdited').addEventListener('change', function () {
        st.asEdited = this.checked;
        tick(true);
    });
    $id('reSound').addEventListener('click', function () {
        st.userMuted = !st.userMuted;
        this.innerHTML = ico(st.userMuted ? 'volume-x' : 'volume-2');
        this.setAttribute('aria-pressed', st.userMuted ? 'true' : 'false');
        tick(true);
    });

    // keys
    document.addEventListener('keydown', (e) => {
        if (st.rendering || !st.ready || !st.d || !st.d.video) return;
        const tag = (e.target && e.target.tagName) || '';
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(tag) || (e.target && e.target.isContentEditable)) return;
        if (document.querySelector('dialog[open]')) return;
        const k = e.key;
        if ((e.ctrlKey || e.metaKey) && (k === 'z' || k === 'Z')) {
            e.preventDefault();
            if (e.shiftKey) redo();
            else undo();
            return;
        }
        if ((e.ctrlKey || e.metaKey) && (k === 'y' || k === 'Y')) {
            e.preventDefault();
            redo();
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        let done = true;
        switch (k) {
            case ' ': togglePlay(); break;
            case 'j': case 'J': step(-5); break;
            case 'k': case 'K': video.pause(); break;
            case 'l': case 'L': step(5); break;
            case 'ArrowLeft': step(e.shiftKey ? -5 : -1); break;
            case 'ArrowRight': step(e.shiftKey ? 5 : 1); break;
            case ',': step(-1 / 30); break;
            case '.': step(1 / 30); break;
            case 'Home': seekOut(0); break;
            case 'End': seekOut(st.outDur); break;
            case 'i': case 'I': markIn(); break;
            case 'o': case 'O': markOut(); break;
            case 's': case 'S': splitHere(); break;
            case 'x': case 'X': cutSel(); break;
            case 'Delete': case 'Backspace':
                if (st.selBlur && !st.sel) deleteBlur(st.selBlur);
                else if (st.sel) cutSel();
                else if (st.selPiece) deletePiece(st.selPiece);
                else toast('info', 'Click a piece (or choose a part) first, then press Delete.');
                break;
            case '[': if (st.selPiece) movePiece(st.selPiece, -1); break;
            case ']': if (st.selPiece) movePiece(st.selPiece, 1); break;
            case 'm': case 'M': muteSel(); break;
            case 'b': case 'B': startBlur(); break;
            case 'u': undo(); break;
            case 'U': redo(); break;
            case '+': case '=': setZoom(st.view.pps * 1.6); break;
            case '-': case '_': setZoom(st.view.pps / 1.6); break;
            case '0': setZoom(fitPps(), 0); break;
            case 'Escape':
                if (st.drawing) stopBlur();
                else if (st.sel || st.markIn !== null) {
                    st.sel = null;
                    st.markIn = null;
                    renderSelection();
                } else if (st.selPiece) {
                    selectPiece(null);
                } else if (st.selBlur) {
                    st.selBlur = null;
                    renderBlurList();
                }
                tick(true);
                break;
            default: done = false;
        }
        if (done) e.preventDefault();
    });

    // ---------------- making the copy ----------------

    /** The "making the copy" dialog: it stays open until the copy is made, stopped or failed (Esc does not close it). */
    function modal() {
        const dlg = $id('reMakeModal');
        if (!dlg.dataset.wired) {
            dlg.dataset.wired = '1';
            dlg.addEventListener('cancel', (e) => e.preventDefault());
        }
        return {
            show: () => (dlg.showModal ? (dlg.open || dlg.showModal()) : dlg.setAttribute('open', '')),
            hide: () => (dlg.close ? dlg.close() : dlg.removeAttribute('open')),
        };
    }
    function makeStep(title, p, line, sub) {
        setText('#reMakeTitle', title);
        const bar = $id('reMakeBar');
        bar.style.width = Math.round(clamp(p, 0, 1) * 1000) / 10 + '%';
        bar.parentNode.setAttribute('aria-valuenow', String(Math.round(p * 100)));
        setText('#reMakeLine', line || '');
        setText('#reMakeSub', sub || '');
    }
    async function makeCopy() {
        if (st.rendering || !st.ready || !st.d || !st.d.video) return;
        const why = await X.unsupported();
        if (why) {
            toast('error', X.NO_BROWSER);
            return;
        }
        if (X.untouched(st.edit.pieces, fullEnd()) && !st.edit.mutes.length && !st.edit.blurs.length) {
            toast('info', 'Nothing is changed yet: split, remove or move pieces, or mute or blur something first.');
            return;
        }
        st.dirty = true;
        const saved = await save();
        if (saved === false) {
            toast('error', 'The draft could not be saved, so the copy was not started: ' + (st.saveError || ''));
            return;
        }
        video.pause();
        stopBlur();
        // nothing on the page moves while the copy is made: live blur boxes and
        // animations would keep the graphics busy that the copy needs
        els.root.classList.add('is-rendering');
        document.body.classList.add('re-busy');
        const ctl = new AbortController();
        st.rendering = { ctl, phase: 'render' };
        toggleClass('#reMakeError', 'd-none', true);
        setText('#reMakeError', '');
        setDisabled('#reMakeCancel', false);
        setText('#reMakeCancel', 'Cancel');
        toggleClass('#reMakeDone', 'd-none', true);
        makeStep('Making the copy…', 0, 'Reading the recording…', '');
        modal().show();
        renderSelection();
        renderTicks();
        let made = null;
        try {
            made = await X.render({
                url: X.sameOrigin(st.d.video.url), edit: payload(), id: C.id, duration: st.dur, nominal: st.nominal,
                maxBytes: (C.limits && C.limits.maxBytes) || 0, signal: ctl.signal,
                onProgress: (p) => {
                    if (p.phase === 'render') {
                        makeStep('Making the copy…', 0.02 + 0.8 * p.p, X.fmt(p.done) + ' of ' + X.fmt(p.total) + ' made',
                            p.speed.toFixed(p.speed < 10 ? 1 : 0) + '× real time · about ' + Studio.time(p.left) + ' left');
                    } else if (p.phase === 'finish') {
                        makeStep('Finishing the file…', 0.83, X.fmt(p.total) + ' made', '');
                    }
                },
            });
            st.rendering.phase = 'upload';
            const title = String(st.d.recording.title || 'Recording').replace(/[\\/:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160) || 'Recording';
            makeStep('Saving the copy to your library…', 0.84, Studio.bytes(made.file.size) + ' · made at ' + made.speed.toFixed(1) + '× real time', '');
            const media = await Studio.upload(made.file, {
                kind: 'video', source: 'edit', name: title + ' (edited).mp4', width: made.width, height: made.height,
                duration: made.duration, thumb: made.thumb || null, meta: { recordingId: C.id },
            }, (p) => {
                if (ctl.signal.aborted) return;
                makeStep('Saving the copy to your library…', 0.84 + 0.14 * p, Math.round(p * 100) + '% of ' + Studio.bytes(made.file.size), '');
            });
            st.rendering.phase = 'link';
            makeStep('Linking it to the recording…', 0.99, '', '');
            await post(C.routes.action, { id: C.id, action: 'edited', mediaId: media.id, edit: payload() });
            await X.opfsRemove(made.name);
            makeStep('Done', 1, 'The edited copy is in your library.', '');
            st.rendering = null;
            els.root.classList.remove('is-rendering');
            document.body.classList.remove('re-busy');
            window.removeEventListener('beforeunload', warnUnload);
            toast('success', 'The edited copy is saved.');
            setTimeout(() => {
                window.location.href = C.routes.back + '#edited';
            }, 600);
        } catch (e) {
            if (made) await X.opfsRemove(made.name);
            const stopped = e instanceof Stop || ctl.signal.aborted;
            st.rendering = null;
            els.root.classList.remove('is-rendering');
            document.body.classList.remove('re-busy');
            if (stopped) {
                modal().hide();
                toast('info', 'Stopped. Nothing was saved; the draft is kept.');
            } else {
                toggleClass('#reMakeError', 'd-none', false);
                setText('#reMakeError', e.message || 'The copy could not be made.');
                makeStep('The copy was not made', 0, '', '');
                setText('#reMakeCancel', 'Close');
            }
            renderSelection();
            renderTicks();
        }
    }
    $id('reMakeCancel').addEventListener('click', function () {
        if (st.rendering && st.rendering.ctl) {
            this.disabled = true;
            this.textContent = 'Stopping…';
            st.rendering.ctl.abort();
            if (st.rendering.phase !== 'render') {
                // the upload/link cannot be stopped half-way safely: it finishes, then the page moves on
                this.textContent = 'Finishing the upload…';
            }
        } else {
            modal().hide();
        }
    });
    function warnUnload(e) {
        if (st.rendering) {
            e.preventDefault();
            e.returnValue = 'The copy is still being made.';
            return e.returnValue;
        }
        return undefined;
    }
    window.addEventListener('beforeunload', warnUnload);
    window.addEventListener('pagehide', () => {
        if (st.dirty && !st.rendering) beacon();
    });

    // ---------------- loading ----------------

    function loadPictures() {
        const url = X.sameOrigin(st.d.video.url);
        const count = Math.round(clamp(st.dur / 20, 12, 48));
        X.thumbnails(url, count, { w: 160, h: 90 }, (i, t, c) => {
            st.thumbs.push({ t, c });
            st.tlDirty = true;
            drawTimeline();
        }).then((n) => {
            if (!n) st.thumbNote = 'No pictures (this browser cannot read the video here).';
            st.tlDirty = true;
            drawTimeline();
        }).catch((e) => {
            console.warn('Meet edit: pictures', e);
            st.thumbNote = 'The pictures could not be loaded.';
            drawTimeline();
        });
    }
    function loadSound() {
        const d = st.d;
        let url = null;
        if (d.audio && d.audio.url) url = d.audio.url;
        else if (d.video && (d.video.sizeBytes || 0) < 400 * 1048576) url = d.video.url;
        if (!url) {
            st.waveNote = 'No waveform: this recording has no small audio copy.';
            drawTimeline();
            return;
        }
        X.peaks(X.sameOrigin(url), {
            duration: st.dur,
            onProgress: (f, part) => {
                st.wave = part;
                st.wave.norm = 0.5;
                st.waveNote = 'Loading the sound… ' + Math.round(f * 100) + '%';
                st.tlDirty = true;
                drawTimeline();
            },
        }).then((w) => {
            if (!w) {
                st.wave = null;
                st.waveNote = 'No sound to show.';
            } else {
                // the loud end of normal speech fills the lane
                const sorted = Array.from(w.peaks).filter((v) => v > 0).sort((a, b) => a - b);
                w.norm = Math.max(0.05, sorted.length ? sorted[Math.floor(sorted.length * 0.98)] : 1);
                st.wave = w;
            }
            st.tlDirty = true;
            drawTimeline();
        }).catch((e) => {
            console.warn('Meet edit: sound', e);
            st.wave = null;
            st.waveNote = 'The sound could not be read for the waveform.';
            drawTimeline();
        });
    }

    async function start() {
        let res;
        try {
            res = await Studio.get(C.routes.data);
        } catch (e) {
            setHtml('#reLoading', '<p class="text-danger mb-0">' + esc(e.message) + '</p>');
            return;
        }
        const d = st.d = res.data;
        setText('#reTitle', d.recording.title || 'Recording');
        if (!d.video) {
            setHtml('#reLoading', ico('video-off', 're-big-ico') + '<p class="text-dark mt-2 mb-1">The video is not in your library yet.</p><small class="text-secondary">Come back when the recording has finished saving.</small>');
            setDisabled('#reMake', true);
            return;
        }
        st.nominal = Number(d.lengthSec) || (d.recording.durationMs || d.video.durationMs || 0) / 1000;
        st.dur = st.nominal;
        if (d.recording.width && d.recording.height) els.stage.style.aspectRatio = d.recording.width + ' / ' + d.recording.height;
        video.src = X.sameOrigin(d.video.url);
        if (d.video.thumb) video.poster = d.video.thumb;
        els.root.classList.remove('re-loading');
        toggleClass('#reLoading', 'd-none', true);
        if (d.editedMedia) {
            toggleClass('#reHasCopy', 'd-none', false);
            setText('#reHasCopy span', 'A copy made ' + (d.editedAt || 'before') + ' is linked to this recording. Making a new one replaces it (the old copy is deleted from your library).');
        }
        st.unsupported = await X.unsupported();
        if (st.unsupported) {
            setHtml('#reSupport', '<div class="re-alert is-warn">' + ico('triangle-alert') + '<span>' + esc(X.NO_BROWSER) + ' You can still edit here: the draft is saved, and the copy can be made later from Chrome or Edge on a computer.</span></div>');
            setDisabled('#reMake', true);
        } else {
            X.opfsSweep(6);
        }
        await new Promise((resolve) => {
            if (video.readyState >= 1) return resolve();
            video.addEventListener('loadedmetadata', resolve, { once: true });
            video.addEventListener('error', resolve, { once: true });
        });
        if (video.error) {
            toggleClass('#reStageMsg', 'd-none', false);
            setText('#reStageMsg', 'The video could not be played here.');
        }
        if (isFinite(video.duration) && video.duration > 0) st.dur = video.duration;
        if (!st.nominal) st.nominal = st.dur;
        st.maxT = st.nominal + ((C.limits && C.limits.slack) || 0.5) - 0.05;
        // the draft (an older one with cuts only reads as pieces): times of the original, pieces in the copy's order
        st.edit = X.normalize(d.edit || {}, st.maxT, st.nominal);
        if (!st.edit.pieces.length) st.edit.pieces = [{ id: 'p1', s: 0, e: r3(st.nominal) }];
        refresh();
        st.ready = true;
        setZoom(fitPps(), 0);
        if (st.seq.length) {
            st.curId = st.seq[0].id;
            if (st.seq[0].s > 0.05) video.currentTime = st.seq[0].s; // open where the copy starts
        }
        renderTranscript();
        renderAll();
        renderSaved();
        video.addEventListener('play', () => tick());
        video.addEventListener('pause', () => tick(true));
        video.addEventListener('seeked', () => tick(true));
        video.addEventListener('timeupdate', () => {
            if (video.paused) tick(true);
        });
        loadPictures();
        loadSound();
    }

    start();
})();
