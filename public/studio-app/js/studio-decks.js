/*
 * Meetly video editor: decks made in Meetly as layers (item type 'deck', Studio.R.decks), loaded after
 * studio-inspector.js and deck-app/js/deck-render.js (window.MeetlyDeck draws the slides).
 *
 * A deck layer shows the slides it has, one after another, `per` seconds each, with the slides' own
 * transitions or one for all of them, inside its box and keeping the deck's shape. A longer bar keeps
 * the last slide on; a cut one goes on from where it was cut (t0).
 *
 *   item.deck: { did, src (the deck's play link), name, w, h, slides: [the deck's slide numbers, from 0],
 *                per (seconds a slide), tr: '' (each slide's own) | 'none' | a MeetlyDeck.TRANSITIONS key,
 *                trd (its seconds), rad (round corners 0..1), t0 (seconds cut away at its start) }
 *
 * The Decks tab on the left lists the account's decks (STUDIO_EDITOR.decks.list); the settings on the
 * right pick its slides, the seconds per slide and the transition.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = window.MeetlyDeck;
    const { E, R, Inspector: I, esc, clamp } = Studio;
    if (!D || !E || !R) return;
    const { st, ui, C, ic } = E;
    const K = R.decks = {};

    const wasVisual = R.isVisual;
    R.isVisual = (item) => wasVisual(item) || item.type === 'deck';

    // ------------------------------------------------------------------
    // Which slide, when
    // ------------------------------------------------------------------

    /** The slides it shows, in order (the deck's own numbers); ones gone from the deck are left out. */
    K.slidesOf = function (item, deck) {
        const n = deck ? D.count(deck) : Infinity;
        const own = (item.deck && Array.isArray(item.deck.slides) ? item.deck.slides : []).map((i) => Math.round(Number(i))).filter((i) => i >= 0 && i < n);
        if (own.length) return own;
        return deck ? Array.from({ length: Math.max(1, n) }, (_, i) => i) : [0];
    };
    const perOf = (item) => clamp(Number((item.deck || {}).per) || 5, 0.5, 600);

    /** Where the layer is at time t: the slide (k of list), how long it has shown, and the transition into it. */
    K.at = function (item, deck, t) {
        const d = item.deck || {}, list = K.slidesOf(item, deck), per = perOf(item);
        const s = Math.max(0, (Number(d.t0) || 0) + (t - item.start));
        const k = Math.min(list.length - 1, Math.floor(s / per + 1e-6));
        let tr = { t: 'none', d: 0 };
        if (k > 0 && deck) {
            const own = D.transitionOf(deck, list[k], d.tr ? { t: d.tr, d: Number(d.trd) || 0.7 } : null);
            tr = { t: own.t, d: Math.min(own.d, per * 0.6) };
        }
        return { list, k, per, since: s - k * per, tr };
    };

    /** How long it takes to show all its slides (from where it was cut). */
    K.lengthFor = (item, deck) => Math.max(0.5, K.slidesOf(item, deck).length * perOf(item) - (Number((item.deck || {}).t0) || 0));

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    // a still slide is drawn once at the size it shows, then copied (item id -> { c, sig })
    const stills = new Map();
    function still(item, deck, i, cw, ch) {
        let s = stills.get(item.id);
        if (!s) {
            if (stills.size > 12) stills.delete(stills.keys().next().value);
            stills.set(item.id, (s = { c: document.createElement('canvas'), sig: '' }));
        }
        const sig = [deck.id, deck.version, i, cw, ch, D.version].join('|');
        if (s.sig !== sig) {
            s.c.width = cw;
            s.c.height = ch;
            const g = s.c.getContext('2d');
            g.clearRect(0, 0, cw, ch);
            D.drawSlide(g, deck, i, [0, 0, cw, ch], { time: 0 });
            s.sig = sig;
        }
        return s.c;
    }

    function roundRect(g, x, y, w, h, r) {
        g.beginPath();
        if (r > 0.5 && g.roundRect) g.roundRect(x, y, w, h, r);
        else g.rect(x, y, w, h);
    }

    K.draw = function (ctx, item, t, W, H, env) {
        const d = item.deck || {};
        const box = item.box || { x: 0.5, y: 0.5, w: 1, h: 1, rot: 0 };
        const w = Math.max(1, box.w * W), h = Math.max(1, (box.h > 0 ? box.h : box.w) * H);
        const cx = box.x * W, cy = box.y * H;
        if (env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        const deck = D.fromLink(d.src);
        // the slides keep the deck's shape inside the box
        const ar = deck && deck.w && deck.h ? deck.w / deck.h : (Number(d.w) || 1920) / (Number(d.h) || 1080);
        let sw = w, sh = w / ar;
        if (sh > h) (sh = h), (sw = h * ar);
        const u = Math.min(W, H) / 1080;
        const rad = clamp(Number(d.rad) || 0, 0, 1) * Math.min(sw, sh) * 0.25;

        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : Number(item.opacity)) * a.alpha, 0, 1);
        if (item.blend && item.blend !== 'normal') ctx.globalCompositeOperation = item.blend;
        R.withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        R.flip(ctx, item);
        const filters = [];
        if (a.bright > 0.01) filters.push('brightness(' + (1 + a.bright).toFixed(2) + ')');
        if (a.blur > 0.1) filters.push('blur(' + a.blur.toFixed(1) + 'px)');
        if (filters.length) ctx.filter = filters.join(' ');
        R.revealClip(ctx, a, -sw / 2 - 40 * u, -sh / 2 - 40 * u, sw + 80 * u, sh + 80 * u);
        if (item.shadow) {
            ctx.save();
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = 26 * u;
            ctx.shadowOffsetY = 10 * u;
            ctx.fillStyle = '#000';
            roundRect(ctx, -sw / 2, -sh / 2, sw, sh, rad);
            ctx.fill();
            ctx.restore();
        }
        roundRect(ctx, -sw / 2, -sh / 2, sw, sh, rad);
        ctx.clip();
        const rect = [-sw / 2, -sh / 2, sw, sh];
        if (!deck) {
            waiting(ctx, rect, D.linkError(d.src), u);
        } else {
            const m = ctx.getTransform(), px = clamp(Math.hypot(m.a, m.b) || 1, 0.05, 4);
            const at = K.at(item, deck, t), i = at.list[at.k];
            if (at.tr.d > 0 && at.since < at.tr.d) {
                D.drawTransition(ctx, deck, at.list[at.k - 1], i, at.since / at.tr.d, at.tr, rect, { time: at.since, dpr: px });
            } else {
                const since = at.since - at.tr.d, slide = D.slideOf(deck, i);
                const settled = since >= D.settleTime(slide) + 0.05;
                if (settled && !D.slideMoves(deck, i)) {
                    ctx.drawImage(still(item, deck, i, Math.max(2, Math.round(sw * px)), Math.max(2, Math.round(sh * px))), rect[0], rect[1], sw, sh);
                } else {
                    D.drawSlide(ctx, deck, i, rect, { t: since, time: since });
                }
            }
        }
        ctx.restore();
    };

    function waiting(g, rect, err, u) {
        const [x, y, w, h] = rect;
        g.fillStyle = '#1f2937';
        g.fillRect(x, y, w, h);
        g.fillStyle = err ? '#fca5a5' : '#cbd5e1';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.font = '600 ' + Math.max(10, Math.round(Math.min(w / 18, 34 * u))) + 'px "Plus Jakarta Sans", system-ui, sans-serif';
        g.fillText(err ? (err.message || 'The deck did not load.') : 'Getting the slides…', x + w / 2, y + h / 2, w * 0.9);
    }

    // the picture is drawn again as slides, pictures and fonts come in
    D.onChange(() => {
        if (!st.p) return;
        if (st.p.tracks.some((tr) => tr.items.some((i) => i.type === 'deck'))) E.redraw();
        thumbsChanged();
    });

    /** A finished video waits for its decks, their pictures and fonts. */
    const wasReady = E.assetsReady;
    E.assetsReady = async function () {
        await wasReady.apply(this, arguments);
        const seen = new Map();
        for (const track of st.p.tracks) {
            if (track.hidden) continue;
            for (const item of track.items) if (item.type === 'deck' && item.deck && item.deck.src) seen.set(item.deck.src, item.deck.name || 'Deck');
        }
        for (const [src, name] of seen) {
            try {
                await D.whenReady(src, 20000);
            } catch (e) {
                throw new Error('The deck “' + name + '” did not load (' + ((e && e.message) || 'no answer') + '). Check the internet, then try again.');
            }
        }
    };

    // ------------------------------------------------------------------
    // The Decks tab (left)
    // ------------------------------------------------------------------

    let list = null, listAt = 0, loading = null, failed = '', panelBox = null;
    function fetchList(fresh) {
        if (!C.decks || !C.decks.list) return Promise.resolve([]);
        if (list && !fresh && performance.now() - listAt < 30000) return Promise.resolve(list);
        if (!loading) {
            loading = Studio.get(C.decks.list).then((res) => {
                list = (res.data && res.data.decks) || [];
                listAt = performance.now();
                failed = '';
                return list;
            }).catch((e) => {
                failed = (e && e.message) || 'Your decks did not load.';
                return list || [];
            }).finally(() => (loading = null));
        }
        return loading;
    }
    const cardDeck = (c) => ({ id: 'card' + c.id, w: c.width, h: c.height, version: c.version, doc: { slides: c.first ? [c.first] : [] } });
    const useOf = (c) => ({ k: 'deck', v: { did: c.id, src: c.playUrl, name: c.name, w: c.width, h: c.height, n: c.slides } });
    const editUrl = (did) => (C.decks && C.decks.page ? C.decks.page.replace(/\/$/, '') + '/' + encodeURIComponent(did) + '/edit' : '');

    K.panel = function (box) {
        panelBox = box;
        const page = C.decks && C.decks.page;
        let html = '<h2>Decks</h2>';
        if (!C.decks) {
            box.innerHTML = html + '<p class="ed-hint">Decks are not open for this account.</p>';
            return;
        }
        if (!list && !failed) {
            box.innerHTML = html + '<p class="ed-hint ed-dk-wait">' + ic('loader-circle', 'spin') + ' Getting your decks…</p>';
            fetchList().then(() => P().tab === 'decks' && K.panel(box));
            return;
        }
        html += '<p class="ed-hint">Slides you made in LemonJuice. Click one to put it on the video at the playhead, or drag it onto the timeline. Then pick its slides on the right.</p>';
        if (failed && !(list && list.length)) {
            html += '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(failed) + '</span></p><button type="button" class="ed-btn is-wide" data-dk-refresh>' + ic('repeat') + 'Try again</button>';
        } else if (!list.length) {
            html += '<div class="ed-dk-empty">' + ic('gallery-horizontal-end') + '<p>You have no decks yet.</p></div>';
        } else {
            if (list.length > 6) html += '<label class="ed-row">Find<input type="search" id="edDkFind" placeholder="A deck’s name" autocomplete="off"></label>';
            html += '<div class="ed-grid is-two ed-dk-grid">' + list.map((c) => '<button type="button" class="ed-tile ed-dk-tile" draggable="true" data-use="' + esc(JSON.stringify(useOf(c))) + '" data-dk-name="' + esc(String(c.name || '').toLowerCase()) + '" data-dk-card="' + c.id + '" title="' + esc(c.name) + '">'
                + '<canvas width="200" height="112"></canvas><span>' + esc(c.name) + '<small>' + c.slides + (c.slides === 1 ? ' slide' : ' slides') + ' · ' + esc(c.size || '') + '</small></span></button>').join('') + '</div>';
        }
        html += '<div class="ed-two ed-dk-more">' + (page ? '<a class="ed-btn" href="' + esc(page) + '" target="_blank" rel="noopener">' + ic('plus') + 'Make a deck</a>' : '') + '<button type="button" class="ed-btn" data-dk-refresh>' + ic('repeat') + 'Refresh</button></div>'
            + '<p class="ed-hint">Changed a deck? Press Refresh here, then <b>Get the latest changes</b> on its layer.</p>';
        box.innerHTML = html;
        paintCards(box);
        box.querySelectorAll('[data-dk-refresh]').forEach((b) => (b.onclick = () => {
            b.disabled = true;
            fetchList(true).then(() => P().tab === 'decks' && K.panel(box));
        }));
        const find = box.querySelector('#edDkFind');
        if (find) find.oninput = () => {
            const q = find.value.trim().toLowerCase();
            box.querySelectorAll('[data-dk-card]').forEach((el) => (el.hidden = !!q && !el.getAttribute('data-dk-name').includes(q)));
        };
    };
    const P = () => Studio.Panels || {};
    function paintCards(box) {
        box.querySelectorAll('[data-dk-card]').forEach((el) => {
            const c = (list || []).find((x) => String(x.id) === el.getAttribute('data-dk-card'));
            const cv = el.querySelector('canvas');
            if (c && cv) D.thumb(cardDeck(c), 0, 200, cv);
        });
    }

    // ------------------------------------------------------------------
    // Its settings (right)
    // ------------------------------------------------------------------

    if (I && I.extend) {
        const { OWN, SPECIAL, ACTS, parts: H } = I.extend;

        OWN.deck = function (item, track) {
            const d = item.deck || {}, deck = D.fromLink(d.src), err = D.linkError(d.src);
            let pick = '';
            if (deck) {
                const n = D.count(deck), on = new Set(K.slidesOf(item, deck));
                pick = '<div class="ed-field"><span>Slides it shows <small>(' + on.size + ' of ' + n + ')</small></span></div><div class="ed-dk-slides">'
                    + Array.from({ length: n }, (_, i) => '<button type="button" class="ed-dk-slide' + (on.has(i) ? ' is-on' : '') + '" data-dk-slide="' + i + '" aria-pressed="' + on.has(i) + '" title="Slide ' + (i + 1) + (on.has(i) ? ': click to leave it out' : ': click to show it') + '"><canvas data-dk-thumb="' + i + '"></canvas><b>' + (i + 1) + '</b></button>').join('')
                    + '</div>' + H.hint('Click a slide to leave it out or put it back. Double-click one to go to it.')
                    + (on.size < n ? '<button type="button" class="ed-btn is-wide" data-dk-all>' + ic('check') + 'Every slide</button>' : '');
            } else if (err) {
                pick = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(err.message || 'The deck did not load.') + '</span></p>';
            } else {
                pick = '<p class="ed-hint" data-dk-wait>' + ic('loader-circle', 'spin') + ' Getting the slides…</p>';
            }
            const trs = Object.assign({ '': 'Each slide’s own' }, D.TRANSITIONS, { none: 'None (straight cut)' });
            const fits = deck && Math.abs(K.lengthFor(item, deck) - R.len(item)) > 0.05 && !item.whole;
            return H.group('Deck', '<div class="ed-now">' + ic('gallery-horizontal-end') + '<b title="' + esc(d.name || 'Deck') + '">' + esc(d.name || 'Deck') + '</b></div>' + pick
                + H.slide('Seconds per slide', '@dkper', 1, 30, 0.5, 5, 's')
                + (fits ? H.act('dk-time', 'move-horizontal', 'Make its time fit its slides', 'is-wide', 'Its bar ends as its last slide does') : '')
                + H.pick('Between slides', 'deck.tr', trs, '') + (d.tr && d.tr !== 'none' ? H.slide('Takes', 'deck.trd', 0.2, 2, 0.05, 0.7, 's') : ''))
                + H.group('Look', H.slide('Round corners', 'deck.rad', 0, 1, 0.01, 0, 'pct') + H.check('Shadow', 'shadow')
                    + H.act('dk-fit', 'proportions', 'Fit the box to the slides', 'is-wide', 'After stretching it: the box hugs the slides again') + H.act('dk-full', 'maximize', 'As big as the video', 'is-wide'))
                + H.group('Its slides', H.act('dk-latest', 'refresh-cw', 'Get the latest changes', 'is-wide', 'Changed the deck? Its slides here become the new ones') + (d.did && editUrl(d.did) ? H.act('dk-edit', 'pencil', 'Change the slides', 'is-wide', 'Opens the deck in a new tab') : ''))
                + H.place(item) + H.timing(item) + H.layer(item, track);
        };

        SPECIAL['@dkper'] = {
            get: (i) => perOf(i),
            set(i, v) {
                const deck = D.fromLink(i.deck.src);
                i.deck.per = Math.round(clamp(Number(v) || 5, 0.5, 600) * 100) / 100;
                // the bar ends as its last slide does
                if (!i.whole) i.out = i.in + K.lengthFor(i, deck) * (i.speed || 1);
            },
        };

        const fitIn = (a) => {
            const A = st.p.width / st.p.height;
            return a >= A ? { w: 1, h: A / a } : { w: a / A, h: 1 };
        };
        const aspect = (i) => {
            const deck = D.fromLink(i.deck.src);
            return deck && deck.w && deck.h ? deck.w / deck.h : (Number(i.deck.w) || 1920) / (Number(i.deck.h) || 1080);
        };
        Object.assign(ACTS, {
            'dk-time': (i) => E.change(() => {
                i.out = i.in + K.lengthFor(i, D.fromLink(i.deck.src)) * (i.speed || 1);
                delete i.whole;
            }),
            'dk-fit': (i) => E.change(() => {
                const pose = E.poseNow(i), a = aspect(i), A = st.p.width / st.p.height;
                const h = (pose.h > 0 ? pose.h : pose.w) || 1, w = pose.w || 1;
                // the box shrinks to the slides it shows
                if (w / h * A > a) E.setPose(i, { w: (h * a) / A, h });
                else E.setPose(i, { w, h: (w * A) / a });
            }),
            'dk-full': (i) => E.change(() => E.setPose(i, Object.assign({ x: 0.5, y: 0.5, rot: 0 }, fitIn(aspect(i))))),
            'dk-edit': (i) => {
                const url = editUrl(i.deck.did);
                if (url) window.open(url, '_blank', 'noopener');
            },
            'dk-latest': (i) => latest(i),
        });
    }

    async function latest(item) {
        const did = item.deck.did;
        await fetchList(true);
        if (failed) return ui.toast('error', failed);
        const c = (list || []).find((x) => String(x.id) === String(did));
        if (!c) return ui.toast('error', 'This deck is not in your account any more.');
        const before = D.fromLink(item.deck.src), had = before ? D.count(before) : 0;
        const showedAll = !before || K.slidesOf(item, before).length >= had;
        E.change(() => {
            Object.assign(item.deck, { src: c.playUrl, name: c.name, w: c.width, h: c.height });
            // it showed every slide: it shows the new ones too
            if (showedAll) item.deck.slides = Array.from({ length: Math.max(1, c.slides) }, (_, k) => k);
        });
        if (P().tab === 'decks' && panelBox) K.panel(panelBox);
        ui.toast('success', 'The deck’s latest slides are in.');
    }

    // the slide pictures in the settings, and clicks on them
    let bound = null;
    function insBox() {
        return document.getElementById('edIns');
    }
    function paintThumbs() {
        const box = insBox(), f = E.selected();
        if (!box || !f || f.item.type !== 'deck') return;
        const deck = D.fromLink(f.item.deck.src);
        if (!deck) return;
        box.querySelectorAll('canvas[data-dk-thumb]').forEach((cv) => D.thumb(deck, Number(cv.getAttribute('data-dk-thumb')), 120, cv));
    }
    function thumbsChanged() {
        const box = insBox(), f = E.selected();
        if (box && f && f.item.type === 'deck') {
            // the deck came in while its settings said it was on its way
            if (box.querySelector('[data-dk-wait]') && (D.fromLink(f.item.deck.src) || D.linkError(f.item.deck.src))) I.draw();
            else paintThumbs();
        }
        if (panelBox && P().tab === 'decks' && panelBox.isConnected) paintCards(panelBox);
    }
    function bind(box) {
        if (bound === box) return;
        bound = box;
        box.addEventListener('click', (e) => {
            const b = e.target.closest && e.target.closest('[data-dk-slide], [data-dk-all]');
            const f = E.selected();
            if (!b || !f || f.item.type !== 'deck' || f.track.locked) return;
            const item = f.item, deck = D.fromLink(item.deck.src);
            if (!deck) return;
            const n = D.count(deck), now = K.slidesOf(item, deck);
            let next;
            if (b.hasAttribute('data-dk-all')) next = Array.from({ length: n }, (_, k) => k);
            else {
                const i = Number(b.getAttribute('data-dk-slide'));
                next = now.includes(i) ? now.filter((x) => x !== i) : [...now, i].sort((x, y) => x - y);
                if (!next.length) return ui.toast('info', 'It shows one slide at least.');
            }
            E.change(() => {
                item.deck.slides = next;
                if (!item.whole) item.out = item.in + K.lengthFor(item, deck) * (item.speed || 1);
            });
        });
        box.addEventListener('dblclick', (e) => {
            const b = e.target.closest && e.target.closest('[data-dk-slide]');
            const f = E.selected();
            if (!b || !f || f.item.type !== 'deck') return;
            const deck = D.fromLink(f.item.deck.src), list = K.slidesOf(f.item, deck), k = list.indexOf(Number(b.getAttribute('data-dk-slide')));
            if (k < 0) return;
            const at = k * perOf(f.item) - (Number(f.item.deck.t0) || 0);
            if (at >= 0 && at < R.len(f.item)) E.seek(f.item.start + at + Math.min(0.75, perOf(f.item) / 2));
        });
    }
    if (I && I.draw) {
        const wasDraw = I.draw;
        I.draw = function () {
            const out = wasDraw.apply(this, arguments);
            const box = insBox();
            if (box) {
                bind(box);
                paintThumbs();
            }
            return out;
        };
    }
})();
