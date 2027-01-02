/*
 * Meetly video editor: the core (Studio.E).
 *
 * The edit and its undo, playing it (one <video>/<audio> per clip near the
 * playhead, their sound through WebAudio so volume, fades and styles are heard
 * as they will be saved), the picture's handles (move, resize, turn), cutting,
 * layers, and keeping unfinished edits in this browser. The timeline is in
 * studio-timeline.js, the panels in studio-editor-ui.js.
 *
 * The edit (see studio-render.js for what an item holds):
 *   { version, width, height, fps, background, masterVolume, themeId, link, markers: [{ t }],
 *     tracks: [{ id, type: 'main'|'overlay'|'audio', kind, name, muted, hidden, locked, items }] }
 *   tracks[0] is on top. The main track's clips play one after another; layers and sounds sit at a time.
 *   link: when the main video is cut, what is on top of it moves along with the moment it belongs to.
 *   closeGaps: false: the main clips keep their places when one goes or gets shorter (a gap shows the background
 *     until it is closed: E.closeGap); unset: they close up, one right after the other.
 * Items add: root (parts cut from one clip share it), whole (lasts as long as the video), role ('music' |
 *   'voice'), pitch, voice, duck (studio-sound.js). A clip whose sound was taken onto a row of its own (E.detach) is
 *   muted and says detached; that sound says from (the clip's root or id), and E.attach puts it back.
 * Effects and filters are layers on the timeline (type 'fx'; a filter layer has a look or lut and no effects, and
 *   lies on the Filters rows). One made for a clip carries on (the clip's root or id) and changes only that clip
 *   (studio-fx.js); it goes when the clip goes, and comes along when the clip is copied.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const M = Studio.Media;
    const A = Studio.Sound;
    const clamp = Studio.clamp;
    const C = window.STUDIO_EDITOR;
    const E = Studio.E = { C };
    const MIN = E.MIN = 0.1; // the shortest clip, s

    const st = E.st = {
        p: null, id: null, name: 'My video', recordingId: null,
        sel: null, also: new Set(), // the selected item, and others selected with it
        time: 0, playing: false, zoom: 60, snap: true,
        range: null, // { a, b }: a marked part of the video
        undo: [], redo: [], dirty: false,
    };

    /** What the panels fill in (studio-editor-ui.js, studio-timeline.js). */
    const ui = E.ui = { inspector() {}, top() {}, media() {}, timeline() {}, playhead() {}, transport() {}, saved() {}, range() {}, toast: Studio.toast };
    const toast = (type, text) => ui.toast(type, text);
    const copy = (o) => JSON.parse(JSON.stringify(o));

    E.themes = new Map((C.themes || []).map((t) => [Number(t.id), t]));

    // ------------------------------------------------------------------
    // The edit
    // ------------------------------------------------------------------

    /** The kinds of layers, from the top of the picture to right over the video, and their tracks' names. */
    const KINDS = E.KINDS = { text: 'Text', callout: 'Promo', sticker: 'Stickers', shape: 'Shapes', fx: 'Effects', filter: 'Filters', frame: 'Frames', deck: 'Decks', pic: 'Pictures', blur: 'Blur' };
    const ORDER = Object.keys(KINDS);
    /** A filter layer: an effect layer with a filter (a look or a filter file) and no effects. */
    const isFilter = E.isFilter = (item) => item.type === 'fx' && !Object.keys(item.fx || {}).some((k) => R.FX[k] && Number(item.fx[k]) > 0)
        && !!((item.look && item.look !== 'none' && R.LOOKS[item.look]) || (item.lut && item.lut.id));
    const kindOf = E.kindOf = (item) => (item.type === 'video' || item.type === 'image' ? 'pic' : isFilter(item) ? 'filter' : KINDS[item.type] ? item.type : 'audio');

    E.blank = function (w, h, fps) {
        return {
            version: 1, width: w || 1920, height: h || 1080, fps: fps || 30, background: '#000000', masterVolume: 1, link: true, markers: [],
            themeId: C.themes[0] ? C.themes[0].id : null,
            tracks: [{ id: 't_main', type: 'main', name: 'Main video', items: [] }],
        };
    };

    E.main = () => st.p.tracks.find((t) => t.type === 'main');
    E.find = function (id) {
        for (const track of st.p.tracks) {
            const item = track.items.find((i) => i.id === id);
            if (item) return { item, track };
        }
        return null;
    };
    E.selected = () => (st.sel ? E.find(st.sel) : null);
    /** Every selected item: [{ item, track }]. */
    E.picked = () => [st.sel, ...st.also].filter(Boolean).map(E.find).filter(Boolean);
    E.media = (item) => (item && item.mediaId ? M.items.get(item.mediaId) : null);

    const mainEnd = E.mainEnd = () => {
        const list = E.main().items;
        return list.length ? R.end(list[list.length - 1]) : 0;
    };
    /** How long the video is: its main clips and the layers over them; sounds do not make it longer. */
    E.length = function () {
        let end = mainEnd(), sound = 0;
        for (const track of st.p.tracks) {
            if (track.type === 'main') continue;
            for (const item of track.items) {
                if (track.type === 'audio') sound = Math.max(sound, R.end(item));
                else if (!track.hidden && !item.whole) end = Math.max(end, R.end(item));
            }
        }
        return end > 0 ? end : sound;
    };

    /** Do the main clips close up when one goes or gets shorter (the default), or keep their places? */
    const closing = E.closing = () => !st.p || st.p.closeGaps !== false;

    /**
     * The main clips one after another. With gaps kept, each keeps its place
     * unless the one before reaches into it (then it is pushed along); a
     * transition is only where two clips meet.
     */
    function pack() {
        const list = E.main().items, close = closing();
        let t = 0;
        for (const item of list) {
            if (close || !(item.start > t + 0.01)) item.start = t;
            else delete item.trans;
            t = R.end(item);
        }
        if (list[0]) delete list[0].trans;
    }

    /**
     * Where a clip put into the main video at place i starts: right after the
     * one before it. With gaps kept, at `at` when that is in the gap there (in
     * the next clip: where that one starts; it is pushed along).
     */
    function slot(i, at) {
        const list = E.main().items, lo = i > 0 ? R.end(list[i - 1]) : 0;
        if (closing() || at === undefined || !(at > lo)) return lo;
        return i < list.length ? Math.min(at, list[i].start) : at;
    }

    /** Things that last as long as the video (music, a frame, an effect on everything) end with it. */
    function stretchWhole() {
        const end = E.length();
        if (!(end > 0)) return;
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (!item.whole) continue;
                let len = Math.max(MIN, end - item.start);
                if (item.type === 'audio') {
                    const m = E.media(item);
                    if (m && m.duration) len = Math.min(len, (m.duration - item.in) / (item.speed || 1));
                }
                item.out = item.in + len * (item.speed || 1);
            }
        }
    }

    const rootOf = (item) => item.root || item.id;
    const sameMain = (a, b) => a.length === b.length && a.every((x, i) => x.id === b[i].id && x.in === b[i].in && x.out === b[i].out && (x.speed || 1) === (b[i].speed || 1));

    /**
     * Where the moment T of the old main clips is among the new ones. With
     * gaps kept (free), a moment that is in no clip any more, in a gap or after
     * the end stays where it is.
     */
    function moved(old, now, T, free) {
        const last = old[old.length - 1];
        if (!last || !now.length) return T;
        const end = R.end(now[now.length - 1]);
        if (T >= R.end(last) - 1e-6) return free ? T : Math.max(0, T - R.end(last) + end);
        const i = old.findIndex((x) => T >= x.start - 1e-6 && T < R.end(x) - 1e-6);
        if (i < 0) return T;
        const a = old[i], speed = a.speed || 1;
        if (a.type === 'image') {
            const b = now.find((x) => x.id === a.id);
            if (b) return b.start + Math.min(T - a.start, Math.max(0, R.len(b) - 0.05));
        } else {
            const s = a.in + (T - a.start) * speed;
            const family = now.filter((x) => rootOf(x) === rootOf(a) && x.mediaId === a.mediaId);
            const b = family.filter((x) => s >= x.in - 1e-6 && s < x.out - 1e-6).sort((x) => (x.id === a.id ? -1 : 1))[0];
            if (b) return b.start + (s - b.in) / (b.speed || 1);
            if (free) return T;
            // that moment was cut out: to where the video goes on after it
            const next = family.filter((x) => x.in >= s).sort((x, y) => x.in - y.in)[0];
            if (next) return next.start;
        }
        if (free) return T;
        for (let k = i + 1; k < old.length; k++) {
            const b = now.find((x) => x.id === old[k].id);
            if (b) return b.start;
        }
        return Math.max(0, Math.min(T, end - 0.5));
    }

    /** After a change to the main clips: layers and sounds go along with the moment they were on. */
    function follow(before) {
        if (st.p.link === false) return;
        const old = (before.tracks.find((t) => t.type === 'main') || { items: [] }).items, now = E.main().items;
        if (sameMain(old, now) && old.every((x, i) => x.start === now[i].start)) return;
        const free = !closing() && before.closeGaps === false;
        const was = new Map();
        before.tracks.forEach((t) => t.items.forEach((i) => was.set(i.id, i.start)));
        for (const track of st.p.tracks) {
            if (track.type === 'main') continue;
            for (const item of track.items) {
                if (item.whole || item.role === 'music' || was.get(item.id) !== item.start) continue;
                item.start = moved(old, now, item.start, free);
            }
        }
        for (const mark of st.p.markers || []) mark.t = moved(old, now, mark.t, free);
    }

    // ------------------------------------------------------------------
    // Changes and undo
    // ------------------------------------------------------------------

    /** Effect layers made for a clip that is gone go too. */
    function dropOrphans() {
        const refs = new Set();
        for (const t of st.p.tracks) for (const i of t.items) if (i.type !== 'fx') (refs.add(i.id), i.root && refs.add(i.root));
        const lost = (i) => i.type === 'fx' && i.on && !refs.has(i.on);
        for (const t of st.p.tracks) if (t.items.some(lost)) t.items = t.items.filter((i) => !lost(i));
    }

    /** The effect layers made for a clip (any of its parts). */
    E.fxOf = function (item) {
        const ref = rootOf(item), out = [];
        for (const t of st.p.tracks) for (const i of t.items) if (i.type === 'fx' && i.on && (i.on === ref || i.on === item.id)) out.push(i);
        return out;
    };
    E.rootOf = rootOf;
    /** The effect and filter layers made for a clip that lie over it. */
    E.fxOver = (item) => E.fxOf(item).filter((l) => l.start < R.end(item) - 1e-3 && R.end(l) > item.start + 1e-3);
    /** Takes an effect layer off the timeline (inside a change); the clip it was for is selected instead of it. */
    E.dropLayer = function (layer) {
        const f = E.find(layer.id);
        if (!f) return;
        if (st.sel === layer.id) {
            const c = E.fxClip(layer);
            st.sel = c ? c.item.id : null;
        }
        f.track.items.splice(f.track.items.indexOf(layer), 1);
    };
    /** The clip an effect layer was made for (the part of it under the layer, when it was cut), or null. */
    E.fxClip = function (layer) {
        if (!layer || !layer.on) return null;
        let first = null;
        for (const t of st.p.tracks) {
            for (const i of t.items) {
                if (i.type === 'fx' || (i.id !== layer.on && i.root !== layer.on)) continue;
                if (i.start < R.end(layer) && R.end(i) > layer.start) return { item: i, track: t };
                first = first || { item: i, track: t };
            }
        }
        return first;
    };
    /** The main clip under the start of a layer, or null. */
    E.clipUnder = (layer) => {
        const item = E.main().items.find((i) => R.isActive(i, layer.start + 0.01));
        return item ? { item, track: E.main() } : null;
    };
    /** Has an effect layer nothing left to change? */
    E.fxEmpty = (item) => !Object.keys(item.fx || {}).some((k) => R.FX[k] && Number(item.fx[k]) > 0) && !(item.look && item.look !== 'none' && R.LOOKS[item.look])
        && !(item.lut && item.lut.id) && !Object.values(item.adj || {}).some((v) => Number(v)) && !(Number((item.filters || {}).blur) > 0);

    let pending = null;
    /** Before a change (once per gesture). */
    E.begin = function () {
        if (pending === null) pending = JSON.stringify(st.p);
    };
    /**
     * After it: the undo step, the players, the picture, the panels.
     * opts: { linked: the layers were already moved, inspector: false (it is being typed in) }.
     */
    E.commit = function (opts) {
        opts = opts || {};
        pack();
        if (pending !== null) {
            const before = JSON.parse(pending);
            if (!opts.linked) follow(before);
            stretchWhole();
            dropOrphans();
            // a layer with nothing left on it goes
            st.p.tracks = st.p.tracks.filter((t) => t.type === 'main' || t.items.length);
            if (pending !== JSON.stringify(st.p)) {
                st.undo.push(pending);
                if (st.undo.length > 150) st.undo.shift();
                st.redo = [];
                dirty();
            }
            pending = null;
        }
        after(opts);
    };
    /** Gives a gesture up: everything as before it. */
    E.cancel = function () {
        if (pending === null) return;
        st.p = JSON.parse(pending);
        pending = null;
        after({});
    };
    E.change = function (fn, opts) {
        E.begin();
        fn();
        E.commit(opts);
    };

    function after(opts) {
        if (st.sel && !E.find(st.sel)) st.sel = null;
        for (const id of st.also) if (!E.find(id)) st.also.delete(id);
        const end = E.length();
        if (st.time > end) st.time = end;
        if (st.range) {
            st.range = st.range.a < end - 0.05 ? { a: st.range.a, b: Math.min(st.range.b, end) } : null;
        }
        E.talk = A.talk(st.p);
        E.sync();
        E.redraw();
        ui.timeline();
        if (opts.inspector !== false) ui.inspector();
        ui.top();
        ui.transport();
        ui.range();
    }
    E.refresh = () => after({});

    function step(from, to) {
        if (!from.length) return;
        if (pending !== null) E.commit();
        to.push(JSON.stringify(st.p));
        st.p = JSON.parse(from.pop());
        dirty();
        after({});
    }
    E.undo = () => step(st.undo, st.redo);
    E.redo = () => step(st.redo, st.undo);

    // ------------------------------------------------------------------
    // Keeping the edit in this browser
    // ------------------------------------------------------------------

    let saveTimer = null;
    function dirty() {
        st.dirty = true;
        ui.saved('changed');
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => E.save(), 1200);
    }
    E.dirty = dirty;

    E.usedMedia = () => {
        const ids = new Set();
        st.p.tracks.forEach((t) => t.items.forEach((i) => {
            if (i.mediaId) ids.add(i.mediaId);
            // a promo card's own picture (a logo, a face)
            if (i.callout && i.callout.pic) ids.add(i.callout.pic);
        }));
        return ids;
    };

    let lastThumb = null;
    E.save = async function () {
        clearTimeout(saveTimer);
        if (!st.id || !st.p) return;
        try {
            if (canvas && E.length() > 0 && !st.playing) lastThumb = Studio.snapshot(canvas, canvas.width, canvas.height, 360) || lastThumb;
        } catch (e) { /* no picture of it then */ }
        const json = JSON.stringify(st.p);
        try {
            await Studio.Store.put('projects', st.id, {
                id: st.id, name: st.name, updated: Date.now(), seconds: E.length(), thumb: lastThumb, width: st.p.width, height: st.p.height,
                recordingId: st.recordingId, media: Array.from(M.items.keys()), json,
            });
            if (JSON.stringify(st.p) === json) st.dirty = false;
            ui.saved('saved');
        } catch (e) {
            ui.saved('error', e);
        }
    };

    /** Starts a new edit, or opens a kept one ({ id, name, recordingId, json }). */
    E.open = function (row) {
        E.pause();
        dropPlayers();
        st.id = row.id || Studio.uid('p');
        st.name = row.name || 'My video';
        st.recordingId = row.recordingId || null;
        st.p = row.json ? JSON.parse(row.json) : row.project || E.blank();
        st.p.markers = st.p.markers || [];
        if (!st.p.tracks.some((t) => t.type === 'main')) st.p.tracks.push(E.blank().tracks[0]);
        st.undo = [];
        st.redo = [];
        st.sel = null;
        st.also.clear();
        st.range = null;
        st.time = 0;
        st.dirty = false;
        lastThumb = row.thumb || null;
        pack();
        E.fitStage();
        after({});
        E.fontsReady();
        if (E.fitTimeline) setTimeout(() => E.fitTimeline(), 30);
    };

    // ------------------------------------------------------------------
    // Fonts and logos
    // ------------------------------------------------------------------

    const logos = new Map();
    E.theme = (id) => E.themes.get(Number(id)) || E.themes.get(Number(st.p && st.p.themeId)) || C.themes[0];
    E.logo = function (theme) {
        if (!theme || !theme.logoUrl || !theme.style || !theme.style.showLogo) return null;
        if (!logos.has(theme.id)) {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => E.redraw();
            img.src = theme.logoUrl;
            logos.set(theme.id, img);
        }
        const img = logos.get(theme.id);
        return img.complete && img.naturalWidth ? img : null;
    };

    const fontLoads = new Map();
    /** Loads a font by its family name (the page lists them; the browser fetches one when it is first used). */
    E.loadFont = function (family) {
        if (!fontLoads.has(family)) {
            const load = Promise.all([400, 700, 800].map((w) => document.fonts.load(R.font(w, 40, family)).catch(() => null))).then(() => {
                if (R.clearInk) R.clearInk();
                E.redraw();
            });
            fontLoads.set(family, load);
        }
        return fontLoads.get(family);
    };
    E.fontsReady = function () {
        const wanted = new Set(['Poppins']);
        const theme = (id) => {
            const t = E.theme(id);
            if (t) wanted.add(t.headingFont).add(t.bodyFont);
        };
        theme(st.p.themeId);
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (item.type === 'text') {
                    theme(item.text.themeId);
                    if (item.text.font) wanted.add(item.text.font);
                } else if (item.type === 'shape' && item.shape && item.shape.font) {
                    wanted.add(item.shape.font);
                } else if (item.type === 'callout' && R.callouts) {
                    R.callouts.fonts(item.callout).forEach((f) => wanted.add(f));
                }
            }
        }
        const loads = Array.from(wanted).filter(Boolean).map(E.loadFont);
        // a Free plan's "Made with LemonJuice" mark, drawn over the picture (R.drawMeetlyMark)
        if (C.watermark && R.markFontReady) loads.push(R.markFontReady().then(() => E.redraw()));
        if (R.BAYBAYIN_FONT) loads.push(document.fonts.load('400 40px "' + R.BAYBAYIN_FONT + '"', 'ᜀᜁᜂ').catch(() => null));
        return Promise.all(loads);
    };
    /** What a finished video needs beside the clips: the fonts and logos of its texts. */
    E.assetsReady = async function () {
        await E.fontsReady();
        await Promise.all(Array.from(logos.values()).map((img) => img.decode().catch(() => null)));
        for (const track of st.p.tracks) for (const item of track.items) if (item.type === 'text') E.logo(E.theme(item.text.themeId));
        await Promise.all(Array.from(logos.values()).map((img) => img.decode().catch(() => null)));
    };

    // ------------------------------------------------------------------
    // Playing
    // ------------------------------------------------------------------

    const players = E.players = new Map();
    let actx = null, master = null, sfxOut = null;

    E.audioCtx = function () {
        if (!actx) {
            actx = new (window.AudioContext || window.webkitAudioContext)({ latencyHint: 'interactive' });
            master = actx.createGain();
            master.connect(A.limiter(actx, actx.destination));
            sfxOut = master;
        }
        return actx;
    };

    function makePlayer(item) {
        const el = document.createElement(item.type === 'video' ? 'video' : 'audio');
        el.preload = 'auto';
        el.playsInline = true;
        el.disableRemotePlayback = true;
        const p = { el, media: item.mediaId, later: null, style: null, nodes: [] };
        el.addEventListener('seeked', () => {
            if (p.later !== null) {
                const t = p.later;
                p.later = null;
                el.currentTime = t;
            }
            E.redraw();
        });
        el.addEventListener('loadeddata', () => {
            E.sync();
            E.redraw();
        });
        try {
            el.src = M.url(item.mediaId);
            const ctx = E.audioCtx();
            p.src = ctx.createMediaElementSource(el);
            p.gain = ctx.createGain();
            p.gain.gain.value = 0;
            p.gain.connect(master);
        } catch (e) {
            el.muted = true;
        }
        return p;
    }
    function dropPlayer(id) {
        const p = players.get(id);
        if (!p) return;
        players.delete(id);
        p.el.pause();
        p.el.removeAttribute('src');
        p.el.load();
        try {
            if (p.src) p.src.disconnect();
            p.nodes.forEach((n) => n.disconnect());
            if (p.gain) p.gain.disconnect();
        } catch (e) { /* taken apart already */ }
    }
    const dropPlayers = E.dropPlayers = () => Array.from(players.keys()).forEach(dropPlayer);

    /** The style a clip's sound goes through in the preview. */
    function dress(p, item) {
        const want = item.voice || 'none';
        if (!p.src || p.style === want) return;
        try {
            p.src.disconnect();
            p.nodes.forEach((n) => n.disconnect());
        } catch (e) { /* first time */ }
        p.nodes = A.chain(actx, want, p.src, p.gain);
        p.style = want;
    }

    const goesOn = (a, b) => !!a && !!b && a.type === 'video' && b.type === 'video' && a.mediaId === b.mediaId && Math.abs(a.out - b.in) < 0.02 && (a.speed || 1) === (b.speed || 1) && Math.abs(R.end(a) - b.start) < 0.02;

    /**
     * Players for the clips on the screen now and those coming next; the rest
     * are closed (a two-hour meeting cut into 300 clips plays with a handful).
     */
    E.sync = function () {
        if (!st.p) return;
        const t = st.time, playing = st.playing;
        const want = new Map();
        for (const track of st.p.tracks) {
            const list = track.items;
            for (let i = 0; i < list.length; i++) {
                const item = list[i];
                if ((item.type !== 'video' && item.type !== 'audio') || !M.has(item.mediaId)) continue;
                const end = R.end(item), tail = track.type === 'main' ? R.tailOf(st.p, item) : 0;
                const active = R.isActive(item, t);
                const under = !active && tail > 0 && t >= end - 1e-6 && t < end + tail;
                const soon = item.start > t && item.start - t < (playing ? 5 : 1.5);
                if (!active && !under && !soon) continue;
                const prev = list[i - 1];
                // the next part of the same take: the player that is playing it already goes on
                if (track.type === 'main' && goesOn(prev, item) && !(item.trans && item.trans.type && item.trans.type !== 'none')) {
                    if (soon) continue;
                    if (active && !players.has(item.id) && players.has(prev.id) && !want.has(prev.id)) {
                        players.set(item.id, players.get(prev.id));
                        players.delete(prev.id);
                    }
                }
                want.set(item.id, { item, track, active, under, soon });
            }
        }
        for (const id of Array.from(players.keys())) {
            if (!want.has(id)) {
                // the one just played stays for a moment: stepping back over a cut is common
                const f = E.find(id);
                if (!f || Math.abs(R.end(f.item) - t) > 2 || players.size > 8) dropPlayer(id);
                else quiet(players.get(id));
            }
        }
        for (const [id, w] of want) {
            const { item, track } = w;
            let p = players.get(id);
            if (p && p.media !== item.mediaId) {
                dropPlayer(id);
                p = null;
            }
            if (!p) {
                if (w.soon && players.size > 10) continue;
                p = makePlayer(item);
                players.set(id, p);
            }
            const el = p.el, speed = item.speed || 1;
            if ('preservesPitch' in el) el.preservesPitch = item.pitch !== 'shift';
            dress(p, item);
            if (w.soon) {
                quiet(p);
                if (Math.abs(el.currentTime - item.in) > 0.05 && !el.seeking && el.readyState >= 1) el.currentTime = item.in;
                continue;
            }
            let src = item.in + (t - item.start) * speed;
            if (el.duration > 0 && Number.isFinite(el.duration)) src = Math.min(src, el.duration - 0.03);
            const held = w.under && Number.isFinite(el.duration) && src >= el.duration - 0.06;
            if (playing && !held) {
                if (el.playbackRate !== speed) el.playbackRate = clamp(speed, 0.0625, 16);
                if (el.paused) {
                    if (Math.abs(el.currentTime - src) > 0.04) el.currentTime = src;
                    el.play().catch(() => null);
                } else if (!el.seeking && Math.abs(el.currentTime - src) > 0.35) {
                    el.currentTime = src;
                }
            } else {
                if (!el.paused) el.pause();
                if (Math.abs(el.currentTime - src) > 0.012) {
                    if (el.seeking) p.later = src;
                    else el.currentTime = src;
                }
            }
            if (p.gain && actx) {
                const g = playing && w.active ? A.gainAt(item, track, t, E.talk) : 0;
                p.gain.gain.setTargetAtTime(g, actx.currentTime, 0.012);
            }
        }
        // E.hush: the video plays without being heard (a voice being recorded over it, studio-voice.js)
        if (master && actx) master.gain.setTargetAtTime(E.hush ? 0 : st.p.masterVolume === undefined ? 1 : Number(st.p.masterVolume), actx.currentTime, 0.02);
    };
    function quiet(p) {
        if (!p.el.paused) p.el.pause();
        if (p.gain && actx) p.gain.gain.setTargetAtTime(0, actx.currentTime, 0.01);
    }

    const sfxBuffers = new Map();
    E.playSfx = function (name, vol) {
        const ctx = E.audioCtx();
        if (ctx.state === 'suspended') ctx.resume();
        if (!sfxBuffers.has(name)) sfxBuffers.set(name, Studio.sfxBuffer(ctx, name));
        const buf = sfxBuffers.get(name);
        if (!buf) return;
        const src = ctx.createBufferSource(), g = ctx.createGain();
        src.buffer = buf;
        g.gain.value = vol === undefined ? 0.9 : vol;
        src.connect(g);
        g.connect(sfxOut);
        src.start();
    };
    let heard = 0;
    function fire(from, to) {
        for (const e of A.effects(st.p)) if (e.at >= from && e.at < to) E.playSfx(e.name, e.vol);
    }

    let fromNow = 0, fromTime = 0, waited = 0;
    E.play = function (until) {
        if (st.playing || !(E.length() > 0)) return;
        const ctx = E.audioCtx();
        if (ctx.state === 'suspended') ctx.resume();
        if (st.time >= E.length() - 0.05) st.time = 0;
        st.playing = true;
        st.until = until || null;
        fromNow = performance.now();
        fromTime = st.time;
        waited = 0;
        fire(st.time - 0.001, st.time + 0.001);
        heard = st.time + 0.001;
        E.sync();
        ui.transport();
    };
    E.pause = function () {
        if (!st.playing) return;
        st.playing = false;
        st.until = null;
        E.sync();
        ui.transport();
    };
    E.toggle = () => (st.playing ? E.pause() : E.play());

    E.seek = function (t, keep) {
        st.time = clamp(t, 0, E.length());
        if (st.playing && keep) {
            fromNow = performance.now();
            fromTime = heard = st.time;
        } else if (st.playing) {
            st.playing = false;
        }
        E.sync();
        E.redraw();
        ui.playhead();
        ui.transport();
        if (!st.playing && E.selected() && E.selected().item.keys) ui.inspector(true);
    };
    E.step = (frames) => E.seek(Math.round(st.time * st.p.fps + frames) / st.p.fps);

    /** To the next (1) or last (-1) cut, layer edge or marker. */
    E.jump = function (dir) {
        const pts = [0, E.length()];
        st.p.tracks.forEach((t) => t.type !== 'audio' && t.items.forEach((i) => pts.push(i.start, R.end(i))));
        (st.p.markers || []).forEach((m) => pts.push(m.t));
        const next = pts.filter((x) => (dir > 0 ? x > st.time + 0.02 : x < st.time - 0.02)).sort((a, b) => (a - b) * dir)[0];
        if (next !== undefined) E.seek(next);
    };

    // ------------------------------------------------------------------
    // The picture
    // ------------------------------------------------------------------

    let canvas = null, ctx2d = null, need = true;
    E.bounds = new Map();
    E.redraw = () => (need = true);
    E.canvas = () => canvas;
    // a Free plan's "Made with LemonJuice" mark: its font from the page's start, drawn again once it is there
    if (C.watermark && R.markFontReady) R.markFontReady().then(() => E.redraw());

    const view = {
        getSource(item) {
            if (item.type !== 'video') return M.has(item.mediaId) ? M.pictureAt(item.mediaId, view.t - item.start) : null;
            const p = players.get(item.id);
            if (p && p.el.readyState >= 2 && p.el.videoWidth) return { el: p.el, w: p.el.videoWidth, h: p.el.videoHeight };
            // while it opens: its small picture from the timeline instead of black
            const c = M.has(item.mediaId) ? M.shot(item.mediaId, item.in + (view.t - item.start) * (item.speed || 1), 1) : null;
            return c ? { el: c, w: c.width, h: c.height } : null;
        },
        theme: (id) => E.theme(id),
        logo: (t) => E.logo(t),
        bounds: E.bounds,
        t: 0,
    };

    function draw() {
        if (!st.p) return;
        if (canvas.width !== st.p.width || canvas.height !== st.p.height) {
            canvas.width = st.p.width;
            canvas.height = st.p.height;
            E.fitStage();
        }
        view.t = st.time;
        // right at the end the last picture stays
        const at = Math.min(st.time, Math.max(0, E.length() - 0.001));
        const crop = cropView();
        try {
            R.renderFrame(ctx2d, E.before ? E.before(st.p) : st.p, at, view);
        } finally {
            if (crop) crop.restore();
        }
        cropNow = crop ? crop.g : null;
        if (crop) {
            cropShade(ctx2d, crop.g);
            E.bounds.set(cropId, crop.g.kept);
        }
        // a Free plan's saved videos carry it: it is seen before saving too
        if (C.watermark) R.drawMeetlyMark(ctx2d, st.p.width, st.p.height);
        E.renderHandles();
    }
    E.drawNow = draw;

    // ------------------------------------------------------------------
    // Cropping a picture on the picture: all of it shows, dimmed outside the
    // part that is kept. On a layer, pulling an edge cuts that side away and
    // what is left stays where it was; dragging inside moves the picture
    // behind the cut. A clip of the main video shows whole in the middle of
    // the frame, and dragging inside moves the part kept; when done, that part
    // fills the frame (or shows whole, as its Fit says). item.crop keeps it
    // (fractions cut from each side).
    // ------------------------------------------------------------------

    let cropId = null, cropNow = null;
    E.cropping = () => cropId;
    /** How much of the frame a main clip's whole picture takes while it is cropped (room around it for the edges). */
    const MAIN_CROP_VIEW = 0.86;
    /** A video or photo, on a layer or in the main video, on a row that can be changed. */
    const croppable = (f) => !!(f && (f.item.box || f.track.type === 'main') && (f.item.type === 'video' || f.item.type === 'image') && !f.track.locked && !f.track.hidden
        // a reframed clip is cropped box by box instead (studio-autoframe.js)
        && !(f.track.type === 'main' && f.item.reframe));
    E.canCrop = croppable;
    const sourceOf = (item) => {
        const m = E.media(item), src = view.getSource(item);
        return src && src.w && src.h ? src : m && m.width && m.height ? { w: m.width, h: m.height } : null;
    };

    /** What is kept, as it is seen (a mirrored picture is cut mirrored too): fractions { x, y, w, h } of the whole picture. */
    function shownCrop(item) {
        const c = R.cropOf(item) || { x: 0, y: 0, w: 1, h: 1 };
        return { x: item.flipX ? 1 - c.x - c.w : c.x, y: item.flipY ? 1 - c.y - c.h : c.y, w: c.w, h: c.h };
    }

    /** At the playhead, in pixels of the video: the part kept, and the whole picture it is cut from. */
    function cropGeo(item) {
        const W = st.p.width, H = st.p.height, pose = E.poseNow(item), src = sourceOf(item);
        if (!src || pose.h > 0) return null;
        const c = shownCrop(item), aspect = src.h / src.w;
        if (!item.box) {
            // a clip of the main video: its whole picture in the middle of the frame, unturned
            const FW = Math.min(W, H / aspect) * MAIN_CROP_VIEW, FH = FW * aspect;
            return {
                main: true, pose, c, aspect, FW, FH, rot: 0,
                kept: { cx: W / 2 + (c.x + c.w / 2 - 0.5) * FW, cy: H / 2 + (c.y + c.h / 2 - 0.5) * FH, w: c.w * FW, h: c.h * FH, rot: 0 },
                whole: { cx: W / 2, cy: H / 2, w: FW, h: FH, rot: 0 },
            };
        }
        const w = pose.w * W, FW = w / c.w, FH = FW * aspect;
        const rot = pose.rot || 0, rad = (rot * Math.PI) / 180, cx = pose.x * W, cy = pose.y * H;
        const lx = (0.5 - c.x - c.w / 2) * FW, ly = (0.5 - c.y - c.h / 2) * FH;
        return {
            pose, c, aspect, FW, FH, rot,
            kept: { cx, cy, w, h: c.h * FH, rot },
            whole: { cx: cx + lx * Math.cos(rad) - ly * Math.sin(rad), cy: cy + lx * Math.sin(rad) + ly * Math.cos(rad), w: FW, h: FH, rot },
        };
    }

    /** The box (x, y, w) that keeps the picture where it is while the part kept goes from c0 to c1. */
    function refit(p, c0, c1, aspect) {
        const W = st.p.width, H = st.p.height, FW = (p.w * W) / c0.w, FH = FW * aspect;
        const rad = ((p.rot || 0) * Math.PI) / 180, cos = Math.cos(rad), sin = Math.sin(rad);
        const dx = (c1.x + c1.w / 2 - c0.x - c0.w / 2) * FW, dy = (c1.y + c1.h / 2 - c0.y - c0.h / 2) * FH;
        return { x: p.x + (dx * cos - dy * sin) / W, y: p.y + (dx * sin + dy * cos) / H, w: (c1.w * FW) / W };
    }

    /**
     * Keeps c (as it is seen). The box and every keyframe follow, so the
     * picture stays put; slide: the box stays and the picture moves behind it.
     * was: { box, keys, c, aspect } from before the change.
     */
    function setCrop(item, c, was, slide) {
        const x = item.flipX ? 1 - c.x - c.w : c.x, y = item.flipY ? 1 - c.y - c.h : c.y;
        const sides = { l: x, t: y, r: 1 - x - c.w, b: 1 - y - c.h };
        for (const k in sides) sides[k] = sides[k] < 0.0005 ? 0 : Math.min(0.95, sides[k]);
        if (sides.l || sides.t || sides.r || sides.b) item.crop = sides;
        else delete item.crop;
        // a main clip has no box: what is kept fills the frame
        if (slide || !item.box) return;
        Object.assign(item.box, refit(was.box, was.c, c, was.aspect));
        (item.keys || []).forEach((k, i) => {
            const k0 = was.keys[i];
            if (!k0) return;
            const fit = refit(Object.assign({}, was.box, k0), was.c, c, was.aspect);
            for (const f of ['x', 'y', 'w']) if (f in k0) k[f] = fit[f];
        });
    }
    const cropWas = (item, g) => ({ box: Object.assign({}, item.box), keys: (item.keys || []).map((k) => Object.assign({}, k)), c: g.c, aspect: g.aspect });

    /** A picture cut to fill a box of another shape (box.h): that cut becomes its crop, and the box takes the picture's shape again. */
    function foldShape(item) {
        const pose = E.poseNow(item), src = sourceOf(item);
        if (!(pose.h > 0) || !src) return;
        const c = R.cropOf(item) || { x: 0, y: 0, w: 1, h: 1 }, k = Object.assign({}, c);
        const box = (pose.w * st.p.width) / (pose.h * st.p.height), own = (src.w * c.w) / (src.h * c.h);
        if (own > box) {
            k.w = (c.w * box) / own;
            k.x = c.x + (c.w - k.w) / 2;
        } else {
            k.h = (c.h * own) / box;
            k.y = c.y + (c.h - k.h) / 2;
        }
        item.crop = { l: k.x, t: k.y, r: Math.max(0, 1 - k.x - k.w), b: Math.max(0, 1 - k.y - k.h) };
        delete item.box.h;
        (item.keys || []).forEach((key) => delete key.h);
    }

    /** main: a clip of the main video, where dragging inside moves the part kept. */
    function cropBar(on, main) {
        const bar = document.getElementById('edCropBar'), say = bar && bar.querySelector('[data-cropsay]');
        if (bar) bar.hidden = !on;
        if (say && on) say.textContent = 'Drag the edges to cut parts away. Drag inside to move ' + (main ? 'the part you keep.' : 'the picture.');
        document.getElementById('edBox').classList.toggle('is-cropping', on);
    }

    /** Crop the selected picture on the picture (until Done, Enter or Esc, or a click outside it). */
    E.cropStart = function () {
        const f = E.selected();
        if (!croppable(f)) return;
        if (st.playing) E.pause();
        const item = f.item;
        if (!R.isActive(item, st.time)) E.seek(item.start + Math.min(0.5, R.len(item) / 2));
        if (E.poseNow(item).h > 0) E.change(() => foldShape(item));
        cropId = item.id;
        cropBar(true, f.track.type === 'main');
        E.redraw();
        ui.inspector();
    };
    E.cropDone = function () {
        if (!cropId) return;
        cropId = null;
        cropNow = null;
        cropBar(false);
        E.redraw();
        ui.inspector();
    };
    /** All of the picture again, where it is now. */
    E.cropWhole = function () {
        const f = cropId && E.find(cropId), g = f && cropGeo(f.item);
        if (g) E.change(() => setCrop(f.item, { x: 0, y: 0, w: 1, h: 1 }, cropWas(f.item, g)));
    };

    const CROP_OFF = ['crop', 'box', 'keys', 'opacity', 'mask', 'radius', 'border', 'shadow', 'enter', 'exit', 'loop', 'motion'];
    const CROP_OFF_MAIN = ['crop', 'keys', 'opacity', 'fit', 'zoom', 'panX', 'panY', 'rot', 'trans', 'enter', 'exit', 'loop', 'motion'];
    /** While cropping: the picture is drawn whole, as a plain picture, and put back right after. */
    function cropView() {
        if (!cropId) return null;
        const f = E.find(cropId);
        const fits = f && st.sel === cropId && !st.also.size && croppable(f) && !st.playing && !E.before && R.isActive(f.item, Math.min(st.time, E.length() - 0.001));
        const g = fits ? cropGeo(f.item) : null;
        if (!g) {
            cropId = null;
            cropBar(false);
            setTimeout(() => ui.inspector(), 0);
            return null;
        }
        const item = f.item, had = {}, off = g.main ? CROP_OFF_MAIN : CROP_OFF;
        for (const k of off) if (Object.prototype.hasOwnProperty.call(item, k)) had[k] = item[k];
        off.forEach((k) => delete item[k]);
        // a main clip: all of it, smaller than the frame, without its turn, zoom or the transition into it
        if (g.main) Object.assign(item, { fit: 'contain', zoom: MAIN_CROP_VIEW });
        else item.box = { x: g.whole.cx / st.p.width, y: g.whole.cy / st.p.height, w: g.FW / st.p.width, rot: g.rot };
        item.opacity = Math.max(0.5, g.pose.opacity);
        return {
            g,
            restore() {
                off.forEach((k) => delete item[k]);
                Object.assign(item, had);
            },
        };
    }
    function cropShade(ctx, g) {
        const o = g.whole, c = g.c;
        ctx.save();
        ctx.translate(o.cx, o.cy);
        ctx.rotate((o.rot * Math.PI) / 180);
        ctx.beginPath();
        ctx.rect(-o.w / 2, -o.h / 2, o.w, o.h);
        ctx.rect(-o.w / 2 + c.x * o.w, -o.h / 2 + c.y * o.h, c.w * o.w, c.h * o.h);
        ctx.fillStyle = 'rgba(6, 7, 18, .62)';
        ctx.fill('evenodd');
        ctx.restore();
    }

    /** The edit without some of its items (to show "before", or to take a clean picture). */
    E.frame = function (canvasTo, t, project) {
        const old = view.bounds, was = view.t;
        view.bounds = null;
        view.t = t;
        R.renderFrame(canvasTo.getContext('2d'), project || st.p, t, view);
        view.bounds = old;
        view.t = was;
    };

    function loop(now) {
        if (st.playing) {
            const end = E.length();
            // a clip that is still opening is waited for (3 s at most), so nothing is skipped
            const main = E.main().items.find((i) => R.isActive(i, st.time));
            const p = main && main.type === 'video' ? players.get(main.id) : null;
            if (p && (p.el.readyState < 3 || p.el.seeking) && waited < 3000 && !p.el.ended) {
                waited += now - fromNow > 0 ? Math.min(100, now - fromNow) : 0;
                fromNow = Math.max(fromNow, now);
                fromTime = st.time;
            } else {
                waited = 0;
                if (p && !p.el.paused && !p.el.seeking) {
                    // the clip's own clock leads: no jumps when the two drift apart
                    const own = main.start + (p.el.currentTime - main.in) / (main.speed || 1);
                    const mine = fromTime + (now - fromNow) / 1000;
                    if (Math.abs(own - mine) < 0.35) fromTime += (own - mine) * 0.08;
                }
            }
            const t = Math.max(st.time, fromTime + (now - fromNow) / 1000);
            const stop = st.until !== null && st.until !== undefined ? Math.min(end, st.until) : end;
            if (t >= stop) {
                st.time = stop;
                E.pause();
            } else {
                st.time = t;
                if (t > heard) {
                    fire(heard, t);
                    heard = t;
                }
                E.sync();
            }
            ui.playhead();
            ui.transport();
            need = true;
        }
        if (need) {
            need = false;
            draw();
        }
        requestAnimationFrame(loop);
    }

    E.fitStage = function () {
        const wrap = document.getElementById('edStage'), box = document.getElementById('edBox');
        if (!wrap || !box || !st.p) return;
        // a phone's picture comes nearer the edges: there is little room around it
        const pad = document.fullscreenElement === wrap ? 0 : wrap.clientWidth < 560 ? 6 : 18;
        const s = Math.min(Math.max(40, wrap.clientWidth - pad * 2) / st.p.width, Math.max(40, wrap.clientHeight - pad * 2) / st.p.height);
        box.style.width = Math.round(st.p.width * s) + 'px';
        box.style.height = Math.round(st.p.height * s) + 'px';
        E.scale = s;
        guideSig = '';
        E.renderHandles();
    };

    // ------------------------------------------------------------------
    // Guides: a grid, the middle, thirds and a safe area (on the screen only)
    // ------------------------------------------------------------------

    const G = E.guides = { grid: 0, centre: false, thirds: false, safe: false, snap: true };
    try {
        Object.assign(G, JSON.parse(localStorage.getItem('meetly.editor.guides') || '{}'));
    } catch (e) { /* the defaults */ }
    E.setGuide = function (key, value) {
        G[key] = value;
        try {
            localStorage.setItem('meetly.editor.guides', JSON.stringify(G));
        } catch (e) { /* for this visit only */ }
        guideSig = '';
        E.redraw();
    };

    let snapLines = null, guideSig = '';
    function extent(b) {
        const r = (b.rot || 0) * Math.PI / 180, c = Math.abs(Math.cos(r)), s = Math.abs(Math.sin(r));
        return { ex: (b.w * c + b.h * s) / 2, ey: (b.w * s + b.h * c) / 2 };
    }
    function snapTargets(except) {
        const W = st.p.width, H = st.p.height;
        const xs = [0, W / 2, W], ys = [0, H / 2, H];
        const cell = G.grid > 0 ? W / G.grid : 0;
        for (let x = cell; cell && x < W - 0.5; x += cell) xs.push(x);
        for (let y = cell; cell && y < H - 0.5; y += cell) ys.push(y);
        if (G.thirds) {
            xs.push(W / 3, (2 * W) / 3);
            ys.push(H / 3, (2 * H) / 3);
        }
        if (G.safe) {
            xs.push(W * 0.05, W * 0.95);
            ys.push(H * 0.05, H * 0.95);
        }
        E.bounds.forEach((b, id) => {
            if (b.main || except.has(id)) return;
            const { ex, ey } = extent(b);
            xs.push(b.cx - ex, b.cx, b.cx + ex);
            ys.push(b.cy - ey, b.cy, b.cy + ey);
        });
        return { xs, ys };
    }
    function nearest(points, targets, tol) {
        let best = null;
        for (const p of points) for (const t of targets) if (Math.abs(t - p) <= tol && (!best || Math.abs(t - p) < Math.abs(best.d))) best = { d: t - p, at: t };
        return best;
    }

    function drawGuides() {
        const c = document.getElementById('edGuides');
        if (!c) return;
        const s = E.scale || 1, W = st.p.width, H = st.p.height, dpr = window.devicePixelRatio || 1;
        const cw = Math.max(1, Math.round(W * s * dpr)), ch = Math.max(1, Math.round(H * s * dpr));
        const sig = [cw, ch, W, H, G.grid, G.centre, G.thirds, G.safe, JSON.stringify(snapLines)].join('|');
        if (sig === guideSig) return;
        guideSig = sig;
        c.width = cw;
        c.height = ch;
        const g = c.getContext('2d'), k = cw / W;
        const lines = (xs, ys, color, width, dash) => {
            g.setLineDash((dash || []).map((v) => v * dpr));
            for (const [col, lw] of [['rgba(0,0,0,.35)', width + 1.5], [color, width]]) {
                g.strokeStyle = col;
                g.lineWidth = lw * dpr;
                g.beginPath();
                xs.forEach((x) => (g.moveTo(Math.round(x * k) + 0.5, 0), g.lineTo(Math.round(x * k) + 0.5, ch)));
                ys.forEach((y) => (g.moveTo(0, Math.round(y * k) + 0.5), g.lineTo(cw, Math.round(y * k) + 0.5)));
                g.stroke();
            }
        };
        if (G.grid > 0) {
            const xs = [], ys = [], cell = W / G.grid;
            for (let x = cell; x < W - 0.5; x += cell) xs.push(x);
            for (let y = cell; y < H - 0.5; y += cell) ys.push(y);
            lines(xs, ys, 'rgba(255,255,255,.34)', 1);
        }
        if (G.thirds) lines([W / 3, (2 * W) / 3], [H / 3, (2 * H) / 3], 'rgba(255,207,92,.9)', 1, [6, 4]);
        if (G.centre) lines([W / 2], [H / 2], 'rgba(34,211,238,.95)', 1, [8, 5]);
        if (G.safe) {
            g.setLineDash([]);
            g.strokeStyle = 'rgba(255,255,255,.7)';
            g.lineWidth = dpr;
            g.strokeRect(cw * 0.05, ch * 0.05, cw * 0.9, ch * 0.9);
        }
        if (snapLines) lines(snapLines.x, snapLines.y, '#ff3ea5', 1.5);
    }
    function readout(text) {
        const el = document.getElementById('edRead');
        if (!el) return;
        el.hidden = !text;
        if (text) el.textContent = text;
    }
    /** For other things moved on the picture like layers (Auto reframe's boxes, studio-autoframe.js): snapping, its lines, the readout. */
    E.stageHelp = { targets: snapTargets, nearest, readout, lines: (l) => (snapLines = l) };

    // ------------------------------------------------------------------
    // Where things are: boxes, and keyframes that move them
    // ------------------------------------------------------------------

    E.normDeg = (d) => Math.round(((((Number(d) || 0) % 360) + 540) % 360 - 180) * 10) / 10;

    /** The box of a layer (or zoom, pan and turn of a main clip) as it is at the playhead. */
    E.poseNow = function (item) {
        const k = R.keyed(item, st.time);
        return item.box ? Object.assign({}, k.box, { opacity: k.opacity === undefined ? 1 : k.opacity })
            : { zoom: k.zoom || 1, panX: k.panX === undefined ? 0.5 : k.panX, panY: k.panY === undefined ? 0.5 : k.panY, rot: k.rot || 0, opacity: k.opacity === undefined ? 1 : k.opacity };
    };
    const localTime = (item) => clamp(st.time - item.start, 0, R.len(item));
    /** The keyframe at the playhead, or null. */
    E.keyHere = (item) => (item.keys || []).find((k) => Math.abs(k.t - localTime(item)) < 0.6 / st.p.fps) || null;

    /**
     * Sets some of them (inside a change). With keyframes the change goes into
     * the one at the playhead (a new one, when there is none there).
     */
    E.setPose = function (item, pose) {
        if (item.keys && item.keys.length) {
            let k = E.keyHere(item);
            if (!k) {
                k = Object.assign({ t: localTime(item) }, E.poseNow(item));
                item.keys.push(k);
                item.keys.sort((a, b) => a.t - b.t);
            }
            Object.assign(k, pose);
            return;
        }
        for (const key in pose) {
            if (item.box && key !== 'opacity') item.box[key] = pose[key];
            else item[key] = pose[key];
        }
    };
    /** Adds a keyframe at the playhead, or takes it away. */
    E.toggleKey = function (item) {
        E.change(() => {
            const here = E.keyHere(item);
            if (here) {
                item.keys.splice(item.keys.indexOf(here), 1);
                if (!item.keys.length) {
                    delete item.keys;
                    const pose = Object.assign({}, here);
                    delete pose.t;
                    E.setPose(item, pose);
                }
                return;
            }
            const k = Object.assign({ t: localTime(item) }, E.poseNow(item));
            item.keys = (item.keys || []).concat([k]).sort((a, b) => a.t - b.t);
        });
    };
    /** "Zoom in here": the clip glides to a close-up at the playhead, holds it, and glides back. */
    E.zoomHere = function (item, zoom, hold) {
        const t = localTime(item), len = R.len(item);
        E.change(() => {
            const wide = item.box ? E.poseNow(item) : { zoom: item.zoom || 1, panX: item.panX === undefined ? 0.5 : item.panX, panY: item.panY === undefined ? 0.5 : item.panY, rot: item.rot || 0, opacity: 1 };
            const close = item.box ? Object.assign({}, wide, { w: wide.w * zoom, h: wide.h ? wide.h * zoom : wide.h }) : Object.assign({}, wide, { zoom: (wide.zoom || 1) * zoom });
            const end = Math.min(len, t + 0.6 + hold);
            const keep = (item.keys || []).filter((k) => k.t < t - 0.05 || k.t > end + 0.65);
            item.keys = keep.concat([
                Object.assign({ t }, wide), Object.assign({ t: Math.min(len, t + 0.6) }, close),
                Object.assign({ t: end }, close), Object.assign({ t: Math.min(len, end + 0.6) }, wide),
            ]).sort((a, b) => a.t - b.t);
        });
    };

    E.canTurn = (item) => !!item && (item.type === 'video' || item.type === 'image' || !!item.box);
    E.turn = function (delta) {
        const f = E.selected();
        if (!f || !E.canTurn(f.item) || f.track.locked) return;
        E.change(() => E.setPose(f.item, { rot: delta === null ? 0 : E.normDeg(E.poseNow(f.item).rot + delta) }));
    };

    // ------------------------------------------------------------------
    // Handles on the picture
    // ------------------------------------------------------------------

    /** Which handles an item has: all eight, corners only, or corners and the two sides. */
    const grips = (item) => (item.type === 'sticker' || item.type === 'callout' ? ['nw', 'ne', 'sw', 'se'] : item.type === 'text' ? ['nw', 'ne', 'sw', 'se', 'e', 'w'] : ['nw', 'ne', 'sw', 'se', 'n', 'e', 's', 'w']);
    /** Does a corner keep the shape? (pictures, texts and stickers do; areas and shapes with Shift) */
    const keepsShape = (item) => item.type === 'video' || item.type === 'image' || item.type === 'text' || item.type === 'sticker' || item.type === 'callout';

    let handleSig = '';
    E.renderHandles = function () {
        const layer = document.getElementById('edHandles');
        if (!layer || !st.p) return;
        drawGuides();
        // Auto reframe's boxes, on their own layer (studio-autoframe.js)
        if (E.onHandles) E.onHandles();
        const list = E.picked().filter((f) => E.bounds.has(f.item.id) && R.isActive(f.item, Math.min(st.time, E.length() - 0.001)) && !f.track.hidden);
        const hide = st.playing || !list.length;
        const cropping = !hide && cropNow && list.length === 1 && list[0].item.id === cropId;
        const sig = hide ? '' : (cropping ? 'crop|' : '') + list.map((f) => f.item.id + f.item.type + (f.track.locked ? 'L' : '') + (E.bounds.get(f.item.id).main ? 'M' : '')).join('|');
        if (sig !== handleSig) {
            handleSig = sig;
            // cropping: the whole picture's outline, then the part kept with its edges
            layer.innerHTML = hide ? '' : cropping ? '<div class="ed-cropall"></div><div class="ed-sel is-crop">' + ['nw', 'ne', 'sw', 'se', 'n', 'e', 's', 'w'].map((h) => '<i class="' + h + '" data-h="' + h + '"></i>').join('') + '</div>' : list.map((f, i) => {
                const main = E.bounds.get(f.item.id).main;
                const own = !i && !main && !f.track.locked && list.length === 1;
                return '<div class="ed-sel' + (main ? ' is-main' : '') + (f.track.locked ? ' is-locked' : '') + '">' + (own ? grips(f.item).map((h) => '<i class="' + h + '" data-h="' + h + '"></i>').join('') + '<b data-h="rot" title="Turn (Shift: steps of 15°)"></b>' : '') + '</div>';
            }).join('');
        }
        if (hide) return;
        const s = E.scale || 1;
        const put = (el, b) => {
            if (!el || !b) return;
            el.style.width = b.w * s + 'px';
            el.style.height = b.h * s + 'px';
            el.style.left = (b.cx - b.w / 2) * s + 'px';
            el.style.top = (b.cy - b.h / 2) * s + 'px';
            el.style.transform = b.main ? '' : 'rotate(' + (b.rot || 0) + 'deg)';
        };
        if (cropping) {
            put(layer.children[0], cropNow.whole);
            put(layer.children[1], E.bounds.get(cropId));
            return;
        }
        list.forEach((f, i) => put(layer.children[i], E.bounds.get(f.item.id)));
    };

    E.point = function (e) {
        const r = canvas.getBoundingClientRect();
        return { x: ((e.clientX - r.left) * st.p.width) / r.width, y: ((e.clientY - r.top) * st.p.height) / r.height };
    };

    /** The topmost layer under a point; else the main clip on the screen. */
    function pick(pt) {
        for (const track of R.drawOrder(st.p).slice().reverse()) {
            if (track.hidden || track.locked) continue;
            for (let i = track.items.length - 1; i >= 0; i--) {
                const item = track.items[i], b = E.bounds.get(item.id);
                if (b && !b.main && R.isActive(item, st.time) && R.inside(b, pt.x, pt.y, 6)) return item;
            }
        }
        return E.main().items.find((i) => R.isActive(i, Math.min(st.time, E.length() - 0.001))) || null;
    }
    E.pickAt = pick;

    function initHandles() {
        const box = document.getElementById('edBox');
        box.addEventListener('pointerdown', (e) => {
            if (e.button !== 0 || !st.p) return;
            if (st.playing) return E.pause();
            const pt = E.point(e), grip = e.target.closest('[data-h]');
            if (E.eyedrop && !grip) return E.eyedrop(pt);
            // cropping: an edge cuts, inside moves the picture behind the cut, outside is done
            if (cropId) {
                const f = E.find(cropId), b = E.bounds.get(cropId);
                if (f && (grip || (b && R.inside(b, pt.x, pt.y, 0)))) {
                    e.preventDefault();
                    box.setPointerCapture(e.pointerId);
                    return cropDrag(e, box, f, pt, grip ? grip.getAttribute('data-h') : 'slide');
                }
                E.cropDone();
            }
            let found = E.selected();
            if (!grip) {
                const hit = pick(pt);
                if (hit && (e.shiftKey || e.ctrlKey || e.metaKey)) return E.select(hit.id, 'toggle');
                if (!hit || (hit.id !== st.sel && !st.also.has(hit.id))) E.select(hit ? hit.id : null);
                found = hit ? E.find(hit.id) : null;
            }
            if (!found || found.track.locked) return;
            e.preventDefault();
            box.setPointerCapture(e.pointerId);
            drag(e, box, found, pt, grip ? grip.getAttribute('data-h') : 'move');
        });
        box.addEventListener('dblclick', (e) => {
            const f = E.selected();
            if (cropId) return E.cropDone();
            if (f && (f.item.type === 'text' || f.item.type === 'sticker') && ui.focusText) return ui.focusText();
            // a picture on a layer or in the main video: crop it there
            const b = f && E.bounds.get(f.item.id), pt = E.point(e);
            if (croppable(f) && b && R.inside(b, pt.x, pt.y, 6)) E.cropStart();
        });
        const bar = document.getElementById('edCropBar');
        if (bar) {
            bar.addEventListener('click', (e) => {
                const b = e.target.closest('[data-cropbar]');
                if (b) b.getAttribute('data-cropbar') === 'whole' ? E.cropWhole() : E.cropDone();
            });
        }
        box.addEventListener('wheel', (e) => {
            const f = E.selected();
            if (!f || !(e.ctrlKey || e.metaKey) || f.track.locked || !(f.item.box || f.track.type === 'main')) return;
            e.preventDefault();
            const k = e.deltaY < 0 ? 1.05 : 1 / 1.05, pose = E.poseNow(f.item);
            wheelBegin();
            if (f.item.box) {
                E.setPose(f.item, Object.assign({ w: clamp(pose.w * k, 0.02, 4) }, pose.h ? { h: clamp(pose.h * k, 0.02, 4) } : {}));
                if (f.item.type === 'text') f.item.text.size = clamp((f.item.text.size || 1) * k, 0.2, 6);
            } else {
                E.setPose(f.item, { zoom: clamp((pose.zoom || 1) * k, 0.2, 8) });
            }
            E.redraw();
        }, { passive: false });
    }
    let wheelTimer = null;
    function wheelBegin() {
        E.begin();
        clearTimeout(wheelTimer);
        wheelTimer = setTimeout(() => E.commit(), 350);
    }

    function drag(e, box, found, from, mode) {
        const item = found.item, W = st.p.width, H = st.p.height;
        const b0 = Object.assign({}, E.bounds.get(item.id));
        if (!b0.w) return;
        const pose0 = E.poseNow(item), size0 = item.text ? Number(item.text.size) || 1 : 1;
        const together = mode === 'move' ? E.picked().filter((f) => f.item.box && !f.track.locked).map((f) => ({ item: f.item, pose: E.poseNow(f.item) })) : [];
        const except = new Set([item.id, ...together.map((x) => x.item.id)]);
        const targets = snapTargets(except), tol = 7 / (E.scale || 1), ext = extent(b0);
        const rad = (b0.rot || 0) * Math.PI / 180, ux = Math.cos(rad), uy = Math.sin(rad);
        let going = false;
        const main = b0.main;
        // how far a main clip can slide: its picture beyond the frame
        const m = E.media(item);
        let slack = null;
        if (main && m) {
            const c = R.cropped(item, { w: m.width || W, h: m.height || H });
            const fit = item.fit || 'cover', k = (fit === 'cover' ? Math.max(W / c.w, H / c.h) : Math.min(W / c.w, H / c.h)) * (pose0.zoom || 1);
            slack = { x: W - c.w * k, y: H - c.h * k };
        }
        const move = (ev) => {
            const q = E.point(ev), dx = q.x - from.x, dy = q.y - from.y;
            if (!going) {
                if (Math.hypot(dx, dy) * (E.scale || 1) < 3) return;
                going = true;
                E.begin();
            }
            const snapping = G.snap && !ev.altKey;
            const lines = { x: [], y: [] };
            if (main) {
                const pan = {};
                if (Math.abs(slack.x) > 1) pan.panX = clamp(pose0.panX + dx / slack.x, -0.5, 1.5);
                if (Math.abs(slack.y) > 1) pan.panY = clamp(pose0.panY + dy / slack.y, -0.5, 1.5);
                if ((item.fit || 'cover') === 'cover') {
                    if (pan.panX !== undefined) pan.panX = clamp(pan.panX, 0, 1);
                    if (pan.panY !== undefined) pan.panY = clamp(pan.panY, 0, 1);
                }
                if (Object.keys(pan).length) E.setPose(item, pan);
                else readout('Zoom in first (on the right), then slide the picture');
            } else if (mode === 'move') {
                let cx = b0.cx + dx, cy = b0.cy + dy;
                if (ev.shiftKey) Math.abs(dx) > Math.abs(dy) ? (cy = b0.cy) : (cx = b0.cx);
                if (snapping) {
                    const sx = nearest([cx - ext.ex, cx, cx + ext.ex], targets.xs, tol), sy = nearest([cy - ext.ey, cy, cy + ext.ey], targets.ys, tol);
                    if (sx) (cx += sx.d, lines.x.push(sx.at));
                    if (sy) (cy += sy.d, lines.y.push(sy.at));
                }
                const mx = (cx - b0.cx) / W, my = (cy - b0.cy) / H;
                for (const x of together) E.setPose(x.item, { x: clamp(x.pose.x + mx, -0.5, 1.5), y: clamp(x.pose.y + my, -0.5, 1.5) });
                readout('x ' + Math.round(cx) + '   y ' + Math.round(cy));
            } else if (mode === 'rot') {
                const a0 = Math.atan2(from.y - b0.cy, from.x - b0.cx), a1 = Math.atan2(q.y - b0.cy, q.x - b0.cx);
                let deg = (pose0.rot || 0) + ((a1 - a0) * 180) / Math.PI;
                const quarter = Math.round(deg / 90) * 90;
                if (ev.shiftKey) deg = Math.round(deg / 15) * 15;
                else deg = !ev.altKey && Math.abs(deg - quarter) <= 3 ? quarter : Math.round(deg);
                E.setPose(item, { rot: E.normDeg(deg) });
                readout(E.normDeg(deg) + '°');
            } else {
                // the side or corner across from the handle stays where it is
                const hx = mode.includes('e') ? 1 : mode.includes('w') ? -1 : 0, hy = mode.includes('s') ? 1 : mode.includes('n') ? -1 : 0;
                let lx = dx * ux + dy * uy, ly = -dx * uy + dy * ux; // the pointer's way, along the box's own sides
                if (snapping && !b0.rot) {
                    const sx = hx ? nearest([b0.cx + (hx * b0.w) / 2 + lx], targets.xs, tol) : null, sy = hy ? nearest([b0.cy + (hy * b0.h) / 2 + ly], targets.ys, tol) : null;
                    if (sx) (lx += sx.d, lines.x.push(sx.at));
                    if (sy) (ly += sy.d, lines.y.push(sy.at));
                }
                const least = Math.min(W, H) * 0.02;
                let w = Math.max(least, b0.w + hx * lx), h = Math.max(least, b0.h + hy * ly);
                const same = hx && hy && (keepsShape(item) ? !(ev.shiftKey && item.type !== 'text' && item.type !== 'sticker' && item.type !== 'callout') : ev.shiftKey);
                if (same) {
                    const k = Math.max(w / b0.w, h / b0.h);
                    w = b0.w * k;
                    h = b0.h * k;
                }
                const gx = (hx * (w - b0.w)) / 2, gy = (hy * (h - b0.h)) / 2;
                const next = { x: (b0.cx + gx * ux - gy * uy) / W, y: (b0.cy + gx * uy + gy * ux) / H };
                if (item.type === 'text') {
                    // a corner makes the words bigger; a side only the room they wrap in
                    next.w = clamp(hx && hy ? pose0.w * (w / b0.w) : w / W, 0.04, 4);
                    if (hx && hy) item.text.size = clamp(size0 * (w / b0.w), 0.15, 8);
                } else if (item.type === 'sticker' || item.type === 'callout') {
                    next.w = clamp(pose0.w * (w / b0.w), 0.02, 4);
                } else {
                    next.w = clamp(w / W, 0.01, 4);
                    // a picture keeps its own height until a side is pulled
                    if (!same || pose0.h > 0 || !keepsShape(item)) next.h = clamp(h / H, 0.01, 4);
                }
                E.setPose(item, next);
                readout(Math.round(w) + ' × ' + Math.round(h));
            }
            snapLines = lines.x.length || lines.y.length ? lines : null;
            E.redraw();
            ui.inspector(true);
        };
        const up = (ev) => {
            box.removeEventListener('pointermove', move);
            box.removeEventListener('pointerup', up);
            box.removeEventListener('pointercancel', up);
            snapLines = null;
            readout('');
            if (going) E.commit();
            else if (ev.type === 'pointerup' && mode === 'move' && st.also.size && !(ev.shiftKey || ev.ctrlKey || ev.metaKey)) E.select(item.id);
            E.redraw();
        };
        box.addEventListener('pointermove', move);
        box.addEventListener('pointerup', up);
        box.addEventListener('pointercancel', up);
    }

    /** Cropping: an edge or corner cuts (mode: nw … w), or slide moves the picture behind the cut (a main clip's: the cut over the picture). */
    function cropDrag(e, box, found, from, mode) {
        const item = found.item, g = cropGeo(item);
        if (!g) return;
        const c0 = g.c, was = cropWas(item, g), s = E.scale || 1;
        const rad = (g.rot * Math.PI) / 180, ux = Math.cos(rad), uy = Math.sin(rad);
        // at least a twentieth of the picture, and 24 pixels on the screen
        const leastW = Math.min(c0.w, Math.max(0.05, 24 / (g.FW * s))), leastH = Math.min(c0.h, Math.max(0.05, 24 / (g.FH * s)));
        let going = false;
        const move = (ev) => {
            const q = E.point(ev), dx = q.x - from.x, dy = q.y - from.y;
            if (!going) {
                if (Math.hypot(dx, dy) * s < 3) return;
                going = true;
                E.begin();
            }
            const lx = dx * ux + dy * uy, ly = -dx * uy + dy * ux; // along the picture's own sides
            const c = Object.assign({}, c0);
            if (mode === 'slide') {
                const way = g.main ? 1 : -1;
                c.x = clamp(c0.x + (way * lx) / g.FW, 0, 1 - c0.w);
                c.y = clamp(c0.y + (way * ly) / g.FH, 0, 1 - c0.h);
            } else {
                if (mode.includes('w')) {
                    c.x = clamp(c0.x + lx / g.FW, 0, c0.x + c0.w - leastW);
                    c.w = c0.x + c0.w - c.x;
                }
                if (mode.includes('e')) c.w = clamp(c0.w + lx / g.FW, leastW, 1 - c0.x);
                if (mode.includes('n')) {
                    c.y = clamp(c0.y + ly / g.FH, 0, c0.y + c0.h - leastH);
                    c.h = c0.y + c0.h - c.y;
                }
                if (mode.includes('s')) c.h = clamp(c0.h + ly / g.FH, leastH, 1 - c0.y);
            }
            setCrop(item, c, was, mode === 'slide');
            readout(Math.round(c.w * g.FW) + ' × ' + Math.round(c.h * g.FH) + (c.w < 0.999 || c.h < 0.999 ? '   (' + Math.round((1 - c.w * c.h) * 100) + '% cut away)' : ''));
            E.redraw();
            ui.inspector(true);
        };
        const up = () => {
            box.removeEventListener('pointermove', move);
            box.removeEventListener('pointerup', up);
            box.removeEventListener('pointercancel', up);
            readout('');
            if (going) E.commit();
            E.redraw();
        };
        box.addEventListener('pointermove', move);
        box.addEventListener('pointerup', up);
        box.addEventListener('pointercancel', up);
    }

    // ------------------------------------------------------------------
    // Selecting
    // ------------------------------------------------------------------

    /** how: 'toggle' adds it to (or takes it from) what is selected. */
    E.select = function (id, how) {
        if (how === 'toggle' && id) {
            if (st.sel === id) {
                st.sel = null;
                const [next] = st.also;
                if (next) (st.sel = next, st.also.delete(next));
            } else if (st.also.has(id)) st.also.delete(id);
            else if (st.sel) (st.also.add(st.sel), (st.sel = id));
            else st.sel = id;
        } else {
            if (st.sel === id && !st.also.size) return;
            st.sel = id;
            st.also.clear();
        }
        ui.timeline();
        ui.inspector();
        ui.top();
        E.redraw();
    };
    E.selectAll = function () {
        const all = [];
        st.p.tracks.forEach((t) => t.items.forEach((i) => all.push(i.id)));
        st.sel = all.pop() || null;
        st.also = new Set(all);
        E.refresh();
    };

    // ------------------------------------------------------------------
    // Tracks
    // ------------------------------------------------------------------

    const overlaps = E.overlaps = (a, b) => a !== b && a.start < R.end(b) - 0.005 && R.end(a) > b.start + 0.005;
    const free = (track, item) => !track.items.some((o) => overlaps(o, item));
    const rank = (t) => (t.type === 'overlay' ? Math.max(0, ORDER.indexOf(t.kind)) : t.type === 'main' ? 50 : 99);

    E.newTrack = function (kind) {
        const audio = kind === 'audio';
        const n = st.p.tracks.filter((t) => (audio ? t.type === 'audio' : t.kind === kind)).length;
        return { id: Studio.uid('t'), type: audio ? 'audio' : 'overlay', kind: audio ? undefined : kind, name: (audio ? 'Sound' : KINDS[kind]) + (n ? ' ' + (n + 1) : ''), items: [] };
    };

    /** A track of the item's kind with room for it: a free one, else a new one in its place (call inside a change). */
    function trackFor(item) {
        const kind = kindOf(item), tracks = st.p.tracks;
        const mine = tracks.filter((t) => !t.locked && (kind === 'audio' ? t.type === 'audio' : t.type === 'overlay' && t.kind === kind));
        const open = mine.find((t) => free(t, item));
        if (open) return open;
        const track = E.newTrack(kind);
        if (kind === 'audio') tracks.push(track);
        else {
            // a new one goes over the others of its kind
            let at = mine.length ? tracks.indexOf(mine[0]) : tracks.findIndex((t) => rank(t) > ORDER.indexOf(kind));
            if (at < 0) at = tracks.findIndex((t) => t.type === 'main');
            tracks.splice(at, 0, track);
        }
        return track;
    }
    E.trackFor = trackFor;

    E.accepts = function (track, item) {
        if (track.locked) return false;
        if (track.type === 'audio') return kindOf(item) === 'audio';
        if (track.type === 'main') return item.type === 'video' || item.type === 'image';
        return kindOf(item) !== 'audio';
    };

    /** Puts an item on a track; when something is in its way there, on a free or new one over it (inside a change). */
    E.settle = function (item, track) {
        const tracks = st.p.tracks;
        if (free(track, item)) {
            track.items.push(item);
            return track;
        }
        const i = tracks.indexOf(track), kind = kindOf(item);
        const above = tracks[i - 1];
        if (track.type === 'overlay' && above && above.type === 'overlay' && !above.locked && free(above, item) && above.kind === kind) {
            above.items.push(item);
            return above;
        }
        const made = E.newTrack(kind);
        tracks.splice(track.type === 'audio' ? i + 1 : i, 0, made);
        made.items.push(item);
        return made;
    };

    /** A track up (-1) or down (1) among the layers. */
    E.moveTrack = function (id, to) {
        const tracks = st.p.tracks, track = tracks.find((t) => t.id === id);
        if (!track || track.type !== 'overlay') return;
        const main = tracks.findIndex((t) => t.type === 'main');
        const from = tracks.indexOf(track);
        const at = clamp(to, 0, main);
        if (at === from || at === from + 1) return;
        E.change(() => {
            tracks.splice(from, 1);
            tracks.splice(at > from ? at - 1 : at, 0, track);
        });
    };

    /** Whether something is over / under a layer at the same time. */
    E.layerMoves = function (item, track) {
        const tracks = st.p.tracks, i = tracks.indexOf(track);
        if (track.type !== 'overlay') return { up: false, down: false };
        const busy = (t) => t.type === 'overlay' && t.items.some((o) => overlaps(o, item));
        return { up: tracks.slice(0, i).some(busy), down: tracks.slice(i + 1).some(busy) };
    };
    /** Brings a layer in front of the next one it overlaps (dir -1), or behind it (1). */
    E.layerStep = function (dir) {
        const f = E.selected();
        if (!f || f.track.type !== 'overlay' || f.track.locked) return;
        const { item, track } = f, tracks = st.p.tracks;
        let k = tracks.indexOf(track) + dir;
        while (k >= 0 && k < tracks.length && !(tracks[k].type === 'overlay' && tracks[k].items.some((o) => overlaps(o, item)))) {
            if (tracks[k].type === 'main') return;
            k += dir;
        }
        if (k < 0 || k >= tracks.length) return;
        E.change(() => {
            track.items.splice(track.items.indexOf(item), 1);
            const next = tracks[k + dir];
            if (next && next.type === 'overlay' && !next.locked && next !== track && free(next, item) && next.kind === kindOf(item)) next.items.push(item);
            else {
                const made = E.newTrack(kindOf(item));
                made.items.push(item);
                tracks.splice(dir < 0 ? k : k + 1, 0, made);
            }
        });
    };

    // ------------------------------------------------------------------
    // Adding
    // ------------------------------------------------------------------

    /** Past its entrance, so a new layer is seen at once. */
    function show(item) {
        const inn = item.enter && item.enter.type && item.enter.type !== 'none' ? Number(item.enter.dur) || 0 : Number(item.fadeIn) || 0;
        const ta = item.tanim && item.tanim.in && item.tanim.in !== 'none' ? Number(item.tanim.inDur) || 0 : 0;
        const at = item.start + Math.min(R.len(item) * 0.5, Math.max(inn, ta) + 0.05);
        if (st.time >= item.start - 0.01 && st.time < at && !st.playing) E.seek(at);
    }
    /** From the playhead to the end of the video, at most `most` s. */
    function span(start, most) {
        const left = E.length() - start;
        return left > 0.5 ? Math.min(most, left) : Math.min(most, 5);
    }
    /** Where a new layer starts: the playhead, or a little before the end when it stands there. */
    function startHere(len) {
        const end = mainEnd();
        return end > 0 && st.time > end - 0.3 ? Math.max(0, end - len) : st.time;
    }

    function addLayer(item, opts) {
        E.change(() => {
            trackFor(item).items.push(item);
            st.sel = item.id;
            st.also.clear();
        });
        if (!opts || opts.show !== false) show(item);
        return item;
    }
    E.addLayer = addLayer;

    /** An opened file onto the timeline. opts: { time, overlay, at: {x, y}, index, track } */
    E.addMedia = function (id, opts) {
        opts = opts || {};
        const m = M.items.get(id);
        if (!m) return null;
        const item = { id: Studio.uid(), type: m.kind, mediaId: m.id, start: 0, in: 0, out: m.kind === 'image' ? 5 : m.pictureEnd || m.duration, speed: 1, volume: 1 };
        if (m.kind === 'audio') return E.addSound(item, m, opts);
        const main = E.main();
        if (!opts.overlay) {
            Object.assign(item, { fit: m.width && m.height && Math.abs(m.width / m.height - st.p.width / st.p.height) > 0.02 ? 'blur' : 'cover', zoom: 1, panX: 0.5, panY: 0.5 });
            const first = !main.items.length;
            E.change(() => {
                if (first && m.kind === 'video' && !st.sized) E.sizeLike(m);
                if (first) item.fit = Math.abs((m.width || 16) / (m.height || 9) - st.p.width / st.p.height) > 0.02 ? 'blur' : 'cover';
                const i = opts.index !== undefined ? opts.index : opts.time !== undefined ? E.indexAt(opts.time) : main.items.length;
                item.start = slot(i, opts.time);
                main.items.splice(i, 0, item);
                st.sel = item.id;
                st.also.clear();
            });
            if (first && E.fitTimeline) E.fitTimeline();
            return item;
        }
        const len = R.len(item);
        const wide = m.alpha ? 0.28 : 0.4;
        item.box = { x: opts.at ? clamp(opts.at.x, 0.05, 0.95) : 0.5, y: opts.at ? clamp(opts.at.y, 0.05, 0.95) : 0.5, w: st.p.height > st.p.width ? wide * 1.5 : wide, rot: 0 };
        // no taller than the frame
        const tall = (item.box.w * st.p.width * ((m.height || 1) / (m.width || 1))) / st.p.height;
        if (tall > 0.8) item.box.w *= 0.8 / tall;
        if (m.alpha) item.cutout = true;
        else item.radius = 0.04;
        item.enter = { type: 'fade', dur: 0.3 };
        item.exit = { type: 'fade', dur: 0.3 };
        item.start = opts.time !== undefined ? Math.max(0, opts.time) : startHere(len);
        if (m.kind === 'image' && mainEnd() - item.start >= 1) item.out = Math.min(5, mainEnd() - item.start);
        if (opts.track) {
            E.change(() => {
                E.settle(item, opts.track);
                st.sel = item.id;
                st.also.clear();
            });
            show(item);
            return item;
        }
        return addLayer(item);
    };

    /** The frame takes the shape of a video (at most 1080p unless asked for more), and its frame rate. */
    E.sizeLike = function (m, full) {
        if (!m.width || !m.height) return;
        const k = full ? 1 : Math.min(1, 1920 / Math.max(m.width, m.height), 1080 / Math.min(m.width, m.height));
        st.p.width = Math.max(16, Math.round((m.width * k) / 2) * 2);
        st.p.height = Math.max(16, Math.round((m.height * k) / 2) * 2);
        const rate = m.fps || 30;
        st.p.fps = [24, 25, 30, 50, 60].reduce((a, b) => (Math.abs(b - rate) < Math.abs(a - rate) ? b : a), 30);
    };

    E.indexAt = function (time) {
        const list = E.main().items;
        const i = list.findIndex((x) => time < x.start + R.len(x) / 2);
        return i < 0 ? list.length : i;
    };

    E.addSound = function (item, m, opts) {
        const end = mainEnd();
        const music = opts.role ? opts.role === 'music' : m.duration > 20;
        item.role = opts.role || (music ? 'music' : 'sound');
        item.start = opts.time !== undefined ? Math.max(0, opts.time) : music ? 0 : st.time;
        if (music) {
            Object.assign(item, { volume: 0.3, fadeIn: 1, fadeOut: 2, duck: 0.6 });
            if (end > 0) {
                item.whole = true;
                item.out = Math.min(m.duration, Math.max(1, end - item.start));
            }
        }
        E.change(() => {
            if (opts.track) E.settle(item, opts.track);
            else trackFor(item).items.push(item);
            st.sel = item.id;
            st.also.clear();
        });
        return item;
    };
    /** Music shorter than the video again and again until its end. */
    E.repeatSound = function (item) {
        const m = E.media(item), end = E.length(), f = E.find(item.id);
        if (!m || !f) return;
        E.change(() => {
            const last = Object.assign({}, item);
            let at = R.end(item);
            delete item.whole;
            item.fadeOut = Math.min(0.6, item.fadeOut || 0);
            for (let n = 0; at < end - 0.3 && n < 200; n++) {
                const c = Object.assign(copy(last), { id: Studio.uid(), start: at, in: 0, out: m.duration, fadeIn: 0.6, fadeOut: 0.6 });
                delete c.whole;
                if (R.end(c) > end) {
                    c.out = c.in + (end - at) * (c.speed || 1);
                    c.fadeOut = Math.min(2, R.len(c) / 2);
                }
                f.track.items.push(c);
                at = R.end(c);
            }
        });
    };

    E.addSfx = function (name) {
        const item = { id: Studio.uid(), type: 'sfx', sfx: name, start: st.time, in: 0, out: Studio.SFX[name].seconds, speed: 1, volume: 0.9 };
        E.change(() => {
            trackFor(item).items.push(item);
            st.sel = item.id;
            st.also.clear();
        });
        E.playSfx(name, 0.9);
        return item;
    };

    /** A text. preset: { variant, text (its look), box, len, enter, exit, sound, tanim, body, label } */
    E.addText = function (preset, opts) {
        opts = opts || {};
        const tall = st.p.height > st.p.width, p = copy(preset || {}), variant = p.variant || 'free';
        const base = {
            trivia: { box: { x: 0.5, y: tall ? 0.3 : 0.38, w: tall ? 0.86 : 0.5 }, len: 6, enter: ['rise', 0.9], exit: ['rise', 0.7] },
            title: { box: { x: 0.5, y: 0.4, w: 0.88 }, len: 4, enter: ['zoom', 0.5], exit: ['fade', 0.35] },
            lower: { box: { x: tall ? 0.45 : 0.3, y: 0.82, w: tall ? 0.78 : 0.46 }, len: 5, enter: ['slide-right', 0.5], exit: ['slide-left', 0.4] },
            bubble: { box: { x: 0.5, y: 0.35, w: tall ? 0.7 : 0.4 }, len: 4, enter: ['pop', 0.45], exit: ['pop', 0.35] },
            caption: { box: { x: 0.5, y: tall ? 0.76 : 0.86, w: 0.86 }, len: 3, enter: ['fade', 0.25], exit: ['fade', 0.25] },
        }[variant] || { box: { x: 0.5, y: 0.5, w: 0.8 }, len: 4, enter: ['fade', 0.4], exit: ['fade', 0.35] };
        const len = opts.len || p.len || base.len;
        const start = opts.time !== undefined ? opts.time : startHere(len);
        const item = {
            id: Studio.uid(), type: 'text', start, in: 0, out: opts.len ? len : span(start, len), speed: 1,
            box: Object.assign({ rot: 0 }, base.box, p.box, opts.at),
            enter: p.enter || { type: base.enter[0], dur: base.enter[1] }, exit: p.exit || { type: base.exit[0], dur: base.exit[1] },
            sound: p.sound || 'none',
            text: Object.assign({ variant, themeId: st.p.themeId, size: 1, label: variant === 'lower' ? C.brandName || 'Your name' : variant === 'trivia' ? E.theme(st.p.themeId).triviaLabel : '', body: p.body || (variant === 'lower' ? 'What you do' : variant === 'trivia' ? 'Did you know? Put *a word* in stars to colour it.' : 'Your text') }, p.text || {}),
        };
        if (p.tanim) item.tanim = p.tanim;
        if (p.loop) item.loop = p.loop;
        if (item.text.font) E.loadFont(item.text.font);
        if (opts.quiet) return item;
        return addLayer(item);
    };

    E.addSticker = function (spec) {
        const s = typeof spec === 'string' ? { key: spec } : copy(spec), def = R.STICKERS[s.key];
        if (!def) return null;
        const ar = def.ar || 1, tall = st.p.height > st.p.width, start = startHere(4);
        return addLayer({
            id: Studio.uid(), type: 'sticker', start, in: 0, out: span(start, 4), speed: 1, sticker: s,
            box: { x: 0.5, y: 0.45, w: (ar >= 2 ? 0.56 : ar >= 1.4 ? 0.42 : 0.3) * (tall ? 1 : 0.55), rot: 0 },
            enter: { type: 'pop', dur: 0.45 }, exit: { type: 'fade', dur: 0.35 }, sound: 'none',
        });
    };

    /**
     * A promo card (studio-callouts.js): Sponsored by, Subscribe with its bell, a comment, moving words and more,
     * in one of its 20 looks, where that kind goes in the picture, for as long as it usually shows.
     * spec: { kind, look, time (where it starts) }
     */
    E.addCallout = function (spec) {
        const CO = R.callouts, K = CO && R.CALLOUT_KINDS[spec.kind];
        if (!K) return null;
        const tall = st.p.height > st.p.width, c = CO.make(spec.kind, spec.look, C.brandName, tall);
        const len = K.len, start = spec.time !== undefined ? Math.max(0, spec.time) : startHere(len);
        const at = K.at(tall);
        const item = {
            id: Studio.uid(), type: 'callout', start, in: 0, out: span(start, len), speed: 1, callout: c,
            box: { x: at.x, y: at.y, w: at.w, rot: 0 },
            enter: { type: K.enter[0], dur: K.enter[1] }, exit: { type: K.exit[0], dur: K.exit[1] }, sound: 'none',
        };
        CO.fonts(c).forEach(E.loadFont);
        return addLayer(item);
    };

    E.addShape = function (key) {
        const def = R.SHAPES[key];
        if (!def) return null;
        const W = st.p.width, H = st.p.height, tall = H > W, theme = E.theme(st.p.themeId), start = startHere(5);
        let w = (def.w || 0.2) * (tall && def.w !== 1 ? 1.6 : 1), h = (w * W) / def.ratio / H;
        if (h > 0.6) (w *= 0.6 / h, (h = 0.6));
        const color = theme ? theme.colors.accent : '#ff5c4d';
        const item = {
            id: Studio.uid(), type: 'shape', start, in: 0, out: span(start, 5), speed: 1,
            shape: { key, fill: def.fill || (def.line ? color : theme ? theme.colors.primary : '#ffd43b'), stroke: '#ffffff', sw: def.line ? 12 : 0, radius: key === 'rect' ? 0.15 : key === 'timer' ? 0.5 : 0 },
            box: { x: 0.5, y: key === 'progress' ? 0.985 : 0.5, w, h, rot: 0 },
            enter: { type: def.line ? 'none' : 'pop', dur: 0.4 }, exit: { type: 'fade', dur: 0.3 },
        };
        if (def.line) item.shape.drawIn = 0.6;
        if (def.blend) (item.blend = def.blend, (item.enter = { type: 'wipe', dur: 0.5 }));
        if (key === 'progress') Object.assign(item, { start: 0, out: Math.max(1, mainEnd() || 5), whole: true, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 } });
        if (key === 'timer') (item.box.y = 0.12, (item.out = span(start, 60)), (item.shape.fill = '#111827'), E.loadFont('Poppins'));
        return addLayer(item);
    };

    /**
     * A deck made in Meetly (drawn by studio-decks.js): its slides one after another, `per` seconds each.
     * d: { did, src (its play link), name, w, h, n (slides) }. It fits inside the picture, keeping its shape.
     */
    E.addDeck = function (d) {
        if (!d || !d.src) return null;
        const W = st.p.width, H = st.p.height, a = (Number(d.w) || 1920) / (Number(d.h) || 1080), A = W / H;
        const n = Math.max(1, Math.min(200, Math.round(Number(d.n)) || 1)), len = n * 5, start = startHere(len);
        return addLayer({
            id: Studio.uid(), type: 'deck', start, in: 0, out: len, speed: 1,
            deck: { did: d.did, src: d.src, name: String(d.name || 'Deck').slice(0, 120), w: Number(d.w) || 1920, h: Number(d.h) || 1080, slides: Array.from({ length: n }, (_, i) => i), per: 5, tr: '' },
            box: { x: 0.5, y: 0.5, w: a >= A ? 1 : a / A, h: a >= A ? A / a : 1, rot: 0 },
            enter: { type: 'fade', dur: 0.4 }, exit: { type: 'fade', dur: 0.4 },
        });
    };

    /** An area: blur, squares, cover, spotlight... The box is drawn on the picture next to be placed. */
    E.addArea = function (kind) {
        const start = startHere(5), tall = st.p.height > st.p.width;
        return addLayer({
            id: Studio.uid(), type: 'blur', start, in: 0, out: span(start, kind === 'blur' || kind === 'pixelate' || kind === 'solid' ? 30 : 6), speed: 1,
            blur: { kind, strength: kind === 'magnify' ? 0.3 : 0.6, shape: kind === 'spot' || kind === 'magnify' || kind === 'focus' ? 'circle' : 'rect' },
            box: { x: 0.5, y: 0.5, w: tall ? 0.5 : 0.28, h: tall ? 0.16 : 0.3, rot: 0 },
            // something private is hidden from its first frame to its last
            enter: { type: kind === 'spot' || kind === 'focus' || kind === 'magnify' ? 'fade' : 'none', dur: 0.4 }, exit: { type: kind === 'spot' || kind === 'focus' || kind === 'magnify' ? 'fade' : 'none', dur: 0.4 },
        });
    };

    /** A filter or effects over everything, from the playhead (5 s) or the whole video. */
    E.addFx = function (props, whole) {
        const start = whole ? 0 : startHere(5);
        const item = Object.assign({ id: Studio.uid(), type: 'fx', start, in: 0, out: whole ? Math.max(1, E.length() || 5) : span(start, 5), speed: 1, fx: {}, fadeIn: whole ? 0 : 0.3, fadeOut: whole ? 0 : 0.3 }, props);
        if (whole) item.whole = true;
        return addLayer(item);
    };
    E.addFrame = function (key) {
        if (!(R.FRAMES || {})[key]) return null;
        return addLayer({ id: Studio.uid(), type: 'frame', start: 0, in: 0, out: Math.max(1, E.length() || 5), speed: 1, frame: { key }, opacity: 1, fadeIn: 0.4, fadeOut: 0.4, whole: true });
    };

    // ------------------------------------------------------------------
    // Cutting
    // ------------------------------------------------------------------

    /** The part of an item between two times of the edit, as an item of its own (the same id: it is changed, or give it another). */
    function part(item, a, b, onMain) {
        const n = copy(item), speed = item.speed || 1, from = Math.max(a, item.start), to = Math.min(b, R.end(item)), end = R.end(item);
        const off = from - item.start;
        if (item.type === 'video' || item.type === 'audio') {
            n.in = item.in + off * speed;
            n.out = item.in + (to - item.start) * speed;
        } else {
            n.in = 0;
            n.out = to - from;
        }
        n.start = from;
        if (off > 0.001) {
            // its beginning was cut away: what happens there does not happen again
            if (n.keys) n.keys = n.keys.map((k) => Object.assign({}, k, { t: k.t - off }));
            if (n.enter) n.enter = { type: 'none', dur: 0 };
            if (n.fadeIn) n.fadeIn = 0;
            if (n.tanim) n.tanim = Object.assign({}, n.tanim, { in: 'none' });
            if (n.sticker) n.sticker.t0 = (Number(n.sticker.t0) || 0) + off;
            if (n.callout) n.callout.t0 = (Number(n.callout.t0) || 0) + off;
            if (n.frame) n.frame.t0 = (Number(n.frame.t0) || 0) + off;
            if (n.deck) n.deck.t0 = (Number(n.deck.t0) || 0) + off;
            if (n.text && n.text.revealAt) n.text.revealAt = Math.max(0, n.text.revealAt - off);
            if (n.shape && n.shape.drawIn) n.shape.drawIn = 0;
            if (n.sound && n.sound !== 'none') n.sound = 'none';
            delete n.trans;
        }
        if (to < end - 0.001) {
            if (n.exit) n.exit = { type: 'none', dur: 0 };
            if (n.fadeOut) n.fadeOut = 0;
            if (n.tanim) n.tanim = Object.assign({}, n.tanim, { out: 'none' });
            if (onMain === false || item.whole) delete n.whole;
        }
        return n;
    }
    /** Cuts an item in two at t (inside a change). The second part, or null when t is not in it. */
    function cut(track, item, t) {
        if (t - item.start < 0.04 || R.end(item) - t < 0.04) return null;
        const a = part(item, item.start, t), b = part(item, t, R.end(item));
        const root = rootOf(item);
        b.id = Studio.uid();
        if (item.type === 'video' || item.type === 'audio' || item.type === 'image') (a.root = root), (b.root = root);
        const i = track.items.indexOf(item);
        Object.keys(item).forEach((k) => delete item[k]);
        Object.assign(item, a);
        if (R.end(b) >= E.length() - 0.01 && b.type !== 'video' && a.whole) b.whole = true;
        track.items.splice(i + 1, 0, b);
        return b;
    }

    /** Cuts what is selected at the playhead; with nothing selected, the main video. */
    E.split = function () {
        const t = st.time;
        let list = E.picked().filter((f) => t > f.item.start + 0.04 && t < R.end(f.item) - 0.04 && !f.track.locked);
        if (!list.length) {
            const track = E.main(), item = track.items.find((i) => t > i.start + 0.04 && t < R.end(i) - 0.04);
            if (item && !track.locked) list = [{ item, track }];
        }
        if (!list.length) {
            toast('info', E.length() > 0 ? 'Move the playhead over a clip first: it is cut there.' : 'Open a video first.');
            return;
        }
        E.change(() => {
            const made = list.map((f) => cut(f.track, f.item, t)).filter(Boolean);
            if (made.length) {
                st.sel = made[0].id;
                st.also = new Set(made.slice(1).map((i) => i.id));
            }
        });
    };

    /** From the playhead: everything of the selected (or main) clip before it (-1) or after it (1) goes. */
    E.trimHere = function (side) {
        const t = st.time;
        let f = E.selected();
        if (!f || t <= f.item.start + 0.04 || t >= R.end(f.item) - 0.04) {
            const item = E.main().items.find((i) => t > i.start + 0.04 && t < R.end(i) - 0.04);
            f = item ? { item, track: E.main() } : null;
        }
        if (!f || f.track.locked) return;
        const at = f.track.type === 'main' && side < 0 && closing() ? f.item.start : null;
        E.change(() => {
            const n = side < 0 ? part(f.item, t, R.end(f.item)) : part(f.item, f.item.start, t);
            Object.keys(f.item).forEach((k) => delete f.item[k]);
            Object.assign(f.item, n);
        });
        if (at !== null) E.seek(at);
    };

    /**
     * Takes a stretch of time out of everything (inside a change): the layers
     * over it go or get shorter too. close: what comes after moves up; else it
     * stays where it is and a gap is left.
     */
    function takeOut(a, b, close) {
        const gap = close ? b - a : 0, to = close ? a : b, link = st.p.link !== false;
        for (const track of st.p.tracks) {
            const main = track.type === 'main';
            if (!main && !link) continue;
            const out = [];
            for (const item of track.items) {
                const s = item.start, e = R.end(item);
                if (!main && (item.whole || item.role === 'music')) {
                    out.push(item);
                } else if (e <= a + 1e-6) {
                    out.push(item);
                } else if (s >= b - 1e-6) {
                    item.start -= gap;
                    out.push(item);
                } else if (s < a && e > b) {
                    if (item.type === 'video' || item.type === 'audio') {
                        const one = part(item, s, a), two = part(item, b, e);
                        two.id = Studio.uid();
                        two.start = to;
                        one.root = two.root = rootOf(item);
                        out.push(one, two);
                    } else if (close) {
                        item.out -= gap;
                        out.push(item);
                    } else {
                        // over the whole stretch: its part before it, and the part after it
                        const one = part(item, s, a), two = part(item, b, e);
                        two.id = Studio.uid();
                        if (item.type === 'image') one.root = two.root = rootOf(item);
                        out.push(one, two);
                    }
                } else if (s < a) {
                    out.push(a - s >= 0.04 ? part(item, s, a) : null);
                } else if (e > b) {
                    const n = part(item, b, e);
                    n.start = to;
                    if (e - b >= 0.04) out.push(n);
                }
            }
            track.items = out.filter(Boolean);
        }
        if (close) for (const m of st.p.markers || []) if (m.t > a) m.t = Math.max(a, m.t - gap);
    }

    /**
     * Cuts parts of the video out ([[a, b], ...], times of the edit). opts.close:
     * what comes after moves up (else as Close gaps is set: with gaps kept, they
     * stay where they are).
     */
    E.cutOut = function (ranges, opts) {
        const close = opts && opts.close !== undefined ? !!opts.close : closing();
        const list = ranges.filter((r) => r[1] - r[0] > 0.02).sort((x, y) => y[0] - x[0]);
        if (!list.length) return 0;
        const gone = list.reduce((n, r) => n + r[1] - r[0], 0);
        const at = close ? list.reduce((t, [a, b]) => (t > b ? t - (b - a) : t > a ? a : t), st.time) : st.time;
        E.change(() => {
            list.forEach(([a, b]) => {
                takeOut(a, b, close);
                pack();
            });
            st.range = null;
        }, { linked: true });
        E.seek(at);
        return gone;
    };
    /** Keeps only the marked part (it moves to the start). */
    E.keepOnly = function (a, b) {
        E.cutOut([[b, E.length() + 1], [0, a]].filter((r) => r[1] - r[0] > 0.02), { close: true });
        E.seek(0);
    };
    /** Silence between two times: the clips are cut there and that part muted. */
    E.muteRange = function (a, b) {
        E.change(() => {
            muteBetween(a, b);
            st.range = null;
        });
    };
    /** The videos' own sound between two times, cut there and muted (inside a change). */
    function muteBetween(a, b) {
        for (const track of st.p.tracks) {
            if (track.type === 'audio') continue;
            for (const t of [a, b]) {
                const item = track.items.find((i) => i.type === 'video' && t > i.start + 0.04 && t < R.end(i) - 0.04);
                if (item) cut(track, item, t);
            }
            track.items.forEach((i) => {
                if (i.type === 'video' && i.start >= a - 0.05 && R.end(i) <= b + 0.05) i.muted = true;
            });
        }
    }
    E.muteBetween = muteBetween;

    /** In and out marks. */
    E.mark = function (side, t) {
        const at = clamp(t === undefined ? st.time : t, 0, E.length());
        const r = st.range || { a: 0, b: E.length() };
        if (side === 'a') st.range = { a: at, b: r.b > at + 0.05 ? r.b : Math.min(E.length(), at + 5) };
        else st.range = { a: r.a < at - 0.05 ? r.a : Math.max(0, at - 5), b: at };
        ui.timeline();
        ui.range();
    };
    E.setRange = function (r) {
        st.range = r && r.b - r.a > 0.05 ? r : null;
        ui.timeline();
        ui.range();
    };

    /** The quiet parts of the main video (times of the edit), or null while its sound is being read. */
    E.quietParts = function (opts) {
        const out = [];
        for (const item of E.main().items) {
            if (item.type !== 'video' || item.muted) continue;
            const m = E.media(item);
            if (!m || !m.hasAudio) continue;
            const list = A.silences(item.mediaId, { from: item.in, to: item.out, min: opts.min * (item.speed || 1), pad: opts.pad, level: opts.level });
            if (!list) return null;
            for (const [a, b] of list) {
                const x = item.start + (Math.max(a, item.in) - item.in) / (item.speed || 1), y = item.start + (Math.min(b, item.out) - item.in) / (item.speed || 1);
                if (y - x > 0.08) out.push([x, y]);
            }
        }
        return out;
    };

    // ------------------------------------------------------------------
    // Changing items
    // ------------------------------------------------------------------

    E.remove = function () {
        const list = E.picked().filter((f) => !f.track.locked);
        if (!list.length) return;
        E.change(() => {
            for (const f of list) f.track.items.splice(f.track.items.indexOf(f.item), 1);
            // the effects made for a clip that goes, over it, go too (unless another part of it is under them)
            for (const { item } of list) {
                if (item.type !== 'video' && item.type !== 'image') continue;
                for (const l of E.fxOf(item)) {
                    if (!(l.start < R.end(item) - 1e-3 && R.end(l) > item.start + 1e-3)) continue;
                    const other = E.fxClip(l), f = E.find(l.id);
                    if (other && other.item.start < R.end(l) - 1e-3 && R.end(other.item) > l.start + 1e-3) continue;
                    if (f && !f.track.locked) f.track.items.splice(f.track.items.indexOf(l), 1);
                }
            }
            st.sel = null;
            st.also.clear();
        });
    };

    let clipboard = null;
    E.copy = function () {
        const list = E.picked();
        if (!list.length) return false;
        const t0 = Math.min(...list.map((f) => f.item.start));
        clipboard = list.map((f) => ({ item: copy(f.item), main: f.track.type === 'main', off: f.item.start - t0 }));
        return true;
    };
    function fresh(item) {
        const n = copy(item);
        n.id = Studio.uid();
        delete n.root;
        return n;
    }
    /** Puts copies in (inside a change) and selects them. A clip's copy has copies of its effect layers. */
    function drop(list, at) {
        const made = [], pairs = [];
        const mains = list.filter((x) => x.main);
        if (mains.length) {
            const i = E.indexAt(at);
            let t = slot(i, at);
            E.main().items.splice(i, 0, ...mains.map((x) => {
                const n = fresh(x.item);
                n.start = t;
                t += R.len(n);
                made.push(n);
                pairs.push([x.item, n]);
                return n;
            }));
            pack();
        }
        for (const x of list) {
            if (x.main) continue;
            const n = fresh(x.item);
            n.start = Math.max(0, at + x.off);
            trackFor(n).items.push(n);
            made.push(n);
            pairs.push([x.item, n]);
        }
        copyFxLayers(pairs, made);
        st.sel = made[0] ? made[0].id : null;
        st.also = new Set(made.slice(1).map((i) => i.id));
    }
    /** pairs: [clip, its copy]. Each copy gets copies of the effect layers made for its clip (inside a change). */
    function copyFxLayers(pairs, made) {
        const copied = new Map(pairs.map(([a, n]) => [a.id, n]));
        for (const [a, n] of pairs) {
            if (n.type !== 'video' && n.type !== 'image') continue;
            // the layers over this part of the clip, not over others cut from it
            for (const l of E.fxOf(a).filter((x) => x.start < R.end(a) - 1e-3 && R.end(x) > a.start + 1e-3)) {
                const c = copied.get(l.id);
                if (c) c.on = n.id; // copied along with it
                else if (!made.includes(l)) {
                    const fx = fresh(l);
                    fx.on = n.id;
                    fx.start = Math.max(0, n.start + (l.start - a.start));
                    trackFor(fx).items.push(fx);
                }
            }
        }
    }
    /** A layer a little aside, keyframes and all, so its copy is seen. */
    function aside(item) {
        for (const p of [item.box, ...(item.keys || [])]) {
            if (!p) continue;
            if ('x' in p) p.x = Math.min(0.95, p.x + 0.03);
            if ('y' in p) p.y = Math.min(0.95, p.y + 0.04);
        }
    }
    E.paste = function () {
        if (!clipboard || !clipboard.length) return toast('info', 'Copy something first (Ctrl C).');
        E.change(() => drop(clipboard, st.time));
    };
    E.duplicate = function () {
        const list = E.picked();
        if (!list.length) return;
        const t0 = Math.min(...list.map((f) => f.item.start)), end = Math.max(...list.map((f) => R.end(f.item)));
        const main = list.some((f) => f.track.type === 'main');
        // a layer's copy lies over it, a little aside; a clip's right after it
        E.change(() => {
            drop(list.map((f) => ({ item: f.item, main: f.track.type === 'main', off: f.item.start - t0 })), main || list.every((f) => f.track.type === 'audio') ? end : t0);
            if (!main) E.picked().forEach((f) => f.item.box && aside(f.item));
        });
    };

    /**
     * A copy of the selected video or picture on a new layer row right over
     * it, at the same time. A main clip stays in the video and its copy covers
     * it, as big as it is seen; a layer's copy lies a little aside. A video's
     * copy is silent, so its sound is not heard twice.
     */
    E.copyToLayer = function () {
        const f = E.selected();
        if (!f || st.also.size || !(f.item.type === 'video' || f.item.type === 'image')) return toast('info', 'Select one video or picture first.');
        const { item, track } = f, tracks = st.p.tracks;
        let n = null;
        E.change(() => {
            n = fresh(item);
            n.start = item.start;
            if (n.type === 'video') {
                n.muted = true;
                delete n.detached;
            }
            if (track.type === 'main') asFullLayer(n);
            else aside(n);
            const row = E.newTrack(kindOf(n));
            tracks.splice(tracks.indexOf(track), 0, row);
            row.items.push(n);
            copyFxLayers([[item, n]], [n]);
            st.sel = n.id;
            st.also.clear();
        });
        show(n);
        // a main clip's copy looks just like it: say where it went
        const main = track.type === 'main', sound = n.type === 'video' && E.media(n) && E.media(n).hasAudio;
        if (main || sound) toast('info', 'The copy is on a new layer' + (main ? ', right over the clip' : '') + '.' + (sound ? ' Its sound is off, so you do not hear it twice (turn it on in its Sound settings).' : ''));
    };

    const LOOK_KEYS = ['look', 'lookAmount', 'adj', 'lut', 'filters', 'fx', 'crop', 'fit', 'zoom', 'mask', 'radius', 'shadow', 'border', 'blend', 'voice', 'volume', 'opacity'];
    let style = null;
    /** Copies how the selected item looks, for others of the same kind. */
    E.copyStyle = function () {
        const f = E.selected();
        if (!f) return;
        style = { type: f.item.type, keys: {} };
        LOOK_KEYS.forEach((k) => f.item[k] !== undefined && (style.keys[k] = copy(f.item[k])));
        if (f.item.text) {
            style.text = copy(f.item.text);
            ['body', 'label', 'answer', 'revealAt'].forEach((k) => delete style.text[k]);
        }
        ['enter', 'exit', 'tanim', 'loop'].forEach((k) => f.item[k] && (style.keys[k] = copy(f.item[k])));
        if (f.item.shape) style.shape = Object.assign(copy(f.item.shape), { key: undefined });
        if (f.item.blur) style.blur = copy(f.item.blur);
        // a promo card's look, colours and font (its words and what it is stay)
        if (f.item.callout) style.callout = { look: f.item.callout.look, col: f.item.callout.col ? copy(f.item.callout.col) : null, font: f.item.callout.font || null };
        toast('success', 'Its look is copied. Select another one and paste the look.');
    };
    E.canPasteStyle = () => !!style;
    E.pasteStyle = function () {
        const sort = (type) => (type === 'video' || type === 'image' ? 'pic' : type === 'audio' || type === 'sfx' ? 'audio' : type);
        const list = E.picked().filter((f) => style && sort(f.item.type) === sort(style.type));
        if (!list.length) return toast('info', 'Copy the look of the same kind of thing first.');
        E.change(() => list.forEach(({ item, track }) => {
            for (const k in style.keys) if (!(track.type === 'main' && (k === 'enter' || k === 'exit' || k === 'mask'))) item[k] = copy(style.keys[k]);
            if (style.text) Object.assign(item.text, copy(style.text));
            if (style.shape) Object.keys(style.shape).forEach((k) => style.shape[k] !== undefined && (item.shape[k] = style.shape[k]));
            if (style.blur) Object.assign(item.blur, copy(style.blur));
            if (style.callout && item.callout) {
                item.callout.look = style.callout.look;
                ['col', 'font'].forEach((k) => (style.callout[k] ? (item.callout[k] = copy(style.callout[k])) : delete item.callout[k]));
            }
        }));
    };

    /** A main clip onto a layer over the video (inside a change), at the time it was, or `time`. */
    E.lift = function (item, time, track) {
        const main = E.main();
        main.items.splice(main.items.indexOf(item), 1);
        pack();
        if (time !== undefined) item.start = Math.max(0, time);
        asLayer(item);
        if (track) E.settle(item, track);
        else trackFor(item).items.push(item);
    };
    /** A main clip's settings made a layer's: half the frame in the middle, round corners, fading in and out. */
    function asLayer(item) {
        item.box = { x: 0.5, y: 0.5, w: 0.5, rot: item.rot || 0 };
        ['fit', 'zoom', 'panX', 'panY', 'rot', 'trans', 'keys'].forEach((k) => delete item[k]);
        Object.assign(item, { radius: 0.04, enter: { type: 'fade', dur: 0.3 }, exit: { type: 'fade', dur: 0.3 } });
    }
    /**
     * A main clip's settings made a layer's that looks just as the clip does:
     * the part of its picture seen in the frame (as Fill or Whole, zoom and pan
     * show it) becomes the layer's crop, and the layer sits where that part is.
     */
    function asFullLayer(item) {
        const m = E.media(item), fa = st.p.width / st.p.height;
        const c = R.cropOf(item) || { x: 0, y: 0, w: 1, h: 1 };
        const own = m && m.width && m.height ? (m.width * c.w) / (m.height * c.h) : fa;
        const zoom = Number(item.zoom) || 1, cover = (item.fit || 'cover') === 'cover', wide = own > fa;
        const panX = item.panX === undefined ? 0.5 : Number(item.panX), panY = item.panY === undefined ? 0.5 : Number(item.panY);
        // the picture as it is drawn, in fractions of the frame (R.drawMain)
        const pw = (cover === wide ? own / fa : 1) * zoom, ph = (cover === wide ? 1 : fa / own) * zoom;
        const left = (1 - pw) * panX, top = (1 - ph) * panY;
        const x0 = Math.max(0, left), x1 = Math.min(1, left + pw), y0 = Math.max(0, top), y1 = Math.min(1, top + ph);
        let box = { x: 0.5, y: 0.5, w: 1 };
        if (x1 - x0 > 0.01 && y1 - y0 > 0.01) {
            const u0 = (x0 - left) / pw, u1 = (x1 - left) / pw, v0 = (y0 - top) / ph, v1 = (y1 - top) / ph;
            const k = { x: c.x + u0 * c.w, y: c.y + v0 * c.h, w: (u1 - u0) * c.w, h: (v1 - v0) * c.h };
            if (k.w < c.w - 1e-4 || k.h < c.h - 1e-4) item.crop = { l: k.x, t: k.y, r: Math.max(0, 1 - k.x - k.w), b: Math.max(0, 1 - k.y - k.h) };
            // a mirrored clip is drawn mirrored about the frame's middle
            const cx = (x0 + x1) / 2, cy = (y0 + y1) / 2;
            box = { x: item.flipX ? 1 - cx : cx, y: item.flipY ? 1 - cy : cy, w: x1 - x0 };
        }
        item.box = Object.assign(box, { rot: item.rot || 0 });
        ['fit', 'zoom', 'panX', 'panY', 'rot', 'trans', 'keys', 'radius', 'enter', 'exit'].forEach((k) => delete item[k]);
    }
    /** A layer into the main video, between its clips at `time`. */
    E.lower = function (item, track, time) {
        track.items.splice(track.items.indexOf(item), 1);
        ['box', 'radius', 'shadow', 'border', 'opacity', 'mask', 'blend', 'cutout', 'keys', 'enter', 'exit', 'sound', 'whole'].forEach((k) => delete item[k]);
        const m = E.media(item);
        Object.assign(item, { fit: m && m.width && Math.abs(m.width / m.height - st.p.width / st.p.height) > 0.02 ? 'blur' : 'cover', zoom: 1, panX: 0.5, panY: 0.5 });
        const at = time === undefined ? item.start : time, i = E.indexAt(at);
        item.start = slot(i, at);
        E.main().items.splice(i, 0, item);
    };
    E.toLayer = function () {
        const f = E.selected();
        if (!f || f.track.type !== 'main') return;
        const at = f.item.start;
        E.change(() => E.lift(f.item, at));
        show(f.item);
    };
    E.toMain = function () {
        const f = E.selected();
        if (!f || f.track.type !== 'overlay' || kindOf(f.item) !== 'pic') return;
        E.change(() => E.lower(f.item, f.track));
    };

    /** Can this clip's sound be taken off it? (a video with sound that plays it) */
    E.canDetach = (item) => {
        const m = item && item.type === 'video' && !item.muted ? E.media(item) : null;
        return !!m && !!m.hasAudio;
    };
    /** The clips its sound was taken from, and the sound taken off a clip (any part of either): { clips, sounds }. */
    E.detachedOf = function (item) {
        const ref = item && (item.type === 'audio' ? item.from : item.detached ? rootOf(item) : null);
        const out = { clips: [], sounds: [] };
        if (!ref) return out;
        for (const t of st.p.tracks) {
            for (const i of t.items) {
                if (i.type === 'video' && i.detached && rootOf(i) === ref) out.clips.push(i);
                else if (i.type === 'audio' && i.from === ref) out.sounds.push(i);
            }
        }
        return out;
    };

    /**
     * Detach audio: the sound of the selected video clips on a row of its own,
     * under them, to move, cut, change or delete apart from the picture. The
     * clips go quiet (E.attach puts it back).
     */
    E.detach = function () {
        let list = E.picked().filter((f) => E.canDetach(f.item));
        if (!list.length) {
            const f = E.selected();
            if (f && E.detachedOf(f.item).sounds.length) return toast('info', 'Its sound is on a row of its own already. Attach it again to put it back.');
            return toast('info', 'Select a video clip with sound first.');
        }
        E.change(() => {
            const made = [];
            for (const f of list) {
                const v = f.item;
                const n = { id: Studio.uid(), type: 'audio', mediaId: v.mediaId, role: 'voice', from: rootOf(v), start: v.start, in: v.in, out: v.out, speed: v.speed || 1, volume: v.volume === undefined ? 1 : v.volume };
                ['fadeIn', 'fadeOut', 'voice', 'pitch'].forEach((k) => v[k] && (n[k] = v[k]));
                v.muted = true;
                v.detached = true;
                trackFor(n).items.push(n);
                made.push(n);
            }
            st.sel = made[0].id;
            st.also = new Set(made.slice(1).map((i) => i.id));
        });
        toast('success', list.length > 1 ? 'Their sound is on a row of its own now.' : 'Its sound is on a row of its own now: move it, cut it or delete it apart from the picture.');
    };

    /** Attach audio: the sound taken off a clip goes back into it (where the clip is), and the clip plays it again. */
    E.attach = function (item) {
        const f = item ? { item } : E.selected();
        const { clips, sounds } = E.detachedOf(f && f.item);
        if (!clips.length) return toast('info', sounds.length ? 'The video this sound was taken from is not on the timeline any more.' : 'Select a video clip whose sound was detached, or that sound.');
        E.change(() => {
            const volume = sounds.length ? sounds[0].volume : undefined;
            for (const s of sounds) {
                const at = E.find(s.id);
                if (at && !at.track.locked) at.track.items.splice(at.track.items.indexOf(s), 1);
            }
            for (const c of clips) {
                delete c.muted;
                delete c.detached;
                if (volume !== undefined) c.volume = volume;
            }
            st.sel = clips[0].id;
            st.also = new Set(clips.slice(1).map((i) => i.id));
        });
        toast('success', 'The sound is back in the video.');
    };

    /** Closes the gap in the main video at t (or the next one after t): the clips after it move up; with link on, what is over them too. */
    E.closeGap = function (t) {
        const list = E.main().items, i = list.findIndex((x) => x.start > t - 1e-6);
        if (i < 0) return;
        const d = list[i].start - (i > 0 ? R.end(list[i - 1]) : 0);
        if (d < 0.01) return;
        E.change(() => {
            for (let k = i; k < list.length; k++) list[k].start -= d;
        });
    };

    /** Close gaps on (the clips close up, now and from now on) or off (they keep their places). */
    E.setCloseGaps = function (on) {
        E.change(() => {
            if (on) delete st.p.closeGaps;
            else st.p.closeGaps = false;
        });
    };

    /** The picture at the playhead stands still for some seconds (a photo put in there). */
    E.freeze = async function (seconds) {
        const track = E.main(), item = track.items.find((i) => R.isActive(i, st.time));
        if (!item || item.type !== 'video') return toast('info', 'Put the playhead on a video of the main track first.');
        const p = players.get(item.id);
        if (!p || !p.el.videoWidth) return;
        const c = document.createElement('canvas');
        c.width = p.el.videoWidth;
        c.height = p.el.videoHeight;
        c.getContext('2d').drawImage(p.el, 0, 0);
        const blob = await Studio.Export.picture(c, 'image/png');
        const m = await M.add(new File([blob], 'Still at ' + Studio.time(st.time).replace(/:/g, '.') + '.png', { type: 'image/png' }));
        const t = st.time;
        E.change(() => {
            const at = track.items.indexOf(item);
            const second = cut(track, item, t);
            const n = Object.assign(copy(item), { id: Studio.uid(), type: 'image', mediaId: m.id, in: 0, out: seconds, speed: 1 });
            ['root', 'keys', 'trans', 'voice', 'muted'].forEach((k) => delete n[k]);
            const pose = R.keyed(item, t);
            ['zoom', 'panX', 'panY', 'rot'].forEach((k) => pose[k] !== undefined && (n[k] = pose[k]));
            track.items.splice(second || t - item.start > 0.1 ? at + 1 : at, 0, n);
            st.sel = n.id;
            st.also.clear();
        });
        ui.media();
    };

    /** Another file in the place of this one, everything else as it was. */
    E.replace = function (item, id) {
        const m = M.items.get(id);
        if (!m || (m.kind === 'audio') !== (item.type === 'audio')) return toast('warning', 'Pick the same kind of file.');
        E.change(() => {
            const len = R.len(item);
            item.mediaId = id;
            item.type = m.kind;
            delete item.root;
            if (m.kind === 'image') Object.assign(item, { in: 0, out: len, speed: 1 });
            else Object.assign(item, { in: 0, out: Math.min(m.pictureEnd || m.duration, len * (item.speed || 1)) });
            if (item.box) item.cutout = !!m.alpha;
        });
    };

    /** How fast a clip plays; what it shows stays the same. */
    E.setSpeed = (item, speed) => E.change(() => (item.speed = clamp(speed, 0.1, 10)), { inspector: false });

    E.addMarker = function () {
        const list = st.p.markers, near = list.find((m) => Math.abs(m.t - st.time) < 0.05);
        E.change(() => (near ? list.splice(list.indexOf(near), 1) : list.push({ t: st.time })));
    };

    /** Another shape for the picture: 16:9, 9:16... Clips that do not fit get a blurred edge. */
    E.resize = function (w, h, how) {
        E.change(() => {
            const same = Math.abs(w / h - st.p.width / st.p.height) < 0.01;
            st.p.width = w;
            st.p.height = h;
            if (!same) {
                for (const item of E.main().items) {
                    const m = E.media(item);
                    const fits = m && m.width && Math.abs(m.width / m.height - w / h) < 0.02;
                    item.fit = fits ? 'cover' : how || 'blur';
                }
            }
        });
        st.sized = true;
        E.fitStage();
    };

    /** Texts from a subtitle file (SRT or VTT), one per line of speech, in a look that is the same for all. */
    E.addSubtitles = function (text, preset) {
        const list = [];
        const clock = (s) => {
            const m = /(?:(\d+):)?(\d+):(\d+)[.,](\d+)/.exec(s);
            return m ? Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]) + Number('0.' + m[4]) : null;
        };
        for (const block of String(text).replace(/\r/g, '').split(/\n\s*\n/)) {
            const lines = block.split('\n'), i = lines.findIndex((l) => l.includes('-->'));
            if (i < 0) continue;
            const [a, b] = lines[i].split('-->').map(clock);
            const body = lines.slice(i + 1).join('\n').replace(/<[^>]+>/g, '').replace(/\{[^}]+\}/g, '').trim();
            if (a === null || b === null || !body || b <= a) continue;
            list.push({ a, b, body });
        }
        if (!list.length) throw new Error('No subtitles were found in this file. Use an .srt or .vtt file.');
        E.change(() => {
            const track = E.newTrack('text');
            track.name = 'Subtitles';
            for (const s of list.slice(0, 5000)) {
                const item = E.addText(preset, { quiet: true, time: s.a, len: Math.max(0.2, s.b - s.a) });
                Object.assign(item, { enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 } });
                item.text.body = s.body;
                track.items.push(item);
            }
            st.p.tracks.unshift(track);
            st.sel = track.items[0].id;
            st.also.clear();
        });
        return list.length;
    };

    // ------------------------------------------------------------------
    // Starting
    // ------------------------------------------------------------------

    E.init = function () {
        canvas = document.getElementById('edCanvas');
        ctx2d = canvas.getContext('2d', { alpha: false });
        initHandles();
        new ResizeObserver(() => E.fitStage()).observe(document.getElementById('edStage'));
        document.addEventListener('fullscreenchange', () => E.fitStage());
        M.onChange = (what) => {
            if (what !== 'shots') E.talk = st.p ? A.talk(st.p) : null;
            E.redraw();
            ui.timeline(what || 'files');
        };
        window.addEventListener('beforeunload', (e) => {
            if (!st.dirty && !E.busy) return;
            E.save();
            if (E.busy) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && st.dirty) E.save();
        });
        requestAnimationFrame(loop);
    };
})();
