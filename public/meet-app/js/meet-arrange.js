/*
 * Meetly meeting room: moving and resizing pictures on the stage. With
 * "Free" picked under Studio → Sources & layers → People layout (or in a People box), a
 * host drags any picture; in every layout, a device someone connected (a
 * phone's screen, an extra camera) is its own picture they drag the same way
 * (meet-stage.js floats it over the layout). Dragging a corner or an edge
 * resizes: a camera takes any shape (Shift keeps it) and the rest is
 * trimmed; a phone, a screen or a clip keeps its own shape, so its picture
 * is always whole with nothing beside it. Pictures snap to the stage's
 * edges, its margins and its middle. A click without a drag still opens the
 * picture's menu.
 *
 * A camera (a person's, or an extra one) can be a circle: the round button on
 * its outline, or "Make it a circle" in its menu (Meet.arrange.circle). Its
 * picture turns square, as tall as it was, and keeps that shape when resized;
 * the camera shows inside a round mask (meet-stage.js drawTile).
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
    sel.innerHTML = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'].map((k) => '<i class="mt-arrange-grip is-' + k + '" aria-hidden="true"></i>').join('');
    boxEl.appendChild(sel);
    // a camera's shape: a circle, or back to a rectangle (the picture under the pointer)
    const shapeBtn = document.createElement('button');
    shapeBtn.type = 'button';
    shapeBtn.className = 'mt-arrange-shape';
    shapeBtn.hidden = true;
    sel.appendChild(shapeBtn);
    let selHit = null;

    const canArrange = () => Meet.isHost() && Meet.me.status === 'in';

    /** A pointer in stage pixels; k: stage pixels per CSS pixel. */
    function toStage(e) {
        const b = stageEl.getBoundingClientRect();
        return { x: (e.clientX - b.left) / b.width * S.W, y: (e.clientY - b.top) / b.height * S.H, k: S.W / Math.max(1, b.width) };
    }
    /**
     * The free picture on top under the pointer, and the handle the pointer
     * is on: '' (the middle: move), or the sides it resizes (n, e, s, w, ne, ...).
     */
    function pick(e) {
        if (!canArrange()) return null;
        const p = toStage(e);
        for (let i = S.hitboxes.length - 1; i >= 0; i--) {
            const h = S.hitboxes[i];
            const [x, y, w, hh] = h.rect;
            if (p.x < x || p.x > x + w || p.y < y || p.y > y + hh) continue;
            if (!h.free || !h.box) return null;
            const grip = Math.max(14 * p.k, Math.min(w, hh) * 0.12);
            const v = p.y < y + grip ? 'n' : p.y > y + hh - grip ? 's' : '';
            const z = p.x < x + grip ? 'w' : p.x > x + w - grip ? 'e' : '';
            return { hit: h, p, corner: v + z };
        }
        return null;
    }
    const CURSOR = { n: 'ns-resize', s: 'ns-resize', e: 'ew-resize', w: 'ew-resize', ne: 'nesw-resize', sw: 'nesw-resize', nw: 'nwse-resize', se: 'nwse-resize' };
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
            selHit = null;
            if (stageEl.dataset.arrange) {
                stageEl.style.cursor = '';
                delete stageEl.dataset.arrange;
            }
            return;
        }
        selHit = at.hit;
        shape(at.hit);
        outline(at.hit.rect, at.corner);
        stageEl.style.cursor = at.corner ? CURSOR[at.corner] : 'move';
        stageEl.dataset.arrange = '1';
    }

    /** The outline's round button, for a camera: "Make it a circle" or "Make it a rectangle". */
    function shape(hit) {
        const can = S.canCircle(hit), round = can && !!hit.circle;
        sel.classList.toggle('is-circle', round);
        sel.classList.toggle('has-shape', can);
        shapeBtn.hidden = !can;
        const label = round ? 'Make it a rectangle' : 'Make it a circle';
        if (can && shapeBtn.title !== label) {
            shapeBtn.title = label;
            shapeBtn.setAttribute('aria-label', label);
            shapeBtn.innerHTML = '<i class="bx ' + (round ? 'bx-rectangle' : 'bx-circle') + '"></i>';
        }
    }
    shapeBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const hit = selHit;
        sel.hidden = true;
        selHit = null;
        if (hit && canArrange()) circle(hit, !hit.circle);
    });
    // going from the picture onto its button (or back) keeps the outline
    shapeBtn.addEventListener('pointerleave', (e) => {
        if (!drag && !(e.relatedTarget && stageEl.contains(e.relatedTarget))) hover(null);
    });

    /**
     * A picture resized by its sides c (n, e, s, w or a corner) by dx, dy,
     * kept inside its box and no smaller than MIN_W. Any shape goes (a camera
     * fills it, trimmed); keep (Shift): the shape it had.
     */
    function resize(c, r, dx, dy, box, keep) {
        const [bx, by, bw, bh] = box;
        let [x, y, w, h] = r;
        const minW = bw * MIN_W, minH = Math.max(bh * MIN_W, minW * 0.4);
        let l = x, t = y, rr = x + w, b = y + h;
        if (c.indexOf('w') >= 0) l = clamp(x + dx, bx, rr - minW);
        if (c.indexOf('e') >= 0) rr = clamp(x + w + dx, l + minW, bx + bw);
        if (c.indexOf('n') >= 0) t = clamp(y + dy, by, b - minH);
        if (c.indexOf('s') >= 0) b = clamp(y + h + dy, t + minH, by + bh);
        if (keep) {
            const ar = h / w;
            let nw = rr - l, nh = b - t;
            if (c === 'n' || c === 's') nw = nh / ar;
            else if (c === 'e' || c === 'w') nh = nw * ar;
            else if (nh / nw > ar) nw = nh / ar;
            else nh = nw * ar;
            nw = Math.min(nw, bw);
            nh = Math.min(nh, bh);
            if (c.indexOf('w') >= 0) l = rr - nw;
            else rr = l + nw;
            if (c.indexOf('n') >= 0) t = b - nh;
            else b = t + nh;
            if (l < bx) {
                rr += bx - l;
                l = bx;
            }
            if (t < by) {
                b += by - t;
                t = by;
            }
            if (rr > bx + bw) {
                l -= rr - bx - bw;
                rr = bx + bw;
            }
            if (b > by + bh) {
                t -= b - by - bh;
                b = by + bh;
            }
        }
        return [l, t, rr - l, b - t];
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
        drag = { id: e.pointerId, key: at.hit.key, box: at.hit.box.slice(), start: at.p, rect: at.hit.rect.slice(), corner: at.corner, keep: !!at.hit.keep, circle: !!at.hit.circle, moved: false };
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
        sel.classList.add('is-moving');
        const [bx, by, bw, bh] = drag.box;
        let [x, y, w, h] = drag.rect;
        w = Math.min(w, bw);
        h = Math.min(h, bh);
        if (drag.corner) {
            [x, y, w, h] = resize(drag.corner, [x, y, w, h], dx, dy, drag.box, e.shiftKey || drag.keep);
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
        sel.classList.remove('is-moving');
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
        if (!drag && !(e.relatedTarget && sel.contains(e.relatedTarget))) hover(null);
    });
    // a drag is not a click on a picture (the host's picture menu)
    stageEl.addEventListener('click', (e) => {
        if (Date.now() - movedAt < 400) {
            e.stopImmediatePropagation();
            e.preventDefault();
        }
    }, true);

    /**
     * A camera as a circle (on: a square around its middle, as tall as it
     * was) or back to a rectangle (16:9, as tall), saved like a drag.
     */
    function circle(hit, on) {
        if (!S.canCircle(hit) || !hit.box) return;
        const [bx, by, bw, bh] = hit.box;
        const [x, y, w, h] = hit.rect;
        let nw, nh;
        if (on) {
            nw = nh = Math.min(w, h);
        } else {
            nw = Math.min(bw, h * 16 / 9);
            nh = Math.min(bh, nw * 9 / 16);
        }
        const nx = clamp(x + w / 2 - nw / 2, bx, bx + bw - nw), ny = clamp(y + h / 2 - nh / 2, by, by + bh - nh);
        save({ key: hit.key, box: hit.box.slice(), circle: on }, [(nx - bx) / bw, (ny - by) / bh, nw / bw, nh / bh]);
    }
    Meet.arrange = { circle };

    /** Saves the spots: the moved picture on top (a circle stays one), and the others in its box exactly where they are now. */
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
            free[d.key] = f.map(r4).concat(d.circle ? [z + 1, 1] : [z + 1]);
            const all = S.sources({ all: true });
            // a device's spot is kept for its person too: plugged in again, it comes back there
            const dev = all.find((s) => s.key === d.key && S.isDevice(s));
            if (dev) free[S.deviceSpotKey(dev)] = free[d.key].slice();
            // the spots of pictures no longer in the room are let go (a device's, while its person is here)
            const here = new Set(all.map((s) => s.key));
            const people = new Set(all.filter((s) => s.kind === 'cam').map((s) => s.key));
            for (const k of Object.keys(free)) {
                if (here.has(k)) continue;
                if (k.indexOf('dev:') === 0 && people.has(k.split(':')[1])) continue;
                delete free[k];
            }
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
