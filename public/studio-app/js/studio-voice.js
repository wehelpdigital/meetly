/*
 * Meetly video editor: a voice recorded over the video (Studio.Voice, also E.voice).
 *
 * "Record voice" (the timeline's bar or the R key) gets a new voice layer
 * ready at the bottom of the timeline; a sound row's microphone, or the
 * choice in Sound › Record voice, gets that row ready instead. Esc or the
 * new layer's x gives it up. The recording starts
 * at the playhead after 3, 2, 1 (when the video plays along, it plays up to
 * that point while counting); it grows on that row while it is made, with the
 * levels of the voice, and lands there as a clip when it stops (Stop, R, Space
 * or Esc). Then it is a sound like any other: dragged to where it should
 * start, its ends pulled to cut it shorter.
 *
 * The recording never leaves the computer: it is kept in this browser with the
 * edit, like the other files of the edit (Studio.Media).
 *
 *   V.state     'idle' | 'armed' (a row is ready) | 'counting' | 'recording' | 'saving'
 *   V.target    the row it goes on: a sound row's id, or null for a new voice layer
 *   V.opts      { mic, play, hear, mute }, kept in this browser
 *   V.arm(id), V.disarm(), V.start(), V.stop(), V.toggle()
 *   V.live()    while counting, recording or saving: { start, seconds, levels, count }
 *   V.on('change' | 'tick', fn)   the bar, the panel, the timeline and the picture follow it
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M } = Studio;
    const { st, ui } = E;
    const KEY = 'meetly.editor.voice';
    const COUNT = 2.1; // s of 3, 2, 1
    const PER_SECOND = 40; // levels kept for each second of the recording

    function saved() {
        try {
            return JSON.parse(localStorage.getItem(KEY)) || {};
        } catch (e) {
            return {};
        }
    }

    const V = Studio.Voice = E.voice = {
        state: 'idle', target: null, level: 0, PER_SECOND,
        opts: Object.assign({ mic: '', play: true, hear: false, mute: false }, saved()),
    };
    const busy = () => V.state === 'counting' || V.state === 'recording' || V.state === 'saving';

    const listeners = { change: [], tick: [] };
    V.on = (what, fn) => listeners[what].push(fn);
    const emit = (what) => listeners[what].forEach((fn) => {
        try {
            fn();
        } catch (e) {
            console.warn('Studio: voice', e);
        }
    });

    V.setOpt = function (k, v) {
        V.opts[k] = v;
        try {
            localStorage.setItem(KEY, JSON.stringify(V.opts));
        } catch (e) { /* this visit only */ }
    };

    /** The sound row it goes on, or null (a new voice layer). */
    V.track = () => (V.target && st.p ? st.p.tracks.find((t) => t.id === V.target && t.type === 'audio') || null : null);
    V.rowName = () => (V.track() ? V.track().name : 'a new voice layer');

    let rec = null; // the recording being made: { want, start, t0, count, levels, stream, mr, chunks, src, an, buf, target, project, mute }
    let last = null; // the one being saved
    V.live = () => rec || last;

    /** A row ready for the recording: a sound row (id), or a new voice layer (null). */
    V.arm = function (id) {
        if (busy() || !st.p) return;
        const track = id ? st.p.tracks.find((t) => t.id === id && t.type === 'audio') : null;
        if (track && track.locked) {
            ui.toast('info', '“' + track.name + '” is locked. Unlock it first (the lock at its left).');
            return;
        }
        V.target = track ? track.id : null;
        V.state = 'armed';
        emit('change');
    };
    V.disarm = function () {
        if (V.state !== 'armed') return;
        V.state = 'idle';
        emit('change');
    };

    V.toggle = () => (V.state === 'counting' || V.state === 'recording' ? V.stop() : V.start());

    function micError(e) {
        if (e && e.name === 'NotAllowedError') return 'The browser was not allowed to use the microphone. Allow it at the left of the address bar, then try again.';
        if (e && e.name === 'NotFoundError') return 'No microphone was found. Plug one in and try again.';
        if (e && e.name === 'NotReadableError') return 'The microphone is busy in another app (a call, perhaps). Close it there and try again.';
        return 'The microphone could not be used: ' + ((e && e.message) || 'unknown reason') + '.';
    }

    async function microphone() {
        const want = (id) => ({ audio: Object.assign({ echoCancellation: true, noiseSuppression: true }, id ? { deviceId: { exact: id } } : {}) });
        try {
            return await navigator.mediaDevices.getUserMedia(want(V.opts.mic));
        } catch (e) {
            if (!V.opts.mic || !/Overconstrained|NotFound/.test(e.name || '')) throw e;
            V.setOpt('mic', ''); // the one picked is gone: the usual one
            return navigator.mediaDevices.getUserMedia(want(''));
        }
    }

    function release(r) {
        if (r.raf) cancelAnimationFrame(r.raf);
        if (r.stream) r.stream.getTracks().forEach((t) => t.stop());
        if (r.src) r.src.disconnect();
        V.level = 0;
        if (E.hush) {
            E.hush = false;
            E.sync();
        }
    }

    /** 3, 2, 1, then it records from the playhead. */
    V.start = async function () {
        if (busy() || !st.p) return;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.MediaRecorder) {
            ui.toast('error', 'This browser can’t record a voice. Use Chrome, Edge or Firefox.');
            return;
        }
        if (V.state !== 'armed') V.arm(V.target);
        if (V.state !== 'armed') return;
        E.pause();
        const r = rec = { want: st.time, count: 3, levels: [], chunks: [], target: V.target, project: st.id, mute: V.opts.mute };
        V.state = 'counting';
        emit('change');
        try {
            r.stream = await microphone();
            if (rec !== r) return release(r); // stopped while the browser asked
            const mime = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/webm'].find((m) => MediaRecorder.isTypeSupported(m));
            r.mr = new MediaRecorder(r.stream, mime ? { mimeType: mime, audioBitsPerSecond: 160000 } : undefined);
            r.mr.ondataavailable = (e) => e.data && e.data.size && r.chunks.push(e.data);
            const ctx = E.audioCtx();
            await ctx.resume();
            r.an = ctx.createAnalyser();
            r.an.fftSize = 1024;
            r.buf = new Uint8Array(r.an.fftSize);
            r.src = ctx.createMediaStreamSource(r.stream);
            r.src.connect(r.an);
        } catch (e) {
            release(r);
            if (rec === r) {
                rec = null;
                V.state = 'armed';
                emit('change');
                ui.toast('error', micError(e));
            }
            return;
        }
        // counting: the video plays up to the playhead, so the voice comes in on time
        const end = E.length(), plays = V.opts.play && end > 0 && r.want < end - 0.1;
        const from = plays ? Math.max(0, r.want - COUNT) : r.want;
        if (plays) {
            E.hush = !V.opts.hear;
            E.seek(from);
        }
        const began = performance.now();
        const counting = () => {
            if (rec !== r) return;
            const left = COUNT - (performance.now() - began) / 1000;
            r.count = Math.max(1, Math.ceil(left / (COUNT / 3)));
            listen(r);
            if (plays && !st.playing && left <= r.want - from) E.play();
            if (left <= 0) return begin(r, plays);
            emit('tick');
            r.raf = requestAnimationFrame(counting);
        };
        counting();
    };

    function listen(r) {
        if (!r.an) return 0;
        r.an.getByteTimeDomainData(r.buf);
        let top = 0;
        for (let i = 0; i < r.buf.length; i++) top = Math.max(top, Math.abs(r.buf[i] - 128));
        V.level = Math.min(1, top / 128);
        return V.level;
    }

    function begin(r, plays) {
        r.mr.start(500);
        r.t0 = performance.now();
        r.start = plays && st.playing ? st.time : r.want;
        r.count = 0;
        r.seconds = 0;
        V.state = 'recording';
        emit('change');
        const tick = () => {
            if (rec !== r) return;
            r.seconds = (performance.now() - r.t0) / 1000;
            const level = listen(r);
            const n = Math.floor(r.seconds * PER_SECOND);
            for (let i = r.levels.length; i <= n; i++) r.levels.push(level);
            r.levels[n] = Math.max(r.levels[n], level);
            emit('tick');
            r.raf = requestAnimationFrame(tick);
        };
        tick();
    }

    /** Stops: while counting nothing is kept; while recording the voice goes on its row. */
    V.stop = function () {
        const r = rec;
        if (!r) return V.disarm();
        const kept = V.state === 'recording' && r.mr && r.mr.state !== 'inactive';
        // the state first: pausing the video draws the panels again
        if (kept) {
            r.seconds = (performance.now() - r.t0) / 1000;
            last = r;
            V.state = 'saving';
        } else {
            V.state = 'armed';
        }
        rec = null;
        release(r);
        E.pause();
        if (!kept) {
            E.seek(r.want);
            emit('change');
            return;
        }
        emit('change');
        r.mr.onstop = () => keep(r);
        r.mr.stop();
    };

    async function keep(r) {
        try {
            if (r.seconds < 0.4 || !r.chunks.length) throw new Error('It was too short. Talk a little longer before you stop.');
            const at = new Date(), two = (n) => String(n).padStart(2, '0');
            const file = await Studio.Export.voice(new Blob(r.chunks, { type: r.mr.mimeType || 'audio/webm' }), 'Voice ' + two(at.getHours()) + '.' + two(at.getMinutes()) + '.' + two(at.getSeconds()));
            const m = await M.add(file, null);
            if (st.id !== r.project) {
                ui.media();
                ui.toast('info', 'Another edit was opened while you talked: your voice is in Media, ready to add.');
            } else {
                place(m, r);
            }
        } catch (e) {
            ui.toast('error', 'Your voice was not kept: ' + e.message);
        }
        last = null;
        V.state = 'idle';
        emit('change');
    }

    function place(m, r) {
        let where = 'new', row = null;
        E.change(() => {
            const item = { id: Studio.uid(), type: 'audio', mediaId: m.id, role: 'voice', start: Math.max(0, r.start), in: 0, out: m.duration, speed: 1, volume: 1 };
            const track = r.target ? st.p.tracks.find((t) => t.id === r.target && t.type === 'audio' && !t.locked) : null;
            if (track) {
                row = E.settle(item, track);
                where = row === track ? 'row' : 'under';
            } else {
                row = E.newTrack('audio');
                const n = st.p.tracks.filter((t) => t.type === 'audio' && /^Voice( \d+)?$/.test(t.name)).length;
                row.name = 'Voice' + (n ? ' ' + (n + 1) : '');
                row.items.push(item);
                st.p.tracks.push(row);
            }
            if (r.mute) E.muteBetween(item.start, R.end(item));
            st.sel = item.id;
            st.also.clear();
        });
        V.target = row ? row.id : null;
        ui.media();
        const how = ' Drag it to move it, and pull its ends to cut it shorter.';
        if (where === 'under') ui.toast('success', 'Something was already on that row there, so your voice went on “' + row.name + '” under it.' + how);
        else ui.toast('success', 'Your voice is on “' + row.name + '”.' + how);
    }

    // never a microphone left on
    window.addEventListener('pagehide', () => rec && release(rec));
})();
