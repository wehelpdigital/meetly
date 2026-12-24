/*
 * Meetly meeting room: bumpers between scenes (window.Meet.bumpers). A bumper
 * is a short video the Studio plays over the whole stage when it switches
 * scenes; the next scene appears behind it at the moment the host picked.
 * It can cover the stage (an intro, a "we'll be right back") or be partly
 * see-through (a WebM or MOV with transparency: a "stinger" that sweeps across).
 *
 * Every browser that draws the stage plays it on the stage clock, so it shows
 * at the same moment for everyone, and it is in the recording, the live video
 * and the webinar, its sound through the mixer's "Video clips".
 *
 * The stage JSON keeps (meet-scenes.js):
 *   bumpers: [{id, n, src, mid?, d, c, snd?: 0, vol?, sm?: 0, fit?: 'contain'}]
 *   bump:    the one the Studio's Bumper transition plays
 *   scene.tin: how one scene always comes in (cut | fade | a bumper's id)
 *   tr:      {k: 'bump', at, d, c, b, ...} while one plays (SC.goLive)
 *
 * The Bumpers window adds them (the room owner's library, or an upload) and
 * sets the moment the scene changes, the sound and how a bumper fills the stage.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const SC = Meet.scenes;
    const A = Meet.audio;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    if (!S || !SC) return;

    const BU = Meet.bumpers = {};
    BU.MAX = 8;
    const round = (v, n) => Math.round(v * (n || 100)) / (n || 100);
    const secs = (v) => (Math.round((Number(v) || 0) * 10) / 10).toFixed(1).replace(/\.0$/, '') + ' s';

    BU.list = (sc) => {
        const list = (sc || S.scene).bumpers;
        return Array.isArray(list) ? list.filter((b) => b && b.id && b.src && Number(b.d) > 0) : [];
    };
    BU.byId = (id, sc) => (id ? BU.list(sc).find((b) => b.id === id) || null : null);
    /** The bumper the Studio's Bumper transition plays: the one picked, else the first. */
    BU.current = (sc) => BU.byId((sc || S.scene).bump, sc) || BU.list(sc)[0] || null;
    /**
     * How a switch into this scene goes: its own choice (scene.tin), else the
     * Studio's (pref: fade | cut | bump). {kind, bump?, own?, missing?: Bumper
     * picked with no bumper yet (a fade then)}.
     */
    BU.into = function (scene, pref) {
        const own = scene && scene.tin;
        if (own === 'cut' || own === 'fade') return { kind: own, own: true };
        const mine = own && BU.byId(own);
        if (mine) return { kind: 'bump', bump: mine, own: true };
        if (pref === 'bump') {
            const b = BU.current();
            return b ? { kind: 'bump', bump: b } : { kind: 'fade', missing: true };
        }
        return { kind: pref === 'cut' ? 'cut' : 'fade' };
    };
    /** The bumpers this room may play next (the Studio's and the scenes' own): those are loaded ahead. */
    function wanted() {
        const ids = new Set();
        const cur = BU.current();
        if (cur) ids.add(cur.id);
        for (const s of SC.list(S.scene)) if (s.tin && BU.byId(s.tin)) ids.add(s.tin);
        const tr = S.scene.tr;
        if (tr && tr.k === 'bump' && BU.byId(tr.b)) ids.add(tr.b);
        return ids;
    }

    // ------------------------------------------------------------------
    // Playing: one player per bumper, loaded ahead, parked at its start
    // ------------------------------------------------------------------

    const players = new Map(); // bumper id -> {el, src, node, gain, want, on, seekAt, playAt}
    function playerOf(b) {
        let p = players.get(b.id);
        if (p && p.src !== b.src) {
            drop(b.id);
            p = null;
        }
        if (!p) {
            A.init();
            const v = document.createElement('video');
            v.crossOrigin = 'anonymous';
            Meet.pool(v, true); // in the page (iPhone), its sound kept: it plays through the mixer
            v.autoplay = false;
            v.removeAttribute('autoplay');
            v.loop = false;
            v.preload = 'auto';
            v.src = b.src;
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
            p = { el: v, src: b.src, node, gain, want: 0, on: false, seekAt: 0, playAt: 0 };
            players.set(b.id, p);
        }
        return p;
    }
    function drop(id) {
        const p = players.get(id);
        if (!p) return;
        try {
            p.el.pause();
            if (p.node) p.node.disconnect();
            p.gain.disconnect();
        } catch (e) { /* gone */ }
        p.el.removeAttribute('src');
        try {
            p.el.load();
        } catch (e) { /* let go */ }
        Meet.unpool(p.el);
        players.delete(id);
    }
    function park(p) {
        p.on = false;
        if (p.want !== 0) {
            p.want = 0;
            p.gain.gain.setTargetAtTime(0, A.ctx.currentTime, 0.05);
        }
        try {
            p.el.pause();
            if (p.el.readyState >= 1 && p.el.currentTime > 0) p.el.currentTime = 0;
        } catch (e) { /* later */ }
    }
    /** In step with the stage clock: el seconds into the bumper. */
    function run(p, el, b) {
        const v = p.el, now = performance.now();
        p.on = true;
        if (v.readyState >= 1 && Math.abs(v.currentTime - el) > 0.3 && now - p.seekAt > 900) {
            p.seekAt = now;
            try {
                v.currentTime = el;
            } catch (e) { /* later */ }
        }
        if (v.paused && now - p.playAt > 400) {
            p.playAt = now;
            v.play().catch(() => null);
        }
        const want = b.snd === 0 ? 0 : clamp(b.vol === undefined ? 1 : Number(b.vol), 0, 1);
        if (p.want !== want) {
            p.want = want;
            p.gain.gain.setTargetAtTime(want, A.ctx.currentTime, 0.02);
        }
    }

    let drewAt = 0;
    /** Over everything on the stage (meet-stage.js S.render): the bumper playing now, if one is. */
    S.drawBumper = function (g, t) {
        drewAt = performance.now();
        const tr = SC.lastSwitch(S.scene, t);
        const b = tr && tr.k === 'bump' ? BU.byId(tr.b) : null;
        const d = b ? Number(tr.d) || 0 : 0;
        const el = b ? t - (Number(tr.at) || 0) : -1;
        const playing = !!b && el >= 0 && el < d;
        for (const [id, p] of players) if (p.on && !(playing && id === b.id)) park(p);
        if (!playing) return;
        const p = playerOf(b);
        run(p, el, b);
        if (!S.ready(p.el)) return;
        let alpha = 1;
        if (b.sm !== 0) {
            const f = Math.min(0.3, d / 4);
            alpha = clamp(Math.min(el / f, (d - el) / f), 0, 1);
        }
        if (alpha <= 0) return;
        g.save();
        g.globalAlpha = alpha;
        S.drawFit(g, p.el, 0, 0, S.W, S.H, b.fit === 'contain' ? 'contain' : 'cover');
        g.restore();
    };

    /** The bumpers this room may play next are loaded ahead (only where the stage is drawn: not a webinar's audience). */
    function keep() {
        const want = performance.now() - drewAt < 3000 ? wanted() : new Set();
        for (const id of Array.from(players.keys())) if (!want.has(id) && !players.get(id).on) drop(id);
        for (const id of want) playerOf(BU.byId(id));
    }
    setInterval(keep, 3000);
    Meet.on('scene-applied', () => setTimeout(keep, 300));

    /**
     * Before the host switches with a bumper: its video ready to play (or ms
     * gone by). Resolves false when it cannot load at all.
     */
    BU.ready = function (b, ms) {
        if (A.resume) A.resume();
        const p = playerOf(b), v = p.el;
        if (v.readyState >= 3) return Promise.resolve(true);
        if (v.error) {
            drop(b.id);
            return Promise.resolve(false);
        }
        return new Promise((resolve) => {
            let over = false;
            const finish = (ok) => {
                if (over) return;
                over = true;
                clearTimeout(timer);
                v.removeEventListener('canplaythrough', yes);
                v.removeEventListener('canplay', yes);
                v.removeEventListener('error', no);
                resolve(ok);
            };
            const yes = () => finish(true), no = () => finish(false);
            const timer = setTimeout(() => finish(v.readyState >= 2), ms || 2500);
            v.addEventListener('canplaythrough', yes);
            v.addEventListener('canplay', yes);
            v.addEventListener('error', no);
        });
    };

    // ------------------------------------------------------------------
    // Pictures of bumpers: the frame where the scene changes
    // ------------------------------------------------------------------

    const thumbs = new Map(); // key -> data URL | 'busy' | 'none'
    const thumbKey = (b) => b.id + '|' + (b.mid || String(b.src).split('?')[0]) + '|' + b.c;
    /** A small picture of a bumper (null until it is made; done() runs once it is). */
    BU.thumb = function (b, done) {
        const key = thumbKey(b), have = thumbs.get(key);
        if (have) return have === 'busy' || have === 'none' ? null : have;
        thumbs.set(key, 'busy');
        if (thumbs.size > 40) thumbs.delete(thumbs.keys().next().value); // the oldest (an earlier moment of a slider)
        const v = document.createElement('video');
        v.crossOrigin = 'anonymous';
        v.muted = true;
        v.preload = 'auto';
        v.playsInline = true;
        const finish = (url) => {
            clearTimeout(timer);
            thumbs.set(key, url || 'none');
            v.removeAttribute('src');
            try {
                v.load();
            } catch (e) { /* let go */ }
            if (url && done) done();
        };
        const timer = setTimeout(() => finish(null), 15000);
        v.addEventListener('loadedmetadata', () => {
            const d = isFinite(v.duration) ? v.duration : Number(b.d) || 0;
            v.currentTime = clamp(b.c === undefined ? d / 2 : Number(b.c) || 0, 0, Math.max(0, d - 0.05));
        }, { once: true });
        v.addEventListener('seeked', () => {
            try {
                const cv = document.createElement('canvas');
                cv.width = 192;
                cv.height = 108;
                const g = cv.getContext('2d');
                g.fillStyle = '#23264a';
                g.fillRect(0, 0, 192, 108);
                S.drawFit(g, v, 0, 0, 192, 108, 'cover');
                finish(cv.toDataURL('image/jpeg', 0.75));
            } catch (e) {
                finish(null); // no CORS on its link: the icon instead
            }
        }, { once: true });
        v.addEventListener('error', () => finish(null), { once: true });
        v.src = b.src;
        return null;
    };
    const thumbHtml = (b, done) => {
        const url = b ? BU.thumb(b, done) : null;
        return url ? '<img src="' + esc(url) + '" alt="">' : '<i class="bx bx-film"></i>';
    };
    function refreshPanel() {
        if (Meet.studio && Meet.studio.renderSoon) Meet.studio.renderSoon();
    }

    /** The Studio panel's card for the Bumper transition (meet-studio.js): opens the Bumpers window. */
    BU.card = function () {
        const b = BU.current();
        if (!b) {
            return '<button type="button" class="mt-bu-card is-empty" data-pro="bump-open"><span class="mt-bu-thumb"><i class="bx bx-film"></i></span>'
                + '<span class="mt-bu-txt"><strong>Pick a bumper video</strong><small>It plays over the stage between scenes</small></span><i class="bx bx-chevron-right"></i></button>';
        }
        return '<button type="button" class="mt-bu-card" data-pro="bump-open" title="Bumpers">'
            + '<span class="mt-bu-thumb">' + thumbHtml(b, refreshPanel) + '</span>'
            + '<span class="mt-bu-txt"><strong>' + esc(b.n || 'Bumper') + '</strong><small>' + secs(b.d) + ' · the scene changes at ' + secs(b.c) + '</small></span>'
            + '<i class="bx bx-chevron-right"></i></button>';
    };
    /** A short word for how a scene comes in (the scenes list's badge), or '' for the Studio's choice. */
    BU.tinLabel = function (scene) {
        const own = scene && scene.tin;
        if (own === 'cut') return 'Comes in with a cut';
        if (own === 'fade') return 'Comes in with a fade';
        const b = own && BU.byId(own);
        return b ? 'Comes in with the bumper “' + (b.n || 'Bumper') + '”' : '';
    };

    // ------------------------------------------------------------------
    // Changes (host and co-hosts)
    // ------------------------------------------------------------------

    function change(fn, opts) {
        if (!Meet.isHost() || !Meet.editScene) return;
        if (opts && opts.undo && Meet.studio && Meet.studio.pushUndo) Meet.studio.pushUndo();
        Meet.editScene((sc) => {
            SC.ensure(sc);
            if (!Array.isArray(sc.bumpers)) sc.bumpers = [];
            fn(sc);
            if (!sc.bumpers.length) delete sc.bumpers;
            if (sc.bump && !(sc.bumpers || []).some((b) => b.id === sc.bump)) delete sc.bump;
        });
        refreshPanel();
    }
    function changeBumper(id, fn) {
        change((sc) => {
            const b = sc.bumpers.find((x) => x.id === id);
            if (b) fn(b, sc);
        });
    }
    let commitTimer = null, pendingCommit = null;
    /** A slider: this browser's stage at once, everyone's a moment later. */
    function changeSoon(id, fn) {
        pendingCommit = () => changeBumper(id, fn);
        clearTimeout(commitTimer);
        commitTimer = setTimeout(commitNow, 250);
    }
    function commitNow() {
        clearTimeout(commitTimer);
        const fn = pendingCommit;
        pendingCommit = null;
        if (fn) fn();
    }

    // ------------------------------------------------------------------
    // The Bumpers window
    // ------------------------------------------------------------------

    const canLibrary = () => !!(window.Studio && Studio.routes && Studio.routes.library && C.rec && C.rec.mediaLink && Studio.get);
    let modal = null;
    /** view: list (the bumpers) | add (pick or upload one) | scene (how one scene comes in). */
    const W = { view: 'list', sel: null, scene: null, pref: 'fade', lib: null, busy: '', error: '', back: 'list' };

    function ensureModal() {
        if (modal) return modal;
        modal = document.createElement('div');
        modal.className = 'modal fade mt-bu-modal';
        modal.id = 'mtBumpers';
        modal.tabIndex = -1;
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-hidden', 'true');
        modal.setAttribute('aria-labelledby', 'mtBumpersTitle');
        modal.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content mt-modal">'
            + '<div class="modal-header"><h5 class="modal-title" id="mtBumpersTitle">Bumpers</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body" data-bu-body></div>'
            + '<div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button></div>'
            + '</div></div>';
        document.body.appendChild(modal);
        modal.addEventListener('click', onClick);
        modal.addEventListener('input', onInput);
        modal.addEventListener('change', onChange);
        // closed (Done, the X, Esc, a click beside it): the preview stops, a slider's last change goes out
        new MutationObserver(() => {
            if (!modal.classList.contains('show')) closed();
        }).observe(modal, { attributes: true, attributeFilter: ['class'] });
        return modal;
    }
    function closed() {
        commitNow();
        stopPreview();
        W.view = 'list';
        W.scene = null;
    }
    /**
     * Opens the window: o.scene (a scene id: how that scene comes in, o.pref
     * being the Studio's choice now), o.add (straight to adding one).
     */
    BU.open = function (o) {
        o = o || {};
        if (!Meet.isHost()) return;
        const m = ensureModal();
        W.scene = o.scene || null;
        W.pref = o.pref || 'fade';
        W.error = W.busy = '';
        const cur = BU.byId(W.sel) || BU.current();
        W.sel = cur ? cur.id : null;
        W.view = W.scene ? 'scene' : !BU.list().length || o.add ? 'add' : 'list';
        W.back = W.scene ? 'scene' : 'list';
        render();
        bootstrap.Modal.getOrCreateInstance(m).show();
        if (W.view === 'add') loadLibrary();
    };

    function render() {
        if (!modal) return;
        stopPreview();
        const body = modal.querySelector('[data-bu-body]');
        const title = modal.querySelector('.modal-title');
        const scene = W.scene ? SC.byId(S.scene, W.scene) : null;
        if (W.view === 'scene' && scene) {
            title.textContent = 'How “' + (scene.n || 'Scene') + '” comes in';
            body.innerHTML = sceneHtml(scene);
        } else if (W.view === 'add') {
            title.textContent = 'Add a bumper';
            body.innerHTML = addHtml();
        } else {
            title.textContent = 'Bumpers';
            body.innerHTML = listHtml();
            const v = body.querySelector('[data-bu-video]');
            if (v) startPreview(v);
        }
    }
    function lead() {
        return '<p class="mt-bu-lead">A short video that plays over the whole stage when you switch scenes. The next scene appears behind it at the moment you pick, for everyone, and in recordings, live videos and webinars.</p>';
    }
    function listHtml() {
        const list = BU.list(), cur = BU.current();
        const b = BU.byId(W.sel) || cur;
        let h = lead() + '<div class="mt-bu-grid" role="list">';
        for (const x of list) {
            h += '<button type="button" class="mt-bu-pick' + (b && x.id === b.id ? ' is-sel' : '') + '" role="listitem" data-bu-sel="' + esc(x.id) + '" aria-pressed="' + (b && x.id === b.id) + '">'
                + '<span class="mt-bu-pic">' + thumbHtml(x, () => refreshThumbs()) + (cur && x.id === cur.id ? '<em>In use</em>' : '') + '</span>'
                + '<strong>' + esc(x.n || 'Bumper') + '</strong><small>' + secs(x.d) + '</small></button>';
        }
        if (list.length < BU.MAX) h += '<button type="button" class="mt-bu-pick is-add" data-bu-go="add"><span class="mt-bu-pic"><i class="bx bx-plus"></i></span><strong>Add a bumper</strong><small>From your library or this computer</small></button>';
        h += '</div>';
        if (!b) return h;
        const d = Number(b.d) || 0, c = clamp(Number(b.c) || 0, 0, d);
        const aspect = (S.W / S.H).toFixed(4);
        const pct = (d > 0 ? (c / d) * 100 : 0).toFixed(2) + '%';
        h += '<div class="mt-bu-edit" data-bu-edit="' + esc(b.id) + '"><div class="mt-bu-left">'
            + '<div class="mt-bu-stage" style="aspect-ratio: ' + aspect + '">'
            + '<div class="mt-bu-under" data-bu-under><span data-bu-now>This scene</span></div>'
            + '<video data-bu-video playsinline preload="auto" crossorigin="anonymous" src="' + esc(b.src) + '" style="object-fit: ' + (b.fit === 'contain' ? 'contain' : 'cover') + '"></video>'
            + '</div>'
            + '<div class="mt-bu-time">'
            + '<button type="button" class="mt-icon-btn mt-bu-play" data-bu-play aria-label="Play the bumper"><i class="bx bx-play"></i></button>'
            + '<div class="mt-bu-track" style="--cut: ' + pct + '"><input type="range" class="form-range" min="0" max="' + d + '" step="0.05" value="' + c + '" data-bu-cut aria-label="When the next scene appears">'
            + '<i class="mt-bu-head" data-bu-head></i></div>'
            + '<span class="mt-bu-clock" data-bu-clock>' + secs(c) + ' / ' + secs(d) + '</span></div>'
            + '<div class="mt-bu-legend"><span><i></i>This scene</span><span class="is-next"><i></i>Next scene</span></div>'
            + '</div><div class="mt-bu-right">'
            + '<div class="mt-bu-cutrow"><span>The next scene appears at <strong data-bu-cutlabel>' + secs(c) + '</strong></span>'
            + '<span class="mt-bu-quick" role="group" aria-label="Quick moments"><button type="button" data-bu-at="0">Start</button><button type="button" data-bu-at="0.5">Middle</button><button type="button" data-bu-at="1">End</button></span></div>'
            + '<div class="mt-bu-hint">Drag the slider to the frame that covers the stage most: the picture shows that moment.</div>'
            + '<div class="mt-bu-fields">'
            + '<label class="mt-bu-field"><span>Name</span><input type="text" class="form-control form-control-sm" maxlength="40" value="' + esc(b.n || '') + '" data-bu-name></label>'
            + '<div class="mt-bu-field"><span>Fill</span><div class="mt-seg" role="group" aria-label="How it fills the stage">'
            + '<button type="button" data-bu-fit="cover" class="' + (b.fit !== 'contain' ? 'active' : '') + '">Fill the stage</button>'
            + '<button type="button" data-bu-fit="contain" class="' + (b.fit === 'contain' ? 'active' : '') + '">Whole video</button></div></div>'
            + '<label class="form-check form-switch mt-bu-switch"><input type="checkbox" class="form-check-input" data-bu-snd' + (b.snd !== 0 ? ' checked' : '') + '><span>Sound</span></label>'
            + '<div class="mt-bu-field mt-bu-vol"' + (b.snd === 0 ? ' hidden' : '') + '><span>Volume</span><input type="range" class="form-range" min="0" max="1" step="0.05" value="' + (b.vol === undefined ? 1 : b.vol) + '" data-bu-vol aria-label="Volume"></div>'
            + '<label class="form-check form-switch mt-bu-switch"><input type="checkbox" class="form-check-input" data-bu-sm' + (b.sm !== 0 ? ' checked' : '') + '><span>Fade it in and out</span></label>'
            + '</div>'
            + '<div class="mt-bu-actions">'
            + (cur && cur.id === b.id ? '<span class="mt-bu-inuse"><i class="bx bx-check-circle"></i> The Bumper transition plays this one</span>' : '<button type="button" class="btn btn-sm btn-outline-light" data-bu-use><i class="bx bx-check"></i>Use this one</button>')
            + '<button type="button" class="btn btn-sm btn-outline-light is-danger" data-bu-del><i class="bx bx-trash"></i>Remove</button></div>'
            + '</div></div>';
        return h;
    }
    function addHtml() {
        let h = '<div class="mt-bu-add">';
        if (BU.list().length || W.back === 'scene') h += '<button type="button" class="mt-bu-back" data-bu-go="' + W.back + '"><i class="bx bx-chevron-left"></i>Back</button>';
        if (!BU.list().length) h += lead();
        if (!canLibrary()) {
            return h + '<div class="mt-pro-note">Only the room’s owner can add a bumper: it comes from their library.</div></div>';
        }
        if (BU.list().length >= BU.MAX) return h + '<div class="mt-pro-note">A room can have ' + BU.MAX + ' bumpers. Remove one to add another.</div></div>';
        h += '<label class="btn btn-sm btn-outline-light w-100 mt-bu-upload"><i class="bx bx-upload"></i>Upload from this computer<input type="file" hidden accept="video/mp4,video/webm,video/quicktime" data-bu-upload></label>'
            + '<div class="mt-bu-hint">A video up to ' + SC.BUMP_MAX + ' seconds. A WebM or MOV with a see-through background lets the scenes show through it.</div>';
        if (W.busy) h += '<div class="mt-pro-note" data-bu-busy><i class="bx bx-loader-alt bx-spin"></i> ' + esc(W.busy) + '</div>';
        if (W.error) h += '<div class="mt-pro-note text-danger">' + esc(W.error) + '</div>';
        const lib = W.lib;
        if (!lib) h += '<div class="mt-pro-note"><i class="bx bx-loader-alt bx-spin"></i> Loading your library…</div>';
        else if (lib.error) h += '<div class="mt-pro-note text-danger">' + esc(lib.error) + '</div>';
        else if (!lib.rows.length) h += '<div class="mt-pro-note">No videos in your library yet: upload one.</div>';
        else {
            h += '<div class="mt-bu-libhead">Your videos</div><div class="mt-pro-media mt-bu-lib">' + lib.rows.map((m) => {
                const long = Number(m.duration) > SC.BUMP_MAX;
                return '<button type="button" data-bu-media="' + esc(m.id) + '" data-name="' + esc(m.name) + '" title="' + esc(m.name + (long ? ': longer than ' + SC.BUMP_MAX + ' seconds' : '')) + '"' + (long ? ' disabled' : '') + '>'
                    + (m.thumb ? '<img src="' + esc(m.thumb) + '" alt="" loading="lazy">' : '<i class="bx bx-movie"></i>')
                    + '<span>' + esc(m.name) + '</span>' + (Number(m.duration) > 0 ? '<small>' + (long ? 'Too long · ' : '') + clock(m.duration) + '</small>' : '') + '</button>';
            }).join('') + '</div>';
        }
        return h + '</div>';
    }
    const clock = (s) => {
        s = Math.round(Number(s) || 0);
        return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    };
    function sceneHtml(scene) {
        const own = scene.tin || '';
        const prefName = W.pref === 'cut' ? 'Cut' : W.pref === 'bump' ? (BU.current() ? 'Bumper “' + (BU.current().n || 'Bumper') + '”' : 'Bumper (none picked yet: a fade)') : 'Fade';
        const opt = (value, icon, label, sub, pic) => '<button type="button" class="mt-bu-choice' + (own === value || (value === '' && !BU.into(scene, W.pref).own) ? ' is-sel' : '') + '" data-bu-tin="' + esc(value) + '">'
            + '<span class="mt-bu-cpic">' + (pic || '<i class="bx ' + icon + '"></i>') + '</span><span class="mt-bu-txt"><strong>' + esc(label) + '</strong>' + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</span></button>';
        let h = '<p class="mt-bu-lead">Every switch into this scene goes this way, whatever the Studio’s transition is set to.</p><div class="mt-bu-choices">'
            + opt('', 'bx-slider-alt', 'The Studio’s transition', 'Now: ' + prefName)
            + opt('cut', 'bx-cut', 'Cut', 'It appears at once')
            + opt('fade', 'bx-adjust', 'Fade', 'It fades in');
        for (const b of BU.list()) h += opt(b.id, '', 'Bumper: ' + (b.n || 'Bumper'), secs(b.d) + ' · the scene changes at ' + secs(b.c), thumbHtml(b, () => refreshThumbs()));
        h += '</div>';
        if (BU.list().length < BU.MAX) h += '<button type="button" class="btn btn-sm btn-outline-light mt-2" data-bu-go="add"><i class="bx bx-plus"></i>Add a bumper</button>';
        return h;
    }
    /** A picture finished: swap it into the window without redrawing it (the preview keeps playing). */
    function refreshThumbs() {
        refreshPanel();
        if (!modal || !modal.classList.contains('show')) return;
        if (W.view !== 'list') return render();
        modal.querySelectorAll('[data-bu-sel]').forEach((btn) => {
            const b = BU.byId(btn.dataset.buSel);
            const url = b && BU.thumb(b);
            const pic = btn.querySelector('.mt-bu-pic');
            if (url && pic && !pic.querySelector('img')) {
                const i = pic.querySelector('i');
                if (i) i.outerHTML = '<img src="' + esc(url) + '" alt="">';
            }
        });
    }

    // the preview: the bumper over "This scene" / "Next scene", so a see-through one shows how it works
    let pv = null; // {v, raf}
    function startPreview(v) {
        const b = BU.byId(W.sel) || BU.current();
        if (!b) return;
        pv = { v, raf: 0 };
        v.muted = b.snd === 0;
        v.volume = clamp(b.vol === undefined ? 1 : Number(b.vol), 0, 1);
        v.addEventListener('loadedmetadata', () => {
            if (pv && pv.v === v) v.currentTime = clamp(Number(b.c) || 0, 0, Math.max(0, (isFinite(v.duration) ? v.duration : b.d) - 0.05));
        }, { once: true });
        const tick = () => {
            if (!pv || pv.v !== v) return;
            paint();
            pv.raf = requestAnimationFrame(tick);
        };
        pv.raf = requestAnimationFrame(tick);
        v.addEventListener('ended', () => paint());
    }
    function stopPreview() {
        if (!pv) return;
        cancelAnimationFrame(pv.raf);
        try {
            pv.v.pause();
        } catch (e) { /* gone */ }
        pv = null;
    }
    /** The time shown, which scene shows under the video, and the Play button. */
    function paint() {
        if (!pv || !modal) return;
        const b = BU.byId(W.sel) || BU.current();
        if (!b) return;
        const v = pv.v, cut = cutValue(b);
        const at = v.currentTime || 0;
        const next = at >= cut - 0.001;
        const under = modal.querySelector('[data-bu-under]');
        if (under) {
            under.classList.toggle('is-next', next);
            const now = under.querySelector('[data-bu-now]');
            if (now) now.textContent = next ? 'Next scene' : 'This scene';
        }
        const clockEl = modal.querySelector('[data-bu-clock]');
        if (clockEl) clockEl.textContent = secs(at) + ' / ' + secs(b.d);
        const play = modal.querySelector('[data-bu-play] i');
        if (play) play.className = 'bx ' + (v.paused ? 'bx-play' : 'bx-pause');
        // where the picture is, on the slider (while it plays)
        const head = modal.querySelector('[data-bu-head]');
        if (head) {
            head.classList.toggle('is-on', !v.paused);
            head.style.left = (b.d > 0 ? clamp(at / b.d, 0, 1) * 100 : 0).toFixed(2) + '%';
        }
    }
    /** The scene change shown: the slider while it moves, else the bumper's own. */
    function cutValue(b) {
        const r = modal && modal.querySelector('[data-bu-cut]');
        return r ? Number(r.value) : Number(b.c) || 0;
    }
    function showCut(c) {
        const b = BU.byId(W.sel);
        if (!b || !modal) return;
        const d = Number(b.d) || 0;
        const r = modal.querySelector('[data-bu-cut]');
        if (r && Number(r.value) !== c) r.value = c;
        const track = modal.querySelector('.mt-bu-track');
        if (track) track.style.setProperty('--cut', (d > 0 ? (c / d) * 100 : 0).toFixed(2) + '%');
        const label = modal.querySelector('[data-bu-cutlabel]');
        if (label) label.textContent = secs(c);
        if (pv) {
            pv.v.pause();
            try {
                pv.v.currentTime = clamp(c, 0, Math.max(0, d - 0.05));
            } catch (e) { /* later */ }
            paint();
        }
    }

    // ------------------------------------------------------------------
    // Adding one: from the library, or uploaded (it goes into the library)
    // ------------------------------------------------------------------

    async function loadLibrary(fresh) {
        if (!canLibrary()) return;
        if (W.lib && !W.lib.error && !fresh) return;
        W.lib = null;
        render();
        try {
            const res = await Studio.get(Studio.routes.library, { per: 48, kind: 'video' });
            W.lib = { rows: (res.data || []).filter((m) => m.status === 'ready' && m.kind === 'video') };
        } catch (e) {
            W.lib = { error: e.message, rows: [] };
        }
        if (W.view === 'add') render();
    }
    /** A video's length in seconds, from its file (NaN when it can't be read). */
    function measure(url) {
        return new Promise((resolve) => {
            const v = document.createElement('video');
            v.preload = 'metadata';
            v.muted = true;
            v.crossOrigin = 'anonymous';
            const finish = (d) => {
                clearTimeout(timer);
                v.removeAttribute('src');
                try {
                    v.load();
                } catch (e) { /* let go */ }
                resolve(d);
            };
            const timer = setTimeout(() => finish(NaN), 15000);
            v.addEventListener('loadedmetadata', () => {
                if (isFinite(v.duration)) return finish(v.duration);
                // a recorded WebM says nothing of its length until the end is asked for
                v.addEventListener('durationchange', () => isFinite(v.duration) && finish(v.duration));
                v.currentTime = 1e7;
            }, { once: true });
            v.addEventListener('error', () => finish(NaN), { once: true });
            v.src = url;
        });
    }
    async function useMedia(mediaId, name) {
        W.busy = 'Adding…';
        W.error = '';
        render();
        try {
            const res = await Studio.get(C.rec.mediaLink, { id: mediaId });
            const link = res.data || {};
            let d = Number(link.durationMs) > 0 ? link.durationMs / 1000 : NaN;
            if (!(d > 0)) d = await measure(link.url);
            if (!(d > 0)) throw new Error('That video’s length could not be read. Try an MP4.');
            if (d > SC.BUMP_MAX + 0.05) throw new Error('That video is ' + clock(d) + ' long. A bumper can be up to ' + SC.BUMP_MAX + ' seconds: pick a shorter one.');
            d = round(Math.min(d, SC.BUMP_MAX));
            const id = Meet.uid('b');
            const bumper = { id, n: String(name || link.name || 'Bumper').replace(/\.[a-z0-9]+$/i, '').slice(0, 40) || 'Bumper', src: link.url, mid: Number(mediaId), d, c: round(d / 2, 20) };
            const sceneId = W.back === 'scene' ? W.scene : null;
            change((sc) => {
                if (sc.bumpers.length >= BU.MAX) return;
                sc.bumpers.push(bumper);
                if (!sc.bump || !sc.bumpers.some((b) => b.id === sc.bump)) sc.bump = id;
                const s = sceneId && (sc.scenes || []).find((x) => x.id === sceneId);
                if (s) s.tin = id;
            }, { undo: !!sceneId });
            W.busy = '';
            W.sel = id;
            W.view = 'list';
            W.scene = null;
            W.back = 'list';
            render();
            BU.ready(bumper, 8000); // load it now, so the first switch with it is smooth
            Meet.toast('success', sceneId ? 'Bumper added. The scene comes in with it now: pick the moment the scene changes.' : 'Bumper added. Pick the moment the scene changes.');
        } catch (e) {
            W.busy = '';
            W.error = e.message;
            render();
        }
    }
    async function upload(file) {
        if (!file) return;
        if (!/^video\//.test(file.type) && !/\.(mp4|webm|mov)$/i.test(file.name)) {
            W.error = 'Pick a video (MP4, WebM or MOV).';
            render();
            return;
        }
        // a long file is refused before it uploads
        const local = URL.createObjectURL(file);
        const d = await measure(local);
        URL.revokeObjectURL(local);
        if (d > SC.BUMP_MAX + 0.05) {
            W.error = 'That video is ' + clock(d) + ' long. A bumper can be up to ' + SC.BUMP_MAX + ' seconds: pick a shorter one.';
            render();
            return;
        }
        W.busy = 'Uploading ' + file.name + '… 0%';
        W.error = '';
        render();
        try {
            const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (pct) => {
                W.busy = 'Uploading ' + file.name + '… ' + Math.round(pct * 100) + '%';
                const el = modal && modal.querySelector('[data-bu-busy]');
                if (el) el.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> ' + esc(W.busy);
            });
            W.lib = null; // it is in the library now
            await useMedia(m.id, file.name);
        } catch (e) {
            W.busy = '';
            W.error = e.message;
            render();
        }
    }

    // ------------------------------------------------------------------
    // Window events
    // ------------------------------------------------------------------

    function onClick(e) {
        const t = e.target;
        const btn = t.closest('button');
        if (!btn || btn.disabled || !modal.contains(btn)) return;
        const d = btn.dataset;
        const b = BU.byId(W.sel);
        if (d.buGo !== undefined) {
            commitNow();
            W.view = d.buGo === 'scene' && W.scene ? 'scene' : d.buGo === 'add' ? 'add' : 'list';
            W.error = '';
            render();
            if (W.view === 'add') loadLibrary();
        } else if (d.buSel !== undefined) {
            commitNow();
            W.sel = d.buSel;
            render();
        } else if (d.buMedia !== undefined) {
            useMedia(d.buMedia, d.name);
        } else if (d.buTin !== undefined && W.scene) {
            const id = W.scene, value = d.buTin;
            change((sc) => {
                const s = (sc.scenes || []).find((x) => x.id === id);
                if (!s) return;
                if (value) s.tin = value;
                else delete s.tin;
            }, { undo: true });
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        } else if (d.buPlay !== undefined && pv) {
            const v = pv.v;
            if (v.paused) {
                if (v.ended || v.currentTime >= (Number(b && b.d) || 0) - 0.06) v.currentTime = 0;
                v.play().catch(() => null);
            } else {
                v.pause();
            }
            paint();
        } else if (d.buAt !== undefined && b) {
            const c = round(clamp(Number(d.buAt) * b.d, 0, b.d), 20);
            showCut(c);
            changeBumper(b.id, (x) => (x.c = c));
        } else if (d.buFit !== undefined && b) {
            const fit = d.buFit === 'contain' ? 'contain' : 'cover';
            changeBumper(b.id, (x) => {
                if (fit === 'contain') x.fit = 'contain';
                else delete x.fit;
            });
            modal.querySelectorAll('[data-bu-fit]').forEach((x) => x.classList.toggle('active', x.dataset.buFit === fit));
            if (pv) pv.v.style.objectFit = fit;
        } else if (d.buUse !== undefined && b) {
            change((sc) => (sc.bump = b.id));
            render();
        } else if (d.buDel !== undefined && b) {
            const id = b.id;
            change((sc) => {
                sc.bumpers = sc.bumpers.filter((x) => x.id !== id);
                for (const s of sc.scenes || []) if (s.tin === id) delete s.tin;
            });
            drop(id);
            const next = BU.current();
            W.sel = next ? next.id : null;
            W.view = next ? 'list' : 'add';
            render();
            if (W.view === 'add') loadLibrary();
            Meet.toast('info', 'Bumper removed. Its video stays in your library.');
        }
    }
    function onInput(e) {
        const el = e.target, b = BU.byId(W.sel);
        if (!b) return;
        if (el.dataset.buCut !== undefined) {
            const c = round(clamp(Number(el.value) || 0, 0, b.d), 20);
            showCut(c);
            changeSoon(b.id, (x) => (x.c = c));
        } else if (el.dataset.buVol !== undefined) {
            const v = round(clamp(Number(el.value), 0, 1));
            changeSoon(b.id, (x) => {
                if (v >= 1) delete x.vol;
                else x.vol = v;
            });
            if (pv) pv.v.volume = v;
        }
    }
    function onChange(e) {
        const el = e.target;
        if (el.dataset.buUpload !== undefined) {
            const file = el.files && el.files[0];
            el.value = '';
            upload(file);
            return;
        }
        const b = BU.byId(W.sel);
        if (!b) return;
        if (el.dataset.buCut !== undefined || el.dataset.buVol !== undefined) {
            commitNow();
        } else if (el.dataset.buName !== undefined) {
            const n = String(el.value || '').trim().slice(0, 40) || 'Bumper';
            changeBumper(b.id, (x) => (x.n = n));
            const card = modal.querySelector('[data-bu-sel="' + CSS.escape(b.id) + '"] strong');
            if (card) card.textContent = n;
        } else if (el.dataset.buSnd !== undefined) {
            const on = el.checked;
            changeBumper(b.id, (x) => {
                if (on) delete x.snd;
                else x.snd = 0;
            });
            const vol = modal.querySelector('.mt-bu-vol');
            if (vol) vol.hidden = !on;
            if (pv) pv.v.muted = !on;
        } else if (el.dataset.buSm !== undefined) {
            const on = el.checked;
            changeBumper(b.id, (x) => {
                if (on) delete x.sm;
                else x.sm = 0;
            });
        }
    }
})();
