/*
 * LemonJuice video editor: Auto reframe (Studio.AutoFrame), the window and a reframed clip's settings.
 *
 * The video gets another shape (tall, square, 4:5 or wide) and every person stays in view: each main
 * clip's own frames are looked at on this computer (Export.sourceFrames, about two a second), Studio.
 * Reframe finds the people's boxes (or faces), and the plan goes on the clip as item.reframe = { plan
 * (in the file's time), look }. The renderer draws it (R.drawMain), so the editor, the saved video and
 * everything put over it are in the new shape. Nothing leaves the computer.
 *
 * In the clip's settings (AF.inspector): the people found in it, each can be hidden or put first; the
 * look (what is around the boxes, rounded corners, space between); look again; turn it off; put the
 * boxes moved by hand back.
 *
 * On the picture (AF.handles, from E.renderHandles): each box can be picked and changed like a layer.
 * Dragged, it moves; a corner makes it bigger or smaller with its picture; a side shows more of the
 * picture or less at the same size, as far as the picture goes. Double-click it (or "Move the
 * picture") to crop it: drag the picture inside, pull any edge; all of the picture shows dimmed behind
 * it (AF.ghost, for R.drawMain). Arrow keys nudge it, Delete hides that person, Esc lets go. What is
 * set is the tile's hand (studio-reframe.js), given to the same person wherever the same people are on
 * screen, in every reframed clip of that file, in one step to undo.
 *
 * AI clips' "Everyone in view" uses AF.editPlan(a, b, opts): a plan in the edit's time for one clip's
 * stretch, from the same remembered looks, so a clip saved tall keeps everyone in it (AF.covers says
 * whether a plan still covers a clip whose ends moved; AF.LOOK() is the look used).
 *
 * A paid plan's feature, like every AI feature (C.aiClips.plan).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, Store, Export: X, Reframe: RF, esc } = Studio;
    const { st, ui, C, ic } = E;
    const AF = Studio.AutoFrame = {};
    const KEY = 'meetly.editor.autoframe';

    const SHAPES = [
        { k: 'tall', w: 1080, h: 1920, name: 'Tall 9:16', for: 'Reels, TikTok, Shorts', icon: 'smartphone' },
        { k: 'square', w: 1080, h: 1080, name: 'Square 1:1', for: 'Feed posts', icon: 'square' },
        { k: 'portrait', w: 1080, h: 1350, name: 'Portrait 4:5', for: 'Instagram and Facebook feed', icon: 'rectangle-vertical' },
        { k: 'wide', w: 1920, h: 1080, name: 'Wide 16:9', for: 'YouTube, Facebook, TV', icon: 'monitor' },
    ];
    const BACKS = [['auto', 'Colour around the boxes'], ['blur', 'Blurred video'], ['black', 'Black']];
    let busy = false;
    AF.busy = () => busy;

    const paid = () => !!(C.aiClips && C.aiClips.plan);
    const prefs = () => {
        try {
            return JSON.parse(localStorage.getItem(KEY) || '{}');
        } catch (e) {
            return {};
        }
    };
    const clips = () => E.main().items.filter((i) => i.type === 'video');
    /** The shape the video should get: the one it has when its clips are of another, else the other way round. */
    const suggested = (item) => {
        const m = E.media(item || clips()[0]) || {}, now = st.p.width / st.p.height, own = m.width ? m.width / m.height : 16 / 9;
        if (Math.abs(now - own) > 0.02) return SHAPES.find((s) => Math.abs(s.w / s.h - now) < 0.01) || { k: 'now', w: st.p.width, h: st.p.height };
        return own > 1 ? SHAPES[0] : SHAPES[3];
    };
    /** The frame size of a shape at the video's sharpness now (its short side). */
    const sizeOf = (s) => {
        const short = Math.min(st.p.width, st.p.height) >= 1000 ? Math.min(2160, Math.min(st.p.width, st.p.height)) : 720, k = short / Math.min(s.w, s.h);
        return [Math.round((s.w * k) / 2) * 2, Math.round((s.h * k) / 2) * 2];
    };

    // ------------------------------------------------------------------
    // Looking at the clips
    // ------------------------------------------------------------------

    const plans = new Map(); // mediaId:a:b -> plan (this visit; the browser keeps them too)
    /** One stretch of a file looked at (or remembered). */
    async function study(mediaId, a, b, signal, onProgress, fresh) {
        const key = mediaId + ':' + a.toFixed(2) + ':' + b.toFixed(2);
        if (plans.has(key) && !fresh) return plans.get(key);
        const kept = fresh ? null : await Store.get('kv', 'reframe:' + key).catch(() => null);
        if (kept && kept.v === 1 && kept.parts) {
            plans.set(key, kept);
            return kept;
        }
        const m = M.items.get(mediaId) || {};
        // two pictures a second (one for a long one), then every frame where one part gives way to the next
        const step = b - a > 900 ? 1 : 0.5, times = [];
        for (let t = a + Math.min(0.1, (b - a) / 2); t < b - 0.02; t += step) times.push(Math.round(t * 1000) / 1000);
        if (!times.length) times.push(a);
        const plan = await RF.analyze((ts, each) => X.sourceFrames(mediaId, ts, each, { signal }), times, { signal, fps: m.fps > 0 ? Math.min(60, m.fps) : 30, onProgress });
        plans.set(key, plan);
        Store.put('kv', 'reframe:' + key, plan).catch(() => null);
        return plan;
    }

    /** The stretches of each file the clips show (touching ones joined): [{ mediaId, a, b, items }]. */
    function stretches(list) {
        const byFile = new Map();
        for (const it of list) {
            if (!byFile.has(it.mediaId)) byFile.set(it.mediaId, []);
            byFile.get(it.mediaId).push(it);
        }
        const out = [];
        for (const [mediaId, items] of byFile) {
            const sorted = items.slice().sort((p, q) => p.in - q.in);
            let cur = null;
            for (const it of sorted) {
                if (cur && it.in <= cur.b + 1) {
                    cur.b = Math.max(cur.b, it.out);
                    cur.items.push(it);
                } else out.push((cur = { mediaId, a: it.in, b: it.out, items: [it] }));
            }
        }
        return out;
    }

    /** A main clip whose picture fills the frame just as its file is (no crop, zoom, turn or flip): its file's boxes are the frame's. */
    function exact(item) {
        const m = E.media(item), c = item.crop || {};
        if (!m || !m.width || item.type !== 'video' || item.reframe) return false;
        if ((c.l || 0) + (c.r || 0) + (c.t || 0) + (c.b || 0) > 0.001) return false;
        if ((Number(item.zoom) || 1) !== 1 || Number(item.rot) || item.flipX || item.flipY || (item.motion && item.motion.type && item.motion.type !== 'none')) return false;
        return Math.abs(m.width / m.height - st.p.width / st.p.height) < 0.01;
    }

    /**
     * A plan in the edit's time for a stretch of it (an AI clip, saved in another shape): each main clip
     * shown there is looked at in its file (remembered, like Auto reframe's), its parts moved to where the
     * clip sits in the edit. A clip that does not fill the frame as its file is shows whole on a blur.
     * opts: { signal, onProgress(n, of), margin (s looked at past each end, default 10) }.
     */
    AF.editPlan = async function (a, b, opts) {
        opts = opts || {};
        const margin = opts.margin === undefined ? 10 : opts.margin, sp = (it) => Number(it.speed) || 1;
        const shown = E.main().items.filter((it) => it.start < b + margin && R.end(it) > a - margin).sort((p, q) => p.start - q.start);
        const need = shown.map((it) => {
            const s = Math.max(a - margin, it.start), e = Math.min(b + margin, R.end(it));
            return { it, s, e, sa: it.in + (s - it.start) * sp(it), sb: it.in + (e - it.start) * sp(it), ok: exact(it) };
        }).filter((x) => x.e - x.s > 0.05);
        const total = need.filter((x) => x.ok).reduce((n, x) => n + x.sb - x.sa, 0) || 1;
        let done = 0, shape = null;
        const parts = [];
        for (const x of need) {
            if (!x.ok) {
                parts.push({ a: x.s, b: x.e, tiles: [], sharp: null });
                continue;
            }
            // whole five seconds of the file, so the next look at a stretch nearby is remembered
            const m = M.items.get(x.it.mediaId) || {}, end = m.duration > 0 ? m.duration : x.it.out;
            const fa = Math.max(0, Math.floor(x.sa / 5) * 5), fb = Math.min(end, Math.ceil(x.sb / 5) * 5);
            const plan = await study(x.it.mediaId, fa, Math.max(fb, fa + 0.5), opts.signal, (n, of) => opts.onProgress && opts.onProgress(done + (x.sb - x.sa) * (n / of), total));
            done += x.sb - x.sa;
            const mine = RF.slice(plan, x.sa, x.sb);
            shape = shape || (plan && plan.w ? { w: plan.w, h: plan.h } : null);
            for (const p of (mine && mine.parts) || [{ a: x.sa, b: x.sb, tiles: [], sharp: null }]) {
                parts.push(Object.assign({}, JSON.parse(JSON.stringify(p)), { a: x.s + (p.a - x.sa) / sp(x.it), b: x.s + (p.b - x.sa) / sp(x.it) }));
            }
        }
        if (opts.onProgress) opts.onProgress(total, total);
        const w = shape ? shape.w : st.p.width, h = shape ? shape.h : st.p.height;
        parts.forEach((p) => {
            p.w = p.w || w;
            p.h = p.h || h;
        });
        return { v: 1, w, h, a: a - margin, b: b + margin, parts: parts.sort((p, q) => p.a - q.a) };
    };
    /** Whether an edit-time plan covers a stretch (its ends moved a little are still in it). */
    AF.covers = (plan, a, b) => !!(plan && plan.parts && plan.a <= a + 0.01 && plan.b >= b - 0.01);
    AF.LOOK = () => Object.assign({}, RF.LOOK, (() => {
        const p = prefs();
        return { bg: BACKS.some((x) => x[0] === p.bg) ? p.bg : 'auto', round: p.round !== false, gap: p.gap !== false };
    })());

    // ------------------------------------------------------------------
    // The window
    // ------------------------------------------------------------------

    /** opts: { item (only this clip) }. */
    AF.open = async function (opts) {
        opts = opts || {};
        if (busy || E.busy) return;
        E.pause();
        if (!paid()) {
            return ui.dialog('<h2>' + ic('sparkles') + ' Auto reframe</h2><p>Make a wide video tall (or a tall one wide) with everyone still in view: LemonJuice finds each person’s box or face and arranges them to fill the new shape.</p>'
                + '<p class="ed-hint">' + ic('info') + '<span>Auto reframe comes with a paid plan, like every AI feature. On ' + esc(C.plan || 'your plan') + ', choose the shape in Frame and use Blurred edges.</span></p>'
                + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Not now</button>' + (C.routes.billing ? '<a class="ed-btn is-main" href="' + esc(C.routes.billing) + '" target="_blank" rel="noopener">' + ic('sparkles') + 'See the plans</a>' : '') + '</div>');
        }
        const all = clips();
        if (!all.length) return ui.toast('info', 'Put a video on the timeline first.');
        const gone = all.filter((i) => !M.has(i.mediaId));
        if (gone.length) return ui.toast('error', 'First find the missing file “' + E.nameOf(gone[0]) + '” (Media, on the left).');
        const was = prefs(), first = suggested(opts.item);
        const o = {
            shape: first.k, bg: BACKS.some((b) => b[0] === was.bg) ? was.bg : 'auto', round: was.round !== false, gap: was.gap !== false,
            only: !!opts.item,
        };
        let stopper = null;
        await ui.dialog('<div id="edAfBox"></div>', (d, close) => {
            d.classList.add('is-autoframe');
            const box = d.querySelector('#edAfBox');
            const shapeNow = () => SHAPES.find((s) => s.k === o.shape) || first;
            const form = () => {
                const list = SHAPES.slice();
                if (first.k === 'now') list.unshift({ k: 'now', w: first.w, h: first.h, name: 'As the video is now', for: first.w + ' × ' + first.h, icon: 'film' });
                const count = o.only ? 1 : all.length, length = (o.only ? [opts.item] : all).reduce((n, i) => n + R.len(i), 0);
                box.innerHTML = '<h2>' + ic('sparkles') + ' Auto reframe</h2>'
                    + '<p>Your video gets a new shape, and everyone stays in view. In a call recording each person’s box is found and the boxes are arranged to fill the shape, cropped cleanly around the faces; one person is followed by their face; bumpers and slides on a blurred backdrop are cut out whole.</p>'
                    + '<h3>The new shape</h3><div class="ed-list ed-afshapes">' + list.map((s) => '<button type="button" data-shape="' + s.k + '" class="' + (s.k === o.shape ? 'is-on' : '') + '"><i class="shape"><em style="aspect-ratio:' + s.w + '/' + s.h + '"></em></i><span><b>' + esc(s.name) + '</b><small>' + esc(s.for) + '</small></span></button>').join('') + '</div>'
                    + '<h3>Around the boxes</h3><div class="ed-seg" data-g="bg">' + BACKS.map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (o.bg === v ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div>'
                    + '<label class="ed-check"><input type="checkbox" data-o="round"' + (o.round ? ' checked' : '') + '> Rounded corners</label>'
                    + '<label class="ed-check"><input type="checkbox" data-o="gap"' + (o.gap ? ' checked' : '') + '> Space between the boxes</label>'
                    + (opts.item && all.length > 1 ? '<h3>Which clips</h3><div class="ed-seg" data-g="only"><button type="button" data-v="0" class="' + (o.only ? '' : 'is-on') + '">Every clip (' + all.length + ')</button><button type="button" data-v="1" class="' + (o.only ? 'is-on' : '') + '">Only this clip</button></div>' : '')
                    + '<p class="ed-hint">' + ic('lock') + '<span>The video is looked at here, on your computer: nothing is uploaded and no AI credits are used. ' + (count === 1 ? 'Its' : 'The ' + count + ' clips’') + ' ' + Studio.time(length) + ' take a little while (about a minute for every few minutes of video). The first time, the face finder (about 2 MB) is downloaded once.</span></p>'
                    + '<p class="ed-hint">' + ic('undo-2') + '<span>Ctrl Z puts everything back. Afterwards, click a box on the picture to move it, make it bigger or smaller, or crop it; the clip’s settings on the right hide someone or put someone first.</span></p>'
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="go">' + ic('sparkles') + '<span>Reframe</span></button></div>';
            };
            const working = (say, p) => {
                box.innerHTML = '<h2>' + ic('sparkles') + ' Reframing</h2><p id="edAfSay" role="status">' + esc(say) + '</p><div class="ed-bar"><i style="width:' + Math.round(p * 100) + '%"></i></div>'
                    + '<p class="ed-hint">' + ic('info') + '<span>Keep this tab open. The video stays on your computer.</span></p><div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
            };
            const progress = (say, p) => {
                const s = box.querySelector('#edAfSay'), bar = box.querySelector('.ed-bar i');
                if (!s) return working(say, p);
                s.textContent = say;
                bar.style.width = Math.round(Math.max(0, Math.min(1, p)) * 100) + '%';
                document.title = Math.round(p * 100) + '% · Auto reframe · ' + st.name;
            };
            const go = async () => {
                const shape = shapeNow(), [W, H] = shape.k === 'now' ? [st.p.width, st.p.height] : sizeOf(shape);
                const look = { bg: o.bg, round: o.round, gap: o.gap };
                try {
                    localStorage.setItem(KEY, JSON.stringify(look));
                } catch (e) { /* asked again next time */ }
                const targets = o.only ? [opts.item] : clips();
                const parts = stretches(targets), total = parts.reduce((n, p) => n + (p.b - p.a), 0) || 1;
                const signal = (stopper = { aborted: false });
                busy = E.busy = true;
                working('Getting the face finder ready…', 0);
                const found = new Map();
                try {
                    await RF.faces();
                    let done = 0;
                    for (let i = 0; i < parts.length; i++) {
                        const p = parts[i];
                        const label = parts.length > 1 ? 'Looking at part ' + (i + 1) + ' of ' + parts.length : 'Looking at the video';
                        progress(label + '…', done / total);
                        const plan = await study(p.mediaId, p.a, p.b, signal, (n, of) => progress(label + ' · ' + Math.round((n / of) * 100) + '%', (done + (p.b - p.a) * (n / of) * 0.9) / total), !!opts.fresh);
                        found.set(p, plan);
                        done += p.b - p.a;
                    }
                } catch (e) {
                    busy = E.busy = false;
                    document.title = st.name + ' · Video editor';
                    if (e instanceof RF.Stop || e instanceof X.Stop || signal.aborted) return form();
                    console.error('Auto reframe', e);
                    box.innerHTML = '<div class="ed-done">' + ic('triangle-alert') + '<h2>It could not be reframed</h2><p>' + esc(/fetch|import|network/i.test(String(e && e.message)) ? 'The face finder could not be downloaded. Check the internet connection and try again.' : e.message || 'Something went wrong.') + '</p></div>'
                        + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Close</button><button type="button" class="ed-btn is-main" data-a="back">' + ic('repeat') + 'Try again</button></div>';
                    return;
                }
                busy = E.busy = false;
                document.title = st.name + ' · Video editor';
                // one step to undo: the shape, the clips that do not fit it (blurred edges), the reframed clips
                const reshape = Math.abs(W / H - st.p.width / st.p.height) > 0.01 || W !== st.p.width || H !== st.p.height;
                E.change(() => {
                    if (reshape) {
                        st.p.width = W;
                        st.p.height = H;
                        for (const item of E.main().items) {
                            const m = E.media(item);
                            if (!targets.includes(item)) item.fit = m && m.width && Math.abs(m.width / m.height - W / H) < 0.02 ? 'cover' : 'blur';
                        }
                    }
                    for (const [p, plan] of found) {
                        for (const item of p.items) {
                            const mine = RF.slice(plan, item.in, item.out);
                            if (mine) item.reframe = { plan: JSON.parse(JSON.stringify(mine)), look: Object.assign({}, look) };
                            else delete item.reframe;
                        }
                    }
                });
                if (reshape) {
                    st.sized = true;
                    E.fitStage();
                }
                const people = Math.max(0, ...targets.map((i) => RF.count(i.reframe && i.reframe.plan)));
                box.innerHTML = '<div class="ed-done">' + ic('circle-check') + '<h2>It’s reframed</h2><p>' + (people ? (people === 1 ? 'One person is' : people + ' people are') + ' kept in view' : 'Nobody was found in a box, so the picture shows whole on a blurred copy of itself where needed') + ', in ' + W + ' × ' + H + '. Play it to see.</p></div>'
                    + '<p class="ed-hint">' + ic('info') + '<span>Click a box on the picture to change it like a layer: drag it to move it, pull a corner to make it bigger or smaller, a side to show more or less, and double-click it to move the picture inside. Ctrl Z puts it all back.</span></p>'
                    + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn is-main" data-close autofocus>Done</button></div>';
                if (targets[0]) E.select(targets[0].id);
            };
            form();
            box.addEventListener('click', (e) => {
                const b = e.target.closest('button');
                if (!b) return;
                const g = b.closest('[data-g]');
                if (b.hasAttribute('data-shape')) {
                    o.shape = b.getAttribute('data-shape');
                    return form();
                }
                if (g) {
                    const v = b.getAttribute('data-v');
                    if (g.getAttribute('data-g') === 'only') o.only = v === '1';
                    else o[g.getAttribute('data-g')] = v;
                    return form();
                }
                const a = b.getAttribute('data-a');
                if (a === 'go') go();
                if (a === 'stop' && stopper) stopper.aborted = true;
                if (a === 'back') form();
            });
            box.addEventListener('change', (e) => {
                const k = e.target.getAttribute && e.target.getAttribute('data-o');
                if (k) o[k] = e.target.checked;
            });
        }, { stay: () => busy });
        if (stopper) stopper.aborted = true;
    };

    // ------------------------------------------------------------------
    // A reframed clip's settings (studio-inspector.js)
    // ------------------------------------------------------------------

    /** Two boxes of a picture that are mostly the same place. */
    function sameBox(a, b) {
        const ix = Math.max(0, Math.min(a.x + a.w, b.x + b.w) - Math.max(a.x, b.x)), iy = Math.max(0, Math.min(a.y + a.h, b.y + b.h) - Math.max(a.y, b.y));
        return ix * iy > 0.5 * Math.min(a.w * a.h, b.w * b.h);
    }

    /** The people (and shared screens) of a plan: the same box in different parts is one. */
    function peopleOf(plan) {
        const out = [];
        for (const part of (plan && plan.parts) || []) {
            for (const t of part.tiles || []) {
                let p = out.find((q) => q.kind === t.kind && sameBox(q, t));
                if (!p) out.push((p = { x: t.x, y: t.y, w: t.w, h: t.h, kind: t.kind, tiles: [] }));
                p.tiles.push(t);
            }
        }
        out.forEach((p) => (p.hidden = p.tiles.every((t) => t.hidden)));
        return out;
    }
    const where = (p) => {
        const cx = p.x + p.w / 2, cy = p.y + p.h / 2;
        const v = cy < 0.4 ? 'top' : cy > 0.6 ? 'bottom' : '', h = cx < 0.4 ? 'left' : cx > 0.6 ? 'right' : '';
        return [v, h].filter(Boolean).join(' ') || 'in the middle';
    };

    AF.inspector = function (item) {
        if (item.type !== 'video') return '';
        const rf = item.reframe;
        if (!rf || !rf.plan) {
            return '<details class="ed-grp" open><summary>Auto reframe</summary><div>'
                + '<button type="button" class="ed-btn is-wide" data-rf="open">' + ic('sparkles') + 'Everyone in view' + (paid() ? '' : ' <small class="ed-badge">Paid</small>') + '</button>'
                + '<p class="ed-hint">Another shape (tall, square, wide) with every person still in view, each cropped cleanly.</p></div></details>';
        }
        const people = peopleOf(rf.plan), look = Object.assign({}, RF.LOOK, rf.look || {});
        const chosen = pickedTile(item), moved = rf.plan.parts.some((part) => (part.tiles || []).some((t) => t.hand));
        let n = 0;
        const rows = people.map((p, i) => {
            const name = p.kind === 'screen' ? 'Shared screen' : 'Person ' + ++n;
            return '<div class="ed-afperson' + (p.hidden ? ' is-off' : '') + (chosen && p.tiles.includes(chosen) ? ' is-picked' : '') + '"><button type="button" class="ed-t" data-rf="eye:' + i + '" title="' + (p.hidden ? 'Show' : 'Hide') + ' ' + esc(name) + '" aria-label="' + (p.hidden ? 'Show' : 'Hide') + '">' + ic(p.hidden ? 'eye-off' : 'eye') + '</button>'
                + '<span><b>' + esc(name) + '</b><small>' + esc(where(p)) + (p.tiles.some((t) => !t.face) && p.kind !== 'screen' ? ', camera off' : '') + '</small></span>'
                + (i > 0 ? '<button type="button" class="ed-t" data-rf="up:' + i + '" title="Put ' + esc(name) + ' before the one above" aria-label="Move up">' + ic('arrow-up') + '</button>' : '') + '</div>';
        }).join('');
        return '<details class="ed-grp" open><summary>Auto reframe</summary><div>'
            + '<p class="ed-now">' + ic('sparkles') + '<b>Everyone in view</b></p>'
            + (people.length ? '<div class="ed-afpeople">' + rows + '</div><p class="ed-hint">Hidden ones are left out of the whole clip; the others share the room.</p>'
                + '<p class="ed-hint">' + ic('frame') + '<span>Click a box on the picture to change it like a layer: drag it to move it, pull a corner to make it bigger or smaller, a side to show more or less. Double-click it to move the picture inside.</span></p>'
                + (moved ? '<button type="button" class="ed-btn is-wide" data-rf="hands">' + ic('rotate-ccw') + 'Put every box back</button>' : '')
                : '<p class="ed-hint">Nobody was found in a box in this clip: it shows whole on a blurred copy of itself where needed.</p>')
            + '<div class="ed-field"><span>Around the boxes</span><div class="ed-seg" data-rf-look="bg">' + BACKS.map(([v, l]) => '<button type="button" data-rf="bg:' + v + '" class="' + (look.bg === v ? 'is-on' : '') + '">' + esc(l.replace('Colour around the boxes', 'Colour')) + '</button>').join('') + '</div></div>'
            + '<label class="ed-check"><input type="checkbox" data-rf-o="round"' + (look.round ? ' checked' : '') + '> Rounded corners</label>'
            + '<label class="ed-check"><input type="checkbox" data-rf-o="gap"' + (look.gap ? ' checked' : '') + '> Space between the boxes</label>'
            + '<div class="ed-two"><button type="button" class="ed-btn" data-rf="again">' + ic('scan-face') + 'Look again</button><button type="button" class="ed-btn" data-rf="off">' + ic('x') + 'Turn it off</button></div>'
            + '</div></details>';
    };

    /** A click in those settings. */
    AF.act = function (item, what) {
        const rf = item.reframe;
        const [k, v] = String(what).split(':');
        if (k === 'open') return AF.open({ item });
        if (!rf) return;
        if (k === 'off') {
            return E.change(() => {
                delete item.reframe;
                const m = E.media(item);
                item.fit = m && m.width && Math.abs(m.width / m.height - st.p.width / st.p.height) < 0.02 ? 'cover' : 'blur';
            });
        }
        if (k === 'again') return AF.open({ item, fresh: true });
        if (k === 'bg') return E.change(() => (rf.look = Object.assign({}, rf.look, { bg: v })));
        if (k === 'hands') {
            // every box of this file's reframed clips where it was by itself
            return E.change(() => E.main().items.forEach((it) => it.mediaId === item.mediaId && it.reframe && it.reframe.plan && it.reframe.plan.parts.forEach((part) => (part.tiles || []).forEach((t) => delete t.hand))));
        }
        const people = peopleOf(rf.plan), p = people[Number(v)];
        if (!p) return;
        if (k === 'eye') {
            return E.change(() => {
                const hide = !p.hidden;
                for (const t of p.tiles) {
                    if (hide) t.hidden = true;
                    else delete t.hidden;
                }
            });
        }
        if (k === 'up' && Number(v) > 0) {
            // the order of the people, everywhere in the clip (a box picked on the picture is let go: its place changes)
            letGo();
            const order = people.slice();
            order.splice(Number(v) - 1, 0, order.splice(Number(v), 1)[0]);
            const rank = new Map();
            order.forEach((q, i) => q.tiles.forEach((t) => rank.set(t, i)));
            return E.change(() => rf.plan.parts.forEach((part) => part.tiles.sort((a, b) => (rank.has(a) ? rank.get(a) : 99) - (rank.has(b) ? rank.get(b) : 99))));
        }
    };

    /** A look's tick box in those settings. */
    AF.option = function (item, key, on) {
        if (!item.reframe) return;
        E.change(() => (item.reframe.look = Object.assign({}, item.reframe.look, { [key]: !!on })));
    };

    // ------------------------------------------------------------------
    // The boxes on the picture, each picked and changed like a layer
    // ------------------------------------------------------------------

    const pick = { id: null, pi: -1, ti: -1, crop: false }; // the box picked: its clip, part and tile
    const GRIPS = ['nw', 'ne', 'sw', 'se', 'n', 'e', 's', 'w'].map((h) => '<i class="' + h + '" data-h="' + h + '"></i>').join('');
    const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
    let layerEl = null, layerSig = '', barEl = null, barSig = '';

    /** The reframed main clip on the screen, when its boxes can be picked: its part and where each box is (px of the frame). */
    function onScreen() {
        if (!st.p || st.playing || E.busy || busy || E.before || E.cropping()) return null;
        const main = E.main();
        if (!main || main.locked || main.hidden) return null;
        const t = Math.min(st.time, Math.max(0, E.length() - 0.001));
        const item = main.items.find((i) => R.isActive(i, t));
        if (!item || item.type !== 'video' || !item.reframe || !item.reframe.plan) return null;
        const chosen = E.picked();
        if (chosen.length > 1 || (chosen.length === 1 && chosen[0].item.id !== item.id)) return null;
        const plan = item.reframe.plan, part = RF.partAt(plan, (Number(item.in) || 0) + (t - item.start) * (Number(item.speed) || 1));
        if (!part || !part.tiles) return null;
        const W = st.p.width, H = st.p.height;
        const cells = RF.cells(part, W, H, item.reframe.look).cells.filter((c) => c.ti >= 0 && part.tiles[c.ti]);
        return { item, plan, part, pi: plan.parts.indexOf(part), cells, W, H, selected: chosen.length === 1 };
    }

    /** The picked box's cell, while it is on the screen. */
    function pickedCell(now) {
        if (!now || pick.id !== now.item.id || pick.pi !== now.pi) return null;
        return now.cells.find((c) => c.ti === pick.ti) || null;
    }
    /** The picked box's tile in a clip (for the clip's settings). */
    function pickedTile(item) {
        const part = pick.id === item.id && item.reframe && item.reframe.plan && item.reframe.plan.parts[pick.pi];
        return (part && part.tiles && part.tiles[pick.ti]) || null;
    }
    function letGo(quiet) {
        if (pick.id === null) return;
        Object.assign(pick, { id: null, pi: -1, ti: -1, crop: false });
        E.redraw();
        if (!quiet) ui.inspector();
    }
    function cropping(on) {
        pick.crop = !!on;
        E.redraw();
    }
    /** While a box is cropped, its tile, for R.drawMain (all of its picture shows dimmed behind it). */
    AF.ghost = (item, part) => (pick.crop && pick.id === item.id && item.reframe && item.reframe.plan.parts.indexOf(part) === pick.pi ? pick.ti : null);

    /** "Person 2", "Shared screen": the names in the clip's settings, by tile. */
    function namesOf(item, part) {
        const people = peopleOf(item.reframe.plan), out = new Map();
        let n = 0;
        const named = people.map((p) => (p.kind === 'screen' ? 'Shared screen' : 'Person ' + ++n));
        part.tiles.forEach((t, ti) => {
            const i = people.findIndex((p) => p.tiles.includes(t));
            if (i >= 0) out.set(ti, named[i]);
        });
        return out;
    }

    /** All of a box's picture at its size (px of the frame): how far it can be uncropped. */
    const wholeOf = (c) => ({ x: c.d.x - (c.s.x * c.d.w) / c.s.w, y: c.d.y - (c.s.y * c.d.h) / c.s.h, w: c.d.w / c.s.w, h: c.d.h / c.s.h });

    /** A box as it is now, as a hand: where it goes (fractions of the frame) and what it shows (fractions of its tile). */
    function handOf(now, c) {
        const t = now.part.tiles[c.ti];
        return {
            d: { x: c.d.x / now.W, y: c.d.y / now.H, w: c.d.w / now.W, h: c.d.h / now.H },
            s: { x: (c.s.x - t.x) / t.w, y: (c.s.y - t.y) / t.h, w: c.s.w / t.w, h: c.s.h / t.h },
            z: Number(t.hand && t.hand.z) || 1,
        };
    }
    const topZ = (part) => Math.max(0, ...part.tiles.map((t) => (t.hand && Number(t.hand.z)) || 0));

    /** Two parts with the same people on screen (their boxes match one to one). */
    function sameLayout(p, q) {
        const a = (p.tiles || []).filter((t) => !t.hidden), b = (q.tiles || []).filter((t) => !t.hidden);
        return a.length === b.length && a.every((t) => b.some((u) => u.kind === t.kind && sameBox(t, u)));
    }
    /** A box set (or put back) by hand: the same person gets it wherever the same people are on screen, in every reframed clip of that file. */
    function spread(item, part, ti) {
        const t = part.tiles[ti];
        if (!t) return;
        for (const it of E.main().items) {
            if (it.mediaId !== item.mediaId || !it.reframe || !it.reframe.plan) continue;
            for (const q of it.reframe.plan.parts) {
                if (q === part || !sameLayout(part, q)) continue;
                const u = q.tiles.find((x) => !x.hidden && x.kind === t.kind && sameBox(x, t));
                if (!u) continue;
                if (t.hand) u.hand = JSON.parse(JSON.stringify(t.hand));
                else delete u.hand;
            }
        }
    }

    function layer() {
        if (layerEl && layerEl.isConnected) return layerEl;
        const box = document.getElementById('edBox');
        if (!box) return null;
        layerEl = document.createElement('div');
        layerEl.id = 'edRfBoxes';
        box.appendChild(layerEl);
        layerSig = '';
        wire(layerEl, box);
        return layerEl;
    }

    /** Draws the boxes' outlines and the picked one's handles (each time the picture's handles are). */
    AF.handles = function () {
        const el = layer();
        if (!el) return;
        const now = onScreen(), cell = pickedCell(now);
        if (pick.id !== null && !cell) {
            // played, moved to another part, hidden: let go
            Object.assign(pick, { id: null, pi: -1, ti: -1, crop: false });
            setTimeout(() => ui.inspector(), 0);
        }
        bar(now, cell);
        el.classList.toggle('is-sel', !!(now && now.selected));
        if (!now) {
            if (layerSig) {
                layerSig = '';
                el.innerHTML = '';
            }
            return;
        }
        const sig = [now.item.id, now.pi, now.cells.map((c) => c.ti).join(','), cell ? pick.ti : -1, pick.crop].join('|');
        if (sig !== layerSig) {
            layerSig = sig;
            const names = namesOf(now.item, now.part);
            el.innerHTML = (cell && pick.crop ? '<div class="ed-cropall"></div>' : '') + now.cells.map((c) => {
                const on = cell && c.ti === pick.ti;
                return '<div class="ed-rfbox' + (on ? ' ed-sel is-on' + (pick.crop ? ' is-crop' : '') : '') + '" data-ti="' + c.ti + '"><span class="ed-rfname">' + esc(names.get(c.ti) || '') + '</span>' + (on ? GRIPS : '') + '</div>';
            }).join('');
        }
        const k = E.scale || 1;
        const put = (b, d) => {
            if (!b) return;
            b.style.left = d.x * k + 'px';
            b.style.top = d.y * k + 'px';
            b.style.width = d.w * k + 'px';
            b.style.height = d.h * k + 'px';
        };
        const boxes = el.querySelectorAll('.ed-rfbox');
        now.cells.forEach((c, i) => put(boxes[i], c.d));
        if (cell && pick.crop) put(el.querySelector('.ed-cropall'), wholeOf(cell));
    };
    E.onHandles = AF.handles;

    /** The bar over the picture while a box is picked: what to do, and its buttons. */
    function bar(now, cell) {
        const stage = document.getElementById('edStage');
        if (!stage) return;
        if (!barEl || !barEl.isConnected) {
            barEl = document.createElement('div');
            barEl.id = 'edRfBar';
            barEl.className = 'ed-cropbar ed-rfbar';
            barEl.hidden = true;
            barEl.setAttribute('role', 'toolbar');
            stage.appendChild(barEl);
            barEl.addEventListener('click', barClick);
            barSig = '';
        }
        const t = cell && now.part.tiles[cell.ti], name = cell ? namesOf(now.item, now.part).get(cell.ti) || 'This box' : '';
        const sig = cell ? [now.item.id, pick.pi, pick.ti, pick.crop, !!(t && t.hand), name].join('|') : '';
        if (sig === barSig) return;
        barSig = sig;
        barEl.hidden = !cell;
        if (!cell) return;
        barEl.setAttribute('aria-label', name);
        barEl.innerHTML = pick.crop
            ? ic('crop') + '<span>Drag the picture to choose what shows in this box. Pull an edge to show more or less of it.</span><button type="button" class="ed-btn is-small is-main" data-rfbar="crop-off">' + ic('check') + 'Done</button>'
            : ic('frame') + '<span><b>' + esc(name) + '</b> Drag to move. Corners resize. Sides crop or show more.</span>'
                + '<button type="button" class="ed-btn is-small" data-rfbar="crop" title="Choose what shows in this box (or double-click it)">' + ic('crop') + 'Move the picture</button>'
                + (t && t.hand ? '<button type="button" class="ed-btn is-small" data-rfbar="back" title="Where it was by itself">' + ic('undo-2') + 'Put it back</button>' : '')
                + '<button type="button" class="ed-btn is-small" data-rfbar="hide" title="Leave ' + esc(name) + ' out of this clip (Delete)">' + ic('eye-off') + 'Hide</button>'
                + '<button type="button" class="ed-btn is-small is-main" data-rfbar="done">' + ic('check') + 'Done</button>';
    }
    function barClick(e) {
        const b = e.target.closest('[data-rfbar]');
        if (!b) return;
        const what = b.getAttribute('data-rfbar'), now = onScreen(), cell = pickedCell(now);
        if (what === 'done') return letGo();
        if (what === 'crop-off') return cropping(false);
        if (!cell) return;
        if (what === 'crop') return cropping(true);
        if (what === 'back') {
            return E.change(() => {
                delete now.part.tiles[cell.ti].hand;
                spread(now.item, now.part, cell.ti);
            });
        }
        if (what === 'hide') return hide(now, cell.ti);
    }
    /** Leaves the person in a box out of the clip (as the eye in the clip's settings does). */
    function hide(now, ti) {
        const t = now.part.tiles[ti], people = peopleOf(now.plan), i = people.findIndex((p) => p.tiles.includes(t));
        if (i < 0) return;
        const name = namesOf(now.item, now.part).get(ti) || 'They';
        letGo(true);
        AF.act(now.item, 'eye:' + i);
        ui.toast('info', name + ' is hidden in this clip. The eye in the clip’s settings, or Ctrl Z, brings them back.');
    }

    function wire(el, box) {
        el.addEventListener('pointerdown', (e) => {
            const b = e.target.closest('.ed-rfbox');
            if (!b || e.button !== 0) return;
            const now = onScreen();
            if (!now) return;
            const pt = E.point(e), hit = E.pickAt(pt);
            if (hit && hit.id !== now.item.id) return; // a layer over the box is the editor's to pick
            e.stopPropagation();
            e.preventDefault();
            const ti = Number(b.getAttribute('data-ti')), grip = e.target.closest('[data-h]');
            const again = pick.id === now.item.id && pick.pi === now.pi && pick.ti === ti;
            if (!again) Object.assign(pick, { id: now.item.id, pi: now.pi, ti, crop: false });
            if (!now.selected) E.select(now.item.id);
            else if (!again) ui.inspector();
            E.redraw();
            box.setPointerCapture(e.pointerId);
            drag(box, now, ti, pt, grip ? grip.getAttribute('data-h') : pick.crop ? 'slide' : 'move');
        });
        // the picture's own double-click (with the pointer held by the picture, it comes to it)
        box.addEventListener('dblclick', (e) => {
            const now = onScreen(), cell = pickedCell(now);
            if (!cell) return;
            const pt = E.point(e), d = cell.d;
            if (pt.x < d.x || pt.y < d.y || pt.x > d.x + d.w || pt.y > d.y + d.h) return;
            e.stopImmediatePropagation();
            cropping(!pick.crop);
        }, true);
        // a click anywhere else on the picture: no box picked
        box.addEventListener('pointerdown', (e) => {
            if (pick.id !== null && !el.contains(e.target)) letGo();
        });
        document.addEventListener('keydown', keys, true);
    }

    /** Arrow keys nudge the picked box (Shift: 10 px), Delete hides that person, Esc or Enter is done. */
    function keys(e) {
        if (pick.id === null || e.ctrlKey || e.metaKey || e.altKey) return;
        const tg = e.target, tag = tg && tg.tagName;
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (tg && tg.isContentEditable) || document.querySelector('dialog[open]')) return;
        const now = onScreen(), cell = pickedCell(now);
        if (!cell) return;
        const k = e.key, stop = () => {
            e.preventDefault();
            e.stopImmediatePropagation();
        };
        if (k === 'Escape' || k === 'Enter') {
            stop();
            return pick.crop ? cropping(false) : letGo();
        }
        if (k === 'Delete' || k === 'Backspace') {
            stop();
            return hide(now, cell.ti);
        }
        if (k.indexOf('Arrow') === 0 && !pick.crop) {
            stop();
            const step = e.shiftKey ? 10 : 1, dx = k === 'ArrowLeft' ? -step : k === 'ArrowRight' ? step : 0, dy = k === 'ArrowUp' ? -step : k === 'ArrowDown' ? step : 0;
            E.change(() => {
                const t = now.part.tiles[cell.ti], hand = handOf(now, cell);
                hand.d.x += dx / now.W;
                hand.d.y += dy / now.H;
                hand.z = topZ(now.part) + (t.hand ? 0 : 1);
                t.hand = hand;
                spread(now.item, now.part, cell.ti);
            }, { inspector: false });
        }
    }

    /**
     * Dragging a picked box. mode: 'move'; a corner (nw ne sw se): bigger or smaller with its picture
     * (Shift, or cropping: like the sides); a side (n e s w): more of the picture or less at the same
     * size; 'slide' (cropping): the picture moves inside the box.
     */
    function drag(box, now, ti, from, mode) {
        const part = now.part, t = part.tiles[ti], c = now.cells.find((x) => x.ti === ti), W = now.W, H = now.H, S = E.stageHelp;
        if (!t || !c) return;
        const was = handOf(now, c), d0 = Object.assign({}, c.d), s0 = was.s;
        // the picture's own edges, in fractions of the tile: a box can show anything of it
        const lim = { x0: -t.x / t.w, y0: -t.y / t.h, x1: (1 - t.x) / t.w, y1: (1 - t.y) / t.h };
        const px = d0.w / s0.w, py = d0.h / s0.h, least = Math.min(W, H) * 0.06, scale = E.scale || 1;
        const z = t.hand && Number(t.hand.z) === topZ(part) ? Number(t.hand.z) : topZ(part) + 1;
        // what it snaps to: the frame's edges and middle, the grid and guides, layers, the other boxes
        const tg = S ? S.targets(new Set()) : { xs: [0, W / 2, W], ys: [0, H / 2, H] };
        now.cells.forEach((o) => {
            if (o.ti === ti) return;
            tg.xs.push(o.d.x, o.d.x + o.d.w / 2, o.d.x + o.d.w);
            tg.ys.push(o.d.y, o.d.y + o.d.h / 2, o.d.y + o.d.h);
        });
        const tol = 7 / scale;
        let going = false;
        const move = (ev) => {
            const q = E.point(ev);
            let dx = q.x - from.x, dy = q.y - from.y;
            if (!going) {
                if (Math.hypot(dx, dy) * scale < 3) return;
                going = true;
                E.begin();
            }
            const snapping = !!(S && E.guides && E.guides.snap) && !ev.altKey, lines = { x: [], y: [] };
            const near = (points, list, axis) => {
                const n = snapping ? S.nearest(points, list, tol) : null;
                if (n) lines[axis].push(n.at);
                return n ? n.d : 0;
            };
            let d = Object.assign({}, d0);
            const s = Object.assign({}, s0);
            let say;
            if (mode === 'move') {
                if (ev.shiftKey) Math.abs(dx) > Math.abs(dy) ? (dy = 0) : (dx = 0);
                d.x += dx;
                d.y += dy;
                d.x += near([d.x, d.x + d.w / 2, d.x + d.w], tg.xs, 'x');
                d.y += near([d.y, d.y + d.h / 2, d.y + d.h], tg.ys, 'y');
                // a quarter of it stays in the frame, so it can always be picked again
                const keep = Math.min(d.w, d.h) * 0.25;
                d.x = clamp(d.x, keep - d.w, W - keep);
                d.y = clamp(d.y, keep - d.h, H - keep);
                say = 'x ' + Math.round(d.x + d.w / 2) + '   y ' + Math.round(d.y + d.h / 2);
            } else if (mode === 'slide') {
                s.x = clamp(s0.x - dx / px, lim.x0, Math.max(lim.x0, lim.x1 - s0.w));
                s.y = clamp(s0.y - dy / py, lim.y0, Math.max(lim.y0, lim.y1 - s0.h));
                say = 'Drag to choose what shows';
            } else {
                const hx = mode.includes('e') ? 1 : mode.includes('w') ? -1 : 0, hy = mode.includes('s') ? 1 : mode.includes('n') ? -1 : 0;
                if (hx && hy && !pick.crop && !ev.shiftKey) {
                    // a corner: the box and its picture grow or shrink together, the corner across staying put
                    const f = Math.max(least / Math.min(d0.w, d0.h), (d0.w + hx * dx) / d0.w, (d0.h + hy * dy) / d0.h);
                    const w = d0.w * f, h = d0.h * f;
                    d = { x: hx > 0 ? d0.x : d0.x + d0.w - w, y: hy > 0 ? d0.y : d0.y + d0.h - h, w, h };
                } else {
                    // a side (or any edge while cropping): more of the picture or less, at the same size
                    if (hx > 0) {
                        let edge = d0.x + d0.w + dx;
                        edge += near([edge], tg.xs, 'x');
                        d.w = clamp(edge - d0.x, least, Math.max(least, (lim.x1 - s0.x) * px));
                        s.w = d.w / px;
                    } else if (hx < 0) {
                        let edge = d0.x + dx;
                        edge += near([edge], tg.xs, 'x');
                        d.w = clamp(d0.x + d0.w - edge, least, Math.max(least, (s0.x + s0.w - lim.x0) * px));
                        d.x = d0.x + d0.w - d.w;
                        s.w = d.w / px;
                        s.x = s0.x + s0.w - s.w;
                    }
                    if (hy > 0) {
                        let edge = d0.y + d0.h + dy;
                        edge += near([edge], tg.ys, 'y');
                        d.h = clamp(edge - d0.y, least, Math.max(least, (lim.y1 - s0.y) * py));
                        s.h = d.h / py;
                    } else if (hy < 0) {
                        let edge = d0.y + dy;
                        edge += near([edge], tg.ys, 'y');
                        d.h = clamp(d0.y + d0.h - edge, least, Math.max(least, (s0.y + s0.h - lim.y0) * py));
                        d.y = d0.y + d0.h - d.h;
                        s.h = d.h / py;
                        s.y = s0.y + s0.h - s.h;
                    }
                }
                say = Math.round(d.w) + ' × ' + Math.round(d.h);
            }
            t.hand = { d: { x: d.x / W, y: d.y / H, w: d.w / W, h: d.h / H }, s, z };
            if (S) {
                S.lines(lines.x.length || lines.y.length ? lines : null);
                S.readout(say);
            }
            E.redraw();
        };
        const up = () => {
            box.removeEventListener('pointermove', move);
            box.removeEventListener('pointerup', up);
            box.removeEventListener('pointercancel', up);
            if (S) {
                S.lines(null);
                S.readout('');
            }
            if (going) {
                spread(now.item, part, ti);
                E.commit();
            }
            E.redraw();
        };
        box.addEventListener('pointermove', move);
        box.addEventListener('pointerup', up);
        box.addEventListener('pointercancel', up);
    }
})();
