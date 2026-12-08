/*
 * Meetly meeting room: the free layout's hands-on part. With "Free" picked
 * under Studio → Layout & look (or in a Studio People box), a host drags a
 * picture on the stage to move it, and drags its bottom-right corner to
 * resize it (it keeps its shape). Pictures snap to the stage's edges, its
 * margins and its middle. A click without a drag still opens the picture's
 * menu.
 *
 * While dragging, only this browser redraws (Meet.stage.drag); letting go
 * saves every picture's spot in the scene (scene.free), so everyone, and the
 * recording, sees the same arrangement. The outline and the corner grip are
 * on a layer over the stage, never in the recording.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet.stage;
    const stageEl = document.getElementById('mtStage');
    const boxEl = document.getElementById('mtStageBox');
    if (!S || !stageEl || !boxEl) return;

    const clamp = (v, lo, hi) => Math.max(lo, Math.min(Math.max(lo, hi), v));
    const MIN_W = 0.08; // the smallest picture: 8% of its box's width
    const r4 = (v) => Math.round(v * 10000) / 10000;
    let drag = null, movedAt = 0;

    const sel = document.createElement('div');
    sel.className = 'mt-arrange-sel';
    sel.hidden = true;
    sel.innerHTML = '<i class="mt-arrange-grip" aria-hidden="true"></i>';
    boxEl.appendChild(sel);

    const canArrange = () => Meet.isHost() && Meet.me.status === 'in';

    /** A pointer in stage pixels; k: stage pixels per CSS pixel. */
    function toStage(e) {
        const b = stageEl.getBoundingClientRect();
        return { x: (e.clientX - b.left) / b.width * S.W, y: (e.clientY - b.top) / b.height * S.H, k: S.W / Math.max(1, b.width) };
    }
    /** The free picture on top under the pointer, and whether the pointer is on its resize corner. */
    function pick(e) {
        if (!canArrange()) return null;
        const p = toStage(e);
        for (let i = S.hitboxes.length - 1; i >= 0; i--) {
            const h = S.hitboxes[i];
            const [x, y, w, hh] = h.rect;
            if (p.x < x || p.x > x + w || p.y < y || p.y > y + hh) continue;
            if (!h.free || !h.box) return null;
            const grip = Math.max(18 * p.k, Math.min(w, hh) * 0.14);
            return { hit: h, p, corner: p.x > x + w - grip && p.y > y + hh - grip };
        }
        return null;
    }
    /** The outline over a picture (stage pixels → the stage box's CSS pixels). */
    function outline(r, corner) {
        const b = stageEl.getBoundingClientRect(), o = boxEl.getBoundingClientRect();
        const k = b.width / S.W;
        sel.style.left = Math.round(b.left - o.left + r[0] * k) + 'px';
        sel.style.top = Math.round(b.top - o.top + r[1] * k) + 'px';
        sel.style.width = Math.round(r[2] * k) + 'px';
        sel.style.height = Math.round(r[3] * k) + 'px';
        sel.classList.toggle('is-resizing', !!corner);
        sel.hidden = false;
    }
    function hover(e) {
        const at = e ? pick(e) : null;
        if (!at) {
            sel.hidden = true;
            if (stageEl.dataset.arrange) {
                stageEl.style.cursor = '';
                delete stageEl.dataset.arrange;
            }
            return;
        }
        outline(at.hit.rect, at.corner);
        stageEl.style.cursor = at.corner ? 'nwse-resize' : 'move';
        stageEl.dataset.arrange = '1';
    }

    /** Close to an edge, a margin or the middle of the box: lands on it. */
    function snap(x, y, w, h, box, k) {
        const [bx, by, bw, bh] = box;
        const m = Math.round(bh * 0.035), t = 8 * k;
        const near = (v, list) => list.reduce((best, c) => (Math.abs(c - v) < Math.abs(best - v) ? c : best), Infinity);
        const sx = near(x, [bx, bx + m, bx + (bw - w) / 2, bx + bw - m - w, bx + bw - w]);
        const sy = near(y, [by, by + m, by + (bh - h) / 2, by + bh - m - h, by + bh - h]);
        return [Math.abs(sx - x) <= t ? sx : x, Math.abs(sy - y) <= t ? sy : y];
    }

    stageEl.addEventListener('pointerdown', (e) => {
        if (drag || (e.pointerType === 'mouse' && e.button !== 0)) return;
        const at = pick(e);
        if (!at) return;
        drag = { id: e.pointerId, key: at.hit.key, box: at.hit.box.slice(), start: at.p, rect: at.hit.rect.slice(), corner: at.corner, moved: false };
        try {
            stageEl.setPointerCapture(e.pointerId);
        } catch (err) { /* an old browser: the moves still come while over the stage */ }
        e.preventDefault();
    });
    stageEl.addEventListener('pointermove', (e) => {
        if (!drag) {
            if (e.pointerType === 'mouse') hover(e);
            return;
        }
        if (e.pointerId !== drag.id) return;
        const p = toStage(e);
        const dx = p.x - drag.start.x, dy = p.y - drag.start.y;
        if (!drag.moved && Math.hypot(dx, dy) < 5 * p.k) return;
        drag.moved = true;
        const [bx, by, bw, bh] = drag.box;
        let [x, y, w, h] = drag.rect;
        w = Math.min(w, bw);
        h = Math.min(h, bh);
        if (drag.corner) {
            const ar = h / w;
            w = clamp(w + Math.max(dx, dy / ar), bw * MIN_W, Math.min(bx + bw - x, (by + bh - y) / ar));
            h = w * ar;
        } else {
            x = clamp(x + dx, bx, bx + bw - w);
            y = clamp(y + dy, by, by + bh - h);
            [x, y] = snap(x, y, w, h, drag.box, p.k);
        }
        S.drag = { key: drag.key, box: drag.box, f: [(x - bx) / bw, (y - by) / bh, w / bw, h / bh] };
        outline([x, y, w, h], drag.corner);
        e.preventDefault();
    });
    function up(e) {
        if (!drag || e.pointerId !== drag.id) return;
        const d = drag;
        drag = null;
        if (d.moved && S.drag && e.type === 'pointerup') {
            movedAt = Date.now();
            save(d, S.drag.f);
        }
        S.drag = null;
        if (e.pointerType === 'mouse') hover(e);
        else sel.hidden = true;
    }
    stageEl.addEventListener('pointerup', up);
    stageEl.addEventListener('pointercancel', up);
    stageEl.addEventListener('pointerleave', (e) => {
        if (!drag) hover(null);
    });
    // a drag is not a click on a picture (the host's picture menu)
    stageEl.addEventListener('click', (e) => {
        if (Date.now() - movedAt < 400) {
            e.stopImmediatePropagation();
            e.preventDefault();
        }
    }, true);

    /** Saves the spots: the moved picture on top, and the others in its box exactly where they are now. */
    function save(d, f) {
        const [bx, by, bw, bh] = d.box;
        const same = (b) => !!b && Math.abs(b[0] - bx) < 1 && Math.abs(b[1] - by) < 1 && Math.abs(b[2] - bw) < 1 && Math.abs(b[3] - bh) < 1;
        const others = S.hitboxes.filter((h) => h.free && h.key !== d.key && same(h.box));
        Meet.editScene((sc) => {
            const free = sc.free && typeof sc.free === 'object' && !Array.isArray(sc.free) ? sc.free : {};
            let z = 0;
            for (const k of Object.keys(free)) z = Math.max(z, Number((free[k] || [])[4]) || 0);
            for (const h of others) {
                if (free[h.key]) continue;
                const [x, y, w, hh] = h.rect;
                free[h.key] = [r4((x - bx) / bw), r4((y - by) / bh), r4(w / bw), r4(hh / bh), 0];
            }
            free[d.key] = f.map(r4).concat(z + 1);
            // the spots of pictures no longer in the room are let go
            const here = new Set(S.sources({ all: true }).map((s) => s.key));
            for (const k of Object.keys(free)) if (!here.has(k)) delete free[k];
            sc.free = free;
        });
    }

    // a finger drags pictures instead of scrolling the page, while there are pictures to arrange
    setInterval(() => {
        const on = canArrange() && S.hitboxes.some((h) => h.free);
        if (stageEl.classList.contains('mt-arranging') !== on) stageEl.classList.toggle('mt-arranging', on);
        if (!on && !sel.hidden && !drag) sel.hidden = true;
    }, 500);
})();
