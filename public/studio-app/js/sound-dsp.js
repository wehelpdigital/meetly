/*
 * LemonJuice sound editor: the sound maths (window.SoundDSP). No page, no state: plain functions
 * over sound held as { rate, ch: [Float32Array, ...] } ("pcm": one array per channel, at `rate`).
 *
 *   D.pcm(rate, chans, n)           silence
 *   D.slice(pcm, a, b)              samples a..b (a copy)
 *   D.seconds(pcm)                  its length in seconds
 *   D.toBuffer(pcm) / D.fromBuffer  to and from an AudioBuffer
 *   D.peaks(pcm)                    min/max at a few zoom levels, for drawing the wave
 *   D.peak(pcm)                     the loudest sample (0..1+)
 *
 *   D.FX[key].run(pcm, params, ctx) every effect, each resolving with a new pcm:
 *                                   gain, normalize, fadein, fadeout, reverse, speed, pitch, eq,
 *                                   filter, compress, denoise, echo, reverb, voice
 *   D.learnNoise(pcm)               the noise's fingerprint, for denoise
 *
 *   D.GEN[key].make(params, rate)   every maker of a new sound (tone, noise, beeps, countdown,
 *                                   dtmf, sfx presets), each resolving with a new pcm
 *   D.synthNote(ctx, opts)          one synth note, live or offline
 *   D.renderNotes(notes, opts, rate) a played tune as a pcm
 *
 *   D.decodeFile(file, rate, onProgress)   any sound or video file as a pcm at `rate`
 *   D.resample(pcm, rate)
 *   D.wav(pcm)                      a 16-bit WAV Blob
 *   D.encode(pcm, fmt, kbps)        'wav' | 'm4a' (AAC) | 'ogg' (Opus) | 'webm' (Opus) → { blob, ext, mime }
 *   D.canEncode(fmt)                whether this browser can make that kind
 *
 * MP3 is not offered: browsers have no MP3 encoder and LemonJuice adds no library for one.
 * Classic script (no build step), after studio-core.js (Studio.mediabunny).
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const D = window.SoundDSP = {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const dbToGain = (db) => Math.pow(10, db / 20);
    D.dbToGain = dbToGain;
    D.gainToDb = (g) => (g > 0 ? 20 * Math.log10(g) : -Infinity);

    // ------------------------------------------------------------------
    // Sound as arrays
    // ------------------------------------------------------------------

    D.pcm = (rate, chans, n) => ({ rate, ch: Array.from({ length: chans }, () => new Float32Array(Math.max(0, Math.round(n)))) });
    D.frames = (p) => (p.ch[0] ? p.ch[0].length : 0);
    D.seconds = (p) => D.frames(p) / p.rate;
    D.slice = (p, a, b) => {
        a = clamp(Math.round(a), 0, D.frames(p));
        b = clamp(Math.round(b), a, D.frames(p));
        return { rate: p.rate, ch: p.ch.map((c) => c.slice(a, b)) };
    };
    D.copy = (p) => ({ rate: p.rate, ch: p.ch.map((c) => c.slice()) });
    D.stereo = (p) => (p.ch.length >= 2 ? p : { rate: p.rate, ch: [p.ch[0], p.ch[0].slice()] });
    D.mono = (p) => {
        if (p.ch.length === 1) return p;
        const n = D.frames(p), out = new Float32Array(n), k = 1 / p.ch.length;
        for (const c of p.ch) for (let i = 0; i < n; i++) out[i] += c[i] * k;
        return { rate: p.rate, ch: [out] };
    };
    D.concat = (list, rate, chans) => {
        const n = list.reduce((s, p) => s + D.frames(p), 0);
        const out = D.pcm(rate, chans, n);
        let at = 0;
        for (const p of list) {
            for (let c = 0; c < chans; c++) out.ch[c].set(p.ch[Math.min(c, p.ch.length - 1)], at);
            at += D.frames(p);
        }
        return out;
    };

    D.toBuffer = function (p, ctx) {
        const n = Math.max(1, D.frames(p));
        const buf = ctx ? ctx.createBuffer(p.ch.length, n, p.rate) : new AudioBuffer({ length: n, numberOfChannels: p.ch.length, sampleRate: p.rate });
        p.ch.forEach((c, i) => { if (c.length) buf.copyToChannel(c, i); });
        return buf;
    };
    D.fromBuffer = function (buf) {
        const ch = [];
        for (let i = 0; i < buf.numberOfChannels; i++) ch.push(buf.getChannelData(i).slice());
        return { rate: buf.sampleRate, ch };
    };

    D.peak = function (p) {
        let top = 0;
        for (const c of p.ch) for (let i = 0; i < c.length; i++) { const a = c[i] < 0 ? -c[i] : c[i]; if (a > top) top = a; }
        return top;
    };

    /**
     * The wave, ready to draw: for each zoom level, min and max per block of `size` samples
     * (both channels together). Levels: 64, 512, 4096 and 32768 samples a block.
     */
    D.PEAK_SIZES = [64, 512, 4096, 32768];
    D.peaks = function (p) {
        const n = D.frames(p);
        const levels = [];
        let prev = null;
        D.PEAK_SIZES.forEach((size, li) => {
            const blocks = Math.ceil(n / size);
            const lo = new Float32Array(blocks), hi = new Float32Array(blocks);
            if (li === 0) {
                for (let b = 0; b < blocks; b++) {
                    let mn = 0, mx = 0;
                    const end = Math.min(n, (b + 1) * size);
                    for (const c of p.ch) {
                        for (let i = b * size; i < end; i++) {
                            const v = c[i];
                            if (v < mn) mn = v;
                            if (v > mx) mx = v;
                        }
                    }
                    lo[b] = mn;
                    hi[b] = mx;
                }
            } else {
                const k = size / D.PEAK_SIZES[li - 1];
                for (let b = 0; b < blocks; b++) {
                    let mn = 0, mx = 0;
                    const end = Math.min(prev.lo.length, (b + 1) * k);
                    for (let j = b * k; j < end; j++) {
                        if (prev.lo[j] < mn) mn = prev.lo[j];
                        if (prev.hi[j] > mx) mx = prev.hi[j];
                    }
                    lo[b] = mn;
                    hi[b] = mx;
                }
            }
            prev = { size, lo, hi };
            levels.push(prev);
        });
        return levels;
    };

    // ------------------------------------------------------------------
    // Running a sound through Web Audio nodes, offline
    // ------------------------------------------------------------------

    /**
     * build(ctx, input) connects `input` (the sound) through nodes and returns the last node.
     * `rate` changes how fast the source plays (speed); `length` is the result's length in samples.
     */
    async function graph(p, build, opts) {
        opts = opts || {};
        const chans = Math.max(opts.chans || 0, p.ch.length);
        const length = Math.max(1, Math.round(opts.length || D.frames(p)));
        const ctx = new OfflineAudioContext(chans, length, p.rate);
        const src = ctx.createBufferSource();
        src.buffer = D.toBuffer(p, ctx);
        if (opts.playbackRate) src.playbackRate.value = opts.playbackRate;
        const out = build(ctx, src);
        out.connect(ctx.destination);
        src.start(0);
        const rendered = await ctx.startRendering();
        const res = D.fromBuffer(rendered);
        if (res.ch.length > p.ch.length && !opts.chans) res.ch.length = p.ch.length;
        return res;
    }
    D.graph = graph;

    function biquad(ctx, type, freq, gain, q) {
        const f = ctx.createBiquadFilter();
        f.type = type;
        f.frequency.value = freq;
        if (gain !== undefined && gain !== null) f.gain.value = gain;
        if (q !== undefined && q !== null) f.Q.value = q;
        return f;
    }
    function chain(first, nodes) {
        let last = first;
        for (const n of nodes) {
            last.connect(n);
            last = n;
        }
        return last;
    }
    /** A soft clipper (tanh), for the radio's crunch. */
    function shaper(ctx, drive) {
        const ws = ctx.createWaveShaper();
        const n = 2048, curve = new Float32Array(n), k = Math.max(1, drive);
        for (let i = 0; i < n; i++) {
            const x = (i / (n - 1)) * 2 - 1;
            curve[i] = Math.tanh(x * k) / Math.tanh(k);
        }
        ws.curve = curve;
        ws.oversample = '2x';
        return ws;
    }

    /** An impulse response for reverb: decaying noise, a little darker with time. */
    function impulse(ctx, seconds, decay, bright) {
        const rate = ctx.sampleRate, n = Math.round(rate * seconds);
        const buf = ctx.createBuffer(2, n, rate);
        for (let c = 0; c < 2; c++) {
            const d = buf.getChannelData(c);
            let lp = 0, seed = 12345 + c * 777;
            for (let i = 0; i < n; i++) {
                seed = (seed * 1103515245 + 12345) & 0x7fffffff;
                const white = (seed / 0x3fffffff) - 1;
                const t = i / n;
                const k = bright * (1 - t) + 0.08; // the tail loses its highs
                lp += k * (white - lp);
                d[i] = lp * Math.pow(1 - t, decay);
            }
        }
        return buf;
    }

    // ------------------------------------------------------------------
    // FFT (radix 2, in place) for the noise reduction
    // ------------------------------------------------------------------

    function fftTables(n) {
        const rev = new Uint32Array(n);
        const bits = Math.log2(n);
        for (let i = 0; i < n; i++) {
            let r = 0;
            for (let b = 0; b < bits; b++) r |= ((i >> b) & 1) << (bits - 1 - b);
            rev[i] = r;
        }
        const cos = new Float32Array(n / 2), sin = new Float32Array(n / 2);
        for (let i = 0; i < n / 2; i++) {
            cos[i] = Math.cos(-2 * Math.PI * i / n);
            sin[i] = Math.sin(-2 * Math.PI * i / n);
        }
        return { n, rev, cos, sin };
    }
    function fft(t, re, im, inverse) {
        const n = t.n;
        for (let i = 0; i < n; i++) {
            const j = t.rev[i];
            if (j > i) {
                let x = re[i]; re[i] = re[j]; re[j] = x;
                x = im[i]; im[i] = im[j]; im[j] = x;
            }
        }
        for (let size = 2; size <= n; size <<= 1) {
            const half = size >> 1, step = n / size;
            for (let i = 0; i < n; i += size) {
                for (let j = 0, k = 0; j < half; j++, k += step) {
                    const wr = t.cos[k], wi = inverse ? -t.sin[k] : t.sin[k];
                    const a = i + j, b = a + half;
                    const xr = re[b] * wr - im[b] * wi;
                    const xi = re[b] * wi + im[b] * wr;
                    re[b] = re[a] - xr; im[b] = im[a] - xi;
                    re[a] += xr; im[a] += xi;
                }
            }
        }
        if (inverse) for (let i = 0; i < n; i++) { re[i] /= n; im[i] /= n; }
    }
    const NR_N = 2048, NR_HOP = 512;
    let nrTables = null;
    const hann = (n) => { const w = new Float32Array(n); for (let i = 0; i < n; i++) w[i] = 0.5 - 0.5 * Math.cos(2 * Math.PI * i / n); return w; };

    /** The noise's fingerprint: how loud each frequency is, on average, in a quiet stretch. */
    D.learnNoise = function (p) {
        nrTables = nrTables || fftTables(NR_N);
        const x = D.mono(p).ch[0];
        const w = hann(NR_N), mag = new Float32Array(NR_N / 2 + 1);
        const re = new Float32Array(NR_N), im = new Float32Array(NR_N);
        let frames = 0;
        for (let at = 0; at + NR_N <= x.length || frames === 0; at += NR_HOP) {
            for (let i = 0; i < NR_N; i++) { re[i] = (x[at + i] || 0) * w[i]; im[i] = 0; }
            fft(nrTables, re, im, false);
            for (let k = 0; k <= NR_N / 2; k++) mag[k] += Math.hypot(re[k], im[k]);
            frames++;
            if (at + NR_N > x.length) break;
        }
        for (let k = 0; k < mag.length; k++) mag[k] /= frames;
        return { rate: p.rate, mag: Array.from(mag), seconds: D.seconds(p) };
    };

    /** A spectral gate: each frequency below the noise's level (times `sens`) is turned down by `reduce` dB. */
    async function denoise(p, o) {
        if (!o.profile || !o.profile.mag) throw new Error('First select a part that is only noise and press Learn the noise.');
        nrTables = nrTables || fftTables(NR_N);
        const floor = dbToGain(-Math.abs(o.reduce));
        const sens = Math.pow(10, (o.sens === undefined ? 9 : o.sens) / 20);
        const prof = Float32Array.from(o.profile.mag);
        const w = hann(NR_N);
        const out = { rate: p.rate, ch: [] };
        const bins = NR_N / 2 + 1;
        const re = new Float32Array(NR_N), im = new Float32Array(NR_N);
        const gains = new Float32Array(bins), smooth = new Float32Array(bins), prevG = new Float32Array(bins).fill(1), level = new Float32Array(bins);
        const release = Math.exp(-NR_HOP / (p.rate * 0.04)); // gains open at once and close over ~40 ms
        let worked = 0;
        for (const x of p.ch) {
            const n = x.length;
            const y = new Float32Array(n + NR_N), norm = new Float32Array(n + NR_N);
            prevG.fill(1);
            level.fill(0);
            for (let at = -NR_N + NR_HOP; at < n; at += NR_HOP) {
                for (let i = 0; i < NR_N; i++) { const j = at + i; re[i] = (j >= 0 && j < n ? x[j] : 0) * w[i]; im[i] = 0; }
                fft(nrTables, re, im, false);
                for (let k = 0; k < bins; k++) {
                    // each frequency's level over the last few frames: noise only now and then pokes above the line
                    const m = Math.hypot(re[k], im[k]);
                    level[k] = m > level[k] ? 0.5 * level[k] + 0.5 * m : 0.65 * level[k] + 0.35 * m;
                    gains[k] = level[k] > prof[k] * sens ? 1 : floor;
                }
                for (let k = 0; k < bins; k++) { // smooth across neighbouring frequencies, so it doesn't warble
                    let s = 0, c = 0;
                    for (let d = -2; d <= 2; d++) { const kk = k + d; if (kk >= 0 && kk < bins) { s += gains[kk]; c++; } }
                    let g = s / c;
                    g = g >= prevG[k] ? g : Math.max(g, prevG[k] * release);
                    prevG[k] = g;
                    smooth[k] = g;
                }
                for (let k = 0; k < bins; k++) {
                    re[k] *= smooth[k]; im[k] *= smooth[k];
                    if (k > 0 && k < NR_N / 2) { re[NR_N - k] *= smooth[k]; im[NR_N - k] *= smooth[k]; }
                }
                fft(nrTables, re, im, true);
                for (let i = 0; i < NR_N; i++) {
                    const j = at + i;
                    if (j >= 0 && j < n) { y[j] += re[i] * w[i]; norm[j] += w[i] * w[i]; }
                }
                if (++worked % 200 === 0) await Studio.sleep(0);
            }
            const res = new Float32Array(n);
            for (let i = 0; i < n; i++) res[i] = norm[i] > 1e-4 ? y[i] / norm[i] : 0;
            out.ch.push(res);
        }
        return out;
    }

    // ------------------------------------------------------------------
    // Time-stretch (WSOLA) and pitch shift
    // ------------------------------------------------------------------

    /** The sound made `ratio` times as long, keeping its pitch (overlap-add at the best-matching spots). */
    async function stretch(p, ratio) {
        if (Math.abs(ratio - 1) < 1e-3) return D.copy(p);
        const N = 2048, Hs = N / 2, Ha = Hs / ratio, tol = Math.round(N / 4);
        const w = hann(N);
        const guide = D.mono(p).ch[0];
        const n = guide.length;
        const outLen = Math.round(n * ratio);
        const ys = p.ch.map(() => new Float32Array(outLen + N));
        const norm = new Float32Array(outLen + N);
        let prev = 0, k = 0;
        for (;; k++) {
            const outAt = k * Hs;
            if (outAt >= outLen) break;
            const nominal = Math.round(k * Ha);
            let pos = nominal;
            if (k > 0) {
                // the spot near `nominal` that best continues the previous piece
                const want = prev + Hs, len = N / 2;
                let best = -Infinity;
                const lo = Math.max(0, nominal - tol), hi = Math.min(n - 1, nominal + tol);
                for (let c = lo; c <= hi; c += 2) {
                    let s = 0;
                    for (let i = 0; i < len; i += 4) s += (guide[c + i] || 0) * (guide[want + i] || 0);
                    if (s > best) { best = s; pos = c; }
                }
            }
            for (let ci = 0; ci < p.ch.length; ci++) {
                const x = p.ch[ci], y = ys[ci];
                for (let i = 0; i < N; i++) y[outAt + i] += (x[pos + i] || 0) * w[i];
            }
            for (let i = 0; i < N; i++) norm[outAt + i] += w[i];
            prev = pos;
            if (k % 120 === 119) await Studio.sleep(0);
        }
        const ch = ys.map((y) => {
            const r = new Float32Array(outLen);
            for (let i = 0; i < outLen; i++) r[i] = norm[i] > 1e-3 ? y[i] / norm[i] : 0;
            return r;
        });
        return { rate: p.rate, ch };
    }
    D.stretch = stretch;

    /** Faster or slower by `factor`, the pitch going with it (as a tape would). */
    async function resampleBy(p, factor) {
        const length = Math.max(1, Math.round(D.frames(p) / factor));
        return graph(p, (ctx, src) => src, { playbackRate: factor, length });
    }

    /** Higher or lower by `semis` semitones, as long as before. */
    async function pitchShift(p, semis) {
        if (!semis) return D.copy(p);
        const f = Math.pow(2, semis / 12);
        const long = await stretch(p, f);
        const back = await resampleBy(long, f);
        // exactly the old length
        const n = D.frames(p);
        return { rate: p.rate, ch: back.ch.map((c) => { const r = new Float32Array(n); r.set(c.subarray(0, n)); return r; }) };
    }
    D.pitchShift = pitchShift;

    D.resample = async function (p, rate) {
        if (p.rate === rate || !D.frames(p)) return { rate, ch: p.ch };
        const length = Math.max(1, Math.round(D.frames(p) * rate / p.rate));
        const ctx = new OfflineAudioContext(p.ch.length, length, rate);
        const src = ctx.createBufferSource();
        src.buffer = D.toBuffer(p);
        src.connect(ctx.destination);
        src.start(0);
        return D.fromBuffer(await ctx.startRendering());
    };

    // ------------------------------------------------------------------
    // Effects
    // ------------------------------------------------------------------

    const mapCh = (p, fn) => ({ rate: p.rate, ch: p.ch.map((c, i) => fn(c, i)) });

    async function voice(p, kind) {
        switch (kind) {
            case 'chipmunk': return pitchShift(p, 8);
            case 'deep': {
                const low = await pitchShift(p, -5);
                return graph(low, (ctx, src) => chain(src, [biquad(ctx, 'lowshelf', 160, 3), biquad(ctx, 'highshelf', 5000, -3)]));
            }
            case 'robot': {
                // a ring modulator at 50 Hz plus a short metal echo
                const rate = p.rate, d = Math.round(rate * 0.006);
                return mapCh(p, (c) => {
                    const y = new Float32Array(c.length);
                    for (let i = 0; i < c.length; i++) {
                        const ring = c[i] * Math.sin(2 * Math.PI * 50 * i / rate);
                        y[i] = ring * 0.9 + (i >= d ? y[i - d] * 0.45 : 0);
                    }
                    let top = 0;
                    for (let i = 0; i < y.length; i++) top = Math.max(top, Math.abs(y[i]));
                    const k = top > 0.98 ? 0.98 / top : 1;
                    if (k !== 1) for (let i = 0; i < y.length; i++) y[i] *= k;
                    return y;
                });
            }
            case 'radio':
                return graph(p, (ctx, src) => {
                    const comp = ctx.createDynamicsCompressor();
                    comp.threshold.value = -24; comp.ratio.value = 6;
                    const g = ctx.createGain(); g.gain.value = 0.9;
                    return chain(src, [biquad(ctx, 'highpass', 500, null, 0.9), biquad(ctx, 'lowpass', 3500, null, 0.9), biquad(ctx, 'peaking', 1800, 5, 1), shaper(ctx, 3), comp, g]);
                });
            case 'telephone':
                return graph(p, (ctx, src) => chain(src, [biquad(ctx, 'highpass', 300, null, 1), biquad(ctx, 'highpass', 300, null, 1), biquad(ctx, 'lowpass', 3400, null, 1), biquad(ctx, 'lowpass', 3400, null, 1), biquad(ctx, 'peaking', 1500, 4, 1), shaper(ctx, 1.6)]));
            case 'alien': {
                // a wobbling pitch: a delay swept by a slow wave
                const rate = p.rate, base = 0.008 * rate, depth = 0.004 * rate, lfo = 5.5;
                const up = await pitchShift(p, 3);
                return mapCh(up, (c) => {
                    const y = new Float32Array(c.length);
                    for (let i = 0; i < c.length; i++) {
                        const d = base + depth * Math.sin(2 * Math.PI * lfo * i / rate);
                        const j = i - d, j0 = Math.floor(j), f = j - j0;
                        const a = c[j0] || 0, b = c[j0 + 1] || 0;
                        y[i] = a + (b - a) * f;
                    }
                    return y;
                });
            }
            case 'cave':
                return D.FX.echo.run(p, { delay: 0.32, feedback: 0.55, mix: 0.5 });
            default:
                return D.copy(p);
        }
    }

    const EQ_PRESETS = {
        flat: { label: 'Flat', bass: 0, mid: 0, treble: 0 },
        voice: { label: 'Voice clarity', bass: -3, mid: 3, treble: 4, hp: 90 },
        bass: { label: 'Bass boost', bass: 9, mid: 0, treble: 0 },
        treble: { label: 'Treble boost', bass: 0, mid: 0, treble: 7 },
        warm: { label: 'Warm', bass: 4, mid: -1, treble: -3 },
        podcast: { label: 'Podcast', bass: 2, mid: 2, treble: 3, hp: 70 },
        telephone: { label: 'Telephone', bass: -15, mid: 6, treble: -15, hp: 300, lp: 3400 },
        radio: { label: 'Radio', bass: -12, mid: 5, treble: -8, hp: 500, lp: 4000 },
    };
    D.EQ_PRESETS = EQ_PRESETS;

    const REVERBS = {
        room: { label: 'Room', seconds: 0.8, decay: 3.2, bright: 0.55 },
        hall: { label: 'Hall', seconds: 2.4, decay: 2.6, bright: 0.45 },
        plate: { label: 'Plate', seconds: 1.6, decay: 2.2, bright: 0.85 },
        cathedral: { label: 'Cathedral', seconds: 4.5, decay: 2.2, bright: 0.35 },
    };
    D.REVERBS = REVERBS;

    /**
     * Every effect: label, icon, its settings (for the panel), and run(pcm, params) → Promise<pcm>.
     * A setting: [key, label, kind ('range' | 'choice' | 'check'), ...].
     *   range: [key, label, 'range', min, max, step, default, unit]
     *   choice: [key, label, 'choice', { value: label }, default]
     *   check: [key, label, 'check', default]
     * len: true when the result can be longer or shorter than the sound it was given.
     * tail(params): the seconds an effect rings on after the sound ends (echo, reverb): a whole clip gets that
     * much silence added before the effect runs, so the end isn't cut off.
     */
    D.FX = {
        gain: {
            label: 'Volume', icon: 'volume-2', about: 'Make it louder or softer.',
            params: [['db', 'Change', 'range', -24, 24, 0.5, 6, 'dB']],
            run: async (p, o) => { const g = dbToGain(o.db); return mapCh(p, (c) => c.map((v) => v * g)); },
        },
        normalize: {
            label: 'Normalize', icon: 'maximize-2', about: 'Bring the loudest moment to the same level, so sounds match.',
            params: [['peak', 'Loudest moment at', 'range', -12, 0, 0.5, -1, 'dB'], ['dc', 'Centre the wave (remove DC offset)', 'check', true]],
            run: async (p, o) => {
                let q = p;
                if (o.dc) q = mapCh(p, (c) => { let m = 0; for (let i = 0; i < c.length; i++) m += c[i]; m /= c.length || 1; return c.map((v) => v - m); });
                const top = D.peak(q);
                if (!top) return D.copy(q);
                const g = dbToGain(o.peak) / top;
                return mapCh(q, (c) => c.map((v) => v * g));
            },
        },
        fadein: {
            label: 'Fade in', icon: 'volume-1', about: 'Start silent and rise to full volume over the selection.',
            params: [['curve', 'Curve', 'choice', { linear: 'Straight', smooth: 'Smooth', exp: 'Slow then fast' }, 'smooth']],
            run: async (p, o) => mapCh(p, (c) => { const n = c.length; return c.map((v, i) => v * curveAt(i / Math.max(1, n - 1), o.curve)); }),
        },
        fadeout: {
            label: 'Fade out', icon: 'volume-x', about: 'Go down to silence over the selection.',
            params: [['curve', 'Curve', 'choice', { linear: 'Straight', smooth: 'Smooth', exp: 'Fast then slow' }, 'smooth']],
            run: async (p, o) => mapCh(p, (c) => { const n = c.length; return c.map((v, i) => v * curveAt(1 - i / Math.max(1, n - 1), o.curve)); }),
        },
        reverse: {
            label: 'Reverse', icon: 'rewind', about: 'Play it backwards.',
            params: [],
            run: async (p) => mapCh(p, (c) => c.slice().reverse()),
        },
        speed: {
            label: 'Speed', icon: 'gauge', about: 'Faster or slower. Keep the pitch for a natural voice, or let it change like a tape.', len: true,
            params: [['factor', 'Speed', 'range', 0.5, 2, 0.05, 1.25, '×'], ['keep', 'Keep the pitch', 'check', true]],
            run: async (p, o) => (o.keep ? stretch(p, 1 / o.factor) : resampleBy(p, o.factor)),
        },
        pitch: {
            label: 'Pitch', icon: 'music', about: 'Higher or lower, as long as before.',
            params: [['semis', 'Change', 'range', -12, 12, 1, 3, 'semitones']],
            run: async (p, o) => pitchShift(p, o.semis),
        },
        eq: {
            label: 'Equalizer', icon: 'sliders-horizontal', about: 'Bass, middle and treble, or a ready-made sound.',
            params: [['preset', 'Ready-made', 'preset', EQ_PRESETS, 'voice'], ['bass', 'Bass', 'range', -15, 15, 0.5, -3, 'dB'], ['mid', 'Middle', 'range', -15, 15, 0.5, 3, 'dB'], ['treble', 'Treble', 'range', -15, 15, 0.5, 4, 'dB']],
            run: async (p, o) => {
                const pre = EQ_PRESETS[o.preset] || {};
                return graph(p, (ctx, src) => chain(src, [
                    pre.hp ? biquad(ctx, 'highpass', pre.hp, null, 0.8) : null,
                    pre.lp ? biquad(ctx, 'lowpass', pre.lp, null, 0.8) : null,
                    biquad(ctx, 'lowshelf', 140, o.bass),
                    biquad(ctx, 'peaking', 1600, o.mid, 0.8),
                    biquad(ctx, 'highshelf', 5500, o.treble),
                ].filter(Boolean)));
            },
        },
        filter: {
            label: 'Filter', icon: 'waves', about: 'Cut the low rumble (high-pass) or the hiss and highs (low-pass).',
            params: [['type', 'Kind', 'choice', { highpass: 'High-pass (cut the lows)', lowpass: 'Low-pass (cut the highs)', bandpass: 'Band-pass (keep the middle)' }, 'highpass'],
                ['freq', 'Frequency', 'range', 20, 16000, 10, 120, 'Hz', 'log'], ['steep', 'Steeper slope', 'check', false]],
            run: async (p, o) => graph(p, (ctx, src) => chain(src, o.steep ? [biquad(ctx, o.type, o.freq, null, 0.7), biquad(ctx, o.type, o.freq, null, 0.7)] : [biquad(ctx, o.type, o.freq, null, 0.7)])),
        },
        compress: {
            label: 'Compressor', icon: 'activity', about: 'Even out loud and soft parts. The limiter keeps peaks from clipping.',
            params: [['mode', 'Kind', 'choice', { gentle: 'Gentle (voices)', strong: 'Strong (loud and close)', limit: 'Limiter (no clipping)' }, 'gentle'], ['makeup', 'Louder after', 'range', 0, 18, 0.5, 4, 'dB']],
            run: async (p, o) => graph(p, (ctx, src) => {
                const c = ctx.createDynamicsCompressor();
                const set = { gentle: [-24, 12, 3, 0.01, 0.25], strong: [-32, 6, 8, 0.004, 0.2], limit: [-3, 0, 20, 0.001, 0.1] }[o.mode] || [-24, 12, 3, 0.01, 0.25];
                c.threshold.value = set[0]; c.knee.value = set[1]; c.ratio.value = set[2]; c.attack.value = set[3]; c.release.value = set[4];
                const g = ctx.createGain();
                g.gain.value = dbToGain(o.makeup);
                return chain(src, [c, g]);
            }),
        },
        denoise: {
            label: 'Noise reduction', icon: 'ear', about: 'Select a moment that is only noise (hum, fan, hiss), press Learn the noise, then select what to clean.',
            params: [['learn', '', 'learn'], ['reduce', 'Turn the noise down by', 'range', 3, 36, 1, 15, 'dB'], ['sens', 'Sensitivity', 'range', 0, 18, 0.5, 9, 'dB']],
            run: async (p, o) => denoise(p, o),
        },
        echo: {
            label: 'Echo', icon: 'repeat', about: 'Repeats that fade away.',
            tail: (o) => Math.min(8, o.feedback > 0.01 ? o.delay * Math.log(0.001) / Math.log(o.feedback) : o.delay),
            params: [['delay', 'Time between repeats', 'range', 0.05, 1.5, 0.01, 0.3, 's'], ['feedback', 'Repeats', 'range', 0, 0.9, 0.01, 0.45, ''], ['mix', 'Echo level', 'range', 0, 1, 0.01, 0.45, '']],
            run: async (p, o) => graph(p, (ctx, src) => {
                const out = ctx.createGain(), dry = ctx.createGain(), wet = ctx.createGain(), delay = ctx.createDelay(2), fb = ctx.createGain();
                delay.delayTime.value = o.delay; fb.gain.value = o.feedback; wet.gain.value = o.mix; dry.gain.value = 1;
                src.connect(dry); dry.connect(out);
                src.connect(delay); delay.connect(fb); fb.connect(delay); delay.connect(wet); wet.connect(out);
                return out;
            }),
        },
        reverb: {
            label: 'Reverb', icon: 'speaker', about: 'Sound as if it were in a room or a hall.',
            tail: (o) => (REVERBS[o.size] || REVERBS.room).seconds + o.pre,
            params: [['size', 'Place', 'choice', Object.fromEntries(Object.entries(REVERBS).map(([k, v]) => [k, v.label])), 'room'], ['mix', 'How much', 'range', 0, 1, 0.01, 0.3, ''], ['pre', 'Wait before', 'range', 0, 0.12, 0.005, 0.02, 's']],
            run: async (p, o) => graph(p, (ctx, src) => {
                const r = REVERBS[o.size] || REVERBS.room;
                const conv = ctx.createConvolver();
                conv.buffer = impulse(ctx, r.seconds, r.decay, r.bright);
                const out = ctx.createGain(), dry = ctx.createGain(), wet = ctx.createGain(), pre = ctx.createDelay(1);
                pre.delayTime.value = o.pre; dry.gain.value = 1 - o.mix * 0.5; wet.gain.value = o.mix * 0.9;
                src.connect(dry); dry.connect(out);
                src.connect(pre); pre.connect(conv); conv.connect(wet); wet.connect(out);
                return out;
            }, { chans: Math.max(2, p.ch.length) }),
        },
        voice: {
            label: 'Voice changer', icon: 'wand-sparkles', about: 'Fun voices for clips and reactions.',
            params: [['kind', 'Voice', 'choice', { chipmunk: 'Chipmunk', deep: 'Deep', robot: 'Robot', radio: 'Old radio', telephone: 'Telephone', alien: 'Alien', cave: 'Cave echo' }, 'chipmunk']],
            run: async (p, o) => voice(p, o.kind),
        },
    };

    function curveAt(x, curve) {
        x = clamp(x, 0, 1);
        if (curve === 'linear') return x;
        if (curve === 'exp') return x * x * x;
        return Math.sin(x * Math.PI / 2); // smooth: equal power
    }
    D.curveAt = curveAt;

    // ------------------------------------------------------------------
    // Making sounds
    // ------------------------------------------------------------------

    /** A render of build(ctx) (which schedules its own sources into ctx.destination) as a pcm. */
    async function make(seconds, rate, build, chans) {
        const ctx = new OfflineAudioContext(chans || 1, Math.max(1, Math.round(seconds * rate)), rate);
        build(ctx);
        return D.fromBuffer(await ctx.startRendering());
    }
    function env(g, t0, peak, a, hold, r) {
        g.gain.setValueAtTime(0, t0);
        g.gain.linearRampToValueAtTime(peak, t0 + a);
        g.gain.setValueAtTime(peak, t0 + a + hold);
        g.gain.exponentialRampToValueAtTime(0.0001, t0 + a + hold + r);
    }
    function osc(ctx, type, f) {
        const o = ctx.createOscillator();
        o.type = type;
        o.frequency.value = f;
        return o;
    }
    function noiseBuffer(ctx, seconds, color, seed) {
        const n = Math.max(1, Math.round(ctx.sampleRate * seconds));
        const buf = ctx.createBuffer(1, n, ctx.sampleRate);
        const d = buf.getChannelData(0);
        let s = seed || 99991, b0 = 0, b1 = 0, b2 = 0, b3 = 0, b4 = 0, b5 = 0, b6 = 0, last = 0;
        for (let i = 0; i < n; i++) {
            s = (s * 1664525 + 1013904223) >>> 0;
            const white = s / 2147483648 - 1;
            if (color === 'pink') {
                b0 = 0.99886 * b0 + white * 0.0555179; b1 = 0.99332 * b1 + white * 0.0750759; b2 = 0.969 * b2 + white * 0.153852;
                b3 = 0.8665 * b3 + white * 0.3104856; b4 = 0.55 * b4 + white * 0.5329522; b5 = -0.7616 * b5 - white * 0.016898;
                d[i] = (b0 + b1 + b2 + b3 + b4 + b5 + b6 + white * 0.5362) * 0.11;
                b6 = white * 0.115926;
            } else if (color === 'brown') {
                last = (last + 0.02 * white) / 1.02;
                d[i] = last * 3.5;
            } else {
                d[i] = white * 0.9;
            }
        }
        return buf;
    }
    function edgeFade(p, ms) {
        const n = Math.min(Math.round(p.rate * ms / 1000), Math.floor(D.frames(p) / 2));
        for (const c of p.ch) for (let i = 0; i < n; i++) { const g = i / n; c[i] *= g; c[c.length - 1 - i] *= g; }
        return p;
    }

    const DTMF = {
        1: [697, 1209], 2: [697, 1336], 3: [697, 1477], A: [697, 1633], 4: [770, 1209], 5: [770, 1336], 6: [770, 1477], B: [770, 1633],
        7: [852, 1209], 8: [852, 1336], 9: [852, 1477], C: [852, 1633], '*': [941, 1209], 0: [941, 1336], '#': [941, 1477], D: [941, 1633],
    };

    /** The ready-made sound effects: each draws itself into ctx; p = pitch factor, L = length factor. */
    const SFX = {
        whoosh: { label: 'Whoosh', seconds: 0.9, draw(ctx, p, L) {
            const n = ctx.createBufferSource(); n.buffer = noiseBuffer(ctx, 0.9 * L, 'pink', 7);
            const f = biquad(ctx, 'bandpass', 300 * p, null, 1.2), g = ctx.createGain();
            f.frequency.setValueAtTime(250 * p, 0); f.frequency.exponentialRampToValueAtTime(3200 * p, 0.45 * L); f.frequency.exponentialRampToValueAtTime(400 * p, 0.9 * L);
            g.gain.setValueAtTime(0, 0); g.gain.linearRampToValueAtTime(1.6, 0.45 * L); g.gain.linearRampToValueAtTime(0, 0.9 * L);
            chain(n, [f, g, ctx.destination]); n.start(0);
        } },
        ding: { label: 'Ding', seconds: 1.8, draw(ctx, p, L) {
            [[1318, 0.6], [2637, 0.22], [3951, 0.1], [5274, 0.05]].forEach(([f, v]) => {
                const o = osc(ctx, 'sine', f * p), g = ctx.createGain(); env(g, 0, v, 0.004, 0, 1.7 * L); chain(o, [g, ctx.destination]); o.start(0); o.stop(1.8 * L);
            });
        } },
        pop: { label: 'Pop', seconds: 0.18, draw(ctx, p, L) {
            const o = osc(ctx, 'sine', 900 * p), g = ctx.createGain();
            o.frequency.setValueAtTime(900 * p, 0); o.frequency.exponentialRampToValueAtTime(140 * p, 0.07 * L);
            env(g, 0, 0.95, 0.002, 0.01, 0.15 * L); chain(o, [g, ctx.destination]); o.start(0); o.stop(0.18 * L);
        } },
        alarm: { label: 'Alarm', seconds: 2, draw(ctx, p, L) {
            const o = osc(ctx, 'square', 880 * p), g = ctx.createGain(), lp = biquad(ctx, 'lowpass', 3000);
            for (let t = 0, i = 0; t < 2 * L; t += 0.25 * L, i++) o.frequency.setValueAtTime((i % 2 ? 660 : 880) * p, t);
            g.gain.value = 0.35; chain(o, [lp, g, ctx.destination]); o.start(0); o.stop(2 * L);
        } },
        laser: { label: 'Laser', seconds: 0.4, draw(ctx, p, L) {
            const o = osc(ctx, 'sawtooth', 2200 * p), g = ctx.createGain(), lp = biquad(ctx, 'lowpass', 5000);
            o.frequency.setValueAtTime(2200 * p, 0); o.frequency.exponentialRampToValueAtTime(180 * p, 0.35 * L);
            env(g, 0, 0.5, 0.002, 0.05, 0.33 * L); chain(o, [lp, g, ctx.destination]); o.start(0); o.stop(0.4 * L);
        } },
        coin: { label: 'Coin', seconds: 0.5, draw(ctx, p, L) {
            const o = osc(ctx, 'square', 988 * p), g = ctx.createGain();
            o.frequency.setValueAtTime(988 * p, 0); o.frequency.setValueAtTime(1319 * p, 0.08 * L);
            g.gain.setValueAtTime(0.3, 0); g.gain.setValueAtTime(0.3, 0.08 * L); g.gain.exponentialRampToValueAtTime(0.0001, 0.5 * L);
            chain(o, [g, ctx.destination]); o.start(0); o.stop(0.5 * L);
        } },
        powerup: { label: 'Power up', seconds: 0.8, draw(ctx, p, L) {
            const o = osc(ctx, 'square', 200 * p), g = ctx.createGain(), v = osc(ctx, 'sine', 18), vg = ctx.createGain();
            o.frequency.setValueAtTime(200 * p, 0); o.frequency.exponentialRampToValueAtTime(1400 * p, 0.7 * L);
            vg.gain.value = 40 * p; v.connect(vg); vg.connect(o.frequency);
            env(g, 0, 0.28, 0.01, 0.6 * L, 0.18 * L); chain(o, [g, ctx.destination]); o.start(0); v.start(0); o.stop(0.8 * L); v.stop(0.8 * L);
        } },
        boing: { label: 'Boing', seconds: 0.9, draw(ctx, p, L) {
            const o = osc(ctx, 'sine', 150 * p), g = ctx.createGain(), v = osc(ctx, 'sine', 12), vg = ctx.createGain();
            o.frequency.setValueAtTime(140 * p, 0); o.frequency.exponentialRampToValueAtTime(520 * p, 0.12 * L); o.frequency.exponentialRampToValueAtTime(260 * p, 0.85 * L);
            vg.gain.setValueAtTime(60 * p, 0); vg.gain.exponentialRampToValueAtTime(2, 0.85 * L); v.connect(vg); vg.connect(o.frequency);
            env(g, 0, 0.8, 0.005, 0.05, 0.8 * L); chain(o, [g, ctx.destination]); o.start(0); v.start(0); o.stop(0.9 * L); v.stop(0.9 * L);
        } },
        click: { label: 'Click', seconds: 0.03, draw(ctx, p) {
            const n = ctx.createBufferSource(); n.buffer = noiseBuffer(ctx, 0.03, 'white', 3);
            const f = biquad(ctx, 'bandpass', 2500 * p, null, 2), g = ctx.createGain(); env(g, 0, 1, 0.0005, 0.002, 0.02);
            chain(n, [f, g, ctx.destination]); n.start(0);
        } },
        siren: { label: 'Siren', seconds: 3, draw(ctx, p, L) {
            const o = osc(ctx, 'sine', 600 * p), g = ctx.createGain();
            for (let t = 0, up = true; t < 3 * L; t += 0.75 * L, up = !up) o.frequency.linearRampToValueAtTime((up ? 1250 : 600) * p, t + 0.75 * L);
            g.gain.setValueAtTime(0, 0); g.gain.linearRampToValueAtTime(0.5, 0.05); g.gain.setValueAtTime(0.5, 2.9 * L); g.gain.linearRampToValueAtTime(0, 3 * L);
            chain(o, [g, ctx.destination]); o.start(0); o.stop(3 * L);
        } },
        heartbeat: { label: 'Heartbeat', seconds: 1.1, draw(ctx, p, L) {
            [0, 0.28 * L].forEach((t0, i) => {
                const o = osc(ctx, 'sine', 70 * p), g = ctx.createGain();
                o.frequency.setValueAtTime(90 * p, t0); o.frequency.exponentialRampToValueAtTime(45 * p, t0 + 0.12);
                env(g, t0, i ? 0.7 : 1, 0.005, 0.02, 0.18); chain(o, [g, ctx.destination]); o.start(t0); o.stop(t0 + 0.3);
            });
        } },
        riser: { label: 'Riser', seconds: 2.5, draw(ctx, p, L) {
            const n = ctx.createBufferSource(); n.buffer = noiseBuffer(ctx, 2.5 * L, 'white', 11);
            const f = biquad(ctx, 'bandpass', 200 * p, null, 3), g = ctx.createGain();
            f.frequency.setValueAtTime(200 * p, 0); f.frequency.exponentialRampToValueAtTime(6000 * p, 2.4 * L);
            g.gain.setValueAtTime(0.05, 0); g.gain.exponentialRampToValueAtTime(1.4, 2.4 * L); g.gain.linearRampToValueAtTime(0, 2.5 * L);
            chain(n, [f, g, ctx.destination]); n.start(0);
        } },
        drop: { label: 'Swoosh down', seconds: 1, draw(ctx, p, L) {
            const n = ctx.createBufferSource(); n.buffer = noiseBuffer(ctx, 1 * L, 'pink', 5);
            const f = biquad(ctx, 'lowpass', 8000 * p, null, 4), g = ctx.createGain();
            f.frequency.setValueAtTime(8000 * p, 0); f.frequency.exponentialRampToValueAtTime(150 * p, 0.95 * L);
            g.gain.setValueAtTime(0, 0); g.gain.linearRampToValueAtTime(1.3, 0.1 * L); g.gain.linearRampToValueAtTime(0, 1 * L);
            chain(n, [f, g, ctx.destination]); n.start(0);
        } },
        bubble: { label: 'Bubble', seconds: 0.15, draw(ctx, p, L) {
            const o = osc(ctx, 'sine', 300 * p), g = ctx.createGain();
            o.frequency.setValueAtTime(300 * p, 0); o.frequency.exponentialRampToValueAtTime(1100 * p, 0.1 * L);
            env(g, 0, 0.7, 0.003, 0.02, 0.12 * L); chain(o, [g, ctx.destination]); o.start(0); o.stop(0.15 * L);
        } },
        bell: { label: 'Doorbell', seconds: 1.8, draw(ctx, p, L) {
            [[659, 0], [523, 0.45 * L]].forEach(([f, t0]) => {
                [[1, 0.5], [2.76, 0.12], [5.4, 0.05]].forEach(([h, v]) => {
                    const o = osc(ctx, 'sine', f * h * p), g = ctx.createGain(); env(g, t0, v, 0.004, 0, 1.2 * L); chain(o, [g, ctx.destination]); o.start(t0); o.stop(t0 + 1.3 * L);
                });
            });
        } },
        zap: { label: 'Zap', seconds: 0.35, draw(ctx, p, L) {
            const o = osc(ctx, 'square', 120 * p), g = ctx.createGain(), m = osc(ctx, 'square', 60), mg = ctx.createGain();
            mg.gain.value = 600 * p; m.connect(mg); mg.connect(o.frequency);
            o.frequency.setValueAtTime(1600 * p, 0); o.frequency.exponentialRampToValueAtTime(80 * p, 0.3 * L);
            env(g, 0, 0.3, 0.001, 0.05, 0.28 * L); chain(o, [biquad(ctx, 'lowpass', 4000), g, ctx.destination]); o.start(0); m.start(0); o.stop(0.35 * L); m.stop(0.35 * L);
        } },
    };
    D.SFX_PRESETS = SFX;

    /**
     * Every maker of a new sound: label, icon, settings (as for effects), make(params, rate) → Promise<pcm>.
     */
    D.GEN = {
        tone: {
            label: 'Tone', icon: 'activity', about: 'A steady note, or a sweep from one pitch to another.',
            params: [['wave', 'Wave', 'choice', { sine: 'Sine (soft)', square: 'Square (buzzy)', sawtooth: 'Saw (bright)', triangle: 'Triangle (mellow)' }, 'sine'],
                ['freq', 'Pitch', 'range', 20, 8000, 1, 440, 'Hz', 'log'], ['sweep', 'Sweep to another pitch', 'check', false], ['freq2', 'Sweep to', 'range', 20, 8000, 1, 880, 'Hz', 'log'],
                ['secs', 'Length', 'range', 0.1, 30, 0.1, 2, 's'], ['vol', 'Volume', 'range', -40, 0, 1, -8, 'dB']],
            make: (o, rate) => make(o.secs, rate, (ctx) => {
                const v = osc(ctx, o.wave, o.freq), g = ctx.createGain();
                if (o.sweep) v.frequency.exponentialRampToValueAtTime(Math.max(20, o.freq2), o.secs);
                g.gain.value = dbToGain(o.vol);
                chain(v, [g, ctx.destination]); v.start(0);
            }).then((p) => edgeFade(p, 6)),
        },
        noise: {
            label: 'Noise', icon: 'waves', about: 'White is hiss, pink is softer (like rain), brown is a deep rumble (like a waterfall).',
            params: [['color', 'Kind', 'choice', { white: 'White', pink: 'Pink', brown: 'Brown' }, 'pink'], ['secs', 'Length', 'range', 0.1, 60, 0.1, 5, 's'], ['vol', 'Volume', 'range', -40, 0, 1, -12, 'dB']],
            make: (o, rate) => make(o.secs, rate, (ctx) => {
                const n = ctx.createBufferSource(), g = ctx.createGain();
                n.buffer = noiseBuffer(ctx, o.secs, o.color, 4242);
                g.gain.value = dbToGain(o.vol);
                chain(n, [g, ctx.destination]); n.start(0);
            }).then((p) => edgeFade(p, 20)),
        },
        beeps: {
            label: 'Beeps', icon: 'bell', about: 'A row of beeps, like a timer or a censor bleep.',
            params: [['count', 'How many', 'range', 1, 20, 1, 3, ''], ['each', 'Each beep', 'range', 0.03, 2, 0.01, 0.15, 's'], ['gap', 'Gap', 'range', 0, 2, 0.01, 0.15, 's'],
                ['freq', 'Pitch', 'range', 200, 4000, 10, 1000, 'Hz', 'log'], ['vol', 'Volume', 'range', -40, 0, 1, -8, 'dB']],
            make: (o, rate) => make(o.count * (o.each + o.gap), rate, (ctx) => {
                for (let i = 0; i < o.count; i++) {
                    const t0 = i * (o.each + o.gap), v = osc(ctx, 'sine', o.freq), g = ctx.createGain();
                    g.gain.setValueAtTime(0, t0); g.gain.linearRampToValueAtTime(dbToGain(o.vol), t0 + 0.004);
                    g.gain.setValueAtTime(dbToGain(o.vol), t0 + o.each - 0.004); g.gain.linearRampToValueAtTime(0, t0 + o.each);
                    chain(v, [g, ctx.destination]); v.start(t0); v.stop(t0 + o.each);
                }
            }),
        },
        countdown: {
            label: 'Countdown', icon: 'timer', about: 'Ticks every second, then a long high beep.',
            params: [['from', 'Count from', 'range', 1, 10, 1, 3, ''], ['vol', 'Volume', 'range', -40, 0, 1, -6, 'dB']],
            make: (o, rate) => make(o.from + 0.9, rate, (ctx) => {
                const v = dbToGain(o.vol);
                for (let i = 0; i <= o.from; i++) {
                    const last = i === o.from, t0 = i, len = last ? 0.8 : 0.14;
                    const s = osc(ctx, 'sine', last ? 1760 : 880), g = ctx.createGain();
                    g.gain.setValueAtTime(0, t0); g.gain.linearRampToValueAtTime(v, t0 + 0.004); g.gain.setValueAtTime(v, t0 + len - 0.03); g.gain.linearRampToValueAtTime(0, t0 + len);
                    chain(s, [g, ctx.destination]); s.start(t0); s.stop(t0 + len);
                }
            }),
        },
        dtmf: {
            label: 'Phone tones', icon: 'hash', about: 'The tones of a phone keypad (DTMF). Type the numbers to dial.',
            params: [['digits', 'Numbers', 'text', '09171234567'], ['each', 'Each tone', 'range', 0.05, 0.5, 0.01, 0.12, 's'], ['gap', 'Gap', 'range', 0.03, 0.5, 0.01, 0.08, 's'], ['vol', 'Volume', 'range', -40, 0, 1, -8, 'dB']],
            make: (o, rate) => {
                const keys = String(o.digits || '').toUpperCase().split('').filter((k) => DTMF[k]);
                if (!keys.length) return Promise.reject(new Error('Type the numbers to dial (0–9, * and #).'));
                return make(keys.length * (o.each + o.gap), rate, (ctx) => {
                    keys.forEach((k, i) => {
                        const t0 = i * (o.each + o.gap);
                        DTMF[k].forEach((f) => {
                            const s = osc(ctx, 'sine', f), g = ctx.createGain(), v = dbToGain(o.vol) * 0.5;
                            g.gain.setValueAtTime(0, t0); g.gain.linearRampToValueAtTime(v, t0 + 0.003); g.gain.setValueAtTime(v, t0 + o.each - 0.003); g.gain.linearRampToValueAtTime(0, t0 + o.each);
                            chain(s, [g, ctx.destination]); s.start(t0); s.stop(t0 + o.each);
                        });
                    });
                });
            },
        },
        sfx: {
            label: 'Sound effects', icon: 'sparkles', about: 'Ready-made effects to shape with pitch and length.',
            params: [['preset', 'Effect', 'sfx', SFX, 'whoosh'], ['pitch', 'Pitch', 'range', 0.5, 2, 0.01, 1, '×'], ['len', 'Length', 'range', 0.5, 3, 0.05, 1, '×'], ['vol', 'Volume', 'range', -30, 6, 1, 0, 'dB']],
            make: async (o, rate) => {
                const s = SFX[o.preset] || SFX.whoosh;
                const p = await make(s.seconds * (o.preset === 'click' ? 1 : o.len) + 0.02, rate, (ctx) => s.draw(ctx, o.pitch, o.len));
                const g = dbToGain(o.vol);
                return edgeFade(mapCh(p, (c) => c.map((v) => v * g)), 2);
            },
        },
    };

    // ------------------------------------------------------------------
    // The synth
    // ------------------------------------------------------------------

    D.SYNTH_PRESETS = {
        piano: { label: 'Soft keys', wave: 'triangle', a: 0.005, d: 0.4, s: 0.25, r: 0.35, cut: 3500 },
        organ: { label: 'Organ', wave: 'square', a: 0.01, d: 0.05, s: 0.8, r: 0.08, cut: 2200 },
        pluck: { label: 'Pluck', wave: 'sawtooth', a: 0.002, d: 0.18, s: 0, r: 0.12, cut: 2600 },
        pad: { label: 'Pad', wave: 'sawtooth', a: 0.45, d: 0.6, s: 0.7, r: 1.2, cut: 1400 },
        bass: { label: 'Bass', wave: 'square', a: 0.004, d: 0.2, s: 0.5, r: 0.1, cut: 700 },
        chip: { label: '8-bit', wave: 'square', a: 0.001, d: 0.05, s: 0.6, r: 0.03, cut: 12000 },
        flute: { label: 'Flute', wave: 'sine', a: 0.06, d: 0.2, s: 0.75, r: 0.2, cut: 6000 },
    };
    const midiHz = (m) => 440 * Math.pow(2, (m - 69) / 12);
    D.midiHz = midiHz;

    /** One note into `out` (or ctx.destination) at time t0, held for `dur` (null: until note.off(t) is called). */
    D.synthNote = function (ctx, o, midi, t0, dur, out) {
        const o1 = osc(ctx, o.wave, midiHz(midi));
        const f = biquad(ctx, 'lowpass', o.cut, null, 0.7), g = ctx.createGain();
        const vol = dbToGain(o.vol === undefined ? -6 : o.vol) * 0.6;
        g.gain.setValueAtTime(0, t0);
        g.gain.linearRampToValueAtTime(vol, t0 + o.a);
        g.gain.linearRampToValueAtTime(Math.max(0.0001, vol * o.s), t0 + o.a + o.d);
        chain(o1, [f, g, out || ctx.destination]);
        o1.start(t0);
        const off = (t) => {
            const level = o.s > 0 ? vol * o.s : 0.0001;
            g.gain.cancelScheduledValues(t);
            g.gain.setValueAtTime(t < t0 + o.a + o.d ? Math.max(0.0001, g.gain.value) : level, t);
            g.gain.exponentialRampToValueAtTime(0.0001, t + o.r + 0.01);
            o1.stop(t + o.r + 0.05);
        };
        if (dur !== null && dur !== undefined) off(t0 + Math.max(dur, o.a + 0.01));
        return { off };
    };

    /** A played tune ([{ midi, at, dur }], seconds) as a pcm. */
    D.renderNotes = function (notes, o, rate) {
        const end = notes.reduce((m, n) => Math.max(m, n.at + n.dur + o.r + 0.1), 0.2);
        return make(end, rate, (ctx) => notes.forEach((n) => D.synthNote(ctx, o, n.midi, n.at, n.dur)));
    };

    // ------------------------------------------------------------------
    // Files in
    // ------------------------------------------------------------------

    const readOf = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);
    D.MAX_SECONDS = 30 * 60;
    D.MONO_AFTER = 10 * 60;

    /**
     * Any sound or video file as a pcm at `rate`. Long files (over 10 minutes) come as one channel to save
     * memory; at most half an hour is taken. Resolves { pcm, cut: true when only the first half hour was taken }.
     */
    D.decodeFile = async function (file, rate, onProgress) {
        let res = null;
        try {
            res = await viaMediabunny(file, onProgress);
        } catch (e) {
            if (e && e.noSound) throw e;
            res = null;
        }
        if (!res) res = await viaWebAudio(file);
        let pcm = res.pcm;
        if (pcm.rate !== rate) pcm = await D.resample(pcm, rate);
        return { pcm, cut: res.cut };
    };

    async function viaMediabunny(file, onProgress) {
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.BlobSource(file), formats: MB.ALL_FORMATS });
        try {
            const at = await input.getPrimaryAudioTrack();
            if (!at) throw Object.assign(new Error('“' + file.name + '” has no sound in it.'), { noSound: true });
            if (!(await at.canDecode())) return null;
            const srcRate = await readOf(at, 'getSampleRate', 'sampleRate');
            const srcCh = await readOf(at, 'getNumberOfChannels', 'numberOfChannels');
            const duration = (await input.computeDuration()) || 0;
            const chans = duration > D.MONO_AFTER || srcCh < 2 ? 1 : 2;
            const most = Math.round(srcRate * D.MAX_SECONDS);
            const parts = Array.from({ length: chans }, () => []);
            let total = 0, cut = false, rested = performance.now();
            for await (const s of new MB.AudioSampleSink(at).samples()) {
                try {
                    let n = s.numberOfFrames;
                    if (total + n > most) { n = most - total; cut = true; }
                    if (n <= 0) { cut = true; break; }
                    const l = new Float32Array(s.numberOfFrames);
                    s.copyTo(l, { planeIndex: 0, format: 'f32-planar' });
                    if (chans === 1 && s.numberOfChannels > 1) {
                        const r = new Float32Array(s.numberOfFrames);
                        s.copyTo(r, { planeIndex: 1, format: 'f32-planar' });
                        for (let i = 0; i < l.length; i++) l[i] = (l[i] + r[i]) * 0.5;
                        parts[0].push(l.subarray(0, n));
                    } else if (chans === 2) {
                        const r = new Float32Array(s.numberOfFrames);
                        s.copyTo(r, { planeIndex: Math.min(1, s.numberOfChannels - 1), format: 'f32-planar' });
                        parts[0].push(l.subarray(0, n));
                        parts[1].push(r.subarray(0, n));
                    } else {
                        parts[0].push(l.subarray(0, n));
                    }
                    total += n;
                } finally {
                    s.close();
                }
                if (cut) break;
                if (performance.now() - rested > 30) {
                    if (onProgress && duration) onProgress(Math.min(1, total / srcRate / Math.min(duration, D.MAX_SECONDS)));
                    await Studio.sleep(0);
                    rested = performance.now();
                }
            }
            if (!total) return null;
            const ch = parts.map((list) => {
                const out = new Float32Array(total);
                let o = 0;
                for (const a of list) { out.set(a, o); o += a.length; }
                return out;
            });
            return { pcm: { rate: srcRate, ch }, cut };
        } finally {
            if (input.dispose) input.dispose();
        }
    }

    async function viaWebAudio(file) {
        const bytes = await file.arrayBuffer();
        const ctx = new OfflineAudioContext(1, 1, 48000);
        let buf;
        try {
            buf = await ctx.decodeAudioData(bytes);
        } catch (e) {
            throw new Error('“' + file.name + '” could not be opened. Use a sound file (WAV, MP3, M4A, Ogg, FLAC) or a video with sound.');
        }
        let pcm = D.fromBuffer(buf);
        let cut = false;
        if (D.seconds(pcm) > D.MAX_SECONDS) { pcm = D.slice(pcm, 0, D.MAX_SECONDS * pcm.rate); cut = true; }
        if (D.seconds(pcm) > D.MONO_AFTER) pcm = D.mono(pcm);
        if (pcm.ch.length > 2) pcm = { rate: pcm.rate, ch: pcm.ch.slice(0, 2) };
        return { pcm, cut };
    }

    // ------------------------------------------------------------------
    // Files out
    // ------------------------------------------------------------------

    D.wav = function (p) {
        const n = D.frames(p), chans = p.ch.length, bytes = 44 + n * chans * 2;
        const out = new DataView(new ArrayBuffer(bytes));
        const str = (o, s) => { for (let i = 0; i < s.length; i++) out.setUint8(o + i, s.charCodeAt(i)); };
        str(0, 'RIFF'); out.setUint32(4, bytes - 8, true); str(8, 'WAVE'); str(12, 'fmt ');
        out.setUint32(16, 16, true); out.setUint16(20, 1, true); out.setUint16(22, chans, true);
        out.setUint32(24, p.rate, true); out.setUint32(28, p.rate * chans * 2, true); out.setUint16(32, chans * 2, true); out.setUint16(34, 16, true);
        str(36, 'data'); out.setUint32(40, n * chans * 2, true);
        let o = 44;
        for (let i = 0; i < n; i++) {
            for (let c = 0; c < chans; c++) {
                const v = Math.max(-1, Math.min(1, p.ch[c][i]));
                out.setInt16(o, v < 0 ? v * 0x8000 : v * 0x7fff, true);
                o += 2;
            }
        }
        return new Blob([out.buffer], { type: 'audio/wav' });
    };

    D.FORMATS = {
        wav: { label: 'WAV', ext: 'wav', mime: 'audio/wav', about: 'Full quality, big file. Opens anywhere.' },
        m4a: { label: 'M4A', ext: 'm4a', mime: 'audio/mp4', about: 'Small, good quality (AAC). Phones, Macs, video editors.' },
        ogg: { label: 'Ogg', ext: 'ogg', mime: 'audio/ogg', about: 'Small, very good quality (Opus). Web and Android.' },
        webm: { label: 'WebM', ext: 'webm', mime: 'audio/webm', about: 'Small (Opus), for websites.' },
    };

    let aacReady = null;
    async function canAac(MB, chans, rate) {
        if (await MB.canEncodeAudio('aac', { numberOfChannels: chans, sampleRate: rate })) return true;
        if (!aacReady) {
            aacReady = import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => { m.registerAacEncoder(); return true; }).catch(() => false);
        }
        return aacReady;
    }

    D.canEncode = async function (fmt) {
        if (fmt === 'wav') return true;
        if (typeof window.AudioEncoder !== 'function' && fmt !== 'm4a') return false;
        try {
            const MB = await Studio.mediabunny();
            if (fmt === 'm4a') return await canAac(MB, 2, 48000);
            return await MB.canEncodeAudio('opus', { numberOfChannels: 2, sampleRate: 48000 });
        } catch (e) {
            return false;
        }
    };

    /** The sound as a file of kind `fmt`, `kbps` for the small kinds. Resolves { blob, ext, mime }. */
    D.encode = async function (p, fmt, kbps, onProgress) {
        const F = D.FORMATS[fmt] || D.FORMATS.wav;
        if (fmt === 'wav') return { blob: D.wav(p), ext: F.ext, mime: F.mime };
        const MB = await Studio.mediabunny();
        const chans = p.ch.length;
        let rate = p.rate;
        if (fmt !== 'm4a' && rate !== 48000) { p = await D.resample(p, 48000); rate = 48000; } // Opus works at 48 kHz
        const codec = fmt === 'm4a' ? 'aac' : 'opus';
        if (codec === 'aac' ? !(await canAac(MB, chans, rate)) : !(await MB.canEncodeAudio('opus', { numberOfChannels: chans, sampleRate: rate }))) {
            throw new Error('This browser can’t make ' + F.label + ' files. Choose WAV, or use Chrome or Edge.');
        }
        const format = fmt === 'm4a' ? new MB.Mp4OutputFormat({ fastStart: 'in-memory' }) : fmt === 'ogg' ? new MB.OggOutputFormat() : new MB.WebMOutputFormat();
        const output = new MB.Output({ format, target: new MB.BufferTarget() });
        const src = new MB.AudioBufferSource({ codec, bitrate: Math.round((kbps || 160) * 1000) });
        output.addAudioTrack(src);
        await output.start();
        const n = D.frames(p), step = rate * 5;
        for (let at = 0; at < n; at += step) {
            const piece = D.slice(p, at, Math.min(n, at + step));
            await src.add(D.toBuffer(piece));
            if (onProgress) onProgress(Math.min(1, (at + step) / n));
        }
        await output.finalize();
        return { blob: new Blob([output.target.buffer], { type: F.mime }), ext: F.ext, mime: F.mime };
    };
})();
