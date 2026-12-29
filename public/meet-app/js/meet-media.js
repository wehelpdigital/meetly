/*
 * Meetly meeting room (ported from DS AXIS Meet): this browser's camera, microphone, screens and sound.
 *
 *   Meet.media     the mic and camera (with background blur / replacement,
 *                  skin smoothing and a light touch-up), screen shares and extra cameras
 *   Meet.audio     one AudioContext: what this person hears (sound effects,
 *                  music, media) and the recording's mix (every voice too)
 *   Meet.levels    how loud each person is right now, and who is talking
 *   Meet.music     the room's background music, in time with everyone
 *   Meet.mediaEls  pictures and videos the host put on the stage
 *
 * The Studio's audio mixer (meet-mixer.js) sets the levels of the buses here
 * (A.musicMix, A.clips, A.media, A.sfx, each voice's recording gain) and may
 * send my voice through Web Audio: M.micRaw is the microphone, M.micTrack
 * the track the connections send (the same track until the mixer is needed).
 *
 * Background replacement cuts the person out with MediaPipe's selfie
 * segmenter (loaded from a CDN only when someone picks a background), then
 * draws them over a blur of their room or a picture. The result is a canvas
 * stream, so the others and the recording see the same thing.
 *
 * The models run in a worker (meet-vision.js) when the browser can, so they
 * never freeze the page; else in the page, as before.
 *
 * A background, a face filter or skin smoothing is got ready before it shows:
 * the model loads, then looks at the camera out of sight (its first look takes
 * a second or two while the graphics card gets ready), and a picture background
 * is painted (in a worker too: meet-backgrounds.js). Meanwhile the others keep seeing the camera as it was, and this
 * person sees "Getting … ready" over their own picture (M.preparing, the
 * 'fx-prep' event). Only then does the effect switch on, without a stall.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const clamp = Meet.clamp;

    // ------------------------------------------------------------------
    // Sound: one AudioContext for the page
    // ------------------------------------------------------------------

    const A = Meet.audio = { ctx: null };
    /**
     * The recording's mix as it plays, for an encoder that cannot read its
     * track (Firefox, Safari: meet-encode.js). fn(plane, n, sampleRate): n
     * frames of stereo, the left channel then the right, about 21 ms at a time,
     * silence included. Resolves with {stop()}.
     */
    let tapReady = null;
    A.tap = async function (fn) {
        const ctx = A.init();
        if (!tapReady) {
            const src = [
                'class Tap extends AudioWorkletProcessor {',
                '  constructor() { super(); this.fresh(); }',
                '  fresh() { this.l = new Float32Array(4096); this.r = new Float32Array(4096); this.n = 0; }',
                '  process(inputs) {',
                '    const ch = inputs[0] || [], k = ch[0] ? ch[0].length : 128;',
                '    if (ch[0]) { this.l.set(ch[0], this.n); this.r.set(ch[1] || ch[0], this.n); }',
                '    this.n += k;',
                '    if (this.n >= 1024) { const out = new Float32Array(this.n * 2); out.set(this.l.subarray(0, this.n)); out.set(this.r.subarray(0, this.n), this.n); this.port.postMessage(out, [out.buffer]); this.fresh(); }',
                '    return true;',
                '  }',
                '}',
                'registerProcessor("meet-tap", Tap);',
            ].join('\n');
            tapReady = ctx.audioWorklet.addModule(URL.createObjectURL(new Blob([src], { type: 'application/javascript' }))).catch((e) => {
                tapReady = null;
                throw e;
            });
        }
        await tapReady;
        const node = new AudioWorkletNode(ctx, 'meet-tap', { numberOfInputs: 1, numberOfOutputs: 1, outputChannelCount: [1], channelCount: 2, channelCountMode: 'explicit', channelInterpretation: 'speakers' });
        node.port.onmessage = (e) => fn(e.data, e.data.length / 2, ctx.sampleRate);
        // pulled by the speakers, without a sound
        const silent = ctx.createGain();
        silent.gain.value = 0;
        A.recIn.connect(node);
        node.connect(silent).connect(ctx.destination);
        return {
            stop() {
                node.port.onmessage = null;
                try {
                    A.recIn.disconnect(node);
                } catch (e) { /* already */ }
                node.disconnect();
                silent.disconnect();
            },
        };
    };
    A.init = function () {
        if (A.ctx) return A.ctx;
        // 48 kHz when the browser agrees; iPhones can refuse a fixed rate, and that must
        // never stop the camera and microphone from starting
        const AC = window.AudioContext || window.webkitAudioContext;
        let made = null;
        for (const opts of [{ latencyHint: 'interactive', sampleRate: 48000 }, { latencyHint: 'interactive' }, undefined]) {
            try {
                made = opts ? new AC(opts) : new AC();
                break;
            } catch (e) { /* the next, plainer way */ }
        }
        const ctx = A.ctx = made;
        A.out = ctx.createGain();                 // what this person hears from the page (not the voices: those play in <audio>)
        A.out.connect(ctx.destination);
        A.rec = ctx.createMediaStreamDestination(); // the recording's mix
        A.recIn = ctx.createGain();                 // everything bound for the recording passes here (the mixer's master meter)
        A.recIn.connect(A.rec);
        A.voices = ctx.createGain();
        A.voices.connect(A.recIn);
        // sound effects and music: one level for what I hear (mine to set) and one for the
        // recording (the recording host's), so a loud clap can be turned down either way
        const prefs = (Meet.media && Meet.media.prefs) || {};
        A.sfx = ctx.createGain();
        A.sfxHear = ctx.createGain();
        A.sfxHear.gain.value = A.level(prefs.sfxVol, 0.4);
        A.sfxRec = ctx.createGain();
        A.sfxRec.gain.value = A.level(prefs.sfxRecVol, 0.45);
        A.sfx.connect(A.sfxHear).connect(A.out);
        A.sfx.connect(A.sfxRec).connect(A.recIn);
        // music: the room's level and the ducking (A.music), then the mixer's fader (A.musicMix)
        A.music = ctx.createGain();
        A.music.gain.value = 0.35;
        A.musicMix = ctx.createGain();
        A.musicHear = ctx.createGain();
        A.musicHear.gain.value = A.level(prefs.musicVol, 1);
        A.music.connect(A.musicMix);
        A.musicMix.connect(A.musicHear).connect(A.out);
        A.musicMix.connect(A.recIn);
        A.media = ctx.createGain();
        A.media.connect(A.out);
        A.media.connect(A.recIn);
        // the Studio's video clips (meet-scenes.js)
        A.clips = ctx.createGain();
        A.clips.connect(A.out);
        A.clips.connect(A.recIn);
        Meet.emit('audio-ready', ctx);
        return ctx;
    };
    A.level = (v, def) => (v === undefined || v === null || v === '' || isNaN(Number(v)) ? def : Meet.clamp(Number(v), 0, 1));
    /** kind: sfx (what I hear) | sfxRec (in the recording) | music (what I hear); v 0..1, kept in this browser. */
    A.setVolume = function (kind, v) {
        A.init();
        v = Meet.clamp(Number(v) || 0, 0, 1);
        const node = { sfx: A.sfxHear, sfxRec: A.sfxRec, music: A.musicHear }[kind];
        if (node) node.gain.setTargetAtTime(v, A.ctx.currentTime, 0.03);
        const key = { sfx: 'sfxVol', sfxRec: 'sfxRecVol', music: 'musicVol' }[kind];
        if (key && Meet.media) {
            Meet.media.prefs[key] = v;
            Meet.media.savePrefs();
        }
    };
    A.volume = function (kind) {
        const p = (Meet.media && Meet.media.prefs) || {};
        return kind === 'sfxRec' ? A.level(p.sfxRecVol, 0.45) : kind === 'music' ? A.level(p.musicVol, 1) : A.level(p.sfxVol, 0.4);
    };
    A.resume = function () {
        A.init();
        if (A.ctx.state !== 'running') A.ctx.resume().catch(() => null);
    };
    /** Mute what the page plays for me (sound effects, music, media); the recording still gets them. */
    A.setHearEffects = function (on) {
        A.init();
        A.out.gain.value = on ? 1 : 0;
    };

    const sfxCache = new Map();
    /**
     * A sound file as an AudioBuffer, fetched and decoded once (null when it cannot be; the next
     * press tries again).
     */
    A.sfxFile = function (url) {
        A.init();
        if (!sfxCache.has(url)) {
            sfxCache.set(url, fetch(url, { credentials: 'same-origin' })
                .then((r) => (r.ok ? r.arrayBuffer() : Promise.reject(new Error('HTTP ' + r.status))))
                .then((b) => A.ctx.decodeAudioData(b))
                .catch(() => {
                    sfxCache.delete(url);
                    return null;
                }));
        }
        return sfxCache.get(url);
    };
    /**
     * A sound effect for everyone: a built-in key (made here or recorded, meet-sfx.js), or {url} of
     * a sound from the library. It goes to what I hear and into the recording's mix.
     */
    A.playSfx = async function (key, volume) {
        A.init();
        A.resume();
        let buf = null;
        const recorded = typeof key === 'string' && Meet.sfxUrl ? Meet.sfxUrl(key) : null;
        if (recorded) buf = await A.sfxFile(recorded);
        else if (typeof key === 'string' && Meet.sfxBuffer) buf = Meet.sfxBuffer(A.ctx, key);
        if (!buf && !recorded && typeof key === 'string' && window.Studio && Studio.sfxBuffer) buf = Studio.sfxBuffer(A.ctx, key);
        if (!buf && key && key.url) buf = await A.sfxFile(key.url);
        if (!buf) return;
        const src = A.ctx.createBufferSource();
        src.buffer = buf;
        const g = A.ctx.createGain();
        g.gain.value = volume === undefined ? 1 : volume;
        src.connect(g);
        g.connect(A.sfx);
        src.start();
    };

    // ------------------------------------------------------------------
    // Levels: who is talking (the stage's speaking ring, the active
    // speaker for layouts, and the recording's speaker timeline)
    // ------------------------------------------------------------------

    const L = Meet.levels = { meters: new Map(), level: new Map(), speaking: new Set(), active: null };
    /**
     * Listens to a voice (or a shared screen's sound): its level (before the
     * mixer's fader, so who is talking stays right) and, through its own
     * gain (the mixer's fader for that channel), into the recording.
     */
    L.watch = function (id, track) {
        L.unwatch(id);
        if (!track) return;
        A.init();
        const src = A.ctx.createMediaStreamSource(new MediaStream([track]));
        const an = A.ctx.createAnalyser();
        an.fftSize = 512;
        an.smoothingTimeConstant = 0.3;
        src.connect(an);
        const gain = A.ctx.createGain();
        gain.gain.value = Meet.mixer ? Meet.mixer.recGain(id) : 1;
        src.connect(gain).connect(A.voices); // into the recording
        L.meters.set(id, { src, an, gain, buf: new Float32Array(an.fftSize), since: 0, quietSince: 0, on: false });
        Meet.emit('level-watch', id);
    };
    L.unwatch = function (id) {
        const m = L.meters.get(id);
        if (!m) return;
        try {
            m.src.disconnect();
            if (m.gain) m.gain.disconnect();
        } catch (e) { /* gone */ }
        L.meters.delete(id);
        L.level.delete(id);
        L.speaking.delete(id);
    };
    let activeSince = 0;
    function tickLevels() {
        const now = performance.now();
        let loudest = null, loud = 0;
        for (const [id, m] of L.meters) {
            m.an.getFloatTimeDomainData(m.buf);
            let sum = 0;
            for (let i = 0; i < m.buf.length; i++) sum += m.buf[i] * m.buf[i];
            const rms = Math.sqrt(sum / m.buf.length);
            const lv = clamp(rms * 7, 0, 1);
            L.level.set(id, (L.level.get(id) || 0) * 0.5 + lv * 0.5);
            if (lv > 0.09) {
                m.quietSince = 0;
                if (!m.since) m.since = now;
                if (!m.on && now - m.since > 150) {
                    m.on = true;
                    L.speaking.add(id);
                }
            } else {
                m.since = 0;
                if (!m.quietSince) m.quietSince = now;
                if (m.on && now - m.quietSince > 650) {
                    m.on = false;
                    L.speaking.delete(id);
                }
            }
            if (m.on && lv > loud) {
                loud = lv;
                loudest = id;
            }
        }
        // the active speaker changes only after the new one has talked a moment
        if (loudest && loudest !== L.active && (!L.active || !L.speaking.has(L.active) || now - activeSince > 1400)) {
            L.active = loudest;
            activeSince = now;
            Meet.emit('speaker', loudest);
        } else if (loudest === L.active) {
            activeSince = Math.min(activeSince, now);
        }
        // music steps back while people talk
        if (A.music && Meet.music.duck) {
            const target = (L.speaking.size ? 0.4 : 1) * Meet.music.volume;
            A.music.gain.setTargetAtTime(target, A.ctx.currentTime, L.speaking.size ? 0.08 : 0.6);
        }
    }
    setInterval(tickLevels, 90);

    // ------------------------------------------------------------------
    // Camera processing: background blur / replacement and touch-up
    // ------------------------------------------------------------------

    // Safari (iPhones, iPads, Macs) draws no canvas filters. There a blur is a down-and-up scale, and the
    // colour looks are mixed in with blend modes (Meet.filters.paintLook): close to the filters, not the same
    const CAN_FILTER = (function () {
        try {
            const x = document.createElement('canvas').getContext('2d');
            x.filter = 'blur(2px)';
            return x.filter === 'blur(2px)';
        } catch (e) {
            return false;
        }
    })();
    /** Draws src at x, y, w × h with a CSS filter look ('none': as it is), with or without canvas filters. */
    function drawLook(g, src, x, y, w, h, look) {
        const plain = !look || look === 'none';
        if (CAN_FILTER) g.filter = plain ? 'none' : look;
        g.drawImage(src, x, y, w, h);
        if (CAN_FILTER) g.filter = 'none';
        else if (!plain && Meet.filters && Meet.filters.paintLook) Meet.filters.paintLook(g, x, y, w, h, look);
    }

    // seg: the segmenter, in a worker (segInWorker: a Meet.vision model) or in the page (MediaPipe's own)
    let seg = null, segInWorker = false, segLoading = null, segTs = 0, segWarm = false, segWarming = null;
    /** A time for the segmenter's next look: it wants them always rising. */
    function segStamp() {
        let ts = performance.now();
        if (ts <= segTs) ts = segTs + 1;
        segTs = ts;
        return ts;
    }
    /** A frame for the page to show "Getting … ready" before the graphics card gets busy. */
    const painted = () => new Promise((res) => requestAnimationFrame(() => setTimeout(res, 0)));
    /**
     * Loads the segmenter and has it look at the camera (a still, the size drawBase uses) twice:
     * the first look is when the graphics card builds what it needs, a second or two.
     */
    function warmSegmenter(video) {
        if (segWarm) return Promise.resolve(seg);
        if (segWarming) return segWarming;
        segWarming = (async () => {
            await loadSegmenter();
            if (segWarm) return seg; // the worker warmed it as it loaded
            await painted();
            const vw = (video && video.videoWidth) || 640, vh = (video && video.videoHeight) || 360;
            const c = document.createElement('canvas');
            c.width = 320;
            c.height = Math.max(2, Math.round((320 * vh) / vw));
            const g = c.getContext('2d');
            g.fillStyle = '#808080';
            g.fillRect(0, 0, c.width, c.height);
            try {
                if (video && video.readyState >= 2) g.drawImage(video, 0, 0, c.width, c.height);
            } catch (e) { /* the grey will do */ }
            for (let i = 0; i < 2; i++) seg.segmentForVideo(c, segStamp(), () => null);
            segWarm = true;
            return seg;
        })();
        segWarming.catch(() => null).then(() => (segWarming = null));
        return segWarming;
    }
    function loadSegmenter() {
        if (seg && seg.dead) {
            seg = null; // its worker stopped (a lost graphics card): a new one
            segInWorker = segWarm = false;
        }
        if (seg) return Promise.resolve(seg);
        if (segLoading) return segLoading;
        const cfg = C.segmenter || {};
        const wasm = cfg.wasm || 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14/wasm';
        const bundle = cfg.bundle || wasm.replace(/\/wasm\/?$/, '/vision_bundle.mjs');
        const model = cfg.model || 'https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite';
        segLoading = (async () => {
            if (Meet.vision && Meet.vision.supported()) {
                try {
                    const m = await Meet.vision.open('seg', { bundle, wasm, model, w: 320, h: 180 });
                    seg = m;
                    segInWorker = true;
                    segWarm = true;
                    return seg;
                } catch (e) {
                    console.warn('Meet: the background model could not run in a worker, so it runs in the page', e);
                }
            }
            const vision = await import(bundle);
            const files = await vision.FilesetResolver.forVisionTasks(wasm);
            const make = (delegate) => vision.ImageSegmenter.createFromOptions(files, {
                baseOptions: { modelAssetPath: model, delegate },
                runningMode: 'VIDEO', outputCategoryMask: false, outputConfidenceMasks: true,
            });
            try {
                seg = await make('GPU');
            } catch (e) {
                seg = await make('CPU');
            }
            return seg;
        })();
        segLoading.catch(() => (segLoading = null));
        return segLoading;
    }

    /**
     * Draws the camera into a canvas with the chosen background, look and fun filter;
     * its captureStream is what is sent. bg: {mode: 'none'|'blur'|'blur-strong'|'image', key?, img?};
     * filter: a Meet.filters entry (meet-filters.js) or null; smooth: skin smoothing 0..1
     * (meet-beauty.js), done to the camera first so the background and the filter sit on top.
     */
    class CamProcessor {
        constructor() {
            this.video = Meet.pool(document.createElement('video')); // in the page: iPhone Safari draws nothing otherwise
            this.out = document.createElement('canvas');
            this.g = this.out.getContext('2d');
            this.person = document.createElement('canvas');
            this.pg = this.person.getContext('2d');
            this.segIn = document.createElement('canvas');
            this.sg = this.segIn.getContext('2d', { willReadFrequently: false });
            this.maskC = document.createElement('canvas');
            this.mg = this.maskC.getContext('2d');
            this.bg = { mode: 'none' };
            this.light = 0;
            this.smooth = 0;
            this.filter = null;
            this.fx = null; // the filter's renderer, made on first use
            this.faces = null; // the face tracker the skin smoothing and the filter share
            this.beauty = null; // the skin smoother, made on first use
            this.prev = null;
            this.img = null;
            this.ticker = null;
            this.track = null;
            this.slow = 0;
            this.mask = null;     // the latest mask from the worker: {conf, mw, mh}
            this.segBusy = false; // a frame is with the worker
            // a real green (or blue) screen behind the person: the colour is keyed out instead of the
            // segmenter finding the person (sharper hair, lighter on the computer). {on, color: [r, g, b], sim: 0..1}
            this.chroma = { on: false, color: [0, 177, 64], sim: 0.16 };
            this.ckC = null;
        }
        /** Keying by colour, when a picture goes behind a person in front of a real green screen. */
        keyed() {
            return !!(this.chroma && this.chroma.on && this.bg.mode === 'image');
        }
        /**
         * The mask of a real green screen: how far each pixel's colour (Cb, Cr: hue without brightness,
         * so the screen's shadows still count) is from the screen's, at 480 px wide and scaled up.
         */
        chromaMask(v, W, H) {
            const mw = 480, mh = Math.max(2, Math.round(480 * H / W));
            if (!this.ckC) {
                this.ckC = document.createElement('canvas');
                this.ckG = this.ckC.getContext('2d', { willReadFrequently: true });
            }
            if (this.ckC.width !== mw || this.ckC.height !== mh) {
                this.ckC.width = mw;
                this.ckC.height = mh;
                this.ckConf = new Float32Array(mw * mh);
            }
            this.ckG.drawImage(v, 0, 0, mw, mh);
            const d = this.ckG.getImageData(0, 0, mw, mh).data, conf = this.ckConf;
            const [kr, kg, kb] = this.chroma.color;
            const kcb = -0.168736 * kr - 0.331264 * kg + 0.5 * kb, kcr = 0.5 * kr - 0.418688 * kg - 0.081312 * kb;
            const sim = clamp(Number(this.chroma.sim) || 0.16, 0.04, 0.45) * 255, soft = 0.1 * 255;
            for (let i = 0, n = mw * mh; i < n; i++) {
                const r = d[i * 4], g = d[i * 4 + 1], b = d[i * 4 + 2];
                const cb = -0.168736 * r - 0.331264 * g + 0.5 * b - kcb, cr = 0.5 * r - 0.418688 * g - 0.081312 * b - kcr;
                const dist = Math.sqrt(cb * cb + cr * cr);
                const a = clamp((dist - sim) / soft, 0, 1);
                conf[i] = 0.38 + a * 0.42; // compose's edge curve maps 0.38..0.80 to clear..solid
            }
            return { conf, mw, mh };
        }
        /** The screen's colour, read from the frame's top corners (where the screen nearly always is). */
        sampleChroma(v) {
            const W = v.videoWidth, H = v.videoHeight;
            if (!W || !H) return null;
            const c = document.createElement('canvas');
            c.width = 64;
            c.height = 36;
            const g = c.getContext('2d', { willReadFrequently: true });
            g.drawImage(v, 0, 0, 64, 36);
            const pts = [];
            for (const [x0, y0] of [[1, 1], [55, 1], [1, 10], [55, 10]]) {
                const d = g.getImageData(x0, y0, 8, 8).data;
                for (let i = 0; i < d.length; i += 4) pts.push([d[i], d[i + 1], d[i + 2]]);
            }
            const avg = [0, 1, 2].map((k) => Math.round(pts.reduce((s, p) => s + p[k], 0) / pts.length));
            return avg;
        }
        setSource(track) {
            this.video.srcObject = track ? new MediaStream([track]) : null;
            if (track) this.video.play().catch(() => null);
        }
        active() {
            return this.bg.mode !== 'none' || this.light > 0.01 || this.smooth > 0.01 || !!this.filter;
        }
        start() {
            if (this.ticker) return;
            if (!this.track) {
                this.out.width = 1280;
                this.out.height = 720;
                this.track = this.out.captureStream(30).getVideoTracks()[0];
            }
            this.ticker = Meet.ticker(30, () => this.frame());
        }
        stop() {
            if (this.ticker) this.ticker.stop();
            this.ticker = null;
        }
        /** Something new is drawn: how long frames take is measured afresh. */
        fresh() {
            this.avg = 0;
            this.minGap = 0;
            this.slow = 0;
            this.mask = null;
        }
        frame() {
            const v = this.video;
            if (!v.videoWidth || v.readyState < 2) return;
            // pace to what this computer manages, leaving the page room to breathe. A tick a few ms
            // early still draws: the ticker's 33 ms against a 33 ms gap skipped every other frame
            const t0 = performance.now();
            if (t0 - (this.lastRun || 0) < (this.minGap || 0) - 8) return;
            this.lastRun = t0;
            try {
                this.draw(v);
            } finally {
                // one slow frame (the graphics card busy, the tab in the background) counts as a little
                // slow, not as the new normal: taken whole, a 1.6 s one held the camera at a frame a
                // second or two for twenty seconds. Steady slowness still builds up within a few frames
                const cost = Math.min(performance.now() - t0, 3 * Math.max(this.avg || 0, 33));
                this.avg = this.avg ? this.avg * 0.85 + cost * 0.15 : Math.min(cost, 33); // the first frame of something new is often the slowest
                this.minGap = Math.max(1000 / 30, this.avg * 2.2);
                const heavy = this.avg > 110;
                if (heavy && this.bg.mode !== 'none' && seg && ++this.slow > 20) {
                    this.slow = 0;
                    this.avg = 0;
                    this.minGap = 0;
                    Meet.toast('warning', 'The background effect is too heavy for this computer, so it was turned off.');
                    M.setBackground({ mode: 'none' }).catch(() => null);
                } else if (heavy && this.bg.mode === 'none' && this.filter && ++this.slow > 30) {
                    this.slow = 0;
                    this.avg = 0;
                    this.minGap = 0;
                    Meet.toast('warning', 'The filter is too heavy for this computer, so it was turned off.');
                    M.setFilter(null).catch(() => null);
                } else if (heavy && this.bg.mode === 'none' && !this.filter && this.smooth > 0.01 && ++this.slow > 30) {
                    this.slow = 0;
                    this.avg = 0;
                    this.minGap = 0;
                    Meet.toast('warning', 'Skin smoothing is too heavy for this computer, so it was turned off.');
                    M.setSmooth(0).catch(() => null);
                } else if (!heavy) {
                    this.slow = 0;
                }
            }
        }
        draw(v) {
            if (this.faces) this.faces.frame++;
            this.drawBase(v);
            if (!this.filter || !Meet.filters) return;
            if (!this.fx) this.fx = Meet.filters.runner();
            try {
                this.fx.draw(this.g, v, this.out.width, this.out.height, this.filter, this.out, this.tracker());
            } catch (e) {
                // the filter skips this frame; the camera picture is already there
            }
        }
        /** The face tracker (meet-filters.js) the skin smoothing and the filter share: faces are looked for once a frame. */
        tracker() {
            if (!this.faces && Meet.filters && Meet.filters.tracker) this.faces = Meet.filters.tracker();
            return this.faces;
        }
        /** The camera with the skin smoothed (meet-beauty.js), or the camera as it is. */
        smoothed(v, W, H) {
            const FX = Meet.filters;
            if (this.smooth < 0.01 || !Meet.beauty || !FX || !FX.ready()) return v;
            if (!this.beauty || this.beauty.dead) this.beauty = Meet.beauty.create();
            const faces = this.tracker();
            if (!this.beauty || !faces) return v;
            try {
                return this.beauty.apply(v, W, H, faces.update(v, W, H), this.smooth) || v;
            } catch (e) {
                return v; // this frame goes out as it is
            }
        }
        drawBase(v) {
            const W = v.videoWidth, H = v.videoHeight;
            // each canvas checked on its own: the output starts at 1280×720, so a 1280×720
            // camera (most webcams) once left the cut-out canvas at its 300×150 default and
            // the person vanished behind the background
            if (this.out.width !== W || this.out.height !== H) {
                this.out.width = W;
                this.out.height = H;
            }
            if (this.person.width !== W || this.person.height !== H) {
                this.person.width = W;
                this.person.height = H;
            }
            const g = this.g;
            const touch = this.light > 0.01 ? 'brightness(' + (1 + this.light * 0.22).toFixed(3) + ') contrast(' + (1 + this.light * 0.06).toFixed(3) + ') saturate(' + (1 + this.light * 0.12).toFixed(3) + ')' : '';
            // a filter's colour grade (Noir, Vintage...) is drawn in the same pass as the camera
            this.grade = (this.filter && this.filter.look && this.filter.look.css) || '';
            const look = [touch, this.grade].filter(Boolean).join(' ') || 'none';
            const cam = this.smoothed(v, W, H);
            if (this.keyed()) {
                const m = this.chromaMask(v, W, H);
                this.compose(cam, W, H, m.conf, m.mw, m.mh, look);
                return;
            }
            if (this.bg.mode === 'none' || !seg) {
                drawLook(g, cam, 0, 0, W, H, look);
                if (this.bg.mode !== 'none' && !seg) loadSegmenter().catch(() => null);
                return;
            }
            const ts = segStamp();
            // the model looks at 256 px anyway: a small copy in means a small mask out (fast to read back),
            // and scaling the mask up gives the edges their softness
            const sw = 320, sh = Math.max(2, Math.round(320 * H / W));
            if (this.segIn.width !== sw || this.segIn.height !== sh) {
                this.segIn.width = sw;
                this.segIn.height = sh;
            }
            if (segInWorker) {
                // the worker looks at a copy of this frame while the last mask it sent cuts this one out
                // (a frame behind; the mask smoothing evens that out)
                if (seg.dead) {
                    seg = null; // a lost graphics card: loaded again (in the worker, so without a freeze)
                    segInWorker = segWarm = false;
                    this.mask = null;
                } else if (!this.segBusy) {
                    this.sg.drawImage(v, 0, 0, sw, sh);
                    this.segBusy = true;
                    const model = seg;
                    createImageBitmap(this.segIn).then((frame) => model.look(frame, ts)).then((d) => {
                        this.segBusy = false;
                        if (d && d.mask && model === seg && this.bg.mode !== 'none') this.mask = { conf: d.mask, mw: d.w, mh: d.h };
                    }, () => (this.segBusy = false));
                }
                if (this.mask) this.compose(cam, W, H, this.mask.conf, this.mask.mw, this.mask.mh, look);
                else drawLook(g, cam, 0, 0, W, H, look);
                return;
            }
            this.sg.drawImage(v, 0, 0, sw, sh);
            let done = false;
            try {
                seg.segmentForVideo(this.segIn, ts, (res) => {
                    const m = res && res.confidenceMasks && res.confidenceMasks[0];
                    if (!m) return;
                    this.compose(cam, W, H, m.getAsFloat32Array(), m.width, m.height, look);
                    done = true;
                });
            } catch (e) {
                // a lost GPU context or a bad frame: show the plain camera this time
            }
            if (!done) drawLook(g, cam, 0, 0, W, H, look);
        }
        compose(v, W, H, conf, mw, mh, look) {
            // the mask, smoothed over time (less shimmer at the edges) and sharpened a little
            if (this.maskC.width !== mw || this.maskC.height !== mh || !this.mdata) {
                this.maskC.width = mw;
                this.maskC.height = mh;
                this.mdata = this.mg.createImageData(mw, mh);
                this.prev = new Float32Array(mw * mh);
            }
            const px = this.mdata.data, prev = this.prev;
            for (let i = 0, n = mw * mh; i < n; i++) {
                const c = prev[i] * 0.35 + conf[i] * 0.65;
                prev[i] = c;
                const a = clamp((c - 0.38) / 0.42, 0, 1); // a firm edge: little of the room leaks around the person
                px[i * 4 + 3] = (a * a * (3 - 2 * a)) * 255;
            }
            this.mg.putImageData(this.mdata, 0, 0);
            const g = this.g, pg = this.pg;
            // the background
            g.save();
            if (this.bg.mode === 'image' && this.img) {
                const iw = this.img.width, ih = this.img.height, s = Math.max(W / iw, H / ih);
                const x = Math.max(0, (W - iw * s) / 2), y = Math.max(0, (H - ih * s) / 2);
                if (CAN_FILTER || !this.grade) drawLook(g, this.img, (W - iw * s) / 2, (H - ih * s) / 2, iw * s, ih * s, this.grade || 'none');
                else {
                    g.drawImage(this.img, (W - iw * s) / 2, (H - ih * s) / 2, iw * s, ih * s);
                    if (Meet.filters && Meet.filters.paintLook) Meet.filters.paintLook(g, x, y, Math.min(W, iw * s), Math.min(H, ih * s), this.grade);
                }
            } else if (CAN_FILTER) {
                const px2 = Math.round(Math.max(W, H) / (this.bg.mode === 'blur-strong' ? 50 : 110));
                g.filter = 'blur(' + px2 + 'px) ' + (look === 'none' ? '' : look);
                g.drawImage(v, -px2 * 2, -px2 * 2, W + px2 * 4, H + px2 * 4);
            } else {
                g.imageSmoothingEnabled = true;
                g.imageSmoothingQuality = 'high';
                drawLook(g, this.blurred(v, W, H, this.bg.mode === 'blur-strong'), 0, 0, W, H, look);
            }
            g.restore();
            // the person, cut out by the mask
            pg.globalCompositeOperation = 'source-over';
            pg.clearRect(0, 0, W, H);
            drawLook(pg, v, 0, 0, W, H, look);
            if (CAN_FILTER) pg.filter = 'blur(' + Math.max(1, Math.round(W / 640)) + 'px)'; // softer edges (else the small mask scaled up is soft already)
            pg.globalCompositeOperation = 'destination-in';
            pg.imageSmoothingEnabled = true;
            pg.drawImage(this.maskC, 0, 0, W, H);
            if (CAN_FILTER) pg.filter = 'none';
            pg.globalCompositeOperation = 'source-over';
            g.drawImage(this.person, 0, 0);
        }
        /**
         * The camera blurred without canvas filters (Safari): scaled down to a few dozen pixels and back up,
         * through a quarter-size step so it comes out soft rather than blocky. Cheap enough for a phone.
         */
        blurred(v, W, H, strong) {
            if (!this.blurMid) {
                this.blurMid = document.createElement('canvas');
                this.blurSmall = document.createElement('canvas');
            }
            const mid = this.blurMid, small = this.blurSmall, k = strong ? 44 : 20;
            const mw = Math.max(4, Math.round(W / 4)), mh = Math.max(4, Math.round(H / 4));
            const sw = Math.max(2, Math.round(W / k)), sh = Math.max(2, Math.round(H / k));
            if (mid.width !== mw || mid.height !== mh) {
                mid.width = mw;
                mid.height = mh;
            }
            if (small.width !== sw || small.height !== sh) {
                small.width = sw;
                small.height = sh;
            }
            const m = mid.getContext('2d'), sm = small.getContext('2d');
            m.imageSmoothingQuality = sm.imageSmoothingQuality = 'high';
            m.drawImage(v, 0, 0, mw, mh);
            sm.drawImage(mid, 0, 0, sw, sh);
            m.clearRect(0, 0, mw, mh);
            m.drawImage(small, 0, 0, mw, mh);
            return mid;
        }
    }

    // ------------------------------------------------------------------
    // Meet.media: my mic, camera, screens and extra cameras
    // ------------------------------------------------------------------

    const prefKey = 'meet:prefs';
    function loadPrefs() {
        try {
            return Object.assign({ micId: '', camId: '', spkId: '', bg: { mode: 'none' }, light: 0, smooth: 0, filter: '', noise: true, hearFx: true, chroma: null }, JSON.parse(localStorage.getItem(prefKey) || '{}'));
        } catch (e) {
            return { micId: '', camId: '', spkId: '', bg: { mode: 'none' }, light: 0, smooth: 0, filter: '', noise: true, hearFx: true, chroma: null };
        }
    }

    const M = Meet.media = {
        prefs: loadPrefs(),
        micStream: null, micRaw: null, micTrack: null, micOn: false, // micRaw: the microphone; micTrack: what is sent (see refreshSend)
        camRaw: null, camOn: false,
        proc: new CamProcessor(),
        camStream: window.MediaStream ? new MediaStream() : null, // what goes to the others: my mic + my (processed) camera (none in a browser without video calls)
        screens: [],                  // [{id, stream, label, kind: 'screen'|'cam2'}]
        devices: { mics: [], cams: [], spks: [] },
        facing: 'user',               // phones: the front ('user') or back ('environment') camera
    };
    M.savePrefs = function () {
        try {
            const p = Object.assign({}, M.prefs);
            if (p.bg && p.bg.mode === 'image' && p.bg.custom) p.bg = { mode: 'none' }; // an own picture is not kept
            localStorage.setItem(prefKey, JSON.stringify(p));
        } catch (e) { /* not kept */ }
    };

    M.listDevices = async function () {
        try {
            const all = await navigator.mediaDevices.enumerateDevices();
            M.devices = {
                mics: all.filter((d) => d.kind === 'audioinput'),
                cams: all.filter((d) => d.kind === 'videoinput'),
                spks: all.filter((d) => d.kind === 'audiooutput'),
            };
        } catch (e) { /* keep the old list */ }
        Meet.emit('devices', M.devices);
        return M.devices;
    };
    if (navigator.mediaDevices && navigator.mediaDevices.addEventListener) navigator.mediaDevices.addEventListener('devicechange', () => M.listDevices());

    /** The camera track the others get: processed when a background, touch-up or filter is on. */
    M.camTrack = function () {
        if (!M.camOn || !M.camRaw) return null;
        return M.proc.active() ? M.proc.track : M.camRaw.getVideoTracks()[0] || null;
    };

    function syncCamStream() {
        const want = [M.micTrack, M.camTrack()].filter(Boolean);
        if (!M.camStream) return;
        for (const t of M.camStream.getTracks()) if (!want.includes(t)) M.camStream.removeTrack(t);
        for (const t of want) if (!M.camStream.getTracks().includes(t)) M.camStream.addTrack(t);
        Meet.emit('local-tracks', { mic: M.micTrack, cam: M.camTrack() });
    }
    M.syncCamStream = syncCamStream;

    M.openMic = async function () {
        const id = M.prefs.micId;
        const stream = await navigator.mediaDevices.getUserMedia({
            audio: { deviceId: id ? { exact: id } : undefined, echoCancellation: true, noiseSuppression: !!M.prefs.noise, autoGainControl: true, channelCount: 1 },
        });
        if (M.micStream) M.micStream.getTracks().forEach((t) => t.stop());
        M.micStream = stream;
        const track = M.micRaw = stream.getAudioTracks()[0];
        track.enabled = M.micOn;
        track.addEventListener('ended', () => {
            if (M.micRaw !== track) return;
            M.micRaw = null;
            M.micOn = false;
            Meet.setMeta({ mic: false });
            M.refreshSend();
            Meet.emit('local-state');
            Meet.toast('warning', 'Your microphone stopped (unplugged or used by another app). Press the mic button to try again.');
        });
        Meet.levels.watch('me', track);
        M.listDevices();
        M.refreshSend(true);
        return track;
    };
    /**
     * The track the others get for my voice (M.micTrack): the microphone
     * itself, or the Studio mixer's mix of it with my extra audio inputs
     * (meet-mixer.js). The connections (meet-rtc) send whatever M.micTrack is
     * when 'local-tracks' fires.
     */
    M.refreshSend = function (force) {
        const want = (Meet.mixer && Meet.mixer.sendTrack ? Meet.mixer.sendTrack(M.micRaw) : M.micRaw) || null;
        if (want === M.micTrack && !force) return;
        M.micTrack = want;
        syncCamStream();
    };
    M.setMic = async function (on) {
        if (on && Meet.may && !Meet.may('guestsUnmute')) throw new Error(Meet.notAllowed.guestsUnmute);
        if (on && !M.micRaw) {
            M.micOn = true;
            try {
                await M.openMic();
            } catch (e) {
                M.micOn = false;
                Meet.emit('local-state');
                throw friendly(e, 'microphone');
            }
        }
        M.micOn = !!on;
        if (M.micRaw) M.micRaw.enabled = M.micOn;
        Meet.setMeta({ mic: M.micOn });
        Meet.emit('local-state');
    };

    /**
     * The camera, at 720p. On a phone with no camera picked, the front or back
     * camera is chosen by M.facing, and the old camera is let go first (phones
     * cannot keep two open).
     */
    M.openCam = async function () {
        const id = M.prefs.camId;
        const big = { width: { ideal: 1280 }, height: { ideal: 720 } };
        const pick = id ? { deviceId: { exact: id } } : Meet.mobile ? { facingMode: { ideal: M.facing } } : {};
        if (Meet.mobile && M.camRaw) {
            M.camRaw.getTracks().forEach((t) => t.stop());
            M.camRaw = null;
        }
        const stream = await navigator.mediaDevices.getUserMedia({
            video: Object.assign(pick, big, { frameRate: { ideal: 30, max: 30 } }),
        });
        if (M.camRaw) M.camRaw.getTracks().forEach((t) => t.stop());
        M.camRaw = stream;
        const track = stream.getVideoTracks()[0];
        M.proc.setSource(track);
        // unplugged, or taken by another app: say so instead of sending a frozen picture
        if (track) {
            track.addEventListener('ended', () => {
                if (!M.camRaw || M.camRaw.getVideoTracks()[0] !== track) return;
                M.setCam(false).catch(() => null);
                Meet.toast('warning', 'Your camera stopped (unplugged or used by another app). Turn it on again when it is free.');
            });
        }
        M.listDevices();
        return stream;
    };
    M.setCam = async function (on) {
        if (on && Meet.may && !Meet.may('guestsCamera')) throw new Error(Meet.notAllowed.guestsCamera);
        if (on) {
            try {
                await M.openCam();
            } catch (e) {
                M.camOn = false;
                Meet.emit('local-state');
                throw friendly(e, 'camera');
            }
            M.camOn = true;
            if (M.proc.active()) M.proc.start();
        } else {
            M.camOn = false;
            M.proc.stop();
            if (M.camRaw) M.camRaw.getTracks().forEach((t) => t.stop()); // the camera light goes off
            M.camRaw = null;
            M.proc.setSource(null);
        }
        Meet.setMeta({ cam: M.camOn });
        syncCamStream();
        Meet.emit('local-state');
    };
    M.switchMic = async function (id) {
        M.prefs.micId = id;
        M.savePrefs();
        if (M.micRaw) await M.openMic();
    };
    M.switchCam = async function (id) {
        M.prefs.camId = id;
        M.savePrefs();
        if (M.camOn) {
            await M.openCam();
            syncCamStream();
        }
    };
    /** Phones: the front camera ↔ the back camera (the picked device, if any, is forgotten). */
    M.flipCamera = async function () {
        M.facing = M.facing === 'user' ? 'environment' : 'user';
        M.prefs.camId = '';
        M.savePrefs();
        if (M.camOn) {
            try {
                await M.openCam();
            } catch (e) {
                M.facing = M.facing === 'user' ? 'environment' : 'user';
                throw friendly(e, 'camera');
            }
            if (M.proc.active()) M.proc.start();
            syncCamStream();
        }
        Meet.emit('local-state');
    };
    /** The picture is a mirror only for the front camera (text on a back-camera shot reads the right way). */
    M.mirrored = () => !(Meet.mobile && M.facing === 'environment' && !M.prefs.camId);
    M.setNoise = async function (on) {
        M.prefs.noise = !!on;
        M.savePrefs();
        if (M.micRaw) await M.openMic();
        Meet.emit('noise', M.prefs.noise);
    };
    M.setSpeaker = async function (id) {
        M.prefs.spkId = id;
        M.savePrefs();
        Meet.emit('speaker-device', id);
        if (A.ctx && A.ctx.setSinkId) A.ctx.setSinkId(id || '').catch(() => null);
    };

    // ------------------------------------------------------------------
    // Getting an effect ready before it shows (see the top of this file)
    // ------------------------------------------------------------------

    const asks = { bg: 0, filter: 0, smooth: 0 }; // the latest pick of each kind: an older one still loading is dropped
    const prepping = new Map();                   // kind → {ask, label}, while it gets ready
    M.preparing = null;                           // {kind: 'bg'|'filter'|'smooth', label} of the latest, or null
    function prepEmit() {
        const last = Array.from(prepping.entries()).pop();
        M.preparing = last ? { kind: last[0], label: last[1].label } : null;
        Meet.emit('fx-prep', M.preparing);
        Meet.emit('bg-loading', prepping.has('bg'));
        Meet.emit('fx-loading', prepping.has('filter'));
        Meet.emit('beauty-loading', prepping.has('smooth'));
    }
    function prepStart(kind, ask, label) {
        prepping.delete(kind); // to the end: the latest is the one shown
        prepping.set(kind, { ask, label });
        prepEmit();
    }
    /** Done (or dropped): only the pick that started it, or any when ask is undefined, ends it. */
    function prepEnd(kind, ask) {
        const x = prepping.get(kind);
        if (!x || (ask !== undefined && x.ask !== ask)) return;
        prepping.delete(kind);
        prepEmit();
    }
    const bgPrefs = (bg) => ({ mode: bg.mode, key: bg.key || null, custom: !!bg.img });

    /**
     * bg: {mode: 'none'|'blur'|'blur-strong'|'image', key?: a Meet.BACKGROUNDS key, custom?: true, img?: image}.
     * Like setFilter and setSmooth it resolves true once it is on, false when a later pick came first.
     */
    M.setBackground = async function (bg) {
        bg = bg || { mode: 'none' };
        const p = M.proc, ask = ++asks.bg;
        M.prefs.bg = bgPrefs(bg);
        M.savePrefs();
        let img = null;
        if (bg.mode !== 'none') {
            const label = bg.mode === 'image' ? ((bg.key && Meet.BACKGROUNDS && Meet.BACKGROUNDS[bg.key] && Meet.BACKGROUNDS[bg.key].label) || 'your picture') : 'the blur';
            prepStart('bg', ask, label);
            try {
                if (!(p.chroma.on && bg.mode === 'image')) await warmSegmenter(p.video); // a real green screen needs no segmenter
                if (bg.mode === 'image') {
                    if (bg.img) {
                        img = bg.img;
                    } else if (bg.key && Meet.paintBackgroundAsync) {
                        img = await Meet.paintBackgroundAsync(bg.key, 1280, 720, Meet.brandColors ? Meet.brandColors() : {}); // in a worker: the page does not wait
                    } else if (bg.key && Meet.paintBackground) {
                        await painted();
                        img = Meet.paintBackground(bg.key, 1280, 720, Meet.brandColors ? Meet.brandColors() : {});
                    }
                    if (!img) bg = { mode: 'none' };
                }
            } catch (e) {
                if (ask === asks.bg) {
                    M.prefs.bg = bgPrefs(p.bg); // what is on stays on
                    M.savePrefs();
                    Meet.emit('local-state');
                }
                throw new Error('Background effects could not start on this device (' + (e.message || 'the segmenter did not load') + ').');
            } finally {
                prepEnd('bg', ask);
            }
            if (ask !== asks.bg) return false; // another one was picked meanwhile
        } else {
            prepEnd('bg');
        }
        const was = p.active();
        p.bg = bg;
        if (img) p.img = img;
        p.fresh();
        syncAfterProc(was);
        return true;
    };
    /**
     * A real green (or blue) screen behind me: o = {on, color: '#rrggbb' | 'auto' (read from the picture's
     * top corners), sim: 0..1 how much colour around the screen's counts as the screen}.
     */
    M.setChroma = async function (o) {
        const p = M.proc, cur = p.chroma;
        const next = Object.assign({}, cur, o || {});
        if (o && o.color === 'auto') next.color = p.sampleChroma(p.video) || cur.color;
        else if (o && typeof o.color === 'string') {
            const m = /^#?([0-9a-f]{6})$/i.exec(o.color);
            if (m) next.color = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16));
        }
        next.sim = clamp(Number(next.sim) || 0.16, 0.04, 0.45);
        next.on = !!next.on;
        const was = p.active();
        p.chroma = next;
        M.prefs.chroma = { on: next.on, color: next.color, sim: next.sim };
        M.savePrefs();
        p.fresh();
        // keying off again with a picture behind: the segmenter takes over (it gets ready first)
        if (!next.on && p.bg.mode === 'image' && !seg) await warmSegmenter(p.video).catch(() => null);
        syncAfterProc(was);
        Meet.emit('local-state');
        return true;
    };
    if (M.prefs.chroma && Array.isArray(M.prefs.chroma.color)) M.proc.chroma = Object.assign(M.proc.chroma, M.prefs.chroma);
    /** A fun filter (a Meet.filters key) or null for none; a face filter's model gets ready first. */
    M.setFilter = async function (key) {
        const FX = Meet.filters, p = M.proc;
        const f = key && FX ? FX.get(key) : null, ask = ++asks.filter;
        M.prefs.filter = f ? f.key : '';
        M.savePrefs();
        if (f && FX.needsFace(f) && !FX.warmed()) {
            prepStart('filter', ask, f.label);
            try {
                await FX.warm(p.video);
            } catch (e) {
                if (ask === asks.filter) {
                    M.prefs.filter = p.filter ? p.filter.key : ''; // what is on stays on
                    M.savePrefs();
                    Meet.emit('local-state');
                }
                throw new Error('Face filters could not start on this device (' + (e.message || 'the face model did not load') + ').');
            } finally {
                prepEnd('filter', ask);
            }
            if (ask !== asks.filter) return false; // another one was picked meanwhile
        } else {
            prepEnd('filter');
        }
        const was = p.active();
        p.filter = f;
        p.fresh();
        syncAfterProc(was);
        return true;
    };
    M.setLight = function (v) {
        const was = M.proc.active();
        M.proc.light = clamp(Number(v) || 0, 0, 1);
        M.prefs.light = M.proc.light;
        M.savePrefs();
        syncAfterProc(was);
    };
    /** Skin smoothing, 0..1 (meet-beauty.js). It follows the face: the face model and the smoother get ready first. */
    M.setSmooth = async function (v) {
        const p = M.proc, FX = Meet.filters, ask = ++asks.smooth;
        const want = clamp(Number(v) || 0, 0, 1), on = want > 0.01;
        M.prefs.smooth = want;
        M.savePrefs();
        if (on && !(FX && Meet.beauty && Meet.beauty.supported())) {
            M.prefs.smooth = 0;
            M.savePrefs();
            const was = p.active();
            p.smooth = 0;
            syncAfterProc(was);
            throw new Error('Skin smoothing needs WebGL 2, which this browser does not have.');
        }
        if (on && (!FX.warmed() || !p.beauty || p.beauty.dead)) {
            prepStart('smooth', ask, 'skin smoothing');
            try {
                await FX.warm(p.video);
                if (!p.beauty || p.beauty.dead) p.beauty = Meet.beauty.create(); // its shader is built now, not on a live frame
            } catch (e) {
                if (ask === asks.smooth) {
                    M.prefs.smooth = p.smooth; // what is on stays on
                    M.savePrefs();
                    Meet.emit('local-state');
                }
                throw new Error('Skin smoothing could not start on this device (' + (e.message || 'the face model did not load') + ').');
            } finally {
                prepEnd('smooth', ask);
            }
            if (ask !== asks.smooth) return false; // the slider moved on meanwhile
        } else if (!on) {
            prepEnd('smooth');
        }
        const was = p.active(), started = on && p.smooth <= 0.01;
        p.smooth = want;
        if (started) p.fresh();
        syncAfterProc(was);
        return true;
    };
    function syncAfterProc(was) {
        const now = M.proc.active();
        if (now && M.camOn) M.proc.start();
        if (!now) M.proc.stop();
        if (now !== was) syncCamStream();
        Meet.emit('local-state');
    }

    /**
     * Another screen, window or tab on the stage (several at once are fine).
     * opts: {label, phone: 1} for a window that shows a phone (an iPhone in QuickTime).
     */
    M.startScreen = async function (opts) {
        opts = opts || {};
        const video = { frameRate: { ideal: 15, max: 30 }, width: { max: 1920 }, height: { max: 1080 } };
        let stream;
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({
                video, audio: true, systemAudio: 'include', selfBrowserSurface: 'exclude', surfaceSwitching: 'include',
            });
        } catch (e) {
            // the picture was allowed but the computer's sound could not start: share the picture alone
            if (!e || e.name !== 'NotReadableError' || !/audio/i.test(e.message || '')) throw e;
            stream = await navigator.mediaDevices.getDisplayMedia({ video, audio: false, selfBrowserSurface: 'exclude', surfaceSwitching: 'include' });
        }
        const v = stream.getVideoTracks()[0];
        if (v && 'contentHint' in v) v.contentHint = 'detail';
        const item = { id: stream.id, stream, kind: 'screen', label: opts.label || (v && v.label) || 'Screen' };
        if (opts.phone) item.phone = 1;
        if (v) v.addEventListener('ended', () => M.stopScreen(item.id));
        return M.addScreen(item);
    };
    /**
     * A picture made on this page as one of my screens (meet-phone.js: a
     * phone's screen): {id, stream, kind: 'screen', label, phone?: 1,
     * onStop?() — called when it is taken off}.
     */
    M.addScreen = function (item) {
        M.screens.push(item);
        const a = item.stream.getAudioTracks()[0];
        if (a) Meet.levels.watch('screen:' + item.id, a);
        publishStreams();
        return item;
    };
    /** A second camera (a document camera, a wide shot) as its own picture. */
    M.startExtraCam = async function (deviceId) {
        const stream = await navigator.mediaDevices.getUserMedia({ video: { deviceId: deviceId ? { exact: deviceId } : undefined, width: { ideal: 1280 }, height: { ideal: 720 } } });
        const v = stream.getVideoTracks()[0];
        const item = { id: stream.id, stream, kind: 'cam2', label: (v && v.label) || 'Camera' };
        M.screens.push(item);
        if (v) v.addEventListener('ended', () => M.stopScreen(item.id));
        publishStreams();
        return item;
    };
    M.stopScreen = function (id) {
        const i = M.screens.findIndex((s) => s.id === id);
        if (i < 0) return;
        const [item] = M.screens.splice(i, 1);
        Meet.levels.unwatch('screen:' + id);
        item.stream.getTracks().forEach((t) => t.stop());
        if (typeof item.onStop === 'function') item.onStop();
        publishStreams();
    };
    function publishStreams() {
        const streams = {};
        if (M.camStream) streams[M.camStream.id] = { kind: 'cam' };
        for (const s of M.screens) streams[s.id] = Object.assign({ kind: s.kind, label: String(s.label).slice(0, 60) }, s.phone ? { phone: 1 } : {});
        Meet.setMeta({ streams, sharing: M.screens.filter((s) => s.kind === 'screen').length });
        Meet.emit('local-screens', M.screens);
        Meet.emit('local-state');
    }
    M.publishStreams = publishStreams;

    function friendly(e, what) {
        const n = e && e.name;
        if (Meet.inApp && (n === 'NotAllowedError' || n === 'SecurityError' || n === 'NotFoundError' || !n)) {
            return new Error('This app\'s built-in browser blocks the ' + what + '. Open the link in ' + (Meet.ios ? 'Safari' : 'Chrome') + ' instead (see the note above).');
        }
        if (n === 'NotAllowedError' || n === 'SecurityError') {
            if (Meet.ios) return new Error('Safari blocked the ' + what + '. Tap "aA" in the address bar → Website Settings → ' + (what === 'camera' ? 'Camera' : 'Microphone') + ': Allow, then reload. (Also check iPhone Settings → Safari → ' + (what === 'camera' ? 'Camera' : 'Microphone') + '.)');
            if (Meet.android) return new Error('Chrome blocked the ' + what + '. Tap the icon left of the address → Permissions → ' + (what === 'camera' ? 'Camera' : 'Microphone') + ': Allow, then reload.');
            return new Error('Your browser blocked the ' + what + '. Allow it in the address bar (the camera icon), then try again.');
        }
        if (n === 'NotFoundError' || n === 'OverconstrainedError') return new Error('No ' + what + ' was found.');
        if (n === 'NotReadableError') return new Error('The ' + what + ' is busy (another app or tab is using it).');
        return new Error('The ' + what + ' could not start: ' + (e && e.message ? e.message : 'unknown error'));
    }
    M.friendly = friendly;

    // ------------------------------------------------------------------
    // Background music: one track for the room, in time with the stage clock
    // scene.music = {url, mid?, title, credit, startedAt (stage s), pausedAt?, volume, loop, duck, all?, fs?, s0?, dur?}
    // (or {yt: a YouTube video id, ...}: YouTube's own player plays it, meet-youtube.js)
    // ------------------------------------------------------------------

    const mu = Meet.music = { el: null, node: null, cur: null, volume: 0.35, duck: true };
    mu.apply = function (m) {
        A.init();
        const yt = !!(m && m.yt);
        if (Meet.yt) Meet.yt.music(yt ? m : null);
        if (yt) {
            if (mu.el) mu.el.pause();
            mu.cur = null;
            return;
        }
        if (!m || !m.url) {
            if (mu.el) mu.el.pause();
            mu.cur = null;
            return;
        }
        if (!mu.el) {
            mu.el = Meet.pool(new Audio());
            mu.el.crossOrigin = 'anonymous';
            mu.el.preload = 'auto';
            mu.node = A.ctx.createMediaElementSource(mu.el);
            mu.node.connect(A.music);
        }
        if (!mu.cur || mu.cur.url !== m.url) mu.el.src = m.url;
        mu.cur = m;
        mu.el.loop = m.loop !== false;
        mu.volume = clamp(m.volume === undefined ? 0.35 : Number(m.volume), 0, 1);
        mu.duck = m.duck !== false;
        A.music.gain.setTargetAtTime(mu.volume, A.ctx.currentTime, 0.2);
        mu.sync();
    };
    mu.target = function () {
        const m = mu.cur;
        if (!m) return 0;
        let t = (m.pausedAt !== undefined && m.pausedAt !== null ? m.pausedAt : Meet.stageT()) - (m.startedAt || 0);
        const d = mu.el && isFinite(mu.el.duration) ? mu.el.duration : 0;
        if (d > 0) t = mu.el.loop ? ((t % d) + d) % d : Math.min(t, d);
        return Math.max(0, t);
    };
    mu.sync = function () {
        const m = mu.cur;
        if (!m || !mu.el) return;
        const paused = m.pausedAt !== undefined && m.pausedAt !== null;
        // music that starts with its scene (music.fs) waits for the moment the scene appears
        const wait = paused ? 0 : (Number(m.startedAt) || 0) + (m.fs ? Number(m.s0) || 0 : 0) - Meet.stageT();
        if (wait > 0.15 && wait < 35) {
            if (!mu.el.paused) mu.el.pause();
            clearTimeout(mu.wait);
            mu.wait = setTimeout(() => mu.sync(), wait * 1000 + 20);
            return;
        }
        const t = mu.target();
        if (mu.el.readyState >= 1 && Math.abs(mu.el.currentTime - t) > 0.7) {
            try {
                mu.el.currentTime = t;
            } catch (e) { /* not seekable yet */ }
        }
        if (paused && !mu.el.paused) mu.el.pause();
        if (!paused && mu.el.paused && !(mu.el.ended && !mu.el.loop)) mu.el.play().catch(() => null);
    };
    setInterval(() => mu.sync(), 2000);

    // ------------------------------------------------------------------
    // Pictures and videos on the stage (scene.media), in time for everyone
    // item = {id, kind: 'video'|'image', url, name, startedAt, pausedAt?, volume, loop}
    //        or a deck {id, kind: 'slides', url, mid, name, pg, np}: a canvas meet-slides.js draws the slide into
    // ------------------------------------------------------------------

    const ME = Meet.mediaEls = new Map();
    Meet.applyMedia = function (list) {
        A.init();
        const want = new Map((list || []).map((m) => [m.id, m]));
        for (const [id, e] of ME) {
            if (!want.has(id)) {
                if (e.el.pause) e.el.pause();
                if (e.node) e.node.disconnect();
                e.el.removeAttribute('src');
                if (e.kind === 'video') Meet.unpool(e.el);
                ME.delete(id);
            }
        }
        for (const [id, m] of want) {
            let e = ME.get(id);
            if (!e) {
                if (m.kind === 'image') {
                    const img = new Image();
                    img.crossOrigin = 'anonymous';
                    img.src = m.url;
                    e = { el: img, kind: 'image' };
                } else if (m.kind === 'slides') {
                    const cv = document.createElement('canvas');
                    cv.width = cv.height = 2; // "not ready" until the first slide is in
                    e = { el: cv, kind: 'slides' };
                } else {
                    const v = document.createElement('video');
                    v.crossOrigin = 'anonymous';
                    Meet.pool(v, true); // in the page (iPhone), its sound kept: it plays through the mixer
                    v.preload = 'auto';
                    v.src = m.url;
                    const g = A.ctx.createGain();
                    let node = null;
                    try {
                        node = A.ctx.createMediaElementSource(v);
                        node.connect(g);
                        g.connect(A.media);
                    } catch (err) {
                        v.muted = true;
                    }
                    e = { el: v, kind: 'video', node, gain: g };
                }
                ME.set(id, e);
            }
            e.m = m;
            if (e.gain) e.gain.gain.value = clamp(m.volume === undefined ? 1 : Number(m.volume), 0, 1);
            if (e.kind === 'video') e.el.loop = !!m.loop;
            syncMedia(e);
        }
    };
    function syncMedia(e) {
        if (e.kind !== 'video') return;
        const m = e.m, v = e.el;
        const paused = m.pausedAt !== undefined && m.pausedAt !== null;
        let t = (paused ? m.pausedAt : Meet.stageT()) - (m.startedAt || 0);
        const d = isFinite(v.duration) ? v.duration : 0;
        if (d > 0) t = v.loop ? ((t % d) + d) % d : Math.min(t, d);
        t = Math.max(0, t);
        if (v.readyState >= 1 && Math.abs(v.currentTime - t) > 0.6) {
            try {
                v.currentTime = t;
            } catch (err) { /* later */ }
        }
        if (paused && !v.paused) v.pause();
        if (!paused && v.paused && !(v.ended && !v.loop) && (!d || t < d)) v.play().catch(() => null);
    }
    setInterval(() => ME.forEach(syncMedia), 1500);
})();
