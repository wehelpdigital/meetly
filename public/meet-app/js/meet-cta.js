/*
 * Meetly meeting room: calls to action (window.Meet.cta). Animated pop-ups
 * on the stage that ask people to subscribe (the button gets clicked and the
 * bell rings), like, comment, follow you on social media or visit your
 * website, or say anything you like. A host adds as many as they want, each
 * with its own words, look and timing, and runs them on a loop (every few
 * minutes, or at random times around that) or shows one now. Several can run
 * at once: two on screen together stack up.
 *
 * The room's stage JSON (meet-stage.js) gains:
 *
 *   ctas: [{id, t: subscribe|like|comment|follow|website|custom,
 *           title, sub, handle, url, nets: [network keys], icon (emoji), like: bool (subscribe: Like first),
 *           logo: ''|brand|own (the brand's logo from Settings › Brand, or one uploaded for it;
 *           none set: a Subscribe shows the brand's, the others none), logoImg: {mid, src} (own),
 *           pos: bl|bc|br|tl|tc|tr|c, size: s|m|l, look: light|dark|brand, sound: bool,
 *           every (minutes), random: bool, dur (seconds), first (minutes),
 *           run: {since (stage clock), seed} while on a loop,
 *           once: stage time it was shown "now"}]                       12 at most
 *
 * Nothing fires a timer: every browser works out the same moments from the
 * room's stage clock and the loop's seed (the random gaps too), so everyone
 * sees the same pop-up at the same time, the recording has it, it keeps
 * going when a host reloads, and two hosts never double it. The sounds (a
 * click, the bell) play in each browser as the pop-up does its thing.
 * A logo pops in with each one: in Subscribe's avatar, at the end of a
 * Like, Comment or own card, above a Follow and beside a Website.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    if (!S) return;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const MAX = 12;
    const TAU = Math.PI * 2;

    // ------------------------------------------------------------------
    // The kinds, the networks, the choices
    // ------------------------------------------------------------------

    const TYPES = {
        subscribe: { label: 'Subscribe', icon: 'bx-bell-plus', colour: '#ff0033', min: 6, dur: 9, pos: 'bl' },
        like: { label: 'Like', icon: 'bx-like', colour: '#1a73e8', min: 5, dur: 7, pos: 'bl' },
        comment: { label: 'Comment', icon: 'bx-comment-dots', colour: '#14b8a6', min: 5, dur: 8, pos: 'bl' },
        follow: { label: 'Follow us', icon: 'bx-user-plus', colour: '#d62976', min: 5, dur: 9, pos: 'br' },
        website: { label: 'Website', icon: 'bx-globe', colour: '#6e5bff', min: 5, dur: 8, pos: 'bc' },
        custom: { label: 'Your own', icon: 'bx-star', colour: '#f59e0b', min: 5, dur: 8, pos: 'bl' },
    };
    const NETS = {
        youtube: ['YouTube', '#ff0000'],
        instagram: ['Instagram', '#d62976'],
        tiktok: ['TikTok', '#111111'],
        facebook: ['Facebook', '#1877f2'],
        x: ['X', '#111111'],
        linkedin: ['LinkedIn', '#0a66c2'],
        twitch: ['Twitch', '#9146ff'],
        spotify: ['Spotify', '#1db954'],
        podcasts: ['Apple Podcasts', '#a23fd6'],
        web: ['Website', '#6e5bff'],
    };
    const POS = [['bl', 'Bottom left'], ['bc', 'Bottom centre'], ['br', 'Bottom right'], ['tl', 'Top left'], ['tc', 'Top centre'], ['tr', 'Top right'], ['c', 'Centre']];
    const SIZES = { s: 0.8, m: 1, l: 1.25 };
    const LOOKS = [['light', 'Light card'], ['dark', 'Dark card'], ['brand', 'Brand colour']];
    const EVERY = [1, 2, 3, 5, 10, 15, 20, 30];
    const DURS = [5, 6, 8, 10, 12, 15, 20];
    const FIRSTS = [[0, 'Right away'], [1, '1 minute'], [2, '2 minutes'], [5, '5 minutes'], [10, '10 minutes'], [15, '15 minutes']];

    const brandName = () => ((Meet.brandColors && Meet.brandColors().name) || (Meet.C.brand && Meet.C.brand.name) || '').trim();
    const handleOf = (name) => '@' + (String(name || 'yourname').toLowerCase().replace(/[^a-z0-9]+/g, '') || 'yourname').slice(0, 24);
    function defaults(t) {
        const T = TYPES[t];
        const base = { t, pos: T.pos, size: 'm', look: 'light', sound: true, every: 5, random: true, dur: T.dur, first: 1 };
        const name = brandName();
        if (t === 'subscribe') return Object.assign(base, { title: name || 'My channel', sub: 'New episodes every week', like: true, logo: 'brand' });
        if (t === 'like') return Object.assign(base, { title: 'Enjoying the show?', sub: 'Hit like, it really helps' });
        if (t === 'comment') return Object.assign(base, { title: 'Leave a comment', sub: 'Tell us what you think below' });
        if (t === 'follow') return Object.assign(base, { title: 'Follow us', handle: handleOf(name), nets: ['youtube', 'instagram', 'tiktok', 'facebook'] });
        if (t === 'website') return Object.assign(base, { title: 'Visit us at', url: 'yourwebsite.com' });
        return Object.assign(base, { icon: '🎧', title: 'Listen wherever you get podcasts', sub: 'Search for us by name' });
    }

    const ctas = () => (Array.isArray(S.scene.ctas) ? S.scene.ctas.filter((c) => c && TYPES[c.t]) : []);
    const durOf = (c) => clamp(Number(c.dur) || TYPES[c.t].dur, TYPES[c.t].min, 30);
    const str = (v, n) => String(v === undefined || v === null ? '' : v).slice(0, n || 80);

    // ------------------------------------------------------------------
    // When: the same moments in every browser, from the stage clock
    // ------------------------------------------------------------------

    const hash = (seed, k) => {
        const x = Math.sin(seed * 12.9898 + k * 78.233 + 0.5) * 43758.5453;
        return x - Math.floor(x);
    };
    const plan = new Map(); // cta id -> {sig, k, start}: where the loop got to (walking it again each frame would be wasted)
    /** The loop's latest show at or before t (start), and the one after it (next). */
    function schedule(c, t) {
        const r = c.run;
        if (!r) return null;
        let since = Number(r.since) || 0;
        if (since > t + 2) since = 0; // the stage clock started again (a new session): the loop starts again too
        const dur = durOf(c);
        const every = clamp(Number(c.every) || 5, 0.5, 120) * 60;
        const seed = Number(r.seed) || 1;
        const gap = (k) => Math.max(dur + 4, c.random ? every * (0.5 + hash(seed, k)) : every);
        const sig = [since, seed, every, c.random ? 1 : 0, c.first, dur].join('|');
        let p = plan.get(c.id);
        if (!p || p.sig !== sig || p.start > t) p = { sig, k: 0, start: since + Math.max(8, (Number(c.first) || 0) * 60) };
        for (let i = 0; i < 100000 && p.start + gap(p.k) <= t; i++) {
            p.start += gap(p.k);
            p.k++;
        }
        plan.set(c.id, p);
        return p.start > t ? { start: null, next: p.start } : { start: p.start, next: p.start + gap(p.k) };
    }
    /** When the pop-up on screen now started, or null. */
    function showing(c, t) {
        const dur = durOf(c);
        const once = Number(c.once);
        if (once && once <= t && t < once + dur) return once;
        const s = schedule(c, t);
        return s && s.start !== null && t < s.start + dur ? s.start : null;
    }

    // ------------------------------------------------------------------
    // Drawing helpers (design pixels: a 720-high stage, scaled)
    // ------------------------------------------------------------------

    const rr = (g, x, y, w, h, r) => S.rr(g, x, y, w, h, r);
    const font = (w, px) => S.font(w, px);
    const ease = (p) => 1 - Math.pow(1 - clamp(p, 0, 1), 3);
    const inOut = (p) => {
        p = clamp(p, 0, 1);
        return p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2;
    };
    const back = (p) => {
        p = clamp(p, 0, 1);
        const c1 = 1.70158, c3 = c1 + 1;
        return 1 + c3 * Math.pow(p - 1, 3) + c1 * Math.pow(p - 1, 2);
    };
    const bump = (x, d) => (x >= 0 && x <= d ? Math.sin(Math.PI * x / d) : 0);
    function inkOn(hex) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return '#ffffff';
        const n = parseInt(m[1], 16);
        const lin = (c) => (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
        const l = 0.2126 * lin((n >> 16 & 255) / 255) + 0.7152 * lin((n >> 8 & 255) / 255) + 0.0722 * lin((n & 255) / 255);
        return l > 0.45 ? '#0f1024' : '#ffffff';
    }
    function palette(look) {
        const b = Meet.brandColors ? Meet.brandColors() : { primary: '#6e5bff', accent: '#ff5c4d' };
        const primary = b.primary || '#6e5bff';
        if (look === 'dark') return { card: 'rgba(17,19,40,0.95)', ink: '#ffffff', sub: '#b4b8d6', soft: 'rgba(255,255,255,0.12)', accent: primary, accentText: '#ffffff', primary, onPrimary: inkOn(primary), edge: 'rgba(255,255,255,0.10)', doneBg: '#363a58', doneInk: '#ffffff', webTile: primary };
        if (look === 'brand') {
            const ink = inkOn(primary);
            const dark = ink !== '#ffffff';
            return { card: primary, ink, sub: dark ? 'rgba(15,16,36,0.72)' : 'rgba(255,255,255,0.82)', soft: dark ? 'rgba(15,16,36,0.10)' : 'rgba(255,255,255,0.20)', accent: ink, accentText: ink, primary: dark ? '#0f1024' : '#ffffff', onPrimary: dark ? '#ffffff' : primary, edge: 'rgba(255,255,255,0.18)', doneBg: '#ffffff', doneInk: '#0f1024', webTile: '#0f1024' };
        }
        return { card: '#ffffff', ink: '#0f1024', sub: '#5f6590', soft: '#eef0f7', accent: primary, accentText: primary, primary, onPrimary: inkOn(primary), edge: 'rgba(15,16,36,0.06)', doneBg: '#e6e8f0', doneInk: '#0f1024', webTile: primary };
    }
    function fit(g, text, max) {
        text = String(text || '');
        if (g.measureText(text).width <= max) return text;
        let s = text;
        while (s.length > 1 && g.measureText(s + '…').width > max) s = s.slice(0, -1);
        return s.trimEnd() + '…';
    }
    function textW(g, f, text, max) {
        g.font = f;
        return Math.min(max, g.measureText(String(text || '')).width);
    }

    // ------------------------------------------------------------------
    // The logo: the brand's (Settings › Brand) or one uploaded for the pop-up
    // ------------------------------------------------------------------

    /** Which logo a pop-up shows: '' | brand | own (a Subscribe from before there was a choice keeps the brand's). */
    const logoMode = (c) => (c.logo === undefined || c.logo === null ? (c.t === 'subscribe' ? 'brand' : '') : ['brand', 'own'].includes(c.logo) ? c.logo : '');
    const pictures = new Map();
    function picture(src) {
        let img = pictures.get(src);
        if (!img) {
            img = new Image();
            img.crossOrigin = 'anonymous'; // a logo without CORS stays out instead of breaking the recording
            img.decoding = 'async';
            img.src = src;
            pictures.set(src, img);
            if (pictures.size > 30) pictures.delete(pictures.keys().next().value);
        }
        return img.complete && img.naturalWidth ? img : null;
    }
    const lastLogo = new Map(); // cta id -> the logo it last showed: kept on while a renewed link loads
    /** The pop-up's logo once it has loaded, or null. */
    function logoOf(c) {
        const mode = logoMode(c);
        if (mode === 'brand') return (Meet.brandColors && Meet.brandColors().logo) || null;
        if (mode !== 'own' || !c.logoImg || !c.logoImg.src) return null;
        const img = picture(String(c.logoImg.src));
        if (img) lastLogo.set(c.id, img);
        return img || lastLogo.get(c.id) || null;
    }
    const plates = new WeakMap();
    /** What goes behind a logo: white, or dark for a light logo on a see-through background (white words, say). */
    function plateOf(img) {
        let bg = plates.get(img);
        if (bg) return bg;
        bg = '#ffffff';
        try {
            const n = 24, cv = document.createElement('canvas');
            cv.width = cv.height = n;
            const x = cv.getContext('2d', { willReadFrequently: true });
            x.drawImage(img, 0, 0, n, n);
            const d = x.getImageData(0, 0, n, n).data;
            let solid = 0, clear = 0, light = 0;
            for (let i = 0; i < d.length; i += 4) {
                if (d[i + 3] < 40) {
                    clear++;
                    continue;
                }
                solid++;
                if (0.2126 * d[i] + 0.7152 * d[i + 1] + 0.0722 * d[i + 2] > 215) light++;
            }
            if (clear > n * n * 0.15 && solid && light / solid > 0.7) bg = '#15172e';
        } catch (e) { /* a picture the page can't read: white */ }
        plates.set(img, bg);
        return bg;
    }
    /** The logo's plate, maxH high and at most maxW wide, the logo fitted in it: {img, w, h, iw, ih, bg} or null. */
    function logoBox(c, maxW, maxH, pad) {
        const img = logoOf(c);
        if (!img) return null;
        const k = Math.min((maxW - pad * 2) / img.naturalWidth, (maxH - pad * 2) / img.naturalHeight);
        const iw = img.naturalWidth * k, ih = img.naturalHeight * k;
        return { img, iw, ih, w: Math.max(maxH, iw + pad * 2), h: maxH, bg: plateOf(img) };
    }
    /** The logo on its plate, top left at (x, y): it pops in at `at` seconds with a wobble, then a shine passes over it. */
    function drawLogo(g, P, b, x, y, local, at, round) {
        const p = (local - at) / 0.5;
        if (p <= 0) return;
        const wob = Math.sin(p * 8) * 0.14 * Math.max(0, 1 - p / 1.4);
        g.save();
        g.globalAlpha *= clamp(p * 3, 0, 1);
        g.translate(x + b.w / 2, y + b.h / 2);
        g.rotate(wob);
        g.scale(back(p), back(p));
        g.save();
        g.shadowColor = 'rgba(0,0,0,.2)';
        g.shadowBlur = 8;
        g.shadowOffsetY = 2;
        if (round) {
            g.beginPath();
            g.arc(0, 0, b.h / 2, 0, TAU);
        } else {
            rr(g, -b.w / 2, -b.h / 2, b.w, b.h, Math.min(14, b.h * 0.27));
        }
        g.fillStyle = b.bg;
        g.fill();
        g.restore();
        if (b.bg === P.card) {
            g.strokeStyle = 'rgba(15,16,36,0.10)';
            g.lineWidth = 1;
            g.stroke();
        }
        g.clip();
        g.drawImage(b.img, -b.iw / 2, -b.ih / 2, b.iw, b.ih);
        const sp = (local - at - 0.6) / 0.55;
        if (sp > 0 && sp < 1) {
            const sx = -b.w / 2 - 30 + sp * (b.w + 60);
            const gr = g.createLinearGradient(sx - 26, 0, sx + 26, 0);
            gr.addColorStop(0, 'rgba(255,255,255,0)');
            gr.addColorStop(0.5, 'rgba(255,255,255,0.55)');
            gr.addColorStop(1, 'rgba(255,255,255,0)');
            g.fillStyle = gr;
            g.fillRect(-b.w / 2, -b.h / 2, b.w, b.h);
        }
        g.restore();
    }

    /** The classic arrow pointer, its tip at (x, y). */
    function pointer(g, x, y, s, alpha) {
        if (alpha <= 0.01) return;
        g.save();
        g.globalAlpha *= alpha;
        g.translate(x, y);
        g.scale(s, s);
        g.beginPath();
        g.moveTo(0, 0);
        g.lineTo(0, 19);
        g.lineTo(4.6, 14.6);
        g.lineTo(8, 22.2);
        g.lineTo(11.4, 20.8);
        g.lineTo(8.1, 13.4);
        g.lineTo(14, 13.4);
        g.closePath();
        g.shadowColor = 'rgba(0,0,0,.35)';
        g.shadowBlur = 4;
        g.shadowOffsetY = 1.5;
        g.fillStyle = '#ffffff';
        g.fill();
        g.shadowColor = 'transparent';
        g.lineWidth = 1.4;
        g.lineJoin = 'round';
        g.strokeStyle = '#111111';
        g.stroke();
        g.restore();
    }
    function ripple(g, x, y, lt) {
        if (lt < 0 || lt > 0.45) return;
        g.save();
        g.globalAlpha *= 0.55 * (1 - lt / 0.45);
        g.strokeStyle = '#ffffff';
        g.lineWidth = 3;
        g.beginPath();
        g.arc(x, y, 6 + lt * 60, 0, TAU);
        g.stroke();
        g.restore();
    }
    /** Little pieces thrown out of a point (the same every time). */
    function burst(g, x, y, lt, r, colours) {
        if (lt < 0 || lt > 0.8) return;
        g.save();
        for (let i = 0; i < 14; i++) {
            const a = i / 14 * TAU + hash(3, i) * 0.4, d = r * (0.6 + ease(lt / 0.8) * (0.9 + hash(5, i) * 0.6));
            g.globalAlpha = 1 - lt / 0.8;
            g.fillStyle = colours[i % colours.length];
            g.beginPath();
            g.arc(x + Math.cos(a) * d, y + Math.sin(a) * d, 2.4 + hash(7, i) * 2, 0, TAU);
            g.fill();
        }
        g.restore();
    }
    function bellIcon(g, x, y, s, colour, filled, swing) {
        g.save();
        g.translate(x, y - 10 * s);
        g.rotate(swing || 0);
        g.translate(0, 10 * s);
        g.scale(s, s);
        g.beginPath();
        g.moveTo(-8.5, 5);
        g.lineTo(-8.5, -1);
        g.bezierCurveTo(-8.5, -7.6, -4.8, -10.6, 0, -10.6);
        g.bezierCurveTo(4.8, -10.6, 8.5, -7.6, 8.5, -1);
        g.lineTo(8.5, 5);
        g.lineTo(10.6, 7.6);
        g.lineTo(-10.6, 7.6);
        g.closePath();
        g.lineJoin = 'round';
        g.lineWidth = 2.1;
        g.strokeStyle = colour;
        g.fillStyle = colour;
        if (filled) g.fill();
        else g.stroke();
        g.beginPath();
        g.arc(0, 10.4, 2.6, 0, Math.PI);
        g.fill();
        g.beginPath();
        g.arc(0, -11.4, 1.7, 0, TAU);
        g.fill();
        g.restore();
    }
    function thumbIcon(g, x, y, s, colour, filled) {
        g.save();
        g.translate(x, y);
        g.scale(s, s);
        g.lineJoin = 'round';
        g.lineWidth = 2;
        g.strokeStyle = colour;
        g.fillStyle = colour;
        rr(g, -11, -1, 5, 12, 1.2);
        if (filled) g.fill();
        else g.stroke();
        g.beginPath();
        g.moveTo(-3.5, 11);
        g.lineTo(-3.5, -1);
        g.lineTo(0.5, -9);
        g.quadraticCurveTo(2, -11.4, 3.6, -10);
        g.quadraticCurveTo(5, -8.4, 4, -5);
        g.lineTo(3, -2);
        g.lineTo(9, -2);
        g.quadraticCurveTo(11.6, -2, 11.1, 1);
        g.lineTo(9.6, 8.8);
        g.quadraticCurveTo(9.1, 11, 7, 11);
        g.closePath();
        if (filled) g.fill();
        else g.stroke();
        g.restore();
    }
    function checkIcon(g, x, y, s, colour) {
        g.save();
        g.translate(x, y);
        g.scale(s, s);
        g.beginPath();
        g.moveTo(-6, 0);
        g.lineTo(-2, 4.5);
        g.lineTo(6.5, -4.5);
        g.lineWidth = 2.6;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.strokeStyle = colour;
        g.stroke();
        g.restore();
    }
    function globe(g, x, y, r, colour, lw) {
        g.save();
        g.strokeStyle = colour;
        g.lineWidth = lw;
        g.beginPath();
        g.arc(x, y, r, 0, TAU);
        g.stroke();
        g.beginPath();
        g.ellipse(x, y, r * 0.45, r, 0, 0, TAU);
        g.stroke();
        g.beginPath();
        g.moveTo(x - r, y);
        g.lineTo(x + r, y);
        g.moveTo(x - r * 0.86, y - r * 0.5);
        g.lineTo(x + r * 0.86, y - r * 0.5);
        g.moveTo(x - r * 0.86, y + r * 0.5);
        g.lineTo(x + r * 0.86, y + r * 0.5);
        g.stroke();
        g.restore();
    }

    /** A network's tile: its colour and a white mark, s wide, centred on (0, 0). */
    function netTile(g, key, s, P) {
        const tile = (fill) => {
            g.fillStyle = fill;
            rr(g, -s / 2, -s / 2, s, s, s * 0.26);
            g.fill();
        };
        g.save();
        g.lineCap = 'round';
        g.lineJoin = 'round';
        if (key === 'youtube') {
            tile('#ff0000');
            g.fillStyle = '#ffffff';
            rr(g, -0.3 * s, -0.21 * s, 0.6 * s, 0.42 * s, 0.12 * s);
            g.fill();
            g.fillStyle = '#ff0000';
            g.beginPath();
            g.moveTo(-0.07 * s, -0.11 * s);
            g.lineTo(0.13 * s, 0);
            g.lineTo(-0.07 * s, 0.11 * s);
            g.closePath();
            g.fill();
        } else if (key === 'instagram') {
            const gr = g.createLinearGradient(-s / 2, s / 2, s / 2, -s / 2);
            gr.addColorStop(0, '#feda75');
            gr.addColorStop(0.3, '#fa7e1e');
            gr.addColorStop(0.6, '#d62976');
            gr.addColorStop(0.82, '#962fbf');
            gr.addColorStop(1, '#4f5bd5');
            tile(gr);
            g.strokeStyle = '#ffffff';
            g.lineWidth = 0.07 * s;
            rr(g, -0.26 * s, -0.26 * s, 0.52 * s, 0.52 * s, 0.15 * s);
            g.stroke();
            g.beginPath();
            g.arc(0, 0, 0.12 * s, 0, TAU);
            g.stroke();
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.arc(0.15 * s, -0.15 * s, 0.035 * s, 0, TAU);
            g.fill();
        } else if (key === 'tiktok') {
            tile('#111111');
            const note = (dx, dy, colour) => {
                g.strokeStyle = colour;
                g.lineWidth = 0.085 * s;
                g.beginPath();
                g.moveTo(0.05 * s + dx, -0.27 * s + dy);
                g.lineTo(0.05 * s + dx, 0.1 * s + dy);
                g.stroke();
                g.beginPath();
                g.arc(-0.06 * s + dx, 0.1 * s + dy, 0.105 * s, 0, TAU);
                g.stroke();
                g.beginPath();
                g.moveTo(0.05 * s + dx, -0.27 * s + dy);
                g.quadraticCurveTo(0.1 * s + dx, -0.12 * s + dy, 0.23 * s + dx, -0.12 * s + dy);
                g.stroke();
            };
            note(-0.028 * s, -0.022 * s, '#25f4ee');
            note(0.028 * s, 0.022 * s, '#fe2c55');
            note(0, 0, '#ffffff');
        } else if (key === 'facebook') {
            tile('#1877f2');
            g.fillStyle = '#ffffff';
            g.font = font(800, 0.74 * s);
            g.textAlign = 'center';
            g.textBaseline = 'alphabetic';
            g.fillText('f', 0.05 * s, 0.3 * s);
        } else if (key === 'x') {
            tile('#111111');
            g.strokeStyle = '#ffffff';
            g.lineWidth = 0.1 * s;
            g.lineCap = 'butt';
            g.beginPath();
            g.moveTo(-0.2 * s, -0.22 * s);
            g.lineTo(0.2 * s, 0.22 * s);
            g.stroke();
            g.lineWidth = 0.045 * s;
            g.beginPath();
            g.moveTo(0.2 * s, -0.22 * s);
            g.lineTo(-0.2 * s, 0.22 * s);
            g.stroke();
        } else if (key === 'linkedin') {
            tile('#0a66c2');
            g.fillStyle = '#ffffff';
            g.font = font(800, 0.5 * s);
            g.textAlign = 'center';
            g.textBaseline = 'alphabetic';
            g.fillText('in', 0, 0.18 * s);
        } else if (key === 'twitch') {
            tile('#9146ff');
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.moveTo(-0.22 * s, -0.28 * s);
            g.lineTo(0.26 * s, -0.28 * s);
            g.lineTo(0.26 * s, 0.08 * s);
            g.lineTo(0.1 * s, 0.24 * s);
            g.lineTo(-0.02 * s, 0.24 * s);
            g.lineTo(-0.12 * s, 0.33 * s);
            g.lineTo(-0.12 * s, 0.24 * s);
            g.lineTo(-0.22 * s, 0.24 * s);
            g.closePath();
            g.fill();
            g.fillStyle = '#9146ff';
            g.fillRect(-0.05 * s, -0.17 * s, 0.065 * s, 0.17 * s);
            g.fillRect(0.09 * s, -0.17 * s, 0.065 * s, 0.17 * s);
        } else if (key === 'spotify') {
            tile('#1db954');
            g.strokeStyle = '#111111';
            for (let i = 0; i < 3; i++) {
                g.lineWidth = (0.075 - i * 0.012) * s;
                g.beginPath();
                g.moveTo((-0.25 + i * 0.045) * s, (-0.1 + i * 0.13) * s);
                g.quadraticCurveTo(0, (-0.21 + i * 0.13) * s, (0.25 - i * 0.045) * s, (-0.04 + i * 0.13) * s);
                g.stroke();
            }
        } else if (key === 'podcasts') {
            const gr = g.createLinearGradient(0, -s / 2, 0, s / 2);
            gr.addColorStop(0, '#f452ff');
            gr.addColorStop(1, '#832bc1');
            tile(gr);
            g.fillStyle = '#ffffff';
            g.strokeStyle = '#ffffff';
            g.beginPath();
            g.arc(0, -0.05 * s, 0.075 * s, 0, TAU);
            g.fill();
            rr(g, -0.045 * s, 0.06 * s, 0.09 * s, 0.24 * s, 0.045 * s);
            g.fill();
            g.lineWidth = 0.055 * s;
            for (const r of [0.17, 0.29]) {
                g.beginPath();
                g.arc(0, -0.05 * s, r * s, 0.72 * Math.PI, 2.28 * Math.PI);
                g.stroke();
            }
        } else {
            tile(P.webTile);
            globe(g, 0, 0, 0.27 * s, '#ffffff', 0.055 * s);
        }
        g.restore();
    }

    /** Title over subtitle, left-aligned at x, centred on the card's height h (sub may be empty). */
    function titles(g, P, x, h, title, sub, maxW, enter) {
        const e = ease(enter);
        g.save();
        g.globalAlpha *= e;
        g.translate((1 - e) * -14, 0);
        g.textAlign = 'left';
        g.textBaseline = 'alphabetic';
        g.fillStyle = P.ink;
        g.font = font(800, 21);
        const both = !!String(sub || '').trim();
        g.fillText(fit(g, title, maxW), x, both ? h / 2 - 3 : h / 2 + 7.5);
        if (both) {
            g.fillStyle = P.sub;
            g.font = font(500, 14.5);
            g.fillText(fit(g, sub, maxW), x, h / 2 + 18);
        }
        g.restore();
    }
    const titlesW = (g, c, max) => Math.max(textW(g, font(800, 21), c.title, max), textW(g, font(500, 14.5), c.sub, max), 40);

    /** A shine passing over the card once as it arrives. */
    function sheen(g, w, h, local) {
        const p = (local - 0.45) / 0.8;
        if (p <= 0 || p >= 1) return;
        const x = -w * 0.3 + p * w * 1.6;
        const gr = g.createLinearGradient(x - 60, 0, x + 60, 0);
        gr.addColorStop(0, 'rgba(255,255,255,0)');
        gr.addColorStop(0.5, 'rgba(255,255,255,0.32)');
        gr.addColorStop(1, 'rgba(255,255,255,0)');
        g.save();
        rr(g, 0, 0, w, h, 22);
        g.clip();
        g.fillStyle = gr;
        g.fillRect(0, 0, w, h);
        g.restore();
    }

    /** The pointer's way from target to target: [{x, y, at}] arrival times; it clicks just after arriving. */
    function pointerAt(stops, from, to, local) {
        const MOVE = 0.45;
        let x = from[0], y = from[1], alpha = 0, press = 0;
        if (!stops.length) return null;
        alpha = clamp((local - (stops[0].at - MOVE - 0.2)) / 0.2, 0, 1);
        let prev = from;
        for (const s of stops) {
            const p = inOut((local - (s.at - MOVE)) / MOVE);
            if (local < s.at - MOVE) break;
            x = prev[0] + (s.x - prev[0]) * p;
            y = prev[1] + (s.y - prev[1]) * p;
            press = Math.max(press, bump(local - s.at - 0.02, 0.18));
            prev = [s.x, s.y];
        }
        const last = stops[stops.length - 1];
        const away = (local - (last.at + 0.55)) / 0.5;
        if (away > 0) {
            const p = inOut(away);
            x = last.x + (to[0] - last.x) * p;
            y = last.y + (to[1] - last.y) * p;
            alpha *= 1 - clamp(away, 0, 1);
        }
        return { x, y, alpha, s: 1.25 * (1 - 0.14 * press) };
    }

    // ------------------------------------------------------------------
    // The pop-ups: layout(g, c, P) in design pixels, then draw(g, c, L, local, D, P)
    // ------------------------------------------------------------------

    const KINDS = {};

    KINDS.subscribe = {
        layout(g, c) {
            const pad = 14, lg = logoBox(c, 110, 56, 8), av = lg ? lg.w : 56, tx = pad + av + 12;
            const tw = titlesW(g, c, 240);
            const subW = textW(g, font(800, 15), 'SUBSCRIBED', 300) + 52;
            let x = tx + tw + 18;
            const like = c.like !== false ? { x, w: 54 } : null;
            if (like) x += 62;
            const sub = { x, w: subW };
            const bell = { x: x + subW + 8, w: 44 };
            const w = bell.x + 44 + pad, h = 84;
            const order = (like ? [like] : []).concat([sub, bell]);
            order.forEach((b, i) => (b.at = 1.05 + i * 0.85));
            return { w, h, pad, av, lg, tx, tw, like, sub, bell, order };
        },
        cues(c, L) {
            return [[0.05, 'pop']].concat(L.order.map((b) => [b.at + 0.03, 'click'])).concat([[L.bell.at + 0.08, 'ding']]);
        },
        draw(g, c, L, local, D, P) {
            const { h, pad, av, tx, tw } = L;
            const by = 20, bh = 44;
            // avatar: the logo (it pops in), or the channel's first letter
            if (L.lg) {
                drawLogo(g, P, L.lg, pad, (h - L.lg.h) / 2, local, 0.1, L.lg.w <= L.lg.h + 0.5);
            } else {
                const ax = pad + av / 2, ay = h / 2;
                g.save();
                g.beginPath();
                g.arc(ax, ay, av / 2, 0, TAU);
                g.fillStyle = P.primary;
                g.fill();
                g.fillStyle = P.onPrimary;
                g.font = font(800, 25);
                g.textAlign = 'center';
                g.textBaseline = 'middle';
                g.fillText((String(c.title || 'M').trim().charAt(0) || 'M').toUpperCase(), ax, ay + 1);
                g.restore();
            }
            titles(g, P, tx, h, c.title, c.sub, tw, (local - 0.15) / 0.4);

            const press = (bt) => 1 - 0.1 * bump(local - bt.at - 0.02, 0.22);
            // Like
            if (L.like) {
                const k = L.like, on = local >= k.at + 0.05, cx = k.x + k.w / 2;
                g.save();
                g.translate(cx, by + bh / 2);
                g.scale(press(k), press(k));
                rr(g, -k.w / 2, -bh / 2, k.w, bh, bh / 2);
                g.fillStyle = P.soft;
                g.fill();
                const pop = on ? 1 + 0.25 * bump(local - k.at - 0.05, 0.3) : 1;
                g.scale(pop, pop);
                thumbIcon(g, 0, 0, 0.95, on ? '#1a73e8' : P.ink, on);
                g.restore();
                burst(g, cx, by + bh / 2, local - k.at - 0.05, 26, ['#1a73e8', '#60a5fa', '#ffd60a', '#ff5c8a']);
            }
            // Subscribe → Subscribed
            const sb = L.sub, done = clamp((local - sb.at - 0.05) / 0.22, 0, 1);
            g.save();
            g.translate(sb.x + sb.w / 2, by + bh / 2);
            g.scale(press(sb), press(sb));
            // red Subscribe fades into the grey Subscribed (both solid, so no red edge is left)
            rr(g, -sb.w / 2, -bh / 2, sb.w, bh, bh / 2);
            if (done > 0) {
                g.globalAlpha = done;
                g.fillStyle = P.doneBg;
                g.fill();
            }
            if (done < 1) {
                g.globalAlpha = 1 - done;
                g.fillStyle = '#ff0033';
                g.fill();
            }
            g.globalAlpha = 1;
            g.textBaseline = 'middle';
            g.textAlign = 'center';
            g.font = font(800, 15);
            if (done < 1) {
                g.globalAlpha = 1 - done;
                g.fillStyle = '#ffffff';
                g.fillText('SUBSCRIBE', 0, 1);
            }
            if (done > 0) {
                g.globalAlpha = done;
                g.fillStyle = P.doneInk;
                g.fillText('SUBSCRIBED', 10, 1);
                checkIcon(g, -sb.w / 2 + 20, 0.5, 0.9, P.doneInk);
            }
            g.restore();
            // the bell: rings once clicked
            const bl = L.bell, rung = local - bl.at - 0.05, bx = bl.x + 22;
            g.save();
            g.translate(bx, by + bh / 2);
            g.scale(press(bl), press(bl));
            g.beginPath();
            g.arc(0, 0, 22, 0, TAU);
            g.fillStyle = P.soft;
            g.fill();
            const swing = rung > 0 ? Math.sin(rung * 26) * 0.55 * Math.exp(-rung * 2.1) : 0;
            bellIcon(g, 0, 1, 0.95, P.ink, rung > 0, swing);
            if (rung > 0 && rung < 1.6) {
                g.globalAlpha = 1 - rung / 1.6;
                g.strokeStyle = P.ink;
                g.lineWidth = 2;
                g.lineCap = 'round';
                for (const side of [-1, 1]) {
                    for (let i = 0; i < 2; i++) {
                        const r = 14 + i * 6 + (rung * 8 % 6);
                        g.beginPath();
                        g.arc(0, -1, r, side < 0 ? Math.PI * 0.85 : -Math.PI * 0.15, side < 0 ? Math.PI * 1.15 : Math.PI * 0.15);
                        g.stroke();
                    }
                }
            }
            if (rung > 0) {
                g.globalAlpha = 1;
                g.beginPath();
                g.arc(11, -11, 5 * back(rung / 0.3), 0, TAU);
                g.fillStyle = '#ff0033';
                g.fill();
            }
            g.restore();
            // the pointer that does the clicking
            const stops = L.order.map((bt) => ({ x: bt.x + bt.w / 2 + 2, y: by + bh / 2 + 4, at: bt.at }));
            const p = pointerAt(stops, [L.w + 40, h + 46], [L.w + 50, h + 60], local);
            if (p) {
                L.order.forEach((bt) => ripple(g, bt.x + bt.w / 2 + 2, by + bh / 2 + 4, local - bt.at - 0.02));
                pointer(g, p.x, p.y, p.s, p.alpha);
            }
            void tw;
            void D;
        },
    };

    KINDS.like = {
        layout(g, c) {
            const pad = 14, ic = 58, tx = pad + ic + 14, tw = titlesW(g, c, 300), lg = logoBox(c, 140, 58, 8);
            return { w: tx + tw + (lg ? 18 + lg.w + pad : pad + 6), h: 86, pad, ic, tx, tw, at: 1.1, lg, lx: tx + tw + 18 };
        },
        cues(c, L) {
            return [[0.05, 'pop'], [L.at + 0.03, 'click'], [L.at + 0.1, 'bubble']];
        },
        draw(g, c, L, local, D, P) {
            const cx = L.pad + L.ic / 2, cy = L.h / 2, on = local >= L.at + 0.05;
            const pop = back((local - 0.1) / 0.45) * (on ? 1 + 0.18 * bump(local - L.at - 0.05, 0.3) : 1) * (1 - 0.1 * bump(local - L.at - 0.02, 0.2));
            g.save();
            g.translate(cx, cy);
            g.scale(pop, pop);
            g.beginPath();
            g.arc(0, 0, L.ic / 2, 0, TAU);
            g.fillStyle = on ? '#1a73e8' : P.soft;
            g.fill();
            thumbIcon(g, 0, 0, 1.15, on ? '#ffffff' : P.ink, on);
            g.restore();
            burst(g, cx, cy, local - L.at - 0.05, 34, ['#1a73e8', '#60a5fa', '#ffd60a', '#ff5c8a']);
            const up = local - L.at - 0.05;
            if (up > 0 && up < 1.1) {
                g.save();
                g.globalAlpha = 1 - up / 1.1;
                g.fillStyle = '#1a73e8';
                g.font = font(800, 18);
                g.textAlign = 'center';
                g.fillText('+1', cx + 18, cy - 30 - up * 34);
                g.restore();
            }
            titles(g, P, L.tx, L.h, c.title, c.sub, L.tw, (local - 0.2) / 0.4);
            if (L.lg) drawLogo(g, P, L.lg, L.lx, (L.h - L.lg.h) / 2, local, 0.35);
            const p = pointerAt([{ x: cx + 4, y: cy + 6, at: L.at }], [L.w * 0.5, L.h + 50], [cx + 60, L.h + 60], local);
            if (p) {
                ripple(g, cx + 4, cy + 6, local - L.at - 0.02);
                pointer(g, p.x, p.y, p.s, p.alpha);
            }
            void D;
        },
    };

    KINDS.comment = {
        layout(g, c) {
            const pad = 14, ic = 60, tx = pad + ic + 14, tw = titlesW(g, c, 320), lg = logoBox(c, 140, 58, 8);
            return { w: tx + tw + (lg ? 18 + lg.w + pad : pad + 6), h: 86, pad, ic, tx, tw, lg, lx: tx + tw + 18 };
        },
        cues() {
            return [[0.12, 'bubble']];
        },
        draw(g, c, L, local, D, P) {
            const x0 = L.pad, y0 = (L.h - 50) / 2;
            // a few small comments floating up out of the bubble
            for (let j = 0; j < 4; j++) {
                const lt = local - (0.9 + j * 0.75);
                if (lt <= 0 || lt > 1.7 || local > D - 0.6) continue;
                g.save();
                g.globalAlpha = Math.min(1, lt * 4) * (1 - lt / 1.7);
                const fx = x0 + 18 + j * 9 + Math.sin(lt * 5 + j) * 5, fy = y0 - 6 - lt * 46;
                rr(g, fx, fy, 30, 18, 6);
                g.fillStyle = j % 2 ? P.primary : '#ff5c8a';
                g.fill();
                g.fillStyle = '#ffffff';
                g.font = font(800, 11);
                g.textAlign = 'center';
                g.textBaseline = 'middle';
                g.fillText(j % 2 ? '…' : '♥', fx + 15, fy + 9.5);
                g.restore();
            }
            const s = back((local - 0.08) / 0.45);
            g.save();
            g.translate(x0 + L.ic / 2, y0 + 25);
            g.scale(s, s);
            g.translate(-L.ic / 2, -25);
            rr(g, 0, 0, L.ic, 44, 14);
            g.fillStyle = P.primary;
            g.fill();
            g.beginPath();
            g.moveTo(12, 40);
            g.lineTo(10, 54);
            g.lineTo(26, 42);
            g.closePath();
            g.fill();
            g.fillStyle = P.onPrimary;
            for (let i = 0; i < 3; i++) {
                const hop = Math.max(0, Math.sin(local * 7.5 - i * 0.9)) * 4;
                g.beginPath();
                g.arc(18 + i * 12, 22 - hop, 4, 0, TAU);
                g.fill();
            }
            g.restore();
            titles(g, P, L.tx, L.h, c.title, c.sub, L.tw, (local - 0.2) / 0.4);
            if (L.lg) drawLogo(g, P, L.lg, L.lx, (L.h - L.lg.h) / 2, local, 0.35);
        },
    };

    const netsOf = (c) => (Array.isArray(c.nets) ? c.nets.filter((k) => NETS[k]) : []).slice(0, 10);
    KINDS.follow = {
        layout(g, c) {
            const pad = 18, s = 42, gap = 10;
            const nets = netsOf(c);
            const per = 5, rows = Math.ceil(nets.length / per);
            const rowW = Math.min(nets.length, per) * s + Math.max(0, Math.min(nets.length, per) - 1) * gap;
            const head = textW(g, font(800, 13), String(c.title || '').toUpperCase(), 360);
            const handle = textW(g, font(800, 27), c.handle, 360);
            const lg = logoBox(c, 200, 50, 7), top = lg ? lg.h + 12 : 0;
            const cw = Math.max(head, handle, rowW, 120, lg ? lg.w : 0);
            const h = pad + top + 14 + 10 + 30 + (rows ? 14 + rows * s + (rows - 1) * gap : 0) + pad;
            return { w: cw + pad * 2, h, pad, s, gap, nets, per, rows, lg, top };
        },
        cues(c, L) {
            return [[0.05, 'pop']].concat(L.nets.length ? [[0.55, 'bubble']] : []);
        },
        draw(g, c, L, local, D, P) {
            const cx = L.w / 2, top = L.pad + L.top;
            if (L.lg) drawLogo(g, P, L.lg, cx - L.lg.w / 2, L.pad, local, 0.08);
            g.save();
            g.textAlign = 'center';
            g.textBaseline = 'alphabetic';
            g.globalAlpha *= ease((local - 0.15) / 0.3);
            g.fillStyle = P.accentText;
            g.font = font(800, 13);
            g.fillText(fit(g, String(c.title || '').toUpperCase(), L.w - L.pad * 2), cx, top + 12);
            g.restore();
            // the handle, typed in
            const handle = String(c.handle || '');
            const typing = (local - 0.35) / Math.max(0.3, handle.length * 0.045);
            const shown = handle.slice(0, Math.floor(clamp(typing, 0, 1) * handle.length));
            g.save();
            g.font = font(800, 27);
            g.fillStyle = P.ink;
            g.textAlign = 'left';
            const full = Math.min(g.measureText(handle).width, L.w - L.pad * 2);
            const hx = cx - full / 2, hy = top + 14 + 10 + 22;
            const text = fit(g, shown, L.w - L.pad * 2);
            g.fillText(text, hx, hy);
            if (typing < 1.6 && Math.floor(local * 2.6) % 2 === 0) {
                const cw = g.measureText(text).width;
                g.fillStyle = P.accentText;
                g.fillRect(hx + cw + 2, hy - 21, 2.5, 25);
            }
            g.restore();
            // the networks pop in one by one, then hop now and then
            const y0 = top + 14 + 10 + 30 + 14;
            L.nets.forEach((key, i) => {
                const row = Math.floor(i / L.per), col = i % L.per;
                const inRow = Math.min(L.per, L.nets.length - row * L.per);
                const rowW = inRow * L.s + (inRow - 1) * L.gap;
                const x = cx - rowW / 2 + col * (L.s + L.gap) + L.s / 2;
                const y = y0 + row * (L.s + L.gap) + L.s / 2;
                const s = back((local - 0.55 - i * 0.1) / 0.4);
                if (s <= 0.01) return;
                const wave = local > 2 ? (local - 2) % 2.4 - i * 0.09 : -1;
                const hop = bump(wave, 0.34) * 7;
                g.save();
                g.translate(x, y - hop);
                g.scale(s, s);
                g.shadowColor = 'rgba(0,0,0,.22)';
                g.shadowBlur = 6;
                g.shadowOffsetY = 2;
                netTile(g, key, L.s, P);
                g.restore();
            });
            void D;
        },
    };

    KINDS.website = {
        layout(g, c) {
            const pad = 16, bar = 46, ch = 14 + 10 + bar;
            const head = textW(g, font(800, 13), String(c.title || '').toUpperCase(), 380);
            const url = textW(g, font(800, 19), c.url, 330);
            const barW = 16 + 18 + 10 + url + 16 + 34 + 6;
            const lg = logoBox(c, 130, ch, 8), cl = pad + (lg ? lg.w + 16 : 0), cw = Math.max(head, barW, 200);
            const typed = 0.4 + Math.max(0.3, String(c.url || '').length * 0.04);
            return { w: cl + cw + pad, h: pad + ch + pad, pad, bar, url, typed, at: typed + 0.75, lg, cl, cw };
        },
        cues(c, L) {
            return [[0.05, 'pop'], [L.at + 0.03, 'click']];
        },
        draw(g, c, L, local, D, P) {
            g.save();
            g.globalAlpha *= ease((local - 0.15) / 0.3);
            g.fillStyle = P.accentText;
            g.font = font(800, 13);
            g.textAlign = 'left';
            g.textBaseline = 'alphabetic';
            g.fillText(fit(g, String(c.title || '').toUpperCase(), L.cw - 4), L.cl + 4, L.pad + 12);
            g.restore();
            if (L.lg) drawLogo(g, P, L.lg, L.pad, L.pad, local, 0.1);
            const bx = L.cl, by = L.pad + 24, bw = L.cw;
            const flash = bump(local - L.at - 0.05, 0.6);
            g.save();
            rr(g, bx, by, bw, L.bar, L.bar / 2);
            g.fillStyle = P.soft;
            g.fill();
            if (flash > 0) {
                g.lineWidth = 2.5;
                g.strokeStyle = P.accentText;
                g.globalAlpha = flash;
                g.stroke();
                g.globalAlpha = 1;
            }
            // the lock
            const lx = bx + 22, ly = by + L.bar / 2;
            g.strokeStyle = P.sub;
            g.fillStyle = P.sub;
            g.lineWidth = 2;
            g.beginPath();
            g.arc(lx, ly - 3, 4.2, Math.PI, 0);
            g.stroke();
            rr(g, lx - 6, ly - 3, 12, 10, 2.5);
            g.fill();
            // the address, typed
            const url = String(c.url || '');
            const p = clamp((local - 0.4) / (L.typed - 0.4), 0, 1);
            g.font = font(800, 19);
            g.fillStyle = P.ink;
            g.textBaseline = 'middle';
            g.textAlign = 'left';
            const shown = fit(g, url.slice(0, Math.floor(p * url.length)), L.url + 2);
            g.fillText(shown, lx + 14, ly + 1);
            if (local < L.typed + 0.6 && Math.floor(local * 2.6) % 2 === 0) g.fillRect(lx + 16 + g.measureText(shown).width, ly - 11, 2.5, 22);
            // Go
            const gx = bx + bw - 23, press = 1 - 0.12 * bump(local - L.at - 0.02, 0.22);
            g.translate(gx, ly);
            g.scale(press, press);
            g.beginPath();
            g.arc(0, 0, 17, 0, TAU);
            g.fillStyle = P.primary;
            g.fill();
            g.strokeStyle = P.onPrimary;
            g.lineWidth = 2.6;
            g.lineCap = 'round';
            g.lineJoin = 'round';
            g.beginPath();
            g.moveTo(-6, 0);
            g.lineTo(6, 0);
            g.moveTo(1, -5);
            g.lineTo(6, 0);
            g.lineTo(1, 5);
            g.stroke();
            g.restore();
            const pt = pointerAt([{ x: gx + 2, y: ly + 5, at: L.at }], [gx - 40, L.h + 50], [gx + 50, L.h + 60], local);
            if (pt) {
                ripple(g, gx + 2, ly + 5, local - L.at - 0.02);
                pointer(g, pt.x, pt.y, pt.s, pt.alpha);
            }
            void D;
        },
    };

    KINDS.custom = {
        layout(g, c) {
            const pad = 14, ic = 58, tx = pad + ic + 14, tw = titlesW(g, c, 340), lg = logoBox(c, 140, 58, 8);
            return { w: tx + tw + (lg ? 18 + lg.w + pad : pad + 6), h: 86, pad, ic, tx, tw, lg, lx: tx + tw + 18 };
        },
        cues() {
            return [[0.05, 'pop']];
        },
        draw(g, c, L, local, D, P) {
            const cx = L.pad + L.ic / 2, cy = L.h / 2;
            const s = back((local - 0.08) / 0.45);
            const hop = local > 1 ? bump((local - 1) % 1.8, 0.4) * 6 : 0;
            const wig = local < 1.2 ? Math.sin(local * 18) * 0.18 * Math.max(0, 1.2 - local) : 0;
            g.save();
            g.translate(cx, cy - hop);
            g.rotate(wig);
            g.scale(s, s);
            g.beginPath();
            g.arc(0, 0, L.ic / 2, 0, TAU);
            g.fillStyle = P.soft;
            g.fill();
            g.font = '30px "Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillStyle = P.ink;
            g.fillText(str(c.icon, 8) || '⭐', 0, 2);
            g.restore();
            titles(g, P, L.tx, L.h, c.title, c.sub, L.tw, (local - 0.2) / 0.4);
            if (L.lg) drawLogo(g, P, L.lg, L.lx, (L.h - L.lg.h) / 2, local, 0.35);
            void D;
        },
    };

    // ------------------------------------------------------------------
    // On the stage (meet-stage.js S.render calls this after the sponsor)
    // ------------------------------------------------------------------

    const played = new Set();
    function playCues(c, start, local, L) {
        if (c.sound === false || !Meet.audio || !Meet.audio.playSfx) return;
        const cues = KINDS[c.t].cues(c, L);
        cues.forEach(([at, key], i) => {
            const id = c.id + '|' + start.toFixed(2) + '|' + i;
            if (local < at || played.has(id)) return;
            played.add(id);
            if (local < at + 0.5) Meet.audio.playSfx(key, key === 'ding' ? 0.75 : 0.55);
        });
        if (played.size > 400) Array.from(played).slice(0, 200).forEach((k) => played.delete(k));
    }

    S.drawCallouts = function (g, t) {
        const list = ctas();
        if (!list.length) return;
        const on = [];
        for (const c of list) {
            const start = showing(c, t);
            if (start !== null) on.push({ c, start });
        }
        if (!on.length) return;
        on.sort((a, b) => a.start - b.start);
        const W = S.W, H = S.H, unit = H / 720;
        const m = 28 * unit;
        const low = S.scene.banner && S.scene.banner.text ? H * 0.095 : 0;
        const logoTop = S.scene.logo && Meet.brandColors && Meet.brandColors().logo ? H * 0.1 : 0;
        const stack = {};
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        for (const { c, start } of on) {
            const K = KINDS[c.t];
            const P = palette(c.look);
            const k = unit * (SIZES[c.size] || 1);
            g.save();
            const L = K.layout(g, c, P);
            g.restore();
            const D = durOf(c), local = t - start;
            playCues(c, start, local, L);
            const pos = POS.some(([p]) => p === c.pos) ? c.pos : 'bl';
            const wPx = L.w * k, hPx = L.h * k;
            const off = stack[pos] || 0;
            stack[pos] = off + hPx + 14 * unit;
            const side = pos === 'c' ? 'c' : pos.charAt(1);
            const x = side === 'l' ? m : side === 'r' ? W - m - wPx : (W - wPx) / 2;
            const y = pos.charAt(0) === 't' ? m + off + (pos === 'tr' ? logoTop : 0) : pos === 'c' ? (H - hPx) / 2 - off : H - m - low - off - hPx;
            // in and out: up from the bottom, down from the top, a pop in the centre
            const pin = clamp(local / 0.55, 0, 1), pout = clamp((local - (D - 0.45)) / 0.45, 0, 1);
            const dir = pos.charAt(0) === 't' ? -1 : pos === 'c' ? 0 : 1;
            const dy = ((1 - back(pin)) * 60 + Math.pow(pout, 2) * 40) * dir;
            const sc = dir === 0 ? (0.55 + 0.45 * back(pin)) * (1 - 0.15 * pout) : 1;
            g.save();
            g.globalAlpha = clamp(pin * 2.5, 0, 1) * (1 - pout);
            g.translate(x + wPx / 2, y + hPx / 2 + dy * k);
            g.scale(k * sc, k * sc);
            g.translate(-L.w / 2, -L.h / 2);
            g.save();
            g.shadowColor = 'rgba(0,0,0,.32)';
            g.shadowBlur = 26;
            g.shadowOffsetY = 8;
            rr(g, 0, 0, L.w, L.h, 22);
            g.fillStyle = P.card;
            g.fill();
            g.restore();
            g.save();
            rr(g, 0.5, 0.5, L.w - 1, L.h - 1, 22);
            g.strokeStyle = P.edge;
            g.lineWidth = 1;
            g.stroke();
            g.restore();
            sheen(g, L.w, L.h, local);
            K.draw(g, c, L, local, D, P);
            g.restore();
        }
        g.restore();
    };

    // ------------------------------------------------------------------
    // Changing them (hosts)
    // ------------------------------------------------------------------

    const editCtas = (fn) => Meet.editScene((sc) => {
        sc.ctas = Array.isArray(sc.ctas) ? sc.ctas : [];
        fn(sc.ctas, Meet.stageT());
    });
    const byId = (list, id) => list.find((c) => c.id === id);
    let openId = null;

    function add(t) {
        if (!TYPES[t]) return;
        if (ctas().length >= MAX) {
            Meet.toast('info', 'A room keeps ' + MAX + ' calls to action at most. Remove one first.');
            return;
        }
        const c = Object.assign({ id: Meet.uid('cta') }, defaults(t));
        openId = c.id;
        editCtas((list) => list.push(c));
    }
    function setRun(id, on) {
        editCtas((list, t) => {
            const c = byId(list, id);
            if (!c) return;
            if (on) c.run = { since: Math.round(t * 100) / 100, seed: 1 + Math.floor(Math.random() * 99999) };
            else delete c.run;
        });
    }
    function showNow(id) {
        editCtas((list, t) => {
            const c = byId(list, id);
            if (c) c.once = Math.round((t + 0.15) * 100) / 100;
        });
    }
    function setAll(on) {
        editCtas((list, t) => list.forEach((c) => {
            if (on && !c.run) c.run = { since: Math.round(t * 100) / 100, seed: 1 + Math.floor(Math.random() * 99999) };
            if (!on) {
                delete c.run;
                delete c.once;
            }
        }));
    }
    async function remove(id) {
        const c = byId(ctas(), id);
        if (!c) return;
        const yes = await Meet.ask({ title: 'Remove “' + nameOf(c) + '”?', body: 'It stops showing and leaves this room’s list.', ok: 'Remove', danger: true });
        if (yes) editCtas((list) => list.splice(list.findIndex((x) => x.id === id), 1));
    }
    function duplicate(id) {
        const c = byId(ctas(), id);
        if (!c || ctas().length >= MAX) return;
        const copy = JSON.parse(JSON.stringify(c));
        copy.id = Meet.uid('cta');
        delete copy.run;
        delete copy.once;
        openId = copy.id;
        editCtas((list) => list.splice(list.findIndex((x) => x.id === id) + 1, 0, copy));
    }
    const TIMING = ['every', 'random', 'dur', 'first'];
    function setField(id, key, el) {
        editCtas((list, t) => {
            const c = byId(list, id);
            if (!c) return;
            if (key === 'net') {
                const nets = new Set(netsOf(c));
                if (nets.has(el.dataset.net)) nets.delete(el.dataset.net);
                else nets.add(el.dataset.net);
                c.nets = Object.keys(NETS).filter((k) => nets.has(k));
                return;
            }
            let v = el.type === 'checkbox' ? el.checked : el.value;
            if (key === 'logo') v = ['brand', 'own'].includes(v) ? v : '';
            else if (key === 'every' || key === 'dur' || key === 'first') v = Number(v) || 0;
            else if (key === 'icon') v = str(v.trim(), 8);
            else if (typeof v === 'string') v = str(v.trim(), key === 'url' || key === 'sub' ? 80 : 60);
            c[key] = v;
            // a new timing starts the loop again from now (its first show after "First one after")
            if (TIMING.includes(key) && c.run) c.run.since = Math.round(t * 100) / 100;
        });
    }

    const C = Meet.C;
    const canUpload = () => !!(C.ticket && window.Studio && Studio.upload && C.rec && C.rec.mediaLink);
    /** A big logo brought down to what a pop-up needs (800 × 400 at most, its see-through parts kept). */
    async function fitLogo(file) {
        if (!window.createImageBitmap || !/^image\/(png|jpeg|webp)$/.test(file.type)) return file;
        const bmp = await createImageBitmap(file);
        const k = Math.min(1, 800 / bmp.width, 400 / bmp.height);
        if (k >= 1) {
            bmp.close();
            return file;
        }
        const cv = document.createElement('canvas');
        cv.width = Math.max(1, Math.round(bmp.width * k));
        cv.height = Math.max(1, Math.round(bmp.height * k));
        cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
        bmp.close();
        const blob = await new Promise((done) => cv.toBlob(done, 'image/png'));
        return blob ? new File([blob], file.name.replace(/\.[a-z0-9]+$/i, '') + '.png', { type: 'image/png' }) : file;
    }
    /** A logo for one pop-up: into the owner's library, then its link into the pop-up (renewed like the other pictures). */
    async function uploadLogo(id, file) {
        const say = (html) => {
            const el = document.querySelector('[data-cta-logo-note="' + CSS.escape(id) + '"]');
            if (el) el.innerHTML = html;
        };
        if (!/^image\/(png|jpeg|webp|gif|svg\+xml)$/.test(file.type)) {
            Meet.toast('error', 'Pick a picture for the logo: PNG, JPG, WebP or SVG.');
            return;
        }
        const busy = (p) => say('<i class="bx bx-loader-alt bx-spin"></i> Uploading… ' + Math.round(p * 100) + '%');
        busy(0);
        try {
            file = await fitLogo(file).catch(() => file);
            const m = await Studio.upload(file, { name: file.name, source: 'upload' }, busy);
            const res = await Studio.get(C.rec.mediaLink, { id: m.id });
            const link = res && res.data;
            if (!link || !link.url) throw new Error('The logo was saved, but its link did not come back. Try again.');
            picture(link.url); // loading before it shows
            editCtas((list) => {
                const c = byId(list, id);
                if (!c) return;
                c.logo = 'own';
                c.logoImg = { mid: m.id, src: link.url };
            });
            say('');
        } catch (err) {
            say('');
            Meet.toast('error', err.message || 'The logo could not be uploaded.');
        }
    }

    // ------------------------------------------------------------------
    // The Studio panel's "Calls to action" section (meet-ui.js puts it in)
    // ------------------------------------------------------------------

    const whatOf = (c) => String((c.t === 'follow' ? c.handle : c.t === 'website' ? c.url : c.title) || '').trim();
    const nameOf = (c) => whatOf(c) || TYPES[c.t].label;
    const mmss = (s) => {
        s = Math.max(0, Math.round(s));
        return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    };
    function whenOf(c, t) {
        const kind = TYPES[c.t].label + ' · ';
        if (showing(c, t) !== null) return { text: kind + 'on screen now', live: true };
        if (!c.run) return { text: kind + 'off', live: false };
        const s = schedule(c, t);
        return { text: kind + (c.random ? '~' : '') + c.every + ' min · next in ' + mmss(s.next - t), live: false };
    }
    const opts = (list, cur) => list.map(([v, l]) => '<option value="' + esc(String(v)) + '"' + (String(v) === String(cur) ? ' selected' : '') + '>' + esc(l) + '</option>').join('');
    const field = (id, key, label, value, ph, max, col) => '<div class="' + (col || 'col-12') + '"><label class="form-label small" for="mtCta' + key + id + '">' + label + '</label><input class="form-control form-control-sm" id="mtCta' + key + id + '" data-cta-f="' + key + '" data-id="' + esc(id) + '" maxlength="' + (max || 60) + '" value="' + esc(value || '') + '" placeholder="' + esc(ph || '') + '"></div>';
    const select = (id, key, label, list, cur, col) => '<div class="' + (col || 'col-6') + '"><label class="form-label small" for="mtCta' + key + id + '">' + label + '</label><select class="form-select form-select-sm" id="mtCta' + key + id + '" data-cta-f="' + key + '" data-id="' + esc(id) + '">' + opts(list, cur) + '</select></div>';
    const toggle = (id, key, label, on) => '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtCta' + key + id + '" data-cta-f="' + key + '" data-id="' + esc(id) + '"' + (on ? ' checked' : '') + '><label class="form-check-label" for="mtCta' + key + id + '">' + label + '</label></div>';

    const LOGO_WHERE = { subscribe: 'in the round picture', follow: 'on top', website: 'beside the address' };
    /** The Logo choice: none, the brand's (Settings › Brand) or one uploaded for this pop-up. */
    function logoField(c) {
        const id = c.id, mode = logoMode(c), brand = !!(C.brand && C.brand.logoUrl);
        const opt = (v, label, off) => '<option value="' + v + '"' + (mode === v ? ' selected' : '') + (off ? ' disabled' : '') + '>' + esc(label) + '</option>';
        let h = '<div class="mt-cta-logo mt-2"><label class="form-label small mb-1" for="mtCtalogo' + esc(id) + '">Logo <span class="text-secondary">(it pops in ' + (LOGO_WHERE[c.t] || 'at the end') + ')</span></label>'
            + '<select class="form-select form-select-sm" id="mtCtalogo' + esc(id) + '" data-cta-f="logo" data-id="' + esc(id) + '">'
            + opt('', 'No logo') + opt('brand', brand ? 'My brand logo' : 'My brand logo (add one in Settings › Brand)', !brand && mode !== 'brand') + opt('own', 'A logo I upload') + '</select>';
        if (mode === 'own') {
            const src = c.logoImg && c.logoImg.src ? String(c.logoImg.src) : '';
            h += '<div class="mt-cta-logo-row">' + (src ? '<span class="mt-cta-logo-pic"><img src="' + esc(src) + '" alt=""></span>' : '')
                + (canUpload()
                    ? '<label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> ' + (src ? 'Change it' : 'Upload a logo') + '<input type="file" data-cta-logo="' + esc(id) + '" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" hidden></label>'
                    : (src ? '' : '<span class="small text-secondary">The room’s owner can upload one.</span>'))
                + '<span class="small text-secondary" data-cta-logo-note="' + esc(id) + '"></span></div>';
        } else if (mode === 'brand' && !brand) {
            h += '<div class="small text-secondary mt-1">You have no brand logo yet: add one in Settings › Brand, or upload one here.</div>';
        }
        return h + '</div>';
    }
    function editor(c) {
        const id = c.id;
        let h = '<div class="mt-cta-ed"><div class="row g-2">';
        if (c.t === 'subscribe') h += field(id, 'title', 'Channel name', c.title, 'Your channel') + field(id, 'sub', 'Line under it', c.sub, 'e.g. New episodes every week', 80);
        else if (c.t === 'follow') h += field(id, 'title', 'Words on top', c.title, 'Follow us', 40, 'col-6') + field(id, 'handle', 'Your handle', c.handle, '@yourname', 40, 'col-6');
        else if (c.t === 'website') h += field(id, 'title', 'Words on top', c.title, 'Visit us at', 40, 'col-6') + field(id, 'url', 'Website', c.url, 'yourwebsite.com', 80, 'col-6');
        else {
            if (c.t === 'custom') h += field(id, 'icon', 'Emoji', c.icon, '🎧', 8, 'col-3');
            h += field(id, 'title', 'Title', c.title, '', 60, c.t === 'custom' ? 'col-9' : 'col-12') + field(id, 'sub', 'Line under it', c.sub, '', 80);
        }
        h += '</div>';
        if (c.t === 'follow') {
            const nets = new Set(netsOf(c));
            h += '<div class="form-label small mt-2 mb-1">Where to follow you</div><div class="mt-cta-nets">'
                + Object.keys(NETS).map((k) => '<button type="button" class="mt-cta-net' + (nets.has(k) ? ' is-on' : '') + '" data-cta-f="net" data-net="' + k + '" data-id="' + esc(id) + '" aria-pressed="' + nets.has(k) + '"><span style="background:' + NETS[k][1] + '"></span>' + esc(NETS[k][0]) + '</button>').join('') + '</div>';
        }
        h += logoField(c);
        if (c.t === 'subscribe') h += '<div class="mt-switches mt-2">' + toggle(id, 'like', 'Click Like first, then Subscribe and the bell', c.like !== false) + '</div>';
        h += '<div class="row g-2 mt-1">'
            + select(id, 'pos', 'Where', POS, c.pos)
            + select(id, 'look', 'Style', LOOKS, c.look)
            + select(id, 'size', 'Size', [['s', 'Small'], ['m', 'Medium'], ['l', 'Large']], c.size)
            + select(id, 'dur', 'Stays for', DURS.filter((d) => d >= TYPES[c.t].min).map((d) => [d, d + ' seconds']), durOf(c))
            + select(id, 'every', 'Show it every', EVERY.map((m) => [m, m === 1 ? '1 minute' : m + ' minutes']), c.every)
            + select(id, 'first', 'First one after', FIRSTS, c.first)
            + '</div><div class="mt-switches mt-2">'
            + toggle(id, 'random', 'At random times (somewhere between half and one and a half of that)', !!c.random)
            + toggle(id, 'sound', 'Play its sounds' + (c.t === 'subscribe' ? ' (the click and the bell)' : ''), c.sound !== false)
            + '</div><div class="d-flex gap-1 mt-2">'
            + '<button type="button" class="btn btn-sm btn-outline-light flex-fill" data-cta-dup="' + esc(id) + '"' + (ctas().length >= MAX ? ' disabled' : '') + '><i class="bx bx-copy"></i> Duplicate</button>'
            + '<button type="button" class="btn btn-sm btn-outline-danger flex-fill" data-cta-remove="' + esc(id) + '"><i class="bx bx-trash"></i> Remove</button></div></div>';
        return h;
    }
    function row(c, t) {
        const T = TYPES[c.t], w = whenOf(c, t), open = openId === c.id;
        return '<div class="mt-cta-item' + (c.run ? ' is-run' : '') + (w.live ? ' is-live' : '') + (open ? ' is-open' : '') + '" data-cta-id="' + esc(c.id) + '">'
            + '<div class="mt-cta-row"><span class="mt-cta-ic" style="background:' + T.colour + '"><i class="bx ' + T.icon + '"></i></span>'
            + '<button type="button" class="mt-cta-main" data-cta-open="' + esc(c.id) + '" aria-expanded="' + open + '" title="' + esc(nameOf(c)) + ' (settings)"><span class="mt-cta-n">' + esc(nameOf(c)) + '</span><span class="mt-cta-when" data-cta-when="' + esc(c.id) + '">' + esc(w.text) + '</span></button>'
            + '<button type="button" class="mt-icon-btn" data-cta-now="' + esc(c.id) + '" title="Show it now, once" aria-label="Show ' + esc(nameOf(c)) + ' now"><i class="bx bx-play"></i></button>'
            + '<div class="form-check form-switch m-0" title="Run it on a loop"><input class="form-check-input" type="checkbox" data-cta-run="' + esc(c.id) + '"' + (c.run ? ' checked' : '') + ' aria-label="Run ' + esc(nameOf(c)) + ' on a loop"></div>'
            + '<i class="bx bx-chevron-down mt-cta-chev" aria-hidden="true"></i></div>'
            + (open ? editor(c) : '') + '</div>';
    }
    function panel() {
        const list = ctas(), t = Meet.stageT();
        let h = '<div class="small text-secondary mb-2">Pop-ups that ask people to subscribe, like, comment, follow you or visit your website, with their own animation. Everyone sees them and they’re in the recording. Run as many as you like, on a loop or at random times.</div>'
            + '<div class="mt-cta-types">' + Object.keys(TYPES).map((k) => '<button type="button" data-cta-add="' + k + '"' + (list.length >= MAX ? ' disabled' : '') + '><i class="bx ' + TYPES[k].icon + '" style="color:' + TYPES[k].colour + '"></i>' + esc(TYPES[k].label) + '</button>').join('') + '</div>';
        h += '<div class="mt-cta-list" id="mtCtaList">' + list.map((c) => row(c, t)).join('') + '</div>';
        if (list.length) {
            h += '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-cta-all="run"><i class="bx bx-play-circle"></i> Run all</button>'
                + '<button type="button" class="btn btn-sm btn-outline-light flex-fill" data-cta-all="stop"><i class="bx bx-stop-circle"></i> Stop all</button></div>';
        } else {
            h += '<div class="small text-secondary mt-2">Add one above: you choose its words, look and how often it shows.</div>';
        }
        return h;
    }

    const body = () => document.querySelector('#mtStudio details[data-sec="cta"] .mt-sec-body');
    const typing = (el) => !!el && (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'range', 'button', 'file'].includes(el.type)));
    let shownSig = null;
    function render(force) {
        const b = body();
        if (!b) return;
        const sig = JSON.stringify([openId, ctas()]);
        if (!force && sig === shownSig) return;
        if (!force && b.contains(document.activeElement) && typing(document.activeElement)) return;
        b.innerHTML = panel();
        shownSig = sig;
    }
    /** The section again when the list changed (here or by another host), and the countdowns every second. */
    function refresh() {
        render(false);
        const t = Meet.stageT();
        for (const c of ctas()) {
            logoOf(c); // loading it before it shows
            const w = whenOf(c, t);
            const el = document.querySelector('[data-cta-when="' + CSS.escape(c.id) + '"]');
            if (el && el.textContent !== w.text) el.textContent = w.text;
            const item = el && el.closest('.mt-cta-item');
            if (item) item.classList.toggle('is-live', w.live);
        }
    }

    document.addEventListener('click', (e) => {
        const el = e.target.closest('[data-cta-add], [data-cta-open], [data-cta-now], [data-cta-dup], [data-cta-remove], [data-cta-all], [data-cta-f="net"]');
        if (!el || !Meet.isHost()) return;
        const d = el.dataset;
        if (d.ctaAdd) add(d.ctaAdd);
        else if (d.ctaOpen) {
            openId = openId === d.ctaOpen ? null : d.ctaOpen;
            render(true);
        } else if (d.ctaNow) showNow(d.ctaNow);
        else if (d.ctaDup) duplicate(d.ctaDup);
        else if (d.ctaRemove) remove(d.ctaRemove);
        else if (d.ctaAll) setAll(d.ctaAll === 'run');
        else if (d.ctaF === 'net') setField(d.id, 'net', el);
    });
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (!el.dataset || !Meet.isHost()) return;
        if (el.dataset.ctaRun) setRun(el.dataset.ctaRun, el.checked);
        else if (el.dataset.ctaLogo) {
            if (el.files && el.files[0]) uploadLogo(el.dataset.ctaLogo, el.files[0]);
            el.value = '';
        } else if (el.dataset.ctaF && el.dataset.ctaF !== 'net') setField(el.dataset.id, el.dataset.ctaF, el);
    });
    Meet.on('scene-applied', refresh);
    setInterval(refresh, 1000);

    /** A pop-up's next shows from now, for the Studio and for tests: [stage seconds]. */
    function upcoming(id, count) {
        const c = byId(ctas(), id);
        if (!c || !c.run) return [];
        const out = [];
        let t = Meet.stageT();
        for (let i = 0; i < (count || 3); i++) {
            const s = schedule(c, t);
            out.push(s.start !== null && s.start <= t && t < s.start + durOf(c) && i === 0 ? s.start : s.next);
            t = out[out.length - 1] + 0.01;
        }
        return out;
    }

    Meet.cta = { panel, refresh, add, setRun, showNow, setAll, upcoming, showing: (id) => { const c = byId(ctas(), id); return c ? showing(c, Meet.stageT()) : null; }, TYPES, NETS };
})();
