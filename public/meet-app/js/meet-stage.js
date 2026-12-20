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
 *          sponsors, sponsorSet, sponsor: the sponsors' logos and the one on screen (meet-sponsors.js),
 *          ctas: calls to action (subscribe, like, comment, follow...) and when they show (meet-cta.js)}
 *
 * Meetly: the fallback look is Meetly's (violet #6E5BFF, coral #FF5C4D, ink
 * #0F1024, Plus Jakarta Sans); a Free plan's recording carries a small
 * "Made with Meetly" mark (C.watermark, drawn while this browser records);
 * a large room shows at most C.livekit.maxTiles cameras (the speaker, the
 * spotlight and me first), the rest stay in the people list.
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
    };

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
            id: 0, colors: { primary: '#6E5BFF', accent: '#FF5C4D', text: '#ffffff', card: '#ffffff', cardText: '#0F1024', label: '#FF5C4D', labelText: '#ffffff', stroke: '#0F1024' },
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
        return { primary: c.primary || '#6E5BFF', accent: c.accent || '#FF5C4D', name: (C.brand && C.brand.name) || '', logo: brandLogo && brandLogo.complete && brandLogo.naturalWidth ? brandLogo : null };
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
     * opts.all: also the people taken off the stage and those a large room leaves out
     * (a Studio source can show any one person: meet-scenes.js).
     */
    S.sources = function (opts) {
        const all = !!(opts && opts.all);
        const out = [];
        const sc = S.scene;
        const hidden = new Set(all ? [] : sc.hidden || []);
        const me = Meet.me.peerId;
        // the whiteboard (meet-board.js) comes first among the screens, so the auto layout makes it the big picture
        const board = Meet.boardSource ? Meet.boardSource() : null;
        if (board && !hidden.has(board.key)) out.push(board);
        const people = Array.from(Meet.people.values()).sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
        if (me && !Meet.people.has(me) && Meet.me.status === 'in') people.unshift({ peerId: me, name: Meet.me.name, headline: Meet.me.headline, role: Meet.me.role, meta: Meet.meta() });
        for (const p of people) {
            if (Meet.isOffStage && Meet.isOffStage(p)) continue; // a webinar's audience (meet-webinar.js)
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
        if (!all) capTiles(out);
        for (const m of sc.media || []) {
            const key = 'media:' + m.id;
            if (hidden.has(key) || m.onStage === false) continue;
            const e = Meet.mediaEls.get(m.id);
            out.push({ key, kind: 'media', name: m.name || 'Media', el: e && ready(e.el) ? e.el : null });
        }
        return out;
    };

    /**
     * A large room: at most maxTiles cameras on the stage. Kept first: the
     * spotlight, me, whoever is talking (or talked last), raised hands, then
     * the earliest to join. The others drop off the stage (their video is not
     * even downloaded: meet-livekit.js pauses what is not drawn).
     */
    const recentSpeakers = new Map();
    function capTiles(out) {
        const max = (C.livekit && C.livekit.maxTiles) || 0;
        if (!max) return;
        const cams = out.filter((s) => s.kind === 'cam');
        if (cams.length <= max) return;
        const now = Date.now();
        for (const k of Meet.levels.speaking) recentSpeakers.set(k === 'me' ? Meet.me.peerId : k, now);
        const sp = S.scene.spotlight;
        const rank = (s) => (s.key === sp ? 1e13 : 0) + (s.self ? 1e12 : 0) + (recentSpeakers.get(s.key) || 0) + (s.hand ? 1e11 : 0) + (s.el ? 1e9 : 0);
        const keep = new Set(cams.slice().sort((a, b) => rank(b) - rank(a)).slice(0, max).map((s) => s.key));
        for (let i = out.length - 1; i >= 0; i--) if (out[i].kind === 'cam' && !keep.has(out[i].key)) out.splice(i, 1);
        S.offStage = cams.length - keep.size;
    }
    S.offStage = 0;

    // ------------------------------------------------------------------
    // Layouts: target rectangles (px) for each visible source
    // ------------------------------------------------------------------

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
        const m = Math.round(H * 0.035), gap = Math.round(H * 0.018);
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
            gridRects(all.length, m, m, W - 2 * m, AH, gap, 16 / 9).forEach((r, i) => rects.set(all[i].key, r));
        } else if (mode === 'side') {
            const n = cams.length, w = (W - 2 * m - gap * (n - 1)) / n;
            cams.forEach((c, i) => rects.set(c.key, [m + i * (w + gap), m, w, AH]));
            shows.forEach((s) => rects.set(s.key, null));
        } else if (mode === 'solo' || mode === 'speaker') {
            const fk = focusKey(cams) || (shows[0] && shows[0].key);
            const others = cams.concat(shows).filter((s) => s.key !== fk);
            if (mode === 'solo' || !others.length) {
                rects.set(fk, [0, 0, W, H - top]);
                others.forEach((o) => rects.set(o.key, null));
            } else {
                const stripH = Math.min(H * 0.2, (W - 2 * m) / Math.max(others.length, 4) * 9 / 16);
                rects.set(fk, [m, m, W - 2 * m, AH - stripH - gap]);
                gridRects(others.length, m, m + AH - stripH, W - 2 * m, stripH, gap, 16 / 9).forEach((r, i) => rects.set(others[i].key, r));
            }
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
            const bw = W * 0.22, bh = bw * 9 / 16;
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
     * One picture of a person, a screen or a video. opts (a Studio source,
     * meet-scenes.js): {fit: cover|contain, crop: [l, t, r, b], rad: corner
     * radius as a share of the short side, names: false (no name tag),
     * circle: true (a camera in a round mask: its name under it, in the middle)}.
     */
    function drawTile(g, src, r, alpha, now, opts) {
        opts = opts || {};
        const [x, y, w, h] = r;
        const W = S.W;
        const rad = Math.round(Math.min(w, h) * (opts.rad !== undefined ? opts.rad : src.phone ? 0.09 : 0.045));
        const round = !!opts.circle;
        const outline = () => {
            if (!round) return rr(g, x, y, w, h, rad);
            g.beginPath();
            g.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, TAU); // a circle: the picture is square (round while it glides there)
            g.closePath();
        };
        const c = S.theme().colors || {};
        const speaking = src.kind === 'cam' && Meet.levels.speaking.has(src.self ? 'me' : src.key) && src.mic;
        g.save();
        g.globalAlpha *= alpha;
        // shadow under the tile
        g.save();
        g.shadowColor = 'rgba(0,0,0,.35)';
        g.shadowBlur = Math.round(W / 90);
        g.shadowOffsetY = Math.round(W / 400);
        outline();
        g.fillStyle = '#1c2230';
        g.fill();
        g.restore();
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
            gr.addColorStop(0, '#232a3a');
            gr.addColorStop(1, '#161b26');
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
        if (speaking && src.el) {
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

    /** The banner, across the bottom, or in box ([x, y, w, h] px: a Studio "Banner" source). */
    function drawBanner(g, t, box) {
        const b = S.scene.banner;
        if (!b || !b.text) return;
        const th = S.theme(), c = th.colors || {};
        const x0 = box ? box[0] : 0, W = box ? box[2] : S.W;
        const bh = box ? box[3] : S.H * 0.075, y = box ? box[1] : S.H - bh;
        const k = clamp((t - (b.start || 0)) / 0.5, 0, 1);
        g.save();
        g.globalAlpha *= k;
        if (box) {
            g.beginPath();
            g.rect(x0, y, W, bh);
            g.clip();
        }
        g.translate(0, (1 - ease(k)) * bh);
        g.fillStyle = c.primary || '#6E5BFF';
        g.fillRect(x0, y, W, bh);
        g.fillStyle = c.accent || '#FF5C4D';
        g.fillRect(x0, y, W, Math.max(2, bh * 0.06));
        g.font = font(700, bh * 0.42, th.headingFont);
        g.fillStyle = c.text || '#ffffff';
        g.textBaseline = 'middle';
        if (b.mode === 'ticker') {
            const text = b.text + '     •     ';
            const tw = g.measureText(text).width;
            const speed = S.W * 0.07;
            let x = x0 - (((t - (b.start || 0)) * speed) % tw);
            g.save();
            g.beginPath();
            g.rect(x0, y, W, bh);
            g.clip();
            g.textAlign = 'left';
            for (; x < x0 + W; x += tw) g.fillText(text, x, y + bh * 0.55);
            g.restore();
        } else {
            g.textAlign = 'center';
            g.fillText(b.text, x0 + W / 2, y + bh * 0.55, W * 0.92);
        }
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
     * "Made with Meetly" (Free plan), bottom right, while this browser
     * records: the saved video carries it; the live stage does not.
     */
    function drawWatermark(g) {
        if (!C.watermark || !Meet.recorder || (Meet.recorder.state !== 'recording' && Meet.recorder.state !== 'paused' && Meet.recorder.state !== 'starting')) return;
        const W = S.W, H = S.H;
        const px = H * 0.024, m = H * 0.03;
        const label = 'Made with Meetly';
        g.save();
        g.font = font(700, px, 'Plus Jakarta Sans');
        const tw = g.measureText(label).width;
        const ic = px * 1.35, pad = px * 0.55;
        const bw = pad + ic + px * 0.5 + tw + pad * 1.2, bh = ic + pad * 1.1;
        const x = W - m - bw, y = H - m - bh - (S.scene.banner ? H * 0.075 : 0);
        g.globalAlpha = 0.88;
        g.fillStyle = 'rgba(15,16,36,.72)';
        rr(g, x, y, bw, bh, bh / 2);
        g.fill();
        // the mark: a violet squircle with an "m" and a coral dot
        const ix = x + pad, iy = y + (bh - ic) / 2;
        const gr = g.createLinearGradient(ix, iy, ix + ic, iy + ic);
        gr.addColorStop(0, '#8B78FF');
        gr.addColorStop(1, '#5B45F2');
        g.fillStyle = gr;
        rr(g, ix, iy, ic, ic, ic * 0.28);
        g.fill();
        g.strokeStyle = '#ffffff';
        g.lineWidth = ic * 0.1;
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(ix + ic * 0.26, iy + ic * 0.7);
        g.lineTo(ix + ic * 0.26, iy + ic * 0.5);
        g.arc(ix + ic * 0.38, iy + ic * 0.5, ic * 0.12, Math.PI, 0);
        g.lineTo(ix + ic * 0.5, iy + ic * 0.7);
        g.moveTo(ix + ic * 0.5, iy + ic * 0.5);
        g.arc(ix + ic * 0.62, iy + ic * 0.5, ic * 0.12, Math.PI, 0);
        g.lineTo(ix + ic * 0.74, iy + ic * 0.7);
        g.stroke();
        g.fillStyle = '#FF5C4D';
        g.beginPath();
        g.arc(ix + ic * 0.76, iy + ic * 0.24, ic * 0.1, 0, TAU);
        g.fill();
        g.fillStyle = '#ffffff';
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(label, ix + ic + px * 0.5, y + bh / 2 + px * 0.04);
        g.restore();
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
            g.fillStyle = warn ? '#1b1f2e' : 'rgba(255,255,255,.85)';
            g.fillText(label, x + px * 0.7, y + bh / 2 + px * 0.04);
        }
        g.font = font(800, px, th.headingFont);
        g.fillStyle = warn ? '#1b1f2e' : '#ffffff';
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
            for (const line of wrap(g, title, font(800, H * 0.095, th.headingFont), left ? W * (d === 'split' ? 0.44 : 0.78) : W * 0.82, 2)) lines.push({ text: line, f: font(800, H * 0.095, th.headingFont), col: light ? '#0f1024' : '#ffffff', h: H * 0.11, glow: d === 'neon' ? c.accent || '#FF5C4D' : null });
            if (sub) lines.push({ text: sub, f: font(500, H * 0.036, th.bodyFont), col: light ? 'rgba(15,16,36,.72)' : 'rgba(255,255,255,.82)', h: H * 0.07, gap: H * 0.02 });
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
            g.fillStyle = lightText ? 'rgba(15,16,36,.6)' : 'rgba(255,255,255,.72)';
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
        const primary = c.primary || '#6E5BFF', accent = c.accent || '#FF5C4D', ink = c.stroke || '#111827';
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
        drawLogo(g);
        drawReactions(g, now);
        drawWatermark(g);
        g.restore();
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
    }

    S.prune = function (scene) {
        const t = Meet.stageT();
        scene.overlays = (scene.overlays || []).filter((it) => R.end(it) > t - 1);
        // the Studio's other scenes keep their own effects (meet-scenes.js)
        for (const s of Array.isArray(scene.scenes) ? scene.scenes : []) if (s && s.st && Array.isArray(s.st.overlays)) s.st.overlays = s.st.overlays.filter((it) => R.end(it) > t - 1);
        for (const k of Object.keys(scene.lower || {})) if (scene.lower[k].end && scene.lower[k].end < t - 1) delete scene.lower[k];
        if (scene.sponsor && R.end(scene.sponsor) < t - 1) delete scene.sponsor;
        // a call to action shown once: gone once it has played (meet-cta.js)
        for (const c of Array.isArray(scene.ctas) ? scene.ctas : []) if (c && c.once && (c.once < t - 60 || c.once > t + 5)) delete c.once;
        return scene;
    };
})();
