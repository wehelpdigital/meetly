/*
 * Meetly meeting room: the comments (window.Meet.comments; the room's owner).
 * While the meeting is live on Facebook or YouTube, their comments come back
 * here (the server reads them: MeetCommentsController) next to the meeting's
 * own chat, in the side panel's Comments tab and in a window of their own for
 * a second screen (BroadcastChannel "meetly-comments-{code}").
 *
 * The host puts one on the screen (or lets new ones show by themselves, one
 * after another): everyone sees it, and it is in the recording and the live
 * video. Banned words keep a comment off the screen, and out of the chat.
 * Facebook and YouTube comments can also go into the meeting's chat, for
 * everyone here (the server does it: scene.social.toChat).
 *
 * The room's stage JSON (meet-stage.js) gains:
 *
 *   comment: {key, src: youtube|facebook|meetly, name, body, pic, at, until (0: until hidden), out?,
 *             style: card|bubble|strip, look, anim, pos, size}                    the one on screen
 *   social:  {auto, from: [sources], style, look, anim, pos, size, dur, toChat, banned: [words]}   the host's choices
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const O = Meet.onscreen;
    if (!S || !O) return;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const cfg = C.comments || null;

    const STYLES = [['card', 'Card'], ['bubble', 'Speech bubble'], ['strip', 'Strip across the bottom']];
    const DURS = [[8, '8 seconds'], [12, '12 seconds'], [20, '20 seconds'], [0, 'Until I hide it']];
    const SOURCES = { youtube: 'YouTube', facebook: 'Facebook', meetly: 'This meeting’s chat' };
    const ICON = { youtube: 'bx bxl-youtube', facebook: 'bx bxl-facebook-circle', meetly: 'bx bx-chat' };
    const DEFAULT = { auto: false, from: ['youtube', 'facebook', 'meetly'], style: 'card', look: 'light', anim: 'rise', pos: 'bl', size: 'm', dur: 12, toChat: false, banned: [] };
    const BANNED_MAX = 200, BANNED_LENGTH = 40;

    const social = (sc) => Object.assign({}, DEFAULT, (sc || S.scene).social || {});

    // ------------------------------------------------------------------
    // Banned words: whole words or phrases, whatever their capitals
    // ------------------------------------------------------------------

    let bannedKey = '', bannedRe = null;
    /** Has $text a banned word ($list, or the room's and its owner's: Settings > Chat)? */
    function banned(text, list) {
        list = (C.bannedWords || []).concat(list || social().banned || []);
        const key = list.join('\n');
        if (key !== bannedKey) {
            bannedKey = key;
            const parts = list.map((w) => String(w).toLowerCase().trim()).filter(Boolean).map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
            try {
                bannedRe = parts.length ? new RegExp('(?<![\\p{L}\\p{N}])(?:' + parts.join('|') + ')(?![\\p{L}\\p{N}])', 'u') : null;
            } catch (e) {
                bannedRe = parts.length ? new RegExp('(?:' + parts.join('|') + ')') : null; // an older browser: anywhere in the text
            }
        }
        return !!bannedRe && bannedRe.test(String(text || '').toLowerCase());
    }
    /** "word, another word" or one per line → a clean list. */
    function parseBanned(text) {
        const seen = new Set();
        return String(text || '').split(/[\n,]+/).map((w) => w.trim().toLowerCase()).filter((w) => w && w.length <= BANNED_LENGTH && !seen.has(w) && seen.add(w)).slice(0, BANNED_MAX);
    }

    // ------------------------------------------------------------------
    // Drawing the one on screen (design pixels: a 720-high stage, scaled)
    // ------------------------------------------------------------------

    /** The platform's little mark: YouTube's red play button, Facebook's blue f, the meeting's chat bubble. */
    function badge(g, x, y, d, src) {
        g.save();
        g.beginPath();
        g.arc(x + d / 2, y + d / 2, d / 2 + 2, 0, Math.PI * 2);
        g.fillStyle = '#ffffff';
        g.fill();
        if (src === 'youtube') {
            S.rr(g, x, y + d * 0.16, d, d * 0.68, d * 0.2);
            g.fillStyle = '#ff0033';
            g.fill();
            g.beginPath();
            g.moveTo(x + d * 0.4, y + d * 0.33);
            g.lineTo(x + d * 0.68, y + d * 0.5);
            g.lineTo(x + d * 0.4, y + d * 0.67);
            g.closePath();
            g.fillStyle = '#ffffff';
            g.fill();
        } else if (src === 'facebook') {
            g.beginPath();
            g.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2);
            g.fillStyle = '#1877f2';
            g.fill();
            g.fillStyle = '#ffffff';
            g.font = S.font(800, d * 0.78);
            g.textAlign = 'center';
            g.textBaseline = 'alphabetic';
            g.fillText('f', x + d * 0.56, y + d * 0.92);
        } else {
            const b = Meet.brandColors ? Meet.brandColors() : {};
            g.beginPath();
            g.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2);
            g.fillStyle = b.primary || '#ffd43b';
            g.fill();
            g.fillStyle = O.inkOn(b.primary || '#ffd43b');
            S.rr(g, x + d * 0.24, y + d * 0.27, d * 0.52, d * 0.36, d * 0.1);
            g.fill();
            g.beginPath();
            g.moveTo(x + d * 0.36, y + d * 0.6);
            g.lineTo(x + d * 0.34, y + d * 0.76);
            g.lineTo(x + d * 0.52, y + d * 0.6);
            g.closePath();
            g.fill();
        }
        g.restore();
    }

    /** boxW: the width (design pixels) of the Studio box it is in, for the strip (else: across the stage). */
    function layout(g, c, boxW) {
        const style = c.style || 'card';
        if (style === 'strip') {
            g.font = S.font(600, 26);
            const w = boxW ? clamp(boxW, 420, 1400) : Math.min(S.W * 0.9 / (S.H / 720), 1080);
            return { style, w, h: 104, lines: [O.fit(g, c.body, w - 150)], av: { x: 20, y: 20, d: 64 }, tx: 104 };
        }
        const w = style === 'bubble' ? 600 : 560;
        const tx = style === 'bubble' ? 30 : 92;
        g.font = S.font(600, 25);
        const lines = O.wrap(g, c.body, w - tx - 26, 3);
        const h = Math.max(style === 'bubble' ? 96 : 92, 62 + lines.length * 33 + 14);
        return { style, w, h, lines, av: style === 'bubble' ? null : { x: 18, y: 18, d: 58 }, tx };
    }

    function drawBody(g, c, L, Pal, local) {
        const nameY = L.style === 'strip' ? 46 : 42;
        if (L.style === 'bubble') {
            // the speech bubble with its tail down to the left, the picture outside it
            g.save();
            g.shadowColor = 'rgba(0,0,0,.32)';
            g.shadowBlur = 26;
            g.shadowOffsetY = 8;
            g.fillStyle = Pal.card;
            S.rr(g, 0, 0, L.w, L.h, 26);
            g.fill();
            g.beginPath();
            g.moveTo(34, L.h - 2);
            g.lineTo(18, L.h + 26);
            g.lineTo(70, L.h - 2);
            g.closePath();
            g.fill();
            g.restore();
            O.avatar(g, -6, L.h + 14, 52, c.pic, c.name, Pal.tag);
            badge(g, 34, L.h + 46, 22, c.src);
        } else {
            O.panel(g, L.w, L.h, L.style === 'strip' ? 20 : 22, Pal);
            if (L.style === 'strip') {
                // a band of the platform's colour down the left side
                const band = c.src === 'youtube' ? '#ff0033' : c.src === 'facebook' ? '#1877f2' : Pal.tag;
                g.save();
                S.rr(g, 0, 0, L.w, L.h, 20);
                g.clip();
                g.fillStyle = band;
                g.fillRect(0, 0, 8, L.h);
                g.restore();
            }
            O.avatar(g, L.av.x, L.av.y, L.av.d, c.pic, c.name, Pal.tag);
            const bd = Math.round(L.av.d * 0.4);
            badge(g, L.av.x + L.av.d - bd + 4, L.av.y + L.av.d - bd + 4, bd, c.src);
        }
        O.sheen(g, L.w, L.h, local);
        g.textAlign = 'left';
        g.textBaseline = 'alphabetic';
        g.font = S.font(800, 21);
        g.fillStyle = Pal.sub;
        g.fillText(O.fit(g, c.name || 'Someone', L.w - L.tx - 26), L.tx, nameY);
        g.font = S.font(600, L.style === 'strip' ? 26 : 25);
        g.fillStyle = Pal.ink;
        L.lines.forEach((line, i) => g.fillText(line, L.tx, nameY + 34 + i * 33));
    }

    /**
     * Paints the comment on screen at stage time t: in its usual spot, or as big as box allows in the middle
     * of it (a Studio scene's Comment source: stage pixels [x, y, w, h]). Says whether there was one to paint.
     */
    S.drawComment = function (g, t, box) {
        const c = S.scene.comment;
        if (!c || !c.body || !(t >= (Number(c.at) || 0) - 0.05)) return false;
        const end = c.out ? Number(c.out) : c.until ? Number(c.until) : 0;
        if (end && t > end + 0.6) return false;
        const unit = S.H / 720;
        let k = unit * (O.SCALE[c.size] || 1);
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        const L = layout(g, c, box ? box[2] / unit : 0);
        let pos = O.POS.some(([v]) => v === c.pos) ? c.pos : 'bl';
        if (L.style === 'strip') pos = pos.charAt(0) === 't' ? 'tc' : pos === 'c' ? 'c' : 'bc';
        // the bubble's picture hangs under it: room for it
        const extra = L.style === 'bubble' ? 70 : 0;
        let at;
        if (box) {
            k = Math.max(0.05, Math.min(box[2] / L.w, box[3] / (L.h + extra)));
            at = { x: box[0] + (box[2] - L.w * k) / 2, y: box[1] + (box[3] - (L.h + extra) * k) / 2 };
            // it comes in from the nearer side
            const cx = (box[0] + box[2] / 2) / S.W, cy = (box[1] + box[3] / 2) / S.H;
            pos = (cy < 0.5 ? 't' : 'b') + (cx < 0.4 ? 'l' : cx > 0.6 ? 'r' : 'c');
        }
        const wPx = L.w * k, hPx = (L.h + extra) * k;
        if (!at) at = O.place(pos, wPx, hPx, unit);
        const local = t - (Number(c.at) || 0);
        const enter = clamp(local / 0.6, 0, 1), leave = end ? clamp((t - end) / 0.5, 0, 1) : 0;
        const m = O.motion(c.anim || 'rise', pos, enter, leave);
        g.globalAlpha *= m.alpha;
        g.translate(at.x + wPx / 2 + m.dx * wPx, at.y + hPx / 2 + m.dy * hPx);
        if (m.rot) g.rotate(m.rot);
        g.scale(k * m.sx, k * m.sy);
        g.translate(-L.w / 2, -(L.h + extra) / 2);
        drawBody(g, c, L, O.palette(c.look), local);
        g.restore();
        return true;
    };

    // a Studio scene can place it (source "Comment"): where it shows and how big, instead of Where and Size
    const SC = Meet.scenes;
    if (SC && SC.register) {
        SC.register('comment', {
            label: 'Comment', icon: 'bx-comment-detail', add: true,
            waiting: 'shows a comment you put on the screen',
            defaults: () => ({ x: 0.03, y: 0.66, w: 0.46, h: 0.27 }),
            draw(g, it, box, ctx) {
                if (!S.drawComment(g, ctx.t, box)) ctx.f.missing.add(it.id);
            },
        });
    }

    if (!cfg) {
        Meet.comments = null;
        return;
    }

    // ------------------------------------------------------------------
    // The comments: Facebook and YouTube from the server, the meeting's chat from here
    // ------------------------------------------------------------------

    const CM = Meet.comments = { items: new Map(), stream: null, viewers: [], problems: [], unread: 0, filter: 'all' };
    let after = 0, primed = false, polling = false, pollTimer = null, queue = [];
    let chatReadyAt = Infinity; // the chat's history comes first, once in: it does not show by itself

    function add(c, fresh) {
        if (CM.items.has(c.key)) return false;
        CM.items.set(c.key, c);
        if (CM.items.size > 400) CM.items.delete(CM.items.keys().next().value);
        if (fresh) {
            const so = social();
            if (so.auto && (so.from || []).includes(c.source) && !c.hidden && !banned(c.body) && !c.mine) {
                queue.push(c);
                if (queue.length > 6) queue.shift(); // a busy chat: the newest ones
            }
            if (Meet.sideTab() !== 'comments' && c.source !== 'meetly') {
                CM.unread++;
                badgeCount();
            }
        }
        return true;
    }

    async function poll() {
        if (polling || !window.Studio) return;
        polling = true;
        try {
            const d = (await Studio.api('GET', cfg.url + '?after=' + after)).data || {};
            CM.stream = d.stream || null;
            CM.viewers = d.viewers || [];
            CM.problems = d.problems || [];
            let n = 0;
            for (const c of d.comments || []) {
                after = Math.max(after, c.id);
                if (add({ key: 's' + c.id, source: c.platform, name: c.name, body: c.body, picture: c.picture, at: c.at, hidden: !!c.hidden, code: c.code, sent: c.sent }, primed)) n++;
            }
            primed = true;
            render(n > 0);
        } catch (e) {
            /* the next time */
        } finally {
            polling = false;
            schedule();
        }
    }
    let popout = 0; // when the window of its own said hello last
    function schedule() {
        clearTimeout(pollTimer);
        if (Meet.me.status !== 'in') return;
        const live = Meet.live && Meet.live.running();
        const looking = Meet.sideTab() === 'comments' || Date.now() - popout < 60000;
        const every = live ? 4000 : looking ? 15000 : 0;
        if (every) pollTimer = setTimeout(poll, every);
    }
    Meet.on('live-state', () => {
        schedule();
        if (Meet.live.running()) setTimeout(poll, 3000);
    });
    Meet.on('status', (s) => {
        if (s !== 'in') return;
        chatReadyAt = Date.now() + 4000;
        setTimeout(poll, 2000);
    });

    Meet.on('chat', (m) => {
        if (!m || m.to || m.kind === 'system' || m.kind === 'file' || m.kind === 'social' || !m.body) return; // private messages never go on the screen
        const key = 'm' + (m.uid || m.id);
        const mine = m.peerId && m.peerId === Meet.me.peerId;
        const c = { key, source: 'meetly', name: m.name || 'Someone', body: String(m.body), at: m.at || Meet.now(), mine };
        if (!add(c, Date.now() > chatReadyAt)) return;
        send({ type: 'chat', message: { id: m.uid || m.id, name: c.name, body: c.body, at: c.at, hidden: banned(c.body) } });
        renderSoon();
    });

    // ------------------------------------------------------------------
    // On the screen: one at a time
    // ------------------------------------------------------------------

    function onScreen() {
        const c = S.scene.comment;
        return c && c.body && !c.out && !(c.until && Meet.stageT() > c.until) ? c : null;
    }
    function show(c) {
        if (!c || !Meet.isHost() || banned(c.body)) return;
        const so = social();
        const dur = so.auto && !so.dur ? 12 : Number(so.dur) || 0;
        Meet.editScene((sc) => {
            const t = Meet.stageT() + 0.1;
            sc.comment = {
                key: c.key, src: c.source, name: String(c.name || '').slice(0, 80), body: String(c.body).slice(0, 280), pic: c.picture || '',
                at: Math.round(t * 100) / 100, until: dur ? Math.round((t + dur) * 100) / 100 : 0,
                style: so.style, look: so.look, anim: so.anim, pos: so.pos, size: so.size,
            };
        });
    }
    function hide() {
        if (!S.scene.comment) return;
        Meet.editScene((sc) => {
            if (sc.comment && !sc.comment.out) sc.comment.out = Math.round(Meet.stageT() * 100) / 100;
        });
    }
    // new ones by themselves: the next once the last one went
    setInterval(() => {
        const so = social();
        if (!so.auto || !queue.length || !Meet.isHost() || Meet.me.status !== 'in') {
            if (!so.auto) queue = [];
            return;
        }
        if (onScreen()) return;
        const c = queue.shift();
        if (!banned(c.body)) show(c);
    }, 1000);

    function setSocial(patch) {
        Meet.editScene((sc) => {
            sc.social = Object.assign({}, DEFAULT, sc.social || {}, patch);
            // the one on screen takes the new look at once
            const look = ['style', 'look', 'anim', 'pos', 'size'].filter((k) => k in patch);
            if (sc.comment && !sc.comment.out && look.length) for (const k of look) sc.comment[k] = patch[k];
            // a comment that now has a banned word leaves the screen
            if (patch.banned && sc.comment && !sc.comment.out && banned(sc.comment.body, patch.banned)) sc.comment.out = Math.round(Meet.stageT() * 100) / 100;
        });
    }

    // ------------------------------------------------------------------
    // The window of its own (a second screen)
    // ------------------------------------------------------------------

    const channel = 'BroadcastChannel' in window ? new BroadcastChannel('meetly-comments-' + C.code) : null;
    function send(msg) {
        if (channel) {
            try {
                channel.postMessage(msg);
            } catch (e) { /* closed */ }
        }
    }
    let lastShown = null;
    if (channel) {
        channel.onmessage = (e) => {
            const m = e.data || {};
            if (m.type === 'hello') {
                popout = Date.now();
                for (const c of CM.items.values()) if (c.source === 'meetly') send({ type: 'chat', message: { id: c.key.slice(1), name: c.name, body: c.body, at: c.at, hidden: banned(c.body) } });
                const on = onScreen();
                send({ type: 'shown', key: on ? on.key : null });
                schedule();
            } else if (m.type === 'show' && m.comment) {
                popout = Date.now();
                const c = CM.items.get(m.comment.key) || m.comment;
                if (banned(c.body)) Meet.toast('warning', 'That comment has a banned word: it stays off the screen.');
                else show(c);
            } else if (m.type === 'hide') {
                hide();
            }
        };
    }
    Meet.on('scene-applied', () => {
        const on = onScreen();
        const key = on ? on.key : null;
        if (key !== lastShown) {
            lastShown = key;
            send({ type: 'shown', key });
            renderSoon();
        }
    });

    // ------------------------------------------------------------------
    // The Comments tab
    // ------------------------------------------------------------------

    const $ = (id) => document.getElementById(id);
    function badgeCount() {
        const b = $('mtCmCount');
        if (!b) return;
        b.textContent = CM.unread > 99 ? '99+' : String(CM.unread);
        b.hidden = CM.unread <= 0;
    }
    CM.open = function () {
        const tab = document.querySelector('#mtTabs [data-tab="comments"]');
        if (tab) tab.click();
    };

    function row(c, on) {
        const hidden = c.hidden || banned(c.body);
        const time = c.at ? new Date(c.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '';
        const pic = c.picture ? '<img src="' + esc(c.picture) + '" alt="" referrerpolicy="no-referrer" loading="lazy">' : '<span class="mt-cm-av">' + esc(String(c.name || '?').trim().charAt(0).toUpperCase() || '?') + '</span>';
        const tags = (hidden ? '<span class="mt-cm-tag is-warn">Banned word: hidden</span>' : '')
            + (c.code ? '<span class="mt-cm-tag">Asked for ' + esc(c.code) + (c.sent === 'dm' ? ' · link sent privately' : c.sent === 'reply' ? ' · link sent' : c.sent === 'again' ? ' · asked again' : '') + '</span>' : '');
        const act = hidden ? '' : on ? '<button type="button" class="btn btn-sm btn-danger" data-cm="hide" title="Take it off the screen"><i class="bx bx-hide"></i></button>'
            : '<button type="button" class="btn btn-sm btn-outline-light" data-cm-show="' + esc(c.key) + '" title="Show it on the screen"' + (Meet.me.status === 'in' ? '' : ' disabled') + '><i class="bx bx-show"></i></button>';
        return '<div class="mt-cm' + (hidden ? ' is-hidden' : '') + (on ? ' is-on' : '') + '">' + pic
            + '<div class="mt-cm-main"><div class="mt-cm-who"><i class="' + ICON[c.source] + ' is-' + c.source + '" title="' + esc(SOURCES[c.source]) + '"></i><b>' + esc(c.mine ? 'You' : c.name) + '</b><small>' + esc(time) + '</small></div>'
            + '<div class="mt-cm-body">' + esc(c.body) + '</div>' + (tags ? '<div class="mt-cm-tags">' + tags + '</div>' : '') + '</div>' + act + '</div>';
    }

    function settingsHtml() {
        const so = social();
        const sel = (key, label, list, cur) => '<div class="col-6"><label class="form-label small" for="mtCm' + key + '">' + label + '</label><select class="form-select form-select-sm" id="mtCm' + key + '" data-cm-set="' + key + '">' + O.opts(list, cur) + '</select></div>';
        const from = so.from || [];
        return '<label class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" data-cm-set="auto"' + (so.auto ? ' checked' : '') + '><span class="form-check-label small">Show new comments on the screen by themselves, one after another</span></label>'
            + (so.auto ? '<div class="mt-cm-from small">' + Object.keys(SOURCES).map((k) => '<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-cm-from="' + k + '"' + (from.includes(k) ? ' checked' : '') + '><span class="form-check-label"><i class="' + ICON[k] + '"></i> ' + esc(SOURCES[k]) + '</span></label>').join('') + '</div>' : '')
            + '<div class="row g-2 mt-1">' + sel('style', 'Style', STYLES, so.style) + sel('look', 'Colours', O.LOOKS, so.look)
            + sel('anim', 'Comes in', O.ANIMS, so.anim) + sel('pos', 'Where', O.POS, so.pos)
            + sel('size', 'Size', O.SIZES, so.size) + sel('dur', 'Stays', DURS, so.dur) + '</div>'
            + '<div class="small text-secondary mt-1">To put it exactly where you want and make it bigger or smaller, add a <b>Comment</b> source to a scene in the Studio.</div>'
            + '<label class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" data-cm-set="toChat"' + (so.toChat ? ' checked' : '') + '><span class="form-check-label small">Put Facebook and YouTube comments in this meeting’s chat, so everyone here can read them</span></label>'
            + '<label class="form-label small mt-3" for="mtCmBanned">Banned words for this room <span class="text-secondary">(never on the screen; covered in the chat)</span></label>'
            + '<textarea class="form-control form-control-sm" id="mtCmBanned" data-cm-banned="1" rows="2" maxlength="6000" placeholder="One per line, or with commas">' + esc((so.banned || []).join(', ')) + '</textarea>'
            + '<div class="small text-secondary mt-1">Whole words, whatever their capitals. A comment with one stays here, faded, and never shows. Your account’s list (Settings › Chat) counts too.</div>';
    }

    function headHtml() {
        const s = CM.stream, live = s && s.status === 'live';
        const on = onScreen();
        let h = '<div class="mt-cm-head"><span class="mt-cm-state' + (live ? ' is-live' : '') + '">' + (live ? 'LIVE' : s ? 'Live video ended' : 'Not live') + '</span>'
            + CM.viewers.map((v) => '<span class="mt-cm-viewers" title="' + esc(v.name) + '"><i class="' + (ICON[v.platform] || 'bx bx-broadcast') + '"></i> ' + Number(v.now || 0).toLocaleString() + '</span>').join('')
            + '<button type="button" class="btn btn-sm btn-outline-light ms-auto" data-cm="pop" title="Open them in a window of their own, for a second screen"><i class="bx bx-window-open"></i> Pop out</button></div>';
        if (!s) h += '<div class="small text-secondary mb-2">Facebook and YouTube comments show here while you are live (Studio › Go live), with this meeting’s chat.</div>';
        h += CM.problems.map((p) => '<div class="mt-cm-problem"><i class="bx bx-error"></i> ' + esc(p) + '</div>').join('');
        if (on) {
            h += '<div class="mt-cm-onair"><i class="' + (ICON[on.src] || 'bx bx-chat') + '"></i><span><small>On the screen</small><b>' + esc(on.name) + '</b> ' + esc(on.body) + '</span>'
                + '<button type="button" class="btn btn-sm btn-danger" data-cm="hide"><i class="bx bx-hide"></i> Hide</button></div>';
        }
        return h;
    }

    let setOpen = false;
    function render(newOnes) {
        const box = $('mtComments');
        if (!box) return;
        if (!box.firstChild) {
            box.innerHTML = '<div id="mtCmHead"></div>'
                + '<details class="mt-cm-set" id="mtCmSet"><summary class="small"><i class="bx bx-cog"></i> On the screen, banned words, chat</summary><div id="mtCmSetBody"></div></details>'
                + '<div class="mt-cm-filters" role="group" aria-label="Show">' + [['all', 'All', 'bx bx-list-ul'], ['youtube', 'YouTube', ICON.youtube], ['facebook', 'Facebook', ICON.facebook], ['meetly', 'Chat', ICON.meetly]]
                    .map(([k, l, i]) => '<button type="button" class="btn btn-sm" data-cm-filter="' + k + '" aria-pressed="' + (CM.filter === k) + '"><i class="' + i + '"></i> ' + l + '</button>').join('') + '</div>'
                + '<div class="mt-cm-list" id="mtCmList" aria-live="polite"></div>';
            $('mtCmSet').addEventListener('toggle', () => {
                setOpen = $('mtCmSet').open;
                if (setOpen) $('mtCmSetBody').innerHTML = settingsHtml();
            });
        }
        $('mtCmHead').innerHTML = headHtml();
        const sb = $('mtCmSetBody');
        if (setOpen && !sb.contains(document.activeElement)) sb.innerHTML = settingsHtml();
        const list = $('mtCmList');
        const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
        const on = onScreen();
        const rows = Array.from(CM.items.values()).filter((c) => CM.filter === 'all' || c.source === CM.filter).sort((a, b) => (a.at || 0) - (b.at || 0)).slice(-200);
        list.innerHTML = rows.length ? rows.map((c) => row(c, on && on.key === c.key)).join('')
            : '<div class="mt-cm-empty"><i class="bx bx-comment-detail"></i>' + (CM.filter === 'all' ? 'No comments yet.' : 'None from ' + esc(SOURCES[CM.filter]) + ' yet.') + '</div>';
        if (atBottom || newOnes === 'jump') list.scrollTop = list.scrollHeight;
    }
    let renderTimer = null;
    function renderSoon() {
        if (Meet.sideTab() !== 'comments') return;
        clearTimeout(renderTimer);
        renderTimer = setTimeout(() => render(false), 120);
    }

    // the tab opens: read at once, everything seen
    const tabBtn = document.querySelector('#mtTabs [data-tab="comments"]');
    if (tabBtn) {
        tabBtn.addEventListener('click', () => setTimeout(() => {
            CM.unread = 0;
            badgeCount();
            render('jump');
            poll();
        }, 0));
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-cm], [data-cm-show], [data-cm-filter]');
        if (!b) return;
        const d = b.dataset;
        if (d.cmShow) show(CM.items.get(d.cmShow));
        else if (d.cmFilter) {
            CM.filter = d.cmFilter;
            document.querySelectorAll('[data-cm-filter]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
            render('jump');
        } else if (d.cm === 'hide') hide();
        else if (d.cm === 'pop') {
            const w = window.open(cfg.window, 'meetly-comments-' + C.code, 'popup,width=520,height=820');
            if (!w) Meet.toast('warning', 'Your browser blocked the window. Allow pop-ups for LemonJuice, then try again.');
            popout = Date.now();
            schedule();
        }
    });
    document.addEventListener('change', (e) => {
        const d = e.target.dataset || {};
        if (d.cmSet) {
            const k = d.cmSet;
            const v = e.target.type === 'checkbox' ? e.target.checked : k === 'dur' ? Number(e.target.value) || 0 : e.target.value;
            setSocial({ [k]: v });
            if (k === 'auto') {
                queue = [];
                $('mtCmSetBody').innerHTML = settingsHtml();
                if (v) Meet.toast('info', 'New comments now show by themselves. Banned words never do.');
            }
            if (k === 'toChat' && v) Meet.toast('info', 'New Facebook and YouTube comments go into this meeting’s chat.');
        } else if (d.cmFrom) {
            const from = new Set(social().from || []);
            if (e.target.checked) from.add(d.cmFrom);
            else from.delete(d.cmFrom);
            setSocial({ from: Array.from(from) });
        } else if (d.cmBanned) {
            const list = parseBanned(e.target.value);
            setSocial({ banned: list });
            e.target.value = list.join(', ');
            render(false);
        }
    });

    Meet.on('scene-applied', () => {
        // the banned words changed elsewhere (a co-host): the list fades the right ones
        const key = (social().banned || []).join('\n');
        if (key !== bannedKey) renderSoon();
    });
})();
