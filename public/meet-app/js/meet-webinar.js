/*
 * Meetly meeting room: webinars (mode "webinar").
 *
 * Up to C.webinar.seats people are on the stage: hosts, co-hosts and the
 * guests they bring up. They talk to each other like in any meeting.
 * Everyone else joins the audience with just a name (no camera or microphone
 * check): their page plays the broadcast (meet-watch.js, sent by the owner's
 * page: meet-cast.js), and they can chat, react and raise a hand.
 *
 * Coming up to talk: a host lets a raised hand up (or the server does, with
 * settings.autoStage), the guest says yes, and their page connects to the
 * stage. When the stage is full they are "next" and get the first free seat.
 * The server runs the line (App\Services\Meet\WebinarStage, POST stage). The
 * owner's page keeps it moving: a guest who came up by raising a hand and has
 * been quiet for two minutes while others wait is told so, and goes back.
 *
 *   Meet.canSpeak()        may I use my mic, camera and screen now
 *   Meet.isOffStage(p)     the stage leaves this person out (meet-stage.js)
 *   Meet.webinarHand(on)   meet-ui's hand button in a webinar (true: handled)
 *   Meet.webinarPeople(people, personActions)
 *                          the People panel's list: Hosts · On stage ·
 *                          Raised hands · Audience (null: not a webinar)
 *   Meet.personName(peerId)  also for someone in the audience
 *   events: 'can-speak' (on) when that changes
 *
 * The audience's bar is just chat, reactions, the hand and leave
 * (body.mt-audience, meet-webinar.css).
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const M = Meet.media;
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);
    const W = Meet.webinarState = { on: !!Meet.webinar, me: null, queue: [], list: [] };
    const seats = (C.webinar && C.webinar.seats) || 10;
    const isHostRole = (p) => p.role === 'host' || p.role === 'cohost';

    Meet.canSpeak = function () {
        if (!W.on || Meet.isHost()) return true;
        if (Meet.me.status === 'new') return !Meet.audienceFirst; // not in yet: the owner tries out their camera, a guest does not
        return !!(W.me && W.me.canPublish);
    };
    Meet.isOffStage = function (p) {
        if (!W.on || !p) return false;
        const self = p.peerId === Meet.me.peerId;
        if (isHostRole(self ? Meet.me : p)) return false;
        const stage = self ? W.me && W.me.stage : p.stage;
        return stage !== 'on' && stage !== 'host';
    };
    Meet.webinarHand = () => false;
    Meet.webinarPeople = () => null;
    Meet.personName = function (id) {
        const p = Meet.people.get(id) || W.queue.concat(W.list).find((x) => x.peerId === id);
        return p ? p.name : '';
    };
    if (!W.on) return;

    document.body.classList.add('mt-webinar');

    // ------------------------------------------------------------------
    // Before joining: the audience types a name, nothing else
    // ------------------------------------------------------------------

    if (Meet.audienceFirst) {
        document.body.classList.add('mt-audience-pre');
        const lobbyOn = !!(C.settings || {}).lobby;
        $('mtJoinBtn').querySelector('span').textContent = lobbyOn ? 'Ask to join' : 'Join the webinar';
        $('mtPreNote').innerHTML = Meet.canCall
            ? '<i class="bx bx-info-circle"></i> You join the audience: you can chat, react and raise your hand. The host can bring you on stage to talk. No account needed.'
            : '<i class="bx bx-info-circle"></i> You join the audience: you can watch and chat. No account needed.'
                + '<div class="text-warning mt-1"><i class="bx bx-error"></i> This browser cannot come on stage to talk. For that, use Chrome, Edge, Firefox or Safari (up to date).</div>';
        $('mtName').setAttribute('autofocus', '');
    }

    // ------------------------------------------------------------------
    // My place: host, on stage, invited or in the audience
    // ------------------------------------------------------------------

    const say = {
        audience: 'You’re in the audience. Raise your hand to ask to speak.',
    };
    // the bar's mic, camera and share buttons: refused politely while in the audience
    for (const name of ['setMic', 'setCam']) {
        const real = M[name];
        M[name] = function (on) {
            if (on && !Meet.canSpeak()) return Promise.reject(new Error(say.audience));
            return real.apply(this, arguments);
        };
    }
    const realScreen = M.startScreen;
    M.startScreen = function () {
        if (!Meet.canSpeak()) return Promise.reject(new Error(say.audience));
        return realScreen.apply(this, arguments);
    };

    /** Back in the audience: mic, camera and screens off. */
    function silence() {
        if (Meet.canSpeak()) return;
        if (M.micOn) M.setMic(false).catch(() => null);
        if (M.camOn) M.setCam(false).catch(() => null);
        M.screens.slice().forEach((s) => M.stopScreen(s.id));
        Meet.emit('local-state');
    }

    function classes() {
        const host = Meet.isHost();
        document.body.classList.toggle('mt-audience', !Meet.canSpeak());
        document.body.classList.toggle('mt-on-stage', !host && !!W.me && W.me.stage === 'on');
        const leaveBtn = $('mtStageLeave');
        if (leaveBtn) leaveBtn.hidden = host || !W.me || W.me.stage !== 'on';
    }

    function apply(st) {
        if (!st) return;
        const was = W.me;
        W.me = Object.assign({ at: Meet.now() }, st);
        const could = was ? !!was.canPublish : Meet.isHost();
        classes();
        if (!was || could !== !!st.canPublish) Meet.emit('can-speak', !!st.canPublish);
        if (st.stage === 'invited') showInvite();
        else if (hideInvite() && st.stage === 'audience' && !answering) Meet.toast('info', 'Your place on the stage went to the next in line. Raise your hand to ask again.');
        if (!st.canPublish && (!was || could)) {
            silence();
            if (was) Meet.toast('info', 'You’re back in the audience. Raise your hand to talk again.');
        }
        if (st.stage === 'next' && was && was.stage !== 'next') Meet.toast('success', 'The stage is full right now. You’re next: your place comes up as soon as someone steps down.', 'You’re next in line');
        const hand = !!st.hand;
        if (!Meet.isHost() && st.stage !== 'on' && !!Meet.meta().hand !== hand) { // on the stage a raised hand is just a wave
            Meet.setMeta({ hand });
            Meet.emit('local-state');
        }
    }

    Meet.on('joined', (d) => apply(d.stage));
    Meet.on('poll', (d) => d.stage && apply(d.stage));
    Meet.on('role', classes);
    async function stage(action, extra) {
        const r = await Meet.api('stage', Object.assign({ action }, extra || {}));
        if (r.stage) apply(r.stage);
        if (r.room) Meet.told({ room: r.room }); // the connection I am on now (meet-engine)
        Meet.pollSoon();
        return r;
    }

    // the hand: in the audience it goes to the host's list (the server keeps the order)
    Meet.webinarHand = function (on) {
        if (Meet.isHost()) return false;
        if (on && Meet.canSpeak()) return false; // on the stage: just a wave
        if (on && !Meet.canCall) {
            Meet.toast('info', 'This browser cannot come on stage to talk. Open this page in Chrome, Edge, Firefox or Safari to raise your hand.');
            return true;
        }
        if (!on && !(W.me && (W.me.hand || W.me.stage === 'next'))) return false;
        stage(on ? 'hand' : 'lower').then(() => {
            Meet.setMeta({ hand: on });
            Meet.emit('local-state');
            if (on) {
                Meet.rtc.broadcast({ t: 'react', e: '✋', name: Meet.me.name });
                if (W.me && W.me.stage === 'audience') Meet.toast('success', 'Hand raised. You get a message here when it’s your turn to talk.');
            }
        }).catch((e) => Meet.toast('error', e.message));
        return true;
    };

    // ------------------------------------------------------------------
    // Invited on stage
    // ------------------------------------------------------------------

    let invite = null, answering = false;
    function showInvite() {
        if (invite) return;
        invite = document.createElement('div');
        invite.className = 'mt-invite';
        invite.setAttribute('role', 'dialog');
        invite.setAttribute('aria-labelledby', 'mtInviteTitle');
        invite.innerHTML = '<div class="mt-invite-card"><i class="bx bx-user-voice"></i>'
            + '<strong id="mtInviteTitle">You’re invited on stage</strong>'
            + '<span>It’s your turn to talk. Everyone will hear you, and see you if you turn on your camera.</span>'
            + '<label class="form-check"><input class="form-check-input" type="checkbox" id="mtInviteCam"> <span>Turn on my camera too</span></label>'
            + '<div class="mt-invite-actions"><button type="button" class="btn btn-outline-light" data-invite="decline">Not now</button>'
            + '<button type="button" class="btn btn-primary" data-invite="accept"><i class="bx bx-microphone"></i>Join the stage</button></div></div>';
        document.body.appendChild(invite);
        Meet.audio.playSfx && Meet.audio.playSfx('ding', 0.4);
        setTimeout(() => invite && invite.querySelector('[data-invite="accept"]').focus(), 50);
    }
    /** True: it was still open. */
    function hideInvite() {
        const open = !!invite;
        if (invite) invite.remove();
        invite = null;
        return open;
    }
    document.addEventListener('click', async (e) => {
        const b = e.target.closest && e.target.closest('[data-invite]');
        if (!b || !invite) return;
        const withCam = !!(invite.querySelector('#mtInviteCam') || {}).checked;
        invite.querySelectorAll('button').forEach((x) => (x.disabled = true));
        answering = true;
        try {
            await stage(b.dataset.invite);
        } catch (err) {
            Meet.toast('error', err.message);
            Meet.pollSoon();
            return;
        } finally {
            hideInvite();
            answering = false;
        }
        if (b.dataset.invite === 'decline') return;
        Meet.audio.resume();
        try {
            await M.setMic(true);
        } catch (err) {
            Meet.toast('error', 'Your microphone did not start: ' + err.message);
        }
        if (withCam) {
            try {
                await M.setCam(true);
            } catch (err) {
                Meet.toast('error', 'Your camera did not start: ' + err.message);
            }
        }
        if (M.listDevices) M.listDevices();
        Meet.setMeta({ mic: M.micOn, cam: M.camOn, hand: false });
        Meet.emit('local-state');
        Meet.toast('success', 'You’re on stage and everyone can hear you. Press “Leave stage” when you’re done.');
    });

    // stepping down myself
    const handBtn = $('mtHand');
    if (handBtn) {
        handBtn.insertAdjacentHTML('afterend', '<button type="button" class="mt-btn" id="mtStageLeave" title="Go back to the audience" aria-label="Leave the stage" hidden><i class="bx bx-down-arrow-circle"></i><span>Leave stage</span></button>');
        $('mtStageLeave').onclick = () => stage('leave').catch((e) => Meet.toast('error', e.message));
    }

    // ------------------------------------------------------------------
    // Direct connections: an audience member's sound is not played (their
    // page keeps the mic off; this covers a page that does not)
    // ------------------------------------------------------------------

    function muteAudience() {
        if (!Meet.rtc || !Meet.rtc.peers) return;
        Meet.rtc.peers.forEach((peer, id) => {
            const p = Meet.people.get(id);
            if (peer.audio) peer.audio.muted = !!p && p.speaker === false;
        });
    }
    Meet.on('people', muteAudience);
    Meet.on('remote-streams', muteAudience);

    // ------------------------------------------------------------------
    // People: Hosts · On stage · Raised hands · Audience
    // ------------------------------------------------------------------

    function row(p, self, personActions, buttons) {
        const meta = self ? Meet.meta() : p.meta || {};
        const speaker = !p.watching;
        const roleBadge = p.role === 'host' ? '<span class="badge bg-primary">Host</span>' : p.role === 'cohost' ? '<span class="badge bg-info text-white">Co-host</span>' : p.badge ? '<span class="badge bg-warning text-dark">' + esc(p.badge) + '</span>' : '';
        const icons = ((p.hand || meta.hand) && speaker ? '<span title="Hand raised">✋</span>' : '')
            + (speaker ? '<i class="bx ' + (meta.mic === false ? 'bx-microphone-off text-danger' : 'bx-microphone') + '"></i><i class="bx ' + (meta.cam === false ? 'bx-video-off text-danger' : 'bx-video') + '"></i>' : '')
            + (meta.sharing ? '<i class="bx bx-desktop text-success" title="Sharing"></i>' : '') + (meta.rec ? '<i class="bx bxs-circle text-danger" title="Recording"></i>' : '');
        return '<div class="mt-person"><span class="mt-ava" style="background:' + Meet.colorFor(p.peerId) + '">' + esc(Meet.initials(p.name)) + '</span><div class="mt-pname"><strong>' + esc(p.name) + (self ? ' (you)' : '') + ' ' + roleBadge + '</strong><small>' + esc(p.headline || '') + '</small></div><div class="mt-picons">' + icons + '</div>'
            + (buttons || '') + personActions(p, self) + '</div>';
    }
    const btn = (action, peer, label, icon, cls) => '<button class="btn btn-sm ' + (cls || 'btn-outline-light') + ' mt-stage-btn" type="button" data-stage="' + action + '" data-peer="' + esc(peer) + '" title="' + esc(label) + '" aria-label="' + esc(label) + '"><i class="bx ' + icon + '"></i><span>' + esc(label) + '</span></button>';

    // the audience: hosts get the line for the stage with every poll, and everyone's names while the panel is open
    let listAt = 0;
    Meet.pollAlso(() => (Meet.isHost() && Meet.sideTab && Meet.sideTab() === 'people' && Date.now() - listAt > 3000 ? { audience: true } : {}));
    let drawn = '';
    Meet.on('poll', (d) => {
        if (!d.audience || !Meet.isHost()) return;
        const hands = new Set(W.queue.map((q) => q.peerId));
        W.queue = d.audience.queue || [];
        if (d.audience.list) {
            W.list = d.audience.list;
            listAt = Date.now();
        }
        for (const q of W.queue) if (!hands.has(q.peerId) && q.stage === 'audience' && W.polled) Meet.toast('info', q.name + ' raised a hand ✋');
        W.polled = true;
        const now = JSON.stringify([W.queue, W.list, Meet.watchers]);
        if (now !== drawn) {
            drawn = now;
            Meet.emit('audience');
        }
    });

    Meet.webinarPeople = function (people, personActions) {
        const me = Meet.me.peerId;
        const host = Meet.isHost();
        const hosts = people.filter(isHostRole);
        const onStage = people.filter((p) => !isHostRole(p) && p.stage === 'on');
        const asked = W.queue.filter((q) => q.stage !== 'audience');
        const hands = W.queue.filter((q) => q.stage === 'audience');
        const waiting = new Set(W.queue.map((q) => q.peerId));
        const rest = W.list.filter((p) => !waiting.has(p.peerId) && !Meet.people.has(p.peerId));
        const count = Math.max(Meet.watchers, W.queue.length + rest.length);
        const viewer = (p, badge, buttons) => row(Object.assign({ watching: true, badge }, p), p.peerId === me, personActions, buttons);
        const used = hosts.length + onStage.length + asked.filter((q) => q.stage === 'invited').length;
        let html = '<div class="mt-sec-title">Hosts (' + hosts.length + ')' + (host ? '<button class="btn btn-sm btn-outline-light ms-auto" type="button" data-host="muteAll"><i class="bx bx-microphone-off"></i> Mute all</button>' : '') + '</div>';
        html += hosts.map((p) => row(p, p.peerId === me, personActions)).join('') || '<p class="mt-empty">The host is not here yet.</p>';
        html += '<div class="mt-sec-title">Guests on stage (' + onStage.length + ')' + (host ? '<small class="ms-auto" title="Hosts count too">' + used + ' of ' + seats + ' places taken</small>' : '') + '</div>';
        html += onStage.map((p) => row(p, p.peerId === me, personActions, host ? btn('back', p.peerId, 'To audience', 'bx-down-arrow-circle') : '')).join('');
        html += asked.map((q) => viewer(q, q.stage === 'invited' ? 'Invited' : 'Next in line', host ? btn('back', q.peerId, 'Cancel', 'bx-x') : '')).join('');
        if (!onStage.length && !asked.length) html += '<p class="mt-empty">Nobody yet.' + (host ? ' Let a raised hand up, or invite someone from the audience.' : '') + '</p>';
        if (!host) return html + '<div class="mt-sec-title">Audience (' + count + ')</div>';

        html += '<div class="mt-sec-title">Raised hands (' + hands.length + ')</div>'
            + '<div class="mt-settings mt-floor"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSet_autoStage" data-setting="autoStage"' + ((Meet.room.settings || {}).autoStage ? ' checked' : '') + '><label class="form-check-label" for="mtSet_autoStage">Let raised hands up by themselves, in order</label></div></div>';
        html += hands.map((q) => viewer(q, '', btn('invite', q.peerId, 'Let up', 'bx-up-arrow-circle', 'btn-primary') + btn('lowerHand', q.peerId, 'Lower the hand', 'bx-x', 'btn-outline-light mt-stage-icon'))).join('') || '<p class="mt-empty">No hands up.</p>';
        html += '<div class="mt-sec-title">Audience (' + count + ')</div>';
        html += rest.map((p) => viewer(p, '', btn('invite', p.peerId, 'Invite', 'bx-up-arrow-circle'))).join('');
        if (!count) html += '<p class="mt-empty">Nobody in the audience yet. Share the invite link.</p>';
        else if (!rest.length && !hands.length) html += '<p class="mt-empty">Their names show here in a moment.</p>';
        return html;
    };

    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-stage]');
        if (!b) return;
        b.disabled = true;
        stage(b.dataset.stage, { peerId: b.dataset.peer || null })
            .then((r) => b.dataset.stage === 'invite' && (r.place === 'next'
                ? Meet.toast('info', 'The stage is full (' + seats + ' people), so they are next in line: they come up when someone steps down.')
                : Meet.toast('success', 'Invitation sent. They join the stage when they accept.')))
            .catch((err) => {
                b.disabled = false;
                Meet.toast('error', err.message);
            });
    });

    // ------------------------------------------------------------------
    // The audience's reactions, on the stage (they come through the server)
    // ------------------------------------------------------------------

    Meet.on('signal', (s) => {
        const d = s.kind === 'event' && s.data;
        if (!d) return;
        if (d.type === 'react' && Array.isArray(d.list) && (Meet.room.settings || {}).guestsReact !== false) {
            const name = String(d.name || '').slice(0, 80);
            d.list.slice(0, 12).forEach((e, i) => setTimeout(() => Meet.stage.react(Meet.emoji ? Meet.emoji.clip(String(e)) : Array.from(String(e)).slice(0, 10).join(''), name), i * 180));
        } else if (d.type === 'quiet' && !Meet.isHost()) {
            Meet.toast('warning', 'Others are waiting to talk. You go back to the audience in ' + QUIET_NOTICE + ' seconds, unless you go on talking.', 'Still there?');
        }
    });

    // ------------------------------------------------------------------
    // The line keeps moving (the owner's page): quiet guests make room
    // ------------------------------------------------------------------

    /** Seconds without a word before a guest who raised a hand makes room for the next, and the notice they get first. */
    const QUIET_AFTER = 120, QUIET_NOTICE = 20;
    const heard = new Map(); // peerId -> when they last spoke (performance.now)
    const noticed = new Map();
    setInterval(() => {
        if (Meet.me.role !== 'host' || Meet.me.status !== 'in') return;
        const now = performance.now();
        Meet.levels.speaking.forEach((id) => heard.set(id, now));
        const people = Array.from(Meet.people.values());
        const taken = people.filter((p) => isHostRole(p) || p.stage === 'on').length + W.queue.filter((q) => q.stage === 'invited').length;
        const others = W.queue.some((q) => q.stage === 'next' || ((Meet.room.settings || {}).autoStage && q.stage === 'audience'));
        if (taken < seats || !others) {
            noticed.clear();
            return;
        }
        let quietest = null;
        for (const p of people) {
            if (isHostRole(p) || p.stage !== 'on' || !p.viaHand || (p.meta && p.meta.sharing)) continue;
            const since = Math.max(heard.get(p.peerId) || 0, now - (Meet.now() - (p.onStageAt || 0)));
            if (now - since < 2500) noticed.delete(p.peerId); // talking again
            else if (now - since > QUIET_AFTER * 1000 && (!quietest || since < quietest.since)) quietest = { id: p.peerId, since };
        }
        if (!quietest) return;
        const told = noticed.get(quietest.id);
        if (!told) {
            noticed.set(quietest.id, now);
            Meet.signal(quietest.id, 'event', { type: 'quiet' });
        } else if (now - told > QUIET_NOTICE * 1000) {
            noticed.delete(quietest.id);
            heard.set(quietest.id, now);
            const name = Meet.personName(quietest.id);
            stage('back', { peerId: quietest.id }).then(() => Meet.toast('info', name + ' was quiet for a while and made room for the next in line.')).catch(() => null);
        }
    }, 1000);
})();
