/*
 * Meetly meeting room (ported from DS AXIS Meet): shared client code for the meeting page (window.Meet).
 *
 *   Meet.C                 the page config (window.MEET, MeetRoomController@show)
 *   Meet.on/off/emit       a tiny event bus between the parts of the page
 *   Meet.api(name, body)   a call to /api/meet/v1/* as this participant
 *   Meet.now()             the server's clock in ms (corrected by every poll)
 *   Meet.stageT()          seconds on the room's stage clock (same for everyone)
 *   Meet.signal(to, kind, data)   WebRTC offers/answers/candidates, batched
 *   Meet.startPolling()    presence, signals, chat, scene and people, about once a second
 *   Meet.pollAlso(fn)      fn() => {...}: more fields for every poll (the whiteboard's cursor)
 *   Meet.pollGap           optional () => ms until the next poll, or 0 for the usual (a webinar's audience)
 *   Meet.told(d)           what is new about the room, its people and what is on, from a poll's answer
 *                          or a webinar's feed (meet-watch)
 *   Meet.headcount()       how many are here (a webinar's audience included)
 *
 * Classic script, no build step. Order on the page: Studio's compositor
 * (studio-core/-render/-fx/-stickers/-decor/-calendar/-occasions), then
 * meet-core, meet-sfx, meet-backgrounds, meet-media, then the connections
 * (meet-rtc: browser to browser, up to 10 people) and meet-engine, then
 * meet-stage, meet-recorder, meet-ui and meet-webinar. A webinar's audience
 * is connected to nobody: meet-watch plays the broadcast the owner's page
 * makes (meet-cast), and meet-engine moves a guest from one to the other, in
 * place, when they come up to the stage or step down.
 *
 *   events 'limit' (limit, meter) on every poll: the countdown in the last 5
 *                          minutes, and (hosts) the webinar time and free
 *                          minutes left: meet-engine shows them
 *          'poll' (data)   every poll's answer while in the room (the stage
 *                          of a webinar: meet-webinar)
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const C = Meet.C = window.MEET || {};

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    Meet.esc = function (v) {
        return String(v === undefined || v === null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    };
    Meet.clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    Meet.sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    Meet.uid = function (prefix) {
        const a = new Uint8Array(9);
        crypto.getRandomValues(a);
        return (prefix || '') + Array.from(a, (b) => b.toString(36).padStart(2, '0')).join('').slice(0, 14);
    };
    Meet.fmt = function (sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
    };
    Meet.initials = function (name) {
        const w = String(name || '?').trim().split(/\s+/).filter(Boolean);
        return ((w[0] || '?').charAt(0) + (w.length > 1 ? w[w.length - 1].charAt(0) : '')).toUpperCase();
    };
    /** A stable colour per person (their avatar and tile). */
    Meet.colorFor = function (id) {
        let h = 0;
        for (const ch of String(id || '')) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
        return 'hsl(' + (h % 360) + ', 55%, 42%)';
    };
    // ------------------------------------------------------------------
    // Phones (2026-12-06: a guest on a phone had no camera, no mic and saw
    // nobody's camera)
    // ------------------------------------------------------------------

    /** A webinar (meet-webinar.js): guests join the audience with just a name and talk only on the stage. */
    Meet.webinar = !!C.webinar;
    /** A guest of a webinar (the owner hosts): no camera or microphone check before joining. */
    Meet.audienceFirst = Meet.webinar && !C.ticket;

    const UA = navigator.userAgent || '';
    Meet.ios = /iPad|iPhone|iPod/.test(UA) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    Meet.android = /Android/i.test(UA);
    Meet.mobile = Meet.ios || Meet.android || /Mobi/i.test(UA);
    /** Video calls work in this browser (camera, microphone, calls): a webinar's audience only watches without them. */
    Meet.canCall = !!(window.RTCPeerConnection && navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
    /**
     * An app's built-in browser (Messenger, Facebook, Instagram, LINE, Viber,
     * TikTok, an Android WebView...): they usually refuse the camera and the
     * microphone, so the page asks to open the link in Chrome or Safari.
     */
    Meet.inApp = /FBAN|FBAV|FB_IAB|FBIOS|FB4A|Messenger|Instagram|Line\/|MicroMessenger|Viber|TikTok|musical_ly|Snapchat|Twitter for|; wv\)/i.test(UA);

    /**
     * iPhone Safari does not draw (or even play) a video that is not in the
     * page, so every <video>/<audio> the meeting uses lives in a hidden
     * corner of the page instead of off-page.
     */
    let pool = null;
    Meet.pool = function (el, keepSound) {
        if (!pool) {
            pool = document.createElement('div');
            pool.id = 'mtMediaPool';
            pool.setAttribute('aria-hidden', 'true');
            pool.style.cssText = 'position:fixed;left:0;top:0;width:2px;height:2px;overflow:hidden;opacity:0.01;pointer-events:none;z-index:-1;';
            (document.body || document.documentElement).appendChild(pool);
        }
        if (el.tagName === 'VIDEO') {
            if (!keepSound) {
                el.muted = true;
                el.setAttribute('muted', '');
            }
            el.playsInline = true;
            el.setAttribute('playsinline', '');
            el.setAttribute('webkit-playsinline', '');
            el.autoplay = true;
            el.style.cssText = 'width:2px;height:2px;';
        } else {
            el.setAttribute('playsinline', '');
            el.autoplay = true;
        }
        if (el.parentNode !== pool) pool.appendChild(el);
        return el;
    };
    /** Drops a pooled element (its stream let go). */
    Meet.unpool = function (el) {
        if (!el) return;
        try {
            el.srcObject = null;
        } catch (e) { /* not a stream */ }
        if (el.parentNode) el.parentNode.removeChild(el);
    };

    /**
     * A toast in the corner (no toastr on Meetly's room page): type success |
     * info | warning | error; the message is text, never HTML.
     */
    let toastBox = null;
    Meet.toast = function (type, message, title) {
        if (!document.body) {
            console.log('[' + type + ']', message);
            return;
        }
        if (!toastBox) {
            toastBox = document.createElement('div');
            toastBox.className = 'mt-toasts';
            toastBox.setAttribute('aria-live', 'polite');
            document.body.appendChild(toastBox);
        }
        const el = document.createElement('div');
        el.className = 'mt-toast mt-toast-' + (['success', 'info', 'warning', 'error'].includes(type) ? type : 'info');
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        const icon = { success: 'bx-check-circle', info: 'bx-info-circle', warning: 'bx-error', error: 'bx-error-circle' }[type] || 'bx-info-circle';
        el.innerHTML = '<i class="bx ' + icon + '"></i><div class="mt-toast-body">' + (title ? '<strong>' + Meet.esc(title) + '</strong>' : '') + '<span>' + Meet.esc(message) + '</span></div><button type="button" class="mt-toast-x" aria-label="Dismiss"><i class="bx bx-x"></i></button>';
        const close = () => {
            el.classList.add('mt-toast-out');
            setTimeout(() => el.remove(), 250);
        };
        el.querySelector('.mt-toast-x').onclick = close;
        toastBox.appendChild(el);
        while (toastBox.children.length > 4) toastBox.firstChild.remove();
        setTimeout(close, type === 'error' || type === 'warning' ? 7000 : 4000);
    };

    // ------------------------------------------------------------------
    // Events
    // ------------------------------------------------------------------

    const handlers = new Map();
    Meet.on = function (name, fn) {
        if (!handlers.has(name)) handlers.set(name, new Set());
        handlers.get(name).add(fn);
        return () => Meet.off(name, fn);
    };
    Meet.off = (name, fn) => handlers.has(name) && handlers.get(name).delete(fn);
    Meet.emit = function (name, ...args) {
        const set = handlers.get(name);
        if (!set) return;
        for (const fn of Array.from(set)) {
            try {
                fn(...args);
            } catch (e) {
                console.error('Meet: a "' + name + '" handler failed', e);
            }
        }
    };

    // ------------------------------------------------------------------
    // Session (who I am in this room) and the API
    // ------------------------------------------------------------------

    /** This page load: a peer that reloads gets the same peerId but a new instance, so the others start fresh with it. */
    Meet.instance = Meet.uid('i');
    Meet.me = { peerId: null, secret: null, role: 'guest', status: 'new', name: '', headline: '' };
    const storeKey = 'meet:' + C.code;

    Meet.saved = function () {
        try {
            return JSON.parse(sessionStorage.getItem(storeKey) || 'null');
        } catch (e) {
            return null;
        }
    };
    Meet.save = function () {
        try {
            sessionStorage.setItem(storeKey, JSON.stringify({ peerId: Meet.me.peerId, secret: Meet.me.secret, name: Meet.me.name, headline: Meet.me.headline }));
        } catch (e) { /* private mode: a reload joins as someone new */ }
    };
    Meet.forget = function () {
        try {
            sessionStorage.removeItem(storeKey);
        } catch (e) { /* nothing kept */ }
    };

    Meet.isHost = () => Meet.me.role === 'host' || Meet.me.role === 'cohost';
    /**
     * May I do this now (settings.guestsUnmute, guestsCamera, guestsHand, guestsReact, guestsRename,
     * guestsPrivate...)? Hosts and co-hosts always; a guest unless the host turned it off. Before I am in
     * (the preview), anything goes.
     */
    Meet.may = (key) => Meet.isHost() || Meet.me.status !== 'in' || (Meet.room.settings || {})[key] !== false;
    /** Why a guest may not, in a few words. */
    Meet.notAllowed = {
        guestsUnmute: 'The host turned microphones off for guests.',
        guestsCamera: 'The host turned cameras off for guests.',
        guestsHand: 'The host turned off raised hands.',
        guestsReact: 'The host turned off reactions.',
        guestsRename: 'The host turned off name changes for guests.',
        guestsPrivate: 'The host turned off private messages between guests. You can still write to the hosts.',
    };

    Meet.api = async function (name, body, method) {
        const url = (C.api || {})[name];
        if (!url) throw new Error('Unknown call: ' + name);
        const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
        if (Meet.me.peerId) {
            headers['X-Meet-Peer'] = Meet.me.peerId;
            headers['X-Meet-Secret'] = Meet.me.secret;
        }
        const t0 = Date.now();
        const res = await fetch(url, { method: method || 'POST', headers, body: method === 'GET' ? undefined : JSON.stringify(body || {}), credentials: 'same-origin', cache: 'no-store' });
        const t1 = Date.now();
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (!res.ok || !data || data.success === false) {
            const err = new Error((data && data.message) || ('The server answered ' + res.status + '.'));
            err.status = res.status;
            err.data = data;
            throw err;
        }
        if (data.data && typeof data.data.now === 'number') clockSample(data.data.now, t0, t1);
        return data.data || {};
    };

    // ------------------------------------------------------------------
    // Clock: the server's time, so every browser agrees on the stage clock
    // ------------------------------------------------------------------

    let offset = 0, bestRtt = Infinity, samples = 0;
    function clockSample(serverMs, t0, t1) {
        const rtt = t1 - t0;
        // keep the sample with the shortest round trip; let it age so a drift is followed
        bestRtt = Math.min(bestRtt * 1.02 + 2, 1e9);
        if (rtt <= bestRtt || samples < 3) {
            bestRtt = Math.min(bestRtt, rtt);
            const est = serverMs + rtt / 2 - t1;
            offset = samples ? offset * 0.6 + est * 0.4 : est;
            samples++;
        }
    }
    Meet.now = () => Date.now() + offset;
    Meet.epochMs = 0;
    Meet.stageT = () => (Meet.epochMs ? Math.max(0, (Meet.now() - Meet.epochMs) / 1000) : performance.now() / 1000);

    // ------------------------------------------------------------------
    // Signals (batched, so a burst of ICE candidates is one request)
    // ------------------------------------------------------------------

    let outbox = [], flushTimer = null;
    Meet.fastUntil = 0;
    Meet.signal = function (to, kind, data) {
        outbox.push({ to: to || null, kind, data: Object.assign({ n: Meet.instance }, data) });
        Meet.fastUntil = Date.now() + 6000;
        if (!flushTimer) flushTimer = setTimeout(flush, 40);
    };
    async function flush() {
        flushTimer = null;
        if (!outbox.length) return;
        const batch = outbox.splice(0, 50);
        try {
            await Meet.api('signal', { signals: batch });
        } catch (e) {
            if (!e.status || e.status >= 500 || e.status === 429) {
                outbox = batch.concat(outbox); // try again shortly
                await Meet.sleep(800);
            } else {
                console.warn('Meet: signals refused', e.message);
            }
        }
        if (outbox.length) flushTimer = setTimeout(flush, 30);
    }

    // ------------------------------------------------------------------
    // Polling
    // ------------------------------------------------------------------

    const cursor = { sig: 0, chat: 0, sv: 0 };
    let meta = {}, metaDirty = false, polling = false, fails = 0, pollNow = null;
    Meet.meta = () => meta;
    Meet.setMeta = function (patch) {
        meta = Object.assign({}, meta, patch, { inst: Meet.instance });
        metaDirty = true;
        Meet.emit('meta', meta);
    };
    Meet.people = new Map(); // peerId -> participant (from the last poll)
    Meet.waiting = [];
    Meet.room = { title: C.title, settings: C.settings || {}, locked: false, status: 'live' };
    Meet.recordingOn = false;
    Meet.onAir = null; // live on other platforms: {since, on: [names]}

    Meet.pollSoon = function () {
        if (pollNow) pollNow();
    };
    const also = [];
    Meet.pollAlso = (fn) => also.push(fn);
    /** A webinar's audience is not in Meet.people: how many watch (from the poll, or the feed). */
    Meet.watchers = 0;
    Meet.headcount = () => Math.max(1, Meet.people.size + Meet.watchers);

    Meet.startPolling = function () {
        if (polling) return;
        polling = true;
        (async function loop() {
            while (polling) {
                const started = Date.now();
                try {
                    const body = { sig: cursor.sig, chat: cursor.chat, sv: cursor.sv };
                    // other parts add their own cursors (the whiteboard's wb: meet-board.js)
                    for (const fn of also) Object.assign(body, fn());
                    if (metaDirty) {
                        body.meta = meta;
                        metaDirty = false;
                    }
                    const d = await Meet.api('poll', body);
                    if (fails >= 3) Meet.emit('online');
                    fails = 0;
                    handlePoll(d);
                } catch (e) {
                    fails++;
                    metaDirty = true;
                    if (e.status === 401 || e.status === 404 || e.status === 410) {
                        Meet.emit('status', 'gone', e.message);
                        polling = false;
                        break;
                    }
                    if (fails === 3) Meet.emit('offline', e.message);
                }
                if (!polling) break;
                const waiting = Meet.me.status === 'waiting';
                let gap = waiting ? (Meet.webinar ? 6000 + Math.random() * 2000 : 2000) : Date.now() < Meet.fastUntil ? 350 : document.hidden ? 1600 : 1000;
                if (!waiting && Meet.pollGap) gap = Meet.pollGap() || gap;
                if (fails) gap = Math.min(10000, 1000 * Math.pow(1.6, fails));
                const wait = Math.max(60, gap - (Date.now() - started));
                await new Promise((resolve) => {
                    const t = setTimeout(resolve, wait);
                    pollNow = () => {
                        clearTimeout(t);
                        pollNow = null;
                        resolve();
                    };
                });
                pollNow = null;
            }
        })();
    };
    Meet.stopPolling = () => (polling = false);

    Meet.endMessage = null;
    function handlePoll(d) {
        const before = Meet.me.status;
        // a webinar's audience is some seconds behind: it sees the rest first (meet-watch)
        if (d.status === 'ended' && before === 'in' && Meet.playOut && Meet.playOut(() => handlePoll(d))) return;
        if (d.message && (d.status === 'ended' || d.status === 'left')) Meet.endMessage = d.message;
        if (d.status && d.status !== before) {
            Meet.me.status = d.status;
            if (d.role) Meet.me.role = d.role;
            Meet.emit('status', d.status, before);
        }
        if (d.status !== 'in') return;
        if (d.role && d.role !== Meet.me.role) {
            Meet.me.role = d.role;
            Meet.emit('role', d.role);
        }
        if (d.epochMs && d.epochMs !== Meet.epochMs) {
            Meet.epochMs = d.epochMs;
            Meet.emit('epoch', d.epochMs);
        }
        told(d);
        // the stage's "Made with Meetly" mark: a webinar on webinar time has none (meet-stage.js)
        if (typeof d.mark === 'boolean') C.watermark = d.mark;
        Meet.emit('limit', d.limit || null, d.meter || null);
        if (Array.isArray(d.waiting)) {
            const changed = JSON.stringify(d.waiting.map((w) => w.peerId)) !== JSON.stringify(Meet.waiting.map((w) => w.peerId));
            Meet.waiting = d.waiting;
            if (changed) Meet.emit('waiting', d.waiting);
        }
        if (typeof d.sig === 'number') cursor.sig = Math.max(cursor.sig, d.sig); // the audience skips what the stage told each other
        if (Array.isArray(d.signals)) {
            for (const s of d.signals) {
                cursor.sig = Math.max(cursor.sig, s.id);
                Meet.emit('signal', s);
            }
            if (d.signals.length) Meet.fastUntil = Date.now() + 5000;
        }
        if (Array.isArray(d.chat)) {
            for (const m of d.chat) {
                cursor.chat = Math.max(cursor.chat, m.id);
                Meet.emit('chat', m, 'server');
            }
        }
        if (typeof d.sceneVersion === 'number') {
            if (d.scene && d.sceneVersion > cursor.sv) {
                cursor.sv = d.sceneVersion;
                Meet.emit('scene', d.scene, d.sceneVersion, 'server');
            } else {
                cursor.sv = Math.max(cursor.sv, d.sceneVersion);
            }
        }
        Meet.emit('poll', d);
    }
    /** What is new about the room, who is here and what is on. Only what d carries changes. */
    function told(d) {
        if (d.audience && typeof d.audience.count === 'number') Meet.watchers = d.audience.count;
        if (d.room) {
            const was = Meet.room;
            Meet.room = Object.assign({}, was, d.room);
            Meet.emit('room', Meet.room, was);
        }
        if (typeof d.recording === 'boolean' && d.recording !== Meet.recordingOn) {
            Meet.recordingOn = d.recording;
            Meet.emit('recording', d.recording);
        }
        if ('live' in d && JSON.stringify(d.live || null) !== JSON.stringify(Meet.onAir)) {
            Meet.onAir = d.live || null;
            Meet.emit('on-air', Meet.onAir);
        }
        if (Array.isArray(d.participants)) {
            const next = new Map();
            for (const p of d.participants) next.set(p.peerId, p);
            // renamed (by me on another page load, or by a host): my own name follows the server
            const mine = next.get(Meet.me.peerId);
            if (mine && (mine.name !== Meet.me.name || (mine.headline || '') !== (Meet.me.headline || ''))) {
                Meet.me.name = mine.name;
                Meet.me.headline = mine.headline || '';
                Meet.save();
                Meet.emit('me-renamed', Meet.me);
            }
            const prev = Meet.people;
            Meet.people = next;
            Meet.emit('people', next, prev);
        }
    }
    Meet.told = told;
    /** The scene version this page has applied (data channels can bring a newer one before the server does). */
    Meet.sceneVersion = () => cursor.sv;
    Meet.bumpSceneVersion = (v) => (cursor.sv = Math.max(cursor.sv, v || 0));
    /** The next poll brings the whole scene again (coming up from a webinar's audience). */
    Meet.sceneAgain = () => (cursor.sv = 0);
    Meet.seed = function (d) {
        if (d.epochMs) Meet.epochMs = d.epochMs;
        if (d.sceneVersion) cursor.sv = d.sceneVersion;
    };

    // ------------------------------------------------------------------
    // Dropdowns and dialogs. DS AXIS's page had Bootstrap; Meetly's room has
    // no Bootstrap, so the few calls the room makes are answered here:
    // bootstrap.Dropdown/Modal.getOrCreateInstance(el).toggle|show|hide(),
    // [data-bs-toggle="dropdown"] (data-bs-auto-close="outside" keeps it open
    // while clicking inside), [data-bs-dismiss="modal"], Esc and outside
    // clicks.
    //
    // A menu never hangs off its button: it opens as a window of its choices
    // in the middle of the screen over the dimmed room, a sheet from the bottom
    // on a phone (.is-sheet in meet.css), titled with its button's name. It is
    // shown in the page's top layer (a popover), so no panel, stacking or full
    // screen hides it, while staying where it is in the page for the clicks the
    // room listens to. Meet.sheet(menu, on) does the same for a menu the room
    // opens itself (a picture's menu on the stage).
    // ------------------------------------------------------------------

    const openMenus = new Set();
    function menuOf(btn) {
        const box = btn.closest('.dropdown, .dropup, .btn-group') || btn.parentElement;
        return box ? box.querySelector(':scope > .dropdown-menu') : null;
    }
    function sheet(menu, on, btn) {
        if (!menu) return;
        const top = typeof menu.showPopover === 'function';
        if (on) {
            const name = btn ? (btn.getAttribute('aria-label') || btn.getAttribute('title') || '').trim() : '';
            if (name && !menu.querySelector(':scope > .dropdown-header')) menu.setAttribute('data-sheet-title', name);
            else menu.removeAttribute('data-sheet-title');
            ['position', 'left', 'top', 'right', 'bottom'].forEach((p) => menu.style.removeProperty(p));
            menu.classList.add('is-sheet', 'show');
            if (top) {
                if (!menu.hasAttribute('popover')) menu.setAttribute('popover', 'manual');
                if (!menu.matches(':popover-open')) menu.showPopover();
            }
        } else {
            menu.classList.remove('show');
            if (top && menu.matches(':popover-open')) menu.hidePopover();
        }
    }
    Meet.sheet = sheet;
    /** A click on the dimmed room around an open menu (its backdrop counts as the menu itself). */
    function besideSheet(menu, e) {
        if (e.target !== menu || !menu.classList.contains('is-sheet')) return false;
        const r = menu.getBoundingClientRect();
        return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
    }
    Meet.besideSheet = besideSheet;
    function closeMenu(menu) {
        if (!menu) return;
        sheet(menu, false);
        openMenus.delete(menu);
        const box = menu.parentElement;
        if (box) {
            box.classList.remove('show');
            const btn = box.querySelector('[aria-expanded]');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        }
    }
    const Dropdown = {
        getOrCreateInstance(btn) {
            return {
                show() {
                    const menu = menuOf(btn);
                    if (!menu) return;
                    for (const m of Array.from(openMenus)) if (m !== menu) closeMenu(m);
                    sheet(menu, true, btn);
                    openMenus.add(menu);
                    btn.setAttribute('aria-expanded', 'true');
                    if (menu.parentElement) menu.parentElement.classList.add('show');
                },
                hide() {
                    closeMenu(menuOf(btn));
                },
                toggle() {
                    const menu = menuOf(btn);
                    if (menu && menu.classList.contains('show')) this.hide();
                    else this.show();
                },
            };
        },
    };
    let backdrop = null;
    const Modal = {
        getOrCreateInstance(el) {
            return {
                show() {
                    if (!backdrop) {
                        backdrop = document.createElement('div');
                        backdrop.className = 'modal-backdrop';
                        document.body.appendChild(backdrop);
                    }
                    backdrop.classList.add('show');
                    el.style.display = 'flex';
                    el.classList.add('show');
                    el.removeAttribute('aria-hidden');
                    el.setAttribute('aria-modal', 'true');
                    document.body.classList.add('modal-open');
                    const first = el.querySelector('input, select, textarea, button');
                    if (first) setTimeout(() => first.focus(), 50);
                },
                hide() {
                    el.classList.remove('show');
                    el.style.display = 'none';
                    el.setAttribute('aria-hidden', 'true');
                    el.removeAttribute('aria-modal');
                    if (backdrop) backdrop.classList.remove('show');
                    document.body.classList.remove('modal-open');
                },
            };
        },
    };
    if (!window.bootstrap) window.bootstrap = { Dropdown, Modal };

    document.addEventListener('click', (e) => {
        const t = e.target;
        const toggle = t.closest && t.closest('[data-bs-toggle="dropdown"]');
        if (toggle) {
            e.preventDefault();
            Dropdown.getOrCreateInstance(toggle).toggle();
            return;
        }
        const dismiss = t.closest && t.closest('[data-bs-dismiss="modal"]');
        if (dismiss) {
            const m = dismiss.closest('.modal');
            if (m) Modal.getOrCreateInstance(m).hide();
            return;
        }
        if (t.classList && t.classList.contains('modal') && t.classList.contains('show')) {
            Modal.getOrCreateInstance(t).hide(); // a click beside the dialog
            return;
        }
        for (const menu of Array.from(openMenus)) {
            const box = menu.parentElement;
            const btn = box && box.querySelector('[data-bs-toggle="dropdown"]');
            const outsideOnly = btn && btn.getAttribute('data-bs-auto-close') === 'outside';
            if (besideSheet(menu, e)) {
                closeMenu(menu);
                continue;
            }
            if (menu.contains(t)) {
                if (!outsideOnly && t.closest('.dropdown-item, button, a')) closeMenu(menu);
                continue;
            }
            if (box && box.contains(t)) continue;
            closeMenu(menu);
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        for (const menu of Array.from(openMenus)) closeMenu(menu);
        document.querySelectorAll('.modal.show').forEach((m) => Modal.getOrCreateInstance(m).hide());
    });

    /**
     * The room's own dialog instead of the browser's confirm(), prompt() and
     * alert(). Resolves when it closes:
     *
     *   await Meet.ask({title, body, ok: 'End meeting', danger: true})   true | false
     *   await Meet.ask({title, input: {value, label, readonly}})          the text | null
     *   await Meet.ask({title, select: {options: [[value, label]], value}}) the value | null
     *   await Meet.ask({title, choices: [{value, label, cls}]})            the value | null
     *
     * body: plain text (a blank line starts a paragraph); cancel: false hides
     * the Cancel button (a notice: one button). Esc, the X and a click beside
     * the dialog count as Cancel. check: {label, checked, hint} adds a tick box
     * under the body; when the dialog closes its state is written back to
     * check.checked. Meet.asking() is true while a question is open. A
     * question asked while the last one is still closing (its fade) opens
     * once it has closed (Bootstrap ignores show() during a transition).
     */
    let askEl = null, askDone = null, askHiding = false;
    function askDialog() {
        if (askEl) return askEl;
        askEl = document.createElement('div');
        askEl.className = 'modal fade mt-ask';
        askEl.id = 'mtAsk';
        askEl.tabIndex = -1;
        askEl.setAttribute('aria-hidden', 'true');
        askEl.setAttribute('aria-labelledby', 'mtAskTitle');
        askEl.setAttribute('role', 'dialog');
        askEl.innerHTML = '<div class="modal-dialog modal-dialog-centered"><form class="modal-content mt-modal" autocomplete="off" novalidate>'
            + '<div class="modal-header"><h5 class="modal-title" id="mtAskTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body"></div><div class="modal-footer"></div></form></div>';
        document.body.appendChild(askEl);
        askEl.addEventListener('hide.bs.modal', () => (askHiding = true));
        askEl.addEventListener('hidden.bs.modal', () => (askHiding = false));
        const form = askEl.querySelector('form');
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const btn = e.submitter && e.submitter.dataset.askValue !== undefined ? e.submitter : form.querySelector('[data-ask-ok]');
            finishAsk(btn ? btn.dataset.askValue : null);
        });
        form.addEventListener('click', (e) => {
            const b = e.target.closest('button[type="button"][data-ask-value]');
            if (b) finishAsk(b.dataset.askValue);
        });
        // closed another way (Esc, the X, a click beside it): Cancel
        new MutationObserver(() => {
            if (!askEl.classList.contains('show') && askDone) finishAsk(null);
        }).observe(askEl, { attributes: true, attributeFilter: ['class'] });
        return askEl;
    }
    function finishAsk(value) {
        const done = askDone;
        askDone = null;
        if (askEl.classList.contains('show')) Modal.getOrCreateInstance(askEl).hide();
        if (done) done(value);
    }
    Meet.ask = function (o) {
        o = o || {};
        const el = askDialog();
        if (askDone) finishAsk(null); // one question at a time: the earlier one counts as Cancel
        const esc = Meet.esc;
        const field = o.input || o.select;
        el.querySelector('.modal-title').textContent = o.title || 'Are you sure?';
        let body = String(o.body || '').split(/\n{2,}/).filter((p) => p.trim()).map((p) => '<p class="mt-ask-text">' + esc(p).replace(/\n/g, '<br>') + '</p>').join('');
        if (o.input) {
            body += (o.input.label ? '<label class="form-label" for="mtAskField">' + esc(o.input.label) + '</label>' : '')
                + '<input class="form-control" id="mtAskField" value="' + esc(o.input.value || '') + '"' + (o.input.readonly ? ' readonly' : '') + (o.input.placeholder ? ' placeholder="' + esc(o.input.placeholder) + '"' : '') + ' maxlength="' + (o.input.maxlength || 200) + '">';
        } else if (o.select) {
            body += (o.select.label ? '<label class="form-label" for="mtAskField">' + esc(o.select.label) + '</label>' : '')
                + '<select class="form-select" id="mtAskField">' + o.select.options.map(([v, l]) => '<option value="' + esc(v) + '"' + (String(v) === String(o.select.value) ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select>';
        }
        if (o.check) {
            body += '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="mtAskCheck"' + (o.check.checked ? ' checked' : '') + '>'
                + '<label class="form-check-label" for="mtAskCheck">' + esc(o.check.label || '')
                + (o.check.hint ? '<span class="small text-secondary" style="display: block; margin-top: 2px;">' + esc(o.check.hint) + '</span>' : '') + '</label></div>';
        }
        el.querySelector('.modal-body').innerHTML = body;
        el.querySelector('.modal-body').hidden = !body;
        const cancel = o.cancel === false ? '' : '<button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">' + esc(o.cancel || 'Cancel') + '</button>';
        const choices = o.choices || [{ value: '1', label: o.ok || 'OK', cls: o.danger ? 'btn-danger' : 'btn-primary' }];
        el.querySelector('.modal-footer').innerHTML = cancel + choices.map((c, i) => '<button type="' + (i === choices.length - 1 ? 'submit' : 'button') + '" class="btn ' + esc(c.cls || 'btn-outline-light') + '" data-ask-value="' + esc(c.value) + '"' + (i === choices.length - 1 ? ' data-ask-ok' : '') + '>' + esc(c.label) + '</button>').join('');
        const open = () => {
            Modal.getOrCreateInstance(el).show();
            setTimeout(() => {
                const f = el.querySelector('#mtAskField');
                if (f) {
                    f.focus();
                    if (f.select && o.input) f.select();
                } else {
                    const okBtn = el.querySelector(o.danger ? '[data-bs-dismiss="modal"].btn' : '[data-ask-ok]') || el.querySelector('[data-ask-ok]');
                    if (okBtn) okBtn.focus();
                }
            }, 80);
        };
        if (askHiding) el.addEventListener('hidden.bs.modal', open, { once: true });
        else open();
        return new Promise((resolve) => {
            askDone = (value) => {
                if (o.check) {
                    const box = el.querySelector('#mtAskCheck');
                    o.check.checked = !!(box && box.checked);
                }
                if (value === null || value === undefined) return resolve(field || o.choices ? null : false);
                if (field) {
                    const f = el.querySelector('#mtAskField');
                    return resolve(f ? f.value : null);
                }
                resolve(o.choices ? value : true);
            };
        });
    };
    Meet.asking = () => !!askDone;

    // ------------------------------------------------------------------
    // A timer that keeps running in a background tab (a Worker's timers are
    // not slowed down like the page's): the stage keeps drawing, so a
    // recording does not freeze while the host is in another window.
    // ------------------------------------------------------------------

    Meet.ticker = function (fps, fn) {
        let worker = null;
        try {
            const src = 'let t=null;onmessage=(e)=>{clearInterval(t);if(e.data>0)t=setInterval(()=>postMessage(0),e.data);};';
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = () => fn();
            worker.postMessage(Math.round(1000 / fps));
        } catch (e) {
            const t = setInterval(fn, Math.round(1000 / fps));
            return { stop: () => clearInterval(t) };
        }
        return { stop: () => { worker.postMessage(0); worker.terminate(); } };
    };
})();
