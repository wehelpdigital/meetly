/*
 * LemonJuice meeting room: breakout rooms (Meet.breakout).
 *
 * A host splits the meeting into small rooms for a while, then brings
 * everyone back (App\Services\Meet\MeetBreakouts keeps the rooms; every poll
 * brings them in Meet.room.breakout). Hosts set them up in the Rooms tab:
 * how many, who goes where (shared out at random, picked by the host, or
 * people choose), how long they stay open and how long people get to finish
 * when they close. While they are open:
 *
 *   - each page connects only to the people in its own room (meet-rtc asks
 *     Meet.apart), so they only see and hear each other; the main room is
 *     everyone not in a room
 *   - the stage of a room is a plain grid of its people: the host's scene
 *     (cards, media, music, the whiteboard) stays in the main room, and a
 *     host in a room can't change the stage
 *   - a chat message written in a room stays in that room (the server keeps
 *     it so); a host can write to every room at once
 *   - the bar at the top says which room I am in and how long is left, asks a
 *     host for help, and goes back to the main room when allowed
 *
 *   Meet.breakout.myRoom()        the room I am in ('' : the main room)
 *   Meet.breakout.roomOf(peerId)  someone's room
 *   Meet.breakout.inRoom()        am I in a breakout room now
 *   Meet.apart(peerId)            are they in another room than me (no connection, not on my stage)
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    if (!S || !C.api || !C.api.breakout || Meet.webinar) return;
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);

    const MINUTES = [[0, 'When I close them'], [5, 'After 5 minutes'], [10, 'After 10 minutes'], [15, 'After 15 minutes'], [20, 'After 20 minutes'], [30, 'After 30 minutes'], [45, 'After 45 minutes'], [60, 'After 1 hour']];
    const COUNTDOWNS = [[0, 'Right away'], [10, '10 seconds'], [30, '30 seconds'], [60, '1 minute'], [120, '2 minutes']];
    const MAX_ROOMS = 10;

    const B = Meet.breakout = { data: null };
    const isOpen = () => !!B.data && (B.data.state === 'open' || B.data.state === 'closing');
    const roomName = (id) => ((B.data && B.data.rooms) || []).find((r) => r.id === id)?.name || '';

    B.roomOf = function (peerId) {
        if (!isOpen()) return '';
        const id = (B.data.assign || {})[peerId] || '';
        return roomName(id) ? id : '';
    };
    B.myRoom = () => B.roomOf(Meet.me.peerId);
    B.inRoom = () => B.myRoom() !== '';
    Meet.apart = (peerId) => isOpen() && peerId !== Meet.me.peerId && B.roomOf(peerId) !== B.myRoom();

    /** A small grey tag of someone's room for the People list ('' when none). */
    B.badge = function (peerId) {
        const id = B.roomOf(peerId);
        return id ? ' <span class="badge mt-room-tag">' + esc(roomName(id)) + '</span>' : '';
    };

    const api = (action, body) => Meet.api('breakout', Object.assign({ action }, body || {})).then((d) => {
        if (d && 'breakout' in d) take(d.breakout);
        return d;
    });

    // ------------------------------------------------------------------
    // The stage of a room: a plain grid of its people (the host's scene stays in the main room)
    // ------------------------------------------------------------------

    const applyScene = S.apply.bind(S);
    let mainScene = null, plain = false;
    function plainScene(sc) {
        sc = sc || {};
        return { layout: 'auto', canvas: sc.canvas, backdrop: sc.backdrop, bgImg: sc.bgImg, themeId: sc.themeId, logo: sc.logo, names: sc.names !== false };
    }
    S.apply = function (scene) {
        mainScene = scene;
        return applyScene(plain ? plainScene(scene) : scene);
    };
    function setPlain(on) {
        if (on === plain) return;
        plain = on;
        const sc = mainScene || S.scene;
        applyScene(on ? plainScene(sc) : sc);
    }

    // ------------------------------------------------------------------
    // What the server says
    // ------------------------------------------------------------------

    let myLast = '', toldHelp = new Set();
    function take(data) {
        const was = B.data;
        if (JSON.stringify(data || null) === JSON.stringify(was || null)) return;
        B.data = data || null;
        const mine = B.myRoom();
        if (mine !== myLast) {
            const from = myLast;
            myLast = mine;
            setPlain(mine !== '');
            // connect to my new room now (not at the next poll), and the offers that came early
            if (Meet.rtc && Meet.rtc.reconcileNow) Meet.rtc.reconcileNow();
            if (Meet.rtc && Meet.rtc.unpark) Meet.rtc.unpark();
            if (mine) Meet.toast('info', 'You are in ' + roomName(mine) + ' now. Only the people in this room see and hear you.', 'Breakout room');
            else if (from) Meet.toast('info', 'You are back in the main room.', 'Breakout rooms');
            Meet.emit('breakout-moved', mine, from);
        }
        if (Meet.isHost() && data && data.help) {
            for (const h of data.help) {
                const key = h.peerId + ':' + h.at;
                if (toldHelp.has(key)) continue;
                toldHelp.add(key);
                if (!was) continue; // asks from before this page: shown in the Rooms tab only
                Meet.toast('warning', (h.name || 'Someone') + ' in ' + (roomName(h.room) || 'a room') + ' asks for a host. Open Rooms to join them.', 'Help');
            }
        }
        // people choose their room: the rooms just opened and I have none yet
        if (data && data.choose && isOpen() && !(was && was.state !== 'draft') && !mine && !Meet.isHost()) setTimeout(chooseRoom, 300);
        paintBar();
        paintChat();
        if (Meet.sideTab && Meet.sideTab() === 'rooms') render();
        Meet.emit('breakout', B.data, was);
    }
    Meet.on('room', (room) => take(room.breakout || null));
    Meet.on('status', (status) => {
        if (status !== 'in') {
            B.data = null;
            myLast = '';
            setPlain(false);
            paintBar();
        }
    });
    // a host's message to every room
    Meet.on('chat', (m) => {
        if (m && m.kind === 'broadcast' && m.peerId !== Meet.me.peerId) Meet.toast('warning', m.body, 'From ' + (m.name || 'the host') + ', to every room');
    });

    // ------------------------------------------------------------------
    // The bar at the top: which room, how long is left, help, back
    // ------------------------------------------------------------------

    const bar = $('mtBreakBar');
    function left(ms) {
        return Meet.fmt(Math.max(0, Math.ceil((ms - Meet.now()) / 1000)));
    }
    function paintBar() {
        if (!bar) return;
        const d = B.data;
        if (!isOpen() || Meet.me.status !== 'in') {
            bar.hidden = true;
            return;
        }
        const mine = B.myRoom();
        const closing = d.state === 'closing';
        const time = closing ? '<b>' + left(d.closesAt) + '</b>' : d.endsAt ? '<b>' + left(d.endsAt) + '</b> left' : '';
        let text, buttons = '';
        if (closing) {
            text = mine ? 'The rooms close in ' + time + '. You go back to the main room then.' : 'The rooms close in ' + time + '. Everyone comes back here then.';
        } else if (mine) {
            text = 'You are in <b>' + esc(roomName(mine)) + '</b>' + (time ? ' · ' + time : '');
        } else if (Meet.isHost()) {
            text = 'Breakout rooms are open: ' + d.rooms.length + ' room' + (d.rooms.length === 1 ? '' : 's') + (time ? ' · ' + time : '');
        } else {
            text = 'Breakout rooms are open. You are in the main room' + (time ? ' · ' + time : '') + '.';
        }
        if (mine && !closing && !Meet.isHost()) buttons += '<button type="button" class="btn btn-sm btn-outline-light" data-bo="help"><i class="bx bx-help-circle"></i>Ask for help</button>';
        if (mine && (d.back || Meet.isHost())) buttons += '<button type="button" class="btn btn-sm btn-outline-light" data-bo="back"><i class="bx bx-arrow-back"></i>Main room</button>';
        if (!mine && d.choose && !closing && !Meet.isHost()) buttons += '<button type="button" class="btn btn-sm btn-primary" data-bo="choose"><i class="bx bx-door-open"></i>Choose a room</button>';
        if (mine && d.choose && !closing && !Meet.isHost()) buttons += '<button type="button" class="btn btn-sm btn-outline-light" data-bo="choose">Change room</button>';
        if (Meet.isHost()) buttons += '<button type="button" class="btn btn-sm btn-primary" data-bo="panel"><i class="bx bx-grid-alt"></i>Rooms</button>';
        const html = '<i class="bx bx-grid-alt"></i><span>' + text + '</span>' + buttons;
        if (bar.innerHTML !== html) bar.innerHTML = html;
        bar.classList.toggle('mt-limit-urgent', closing);
        bar.hidden = false;
    }
    setInterval(() => {
        if (isOpen()) {
            paintBar();
            if (Meet.sideTab && Meet.sideTab() === 'rooms') paintTimes();
        }
    }, 1000);

    async function chooseRoom() {
        const d = B.data;
        if (!isOpen() || !d.choose || Meet.asking()) return;
        const count = (id) => Array.from(Meet.people.keys()).filter((p) => (d.assign || {})[p] === id).length;
        const pick = await Meet.ask({
            title: 'Choose a breakout room',
            body: 'The host lets everyone pick their room. You can change it while the rooms are open.',
            choices: d.rooms.map((r) => ({ value: r.id, label: r.name + ' (' + count(r.id) + ')', cls: r.id === B.myRoom() ? 'btn-primary' : 'btn-outline-light' })),
            cancel: 'Stay here',
        });
        if (pick) api('pick', { room: pick }).catch((e) => Meet.toast('error', e.message));
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-bo]');
        if (!b) return;
        const what = b.dataset.bo;
        if (what === 'help') api('help').then(() => Meet.toast('success', 'The hosts were asked to come to your room.')).catch((err) => Meet.toast('error', err.message));
        else if (what === 'back') api(Meet.isHost() ? 'move' : 'back', Meet.isHost() ? { peerId: Meet.me.peerId, room: '' } : {}).catch((err) => Meet.toast('error', err.message));
        else if (what === 'choose') chooseRoom();
        else if (what === 'panel' && Meet.openSide) Meet.openSide('rooms');
    });

    // the chat box says where a message goes
    function paintChat() {
        const input = $('mtChatInput');
        if (!input) return;
        const mine = B.myRoom();
        const to = mine ? 'Message ' + roomName(mine) : 'Message everyone';
        if (input.placeholder.startsWith('Message ') && input.placeholder !== to) input.placeholder = to;
    }

    // ------------------------------------------------------------------
    // The Rooms tab (hosts): set up, open, watch over, close
    // ------------------------------------------------------------------

    const pane = $('mtRooms');
    let shape = { count: 2, how: 'auto' };

    /** Everyone here but me, the first host and those on other pages that can't be moved. */
    function movable() {
        return Array.from(Meet.people.values()).filter((p) => p.peerId !== Meet.me.peerId && p.role !== 'host')
            .sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
    }
    function shuffle(list) {
        const a = list.slice();
        for (let i = a.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [a[i], a[j]] = [a[j], a[i]];
        }
        return a;
    }
    /** People shared out at random, as evenly as the rooms allow. */
    function shareOut(rooms) {
        const assign = {};
        shuffle(movable()).forEach((p, i) => (assign[p.peerId] = rooms[i % rooms.length]));
        return assign;
    }

    function draftOf(d) {
        return {
            rooms: d.rooms.map((r) => r.name),
            assign: Object.assign({}, d.assign || {}),
            choose: !!d.choose, back: d.back !== false, minutes: d.minutes || 0, countdown: d.countdown === undefined ? 60 : d.countdown,
        };
    }
    function saveDraft(change) {
        const draft = draftOf(B.data);
        change(draft);
        return api('save', { breakout: draft }).catch((e) => Meet.toast('error', e.message));
    }

    function personRow(p, d, open) {
        const current = open ? B.roomOf(p.peerId) : (d.assign || {})[p.peerId] || '';
        const options = '<option value="">Main room</option>' + d.rooms.map((r) => '<option value="' + esc(r.id) + '"' + (r.id === current ? ' selected' : '') + '>' + esc(r.name) + '</option>').join('');
        return '<div class="mt-bo-person"><span class="mt-ava" style="background:' + Meet.colorFor(p.peerId) + '">' + esc(Meet.initials(p.name)) + '</span><span class="mt-bo-name">' + esc(p.name) + (p.peerId === Meet.me.peerId ? ' (you)' : '') + '</span>'
            + '<select class="form-select form-select-sm" data-bo-move="' + esc(p.peerId) + '" aria-label="Room for ' + esc(p.name) + '">' + options + '</select></div>';
    }

    function render() {
        if (!pane) return;
        const d = B.data;
        const people = movable();
        let html = '';
        if (!d) {
            const most = Math.min(MAX_ROOMS, Math.max(2, people.length));
            shape.count = Math.min(Math.max(2, shape.count), most);
            html += '<p class="mt-bo-intro">Split the meeting into small groups for a while, then bring everyone back. Each room only sees and hears its own people.</p>'
                + '<div class="mt-sec-title">How many rooms</div>'
                + '<div class="mt-bo-count"><button type="button" class="btn btn-sm btn-outline-light" data-bo-count="-1" aria-label="One room fewer"' + (shape.count <= 1 ? ' disabled' : '') + '><i class="bx bx-minus"></i></button><b>' + shape.count + '</b>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-bo-count="1" aria-label="One more room"' + (shape.count >= MAX_ROOMS ? ' disabled' : '') + '><i class="bx bx-plus"></i></button>'
                + '<span class="mt-hint">' + (people.length ? 'about ' + Math.max(1, Math.round(people.length / shape.count)) + ' ' + (Math.round(people.length / shape.count) === 1 ? 'person' : 'people') + ' each' : 'nobody to move yet') + '</span></div>'
                + '<div class="mt-sec-title">Who goes where</div><div class="mt-bo-how">'
                + [['auto', 'Share people out at random', 'You can still move anyone after.'], ['self', 'I choose', 'Put each person in a room yourself.'], ['choose', 'Let people choose', 'Everyone picks a room when they open.']]
                    .map(([v, t, s]) => '<label class="mt-bo-opt"><input type="radio" name="mtBoHow" value="' + v + '"' + (shape.how === v ? ' checked' : '') + '><span><b>' + t + '</b><small>' + s + '</small></span></label>').join('')
                + '</div><button type="button" class="btn btn-primary w-100 mt-2" data-bo-act="setup"><i class="bx bx-grid-alt"></i>Set up the rooms</button>';
            pane.innerHTML = html;
            return;
        }
        const open = isOpen();
        const assignNow = open ? null : d.assign || {};
        const roomOf = (peerId) => (open ? B.roomOf(peerId) : (assignNow[peerId] || ''));
        const everyone = Array.from(Meet.people.values()).sort((a, b) => (a.joinedAt || 0) - (b.joinedAt || 0));
        if (open) {
            html += '<div class="mt-bo-status' + (d.state === 'closing' ? ' is-closing' : '') + '"><i class="bx bx-grid-alt"></i><span data-bo-time></span></div>';
            if ((d.help || []).length) {
                html += '<div class="mt-sec-title">Asking for a host</div>' + d.help.map((h) => '<div class="mt-bo-help"><i class="bx bx-help-circle"></i><span><b>' + esc(h.name) + '</b> in ' + esc(roomName(h.room) || 'a room') + '</span>'
                    + (h.room ? '<button type="button" class="btn btn-sm btn-primary" data-bo-join="' + esc(h.room) + '">Join</button>' : '') + '<button type="button" class="btn btn-sm btn-outline-light" data-bo-helped="' + esc(h.peerId) + '" title="Done" aria-label="Done"><i class="bx bx-check"></i></button></div>').join('');
            }
        }
        const mine = B.myRoom();
        html += '<div class="mt-bo-rooms">';
        for (const r of d.rooms) {
            const inIt = everyone.filter((p) => roomOf(p.peerId) === r.id);
            html += '<div class="mt-bo-room' + (open && mine === r.id ? ' is-mine' : '') + '"><div class="mt-bo-head">'
                + (open ? '<b>' + esc(r.name) + '</b>' : '<input class="form-control form-control-sm" maxlength="40" value="' + esc(r.name) + '" data-bo-name="' + esc(r.id) + '" aria-label="Room name">')
                + '<span class="mt-hint">' + inIt.length + '</span>'
                + (open ? (mine === r.id ? '<span class="mt-bo-here">You are here</span>' : '<button type="button" class="btn btn-sm btn-outline-light" data-bo-join="' + esc(r.id) + '">Join</button>') : (d.rooms.length > 1 ? '<button type="button" class="mt-icon-btn" data-bo-remove="' + esc(r.id) + '" title="Remove this room" aria-label="Remove this room"><i class="bx bx-x"></i></button>' : ''))
                + '</div>' + (inIt.length ? inIt.map((p) => personRow(p, d, open)).join('') : '<div class="mt-bo-empty">' + (d.choose && !open ? 'People choose when the rooms open' : 'Nobody yet') + '</div>') + '</div>';
        }
        const inMain = everyone.filter((p) => roomOf(p.peerId) === '');
        html += '<div class="mt-bo-room mt-bo-main' + (open && mine === '' ? ' is-mine' : '') + '"><div class="mt-bo-head"><b>Main room</b><span class="mt-hint">' + inMain.length + '</span>'
            + (open && mine !== '' ? '<button type="button" class="btn btn-sm btn-outline-light" data-bo-join="">Go back</button>' : open ? '<span class="mt-bo-here">You are here</span>' : '') + '</div>'
            + inMain.map((p) => personRow(p, d, open)).join('') + '</div></div>';
        if (open) {
            html += '<div class="mt-sec-title">Message every room</div><form class="mt-bo-say" data-bo-say><input class="form-control" maxlength="500" placeholder="e.g. 5 minutes left, start wrapping up" aria-label="Message every room"><button class="btn btn-primary" type="submit" aria-label="Send to every room"><i class="bx bx-send"></i></button></form>'
                + '<button type="button" class="btn btn-danger w-100 mt-3" data-bo-act="close"><i class="bx bx-exit"></i>' + (d.state === 'closing' ? 'Close them now' : 'Close the rooms') + '</button>';
        } else {
            const opt = (list, value) => list.map(([v, l]) => '<option value="' + v + '"' + (Number(value) === v ? ' selected' : '') + '>' + l + '</option>').join('');
            html += '<div class="mt-bo-tools">' + (d.rooms.length < MAX_ROOMS ? '<button type="button" class="btn btn-sm btn-outline-light" data-bo-act="add"><i class="bx bx-plus"></i>Add a room</button>' : '')
                + '<button type="button" class="btn btn-sm btn-outline-light" data-bo-act="shuffle"><i class="bx bx-shuffle"></i>Share out again</button></div>'
                + '<div class="mt-settings mt-2"><div class="mt-set-group">'
                + '<label class="form-label" for="mtBoMinutes">The rooms close</label><select class="form-select form-select-sm" id="mtBoMinutes" data-bo-opt="minutes">' + opt(MINUTES, d.minutes || 0) + '</select>'
                + '<label class="form-label mt-2" for="mtBoCountdown">Time to finish when they close</label><select class="form-select form-select-sm" id="mtBoCountdown" data-bo-opt="countdown">' + opt(COUNTDOWNS, d.countdown === undefined ? 60 : d.countdown) + '</select>'
                + '<div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" id="mtBoChoose" data-bo-opt="choose"' + (d.choose ? ' checked' : '') + '><label class="form-check-label" for="mtBoChoose">People choose their own room</label></div>'
                + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtBoBack" data-bo-opt="back"' + (d.back !== false ? ' checked' : '') + '><label class="form-check-label" for="mtBoBack">People can go back to the main room</label></div>'
                + '</div></div>'
                + '<button type="button" class="btn btn-primary w-100 mt-3" data-bo-act="open"><i class="bx bx-door-open"></i>Open the rooms</button>'
                + '<button type="button" class="btn btn-outline-light w-100 mt-2" data-bo-act="discard"><i class="bx bx-trash"></i>Delete these rooms</button>';
        }
        // keep what is being typed in a name
        const typing = document.activeElement && pane.contains(document.activeElement) && document.activeElement.matches('input[data-bo-name], .mt-bo-say input') ? document.activeElement : null;
        if (typing) return;
        pane.innerHTML = html;
        paintTimes();
    }
    function paintTimes() {
        const el = pane && pane.querySelector('[data-bo-time]');
        const d = B.data;
        if (!el || !isOpen()) return;
        el.innerHTML = d.state === 'closing' ? 'Closing: everyone is back in <b>' + left(d.closesAt) + '</b>' : 'Open' + (d.endsAt ? ' · <b>' + left(d.endsAt) + '</b> left' : ' until you close them');
    }
    Meet.on('side', (tab) => {
        if (tab === 'rooms') render();
    });
    let peopleSig = '';
    Meet.on('people', (people) => {
        const sig = Array.from(people.values()).map((p) => p.peerId + ':' + p.name + ':' + p.role).join('|');
        if (sig === peopleSig) return;
        peopleSig = sig;
        if (Meet.sideTab && Meet.sideTab() === 'rooms') render();
    });

    if (pane) {
        pane.addEventListener('click', async (e) => {
            const count = e.target.closest('[data-bo-count]');
            if (count) {
                shape.count = Math.min(MAX_ROOMS, Math.max(1, shape.count + Number(count.dataset.boCount)));
                return render();
            }
            const join = e.target.closest('[data-bo-join]');
            if (join) return api('move', { peerId: Meet.me.peerId, room: join.dataset.boJoin }).catch((err) => Meet.toast('error', err.message));
            const helped = e.target.closest('[data-bo-helped]');
            if (helped) return api('helped', { peerId: helped.dataset.boHelped }).catch(() => null);
            const remove = e.target.closest('[data-bo-remove]');
            if (remove) {
                return saveDraft((dr) => {
                    const ids = B.data.rooms.map((r) => r.id);
                    const at = ids.indexOf(remove.dataset.boRemove);
                    dr.rooms.splice(at, 1);
                    // rooms are numbered by their place: everyone after the removed one moves up a number
                    const next = {};
                    for (const [peer, id] of Object.entries(dr.assign)) {
                        const i = ids.indexOf(id);
                        if (i !== at && i >= 0) next[peer] = 'r' + (i > at ? i : i + 1);
                    }
                    dr.assign = next;
                });
            }
            const act = e.target.closest('[data-bo-act]');
            if (!act) return;
            const what = act.dataset.boAct;
            if (what === 'setup') {
                const ids = Array.from({ length: shape.count }, (_, i) => 'r' + (i + 1));
                return api('save', { breakout: { rooms: ids.map((_, i) => 'Room ' + (i + 1)), assign: shape.how === 'auto' ? shareOut(ids) : {}, choose: shape.how === 'choose', back: true, minutes: 0, countdown: 60 } })
                    .catch((err) => Meet.toast('error', err.message));
            }
            if (what === 'add') return saveDraft((dr) => dr.rooms.push('Room ' + (dr.rooms.length + 1)));
            if (what === 'shuffle') return saveDraft((dr) => (dr.assign = shareOut(B.data.rooms.map((r) => r.id))));
            if (what === 'open') {
                const placed = Object.keys(B.data.assign || {}).filter((p) => Meet.people.has(p)).length;
                if (!placed && !B.data.choose && !(await Meet.ask({ title: 'Open the rooms with nobody in them?', body: 'Nobody has a room yet: move people into the rooms first, or let them choose.', ok: 'Open them' }))) return;
                return api('open').catch((err) => Meet.toast('error', err.message));
            }
            if (what === 'close') {
                const d = B.data;
                const now = d.state === 'closing' || !d.countdown;
                if (!(await Meet.ask({ title: now ? 'Close the rooms now?' : 'Close the rooms?', body: now ? 'Everyone comes back to the main room right away.' : 'Everyone gets ' + COUNTDOWNS.find(([v]) => v === d.countdown)[1] + ' to finish, then comes back to the main room.', ok: 'Close them' }))) return;
                return api('close').catch((err) => Meet.toast('error', err.message));
            }
            if (what === 'discard') {
                if (!(await Meet.ask({ title: 'Delete these rooms?', body: 'You can set up new ones at any time.', ok: 'Delete', danger: true }))) return;
                return api('discard').catch((err) => Meet.toast('error', err.message));
            }
        });
        pane.addEventListener('change', (e) => {
            const el = e.target;
            if (el.name === 'mtBoHow') {
                shape.how = el.value;
                return;
            }
            if (el.dataset.boMove !== undefined) {
                const peerId = el.dataset.boMove;
                if (isOpen()) return api('move', { peerId, room: el.value }).catch((err) => Meet.toast('error', err.message));
                return saveDraft((dr) => {
                    if (el.value) dr.assign[peerId] = el.value;
                    else delete dr.assign[peerId];
                });
            }
            if (el.dataset.boName !== undefined) {
                const at = B.data.rooms.findIndex((r) => r.id === el.dataset.boName);
                return saveDraft((dr) => (dr.rooms[at] = el.value.trim() || 'Room ' + (at + 1)));
            }
            if (el.dataset.boOpt) {
                const key = el.dataset.boOpt;
                return saveDraft((dr) => (dr[key] = el.type === 'checkbox' ? el.checked : Number(el.value)));
            }
        });
        pane.addEventListener('submit', (e) => {
            const form = e.target.closest('[data-bo-say]');
            if (!form) return;
            e.preventDefault();
            const input = form.querySelector('input');
            const body = input.value.trim();
            if (!body) return;
            api('broadcast', { body }).then(() => {
                input.value = '';
                Meet.toast('success', 'Sent to every room.');
                Meet.pollSoon();
            }).catch((err) => Meet.toast('error', err.message));
        });
    }

    // the Rooms button and tab: hosts of a meeting that holds more than two people
    function paintButton() {
        const btn = $('mtRoomsBtn'), tab = document.querySelector('#mtTabs [data-tab="rooms"]');
        const show = Meet.isHost() && Number((Meet.room.settings || {}).maxPeople || 0) > 2;
        if (btn) {
            btn.hidden = !show;
            btn.classList.toggle('mt-on', isOpen() || (Meet.sideTab && Meet.sideTab() === 'rooms'));
        }
        // the tab shows only while it is open (the Rooms button and the bar open it): the strip holds many tabs
        if (tab) tab.parentElement.hidden = !show || !(Meet.sideTab && Meet.sideTab() === 'rooms');
        if (!show && Meet.sideTab && Meet.sideTab() === 'rooms') Meet.openSide(null);
    }
    Meet.on('room', paintButton);
    Meet.on('role', paintButton);
    Meet.on('side', paintButton);
    const btn = $('mtRoomsBtn');
    if (btn) btn.onclick = () => Meet.openSide && Meet.openSide(Meet.sideTab() === 'rooms' ? null : 'rooms');
})();
