/*
 * LemonJuice sound editor: the project and everything done to it (window.SoundEditor). The page is
 * sound-editor-ui.js; the sound maths (effects, makers, files in and out) is sound-dsp.js.
 *
 * A project: { id, name, created, updated, master, tracks: [track] }
 *   track:   { id, name, vol, pan (-1..1), mute, solo, clips: [clip] }   (clips kept in time order)
 *   clip:    { id, buf, name, start, off, len, gain, fin, fout }          (seconds; buf is a sound's id)
 * The sounds themselves (S.bufs: id → { pcm, ab (AudioBuffer), peaks }) never change once made: an effect
 * makes a new one and the clip points to it, so undo only has to bring back the project's JSON.
 *
 * Everything stays in this browser (IndexedDB "lemonjuice-sounds": projects and sounds), saved a moment
 * after each change. Nothing goes to LemonJuice until the person presses Save to My sounds.
 *
 * Playback: one AudioContext at 48 kHz; each clip is a buffer source with its own gain (volume, fades, and a
 * crossfade wherever two clips on a track overlap) into its track (volume, mute/solo, pan, a meter) into the
 * master (volume, the L/R meter). Mixing down for a file builds the same graph in an OfflineAudioContext.
 *
 * Recording: its own AudioContext at the microphone's own rate (Firefox can't connect a microphone to a
 * context at another rate), an AudioWorklet that hands over the samples, then resampled to 48 kHz.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = window.SoundDSP;
    const S = window.SoundEditor = {};
    const RATE = S.RATE = 48000;
    const EPS = 1e-6;
    const MIN_LEN = 0.005;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const uid = (p) => (Studio.uid ? Studio.uid(p) : p + Math.random().toString(36).slice(2, 10));
    const end = (c) => c.start + c.len;
    S.end = end;

    S.st = {
        p: null, // the project
        head: 0, // the playhead (s)
        sel: null, // { a, b, tracks: [ids] }: a part picked on the timeline
        pick: null, // a clip's id
        focus: null, // the track that new sound goes onto
        zoom: 80, // pixels a second
        scroll: 0, // the second at the timeline's left edge
        snap: true,
        loop: false,
        playing: null,
        rec: null,
        recSaving: false, // a stopped take is being put on its track
        clip: null, // what was copied
        noise: null, // the learned noise (for noise reduction)
        saved: true,
    };
    const st = S.st;
    S.bufs = new Map();

    // ------------------------------------------------------------------
    // Telling the page
    // ------------------------------------------------------------------

    const listeners = [];
    S.on = (fn) => listeners.push(fn);
    /** kind: 'edit' (the project changed: saved soon), 'view', 'sel', 'play', 'rec', 'saved', 'open' */
    S.emit = (kind, data) => {
        if (kind === 'edit') {
            st.saved = false;
            st.p.updated = Date.now();
            scheduleSave();
            if (st.playing && !st.playing.preview && !(data && data.live)) S.restart(); // a volume or pan change plays on as it is
        }
        listeners.forEach((fn) => {
            try {
                fn(kind, data);
            } catch (e) {
                console.error(e);
            }
        });
    };

    // ------------------------------------------------------------------
    // Sounds (buffers)
    // ------------------------------------------------------------------

    const unsaved = new Set();

    /**
     * A sound's arrays, read from its AudioBuffer each time (no second copy). Firefox takes an
     * AudioBuffer's arrays away once it plays (the arrays you held go empty), so they are never kept.
     */
    const bufPcm = (ab) => ({
        rate: RATE,
        get ch() {
            const list = [];
            for (let i = 0; i < ab.numberOfChannels; i++) list.push(ab.getChannelData(i));
            return list;
        },
    });

    /** Keeps a sound (a pcm) and gives its id. */
    S.addBuf = function (pcm, id) {
        if (pcm.rate !== RATE) throw new Error('A sound must be at 48 kHz first.');
        if (pcm.ch.length > 2) pcm = { rate: pcm.rate, ch: pcm.ch.slice(0, 2) };
        const ab = D.toBuffer(pcm);
        const own = bufPcm(ab);
        id = id || uid('b');
        S.bufs.set(id, { id, pcm: own, ab, peaks: D.peaks(own), project: st.p ? st.p.id : null });
        unsaved.add(id);
        return id;
    };
    S.buf = (id) => S.bufs.get(id) || null;
    const bufSeconds = (id) => { const b = S.buf(id); return b ? D.seconds(b.pcm) : 0; };
    S.bufSeconds = bufSeconds;

    /** A clip's own sound, as it is in its buffer (no volume or fades). */
    S.clipPcm = function (c) {
        const b = S.buf(c.buf);
        return D.slice(b.pcm, c.off * RATE, (c.off + c.len) * RATE);
    };

    // ------------------------------------------------------------------
    // The project
    // ------------------------------------------------------------------

    const newTrack = (name) => ({ id: uid('t'), name, vol: 1, pan: 0, mute: false, solo: false, clips: [] });
    S.newProject = function (name) {
        return { id: uid('p'), name: name || 'My sound', created: Date.now(), updated: Date.now(), master: 1, tracks: [newTrack('Track 1')] };
    };

    S.tracks = () => (st.p ? st.p.tracks : []);
    S.track = (id) => S.tracks().find((t) => t.id === id) || null;
    S.clip = (id) => {
        for (const t of S.tracks()) {
            const c = t.clips.find((x) => x.id === id);
            if (c) return c;
        }
        return null;
    };
    S.trackOfClip = (id) => S.tracks().find((t) => t.clips.some((c) => c.id === id)) || null;
    S.length = () => S.tracks().reduce((m, t) => t.clips.reduce((n, c) => Math.max(n, end(c)), m), 0);
    S.isEmpty = () => S.tracks().every((t) => !t.clips.length);
    S.focusTrack = () => S.track(st.focus) || S.tracks()[0] || null;
    S.anySolo = () => S.tracks().some((t) => t.solo);
    S.audible = (t) => !t.mute && (!S.anySolo() || t.solo);
    const sortClips = (t) => t.clips.sort((a, b) => a.start - b.start);
    const tidy = S.tidy = (t) => {
        t.clips = t.clips.filter((c) => c.len >= MIN_LEN / 2);
        t.clips.forEach((c) => {
            c.fin = clamp(c.fin || 0, 0, c.len);
            c.fout = clamp(c.fout || 0, 0, c.len);
        });
        sortClips(t);
    };

    S.tidyAll = () => S.tracks().forEach(tidy);

    /** The tracks a change is for: the picked part's, or the focused track, or (none) every track. */
    S.selTracks = function () {
        if (st.sel) return st.sel.tracks.map(S.track).filter(Boolean);
        const t = S.track(st.focus);
        return t ? [t] : S.tracks();
    };
    S.hasRange = () => !!(st.sel && st.sel.b - st.sel.a > 0.0005);

    // ------------------------------------------------------------------
    // Undo
    // ------------------------------------------------------------------

    const hist = { undo: [], redo: [] };
    /** The project as undo keeps it (without the time it last changed). */
    S.snapshot = () => JSON.stringify(st.p, (k, v) => (k === 'updated' ? undefined : v));
    /** live: only a volume, pan, mute or solo changed (playback goes on without starting again). */
    S.pushUndo = function (before, label, live) {
        if (before === S.snapshot()) return;
        hist.undo.push({ json: before, label });
        if (hist.undo.length > 100) hist.undo.shift();
        hist.redo = [];
        S.emit('edit', live ? { live: true } : undefined);
    };
    /** A change in one go: fn changes the project; undo brings back how it was. */
    S.edit = function (label, fn, live) {
        const before = S.snapshot();
        const r = fn();
        S.tracks().forEach(tidy);
        if (r === false) {
            st.p = JSON.parse(before);
            return false;
        }
        S.pushUndo(before, label, live);
        return r === undefined ? true : r;
    };
    /** Brings back a kept project. Mute and solo stay as they are now: they are not undone. */
    function restore(json) {
        const now = new Map(S.tracks().map((t) => [t.id, t]));
        st.p = JSON.parse(json);
        st.p.updated = Date.now();
        st.p.tracks.forEach((t) => {
            const o = now.get(t.id);
            if (o) {
                t.mute = o.mute;
                t.solo = o.solo;
            }
        });
        if (st.pick && !S.clip(st.pick)) st.pick = null;
        if (st.focus && !S.track(st.focus)) st.focus = null;
        if (st.sel) {
            st.sel.tracks = st.sel.tracks.filter((id) => S.track(id));
            if (!st.sel.tracks.length) st.sel = null;
        }
    }
    S.canUndo = () => hist.undo.length > 0;
    S.canRedo = () => hist.redo.length > 0;
    S.undo = function () {
        const h = hist.undo.pop();
        if (!h) return null;
        hist.redo.push({ json: S.snapshot(), label: h.label });
        restore(h.json);
        S.emit('edit');
        return h.label;
    };
    S.redo = function () {
        const h = hist.redo.pop();
        if (!h) return null;
        hist.undo.push({ json: S.snapshot(), label: h.label });
        restore(h.json);
        S.emit('edit');
        return h.label;
    };

    // ------------------------------------------------------------------
    // Kept in this browser (IndexedDB)
    // ------------------------------------------------------------------

    let dbp = null;
    function db() {
        if (!dbp) {
            dbp = new Promise((resolve, reject) => {
                const r = indexedDB.open('lemonjuice-sounds', 1);
                r.onupgradeneeded = () => {
                    const d = r.result;
                    d.createObjectStore('projects', { keyPath: 'id' });
                    d.createObjectStore('buffers', { keyPath: 'id' }).createIndex('project', 'project');
                };
                r.onsuccess = () => resolve(r.result);
                r.onerror = () => reject(r.error);
            });
        }
        return dbp;
    }
    const req = (r) => new Promise((resolve, reject) => {
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    });
    const tx = async (stores, mode) => (await db()).transaction(stores, mode);
    const done = (t) => new Promise((resolve, reject) => {
        t.oncomplete = resolve;
        t.onerror = () => reject(t.error);
        t.onabort = () => reject(t.error || new Error('Not saved'));
    });

    S.Store = {
        async list() {
            const t = await tx(['projects'], 'readonly');
            const all = await req(t.objectStore('projects').getAll());
            return all.map((r) => ({ id: r.id, name: r.name, updated: r.updated, seconds: r.seconds || 0, tracks: r.tracks || 0 })).sort((a, b) => b.updated - a.updated);
        },
        async remove(id) {
            const t = await tx(['projects', 'buffers'], 'readwrite');
            t.objectStore('projects').delete(id);
            const keys = await req(t.objectStore('buffers').index('project').getAllKeys(id));
            keys.forEach((k) => t.objectStore('buffers').delete(k));
            await done(t);
        },
        async rename(id, name) {
            const t = await tx(['projects'], 'readwrite');
            const r = await req(t.objectStore('projects').get(id));
            if (r) {
                r.name = name;
                r.project.name = name;
                t.objectStore('projects').put(r);
            }
            await done(t);
        },
    };

    let saveTimer = null, saving = null;
    function scheduleSave() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => S.save().catch((e) => S.emit('saved', { error: e })), 700);
    }
    /** Writes the project and its new sounds into the browser. */
    S.save = async function () {
        if (!st.p) return;
        if (saving) await saving.catch(() => null);
        const p = st.p;
        const used = new Set();
        p.tracks.forEach((t) => t.clips.forEach((c) => used.add(c.buf)));
        const fresh = [...unsaved].filter((id) => used.has(id) && S.bufs.has(id));
        saving = (async () => {
            const t = await tx(['projects', 'buffers'], 'readwrite');
            t.objectStore('projects').put({ id: p.id, name: p.name, updated: p.updated, seconds: S.length(), tracks: p.tracks.length, project: JSON.parse(JSON.stringify(p)) });
            fresh.forEach((id) => {
                const b = S.bufs.get(id);
                t.objectStore('buffers').put({ id, project: p.id, rate: RATE, ch: b.pcm.ch });
            });
            await done(t);
            fresh.forEach((id) => unsaved.delete(id));
        })();
        await saving;
        saving = null;
        if (p === st.p) {
            st.saved = true;
            S.emit('saved', {});
        }
    };

    /** Saves now what is waiting to be saved (before another project opens, or the page goes away). */
    S.flush = async function () {
        clearTimeout(saveTimer);
        if (st.p && !st.saved) await S.save();
    };
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') S.flush().catch(() => null); });
    window.addEventListener('pagehide', () => S.flush().catch(() => null));

    /** Opens a project kept in this browser. */
    S.open = async function (id) {
        S.stop();
        await S.flush().catch(() => null);
        const t = await tx(['projects', 'buffers'], 'readonly');
        const rec = await req(t.objectStore('projects').get(id));
        if (!rec) throw new Error('That sound is no longer kept in this browser.');
        const rows = await req(t.objectStore('buffers').index('project').getAll(id));
        keepOnlyClipboard();
        const p = rec.project;
        const used = new Set();
        p.tracks.forEach((tr) => tr.clips.forEach((c) => used.add(c.buf)));
        const stale = [];
        for (const r of rows) {
            if (!used.has(r.id)) {
                stale.push(r.id);
                continue;
            }
            const ab = D.toBuffer({ rate: r.rate, ch: r.ch });
            const pcm = bufPcm(ab);
            S.bufs.set(r.id, { id: r.id, pcm, ab, peaks: D.peaks(pcm), project: p.id });
            await Studio.sleep(0);
        }
        // a clip whose sound is missing (the browser lost it) goes
        p.tracks.forEach((tr) => (tr.clips = tr.clips.filter((c) => S.bufs.has(c.buf))));
        if (stale.length) {
            const w = await tx(['buffers'], 'readwrite');
            stale.forEach((k) => w.objectStore('buffers').delete(k));
        }
        begin(p);
        return p;
    };

    function keepOnlyClipboard() {
        const keep = new Set(st.clip ? st.clip.tracks.flat().map((x) => x.buf) : []);
        [...S.bufs.keys()].forEach((k) => { if (!keep.has(k)) S.bufs.delete(k); });
        unsaved.clear();
    }

    function begin(p) {
        st.p = p;
        st.head = 0;
        st.sel = null;
        st.pick = null;
        st.focus = p.tracks[0] ? p.tracks[0].id : null;
        st.scroll = 0;
        st.saved = true;
        hist.undo = [];
        hist.redo = [];
        S.emit('open');
    }

    /** A new, empty project (saved at once, so it is in the list). */
    S.create = async function (name) {
        S.stop();
        await S.flush().catch(() => null);
        keepOnlyClipboard();
        begin(S.newProject(name));
        st.saved = false;
        scheduleSave();
        return st.p;
    };

    S.rename = function (name) {
        name = String(name || '').trim().slice(0, 120) || 'My sound';
        if (name === st.p.name) return;
        S.edit('Rename', () => { st.p.name = name; });
    };

    // ------------------------------------------------------------------
    // Playback
    // ------------------------------------------------------------------

    let ac = null, master = null, meters = null;
    S.ctx = function () {
        if (!ac) {
            try {
                ac = new AudioContext({ sampleRate: RATE, latencyHint: 'interactive' });
            } catch (e) {
                ac = new AudioContext({ latencyHint: 'interactive' });
            }
            master = ac.createGain();
            const split = ac.createChannelSplitter(2);
            const l = ac.createAnalyser(), r = ac.createAnalyser();
            l.fftSize = r.fftSize = 2048;
            master.connect(ac.destination);
            master.connect(split);
            split.connect(l, 0);
            split.connect(r, 1);
            meters = { l, r, data: new Float32Array(2048) };
        }
        if (ac.state === 'suspended') ac.resume();
        master.gain.value = st.p ? st.p.master : 1;
        return ac;
    };
    S.master = () => { S.ctx(); return master; };

    /** The fades a clip plays with: its own, or longer where it overlaps the clip before or after it. */
    function fadesOf(clips, i) {
        const c = clips[i];
        let xin = 0, xout = 0;
        for (let j = 0; j < clips.length; j++) {
            if (j === i) continue;
            const o = clips[j];
            if (o.start < c.start - EPS && end(o) > c.start + EPS && end(o) < end(c)) xin = Math.max(xin, end(o) - c.start);
            if (o.start > c.start + EPS && o.start < end(c) - EPS && end(o) > end(c)) xout = Math.max(xout, end(c) - o.start);
        }
        let fin = Math.max(c.fin || 0, xin), fout = Math.max(c.fout || 0, xout);
        if (fin + fout > c.len) {
            const k = c.len / (fin + fout);
            fin *= k;
            fout *= k;
        }
        return { fin, fout };
    }
    S.fadesOf = (track, c) => fadesOf(track.clips, track.clips.indexOf(c));

    const gainAt = (c, f, x) => (c.gain === undefined ? 1 : c.gain)
        * (f.fin > 0 ? D.curveAt(Math.min(1, x / f.fin), 'smooth') : 1)
        * (f.fout > 0 ? D.curveAt(Math.min(1, (c.len - x) / f.fout), 'smooth') : 1);
    S.gainAt = gainAt;

    function envelope(param, c, f, x0, x1, t0) {
        const pts = new Set([x0, x1]);
        if (f.fin > 0) for (let k = 0; k <= 24; k++) pts.add(f.fin * k / 24);
        if (f.fout > 0) for (let k = 0; k <= 24; k++) pts.add(c.len - f.fout + f.fout * k / 24);
        const list = [...pts].filter((x) => x >= x0 - EPS && x <= x1 + EPS).sort((a, b) => a - b);
        param.setValueAtTime(gainAt(c, f, list[0]), t0);
        for (let i = 1; i < list.length; i++) param.linearRampToValueAtTime(gainAt(c, f, list[i]), t0 + (list[i] - x0));
    }

    /** Starts every clip of `tracks` that sounds between from and to, at context time `when`, into outs[track.id]. */
    function schedule(c, tracks, outs, from, to, when) {
        const sources = [];
        for (const t of tracks) {
            const out = outs.get(t.id);
            if (!out) continue;
            t.clips.forEach((cl, i) => {
                const s = Math.max(cl.start, from), e = Math.min(end(cl), to);
                const b = S.buf(cl.buf);
                if (e - s <= 1e-4 || !b) return;
                const src = c.createBufferSource();
                src.buffer = b.ab;
                const g = c.createGain();
                src.connect(g);
                g.connect(out);
                const t0 = when + (s - from);
                envelope(g.gain, cl, fadesOf(t.clips, i), s - cl.start, e - cl.start, t0);
                src.start(t0, cl.off + (s - cl.start), e - s);
                sources.push(src);
            });
        }
        return sources;
    }

    function trackNodes(c, dest, raw) {
        const map = new Map(), nodes = new Map();
        for (const t of S.tracks()) {
            const g = c.createGain();
            g.gain.value = raw ? 1 : (S.audible(t) ? t.vol : 0);
            let last = g;
            if (!raw) {
                const pan = c.createStereoPanner();
                pan.pan.value = t.pan || 0;
                g.connect(pan);
                last = pan;
                const an = c.createAnalyser();
                an.fftSize = 1024;
                pan.connect(an);
                nodes.set(t.id, { g, pan, an });
            }
            last.connect(dest);
            map.set(t.id, g);
        }
        return { map, nodes };
    }

    /**
     * Plays from `from` (the playhead) to `to` (the end), or loops from..to. While it plays, S.position()
     * moves on; at the end (no loop) it stops and the playhead goes back to where it started.
     */
    S.play = function (opts) {
        S.stop(true);
        opts = opts || {};
        const c = S.ctx();
        const len = S.length();
        const from = clamp(opts.from === undefined ? st.head : opts.from, 0, Math.max(len, opts.from || 0));
        let to = opts.to === undefined ? len : opts.to;
        if (to - from < 0.02) {
            if (opts.loop || !len) return false;
            return S.play(Object.assign({}, opts, { from: 0 })); // at the end: from the start
        }
        const { map, nodes } = trackNodes(c, master);
        const when = c.currentTime + 0.06;
        const p = st.playing = { from, to, loop: !!opts.loop, when, next: when + (to - from), sources: [], nodes, map, started: opts.back === undefined ? from : opts.back };
        p.sources = schedule(c, S.tracks(), map, from, to, when);
        p.tick = setInterval(() => tick(p), 40);
        S.emit('play');
        return true;
    };

    function tick(p) {
        if (st.playing !== p) return;
        const now = ac.currentTime;
        if (p.loop) {
            if (now > p.next - 0.35) {
                p.sources = p.sources.concat(schedule(ac, S.tracks(), p.map, p.from, p.to, p.next));
                p.passStart = p.next;
                p.next += p.to - p.from;
                // keep the list short: the sources already done
                if (p.sources.length > 400) p.sources = p.sources.slice(-200);
            }
        } else if (now >= p.when + (p.to - p.from)) {
            S.stop();
        }
    }

    S.position = function () {
        const p = st.playing;
        if (!p || p.preview || !ac) return st.head;
        const t = ac.currentTime - p.when;
        if (t < 0) return p.from;
        if (p.loop) return p.from + (t % (p.to - p.from));
        return Math.min(p.to, p.from + t);
    };

    /** Stops: the playhead stays where it got to (pause) or goes back to where play began (stop). */
    S.stop = function (quiet, pause) {
        const p = st.playing;
        if (!p) return;
        const at = S.position();
        clearInterval(p.tick);
        p.sources.forEach((s) => { try { s.stop(); } catch (e) { /* not started */ } });
        if (p.nodes) p.nodes.forEach((n) => { try { n.g.disconnect(); n.pan.disconnect(); n.an.disconnect(); } catch (e) { /* gone */ } });
        if (p.out) try { p.out.disconnect(); } catch (e) { /* gone */ }
        st.playing = null;
        if (!p.preview) st.head = pause ? at : p.started;
        if (p.onend) p.onend();
        if (!quiet) S.emit('play');
    };
    S.pause = () => S.stop(false, true);

    /** After a change while playing: on again from where it is. */
    S.restart = function () {
        const p = st.playing;
        if (!p || p.preview) return;
        const at = S.position(), started = p.started;
        S.stop(true);
        if (p.loop) S.play({ from: p.from, to: p.to, loop: true, back: started }); // the loop starts its part again
        else S.play({ from: at, to: S.length(), back: started });
    };

    /** Mute or solo a track: saved, heard at once, not something undo takes back. */
    S.toggleTrack = function (id, what) {
        const t = S.track(id);
        if (!t || (what !== 'mute' && what !== 'solo')) return;
        t[what] = !t[what];
        S.liveTracks();
        S.emit('edit', { live: true });
    };

    /** Track volume, pan, mute and solo, live while playing. */
    S.liveTracks = function () {
        const p = st.playing;
        if (!p || !p.nodes) return;
        for (const t of S.tracks()) {
            const n = p.nodes.get(t.id);
            if (!n) continue;
            n.g.gain.setTargetAtTime(S.audible(t) ? t.vol : 0, ac.currentTime, 0.015);
            n.pan.pan.setTargetAtTime(t.pan || 0, ac.currentTime, 0.015);
        }
    };
    S.liveMaster = function () {
        if (master) master.gain.setTargetAtTime(st.p.master, ac.currentTime, 0.015);
    };

    /** Plays a sound on its own (an effect's preview, a made sound before it is added). */
    S.preview = function (pcm, onend) {
        S.stop(true);
        const c = S.ctx();
        const src = c.createBufferSource();
        src.buffer = D.toBuffer(pcm);
        src.connect(master);
        const when = c.currentTime + 0.03;
        src.start(when);
        const p = st.playing = { preview: true, sources: [src], when, from: 0, to: D.seconds(pcm), onend };
        p.tick = setInterval(() => { if (st.playing === p && ac.currentTime >= p.when + p.to) S.stop(); }, 60);
        S.emit('play');
        return p;
    };
    S.previewAt = () => (st.playing && st.playing.preview && ac ? clamp(ac.currentTime - st.playing.when, 0, st.playing.to) : 0);

    const dbOf = (an, data) => {
        an.getFloatTimeDomainData(data);
        let m = 0;
        for (let i = 0; i < data.length; i++) { const a = data[i] < 0 ? -data[i] : data[i]; if (a > m) m = a; }
        return m;
    };
    /** The meters: master { l, r } and each track's level, 0..1+ (peak). */
    S.levels = function () {
        if (!meters || !st.playing) return { l: 0, r: 0, tracks: new Map() };
        const res = { l: dbOf(meters.l, meters.data), r: dbOf(meters.r, meters.data), tracks: new Map() };
        if (st.playing.nodes) {
            const small = new Float32Array(1024);
            st.playing.nodes.forEach((n, id) => res.tracks.set(id, dbOf(n.an, small)));
        }
        return res;
    };

    // ------------------------------------------------------------------
    // Mixing down
    // ------------------------------------------------------------------

    /**
     * The tracks between from and to as one sound.
     * opts.tracks: track ids (default: all); opts.raw: as the clips are (no track volume, pan, mute, master);
     * opts.chans: 1 or 2 (default 2; raw: the clips' own).
     */
    S.mixdown = async function (from, to, opts) {
        opts = opts || {};
        const tracks = opts.tracks ? opts.tracks.map(S.track).filter(Boolean) : S.tracks();
        const len = Math.max(0, to - from);
        let chans = opts.chans || 2;
        if (opts.raw && !opts.chans) {
            chans = 1;
            tracks.forEach((t) => t.clips.forEach((c) => {
                if (c.start < to && end(c) > from && S.buf(c.buf) && S.buf(c.buf).pcm.ch.length > 1) chans = 2;
            }));
        }
        const n = Math.max(1, Math.round(len * RATE));
        const c = new OfflineAudioContext(chans, n, RATE);
        let dest = c.destination;
        if (!opts.raw) {
            const m = c.createGain();
            m.gain.value = st.p.master;
            m.connect(c.destination);
            dest = m;
        }
        const { map } = trackNodes(c, dest, !!opts.raw);
        schedule(c, tracks, map, from, to, 0);
        return D.fromBuffer(await c.startRendering());
    };

    // ------------------------------------------------------------------
    // Changes to clips and tracks
    // ------------------------------------------------------------------

    /** Cuts the clip that spans t on track t in two; gives the right half. */
    function splitAt(track, t) {
        const c = track.clips.find((x) => x.start < t - 0.0005 && end(x) > t + 0.0005);
        if (!c) return null;
        const right = Object.assign({}, c, { id: uid('c'), off: c.off + (t - c.start), start: t, len: end(c) - t, fin: 0 });
        c.len = t - c.start;
        c.fout = 0;
        track.clips.splice(track.clips.indexOf(c) + 1, 0, right);
        return right;
    }
    /** Takes away what is between a and b on the track (the gap stays). */
    function removeRange(track, a, b) {
        splitAt(track, a);
        splitAt(track, b);
        track.clips = track.clips.filter((c) => !(c.start >= a - 0.0005 && end(c) <= b + 0.0005));
    }
    /** Moves every clip that starts at or after t by d. */
    function shiftFrom(track, t, d) {
        track.clips.forEach((c) => { if (c.start >= t - 0.0005) c.start = Math.max(0, c.start + d); });
    }
    /** Whether the track has nothing between a and b. */
    const freeAt = (track, a, b) => !track.clips.some((c) => c.start < b - 0.0005 && end(c) > a + 0.0005);
    S.freeAt = freeAt;

    S.addTrack = function (name, after) {
        let t = null;
        S.edit('Add a track', () => {
            t = newTrack(name || 'Track ' + (S.tracks().length + 1));
            const at = after ? S.tracks().indexOf(after) + 1 : S.tracks().length;
            S.tracks().splice(at, 0, t);
        });
        st.focus = t.id;
        return t;
    };
    S.removeTrack = function (id) {
        S.edit('Delete the track', () => {
            st.p.tracks = S.tracks().filter((t) => t.id !== id);
            if (!st.p.tracks.length) st.p.tracks.push(newTrack('Track 1'));
        });
        if (st.focus === id) st.focus = S.tracks()[0].id;
        if (st.sel) {
            st.sel.tracks = st.sel.tracks.filter((x) => x !== id);
            if (!st.sel.tracks.length) st.sel = null;
        }
        if (st.pick && !S.clip(st.pick)) st.pick = null;
    };
    S.moveTrack = function (id, dir) {
        const list = S.tracks(), i = list.findIndex((t) => t.id === id), j = i + dir;
        if (i < 0 || j < 0 || j >= list.length) return;
        S.edit('Move the track', () => { const [t] = list.splice(i, 1); list.splice(j, 0, t); });
    };

    /** A sound onto the focused track at the playhead, or onto a new track when that place is taken. */
    S.place = function (pcm, name, opts) {
        opts = opts || {};
        const id = S.addBuf(pcm);
        const len = D.seconds(pcm);
        const at = opts.at === undefined ? st.head : opts.at;
        let clip = null;
        S.edit(opts.label || 'Add ' + name, () => {
            let t = opts.track || S.focusTrack();
            if (!t || !freeAt(t, at, at + len)) {
                t = newTrack(opts.trackName || name);
                const after = S.focusTrack();
                S.tracks().splice(after ? S.tracks().indexOf(after) + 1 : S.tracks().length, 0, t);
            } else if (S.isEmpty() && S.tracks().length === 1 && /^Track \d+$/.test(t.name) && opts.trackName) {
                t.name = opts.trackName;
            }
            clip = { id: uid('c'), buf: id, name: String(name || 'Sound').slice(0, 80), start: at, off: 0, len, gain: 1, fin: 0, fout: 0 };
            t.clips.push(clip);
            st.focus = t.id;
        });
        st.pick = clip.id;
        st.sel = null;
        return clip;
    };

    /** Cuts at the playhead (the picked part's tracks, the picked clip's, or every track). */
    S.split = function () {
        const t = st.head;
        const tracks = st.pick && !st.sel ? [S.trackOfClip(st.pick)] : st.sel ? S.selTracks() : S.tracks();
        return S.edit('Cut in two', () => {
            let any = false;
            tracks.forEach((tr) => { if (tr && splitAt(tr, t)) any = true; });
            return any ? true : false;
        });
    };

    /** Deletes the picked part (what comes after moves up) or the picked clip. */
    S.del = function () {
        if (S.hasRange()) {
            const { a, b } = st.sel;
            const ok = S.edit('Delete', () => {
                S.selTracks().forEach((tr) => {
                    removeRange(tr, a, b);
                    shiftFrom(tr, b, -(b - a));
                });
            });
            st.sel = null;
            st.head = a;
            return ok;
        }
        if (st.pick) {
            const id = st.pick;
            st.pick = null;
            return S.edit('Delete the clip', () => {
                const tr = S.trackOfClip(id);
                tr.clips = tr.clips.filter((c) => c.id !== id);
            });
        }
        return false;
    };

    /** The picked part becomes silence (nothing moves). */
    S.silence = function () {
        if (!S.hasRange()) return false;
        const { a, b } = st.sel;
        return S.edit('Silence', () => S.selTracks().forEach((tr) => removeRange(tr, a, b)));
    };

    /** Only the picked part stays on its tracks. With every track picked, it moves to the start. */
    S.keepOnly = function () {
        if (!S.hasRange()) return false;
        const { a, b } = st.sel;
        const all = st.sel.tracks.length === S.tracks().length;
        const ok = S.edit('Keep only this part', () => {
            S.selTracks().forEach((tr) => {
                splitAt(tr, a);
                splitAt(tr, b);
                tr.clips = tr.clips.filter((c) => c.start >= a - 0.0005 && end(c) <= b + 0.0005);
            });
            if (all) S.tracks().forEach((tr) => tr.clips.forEach((c) => { c.start = Math.max(0, c.start - a); }));
        });
        if (all) {
            st.sel = { a: 0, b: b - a, tracks: st.sel.tracks };
            st.head = 0;
            st.scroll = 0;
        }
        return ok;
    };

    /** Silence of `secs` at the playhead: what comes after moves on. */
    S.insertSilence = function (secs) {
        secs = clamp(Number(secs) || 0, 0.01, 600);
        const at = st.head;
        const tracks = S.selTracks();
        const ok = S.edit('Insert silence', () => tracks.forEach((tr) => {
            splitAt(tr, at);
            shiftFrom(tr, at, secs);
        }));
        st.sel = { a: at, b: at + secs, tracks: tracks.map((t) => t.id) };
        return ok;
    };

    /** Copies the picked part (or clip). */
    S.copy = function () {
        if (S.hasRange()) {
            const { a, b } = st.sel;
            const tracks = S.selTracks().map((tr) => tr.clips.filter((c) => c.start < b && end(c) > a).map((c) => {
                const s = Math.max(c.start, a), e = Math.min(end(c), b);
                return { buf: c.buf, name: c.name, off: c.off + (s - c.start), len: e - s, start: s - a, gain: c.gain, fin: s === c.start ? c.fin : 0, fout: e === end(c) ? c.fout : 0 };
            }));
            st.clip = { project: st.p.id, len: b - a, tracks };
            return true;
        }
        const c = st.pick && S.clip(st.pick);
        if (c) {
            st.clip = { project: st.p.id, len: c.len, tracks: [[Object.assign({}, c, { start: 0 })]] };
            return true;
        }
        return false;
    };
    S.cut = function () {
        if (!S.copy()) return false;
        return S.del();
    };

    /** Puts in what was copied at the playhead (in place of the picked part), moving the rest on. */
    S.paste = function (opts) {
        const cb = st.clip;
        if (!cb) return false;
        opts = opts || {};
        if (cb.project !== st.p.id) {
            // copied in another project: its sounds become this project's own
            const seen = new Map();
            cb.tracks.forEach((list) => list.forEach((x) => {
                if (!seen.has(x.buf)) {
                    const b = S.buf(x.buf);
                    if (b) {
                        const id = uid('b');
                        S.bufs.set(id, Object.assign({}, b, { id, project: st.p.id }));
                        unsaved.add(id);
                        seen.set(x.buf, id);
                    }
                }
                x.buf = seen.get(x.buf) || x.buf;
            }));
            cb.project = st.p.id;
        }
        const range = !opts.dests && S.hasRange() ? { a: st.sel.a, b: st.sel.b } : null;
        const at = opts.at !== undefined ? opts.at : range ? range.a : st.head;
        const dests = [];
        const ok = S.edit(opts.label || 'Paste', () => {
            const list = S.tracks();
            const first = opts.dests ? opts.dests[0] : (st.sel ? S.track(st.sel.tracks[0]) : S.focusTrack());
            let idx = Math.max(0, list.indexOf(first));
            cb.tracks.forEach((pieces, i) => {
                let tr = opts.dests ? opts.dests[i] : list[idx + i];
                if (!tr) {
                    tr = newTrack('Track ' + (list.length + 1));
                    list.push(tr);
                }
                dests.push(tr);
                if (range) {
                    removeRange(tr, range.a, range.b);
                    shiftFrom(tr, range.b, -(range.b - range.a));
                }
                splitAt(tr, at);
                shiftFrom(tr, at, cb.len);
                pieces.forEach((x) => tr.clips.push(Object.assign({}, x, { id: uid('c'), start: at + x.start })));
            });
        });
        st.sel = { a: at, b: at + cb.len, tracks: dests.map((t) => t.id) };
        st.pick = null;
        st.head = at;
        return ok;
    };

    /** Another copy of the picked clip (just after it) or of the picked part (just after it). */
    S.duplicate = function () {
        if (S.hasRange()) {
            const keep = st.clip;
            const { b } = st.sel;
            const dests = S.selTracks();
            S.copy();
            const ok = S.paste({ at: b, dests, label: 'Duplicate' });
            st.clip = keep;
            return ok;
        }
        const c = st.pick && S.clip(st.pick);
        if (!c) return false;
        let copy = null;
        const ok = S.edit('Duplicate', () => {
            const tr = S.trackOfClip(c.id);
            shiftFrom(tr, end(c), c.len);
            copy = Object.assign({}, c, { id: uid('c'), start: end(c) });
            tr.clips.push(copy);
        });
        st.pick = copy.id;
        return ok;
    };

    /** The clip overlaps the one before it on its track by `secs`, so one fades into the other. */
    S.crossfade = function (id, secs) {
        const tr = S.trackOfClip(id), c = S.clip(id);
        const prev = tr && tr.clips.filter((x) => x.id !== id && x.start < c.start).sort((x, y) => end(y) - end(x))[0];
        if (!prev) return 'There is no clip before this one on its track.';
        secs = clamp(secs, 0.05, Math.min(prev.len, c.len) * 0.9);
        const d = (end(prev) - secs) - c.start;
        S.edit('Crossfade', () => {
            const from = c.start;
            tr.clips.forEach((x) => { if (x.start >= from - 0.0005) x.start = Math.max(0, x.start + d); });
        });
        return null;
    };

    /** A clip's start for a drag: kept on the timeline and (snap) stuck to nearby edges. */
    S.snapTime = function (t, skipId, px) {
        if (!st.snap) return t;
        const near = (px || 8) / st.zoom;
        let best = t, gap = near;
        const offer = (x) => { const g = Math.abs(x - t); if (g < gap) { gap = g; best = x; } };
        offer(0);
        offer(st.head);
        if (st.sel) { offer(st.sel.a); offer(st.sel.b); }
        S.tracks().forEach((tr) => tr.clips.forEach((c) => { if (c.id !== skipId) { offer(c.start); offer(end(c)); } }));
        return best;
    };

    /** Trims a clip's edge to time t (side 'l' or 'r'), within its sound. */
    S.trimClip = function (c, side, t) {
        const full = bufSeconds(c.buf);
        if (side === 'l') {
            const lo = Math.max(c.start - c.off, 0), hi = end(c) - MIN_LEN * 4;
            const ns = clamp(t, lo, hi), d = ns - c.start;
            c.start = ns;
            c.off += d;
            c.len -= d;
        } else {
            c.len = clamp(t, c.start + MIN_LEN * 4, c.start + (full - c.off)) - c.start;
        }
        c.fin = Math.min(c.fin, c.len);
        c.fout = Math.min(c.fout, c.len);
    };

    // ------------------------------------------------------------------
    // Effects
    // ------------------------------------------------------------------

    /** What an effect would change: the picked part on its tracks, or the picked clip. */
    S.target = function () {
        if (S.hasRange()) {
            const { a, b } = st.sel;
            const tracks = S.selTracks().filter((tr) => !freeAt(tr, a, b));
            if (tracks.length) return { kind: 'range', a, b, tracks };
        }
        const c = st.pick && S.clip(st.pick);
        if (c) return { kind: 'clip', clip: c, track: S.trackOfClip(c.id) };
        return null;
    };

    /** The target's sound, for a preview (at most `most` seconds of it). */
    S.targetPcm = async function (target, most) {
        if (target.kind === 'clip') {
            const p = S.clipPcm(target.clip);
            return most ? D.slice(p, 0, most * RATE) : p;
        }
        const b = most ? Math.min(target.b, target.a + most) : target.b;
        return S.mixdown(target.a, b, { tracks: target.tracks.map((t) => t.id), raw: true });
    };

    /** Takes trailing silence off (keeping at least `keep` samples). */
    function trimTail(p, keep) {
        let n = D.frames(p);
        const quiet = 0.0003;
        while (n > keep) {
            let loud = false;
            for (const c of p.ch) if (Math.abs(c[n - 1]) > quiet) { loud = true; break; }
            if (loud) break;
            n--;
        }
        return D.slice(p, 0, Math.min(D.frames(p), n + Math.round(RATE * 0.02)));
    }

    /** Runs effect `key` with `params` on the target, as one change (undo takes it back). */
    S.applyFx = async function (key, params, target, onStep) {
        const fx = D.FX[key];
        target = target || S.target();
        if (!fx || !target) throw new Error('First pick a part of the sound (drag across it) or a clip.');
        S.stop(true);
        const before = S.snapshot();
        if (target.kind === 'clip') {
            const c = target.clip;
            let p = S.clipPcm(c);
            const keep = D.frames(p);
            const tail = fx.tail ? fx.tail(params) : 0;
            if (tail) p = D.concat([p, D.pcm(RATE, p.ch.length, tail * RATE)], RATE, p.ch.length);
            let out = await fx.run(p, params);
            if (tail) out = trimTail(out, keep);
            const id = S.addBuf(out);
            c.buf = id;
            c.off = 0;
            const old = c.len;
            c.len = D.seconds(out);
            if (key === 'normalize') c.gain = 1;
            if (fx.len) shiftFrom(target.track, old + c.start, c.len - old);
            tidy(target.track);
        } else {
            const { a, b } = target;
            let newLen = b - a;
            for (let i = 0; i < target.tracks.length; i++) {
                const tr = target.tracks[i];
                if (onStep) onStep(i, target.tracks.length);
                const seg = await S.mixdown(a, b, { tracks: [tr.id], raw: true });
                const out = await fx.run(seg, params);
                const id = S.addBuf(out);
                removeRange(tr, a, b);
                newLen = D.seconds(out);
                if (Math.abs(newLen - (b - a)) > 1e-4) shiftFrom(tr, b, newLen - (b - a));
                tr.clips.push({ id: uid('c'), buf: id, name: fx.label, start: a, off: 0, len: newLen, gain: 1, fin: 0, fout: 0 });
                tidy(tr);
            }
            st.sel = { a, b: a + newLen, tracks: target.tracks.map((t) => t.id) };
        }
        S.pushUndo(before, fx.label);
    };

    /** Learns the noise from the picked part (or clip): what noise reduction takes away. */
    S.learnNoise = async function () {
        const target = S.target();
        if (!target) throw new Error('First pick a part where there is only noise, no voice or music.');
        const p = await S.targetPcm(target, 20);
        if (D.seconds(p) < 0.1) throw new Error('Pick a longer part of noise (at least a tenth of a second).');
        st.noise = D.learnNoise(p);
        return st.noise;
    };

    // ------------------------------------------------------------------
    // Sounds from elsewhere
    // ------------------------------------------------------------------

    /** A file from the computer (a sound, or a video's sound) onto the timeline at the playhead. */
    S.importFile = async function (file, onProgress) {
        const { pcm, cut } = await D.decodeFile(file, RATE, onProgress);
        if (!D.frames(pcm)) throw new Error('“' + file.name + '” has no sound in it.');
        const name = String(file.name || 'Sound').replace(/\.[a-z0-9]{2,5}$/i, '');
        const wasEmpty = S.isEmpty();
        const clip = S.place(pcm, name, { trackName: name, label: 'Open ' + name });
        if (wasEmpty && /^My sound( \d+)?$/.test(st.p.name)) st.p.name = name.slice(0, 120);
        return { clip, cut };
    };

    /** One of the meeting room's sound board sounds, at 48 kHz. */
    S.boardSound = async function (key) {
        const Meet = window.Meet || {};
        const def = Meet.SFX && Meet.SFX[key];
        if (!def || def.yt) throw new Error('That sound can’t be used here.');
        if (def.file) {
            const res = await fetch(Meet.sfxUrl(key));
            if (!res.ok) throw new Error('The sound could not be fetched.');
            const blob = await res.blob();
            return (await D.decodeFile(new File([blob], key + '.mp3', { type: 'audio/mpeg' }), RATE)).pcm;
        }
        const s = Meet.sfxSamples(key, RATE);
        return { rate: RATE, ch: [s.left, s.right] };
    };

    /** A sound from the library (My sounds), by its address. */
    S.fetchSound = async function (url, name) {
        const res = await fetch(url, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('The sound could not be fetched (' + res.status + ').');
        const blob = await res.blob();
        return (await D.decodeFile(new File([blob], name || 'sound', { type: blob.type }), RATE)).pcm;
    };

    // ------------------------------------------------------------------
    // Files out
    // ------------------------------------------------------------------

    /**
     * The mix as one sound: part 'all' (from the start to the last clip) or 'sel' (the picked part, its
     * tracks). safe: when the mix is too loud (over 0 dB) it is turned down just enough. mono: one channel.
     */
    S.render = async function (part, opts) {
        opts = opts || {};
        let from = 0, to = S.length(), tracks = null;
        if (part === 'sel' && S.hasRange()) {
            from = st.sel.a;
            to = st.sel.b;
            tracks = st.sel.tracks;
        }
        if (to - from < 0.01) throw new Error('There is no sound to save yet.');
        let p = await S.mixdown(from, to, { tracks, chans: opts.mono ? 1 : 2 });
        const top = D.peak(p);
        let lowered = false;
        if (opts.safe !== false && top > 0.999) {
            const g = 0.98 / top;
            p = { rate: p.rate, ch: p.ch.map((c) => c.map((v) => v * g)) };
            lowered = true;
        }
        return { pcm: p, lowered, peak: top };
    };

    // ------------------------------------------------------------------
    // The synth, played live
    // ------------------------------------------------------------------

    const held = new Map();
    S.noteOn = function (midi, opts) {
        const c = S.ctx();
        if (held.has(midi)) return;
        held.set(midi, D.synthNote(c, opts, midi, c.currentTime + 0.005, null, master));
    };
    S.noteOff = function (midi) {
        const n = held.get(midi);
        if (!n) return;
        held.delete(midi);
        n.off(ac.currentTime + 0.005);
    };
    S.now = () => (ac ? ac.currentTime : 0);

    /** A short beep, for the count-in. */
    S.beep = function (hz, secs) {
        const c = S.ctx();
        const o = c.createOscillator(), g = c.createGain();
        o.frequency.value = hz;
        const t = c.currentTime + 0.01;
        g.gain.setValueAtTime(0, t);
        g.gain.linearRampToValueAtTime(0.3, t + 0.005);
        g.gain.setValueAtTime(0.3, t + secs - 0.02);
        g.gain.linearRampToValueAtTime(0, t + secs);
        o.connect(g);
        g.connect(master);
        o.start(t);
        o.stop(t + secs + 0.02);
    };

    // ------------------------------------------------------------------
    // Recording
    // ------------------------------------------------------------------

    const TAP = 'class Tap extends AudioWorkletProcessor{constructor(){super();this.on=false;this.n=0;this.buf=null;'
        + 'this.port.onmessage=(e)=>{if(e.data==="on"){this.on=true;}else if(e.data==="off"){this.on=false;this.flush();this.port.postMessage("done");}};}'
        + 'flush(){if(this.buf&&this.n){this.port.postMessage(this.buf.map((c)=>c.slice(0,this.n)));}this.buf=null;this.n=0;}'
        + 'process(inputs){const i=inputs[0];if(!this.on||!i||!i.length)return true;'
        + 'if(!this.buf||this.buf.length!==i.length){this.flush();this.buf=i.map(()=>new Float32Array(4096));}'
        + 'const len=i[0].length;for(let c=0;c<i.length;c++)this.buf[c].set(i[c],this.n);this.n+=len;'
        + 'if(this.n+len>4096){this.port.postMessage(this.buf.map((c)=>c.slice(0,this.n)));this.buf=null;this.n=0;}return true;}}'
        + 'registerProcessor("lj-tap",Tap);';

    const mic = { stream: null, ctx: null, src: null, an: null, tap: null, opts: null, data: new Float32Array(2048) };
    S.mic = mic;

    /** The microphones (names show once the person has allowed one). */
    S.mics = async function () {
        if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return [];
        const all = await navigator.mediaDevices.enumerateDevices();
        return all.filter((d) => d.kind === 'audioinput').map((d, i) => ({ id: d.deviceId, label: d.label || 'Microphone ' + (i + 1) }));
    };

    /** Opens the microphone (or opens it again with other settings). opts: { device, echo, noise, gain } */
    S.openMic = async function (opts) {
        const same = mic.stream && mic.opts && JSON.stringify(mic.opts) === JSON.stringify(opts);
        if (same) return mic;
        S.closeMic();
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) throw new Error('This browser can’t use a microphone here.');
        const audio = { echoCancellation: !!opts.echo, noiseSuppression: !!opts.noise, autoGainControl: !!opts.gain, channelCount: { ideal: 2 } };
        if (opts.device) audio.deviceId = { exact: opts.device };
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio });
        } catch (e) {
            if (e && (e.name === 'NotAllowedError' || e.name === 'SecurityError')) throw new Error('The browser was not allowed to use the microphone. Allow it in the address bar, then try again.');
            if (e && (e.name === 'NotFoundError' || e.name === 'OverconstrainedError')) throw new Error('No microphone was found. Plug one in, or choose another.');
            throw new Error('The microphone could not be opened: ' + (e && e.message ? e.message : e));
        }
        const ctx = new AudioContext({ latencyHint: 'interactive' }); // the microphone's own rate (Firefox needs that)
        const src = ctx.createMediaStreamSource(stream);
        const an = ctx.createAnalyser();
        an.fftSize = 2048;
        src.connect(an);
        Object.assign(mic, { stream, ctx, src, an, opts: Object.assign({}, opts), tap: null });
        stream.getAudioTracks().forEach((t) => (t.onended = () => S.emit('rec', { lost: true })));
        return mic;
    };
    S.closeMic = function () {
        if (st.rec) return;
        if (mic.stream) mic.stream.getTracks().forEach((t) => t.stop());
        if (mic.ctx) mic.ctx.close().catch(() => null);
        Object.assign(mic, { stream: null, ctx: null, src: null, an: null, tap: null, opts: null });
    };
    S.micLevel = function () {
        if (!mic.an) return 0;
        return dbOf(mic.an, mic.data);
    };

    async function tapNode() {
        if (mic.tap) return mic.tap;
        const ctx = mic.ctx;
        if (ctx.audioWorklet) {
            const url = URL.createObjectURL(new Blob([TAP], { type: 'application/javascript' }));
            try {
                await ctx.audioWorklet.addModule(url);
            } finally {
                URL.revokeObjectURL(url);
            }
            const node = new AudioWorkletNode(ctx, 'lj-tap', { numberOfInputs: 1, numberOfOutputs: 1, channelCountMode: 'explicit', channelCount: Math.min(2, mic.src.channelCount || 1) });
            mic.src.connect(node);
            const sink = ctx.createGain();
            sink.gain.value = 0;
            node.connect(sink);
            sink.connect(ctx.destination);
            mic.tap = {
                start: (onData) => { node.port.onmessage = (e) => { if (e.data === 'done') { if (mic.tap.ended) mic.tap.ended(); } else onData(e.data); }; node.port.postMessage('on'); },
                stop: () => new Promise((resolve) => { mic.tap.ended = resolve; node.port.postMessage('off'); }),
            };
        } else {
            const sp = ctx.createScriptProcessor(4096, 2, 2);
            let on = false, cb = null;
            sp.onaudioprocess = (e) => {
                if (!on) return;
                const b = e.inputBuffer, list = [];
                for (let c = 0; c < b.numberOfChannels; c++) list.push(b.getChannelData(c).slice());
                cb(list);
            };
            mic.src.connect(sp);
            sp.connect(ctx.destination);
            mic.tap = { start: (onData) => { cb = onData; on = true; }, stop: async () => { on = false; } };
        }
        return mic.tap;
    }

    /**
     * Records from the playhead. opts: { countIn: bool, along: bool (play the other tracks), onCount(n) }.
     * The new clip goes on the focused track when it has nothing after the playhead, else on a new track.
     */
    S.record = async function (opts) {
        if (st.rec || st.recSaving) return;
        if (!mic.stream) throw new Error('Open the microphone first.');
        S.stop(true);
        const tap = await tapNode();
        if (mic.ctx.state === 'suspended') await mic.ctx.resume();
        let track = S.focusTrack();
        const at = st.head;
        const rec = st.rec = { at, track: null, chunks: [], frames: 0, rate: mic.ctx.sampleRate, peaks: [], cancelled: false, counting: !!opts.countIn, chans: 1 };
        S.emit('rec');
        if (opts.countIn) {
            for (let n = 3; n >= 1; n--) {
                if (rec.cancelled) break;
                if (opts.onCount) opts.onCount(n);
                S.beep(n === 1 ? 1320 : 880, 0.09);
                await Studio.sleep(1000);
            }
            if (opts.onCount) opts.onCount(0);
        }
        if (rec.cancelled) {
            st.rec = null;
            S.emit('rec');
            return;
        }
        rec.counting = false;
        if (!track || track.clips.some((c) => end(c) > at + 0.0005)) {
            const before = S.snapshot();
            track = newTrack('Recording ' + (S.tracks().filter((t) => /^Recording \d+$/.test(t.name)).length + 1));
            const f = S.focusTrack();
            S.tracks().splice(f ? S.tracks().indexOf(f) + 1 : S.tracks().length, 0, track);
            rec.before = before;
        }
        rec.track = track.id;
        st.focus = track.id;
        let acc = { lo: 0, hi: 0, n: 0 };
        tap.start((list) => {
            if (st.rec !== rec) return;
            rec.chunks.push(list);
            rec.chans = Math.max(rec.chans, list.length);
            const n = list[0].length;
            rec.frames += n;
            // a rough wave to draw while it records: min and max per 1024 samples
            for (let i = 0; i < n; i++) {
                let v = 0;
                for (const c of list) v += c[i];
                v /= list.length;
                if (v < acc.lo) acc.lo = v;
                if (v > acc.hi) acc.hi = v;
                if (++acc.n === 1024) { rec.peaks.push(acc.lo, acc.hi); acc = { lo: 0, hi: 0, n: 0 }; }
            }
        });
        rec.startedAt = performance.now();
        if (opts.along && !S.isEmpty()) {
            S.play({ from: at, to: Math.max(S.length(), at + 3600) });
            if (st.playing) st.playing.recording = true;
        }
        S.emit('rec');
    };

    S.recSeconds = () => (st.rec && !st.rec.counting ? st.rec.frames / st.rec.rate : 0);

    /** Stops recording; the recorded sound becomes a clip. cancel: throw it away. */
    S.stopRecord = async function (cancel) {
        const rec = st.rec;
        if (!rec || rec.stopping) return null;
        if (rec.counting) {
            rec.cancelled = true;
            return null;
        }
        rec.stopping = true;
        await mic.tap.stop();
        if (st.playing) S.stop(true);
        st.rec = null;
        // until the take is on its track, a new one can't start
        st.recSaving = true;
        try {
            return await keepTake(rec, cancel);
        } finally {
            st.recSaving = false;
        }
    };

    /** Puts a stopped take on its track (or throws it away). */
    async function keepTake(rec, cancel) {
        if (cancel || rec.frames < rec.rate * 0.05) {
            if (rec.before) restore(rec.before);
            S.emit('rec');
            S.emit('view');
            return null;
        }
        const chans = Math.min(2, rec.chans);
        const pcm = { rate: rec.rate, ch: Array.from({ length: chans }, () => new Float32Array(rec.frames)) };
        let o = 0;
        for (const list of rec.chunks) {
            for (let c = 0; c < chans; c++) pcm.ch[c].set(list[Math.min(c, list.length - 1)], o);
            o += list[0].length;
        }
        // a stereo microphone that sends the same on both sides is kept as one channel
        let same = chans === 2;
        if (same) for (let i = 0; i < rec.frames; i += 97) if (Math.abs(pcm.ch[0][i] - pcm.ch[1][i]) > 1e-4) { same = false; break; }
        const one = same ? { rate: pcm.rate, ch: [pcm.ch[0]] } : pcm;
        const at48 = await D.resample(one, RATE);
        const before = rec.before || S.snapshot();
        const id = S.addBuf(at48);
        const tr = S.track(rec.track);
        const clip = { id: uid('c'), buf: id, name: 'Recording', start: rec.at, off: 0, len: D.seconds(at48), gain: 1, fin: 0, fout: 0 };
        tr.clips.push(clip);
        tidy(tr);
        st.pick = clip.id;
        st.head = end(clip);
        S.pushUndo(before, 'Record');
        S.emit('rec');
        return clip;
    }
})();
