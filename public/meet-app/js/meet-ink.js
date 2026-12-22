/*
 * Meetly meeting room: pointing and drawing on the stage while you present (Meet.ink).
 *
 * The Draw button opens a small toolbar over the stage: a pointer (a glowing
 * dot the others see), a pen, a highlighter, arrows, boxes, circles, text and
 * stickers (arrows, ticks, stars...). It is drawn on the stage itself
 * (S.drawInk), so it is in the recording, the live video and a webinar's
 * broadcast; the others in the meeting get it over the data channels as it
 * is drawn ({t: 'ink', ...}). Ink fades away a few seconds after it is drawn
 * (on by default: "Fade"), or stays until it is cleared.
 *
 * Hosts and co-hosts draw; guests too while the host lets guests draw
 * (settings.guestsDraw, the same switch as the whiteboard); in a webinar,
 * only the people on its stage who may talk. Hosts can clear everyone's ink.
 *
 *   mark   {id, k: pen|hl|arrow|box|ring|text|sticker, c: colour, z: s|m|l, p: [x, y, ...] (fractions
 *           of the stage), tx?: words or the sticker, f?: 1 = fades}
 *   wire   {t: 'ink', o: 'start', m} · {o: 'pts', id, p} (more points) · {o: 'set', id, p} (an arrow's or
 *          a shape's two corners) · {o: 'end', id} · {o: 'undo', id} · {o: 'clear', all?} ·
 *          {o: 'dot', x, y, c} / {o: 'dot', off: 1} (the pointer) · {o: 'sync', list} (to someone who came in)
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    if (!S) return;
    const C = Meet.C || {};
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);
    const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
    const r4 = (v) => Math.round(v * 10000) / 10000;

    const COLORS = [['#ff3b30', 'Red'], ['#ffcc00', 'Yellow'], ['#34c759', 'Green'], ['#0a84ff', 'Blue'], ['#ffffff', 'White'], ['#111111', 'Black']];
    const TOOLS = [['dot', 'bx-target-lock', 'Pointer: a dot the others see'], ['pen', 'bx-pen', 'Pen'], ['hl', 'bx-highlight', 'Highlighter'], ['arrow', 'bx-right-arrow-alt', 'Arrow'], ['box', 'bx-rectangle', 'Box'], ['ring', 'bx-circle', 'Circle'], ['text', 'bx-text', 'Write words'], ['sticker', 'bx-sticker', 'Stickers']];
    const STICKERS = ['➡️', '⬅️', '⬆️', '⬇️', '↗️', '👉', '👈', '👆', '✅', '❌', '⭐', '❤️', '👍', '🔥', '❗', '❓', '🎯', '💯', '👏', '🎉', '💡', '📌', '⚠️', '😂'];
    const SIZES = { s: 0.0045, m: 0.008, l: 0.014 };      // a line's width (share of the stage's short side)
    const TEXT = { s: 0.04, m: 0.058, l: 0.085 };        // the words' height
    const STICK = { s: 0.07, m: 0.1, l: 0.15 };          // a sticker's height
    const FADE_AFTER = 4200, FADE_MS = 900, DOT_MS = 1800;
    const MAX_MARKS = 400, MAX_PTS = 1500;

    const K = Meet.ink = { on: false, tool: 'pen', color: '#ff3b30', size: 'm', fade: true, sticker: '➡️' };
    const marks = new Map();   // id -> mark, in the order drawn
    const dots = new Map();    // peerId -> {x, y, c, at, trail: [[x, y, at]]}

    const settings = () => (Meet.room && Meet.room.settings) || C.settings || {};
    const watching = () => !!(Meet.watch && Meet.watch.active);
    /** May I draw now? */
    function mayDraw() {
        if (Meet.me && Meet.me.status !== 'in') return false;
        if (watching()) return false;
        if (Meet.isHost && Meet.isHost()) return true;
        if (settings().guestsDraw === false) return false;
        return !Meet.webinar || (Meet.canSpeak ? !!Meet.canSpeak() : false);
    }
    /** May this person's ink count here? */
    function peerMay(from, clearAll) {
        const p = Meet.people && Meet.people.get(from);
        if (!p) return !clearAll; // just came in: the poll has not listed them yet
        if (p.role === 'host' || p.role === 'cohost') return true;
        if (clearAll) return false;
        if (settings().guestsDraw === false) return false;
        return !Meet.webinar || !!p.speaker;
    }
    const send = (msg) => (Meet.rtc && Meet.rtc.broadcast ? Meet.rtc.broadcast(msg) : 0);

    // ------------------------------------------------------------------
    // The marks
    // ------------------------------------------------------------------

    function cleanMark(m, by) {
        if (!m || typeof m !== 'object') return null;
        const k = ['pen', 'hl', 'arrow', 'box', 'ring', 'text', 'sticker'].includes(m.k) ? m.k : null;
        if (!k || typeof m.id !== 'string' || m.id.length > 40) return null;
        const p = Array.isArray(m.p) ? m.p.slice(0, MAX_PTS * 2).map((v) => clamp(Number(v) || 0, -0.2, 1.2)) : [];
        if (p.length < 2) return null;
        return {
            id: m.id, by, k, p,
            c: /^#[0-9a-f]{6}$/i.test(m.c || '') ? m.c : '#ff3b30',
            z: SIZES[m.z] ? m.z : 'm',
            tx: typeof m.tx === 'string' ? m.tx.slice(0, k === 'sticker' ? 16 : 120) : '',
            f: m.f ? 1 : 0,
            at: performance.now(),
            done: 0,
        };
    }
    function addMark(m) {
        marks.set(m.id, m);
        while (marks.size > MAX_MARKS) marks.delete(marks.keys().next().value);
    }
    const wire = (m) => ({ id: m.id, k: m.k, c: m.c, z: m.z, p: m.p, tx: m.tx || undefined, f: m.f || undefined });
    function clear(by) {
        for (const [id, m] of marks) if (!by || m.by === by) marks.delete(id);
    }

    Meet.on('dc', (msg, from) => {
        if (!msg || msg.t !== 'ink') return;
        const o = msg.o;
        if (o === 'clear') {
            if (msg.all) {
                if (peerMay(from, true)) clear(null);
            } else clear(from);
            return;
        }
        if (!peerMay(from, false)) return;
        if (o === 'start') {
            const m = cleanMark(msg.m, from);
            if (m) addMark(m);
        } else if (o === 'sync' && Array.isArray(msg.list)) {
            for (const raw of msg.list.slice(0, 200)) {
                const m = cleanMark(raw, from);
                if (m && !marks.has(m.id)) {
                    m.done = performance.now();
                    addMark(m);
                }
            }
        } else if (o === 'pts' || o === 'set') {
            const m = marks.get(msg.id);
            if (!m || m.by !== from || !Array.isArray(msg.p)) return;
            const p = msg.p.slice(0, MAX_PTS * 2).map((v) => clamp(Number(v) || 0, -0.2, 1.2));
            if (o === 'set') m.p = p;
            else if (m.p.length < MAX_PTS * 2) m.p = m.p.concat(p);
        } else if (o === 'end') {
            const m = marks.get(msg.id);
            if (m && m.by === from) m.done = performance.now();
        } else if (o === 'undo') {
            const m = marks.get(msg.id);
            if (m && m.by === from) marks.delete(msg.id);
        } else if (o === 'dot') {
            if (msg.off) {
                const d = dots.get(from);
                if (d) d.at = Math.min(d.at, performance.now() - DOT_MS + 300);
                return;
            }
            pointAt(from, Number(msg.x), Number(msg.y), msg.c);
        }
    });
    // someone came in: they get my ink that stays
    Meet.on('dc-open', (id) => {
        const mine = Array.from(marks.values()).filter((m) => m.by === me() && !m.f && m.done).map(wire);
        if (mine.length && Meet.rtc && Meet.rtc.sendTo) Meet.rtc.sendTo(id, JSON.stringify({ t: 'ink', o: 'sync', list: mine.slice(-200) }));
    });
    const me = () => (Meet.me && Meet.me.peerId) || 'me';

    function pointAt(who, x, y, c) {
        if (!isFinite(x) || !isFinite(y)) return;
        const now = performance.now();
        let d = dots.get(who);
        if (!d) {
            d = { trail: [] };
            dots.set(who, d);
        }
        d.x = clamp(x, 0, 1);
        d.y = clamp(y, 0, 1);
        d.c = /^#[0-9a-f]{6}$/i.test(c || '') ? c : '#ff3b30';
        d.at = now;
        d.trail.push([d.x, d.y, now]);
        while (d.trail.length > 14 || (d.trail.length && now - d.trail[0][2] > 350)) d.trail.shift();
    }

    // ------------------------------------------------------------------
    // Drawing them on the stage (meet-stage.js calls this every frame, on top of everything)
    // ------------------------------------------------------------------

    function alphaOf(m, now) {
        if (!m.f || !m.done) return 1;
        const a = 1 - (now - m.done - FADE_AFTER) / FADE_MS;
        return a >= 1 ? 1 : a;
    }
    function strokePath(g, p, W, H) {
        g.beginPath();
        g.moveTo(p[0] * W, p[1] * H);
        if (p.length === 2) {
            g.lineTo(p[0] * W + 0.1, p[1] * H + 0.1);
            return;
        }
        // through the middle of each pair of points: smooth, and it still passes near every point
        for (let i = 2; i < p.length - 2; i += 2) {
            const mx = (p[i] + p[i + 2]) / 2, my = (p[i + 1] + p[i + 3]) / 2;
            g.quadraticCurveTo(p[i] * W, p[i + 1] * H, mx * W, my * H);
        }
        g.lineTo(p[p.length - 2] * W, p[p.length - 1] * H);
    }
    function drawMark(g, m, W, H, short, now) {
        const a = alphaOf(m, now);
        if (a <= 0) return false;
        g.save();
        g.globalAlpha = a;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        const lw = SIZES[m.z] * short;
        const p = m.p;
        if (m.k === 'pen' || m.k === 'hl') {
            if (m.k === 'hl') {
                g.globalAlpha = a * 0.38;
                g.lineWidth = lw * 3.2;
                g.lineCap = 'square';
            } else {
                g.lineWidth = lw;
                g.shadowColor = 'rgba(0,0,0,.35)';
                g.shadowBlur = lw * 0.8;
            }
            g.strokeStyle = m.c;
            strokePath(g, p, W, H);
            g.stroke();
        } else if (m.k === 'arrow' || m.k === 'box' || m.k === 'ring') {
            const x1 = p[0] * W, y1 = p[1] * H, x2 = (p[2] !== undefined ? p[2] : p[0]) * W, y2 = (p[3] !== undefined ? p[3] : p[1]) * H;
            g.strokeStyle = m.c;
            g.lineWidth = lw * 1.2;
            g.shadowColor = 'rgba(0,0,0,.35)';
            g.shadowBlur = lw;
            g.beginPath();
            if (m.k === 'arrow') {
                const ang = Math.atan2(y2 - y1, x2 - x1), len = Math.hypot(x2 - x1, y2 - y1);
                const head = Math.min(len * 0.45, lw * 5 + short * 0.02);
                g.moveTo(x1, y1);
                g.lineTo(x2 - Math.cos(ang) * head * 0.3, y2 - Math.sin(ang) * head * 0.3);
                g.stroke();
                g.beginPath();
                g.fillStyle = m.c;
                g.moveTo(x2, y2);
                g.lineTo(x2 - Math.cos(ang - 0.45) * head, y2 - Math.sin(ang - 0.45) * head);
                g.lineTo(x2 - Math.cos(ang + 0.45) * head, y2 - Math.sin(ang + 0.45) * head);
                g.closePath();
                g.fill();
            } else if (m.k === 'box') {
                const r = Math.min(Math.abs(x2 - x1), Math.abs(y2 - y1)) * 0.08;
                S.rr(g, Math.min(x1, x2), Math.min(y1, y2), Math.abs(x2 - x1), Math.abs(y2 - y1), r);
                g.stroke();
            } else {
                g.ellipse((x1 + x2) / 2, (y1 + y2) / 2, Math.abs(x2 - x1) / 2, Math.abs(y2 - y1) / 2, 0, 0, Math.PI * 2);
                g.stroke();
            }
        } else if (m.k === 'text' && m.tx) {
            const px = TEXT[m.z] * short;
            g.font = '800 ' + Math.round(px) + 'px "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif';
            g.textBaseline = 'top';
            g.textAlign = 'left';
            const dark = m.c === '#111111' || m.c === '#0a84ff';
            g.lineWidth = Math.max(2, px * 0.16);
            g.strokeStyle = dark ? 'rgba(255,255,255,.92)' : 'rgba(0,0,0,.72)';
            g.strokeText(m.tx, p[0] * W, p[1] * H);
            g.fillStyle = m.c;
            g.fillText(m.tx, p[0] * W, p[1] * H);
        } else if (m.k === 'sticker' && m.tx) {
            const px = STICK[m.z] * short;
            const k = clamp((now - m.at) / 280, 0, 1);
            const pop = k < 1 ? 0.4 + 0.6 * (1 + 2.4 * Math.pow(k - 1, 3) + 1.4 * Math.pow(k - 1, 2)) : 1;
            g.translate(p[0] * W, p[1] * H);
            g.scale(pop, pop);
            g.font = Math.round(px) + 'px "Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.shadowColor = 'rgba(0,0,0,.4)';
            g.shadowBlur = px * 0.12;
            g.fillText(m.tx, 0, 0);
        }
        g.restore();
        return true;
    }
    function drawDots(g, W, H, short, now) {
        for (const [who, d] of dots) {
            const age = now - d.at;
            if (age > DOT_MS) {
                dots.delete(who);
                continue;
            }
            const a = age < DOT_MS - 400 ? 1 : (DOT_MS - age) / 400;
            const r = short * 0.011;
            g.save();
            g.globalAlpha = a;
            // a short tail behind it
            for (let i = 0; i < d.trail.length - 1; i++) {
                const [x, y, at] = d.trail[i];
                const k = 1 - (now - at) / 350;
                if (k <= 0) continue;
                g.beginPath();
                g.fillStyle = d.c;
                g.globalAlpha = a * k * 0.35;
                g.arc(x * W, y * H, r * (0.4 + 0.5 * k), 0, Math.PI * 2);
                g.fill();
            }
            g.globalAlpha = a;
            const x = d.x * W, y = d.y * H;
            const glow = g.createRadialGradient(x, y, 0, x, y, r * 3.2);
            glow.addColorStop(0, d.c);
            glow.addColorStop(0.35, d.c + 'aa');
            glow.addColorStop(1, d.c + '00');
            g.fillStyle = glow;
            g.beginPath();
            g.arc(x, y, r * 3.2, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#ffffff';
            g.beginPath();
            g.arc(x, y, r * 0.55, 0, Math.PI * 2);
            g.fill();
            g.restore();
        }
    }
    S.drawInk = function (g) {
        if (!marks.size && !dots.size && !draft) return;
        const W = S.W, H = S.H, short = Math.min(W, H), now = performance.now();
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        for (const [id, m] of marks) if (!drawMark(g, m, W, H, short, now)) marks.delete(id);
        if (draft) drawMark(g, draft, W, H, short, now);
        drawDots(g, W, H, short, now);
        g.restore();
    };

    // ------------------------------------------------------------------
    // Drawing with the pointer: a pad over the stage while the toolbar is open
    // ------------------------------------------------------------------

    let pad = null, bar = null, typing = null, draft = null, sent = 0, queue = [], flushTimer = null, lastDot = 0;
    function ensurePad() {
        if (pad) return pad;
        const box = $('mtStageBox');
        if (!box) return null;
        pad = document.createElement('div');
        pad.className = 'mt-ink-pad';
        pad.hidden = true;
        box.appendChild(pad);
        pad.addEventListener('pointerdown', down);
        pad.addEventListener('mousedown', (e) => e.preventDefault()); // keeps the words' box focused
        pad.addEventListener('pointermove', move);
        pad.addEventListener('pointerup', up);
        pad.addEventListener('pointercancel', up);
        pad.addEventListener('pointerleave', () => {
            if (K.tool === 'dot' && !draft) dotOff();
        });
        return pad;
    }
    function at(e) {
        const b = pad.getBoundingClientRect();
        return [r4(clamp((e.clientX - b.left) / b.width, 0, 1)), r4(clamp((e.clientY - b.top) / b.height, 0, 1))];
    }
    const newId = () => me().slice(0, 8) + '-' + Meet.uid('').slice(0, 6);
    function down(e) {
        if (e.button !== 0 || !mayDraw()) return;
        e.preventDefault();
        const [x, y] = at(e);
        if (K.tool === 'dot') {
            pad.setPointerCapture(e.pointerId);
            sendDot(x, y, true);
            return;
        }
        if (K.tool === 'text') {
            startTyping(x, y);
            return;
        }
        if (K.tool === 'sticker') {
            const m = cleanMark({ id: newId(), k: 'sticker', c: K.color, z: K.size, p: [x, y], tx: K.sticker, f: K.fade }, me());
            m.done = performance.now();
            addMark(m);
            send({ t: 'ink', o: 'start', m: wire(m) });
            send({ t: 'ink', o: 'end', id: m.id });
            mine.push(m.id);
            return;
        }
        pad.setPointerCapture(e.pointerId);
        const k = K.tool;
        draft = cleanMark({ id: newId(), k, c: K.color, z: K.size, p: k === 'pen' || k === 'hl' ? [x, y] : [x, y, x, y], f: K.fade }, me());
        send({ t: 'ink', o: 'start', m: wire(draft) });
        sent = draft.p.length;
    }
    function move(e) {
        if (K.tool === 'dot') {
            if (mayDraw()) {
                const [x, y] = at(e);
                sendDot(x, y, false);
            }
            return;
        }
        if (!draft) return;
        const [x, y] = at(e);
        if (draft.k === 'pen' || draft.k === 'hl') {
            const n = draft.p.length;
            const lx = draft.p[n - 2], ly = draft.p[n - 1];
            if (Math.hypot((x - lx) * S.W, (y - ly) * S.H) < 2.5 || n >= MAX_PTS * 2) return;
            draft.p.push(x, y);
        } else {
            draft.p[2] = x;
            draft.p[3] = y;
        }
        queueSend();
    }
    function up() {
        if (K.tool === 'dot') return;
        if (!draft) return;
        flush();
        const m = draft;
        draft = null;
        // a click without a drag makes no arrow or box
        if ((m.k === 'arrow' || m.k === 'box' || m.k === 'ring') && Math.hypot((m.p[2] - m.p[0]) * S.W, (m.p[3] - m.p[1]) * S.H) < 8) {
            send({ t: 'ink', o: 'undo', id: m.id });
            return;
        }
        m.done = performance.now();
        addMark(m);
        mine.push(m.id);
        send({ t: 'ink', o: 'end', id: m.id });
    }
    /** The new points go out about 16 times a second. */
    function queueSend() {
        if (flushTimer) return;
        flushTimer = setTimeout(flush, 60);
    }
    function flush() {
        clearTimeout(flushTimer);
        flushTimer = null;
        if (!draft) return;
        if (draft.k === 'pen' || draft.k === 'hl') {
            if (draft.p.length > sent) {
                send({ t: 'ink', o: 'pts', id: draft.id, p: draft.p.slice(sent) });
                sent = draft.p.length;
            }
        } else send({ t: 'ink', o: 'set', id: draft.id, p: draft.p.slice(0, 4) });
    }
    function sendDot(x, y, now) {
        pointAt(me(), x, y, K.color);
        const t = performance.now();
        if (!now && t - lastDot < 45) return;
        lastDot = t;
        send({ t: 'ink', o: 'dot', x, y, c: K.color });
    }
    function dotOff() {
        const d = dots.get(me());
        if (d) d.at = Math.min(d.at, performance.now() - DOT_MS + 300);
        send({ t: 'ink', o: 'dot', off: 1 });
    }

    // the words: a box where they will be, Enter puts them on the stage
    function startTyping(x, y) {
        stopTyping(true);
        const box = $('mtStageBox');
        typing = document.createElement('input');
        typing.className = 'mt-ink-type';
        typing.maxLength = 120;
        typing.placeholder = 'Type, then Enter';
        typing.style.left = x * 100 + '%';
        typing.style.top = y * 100 + '%';
        typing.style.color = K.color;
        typing.dataset.x = x;
        typing.dataset.y = y;
        box.appendChild(typing);
        typing.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') stopTyping(true);
            else if (e.key === 'Escape') stopTyping(false);
            e.stopPropagation(); // not the room's shortcuts (M, V, H...)
        });
        typing.addEventListener('blur', () => stopTyping(true));
        typing.focus();
    }
    function stopTyping(keep) {
        if (!typing) return;
        const el = typing;
        typing = null;
        const text = el.value.trim();
        el.remove();
        if (!keep || !text) return;
        const m = cleanMark({ id: newId(), k: 'text', c: K.color, z: K.size, p: [Number(el.dataset.x), Number(el.dataset.y)], tx: text, f: K.fade }, me());
        m.done = performance.now();
        addMark(m);
        mine.push(m.id);
        send({ t: 'ink', o: 'start', m: wire(m) });
        send({ t: 'ink', o: 'end', id: m.id });
    }

    const mine = []; // my marks, newest last: Undo takes the last one back
    function undo() {
        while (mine.length) {
            const id = mine.pop();
            if (marks.has(id)) {
                marks.delete(id);
                send({ t: 'ink', o: 'undo', id });
                return;
            }
        }
    }
    function clearMine() {
        clear(me());
        mine.length = 0;
        send({ t: 'ink', o: 'clear' });
    }
    function clearAll() {
        clear(null);
        mine.length = 0;
        send({ t: 'ink', o: 'clear', all: 1 });
    }

    // ------------------------------------------------------------------
    // The toolbar and the Draw button
    // ------------------------------------------------------------------

    function ensureBar() {
        if (bar) return bar;
        const box = $('mtStageBox');
        if (!box) return null;
        bar = document.createElement('div');
        bar.className = 'mt-boardbar mt-inkbar';
        bar.id = 'mtInkBar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Draw on the stage');
        bar.hidden = true;
        box.appendChild(bar);
        bar.addEventListener('click', onBar);
        return bar;
    }
    function render() {
        const btn = $('mtInkBtn');
        const can = mayDraw();
        if (btn) {
            btn.hidden = !can && !K.on;
            btn.classList.toggle('mt-on', K.on);
            btn.setAttribute('aria-pressed', K.on ? 'true' : 'false');
        }
        if (!ensureBar() || !ensurePad()) return;
        const open = K.on && can;
        bar.hidden = !open;
        pad.hidden = !open;
        pad.dataset.tool = K.tool;
        document.body.classList.toggle('mt-ink-on', open);
        if (!open) {
            stopTyping(true);
            return;
        }
        const tool = ([k, icon, label]) => '<button type="button" class="mt-bb' + (K.tool === k ? ' mt-sel' : '') + '" data-ink-tool="' + k + '" title="' + esc(label) + '" aria-label="' + esc(label) + '" aria-pressed="' + (K.tool === k) + '"><i class="bx ' + icon + '"></i></button>';
        let html = '<span class="mt-bb-title"><i class="bx bx-pen"></i><span>Draw</span></span>'
            + '<span class="mt-bb-group">' + TOOLS.map(tool).join('') + '</span>'
            + '<span class="mt-bb-group">' + COLORS.map(([c, n]) => '<button type="button" class="mt-bb-color' + (K.color === c ? ' mt-sel' : '') + '" data-ink-color="' + c + '" title="' + n + '" aria-label="' + n + '" style="--c:' + c + '"></button>').join('') + '</span>'
            + '<span class="mt-bb-group">' + ['s', 'm', 'l'].map((k) => '<button type="button" class="mt-bb mt-bb-size' + (K.size === k ? ' mt-sel' : '') + '" data-ink-size="' + k + '" title="' + { s: 'Small', m: 'Medium', l: 'Big' }[k] + '" aria-label="' + { s: 'Small', m: 'Medium', l: 'Big' }[k] + '"><span class="mt-dot-' + k + '"></span></button>').join('') + '</span>'
            + '<span class="mt-bb-group"><button type="button" class="mt-bb mt-ink-fade' + (K.fade ? ' mt-sel' : '') + '" data-ink="fade" title="' + (K.fade ? 'Ink fades after a few seconds (click to make it stay)' : 'Ink stays until you clear it (click to make it fade)') + '" aria-pressed="' + K.fade + '"><i class="bx ' + (K.fade ? 'bx-time-five' : 'bx-pin') + '"></i></button>'
            + '<button type="button" class="mt-bb" data-ink="undo" title="Undo my last mark" aria-label="Undo"><i class="bx bx-undo"></i></button>'
            + '<button type="button" class="mt-bb" data-ink="clear" title="Clear my ink" aria-label="Clear my ink"><i class="bx bx-eraser"></i></button>'
            + (Meet.isHost() ? '<button type="button" class="mt-bb" data-ink="clear-all" title="Clear everyone’s ink" aria-label="Clear everyone’s ink"><i class="bx bx-trash"></i></button>' : '')
            + '<button type="button" class="mt-bb" data-ink="close" title="Stop drawing (Esc)" aria-label="Stop drawing"><i class="bx bx-x"></i></button></span>';
        if (K.tool === 'sticker') {
            html += '<span class="mt-ink-stickers">' + STICKERS.map((s) => '<button type="button" class="mt-ink-st' + (K.sticker === s ? ' mt-sel' : '') + '" data-ink-sticker="' + s + '" aria-label="Sticker ' + s + '">' + s + '</button>').join('') + '</span>';
        }
        bar.innerHTML = html;
    }
    function onBar(e) {
        const b = e.target.closest('button');
        if (!b) return;
        if (b.dataset.inkTool) {
            if (K.tool === 'dot' && b.dataset.inkTool !== 'dot') dotOff();
            K.tool = b.dataset.inkTool;
        } else if (b.dataset.inkColor) K.color = b.dataset.inkColor;
        else if (b.dataset.inkSize) K.size = b.dataset.inkSize;
        else if (b.dataset.inkSticker) K.sticker = b.dataset.inkSticker;
        else if (b.dataset.ink === 'fade') K.fade = !K.fade;
        else if (b.dataset.ink === 'undo') undo();
        else if (b.dataset.ink === 'clear') clearMine();
        else if (b.dataset.ink === 'clear-all') clearAll();
        else if (b.dataset.ink === 'close') return toggle(false);
        savePrefs();
        render();
    }
    function savePrefs() {
        try {
            localStorage.setItem('meet:ink', JSON.stringify({ tool: K.tool, color: K.color, size: K.size, fade: K.fade, sticker: K.sticker }));
        } catch (e) { /* private mode */ }
    }
    try {
        const p = JSON.parse(localStorage.getItem('meet:ink') || 'null');
        if (p && typeof p === 'object') {
            if (TOOLS.some(([k]) => k === p.tool)) K.tool = p.tool;
            if (COLORS.some(([c]) => c === p.color)) K.color = p.color;
            if (SIZES[p.size]) K.size = p.size;
            if (typeof p.fade === 'boolean') K.fade = p.fade;
            if (STICKERS.includes(p.sticker)) K.sticker = p.sticker;
        }
    } catch (e) { /* nothing kept */ }

    function toggle(on) {
        K.on = on === undefined ? !K.on : !!on;
        if (!K.on) {
            if (draft) up();
            dotOff();
        }
        render();
    }
    K.toggle = toggle;
    K.clearAll = clearAll;

    // the Draw button goes next to the whiteboard's
    function ensureButton() {
        if ($('mtInkBtn')) return;
        const board = $('mtBoardBtn');
        if (!board) return;
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'mt-btn';
        b.id = 'mtInkBtn';
        b.title = 'Point and draw on the stage: pen, arrows, boxes, words, stickers';
        b.setAttribute('aria-label', 'Draw on the stage');
        b.innerHTML = '<i class="bx bx-pen"></i><span>Draw</span>';
        b.hidden = true;
        board.after(b);
        b.addEventListener('click', () => toggle());
    }
    ensureButton();
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && K.on && !typing) toggle(false);
    });
    // who may draw changes with the role, the host's switch and (webinars) being on the stage
    let canSig = '';
    function check() {
        const sig = String(mayDraw()) + (Meet.isHost && Meet.isHost());
        if (sig === canSig) return;
        canSig = sig;
        if (!mayDraw() && K.on) K.on = false;
        render();
    }
    Meet.on('people', check);
    Meet.on('poll', check);
    Meet.on('status', check);
    setTimeout(check, 500);
})();
