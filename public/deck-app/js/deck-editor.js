/*
 * Meetly deck editor: the deck being changed (window.DeckEditor). It keeps the
 * deck, which slide shows and what is selected, undo and redo, the clipboard,
 * and saving (a PUT of the whole document with the version it started from:
 * when another window saved first, the server says so with 409 and nothing is
 * lost). deck-editor-ui.js draws the page and calls these.
 *
 *   E.deck        {id, name, w, h, doc: {v, slides}}         E.cur  the slide shown (index)
 *   E.sel         ids of the selected elements                E.on(name, fn) / E.emit(name, detail)
 *   E.edit(fn, key)   one change: undo keeps the deck as it was before (changes with the same key
 *                     within a moment are one step, like typing or dragging a slider)
 *   events        change {slides?: the list of slides changed, live?: while dragging}, select, slide, status
 */
(function () {
    'use strict';

    const D = window.MeetlyDeck, L = D.library;
    const cfg = window.DECK_EDITOR || {};
    const E = window.DeckEditor = {};
    const clamp = D.clamp;
    const R = Math.round;

    E.cfg = cfg;
    E.limits = Object.assign({ slides: 200, elements: 150, imageBytes: 15 * 1024 * 1024, docBytes: 4000000 }, cfg.limits || {});
    const doc = cfg.doc && Array.isArray(cfg.doc.slides) ? cfg.doc : { v: 1, slides: [] };
    E.deck = { id: cfg.deck.id, name: cfg.deck.name, w: cfg.deck.width, h: cfg.deck.height, doc };
    E.uid = L.uid;
    E.cur = 0;
    E.sel = [];
    E.rev = 1; // goes up with every change (thumbnails and the presenter's still slides are drawn again)

    function fixSlide(s) {
        if (!s || typeof s !== 'object') s = {};
        if (!s.id) s.id = L.uid('s');
        if (!Array.isArray(s.els)) s.els = [];
        if (!s.bg) s.bg = { t: 'color', c: '#ffffff' };
        s.els.forEach((el) => {
            if (!el.id) el.id = L.uid();
        });
        return s;
    }
    doc.slides = doc.slides.map(fixSlide);
    if (!doc.slides.length) doc.slides.push(fixSlide({}));

    // ------------------------------------------------------------------
    // Events
    // ------------------------------------------------------------------

    const handlers = {};
    E.on = (name, fn) => (handlers[name] = handlers[name] || []).push(fn);
    E.emit = (name, detail) => (handlers[name] || []).slice().forEach((fn) => {
        try {
            fn(detail || {});
        } catch (e) {
            if (window.console) console.error(e);
        }
    });

    // ------------------------------------------------------------------
    // What is shown and selected
    // ------------------------------------------------------------------

    E.slides = () => E.deck.doc.slides;
    E.slide = () => E.deck.doc.slides[E.cur];
    E.els = () => E.slide().els;
    E.find = (id) => E.els().find((el) => el.id === id) || null;
    E.selected = () => E.sel.map(E.find).filter(Boolean);
    E.one = () => (E.sel.length === 1 ? E.find(E.sel[0]) : null);

    E.select = function (ids, add) {
        const list = (Array.isArray(ids) ? ids : ids ? [ids] : []).filter((id) => E.find(id));
        if (add) {
            list.forEach((id) => {
                const i = E.sel.indexOf(id);
                if (i >= 0) E.sel.splice(i, 1);
                else E.sel.push(id);
            });
        } else {
            E.sel = list;
        }
        E.emit('select');
    };
    E.go = function (i) {
        const n = clamp(R(i), 0, E.slides().length - 1);
        if (n === E.cur) return;
        E.cur = n;
        E.sel = [];
        E.emit('slide');
        E.emit('select');
    };

    // ------------------------------------------------------------------
    // Changes, undo and redo
    // ------------------------------------------------------------------

    const undo = [], redo = [];
    let lastKey = null, lastAt = 0;
    const snapshot = () => ({ doc: JSON.stringify(E.deck.doc), cur: E.cur, sel: E.sel.slice() });

    /** One change. fn(deck doc, slide) changes it; key: changes with the same key a moment apart are one undo step. */
    E.edit = function (fn, key, detail) {
        const t = performance.now();
        if (!(key && key === lastKey && t - lastAt < 1200)) {
            undo.push(snapshot());
            if (undo.length > 100) undo.shift();
            redo.length = 0;
        }
        lastKey = key || null;
        lastAt = t;
        const out = fn(E.deck.doc, E.slide());
        E.touched(detail);
        return out;
    };
    /** Something changed in place (a drag in progress): draw it again and save it soon. */
    E.touched = function (detail) {
        E.rev++;
        dirty++;
        E.emit('change', detail || {});
        if (!(detail && detail.live)) queueSave();
    };
    /** The next change starts a new undo step. */
    E.cut = () => { lastKey = null; };

    function restore(s) {
        E.deck.doc = JSON.parse(s.doc);
        E.cur = clamp(s.cur, 0, E.deck.doc.slides.length - 1);
        E.sel = s.sel.filter((id) => E.find(id));
        lastKey = null;
        E.touched({ slides: true });
        E.emit('slide');
        E.emit('select');
    }
    E.canUndo = () => undo.length > 0;
    E.canRedo = () => redo.length > 0;
    E.undo = function () {
        if (!undo.length) return;
        redo.push(snapshot());
        restore(undo.pop());
    };
    E.redo = function () {
        if (!redo.length) return;
        undo.push(snapshot());
        restore(redo.pop());
    };

    // ------------------------------------------------------------------
    // Elements
    // ------------------------------------------------------------------

    /** The ink a new element gets on this slide (dark on a light slide, white on a dark one). */
    E.ink = function () {
        return L.styleOf(E.slide(), E.deck.w, E.deck.h).ink;
    };
    /** The heading font the slide already uses, or the deck's. */
    E.headFont = function () {
        for (const s of [E.slide()].concat(E.slides())) {
            const t = (s.els || []).find((el) => el.t === 'text' && el.fw >= 700);
            if (t && t.f) return t.f;
        }
        return 'Plus Jakarta Sans';
    };
    E.u = () => Math.min(E.deck.w, E.deck.h) / 1080;

    /** Makes a text box as tall as its words (unless it was made a fixed height). */
    E.fit = function (el) {
        if (el && el.t === 'text' && el.ah !== 0 && el.fit !== 'shrink') el.h = Math.max(8, Math.ceil(D.textHeight(el)));
        return el;
    };

    /** Puts an element on the slide (in the middle unless it has a place) and selects it. */
    E.add = function (el, opts) {
        const o = opts || {};
        if (E.els().length >= E.limits.elements) {
            E.emit('status', { warn: 'A slide can hold ' + E.limits.elements + ' things. Take some out first.' });
            return null;
        }
        el.id = E.uid();
        if (el.x === undefined) el.x = R((E.deck.w - el.w) / 2);
        if (el.y === undefined) el.y = R((E.deck.h - el.h) / 2);
        if (o.at) {
            el.x = R(o.at[0] - el.w / 2);
            el.y = R(o.at[1] - el.h / 2);
        }
        E.fit(el);
        E.edit((d, s) => s.els.push(el));
        E.select([el.id]);
        return el;
    };

    E.remove = function (ids) {
        const set = new Set(ids || E.sel);
        if (!set.size) return;
        E.edit((d, s) => {
            s.els = s.els.filter((el) => !set.has(el.id));
        });
        E.select([]);
    };

    const copyOf = (el, dx, dy) => Object.assign(JSON.parse(JSON.stringify(el)), { id: E.uid(), x: R(el.x + (dx || 0)), y: R(el.y + (dy || 0)) });

    E.duplicate = function () {
        const els = E.selected();
        if (!els.length) return;
        if (E.els().length + els.length > E.limits.elements) return E.emit('status', { warn: 'This slide is full.' });
        const copies = els.map((el) => copyOf(el, 30 * E.u(), 30 * E.u()));
        E.edit((d, s) => s.els.push(...copies));
        E.select(copies.map((c) => c.id));
    };

    const CLIP = 'meetly:deck-clip';
    E.copy = function () {
        const els = E.selected();
        if (!els.length) return false;
        const data = JSON.stringify({ w: E.deck.w, h: E.deck.h, els });
        E.clip = data;
        try {
            localStorage.setItem(CLIP, data);
        } catch (e) {
            // too big or private mode: this window still has it
        }
        return true;
    };
    E.hasClip = function () {
        try {
            return !!(localStorage.getItem(CLIP) || E.clip);
        } catch (e) {
            return !!E.clip;
        }
    };
    E.paste = function () {
        let data = null;
        try {
            data = JSON.parse(localStorage.getItem(CLIP) || E.clip || 'null');
        } catch (e) {
            data = null;
        }
        if (!data || !Array.isArray(data.els) || !data.els.length) return false;
        const k = data.w && data.w !== E.deck.w ? Math.min(E.deck.w / data.w, E.deck.h / (data.h || E.deck.h)) : 1;
        const same = data.els.every((el) => E.find(el.id));
        const shift = same ? 30 * E.u() : 0;
        const copies = data.els.slice(0, Math.max(0, E.limits.elements - E.els().length)).map((el) => {
            const c = copyOf(el, 0, 0);
            if (k !== 1) {
                ['x', 'y', 'w', 'h'].forEach((key) => (c[key] = R(c[key] * k)));
                if (c.fs) c.fs = R(c.fs * k);
            }
            c.x = clamp(c.x + shift, -c.w + 20, E.deck.w - 20);
            c.y = clamp(c.y + shift, -c.h + 20, E.deck.h - 20);
            return c;
        });
        if (!copies.length) return false;
        E.edit((d, s) => s.els.push(...copies));
        E.select(copies.map((c) => c.id));
        return true;
    };

    /** Brings forward or sends back: front, back, up, down. */
    E.order = function (how) {
        const set = new Set(E.sel);
        if (!set.size) return;
        E.edit((d, s) => {
            const mine = s.els.filter((el) => set.has(el.id)), rest = s.els.filter((el) => !set.has(el.id));
            if (how === 'front') s.els = rest.concat(mine);
            else if (how === 'back') s.els = mine.concat(rest);
            else {
                const list = s.els.slice();
                const step = how === 'up' ? 1 : -1;
                const idx = list.map((el, i) => (set.has(el.id) ? i : -1)).filter((i) => i >= 0);
                (step > 0 ? idx.reverse() : idx).forEach((i) => {
                    const j = i + step;
                    if (j < 0 || j >= list.length || set.has(list[j].id)) return;
                    [list[i], list[j]] = [list[j], list[i]];
                });
                s.els = list;
            }
        });
    };

    /** An element's box on the slide once turned: [x, y, w, h]. */
    E.bounds = function (el) {
        const r = ((Number(el.r) || 0) * Math.PI) / 180;
        if (!r) return [el.x, el.y, el.w, el.h];
        const c = Math.abs(Math.cos(r)), s = Math.abs(Math.sin(r));
        const w = el.w * c + el.h * s, h = el.w * s + el.h * c;
        return [el.x + el.w / 2 - w / 2, el.y + el.h / 2 - h / 2, w, h];
    };
    const unionOf = (els) => {
        const b = els.map(E.bounds);
        const x = Math.min(...b.map((v) => v[0])), y = Math.min(...b.map((v) => v[1]));
        return [x, y, Math.max(...b.map((v) => v[0] + v[2])) - x, Math.max(...b.map((v) => v[1] + v[3])) - y];
    };
    E.unionOf = unionOf;

    /** Lines things up: l, c, r (across), t, m, b (up and down) on the slide, or with each other; h / v spread them evenly. */
    E.align = function (how) {
        const els = E.selected().filter((el) => !el.lock);
        if (!els.length) return;
        const box = els.length > 1 ? unionOf(els) : [0, 0, E.deck.w, E.deck.h];
        E.edit(() => {
            if (how === 'h' || how === 'v') {
                const across = how === 'h';
                const list = els.slice().sort((a, b) => E.bounds(a)[across ? 0 : 1] - E.bounds(b)[across ? 0 : 1]);
                if (list.length < 3) return;
                const total = list.reduce((n, el) => n + E.bounds(el)[across ? 2 : 3], 0);
                const gap = ((across ? box[2] : box[3]) - total) / (list.length - 1);
                let at = across ? box[0] : box[1];
                list.forEach((el) => {
                    const b = E.bounds(el);
                    if (across) el.x = R(el.x + at - b[0]);
                    else el.y = R(el.y + at - b[1]);
                    at += (across ? b[2] : b[3]) + gap;
                });
                return;
            }
            els.forEach((el) => {
                const b = E.bounds(el);
                if (how === 'l') el.x = R(el.x + box[0] - b[0]);
                if (how === 'c') el.x = R(el.x + box[0] + box[2] / 2 - (b[0] + b[2] / 2));
                if (how === 'r') el.x = R(el.x + box[0] + box[2] - (b[0] + b[2]));
                if (how === 't') el.y = R(el.y + box[1] - b[1]);
                if (how === 'm') el.y = R(el.y + box[1] + box[3] / 2 - (b[1] + b[3] / 2));
                if (how === 'b') el.y = R(el.y + box[1] + box[3] - (b[1] + b[3]));
            });
        });
    };

    E.nudge = function (dx, dy) {
        const els = E.selected().filter((el) => !el.lock);
        if (!els.length) return;
        E.edit(() => els.forEach((el) => {
            el.x = R(el.x + dx);
            el.y = R(el.y + dy);
        }), 'nudge');
    };

    /** Sets a value on the selected elements (key may be "fx.sh" style for one level down; undefined removes it). */
    E.set = function (key, value, els) {
        const list = els || E.selected();
        if (!list.length) return;
        E.edit(() => list.forEach((el) => {
            setPath(el, key, value);
            if (el.t === 'text') E.fit(el);
        }), 'set:' + key + ':' + list.map((el) => el.id).join(','));
    };
    function setPath(obj, key, value) {
        const parts = key.split('.');
        let o = obj;
        for (let i = 0; i < parts.length - 1; i++) {
            if (!o[parts[i]] || typeof o[parts[i]] !== 'object') o[parts[i]] = {};
            o = o[parts[i]];
        }
        const last = parts[parts.length - 1];
        if (value === undefined || value === null) delete o[last];
        else o[last] = value;
    }
    E.setPath = setPath;
    E.get = function (el, key) {
        return key.split('.').reduce((o, k) => (o && typeof o === 'object' ? o[k] : undefined), el);
    };

    // ------------------------------------------------------------------
    // Slides
    // ------------------------------------------------------------------

    const full = () => {
        if (E.slides().length >= E.limits.slides) {
            E.emit('status', { warn: 'A deck can have ' + E.limits.slides + ' slides.' });
            return true;
        }
        return false;
    };

    /** A slide after the one shown (an empty one in the same background, unless one is given). */
    E.addSlide = function (slide, at) {
        if (full()) return;
        const s = fixSlide(slide || { bg: JSON.parse(JSON.stringify(E.slide().bg || { t: 'color', c: '#ffffff' })), tr: E.slide().tr ? Object.assign({}, E.slide().tr) : undefined, els: [] });
        s.id = L.uid('s');
        const i = at === undefined ? E.cur + 1 : at;
        E.edit((d) => d.slides.splice(i, 0, s), null, { slides: true });
        E.cur = i;
        E.sel = [];
        E.emit('slide');
        E.emit('select');
        return s;
    };
    E.dupSlide = function (i) {
        if (full()) return;
        const src = E.slides()[i === undefined ? E.cur : i];
        const s = JSON.parse(JSON.stringify(src));
        s.id = L.uid('s');
        s.els.forEach((el) => (el.id = E.uid()));
        E.addSlide(s, (i === undefined ? E.cur : i) + 1);
    };
    E.delSlide = function (i) {
        const n = i === undefined ? E.cur : i;
        if (E.slides().length <= 1) {
            E.edit((d) => {
                d.slides[0] = fixSlide({ bg: d.slides[0].bg, els: [] });
            }, null, { slides: true });
        } else {
            E.edit((d) => d.slides.splice(n, 1), null, { slides: true });
        }
        E.cur = clamp(E.cur > n ? E.cur - 1 : E.cur, 0, E.slides().length - 1);
        E.sel = [];
        E.emit('slide');
        E.emit('select');
    };
    E.moveSlide = function (from, to) {
        const n = E.slides().length;
        to = clamp(to, 0, n - 1);
        if (from === to) return;
        const showing = E.slides()[E.cur];
        E.edit((d) => {
            const [s] = d.slides.splice(from, 1);
            d.slides.splice(to, 0, s);
        }, null, { slides: true });
        E.cur = E.slides().indexOf(showing);
        E.emit('slide');
    };

    /** A ready-made layout's elements, in the colours of the slide they go on: a new slide, or this one's. */
    E.useLayout = function (layout, replace) {
        const slide = E.slide();
        const els = layout.make(L.styleOf(slide, E.deck.w, E.deck.h));
        if (replace) {
            E.edit((d, s) => {
                s.els = els;
            }, null, { slides: true });
            E.select([]);
            return;
        }
        E.addSlide({ bg: JSON.parse(JSON.stringify(slide.bg)), tr: slide.tr ? Object.assign({}, slide.tr) : undefined, els });
    };
    /** A ready-made slide (its own background and look). */
    E.useTemplate = function (tpl, replace) {
        const s = tpl.make();
        if (replace) {
            const notes = E.slide().notes;
            E.edit((d) => {
                s.id = d.slides[E.cur].id;
                if (notes) s.notes = notes;
                d.slides[E.cur] = fixSlide(s);
            }, null, { slides: true });
            E.select([]);
            return;
        }
        E.addSlide(s);
    };

    E.setBg = function (bg, all) {
        E.edit((d, s) => {
            (all ? d.slides : [s]).forEach((x) => (x.bg = JSON.parse(JSON.stringify(bg))));
        }, all ? null : 'bg', { slides: !!all });
    };
    E.setTransition = function (tr, all) {
        E.edit((d, s) => {
            (all ? d.slides : [s]).forEach((x) => {
                if (!tr || tr.t === 'none') delete x.tr;
                else x.tr = Object.assign({}, tr);
            });
        }, all ? null : 'tr');
    };

    // ------------------------------------------------------------------
    // Pictures
    // ------------------------------------------------------------------

    const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    /** Sends a picture or GIF to the library: {src, width, height, gif}. */
    E.upload = function (file, onProgress) {
        return new Promise((resolve, reject) => {
            if (!file || TYPES.indexOf(file.type) < 0) return reject(new Error('Use a JPG, PNG, WebP or GIF picture.'));
            if (file.size > E.limits.imageBytes) return reject(new Error('That picture is too big: the most is ' + R(E.limits.imageBytes / 1048576) + ' MB.'));
            const form = new FormData();
            form.append('file', file, file.name || 'picture');
            const x = new XMLHttpRequest();
            x.open('POST', cfg.routes.image);
            x.setRequestHeader('Accept', 'application/json');
            x.setRequestHeader('X-CSRF-TOKEN', csrf());
            x.upload.onprogress = (e) => onProgress && e.lengthComputable && onProgress(e.loaded / e.total);
            x.onload = () => {
                let j = null;
                try {
                    j = JSON.parse(x.responseText);
                } catch (e) {
                    j = null;
                }
                if (x.status >= 200 && x.status < 300 && j && j.success !== false) return resolve(j.data);
                reject(new Error((j && j.message) || (x.status === 419 ? 'Your sign-in ran out. Reload the page.' : 'The picture did not upload. Try again.')));
            };
            x.onerror = () => reject(new Error('No connection. Check the internet and try again.'));
            x.send(form);
        });
    };

    /** A picture element for an uploaded picture, sized to sit well on the slide (at: a point to put it). */
    E.addPicture = function (info, at) {
        const W = E.deck.w, H = E.deck.h;
        const iw = info.width || 800, ih = info.height || 600;
        const k = Math.min((W * 0.6) / iw, (H * 0.6) / ih, 1.5);
        const el = { t: 'img', src: info.src, w: R(iw * k), h: R(ih * k), fit: 'cover', rad: 0 };
        if (info.gif) el.gif = 1;
        D.preload(info.src);
        return E.add(el, { at });
    };
    /** Puts a picture into an element that had only its place (keeps the place's size). */
    E.fillPicture = function (el, info) {
        E.edit(() => {
            el.src = info.src;
            if (info.gif) el.gif = 1;
            else delete el.gif;
        });
        D.preload(info.src);
    };

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    let dirty = 0, savedAt = 0, saving = false, timer = 0, again = false;
    E.version = cfg.deck.version;
    E.state = 'saved';
    E.message = '';
    const setState = (s, msg) => {
        E.state = s;
        E.message = msg || '';
        E.emit('status');
    };
    function queueSave(ms) {
        if (E.state === 'conflict') return;
        clearTimeout(timer);
        if (E.state !== 'saving') setState('dirty');
        timer = setTimeout(E.save, ms === undefined ? 1200 : ms);
    }
    E.unsaved = () => dirty !== savedAt || saving;

    async function send(method, url, body, keepalive) {
        const res = await fetch(url, {
            method,
            keepalive: !!keepalive,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => null);
        return { res, data };
    }

    E.save = async function () {
        clearTimeout(timer);
        if (E.state === 'conflict') return;
        if (saving) {
            again = true;
            return;
        }
        if (dirty === savedAt) {
            setState('saved');
            return;
        }
        const body = JSON.stringify({ doc: E.deck.doc, version: E.version });
        if (body.length > E.limits.docBytes) {
            setState('error', 'This deck is too big to save. Take out some slides.');
            return;
        }
        saving = true;
        const upTo = dirty;
        setState('saving');
        try {
            const { res, data } = await send('PUT', cfg.routes.save, { doc: E.deck.doc, version: E.version });
            if (res.status === 409) {
                E.serverVersion = data && data.version;
                setState('conflict', (data && data.message) || 'This deck was changed in another window.');
                return;
            }
            if (!res.ok || !data || data.success === false) {
                setState('error', (data && data.message) || (res.status === 419 ? 'Your sign-in ran out. Reload the page.' : 'Not saved. Trying again…'));
                if (res.status >= 500 || res.status === 429) timer = setTimeout(E.save, 6000);
                return;
            }
            E.version = data.data.version;
            savedAt = upTo;
            setState(dirty === savedAt ? 'saved' : 'dirty');
        } catch (e) {
            setState('error', 'No connection. Saving when it is back…');
            timer = setTimeout(E.save, 5000);
        } finally {
            saving = false;
            if (again || (dirty !== savedAt && E.state === 'dirty')) {
                again = false;
                queueSave(400);
            }
        }
    };
    /** After a 409: save this window's deck over the other one. */
    E.keepMine = function () {
        if (E.serverVersion) E.version = E.serverVersion;
        setState('dirty');
        E.save();
    };

    E.rename = async function (name) {
        const clean = String(name || '').trim().slice(0, 120);
        if (!clean || clean === E.deck.name) return E.deck.name;
        // a save of the slides goes first: both move the deck's version on
        for (let i = 0; saving && i < 100; i++) await new Promise((r) => setTimeout(r, 100));
        const before = E.version;
        try {
            const { res, data } = await send('PUT', cfg.routes.save, { name: clean });
            if (!res.ok || !data || data.success === false) throw new Error((data && data.message) || 'The name was not saved.');
            E.deck.name = data.data.name;
            // only this rename moved the version on (another window's save is still found when this one saves)
            if (data.data.version === before + 1) E.version = data.data.version;
            document.title = E.deck.name + ' · Decks · LemonJuice.io';
            return E.deck.name;
        } catch (e) {
            E.emit('status', { warn: e.message });
            return E.deck.name;
        }
    };

    // the last changes, as the page closes
    window.addEventListener('pagehide', () => {
        if (dirty !== savedAt && !saving && E.state !== 'conflict') {
            send('PUT', cfg.routes.save, { doc: E.deck.doc, version: E.version }, true).catch(() => null);
        }
    });
    window.addEventListener('beforeunload', (e) => {
        if (E.unsaved() && E.state !== 'conflict') {
            e.preventDefault();
            e.returnValue = '';
        }
    });
})();
