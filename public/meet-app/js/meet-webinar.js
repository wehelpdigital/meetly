/*
 * Meetly meeting room: webinars (mode "webinar").
 *
 * Hosts and co-hosts talk; everyone else joins the audience with just a
 * name (no camera or microphone check). The audience can chat, react and
 * raise a hand; a host invites someone to the stage (at most C.webinar.stageMax
 * besides the hosts), they accept or decline, and a host (or they) sends
 * them back to the audience. With the open floor on, everyone may turn on
 * their mic and camera. The server checks every step (POST stage) and, on
 * LiveKit, changes each person's publish permission; on direct connections
 * this page keeps the audience's mic, camera and screens off and does not
 * play an audience member's sound.
 *
 *   Meet.canSpeak()        may I use my mic, camera and screen now
 *   Meet.isOffStage(p)     the stage leaves this person out (meet-stage.js):
 *                          the audience, unless the floor is open and their
 *                          mic or camera is on
 *   Meet.webinarHand(on)   meet-ui's hand button in a webinar (true: handled)
 *   Meet.webinarPeople(people, personActions)
 *                          the People panel's list: Hosts · On stage ·
 *                          Raised hands · Audience (null: not a webinar)
 *   events: 'can-speak' (on) when that changes (meet-livekit publishes then)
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
    const W = Meet.webinarState = { on: !!Meet.webinar, me: null };
    const stageMax = (C.webinar && C.webinar.stageMax) || 6;
    const openFloor = () => !!(Meet.room.settings || {}).openFloor;

    Meet.canSpeak = function () {
        if (!W.on || Meet.isHost()) return true;
        return !!(W.me && W.me.canPublish);
    };
    Meet.isOffStage = function (p) {
        if (!W.on || !p) return false;
        const self = p.peerId === Meet.me.peerId;
        const role = self ? Meet.me.role : p.role;
        if (role === 'host' || role === 'cohost') return false;
        const stage = self ? W.me && W.me.stage : p.stage;
        if (stage === 'on' || stage === 'host') return false;
        if (!openFloor()) return true;
        if (self) return !(M.micOn || M.camOn);
        const meta = p.meta || {};
        return !(meta.mic === true || meta.cam === true);
    };
    Meet.webinarHand = () => false;
    Meet.webinarPeople = () => null;
    if (!W.on) return;

    document.body.classList.add('mt-webinar');

    // ------------------------------------------------------------------
    // Before joining: the audience types a name, nothing else
    // ------------------------------------------------------------------

    if (Meet.audienceFirst) {
        document.body.classList.add('mt-audience-pre');
        const lobbyOn = !!(C.settings || {}).lobby;
        $('mtJoinBtn').querySelector('span').textContent = lobbyOn ? 'Ask to join' : 'Join the webinar';
        $('mtPreNote').innerHTML = '<i class="bx bx-info-circle"></i> You join the audience: you can chat, react and raise your hand. The host can bring you on stage to talk. No account needed.';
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

    /** Not allowed to talk any more: mic, camera and screens off. */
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
        W.me = st;
        const could = was ? !!was.canPublish : Meet.isHost();
        classes();
        if (!was || could !== !!st.canPublish) Meet.emit('can-speak', !!st.canPublish);
        if (st.stage === 'invited' && (!was || was.stage !== 'invited')) showInvite();
        if (st.stage !== 'invited') hideInvite();
        if (was && could && !st.canPublish) {
            silence();
            Meet.toast('info', was.stage === 'on' ? 'You’re back in the audience. Raise your hand to talk again.' : 'The host closed the open floor, so your mic and camera are off.');
        } else if (was && !could && st.canPublish && st.stage !== 'on' && st.stage !== 'host') {
            Meet.toast('info', 'The host opened the floor: you can turn on your mic and camera to talk.');
        } else if (!was && !st.canPublish) {
            silence();
        }
        const hand = !!st.hand;
        if (!Meet.isHost() && !!Meet.meta().hand !== hand && st.stage !== 'on') {
            Meet.setMeta({ hand });
            Meet.emit('local-state');
        }
    }

    Meet.on('joined', (d) => apply(d.stage));
    Meet.on('poll', (d) => d.stage && apply(d.stage));
    Meet.on('role', classes);
    Meet.on('room', classes);
    Meet.on('status', (status) => {
        if (status === 'in' && !Meet.canSpeak()) setTimeout(() => Meet.toast('info', say.audience), 600);
    });

    async function stage(action, extra) {
        const r = await Meet.api('stage', Object.assign({ action }, extra || {}));
        if (r.stage) apply(r.stage);
        Meet.pollSoon();
        return r;
    }

    // the hand: in the audience it goes to the host's list (the server keeps the order)
    Meet.webinarHand = function (on) {
        if (Meet.isHost()) return false;
        if (on && Meet.canSpeak()) return false; // the open floor or on stage: just a wave
        if (!on && !(W.me && W.me.hand)) return false;
        stage(on ? 'hand' : 'lower').then(() => {
            Meet.setMeta({ hand: on });
            Meet.emit('local-state');
            if (on) {
                Meet.rtc.broadcast({ t: 'react', e: '✋', name: Meet.me.name });
                Meet.toast('success', 'Hand raised. The host can invite you on stage.');
            }
        }).catch((e) => Meet.toast('error', e.message));
        return true;
    };

    // ------------------------------------------------------------------
    // Invited on stage
    // ------------------------------------------------------------------

    let invite = null;
    function showInvite() {
        if (invite) return;
        invite = document.createElement('div');
        invite.className = 'mt-invite';
        invite.setAttribute('role', 'dialog');
        invite.setAttribute('aria-labelledby', 'mtInviteTitle');
        invite.innerHTML = '<div class="mt-invite-card"><i class="bx bx-user-voice"></i>'
            + '<strong id="mtInviteTitle">You’re invited on stage</strong>'
            + '<span>The host asked you to join the stage. Everyone will hear you, and see you if you turn on your camera.</span>'
            + '<label class="form-check"><input class="form-check-input" type="checkbox" id="mtInviteCam"> <span>Turn on my camera too</span></label>'
            + '<div class="mt-invite-actions"><button type="button" class="btn btn-outline-light" data-invite="decline">Not now</button>'
            + '<button type="button" class="btn btn-primary" data-invite="accept"><i class="bx bx-microphone"></i>Join the stage</button></div></div>';
        document.body.appendChild(invite);
        Meet.audio.playSfx && Meet.audio.playSfx('ding', 0.4);
        setTimeout(() => invite && invite.querySelector('[data-invite="accept"]').focus(), 50);
    }
    function hideInvite() {
        if (invite) invite.remove();
        invite = null;
    }
    document.addEventListener('click', async (e) => {
        const b = e.target.closest && e.target.closest('[data-invite]');
        if (!b || !invite) return;
        const withCam = !!(invite.querySelector('#mtInviteCam') || {}).checked;
        invite.querySelectorAll('button').forEach((x) => (x.disabled = true));
        if (b.dataset.invite === 'decline') {
            await stage('decline').catch((err) => Meet.toast('error', err.message));
            hideInvite();
            return;
        }
        try {
            await stage('accept');
        } catch (err) {
            Meet.toast('error', err.message);
            hideInvite();
            return;
        }
        hideInvite();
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
        Meet.emit('local-state');
        Meet.setMeta({ mic: M.micOn, cam: M.camOn, hand: false });
        Meet.toast('success', 'You’re on stage. Everyone can hear you now.');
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
        const speaker = p.role === 'host' || p.role === 'cohost' || p.stage === 'on' || p.speaker;
        const roleBadge = p.role === 'host' ? '<span class="badge bg-primary">Host</span>' : p.role === 'cohost' ? '<span class="badge bg-info text-white">Co-host</span>' : p.stage === 'invited' ? '<span class="badge bg-warning text-dark">Invited</span>' : '';
        const icons = (p.hand || meta.hand ? '<span title="Hand raised">✋</span>' : '')
            + (speaker ? '<i class="bx ' + (meta.mic === false ? 'bx-microphone-off text-danger' : 'bx-microphone') + '"></i><i class="bx ' + (meta.cam === false ? 'bx-video-off text-danger' : 'bx-video') + '"></i>' : '')
            + (meta.sharing ? '<i class="bx bx-desktop text-success" title="Sharing"></i>' : '') + (meta.rec ? '<i class="bx bxs-circle text-danger" title="Recording"></i>' : '');
        return '<div class="mt-person"><span class="mt-ava" style="background:' + Meet.colorFor(p.peerId) + '">' + esc(Meet.initials(p.name)) + '</span><div class="mt-pname"><strong>' + esc(p.name) + (self ? ' (you)' : '') + ' ' + roleBadge + '</strong><small>' + esc(p.headline || '') + '</small></div><div class="mt-picons">' + icons + '</div>'
            + (buttons || '') + personActions(p, self) + '</div>';
    }
    const btn = (action, peer, label, icon, cls) => '<button class="btn btn-sm ' + (cls || 'btn-outline-light') + ' mt-stage-btn" type="button" data-stage="' + action + '" data-peer="' + esc(peer) + '" title="' + esc(label) + '" aria-label="' + esc(label) + '"><i class="bx ' + icon + '"></i><span>' + esc(label) + '</span></button>';

    Meet.webinarPeople = function (people, personActions) {
        const me = Meet.me.peerId;
        const host = Meet.isHost();
        const isHostRole = (p) => p.role === 'host' || p.role === 'cohost';
        const hosts = people.filter(isHostRole);
        const onStage = people.filter((p) => !isHostRole(p) && (p.stage === 'on' || p.stage === 'invited'));
        const hands = people.filter((p) => !isHostRole(p) && p.stage === 'audience' && p.hand).sort((a, b) => a.hand - b.hand);
        const audience = people.filter((p) => !isHostRole(p) && p.stage === 'audience' && !p.hand);
        const used = onStage.length;
        let html = '';
        if (host) {
            html += '<div class="mt-settings mt-floor"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSetFloor" data-floor="1"' + (openFloor() ? ' checked' : '') + '><label class="form-check-label" for="mtSetFloor">Open floor: anyone can turn on their mic and camera</label></div></div>';
        }
        html += '<div class="mt-sec-title">Hosts (' + hosts.length + ')' + (host ? '<button class="btn btn-sm btn-outline-light ms-auto" type="button" data-host="muteAll"><i class="bx bx-microphone-off"></i> Mute all</button>' : '') + '</div>';
        html += hosts.map((p) => row(p, p.peerId === me, personActions)).join('');
        html += '<div class="mt-sec-title">On stage (' + used + ' of ' + stageMax + ')</div>';
        html += onStage.length ? onStage.map((p) => row(p, p.peerId === me, personActions, host ? btn('back', p.peerId, p.stage === 'invited' ? 'Cancel' : 'To audience', 'bx-down-arrow-circle') : '')).join('') : '<p class="mt-empty">Nobody yet.' + (host ? ' Invite someone from the audience.' : '') + '</p>';
        if (hands.length || host) {
            html += '<div class="mt-sec-title">Raised hands (' + hands.length + ')</div>';
            html += hands.length ? hands.map((p) => row(p, p.peerId === me, personActions, host ? btn('invite', p.peerId, 'Invite', 'bx-up-arrow-circle', 'btn-primary') + btn('lowerHand', p.peerId, 'Lower the hand', 'bx-x', 'btn-outline-light mt-stage-icon') : '')).join('') : '<p class="mt-empty">No hands up.</p>';
        }
        html += '<div class="mt-sec-title">Audience (' + audience.length + ')</div>';
        html += audience.length ? audience.map((p) => row(p, p.peerId === me, personActions, host ? btn('invite', p.peerId, 'Invite', 'bx-up-arrow-circle') : '')).join('') : '<p class="mt-empty">Nobody in the audience yet. Share the invite link.</p>';
        return html;
    };

    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-stage]');
        if (!b) return;
        b.disabled = true;
        stage(b.dataset.stage, { peerId: b.dataset.peer || null })
            .then(() => b.dataset.stage === 'invite' && Meet.toast('success', 'Invitation sent. They join the stage when they accept.'))
            .catch((err) => {
                b.disabled = false;
                Meet.toast('error', err.message);
            });
    });
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (!el.dataset || !el.dataset.floor) return;
        stage('openFloor', { on: el.checked }).catch((err) => {
            el.checked = !el.checked;
            Meet.toast('error', err.message);
        });
    });
})();
