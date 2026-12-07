/*
 * Meetly meeting room (ported from DS AXIS Meet): the meeting soundboard (window.Meet.SFX).
 *
 *   Meet.SFX                     every sound, in panel order:
 *                                { key: { label, icon, group: 'react'|'show'|'game'|'fun', seconds } }
 *   Meet.SFX_GROUPS              the panel headings for those groups
 *   Meet.sfxBuffer(ctx, key)     the sound as a stereo AudioBuffer at ctx.sampleRate
 *                                (cached per key and rate; null for an unknown key)
 *   Meet.sfxSamples(key, rate)   the same sound as { left, right } Float32Arrays
 *   Meet.sfxPrewarm(ctx)         renders every sound in idle time, so the first press never stalls
 *
 * The host's clapping button and friends: played live and mixed into the recording.
 * Everything is synthesised with plain math into Float32Arrays (no file, no network,
 * no licence). The noise is seeded per sound, so every play sounds exactly the same.
 * Each sound is normalised to about -1 dBFS peak with short fades at both ends.
 *
 * Classic script (no build step).
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};

    Meet.SFX_GROUPS = { react: 'Reactions', show: 'Show', game: 'Game', fun: 'Fun' };

    Meet.SFX = {
        applause: { label: 'Applause', icon: '👏', group: 'react', seconds: 4.0 },
        claps: { label: 'Small claps', icon: '🙌', group: 'react', seconds: 2.0 },
        cheer: { label: 'Cheer', icon: '🥳', group: 'react', seconds: 3.2 },
        wow: { label: 'Wow', icon: '😮', group: 'react', seconds: 1.8 },
        aww: { label: 'Aww', icon: '🥺', group: 'react', seconds: 1.8 },

        drumroll: { label: 'Drumroll', icon: '🥁', group: 'show', seconds: 3.2 },
        rimshot: { label: 'Ba-dum-tss', icon: '🤣', group: 'show', seconds: 1.6 },
        tada: { label: 'Ta-da!', icon: '🎉', group: 'show', seconds: 2.2 },
        fanfare: { label: 'Fanfare', icon: '🎺', group: 'show', seconds: 1.8 },
        gong: { label: 'Gong', icon: '🔔', group: 'show', seconds: 4.2 },
        bell: { label: 'Boxing bell', icon: '🥊', group: 'show', seconds: 2.2 },
        suspense: { label: 'Suspense', icon: '😬', group: 'show', seconds: 3.2 },
        whoosh: { label: 'Whoosh', icon: '💨', group: 'show', seconds: 0.9 },
        sparkle: { label: 'Sparkle', icon: '✨', group: 'show', seconds: 1.8 },

        correct: { label: 'Correct', icon: '✅', group: 'game', seconds: 1.1 },
        wrong: { label: 'Wrong', icon: '❌', group: 'game', seconds: 0.8 },
        levelup: { label: 'Level up', icon: '🆙', group: 'game', seconds: 1.3 },
        coin: { label: 'Coin', icon: '🪙', group: 'game', seconds: 0.7 },
        countdown: { label: 'Countdown', icon: '⏱️', group: 'game', seconds: 4.6 },
        timesup: { label: "Time's up", icon: '⏰', group: 'game', seconds: 2.1 },

        airhorn: { label: 'Air horn', icon: '📯', group: 'fun', seconds: 1.6 },
        sadtrombone: { label: 'Sad trombone', icon: '😢', group: 'fun', seconds: 2.9 },
        boing: { label: 'Boing', icon: '🦘', group: 'fun', seconds: 0.9 },
        crickets: { label: 'Crickets', icon: '🦗', group: 'fun', seconds: 3.2 },
        cashregister: { label: 'Cha-ching', icon: '💰', group: 'fun', seconds: 1.4 },
        recordscratch: { label: 'Record scratch', icon: '💿', group: 'fun', seconds: 0.75 },
        kiss: { label: 'Kiss', icon: '😘', group: 'fun', seconds: 0.45 },
        heartbeat: { label: 'Heartbeat', icon: '💓', group: 'fun', seconds: 1.6 },
    };

    const TAU = Math.PI * 2;
    const PEAK = 0.891; // -1 dBFS
    const own = (obj, key) => Object.prototype.hasOwnProperty.call(obj, key);

    // ------------------------------------------------------------------
    // Small maths
    // ------------------------------------------------------------------

    /** mulberry32: a tiny seeded random source, 0 … 1. */
    function seeded(seed) {
        let a = seed >>> 0;
        return function () {
            a = (a + 0x6D2B79F5) | 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    function hashKey(text) {
        let h = 2166136261;
        for (let i = 0; i < text.length; i++) {
            h ^= text.charCodeAt(i);
            h = Math.imul(h, 16777619);
        }
        return h >>> 0;
    }

    const clamp = (v, a, b) => (v < a ? a : v > b ? b : v);
    const smooth = (u) => {
        u = clamp(u, 0, 1);
        return u * u * (3 - 2 * u);
    };
    const lerp = (a, b, u) => a + (b - a) * u;
    const cents = (c) => Math.pow(2, c / 1200);

    /** Equal-power pan, -1 (left) … 1 (right). */
    function panLR(p) {
        const a = (clamp(p, -1, 1) + 1) * Math.PI / 4;
        return [Math.cos(a), Math.sin(a)];
    }

    /** PolyBLEP: takes the aliasing edge off a naive saw or pulse. */
    function blep(t, dt) {
        if (t < dt) {
            t /= dt;
            return t + t - t * t - 1;
        }
        if (t > 1 - dt) {
            t = (t - 1) / dt;
            return t * t + t + t + 1;
        }
        return 0;
    }

    /** Interpolated value of [[u, value], ...] key points (smoothstep between them). */
    function keyed(points, u) {
        if (u <= points[0][0]) return points[0][1];
        for (let i = 1; i < points.length; i++) {
            if (u <= points[i][0]) {
                const a = points[i - 1], b = points[i];
                return lerp(a[1], b[1], smooth((u - a[0]) / (b[0] - a[0])));
            }
        }
        return points[points.length - 1][1];
    }

    /** The same for vowel formant triples. */
    function vowelPath(points) {
        return function (u) {
            if (u <= points[0][0]) return points[0][1];
            for (let i = 1; i < points.length; i++) {
                if (u <= points[i][0]) {
                    const a = points[i - 1], b = points[i];
                    const k = smooth((u - a[0]) / (b[0] - a[0]));
                    return [lerp(a[1][0], b[1][0], k), lerp(a[1][1], b[1][1], k), lerp(a[1][2], b[1][2], k)];
                }
            }
            return points[points.length - 1][1];
        };
    }

    // Vowel formants (F1, F2, F3 in Hz, adult male; voices scale them up)
    const V = {
        w: [290, 610, 2150],
        u: [320, 880, 2250],
        o: [450, 830, 2400],
        ao: [580, 880, 2420],
        a: [740, 1180, 2480],
        i: [290, 2200, 2900],
        e: [530, 1800, 2500],
        ae: [700, 1650, 2420],
    };

    // ------------------------------------------------------------------
    // Building blocks
    // ------------------------------------------------------------------

    /** Zavalishin's state-variable filter: stays stable while its frequency moves. */
    function SVF(fc, q, rate) {
        this.ic1 = 0;
        this.ic2 = 0;
        this.lp = 0;
        this.bp = 0;
        this.hp = 0;
        this.k = 1;
        this.a1 = 0;
        this.a2 = 0;
        this.a3 = 0;
        if (fc) this.set(fc, q, rate);
    }
    SVF.prototype.set = function (fc, q, rate) {
        const g = Math.tan(Math.PI * clamp(fc, 10, rate * 0.45) / rate);
        this.k = 1 / q;
        this.a1 = 1 / (1 + g * (g + this.k));
        this.a2 = g * this.a1;
        this.a3 = g * this.a2;
    };
    SVF.prototype.run = function (x) {
        const v3 = x - this.ic2;
        const v1 = this.a1 * this.ic1 + this.a2 * v3;
        const v2 = this.ic2 + this.a2 * this.ic1 + this.a3 * v3;
        this.ic1 = 2 * v1 - this.ic1;
        this.ic2 = 2 * v2 - this.ic2;
        this.lp = v2;
        this.bp = this.k * v1; // band-pass with unity gain at the centre
        this.hp = x - this.k * v1 - v2;
        return v2;
    };

    /** A stereo buffer being built. */
    function Track(rate, n) {
        this.rate = rate;
        this.n = n;
        this.L = new Float32Array(n);
        this.R = new Float32Array(n);
    }
    Track.prototype.layer = function () {
        return new Track(this.rate, this.n);
    };
    Track.prototype.mix = function (src, gain) {
        const L = this.L, R = this.R, a = src.L, b = src.R;
        for (let i = 0; i < this.n; i++) {
            L[i] += a[i] * gain;
            R[i] += b[i] * gain;
        }
    };
    Track.prototype.rms = function () {
        let s = 0;
        for (let i = 0; i < this.n; i++) s += this.L[i] * this.L[i] + this.R[i] * this.R[i];
        return Math.sqrt(s / (2 * this.n));
    };
    Track.prototype.peak = function () {
        let p = 0;
        for (let i = 0; i < this.n; i++) p = Math.max(p, Math.abs(this.L[i]), Math.abs(this.R[i]));
        return p;
    };
    /** Mixes `src` in at a set loudness (RMS), so layers keep their balance. */
    Track.prototype.mixRms = function (src, target) {
        const r = src.rms();
        if (r > 1e-9) this.mix(src, target / r);
    };
    /** Soft saturation: brings the layer to `drive` then folds it through tanh. */
    Track.prototype.saturate = function (drive) {
        const p = this.peak();
        if (p <= 0) return;
        const k = drive / p, norm = 1 / Math.tanh(drive);
        for (let i = 0; i < this.n; i++) {
            this.L[i] = Math.tanh(this.L[i] * k) * norm;
            this.R[i] = Math.tanh(this.R[i] * k) * norm;
        }
    };
    /** Runs both channels through a filter: mode 'lp' | 'hp' | 'bp'. */
    Track.prototype.filter = function (mode, fc, q) {
        for (const ch of [this.L, this.R]) {
            const f = new SVF(fc, q || 0.707, this.rate);
            for (let i = 0; i < this.n; i++) {
                f.run(ch[i]);
                ch[i] = f[mode];
            }
        }
    };
    /** A short slap echo, crossed to the other side. */
    Track.prototype.echo = function (delay, gain) {
        const d = Math.round(delay * this.rate);
        const L0 = this.L.slice(), R0 = this.R.slice();
        for (let i = d; i < this.n; i++) {
            this.L[i] += R0[i - d] * gain;
            this.R[i] += L0[i - d] * gain;
        }
    };

    /** Where an event starting at t0 lands: first sample and how many fit. */
    function span(tr, t0, seconds) {
        const s0 = Math.max(0, Math.round(t0 * tr.rate));
        return [s0, Math.max(0, Math.min(tr.n - s0, Math.round(seconds * tr.rate)))];
    }

    /**
     * Freeverb-style stereo room: 8 damped combs and 4 all-passes per side.
     * o = { size 0..1, damp 0..1, wet, width 0..1, pre (s), scale (room length) }
     */
    function reverb(tr, o) {
        const rate = tr.rate, n = tr.n, sc = rate / 44100 * (o.scale || 1);
        const fb = 0.7 + 0.28 * o.size, d1 = o.damp, d2 = 1 - o.damp;
        const width = o.width === undefined ? 1 : o.width;
        const w1 = o.wet * (width / 2 + 0.5), w2 = o.wet * ((1 - width) / 2);
        const pre = Math.round((o.pre || 0) * rate);
        const dryL = tr.L.slice(), dryR = tr.R.slice();
        const combLen = [1116, 1188, 1277, 1356, 1422, 1491, 1557, 1617];
        const apLen = [556, 441, 341, 225];
        const bank = (extra) => ({
            cb: combLen.map((d) => new Float32Array(Math.max(1, Math.round((d + extra) * sc)))),
            ci: new Int32Array(8),
            cs: new Float64Array(8),
            ab: apLen.map((d) => new Float32Array(Math.max(1, Math.round((d + extra) * rate / 44100)))),
            ai: new Int32Array(4),
        });
        const banks = [bank(0), bank(23)];
        const out = [0, 0];
        for (let i = 0; i < n; i++) {
            const j = i - pre;
            const input = j >= 0 ? (dryL[j] + dryR[j]) * 0.015 : 0;
            for (let s = 0; s < 2; s++) {
                const b = banks[s];
                let acc = 0;
                for (let k = 0; k < 8; k++) {
                    const buf = b.cb[k];
                    let idx = b.ci[k];
                    const y = buf[idx];
                    b.cs[k] = y * d2 + b.cs[k] * d1;
                    buf[idx] = input + b.cs[k] * fb;
                    if (++idx >= buf.length) idx = 0;
                    b.ci[k] = idx;
                    acc += y;
                }
                for (let k = 0; k < 4; k++) {
                    const buf = b.ab[k];
                    let idx = b.ai[k];
                    const bo = buf[idx];
                    buf[idx] = acc + bo * 0.5;
                    acc = bo - acc;
                    if (++idx >= buf.length) idx = 0;
                    b.ai[k] = idx;
                }
                out[s] = acc;
            }
            tr.L[i] += out[0] * w1 + out[1] * w2;
            tr.R[i] += out[1] * w1 + out[0] * w2;
        }
    }

    /** A decaying sine (a partial of a bell, gong, chime …), by complex rotation. */
    function partial(tr, t0, f, amp, tau, pan, rise) {
        const rate = tr.rate;
        if (!(f > 0) || f >= rate * 0.45) return;
        rise = Math.max(rise || 0, 0.0004);
        const [s0, len] = span(tr, t0, Math.min(tau * 8 + rise * 4, 30));
        if (!len) return;
        const w = TAU * f / rate, c = Math.cos(w), s = Math.sin(w);
        const dec = Math.exp(-1 / (tau * rate)), rk = Math.exp(-1 / (rise * rate));
        const pg = panLR(pan), gl = pg[0] * amp, gr = pg[1] * amp;
        const L = tr.L, R = tr.R;
        let x = 1, y = 0, env = 1, r = 1;
        for (let i = 0; i < len; i++) {
            const v = y * env * (1 - r);
            env *= dec;
            r *= rk;
            const nx = x * c - y * s;
            y = x * s + y * c;
            x = nx;
            L[s0 + i] += v * gl;
            R[s0 + i] += v * gr;
        }
    }

    /**
     * Shaped noise: o = { mode 'bp'|'lp'|'hp', f, f1 (end freq), q, amp, attack, release,
     * pan, wide (independent noise per side) }.
     */
    function noise(tr, rnd, t0, dur, o) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, dur);
        if (!len) return;
        const fl = new SVF(o.f, o.q || 0.8, rate), fr = new SVF(o.f, o.q || 0.8, rate);
        const pg = panLR(o.pan || 0), mode = o.mode || 'bp';
        const L = tr.L, R = tr.R;
        const atk = Math.max(1, (o.attack || 0.005) * rate), rel = Math.max(1, (o.release || 0.02) * rate);
        for (let i = 0; i < len; i++) {
            if (o.f1 && (i & 31) === 0) {
                const f = o.f * Math.pow(o.f1 / o.f, i / len);
                fl.set(f, o.q || 0.8, rate);
                fr.set(f, o.q || 0.8, rate);
            }
            const a = rnd() * 2 - 1;
            fl.run(a);
            let yl = fl[mode], yr = yl;
            if (o.wide) {
                fr.run(rnd() * 2 - 1);
                yr = fr[mode];
            }
            const env = Math.min(1, i / atk, (len - i) / rel);
            const g = env * env * o.amp;
            L[s0 + i] += yl * g * pg[0];
            R[s0 + i] += yr * g * pg[1];
        }
    }

    /** One hand clap: a fast, filtered noise burst. */
    function clap(tr, rnd, t0, amp, fc, pan, decay, shape) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, decay * 7);
        if (!len) return;
        const a = new SVF(fc, 1.2 + shape * 1.6, rate);
        const b = new SVF(fc * 2.3, 0.9, rate);
        const pg = panLR(pan), gl = pg[0] * amp, gr = pg[1] * amp;
        const atk = 0.0006 * rate, dec = Math.exp(-1 / (decay * rate));
        const bright = 0.3 + 0.45 * shape;
        const L = tr.L, R = tr.R;
        let env = 1;
        for (let i = 0; i < len; i++) {
            const x = rnd() * 2 - 1;
            a.run(x);
            b.run(x);
            const y = (a.bp + b.bp * bright + x * 0.08) * env * (i < atk ? i / atk : 1);
            env *= dec;
            L[s0 + i] += y * gl;
            R[s0 + i] += y * gr;
        }
    }

    /** A crowd clapping: o = { people, t0, swell, holdUntil, end, gain, width, fcMin, fcMax, rateMin, rateMax }. */
    function crowdClaps(tr, rnd, o) {
        for (let p = 0; p < o.people; p++) {
            const dist = rnd(); // 0 near … 1 at the back
            const pan = (rnd() * 2 - 1) * o.width;
            const fc = (o.fcMin + rnd() * (o.fcMax - o.fcMin)) * (1 - 0.22 * dist);
            const decay = 0.0045 + rnd() * 0.006 + dist * 0.004;
            const gain = o.gain * (1 - 0.6 * dist) * (0.6 + 0.4 * rnd());
            const hz = o.rateMin + rnd() * (o.rateMax - o.rateMin);
            const start = o.t0 + Math.pow(rnd(), 1.7) * o.swell;
            const stop = o.holdUntil + Math.pow(rnd(), 0.8) * (o.end - o.holdUntil);
            const shape = rnd();
            let t = start;
            while (t < stop) {
                const into = clamp((t - start) / 0.4, 0, 1);
                const left = clamp((stop - t) / 0.7, 0, 1);
                const env = (0.35 + 0.65 * into) * (0.25 + 0.75 * left);
                clap(tr, rnd, t, gain * env * (0.75 + 0.25 * rnd()), fc * (0.92 + 0.16 * rnd()), pan, decay, shape);
                t += (1 + (1 - left) * 0.35) / hz * (0.93 + 0.14 * rnd());
            }
        }
    }

    /**
     * One voice through three formant filters.
     * v = { t0, dur, f0, offset (semitones), fscale, pitch(u), formants(u), vib, breath,
     *       attack, release, amp, pan }
     */
    function voice(tr, rnd, v) {
        const rate = tr.rate;
        const [s0, len] = span(tr, v.t0, v.dur);
        if (len < 64) return;
        const F1 = new SVF(), F2 = new SVF(), F3 = new SVF();
        const pg = panLR(v.pan), L = tr.L, R = tr.R;
        const vibHz = 4.6 + rnd() * 1.8, vibPh = rnd() * TAU;
        const dur = len / rate;
        let phase = rnd(), tilt = 0, drift = 0, dt = 0.01, env = 0;
        for (let i = 0; i < len; i++) {
            if ((i & 31) === 0) {
                const u = i / len, t = i / rate;
                drift = drift * 0.985 + (rnd() * 2 - 1) * 0.03;
                const semis = v.pitch(u) + (v.offset || 0) + Math.sin(TAU * vibHz * t + vibPh) * v.vib + drift;
                dt = v.f0 * Math.pow(2, semis / 12) / rate;
                const f = v.formants(u), s = v.fscale;
                F1.set(f[0] * s, 5, rate);
                F2.set(f[1] * s, 8, rate);
                F3.set(f[2] * s, 12, rate);
                const e = smooth(Math.min(t / v.attack, (dur - t) / v.release));
                env = e * v.amp;
            }
            phase += dt;
            if (phase >= 1) phase -= 1;
            const saw = 2 * phase - 1 - blep(phase, dt);
            tilt += 0.3 * (saw - tilt);
            const x = tilt + (rnd() * 2 - 1) * v.breath;
            F1.run(x);
            F2.run(x);
            F3.run(x);
            const y = (F1.bp + F2.bp * 0.55 + F3.bp * 0.3) * env;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /** Many voices on one contour, each a little different. */
    function crowd(tr, rnd, o) {
        for (let k = 0; k < o.count; k++) {
            const female = rnd() < 0.5;
            const range = female ? o.female : o.male;
            voice(tr, rnd, {
                t0: o.t0 + rnd() * o.t0Spread,
                dur: o.dur * (1 - o.durSpread * rnd()),
                f0: range[0] + rnd() * (range[1] - range[0]),
                offset: (rnd() - 0.5) * (o.pitchSpread || 0),
                fscale: (female ? 1.16 : 1) * (0.94 + rnd() * 0.12),
                pitch: o.pitch,
                formants: o.formants,
                vib: o.vib * (0.6 + rnd() * 0.8),
                breath: o.breath * (0.7 + rnd() * 0.6),
                attack: o.attack * (0.7 + rnd() * 0.6),
                release: o.release * (0.7 + rnd() * 0.6),
                amp: 0.55 + rnd() * 0.45,
                pan: (rnd() * 2 - 1) * o.width,
            });
        }
    }

    /** A crowd's roar: wide noise bands that sweep (o.bands = [[from, to, q, gain], ...]). */
    function roar(tr, rnd, t0, dur, o) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, dur);
        if (!len) return;
        const L = tr.L, R = tr.R;
        for (const band of o.bands) {
            const fl = new SVF(), fr = new SVF();
            const wob = rnd() * TAU, wobHz = 1.5 + rnd() * 2;
            let env = 0;
            for (let i = 0; i < len; i++) {
                if ((i & 31) === 0) {
                    const u = i / len, t = i / rate;
                    const f = band[0] * Math.pow(band[1] / band[0], smooth(u * 1.4)) * (1 + 0.08 * Math.sin(TAU * wobHz * t + wob));
                    fl.set(f, band[2], rate);
                    fr.set(f * 1.03, band[2], rate);
                    env = smooth(t / o.rise) * smooth((dur - t) / o.fall) * band[3];
                }
                fl.run(rnd() * 2 - 1);
                fr.run(rnd() * 2 - 1);
                L[s0 + i] += fl.bp * env;
                R[s0 + i] += fr.bp * env;
            }
        }
    }

    /** A snare hit: bright noise (the wires) over a short two-tone body. */
    function snare(tr, rnd, t0, amp, pan, decay, body) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, decay * 6);
        if (!len) return;
        const hp = new SVF(1800, 0.7, rate), bp = new SVF(5200, 0.9, rate);
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const kn = Math.exp(-1 / (decay * rate)), kt = Math.exp(-1 / (decay * 0.4 * rate)), kp = Math.exp(-1 / (0.008 * rate));
        const atk = 0.0007 * rate;
        let en = 1, et = 1, ep = 1, p1 = 0, p2 = 0;
        for (let i = 0; i < len; i++) {
            const x = rnd() * 2 - 1;
            hp.run(x);
            bp.run(x);
            p1 += 185 * (1 + 0.5 * ep) / rate;
            p2 += 330 * (1 + 0.3 * ep) / rate;
            const tone = (Math.sin(TAU * p1) * 0.8 + Math.sin(TAU * p2) * 0.45) * et * body;
            const y = ((hp.hp * 0.75 + bp.bp * 0.7) * en + tone) * amp * (i < atk ? i / atk : 1);
            en *= kn;
            et *= kt;
            ep *= kp;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /** A pitched drum (kick, tom, timpani, heartbeat): a sine that falls from fHi to fLo. */
    function drum(tr, rnd, t0, amp, pan, fHi, fLo, pitchTau, tau, click) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, tau * 7);
        if (!len) return;
        const lp = new SVF(2600, 0.7, rate);
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const atk = 0.0012 * rate;
        const ka = Math.exp(-1 / (tau * rate)), kp = Math.exp(-1 / (pitchTau * rate)), kc = Math.exp(-1 / (0.004 * rate));
        let ea = 1, ep = 1, ec = 1, ph = 0;
        for (let i = 0; i < len; i++) {
            ph += (fLo + (fHi - fLo) * ep) / rate;
            if (ph >= 1) ph -= 1;
            lp.run(rnd() * 2 - 1);
            const y = (Math.sin(TAU * ph) * ea + lp.lp * click * ec) * amp * (i < atk ? i / atk : 1);
            ea *= ka;
            ep *= kp;
            ec *= kc;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /** A crash cymbal: wide hissing noise plus a cloud of metallic partials. */
    function crash(tr, rnd, t0, amp, tau) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, tau * 7);
        if (!len) return;
        const L = tr.L, R = tr.R;
        const hl = new SVF(3200, 0.6, rate), hr = new SVF(3300, 0.6, rate);
        const pl = new SVF(7400, 1.1, rate), pr = new SVF(7000, 1.1, rate);
        const kf = Math.exp(-1 / (0.07 * rate)), ks = Math.exp(-1 / (tau * rate));
        const atk = 0.0015 * rate;
        let ef = 1, es = 1;
        for (let i = 0; i < len; i++) {
            const e = (ef * 0.55 + es * 0.45) * amp * (i < atk ? i / atk : 1);
            ef *= kf;
            es *= ks;
            hl.run(rnd() * 2 - 1);
            hr.run(rnd() * 2 - 1);
            pl.run(hl.hp);
            pr.run(hr.hp);
            L[s0 + i] += (hl.hp * 0.6 + pl.bp * 0.8) * e;
            R[s0 + i] += (hr.hp * 0.6 + pr.bp * 0.8) * e;
        }
        for (let k = 0; k < 36; k++) {
            const f = 420 * Math.pow(22, rnd());
            const life = tau * (0.25 + 0.6 * rnd()) * Math.min(1, 1500 / f + 0.3);
            partial(tr, t0, f, amp * 0.045 * (0.5 + rnd()), life, rnd() * 2 - 1, 0.001);
        }
    }

    /** A tiny metallic clank (cash drawer, lever): resonant noise burst. */
    function clank(tr, rnd, t0, amp, f, tau, pan) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, tau * 7);
        if (!len) return;
        const a = new SVF(f, 7, rate), b = new SVF(f * 1.73, 5, rate), c = new SVF(2500, 0.7, rate);
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const k = Math.exp(-1 / (tau * rate)), kc = Math.exp(-1 / (0.0012 * rate));
        let e = 1, ec = 1;
        for (let i = 0; i < len; i++) {
            const x = rnd() * 2 - 1;
            a.run(x);
            b.run(x);
            c.run(x);
            const y = ((a.bp * 1.4 + b.bp) * e + c.hp * ec * 0.6) * amp * Math.min(1, i / 8);
            e *= k;
            ec *= kc;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /**
     * A brass voice: two detuned saws through a low-pass that opens with loudness
     * (the "blat" of a trumpet's attack), a small scoop into pitch and a late vibrato.
     */
    function brass(tr, rnd, t0, dur, f, amp, pan, o) {
        o = o || {};
        const rate = tr.rate;
        const rel = o.release || 0.08, atk = o.attack || 0.02;
        const [s0, len] = span(tr, t0, dur + rel);
        if (!len) return;
        const lp = new SVF(), lp2 = new SVF();
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const det = cents(o.detune || 6);
        const bright = o.bright || 5, vib = o.vibrato || 0, vibAt = o.vibDelay || 0.25;
        const vibHz = 5.2 + rnd() * 0.8;
        const scoop = o.scoop === undefined ? -0.45 : o.scoop, droop = o.droop || 0;
        let p1 = rnd(), p2 = rnd(), freq = f;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            const on = t < dur ? Math.min(1, t / atk) : Math.max(0, 1 - (t - dur) / rel);
            const env = on * on * (3 - 2 * on);
            if ((i & 15) === 0) {
                const blat = 1 + 0.7 * Math.exp(-t / 0.05);
                const vibAmt = t > vibAt ? vib * Math.sin(TAU * vibHz * (t - vibAt)) * Math.min(1, (t - vibAt) / 0.25) : 0;
                const semis = scoop * Math.exp(-t / 0.03) + droop * Math.min(1, t / Math.max(dur, 0.01)) + vibAmt;
                freq = f * Math.pow(2, semis / 12);
                const fc = f * (0.9 + bright * env * blat);
                lp.set(fc, 0.9, rate);
                lp2.set(fc * 1.3, 0.7, rate);
            }
            const d1 = freq / rate, d2 = freq * det / rate;
            p1 += d1;
            if (p1 >= 1) p1 -= 1;
            p2 += d2;
            if (p2 >= 1) p2 -= 1;
            const s = (2 * p1 - 1 - blep(p1, d1)) + (2 * p2 - 1 - blep(p2, d2));
            lp.run(s);
            lp2.run(lp.lp);
            const y = lp2.lp * env * amp * 0.5;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /** A bowed string section line: detuned saws with tremolo, a glide and an opening filter. */
    function bowed(tr, rnd, t0, dur, f, amp, pan, o) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, dur);
        if (!len) return;
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const det = [cents(-9), 1, cents(8)];
        const ph = [rnd(), rnd(), rnd()];
        const lp = new SVF();
        const tremPh = rnd() * TAU;
        let fq = f, amt = 0;
        for (let i = 0; i < len; i++) {
            const t = i / rate, u = i / len;
            if ((i & 15) === 0) {
                fq = f * Math.pow(2, o.glide * Math.pow(u, 1.3) / 12);
                lp.set(lerp(o.cut0, o.cut1, Math.pow(u, 1.4)), 0.8, rate);
                amt = smooth(t / o.attack) * smooth((dur - t) / 0.06) * lerp(o.from, 1, Math.pow(u, 1.2));
            }
            const tremHz = o.trem * (1 + 0.25 * u);
            const tr01 = 0.5 + 0.5 * Math.sin(TAU * tremHz * t + tremPh);
            const trem = 0.35 + 0.65 * tr01 * tr01;
            let s = 0;
            for (let k = 0; k < 3; k++) {
                const d = fq * det[k] / rate;
                ph[k] += d;
                if (ph[k] >= 1) ph[k] -= 1;
                s += 2 * ph[k] - 1 - blep(ph[k], d);
            }
            lp.run(s);
            const y = lp.lp * trem * amt * amp;
            L[s0 + i] += y * pg[0];
            R[s0 + i] += y * pg[1];
        }
    }

    /**
     * A chip-tune note (8-bit): o = { wave 'pulse'|'tri', decay, release, vib, vibAt, slide (semitones) }.
     */
    function chip(tr, t0, dur, f, amp, pan, duty, o) {
        o = o || {};
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, dur);
        if (!len) return;
        const pg = panLR(pan), L = tr.L, R = tr.R;
        const atk = 0.0015 * rate, rel = (o.release || 0.006) * rate;
        const dec = o.decay ? Math.exp(-1 / (o.decay * rate)) : 1;
        let ph = 0, env = 1;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            let freq = f;
            if (o.vib && t > (o.vibAt || 0)) freq *= 1 + o.vib * Math.sin(TAU * 6.5 * (t - (o.vibAt || 0)));
            if (o.slide) freq *= Math.pow(2, o.slide * Math.min(1, t / dur) / 12);
            const dt = freq / rate;
            ph += dt;
            if (ph >= 1) ph -= 1;
            let y;
            if (o.wave === 'tri') y = 4 * Math.abs(ph - 0.5) - 1;
            else y = (ph < duty ? 1 : -1) + blep(ph, dt) - blep((ph - duty + 1) % 1, dt);
            const g = Math.min(1, i / atk, (len - i) / rel) * env * amp;
            env *= dec;
            L[s0 + i] += y * g * pg[0];
            R[s0 + i] += y * g * pg[1];
        }
    }

    /** A bright chime note: a few harmonic partials plus a soft square body. */
    function chime(tr, t0, f, amp, pan, tau) {
        partial(tr, t0, f, amp, tau, pan, 0.0015);
        partial(tr, t0, f * 2, amp * 0.32, tau * 0.6, pan, 0.0015);
        partial(tr, t0, f * 3, amp * 0.12, tau * 0.4, pan, 0.0015);
        partial(tr, t0, f * 4.16, amp * 0.1, tau * 0.22, pan, 0.001);
        chip(tr, t0, tau * 1.6, f, amp * 0.09, pan, 0.5, { decay: tau * 0.35, release: 0.05 });
    }

    // ------------------------------------------------------------------
    // The sounds
    // ------------------------------------------------------------------

    const GEN = {};

    // ---- react -------------------------------------------------------

    GEN.applause = function (tr, rnd) {
        const claps = tr.layer();
        crowdClaps(claps, rnd, {
            people: 52, t0: 0.006, swell: 0.6, holdUntil: 1.9, end: 3.5, gain: 1, width: 0.95,
            fcMin: 850, fcMax: 2300, rateMin: 3.4, rateMax: 5.8,
        });
        tr.mix(claps, 1);
        reverb(tr, { size: 0.82, damp: 0.35, wet: 0.55, pre: 0.012 });
    };

    GEN.claps = function (tr, rnd) {
        crowdClaps(tr, rnd, {
            people: 7, t0: 0.006, swell: 0.14, holdUntil: 1.1, end: 1.7, gain: 1, width: 0.7,
            fcMin: 950, fcMax: 2100, rateMin: 3.8, rateMax: 5.2,
        });
        reverb(tr, { size: 0.45, damp: 0.45, wet: 0.3, pre: 0.006, scale: 0.7 });
    };

    GEN.cheer = function (tr, rnd) {
        const voices = tr.layer();
        const shapes = [
            { // "woo!"
                pitch: (u) => keyed([[0, -7], [0.16, 0], [0.7, 1.2], [1, -7]], u),
                formants: vowelPath([[0, V.w], [0.14, V.u], [0.8, V.u], [1, V.o]]),
            },
            { // "yeah!"
                pitch: (u) => keyed([[0, -3], [0.12, 1], [0.5, 1], [1, -5]], u),
                formants: vowelPath([[0, V.i], [0.15, V.e], [0.35, V.ae], [1, V.ae]]),
            },
            { // "aaah!"
                pitch: (u) => keyed([[0, -4], [0.1, 0], [0.6, 0.5], [1, -4]], u),
                formants: vowelPath([[0, V.ao], [0.12, V.a], [1, V.a]]),
            },
        ];
        for (let k = 0; k < 30; k++) {
            const female = rnd() < 0.45;
            const shape = shapes[[0, 0, 0, 1, 1, 2][Math.floor(rnd() * 6)]];
            const t0 = 0.03 + Math.pow(rnd(), 1.5) * 0.5;
            const dur = Math.min(2.95 - t0, 1.1 + rnd() * 1.5);
            voice(voices, rnd, {
                t0, dur,
                f0: female ? 300 + rnd() * 200 : 170 + rnd() * 120,
                fscale: (female ? 1.17 : 1) * (0.95 + rnd() * 0.1),
                pitch: shape.pitch, formants: shape.formants,
                vib: 0.2 + rnd() * 0.3, breath: 0.3 + rnd() * 0.25,
                attack: 0.05 + rnd() * 0.08, release: 0.25 + rnd() * 0.3,
                amp: 0.5 + rnd() * 0.5, pan: (rnd() * 2 - 1) * 0.92,
            });
        }
        const noiseBed = tr.layer();
        roar(noiseBed, rnd, 0.02, 3.0, {
            rise: 0.25, fall: 0.9,
            bands: [[500, 900, 2.5, 1], [900, 1700, 2.5, 0.8], [1800, 2600, 2, 0.5], [3000, 3800, 1.5, 0.3]],
        });
        const claps = tr.layer();
        crowdClaps(claps, rnd, {
            people: 34, t0: 0.12, swell: 0.4, holdUntil: 1.8, end: 2.9, gain: 1, width: 0.95,
            fcMin: 900, fcMax: 2300, rateMin: 3.6, rateMax: 5.6,
        });
        tr.mixRms(voices, 1);
        tr.mixRms(noiseBed, 0.38);
        tr.mixRms(claps, 0.55);
        reverb(tr, { size: 0.85, damp: 0.35, wet: 0.5, pre: 0.015 });
    };

    GEN.wow = function (tr, rnd) {
        crowd(tr, rnd, {
            count: 24, t0: 0.01, t0Spread: 0.12, dur: 1.65, durSpread: 0.15,
            male: [110, 165], female: [205, 290], pitchSpread: 1.2,
            pitch: (u) => keyed([[0, -1.5], [0.32, 3], [1, -3.5]], u),
            formants: vowelPath([[0, V.u], [0.5, V.u], [1, V.o]]),
            vib: 0.14, breath: 0.22, attack: 0.14, release: 0.4, width: 0.9,
        });
        reverb(tr, { size: 0.8, damp: 0.35, wet: 0.45, pre: 0.012 });
    };

    GEN.aww = function (tr, rnd) {
        crowd(tr, rnd, {
            count: 24, t0: 0.01, t0Spread: 0.1, dur: 1.65, durSpread: 0.15,
            male: [140, 190], female: [250, 330], pitchSpread: 1.2,
            pitch: (u) => keyed([[0, 1.5], [0.12, 2.2], [1, -6.5]], u),
            formants: vowelPath([[0, V.a], [0.55, V.ao], [1, V.o]]),
            vib: 0.16, breath: 0.24, attack: 0.1, release: 0.45, width: 0.9,
        });
        reverb(tr, { size: 0.8, damp: 0.35, wet: 0.45, pre: 0.012 });
    };

    // ---- show --------------------------------------------------------

    GEN.drumroll = function (tr, rnd) {
        const end = 2.05;
        let t = 0.005, k = 0;
        while (t < end - 0.025) {
            const u = t / end;
            const amp = 0.16 + 0.84 * Math.pow(u, 1.6);
            const hand = k & 1;
            snare(tr, rnd, t, amp * (hand ? 0.9 : 1) * (0.9 + rnd() * 0.15), hand ? 0.14 : -0.14, 0.045 + 0.035 * u, 0.55);
            t += lerp(0.085, 0.032, Math.pow(u, 0.8)) * (0.94 + rnd() * 0.12);
            k++;
        }
        snare(tr, rnd, end, 1.2, 0, 0.16, 0.8);
        drum(tr, rnd, end, 0.55, 0, 125, 52, 0.025, 0.11, 0.4);
        crash(tr, rnd, end + 0.003, 1.5, 1.1);
        reverb(tr, { size: 0.6, damp: 0.4, wet: 0.3, pre: 0.008 });
    };

    GEN.rimshot = function (tr, rnd) {
        snare(tr, rnd, 0.005, 1.0, -0.15, 0.09, 0.9); // ba
        drum(tr, rnd, 0.17, 0.9, 0.2, 165, 98, 0.05, 0.17, 0.3); // dum
        drum(tr, rnd, 0.47, 0.55, 0, 118, 50, 0.025, 0.1, 0.35); // kick under the cymbal
        crash(tr, rnd, 0.47, 1.25, 0.6); // tss
        reverb(tr, { size: 0.5, damp: 0.4, wet: 0.25, pre: 0.006 });
    };

    GEN.tada = function (tr, rnd) {
        const chord = [130.81, 261.63, 329.63, 392.0, 523.25, 659.25, 783.99];
        const pans = [0, -0.5, 0.45, -0.25, 0.3, -0.6, 0.6];
        const gains = [0.75, 0.8, 0.7, 0.7, 0.65, 0.55, 0.5];
        chord.forEach((f, i) => {
            brass(tr, rnd, 0.008, 0.11, f, gains[i] * 0.7, pans[i], { bright: 5, release: 0.04, attack: 0.012 });
            brass(tr, rnd, 0.17, 1.3, f, gains[i], pans[i], { bright: 6, release: 0.4, vibrato: 0.1, vibDelay: 0.4, attack: 0.018 });
        });
        crash(tr, rnd, 0.17, 0.22, 0.8);
        reverb(tr, { size: 0.75, damp: 0.3, wet: 0.45, pre: 0.015 });
    };

    GEN.fanfare = function (tr, rnd) {
        const times = [[0.008, 0.12], [0.158, 0.12], [0.308, 0.12], [0.458, 0.95]];
        const parts = [
            { notes: [392.0, 523.25, 659.25, 783.99], pan: 0.25, amp: 1 },
            { notes: [329.63, 392.0, 523.25, 659.25], pan: -0.3, amp: 0.75 },
            { notes: [261.63, 329.63, 392.0, 523.25], pan: 0.05, amp: 0.6 },
        ];
        for (const part of parts) {
            part.notes.forEach((f, i) => {
                const [t0, d] = times[i];
                brass(tr, rnd, t0, d, f, part.amp, part.pan, {
                    bright: 7, attack: 0.012, release: i === 3 ? 0.3 : 0.035,
                    vibrato: i === 3 ? 0.12 : 0, vibDelay: 0.3, scoop: -0.3,
                });
            });
        }
        drum(tr, rnd, 0.458, 0.9, 0, 104, 97, 0.08, 0.45, 0.15); // timpani under the last note
        reverb(tr, { size: 0.78, damp: 0.3, wet: 0.45, pre: 0.015 });
    };

    GEN.gong = function (tr, rnd) {
        const base = 92, t0 = 0.008;
        drum(tr, rnd, t0, 0.8, 0, 72, 54, 0.08, 0.45, 0.2); // the mallet's thump
        for (let k = 0; k < 34; k++) {
            const r = k === 0 ? 1 : 1 + k * 0.58 + (rnd() - 0.5) * 0.5 + Math.pow(k, 1.35) * 0.06;
            const f = base * r;
            if (f > 8000) continue;
            const amp = (0.6 + 0.4 * rnd()) / Math.pow(1 + k, 0.5);
            const tau = 3.0 / (1 + k * 0.045) * (0.7 + 0.5 * rnd());
            const bloom = f > 500 ? 0.12 + rnd() * 0.45 : 0.004; // the high shimmer swells in after the strike
            const pan = (rnd() * 2 - 1) * 0.6;
            partial(tr, t0, f, amp, tau, pan, bloom);
            partial(tr, t0, f + 0.35 + rnd() * 0.8, amp * 0.6, tau * 0.95, -pan, bloom);
        }
        reverb(tr, { size: 0.86, damp: 0.25, wet: 0.45, pre: 0.02 });
    };

    GEN.bell = function (tr, rnd) {
        const f0 = 820;
        const ratios = [1, 1.52, 2.07, 2.71, 3.38, 4.12, 5.27, 6.6];
        const amps = [1, 0.45, 0.7, 0.4, 0.32, 0.22, 0.14, 0.08];
        const taus = [1.4, 0.9, 1.0, 0.7, 0.55, 0.4, 0.3, 0.22];
        [0.006, 0.34].forEach((t0, s) => {
            clank(tr, rnd, t0, 0.5, 3600, 0.004, 0);
            ratios.forEach((r, i) => {
                const pan = s ? 0.12 : -0.12;
                partial(tr, t0, f0 * r, amps[i], taus[i], pan, 0.0008);
                partial(tr, t0, f0 * r * 1.0015 + 0.7, amps[i] * 0.5, taus[i] * 0.9, -pan, 0.0008);
            });
        });
        reverb(tr, { size: 0.62, damp: 0.3, wet: 0.35, pre: 0.01 });
    };

    GEN.suspense = function (tr, rnd) {
        const low = { glide: 3, trem: 11, cut0: 350, cut1: 2400, from: 0.15, attack: 0.5 };
        bowed(tr, rnd, 0.005, 3.19, 73.42, 0.9, -0.3, low); // D2
        bowed(tr, rnd, 0.005, 3.19, 110.0, 0.7, 0.3, low); // A2
        bowed(tr, rnd, 0.005, 3.19, 146.83, 0.6, -0.15, low); // D3
        bowed(tr, rnd, 0.005, 3.19, 155.56, 0.5, 0.2, low); // E♭3 (the rub)
        const high = { glide: 3, trem: 13, cut0: 1500, cut1: 5000, from: 0.05, attack: 0.8 };
        bowed(tr, rnd, 1.3, 1.89, 587.33, 0.16, -0.5, high);
        bowed(tr, rnd, 1.3, 1.89, 622.25, 0.14, 0.5, high);
        reverb(tr, { size: 0.8, damp: 0.4, wet: 0.35, pre: 0.012 });
    };

    GEN.whoosh = function (tr, rnd) {
        const rate = tr.rate, n = tr.n, L = tr.L, R = tr.R;
        const bl = new SVF(), br = new SVF(), ll = new SVF(180, 0.7, rate), lr = new SVF(180, 0.7, rate);
        let pg = [0.7, 0.7], fc = 300;
        for (let i = 0; i < n; i++) {
            const u = i / n;
            if ((i & 31) === 0) {
                fc = 380 + 3200 * (u < 0.45 ? smooth(u / 0.45) : 1 - 0.78 * smooth((u - 0.45) / 0.55));
                bl.set(fc, 1.4, rate);
                br.set(fc * 1.05, 1.4, rate);
                pg = panLR(-0.85 + 1.7 * smooth(u));
            }
            const env = u < 0.45 ? Math.pow(smooth(u / 0.45), 1.6) : Math.pow(1 - smooth((u - 0.45) / 0.55), 1.8);
            const a = rnd() * 2 - 1, b = rnd() * 2 - 1;
            bl.run(a);
            br.run(b);
            ll.run(a);
            lr.run(b);
            L[i] += (bl.bp + ll.lp * 0.6) * env * pg[0];
            R[i] += (br.bp + lr.lp * 0.6) * env * pg[1];
        }
    };

    GEN.sparkle = function (tr, rnd) {
        const notes = [1318.51, 1661.22, 1975.53, 2489.02, 2959.96, 3322.44, 3951.07];
        notes.forEach((f, k) => {
            const t0 = 0.008 + k * 0.055;
            const pan = (k & 1 ? 0.5 : -0.5) * (0.4 + k * 0.08);
            partial(tr, t0, f, 0.8 - k * 0.05, 0.45, pan, 0.001);
            partial(tr, t0, f * 2.01, 0.22, 0.2, pan, 0.001);
            partial(tr, t0, f * 3.98, 0.07, 0.08, pan, 0.001);
        });
        for (let k = 0; k < 70; k++) {
            const t0 = 0.05 + Math.pow(rnd(), 1.4) * 1.05;
            partial(tr, t0, 4000 + rnd() * 6000, 0.06 + rnd() * 0.14, 0.02 + rnd() * 0.05, rnd() * 2 - 1, 0.0006);
        }
        noise(tr, rnd, 0.02, 1.4, { mode: 'hp', f: 6500, q: 0.7, amp: 0.05, attack: 0.25, release: 1.0, wide: true });
        reverb(tr, { size: 0.82, damp: 0.2, wet: 0.5, pre: 0.01 });
    };

    // ---- game --------------------------------------------------------

    GEN.correct = function (tr) {
        chime(tr, 0.006, 987.77, 0.8, -0.15, 0.42); // B5
        chime(tr, 0.13, 1318.51, 1.0, 0.15, 0.65); // E6
        reverb(tr, { size: 0.55, damp: 0.3, wet: 0.3, pre: 0.008 });
    };

    GEN.wrong = function (tr) {
        const rate = tr.rate;
        const [s0, len] = span(tr, 0.004, 0.74);
        const lp = new SVF(2600, 0.7, rate);
        const L = tr.L, R = tr.R;
        const atk = 0.004 * rate, rel = 0.03 * rate;
        let a = 0, b = 0.37, c = 0.71;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            const drop = 1 - 0.03 * (t / 0.74);
            const da = 116.54 * drop / rate, db = 123.47 * drop / rate, dc = 58.27 * drop / rate;
            a += da;
            if (a >= 1) a -= 1;
            b += db;
            if (b >= 1) b -= 1;
            c += dc;
            if (c >= 1) c -= 1;
            const sa = 2 * a - 1 - blep(a, da), sb = 2 * b - 1 - blep(b, db);
            const sc = (c < 0.3 ? 1 : -1) + blep(c, dc) - blep((c + 0.7) % 1, dc);
            lp.run(Math.tanh(1.8 * (sa * 0.5 + sb * 0.5 + sc * 0.4)));
            const y = lp.lp * Math.min(1, i / atk, (len - i) / rel);
            L[s0 + i] += y;
            R[s0 + i] += y;
        }
    };

    GEN.levelup = function (tr) {
        const step = 0.052;
        const groups = [
            [523.25, 659.25, 783.99, 1046.5],
            [587.33, 739.99, 880.0, 1174.66],
            [659.25, 830.61, 987.77, 1318.51],
        ];
        let t = 0.005;
        groups.forEach((g) => {
            chip(tr, t, step * 4, g[0] / 2, 0.45, 0, 0.5, { wave: 'tri', release: 0.01 });
            g.forEach((f) => {
                chip(tr, t, step * 0.92, f, 0.5, -0.15, 0.25);
                t += step;
            });
        });
        chip(tr, t, 0.42, 1318.51, 0.5, -0.15, 0.25, { vib: 0.012, vibAt: 0.08, decay: 0.5, release: 0.08 });
        chip(tr, t, 0.42, 1661.22, 0.32, 0.15, 0.5, { vib: 0.012, vibAt: 0.08, decay: 0.5, release: 0.08 });
        chip(tr, t, 0.42, 329.63, 0.45, 0, 0.5, { wave: 'tri', decay: 0.6, release: 0.08 });
        tr.echo(0.09, 0.3);
    };

    GEN.coin = function (tr) {
        chip(tr, 0.005, 0.075, 987.77, 0.7, 0, 0.5, { release: 0.003 });
        chip(tr, 0.08, 0.6, 1318.51, 0.7, 0, 0.5, { decay: 0.2, release: 0.04 });
        tr.filter('lp', 9000, 0.707);
    };

    function tick(tr, rnd, t0, amp, f) {
        [[0, 1], [0.0075, 0.5]].forEach(([dt, a]) => {
            clank(tr, rnd, t0 + dt, amp * a, f * 1.8, 0.0025, 0);
            partial(tr, t0 + dt, f, amp * a * 0.45, 0.012, 0, 0.0003);
            partial(tr, t0 + dt, f * 0.38, amp * a * 0.25, 0.008, 0, 0.0003);
        });
    }

    GEN.countdown = function (tr, rnd) {
        for (let k = 0; k < 5; k++) {
            const last = k === 4;
            tick(tr, rnd, 0.01 + k, last ? 1.1 : 1, last ? 2600 : 1700);
            if (last) partial(tr, 4.01, 2600, 0.35, 0.12, 0, 0.002); // the last one rings a touch
        }
        reverb(tr, { size: 0.4, damp: 0.5, wet: 0.2, pre: 0.004, scale: 0.6 });
    };

    GEN.timesup = function (tr) {
        for (let g = 0; g < 3; g++) {
            for (let b = 0; b < 4; b++) {
                chip(tr, 0.006 + g * 0.66 + b * 0.12, 0.072, 2093.0, 0.8, 0, 0.5, { release: 0.004 });
            }
        }
        tr.filter('lp', 6500, 0.707);
    };

    // ---- fun ---------------------------------------------------------

    GEN.airhorn = function (tr) {
        const horn = tr.layer();
        const rate = tr.rate;
        const blasts = [[0.006, 0.19], [0.265, 0.19], [0.525, 0.96]];
        const notes = [[415.3, -0.3], [440.0, 0.3], [554.37, 0]];
        for (const [t0, dur] of blasts) {
            for (const [f0, pan] of notes) {
                for (const c of [-10, 0, 11]) {
                    const [s0, len] = span(horn, t0, dur);
                    const pg = panLR(pan + c * 0.02), L = horn.L, R = horn.R;
                    const atk = 0.006 * rate, rel = 0.035 * rate;
                    let ph = (c + 20) / 40;
                    for (let i = 0; i < len; i++) {
                        const t = i / rate;
                        const semis = -1.2 * Math.exp(-t / 0.02) - 0.4 * (t / dur);
                        const dt = f0 * cents(c) * Math.pow(2, semis / 12) / rate;
                        ph += dt;
                        if (ph >= 1) ph -= 1;
                        const y = (2 * ph - 1 - blep(ph, dt)) * Math.min(1, i / atk, (len - i) / rel);
                        L[s0 + i] += y * pg[0];
                        R[s0 + i] += y * pg[1];
                    }
                }
            }
        }
        horn.saturate(2.2);
        const body = tr.layer();
        body.mix(horn, 1);
        body.filter('bp', 1900, 1.2);
        horn.filter('hp', 220, 0.707);
        horn.filter('lp', 6500, 0.707);
        tr.mix(horn, 1);
        tr.mix(body, 0.9);
        reverb(tr, { size: 0.5, damp: 0.4, wet: 0.15, pre: 0.006 });
    };

    function trombone(tr, rnd, t0, dur, f, amp, o) {
        const rate = tr.rate;
        const rel = 0.09;
        const [s0, len] = span(tr, t0, dur + rel);
        if (!len) return;
        const lp = new SVF(), f1 = new SVF(520, 2, rate), f2 = new SVF(1250, 3, rate);
        const L = tr.L, R = tr.R;
        let p1 = rnd(), p2 = rnd(), freq = f;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            const on = t < dur ? Math.min(1, t / 0.04) : Math.max(0, 1 - (t - dur) / rel);
            const env = on * on * (3 - 2 * on);
            if ((i & 15) === 0) {
                const vibAmt = o.vib && t > o.vibAt ? o.vib * Math.min(1, (t - o.vibAt) / 0.4) : 0;
                const wob = Math.sin(TAU * 5.2 * Math.max(0, t - (o.vibAt || 0)));
                freq = f * Math.pow(2, (-0.35 * Math.exp(-t / 0.035) + vibAmt * wob) / 12);
                // the plunger "wah": opens on each note, and wobbles with the vibrato on the last
                const wah = smooth(t / 0.09) * (0.55 + 0.45 * Math.exp(-t / 0.15)) + (vibAmt ? 0.25 * wob * Math.min(1, (t - o.vibAt) / 0.4) : 0);
                lp.set(f * (1.1 + 6 * Math.max(0, wah) * env), 1.4, rate);
            }
            const d1 = freq / rate, d2 = freq * cents(4) / rate;
            p1 += d1;
            if (p1 >= 1) p1 -= 1;
            p2 += d2;
            if (p2 >= 1) p2 -= 1;
            const s = (2 * p1 - 1 - blep(p1, d1)) + (2 * p2 - 1 - blep(p2, d2)) * 0.7;
            lp.run(s);
            f1.run(lp.lp);
            f2.run(lp.lp);
            const y = (lp.lp + f1.bp * 0.8 + f2.bp * 0.5) * env * amp;
            L[s0 + i] += y;
            R[s0 + i] += y;
        }
    }

    GEN.sadtrombone = function (tr, rnd) {
        trombone(tr, rnd, 0.006, 0.36, 233.08, 1, {}); // B♭3
        trombone(tr, rnd, 0.426, 0.36, 220.0, 1, {}); // A3
        trombone(tr, rnd, 0.846, 0.36, 207.65, 1, {}); // A♭3
        trombone(tr, rnd, 1.266, 1.42, 196.0, 1.05, { vib: 0.45, vibAt: 0.18 }); // G3, waaah
        reverb(tr, { size: 0.6, damp: 0.4, wet: 0.25, pre: 0.01 });
    };

    GEN.boing = function (tr) {
        const rate = tr.rate;
        const [s0, len] = span(tr, 0.004, 0.88);
        const bp = new SVF(), bp2 = new SVF();
        const L = tr.L, R = tr.R;
        let ph = 0, ph2 = 0;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            const wob = Math.exp(-t / 0.28) * Math.sin(TAU * 11 * t);
            const f = 140 * (1 + 0.5 * (1 - Math.exp(-t / 0.04))) * (1 + 0.22 * wob);
            const dt = f / rate;
            ph += dt;
            if (ph >= 1) ph -= 1;
            ph2 += 2 * dt;
            if (ph2 >= 1) ph2 -= 1;
            if ((i & 15) === 0) {
                const fc = 900 + 700 * wob + 600 * Math.exp(-t / 0.1);
                bp.set(fc, 5, rate);
                bp2.set(fc * 2.2, 4, rate);
            }
            const buzz = (ph < 0.18 ? 1 : -1) + blep(ph, dt) - blep((ph + 0.82) % 1, dt);
            bp.run(buzz);
            bp2.run(buzz);
            const env = Math.min(1, t / 0.003) * Math.exp(-t / 0.3) * Math.min(1, (len - i) / (0.02 * rate));
            const y = (bp.bp * 0.9 + bp2.bp * 0.4 + Math.sin(TAU * ph2) * 0.35) * env;
            L[s0 + i] += y;
            R[s0 + i] += y;
        }
    };

    GEN.crickets = function (tr, rnd) {
        const rate = tr.rate, L = tr.L, R = tr.R;
        const bugs = [
            { f: 4450, period: 0.58, pulses: 3, pan: -0.55, amp: 1, off: 0.04 },
            { f: 4980, period: 0.67, pulses: 4, pan: 0.5, amp: 0.7, off: 0.31 },
            { f: 5300, period: 0.81, pulses: 3, pan: 0.05, amp: 0.4, off: 0.55 },
        ];
        for (const b of bugs) {
            const pg = panLR(b.pan);
            for (let t = b.off; t < 3.0; t += b.period * (0.95 + rnd() * 0.1)) {
                for (let p = 0; p < b.pulses; p++) {
                    const [s0, len] = span(tr, t + p * 0.034, 0.018);
                    const f = b.f * (1 + 0.004 * (rnd() - 0.5));
                    const a = b.amp * (p === b.pulses - 1 ? 0.75 : 1);
                    for (let i = 0; i < len; i++) {
                        const e = Math.sin(Math.PI * i / len);
                        const w = TAU * f * i / rate;
                        const y = (Math.sin(w) + 0.12 * Math.sin(2 * w)) * e * e * a;
                        L[s0 + i] += y * pg[0];
                        R[s0 + i] += y * pg[1];
                    }
                }
            }
        }
        noise(tr, rnd, 0, 3.2, { mode: 'lp', f: 400, q: 0.7, amp: 0.05, attack: 0.3, release: 0.3, wide: true });
        reverb(tr, { size: 0.7, damp: 0.5, wet: 0.25, pre: 0.02 });
    };

    GEN.cashregister = function (tr, rnd) {
        clank(tr, rnd, 0.006, 2.6, 3100, 0.007, -0.1); // the key
        [0.045, 0.062, 0.071, 0.088, 0.1, 0.114].forEach((t) => {
            clank(tr, rnd, t, 1.0 + rnd() * 0.9, 1400 + rnd() * 2600, 0.005 + rnd() * 0.007, (rnd() * 2 - 1) * 0.3);
        });
        noise(tr, rnd, 0.03, 0.1, { mode: 'bp', f: 900, q: 0.9, amp: 0.9, attack: 0.02, release: 0.05 }); // the drawer sliding
        drum(tr, rnd, 0.125, 0.9, 0, 140, 90, 0.02, 0.05, 0.8); // … and stopping
        const f0 = 2170;
        [[1, 0.6, 0.7], [2.32, 0.28, 0.45], [4.25, 0.15, 0.28], [6.63, 0.08, 0.16]].forEach(([r, a, tau]) => {
            partial(tr, 0.13, f0 * r, a, tau, -0.1, 0.0008);
            partial(tr, 0.13, f0 * r + 2.5, a * 0.6, tau, 0.1, 0.0008);
        });
        for (let k = 0; k < 8; k++) {
            partial(tr, 0.15 + rnd() * 0.3, 4500 + rnd() * 4000, 0.05 + rnd() * 0.1, 0.03 + rnd() * 0.05, rnd() * 2 - 1, 0.0005);
        }
        reverb(tr, { size: 0.5, damp: 0.4, wet: 0.25, pre: 0.006 });
    };

    GEN.recordscratch = function (tr, rnd) {
        const rate = tr.rate;
        // a couple of seconds of "music" on the record: a chord, a beat and a sung "aah"
        const srcN = Math.round(2.2 * rate);
        const src = new Float32Array(srcN);
        const chord = [110, 164.81, 220, 261.63];
        const ph = chord.map(() => rnd());
        const vf = [new SVF(700, 5, rate), new SVF(1150, 8, rate)];
        let vp = 0;
        for (let i = 0; i < srcN; i++) {
            const t = i / rate;
            let s = 0;
            chord.forEach((f, k) => {
                ph[k] += f / rate;
                if (ph[k] >= 1) ph[k] -= 1;
                s += (2 * ph[k] - 1) * 0.18;
            });
            vp += 196 / rate;
            if (vp >= 1) vp -= 1;
            vf[0].run(2 * vp - 1);
            vf[1].run(2 * vp - 1);
            s += (vf[0].bp + vf[1].bp * 0.6) * 0.8;
            const beat = t % 0.25;
            s += Math.sin(TAU * (60 * beat + 400 * (1 - Math.exp(-beat / 0.01)) * 0.01)) * Math.exp(-beat / 0.08) * 0.9;
            src[i] = s;
        }
        const lp = new SVF(4500, 0.7, rate);
        for (let i = 0; i < srcN; i++) src[i] = lp.run(src[i]);
        // the hand on the record: velocity in record-seconds per second
        const moves = [[0, 1], [0.035, 1], [0.09, -2.4], [0.15, -4.6], [0.2, -0.3], [0.27, 3.8], [0.33, 2.6], [0.39, -0.4], [0.48, -2.2], [0.56, -0.1], [0.75, 0]];
        const hp = new SVF(2000, 0.7, rate);
        const L = tr.L, R = tr.R;
        const [s0, len] = span(tr, 0.004, 0.74);
        let pos = 1.0;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            const v = keyed(moves, t);
            pos += v / rate;
            const x = clamp(pos * rate, 0, srcN - 2);
            const j = Math.floor(x), fr = x - j;
            const s = src[j] + (src[j + 1] - src[j]) * fr;
            hp.run(rnd() * 2 - 1);
            const speed = Math.abs(v);
            const y = s * Math.min(1, speed * 0.75 + 0.04) + hp.hp * 0.05 * speed;
            L[s0 + i] += y;
            R[s0 + i] += y * 0.96;
        }
    };

    function smack(tr, rnd, t0, amp, f, tau) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, 0.06);
        const bp = new SVF(f, 2.2, rate);
        const L = tr.L, R = tr.R;
        let ph = 0;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            bp.run(rnd() * 2 - 1);
            ph += f * (0.35 + 0.75 * Math.exp(-t / 0.012)) / rate;
            const y = (bp.bp * 1.2 * Math.exp(-t / tau) + Math.sin(TAU * ph) * 0.6 * Math.exp(-t / 0.012)) * amp * Math.min(1, i / 10);
            L[s0 + i] += y;
            R[s0 + i] += y;
        }
    }

    GEN.kiss = function (tr, rnd) {
        noise(tr, rnd, 0.02, 0.11, { mode: 'bp', f: 700, q: 0.8, amp: 0.1, attack: 0.06, release: 0.03 }); // "mm"
        smack(tr, rnd, 0.13, 1.0, 1500, 0.006);
        smack(tr, rnd, 0.152, 0.45, 2300, 0.004);
        noise(tr, rnd, 0.15, 0.24, { mode: 'bp', f: 1100, f1: 700, q: 1.0, amp: 0.16, attack: 0.012, release: 0.2 }); // "wah"
        reverb(tr, { size: 0.3, damp: 0.5, wet: 0.15, pre: 0.003, scale: 0.5 });
    };

    function thump(tr, rnd, t0, amp, f0, f1, tau) {
        const rate = tr.rate;
        const [s0, len] = span(tr, t0, tau * 8);
        const lp = new SVF(160, 0.8, rate);
        const L = tr.L, R = tr.R;
        let ph = 0;
        for (let i = 0; i < len; i++) {
            const t = i / rate;
            ph += (f1 + (f0 - f1) * Math.exp(-t / 0.03)) / rate;
            if (ph >= 1) ph -= 1;
            lp.run(rnd() * 2 - 1);
            const env = (1 - Math.exp(-t / 0.006)) * Math.exp(-t / tau);
            const y = Math.tanh(2.5 * (Math.sin(TAU * ph) + lp.lp * 1.5) * env) * amp;
            L[s0 + i] += y;
            R[s0 + i] += y;
        }
    }

    GEN.heartbeat = function (tr, rnd) {
        for (const t of [0.04, 0.84]) {
            thump(tr, rnd, t, 1, 75, 48, 0.07); // lub
            thump(tr, rnd, t + 0.19, 0.72, 92, 58, 0.055); // dub
        }
        tr.filter('lp', 900, 0.707);
        reverb(tr, { size: 0.3, damp: 0.6, wet: 0.12, pre: 0.003, scale: 0.5 });
    };

    // How long the end fade is (most sounds have died away; these are still ringing)
    const FADE_OUT = { applause: 0.45, cheer: 0.4, gong: 0.7, suspense: 0.08, crickets: 0.3, drumroll: 0.35, tada: 0.25, fanfare: 0.25, bell: 0.3, sparkle: 0.3 };

    // ------------------------------------------------------------------
    // Rendering, caching
    // ------------------------------------------------------------------

    /** DC blocker, fades, a NaN guard and normalising to -1 dBFS peak. */
    function finish(tr, fadeOut) {
        const { L, R, n, rate } = tr;
        const a = Math.exp(-TAU * 15 / rate);
        for (const ch of [L, R]) {
            let x1 = 0, y1 = 0;
            for (let i = 0; i < n; i++) {
                let x = ch[i];
                if (!Number.isFinite(x)) x = 0;
                const y = x - x1 + a * y1;
                x1 = x;
                y1 = y;
                ch[i] = y;
            }
        }
        const fi = Math.max(1, Math.round(0.0015 * rate));
        const fo = Math.max(1, Math.round(fadeOut * rate));
        for (let i = 0; i < n; i++) {
            let g = 1;
            if (i < fi) g = Math.sin(Math.PI / 2 * i / fi);
            const left = n - 1 - i;
            if (left < fo) g *= Math.sin(Math.PI / 2 * left / fo);
            if (g !== 1) {
                L[i] *= g;
                R[i] *= g;
            }
        }
        const p = tr.peak();
        const k = p > 0 ? PEAK / p : 0;
        for (let i = 0; i < n; i++) {
            L[i] *= k;
            R[i] *= k;
        }
    }

    function render(key, rate) {
        const def = Meet.SFX[key];
        const tr = new Track(rate, Math.round(def.seconds * rate));
        GEN[key](tr, seeded(hashKey(key)));
        finish(tr, FADE_OUT[key] || 0.04);
        return { left: tr.L, right: tr.R };
    }

    const known = (key) => typeof key === 'string' && own(Meet.SFX, key) && own(GEN, key);
    const buffers = new Map();
    const samples = new Map();

    /** The sound as { left, right } Float32Arrays at `rate` (null for an unknown key). */
    Meet.sfxSamples = function (key, rate) {
        if (!known(key)) return null;
        rate = Math.round(rate) || 48000;
        const id = key + '@' + rate;
        const buf = buffers.get(id);
        if (buf) return { left: buf.getChannelData(0), right: buf.getChannelData(1) };
        if (!samples.has(id)) samples.set(id, render(key, rate));
        return samples.get(id);
    };

    /** The sound as a stereo AudioBuffer at ctx.sampleRate (null for an unknown key). */
    Meet.sfxBuffer = function (ctx, key) {
        if (!ctx || !known(key)) return null;
        const rate = ctx.sampleRate;
        const id = key + '@' + rate;
        if (buffers.has(id)) return buffers.get(id);
        const s = samples.get(id) || render(key, rate);
        samples.delete(id);
        const buf = ctx.createBuffer(2, s.left.length, rate);
        buf.copyToChannel(s.left, 0);
        buf.copyToChannel(s.right, 1);
        buffers.set(id, buf);
        return buf;
    };

    /** Renders every sound (or `keys`) for ctx one at a time in idle moments. Resolves when done. */
    Meet.sfxPrewarm = function (ctx, keys) {
        const list = (keys || Object.keys(Meet.SFX)).filter(known);
        const idle = window.requestIdleCallback || ((fn) => setTimeout(fn, 30));
        return new Promise((resolve) => {
            const next = () => {
                const key = list.shift();
                if (!key) {
                    resolve();
                    return;
                }
                try {
                    Meet.sfxBuffer(ctx, key);
                } catch (e) {
                    // a sound that fails to render just renders on its first press instead
                }
                idle(next);
            };
            idle(next);
        });
    };
})();
