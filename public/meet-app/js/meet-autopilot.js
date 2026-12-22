/*
 * Meetly meeting room: a pre-recorded webinar on auto-pilot (window.Meet.autopilot).
 *
 * The owner set products, calls to action, comments and banners at moments of the webinar's video (the
 * webinar's page, Auto-pilot tab; App\Services\Meet\Autopilot). Each one comes on at its moment, by the
 * video's own time, so nobody has to be there to press Show:
 *
 *   - the audience (meet-watch.js) draws them over the video it plays, from the feed's `cues`
 *   - the owner's and co-hosts' stage draws them over the video while it is on the stage (S.drawCues, from
 *     C.webinar.recorded.cues), so Record and Go live take them in too
 *
 * A cue is drawn by the same code as the hosts' own (meet-products.js, meet-comments.js, meet-cta.js and the
 * stage's banner), with the video's time for the stage's clock. One product, one comment and one banner at a
 * time (the newest); calls to action stack up as they do. Someone who comes in late sees what is on then,
 * and its entrance plays as they arrive.
 *
 *   cue {id, k: product|cta|comment|banner, at, dur (seconds of the video), ...}  see Autopilot.php
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    if (!S) return;
    const C = Meet.C || {};
    const rec = C.webinar && C.webinar.recorded;

    /** Seconds a cue is still drawn after its time, for its way out. */
    const AFTER = 1;
    const first = new Map();

    const on = (c, vt) => c && vt >= (Number(c.at) || 0) - 0.05 && vt < (Number(c.at) || 0) + (Number(c.dur) || 0) + AFTER;
    const newest = (list, k) => list.filter((c) => c.k === k).sort((a, b) => b.at - a.at)[0] || null;

    /** When its entrance plays: its moment, or now for someone who came in after it (the same cue keeps it). */
    function enter(c, vt) {
        const key = c.id + ':' + c.at;
        if (vt < c.at) {
            first.delete(key);
            return c.at;
        }
        if (!first.has(key)) first.set(key, vt > c.at + 0.7 ? vt : c.at);
        if (first.size > 300) first.delete(first.keys().next().value);
        return first.get(key);
    }

    function product(c, vt) {
        const P = Meet.products;
        const live = P && (P.list || []).find((x) => x && x.id === c.pid);
        const stock = live && live.stock !== undefined ? live.stock : c.stock;
        const until = c.at + c.dur;
        const p = {
            id: c.pid, name: c.name || '', price: c.price || '', was: c.was || '', pct: c.pct === 0 ? 0 : 1, btn: c.btn || '',
            desc: c.desc || '', code: c.code || '', img: c.img || '', url: c.url || '', short: c.short || '',
            at: enter(c, vt), until, style: c.style, look: c.look, anim: c.anim, pos: c.pos, size: c.size,
            stock: stock === null || stock === undefined ? null : Number(stock), showStock: c.showStock ? 1 : 0, stockAnim: c.stockAnim,
        };
        if (c.sale) p.sale = { price: String(c.sale), until, after: 'hide' };
        return p;
    }
    const comment = (c, vt) => ({
        key: 'ap-' + c.id, src: c.src, name: c.name || 'Viewer', body: c.body || '', pic: '', at: enter(c, vt), until: c.at + c.dur,
        style: c.style, look: c.look, anim: c.anim, pos: c.pos, size: c.size,
    });
    function cta(c) {
        const out = { id: 'ap-' + c.id, t: c.t, title: c.title || '', sub: c.sub || '', handle: c.handle || '', url: c.url || '', icon: c.icon || '', look: c.look, pos: c.pos, size: c.size, sound: true, dur: c.dur, once: c.at || 0.01 }; // once 0 reads as never
        if (c.t === 'follow') out.nets = ['youtube', 'instagram', 'tiktok', 'facebook'];
        if (c.t === 'subscribe') Object.assign(out, { like: true, logo: 'brand' });
        return out;
    }

    /**
     * Draws the cues that are on at vt (seconds into the video) on g, a canvas the stage's size. Says where a
     * product is, for clicks ({x, y, w, h, url, id}, stage pixels), or null.
     */
    function draw(g, vt, cues) {
        const list = (cues || []).filter((c) => on(c, vt));
        if (!list.length) return null;
        const p = newest(list, 'product'), cm = newest(list, 'comment'), b = newest(list, 'banner');
        const ctas = list.filter((c) => c.k === 'cta').map(cta);
        const keep = S.scene, hitBefore = S.productHit;
        let hit = null;
        S.scene = Object.assign({}, keep, {
            product: null,
            comment: cm ? comment(cm, vt) : null,
            ctas,
            banner: b && vt < b.at + b.dur ? { text: b.text, mode: b.mode, start: enter(b, vt) } : null,
        });
        try {
            if (S.scene.banner && S.drawBanner) {
                g.save();
                g.globalAlpha *= Meet.clamp((b.at + b.dur - vt) / 0.4, 0, 1); // it fades as it goes
                S.drawBanner(g, vt);
                g.restore();
            }
            if (ctas.length && S.drawCallouts) S.drawCallouts(g, vt);
            const PR = Meet.products;
            if (p && PR && PR.paint) {
                const item = product(p, vt);
                g.save();
                g.setTransform(1, 0, 0, 1, 0, 0);
                g.filter = 'none';
                const r = PR.paint(g, item, vt, null);
                g.restore();
                if (r && r.done && item.url) hit = { x: r.x, y: r.y, w: r.w, h: r.h, url: item.url, id: item.id };
            }
            if (S.scene.comment && S.drawComment) S.drawComment(g, vt);
        } catch (e) {
            hit = null; // skip this frame
        } finally {
            S.scene = keep;
            S.productHit = hitBefore;
        }
        return hit;
    }

    Meet.autopilot = {
        draw,
        /** Something is on at vt. */
        any: (cues, vt) => (cues || []).some((c) => on(c, vt)),
        /** Seconds until the next one comes on (Infinity: none). */
        nextIn(cues, vt) {
            let n = Infinity;
            for (const c of cues || []) if (c && c.at > vt) n = Math.min(n, c.at - vt);
            return n;
        },
    };

    // ------------------------------------------------------------------
    // The owner's stage: over the video while it is on the stage (meet-replay.js puts it there)
    // ------------------------------------------------------------------

    const cues = rec && Array.isArray(rec.cues) ? rec.cues : [];
    if (!cues.length) return;
    S.drawCues = function (g, t) {
        if (Meet.watch && Meet.watch.active) return;
        const item = ((S.scene && S.scene.media) || []).find((m) => m && m.id === 'recorded-video' && m.onStage !== false);
        if (!item) return;
        const vt = t - (Number(item.startedAt) || 0);
        if (vt < 0 || vt > (rec.duration || 0) + AFTER) return;
        const hit = draw(g, vt, cues);
        if (hit && !S.productHit) S.productHit = hit; // a click on it opens it here too
    };
})();
