/*
 * Meetly meeting room (ported from DS AXIS Meet): the stage. One canvas that lays out the cameras, screens and
 * media, then draws the show on top: occasion packs, falling things and
 * animated frames (Studio's own compositor, studio-render/-fx/-decor), name
 * lower thirds in the brand's theme, a banner or ticker, the logo, a pinned
 * chat message, a hot-seat timer, full-screen cards ("Starting soon", "Be
 * right back", "Thanks for watching") and floating reactions.
 *
 * Every browser draws the same stage from the same scene and the room's
 * shared clock (Meet.stageT), so everyone sees what the host sees, and the
 * host's stage is exactly what gets recorded.
 *
 * scene = {layout: auto|grid|speaker|side|screen|pip|solo|free, spotlight, hidden: [keys],
 *          free: {key: [x, y, w, h, z, o?]} where the host dragged each picture (fractions of its box, z: stacking,
 *                o: 1 = a camera shown as a circle); in any layout for a device (a phone's screen, an extra camera:
 *                its own picture over the layout),
 *          overlays: [Studio items: fx|frame|sticker|text], lower: {peerId: {title, start, end?}},
 *          banner: {text, mode: bar|ticker, start}|null, logo: bool, names: bool,
 *          card: {key, title, sub, until?, start}|null, chatPin: {name, body, start}|null,
 *          timer: {label, until (server ms), dur}|null, backdrop: brand|dark|light|bg:<key>|img,
 *          bgImg: {src, mid?: library id, dim?: 0..0.8} the host's own backdrop picture (uploaded, or from the library),
 *          music, media: [...], themeId,
 *          canvas: 16:9|9:16|1:1|4:5|4:3 the stage's shape (Studio › Canvas; landscape when missing): every browser
 *                sizes its stage to it, and the recording, the live video and the webinar broadcast follow,
 *          sponsors, sponsorSet, sponsor: the sponsors' logos and the one on screen (meet-sponsors.js),
 *          ctas: calls to action (subscribe, like, comment, follow...) and when they show (meet-cta.js),
 *          product, productLook: the product on screen, with its price and link, and how the next one looks (meet-products.js),
 *          comment, social: a comment from the live video or the chat on screen, and the host's comment settings:
 *                what shows by itself, its look, the banned words, comments into the chat (meet-comments.js)}
 *
 * LemonJuice: the fallback look is LemonJuice's (lemon #FFD43B with dark text, coral #FF5C4D, ink
 * #1C1D16, Plus Jakarta Sans); a meeting of a Free plan carries a small
 * "Made with LemonJuice" mark (C.watermark, from the room page and every poll):
 * on everyone's stage, and so in its recordings, live videos and webinar
 * broadcast. It is drawn last, over every layer, effect and pop-up of the
 * scene. A webinar on bought webinar time has none, whatever the plan.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const R = window.Studio && Studio.R;
    const clamp = Meet.clamp;
    const TAU = Math.PI * 2;

    const S = Meet.stage = {
        canvas: null, g: null, W: 1280, H: 720,
        scene: null,
        tiles: new Map(),     // key -> {cur, from, target, t0, alpha}
        targets: {},          // key -> [x, y, w, h] (fractions) of the settled layout, for the recording
        layoutVersion: 0,
        reactions: [],
        videos: new Map(),    // streamId -> <video>
        hitboxes: [],         // [{key, kind, name, rect, box, free, keep, circle}] what is drawn where (the last is on top)
        drag: null,           // {key, box, f: [x, y, w, h]} a picture this host is dragging (meet-arrange.js)
        drawn: new Set(),     // called after each frame is drawn: a webinar's encoder where it cannot read the canvas's track (meet-encode.js)
    };

    // ------------------------------------------------------------------
    // The stage's shape: landscape, portrait (phones), square...
    // ------------------------------------------------------------------

    const RATIOS = { '16:9': [16, 9], '9:16': [9, 16], '1:1': [1, 1], '4:5': [4, 5], '4:3': [4, 3] };
    S.CANVASES = [
        ['16:9', 'Landscape 16:9', 'YouTube, Facebook videos, a big screen'],
        ['9:16', 'Portrait 9:16', 'TikTok, Reels, Shorts, Stories'],
        ['1:1', 'Square 1:1', 'Facebook and Instagram posts'],
        ['4:5', 'Portrait 4:5', 'Instagram and Facebook feeds'],
        ['4:3', 'Classic 4:3', 'Slides, older screens'],
    ];
    /** The stage's shape key (its JSON's canvas, landscape when missing). */
    S.canvasKey = (sc) => {
        const k = (sc || S.scene || {}).canvas;
        return RATIOS[k] ? k : '16:9';
    };
    /** The stage's size for a shape, its short side being $short px (720 or 1080): {w, h}, even numbers for the encoders. */
    S.stageSize = function (short, key) {
        const [a, b] = RATIOS[key || S.canvasKey()] || RATIOS['16:9'];
        const even = (v) => Math.round(v / 2) * 2;
        return a >= b ? { w: even(short * a / b), h: short } : { w: short, h: even(short * b / a) };
    };
    /** The short side of the stage now (720 or 1080: the size the room chose). */
    S.short = () => Math.min(S.W, S.H);
    S.portrait = () => S.H > S.W * 1.05;

    S.defaultScene = function () {
        return {
            layout: 'auto', spotlight: null, hidden: [], overlays: [], lower: {}, banner: null, logo: !!(C.brand && C.brand.logoUrl),
            names: true, card: null, chatPin: null, timer: null, backdrop: 'brand', music: null, media: [], themeId: C.themeId || null,
        };
    };
    S.scene = S.defaultScene();

    // ------------------------------------------------------------------
    // Theme, colours, logo
    // ------------------------------------------------------------------

    const themes = new Map((C.themes || []).map((t) => [Number(t.id), t]));
    S.theme = function (id) {
        return themes.get(Number(id)) || themes.get(Number(S.scene.themeId)) || themes.get(Number(C.themeId)) || (C.themes || [])[0] || {
            id: 0, colors: { primary: '#FFD43B', accent: '#FF5C4D', text: '#1C1D16', card: '#ffffff', cardText: '#1C1D16', label: '#FF5C4D', labelText: '#ffffff', stroke: '#1C1D16' },
            headingFont: 'Plus Jakarta Sans', bodyFont: 'Plus Jakarta Sans', style: {},
        };
    };
    const logos = new Map();
    function themeLogo(theme) {
        if (!theme || !theme.logoUrl || !theme.style || !theme.style.showLogo) return null;
        if (!logos.has(theme.id)) {
            const img = new Image();
            img.crossOrigin = 'anonymous'; // a logo from elsewhere without CORS stays out instead of breaking the recording
            img.src = theme.logoUrl;
            logos.set(theme.id, img);
        }
        const img = logos.get(theme.id);
        return img.complete && img.naturalWidth ? img : null;
    }
    let brandLogo = null;
    if (C.brand && C.brand.logoUrl) {
        brandLogo = new Image();
        brandLogo.crossOrigin = 'anonymous';
        brandLogo.src = C.brand.logoUrl;
    }
    Meet.brandColors = function () {
        const t = S.theme();
        const c = t.colors || {};
        return { primary: c.primary || '#FFD43B', accent: c.accent || '#FF5C4D', name: (C.brand && C.brand.name) || '', logo: brandLogo && brandLogo.complete && brandLogo.naturalWidth ? brandLogo : null };
    };
    const env = { getSource: () => null, theme: (id) => S.theme(id), logo: (t) => themeLogo(t), bounds: null };
    S.env = env; // Studio's text renderer's view of the room (meet-scenes.js draws lower thirds with it)

    // ------------------------------------------------------------------
    // Sources: who and what can be on the stage
    // ------------------------------------------------------------------

    function videoFor(stream) {
        let v = S.videos.get(stream.id);
        if (!v) {
            v = Meet.pool(document.createElement('video')); // in the page: iPhone Safari draws nothing otherwise
            v.srcObject = stream;
            v.play().catch(() => null);
            S.videos.set(stream.id, v);
        } else if (v.srcObject !== stream) {
            v.srcObject = stream;
            v.play().catch(() => null);
        }
        if (v.paused) v.play().catch(() => null);
        return v;
    }
    // players whose stream ended (someone left, a share stopped) are let go
    setInterval(() => {
        for (const [id, v] of S.videos) {
            const st = v.srcObject;
            if (!st || !st.getTracks().length || st.getTracks().every((t) => t.readyState === 'ended')) {
                Meet.unpool(v);
                S.videos.delete(id);
            }
        }
    }, 10000);
    function localCamEl() {
        const m = Meet.media;
        if (!m.camOn || !m.camRaw) return null;
        // the processed picture, else the camera player the processor already keeps in the page
        return m.proc.active() ? m.proc.out : m.proc.video;
    }
    const ready = (el) => !!el && (el.tagName === 'CANVAS' ? el.width > 2 : el.tagName === 'IMG' ? el.complete && el.naturalWidth > 0 : el.readyState >= 2 && el.videoWidth > 0);
    const dims = (el) => (el.tagName === 'CANVAS' ? [el.width, el.height] : el.tagName === 'IMG' ? [el.naturalWidth, el.naturalHeight] : [el.videoWidth, el.videoHeight]);

    /**
     * Everything that could be on stage, in order: [{key, kind: cam|screen|media, ...}].
     * opts.all: also the people taken off the stage (a Studio source can show
     * any one person: meet-scenes.js).
     */
    S.sources = function (opts) {
        const all = !!(opts && opts.all);
        const out = [];
        const sc = S.scene;
        const hidden = new Set(all ? [] : sc.hidden || []);
        const me = Meet.me.peerId;
        // the whiteboard (meet-board.js) comes first among the screens, so the auto layout makes it the big picture
        const inRoom = !!(Meet.breakout && Meet.breakout.inRoom()); // a breakout room shows only its own people
        const board = Meet.boardSource && !inRoom ? Meet.boardSource() : null;
        if (board && !hidden.has(board.key)) out.push(board);
        const people = Array.from(Meet.people.values()).sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
        if (me && !Meet.people.has(me) && Meet.me.status === 'in') people.unshift({ peerId: me, name: Meet.me.name, headline: Meet.me.headline, role: Meet.me.role, meta: Meet.meta() });
        for (const p of people) {
            if (Meet.isOffStage && Meet.isOffStage(p)) continue; // a webinar's audience (meet-webinar.js)
            if (Meet.apart && Meet.apart(p.peerId)) continue; // in another breakout room (meet-breakout.js)
            const self = p.peerId === me;
            const meta = self ? Meet.meta() : p.meta || {};
            let el = null;
            if (self) {
                el = localCamEl();
            } else {
                const peer = Meet.rtc.peers.get(p.peerId);
                const st = peer && peer.cam();
                const vt = st && st.getVideoTracks()[0];
                if (vt && vt.readyState === 'live' && meta.cam !== false) el = videoFor(st);
            }
            const src = {
                key: p.peerId, kind: 'cam', self, name: self ? Meet.me.name : p.name, headline: self ? Meet.me.headline : p.headline,
                el: el && ready(el) && (self ? Meet.media.camOn : meta.cam !== false) ? el : null,
                mic: self ? Meet.media.micOn : meta.mic !== false, hand: !!meta.hand, role: p.role,
            };
            if (!hidden.has(src.key)) out.push(src);
            // their screens and extra cameras
            const extras = self ? Meet.media.screens.map((s) => ({ id: s.id, stream: s.stream, kind: s.kind, label: s.label, phone: !!s.phone })) : ((Meet.rtc.peers.get(p.peerId) || { extras: () => [] }).extras());
            for (const x of extras) {
                const key = 'screen:' + p.peerId + ':' + x.id;
                if (hidden.has(key)) continue;
                const v = videoFor(x.stream);
                out.push({ key, kind: x.kind === 'cam2' ? 'cam2' : 'screen', phone: !!x.phone, self, owner: src.name, name: x.kind === 'cam2' ? src.name : (src.name || 'Someone') + (x.phone ? '’s phone' : '’s screen'), el: ready(v) ? v : null });
            }
        }
        for (const m of sc.media || []) {
            const key = 'media:' + m.id;
            if (hidden.has(key) || m.onStage === false) continue;
            const e = Meet.mediaEls.get(m.id);
            out.push({ key, kind: 'media', name: m.name || 'Media', el: e && ready(e.el) ? e.el : null });
        }
        return out;
    };

    // ------------------------------------------------------------------
    // Layouts: target rectangles (px) for each visible source
    // ------------------------------------------------------------------

    /**
     * A grid that fills a portrait or square stage: the rows and columns that leave the least empty, each tile
     * kept between 3:4 and 16:9 (a camera is cropped to it), centred.
     */
    function fillRects(n, x0, y0, aw, ah, gap) {
        if (!n) return [];
        let best = null;
        for (let cols = 1; cols <= n; cols++) {
            const rows = Math.ceil(n / cols);
            let w = (aw - gap * (cols - 1)) / cols, h = (ah - gap * (rows - 1)) / rows;
            if (w / h > 16 / 9) w = h * 16 / 9;
            if (w / h < 3 / 4) h = w * 4 / 3;
            const area = w * h * n;
            if (!best || area > best.area + 1) best = { cols, rows, w, h, area };
        }
        const { cols, rows, w, h } = best;
        const rects = [];
        const totalH = rows * h + (rows - 1) * gap;
        for (let i = 0; i < n; i++) {
            const r = Math.floor(i / cols);
            const inRow = r === rows - 1 ? n - r * cols : cols;
            const rowW = inRow * w + (inRow - 1) * gap;
            const c = i - r * cols;
            rects.push([x0 + (aw - rowW) / 2 + c * (w + gap), y0 + (ah - totalH) / 2 + r * (h + gap), w, h]);
        }
        return rects;
    }

    function gridRects(n, x0, y0, aw, ah, gap, aspect) {
        let best = null;
        for (let cols = 1; cols <= n; cols++) {
            const rows = Math.ceil(n / cols);
            const w = Math.min((aw - gap * (cols - 1)) / cols, ((ah - gap * (rows - 1)) / rows) * aspect);
            if (!best || w > best.w) best = { cols, rows, w };
        }
        if (!best) return [];
        const w = best.w, h = w / aspect;
        const rects = [];
        const totalH = best.rows * h + (best.rows - 1) * gap;
        for (let i = 0; i < n; i++) {
            const r = Math.floor(i / best.cols);
            const inRow = r === best.rows - 1 ? n - r * best.cols : best.cols;
            const rowW = inRow * w + (inRow - 1) * gap;
            const c = i - r * best.cols;
            rects.push([x0 + (aw - rowW) / 2 + c * (w + gap), y0 + (ah - totalH) / 2 + r * (h + gap), w, h]);
        }
        return rects;
    }

    /**
     * A device someone connected (a phone's screen, an extra camera) is its
     * own picture: it floats over the layout, in any layout, where the host
     * drags it and as big as they make it (scene.free, like the Free
     * layout's pictures). Free puts every picture in the host's hands anyway.
     */
    const isDevice = (s) => !!s && (s.kind === 'cam2' || !!s.phone);
    S.isDevice = isDevice;
    /** A device's spot is kept for its person and kind too ("dev:peerId:phone"), so one plugged in again comes back where it was. */
    S.deviceSpotKey = (s) => 'dev:' + String(s.key).split(':')[1] + ':' + (s.phone ? 'phone' : 'cam2');
    const spotOf = (s) => freeSpot(s.key) || (isDevice(s) ? freeSpot(S.deviceSpotKey(s)) : null);
    /** Shown whole (a phone, a screen, a clip): its picture takes its own shape, never with bars at its sides. */
    const shaped = (s) => !!s && (s.kind === 'screen' || s.kind === 'media');
    S.shaped = shaped;
    /** A camera (a person's or an extra one) can be shown as a circle where the host moves it. */
    S.canCircle = (s) => !!s && (s.kind === 'cam' || s.kind === 'cam2');
    /** The host made this camera a circle: its spot's 6th value (scene.free). Its picture is then square, the camera inside a round mask. */
    const circled = (s) => {
        const f = S.canCircle(s) ? spotOf(s) : null;
        return !!f && f[5] === 1;
    };
    S.circled = circled;
    /** Width ÷ height of a source's picture, or 0 while it has none. */
    function aspectOf(src) {
        const [w, h] = src && src.el ? dims(src.el) : [0, 0];
        return w && h ? w / h : 0;
    }
    S.aspectOf = aspectOf;
    /** The largest box of shape a (width ÷ height) inside r, centred. */
    function fitAspect(r, a) {
        const [x, y, w, h] = r;
        if (!a || w <= 0 || h <= 0) return r;
        if (w / h > a) {
            const nw = h * a;
            return [x + (w - nw) / 2, y, nw, h];
        }
        const nh = w / a;
        return [x, y + (h - nh) / 2, w, nh];
    }
    /**
     * A spot the host left, reshaped to the picture (a phone that turned, a
     * window that changed shape): as much room as before, around the same
     * middle, inside the box.
     */
    function keepArea(r, a, W, H) {
        const [x, y, w, h] = r;
        if (!a || w <= 0 || h <= 0 || Math.abs(w / h - a) <= a * 0.01) return r;
        let nw = Math.sqrt(w * h * a), nh = nw / a;
        const k = Math.min(1, W / nw, H / nh);
        nw *= k;
        nh *= k;
        return [clamp(x + w / 2 - nw / 2, 0, W - nw), clamp(y + h / 2 - nh / 2, 0, H - nh), nw, nh];
    }
    /** A picture's size before the host places it: its own shape, at most wide x tall of the box. */
    function startSize(a, wide, tall) {
        let w = wide, h = w / a;
        if (h > tall) {
            h = tall;
            w = h * a;
        }
        return [w, h];
    }
    /**
     * The devices over the layout: each where the host left it, else a phone
     * tall at the right (side by side when there are more) and an extra
     * camera small at the bottom left. The one being dragged follows the pointer.
     */
    function deviceRects(devices, box, top, rects) {
        const [, , W, H] = box;
        const m = Math.round(H * 0.035), gap = Math.round(H * 0.018);
        const AH = H - 2 * m - top;
        let right = W - m, left = m;
        for (const s of devices) {
            const a = aspectOf(s) || (s.phone ? 9 / 19.5 : 16 / 9);
            const f = spotOf(s);
            let r;
            if (f) {
                r = [f[0] * W, f[1] * H, f[2] * W, f[3] * H];
                if (shaped(s)) r = keepArea(r, a, W, H);
                else if (circled(s)) r = keepArea(r, 1, W, H); // a circle's picture is square
            } else if (s.phone) {
                const [w, h] = startSize(a, W * 0.42, AH * 0.94);
                r = [Math.max(m, right - w), m + (AH - h) / 2, w, h];
                right -= w + gap;
            } else {
                const [w, h] = startSize(a, W * 0.26, AH * 0.45);
                r = [Math.min(left, W - m - w), m + AH - h, w, h];
                left += w + gap;
            }
            rects.set(s.key, r);
        }
        const d = S.drag;
        if (d && devices.some((s) => s.key === d.key) && d.box.every((v, i) => Math.abs(v - box[i]) < 1)) rects.set(d.key, [d.f[0] * W, d.f[1] * H, d.f[2] * W, d.f[3] * H]);
    }
    /** The drawing order: the layout's pictures, then the devices over them (the one moved last on top); Free: by stacking. */
    S.drawOrder = function (list, mode) {
        if (mode === 'free') return S.freeOrder(list);
        const devices = list.filter(isDevice);
        return devices.length ? list.filter((s) => !isDevice(s)).concat(S.freeOrder(devices)) : list;
    };

    S.modeFor = function (cams, shows, layoutKey) {
        let mode = layoutKey || S.scene.layout || 'auto';
        if (mode === 'free') return mode;
        if (mode === 'auto') mode = shows.length ? 'screen' : cams.length <= 1 ? 'solo' : cams.length === 2 ? 'side' : 'grid';
        if ((mode === 'screen' || mode === 'pip') && !shows.length) mode = cams.length <= 1 ? 'solo' : 'grid';
        // a screen or video someone just put up is never hidden by a cameras-only layout
        if ((mode === 'side' || mode === 'solo') && shows.length && !(S.scene.spotlight && cams.some((c) => c.key === S.scene.spotlight))) mode = 'screen';
        if (mode === 'side' && cams.length > 4) mode = 'grid';
        return mode;
    };

    function focusKey(cams) {
        const sp = S.scene.spotlight;
        if (sp && cams.some((c) => c.key === sp)) return sp;
        const act = Meet.levels.active === 'me' ? Meet.me.peerId : Meet.levels.active;
        if (act && cams.some((c) => c.key === act)) return act;
        return cams.length ? cams[0].key : null;
    }

    /**
     * The auto layouts. box: [x, y, w, h] px to lay out in (the whole stage
     * by default; a Studio "People" source passes its own box), opts:
     * {layout: a layout key instead of the room's, banner: leave room for the banner}.
     */
    function layout(list, box, opts) {
        opts = opts || {};
        const ox = box ? box[0] : 0, oy = box ? box[1] : 0;
        const W = box ? box[2] : S.W, H = box ? box[3] : S.H;
        const short = Math.min(W, H), m = Math.round(short * 0.035), gap = Math.round(short * 0.018);
        const wide = W >= H * 1.25; // a landscape stage: 16:9 tiles; portrait or square: tiles shaped to fill it
        const grid = (n, x0, y0, aw, ah) => (wide ? gridRects(n, x0, y0, aw, ah, gap, 16 / 9) : fillRects(n, x0, y0, aw, ah, gap));
        // devices float over the layout (in Free every picture is placed by the host)
        const devices = (opts.layout || S.scene.layout || 'auto') === 'free' ? [] : list.filter(isDevice);
        const rest = devices.length ? list.filter((s) => !isDevice(s)) : list;
        const cams = rest.filter((s) => s.kind === 'cam' || s.kind === 'cam2');
        let shows = rest.filter((s) => s.kind === 'screen' || s.kind === 'media');
        const sp = S.scene.spotlight;
        if (sp && shows.some((s) => s.key === sp)) shows = shows.filter((s) => s.key === sp).concat(shows.filter((s) => s.key !== sp));
        const mode = S.modeFor(cams, shows, opts.layout);
        const rects = new Map();
        const top = (opts.banner !== undefined ? opts.banner : S.scene.banner) ? S.H * 0.085 : 0; // room for the banner at the bottom
        const AH = H - 2 * m - top;
        if (mode === 'grid' || !cams.length && !shows.length) {
            const all = cams.concat(shows);
            grid(all.length, m, m, W - 2 * m, AH).forEach((r, i) => rects.set(all[i].key, r));
        } else if (mode === 'side') {
            const n = cams.length;
            if (wide) {
                const w = (W - 2 * m - gap * (n - 1)) / n;
                cams.forEach((c, i) => rects.set(c.key, [m + i * (w + gap), m, w, AH]));
            } else {
                // portrait: one above the other
                const h = (AH - gap * (n - 1)) / n;
                cams.forEach((c, i) => rects.set(c.key, [m, m + i * (h + gap), W - 2 * m, h]));
            }
            shows.forEach((s) => rects.set(s.key, null));
        } else if (mode === 'solo' || mode === 'speaker') {
            const fk = focusKey(cams) || (shows[0] && shows[0].key);
            const others = cams.concat(shows).filter((s) => s.key !== fk);
            if (mode === 'solo' || !others.length) {
                rects.set(fk, [0, 0, W, H - top]);
                others.forEach((o) => rects.set(o.key, null));
            } else {
                const stripH = wide ? Math.min(H * 0.2, (W - 2 * m) / Math.max(others.length, 4) * 9 / 16) : Math.min(H * 0.22, (W - 2 * m) / Math.min(Math.max(others.length, 2), 3));
                rects.set(fk, [m, m, W - 2 * m, AH - stripH - gap]);
                grid(others.length, m, m + AH - stripH, W - 2 * m, stripH).forEach((r, i) => rects.set(others[i].key, r));
            }
        } else if (mode === 'screen' && !wide) {
            // portrait or square: the screen on top, the people under it
            const main = shows[0];
            const rest = cams.concat(shows.slice(1));
            const topH = rest.length ? Math.round(AH * (S.portrait() ? 0.5 : 0.62)) : AH;
            rects.set(main.key, [m, m, W - 2 * m, topH]);
            if (rest.length) grid(rest.length, m, m + topH + gap, W - 2 * m, AH - topH - gap).forEach((r, i) => rects.set(rest[i].key, r));
        } else if (mode === 'screen') {
            const main = shows[0];
            const side = cams.concat(shows.slice(1));
            const colW = side.length ? Math.round(W * (side.length > 4 ? 0.2 : 0.24)) : 0;
            rects.set(main.key, [m, m, W - 2 * m - (colW ? colW + gap : 0), AH]);
            if (side.length) {
                const tileH = Math.min(colW * 9 / 16, (AH - gap * (side.length - 1)) / side.length);
                const tileW = tileH * 16 / 9;
                const total = side.length * tileH + (side.length - 1) * gap;
                side.forEach((s, i) => rects.set(s.key, [W - m - colW + (colW - tileW) / 2, m + (AH - total) / 2 + i * (tileH + gap), tileW, tileH]));
            }
        } else if (mode === 'pip') {
            const main = shows[0];
            rects.set(main.key, [0, 0, W, H - top]);
            const fk = focusKey(cams);
            const bw = wide ? W * 0.22 : Math.min(W, H) * 0.36, bh = bw * 9 / 16;
            cams.forEach((c) => rects.set(c.key, c.key === fk ? [W - m - bw, H - top - m - bh, bw, bh] : null));
            shows.slice(1).forEach((s) => rects.set(s.key, null));
        } else if (mode === 'free') {
            freeRects(list, [ox, oy, W, H], opts, rects);
        }
        if (mode !== 'free') {
            // a screen or a clip takes its own shape in its place (no bars at its sides)
            for (const s of shows) {
                const r = rects.get(s.key);
                if (r) rects.set(s.key, fitAspect(r, aspectOf(s)));
            }
            if (devices.length) deviceRects(devices, [ox, oy, W, H], top, rects);
        }
        if (ox || oy) for (const r of rects.values()) if (r) {
            r[0] += ox;
            r[1] += oy;
        }
        return { mode, rects };
    }
    S.layout = layout;

    /** Where the host left a picture in the free layout: [x, y, w, h, z] fractions of its box, or null. */
    function freeSpot(key) {
        const f = (S.scene.free || {})[key];
        return Array.isArray(f) && f.length >= 4 && f.slice(0, 4).every((v) => Number.isFinite(v)) && f[2] > 0 && f[3] > 0 ? f : null;
    }
    /**
     * The free layout: each picture where the host left it. Until the host
     * moves one, it looks like Auto; after that, a newcomer takes the emptiest
     * spot, small (a screen or a clip a little bigger), so nobody is covered.
     * The picture being dragged follows the pointer; the others stay put.
     */
    function freeRects(list, box, opts, rects) {
        const [, , W, H] = box;
        if (!list.some((s) => !isDevice(s) && freeSpot(s.key))) {
            // nothing placed yet but devices: it looks like Auto (the devices over it)
            for (const [k, r] of layout(list, [0, 0, W, H], { layout: 'auto', banner: opts.banner }).rects) rects.set(k, r);
        } else {
            const taken = [];
            for (const s of list) {
                const f = spotOf(s);
                if (!f) continue;
                let r = [f[0] * W, f[1] * H, f[2] * W, f[3] * H];
                if (shaped(s)) r = keepArea(r, aspectOf(s), W, H); // a screen or a phone keeps its own shape
                else if (circled(s)) r = keepArea(r, 1, W, H); // a circle's picture is square
                rects.set(s.key, r);
                taken.push(r);
            }
            for (const s of list) {
                if (rects.has(s.key)) continue;
                const big = shaped(s) || s.key === 'board';
                const [w, h] = startSize(shaped(s) ? aspectOf(s) || 16 / 9 : 16 / 9, W * (big ? 0.42 : 0.24), H * (s.phone ? 0.86 : 0.6));
                const r = emptiest(taken, w, h, W, H);
                rects.set(s.key, r);
                taken.push(r);
            }
        }
        const d = S.drag;
        if (d && rects.get(d.key) && d.box.every((v, i) => Math.abs(v - box[i]) < 1)) rects.set(d.key, [d.f[0] * W, d.f[1] * H, d.f[2] * W, d.f[3] * H]);
    }
    /** Where a w x h picture overlaps the others least (ties: lower, then further right). */
    function emptiest(taken, w, h, W, H) {
        const m = Math.round(H * 0.035);
        const sx = Math.max(1, (W - 2 * m - w) / 10), sy = Math.max(1, (H - 2 * m - h) / 8);
        let best = null;
        for (let y = m; y <= H - m - h + 0.5; y += sy) {
            for (let x = m; x <= W - m - w + 0.5; x += sx) {
                let over = 0;
                for (const r of taken) over += Math.max(0, Math.min(x + w, r[0] + r[2]) - Math.max(x, r[0])) * Math.max(0, Math.min(y + h, r[1] + r[3]) - Math.max(y, r[1]));
                if (!best || over < best.over - 1 || (Math.abs(over - best.over) <= 1 && (y > best.y + 0.5 || (Math.abs(y - best.y) <= 0.5 && x > best.x)))) best = { x, y, over };
            }
        }
        return best ? [best.x, best.y, w, h] : [m, m, w, h];
    }
    /** The free layout's stacking: the picture moved last (or being moved) on top. */
    S.freeOrder = function (list) {
        const free = S.scene.free || {};
        const z = (s) => (S.drag && S.drag.key === s.key ? 1e9 : Number((free[s.key] || [])[4]) || 0);
        return list.slice().sort((a, b) => z(a) - z(b));
    };

    // ------------------------------------------------------------------
    // Drawing helpers
    // ------------------------------------------------------------------

    function rr(g, x, y, w, h, r) {
        r = Math.min(r, w / 2, h / 2);
        g.beginPath();
        g.moveTo(x + r, y);
        g.arcTo(x + w, y, x + w, y + h, r);
        g.arcTo(x + w, y + h, x, y + h, r);
        g.arcTo(x, y + h, x, y, r);
        g.arcTo(x, y, x + w, y, r);
        g.closePath();
    }
    S.rr = rr;
    const font = (w, px, fam) => w + ' ' + Math.round(px) + 'px "' + (fam || 'Plus Jakarta Sans') + '", "Segoe UI", Arial, sans-serif';
    const ease = (p) => (p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2);

    /**
     * A picture into a box: fit cover (fills the box, the overflow is cut off
     * from the source, so no clipping is needed) or contain (all of it, centred).
     * crop: [left, top, right, bottom] fractions trimmed off the source first;
     * fy: where a cover crop sits vertically (0 top .. 1 bottom).
     */
    function drawFit(g, el, x, y, w, h, fit, crop, fy) {
        let [sw, sh] = dims(el);
        if (!sw || !sh || w < 1 || h < 1) return;
        let sx = 0, sy = 0;
        if (crop) {
            const l = clamp(+crop[0] || 0, 0, 0.95), t = clamp(+crop[1] || 0, 0, 0.95), r = clamp(+crop[2] || 0, 0, 0.95), b = clamp(+crop[3] || 0, 0, 0.95);
            sx = sw * l;
            sy = sh * t;
            sw *= Math.max(0.02, 1 - l - r);
            sh *= Math.max(0.02, 1 - t - b);
        }
        if (fit === 'contain') {
            const s = Math.min(w / sw, h / sh);
            g.drawImage(el, sx, sy, sw, sh, x + (w - sw * s) / 2, y + (h - sh * s) / 2, sw * s, sh * s);
            return;
        }
        const ba = w / h;
        if (sw / sh > ba) {
            const nw = sh * ba;
            sx += (sw - nw) / 2;
            sw = nw;
        } else {
            const nh = sw / ba;
            sy += (sh - nh) * (fy === undefined ? 0.5 : fy);
            sh = nh;
        }
        g.drawImage(el, sx, sy, sw, sh, x, y, w, h);
    }
    S.drawFit = drawFit;
    S.ready = ready;
    S.dims = dims;
    S.font = font;
    S.ease = ease;

    /** The host's own backdrop picture (scene.bgImg = {src, mid?: library id}); a renewed link swaps in once it loaded. */
    const bgPics = new Map();
    let bgLast = null;
    function backdropPicture() {
        const src = S.scene.bgImg && S.scene.bgImg.src;
        if (!src) return null;
        let img = bgPics.get(src);
        if (!img) {
            img = new Image();
            img.crossOrigin = 'anonymous'; // a picture without CORS stays out instead of breaking the recording
            img.decoding = 'async';
            img.src = src;
            bgPics.set(src, img);
            if (bgPics.size > 12) bgPics.delete(bgPics.keys().next().value);
        }
        if (img.complete && img.naturalWidth) {
            bgLast = { mid: S.scene.bgImg.mid || src, img };
            return img;
        }
        return bgLast && bgLast.mid === (S.scene.bgImg.mid || src) ? bgLast.img : null;
    }
    function backdrop(g, W, H) {
        const b = S.scene.backdrop || 'brand';
        const c = S.theme().colors || {};
        if (b === 'img') {
            const img = backdropPicture();
            if (img) {
                drawFit(g, img, 0, 0, W, H, 'cover');
                const dim = clamp(Number(S.scene.bgImg.dim) || 0, 0, 0.8);
                if (dim) {
                    g.fillStyle = 'rgba(0,0,0,' + dim + ')';
                    g.fillRect(0, 0, W, H);
                }
                return;
            }
        }
        if (b.indexOf('bg:') === 0 && Meet.paintBackground) {
            g.drawImage(Meet.paintBackground(b.slice(3), W, H, Meet.brandColors()), 0, 0, W, H);
            g.fillStyle = 'rgba(0,0,0,.18)';
            g.fillRect(0, 0, W, H);
            return;
        }
        if (b === 'light') {
            const gr = g.createLinearGradient(0, 0, W, H);
            gr.addColorStop(0, '#f4f6fb');
            gr.addColorStop(1, '#e3e8f3');
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
            return;
        }
        const base = b === 'dark' ? '#0e1117' : (c.stroke || '#111827');
        const gr = g.createLinearGradient(0, 0, W, H);
        gr.addColorStop(0, mix(base, '#000000', 0.25));
        gr.addColorStop(1, b === 'dark' ? '#161b26' : mix(c.primary || '#334', '#000000', 0.55));
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
        if (b === 'brand') {
            const rad = g.createRadialGradient(W * 0.85, H * 0.1, 0, W * 0.85, H * 0.1, W * 0.6);
            rad.addColorStop(0, hexA(c.accent || '#FF5C4D', 0.16));
            rad.addColorStop(1, hexA(c.accent || '#FF5C4D', 0));
            g.fillStyle = rad;
            g.fillRect(0, 0, W, H);
        }
    }
    function rgb(hex) {
        const h = String(hex || '#888888').replace('#', '');
        const f = h.length === 3 ? h.split('').map((x) => x + x).join('') : h.slice(0, 6);
        const n = parseInt(f, 16) || 0;
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }
    function mix(a, b, k) {
        const x = rgb(a), y = rgb(b);
        return 'rgb(' + x.map((v, i) => Math.round(v * (1 - k) + y[i] * k)).join(',') + ')';
    }
    function hexA(hex, a) {
        return 'rgba(' + rgb(hex).join(',') + ',' + a + ')';
    }
    S.hexA = hexA;
    S.backdrop = backdrop;
    S.mix = mix;

    /**
     * How the pictures of people and screens cast a shadow: [key, label, layers, tip].
     * Each layer is [opacity, blur, drop] with blur and drop in parts of the
     * stage's short side; glows are light (white) or the look's accent colour.
     * The scene's look keeps one (scene.shadow, unset = faint: as pictures always
     * looked); a Studio box can have its own (it.shd). The shadow follows the
     * picture's shape: a rectangle, rounded corners, a circle or a phone.
     */
    S.SHADOWS = [
        ['none', 'None', [], 'No shadow: flat on the backdrop'],
        ['faint', 'Faint', [[0.35, 0.0198, 0.0044]], 'A faint shadow, as pictures always had'],
        ['subtle', 'Subtle', [[0.16, 0.006, 0.002], [0.22, 0.028, 0.011]], 'A soft, natural shadow just under the picture'],
        ['lifted', 'Lifted', [[0.18, 0.008, 0.004], [0.3, 0.055, 0.026]], 'The picture floats a little above the backdrop'],
        ['deep', 'Deep', [[0.3, 0.012, 0.007], [0.48, 0.075, 0.038]], 'A strong shadow, for a busy or bright backdrop'],
        ['glow', 'Light glow', [[0.3, 0.03, 0], [0.16, 0.08, 0]], 'A soft light around the picture: shows best on a dark backdrop'],
        ['brand', 'Brand glow', [[0.55, 0.035, 0], [0.25, 0.09, 0]], 'A glow in your look’s accent colour'],
    ];
    const SHADOW_KEYS = new Set(S.SHADOWS.map(([k]) => k));
    /** A shadow's key, or the default (faint) for none set or one this version does not know. */
    S.shadowKey = (k) => (SHADOW_KEYS.has(k) ? k : 'faint');
    S.shadowLabel = (k) => (S.SHADOWS.find(([key]) => key === S.shadowKey(k)) || [])[1] || '';
    /** A shadow as CSS (the Studio's small pictures of each style): k = pixels per short side. */
    S.shadowCss = function (key, k) {
        const s = S.SHADOWS.find(([x]) => x === S.shadowKey(key));
        const col = shadowColour(s[0]);
        return s[2].map(([a, b, y]) => '0 ' + (y * k).toFixed(1) + 'px ' + (b * k).toFixed(1) + 'px ' + col(a)).join(', ') || 'none';
    };
    /**
     * The shadow styles as buttons, each with a small picture of itself (the Studio's Sources & layers,
     * and Backdrop & look on phones). attr: the data attribute the buttons carry, e.g. 'data-look-shadow'.
     */
    S.shadowButtons = function (cur, attr) {
        const esc = Meet.esc, on = S.shadowKey(cur);
        return S.SHADOWS.map(([k, label, , tip]) => {
            const sel = on === k;
            return '<button type="button" ' + attr + '="' + k + '" class="mt-shd' + (sel ? ' active' : '') + '" aria-pressed="' + sel + '" title="' + esc(tip) + '">'
                + '<span class="mt-shd-sw' + (k === 'glow' || k === 'brand' ? ' is-dark' : '') + '" aria-hidden="true"><i style="box-shadow:' + esc(S.shadowCss(k, 140)) + '"></i></span><span>' + esc(label) + '</span></button>';
        }).join('');
    };
    function shadowColour(key) {
        if (key === 'glow') return (a) => 'rgba(255,255,255,' + a + ')';
        if (key === 'brand') {
            const c = (S.theme().colors || {}).accent || '#FF5C4D';
            return (a) => hexA(c, a);
        }
        return (a) => 'rgba(0,0,0,' + a + ')';
    }
    /** A picture's outline: a rectangle with rounded corners (rad, pixels), or a circle (an ellipse in a box that is not square). */
    function tilePath(g, x, y, w, h, round, rad) {
        if (!round) return rr(g, x, y, w, h, rad);
        g.beginPath();
        g.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, TAU);
        g.closePath();
    }
    /*
     * Shadows are drawn once per style, size and shape into a picture of their own and copied
     * under the picture each frame: blurring every frame costs much more. A picture gliding to
     * a new spot changes size every frame, so its shadow is drawn fresh (on one spare canvas)
     * until the same size comes twice. Pictures of one size share one shadow; the kept ones stay
     * under SHADOW_PX pixels in all, the least used going first.
     */
    const shadows = new Map(); // id -> {c: canvas, pad} or {c: null} (asked for once)
    const SHADOW_PX = 10e6;
    let shadowPx = 0, spare = null;
    function shadowPicture(s, w, h, round, rad, scale) {
        const layers = s[2];
        const short = Math.min(S.W, S.H);
        const unit = short * scale * clamp(Math.min(w, h) / (short * 0.3), 0.35, 1);
        const col = shadowColour(s[0]);
        const sw = Math.max(1, Math.round(w * scale)), sh = Math.max(1, Math.round(h * scale));
        const id = s[0] + '|' + sw + '|' + sh + '|' + (round ? 'o' : Math.round(rad * scale)) + '|' + Math.round(unit * 10) + (s[0] === 'brand' ? '|' + col(1) : '');
        let e = shadows.get(id);
        if (e) shadows.delete(id);
        if (e && e.c) {
            shadows.set(id, e);
            return e;
        }
        const pad = Math.ceil(Math.max(...layers.map(([, b, dy]) => b * unit * 1.3 + Math.abs(dy) * unit))) + 2;
        const cw = sw + pad * 2, ch = sh + pad * 2;
        const keep = !!e && cw * ch * 3 <= SHADOW_PX;
        const c = keep ? document.createElement('canvas') : (spare || (spare = document.createElement('canvas')));
        if (c.width !== cw || c.height !== ch) {
            c.width = cw;
            c.height = ch;
        }
        const sg = c.getContext('2d');
        sg.setTransform(1, 0, 0, 1, 0, 0);
        sg.clearRect(0, 0, cw, ch);
        // only the shadows land: the shape that casts them is past the canvas's left edge
        const far = cw + 16;
        for (const [a, b, dy] of layers) {
            sg.shadowColor = col(a);
            sg.shadowBlur = b * unit;
            sg.shadowOffsetX = far;
            sg.shadowOffsetY = dy * unit;
            tilePath(sg, pad - far, pad, sw, sh, round, rad * scale);
            sg.fillStyle = '#000';
            sg.fill();
        }
        sg.shadowColor = 'transparent';
        e = { c: keep ? c : null, pad };
        shadows.set(id, e);
        if (keep) shadowPx += cw * ch;
        while (shadowPx > SHADOW_PX || shadows.size > 400) {
            const [k, old] = shadows.entries().next().value;
            shadows.delete(k);
            if (old.c) {
                shadowPx -= old.c.width * old.c.height;
                old.c.width = old.c.height = 0;
            }
        }
        return { c, pad };
    }
    /**
     * A picture's shadow in its own shape (round: a circle; rad: its corners), then the dark under
     * the picture (seen while it fades in). Scaled to the canvas's transform (the Studio's small
     * previews); a small picture in a big grid casts a smaller one.
     */
    function drawShadow(g, key, r, round, rad) {
        const s = S.SHADOWS.find(([x]) => x === S.shadowKey(key));
        const [x, y, w, h] = r;
        if (s[2].length && w >= 1 && h >= 1) {
            const m = g.getTransform();
            const scale = Math.hypot(m.a, m.b) || 1;
            const pic = shadowPicture(s, w, h, round, rad, scale);
            g.drawImage(pic.c, x - pic.pad / scale, y - pic.pad / scale, pic.c.width / scale, pic.c.height / scale);
        }
        tilePath(g, x, y, w, h, round, rad);
        g.fillStyle = '#25261c';
        g.fill();
    }

    /**
     * One picture of a person, a screen or a video. opts (a Studio source,
     * meet-scenes.js): {fit: cover|contain, crop: [l, t, r, b], rad: corner
     * radius as a share of the short side, names: false (no name tag),
     * circle: true (a camera in a round mask: its name under it, in the middle),
     * ring: false (no speaking ring around the edge: a picture filling the stage),
     * shadow: a key of S.SHADOWS (the scene's own when left out)}.
     */
    function drawTile(g, src, r, alpha, now, opts) {
        opts = opts || {};
        const [x, y, w, h] = r;
        const W = S.W;
        const rad = Math.round(Math.min(w, h) * (opts.rad !== undefined ? opts.rad : src.phone ? 0.09 : 0.045));
        const round = !!opts.circle;
        const outline = () => tilePath(g, x, y, w, h, round, rad); // a circle: the picture is square (round while it glides there)
        const c = S.theme().colors || {};
        const speaking = src.kind === 'cam' && Meet.levels.speaking.has(src.self ? 'me' : src.key) && src.mic;
        g.save();
        g.globalAlpha *= alpha;
        // its shadow, in its shape, and the dark under the picture
        drawShadow(g, opts.shadow || S.scene.shadow, r, round, rad);
        g.save();
        outline();
        g.clip();
        if (src.el) {
            const fit = opts.fit || (src.kind === 'screen' || src.kind === 'media' ? 'contain' : 'cover');
            if (fit === 'contain') {
                g.fillStyle = '#0b0d12';
                g.fillRect(x, y, w, h);
            }
            drawFit(g, src.el, x, y, w, h, fit, opts.crop, src.kind === 'cam' ? 0.42 : 0.5);
        } else if (src.kind === 'cam') {
            const col = Meet.colorFor(src.key);
            const gr = g.createLinearGradient(x, y, x + w, y + h);
            gr.addColorStop(0, '#2a2b21');
            gr.addColorStop(1, '#17180f');
            g.fillStyle = gr;
            g.fillRect(x, y, w, h);
            const ar = Math.min(w, h) * 0.2;
            g.fillStyle = col;
            g.beginPath();
            g.arc(x + w / 2, y + h / 2 - h * 0.03, ar, 0, TAU);
            g.fill();
            if (speaking) {
                g.strokeStyle = hexA(c.accent || '#FF5C4D', 0.9);
                g.lineWidth = ar * 0.08;
                g.beginPath();
                g.arc(x + w / 2, y + h / 2 - h * 0.03, ar * (1.12 + 0.05 * Math.sin(now / 120)), 0, TAU);
                g.stroke();
            }
            g.fillStyle = '#ffffff';
            g.font = font(700, ar * 0.8, S.theme().headingFont);
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(Meet.initials(src.name), x + w / 2, y + h / 2 - h * 0.03 + ar * 0.04);
        } else {
            g.fillStyle = '#0b0d12';
            g.fillRect(x, y, w, h);
            g.fillStyle = 'rgba(255,255,255,.5)';
            g.font = font(600, Math.min(w, h) * 0.06);
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText('Loading…', x + w / 2, y + h / 2);
        }
        g.restore();
        // speaking ring
        if (speaking && src.el && opts.ring !== false) {
            g.save();
            outline();
            g.strokeStyle = c.accent || '#FF5C4D';
            g.lineWidth = Math.max(2, Math.round(W / 480));
            g.shadowColor = hexA(c.accent || '#FF5C4D', 0.8);
            g.shadowBlur = Math.round(W / 160);
            g.stroke();
            g.restore();
        }
        // name tag (hidden while that person's lower third shows)
        const lower = S.scene.lower && S.scene.lower[src.key];
        const lowerOn = lower && (!lower.end || Meet.stageT() < lower.end);
        if (S.scene.names !== false && opts.names !== false && !src.phone && !lowerOn && src.name && h > S.H * 0.12) {
            const px = clamp(h * 0.055, S.H * 0.016, S.H * 0.03);
            g.font = font(600, px, S.theme().bodyFont);
            const label = src.name + (src.kind === 'cam' && src.self && !filmed() ? ' (you)' : '');
            const tw = Math.min(g.measureText(label).width, w * 0.7);
            const pad = px * 0.6, iconW = src.kind === 'cam' && !src.mic ? px * 1.3 : 0;
            // a circle's name sits in the middle, over its bottom edge
            const bx = round ? x + w / 2 - (tw + pad * 2 + iconW) / 2 : x + px * 0.6, by = round ? y + h - px * 1.9 : y + h - px * 2.2;
            g.fillStyle = 'rgba(10,12,18,.62)';
            rr(g, bx, by, tw + pad * 2 + iconW, px * 1.6, px * 0.5);
            g.fill();
            g.fillStyle = '#ffffff';
            g.textAlign = 'left';
            g.textBaseline = 'middle';
            g.fillText(label, bx + pad + iconW, by + px * 0.82, w * 0.7);
            if (iconW) micOff(g, bx + pad + px * 0.45, by + px * 0.8, px * 0.55);
        } else if (src.kind === 'cam' && !src.mic && h > S.H * 0.08) {
            const px = clamp(h * 0.05, S.H * 0.014, S.H * 0.026);
            // a circle's corner is outside it: the badge sits on its edge, top right
            const mx = round ? x + w / 2 + w * 0.354 : x + w - px * 1.6, my = round ? y + h / 2 - h * 0.354 : y + px * 1.6;
            g.fillStyle = 'rgba(10,12,18,.62)';
            g.beginPath();
            g.arc(mx, my, px * 1.05, 0, TAU);
            g.fill();
            micOff(g, mx, my, px * 0.55);
        }
        if (src.hand) {
            const px = clamp(h * 0.09, S.H * 0.025, S.H * 0.06);
            g.font = Math.round(px) + 'px "Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';
            g.textAlign = round ? 'center' : 'left';
            g.textBaseline = round ? 'middle' : 'top';
            const hx = round ? x + w / 2 - w * 0.354 : x + px * 0.35, hy = round ? y + h / 2 - h * 0.354 : y + px * 0.3;
            g.fillText('✋', hx, hy + Math.sin(now / 200) * px * 0.06);
        }
        g.restore();
    }
    S.drawTile = drawTile;
    function micOff(g, cx, cy, s) {
        g.save();
        g.strokeStyle = '#ff6b6b';
        g.fillStyle = '#ff6b6b';
        g.lineWidth = Math.max(1.5, s * 0.22);
        g.lineCap = 'round';
        rr(g, cx - s * 0.28, cy - s * 0.75, s * 0.56, s * 0.95, s * 0.28);
        g.fill();
        g.beginPath();
        g.arc(cx, cy, s * 0.55, 0.15 * Math.PI, 0.85 * Math.PI);
        g.stroke();
        g.beginPath();
        g.moveTo(cx - s * 0.8, cy - s * 0.8);
        g.lineTo(cx + s * 0.8, cy + s * 0.8);
        g.stroke();
        g.restore();
    }

    // ------------------------------------------------------------------
    // Overlays
    // ------------------------------------------------------------------

    function pseudoProject() {
        return { width: S.W, height: S.H, themeId: S.scene.themeId || C.themeId, tracks: [], background: null };
    }
    const ORDER = { fx: 0, frame: 1, sticker: 2, text: 3 };
    function drawOverlays(g, t, P) {
        if (!R) return;
        const list = (S.scene.overlays || []).slice().sort((a, b) => (ORDER[a.type] || 0) - (ORDER[b.type] || 0));
        for (const item of list) {
            if (!R.isActive(item, t)) continue;
            try {
                if (item.type === 'fx') R.fx.drawLayer(g, item, t, S.W, S.H, env);
                else if (item.type === 'frame') R.deco.drawFrame(g, item, t, S.W, S.H);
                else if (item.type === 'sticker') R.deco.drawSticker(g, item, t, S.W, S.H, env);
                else if (item.type === 'text') R.drawText(g, item, t, P, env);
            } catch (e) {
                if (!item._warned) console.warn('Meet: could not draw', item.type, e);
                item._warned = true;
            }
        }
    }

    function drawLowers(g, t, P, list) {
        if (!R || !S.scene.lower) return;
        for (const src of list) {
            const lw = S.scene.lower[src.key];
            // where that person is now: the Studio scene's biggest picture of them (meet-scenes.js), else their tile
            const r = (S.rectOf && S.rectOf(src.key)) || (S.tiles.get(src.key) && S.tiles.get(src.key).cur);
            if (!lw || !r || (lw.end && t >= lw.end)) continue;
            const [x, y, w, h] = r;
            const size = clamp(h / S.H * 1.05, 0.42, 0.95);
            const u = (Math.min(S.W, S.H) / 1080) * size;
            const bw = Math.min(w * 0.86, S.W * 0.46);
            const hh = (lw.title ? 165 : 94) * u;
            const item = {
                id: 'lower-' + src.key, type: 'text', start: lw.start || 0, in: 0, out: lw.end ? lw.end - (lw.start || 0) : 1e6, speed: 1,
                box: { x: (x + w * 0.04 + bw / 2) / S.W, y: (y + h - h * 0.06 - hh / 2) / S.H, w: bw / S.W, rot: 0 },
                enter: { type: 'wipe', dur: 0.7 }, exit: { type: 'fade', dur: 0.5 },
                // the person's current name and title (a rename shows at once), else what was shown
                text: { variant: 'lower', themeId: S.scene.themeId || C.themeId, size, label: src.name || lw.name || '', body: (src.headline !== undefined && src.headline !== null ? src.headline : lw.title) || '' },
                tanim: { in: 'letters-fade', inDur: 0.8 },
            };
            try {
                R.drawText(g, item, t, P, env);
            } catch (e) { /* skip this frame */ }
        }
    }
    S.drawLowers = drawLowers;
    S.drawOverlays = drawOverlays;

    /**
     * The banner, across the bottom, or in box ([x, y, w, h] px: a Studio "Banner" source).
     * banner = {text, mode: bar|ticker, start, tag?: a short label in its own box ("LIVE"), style?: BANNER_STYLES,
     *           anim?: BANNER_ANIMS (how it comes in, and the same way out), loop?: BANNER_LOOPS (while it shows),
     *           speed?: s|m|f (a ticker's), out?: stage seconds it started to leave (Hide plays the way out)}
     */
    const BANNER_ANIMS = [['rise', 'Rise up'], ['drop', 'Drop and bounce'], ['slide-l', 'Slide from the left'], ['slide-r', 'Slide from the right'],
        ['wipe', 'Wipe across'], ['split', 'Open from the middle'], ['pop', 'Pop'], ['flip', 'Flip'], ['fade', 'Fade'],
        ['unfold', 'Unfold from the tag'], ['type', 'Typewriter'], ['glitch', 'Glitch'], ['zoom', 'Zoom in'], ['blinds', 'Blinds']];
    const BANNER_STYLES = [['solid', 'Brand colour'], ['gradient', 'Gradient'], ['light', 'Light'], ['glass', 'Dark glass'], ['pill', 'Floating pill'], ['news', 'Newsroom'], ['neon', 'Neon']];
    const BANNER_LOOPS = [['none', 'Nothing'], ['shine', 'Shine'], ['pulse', 'Pulse'], ['glow', 'Glow'], ['breathe', 'Breathe'], ['dots', 'Moving dots']];
    S.BANNER_ANIMS = BANNER_ANIMS;
    S.BANNER_STYLES = BANNER_STYLES;
    S.BANNER_LOOPS = BANNER_LOOPS;
    const BANNER_IN = 0.6, BANNER_OUT = 0.5;
    const backOut = (p) => 1 + 2.70158 * Math.pow(p - 1, 3) + 1.70158 * Math.pow(p - 1, 2);
    function bounceOut(p) {
        const n = 7.5625, d = 2.75;
        if (p < 1 / d) return n * p * p;
        if (p < 2 / d) return n * (p -= 1.5 / d) * p + 0.75;
        if (p < 2.5 / d) return n * (p -= 2.25 / d) * p + 0.9375;
        return n * (p -= 2.625 / d) * p + 0.984375;
    }
    /** Where the banner is in its way in (0 → 1) and out (1 → 0) at t; null once it has gone. */
    function bannerPhase(b, t) {
        const kIn = clamp((t - (b.start || 0)) / BANNER_IN, 0, 1);
        if (b.out == null) return kIn;
        const kOut = clamp((t - b.out) / BANNER_OUT, 0, 1);
        return kOut >= 1 ? null : Math.min(kIn, 1 - kOut);
    }
    S.bannerShowing = (t) => {
        const b = S.scene.banner;
        return !!(b && b.text && bannerPhase(b, t == null ? Meet.stageT() : t) !== null);
    };
    function drawBanner(g, t, box) {
        const b = S.scene.banner;
        if (!b || !b.text) return;
        const k = bannerPhase(b, t);
        if (k === null) return;
        const th = S.theme(), c = th.colors || {};
        const primary = c.primary || '#FFD43B', accent = c.accent || '#FF5C4D';
        const style = b.style || 'solid', anim = b.anim || 'rise', loop = b.loop || 'none';
        const pill = style === 'pill' && !box;
        let x0 = box ? box[0] : 0, W = box ? box[2] : S.W;
        let bh = box ? box[3] : S.H * 0.075, y = box ? box[1] : S.H - bh;
        if (pill) {
            // a rounded bar that floats a little above the bottom, not edge to edge
            bh = S.H * 0.07;
            W = S.W * 0.84;
            x0 = (S.W - W) / 2;
            y = S.H - bh - S.H * 0.03;
        }
        const leaving = b.out != null && t >= b.out;
        const p = k, e = ease(p);
        const showT = Math.max(0, t - (b.start || 0));
        g.save();
        if (box) {
            g.beginPath();
            g.rect(box[0], box[1], box[2], box[3]);
            g.clip();
        }
        // ---- how it comes in (and goes out, the same way back)
        let alpha = 1;
        const cx = x0 + W / 2, cy = y + bh / 2;
        switch (anim) {
            case 'drop': g.translate(0, -(1 - (leaving ? e : bounceOut(p))) * bh * 2.2); alpha = Math.min(1, p * 3); break;
            case 'slide-l': g.translate(-(1 - e) * (W + x0), 0); break;
            case 'slide-r': g.translate((1 - e) * (S.W - x0), 0); break;
            case 'wipe': g.beginPath(); g.rect(x0, y - bh, W * e, bh * 3); g.clip(); break;
            case 'split': g.beginPath(); g.rect(cx - (W / 2) * e, y - bh, W * e, bh * 3); g.clip(); break;
            case 'pop': {
                const sc = leaving ? 0.7 + 0.3 * e : Math.max(0.01, backOut(p) * 0.3 + 0.7 * Math.min(1, p * 1.2));
                g.translate(cx, cy); g.scale(sc, sc); g.translate(-cx, -cy); alpha = Math.min(1, p * 2.5); break;
            }
            case 'flip': g.translate(cx, cy); g.scale(1, Math.max(0.01, e)); g.translate(-cx, -cy); alpha = Math.min(1, p * 2); break;
            case 'fade': alpha = e; break;
            case 'zoom': { const sc = 1.6 - 0.6 * e; g.translate(cx, cy); g.scale(sc, sc); g.translate(-cx, -cy); alpha = e; break; }
            case 'blinds': {
                g.beginPath();
                const n = 8, sw = W / n;
                for (let i = 0; i < n; i++) g.rect(x0 + i * sw, y - bh, sw * e, bh * 3);
                g.clip();
                break;
            }
            case 'unfold': {
                // the tag (or a square) first, then the bar opens out of it
                const tagW = bh * 1.1;
                const open = clamp((p - 0.35) / 0.65, 0, 1);
                g.beginPath(); g.rect(x0, y - bh, tagW + (W - tagW) * ease(open), bh * 3); g.clip();
                alpha = Math.min(1, p * 3);
                break;
            }
            case 'glitch': {
                alpha = Math.min(1, p * 2);
                if (p < 1 || (showT < 1.2 && !leaving)) {
                    const j = (1 - p) * bh * 0.5 + (showT < 1.2 ? bh * 0.06 : 0);
                    g.translate((Math.sin(t * 91) * 0.5 + Math.sin(t * 37)) * j, Math.sin(t * 53) * j * 0.3);
                }
                break;
            }
            case 'type': alpha = Math.min(1, p * 4); break;
            default: g.translate(0, (1 - e) * bh); alpha = e; // rise
        }
        g.globalAlpha *= alpha;
        // ---- the bar
        const breathe = loop === 'breathe' ? 1 + Math.sin(showT * 2.4) * 0.012 : 1;
        if (breathe !== 1) {
            g.translate(cx, cy); g.scale(breathe, breathe); g.translate(-cx, -cy);
        }
        const rad = pill ? bh / 2 : style === 'neon' ? bh * 0.18 : 0;
        const barPath = () => {
            if (rad) rr(g, x0, y, W, bh, rad);
            else {
                g.beginPath();
                g.rect(x0, y, W, bh);
            }
        };
        let ink = c.text || '#ffffff';
        g.save();
        if (loop === 'glow' || style === 'neon') {
            g.shadowColor = style === 'neon' ? accent : primary;
            g.shadowBlur = bh * (0.35 + (loop === 'glow' ? 0.25 * (1 + Math.sin(showT * 3)) : 0));
        } else if (pill) {
            g.shadowColor = 'rgba(0,0,0,.35)';
            g.shadowBlur = bh * 0.4;
            g.shadowOffsetY = bh * 0.08;
        }
        barPath();
        if (style === 'gradient') {
            const gr = g.createLinearGradient(x0, 0, x0 + W, 0);
            gr.addColorStop(0, primary);
            gr.addColorStop(1, accent);
            g.fillStyle = gr;
        } else if (style === 'light') {
            g.fillStyle = '#ffffff';
            ink = '#1c1d16';
        } else if (style === 'glass' || style === 'neon') {
            g.fillStyle = 'rgba(20,21,15,0.82)';
            ink = '#ffffff';
        } else if (style === 'news') {
            g.fillStyle = '#ffffff';
            ink = '#1c1d16';
        } else g.fillStyle = primary;
        g.fill();
        g.restore();
        g.save();
        barPath();
        g.clip();
        if (style === 'neon') {
            g.lineWidth = Math.max(2, bh * 0.05);
            g.strokeStyle = accent;
            rr(g, x0 + g.lineWidth / 2, y + g.lineWidth / 2, W - g.lineWidth, bh - g.lineWidth, Math.max(0, rad - g.lineWidth / 2));
            g.stroke();
        } else if (style === 'glass') {
            g.fillStyle = accent;
            g.fillRect(x0, y, Math.max(3, bh * 0.09), bh);
        } else if (style === 'news') {
            g.fillStyle = primary;
            g.fillRect(x0, y + bh * 0.86, W, bh * 0.14);
        } else if (!pill) {
            // the accent strip along the top; it pulses with "Pulse"
            const strip = Math.max(2, bh * (loop === 'pulse' ? 0.06 + 0.05 * (0.5 + 0.5 * Math.sin(showT * 4)) : 0.06));
            g.fillStyle = style === 'light' ? primary : accent;
            g.fillRect(x0, y, W, strip);
        }
        if (loop === 'pulse' && (pill || style === 'glass' || style === 'news' || style === 'neon')) {
            g.save();
            g.globalAlpha *= 0.18 * (0.5 + 0.5 * Math.sin(showT * 4));
            g.fillStyle = '#ffffff';
            g.fillRect(x0, y, W, bh);
            g.restore();
        }
        // ---- the tag: a short label in its own box at the start ("LIVE", "BREAKING")
        let left = x0 + (pill ? bh * 0.45 : 0);
        const tag = String(b.tag || '').trim().toUpperCase();
        if (tag) {
            g.font = font(800, bh * 0.36, th.headingFont);
            const tw = g.measureText(tag).width + bh * 0.7;
            g.fillStyle = style === 'gradient' || style === 'solid' ? (style === 'gradient' ? '#1c1d16' : accent) : accent;
            if (pill) {
                rr(g, x0 + bh * 0.14, y + bh * 0.14, tw, bh * 0.72, bh * 0.36);
                g.fill();
            } else g.fillRect(x0, y, tw, bh);
            g.fillStyle = '#ffffff';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(tag, (pill ? x0 + bh * 0.14 : x0) + tw / 2, y + bh * 0.54);
            left = (pill ? x0 + bh * 0.14 : x0) + tw + bh * 0.3;
        }
        // ---- the words
        g.font = font(700, bh * 0.42, th.headingFont);
        g.fillStyle = ink;
        g.textBaseline = 'middle';
        const right = x0 + W - (pill ? bh * 0.45 : 0);
        if (b.mode === 'ticker') {
            const text = b.text + '     •     ';
            const tw = g.measureText(text).width;
            const speed = S.W * ({ s: 0.04, m: 0.07, f: 0.12 }[b.speed] || 0.07);
            g.save();
            g.beginPath();
            g.rect(left, y, right - left, bh);
            g.clip();
            g.textAlign = 'left';
            let x = left - ((showT * speed) % tw);
            for (; x < right; x += tw) g.fillText(text, x, y + bh * 0.55);
            g.restore();
        } else {
            let text = b.text;
            if (anim === 'type' && !leaving) text = text.slice(0, Math.floor(clamp((showT - 0.15) / Math.max(0.6, text.length * 0.045), 0, 1) * text.length));
            g.textAlign = 'center';
            const mid = tag ? (left + right) / 2 : x0 + W / 2;
            g.fillText(text, mid, y + bh * 0.55, (right - left) * 0.94);
            if (anim === 'type' && !leaving && text.length < b.text.length && Math.floor(showT * 3) % 2 === 0) {
                const w = Math.min(g.measureText(text).width, (right - left) * 0.94);
                g.fillRect(mid + w / 2 + bh * 0.06, y + bh * 0.28, Math.max(2, bh * 0.05), bh * 0.5);
            }
        }
        // ---- while it shows: a shine that sweeps across, or moving dots along the bottom edge
        if (loop === 'shine') {
            const period = 3.2, sp = (showT % period) / period;
            const sx = x0 - W * 0.3 + sp * W * 1.6;
            const gr = g.createLinearGradient(sx - bh * 2, 0, sx + bh * 2, 0);
            gr.addColorStop(0, 'rgba(255,255,255,0)');
            gr.addColorStop(0.5, 'rgba(255,255,255,0.35)');
            gr.addColorStop(1, 'rgba(255,255,255,0)');
            g.fillStyle = gr;
            g.fillRect(x0, y, W, bh);
        } else if (loop === 'dots') {
            const n = 18, gap = W / n, off = (showT * S.W * 0.05) % gap;
            g.fillStyle = style === 'light' || style === 'news' ? primary : 'rgba(255,255,255,0.55)';
            for (let i = -1; i <= n; i++) {
                g.beginPath();
                g.arc(x0 + i * gap + off, y + bh * 0.92, Math.max(1.2, bh * 0.035), 0, TAU);
                g.fill();
            }
        }
        g.restore();
        g.restore();
    }
    S.drawBanner = drawBanner;

    function drawLogo(g) {
        if (!S.scene.logo || !brandLogo || !brandLogo.complete || !brandLogo.naturalWidth) return;
        const H = S.H, W = S.W;
        const h = H * 0.07, w = Math.min(W * 0.18, h * brandLogo.naturalWidth / brandLogo.naturalHeight);
        g.save();
        g.globalAlpha = 0.9;
        g.shadowColor = 'rgba(0,0,0,.35)';
        g.shadowBlur = H * 0.01;
        g.drawImage(brandLogo, W - w - H * 0.04, H * 0.04, w, w * brandLogo.naturalHeight / brandLogo.naturalWidth);
        g.restore();
    }

    /** Others watch this very canvas (recording, live, a webinar's audience): it must make sense to them too. */
    const filmed = () => (Meet.live && Meet.live.running()) || (Meet.cast && Meet.cast.running()) || (Meet.recorder && ['starting', 'recording', 'paused'].includes(Meet.recorder.state));

    /**
     * "Made with LemonJuice" (Free plan), bottom right, all the time: drawn after
     * everything else, from a clean drawing state, so no layer, effect or
     * pop-up of a scene can cover, hide or change it.
     */
    function drawWatermark(g) {
        if (!C.watermark || !R) return;
        // above the banner when there is one
        R.drawMeetlyMark(g, S.W, S.H, S.scene.banner ? S.H * 0.075 : 0);
    }

    function drawChatPin(g, t, P) {
        const cp = S.scene.chatPin;
        if (!cp || !R) return;
        const item = {
            id: 'chatpin', type: 'text', start: cp.start || 0, in: 0, out: 1e6, speed: 1,
            box: { x: 0.26, y: 0.17, w: 0.42, rot: 0 }, enter: { type: 'pop', dur: 0.5 }, exit: { type: 'fade', dur: 0.4 },
            text: { variant: 'bubble', themeId: S.scene.themeId || C.themeId, size: 0.62, label: cp.name || '', body: cp.body || '' },
        };
        try {
            R.drawText(g, item, t, P, env);
        } catch (e) { /* skip */ }
    }

    /** The hot-seat timer, top right, or centred in box ([x, y, w, h] px: a Studio "Timer" source). */
    function drawTimer(g, box) {
        const tm = S.scene.timer;
        if (!tm || !tm.until) return;
        const left = (tm.until - Meet.now()) / 1000;
        const W = S.W, H = S.H, th = S.theme(), c = th.colors || {};
        const over = left <= 0;
        const txt = over ? 'Time’s up' : Meet.fmt(Math.ceil(left));
        let px = box ? box[3] / 1.7 : H * 0.04;
        g.save();
        g.font = font(800, px, th.headingFont);
        const label = tm.label ? tm.label + '  ' : '';
        g.font = font(600, px * 0.6, th.bodyFont);
        let lw = label ? g.measureText(label).width : 0;
        g.font = font(800, px, th.headingFont);
        let tw = g.measureText(txt).width;
        if (box && lw + tw + px * 1.4 > box[2]) {
            // narrower box: smaller text
            const k = box[2] / (lw + tw + px * 1.4);
            px *= k;
            lw *= k;
            tw *= k;
        }
        const bw = lw + tw + px * 1.4, bh = px * 1.7;
        const x = box ? box[0] + (box[2] - bw) / 2 : W - bw - H * 0.04;
        const y = box ? box[1] + (box[3] - bh) / 2 : (S.scene.logo && brandLogo ? H * 0.13 : H * 0.04);
        const warn = !over && left <= 30;
        const pulse = over || warn ? 0.6 + 0.4 * Math.abs(Math.sin(performance.now() / (over ? 260 : 420))) : 1;
        g.fillStyle = over ? 'rgba(220,53,69,' + (0.75 * pulse + 0.2) + ')' : warn ? 'rgba(241,180,76,.92)' : 'rgba(10,12,18,.72)';
        rr(g, x, y, bw, bh, bh / 2);
        g.fill();
        g.textBaseline = 'middle';
        g.textAlign = 'left';
        if (label) {
            g.font = font(600, px * 0.6, th.bodyFont);
            g.fillStyle = warn ? '#1c1d16' : 'rgba(255,255,255,.85)';
            g.fillText(label, x + px * 0.7, y + bh / 2 + px * 0.04);
        }
        g.font = font(800, px, th.headingFont);
        g.fillStyle = warn ? '#1c1d16' : '#ffffff';
        g.fillText(txt, x + px * 0.7 + lw, y + bh / 2 + px * 0.04);
        g.restore();
        if (!tm._rang && left <= 0 && left > -2) {
            tm._rang = true;
            Meet.audio.playSfx('timesup', 0.8);
        }
    }
    S.drawTimer = drawTimer;

    const CARDS = {
        starting: { title: 'Starting soon', sub: 'Grab a coffee, we’ll begin in a moment.' },
        brb: { title: 'Be right back', sub: 'Stay tuned!' },
        ending: { title: 'Thanks for watching!', sub: 'See you next time.' },
        title: { title: '', sub: '' },
    };
    S.CARDS = CARDS;
    /** A full-screen card, or the same card shrunk into box ([x, y, w, h] px: a Studio "Card" source). */
    function drawCard(g, t, P, box) {
        if (!S.scene.card) return false;
        if (!box) return cardBody(g, t, P);
        const s = Math.max(box[2] / S.W, box[3] / S.H);
        g.save();
        g.beginPath();
        g.rect(box[0], box[1], box[2], box[3]);
        g.clip();
        g.translate(box[0] + (box[2] - S.W * s) / 2, box[1] + (box[3] - S.H * s) / 2);
        g.scale(s, s);
        const done = cardBody(g, t, P);
        g.restore();
        return done;
    }
    S.drawCard = drawCard;
    /**
     * The card's designs (card.d) and what it shows (card.sh: on/off per part,
     * the rest as in CARD_SHOW). card = {key, title, sub, until?, start, d?,
     * sh?: {logo, title, sub, count, date, brand, web}, web?: a footer line,
     * img?: {src, mid?} a picture (the Photo and Split designs)}.
     */
    S.CARD_DESIGNS = { aurora: 'Aurora', minimal: 'Minimal', bold: 'Bold', split: 'Split', neon: 'Neon', photo: 'Photo', light: 'Light' };
    S.CARD_SHOW = { logo: 1, title: 1, sub: 1, count: 1, date: 0, brand: 1, web: 1 };
    const pictures = new Map();
    /** A picture by its link, once it loaded (cached, at most 16). */
    function pictureFor(src) {
        if (!src) return null;
        let img = pictures.get(src);
        if (!img) {
            img = new Image();
            img.crossOrigin = 'anonymous';
            img.decoding = 'async';
            img.src = src;
            pictures.set(src, img);
            if (pictures.size > 16) pictures.delete(pictures.keys().next().value);
        }
        return img.complete && img.naturalWidth ? img : null;
    }
    S.pictureFor = pictureFor;
    function cardBody(g, t, P) {
        const cd = S.scene.card;
        if (!cd) return false;
        const W = S.W, H = S.H, th = S.theme(), c = th.colors || {};
        const k = clamp((t - (cd.start || 0)) / 0.6, 0, 1);
        const d = S.CARD_DESIGNS[cd.d] ? cd.d : 'aurora';
        const sh = Object.assign({}, S.CARD_SHOW, cd.sh || {});
        const pic = cd.img && cd.img.src ? pictureFor(cd.img.src) : null;
        const def = CARDS[cd.key] || CARDS.title;
        const title = sh.title ? cd.title || def.title || C.title || '' : '';
        const sub = sh.sub ? (cd.sub !== undefined && cd.sub !== null && cd.sub !== '' ? cd.sub : def.sub) : '';
        g.save();
        g.globalAlpha *= ease(k);
        cardBackground(g, d, W, H, t, c, pic);
        g.restore();
        if (d === 'aurora') {
            if (R && title) {
                const item = {
                    id: 'card-title', type: 'text', start: cd.start || 0, in: 0, out: 1e6, speed: 1,
                    box: { x: 0.5, y: 0.42, w: 0.72, rot: 0 }, enter: { type: 'none', dur: 0.4 }, exit: { type: 'none', dur: 0.4 },
                    text: { variant: 'title', themeId: S.scene.themeId || C.themeId, size: 1, label: sh.brand ? brandName() : '', body: title },
                    tanim: { in: 'letters-rise', inDur: 1.1, loop: cd.key === 'starting' ? 'shimmer' : 'none' },
                };
                try {
                    R.drawText(g, item, t, P, env);
                } catch (e) { /* skip */ }
            }
            g.save();
            g.globalAlpha *= ease(k);
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillStyle = 'rgba(255,255,255,.86)';
            g.font = font(500, H * 0.034, th.bodyFont);
            if (sub) g.fillText(sub, W / 2, H * 0.62, W * 0.8);
            if (cd.until && sh.count) {
                g.font = font(800, H * 0.075, th.headingFont);
                g.fillStyle = c.accent || '#FF5C4D';
                g.fillText(countdown(cd), W / 2, H * 0.74);
            }
            g.restore();
        } else {
            const light = d === 'light';
            const left = d === 'bold' || d === 'split';
            const lines = [];
            if (sh.brand && brandName()) lines.push({ text: brandName().toUpperCase(), f: font(800, H * 0.026, th.bodyFont), col: d === 'bold' ? 'rgba(255,255,255,.8)' : c.accent || '#FF5C4D', h: H * 0.05, spacing: 1 });
            for (const line of wrap(g, title, font(800, H * 0.095, th.headingFont), left ? W * (d === 'split' ? 0.44 : 0.78) : W * 0.82, 2)) lines.push({ text: line, f: font(800, H * 0.095, th.headingFont), col: light ? '#1c1d16' : '#ffffff', h: H * 0.11, glow: d === 'neon' ? c.accent || '#FF5C4D' : null });
            if (sub) lines.push({ text: sub, f: font(500, H * 0.036, th.bodyFont), col: light ? 'rgba(28,29,22,.72)' : 'rgba(255,255,255,.82)', h: H * 0.07, gap: H * 0.02 });
            if (cd.until && sh.count) lines.push({ text: countdown(cd), f: font(800, H * 0.08, th.headingFont), col: d === 'bold' ? '#ffffff' : c.accent || '#FF5C4D', h: H * 0.11, gap: H * 0.02, glow: d === 'neon' ? c.accent || '#FF5C4D' : null });
            const total = lines.reduce((sum, l) => sum + l.h + (l.gap || 0), 0);
            let y = H * 0.5 - total / 2;
            const x = left ? W * 0.08 : W / 2;
            g.save();
            g.textAlign = left ? 'left' : 'center';
            g.textBaseline = 'middle';
            lines.forEach((l, i) => {
                y += l.gap || 0;
                const kk = ease(clamp((t - (cd.start || 0) - 0.15 - i * 0.08) / 0.6, 0, 1));
                g.globalAlpha = kk;
                g.font = l.f;
                g.fillStyle = l.col;
                if (l.glow) {
                    g.shadowColor = l.glow;
                    g.shadowBlur = H * 0.03;
                }
                if (l.spacing && 'letterSpacing' in g) g.letterSpacing = Math.round(H * 0.004) + 'px';
                g.fillText(l.text, x, y + l.h / 2 + (1 - kk) * H * 0.03, left ? W * 0.84 : W * 0.86);
                if ('letterSpacing' in g) g.letterSpacing = '0px';
                g.shadowBlur = 0;
                y += l.h;
            });
            // a short accent line under the words (Minimal, Bold, Light)
            if (d === 'minimal' || d === 'bold' || d === 'light') {
                g.globalAlpha = ease(k);
                g.fillStyle = d === 'bold' ? '#ffffff' : c.accent || '#FF5C4D';
                const lw = W * 0.08 * ease(clamp((t - (cd.start || 0) - 0.3) / 0.6, 0, 1));
                g.fillRect(left ? x : x - lw / 2, y + H * 0.025, lw, Math.max(3, H * 0.006));
            }
            g.restore();
        }
        // the logo at the top, the date and the footer line at the bottom
        g.save();
        g.globalAlpha *= ease(k);
        g.textBaseline = 'middle';
        const lightText = d === 'light';
        if (sh.logo && brandLogo && brandLogo.complete && brandLogo.naturalWidth) {
            const h = H * 0.09, w = h * brandLogo.naturalWidth / brandLogo.naturalHeight;
            const lx = d === 'bold' || d === 'split' ? W * 0.08 : W / 2 - w / 2;
            g.drawImage(brandLogo, lx, H * 0.08, w, h);
        }
        const foot = [];
        if (sh.date) {
            const now = new Date(Meet.now());
            foot.push(now.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' }) + ' · ' + now.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        }
        if (sh.web && cd.web) foot.push(String(cd.web));
        if (foot.length) {
            g.font = font(600, H * 0.026, th.bodyFont);
            g.fillStyle = lightText ? 'rgba(28,29,22,.6)' : 'rgba(255,255,255,.72)';
            g.textAlign = d === 'bold' || d === 'split' ? 'left' : 'center';
            g.fillText(foot.join('   ·   '), d === 'bold' || d === 'split' ? W * 0.08 : W / 2, H * 0.92, W * 0.84);
        }
        g.restore();
        return k >= 1;
    }
    function countdown(cd) {
        const left = Math.max(0, (cd.until - Meet.now()) / 1000);
        return left > 0 ? Meet.fmt(Math.ceil(left)) : 'Starting now';
    }
    /** Up to max lines of text that fit in width (the last one shortened with an ellipsis). */
    function wrap(g, text, f, width, max) {
        text = String(text || '').trim();
        if (!text) return [];
        g.save();
        g.font = f;
        const words = text.split(/\s+/), out = [];
        let line = '';
        for (const w of words) {
            const next = line ? line + ' ' + w : w;
            if (g.measureText(next).width <= width || !line) {
                line = next;
            } else {
                out.push(line);
                line = w;
            }
        }
        if (line) out.push(line);
        if (out.length > max) {
            out.length = max;
            out[max - 1] = out[max - 1].replace(/\s*\S*$/, '') + '…';
        }
        g.restore();
        return out;
    }
    /** The card's background in its design. */
    function cardBackground(g, d, W, H, t, c, pic) {
        const primary = c.primary || '#FFD43B', accent = c.accent || '#FF5C4D', ink = c.stroke || '#111827';
        if (d === 'photo' && pic) {
            drawFit(g, pic, 0, 0, W, H, 'cover');
            const gr = g.createLinearGradient(0, 0, 0, H);
            gr.addColorStop(0, 'rgba(0,0,0,.35)');
            gr.addColorStop(1, 'rgba(0,0,0,.7)');
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
            return;
        }
        if (d === 'minimal') {
            g.fillStyle = mix(ink, '#000000', 0.35);
            g.fillRect(0, 0, W, H);
            const rad = g.createRadialGradient(W / 2, H / 2, 0, W / 2, H / 2, W * 0.7);
            rad.addColorStop(0, 'rgba(255,255,255,.05)');
            rad.addColorStop(1, 'rgba(0,0,0,.35)');
            g.fillStyle = rad;
            g.fillRect(0, 0, W, H);
            return;
        }
        if (d === 'light') {
            const gr = g.createLinearGradient(0, 0, W, H);
            gr.addColorStop(0, '#ffffff');
            gr.addColorStop(1, '#e9ecf6');
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
            g.fillStyle = hexA(primary, 0.1);
            g.beginPath();
            g.arc(W * 0.88 + Math.sin(t * 0.2) * W * 0.02, H * 0.15, H * 0.45, 0, TAU);
            g.fill();
            return;
        }
        if (d === 'bold') {
            g.fillStyle = primary;
            g.fillRect(0, 0, W, H);
            g.save();
            g.translate(W * 0.78 + Math.sin(t * 0.25) * W * 0.02, H / 2);
            g.rotate(-0.35);
            g.fillStyle = accent;
            g.fillRect(-W * 0.08, -H, W * 0.12, H * 2);
            g.fillStyle = hexA('#ffffff', 0.12);
            g.fillRect(W * 0.07, -H, W * 0.03, H * 2);
            g.restore();
            return;
        }
        if (d === 'split') {
            const gr = g.createLinearGradient(0, 0, W * 0.55, H);
            gr.addColorStop(0, mix(ink, '#000000', 0.2));
            gr.addColorStop(1, mix(primary, '#000000', 0.35));
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
            const x0 = W * 0.55;
            if (pic) {
                g.save();
                g.beginPath();
                g.rect(x0, 0, W - x0, H);
                g.clip();
                drawFit(g, pic, x0, 0, W - x0, H, 'cover');
                g.restore();
            } else {
                g.fillStyle = hexA(accent, 0.85);
                g.fillRect(x0, 0, W - x0, H);
                for (let i = 0; i < 6; i++) {
                    g.strokeStyle = 'rgba(255,255,255,' + (0.08 + i * 0.02) + ')';
                    g.lineWidth = H * 0.004;
                    g.beginPath();
                    g.arc(W * 0.78, H * 0.5, H * (0.08 + i * 0.07) + Math.sin(t * 0.8 + i) * H * 0.01, 0, TAU);
                    g.stroke();
                }
            }
            g.fillStyle = accent;
            g.fillRect(x0 - Math.max(3, W * 0.004), 0, Math.max(3, W * 0.004), H);
            return;
        }
        if (d === 'neon') {
            g.fillStyle = '#06060d';
            g.fillRect(0, 0, W, H);
            g.strokeStyle = hexA(primary, 0.16);
            g.lineWidth = 1;
            const step = H / 12, off = (t * 12) % step;
            for (let y = off; y < H; y += step) {
                g.beginPath();
                g.moveTo(0, y);
                g.lineTo(W, y);
                g.stroke();
            }
            for (let x = 0; x < W; x += step) {
                g.beginPath();
                g.moveTo(x, 0);
                g.lineTo(x, H);
                g.stroke();
            }
            g.save();
            g.shadowColor = accent;
            g.shadowBlur = H * 0.04;
            g.strokeStyle = accent;
            g.lineWidth = H * 0.006;
            rr(g, W * 0.05, H * 0.07, W * 0.9, H * 0.86, H * 0.04);
            g.stroke();
            g.restore();
            return;
        }
        // aurora (and Photo while its picture loads)
        const gr = g.createLinearGradient(0, 0, W, H);
        gr.addColorStop(0, mix(ink, '#000000', 0.2));
        gr.addColorStop(1, mix(c.primary || '#334155', '#000000', 0.35));
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
        for (let i = 0; i < 3; i++) {
            const cx = W * (0.2 + 0.3 * i) + Math.sin(t * 0.3 + i * 2) * W * 0.08, cy = H * (0.3 + 0.2 * Math.cos(t * 0.25 + i));
            const rad = g.createRadialGradient(cx, cy, 0, cx, cy, W * 0.35);
            rad.addColorStop(0, hexA(i === 1 ? accent : primary, 0.18));
            rad.addColorStop(1, hexA(primary, 0));
            g.fillStyle = rad;
            g.fillRect(0, 0, W, H);
        }
    }
    function brandName() {
        return (C.brand && C.brand.name) || '';
    }

    function drawReactions(g, now) {
        const H = S.H, W = S.W;
        S.reactions = S.reactions.filter((r) => now - r.t0 < 3400);
        for (const r of S.reactions) {
            const p = (now - r.t0) / 3400;
            const y = H * (0.92 - 0.75 * p);
            const x = r.x * W + Math.sin(p * 9 + r.seed) * W * 0.018;
            const s = H * (0.055 + 0.02 * Math.sin(p * Math.PI));
            g.save();
            g.globalAlpha = p < 0.1 ? p / 0.1 : p > 0.75 ? (1 - p) / 0.25 : 1;
            g.font = Math.round(s) + 'px "Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(r.emoji, x, y);
            if (r.name && p < 0.6) {
                g.font = font(600, H * 0.018);
                g.fillStyle = 'rgba(255,255,255,.9)';
                g.strokeStyle = 'rgba(0,0,0,.6)';
                g.lineWidth = 3;
                g.strokeText(r.name, x, y + s * 0.75);
                g.fillText(r.name, x, y + s * 0.75);
            }
            g.restore();
        }
    }
    S.react = function (emoji, name) {
        S.reactions.push({ emoji, name: name || '', t0: performance.now(), x: 0.08 + Math.random() * 0.84, seed: Math.random() * 6 });
        if (S.reactions.length > 60) S.reactions.shift();
    };

    // ------------------------------------------------------------------
    // The frame
    // ------------------------------------------------------------------

    let lastSig = '';
    /** Where each picture settled ({key: [x, y, w, h] fractions}): the recording's speaker log and layout timeline. */
    S.setTargets = function (targets) {
        const sig = JSON.stringify(targets);
        if (sig === lastSig) return;
        lastSig = sig;
        S.targets = targets;
        S.layoutVersion++;
    };
    S.render = function () {
        const g = S.g;
        if (!g) return;
        const W = S.W, H = S.H;
        const now = performance.now();
        const t = Meet.stageT();
        const P = pseudoProject();
        if (R) {
            R.current = P;
            R.currentEnv = env;
        }
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalAlpha = 1;
        g.filter = 'none';
        backdrop(g, W, H);

        // a Studio scene can place the card, the banner and the timer itself (meet-scenes.js); else they take their usual spots
        const placed = S.placed ? S.placed() : null;
        const cardFull = S.scene.card && !(placed && placed.card) && (t - (S.scene.card.start || 0)) > 0.6;
        const list = S.sources();
        // the Studio's scenes: the live scene's sources, and a Cut or Fade from the one before (meet-scenes.js);
        // it keeps S.mode, S.targets and S.hitboxes up to date itself, and says false for a room without scenes
        const scened = !!(S.drawScene && S.drawScene(g, t, now, P, list, cardFull));
        if (!scened) {
            const { mode, rects } = layout(list);
            S.mode = mode;
            const order = S.drawOrder(list, mode);
            // the settled layout, for the recording's speaker framing
            const targets = {};
            for (const [key, r] of rects) if (r) targets[key] = [r[0] / W, r[1] / H, r[2] / W, r[3] / H].map((v) => Math.round(v * 1000) / 1000);
            S.setTargets(targets);
            S.hitboxes = [];
            if (!cardFull) legacyTiles(g, t, now, P, order, rects, mode === 'free');
        }
        if (!scened || cardFull) drawOverlays(g, t, P); // the scenes draw each scene's own effects themselves
        if (!cardFull) {
            drawChatPin(g, t, P);
            if (!(placed && placed.banner)) drawBanner(g, t);
            if (!(placed && placed.timer)) drawTimer(g);
        }
        if (!(placed && placed.card)) drawCard(g, t, P);
        if (S.drawSponsor) S.drawSponsor(g, t);
        if (S.drawCallouts) S.drawCallouts(g, t);
        if (S.drawProduct) S.drawProduct(g, t);
        if (S.drawComment && !(placed && placed.comment)) S.drawComment(g, t); // the comment on screen (meet-comments.js) unless a scene places it
        if (S.drawCues) S.drawCues(g, t); // a pre-recorded webinar's auto-pilot (meet-autopilot.js)
        if (S.drawPoll && !(placed && placed.poll)) S.drawPoll(g, t); // polls and questions (meet-polls.js) unless a scene places them
        if (S.drawQuestion && !(placed && placed.qa)) S.drawQuestion(g, t);
        drawLogo(g);
        if (S.drawBumper) S.drawBumper(g, t); // a bumper between scenes (meet-bumpers.js) covers all of the above
        drawReactions(g, now);
        if (S.drawInk) S.drawInk(g); // pointing and drawing while presenting (meet-ink.js), on top of everything
        g.restore();
        // after the restore: whatever the scene left set (a clip, a filter, a blend) is gone
        drawWatermark(g);
        Meet.emit('rendered');
    };
    /** The stage before the Studio's scenes: one auto layout over the whole stage, tiles gliding to their places. */
    function legacyTiles(g, t, now, P, list, rects, free) {
        const seen = new Set();
        for (const src of list) {
            const r = rects.get(src.key);
            seen.add(src.key);
            let tile = S.tiles.get(src.key);
            if (!r) {
                if (tile) tile.hidden = true;
                continue;
            }
            if (!tile) {
                tile = { cur: r.slice(), from: r.slice(), target: r.slice(), t0: now, born: now };
                S.tiles.set(src.key, tile);
            } else if (tile.hidden || tile.target.some((v, i) => Math.abs(v - r[i]) > 0.5)) {
                tile.from = tile.hidden ? r.slice() : tile.cur.slice();
                tile.target = r.slice();
                tile.t0 = now;
                if (tile.hidden) tile.born = now;
                tile.hidden = false;
            }
            const p = ease(clamp((now - tile.t0) / 450, 0, 1));
            tile.cur = tile.from.map((v, i) => v + (tile.target[i] - v) * p);
            if (S.drag && S.drag.key === src.key) tile.cur = tile.from = tile.target = r.slice(); // follows the pointer, no glide
            const alpha = clamp((now - tile.born) / 350, 0, 1);
            const own = free || isDevice(src);
            const round = own && circled(src); // a circle where the host moves it (Free, or a device)
            drawTile(g, src, tile.cur, alpha, now, round ? { circle: true } : undefined);
            S.hitboxes.push({ key: src.key, kind: src.kind, name: src.name, rect: tile.cur, box: [0, 0, S.W, S.H], free: own, keep: own && (shaped(src) || round), circle: round });
        }
        for (const key of Array.from(S.tiles.keys())) if (!seen.has(key)) S.tiles.delete(key);
        drawLowers(g, t, P, list);
    }

    /** The source under a point of the canvas (CSS pixels of its element). */
    S.hit = function (clientX, clientY) {
        const el = S.canvas;
        const b = el.getBoundingClientRect();
        const x = (clientX - b.left) / b.width * S.W, y = (clientY - b.top) / b.height * S.H;
        for (let i = S.hitboxes.length - 1; i >= 0; i--) {
            const h = S.hitboxes[i], [rx, ry, rw, rh] = h.rect;
            if (x >= rx && x <= rx + rw && y >= ry && y <= ry + rh) return h;
        }
        return null;
    };

    let raf = 0, tick = null, asleep = false;
    const keeping = new Set(); // who needs the stage drawn in a background tab: rec, live, cast
    /** A new stage size (the recording's quality); the layout is proportional, so pictures simply re-place. */
    S.resize = function (w, h) {
        if (!S.canvas || (S.W === w && S.H === h)) return;
        S.W = S.canvas.width = w;
        S.H = S.canvas.height = h;
        S.tiles.clear();
        lastSig = '';
        Meet.emit('stage-size', { w, h });
    };
    /** The stage at its short side ($short: 720 or 1080) in the scene's shape. */
    S.resizeShort = function (short) {
        const d = S.stageSize(short);
        S.resize(d.w, d.h);
    };
    /** The scene's shape changed (here or by a host): this browser's stage takes it, at the same quality. */
    S.followCanvas = function () {
        if (!S.canvas) return;
        const d = S.stageSize(S.short());
        if (d.w !== S.W || d.h !== S.H) S.resize(d.w, d.h);
    };
    S.mount = function (canvas, w, h) {
        S.canvas = canvas;
        S.W = canvas.width = w;
        S.H = canvas.height = h;
        S.g = canvas.getContext('2d', { alpha: false });
        S.start();
    };
    function halt() {
        if (raf) cancelAnimationFrame(raf);
        raf = 0;
        if (tick) tick.stop();
        tick = null;
    }
    /** The stage is needed in a background tab too, or no longer: it goes back to normal when nobody needs it. */
    S.keepDrawing = function (who, on) {
        if (on === keeping.has(who)) return;
        if (on) keeping.add(who);
        else keeping.delete(who);
        S.start();
    };
    /** Nobody sees this stage (a webinar's audience watches the broadcast): it is not drawn. */
    S.sleep = function (on) {
        asleep = on;
        S.start();
    };
    /** Draw by animation frames, or by a worker timer (keeps going in a background tab: needed while recording). */
    S.start = function () {
        halt();
        if (asleep || !S.canvas) return;
        if (keeping.size) {
            tick = Meet.ticker(30, paced);
        } else {
            const loop = () => {
                paced();
                raf = requestAnimationFrame(loop);
            };
            raf = requestAnimationFrame(loop);
        }
    };
    /**
     * Draws when the last frame's cost allows: on a slow computer the frame
     * rate drops instead of the page freezing (timer ticks would pile up).
     */
    let lastRun = 0, avgCost = 0;
    function paced() {
        const t0 = performance.now();
        const gap = Math.max(1000 / 31, avgCost * 1.8);
        if (t0 - lastRun < gap) return;
        lastRun = t0;
        S.render();
        for (const fn of S.drawn) fn();
        const cost = performance.now() - t0;
        avgCost = avgCost ? avgCost * 0.9 + cost * 0.1 : cost;
        S.fps = Math.round(1000 / Math.max(gap, cost));
    }

    // ------------------------------------------------------------------
    // Scene changes from others
    // ------------------------------------------------------------------

    S.apply = function (scene) {
        const next = Object.assign(S.defaultScene(), scene || {});
        const prevTimer = S.scene.timer;
        if (next.timer && prevTimer && next.timer.until === prevTimer.until) next.timer._rang = prevTimer._rang;
        S.scene = next;
        Meet.music.apply(next.music);
        Meet.applyMedia(next.media);
        S.followCanvas();
        Meet.emit('scene-applied', next);
    };

    // ------------------------------------------------------------------
    // Building blocks for the producer panel
    // ------------------------------------------------------------------

    /** An occasion pack (Studio's R.OCCASIONS) as stage overlays: its frame and falling things stay; the greeting shows ~8 s. */
    S.occasionItems = function (key, opts) {
        opts = opts || {};
        const o = R && R.occasion(key);
        if (!o) return [];
        const t = Meet.stageT();
        const themeId = S.scene.themeId || C.themeId;
        const quiet = o.tone === 'quiet';
        const brand = brandName();
        const out = [];
        const id = () => Meet.uid('o');
        if (opts.frame !== false && o.frame && R.FRAMES[o.frame]) {
            const f = { id: id(), pack: key, type: 'frame', start: t, in: 0, out: 1e6, speed: 1, frame: { key: o.frame }, opacity: 1, fadeIn: 0.8, fadeOut: 0.8 };
            if (o.frameColors) f.frame.colors = o.frameColors.slice();
            out.push(f);
        }
        if (opts.fx !== false && o.fx && Object.keys(o.fx).length) {
            out.push({ id: id(), pack: key, type: 'fx', start: t, in: 0, out: 1e6, speed: 1, fx: Object.assign({}, o.fx), fadeIn: 1, fadeOut: 1 });
        }
        if (opts.greeting !== false) {
            const glen = opts.glen || 8;
            out.push({
                id: id(), pack: key, type: 'text', start: t + 0.3, in: 0, out: glen, speed: 1,
                box: { x: 0.5, y: 0.47, w: 0.66, rot: 0 }, enter: { type: 'none', dur: 0.5 }, exit: { type: 'none', dur: 0.4 },
                text: { variant: 'title', themeId, size: 0.95, label: R.occasionText(o, o.label, null, brand), body: R.occasionText(o, o.head, null, brand) },
                tanim: Object.assign({ inDur: quiet ? 1.6 : 1.1, out: quiet ? 'letters-fade' : 'letters-rise', outDur: 0.6, speed: 1, amount: 1 }, o.tanim || {}),
            });
            const first = (o.stickers || [])[0];
            const sk = first && (typeof first === 'string' ? { key: first } : JSON.parse(JSON.stringify(first)));
            if (sk && R.STICKERS[sk.key]) {
                if (sk.text) sk.text = R.occasionText(o, sk.text, null, brand);
                out.push({
                    id: id(), pack: key, type: 'sticker', start: t + 0.3, in: 0, out: glen, speed: 1, sticker: sk,
                    box: { x: 0.5, y: 0.2, w: 0.13, rot: 0 }, enter: { type: quiet ? 'fade' : 'pop', dur: 0.6 }, exit: { type: 'fade', dur: 0.4 },
                    loop: quiet ? undefined : { type: 'float', speed: 1, amount: 0.6 },
                });
            }
        }
        return out;
    };

    /** Ends overlay items gracefully (their fade-out plays), then they drop off the scene. */
    S.endItems = function (scene, pred) {
        const t = Meet.stageT();
        for (const it of scene.overlays || []) {
            if (!pred(it)) continue;
            const fade = it.type === 'text' || it.type === 'sticker' ? 0.5 : Math.max(0.4, Number(it.fadeOut) || 0.6);
            const end = t + fade;
            if (R.end(it) > end) it.out = (it.in || 0) + (end - it.start) * (it.speed || 1);
        }
    };
    // the themes' fonts (texts drawn before they arrive would keep the fallback's measurements)
    if (R && document.fonts) {
        const wanted = new Set();
        for (const t of C.themes || []) (R.fontsFor ? R.fontsFor(t) : []).forEach((f) => wanted.add(f));
        Promise.all(Array.from(wanted).map((f) => document.fonts.load(f).catch(() => null))).then(() => R.clearInk && R.clearInk());
        document.fonts.ready.then(() => R.clearInk && R.clearInk());
        // a Free plan's mark: its words are in their own font before the first recording starts (drawWatermark)
        if (C.watermark && R.markFontReady) R.markFontReady();
    }

    S.prune = function (scene) {
        const t = Meet.stageT();
        scene.overlays = (scene.overlays || []).filter((it) => R.end(it) > t - 1);
        // the Studio's other scenes keep their own effects (meet-scenes.js)
        for (const s of Array.isArray(scene.scenes) ? scene.scenes : []) if (s && s.st && Array.isArray(s.st.overlays)) s.st.overlays = s.st.overlays.filter((it) => R.end(it) > t - 1);
        for (const k of Object.keys(scene.lower || {})) if (scene.lower[k].end && scene.lower[k].end < t - 1) delete scene.lower[k];
        if (scene.sponsor && R.end(scene.sponsor) < t - 1) delete scene.sponsor;
        // a product or a comment gone from the screen for a minute (meet-products.js, meet-comments.js)
        for (const k of ['product', 'comment']) {
            const it = scene[k];
            const end = it ? Number(it.out) || Number(it.until) || 0 : 0;
            if (it && end && end < t - 60) delete scene[k];
        }
        // a call to action shown once: gone once it has played (meet-cta.js)
        for (const c of Array.isArray(scene.ctas) ? scene.ctas : []) if (c && c.once && (c.once < t - 60 || c.once > t + 5)) delete c.once;
        return scene;
    };
})();
