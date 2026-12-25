/*
 * Meetly video editor: the files of an edit (Studio.Media) and where the edits
 * are kept (Studio.Store). Nothing here is ever sent anywhere: the videos stay
 * where they are on the person's computer.
 *
 * Studio.Store (this browser's IndexedDB "meetly-editor"):
 *   projects   every unfinished edit: { id, name, updated, seconds, thumb, json, media: [ids], recordingId }
 *   media      each file used: what it is, and the file itself when it is small, or else the browser's
 *              handle to it (Chrome and Edge open it again after a click; elsewhere it is asked for again)
 *   cache      sound pictures (peaks) of long files, so they are worked out once
 *
 * Studio.Media: M.items (id -> { id, kind: video|image|audio, name, size, duration, width, height, fps,
 * hasAudio, alpha, thumb, missing }), add / file / url / picture / shot / peaks.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const clamp = Studio.clamp;

    // ------------------------------------------------------------------
    // The store
    // ------------------------------------------------------------------

    const S = Studio.Store = {};
    const TABLES = ['projects', 'media', 'cache', 'kv'];
    let dbPromise = null;

    function db() {
        if (!dbPromise) {
            dbPromise = new Promise((resolve, reject) => {
                const req = indexedDB.open('meetly-editor', 1);
                req.onupgradeneeded = () => TABLES.forEach((t) => req.result.objectStoreNames.contains(t) || req.result.createObjectStore(t));
                req.onsuccess = () => {
                    req.result.onversionchange = () => req.result.close();
                    resolve(req.result);
                };
                req.onerror = () => reject(req.error || new Error('This browser keeps nothing for this site.'));
                req.onblocked = () => reject(new Error('The editor is open in another tab. Close it there first.'));
            });
            dbPromise.catch(() => (dbPromise = null));
        }
        return dbPromise;
    }

    async function run(table, mode, fn) {
        const d = await db();
        return new Promise((resolve, reject) => {
            const tx = d.transaction(table, mode);
            const op = fn(tx.objectStore(table));
            tx.oncomplete = () => resolve(op && op.result);
            tx.onerror = tx.onabort = () => reject(tx.error || new Error('The browser did not keep it.'));
        });
    }
    S.get = (table, key) => run(table, 'readonly', (s) => s.get(key));
    S.put = (table, key, value) => run(table, 'readwrite', (s) => s.put(value, key));
    S.remove = (table, key) => run(table, 'readwrite', (s) => s.delete(key));
    S.all = (table) => run(table, 'readonly', (s) => s.getAll());

    /** The edits on this computer, the newest first (without their contents). */
    S.projects = async function () {
        const list = await S.all('projects').catch(() => []);
        return (list || []).map((p) => ({ id: p.id, name: p.name, updated: p.updated, seconds: p.seconds, thumb: p.thumb, width: p.width, height: p.height, recordingId: p.recordingId || null }))
            .sort((a, b) => b.updated - a.updated);
    };

    /** Deletes an edit, and the files only it used (the browser's copies: the person's own files stay). */
    S.removeProject = async function (id) {
        await S.remove('projects', id);
        const used = new Set();
        for (const p of (await S.all('projects')) || []) (p.media || []).forEach((m) => used.add(m));
        // bumpers Auto cut remembers for other edits (studio-parts.js)
        ((await S.get('kv', 'bumpers').catch(() => null)) || []).forEach((m) => used.add(m));
        for (const m of (await S.all('media')) || []) if (!used.has(m.id) && !M.items.has(m.id)) await S.remove('media', m.id);
    };

    /** Asks the browser not to throw the edits away when the disk gets full. */
    S.persist = async function () {
        try {
            if (navigator.storage && navigator.storage.persist && !(await navigator.storage.persisted())) await navigator.storage.persist();
        } catch (e) { /* it decides by itself */ }
    };

    // ------------------------------------------------------------------
    // Files
    // ------------------------------------------------------------------

    const M = Studio.Media = { items: new Map() };
    const KEEP_PICTURE = 80 * 1024 * 1024; // pictures and sounds up to this size are kept whole in the browser
    const KEEP_VIDEO = 40 * 1024 * 1024;

    /** Called when something about a file changed (a thumbnail, its sound's picture): the timeline draws again. */
    M.onChange = () => {};

    const files = new Map(); // id -> File
    const urls = new Map();
    const handles = new Map();

    const EXT = {
        image: /\.(png|jpe?g|webp|gif|avif|bmp|svg)$/i,
        audio: /\.(mp3|m4a|aac|wav|ogg|oga|opus|flac|weba)$/i,
        video: /\.(mp4|m4v|mov|webm|mkv)$/i,
    };
    /** video, image, audio, or null when it is none of them. */
    M.kindOf = function (file) {
        const name = file.name || '', type = file.type || '';
        for (const k in EXT) if (EXT[k].test(name)) return k;
        const t = type.split('/')[0];
        return EXT[t] ? t : null;
    };
    M.ACCEPT = 'video/*,image/*,audio/*,.mkv,.mov';

    const signature = (f) => [f.name, f.size, f.lastModified].join('|');
    const readOf = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);
    M.readOf = readOf;

    /** An opened file for Mediabunny (call dispose() when done). */
    M.input = async function (file) {
        const MB = await Studio.mediabunny();
        return new MB.Input({ source: new MB.BlobSource(file), formats: MB.ALL_FORMATS });
    };

    function shrink(source, w, h, most, quality) {
        const k = Math.min(1, most / Math.max(w, h));
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w * k));
        c.height = Math.max(1, Math.round(h * k));
        c.getContext('2d').drawImage(source, 0, 0, c.width, c.height);
        try {
            return c.toDataURL(quality === 'png' ? 'image/png' : 'image/jpeg', 0.72);
        } catch (e) {
            return null;
        }
    }

    function seeThrough(img, w, h) {
        const c = document.createElement('canvas');
        c.width = Math.min(48, w);
        c.height = Math.min(48, h);
        const g = c.getContext('2d', { willReadFrequently: true });
        g.drawImage(img, 0, 0, c.width, c.height);
        const d = g.getImageData(0, 0, c.width, c.height).data;
        for (let i = 3; i < d.length; i += 4) if (d[i] < 250) return true;
        return false;
    }

    async function probeImage(file) {
        const url = URL.createObjectURL(file);
        try {
            const img = new Image();
            img.src = url;
            await img.decode();
            const w = img.naturalWidth || 512, h = img.naturalHeight || 512;
            const alpha = !/jpe?g$/i.test(file.type) && seeThrough(img, w, h);
            return { width: w, height: h, duration: null, hasAudio: false, alpha, thumb: shrink(img, w, h, 240, alpha ? 'png' : '') };
        } catch (e) {
            throw new Error('“' + file.name + '” could not be opened as a picture. Use a PNG, JPG, WebP or GIF.');
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    /** Does the browser itself play it (the preview uses its own player)? { duration, width, height } or null. */
    function plays(file, kind) {
        return new Promise((resolve) => {
            const el = document.createElement(kind);
            const url = URL.createObjectURL(file);
            const done = (v) => {
                clearTimeout(timer);
                el.removeAttribute('src');
                el.load();
                URL.revokeObjectURL(url);
                resolve(v);
            };
            const timer = setTimeout(() => done(null), 15000);
            el.preload = 'metadata';
            el.muted = true;
            el.onloadedmetadata = () => done({ duration: Number.isFinite(el.duration) ? el.duration : 0, width: el.videoWidth || 0, height: el.videoHeight || 0 });
            el.onerror = () => done(null);
            el.src = url;
        });
    }

    async function probeMedia(file, kind) {
        const out = { width: null, height: null, duration: 0, fps: null, hasAudio: kind === 'audio', alpha: false, thumb: null };
        const own = await plays(file, kind);
        let input = null, picture = false;
        try {
            input = await M.input(file);
            const vt = kind === 'video' ? await input.getPrimaryVideoTrack() : null;
            const at = await input.getPrimaryAudioTrack();
            out.duration = (await input.computeDuration()) || 0;
            out.hasAudio = !!at;
            if (vt) {
                picture = true;
                out.width = await readOf(vt, 'getDisplayWidth', 'displayWidth');
                out.height = await readOf(vt, 'getDisplayHeight', 'displayHeight');
                const vd = await vt.computeDuration().catch(() => 0);
                if (vd > 0 && (!out.duration || vd < out.duration)) out.pictureEnd = vd;
                const stats = await vt.computePacketStats(120).catch(() => null);
                if (stats && stats.averagePacketRate > 0) out.fps = stats.averagePacketRate;
                if (await vt.canDecode()) {
                    const MB = await Studio.mediabunny();
                    if (typeof vt.canBeTransparent === 'function') out.alpha = !!(await vt.canBeTransparent().catch(() => false));
                    const sink = new MB.CanvasSink(vt, { width: 320, height: Math.max(2, Math.round(320 * out.height / out.width)), fit: 'fill' });
                    const w = await sink.getCanvas(Math.min(2, out.duration * 0.15)).catch(() => null);
                    if (w) out.thumb = shrink(w.canvas, w.canvas.width, w.canvas.height, 320);
                }
            }
        } catch (e) {
            console.warn('Studio: could not look into', file.name, e);
        } finally {
            if (input && input.dispose) input.dispose();
        }
        if (!own) {
            throw new Error('This browser can’t play “' + file.name + '”. ' + (kind === 'video' ? 'Use an MP4 (H.264) or a WebM video.' : 'Use an MP3, M4A or WAV file.'));
        }
        if (!(out.duration > 0)) out.duration = own.duration;
        if (!out.width && own.width) {
            out.width = own.width;
            out.height = own.height;
            picture = true;
        }
        if (!(out.duration > 0)) throw new Error('“' + file.name + '” is empty or damaged: its length can’t be read.');
        if (kind === 'video' && !picture) out.kind = 'audio'; // a video file with only sound in it
        return out;
    }

    /**
     * A file from the person's computer, made part of the edit's files.
     * handle: the browser's handle to it, when there is one (it finds the file
     * again on another day). The same file added twice stays one.
     */
    M.add = async function (file, handle, extra) {
        const kind = M.kindOf(file);
        if (!kind) throw new Error('“' + (file.name || 'This file') + '” is not a video, a picture or a sound.');
        if (!file.size) throw new Error('“' + file.name + '” is empty.');
        const sig = signature(file);
        for (const m of M.items.values()) if (m.sig === sig && !m.missing) return m;
        const info = kind === 'image' ? await probeImage(file) : await probeMedia(file, kind);
        const m = Object.assign({ id: Studio.uid('m'), kind, name: file.name || (kind + ' file'), size: file.size, type: file.type || '', sig }, info, extra || {});
        files.set(m.id, file);
        if (handle) handles.set(m.id, handle);
        M.items.set(m.id, m);
        await keep(m, file, handle);
        return m;
    };

    async function keep(m, file, handle) {
        const row = Object.assign({}, m);
        delete row.missing;
        const small = file.size <= (m.kind === 'video' ? KEEP_VIDEO : KEEP_PICTURE);
        try {
            if (small && !(handle && m.kind === 'video')) row.blob = file.slice(0, file.size, file.type);
            else if (handle) row.handle = handle;
            m.kept = !!(row.blob || row.handle);
            await S.put('media', m.id, row);
        } catch (e) {
            // no room, or a browser that does not keep files: the edit works, the file is asked for next time
            m.kept = false;
            delete row.blob;
            delete row.handle;
            await S.put('media', m.id, row).catch(() => null);
            console.warn('Studio: the browser did not keep', m.name, e);
        }
    }

    /**
     * The files of a saved edit. Resolves with those that need the person:
     * [{ m, needs: 'permission' (a click opens it again) | 'file' (it must be picked again) }].
     */
    M.load = async function (ids) {
        const waiting = [];
        for (const id of ids) {
            if (files.has(id)) continue;
            const row = await S.get('media', id).catch(() => null);
            if (!row) {
                const m = { id, kind: 'video', name: 'A missing file', missing: 'file', duration: 0 };
                M.items.set(id, m);
                waiting.push({ m, needs: 'file' });
                continue;
            }
            const m = Object.assign({}, row);
            delete m.blob;
            delete m.handle;
            m.kept = !!(row.blob || row.handle);
            M.items.set(id, m);
            if (row.blob) {
                files.set(id, new File([row.blob], m.name, { type: m.type }));
                continue;
            }
            if (row.handle) {
                handles.set(id, row.handle);
                try {
                    if ((await row.handle.queryPermission({ mode: 'read' })) === 'granted') {
                        await reopen(m);
                        continue;
                    }
                    m.missing = 'permission';
                } catch (e) {
                    m.missing = 'file';
                }
            } else {
                m.missing = 'file';
            }
            waiting.push({ m, needs: m.missing });
        }
        return waiting;
    };

    async function reopen(m) {
        const file = await handles.get(m.id).getFile(); // throws when it was moved or deleted
        files.set(m.id, file);
        delete m.missing;
    }

    /** With a click: the browser opens the files it already knows again. Resolves with those still missing. */
    M.allow = async function () {
        for (const m of M.items.values()) {
            if (m.missing !== 'permission') continue;
            try {
                if ((await handles.get(m.id).requestPermission({ mode: 'read' })) !== 'granted') continue;
                await reopen(m);
                forget(m.id);
            } catch (e) {
                m.missing = 'file';
            }
        }
        return Array.from(M.items.values()).filter((m) => m.missing);
    };

    /** The person picked the missing file again. false when it is clearly another one. */
    M.relink = async function (id, file, handle, force) {
        const m = M.items.get(id);
        if (!m) return false;
        const kind = M.kindOf(file);
        const known = m.name !== 'A missing file';
        if (known && !force && file.size !== m.size && file.name !== m.name) return false;
        const info = kind === 'image' ? await probeImage(file) : await probeMedia(file, kind);
        if (known && (info.kind || kind) !== m.kind) throw new Error('“' + file.name + '” is not the same kind of file as “' + m.name + '”.');
        forget(id);
        Object.assign(m, info, { kind: info.kind || kind, name: file.name, size: file.size, type: file.type || '', sig: signature(file) });
        delete m.missing;
        files.set(id, file);
        if (handle) handles.set(id, handle);
        await keep(m, file, handle);
        return true;
    };

    function forget(id) {
        if (urls.has(id)) URL.revokeObjectURL(urls.get(id));
        urls.delete(id);
        pictures.delete(id);
        sounds.delete(id);
        const s = strips.get(id);
        if (s) s.close();
        strips.delete(id);
    }

    /** Takes a file out of the edit's files. */
    M.remove = function (id) {
        forget(id);
        files.delete(id);
        handles.delete(id);
        M.items.delete(id);
    };
    M.clear = () => Array.from(M.items.keys()).forEach(M.remove);

    M.file = function (id) {
        const f = files.get(id);
        if (f) return f;
        const m = M.items.get(id);
        throw new Error((m ? '“' + m.name + '”' : 'A file of this video') + ' is not open. Choose it again first.');
    };
    M.has = (id) => files.has(id);
    M.handle = (id) => handles.get(id) || null;

    M.url = function (id) {
        if (!urls.has(id)) urls.set(id, URL.createObjectURL(M.file(id)));
        return urls.get(id);
    };

    // ------------------------------------------------------------------
    // Pictures (a GIF moves)
    // ------------------------------------------------------------------

    const pictures = new Map(); // id -> { promise, done }

    /** The frames of a moving GIF or WebP: [{ bmp, at }] and how long they last, or null for a still picture. */
    async function moving(file) {
        if (typeof window.ImageDecoder !== 'function' || !/^image\/(gif|webp|png|avif)$/.test(file.type)) return null;
        let dec = null;
        try {
            if (!(await window.ImageDecoder.isTypeSupported(file.type))) return null;
            dec = new window.ImageDecoder({ data: await file.arrayBuffer(), type: file.type });
            await dec.tracks.ready;
            const track = dec.tracks.selectedTrack;
            if (!track || !track.animated || track.frameCount < 2) return null;
            const frames = [];
            let at = 0, k = 0, w = 0, h = 0;
            for (let i = 0; i < Math.min(track.frameCount, 600); i++) {
                const { image } = await dec.decode({ frameIndex: i });
                if (!k) {
                    // at most about 100 million pixels for all of it
                    k = Math.min(1, Math.sqrt(1e8 / (image.displayWidth * image.displayHeight * Math.min(track.frameCount, 600))));
                    w = Math.max(1, Math.round(image.displayWidth * k));
                    h = Math.max(1, Math.round(image.displayHeight * k));
                }
                frames.push({ bmp: await createImageBitmap(image, { resizeWidth: w, resizeHeight: h }), at });
                at += Math.max(0.02, (image.duration || 100000) / 1e6);
                image.close();
            }
            return { frames, total: at, w, h };
        } catch (e) {
            return null;
        } finally {
            if (dec) dec.close();
        }
    }

    M.picture = function (id) {
        let p = pictures.get(id);
        if (!p) {
            p = { done: null };
            p.promise = (async () => {
                const img = new Image();
                img.src = M.url(id);
                await img.decode();
                const move = await moving(M.file(id));
                p.done = { el: img, w: img.naturalWidth || 512, h: img.naturalHeight || 512, move };
                M.onChange();
                return p.done;
            })();
            p.promise.catch(() => pictures.delete(id));
            pictures.set(id, p);
        }
        return p;
    };
    /** What a picture shows `local` seconds after it appears, once it is loaded ({ el, w, h } or null). */
    M.pictureAt = function (id, local) {
        const p = M.picture(id).done;
        if (!p) return null;
        if (!p.move) return p;
        const q = Math.max(0, local) % p.move.total;
        let f = p.move.frames[0];
        for (const x of p.move.frames) {
            if (x.at > q + 1e-6) break;
            f = x;
        }
        return { el: f.bmp, w: p.move.w, h: p.move.h };
    };

    // ------------------------------------------------------------------
    // Small pictures along a clip on the timeline
    // ------------------------------------------------------------------

    const STEPS = [0.5, 1, 2, 5, 10, 20, 40, 80, 160, 320, 640];
    const SHOT_H = 54;
    const strips = new Map();
    let queue = [], working = false;

    class Strip {
        constructor(id) {
            this.id = id;
            this.shots = new Map(); // "step|n" -> canvas
            this.asked = new Set();
        }
        async open() {
            if (this.sink) return true;
            if (this.dead) return false;
            try {
                const MB = await Studio.mediabunny();
                this.input = await M.input(M.file(this.id));
                const vt = await this.input.getPrimaryVideoTrack();
                if (!vt || !(await vt.canDecode())) throw new Error('no picture');
                const w = await readOf(vt, 'getDisplayWidth', 'displayWidth'), h = await readOf(vt, 'getDisplayHeight', 'displayHeight');
                this.packets = new MB.EncodedPacketSink(vt);
                this.sink = new MB.CanvasSink(vt, { width: Math.max(8, Math.round(SHOT_H * Math.min(3, w / h))), height: SHOT_H, fit: 'cover' });
                return true;
            } catch (e) {
                this.dead = true;
                return false;
            }
        }
        close() {
            this.dead = true;
            if (this.input && this.input.dispose) this.input.dispose();
        }
    }

    /** The picture of a video at (about) t for a timeline with one every `gap` seconds: a canvas, or null until it is made. */
    M.shot = function (id, t, gap) {
        if (!files.has(id)) return null;
        let s = strips.get(id);
        if (!s) strips.set(id, (s = new Strip(id)));
        const step = STEPS.find((x) => x >= gap * 0.75) || STEPS[STEPS.length - 1];
        const n = Math.max(0, Math.floor(t / step));
        const key = step + '|' + n;
        const have = s.shots.get(key);
        if (have) return have;
        if (!s.dead && !s.asked.has(key)) {
            s.asked.add(key);
            queue.push({ s, key, t: n * step + 0.02, step });
            // scrolling fast: the ones passed by long ago are asked for again when seen again
            if (queue.length > 240) queue.splice(0, queue.length - 240).forEach((q) => q.s.asked.delete(q.key));
            work();
        }
        // meanwhile the nearest one of another size
        for (let i = STEPS.length - 1; i >= 0; i--) {
            const near = s.shots.get(STEPS[i] + '|' + Math.max(0, Math.floor(t / STEPS[i])));
            if (near) return near;
        }
        return null;
    };

    async function work() {
        if (working) return;
        working = true;
        let last = performance.now();
        while (queue.length) {
            const { s, key, t, step } = queue.pop(); // the newest first: what is on the screen now
            if (!(await s.open())) continue;
            try {
                // the key frame near it (one picture to decode); else the exact time
                let at = t;
                const k = await s.packets.getKeyPacket(t, { metadataOnly: true });
                if (k && t - k.timestamp <= Math.max(1, step * 0.8)) at = Math.max(0, k.timestamp);
                const w = await s.sink.getCanvas(at);
                if (w) {
                    if (s.shots.size > 900) {
                        s.shots.clear();
                        s.asked.clear();
                    }
                    s.shots.set(key, w.canvas);
                }
            } catch (e) { /* this one stays without */ }
            if (performance.now() - last > 160) {
                last = performance.now();
                M.onChange('shots');
                await Studio.sleep(0);
            }
        }
        working = false;
        M.onChange('shots');
    }

    // ------------------------------------------------------------------
    // The picture of a sound: its loudest point every 1/50 s, read bit by bit
    // ------------------------------------------------------------------

    M.BUCKET = 0.02;
    const sounds = new Map(); // id -> { data: Uint8Array (0..255), done, failed, progress, promise }
    let line = Promise.resolve(); // one file at a time

    M.peaks = function (id) {
        let p = sounds.get(id);
        if (p) return p;
        const m = M.items.get(id);
        if (!m || !files.has(id) || !m.hasAudio) return null;
        p = { data: new Uint8Array(Math.ceil(m.duration / M.BUCKET) + 2), done: false, failed: false, progress: 0 };
        sounds.set(id, p);
        p.promise = line = line.then(() => (sounds.get(id) === p ? readPeaks(id, m, p) : null)).catch((e) => {
            console.warn('Studio: could not read the sound of', m.name, e);
            p.failed = true;
        }).then(() => {
            p.done = true;
            M.onChange('peaks');
            return p;
        });
        return p;
    };

    async function readPeaks(id, m, p) {
        const kept = await S.get('cache', 'peaks|' + m.sig).catch(() => null);
        if (kept && kept.length === p.data.length) {
            p.data = kept;
            return;
        }
        const MB = await Studio.mediabunny();
        const input = await M.input(M.file(id));
        try {
            const at = await input.getPrimaryAudioTrack();
            if (!at || !(await at.canDecode())) {
                p.failed = true;
                return;
            }
            const sink = new MB.AudioSampleSink(at);
            let buf = null, rested = performance.now(), told = rested;
            for await (const s of sink.samples()) {
                const t0 = s.timestamp;
                try {
                    const n = s.numberOfFrames, rate = s.sampleRate;
                    if (!buf || buf.length < n) buf = new Float32Array(n);
                    const v = buf.subarray(0, n);
                    s.copyTo(v, { planeIndex: 0, format: 'f32-planar' });
                    let i = 0;
                    while (i < n) {
                        const b = Math.floor((t0 + i / rate) / M.BUCKET + 1e-6);
                        const end = Math.min(n, Math.max(i + 1, Math.ceil(((b + 1) * M.BUCKET - t0) * rate)));
                        if (b >= 0 && b < p.data.length) {
                            let top = 0;
                            for (let j = i; j < end; j++) {
                                const a = v[j] < 0 ? -v[j] : v[j];
                                if (a > top) top = a;
                            }
                            const q = Math.min(255, Math.round(top * 255));
                            if (q > p.data[b]) p.data[b] = q;
                        }
                        i = end;
                    }
                } finally {
                    s.close();
                }
                const now = performance.now();
                if (now - rested > 24) {
                    p.progress = clamp(t0 / m.duration, 0, 1);
                    if (now - told > 900) {
                        told = now;
                        M.onChange('peaks');
                    }
                    await Studio.sleep(0);
                    rested = performance.now();
                    if (!files.has(id) || sounds.get(id) !== p) return; // the edit was closed
                }
            }
            if (m.duration > 60) await S.put('cache', 'peaks|' + m.sig, p.data).catch(() => null);
        } finally {
            if (input.dispose) input.dispose();
        }
    }

    // ------------------------------------------------------------------
    // Picking
    // ------------------------------------------------------------------

    const TYPES = {
        video: [{ description: 'Videos', accept: { 'video/*': ['.mp4', '.m4v', '.mov', '.webm', '.mkv'] } }],
        image: [{ description: 'Pictures', accept: { 'image/*': ['.png', '.jpg', '.jpeg', '.webp', '.gif', '.avif', '.svg', '.bmp'] } }],
        audio: [{ description: 'Sounds', accept: { 'audio/*': ['.mp3', '.m4a', '.aac', '.wav', '.ogg', '.opus', '.flac'] } }],
    };
    TYPES.any = [{
        description: 'Videos, pictures and sounds',
        accept: { 'video/*': ['.mp4', '.m4v', '.mov', '.webm', '.mkv'], 'image/*': ['.png', '.jpg', '.jpeg', '.webp', '.gif', '.avif', '.svg', '.bmp'], 'audio/*': ['.mp3', '.m4a', '.aac', '.wav', '.ogg', '.opus', '.flac'] },
    }];

    /** The computer's file window (needs a click). Resolves with [{ file, handle }], empty when it was closed. */
    M.pick = async function (kind, many, startIn) {
        kind = TYPES[kind] ? kind : 'any';
        if (typeof window.showOpenFilePicker === 'function') {
            try {
                const opts = { multiple: !!many, types: TYPES[kind], id: kind === 'video' ? 'meetly-recordings' : 'meetly-media' };
                if (startIn) opts.startIn = startIn;
                const list = await window.showOpenFilePicker(opts);
                return Promise.all(list.map(async (handle) => ({ file: await handle.getFile(), handle })));
            } catch (e) {
                if (e && e.name === 'AbortError') return [];
                console.warn('Studio: the file window did not open; the plain one is used', e);
            }
        }
        return new Promise((resolve) => {
            const el = document.createElement('input');
            el.type = 'file';
            el.multiple = !!many;
            el.accept = kind === 'any' ? M.ACCEPT : kind + '/*' + (kind === 'video' ? ',.mkv,.mov' : '');
            el.style.display = 'none';
            document.body.appendChild(el);
            let over = false;
            const done = (v) => {
                if (over) return;
                over = true;
                el.remove();
                resolve(v);
            };
            el.onchange = () => done(Array.from(el.files).map((file) => ({ file, handle: null })));
            // a moment's wait: some browsers say "cancel" just before the chosen file arrives
            el.oncancel = () => setTimeout(() => done([]), 400);
            el.click();
        });
    };

    /** The files of a drop, with their handles where the browser gives them (call it at once, in the drop). */
    M.dropped = function (dt) {
        const waits = [];
        for (const it of Array.from(dt.items || [])) {
            if (it.kind !== 'file') continue;
            const file = it.getAsFile();
            const handle = typeof it.getAsFileSystemHandle === 'function' ? it.getAsFileSystemHandle().catch(() => null) : Promise.resolve(null);
            waits.push(handle.then((h) => (h && h.kind === 'directory' ? null : { file, handle: h })));
        }
        if (!waits.length) return Promise.resolve(Array.from(dt.files || []).map((file) => ({ file, handle: null })));
        return Promise.all(waits).then((l) => l.filter((x) => x && x.file));
    };
})();
