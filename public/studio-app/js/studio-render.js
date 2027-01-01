/*
 * Meetly Studio compositor (ported from DS AXIS Studio): the compositor (Studio.R). One function draws a frame of a
 * project at time t onto a 2D canvas; the editor's preview and the MP4
 * export both call it, so what is seen is what is exported.
 *
 * Project (JSON saved in studio_projects.timeline):
 *   { version, width, height, fps, background, themeId,
 *     tracks: [{ id, type: 'main'|'overlay'|'audio', name, muted, hidden, locked, items: [...] }] }
 * tracks[0] is drawn on top; the main track (the sequence) is the bottom layer.
 *
 * Item:
 *   { id, type: 'video'|'image'|'text'|'audio'|'sfx', mediaId?, sfx?,
 *     start (timeline s), in, out (source s; image/text: 0..length), speed,
 *     volume, muted, fadeIn, fadeOut,
 *     fit: 'cover'|'contain'|'blur', zoom, panX, panY, rot (degrees, turned about the frame's middle)  (main track)
 *     box: { x, y, w, rot } (centre and width as fractions of the frame) (overlays, texts)
 *     text.lineHeight (a multiple of the font size; unset = the style's own spacing)
 *     opacity, radius, filters: {brightness, contrast, saturate, grayscale, sepia, hue, blur}, look,
 *     enter: {type, dur}, exit: {type, dur}, sound (effect on enter),
 *     text: { variant, label, body, answer, revealAt, themeId, size, align, color } }
 *
 * The video editor (recordings/edit) adds:
 *   crop: { l, t, r, b } (fractions cut from each side), adj, key, lut (colour: studio-grade.js), mask, blend, box.h
 *   (a picture cut to fill a box of its own shape), keys: [{ t, ...pose }] (keyframes, R.keyed), text variant 'free'
 *   (font, weight, background, outline...), the item types 'shape' and 'blur' (studio-layers.js), and effect layers
 *   (type 'fx') made for one clip: on (that clip's root or id), drawn with the clip (studio-fx.js F.onClip).
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const R = Studio.R = {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    // ------------------------------------------------------------------
    // Easing and the enter / exit effects
    // ------------------------------------------------------------------

    R.ease = {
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
        elastic: (t) => (t === 0 || t === 1 ? t : Math.pow(2, -10 * t) * Math.sin((t * 10 - 0.75) * ((2 * Math.PI) / 3)) + 1),
        // fast start, long soft landing: CSS cubic-bezier(.22,1,.36,1)
        quint: (t) => 1 - Math.pow(1 - t, 5),
        inCubic: (t) => t * t * t,
        // CSS cubic-bezier(.16,1,.3,1), "ease-out-expo"
        expo: (t) => (t >= 1 ? 1 : 1 - Math.pow(2, -10 * t)),
    };

    R.ENTER = {
        none: 'None', rise: 'Rise (smooth, part by part)', fade: 'Fade in', pop: 'Pop', 'rise-up': 'Pop up', grow: 'Grow', zoom: 'Zoom in', punch: 'Punch in',
        'slide-up': 'Slide up', 'slide-down': 'Slide down', 'slide-left': 'Slide in from right', 'slide-right': 'Slide in from left',
        drop: 'Drop in', bounce: 'Drop & bounce', float: 'Float in', roll: 'Roll in', spin: 'Spin in', tumble: 'Tumble in', swing: 'Swing in',
        flip: 'Flip', 'flip-v': 'Flip up', stretch: 'Stretch', jelly: 'Jelly', elastic: 'Elastic',
        blur: 'Blur in', flash: 'Flash in', glitch: 'Glitch in', wipe: 'Wipe from left', 'wipe-r': 'Wipe from right', 'wipe-u': 'Wipe up', 'wipe-d': 'Wipe down',
        iris: 'Circle reveal', blinds: 'Blinds', typewriter: 'Typewriter (text)',
    };
    R.EXIT = {
        none: 'None', rise: 'Sink (smooth)', fade: 'Fade out', pop: 'Pop out', grow: 'Shrink away', zoom: 'Zoom out', punch: 'Punch out',
        'slide-up': 'Slide up', 'slide-down': 'Slide down', 'slide-left': 'Slide out left', 'slide-right': 'Slide out right',
        drop: 'Fall away', float: 'Float away', roll: 'Roll out', spin: 'Spin out', tumble: 'Tumble out', swing: 'Swing out',
        flip: 'Flip', 'flip-v': 'Flip down', stretch: 'Stretch', blur: 'Blur out', flash: 'Flash out', glitch: 'Glitch out',
        wipe: 'Wipe to left', 'wipe-r': 'Wipe to right', 'wipe-u': 'Wipe up', 'wipe-d': 'Wipe down', iris: 'Circle close', blinds: 'Blinds',
    };
    /** While on screen: a gentle motion that repeats (loop: { type, speed, amount }). */
    R.LOOPS = {
        none: 'None', pulse: 'Pulse', breathe: 'Breathe', heartbeat: 'Heartbeat', float: 'Float', bounce: 'Bounce', orbit: 'Circle around',
        wiggle: 'Wiggle', sway: 'Sway', spin: 'Spin', shake: 'Shake', jelly: 'Jelly', tada: 'Tada', shine: 'Shine', flicker: 'Flicker', blink: 'Blink',
    };
    /** Camera motion over a photo or clip's whole time (motion: { type, amount }). */
    R.MOTIONS = {
        none: 'None', 'zoom-in': 'Slow zoom in', 'zoom-out': 'Slow zoom out', 'pan-left': 'Pan left', 'pan-right': 'Pan right',
        'pan-up': 'Pan up', 'pan-down': 'Pan down', 'zoom-left': 'Zoom in, drift left', 'zoom-right': 'Zoom in, drift right',
    };

    /**
     * Text animations, letter by letter and word by word (tanim: { in, inDur,
     * loop, speed, amount, out, outDur }) on titles, captions, lower thirds,
     * bubbles and plain texts (a trivia card has its own, part by part).
     */
    R.TEXT_IN = {
        none: 'None', typewriter: 'Typewriter', 'letters-fade': 'Letters fade in', 'letters-rise': 'Letters rise', 'letters-drop': 'Letters drop & bounce',
        'letters-pop': 'Letters pop', 'letters-spin': 'Letters spin in', 'letters-zoom': 'Letters land', 'letters-slide': 'Letters slide in', 'letters-blur': 'Letters come into focus',
        'words-pop': 'Word by word: pop', 'words-rise': 'Word by word: rise', 'words-slide': 'Word by word: slide', 'words-fade': 'Word by word: fade',
        scramble: 'Scramble (decode)', karaoke: 'Karaoke (light up word by word)',
    };
    R.TEXT_LOOP = {
        none: 'None', wave: 'Wave', bounce: 'Bouncy letters', swing: 'Swinging letters', jitter: 'Jitter', pulse: 'Pulse word by word',
        rainbow: 'Rainbow', colors: 'Party colours', shimmer: 'Shimmer', neon: 'Neon glow',
    };
    R.TEXT_OUT = {
        none: 'None', 'letters-fade': 'Letters fade out', 'letters-fall': 'Letters fall', 'letters-rise': 'Letters float away', 'letters-pop': 'Letters pop out',
        'words-pop': 'Word by word: pop out', 'words-fade': 'Word by word: fade', scramble: 'Scramble away', typewriter: 'Backspace',
    };
    /** Does this text take letter and word animations? */
    R.textAnimates = (item) => !!item && item.type === 'text' && !!item.text && (item.text.variant || 'trivia') !== 'trivia';

    // tint: [[colour or @token, alpha, blend]], duo: [dark, light] or 'brand' (drawn by studio-fx.js)
    R.LOOKS = {
        none: { label: 'Original' },
        vivid: { label: 'Vivid', f: { saturate: 1.45, contrast: 1.12 } },
        warm: { label: 'Warm', f: { sepia: 0.25, saturate: 1.2, hue: -8 } },
        cool: { label: 'Cool', f: { saturate: 1.05, hue: 12, brightness: 1.03 } },
        bw: { label: 'Black & white', f: { grayscale: 1, contrast: 1.15 } },
        vintage: { label: 'Vintage', f: { sepia: 0.55, contrast: 0.92, brightness: 1.05, saturate: 0.85 } },
        drama: { label: 'Drama', f: { contrast: 1.35, saturate: 0.8, brightness: 0.95 } },
        fade: { label: 'Faded', f: { contrast: 0.82, brightness: 1.1, saturate: 0.8 } },
        golden: { label: 'Golden hour', f: { saturate: 1.2, contrast: 1.05, brightness: 1.04, sepia: 0.12 }, tint: [['#ffb347', 0.24, 'soft-light']] },
        cinematic: { label: 'Cinematic', f: { contrast: 1.16, saturate: 1.08 }, tint: [['#00858a', 0.24, 'soft-light'], ['#ff8c42', 0.1, 'overlay']] },
        sunset: { label: 'Sunset', f: { saturate: 1.25, contrast: 1.06 }, tint: [['#ff5e78', 0.18, 'soft-light'], ['#ffc75f', 0.14, 'overlay']] },
        fresh: { label: 'Fresh green', f: { saturate: 1.3, brightness: 1.05, hue: -6 }, tint: [['#6fdc8c', 0.14, 'soft-light']] },
        pop: { label: 'Pop', f: { saturate: 1.75, contrast: 1.18 } },
        highkey: { label: 'Bright & airy', f: { brightness: 1.18, contrast: 0.88, saturate: 0.95 } },
        pastel: { label: 'Pastel', f: { saturate: 0.72, brightness: 1.1, contrast: 0.9 }, tint: [['#ffc0d9', 0.2, 'soft-light']] },
        arctic: { label: 'Arctic', f: { saturate: 0.78, brightness: 1.08, contrast: 1.05, hue: 10 }, tint: [['#9ad1ff', 0.22, 'soft-light']] },
        moody: { label: 'Moody', f: { brightness: 0.88, contrast: 1.18, saturate: 0.72 }, tint: [['#2a4d69', 0.24, 'soft-light']] },
        lowkey: { label: 'Dark & deep', f: { brightness: 0.8, contrast: 1.3 } },
        matte: { label: 'Matte', f: { contrast: 0.86, saturate: 0.88, brightness: 1.03 }, tint: [['#3a3a3a', 0.3, 'lighten']] },
        retro: { label: 'Retro 70s', f: { sepia: 0.28, saturate: 1.3, hue: -12, contrast: 0.95 }, tint: [['#ff9f43', 0.15, 'soft-light'], ['#3a2a1a', 0.22, 'lighten']] },
        polaroid: { label: 'Polaroid', f: { contrast: 0.92, brightness: 1.08, saturate: 0.9 }, tint: [['#ffe0b2', 0.22, 'soft-light'], ['#2b2b2b', 0.22, 'lighten']] },
        cyber: { label: 'Cyberpunk', f: { contrast: 1.2, saturate: 1.4 }, tint: [['#ff2fd6', 0.2, 'soft-light'], ['#00e5ff', 0.14, 'overlay']] },
        sepia: { label: 'Sepia', f: { sepia: 1, contrast: 1.05 } },
        noir: { label: 'Noir', f: { grayscale: 1, contrast: 1.5, brightness: 0.92 } },
        brand: { label: 'Brand colour', f: { contrast: 1.05 }, tint: [['@primary', 0.38, 'color']] },
        duo_brand: { label: 'Brand duotone', f: { grayscale: 1, contrast: 1.15 }, duo: 'brand' },
        duo_purple: { label: 'Duotone purple', f: { grayscale: 1, contrast: 1.1 }, duo: ['#2b0f54', '#ff6ec7'] },
        duo_blue: { label: 'Duotone blue', f: { grayscale: 1, contrast: 1.1 }, duo: ['#0b1d51', '#4cc9f0'] },
    };
    // a look's numbers at no strength
    const NEUTRAL = { brightness: 1, contrast: 1, saturate: 1, grayscale: 0, sepia: 0, hue: 0, blur: 0 };

    R.VARIANTS = {
        trivia: 'Trivia card', title: 'Big title', lower: 'Lower third', bubble: 'Speech bubble', caption: 'Caption', plain: 'Plain text',
        free: 'Your own style',
    };

    R.len = (item) => Math.max(0.05, ((Number(item.out) || 0) - (Number(item.in) || 0)) / (Number(item.speed) || 1));
    R.end = (item) => (Number(item.start) || 0) + R.len(item);
    R.isActive = (item, t) => t >= item.start - 1e-6 && t < R.end(item) - 1e-6;
    R.isTrivia = (item) => item.type === 'text' && !!item.text && (item.text.variant || 'trivia') === 'trivia';
    R.isVisual = (item) => item.type === 'video' || item.type === 'image' || item.type === 'text' || item.type === 'sticker';
    /** When an item's sound plays again as it goes (soundOut): as its exit effect starts, or at its end. */
    R.soundOutAt = function (item) {
        const exit = item.exit || {};
        const dur = exit.type && exit.type !== 'none' && exit.dur > 0 ? Math.min(Number(exit.dur), R.len(item)) : 0;
        return R.end(item) - dur;
    };

    R.duration = function (project) {
        let d = 0;
        for (const track of project.tracks) {
            for (const item of track.items) d = Math.max(d, R.end(item));
        }
        return d;
    };

    /** What a keyframe holds: of a clip that fills the frame, and of a layer (its box). */
    R.POSE_MAIN = { zoom: 1, panX: 0.5, panY: 0.5, rot: 0, opacity: 1 };
    R.POSE_BOX = { x: 0.5, y: 0.5, w: 0.5, h: null, rot: 0 };

    /**
     * The item as its keyframes have it at time t (item.keys: [{ t (seconds
     * from its start), ...pose }], in order): the pose glides from one to the
     * next, and stays put before the first and after the last. The item itself
     * when it has none.
     */
    R.keyed = function (item, t) {
        const keys = item.keys;
        if (!keys || !keys.length) return item;
        const local = t - item.start;
        let a = keys[0], b = keys[0];
        for (const k of keys) {
            if (k.t <= local + 1e-6) a = b = k;
            else {
                b = k;
                break;
            }
        }
        if (keys[0].t > local) a = b = keys[0];
        const p = a === b ? 0 : clamp((local - a.t) / Math.max(0.0001, b.t - a.t), 0, 1);
        const e = p <= 0 ? 0 : p >= 1 ? 1 : p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2;
        const at = (k, def) => {
            const x = a[k] === undefined || a[k] === null ? def : Number(a[k]);
            const y = b[k] === undefined || b[k] === null ? def : Number(b[k]);
            return x === null || y === null ? null : x + (y - x) * e;
        };
        const out = Object.assign({}, item);
        if (item.box) {
            out.box = Object.assign({}, item.box);
            for (const k in R.POSE_BOX) {
                const v = at(k, item.box[k] === undefined ? R.POSE_BOX[k] : item.box[k]);
                if (v !== null) out.box[k] = v;
            }
            out.opacity = at('opacity', item.opacity === undefined ? 1 : Number(item.opacity));
        } else {
            for (const k in R.POSE_MAIN) out[k] = at(k, item[k] === undefined ? R.POSE_MAIN[k] : item[k]);
        }
        return out;
    };

    /**
     * How an item looks at time t because of its enter/exit effects and its
     * loop. sx/sy stretch, bright adds light, wipe/wipeDir, iris and blinds
     * reveal it (revealClip), glitch shakes a clip's colours (studio-fx.js).
     */
    R.anim = function (item, t, W, H) {
        const a = { alpha: 1, scale: 1, sx: 1, sy: 1, dx: 0, dy: 0, rot: 0, blur: 0, bright: 0, reveal: 1, wipe: 1, wipeDir: 'l', iris: 1, blinds: 1, glitch: 0 };
        const local = t - item.start;
        const len = R.len(item);
        const enter = item.enter || {};
        const exit = item.exit || {};
        if (enter.type && enter.type !== 'none' && enter.dur > 0) {
            const p = clamp(local / enter.dur, 0, 1);
            if (p < 1) R.applyEffect(a, enter.type, p, W, H, true);
        }
        if (exit.type && exit.type !== 'none' && exit.dur > 0) {
            let p = clamp((len - local) / exit.dur, 0, 1);
            // a trivia card's parts leave first (leaving()); the card goes in the last part
            if (exit.type === 'rise' && R.isTrivia(item)) p = clamp(p / 0.62, 0, 1);
            if (p < 1) R.applyEffect(a, exit.type, p, W, H, false);
        }
        if (item.loop && item.loop.type && item.loop.type !== 'none') R.applyLoop(a, item.loop, local, W, H);
        return a;
    };

    /** A repeatable random number in 0..1 for n (the same in the preview and the export). */
    const rnd = R.rnd = (n) => {
        const s = Math.sin(n * 12.9898 + 78.233) * 43758.5453;
        return s - Math.floor(s);
    };

    /** The "while on screen" motion at the item's own time. */
    R.applyLoop = function (a, loop, local, W, H) {
        const k = clamp(Number(loop.amount === undefined ? 1 : loop.amount), 0, 3);
        const tau = Math.max(0, local) * clamp(Number(loop.speed) || 1, 0.1, 5);
        const u = Math.min(W, H) / 1080;
        const TAU = Math.PI * 2;
        const bump = (x, c, w) => Math.max(0, 1 - Math.abs(x - c) / w);
        switch (loop.type) {
            case 'pulse': a.scale *= 1 + 0.06 * k * Math.sin(TAU * tau); break;
            case 'breathe': a.scale *= 1 + 0.035 * k * Math.sin(TAU * tau * 0.4); break;
            case 'heartbeat': {
                const x = tau % 1.1;
                a.scale *= 1 + 0.09 * k * (bump(x, 0.08, 0.09) + 0.7 * bump(x, 0.34, 0.09));
                break;
            }
            case 'float': a.dy += Math.sin(TAU * tau * 0.5) * 14 * u * k; break;
            case 'bounce': {
                const hop = Math.abs(Math.sin(Math.PI * tau * 1.4));
                a.dy -= hop * 26 * u * k;
                a.sy *= 1 - (1 - hop) * (1 - hop) * 0.05 * k;
                a.sx *= 1 + (1 - hop) * (1 - hop) * 0.05 * k;
                break;
            }
            case 'orbit': a.dx += Math.cos(TAU * tau * 0.4) * 12 * u * k; a.dy += Math.sin(TAU * tau * 0.4) * 12 * u * k; break;
            case 'wiggle': a.rot += Math.sin(TAU * tau * 2.2) * 4 * k; break;
            case 'sway': a.rot += Math.sin(TAU * tau * 0.5) * 8 * k; break;
            case 'spin': a.rot += tau * 90 * k; break;
            case 'shake':
                a.dx += (Math.sin(tau * 37) + Math.sin(tau * 23.3)) * 5 * u * k;
                a.dy += (Math.sin(tau * 29.1) + Math.sin(tau * 17.7)) * 4 * u * k;
                break;
            case 'jelly': {
                const s = Math.sin(TAU * tau * 1.3) * 0.06 * k;
                a.sx *= 1 + s;
                a.sy *= 1 - s;
                break;
            }
            case 'tada': {
                const x = tau % 2;
                if (x < 0.8) {
                    const env = Math.sin(Math.PI * x / 0.8);
                    a.scale *= 1 + 0.1 * k * env;
                    a.rot += Math.sin(x * 40) * 3 * k * env;
                }
                break;
            }
            case 'shine': a.bright += 0.35 * k * (0.5 + 0.5 * Math.sin(TAU * tau * 0.8)); break;
            case 'flicker': if (rnd(Math.floor(tau * 14)) > 0.75) a.alpha *= clamp(1 - 0.5 * k, 0, 1); break;
            case 'blink': if (tau % 1.2 < 0.15) a.alpha *= clamp(1 - 0.9 * k, 0, 1); break;
        }
    };

    /**
     * Camera motion over a picture's whole time: { z (zoom factor), px, py (pan
     * 0..1, only when the motion pans) } or null.
     */
    R.motionAt = function (item, t) {
        const mo = item.motion;
        if (!mo || !mo.type || mo.type === 'none') return null;
        const q = R.ease.inOut(clamp((t - item.start) / R.len(item), 0, 1));
        const A = 0.08 + 0.32 * clamp(Number(mo.amount === undefined ? 0.5 : mo.amount), 0, 1);
        const side = (from, to) => from + (to - from) * q;
        switch (mo.type) {
            case 'zoom-in': return { z: 1 + A * q };
            case 'zoom-out': return { z: 1 + A * (1 - q) };
            case 'pan-left': return { z: 1 + A, px: side(0.85, 0.15) };
            case 'pan-right': return { z: 1 + A, px: side(0.15, 0.85) };
            case 'pan-up': return { z: 1 + A, py: side(0.85, 0.15) };
            case 'pan-down': return { z: 1 + A, py: side(0.15, 0.85) };
            case 'zoom-left': return { z: 1 + A * q, px: side(0.62, 0.38) };
            case 'zoom-right': return { z: 1 + A * q, px: side(0.38, 0.62) };
        }
        return null;
    };

    /** How long a main-track clip shows on after its end, under the next clip's transition. */
    R.tailOf = function (project, item) {
        const main = (project.tracks || []).find((tr) => tr.type === 'main');
        if (!main) return 0;
        const i = main.items.indexOf(item);
        const next = i >= 0 ? main.items[i + 1] : null;
        const tr = next && next.trans;
        if (!tr || !tr.type || tr.type === 'none' || !(tr.dur > 0)) return 0;
        return Math.min(Number(tr.dur), R.len(next) * 0.9);
    };

    /** p: 0 (hidden) .. 1 (in place). */
    R.applyEffect = function (a, type, p, W, H, entering) {
        const e = R.ease.out(p);
        const u = Math.min(W, H) / 1080;
        switch (type) {
            case 'fade': a.alpha *= p; break;
            case 'pop': a.scale *= entering ? Math.max(0, R.ease.back(p)) : e; a.alpha *= Math.min(1, p * 2.5); break;
            case 'zoom': a.scale *= entering ? 0.55 + 0.45 * e : 1 + 0.4 * (1 - e); a.alpha *= p; break;
            case 'elastic': a.scale *= Math.max(0, R.ease.elastic(p)); a.alpha *= Math.min(1, p * 3); break;
            case 'slide-up': a.dy += (entering ? 1 : -1) * (1 - e) * H * 0.22; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-down': a.dy += (entering ? -1 : 1) * (1 - e) * H * 0.22; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-left': a.dx += (entering ? 1 : -1) * (1 - e) * W * 0.6; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-right': a.dx += (entering ? -1 : 1) * (1 - e) * W * 0.6; a.alpha *= Math.min(1, p * 1.6); break;
            case 'bounce': a.dy -= (1 - R.ease.bounce(p)) * H * 0.35; a.alpha *= Math.min(1, p * 4); break;
            case 'spin': a.rot += (1 - e) * (entering ? -200 : 200); a.scale *= e; a.alpha *= p; break;
            case 'blur': a.blur += (1 - p) * 24; a.alpha *= p; break;
            case 'wipe': a.wipe *= e; break;
            case 'typewriter': a.reveal *= p; break;
            case 'rise': {
                // A short lift with a slight grow, eased to a soft stop. On a
                // trivia card its parts then follow one by one (see stagger()).
                const q = entering ? R.ease.quint(p) : R.ease.out(p);
                a.alpha *= q;
                a.dy += (1 - q) * (entering ? 44 : 40) * u;
                a.scale *= entering ? 0.965 + 0.035 * q : 0.94 + 0.06 * q;
                break;
            }
            case 'rise-up': a.dy += (1 - R.ease.back(p)) * H * 0.08; a.alpha *= Math.min(1, p * 2.5); break;
            case 'grow': a.scale *= e; a.alpha *= Math.min(1, p * 2); break;
            case 'punch': a.scale *= 1 + (1 - e) * 0.65; a.alpha *= p; break;
            case 'drop': {
                const q = entering ? R.ease.back(p) : e;
                a.dy += (entering ? -1 : 1) * (1 - q) * H * 0.3;
                a.alpha *= Math.min(1, p * 2.5);
                break;
            }
            case 'float': a.dy += (entering ? 1 : -1) * (1 - e) * 60 * u; a.blur += (1 - p) * 8; a.alpha *= p; break;
            case 'roll': a.dx += (entering ? -1 : 1) * (1 - e) * W * 0.45; a.rot += (entering ? -1 : 1) * (1 - e) * 220; a.alpha *= Math.min(1, p * 2); break;
            case 'tumble': a.dy += (entering ? -1 : 1) * (1 - e) * H * 0.18; a.rot += (1 - e) * (entering ? 120 : -120); a.scale *= 0.5 + 0.5 * e; a.alpha *= p; break;
            case 'swing': a.rot += (entering ? -1 : 1) * (1 - Math.max(0, R.ease.elastic(p))) * 28; a.alpha *= Math.min(1, p * 3); break;
            case 'flip': a.sx *= Math.max(0.001, entering ? Math.max(0, R.ease.back(p)) : e); a.alpha *= Math.min(1, p * 3); break;
            case 'flip-v': a.sy *= Math.max(0.001, entering ? Math.max(0, R.ease.back(p)) : e); a.alpha *= Math.min(1, p * 3); break;
            case 'stretch': a.sx *= 1 + (1 - e) * 0.8; a.sy *= Math.max(0.05, 1 - (1 - e) * 0.6); a.alpha *= p; break;
            case 'jelly': {
                const s = Math.sin(p * Math.PI * 3) * (1 - p) * 0.3;
                a.sx *= 1 + s;
                a.sy *= 1 - s;
                a.scale *= 0.6 + 0.4 * e;
                a.alpha *= Math.min(1, p * 3);
                break;
            }
            case 'flash': a.bright += (1 - p) * 2.5; a.alpha *= Math.min(1, p * 3); break;
            case 'glitch': {
                const k = 1 - p;
                const step = Math.floor(p * 18);
                a.dx += (rnd(step * 3.1) - 0.5) * 60 * u * k;
                a.glitch = Math.max(a.glitch, k);
                if (rnd(step * 7.7) < 0.3 * k) a.alpha *= 0.25;
                a.alpha *= Math.min(1, p * 4);
                break;
            }
            case 'wipe-r': a.wipe *= e; a.wipeDir = 'r'; break;
            case 'wipe-u': a.wipe *= e; a.wipeDir = 'u'; break;
            case 'wipe-d': a.wipe *= e; a.wipeDir = 'd'; break;
            case 'iris': a.iris *= e; break;
            case 'blinds': a.blinds *= e; break;
        }
    };

    /** Clips to what the reveal shows of a box at (x, y, w, h): a wipe from a side, a growing circle or blinds. */
    function revealClip(ctx, a, x, y, w, h) {
        if (a.wipe >= 1 && a.iris >= 1 && a.blinds >= 1) return;
        ctx.beginPath();
        if (a.iris < 1) {
            ctx.arc(x + w / 2, y + h / 2, Math.max(0.01, a.iris * Math.hypot(w, h) / 2), 0, Math.PI * 2);
        } else if (a.blinds < 1) {
            const n = 8, bh = h / n;
            for (let i = 0; i < n; i++) ctx.rect(x, y + i * bh, w, Math.max(0.01, bh * a.blinds));
        } else {
            const k = Math.max(0.0001, a.wipe);
            if (a.wipeDir === 'r') ctx.rect(x + w * (1 - k), y, w * k, h);
            else if (a.wipeDir === 'u') ctx.rect(x, y + h * (1 - k), w, h * k);
            else if (a.wipeDir === 'd') ctx.rect(x, y, w, h * k);
            else ctx.rect(x, y, w * k, h);
        }
        ctx.clip();
    }
    R.revealClip = revealClip;

    /**
     * The look (scaled by lookAmount) and the hand adjustments together:
     * brightness, contrast and colour multiply, the rest add.
     */
    R.filterString = function (item, extraBlur, extraBright) {
        const look = (R.LOOKS[item.look] && R.LOOKS[item.look].f) || {};
        const amount = clamp(item.lookAmount === undefined || item.lookAmount === null ? 1 : Number(item.lookAmount), 0, 1);
        const adj = item.filters || {};
        const val = (k) => {
            const n = NEUTRAL[k];
            const l = look[k] === undefined ? n : n + (Number(look[k]) - n) * amount;
            const h = adj[k] === undefined || adj[k] === null || adj[k] === '' ? n : Number(adj[k]);
            return n === 1 ? l * h : l + h;
        };
        const parts = [];
        const bright = val('brightness') * (1 + (extraBright || 0));
        if (Math.abs(bright - 1) > 0.001) parts.push('brightness(' + bright.toFixed(3) + ')');
        if (Math.abs(val('contrast') - 1) > 0.001) parts.push('contrast(' + val('contrast').toFixed(3) + ')');
        if (Math.abs(val('saturate') - 1) > 0.001) parts.push('saturate(' + val('saturate').toFixed(3) + ')');
        if (val('grayscale') > 0.001) parts.push('grayscale(' + Math.min(1, val('grayscale')).toFixed(3) + ')');
        if (val('sepia') > 0.001) parts.push('sepia(' + Math.min(1, val('sepia')).toFixed(3) + ')');
        if (Math.abs(val('hue')) > 0.1) parts.push('hue-rotate(' + val('hue').toFixed(1) + 'deg)');
        const blur = val('blur') + (extraBlur || 0);
        if (blur > 0.1) parts.push('blur(' + blur.toFixed(1) + 'px)');
        return parts.length ? parts.join(' ') : 'none';
    };

    // ------------------------------------------------------------------
    // The frame
    // ------------------------------------------------------------------

    /** Visual tracks bottom-first: the main sequence, then overlays from the bottom of the list up. */
    R.drawOrder = function (project) {
        const visual = project.tracks.filter((t) => t.type !== 'audio');
        const main = visual.filter((t) => t.type === 'main');
        const others = visual.filter((t) => t.type !== 'main').reverse();
        return main.concat(others);
    };

    /**
     * env: { getSource(item) -> {el, w, h} | null, theme(id) -> theme, logo(theme) -> img|null,
     *        bounds: Map (filled with each drawn item's box, for picking) }
     */
    R.renderFrame = function (ctx, project, t, env) {
        const W = project.width, H = project.height;
        // the project being drawn, for the effects' brand colours (studio-fx.js)
        R.current = project;
        R.currentEnv = env;
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.globalAlpha = 1;
        ctx.filter = 'none';
        ctx.fillStyle = project.background || '#000000';
        ctx.fillRect(0, 0, W, H);
        if (env.bounds) env.bounds.clear();
        // the effect layers made for one clip, put on that clip as it is drawn (studio-fx.js)
        R.clipFx = R.fx && R.fx.clipLayers ? R.fx.clipLayers(project, t) : null;

        for (const track of R.drawOrder(project)) {
            if (track.hidden) continue;
            // a transition: the clip before shows on under the one coming in
            if (track.type === 'main' && R.fx) {
                const tr = R.fx.transitionAt(project, track, t);
                if (tr) {
                    try {
                        R.fx.drawTransition(ctx, tr, t, W, H, env);
                    } catch (e) {
                        if (window.console) console.warn('Studio: could not draw the transition', e);
                    }
                    continue;
                }
            }
            for (const raw of track.items) {
                if (!R.isActive(raw, t)) continue;
                const item = R.keyed(raw, t);
                try {
                    if (item.type === 'blur') {
                        // a blurred, pixelated, covered or lit area of what is under it (studio-layers.js)
                        if (R.layers) R.layers.drawBlur(ctx, item, t, W, H, env);
                    } else if (item.type === 'shape') {
                        if (R.layers) R.layers.drawShape(ctx, item, t, W, H, env);
                    } else if (item.type === 'deck') {
                        // a deck made in Meetly, slide after slide (studio-decks.js)
                        if (R.decks) R.decks.draw(ctx, item, t, W, H, env);
                    } else if (item.type === 'fx') {
                        // an effect layer: changes everything drawn under it (one made for a clip: that clip, as it is drawn)
                        if (R.fx && !item.on) R.fx.drawLayer(ctx, item, t, W, H, env);
                    } else if (item.type === 'text') {
                        R.drawText(ctx, item, t, project, env);
                    } else if (item.type === 'sticker') {
                        if (R.deco) R.deco.drawSticker(ctx, item, t, W, H, env);
                    } else if (item.type === 'callout') {
                        // a promo card: Sponsored by, Subscribe, a comment, moving words… (studio-callouts.js)
                        if (R.callouts) R.callouts.draw(ctx, item, t, W, H, env);
                    } else if (item.type === 'frame') {
                        // an animated frame over everything under its track (studio-decor.js)
                        if (R.deco) R.deco.drawFrame(ctx, item, t, W, H);
                    } else if (item.type === 'video' || item.type === 'image') {
                        const src = env.getSource(item);
                        if (!src || !src.w || !src.h) continue;
                        if (track.type === 'main') R.drawMain(ctx, item, src, t, W, H, env);
                        else R.drawOverlay(ctx, item, src, t, W, H, env);
                    }
                } catch (e) {
                    // One broken item never blanks the whole frame.
                    if (window.console) console.warn('Studio: could not draw', item.id, e);
                }
            }
        }
        R.clipFx = null;
        ctx.restore();
    };

    function withAnim(ctx, a, cx, cy) {
        ctx.translate(cx + a.dx, cy + a.dy);
        if (a.rot) ctx.rotate(a.rot * Math.PI / 180);
        const sx = a.scale * (a.sx === undefined ? 1 : a.sx), sy = a.scale * (a.sy === undefined ? 1 : a.sy);
        if (sx !== 1 || sy !== 1) ctx.scale(Math.max(0.0001, sx), Math.max(0.0001, sy));
    }

    /** Mirrors what is drawn next (flipX / flipY) about the current origin. */
    function flip(ctx, item) {
        if (item.flipX || item.flipY) ctx.scale(item.flipX ? -1 : 1, item.flipY ? -1 : 1);
    }
    R.withAnim = withAnim;
    R.flip = flip;

    /**
     * A clip of the main sequence: fills the frame (cover / contain / blurred
     * backdrop), reframed by zoom and pan and its camera motion. mod: how a
     * transition moves it ({ alpha, dx, dy, scale, rot, blur, clip(ctx) }).
     */
    R.drawMain = function (ctx, item, src, t, W, H, env, mod) {
        if (R.clipFx) item = R.fx.onClip(item);
        const a = R.anim(item, t, W, H);
        if (mod) {
            a.alpha *= mod.alpha === undefined ? 1 : mod.alpha;
            a.dx += mod.dx || 0;
            a.dy += mod.dy || 0;
            a.scale *= mod.scale === undefined ? 1 : mod.scale;
            a.rot += mod.rot || 0;
            a.blur += mod.blur || 0;
        }
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        // Auto reframe: everyone in view, their boxes arranged to fill the frame (studio-reframe.js);
        // its own crop, zoom and pan are left out, its colours stay
        const rf = item.reframe;
        if (rf && rf.plan && Studio.Reframe) {
            const at = (Number(item.in) || 0) + (t - item.start) * (Number(item.speed) || 1);
            if (R.prep) src = R.prep(Object.assign({}, item, { crop: null }), src);
            ctx.save();
            if (mod && mod.clip) {
                ctx.beginPath();
                mod.clip(ctx);
                ctx.clip();
            }
            ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
            withAnim(ctx, a, W / 2, H / 2);
            revealClip(ctx, a, -W / 2, -H / 2, W, H);
            ctx.translate(-W / 2, -H / 2);
            ctx.filter = R.filterString(item, a.blur, a.bright);
            // in the editor only (env.bounds), a box being cropped shows all of its picture dimmed behind it
            const part = Studio.Reframe.partAt(rf.plan, at), ghost = env.bounds && Studio.AutoFrame && Studio.AutoFrame.ghost ? Studio.AutoFrame.ghost(item, part) : null;
            Studio.Reframe.draw(ctx, src.el, src.w, src.h, part, W, H, rf.look, ghost);
            ctx.restore();
            if (env.bounds) env.bounds.set(item.id, { cx: W / 2, cy: H / 2, w: W, h: H, rot: 0, main: true });
            return;
        }
        if (R.prep) src = R.prep(item, src); // cropped and coloured (studio-grade.js)
        const fit = item.fit || 'cover';
        let zoom = Number(item.zoom) || 1;
        let panX = item.panX === undefined ? 0.5 : Number(item.panX);
        let panY = item.panY === undefined ? 0.5 : Number(item.panY);
        const mo = R.motionAt(item, t);
        if (mo) {
            zoom *= mo.z;
            if (mo.px !== undefined) panX = mo.px;
            if (mo.py !== undefined) panY = mo.py;
        }
        ctx.save();
        if (mod && mod.clip) {
            ctx.beginPath();
            mod.clip(ctx);
            ctx.clip();
        }
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        withAnim(ctx, a, W / 2, H / 2);
        revealClip(ctx, a, -W / 2, -H / 2, W, H);
        // Turned (item.rot, degrees): the picture turns about the middle of the
        // frame. "Fill" then covers the turned frame (FW x FH: the smallest box,
        // turned with the picture, that holds the whole frame) and "Whole"
        // keeps all of the turned picture inside the frame. Unturned: as before.
        const rot = Number(item.rot) || 0;
        let FW = W, FH = H, fitS = null;
        if (rot) {
            const r = rot * Math.PI / 180, kc = Math.abs(Math.cos(r)), ks = Math.abs(Math.sin(r));
            ctx.rotate(r);
            FW = W * kc + H * ks;
            FH = W * ks + H * kc;
            if (fit !== 'cover') fitS = Math.min(W / (src.w * kc + src.h * ks), H / (src.w * ks + src.h * kc));
        }
        flip(ctx, item);
        if (fit === 'blur') {
            const s = Math.max(FW / src.w, FH / src.h) * 1.08;
            ctx.filter = 'blur(' + Math.round(W / 22) + 'px) brightness(0.62)';
            ctx.drawImage(src.el, -src.w * s / 2, -src.h * s / 2, src.w * s, src.h * s);
        }
        const s = (fit === 'cover' ? Math.max(FW / src.w, FH / src.h) : (fitS !== null ? fitS : Math.min(W / src.w, H / src.h))) * zoom;
        const dw = src.w * s, dh = src.h * s;
        const x = -FW / 2 + (FW - dw) * panX;
        const y = -FH / 2 + (FH - dh) * panY;
        const filter = R.filterString(item, a.blur, a.bright);
        if (R.fx && R.fx.wants(item, a)) {
            R.fx.drawSource(ctx, item, src, x, y, dw, dh, filter, { x: -FW / 2, y: -FH / 2, w: FW, h: FH }, t, a);
        } else {
            ctx.filter = filter;
            ctx.drawImage(src.el, x, y, dw, dh);
        }
        ctx.restore();
        if (env.bounds) env.bounds.set(item.id, { cx: W / 2, cy: H / 2, w: W, h: H, rot: 0, main: true });
    };

    /** A picture or video on top: placed by its box, keeps its own shape. */
    R.drawOverlay = function (ctx, item, src, t, W, H, env) {
        if (R.clipFx) item = R.fx.onClip(item);
        const box = item.box || { x: 0.5, y: 0.5, w: 0.5, rot: 0 };
        const w = box.w * W;
        // its own shape, or cut to fill a box of another one (box.h, a fraction of the frame's height)
        const size = R.cropped ? R.cropped(item, src) : src;
        const h = box.h > 0 ? box.h * H : w * (size.h / size.w);
        const cx = box.x * W, cy = box.y * H;
        if (env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        if (R.prep) src = R.prep(item, src); // cropped and coloured (studio-grade.js)
        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        if (item.blend && item.blend !== 'normal') ctx.globalCompositeOperation = item.blend;
        withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        const radius = Math.min(w, h) / 2 * clamp(Number(item.radius) || 0, 0, 1);
        const mask = item.mask && R.MASKS && R.MASKS[item.mask] ? R.MASKS[item.mask] : null;
        const outline = () => {
            if (mask) {
                ctx.beginPath();
                mask.path(ctx, -w / 2, -h / 2, w, h);
            } else {
                roundRect(ctx, -w / 2, -h / 2, w, h, radius);
            }
        };
        // a see-through picture (a logo, a green screen taken out) casts its own shadow, not its box's
        const cutout = !!(item.cutout || (item.key && item.key.on));
        if (item.shadow && !cutout) {
            ctx.save();
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = W * 0.03;
            ctx.shadowOffsetY = W * 0.01;
            ctx.fillStyle = '#000';
            outline();
            ctx.fill();
            ctx.restore();
        }
        revealClip(ctx, a, -w / 2, -h / 2, w, h);
        if (!cutout || mask || radius > 0) {
            outline();
            ctx.clip();
        } else if (item.shadow) {
            ctx.shadowColor = 'rgba(0,0,0,.5)';
            ctx.shadowBlur = W * 0.02;
            ctx.shadowOffsetY = W * 0.008;
        }
        ctx.save();
        flip(ctx, item);
        // camera motion inside the frame of the picture
        const mo = R.motionAt(item, t);
        const fill = Math.max(w / src.w, h / src.h);
        const dw = src.w * fill * (mo ? mo.z : 1), dh = src.h * fill * (mo ? mo.z : 1);
        const x = -w / 2 + (w - dw) * (mo && mo.px !== undefined ? mo.px : 0.5);
        const y = -h / 2 + (h - dh) * (mo && mo.py !== undefined ? mo.py : 0.5);
        const filter = R.filterString(item, a.blur, a.bright);
        if (R.fx && R.fx.wants(item, a)) {
            R.fx.drawSource(ctx, item, src, x, y, dw, dh, filter, { x: -w / 2, y: -h / 2, w, h, mask: true }, t, a);
        } else {
            ctx.filter = filter;
            ctx.drawImage(src.el, x, y, dw, dh);
        }
        ctx.restore();
        ctx.filter = 'none';
        ctx.shadowColor = 'transparent';
        if (item.border && item.border.w > 0) {
            ctx.lineWidth = item.border.w * (Math.min(W, H) / 1080);
            ctx.strokeStyle = item.border.color || '#ffffff';
            outline();
            ctx.stroke();
        }
        ctx.restore();
    };

    function roundRect(ctx, x, y, w, h, r) {
        r = Math.max(0, Math.min(r || 0, Math.abs(w) / 2, Math.abs(h) / 2));
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }
    R.roundRect = roundRect;

    // ------------------------------------------------------------------
    // Text (trivia cards, titles, lower thirds...)
    // ------------------------------------------------------------------

    /**
     * "Rice is *grass*, really" -> words with highlight flags (*...* is drawn
     * in the accent colour). A piece written right against the one before it
     * ("grass" then ",") is marked glue: no space between, never split apart.
     */
    R.words = function (text) {
        const out = [];
        let hl = false;
        let touching = false; // the next piece follows the last one with no space
        String(text || '').split(/(\*)/).forEach((part) => {
            if (part === '*') {
                hl = !hl;
                return;
            }
            part.split(/(\n)/).forEach((seg) => {
                if (seg === '\n') {
                    out.push({ br: true });
                    touching = false;
                    return;
                }
                seg.split(/ +/).forEach((w, i) => {
                    if (i > 0) touching = false;
                    if (w === '') return;
                    const prev = out[out.length - 1];
                    out.push(touching && prev && !prev.br ? { w, hl, glue: true } : { w, hl });
                    touching = true;
                });
            });
        });
        return out;
    };

    /** Greedy wrap into lines no wider than maxW (ctx.font already set). */
    R.wrap = function (ctx, text, maxW) {
        const lines = [];
        let line = [], lineW = 0;
        const space = ctx.measureText(' ').width;
        const words = R.words(text);
        for (let i = 0; i < words.length; i++) {
            const word = words[i];
            if (word.br) {
                lines.push({ words: line, width: lineW });
                line = [];
                lineW = 0;
                continue;
            }
            // a word and the pieces glued to it move to the next line together
            const chunk = [word];
            while (words[i + 1] && words[i + 1].glue) chunk.push(words[++i]);
            const widths = chunk.map((p) => ctx.measureText(p.w).width);
            const cw = widths.reduce((s, x) => s + x, 0);
            if (line.length && lineW + space + cw > maxW) {
                lines.push({ words: line, width: lineW });
                line = [];
                lineW = 0;
            }
            lineW += (line.length ? space : 0) + cw;
            chunk.forEach((p, j) => line.push(Object.assign({}, p, { width: widths[j], glue: j > 0 })));
        }
        if (line.length || !lines.length) lines.push({ words: line, width: lineW });
        return lines;
    };

    // ------------------------------------------------------------------
    // Text animations, letter by letter and word by word (R.TEXT_IN...)
    // ------------------------------------------------------------------

    // the text animation of the text being drawn: drawText sets it, drawLines draws with it
    let TA = null;
    const WORD_MODES = { 'words-pop': 1, 'words-rise': 1, 'words-slide': 1, 'words-fade': 1, karaoke: 1 };
    const WORD_LOOPS = { pulse: 1, neon: 1 };
    const SCRAMBLE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789#%&@$?';

    /** What a text's letter and word animations are doing at its local time, or null. */
    function textAnimAt(item, local, len, chars, u, c) {
        const ta = item.tanim;
        if (!ta || !R.textAnimates(item)) return null;
        const pick = (k, list) => (k && k !== 'none' && list[k] ? k : null);
        const tin = pick(ta.in, R.TEXT_IN), tout = pick(ta.out, R.TEXT_OUT), loop = pick(ta.loop, R.TEXT_LOOP);
        if (!tin && !tout && !loop) return null;
        const inDur = Math.max(0.1, Number(ta.inDur) || 1);
        const outDur = Math.max(0.1, Number(ta.outDur) || 0.6);
        const N = Math.max(1, chars);
        return {
            tin, tout, loop, N, u, c, inDur, local,
            pIn: tin ? clamp(local / inDur, 0, 1) : 1,
            // how far it has gone: 0 in place .. 1 gone
            pOut: tout ? clamp(1 - (len - local) / outDur, 0, 1) : 0,
            time: Math.max(0, local) * clamp(Number(ta.speed) || 1, 0.1, 5),
            k: clamp(Number(ta.amount === undefined ? 1 : ta.amount), 0, 3),
            // letters move one by one (else whole words are drawn as they are)
            letters: !!((tin && !WORD_MODES[tin]) || (tout && !WORD_MODES[tout]) || (loop && !WORD_LOOPS[loop])),
            // each letter's own share of the animation (a word's is longer)
            wl: clamp(5 / N, 0.12, 0.5), ww: clamp(30 / N, 0.22, 0.6),
            cursor: null, cursorDrawn: false, lastEnd: null,
        };
    }

    /** How far glyph idx is into an animation running p (0..1) over the whole text, one after another. */
    function glyphQ(T, p, idx, word) {
        const w = word ? T.ww : T.wl;
        const start = (idx / T.N) * (1 - w);
        return clamp((p - start) / w, 0, 1);
    }

    /** The coming-in, going-out and looping of one glyph (a whole word when word is true). idx: its first letter. */
    function glyphFx(T, idx, word, lineH, base) {
        const f = { a: 1, dx: 0, dy: 0, s: 1, rot: 0, blur: 0, col: null, ch: null, glow: 0 };
        const u = T.u;
        if (T.tin && !!WORD_MODES[T.tin] === word && (T.pIn < 1 || T.tin === 'karaoke')) {
            const q = glyphQ(T, T.pIn, idx, word);
            const e = R.ease.out(q);
            switch (T.tin) {
                case 'letters-fade': case 'words-fade': f.a *= q; break;
                case 'letters-rise': case 'words-rise': f.dy += (1 - e) * 0.55 * lineH; f.a *= Math.min(1, q * 1.8); break;
                case 'letters-drop': f.dy -= (1 - R.ease.bounce(q)) * 1.1 * lineH; f.a *= Math.min(1, q * 5); break;
                case 'letters-pop': case 'words-pop': f.s *= Math.max(0.001, R.ease.back(q)); f.a *= Math.min(1, q * 3); break;
                case 'letters-spin': f.rot -= (1 - e) * 200; f.s *= Math.max(0.001, e); f.a *= q; break;
                case 'letters-zoom': f.s *= 1 + (1 - e) * 2.2; f.a *= q; break;
                case 'letters-slide': case 'words-slide': f.dx += (1 - e) * 1.2 * lineH; f.a *= q; break;
                case 'letters-blur': f.blur += (1 - q) * 14 * u; f.a *= q; break;
                case 'typewriter': if (idx >= T.pIn * T.N) f.a = 0; break;
                case 'scramble':
                    if (q <= 0) f.a = 0;
                    else if (q < 1) {
                        f.ch = SCRAMBLE.charAt(Math.floor(rnd(Math.floor(T.time * 18) * 1.37 + idx * 7.1) * SCRAMBLE.length));
                        f.a *= 0.45 + 0.55 * q;
                        f.col = T.c.accent;
                    }
                    break;
                case 'karaoke':
                    if (q <= 0) f.a *= 0.42;
                    else {
                        f.col = T.c.accent;
                        if (q < 1) f.s *= 1 + 0.08 * Math.sin(Math.PI * q);
                    }
                    break;
            }
        }
        if (T.tout && !!WORD_MODES[T.tout] === word && T.pOut > 0) {
            const l = glyphQ(T, T.pOut, idx, word);
            switch (T.tout) {
                case 'letters-fade': case 'words-fade': f.a *= 1 - l; break;
                case 'letters-fall': f.dy += l * l * 2.2 * lineH; f.rot += l * 55 * (idx % 2 ? 1 : -1); f.a *= 1 - l * l; break;
                case 'letters-rise': f.dy -= R.ease.out(l) * 0.9 * lineH; f.a *= 1 - l; break;
                case 'letters-pop': case 'words-pop':
                    f.s *= l < 0.3 ? 1 + l * 0.8 : Math.max(0.001, 1.24 * (1 - (l - 0.3) / 0.7));
                    f.a *= 1 - Math.max(0, (l - 0.6) / 0.4);
                    break;
                case 'scramble':
                    if (l >= 1) f.a = 0;
                    else if (l > 0) {
                        f.ch = SCRAMBLE.charAt(Math.floor(rnd(Math.floor(T.time * 18) * 2.11 + idx * 5.3) * SCRAMBLE.length));
                        f.a *= 1 - 0.6 * l;
                    }
                    break;
                case 'typewriter': if (idx >= (1 - T.pOut) * T.N) f.a = 0; break;
            }
        }
        if (T.loop && !!WORD_LOOPS[T.loop] === word) {
            const t = T.time, k = T.k, i = idx;
            switch (T.loop) {
                case 'wave': f.dy += Math.sin(t * 5 - i * 0.55) * 0.1 * lineH * k; break;
                case 'bounce': f.dy -= Math.abs(Math.sin(t * 4.2 - i * 0.4)) * 0.16 * lineH * k; break;
                case 'swing': f.rot += Math.sin(t * 3.5 - i * 0.6) * 12 * k; break;
                case 'jitter': {
                    const fr = Math.floor(t * 14);
                    f.dx += (rnd(fr * 1.7 + i * 3.1) - 0.5) * 5 * u * k;
                    f.dy += (rnd(fr * 2.3 + i * 1.3) - 0.5) * 5 * u * k;
                    f.rot += (rnd(fr + i * 7.7) - 0.5) * 8 * k;
                    break;
                }
                case 'rainbow': f.col = 'hsl(' + Math.round((t * 140 + i * 28) % 360) + ',88%,62%)'; break;
                case 'colors': {
                    // bright ones, so they read on any picture (a brand's dark colour would not)
                    const cols = [T.c.accent, '#ff4f86', '#22d3ee', '#ffffff'];
                    f.col = cols[(i + Math.floor(t * 2.5)) % cols.length];
                    break;
                }
                case 'shimmer': {
                    const pos = ((t * 0.7) % 1.8) - 0.4;
                    const bump = Math.max(0, 1 - Math.abs(i / T.N - pos) * 7);
                    if (bump > 0 && typeof base === 'string' && /^#[0-9a-f]{6}$/i.test(base)) f.col = mix(base, '#ffffff', Math.min(1, bump * 0.85 * k));
                    f.s *= 1 + 0.05 * bump * k;
                    break;
                }
                case 'pulse': {
                    const pos = ((t * 0.9) % 1.5) - 0.25;
                    f.s *= 1 + 0.16 * k * Math.max(0, 1 - Math.abs(i / T.N - pos) * 6);
                    break;
                }
                case 'neon':
                    f.glow = (12 + 9 * (0.5 + 0.5 * Math.sin(t * 4))) * u * Math.min(1.5, k);
                    if (rnd(Math.floor(t * 12) * 3.3 + i) > 0.95) f.a *= 0.35;
                    break;
            }
        }
        return f;
    }

    // the layer animated text is drawn on: one shadow under all of it, as under still text
    let textLayer = null;
    function textCanvas(w, h) {
        if (!textLayer) {
            textLayer = document.createElement('canvas');
            textLayer.g = textLayer.getContext('2d');
        }
        w = Math.max(1, Math.min(4096, Math.ceil(w)));
        h = Math.max(1, Math.min(4096, Math.ceil(h)));
        if (textLayer.width !== w || textLayer.height !== h) {
            textLayer.width = w;
            textLayer.height = h;
        }
        const g = textLayer.g;
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalAlpha = 1;
        g.filter = 'none';
        g.shadowColor = 'transparent';
        g.shadowBlur = 0;
        g.clearRect(0, 0, w, h);
        return textLayer;
    }

    /** drawLines with letter and word animations (TA): the glyphs on a layer, then onto the frame. */
    function drawLinesAnimated(ctx, lines, x, y, maxW, lineH, align, color, hlColor, budget, stroke, hlStroke) {
        const T = TA;
        const space = ctx.measureText(' ').width;
        const m = ctx.getTransform();
        const k = clamp(Math.hypot(m.a, m.b), 0.05, 2.5);
        const mx = lineH * 2.6 + maxW * 0.2, my = lineH * 2.6;
        const H = lines.length * lineH;
        const L = textCanvas((maxW + 2 * mx) * k, (H + 2 * my) * k);
        const g = L.g;
        g.setTransform(k, 0, 0, k, (mx - x) * k, (my - y) * k);
        g.font = ctx.font;
        if ('letterSpacing' in g) g.letterSpacing = ctx.letterSpacing;
        g.textBaseline = ctx.textBaseline;
        g.textAlign = 'left';
        g.lineJoin = ctx.lineJoin;
        g.lineWidth = ctx.lineWidth;
        g.strokeStyle = ctx.strokeStyle;
        const midY = (ly) => ly + lineH * 0.45;
        // every glyph to draw, with its word's and its own motion
        const ops = [];
        let used = 0, lastEnd = null;
        for (let li = 0; li < lines.length; li++) {
            const line = lines[li];
            let lx = align === 'left' ? x : align === 'right' ? x + maxW - line.width : x + (maxW - line.width) / 2;
            const ly = y + li * lineH;
            let runFill = null;
            for (let wi = 0; wi < line.words.length; wi++) {
                const word = line.words[wi];
                if (wi > 0 && !word.glue) lx += space;
                let fill;
                if (word.hl && typeof hlColor === 'function') {
                    if (!runFill) {
                        let end = lx + word.width;
                        for (let q = wi + 1; q < line.words.length && line.words[q].hl; q++) end += (line.words[q].glue ? 0 : space) + line.words[q].width;
                        runFill = hlColor(lx, end, ly);
                    }
                    fill = runFill;
                } else {
                    runFill = null;
                    fill = word.hl ? hlColor : color;
                }
                const start = used;
                used += word.w.length + 1;
                const wf = glyphFx(T, start, true, lineH, fill);
                const wcx = lx + word.width / 2;
                if (!T.letters) {
                    if (budget === null || start < budget) {
                        ops.push({ text: word.w, x: lx, y: ly, fill, hl: word.hl, wf, wcx, cy: midY(ly), lf: null });
                        lastEnd = { x: lx + word.width, y: ly };
                    }
                } else {
                    const chars = Array.from(word.w);
                    let pre = '';
                    for (let ci = 0; ci < chars.length; ci++) {
                        const idx = start + ci;
                        const gx = lx + (pre ? ctx.measureText(pre).width : 0);
                        pre += chars[ci];
                        const gw = ctx.measureText(chars[ci]).width;
                        const lf = glyphFx(T, idx, false, lineH, fill);
                        if ((budget !== null && idx >= budget) || lf.a <= 0.002) {
                            if (T.tin === 'typewriter' && !T.cursor && T.pIn < 1) T.cursor = { x: gx, y: ly, h: lineH * 0.8, col: color, lineH };
                            continue;
                        }
                        ops.push({ text: lf.ch || chars[ci], x: lf.ch ? gx + (gw - ctx.measureText(lf.ch).width) / 2 : gx, y: ly, fill, hl: word.hl, wf, wcx, cy: midY(ly), lf, lcx: gx + gw / 2 });
                        lastEnd = { x: gx + gw, y: ly };
                    }
                }
                lx += word.width;
            }
        }
        if (lastEnd) T.lastEnd = { x: lastEnd.x, y: lastEnd.y, h: lineH * 0.8, col: color, lineH };

        const place = (op) => {
            const w = op.wf, l = op.lf;
            const a = w.a * (l ? l.a : 1);
            if (a <= 0.002) return false;
            g.save();
            g.globalAlpha = clamp(a, 0, 1);
            if (w.dx || w.dy || w.s !== 1 || w.rot) {
                g.translate(op.wcx + w.dx, op.cy + w.dy);
                if (w.rot) g.rotate(w.rot * Math.PI / 180);
                if (w.s !== 1) g.scale(w.s, w.s);
                g.translate(-op.wcx, -op.cy);
            }
            if (l && (l.dx || l.dy || l.s !== 1 || l.rot)) {
                g.translate(op.lcx + l.dx, op.cy + l.dy);
                if (l.rot) g.rotate(l.rot * Math.PI / 180);
                if (l.s !== 1) g.scale(l.s, l.s);
                g.translate(-op.lcx, -op.cy);
            }
            const blur = w.blur + (l ? l.blur : 0);
            if (blur > 0.2) g.filter = 'blur(' + (blur * k).toFixed(1) + 'px)';
            return true;
        };
        // outlines first, then the letters over them: no letter's outline covers the one before
        if (stroke) {
            for (const op of ops) {
                if (!place(op)) continue;
                g.strokeText(op.text, op.x, op.y);
                g.restore();
            }
        }
        if (hlStroke) {
            for (const op of ops) {
                if (!op.hl || !place(op)) continue;
                g.lineWidth = hlStroke.w;
                g.strokeStyle = hlStroke.c;
                g.lineJoin = 'round';
                g.strokeText(op.text, op.x, op.y);
                g.restore();
            }
        }
        for (const op of ops) {
            if (!place(op)) continue;
            const col = (op.lf && op.lf.col) || op.wf.col || op.fill;
            g.fillStyle = col;
            const glow = op.wf.glow + (op.lf ? op.lf.glow : 0);
            if (glow > 0) {
                g.shadowColor = typeof col === 'string' ? col : (T.c.accent || '#ffffff');
                g.shadowBlur = glow * k;
                g.fillText(op.text, op.x, op.y);
                g.shadowBlur = glow * k * 0.4;
            }
            g.fillText(op.text, op.x, op.y);
            g.restore();
        }
        // the typewriter's cursor, where the next letter comes
        if (T.cursor && !T.cursorDrawn) {
            T.cursorDrawn = true;
            drawCursor(g, T.cursor);
        }
        ctx.drawImage(L, x - mx, y - my, maxW + 2 * mx, H + 2 * my);
    }

    function drawCursor(g, c) {
        g.save();
        g.globalAlpha = 1;
        g.fillStyle = typeof c.col === 'string' ? c.col : '#ffffff';
        g.fillRect(c.x + c.lineH * 0.03, c.y + c.lineH * 0.06, Math.max(2, c.lineH * 0.07), c.h);
        g.restore();
    }

    /** How visible a text's box (a bubble, a bar, a label) is while its letters come and go. */
    function boxAlpha() {
        if (!TA) return 1;
        let a = 1;
        if (TA.tin && TA.tin !== 'karaoke') a *= clamp(TA.pIn * 4, 0, 1);
        if (TA.tout) a *= 1 - clamp((TA.pOut - 0.55) / 0.45, 0, 1);
        return a;
    }

    /**
     * fx(lineIndex) -> null (as is) or { a: alpha 0..1, dx, dy, clip: [x, y, w, h] }
     * for lines moving in one by one (clip: the line shows only inside it, a mask).
     * hlColor may be a function (fromX, toX, baselineY) -> fill: one fill (e.g. a
     * gradient) across each run of highlighted words on a line, as a CSS gradient
     * on a span. hlStroke { c, w }: highlighted words get an outline under them.
     */
    function drawLines(ctx, lines, x, y, maxW, lineH, align, color, hlColor, budget, stroke, fx, hlStroke) {
        if (TA && !fx) return drawLinesAnimated(ctx, lines, x, y, maxW, lineH, align, color, hlColor, budget, stroke, hlStroke);
        const space = ctx.measureText(' ').width;
        let used = 0;
        for (let li = 0; li < lines.length; li++) {
            const line = lines[li];
            let lx = align === 'left' ? x : align === 'right' ? x + maxW - line.width : x + (maxW - line.width) / 2;
            const ly = y + li * lineH;
            const f = fx ? fx(li) : null;
            if (f) {
                ctx.save();
                ctx.globalAlpha *= clamp(f.a, 0, 1);
                if (f.clip) {
                    ctx.beginPath();
                    ctx.rect(f.clip[0], f.clip[1], f.clip[2], f.clip[3]);
                    ctx.clip();
                }
                ctx.translate(f.dx || 0, f.dy || 0);
            }
            let out = false;
            let runFill = null;
            for (let wi = 0; wi < line.words.length; wi++) {
                const word = line.words[wi];
                if (wi > 0 && !word.glue) lx += space;
                let text = word.w;
                if (budget !== null) {
                    if (used >= budget) {
                        out = true;
                        break;
                    }
                    if (used + text.length > budget) text = Array.from(text).slice(0, budget - used).join('');
                    used += word.w.length + 1;
                }
                if (stroke) {
                    ctx.strokeText(text, lx, ly);
                }
                if (word.hl && hlStroke) {
                    ctx.save();
                    ctx.lineWidth = hlStroke.w;
                    ctx.strokeStyle = hlStroke.c;
                    ctx.lineJoin = 'round';
                    ctx.strokeText(text, lx, ly);
                    ctx.restore();
                }
                if (word.hl && typeof hlColor === 'function') {
                    if (!runFill) {
                        let end = lx + word.width;
                        for (let k = wi + 1; k < line.words.length && line.words[k].hl; k++) end += (line.words[k].glue ? 0 : space) + line.words[k].width;
                        runFill = hlColor(lx, end, ly);
                    }
                    ctx.fillStyle = runFill;
                } else {
                    runFill = null;
                    ctx.fillStyle = word.hl ? hlColor : color;
                }
                ctx.fillText(text, lx, ly);
                lx += word.width;
            }
            if (f) ctx.restore();
            if (out) return;
        }
    }

    /**
     * How far one part of a card is into its own entrance (0..1). With the
     * "rise" effect the parts of a trivia card come in one after another
     * (times are fractions of the effect's length); otherwise all at once.
     */
    function stagger(life, delay, length) {
        if (!life || !life.k) return 1;
        return clamp((life.local - delay * life.k) / (length * life.k), 0, 1);
    }

    /** A colour darker (f < 1) or lighter (f > 1), as #rrggbb. */
    function shade(hex, f) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return hex;
        const n = parseInt(m[1], 16);
        const ch = (v) => clamp(Math.round(v * f), 0, 255).toString(16).padStart(2, '0');
        return '#' + ch((n >> 16) & 255) + ch((n >> 8) & 255) + ch(n & 255);
    }

    /** A colour between a and b (t = 0 is a, 1 is b), as #rrggbb. */
    function mix(a, b, t) {
        const ma = /^#?([0-9a-f]{6})$/i.exec(String(a || '')), mb = /^#?([0-9a-f]{6})$/i.exec(String(b || ''));
        if (!ma || !mb) return a;
        const na = parseInt(ma[1], 16), nb = parseInt(mb[1], 16);
        const ch = (sh) => Math.round(((na >> sh) & 255) * (1 - t) + ((nb >> sh) & 255) * t).toString(16).padStart(2, '0');
        return '#' + ch(16) + ch(8) + ch(0);
    }

    /** A four-point sparkle (the site's little stars) centred on cx, cy. */
    function sparkle(ctx, cx, cy, r) {
        ctx.beginPath();
        ctx.moveTo(cx, cy - r);
        ctx.quadraticCurveTo(cx + r * 0.16, cy - r * 0.16, cx + r, cy);
        ctx.quadraticCurveTo(cx + r * 0.16, cy + r * 0.16, cx, cy + r);
        ctx.quadraticCurveTo(cx - r * 0.16, cy + r * 0.16, cx - r, cy);
        ctx.quadraticCurveTo(cx - r * 0.16, cy - r * 0.16, cx, cy - r);
        ctx.closePath();
        ctx.fill();
    }

    R.mix = mix;
    R.shade = shade;

    const EMOJI_FONT = '"Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';

    function charCount(lines) {
        let n = 0;
        for (const l of lines) for (const w of l.words) n += w.w.length + 1;
        return n;
    }

    // Display fonts that come in one weight: asking them for 800 makes the
    // browser fake a bold (smeared letters), so they are always drawn at 400.
    const ONE_WEIGHT = new Set([
        'Lilita One', 'Russo One', 'Black Ops One', 'Bebas Neue', 'Anton', 'Bangers', 'Permanent Marker',
        'Archivo Black', 'Abril Fatface', 'Lobster', 'Pacifico', 'Luckiest Guy', 'Righteous', 'Press Start 2P',
    ]);
    function font(weight, px, family) {
        return (ONE_WEIGHT.has(family) ? 400 : weight) + ' ' + Math.max(1, Math.round(px)) + 'px "' + family + '", "Poppins", sans-serif';
    }
    /** The weight a font is really drawn at (one-weight display fonts: 400). */
    R.weightFor = (family, weight) => (ONE_WEIGHT.has(family) ? 400 : weight);
    R.font = font;
    R.EMOJI_FONT = EMOJI_FONT;

    R.fontsFor = function (theme) {
        return [font(800, 40, theme.headingFont), font(700, 40, theme.bodyFont), font(600, 40, theme.bodyFont)];
    };

    function hexA(hex, alpha) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return hex;
        const n = parseInt(m[1], 16);
        return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + alpha + ')';
    }
    R.hexA = hexA;

    R.drawText = function (ctx, item, t, project, env) {
        const W = project.width, H = project.height;
        const tx = item.text || {};
        const theme = env.theme(tx.themeId || project.themeId);
        const c = Object.assign({}, theme.colors);
        if (tx.color) c.cardText = c.text = tx.color;
        if (tx.bg) c.card = tx.bg;
        const style = theme.style || {};
        // Sized by the frame's short side: a text keeps its size when the
        // project goes from 9:16 to 16:9 (the short side is 1080 in both).
        const u = (Math.min(W, H) / 1080) * (Number(tx.size) || 1);
        const box = item.box || { x: 0.5, y: 0.5, w: 0.8, rot: 0 };
        const w = box.w * W;
        const cx = box.x * W, cy = box.y * H;
        const align = tx.align || (tx.variant === 'lower' ? 'left' : 'center');
        const variant = tx.variant || 'trivia';
        const a = R.anim(item, t, W, H);
        const local = t - item.start;

        // Lay out first (needed for the box even when the item is invisible this frame).
        let layout;
        ctx.save();
        const logo = env.logo ? env.logo(theme) : null;
        if (variant === 'trivia') layout = layoutTrivia(ctx, tx, theme, u, w, local, item, logo);
        else if (variant === 'title') layout = layoutTitle(ctx, tx, theme, u, w);
        else if (variant === 'lower') layout = layoutLower(ctx, tx, theme, u, w);
        else if (variant === 'bubble') layout = layoutBubble(ctx, tx, theme, u, w);
        else if (variant === 'caption') layout = layoutCaption(ctx, tx, theme, u, w);
        else if (variant === 'free') layout = layoutFree(ctx, tx, theme, u, w);
        else layout = layoutPlain(ctx, tx, theme, u, w);
        ctx.restore();

        if (env.bounds) env.bounds.set(item.id, { cx, cy, w: layout.w, h: layout.h, rot: box.rot || 0 });
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;

        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        if (item.blend && item.blend !== 'normal') ctx.globalCompositeOperation = item.blend;
        withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        const fl = [];
        if (a.bright > 0.01) fl.push('brightness(' + (1 + a.bright).toFixed(2) + ')');
        if (a.blur > 0.1) fl.push('blur(' + a.blur.toFixed(1) + 'px)');
        if (fl.length) ctx.filter = fl.join(' ');
        revealClip(ctx, a, -layout.w / 2 - 4 * u, -layout.h / 2 - 60 * u, layout.w + 8 * u, layout.h + 120 * u);
        ctx.textBaseline = 'top';
        const budget = a.reveal < 1 ? Math.floor(layout.chars * a.reveal) : null;
        // the item's own clock, for parts that move on their own (stagger())
        const enter = item.enter || {}, exit = item.exit || {};
        const life = {
            local, len: R.len(item),
            k: enter.type === 'rise' && enter.dur > 0 ? Number(enter.dur) : 0,
            kOut: exit.type === 'rise' && exit.dur > 0 ? Number(exit.dur) : 0,
        };
        // letter and word animations (drawLines draws with TA while it is set)
        TA = textAnimAt(item, local, life.len, layout.chars, u, c);
        try {
            layout.draw(ctx, -layout.w / 2, -layout.h / 2, c, style, align, budget, logo, life);
            // done typing: the cursor blinks a little longer
            if (TA && TA.tin === 'typewriter' && !TA.cursorDrawn && TA.lastEnd && local < TA.inDur + 1.6 && Math.floor(local * 2.6) % 2 === 0) drawCursor(ctx, TA.lastEnd);
        } finally {
            TA = null;
        }
        ctx.restore();
    };

    function shadowOn(ctx, style, u, color) {
        if (style.shadow === false) return;
        ctx.shadowColor = color || 'rgba(0,0,0,.35)';
        ctx.shadowBlur = 34 * u;
        ctx.shadowOffsetY = 12 * u;
    }
    function shadowOff(ctx) {
        ctx.shadowColor = 'transparent';
        ctx.shadowBlur = 0;
        ctx.shadowOffsetY = 0;
    }

    /** How far the answer of a trivia card has come in (0..1) at the card's local time. */
    function answerIn(tx, local, length) {
        if (!String(tx.answer || '').trim()) return 0;
        if (local === undefined) return 1;
        return clamp((local - (Number(tx.revealAt) || 0)) / length, 0, 1);
    }

    const inkCache = new Map();
    /**
     * How tall the letters of a font really are, from the baseline: cap
     * (top of an H) and desc (bottom of a g). Spacing is measured from the
     * ink, so a card has the same room on every side whatever the font.
     */
    function ink(ctx, f) {
        if (!inkCache.has(f)) {
            ctx.save();
            ctx.font = f;
            ctx.textBaseline = 'alphabetic';
            const h = ctx.measureText('H'), g = ctx.measureText('g');
            const px = parseFloat(/(\d+(?:\.\d+)?)px/.exec(f)[1]) || 10;
            const v = {
                cap: h.actualBoundingBoxAscent > 0 ? h.actualBoundingBoxAscent : px * 0.72,
                desc: g.actualBoundingBoxDescent > 0 ? g.actualBoundingBoxDescent : px * 0.22,
            };
            ctx.restore();
            // keep it only once the font has loaded (a fallback's sizes would stick)
            if (typeof document === 'undefined' || !document.fonts || document.fonts.check(f)) {
                if (inkCache.size > 200) inkCache.clear();
                inkCache.set(f, v);
            }
            return v;
        }
        return inkCache.get(f);
    }
    R.clearInk = () => inkCache.clear(); // after fonts load

    /**
     * How far one part of a card has left (0 in place .. 1 gone). With the
     * "rise" exit the parts of a trivia card leave one after another, then
     * the card; times are fractions of the exit's length.
     */
    function leaving(life, from, length) {
        if (!life || !life.kOut) return 0;
        const o = 1 - (life.len - life.local) / life.kOut;
        if (o <= 0) return 0;
        return clamp((o - from) / length, 0, 1);
    }

    /** In from the left, out to the right: alpha and shift for a part of a card. */
    function partFx(life, inFrom, inLen, outFrom, outLen, u) {
        const e = R.ease.quint(stagger(life, inFrom, inLen));
        const l = R.ease.inCubic(leaving(life, outFrom, outLen));
        if (e >= 1 && l <= 0) return null;
        return { a: e * (1 - l), dx: -28 * u * (1 - e) + 34 * u * l };
    }

    /** Up from below, and away upwards: the playful card's parts (like the site's scroll reveals). */
    function riseFx(life, inFrom, inLen, outFrom, outLen, u) {
        const e = R.ease.quint(stagger(life, inFrom, inLen));
        const l = R.ease.inCubic(leaving(life, outFrom, outLen));
        if (e >= 1 && l <= 0) return null;
        return { a: e * (1 - l), dy: 26 * u * (1 - e) - 22 * u * l };
    }

    /** Lines moving in one after another, and out again (top first); rise: up from below. */
    function linesFx(life, inFrom, outFrom, count, u, rise) {
        if (!life || (!life.k && !life.kOut)) return null;
        const step = Math.min(0.05, 0.25 / Math.max(1, count));
        const fx = rise ? riseFx : partFx;
        return (li) => fx(life, inFrom + 0.07 * li, 0.55, outFrom + step * li, 0.28, u);
    }

    /** Draws with a part's motion applied (fn draws as if in place). */
    function withPart(ctx, fx, fn) {
        if (!fx) {
            fn();
            return;
        }
        if (fx.a <= 0.002) return;
        ctx.save();
        ctx.globalAlpha *= fx.a;
        ctx.translate(fx.dx || 0, fx.dy || 0);
        fn();
        ctx.restore();
    }

    /** A pop for a tile or a tick: scale and turn, in (back ease) and out. */
    function popFx(life, inFrom, outFrom) {
        const pe = stagger(life, inFrom, 0.7);
        const b = R.ease.back(pe);
        const l = R.ease.inCubic(leaving(life, outFrom, 0.32));
        return { a: clamp(b, 0, 1) * (1 - l), s: Math.max(0.01, (0.5 + 0.5 * b) * (1 - 0.5 * l)), rot: -20 * (1 - b) + 20 * l };
    }

    /**
     * Line height (2026-12-14): text.lineHeight is a multiple of the font
     * size, like CSS (0.6-3). Unset, every style keeps its own spacing
     * (R.LINE_HEIGHTS), so older projects do not move. lineK(tx, own): how
     * much taller than the style's own spacing (1 = as designed); a card's
     * answer lines follow the same share.
     */
    R.LINE_HEIGHTS = { classic: 1.26, glass: 1.2, pop: 1.16, pro: 1.18, arcade: 1.14, title: 1.08, lower: 1.2, bubble: 1.28, caption: 1.45, plain: 1.2 };
    function lineK(tx, own) {
        const v = Number(tx && tx.lineHeight);
        return v > 0 ? clamp(v, 0.6, 3) / own : 1;
    }
    /** The line height a text shows when it has none of its own (its style's, in its theme). */
    R.lineHeightOf = function (item, theme) {
        const tx = (item && item.text) || {};
        const v = tx.variant || 'trivia';
        if (v !== 'trivia') return R.LINE_HEIGHTS[v] || 1.2;
        const card = theme && theme.style && theme.style.card;
        return R.LINE_HEIGHTS[card] || R.LINE_HEIGHTS.classic;
    };

    function layoutTrivia(ctx, tx, theme, u, w, local, item, logo) {
        if (theme.style && theme.style.card === 'glass') return layoutTriviaGlass(ctx, tx, theme, u, w, local, logo);
        if (theme.style && theme.style.card === 'pop') return layoutTriviaPop(ctx, tx, theme, u, w, local, logo);
        if (theme.style && theme.style.card === 'pro') return layoutTriviaPro(ctx, tx, theme, u, w, local, logo);
        if (theme.style && theme.style.card === 'arcade') return layoutTriviaArcade(ctx, tx, theme, u, w, local, logo);
        const P = 46 * u;               // room on every side, from the ink
        const stripe = 14 * u;          // the accent stripe down the left
        const lk = lineK(tx, 1.26);
        const bodyPx = 54 * u, lineH = bodyPx * 1.26 * lk;
        const bodyFont = font(700, bodyPx, theme.bodyFont);
        const labelPx = 32 * u;
        const innerW = w - stripe - P * 2;
        ctx.font = bodyFont;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const bi = ink(ctx, bodyFont);
        const answer = String(tx.answer || '').trim();
        const answerPx = 48 * u, answerLineH = answerPx * 1.22 * lk, tick = 50 * u;
        const answerFont = font(800, answerPx, theme.headingFont);
        let answerLines = [];
        if (answer) {
            ctx.font = answerFont;
            answerLines = R.wrap(ctx, answer, innerW - tick - 40 * u);
        }
        const ai = ink(ctx, answerFont);
        const pillH = 66 * u;
        const label = [theme.style && theme.style.emoji, (tx.label === undefined ? theme.triviaLabel : tx.label)].filter(Boolean).join('  ');
        // the card starts half-way down the label pill, which straddles its top edge
        const cardTop = pillH / 2;
        const capTop = cardTop + (label ? pillH / 2 + 28 * u : P);
        const firstBase = capTop + bi.cap;
        const lastBase = firstBase + (lines.length - 1) * lineH;
        // the room under the text (from the lowest letters) matches the room above it
        const topGap = capTop - cardTop;
        const baseH = lastBase + bi.desc * 0.35 + topGap;
        // the answer sits in a tinted box under the text
        const ansInkH = answer ? ai.cap + (answerLines.length - 1) * answerLineH : 0;
        const boxPad = 22 * u;
        const boxTop = lastBase + bi.desc + 24 * u;
        const boxH = Math.max(tick, ansInkH) + boxPad * 2;
        const fullH = answer ? boxTop + boxH + topGap : baseH;
        const h = fullH;
        return {
            w, h, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget, logo, life) {
                const r = (theme.radius || 24) * u;
                const top = y + cardTop;
                const grow = R.ease.quint(answer ? answerIn(tx, local, 0.45) : 0);
                const cardH = (baseH - cardTop) + (fullH - baseH) * grow;
                ctx.textBaseline = 'alphabetic';
                ctx.save();
                shadowOn(ctx, style, u);
                if (style.glow) {
                    ctx.shadowColor = hexA(c.primary, 0.8);
                    ctx.shadowBlur = 46 * u;
                    ctx.shadowOffsetY = 0;
                }
                ctx.globalAlpha *= style.cardOpacity === undefined ? 0.96 : style.cardOpacity;
                ctx.fillStyle = c.card;
                roundRect(ctx, x, top, w, cardH, r);
                ctx.fill();
                ctx.restore();
                // accent stripe down the left
                ctx.save();
                roundRect(ctx, x, top, w, cardH, r);
                ctx.clip();
                ctx.fillStyle = c.accent;
                ctx.fillRect(x, top, stripe, cardH);
                ctx.restore();
                if (style.glow) {
                    ctx.save();
                    ctx.lineWidth = 3 * u;
                    ctx.strokeStyle = c.primary;
                    roundRect(ctx, x, top, w, cardH, r);
                    ctx.stroke();
                    ctx.restore();
                }
                // the label pill across the top edge (pops in, leaves first)
                if (label) {
                    ctx.font = font(800, labelPx, theme.headingFont);
                    const li = ink(ctx, font(800, labelPx, theme.headingFont));
                    const pillW = ctx.measureText(label).width + 52 * u;
                    const fx = popFx(life, 0.16, 0);
                    const px = x + stripe + P * 0.6, pcx = px + pillW / 2, pcy = y + pillH / 2;
                    if (fx.a > 0.002) {
                        ctx.save();
                        ctx.globalAlpha *= fx.a;
                        ctx.translate(pcx, pcy);
                        ctx.scale(fx.s, fx.s);
                        ctx.translate(-pcx, -pcy);
                        ctx.save();
                        shadowOn(ctx, style, u * 0.5);
                        ctx.fillStyle = c.label;
                        roundRect(ctx, px, y, pillW, pillH, pillH / 2);
                        ctx.fill();
                        ctx.restore();
                        ctx.fillStyle = c.labelText;
                        ctx.fillText(label, px + 26 * u, pcy + li.cap / 2);
                        ctx.restore();
                    }
                }
                // the logo, top right inside the card
                if (logo && logo.naturalWidth) {
                    const lh = 40 * u, lw = lh * logo.naturalWidth / logo.naturalHeight;
                    withPart(ctx, partFx(life, 0.3, 0.5, 0.04, 0.3, u), () => {
                        ctx.drawImage(logo, x + w - P - lw, top + (pillH / 2 + 28 * u - lh) / 2, lw, lh);
                    });
                }
                ctx.font = bodyFont;
                // highlights in the main colour, unless that is the card's or the text's own
                const hlc = c.primary === c.card || c.primary === c.cardText ? c.accent : c.primary;
                drawLines(ctx, lines, x + stripe + P, y + firstBase, innerW, lineH, align, c.cardText, hlc, budget, false, linesFx(life, 0.28, 0.08, lines.length, u));
                if (answer && grow > 0) {
                    const since = local - (Number(tx.revealAt) || 0);
                    const bx = x + stripe + P, bw = innerW;
                    const leave = R.ease.inCubic(leaving(life, 0.1 + Math.min(0.3, 0.06 * lines.length), 0.32));
                    const s = Math.max(0.01, R.ease.back(clamp(since / 0.45, 0, 1)) * (1 - 0.3 * leave));
                    const by = y + boxTop;
                    ctx.save();
                    ctx.globalAlpha *= clamp(since / 0.2, 0, 1) * (1 - leave);
                    ctx.translate(bx + bw / 2, by + boxH / 2);
                    ctx.scale(s, s);
                    ctx.translate(-(bx + bw / 2), -(by + boxH / 2));
                    ctx.fillStyle = hexA(c.accent, 0.22);
                    roundRect(ctx, bx, by, bw, boxH, 18 * u);
                    ctx.fill();
                    // a round tick, then the answer beside it
                    const tcx = bx + boxPad + tick / 2, tcy = by + boxH / 2;
                    ctx.fillStyle = hlc;
                    ctx.beginPath();
                    ctx.arc(tcx, tcy, tick / 2, 0, Math.PI * 2);
                    ctx.fill();
                    ctx.strokeStyle = c.card;
                    ctx.lineWidth = 6 * u;
                    ctx.lineCap = 'round';
                    ctx.lineJoin = 'round';
                    ctx.beginPath();
                    ctx.moveTo(tcx - tick * 0.2, tcy);
                    ctx.lineTo(tcx - tick * 0.05, tcy + tick * 0.15);
                    ctx.lineTo(tcx + tick * 0.22, tcy - tick * 0.14);
                    ctx.stroke();
                    ctx.font = answerFont;
                    drawLines(ctx, answerLines, bx + boxPad + tick + 18 * u, by + boxH / 2 - ansInkH / 2 + ai.cap, bw - boxPad * 2 - tick - 18 * u, answerLineH, 'left', c.cardText, hlc, null, false);
                    ctx.restore();
                }
            },
        };
    }

    /**
     * The glass card (theme style card: 'glass'), after anee.io's own cards:
     * a dark tinted card with a soft accent glow in the corner and a line of
     * light along the top, an emoji tile, an uppercase eyebrow in the accent
     * colour, the theme's logo on the right, the text in the heading font,
     * and a bar along the bottom that fills while the card is on screen.
     * Colours: stroke = the card's tint, accent = eyebrow, highlights, glow
     * and bar, text = the words. Every side has the same room (P), measured
     * from the letters' ink, not from the font's line box.
     */
    function layoutTriviaGlass(ctx, tx, theme, u, w, local, logo) {
        const style = theme.style || {};
        const P = 52 * u;              // left, right, top and bottom room
        const G = 34 * u;              // between the header, the text and the answer
        const tile = 100 * u;
        const emoji = String(style.emoji || '').trim();
        const label = String(tx.label === undefined ? (theme.triviaLabel || '') : (tx.label || '')).trim().toUpperCase();
        const labelFont = font(900, 30 * u, theme.headingFont);
        const li = ink(ctx, labelFont);
        const lk = lineK(tx, 1.2);
        const bodyPx = 58 * u, lineH = bodyPx * 1.2 * lk;
        const bodyFont = font(800, bodyPx, theme.headingFont);
        const bi = ink(ctx, bodyFont);
        const innerW = w - P * 2;
        // The theme's logo (anee: its two leaves) leads the header, right
        // before the label, in the emoji tile's place. A wide logo is made
        // smaller so the label keeps its room.
        const mark = logo && logo.naturalWidth ? logo : null;
        let markH = 0, markW = 0;
        if (mark) {
            markH = 64 * u;
            markW = markH * mark.naturalWidth / mark.naturalHeight;
            if (markW > innerW * 0.4) {
                markH *= innerW * 0.4 / markW;
                markW = innerW * 0.4;
            }
        }
        const headH = mark ? markH : emoji ? tile : (label ? li.cap : 0);
        const iconW = mark ? markW : emoji ? tile : 0;
        ctx.font = bodyFont;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const answer = String(tx.answer || '').trim();
        const answerPx = 50 * u, answerLineH = answerPx * 1.2 * lk, check = 60 * u, checkGap = 24 * u;
        const answerFont = font(800, answerPx, theme.headingFont);
        const ai = ink(ctx, answerFont);
        let answerLines = [];
        if (answer) {
            ctx.font = answerFont;
            answerLines = R.wrap(ctx, answer, innerW - check - checkGap);
        }
        const firstBase = P + (headH ? headH + G : 0) + bi.cap;
        const lastBase = firstBase + (lines.length - 1) * lineH;
        // The bottom room matches the top: measured on a rendered card, the
        // leaves sit 56u below the top edge (P plus the logo's own margin).
        // Under the last line the room counts a third of the hanging letters
        // (g, p, y), so it looks the same whether the line has them or not
        // (about 60u without, 49u with), then the bar.
        const barH = tx.bar === false ? 0 : 7 * u;
        const baseH = lastBase + bi.desc * 0.35 + P + 4 * u + barH;
        const dividerY = lastBase + bi.desc + G * 0.75;
        const ansInkH = answer ? ai.cap + (answerLines.length - 1) * answerLineH : 0;
        const rowTop = dividerY + 2 * u + G * 0.75;
        const rowH = Math.max(check, ansInkH);
        const fullH = answer ? rowTop + rowH + P + 4 * u + barH : baseH;
        return {
            w, h: fullH, chars: charCount(lines),
            draw(ctx, x, y, c, style2, align, budget, logo2, life) {
                const acc = c.accent || '#f5c518';
                const tint = c.stroke || '#1a2812';
                const opacity = style.cardOpacity === undefined ? 0.96 : clamp(Number(style.cardOpacity), 0.3, 1);
                const r = Math.min((theme.radius || 28) * 1.5 * u, 70 * u);
                const grow = R.ease.quint(answerIn(tx, local, 0.5));
                const cardH = baseH + (fullH - baseH) * grow;
                const al = tx.align || 'left';
                ctx.textBaseline = 'alphabetic';

                // the card: tinted glass, darker towards the bottom right
                ctx.save();
                const g = ctx.createLinearGradient(x, y, x + w, y + cardH);
                g.addColorStop(0, hexA(tint, opacity));
                g.addColorStop(1, hexA(shade(tint, 0.38), opacity));
                ctx.fillStyle = g;
                if (style.glow) {
                    ctx.shadowColor = hexA(acc, 0.6);
                    ctx.shadowBlur = 70 * u;
                } else if (style.shadow !== false) {
                    ctx.shadowColor = 'rgba(0,0,0,.55)';
                    ctx.shadowBlur = 64 * u;
                    ctx.shadowOffsetY = 28 * u;
                }
                roundRect(ctx, x, y, w, cardH, r);
                ctx.fill();
                ctx.restore();

                ctx.save();
                roundRect(ctx, x, y, w, cardH, r);
                ctx.clip();
                // a soft accent glow in the top-left corner
                const gx = x + P + (iconW || tile) / 2, gy = y + P + (headH || tile) / 2;
                const rg = ctx.createRadialGradient(gx, gy, 0, gx, gy, 320 * u);
                rg.addColorStop(0, hexA(acc, 0.22));
                rg.addColorStop(1, hexA(acc, 0));
                ctx.fillStyle = rg;
                ctx.fillRect(x, y, w, cardH);
                // a line of light along the top edge
                const tl = ctx.createLinearGradient(x, 0, x + w, 0);
                tl.addColorStop(0, hexA(acc, 0));
                tl.addColorStop(0.5, acc);
                tl.addColorStop(1, hexA(acc, 0));
                ctx.fillStyle = tl;
                ctx.fillRect(x, y, w, 4 * u);
                // the bar along the bottom fills while the card is on screen
                if (tx.bar !== false && life && life.len > 0) {
                    const prog = clamp(life.local / life.len, 0, 1);
                    if (prog > 0) {
                        const bar = ctx.createLinearGradient(x, 0, x + Math.max(1, w * prog), 0);
                        bar.addColorStop(0, acc);
                        bar.addColorStop(1, 'rgba(255,255,255,.85)');
                        ctx.fillStyle = bar;
                        ctx.fillRect(x, y + cardH - barH, w * prog, barH);
                    }
                }
                ctx.restore();
                // a hairline edge
                ctx.save();
                ctx.lineWidth = 2 * u;
                ctx.strokeStyle = 'rgba(255,255,255,.11)';
                roundRect(ctx, x + u, y + u, w - 2 * u, cardH - 2 * u, Math.max(0, r - u));
                ctx.stroke();
                ctx.restore();

                // the header: the logo (or the emoji tile), then the eyebrow
                const hy = y + P, hc = hy + headH / 2;
                let ex = x + P;
                if (mark || emoji) {
                    const fx = popFx(life, 0.18, 0);
                    if (fx.a > 0.002) {
                        ctx.save();
                        ctx.globalAlpha *= fx.a;
                        ctx.translate(x + P + iconW / 2, hc);
                        ctx.rotate(fx.rot * Math.PI / 180);
                        ctx.scale(fx.s, fx.s);
                        if (mark) {
                            ctx.drawImage(mark, -markW / 2, -markH / 2, markW, markH);
                        } else {
                            const tg = ctx.createLinearGradient(-tile / 2, -tile / 2, tile / 2, tile / 2);
                            tg.addColorStop(0, hexA(acc, 0.3));
                            tg.addColorStop(1, 'rgba(255,255,255,.05)');
                            ctx.fillStyle = tg;
                            roundRect(ctx, -tile / 2, -tile / 2, tile, tile, 28 * u);
                            ctx.fill();
                            ctx.save();
                            ctx.shadowColor = hexA(acc, 0.8);
                            ctx.shadowBlur = 26 * u;
                            ctx.lineWidth = 3.5 * u;
                            ctx.strokeStyle = acc;
                            roundRect(ctx, -tile / 2 + 1.75 * u, -tile / 2 + 1.75 * u, tile - 3.5 * u, tile - 3.5 * u, 26 * u);
                            ctx.stroke();
                            ctx.restore();
                            ctx.font = Math.round(tile * 0.5) + 'px ' + EMOJI_FONT;
                            ctx.textAlign = 'center';
                            ctx.textBaseline = 'middle';
                            ctx.fillStyle = '#ffffff';
                            ctx.fillText(emoji, 0, 3 * u);
                        }
                        ctx.restore();
                    }
                    ex += iconW + (mark ? 26 : 28) * u;
                }
                if (label) {
                    withPart(ctx, partFx(life, 0.22, 0.55, 0.03, 0.3, u), () => {
                        ctx.font = labelFont;
                        if ('letterSpacing' in ctx) ctx.letterSpacing = (30 * u * 0.12).toFixed(1) + 'px';
                        ctx.fillStyle = acc;
                        ctx.fillText(label, ex, headH > li.cap ? hc + li.cap / 2 : hy + li.cap);
                        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
                    });
                }

                // the words, line by line
                ctx.font = bodyFont;
                drawLines(ctx, lines, x + P, y + firstBase, innerW, lineH, al, c.text || '#ffffff', acc, budget, false, linesFx(life, 0.28, 0.08, lines.length, u));

                // the answer: a divider, a tick that pops, the words sliding in
                if (answer && grow > 0) {
                    const since = local - (Number(tx.revealAt) || 0);
                    const outAt = 0.1 + Math.min(0.3, 0.06 * lines.length);
                    withPart(ctx, partFx(life, 0, 0.01, outAt, 0.32, u), () => {
                        ctx.save();
                        ctx.globalAlpha *= grow;
                        ctx.fillStyle = 'rgba(255,255,255,.13)';
                        ctx.fillRect(x + P, y + dividerY, innerW, 2 * u);
                        ctx.restore();
                    });
                    const rowC = y + rowTop + rowH / 2;
                    const pc = clamp((since - 0.12) / 0.6, 0, 1);
                    if (pc > 0) {
                        const bc = R.ease.back(pc);
                        const l = R.ease.inCubic(leaving(life, outAt, 0.32));
                        const s = Math.max(0.01, (0.5 + 0.5 * bc) * (1 - 0.5 * l));
                        ctx.save();
                        ctx.globalAlpha *= clamp(bc, 0, 1) * (1 - l);
                        ctx.translate(x + P + check / 2, rowC);
                        ctx.rotate((-20 * (1 - bc) + 20 * l) * Math.PI / 180);
                        ctx.scale(s, s);
                        ctx.shadowColor = hexA(acc, 0.7);
                        ctx.shadowBlur = 22 * u;
                        ctx.fillStyle = acc;
                        ctx.beginPath();
                        ctx.arc(0, 0, check / 2, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.shadowColor = 'transparent';
                        ctx.strokeStyle = shade(tint, 0.6);
                        ctx.lineWidth = 6.5 * u;
                        ctx.lineCap = 'round';
                        ctx.lineJoin = 'round';
                        ctx.beginPath();
                        ctx.moveTo(-check * 0.2, 0);
                        ctx.lineTo(-check * 0.05, check * 0.15);
                        ctx.lineTo(check * 0.22, -check * 0.14);
                        ctx.stroke();
                        ctx.restore();
                    }
                    const pt = R.ease.quint(clamp((since - 0.22) / 0.55, 0, 1));
                    if (pt > 0) {
                        const l = R.ease.inCubic(leaving(life, outAt + 0.04, 0.32));
                        ctx.save();
                        ctx.globalAlpha *= pt * (1 - l);
                        ctx.translate(-28 * u * (1 - pt) + 34 * u * l, 0);
                        ctx.font = answerFont;
                        drawLines(ctx, answerLines, x + P + check + checkGap, rowC - ansInkH / 2 + ai.cap, innerW - check - checkGap, answerLineH, 'left', acc, c.text || '#ffffff', null, false);
                        ctx.restore();
                    }
                }
            },
        };
    }

    /**
     * The playful card (theme style card: 'pop'), after dragonscalegames.digital:
     * a white card with a thin lavender line standing on a lavender ledge, the
     * theme's logo (the dragon game piece) or else a gradient emoji tile on its
     * own ledge, a soft pink pill label with a sparkle, the text in the display
     * font with *highlights* in the site's shimmering pink-violet-orange
     * gradient, and a teal tick for the answer. Parts pop with the site's
     * little bounce and rise in like its scroll reveals. Colours: card,
     * cardText (the ink), accent (pink), primary (violet).
     */
    function layoutTriviaPop(ctx, tx, theme, u, w, local, logo) {
        const style = theme.style || {};
        const P = 52 * u;              // room on every side
        const G = 34 * u;              // between the header, the text and the answer
        const ledge = 10 * u;          // the card stands on it
        const tile = 92 * u, tileLedge = 7 * u;
        const emoji = String(style.emoji || '').trim();
        const label = String(tx.label === undefined ? (theme.triviaLabel || '') : (tx.label || '')).trim().toUpperCase();
        const labelPx = 26 * u;
        const labelFont = font(700, labelPx, theme.bodyFont);
        const li = ink(ctx, labelFont);
        const pillH = 54 * u;
        const innerW = w - P * 2;
        const mark = logo && logo.naturalWidth ? logo : null;
        let markH = 0, markW = 0;
        if (mark) {
            markH = 116 * u; // the studio's mascot, a little bigger than a plain logo
            markW = markH * mark.naturalWidth / mark.naturalHeight;
            if (markW > innerW * 0.4) {
                markH *= innerW * 0.4 / markW;
                markW = innerW * 0.4;
            }
        }
        const iconW = mark ? markW : emoji ? tile : 0;
        const iconH = mark ? markH : emoji ? tile + tileLedge : 0;
        const headH = Math.max(iconH, label ? pillH : 0);
        const lk = lineK(tx, 1.16);
        const bodyPx = 60 * u, lineH = bodyPx * 1.16 * lk;
        const bodyFont = font(400, bodyPx, theme.headingFont);
        const bi = ink(ctx, bodyFont);
        ctx.font = bodyFont;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const answer = String(tx.answer || '').trim();
        const answerPx = 52 * u, answerLineH = answerPx * 1.16 * lk, check = 58 * u, checkLedge = 5 * u, checkGap = 24 * u;
        const answerFont = font(400, answerPx, theme.headingFont);
        const ai = ink(ctx, answerFont);
        let answerLines = [];
        if (answer) {
            ctx.font = answerFont;
            answerLines = R.wrap(ctx, answer, innerW - check - checkGap);
        }
        const firstBase = P + (headH ? headH + G : 0) + bi.cap;
        const lastBase = firstBase + (lines.length - 1) * lineH;
        const barH = tx.bar === false ? 0 : 8 * u;
        // same room under the text as above the header (see the glass card)
        const baseH = lastBase + bi.desc * 0.35 + P + 4 * u + barH;
        const dividerY = lastBase + bi.desc + G * 0.75;
        const ansInkH = answer ? ai.cap + (answerLines.length - 1) * answerLineH : 0;
        const rowTop = dividerY + 3 * u + G * 0.75;
        const rowH = Math.max(check + checkLedge, ansInkH);
        const fullH = answer ? rowTop + rowH + P + barH : baseH;
        return {
            w, h: fullH + ledge, chars: charCount(lines),
            draw(ctx, x, y, c, style2, align, budget, logo2, life) {
                const inkC = c.cardText || '#1d1640';
                const pink = c.accent || '#ff4f86';
                const violet = c.primary || '#6f4dff';
                const orange = style.accent2 || '#ff8a1f';
                const teal = style.ok || '#16c9a8';
                const lineC = mix(violet, '#ffffff', 0.86);
                const ledgeC = mix(violet, '#ffffff', 0.8);
                const r = Math.min((theme.radius || 22) * 2.2 * u, 70 * u);
                const grow = R.ease.quint(answerIn(tx, local, 0.5));
                const cardH = baseH + (fullH - baseH) * grow;
                const opacity = style.cardOpacity === undefined ? 1 : clamp(Number(style.cardOpacity), 0.3, 1);
                const al = tx.align || 'left';
                const t = life ? life.local : 0;
                ctx.textBaseline = 'alphabetic';

                // the ledge under the card, with a soft violet shadow below it
                ctx.save();
                if (style.shadow !== false) {
                    ctx.shadowColor = 'rgba(43,26,110,.32)';
                    ctx.shadowBlur = 56 * u;
                    ctx.shadowOffsetY = 26 * u;
                }
                ctx.globalAlpha *= opacity;
                ctx.fillStyle = ledgeC;
                roundRect(ctx, x, y + ledge, w, cardH, r);
                ctx.fill();
                ctx.restore();
                // the card and its thin line
                ctx.save();
                ctx.globalAlpha *= opacity;
                ctx.fillStyle = c.card || '#ffffff';
                roundRect(ctx, x, y, w, cardH, r);
                ctx.fill();
                ctx.restore();
                ctx.save();
                ctx.lineWidth = 4 * u;
                ctx.strokeStyle = lineC;
                roundRect(ctx, x + 2 * u, y + 2 * u, w - 4 * u, cardH - 4 * u, Math.max(0, r - 2 * u));
                ctx.stroke();
                // the bar along the bottom fills while the card is on screen
                if (barH && life && life.len > 0) {
                    const prog = clamp(life.local / life.len, 0, 1);
                    if (prog > 0) {
                        roundRect(ctx, x, y, w, cardH, r);
                        ctx.clip();
                        const bar = ctx.createLinearGradient(x, 0, x + w, 0);
                        bar.addColorStop(0, pink);
                        bar.addColorStop(0.55, violet);
                        bar.addColorStop(1, orange);
                        ctx.fillStyle = bar;
                        ctx.fillRect(x, y + cardH - barH, w * prog, barH);
                    }
                }
                ctx.restore();

                // the header: the logo (or a gradient emoji tile), then the pill label
                const hy = y + P, hc = hy + headH / 2;
                let ex = x + P;
                if (mark || emoji) {
                    const fx = popFx(life, 0.16, 0);
                    if (fx.a > 0.002) {
                        ctx.save();
                        ctx.globalAlpha *= fx.a;
                        ctx.translate(x + P + iconW / 2, hc);
                        ctx.rotate(fx.rot * Math.PI / 180);
                        ctx.scale(fx.s, fx.s);
                        if (mark) {
                            ctx.drawImage(mark, -markW / 2, -markH / 2, markW, markH);
                        } else {
                            const ty = -(tile + tileLedge) / 2;
                            ctx.save();
                            ctx.shadowColor = hexA(pink, 0.55);
                            ctx.shadowBlur = 24 * u;
                            ctx.shadowOffsetY = 14 * u;
                            ctx.fillStyle = mix(violet, '#000000', 0.3);
                            roundRect(ctx, -tile / 2, ty + tileLedge, tile, tile, 28 * u);
                            ctx.fill();
                            ctx.restore();
                            const tg = ctx.createLinearGradient(-tile / 2, ty, tile / 2, ty + tile);
                            tg.addColorStop(0, pink);
                            tg.addColorStop(1, violet);
                            ctx.fillStyle = tg;
                            roundRect(ctx, -tile / 2, ty, tile, tile, 28 * u);
                            ctx.fill();
                            ctx.font = Math.round(tile * 0.5) + 'px ' + EMOJI_FONT;
                            ctx.textAlign = 'center';
                            ctx.textBaseline = 'middle';
                            ctx.fillStyle = '#ffffff';
                            ctx.fillText(emoji, 0, ty + tile / 2 + 3 * u);
                        }
                        ctx.restore();
                    }
                    ex += iconW + 24 * u;
                }
                let pillRight = ex;
                if (label) {
                    ctx.font = labelFont;
                    if ('letterSpacing' in ctx) ctx.letterSpacing = (labelPx * 0.1).toFixed(1) + 'px';
                    const tw = ctx.measureText(label).width;
                    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
                    const spark = 11 * u, padL = 20 * u, gap = 12 * u, padR = 22 * u;
                    const pw = padL + spark * 2 + gap + tw + padR;
                    pillRight = ex + pw;
                    const fx = popFx(life, 0.24, 0.03);
                    if (fx.a > 0.002) {
                        const pcx = ex + pw / 2;
                        ctx.save();
                        ctx.globalAlpha *= fx.a;
                        ctx.translate(pcx, hc);
                        ctx.scale(fx.s, fx.s);
                        ctx.translate(-pcx, -hc);
                        ctx.fillStyle = mix(pink, '#ffffff', 0.92);
                        roundRect(ctx, ex, hc - pillH / 2, pw, pillH, pillH / 2);
                        ctx.fill();
                        ctx.lineWidth = 3 * u;
                        ctx.strokeStyle = mix(pink, '#ffffff', 0.78);
                        roundRect(ctx, ex + 1.5 * u, hc - pillH / 2 + 1.5 * u, pw - 3 * u, pillH - 3 * u, pillH / 2 - 1.5 * u);
                        ctx.stroke();
                        const textC = shade(pink, 0.84);
                        ctx.fillStyle = textC;
                        sparkle(ctx, ex + padL + spark, hc, spark);
                        ctx.font = labelFont;
                        if ('letterSpacing' in ctx) ctx.letterSpacing = (labelPx * 0.1).toFixed(1) + 'px';
                        ctx.fillText(label, ex + padL + spark * 2 + gap, hc + li.cap / 2);
                        ctx.restore();
                    }
                }
                // a few little sparkles twinkling in the top right corner, when there is room
                if (headH && pillRight < x + w - P - 120 * u) {
                    const stars = [[-14, 6, 20, pink], [-58, 40, 13, violet], [-6, 58, 10, orange]];
                    stars.forEach(([dx, dy, size, col], i) => {
                        const fx = popFx(life, 0.36 + i * 0.08, 0.02 + i * 0.03);
                        if (fx.a <= 0.002) return;
                        const tw = 0.78 + 0.22 * Math.sin(t * 3.2 + i * 2.1);
                        ctx.save();
                        ctx.globalAlpha *= fx.a * (0.75 + 0.25 * tw);
                        ctx.fillStyle = col;
                        sparkle(ctx, x + w - P + dx * u, hy + dy * u, size * u * fx.s * tw);
                        ctx.restore();
                    });
                }

                // the words, line by line, highlights in the shimmering gradient
                const x0 = x + P, period = innerW;
                const off = ((t / 7) % 1) * period;
                const hl = ctx.createLinearGradient(x0 - off, 0, x0 - off + period * 2, 0);
                [[0, pink], [0.225, violet], [0.4, orange], [0.5, pink], [0.725, violet], [0.9, orange], [1, pink]].forEach(([at, col]) => hl.addColorStop(at, col));
                ctx.font = bodyFont;
                drawLines(ctx, lines, x0, y + firstBase, innerW, lineH, al, inkC, hl, budget, false, linesFx(life, 0.3, 0.08, lines.length, u, true));

                // the answer: a dashed line, a teal tick on its ledge that pops, the words rising in
                if (answer && grow > 0) {
                    const since = local - (Number(tx.revealAt) || 0);
                    const outAt = 0.1 + Math.min(0.3, 0.06 * lines.length);
                    withPart(ctx, riseFx(life, 0, 0.01, outAt, 0.32, u), () => {
                        ctx.save();
                        ctx.globalAlpha *= grow;
                        ctx.strokeStyle = lineC;
                        ctx.lineWidth = 3 * u;
                        ctx.lineCap = 'round';
                        ctx.setLineDash([2 * u, 12 * u]);
                        ctx.beginPath();
                        ctx.moveTo(x0, y + dividerY);
                        ctx.lineTo(x0 + innerW, y + dividerY);
                        ctx.stroke();
                        ctx.restore();
                    });
                    const rowC = y + rowTop + (check + checkLedge) / 2;
                    const pc = clamp((since - 0.12) / 0.6, 0, 1);
                    if (pc > 0) {
                        const bc = R.ease.back(pc);
                        const l = R.ease.inCubic(leaving(life, outAt, 0.32));
                        const s = Math.max(0.01, (0.4 + 0.6 * bc) * (1 - 0.5 * l));
                        const cy0 = -(check + checkLedge) / 2 + check / 2;
                        ctx.save();
                        ctx.globalAlpha *= clamp(bc, 0, 1) * (1 - l);
                        ctx.translate(x0 + check / 2, rowC);
                        ctx.scale(s, s);
                        ctx.fillStyle = shade(teal, 0.78);
                        ctx.beginPath();
                        ctx.arc(0, cy0 + checkLedge, check / 2, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.fillStyle = teal;
                        ctx.beginPath();
                        ctx.arc(0, cy0, check / 2, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.strokeStyle = '#ffffff';
                        ctx.lineWidth = 6.5 * u;
                        ctx.lineCap = 'round';
                        ctx.lineJoin = 'round';
                        ctx.beginPath();
                        ctx.moveTo(-check * 0.2, cy0);
                        ctx.lineTo(-check * 0.05, cy0 + check * 0.15);
                        ctx.lineTo(check * 0.22, cy0 - check * 0.14);
                        ctx.stroke();
                        ctx.restore();
                    }
                    const pt = R.ease.quint(clamp((since - 0.22) / 0.55, 0, 1));
                    if (pt > 0) {
                        const l = R.ease.inCubic(leaving(life, outAt + 0.04, 0.32));
                        ctx.save();
                        ctx.globalAlpha *= pt * (1 - l);
                        ctx.translate(0, 26 * u * (1 - pt) - 22 * u * l);
                        ctx.font = answerFont;
                        drawLines(ctx, answerLines, x0 + check + checkGap, rowC - checkLedge / 2 - ansInkH / 2 + ai.cap, innerW - check - checkGap, answerLineH, 'left', violet, hl, null, false);
                        ctx.restore();
                    }
                }
            },
        };
    }

    /**
     * The clean card (theme style card: 'pro'), after John Tugare's site: a
     * white card with a thin line and a soft shadow, the site's thin yellow
     * progress line along its top (filling while the card is on screen), the
     * theme's logo (the paper plane) flying in with a short dashed trail and
     * then floating, an eyebrow with a short dash in dark gold, the text in
     * the heading font with *highlights* in the site's yellow-to-orange
     * gradient, lines sliding up from behind a mask, and the answer beside a
     * pale yellow tile with a gold check. Motion eases like the site's
     * (ease-out-expo). Colours: primary (the yellow), accent (the orange),
     * card, cardText (the ink).
     */
    function layoutTriviaPro(ctx, tx, theme, u, w, local, logo) {
        const style = theme.style || {};
        const P = 52 * u;              // room on every side
        const G = 34 * u;              // between the header, the text and the answer
        const topBar = 6 * u;          // the progress line along the top
        const label = String(tx.label === undefined ? (theme.triviaLabel || '') : (tx.label || '')).trim().toUpperCase();
        const labelPx = 25 * u;
        const labelFont = font(800, labelPx, theme.bodyFont);
        const li = ink(ctx, labelFont);
        const innerW = w - P * 2;
        const mark = logo && logo.naturalWidth ? logo : null;
        let markH = 0, markW = 0;
        if (mark) {
            markH = 74 * u;
            markW = markH * mark.naturalWidth / mark.naturalHeight;
            if (markW > innerW * 0.3) {
                markH *= innerW * 0.3 / markW;
                markW = innerW * 0.3;
            }
        }
        const headH = mark ? markH : (label ? li.cap : 0);
        const lk = lineK(tx, 1.18);
        const bodyPx = 58 * u, lineH = bodyPx * 1.18 * lk;
        const bodyFont = font(800, bodyPx, theme.headingFont);
        const bi = ink(ctx, bodyFont);
        ctx.font = bodyFont;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const answer = String(tx.answer || '').trim();
        const answerPx = 50 * u, answerLineH = answerPx * 1.18 * lk, tile = 64 * u, tileGap = 24 * u;
        const answerFont = font(800, answerPx, theme.headingFont);
        const ai = ink(ctx, answerFont);
        let answerLines = [];
        if (answer) {
            ctx.font = answerFont;
            answerLines = R.wrap(ctx, answer, innerW - tile - tileGap);
        }
        const firstBase = P + (headH ? headH + G : 0) + bi.cap;
        const lastBase = firstBase + (lines.length - 1) * lineH;
        // the same room under the text as above the header (see the glass card)
        const baseH = lastBase + bi.desc * 0.35 + P + 4 * u;
        const dividerY = lastBase + bi.desc + G * 0.75;
        const ansInkH = answer ? ai.cap + (answerLines.length - 1) * answerLineH : 0;
        const rowTop = dividerY + 2 * u + G * 0.75;
        const rowH = Math.max(tile, ansInkH);
        const fullH = answer ? rowTop + rowH + P : baseH;
        return {
            w, h: fullH, chars: charCount(lines),
            draw(ctx, x, y, c, style2, align, budget, logo2, life) {
                const inkC = c.cardText || '#141629';
                const sun = c.primary || '#f1c40f';
                const orange = c.accent || '#f7871d';
                const gold = shade(sun, 0.56);                 // the eyebrow's dark gold
                const lineC = mix(inkC, '#ffffff', 0.88);
                const g0 = mix(sun, orange, 0.45), g1 = orange, g2 = mix(orange, '#d9381e', 0.5);
                const r = Math.min((theme.radius || 16) * 2.2 * u, 60 * u);
                const grow = R.ease.quint(answerIn(tx, local, 0.5));
                const cardH = baseH + (fullH - baseH) * grow;
                const opacity = style.cardOpacity === undefined ? 1 : clamp(Number(style.cardOpacity), 0.3, 1);
                const al = tx.align || 'left';
                const t = life ? life.local : 0;
                const ease = R.ease.expo;
                ctx.textBaseline = 'alphabetic';

                // the card, its soft shadow and thin line
                ctx.save();
                if (style.shadow !== false) {
                    ctx.shadowColor = 'rgba(20,22,41,.26)';
                    ctx.shadowBlur = 60 * u;
                    ctx.shadowOffsetY = 26 * u;
                }
                ctx.globalAlpha *= opacity;
                ctx.fillStyle = c.card || '#ffffff';
                roundRect(ctx, x, y, w, cardH, r);
                ctx.fill();
                ctx.restore();
                ctx.save();
                ctx.lineWidth = 2.5 * u;
                ctx.strokeStyle = lineC;
                roundRect(ctx, x + 1.25 * u, y + 1.25 * u, w - 2.5 * u, cardH - 2.5 * u, Math.max(0, r - 1.25 * u));
                ctx.stroke();
                // the progress line along the top fills while the card is on screen
                if (tx.bar !== false && life && life.len > 0) {
                    const prog = clamp(life.local / life.len, 0, 1);
                    if (prog > 0) {
                        roundRect(ctx, x, y, w, cardH, r);
                        ctx.clip();
                        ctx.fillStyle = sun;
                        ctx.fillRect(x, y, w * prog, topBar);
                    }
                }
                ctx.restore();

                // the header: the paper plane flies in (with its dashed trail), then the eyebrow
                const hy = y + P, hc = hy + headH / 2;
                let ex = x + P;
                if (mark) {
                    const pin = ease(stagger(life, 0.12, 0.8));
                    const pout = R.ease.inCubic(leaving(life, 0, 0.4));
                    // a gentle float once it has landed (the site's plane-float)
                    const fl = (1 - Math.cos((t / 4) * Math.PI * 2)) / 2 * (1 - pout);
                    const mx = x + P + markW / 2, my = hc;
                    // the trail: three dashes behind it, drawn in after it lands
                    const trail = clamp(stagger(life, 0.45, 0.6) * (1 - pout * 1.6), 0, 1);
                    if (trail > 0) {
                        ctx.save();
                        ctx.globalAlpha *= trail;
                        ctx.strokeStyle = mix(sun, '#7cc04a', 0.55);
                        ctx.lineWidth = 3.5 * u;
                        ctx.lineCap = 'round';
                        ctx.setLineDash([9 * u, 9 * u]);
                        ctx.lineDashOffset = (1 - trail) * 60 * u;
                        ctx.beginPath();
                        const sx = x + P + markW * 0.12, sy = hc + markH * 0.42;
                        ctx.moveTo(sx, sy);
                        ctx.quadraticCurveTo(sx - 14 * u, sy + 8 * u, sx - 26 * u, sy + 28 * u);
                        ctx.stroke();
                        ctx.restore();
                    }
                    const a = pin * (1 - pout);
                    if (a > 0.002) {
                        ctx.save();
                        ctx.globalAlpha *= a;
                        ctx.translate(mx + (-0.45 * (1 - pin) + 0.6 * pout + 0.03 * fl) * markW, my + (0.45 * (1 - pin) - 0.6 * pout - 0.06 * fl) * markH);
                        ctx.rotate(((-12 * (1 - pin)) + 14 * pout - 3 * fl) * Math.PI / 180);
                        const sc = (0.7 + 0.3 * pin) * (1 - 0.3 * pout);
                        ctx.scale(sc, sc);
                        ctx.drawImage(mark, -markW / 2, -markH / 2, markW, markH);
                        ctx.restore();
                    }
                    ex += markW + 26 * u;
                }
                if (label) {
                    const by = headH > li.cap ? hc + li.cap / 2 : hy + li.cap;
                    // the dash grows in, then the words rise in
                    const dIn = ease(stagger(life, 0.22, 0.6));
                    const dOut = R.ease.inCubic(leaving(life, 0.04, 0.3));
                    const dash = 24 * u * dIn * (1 - dOut);
                    if (dash > 0.5) {
                        ctx.save();
                        ctx.fillStyle = gold;
                        roundRect(ctx, ex, by - li.cap / 2 - 1.5 * u, dash, 3 * u, 1.5 * u);
                        ctx.fill();
                        ctx.restore();
                    }
                    const fx = (() => {
                        const e = ease(stagger(life, 0.3, 0.7));
                        const l = R.ease.inCubic(leaving(life, 0.06, 0.3));
                        return e >= 1 && l <= 0 ? null : { a: e * (1 - l), dy: 14 * u * (1 - e) + 10 * u * l };
                    })();
                    withPart(ctx, fx, () => {
                        ctx.font = labelFont;
                        if ('letterSpacing' in ctx) ctx.letterSpacing = (labelPx * 0.16).toFixed(1) + 'px';
                        ctx.fillStyle = gold;
                        ctx.fillText(label, ex + 24 * u + 14 * u, by);
                        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
                    });
                }

                // the words: each line slides up from behind its own mask (the site's headline reveal)
                const grad = (from, to) => {
                    const gr = ctx.createLinearGradient(from, 0, Math.max(from + 1, to), 0);
                    gr.addColorStop(0, g0);
                    gr.addColorStop(0.55, g1);
                    gr.addColorStop(1, g2);
                    return gr;
                };
                const x0 = x + P;
                const step = Math.min(0.06, 0.28 / Math.max(1, lines.length));
                const masked = (first, h, cap, desc, inFrom, outFrom) => (li2) => {
                    if (!life || (!life.k && !life.kOut)) return null;
                    const e = ease(stagger(life, inFrom + 0.08 * li2, 0.7));
                    const l = R.ease.inCubic(leaving(life, outFrom + step * li2, 0.3));
                    if (e >= 1 && l <= 0) return null;
                    const base = y + first + li2 * h;
                    const top = base - cap - (h - cap - desc) / 2 - 2 * u;
                    return { a: Math.min(1, e * 1.4) * (1 - l), dy: (1 - e) * h * 0.9 + l * h * 0.9, clip: [x0 - 8 * u, top, innerW + 16 * u, h + 4 * u] };
                };
                ctx.font = bodyFont;
                drawLines(ctx, lines, x0, y + firstBase, innerW, lineH, al, inkC, grad, budget, false, masked(firstBase, lineH, bi.cap, bi.desc, 0.3, 0.1));

                // the answer: a thin line, a pale yellow tile with a gold check, the words sliding up
                if (answer && grow > 0) {
                    const since = local - (Number(tx.revealAt) || 0);
                    const outAt = 0.12 + Math.min(0.3, step * lines.length);
                    withPart(ctx, partFx(life, 0, 0.01, outAt, 0.32, u), () => {
                        ctx.save();
                        ctx.globalAlpha *= grow;
                        ctx.fillStyle = lineC;
                        ctx.fillRect(x0, y + dividerY, innerW, 2 * u);
                        ctx.restore();
                    });
                    const rowC = y + rowTop + rowH / 2;
                    const pc = ease(clamp((since - 0.1) / 0.7, 0, 1));
                    const l = R.ease.inCubic(leaving(life, outAt, 0.32));
                    if (pc > 0 && l < 1) {
                        // the site's chip-in: up 14 and from 85% size
                        ctx.save();
                        ctx.globalAlpha *= pc * (1 - l);
                        ctx.translate(x0 + tile / 2, rowC + 14 * u * (1 - pc) + 10 * u * l);
                        const sc = 0.85 + 0.15 * pc;
                        ctx.scale(sc, sc);
                        ctx.fillStyle = mix(sun, '#ffffff', 0.84);
                        roundRect(ctx, -tile / 2, -tile / 2, tile, tile, 16 * u);
                        ctx.fill();
                        ctx.lineWidth = 2.5 * u;
                        ctx.strokeStyle = mix(sun, '#ffffff', 0.5);
                        roundRect(ctx, -tile / 2 + 1.25 * u, -tile / 2 + 1.25 * u, tile - 2.5 * u, tile - 2.5 * u, 15 * u);
                        ctx.stroke();
                        ctx.strokeStyle = gold;
                        ctx.lineWidth = 5.5 * u;
                        ctx.lineCap = 'round';
                        ctx.lineJoin = 'round';
                        ctx.beginPath();
                        ctx.moveTo(-tile * 0.17, 0);
                        ctx.lineTo(-tile * 0.04, tile * 0.13);
                        ctx.lineTo(tile * 0.19, -tile * 0.12);
                        ctx.stroke();
                        ctx.restore();
                    }
                    const pt = ease(clamp((since - 0.2) / 0.7, 0, 1));
                    if (pt > 0) {
                        const lt = R.ease.inCubic(leaving(life, outAt + 0.04, 0.32));
                        const ax = x0 + tile + tileGap;
                        const first = rowC - ansInkH / 2 + ai.cap - y;
                        ctx.save();
                        ctx.globalAlpha *= (1 - lt);
                        ctx.beginPath();
                        ctx.rect(ax - 8 * u, y + rowTop - 10 * u, innerW, rowH + 20 * u);
                        ctx.clip();
                        ctx.translate(0, (1 - pt) * answerLineH + lt * 12 * u);
                        ctx.font = answerFont;
                        drawLines(ctx, answerLines, ax, y + first, innerW - tile - tileGap, answerLineH, 'left', inkC, grad, null, false);
                        ctx.restore();
                    }
                }
            },
        };
    }

    /**
     * The game card (theme style card: 'arcade'), after Salpakan Tactics!'s
     * own look (its logo and in-game screens): a white sticker card with a
     * thick navy outline, a navy block shadow under it like the game's 3D
     * buttons and a cream sticker edge; the theme's logo (the shield and star)
     * stamping in, then a pink ribbon label with folded tails like the logo's
     * "TACTICS!"; outlined sparkles; the text in the display font with
     * *highlights* in gold letters outlined in navy like the logo's letters;
     * the answer on a yellow clash banner with a teal check badge; and a
     * chunky game progress bar. Everything pops with a cartoon bounce.
     * Colours: stroke (the navy outlines), card, cardText, label/labelText
     * (the ribbon), accent (the gold), primary (the blue).
     */
    function layoutTriviaArcade(ctx, tx, theme, u, w, local, logo) {
        const style = theme.style || {};
        const P = 52 * u;              // room on every side
        const G = 34 * u;
        const edge = 8 * u;            // the cream sticker edge
        const drop = 10 * u;           // the navy block under the card
        const outline = 6 * u;
        const label = String(tx.label === undefined ? (theme.triviaLabel || '') : (tx.label || '')).trim().toUpperCase();
        const ribbonPx = 34 * u;
        const ribbonFont = font(400, ribbonPx, theme.headingFont);
        const ri = ink(ctx, ribbonFont);
        const bandH = 68 * u;
        const innerW = w - P * 2;
        const emoji = String(style.emoji || '').trim();
        const mark = logo && logo.naturalWidth ? logo : null;
        let markH = 0, markW = 0;
        if (mark) {
            markH = 122 * u;
            markW = markH * mark.naturalWidth / mark.naturalHeight;
            if (markW > innerW * 0.3) {
                markH *= innerW * 0.3 / markW;
                markW = innerW * 0.3;
            }
        }
        const tile = 100 * u;
        const iconW = mark ? markW : emoji ? tile : 0;
        const iconH = mark ? markH : emoji ? tile : 0;
        const headH = Math.max(iconH, label ? bandH + 16 * u : 0);
        const lk = lineK(tx, 1.14);
        const bodyPx = 62 * u, lineH = bodyPx * 1.14 * lk;
        const bodyFont = font(400, bodyPx, theme.headingFont);
        const bi = ink(ctx, bodyFont);
        ctx.font = bodyFont;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const answer = String(tx.answer || '').trim();
        const answerPx = 52 * u, answerLineH = answerPx * 1.12 * lk, badge = 58 * u, badgeGap = 22 * u, bandPadX = 30 * u, bandPadY = 22 * u;
        const answerFont = font(400, answerPx, theme.headingFont);
        const ai = ink(ctx, answerFont);
        let answerLines = [];
        if (answer) {
            ctx.font = answerFont;
            answerLines = R.wrap(ctx, answer, innerW - bandPadX * 2 - badge - badgeGap);
        }
        const firstBase = P + (headH ? headH + G : 0) + bi.cap;
        const lastBase = firstBase + (lines.length - 1) * lineH;
        const track = tx.bar === false ? 0 : 20 * u;
        const textEnd = lastBase + bi.desc * 0.35;
        // under the text: the progress bar (if any), then the same room as at the top
        const tail = track ? G * 0.9 + track + P * 0.72 : P + 4 * u;
        const baseH = textEnd + tail;
        const ansInkH = answer ? ai.cap + (answerLines.length - 1) * answerLineH : 0;
        const bannerH = Math.max(badge, ansInkH) + bandPadY * 2;
        const bannerTop = lastBase + bi.desc + G * 0.8;
        const fullH = answer ? bannerTop + bannerH + tail - 4 * u : baseH;
        return {
            w, h: fullH + drop, chars: charCount(lines),
            draw(ctx, x, y, c, style2, align, budget, logo2, life) {
                const navy = c.stroke || '#1c1832';
                const inkC = c.cardText || navy;
                const gold = c.accent || '#ffbe1a';
                const pink = c.label || '#fe5a94';
                const blue = c.primary || '#3c77e5';
                const teal = style.ok || '#27c890';
                const cream = mix(gold, '#ffffff', 0.86);
                const r = Math.min((theme.radius || 18) * 2.2 * u, 64 * u);
                const grow = R.ease.quint(answerIn(tx, local, 0.5));
                const cardH = baseH + (fullH - baseH) * grow;
                const al = tx.align || 'left';
                const t = life ? life.local : 0;
                const back = R.ease.back;
                ctx.textBaseline = 'alphabetic';
                ctx.lineJoin = 'round';

                // the sticker: cream edge, navy block underneath, the card with its outline
                ctx.save();
                if (style.shadow !== false) {
                    ctx.shadowColor = 'rgba(28,24,50,.35)';
                    ctx.shadowBlur = 40 * u;
                    ctx.shadowOffsetY = 20 * u;
                }
                ctx.fillStyle = cream;
                roundRect(ctx, x - edge, y - edge, w + edge * 2, cardH + drop + edge * 2, r + edge);
                ctx.fill();
                ctx.restore();
                ctx.fillStyle = navy;
                roundRect(ctx, x, y + drop, w, cardH, r);
                ctx.fill();
                ctx.fillStyle = c.card || '#ffffff';
                roundRect(ctx, x, y, w, cardH, r);
                ctx.fill();
                ctx.lineWidth = outline;
                ctx.strokeStyle = navy;
                roundRect(ctx, x + outline / 2, y + outline / 2, w - outline, cardH - outline, Math.max(0, r - outline / 2));
                ctx.stroke();

                // the header: the shield stamps in, then the ribbon unfurls
                const hy = y + P, hc = hy + headH / 2;
                let ex = x + P;
                if (mark || emoji) {
                    const pe = stagger(life, 0.14, 0.6);
                    const l = R.ease.inCubic(leaving(life, 0, 0.32));
                    const a = clamp(pe * 3, 0, 1) * (1 - l);
                    if (a > 0.002) {
                        // a stamp: from big and tilted, landing with a little bounce
                        const s = (1 + 0.8 * (1 - back(pe))) * (1 - 0.6 * l);
                        ctx.save();
                        ctx.globalAlpha *= a;
                        ctx.translate(x + P + iconW / 2, hc);
                        ctx.rotate(((-14 * (1 - back(pe))) + 25 * l) * Math.PI / 180);
                        ctx.scale(Math.max(0.01, s), Math.max(0.01, s));
                        if (mark) {
                            ctx.drawImage(mark, -markW / 2, -markH / 2, markW, markH);
                        } else {
                            ctx.fillStyle = navy;
                            roundRect(ctx, -tile / 2, -tile / 2 + 6 * u, tile, tile, 26 * u);
                            ctx.fill();
                            ctx.fillStyle = blue;
                            roundRect(ctx, -tile / 2, -tile / 2, tile, tile, 26 * u);
                            ctx.fill();
                            ctx.lineWidth = 5 * u;
                            ctx.strokeStyle = navy;
                            ctx.stroke();
                            ctx.font = Math.round(tile * 0.5) + 'px ' + EMOJI_FONT;
                            ctx.textAlign = 'center';
                            ctx.textBaseline = 'middle';
                            ctx.fillStyle = '#ffffff';
                            ctx.fillText(emoji, 0, 3 * u);
                        }
                        ctx.restore();
                    }
                    ex += iconW + 30 * u;
                }
                let ribbonRight = ex;
                if (label) {
                    ctx.font = ribbonFont;
                    if ('letterSpacing' in ctx) ctx.letterSpacing = (ribbonPx * 0.04).toFixed(1) + 'px';
                    const tw = ctx.measureText(label).width;
                    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
                    const tailW = 30 * u, tailH = bandH * 0.78, tailDrop = 14 * u;
                    const bx = ex + tailW * 0.7, bw = tw + 2 * 30 * u, by = hc - bandH / 2;
                    ribbonRight = bx + bw + tailW * 0.7;
                    const pr = stagger(life, 0.28, 0.6);
                    const l = R.ease.inCubic(leaving(life, 0.03, 0.3));
                    const sx = Math.max(0.001, back(pr) * (1 - l));
                    if (pr > 0 && l < 1) {
                        ctx.save();
                        ctx.globalAlpha *= clamp(pr * 3, 0, 1) * (1 - l);
                        // unfurls from its left end
                        ctx.translate(ex, hc);
                        ctx.scale(sx, 1);
                        ctx.translate(-ex, -hc);
                        const darkPink = shade(pink, 0.72);
                        ctx.lineWidth = 5 * u;
                        ctx.strokeStyle = navy;
                        // the folded tails behind the band, notched at their ends
                        const tailY = by + tailDrop;
                        [[bx - tailW * 0.7, 1], [bx + bw + tailW * 0.7, -1]].forEach(([tx0, dir]) => {
                            ctx.beginPath();
                            ctx.moveTo(tx0, tailY);
                            ctx.lineTo(tx0 + dir * tailW * 1.3, tailY);
                            ctx.lineTo(tx0 + dir * tailW * 1.3, tailY + tailH);
                            ctx.lineTo(tx0, tailY + tailH);
                            ctx.lineTo(tx0 + dir * tailW * 0.45, tailY + tailH / 2);
                            ctx.closePath();
                            ctx.fillStyle = darkPink;
                            ctx.fill();
                            ctx.stroke();
                        });
                        // the band
                        const gb = ctx.createLinearGradient(0, by, 0, by + bandH);
                        gb.addColorStop(0, mix(pink, '#ffffff', 0.18));
                        gb.addColorStop(1, shade(pink, 0.9));
                        ctx.fillStyle = gb;
                        roundRect(ctx, bx, by, bw, bandH, 10 * u);
                        ctx.fill();
                        ctx.stroke();
                        // a glossy line along its top
                        ctx.fillStyle = 'rgba(255,255,255,.35)';
                        roundRect(ctx, bx + 12 * u, by + 8 * u, bw - 24 * u, 5 * u, 2.5 * u);
                        ctx.fill();
                        // white letters outlined in navy
                        ctx.font = ribbonFont;
                        if ('letterSpacing' in ctx) ctx.letterSpacing = (ribbonPx * 0.04).toFixed(1) + 'px';
                        const tyb = hc + ri.cap / 2;
                        ctx.lineWidth = 6 * u;
                        ctx.strokeText(label, bx + 30 * u, tyb);
                        ctx.fillStyle = c.labelText || '#ffffff';
                        ctx.fillText(label, bx + 30 * u, tyb);
                        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
                        ctx.restore();
                    }
                }
                // outlined sparkles, like the logo's
                if (headH) {
                    const spots = [[x + P + iconW + 6 * u, hy - 4 * u, 13, teal], [x + P - 14 * u, hy + headH * 0.62, 10, pink]];
                    if (ribbonRight < x + w - P - 70 * u) spots.push([x + w - P - 26 * u, hy + 10 * u, 18, gold], [x + w - P - 64 * u, hy + 52 * u, 11, teal]);
                    spots.forEach(([sx, sy, size, col], i) => {
                        const fx = popFx(life, 0.34 + i * 0.07, 0.02 + i * 0.03);
                        if (fx.a <= 0.002) return;
                        const tw = 0.82 + 0.18 * Math.sin(t * 3 + i * 1.9);
                        const rr = size * u * fx.s * tw;
                        ctx.save();
                        ctx.globalAlpha *= fx.a;
                        ctx.fillStyle = navy;
                        sparkle(ctx, sx, sy, rr + 4 * u);
                        ctx.fillStyle = col;
                        sparkle(ctx, sx, sy, rr);
                        ctx.restore();
                    });
                }

                // the words: each line pops up, highlights in gold outlined in navy
                const goldFill = (from, to, base) => {
                    const gr = ctx.createLinearGradient(0, base - bi.cap, 0, base);
                    gr.addColorStop(0, mix(gold, '#fff3a0', 0.45));
                    gr.addColorStop(0.55, gold);
                    gr.addColorStop(1, mix(gold, '#f08c00', 0.5));
                    return gr;
                };
                const step = Math.min(0.05, 0.25 / Math.max(1, lines.length));
                const popLines = (li2) => {
                    if (!life || (!life.k && !life.kOut)) return null;
                    const e = stagger(life, 0.32 + 0.08 * li2, 0.55);
                    const l = R.ease.inCubic(leaving(life, 0.08 + step * li2, 0.28));
                    if (e >= 1 && l <= 0) return null;
                    const b = back(e);
                    return { a: clamp(e * 2.5, 0, 1) * (1 - l), dy: 30 * u * (1 - b) + 34 * u * l };
                };
                ctx.font = bodyFont;
                drawLines(ctx, lines, x + P, y + firstBase, innerW, lineH, al, inkC, goldFill, budget, false, popLines, { c: navy, w: 7 * u });

                // the answer: a yellow clash banner slams in, a teal check badge pops
                if (answer && grow > 0) {
                    const since = local - (Number(tx.revealAt) || 0);
                    const outAt = 0.1 + Math.min(0.3, step * lines.length);
                    const l = R.ease.inCubic(leaving(life, outAt, 0.32));
                    const ps = clamp(since / 0.5, 0, 1);
                    const by = y + bannerTop, bx = x + P - 10 * u, bw = innerW + 20 * u;
                    const skew = 14 * u;
                    if (ps > 0 && l < 1) {
                        ctx.save();
                        ctx.globalAlpha *= clamp(ps * 3, 0, 1) * (1 - l);
                        ctx.translate(bx, by + bannerH / 2);
                        ctx.scale(Math.max(0.001, back(ps)) * (1 - 0.4 * l), 1);
                        ctx.translate(-bx, -(by + bannerH / 2));
                        const band = (dy) => {
                            ctx.beginPath();
                            ctx.moveTo(bx + skew, by + dy);
                            ctx.lineTo(bx + bw, by + dy);
                            ctx.lineTo(bx + bw - skew, by + bannerH + dy);
                            ctx.lineTo(bx, by + bannerH + dy);
                            ctx.closePath();
                        };
                        ctx.fillStyle = navy;
                        band(7 * u);
                        ctx.fill();
                        const gy = ctx.createLinearGradient(0, by, 0, by + bannerH);
                        gy.addColorStop(0, mix(gold, '#fff3a0', 0.4));
                        gy.addColorStop(1, mix(gold, '#f5a000', 0.35));
                        ctx.fillStyle = gy;
                        band(0);
                        ctx.fill();
                        ctx.lineWidth = 5 * u;
                        ctx.strokeStyle = navy;
                        ctx.stroke();
                        ctx.restore();
                    }
                    const rowC = by + bannerH / 2;
                    const pc = clamp((since - 0.18) / 0.55, 0, 1);
                    if (pc > 0 && l < 1) {
                        const s = Math.max(0.01, (0.3 + 0.7 * back(pc)) * (1 - 0.5 * l));
                        const cx0 = x + P + bandPadX - 10 * u + badge / 2;
                        ctx.save();
                        ctx.globalAlpha *= clamp(pc * 3, 0, 1) * (1 - l);
                        ctx.translate(cx0, rowC);
                        ctx.scale(s, s);
                        ctx.fillStyle = navy;
                        ctx.beginPath();
                        ctx.arc(0, 4 * u, badge / 2 + 2 * u, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.fillStyle = teal;
                        ctx.beginPath();
                        ctx.arc(0, 0, badge / 2 - 1 * u, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.lineWidth = 4.5 * u;
                        ctx.strokeStyle = navy;
                        ctx.stroke();
                        ctx.strokeStyle = '#ffffff';
                        ctx.lineWidth = 6.5 * u;
                        ctx.lineCap = 'round';
                        ctx.beginPath();
                        ctx.moveTo(-badge * 0.2, 0);
                        ctx.lineTo(-badge * 0.05, badge * 0.15);
                        ctx.lineTo(badge * 0.22, -badge * 0.14);
                        ctx.stroke();
                        ctx.restore();
                    }
                    const pt = clamp((since - 0.26) / 0.5, 0, 1);
                    if (pt > 0 && l < 1) {
                        const ax = x + P + bandPadX - 10 * u + badge + badgeGap;
                        ctx.save();
                        ctx.globalAlpha *= clamp(pt * 2.5, 0, 1) * (1 - l);
                        ctx.translate(0, 20 * u * (1 - back(pt)));
                        ctx.font = answerFont;
                        drawLines(ctx, answerLines, ax, rowC - ansInkH / 2 + ai.cap, innerW - bandPadX * 2 - badge - badgeGap, answerLineH, 'left', inkC, '#ffffff', null, false, null, { c: navy, w: 6 * u });
                        ctx.restore();
                    }
                }

                // the game progress bar: a chunky outlined track filling with gold
                if (track && life && life.len > 0) {
                    const prog = clamp(life.local / life.len, 0, 1);
                    const tyy = y + cardH - P * 0.72 - track;
                    const tx0 = x + P, tw0 = innerW;
                    ctx.save();
                    ctx.fillStyle = mix(navy, '#ffffff', 0.9);
                    roundRect(ctx, tx0, tyy, tw0, track, track / 2);
                    ctx.fill();
                    if (prog > 0) {
                        const fw = Math.max(track, tw0 * prog);
                        const gf = ctx.createLinearGradient(0, tyy, 0, tyy + track);
                        gf.addColorStop(0, mix(gold, '#fff3a0', 0.45));
                        gf.addColorStop(1, mix(gold, '#f5a000', 0.4));
                        ctx.fillStyle = gf;
                        roundRect(ctx, tx0, tyy, fw, track, track / 2);
                        ctx.fill();
                        ctx.fillStyle = 'rgba(255,255,255,.5)';
                        roundRect(ctx, tx0 + 6 * u, tyy + 4 * u, Math.max(0, fw - 12 * u), 4 * u, 2 * u);
                        ctx.fill();
                    }
                    ctx.lineWidth = 4 * u;
                    ctx.strokeStyle = navy;
                    roundRect(ctx, tx0, tyy, tw0, track, track / 2);
                    ctx.stroke();
                    ctx.restore();
                }
            },
        };
    }

    function layoutTitle(ctx, tx, theme, u, w) {
        const px = 100 * u;
        const lineH = px * 1.08 * lineK(tx, 1.08);
        ctx.font = font(900, px, theme.headingFont);
        const lines = R.wrap(ctx, tx.body || 'Big title', w);
        const label = String(tx.label || '').trim();
        const labelPx = 40 * u;
        const labelH = label ? labelPx * 1.6 : 0;
        const h = labelH + lines.length * lineH;
        return {
            w, h, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                if (label) {
                    ctx.save();
                    ctx.globalAlpha *= boxAlpha();
                    ctx.font = font(800, labelPx, theme.headingFont);
                    const lw = ctx.measureText(label).width + 36 * u;
                    const lx = align === 'left' ? x : align === 'right' ? x + w - lw : x + (w - lw) / 2;
                    ctx.fillStyle = c.accent;
                    roundRect(ctx, lx, y, lw, labelPx * 1.35, 10 * u);
                    ctx.fill();
                    ctx.fillStyle = c.labelText && c.label === c.accent ? c.labelText : '#111111';
                    ctx.fillText(label, lx + 18 * u, y + labelPx * 0.2);
                    ctx.restore();
                }
                ctx.font = font(900, px, theme.headingFont);
                ctx.lineJoin = 'round';
                ctx.lineWidth = 14 * u;
                ctx.strokeStyle = c.stroke;
                shadowOn(ctx, style, u);
                drawLines(ctx, lines, x, y + labelH, w, lineH, align, c.text, c.accent, budget, true);
            },
        };
    }

    function layoutLower(ctx, tx, theme, u, w) {
        const namePx = 50 * u, subPx = 36 * u;
        ctx.font = font(800, namePx, theme.headingFont);
        const nameLines = R.wrap(ctx, tx.label || 'Name Here', w - 80 * u);
        ctx.font = font(600, subPx, theme.bodyFont);
        const subLines = String(tx.body || '').trim() ? R.wrap(ctx, tx.body, w - 80 * u) : [];
        const lk = lineK(tx, 1.2), nameLH = namePx * 1.2 * lk, subLH = subPx * 1.25 * lk;
        const nameH = nameLines.length * nameLH + 34 * u;
        const subH = subLines.length ? subLines.length * subLH + 26 * u : 0;
        return {
            w, h: nameH + subH, chars: charCount(nameLines) + charCount(subLines),
            draw(ctx, x, y, c, style, align, budget) {
                const ba = boxAlpha();
                ctx.save();
                ctx.globalAlpha *= ba;
                shadowOn(ctx, style, u);
                ctx.fillStyle = c.primary;
                roundRect(ctx, x, y, w, nameH, 12 * u);
                ctx.fill();
                ctx.restore();
                ctx.save();
                ctx.globalAlpha *= ba;
                ctx.fillStyle = c.accent;
                ctx.fillRect(x, y, 16 * u, nameH + subH);
                ctx.restore();
                ctx.font = font(800, namePx, theme.headingFont);
                drawLines(ctx, nameLines, x + 44 * u, y + 17 * u, w - 80 * u, nameLH, align, c.text, c.accent, budget, false);
                if (subLines.length) {
                    ctx.save();
                    ctx.globalAlpha *= 0.96 * ba;
                    ctx.fillStyle = c.card;
                    roundRect(ctx, x + 16 * u, y + nameH, w - 16 * u, subH, 10 * u);
                    ctx.fill();
                    ctx.restore();
                    ctx.font = font(600, subPx, theme.bodyFont);
                    drawLines(ctx, subLines, x + 44 * u, y + nameH + 13 * u, w - 80 * u, subLH, align, c.cardText, c.primary, budget === null ? null : Math.max(0, budget - charCount(nameLines)), false);
                }
            },
        };
    }

    function layoutBubble(ctx, tx, theme, u, w) {
        const px = 52 * u, pad = 40 * u, lineH = px * 1.28 * lineK(tx, 1.28), tail = 46 * u;
        ctx.font = font(700, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Hello!', w - pad * 2);
        const bodyH = lines.length * lineH + pad * 2;
        return {
            w, h: bodyH + tail, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                const r = Math.max(30 * u, (theme.radius || 24) * u * 1.4);
                ctx.save();
                ctx.globalAlpha *= boxAlpha();
                shadowOn(ctx, style, u);
                ctx.fillStyle = c.card;
                roundRect(ctx, x, y, w, bodyH, r);
                ctx.fill();
                ctx.beginPath();
                ctx.moveTo(x + w * 0.18, y + bodyH - 2 * u);
                ctx.lineTo(x + w * 0.12, y + bodyH + tail);
                ctx.lineTo(x + w * 0.32, y + bodyH - 2 * u);
                ctx.closePath();
                ctx.fill();
                ctx.restore();
                ctx.font = font(700, px, theme.bodyFont);
                drawLines(ctx, lines, x + pad, y + pad, w - pad * 2, lineH, align, c.cardText, c.primary, budget, false);
            },
        };
    }

    function layoutCaption(ctx, tx, theme, u, w) {
        const px = 58 * u, lineH = px * 1.45 * lineK(tx, 1.45);
        ctx.font = font(800, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Caption text', w - 40 * u);
        return {
            w, h: lines.length * lineH, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                ctx.font = font(800, px, theme.bodyFont);
                ctx.save();
                ctx.globalAlpha *= boxAlpha();
                for (let i = 0; i < lines.length; i++) {
                    const lw = lines[i].width + 40 * u;
                    const lx = align === 'left' ? x : align === 'right' ? x + w - lw : x + (w - lw) / 2;
                    ctx.fillStyle = hexA(c.stroke, 0.72);
                    roundRect(ctx, lx, y + i * lineH, lw, lineH - 8 * u, 14 * u);
                    ctx.fill();
                }
                ctx.restore();
                drawLines(ctx, lines, x + 20 * u, y + (lineH - px) / 2 - 4 * u, w - 40 * u, lineH, align, '#ffffff', c.accent, budget, false);
            },
        };
    }

    function layoutPlain(ctx, tx, theme, u, w) {
        const px = 68 * u, lineH = px * 1.2 * lineK(tx, 1.2);
        ctx.font = font(800, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Text', w);
        return {
            w, h: lines.length * lineH, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                ctx.font = font(800, px, theme.bodyFont);
                ctx.shadowColor = 'rgba(0,0,0,.55)';
                ctx.shadowBlur = 18 * u;
                ctx.shadowOffsetY = 4 * u;
                drawLines(ctx, lines, x, y, w, lineH, align, c.text, c.accent, budget, false);
                shadowOff(ctx);
            },
        };
    }

    /**
     * A text styled freely (the video editor): tx.font, weight, italic, upper,
     * color, hl (the *highlight*), bg + bgA (behind the whole text, or each line
     * with bgMode 'lines'), radius, pad, stroke + strokeW, fxShadow
     * ('none' | 'soft' | 'hard' | 'glow') + shadowColor, ls (letter spacing, em).
     */
    function layoutFree(ctx, tx, theme, u, w) {
        const px = 72 * u;
        const family = tx.font || theme.headingFont;
        const f = (tx.italic ? 'italic ' : '') + font(Number(tx.weight) || 800, px, family);
        const spacing = (Number(tx.ls) || 0) * px;
        const setFont = (g) => {
            g.font = f;
            if ('letterSpacing' in g) g.letterSpacing = spacing.toFixed(2) + 'px';
        };
        const body = String(tx.body || 'Your text');
        const lineH = px * (Number(tx.lineHeight) > 0 ? clamp(Number(tx.lineHeight), 0.6, 3) : 1.2);
        const hasBg = !!tx.bg && tx.bgA !== 0;
        const lined = hasBg && tx.bgMode === 'lines';
        const pad = hasBg ? (tx.pad === undefined ? 0.35 : Number(tx.pad)) * px : 0;
        setFont(ctx);
        const lines = R.wrap(ctx, tx.upper ? body.toUpperCase() : body, Math.max(px, w - pad * 2));
        const widest = lines.reduce((m, l) => Math.max(m, l.width), 0);
        const step = lined ? Math.max(lineH, px * 1.18 + pad * 0.7) : lineH;
        const h = lines.length * step + (lined ? 0 : pad * 2);
        return {
            w, h, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                const color = tx.color || c.text;
                if (hasBg) {
                    ctx.save();
                    ctx.globalAlpha *= boxAlpha() * (tx.bgA === undefined ? 1 : clamp(Number(tx.bgA), 0, 1));
                    ctx.fillStyle = tx.bg;
                    const r = (tx.radius === undefined ? 0.2 : Number(tx.radius)) * px;
                    const boxes = lined
                        ? lines.map((l, i) => [l.width + pad * 2, y + i * step, step + (i < lines.length - 1 ? 1 : 0)])
                        : [[widest + pad * 2, y, h]];
                    for (const [bw, by, bh] of boxes) {
                        if (lined && bw <= pad * 2) continue;
                        const bx = align === 'left' ? x : align === 'right' ? x + w - bw : x + (w - bw) / 2;
                        roundRect(ctx, bx, by, bw, bh, r);
                        ctx.fill();
                    }
                    ctx.restore();
                }
                setFont(ctx);
                const sw = Number(tx.strokeW) || 0;
                ctx.lineJoin = 'round';
                ctx.lineWidth = Math.max(0, sw) * px * 0.24;
                ctx.strokeStyle = tx.stroke || '#000000';
                const sh = tx.fxShadow || 'none';
                if (sh !== 'none') {
                    ctx.shadowColor = tx.shadowColor || (sh === 'glow' ? color : 'rgba(0,0,0,.6)');
                    ctx.shadowBlur = (sh === 'hard' ? 0 : sh === 'glow' ? 0.5 : 0.24) * px;
                    ctx.shadowOffsetX = sh === 'hard' ? px * 0.06 : 0;
                    ctx.shadowOffsetY = sh === 'glow' ? 0 : px * (sh === 'hard' ? 0.06 : 0.05);
                }
                const top = lined ? y + (step - px) / 2 : y + pad + (lineH - px) / 2;
                const run = () => drawLines(ctx, lines, x + pad, top, w - pad * 2, step, align, color, tx.hl || c.accent, budget, sw > 0);
                run();
                if (sh === 'glow') run(); // twice: a light that is really seen
                ctx.shadowColor = 'transparent';
                if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
            },
        };
    }

    // ------------------------------------------------------------------
    // The LemonJuice mark (the function keeps its old name: the meeting room and the editor call it)
    // ------------------------------------------------------------------

    /**
     * "Made with LemonJuice", bottom right of a W×H picture: what a Free plan's
     * meetings (meet-stage.js) and edited videos (the video editor) carry.
     * lift raises it (px), over a banner along the bottom. It starts from a
     * clean drawing state, so nothing drawn before can turn, blend or blur it.
     * The mark is public/brand/lemonjuice-mark.svg (64 × 64), drawn here; its
     * words are in the wordmark's font (MARK_FONT), which the page declares.
     */
    R.drawMeetlyMark = function (g, W, H, lift) {
        const u = Math.min(W, H);
        const px = u * 0.024, m = u * 0.03;
        const label = 'MADE WITH LEMONJUICE';
        R.markFontReady();
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalCompositeOperation = 'source-over';
        g.filter = 'none';
        g.shadowColor = 'transparent';
        g.shadowBlur = 0;
        g.shadowOffsetX = g.shadowOffsetY = 0;
        g.setLineDash([]);
        if ('letterSpacing' in g) g.letterSpacing = '0px';
        // the capitals at 0.85 of the old size, as the logo draws them (x-brand.logo)
        const fs = px * 0.85;
        g.font = font(700, fs, MARK_FONT);
        const tw = g.measureText(label).width;
        const ic = px * 1.35, pad = px * 0.55;
        const bw = pad + ic + px * 0.5 + tw + pad * 1.2, bh = ic + pad * 1.1;
        const x = W - m - bw, y = H - m - bh - (lift || 0);
        g.globalAlpha = 0.88;
        g.fillStyle = 'rgba(28,29,22,.72)';
        roundRect(g, x, y, bw, bh, bh / 2);
        g.fill();
        // the mark: a lemon-yellow squircle with a darker lemon slice, in its own 64-unit box
        const ix = x + pad, iy = y + (bh - ic) / 2;
        g.save();
        g.translate(ix, iy);
        g.scale(ic / 64, ic / 64);
        const gr = g.createLinearGradient(8, 4, 56, 60);
        gr.addColorStop(0, '#FFE45C');
        gr.addColorStop(0.6, '#FFD43B');
        gr.addColorStop(1, '#FCC419');
        g.fillStyle = gr;
        roundRect(g, 0, 0, 64, 64, 18);
        g.fill();
        const disc = (r, c) => {
            g.fillStyle = c;
            g.beginPath();
            g.arc(32, 32, r, 0, Math.PI * 2);
            g.fill();
        };
        disc(21.5, '#E67700');
        disc(19.5, '#FFFDF0');
        disc(16.2, '#FAB005');
        g.strokeStyle = '#FFFDF0';
        g.lineWidth = 2.7;
        g.lineCap = 'round';
        g.beginPath();
        for (const [ex, ey] of [[32, 16.2], [45.7, 39.9], [18.3, 39.9], [45.7, 24.1], [18.3, 24.1], [32, 47.8]]) {
            g.moveTo(32, 32);
            g.lineTo(ex, ey);
        }
        g.stroke();
        disc(2.9, '#FFFDF0');
        g.restore();
        g.fillStyle = '#ffffff';
        g.textAlign = 'left';
        // capitals only: centred on their own height (LEMON MILK's capitals are 0.787 of the size)
        g.textBaseline = 'alphabetic';
        g.fillText(label, ix + ic + px * 0.5, y + bh / 2 + fs * 0.787 / 2);
        g.restore();
    };

    /**
     * The mark's words: LEMON MILK Bold (capitals only), the font of the
     * LemonJuice.io wordmark. Its @font-face is the page's (meet.css,
     * studio-editor.css; the files are public/fonts/lemon-milk).
     */
    const MARK_FONT = 'Lemon Milk';
    let markFont = null;
    /**
     * Loads the mark's font, once: a canvas draws a font only once it has
     * loaded (until then, the stand-in). Resolves when it is there or failed;
     * a video waits for it before its first frame (studio-export.js).
     */
    R.markFontReady = function () {
        if (!markFont) {
            markFont = typeof document !== 'undefined' && document.fonts && document.fonts.load
                ? document.fonts.load(font(700, 40, MARK_FONT), 'MADE WITH LEMONJUICE').catch(() => null)
                : Promise.resolve();
        }
        return markFont;
    };

    // ------------------------------------------------------------------
    // Picking (which item is under a point of the frame)
    // ------------------------------------------------------------------

    /** Is frame point (px, py) inside box b (rotated about its centre)? */
    R.inside = function (b, px, py, pad) {
        pad = pad || 0;
        const r = -(b.rot || 0) * Math.PI / 180;
        const dx = px - b.cx, dy = py - b.cy;
        const x = dx * Math.cos(r) - dy * Math.sin(r);
        const y = dx * Math.sin(r) + dy * Math.cos(r);
        return Math.abs(x) <= b.w / 2 + pad && Math.abs(y) <= b.h / 2 + pad;
    };
})();
