/*
 * Meetly video editor: making the finished video (Studio.Export).
 *
 * Frame by frame, faster than real time where the machine allows: every clip
 * is decoded (WebCodecs, through Mediabunny) at the source time each frame of
 * the result needs, the frame is drawn by the same compositor as the preview
 * (Studio.R) and encoded as H.264; the sound (Studio.Sound.mix) is made a few
 * seconds at a time and encoded as AAC. Or a WebM (VP9 or VP8, Opus). The size
 * follows a quality (X.QUALITY), or a bitrate that fits it under so many MB
 * (X.fit). The file is written to the disk as it is made, so a two-hour
 * recording does not have to fit in memory:
 *
 *   into the person's own folder (Chrome and Edge), or
 *   onto the browser's private disk and then downloaded (other browsers).
 *
 * Nothing is uploaded. A video that is stopped or fails leaves no file behind.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const M = Studio.Media;
    const clamp = Studio.clamp;
    const X = Studio.Export = {};

    class Stop extends Error {}
    X.Stop = Stop;

    // ------------------------------------------------------------------
    // The browser's private disk, written by a worker
    // ------------------------------------------------------------------

    const DIR = 'meetly-edits';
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
                '    if (op === "open") { const fh = await (await dir()).getFileHandle(name, { create: true }); h[name] = await fh.createSyncAccessHandle(); h[name].truncate(0); }',
                '    else if (op === "write") { h[name].write(new Uint8Array(buf), { at }); }',
                '    else if (op === "close") { if (h[name]) { h[name].flush(); h[name].close(); delete h[name]; } }',
                '    postMessage({ id, ok: true });',
                '  } catch (err) { postMessage({ id, ok: false, error: String((err && err.message) || err), kind: err && err.name }); }',
                '};',
            ].join('\n');
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = (e) => {
                const w = waiting.get(e.data.id);
                if (!w) return;
                waiting.delete(e.data.id);
                if (e.data.ok) w.resolve();
                else w.reject(Object.assign(new Error(e.data.error), { name: e.data.kind || 'Error' }));
            };
        }
        const id = ++seq;
        return new Promise((resolve, reject) => {
            waiting.set(id, { resolve, reject });
            worker.postMessage({ op, name, id, at, buf }, buf ? [buf] : []);
        });
    }
    const privateDir = async () => (await navigator.storage.getDirectory()).getDirectoryHandle(DIR, { create: true });

    /** Videos left on the private disk by a closed tab, older than `hours`. */
    X.sweep = async function (hours) {
        try {
            const dir = await privateDir(), old = Date.now() - (hours || 6) * 3600000;
            for await (const [name, h] of dir.entries()) {
                try {
                    if (h.kind === 'file' && (await h.getFile()).lastModified < old) await dir.removeEntry(name);
                } catch (e) { /* still open in another tab */ }
            }
        } catch (e) { /* no private disk */ }
    };

    // ------------------------------------------------------------------
    // Where the file goes
    // ------------------------------------------------------------------

    const clean = (name) => String(name || '').replace(/[\x00-\x1F\x7F/\\:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').replace(/^[ .]+|[ .]+$/g, '').slice(0, 120) || 'Edited video';
    X.cleanName = clean;

    async function freeName(dir, base, ext) {
        for (let n = 1; n < 500; n++) {
            const name = base + (n > 1 ? ' ' + n : '') + '.' + ext;
            try {
                await dir.getFileHandle(name);
            } catch (e) {
                if (e.name === 'NotFoundError') return name;
                if (e.name !== 'TypeMismatchError') throw e;
            }
        }
        return base + ' ' + Date.now() + '.' + ext;
    }

    function writeError(e, where) {
        if (e && (e.name === 'QuotaExceededError' || /quota|space/i.test(e.message || ''))) return new Error('The disk is full: there is no room for the video. Free some space, then save it again.');
        if (e && e.name === 'NotAllowedError') return new Error('The browser did not let LemonJuice write in “' + where + '”. Choose the folder again.');
        return e;
    }

    /**
     * Opens the file the video is written into: target.dir (a folder's handle),
     * or the private disk. { name, write(data, at), close() -> File, drop() }.
     */
    async function openFile(target, base, ext) {
        if (target && target.dir) {
            const dir = target.dir;
            const name = await freeName(dir, base, ext);
            const handle = await dir.getFileHandle(name, { create: true });
            const w = await handle.createWritable();
            return {
                name, handle, where: dir.name,
                write: (data, position) => w.write({ type: 'write', data, position }),
                async close() {
                    await w.close();
                    return handle.getFile();
                },
                async drop() {
                    await w.abort().catch(() => null);
                    await dir.removeEntry(name).catch(() => null);
                },
            };
        }
        const name = base + '.' + ext, own = Date.now() + '-' + Math.random().toString(36).slice(2, 7) + '.' + ext;
        try {
            await disk('open', own);
        } catch (e) {
            // no private disk (a private window): in memory, for as long as that lasts
            let parts = new Uint8Array(1 << 22), size = 0;
            return {
                name, handle: null, where: null,
                async write(data, at) {
                    const end = at + data.byteLength;
                    if (end > parts.length) {
                        const more = new Uint8Array(Math.max(end, parts.length * 2));
                        more.set(parts.subarray(0, size));
                        parts = more;
                    }
                    parts.set(data, at);
                    size = Math.max(size, end);
                },
                close: async () => new File([parts.subarray(0, size)], name, { type: MIME[ext] || 'video/mp4' }),
                async drop() {
                    parts = null;
                },
            };
        }
        return {
            name, handle: null, where: null,
            write: (data, at) => disk('write', own, data.slice().buffer, at),
            async close() {
                await disk('close', own);
                const f = await (await (await privateDir()).getFileHandle(own)).getFile();
                return new File([f], name, { type: MIME[ext] || 'video/mp4' });
            },
            async drop() {
                await disk('close', own).catch(() => null);
                await (await privateDir()).removeEntry(own).catch(() => null);
            },
        };
    }

    // ------------------------------------------------------------------
    // Sizes
    // ------------------------------------------------------------------

    /** Megabits a second for a 1080p video at 30 frames. */
    X.QUALITY = {
        small: { label: 'Smaller file', hint: 'Good for sending', rate: 3 },
        good: { label: 'Balanced', hint: 'Right for most videos', rate: 6.5 },
        best: { label: 'High quality', hint: 'Big file, for a last touch elsewhere', rate: 14 },
    };
    /** The pictures an item draws, loaded before the first frame: a photo's, a promo card's own (a logo, a face). */
    async function picturesOf(item) {
        if (item.type === 'image') await M.picture(item.mediaId).promise;
        if (item.type === 'callout' && item.callout && item.callout.pic && M.has(item.callout.pic)) await M.picture(item.callout.pic).promise.catch(() => null);
    }

    const AUDIO = 160000;
    /** What a video can be saved as: the picture's codecs (the first this browser makes), the sound's. */
    X.FORMATS = {
        mp4: { label: 'MP4', hint: 'Plays everywhere', video: ['avc'], audio: 'aac' },
        webm: { label: 'WebM', hint: 'For websites', video: ['vp9', 'vp8'], audio: 'opus' },
    };
    const MIME = { mp4: 'video/mp4', m4a: 'audio/mp4', webm: 'video/webm' };

    /** Fit under a size (MB, as the computer counts them): the bitrates for `seconds` of video; null when that is too little to see. */
    X.FIT_SIZES = [8, 16, 25, 50, 100];
    X.fit = function (mb, seconds, sounds) {
        const perSec = (Math.max(1, Number(mb) || 0) * 1048576 * 8 * 0.96) / Math.max(0.1, seconds);
        const audio = !sounds ? 0 : perSec < 600000 ? 64000 : perSec < 1500000 ? 96000 : AUDIO;
        const video = Math.round(perSec - audio - 8000);
        return video >= 150000 ? { video, audio } : null;
    };
    /** Is a bitrate enough for a clear picture of this size (about 0.03 bits a pixel)? */
    X.clear = (bitrate, w, h, fps) => bitrate / (w * h * (fps || 30)) >= 0.03;

    X.bitrate = function (w, h, fps, quality) {
        const q = X.QUALITY[quality] || X.QUALITY.good;
        const share = (w * h) / (1920 * 1080) * Math.pow((fps || 30) / 30, 0.6);
        return Math.round(q.rate * 1e6 * Math.pow(share, 0.82));
    };
    /** About how big the file will be. */
    X.bytes = (w, h, fps, quality, seconds) => (X.bitrate(w, h, fps, quality) + AUDIO) * seconds / 8;

    /** The sizes a video can be saved in: its own, and smaller ones with the same shape. */
    X.sizes = function (w, h) {
        const short = Math.min(w, h), out = [{ w, h, own: true }];
        for (const s of [1440, 1080, 720, 480]) {
            if (s >= short - 1) continue;
            out.push({ w: Math.round((w * s) / short / 2) * 2, h: Math.round((h * s) / short / 2) * 2 });
        }
        return out;
    };
    X.sizeName = (w, h) => {
        const s = Math.min(w, h);
        return s >= 2160 ? '4K' : s >= 1440 ? '1440p' : s >= 1080 ? '1080p' : s >= 720 ? '720p' : s >= 480 ? '480p' : s + 'p';
    };

    X.missing = function () {
        if (typeof window.VideoEncoder !== 'function' || typeof window.VideoDecoder !== 'function' || typeof window.OfflineAudioContext !== 'function') {
            return 'This browser can’t make videos. Use Google Chrome or Microsoft Edge on a computer.';
        }
        return null;
    };

    // ------------------------------------------------------------------
    // Reading the clips
    // ------------------------------------------------------------------

    /**
     * Frames of one clip at the source times the result asks for, in order.
     * tail: seconds it shows on after its end, under the next clip's
     * transition (playing on in the file while it has more, then holding).
     */
    class ClipReader {
        constructor(item, fps, from, to, tail) {
            this.item = item;
            this.fps = fps;
            this.tail = tail || 0;
            this.first = Math.max(from, Math.ceil(item.start * fps - 1e-6));
            this.last = Math.min(to, Math.ceil((R.end(item) + this.tail) * fps - 1e-6) - 1);
            this.maxT = Infinity;
            this.now = null;
        }

        sourceTime(i) {
            const it = this.item, speed = it.speed || 1;
            const t = it.in + (i / this.fps - it.start) * speed;
            const end = this.tail > 0 ? Math.min(this.maxT, it.out + this.tail * speed) : it.out;
            return clamp(t, it.in, Math.max(it.in, end - 0.001));
        }

        * times() {
            for (let i = this.first; i <= this.last; i++) yield this.sourceTime(i);
        }

        open() {
            if (!this.opened) this.opened = this.start();
            return this.opened;
        }

        async start() {
            const file = M.file(this.item.mediaId), m = M.items.get(this.item.mediaId) || {};
            if (this.tail > 0) this.maxT = Math.max(this.item.out, (m.pictureEnd || m.duration || this.item.out) - 0.04);
            try {
                const MB = await Studio.mediabunny();
                this.input = await M.input(file);
                const track = await this.input.getPrimaryVideoTrack();
                if (track && await track.canDecode()) {
                    const sink = new MB.CanvasSink(track, { poolSize: 2, alpha: !!m.alpha });
                    this.iter = sink.canvasesAtTimestamps(this.times())[Symbol.asyncIterator]();
                    return;
                }
            } catch (e) {
                console.warn('Studio: read with the browser’s player instead', e);
            }
            const el = this.el = document.createElement('video');
            el.muted = true;
            el.playsInline = true;
            el.preload = 'auto';
            el.src = URL.createObjectURL(file);
            await Studio.once(el, 'loadeddata', 20000);
        }

        /** The frame for frame i of the result (once per frame, in order). */
        async frame(i) {
            await this.open();
            if (this.iter) {
                const got = await this.iter.next();
                if (got.value && got.value.canvas) this.now = { el: got.value.canvas, w: got.value.canvas.width, h: got.value.canvas.height };
                return this.now;
            }
            const t = this.sourceTime(i);
            if (Math.abs(this.el.currentTime - t) > 0.0005) {
                this.el.currentTime = t;
                await Studio.once(this.el, 'seeked', 10000).catch(() => null);
            }
            return { el: this.el, w: this.el.videoWidth, h: this.el.videoHeight };
        }

        async close() {
            this.closed = true;
            if (!this.opened) return;
            await this.opened.catch(() => null);
            try {
                if (this.iter && this.iter.return) await this.iter.return();
            } catch (e) { /* stopped already */ }
            if (this.input && this.input.dispose) this.input.dispose();
            if (this.el) {
                URL.revokeObjectURL(this.el.src);
                this.el.removeAttribute('src');
                this.el.load();
            }
            this.now = null;
        }
    }

    // ------------------------------------------------------------------
    // The video
    // ------------------------------------------------------------------

    let aac = null;
    async function ensureAac(MB) {
        if (await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: 48000, bitrate: AUDIO }).catch(() => false)) return;
        if (!aac) aac = import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => m.registerAacEncoder());
        await aac;
    }

    async function awake() {
        try {
            const lock = await navigator.wakeLock.request('screen');
            return () => lock.release().catch(() => null);
        } catch (e) {
            return () => null;
        }
    }

    /** Pieces in order into the open file; a full disk stops the video with words for people. */
    function targetOf(MB, out) {
        let failed = null;
        const ws = new WritableStream({
            async write(c) {
                try {
                    await out.write(c.data, c.position);
                } catch (e) {
                    failed = writeError(e, out.where || 'this browser');
                    throw failed;
                }
            },
        });
        return { target: new MB.StreamTarget(ws, { chunked: true, chunkSize: 8 * 1024 * 1024 }), error: () => failed };
    }

    /** The first and last `edge` samples of a piece of `samples` go up from and down to nothing (buf starts at `at`). */
    function fadeEdges(buf, at, samples, edge) {
        const n = buf.length;
        if (at >= edge && at + n <= samples - edge) return;
        for (let c = 0; c < buf.numberOfChannels; c++) {
            const d = buf.getChannelData(c);
            for (let i = 0; i < n; i++) {
                const s = at + i;
                if (s < edge) d[i] *= s / edge;
                else if (s >= samples - edge) d[i] *= Math.max(0, (samples - s) / edge);
            }
        }
    }

    async function lengthOf(file) {
        const input = await M.input(file);
        try {
            return await input.computeDuration();
        } finally {
            if (input.dispose) input.dispose();
        }
    }

    /**
     * Makes the MP4 (or the WebM). env: { theme(id), logo(theme), ready() (fonts, logos) }.
     * opts: { from, to (part of the edit, s), width, height, quality, name, target: { dir } | null,
     *         format ('mp4' | 'webm'), bitrate, audioBitrate (instead of the quality's: Fit under a size),
     *         mark (the Meetly mark, Free plan), onProgress({ p, label, left, speed }), signal,
     *         pieces: [{ project, from, to }] (instead of from and to: what goes into the file, one after
     *         another, such as a bumper, a part of the edit and a bumper again; each project in the
     *         edit's frame rate; soft: its sound comes in and goes out over 30 ms, no click where it was
     *         cut from the rest; a piece of another shape than width × height is fitted in by X.place,
     *         with its fit ('cover': cropped, x: what stays in view across it; 'blur') and x; or fit
     *         'reframe': everyone in view, by plan (Studio.Reframe, in the edit's time) and look) }.
     * Resolves with { file, name, handle, where, seconds, width, height, format }.
     */
    X.video = async function (project, env, opts) {
        opts = opts || {};
        const say = opts.onProgress || (() => {});
        const signal = opts.signal || { aborted: false };
        const check = () => {
            if (signal.aborted) throw new Stop('Stopped');
        };
        const no = X.missing();
        if (no) throw new Error(no);
        const MB = await Studio.mediabunny();
        const W = project.width, H = project.height, fps = project.fps || 30;
        const OW = opts.width || W, OH = opts.height || H;
        const whole = env.length !== undefined ? env.length : R.duration(project);
        const pieces = (opts.pieces || [{ project, from: opts.from, to: opts.to }]).map((pc) => {
            const from = Math.max(0, pc.from || 0), to = Math.min(pc.project === project ? whole : R.duration(pc.project), pc.to || Infinity);
            return { project: pc.project, from, soft: !!pc.soft, fit: pc.fit, x: pc.x, plan: pc.plan, look: pc.look, i0: Math.round(from * fps), total: to - from > 0.1 ? Math.max(1, Math.round((to - from) * fps)) : 0 };
        });
        if (!pieces.some((pc) => pc.project === project && pc.total > 0)) throw new Error('There is nothing on the timeline to save yet.');
        const parts = pieces.filter((pc) => pc.total > 0);
        const total = parts.reduce((n, pc) => n + pc.total, 0);

        say({ p: 0, label: 'Getting ready…' });
        const format = X.FORMATS[opts.format] ? opts.format : 'mp4', F = X.FORMATS[format];
        const bitrate = Math.round(opts.bitrate || X.bitrate(OW, OH, fps, opts.quality)), soundRate = Math.round(opts.audioBitrate || AUDIO);
        let codec = null;
        for (const c of F.video) {
            if (await MB.canEncodeVideo(c, { width: OW, height: OH, frameRate: fps, bitrate }).catch(() => false)) {
                codec = c;
                break;
            }
        }
        if (!codec) {
            throw new Error(format === 'webm' ? 'This browser can’t make a WebM of ' + OW + ' × ' + OH + '. Choose MP4 or a smaller size.' : 'This computer can’t make an MP4 of ' + OW + ' × ' + OH + '. Choose a smaller size, or update the browser.');
        }
        const sounds = parts.some((pc) => Studio.Sound.any(pc.project));
        if (sounds && format === 'mp4') await ensureAac(MB);
        if (sounds && format === 'webm' && !(await MB.canEncodeAudio('opus', { numberOfChannels: 2, sampleRate: Studio.Sound.RATE, bitrate: soundRate }).catch(() => false))) {
            throw new Error('This browser can’t make the sound of a WebM. Choose MP4.');
        }
        await env.ready();
        if (opts.mark && R.markFontReady) await R.markFontReady(); // the mark's words in their own font from the first frame
        for (const pc of parts) {
            for (const track of pc.project.tracks) {
                for (const item of track.items) if (!track.hidden) await picturesOf(item);
            }
        }
        check();

        /** The clips of a piece, in the order they start. */
        const readersOf = (pc) => {
            const list = [];
            for (const track of R.drawOrder(pc.project)) {
                if (track.hidden) continue;
                for (const item of track.items) {
                    if (item.type !== 'video') continue;
                    const r = new ClipReader(item, fps, pc.i0, pc.i0 + pc.total - 1, track.type === 'main' ? R.tailOf(pc.project, item) : 0);
                    if (r.last >= r.first) list.push(r);
                }
            }
            return list.sort((a, b) => a.first - b.first);
        };

        const out = await openFile(opts.target, clean(opts.name), format).catch((e) => {
            throw writeError(e, opts.target && opts.target.dir ? opts.target.dir.name : 'this browser');
        });
        const release = await awake();
        let output = null, done = false, readers = [], mix = null;
        const sink = targetOf(MB, out);
        try {
            // the file's frame; a piece of another size or shape is drawn on a canvas of its own size first, then fitted in
            const small = document.createElement('canvas');
            small.width = OW;
            small.height = OH;
            const sctx = small.getContext('2d', { alpha: false });
            sctx.imageSmoothingQuality = 'high';
            const stages = new Map();
            const stageOf = (p) => {
                if (p.width === OW && p.height === OH) return null;
                const key = p.width + 'x' + p.height;
                if (!stages.has(key)) {
                    const c = document.createElement('canvas');
                    c.width = p.width;
                    c.height = p.height;
                    stages.set(key, { c, g: c.getContext('2d', { alpha: false }) });
                }
                return stages.get(key);
            };
            output = new MB.Output({ format: format === 'webm' ? new MB.WebMOutputFormat() : new MB.Mp4OutputFormat({ fastStart: false }), target: sink.target });
            // Fit under a size: a constant bitrate, which encoders keep closer to (Firefox's go far over a variable one)
            const exact = (bits) => (opts.bitrate && MB.Quality ? new MB.Quality({ bitrate: bits, bitrateMode: 'constant' }) : bits);
            const video = new MB.CanvasSource(small, { codec, bitrate: exact(bitrate), keyFrameInterval: 2 });
            output.addVideoTrack(video, { frameRate: fps });
            const audio = sounds ? new MB.AudioBufferSource({ codec: F.audio, bitrate: exact(soundRate) }) : null;
            if (audio) output.addAudioTrack(audio);
            await output.start();

            const now = new Map();
            let t = 0;
            const view = {
                getSource: (item) => (item.type === 'video' ? now.get(item.id) || null : M.pictureAt(item.mediaId, t - item.start)),
                theme: env.theme,
                logo: env.logo,
                bounds: null,
            };
            const started = performance.now();
            let told = 0, n = 0;
            for (const pc of parts) {
                readers = readersOf(pc);
                const stage = stageOf(pc.project);
                // each piece's sound is exactly as long as its frames, so the next one starts with its picture
                mix = audio ? Studio.Sound.mix(pc.project, { from: pc.from, to: pc.from + pc.total / fps, step: 5, signal }) : null;
                let soundTo = 0, soundOver = !audio, next = 0, given = 0;
                const edge = pc.soft ? Math.round(0.03 * Studio.Sound.RATE) : 0, samples = Math.round((pc.total / fps) * Studio.Sound.RATE);
                const feed = async (until) => {
                    while (!soundOver && soundTo < until) {
                        const got = await mix.next();
                        if (got.done) {
                            soundOver = true;
                            break;
                        }
                        if (edge) fadeEdges(got.value, given, samples, edge);
                        given += got.value.length;
                        await audio.add(got.value);
                        soundTo += got.value.duration;
                    }
                };
                const open = [];
                for (let k = 0; k < pc.total; k++, n++) {
                    check();
                    const i = pc.i0 + k;
                    t = i / fps;
                    // a clip's file opens a second before it is needed, and closes after its last frame
                    while (next < readers.length && readers[next].first <= i + fps) {
                        readers[next].open().catch(() => null);
                        open.push(readers[next++]);
                    }
                    now.clear();
                    for (const r of open.slice()) {
                        if (i > r.last) {
                            open.splice(open.indexOf(r), 1);
                            await r.close();
                        } else if (i >= r.first) {
                            const f = await r.frame(i);
                            if (f) now.set(r.item.id, f);
                        }
                    }
                    R.renderFrame(stage ? stage.g : sctx, pc.project, t, view);
                    if (stage && pc.fit === 'reframe' && Studio.Reframe) Studio.Reframe.draw(sctx, stage.c, stage.c.width, stage.c.height, Studio.Reframe.partAt(pc.plan, t), OW, OH, pc.look);
                    else if (stage) X.place(sctx, stage.c, OW, OH, pc.fit, pc.x);
                    if (opts.mark) R.drawMeetlyMark(sctx, OW, OH);
                    await feed(k / fps + 1);
                    await video.add(n / fps, 1 / fps);
                    if (sink.error()) throw sink.error();
                    const at = performance.now();
                    if (at - told > 200 || n === total - 1) {
                        told = at;
                        const took = (at - started) / 1000, speed = (n + 1) / fps / Math.max(0.001, took);
                        say({ p: 0.99 * ((n + 1) / total), label: 'Saving your video…', left: (total - n - 1) / fps / Math.max(0.001, speed), speed, took });
                    }
                }
                await feed(Infinity);
                if (mix && mix.return) await mix.return().catch(() => null);
                mix = null;
                for (const r of readers) await r.close();
                readers = [];
            }
            check();
            say({ p: 0.99, label: 'Finishing the file…' });
            await output.finalize();
            const file = await out.close();
            done = true;
            // the file is there, whole: as long as it should be
            const got = file.size ? await lengthOf(file).catch(() => 0) : 0;
            if (Math.abs(got - total / fps) > Math.max(1, (total / fps) * 0.02)) {
                await out.drop();
                throw new Error('The video did not come out whole (' + Studio.time(got) + ' of ' + Studio.time(total / fps) + '). Save it again.');
            }
            say({ p: 1, label: 'Saved' });
            return { file, name: out.name, handle: out.handle, where: out.where, seconds: total / fps, width: OW, height: OH, format };
        } catch (e) {
            if (output && !done) await output.cancel().catch(() => null);
            if (!done) await out.drop();
            throw sink.error() || writeError(e, out.where || 'this browser');
        } finally {
            if (mix && mix.return) await mix.return().catch(() => null);
            for (const r of readers) await r.close();
            release();
        }
    };

    /** Only the sound, as an M4A. */
    X.sound = async function (project, env, opts) {
        opts = opts || {};
        const say = opts.onProgress || (() => {});
        const signal = opts.signal || { aborted: false };
        if (!Studio.Sound.any(project)) throw new Error('This video has no sound to save.');
        const MB = await Studio.mediabunny();
        await ensureAac(MB);
        const from = Math.max(0, opts.from || 0), to = Math.min(env.length, opts.to || Infinity);
        const out = await openFile(opts.target, clean(opts.name), 'm4a').catch((e) => {
            throw writeError(e, opts.target && opts.target.dir ? opts.target.dir.name : 'this browser');
        });
        const sink = targetOf(MB, out);
        const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: false }), target: sink.target });
        let done = false;
        try {
            const audio = new MB.AudioBufferSource({ codec: 'aac', bitrate: AUDIO });
            output.addAudioTrack(audio);
            await output.start();
            let at = 0;
            for await (const piece of Studio.Sound.mix(project, { from, to, step: 10, signal })) {
                await audio.add(piece);
                at += piece.duration;
                say({ p: 0.99 * Math.min(1, at / (to - from)), label: 'Saving the sound…' });
                if (sink.error()) throw sink.error();
            }
            if (signal.aborted) throw new Stop('Stopped');
            await output.finalize();
            const file = await out.close();
            done = true;
            say({ p: 1, label: 'Saved' });
            return { file, name: out.name, handle: out.handle, where: out.where, seconds: to - from };
        } catch (e) {
            if (!done) {
                await output.cancel().catch(() => null);
                await out.drop();
            }
            throw sink.error() || writeError(e, out.where || 'this browser');
        }
    };

    /** The frame at t as a picture (a Blob). draw(ctx) paints it. */
    X.picture = function (canvas, type, quality) {
        return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('The picture could not be made.'))), type || 'image/png', quality || 0.92));
    };

    /**
     * Draws a picture (a canvas, video or image of its own size) into a frame of W × H. Of another shape:
     * fit 'cover' crops it, keeping x across it in view (0 the left edge, 1 the right; 0.5 the middle) and y
     * up and down; 'blur' shows all of it on a blurred, darker copy of itself. Of the same shape: scaled.
     */
    const soft = { a: null, b: null };
    X.place = function (ctx, src, W, H, fit, x, y) {
        const sw = src.videoWidth || src.naturalWidth || src.width, sh = src.videoHeight || src.naturalHeight || src.height;
        if (!sw || !sh) return;
        if (Math.abs(sw / sh - W / H) < 0.01) return ctx.drawImage(src, 0, 0, W, H);
        const cover = Math.max(W / sw, H / sh), cw = W / cover, ch = H / cover;
        if (fit !== 'blur') {
            const sx = Studio.clamp((x === undefined || x === null ? 0.5 : x) * sw - cw / 2, 0, sw - cw);
            const sy = Studio.clamp((y === undefined || y === null ? 0.5 : y) * sh - ch / 2, 0, sh - ch);
            return ctx.drawImage(src, sx, sy, cw, ch, 0, 0, W, H);
        }
        // blurred: drawn very small, then larger, then over the whole frame (no canvas filter: Safari has none)
        const a = soft.a || (soft.a = document.createElement('canvas')), b = soft.b || (soft.b = document.createElement('canvas'));
        const k = 24 / Math.max(W, H);
        a.width = Math.max(2, Math.round(W * k));
        a.height = Math.max(2, Math.round(H * k));
        b.width = a.width * 4;
        b.height = a.height * 4;
        const ga = a.getContext('2d'), gb = b.getContext('2d');
        ga.imageSmoothingQuality = gb.imageSmoothingQuality = 'high';
        ga.drawImage(src, (sw - cw) / 2, (sh - ch) / 2, cw, ch, 0, 0, a.width, a.height);
        gb.drawImage(a, 0, 0, b.width, b.height);
        ctx.drawImage(b, 0, 0, W, H);
        ctx.fillStyle = 'rgba(0, 0, 0, 0.38)';
        ctx.fillRect(0, 0, W, H);
        const fitS = Math.min(W / sw, H / sh), dw = sw * fitS, dh = sh * fitS;
        ctx.drawImage(src, (W - dw) / 2, (H - dh) / 2, dw, dh);
    };

    /**
     * The edit at the times asked (s), drawn small, in time order: each(t, canvas) for every one (the
     * canvas is used again for the next: read it before the promise each returns settles).
     * opts: { width (px across, 448; or size: px along the longer side), signal, onProgress(done, of) }.
     */
    X.frames = async function (project, env, times, each, opts) {
        opts = opts || {};
        const signal = opts.signal || { aborted: false };
        const fps = project.fps || 30, W = project.width, H = project.height;
        const across = opts.size ? (W >= H ? opts.size : (opts.size * W) / H) : opts.width || 448;
        const OW = Math.max(2, Math.round(Math.min(W, across) / 2) * 2), OH = Math.max(2, Math.round((OW * H) / W / 2) * 2);
        const frames = Array.from(new Set(times.map((t) => Math.max(0, Math.round(t * fps))))).sort((a, b) => a - b);
        if (!frames.length) return;
        await env.ready();
        for (const track of project.tracks) {
            for (const item of track.items) if (!track.hidden) await picturesOf(item);
        }
        // every clip seen at one of those times reads its frames there, in order
        const readers = [];
        for (const track of R.drawOrder(project)) {
            if (track.hidden) continue;
            for (const item of track.items) {
                if (item.type !== 'video') continue;
                const r = new ClipReader(item, fps, frames[0], frames[frames.length - 1], track.type === 'main' ? R.tailOf(project, item) : 0);
                const mine = frames.filter((i) => i >= r.first && i <= r.last);
                if (!mine.length) continue;
                r.mine = new Set(mine);
                r.lastOne = mine[mine.length - 1];
                r.times = function* () {
                    for (const i of mine) yield this.sourceTime(i);
                };
                readers.push(r);
            }
        }
        const canvas = document.createElement('canvas');
        canvas.width = W;
        canvas.height = H;
        const ctx = canvas.getContext('2d', { alpha: false });
        const small = document.createElement('canvas');
        small.width = OW;
        small.height = OH;
        const sctx = small.getContext('2d', { alpha: false });
        sctx.imageSmoothingQuality = 'high';
        const now = new Map();
        let t = 0;
        const view = {
            getSource: (item) => (item.type === 'video' ? now.get(item.id) || null : M.pictureAt(item.mediaId, t - item.start)),
            theme: env.theme,
            logo: env.logo,
            bounds: null,
        };
        try {
            for (let k = 0; k < frames.length; k++) {
                if (signal.aborted) throw new Stop('Stopped');
                const i = frames[k];
                t = i / fps;
                now.clear();
                for (const r of readers) {
                    if (r.over || !r.mine.has(i)) continue;
                    const f = await r.frame(i);
                    if (f) now.set(r.item.id, f);
                }
                R.renderFrame(ctx, project, t, view);
                sctx.drawImage(canvas, 0, 0, OW, OH);
                for (const r of readers) {
                    if (!r.over && i >= r.lastOne) {
                        r.over = true;
                        await r.close();
                    }
                }
                await each(t, small);
                if (opts.onProgress) opts.onProgress(k + 1, frames.length);
            }
        } finally {
            for (const r of readers) if (!r.over) await r.close();
        }
    };

    /**
     * Small pictures of the edit at the times asked (s), as JPEGs, for the AI to look at (studio-aiclips.js).
     * opts: { width (px across, 448), signal, onProgress(done, of) }. Resolves with [{ t, blob }] in time order.
     */
    X.stills = async function (project, env, times, opts) {
        const out = [];
        await X.frames(project, env, times, async (t, small) => out.push({ t, blob: await X.picture(small, 'image/jpeg', 0.72) }), opts);
        return out;
    };

    /**
     * A video file's own frames at the times asked (s, in the file), drawn small: each(t, canvas) in time
     * order (the canvas is used again for the next). opts: { size (px along the longer side, 640), signal }.
     */
    X.sourceFrames = async function (mediaId, times, each, opts) {
        opts = opts || {};
        const signal = opts.signal || { aborted: false };
        const size = opts.size || 640;
        const file = M.file(mediaId);
        if (!file) throw new Error('The video’s file is missing: find it first (Media, on the left).');
        const list = Array.from(new Set(times.map((t) => Math.round(Math.max(0, t) * 1000) / 1000))).sort((a, b) => a - b);
        if (!list.length) return;
        let given = 0, input = null;
        try {
            const MB = await Studio.mediabunny();
            input = await M.input(file);
            const track = await input.getPrimaryVideoTrack();
            if (track && await track.canDecode()) {
                const w0 = track.displayWidth, h0 = track.displayHeight, k = Math.min(1, size / Math.max(w0, h0));
                const sink = new MB.CanvasSink(track, { width: Math.max(16, Math.round((w0 * k) / 2) * 2), height: Math.max(16, Math.round((h0 * k) / 2) * 2), fit: 'fill', poolSize: 1 });
                for await (const got of sink.canvasesAtTimestamps(list)) {
                    if (signal.aborted) throw new Stop('Stopped');
                    const t = list[given++];
                    if (got && got.canvas) await each(t, got.canvas);
                }
                return;
            }
        } catch (e) {
            if (e instanceof Stop || given > 0) throw e;
            console.warn('Studio: read with the browser’s player instead', e);
        } finally {
            if (input && input.dispose) input.dispose();
        }
        const el = document.createElement('video');
        el.muted = true;
        el.playsInline = true;
        el.preload = 'auto';
        el.src = URL.createObjectURL(file);
        try {
            await Studio.once(el, 'loadeddata', 20000);
            for (const t of list) {
                if (signal.aborted) throw new Stop('Stopped');
                el.currentTime = Math.min(t, Math.max(0, (el.duration || t) - 0.05));
                await Studio.once(el, 'seeked', 10000).catch(() => null);
                await each(t, el);
            }
        } finally {
            URL.revokeObjectURL(el.src);
            el.removeAttribute('src');
            el.load();
        }
    };

    /** Writes a finished blob (a picture) into the folder, or downloads it. Resolves with { name, where }. */
    X.put = async function (blob, base, ext, target) {
        if (target && target.dir) {
            try {
                const name = await freeName(target.dir, clean(base), ext);
                const w = await (await target.dir.getFileHandle(name, { create: true })).createWritable();
                await w.write(blob);
                await w.close();
                return { name, where: target.dir.name };
            } catch (e) {
                throw writeError(e, target.dir.name);
            }
        }
        Studio.download(blob, clean(base) + '.' + ext);
        return { name: clean(base) + '.' + ext, where: null };
    };

    /** A recording made in the browser (WebM) as a file that can be cut anywhere: its sound copied into an MP4. */
    X.voice = async function (blob, name) {
        const MB = await Studio.mediabunny();
        const input = await M.input(blob);
        try {
            const target = new MB.BufferTarget();
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target });
            const conv = await MB.Conversion.init({ input, output, video: { discard: true } });
            if (!conv.isValid) throw new Error('The browser recorded something it can’t read back.');
            await conv.execute();
            return new File([target.buffer], name + '.m4a', { type: 'audio/mp4' });
        } finally {
            if (input.dispose) input.dispose();
        }
    };
})();
