/*
 * Meetly meeting room: the Studio's scenes, sources and audio mixer panel
 * (window.Meet.studio), above the classic Studio sections in the side panel,
 * and the stage editor: drag and resize handles drawn on a layer over the
 * stage (never in the recording), and the Studio mode's preview.
 *
 *   Scenes     switch with a Cut, a Fade or a bumper video (keys 1-9), add, duplicate,
 *              rename, reorder, delete, save as a template, add from a template
 *   Sources    add People, cameras, screens, pictures, clips, text, colour
 *              blocks, lower thirds, the timer, banner and card; the layers
 *              list (order, show/hide, lock) and the selected source's
 *              properties (position, size, opacity, crop, fit, ...)
 *   Mixer      a fader, mute and live level per channel (meet-mixer.js)
 *
 * Studio mode: the scene being edited shows over the stage as a preview
 * (with a small live picture in the corner); Go live puts it on air. On a
 * phone the panel switches scenes and has the mixer; building scenes is for
 * a computer.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const SC = Meet.scenes;
    const MX = Meet.mixer;
    const BU = Meet.bumpers || null; // bumpers between scenes (meet-bumpers.js, loaded before this file)
    const M = Meet.media;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const $ = (id) => document.getElementById(id);
    const qsa = (sel, root) => Array.from((root || document).querySelectorAll(sel));
    if (!SC || !S) return;

    // positions are shown in pixels of the stage at 1080p in its shape (1920 x 1080, or 1080 x 1920 standing up)
    const refW = () => S.stageSize(1080).w, refH = () => S.stageSize(1080).h;
    const round = SC.round;
    const PREF = 'meet:studio';
    const prefs = (function () {
        const def = { tr: 'fade', dur: 0.6, studio: false, ruler: false, grid: false, gridKind: 'thirds', outside: false, seats: true, open: { scenes: 1, sources: 1, mixer: 0 } };
        try {
            const p = Object.assign(def, JSON.parse(localStorage.getItem(PREF) || '{}'));
            p.open = Object.assign({ scenes: 1, sources: 1, mixer: 0 }, p.open || {});
            return p;
        } catch (e) {
            return def;
        }
    })();
    /** The Studio's transition: fade | cut | bump (a bumper video, meet-bumpers.js). */
    const trNow = () => (prefs.tr === 'cut' || (prefs.tr === 'bump' && BU) ? prefs.tr : 'fade');
    function savePrefs() {
        try {
            localStorage.setItem(PREF, JSON.stringify(prefs));
        } catch (e) { /* not kept */ }
    }
    const phone = () => !!Meet.mobile || window.matchMedia('(max-width: 760px)').matches;
    const canLibrary = () => !!(C.studio && window.Studio && Studio.routes && Studio.routes.library && C.rec && C.rec.mediaLink);
    const templatesUrl = () => (C.studio && C.studio.routes && C.studio.routes.templates) || null;
    const presetsUrl = () => (C.studio && C.studio.routes && C.studio.routes.presets) || null;

    /** The panel's state; plugins (SC.register) also get addItem, mutate, pushUndo, renderSoon, edited, findItem. */
    const ST = Meet.studio = { editId: null, sel: null, editing: false, menuFor: null, ask: null, pick: null, tpl: null, presets: null };
    let inRoom = false;

    // ------------------------------------------------------------------
    // The model: which scene is edited, edits, undo
    // ------------------------------------------------------------------

    const liveId = () => (SC.live() || {}).id;
    function edited() {
        return SC.byId(S.scene, ST.editId) || SC.live();
    }
    function sceneIn(sc, id) {
        return (sc.scenes || []).find((x) => x.id === id) || null;
    }
    function findItem(id) {
        for (const s of SC.list(S.scene)) for (const it of s.items || []) if (it.id === id) return { scene: s, item: it };
        return null;
    }
    const isTyping = (el) => {
        const tag = ((el && el.tagName) || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || !!(el && el.isContentEditable);
    };

    const undoStack = [], redoStack = [];
    // undo covers the scenes' sources; each scene's own look (st) stays as it is now
    const snap = () => JSON.stringify(SC.list(S.scene), (k, v) => (k.charAt(0) === '_' || k === 'st' ? undefined : v));
    function pushUndo() {
        const s = snap();
        if (undoStack[undoStack.length - 1] !== s) {
            undoStack.push(s);
            if (undoStack.length > 40) undoStack.shift();
        }
        redoStack.length = 0;
    }
    function restore(json) {
        const scenes = JSON.parse(json);
        Meet.editScene((sc) => {
            const now = new Map((sc.scenes || []).map((x) => [x.id, x]));
            for (const s of scenes) {
                const cur = now.get(s.id);
                if (cur && cur.st) s.st = cur.st;
                else delete s.st;
            }
            sc.scenes = scenes;
            if (!scenes.some((x) => x.id === sc.live)) SC.goLive(sc, scenes[0].id, 'cut');
        });
    }
    function undo() {
        const cur = snap();
        while (undoStack.length && undoStack[undoStack.length - 1] === cur) undoStack.pop();
        if (!undoStack.length) return;
        redoStack.push(cur);
        restore(undoStack.pop());
    }
    function redo() {
        if (!redoStack.length) return;
        undoStack.push(snap());
        restore(redoStack.pop());
    }

    /** A Studio edit: everyone gets it (meet-ui.js editScene), the scenes stored first if they were not yet. */
    function edit(fn, opts) {
        if (!Meet.isHost() || !Meet.editScene) return;
        if (!(opts && opts.noUndo)) pushUndo();
        Meet.editScene((sc) => {
            SC.ensure(sc);
            fn(sc);
        });
    }
    /** The scenes stored in the stage (a room's first edit turns its classic stage into the main scene). */
    function ensureStored() {
        if (!SC.has(S.scene) && Meet.editScene) Meet.editScene((sc) => SC.ensure(sc));
    }
    // a drag or a slider changes this browser's stage at once and reaches the others ~8 times a second
    let commitTimer = null;
    function commitSoon() {
        if (commitTimer) return;
        commitTimer = setTimeout(() => {
            commitTimer = null;
            Meet.editScene(() => null);
        }, 120);
    }
    function commitNow() {
        clearTimeout(commitTimer);
        commitTimer = null;
        Meet.editScene(() => null);
    }
    function mutate(id, fn, now) {
        ensureStored();
        const f = findItem(id);
        if (!f) return;
        fn(f.item, f.scene);
        if (now) commitNow();
        else commitSoon();
    }

    let switching = false; // a bumper's video is getting ready
    async function goLive(id, kind) {
        const before = liveId();
        if (!id || id === before || switching) return;
        const left = SC.bumping();
        if (left > 0) {
            Meet.toast('info', 'A bumper is playing. Switch again in ' + Math.ceil(left) + ' s.');
            return;
        }
        // the scene's own way in, else the Studio's transition (Fade, Cut or Bumper: meet-bumpers.js)
        const how = kind ? { kind } : BU ? BU.into(SC.byId(S.scene, id), prefs.tr) : { kind: prefs.tr === 'cut' ? 'cut' : 'fade' };
        if (how.missing) Meet.toast('info', 'No bumper video picked yet, so this switch faded. Pick one under Scenes › Bumper.');
        if (how.kind === 'bump') {
            switching = true;
            const ok = await BU.ready(how.bump, 2500).finally(() => (switching = false));
            if (liveId() !== before) return; // someone else switched meanwhile
            if (!ok) {
                Meet.toast('error', 'The bumper video didn’t load, so the scene changed with a fade.');
                how.kind = 'fade';
            }
        }
        const bump = how.kind === 'bump' ? { id: how.bump.id, d: how.bump.d, c: how.bump.c } : null;
        edit((sc) => SC.goLive(sc, id, how.kind, prefs.dur, bump), { noUndo: true });
        // Studio mode: the scene that was live comes into the preview, ready to change
        ST.editId = prefs.studio ? before : id;
        if (ST.sel && !(edited().items || []).some((it) => it.id === ST.sel)) ST.sel = null;
        renderSoon();
    }
    function pickScene(id) {
        if (prefs.studio && !phone()) {
            ST.editId = id;
            ST.sel = null;
            renderSoon();
        } else {
            goLive(id);
        }
    }

    // ------------------------------------------------------------------
    // Scenes
    // ------------------------------------------------------------------

    function addScene() {
        if (SC.list(S.scene).length >= SC.MAX_SCENES) {
            Meet.toast('warning', 'A room can have ' + SC.MAX_SCENES + ' scenes. Delete one you no longer need first.');
            return;
        }
        let id = null;
        const from = edited().id;
        edit((sc) => {
            id = SC.uid('s', sc);
            // it starts with the look of the scene it was made from; its effects, music and media are its own
            const st = SC.ownCopy(sc, from, { lookOnly: true }) || SC.ownCopy(sc, sc.live, { lookOnly: true }) || {};
            sc.scenes.push({ id, n: 'Scene ' + (sc.scenes.length + 1), items: [SC.newItem('people', {}, sc)], st });
        });
        afterNewScene(id);
    }
    /** A scene holding a picture reel over the whole stage; the picker opens to fill it. */
    function addReelScene() {
        if (!canLibrary() || !SC.TYPES.reel) return;
        if (SC.list(S.scene).length >= SC.MAX_SCENES) {
            Meet.toast('warning', 'A room can have ' + SC.MAX_SCENES + ' scenes. Delete one you no longer need first.');
            return;
        }
        let id = null, rid = null;
        const from = edited().id;
        edit((sc) => {
            id = SC.uid('s', sc);
            const st = SC.ownCopy(sc, from, { lookOnly: true }) || SC.ownCopy(sc, sc.live, { lookOnly: true }) || {};
            const it = SC.newItem('reel', {}, sc);
            rid = it.id;
            const n = sc.scenes.filter((x) => /^Picture reel( \d+)?$/.test(x.n || '')).length;
            sc.scenes.push({ id, n: 'Picture reel' + (n ? ' ' + (n + 1) : ''), items: [it], st });
        });
        afterNewScene(id);
        if (!id) return;
        ST.sel = rid;
        prefs.open.sources = 1;
        savePrefs();
        openPicker('image', null, rid);
    }
    function afterNewScene(id) {
        if (!id) return;
        if (!prefs.studio && !phone()) {
            prefs.studio = true; // a new scene is built in the preview, not on air
            savePrefs();
            Meet.toast('info', 'Studio mode is on: build the new scene in the preview, then press Go live.');
        }
        ST.editId = id;
        ST.sel = null;
        renderSoon();
    }
    /**
     * Ready-made arrangements of seats ("Person 1", "Person 2", ...): boxes
     * as fractions of the stage, filled in the order people join.
     */
    const SEATS = {
        two: { label: '2 people side by side', boxes: () => gridBoxes(2, 1) },
        three: { label: '3 people in a row', boxes: () => gridBoxes(3, 1) },
        four: { label: '4 people, 2 × 2', boxes: () => gridBoxes(2, 2) },
        six: { label: '6 people, 3 × 2', boxes: () => gridBoxes(3, 2) },
        nine: { label: '9 people, 3 × 3', boxes: () => gridBoxes(3, 3) },
        host3: { label: 'Person 1 big, 3 beside', boxes: () => bigAndSide(3) },
        host4: { label: 'Person 1 big, 4 below', boxes: () => bigAndBelow(4) },
    };
    const M_ = 0.025, G_ = 0.015; // the margin around and the gap between boxes
    function gridBoxes(cols, rows) {
        const w = (1 - 2 * M_ - (cols - 1) * G_) / cols, h = (1 - 2 * M_ * (S.W / S.H) - (rows - 1) * G_ * (S.W / S.H)) / rows;
        const out = [];
        for (let r = 0; r < rows; r++) for (let c = 0; c < cols; c++) out.push([M_ + c * (w + G_), M_ * (S.W / S.H) + r * (h + G_ * (S.W / S.H)), w, h]);
        return out;
    }
    function bigAndSide(n) {
        const my = M_ * (S.W / S.H), gy = G_ * (S.W / S.H);
        const sw = 0.26, bw = 1 - 2 * M_ - G_ - sw;
        const sh = (1 - 2 * my - (n - 1) * gy) / n;
        const out = [[M_, my, bw, 1 - 2 * my]];
        for (let i = 0; i < n; i++) out.push([M_ + bw + G_, my + i * (sh + gy), sw, sh]);
        return out;
    }
    function bigAndBelow(n) {
        const my = M_ * (S.W / S.H), gy = G_ * (S.W / S.H);
        const sh = 0.24, bh = 1 - 2 * my - gy - sh;
        const sw = (1 - 2 * M_ - (n - 1) * G_) / n;
        const out = [[M_, my, 1 - 2 * M_, bh]];
        for (let i = 0; i < n; i++) out.push([M_ + i * (sw + G_), my + bh + gy, sw, sh]);
        return out;
    }
    async function addSeatScene() {
        if (SC.list(S.scene).length >= SC.MAX_SCENES) {
            Meet.toast('warning', 'A room can have ' + SC.MAX_SCENES + ' scenes. Delete one you no longer need first.');
            return;
        }
        const key = await Meet.ask({
            title: 'A scene with seats',
            body: 'Each box is a seat: Person 1 is the first to join (usually you), Person 2 the second, and so on. People drop into their box as they arrive; you can move anyone to another seat afterwards.',
            select: { label: 'Arrangement', options: Object.keys(SEATS).map((k) => [k, SEATS[k].label]), value: 'three' },
            ok: 'Add scene',
        });
        if (!key || !SEATS[key]) return;
        let id = null;
        const from = edited().id;
        edit((sc) => {
            id = SC.uid('s', sc);
            const st = SC.ownCopy(sc, from, { lookOnly: true }) || {};
            const items = SEATS[key].boxes().map((b, i) => Object.assign(SC.newItem('cam', { who: 'slot:' + (i + 1), rad: 0.04 }, sc), { x: round(b[0]), y: round(b[1]), w: round(b[2]), h: round(b[3]) }));
            // ids must differ: newItem picks one against the stage, not against this new list
            const seen = new Set();
            for (const it of items) {
                while (seen.has(it.id)) it.id = SC.uid('i', sc) + seen.size;
                seen.add(it.id);
            }
            sc.scenes.push({ id, n: SEATS[key].label.replace(/^(\d+) people.*$/, '$1 seats').replace(/^Person 1 big.*$/, 'Host and guests'), items, st });
        });
        SC.seatPeople();
        afterNewScene(id);
    }
    function duplicateScene(id) {
        const src = SC.byId(S.scene, id);
        if (!src) return;
        if (SC.list(S.scene).length >= SC.MAX_SCENES) {
            Meet.toast('warning', 'A room can have ' + SC.MAX_SCENES + ' scenes.');
            return;
        }
        let nid = null;
        edit((sc) => {
            const copy = SC.copyScene(sceneIn(sc, id) || src, sc, (src.n || 'Scene') + ' copy');
            const st = SC.ownCopy(sc, id);
            if (st) copy.st = st;
            nid = copy.id;
            sc.scenes.splice(sc.scenes.findIndex((x) => x.id === id) + 1, 0, copy);
        });
        afterNewScene(nid);
    }
    function moveScene(id, by) {
        edit((sc) => {
            const i = sc.scenes.findIndex((x) => x.id === id), j = i + by;
            if (i < 0 || j < 0 || j >= sc.scenes.length) return;
            const [s] = sc.scenes.splice(i, 1);
            sc.scenes.splice(j, 0, s);
        });
    }
    function deleteScene(id) {
        const list = SC.list(S.scene);
        if (list.length <= 1) {
            Meet.toast('info', 'A room keeps at least one scene.');
            return;
        }
        edit((sc) => {
            const i = sc.scenes.findIndex((x) => x.id === id);
            if (i < 0) return;
            if (sc.live === id) SC.goLive(sc, sc.scenes[i === 0 ? 1 : i - 1].id, 'cut');
            sc.scenes.splice(i, 1);
            if (sc.tr && sc.tr.f === id) delete sc.tr.f;
        });
        if (ST.editId === id) ST.editId = liveId();
        ST.menuFor = null;
        renderSoon();
    }
    function renameScene(id, name) {
        name = String(name || '').trim().slice(0, 60);
        if (!name) return;
        edit((sc) => {
            const s = sceneIn(sc, id);
            if (s) s.n = name;
        });
    }

    // ------------------------------------------------------------------
    // Templates (the account's, kept on the server)
    // ------------------------------------------------------------------

    const cleanCopy = (o) => JSON.parse(JSON.stringify(o, (k, v) => (k.charAt(0) === '_' ? undefined : v)));
    async function loadTemplates() {
        const url = templatesUrl();
        if (!url) return;
        ST.tpl = 'loading';
        renderScenes();
        try {
            const res = await Studio.get(url);
            ST.tpl = res.data || [];
        } catch (e) {
            ST.tpl = { error: e.message };
        }
        renderScenes();
    }
    async function saveTemplate(sceneId, name) {
        const url = templatesUrl();
        const s = SC.byId(S.scene, sceneId);
        if (!url || !s) return;
        name = String(name || '').trim().slice(0, 80);
        if (!name) return;
        try {
            // the scene's look comes along (its effects, music and media belong to this meeting)
            const st = SC.ownCopy(S.scene, s.id, { lookOnly: true });
            await Studio.api('POST', url, { name, scene: Object.assign({ n: s.n, items: cleanCopy(s.items || []) }, st ? { st } : {}, s.af ? { af: cleanCopy(s.af) } : {}) });
            Meet.toast('success', 'Saved as the template “' + name + '”. Add it to any room from Templates.');
            if (Array.isArray(ST.tpl)) loadTemplates();
        } catch (e) {
            Meet.toast('error', e.message);
        }
    }
    function addFromTemplate(tid) {
        const t = Array.isArray(ST.tpl) && ST.tpl.find((x) => String(x.id) === String(tid));
        if (!t || !t.scene) return;
        if (SC.list(S.scene).length >= SC.MAX_SCENES) {
            Meet.toast('warning', 'A room can have ' + SC.MAX_SCENES + ' scenes.');
            return;
        }
        let nid = null;
        edit((sc) => {
            const copy = SC.copyScene(t.scene, sc, t.name);
            nid = copy.id;
            sc.scenes.push(copy);
        });
        Meet.toast('success', 'Added “' + t.name + '” as a new scene.');
        afterNewScene(nid);
        SC.renewLinks();
    }
    async function deleteTemplate(tid) {
        const url = templatesUrl();
        if (!url) return;
        try {
            await Studio.api('DELETE', url + '/' + encodeURIComponent(tid));
            if (Array.isArray(ST.tpl)) ST.tpl = ST.tpl.filter((x) => String(x.id) !== String(tid));
            renderScenes();
        } catch (e) {
            Meet.toast('error', e.message);
        }
    }

    // ------------------------------------------------------------------
    // Presets: the whole Studio setup (every scene with its own look), kept
    // on the server to load into any of the account's rooms
    // ------------------------------------------------------------------

    /** This room's Studio setup as a preset: {v, live, scenes: [{n, items, st, tin?, af?}], sponsors?, sponsorSet?, ctas?, bumpers?, bump?}. */
    function presetOf() {
        const sc = S.scene, list = SC.list(sc), live = liveId();
        const out = {
            v: 1,
            live: Math.max(0, list.findIndex((x) => x.id === live)),
            scenes: list.map((x) => {
                const st = SC.ownCopy(sc, x.id) || {};
                // effects that end by themselves (greetings) belong to this meeting
                if (st.overlays) st.overlays = st.overlays.filter((o) => (Number(o.out) || 0) >= 1e5);
                return Object.assign({ n: x.n, items: cleanCopy(x.items || []), st }, x.tin ? { tin: x.tin } : {}, x.af ? { af: cleanCopy(x.af) } : {});
            }),
        };
        // bumpers between scenes (meet-bumpers.js): which ones, and the one the Bumper transition plays
        if (Array.isArray(sc.bumpers) && sc.bumpers.length) {
            out.bumpers = cleanCopy(sc.bumpers);
            if (sc.bump) out.bump = sc.bump;
        }
        if (Array.isArray(sc.sponsors) && sc.sponsors.length) out.sponsors = cleanCopy(sc.sponsors);
        if (sc.sponsorSet) out.sponsorSet = cleanCopy(sc.sponsorSet);
        // calls to action: their words, look and timing (not whether they run: that's this meeting's)
        if (Array.isArray(sc.ctas) && sc.ctas.length) out.ctas = cleanCopy(sc.ctas).map((c) => Object.assign(c, { run: undefined, once: undefined }));
        return out;
    }
    /** A preset scene's own settings, made fresh for this room's clock: effects start now, music and clips from the beginning. */
    function freshLook(st, t) {
        if (!st) return undefined;
        st = cleanCopy(st);
        if (Array.isArray(st.overlays)) st.overlays = st.overlays.filter((o) => (Number(o.out) || 0) >= 1e5).map((o) => Object.assign(o, { start: t, id: Meet.uid('o') }));
        if (st.banner) st.banner.start = t;
        const reset = (m) => {
            if (!m) return;
            m.startedAt = m.pausedAt = t;
            m.ap = 1;
        };
        reset(st.music);
        for (const m of st.media || []) if (m.kind === 'video') reset(m);
        return st;
    }
    async function loadPresets() {
        const url = presetsUrl();
        if (!url) return;
        ST.presets = 'loading';
        renderScenes();
        try {
            const res = await Studio.get(url);
            ST.presets = res.data || [];
        } catch (e) {
            ST.presets = { error: e.message };
        }
        renderScenes();
    }
    async function savePreset() {
        const url = presetsUrl();
        if (!url) return;
        const name = await Meet.ask({ title: 'Save the Studio as a preset', body: 'Every scene with its sources, look, effects, music and banner, your bumpers and your sponsors’ logos. Load it in any of your rooms from Presets.', input: { label: 'Preset name', value: (Meet.room && Meet.room.title) || '', maxlength: 80 }, ok: 'Save preset' });
        if (name === null || !String(name).trim()) return;
        try {
            const res = await Studio.api('POST', url, { name: String(name).trim().slice(0, 80), preset: presetOf() });
            Meet.toast('success', res.message || 'Preset saved.');
            if (ST.presets !== null) loadPresets();
        } catch (e) {
            Meet.toast('error', e.message);
        }
    }
    async function loadPreset(pid) {
        const row = Array.isArray(ST.presets) && ST.presets.find((x) => String(x.id) === String(pid));
        const p = row && row.preset;
        if (!p || !Array.isArray(p.scenes) || !p.scenes.length) return;
        const ok = await Meet.ask({ title: 'Load “' + row.name + '”?', body: 'This room’s scenes, with their looks, effects, music and banners, are replaced by the preset’s. People, chat and recordings stay as they are.', ok: 'Load preset' });
        if (!ok) return;
        edit((sc) => {
            const t = Meet.stageT();
            const made = { scenes: [] };
            for (const x of p.scenes.slice(0, SC.MAX_SCENES)) {
                const copy = SC.copyScene({ n: x.n, items: x.items || [] }, made, x.n);
                if (x.tin) copy.tin = String(x.tin).slice(0, 40);
                if (x.af && typeof x.af === 'object') copy.af = cleanCopy(x.af);
                const st = freshLook(x.st, t);
                if (st) copy.st = st;
                made.scenes.push(copy);
            }
            const live = made.scenes[clamp(Number(p.live) || 0, 0, made.scenes.length - 1)];
            sc.scenes = made.scenes;
            sc.live = live.id;
            delete sc.tr;
            if (live.st) SC.swapLook(sc, null, live, t);
            if (p.sponsors) sc.sponsors = cleanCopy(p.sponsors);
            if (p.sponsorSet) sc.sponsorSet = cleanCopy(p.sponsorSet);
            if (Array.isArray(p.bumpers) && p.bumpers.length) {
                sc.bumpers = cleanCopy(p.bumpers).slice(0, BU ? BU.MAX : 8);
                if (p.bump) sc.bump = p.bump;
                else delete sc.bump;
            }
            if (Array.isArray(p.ctas)) sc.ctas = cleanCopy(p.ctas).slice(0, 12).map((c) => Object.assign(c, { id: Meet.uid('cta'), run: undefined, once: undefined }));
        });
        ST.editId = liveId();
        ST.sel = null;
        ST.presets = null;
        undoStack.length = 0;
        redoStack.length = 0;
        renderSoon();
        SC.renewLinks();
        SC.seatPeople();
        Meet.toast('success', 'Loaded the preset “' + row.name + '”.');
    }
    async function deletePreset(pid) {
        const url = presetsUrl();
        if (!url) return;
        try {
            await Studio.api('DELETE', url + '/' + encodeURIComponent(pid));
            if (Array.isArray(ST.presets)) ST.presets = ST.presets.filter((x) => String(x.id) !== String(pid));
            renderScenes();
        } catch (e) {
            Meet.toast('error', e.message);
        }
    }
    function renderPresets() {
        const t = ST.presets;
        if (t === null) return '';
        let h = '<div class="mt-pro-tpl"><div class="mt-pro-row"><strong>Your presets</strong><button type="button" class="mt-icon-btn ms-auto" data-pro="preset-close" aria-label="Close"><i class="bx bx-x"></i></button></div>'
            + '<button type="button" class="btn btn-sm btn-outline-light w-100 mb-1" data-pro="preset-save"><i class="bx bx-save"></i>Save this Studio as a preset</button>';
        if (t === 'loading') h += '<div class="mt-pro-note"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div>';
        else if (t.error) h += '<div class="mt-pro-note text-danger">' + esc(t.error) + '</div>';
        else if (!t.length) h += '<div class="mt-pro-note">No presets yet: save this Studio’s scenes and looks to load them in another meeting.</div>';
        else {
            h += t.map((x) => '<div class="mt-pro-trow"><span>' + esc(x.name) + '</span><small>' + (x.scenes || 0) + ' scene' + (x.scenes === 1 ? '' : 's') + '</small>'
                + '<button type="button" class="btn btn-sm btn-primary" data-pro="preset-load" data-id="' + esc(x.id) + '">Load</button>'
                + '<button type="button" class="mt-icon-btn" data-pro="preset-del" data-id="' + esc(x.id) + '" title="Delete preset"><i class="bx bx-trash"></i></button></div>').join('');
        }
        return h + '</div>';
    }

    // ------------------------------------------------------------------
    // Sources
    // ------------------------------------------------------------------

    function addItem(t, opts) {
        const scene = edited();
        if ((scene.items || []).length >= SC.MAX_ITEMS) {
            Meet.toast('warning', 'A scene can have ' + SC.MAX_ITEMS + ' sources. Remove one first.');
            return null;
        }
        let nid = null;
        edit((sc) => {
            const s = sceneIn(sc, scene.id) || sc.scenes[0];
            const it = SC.newItem(t, opts, sc);
            nid = it.id;
            s.items.push(it);
        });
        ST.sel = nid;
        if (!ST.editing && !phone()) ST.editing = true;
        ST.pick = null;
        renderSoon();
        return nid;
    }
    /**
     * A seat for the next person: a camera box for "Person N", N being the lowest seat no box of this scene
     * shows yet. It shows where they will appear (a dashed box while the seat is empty) before they join.
     */
    function addSeat() {
        const scene = edited();
        const used = new Set((scene.items || []).filter((it) => it.t === 'cam').map((it) => SC.slotOf(it.who)).filter(Boolean));
        let n = 1;
        while (used.has(n) && n < SC.MAX_SLOTS) n++;
        if (used.has(n)) {
            Meet.toast('info', 'This scene already has a box for all ' + SC.MAX_SLOTS + ' seats.');
            return;
        }
        // a 16:9 box (in pixels) a quarter of the stage wide, placed in a free corner, a little apart from the others
        const w = round(S.portrait() ? 0.44 : 0.26), h = round(w * (S.W / S.H) * 9 / 16);
        const spots = [[0.04, 0.05], [1 - 0.04 - w, 0.05], [0.04, 1 - 0.05 - h], [1 - 0.04 - w, 1 - 0.05 - h], [(1 - w) / 2, (1 - h) / 2]];
        const overlap = (x, y) => (scene.items || []).reduce((sum, o) => sum + Math.max(0, Math.min(x + w, o.x + o.w) - Math.max(x, o.x)) * Math.max(0, Math.min(y + h, o.y + o.h) - Math.max(y, o.y)), 0);
        const [x, y] = spots.reduce((best, p) => (overlap(p[0], p[1]) < overlap(best[0], best[1]) - 1e-6 ? p : best), spots[0]);
        addItem('cam', { who: 'slot:' + n, rad: 0.04, x: round(x), y: round(y), w, h, n: 'Person ' + n });
        SC.seatPeople();
    }
    /** The stage's shape for this room: everyone's stage, the recording, the live video and the broadcast follow. */
    async function setCanvas(key) {
        if (!S.CANVASES.some(([k]) => k === key) || key === S.canvasKey()) return;
        const busy = (Meet.recorder && ['starting', 'recording', 'paused', 'stopping'].includes(Meet.recorder.state)) || (Meet.live && Meet.live.running()) || (Meet.cast && Meet.cast.running());
        if (busy) {
            Meet.toast('warning', 'Stop the recording, the live video or the webinar broadcast first: their size is set when they start.');
            return;
        }
        const from = S.canvasKey();
        pushUndo();
        edit((sc) => {
            SC.reflow(sc, from, key);
            if (key === '16:9') delete sc.canvas;
            else sc.canvas = key;
        });
        const label = (S.CANVASES.find(([k]) => k === key) || [])[1] || key;
        Meet.toast('success', 'The stage is now ' + label + '. Everything on it was moved to fit.');
    }
    function toggleAid(k) {
        if (!['ruler', 'grid', 'outside', 'seats'].includes(k)) return;
        prefs[k] = !prefs[k];
        savePrefs();
        if (k !== 'seats' && prefs[k] && !ST.editing && !phone()) ST.editing = true; // the aids show while editing on the stage
        if (k === 'outside' && !prefs[k] && SC.drawOverflow) SC.drawOverflow(null); // let go of what it drew
        renderSoon();
        updateLayer();
        fitStageSoon();
    }
    /** The People layout (grid, speaker, ...): the scene's own; a People box set to its own layout follows it again. */
    /**
     * The shape of each person's picture in a People box (it.ps): rounded corners (none set, as always),
     * a rectangle, or a circle (cameras only: a shared screen stays as it is).
     */
    const PSHAPES = [['round', 'Rounded', 'bx-square-rounded'], ['rect', 'Rectangle', 'bx-rectangle'], ['circle', 'Circle', 'bx-circle']];
    const peopleShape = (sc) => ((sc.items || []).find((it) => it.t === 'people' && !it.hide) || {}).ps || 'round';
    function setPeopleShape(k) {
        if (!PSHAPES.some(([key]) => key === k)) return;
        for (const it of edited().items || []) {
            if (it.t === 'people') mutate(it.id, (x) => (k === 'round' ? delete x.ps : (x.ps = k)), true);
        }
        renderSoon();
    }
    /** Boxes that show a person's or a screen's picture: each can cast a shadow (S.SHADOWS). */
    const SHADED = ['people', 'cam', 'cam2', 'screen'];
    /**
     * The shadow under every picture in the edited scene (its look's shadow, meet-stage.js). A box set
     * to its own shadow follows the scene again, so the click always shows.
     */
    function setShadow(k) {
        if (!S.SHADOWS.some(([key]) => key === k) || !Meet.editLook) return;
        Meet.editLook((sc) => (k === 'faint' ? delete sc.shadow : (sc.shadow = k)));
        for (const it of edited().items || []) {
            if (it.shd) mutate(it.id, (x) => delete x.shd, true);
        }
        renderSoon();
    }
    /**
     * The edited scene's auto focus (scene.af, meet-scenes.js): whoever talks alone for 2 seconds fills
     * the stage or the cameras' boxes, with their name for a few seconds. Defaults are left out.
     */
    function setFocus(patch) {
        const id = edited().id;
        edit((sc) => {
            const s = sceneIn(sc, id);
            if (!s) return;
            const a = Object.assign({}, s.af || {}, patch);
            if (!a.on) delete a.on;
            if (!a.area) delete a.area;
            if (a.name !== 0) delete a.name;
            if (!SC.AF_ANIMS[a.anim] || a.anim === 'wipe') delete a.anim;
            a.secs = Math.round(clamp(Number(a.secs) || 4, 1, 30));
            if (a.secs === 4) delete a.secs;
            if (Object.keys(a).length) s.af = a;
            else delete s.af;
        });
        renderSoon();
    }
    function focusHtml(sc) {
        const a = sc.af || {}, on = !!a.on;
        const cams = (sc.items || []).some((it) => !it.hide && (it.t === 'people' || it.t === 'cam'));
        let h = '<div class="mt-pro-sub">Auto focus</div><div class="mt-pro-row mt-pro-af">'
            + '<label class="form-check form-switch mt-pro-switch" title="Whoever talks for 2 seconds with nobody else gets the stage"><input type="checkbox" class="form-check-input" data-pro-af="on"' + (on ? ' checked' : '') + '><span>Zoom in on whoever is talking</span></label></div>';
        if (!cams) return h + '<div class="mt-pro-note">Add a People or Camera box first: auto focus zooms in on the people in them.</div>';
        if (!on) return h;
        const area = !!a.area;
        h += '<div class="mt-pro-gridkind mt-pro-afwhere" role="group" aria-label="Where the person talking shows">'
            + [['stage', 'Whole stage', 'bx-fullscreen'], ['area', 'Cameras’ area', 'bx-grid-alt']].map(([k, label, icon]) => {
                const sel = (k === 'area') === area;
                return '<button type="button" data-pro="af-where" data-k="' + k + '" class="' + (sel ? 'active' : '') + '" aria-pressed="' + sel + '" title="' + (k === 'area' ? 'They fill the space your People and Camera boxes take; the rest of the scene stays' : 'They fill the whole stage') + '"><i class="bx ' + icon + '"></i><span>' + label + '</span></button>';
            }).join('') + '</div>'
            + '<div class="mt-pro-row mt-pro-af"><label class="form-check form-switch mt-pro-switch"><input type="checkbox" class="form-check-input" data-pro-af="name"' + (a.name !== 0 ? ' checked' : '') + '><span>Show their name</span></label></div>';
        if (a.name !== 0) {
            const anim = SC.AF_ANIMS[a.anim] ? a.anim : 'wipe', secs = Math.round(clamp(Number(a.secs) || 4, 1, 30));
            const times = SC.AF_SECS.indexOf(secs) < 0 ? SC.AF_SECS.concat([secs]).sort((x, y) => x - y) : SC.AF_SECS;
            h += '<div class="mt-pro-row mt-pro-afname">'
                + '<select class="form-select form-select-sm" data-pro-af="anim" aria-label="How the name comes in and goes">' + Object.keys(SC.AF_ANIMS).map((k) => '<option value="' + k + '"' + (k === anim ? ' selected' : '') + '>' + esc(SC.AF_ANIMS[k][0]) + '</option>').join('') + '</select>'
                + '<select class="form-select form-select-sm mt-pro-dur" data-pro-af="secs" aria-label="How long the name stays">' + times.map((n) => '<option value="' + n + '"' + (n === secs ? ' selected' : '') + '>' + n + ' s</option>').join('') + '</select></div>';
        }
        return h + '<div class="mt-pro-note">Someone who talks for 2 seconds with nobody else gets the ' + (area ? 'cameras’ area' : 'stage') + '. When two or more talk within 2 seconds, your arrangement comes back. '
            + 'Anything above the cameras (logos, sponsors) stays in front. It waits while a screen or slides are shared and while you edit on the stage, and shows on air only.</div>';
    }
    function setPeopleLayout(k) {
        if (!(Meet.LAYOUTS || []).some(([key]) => key === k) || !Meet.editLook) return;
        const was = (Meet.lookView && Meet.lookView().layout) || 'auto';
        Meet.editLook((sc) => (sc.layout = k));
        for (const it of edited().items || []) {
            if (it.t === 'people' && it.lay) mutate(it.id, (x) => delete x.lay, true);
        }
        if (k === 'free' && was !== 'free') Meet.toast('info', 'Drag pictures on the stage to move them; drag a corner or an edge to resize them into any shape.');
        renderSoon();
    }
    /** The grid shows one kind of lines at a time: thirds, quarters, small squares or just the middle. */
    function setGridKind(k) {
        if (!GRID_KINDS.some(([key]) => key === k)) return;
        prefs.gridKind = k;
        prefs.grid = true;
        savePrefs();
        if (!ST.editing && !phone()) ST.editing = true;
        renderSoon();
        updateLayer();
    }
    const fitStageSoon = () => requestAnimationFrame(() => window.dispatchEvent(new Event('resize')));

    /** A box for a picture of this shape (w/h in pixels), as wide as asked but never taller than maxH. */
    function boxFor(pw, ph, w, maxH) {
        const aspect = pw > 0 && ph > 0 ? pw / ph : 16 / 9;
        let h = w * (S.W / S.H) / aspect;
        if (h > maxH) {
            w *= maxH / h;
            h = maxH;
        }
        return { w: round(w), h: round(h) };
    }
    function addLogo() {
        const url = C.brand && C.brand.logoUrl;
        if (!url) return;
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = () => {
            const b = boxFor(img.naturalWidth, img.naturalHeight, 0.13, 0.16);
            addItem('img', { src: url, n: 'Logo', fit: 'contain', x: round(0.97 - b.w), y: 0.04, w: b.w, h: b.h });
        };
        img.onerror = () => Meet.toast('error', 'Your logo could not be loaded. Check it in Settings > Brand.');
        img.src = url;
    }
    function removeItem(id) {
        edit((sc) => {
            for (const s of sc.scenes) s.items = (s.items || []).filter((it) => it.id !== id);
        });
        if (ST.sel === id) ST.sel = null;
        renderSoon();
    }
    function duplicateItem(id) {
        const f = findItem(id);
        if (!f) return;
        if ((f.scene.items || []).length >= SC.MAX_ITEMS) {
            Meet.toast('warning', 'A scene can have ' + SC.MAX_ITEMS + ' sources.');
            return;
        }
        let nid = null;
        edit((sc) => {
            const s = sceneIn(sc, f.scene.id);
            const i = s.items.findIndex((it) => it.id === id);
            const copy = cleanCopy(s.items[i]);
            copy.id = SC.uid('i', sc);
            copy.x = round(Math.min(0.98, copy.x + 0.02));
            copy.y = round(Math.min(0.98, copy.y + 0.02));
            delete copy.lock;
            nid = copy.id;
            s.items.splice(i + 1, 0, copy);
        });
        ST.sel = nid;
        renderSoon();
    }
    function moveItem(id, by) {
        edit((sc) => {
            for (const s of sc.scenes) {
                const i = (s.items || []).findIndex((it) => it.id === id);
                if (i < 0) continue;
                const j = by === 'top' ? s.items.length - 1 : by === 'bottom' ? 0 : i + by;
                if (j < 0 || j >= s.items.length || j === i) return;
                const [it] = s.items.splice(i, 1);
                s.items.splice(j, 0, it);
                return;
            }
        });
    }
    function toggleFlag(id, flag) {
        edit((sc) => {
            for (const s of sc.scenes) {
                const it = (s.items || []).find((x) => x.id === id);
                if (!it) continue;
                if (it[flag]) delete it[flag];
                else it[flag] = 1;
            }
        });
    }

    // the owner's library: pictures and clips (appendTo: a source that collects pictures, like a picture reel)
    async function openPicker(kind, replaceId, appendTo) {
        if (!canLibrary()) return;
        ST.pick = { kind, replaceId: replaceId || null, appendTo: appendTo || null, added: 0, rows: null, error: null, busy: '' };
        renderPick();
        try {
            const res = await Studio.get(Studio.routes.library, { per: 48, kind });
            if (!ST.pick) return;
            ST.pick.rows = (res.data || []).filter((m) => m.status === 'ready' && m.kind === kind);
        } catch (e) {
            if (ST.pick) ST.pick.error = e.message;
        }
        renderPick();
    }
    async function linkFor(mediaId) {
        const res = await Studio.get(C.rec.mediaLink, { id: mediaId });
        return res.data;
    }
    async function useMedia(mediaId, name) {
        const p = ST.pick;
        if (!p) return;
        p.busy = 'Adding…';
        renderPick();
        try {
            const link = await linkFor(mediaId);
            if (p.appendTo) {
                appendPicture(p, mediaId, link);
                return;
            }
            const kind = p.kind === 'video' ? 'video' : 'img';
            const shape = boxFor(link.width, link.height, kind === 'video' ? 0.5 : 0.34, 0.8);
            if (p.replaceId) {
                mutate(p.replaceId, (it) => {
                    it.src = link.url;
                    it.mid = Number(mediaId);
                    if (link.width && link.height) it.h = round(it.w * (S.W / S.H) / (link.width / link.height));
                }, true);
                ST.pick = null;
                renderSoon();
            } else {
                addItem(kind, { src: link.url, mid: Number(mediaId), n: String(name || link.name || '').slice(0, 40) || undefined, w: shape.w, h: shape.h, x: round((1 - shape.w) / 2), y: round((1 - shape.h) / 2) });
            }
        } catch (e) {
            if (ST.pick) {
                ST.pick.busy = '';
                ST.pick.error = e.message;
                renderPick();
            }
        }
    }
    /** A picture added to the source the picker collects for (it stays open for more). */
    function appendPicture(p, mediaId, link) {
        const f = findItem(p.appendTo);
        const T = f && SC.TYPES[f.item.t];
        p.busy = '';
        if (!T || typeof T.append !== 'function') {
            ST.pick = null;
            renderPick();
            return;
        }
        pushUndo();
        let why = '';
        mutate(p.appendTo, (it) => {
            why = T.append(it, { mid: Number(mediaId), src: link.url, w: link.width, h: link.height }) || '';
        }, true);
        if (why) Meet.toast('info', why);
        else p.added++;
        renderPick();
        renderPropsSoon();
    }
    async function uploadMany(files) {
        const p = ST.pick;
        if (!p) return;
        const list = p.appendTo ? files : files.slice(0, 1);
        for (let i = 0; i < list.length; i++) {
            if (ST.pick !== p) return; // closed meanwhile
            await uploadMedia(list[i], list.length > 1 ? ' (' + (i + 1) + ' of ' + list.length + ')' : '');
        }
    }
    async function uploadMedia(file, of) {
        const p = ST.pick;
        if (!p || !file) return;
        of = of || '';
        p.busy = 'Uploading ' + file.name + of + '… 0%';
        renderPick();
        try {
            const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (pct) => {
                if (!ST.pick) return;
                ST.pick.busy = 'Uploading ' + file.name + of + '… ' + Math.round(pct * 100) + '%';
                const el = document.querySelector('[data-pro-busy]');
                if (el) el.textContent = ST.pick.busy;
            });
            await useMedia(m.id, file.name.replace(/\.[a-z0-9]+$/i, ''));
        } catch (e) {
            if (ST.pick) {
                ST.pick.busy = '';
                ST.pick.error = e.message;
                renderPick();
            }
        }
    }

    // a property typed or slid in the panel
    const HEX = /^#[0-9a-f]{6}$/i;
    function setField(it, key, raw, checked) {
        const n = Number(raw);
        switch (key) {
            case 'x': if (isFinite(n)) it.x = round(clamp(n / refW(), -1, 2)); break;
            case 'y': if (isFinite(n)) it.y = round(clamp(n / refH(), -1, 2)); break;
            case 'w': if (isFinite(n)) it.w = round(clamp(n / refW(), 0.01, 3)); break;
            case 'h': if (isFinite(n)) it.h = round(clamp(n / refH(), 0.01, 3)); break;
            case 'op': if (n >= 100) delete it.op; else it.op = round(clamp(n / 100, 0, 1), 100); break;
            case 'rad': it.rad = round(clamp(n / 100, 0, 0.5), 1000); break;
            case 'shape': {
                // a masked circle keeps its middle and becomes square on the stage; the others keep the box
                if (raw === 'circle') {
                    if (!it.cir) {
                        const side = Math.min(it.w * S.W, it.h * S.H), cx = it.x + it.w / 2, cy = it.y + it.h / 2;
                        it.w = round(side / S.W);
                        it.h = round(side / S.H);
                        it.x = round(cx - it.w / 2);
                        it.y = round(cy - it.h / 2);
                    }
                    it.cir = 1;
                } else {
                    delete it.cir;
                    it.rad = raw === 'rect' ? 0 : Math.max(Number(it.rad) || 0, 0.08);
                }
                break;
            }
            case 'fit': it.fit = raw === 'contain' ? 'contain' : 'cover'; break;
            case 'ps': if (raw === 'circle' || raw === 'rect') it.ps = raw; else delete it.ps; break;
            case 'shd': if (S.SHADOWS.some(([k]) => k === raw)) it.shd = raw; else delete it.shd; break;
            case 'crop0': case 'crop1': case 'crop2': case 'crop3': {
                const c = (it.crop || [0, 0, 0, 0]).slice();
                c[Number(key.slice(4))] = round(clamp((n || 0) / 100, 0, 0.45), 1000);
                if (c.every((v) => !v)) delete it.crop;
                else it.crop = c;
                break;
            }
            case 'n': if (String(raw).trim()) it.n = String(raw).trim().slice(0, 40); else delete it.n; break;
            case 'lay': if (raw) it.lay = raw; else delete it.lay; break;
            case 'ex': if (checked) delete it.ex; else it.ex = 0; break;
            case 'who':
                if (raw) {
                    it.who = raw;
                    const p = raw === Meet.me.peerId ? { name: Meet.me.name } : Meet.people.get(raw);
                    if (p && p.name) it.nm = String(p.name).slice(0, 60);
                    else if (raw === 'speaker' || SC.slotOf(raw)) delete it.nm;
                    if (SC.slotOf(raw)) setTimeout(SC.seatPeople, 300);
                } else {
                    delete it.who;
                    delete it.nm;
                }
                break;
            case 'nt': if (checked) delete it.nt; else it.nt = 0; break;
            case 'seat': {
                // the seat is the room's, not the box's: whoever is picked moves into it
                const n = SC.slotOf(it.who);
                if (!n) break;
                if (raw) SC.seat(S.scene, raw, n);
                else if (SC.seated(n)) {
                    const slots = Object.assign({}, S.scene.slots || {});
                    delete slots[SC.seated(n)];
                    S.scene.slots = slots;
                }
                break;
            }
            case 'i': if (n > 1) it.i = Math.min(8, Math.round(n) - 1); else delete it.i; break;
            case 'loop': if (checked) delete it.loop; else it.loop = 0; break;
            case 'snd': if (checked) it.snd = 1; else delete it.snd; break;
            case 'vol': if (n >= 100) delete it.vol; else it.vol = round(clamp(n / 100, 0, 1), 100); break;
            case 'tx': it.tx = String(raw).slice(0, 500); break;
            case 'f': if (raw) it.f = raw; else delete it.f; break;
            case 's': it.s = round(clamp(n / 100, 0.01, 0.6), 1000); break;
            case 'wt': it.wt = clamp(Math.round(n) || 700, 300, 900); break;
            case 'c': case 'c2': case 'bg': if (HEX.test(raw)) it[key] = raw.toLowerCase(); break;
            case 'bgOn': if (checked) it.bg = it.bg || '#1c1d16'; else delete it.bg; break;
            case 'grad': if (checked) it.c2 = it.c2 || Meet.brandColors().accent; else delete it.c2; break;
            case 'sh': if (checked) it.sh = 1; else delete it.sh; break;
            case 'al': it.al = raw === 'l' || raw === 'r' ? raw : 'c'; break;
            case 'ang': it.ang = Math.round(clamp(n || 0, 0, 360)); break;
            case 'ti': it.ti = String(raw).slice(0, 80); break;
            case 'sub': it.sub = String(raw).slice(0, 120); break;
            default: {
                const T = SC.TYPES[it.t];
                if (T && typeof T.setField === 'function') T.setField(it, key, raw, checked);
            }
        }
    }
    const RESHAPE = new Set(['bgOn', 'grad', 'who', 'fit', 'seat', 'shape']); // fields that change what the form shows
    const ordinal = (n) => n + (n % 10 === 1 && n !== 11 ? 'st' : n % 10 === 2 && n !== 12 ? 'nd' : n % 10 === 3 && n !== 13 ? 'rd' : 'th');

    Object.assign(ST, { addItem, mutate: (id, fn, now) => mutate(id, fn, now), pushUndo, renderSoon: () => renderSoon(), edited, findItem, renderProps: () => renderPropsSoon(), openPicker: (kind, replaceId, appendTo) => openPicker(kind, replaceId, appendTo), canLibrary });

    // ------------------------------------------------------------------
    // The panel
    // ------------------------------------------------------------------

    function mount() {
        let box = $('mtStudioPro');
        if (box) return box;
        const host = $('mtStudio');
        if (!host || !host.parentNode) return null;
        box = document.createElement('div');
        box.id = 'mtStudioPro';
        box.className = 'mt-pro';
        host.parentNode.insertBefore(box, host);
        box.addEventListener('click', onClick);
        box.addEventListener('input', onInput);
        box.addEventListener('change', onChange);
        box.addEventListener('submit', onSubmit);
        box.addEventListener('focusin', (e) => {
            if (e.target.dataset && e.target.dataset.proF) pushUndo();
        });
        box.addEventListener('focusout', () => setTimeout(() => {
            if (propsStale) renderProps();
            if (scenesStale) renderScenes();
        }, 0));
        box.addEventListener('toggle', (e) => {
            const d = e.target;
            if (!d.dataset || !d.dataset.proSec) return;
            prefs.open[d.dataset.proSec] = d.open ? 1 : 0;
            savePrefs();
            if (d.dataset.proSec === 'mixer' && d.open) startMeters();
        }, true);
        box.addEventListener('pointerdown', (e) => {
            if (e.target.dataset && e.target.dataset.proFader !== undefined) faderBusy = true;
        });
        window.addEventListener('pointerup', () => {
            if (faderBusy) {
                faderBusy = false;
                if (mixerStale) renderMixer();
            }
        });
        return box;
    }
    function section(key, title, icon, body) {
        return '<details class="mt-sec mt-pro-sec" data-pro-sec="' + key + '"' + (prefs.open[key] ? ' open' : '') + '><summary><i class="bx ' + icon + '"></i> ' + title + '</summary><div class="mt-sec-body">' + body + '</div></details>';
    }
    let renderTimer = null;
    function renderSoon() {
        clearTimeout(renderTimer);
        renderTimer = setTimeout(render, 60);
    }
    let lastEdKey = '';
    function render() {
        clearTimeout(renderTimer);
        const box = mount();
        if (!box) return;
        if (!inRoom || !Meet.isHost()) {
            box.hidden = true;
            updateLayer();
            return;
        }
        box.hidden = false;
        const mode = phone() ? 'phone' : 'desk';
        if (box.dataset.built !== mode) {
            box.dataset.built = mode;
            box.innerHTML = section('scenes', 'Scenes', 'bx-collection', '<div id="mtProScenes"></div>')
                + (mode === 'desk' ? section('sources', 'Sources & layers', 'bx-layer', '<div id="mtProSources"><div id="mtProSrcHead"></div><div id="mtProPick"></div><div id="mtProLayers"></div><div id="mtProProps"></div></div>') : '')
                + section('mixer', 'Audio mixer', 'bx-slider', '<div id="mtProMixer"></div>');
        }
        if (!SC.byId(S.scene, ST.editId) || !(prefs.studio && mode === 'desk')) ST.editId = liveId();
        if (ST.sel && !(edited().items || []).some((it) => it.id === ST.sel)) ST.sel = null;
        // the Studio's sections below (layout, look, effects, music, media) follow the scene being edited
        const edKey = edited().id + '|' + liveId();
        if (edKey !== lastEdKey) {
            lastEdKey = edKey;
            Meet.emit('studio-edited', edited().id);
        }
        renderScenes();
        renderSources();
        renderMixer();
        updateLayer();
    }

    let scenesStale = false;
    function renderScenes() {
        const box = $('mtProScenes');
        if (!box) return;
        if (busyField(box) && box.querySelector('[data-pro-ask]')) {
            scenesStale = true; // naming a scene or a template
            return;
        }
        scenesStale = false;
        const sc = S.scene, list = SC.list(sc), live = liveId(), ed = edited().id;
        const desk = !phone(), studio = prefs.studio && desk;
        let h = '';
        if (desk) {
            const cur = S.canvasKey();
            h += '<div class="mt-pro-canvas" role="group" aria-label="The stage’s shape"><span class="mt-pro-canvas-l">Canvas</span>'
                + S.CANVASES.map(([k, label, use]) => {
                    const [a, b] = k.split(':').map(Number), bw = a >= b ? 18 : Math.round(18 * a / b), bh = a >= b ? Math.round(18 * b / a) : 18;
                    return '<button type="button" data-pro="canvas" data-k="' + k + '" class="' + (k === cur ? 'active' : '') + '" aria-pressed="' + (k === cur) + '" title="' + esc(label + ': ' + use) + '">'
                        + '<i class="mt-pro-ratio" style="width:' + bw + 'px;height:' + bh + 'px"></i><span>' + k + '</span></button>';
                }).join('') + '</div>';
        }
        const trKind = trNow();
        const seg = (k, label, title) => '<button type="button" data-pro="tr" data-k="' + k + '" class="' + (trKind === k ? 'active' : '') + '" aria-pressed="' + (trKind === k) + '"' + (title ? ' title="' + esc(title) + '"' : '') + '>' + label + '</button>';
        h += '<div class="mt-pro-row">'
            + '<div class="mt-seg" role="group" aria-label="Transition">' + seg('fade', 'Fade') + seg('cut', 'Cut') + (BU ? seg('bump', 'Bumper', 'A short video plays over the stage between scenes') : '') + '</div>'
            + (trKind === 'fade' ? '<select class="form-select form-select-sm mt-pro-dur" data-pro-dur aria-label="Fade length">' + [0.3, 0.6, 1, 1.5, 2].map((d) => '<option value="' + d + '"' + (Math.abs(prefs.dur - d) < 0.01 ? ' selected' : '') + '>' + d + ' s</option>').join('') + '</select>' : '')
            + (desk ? '<label class="form-check form-switch mt-pro-switch" title="Build a scene in a preview, then put it live"><input type="checkbox" class="form-check-input" data-pro-studio' + (studio ? ' checked' : '') + '><span>Studio mode</span></label>' : '')
            + '</div>' + (trKind === 'bump' ? BU.card() : '') + '<div class="mt-pro-scenes">';
        list.forEach((s, i) => {
            const isLive = s.id === live, isEd = studio && s.id === ed;
            const tin = BU ? BU.tinLabel(s) : '';
            h += '<div class="mt-pro-scene' + (isLive ? ' is-live' : '') + (isEd ? ' is-edit' : '') + '">'
                + '<button type="button" class="mt-pro-scene-main" data-pro="scene-pick" data-id="' + esc(s.id) + '" title="' + (studio ? 'Show in the preview' : 'Put live') + (i < 9 ? ' (key ' + (i + 1) + ')' : '') + '">'
                + '<span class="mt-pro-num">' + (i < 9 ? i + 1 : '·') + '</span><span class="mt-pro-sname">' + esc(s.n || 'Scene') + '</span>'
                + (tin ? '<i class="bx ' + (/bumper/.test(tin) ? 'bx-film' : /cut/.test(tin) ? 'bx-cut' : 'bx-adjust') + ' mt-pro-tin" title="' + esc(tin) + '" aria-label="' + esc(tin) + '"></i>' : '')
                + (isLive ? '<em class="mt-pro-badge is-live">Live</em>' : '') + (isEd && !isLive ? '<em class="mt-pro-badge is-pv">Preview</em>' : '') + '</button>'
                + (studio && !isLive ? '<button type="button" class="mt-icon-btn" data-pro="scene-live" data-id="' + esc(s.id) + '" title="Put live now"><i class="bx bx-play-circle"></i></button>' : '')
                + (desk ? '<button type="button" class="mt-icon-btn" data-pro="scene-menu" data-id="' + esc(s.id) + '" title="More" aria-label="More for this scene"><i class="bx bx-dots-horizontal-rounded"></i></button>' : '')
                + '</div>';
            if (desk && ST.menuFor === s.id) {
                h += '<div class="mt-pro-menu">'
                    + '<button type="button" data-pro="scene-rename" data-id="' + esc(s.id) + '"><i class="bx bx-rename"></i>Rename</button>'
                    + '<button type="button" data-pro="scene-dup" data-id="' + esc(s.id) + '"><i class="bx bx-duplicate"></i>Duplicate</button>'
                    + (BU ? '<button type="button" data-pro="scene-tin" data-id="' + esc(s.id) + '"><i class="bx bx-film"></i>Comes in with…</button>' : '')
                    + '<button type="button" data-pro="scene-up" data-id="' + esc(s.id) + '"' + (i === 0 ? ' disabled' : '') + '><i class="bx bx-up-arrow-alt"></i>Up</button>'
                    + '<button type="button" data-pro="scene-down" data-id="' + esc(s.id) + '"' + (i === list.length - 1 ? ' disabled' : '') + '><i class="bx bx-down-arrow-alt"></i>Down</button>'
                    + (templatesUrl() ? '<button type="button" data-pro="tpl-save" data-id="' + esc(s.id) + '"><i class="bx bx-bookmark-plus"></i>Save as template</button>' : '')
                    + '<button type="button" class="is-danger" data-pro="scene-del" data-id="' + esc(s.id) + '"' + (list.length <= 1 ? ' disabled' : '') + '><i class="bx bx-trash"></i>Delete</button></div>';
            }
            if (ST.ask && ST.ask.id === s.id) h += askForm();
        });
        h += '</div>';
        if (studio) {
            const pv = SC.byId(sc, ed);
            h += '<button type="button" class="btn btn-primary w-100 mt-2" data-pro="go-live"' + (ed === live ? ' disabled' : '') + '><i class="bx bx-broadcast"></i>' + (ed === live ? 'This scene is live' : 'Go live with “' + esc((pv && pv.n) || 'Scene') + '”') + '</button>';
        }
        if (desk) {
            h += '<div class="mt-pro-row mt-2"><button type="button" class="btn btn-sm btn-outline-light" data-pro="scene-add"><i class="bx bx-plus"></i>New scene</button>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-pro="scene-seats" title="A scene with a box for Person 1, Person 2, ...: people drop into them as they join"><i class="bx bx-user-plus"></i>Seats</button>'
                + (SC.TYPES.reel && canLibrary() ? '<button type="button" class="btn btn-sm btn-outline-light" data-pro="scene-reel" title="A scene that shows your pictures animated: screenshots of comments and questions, photos, the points you make"><i class="bx bx-images"></i>Picture reel</button>' : '')
                + (templatesUrl() ? '<button type="button" class="btn btn-sm btn-outline-light" data-pro="tpl-list"><i class="bx bx-book-bookmark"></i>Templates</button>' : '')
                + (presetsUrl() ? '<button type="button" class="btn btn-sm btn-outline-light" data-pro="preset-list" title="Save or load the whole Studio setup"><i class="bx bx-save"></i>Presets</button>' : '') + '</div>';
            h += renderTemplates();
            h += renderPresets();
            h += '<div class="mt-pro-note">Keys 1–9 switch scenes' + (studio ? ' into the preview (Shift + key: straight to live; Enter: Go live)' : '') + '.</div>';
        } else {
            h += '<div class="mt-pro-note">Tap a scene to put it live. Building and changing scenes works on a computer.</div>';
        }
        box.innerHTML = h;
        const ask = box.querySelector('[data-pro-ask] input');
        if (ask && !ask.dataset.focused) {
            ask.dataset.focused = '1';
            ask.focus();
            ask.select();
        }
    }
    function askForm() {
        const a = ST.ask;
        return '<form class="mt-pro-ask" data-pro-ask><input class="form-control form-control-sm" maxlength="' + (a.kind === 'template' ? 80 : 60) + '" value="' + esc(a.value || '') + '" placeholder="' + (a.kind === 'template' ? 'Template name' : 'Scene name') + '" aria-label="Name">'
            + '<button type="submit" class="btn btn-sm btn-primary">' + (a.kind === 'template' ? 'Save template' : 'Rename') + '</button><button type="button" class="mt-icon-btn" data-pro="ask-cancel" aria-label="Cancel"><i class="bx bx-x"></i></button></form>';
    }
    function renderTemplates() {
        const t = ST.tpl;
        if (t === null) return '';
        let h = '<div class="mt-pro-tpl"><div class="mt-pro-row"><strong>Your templates</strong><button type="button" class="mt-icon-btn ms-auto" data-pro="tpl-close" aria-label="Close"><i class="bx bx-x"></i></button></div>';
        if (t === 'loading') h += '<div class="mt-pro-note"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div>';
        else if (t.error) h += '<div class="mt-pro-note text-danger">' + esc(t.error) + '</div>';
        else if (!t.length) h += '<div class="mt-pro-note">No templates yet. Open a scene’s ⋯ menu and choose “Save as template”.</div>';
        else {
            h += t.map((x) => '<div class="mt-pro-trow"><span>' + esc(x.name) + '</span><small>' + ((x.scene && x.scene.items) || []).length + ' sources</small>'
                + '<button type="button" class="btn btn-sm btn-primary" data-pro="tpl-add" data-id="' + esc(x.id) + '">Add</button>'
                + '<button type="button" class="mt-icon-btn" data-pro="tpl-del" data-id="' + esc(x.id) + '" title="Delete template"><i class="bx bx-trash"></i></button></div>').join('');
        }
        return h + '</div>';
    }

    const ADD = [['people', 'People'], ['cam', 'Camera'], ['screen', 'Screen'], ['cam2', 'Extra camera'], ['img', 'Image'], ['video', 'Video clip'], ['text', 'Text'], ['color', 'Colour'], ['lower', 'Lower third'], ['timer', 'Timer'], ['banner', 'Banner'], ['card', 'Card']];
    function renderSources() {
        const head = $('mtProSrcHead'), layers = $('mtProLayers');
        if (!head || !layers) return;
        const sc = edited(), live = liveId(), missing = layerMissing();
        missingShown = missingSig(missing);
        let h = '<div class="mt-pro-row mt-pro-head"><strong class="flex-grow-1">' + esc(sc.n || 'Scene') + '</strong>'
            + (sc.id === live ? '<em class="mt-pro-badge is-live">On air</em>' : '<em class="mt-pro-badge is-pv">Not on air</em>')
            + '<button type="button" class="mt-icon-btn" data-pro="undo" title="Undo (Ctrl+Z)"' + (undoStack.length ? '' : ' disabled') + '><i class="bx bx-undo"></i></button>'
            + '<button type="button" class="mt-icon-btn" data-pro="redo" title="Redo (Ctrl+Y)"' + (redoStack.length ? '' : ' disabled') + '><i class="bx bx-redo"></i></button></div>'
            + '<button type="button" class="btn btn-sm w-100 ' + (ST.editing ? 'btn-primary' : 'btn-outline-light') + '" data-pro="edit-toggle"><i class="bx ' + (ST.editing ? 'bx-check' : 'bx-move') + '"></i>' + (ST.editing ? 'Done editing on the stage' : 'Edit on the stage (drag, resize)') + '</button>';
        if (!phone()) {
            const aid = (k, icon, label, tip) => '<button type="button" data-pro="aid" data-k="' + k + '" class="' + (prefs[k] ? 'active' : '') + '" aria-pressed="' + !!prefs[k] + '" title="' + esc(tip) + '"><i class="bx ' + icon + '"></i>' + label + '</button>';
            h += '<div class="mt-pro-aids" role="group" aria-label="Helpers while you place things (only you see them)">'
                + aid('ruler', 'bx-ruler', 'Ruler', 'Rulers along the stage’s top and left edges, in pixels')
                + aid('grid', 'bx-grid', 'Grid', 'Lines to place things by; sources snap to them. Pick the kind below')
                + aid('outside', 'bx-expand', 'Outside', 'Show what goes past the stage’s edges (it is cut off in the video)')
                + aid('seats', 'bx-user-pin', 'Empty seats', 'Show where each person will appear while their seat is empty')
                + '</div>';
            if (prefs.grid) {
                const gk = gridKind();
                h += '<div class="mt-pro-gridkind" role="group" aria-label="Which grid">'
                    + GRID_KINDS.map(([k, label, tip]) => '<button type="button" data-pro="grid-kind" data-k="' + k + '" class="' + (gk === k ? 'active' : '') + '" aria-pressed="' + (gk === k) + '" title="' + esc(tip) + '">' + gridIcon(k) + '<span>' + label + '</span></button>').join('')
                    + '</div>';
            }
            // how everyone is arranged in the People box: here, with the rest of the scene's design (one place for it)
            if ((sc.items || []).some((it) => it.t === 'people' && !it.hide)) {
                const cur = (Meet.lookView && Meet.lookView().layout) || 'auto';
                h += '<div class="mt-pro-sub">People layout</div><div class="mt-layouts mt-pro-lays" role="group" aria-label="How everyone is arranged in the People box">'
                    + (Meet.LAYOUTS || []).map(([k, l, i]) => '<button type="button" class="mt-lay' + (cur === k ? ' active' : '') + '" data-pro="people-lay" data-k="' + k + '" aria-pressed="' + (cur === k) + '"><i class="bx ' + i + '"></i><span>' + esc(l) + '</span></button>').join('')
                    + '</div>';
                if (cur === 'free') h += '<div class="mt-pro-note"><i class="bx bx-move"></i> With “Edit on the stage” off, drag a picture on the stage to move it, or a corner or an edge to resize it. <button type="button" class="mt-pro-link" data-free-reset="1">Put everyone back</button></div>';
                const ps = peopleShape(sc);
                h += '<div class="mt-pro-sub">Each person’s shape</div><div class="mt-pro-gridkind mt-pro-pshape" role="group" aria-label="The shape of each person’s picture in the People box">'
                    + PSHAPES.map(([k, label, icon]) => '<button type="button" data-pro="people-shape" data-k="' + k + '" class="' + (ps === k ? 'active' : '') + '" aria-pressed="' + (ps === k) + '"><i class="bx ' + icon + '"></i><span>' + label + '</span></button>').join('')
                    + '</div>';
            }
            if ((sc.items || []).some((it) => !it.hide && SHADED.includes(it.t))) {
                const cur = Meet.lookView ? Meet.lookView().shadow : S.scene.shadow;
                h += '<div class="mt-pro-sub">Shadow under the pictures</div><div class="mt-pro-gridkind mt-pro-shadow" role="group" aria-label="The shadow under each person’s and screen’s picture, whatever its shape">'
                    + S.shadowButtons(cur, 'data-pro="shadow" data-k')
                    + '</div>';
            }
            h += focusHtml(sc);
        }
        h += '<div class="mt-pro-sub">Add a source</div><div class="mt-pro-add">'
            + ADD.filter(([t]) => (t !== 'img' && t !== 'video') || canLibrary()).concat(Object.keys(SC.TYPES).filter((t) => (typeof SC.TYPES[t].add === 'function' ? SC.TYPES[t].add() : SC.TYPES[t].add) && !ADD.some(([k]) => k === t)).map((t) => [t, SC.TYPES[t].label])).map(([t, l]) => '<button type="button" data-pro="add" data-t="' + t + '"><i class="bx ' + SC.TYPES[t].icon + '"></i>' + esc(l) + '</button>').join('')
            + (C.brand && C.brand.logoUrl ? '<button type="button" data-pro="add-logo" title="Your logo in the top right corner"><i class="bx bx-badge-check"></i>My logo</button>' : '')
            + '<button type="button" data-pro="add-seat" title="A box for the next person to join: lay it out before they arrive"><i class="bx bx-user-plus"></i>Person seat</button>'
            + '</div>';
        head.innerHTML = h;
        const items = (sc.items || []).slice().reverse();
        h = '<div class="mt-pro-sub">Layers <span class="mt-hint">(top first)</span></div><div class="mt-pro-layers">'
            + (items.length ? items.map((it) => {
                const T = SC.TYPES[it.t] || { icon: 'bx-square' };
                return '<div class="mt-pro-layer' + (it.id === ST.sel ? ' is-sel' : '') + (it.hide ? ' is-hidden' : '') + '">'
                    + '<button type="button" class="mt-pro-lname" data-pro="sel" data-id="' + esc(it.id) + '"><i class="bx ' + T.icon + '"></i><span>' + esc(SC.label(it)) + '</span>' + (missing.has(it.id) && !it.hide ? '<small>' + esc(waitingText(it)) + '</small>' : '') + '</button>'
                    + '<button type="button" class="mt-icon-btn" data-pro="vis" data-id="' + esc(it.id) + '" title="' + (it.hide ? 'Show' : 'Hide') + '"><i class="bx ' + (it.hide ? 'bx-hide' : 'bx-show') + '"></i></button>'
                    + '<button type="button" class="mt-icon-btn" data-pro="lock" data-id="' + esc(it.id) + '" title="' + (it.lock ? 'Unlock' : 'Lock in place') + '"><i class="bx ' + (it.lock ? 'bx-lock-alt' : 'bx-lock-open-alt') + '"></i></button>'
                    + '<button type="button" class="mt-icon-btn" data-pro="up" data-id="' + esc(it.id) + '" title="Bring forward"><i class="bx bx-chevron-up"></i></button>'
                    + '<button type="button" class="mt-icon-btn" data-pro="down" data-id="' + esc(it.id) + '" title="Send backward"><i class="bx bx-chevron-down"></i></button>'
                    + '<button type="button" class="mt-icon-btn" data-pro="del" data-id="' + esc(it.id) + '" title="Remove"><i class="bx bx-trash"></i></button></div>';
            }).join('') : '<div class="mt-pro-note">This scene is empty. Add a source above.</div>')
            + '</div>';
        layers.innerHTML = h;
        renderPick();
        renderProps();
    }
    function waitingText(it) {
        if (SC.TYPES[it.t] && SC.TYPES[it.t].waiting) return SC.TYPES[it.t].waiting;
        if (it.t === 'cam' && SC.slotOf(it.who)) return 'waiting for Person ' + SC.slotOf(it.who) + ' to join';
        if (it.t === 'cam') return 'not here';
        if (it.t === 'screen' || it.t === 'cam2') return 'nothing shared';
        if (it.t === 'timer') return 'shows while a timer runs';
        if (it.t === 'banner') return 'shows while a banner is up';
        if (it.t === 'card') return 'shows while a card is up';
        if (it.t === 'img') return 'loading';
        return '';
    }
    function renderPick() {
        const box = $('mtProPick');
        if (!box) return;
        const p = ST.pick;
        if (!p) {
            box.innerHTML = '';
            return;
        }
        const img = p.kind === 'image';
        // collecting pictures for a source (a picture reel): several at a time, the picker stays open
        const into = p.appendTo ? findItem(p.appendTo) : null;
        const T = into && SC.TYPES[into.item.t];
        const inIt = T && typeof T.picked === 'function' ? T.picked(into.item) : new Set();
        const title = into ? 'Add pictures to “' + SC.label(into.item) + '”' : (p.replaceId ? 'Replace with' : 'Add') + ' ' + (img ? 'a picture' : 'a video clip');
        let h = '<div class="mt-pro-pick"><div class="mt-pro-row"><strong class="flex-grow-1">' + esc(title) + '</strong>'
            + (into ? '<button type="button" class="btn btn-sm btn-primary" data-pro="pick-close">Done</button>' : '<button type="button" class="mt-icon-btn" data-pro="pick-close" aria-label="Close"><i class="bx bx-x"></i></button>') + '</div>'
            + '<label class="btn btn-sm btn-outline-light w-100"><i class="bx bx-upload"></i>' + (into ? 'Upload pictures from this computer' : 'Upload from this computer') + '<input type="file" hidden accept="' + (img ? 'image/png,image/jpeg,image/webp,image/gif' : 'video/mp4,video/webm,video/quicktime') + '"' + (into ? ' multiple' : '') + ' data-pro-upload></label>';
        if (into) h += '<div class="mt-pro-note">' + (p.added ? p.added + ' added. ' : '') + 'Pick from your library below or upload several at once; they show in the order you add them.</div>';
        if (p.busy) h += '<div class="mt-pro-note" data-pro-busy><i class="bx bx-loader-alt bx-spin"></i> ' + esc(p.busy) + '</div>';
        if (p.error) h += '<div class="mt-pro-note text-danger">' + esc(p.error) + '</div>';
        if (!p.rows && !p.error) h += '<div class="mt-pro-note"><i class="bx bx-loader-alt bx-spin"></i> Loading your library…</div>';
        else if (p.rows && !p.rows.length) h += '<div class="mt-pro-note">Nothing in your library yet: upload one.</div>';
        else if (p.rows) {
            h += '<div class="mt-pro-media">' + p.rows.map((m) => '<button type="button" data-pro="pick" data-mid="' + esc(m.id) + '" data-name="' + esc(m.name) + '" title="' + esc(m.name) + (inIt.has(Number(m.id)) ? ' (in it already)' : '') + '"' + (inIt.has(Number(m.id)) ? ' class="is-in"' : '') + '>'
                + (m.thumb ? '<img src="' + esc(m.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (img ? 'bx-image' : 'bx-movie') + '"></i>') + '<span>' + esc(m.name) + '</span></button>').join('') + '</div>';
        }
        box.innerHTML = h + '</div>';
    }

    const LAYS = [['', 'Same as the People layout'], ['auto', 'Automatic'], ['grid', 'Grid'], ['speaker', 'Speaker + strip'], ['side', 'Side by side'], ['screen', 'Screen + people'], ['pip', 'Picture in picture'], ['solo', 'One person'], ['free', 'Free (drag pictures)']];
    let propsStale = false;
    /** A field being typed in, slid or picked from (redrawing the form then would take it away). */
    const busyField = (box) => {
        const el = document.activeElement;
        return !!el && box.contains(el) && (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || (el.tagName === 'INPUT' && el.type !== 'checkbox'));
    };
    function renderProps() {
        const box = $('mtProProps');
        if (!box) return;
        if (busyField(box)) {
            propsStale = true;
            return;
        }
        propsStale = false;
        const f = ST.sel && findItem(ST.sel);
        if (!f || f.scene.id !== edited().id) {
            box.innerHTML = (edited().items || []).length ? '<div class="mt-pro-note">Select a source (here or on the stage) to change it.</div>' : '';
            return;
        }
        box.innerHTML = propsHtml(f.item);
    }
    const num = (key, label, v, min, max, step) => '<label class="mt-pro-num-f"><span>' + label + '</span><input type="number" class="form-control form-control-sm" data-pro-f="' + key + '" value="' + v + '"' + (min !== undefined ? ' min="' + min + '"' : '') + (max !== undefined ? ' max="' + max + '"' : '') + ' step="' + (step || 1) + '"></label>';
    const range = (key, label, v, min, max, unit) => '<label class="mt-pro-range"><span>' + label + ' <b data-pro-val="' + key + '">' + v + (unit || '') + '</b></span><input type="range" class="form-range" data-pro-f="' + key + '" data-unit="' + (unit || '') + '" min="' + min + '" max="' + max + '" value="' + v + '"></label>';
    const check = (key, label, on) => '<label class="form-check form-switch mt-pro-check"><input type="checkbox" class="form-check-input" data-pro-f="' + key + '"' + (on ? ' checked' : '') + '><span>' + label + '</span></label>';
    const select = (key, label, v, opts) => '<label class="mt-pro-sel"><span>' + label + '</span><select class="form-select form-select-sm" data-pro-f="' + key + '">' + opts.map(([k, l]) => '<option value="' + esc(k) + '"' + (String(k) === String(v === undefined || v === null ? '' : v) ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select></label>';
    function colour(key, label, v) {
        const b = Meet.brandColors();
        const sw = [[b.primary, 'Brand colour'], [b.accent, 'Brand accent'], ['#ffffff', 'White'], ['#1c1d16', 'Ink'], ['#000000', 'Black']];
        return '<div class="mt-pro-colour"><span>' + label + '</span><input type="color" data-pro-f="' + key + '" value="' + esc(HEX.test(v || '') ? v : '#ffffff') + '" aria-label="' + esc(label) + '">'
            + sw.map(([c, l]) => '<button type="button" class="mt-pro-sw" style="background:' + esc(c) + '" data-pro="swatch" data-f="' + key + '" data-c="' + esc(c) + '" title="' + esc(l) + '"></button>').join('') + '</div>';
    }
    function propsHtml(it) {
        const T = SC.TYPES[it.t] || { label: it.t };
        const tile = ['cam', 'screen', 'cam2'].includes(it.t);
        const picture = tile || it.t === 'img' || it.t === 'video';
        let h = '<div class="mt-pro-props"><div class="mt-pro-sub">' + esc(T.label) + ' settings</div>'
            + '<label class="mt-pro-sel"><span>Name in the layers list</span><input class="form-control form-control-sm" data-pro-f="n" maxlength="40" value="' + esc(it.n || '') + '" placeholder="' + esc(SC.label(Object.assign({}, it, { n: '' }))) + '"></label>'
            + '<div class="mt-pro-grid">' + num('x', 'X', Math.round(it.x * refW())) + num('y', 'Y', Math.round(it.y * refH())) + num('w', 'W', Math.round(it.w * refW()), 10) + num('h', 'H', Math.round(it.h * refH()), 10) + '</div>'
            + '<div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="box-full">Whole stage</button><button type="button" data-pro="box-center">Centre</button>'
            + (it.t === 'img' || it.t === 'video' ? '<button type="button" data-pro="box-shape">Match its shape</button>' : '')
            + '<button type="button" data-pro="item-dup">Duplicate</button></div>'
            + range('op', 'Opacity', Math.round((it.op === undefined ? 1 : it.op) * 100), 0, 100, '%');
        if (picture) h += select('shape', 'Shape', it.cir ? 'circle' : (it.rad !== undefined ? Number(it.rad) : tile ? 0.045 : 0) > 0 ? 'round' : 'rect', [['rect', 'Rectangle'], ['round', 'Rounded rectangle'], ['circle', 'Circle (masked)']]);
        if ((picture && !it.cir) || it.t === 'color' || (it.t === 'text' && it.bg)) h += range('rad', 'Rounded corners', Math.round((it.rad !== undefined ? it.rad : tile ? 0.045 : 0) * 100), 0, 50, '%');
        if (SHADED.includes(it.t)) {
            const scn = S.shadowLabel(Meet.lookView ? Meet.lookView().shadow : S.scene.shadow);
            h += select('shd', 'Shadow', it.shd || '', [['', 'The scene’s (' + scn + ')']].concat(S.SHADOWS.map(([k, l]) => [k, l])));
        }
        if (picture) {
            h += select('fit', 'Fit', it.fit || (it.t === 'img' || it.t === 'screen' ? 'contain' : 'cover'), [['cover', 'Fill the box (crop the edges)'], ['contain', 'Show all of it']]);
            const c = it.crop || [0, 0, 0, 0];
            h += '<div class="mt-pro-sub">Crop (% off each side)</div><div class="mt-pro-grid">' + num('crop0', 'Left', Math.round(c[0] * 100), 0, 45) + num('crop1', 'Top', Math.round(c[1] * 100), 0, 45) + num('crop2', 'Right', Math.round(c[2] * 100), 0, 45) + num('crop3', 'Bottom', Math.round(c[3] * 100), 0, 45) + '</div>';
        }
        const people = S.sources({ all: true }).filter((s) => s.kind === 'cam').map((s) => [s.key, s.self ? s.name + ' (you)' : s.name || 'Guest']);
        if (it.t === 'people') {
            h += select('lay', 'Layout in this box', it.lay || '', LAYS)
                + select('ps', 'Each person’s shape', it.ps || 'round', [['round', 'Rounded rectangle'], ['rect', 'Rectangle'], ['circle', 'Circle (masked)']])
                + check('ex', 'Leave out people who have their own camera box', it.ex !== 0);
        } else if (it.t === 'cam') {
            const seats = [];
            for (let n = 1; n <= SC.MAX_SLOTS; n++) {
                const who = SC.seated(n);
                const p = who && people.find(([k]) => k === who);
                seats.push(['slot:' + n, 'Person ' + n + ' · ' + (p ? p[1] : n === 1 ? 'the first to join' : 'the ' + ordinal(n) + ' to join')]);
            }
            const opts = [['speaker', 'Whoever is talking']].concat(people, seats);
            if (it.who && it.who !== 'speaker' && !SC.slotOf(it.who) && !people.some(([k]) => k === it.who)) opts.push([it.who, (it.nm || 'Someone') + ' (not here now)']);
            h += select('who', 'Who', it.who || 'speaker', opts);
            const seat = SC.slotOf(it.who);
            if (seat) {
                h += select('seat', 'Sitting in Person ' + seat + '’s seat now', SC.seated(seat) || '', [['', 'Nobody yet (the next to join)']].concat(people))
                    + '<div class="mt-pro-note">People take the seats in the order they join, so this box is ready before they arrive.</div>';
            }
            h += check('nt', 'Name tag', it.nt !== 0);
        } else if (it.t === 'screen' || it.t === 'cam2') {
            const opts = [['', 'Anyone’s']].concat(people);
            if (it.who && !people.some(([k]) => k === it.who)) opts.push([it.who, (it.nm || 'Someone') + ' (not here now)']);
            h += select('who', 'Whose', it.who || '', opts) + num('i', 'Which one (1 = first)', (Number(it.i) || 0) + 1, 1, 9);
            if (it.t === 'cam2') h += check('nt', 'Name tag', it.nt !== 0);
        } else if (it.t === 'img') {
            if (canLibrary()) h += '<button type="button" class="btn btn-sm btn-outline-light w-100 mt-2" data-pro="replace" data-k="image"><i class="bx bx-image"></i>Replace the picture</button>';
        } else if (it.t === 'video') {
            h += check('loop', 'Loop', it.loop !== 0) + check('snd', 'Sound on (in the mix and the recording)', !!it.snd)
                + (it.snd ? range('vol', 'Clip volume', Math.round((it.vol === undefined ? 1 : it.vol) * 100), 0, 100, '%') : '')
                + '<div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="restart">Play from the start</button>' + (canLibrary() ? '<button type="button" data-pro="replace" data-k="video">Replace the clip</button>' : '') + '</div>';
        } else if (it.t === 'text') {
            h += '<label class="mt-pro-sel"><span>Text</span><textarea class="form-control form-control-sm" rows="3" maxlength="500" data-pro-f="tx">' + esc(it.tx || '') + '</textarea></label>'
                + select('f', 'Font', it.f || '', [['', 'The look’s font']].concat((C.fonts || []).map((x) => [x, x])))
                + '<div class="mt-pro-grid2">' + range('s', 'Size', Math.round((Number(it.s) || 0.08) * 100), 2, 40, '%') + select('wt', 'Weight', it.wt || 700, [[400, 'Regular'], [600, 'Semi-bold'], [700, 'Bold'], [800, 'Extra bold']]) + '</div>'
                + '<div class="mt-seg mt-pro-align" role="group" aria-label="Alignment">' + [['l', 'bx-align-left'], ['c', 'bx-align-middle'], ['r', 'bx-align-right']].map(([k, i]) => '<button type="button" data-pro="align" data-k="' + k + '" class="' + ((it.al || 'c') === k ? 'active' : '') + '"><i class="bx ' + i + '"></i></button>').join('') + '</div>'
                + colour('c', 'Colour', it.c || '#ffffff') + check('sh', 'Shadow', !!it.sh) + check('bgOn', 'Box behind the text', !!it.bg)
                + (it.bg ? colour('bg', 'Box colour', it.bg) : '');
        } else if (it.t === 'color') {
            h += colour('c', it.c2 ? 'From' : 'Colour', it.c || '#6e5bff') + check('grad', 'Gradient', !!it.c2)
                + (it.c2 ? colour('c2', 'To', it.c2) + range('ang', 'Direction', Math.round(Number(it.ang) || 0), 0, 360, '°') : '');
        } else if (it.t === 'lower') {
            h += '<label class="mt-pro-sel"><span>Name line</span><input class="form-control form-control-sm" data-pro-f="ti" maxlength="80" value="' + esc(it.ti || '') + '"></label>'
                + '<label class="mt-pro-sel"><span>Second line</span><input class="form-control form-control-sm" data-pro-f="sub" maxlength="120" value="' + esc(it.sub || '') + '"></label>'
                + '<div class="mt-pro-note">In your brand’s colours (the room’s look).</div><div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="restart">Play it again</button></div>';
        } else if (it.t === 'timer') {
            h += '<div class="mt-pro-note">Shows the hot-seat timer here while one runs (start it in Studio &gt; Text).</div>';
        } else if (it.t === 'banner') {
            h += '<div class="mt-pro-note">Shows the banner or ticker here while one is up (Studio &gt; Text).</div>';
        } else if (it.t === 'card') {
            h += '<div class="mt-pro-note">Shows the card (“Starting soon”, “Be right back”, …) in this box instead of the whole stage.</div>';
        } else if (T && typeof T.props === 'function') {
            h += T.props(it, { num, range, check, select, colour, esc });
        }
        return h + '</div>';
    }

    // ------------------------------------------------------------------
    // Panel events
    // ------------------------------------------------------------------

    function onClick(e) {
        const b = e.target.closest('[data-pro]');
        if (!b || b.disabled) return;
        const a = b.dataset.pro, id = b.dataset.id;
        switch (a) {
            case 'tr':
                prefs.tr = b.dataset.k === 'cut' || (b.dataset.k === 'bump' && BU) ? b.dataset.k : 'fade';
                savePrefs();
                renderScenes();
                if (prefs.tr === 'bump' && !BU.list().length) BU.open(); // nothing to play yet: pick a video
                break;
            case 'bump-open': BU.open(); break;
            case 'scene-tin':
                ST.menuFor = null;
                renderScenes();
                BU.open({ scene: id, pref: trNow() });
                break;
            case 'scene-pick': pickScene(id); break;
            case 'scene-live': goLive(id); break;
            case 'go-live': goLive(ST.editId); break;
            case 'scene-menu':
                ST.menuFor = ST.menuFor === id ? null : id;
                ST.ask = null;
                renderScenes();
                break;
            case 'scene-rename': {
                const s = SC.byId(S.scene, id);
                ST.ask = { kind: 'rename', id, value: s ? s.n : '' };
                ST.menuFor = null;
                renderScenes();
                break;
            }
            case 'tpl-save': {
                const s = SC.byId(S.scene, id);
                ST.ask = { kind: 'template', id, value: s ? s.n : '' };
                ST.menuFor = null;
                renderScenes();
                break;
            }
            case 'ask-cancel':
                ST.ask = null;
                renderScenes();
                break;
            case 'scene-dup': ST.menuFor = null; duplicateScene(id); break;
            case 'scene-up': moveScene(id, -1); break;
            case 'scene-down': moveScene(id, 1); break;
            case 'scene-del': deleteScene(id); break;
            case 'scene-add': addScene(); break;
            case 'scene-seats': addSeatScene(); break;
            case 'scene-reel': addReelScene(); break;
            case 'tpl-list': loadTemplates(); break;
            case 'preset-list': loadPresets(); break;
            case 'preset-close': ST.presets = null; renderScenes(); break;
            case 'preset-save': savePreset(); break;
            case 'preset-load': loadPreset(id); break;
            case 'preset-del': deletePreset(id); break;
            case 'tpl-close': ST.tpl = null; renderScenes(); break;
            case 'tpl-add': addFromTemplate(id); break;
            case 'tpl-del': deleteTemplate(id); break;
            case 'undo': undo(); break;
            case 'redo': redo(); break;
            case 'edit-toggle':
                ST.editing = !ST.editing;
                if (ST.editing) ensureStored();
                renderSources();
                updateLayer();
                break;
            case 'add': {
                const t = b.dataset.t;
                if (t === 'img') openPicker('image');
                else if (t === 'video') openPicker('video');
                else if (SC.TYPES[t] && typeof SC.TYPES[t].onAdd === 'function') SC.TYPES[t].onAdd(ST);
                else addItem(t);
                break;
            }
            case 'add-logo': addLogo(); break;
            case 'add-seat': addSeat(); break;
            case 'canvas': setCanvas(b.dataset.k); break;
            case 'aid': toggleAid(b.dataset.k); break;
            case 'grid-kind': setGridKind(b.dataset.k); break;
            case 'people-lay': setPeopleLayout(b.dataset.k); break;
            case 'people-shape': setPeopleShape(b.dataset.k); break;
            case 'shadow': setShadow(b.dataset.k); break;
            case 'af-where': setFocus({ area: b.dataset.k === 'area' ? 1 : 0 }); break;
            case 'pick-close': ST.pick = null; renderPick(); break;
            case 'pick': useMedia(b.dataset.mid, b.dataset.name); break;
            case 'replace': openPicker(b.dataset.k === 'video' ? 'video' : 'image', ST.sel); break;
            case 'sel':
                ST.sel = ST.sel === id ? null : id;
                renderSources();
                break;
            case 'vis': toggleFlag(id, 'hide'); break;
            case 'lock': toggleFlag(id, 'lock'); break;
            case 'up': moveItem(id, 1); break;
            case 'down': moveItem(id, -1); break;
            case 'del': removeItem(id); break;
            case 'item-dup': if (ST.sel) duplicateItem(ST.sel); break;
            case 'box-full': if (ST.sel) { pushUndo(); mutate(ST.sel, (it) => Object.assign(it, { x: 0, y: 0, w: 1, h: 1 }), true); renderPropsSoon(); } break;
            case 'box-center': if (ST.sel) { pushUndo(); mutate(ST.sel, (it) => Object.assign(it, { x: round((1 - it.w) / 2), y: round((1 - it.h) / 2) }), true); renderPropsSoon(); } break;
            case 'box-shape': if (ST.sel) matchShape(ST.sel); break;
            case 'restart': if (ST.sel) { pushUndo(); mutate(ST.sel, (it) => (it.st = round(Meet.stageT() + 0.2, 100)), true); } break;
            case 'align': if (ST.sel) { pushUndo(); mutate(ST.sel, (it) => setField(it, 'al', b.dataset.k), true); renderPropsSoon(); } break;
            case 'swatch':
                if (ST.sel) {
                    pushUndo();
                    mutate(ST.sel, (it) => setField(it, b.dataset.f, b.dataset.c), true);
                    renderPropsSoon();
                }
                break;
            case 'mx-mute': {
                const k = b.dataset.k;
                MX.mute(k, k === 'mic' ? M.micOn : !MX.muted(k));
                setTimeout(renderMixer, k === 'mic' ? 300 : 0);
                break;
            }
            case 'mx-remove': MX.removeInput(b.dataset.k.slice(3)); break;
            default: {
                const f = ST.sel && findItem(ST.sel);
                const T = f && SC.TYPES[f.item.t];
                if (T && typeof T.action === 'function') T.action(a, f.item, b, ST);
                break;
            }
            case 'mx-add': {
                const sel = $('mtProInput');
                if (!sel || !sel.value) return;
                b.disabled = true;
                MX.addInput(sel.value, sel.options[sel.selectedIndex].text).then(() => renderMixer()).catch((err) => {
                    Meet.toast('error', err.message);
                    b.disabled = false;
                });
                break;
            }
        }
    }
    let propsTimer = null;
    function renderPropsSoon() {
        clearTimeout(propsTimer);
        propsTimer = setTimeout(renderProps, 30);
    }
    function matchShape(id) {
        const f = findItem(id);
        if (!f) return;
        const it = f.item;
        let w = 0, h = 0;
        if (it.t === 'img') {
            const img = SC.imageFor(it);
            if (img) {
                w = img.naturalWidth;
                h = img.naturalHeight;
            }
        } else if (it.t === 'video') {
            const v = qsa('video').find((x) => x.currentSrc === it.src || x.src === it.src);
            if (v) {
                w = v.videoWidth;
                h = v.videoHeight;
            }
        }
        if (!w || !h) return;
        pushUndo();
        mutate(id, (x) => {
            x.h = round(x.w * (S.W / S.H) / (w / h));
            const crop = x.crop;
            if (crop) {
                const cw = 1 - crop[0] - crop[2], ch = 1 - crop[1] - crop[3];
                x.h = round(x.w * (S.W / S.H) / ((w * cw) / (h * ch)));
            }
        }, true);
        renderPropsSoon();
    }
    function onInput(e) {
        const el = e.target;
        if (el.dataset.proFader !== undefined) {
            const k = el.dataset.proFader, v = Number(el.value) / 100;
            MX.set(k, v);
            const lab = el.closest('.mt-mx-ch') && el.closest('.mt-mx-ch').querySelector('.mt-mx-val');
            if (lab) lab.textContent = Math.round(v * 100) + '%';
            return;
        }
        const key = el.dataset.proF;
        if (!key || !ST.sel || el.type === 'checkbox' || el.tagName === 'SELECT') return;
        if (el.type === 'range') {
            const lab = el.closest('label') && el.closest('label').querySelector('[data-pro-val]');
            if (lab) lab.textContent = el.value + (el.dataset.unit || '');
        }
        mutate(ST.sel, (it) => setField(it, key, el.value, el.checked), false);
    }
    function onChange(e) {
        const el = e.target;
        if (el.dataset.proStudio !== undefined) {
            prefs.studio = el.checked;
            savePrefs();
            if (prefs.studio) {
                const other = SC.list(S.scene).find((s) => s.id !== liveId());
                ST.editId = other ? other.id : liveId();
                ST.sel = null;
            }
            render();
            return;
        }
        if (el.dataset.proDur !== undefined) {
            prefs.dur = clamp(Number(el.value) || 0.6, 0.1, 3);
            savePrefs();
            return;
        }
        if (el.dataset.proAf !== undefined) {
            const k = el.dataset.proAf;
            if (k === 'on') setFocus({ on: el.checked ? 1 : 0 });
            else if (k === 'name') setFocus({ name: el.checked ? 1 : 0 });
            else if (k === 'anim') setFocus({ anim: el.value });
            else if (k === 'secs') setFocus({ secs: Number(el.value) });
            return;
        }
        if (el.dataset.proUpload !== undefined) {
            const files = Array.from(el.files || []);
            el.value = '';
            uploadMany(files);
            return;
        }
        if (el.id === 'mtProNoise') {
            M.setNoise(el.checked).catch((err) => Meet.toast('error', err.message));
            return;
        }
        if (el.dataset.proFader !== undefined) return;
        const key = el.dataset.proF;
        if (!key || !ST.sel) return;
        mutate(ST.sel, (it) => setField(it, key, el.value, el.checked), true);
        if (RESHAPE.has(key) || el.type === 'checkbox') renderPropsSoon();
    }
    function onSubmit(e) {
        if (!e.target.matches('[data-pro-ask]')) return;
        e.preventDefault();
        const a = ST.ask;
        const val = e.target.querySelector('input').value;
        ST.ask = null;
        if (a && a.kind === 'rename') renameScene(a.id, val);
        else if (a && a.kind === 'template') saveTemplate(a.id, val);
        renderScenes();
    }

    // ------------------------------------------------------------------
    // The audio mixer
    // ------------------------------------------------------------------

    let faderBusy = false, mixerStale = false, meterEls = [];
    function renderMixer() {
        const box = $('mtProMixer');
        if (!box || !MX) return;
        if (faderBusy) {
            mixerStale = true;
            return;
        }
        mixerStale = false;
        const chans = MX.channels();
        let h = '<div class="mt-mx-master"><span><i class="bx bx-radio-circle-marked"></i> Recording mix</span><div class="mt-mx-meter is-master"><i data-mx-meter="master"></i></div></div>';
        h += chans.map((c) => {
            const lv = Math.round(MX.level(c.key) * 100);
            const muted = c.key === 'mic' ? !M.micOn : MX.muted(c.key);
            return '<div class="mt-mx-ch' + (muted ? ' is-muted' : '') + '"><div class="mt-mx-top"><i class="bx ' + c.icon + '"></i><span class="mt-mx-name" title="' + esc(c.label) + '">' + esc(c.label) + '</span><span class="mt-mx-val">' + lv + '%</span>'
                + '<button type="button" class="mt-icon-btn' + (muted ? ' is-on' : '') + '" data-pro="mx-mute" data-k="' + esc(c.key) + '" title="' + (muted ? 'Unmute' : 'Mute') + '" aria-pressed="' + muted + '"><i class="bx ' + (muted ? 'bx-volume-mute' : 'bx-volume-full') + '"></i></button>'
                + (c.kind === 'input' ? '<button type="button" class="mt-icon-btn" data-pro="mx-remove" data-k="' + esc(c.key) + '" title="Remove this input"><i class="bx bx-x"></i></button>' : '')
                + '</div><input type="range" class="form-range" min="0" max="150" step="1" value="' + lv + '" data-pro-fader="' + esc(c.key) + '" aria-label="' + esc(c.label) + ' level">'
                + '<div class="mt-mx-meter"><i data-mx-meter="' + esc(c.key) + '"></i></div></div>';
        }).join('');
        h += '<label class="form-check form-switch mt-pro-check"><input type="checkbox" class="form-check-input" id="mtProNoise"' + (M.prefs.noise ? ' checked' : '') + '><span>Noise suppression on my mic</span></label>';
        if (!phone()) {
            const used = new Set(Array.from(MX.inputs.keys()));
            const mics = (M.devices.mics || []).filter((d) => d.deviceId && d.deviceId !== 'default' && d.deviceId !== 'communications' && !used.has(d.deviceId) && d.deviceId !== M.prefs.micId);
            h += '<div class="mt-pro-sub">Extra audio input</div>'
                + (mics.length ? '<div class="mt-pro-row"><select class="form-select form-select-sm flex-grow-1" id="mtProInput" aria-label="Audio input">' + mics.map((d, i) => '<option value="' + esc(d.deviceId) + '">' + esc(d.label || 'Input ' + (i + 1)) + '</option>').join('') + '</select><button type="button" class="btn btn-sm btn-outline-light" data-pro="mx-add"' + (MX.inputs.size >= 4 ? ' disabled' : '') + '><i class="bx bx-plus"></i>Add</button></div>'
                    : '<div class="mt-pro-note">Plug in another microphone or an audio interface to mix it into your voice.</div>');
        }
        h += '<div class="mt-pro-note">100% is as it comes in. For guests this sets what you hear and their level in your recording; above 100% only the recording gets louder. Your levels are kept in this browser.</div>';
        box.innerHTML = h;
        meterEls = qsa('[data-mx-meter]', box).map((el) => [el.dataset.mxMeter, el]);
        startMeters();
    }
    let meterRaf = 0;
    function meterLoop() {
        meterRaf = 0;
        const box = $('mtProMixer');
        if (!box || !box.offsetParent || !prefs.open.mixer || document.hidden) return;
        for (const [k, el] of meterEls) {
            const v = clamp(MX.meter(k), 0, 1);
            el.style.clipPath = 'inset(0 ' + (100 - v * 100).toFixed(1) + '% 0 0)';
        }
        meterRaf = requestAnimationFrame(meterLoop);
    }
    function startMeters() {
        if (!meterRaf && MX) meterRaf = requestAnimationFrame(meterLoop);
    }
    setInterval(startMeters, 1000); // the panel opened again
    let mixTimer = null;
    const mixerSoon = () => {
        clearTimeout(mixTimer);
        mixTimer = setTimeout(renderMixer, 250);
    };
    Meet.on('mixer-inputs', mixerSoon);
    Meet.on('remote-streams', mixerSoon);
    Meet.on('people', mixerSoon);

    // ------------------------------------------------------------------
    // The stage layer: the preview (Studio mode) and the editing handles
    // ------------------------------------------------------------------

    const LY = { layer: null, pv: null, ed: null, mon: null, tag: null, go: null, hint: null, frame: 0, checks: 0, showPv: false, pvMissing: new Set(), drag: null, hover: null, guides: [] };
    function ensureLayer() {
        if (LY.layer) return LY.layer;
        const box = $('mtStageBox');
        if (!box) return null;
        const layer = document.createElement('div');
        layer.className = 'mt-studio-layer';
        layer.hidden = true;
        layer.innerHTML = '<canvas class="mt-pv" hidden></canvas><canvas class="mt-ed"></canvas>'
            + '<div class="mt-pv-tag" hidden></div>'
            + '<div class="mt-pv-mon" hidden><canvas width="320" height="180"></canvas><span>Live</span></div>'
            + '<button type="button" class="btn btn-primary btn-sm mt-pv-go" hidden><i class="bx bx-broadcast"></i><span>Go live</span></button>'
            + '<div class="mt-ed-hint" hidden></div>';
        box.appendChild(layer);
        LY.layer = layer;
        LY.pv = layer.querySelector('.mt-pv');
        LY.ed = layer.querySelector('.mt-ed');
        LY.mon = layer.querySelector('.mt-pv-mon canvas');
        LY.monBox = layer.querySelector('.mt-pv-mon');
        LY.tag = layer.querySelector('.mt-pv-tag');
        LY.go = layer.querySelector('.mt-pv-go');
        LY.hint = layer.querySelector('.mt-ed-hint');
        LY.go.addEventListener('click', (e) => {
            e.stopPropagation();
            goLive(ST.editId);
        });
        LY.ed.addEventListener('pointerdown', onPointerDown);
        LY.ed.addEventListener('pointermove', onPointerMove);
        LY.ed.addEventListener('pointerup', onPointerUp);
        LY.ed.addEventListener('pointercancel', onPointerUp);
        LY.ed.addEventListener('dblclick', onDblClick);
        LY.ed.addEventListener('click', (e) => e.stopPropagation()); // not the stage's picture menu
        if (window.ResizeObserver) new ResizeObserver(sizeLayer).observe(layer);
        window.addEventListener('resize', sizeLayer);
        return layer;
    }
    function sizeLayer() {
        if (!LY.layer || LY.layer.hidden) return;
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        const w = LY.layer.clientWidth, h = LY.layer.clientHeight;
        if (!w || !h) return;
        LY.dpr = dpr;
        // with "Outside" on, the handles' canvas reaches past the stage's edges
        const ew = Math.round((LY.ed.clientWidth || w) * dpr), eh = Math.round((LY.ed.clientHeight || h) * dpr);
        if (LY.ed.width !== ew || LY.ed.height !== eh) {
            LY.ed.width = ew;
            LY.ed.height = eh;
        }
        // the preview is for looking, not the recording: at most 960 pixels wide keeps the stage's frame rate up
        const pw = Math.min(S.W, 960, Math.round(w * dpr)), ph = Math.round(pw * S.H / S.W);
        if (LY.pv.width !== pw || LY.pv.height !== ph) {
            LY.pv.width = pw;
            LY.pv.height = ph;
        }
    }
    function updateLayer() {
        const layer = ensureLayer();
        if (!layer) return;
        const desk = !phone(), host = inRoom && Meet.isHost();
        const showPv = LY.showPv = desk && host && prefs.studio;
        const editing = desk && host && ST.editing;
        // the Studio open, not editing: empty seats still show where their person will appear (only here)
        const ghosts = LY.ghostsOnly = ghostsWanted();
        layer.hidden = !(showPv || editing || ghosts);
        layer.classList.toggle('is-editing', editing);
        // the margin around the stage while editing: room for the rulers, or the "Outside" view
        const mg = margin(), mk = mg.f + ',' + mg.m, roomy = !!(mg.f || mg.m);
        layer.classList.toggle('is-margin', roomy);
        if (LY.mk !== mk) {
            LY.mk = mk;
            const side = 'calc(' + (-mg.f * 100) + '% - ' + mg.m + 'px)', size = 'calc(' + (100 + 200 * mg.f) + '% + ' + 2 * mg.m + 'px)';
            Object.assign(LY.ed.style, roomy ? { left: side, top: side, width: size, height: size } : { left: '', top: '', width: '', height: '' });
            document.body.classList.toggle('mt-edit-margin', roomy);
            if (roomy) document.body.dataset.mtPad = mk;
            else delete document.body.dataset.mtPad;
            fitStageSoon(); // the stage makes room for the margin around it (meet-ui.js fitStage)
        }
        if (ghosts && LY.ed.width) LY.ed.getContext('2d').clearRect(0, 0, LY.ed.width, LY.ed.height);
        LY.pv.hidden = !showPv;
        LY.monBox.hidden = !showPv;
        LY.go.hidden = !showPv;
        LY.tag.hidden = !showPv;
        const live = liveId(), ed = edited();
        if (showPv) {
            const onAir = ed.id === live;
            LY.tag.innerHTML = onAir ? '<b>Preview</b> <span>this scene is live: changes show right away</span>' : '<b>Preview</b> <span>' + esc(ed.n || 'Scene') + ' · not on air</span>';
            LY.tag.classList.toggle('is-live', onAir);
            LY.go.disabled = onAir;
            LY.go.querySelector('span').textContent = onAir ? 'On air' : 'Go live';
        }
        if (!editing && !ghosts && LY.ed.width) LY.ed.getContext('2d').clearRect(0, 0, LY.ed.width, LY.ed.height); // no handles left behind
        LY.hint.hidden = !(editing && !showPv);
        if (!LY.hint.hidden) LY.hint.textContent = 'Editing the live scene: everyone sees your changes. Studio mode lets you prepare a scene first.';
        if (!layer.hidden) sizeLayer();
    }
    const studioOpen = () => !!(Meet.sideTab && Meet.sideTab() === 'studio' && document.body.classList.contains('mt-side-open'));
    /** Empty seats show on the stage while the host has the Studio open (not editing, no preview). */
    const ghostsWanted = () => !phone() && inRoom && Meet.isHost() && !ST.editing && !(prefs.studio) && !!prefs.seats && studioOpen();
    function layerMissing() {
        return LY.showPv ? LY.pvMissing : SC.missing();
    }
    // the layers list says which sources wait for something ("waiting for Person 3 to join"): it follows the stage
    let missingShown = '';
    const missingSig = (m) => Array.from(m || []).sort().join(',');
    Meet.on('rendered', () => {
        if (inRoom && Meet.isHost() && ++LY.checks % 15 === 0 && $('mtProSources') && missingSig(layerMissing()) !== missingShown && !busyField($('mtProSources'))) renderSoon();
        if (LY.checks % 15 === 7 && LY.layer && !!LY.ghostsOnly !== ghostsWanted()) updateLayer(); // the Studio tab opened or closed
        if (!LY.layer || LY.layer.hidden) return;
        LY.frame++;
        if (LY.showPv && (LY.frame % 3 === 0 || LY.drag)) {
            const m = SC.drawPreview(LY.pv, edited());
            if (m) LY.pvMissing = m;
        }
        if (LY.showPv && LY.frame % 6 === 1) {
            const g = LY.mon.getContext('2d');
            g.drawImage(S.canvas, 0, 0, LY.mon.width, LY.mon.height);
        }
        if ((ST.editing || LY.ghostsOnly) && (LY.drag || LY.frame % 2 === 0)) drawHandles();
    });

    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
    const CURSORS = { nw: 'nwse-resize', se: 'nwse-resize', ne: 'nesw-resize', sw: 'nesw-resize', n: 'ns-resize', s: 'ns-resize', e: 'ew-resize', w: 'ew-resize' };
    function handlePoints(it) {
        const { x, y, w, h } = it;
        return { nw: [x, y], n: [x + w / 2, y], ne: [x + w, y], e: [x + w, y + h / 2], se: [x + w, y + h], s: [x + w / 2, y + h], sw: [x, y + h], w: [x, y + h / 2] };
    }
    // ------------------------------------------------------------------
    // Helpers while placing things (only this host sees them): rulers, a grid, what goes past the stage's
    // edges, and where each person will appear while their seat is empty
    // ------------------------------------------------------------------

    const OUTSIDE = 0.12; // "Outside": the editing layer reaches this far past each edge (a share of the stage)
    const RULER = 20; // the rulers' thickness, in screen pixels: they sit in a margin just outside the stage
    /** The margin around the stage while editing: f, a share of the stage on each side, plus m screen pixels. */
    function margin() {
        if (!ST.editing || phone() || !inRoom || !Meet.isHost()) return { f: 0, m: 0 };
        if (prefs.outside) return { f: OUTSIDE, m: 0 };
        return { f: 0, m: prefs.ruler ? RULER : 0 };
    }
    /** Where the stage sits on the editing canvas (cw x ch; k: its pixels per screen pixel). */
    function geo(cw, ch, k) {
        const { f, m } = margin(), M = m * k;
        const SW = (cw - 2 * M) / (1 + 2 * f), SH = (ch - 2 * M) / (1 + 2 * f);
        return { SW, SH, ox: f * SW + M, oy: f * SH + M };
    }
    const GRID_KINDS = [
        ['thirds', 'Thirds', 'Lines at the thirds, across and down: a classic guide for placing people and words'],
        ['quarters', 'Quarters', 'Lines at a quarter, the middle and three quarters'],
        ['squares', 'Squares', 'Small even squares, for lining things up exactly'],
        ['middle', 'Middle', 'Just the middle, across and down'],
    ];
    const gridKind = () => (GRID_KINDS.some(([k]) => k === prefs.gridKind) ? prefs.gridKind : 'thirds');
    /** One kind of grid's lines, as fractions of a stage of aw x ah (squares: n across the long side). */
    function gridFracs(kind, aw, ah, n) {
        if (kind === 'quarters') return { xs: [0.25, 0.5, 0.75], ys: [0.25, 0.5, 0.75] };
        if (kind === 'middle') return { xs: [0.5], ys: [0.5] };
        if (kind === 'squares') {
            const cell = Math.max(aw, ah) / (n || 16), xs = [], ys = [];
            for (let x = cell; x < aw - cell * 0.1; x += cell) xs.push(x / aw);
            for (let y = cell; y < ah - cell * 0.1; y += cell) ys.push(y / ah);
            return { xs, ys };
        }
        return { xs: [1 / 3, 2 / 3], ys: [1 / 3, 2 / 3] };
    }
    /** The chosen grid's lines (fractions of the stage): what is drawn is what sources snap to. */
    const gridLines = () => gridFracs(gridKind(), S.W, S.H);
    /** A small picture of a grid for its button, in the stage's own shape. */
    function gridIcon(kind) {
        const ar = S.W / S.H, H = 18, W = Math.round(Math.max(12, Math.min(32, H * ar))), h = ar >= 1 ? Math.round(Math.min(H, W / ar)) : H;
        const { xs, ys } = gridFracs(kind, W, h, 8);
        const dash = kind === 'middle' ? ' stroke-dasharray="2.5 2"' : '';
        const d = xs.map((x) => 'M' + (x * W).toFixed(1) + ' 0V' + h).concat(ys.map((y) => 'M0 ' + (y * h).toFixed(1) + 'H' + W)).join('');
        return '<svg viewBox="-1 -1 ' + (W + 2) + ' ' + (h + 2) + '" width="' + (W + 2) + '" height="' + (h + 2) + '" aria-hidden="true">'
            + '<rect x="0" y="0" width="' + W + '" height="' + h + '" rx="2.5" fill="currentColor" fill-opacity=".08" stroke="currentColor" stroke-opacity=".5"/>'
            + '<path d="' + d + '" stroke="currentColor" stroke-width="1"' + dash + ' fill="none"/></svg>';
    }
    /** An empty seat: a dashed box (or circle) with a person's outline, "Person 2 · appears here". */
    function drawGhost(g, it, r, dpr) {
        const seat = SC.slotOf(it.who);
        const [x, y, w, h] = r;
        g.save();
        g.beginPath();
        if (it.cir) g.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2);
        else S.rr(g, x, y, w, h, Math.min(w, h) * (it.rad !== undefined ? Number(it.rad) : 0.045));
        g.fillStyle = 'rgba(255,212,59,.20)';
        g.fill();
        g.setLineDash([7 * dpr, 5 * dpr]);
        g.lineWidth = 2 * dpr;
        g.strokeStyle = 'rgba(190,180,255,.95)';
        g.stroke();
        g.setLineDash([]);
        g.clip();
        // head and shoulders
        const u = Math.min(w, h);
        g.fillStyle = 'rgba(255,255,255,.28)';
        g.beginPath();
        g.arc(x + w / 2, y + h * 0.42, u * 0.15, 0, Math.PI * 2);
        g.fill();
        g.beginPath();
        g.ellipse(x + w / 2, y + h * 0.42 + u * 0.42, u * 0.3, u * 0.22, 0, Math.PI, 0);
        g.fill();
        g.restore();
        g.save();
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        const big = Math.max(10 * dpr, Math.min(16 * dpr, u * 0.12));
        g.font = '800 ' + Math.round(big) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        g.fillStyle = '#ffffff';
        g.shadowColor = 'rgba(0,0,0,.6)';
        g.shadowBlur = 4 * dpr;
        const name = seat ? 'Person ' + seat : SC.label(it);
        g.fillText(name, x + w / 2, y + h * 0.16 + big / 2, Math.max(20, w - 10 * dpr));
        // the second line only where it can be read: a small box just says who sits there
        const sub = seat ? (seat === 1 ? 'the first to join appears here' : 'the ' + ordinal(seat) + ' to join appears here') : waitingText(it);
        g.font = '600 ' + Math.round(big * 0.72) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        if (h >= big * 4 && g.measureText(sub).width <= w - 10 * dpr) {
            g.fillStyle = 'rgba(255,255,255,.85)';
            g.fillText(sub, x + w / 2, y + h - big * 0.9);
        }
        g.restore();
    }
    function drawRulers(g, G, dpr, sel) {
        const { SW, SH, ox, oy } = G;
        const rw = refW(), rh = refH();
        const T = RULER * dpr; // they sit just outside the stage, never over it
        const steps = [10, 20, 25, 50, 100, 200, 250, 500, 1000];
        const major = steps.find((st) => (st * SW) / rw >= 64 * dpr) || 1000;
        const minor = major / (major % 25 === 0 && major !== 50 ? 5 : 2);
        const top = oy - T, left = ox - T;
        g.save();
        g.fillStyle = 'rgba(26,27,20,.96)';
        g.fillRect(ox, top, SW, T);
        g.fillRect(left, oy, T, SH);
        g.fillRect(left, top, T, T); // the corner where they meet
        if (sel) {
            // the chosen source's place, kept to the rulers' length when it reaches past the edges
            g.fillStyle = 'rgba(255,224,102,.6)';
            const x0 = Math.max(0, sel.x), x1 = Math.min(1, sel.x + sel.w), y0 = Math.max(0, sel.y), y1 = Math.min(1, sel.y + sel.h);
            if (x1 > x0) g.fillRect(ox + x0 * SW, top, (x1 - x0) * SW, T);
            if (y1 > y0) g.fillRect(left, oy + y0 * SH, T, (y1 - y0) * SH);
        }
        g.strokeStyle = 'rgba(255,255,255,.55)';
        g.fillStyle = 'rgba(255,255,255,.88)';
        g.lineWidth = Math.max(1, dpr);
        g.font = '600 ' + Math.round(9 * dpr) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        g.textAlign = 'left';
        g.beginPath();
        g.textBaseline = 'top';
        for (let v = 0; v <= rw + 0.5; v += minor) {
            const X = ox + (v / rw) * SW, isMajor = Math.abs(v / major - Math.round(v / major)) < 1e-6;
            g.moveTo(X, top + T);
            g.lineTo(X, top + T - (isMajor ? T * 0.5 : T * 0.22));
            const lab = String(Math.round(v));
            // a number that would run past the end is left out, not cut
            if (isMajor && v > 0 && X + 2 * dpr + g.measureText(lab).width <= ox + SW - 2 * dpr) g.fillText(lab, X + 2 * dpr, top + 2 * dpr);
        }
        g.textBaseline = 'bottom';
        for (let v = 0; v <= rh + 0.5; v += minor) {
            const Y = oy + (v / rh) * SH, isMajor = Math.abs(v / major - Math.round(v / major)) < 1e-6;
            g.moveTo(left + T, Y);
            g.lineTo(left + T - (isMajor ? T * 0.5 : T * 0.22), Y);
            const lab = String(Math.round(v));
            if (isMajor && v > 0 && Y + 2 * dpr + g.measureText(lab).width <= oy + SH - 2 * dpr) {
                g.save();
                g.translate(left + 2 * dpr, Y + 2 * dpr);
                g.rotate(Math.PI / 2);
                g.fillText(lab, 0, 0);
                g.restore();
            }
        }
        g.stroke();
        // the corner says what the numbers count
        g.fillStyle = 'rgba(255,255,255,.5)';
        g.font = '700 ' + Math.round(8 * dpr) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('px', left + T / 2, top + T / 2);
        g.restore();
    }
    /** The chosen grid, one kind at a time, with a dark edge under each line so it shows on light and dark pictures alike. */
    function drawGrid(g, G, dpr) {
        const { SW, SH, ox, oy } = G;
        const { xs, ys } = gridLines(), kind = gridKind();
        g.save();
        g.beginPath();
        for (const x of xs) {
            const X = Math.round(ox + x * SW) + 0.5;
            g.moveTo(X, oy);
            g.lineTo(X, oy + SH);
        }
        for (const y of ys) {
            const Y = Math.round(oy + y * SH) + 0.5;
            g.moveTo(ox, Y);
            g.lineTo(ox + SW, Y);
        }
        if (kind === 'middle') g.setLineDash([7 * dpr, 5 * dpr]);
        const fine = kind === 'squares';
        g.lineWidth = (fine ? 2 : 3) * dpr;
        g.strokeStyle = fine ? 'rgba(0,0,0,.18)' : 'rgba(0,0,0,.3)';
        g.stroke();
        g.lineWidth = Math.max(1, dpr);
        g.strokeStyle = fine ? 'rgba(255,255,255,.42)' : 'rgba(255,255,255,.78)';
        g.stroke();
        g.restore();
    }
    let outsideTiles = null;
    /** Small repeating tiles for the "Outside" view: a light checkerboard (not part of the picture) and red stripes (cut off). */
    function outsidePatterns(g, dpr) {
        const c = Math.round(8 * dpr);
        if (outsideTiles && outsideTiles.c === c) return outsideTiles;
        const a = document.createElement('canvas');
        a.width = a.height = c * 2;
        const ag = a.getContext('2d');
        ag.fillStyle = '#3b3e5e';
        ag.fillRect(0, 0, c * 2, c * 2);
        ag.fillStyle = '#4b4f75';
        ag.fillRect(0, 0, c, c);
        ag.fillRect(c, c, c, c);
        const s = c * 2, b = document.createElement('canvas');
        b.width = b.height = s;
        const bg = b.getContext('2d');
        bg.strokeStyle = 'rgba(255,92,77,.5)';
        bg.lineWidth = s * 0.22;
        bg.beginPath();
        for (const k of [0, 1, 2]) {
            bg.moveTo(k * s - s, s);
            bg.lineTo(k * s, 0);
        }
        bg.stroke();
        outsideTiles = { c, checker: g.createPattern(a, 'repeat'), stripes: g.createPattern(b, 'repeat') };
        return outsideTiles;
    }
    /** Past the stage's edges: a light checkerboard, what reaches into it as it would look (striped red: cut off in the video), and the stage's outline. */
    function drawOutside(g, cw, ch, G, dpr, scene) {
        const { SW, SH, ox, oy } = G, pt = outsidePatterns(g, dpr);
        const over = (scene.items || []).filter((it) => !it.hide && (it.x < 0 || it.y < 0 || it.x + it.w > 1 || it.y + it.h > 1));
        g.save();
        g.beginPath();
        g.rect(0, 0, cw, ch);
        g.rect(ox, oy, SW, SH);
        g.clip('evenodd');
        g.fillStyle = pt.checker;
        g.fillRect(0, 0, cw, ch);
        if (SC.drawOverflow) {
            g.globalAlpha = 0.85;
            SC.drawOverflow(g, over.length ? scene : null, ox, oy, SW, SH);
            g.globalAlpha = 1;
        }
        for (const it of over) {
            const r = [ox + it.x * SW, oy + it.y * SH, it.w * SW, it.h * SH];
            g.fillStyle = pt.stripes;
            g.fillRect(r[0], r[1], r[2], r[3]);
            g.strokeStyle = 'rgba(255,92,77,.95)';
            g.setLineDash([6 * dpr, 4 * dpr]);
            g.lineWidth = 1.5 * dpr;
            g.strokeRect(r[0] + 0.5, r[1] + 0.5, r[2] - 1, r[3] - 1);
            g.setLineDash([]);
        }
        g.restore();
        g.save();
        g.strokeStyle = '#ffffff';
        g.lineWidth = 2 * dpr;
        g.strokeRect(ox - dpr, oy - dpr, SW + 2 * dpr, SH + 2 * dpr);
        // what this is, on a dark pill under the stage, so it reads on the checkerboard
        const txt = over.length ? 'Outside the stage: the striped parts are cut off in the video' : 'Outside the stage: not in the video';
        g.font = '700 ' + Math.round(10.5 * dpr) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        const th = 19 * dpr, tw = Math.min(SW, g.measureText(txt).width + 16 * dpr);
        const lx = ox + SW - tw, ly = Math.min(ch - th - 3 * dpr, oy + SH + 6 * dpr);
        g.fillStyle = 'rgba(26,27,20,.92)';
        g.beginPath();
        S.rr(g, lx, ly, tw, th, th / 2);
        g.fill();
        g.fillStyle = '#ffffff';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(txt, lx + tw / 2, ly + th / 2 + 0.5 * dpr, tw - 12 * dpr);
        g.restore();
    }
    function drawHandles() {
        const cv = LY.ed, g = cv.getContext('2d');
        const cw = cv.width, ch = cv.height, dpr = LY.dpr || 1;
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, cw, ch);
        if (LY.ghostsOnly) {
            // not editing, the Studio open: where each person will appear while their seat is empty
            const live = SC.live(), missing = SC.missing();
            for (const it of (live && live.items) || []) {
                if (!it.hide && it.t === 'cam' && SC.slotOf(it.who) && missing.has(it.id)) drawGhost(g, it, [it.x * cw, it.y * ch, it.w * cw, it.h * ch], dpr);
            }
            return;
        }
        const G = geo(cw, ch, dpr), { SW, SH, ox, oy } = G;
        const scene = edited(), missing = layerMissing();
        if (margin().f) drawOutside(g, cw, ch, G, dpr, scene);
        if (prefs.grid) drawGrid(g, G, dpr);
        g.lineWidth = Math.max(1, dpr);
        g.font = '600 ' + Math.round(11 * dpr) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        g.textBaseline = 'middle';
        for (const it of scene.items || []) {
            if (it.hide) continue;
            const r = [ox + it.x * SW, oy + it.y * SH, it.w * SW, it.h * SH];
            const sel = it.id === ST.sel, hov = it.id === LY.hover;
            if (missing.has(it.id)) {
                if (it.t === 'cam' && SC.slotOf(it.who)) drawGhost(g, it, r, dpr);
                else {
                    g.fillStyle = 'rgba(255,212,59,.14)';
                    g.fillRect(r[0], r[1], r[2], r[3]);
                    g.fillStyle = 'rgba(255,255,255,.75)';
                    g.textAlign = 'center';
                    g.fillText(SC.label(it) + ' · ' + waitingText(it), r[0] + r[2] / 2, r[1] + r[3] / 2, Math.max(20, r[2] - 8 * dpr));
                }
            }
            if (!sel) {
                g.setLineDash([5 * dpr, 4 * dpr]);
                g.strokeStyle = hov ? 'rgba(255,255,255,.9)' : 'rgba(255,255,255,.38)';
                if (it.cir) {
                    g.beginPath();
                    g.ellipse(r[0] + r[2] / 2, r[1] + r[3] / 2, r[2] / 2, r[3] / 2, 0, 0, Math.PI * 2);
                    g.stroke();
                } else g.strokeRect(r[0] + 0.5, r[1] + 0.5, r[2] - 1, r[3] - 1);
                g.setLineDash([]);
            }
        }
        const sel = ST.sel && (scene.items || []).find((it) => it.id === ST.sel && !it.hide);
        let tag = null;
        if (sel) {
            const r = [ox + sel.x * SW, oy + sel.y * SH, sel.w * SW, sel.h * SH];
            g.strokeStyle = '#ffd43b';
            g.lineWidth = 2 * dpr;
            g.strokeRect(r[0], r[1], r[2], r[3]);
            if (sel.cir) {
                g.beginPath();
                g.ellipse(r[0] + r[2] / 2, r[1] + r[3] / 2, r[2] / 2, r[3] / 2, 0, 0, Math.PI * 2);
                g.stroke();
            }
            const label = SC.label(sel) + '  ' + Math.round(sel.x * refW()) + ', ' + Math.round(sel.y * refH()) + '  ' + Math.round(sel.w * refW()) + ' × ' + Math.round(sel.h * refH()) + (sel.lock ? '  (locked)' : '');
            g.textAlign = 'left';
            const tw = g.measureText(label).width + 12 * dpr, th = 18 * dpr;
            // above the box when there is room (not over the rulers), else just inside it; kept on screen, drawn last
            const inX = prefs.ruler ? ox : 0, above = r[1] - th - 3 * dpr;
            const ly = above >= (prefs.ruler ? oy : 0) ? above : Math.max(prefs.ruler ? oy : 0, r[1]) + 3 * dpr;
            tag = { label, x: Math.max(inX, Math.min(cw - tw, r[0])), y: Math.min(ch - th, ly), tw, th };
            if (!sel.lock) {
                const s = 8 * dpr, pts = handlePoints(sel);
                for (const k of HANDLES) {
                    const [hx, hy] = pts[k];
                    g.fillStyle = '#ffffff';
                    g.strokeStyle = '#f0ad00';
                    g.lineWidth = 1.5 * dpr;
                    g.fillRect(ox + hx * SW - s / 2, oy + hy * SH - s / 2, s, s);
                    g.strokeRect(ox + hx * SW - s / 2, oy + hy * SH - s / 2, s, s);
                }
            }
        }
        if (LY.guides.length) {
            g.strokeStyle = '#ff5c4d';
            g.lineWidth = Math.max(1, dpr);
            g.setLineDash([]);
            for (const gd of LY.guides) {
                g.beginPath();
                if (gd.x !== undefined) {
                    g.moveTo(ox + gd.x * SW, 0);
                    g.lineTo(ox + gd.x * SW, ch);
                } else {
                    g.moveTo(0, oy + gd.y * SH);
                    g.lineTo(cw, oy + gd.y * SH);
                }
                g.stroke();
            }
        }
        if (prefs.ruler) drawRulers(g, G, dpr, sel);
        if (tag) {
            g.textAlign = 'left';
            g.textBaseline = 'middle';
            g.fillStyle = '#ffd43b';
            g.fillRect(tag.x, tag.y, tag.tw, tag.th);
            g.fillStyle = '#1c1d16';
            g.fillText(tag.label, tag.x + 6 * dpr, tag.y + tag.th / 2);
        }
    }

    /** Where the pointer is, in fractions of the stage (bw, bh: the stage's size on screen). */
    function frac(e) {
        const b = LY.ed.getBoundingClientRect(), G = geo(b.width, b.height, 1);
        return { x: (e.clientX - b.left - G.ox) / G.SW, y: (e.clientY - b.top - G.oy) / G.SH, bw: G.SW, bh: G.SH };
    }
    function handleAt(it, p) {
        const tx = 9 / p.bw, ty = 9 / p.bh, pts = handlePoints(it);
        for (const k of HANDLES) if (Math.abs(p.x - pts[k][0]) <= tx && Math.abs(p.y - pts[k][1]) <= ty) return k;
        return null;
    }
    function itemAt(p) {
        const items = edited().items || [];
        for (let i = items.length - 1; i >= 0; i--) {
            const it = items[i];
            if (it.hide) continue;
            if (p.x >= it.x && p.x <= it.x + it.w && p.y >= it.y && p.y <= it.y + it.h) return it;
        }
        return null;
    }
    function onPointerDown(e) {
        if (e.button !== 0) return;
        ensureStored();
        const p = frac(e);
        const scene = edited();
        const cur = ST.sel && (scene.items || []).find((it) => it.id === ST.sel && !it.hide);
        const h = cur && !cur.lock ? handleAt(cur, p) : null;
        let it = h ? cur : itemAt(p);
        if (!it) {
            if (ST.sel) {
                ST.sel = null;
                renderSources();
            }
            return;
        }
        if (ST.sel !== it.id) {
            ST.sel = it.id;
            renderSources();
        }
        if (it.lock) return;
        pushUndo();
        LY.drag = { id: it.id, mode: h ? 'resize' : 'move', h, p0: p, box0: { x: it.x, y: it.y, w: it.w, h: it.h }, moved: false };
        LY.ed.setPointerCapture(e.pointerId);
        e.preventDefault();
    }
    function snapLines(skipId) {
        const xs = [0, 0.5, 1], ys = [0, 0.5, 1];
        if (prefs.grid) {
            // only the lines the grid shows
            const gl = gridLines();
            xs.push(...gl.xs);
            ys.push(...gl.ys);
        }
        for (const o of edited().items || []) {
            if (o.id === skipId || o.hide) continue;
            xs.push(o.x, o.x + o.w / 2, o.x + o.w);
            ys.push(o.y, o.y + o.h / 2, o.y + o.h);
        }
        return { xs, ys };
    }
    function bestSnap(edges, cands, tol) {
        let best = null;
        for (const e of edges) for (const c of cands) {
            const d = c - e;
            if (Math.abs(d) <= tol && (!best || Math.abs(d) < Math.abs(best.d))) best = { d, at: c };
        }
        return best;
    }
    function onPointerMove(e) {
        const p = frac(e);
        const d = LY.drag;
        if (!d) {
            const scene = edited();
            const cur = ST.sel && (scene.items || []).find((it) => it.id === ST.sel && !it.hide);
            const h = cur && !cur.lock ? handleAt(cur, p) : null;
            const over = h ? cur : itemAt(p);
            LY.ed.style.cursor = h ? CURSORS[h] : over ? (over.lock ? 'default' : 'move') : 'default';
            const hid = over ? over.id : null;
            if (hid !== LY.hover) LY.hover = hid;
            return;
        }
        const dx = p.x - d.p0.x, dy = p.y - d.p0.y;
        if (!d.moved && Math.abs(dx * p.bw) < 2 && Math.abs(dy * p.bh) < 2) return;
        d.moved = true;
        const b = Object.assign({}, d.box0);
        const tolX = 7 / p.bw, tolY = 7 / p.bh, MIN = 0.02;
        const lines = e.altKey ? null : snapLines(d.id);
        LY.guides = [];
        if (d.mode === 'move') {
            b.x += dx;
            b.y += dy;
            if (lines) {
                const sx = bestSnap([b.x, b.x + b.w / 2, b.x + b.w], lines.xs, tolX);
                if (sx) {
                    b.x += sx.d;
                    LY.guides.push({ x: sx.at });
                }
                const sy = bestSnap([b.y, b.y + b.h / 2, b.y + b.h], lines.ys, tolY);
                if (sy) {
                    b.y += sy.d;
                    LY.guides.push({ y: sy.at });
                }
            }
        } else {
            const h = d.h, x2 = d.box0.x + d.box0.w, y2 = d.box0.y + d.box0.h;
            if (h.indexOf('w') >= 0) {
                let nx = d.box0.x + dx;
                const s = lines && bestSnap([nx], lines.xs, tolX);
                if (s) {
                    nx += s.d;
                    LY.guides.push({ x: s.at });
                }
                b.x = Math.min(nx, x2 - MIN);
                b.w = x2 - b.x;
            }
            if (h.indexOf('e') >= 0) {
                let nr = x2 + dx;
                const s = lines && bestSnap([nr], lines.xs, tolX);
                if (s) {
                    nr += s.d;
                    LY.guides.push({ x: s.at });
                }
                b.w = Math.max(MIN, nr - d.box0.x);
            }
            if (h.indexOf('n') >= 0) {
                let ny = d.box0.y + dy;
                const s = lines && bestSnap([ny], lines.ys, tolY);
                if (s) {
                    ny += s.d;
                    LY.guides.push({ y: s.at });
                }
                b.y = Math.min(ny, y2 - MIN);
                b.h = y2 - b.y;
            }
            if (h.indexOf('s') >= 0) {
                let nb = y2 + dy;
                const s = lines && bestSnap([nb], lines.ys, tolY);
                if (s) {
                    nb += s.d;
                    LY.guides.push({ y: s.at });
                }
                b.h = Math.max(MIN, nb - d.box0.y);
            }
            // Shift on a corner: keep the shape
            if (e.shiftKey && h.length === 2) {
                const aspect = d.box0.w / d.box0.h;
                b.h = Math.max(MIN, b.w / aspect);
                if (h.indexOf('n') >= 0) b.y = y2 - b.h;
                LY.guides = [];
            }
        }
        mutate(d.id, (it) => {
            it.x = round(b.x);
            it.y = round(b.y);
            it.w = round(b.w);
            it.h = round(b.h);
        }, false);
        updateNumbers();
    }
    function onPointerUp() {
        const d = LY.drag;
        LY.drag = null;
        LY.guides = [];
        if (d && d.moved) {
            commitNow();
            renderPropsSoon();
        }
    }
    function onDblClick() {
        const f = ST.sel && findItem(ST.sel);
        if (!f) return;
        const el = document.querySelector('#mtProProps [data-pro-f="' + (f.item.t === 'text' ? 'tx' : f.item.t === 'lower' ? 'ti' : 'n') + '"]');
        if (el) {
            prefs.open.sources = 1;
            const det = el.closest('details');
            if (det) det.open = true;
            el.focus();
            if (el.select) el.select();
        }
    }
    /** The X/Y/W/H fields follow a drag without redrawing the form. */
    function updateNumbers() {
        const f = ST.sel && findItem(ST.sel);
        if (!f) return;
        const vals = { x: f.item.x * refW(), y: f.item.y * refH(), w: f.item.w * refW(), h: f.item.h * refH() };
        for (const k of Object.keys(vals)) {
            const el = document.querySelector('#mtProProps [data-pro-f="' + k + '"]');
            if (el && document.activeElement !== el) el.value = Math.round(vals[k]);
        }
    }

    // ------------------------------------------------------------------
    // Keys: 1-9 scenes; while editing: arrows, Delete, Ctrl+Z / Ctrl+Y / Ctrl+D
    // ------------------------------------------------------------------

    document.addEventListener('keydown', (e) => {
        if (!inRoom || !Meet.isHost() || isTyping(e.target) || document.body.classList.contains('modal-open')) return;
        const digit = /^(Digit|Numpad)([1-9])$/.exec(e.code || '');
        if (digit && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const s = SC.list(S.scene)[Number(digit[2]) - 1];
            if (!s) return;
            e.preventDefault();
            if (e.shiftKey) goLive(s.id);
            else pickScene(s.id);
            return;
        }
        const desk = !phone();
        if (e.key === 'Enter' && prefs.studio && desk && !e.ctrlKey && !e.metaKey && (e.target === document.body || e.target === LY.ed)) {
            e.preventDefault();
            goLive(ST.editId);
            return;
        }
        const inPanel = $('mtStudioPro') && $('mtStudioPro').contains(e.target);
        if (!desk || !(ST.editing || inPanel)) return;
        const mod = e.ctrlKey || e.metaKey;
        const k = e.key.toLowerCase();
        if (mod && k === 'z' && !e.shiftKey) {
            e.preventDefault();
            undo();
        } else if (mod && (k === 'y' || (k === 'z' && e.shiftKey))) {
            e.preventDefault();
            redo();
        } else if (mod && k === 'd' && ST.sel) {
            e.preventDefault();
            duplicateItem(ST.sel);
        } else if (!mod && ST.editing && ST.sel && (e.key === 'Delete' || e.key === 'Backspace')) {
            e.preventDefault();
            removeItem(ST.sel);
        } else if (!mod && ST.editing && e.key === 'Escape') {
            ST.sel = null;
            renderSources();
        } else if (!mod && ST.editing && ST.sel && e.key.indexOf('Arrow') === 0) {
            const f = findItem(ST.sel);
            if (!f || f.item.lock) return;
            e.preventDefault();
            const step = e.shiftKey ? 10 : 1;
            if (!e.repeat) pushUndo();
            mutate(ST.sel, (it) => {
                if (e.key === 'ArrowLeft') it.x = round(it.x - step / refW());
                if (e.key === 'ArrowRight') it.x = round(it.x + step / refW());
                if (e.key === 'ArrowUp') it.y = round(it.y - step / refH());
                if (e.key === 'ArrowDown') it.y = round(it.y + step / refH());
            }, false);
            updateNumbers();
        }
    });

    // ------------------------------------------------------------------
    // Keeping up with the room
    // ------------------------------------------------------------------

    // in the room: meet-ui.js puts the class on the page (no event for a direct join)
    function roomCheck() {
        const now = document.body.classList.contains('mt-in-room');
        if (now === inRoom) return;
        inRoom = now;
        if (!inRoom) ST.editing = false;
        render();
        if (inRoom && Meet.isHost() && MX && !phone()) MX.restoreInputs().then(() => renderMixer()).catch(() => null);
    }
    new MutationObserver(roomCheck).observe(document.body, { attributes: true, attributeFilter: ['class'] });
    let lastHost = null;
    Meet.on('people', () => {
        const host = Meet.isHost();
        if (host !== lastHost) {
            lastHost = host;
            if (!host) ST.editing = false;
            render();
        }
    });
    Meet.on('scene-applied', () => {
        if (!inRoom) return;
        renderSoon();
    });
    let wasPhone = phone();
    window.addEventListener('resize', () => {
        if (phone() !== wasPhone) {
            wasPhone = phone();
            if (wasPhone) ST.editing = false;
            render();
        }
    });
    roomCheck();
    // the mic button changes the mixer's mic mute
    document.addEventListener('click', (e) => {
        if (e.target.closest && e.target.closest('#mtMic')) setTimeout(renderMixer, 400);
    });
})();
