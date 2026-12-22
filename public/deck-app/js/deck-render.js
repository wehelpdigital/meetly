/*
 * Meetly presentation decks: drawing a slide (window.MeetlyDeck). One canvas
 * renderer for every place a deck shows, so it looks the same everywhere: the
 * deck editor and its thumbnails, the Decks page's cards, the meeting room's
 * stage (meet-decks.js: and so the host's recording, the webinar broadcast and
 * live videos) and the video editor's deck layers.
 *
 * A deck (App\Services\Decks\DeckDocument): {w, h, doc: {v: 1, slides: [slide, ...]}}
 *
 *   slide    {id, bg, tr?: {t, d}, notes?, els: [element, ...] (bottom first)}
 *   bg       {t: 'color', c} | {t: 'grad', c, c2, c3?, ang, rad?: 1 (round)} |
 *            {t: 'img', src, fit: cover|contain, c, dim: 0..0.85, blur} | {t: 'pat', p: a PATTERNS key, c, pc, sc} |
 *            {t: 'anim', a: an ANIMATED key, c, c2, c3}; any of them: vig (vignette 0..1), grain (0..1)
 *   element  {id, t, x, y, w, h (pixels of the deck), r: degrees, o: opacity, fh/fv: mirrored, hide, lock,
 *             fx: {sh: {c, b, x, y} shadow, gl: {c, b} glow, bl: blur}, an: {t: an ENTER key, d: s, dl: s} (comes in),
 *             lp: {t: a LOOPS key, s: speed} (moves while it shows)}
 *     text   tx, f (font), fs (size), fw (weight), it, u, s (strike), c, c2 (gradient to), al: l|c|r, va: t|m|b,
 *            lh (line height), ls (letter spacing), cs: u|l (capitals / small letters), list: b|n, bg (box), pad, rad,
 *            st + sw (outline)
 *     img    src (this site's /media/asset?p=...), gif: 1, fit: cover|contain|fill, rad, mask (a SHAPES key),
 *            bc + bw (border), flt: a FILTERS key; no src: a picture's place (drawn only while editing)
 *     shape  sh (a SHAPES key), c (fill), c2 + gang (gradient), st + sw (outline), dash, rad (corners of a rectangle),
 *            pts (a 'poly' facet's corners: [[x, y], ...], 0 to 1 of the box)
 *     line   from the box's left middle to its right middle, turned by r: c, sw, dash, a1 + a2 (ends: arrow|tri|dot|bar)
 *     emoji  ch
 *     icon   name, svg (its Lucide drawing), c, sw (line width)
 *     table  rows: [[text, ...], ...], hdr: 1, f, fs, c, hc + hcc (header fill and text), zc (every other row), bc (lines)
 *     chart  kind: col|bar|line|area|pie|donut, data: [{l, v}], pal: [colours], c (text), f, fs, val: 1 (numbers), grid: 1
 *
 * D.drawSlide(g, deck, i, rect, opts) draws slide i into rect [x, y, w, h]; opts: {t: seconds since it showed
 * (its elements come in), time: seconds of a shared clock (loops, GIFs, moving backgrounds), edit: placeholders and
 * hidden elements show, skip: Set of element ids not to draw}. It answers true while something on it still moves.
 * D.drawTransition(...) draws one slide turning into the next; D.player() keeps the slide shown and its transition.
 * Pictures and fonts load in the background: D.onChange(fn) hears when one arrived.
 *
 * Only this site's own pictures are drawn (never another site's), so a canvas that drew a deck can still be
 * recorded and sent live.
 */
(function () {
    'use strict';

    const D = window.MeetlyDeck = window.MeetlyDeck || {};
    const TAU = Math.PI * 2;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const num = (v, d) => (typeof v === 'number' && isFinite(v) ? v : d);
    D.clamp = clamp;

    // ------------------------------------------------------------------
    // Easing
    // ------------------------------------------------------------------

    const ease = D.ease = {
        out: (t) => 1 - Math.pow(1 - t, 3),
        inOut: (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2),
        back: (t) => {
            const c1 = 1.70158, c3 = c1 + 1;
            return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2);
        },
        bounce: (t) => {
            const n1 = 7.5625, d1 = 2.75;
            if (t < 1 / d1) return n1 * t * t;
            if (t < 2 / d1) return n1 * (t -= 1.5 / d1) * t + 0.75;
            if (t < 2.5 / d1) return n1 * (t -= 2.25 / d1) * t + 0.9375;
            return n1 * (t -= 2.625 / d1) * t + 0.984375;
        },
        elastic: (t) => (t === 0 || t === 1 ? t : Math.pow(2, -10 * t) * Math.sin((t * 10 - 0.75) * (TAU / 3)) + 1),
        expo: (t) => (t >= 1 ? 1 : 1 - Math.pow(2, -10 * t)),
    };

    // ------------------------------------------------------------------
    // What a deck can hold (the editor's lists come from these)
    // ------------------------------------------------------------------

    D.FONTS = (window.MEETLY_DECK_FONTS || ['Plus Jakarta Sans', 'Inter', 'Poppins', 'Montserrat', 'Playfair Display', 'Bebas Neue', 'Fredoka', 'Lilita One',
        'Roboto', 'Open Sans', 'Oswald', 'Raleway', 'Space Grotesk', 'Anton', 'Archivo Black', 'Abril Fatface', 'Righteous', 'Bangers', 'Luckiest Guy',
        'Lobster', 'Pacifico', 'Caveat', 'Dancing Script', 'Permanent Marker', 'Press Start 2P', 'Courier Prime', 'Instrument Sans', 'Nunito Sans', 'Nunito']).slice();

    /** How an element comes in. */
    D.ENTER = {
        none: 'None', fade: 'Fade in', rise: 'Rise up', drop: 'Drop down', left: 'Slide in from the left', right: 'Slide in from the right',
        zoom: 'Zoom in', pop: 'Pop', bounce: 'Drop and bounce', spin: 'Spin in', flip: 'Flip in', blur: 'Come into focus', wipe: 'Wipe from the left',
        'wipe-u': 'Wipe up', grow: 'Grow from the middle', swing: 'Swing in', elastic: 'Elastic', type: 'Typewriter (text)',
    };
    /** How an element moves while it shows. */
    D.LOOPS = { none: 'None', pulse: 'Pulse', float: 'Float', bounce: 'Bounce', wobble: 'Wobble', spin: 'Spin', shake: 'Shake', blink: 'Blink', swing: 'Swing', heartbeat: 'Heartbeat' };
    /** How one slide turns into the next. */
    D.TRANSITIONS = {
        none: 'None', fade: 'Fade', black: 'Fade through black', white: 'Fade through white', 'slide-l': 'Slide in from the right', 'slide-r': 'Slide in from the left',
        'slide-u': 'Slide up', 'slide-d': 'Slide down', 'push-l': 'Push left', 'push-r': 'Push right', 'push-u': 'Push up', 'push-d': 'Push down',
        'uncover-l': 'Uncover to the left', 'uncover-r': 'Uncover to the right', 'zoom-in': 'Zoom in', 'zoom-out': 'Zoom out', flip: 'Flip', 'flip-v': 'Flip up',
        cube: 'Cube', 'wipe-l': 'Wipe from the left', 'wipe-r': 'Wipe from the right', 'wipe-u': 'Wipe up', 'wipe-d': 'Wipe down', circle: 'Circle', diamond: 'Diamond',
        blinds: 'Blinds', 'blinds-v': 'Blinds (up and down)', split: 'Split open', clock: 'Clock', checker: 'Checkerboard', blur: 'Blur', spin: 'Spin', dissolve: 'Dissolve',
    };
    D.FILTERS = {
        none: ['Original', ''], bw: ['Black & white', 'grayscale(1) contrast(1.1)'], sepia: ['Sepia', 'sepia(0.9)'], vivid: ['Vivid', 'saturate(1.5) contrast(1.08)'],
        warm: ['Warm', 'sepia(0.25) saturate(1.25) hue-rotate(-8deg)'], cool: ['Cool', 'saturate(1.05) hue-rotate(12deg) brightness(1.03)'],
        fade: ['Faded', 'contrast(0.85) brightness(1.1) saturate(0.8)'], drama: ['Drama', 'contrast(1.35) saturate(0.85) brightness(0.95)'],
        bright: ['Bright', 'brightness(1.18) contrast(0.92)'], dark: ['Dark', 'brightness(0.75) contrast(1.15)'], soft: ['Soft focus', 'blur(1.5px) brightness(1.05)'],
    };

    // ------------------------------------------------------------------
    // Shapes (also masks for pictures): paths in a w x h box
    // ------------------------------------------------------------------

    function rr(p, x, y, w, h, r) {
        r = clamp(r || 0, 0, Math.min(w, h) / 2);
        if (!r) {
            p.rect(x, y, w, h);
            return;
        }
        p.moveTo(x + r, y);
        p.arcTo(x + w, y, x + w, y + h, r);
        p.arcTo(x + w, y + h, x, y + h, r);
        p.arcTo(x, y + h, x, y, r);
        p.arcTo(x, y, x + w, y, r);
        p.closePath();
    }
    D.rr = rr;
    function poly(p, pts, w, h) {
        pts.forEach((q, i) => (i ? p.lineTo(q[0] * w, q[1] * h) : p.moveTo(q[0] * w, q[1] * h)));
        p.closePath();
    }
    /** A facet's corners (at least three, each 0 to 1 of its box); a triangle when they are missing. */
    function facetPoints(el) {
        const pts = el && Array.isArray(el.pts) ? el.pts.filter((q) => Array.isArray(q) && isFinite(q[0]) && isFinite(q[1])).slice(0, 24) : [];
        return pts.length >= 3 ? pts : [[0.5, 0], [1, 1], [0, 1]];
    }
    function regular(n, rot) {
        const out = [];
        for (let i = 0; i < n; i++) {
            const a = (i / n) * TAU - Math.PI / 2 + (rot || 0);
            out.push([0.5 + Math.cos(a) * 0.5, 0.5 + Math.sin(a) * 0.5]);
        }
        return out;
    }
    function star(n, inner) {
        const out = [];
        for (let i = 0; i < n * 2; i++) {
            const a = (i / (n * 2)) * TAU - Math.PI / 2, r = i % 2 ? inner * 0.5 : 0.5;
            out.push([0.5 + Math.cos(a) * r, 0.5 + Math.sin(a) * r]);
        }
        return out;
    }
    function blob(p, w, h, seed) {
        const n = 7, pts = [];
        for (let i = 0; i < n; i++) {
            const a = (i / n) * TAU;
            const r = 0.36 + 0.12 * Math.sin(seed * 3.1 + i * 2.3) + 0.05 * Math.cos(seed * 1.7 + i * 4.1);
            pts.push([0.5 + Math.cos(a) * r, 0.5 + Math.sin(a) * r]);
        }
        const mid = (a, b) => [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];
        let m = mid(pts[n - 1], pts[0]);
        p.moveTo(m[0] * w, m[1] * h);
        for (let i = 0; i < n; i++) {
            const c = pts[i], nx = mid(c, pts[(i + 1) % n]);
            p.quadraticCurveTo(c[0] * w, c[1] * h, nx[0] * w, nx[1] * h);
        }
        p.closePath();
    }
    const SH = D.SHAPES = {
        rect: { label: 'Rectangle', path: (p, w, h, el) => rr(p, 0, 0, w, h, num(el && el.rad, 0)) },
        round: { label: 'Rounded', path: (p, w, h) => rr(p, 0, 0, w, h, Math.min(w, h) * 0.2) },
        pill: { label: 'Pill', path: (p, w, h) => rr(p, 0, 0, w, h, Math.min(w, h) / 2) },
        ellipse: { label: 'Circle', path: (p, w, h) => p.ellipse(w / 2, h / 2, w / 2, h / 2, 0, 0, TAU) },
        triangle: { label: 'Triangle', path: (p, w, h) => poly(p, [[0.5, 0], [1, 1], [0, 1]], w, h) },
        rtri: { label: 'Right triangle', path: (p, w, h) => poly(p, [[0, 0], [1, 1], [0, 1]], w, h) },
        diamond: { label: 'Diamond', path: (p, w, h) => poly(p, [[0.5, 0], [1, 0.5], [0.5, 1], [0, 0.5]], w, h) },
        pentagon: { label: 'Pentagon', path: (p, w, h) => poly(p, regular(5), w, h) },
        hexagon: { label: 'Hexagon', path: (p, w, h) => poly(p, regular(6, Math.PI / 6), w, h) },
        octagon: { label: 'Octagon', path: (p, w, h) => poly(p, regular(8, Math.PI / 8), w, h) },
        star: { label: 'Star', path: (p, w, h) => poly(p, star(5, 0.42), w, h) },
        star6: { label: 'Six-point star', path: (p, w, h) => poly(p, star(6, 0.55), w, h) },
        burst: { label: 'Burst', path: (p, w, h) => poly(p, star(12, 0.72), w, h) },
        sparkle: { label: 'Sparkle', path: (p, w, h) => poly(p, star(4, 0.28), w, h) },
        heart: {
            label: 'Heart',
            path(p, w, h) {
                p.moveTo(w / 2, h * 0.92);
                p.bezierCurveTo(w * -0.25, h * 0.45, w * 0.12, h * -0.12, w / 2, h * 0.22);
                p.bezierCurveTo(w * 0.88, h * -0.12, w * 1.25, h * 0.45, w / 2, h * 0.92);
                p.closePath();
            },
        },
        cloud: {
            label: 'Cloud',
            path(p, w, h) {
                p.moveTo(w * 0.22, h * 0.9);
                p.bezierCurveTo(w * -0.02, h * 0.9, w * -0.02, h * 0.5, w * 0.2, h * 0.5);
                p.bezierCurveTo(w * 0.18, h * 0.18, w * 0.5, h * 0.06, w * 0.6, h * 0.32);
                p.bezierCurveTo(w * 0.72, h * 0.14, w * 1.0, h * 0.24, w * 0.88, h * 0.5);
                p.bezierCurveTo(w * 1.04, h * 0.54, w * 1.04, h * 0.9, w * 0.8, h * 0.9);
                p.closePath();
            },
        },
        bubble: {
            label: 'Speech bubble',
            path(p, w, h) {
                const r = Math.min(w, h) * 0.16, bh = h * 0.78;
                p.moveTo(r, 0);
                p.arcTo(w, 0, w, bh, r);
                p.arcTo(w, bh, 0, bh, r);
                p.lineTo(w * 0.34, bh);
                p.lineTo(w * 0.16, h);
                p.lineTo(w * 0.2, bh);
                p.arcTo(0, bh, 0, 0, r);
                p.arcTo(0, 0, w, 0, r);
                p.closePath();
            },
        },
        arrow: { label: 'Arrow right', path: (p, w, h) => poly(p, [[0, 0.3], [0.62, 0.3], [0.62, 0], [1, 0.5], [0.62, 1], [0.62, 0.7], [0, 0.7]], w, h) },
        arrowL: { label: 'Arrow left', path: (p, w, h) => poly(p, [[1, 0.3], [0.38, 0.3], [0.38, 0], [0, 0.5], [0.38, 1], [0.38, 0.7], [1, 0.7]], w, h) },
        arrowU: { label: 'Arrow up', path: (p, w, h) => poly(p, [[0.3, 1], [0.3, 0.38], [0, 0.38], [0.5, 0], [1, 0.38], [0.7, 0.38], [0.7, 1]], w, h) },
        arrowD: { label: 'Arrow down', path: (p, w, h) => poly(p, [[0.3, 0], [0.3, 0.62], [0, 0.62], [0.5, 1], [1, 0.62], [0.7, 0.62], [0.7, 0]], w, h) },
        dblarrow: { label: 'Two-way arrow', path: (p, w, h) => poly(p, [[0, 0.5], [0.25, 0], [0.25, 0.3], [0.75, 0.3], [0.75, 0], [1, 0.5], [0.75, 1], [0.75, 0.7], [0.25, 0.7], [0.25, 1]], w, h) },
        chevron: { label: 'Chevron', path: (p, w, h) => poly(p, [[0, 0], [0.7, 0], [1, 0.5], [0.7, 1], [0, 1], [0.3, 0.5]], w, h) },
        tag: { label: 'Tag', path: (p, w, h) => poly(p, [[0, 0], [0.8, 0], [1, 0.5], [0.8, 1], [0, 1]], w, h) },
        plus: { label: 'Plus', path: (p, w, h) => poly(p, [[0.35, 0], [0.65, 0], [0.65, 0.35], [1, 0.35], [1, 0.65], [0.65, 0.65], [0.65, 1], [0.35, 1], [0.35, 0.65], [0, 0.65], [0, 0.35], [0.35, 0.35]], w, h) },
        cross: { label: 'Cross', path: (p, w, h) => poly(p, [[0.2, 0], [0.5, 0.3], [0.8, 0], [1, 0.2], [0.7, 0.5], [1, 0.8], [0.8, 1], [0.5, 0.7], [0.2, 1], [0, 0.8], [0.3, 0.5], [0, 0.2]], w, h) },
        check: { label: 'Tick', path: (p, w, h) => poly(p, [[0, 0.55], [0.16, 0.4], [0.38, 0.62], [0.84, 0.1], [1, 0.25], [0.38, 0.92]], w, h) },
        bolt: { label: 'Lightning', path: (p, w, h) => poly(p, [[0.55, 0], [0.12, 0.58], [0.45, 0.58], [0.35, 1], [0.88, 0.38], [0.55, 0.38], [0.7, 0]], w, h) },
        drop: {
            label: 'Drop',
            path(p, w, h) {
                p.moveTo(w / 2, 0);
                p.bezierCurveTo(w * 0.85, h * 0.4, w, h * 0.55, w, h * 0.68);
                p.arc(w / 2, h * 0.68, w / 2, 0, Math.PI, false);
                p.bezierCurveTo(0, h * 0.55, w * 0.15, h * 0.4, w / 2, 0);
                p.closePath();
            },
        },
        moon: {
            label: 'Moon',
            path(p, w, h) {
                p.ellipse(w / 2, h / 2, w / 2, h / 2, 0, Math.PI * 0.35, Math.PI * 1.65, false);
                p.ellipse(w * 0.68, h / 2, w * 0.38, h * 0.42, 0, Math.PI * 1.45, Math.PI * 0.55, true);
                p.closePath();
            },
        },
        ring: {
            label: 'Ring',
            eo: true,
            path(p, w, h) {
                p.ellipse(w / 2, h / 2, w / 2, h / 2, 0, 0, TAU);
                p.moveTo(w / 2 + w * 0.32, h / 2);
                p.ellipse(w / 2, h / 2, w * 0.32, h * 0.32, 0, 0, TAU, true);
            },
        },
        frame: {
            label: 'Frame',
            eo: true,
            path(p, w, h) {
                const t = Math.min(w, h) * 0.12;
                p.rect(0, 0, w, h);
                p.moveTo(t, t);
                p.lineTo(t, h - t);
                p.lineTo(w - t, h - t);
                p.lineTo(w - t, t);
                p.closePath();
            },
        },
        half: { label: 'Half circle', path: (p, w, h) => { p.moveTo(0, h); p.ellipse(w / 2, h, w / 2, h, 0, Math.PI, TAU); p.closePath(); } },
        quarter: { label: 'Quarter circle', path: (p, w, h) => { p.moveTo(0, h); p.ellipse(0, h, w, h, 0, -Math.PI / 2, 0); p.closePath(); } },
        para: { label: 'Slanted box', path: (p, w, h) => poly(p, [[0.2, 0], [1, 0], [0.8, 1], [0, 1]], w, h) },
        trap: { label: 'Trapezoid', path: (p, w, h) => poly(p, [[0.2, 0], [0.8, 0], [1, 1], [0, 1]], w, h) },
        ribbon: { label: 'Ribbon', path: (p, w, h) => poly(p, [[0, 0], [1, 0], [0.92, 0.5], [1, 1], [0, 1], [0.08, 0.5]], w, h) },
        shield: {
            label: 'Shield',
            path(p, w, h) {
                p.moveTo(w / 2, 0);
                p.lineTo(w, h * 0.16);
                p.bezierCurveTo(w, h * 0.62, w * 0.72, h * 0.86, w / 2, h);
                p.bezierCurveTo(w * 0.28, h * 0.86, 0, h * 0.62, 0, h * 0.16);
                p.closePath();
            },
        },
        wave: {
            label: 'Wave band',
            path(p, w, h) {
                p.moveTo(0, h * 0.25);
                p.bezierCurveTo(w * 0.25, 0, w * 0.5, h * 0.5, w * 0.75, h * 0.25);
                p.bezierCurveTo(w * 0.88, h * 0.12, w * 0.95, h * 0.12, w, h * 0.2);
                p.lineTo(w, h);
                p.lineTo(0, h);
                p.closePath();
            },
        },
        blob1: { label: 'Blob', path: (p, w, h) => blob(p, w, h, 1) },
        blob2: { label: 'Blob 2', path: (p, w, h) => blob(p, w, h, 2.4) },
        blob3: { label: 'Blob 3', path: (p, w, h) => blob(p, w, h, 4.2) },
        // any polygon, for decks made with facets (templates): not offered in the shape pickers
        poly: { label: 'Facet', hidden: true, path: (p, w, h, el) => poly(p, facetPoints(el), w, h) },
    };
    /** The outline of a shape key in a box at (0, 0), as a new path on g. */
    D.shapePath = function (g, key, w, h, el) {
        g.beginPath();
        (SH[key] || SH.rect).path(g, w, h, el || {});
    };

    // ------------------------------------------------------------------
    // Backgrounds: patterns and moving ones
    // ------------------------------------------------------------------

    D.PATTERNS = {
        dots: 'Dots', grid: 'Grid', lines: 'Stripes', checks: 'Checks', waves: 'Waves', zigzag: 'Zigzag', plus: 'Plus signs', circles: 'Rings',
        triangles: 'Triangles', hex: 'Honeycomb', diag: 'Diagonal grid', confetti: 'Confetti',
    };
    D.ANIMATED = { aurora: 'Aurora', bokeh: 'Soft lights', stars: 'Twinkling stars', flow: 'Flowing colours', bubbles: 'Bubbles', rays: 'Sun rays' };

    const tiles = new Map();
    function tileFor(key, c, pc, size) {
        const id = key + '|' + c + '|' + pc + '|' + size;
        let t = tiles.get(id);
        if (t) return t;
        const s = Math.max(8, Math.round(size));
        const cv = document.createElement('canvas');
        cv.width = cv.height = s * 2;
        const g = cv.getContext('2d');
        g.scale(2, 2);
        g.fillStyle = c;
        g.fillRect(0, 0, s, s);
        g.fillStyle = pc;
        g.strokeStyle = pc;
        g.lineWidth = Math.max(1, s * 0.06);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        const line = (pts) => {
            g.beginPath();
            pts.forEach((q, i) => (i ? g.lineTo(q[0] * s, q[1] * s) : g.moveTo(q[0] * s, q[1] * s)));
            g.stroke();
        };
        if (key === 'dots') {
            g.beginPath();
            g.arc(s / 2, s / 2, s * 0.11, 0, TAU);
            g.fill();
        } else if (key === 'grid') {
            line([[0, 0], [1, 0]]);
            line([[0, 0], [0, 1]]);
        } else if (key === 'lines') {
            g.lineWidth = s * 0.18;
            line([[-0.5, 0.5], [0.5, -0.5]]);
            line([[0, 1], [1, 0]]);
            line([[0.5, 1.5], [1.5, 0.5]]);
        } else if (key === 'checks') {
            g.globalAlpha = 0.9;
            g.fillRect(0, 0, s / 2, s / 2);
            g.fillRect(s / 2, s / 2, s / 2, s / 2);
        } else if (key === 'waves') {
            g.beginPath();
            g.moveTo(0, s * 0.5);
            g.bezierCurveTo(s * 0.25, s * 0.2, s * 0.25, s * 0.2, s * 0.5, s * 0.5);
            g.bezierCurveTo(s * 0.75, s * 0.8, s * 0.75, s * 0.8, s, s * 0.5);
            g.stroke();
        } else if (key === 'zigzag') {
            line([[0, 0.65], [0.25, 0.35], [0.5, 0.65], [0.75, 0.35], [1, 0.65]]);
        } else if (key === 'plus') {
            line([[0.5, 0.32], [0.5, 0.68]]);
            line([[0.32, 0.5], [0.68, 0.5]]);
        } else if (key === 'circles') {
            g.beginPath();
            g.arc(s / 2, s / 2, s * 0.3, 0, TAU);
            g.stroke();
        } else if (key === 'triangles') {
            g.beginPath();
            g.moveTo(s * 0.5, s * 0.25);
            g.lineTo(s * 0.75, s * 0.7);
            g.lineTo(s * 0.25, s * 0.7);
            g.closePath();
            g.globalAlpha = 0.8;
            g.fill();
        } else if (key === 'hex') {
            line([[0.25, 0], [0.75, 0], [1, 0.5], [0.75, 1], [0.25, 1], [0, 0.5], [0.25, 0]]);
        } else if (key === 'diag') {
            line([[0, 0], [1, 1]]);
            line([[1, 0], [0, 1]]);
        } else if (key === 'confetti') {
            const bits = [[0.2, 0.2, 0.3], [0.7, 0.3, 1.2], [0.4, 0.75, 2.1], [0.85, 0.8, 0.7]];
            for (const [x, y, a] of bits) {
                g.save();
                g.translate(x * s, y * s);
                g.rotate(a);
                g.fillRect(-s * 0.08, -s * 0.03, s * 0.16, s * 0.06);
                g.restore();
            }
        }
        t = cv;
        if (tiles.size > 60) tiles.clear();
        tiles.set(id, t);
        return t;
    }

    function hash(n) {
        const x = Math.sin(n * 127.1 + 311.7) * 43758.5453;
        return x - Math.floor(x);
    }
    function animatedBg(g, bg, W, H, time) {
        const c = bg.c || '#120f2e', c2 = bg.c2 || '#6e5bff', c3 = bg.c3 || '#ff5c4d';
        g.fillStyle = c;
        g.fillRect(0, 0, W, H);
        const a = bg.a, m = Math.max(W, H);
        if (a === 'aurora' || a === 'flow') {
            const blobs = a === 'aurora' ? [[c2, 0.3, 0.3, 0.11], [c3, 0.7, 0.6, 0.08], [c2, 0.5, 0.9, 0.06]] : [[c2, 0.2, 0.5, 0.15], [c3, 0.8, 0.5, 0.12], [c2, 0.5, 0.2, 0.09], [c3, 0.4, 0.85, 0.1]];
            g.save();
            g.globalCompositeOperation = 'lighter';
            blobs.forEach(([col, x, y, sp], i) => {
                const cx = (x + Math.sin(time * sp * 3 + i * 2) * 0.18) * W, cy = (y + Math.cos(time * sp * 2.3 + i) * 0.16) * H;
                const r = m * (a === 'aurora' ? 0.55 : 0.45);
                const gr = g.createRadialGradient(cx, cy, 0, cx, cy, r);
                gr.addColorStop(0, hexA(col, 0.55));
                gr.addColorStop(1, hexA(col, 0));
                g.fillStyle = gr;
                g.fillRect(0, 0, W, H);
            });
            g.restore();
        } else if (a === 'bokeh' || a === 'bubbles') {
            const n = a === 'bokeh' ? 26 : 34;
            for (let i = 0; i < n; i++) {
                const r = m * (a === 'bokeh' ? 0.03 + hash(i) * 0.07 : 0.008 + hash(i) * 0.025);
                const sp = 0.015 + hash(i + 9) * 0.04;
                const x = (hash(i + 3) + Math.sin(time * sp * 6 + i) * 0.03) * W;
                const y = a === 'bubbles' ? H + r - (((time * sp * 2 + hash(i + 5)) % 1.2) * (H + 2 * r)) : (hash(i + 7) + Math.cos(time * sp * 5 + i) * 0.04) * H;
                g.fillStyle = hexA(i % 2 ? c2 : c3, a === 'bokeh' ? 0.12 + hash(i + 1) * 0.18 : 0.25);
                g.beginPath();
                g.arc(x, y, r, 0, TAU);
                g.fill();
                if (a === 'bubbles') {
                    g.strokeStyle = hexA('#ffffff', 0.35);
                    g.lineWidth = Math.max(1, r * 0.08);
                    g.stroke();
                }
            }
        } else if (a === 'stars') {
            for (let i = 0; i < 140; i++) {
                const tw = 0.35 + 0.65 * (0.5 + 0.5 * Math.sin(time * (1 + hash(i) * 2.5) + i));
                g.fillStyle = hexA(i % 7 ? '#ffffff' : c2, tw * 0.9);
                const r = (0.5 + hash(i + 2) * 1.6) * m / 1000;
                g.beginPath();
                g.arc(hash(i + 4) * W, hash(i + 6) * H, r, 0, TAU);
                g.fill();
            }
        } else if (a === 'rays') {
            g.save();
            g.translate(W / 2, H * 1.05);
            g.rotate(time * 0.05);
            for (let i = 0; i < 18; i++) {
                g.fillStyle = hexA(i % 2 ? c2 : c3, 0.16);
                g.beginPath();
                g.moveTo(0, 0);
                g.arc(0, 0, m * 1.4, (i / 18) * TAU, ((i + 0.5) / 18) * TAU);
                g.closePath();
                g.fill();
            }
            g.restore();
        }
    }
    D.isMovingBg = (bg) => !!(bg && bg.t === 'anim');

    /** '#rrggbb' (or #rgb) with an alpha, as rgba(). Anything else as it is. */
    function hexA(hex, a) {
        let m = /^#([0-9a-f]{3})$/i.exec(hex || '');
        if (m) hex = '#' + m[1].split('').map((x) => x + x).join('');
        m = /^#([0-9a-f]{6})$/i.exec(hex || '');
        if (!m) return hex || 'transparent';
        const n = parseInt(m[1], 16);
        return 'rgba(' + (n >> 16 & 255) + ',' + (n >> 8 & 255) + ',' + (n & 255) + ',' + clamp(a, 0, 1) + ')';
    }
    D.hexA = hexA;
    /** Is a colour light (dark ink reads on it)? */
    D.isLight = function (hex) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return true;
        const n = parseInt(m[1], 16);
        const lin = (c) => (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
        return 0.2126 * lin((n >> 16 & 255) / 255) + 0.7152 * lin((n >> 8 & 255) / 255) + 0.0722 * lin((n & 255) / 255) > 0.42;
    };

    function gradient(g, x, y, w, h, c, c2, ang, c3, round) {
        if (round) {
            const gr = g.createRadialGradient(x + w / 2, y + h / 2, 0, x + w / 2, y + h / 2, Math.hypot(w, h) / 2);
            gr.addColorStop(0, c);
            if (c3) gr.addColorStop(0.5, c3);
            gr.addColorStop(1, c2);
            return gr;
        }
        const a = (num(ang, 135) - 90) * Math.PI / 180;
        const r = (Math.abs(w * Math.cos(a)) + Math.abs(h * Math.sin(a))) / 2;
        const cx = x + w / 2, cy = y + h / 2;
        const gr = g.createLinearGradient(cx - Math.cos(a) * r, cy - Math.sin(a) * r, cx + Math.cos(a) * r, cy + Math.sin(a) * r);
        gr.addColorStop(0, c);
        if (c3) gr.addColorStop(0.5, c3);
        gr.addColorStop(1, c2);
        return gr;
    }
    D.gradient = gradient;

    let grainTile = null;
    function drawBg(g, bg, W, H, o) {
        bg = bg || { t: 'color', c: '#ffffff' };
        const t = bg.t || 'color';
        if (t === 'grad') {
            g.fillStyle = gradient(g, 0, 0, W, H, bg.c || '#6e5bff', bg.c2 || '#ff5c4d', bg.ang, bg.c3, bg.rad);
            g.fillRect(0, 0, W, H);
        } else if (t === 'img') {
            g.fillStyle = bg.c || '#0f1024';
            g.fillRect(0, 0, W, H);
            const pic = picture(bg.src, o.time);
            if (pic) {
                g.save();
                if (bg.blur) g.filter = 'blur(' + (num(bg.blur, 0) * scaleOf(g)).toFixed(1) + 'px)';
                drawFit(g, pic.el, pic.w, pic.h, 0, 0, W, H, bg.fit === 'contain' ? 'contain' : 'cover');
                g.restore();
            } else if (o.edit && !bg.src) {
                placeholder(g, 0, 0, W, H, 'Add a background picture');
            }
            if (bg.dim) {
                g.fillStyle = 'rgba(0,0,0,' + clamp(num(bg.dim, 0), 0, 0.9) + ')';
                g.fillRect(0, 0, W, H);
            }
        } else if (t === 'pat') {
            const size = Math.max(W, H) / 1920 * 48 * clamp(num(bg.sc, 1), 0.3, 4);
            const tile = tileFor(bg.p || 'dots', bg.c || '#ffffff', bg.pc || '#e5e7f2', size);
            const pat = g.createPattern(tile, 'repeat');
            if (pat && pat.setTransform && window.DOMMatrix) pat.setTransform(new DOMMatrix().scale(0.5));
            g.fillStyle = pat || bg.c || '#ffffff';
            g.fillRect(0, 0, W, H);
        } else if (t === 'anim') {
            animatedBg(g, bg, W, H, o.time);
        } else {
            g.fillStyle = bg.c || '#ffffff';
            g.fillRect(0, 0, W, H);
        }
        if (bg.vig) {
            const gr = g.createRadialGradient(W / 2, H / 2, Math.min(W, H) * 0.3, W / 2, H / 2, Math.hypot(W, H) / 2);
            gr.addColorStop(0, 'rgba(0,0,0,0)');
            gr.addColorStop(1, 'rgba(0,0,0,' + clamp(num(bg.vig, 0), 0, 1) * 0.75 + ')');
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
        }
        if (bg.grain) {
            if (!grainTile) {
                grainTile = document.createElement('canvas');
                grainTile.width = grainTile.height = 160;
                const gg = grainTile.getContext('2d'), id = gg.createImageData(160, 160);
                for (let i = 0; i < id.data.length; i += 4) {
                    const v = Math.random() * 255;
                    id.data[i] = id.data[i + 1] = id.data[i + 2] = v;
                    id.data[i + 3] = 40;
                }
                gg.putImageData(id, 0, 0);
            }
            g.save();
            g.globalAlpha = clamp(num(bg.grain, 0), 0, 1);
            g.globalCompositeOperation = 'overlay';
            g.fillStyle = g.createPattern(grainTile, 'repeat');
            g.fillRect(0, 0, W, H);
            g.restore();
        }
    }
    D.drawBackground = (g, bg, W, H, opts) => drawBg(g, bg, W, H, Object.assign({ time: now() }, opts || {}));

    // ------------------------------------------------------------------
    // Pictures (this site's only), GIFs, icons, fonts
    // ------------------------------------------------------------------

    const listeners = new Set();
    D.onChange = (fn) => listeners.add(fn);
    D.offChange = (fn) => listeners.delete(fn);
    let changeQueued = false;
    function changed() {
        if (changeQueued) return;
        changeQueued = true;
        setTimeout(() => {
            changeQueued = false;
            D.version++;
            listeners.forEach((fn) => {
                try {
                    fn();
                } catch (e) { /* a listener's problem */ }
            });
        }, 30);
    }
    D.version = 0; // goes up when a picture or a font arrived (cached slides are drawn again)

    /** Is this an address of this site's (pictures from anywhere else would stop the canvas from being recorded)? */
    const sameSite = D.sameSite = function (src) {
        if (typeof src !== 'string' || !src) return false;
        if (/^\/(?!\/)/.test(src)) return true;
        try {
            return new URL(src, location.href).origin === location.origin;
        } catch (e) {
            return false;
        }
    };

    const pics = new Map(); // src -> {el, w, h, ok, err, frames?: [{c, at, d}], total}
    function load(src) {
        let p = pics.get(src);
        if (p) return p;
        p = { el: null, w: 0, h: 0, ok: false, err: false };
        // settles once the picture (a GIF: all its frames) is in, or could not be
        p.ready = new Promise((res) => (p.settle = res));
        pics.set(src, p);
        if (!sameSite(src)) {
            p.err = true;
            p.settle();
            return p;
        }
        const img = new Image();
        img.decoding = 'async';
        img.onload = () => {
            p.el = img;
            p.w = img.naturalWidth || 1;
            p.h = img.naturalHeight || 1;
            p.ok = true;
            changed();
            if (/\.gif(\?|$)/i.test(src) || /gif/i.test(src.split('.').pop() || '')) gifFrames(src, p).finally(p.settle);
            else p.settle();
        };
        img.onerror = () => {
            p.err = true;
            changed();
            p.settle();
        };
        img.src = src;
        return p;
    }
    D.preload = (src) => load(src);
    /** {el, w, h} of a picture now (a GIF: the frame of this moment), or null while it loads. */
    function picture(src, time) {
        if (!src) return null;
        const p = load(src);
        if (!p.ok) return null;
        if (p.frames && p.frames.length > 1 && p.total > 0) {
            const q = ((time * 1000) % p.total + p.total) % p.total;
            let f = p.frames[0];
            for (const x of p.frames) {
                if (x.at > q) break;
                f = x;
            }
            return { el: f.c, w: p.w, h: p.h };
        }
        return p;
    }
    D.picture = picture;
    D.isGif = (src) => { const p = src && pics.get(src); return !!(p && p.frames && p.frames.length > 1); };

    async function gifFrames(src, p) {
        try {
            const res = await fetch(src, { credentials: 'same-origin' });
            if (!res.ok) return;
            const buf = await res.arrayBuffer();
            let frames = null;
            if (typeof window.ImageDecoder === 'function') {
                try {
                    frames = await viaDecoder(buf);
                } catch (e) {
                    frames = null;
                }
            }
            if (!frames) frames = decodeGif(buf);
            if (frames && frames.length > 1) {
                let at = 0;
                for (const f of frames) {
                    f.at = at;
                    at += f.d;
                }
                p.frames = frames;
                p.total = at;
                changed();
            }
        } catch (e) {
            if (window.console) console.warn('Deck: a GIF could not be read', e);
        }
    }
    async function viaDecoder(buf) {
        if (!(await window.ImageDecoder.isTypeSupported('image/gif'))) return null;
        const dec = new window.ImageDecoder({ data: buf, type: 'image/gif' });
        await dec.tracks.ready;
        const track = dec.tracks.selectedTrack;
        const n = Math.min(track ? track.frameCount : 1, 400);
        const out = [];
        for (let i = 0; i < n; i++) {
            const r = await dec.decode({ frameIndex: i });
            const img = r.image;
            const c = document.createElement('canvas');
            c.width = img.displayWidth;
            c.height = img.displayHeight;
            c.getContext('2d').drawImage(img, 0, 0);
            const d = img.duration ? img.duration / 1000 : 100;
            img.close();
            out.push({ c, d: d <= 10 ? 100 : Math.max(20, d) });
        }
        dec.close();
        return out;
    }
    /** A GIF's frames ({c: canvas, d: ms}), for browsers without ImageDecoder. */
    function decodeGif(buf) {
        const b = new Uint8Array(buf);
        if (b.length < 13 || b[0] !== 0x47 || b[1] !== 0x49 || b[2] !== 0x46) return null;
        let p = 6;
        const u16 = () => {
            const v = b[p] | (b[p + 1] << 8);
            p += 2;
            return v;
        };
        const W = u16(), H = u16(), flags = b[p++];
        p += 2;
        let gct = null;
        if (flags & 0x80) {
            const n = 3 * (1 << ((flags & 7) + 1));
            gct = b.subarray(p, p + n);
            p += n;
        }
        if (!W || !H || W * H > 4096 * 4096) return null;
        const px = new Uint8ClampedArray(W * H * 4);
        const out = [];
        let delay = 100, trans = -1, disp = 0;
        const blocks = () => {
            const parts = [];
            let len = 0;
            while (p < b.length) {
                const n = b[p++];
                if (!n) break;
                parts.push(b.subarray(p, p + n));
                len += n;
                p += n;
            }
            const all = new Uint8Array(len);
            let o = 0;
            for (const x of parts) {
                all.set(x, o);
                o += x.length;
            }
            return all;
        };
        while (p < b.length && out.length < 400) {
            const kind = b[p++];
            if (kind === 0x3b) break;
            if (kind === 0x21) {
                const label = b[p++];
                if (label === 0xf9) {
                    const size = b[p++], packed = b[p];
                    delay = (b[p + 1] | (b[p + 2] << 8)) * 10;
                    trans = packed & 1 ? b[p + 3] : -1;
                    disp = (packed >> 2) & 7;
                    p += size;
                    p++;
                } else {
                    blocks();
                }
                continue;
            }
            if (kind !== 0x2c) break;
            const fx = u16(), fy = u16(), fw = u16(), fh = u16(), pk = b[p++];
            let table = gct;
            if (pk & 0x80) {
                const n = 3 * (1 << ((pk & 7) + 1));
                table = b.subarray(p, p + n);
                p += n;
            }
            const min = b[p++];
            const data = blocks();
            const idx = lzw(min, data, fw * fh);
            const saved = disp === 3 ? px.slice() : null;
            const rows = rowOrder(fh, !!(pk & 0x40));
            if (table) {
                for (let r = 0; r < fh; r++) {
                    const y = fy + rows[r];
                    if (y >= H) continue;
                    for (let c = 0; c < fw; c++) {
                        const x = fx + c;
                        const k = idx[r * fw + c];
                        if (k === trans || x >= W) continue;
                        const o = (y * W + x) * 4;
                        px[o] = table[k * 3];
                        px[o + 1] = table[k * 3 + 1];
                        px[o + 2] = table[k * 3 + 2];
                        px[o + 3] = 255;
                    }
                }
            }
            const cv = document.createElement('canvas');
            cv.width = W;
            cv.height = H;
            cv.getContext('2d').putImageData(new ImageData(px.slice(), W, H), 0, 0);
            out.push({ c: cv, d: delay <= 10 ? 100 : Math.max(20, delay) });
            if (disp === 2) {
                for (let y = fy; y < Math.min(H, fy + fh); y++) px.fill(0, (y * W + fx) * 4, (y * W + Math.min(W, fx + fw)) * 4);
            } else if (saved) {
                px.set(saved);
            }
            delay = 100;
            trans = -1;
            disp = 0;
        }
        return out;
    }
    function rowOrder(h, interlaced) {
        const rows = new Array(h);
        if (!interlaced) {
            for (let i = 0; i < h; i++) rows[i] = i;
            return rows;
        }
        let i = 0;
        for (const [start, step] of [[0, 8], [4, 8], [2, 4], [1, 2]]) for (let y = start; y < h; y += step) rows[i++] = y;
        return rows;
    }
    function lzw(min, data, n) {
        const out = new Uint8Array(n);
        const clear = 1 << min, eoi = clear + 1;
        let size = min + 1, mask = (1 << size) - 1, next = eoi + 1;
        const prefix = new Int16Array(4096), suffix = new Uint8Array(4096), stack = new Uint8Array(4097);
        for (let i = 0; i < clear; i++) {
            prefix[i] = -1;
            suffix[i] = i;
        }
        let old = -1, first = 0, op = 0, bits = 0, acc = 0, i = 0;
        while (op < n) {
            while (bits < size) {
                if (i >= data.length) return out;
                acc |= data[i++] << bits;
                bits += 8;
            }
            let code = acc & mask;
            acc >>>= size;
            bits -= size;
            if (code === clear) {
                size = min + 1;
                mask = (1 << size) - 1;
                next = eoi + 1;
                old = -1;
                continue;
            }
            if (code === eoi) break;
            if (old === -1) {
                if (code >= clear) break;
                out[op++] = suffix[code];
                old = first = code;
                continue;
            }
            const cur = code;
            let sp = 0;
            if (code >= next) {
                stack[sp++] = first;
                code = old;
            }
            while (code > eoi && sp < 4096) {
                stack[sp++] = suffix[code];
                code = prefix[code];
            }
            first = suffix[code];
            stack[sp++] = first;
            while (sp > 0 && op < n) out[op++] = stack[--sp];
            if (next < 4096) {
                prefix[next] = old;
                suffix[next] = first;
                next++;
                if (next === mask + 1 && size < 12) {
                    size++;
                    mask = (1 << size) - 1;
                }
            }
            old = cur;
        }
        return out;
    }

    const icons = new Map();
    function iconImage(svg, c, sw) {
        const key = svg + '|' + c + '|' + sw;
        let it = icons.get(key);
        if (it) return it.ok ? it.img : null;
        it = { img: new Image(), ok: false };
        icons.set(key, it);
        const safe = String(c || '#0f1024').replace(/[^#a-z0-9(),.%\s]/gi, '');
        const xml = '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 24 24" fill="none" color="' + safe + '" stroke="' + safe + '" stroke-width="' + clamp(num(sw, 2), 0.5, 4)
            + '" stroke-linecap="round" stroke-linejoin="round">' + svg + '</svg>';
        it.img.onload = () => {
            it.ok = true;
            changed();
        };
        it.img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(xml);
        if (icons.size > 500) icons.delete(icons.keys().next().value);
        return null;
    }

    const FONT_URL = 'https://fonts.bunny.net/css?family=';
    const linked = new Set(), asked = new Set();
    const fontWaits = new Set(); // one per font asked for: settles once it is in (or never comes: see whenReady)
    /** Makes sure a font is there to draw with (it is fetched once, then the deck is drawn again). */
    function ensureFont(family, weight, italic) {
        if (!family || !document.fonts) return;
        const spec = (italic ? 'italic ' : '') + (weight || 400) + ' 40px "' + family + '"';
        if (asked.has(spec)) return;
        asked.add(spec);
        let done = null;
        fontWaits.add(new Promise((res) => (done = res)));
        const go = () => document.fonts.load(spec).then((list) => {
            if (list && list.length) changed();
        }).catch(() => null).finally(done);
        let declared = false;
        try {
            document.fonts.forEach((f) => {
                if (String(f.family).replace(/["']/g, '') === family) declared = true;
            });
        } catch (e) { /* an old browser: its own fonts then */ }
        if (declared) {
            try {
                if (!document.fonts.check(spec)) go();
                else done();
            } catch (e) {
                done(); // drawn with the next font
            }
            return;
        }
        if (!D.FONTS.includes(family)) return done();
        // not on this page yet: its Bunny Fonts stylesheet comes in, then the deck is drawn again
        let link = document.querySelector('link[data-deck-font="' + family + '"]');
        if (link) {
            if (link.dataset.ready) go();
            else {
                link.addEventListener('load', go, { once: true });
                link.addEventListener('error', done, { once: true });
            }
            return;
        }
        if (linked.has(family)) return done();
        linked.add(family);
        link = document.createElement('link');
        link.rel = 'stylesheet';
        link.dataset.deckFont = family;
        link.href = FONT_URL + family.toLowerCase().replace(/\s+/g, '-') + ':400,400i,600,700,800,900&display=swap';
        link.addEventListener('load', () => {
            link.dataset.ready = '1';
            go();
        }, { once: true });
        link.addEventListener('error', done, { once: true });
        document.head.appendChild(link);
    }
    D.ensureFont = ensureFont;

    const EMOJI = '"Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", "Twemoji Mozilla", "Android Emoji", sans-serif';
    D.EMOJI_FONT = EMOJI;
    const fontOf = (el, size) => (el.it ? 'italic ' : '') + (el.fw || 400) + ' ' + Math.max(1, size) + 'px "' + (el.f || 'Plus Jakarta Sans') + '", "Plus Jakarta Sans", "Segoe UI", system-ui, ' + EMOJI;

    // ------------------------------------------------------------------
    // Drawing helpers
    // ------------------------------------------------------------------

    function now() {
        return performance.now() / 1000;
    }
    /** How big one deck pixel is on the real canvas (shadows and blur are in real pixels). */
    function scaleOf(g) {
        const m = g.getTransform ? g.getTransform() : null;
        return m ? Math.hypot(m.a, m.b) || 1 : 1;
    }
    function drawFit(g, el, sw, sh, x, y, w, h, fit) {
        if (fit === 'fill') {
            g.drawImage(el, x, y, w, h);
            return;
        }
        const s = fit === 'contain' ? Math.min(w / sw, h / sh) : Math.max(w / sw, h / sh);
        const dw = sw * s, dh = sh * s;
        if (fit === 'contain') {
            g.drawImage(el, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh);
            return;
        }
        // cover: the middle of the picture, cut to the box
        const cw = w / s, ch = h / s;
        g.drawImage(el, (sw - cw) / 2, (sh - ch) / 2, cw, ch, x, y, w, h);
    }
    D.drawFit = drawFit;
    function placeholder(g, x, y, w, h, label) {
        g.save();
        g.fillStyle = 'rgba(110,91,255,0.08)';
        g.fillRect(x, y, w, h);
        g.strokeStyle = 'rgba(110,91,255,0.55)';
        g.lineWidth = Math.max(2, Math.min(w, h) * 0.008);
        g.setLineDash([Math.max(6, Math.min(w, h) * 0.03), Math.max(5, Math.min(w, h) * 0.02)]);
        g.strokeRect(x + g.lineWidth / 2, y + g.lineWidth / 2, w - g.lineWidth, h - g.lineWidth);
        g.setLineDash([]);
        const s = Math.min(w, h);
        g.fillStyle = 'rgba(110,91,255,0.8)';
        g.font = '600 ' + Math.max(10, s * 0.075) + 'px "Plus Jakarta Sans", system-ui, sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        // a small picture sign: a frame with a hill and a sun
        const iw = s * 0.22, ih = iw * 0.76, ix = x + w / 2 - iw / 2, iy = y + h / 2 - ih / 2 - s * 0.06;
        g.lineWidth = Math.max(1.5, s * 0.012);
        g.strokeStyle = 'rgba(110,91,255,0.8)';
        g.beginPath();
        rr(g, ix, iy, iw, ih, iw * 0.12);
        g.stroke();
        g.beginPath();
        g.moveTo(ix + iw * 0.1, iy + ih * 0.85);
        g.lineTo(ix + iw * 0.42, iy + ih * 0.45);
        g.lineTo(ix + iw * 0.62, iy + ih * 0.68);
        g.lineTo(ix + iw * 0.75, iy + ih * 0.55);
        g.lineTo(ix + iw * 0.92, iy + ih * 0.85);
        g.stroke();
        g.beginPath();
        g.arc(ix + iw * 0.74, iy + ih * 0.28, iw * 0.08, 0, TAU);
        g.fill();
        if (label && h > s * 0.5 && s > 60) g.fillText(label, x + w / 2, iy + ih + s * 0.1, w * 0.9);
        g.restore();
    }

    // ------------------------------------------------------------------
    // Text
    // ------------------------------------------------------------------

    const letterSpacingWorks = typeof CanvasRenderingContext2D !== 'undefined' && 'letterSpacing' in CanvasRenderingContext2D.prototype;
    const layouts = new Map();
    let measureCv = null;
    function mg() {
        if (!measureCv) measureCv = document.createElement('canvas').getContext('2d');
        return measureCv;
    }
    function textOf(el) {
        let t = String(el.tx === undefined || el.tx === null ? '' : el.tx);
        if (el.cs === 'u') t = t.toUpperCase();
        else if (el.cs === 'l') t = t.toLowerCase();
        return t;
    }
    /**
     * The lines of a text box: [{s, w, para (its paragraph's number), first (the paragraph's first line)}], and
     * how tall they are: {lines, lh (one line), height, fs}.
     */
    function layoutText(el, fsOverride) {
        const fs = fsOverride || num(el.fs, 48);
        const pad = num(el.pad, el.bg ? fs * 0.35 : 0);
        const indent = el.list ? fs * (el.list === 'n' ? 1.5 : 1.1) : 0;
        const width = Math.max(4, num(el.w, 400) - pad * 2 - indent);
        const text = textOf(el);
        const key = [text, el.f, fs, el.fw, el.it, width, el.ls, el.list].join('\u0001');
        let L = layouts.get(key);
        if (L) return L;
        const g = mg();
        g.font = fontOf(el, fs);
        if (letterSpacingWorks) g.letterSpacing = num(el.ls, 0) + 'px';
        const lines = [];
        const paras = text.split('\n');
        paras.forEach((para, pi) => {
            const words = para.split(/(\s+)/);
            let line = '';
            let first = true;
            const push = (s) => {
                lines.push({ s, w: g.measureText(s).width, para: pi, first });
                first = false;
            };
            for (const word of words) {
                if (!word) continue;
                const next = line + word;
                if (g.measureText(next).width <= width || !line.trim()) {
                    if (g.measureText(next).width > width && !line.trim() && !/^\s+$/.test(word)) {
                        // one word wider than the box: cut it letter by letter
                        let part = '';
                        for (const ch of Array.from(word)) {
                            if (g.measureText(part + ch).width > width && part) {
                                push(part);
                                part = ch;
                            } else {
                                part += ch;
                            }
                        }
                        line = part;
                        continue;
                    }
                    line = next;
                } else {
                    push(line.replace(/\s+$/, ''));
                    line = word.replace(/^\s+/, '');
                }
            }
            push(line.replace(/\s+$/, ''));
        });
        if (letterSpacingWorks) g.letterSpacing = '0px';
        const lh = fs * num(el.lh, 1.22);
        L = { lines, lh, fs, pad, indent, height: lines.length * lh + pad * 2 };
        if (layouts.size > 3000) layouts.clear();
        layouts.set(key, L);
        return L;
    }
    /** How tall a text box's words are, in the deck's pixels (the editor grows the box to fit). */
    D.textHeight = (el) => layoutText(el).height;

    function drawText(g, el, w, h, reveal) {
        let fs = num(el.fs, 48);
        let L = layoutText(el, fs);
        if (el.fit === 'shrink' && L.height > h) {
            for (let i = 0; i < 24 && L.height > h && fs > 6; i++) {
                fs *= 0.92;
                L = layoutText(el, fs);
            }
        }
        if (el.bg) {
            g.fillStyle = el.bg;
            g.beginPath();
            rr(g, 0, 0, w, h, num(el.rad, 0));
            g.fill();
        }
        ensureFont(el.f || 'Plus Jakarta Sans', el.fw || 400, !!el.it);
        g.font = fontOf(el, fs);
        if (letterSpacingWorks) g.letterSpacing = num(el.ls, 0) + 'px';
        g.textBaseline = 'alphabetic';
        const al = el.al || 'l';
        const pad = L.pad, inner = w - pad * 2 - L.indent;
        const total = L.lines.length * L.lh;
        const va = el.va || 't';
        let y0 = va === 'm' ? (h - total) / 2 : va === 'b' ? h - pad - total : pad;
        const fill = el.c2 ? gradient(g, 0, 0, w, h, el.c || '#0f1024', el.c2, el.gang === undefined ? 90 : el.gang) : (el.c || '#0f1024');
        let left = reveal === undefined ? Infinity : reveal;
        const ascent = L.lh * 0.5 + fs * 0.34;
        let n = 0;
        for (const line of L.lines) {
            if (left <= 0) break;
            let s = line.s;
            const chars = Array.from(s);
            if (chars.length > left) s = chars.slice(0, Math.max(0, Math.floor(left))).join('');
            left -= chars.length + 1;
            const lw = g.measureText(s).width;
            let x = pad + L.indent;
            if (al === 'c') x += (inner - line.w) / 2;
            else if (al === 'r') x += inner - line.w;
            const y = y0 + ascent;
            if (el.list && line.first) {
                const mark = el.list === 'n' ? (line.para + 1) + '.' : '•';
                g.fillStyle = el.lc || fill;
                g.textAlign = 'left';
                g.fillText(mark, pad + (al === 'c' ? (inner - line.w) / 2 : al === 'r' ? inner - line.w : 0), y);
            }
            g.textAlign = 'left';
            if (el.st && num(el.sw, 0) > 0) {
                g.lineJoin = 'round';
                g.miterLimit = 2;
                g.strokeStyle = el.st;
                g.lineWidth = num(el.sw, 0) * 2;
                g.strokeText(s, x, y);
            }
            g.fillStyle = fill;
            g.fillText(s, x, y);
            if (el.u || el.s) {
                g.fillRect(x, el.u ? y + fs * 0.12 : y - fs * 0.3, lw, Math.max(1, fs * 0.06));
            }
            y0 += L.lh;
            n++;
        }
        if (letterSpacingWorks) g.letterSpacing = '0px';
        return n;
    }

    // ------------------------------------------------------------------
    // Tables and charts
    // ------------------------------------------------------------------

    function drawTable(g, el, w, h) {
        const rows = Array.isArray(el.rows) && el.rows.length ? el.rows : [['', ''], ['', '']];
        const nr = rows.length, nc = Math.max(1, ...rows.map((r) => (Array.isArray(r) ? r.length : 0)));
        const rh = h / nr, cw = w / nc;
        const fs = num(el.fs, Math.min(rh * 0.42, 40));
        const bc = el.bc || 'rgba(15,16,36,0.18)';
        ensureFont(el.f || 'Plus Jakarta Sans', 400, false);
        for (let r = 0; r < nr; r++) {
            const head = el.hdr && r === 0;
            if (head) {
                g.fillStyle = el.hc || '#6e5bff';
                g.fillRect(0, 0, w, rh);
            } else if (el.zc && r % 2 === (el.hdr ? 0 : 1)) {
                g.fillStyle = el.zc;
                g.fillRect(0, r * rh, w, rh);
            }
            const row = Array.isArray(rows[r]) ? rows[r] : [];
            for (let c = 0; c < nc; c++) {
                const text = String(row[c] === undefined || row[c] === null ? '' : row[c]);
                g.font = (head ? '700 ' : (el.fw || 400) + ' ') + fs + 'px "' + (el.f || 'Plus Jakarta Sans') + '", "Plus Jakarta Sans", system-ui, ' + EMOJI;
                g.fillStyle = head ? (el.hcc || '#ffffff') : (el.c || '#0f1024');
                g.textBaseline = 'middle';
                const al = el.al || 'l';
                g.textAlign = al === 'c' ? 'center' : al === 'r' ? 'right' : 'left';
                const px = fs * 0.5;
                const x = al === 'c' ? c * cw + cw / 2 : al === 'r' ? (c + 1) * cw - px : c * cw + px;
                g.fillText(text, x, r * rh + rh / 2, cw - px * 2);
            }
        }
        g.strokeStyle = bc;
        g.lineWidth = Math.max(1, num(el.bw, 2));
        g.beginPath();
        for (let r = 0; r <= nr; r++) {
            g.moveTo(0, r * rh);
            g.lineTo(w, r * rh);
        }
        if (el.vl !== 0) {
            for (let c = 0; c <= nc; c++) {
                g.moveTo(c * cw, 0);
                g.lineTo(c * cw, h);
            }
        }
        g.stroke();
    }

    const PALETTE = ['#6e5bff', '#ff5c4d', '#22c55e', '#f59e0b', '#06b6d4', '#ec4899', '#8b5cf6', '#14b8a6'];
    D.CHARTS = { col: 'Columns', bar: 'Bars', line: 'Line', area: 'Area', pie: 'Pie', donut: 'Donut' };
    function drawChart(g, el, w, h, grow) {
        const data = (Array.isArray(el.data) ? el.data : []).filter((d) => d && typeof d === 'object').slice(0, 24);
        if (!data.length) return;
        const pal = Array.isArray(el.pal) && el.pal.length ? el.pal : PALETTE;
        const vals = data.map((d) => Math.max(0, num(Number(d.v), 0)));
        const max = Math.max(1e-9, ...vals);
        const fs = num(el.fs, Math.max(14, Math.min(w, h) * 0.05));
        const ink = el.c || '#0f1024';
        const font = '600 ' + fs + 'px "' + (el.f || 'Plus Jakarta Sans') + '", "Plus Jakarta Sans", system-ui, sans-serif';
        ensureFont(el.f || 'Plus Jakarta Sans', 600, false);
        g.font = font;
        g.textBaseline = 'middle';
        const k = grow === undefined ? 1 : grow;
        const kind = el.kind || 'col';
        if (kind === 'pie' || kind === 'donut') {
            const total = vals.reduce((a, b) => a + b, 0) || 1;
            const lw = el.leg === 0 ? 0 : Math.min(w * 0.38, fs * 9);
            const r = Math.min((w - lw) / 2, h / 2) * 0.92, cx = (w - lw) / 2, cy = h / 2;
            let a = -Math.PI / 2;
            data.forEach((d, i) => {
                const da = (vals[i] / total) * TAU * k;
                g.fillStyle = pal[i % pal.length];
                g.beginPath();
                g.moveTo(cx, cy);
                g.arc(cx, cy, r, a, a + da);
                g.closePath();
                g.fill();
                a += da;
            });
            if (kind === 'donut') {
                g.save();
                g.globalCompositeOperation = 'destination-out';
                g.beginPath();
                g.arc(cx, cy, r * 0.58, 0, TAU);
                g.fill();
                g.restore();
            }
            if (lw) {
                g.textAlign = 'left';
                data.forEach((d, i) => {
                    const y = h / 2 + (i - (data.length - 1) / 2) * fs * 1.6;
                    g.fillStyle = pal[i % pal.length];
                    g.beginPath();
                    rr(g, w - lw + fs * 0.4, y - fs * 0.4, fs * 0.8, fs * 0.8, fs * 0.2);
                    g.fill();
                    g.fillStyle = ink;
                    g.fillText(String(d.l || '') + (el.val ? '  ' + fmt(vals[i]) : ''), w - lw + fs * 1.6, y, lw - fs * 1.8);
                });
            }
            return;
        }
        const lab = fs * 1.7;
        const left = kind === 'bar' ? Math.min(w * 0.3, fs * 7) : fs * 0.5;
        const top = el.val ? fs * 1.4 : fs * 0.4;
        const pw = w - left - fs * 0.5, ph = h - top - (kind === 'bar' ? fs * 0.4 : lab);
        if (el.grid) {
            g.strokeStyle = D.hexA(ink, 0.14);
            g.lineWidth = Math.max(1, fs * 0.05);
            g.beginPath();
            for (let i = 0; i <= 4; i++) {
                if (kind === 'bar') {
                    const x = left + (pw * i) / 4;
                    g.moveTo(x, top);
                    g.lineTo(x, top + ph);
                } else {
                    const y = top + ph - (ph * i) / 4;
                    g.moveTo(left, y);
                    g.lineTo(left + pw, y);
                }
            }
            g.stroke();
        }
        const n = data.length;
        if (kind === 'line' || kind === 'area') {
            const pts = vals.map((v, i) => [left + (n === 1 ? pw / 2 : (pw * i) / (n - 1)), top + ph - (v / max) * ph * k]);
            const col = pal[0];
            if (kind === 'area') {
                g.fillStyle = D.hexA(col, 0.3);
                g.beginPath();
                g.moveTo(pts[0][0], top + ph);
                pts.forEach((q) => g.lineTo(q[0], q[1]));
                g.lineTo(pts[pts.length - 1][0], top + ph);
                g.closePath();
                g.fill();
            }
            g.strokeStyle = col;
            g.lineWidth = Math.max(2, fs * 0.22);
            g.lineJoin = 'round';
            g.lineCap = 'round';
            g.beginPath();
            pts.forEach((q, i) => (i ? g.lineTo(q[0], q[1]) : g.moveTo(q[0], q[1])));
            g.stroke();
            pts.forEach((q, i) => {
                g.fillStyle = '#ffffff';
                g.beginPath();
                g.arc(q[0], q[1], fs * 0.32, 0, TAU);
                g.fill();
                g.strokeStyle = col;
                g.lineWidth = Math.max(2, fs * 0.14);
                g.stroke();
                g.fillStyle = ink;
                g.textAlign = 'center';
                g.fillText(String(data[i].l || ''), q[0], top + ph + lab / 2, pw / n);
                if (el.val) g.fillText(fmt(vals[i]), q[0], q[1] - fs * 0.9);
            });
            return;
        }
        const gap = 0.28;
        data.forEach((d, i) => {
            const col = pal[i % pal.length];
            g.fillStyle = col;
            if (kind === 'bar') {
                const bh = ph / n, y = top + i * bh + bh * gap / 2, len = (vals[i] / max) * pw * k;
                g.beginPath();
                rr(g, left, y, Math.max(1, len), bh * (1 - gap), Math.min(bh * 0.2, len / 2));
                g.fill();
                g.fillStyle = ink;
                g.textAlign = 'right';
                g.fillText(String(d.l || ''), left - fs * 0.4, y + bh * (1 - gap) / 2, left - fs * 0.6);
                if (el.val) {
                    g.textAlign = 'left';
                    g.fillText(fmt(vals[i]), left + len + fs * 0.35, y + bh * (1 - gap) / 2);
                }
            } else {
                const bw = pw / n, x = left + i * bw + bw * gap / 2, len = (vals[i] / max) * ph * k;
                g.beginPath();
                rr(g, x, top + ph - len, bw * (1 - gap), Math.max(1, len), Math.min(bw * 0.18, len / 2));
                g.fill();
                g.fillStyle = ink;
                g.textAlign = 'center';
                g.fillText(String(d.l || ''), x + bw * (1 - gap) / 2, top + ph + lab / 2, bw);
                if (el.val) g.fillText(fmt(vals[i]), x + bw * (1 - gap) / 2, top + ph - len - fs * 0.7);
            }
        });
    }
    function fmt(v) {
        if (Math.abs(v) >= 1e6) return (v / 1e6).toFixed(v % 1e6 ? 1 : 0) + 'M';
        if (Math.abs(v) >= 1e4) return (v / 1e3).toFixed(v % 1e3 ? 1 : 0) + 'K';
        return String(Math.round(v * 100) / 100);
    }

    // ------------------------------------------------------------------
    // Lines
    // ------------------------------------------------------------------

    function arrowHead(g, kind, x, y, dir, size, col) {
        if (!kind || kind === 'none') return;
        g.save();
        g.translate(x, y);
        g.rotate(dir);
        g.fillStyle = col;
        g.strokeStyle = col;
        g.beginPath();
        if (kind === 'dot') {
            g.arc(0, 0, size * 0.55, 0, TAU);
            g.fill();
        } else if (kind === 'bar') {
            g.lineWidth = size * 0.35;
            g.moveTo(0, -size * 0.8);
            g.lineTo(0, size * 0.8);
            g.stroke();
        } else if (kind === 'tri') {
            g.moveTo(size * 0.6, 0);
            g.lineTo(-size * 1.1, -size * 0.85);
            g.lineTo(-size * 1.1, size * 0.85);
            g.closePath();
            g.fill();
        } else {
            g.lineWidth = size * 0.42;
            g.lineCap = 'round';
            g.lineJoin = 'round';
            g.moveTo(-size * 1.1, -size * 0.95);
            g.lineTo(size * 0.1, 0);
            g.lineTo(-size * 1.1, size * 0.95);
            g.stroke();
        }
        g.restore();
    }
    function drawLine(g, el, w, h) {
        const sw = Math.max(1, num(el.sw, 6)), col = el.c || '#0f1024';
        const y = h / 2;
        const head = sw * 2.2;
        const a1 = el.a1 && el.a1 !== 'none', a2 = el.a2 && el.a2 !== 'none';
        g.strokeStyle = col;
        g.lineWidth = sw;
        g.lineCap = el.dash === 'dot' ? 'round' : 'round';
        if (el.dash === 'dash') g.setLineDash([sw * 3, sw * 2.2]);
        else if (el.dash === 'dot') g.setLineDash([0.01, sw * 2]);
        g.beginPath();
        g.moveTo(a1 && el.a1 !== 'dot' ? head * 0.6 : 0, y);
        g.lineTo(a2 && el.a2 !== 'dot' ? w - head * 0.6 : w, y);
        g.stroke();
        g.setLineDash([]);
        if (a1) arrowHead(g, el.a1, el.a1 === 'arrow' ? head * 0.2 : head * 0.5, y, Math.PI, head, col);
        if (a2) arrowHead(g, el.a2, w - (el.a2 === 'arrow' ? head * 0.2 : head * 0.5), y, 0, head, col);
    }

    // ------------------------------------------------------------------
    // One element
    // ------------------------------------------------------------------

    /** How an element looks this moment of its entrance: {a: alpha, dx, dy, s: scale, sx, r, blur, clip, reveal, grow}. */
    function enter(el, t, W, H) {
        const out = { a: 1, dx: 0, dy: 0, s: 1, sx: 1, sy: 1, r: 0, blur: 0, clip: 1, clipU: 1, reveal: undefined, grow: 1 };
        const an = el.an;
        if (!an || !an.t || an.t === 'none' || t === undefined) return out;
        const d = clamp(num(an.d, 0.6), 0.05, 10), dl = clamp(num(an.dl, 0), 0, 60);
        const raw = clamp((t - dl) / d, 0, 1);
        if (raw >= 1) return out;
        const p = ease.out(raw);
        const m = Math.min(W, H) * 0.08;
        switch (an.t) {
            case 'fade': out.a = raw; break;
            case 'rise': out.a = p; out.dy = (1 - p) * m; break;
            case 'drop': out.a = p; out.dy = -(1 - p) * m; break;
            case 'left': out.a = p; out.dx = -(1 - p) * m * 2; break;
            case 'right': out.a = p; out.dx = (1 - p) * m * 2; break;
            case 'zoom': out.a = p; out.s = 0.6 + 0.4 * p; break;
            case 'pop': out.a = Math.min(1, raw * 3); out.s = Math.max(0.01, ease.back(raw)); break;
            case 'bounce': out.a = Math.min(1, raw * 4); out.dy = -(1 - ease.bounce(raw)) * m * 3; break;
            case 'spin': out.a = p; out.r = (1 - p) * -180; out.s = 0.5 + 0.5 * p; break;
            case 'flip': out.a = Math.min(1, raw * 2); out.sx = Math.max(0.02, p); break;
            case 'blur': out.a = p; out.blur = (1 - p) * 18; break;
            case 'wipe': out.clip = p; break;
            case 'wipe-u': out.clipU = p; break;
            case 'grow': out.a = Math.min(1, raw * 2); out.sx = Math.max(0.01, p); out.sy = Math.max(0.01, p); break;
            case 'swing': out.a = p; out.r = Math.sin((1 - p) * Math.PI * 2.5) * 18 * (1 - p); break;
            case 'elastic': out.a = Math.min(1, raw * 3); out.s = Math.max(0.01, ease.elastic(raw)); break;
            case 'type': out.reveal = el.t === 'text' ? raw * Array.from(textOf(el)).length : undefined; if (el.t !== 'text') out.a = raw; break;
            default: out.a = raw;
        }
        out.grow = p;
        return out;
    }
    /** The latest moment an element of the slide is still coming in (seconds). */
    function settleTime(slide) {
        let end = 0;
        for (const el of (slide && slide.els) || []) {
            if (el.an && el.an.t && el.an.t !== 'none') end = Math.max(end, num(el.an.dl, 0) + num(el.an.d, 0.6));
        }
        return end;
    }
    D.settleTime = settleTime;

    function loop(el, time) {
        const lp = el.lp;
        if (!lp || !lp.t || lp.t === 'none') return null;
        const sp = clamp(num(lp.s, 1), 0.1, 5), t = time * sp;
        const o = { dx: 0, dy: 0, s: 1, r: 0, a: 1 };
        const m = Math.min(num(el.w, 100), num(el.h, 100));
        switch (lp.t) {
            case 'pulse': o.s = 1 + 0.06 * Math.sin(t * 4); break;
            case 'float': o.dy = Math.sin(t * 2) * m * 0.06; break;
            case 'bounce': o.dy = -Math.abs(Math.sin(t * 3.2)) * m * 0.12; break;
            case 'wobble': o.r = Math.sin(t * 5) * 6; break;
            case 'spin': o.r = (t * 90) % 360; break;
            case 'shake': o.dx = Math.sin(t * 40) * m * 0.02 * (Math.sin(t * 2) > 0.6 ? 1 : 0); break;
            case 'blink': o.a = 0.35 + 0.65 * (0.5 + 0.5 * Math.cos(t * 4)); break;
            case 'swing': o.r = Math.sin(t * 2.5) * 12; break;
            case 'heartbeat': { const q = (t * 1.2) % 1; o.s = 1 + (q < 0.14 ? Math.sin(q / 0.14 * Math.PI) * 0.1 : q < 0.3 ? Math.sin((q - 0.14) / 0.16 * Math.PI) * 0.06 : 0); break; }
            default: return null;
        }
        return o;
    }

    function moves(el) {
        return !!((el.lp && el.lp.t && el.lp.t !== 'none') || (el.t === 'img' && el.src && D.isGif(el.src)));
    }

    function drawEl(g, el, deck, o) {
        if (el.hide && !o.edit) return;
        const W = deck.w, H = deck.h;
        const x = num(el.x, 0), y = num(el.y, 0), w = Math.max(1, num(el.w, 100)), h = Math.max(1, num(el.h, 100));
        const A = enter(el, o.t, W, H);
        const L = loop(el, o.time);
        const alpha = clamp(num(el.o, 1), 0, 1) * A.a * (L ? L.a : 1) * (el.hide ? 0.35 : 1);
        if (alpha <= 0.003 || A.s <= 0.003) return;
        const k = scaleOf(g);
        g.save();
        g.globalAlpha *= alpha;
        g.translate(x + w / 2 + A.dx + (L ? L.dx : 0), y + h / 2 + A.dy + (L ? L.dy : 0));
        const rot = num(el.r, 0) + A.r + (L ? L.r : 0);
        if (rot) g.rotate(rot * Math.PI / 180);
        const s = A.s * (L ? L.s : 1);
        g.scale(s * A.sx * (el.fh ? -1 : 1), s * A.sy * (el.fv ? -1 : 1));
        g.translate(-w / 2, -h / 2);
        if (A.clip < 1 || A.clipU < 1) {
            g.beginPath();
            if (A.clip < 1) g.rect(-w * 0.1, -h * 0.1, (w * 1.2) * A.clip, h * 1.2);
            else g.rect(-w * 0.1, -h * 0.1 + h * 1.2 * (1 - A.clipU), w * 1.2, h * 1.2 * A.clipU);
            g.clip();
        }
        const fx = el.fx || {};
        const filters = [];
        if (num(fx.bl, 0) > 0) filters.push('blur(' + (num(fx.bl, 0) * k).toFixed(1) + 'px)');
        if (A.blur > 0) filters.push('blur(' + (A.blur * k).toFixed(1) + 'px)');
        if (el.t === 'img' && el.flt && D.FILTERS[el.flt] && D.FILTERS[el.flt][1]) filters.push(D.FILTERS[el.flt][1]);
        if (filters.length) g.filter = filters.join(' ');
        if (fx.sh && fx.sh.c) {
            g.shadowColor = fx.sh.c;
            g.shadowBlur = num(fx.sh.b, 20) * k;
            g.shadowOffsetX = num(fx.sh.x, 0) * k;
            g.shadowOffsetY = num(fx.sh.y, 10) * k;
        } else if (fx.gl && fx.gl.c) {
            g.shadowColor = fx.gl.c;
            g.shadowBlur = num(fx.gl.b, 30) * k;
            g.shadowOffsetX = 0;
            g.shadowOffsetY = 0;
        }
        try {
            drawBody(g, el, w, h, o, A);
            if (fx.gl && fx.gl.c && !(fx.sh && fx.sh.c)) drawBody(g, el, w, h, o, A); // twice: a stronger glow
        } finally {
            g.restore();
        }
    }

    function drawBody(g, el, w, h, o, A) {
        switch (el.t) {
            case 'text':
                drawText(g, el, w, h, A.reveal);
                break;
            case 'shape': {
                const key = SH[el.sh] ? el.sh : 'rect';
                D.shapePath(g, key, w, h, el);
                const eo = SH[key].eo ? 'evenodd' : 'nonzero';
                if (el.c !== 'none') {
                    g.fillStyle = el.c2 ? gradient(g, 0, 0, w, h, el.c || '#6e5bff', el.c2, el.gang) : (el.c || '#6e5bff');
                    g.fill(eo);
                }
                if (el.st && num(el.sw, 0) > 0) {
                    g.shadowColor = 'transparent';
                    g.strokeStyle = el.st;
                    g.lineWidth = num(el.sw, 0);
                    g.lineJoin = 'round';
                    if (el.dash === 'dash') g.setLineDash([el.sw * 3, el.sw * 2]);
                    else if (el.dash === 'dot') {
                        g.lineCap = 'round';
                        g.setLineDash([0.01, el.sw * 2]);
                    }
                    g.stroke();
                    g.setLineDash([]);
                }
                break;
            }
            case 'line':
                drawLine(g, el, w, h);
                break;
            case 'emoji': {
                const size = Math.min(w, h) * 0.86;
                g.font = size + 'px ' + EMOJI;
                g.textAlign = 'center';
                g.textBaseline = 'middle';
                g.fillStyle = '#000';
                const m = g.measureText(el.ch || '🙂');
                const asc = m.actualBoundingBoxAscent || size * 0.8, desc = m.actualBoundingBoxDescent || size * 0.1;
                g.textBaseline = 'alphabetic';
                g.fillText(el.ch || '🙂', w / 2, h / 2 + (asc - desc) / 2);
                break;
            }
            case 'icon': {
                if (!el.svg) break;
                const img = iconImage(el.svg, el.c || '#0f1024', el.sw);
                if (img) {
                    const s = Math.min(w, h);
                    g.drawImage(img, (w - s) / 2, (h - s) / 2, s, s);
                }
                break;
            }
            case 'img': {
                const pic = el.src ? picture(el.src, o.time) : null;
                const clipPath = () => {
                    if (el.mask && SH[el.mask]) D.shapePath(g, el.mask, w, h, el);
                    else {
                        g.beginPath();
                        rr(g, 0, 0, w, h, num(el.rad, 0));
                    }
                };
                if (!pic) {
                    if (o.edit && !el.src) placeholder(g, 0, 0, w, h, 'Double-click to add a picture');
                    else if (o.edit) {
                        g.fillStyle = 'rgba(127,127,127,0.15)';
                        g.fillRect(0, 0, w, h);
                    }
                    break;
                }
                const shaped = (el.mask && SH[el.mask]) || num(el.rad, 0) > 0;
                if (shaped && (g.shadowColor && g.shadowColor !== 'rgba(0, 0, 0, 0)' && g.shadowColor !== 'transparent')) {
                    // the shadow follows the shape: draw the shape filled under the picture
                    clipPath();
                    g.fillStyle = '#000';
                    g.fill();
                    g.shadowColor = 'transparent';
                }
                g.save();
                if (shaped) {
                    clipPath();
                    g.clip();
                }
                drawFit(g, pic.el, pic.w, pic.h, 0, 0, w, h, el.fit || 'cover');
                g.restore();
                if (el.bc && num(el.bw, 0) > 0) {
                    g.shadowColor = 'transparent';
                    clipPath();
                    g.strokeStyle = el.bc;
                    g.lineWidth = num(el.bw, 0);
                    g.stroke();
                }
                break;
            }
            case 'table':
                drawTable(g, el, w, h);
                break;
            case 'chart':
                drawChart(g, el, w, h, el.an && el.an.t && el.an.t !== 'none' ? A.grow : 1);
                break;
            default:
        }
    }

    // ------------------------------------------------------------------
    // A slide, and one slide into the next
    // ------------------------------------------------------------------

    const slideOf = (deck, i) => {
        const list = (deck && deck.doc && deck.doc.slides) || [];
        return list[clamp(Math.round(i) || 0, 0, Math.max(0, list.length - 1))] || null;
    };
    D.slideOf = slideOf;
    D.count = (deck) => ((deck && deck.doc && deck.doc.slides) || []).length;

    /**
     * Slide i of the deck into rect [x, y, w, h] (the deck's own shape is the caller's to keep).
     * Answers true while something on it moves (elements coming in, loops, GIFs, a moving background).
     */
    D.drawSlide = function (g, deck, i, rect, opts) {
        const o = Object.assign({ t: undefined, time: now(), edit: false, skip: null }, opts || {});
        const slide = slideOf(deck, i);
        const W = deck.w || 1920, H = deck.h || 1080;
        const [x, y, w, h] = rect || [0, 0, W, H];
        g.save();
        g.translate(x, y);
        g.scale(w / W, h / H);
        g.beginPath();
        g.rect(0, 0, W, H);
        g.clip();
        let moving = false;
        if (!slide) {
            g.fillStyle = '#ffffff';
            g.fillRect(0, 0, W, H);
            g.restore();
            return false;
        }
        try {
            drawBg(g, slide.bg, W, H, o);
            moving = D.isMovingBg(slide.bg);
            for (const el of slide.els || []) {
                if (o.skip && o.skip.has(el.id)) continue;
                try {
                    drawEl(g, el, { w: W, h: H }, o);
                } catch (e) {
                    if (window.console) console.warn('Deck: could not draw', el.id, e);
                }
                if (!moving && moves(el)) moving = true;
            }
        } finally {
            g.restore();
        }
        if (o.t !== undefined && o.t < settleTime(slide)) moving = true;
        return moving;
    };
    /** Does slide i ever move by itself (so a still copy of it can't be kept)? */
    D.slideMoves = function (deck, i) {
        const s = slideOf(deck, i);
        if (!s) return false;
        return D.isMovingBg(s.bg) || (s.els || []).some(moves);
    };

    // two canvases a transition draws its slides into
    const scratch = [null, null];
    function scratchCanvas(n, w, h) {
        let c = scratch[n];
        if (!c) c = scratch[n] = document.createElement('canvas');
        if (c.width !== w || c.height !== h) {
            c.width = w;
            c.height = h;
        }
        return c;
    }
    /** How long a slide's way in lasts (s), and what it is. */
    D.transitionOf = function (deck, i, override) {
        const s = slideOf(deck, i);
        const tr = override && override.t ? override : (s && s.tr) || null;
        if (!tr || !tr.t || tr.t === 'none' || !D.TRANSITIONS[tr.t]) return { t: 'none', d: 0 };
        return { t: tr.t, d: clamp(num(tr.d, 0.7), 0.1, 4) };
    };

    /**
     * Slide `from` turning into slide `to` at p (0..1) of the transition `tr` ({t, d}), into rect.
     * Both slides are drawn into canvases of the rect's size first (o.dpr: real pixels per rect pixel).
     */
    D.drawTransition = function (g, deck, from, to, p, tr, rect, opts) {
        const o = Object.assign({ time: now(), dpr: 1 }, opts || {});
        const [x, y, w, h] = rect;
        const cw = Math.max(2, Math.round(w * o.dpr)), ch = Math.max(2, Math.round(h * o.dpr));
        const A = scratchCanvas(0, cw, ch), B = scratchCanvas(1, cw, ch);
        const ga = A.getContext('2d'), gb = B.getContext('2d');
        ga.setTransform(1, 0, 0, 1, 0, 0);
        gb.setTransform(1, 0, 0, 1, 0, 0);
        ga.clearRect(0, 0, cw, ch);
        gb.clearRect(0, 0, cw, ch);
        D.drawSlide(ga, deck, from, [0, 0, cw, ch], { time: o.time, edit: o.edit });
        D.drawSlide(gb, deck, to, [0, 0, cw, ch], { time: o.time, edit: o.edit, t: 0 });
        compose(g, A, B, clamp(p, 0, 1), tr.t, x, y, w, h);
    };

    function compose(g, A, B, p, kind, x, y, w, h) {
        const e = ease.inOut(p);
        const draw = (c, dx, dy, s, alpha, sx) => {
            if (alpha <= 0) return;
            g.save();
            g.globalAlpha *= alpha;
            g.translate(x + w / 2 + dx, y + h / 2 + dy);
            g.scale(s * (sx === undefined ? 1 : sx), s);
            g.drawImage(c, -w / 2, -h / 2, w, h);
            g.restore();
        };
        const clipDraw = (c, path) => {
            g.save();
            g.beginPath();
            path();
            g.clip();
            g.drawImage(c, x, y, w, h);
            g.restore();
        };
        g.save();
        g.beginPath();
        g.rect(x, y, w, h);
        g.clip();
        switch (kind) {
            case 'black':
            case 'white':
                g.fillStyle = kind === 'black' ? '#000' : '#fff';
                g.fillRect(x, y, w, h);
                if (p < 0.5) draw(A, 0, 0, 1, 1 - p * 2);
                else draw(B, 0, 0, 1, (p - 0.5) * 2);
                break;
            case 'slide-l': draw(A, 0, 0, 1, 1); draw(B, (1 - e) * w, 0, 1, 1); break;
            case 'slide-r': draw(A, 0, 0, 1, 1); draw(B, -(1 - e) * w, 0, 1, 1); break;
            case 'slide-u': draw(A, 0, 0, 1, 1); draw(B, 0, (1 - e) * h, 1, 1); break;
            case 'slide-d': draw(A, 0, 0, 1, 1); draw(B, 0, -(1 - e) * h, 1, 1); break;
            case 'push-l': draw(A, -e * w, 0, 1, 1); draw(B, (1 - e) * w, 0, 1, 1); break;
            case 'push-r': draw(A, e * w, 0, 1, 1); draw(B, -(1 - e) * w, 0, 1, 1); break;
            case 'push-u': draw(A, 0, -e * h, 1, 1); draw(B, 0, (1 - e) * h, 1, 1); break;
            case 'push-d': draw(A, 0, e * h, 1, 1); draw(B, 0, -(1 - e) * h, 1, 1); break;
            case 'uncover-l': draw(B, 0, 0, 1, 1); draw(A, -e * w, 0, 1, 1); break;
            case 'uncover-r': draw(B, 0, 0, 1, 1); draw(A, e * w, 0, 1, 1); break;
            case 'zoom-in': draw(A, 0, 0, 1 + e * 0.15, 1 - e); draw(B, 0, 0, 0.6 + 0.4 * e, e); break;
            case 'zoom-out': draw(B, 0, 0, 1.25 - 0.25 * e, e); draw(A, 0, 0, 1 - 0.3 * e, 1 - e); break;
            case 'flip':
                g.fillStyle = '#000';
                g.fillRect(x, y, w, h);
                if (e < 0.5) draw(A, 0, 0, 1, 1, Math.max(0.001, 1 - e * 2));
                else draw(B, 0, 0, 1, 1, Math.max(0.001, (e - 0.5) * 2));
                break;
            case 'flip-v':
                g.fillStyle = '#000';
                g.fillRect(x, y, w, h);
                g.save();
                g.translate(x, y + h / 2);
                g.scale(1, Math.max(0.001, e < 0.5 ? 1 - e * 2 : (e - 0.5) * 2));
                g.drawImage(e < 0.5 ? A : B, 0, -h / 2, w, h);
                g.restore();
                break;
            case 'cube': {
                g.fillStyle = '#000';
                g.fillRect(x, y, w, h);
                const wa = w * (1 - e), wb = w * e;
                g.save();
                g.globalAlpha *= 1 - e * 0.6;
                g.drawImage(A, x, y + h * 0.06 * e, wa, h * (1 - 0.12 * e));
                g.restore();
                g.save();
                g.globalAlpha *= 0.4 + e * 0.6;
                g.drawImage(B, x + wa, y + h * 0.06 * (1 - e), wb, h * (1 - 0.12 * (1 - e)));
                g.restore();
                break;
            }
            case 'wipe-l': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.rect(x, y, w * e, h)); break;
            case 'wipe-r': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.rect(x + w * (1 - e), y, w * e, h)); break;
            case 'wipe-u': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.rect(x, y + h * (1 - e), w, h * e)); break;
            case 'wipe-d': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.rect(x, y, w, h * e)); break;
            case 'circle': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.arc(x + w / 2, y + h / 2, (Math.hypot(w, h) / 2) * e, 0, TAU)); break;
            case 'diamond': {
                draw(A, 0, 0, 1, 1);
                const r = (w + h) / 2 * e;
                clipDraw(B, () => {
                    g.moveTo(x + w / 2, y + h / 2 - r);
                    g.lineTo(x + w / 2 + r, y + h / 2);
                    g.lineTo(x + w / 2, y + h / 2 + r);
                    g.lineTo(x + w / 2 - r, y + h / 2);
                    g.closePath();
                });
                break;
            }
            case 'blinds':
            case 'blinds-v': {
                draw(A, 0, 0, 1, 1);
                const n = 8;
                clipDraw(B, () => {
                    for (let i = 0; i < n; i++) {
                        if (kind === 'blinds') g.rect(x, y + (h / n) * i, w, (h / n) * e);
                        else g.rect(x + (w / n) * i, y, (w / n) * e, h);
                    }
                });
                break;
            }
            case 'split': draw(A, 0, 0, 1, 1); clipDraw(B, () => g.rect(x + w / 2 - (w / 2) * e, y, w * e, h)); break;
            case 'clock':
                draw(A, 0, 0, 1, 1);
                clipDraw(B, () => {
                    g.moveTo(x + w / 2, y + h / 2);
                    g.arc(x + w / 2, y + h / 2, Math.hypot(w, h), -Math.PI / 2, -Math.PI / 2 + TAU * e);
                    g.closePath();
                });
                break;
            case 'checker': {
                draw(A, 0, 0, 1, 1);
                const n = 6, m = Math.round(n * h / w) || 4, cw = w / n, ch = h / m;
                clipDraw(B, () => {
                    for (let i = 0; i < n; i++) {
                        for (let j = 0; j < m; j++) {
                            const lag = ((i + j) % 2) * 0.5;
                            const k = clamp((e - lag) * 2, 0, 1);
                            g.rect(x + i * cw, y + j * ch, cw * k, ch);
                        }
                    }
                });
                break;
            }
            case 'blur':
                g.save();
                g.filter = 'blur(' + (Math.sin(p * Math.PI) * Math.min(w, h) * 0.03).toFixed(1) + 'px)';
                draw(A, 0, 0, 1, 1 - e);
                draw(B, 0, 0, 1, e);
                g.restore();
                break;
            case 'spin':
                draw(A, 0, 0, 1, 1);
                g.save();
                g.globalAlpha *= e;
                g.translate(x + w / 2, y + h / 2);
                g.rotate((1 - e) * -Math.PI);
                g.scale(Math.max(0.01, e), Math.max(0.01, e));
                g.drawImage(B, -w / 2, -h / 2, w, h);
                g.restore();
                break;
            case 'dissolve': {
                draw(A, 0, 0, 1, 1);
                const n = 14, m = Math.max(4, Math.round(n * h / w)), cw = w / n, ch = h / m;
                clipDraw(B, () => {
                    for (let i = 0; i < n; i++) for (let j = 0; j < m; j++) if (hash(i * 31 + j) < e) g.rect(x + i * cw - 0.5, y + j * ch - 0.5, cw + 1, ch + 1);
                });
                break;
            }
            default: // fade
                draw(A, 0, 0, 1, 1);
                draw(B, 0, 0, 1, e);
        }
        g.restore();
    }

    // ------------------------------------------------------------------
    // A player: the slide shown now, the way into it, a still copy while nothing moves
    // ------------------------------------------------------------------

    /**
     * One place a deck shows. show(deck, i, at, from) says slide i shows since `at` (seconds of the clock
     * given to draw) and came from slide `from`; draw(g, rect, clock, opts) draws this moment and answers
     * true while it moves. opts: {dpr, tr: a transition that replaces the slides' own, edit}.
     */
    D.player = function () {
        const P = { deck: null, i: 0, at: -1e9, from: -1, cache: null, sig: '' };
        P.show = function (deck, i, at, from) {
            P.deck = deck;
            P.i = Math.max(0, Math.round(i) || 0);
            P.at = typeof at === 'number' ? at : -1e9;
            P.from = typeof from === 'number' ? from : -1;
        };
        P.draw = function (g, rect, clock, opts) {
            const o = opts || {};
            const deck = P.deck;
            if (!deck) return false;
            const dpr = o.dpr || 1;
            const since = clock - P.at;
            const tr = D.transitionOf(deck, P.i, o.tr);
            const time = o.time === undefined ? clock : o.time;
            if (P.from >= 0 && P.from !== P.i && tr.d > 0 && since >= 0 && since < tr.d) {
                D.drawTransition(g, deck, P.from, P.i, since / tr.d, tr, rect, { time, dpr, edit: o.edit });
                return true;
            }
            const t = since - (P.from >= 0 && P.from !== P.i ? tr.d : 0);
            const slide = slideOf(deck, P.i);
            const settled = t >= settleTime(slide) + 0.05;
            if (settled && !D.slideMoves(deck, P.i)) {
                // a still slide: drawn once into a canvas of its size, then copied
                const cw = Math.max(2, Math.round(rect[2] * dpr)), ch = Math.max(2, Math.round(rect[3] * dpr));
                const sig = [deck.version, deck.id, P.i, cw, ch, D.version, o.edit ? 1 : 0].join('|');
                if (sig !== P.sig || !P.cache) {
                    if (!P.cache) P.cache = document.createElement('canvas');
                    P.cache.width = cw;
                    P.cache.height = ch;
                    const cg = P.cache.getContext('2d');
                    cg.clearRect(0, 0, cw, ch);
                    D.drawSlide(cg, deck, P.i, [0, 0, cw, ch], { time, edit: o.edit });
                    P.sig = sig;
                }
                g.drawImage(P.cache, rect[0], rect[1], rect[2], rect[3]);
                return false;
            }
            return D.drawSlide(g, deck, P.i, rect, { t, time, edit: o.edit });
        };
        return P;
    };

    /** A picture of slide i, about `size` pixels on its long side (a canvas, drawn again when a picture arrives). */
    D.thumb = function (deck, i, size, canvas) {
        const W = deck.w || 1920, H = deck.h || 1080;
        const k = (size || 320) / Math.max(W, H);
        const c = canvas || document.createElement('canvas');
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        c.width = Math.max(2, Math.round(W * k * dpr));
        c.height = Math.max(2, Math.round(H * k * dpr));
        const g = c.getContext('2d');
        g.clearRect(0, 0, c.width, c.height);
        D.drawSlide(g, deck, i, [0, 0, c.width, c.height], { time: 0 });
        return c;
    };

    // ------------------------------------------------------------------
    // Decks by link (the room's guests read a deck by its play link)
    // ------------------------------------------------------------------

    const decks = new Map(); // url -> {deck, err, p, used}
    /** The deck at a play link ({id, name, w, h, version, doc}), or null while it loads; it loads once. */
    D.fromLink = function (url) {
        if (!url || !sameSite(url)) return null;
        let d = decks.get(url);
        if (!d) {
            d = { deck: null, err: null, p: null, used: 0 };
            decks.set(url, d);
            d.p = fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then((r) => {
                    if (!r.ok) throw new Error(r.status === 404 ? 'This deck was deleted.' : 'The deck did not load.');
                    return r.json();
                })
                .then((j) => {
                    d.deck = { id: j.id, name: j.name, w: j.w, h: j.h, version: j.version, doc: j.doc || { slides: [] } };
                    (d.deck.doc.slides || []).forEach((s) => (s.els || []).forEach((el) => {
                        if (el.t === 'img' && el.src) load(el.src);
                    }));
                    changed();
                })
                .catch((e) => {
                    d.err = e;
                    changed();
                });
        }
        d.used = performance.now();
        return d.deck;
    };
    D.linkError = (url) => {
        const d = decks.get(url);
        return d && d.err ? d.err : null;
    };
    /**
     * The deck at a play link with its pictures and fonts in, for a finished video: resolves with the deck,
     * or rejects when it did not load. Pictures and fonts that take longer than `ms` are given up on.
     */
    D.whenReady = async function (url, ms) {
        D.fromLink(url);
        const d = decks.get(url);
        if (!d) throw new Error('This deck is not on this site.');
        await d.p;
        if (!d.deck) throw d.err || new Error('The deck did not load.');
        // every slide drawn once, small, so each picture and font it uses is asked for
        const c = document.createElement('canvas');
        c.width = 32;
        c.height = 18;
        const g = c.getContext('2d');
        for (let i = 0; i < D.count(d.deck); i++) D.drawSlide(g, d.deck, i, [0, 0, 32, 18], { time: 0 });
        const waits = [...Array.from(pics.values()).map((p) => p.ready), ...fontWaits];
        let timer = 0;
        await Promise.race([Promise.all(waits), new Promise((res) => (timer = setTimeout(res, ms || 20000)))]);
        clearTimeout(timer);
        if (document.fonts && document.fonts.ready) await document.fonts.ready;
        return d.deck;
    };
    setInterval(() => {
        const t = performance.now();
        for (const [url, d] of decks) if (d.deck && t - d.used > 15 * 60000) decks.delete(url);
    }, 60000);
})();
