/*
 * Meetly meeting room: a link button on the stage (a Studio source, type "link").
 *
 * The host adds it under Studio > Sources & layers > Add a source, types the
 * address and the words on the button, picks a look, how it comes in and
 * what it does while it shows, and drags it where it should be (it starts at
 * the bottom in the middle). Everyone watching on Meetly can click it: in a
 * meeting each page draws the stage itself (a click on the button opens the
 * link); a webinar's audience watches the broadcast, so the feed
 * (meet-cast.js) says where the buttons are and this page puts a clickable
 * spot over the video, as late as the video is. In a live video on Facebook,
 * YouTube and the rest it is only a picture.
 *
 *   item  {t: 'link', url, tx: the words, sub?: a second line, ls: look, ic: icon, c?: colour,
 *          an: how it comes in, lp: what it does while showing}
 *   Meet.links.feed()   the buttons on air for the webinar's feed: [{id, url, tx, rect, from, to}]
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    const SC = Meet && Meet.scenes;
    if (!S || !SC || !SC.register) return;
    const C = Meet.C || {};
    const esc = Meet.esc;
    const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
    const LK = Meet.links = {};

    const LOOKS = [['button', 'Button'], ['pill', 'Pill'], ['gradient', 'Gradient'], ['raised', '3D'], ['split', 'Split arrow'], ['sticker', 'Sticker'], ['soft', 'Soft'], ['outline', 'Outline'], ['glass', 'Glass'], ['neon', 'Neon'], ['card', 'Card'], ['text', 'Text link']];
    const ICONS = [['arrow', 'Arrow'], ['link', 'Link'], ['cart', 'Shopping cart'], ['cal', 'Calendar'], ['dl', 'Download'], ['play', 'Play'], ['none', 'No icon']];
    const INS = [['pop', 'Pop'], ['rise', 'Rise up'], ['drop', 'Drop and bounce'], ['slide', 'Slide in'], ['zoom', 'Zoom out'], ['fade', 'Fade'], ['none', 'Just appear']];
    const LOOPS = [['pulse', 'Pulse'], ['bounce', 'Bounce'], ['glow', 'Glow'], ['shine', 'Shine'], ['wiggle', 'Wiggle'], ['ring', 'Ripple'], ['tap', 'A hand tapping it'], ['none', 'Stay still']];
    const keys = (list) => list.map(([k]) => k);
    LK.LOOKS = LOOKS;
    LK.ICONS = ICONS;
    LK.INS = INS;
    LK.LOOPS = LOOPS;

    /** A web address people can open (http or https), or '' (a bare "shop.com" gets https://). */
    function cleanUrl(raw) {
        let s = String(raw || '').trim();
        if (!s) return '';
        if (!/^[a-z][a-z0-9+.-]*:/i.test(s)) s = 'https://' + s;
        try {
            const u = new URL(s);
            return (u.protocol === 'https:' || u.protocol === 'http:') && u.hostname.includes('.') ? u.toString().slice(0, 500) : '';
        } catch (e) {
            return '';
        }
    }
    LK.cleanUrl = cleanUrl;
    const hostOf = (url) => {
        try {
            return new URL(url).hostname.replace(/^www\./, '');
        } catch (e) {
            return '';
        }
    };

    function inkOn(hex) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return '#ffffff';
        const n = parseInt(m[1], 16);
        const lin = (c) => (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
        const l = 0.2126 * lin((n >> 16 & 255) / 255) + 0.7152 * lin((n >> 8 & 255) / 255) + 0.0722 * lin((n & 255) / 255);
        return l > 0.45 ? '#1c1d16' : '#ffffff';
    }
    const hexRgb = (hex) => {
        const n = parseInt(String(hex).replace('#', ''), 16) || 0;
        return [n >> 16 & 255, n >> 8 & 255, n & 255];
    };
    const rgbHex = (c) => '#' + c.map((v) => Math.round(clamp(v, 0, 255)).toString(16).padStart(2, '0')).join('');
    /** a, b mixed: t of the way from a to b. */
    const mix = (a, b, t) => {
        const x = hexRgb(a), y = hexRgb(b);
        return rgbHex(x.map((v, i) => v + (y[i] - v) * t));
    };
    /** The colour turned round the colour wheel by deg (a gradient's second colour). */
    function hueShift(hex, deg) {
        const [r, g, b] = hexRgb(hex).map((v) => v / 255);
        const mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2, d = mx - mn;
        if (!d) return hex;
        const sat = d / (1 - Math.abs(2 * l - 1));
        let h = mx === r ? ((g - b) / d) % 6 : mx === g ? (b - r) / d + 2 : (r - g) / d + 4;
        h = (h * 60 + deg + 360) % 360;
        const c = (1 - Math.abs(2 * l - 1)) * sat, x = c * (1 - Math.abs(((h / 60) % 2) - 1)), m = l - c / 2;
        const [r1, g1, b1] = h < 60 ? [c, x, 0] : h < 120 ? [x, c, 0] : h < 180 ? [0, c, x] : h < 240 ? [0, x, c] : h < 300 ? [x, 0, c] : [c, 0, x];
        return rgbHex([(r1 + m) * 255, (g1 + m) * 255, (b1 + m) * 255]);
    }
    const colourOf = (it) => (/^#[0-9a-f]{6}$/i.test(it.c || '') ? it.c : ((Meet.brandColors && Meet.brandColors().primary) || '#ffd43b'));
    const fontOf = (w, px) => w + ' ' + Math.max(6, Math.round(px)) + 'px "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif';
    function fitFont(g, text, weight, px, max) {
        g.font = fontOf(weight, px);
        const w = g.measureText(text).width;
        if (w > max && w > 0) {
            px = Math.max(6, px * max / w);
            g.font = fontOf(weight, px);
        }
        return px;
    }

    // ------------------------------------------------------------------
    // Icons, drawn with lines (crisp at any size, in the button's ink)
    // ------------------------------------------------------------------

    function icon(g, kind, cx, cy, s, ink) {
        if (!kind || kind === 'none') return;
        g.save();
        g.strokeStyle = ink;
        g.fillStyle = ink;
        g.lineWidth = Math.max(1.5, s * 0.12);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        const h = s / 2;
        g.beginPath();
        if (kind === 'arrow') {
            g.moveTo(cx - h * 0.8, cy);
            g.lineTo(cx + h * 0.75, cy);
            g.moveTo(cx + h * 0.2, cy - h * 0.55);
            g.lineTo(cx + h * 0.8, cy);
            g.lineTo(cx + h * 0.2, cy + h * 0.55);
            g.stroke();
        } else if (kind === 'link') {
            g.translate(cx, cy);
            g.rotate(-Math.PI / 4);
            const lw = h * 0.95, lh = h * 0.62;
            S.rr(g, -lw * 1.05, -lh / 2, lw * 1.2, lh, lh / 2);
            g.stroke();
            g.beginPath();
            S.rr(g, -lw * 0.15, -lh / 2, lw * 1.2, lh, lh / 2);
            g.stroke();
        } else if (kind === 'cart') {
            g.moveTo(cx - h * 0.95, cy - h * 0.7);
            g.lineTo(cx - h * 0.62, cy - h * 0.7);
            g.lineTo(cx - h * 0.35, cy + h * 0.3);
            g.lineTo(cx + h * 0.7, cy + h * 0.3);
            g.lineTo(cx + h * 0.9, cy - h * 0.4);
            g.lineTo(cx - h * 0.5, cy - h * 0.4);
            g.stroke();
            g.beginPath();
            g.arc(cx - h * 0.25, cy + h * 0.72, h * 0.14, 0, Math.PI * 2);
            g.arc(cx + h * 0.58, cy + h * 0.72, h * 0.14, 0, Math.PI * 2);
            g.fill();
        } else if (kind === 'cal') {
            S.rr(g, cx - h * 0.85, cy - h * 0.6, h * 1.7, h * 1.45, h * 0.22);
            g.stroke();
            g.beginPath();
            g.moveTo(cx - h * 0.85, cy - h * 0.15);
            g.lineTo(cx + h * 0.85, cy - h * 0.15);
            g.moveTo(cx - h * 0.4, cy - h * 0.85);
            g.lineTo(cx - h * 0.4, cy - h * 0.4);
            g.moveTo(cx + h * 0.4, cy - h * 0.85);
            g.lineTo(cx + h * 0.4, cy - h * 0.4);
            g.stroke();
        } else if (kind === 'dl') {
            g.moveTo(cx, cy - h * 0.85);
            g.lineTo(cx, cy + h * 0.25);
            g.moveTo(cx - h * 0.45, cy - h * 0.2);
            g.lineTo(cx, cy + h * 0.25);
            g.lineTo(cx + h * 0.45, cy - h * 0.2);
            g.moveTo(cx - h * 0.85, cy + h * 0.35);
            g.lineTo(cx - h * 0.85, cy + h * 0.8);
            g.lineTo(cx + h * 0.85, cy + h * 0.8);
            g.lineTo(cx + h * 0.85, cy + h * 0.35);
            g.stroke();
        } else if (kind === 'play') {
            g.moveTo(cx - h * 0.45, cy - h * 0.7);
            g.lineTo(cx + h * 0.75, cy);
            g.lineTo(cx - h * 0.45, cy + h * 0.7);
            g.closePath();
            g.fill();
        }
        g.restore();
    }
    /** A small pointing hand (the "tap" loop): a rounded finger and a palm. */
    function hand(g, x, y, s, press) {
        g.save();
        g.translate(x, y + press * s * 0.12);
        g.rotate(-0.35);
        g.fillStyle = '#ffffff';
        g.strokeStyle = '#1c1d16';
        g.lineWidth = Math.max(1.5, s * 0.06);
        g.beginPath();
        S.rr(g, -s * 0.13, -s * 0.5, s * 0.26, s * 0.62, s * 0.13); // the finger
        g.fill();
        g.stroke();
        g.beginPath();
        S.rr(g, -s * 0.3, 0, s * 0.62, s * 0.5, s * 0.16); // the palm
        g.fill();
        g.stroke();
        g.restore();
        if (press > 0.6) {
            g.save();
            g.strokeStyle = 'rgba(255,255,255,' + (1 - press) * 2 + ')';
            g.lineWidth = Math.max(1.5, s * 0.05);
            g.beginPath();
            g.arc(x - s * 0.15, y - s * 0.55, s * 0.32 * press, 0, Math.PI * 2);
            g.stroke();
            g.restore();
        }
    }

    // ------------------------------------------------------------------
    // Drawing the button
    // ------------------------------------------------------------------

    const IN_SEC = 0.6;
    const seen = new Map(); // prefix + id -> {at: performance.now() it first showed, last}
    const spring = (p) => 1 + 2.2 * Math.pow(p - 1, 3) + 1.2 * Math.pow(p - 1, 2); // overshoots a little
    const easeOut = (p) => 1 - Math.pow(1 - p, 3);
    function bounceOut(p) {
        const n = 7.5625, d = 2.75;
        if (p < 1 / d) return n * p * p;
        if (p < 2 / d) return n * (p -= 1.5 / d) * p + 0.75;
        if (p < 2.5 / d) return n * (p -= 2.25 / d) * p + 0.9375;
        return n * (p -= 2.625 / d) * p + 0.984375;
    }
    /** How the button stands at k (0..1 of the way in): {dx, dy, s, a} in the box's own size. */
    function comeIn(an, k) {
        if (k >= 1 || an === 'none') return { dx: 0, dy: 0, s: 1, a: 1 };
        const e = easeOut(k);
        switch (an) {
            case 'rise': return { dx: 0, dy: (1 - e) * 0.9, s: 1, a: e };
            case 'drop': return { dx: 0, dy: -(1 - bounceOut(k)) * 1.6, s: 1, a: Math.min(1, k * 3) };
            case 'slide': return { dx: -(1 - e) * 1.2, dy: 0, s: 1, a: e };
            case 'zoom': return { dx: 0, dy: 0, s: 1 + (1 - e) * 0.6, a: e };
            case 'fade': return { dx: 0, dy: 0, s: 1, a: e };
            default: return { dx: 0, dy: 0, s: Math.max(0.05, spring(k)), a: Math.min(1, k * 2.5) }; // pop
        }
    }

    // the buttons drawn this frame and the last one (clicks use the last), and their first time on air (the feed)
    let hitsNow = [];
    LK.hits = [];
    const onAir = new Map(); // id -> {url, tx, rect, from, to, last}

    function drawLink(g, it, box, ctx) {
        const [bx, by, bw, bh] = box;
        if (bw < 4 || bh < 4) return;
        const now = ctx.now || performance.now(), t = ctx.t || 0;
        let k = 1; // ctx.still: a still picture of it (the Studio's look picker), already in
        if (!ctx.still) {
            const key = (ctx.prefix || '') + it.id + '|' + (it.ag || 0); // "Play it again" (ag) starts it over everywhere
            let st = seen.get(key);
            if (!st || now - st.last > 400) st = { at: now, last: now };
            st.last = now;
            seen.set(key, st);
            k = clamp((now - st.at) / 1000 / IN_SEC, 0, 1);
        }
        const an = keys(INS).includes(it.an) ? it.an : 'pop';
        const lp = ctx.still ? 'none' : keys(LOOPS).includes(it.lp) ? it.lp : 'pulse';
        const look = keys(LOOKS).includes(it.ls) ? it.ls : 'button';
        const m = comeIn(an, k);
        const settled = k >= 1;

        // what it does while it shows (in step for everyone: the stage's clock)
        let scale = m.s, rot = 0, lift = 0, glow = 0;
        if (settled) {
            if (lp === 'pulse') scale *= 1 + 0.035 * Math.sin(t * Math.PI * 2 / 1.3);
            else if (lp === 'bounce') {
                const c = t % 2.2;
                lift = c < 0.9 ? Math.abs(Math.sin(c / 0.9 * Math.PI * 2)) * (c < 0.45 ? 0.16 : 0.07) : 0;
            } else if (lp === 'wiggle') {
                const c = t % 3;
                rot = c < 0.6 ? Math.sin(c / 0.6 * Math.PI * 4) * 0.05 * (1 - c / 0.6) : 0;
            } else if (lp === 'glow') glow = 0.5 + 0.5 * Math.sin(t * Math.PI * 2 / 1.6);
        }

        const colour = colourOf(it);
        const cx = bx + bw / 2 + m.dx * bw, cy = by + bh / 2 + (m.dy - lift) * bh;
        g.save();
        g.globalAlpha *= m.a;
        g.translate(cx, cy);
        if (rot) g.rotate(rot);
        if (scale !== 1) g.scale(scale, scale);
        const x = -bw / 2, y = -bh / 2;
        const r = look === 'pill' || look === 'sticker' ? bh / 2 : look === 'card' ? Math.min(bh * 0.24, bw * 0.08) : look === 'split' ? Math.min(bh * 0.18, bw * 0.08) : Math.min(bh * 0.26, bw * 0.12);

        // the ripple goes out from behind the button
        if (settled && lp === 'ring') {
            const c = (t % 1.7) / 1.7;
            g.save();
            g.globalAlpha *= (1 - c) * 0.8;
            g.strokeStyle = colour;
            g.lineWidth = Math.max(2, bh * 0.06);
            const grow = c * bh * 0.45;
            S.rr(g, x - grow, y - grow, bw + grow * 2, bh + grow * 2, r + grow);
            g.stroke();
            g.restore();
        }

        // the body
        let fill = colour, ink = inkOn(colour), sub = ink === '#ffffff' ? 'rgba(255,255,255,.82)' : 'rgba(28,29,22,.7)', border = null;
        if (look === 'outline') {
            fill = 'rgba(28,29,22,.62)';
            ink = '#ffffff';
            sub = 'rgba(255,255,255,.78)';
            border = colour;
        } else if (look === 'glass') {
            fill = 'rgba(255,255,255,.18)';
            ink = '#ffffff';
            sub = 'rgba(255,255,255,.82)';
            border = 'rgba(255,255,255,.45)';
        } else if (look === 'neon') {
            fill = 'rgba(8,9,24,.86)';
            ink = colour;
            sub = 'rgba(255,255,255,.75)';
            border = colour;
        } else if (look === 'card') {
            fill = '#ffffff';
            ink = '#1c1d16';
            sub = '#6f6c5a';
        } else if (look === 'gradient') {
            const to = hueShift(colour, 48);
            fill = g.createLinearGradient(x, y, x + bw, y + bh);
            fill.addColorStop(0, colour);
            fill.addColorStop(1, to);
            ink = inkOn(mix(colour, to, 0.5));
            sub = ink === '#ffffff' ? 'rgba(255,255,255,.85)' : 'rgba(28,29,22,.7)';
        } else if (look === 'soft') {
            // a light tint of the colour, the words in a deep shade of it
            fill = mix(colour, '#ffffff', 0.84);
            ink = mix(colour, '#000000', inkOn(colour) === '#ffffff' ? 0.2 : 0.62);
            sub = mix(colour, '#000000', 0.45);
            border = mix(colour, '#ffffff', 0.5);
        } else if (look === 'sticker') {
            border = '#ffffff';
        } else if (look === 'text') {
            fill = null; // just the words, underlined
            ink = '#ffffff';
            sub = 'rgba(255,255,255,.85)';
        }
        g.save();
        if (look === 'raised') {
            // a darker edge under it, like a key that can be pressed
            g.shadowColor = 'rgba(0,0,0,.35)';
            g.shadowBlur = bh * 0.16;
            g.shadowOffsetY = bh * 0.14;
            S.rr(g, x, y + bh * 0.1, bw, bh, r);
            g.fillStyle = mix(colour, '#000000', 0.42);
            g.fill();
            g.shadowColor = 'rgba(0,0,0,0)';
        } else if (look === 'sticker') {
            // a hard shadow, offset, no blur
            g.shadowColor = 'rgba(10,10,30,.6)';
            g.shadowBlur = 0;
            g.shadowOffsetX = bh * 0.07;
            g.shadowOffsetY = bh * 0.09;
        } else {
            g.shadowColor = look === 'neon' || glow ? colour : 'rgba(0,0,0,.38)';
            g.shadowBlur = look === 'neon' ? bh * (0.35 + glow * 0.3) : glow ? bh * 0.2 + glow * bh * 0.45 : bh * 0.22;
            g.shadowOffsetY = look === 'neon' || glow ? 0 : bh * 0.06;
        }
        if (fill) {
            S.rr(g, x, y, bw, bh, r);
            g.fillStyle = fill;
            g.fill();
        }
        g.restore();
        if (look === 'raised') {
            // light from above: a soft shine on its top half
            g.save();
            S.rr(g, x, y, bw, bh, r);
            g.clip();
            const sh = g.createLinearGradient(0, y, 0, y + bh);
            sh.addColorStop(0, 'rgba(255,255,255,.22)');
            sh.addColorStop(0.5, 'rgba(255,255,255,0)');
            g.fillStyle = sh;
            g.fillRect(x, y, bw, bh);
            g.restore();
        }
        if (border) {
            g.save();
            const bw2 = look === 'sticker' ? Math.max(3, bh * 0.09) : Math.max(2, bh * 0.05);
            S.rr(g, x + bw2 / 2, y + bw2 / 2, bw - bw2, bh - bw2, Math.max(0, r - bw2 / 2));
            g.strokeStyle = border;
            g.lineWidth = bw2;
            g.stroke();
            g.restore();
        }

        // the icon: a coloured square on a card, else in front of the words
        const ic = keys(ICONS).includes(it.ic) ? it.ic : 'arrow';
        const label = String(it.tx || '').trim() || 'Click here';
        const second = String(it.sub || '').trim() || (look === 'card' ? hostOf(it.url) : '');
        const pad = bh * 0.22;
        let tx0 = x + pad, tx1 = x + bw - pad;
        if (look === 'card') {
            const sq = bh - pad * 1.2;
            g.save();
            S.rr(g, x + pad * 0.6, y + pad * 0.6, sq, sq, sq * 0.22);
            g.fillStyle = colour;
            g.fill();
            g.restore();
            icon(g, ic === 'none' ? 'link' : ic, x + pad * 0.6 + sq / 2, y + bh / 2, sq * 0.5, inkOn(colour));
            tx0 = x + pad * 0.6 + sq + pad * 0.7;
            icon(g, 'arrow', x + bw - pad - bh * 0.16, y + bh / 2, bh * 0.3, colour);
            tx1 = x + bw - pad - bh * 0.4;
        } else if (look === 'split') {
            // the words on the left, the icon on a darker end on the right
            const end = Math.min(bh, bw * 0.3), shade = mix(colour, '#000000', 0.28);
            g.save();
            S.rr(g, x, y, bw, bh, r);
            g.clip();
            g.fillStyle = shade;
            g.fillRect(x + bw - end, y, end, bh);
            g.fillStyle = 'rgba(255,255,255,.18)';
            g.fillRect(x + bw - end, y, Math.max(1, bh * 0.025), bh);
            g.restore();
            icon(g, ic === 'none' ? 'arrow' : ic, x + bw - end / 2, y + bh / 2, bh * 0.38, inkOn(shade));
            tx1 = x + bw - end - pad * 0.4;
        } else if (ic !== 'none') {
            const s = bh * (second ? 0.34 : 0.4);
            if (ic === 'arrow') {
                icon(g, ic, x + bw - pad - s / 2, y + bh / 2, s, ink);
                tx1 -= s + pad * 0.5;
            } else {
                icon(g, ic, x + pad + s / 2, y + bh / 2, s, ink);
                tx0 += s + pad * 0.6;
            }
        }
        const max = Math.max(10, tx1 - tx0);
        const mid = look === 'card' ? tx0 : (tx0 + tx1) / 2;
        g.textAlign = look === 'card' ? 'left' : 'center';
        g.textBaseline = 'middle';
        if (look === 'neon') {
            g.shadowColor = colour;
            g.shadowBlur = bh * 0.25;
        } else if (look === 'text') {
            g.shadowColor = 'rgba(0,0,0,.7)';
            g.shadowBlur = bh * 0.14;
        }
        const ly = second ? y + bh * 0.38 : y + bh / 2 + bh * 0.02;
        const lpx = fitFont(g, label, 800, second ? bh * 0.3 : bh * 0.38, max);
        g.fillStyle = ink;
        g.fillText(label, mid, ly);
        if (look === 'text') {
            // the line under the words, in the button's colour
            const lw = Math.min(max, g.measureText(label).width);
            g.fillStyle = colour;
            g.fillRect(mid - lw / 2, ly + lpx * 0.56, lw, Math.max(2, lpx * 0.11));
        }
        if (second) {
            fitFont(g, second, 600, bh * 0.19, max);
            g.fillStyle = sub;
            g.fillText(second, mid, y + bh * 0.74);
        }
        g.shadowBlur = 0;
        g.shadowColor = 'rgba(0,0,0,0)';

        // the shine sweeps across now and then
        if (settled && lp === 'shine') {
            const c = (t % 2.8) / 1.1;
            if (c < 1 && look !== 'text') {
                g.save();
                S.rr(g, x, y, bw, bh, r);
                g.clip();
                const sx = x - bh + (bw + bh * 2) * c;
                const grad = g.createLinearGradient(sx - bh * 0.6, y, sx + bh * 0.6, y + bh);
                grad.addColorStop(0, 'rgba(255,255,255,0)');
                grad.addColorStop(0.5, 'rgba(255,255,255,.5)');
                grad.addColorStop(1, 'rgba(255,255,255,0)');
                g.fillStyle = grad;
                g.fillRect(x, y, bw, bh);
                g.restore();
            }
        }
        g.restore();

        if (settled && lp === 'tap') {
            const c = (t % 1.8) / 1.8;
            const press = c < 0.25 ? c / 0.25 : c < 0.45 ? 1 - (c - 0.25) / 0.2 : 0;
            hand(g, bx + bw * 0.86, by + bh * 0.92, bh * 0.75, press);
        }

        // clickable: only on the stage itself (not the Studio's preview, not the scene fading out)
        const url = cleanUrl(it.url);
        if (!ctx.prefix && !ctx.outgoing && url) {
            hitsNow.push({ id: it.id, url, x: bx, y: by, w: bw, h: bh });
            let o = onAir.get(it.id);
            if (!o || o.to) {
                o = { from: Math.round(Meet.now ? Meet.now() : Date.now()), to: null };
                onAir.set(it.id, o);
            }
            Object.assign(o, { url, tx: label.slice(0, 60), rect: [bx / S.W, by / S.H, bw / S.W, bh / S.H].map((v) => Math.round(v * 10000) / 10000), last: now });
        }
    }

    Meet.on('rendered', () => {
        LK.hits = hitsNow;
        hitsNow = [];
        const now = performance.now(), ms = Math.round(Meet.now ? Meet.now() : Date.now());
        for (const [id, o] of onAir) {
            if (!o.to && now - o.last > 400) o.to = ms;
            if (o.to && ms - o.to > 40000) onAir.delete(id);
        }
        if (seen.size > 200) for (const [k, st] of seen) if (now - st.last > 5000) seen.delete(k);
    });

    /** The buttons for a webinar's feed (meet-cast.js): where they are and when they came (and went). */
    LK.feed = function () {
        const out = [];
        for (const [id, o] of onAir) out.push({ id, url: o.url, tx: o.tx, rect: o.rect, from: o.from, to: o.to });
        return out.length ? out.slice(-6) : null;
    };

    // ------------------------------------------------------------------
    // A click on the stage opens it (meetings, and everyone on a webinar's stage)
    // ------------------------------------------------------------------

    function hitAt(e) {
        if (!LK.hits.length || !S.canvas) return null;
        const b = S.canvas.getBoundingClientRect();
        const x = (e.clientX - b.left) / b.width * S.W, y = (e.clientY - b.top) / b.height * S.H;
        for (let i = LK.hits.length - 1; i >= 0; i--) {
            const h = LK.hits[i];
            if (x >= h.x && x <= h.x + h.w && y >= h.y && y <= h.y + h.h) return h;
        }
        return null;
    }
    const open = (url) => window.open(url, '_blank', 'noopener');
    function hookStage() {
        const el = document.getElementById('mtStage');
        if (!el || el.dataset.links) return;
        el.dataset.links = '1';
        el.addEventListener('pointerdown', (e) => {
            if (hitAt(e)) e.stopImmediatePropagation(); // not a drag, not a tile's menu
        }, true);
        el.addEventListener('click', (e) => {
            const h = hitAt(e);
            if (!h) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            open(h.url);
        }, true);
        el.addEventListener('pointermove', (e) => {
            if (hitAt(e)) el.style.cursor = 'pointer';
            else if (el.style.cursor === 'pointer' && !(S.productHit)) el.style.cursor = '';
        });
    }
    hookStage();
    Meet.on('rendered', () => (LK.hits.length ? hookStage() : null));

    // ------------------------------------------------------------------
    // A webinar's audience: clickable spots over the video, as late as the video is
    // ------------------------------------------------------------------

    const spots = new Map();
    function watchSpots() {
        const W = Meet.watch;
        const box = document.getElementById('mtWatch');
        const list = W && W.active && W.feed && Array.isArray(W.feed.links) ? W.feed.links : [];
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
                const url = cleanUrl(f.url);
                if (!url || !Array.isArray(f.rect) || now < f.from || (f.to && now >= f.to)) continue;
                keep.add(f.id);
                let a = spots.get(f.id);
                if (!a) {
                    a = document.createElement('a');
                    a.className = 'mt-product-spot mt-link-spot';
                    a.target = '_blank';
                    a.rel = 'noopener';
                    a.innerHTML = '<span><i class="bx bx-link-external"></i> Open</span>';
                    box.appendChild(a);
                    spots.set(f.id, a);
                }
                const [rx, ry, rw, rh] = f.rect;
                Object.assign(a.style, { left: x0 + rx * w + 'px', top: y0 + ry * h + 'px', width: rw * w + 'px', height: rh * h + 'px' });
                a.href = url;
                a.title = 'Open ' + (f.tx || 'the link') + ' in a new tab';
                a.hidden = false;
            }
        }
        for (const [id, a] of spots) if (!keep.has(id)) a.hidden = true;
    }
    if (C.webinar) setInterval(watchSpots, 400);

    // ------------------------------------------------------------------
    // The Studio: the source, its settings and the quick spots
    // ------------------------------------------------------------------

    /** A box about a third of the stage wide, a button's shape in pixels, at the bottom in the middle. */
    function defaults() {
        const w = S.W >= S.H ? 0.34 : 0.7;
        const h = Math.round(w * S.W * 0.2) / S.H;
        return { x: Math.round((1 - w) / 2 * 1e4) / 1e4, y: Math.round((1 - h - 0.07) * 1e4) / 1e4, w, h: Math.round(h * 1e4) / 1e4, url: '', tx: 'Click here', ls: 'button', ic: 'arrow', an: 'pop', lp: 'pulse' };
    }
    const SPOTS = [['bc', 'Bottom middle'], ['br', 'Bottom right'], ['tr', 'Top right'], ['c', 'Middle']];
    function placeAt(it, k) {
        const mx = 0.04, my = 0.06;
        const x = k === 'br' || k === 'tr' ? 1 - mx - it.w : (1 - it.w) / 2;
        const y = k === 'tr' ? my : k === 'c' ? (1 - it.h) / 2 : 1 - my - it.h;
        it.x = Math.round(x * 1e4) / 1e4;
        it.y = Math.round(y * 1e4) / 1e4;
    }

    // ------------------------------------------------------------------
    // The look picker: each look as a small still picture of this button
    // ------------------------------------------------------------------

    let pickFor = null; // the button the picker shows (its words, icon and colour come from the form as they are typed)
    function paintLooks() {
        const list = document.querySelectorAll('canvas[data-lk-look]');
        if (!list.length || !pickFor) return;
        const form = list[0].closest('.mt-pro-props') || document;
        const val = (k) => {
            const el = form.querySelector('[data-pro-f="' + k + '"]');
            return el ? el.value : undefined;
        };
        const it = Object.assign({}, pickFor);
        for (const k of ['tx', 'sub', 'c', 'ic']) {
            const v = val(k);
            if (v !== undefined) it[k] = v;
        }
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        for (const cv of list) {
            const w = cv.clientWidth, h = cv.clientHeight;
            if (!w || !h) continue;
            if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(h * dpr)) {
                cv.width = Math.round(w * dpr);
                cv.height = Math.round(h * dpr);
            }
            const g = cv.getContext('2d');
            g.setTransform(dpr, 0, 0, dpr, 0, 0);
            // a stage-like backdrop: glass and neon only make sense on a picture
            const bg = g.createLinearGradient(0, 0, w, h);
            bg.addColorStop(0, '#3a3f7a');
            bg.addColorStop(1, '#17182f');
            g.fillStyle = bg;
            g.fillRect(0, 0, w, h);
            const bh = Math.min(h * 0.6, (w - 12) / 3), bw = Math.min(w - 12, bh * 3.8);
            g.save();
            try {
                drawLink(g, Object.assign(it, { ls: cv.dataset.lkLook }), [(w - bw) / 2, (h - bh) / 2 - bh * 0.05, bw, bh], { still: true, prefix: 'look|', now: 0, t: 0 });
            } finally {
                g.restore();
            }
        }
    }
    let paintQueued = false;
    const paintSoon = () => {
        if (paintQueued) return;
        paintQueued = true;
        requestAnimationFrame(() => {
            paintQueued = false;
            paintLooks();
        });
    };
    // the words or colour change as they are typed: the pictures follow
    for (const type of ['input', 'change']) {
        document.addEventListener(type, (e) => {
            const f = e.target && e.target.dataset && e.target.dataset.proF;
            if (pickFor && ['tx', 'sub', 'c', 'ic'].includes(f) && document.querySelector('canvas[data-lk-look]')) paintSoon();
        });
    }
    function lookPicker(it) {
        const cur = keys(LOOKS).includes(it.ls) ? it.ls : 'button';
        pickFor = it;
        paintSoon();
        return '<div class="mt-pro-sub">Look</div><div class="mt-lk-looks" role="radiogroup" aria-label="How the button looks">'
            + LOOKS.map(([k, l]) => '<button type="button" role="radio" aria-checked="' + (cur === k) + '" class="' + (cur === k ? 'active' : '') + '" data-pro="lk-look" data-k="' + k + '" title="' + esc(l) + '"><canvas data-lk-look="' + k + '" aria-hidden="true"></canvas><span>' + esc(l) + '</span></button>').join('')
            + '</div>';
    }

    SC.register('link', {
        label: 'Link button',
        icon: 'bx-link',
        add: true,
        defaults,
        draw: drawLink,
        props(it, H) {
            const url = String(it.url || '');
            const bad = url && !cleanUrl(url);
            return '<label class="mt-pro-sel"><span>Link (opens in a new tab)</span><input class="form-control form-control-sm' + (bad ? ' is-invalid' : '') + '" data-pro-f="url" maxlength="500" inputmode="url" placeholder="https://your-shop.com/offer" value="' + esc(url) + '"></label>'
                + (bad ? '<div class="mt-pro-note text-danger">That does not look like a web address. It starts with https:// and has a dot, like shop.com.</div>' : '')
                + '<label class="mt-pro-sel"><span>Words on the button</span><input class="form-control form-control-sm" data-pro-f="tx" maxlength="60" value="' + esc(it.tx || '') + '" placeholder="Click here"></label>'
                + '<label class="mt-pro-sel"><span>Second line (optional)</span><input class="form-control form-control-sm" data-pro-f="sub" maxlength="80" value="' + esc(it.sub || '') + '" placeholder="e.g. 20% off until Friday"></label>'
                + lookPicker(it) + H.select('ic', 'Icon', it.ic || 'arrow', ICONS)
                + H.colour('c', 'Colour', colourOf(it))
                + '<div class="mt-pro-grid2">' + H.select('an', 'Comes in', it.an || 'pop', INS) + H.select('lp', 'While it shows', it.lp || 'pulse', LOOPS) + '</div>'
                + '<div class="mt-pro-sub">Quick spot</div><div class="mt-pro-row mt-pro-quick">' + SPOTS.map(([k, l]) => '<button type="button" data-pro="lk-spot" data-k="' + k + '">' + l + '</button>').join('') + '<button type="button" data-pro="lk-again">Play it again</button></div>'
                + '<div class="mt-pro-note">Everyone watching on LemonJuice can click it, in meetings and webinars. In a live video on Facebook, YouTube and the rest it shows, but people cannot click it there. Drag it on the stage to put it anywhere.</div>';
        },
        setField(it, key, raw) {
            if (key === 'url') {
                const s = String(raw || '').trim().slice(0, 500);
                if (s) it.url = cleanUrl(s) || s;
                else delete it.url;
            } else if (key === 'ls' && keys(LOOKS).includes(raw)) it.ls = raw;
            else if (key === 'ic' && keys(ICONS).includes(raw)) it.ic = raw;
            else if (key === 'an' && keys(INS).includes(raw)) it.an = raw;
            else if (key === 'lp' && keys(LOOPS).includes(raw)) it.lp = raw;
        },
        action(name, it, b, ST) {
            if (name === 'lk-spot') {
                ST.pushUndo();
                ST.mutate(it.id, (x) => placeAt(x, b.dataset.k), true);
                ST.renderProps();
            } else if (name === 'lk-look' && keys(LOOKS).includes(b.dataset.k)) {
                ST.pushUndo();
                ST.mutate(it.id, (x) => {
                    x.ls = b.dataset.k;
                }, true);
                ST.renderProps();
            } else if (name === 'lk-again') {
                ST.mutate(it.id, (x) => {
                    x.ag = ((Number(x.ag) || 0) + 1) % 1000;
                }, true);
            }
        },
    });
})();
