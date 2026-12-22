/*
 * Meetly meeting room: what products (meet-products.js) and comments
 * (meet-comments.js) share to show up on the stage (window.Meet.onscreen):
 * the colours of a card, text that fits, pictures that load in the
 * background, and how a card comes in and goes out.
 *
 *   ANIMS   slide | rise | pop | fade | drop | flip       how it comes in (and the same way out)
 *   LOOKS   light | dark | brand                         its colours (brand: the room's theme colour)
 *   POS     bl | bc | br | tl | tc | tr | c               where it sits
 *   place(pos, w, h, unit, avoid)                        its top left corner on the stage
 *   motion(anim, pos, enter, leave)                      {dx, dy, sx, sy, alpha} (fractions of the card's own size)
 *
 * Pictures from another site (a viewer's YouTube or Facebook picture) load
 * only when that site allows it (CORS): otherwise the canvas could no longer
 * be recorded or sent live, so the card shows the first letter instead.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    if (!S) return;
    const clamp = Meet.clamp;

    const ANIMS = [['slide', 'Slide in'], ['rise', 'Rise up'], ['pop', 'Pop'], ['fade', 'Fade'], ['drop', 'Drop and bounce'], ['flip', 'Flip']];
    const LOOKS = [['light', 'Light'], ['dark', 'Dark'], ['brand', 'Brand colour']];
    const POS = [['br', 'Bottom right'], ['bl', 'Bottom left'], ['bc', 'Bottom centre'], ['tr', 'Top right'], ['tl', 'Top left'], ['tc', 'Top centre'], ['c', 'Centre']];
    const SIZES = [['s', 'Small'], ['m', 'Medium'], ['l', 'Large']];
    const SCALE = { s: 0.82, m: 1, l: 1.22 };

    function inkOn(hex) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return '#ffffff';
        const n = parseInt(m[1], 16);
        const lin = (c) => (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
        const l = 0.2126 * lin((n >> 16 & 255) / 255) + 0.7152 * lin((n >> 8 & 255) / 255) + 0.0722 * lin((n & 255) / 255);
        return l > 0.45 ? '#0f1024' : '#ffffff';
    }
    /** card, ink, sub (quieter words), soft (a tinted strip), pill + onPill (the price), edge. */
    function palette(look) {
        const b = Meet.brandColors ? Meet.brandColors() : { primary: '#6e5bff', accent: '#ff5c4d' };
        const primary = b.primary || '#6e5bff', accent = b.accent || '#ff5c4d';
        if (look === 'dark') return { card: 'rgba(17,19,40,0.94)', ink: '#ffffff', sub: '#b4b8d6', soft: 'rgba(255,255,255,0.10)', pill: accent, onPill: inkOn(accent), tag: primary, onTag: inkOn(primary), edge: 'rgba(255,255,255,0.12)' };
        if (look === 'brand') {
            const ink = inkOn(primary), dark = ink !== '#ffffff';
            return { card: primary, ink, sub: dark ? 'rgba(15,16,36,0.72)' : 'rgba(255,255,255,0.84)', soft: dark ? 'rgba(15,16,36,0.10)' : 'rgba(255,255,255,0.18)', pill: dark ? '#0f1024' : '#ffffff', onPill: dark ? '#ffffff' : primary, tag: accent, onTag: inkOn(accent), edge: 'rgba(255,255,255,0.20)' };
        }
        return { card: '#ffffff', ink: '#0f1024', sub: '#5f6590', soft: '#f1f2f8', pill: primary, onPill: inkOn(primary), tag: accent, onTag: inkOn(accent), edge: 'rgba(15,16,36,0.07)' };
    }

    /** $text cut with … to fit $max pixels (the font already set). */
    function fit(g, text, max) {
        text = String(text || '');
        if (g.measureText(text).width <= max) return text;
        let s = text;
        while (s.length > 1 && g.measureText(s + '…').width > max) s = s.slice(0, -1);
        return s.trimEnd() + '…';
    }
    /** $text in lines of at most $max pixels, $lines of them at most (the last one cut with …). */
    function wrap(g, text, max, lines) {
        const words = String(text || '').replace(/\s+/g, ' ').trim().split(' ');
        const out = [];
        let line = '';
        for (let i = 0; i < words.length; i++) {
            const next = line ? line + ' ' + words[i] : words[i];
            if (g.measureText(next).width <= max || !line) {
                line = next;
                continue;
            }
            out.push(line);
            line = words[i];
            if (out.length === lines - 1) {
                line = words.slice(i).join(' ');
                break;
            }
        }
        if (line) out.push(line);
        return out.slice(0, lines).map((l, i, all) => (i === all.length - 1 ? fit(g, l, max) : l));
    }

    const pictures = new Map();
    /** A picture once it loaded, or null (it starts loading on the first ask). */
    function picture(src) {
        if (!src) return null;
        let img = pictures.get(src);
        if (!img) {
            img = new Image();
            if (!src.startsWith(location.origin) && !src.startsWith('/')) img.crossOrigin = 'anonymous';
            img.decoding = 'async';
            img.src = src;
            pictures.set(src, img);
            if (pictures.size > 60) pictures.delete(pictures.keys().next().value);
        }
        return img.complete && img.naturalWidth ? img : null;
    }
    /** A round picture, or the first letter of $name on a colour. */
    function avatar(g, x, y, d, src, name, colour) {
        const img = picture(src);
        g.save();
        g.beginPath();
        g.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2);
        g.closePath();
        if (img) {
            g.clip();
            S.drawFit(g, img, x, y, d, d, 'cover');
        } else {
            g.fillStyle = colour || '#6e5bff';
            g.fill();
            g.fillStyle = inkOn(colour || '#6e5bff');
            g.font = S.font(800, d * 0.46);
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(String(name || '?').trim().charAt(0).toUpperCase() || '?', x + d / 2, y + d / 2 + d * 0.02);
        }
        g.restore();
    }

    /** The top left corner of a w × h card at $pos, kept clear of the banner at the bottom and the logo at the top right. */
    function place(pos, w, h, unit) {
        const W = S.W, H = S.H, m = 28 * unit;
        const low = S.scene.banner && S.scene.banner.text ? H * 0.095 : 0;
        const logoTop = S.scene.logo && Meet.brandColors && Meet.brandColors().logo ? H * 0.1 : 0;
        const side = pos === 'c' ? 'c' : pos.charAt(1);
        const x = side === 'l' ? m : side === 'r' ? W - m - w : (W - w) / 2;
        const y = pos.charAt(0) === 't' ? m + (pos === 'tr' ? logoTop : 0) : pos === 'c' ? (H - h) / 2 : H - m - low - h;
        return { x, y };
    }

    const back = (p) => {
        p = clamp(p, 0, 1);
        const c1 = 1.70158, c3 = c1 + 1;
        return 1 + c3 * Math.pow(p - 1, 3) + c1 * Math.pow(p - 1, 2);
    };
    const out3 = (p) => 1 - Math.pow(1 - clamp(p, 0, 1), 3);
    function bounce(p) {
        p = clamp(p, 0, 1);
        const n = 7.5625, d = 2.75;
        if (p < 1 / d) return n * p * p;
        if (p < 2 / d) return n * (p -= 1.5 / d) * p + 0.75;
        if (p < 2.5 / d) return n * (p -= 2.25 / d) * p + 0.9375;
        return n * (p -= 2.625 / d) * p + 0.984375;
    }
    /**
     * How far along coming in (enter 0 → 1) and going out (leave 0 → 1) moves the card: dx, dy in card widths and
     * heights, sx, sy its scale, alpha.
     */
    function motion(anim, pos, enter, leave) {
        const side = pos === 'c' || pos.charAt(1) === 'c' ? 0 : pos.charAt(1) === 'l' ? -1 : 1;
        const top = pos.charAt(0) === 't';
        const o = { dx: 0, dy: 0, sx: 1, sy: 1, alpha: clamp(enter * 2.5, 0, 1) * (1 - leave) };
        if (anim === 'slide') {
            const dir = side || -1;
            o.dx = dir * (1 - out3(enter)) * 1.15 + dir * Math.pow(leave, 2) * 1.15;
            o.alpha = clamp(enter * 4, 0, 1) * (1 - leave * leave);
        } else if (anim === 'rise') {
            const dir = top ? -1 : 1;
            o.dy = dir * ((1 - back(enter)) * 0.9 + Math.pow(leave, 2) * 0.6);
        } else if (anim === 'pop') {
            o.sx = o.sy = (0.35 + 0.65 * back(enter)) * (1 - 0.25 * leave);
        } else if (anim === 'drop') {
            o.dy = -(1 - bounce(enter)) * 1.4 + Math.pow(leave, 2) * 0.6;
            o.alpha = clamp(enter * 6, 0, 1) * (1 - leave);
        } else if (anim === 'flip') {
            o.sx = Math.max(0.02, Math.sin(out3(enter) * Math.PI / 2)) * Math.max(0.02, 1 - leave);
            o.alpha = clamp(enter * 3, 0, 1) * (1 - leave * 0.5);
        } else {
            o.alpha = out3(enter) * (1 - leave);
        }
        return o;
    }
    /** A light passing over the card once it is in. */
    function sheen(g, w, h, local) {
        const p = (local - 0.7) / 0.9;
        if (p <= 0 || p >= 1) return;
        g.save();
        S.rr(g, 0, 0, w, h, 20);
        g.clip();
        const x = -w * 0.4 + p * w * 1.8;
        const gr = g.createLinearGradient(x - 60, 0, x + 60, h);
        gr.addColorStop(0, 'rgba(255,255,255,0)');
        gr.addColorStop(0.5, 'rgba(255,255,255,0.22)');
        gr.addColorStop(1, 'rgba(255,255,255,0)');
        g.fillStyle = gr;
        g.fillRect(0, 0, w, h);
        g.restore();
    }
    /** The card's body: a rounded panel with a soft shadow and a hairline edge. */
    function panel(g, w, h, r, P) {
        g.save();
        g.shadowColor = 'rgba(0,0,0,.32)';
        g.shadowBlur = 26;
        g.shadowOffsetY = 8;
        S.rr(g, 0, 0, w, h, r);
        g.fillStyle = P.card;
        g.fill();
        g.restore();
        g.save();
        S.rr(g, 0.5, 0.5, w - 1, h - 1, r);
        g.strokeStyle = P.edge;
        g.lineWidth = 1;
        g.stroke();
        g.restore();
    }
    /** A pill with words in it at (x, y): returns its width. */
    function pill(g, x, y, h, text, bg, ink, f) {
        g.font = f;
        const w = g.measureText(text).width + h * 0.9;
        S.rr(g, x, y, w, h, h / 2);
        g.fillStyle = bg;
        g.fill();
        g.fillStyle = ink;
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(text, x + h * 0.45, y + h / 2 + 1);
        return w;
    }

    const opts = (list, cur) => list.map(([v, l]) => '<option value="' + Meet.esc(String(v)) + '"' + (String(v) === String(cur) ? ' selected' : '') + '>' + Meet.esc(l) + '</option>').join('');

    Meet.onscreen = { ANIMS, LOOKS, POS, SIZES, SCALE, palette, inkOn, fit, wrap, picture, avatar, place, motion, sheen, panel, pill, opts };
})();
