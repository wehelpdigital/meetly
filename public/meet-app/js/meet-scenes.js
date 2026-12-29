/*
 * Meetly meeting room: the Studio's scenes (window.Meet.scenes). A host builds
 * named scenes out of sources placed freely on the 16:9 stage, and switches
 * between them with a Cut, a Fade or a bumper video (meet-bumpers.js). Every browser draws the live scene from
 * the same scene JSON and the room's stage clock, so a switch happens at the
 * same moment for everyone and the host's recording shows exactly that.
 *
 * The room's stage JSON (meet-stage.js) gains these keys; everything it had
 * before keeps its meaning (layout, spotlight, banner, timer, card, music, ...):
 *
 *   scenes: [{id, n: name, items: [item, ...], st?: its own look while it is not live (SC.OWN),
 *             tin?: how it always comes in: cut | fade | a bumper's id (else the Studio's choice),
 *             af?: auto focus {on?: 1, area?: 1 (the cameras' boxes, else the whole stage), name?: 0 (no name),
 *                  anim?: how the name comes and goes (SC.AF_ANIMS, else wipe), secs?: how long it stays (else 4)}}]
 *           at most 24 scenes, 40 items each
 *   live:   id of the scene on air
 *   tr:     the last switch {f: from scene id, k: fade|cut|bump, at: stage seconds, d: fade seconds (a bumper's length),
 *           fa: when "from" went live, c?: (bump) seconds into the bumper when the scene changes, b?: (bump) the bumper's id}
 *   bumpers: [{id, n, src, mid?, d: seconds, c: when the scene changes, snd?: 0 (no sound), vol?, sm?: 0 (no fade in
 *            and out), fit?: contain}]  short videos played over the stage between scenes (meet-bumpers.js), at most 8
 *   bump:   id of the bumper the Studio's "Bumper" transition plays
 *   slots:  {peerId: N} who sits in seat N ("Person N"): people take the lowest free seat as they join,
 *           so a scene can be laid out before they arrive (a host can move them; a seat frees 20 s after its person left)
 *
 *   item:   {id, t: type, x, y, w, h (fractions of the stage, from the top left),
 *            n?: label, hide?: 1, lock?: 1, op?: opacity 0..1, fit?: cover|contain,
 *            crop?: [left, top, right, bottom] fractions, rad?: corner radius (share of the short side), ...}
 *     people  the auto layouts in a box: lay?: a layout key (else the room's), ex?: 0 (also show people who have their own camera box);
 *             a device (a phone's screen, an extra camera) floats over its layout, where the host drags it on the stage
 *             (scene.free, fractions of the box), unless the scene has its own box for it
 *     cam     one person: who: peerId | "speaker" (whoever talks) | "slot:N" (whoever sits in seat N: see slots),
 *             nm?: their name (for the editor), nt?: 0 (no name tag)
 *     screen  a shared screen, cam2 an extra camera: who?: peerId, i?: which one (0 = first)
 *     img     a picture: src, mid?: library id (the owner's browser renews its 12-hour link)
 *     video   a clip: src, mid?, loop?: 0, snd?: 1 (sound on, through the mixer's "Video clips" into the recording), vol?: 0..1,
 *             st?: stage seconds it (re)started (it plays from when its scene went live, or from st if later)
 *     text    tx, f?: font, s?: size (share of the stage height), c?: colour, bg?: box colour, sh?: 1 shadow,
 *             al?: l|c|r, wt?: weight
 *     color   a colour block: c, c2?: second colour (a gradient), ang?: degrees
 *     lower   a lower third in the brand's look: ti: name line, sub?: second line, st?: like a clip's
 *     timer, banner, card: where the room's hot-seat timer, banner and full-screen card show
 *
 * A room whose JSON has no scenes draws the classic stage (S.drawScene says
 * false), which is the same as one scene holding one People box over the
 * whole stage: the Studio shows it that way and stores it on the first edit.
 *
 * Sending: an edit goes to the others as a patch ({t: 'scenep', v, b: base
 * version, o: changed keys, d: removed keys, s: changed scenes, so: order}),
 * small enough for a large room's 15 KB data messages; whoever is not on the
 * base version ignores it and the poll brings the whole stage.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const A = Meet.audio;
    const R = window.Studio && Studio.R;
    const clamp = Meet.clamp;

    const SC = Meet.scenes = {};
    SC.MAX_SCENES = 24;
    SC.MAX_ITEMS = 40;
    SC.TYPES = {
        people: { label: 'People', icon: 'bx-grid-alt' },
        cam: { label: 'Camera', icon: 'bx-user' },
        screen: { label: 'Screen share', icon: 'bx-desktop' },
        cam2: { label: 'Extra camera', icon: 'bx-camera' },
        img: { label: 'Image', icon: 'bx-image' },
        video: { label: 'Video clip', icon: 'bx-movie-play' },
        text: { label: 'Text', icon: 'bx-text' },
        color: { label: 'Colour block', icon: 'bx-palette' },
        lower: { label: 'Lower third', icon: 'bx-id-card' },
        timer: { label: 'Timer', icon: 'bx-timer' },
        banner: { label: 'Banner', icon: 'bx-news' },
        card: { label: 'Card', icon: 'bx-slideshow' },
    };
    const round = (v, n) => Math.round(v * (n || 10000)) / (n || 10000);
    SC.round = round;
    /**
     * Another part of the page adds a source type (meet-slides.js: presentations):
     * def = {label, icon, defaults() → {x, y, w, h, ...}, draw(g, it, box, ctx),
     * waiting?: what the editor says while it has nothing to show,
     * add?: true (a button under "Add a source"), onAdd?(ST) (instead of adding a plain one),
     * props?(it, H) → HTML for its settings (H: the panel's field helpers),
     * setField?(it, key, raw, checked), action?(name, it, button, ST)}.
     * ctx (draw): {f, scene, base, now, t, P, prefix, outgoing}; ctx.f.missing.add(it.id)
     * when there is nothing to show; SC.noteDrawn(ctx.f, src, rect) makes it clickable.
     */
    SC.register = function (t, def) {
        SC.TYPES[t] = Object.assign({ label: t, icon: 'bx-square' }, def || {});
        if (def && typeof def.draw === 'function') DRAW[t] = def.draw;
    };

    // ------------------------------------------------------------------
    // The model
    // ------------------------------------------------------------------

    SC.has = (sc) => !!(sc && Array.isArray(sc.scenes) && sc.scenes.length);
    /** The scene a room without scenes shows: one People box over the whole stage. */
    SC.mainScene = () => ({ id: 'main', n: 'Main', items: [{ id: 'people', t: 'people', x: 0, y: 0, w: 1, h: 1 }] });
    /** The scenes to show in the Studio (a room without scenes: the main one, not stored yet). */
    SC.list = (sc) => (SC.has(sc || S.scene) ? (sc || S.scene).scenes : [SC.mainScene()]);
    SC.byId = (sc, id) => SC.list(sc).find((x) => x.id === id) || null;
    SC.live = function (sc) {
        sc = sc || S.scene;
        const list = SC.list(sc);
        return list.find((x) => x.id === sc.live) || list[0] || null;
    };
    /** Inside an edit: makes sure the stage stores its scenes (the main one on the first edit). */
    SC.ensure = function (sc) {
        if (!SC.has(sc)) {
            sc.scenes = [SC.mainScene()];
            sc.live = 'main';
        }
        if (!sc.scenes.some((x) => x.id === sc.live)) sc.live = sc.scenes[0].id;
        return sc.scenes;
    };
    /** A fresh id, unique among the stage's scenes and items. */
    SC.uid = function (prefix, sc) {
        const used = new Set();
        for (const s of SC.list(sc || S.scene)) {
            used.add(s.id);
            for (const it of s.items || []) used.add(it.id);
        }
        let id;
        do {
            id = (prefix || '') + Meet.uid('').slice(0, 6);
        } while (used.has(id));
        return id;
    };
    /**
     * A new stage shape (16:9 → 9:16 and so on): every source keeps its own shape in pixels and its place
     * (near the left edge stays near the left edge, centred stays centred), all scaled by one factor so the
     * old picture fits the new stage; a source that filled the stage (or its width or height) still does.
     * Text keeps its size against the rest. The free layout's pictures move the same way. Inside an edit.
     */
    SC.reflow = function (sc, fromKey, toKey) {
        const a = S.stageSize(1080, fromKey), b = S.stageSize(1080, toKey);
        if (a.w === b.w && a.h === b.h) return;
        const k = Math.min(b.w / a.w, b.h / a.h);
        const along = (pos, size, oldLen, newLen, full) => {
            if (full) return [pos, size];
            let px = size * oldLen * k;
            if (px > newLen) px = newLen;
            const before = Math.max(0, pos), after = Math.max(0, 1 - pos - size);
            const share = before + after > 1e-6 ? before / (before + after) : 0.5;
            return [((newLen - px) * share) / newLen, px / newLen];
        };
        const fix = (r) => {
            const fullW = r[2] >= 0.97, fullH = r[3] >= 0.97;
            const [x, w] = along(r[0], r[2], a.w, b.w, fullW);
            const [y, h] = along(r[1], r[3], a.h, b.h, fullH);
            // a box that filled one way but not the other keeps its shape when it can
            return [round(x), round(y), round(w), round(h)];
        };
        // each source remembers where it was in every shape it has been in: going back puts it back exactly
        const from = fromKey || '16:9', to = toKey || '16:9';
        for (const scene of SC.list(sc)) {
            for (const it of scene.items || []) {
                const now = [Number(it.x) || 0, Number(it.y) || 0, Number(it.w) || 0.1, Number(it.h) || 0.1];
                const at = it.at && typeof it.at === 'object' ? it.at : {};
                at[from] = it.t === 'text' && Number(it.s) ? now.concat(Number(it.s)) : now;
                const back = Array.isArray(at[to]) && at[to].length >= 4 ? at[to] : null;
                [it.x, it.y, it.w, it.h] = back ? back.slice(0, 4).map((v) => round(clamp(Number(v) || 0, -0.5, 1.5))) : fix(now);
                if (it.t === 'text' && Number(it.s)) it.s = back && back[4] ? back[4] : round(clamp(Number(it.s) * (a.h * k) / b.h, 0.01, 0.6), 1000);
                delete at[to];
                it.at = at;
            }
            const st = scene.st;
            if (st && st.free) st.free = shapeFree(st, from, to, fix);
        }
        if (sc.free) sc.free = shapeFree(sc, from, to, fix);
    };
    /** The free layout's boxes in the new shape: the ones it had there before, or moved to fit. */
    function shapeFree(owner, from, to, fix) {
        const at = owner.freeAt && typeof owner.freeAt === 'object' ? owner.freeAt : {};
        at[from] = owner.free;
        const back = at[to];
        delete at[to];
        owner.freeAt = at;
        return back && typeof back === 'object' ? back : fixFree(owner.free, fix);
    }
    function fixFree(free, fix) {
        const out = {};
        for (const key of Object.keys(free || {})) {
            const f = free[key];
            if (!Array.isArray(f) || f.length < 4) continue;
            out[key] = fix(f.slice(0, 4)).concat(f.slice(4));
        }
        return out;
    }

    /** A copy of a scene (or a template) with new ids for it and its items. */
    SC.copyScene = function (src, sc, name) {
        const copy = JSON.parse(JSON.stringify(src));
        copy.id = SC.uid('s', sc);
        copy.n = String(name || copy.n || 'Scene').slice(0, 60);
        const taken = new Set();
        copy.items = (copy.items || []).filter((it) => it && SC.TYPES[it.t]).slice(0, SC.MAX_ITEMS).map((it) => {
            let id;
            do {
                id = SC.uid('i', sc);
            } while (taken.has(id));
            taken.add(id);
            return Object.assign(it, { id });
        });
        return copy;
    };
    /**
     * Puts a scene on air: everyone switches at the same stage moment (a
     * fraction of a second ahead, so the message arrives first).
     * kind: fade | cut | bump; dur: fade seconds; bump: the bumper ({id, d, c}) a
     * bump plays over the stage (the scene changes c seconds into it).
     */
    SC.goLive = function (sc, id, kind, dur, bump) {
        SC.ensure(sc);
        if (!sc.scenes.some((x) => x.id === id) || sc.live === id) return false;
        const t = Meet.stageT();
        const k = kind === 'cut' ? 'cut' : kind === 'bump' && bump && Number(bump.d) > 0 ? 'bump' : 'fade';
        const fa = SC.liveBase(sc);
        let tr;
        if (k === 'bump') {
            // a little further ahead: everyone's player has a moment to start
            const d = round(clamp(Number(bump.d), 0.2, SC.BUMP_MAX), 100);
            tr = { f: sc.live, k, at: round(t + 0.4, 1000), d, c: round(clamp(Number(bump.c) || 0, 0, d), 100), b: String(bump.id), fa };
        } else {
            tr = { f: sc.live, k, at: round(t + 0.25, 1000), d: k === 'cut' ? 0 : round(clamp(Number(dur) || 0.6, 0.1, 3), 100), fa };
        }
        // the moment the scene appears: its music that starts over each time (music.fs) starts there
        swapLook(sc, sc.scenes.find((x) => x.id === sc.live), sc.scenes.find((x) => x.id === id), t, tr.at + (k === 'bump' ? tr.c : 0));
        sc.tr = tr;
        sc.live = id;
        return true;
    };
    /** The longest bumper, in seconds. */
    SC.BUMP_MAX = 30;
    /** When the live scene appeared (its clips and lower thirds start there): a bumper changes the scene partway through. */
    /**
     * The last switch, unless it belongs to an earlier run of the room: when
     * everyone left and came back the stage clock started again from 0, so a
     * switch stored then looks like one far ahead (a real one is at most
     * 0.4 s ahead). That one is over.
     */
    SC.lastSwitch = function (sc, t) {
        const tr = (sc || S.scene).tr;
        if (!tr) return null;
        return (Number(tr.at) || 0) > (t === undefined ? Meet.stageT() : t) + 2 ? null : tr;
    };
    SC.liveBase = function (sc) {
        const tr = SC.lastSwitch(sc);
        if (!tr) return 0;
        return (Number(tr.at) || 0) + (tr.k === 'bump' ? Number(tr.c) || 0 : 0);
    };
    /** Seconds left of a bumper playing now (0: none). */
    SC.bumping = function (sc, t) {
        if (t === undefined) t = Meet.stageT();
        const tr = SC.lastSwitch(sc, t);
        if (!tr || tr.k !== 'bump') return 0;
        const left = (Number(tr.at) || 0) + (Number(tr.d) || 0) - t;
        return left > 0 ? left : 0;
    };
    /**
     * A host's browser takes away a switch left from an earlier run of the
     * room once it knows the room's clock, so it never plays again when the
     * new clock reaches its time.
     */
    function dropOldSwitch() {
        if (!Meet.epochMs || !Meet.isHost() || !Meet.editScene || !S.scene.tr || SC.lastSwitch(S.scene)) return;
        Meet.editScene((sc) => {
            if (sc.tr && !SC.lastSwitch(sc)) delete sc.tr;
        });
    }
    Meet.on('epoch', () => setTimeout(dropOldSwitch, 500));
    Meet.on('scene-applied', () => setTimeout(dropOldSwitch, 500));

    // ------------------------------------------------------------------
    // Each scene's own look, effects, music and media
    // ------------------------------------------------------------------

    /**
     * What every scene keeps for itself. The live scene's are the stage's own
     * keys (everything that draws the stage reads them there); every other
     * scene keeps its own in scene.st, and going live swaps them: the scene
     * leaving takes the stage's (its music and clips pause where they are),
     * the scene arriving brings its own (they carry on from there). A scene
     * with no st (made before scenes had their own look) keeps what the stage has.
     *
     *   st.music.all: 1   that music keeps playing in scenes without music of their own
     *   st.music.fs: 1    that music starts over (from st.music.s0 seconds) each time its scene comes on
     *   ap: 1             (on music and clips) paused by a scene switch: plays again when its scene is back
     */
    SC.OWN = ['layout', 'free', 'backdrop', 'bgImg', 'themeId', 'names', 'logo', 'shadow', 'overlays', 'music', 'media', 'banner', 'freeAt'];
    /** What a new scene starts with: the look of the scene it was made from (not its effects, music or media). */
    SC.LOOK = ['layout', 'free', 'backdrop', 'bgImg', 'themeId', 'names', 'logo', 'shadow'];
    const copyOf = (v) => (v === undefined ? undefined : JSON.parse(JSON.stringify(v, (k, x) => (k.charAt(0) === '_' ? undefined : x))));
    const isPaused = (m) => m.pausedAt !== undefined && m.pausedAt !== null;
    function pauseAll(st, t) {
        const pause = (m) => {
            if (m && !isPaused(m)) {
                m.pausedAt = round(t, 100);
                m.ap = 1;
            }
        };
        pause(st.music);
        for (const m of st.media || []) if (m.kind === 'video') pause(m);
    }
    function resumeAll(sc, t, at) {
        const resume = (m) => {
            if (m && m.ap && isPaused(m)) {
                m.startedAt = m.fs ? round((at || t) - (Number(m.s0) || 0), 100) : round(t - (m.pausedAt - (Number(m.startedAt) || 0)), 100);
                m.pausedAt = null;
            }
            if (m) delete m.ap;
        };
        resume(sc.music);
        for (const m of sc.media || []) resume(m);
    }
    function swapLook(sc, out, inc, t, at) {
        if (!inc) return;
        const keepMusic = !!(sc.music && sc.music.all) && !(inc.st && inc.st.music);
        if (out) {
            const st = {};
            for (const k of SC.OWN) if (sc[k] !== undefined && !(k === 'music' && keepMusic)) st[k] = copyOf(sc[k]);
            pauseAll(st, t);
            out.st = st;
        }
        if (!inc.st) return; // an older scene: it keeps the stage's look
        for (const k of SC.OWN) {
            if (k === 'music' && keepMusic) continue;
            if (inc.st[k] !== undefined) sc[k] = inc.st[k];
            else delete sc[k]; // the stage's default
        }
        delete inc.st;
        resumeAll(sc, t, at);
    }
    /** Inside an edit: the scene going out takes the stage's own settings, the one coming in brings its own (out may be null; at: when it appears). */
    SC.swapLook = swapLook;
    SC.isLive = (sc, id) => !SC.has(sc) || (SC.live(sc) || {}).id === id;
    /** The defaults of the keys a scene keeps for itself. */
    function ownDefaults() {
        const d = S.defaultScene(), out = {};
        for (const k of SC.OWN) out[k] = d[k] === undefined ? undefined : copyOf(d[k]);
        return out;
    }
    /**
     * Inside an edit: where a scene's own settings are written. The live
     * scene's are the stage's keys (sc); another scene's are its st, made
     * on first use from the stage's look.
     */
    SC.lookOf = function (sc, id) {
        if (SC.isLive(sc, id)) return sc;
        const s = (sc.scenes || []).find((x) => x.id === id);
        if (!s) return null;
        if (!s.st) {
            s.st = {};
            for (const k of SC.LOOK) if (sc[k] !== undefined) s.st[k] = copyOf(sc[k]);
        }
        const d = ownDefaults();
        for (const k of SC.OWN) if (s.st[k] === undefined && d[k] !== undefined) s.st[k] = d[k];
        return s.st;
    };
    /** After an edit of a scene that is not live: music and clips added to it wait for it to go live. */
    SC.settleLook = function (st) {
        if (st && st.music && !isPaused(st.music)) {
            st.music.pausedAt = st.music.startedAt = round(Meet.stageT(), 100);
            st.music.ap = 1;
        }
        for (const m of (st && st.media) || []) {
            if (m.kind === 'video' && !isPaused(m)) {
                m.pausedAt = m.startedAt = round(Meet.stageT(), 100);
                m.ap = 1;
            }
        }
    };
    /** How a scene looks (read only): the stage's keys with that scene's own in place of the live one's. */
    SC.viewOf = function (id) {
        const s = SC.byId(S.scene, id);
        if (!s || !s.st || SC.isLive(S.scene, id)) return S.scene;
        return Object.assign({}, S.scene, ownDefaults(), s.st);
    };
    /** A copy of a scene's own settings (the live one's from the stage, its music and clips as paused there), for a duplicate. */
    SC.ownCopy = function (sc, id, opts) {
        opts = opts || {};
        const s = (sc.scenes || []).find((x) => x.id === id);
        let st = null;
        if (SC.isLive(sc, id)) {
            st = {};
            for (const k of SC.OWN) if (sc[k] !== undefined) st[k] = copyOf(sc[k]);
            pauseAll(st, Meet.stageT());
        } else if (s && s.st) {
            st = copyOf(s.st);
        }
        if (st && opts.lookOnly) for (const k of Object.keys(st)) if (SC.LOOK.indexOf(k) < 0) delete st[k];
        if (st && st.media) st.media = st.media.map((m) => Object.assign(m, { id: Meet.uid('m') }));
        return st;
    };
    // ------------------------------------------------------------------
    // Seats: "Person 1", "Person 2", ... in the order people join
    // ------------------------------------------------------------------

    SC.MAX_SLOTS = 12;
    const SLOT = /^slot:(\d{1,2})$/;
    /** The seat number a camera box stands for ("slot:N"), or 0. */
    SC.slotOf = function (who) {
        const m = SLOT.exec(String(who || ''));
        return m ? Number(m[1]) : 0;
    };
    /** Who sits in seat n (a peerId), or null. */
    SC.seated = function (n, sc) {
        const slots = (sc || S.scene).slots || {};
        for (const k of Object.keys(slots)) if (Number(slots[k]) === n) return k;
        return null;
    };
    SC.usesSlots = (sc) => SC.list(sc).some((s) => (s.items || []).some((it) => it.t === 'cam' && SC.slotOf(it.who)));
    /** Inside an edit: puts a person in seat n; whoever sat there takes their old seat. */
    SC.seat = function (sc, peerId, n) {
        const slots = Object.assign({}, sc.slots || {});
        const before = slots[peerId];
        for (const k of Object.keys(slots)) {
            if (Number(slots[k]) === n && k !== peerId) {
                if (before) slots[k] = before;
                else delete slots[k];
            }
        }
        slots[peerId] = n;
        sc.slots = slots;
    };
    /**
     * The host's browser seats people: newcomers take the lowest free seat,
     * a seat frees 20 s after its person left (a reload keeps it). Only the
     * host who joined first does it, so two hosts never seat at once.
     */
    const gone = new Map(); // peerId -> when this browser saw them gone
    function seatPeople() {
        const sc = S.scene;
        if (!Meet.isHost() || !Meet.editScene || !SC.usesSlots(sc)) return;
        const people = Array.from(Meet.people.values());
        const hosts = people.filter((p) => p.role === 'host' || p.role === 'cohost').sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
        if (hosts.length && hosts[0].peerId !== Meet.me.peerId && Meet.people.has(Meet.me.peerId)) return;
        if (Meet.me.peerId && !Meet.people.has(Meet.me.peerId) && Meet.me.status === 'in') people.push({ peerId: Meet.me.peerId, joinedAt: 0 });
        const here = people.filter((p) => !(Meet.isOffStage && Meet.isOffStage(p))).sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
        const present = new Set(here.map((p) => p.peerId));
        const slots = Object.assign({}, sc.slots || {});
        const now = Date.now();
        let changed = false;
        for (const k of Object.keys(slots)) {
            if (present.has(k)) {
                gone.delete(k);
                continue;
            }
            if (!gone.has(k)) gone.set(k, now);
            if (now - gone.get(k) > 20000) {
                delete slots[k];
                gone.delete(k);
                changed = true;
            }
        }
        const taken = new Set(Object.values(slots).map(Number));
        for (const p of here) {
            if (slots[p.peerId]) continue;
            let n = 1;
            while (taken.has(n)) n++;
            if (n > SC.MAX_SLOTS) break;
            slots[p.peerId] = n;
            taken.add(n);
            changed = true;
        }
        if (changed) Meet.editScene((s2) => (s2.slots = slots));
    }
    SC.seatPeople = seatPeople;
    Meet.on('people', () => setTimeout(seatPeople, 400));
    setInterval(seatPeople, 5000);

    /** Draws fn's frame with a scene's own look in place of the stage's (no music or media change: drawing only). */
    SC.withLook = function (st, fn) {
        if (!st) return fn();
        const saved = S.scene;
        S.scene = Object.assign({}, saved, ownDefaults(), st);
        try {
            return fn();
        } finally {
            S.scene = saved;
        }
    };
    /** The sources (of the live scene) that put the banner, timer, card, poll, question or comment somewhere: they then skip their usual spot. */
    S.placed = function () {
        if (!SC.has(S.scene)) return null;
        const live = SC.live();
        const out = { banner: false, timer: false, card: false, poll: false, qa: false, comment: false };
        for (const it of (live && live.items) || []) if (!it.hide && out[it.t] === false) out[it.t] = true;
        return out;
    };

    /** A new source with sensible defaults (meet-studio.js adds it to a scene). */
    SC.newItem = function (t, opts, sc) {
        const it = Object.assign({ id: SC.uid('i', sc), t }, defaults(t), opts || {});
        for (const k of ['x', 'y', 'w', 'h']) it[k] = round(it[k]);
        // a clip or a lower third added to the live scene starts now (else: when its scene goes live)
        if (t === 'video' || t === 'lower') it.st = round(Meet.stageT(), 100);
        return it;
    };
    function defaults(t) {
        if (SC.TYPES[t] && typeof SC.TYPES[t].defaults === 'function') return SC.TYPES[t].defaults();
        const brand = Meet.brandColors();
        switch (t) {
            case 'people': return { x: 0, y: 0, w: 1, h: 1 };
            case 'cam': return { x: 0.66, y: 0.62, w: 0.3, h: 0.3, who: 'speaker' };
            case 'cam2': return { x: 0.04, y: 0.62, w: 0.3, h: 0.3 };
            case 'screen': return { x: 0.03, y: 0.05, w: 0.7, h: 0.7 };
            case 'img': return { x: 0.35, y: 0.3, w: 0.3, h: 0.3, fit: 'contain' };
            case 'video': return { x: 0.25, y: 0.2, w: 0.5, h: 0.5, snd: 1 };
            case 'text': return { x: 0.1, y: 0.42, w: 0.8, h: 0.16, tx: 'Your text here', s: 0.08, c: '#ffffff', al: 'c', wt: 800, sh: 1 };
            case 'color': return { x: 0, y: 0.8, w: 1, h: 0.2, c: brand.primary, c2: brand.accent, ang: 0 };
            case 'lower': return { x: 0.04, y: 0.72, w: 0.4, h: 0.16, ti: (Meet.me && Meet.me.name) || 'Your name', sub: (Meet.me && Meet.me.headline) || '' };
            case 'timer': return { x: 0.78, y: 0.05, w: 0.18, h: 0.07 };
            case 'banner': return { x: 0, y: 0.925, w: 1, h: 0.075 };
            case 'card': return { x: 0, y: 0, w: 1, h: 1 };
        }
        return { x: 0.3, y: 0.3, w: 0.4, h: 0.4 };
    }
    /** A short label for a source in the layers list. */
    SC.label = function (it) {
        if (it.n) return it.n;
        const T = SC.TYPES[it.t] || { label: it.t };
        if (it.t === 'cam' && SC.slotOf(it.who)) {
            const who = personName(SC.seated(SC.slotOf(it.who)));
            return 'Person ' + SC.slotOf(it.who) + (who ? ' · ' + who : '');
        }
        if (it.t === 'cam') return it.who === 'speaker' ? 'Active speaker' : (personName(it.who) || it.nm || 'Camera');
        if (it.t === 'text') return String(it.tx || 'Text').split('\n')[0].slice(0, 28) || 'Text';
        if (it.t === 'lower') return 'Lower third: ' + String(it.ti || '').slice(0, 20);
        if ((it.t === 'screen' || it.t === 'cam2' || it.t === 'phone') && it.who) return T.label + ' of ' + (personName(it.who) || it.nm || 'someone');
        return T.label;
    };
    function personName(id) {
        if (!id) return '';
        if (id === Meet.me.peerId) return Meet.me.name + ' (you)';
        const p = Meet.people.get(id);
        return p ? p.name : '';
    }

    // ------------------------------------------------------------------
    // Caches: pictures, video players, text
    // ------------------------------------------------------------------

    const images = new Map();   // url -> Image
    const lastGood = new Map(); // item id -> the last image that loaded (a renewed link swaps in once loaded)
    function imageFor(it) {
        if (!it.src) return null;
        let img = images.get(it.src);
        if (!img) {
            img = new Image();
            img.crossOrigin = 'anonymous'; // a picture without CORS stays out instead of breaking the recording
            img.decoding = 'async';
            img.src = it.src;
            images.set(it.src, img);
            if (images.size > 80) images.delete(images.keys().next().value);
        }
        if (img.complete && img.naturalWidth) {
            lastGood.set(it.id, img);
            return img;
        }
        return lastGood.get(it.id) || null;
    }
    SC.imageFor = imageFor;

    /**
     * Video clips: one player per item, on the stage clock from when its
     * scene went live (so everyone sees the same frame), sound through
     * Meet.audio.clips (the mixer's "Video clips": heard and recorded).
     */
    const players = new Map(); // item id -> {el, src, node, gain, seen, base, live}
    function playerFor(it) {
        let p = players.get(it.id);
        if (p && p.src !== it.src) {
            dropPlayer(it.id);
            p = null;
        }
        if (!p) {
            A.init();
            const v = document.createElement('video');
            v.crossOrigin = 'anonymous';
            Meet.pool(v, true); // in the page (iPhone), its sound kept: it plays through the mixer
            v.preload = 'auto';
            v.src = it.src;
            const gain = A.ctx.createGain();
            gain.gain.value = 0;
            let node = null;
            try {
                node = A.ctx.createMediaElementSource(v);
                node.connect(gain);
                gain.connect(A.clips);
            } catch (e) {
                v.muted = true;
            }
            p = { el: v, src: it.src, node, gain, seen: 0, base: 0, mainSeen: 0, loop: true, want: 0 };
            players.set(it.id, p);
        }
        return p;
    }
    function dropPlayer(id) {
        const p = players.get(id);
        if (!p) return;
        try {
            p.el.pause();
            if (p.node) p.node.disconnect();
            p.gain.disconnect();
        } catch (e) { /* gone */ }
        p.el.removeAttribute('src');
        Meet.unpool(p.el);
        players.delete(id);
    }
    function clipTime(p) {
        let t = Meet.stageT() - p.base;
        const d = isFinite(p.el.duration) ? p.el.duration : 0;
        if (d > 0) t = p.loop ? ((t % d) + d) % d : Math.min(t, Math.max(0, d - 0.05));
        return Math.max(0, t);
    }
    function syncPlayer(p) {
        const v = p.el;
        const t = clipTime(p);
        const d = isFinite(v.duration) ? v.duration : 0;
        // in step with the stage clock (a clip whose length the browser doesn't know yet just plays and loops)
        if (v.readyState >= 1 && d > 0 && Math.abs(v.currentTime - t) > 0.4) {
            try {
                v.currentTime = t;
            } catch (e) { /* later */ }
        }
        const over = !p.loop && d > 0 && Meet.stageT() - p.base >= d - 0.05;
        if (over && !v.paused) v.pause();
        if (!over && v.paused) v.play().catch(() => null);
    }
    setInterval(() => {
        const now = performance.now();
        for (const [id, p] of players) {
            if (now - p.seen > 4000) dropPlayer(id);
            else syncPlayer(p);
        }
        for (const [id, c] of texts) if (now - c.seen > 20000) texts.delete(id);
    }, 1000);

    /** Text: drawn once into its own canvas, again only when it (or its box) changes. */
    const texts = new Map(); // item id -> {sig, cv, seen}
    const fontsAsked = new Set();
    let fontEpoch = 0;
    function wantFont(f) {
        if (!document.fonts || fontsAsked.has(f)) return;
        fontsAsked.add(f);
        if (!document.fonts.check(f)) document.fonts.load(f).then(() => fontEpoch++).catch(() => null);
    }
    function wrap(g, text, maxW) {
        const out = [];
        for (const para of String(text || '').split('\n')) {
            const words = para.split(/\s+/).filter((w) => w !== '');
            if (!words.length) {
                out.push('');
                continue;
            }
            let line = words[0];
            for (let i = 1; i < words.length; i++) {
                const test = line + ' ' + words[i];
                if (g.measureText(test).width > maxW) {
                    out.push(line);
                    line = words[i];
                } else {
                    line = test;
                }
            }
            out.push(line);
        }
        return out.slice(0, 40);
    }
    function textCanvas(it, bw, bh, now) {
        const w = Math.max(2, Math.ceil(bw)), h = Math.max(2, Math.ceil(bh));
        const sig = [it.tx, it.f, it.s, it.c, it.bg, it.sh, it.al, it.wt, it.rad, w, h, S.H, fontEpoch].join('|');
        let c = texts.get(it.id);
        if (c && c.sig === sig) {
            c.seen = now;
            return c.cv;
        }
        const cv = c ? c.cv : document.createElement('canvas');
        cv.width = w;
        cv.height = h;
        const x = cv.getContext('2d');
        x.clearRect(0, 0, w, h);
        const px = clamp(Number(it.s) || 0.08, 0.01, 0.6) * S.H;
        const fam = it.f || S.theme().headingFont || 'Plus Jakarta Sans';
        const font = S.font(clamp(Number(it.wt) || 700, 300, 900), px, fam);
        wantFont(font);
        if (it.bg) {
            x.fillStyle = it.bg;
            S.rr(x, 0, 0, w, h, Math.min(w, h) * (it.rad !== undefined ? it.rad : 0.12));
            x.fill();
        }
        x.font = font;
        x.textBaseline = 'middle';
        const al = it.al === 'l' ? 'left' : it.al === 'r' ? 'right' : 'center';
        x.textAlign = al;
        const pad = it.bg ? px * 0.5 : px * 0.08;
        const lines = wrap(x, it.tx, w - pad * 2);
        const lh = px * 1.18;
        let y = h / 2 - (lines.length * lh) / 2 + lh / 2;
        const ax = al === 'left' ? pad : al === 'right' ? w - pad : w / 2;
        if (it.sh) {
            x.shadowColor = 'rgba(0,0,0,.55)';
            x.shadowBlur = px * 0.18;
            x.shadowOffsetY = px * 0.06;
        }
        x.fillStyle = it.c || '#ffffff';
        for (const line of lines) {
            x.fillText(line, ax, y);
            y += lh;
        }
        texts.set(it.id, { sig, cv, seen: now });
        return cv;
    }

    // ------------------------------------------------------------------
    // Drawing a scene
    // ------------------------------------------------------------------

    const itemState = new Map(); // item id -> {who (speaker), box (last box, so tiles follow a moved box)}
    function stateOf(id) {
        let s = itemState.get(id);
        if (!s) itemState.set(id, (s = {}));
        return s;
    }
    /** What one frame drew: for the lower thirds, the recording's layout log and clicks on pictures. */
    function newFrame(list, preview) {
        return { list, all: null, hits: [], drawn: new Map(), seen: new Set(), mode: null, preview: !!preview, missing: new Set() };
    }
    let frame = newFrame([]);
    function allSources(f) {
        if (!f.all) {
            f.all = S.sources({ all: true });
            f.byKey = new Map(f.all.map((s) => [s.key, s]));
        }
        return f.all;
    }
    /** extra: {box, free} for a People box's pictures (the free layout's dragging: meet-arrange.js). */
    function noteDrawn(f, src, rect, extra) {
        if (f.preview) return;
        const d = f.drawn.get(src.key);
        if (!d || rect[2] * rect[3] > d.rect[2] * d.rect[3]) f.drawn.set(src.key, { src, rect });
        f.hits.push(Object.assign({ key: src.key, kind: src.kind, name: src.name, rect }, extra || {}));
    }
    SC.noteDrawn = noteDrawn;
    /** Where a person (or screen) is on the stage now: their biggest picture. */
    S.rectOf = function (key) {
        const d = frame.drawn.get(key);
        return d ? d.rect : null;
    };
    /** The ids of this frame's sources that had nothing to show (a camera of someone not here, a timer not running): the editor marks them. */
    SC.missing = () => frame.missing;

    /** A picture that glides to its place, like the classic stage's tiles (snap: one being dragged follows the pointer). */
    function glide(key, r, now, f, snap) {
        f.seen.add(key);
        let tile = S.tiles.get(key);
        if (!tile) {
            tile = { cur: r.slice(), from: r.slice(), target: r.slice(), t0: now, born: now };
            S.tiles.set(key, tile);
        } else if (tile.hidden || tile.target.some((v, i) => Math.abs(v - r[i]) > 0.5)) {
            tile.from = tile.hidden ? r.slice() : tile.cur.slice();
            tile.target = r.slice();
            tile.t0 = now;
            if (tile.hidden) tile.born = now;
            tile.hidden = false;
        }
        const p = S.ease(clamp((now - tile.t0) / 450, 0, 1));
        tile.cur = tile.from.map((v, i) => v + (tile.target[i] - v) * p);
        if (snap) tile.cur = tile.from = tile.target = r.slice();
        return { rect: tile.cur, alpha: clamp((now - tile.born) / 350, 0, 1) };
    }
    /** A box that moved (dragged, typed in): its tiles move with it at once instead of gliding behind. */
    function followBox(it, box, prefix) {
        const st = stateOf(prefix + it.id);
        const lb = st.box;
        st.box = box.slice();
        if (!lb || (lb[0] === box[0] && lb[1] === box[1] && lb[2] === box[2] && lb[3] === box[3]) || !lb[2] || !lb[3]) return;
        const sx = box[2] / lb[2], sy = box[3] / lb[3];
        const map = (r) => [box[0] + (r[0] - lb[0]) * sx, box[1] + (r[1] - lb[1]) * sy, r[2] * sx, r[3] * sy];
        const start = prefix + it.id + '|';
        for (const [key, tile] of S.tiles) {
            if (key.indexOf(start) !== 0) continue;
            tile.cur = map(tile.cur);
            tile.from = map(tile.from);
            tile.target = map(tile.target);
        }
    }

    function withShape(g, box, it, fn) {
        if (it.cir) {
            // a masked circle (an ellipse when the box is not square)
            g.save();
            g.beginPath();
            g.ellipse(box[0] + box[2] / 2, box[1] + box[3] / 2, box[2] / 2, box[3] / 2, 0, 0, Math.PI * 2);
            g.clip();
            fn();
            g.restore();
        } else if (it.rad) {
            g.save();
            S.rr(g, box[0], box[1], box[2], box[3], Math.min(box[2], box[3]) * clamp(Number(it.rad), 0, 0.5));
            g.clip();
            fn();
            g.restore();
        } else {
            fn();
        }
    }
    const tileOpts = (it, defFit) => ({ fit: it.fit || defFit, crop: it.crop, rad: it.rad !== undefined ? clamp(Number(it.rad), 0, 0.5) : undefined, names: it.nt === 0 ? false : undefined, circle: it.cir ? true : undefined, shadow: it.shd || undefined });

    /**
     * Who and what has its own box in this scene (a People box leaves them
     * out): people with a camera box, and the screen, extra camera or phone
     * a Screen share, Extra camera or Phone screen box shows.
     */
    function ownBoxes(scene, f) {
        const out = new Set();
        for (const it of scene.items || []) {
            if (it.hide) continue;
            if (it.t === 'cam') {
                if (!it.who || it.who === 'speaker') continue;
                const who = SC.slotOf(it.who) ? SC.seated(SC.slotOf(it.who)) : it.who;
                if (who) out.add(who);
            } else if (it.t === 'screen' || it.t === 'cam2' || it.t === 'phone') {
                const mine = (s) => !it.who || s.key.indexOf('screen:' + it.who + ':') === 0;
                const list = allSources(f).filter((s) => (it.t === 'phone' ? s.kind === 'screen' && s.phone : s.kind === it.t) && mine(s));
                const src = list[Number(it.i) || 0];
                if (src) out.add(src.key);
            }
        }
        return out;
    }

    const DRAW = {
        people(g, it, box, ctx) {
            const f = ctx.f;
            let list = f.list;
            if (it.ex !== 0) {
                const own = ctx.own || (ctx.own = ownBoxes(ctx.scene, f));
                if (own.size) list = list.filter((s) => !own.has(s.key));
            }
            const banner = !!(S.scene.banner && S.scene.banner.text) && !(S.placed() || {}).banner && it.y + it.h > 0.97;
            const { mode, rects } = S.layout(list, box, { layout: it.lay || undefined, banner });
            if (!f.preview && !f.mode) f.mode = mode;
            const prefix = ctx.prefix;
            followBox(it, box, prefix);
            const free = mode === 'free';
            // each person's shape (it.ps): rounded as always, a rectangle, or a circle (a camera's picture made square)
            const square = (r) => {
                const s = Math.min(r[2], r[3]);
                return [r[0] + (r[2] - s) / 2, r[1] + (r[3] - s) / 2, s, s];
            };
            for (const src of S.drawOrder(list, mode)) {
                let r = rects.get(src.key);
                const key = prefix + it.id + '|' + src.key;
                if (!r) {
                    const tile = S.tiles.get(key);
                    if (tile) tile.hidden = true;
                    continue;
                }
                const own = free || S.isDevice(src); // the host moves and resizes it on the stage
                const round = (own && S.circled(src)) || (it.ps === 'circle' && S.canCircle(src)); // and may make a camera a circle
                if (round) r = square(r);
                const gl = glide(key, r, ctx.now, f, own && !f.preview && !!S.drag && S.drag.key === src.key);
                S.drawTile(g, src, gl.rect, gl.alpha, ctx.now, { circle: round || undefined, rad: !round && it.ps === 'rect' ? 0 : undefined, shadow: it.shd || undefined });
                noteDrawn(f, src, gl.rect, { box: box.slice(), free: own, keep: own && (S.shaped(src) || round), circle: round });
            }
        },
        cam(g, it, box, ctx) {
            const f = ctx.f;
            allSources(f);
            let key = it.who;
            const seat = SC.slotOf(it.who);
            if (seat) {
                key = SC.seated(seat); // nobody in that seat yet: the editor says it waits for them
            } else if (it.who === 'speaker' || !it.who) {
                const st = stateOf(it.id);
                const act = Meet.levels.active === 'me' ? Meet.me.peerId : Meet.levels.active;
                const ok = (k) => { const s = k && f.byKey.get(k); return !!(s && s.kind === 'cam'); };
                if (ok(act)) st.who = act;
                if (!ok(st.who)) {
                    const sp = S.scene.spotlight;
                    st.who = ok(sp) ? sp : ((f.all.find((s) => s.kind === 'cam' && !s.self) || f.all.find((s) => s.kind === 'cam')) || {}).key;
                }
                key = st.who;
            }
            const src = key && f.byKey.get(key);
            if (!src || src.kind !== 'cam') {
                f.missing.add(it.id);
                return;
            }
            S.drawTile(g, src, box, 1, ctx.now, tileOpts(it, 'cover'));
            noteDrawn(f, src, box);
        },
        screen(g, it, box, ctx) {
            drawShare(g, it, box, ctx, 'screen');
        },
        cam2(g, it, box, ctx) {
            drawShare(g, it, box, ctx, 'cam2');
        },
        img(g, it, box, ctx) {
            const img = imageFor(it);
            if (!img) {
                ctx.f.missing.add(it.id);
                return;
            }
            withShape(g, box, it, () => S.drawFit(g, img, box[0], box[1], box[2], box[3], it.fit || 'contain', it.crop));
        },
        video(g, it, box, ctx) {
            if (!it.src) return;
            const p = playerFor(it);
            const now = ctx.now;
            p.seen = now;
            p.loop = it.loop !== 0;
            p.el.loop = p.loop;
            if (!ctx.f.preview) {
                p.mainSeen = now;
                p.base = Math.max(ctx.base, Number(it.st) || 0);
                // sound: the live scene's clips (a scene fading out fades its sound too)
                const want = it.snd ? clamp(it.vol === undefined ? 1 : Number(it.vol), 0, 1) * (ctx.outgoing ? 0 : 1) : 0;
                if (p.want !== want) {
                    p.want = want;
                    p.gain.gain.setTargetAtTime(want, A.ctx.currentTime, ctx.outgoing ? 0.15 : 0.05);
                }
            } else if (now - p.mainSeen > 500) {
                p.base = Math.max(ctx.base, Number(it.st) || 0); // only in the preview: its own clock, silent
                if (p.want !== 0) {
                    p.want = 0;
                    p.gain.gain.setTargetAtTime(0, A.ctx.currentTime, 0.05);
                }
            }
            if (!S.ready(p.el)) {
                if (p.el.paused && p.el.readyState >= 1) syncPlayer(p);
                return;
            }
            withShape(g, box, it, () => S.drawFit(g, p.el, box[0], box[1], box[2], box[3], it.fit || 'cover', it.crop));
        },
        text(g, it, box, ctx) {
            if (!String(it.tx || '').trim()) return;
            g.drawImage(textCanvas(it, box[2], box[3], ctx.now), box[0], box[1], box[2], box[3]);
        },
        color(g, it, box) {
            const [x, y, w, h] = box;
            let fill = it.c || '#6E5BFF';
            if (it.c2) {
                const a = (Number(it.ang) || 0) * Math.PI / 180;
                const cx = x + w / 2, cy = y + h / 2;
                const dx = Math.cos(a) * w / 2, dy = Math.sin(a) * h / 2;
                fill = g.createLinearGradient(cx - dx, cy - dy, cx + dx, cy + dy);
                fill.addColorStop(0, it.c || '#6E5BFF');
                fill.addColorStop(1, it.c2);
            }
            g.fillStyle = fill;
            if (it.rad) {
                S.rr(g, x, y, w, h, Math.min(w, h) * clamp(Number(it.rad), 0, 0.5));
                g.fill();
            } else {
                g.fillRect(x, y, w, h);
            }
        },
        lower(g, it, box, ctx) {
            if (!R) return;
            const W = S.W, H = S.H;
            // the lower third's height follows its box (a name line and a second line: 165 units of the short side)
            const lines = String(it.sub || '').trim() ? 165 : 94;
            const size = clamp(box[3] / (lines * Math.min(W, H) / 1080), 0.25, 2);
            const item = {
                id: 'scene-lower-' + it.id, type: 'text', start: Math.max(ctx.base, Number(it.st) || 0), in: 0, out: 1e6, speed: 1, opacity: g.globalAlpha,
                box: { x: (box[0] + box[2] / 2) / W, y: (box[1] + box[3] / 2) / H, w: box[2] / W, rot: 0 },
                enter: { type: 'wipe', dur: 0.7 }, exit: { type: 'fade', dur: 0.4 },
                text: { variant: 'lower', themeId: S.scene.themeId || C.themeId, size, label: it.ti || '', body: it.sub || '' },
                tanim: { in: 'letters-fade', inDur: 0.8 },
            };
            R.drawText(g, item, ctx.t, ctx.P, S.env);
        },
        timer(g, it, box, ctx) {
            if (!S.scene.timer) {
                ctx.f.missing.add(it.id);
                return;
            }
            S.drawTimer(g, box);
        },
        banner(g, it, box, ctx) {
            if (!S.scene.banner || !S.scene.banner.text) {
                ctx.f.missing.add(it.id);
                return;
            }
            S.drawBanner(g, ctx.t, box);
        },
        card(g, it, box, ctx) {
            if (!S.scene.card) {
                ctx.f.missing.add(it.id);
                return;
            }
            S.drawCard(g, ctx.t, ctx.P, box);
        },
    };
    function drawShare(g, it, box, ctx, kind) {
        const f = ctx.f;
        const list = allSources(f).filter((s) => s.kind === kind && (!it.who || s.key.indexOf('screen:' + it.who + ':') === 0));
        const src = list[Number(it.i) || 0] || null;
        if (!src) {
            f.missing.add(it.id);
            return;
        }
        S.drawTile(g, src, box, 1, ctx.now, Object.assign(tileOpts(it, kind === 'cam2' ? 'cover' : 'contain'), { names: kind === 'cam2' && it.nt !== 0 ? undefined : false }));
        noteDrawn(f, src, box);
    }

    /**
     * One scene's sources, bottom to top. base: when the scene went live (clips and lower thirds start there).
     * extra.af (auto focus, below): the person talking is drawn over the cameras, just above the top one, so
     * everything placed over the cameras (logos, sponsors, text, polls) stays in front.
     */
    function drawItems(g, scene, f, base, extra) {
        const W = S.W, H = S.H;
        const ctx = Object.assign({ f, scene, base, now: f.now, t: f.t, P: f.P, prefix: f.preview ? 'pv|' : '', own: null, outgoing: false }, extra || {});
        const items = scene.items || [];
        const af = !f.preview && ctx.af ? ctx.af : null;
        let top = -1, k = 0;
        if (af) {
            items.forEach((it, i) => {
                if (isCamera(it)) top = i;
            });
            k = top < 0 ? 0 : focusLevel(af.st, f.now);
        }
        items.forEach((it, i) => {
            const cam = k > 0 && isCamera(it);
            const box = [it.x * W, it.y * H, it.w * W, it.h * H];
            // the arranged cameras fade out under the person talking (and are not drawn once they are covered)
            if (!it.hide && DRAW[it.t] && box[2] >= 1 && box[3] >= 1 && !(cam && k >= 0.999)) {
                g.save();
                if (it.op !== undefined && it.op < 1) g.globalAlpha *= clamp(Number(it.op), 0, 1);
                if (cam) g.globalAlpha *= 1 - k;
                try {
                    DRAW[it.t](g, it, box, ctx);
                } catch (e) {
                    if (!it._warned) console.warn('Meet: could not draw a scene source', it.t, e);
                    it._warned = true;
                }
                g.restore();
            }
            if (i === top && k > 0) drawFocus(g, af, scene, f, k);
        });
        if (af && top >= 0) drawFocusName(g, af, f);
    }

    // ------------------------------------------------------------------
    // Auto focus (scene.af): whoever talks for 2 seconds with nobody else
    // fills the stage (or the cameras' boxes); two or more people talking
    // within 2 seconds bring back the scene as it was arranged. Every
    // browser decides from the voices it hears, like the Speaker layout,
    // so the host's recording and broadcast show the host's.
    // ------------------------------------------------------------------

    /** How long someone talks alone before the focus moves to them; two voices within it mean a conversation. */
    SC.AF_HOLD = 2000;
    const AF_MOVE = 550; // ms the picture takes to grow or shrink
    const AF_AGAIN = 20; // stage seconds before the same person's name shows again
    /** How the focused person's name comes in and goes: [label, enter, exit, letters in, letters out] (studio-render.js). */
    SC.AF_ANIMS = {
        wipe: ['Wipe', 'wipe', 'wipe', 'letters-fade'],
        slide: ['Slide in', 'slide-right', 'slide-left'],
        rise: ['Rise', 'rise', 'rise'],
        pop: ['Pop', 'pop', 'pop'],
        fade: ['Fade', 'fade', 'fade'],
        bounce: ['Drop & bounce', 'bounce', 'drop'],
        zoom: ['Zoom', 'zoom', 'zoom'],
        flip: ['Flip', 'flip', 'flip'],
        blur: ['Blur', 'blur', 'blur'],
        glitch: ['Glitch', 'glitch', 'glitch'],
        type: ['Typewriter', 'fade', 'fade', 'typewriter', 'typewriter'],
        letters: ['Letters pop', 'fade', 'fade', 'letters-pop', 'letters-pop'],
    };
    SC.AF_SECS = [2, 3, 4, 5, 6, 8, 10, 15, 20, 30];
    /** A scene's auto focus with its defaults filled in, or null when it is off. */
    SC.focusOf = function (scene) {
        const a = scene && scene.af;
        if (!a || !a.on) return null;
        return { area: !!a.area, name: a.name !== 0, anim: SC.AF_ANIMS[a.anim] ? a.anim : 'wipe', secs: clamp(Number(a.secs) || 4, 1, 30) };
    };
    const isCamera = (it) => !it.hide && (it.t === 'people' || it.t === 'cam') && !!DRAW[it.t];
    // what is shared to look at: while it shows, the focus waits (a shared screen is not covered)
    const AF_SHARES = new Set(['screen', 'phone', 'slides', 'deck']);

    const voices = new Map(); // person -> {on, start, last} (ms): when they started talking without a break, when last heard
    const focusStates = new Map(); // scene id -> {who, prev, at, k0, cap?: {who, t0, secs, anim}, named: Map(person -> stage s)}

    function hearVoices(now) {
        const heard = new Set();
        for (const id of Meet.levels.speaking) {
            if (String(id).indexOf('screen:') !== 0) heard.add(id === 'me' ? Meet.me.peerId : id);
        }
        for (const key of heard) {
            const v = voices.get(key);
            if (!v) {
                voices.set(key, { on: true, start: now, last: now });
                continue;
            }
            if (!v.on) {
                v.on = true;
                v.start = now;
            }
            v.last = now;
        }
        for (const [key, v] of voices) {
            if (heard.has(key)) continue;
            v.on = false;
            if (now - v.last > 60000) voices.delete(key);
        }
    }
    /** Who the focus can go to: the people this scene's camera boxes show. */
    function focusPeople(scene, f) {
        allSources(f);
        const out = new Set();
        const one = (key) => {
            const s = key && f.byKey.get(key);
            if (s && s.kind === 'cam') out.add(key);
        };
        for (const it of scene.items || []) {
            if (!isCamera(it)) continue;
            if (it.t === 'people') {
                for (const s of f.list) if (s.kind === 'cam') out.add(s.key);
            } else if (SC.slotOf(it.who)) {
                one(SC.seated(SC.slotOf(it.who)));
            } else if (!it.who || it.who === 'speaker') {
                for (const s of f.all) if (s.kind === 'cam') out.add(s.key);
            } else {
                one(it.who);
            }
        }
        return out;
    }
    /** The focus waits while a screen, slides or a video is shared on the stage, and while the host edits it. */
    function focusWaits(scene, f, opts) {
        if (Meet.studio && Meet.studio.editing) return true;
        let people = false;
        for (const it of scene.items || []) {
            if (it.hide) continue;
            if (it.t === 'people') people = true;
            else if (!opts.area && AF_SHARES.has(it.t) && !frame.missing.has(it.id)) return true;
        }
        if (!people) return false;
        const own = ownBoxes(scene, f);
        return f.list.some((s) => (s.kind === 'screen' || s.kind === 'media') && !own.has(s.key));
    }
    /** 0 (as arranged) .. 1 (the person talking covers the cameras). */
    function focusLevel(st, now) {
        if (!st.at) return st.who ? 1 : 0;
        const p = S.ease(clamp((now - st.at) / AF_MOVE, 0, 1));
        return st.k0 + ((st.who ? 1 : 0) - st.k0) * p;
    }
    function moveFocus(st, who, now, t, opts) {
        st.k0 = focusLevel(st, now);
        st.prev = st.who;
        st.who = who;
        st.at = now;
        const cap = st.cap;
        // the name of someone no longer in focus leaves at once (its own way out)
        if (cap && cap.who !== who && t < cap.t0 + cap.secs) cap.secs = Math.max(0.05, Math.min(cap.secs, t - cap.t0 + 0.5));
        if (who && opts.name && !(st.named.get(who) > t - AF_AGAIN)) {
            st.cap = { who, t0: t + AF_MOVE / 1000, secs: opts.secs, anim: opts.anim };
            st.named.set(who, t);
        }
    }
    /**
     * The live scene's auto focus for this frame: who has it now, decided
     * from who is talking. Null when the scene has it off.
     */
    function autoFocus(scene, f, now, t) {
        const opts = SC.focusOf(scene);
        if (!opts) {
            focusStates.delete(scene.id);
            return null;
        }
        let st = focusStates.get(scene.id);
        if (!st) focusStates.set(scene.id, (st = { who: null, prev: null, at: 0, k0: 0, cap: null, named: new Map() }));
        hearVoices(now);
        const can = focusWaits(scene, f, opts) ? null : focusPeople(scene, f);
        let who = st.who;
        if (!can || (who && !can.has(who))) {
            who = null;
        } else {
            // everyone in the room counts as a voice, also people the scene does not show
            const talking = [];
            for (const [key, v] of voices) {
                const s = f.byKey.get(key);
                if (s && s.kind === 'cam' && now - v.last < SC.AF_HOLD) talking.push(key);
            }
            if (talking.length > 1) {
                who = null;
            } else if (talking.length === 1) {
                const v = voices.get(talking[0]);
                if (v.on && now - v.start >= SC.AF_HOLD && can.has(talking[0])) who = talking[0];
            }
        }
        if (who !== st.who) moveFocus(st, who, now, t, opts);
        return { st, opts };
    }
    /** Where the focused person goes: the whole stage, or the box around the scene's cameras. */
    function focusRect(scene, opts) {
        const W = S.W, H = S.H;
        if (!opts.area) return [0, 0, W, H];
        let x0 = 1, y0 = 1, x1 = 0, y1 = 0;
        for (const it of scene.items || []) {
            if (!isCamera(it)) continue;
            x0 = Math.min(x0, it.x);
            y0 = Math.min(y0, it.y);
            x1 = Math.max(x1, it.x + it.w);
            y1 = Math.max(y1, it.y + it.h);
        }
        x0 = clamp(x0, 0, 1);
        y0 = clamp(y0, 0, 1);
        x1 = clamp(x1, 0, 1);
        y1 = clamp(y1, 0, 1);
        if (x1 - x0 < 0.02 || y1 - y0 < 0.02) return [0, 0, W, H];
        return [x0 * W, y0 * H, (x1 - x0) * W, (y1 - y0) * H];
    }
    /**
     * The person in focus, grown from where the scene had them (k: how far),
     * and the one before while the focus moves on or goes back.
     */
    function drawFocus(g, af, scene, f, k) {
        const st = af.st, opts = af.opts, now = f.now;
        allSources(f); // f.byKey (a scene going out was not decided this frame)
        const to = focusRect(scene, opts);
        const p = clamp((now - st.at) / AF_MOVE, 0, 1);
        const list = [];
        if (st.prev && st.prev !== st.who && p < 1) list.push([st.prev, 1]);
        // from one person straight to another: the new one fades in over the one before
        if (st.who) list.push([st.who, st.prev && st.prev !== st.who && st.k0 > 0.99 ? S.ease(p) : 1]);
        const pb = (scene.items || []).find((it) => it.t === 'people' && !it.hide) || {}, ps = pb.ps;
        for (const [key, alpha] of list) {
            const src = f.byKey && f.byKey.get(key);
            if (!src) continue;
            const home = f.drawn.get(key);
            let r = to, a = alpha;
            if (home) r = to.map((v, i) => home.rect[i] + (v - home.rect[i]) * k);
            else a *= k;
            if (a <= 0.003 || r[2] < 1 || r[3] < 1) continue;
            const tile = opts.area
                ? { fit: 'cover', rad: ps === 'rect' ? 0 : undefined, shadow: pb.shd || undefined }
                : { fit: 'cover', rad: 0.045 * (1 - k), ring: false, shadow: pb.shd || undefined };
            if (opts.name) tile.names = false; // the name shows by itself (drawFocusName)
            S.drawTile(g, src, r, a, now, tile);
            noteDrawn(f, src, r);
        }
    }
    /** The focused person's name, in the brand's lower third, for a few seconds each time the focus comes to them. */
    function drawFocusName(g, af, f) {
        const cap = af.st.cap;
        if (!R || !cap || f.t < cap.t0 || f.t >= cap.t0 + cap.secs) return;
        const d = f.drawn.get(cap.who), src = f.byKey && f.byKey.get(cap.who);
        if (!d || !src) return;
        const lw = S.scene.lower && S.scene.lower[cap.who]; // the host's own lower third for them is showing
        if (lw && (!lw.end || f.t < lw.end)) return;
        const [x, y, w, h] = d.rect;
        const W = S.W, H = S.H;
        const size = clamp(h / H * 1.05, 0.42, 0.95);
        const u = (Math.min(W, H) / 1080) * size;
        const sub = String(src.headline || '').trim();
        const bw = Math.min(w * 0.86, W * 0.46);
        const hh = (sub ? 165 : 94) * u;
        const an = SC.AF_ANIMS[cap.anim] || SC.AF_ANIMS.wipe;
        const item = {
            id: 'af-name', type: 'text', start: cap.t0, in: 0, out: cap.secs, speed: 1,
            box: { x: (x + w * 0.04 + bw / 2) / W, y: (y + h - h * 0.06 - hh / 2) / H, w: bw / W, rot: 0 },
            enter: { type: an[1], dur: 0.7 }, exit: { type: an[2], dur: 0.5 },
            text: { variant: 'lower', themeId: S.scene.themeId || C.themeId, size, label: src.name || '', body: sub },
        };
        if (an[3]) item.tanim = Object.assign({ in: an[3], inDur: an[3] === 'typewriter' ? 1.1 : 0.8 }, an[4] ? { out: an[4], outDur: 0.5 } : {});
        try {
            R.drawText(g, item, f.t, f.P, S.env);
        } catch (e) { /* skip this frame */ }
    }

    let off = null, offG = null;
    function offscreen() {
        if (!off) {
            off = document.createElement('canvas');
            offG = off.getContext('2d');
        }
        if (off.width !== S.W || off.height !== S.H) {
            off.width = S.W;
            off.height = S.H;
        }
        offG.setTransform(1, 0, 0, 1, 0, 0);
        offG.globalAlpha = 1;
        return offG;
    }

    /** The stage's frame (meet-stage.js S.render): the live scene, and a Cut or Fade from the one before. */
    S.drawScene = function (g, t, now, P, list, cardFull) {
        const sc = S.scene;
        if (!SC.has(sc)) {
            if (frame.drawn.size || frame.hits.length) frame = newFrame([]);
            return false;
        }
        const f = newFrame(list);
        f.t = t;
        f.now = now;
        f.P = P;
        if (!cardFull) {
            const live = SC.live(sc), tr = SC.lastSwitch(sc, t);
            // a bumper (meet-bumpers.js draws it over everything) changes the scene partway through, with no fade
            const bump = !!tr && tr.k === 'bump';
            const liveBase = SC.liveBase(sc);
            const from = tr && tr.f && live && tr.f !== live.id && t < (bump ? liveBase : (tr.at || 0) + (tr.k === 'cut' ? 0 : (tr.d || 0))) ? SC.byId(sc, tr.f) : null;
            // auto focus: the live scene's follows who is talking; the scene going out keeps its own as it was
            const af = live ? autoFocus(live, f, now, t) : null;
            const afFrom = from && SC.focusOf(from) && focusStates.get(from.id);
            for (const id of Array.from(focusStates.keys())) if ((!live || id !== live.id) && (!from || id !== from.id)) focusStates.delete(id);
            const liveExtra = af ? { af } : undefined;
            // the scene going out keeps its own look (backdrop, effects, ...) while it shows
            const fromScene = (gg, extra) => SC.withLook(from.st, () => {
                if (from.st) S.backdrop(gg, S.W, S.H);
                drawItems(gg, from, f, tr.fa || 0, afFrom ? Object.assign({ af: { st: afFrom, opts: SC.focusOf(from) } }, extra) : extra);
                S.drawOverlays(gg, t, P);
            });
            if (from && bump) {
                fromScene(g, t >= tr.at ? { outgoing: true } : undefined); // its clips go quiet under the bumper
            } else if (from && t < tr.at) {
                fromScene(g);
            } else if (from) {
                const k = S.ease(clamp((t - tr.at) / Math.max(0.05, tr.d || 0.6), 0, 1));
                fromScene(g, { outgoing: true });
                const og = offscreen();
                S.backdrop(og, S.W, S.H);
                drawItems(og, live, f, liveBase, liveExtra);
                S.drawOverlays(og, t, P);
                g.save();
                g.globalAlpha = k;
                g.drawImage(off, 0, 0);
                g.restore();
            } else if (live) {
                drawItems(g, live, f, liveBase, liveExtra);
                // name lower thirds under the scene's effects (frames, falling things), as on the classic stage
                S.drawLowers(g, t, P, Array.from(f.drawn.values()).map((d) => d.src));
                S.drawOverlays(g, t, P);
            }
            if (from || !live) S.drawLowers(g, t, P, Array.from(f.drawn.values()).map((d) => d.src));
        }
        // tiles of People boxes no longer drawn are let go
        for (const key of Array.from(S.tiles.keys())) if (key.indexOf('pv|') !== 0 && key.indexOf('ov|') !== 0 && !f.seen.has(key)) S.tiles.delete(key);
        S.hitboxes = f.hits;
        const W = S.W, H = S.H;
        const targets = {};
        for (const [key, d] of f.drawn) {
            const r = d.rect;
            targets[key] = [r[0] / W, r[1] / H, r[2] / W, r[3] / H].map((v) => Math.round(v * 1000) / 1000);
        }
        S.setTargets(targets);
        S.mode = f.mode || 'scene';
        frame = f;
        return true;
    };

    /**
     * A scene drawn into another canvas (the Studio mode's preview): not on
     * air, so no sound, no clicks, and the stage's own state stays as it is.
     */
    let pvScene = null, pvBase = 0;
    SC.drawPreview = function (canvas, scene) {
        if (!canvas || !scene) return;
        const g = canvas.getContext('2d', { alpha: false });
        const k = canvas.width / S.W;
        const now = performance.now(), t = Meet.stageT();
        if (pvScene !== scene.id) {
            pvScene = scene.id;
            pvBase = t;
            for (const key of Array.from(S.tiles.keys())) if (key.indexOf('pv|') === 0) S.tiles.delete(key);
        }
        const live = SC.live();
        const isLive = !!live && live.id === scene.id;
        const base = isLive ? SC.liveBase(S.scene) : pvBase;
        const f = newFrame(S.sources(), true);
        f.t = t;
        f.now = now;
        // a scene that is not live shows its own look, effects and banner
        SC.withLook(isLive ? null : scene.st, () => {
            f.P = { width: S.W, height: S.H, themeId: S.scene.themeId || C.themeId, tracks: [], background: null };
            const keep = R ? R.current : null;
            if (R) R.current = f.P;
            g.save();
            g.setTransform(k, 0, 0, k, 0, 0);
            g.globalAlpha = 1;
            try {
                S.backdrop(g, S.W, S.H);
                drawItems(g, scene, f, base);
                S.drawOverlays(g, t, f.P);
                if (!isLive && S.scene.banner && S.scene.banner.text && !(scene.items || []).some((it) => it.t === 'banner' && !it.hide)) S.drawBanner(g, t);
            } finally {
                g.restore();
                if (R) R.current = keep;
            }
        });
        for (const key of Array.from(S.tiles.keys())) if (key.indexOf('pv|') === 0 && !f.seen.has(key)) S.tiles.delete(key);
        return f.missing;
    };
    /** When the scene with this id started for its sources: live, since its switch; in the Studio's preview, since it was picked; else null. */
    SC.baseOf = function (id) {
        const live = SC.live();
        if (live && live.id === id) return SC.liveBase(S.scene);
        return pvScene === id ? pvBase : null;
    };

    /**
     * The Studio's "Outside" view (meet-studio.js): a scene's sources that reach past the stage's edges, drawn as they would
     * look with the stage at ox, oy (SW x SH). The caller clips the stage itself away. No scene: let go of what it drew.
     */
    SC.drawOverflow = function (g, scene, ox, oy, SW, SH) {
        const items = ((scene && scene.items) || []).filter((it) => !it.hide && DRAW[it.t] && (it.x < 0 || it.y < 0 || it.x + it.w > 1 || it.y + it.h > 1));
        const f = newFrame(S.sources(), true);
        if (items.length) {
            const now = performance.now(), t = Meet.stageT();
            const live = SC.live(), isLive = !!live && live.id === scene.id;
            const base = isLive ? SC.liveBase(S.scene) : pvScene === scene.id ? pvBase : t;
            f.t = t;
            f.now = now;
            SC.withLook(isLive ? null : scene.st, () => {
                f.P = { width: S.W, height: S.H, themeId: S.scene.themeId || C.themeId, tracks: [], background: null };
                const keep = R ? R.current : null;
                if (R) R.current = f.P;
                g.save();
                g.transform(SW / S.W, 0, 0, SH / S.H, ox, oy);
                try {
                    drawItems(g, Object.assign({}, scene, { items }), f, base, { prefix: 'ov|' });
                } finally {
                    g.restore();
                    if (R) R.current = keep;
                }
            });
        }
        for (const key of Array.from(S.tiles.keys())) if (key.indexOf('ov|') === 0 && !f.seen.has(key)) S.tiles.delete(key);
    };

    // ------------------------------------------------------------------
    // Sending edits: patches instead of the whole stage
    // ------------------------------------------------------------------

    const PATCH_MAX = 12000; // bytes; a large room's data messages stop at 15 KB
    let known = null; // what everyone has: {v, keys: {key: json}, scenes: {id: json}, order}
    function snapshot(sc) {
        const keys = {}, scenes = {};
        for (const k of Object.keys(sc)) if (k !== 'scenes' && k.charAt(0) !== '_') keys[k] = JSON.stringify(sc[k]);
        const list = Array.isArray(sc.scenes) ? sc.scenes : [];
        for (const s of list) scenes[s.id] = JSON.stringify(s);
        return { keys, scenes, order: list.map((s) => s.id).join(',') };
    }
    function setKnown(sc, v) {
        known = Meet.isHost() ? Object.assign({ v }, snapshot(sc)) : null;
    }
    /** A host's edit to everyone (meet-ui.js editScene): a patch on the version they have, else the whole stage. */
    SC.broadcast = function (v, sc) {
        const snap = snapshot(sc);
        let msg = null;
        if (known) {
            const o = {}, d = [], s = {};
            let n = 0;
            for (const k of Object.keys(snap.keys)) {
                if (known.keys[k] !== snap.keys[k]) {
                    o[k] = sc[k];
                    n++;
                }
            }
            for (const k of Object.keys(known.keys)) if (!(k in snap.keys)) d.push(k);
            for (const id of Object.keys(snap.scenes)) {
                if (known.scenes[id] !== snap.scenes[id]) {
                    s[id] = sc.scenes.find((x) => x.id === id);
                    n++;
                }
            }
            for (const id of Object.keys(known.scenes)) {
                if (!(id in snap.scenes)) {
                    s[id] = 0;
                    n++;
                }
            }
            msg = { t: 'scenep', v, b: known.v };
            if (n && Object.keys(o).length) msg.o = o;
            if (d.length) msg.d = d;
            if (Object.keys(s).length) msg.s = s;
            if (snap.order !== known.order) msg.so = snap.order ? snap.order.split(',') : [];
            if (JSON.stringify(msg).length > PATCH_MAX) msg = null;
        }
        if (!msg) msg = { t: 'scene', v, scene: sc };
        Meet.rtc.broadcast(msg);
        known = Object.assign({ v }, snap);
    };
    const isHostPeer = (id) => {
        const p = Meet.people.get(id);
        return !!p && (p.role === 'host' || p.role === 'cohost');
    };
    Meet.on('dc', (msg, from) => {
        if (!msg || (msg.t !== 'scene' && msg.t !== 'scenep') || !isHostPeer(from) || !(msg.v > Meet.sceneVersion())) return;
        if (msg.t === 'scene') {
            if (msg.scene) setKnown(msg.scene, msg.v); // meet-ui.js applies it
            return;
        }
        if (msg.b !== Meet.sceneVersion()) return; // missed an edit: the poll brings the whole stage
        const next = Object.assign({}, S.scene);
        for (const k of Object.keys(msg.o || {})) next[k] = msg.o[k];
        for (const k of msg.d || []) delete next[k];
        if (msg.s || msg.so) {
            const map = new Map((Array.isArray(S.scene.scenes) ? S.scene.scenes : []).map((x) => [x.id, x]));
            const order = msg.so || Array.from(map.keys());
            for (const id of Object.keys(msg.s || {})) {
                if (msg.s[id]) map.set(id, msg.s[id]);
                else map.delete(id);
                if (msg.s[id] && !msg.so && order.indexOf(id) < 0) order.push(id);
            }
            next.scenes = order.map((id) => map.get(id)).filter(Boolean);
            if (!next.scenes.length) delete next.scenes;
        }
        Meet.bumpSceneVersion(msg.v);
        S.apply(next);
        if (Meet.isHost()) setKnown(next, msg.v);
    });
    Meet.on('scene', (scene, v) => setKnown(scene, v));

    // ------------------------------------------------------------------
    // Library links: the owner's browser renews them before they run out
    // ------------------------------------------------------------------

    const expiresOf = (url) => {
        const m = /[?&]expires=(\d+)/.exec(String(url || ''));
        return m ? Number(m[1]) * 1000 : 0;
    };
    let renewing = false;
    /** Everything that holds a library link: [object, key of its link], in the stage and in every scene. */
    function linkHolders(sc) {
        const out = [];
        const look = (o) => {
            if (!o) return;
            if (o.bgImg && o.bgImg.mid && o.bgImg.src) out.push([o.bgImg, 'src']);
            if (o.card && o.card.img && o.card.img.mid && o.card.img.src) out.push([o.card.img, 'src']);
            if (o.music && o.music.mid && o.music.url) out.push([o.music, 'url']);
            for (const m of o.media || []) if (m && m.mid && m.url) out.push([m, 'url']);
            for (const c of Array.isArray(o.ctas) ? o.ctas : []) if (c && c.logoImg && c.logoImg.mid && c.logoImg.src) out.push([c.logoImg, 'src']);
        };
        look(sc);
        for (const b of Array.isArray(sc.bumpers) ? sc.bumpers : []) if (b && b.mid && b.src) out.push([b, 'src']);
        for (const s of Array.isArray(sc.scenes) ? sc.scenes : []) {
            for (const it of s.items || []) {
                if (it.mid && it.src) out.push([it, 'src']);
                for (const p of Array.isArray(it.pics) ? it.pics : []) if (p && p.mid && p.src) out.push([p, 'src']); // a picture reel's
            }
            look(s.st);
        }
        return out;
    }
    async function renewLinks() {
        if (renewing || !C.isOwner || !C.rec || !C.rec.mediaLink || !window.Studio || !Meet.isHost()) return;
        const soon = Date.now() + 60 * 60 * 1000;
        const stale = new Set(); // media ids
        for (const [o, k] of linkHolders(S.scene)) {
            const exp = expiresOf(o[k]);
            if (!exp || exp <= soon) stale.add(o.mid);
        }
        if (!stale.size) return;
        renewing = true;
        try {
            const fresh = new Map();
            for (const mid of Array.from(stale).slice(0, 20)) {
                try {
                    const res = await Studio.get(C.rec.mediaLink, { id: mid });
                    if (res && res.data && res.data.url) fresh.set(mid, res.data.url);
                } catch (e) { /* gone from the library: left as it is */ }
            }
            if (fresh.size && Meet.editScene) {
                Meet.editScene((sc) => {
                    for (const [o, k] of linkHolders(sc)) if (fresh.has(o.mid)) o[k] = fresh.get(o.mid);
                });
            }
        } finally {
            renewing = false;
        }
    }
    SC.renewLinks = renewLinks;
    setInterval(renewLinks, 10 * 60 * 1000);
    let renewTimer = null;
    Meet.on('scene-applied', () => {
        clearTimeout(renewTimer);
        renewTimer = setTimeout(renewLinks, 4000);
    });
})();
