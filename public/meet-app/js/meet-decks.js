/*
 * Meetly meeting room: presentation decks made in Meetly (window.Meet.decks).
 * A deck is a Studio source: a box on the stage the host moves and sizes like
 * any other, with the deck kept in its own shape inside it. Every browser
 * draws the slide itself with deck-render.js (MeetlyDeck), from the deck's
 * play link (no login needed), so everyone, the recording, the webinar
 * broadcast and live videos see the same slide, its animations and moving
 * backgrounds, and the same transition at the same moment: a change of slide
 * carries the stage time it happened (pt) and the slide it came from (pf).
 *
 *   item  {id, t: 'deck', x, y, w, h, did: the deck's id, src: its play link (with its version),
 *          dn: its name, pg: the slide (1 = first), np: how many, pf: the slide before, pt: when it changed
 *          (Meet.stageT()), tr?: a transition for every slide instead of each slide's own, rad?, op?}
 *
 * Hosts change slides with the bar over the stage (its slide strip jumps to any
 * one), the arrow keys and Page Up / Page Down, or the source's settings in the
 * Studio. Everyone can open the deck big on their own screen (meet-expand.js,
 * key 'deck:<item id>'). Only the room's owner adds decks (they are theirs, from
 * the Decks page); co-hosts can change the slides.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    const SC = Meet && Meet.scenes;
    const D = window.MeetlyDeck;
    if (!S || !SC || !D) return;
    const C = Meet.C;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const round = SC.round;
    const $ = (id) => document.getElementById(id);

    const DK = Meet.decks = {};
    const canOpen = () => !!(C.isOwner && C.decks && C.decks.list && window.Studio && Studio.get);
    const presenter = () => Meet.isHost() && !!Meet.me && Meet.me.status === 'in';

    const count = (deck) => D.count(deck);
    function pageOf(ref, deck) {
        const n = (deck && count(deck)) || Number(ref.np) || 9999;
        return clamp(Math.round(Number(ref.pg) || 1), 1, Math.max(1, n));
    }

    // ------------------------------------------------------------------
    // Drawing: one player per place a deck shows (a scene's box, the expanded view)
    // ------------------------------------------------------------------

    const players = new Map(); // where -> {pl, sig, seen}
    function playerFor(where, deck, ref) {
        let p = players.get(where);
        if (!p) players.set(where, (p = { pl: D.player(), sig: '', seen: 0 }));
        const pg = pageOf(ref, deck);
        const sig = deck.version + '|' + pg + '|' + (ref.pt || 0) + '|' + (ref.pf || 0);
        if (sig !== p.sig) {
            const pf = Number(ref.pf) || 0;
            p.pl.show(deck, pg - 1, Number(ref.pt) || 0, pf >= 1 && pf !== pg ? pf - 1 : -1);
            p.sig = sig;
        }
        p.seen = performance.now();
        return p.pl;
    }
    setInterval(() => {
        const now = performance.now();
        for (const [where, p] of players) if (now - p.seen > 15000) players.delete(where);
    }, 5000);
    const trOf = (ref) => (ref.tr && D.TRANSITIONS[ref.tr] ? { t: ref.tr, d: 0.7 } : undefined);

    /** Where a deck of this shape sits in a box (all of it, in the middle). */
    function inside(deck, box) {
        const ar = (deck.w || 16) / (deck.h || 9);
        let w = box[2], h = w / ar;
        if (h > box[3]) {
            h = box[3];
            w = h * ar;
        }
        return [box[0] + (box[2] - w) / 2, box[1] + (box[3] - h) / 2, w, h];
    }

    function drawItem(g, it, box, ctx) {
        const deck = it.src ? D.fromLink(it.src) : null;
        if (!deck) {
            ctx.f.missing.add(it.id);
            return;
        }
        const rect = inside(deck, box);
        const rad = it.rad ? Math.min(rect[2], rect[3]) * clamp(Number(it.rad), 0, 0.5) : 0;
        g.save();
        if (rad) {
            S.rr(g, rect[0], rect[1], rect[2], rect[3], rad);
            g.clip();
        }
        playerFor(ctx.prefix + it.id, deck, it).draw(g, rect, Meet.stageT(), { dpr: 1, tr: trOf(it) });
        g.restore();
        SC.noteDrawn(ctx.f, { key: 'deck:' + it.id, kind: 'deck', name: it.dn || deck.name || 'Deck' }, rect);
    }

    // ------------------------------------------------------------------
    // Small pictures of slides (the settings and the presenter's strip)
    // ------------------------------------------------------------------

    const thumbs = new Map();
    function thumbOf(deck, i) {
        const key = deck.id + '|' + deck.version + '|' + i + '|' + D.version;
        let url = thumbs.get(key);
        if (!url) {
            try {
                url = D.thumb(deck, i, 160).toDataURL('image/jpeg', 0.72);
            } catch (e) {
                url = '';
            }
            if (thumbs.size > 400) thumbs.clear();
            thumbs.set(key, url);
        }
        return url;
    }
    function stripHtml(deck, pg, action) {
        const n = count(deck);
        let html = '';
        for (let i = 0; i < n; i++) {
            html += '<button type="button" ' + action + '="' + (i + 1) + '" class="' + (i + 1 === pg ? 'is-on' : '') + '" title="Slide ' + (i + 1) + '" aria-label="Slide ' + (i + 1) + '">'
                + '<img src="' + esc(thumbOf(deck, i)) + '" alt=""><span>' + (i + 1) + '</span></button>';
        }
        return html;
    }

    // ------------------------------------------------------------------
    // Changing slides
    // ------------------------------------------------------------------

    /** The deck source with this id, in any scene (a webinar's audience: the one in the broadcast's feed). */
    function itemOf(id) {
        if (watching()) return watched.get(id) || null;
        for (const s of SC.list(S.scene)) for (const it of s.items || []) if (it.id === id && it.t === 'deck') return it;
        return null;
    }
    /** The deck on air: the picked deck source of the live scene, else its top one. */
    function onAir() {
        const live = SC.has(S.scene) ? SC.live(S.scene) : null;
        const items = ((live && live.items) || []).filter((it) => it.t === 'deck' && !it.hide && it.src);
        if (!items.length) return null;
        const ST = Meet.studio;
        return (ST && ST.sel && items.find((x) => x.id === ST.sel)) || items[items.length - 1];
    }
    DK.onAir = onAir;
    /** Every deck the live scene shows now (the Present window lists them, to take one off). */
    DK.onStage = function () {
        const live = SC.has(S.scene) ? SC.live(S.scene) : null;
        return ((live && live.items) || []).filter((it) => it.t === 'deck' && !it.hide && it.src);
    };
    /**
     * Off the stage, for everyone: a deck put on with Present (pr) goes; one placed in the Studio
     * is hidden in its scene, to show again in Studio › Sources & layers.
     */
    DK.takeOff = function (id) {
        const it = itemOf(id);
        if (!it || !Meet.isHost()) return;
        const placed = !it.pr;
        Meet.editScene((sc) => {
            for (const s of sc.scenes || []) {
                if (placed) {
                    for (const x of s.items || []) if (x.id === id) x.hide = 1;
                } else s.items = (s.items || []).filter((x) => x.id !== id);
            }
        });
        Meet.toast('info', placed ? 'The deck is hidden in this scene. Show it again in Studio › Sources & layers.' : 'The deck is off the stage.');
    };
    /** To slide pg of the deck source id, for everyone (with its transition). */
    function go(id, pg) {
        if (!Meet.isHost()) return;
        const it = itemOf(id);
        if (!it) return;
        const deck = it.src ? D.fromLink(it.src) : null;
        const n = (deck && count(deck)) || Number(it.np) || 0;
        const cur = pageOf(it, deck);
        const next = n ? clamp(Math.round(pg), 1, n) : Math.max(1, Math.round(pg));
        if (next === cur) return;
        const t = round(Meet.stageT(), 100);
        Meet.editScene((sc) => {
            for (const s of sc.scenes || []) {
                for (const x of s.items || []) {
                    if (x.id !== id) continue;
                    x.pf = cur;
                    x.pg = next;
                    x.pt = t;
                    if (n) x.np = n;
                }
            }
        });
        uiAt = 0;
    }
    const flip = (id, delta) => {
        const it = itemOf(id);
        if (it) go(id, pageOf(it, it.src ? D.fromLink(it.src) : null) + delta);
    };
    DK.go = go;
    DK.flip = flip;

    // ------------------------------------------------------------------
    // The Studio source
    // ------------------------------------------------------------------

    function propsOf(it, H) {
        const deck = it.src ? D.fromLink(it.src) : null;
        const n = (deck && count(deck)) || Number(it.np) || 0;
        const pg = pageOf(it, deck);
        const err = it.src ? D.linkError(it.src) : null;
        return '<div class="mt-pro-sub">Deck</div><div class="mt-sl-deck"><i class="bx bx-carousel"></i><span>' + esc(it.dn || 'No deck yet') + '</span></div>'
            + (err ? '<div class="mt-pro-note mt-dk-err"><i class="bx bx-error-circle"></i> ' + esc(err.message) + '</div>' : '')
            + '<div class="mt-pro-row mt-pro-quick mt-sl-flip"><button type="button" data-pro="dk-prev"' + (pg <= 1 ? ' disabled' : '') + ' title="Previous slide"><i class="bx bx-chevron-left"></i>Previous</button>'
            + '<span>Slide ' + pg + (n ? ' of ' + n : '') + '</span>'
            + '<button type="button" data-pro="dk-next"' + (n && pg >= n ? ' disabled' : '') + ' title="Next slide">Next<i class="bx bx-chevron-right"></i></button></div>'
            + (deck ? '<div class="mt-dk-grid">' + stripHtml(deck, pg, 'data-pro="dk-go" data-pg') + '</div>' : '<div class="mt-pro-note">Opening the deck…</div>')
            + H.num('pg', 'Go to slide', pg, 1, n || undefined)
            + H.select('tr', 'Transition', it.tr || '', [['', 'Each slide’s own']].concat(Object.keys(D.TRANSITIONS).filter((k) => k !== 'none').map((k) => [k, D.TRANSITIONS[k]])).concat([['none', 'None']]))
            + H.range('rad', 'Rounded corners', Math.round((Number(it.rad) || 0) * 100), 0, 50, '%')
            + '<div class="mt-pro-row mt-pro-quick"><button type="button" data-pro="dk-shape">Match its shape</button>'
            + (canOpen() ? '<button type="button" data-pro="dk-replace">Replace the deck</button>' : '')
            + (canOpen() ? '<button type="button" data-pro="dk-latest" title="Load the slides as they are now">Get the latest changes</button>' : '')
            + (canOpen() && it.did ? '<button type="button" data-pro="dk-edit">Change the slides</button>' : '')
            + '<button type="button" data-pro="dk-expand">Expand (only you)</button></div>'
            + '<div class="mt-pro-note">The deck keeps its shape inside the box. Each scene keeps its own slide. While this scene is live, hosts change slides with the bar over the stage or the arrow keys; everyone sees the same transition.</div>';
    }
    function actionOf(a, it, b, ST) {
        if (a === 'dk-prev' || a === 'dk-next') {
            flip(it.id, a === 'dk-next' ? 1 : -1);
            setTimeout(() => ST.renderProps(), 60);
        } else if (a === 'dk-go') {
            go(it.id, Number(b.dataset.pg) || 1);
            setTimeout(() => ST.renderProps(), 60);
        } else if (a === 'dk-replace') {
            DK.choose('replace', it.id);
        } else if (a === 'dk-latest') {
            latest(it, ST);
        } else if (a === 'dk-edit') {
            window.open(String(C.decks.page).replace(/\/+$/, '') + '/' + encodeURIComponent(it.did) + '/edit', '_blank', 'noopener');
        } else if (a === 'dk-expand') {
            if (Meet.expand) Meet.expand.open('deck:' + it.id, { anyScene: true });
        } else if (a === 'dk-shape') {
            const deck = it.src ? D.fromLink(it.src) : null;
            if (!deck) {
                Meet.toast('info', 'The deck is still opening. Try again in a moment.');
                return;
            }
            ST.pushUndo();
            ST.mutate(it.id, (x) => {
                x.h = round(x.w * (S.W / S.H) / (deck.w / deck.h));
            }, true);
            ST.renderProps();
        }
    }
    /** The deck's newest saved slides (its link carries the version, so everyone loads them). */
    async function latest(it, ST) {
        try {
            const list = await decks(true);
            const d = list.find((x) => x.id === Number(it.did));
            if (!d) throw new Error('That deck was deleted.');
            const fresh = d.playUrl;
            ST.pushUndo();
            ST.mutate(it.id, (x) => {
                x.src = fresh;
                x.np = d.slides;
                x.dn = d.name;
                x.pg = clamp(Number(x.pg) || 1, 1, d.slides);
            }, true);
            ST.renderProps();
            Meet.toast('success', fresh === it.src ? 'This is the latest version.' : 'The latest slides are on the stage.');
        } catch (e) {
            Meet.toast('warning', e.message);
        }
    }

    SC.register('deck', {
        label: 'Deck',
        icon: 'bx-carousel',
        add: canOpen(),
        waiting: 'opening the deck',
        defaults: () => ({ x: 0.14, y: 0.08, w: 0.72, h: 0.72, pg: 1 }),
        draw: drawItem,
        onAdd: () => DK.choose('item'),
        props: propsOf,
        setField(it, key, raw) {
            if (key === 'pg') {
                const n = Number(raw);
                if (!isFinite(n) || n < 1) return;
                const next = clamp(Math.round(n), 1, Number(it.np) || 9999);
                if (next !== pageOf(it)) {
                    it.pf = pageOf(it);
                    it.pt = round(Meet.stageT(), 100);
                }
                it.pg = next;
            } else if (key === 'tr') {
                if (raw && D.TRANSITIONS[raw]) it.tr = raw;
                else delete it.tr;
            }
        },
        action: actionOf,
    });
    // a deck arrived (or a picture or font on it): the settings show its slides
    let propsAt = 0;
    D.onChange(() => {
        const now = performance.now();
        if (now - propsAt < 600) return;
        propsAt = now;
        const ST = Meet.studio;
        if (ST && ST.sel && ST.renderProps) {
            const it = itemOf(ST.sel);
            if (it) setTimeout(() => ST.renderProps(), 50);
        }
    });

    // ------------------------------------------------------------------
    // The expanded view (meet-expand.js): key 'deck:<item id>'
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // A webinar's audience watches the broadcast video, not the stage: the
    // host's page puts the decks on air in feed.json (DK.feed, meet-cast.js),
    // each with its last slide changes, and the audience gets an Expand button
    // over each deck that opens it big on their own screen, on the slide the
    // video shows (as late as the video is).
    // ------------------------------------------------------------------

    const pageLog = new Map(); // deck id -> [[slide, Meet.now()], ...] (the last few changes)
    /** The decks on the live scene, for the audience's feed: [{id, src, dn, tr, np, rect, pages}]. */
    DK.feed = function () {
        const live = SC.has(S.scene) ? SC.live(S.scene) : null;
        const items = ((live && live.items) || []).filter((it) => it.t === 'deck' && !it.hide && it.src);
        const out = [];
        for (const it of items) {
            const deck = D.fromLink(it.src);
            const pg = pageOf(it, deck);
            let log = pageLog.get(it.id);
            if (!log) pageLog.set(it.id, (log = []));
            if (!log.length || log[log.length - 1][0] !== pg) log.push([pg, Meet.now()]);
            if (log.length > 8) log.splice(0, log.length - 8);
            const W = S.W || 1280, H = S.H || 720;
            const box = [(Number(it.x) || 0) * W, (Number(it.y) || 0) * H, (Number(it.w) || 1) * W, (Number(it.h) || 1) * H];
            const r = deck ? inside(deck, box) : box;
            out.push({ id: it.id, src: it.src, dn: it.dn || (deck && deck.name) || 'Deck', tr: it.tr || '', np: Number(it.np) || (deck && count(deck)) || 0,
                rect: [round(r[0] / W), round(r[1] / H), round(r[2] / W), round(r[3] / H)], pages: log.slice() });
        }
        return out.length ? out : null;
    };

    const watching = () => !!(Meet.watch && Meet.watch.active);
    const watched = new Map(); // deck id -> {id, t, src, dn, tr, np, pg} as the video shows it now
    const deckSpots = new Map();
    function watchDecks() {
        const W = Meet.watch;
        const box = $('mtWatch');
        const list = watching() && W.feed && Array.isArray(W.feed.decks) ? W.feed.decks : [];
        const video = box && box.querySelector('video');
        const keep = new Set();
        if (list.length && video && video.videoWidth) {
            let behind = 4;
            try {
                if (video.buffered.length) behind = clamp(video.buffered.end(video.buffered.length - 1) - video.currentTime + 2.5, 2, 30);
            } catch (e) { /* not known yet */ }
            const now = Meet.now() - behind * 1000;
            const vb = video.getBoundingClientRect(), bb = box.getBoundingClientRect();
            const k = Math.min(vb.width / video.videoWidth, vb.height / video.videoHeight);
            const w = video.videoWidth * k, h = video.videoHeight * k;
            const x0 = vb.left - bb.left + (vb.width - w) / 2, y0 = vb.top - bb.top + (vb.height - h) / 2;
            for (const f of list) {
                if (!f || !f.id || typeof f.src !== 'string' || f.src.indexOf('/deck/') !== 0 || !Array.isArray(f.rect)) continue;
                const pages = Array.isArray(f.pages) ? f.pages : [];
                if (pages.length && now < pages[0][1]) continue; // not in the video yet
                let pg = pages.length ? pages[0][0] : 1;
                for (const [n, at] of pages) if (at <= now) pg = n;
                keep.add(f.id);
                watched.set(f.id, { id: f.id, t: 'deck', src: f.src, dn: f.dn, tr: f.tr, np: f.np, pg });
                let b = deckSpots.get(f.id);
                if (!b) {
                    b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'mt-deck-spot';
                    b.dataset.deck = f.id;
                    b.innerHTML = '<i class="bx bx-expand"></i><span>Expand</span>';
                    b.addEventListener('click', () => Meet.expand && Meet.expand.open('deck:' + f.id));
                    box.appendChild(b);
                    deckSpots.set(f.id, b);
                }
                const [rx, ry, rw, rh] = f.rect;
                Object.assign(b.style, { left: x0 + (rx + rw) * w - 8 + 'px', top: y0 + ry * h + 8 + 'px' });
                b.title = 'Expand ' + (f.dn || 'the deck') + ' (only you see it)';
                b.hidden = false;
            }
        }
        for (const [id, b] of deckSpots) {
            if (keep.has(id)) continue;
            b.hidden = true;
            watched.delete(id);
        }
    }
    if (C.webinar) setInterval(watchDecks, 400);

    DK.view = function (key, opts) {
        key = String(key || '');
        if (key.indexOf('deck:') !== 0) return null;
        const id = key.slice(5);
        if (!itemOf(id)) return null;
        const anyScene = !!(opts && opts.anyScene);
        return {
            target: { id },
            alive: () => {
                const it = itemOf(id);
                if (!it) return false;
                if (anyScene || watching() || !SC.has(S.scene)) return true;
                const live = SC.live(S.scene);
                return !it.hide && !!live && (live.items || []).some((x) => x.id === id);
            },
            name: () => {
                const it = itemOf(id);
                return (it && it.dn) || 'Deck';
            },
            /** Draws this moment into a w x h canvas (device pixels). */
            draw(g, w, h) {
                const it = itemOf(id);
                const deck = it && it.src ? D.fromLink(it.src) : null;
                if (!deck) return false;
                playerFor('x|' + key, deck, it).draw(g, inside(deck, [0, 0, w, h]), Meet.stageT(), { dpr: 1, tr: trOf(it) });
                return true;
            },
            pos() {
                const it = itemOf(id);
                if (!it) return '';
                const deck = it.src ? D.fromLink(it.src) : null;
                const n = (deck && count(deck)) || Number(it.np) || 0;
                return 'Slide ' + pageOf(it, deck) + (n ? ' of ' + n : '');
            },
            canFlip: () => presenter(),
            flip: (delta) => flip(id, delta),
        };
    };

    // ------------------------------------------------------------------
    // The presenter's bar over the stage, its slide strip, and the keys
    // ------------------------------------------------------------------

    let bar = null, strip = null, uiAt = 0, stripSig = '';
    function ensureBar() {
        if (bar) return bar;
        const box = $('mtStageBox');
        if (!box) return null;
        bar = document.createElement('div');
        bar.className = 'mt-present-bar mt-dk-bar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Deck');
        bar.hidden = true;
        bar.innerHTML = '<button type="button" data-db="prev" title="Previous slide (←)" aria-label="Previous slide"><i class="bx bx-chevron-left"></i></button>'
            + '<span class="mt-pb-pos" aria-live="polite"></span>'
            + '<button type="button" data-db="next" title="Next slide (→)" aria-label="Next slide"><i class="bx bx-chevron-right"></i></button>'
            + '<i class="mt-pb-sep" aria-hidden="true"></i>'
            + '<button type="button" data-db="strip" title="All the slides" aria-label="All the slides" aria-expanded="false"><i class="bx bx-grid-alt"></i></button>'
            + '<button type="button" data-db="expand" title="Expand (only you see it)" aria-label="Expand the deck"><i class="bx bx-expand"></i></button>'
            + '<button type="button" data-db="close" data-pb="close" title="Take the deck off the stage" aria-label="Take the deck off the stage"><i class="bx bx-x"></i></button>';
        strip = document.createElement('div');
        strip.className = 'mt-dk-strip';
        strip.hidden = true;
        strip.setAttribute('aria-label', 'Go to a slide');
        box.appendChild(strip);
        box.appendChild(bar);
        bar.addEventListener('click', (e) => {
            e.stopPropagation();
            const b = e.target.closest('[data-db]');
            const it = onAir();
            if (!b || !it) return;
            const a = b.dataset.db;
            if (a === 'prev' || a === 'next') flip(it.id, a === 'next' ? 1 : -1);
            else if (a === 'strip') {
                strip.hidden = !strip.hidden;
                b.setAttribute('aria-expanded', String(!strip.hidden));
                stripSig = '';
            } else if (a === 'expand' && Meet.expand) Meet.expand.open('deck:' + it.id);
            else if (a === 'close') DK.takeOff(it.id);
            renderBar();
        });
        strip.addEventListener('click', (e) => {
            e.stopPropagation();
            const b = e.target.closest('[data-dk-go]');
            const it = onAir();
            if (b && it) go(it.id, Number(b.dataset.dkGo) || 1);
        });
        return bar;
    }
    function renderBar() {
        uiAt = performance.now();
        const el = ensureBar();
        if (!el) return;
        const ST = Meet.studio;
        const it = presenter() && !(ST && ST.editing) ? onAir() : null;
        el.hidden = !it;
        // the slides' own bar (meet-slides.js) sits at the bottom too: this one goes above it
        const other = document.querySelector('.mt-present-bar:not(.mt-dk-bar):not(.mt-rl-player)'); // a picture reel's bar goes above this one
        el.classList.toggle('is-raised', !!(other && !other.hidden));
        if (!it) {
            strip.hidden = true;
            return;
        }
        const deck = it.src ? D.fromLink(it.src) : null;
        const n = (deck && count(deck)) || Number(it.np) || 0;
        const pg = pageOf(it, deck);
        const pos = el.querySelector('.mt-pb-pos');
        const layer = document.querySelector('.mt-studio-layer');
        const text = (layer && !layer.hidden ? 'Live · ' : '') + 'Slide ' + pg + (n ? ' of ' + n : '');
        if (pos.textContent !== text) pos.textContent = text;
        pos.title = it.dn || 'Deck';
        el.querySelector('[data-db="prev"]').disabled = pg <= 1;
        el.querySelector('[data-db="next"]').disabled = !!n && pg >= n;
        strip.classList.toggle('is-raised', el.classList.contains('is-raised'));
        if (!strip.hidden && deck) {
            const sig = it.id + '|' + deck.version + '|' + pg + '|' + D.version;
            if (sig !== stripSig) {
                stripSig = sig;
                strip.innerHTML = stripHtml(deck, pg, 'data-dk-go');
                const on = strip.querySelector('.is-on');
                if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
        }
    }
    Meet.on('rendered', () => {
        if (performance.now() - uiAt > 250) renderBar();
    });
    Meet.on('scene-applied', () => renderBar());

    const isTyping = (el) => {
        const tag = ((el && el.tagName) || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || !!(el && el.isContentEditable);
    };
    let lastFlip = 0;
    document.addEventListener('keydown', (e) => {
        // meet-slides.js goes first: a PDF deck on air takes the keys
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
        const fwd = e.key === 'ArrowRight' || e.key === 'ArrowDown' || e.key === 'PageDown';
        const back = e.key === 'ArrowLeft' || e.key === 'ArrowUp' || e.key === 'PageUp';
        if ((!fwd && !back) || !presenter() || isTyping(e.target) || document.querySelector('.modal.show')) return;
        const ST = Meet.studio;
        if (e.key.indexOf('Arrow') === 0 && ST && ST.editing && ST.sel) return; // the Studio moves the picked source
        if (e.target && e.target.closest && e.target.closest('.dropdown-menu, [role="menu"], [role="listbox"], [role="tablist"], [role="dialog"]:not(.mt-expand)')) return;
        const x = Meet.expand && Meet.expand.current ? Meet.expand.current() : null;
        let id = null;
        if (x && x.key && x.key.indexOf('deck:') === 0) id = x.key.slice(5);
        else if (!x) {
            const it = onAir();
            id = it && it.id;
        }
        if (!id) return;
        e.preventDefault();
        const now = performance.now();
        if (now - lastFlip < 140) return;
        lastFlip = now;
        flip(id, fwd ? 1 : -1);
    });

    // ------------------------------------------------------------------
    // Choosing a deck (the owner's, from the Decks page)
    // ------------------------------------------------------------------

    let list = null, listAt = 0;
    async function decks(fresh) {
        if (!list || fresh || performance.now() - listAt > 30000) {
            const res = await Studio.get(C.decks.list);
            list = (res.data && res.data.decks) || [];
            listAt = performance.now();
        }
        return list;
    }

    let pick = null, modal = null;
    function ensureModal() {
        if (modal) return modal;
        modal = document.createElement('div');
        modal.className = 'modal fade mt-decks-modal';
        modal.id = 'mtDecksModal';
        modal.tabIndex = -1;
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-hidden', 'true');
        modal.setAttribute('aria-labelledby', 'mtDecksTitle');
        modal.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content mt-modal">'
            + '<div class="modal-header"><h5 class="modal-title" id="mtDecksTitle">Show a deck</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body">'
            + '<div class="mt-dk-top"><input type="search" class="form-control form-control-sm" placeholder="Find a deck" aria-label="Find a deck" data-dk-find>'
            + '<a class="btn btn-sm btn-outline-light" target="_blank" rel="noopener" data-dk-page><i class="bx bx-plus"></i> Make a deck</a></div>'
            + '<div class="mt-dk-list" role="list"></div>'
            + '<div class="mt-sl-hint">Your decks from the Decks page. It shows in a box you can move and size in the Studio; everyone can open it big on their own screen.</div>'
            + '</div></div></div>';
        document.body.appendChild(modal);
        modal.querySelector('[data-dk-page]').href = C.decks.page;
        modal.querySelector('[data-dk-find]').addEventListener('input', () => fill());
        modal.addEventListener('click', (e) => {
            const b = e.target.closest('[data-dk-use]');
            if (!b) return;
            const d = (list || []).find((x) => String(x.id) === b.dataset.dkUse);
            if (d) use(d);
        });
        return modal;
    }
    function fill() {
        const box = modal.querySelector('.mt-dk-list');
        const q = modal.querySelector('[data-dk-find]').value.trim().toLowerCase();
        const rows = (list || []).filter((d) => !q || d.name.toLowerCase().indexOf(q) >= 0);
        if (!list || !list.length) {
            box.innerHTML = '<div class="small text-secondary p-2">No decks yet. Make one on the <a href="' + esc(C.decks.page) + '" target="_blank" rel="noopener">Decks page</a>, then come back here.</div>';
            return;
        }
        box.innerHTML = rows.length ? rows.map((d) => '<button type="button" class="mt-dk-card" role="listitem" data-dk-use="' + esc(d.id) + '">'
            + '<span class="mt-dk-pic"><canvas data-dk-thumb="' + esc(d.id) + '"></canvas></span>'
            + '<strong>' + esc(d.name) + '</strong><small>' + esc(d.size + ' · ' + d.slides + (d.slides === 1 ? ' slide' : ' slides')) + '</small></button>').join('')
            : '<div class="small text-secondary p-2">No deck has that name.</div>';
        box.querySelectorAll('[data-dk-thumb]').forEach((cv) => {
            const d = rows.find((x) => String(x.id) === cv.dataset.dkThumb);
            if (d) D.thumb({ id: d.id, w: d.width, h: d.height, version: d.version, doc: { slides: d.first ? [d.first] : [] } }, 0, 240, cv);
        });
    }
    /** Opens the chooser. mode: 'air' (the live scene), 'look' (the Studio's edited scene), 'item' (a new source), 'replace' (item id's deck). */
    DK.choose = async function (mode, id) {
        if (!canOpen()) {
            Meet.toast('info', 'Only the room’s owner can add a deck (it is one of theirs). You can still change the slides.');
            return;
        }
        pick = { mode: mode || 'air', id: id || null };
        const m = ensureModal();
        m.querySelector('.modal-title').textContent = pick.mode === 'replace' ? 'Replace the deck' : 'Show a deck';
        m.querySelector('[data-dk-find]').value = '';
        m.querySelector('.mt-dk-list').innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Loading your decks…</div>';
        bootstrap.Modal.getOrCreateInstance(m).show();
        try {
            await decks(true);
            fill();
        } catch (e) {
            m.querySelector('.mt-dk-list').innerHTML = '<div class="small text-danger p-2">' + esc(e.message) + '</div>';
        }
    };
    /** A box for a deck of this shape: w stage widths wide, never taller than maxH. */
    function boxFor(aspect, w, maxH) {
        let h = w * (S.W / S.H) / (aspect || 16 / 9);
        if (h > maxH) {
            w *= maxH / h;
            h = maxH;
        }
        return { x: round((1 - w) / 2), y: round((1 - h) / 2), w: round(w), h: round(h) };
    }
    function use(d) {
        const p = pick || { mode: 'air' };
        bootstrap.Modal.getOrCreateInstance(modal).hide();
        D.fromLink(d.playUrl); // start loading it now
        const fields = { did: d.id, src: d.playUrl, dn: d.name.slice(0, 80), pg: 1, np: d.slides, pt: round(Meet.stageT(), 100) };
        const box = boxFor(d.width / d.height, 0.72, 0.86);
        const ST = Meet.studio;
        if (p.mode === 'replace' && ST && ST.mutate) {
            ST.pushUndo();
            ST.mutate(p.id, (it) => {
                if (!it.n || it.n === String(it.dn || '').slice(0, 40)) it.n = d.name.slice(0, 40);
                Object.assign(it, fields);
                delete it.pf;
            }, true);
            ST.renderProps();
            return;
        }
        if ((p.mode === 'item' || p.mode === 'look') && ST && ST.addItem) {
            ST.addItem('deck', Object.assign({ n: d.name.slice(0, 40) }, fields, box));
            return;
        }
        // on the stage now: a box in the live scene (pr: put on with Present). The deck put on before this way
        // makes room for it, as one set of slides replaces another.
        let full = false;
        Meet.editScene((sc) => {
            SC.ensure(sc);
            const live = sc.scenes.find((x) => x.id === sc.live) || sc.scenes[0];
            live.items = (live.items || []).filter((x) => !(x.t === 'deck' && x.pr));
            if (live.items.length >= SC.MAX_ITEMS) {
                full = true;
                return;
            }
            live.items.push(SC.newItem('deck', Object.assign({ n: d.name.slice(0, 40), pr: 1 }, fields, box), sc));
        });
        if (full) Meet.toast('warning', 'This scene has ' + SC.MAX_ITEMS + ' sources. Remove one first.');
        else Meet.toast('success', '“' + d.name + '” is on the stage. Change slides with the arrow keys or the bar over the stage.');
    }

    // buttons elsewhere in the room: data-deck-present="air" | "look"
    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-deck-present]');
        if (!b) return;
        const other = document.getElementById('mtSlidesModal');
        if (other && other.classList.contains('show')) bootstrap.Modal.getOrCreateInstance(other).hide();
        DK.choose(b.dataset.deckPresent === 'look' ? 'look' : 'air');
    });
})();
