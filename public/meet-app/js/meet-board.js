/*
 * Meetly meeting room: the whiteboard (window.Meet.board).
 *
 * A white 16:9 board everyone in the room sees on the stage, as a picture
 * among the others (Meet.boardSource → meet-stage.js S.sources): the auto
 * layout makes it the big picture with the cameras beside it, a Studio scene
 * shows it wherever it puts a screen share, and the host's recording has it.
 *
 * Drawing happens right on the stage, over the board's picture: a pen-down is
 * a "gesture" (g), sent in pieces (strokes) about every 300 ms so the others
 * see the line grow. Every op goes out twice, like the chat: over the data
 * channels at once ({t: 'wb', op}) and to the server (POST board), which
 * keeps it for latecomers; the poll brings what this page missed (wb = the
 * last op id it has; -1 until the board is first opened). Ops are kept apart
 * by their uid, so getting one twice changes nothing.
 *
 *   op      stroke {uid, g, data: {c: #rrggbb, w: width as a share of the board's width,
 *                   t: pen | hl | eraser, p: [x, y, x, y, ...] from 0 to 10000}}
 *           undo {uid, g}   my last gesture taken back (Ctrl+Z)
 *           clear {uid}     hosts wipe the board
 *   show / hide             the board on or off the stage for everyone ({t: 'wbon', on} at once,
 *                           room.board.on in every poll)
 *
 * Who may (the server checks it too, MeetCollabController): open or close it
 * — hosts; a meeting's guests while they may share their screen; a webinar's
 * speakers. Draw — hosts; guests while settings.guestsDraw (in a webinar only
 * speakers). Clear — hosts.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);
    if (!S || !C.api) return;

    // the board's and the files' addresses: from the page, or next to the chat's (/api/meet/v1/chat)
    if (!C.api.board && C.api.chat) C.api.board = C.api.chat.replace(/\/chat$/, '/board');
    if (!C.api.fileUpload && C.api.chat) C.api.fileUpload = C.api.chat.replace(/\/chat$/, '/file');

    const BW = 1920, BH = 1080, UNIT = 10000;
    const COLORS = [['#111827', 'Black'], ['#e11d48', 'Red'], ['#2563eb', 'Blue'], ['#16a34a', 'Green'], ['#f59e0b', 'Orange'], ['#7c3aed', 'Purple']];
    const SIZES = { s: 0.0022, m: 0.0045, l: 0.009 };
    const SEGMENT_MS = 300;
    const SEGMENT_POINTS = 360;

    const B = Meet.board = {
        on: false,
        strokes: [],          // {uid, g, peer, c, w, t, p}
        seen: new Set(),      // op uids already applied
        cursor: -1,           // the last op id from the poll (-1: not watching yet)
        tool: 'pen',          // hand | pen | hl | eraser
        color: COLORS[0][0],
        size: 'm',
        mine: [],             // my gestures, newest last (undo)
        holdUntil: 0,         // a just-made show/hide wins over a poll answer that is not up to date yet
    };

    const canvas = B.canvas = document.createElement('canvas');
    canvas.width = BW;
    canvas.height = BH;
    const g = canvas.getContext('2d');

    function wipe() {
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalAlpha = 1;
        g.globalCompositeOperation = 'source-over';
        g.fillStyle = '#ffffff';
        g.fillRect(0, 0, BW, BH);
        g.restore();
    }
    wipe();

    // ------------------------------------------------------------------
    // Who may
    // ------------------------------------------------------------------

    const settings = () => (Meet.room && Meet.room.settings) || C.settings || {};
    const speaker = () => !Meet.webinar || (Meet.canSpeak ? Meet.canSpeak() : false);
    function canShow() {
        if (Meet.isHost()) return true;
        if (Meet.webinar) return speaker();
        return settings().guestsScreen !== false;
    }
    function canDraw() {
        if (Meet.isHost()) return true;
        if (settings().guestsDraw === false) return false;
        return speaker();
    }
    /** May this peer's data-channel ops count here (the server checks the kept copy anyway)? */
    function peerMay(from, what) {
        const p = Meet.people.get(from);
        if (!p) return true; // just came in: the poll has not listed them yet
        if (p.role === 'host' || p.role === 'cohost') return true;
        if (what === 'clear') return false;
        const st = settings();
        if (what === 'draw' && st.guestsDraw === false) return false;
        if (what === 'show' && !Meet.webinar && st.guestsScreen === false) return false;
        return !Meet.webinar || !!p.speaker;
    }

    // ------------------------------------------------------------------
    // Drawing on the board's canvas
    // ------------------------------------------------------------------

    const X = (v) => (v / UNIT) * BW;
    const Y = (v) => (v / UNIT) * BH;
    /** A colour mixed toward white (the highlighter's tint). */
    function tint(hex, k) {
        const n = parseInt(String(hex || '#facc15').slice(1), 16) || 0xfacc15;
        const mix = (v) => Math.round(v + (255 - v) * k);
        return 'rgb(' + mix((n >> 16) & 255) + ',' + mix((n >> 8) & 255) + ',' + mix(n & 255) + ')';
    }
    function look(s) {
        const w = Math.max(1, (Number(s.w) || SIZES.m) * BW);
        if (s.t === 'eraser') return { color: '#ffffff', width: w, mode: 'source-over' };
        // "darken": a highlighter over itself stays the same shade, and dark ink shows through it
        if (s.t === 'hl') return { color: tint(s.c, 0.55), width: w, mode: 'darken' };
        return { color: s.c, width: w, mode: 'source-over' };
    }
    function pen(s) {
        const l = look(s);
        g.globalAlpha = 1;
        g.globalCompositeOperation = l.mode;
        g.strokeStyle = l.color;
        g.fillStyle = l.color;
        g.lineWidth = l.width;
        g.lineCap = 'round';
        g.lineJoin = 'round';
        return l;
    }
    /** One stroke, smoothed through the midpoints of its points. */
    function drawStroke(s) {
        const p = s.p;
        if (!p || p.length < 2) return;
        g.save();
        const l = pen(s);
        if (p.length < 4) {
            g.beginPath();
            g.arc(X(p[0]), Y(p[1]), l.width / 2, 0, Math.PI * 2);
            g.fill();
            g.restore();
            return;
        }
        g.beginPath();
        g.moveTo(X(p[0]), Y(p[1]));
        for (let i = 2; i < p.length - 2; i += 2) {
            g.quadraticCurveTo(X(p[i]), Y(p[i + 1]), (X(p[i]) + X(p[i + 2])) / 2, (Y(p[i + 1]) + Y(p[i + 3])) / 2);
        }
        g.lineTo(X(p[p.length - 2]), Y(p[p.length - 1]));
        g.stroke();
        g.restore();
    }
    function redraw() {
        wipe();
        for (const s of B.strokes) drawStroke(s);
    }

    /** An op from anywhere (mine, a data channel, the poll): applied once. */
    function apply(op) {
        if (!op || !op.uid || B.seen.has(op.uid)) return;
        B.seen.add(op.uid);
        if (op.kind === 'stroke' && op.data && Array.isArray(op.data.p)) {
            const s = { uid: op.uid, g: op.g, peer: op.peer, c: String(op.data.c || '#111827'), w: Number(op.data.w) || SIZES.m, t: op.data.t || 'pen', p: op.data.p.map(Number) };
            B.strokes.push(s);
            drawStroke(s);
        } else if (op.kind === 'undo') {
            const before = B.strokes.length;
            B.strokes = B.strokes.filter((s) => !(s.g === op.g && (!op.peer || !s.peer || s.peer === op.peer)));
            if (B.strokes.length !== before) redraw();
        } else if (op.kind === 'clear') {
            B.strokes = [];
            B.mine = [];
            redraw();
        }
    }

    // ------------------------------------------------------------------
    // Sending: at once to everyone, and to the server one op at a time (in order)
    // ------------------------------------------------------------------

    const queue = [];
    let sending = false, warnedAt = 0;
    function send(op) {
        B.seen.add(op.uid);
        Meet.rtc.broadcast({ t: 'wb', op: { kind: op.kind, uid: op.uid, g: op.g || null, data: op.data || null } });
        queue.push(Object.assign({ op: op.kind }, op.g ? { g: op.g } : {}, { uid: op.uid }, op.data ? { data: op.data } : {}));
        if (!sending) pump();
    }
    async function pump() {
        sending = true;
        while (queue.length) {
            try {
                await Meet.api('board', queue[0]);
                queue.shift();
            } catch (e) {
                if (!e.status || e.status >= 500 || e.status === 429) {
                    await Meet.sleep(1200);
                    continue;
                }
                queue.shift();
                if (Date.now() - warnedAt > 5000) {
                    warnedAt = Date.now();
                    Meet.toast('info', e.message);
                }
            }
        }
        sending = false;
    }

    // ------------------------------------------------------------------
    // On / off the stage
    // ------------------------------------------------------------------

    Meet.boardSource = () => (B.on ? { key: 'board', kind: 'screen', name: 'Whiteboard', board: true, el: canvas } : null);

    function setOn(on) {
        on = !!on;
        if (on === B.on) return;
        B.on = on;
        if (on && B.cursor < 0) {
            B.cursor = 0;
            Meet.pollSoon();
        }
        if (!on && cur) finish();
        render();
    }
    async function toggle() {
        const want = !B.on;
        if (!canShow()) {
            Meet.toast('info', Meet.webinar ? 'Only the hosts and the people on the stage can open the whiteboard.' : 'The host turned the whiteboard off for guests.');
            return;
        }
        B.holdUntil = Date.now() + 4000;
        setOn(want);
        Meet.rtc.broadcast({ t: 'wbon', on: want });
        try {
            await Meet.api('board', { op: want ? 'show' : 'hide' });
            Meet.pollSoon();
        } catch (e) {
            B.holdUntil = 0;
            setOn(!want);
            Meet.rtc.broadcast({ t: 'wbon', on: !want });
            Meet.toast('error', e.message);
        }
    }
    B.toggle = toggle;

    Meet.pollExtra = () => ({ wb: B.cursor });
    Meet.on('room', (room) => {
        const b = room && room.board;
        if (!b) return;
        if (Date.now() >= B.holdUntil) setOn(b.on);
        render();
    });
    Meet.on('poll', (d) => {
        if (!Array.isArray(d.boardOps)) return;
        for (const op of d.boardOps) {
            apply(op);
            B.cursor = Math.max(B.cursor, Number(op.id) || 0);
        }
    });
    Meet.on('dc', (msg, from) => {
        if (!msg || !from) return;
        if (msg.t === 'wb' && msg.op) {
            const op = Object.assign({}, msg.op, { peer: from });
            if (!peerMay(from, op.kind === 'clear' ? 'clear' : 'draw')) return;
            if (op.kind === 'stroke' && !B.on) return;
            apply(op);
        } else if (msg.t === 'wbon' && peerMay(from, 'show')) {
            B.holdUntil = Date.now() + 4000;
            setOn(msg.on);
        }
    });
    Meet.on('role', render);
    Meet.on('can-speak', render);

    // ------------------------------------------------------------------
    // Drawing with a mouse, a pen or a finger, right on the stage
    // ------------------------------------------------------------------

    const stageEl = $('mtStage');
    let cur = null, drewAt = 0;
    const drawing = () => B.on && Meet.me.status === 'in' && canDraw() && B.tool !== 'hand';

    /** The board's picture on the stage (stage pixels), as drawn: contained in its box. */
    function boardRect() {
        const hit = (S.hitboxes || []).find((h) => h.key === 'board');
        if (!hit) return null;
        const [rx, ry, rw, rh] = hit.rect;
        const k = Math.min(rw / BW, rh / BH);
        return [rx + (rw - BW * k) / 2, ry + (rh - BH * k) / 2, BW * k, BH * k];
    }
    function toBoard(e) {
        if (!S.canvas) return null;
        const r = boardRect();
        if (!r) return null;
        const b = S.canvas.getBoundingClientRect();
        if (!b.width || !b.height) return null;
        const x = ((e.clientX - b.left) / b.width) * S.W, y = ((e.clientY - b.top) / b.height) * S.H;
        const u = (x - r[0]) / r[2], v = (y - r[1]) / r[3];
        return { u, v, inside: u >= 0 && u <= 1 && v >= 0 && v <= 1 };
    }
    const unit = (v) => Math.max(0, Math.min(UNIT, Math.round(v * UNIT)));

    function start(pt, pointerId) {
        const t = B.tool;
        const base = SIZES[B.size] || SIZES.m;
        cur = {
            pointerId,
            g: Meet.uid('g'),
            t,
            c: t === 'hl' ? (B.color === COLORS[0][0] ? '#facc15' : B.color) : B.color,
            w: t === 'eraser' ? base * 5 : t === 'hl' ? base * 3.5 : base,
            seg: [],
            prev: null,
            mid: null,
            flushAt: Date.now() + SEGMENT_MS,
            sent: 0,
        };
        const x = unit(pt.u), y = unit(pt.v);
        cur.seg.push(x, y);
        cur.prev = [x, y];
        cur.mid = [x, y];
        g.save();
        const l = pen(cur);
        g.beginPath();
        g.arc(X(x), Y(y), l.width / 2, 0, Math.PI * 2);
        g.fill();
        g.restore();
        B.mine.push(cur.g);
        if (B.mine.length > 200) B.mine.shift();
    }
    function add(pt) {
        const x = unit(pt.u), y = unit(pt.v);
        const [px, py] = cur.prev;
        if (Math.abs(x - px) + Math.abs(y - py) < 10) return;
        const mid = [(px + x) / 2, (py + y) / 2];
        g.save();
        pen(cur);
        g.beginPath();
        g.moveTo(X(cur.mid[0]), Y(cur.mid[1]));
        g.quadraticCurveTo(X(px), Y(py), X(mid[0]), Y(mid[1]));
        g.stroke();
        g.restore();
        cur.mid = mid;
        cur.prev = [x, y];
        cur.seg.push(x, y);
        if (cur.seg.length >= SEGMENT_POINTS * 2 || Date.now() >= cur.flushAt) flush(false);
    }
    /** The gesture's points so far go out as one stroke; the next piece starts where this one ended. */
    function flush(last) {
        const p = cur.seg;
        if (p.length < 4 && (cur.sent > 0 || !last)) {
            cur.flushAt = Date.now() + SEGMENT_MS;
            return;
        }
        const s = { uid: Meet.uid('w'), g: cur.g, peer: Meet.me.peerId, c: cur.c, w: Math.round(cur.w * 100000) / 100000, t: cur.t, p: p.slice() };
        B.strokes.push(s);
        send({ kind: 'stroke', uid: s.uid, g: s.g, data: { c: s.c, w: s.w, t: s.t, p: s.p } });
        cur.sent++;
        cur.seg = p.slice(-2);
        cur.flushAt = Date.now() + SEGMENT_MS;
    }
    function finish() {
        if (!cur) return;
        const [px, py] = cur.prev;
        g.save();
        pen(cur);
        g.beginPath();
        g.moveTo(X(cur.mid[0]), Y(cur.mid[1]));
        g.lineTo(X(px), Y(py));
        g.stroke();
        g.restore();
        flush(true);
        cur = null;
        drewAt = Date.now();
    }

    if (stageEl) {
        stageEl.addEventListener('pointerdown', (e) => {
            if (!drawing() || (e.pointerType === 'mouse' && e.button !== 0)) return;
            const pt = toBoard(e);
            if (!pt || !pt.inside) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            try {
                stageEl.setPointerCapture(e.pointerId);
            } catch (err) { /* an old browser: the move events still come while over the stage */ }
            start(pt, e.pointerId);
        });
        stageEl.addEventListener('pointermove', (e) => {
            if (!cur) {
                if (drawing()) {
                    const pt = toBoard(e);
                    stageEl.style.cursor = pt && pt.inside ? 'crosshair' : '';
                } else if (stageEl.style.cursor) {
                    stageEl.style.cursor = '';
                }
                return;
            }
            if (e.pointerId !== cur.pointerId) return;
            e.preventDefault();
            const list = e.getCoalescedEvents ? e.getCoalescedEvents() : null;
            for (const ev of list && list.length ? list : [e]) {
                const pt = toBoard(ev);
                if (pt) add(pt);
            }
        });
        const up = (e) => {
            if (cur && e.pointerId === cur.pointerId) finish();
        };
        stageEl.addEventListener('pointerup', up);
        stageEl.addEventListener('pointercancel', up);
        stageEl.addEventListener('lostpointercapture', up);
        // a line drawn is not a click on a picture (the host's picture menu)
        stageEl.addEventListener('click', (e) => {
            if (Date.now() - drewAt < 450) {
                e.stopImmediatePropagation();
                e.preventDefault();
            }
        }, true);
    }

    function undo() {
        if (!canDraw()) return;
        const gid = B.mine.pop();
        if (!gid) {
            Meet.toast('info', 'Nothing of yours to take back.');
            return;
        }
        const op = { kind: 'undo', uid: Meet.uid('u'), g: gid, peer: Meet.me.peerId };
        apply(op);
        send(op);
    }
    async function clear() {
        if (!Meet.isHost()) return;
        if (B.strokes.length && !(await Meet.ask({ title: 'Clear the whiteboard?', body: 'Every drawing goes, for everyone. Save the board as a picture first if you want to keep it.', ok: 'Clear board', danger: true }))) return;
        const op = { kind: 'clear', uid: Meet.uid('c') };
        apply(op);
        send(op);
    }
    function download() {
        const name = 'whiteboard-' + new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-') + '.png';
        canvas.toBlob((blob) => {
            if (!blob) return;
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = name;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => {
                URL.revokeObjectURL(a.href);
                a.remove();
            }, 1500);
        }, 'image/png');
    }

    document.addEventListener('keydown', (e) => {
        if (!B.on || !(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z' || e.shiftKey) return;
        const el = document.activeElement;
        if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) return;
        e.preventDefault();
        undo();
    });

    // ------------------------------------------------------------------
    // The bar's button and the board's toolbar
    // ------------------------------------------------------------------

    const btn = $('mtBoardBtn');
    if (btn) btn.onclick = () => toggle();
    const bar = $('mtBoardBar');

    function render() {
        if (btn) {
            btn.classList.toggle('mt-on', B.on);
            btn.hidden = !B.on && !canShow();
        }
        document.body.classList.toggle('mt-board-draw', drawing());
        if (!bar) return;
        bar.hidden = !B.on || Meet.me.status !== 'in';
        if (bar.hidden) return;
        const draw = canDraw();
        const tool = (key, icon, label) => '<button type="button" class="mt-bb' + (B.tool === key ? ' mt-sel' : '') + '" data-wb-tool="' + key + '" title="' + esc(label) + '" aria-label="' + esc(label) + '" aria-pressed="' + (B.tool === key) + '"><i class="bx ' + icon + '"></i></button>';
        let html = '<span class="mt-bb-title"><i class="bx bx-chalkboard"></i><span>Whiteboard</span></span>';
        if (draw) {
            html += '<span class="mt-bb-group">' + tool('hand', 'bx-pointer', 'Point (no drawing)') + tool('pen', 'bx-pen', 'Pen') + tool('hl', 'bx-highlight', 'Highlighter') + tool('eraser', 'bx-eraser', 'Eraser') + '</span>';
            html += '<span class="mt-bb-group">' + COLORS.map(([c, n]) => '<button type="button" class="mt-bb-color' + (B.color === c ? ' mt-sel' : '') + '" data-wb-color="' + c + '" title="' + n + '" aria-label="' + n + '" style="--c:' + c + '"></button>').join('') + '</span>';
            html += '<span class="mt-bb-group">' + ['s', 'm', 'l'].map((k) => '<button type="button" class="mt-bb mt-bb-size' + (B.size === k ? ' mt-sel' : '') + '" data-wb-size="' + k + '" title="' + { s: 'Thin', m: 'Medium', l: 'Thick' }[k] + '" aria-label="' + { s: 'Thin', m: 'Medium', l: 'Thick' }[k] + ' line"><span class="mt-dot-' + k + '"></span></button>').join('') + '</span>';
            html += '<span class="mt-bb-group"><button type="button" class="mt-bb" data-wb="undo" title="Undo (Ctrl+Z)" aria-label="Undo my last line"><i class="bx bx-undo"></i></button>'
                + (Meet.isHost() ? '<button type="button" class="mt-bb" data-wb="clear" title="Clear the board for everyone" aria-label="Clear the board"><i class="bx bx-trash"></i></button>' : '') + '</span>';
        } else {
            html += '<span class="mt-bb-note">' + (Meet.webinar ? 'The speakers are drawing' : 'The host turned drawing off') + '</span>';
        }
        html += '<span class="mt-bb-group"><button type="button" class="mt-bb" data-wb="download" title="Save the board as a picture" aria-label="Save the board as a picture"><i class="bx bx-download"></i></button>'
            + (canShow() ? '<button type="button" class="mt-bb" data-wb="close" title="Close the whiteboard for everyone" aria-label="Close the whiteboard"><i class="bx bx-x"></i></button>' : '') + '</span>';
        bar.innerHTML = html;
    }
    if (bar) {
        bar.addEventListener('click', (e) => {
            e.stopPropagation();
            const t = e.target.closest('[data-wb-tool], [data-wb-color], [data-wb-size], [data-wb]');
            if (!t) return;
            if (t.dataset.wbTool) B.tool = t.dataset.wbTool;
            else if (t.dataset.wbColor) {
                B.color = t.dataset.wbColor;
                if (B.tool === 'hand' || B.tool === 'eraser') B.tool = 'pen';
            } else if (t.dataset.wbSize) B.size = t.dataset.wbSize;
            else if (t.dataset.wb === 'undo') undo();
            else if (t.dataset.wb === 'clear') clear();
            else if (t.dataset.wb === 'download') download();
            else if (t.dataset.wb === 'close') toggle();
            render();
        });
    }
    Meet.on('status', render);
    Meet.on('joined', render);
    render();
})();
