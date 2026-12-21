/*
 * Meetly video editor: sound (Studio.Sound). The preview and the finished
 * video use the same volumes, fades, styles and music dipping.
 *
 *   STYLES / chain()     what a clip's sound goes through (clearer voice, telephone, echo...)
 *   gainAt()             how loud a clip is at a moment: volume, fades, mutes, music dipping under talking
 *   talk()               where people talk in an edit (from the sound pictures), for the dipping
 *   silences()           the quiet parts of a file
 *   mix()                the whole edit's sound, a few seconds at a time: a two-hour recording never
 *                        has to fit in memory (files are decoded as they are needed)
 *
 * A clip's sound: volume 0..2, muted, fadeIn, fadeOut, speed, pitch ('keep' the voice natural, or
 * 'shift' it with the speed), voice (a style), duck 0..1 (how much it dips while people talk).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const M = Studio.Media;
    const clamp = Studio.clamp;
    const RATE = 48000;
    const A = Studio.Sound = { RATE };

    // ------------------------------------------------------------------
    // Styles
    // ------------------------------------------------------------------

    const filter = (ctx, type, freq, gain, q) => {
        const f = ctx.createBiquadFilter();
        f.type = type;
        f.frequency.value = freq;
        if (gain !== undefined) f.gain.value = gain;
        if (q !== undefined) f.Q.value = q;
        return f;
    };
    const gainNode = (ctx, v) => {
        const g = ctx.createGain();
        g.gain.value = v;
        return g;
    };
    const press = (ctx, threshold, ratio, attack, release) => {
        const c = ctx.createDynamicsCompressor();
        c.threshold.value = threshold;
        c.knee.value = 12;
        c.ratio.value = ratio;
        c.attack.value = attack;
        c.release.value = release;
        return c;
    };
    const grit = (ctx, amount) => {
        const s = ctx.createWaveShaper(), n = 1024, curve = new Float32Array(n);
        for (let i = 0; i < n; i++) {
            const x = (i / (n - 1)) * 2 - 1;
            curve[i] = Math.tanh(x * (1 + amount * 9)) / Math.tanh(1 + amount * 9);
        }
        s.curve = curve;
        return s;
    };

    /** key: { label, hint, make(ctx) -> a list of nodes one after another, or wet(ctx, in, out) for an echo } */
    A.STYLES = {
        none: { label: 'As recorded' },
        clear: { label: 'Clearer voice', hint: 'Less rumble, words easier to follow', make: (c) => [filter(c, 'highpass', 90, 0, 0.7), filter(c, 'peaking', 250, -3, 1), filter(c, 'peaking', 3000, 4, 0.9), filter(c, 'highshelf', 8000, 2), press(c, -22, 2.5, 0.006, 0.2), gainNode(c, 1.25)] },
        level: { label: 'Even and loud', hint: 'Quiet parts louder, loud parts softer', make: (c) => [filter(c, 'highpass', 70, 0, 0.7), press(c, -34, 6, 0.004, 0.25), gainNode(c, 2)] },
        warm: { label: 'Warm', make: (c) => [filter(c, 'lowshelf', 180, 4), filter(c, 'peaking', 2800, -2, 0.8), filter(c, 'highshelf', 7000, -2)] },
        bright: { label: 'Bright', make: (c) => [filter(c, 'highpass', 80, 0, 0.7), filter(c, 'highshelf', 4500, 6)] },
        soft: { label: 'Less hiss', hint: 'Turns down high noise', make: (c) => [filter(c, 'highpass', 80, 0, 0.7), filter(c, 'lowpass', 7500, 0, 0.6), filter(c, 'peaking', 2500, 2, 0.8)] },
        phone: { label: 'Telephone', make: (c) => [filter(c, 'highpass', 400, 0, 0.9), filter(c, 'lowpass', 3000, 0, 0.9), filter(c, 'peaking', 1500, 6, 1), grit(c, 0.15), gainNode(c, 0.9)] },
        radio: { label: 'Old radio', make: (c) => [filter(c, 'highpass', 300, 0, 0.8), filter(c, 'lowpass', 4200, 0, 0.8), grit(c, 0.5), gainNode(c, 0.6)] },
        muffled: { label: 'Next room', make: (c) => [filter(c, 'lowpass', 600, 0, 0.7), gainNode(c, 1.2)] },
        echo: { label: 'Echo', echo: { time: 0.28, back: 0.38, wet: 0.45 } },
        hall: { label: 'Big hall', echo: { time: 0.075, back: 0.62, wet: 0.35, damp: 3200 } },
    };

    /** Puts a style between two nodes. Returns the nodes made, to take them out again. */
    A.chain = function (ctx, style, input, output) {
        const def = A.STYLES[style];
        if (!def || style === 'none') {
            input.connect(output);
            return [];
        }
        if (def.echo) {
            const delay = ctx.createDelay(1), back = gainNode(ctx, def.echo.back), wet = gainNode(ctx, def.echo.wet);
            const damp = filter(ctx, 'lowpass', def.echo.damp || 4500, 0, 0.5);
            delay.delayTime.value = def.echo.time;
            input.connect(output);
            input.connect(delay);
            delay.connect(damp);
            damp.connect(back);
            back.connect(delay);
            damp.connect(wet);
            wet.connect(output);
            return [delay, back, wet, damp];
        }
        const nodes = def.make(ctx);
        let at = input;
        for (const n of nodes) {
            at.connect(n);
            at = n;
        }
        at.connect(output);
        return nodes;
    };

    /** Rounds off what is too loud instead of cutting it hard (the same curve in the preview). */
    const TOP = 0.88;
    const soften = (x) => {
        const a = x < 0 ? -x : x;
        if (a <= TOP) return x;
        const y = TOP + (0.995 - TOP) * Math.tanh((a - TOP) / (0.995 - TOP) * 0.6);
        return x < 0 ? -y : y;
    };
    A.limiter = function (ctx, output) {
        const input = gainNode(ctx, 0.25), s = ctx.createWaveShaper(), n = 4097, curve = new Float32Array(n);
        for (let i = 0; i < n; i++) curve[i] = soften(((i / (n - 1)) * 2 - 1) * 4);
        s.curve = curve;
        input.connect(s);
        s.connect(output);
        return input;
    };

    // ------------------------------------------------------------------
    // How loud
    // ------------------------------------------------------------------

    const speaks = (item, track) => (item.type === 'video' || (item.type === 'audio' && item.role === 'voice')) && !item.muted && !track.muted && !(track.hidden && track.type !== 'audio') && (item.volume === undefined || Number(item.volume) > 0);

    /**
     * Where people talk: { at(t) -> 0..1, ready }. Worked out from the sound
     * pictures of the videos and voiceovers; ready is false while they are read.
     */
    const STEP = 0.1;
    let talkKey = '', talkNow = { ready: true, at: () => 0 };
    A.talk = function (project) {
        const list = [];
        let dips = false;
        for (const track of project.tracks) {
            for (const item of track.items) {
                if (item.type === 'audio' && Number(item.duck) > 0 && !item.muted) dips = true;
                if (speaks(item, track)) list.push(item);
            }
        }
        if (!dips) return { ready: true, at: () => 0 };
        const sound = new Map();
        let ready = true;
        for (const it of list) {
            const p = M.peaks(it.mediaId);
            if (!p) continue;
            sound.set(it.mediaId, p);
            if (!p.done) ready = false;
        }
        const key = JSON.stringify(list.map((i) => [i.mediaId, i.start, i.in, i.out, i.speed, i.volume])) + '|' + Array.from(sound.values()).map((p) => (p.done ? 'y' : Math.round(p.progress * 40))).join(',');
        if (key === talkKey) return talkNow;
        talkKey = key;
        const n = Math.ceil(R.duration(project) / STEP) + 2;
        const on = new Uint8Array(n);
        for (const it of list) {
            const p = sound.get(it.mediaId);
            if (!p) continue;
            const speed = it.speed || 1, vol = it.volume === undefined ? 1 : Number(it.volume);
            const from = Math.floor(it.start / STEP), to = Math.min(n, Math.ceil(R.end(it) / STEP));
            for (let i = from; i < to; i++) {
                const s0 = it.in + (i * STEP - it.start) * speed;
                const a = Math.max(0, Math.floor(s0 / M.BUCKET)), b = Math.min(p.data.length, Math.ceil((s0 + STEP * speed) / M.BUCKET));
                let top = 0;
                for (let j = a; j < b; j++) if (p.data[j] > top) top = p.data[j];
                if (top * vol > 15) on[i] = 1; // about 6 % of full
            }
        }
        // down a little before a word, and it stays down between words
        const level = new Float32Array(n);
        let last = -99;
        for (let i = 0; i < n; i++) {
            if (on[i]) last = i;
            const soon = on[Math.min(n - 1, i + 1)] || on[Math.min(n - 1, i + 2)];
            level[i] = i - last <= 8 || soon ? 1 : 0;
        }
        for (let i = 1; i < n; i++) level[i] = Math.min(level[i], level[i - 1] + 0.34); // down over 0.3 s
        for (let i = 1; i < n; i++) level[i] = Math.max(level[i], level[i - 1] - 0.13); // back over 0.8 s
        talkNow = {
            ready,
            at(t) {
                const x = clamp(t / STEP, 0, n - 1), i = Math.floor(x);
                return level[i] + ((level[i + 1] || 0) - level[i]) * (x - i);
            },
        };
        return talkNow;
    };

    /** How loud a clip is at time t of the edit (without the master volume). */
    A.gainAt = function (item, track, t, talk) {
        if (item.muted || track.muted || (track.hidden && track.type !== 'audio')) return 0;
        const local = t - item.start, len = R.len(item);
        if (local < -0.001 || local > len + 0.001) return 0;
        let g = item.volume === undefined ? 1 : Number(item.volume);
        if (item.fadeIn > 0 && local < item.fadeIn) g *= clamp(local / item.fadeIn, 0, 1);
        if (item.fadeOut > 0 && len - local < item.fadeOut) g *= clamp((len - local) / item.fadeOut, 0, 1);
        if (item.type === 'audio' && Number(item.duck) > 0 && talk) g *= 1 - clamp(Number(item.duck), 0, 1) * talk.at(t);
        return Math.max(0, g);
    };

    // ------------------------------------------------------------------
    // Quiet parts
    // ------------------------------------------------------------------

    /**
     * The quiet parts of a file between two of its own times: [[a, b], ...].
     * opts: { from, to, min (shortest pause, s), pad (kept on both sides), level (0..1, how much counts as quiet) }.
     * Null while its sound is still being read.
     */
    A.silences = function (id, opts) {
        const p = M.peaks(id);
        if (!p || !p.done || p.failed) return null;
        const from = Math.max(0, Math.floor(opts.from / M.BUCKET)), to = Math.min(p.data.length, Math.ceil(opts.to / M.BUCKET));
        if (to - from < 10) return [];
        // the file's own quiet and loud: a noisy room still has pauses
        const count = new Uint32Array(256);
        for (let i = from; i < to; i++) count[p.data[i]]++;
        const at = (share) => {
            let n = (to - from) * share;
            for (let v = 0; v < 256; v++) if ((n -= count[v]) <= 0) return v;
            return 255;
        };
        const low = at(0.08), high = Math.max(low + 8, at(0.92));
        const limit = low + (high - low) * (0.04 + 0.32 * clamp(opts.level === undefined ? 0.4 : opts.level, 0, 1));
        const out = [];
        let start = -1, loud = 0;
        const close = (end) => {
            const a = start * M.BUCKET + (start > from ? opts.pad : 0), b = end * M.BUCKET - (end < to ? opts.pad : 0);
            if (start >= 0 && b - a >= Math.max(0.1, opts.min - 2 * opts.pad)) out.push([a, b]);
            start = -1;
        };
        for (let i = from; i < to; i++) {
            if (p.data[i] <= limit) {
                if (start < 0) start = i;
                loud = 0;
            } else if (start >= 0 && ++loud >= 3) {
                // a click of less than 0.06 s does not end a pause
                close(i - 2);
                loud = 0;
            }
        }
        if (start >= 0) close(to);
        return out;
    };

    // ------------------------------------------------------------------
    // Reading a clip's sound, a bit at a time
    // ------------------------------------------------------------------

    /** Two channels of samples, added at the end and dropped at the start. */
    class Fifo {
        constructor() {
            this.base = 0;
            this.n = 0;
            this.l = new Float32Array(1 << 16);
            this.r = new Float32Array(1 << 16);
        }
        get end() {
            return this.base + this.n;
        }
        room(count) {
            if (this.n + count <= this.l.length) return;
            const size = Math.max(this.l.length * 2, this.n + count);
            for (const k of ['l', 'r']) {
                const a = new Float32Array(size);
                a.set(this[k].subarray(0, this.n));
                this[k] = a;
            }
        }
        push(l, r, count) {
            this.room(count);
            if (l) {
                this.l.set(l.length === count ? l : l.subarray(0, count), this.n);
                this.r.set(r.length === count ? r : r.subarray(0, count), this.n);
            } else {
                this.l.fill(0, this.n, this.n + count);
                this.r.fill(0, this.n, this.n + count);
            }
            this.n += count;
        }
        drop(to) {
            const k = Math.min(this.n, to - this.base);
            if (k <= 0) return;
            this.l.copyWithin(0, k, this.n);
            this.r.copyWithin(0, k, this.n);
            this.base += k;
            this.n -= k;
        }
    }

    /** A file's own samples from a time on, without holes. */
    class Source {
        constructor(file, from) {
            this.file = file;
            this.from = from;
            this.out = new Fifo();
            this.ended = false;
        }
        async open() {
            const MB = await Studio.mediabunny();
            this.input = await M.input(this.file);
            const at = await this.input.getPrimaryAudioTrack();
            if (!at || !(await at.canDecode())) return false;
            this.rate = await M.readOf(at, 'getSampleRate', 'sampleRate');
            this.iter = new MB.AudioSampleSink(at).samples(this.from)[Symbol.asyncIterator]();
            return true;
        }
        /** Makes sure the samples before `end` are there (silence after the end of the file). */
        async need(end) {
            while (this.out.end < end) {
                if (this.ended) {
                    this.out.push(null, null, end - this.out.end);
                    return;
                }
                const step = await this.iter.next();
                if (step.done) {
                    this.ended = true;
                    continue;
                }
                const s = step.value;
                try {
                    const n = s.numberOfFrames;
                    let at = Math.round((s.timestamp - this.from) * this.rate);
                    if (Math.abs(at - this.out.end) <= 3) at = this.out.end; // rounding, not a hole
                    if (at + n <= this.out.end) continue; // before the start, or twice
                    if (at > this.out.end) this.out.push(null, null, Math.min(at - this.out.end, this.rate * 30));
                    const skip = Math.max(0, this.out.end - at);
                    const l = new Float32Array(n);
                    s.copyTo(l, { planeIndex: 0, format: 'f32-planar' });
                    let r = l;
                    if (s.numberOfChannels > 1) {
                        r = new Float32Array(n);
                        s.copyTo(r, { planeIndex: 1, format: 'f32-planar' });
                        if (s.numberOfChannels > 2) {
                            // the middle (where the voice is) of a surround sound goes to both sides
                            const c = new Float32Array(n);
                            s.copyTo(c, { planeIndex: 2, format: 'f32-planar' });
                            for (let i = 0; i < n; i++) {
                                l[i] = l[i] * 0.7 + c[i] * 0.5;
                                r[i] = r[i] * 0.7 + c[i] * 0.5;
                            }
                        }
                    }
                    this.out.push(l.subarray(skip), r.subarray(skip), n - skip);
                } finally {
                    s.close();
                }
            }
        }
        async close() {
            try {
                if (this.iter && this.iter.return) await this.iter.return();
            } catch (e) { /* stopped already */ }
            if (this.input && this.input.dispose) this.input.dispose();
        }
    }

    /**
     * The same sound faster or slower with the voice as high as it was (WSOLA:
     * short overlapping pieces, each moved a little to where it fits the one before).
     */
    class Stretch {
        constructor(src, speed) {
            this.src = src;
            this.speed = speed;
            this.rate = src.rate;
            this.hop = Math.round(this.rate * 0.022);
            this.seek = Math.round(this.rate * 0.011);
            this.out = new Fifo();
            this.k = 0;
            this.prev = 0; // where the last piece was taken from
            const N = this.hop * 2;
            this.win = Float32Array.from({ length: N }, (_, i) => 0.5 - 0.5 * Math.cos((2 * Math.PI * (i + 0.5)) / N));
            this.tailL = new Float32Array(this.hop);
            this.tailR = new Float32Array(this.hop);
        }
        async need(end) {
            const { src, hop, seek, win } = this;
            while (this.out.end < end) {
                let at = Math.round(this.k * hop * this.speed);
                await src.need(at + seek + hop * 2 + 8);
                const f = src.out;
                if (this.k > 0) {
                    // the best fit with what would have come next after the last piece
                    const want = this.prev + hop - f.base;
                    const score = (d, step) => {
                        const q = at + d - f.base;
                        if (q < 0) return -Infinity;
                        let xy = 0, yy = 1e-9;
                        for (let i = 0; i < hop; i += step) {
                            const x = f.l[want + i] + f.r[want + i], y = f.l[q + i] + f.r[q + i];
                            xy += x * y;
                            yy += y * y;
                        }
                        return xy / Math.sqrt(yy);
                    };
                    let best = 0, top = -Infinity;
                    for (let d = -seek; d <= seek; d += 8) {
                        const v = score(d, 8);
                        if (v > top) {
                            top = v;
                            best = d;
                        }
                    }
                    const near = best;
                    top = -Infinity;
                    for (let d = near - 7; d <= near + 7; d++) {
                        const v = score(d, 3);
                        if (v > top) {
                            top = v;
                            best = d;
                        }
                    }
                    at = Math.max(f.base, at + best);
                }
                const q = at - f.base;
                const l = new Float32Array(hop), r = new Float32Array(hop);
                for (let i = 0; i < hop; i++) {
                    const w = this.k ? win[i] : 1;
                    l[i] = this.tailL[i] + f.l[q + i] * w;
                    r[i] = this.tailR[i] + f.r[q + i] * w;
                    this.tailL[i] = f.l[q + hop + i] * win[hop + i];
                    this.tailR[i] = f.r[q + hop + i] * win[hop + i];
                }
                this.out.push(l, r, hop);
                this.prev = at;
                this.k++;
                src.out.drop(Math.min(this.prev + hop, Math.round(this.k * hop * this.speed) - seek - 8));
            }
        }
    }

    /** One clip's sound at 48 kHz: read(a, b) in samples from the clip's start, always forward. */
    class ClipSound {
        constructor(item, file) {
            this.item = item;
            this.file = file;
            this.out = new Fifo();
        }
        async open(at) {
            const it = this.item, speed = it.speed || 1;
            this.src = new Source(this.file, it.in + (at / RATE) * speed);
            if (!(await this.src.open())) {
                this.none = true;
                return;
            }
            const keep = it.pitch !== 'shift' && Math.abs(speed - 1) > 0.001;
            this.from = keep ? new Stretch(this.src, speed) : this.src;
            this.ratio = (this.src.rate / RATE) * (keep ? 1 : speed); // samples of `from` per sample made
            this.out.base = at;
            this.pos = 0;
            this.first = at;
        }
        async read(a, b) {
            if (!this.src) await this.open(a);
            const l = new Float32Array(b - a), r = new Float32Array(b - a);
            if (this.none) return { l, r, silent: true };
            this.out.drop(a);
            while (this.out.end < b) {
                const n = Math.min(24000, Math.max(4096, b - this.out.end));
                const start = (this.out.end - this.first) * this.ratio;
                const f = this.from.out;
                await this.from.need(Math.ceil(start + n * this.ratio) + 4);
                const nl = new Float32Array(n), nr = new Float32Array(n);
                if (Math.abs(this.ratio - 1) < 1e-9) {
                    const q = Math.round(start) - f.base;
                    nl.set(f.l.subarray(q, q + n));
                    nr.set(f.r.subarray(q, q + n));
                } else {
                    for (const [from, to] of [[f.l, nl], [f.r, nr]]) {
                        for (let i = 0; i < n; i++) {
                            const x = start + i * this.ratio - f.base, k = Math.floor(x), t = x - k;
                            const p0 = from[k > 0 ? k - 1 : 0], p1 = from[k], p2 = from[k + 1], p3 = from[k + 2];
                            to[i] = p1 + 0.5 * t * (p2 - p0 + t * (2 * p0 - 5 * p1 + 4 * p2 - p3 + t * (3 * (p1 - p2) + p3 - p0)));
                        }
                    }
                }
                f.drop(Math.floor((this.out.end + n - this.first) * this.ratio) - 2);
                this.out.push(nl, nr, n);
            }
            const q = a - this.out.base;
            l.set(this.out.l.subarray(q, q + l.length));
            r.set(this.out.r.subarray(q, q + r.length));
            return { l, r };
        }
        async close() {
            if (this.src) await this.src.close();
        }
    }

    // ------------------------------------------------------------------
    // The mix
    // ------------------------------------------------------------------

    /** Does the edit make any sound at all? */
    A.any = function (project) {
        return project.tracks.some((track) => !track.muted && track.items.some((it) => {
            if (it.sound && it.sound !== 'none' && R.isVisual(it) && !track.hidden) return true;
            if (it.muted || (track.hidden && track.type !== 'audio')) return false;
            if (it.type === 'sfx') return true;
            const m = (it.type === 'video' || it.type === 'audio') && M.items.get(it.mediaId);
            return !!m && m.hasAudio;
        }));
    };

    /** The sounds of the edit that are made here (effects, and those of layers appearing): [{ name, at, vol }]. */
    A.effects = function (project) {
        const out = [];
        for (const track of project.tracks) {
            for (const it of track.items) {
                if (it.type === 'sfx') {
                    if (!it.muted && !track.muted) out.push({ name: it.sfx, at: it.start, vol: it.volume === undefined ? 1 : Number(it.volume), len: R.len(it) });
                } else if (it.sound && it.sound !== 'none' && R.isVisual(it) && !track.hidden) {
                    const vol = Number(it.soundVolume || 0.8);
                    out.push({ name: it.sound, at: it.start, vol });
                    if (it.soundOut) out.push({ name: it.sound, at: R.soundOutAt(it), vol });
                }
            }
        }
        return out.filter((e) => Studio.SFX[e.name]);
    };

    /**
     * The sound of the edit between two of its times, a piece at a time: an
     * async list of AudioBuffers (48 kHz, two channels), one after another.
     * opts: { from, to, step (s), signal }.
     */
    A.mix = async function* (project, opts) {
        const from = opts.from || 0, to = opts.to, step = opts.step || 5;
        const signal = opts.signal || { aborted: false };
        const all = [];
        for (const track of project.tracks) {
            for (const item of track.items) {
                if (item.type !== 'video' && item.type !== 'audio') continue;
                const m = M.items.get(item.mediaId);
                if (!m || !m.hasAudio || item.muted || track.muted || (track.hidden && track.type !== 'audio') || Number(item.volume === undefined ? 1 : item.volume) <= 0) continue;
                all.push({ item, track, reader: null });
            }
        }
        // music dips under talking: that needs the whole sound picture of what is said
        if (all.some((s) => Number(s.item.duck) > 0)) {
            const waits = all.filter((s) => speaks(s.item, s.track)).map((s) => M.peaks(s.item.mediaId)).filter(Boolean).map((p) => p.promise);
            await Promise.all(waits);
        }
        const talk = A.talk(project);
        const effects = A.effects(project);
        const master = project.masterVolume === undefined ? 1 : Number(project.masterVolume);
        // an echo or a leveller remembers a little: each piece starts earlier, and that part is thrown away
        const styled = all.some((s) => s.item.voice && s.item.voice !== 'none');
        const lead = styled ? 2 : 0;
        const joined = (s) => {
            // a cut inside the same take has no edge to round off
            const list = s.track.items, i = list.indexOf(s.item), n = s.item;
            const near = (a, b) => !!a && !!b && a.mediaId === b.mediaId && Math.abs(R.end(a) - b.start) < 0.002 && Math.abs(a.out - b.in) < 0.002 && (a.speed || 1) === (b.speed || 1);
            return { start: near(list[i - 1], n), end: near(n, list[i + 1]) };
        };
        try {
            for (let t0 = from; t0 < to - 1e-6; t0 += step) {
                if (signal.aborted) return;
                const t1 = Math.min(to, t0 + step);
                const start = Math.max(from, t0 - lead);
                const frames = Math.max(1, Math.round((t1 - start) * RATE)), skip = Math.round((t0 - start) * RATE);
                const ctx = new OfflineAudioContext(2, frames, RATE);
                const out = gainNode(ctx, master);
                out.connect(ctx.destination);
                for (const s of all) {
                    const { item } = s;
                    const a = Math.max(start, item.start), b = Math.min(t1, R.end(item));
                    if (b - a < 1 / RATE) {
                        if (s.reader && R.end(item) < start) {
                            await s.reader.close();
                            s.reader = null;
                            s.gone = true;
                        }
                        continue;
                    }
                    if (s.gone) continue;
                    if (!s.reader) s.reader = new ClipSound(item, M.file(item.mediaId));
                    const fa = Math.round((a - item.start) * RATE), fb = Math.max(fa + 1, Math.round((b - item.start) * RATE));
                    const pcm = await s.reader.read(fa, fb);
                    if (signal.aborted) return;
                    if (pcm.silent) continue;
                    const edge = joined(s);
                    const buf = ctx.createBuffer(2, fb - fa, RATE);
                    // 4 ms in and out where a clip starts or ends in the middle of a sound: no click
                    const ramp = Math.round(RATE * 0.004), total = Math.round(R.len(item) * RATE);
                    for (const d of [pcm.l, pcm.r]) {
                        if (!edge.start) for (let i = fa; i < Math.min(ramp, fb); i++) d[i - fa] *= i / ramp;
                        if (!edge.end) for (let i = Math.max(fa, total - ramp); i < fb; i++) d[i - fa] *= Math.max(0, (total - i) / ramp);
                    }
                    buf.copyToChannel(pcm.l, 0);
                    buf.copyToChannel(pcm.r, 1);
                    const node = ctx.createBufferSource(), g = ctx.createGain();
                    node.buffer = buf;
                    const at = Math.max(0, a - start), len = b - a;
                    const points = Math.max(2, Math.ceil(len * 100) + 1);
                    const curve = new Float32Array(points);
                    for (let i = 0; i < points; i++) curve[i] = A.gainAt(item, s.track, Math.min(b - 1e-4, a + (i / (points - 1)) * len), talk);
                    if (curve.every((v) => v === curve[0])) g.gain.value = curve[0];
                    else g.gain.setValueCurveAtTime(curve, at, len);
                    A.chain(ctx, item.voice || 'none', node, g);
                    g.connect(out);
                    node.start(at);
                }
                for (const e of effects) {
                    const secs = Math.min(Studio.SFX[e.name].seconds, e.len || Infinity);
                    if (e.at >= t1 || e.at + secs <= start) continue;
                    const node = ctx.createBufferSource(), g = gainNode(ctx, e.vol);
                    node.buffer = Studio.sfxBuffer(ctx, e.name);
                    node.connect(g);
                    g.connect(out);
                    node.start(Math.max(0, e.at - start), Math.max(0, start - e.at), Math.max(0.001, secs - Math.max(0, start - e.at)));
                }
                const made = await ctx.startRendering();
                const want = Math.round(t1 * RATE) - Math.round(t0 * RATE);
                const piece = new AudioBuffer({ length: Math.max(1, want), numberOfChannels: 2, sampleRate: RATE });
                for (let c = 0; c < 2; c++) {
                    const d = made.getChannelData(c).slice(skip, skip + piece.length);
                    for (let i = 0; i < d.length; i++) d[i] = soften(d[i]);
                    piece.copyToChannel(d, c);
                }
                yield piece;
            }
        } finally {
            for (const s of all) if (s.reader) await s.reader.close();
        }
    };
})();
