/*
 * Meetly meeting room: controlling someone else's screen, with their say-so (Meet.remote).
 *
 * Anyone looking at another person's shared screen can ask to use it:
 * Control beside Expand on the picture, or Ask to control in its expanded
 * view. The person sharing decides, and can take it back at any time.
 *
 * A web page cannot move the mouse or press keys, so the shared computer
 * needs LemonJuice Remote Control (resources/remote), a small Windows app
 * that runs while its window is open (C.remote.download). The sharer's page
 * reaches it on ws://127.0.0.1:47831-47835 (the app lets only LemonJuice
 * pages in), and the app asks the person at that computer to Allow every
 * time: the page alone can never start it. When the app is open already the
 * question goes straight to it; otherwise the page asks first, then shows
 * how to get the app and carries on by itself once it is open.
 *
 * The one in control sees the screen in the expanded view (meet-expand.js);
 * their pointer, clicks, wheel and keys go over the data channel to the
 * sharer's page, which hands them to the app. The sharer moving their own
 * mouse or typing pauses them (the app watches); Stop (the bar on the
 * sharer's page, the app's bar on the shared screen, or the one in control),
 * closing the app, the share ending or either of them leaving ends it.
 *
 * Only a whole screen shared from a Windows computer, between people on
 * direct connections (a meeting, a webinar's stage; not its audience). Hosts
 * and co-hosts may always ask; guests while settings.guestsControl is on (the
 * sharer's page checks it). People shows who controls whose screen (meta.ctl).
 *
 *   wire  data channel {t: 'rc', s: the screen's stream id, k: ...}
 *           to the sharer   ask · cancel · in {ev} · end
 *           to the asker    wait {step: app|confirm} · yes · no {why} · paused · resumed · end {why}
 *   ev    as LemonJuice Remote Control takes them (x, y: 0..1 across the screen):
 *           [m, x, y] · [d, b, x, y] · [u, b, x, y] · [w, dx, dy] · [k, 1|0, code] · [c, ch] · [t, text]
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    if (!S) return;
    const C = Meet.C || {};
    const APP = C.remote || {};
    const esc = Meet.esc;

    const PORTS = [47831, 47832, 47833, 47834, 47835];
    const ASK_MS = 90000;        // the asker gives up with no answer (longer while the app is being fetched)
    const APP_MS = 300000;       // time to download and open the app
    const REFUSED_MS = 20000;    // after "Not now", the same person can't ask again for a moment

    const R = Meet.remote = {};
    const ua = navigator.userAgentData;
    const windowsPc = (ua && ua.platform === 'Windows') || /Windows NT/.test(navigator.userAgent);
    const macKeys = (ua && ua.platform === 'macOS') || /Mac/.test(navigator.platform || '');
    const r4 = (v) => Math.round(v * 10000) / 10000;
    const clamp01 = (v) => Math.max(0, Math.min(1, v));
    const settings = () => (Meet.room && Meet.room.settings) || C.settings || {};
    const person = (id) => (Meet.people ? Meet.people.get(id) : null);
    const nameOf = (id) => ((person(id) || {}).name || 'Someone');
    const firstName = (name) => String(name || 'Someone').trim().split(/\s+/)[0] || 'Someone';
    const hostRole = (p) => !!p && (p.role === 'host' || p.role === 'cohost');
    const send = (to, msg) => !!(Meet.rtc && Meet.rtc.sendTo && Meet.rtc.sendTo(to, Object.assign({ t: 'rc' }, msg)));
    const direct = () => !!(Meet.engines && Meet.engines.p2p && Meet.rtc === Meet.engines.p2p);
    function dcOpen(id) {
        const p = direct() && Meet.rtc.peers && Meet.rtc.peers.get(id);
        return !!(p && p.dc && p.dc.readyState === 'open');
    }
    function parseKey(key) {
        const m = /^screen:([^:]+):(.+)$/.exec(String(key || ''));
        return m ? { peer: m[1], sid: m[2] } : null;
    }
    Meet.notAllowed = Meet.notAllowed || {};
    Meet.notAllowed.guestsControl = 'The host turned off asking to control screens for guests.';

    // ------------------------------------------------------------------
    // Asking for, and using, someone else's screen
    // ------------------------------------------------------------------

    /** {key, peer, sid, name, state: asking | on | paused, step, timer, flushT, q, wheel, downs, typed, buttons, at} */
    let mine = null;

    /** Is this picture on the stage ('screen:peer:stream') someone else's screen I could ask to control? */
    R.canAsk = function (key) {
        const k = parseKey(key);
        if (!k || !Meet.me || Meet.me.status !== 'in' || k.peer === Meet.me.peerId || !dcOpen(k.peer)) return false;
        const src = S.sources({ all: true }).find((x) => x.key === key);
        return !!(src && src.kind === 'screen' && !src.phone);
    };
    /** A guest whom the host keeps from asking may not. */
    R.mayAsk = () => Meet.may('guestsControl');
    R.controlling = () => !!(mine && (mine.state === 'on' || mine.state === 'paused'));
    /** While in control, keys (Esc too) go to the other computer and leaving full screen keeps the view open (meet-expand.js). */
    R.holding = () => R.controlling() && viewKey() === mine.key;
    /** For QA: what is going on. */
    R.state = () => ({ mine: mine ? { key: mine.key, state: mine.state, step: mine.step } : null, lent: lent ? { peer: lent.peer, state: lent.state } : null });

    const viewKey = () => {
        const cur = Meet.expand && Meet.expand.current && Meet.expand.current();
        return cur ? cur.key : null;
    };

    R.ask = function (key) {
        if (!R.mayAsk()) {
            Meet.toast('info', Meet.notAllowed.guestsControl);
            return;
        }
        if (!R.canAsk(key)) {
            Meet.toast('info', 'That screen can’t be controlled right now.');
            return;
        }
        const k = parseKey(key);
        if (mine) {
            if (mine.key === key) return;
            stopMine();
        }
        if (Meet.expand && viewKey() !== key) Meet.expand.open(key);
        if (!send(k.peer, { k: 'ask', s: k.sid })) {
            Meet.toast('error', 'Couldn’t reach ' + nameOf(k.peer) + '. Try again in a moment.');
            return;
        }
        mine = { key, peer: k.peer, sid: k.sid, name: nameOf(k.peer), state: 'asking', step: '', q: [], wheel: [0, 0], downs: new Set(), typed: new Set(), buttons: new Map(), at: [0.5, 0.5] };
        waitFor(ASK_MS);
        render();
    };
    function waitFor(ms) {
        clearTimeout(mine.timer);
        const was = mine;
        mine.timer = setTimeout(() => {
            if (mine !== was || mine.state !== 'asking') return;
            send(mine.peer, { k: 'cancel', s: mine.sid });
            const who = mine.name;
            clearMine();
            Meet.toast('info', 'No answer from ' + who + '. You can ask again.');
        }, ms);
    }

    /** I stop: cancel a request, or end control. */
    function stopMine() {
        if (!mine) return;
        letGo();
        send(mine.peer, mine.state === 'asking' ? { k: 'cancel', s: mine.sid } : { k: 'end', s: mine.sid, why: 'stopped' });
        clearMine();
    }
    function clearMine() {
        if (!mine) return;
        clearTimeout(mine.timer);
        clearInterval(mine.flushT);
        mine = null;
        unlockKeys();
        closeKeys();
        render();
    }

    const NO = {
        declined: (n) => n + ' didn’t allow it.',
        timeout: (n) => n + ' didn’t answer in time.',
        busy: (n) => n + '’s screen is being controlled already, or another request is open.',
        os: (n) => n + '’s screen can’t be controlled: it works when they share from a Windows computer, for now.',
        surface: (n) => n + ' is sharing a window or a tab. When they share their entire screen, you can ask again.',
        off: () => Meet.notAllowed.guestsControl,
        gone: () => 'That screen share has ended.',
        closed: (n) => n + ' closed LemonJuice Remote Control.',
        app: (n) => n + ' didn’t get LemonJuice Remote Control going.',
        left: (n) => n + ' left.',
    };
    const ENDED = {
        stopped: (n) => n + ' took back their screen.',
        share: (n) => n + ' stopped sharing their screen, so control ended.',
        surface: (n) => n + ' switched to sharing a window or a tab, so control ended.',
        closed: (n) => n + ' closed LemonJuice Remote Control, so control ended.',
        left: (n) => 'Control ended: ' + n + ' left.',
    };

    function fromSharer(msg) {
        const k = msg.k;
        if (k === 'wait') {
            mine.step = msg.step === 'app' ? 'app' : 'confirm';
            waitFor(mine.step === 'app' ? APP_MS + 30000 : ASK_MS);
            render();
        } else if (k === 'yes' && mine.state === 'asking') {
            clearTimeout(mine.timer);
            mine.state = 'on';
            mine.flushT = setInterval(flush, 16);
            if (Meet.expand && viewKey() !== mine.key) Meet.expand.open(mine.key);
            focusView();
            lockKeys();
            render();
        } else if (k === 'no' || k === 'end') {
            const who = firstName(mine.name);
            const say = (k === 'no' ? NO[msg.why] : ENDED[msg.why]) || (k === 'no' ? NO.declined : (n) => 'Control of ' + n + '’s screen ended.');
            clearMine();
            Meet.toast('info', say(who));
        } else if (k === 'paused' || k === 'resumed') {
            if (!R.controlling()) return;
            if (k === 'paused') letGo();
            mine.state = k === 'paused' ? 'paused' : 'on';
            render();
        }
    }

    // ---------- what I do, sent over ----------

    function queue(ev, now) {
        if (!mine) return;
        const q = mine.q;
        if (ev[0] === 'm' && q.length && q[q.length - 1][0] === 'm') q[q.length - 1] = ev; // only the newest place counts
        else q.push(ev);
        if (now) flush();
    }
    function flush() {
        if (!mine || !R.controlling()) return;
        const w = mine.wheel;
        if (Math.abs(w[0]) >= 1 || Math.abs(w[1]) >= 1) {
            const dx = Math.trunc(w[0]), dy = Math.trunc(w[1]);
            w[0] -= dx;
            w[1] -= dy;
            mine.q.push(['w', dx, dy]);
        }
        while (mine.q.length) send(mine.peer, { k: 'in', s: mine.sid, ev: mine.q.splice(0, 200) });
    }
    /** Lets go of the keys and buttons I hold over there (the window lost focus, a pause, the end). */
    function letGo() {
        if (!mine) return;
        for (const code of mine.downs) mine.q.push(['k', 0, code]);
        mine.downs.clear();
        mine.typed.clear();
        for (const b of mine.buttons.values()) mine.q.push(['u', b, mine.at[0], mine.at[1]]);
        mine.buttons.clear();
        if (mine.q.length) {
            const was = mine.state;
            if (was === 'paused') mine.state = 'on'; // flush() sends only while in control
            flush();
            mine.state = was;
        }
    }

    /** Where on the shared screen (0..1) a point of the expanded view is: the video is drawn "contain". */
    function spot(e) {
        const v = view();
        const el = v && v.video;
        if (!el || !el.videoWidth || !el.videoHeight) return null;
        const r = el.getBoundingClientRect();
        const k = Math.min(r.width / el.videoWidth, r.height / el.videoHeight);
        const w = el.videoWidth * k, h = el.videoHeight * k;
        const x0 = r.left + (r.width - w) / 2, y0 = r.top + (r.height - h) / 2;
        return [r4((e.clientX - x0) / w), r4((e.clientY - y0) / h)];
    }
    const inside = (p) => p && p[0] >= 0 && p[0] <= 1 && p[1] >= 0 && p[1] <= 1;
    const mineHere = () => R.controlling() && mine.state === 'on' && viewKey() === mine.key;

    function onDown(e) {
        if (!mineHere() || e.target.closest('.mt-rc-keys')) return;
        const p = spot(e);
        if (!inside(p)) return;
        e.preventDefault();
        let b = e.button === 1 ? 1 : e.button === 2 ? 2 : 0;
        if (macKeys && e.ctrlKey && b === 0) b = 2; // a Mac's Ctrl-click is a right click
        if (e.pointerType !== 'mouse' && e.button > 0) return;
        try {
            e.currentTarget.setPointerCapture(e.pointerId);
        } catch (err) { /* not capturable */ }
        mine.buttons.set(e.pointerId + ':' + e.button, b);
        mine.at = p;
        queue(['m', p[0], p[1]]);
        queue(['d', b, p[0], p[1]], true);
        focusView();
    }
    function onMove(e) {
        if (!mineHere()) return;
        const p = spot(e);
        if (!p) return;
        if (!inside(p) && !mine.buttons.size) return;
        mine.at = [clamp01(p[0]), clamp01(p[1])];
        queue(['m', mine.at[0], mine.at[1]]);
    }
    function onUp(e) {
        if (!mine || !R.controlling()) return;
        const id = e.pointerId + ':' + e.button;
        if (!mine.buttons.has(id)) return;
        const b = mine.buttons.get(id);
        mine.buttons.delete(id);
        const p = spot(e);
        if (p) mine.at = [clamp01(p[0]), clamp01(p[1])];
        queue(['u', b, mine.at[0], mine.at[1]], true);
    }
    function onWheel(e) {
        if (!mineHere()) return;
        e.preventDefault();
        const k = e.deltaMode === 1 ? 40 : e.deltaMode === 2 ? 360 : 1.2; // 100 px is about one notch (120)
        mine.wheel[0] += e.deltaX * k;
        mine.wheel[1] += e.deltaY * k;
    }
    function onKey(e) {
        if (!mineHere()) return;
        const t = e.target;
        if (t && t.closest) {
            if (t.closest('.mt-rc-keys input, .mt-rc-keys textarea')) return; // typing words to send
            if (t.closest('button') && (e.key === 'Enter' || e.key === ' ' || e.key === 'Tab')) return; // a button of mine
        }
        if (e.isComposing || e.key === 'Process' || e.key === 'Unidentified') return;
        e.preventDefault();
        e.stopPropagation();
        if (e.key === 'Dead') return; // the letter that follows comes with its accent
        let code = e.code;
        if (macKeys && (code === 'MetaLeft' || code === 'MetaRight')) code = code === 'MetaLeft' ? 'ControlLeft' : 'ControlRight'; // ⌘C is Ctrl+C over there
        if (e.type === 'keyup') {
            if (mine.typed.delete(e.code)) return;
            if (mine.downs.delete(code)) queue(['k', 0, code], true);
            return;
        }
        const chars = Array.from(e.key || '');
        const altGr = !!(e.getModifierState && e.getModifierState('AltGraph'));
        const ctrl = macKeys ? e.metaKey || e.ctrlKey : e.ctrlKey;
        if (chars.length === 1 && (altGr || (!ctrl && !e.altKey && (macKeys || !e.metaKey)))) {
            // a character: typed as itself, so it comes out right whatever keyboard layout either computer has
            mine.typed.add(e.code);
            queue(['c', e.key], true);
            return;
        }
        if (!code) return;
        mine.downs.add(code);
        queue(['k', 1, code], true);
    }

    // ---------- the expanded view, while asking and in control ----------

    let wired = null;
    function view() {
        const v = Meet.expand && Meet.expand.view ? Meet.expand.view() : null;
        if (v && wired !== v.el) wire(v);
        return v;
    }
    function wire(v) {
        wired = v.el;
        const body = v.body;
        body.addEventListener('pointerdown', onDown);
        body.addEventListener('pointermove', onMove);
        body.addEventListener('pointerup', onUp);
        body.addEventListener('pointercancel', onUp);
        body.addEventListener('wheel', onWheel, { passive: false });
        body.addEventListener('contextmenu', (e) => {
            if (R.holding()) e.preventDefault();
        });
        window.addEventListener('keydown', onKey, true);
        window.addEventListener('keyup', onKey, true);
        window.addEventListener('blur', () => mine && letGo());
        document.addEventListener('visibilitychange', () => document.hidden && mine && letGo());
        v.tools.addEventListener('click', (e) => {
            const b = e.target.closest('[data-rc]');
            if (!b) return;
            const a = b.dataset.rc;
            if (a === 'ask') R.ask(viewKey());
            else if (a === 'cancel' || a === 'stop') stopMine();
            else if (a === 'keys') toggleKeys();
            else if (a === 'full' && Meet.expand.full) Meet.expand.full().then(lockKeys);
        });
        v.el.addEventListener('click', (e) => {
            const b = e.target.closest('.mt-rc-keys [data-key]');
            if (!b || !mineHere()) return;
            sendKeys(b.dataset.key);
        });
    }
    function focusView() {
        const v = view();
        if (v && document.activeElement !== v.el && !(document.activeElement && document.activeElement.closest && document.activeElement.closest('.mt-rc-keys'))) v.el.focus({ preventScroll: true });
    }
    const isFull = () => {
        const v = view();
        const fs = document.fullscreenElement || document.webkitFullscreenElement;
        return !!(v && fs === v.el);
    };
    /** In full screen, Chrome and Edge can hand over the keys the browser keeps (Esc, Alt+Tab, the Windows key): hold Esc to leave. */
    function lockKeys() {
        if (!R.controlling() || !isFull() || !navigator.keyboard || !navigator.keyboard.lock) return;
        navigator.keyboard.lock().catch(() => null);
    }
    function unlockKeys() {
        try {
            if (navigator.keyboard && navigator.keyboard.unlock) navigator.keyboard.unlock();
        } catch (e) { /* not locked */ }
    }

    const chip = (icon, text, cls) => '<span class="mt-rc-chip ' + (cls || '') + '"><i class="bx ' + icon + '"></i><span>' + esc(text) + '</span></span>';
    const button = (a, icon, text, cls) => '<button type="button" class="mt-rc-btn ' + (cls || '') + '" data-rc="' + a + '"><i class="bx ' + icon + '"></i><span>' + esc(text) + '</span></button>';
    let toolsSig = '';
    function render() {
        const v = view();
        if (!v) return;
        const key = viewKey();
        let html = '';
        if (mine && key === mine.key) {
            const who = firstName(mine.name);
            if (mine.state === 'asking') {
                const what = mine.step === 'app' ? who + ' is getting LemonJuice Remote Control ready…' : mine.step === 'confirm' ? who + ' is confirming on their computer…' : 'Waiting for ' + who + ' to allow it…';
                html = chip('bx-loader-alt bx-spin', what, 'is-wait') + button('cancel', 'bx-x', 'Cancel');
            } else {
                html = (mine.state === 'paused' ? chip('bx-pause-circle', 'Paused: ' + who + ' is using their mouse', 'is-paused') : chip('bx-pointer', 'You’re controlling ' + who + '’s screen', 'is-on'))
                    + button('keys', 'bx-command', 'Keys') + (isFull() ? '' : button('full', 'bx-fullscreen', 'Full screen')) + button('stop', 'bx-stop-circle', 'Stop control', 'is-stop');
            }
        } else if (key && R.mayAsk() && R.canAsk(key)) {
            html = button('ask', 'bx-pointer', 'Ask to control', 'is-ask');
        }
        if (html !== toolsSig) {
            toolsSig = html;
            v.tools.innerHTML = html;
        }
        v.el.classList.toggle('is-rc', R.holding());
        if (!R.holding()) closeKeys();
    }

    // ---------- keys the browser keeps, and words to type ----------

    const SEQ = {
        win: [['k', 1, 'MetaLeft'], ['k', 0, 'MetaLeft']],
        alttab: [['k', 1, 'AltLeft'], ['k', 1, 'Tab'], ['k', 0, 'Tab'], ['k', 0, 'AltLeft']],
        desktop: [['k', 1, 'MetaLeft'], ['k', 1, 'KeyD'], ['k', 0, 'KeyD'], ['k', 0, 'MetaLeft']],
        taskmgr: [['k', 1, 'ControlLeft'], ['k', 1, 'ShiftLeft'], ['k', 1, 'Escape'], ['k', 0, 'Escape'], ['k', 0, 'ShiftLeft'], ['k', 0, 'ControlLeft']],
        esc: [['k', 1, 'Escape'], ['k', 0, 'Escape']],
        close: [['k', 1, 'AltLeft'], ['k', 1, 'F4'], ['k', 0, 'F4'], ['k', 0, 'AltLeft']],
    };
    let keysEl = null;
    function keysPanel() {
        const v = view();
        if (!v) return null;
        if (keysEl && keysEl.parentElement === v.el) return keysEl;
        keysEl = document.createElement('div');
        keysEl.className = 'mt-rc-keys';
        keysEl.hidden = true;
        keysEl.innerHTML = '<div class="mt-rc-keys-title">Keys your browser keeps</div>'
            + '<div class="mt-rc-keys-grid">'
            + [['win', 'Windows key'], ['alttab', 'Alt + Tab'], ['desktop', 'Show the desktop'], ['taskmgr', 'Task Manager'], ['esc', 'Esc'], ['close', 'Alt + F4']].map(([k, l]) => '<button type="button" data-key="' + k + '">' + esc(l) + '</button>').join('')
            + '</div><p class="mt-rc-keys-hint">In full screen, Chrome and Edge send these keys straight over (hold Esc to leave full screen). Ctrl + Alt + Delete can’t be sent: Windows keeps it for the person at the computer.</p>'
            + '<label class="mt-rc-keys-title" for="mtRcType">Type words on their computer</label>'
            + '<textarea id="mtRcType" rows="2" maxlength="2000" placeholder="Paste or write it here"></textarea>'
            + '<button type="button" class="mt-rc-type" data-key="type"><i class="bx bx-text"></i>Type it</button>';
        v.el.appendChild(keysEl);
        return keysEl;
    }
    function toggleKeys() {
        const p = keysPanel();
        if (!p) return;
        p.hidden = !p.hidden;
        if (!p.hidden) p.querySelector('[data-key]').focus();
        else focusView();
    }
    function closeKeys() {
        if (keysEl) keysEl.hidden = true;
    }
    function sendKeys(k) {
        if (k === 'type') {
            const box = keysEl && keysEl.querySelector('textarea');
            const text = box ? box.value : '';
            if (!text) return;
            queue(['t', text.slice(0, 2000)], true);
            box.value = '';
            closeKeys();
            focusView();
            return;
        }
        (SEQ[k] || []).forEach((ev) => queue(ev));
        flush();
    }

    // ------------------------------------------------------------------
    // Someone asks for my screen
    // ------------------------------------------------------------------

    /** {peer, sid, name, item, state: ask | app | confirm | on | paused, ws, timer, poll, watch} */
    let lent = null;
    const refusedUntil = new Map();

    const APP_AWAY = 'Looking for LemonJuice Remote Control on this computer…';
    const BLOCKED = 'Your browser keeps LemonJuice away from the apps on this device. Click the icon at the left of the address bar, allow access to apps on this device (or the local network), and LemonJuice carries on.';

    /** May this page reach an app on this computer? Chrome and Edge ask the first time: granted | prompt | denied. */
    async function reach() {
        for (const name of ['loopback-network', 'local-network-access']) {
            try {
                return (await navigator.permissions.query({ name })).state;
            } catch (e) { /* this browser calls it something else, or does not ask */ }
        }
        return 'granted';
    }
    /** The app on one port: resolves {ws, hello}, or null when it isn't there. */
    function dial(port, ms) {
        return new Promise((resolve) => {
            let ws = null, done = false;
            const end = (got) => {
                if (done) return;
                done = true;
                clearTimeout(timer);
                if (!got && ws) {
                    try {
                        ws.close();
                    } catch (e) { /* never opened */ }
                }
                if (ws) ws.onopen = ws.onmessage = ws.onerror = ws.onclose = null;
                resolve(got);
            };
            const timer = setTimeout(() => end(null), ms);
            try {
                ws = new WebSocket('ws://127.0.0.1:' + port + '/');
            } catch (e) {
                end(null);
                return;
            }
            ws.onmessage = (e) => {
                let m = null;
                try {
                    m = JSON.parse(e.data);
                } catch (err) { /* not the app */ }
                if (m && m.type === 'hello' && m.app === 'lemonjuice-remote') end({ ws, hello: m });
            };
            ws.onerror = ws.onclose = () => end(null);
        });
    }
    async function find(ms) {
        for (const port of PORTS) {
            const got = await dial(port, ms);
            if (got) return got;
        }
        return null;
    }

    function asked(from, sid) {
        const name = nameOf(from);
        const reply = (k, extra) => send(from, Object.assign({ k, s: sid }, extra || {}));
        if (lent) {
            if (lent.peer !== from || lent.sid !== sid) reply('no', { why: 'busy' });
            return;
        }
        const item = Meet.media && Meet.media.screens.find((x) => x.id === sid && x.kind === 'screen' && !x.phone);
        if (!item || !direct()) return reply('no', { why: 'gone' });
        if (!hostRole(person(from)) && settings().guestsControl === false) return reply('no', { why: 'off' });
        if ((refusedUntil.get(from) || 0) > Date.now()) return reply('no', { why: 'declined' });
        if (!windowsPc) {
            Meet.toast('info', name + ' asked to control your screen. That works when you share from a Windows computer, for now.');
            return reply('no', { why: 'os' });
        }
        const surface = surfaceOf(item);
        if (surface && surface !== 'monitor') {
            Meet.toast('info', name + ' asked to control your screen. You’re sharing a ' + (surface === 'window' ? 'window' : 'tab') + ': share your entire screen instead, and they can ask again.');
            return reply('no', { why: 'surface' });
        }
        const L = lent = { peer: from, sid, name, item, state: 'ask', ws: null };
        L.timer = setTimeout(() => lent === L && L.state === 'ask' && endLent('timeout'), 60000);
        L.watch = setInterval(check, 1500);
        attention(name + ' asks to control your screen');
        // the app is open already: the question goes straight to it (unless the browser would first ask about
        // reaching apps on this device: that waits until they have said yes to the request)
        reach().then((state) => (state !== 'prompt' ? find(1200) : null)).then((got) => {
            if (lent !== L) {
                if (got) got.ws.close();
                return;
            }
            if (got) useApp(L, got);
            else dialog('ask');
        });
    }
    function surfaceOf(item) {
        const t = item.stream.getVideoTracks()[0];
        const st = t && t.getSettings ? t.getSettings() : {};
        return st.displaySurface || '';
    }

    /** "Let them control": find the app (or show how to get it), then it asks the person here. */
    async function startApp() {
        const L = lent;
        if (!L || L.state !== 'ask') return;
        L.state = 'app';
        clearTimeout(L.timer);
        L.timer = setTimeout(() => lent === L && L.state === 'app' && endLent('app'), APP_MS);
        send(L.peer, { k: 'wait', s: L.sid, step: 'app' });
        dialog('app');
        const state = await reach();
        if (lent !== L) return;
        const got = await find(state === 'prompt' ? 60000 : 1500); // the browser may be asking meanwhile
        if (lent !== L) {
            if (got) got.ws.close();
            return;
        }
        if (got) return useApp(L, got);
        if ((await reach()) === 'denied') status(BLOCKED, true);
        // not open yet: look again every few seconds while they get it
        let busy = false;
        L.poll = setInterval(async () => {
            if (busy || lent !== L || L.state !== 'app') return;
            busy = true;
            const found = await find(1500);
            const s = found ? 'granted' : await reach();
            busy = false;
            if (lent !== L || L.state !== 'app') {
                if (found) found.ws.close();
                return;
            }
            if (found) useApp(L, found);
            else status(s === 'denied' ? BLOCKED : APP_AWAY, s === 'denied'); // "denied" can still reach it from some pages: it is tried every time
        }, 2500);
    }
    function useApp(L, got) {
        clearInterval(L.poll);
        clearTimeout(L.timer);
        L.ws = got.ws;
        L.state = 'confirm';
        L.ws.onmessage = (e) => fromApp(L, e);
        L.ws.onclose = L.ws.onerror = () => lent === L && endLent('closed');
        const t = L.item.stream.getVideoTracks()[0];
        const st = t && t.getSettings ? t.getSettings() : {};
        L.ws.send(JSON.stringify({ type: 'ask', name: L.name, meeting: (Meet.room && Meet.room.title) || C.title || '', w: st.width || 0, h: st.height || 0 }));
        send(L.peer, { k: 'wait', s: L.sid, step: 'confirm' });
        L.timer = setTimeout(() => lent === L && L.state === 'confirm' && endLent('timeout'), 75000); // the app asks for 60 s
        dialog('confirm');
    }
    function fromApp(L, e) {
        if (lent !== L) return;
        let m = null;
        try {
            m = JSON.parse(e.data);
        } catch (err) {
            return;
        }
        if (!m) return;
        if (m.type === 'on' && L.state === 'confirm') {
            clearTimeout(L.timer);
            L.state = 'on';
            hideDialog();
            send(L.peer, { k: 'yes', s: L.sid });
            Meet.setMeta({ ctl: L.peer });
            showBar();
        } else if (m.type === 'no') {
            if (m.why === 'declined') refusedUntil.set(L.peer, Date.now() + REFUSED_MS);
            if (m.why === 'busy') Meet.toast('info', 'LemonJuice Remote Control is busy with another request. Try again when it’s done.');
            endLent(['declined', 'timeout', 'busy', 'closed'].includes(m.why) ? m.why : 'declined');
        } else if ((m.type === 'paused' || m.type === 'resumed') && (L.state === 'on' || L.state === 'paused')) {
            L.state = m.type === 'paused' ? 'paused' : 'on';
            send(L.peer, { k: m.type, s: L.sid });
            showBar();
        } else if (m.type === 'off') {
            endLent(m.why === 'closed' ? 'closed' : 'stopped');
        }
    }

    /** Everything ends: why is what the asker is told (controller: they ended it, gone: they left). */
    function endLent(why) {
        const L = lent;
        if (!L) return;
        lent = null;
        clearTimeout(L.timer);
        clearInterval(L.watch);
        clearInterval(L.poll);
        const wasOn = L.state === 'on' || L.state === 'paused';
        if (L.ws) {
            L.ws.onmessage = L.ws.onclose = L.ws.onerror = null;
            try {
                if (L.ws.readyState === 1) L.ws.send(JSON.stringify({ type: wasOn ? 'stop' : 'cancel' }));
            } catch (e) { /* gone */ }
            const ws = L.ws;
            setTimeout(() => ws.close(), 400);
        }
        if (why !== 'controller' && why !== 'gone') send(L.peer, wasOn ? { k: 'end', s: L.sid, why } : { k: 'no', s: L.sid, why });
        hideDialog();
        hideBar();
        attention(null);
        if (wasOn) {
            Meet.setMeta({ ctl: null });
            const who = firstName(L.name);
            const said = { stopped: 'You took back your screen.', controller: who + ' stopped controlling your screen.', closed: 'LemonJuice Remote Control closed, so ' + who + ' can’t control your screen any more.', share: 'Control ended: you stopped sharing your screen.', surface: 'Control ended: you’re sharing a window or a tab now, not your entire screen.', gone: 'Control ended: ' + who + ' left.' }[why];
            if (said) Meet.toast('info', said);
        } else if (why === 'controller') {
            Meet.toast('info', L.name + ' doesn’t need your screen any more.');
        }
    }
    /** The share, the person and the connection are still there. */
    function check() {
        const L = lent;
        if (!L) return;
        const live = Meet.media.screens.includes(L.item) && L.item.stream.getVideoTracks().some((t) => t.readyState === 'live');
        if (!live) return endLent('share');
        const s = surfaceOf(L.item);
        if (s && s !== 'monitor') return endLent('surface');
        if (!Meet.people.has(L.peer) || !dcOpen(L.peer)) return endLent('gone');
    }
    function decline() {
        if (!lent) return;
        refusedUntil.set(lent.peer, Date.now() + REFUSED_MS);
        endLent('declined');
    }

    // ---------- the window that asks me ----------

    let dlg = null, dlgStage = '', closingDlg = false;
    function dialogEl() {
        if (dlg) return dlg;
        dlg = document.createElement('div');
        dlg.className = 'modal fade mt-ask mt-rc-ask';
        dlg.id = 'mtRcAsk';
        dlg.tabIndex = -1;
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-hidden', 'true');
        dlg.setAttribute('aria-labelledby', 'mtRcTitle');
        dlg.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content mt-modal">'
            + '<div class="modal-header"><h5 class="modal-title" id="mtRcTitle"></h5></div><div class="modal-body"></div><div class="modal-footer"></div></div></div>';
        document.body.appendChild(dlg);
        dlg.addEventListener('click', (e) => {
            const b = e.target.closest('[data-rc]');
            if (!b || !lent) return;
            const a = b.dataset.rc;
            if (a === 'yes') startApp();
            else if (a === 'no') decline();
            else if (a === 'cancel') endLent('declined');
        });
        // closed another way (Esc, a click beside it): the same as saying no
        new MutationObserver(() => {
            if (closingDlg || dlg.classList.contains('show') || !lent || !dlgStage) return;
            dlgStage = '';
            if (lent.state === 'ask') decline();
            else if (lent.state === 'app' || lent.state === 'confirm') endLent('declined');
        }).observe(dlg, { attributes: true, attributeFilter: ['class'] });
        return dlg;
    }
    function dialog(stage) {
        const L = lent;
        if (!L) return;
        const el = dialogEl();
        const who = firstName(L.name);
        const p = (text) => '<p class="mt-ask-text">' + esc(text) + '</p>';
        let title = '', body = '', foot = '';
        if (stage === 'ask') {
            title = L.name + ' wants to control your screen';
            body = p('They’ll be able to move your mouse, click and type on this computer, on the screen you’re sharing.')
                + p('You can take it back at any time: moving your own mouse pauses them, and Stop ends it.');
            foot = '<button type="button" class="btn btn-outline-light" data-rc="no">Not now</button><button type="button" class="btn btn-primary" data-rc="yes"><i class="bx bx-pointer"></i>Let ' + esc(who) + ' control</button>';
        } else if (stage === 'app') {
            title = 'One more step: LemonJuice Remote Control';
            body = p('A web page can’t use your mouse and keyboard, so a small LemonJuice app for Windows does it. It installs nothing and runs only while its window is open.')
                + '<ol class="mt-rc-steps">'
                + '<li><a class="btn btn-primary btn-sm" href="' + esc(APP.download || '#') + '" download><i class="bx bx-download"></i>Download for Windows</a></li>'
                + '<li>Open <b>LemonJuiceRemote.exe</b> from your downloads. If Windows says it protected your PC, click <b>More info</b>, then <b>Run anyway</b>.</li>'
                + '<li>This window carries on by itself once it’s open, and the app asks you to confirm.</li></ol>'
                + '<p class="mt-rc-status" aria-live="polite"><i class="bx bx-loader-alt bx-spin"></i><span>' + esc(APP_AWAY) + '</span></p>'
                + '<details class="mt-rc-av"><summary>Your antivirus stopped it?</summary><p>Some antivirus apps hold back new apps that can use the mouse and keyboard. Restore LemonJuiceRemote.exe from your antivirus’s quarantine and allow that one file. Please don’t turn your antivirus off.</p></details>';
            foot = '<button type="button" class="btn btn-outline-light" data-rc="cancel">Cancel</button>';
        } else {
            title = 'Confirm on your computer';
            body = p('Click Allow in the LemonJuice Remote Control window to let ' + L.name + ' control your screen.')
                + p('Don’t see it? Click its button in the taskbar: it may be blinking there.');
            foot = '<button type="button" class="btn btn-outline-light" data-rc="cancel">Don’t allow</button>';
        }
        el.querySelector('.modal-title').textContent = title;
        el.querySelector('.modal-body').innerHTML = body;
        el.querySelector('.modal-footer').innerHTML = foot;
        dlgStage = stage;
        if (!el.classList.contains('show')) bootstrap.Modal.getOrCreateInstance(el).show();
        const focus = el.querySelector(stage === 'ask' ? '[data-rc="yes"]' : '.modal-footer button');
        if (focus) setTimeout(() => focus.focus(), 60);
    }
    function status(text, bad) {
        const s = dlg && dlg.querySelector('.mt-rc-status');
        if (!s) return;
        s.classList.toggle('is-bad', !!bad);
        s.querySelector('i').className = 'bx ' + (bad ? 'bx-block' : 'bx-loader-alt bx-spin');
        s.querySelector('span').textContent = text;
    }
    function hideDialog() {
        dlgStage = '';
        if (!dlg || !dlg.classList.contains('show')) return;
        closingDlg = true;
        bootstrap.Modal.getOrCreateInstance(dlg).hide();
        closingDlg = false;
    }

    /** The tab's title blinks while a request waits and the page is out of sight. */
    let blink = null;
    const baseTitle = document.title;
    function attention(text) {
        clearInterval(blink);
        blink = null;
        document.title = baseTitle;
        if (!text) return;
        let on = false;
        blink = setInterval(() => {
            if (!document.hidden && on) {
                document.title = baseTitle;
                on = false;
                return;
            }
            on = document.hidden ? !on : false;
            document.title = on ? '✋ ' + text : baseTitle;
        }, 1000);
    }

    // ---------- the bar while someone is in control ----------

    let barEl = null;
    function showBar() {
        const L = lent;
        if (!L) return;
        attention(null);
        if (!barEl) {
            barEl = document.createElement('div');
            barEl.className = 'mt-rc-bar';
            barEl.setAttribute('role', 'status');
            barEl.innerHTML = '<span class="mt-rc-dot" aria-hidden="true"></span><span class="mt-rc-text"></span><button type="button" class="mt-rc-stop" data-rc="stop"><i class="bx bx-stop-circle"></i>Stop</button>';
            barEl.addEventListener('click', (e) => e.target.closest('[data-rc="stop"]') && endLent('stopped'));
            document.body.appendChild(barEl);
        }
        barEl.hidden = false;
        barEl.classList.toggle('is-paused', L.state === 'paused');
        barEl.querySelector('.mt-rc-text').textContent = L.state === 'paused' ? 'Paused while you use your mouse: ' + firstName(L.name) + ' carries on when you stop' : L.name + ' is controlling your screen';
    }
    function hideBar() {
        if (barEl) barEl.hidden = true;
    }

    // ------------------------------------------------------------------
    // Wiring
    // ------------------------------------------------------------------

    Meet.on('dc', (msg, from) => {
        if (!msg || msg.t !== 'rc' || typeof msg.k !== 'string') return;
        const k = msg.k, s = String(msg.s || '');
        if (k === 'ask') return asked(from, s);
        if (lent && lent.peer === from && lent.sid === s) {
            if (k === 'in' && (lent.state === 'on' || lent.state === 'paused')) {
                if (Array.isArray(msg.ev) && msg.ev.length && lent.ws && lent.ws.readyState === 1) lent.ws.send(JSON.stringify({ type: 'in', ev: msg.ev.slice(0, 400) }));
                return;
            }
            if (k === 'cancel' || k === 'end') return endLent('controller');
        }
        if (mine && mine.peer === from && mine.sid === s && ['wait', 'yes', 'no', 'paused', 'resumed', 'end'].includes(k)) fromSharer(msg);
    });
    Meet.on('expand', () => {
        if (mine && viewKey() !== mine.key) stopMine(); // closed, or another picture opened
        render();
    });
    Meet.on('expand-fs', (on) => {
        if (on) lockKeys();
        else unlockKeys();
        render();
    });
    Meet.on('peer-gone', (id) => {
        if (lent && lent.peer === id) endLent('gone');
        if (mine && mine.peer === id) {
            const who = firstName(mine.name);
            clearMine();
            Meet.toast('info', 'Control ended: ' + who + ' left.');
        }
    });
    Meet.on('local-screens', check);
    Meet.on('people', () => {
        if (lent && !Meet.people.has(lent.peer)) endLent('gone');
        render();
    });
    Meet.on('room', render);
    Meet.on('left-room', () => {
        endLent('left');
        stopMine();
    });
    window.addEventListener('pagehide', () => {
        endLent('left');
        stopMine();
    });
})();
