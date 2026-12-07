/*
 * Meetly meeting room (ported from DS AXIS Meet): recording, in the host's browser (the room's owner, signed in).
 *
 * The stage canvas (exactly what everyone sees: layout, effects, lower
 * thirds) plus the whole mix (every voice, shared-tab sound, music, sound
 * effects, media) is recorded with MediaRecorder. Pieces are written to the
 * browser's private disk (OPFS) as they come, through a worker's sync access
 * handle, so a crash or a closed tab loses at most a couple of seconds and
 * the file can still be saved later from this page. A small audio-only copy
 * (Opus, ~24 kb/s) is kept too: it is what gets transcribed.
 *
 * After Stop: the video is re-packed into a regular MP4 (no re-encoding,
 * Mediabunny), the audio and then the video go into the owner's library
 * (chunked upload through media.upload.*, with meta {roomId, recordingId}),
 * and the recording appears under Recordings, where it is transcribed and
 * AI finds highlights. A Free plan's video carries "Made with Meetly"
 * (meet-stage.js draws it while this browser records).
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
                video: 'rec-' + id + '.' + ext, audio: 'rec-' + id + '-audio.webm', meta: 'rec-' + id + '.json', thumb: null, uploaded: {},
            };
            const vSink = Rec.vSink = new Sink(info.video);
            const aSink = Rec.aSink = new Sink(info.audio);
            await vSink.open();
            await aSink.open();
            Rec.inMemory = !!vSink.mem;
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
            window.addEventListener('beforeunload', warnUnload);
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
        Studio.api('POST', C.rec.update, { id: info.id, status: 'saving', durationMs, speakers: JSON.stringify(info.speakers), layout: JSON.stringify(info.layout) }).catch(() => null);
        const mem = Rec.inMemory ? { video: await Rec.vSink.file(info.mime || 'video/webm'), audio: info.noAudio ? null : await Rec.aSink.file('audio/webm') } : null;
        Rec.startedPerf = 0;
        Rec.state = 'idle';
        Meet.emit('rec-state', Rec.state);
        if (writeError) {
            Meet.toast('error', 'Part of the recording could not be written: ' + writeError.message);
        }
        // save it now, in the background of the meeting
        Rec.save(info, mem).catch((e) => Meet.toast('error', e.message, 'The recording was not saved yet'));
    };

    function warnUnload(e) {
        if (Rec.state === 'recording' || Rec.state === 'paused' || Rec.saving) {
            e.preventDefault();
            e.returnValue = 'A recording is still being made or saved.';
            return e.returnValue;
        }
        return undefined;
    }
    async function saveInfo(info) {
        info = info || Rec.info;
        if (!info || Rec.inMemory) return;
        try {
            await disk('put', info.meta, enc(info));
        } catch (e) { /* the file itself is what matters */ }
    }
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
    // Saving: re-pack as MP4, then audio and video into the Studio library
    // ------------------------------------------------------------------

    /** Re-packs the recording as a plain MP4 (copies the packets; nothing is re-encoded). */
    async function repack(info, file, onProgress) {
        const MB = await Studio.mediabunny();
        const outName = 'rec-' + info.id + '-final.mp4';
        const input = new MB.Input({ source: new MB.BlobSource(file), formats: MB.ALL_FORMATS });
        let sink = null, mem = null;
        let target;
        if (!Rec.inMemory && await opfs()) {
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
        const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: sink ? false : 'in-memory' }), target });
        const conv = await MB.Conversion.init({ input, output });
        if (!conv.isValid) throw new Error('This recording cannot be re-packed here.');
        conv.onProgress = (p) => onProgress && onProgress(p);
        await conv.execute();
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

    Rec.save = async function (info, mem) {
        Rec.saving = true;
        Meet.emit('rec-saving', true);
        try {
            Studio.routes = C.studio.routes;
            Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
            await Studio.api('POST', C.rec.update, { id: info.id, status: 'uploading' }).catch(() => null);
            // 1. the audio copy first: transcription can start while the video uploads
            if (!info.noAudio && !info.uploaded.audio) {
                const audio = mem ? mem.audio : await fileOf(info.audio).catch(() => null);
                if (audio && audio.size) {
                    progress('audio', 0, info);
                    const m = await Studio.upload(audio, { kind: 'audio', source: 'meet', name: info.title + ' (audio).webm', duration: info.durationMs / 1000, width: null, height: null, thumb: null, meta: { roomId: C.roomId || null, recordingId: info.id } }, (p) => progress('audio', p, info));
                    await Studio.api('POST', C.rec.attach, { id: info.id, kind: 'audio', mediaId: m.id });
                    info.uploaded.audio = m.id;
                    await saveInfo(info);
                }
            }
            // 2. the video, re-packed as a plain MP4 when possible
            if (!info.uploaded.video) {
                let video = mem ? mem.video : null;
                if (!video && info.final) video = await fileOf(info.final).catch(() => null);
                if (!video) {
                    const raw = mem ? mem.video : await fileOf(info.video);
                    progress('repack', 0, info);
                    try {
                        video = await repack(info, raw, (p) => progress('repack', p, info));
                        await saveInfo(info);
                    } catch (e) {
                        console.warn('Meet: re-packing failed; uploading the recording as it is', e);
                        video = raw;
                    }
                } else if (mem && !/mp4/.test(video.type)) {
                    try {
                        video = await repack(info, video, (p) => progress('repack', p, info));
                    } catch (e) { /* as it is */ }
                }
                const ext = /mp4/.test(video.type) || info.final ? 'mp4' : info.ext;
                progress('video', 0, info);
                const m = await Studio.upload(video, {
                    kind: 'video', source: 'meet', name: info.title + '.' + ext, width: info.width, height: info.height,
                    duration: info.durationMs / 1000, thumb: info.thumb || null, meta: { roomId: C.roomId || null, recordingId: info.id },
                }, (p) => progress('video', p, info));
                const done = await Studio.api('POST', C.rec.attach, { id: info.id, kind: 'video', mediaId: m.id });
                info.uploaded.video = m.id;
                info.url = done.data && done.data.url;
            }
            // 3. clean the private disk
            for (const n of [info.video, info.audio, info.final, info.meta]) if (n) await remove(n);
            progress('done', 1, info);
            Meet.emit('rec-saved', info);
        } catch (e) {
            info.error = e.message;
            await saveInfo(info);
            Studio.api('POST', C.rec.update, { id: info.id, status: 'uploading', error: String(e.message).slice(0, 500) }).catch(() => null);
            progress('error', 0, info);
            throw e;
        } finally {
            Rec.saving = false;
            Meet.emit('rec-saving', false);
        }
    };

    /** Recordings left on this computer (a closed tab, a lost connection): [{info, bytes}] */
    Rec.leftovers = async function () {
        if (!C.rec || !(await opfs())) return [];
        const out = [];
        try {
            const dir = await dirHandle();
            for await (const [name, h] of dir.entries()) {
                if (h.kind !== 'file' || !/^rec-\d+\.json$/.test(name)) continue;
                try {
                    const info = JSON.parse(await (await h.getFile()).text());
                    if (Rec.info && Rec.info.id === info.id) continue;
                    let bytes = 0;
                    try {
                        bytes = (await fileOf(info.video)).size;
                    } catch (e) { /* only the notes are left */ }
                    if (!info.durationMs) {
                        info.durationMs = 0; // stopped by a crash: the length is found when the file is read
                    }
                    out.push({ info, bytes });
                } catch (e) { /* not ours */ }
            }
        } catch (e) { /* no folder yet */ }
        return out;
    };
    Rec.discard = async function (info) {
        for (const n of [info.video, info.audio, info.final, info.meta, 'rec-' + info.id + '-final.mp4']) if (n) await remove(n);
        Studio.api('POST', C.rec.update, { id: info.id, status: 'failed', error: 'Discarded on the host’s computer.' }).catch(() => null);
    };
    Rec.download = async function (info) {
        const f = await fileOf(info.final || info.video);
        const a = document.createElement('a');
        a.href = URL.createObjectURL(f);
        a.download = (info.title || 'recording').replace(/[\\/:*?"<>|]+/g, ' ') + '.' + (info.final ? 'mp4' : info.ext || 'mp4');
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 5000);
    };
    /** Finishes a leftover: its length (when a crash cut it off) from the file itself, then the usual save. */
    Rec.resume = async function (info) {
        if (!info.durationMs) {
            try {
                const MB = await Studio.mediabunny();
                const input = new MB.Input({ source: new MB.BlobSource(await fileOf(info.video)), formats: MB.ALL_FORMATS });
                info.durationMs = Math.round((await input.computeDuration()) * 1000);
            } catch (e) {
                info.durationMs = 0;
            }
            Studio.api('POST', C.rec.update, { id: info.id, status: 'saving', durationMs: info.durationMs, speakers: JSON.stringify(info.speakers || { names: {}, track: [] }), layout: JSON.stringify(info.layout || []) }).catch(() => null);
        }
        info.noAudio = info.noAudio || !(await fileOf(info.audio).then((f) => f.size > 0).catch(() => false));
        info.uploaded = info.uploaded || {};
        return Rec.save(info, null);
    };

    Rec.label = function (phase) {
        return { audio: 'Saving the audio', repack: 'Preparing the MP4', video: 'Saving the video', done: 'Saved', error: 'Not saved yet' }[phase] || phase;
    };
})();
