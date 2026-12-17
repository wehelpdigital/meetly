/*
 * Meetly meeting room (ported from DS AXIS Meet): recording, in the host's browser (the room's owner, signed in).
 *
 * The stage canvas (exactly what everyone sees: layout, effects, lower
 * thirds) plus the whole mix (every voice, shared-tab sound, music, sound
 * effects, media) is recorded with MediaRecorder. Pieces are written to the
 * browser's private disk (OPFS) as they come, through a worker's sync access
 * handle, so a crash or a closed tab loses at most a couple of seconds and
 * the file can still be saved later from this page. A small audio-only copy
 * (Opus, ~24 kb/s) is kept too: a transcript is made from it if the owner
 * asks for one.
 *
 * Before it starts the host chooses a folder on this computer (Chrome and
 * Edge: File System Access; remembered for the next time). The recording is
 * written into that folder as it is made too ("… (recording).mp4"), so the
 * host's own copy never depends on the upload. A browser without folders
 * downloads a copy as soon as it stops.
 *
 * After Stop (the server row's status follows, MeetRecording::STATUSES):
 *   1. saving     the files are closed and the video is re-packed into a
 *                 regular MP4 on this computer (no re-encoding, Mediabunny),
 *                 written into the folder and checked byte for byte (then
 *                 the "(recording)" file goes);
 *   2. local      it is saved on this computer, and the host is asked
 *                 (Meet.ask) whether to upload a copy to the Meetly library
 *                 (with how much of the plan's storage it would use): Upload
 *                 a copy / Not now, with "Make an AI summary after it
 *                 uploads" when the plan has it. Not now keeps it only in
 *                 the folder (the browser's own copy is let go);
 *   3. uploading  only once the host says Upload: the audio copy, then the
 *                 video, into the owner's library (Studio.upload: chunks
 *                 retried, a failed upload continues where it stopped), then
 *                 attach; nothing is transcribed by itself;
 *   4. ready      uploaded (the server checked the stored copy is whole);
 *                 the private disk is cleaned. The folder's copy is the
 *                 host's: Meetly never deletes it.
 * A failed upload leaves it "local" with the reason (on the server too), and
 * the Studio's Record section (and the end screen) offer Upload again /
 * Download / Discard (Save to folder when it is not in one yet); recordings
 * left from earlier meetings show there too.
 * A Free plan's video carries "Made with Meetly" (meet-stage.js draws it
 * while this browser records).
 *
 * While recording, the host's meta says rec: true, so everyone sends the
 * host their best picture (the episode is made of the host's stage).
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const DIR = 'meet-recordings';

    const Rec = Meet.recorder = {
        state: 'idle', id: null, info: null, startedPerf: 0, pausedTotal: 0, pausedAt: 0,
        speakers: null, layout: null, lastSpeaker: undefined, lastLayout: '',
    };
    Rec.available = () => !!(C.rec && C.studio && window.MediaRecorder && HTMLCanvasElement.prototype.captureStream);

    // ------------------------------------------------------------------
    // The private disk, written by a worker (sync access handles go straight
    // to the file: nothing waits in memory, nothing is lost on a crash)
    // ------------------------------------------------------------------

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
                '    else if (op === "append") { const a = h[name]; a.write(new Uint8Array(buf), { at: a.getSize() }); }',
                '    else if (op === "writeAt") { h[name].write(new Uint8Array(buf), { at }); }',
                '    else if (op === "flush") { h[name] && h[name].flush(); }',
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
    async function fileOf(name) {
        const fh = await (await dirHandle()).getFileHandle(name);
        return fh.getFile();
    }
    async function remove(name) {
        try {
            await (await dirHandle()).removeEntry(name);
        } catch (e) { /* already gone */ }
    }
    const enc = (o) => new TextEncoder().encode(JSON.stringify(o)).buffer;
    /**
     * Does the private disk work here? Asked once: calls that come at the same
     * time share the one check (two at once would lock each other's test
     * file, and one would wrongly answer no).
     */
    let opfsCheck = null;
    function opfs() {
        if (!opfsCheck) {
            opfsCheck = (async () => {
                const probe = '.probe-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
                try {
                    await disk('put', probe, enc({ ok: 1 }));
                    await remove(probe);
                    return true;
                } catch (e) {
                    return false;
                }
            })();
        }
        return opfsCheck;
    }

    /** A sink for MediaRecorder pieces: the private disk, or memory when there is none. */
    class Sink {
        constructor(name) {
            this.name = name;
            this.mem = null;
            this.chain = Promise.resolve();
            this.bytes = 0;
            this.failed = null;
        }
        async open() {
            if (await opfs()) {
                try {
                    await disk('open', this.name);
                    return;
                } catch (e) {
                    console.warn('Meet: the private disk refused the recording file; keeping it in memory', e);
                }
            }
            this.mem = [];
        }
        add(blob) {
            this.bytes += blob.size;
            if (this.mem) {
                this.mem.push(blob);
                return;
            }
            this.chain = this.chain.then(async () => {
                if (this.failed) return;
                try {
                    // in slices: one huge piece (a recorder that held everything back) would not fit in one buffer
                    const slice = 16 * 1024 * 1024;
                    for (let at = 0; at < blob.size; at += slice) {
                        await disk('append', this.name, await blob.slice(at, Math.min(blob.size, at + slice)).arrayBuffer());
                    }
                } catch (e) {
                    this.failed = e;
                }
            });
            // flushed to the disk every 5 pieces (about 10 s): even a power cut loses no more than that
            if (++this.pieces % 5 === 0) this.chain = this.chain.then(() => disk('flush', this.name).catch(() => null));
        }
        async close() {
            await this.chain;
            if (!this.mem) await disk('close', this.name).catch(() => null);
            if (this.failed) throw this.failed;
        }
        async file(type) {
            if (this.mem) return new Blob(this.mem, { type });
            const f = await fileOf(this.name);
            return f.type ? f : new File([f], this.name, { type });
        }
    }
    Sink.prototype.pieces = 0;

    // ------------------------------------------------------------------
    // The host's own folder (File System Access: Chrome and Edge)
    // ------------------------------------------------------------------

    const Folder = Rec.folder = {
        supported: () => typeof window.showDirectoryPicker === 'function' && !!window.isSecureContext,
        /** The folder chosen last (kept in IndexedDB for the next recording). */
        handle: null,
        /** Each recording's own folder: id → handle (kept in IndexedDB too). */
        dirs: new Map(),
    };

    /** A value kept in this browser's IndexedDB (folder handles survive a reload there). Without value: read it. */
    function kv(key, value) {
        return new Promise((resolve, reject) => {
            const req = indexedDB.open('meetly-recorder', 1);
            req.onupgradeneeded = () => req.result.createObjectStore('kv');
            req.onerror = () => reject(req.error);
            req.onsuccess = () => {
                const db = req.result;
                const tx = db.transaction('kv', value === undefined ? 'readonly' : 'readwrite');
                const store = tx.objectStore('kv');
                const op = value === undefined ? store.get(key) : value === null ? store.delete(key) : store.put(value, key);
                tx.oncomplete = () => {
                    db.close();
                    resolve(value === undefined ? op.result : value);
                };
                tx.onerror = tx.onabort = () => {
                    db.close();
                    reject(tx.error);
                };
            };
        });
    }

    /** May this page write in the folder? ask (only with a click): the browser asks the host when it has forgotten. */
    async function permitted(dir, ask) {
        if (!dir) return false;
        const o = { mode: 'readwrite' };
        try {
            if ((await dir.queryPermission(o)) === 'granted') return true;
            return ask ? (await dir.requestPermission(o)) === 'granted' : false;
        } catch (e) {
            return false;
        }
    }

    /** Writes and removes a small file: the folder takes files (not a protected one). */
    async function writeTest(dir) {
        const name = 'meetly-check-' + Date.now() + '.txt';
        const fh = await dir.getFileHandle(name, { create: true });
        const w = await fh.createWritable();
        await w.write('Meetly checks that recordings can be saved here. This file deletes itself.');
        await w.close();
        await dir.removeEntry(name).catch(() => null);
    }

    function folderError(e, dir) {
        const why = e && e.name === 'NotAllowedError' ? 'the browser did not allow it' : e && e.name === 'QuotaExceededError' ? 'the disk is full' : (e && e.message) || 'it refused';
        return new Error('Meetly cannot save in “' + (dir ? dir.name : 'that folder') + '”: ' + why + '.');
    }

    Folder.saved = async function () {
        if (!Folder.handle) Folder.handle = (await kv('folder').catch(() => null)) || null;
        return Folder.handle;
    };

    /** Opens the folder picker (needs a click); checks the folder takes files and remembers it. null when closed. */
    Folder.choose = async function () {
        let dir;
        try {
            const saved = await Folder.saved();
            dir = await window.showDirectoryPicker(Object.assign({ id: 'meetly-recordings', mode: 'readwrite' }, saved ? { startIn: saved } : { startIn: 'videos' }));
        } catch (e) {
            if (e && e.name === 'AbortError') return null;
            throw folderError(e);
        }
        try {
            await writeTest(dir);
        } catch (e) {
            throw folderError(e, dir);
        }
        Folder.handle = dir;
        await kv('folder', dir).catch(() => null);
        return dir;
    };

    /** The folder chosen before (needs a click when the browser asks again); checked like a new one. */
    Folder.use = async function (dir) {
        if (!(await permitted(dir, true))) throw new Error('Meetly was not allowed to save in “' + dir.name + '”. Choose the folder again.');
        try {
            await writeTest(dir);
        } catch (e) {
            throw folderError(e, dir);
        }
        Folder.handle = dir;
        return dir;
    };

    /** The folder a recording is saved in, or null. */
    async function dirOf(info) {
        if (!info.folder) return null;
        if (Folder.dirs.has(info.id)) return Folder.dirs.get(info.id);
        const dir = (await kv('dir-' + info.id).catch(() => null)) || null;
        if (dir) Folder.dirs.set(info.id, dir);
        return dir;
    }
    async function keepDir(info, dir) {
        Folder.dirs.set(info.id, dir);
        await kv('dir-' + info.id, dir).catch(() => null);
    }

    /** With a click: the browser lets this page into the recording's folder again (it asks the host when it forgot). */
    Folder.allow = async function (info) {
        return permitted(await dirOf(info), true);
    };

    function cleanName(s) {
        return String(s || '').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').replace(/\s+/g, ' ').trim().replace(/[. ]+$/, '').slice(0, 120) || 'Recording';
    }
    /** "Weekly sync · Dec 17, 2026 14.05": the recording's title and the time it started. */
    function baseName(info) {
        const d = new Date(info.startedAtMs || Date.now());
        const p = (n) => String(n).padStart(2, '0');
        return cleanName(info.title) + ' ' + p(d.getHours()) + '.' + p(d.getMinutes());
    }
    /** base.ext, or base (2).ext ... when that name is taken. */
    async function freeName(dir, base, ext) {
        for (let n = 1; n < 100; n++) {
            const name = base + (n > 1 ? ' (' + n + ')' : '') + '.' + ext;
            try {
                await dir.getFileHandle(name);
            } catch (e) {
                if (e && e.name === 'NotFoundError') return name;
                if (e && e.name !== 'TypeMismatchError') throw e;
            }
        }
        return base + ' ' + Date.now() + '.' + ext;
    }
    /** A file in the recording's folder (the finished one, else the one written while recording), when the page may read it. */
    async function folderFile(info) {
        const dir = await dirOf(info);
        if (!dir) return null;
        if (!(await permitted(dir, false))) {
            const err = new Error('Meetly needs your permission to open the folder “' + dir.name + '” again: press the button again and allow it.');
            err.permission = true;
            throw err;
        }
        for (const name of [info.folder.file, info.folder.rawOk ? info.folder.raw : null]) {
            if (!name) continue;
            try {
                const f = await (await dir.getFileHandle(name)).getFile();
                if (f.size) return f;
            } catch (e) { /* moved or deleted */ }
        }
        return null;
    }

    /**
     * The recording as it is made, straight into the host's folder (a
     * writable stream: the file shows under its name when it is closed at
     * Stop). A write that fails stops this copy only; the browser's own copy
     * goes on and the folder gets the finished file after Stop.
     */
    class FolderSink {
        constructor(dir, name) {
            this.dir = dir;
            this.name = name;
            this.chain = Promise.resolve();
            this.bytes = 0;
            this.failed = null;
        }
        async open() {
            this.fh = await this.dir.getFileHandle(this.name, { create: true });
            this.w = await this.fh.createWritable();
        }
        add(blob) {
            this.chain = this.chain.then(async () => {
                if (this.failed) return;
                try {
                    await this.w.write(blob);
                    this.bytes += blob.size;
                } catch (e) {
                    this.failed = e;
                }
            });
        }
        /** Closes it and checks it holds every byte written. Resolves with its size. */
        async close() {
            await this.chain;
            if (this.failed) {
                await this.w.abort().catch(() => null);
                await this.dir.removeEntry(this.name).catch(() => null);
                throw this.failed;
            }
            await this.w.close();
            const size = (await this.fh.getFile()).size;
            if (size !== this.bytes) throw new Error('the folder’s file has ' + size + ' of ' + this.bytes + ' bytes');
            return size;
        }
    }

    // ------------------------------------------------------------------
    // Start / pause / stop
    // ------------------------------------------------------------------

    /**
     * Can this browser's MediaRecorder be told how often to make a keyframe?
     * (an option it knows is read when the recorder is made; one it does not
     * know is not.)
     */
    let keyframesKnown = null;
    function keyframeOption() {
        if (keyframesKnown === null) {
            keyframesKnown = false;
            try {
                new MediaRecorder(new MediaStream(), { get videoKeyFrameIntervalDuration() {
                    keyframesKnown = true;
                    return 2000;
                } });
            } catch (e) { /* not this way */ }
        }
        return keyframesKnown;
    }
    /**
     * The recording's format. MP4 (H.264 + AAC, what every player and editor
     * opens) only where a keyframe can be asked for every 2 s: without one,
     * the stage (a picture that changes little) gets no keyframe after the
     * first, and the MP4 recorder holds the whole video back until Stop (in
     * memory: a crash loses it all, and Stop hands over one huge piece).
     * WebM hands out its pieces every 2 s by itself (re-packed as MP4 after
     * Stop).
     */
    function pickMime() {
        const mp4 = ['video/mp4;codecs=avc1.640028,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a'];
        const webm = ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
        const list = keyframeOption() ? mp4.concat(webm) : webm.concat(mp4);
        return list.find((m) => MediaRecorder.isTypeSupported(m)) || '';
    }
    function elapsedMs() {
        if (!Rec.startedPerf) return 0;
        const now = Rec.pausedAt || performance.now();
        return Math.max(0, Math.round(now - Rec.startedPerf - Rec.pausedTotal));
    }
    Rec.elapsed = () => elapsedMs() / 1000;

    function logSpeaker(force) {
        if (Rec.state !== 'recording') return;
        let id = Meet.levels.active;
        if (id === 'me') id = Meet.me.peerId;
        const onStage = id && Meet.stage.targets[id];
        const who = onStage ? id : null;
        if (who !== Rec.lastSpeaker || force) {
            Rec.lastSpeaker = who;
            Rec.speakers.track.push([elapsedMs(), who]);
            if (who) {
                const p = Meet.people.get(who);
                Rec.speakers.names[who] = who === Meet.me.peerId ? Meet.me.name : p ? p.name : 'Guest';
            }
        }
    }
    function logLayout(force) {
        if (Rec.state !== 'recording') return;
        const sig = JSON.stringify(Meet.stage.targets);
        if (sig !== Rec.lastLayout || force) {
            Rec.lastLayout = sig;
            Rec.layout.push([elapsedMs(), JSON.parse(sig)]);
        }
    }
    let logTimer = null;

    /** opts: {quality: 720|1080, title?, folder?: the folder handle chosen for it (Folder.choose / Folder.use)} */
    Rec.start = async function (opts) {
        if (Rec.state !== 'idle') return;
        if (!Rec.available()) throw new Error('Recording works in Chrome or Edge on a computer, for the meeting’s host (signed in to Meetly).');
        opts = opts || {};
        Rec.state = 'starting';
        Meet.emit('rec-state', Rec.state);
        try {
            const S = Meet.stage;
            if (opts.quality === '720') S.resize(1280, 720);
            else if (opts.quality === '1080') S.resize(1920, 1080);
            Meet.audio.resume();
            const title = (opts.title || (Meet.room.title || C.title || 'Meeting') + ' · ' + new Date().toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })).slice(0, 150);
            const startedAtMs = Math.round(Meet.now());
            const res = await Studio.api('POST', C.rec.begin, { code: C.code, title, startedAtMs, width: S.W, height: S.H });
            const id = res.data.id;
            const mime = pickMime();
            const ext = /mp4/.test(mime) ? 'mp4' : 'webm';
            const info = Rec.info = {
                id, title, startedAtMs, width: S.W, height: S.H, mime, ext, state: 'recording',
                video: 'rec-' + id + '.' + ext, audio: 'rec-' + id + '-audio.webm', meta: 'rec-' + id + '.json', thumb: null, uploaded: {}, uploads: {},
                ai: res.data.ai || null, summary: false, storage: res.data.storage || null,
            };
            const vSink = Rec.vSink = new Sink(info.video);
            const aSink = Rec.aSink = new Sink(info.audio);
            await vSink.open();
            await aSink.open();
            Rec.inMemory = info.inMemory = !!vSink.mem;
            Rec.fSink = null;
            Rec.warned = {};
            if (opts.folder) {
                info.folder = { name: opts.folder.name, base: baseName(info), raw: null, rawOk: false, file: null, bytes: 0, saved: false, error: null };
                await keepDir(info, opts.folder);
                try {
                    const raw = await freeName(opts.folder, info.folder.base + ' (recording)', ext);
                    const fs = new FolderSink(opts.folder, raw);
                    await fs.open();
                    Rec.fSink = fs;
                    info.folder.raw = raw;
                } catch (e) {
                    console.warn('Meet: the folder does not take the recording as it is made; it gets the finished file after Stop', e);
                    info.folder.error = e.message;
                    Meet.toast('warning', 'Meetly could not start writing in “' + opts.folder.name + '” (' + e.message + '). The recording is kept in this browser and put in the folder when you stop.', 'Your folder');
                }
            }
            await saveInfo();

            S.start(true); // keep drawing in a background tab
            const vTrack = S.canvas.captureStream(30).getVideoTracks()[0];
            const aTrack = Meet.audio.rec.stream.getAudioTracks()[0];
            const big = S.W * S.H >= 1920 * 1080;
            // a keyframe every 2 s: the recorder hands its pieces out as it goes (to the disk), never all at Stop
            Rec.mr = new MediaRecorder(new MediaStream([vTrack, aTrack]), Object.assign({ videoBitsPerSecond: big ? 6000000 : 3500000, audioBitsPerSecond: 192000, videoKeyFrameIntervalDuration: 2000 }, mime ? { mimeType: mime } : {}));
            Rec.mr.ondataavailable = (e) => {
                if (!e.data || !e.data.size) return;
                vSink.add(e.data);
                if (Rec.fSink) Rec.fSink.add(e.data);
            };
            const aMime = ['audio/webm;codecs=opus', 'audio/webm'].find((m) => MediaRecorder.isTypeSupported(m));
            Rec.ar = aMime ? new MediaRecorder(new MediaStream([aTrack]), { mimeType: aMime, audioBitsPerSecond: 24000 }) : null;
            if (Rec.ar) Rec.ar.ondataavailable = (e) => e.data && e.data.size && aSink.add(e.data);
            Rec.vTrack = vTrack;

            Rec.speakers = { names: {}, track: [] };
            Rec.layout = [];
            Rec.lastSpeaker = undefined;
            Rec.lastLayout = '';
            Rec.mr.start(2000);
            if (Rec.ar) Rec.ar.start(5000);
            Rec.startedPerf = performance.now();
            Rec.pausedTotal = 0;
            Rec.pausedAt = 0;
            Rec.id = id;
            Rec.state = 'recording';
            logSpeaker(true);
            logLayout(true);
            logTimer = setInterval(() => {
                logSpeaker();
                logLayout();
                if (!info.thumb && elapsedMs() > 15000) info.thumb = snapshot();
                const fs = Rec.fSink;
                if (vSink.failed && (!fs || fs.failed)) {
                    Meet.toast('error', 'The recording could not be written to this computer: ' + vSink.failed.message);
                    Rec.stop();
                } else if (vSink.failed && !Rec.warned.browser) {
                    Rec.warned.browser = true;
                    Meet.toast('warning', 'This browser’s storage stopped taking the recording (' + vSink.failed.message + '). It goes on into your folder “' + info.folder.name + '”.', 'Still recording');
                } else if (fs && fs.failed && !Rec.warned.folder) {
                    Rec.warned.folder = true;
                    Meet.toast('warning', 'Your folder “' + info.folder.name + '” stopped taking the recording (' + fs.failed.message + '). It goes on in this browser’s storage and is put in a folder when you stop.', 'Still recording');
                }
            }, 250);
            Meet.setMeta({ rec: true });
            Meet.emit('rec-state', Rec.state);
        } catch (e) {
            Rec.state = 'idle';
            Meet.stage.start(false);
            if (Rec.fSink) {
                Rec.fSink.failed = new Error('the recording did not start');
                Rec.fSink.close().catch(() => null); // the empty file goes
                Rec.fSink = null;
            }
            Meet.emit('rec-state', Rec.state);
            throw e;
        }
    };

    Rec.pause = function () {
        if (Rec.state === 'recording') {
            Rec.mr.pause();
            if (Rec.ar) Rec.ar.pause();
            Rec.pausedAt = performance.now();
            Rec.state = 'paused';
        } else if (Rec.state === 'paused') {
            Rec.pausedTotal += performance.now() - Rec.pausedAt;
            Rec.pausedAt = 0;
            Rec.mr.resume();
            if (Rec.ar) Rec.ar.resume();
            Rec.state = 'recording';
            logSpeaker(true);
            logLayout(true);
        }
        Meet.emit('rec-state', Rec.state);
    };

    function stopped(mr) {
        return new Promise((resolve) => {
            if (!mr || mr.state === 'inactive') return resolve();
            mr.addEventListener('stop', () => resolve(), { once: true });
            mr.stop();
        });
    }

    Rec.stop = async function () {
        if (Rec.state !== 'recording' && Rec.state !== 'paused') return;
        if (Rec.state === 'paused') {
            Rec.pausedTotal += performance.now() - Rec.pausedAt;
            Rec.pausedAt = 0;
        }
        const info = Rec.info;
        const durationMs = elapsedMs();
        if (!info.thumb) info.thumb = snapshot();
        Rec.state = 'stopping';
        Meet.emit('rec-state', Rec.state);
        clearInterval(logTimer);
        await Promise.all([stopped(Rec.mr), stopped(Rec.ar)]);
        if (Rec.vTrack) Rec.vTrack.stop();
        Meet.setMeta({ rec: false });
        Meet.stage.start(false);
        let writeError = null;
        try {
            await Rec.vSink.close();
        } catch (e) {
            writeError = e;
        }
        await Rec.aSink.close().catch(() => null);
        if (Rec.fSink) {
            try {
                info.folder.rawBytes = await Rec.fSink.close();
                info.folder.rawOk = true;
            } catch (e) {
                console.warn('Meet: the folder’s copy made while recording is not whole; the finished file goes there now', e);
                info.folder.rawOk = false;
            }
            Rec.fSink = null;
        }
        // the browser's copy broke off: the folder's (whole) copy is the recording
        if (writeError && info.folder && info.folder.rawOk) {
            info.opfsBroken = true;
            console.warn('Meet: the browser’s copy is not whole; the folder’s is used', writeError);
            writeError = null;
        }
        info.durationMs = durationMs;
        info.speakers = Rec.speakers;
        info.layout = Rec.layout;
        info.state = 'stopped';
        info.noAudio = !Rec.ar || !Rec.aSink.bytes;
        await saveInfo();
        tell(info, { status: 'saving', durationMs, speakers: JSON.stringify(info.speakers), layout: JSON.stringify(info.layout) });
        if (info.inMemory) {
            Rec.mem.set(info.id, { info, video: await Rec.vSink.file(info.mime || 'video/webm'), audio: info.noAudio ? null : await Rec.aSink.file('audio/webm'), final: null });
        }
        Rec.startedPerf = 0;
        Rec.state = 'idle';
        Meet.emit('rec-state', Rec.state);
        if (writeError) {
            Meet.toast('error', 'Part of the recording could not be written: ' + writeError.message);
        }
        // finished on this computer, then the host is asked whether to upload it (in the background of the meeting)
        Rec.finish(info).catch((e) => e.shown || Meet.toast('error', e.message, 'The recording was not saved'));
    };

    function warnUnload(e) {
        if (Rec.state === 'recording' || Rec.state === 'paused' || Rec.saving || Rec.mem.size) {
            e.preventDefault();
            e.returnValue = Rec.mem.size ? 'A recording is only in this tab’s memory: upload or download it first.' : 'A recording is still being made or saved.';
            return e.returnValue;
        }
        return undefined;
    }
    window.addEventListener('beforeunload', warnUnload);

    async function saveInfo(info) {
        info = info || Rec.info;
        if (!info || info.inMemory) return;
        try {
            await disk('put', info.meta, enc(info));
        } catch (e) { /* the file itself is what matters */ }
    }

    /** The server's row, told in order (one request after the other), each tried again while the connection is down. */
    const told = new Map();
    function tell(info, fields) {
        const body = Object.assign({ id: info.id }, fields);
        const next = (told.get(info.id) || Promise.resolve())
            .then(() => Studio.retry(() => Studio.api('POST', C.rec.update, body)))
            .catch(() => null);
        told.set(info.id, next);
        return next;
    }

    /** Recordings this tab is saving or uploading right now: id → saving | uploading. */
    const busy = new Map();
    function setBusy(id, phase) {
        if (phase) busy.set(id, phase);
        else busy.delete(id);
        Meet.emit('rec-saving', busy.size > 0);
    }
    Object.defineProperty(Rec, 'saving', { get: () => busy.size > 0 });
    Rec.isBusy = (id) => busy.has(id);
    /** Recordings kept in this tab's memory (no private disk): id → {info, video, audio, final}. */
    Rec.mem = new Map();

    function snapshot() {
        try {
            const S = Meet.stage;
            const c = document.createElement('canvas');
            c.width = 640;
            c.height = Math.round(640 * S.H / S.W);
            c.getContext('2d').drawImage(S.canvas, 0, 0, c.width, c.height);
            return c.toDataURL('image/jpeg', 0.78);
        } catch (e) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Saving: re-pack as MP4 on this computer, ask, then upload
    // ------------------------------------------------------------------

    /** Re-packs the recording as a plain MP4 (copies the packets; nothing is re-encoded). */
    async function repack(info, file, onProgress) {
        const MB = await Studio.mediabunny();
        const outName = 'rec-' + info.id + '-final.mp4';
        const input = new MB.Input({ source: new MB.BlobSource(file), formats: MB.ALL_FORMATS });
        let sink = null, mem = null;
        let target;
        if (!info.inMemory && await opfs()) {
            await disk('open', outName);
            const ws = new WritableStream({
                write: (chunk) => disk('writeAt', outName, chunk.data.slice().buffer, chunk.position),
            });
            target = new MB.StreamTarget(ws, { chunked: true, chunkSize: 8 * 1024 * 1024 });
            sink = outName;
        } else {
            mem = new MB.BufferTarget();
            target = mem;
        }
        try {
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: sink ? false : 'in-memory' }), target });
            const conv = await MB.Conversion.init({ input, output });
            if (!conv.isValid) throw new Error('This recording cannot be re-packed here.');
            conv.onProgress = (p) => onProgress && onProgress(p);
            await conv.execute();
        } catch (e) {
            if (sink) {
                await disk('close', sink).catch(() => null);
                await remove(sink);
            }
            throw e;
        }
        if (sink) {
            await disk('close', sink);
            info.final = sink;
            return fileOf(sink);
        }
        return new Blob([mem.buffer], { type: 'video/mp4' });
    }

    function progress(phase, p, info) {
        Meet.emit('rec-progress', { phase, p: Math.max(0, Math.min(1, p || 0)), info });
    }

    /**
     * The video to upload or download: the re-packed MP4 when there is one,
     * else the file as it was recorded; from the browser's storage, else from
     * the host's folder (opts.noFolder: not from there).
     */
    async function videoFile(info, opts) {
        opts = opts || {};
        const mem = Rec.mem.get(info.id);
        if (mem) return mem.final || mem.video;
        if (info.final && !info.offloaded) {
            const f = await fileOf(info.final).catch(() => null);
            if (f && f.size) return f;
        }
        if (!info.opfsBroken && !info.offloaded) {
            const f = await fileOf(info.video).catch(() => null);
            if (f && f.size) return f;
        }
        if (!opts.noFolder && info.folder) {
            const f = await folderFile(info);
            if (f) return f;
            throw new Error('The recording is not in the folder “' + info.folder.name + '” any more (moved, renamed or deleted?).');
        }
        throw new Error('The recording’s file is not on this computer any more (the browser may have cleared its storage).');
    }
    /** The file as it was recorded (to re-pack): the browser's copy, else the folder's. */
    async function recordedFile(info) {
        if (!info.opfsBroken && !info.offloaded) {
            const f = await fileOf(info.video).catch(() => null);
            if (f && f.size) return f;
        }
        const f = info.folder ? await folderFile(info).catch(() => null) : null;
        if (f) return f;
        throw new Error('The recording’s file is not on this computer any more.');
    }

    /** The re-packed MP4, made once (a recording that cannot be re-packed is kept as it was recorded). */
    async function finalize(info) {
        const mem = Rec.mem.get(info.id);
        if (mem) {
            if (!mem.final && !/mp4/.test(mem.video.type)) {
                try {
                    mem.final = await repack(info, mem.video, (p) => progress('repack', p, info));
                } catch (e) { /* as it is */ }
            }
            return;
        }
        if (info.final) {
            const f = await fileOf(info.final).catch(() => null);
            if (f && f.size) return;
            info.final = null;
        }
        try {
            await repack(info, await recordedFile(info), (p) => progress('repack', p, info));
        } catch (e) {
            console.warn('Meet: re-packing failed; the recording is kept as it was recorded', e);
            info.final = null;
        }
        await saveInfo(info);
    }

    /** The re-packed MP4 on this computer (browser storage or memory), or null when there is none. */
    async function finishedFile(info) {
        const mem = Rec.mem.get(info.id);
        if (mem) return mem.final || null;
        if (!info.final || info.offloaded) return null;
        const f = await fileOf(info.final).catch(() => null);
        return f && f.size ? f : null;
    }

    /** Seconds of a video file (0 when it cannot be read). */
    async function lengthOf(file) {
        try {
            const MB = await Studio.mediabunny();
            return await new MB.Input({ source: new MB.BlobSource(file), formats: MB.ALL_FORMATS }).computeDuration();
        } catch (e) {
            return 0;
        }
    }

    /**
     * Puts the finished recording into its folder and checks it: written in
     * pieces, then its size compared with what was written. The file made
     * while recording ("… (recording)") is removed only once the finished one
     * is whole and as long as it. Errors are kept on info.folder (false).
     */
    async function toFolder(info) {
        const F = info.folder;
        if (!F || F.saved) return !!F;
        progress('folder', 0, info);
        try {
            const dir = await dirOf(info);
            if (!dir) throw new Error('this browser no longer knows the folder; choose it again');
            if (!(await permitted(dir, false))) {
                const err = new Error('Meetly needs your permission to write in “' + dir.name + '” again');
                err.permission = true;
                throw err;
            }
            const final = await finishedFile(info);
            let name, bytes;
            if (!final && F.rawOk && F.raw) {
                // nothing better than the file written while recording: it takes the finished name
                let fh = await dir.getFileHandle(F.raw);
                name = F.raw;
                if (typeof fh.move === 'function') {
                    const to = await freeName(dir, F.base, info.ext);
                    try {
                        await fh.move(to);
                        name = to;
                        fh = await dir.getFileHandle(to);
                    } catch (e) { /* it keeps "(recording)" in its name */ }
                }
                bytes = (await fh.getFile()).size;
                F.raw = null;
            } else {
                const src = final || await videoFile(info, { noFolder: true });
                name = await freeName(dir, F.base, final ? 'mp4' : info.ext);
                const fh = await dir.getFileHandle(name, { create: true });
                let w = null;
                try {
                    w = await fh.createWritable();
                    const piece = 16 * 1024 * 1024;
                    for (let at = 0; at < src.size; at += piece) {
                        await w.write(src.slice(at, Math.min(src.size, at + piece)));
                        progress('folder', Math.min(0.98, (at + piece) / src.size), info);
                    }
                    await w.close();
                    w = null;
                    bytes = (await fh.getFile()).size;
                    if (bytes !== src.size) throw new Error('the copy came out ' + Studio.bytes(bytes) + ' of ' + Studio.bytes(src.size));
                } catch (e) {
                    if (w) await w.abort().catch(() => null);
                    await dir.removeEntry(name).catch(() => null);
                    throw e.name === 'QuotaExceededError' || e.name === 'NotAllowedError' ? folderError(e, dir) : e;
                }
                if (F.raw && !F.rawOk && F.raw !== name) {
                    // cut off (a closed tab): the file made while recording never got its bytes
                    try {
                        if (!(await (await dir.getFileHandle(F.raw)).getFile()).size) await dir.removeEntry(F.raw);
                    } catch (e) { /* not there */ }
                    F.raw = null;
                }
                if (F.raw && F.rawOk && F.raw !== name) {
                    // the re-packed copy must be as long as the recording before the one written while recording goes
                    const want = (info.durationMs || 0) / 1000;
                    const got = final ? await lengthOf(await fh.getFile()) : want;
                    if (!want || (got && Math.abs(got - want) <= Math.max(3, want * 0.05))) {
                        await dir.removeEntry(F.raw).catch(() => null);
                        F.raw = null;
                        F.rawOk = false;
                    } else {
                        console.warn('Meet: the re-packed copy is ' + got + ' s, the recording ' + want + ' s: both stay in the folder');
                    }
                }
            }
            Object.assign(F, { file: name, bytes, saved: true, error: null, permission: false });
            await saveInfo(info);
            progress('folder', 1, info);
            return true;
        } catch (e) {
            console.warn('Meet: the recording was not put in its folder', e);
            F.error = e.message;
            F.permission = !!e.permission;
            await saveInfo(info);
            return false;
        }
    }

    /**
     * After Stop (or for a recording left from earlier): its length when a
     * crash cut it off, the re-packed MP4, and the server told it is saved on
     * this computer (status local). Once per recording.
     */
    async function prepare(info) {
        info.uploaded = info.uploaded || {};
        info.uploads = info.uploads || {};
        if (info.state === 'local' || info.state === 'uploading') return;
        setBusy(info.id, 'saving');
        try {
            if (!info.durationMs && !Rec.mem.has(info.id)) {
                info.durationMs = Math.round((await lengthOf(await recordedFile(info).catch(() => null) || new Blob([]))) * 1000);
            }
            if (info.state !== 'stopped') {
                // never stopped here (the tab closed while recording): the server learns its length now
                info.noAudio = info.noAudio || !(await fileOf(info.audio).then((f) => f.size > 0).catch(() => false));
                tell(info, { status: 'saving', durationMs: info.durationMs || 0, speakers: JSON.stringify(info.speakers || { names: {}, track: [] }), layout: JSON.stringify(info.layout || []) });
            }
            progress('repack', 0, info);
            await finalize(info);
            if (info.folder) await toFolder(info);
            info.state = 'local';
            info.error = null;
            await saveInfo(info);
            const answer = await tell(info, { status: 'local', error: '' });
            if (answer && answer.data && answer.data.storage) info.storage = answer.data.storage;
        } finally {
            setBusy(info.id, null);
        }
    }

    /** Finishes a stopped recording on this computer, then asks the host whether to upload it. */
    Rec.finish = async function (info) {
        await prepare(info);
        if (!info.folder && !info.downloaded) {
            // no folder (this browser cannot write in one): a copy goes to Downloads straight away
            try {
                await Rec.download(info);
                info.downloaded = true;
                await saveInfo(info);
            } catch (e) {
                console.warn('Meet: the copy for Downloads did not start', e);
            }
        }
        progress('local', 1, info);
        return Rec.offer(info);
    };

    /** "320 MB of 1 GB used", and whether bytes fit in what is left (null when the plan has no cap to speak of). */
    function roomFor(info, bytes) {
        const st = info.storage;
        if (!st || !(st.cap > 0) || st.cap >= 1024 ** 5) return null;
        const left = Math.max(0, st.cap - st.used);
        return { text: Studio.bytes(st.used) + ' of ' + Studio.bytes(st.cap) + ' used', left, fits: !bytes || bytes <= left };
    }

    /**
     * Not now: the recording stays only on this computer. When its folder
     * holds the finished file (checked), the browser's copy of the video is
     * let go (the folder's is uploaded later); the small audio copy and the
     * notes stay for that.
     */
    async function keepLocal(info) {
        if (info.folder && info.folder.saved && !Rec.mem.has(info.id) && !info.offloaded) {
            for (const n of [info.video, info.final, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
            info.offloaded = true;
            info.final = null;
        }
        await saveInfo(info);
    }

    /**
     * The question after Stop, once it is saved on this computer (in the
     * host's folder): upload a copy to the Meetly library now, or not (it
     * counts against the plan's storage, shown here). When it could not be
     * put in a folder: Save to a folder / Download first (then the question
     * comes back). Waits while another of the room's questions is open (one
     * at a time).
     */
    Rec.offer = async function (info) {
        while (Meet.asking && Meet.asking()) await Studio.sleep(400);
        const memOnly = Rec.mem.has(info.id);
        const check = info.ai && info.ai.summary
            ? { label: 'Make an AI summary after it uploads', checked: !!info.summary, hint: 'An overview, key points, decisions and action items (the recording is transcribed first).' }
            : null;
        let downloaded = !!info.downloaded;
        for (;;) {
            const F = info.folder;
            const inFolder = !!(F && F.saved);
            let bytes = inFolder ? F.bytes : 0;
            if (!bytes) {
                try {
                    bytes = (await videoFile(info, { noFolder: true })).size;
                } catch (e) { /* unknown */ }
            }
            const len = [info.durationMs ? Meet.fmt(info.durationMs / 1000) : '', bytes ? Studio.bytes(bytes) : ''].filter(Boolean).join(', ');
            const what = '“' + (info.title || 'The recording') + '”' + (len ? ' (' + len + ')' : '');
            const room = roomFor(info, bytes);
            let body;
            if (inFolder) {
                body = what + ' is saved on this computer, in your folder “' + F.name + '” as “' + F.file + '”.';
            } else if (F) {
                body = what + ' is kept in this browser, but it could not be put in your folder “' + F.name + '”' + (F.error ? ' (' + F.error + ')' : '') + '.'
                    + '\n\nSave it to a folder' + (downloaded ? '' : ' or download it') + ' now, so you have your own copy.' + (downloaded ? ' A copy is in your downloads.' : '');
            } else {
                body = what + ' is saved on this computer' + (downloaded ? ': a copy is in your downloads.' : '.')
                    + (memOnly ? '\n\nThis browser could only keep it in this tab’s memory: upload or download it before you close the tab.' : '');
            }
            body += '\n\nUpload a copy to your Meetly library to watch, share, edit or transcribe it online. '
                + (inFolder ? '“Not now” keeps it only in your folder; you can still upload it later from Studio > Record.' : '“Not now” keeps it on this computer; you can upload it later from Studio > Record.')
                + (room ? '\n\nYour Meetly library: ' + room.text + '.' + (room.fits ? '' : ' This recording is bigger than the ' + Studio.bytes(room.left) + ' left: delete old recordings or add storage first, or keep it only on this computer.') : '')
                + (!check && info.ai && info.ai.why ? '\n\n' + info.ai.why : '');
            const choices = [];
            if (!inFolder) {
                if (F || Folder.supported()) choices.push({ value: 'folder', label: 'Save to a folder…', cls: 'btn-outline-light' });
                choices.push({ value: 'download', label: 'Download', cls: 'btn-outline-light' });
            }
            choices.push({ value: 'keep', label: 'Not now', cls: 'btn-outline-light' }, { value: 'upload', label: 'Upload a copy', cls: 'btn-primary' });
            const choice = await Meet.ask({ title: inFolder ? 'Saved. Upload a copy online?' : 'Upload a copy online?', body, check, cancel: false, choices });
            if (check) info.summary = !!check.checked;
            if (choice === 'folder') {
                try {
                    if (!(await Rec.saveToFolder(info, !!(F && !F.permission)))) continue;
                    Meet.toast('success', 'Saved in “' + info.folder.name + '” as “' + info.folder.file + '”.', 'Saved');
                } catch (e) {
                    Meet.toast('error', e.message, 'Not saved in a folder');
                }
                continue;
            }
            if (choice === 'download') {
                try {
                    await Rec.download(info);
                    downloaded = info.downloaded = true;
                    await saveInfo(info);
                } catch (e) {
                    Meet.toast('error', e.message, 'Not downloaded');
                }
                continue;
            }
            if (choice === 'upload') return Rec.upload(info);
            // Not now (or the dialog was closed)
            await keepLocal(info);
            progress('kept', 1, info);
            return null;
        }
    };

    /**
     * With a click: puts a recording that is not in a folder yet into one:
     * its own folder when the browser lets this page in again, else the one
     * the host picks now. Finishes it on this computer first when a crash cut
     * it off. Resolves true when it is in the folder (false: the picker was
     * closed); throws with the reason otherwise.
     */
    Rec.saveToFolder = async function (info, pickAnother) {
        // its own folder again, unless that one failed for another reason than a forgotten permission (full, say)
        if (pickAnother === undefined) pickAnother = !!(info.folder && info.folder.error && !info.folder.permission);
        let dir = pickAnother ? null : await dirOf(info);
        if (dir && !(await permitted(dir, true))) dir = null;
        if (!dir) {
            dir = await Folder.choose();
            if (!dir) return false;
            const before = await dirOf(info);
            const same = before && before.isSameEntry ? await before.isSameEntry(dir).catch(() => false) : false;
            info.folder = Object.assign({ base: baseName(info), raw: null, rawOk: false, file: null, bytes: 0 }, info.folder || {}, { name: dir.name, saved: false, error: null });
            if (!same) {
                info.folder.raw = null; // the file written while recording stays where it is
                info.folder.rawOk = false;
            }
            await keepDir(info, dir);
        }
        if (info.state !== 'local' && info.state !== 'uploading') {
            await prepare(info);
        } else {
            setBusy(info.id, 'saving');
            try {
                info.folder.saved = false;
                await toFolder(info);
            } finally {
                setBusy(info.id, null);
            }
        }
        if (!info.folder.saved) throw new Error(info.folder.error || 'It was not saved in the folder.');
        progress('local', 1, info);
        return true;
    };

    /**
     * Uploads a recording that is saved on this computer: the audio copy, then
     * the video (each continues where an earlier try stopped), then attach
     * (with the summary the host asked for). On failure it stays on this
     * computer, marked "local" with the reason on the server too.
     */
    Rec.upload = async function (info) {
        if (busy.has(info.id)) return null;
        setBusy(info.id, 'uploading');
        info.uploaded = info.uploaded || {};
        info.uploads = info.uploads || {};
        info.state = 'uploading';
        info.error = null;
        await saveInfo(info);
        tell(info, { status: 'uploading', error: '' });
        // a long upload keeps the row fresh (meet:prune marks rows stuck for hours as not uploaded)
        const beat = setInterval(() => tell(info, { status: 'uploading' }), 2 * 60 * 1000);
        const keep = () => saveInfo(info);
        try {
            Studio.routes = C.studio.routes;
            Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
            const mem = Rec.mem.get(info.id);
            const meta = { roomId: C.roomId || null, recordingId: info.id };
            // 1. the small audio copy (a transcript is made from it if the owner asks)
            if (!info.noAudio && !info.uploaded.audio) {
                const audio = mem ? mem.audio : await fileOf(info.audio).catch(() => null);
                if (audio && audio.size) {
                    try {
                        progress('audio', 0, info);
                        info.uploads.audio = info.uploads.audio || {};
                        const m = await Studio.upload(audio, { kind: 'audio', source: 'meet', name: info.title + ' (audio).webm', duration: info.durationMs / 1000, width: null, height: null, thumb: null, meta, resume: info.uploads.audio, onState: keep }, (p) => progress('audio', p, info));
                        await Studio.retry(() => Studio.api('POST', C.rec.attach, { id: info.id, kind: 'audio', mediaId: m.id }));
                        info.uploaded.audio = m.id;
                        await saveInfo(info);
                    } catch (e) {
                        // the connection or the server: the video would fail the same way
                        if (!e.status || e.status >= 500 || e.status === 401 || e.status === 419) throw e;
                        console.warn('Meet: the audio copy was not saved; the video still is', e);
                    }
                }
            }
            // 2. the video
            if (!info.uploaded.video) {
                const video = await videoFile(info);
                const ext = /mp4/.test(video.type) || info.final || (mem && mem.final) ? 'mp4' : info.ext;
                progress('video', 0, info);
                info.uploads.video = info.uploads.video || {};
                const m = await Studio.upload(video, {
                    kind: 'video', source: 'meet', name: info.title + '.' + ext, width: info.width, height: info.height,
                    duration: info.durationMs / 1000, thumb: info.thumb || null, meta, resume: info.uploads.video, onState: keep,
                }, (p) => progress('video', p, info));
                const done = await Studio.retry(() => Studio.api('POST', C.rec.attach, { id: info.id, kind: 'video', mediaId: m.id, summarize: info.summary ? 1 : 0 }));
                info.uploaded.video = m.id;
                info.url = done.data && done.data.url;
                info.summaryAnswer = (done.data && done.data.summary) || null;
            }
            // 3. uploaded: the private disk is cleaned
            info.state = 'uploaded';
            await saveInfo(info);
            for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
            Rec.mem.delete(info.id);
            progress('done', 1, info);
            Meet.emit('rec-saved', info);
            if (info.summaryAnswer && !info.summaryAnswer.queued && info.summaryAnswer.message) {
                Meet.toast('warning', info.summaryAnswer.message, 'No AI summary');
            }
            return info;
        } catch (e) {
            info.state = 'local';
            info.error = e.message;
            await saveInfo(info);
            tell(info, { status: 'local', error: String(e.message).slice(0, 500) });
            progress('error', 0, info);
            e.shown = true; // the room shows it (rec-progress)
            throw e;
        } finally {
            clearInterval(beat);
            setBusy(info.id, null);
        }
    };

    /** Recordings left on this computer, not uploaded (kept, failed, or cut off by a closed tab): [{info, bytes, inMemory}] */
    Rec.leftovers = async function () {
        if (!C.rec) return [];
        const out = [];
        const recordingNow = Rec.info && Rec.state !== 'idle' ? Rec.info.id : null;
        for (const m of Rec.mem.values()) {
            if (!busy.has(m.info.id)) out.push({ info: m.info, bytes: (m.final || m.video).size, inMemory: true, inFolder: !!(m.info.folder && m.info.folder.saved) });
        }
        if (!(await opfs())) return out;
        try {
            const dir = await dirHandle();
            for await (const [name, h] of dir.entries()) {
                if (h.kind !== 'file' || !/^rec-\d+\.json$/.test(name)) continue;
                try {
                    const info = JSON.parse(await (await h.getFile()).text());
                    if (info.id === recordingNow || busy.has(info.id) || Rec.mem.has(info.id)) continue;
                    if (info.state === 'uploaded') {
                        // uploaded, but the tab closed before it cleaned up
                        for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
                        continue;
                    }
                    const inFolder = !!(info.folder && info.folder.saved);
                    let bytes = inFolder ? info.folder.bytes || 0 : 0;
                    if (!inFolder) {
                        try {
                            bytes = (await videoFile(info, { noFolder: true })).size;
                        } catch (e) { /* only the notes are left */ }
                    }
                    if (!info.durationMs) {
                        info.durationMs = 0; // stopped by a crash: the length is found when the file is read
                    }
                    out.push({ info, bytes, inMemory: false, inFolder });
                } catch (e) { /* not ours */ }
            }
        } catch (e) { /* no folder yet */ }
        return out;
    };
    /** Deletes a recording that is not in a folder from this computer (the browser's copies). */
    Rec.discard = async function (info) {
        for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
        Rec.mem.delete(info.id);
        Folder.dirs.delete(info.id);
        kv('dir-' + info.id, null).catch(() => null);
        tell(info, { status: 'failed', error: 'Discarded on the host’s computer.' });
    };
    /** Takes a recording that is saved in the host's folder off this list (the folder's file stays, untouched). */
    Rec.forget = async function (info) {
        for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
        Rec.mem.delete(info.id);
        Folder.dirs.delete(info.id);
        kv('dir-' + info.id, null).catch(() => null);
        tell(info, { status: 'local', error: 'Kept only on the host’s computer (in their folder), not uploaded.' });
    };
    Rec.download = async function (info) {
        const f = await videoFile(info);
        const a = document.createElement('a');
        a.href = URL.createObjectURL(f);
        a.download = (info.title || 'recording').replace(/[\\/:*?"<>|]+/g, ' ') + '.' + (/mp4/.test(f.type) || info.final ? 'mp4' : info.ext || 'mp4');
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 5000);
    };
    /** Uploads a recording left on this computer (from this meeting or an earlier one): finished here first when a crash cut it off. */
    Rec.resume = async function (info) {
        await prepare(info);
        return Rec.upload(info);
    };

    Rec.label = function (phase) {
        return {
            repack: 'Saving on this computer', folder: 'Saving to your folder', local: 'Saved on this computer', kept: 'Kept on this computer',
            audio: 'Uploading the audio copy', video: 'Uploading the video', done: 'Uploaded', error: 'Not uploaded',
        }[phase] || phase;
    };
})();
