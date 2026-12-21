/*
 * Meetly video editor: areas and shapes (Studio.R.layers), loaded after studio-fx.js.
 *
 *   - areas (item type 'blur'): a box over the picture whose inside is blurred,
 *     turned into squares, covered or enlarged, or that everything around it is
 *     blurred or darkened for. blur: { kind, strength 0..1, shape, soft 0..1, color };
 *   - shapes (item type 'shape'): shape: { key, fill, fill2, fillOn, stroke, sw,
 *     radius, shadow, drawIn (seconds a line takes to draw itself) };
 *   - R.MASKS: what a picture can be cut to (item.mask), R.BLENDS: how a layer
 *     mixes with what is under it (item.blend).
 *
 * Boxes are { x, y (centre), w, h, rot }, as fractions of the frame.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const F = R.fx;
    const L = R.layers = {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const TAU = Math.PI * 2;

    const wasVisual = R.isVisual;
    R.isVisual = (item) => wasVisual(item) || item.type === 'shape' || item.type === 'blur';

    // ------------------------------------------------------------------
    // Outlines: path(ctx, x, y, w, h) adds to the current path
    // ------------------------------------------------------------------

    function polygon(ctx, x, y, w, h, points) {
        points.forEach((p, i) => ctx[i ? 'lineTo' : 'moveTo'](x + p[0] * w, y + p[1] * h));
        ctx.closePath();
    }
    function regular(ctx, x, y, w, h, n, turn, inner) {
        const pts = [];
        const count = inner ? n * 2 : n;
        for (let i = 0; i < count; i++) {
            const r = inner && i % 2 ? inner : 1;
            const a = turn + (i / count) * TAU;
            pts.push([Math.cos(a) * r, Math.sin(a) * r]);
        }
        // stretched to fill its box
        const xs = pts.map((p) => p[0]), ys = pts.map((p) => p[1]);
        const x0 = Math.min(...xs), x1 = Math.max(...xs), y0 = Math.min(...ys), y1 = Math.max(...ys);
        polygon(ctx, x, y, w, h, pts.map((p) => [(p[0] - x0) / (x1 - x0), (p[1] - y0) / (y1 - y0)]));
    }
    function heart(ctx, x, y, w, h) {
        const px = (v) => x + v * w, py = (v) => y + v * h;
        ctx.moveTo(px(0.5), py(1));
        ctx.bezierCurveTo(px(0.12), py(0.72), px(0), py(0.52), px(0), py(0.3));
        ctx.bezierCurveTo(px(0), py(0.1), px(0.13), py(0), px(0.27), py(0));
        ctx.bezierCurveTo(px(0.38), py(0), px(0.46), py(0.06), px(0.5), py(0.17));
        ctx.bezierCurveTo(px(0.54), py(0.06), px(0.62), py(0), px(0.73), py(0));
        ctx.bezierCurveTo(px(0.87), py(0), px(1), py(0.1), px(1), py(0.3));
        ctx.bezierCurveTo(px(1), py(0.52), px(0.88), py(0.72), px(0.5), py(1));
        ctx.closePath();
    }
    function rounded(ctx, x, y, w, h, r) {
        r = Math.max(0, Math.min(r, w / 2, h / 2));
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }
    const ellipse = (ctx, x, y, w, h) => {
        ctx.moveTo(x + w, y + h / 2);
        ctx.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, TAU);
        ctx.closePath();
    };
    /** The same outline, kept as wide as it is high in the middle of the box. */
    const square = (path) => (ctx, x, y, w, h) => {
        const s = Math.min(w, h);
        path(ctx, x + (w - s) / 2, y + (h - s) / 2, s, s);
    };

    R.MASKS = {
        circle: { label: 'Circle', path: square(ellipse) },
        oval: { label: 'Oval', path: ellipse },
        rounded: { label: 'Rounded', path: (c, x, y, w, h) => rounded(c, x, y, w, h, Math.min(w, h) * 0.18) },
        square: { label: 'Square', path: square((c, x, y, w, h) => rounded(c, x, y, w, h, w * 0.08)) },
        arch: {
            label: 'Arch',
            path: (c, x, y, w, h) => {
                const r = Math.min(w / 2, h);
                c.moveTo(x, y + h);
                c.lineTo(x, y + r);
                c.ellipse(x + w / 2, y + r, w / 2, r, 0, Math.PI, TAU);
                c.lineTo(x + w, y + h);
                c.closePath();
            },
        },
        hexagon: { label: 'Hexagon', path: square((c, x, y, w, h) => regular(c, x, y, w, h, 6, 0)) },
        diamond: { label: 'Diamond', path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.5, 0], [1, 0.5], [0.5, 1], [0, 0.5]]) },
        triangle: { label: 'Triangle', path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.5, 0], [1, 1], [0, 1]]) },
        slant: { label: 'Slanted', path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.14, 0], [1, 0], [0.86, 1], [0, 1]]) },
        heart: { label: 'Heart', path: square(heart) },
        star: { label: 'Star', path: square((c, x, y, w, h) => regular(c, x, y, w, h, 5, -Math.PI / 2, 0.45)) },
        flower: {
            label: 'Flower',
            path: square((c, x, y, w, h) => {
                for (let i = 0; i <= 120; i++) {
                    const a = (i / 120) * TAU, r = 0.43 + 0.07 * Math.cos(a * 8);
                    c[i ? 'lineTo' : 'moveTo'](x + (0.5 + Math.cos(a) * r) * w, y + (0.5 + Math.sin(a) * r) * h);
                }
                c.closePath();
            }),
        },
    };

    R.BLENDS = {
        normal: 'Normal', screen: 'Lighten (removes black)', multiply: 'Darken (removes white)', overlay: 'Overlay', 'soft-light': 'Soft light', 'hard-light': 'Hard light',
        lighter: 'Add light', lighten: 'Keep the lighter', darken: 'Keep the darker', 'color-dodge': 'Glow', 'color-burn': 'Burn', difference: 'Difference',
        exclusion: 'Exclusion', luminosity: 'Light only', color: 'Colour only',
    };

    // ------------------------------------------------------------------
    // Shapes
    // ------------------------------------------------------------------

    /*
     * path(ctx, x, y, w, h, s, u): an outline to fill (and stroke when asked).
     * lines(w, h, s, u): lists of points about the middle, drawn as lines of
     * s.sw that can draw themselves. ratio: the width over the height a new one
     * gets, w: its share of the frame's width.
     */
    const arrowHead = (list, size) => {
        const a = list[list.length - 1], b = list[Math.max(0, list.length - 2)];
        const ang = Math.atan2(a[1] - b[1], a[0] - b[0]);
        const p = (d) => [a[0] - Math.cos(ang + d) * size, a[1] - Math.sin(ang + d) * size];
        return [p(0.52), a, p(-0.52)];
    };
    const curve = (n, at) => Array.from({ length: n + 1 }, (_, i) => at(i / n));

    R.SHAPES = {
        rect: { label: 'Rectangle', ratio: 1.6, path: (c, x, y, w, h, s) => rounded(c, x, y, w, h, Math.min(w, h) / 2 * clamp(Number(s.radius) || 0, 0, 1)) },
        ellipse: { label: 'Circle', ratio: 1, path: ellipse },
        triangle: { label: 'Triangle', ratio: 1.1, path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.5, 0], [1, 1], [0, 1]]) },
        diamond: { label: 'Diamond', ratio: 1, path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.5, 0], [1, 0.5], [0.5, 1], [0, 0.5]]) },
        hexagon: { label: 'Hexagon', ratio: 1.15, path: (c, x, y, w, h) => regular(c, x, y, w, h, 6, 0) },
        star: { label: 'Star', ratio: 1.05, path: (c, x, y, w, h) => regular(c, x, y, w, h, 5, -Math.PI / 2, 0.45) },
        burst: { label: 'Burst', ratio: 1, path: (c, x, y, w, h) => regular(c, x, y, w, h, 14, 0, 0.8) },
        heart: { label: 'Heart', ratio: 1.1, path: heart },
        bubble: {
            label: 'Speech bubble', ratio: 1.5,
            path: (c, x, y, w, h) => {
                const b = h * 0.8, r = Math.min(w, b) * 0.24;
                c.moveTo(x + r, y);
                c.arcTo(x + w, y, x + w, y + b, r);
                c.arcTo(x + w, y + b, x, y + b, r);
                c.lineTo(x + w * 0.42, y + b);
                c.lineTo(x + w * 0.2, y + h);
                c.lineTo(x + w * 0.24, y + b);
                c.arcTo(x, y + b, x, y, r);
                c.arcTo(x, y, x + w, y, r);
                c.closePath();
            },
        },
        block: { label: 'Block arrow', ratio: 1.7, path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0, 0.28], [0.58, 0.28], [0.58, 0], [1, 0.5], [0.58, 1], [0.58, 0.72], [0, 0.72]]) },
        banner: { label: 'Ribbon', ratio: 4.2, path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0, 0], [1, 0], [0.94, 0.5], [1, 1], [0, 1], [0.06, 0.5]]) },

        arrow: {
            label: 'Arrow', ratio: 3.4, line: true, w: 0.26,
            lines: (w, h, s, u) => {
                const shaft = [[-w / 2, 0], [w / 2, 0]];
                return [shaft, arrowHead(shaft, Math.min(w * 0.45, Math.max(h * 0.62, s.sw * u * 2.6)))];
            },
        },
        curved: {
            label: 'Curved arrow', ratio: 1.7, line: true, w: 0.22,
            lines: (w, h, s, u) => {
                const pts = curve(40, (q) => {
                    const k = 1 - q;
                    return [k * k * (-w / 2) + 2 * k * q * (w * 0.02) + q * q * (w / 2), k * k * (h / 2) + 2 * k * q * (-h * 0.95) + q * q * (h * 0.22)];
                });
                return [pts, arrowHead(pts, Math.min(w * 0.4, Math.max(h * 0.3, s.sw * u * 2.6)))];
            },
        },
        line: { label: 'Line', ratio: 9, line: true, w: 0.32, lines: (w) => [[[-w / 2, 0], [w / 2, 0]]] },
        marker: {
            label: 'Marker circle', ratio: 1.9, line: true, w: 0.3,
            // round it once and a little more, as by hand
            lines: (w, h) => [curve(90, (q) => {
                const a = -2.2 + q * (TAU + 0.7), k = 1 - 0.09 * q;
                return [Math.cos(a) * w / 2 * k, Math.sin(a) * h / 2 * (1.02 - 0.1 * Math.sin(q * 5))];
            })],
        },
        underline: {
            label: 'Underline', ratio: 7, line: true, w: 0.3,
            lines: (w, h) => [curve(50, (q) => [(q - 0.5) * w, Math.sin(q * 3.4) * h * 0.3 - h * 0.1]), curve(40, (q) => [(0.42 - q * 0.74) * w, h * 0.42 + Math.sin(q * 3) * h * 0.12])],
        },
        wave: { label: 'Wavy line', ratio: 6, line: true, w: 0.3, lines: (w, h) => [curve(90, (q) => [(q - 0.5) * w, Math.sin(q * TAU * 3) * h * 0.4])] },
        check: { label: 'Tick', ratio: 1.25, line: true, w: 0.12, lines: (w, h) => [[[-w / 2, h * 0.05], [-w * 0.14, h / 2], [w / 2, -h / 2]]] },
        cross: { label: 'Cross', ratio: 1, line: true, w: 0.1, lines: (w, h) => [[[-w / 2, -h / 2], [w / 2, h / 2]], [[w / 2, -h / 2], [-w / 2, h / 2]]] },
        corners: {
            label: 'Focus corners', ratio: 1.5, line: true, w: 0.3,
            lines: (w, h) => {
                const k = Math.min(w, h) * 0.26, x = w / 2, y = h / 2;
                return [[[-x, -y + k], [-x, -y], [-x + k, -y]], [[x - k, -y], [x, -y], [x, -y + k]], [[x, y - k], [x, y], [x - k, y]], [[-x + k, y], [-x, y], [-x, y - k]]];
            },
        },

        highlight: { label: 'Highlighter', ratio: 6, w: 0.32, blend: 'multiply', fill: '#ffe600', path: (c, x, y, w, h) => polygon(c, x, y, w, h, [[0.01, 0.06], [0.99, 0], [1, 0.94], [0, 1]]) },
        progress: { label: 'Progress bar', ratio: 60, w: 1, special: 'progress' },
        timer: { label: 'Timer', ratio: 2.6, w: 0.2, special: 'timer' },
    };

    /** The part of a list of points up to a length along it. */
    function upTo(points, most) {
        const out = [points[0]];
        let left = most;
        for (let i = 1; i < points.length; i++) {
            const a = points[i - 1], b = points[i];
            const d = Math.hypot(b[0] - a[0], b[1] - a[1]);
            if (d >= left) {
                const q = d > 0 ? left / d : 0;
                out.push([a[0] + (b[0] - a[0]) * q, a[1] + (b[1] - a[1]) * q]);
                return out;
            }
            out.push(b);
            left -= d;
        }
        return out;
    }
    const lengthOf = (pts) => pts.reduce((s, p, i) => s + (i ? Math.hypot(p[0] - pts[i - 1][0], p[1] - pts[i - 1][1]) : 0), 0);

    const two = (n) => String(n).padStart(2, '0');
    /** Seconds as 1:05 (or 1:02:05). */
    L.clock = function (s) {
        s = Math.max(0, Math.floor(s + 0.0001));
        const h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60;
        return (h ? h + ':' + two(m) : m) + ':' + two(s % 60);
    };

    L.drawShape = function (ctx, item, t, W, H, env) {
        const s = item.shape || {};
        const def = R.SHAPES[s.key] || R.SHAPES.rect;
        const box = item.box || { x: 0.5, y: 0.5, w: 0.3, h: 0.2, rot: 0 };
        const w = Math.max(1, box.w * W), h = Math.max(1, (box.h > 0 ? box.h : 0.1) * H);
        const cx = box.x * W, cy = box.y * H;
        const u = Math.min(W, H) / 1080;
        if (env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        const local = t - item.start;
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
        const sw = Math.max(0, Number(s.sw) || 0) * u;
        const room = sw + 40 * u;
        R.revealClip(ctx, a, -w / 2 - room, -h / 2 - room, w + room * 2, h + room * 2);
        if (s.shadow) {
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = 22 * u;
            ctx.shadowOffsetY = 8 * u;
        }
        const paint = () => {
            if (!s.fill2) return s.fill || '#7c5cff';
            const g = ctx.createLinearGradient(-w / 2, -h / 2, w / 2, h / 2);
            g.addColorStop(0, s.fill || '#7c5cff');
            g.addColorStop(1, s.fill2);
            return g;
        };
        ctx.lineJoin = 'round';
        ctx.lineCap = 'round';

        if (def.special === 'progress') {
            const q = clamp(local / R.len(item), 0, 1);
            const r = h / 2 * clamp(Number(s.radius) || 0, 0, 1);
            ctx.save();
            ctx.globalAlpha *= 0.28;
            ctx.fillStyle = s.stroke || '#ffffff';
            ctx.beginPath();
            rounded(ctx, -w / 2, -h / 2, w, h, r);
            ctx.fill();
            ctx.restore();
            if (q > 0) {
                ctx.beginPath();
                rounded(ctx, -w / 2, -h / 2, w, h, r);
                ctx.clip();
                ctx.fillStyle = paint();
                ctx.fillRect(-w / 2, -h / 2, w * q, h);
            }
        } else if (def.special === 'timer') {
            const text = L.clock(s.down === false ? local : Math.max(0, Math.ceil(R.len(item) - local - 0.0001)));
            ctx.fillStyle = s.fill || '#111827';
            if (s.fillOn !== false) {
                ctx.beginPath();
                rounded(ctx, -w / 2, -h / 2, w, h, h * 0.5 * clamp(s.radius === undefined ? 0.5 : Number(s.radius), 0, 1));
                ctx.fill();
            }
            ctx.shadowColor = 'transparent';
            ctx.fillStyle = s.stroke || '#ffffff';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            // as big as the box allows, the same for every number of the same length
            const wide = text.replace(/\d/g, '0');
            ctx.font = R.font(800, 100, s.font || 'Poppins');
            const k = Math.min(w * 0.84 / Math.max(1, ctx.measureText(wide).width), h * 0.7 / 100);
            ctx.font = R.font(800, 100 * k, s.font || 'Poppins');
            // digits stand still: each in the middle of its own cell
            const cell = ctx.measureText('0').width, colon = ctx.measureText(':').width;
            let x = -Array.from(text).reduce((n, c) => n + (c === ':' ? colon : cell), 0) / 2;
            for (const c of text) {
                const cw = c === ':' ? colon : cell;
                ctx.fillText(c, x + cw / 2, h * 0.02);
                x += cw;
            }
        } else if (def.lines) {
            const lists = def.lines(w, h, s, u);
            const total = lists.reduce((n, l) => n + lengthOf(l), 0);
            const dur = Number(s.drawIn) || 0;
            let left = dur > 0 && local < dur ? total * R.ease.inOut(clamp(local / dur, 0, 1)) : Infinity;
            ctx.lineWidth = Math.max(1, sw || 8 * u);
            ctx.strokeStyle = paint();
            ctx.beginPath();
            for (const list of lists) {
                if (left <= 0) break;
                const part = left === Infinity ? list : upTo(list, left);
                part.forEach((p, i) => ctx[i ? 'lineTo' : 'moveTo'](p[0], p[1]));
                left -= lengthOf(list);
            }
            ctx.stroke();
        } else {
            ctx.beginPath();
            const inset = sw / 2;
            def.path(ctx, -w / 2 + inset, -h / 2 + inset, Math.max(1, w - sw), Math.max(1, h - sw), s, u);
            if (s.fillOn !== false) {
                ctx.save();
                ctx.globalAlpha *= s.fillA === undefined ? 1 : clamp(Number(s.fillA), 0, 1);
                ctx.fillStyle = paint();
                ctx.fill();
                ctx.restore();
                ctx.shadowColor = 'transparent';
            }
            if (sw > 0) {
                ctx.lineWidth = sw;
                ctx.lineJoin = s.key === 'rect' && !(Number(s.radius) > 0) ? 'miter' : 'round';
                ctx.strokeStyle = s.stroke || '#ffffff';
                ctx.stroke();
            }
        }
        ctx.restore();
    };

    // ------------------------------------------------------------------
    // Areas
    // ------------------------------------------------------------------

    L.KINDS = {
        blur: { label: 'Blur', hint: 'Hide a face, a name or a number' },
        pixelate: { label: 'Squares', hint: 'Hide it behind big squares' },
        solid: { label: 'Cover', hint: 'Hide it behind one colour' },
        spot: { label: 'Spotlight', hint: 'Darken everything around it' },
        focus: { label: 'Focus', hint: 'Blur everything around it' },
        magnify: { label: 'Magnifier', hint: 'Make a small part bigger' },
    };
    L.AREA_SHAPES = { rect: 'Box', round: 'Rounded', circle: 'Oval' };

    function areaPath(ctx, shape, x, y, w, h) {
        if (shape === 'circle') ellipse(ctx, x, y, w, h);
        else rounded(ctx, x, y, w, h, shape === 'round' ? Math.min(w, h) * 0.22 : 0);
    }

    /** The frame so far, blurred: made small, which no sharpening brings back. */
    function blurred(ctx, k, cw, ch) {
        const step = 3 + k * 25 * (Math.min(cw, ch) / 1080);
        const small = F.layer('areaS', cw / step, ch / step);
        small.g.imageSmoothingQuality = 'high';
        small.g.drawImage(ctx.canvas, 0, 0, small.width, small.height);
        const soft = F.layer('areaT', small.width, small.height);
        soft.g.filter = 'blur(1.6px)';
        // drawn a little past the edges first, so the blur has something to mix there
        soft.g.drawImage(small, -3, -3, small.width + 6, small.height + 6);
        soft.g.drawImage(small, 0, 0);
        soft.g.filter = 'none';
        return soft;
    }

    L.drawBlur = function (ctx, item, t, W, H, env) {
        const b = item.blur || {};
        const box = item.box || { x: 0.5, y: 0.5, w: 0.3, h: 0.2, rot: 0 };
        const w = Math.max(1, box.w * W), h = Math.max(1, (box.h > 0 ? box.h : 0.2) * H);
        const cx = box.x * W, cy = box.y * H;
        if (env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        const alpha = clamp((item.opacity === undefined ? 1 : Number(item.opacity)) * a.alpha, 0, 1);
        if (alpha <= 0.002) return;
        const kind = L.KINDS[b.kind] ? b.kind : 'blur';
        const k = clamp(b.strength === undefined ? 0.6 : Number(b.strength), 0, 1);
        const outside = kind === 'spot' || kind === 'focus';
        const soft = clamp(b.soft === undefined ? (outside ? 0.5 : 0) : Number(b.soft), 0, 1) * Math.min(w, h) * 0.3;
        const cw = ctx.canvas.width, ch = ctx.canvas.height;
        const shape = (g) => {
            g.translate(cx + a.dx, cy + a.dy);
            if (a.scale !== 1) g.scale(Math.max(0.001, a.scale), Math.max(0.001, a.scale));
            if (box.rot) g.rotate(box.rot * Math.PI / 180);
            areaPath(g, b.shape || 'rect', -w / 2, -h / 2, w, h);
        };

        // what the area is filled with, as a picture of the whole frame
        const fill = (g) => {
            if (kind === 'solid') {
                g.fillStyle = b.color || '#111827';
                g.fillRect(0, 0, W, H);
            } else if (kind === 'spot') {
                g.fillStyle = b.color || '#000000';
                g.globalAlpha *= 0.35 + 0.6 * k;
                g.fillRect(0, 0, W, H);
            } else if (kind === 'pixelate') {
                const n = Math.max(3, (10 + k * 70) * (Math.min(cw, ch) / 1080));
                const tiny = F.layer('areaS', cw / n, ch / n);
                tiny.g.imageSmoothingQuality = 'high';
                tiny.g.drawImage(ctx.canvas, 0, 0, tiny.width, tiny.height);
                g.imageSmoothingEnabled = false;
                g.drawImage(tiny, 0, 0, W, H);
                g.imageSmoothingEnabled = true;
            } else if (kind === 'magnify') {
                const z = 1.3 + k * 2.7;
                const copy = F.layer('areaT', cw, ch);
                copy.g.drawImage(ctx.canvas, 0, 0);
                g.translate(cx, cy);
                g.scale(z, z);
                g.drawImage(copy, -cx, -cy, W, H);
            } else {
                g.imageSmoothingEnabled = true;
                g.imageSmoothingQuality = 'high';
                g.drawImage(blurred(ctx, 0.12 + 0.88 * k, cw, ch), 0, 0, W, H);
            }
        };

        ctx.save();
        ctx.globalAlpha = alpha;
        if (soft > 0.5) {
            const M = F.layer('area', W, H);
            fill(M.g);
            M.g.setTransform(1, 0, 0, 1, 0, 0);
            M.g.globalAlpha = 1;
            M.g.globalCompositeOperation = outside ? 'destination-out' : 'destination-in';
            M.g.filter = 'blur(' + (soft / 2).toFixed(1) + 'px)';
            M.g.beginPath();
            shape(M.g);
            M.g.fillStyle = '#000';
            M.g.fill();
            M.g.filter = 'none';
            ctx.drawImage(M, 0, 0);
        } else {
            ctx.beginPath();
            if (outside) ctx.rect(0, 0, W, H);
            ctx.save();
            shape(ctx);
            ctx.restore();
            ctx.clip(outside ? 'evenodd' : 'nonzero');
            fill(ctx);
        }
        ctx.restore();
        if (kind === 'magnify') {
            ctx.save();
            ctx.globalAlpha = alpha;
            ctx.beginPath();
            shape(ctx);
            ctx.lineWidth = 6 * Math.min(W, H) / 1080;
            ctx.strokeStyle = b.color || '#ffffff';
            ctx.shadowColor = 'rgba(0,0,0,.5)';
            ctx.shadowBlur = 24 * Math.min(W, H) / 1080;
            ctx.stroke();
            ctx.restore();
        }
    };
})();
