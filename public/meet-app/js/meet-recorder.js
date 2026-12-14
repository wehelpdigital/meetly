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
 * After Stop (the server row's status follows, MeetRecording::STATUSES):
 *   1. saving     the files are closed and the video is re-packed into a
 *                 regular MP4 on this computer (no re-encoding, Mediabunny);
 *   2. local      it is saved on this computer, and the host is asked
 *                 (Meet.ask): Upload to my Meetly library / Keep it on this
 *                 computer / Download, with "Make an AI summary after it
 *                 uploads" when the plan has it;
 *   3. uploading  only once the host says Upload: the audio copy, then the
 *                 video, into the owner's library (Studio.upload: chunks
 *                 retried, a failed upload continues where it stopped), then
 *                 attach; nothing is transcribed by itself;
 *   4. ready      uploaded; the private disk is cleaned.
 * A failed upload leaves it "local" with the reason (on the server too), and
 * the Studio's Record section (and the end screen) offer Upload again /
 * Download / Discard; recordings left from earlier meetings show there too.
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
    let opfsOk = null;
    async function opfs() {
        if (opfsOk !== null) return opfsOk;
        try {
            await disk('put', '.probe', enc({ ok: 1 }));
            await remove('.probe');
            opfsOk = true;
        } catch (e) {
            opfsOk = false;
        }
        return opfsOk;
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
                    await disk('append', this.name, await blob.arrayBuffer());
                } catch (e) {
                    this.failed = e;
                }
            });
            if (++this.pieces % 15 === 0) this.chain = this.chain.then(() => disk('flush', this.name).catch(() => null));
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
    // Start / pause / stop
    // ------------------------------------------------------------------

    function pickMime() {
        const list = ['video/mp4;codecs=avc1.640028,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a', 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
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
                ai: res.data.ai || null, summary: false,
            };
            const vSink = Rec.vSink = new Sink(info.video);
            const aSink = Rec.aSink = new Sink(info.audio);
            await vSink.open();
            await aSink.open();
            Rec.inMemory = info.inMemory = !!vSink.mem;
            await saveInfo();

            S.start(true); // keep drawing in a background tab
            const vTrack = S.canvas.captureStream(30).getVideoTracks()[0];
            const aTrack = Meet.audio.rec.stream.getAudioTracks()[0];
            const big = S.W * S.H >= 1920 * 1080;
            Rec.mr = new MediaRecorder(new MediaStream([vTrack, aTrack]), Object.assign({ videoBitsPerSecond: big ? 6000000 : 3500000, audioBitsPerSecond: 192000 }, mime ? { mimeType: mime } : {}));
            Rec.mr.ondataavailable = (e) => e.data && e.data.size && vSink.add(e.data);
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
                if (vSink.failed) {
                    Meet.toast('error', 'The recording could not be written to this computer: ' + vSink.failed.message);
                    Rec.stop();
                }
            }, 250);
            Meet.setMeta({ rec: true });
            Meet.emit('rec-state', Rec.state);
        } catch (e) {
            Rec.state = 'idle';
            Meet.stage.start(false);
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

    /** The video to upload or download: the re-packed MP4 when there is one, else the file as it was recorded. */
    async function videoFile(info) {
        const mem = Rec.mem.get(info.id);
        if (mem) return mem.final || mem.video;
        if (info.final) {
            const f = await fileOf(info.final).catch(() => null);
            if (f && f.size) return f;
        }
        return fileOf(info.video).catch(() => {
            throw new Error('The recording’s file is not on this computer any more (the browser may have cleared its storage).');
        });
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
            await repack(info, await fileOf(info.video), (p) => progress('repack', p, info));
        } catch (e) {
            console.warn('Meet: re-packing failed; the recording is kept as it was recorded', e);
            info.final = null;
        }
        await saveInfo(info);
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
                try {
                    const MB = await Studio.mediabunny();
                    const input = new MB.Input({ source: new MB.BlobSource(await fileOf(info.video)), formats: MB.ALL_FORMATS });
                    info.durationMs = Math.round((await input.computeDuration()) * 1000);
                } catch (e) {
                    info.durationMs = 0;
                }
            }
            if (info.state !== 'stopped') {
                // never stopped here (the tab closed while recording): the server learns its length now
                info.noAudio = info.noAudio || !(await fileOf(info.audio).then((f) => f.size > 0).catch(() => false));
                tell(info, { status: 'saving', durationMs: info.durationMs || 0, speakers: JSON.stringify(info.speakers || { names: {}, track: [] }), layout: JSON.stringify(info.layout || []) });
            }
            progress('repack', 0, info);
            await finalize(info);
            info.state = 'local';
            info.error = null;
            await saveInfo(info);
            await tell(info, { status: 'local', error: '' });
        } finally {
            setBusy(info.id, null);
        }
    }

    /** Finishes a stopped recording on this computer, then asks the host whether to upload it. */
    Rec.finish = async function (info) {
        await prepare(info);
        progress('local', 1, info);
        return Rec.offer(info);
    };

    /**
     * The question after Stop: upload it to the library now, keep it on this
     * computer (Studio > Record keeps offering Upload / Download / Discard), or
     * download a copy (then the question comes back). Waits while another of
     * the room's questions is open (one at a time).
     */
    Rec.offer = async function (info) {
        while (Meet.asking && Meet.asking()) await Studio.sleep(400);
        const memOnly = Rec.mem.has(info.id);
        let bytes = 0;
        try {
            bytes = (await videoFile(info)).size;
        } catch (e) { /* unknown */ }
        const what = '“' + (info.title || 'The recording') + '” (' + [info.durationMs ? Meet.fmt(info.durationMs / 1000) : '', bytes ? Studio.bytes(bytes) : ''].filter(Boolean).join(', ') + ')';
        const check = info.ai && info.ai.summary
            ? { label: 'Make an AI summary after it uploads', checked: !!info.summary, hint: 'An overview, key points, decisions and action items (the recording is transcribed first).' }
            : null;
        let downloaded = false;
        for (;;) {
            const choice = await Meet.ask({
                title: 'Upload the recording?',
                body: what + ' is saved on this computer.'
                    + (downloaded ? ' A copy is in your downloads too.' : '')
                    + (memOnly
                        ? '\n\nThis browser could only keep it in this tab’s memory: upload or download it before you close the tab.'
                        : '\n\nUpload it to your Meetly library now, or keep it here and upload it later from Studio > Record on this computer.')
                    + (!check && info.ai && info.ai.why ? '\n\n' + info.ai.why : ''),
                check,
                cancel: false,
                choices: [
                    { value: 'keep', label: 'Keep it on this computer', cls: 'btn-outline-light' },
                    { value: 'download', label: 'Download', cls: 'btn-outline-light' },
                    { value: 'upload', label: 'Upload to my Meetly library', cls: 'btn-primary' },
                ],
            });
            if (check) info.summary = !!check.checked;
            if (choice === 'download') {
                try {
                    await Rec.download(info);
                    downloaded = true;
                } catch (e) {
                    Meet.toast('error', e.message, 'Not downloaded');
                }
                continue;
            }
            if (choice === 'upload') return Rec.upload(info);
            await saveInfo(info);
            progress('kept', 1, info);
            return null;
        }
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
            if (!busy.has(m.info.id)) out.push({ info: m.info, bytes: (m.final || m.video).size, inMemory: true });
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
                    let bytes = 0;
                    try {
                        bytes = (await videoFile(info)).size;
                    } catch (e) { /* only the notes are left */ }
                    if (!info.durationMs) {
                        info.durationMs = 0; // stopped by a crash: the length is found when the file is read
                    }
                    out.push({ info, bytes, inMemory: false });
                } catch (e) { /* not ours */ }
            }
        } catch (e) { /* no folder yet */ }
        return out;
    };
    Rec.discard = async function (info) {
        for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
        Rec.mem.delete(info.id);
        tell(info, { status: 'failed', error: 'Discarded on the host’s computer.' });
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
            repack: 'Saving on this computer', local: 'Saved on this computer', kept: 'Kept on this computer',
            audio: 'Uploading the audio copy', video: 'Uploading the video', done: 'Uploaded', error: 'Not uploaded',
        }[phase] || phase;
    };
})();
