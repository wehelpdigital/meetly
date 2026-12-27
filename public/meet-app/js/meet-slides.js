/*
 * Meetly meeting room: presentations (window.Meet.slides). A host puts a deck
 * on the stage and every browser draws the current slide itself with PDF.js,
 * so everyone sees it sharp and the recording has it too. A deck is a PDF:
 * PowerPoint and Keynote export one, and a Google Slides link is fetched as
 * one by the server (MeetSlidesController). Decks live in the owner's library.
 *
 * Two ways onto the stage:
 *
 *   a Studio source   item {id, t: 'slides', x, y, w, h, src: 12-hour link, mid: library id,
 *                     dn: the deck's name, pg: the slide (1 = first), np: how many, fit?, rad?, op?, ...}
 *                     each scene keeps its own deck and slide, so switching scenes switches decks
 *   the room's media  scene.media[] {id, kind: 'slides', url, mid, name, pg, np, startedAt, onStage: true}
 *                     shown by the layouts like a shared screen (meet-media.js gives it a canvas; this fills it)
 *
 * Hosts change slides with the bar over the stage, or with the arrow keys and
 * Page Up / Page Down; a change reaches everyone as a scene edit. Only the
 * room's owner opens decks (they come from their library); co-hosts can turn
 * the pages. SC.renewLinks renews the links (mid + src / url) like a picture's.
 *
 * PDF.js (pdfjs-dist, legacy build, Apache-2.0) is in ../vendor/pdfjs and
 * loads only once a deck is on the stage.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    const SC = Meet && Meet.scenes;
    if (!S || !SC) return;
    const C = Meet.C;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const round = SC.round;
    const $ = (id) => document.getElementById(id);

    const SL = Meet.slides = {};
    const PDFJS = '6.5.438';
    const VENDOR = new URL('../vendor/pdfjs/', (document.currentScript && document.currentScript.src) || location.href).href;
    const MAX_BYTES = 100 * 1024 * 1024; // as the server's MeetSlides::MAX_BYTES
    const FADE = 220; // ms: one slide into the next
    const EXPORT_HELP = 'PowerPoint: File › Export › PDF. Keynote: File › Export To › PDF. Google Slides: paste its link.';

    /** The owner opens decks: they come from (and go into) their library. */
    const canOpen = () => !!(C.ticket && window.Studio && Studio.routes && Studio.routes.library && C.rec && C.rec.mediaLink);
    const presenter = () => Meet.isHost() && !!Meet.me && Meet.me.status === 'in';

    // ------------------------------------------------------------------
    // PDF.js and the decks
    // ------------------------------------------------------------------

    let pdfjs = null;
    function lib() {
        if (!pdfjs) {
            pdfjs = import(VENDOR + 'pdf.min.js?v=' + PDFJS).then((mod) => {
                const L = mod && mod.getDocument ? mod : window.pdfjsLib;
                if (!L || !L.getDocument) throw new Error('PDF.js is missing');
                L.GlobalWorkerOptions.workerSrc = VENDOR + 'pdf.worker.min.js?v=' + PDFJS;
                return L;
            }).catch((e) => {
                pdfjs = null;
                console.warn('Meet: PDF.js did not load', e);
                throw new Error('The slides viewer did not load. Reload the page and try again.');
            });
        }
        return pdfjs;
    }
    /** An error people can act on. */
    function friendly(e) {
        const name = (e && e.name) || '';
        if (name === 'PasswordException') return new Error('This PDF is locked with a password. Save a copy without one and upload that.');
        if (name === 'InvalidPDFException' || name === 'FormatError') return new Error('This file could not be read as a PDF. Export it again and upload that. ' + EXPORT_HELP);
        return e instanceof Error ? e : new Error(String(e));
    }

    // deck: {key, url, doc, n: pages, aspect: page 1's width / height, err, used, renders: Map, p: opening}
    const docs = new Map(); // 'm' + library id (else the link without its signature) -> deck
    const refUrl = (ref) => String((ref && (ref.src || ref.url)) || '');
    const keyOf = (ref) => (ref.mid ? 'm' + ref.mid : refUrl(ref).split('?')[0]);
    /** The deck an item or media entry shows (opened on first use; a renewed link keeps it). */
    function deckFor(ref) {
        const url = refUrl(ref);
        if (!url) return null;
        const key = keyOf(ref);
        let d = docs.get(key);
        if (!d) {
            d = { key, url, doc: null, n: 0, aspect: 0, err: null, used: 0, renders: new Map(), p: null };
            docs.set(key, d);
        }
        if (!d.doc && !d.p && (!d.err || d.url !== url)) {
            d.url = url;
            d.err = null;
            d.p = open(d);
        }
        if (!d.url) d.url = url;
        d.used = performance.now();
        return d;
    }
    async function open(d) {
        try {
            const L = await lib();
            const blob = await Studio.fetchBlob(d.url);
            const doc = await L.getDocument({ data: new Uint8Array(await blob.arrayBuffer()) }).promise;
            await adopt(d, doc);
        } catch (e) {
            d.err = friendly(e);
            console.warn('Meet: a deck could not be opened', e);
        } finally {
            d.p = null;
        }
        return d;
    }
    async function adopt(d, doc) {
        const first = await doc.getPage(1);
        const vp = first.getViewport({ scale: 1 });
        d.doc = doc;
        d.n = doc.numPages;
        d.aspect = vp.width / vp.height;
        Meet.emit('slides-deck', d.key);
    }
    /** Resolves with the opened deck (again: a failed one is tried once more). */
    async function whenOpen(ref) {
        const d = deckFor(ref);
        if (!d) throw new Error('This deck has no link.');
        if (d.err && !d.p) {
            d.err = null;
            d.p = open(d);
        }
        if (d.p) await d.p;
        if (!d.doc) throw d.err || new Error('The deck could not be opened.');
        return d;
    }

    // ------------------------------------------------------------------
    // Slides drawn into canvases, one at a time (the slide wanted now first)
    // ------------------------------------------------------------------

    const queue = [];
    let rendering = false;
    /** Slide pg of deck d fitted into w x h pixels: {cv} once drawn (cv null until then). prio 0 comes first. */
    function render(d, pg, w, h, prio) {
        w = clamp(Math.round(w), 16, 4096);
        h = clamp(Math.round(h), 16, 4096);
        const key = pg + '@' + w + 'x' + h;
        const now = performance.now();
        let r = d.renders.get(key);
        if (!r) {
            r = { d, pg, w, h, key, cv: null, state: 'wait', prio, used: now };
            d.renders.set(key, r);
            queue.push(r);
            setTimeout(pump, 0);
        }
        r.used = now;
        if (r.state === 'wait' && prio < r.prio) r.prio = prio;
        return r;
    }
    async function pump() {
        if (rendering || !queue.length) return;
        queue.sort((a, b) => a.prio - b.prio || b.used - a.used);
        const r = queue.shift();
        if (r.d.renders.get(r.key) !== r || !r.d.doc) {
            setTimeout(pump, 0); // let go of meanwhile
            return;
        }
        rendering = true;
        r.state = 'busy';
        try {
            const page = await r.d.doc.getPage(r.pg);
            const base = page.getViewport({ scale: 1 });
            const vp = page.getViewport({ scale: Math.min(r.w / base.width, r.h / base.height) });
            const cv = document.createElement('canvas');
            cv.width = Math.max(1, Math.floor(vp.width));
            cv.height = Math.max(1, Math.floor(vp.height));
            await page.render({ canvas: cv, canvasContext: cv.getContext('2d'), viewport: vp }).promise;
            r.cv = cv;
            r.state = 'ok';
        } catch (e) {
            r.state = 'err';
            if (!r.d.warned) console.warn('Meet: a slide could not be drawn', e);
            r.d.warned = true;
        } finally {
            rendering = false;
        }
        setTimeout(pump, 0);
    }

    // where a deck shows (an item, a media entry, the expanded view): the slide shown, fading into the next
    const shows = new Map();
    function show(where, r, now) {
        let s = shows.get(where);
        if (!s) shows.set(where, (s = { cv: null, prev: null, at: 0, seen: now }));
        s.seen = now;
        if (r && r.cv && r.cv !== s.cv) {
            s.prev = s.cv;
            s.cv = r.cv;
            s.at = now;
        }
        const k = s.prev ? clamp((now - s.at) / FADE, 0, 1) : 1;
        if (k >= 1) s.prev = null;
        return { cv: s.cv, prev: s.prev, k };
    }
    function pageOf(ref, d) {
        const n = (d && d.n) || Number(ref.np) || 9999;
        return clamp(Math.round(Number(ref.pg) || 1), 1, n);
    }
    /** What ref shows now in a w x h space ({cv, prev, k} or null); the slides next to it are made ready. */
    function slideFor(ref, w, h, where, now) {
        const d = deckFor(ref);
        if (!d) return null;
        if (d.err) {
            shows.delete(where);
            return null;
        }
        if (!d.doc) return show(where, null, now); // the slide shown before stays while the new deck opens
        const pg = pageOf(ref, d);
        const r = render(d, pg, w, h, 0);
        if (r.cv) {
            if (pg < d.n) render(d, pg + 1, w, h, 1);
            if (pg > 1) render(d, pg - 1, w, h, 2);
        }
        return show(where, r, now);
    }
    SL.containRect = function (cv, x, y, w, h) {
        const s = Math.min(w / cv.width, h / cv.height);
        return [x + (w - cv.width * s) / 2, y + (h - cv.height * s) / 2, cv.width * s, cv.height * s];
    };
    /** A shown slide into a box (the one before under it while it fades in); returns where the slide is. */
    function paint(g, sh, box, fit) {
        const one = (cv, a) => {
            if (!cv || a <= 0) return;
            g.save();
            g.globalAlpha *= a;
            if (fit === 'cover') {
                S.drawFit(g, cv, box[0], box[1], box[2], box[3], 'cover');
            } else {
                const r = SL.containRect(cv, box[0], box[1], box[2], box[3]);
                g.drawImage(cv, r[0], r[1], r[2], r[3]);
            }
            g.restore();
        };
        if (sh.prev) one(sh.prev, 1);
        one(sh.cv, sh.prev ? sh.k : 1);
        return fit === 'cover' ? box.slice() : SL.containRect(sh.cv, box[0], box[1], box[2], box[3]);
    }
    SL.paint = paint;

    // decks and slides nobody looked at for a while are let go
    setInterval(() => {
        const now = performance.now();
        for (const [where, s] of shows) if (now - s.seen > 10000) shows.delete(where);
        for (const [key, d] of docs) {
            if (!d.p && now - d.used > 120000) {
                if (d.doc) d.doc.destroy().catch(() => null);
                docs.delete(key);
                continue;
            }
            for (const [k, r] of d.renders) if (r.state !== 'busy' && now - r.used > 20000) d.renders.delete(k);
        }
    }, 5000);

    // ------------------------------------------------------------------
    // The Studio source
    // ------------------------------------------------------------------

    function drawItem(g, it, box, ctx) {
        const sh = slideFor(it, S.W, S.H, ctx.prefix + it.id, ctx.now);
        if (!sh || !sh.cv) {
            ctx.f.missing.add(it.id);
            return;
        }
        const fit = it.fit === 'cover' ? 'cover' : 'contain';
        const rect = fit === 'cover' ? box.slice() : SL.containRect(sh.cv, box[0], box[1], box[2], box[3]);
        const rad = it.rad ? Math.min(rect[2], rect[3]) * clamp(Number(it.rad), 0, 0.5) : 0;
        if (rad) {
            g.save();
            S.rr(g, rect[0], rect[1], rect[2], rect[3], rad);
            g.clip();
        }
        paint(g, sh, box, fit);
        if (rad) g.restore();
        SC.noteDrawn(ctx.f, { key: 'slides:' + it.id, kind: 'slides', name: it.dn || 'Slides' }, rect);
    }

    function propsOf(it, H) {
        const d = it.src ? deckFor(it) : null;
        const n = (d && d.n) || Number(it.np) || 0;
        const pg = pageOf(it, d);
        return '<div class="mt-pro-sub">Deck</div><div class="mt-sl-deck"><i class="bx bxs-file-pdf"></i><span>' + esc(it.dn || 'No deck yet') + '</span></div>'
            + '<div class="mt-pro-row mt-pro-quick mt-sl-flip"><button type="button" data-pro="sl-prev"' + (pg <= 1 ? ' disabled' : '') + ' title="Previous slide"><i class="bx bx-chevron-left"></i>Previous</button>'
            + '<span>Slide ' + pg + (n ? ' of ' + n : '') + '</span>'
            + '<button type="button" data-pro="sl-next"' + (n && pg >= n ? ' disabled' : '') + ' title="Next slide">Next<i class="bx bx-chevron-right"></i></button></div>'
            + H.num('pg', 'Go to slide', pg, 1, n || undefined)
            + H.select('fit', 'Fit', it.fit === 'cover' ? 'cover' : 'contain', [['contain', 'Show all of it'], ['cover', 'Fill the box (crop the edges)']])
            + H.range('rad', 'Rounded corners', Math.round((Number(it.rad) || 0) * 100), 0, 50, '%')
            + '<div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="sl-shape">Match its shape</button>'
            + (canOpen() ? '<button type="button" data-pro="sl-replace">Replace the deck</button>' : '')
            + '<button type="button" data-pro="sl-expand">Expand (only you)</button></div>'
            + '<div class="mt-pro-note">Each scene keeps its own deck and slide. While this scene is live, hosts change slides with the bar over the stage or the arrow keys (Page Up / Page Down too).</div>';
    }
    function actionOf(a, it, b, ST) {
        if (a === 'sl-prev' || a === 'sl-next') {
            flip({ kind: 'item', id: it.id }, a === 'sl-next' ? 1 : -1);
            ST.renderProps();
        } else if (a === 'sl-replace') {
            SL.choose('replace', it.id);
        } else if (a === 'sl-expand') {
            if (Meet.expand) Meet.expand.open('slides:' + it.id, { anyScene: true });
        } else if (a === 'sl-shape') {
            const d = it.src ? deckFor(it) : null;
            if (!d || !d.doc) {
                Meet.toast('info', 'The deck is still opening. Try again in a moment.');
                return;
            }
            ST.pushUndo();
            ST.mutate(it.id, (x) => {
                x.h = round(x.w * (S.W / S.H) / d.aspect);
            }, true);
            ST.renderProps();
        }
    }

    SC.register('slides', {
        label: 'Slides',
        icon: 'bx-slideshow',
        add: canOpen(),
        waiting: 'opening the deck',
        defaults: () => ({ x: 0.14, y: 0.1, w: 0.72, h: 0.72, pg: 1, fit: 'contain' }),
        draw: drawItem,
        onAdd: () => SL.choose('item'),
        props: propsOf,
        setField(it, key, raw) {
            if (key !== 'pg') return;
            const n = Number(raw);
            if (isFinite(n) && n >= 1) it.pg = clamp(Math.round(n), 1, Number(it.np) || 9999);
        },
        action: actionOf,
    });
    Meet.on('slides-deck', () => {
        if (Meet.studio && Meet.studio.renderProps) Meet.studio.renderProps();
    });

    // ------------------------------------------------------------------
    // The room's media (meet-media.js): its canvas gets the slide
    // ------------------------------------------------------------------

    function paintMedia(now) {
        for (const [id, e] of Meet.mediaEls) {
            if (e.kind !== 'slides' || !e.m) continue;
            const sh = slideFor(e.m, S.W, S.H, 'media:' + id, now);
            if (!sh || !sh.cv) continue;
            const k = sh.prev ? sh.k : 1;
            if (e.painted === sh.cv && e.paintedK === k) continue;
            const cv = e.el;
            if (cv.width !== sh.cv.width || cv.height !== sh.cv.height) {
                cv.width = sh.cv.width;
                cv.height = sh.cv.height;
            }
            const g = cv.getContext('2d');
            g.clearRect(0, 0, cv.width, cv.height);
            paint(g, sh, [0, 0, cv.width, cv.height], 'contain');
            e.painted = sh.cv;
            e.paintedK = k;
        }
    }

    /** A row for the Studio's "Screens & media" list (meet-ui.js renderMediaList). */
    SL.mediaRow = function (m) {
        const n = Number(m.np) || 0, pg = Math.max(1, Math.round(Number(m.pg) || 1));
        const id = esc(m.id);
        return '<div class="mt-result"><i class="bx bx-slideshow mt-rico"></i><div class="mt-rtext"><strong>' + esc(m.name || 'Slides') + '</strong><small>Slides · ' + pg + (n ? ' of ' + n : '') + '</small></div>'
            + '<button class="mt-icon-btn" type="button" data-sl-media="prev" data-id="' + id + '" title="Previous slide"' + (pg <= 1 ? ' disabled' : '') + '><i class="bx bx-chevron-left"></i></button>'
            + '<button class="mt-icon-btn" type="button" data-sl-media="next" data-id="' + id + '" title="Next slide"' + (n && pg >= n ? ' disabled' : '') + '><i class="bx bx-chevron-right"></i></button>'
            + '<button class="mt-icon-btn" type="button" data-mctl="remove" data-id="' + id + '" title="Remove"><i class="bx bx-trash"></i></button></div>';
    };

    // ------------------------------------------------------------------
    // Which deck the presenter changes, and changing it
    // ------------------------------------------------------------------

    /** The item or media entry a target points to now (target: {kind: 'item'|'media', id, look?}). */
    function refOf(t) {
        if (!t) return null;
        if (t.kind === 'item') {
            for (const s of SC.list(S.scene)) for (const it of s.items || []) if (it.id === t.id && it.t === 'slides') return it;
            return null;
        }
        const list = (t.look && Meet.lookView ? Meet.lookView().media : S.scene.media) || [];
        return list.find((m) => m.id === t.id && m.kind === 'slides') || null;
    }
    /** The deck on air: the picked slides source of the live scene, else its top one, else the room's slides media. */
    function onAir() {
        const sc = S.scene;
        if (SC.has(sc)) {
            const live = SC.live(sc);
            const items = ((live && live.items) || []).filter((it) => it.t === 'slides' && !it.hide && it.src);
            if (items.length) {
                const ST = Meet.studio;
                const it = (ST && ST.sel && items.find((x) => x.id === ST.sel)) || items[items.length - 1];
                return { kind: 'item', id: it.id, key: 'slides:' + it.id };
            }
        }
        const list = (sc.media || []).filter((m) => m.kind === 'slides' && m.onStage !== false);
        const m = list[list.length - 1];
        return m ? { kind: 'media', id: m.id, key: 'media:' + m.id } : null;
    }
    /** What the keys change: the deck in the expanded view, else the one on air. */
    function target() {
        const x = Meet.expand && Meet.expand.current ? Meet.expand.current() : null;
        if (x && x.slides) return x.slides.target;
        return onAir();
    }
    SL.onAir = onAir;
    /** To slide (current + delta) of target t, for everyone. */
    function flip(t, delta) {
        if (!Meet.isHost()) return;
        const ref = refOf(t);
        if (!ref) return;
        const d = ref.src || ref.url ? deckFor(ref) : null;
        const n = (d && d.n) || Number(ref.np) || 0;
        const cur = pageOf(ref, d);
        const pg = n ? clamp(cur + delta, 1, n) : Math.max(1, cur + delta);
        if (pg === cur) return;
        const set = (x) => {
            x.pg = pg;
            if (n) x.np = n;
        };
        if (t.kind === 'item') {
            Meet.editScene((sc) => {
                for (const s of sc.scenes || []) for (const it of s.items || []) if (it.id === t.id) set(it);
            });
        } else {
            const edit = (sc) => {
                const m = (sc.media || []).find((x) => x.id === t.id);
                if (m) set(m);
            };
            if (t.look) Meet.editLook(edit);
            else Meet.editScene(edit);
        }
        uiAt = 0;
    }
    SL.flip = flip;
    /**
     * Off the stage: a media entry goes, and so does a scene's source put on with Present (pr);
     * one placed in the Studio is hidden (Studio shows it again).
     */
    function stop(t) {
        if (t.kind === 'media') {
            Meet.editScene((sc) => {
                sc.media = (sc.media || []).filter((m) => m.id !== t.id);
            });
            return;
        }
        const ref = refOf(t);
        if (ref && ref.pr) {
            Meet.editScene((sc) => {
                for (const s of sc.scenes || []) s.items = (s.items || []).filter((it) => it.id !== t.id);
            });
            return;
        }
        Meet.editScene((sc) => {
            for (const s of sc.scenes || []) for (const it of s.items || []) if (it.id === t.id) it.hide = 1;
        });
        Meet.toast('info', 'The slides are hidden in this scene. Show them again in Studio › Sources & layers.');
    }
    SL.stop = stop;
    /** Everything the live stage shows now of slides: the live scene's slides sources, then the room's slides media. */
    function onStage() {
        const sc = S.scene;
        const out = [];
        const live = SC.has(sc) ? SC.live(sc) : null;
        for (const it of (live && live.items) || []) if (it.t === 'slides' && !it.hide && it.src) out.push({ kind: 'item', id: it.id, ref: it });
        for (const m of sc.media || []) if (m.kind === 'slides' && m.onStage !== false) out.push({ kind: 'media', id: m.id, ref: m });
        return out;
    }

    /**
     * For the expanded view (meet-expand.js): key 'slides:<item id>' or
     * 'media:<media id>'. opts.anyScene: an item of a scene not on air too.
     */
    SL.view = function (key, opts) {
        key = String(key || '');
        let t = null;
        if (key.indexOf('slides:') === 0) t = { kind: 'item', id: key.slice(7) };
        else if (key.indexOf('media:') === 0) t = { kind: 'media', id: key.slice(6) };
        if (!t || !refOf(t)) return null;
        const anyScene = !!(opts && opts.anyScene);
        const onStage = () => {
            const ref = refOf(t);
            if (!ref) return false;
            if (t.kind === 'media' || anyScene || !SC.has(S.scene)) return true;
            const live = SC.live(S.scene);
            return !ref.hide && !!live && (live.items || []).some((it) => it.id === t.id);
        };
        return {
            target: t,
            alive: onStage,
            name: () => {
                const ref = refOf(t);
                return (ref && (ref.dn || ref.name)) || 'Slides';
            },
            /** {cv, prev, k} for a w x h view (device pixels), or null while it opens. */
            frame(w, h, now) {
                const ref = refOf(t);
                if (!ref) return null;
                const q = (v) => Math.ceil(v / 128) * 128; // a few sizes, not one per pixel of a resize
                return slideFor(ref, q(w), q(h), 'x|' + key, now);
            },
            pos() {
                const ref = refOf(t);
                if (!ref) return '';
                const d = deckFor(ref);
                const n = (d && d.n) || Number(ref.np) || 0;
                return 'Slide ' + pageOf(ref, d) + (n ? ' of ' + n : '');
            },
            canFlip: () => presenter(),
            flip: (delta) => flip(t, delta),
        };
    };

    // ------------------------------------------------------------------
    // The presenter's bar over the stage, and the keys
    // ------------------------------------------------------------------

    let bar = null, uiAt = 0;
    function ensureBar() {
        if (bar) return bar;
        const box = $('mtStageBox');
        if (!box) return null;
        bar = document.createElement('div');
        bar.className = 'mt-present-bar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Slides');
        bar.hidden = true;
        bar.innerHTML = '<button type="button" data-pb="prev" title="Previous slide (←)" aria-label="Previous slide"><i class="bx bx-chevron-left"></i></button>'
            + '<span class="mt-pb-pos" aria-live="polite"></span>'
            + '<button type="button" data-pb="next" title="Next slide (→)" aria-label="Next slide"><i class="bx bx-chevron-right"></i></button>'
            + '<i class="mt-pb-sep" aria-hidden="true"></i>'
            + '<button type="button" data-pb="expand" title="Expand (only you see it)" aria-label="Expand the slides"><i class="bx bx-expand"></i></button>'
            + '<button type="button" data-pb="close" title="Take the slides off the stage" aria-label="Take the slides off the stage"><i class="bx bx-x"></i></button>';
        box.appendChild(bar);
        bar.addEventListener('click', (e) => {
            e.stopPropagation();
            const b = e.target.closest('[data-pb]');
            const t = onAir();
            if (!b || !t) return;
            const a = b.dataset.pb;
            if (a === 'prev' || a === 'next') flip(t, a === 'next' ? 1 : -1);
            else if (a === 'expand' && Meet.expand) Meet.expand.open(t.key);
            else if (a === 'close') stop(t);
            renderBar();
        });
        return bar;
    }
    function renderBar() {
        uiAt = performance.now();
        const air = onAir();
        const btn = $('mtPresentBtn');
        if (btn) btn.classList.toggle('mt-on', !!air || !!(Meet.decks && Meet.decks.onAir && Meet.decks.onAir()));
        const el = ensureBar();
        if (!el) return;
        const ST = Meet.studio;
        const t = presenter() && !(ST && ST.editing) ? air : null;
        const ref = t && refOf(t);
        el.hidden = !ref;
        if (!ref) return;
        const d = deckFor(ref);
        const n = (d && d.n) || Number(ref.np) || 0;
        const pg = pageOf(ref, d);
        const pos = el.querySelector('.mt-pb-pos');
        // over the Studio mode's preview, the bar still turns the slides on air
        const layer = document.querySelector('.mt-studio-layer');
        const text = (layer && !layer.hidden ? 'Live · ' : '') + 'Slide ' + pg + (n ? ' of ' + n : '');
        if (pos.textContent !== text) pos.textContent = text;
        pos.title = ref.dn || ref.name || 'Slides';
        el.querySelector('[data-pb="prev"]').disabled = pg <= 1;
        el.querySelector('[data-pb="next"]').disabled = !!n && pg >= n;
    }

    Meet.on('rendered', () => {
        const now = performance.now();
        paintMedia(now);
        if (now - uiAt > 250) renderBar();
    });
    Meet.on('scene-applied', () => renderBar());

    const isTyping = (el) => {
        const tag = ((el && el.tagName) || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || !!(el && el.isContentEditable);
    };
    let lastFlip = 0;
    document.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
        const fwd = e.key === 'ArrowRight' || e.key === 'ArrowDown' || e.key === 'PageDown';
        const back = e.key === 'ArrowLeft' || e.key === 'ArrowUp' || e.key === 'PageUp';
        if ((!fwd && !back) || !presenter() || isTyping(e.target) || document.querySelector('.modal.show')) return;
        const ST = Meet.studio;
        if (e.key.indexOf('Arrow') === 0 && ST && ST.editing && ST.sel) return; // the Studio moves the picked source
        if (e.target && e.target.closest && e.target.closest('.dropdown-menu, [role="menu"], [role="listbox"], [role="tablist"], [role="dialog"]:not(.mt-expand)')) return;
        const t = target();
        if (!t || !refOf(t)) return;
        e.preventDefault();
        const now = performance.now();
        if (now - lastFlip < 140) return; // a held key turns pages at a pace
        lastFlip = now;
        flip(t, fwd ? 1 : -1);
    });

    // ------------------------------------------------------------------
    // Opening a deck: upload a PDF, a Google Slides link, or the library
    // ------------------------------------------------------------------

    let pick = null; // what the chosen deck is for: {mode: 'air' | 'look' | 'item' | 'replace', id?}
    let modal = null, busyNow = false;
    function ensureModal() {
        if (modal) return modal;
        modal = document.createElement('div');
        modal.className = 'modal fade mt-slides-modal';
        modal.id = 'mtSlidesModal';
        modal.tabIndex = -1;
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-hidden', 'true');
        modal.setAttribute('aria-labelledby', 'mtSlidesTitle');
        const google = Studio.routes && Studio.routes.slidesGoogle;
        modal.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content mt-modal">'
            + '<div class="modal-header"><h5 class="modal-title" id="mtSlidesTitle">Present slides</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body">'
            + '<div class="mt-sl-now" data-sl-now hidden></div>'
            + '<label class="btn btn-primary w-100 mt-sl-upload"><i class="bx bx-upload"></i> Upload a PDF<input type="file" accept=".pdf,application/pdf,.ppt,.pptx,.pps,.ppsx,.pptm,.key,.odp" hidden data-sl-file></label>'
            + '<div class="mt-sl-hint">PowerPoint: <b>File › Export › PDF</b>. Keynote: <b>File › Export To › PDF</b>. Then upload that PDF.</div>'
            + (google ? '<div class="mt-sl-or"><span>or</span></div>'
                + '<form class="input-group input-group-sm" data-sl-google><span class="input-group-text"><i class="bx bxl-google"></i></span>'
                + '<input class="form-control" name="link" placeholder="Paste a Google Slides link" autocomplete="off" aria-label="Google Slides link" maxlength="2000">'
                + '<button class="btn btn-outline-light" type="submit">Open</button></form>'
                + '<div class="mt-sl-hint">The deck must be shared as “Anyone with the link”.</div>' : '')
            + '<div class="mt-sl-status" role="status" aria-live="polite"></div>'
            + (C.decks && C.decks.list ? '<button type="button" class="btn btn-sm btn-outline-light w-100 mt-2" data-deck-present="air"><i class="bx bx-carousel"></i> Show a deck made in LemonJuice</button>' : '')
            + '<div class="mt-sl-sub">From your library</div><div class="mt-sl-lib mt-results"></div>'
            + '</div></div></div>';
        document.body.appendChild(modal);
        modal.addEventListener('change', (e) => {
            const input = e.target.closest('[data-sl-file]');
            if (!input) return;
            const file = input.files && input.files[0];
            input.value = '';
            if (file) uploadDeck(file);
        });
        modal.addEventListener('submit', (e) => {
            const form = e.target.closest('[data-sl-google]');
            if (!form) return;
            e.preventDefault();
            importGoogle(form.querySelector('input').value.trim());
        });
        modal.addEventListener('click', (e) => {
            const off = e.target.closest('[data-sl-off]');
            if (off) {
                takeOff(off.dataset.slOff, off.dataset.id);
                return;
            }
            const b = e.target.closest('[data-sl-use]');
            if (b && !busyNow) useDeck(b.dataset.slUse, b.dataset.name);
        });
        return modal;
    }
    /** The window's top: the slides and decks on the stage now, each with a button to take it off. */
    function renderNow() {
        const el = modal && modal.querySelector('[data-sl-now]');
        if (!el) return;
        const DK = Meet.decks;
        const rows = (pick && pick.mode === 'air' ? onStage() : []).map((x) => {
            const r = x.ref;
            const n = Number(r.np) || 0;
            return { kind: x.kind, id: x.id, icon: 'bxs-file-pdf', name: r.dn || r.name || r.n || 'Slides', sub: 'Slide ' + Math.max(1, Number(r.pg) || 1) + (n ? ' of ' + n : '') };
        }).concat(pick && pick.mode === 'air' && DK && DK.onStage ? DK.onStage().map((it) => {
            const n = Number(it.np) || 0;
            return { kind: 'deck', id: it.id, icon: 'bx-carousel', name: it.dn || it.n || 'Deck', sub: 'Deck · slide ' + Math.max(1, Number(it.pg) || 1) + (n ? ' of ' + n : '') };
        }) : []);
        const sig = JSON.stringify(rows);
        if (el.dataset.sig === sig) return;
        el.dataset.sig = sig;
        el.hidden = !rows.length;
        el.innerHTML = rows.length ? '<div class="mt-sl-sub mt-0">On the stage now</div>' + rows.map((r) => '<div class="mt-result mt-sl-onstage">'
            + '<i class="bx ' + r.icon + ' mt-rico"></i><div class="mt-rtext"><strong>' + esc(r.name) + '</strong><small>' + esc(r.sub) + '</small></div>'
            + '<button type="button" class="btn btn-sm btn-outline-danger" data-sl-off="' + r.kind + '" data-id="' + esc(r.id) + '" title="Take it off the stage, for everyone"><i class="bx bx-x"></i> Take off</button></div>').join('')
            + '<div class="mt-sl-sub">Show something else</div>' : '';
    }
    function takeOff(kind, id) {
        if (kind === 'deck') {
            if (Meet.decks && Meet.decks.takeOff) Meet.decks.takeOff(id);
        } else stop({ kind, id });
        renderNow();
        renderBar();
    }
    Meet.on('scene-applied', () => {
        if (modal && modal.classList.contains('show')) renderNow();
    });
    function status(text, kind) {
        const el = modal && modal.querySelector('.mt-sl-status');
        if (!el) return;
        el.className = 'mt-sl-status' + (kind === 'error' ? ' is-error' : kind === 'busy' ? ' is-busy' : '');
        el.innerHTML = text ? (kind === 'busy' ? '<i class="bx bx-loader-alt bx-spin"></i> ' : kind === 'error' ? '<i class="bx bx-error-circle"></i> ' : '') + esc(text) : '';
    }
    function setBusy(on) {
        busyNow = on;
        if (!modal) return;
        modal.querySelectorAll('button:not(.btn-close), input').forEach((el) => {
            el.disabled = on;
        });
        modal.querySelector('.mt-sl-upload').classList.toggle('disabled', on);
    }
    /** Opens the chooser. mode: 'air' (on the stage now), 'look' (the Studio's edited scene), 'item' (a new source), 'replace' (item id's deck). */
    SL.choose = function (mode, id) {
        if (!canOpen()) {
            Meet.toast('info', 'Only the room’s owner can open a deck (it comes from their library). You can still change the slides.');
            return;
        }
        pick = { mode: mode || 'air', id: id || null };
        const m = ensureModal();
        m.querySelector('.modal-title').textContent = pick.mode === 'replace' ? 'Replace the deck' : pick.mode === 'item' ? 'Add slides to this scene' : 'Present slides';
        const link = m.querySelector('[data-sl-google] input');
        if (link) link.value = '';
        status('');
        setBusy(false);
        renderNow();
        bootstrap.Modal.getOrCreateInstance(m).show();
        loadLibrary();
    };
    async function loadLibrary() {
        const box = modal.querySelector('.mt-sl-lib');
        box.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Loading your library…</div>';
        try {
            const res = await Studio.get(Studio.routes.library, { kind: 'document', per: 40 });
            const rows = (res.data || []).filter((m) => m.status === 'ready' && m.kind === 'document');
            box.innerHTML = rows.length ? rows.map((m) => '<div class="mt-result">'
                + (m.thumb ? '<img src="' + esc(m.thumb) + '" alt="" loading="lazy">' : '<i class="bx bxs-file-pdf mt-rico"></i>')
                + '<div class="mt-rtext"><strong>' + esc(m.name) + '</strong><small>' + esc([m.sourceLabel, m.sizeLabel, m.createdAt].filter(Boolean).join(' · ')) + '</small></div>'
                + '<button type="button" class="btn btn-sm btn-primary" data-sl-use="' + esc(m.id) + '" data-name="' + esc(m.name) + '">Show</button></div>').join('')
                : '<div class="small text-secondary p-2">No decks in your library yet. Upload one above.</div>';
        } catch (err) {
            box.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    const deckName = (n) => String(n || '').replace(/\.pdf$/i, '').trim().slice(0, 80) || 'Slides';
    /** Why a file can't be a deck as it is (null: it can). */
    function notPdf(file) {
        const name = String(file.name || '');
        if (/\.pdf$/i.test(name) || file.type === 'application/pdf') return null;
        if (/\.(pptx?|ppsx?|pptm|potx?)$/i.test(name)) return 'PowerPoint files are shown as a PDF. In PowerPoint choose File › Export › PDF (or Save As › PDF), then upload that PDF.';
        if (/\.key$/i.test(name)) return 'Keynote files are shown as a PDF. In Keynote choose File › Export To › PDF, then upload that PDF.';
        if (/\.odp$/i.test(name)) return 'Impress files are shown as a PDF. In LibreOffice choose File › Export as PDF, then upload that PDF.';
        return 'Pick a PDF. ' + EXPORT_HELP;
    }
    async function uploadDeck(file) {
        const why = notPdf(file);
        if (why) {
            status(why, 'error');
            return;
        }
        if (file.size > MAX_BYTES) {
            status('That file is too big: the most a presentation can be is 100 MB.', 'error');
            return;
        }
        setBusy(true);
        status('Opening ' + file.name + '…', 'busy');
        try {
            const head = new TextDecoder('latin1').decode(await file.slice(0, 1024).arrayBuffer());
            if (head.indexOf('%PDF-') < 0) throw new Error('This file is not a PDF. ' + EXPORT_HELP);
            const L = await lib();
            let doc;
            try {
                doc = await L.getDocument({ data: new Uint8Array(await file.arrayBuffer()) }).promise;
            } catch (e) {
                throw friendly(e);
            }
            // its size and a picture of the first slide for the library
            const first = await doc.getPage(1);
            const vp = first.getViewport({ scale: 1 });
            const tv = first.getViewport({ scale: Math.min(480 / vp.width, 480 / vp.height) });
            const tc = document.createElement('canvas');
            tc.width = Math.max(2, Math.floor(tv.width));
            tc.height = Math.max(2, Math.floor(tv.height));
            let thumb = null;
            try {
                await first.render({ canvas: tc, canvasContext: tc.getContext('2d'), viewport: tv }).promise;
                thumb = tc.toDataURL('image/jpeg', 0.75);
            } catch (e) { /* no picture: the library shows an icon */ }
            const blob = file.type === 'application/pdf' ? file : new Blob([file], { type: 'application/pdf' });
            const m = await Studio.upload(blob, { kind: 'document', name: file.name, source: 'upload', width: Math.round(vp.width), height: Math.round(vp.height), duration: null, thumb }, (pct) => {
                status('Uploading ' + file.name + '… ' + Math.round(pct * 100) + '%', 'busy');
            });
            if (!m || !m.id) throw new Error('The upload did not finish. Try again.');
            // this browser has it open already
            const d = { key: 'm' + m.id, url: '', doc, n: doc.numPages, aspect: vp.width / vp.height, err: null, used: performance.now(), renders: new Map(), p: null };
            docs.set(d.key, d);
            loadLibrary();
            await useDeck(m.id, file.name);
        } catch (e) {
            status(e.message, 'error');
        } finally {
            setBusy(false);
        }
    }
    async function importGoogle(link) {
        if (!link) {
            status('Paste the Google Slides link first.', 'error');
            return;
        }
        setBusy(true);
        status('Getting the deck from Google Slides…', 'busy');
        try {
            const res = await Studio.api('POST', Studio.routes.slidesGoogle, { link });
            loadLibrary();
            await useDeck(res.data.id, res.data.name);
        } catch (e) {
            status(e.message, 'error');
        } finally {
            setBusy(false);
        }
    }
    async function useDeck(mid, name) {
        setBusy(true);
        status('Opening ' + deckName(name) + '…', 'busy');
        try {
            const res = await Studio.get(C.rec.mediaLink, { id: mid });
            const link = res.data || {};
            if (link.kind !== 'document') throw new Error('That file is not a deck (PDF).');
            const d = await whenOpen({ src: link.url, mid: Number(mid) });
            place({ src: link.url, mid: Number(mid), name: deckName(name || link.name), np: d.n, aspect: d.aspect || 16 / 9 });
            status('');
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        } catch (e) {
            status(e.message, 'error');
        } finally {
            setBusy(false);
        }
    }

    /** A box for a slide of this shape: as wide as w (stage widths) but never taller than maxH. */
    function boxFor(aspect, w, maxH) {
        let h = w * (S.W / S.H) / (aspect || 16 / 9);
        if (h > maxH) {
            w *= maxH / h;
            h = maxH;
        }
        return { x: round((1 - w) / 2), y: round((1 - h) / 2), w: round(w), h: round(h) };
    }
    function place(deck) {
        const p = pick || { mode: 'air' };
        const fields = { src: deck.src, mid: deck.mid, dn: deck.name, pg: 1, np: deck.np };
        const ST = Meet.studio;
        if (p.mode === 'replace' && ST && ST.mutate) {
            ST.pushUndo();
            ST.mutate(p.id, (it) => {
                if (!it.n || it.n === String(it.dn || '').slice(0, 40)) it.n = deck.name.slice(0, 40);
                Object.assign(it, fields);
            }, true);
            ST.renderProps();
            return;
        }
        if (p.mode === 'item' && ST && ST.addItem) {
            ST.addItem('slides', Object.assign({ n: deck.name.slice(0, 40) }, fields, boxFor(deck.aspect, 0.72, 0.82)));
            return;
        }
        present(deck, fields, p.mode === 'look');
    }
    /** On the stage like a shared screen (the room's media); look: in the Studio's edited scene instead of the live one. */
    function present(deck, fields, look) {
        const live = SC.has(S.scene) ? SC.live(S.scene) : null;
        if (!look && live && !(live.items || []).some((it) => it.t === 'people' && !it.hide)) {
            // a live scene without a People box shows no media: the deck goes in as one of its sources
            const mine = (it) => it.t === 'slides' && it.pr; // put on with Present before: this one replaces it
            if ((live.items || []).filter((it) => !mine(it)).length >= SC.MAX_ITEMS) {
                Meet.toast('warning', 'This scene has ' + SC.MAX_ITEMS + ' sources. Remove one first.');
                return;
            }
            Meet.editScene((sc) => {
                const s = (sc.scenes || []).find((x) => x.id === live.id);
                if (!s) return;
                s.items = (s.items || []).filter((it) => !mine(it)).concat([SC.newItem('slides', Object.assign({ n: deck.name.slice(0, 40), pr: 1 }, fields, boxFor(deck.aspect, 1, 1)), sc)]);
            });
            return;
        }
        const entry = { id: Meet.uid('m'), kind: 'slides', url: deck.src, mid: deck.mid, name: deck.name, pg: 1, np: deck.np, startedAt: Meet.stageT(), onStage: true };
        const edit = (sc) => {
            sc.media = (sc.media || []).filter((m) => m.kind !== 'slides').concat([entry]);
            if (sc.layout === 'auto' || sc.layout === 'grid') sc.layout = 'screen';
        };
        if (look) Meet.editLook(edit);
        else Meet.editScene(edit);
    }

    // the bar's Present button (the owner), and the Studio's "Screens & media" button and list
    (function addBarButton() {
        const share = $('mtShare');
        if (!share || !canOpen() || $('mtPresentBtn')) return;
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'mt-btn';
        b.id = 'mtPresentBtn';
        b.title = 'Present slides: PowerPoint, Keynote, Google Slides or a PDF';
        b.setAttribute('aria-label', 'Present slides');
        b.innerHTML = '<i class="bx bx-slideshow"></i><span>Present</span>';
        share.insertAdjacentElement('afterend', b);
        b.addEventListener('click', () => SL.choose('air'));
    })();
    document.addEventListener('click', (e) => {
        const t = e.target;
        const pres = t.closest && t.closest('[data-slides-present]');
        if (pres) {
            SL.choose(pres.dataset.slidesPresent === 'look' ? 'look' : 'air');
            return;
        }
        const row = t.closest && t.closest('[data-sl-media]');
        if (row) flip({ kind: 'media', id: row.dataset.id, look: true }, row.dataset.slMedia === 'next' ? 1 : -1);
    });
})();
