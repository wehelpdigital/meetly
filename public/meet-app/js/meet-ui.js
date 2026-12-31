/*
 * Meetly meeting room (ported from DS AXIS Meet): the meeting page's screens and controls.
 *
 *   before joining   camera/mic check, background, name and title
 *   lobby            waiting for a host to let you in
 *   the meeting      the stage, the bar (mic, camera, background, share,
 *                    reactions, hand, sounds, record, chat,
 *                    people, studio, leave) and the side panel:
 *                    Chat · People (host controls) · Studio (layouts,
 *                    occasions and effects, sounds, music, media, text,
 *                    timer, cards, recording) · Me (background, look, devices)
 *   afterwards       left / ended / removed, with the recording's progress
 *
 * Meetly: the host is the room's owner, signed in (C.ticket); guests may
 * need the passcode (C.hasPasscode) and join muted when the host asks
 * (settings.muteOnEntry); when a limit is near (the longest a run may last,
 * or the host's webinar time) a countdown shows in the last 5 minutes (toasts
 * at 5 and 1), and the end screen says why. Hosts see the webinar time and
 * the free minutes left (meet-engine.js); a webinar's
 * audience, stage and raised hands are meet-webinar.js. Phones get
 * a front/back camera switch. Music and media come from the owner's
 * library (or an upload); there is no free-music search here.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const esc = Meet.esc;
    const S = Meet.stage;
    const M = Meet.media;
    const R = window.Studio && Studio.R;
    const $ = (id) => document.getElementById(id);
    const qs = (sel, root) => (root || document).querySelector(sel);
    const qsa = (sel, root) => Array.from((root || document).querySelectorAll(sel));
    const isAdmin = !!C.ticket;
    if (isAdmin && C.studio && window.Studio) {
        Studio.routes = C.studio.routes || {};
        Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
        Studio.aacEncoderUrl = C.studio.aacEncoderUrl;
        Studio.csrfUrl = C.csrfUrl || null;
    }
    const canRecord = () => isAdmin && Meet.recorder.available();
    /** Pictures from the owner's library (backdrops). */
    const canPicture = () => isAdmin && !!(window.Studio && Studio.routes && Studio.routes.library && C.rec && C.rec.mediaLink);

    function show(id, on) {
        const el = typeof id === 'string' ? $(id) : id;
        if (el) el.hidden = !on;
    }
    function screen(name) {
        for (const id of ['mtPre', 'mtLobby', 'mtRoom', 'mtEnd']) show(id, id === name);
        document.body.classList.toggle('mt-in-room', name === 'mtRoom');
    }
    const sfxAllowed = () => Meet.isHost() || !!(Meet.room.settings || {}).guestsSfx;
    function api(name, body, method) {
        return Meet.api(name, body, method).catch((e) => {
            Meet.toast('error', e.message);
            throw e;
        });
    }

    // ------------------------------------------------------------------
    // Before joining
    // ------------------------------------------------------------------

    $('mtPreTitle').textContent = C.title || 'Meeting';
    $('mtPreDesc').textContent = C.description || '';
    if (C.brand && C.brand.name) {
        $('mtBrandLine').innerHTML = (C.brand.logoUrl ? '<img src="' + esc(C.brand.logoUrl) + '" alt="">' : '') + '<span>' + esc(C.brand.name) + '</span>';
    }
    const saved = Meet.saved();
    // a guest who came through the host's join form: the name they registered with
    const registered = C.registration && C.registration.name ? String(C.registration.name) : '';
    $('mtName').value = (saved && saved.name) || registered || (C.me && C.me.name) || localStorage.getItem('meet:name') || '';
    $('mtHeadline').value = (saved && saved.headline) || (C.me && C.me.headline) || localStorage.getItem('meet:headline') || '';
    const lobbyOn = !!(C.settings || {}).lobby;
    $('mtJoinBtn').querySelector('span').textContent = isAdmin ? 'Start the meeting' : lobbyOn ? 'Ask to join' : 'Join now';
    if (isAdmin) $('mtPreNote').innerHTML = '<i class="bx bx-shield-quarter"></i> This is your meeting: you join as the host and can record it.';
    // the host picks the waiting room before starting (applied once they are in)
    if (isAdmin && $('mtPreLobby')) {
        $('mtPreLobby').checked = lobbyOn;
        show('mtPreLobbyWrap', true);
    }
    else $('mtPreNote').innerHTML = '<i class="bx bx-info-circle"></i> ' + (lobbyOn ? 'The host lets you in.' : 'You join right away.') + ' No account needed.'
        + ((C.settings || {}).muteOnEntry ? ' You join with your microphone off.' : '');
    // signed in to LemonJuice, in someone else's meeting that keeps contacts: say so, and let them join without it
    if (!isAdmin && C.guestPass) {
        $('mtPreNote').insertAdjacentHTML('beforeend', '<div class="mt-1" id="mtPassNote"><i class="bx bx-id-card"></i> You are signed in: the host keeps your name and e-mail in their contacts. <a href="#" id="mtPassOff">Join without sharing them</a></div>');
        $('mtPassOff').addEventListener('click', (e) => {
            e.preventDefault();
            C.guestPass = null;
            $('mtPassNote').innerHTML = '<i class="bx bx-check"></i> You join without sharing your e-mail.';
        });
    }
    // the owner sees what is set up before starting (MeetSetup): its join form, e-mails, certificates and polls
    // (a pre-recorded webinar: Auto-pilot), each with what it holds now; each opens in a window over this screen
    if (C.isOwner && C.setup && Array.isArray(C.setup.steps) && C.setup.steps.length) setupSteps();
    if (C.hasPasscode) show('mtPassWrap', true);
    document.title = (C.title || 'Meeting') + ' · LemonJuice.io';

    /**
     * Setting it up before it starts, on the start screen: the list of steps, and the window each opens in, over
     * the screen (a sheet filling a phone). The window shows the step alone from the room's own page
     * (C.setup.window + &step=…, meet.manage with ?frame=1), which tells it (postMessage { meetlySetup }) which
     * step it shows and what each holds now, when a form is being sent, Esc, and "close"; before closing or going to
     * another step, the window asks it whether something is changed and not saved yet (meetlySetupChanged).
     * #setup-{step} in the address opens that step's window at once (a step picked in the Schedule form).
     */
    function setupSteps() {
        let steps = C.setup.steps.slice(), dlg = null, frame = null, now = null, after = null;
        const ICONS = { form: 'bx-clipboard', crm: 'bx-id-card', emails: 'bx-envelope', certificates: 'bx-award', polls: 'bx-poll', autopilot: 'bx-bot' };
        const firstToDo = () => (steps.find((x) => !x[3]) || steps[0])[0];
        function list() {
            const rows = steps.map(([key, label, status, on], i) => '<li><a href="' + esc(C.setup.url + '#' + key) + '" data-setup="' + esc(key) + '"' + (on ? ' class="on"' : '') + '>'
                + '<span class="mt-pre-setup-n">' + (on ? '<i class="bx bx-check"></i>' : i + 1) + '</span><span class="mt-pre-setup-l">' + esc(label) + '</span><small>' + esc(status || '') + '</small><i class="bx bx-chevron-right mt-pre-setup-go" aria-hidden="true"></i></a></li>').join('');
            const html = '<div class="mt-pre-setup-head"><span><i class="bx bx-list-check"></i> Set up before you start</span>'
                + '<a href="' + esc(C.setup.url + '#' + firstToDo()) + '" data-setup-open>Set it up <i class="bx bx-right-arrow-alt"></i></a></div><ol>' + rows + '</ol>';
            const box = $('mtPreSetup');
            if (box) box.innerHTML = html;
            else $('mtPreNote').insertAdjacentHTML('afterend', '<div class="mt-pre-setup" id="mtPreSetup">' + html + '</div>');
        }
        function tabs() {
            if (!dlg) return;
            qs('.mt-setup-steps', dlg).innerHTML = steps.map(([key, label, status, on], i) => '<button type="button" role="tab" data-step="' + esc(key) + '" aria-selected="' + (key === now) + '"'
                + ' class="' + (key === now ? 'is-on' : '') + (on ? ' is-done' : '') + '"><span class="mt-setup-n">' + (on && key !== now ? '<i class="bx bx-check"></i>' : i + 1) + '</span>'
                + '<span class="mt-setup-t"><b><i class="bx ' + (ICONS[key] || 'bx-cog') + '"></i> ' + esc(label) + '</b><small>' + esc(status || '') + '</small></span></button>').join('');
            const on = qs('.mt-setup-steps .is-on', dlg);
            if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
        function build() {
            dlg = document.createElement('dialog');
            dlg.className = 'mt-setup';
            dlg.id = 'mtSetupWin';
            dlg.setAttribute('aria-labelledby', 'mtSetupTitle');
            dlg.innerHTML = '<header class="mt-setup-head"><div class="mt-setup-top"><h2 id="mtSetupTitle"><i class="bx bx-list-check"></i> Set up before you start</h2>'
                + '<button type="button" class="mt-setup-x" data-setup-x aria-label="Close" title="Close"><i class="bx bx-x"></i></button></div>'
                + '<nav class="mt-setup-steps" role="tablist" aria-label="Steps"></nav></header>'
                + '<div class="mt-setup-body"><iframe title="Set it up" name="mtSetupFrame"></iframe><div class="mt-setup-load"><span></span></div><div class="mt-setup-busy" hidden></div></div>'
                + '<div class="mt-setup-unsaved" role="alert" hidden><i class="bx bx-error"></i><span>Your changes here are not saved yet.</span>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-setup-keep>Keep editing</button><button type="button" class="btn btn-sm btn-danger" data-setup-leave>Leave without saving</button></div>';
            document.body.appendChild(dlg);
            frame = qs('iframe', dlg);
            frame.addEventListener('load', () => {
                qs('.mt-setup-load', dlg).hidden = true;
                qs('.mt-setup-busy', dlg).hidden = true;
            });
            dlg.addEventListener('click', (e) => {
                if (e.target.closest('[data-setup-x]')) return leave(close);
                const tab = e.target.closest('[data-step]');
                if (tab) return tab.getAttribute('data-step') !== now && leave(() => go(tab.getAttribute('data-step')));
                if (e.target.closest('[data-setup-keep]')) return unsaved(false);
                if (e.target.closest('[data-setup-leave]')) {
                    const then = after;
                    unsaved(false);
                    return then && then();
                }
                // a click on the dimmed screen around it
                if (e.target === dlg) {
                    const r = dlg.getBoundingClientRect();
                    if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) leave(close);
                }
            });
            dlg.addEventListener('cancel', (e) => {
                e.preventDefault(); // Esc: the same as the close button
                leave(close);
            });
        }
        /** Something changed in the step and not saved: ask first (the bar at the bottom), then do it. */
        function leave(then) {
            let changed = false;
            try {
                changed = !!(frame.contentWindow && frame.contentWindow.meetlySetupChanged && frame.contentWindow.meetlySetupChanged());
            } catch (e) { /* not the step's page */ }
            if (!changed) return then();
            after = then;
            unsaved(true);
        }
        function unsaved(on) {
            qs('.mt-setup-unsaved', dlg).hidden = !on;
            if (!on) after = null;
            else qs('[data-setup-keep]', dlg).focus();
        }
        function go(key) {
            now = key;
            tabs();
            qs('.mt-setup-load', dlg).hidden = false;
            frame.src = C.setup.window + (C.setup.window.includes('?') ? '&' : '?') + 'step=' + encodeURIComponent(key);
        }
        function open(key) {
            if (!dlg) build();
            unsaved(false);
            go(steps.some((x) => x[0] === key) ? key : firstToDo());
            if (!dlg.open) dlg.showModal();
            document.documentElement.classList.add('mt-setup-open');
            setTimeout(() => qs('.mt-setup-steps .is-on', dlg) && qs('.mt-setup-steps .is-on', dlg).focus({ preventScroll: true }), 50);
        }
        function close() {
            unsaved(false);
            if (dlg.open) dlg.close();
            document.documentElement.classList.remove('mt-setup-open');
            frame.src = 'about:blank';
            now = null;
            const name = $('mtName');
            if (name && !name.value) name.focus({ preventScroll: true });
        }
        window.addEventListener('message', (e) => {
            const d = e.origin === location.origin && frame && e.source === frame.contentWindow && e.data && e.data.meetlySetup;
            if (!d) return;
            if (Array.isArray(d.steps) && d.steps.length) {
                steps = d.steps;
                list();
            }
            if (d.step) now = d.step;
            if (d.step || d.steps) tabs();
            if (d.busy) qs('.mt-setup-busy', dlg).hidden = false;
            if (d.esc && dlg.open) leave(close);
            if (d.close) close();
        });
        list();
        $('mtPreSetup').addEventListener('click', (e) => {
            const a = e.target.closest('[data-setup], [data-setup-open]');
            if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button > 0) return; // its own page in a new tab
            e.preventDefault();
            open(a.getAttribute('data-setup') || firstToDo());
        });
        // what the form that made it said, and a step it picked to open straight away
        const said = C.setup.notice || {};
        if (said.success) Meet.toast('success', said.success);
        if (said.error) Meet.toast('error', said.error);
        const asked = /^#setup-([a-z]+)$/.exec(location.hash);
        if (asked) {
            history.replaceState(null, '', location.pathname + location.search);
            setTimeout(() => open(asked[1]), 250);
        }
    }

    const pre = { raf: 0 };
    function previewLoop() {
        const cv = $('mtPreview'), g = cv.getContext('2d');
        const src = M.camOn && M.camRaw ? (M.proc.active() ? M.proc.out : M.proc.video) : null;
        if (src && (src.videoWidth || src.width > 2)) {
            const sw = src.videoWidth || src.width, sh = src.videoHeight || src.height;
            const s = Math.max(cv.width / sw, cv.height / sh);
            g.save();
            if (M.mirrored()) {
                g.translate(cv.width, 0);
                g.scale(-1, 1); // a mirror, like looking at yourself (not for a phone's back camera)
            }
            g.drawImage(src, (cv.width - sw * s) / 2, (cv.height - sh * s) / 2, sw * s, sh * s);
            g.restore();
            show('mtPreviewOff', false);
        } else {
            g.fillStyle = '#17180f';
            g.fillRect(0, 0, cv.width, cv.height);
            show('mtPreviewOff', true);
            const label = $('mtPreviewOff').lastElementChild; // "Starting your camera…" until the first try is over
            if (label && label.textContent !== 'Camera is off') label.textContent = 'Camera is off';
        }
        const lv = M.micOn ? (Meet.levels.level.get('me') || 0) : 0;
        $('mtPreMeter').style.width = Math.round(Math.min(1, lv * 1.6) * 100) + '%';
        if (!$('mtPre').hidden) pre.raf = requestAnimationFrame(previewLoop);
    }

    function setBtn(btn, on, iconOn, iconOff, offClass) {
        if (!btn) return;
        btn.classList.toggle(offClass || 'mt-off', !on);
        const i = btn.querySelector('i');
        if (i) i.className = 'bx ' + (on ? iconOn : iconOff);
    }
    function refreshLocalButtons() {
        setBtn($('mtPreMic'), M.micOn, 'bx-microphone', 'bx-microphone-off');
        setBtn($('mtPreCam'), M.camOn, 'bx-video', 'bx-video-off');
        setBtn($('mtMic'), M.micOn, 'bx-microphone', 'bx-microphone-off');
        setBtn($('mtCam'), M.camOn, 'bx-video', 'bx-video-off');
        $('mtBgBtn').classList.toggle('mt-on', M.proc.bg.mode !== 'none');
        $('mtPreBg').classList.toggle('mt-on', M.proc.bg.mode !== 'none');
        $('mtFxBtn').classList.toggle('mt-on', !!M.proc.filter);
        $('mtPreFx').classList.toggle('mt-on', !!M.proc.filter);
        $('mtPreLook').classList.toggle('mt-on', M.proc.smooth > 0.01 || M.proc.light > 0.01);
        $('mtShare').classList.toggle('mt-on', M.screens.some((s) => s.kind === 'screen'));
        $('mtHand').classList.toggle('mt-on', !!Meet.meta().hand);
        // what the host turned off for guests: the button stays, greyed, and says why when pressed
        [['mtMic', 'guestsUnmute', 'Microphone (M)'], ['mtCam', 'guestsCamera', 'Camera (V)'], ['mtHand', 'guestsHand', 'Raise hand (H)'], ['mtReactBtn', 'guestsReact', 'Reactions']].forEach(([id, key, title]) => {
            const b = $(id);
            if (!b) return;
            const no = !Meet.may(key);
            b.classList.toggle('mt-blocked', no);
            b.setAttribute('aria-disabled', no ? 'true' : 'false');
            b.title = no ? Meet.notAllowed[key] : title;
        });
    }
    Meet.on('local-state', refreshLocalButtons);
    /** The host turned something off for guests: my mic, camera and hand follow (and I am told why). */
    function applyGuestLimits() {
        if (Meet.isHost() || Meet.me.status !== 'in') return;
        if (!Meet.may('guestsUnmute') && M.micOn) {
            M.setMic(false).then(refreshLocalButtons).catch(() => null);
            Meet.toast('info', Meet.notAllowed.guestsUnmute);
        }
        if (!Meet.may('guestsCamera') && M.camOn) {
            M.setCam(false).then(refreshLocalButtons).catch(() => null);
            Meet.toast('info', Meet.notAllowed.guestsCamera);
        }
        if (!Meet.may('guestsHand') && Meet.meta().hand) Meet.setMeta({ hand: false });
        refreshLocalButtons();
    }

    async function toggleMic() {
        if (!M.micOn && !Meet.may('guestsUnmute')) {
            Meet.toast('info', Meet.notAllowed.guestsUnmute);
            return;
        }
        try {
            await M.setMic(!M.micOn);
        } catch (e) {
            Meet.toast('error', e.message);
        }
        refreshLocalButtons();
    }
    async function toggleCam() {
        if (!M.camOn && !Meet.may('guestsCamera')) {
            Meet.toast('info', Meet.notAllowed.guestsCamera);
            return;
        }
        try {
            await M.setCam(!M.camOn);
        } catch (e) {
            Meet.toast('error', e.message);
        }
        refreshLocalButtons();
    }
    $('mtPreMic').onclick = toggleMic;
    $('mtPreCam').onclick = toggleCam;
    // phones: the front or back camera
    async function flipCam() {
        try {
            await M.flipCamera();
        } catch (e) {
            Meet.toast('error', e.message);
        }
        refreshLocalButtons();
    }
    if (Meet.mobile) {
        show('mtPreFlip', true);
        show('mtFlip', true);
        $('mtPreFlip').onclick = flipCam;
        $('mtFlip').onclick = flipCam;
    }
    /** The preview's pickers (background, beauty, fun filters): one open at a time. */
    function prePanel(id, render) {
        const box = $(id);
        box.hidden = !box.hidden;
        if (box.hidden) return;
        ['mtPreBgs', 'mtPreLooks', 'mtPreFxs'].forEach((other) => {
            if (other !== id) $(other).hidden = true;
        });
        render(box);
    }
    $('mtPreBg').onclick = () => prePanel('mtPreBgs', renderBgPicker);
    $('mtPreLook').onclick = () => prePanel('mtPreLooks', (box) => (box.innerHTML = lookControls()));
    $('mtPreFx').onclick = () => prePanel('mtPreFxs', renderFxPicker);

    function fillDevices() {
        const d = M.devices;
        const opt = (list, cur, none) => (list.length ? list.map((x, i) => '<option value="' + esc(x.deviceId) + '"' + (x.deviceId === cur ? ' selected' : '') + '>' + esc(x.label || (none + ' ' + (i + 1))) + '</option>').join('') : '<option value="">No ' + none.toLowerCase() + ' found</option>');
        $('mtPreMicSel').innerHTML = opt(d.mics, M.prefs.micId || (M.micTrack && M.micTrack.getSettings().deviceId), 'Microphone');
        $('mtPreCamSel').innerHTML = opt(d.cams, M.prefs.camId || (M.camRaw && M.camRaw.getVideoTracks()[0].getSettings().deviceId), 'Camera');
        if (!$('mtMe').hidden || true) renderMe(true);
    }
    Meet.on('devices', fillDevices);
    $('mtPreMicSel').onchange = (e) => M.switchMic(e.target.value).catch((err) => Meet.toast('error', err.message));
    $('mtPreCamSel').onchange = (e) => M.switchCam(e.target.value).catch((err) => Meet.toast('error', err.message));

    async function startPreview() {
        M.proc.light = M.prefs.light || 0;
        try {
            await M.setMic(true);
        } catch (e) {
            $('mtPreNote').innerHTML += '<div class="text-warning mt-1"><i class="bx bx-error"></i> ' + esc(e.message) + '</div>';
        }
        try {
            await M.setCam(true);
        } catch (e) {
            $('mtPreNote').innerHTML += '<div class="text-warning mt-1"><i class="bx bx-error"></i> ' + esc(e.message) + '</div>';
        }
        const bg = M.prefs.bg;
        if (bg && bg.mode && bg.mode !== 'none' && !bg.custom) M.setBackground(bg).catch(() => null);
        if (M.prefs.filter && Meet.filters && Meet.filters.get(M.prefs.filter)) M.setFilter(M.prefs.filter).catch(() => null);
        if (M.prefs.smooth > 0.01) M.setSmooth(M.prefs.smooth).catch(() => null);
        M.listDevices();
        refreshLocalButtons();
        previewLoop();
    }

    // ------------------------------------------------------------------
    // Background picker (before joining and in Me)
    // ------------------------------------------------------------------

    function renderBgPicker(box) {
        const bgs = Meet.BACKGROUNDS || {};
        const cur = M.proc.bg;
        const tile = (spec, label, inner) => '<button type="button" class="mt-bgtile' + (sameBg(cur, spec) ? ' active' : '') + '" data-bg=\'' + esc(JSON.stringify(spec)) + '\' title="' + esc(label) + '">' + inner + '<span>' + esc(label) + '</span></button>';
        let html = tile({ mode: 'none' }, 'None', '<i class="bx bx-block"></i>');
        html += tile({ mode: 'blur' }, 'Blur', '<i class="bx bx-water"></i>');
        html += tile({ mode: 'blur-strong' }, 'Strong blur', '<i class="bx bxs-droplet"></i>');
        for (const key of Object.keys(bgs)) html += tile({ mode: 'image', key }, bgs[key].label, '<canvas data-thumb="' + esc(key) + '" width="160" height="90"></canvas>');
        html += '<label class="mt-bgtile mt-bgupload" title="Use your own picture (stays on this computer)"><i class="bx bx-upload"></i><span>My picture</span><input type="file" accept="image/*" hidden></label>';
        box.innerHTML = chromaControls() + '<div class="mt-bggrid">' + html + '</div><div class="mt-bgstatus" hidden><i class="bx bx-loader-alt bx-spin"></i> Starting the background effect…</div>';
        const colors = Meet.brandColors();
        qsa('canvas[data-thumb]', box).forEach((c) => {
            if (Meet.paintBackgroundThumbAsync) {
                // painted in a worker: a pickerful painted here froze the page for half a second
                Meet.paintBackgroundThumbAsync(c.dataset.thumb, 160, 90, colors).then((th) => th && c.isConnected && c.getContext('2d').drawImage(th, 0, 0, 160, 90)).catch(() => null);
                return;
            }
            try {
                const th = Meet.paintBackgroundThumb ? Meet.paintBackgroundThumb(c.dataset.thumb, 160, 90, colors) : Meet.paintBackground(c.dataset.thumb, 160, 90, colors);
                c.getContext('2d').drawImage(th, 0, 0, 160, 90);
            } catch (e) { /* no thumbnail */ }
        });
        if (cur.mode === 'image' && cur.img && !cur.key) qs('.mt-bgupload', box).classList.add('active');
    }
    /** "I have a real green screen": the colour behind me is swapped for the picture I pick (no segmenter). */
    function chromaControls() {
        const ck = M.proc.chroma || {};
        const hex = '#' + (ck.color || [0, 177, 64]).map((v) => Math.round(v).toString(16).padStart(2, '0')).join('');
        const isBlue = (ck.color || [])[2] > (ck.color || [])[1];
        return '<div class="mt-chroma' + (ck.on ? ' is-on' : '') + '">'
            + '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="mtChromaOn" data-chroma="on"' + (ck.on ? ' checked' : '') + '>'
            + '<label class="form-check-label" for="mtChromaOn"><b>I have a real green screen</b></label></div>'
            + '<div class="mt-chroma-opts"' + (ck.on ? '' : ' hidden') + '>'
            + '<div class="mt-chroma-row"><span class="small text-secondary">Its colour</span>'
            + '<button type="button" class="mt-chip' + (!isBlue ? ' active' : '') + '" data-chroma="green"><span class="mt-chroma-dot" style="background:#00b140"></span>Green</button>'
            + '<button type="button" class="mt-chip' + (isBlue ? ' active' : '') + '" data-chroma="blue"><span class="mt-chroma-dot" style="background:#0047bb"></span>Blue</button>'
            + '<button type="button" class="mt-chip" data-chroma="auto" title="Reads the colour from the top corners of your camera"><i class="bx bx-target-lock"></i>Read it from my camera</button>'
            + '<span class="mt-chroma-dot is-now" style="background:' + hex + '" title="The colour being keyed out"></span></div>'
            + '<label class="small text-secondary d-block mt-1" for="mtChromaSim">How much is keyed out</label>'
            + '<input type="range" class="form-range" id="mtChromaSim" data-chroma="sim" min="0.06" max="0.4" step="0.01" value="' + (ck.sim || 0.16) + '">'
            + '<div class="small text-secondary">Pick a picture below: it takes the screen’s place. More light on the screen and less of its colour on you gives the cleanest edges.</div>'
            + '</div></div>';
    }
    document.addEventListener('click', (e) => {
        const b = e.target.closest('button[data-chroma]');
        if (!b) return;
        const k = b.dataset.chroma;
        const color = k === 'green' ? '#00b140' : k === 'blue' ? '#0047bb' : 'auto';
        M.setChroma({ color }).then(() => qsa('.mt-chroma').forEach((el) => (el.outerHTML = chromaControls())));
    });
    document.addEventListener('input', (e) => {
        if (!(e.target.dataset && e.target.dataset.chroma === 'sim')) return;
        // while dragging: straight onto the camera (setChroma would redraw the panel under the slider)
        const sim = Math.min(0.45, Math.max(0.04, Number(e.target.value) || 0.16));
        M.proc.chroma.sim = sim;
        M.prefs.chroma = Object.assign({}, M.prefs.chroma || M.proc.chroma, { sim });
        M.savePrefs();
    });
    document.addEventListener('change', (e) => {
        if (!(e.target.dataset && e.target.dataset.chroma === 'on')) return;
        const on = e.target.checked;
        M.setChroma({ on }).then(() => {
            qsa('.mt-chroma').forEach((el) => (el.outerHTML = chromaControls()));
            if (on && M.proc.bg.mode !== 'image') Meet.toast('info', 'Now pick a picture to put where your green screen is.');
        });
    });
    function sameBg(a, b) {
        return a.mode === b.mode && (a.mode !== 'image' || (a.key || null) === (b.key || null));
    }
    document.addEventListener('click', (e) => {
        const t = e.target.closest('[data-bg]');
        if (!t) return;
        const spec = JSON.parse(t.dataset.bg);
        const box = t.closest('.mt-bgpicker, #mtPreBgs, #mtMe');
        qsa('.mt-bgtile', box).forEach((x) => x.classList.toggle('active', x === t));
        M.setBackground(spec).catch((err) => {
            Meet.toast('error', err.message);
            qsa('.mt-bgtile[data-bg]').forEach((x) => x.classList.toggle('active', sameBg(M.proc.bg, JSON.parse(x.dataset.bg))));
        });
    });
    document.addEventListener('change', (e) => {
        const inp = e.target;
        if (!inp.closest || !inp.closest('.mt-bgupload') || !inp.files || !inp.files[0]) return;
        const img = new Image();
        img.onload = () => {
            M.setBackground({ mode: 'image', img }).catch((err) => Meet.toast('error', err.message));
            qsa('.mt-bgtile', inp.closest('.mt-bggrid')).forEach((x) => x.classList.toggle('active', x === inp.closest('.mt-bgupload')));
        };
        img.src = URL.createObjectURL(inp.files[0]);
    });
    Meet.on('bg-loading', (on) => qsa('.mt-bgstatus:not(.mt-fxstatus):not(.mt-beautystatus)').forEach((el) => (el.hidden = !on)));

    // ------------------------------------------------------------------
    // Fun filters (before joining and in Me): group tabs, then tiles
    // ------------------------------------------------------------------

    let fxGroup = '', fxLoading = false;
    function renderFxPicker(box) {
        const FX = Meet.filters;
        if (!box || !FX) return;
        const cur = M.proc.filter ? M.proc.filter.key : '';
        const group = fxGroup || (cur ? M.proc.filter.cat : FX.cats[0].key);
        const tabs = FX.cats.map((c) => '<button type="button" class="mt-fxcat' + (c.key === group ? ' active' : '') + '" data-fxcat="' + esc(c.key) + '" aria-pressed="' + (c.key === group) + '">' + esc(c.label) + '</button>').join('');
        const tile = (key, label, inner) => '<button type="button" class="mt-bgtile mt-fxtile' + (key === cur ? ' active' : '') + '" data-fun-fx="' + esc(key) + '" title="' + esc(label) + '" aria-pressed="' + (key === cur) + '">' + inner + '<span>' + esc(label) + '</span></button>';
        let html = tile('', 'None', '<i class="bx bx-block"></i>');
        for (const f of FX.list) if (f.cat === group) html += tile(f.key, f.label, '<canvas data-fxthumb="' + esc(f.key) + '" width="120" height="90"></canvas>');
        box.innerHTML = '<div class="mt-fxcats" aria-label="Filter groups">' + tabs + '</div><div class="mt-bggrid mt-fxgrid">' + html + '</div>'
            + '<div class="mt-bgstatus mt-fxstatus"' + (fxLoading ? '' : ' hidden') + '><i class="bx bx-loader-alt bx-spin"></i> Starting face tracking…</div>';
        qsa('canvas[data-fxthumb]', box).forEach((c) => {
            if (FX.thumbAsync) {
                FX.thumbAsync(c.dataset.fxthumb, c.width, c.height).then((th) => th && c.isConnected && c.getContext('2d').drawImage(th, 0, 0)).catch(() => null);
                return;
            }
            try {
                FX.thumb(c, c.dataset.fxthumb);
            } catch (e) { /* no thumbnail */ }
        });
    }
    document.addEventListener('click', (e) => {
        const tab = e.target.closest('[data-fxcat]');
        if (tab) {
            fxGroup = tab.dataset.fxcat;
            renderFxPicker(tab.closest('.mt-fxpicker, #mtPreFxs'));
            return;
        }
        const t = e.target.closest('[data-fun-fx]');
        if (!t) return;
        const key = t.dataset.funFx;
        qsa('.mt-fxtile').forEach((x) => {
            const on = x.dataset.funFx === key;
            x.classList.toggle('active', on);
            x.setAttribute('aria-pressed', on);
        });
        M.setFilter(key || null).then((on) => {
            const f = on && key && Meet.filters.get(key);
            if (f && f.hint) Meet.toast('info', f.hint);
        }).catch((err) => {
            Meet.toast('error', err.message);
            qsa('.mt-fxtile').forEach((x) => x.classList.toggle('active', x.dataset.funFx === (M.prefs.filter || '')));
        });
    });
    Meet.on('fx-loading', (on) => {
        fxLoading = on;
        qsa('.mt-fxstatus').forEach((el) => (el.hidden = !on));
    });

    // ------------------------------------------------------------------
    // "Getting … ready" over my own picture while an effect gets ready
    // (Meet.media.preparing, meet-media.js): the others keep seeing me as
    // I was until it is on. Only on this screen: it is not drawn on the
    // stage, so it is never in a recording or a live video.
    // ------------------------------------------------------------------

    let prepTimer = 0, prepAt = '';
    const prepText = (x) => (x.kind === 'smooth' ? 'Getting skin smoothing ready…' : x.label === 'the blur' ? 'Getting the blur ready…' : 'Getting “' + x.label + '” ready…');
    function prepShow() {
        const x = M.preparing;
        qsa('.mt-prep').forEach((el) => {
            el.hidden = !x;
            if (x) el.querySelector('b').textContent = prepText(x);
        });
        prepAt = '';
        if (x) prepPlace();
    }
    Meet.on('fx-prep', (x) => {
        clearTimeout(prepTimer);
        // a quick one (the model ready, the picture painted before) shows no loader at all
        if (!x || qsa('.mt-prep').some((el) => !el.hidden)) prepShow();
        else prepTimer = setTimeout(prepShow, 180);
    });
    /** Over my picture on the stage; a small note at the top when I am not on it. */
    function prepPlace() {
        const el = $('mtPrep');
        if (!el || el.hidden) return;
        const S = Meet.stage, cv = S && S.canvas;
        const h = cv && cv.clientWidth && (S.hitboxes || []).find((b) => b.key === Meet.me.peerId && b.kind === 'cam');
        let at = 'float';
        if (h) {
            const k = cv.clientWidth / S.W, [x, y, w, hh] = h.rect.map((v) => Math.round(v * k));
            at = [x, y, w, hh].join(',');
            if (at !== prepAt) {
                el.style.left = x + 'px';
                el.style.top = y + 'px';
                el.style.width = w + 'px';
                el.style.height = hh + 'px';
                el.classList.toggle('is-small', w < 240);
            }
        } else if (prepAt !== 'float') {
            el.style.cssText = '';
        }
        el.classList.toggle('is-float', !h);
        prepAt = at;
    }
    Meet.on('rendered', () => M.preparing && prepPlace());

    // ------------------------------------------------------------------
    // Joining
    // ------------------------------------------------------------------

    $('mtJoinForm').onsubmit = async (e) => {
        e.preventDefault();
        const name = $('mtName').value.trim();
        const headline = $('mtHeadline').value.trim();
        if (!name) {
            $('mtName').focus();
            return;
        }
        if (C.hasPasscode && !$('mtPass').value.trim() && !(Meet.saved() || {}).peerId) {
            $('mtPass').focus();
            Meet.toast('info', 'This meeting has a passcode. Type it to join.');
            return;
        }
        const btn = $('mtJoinBtn');
        btn.disabled = true;
        const label = btn.querySelector('span').textContent;
        btn.querySelector('span').textContent = 'Joining…';
        Meet.audio.resume();
        // the sound effects ready before the first press: the made ones take a moment to make, the
        // recorded ones (the applause, cheer, laugh...) are fetched once, one after another
        if (Meet.sfxPrewarm) {
            setTimeout(() => Meet.sfxPrewarm(Meet.audio.ctx).then(() => Object.keys(Meet.SFX).map(Meet.sfxUrl).filter(Boolean)
                .reduce((done, url) => done.then(() => Meet.audio.sfxFile(url)), Promise.resolve())).catch(() => null), 1500);
        }
        try {
            localStorage.setItem('meet:name', name);
            localStorage.setItem('meet:headline', headline);
        } catch (err) { /* not kept */ }
        try {
            await join(name, headline);
        } catch (err) {
            Meet.toast('error', err.message);
            if (err.status === 401 || (err.status === 403 && /passcode/i.test(err.message))) {
                show('mtPassWrap', true);
                $('mtPass').focus();
                $('mtPass').select();
            }
        } finally {
            btn.disabled = false;
            btn.querySelector('span').textContent = label;
        }
    };

    async function join(name, headline) {
        const prev = Meet.saved();
        const body = { code: C.code, name, headline };
        if (C.ticket) body.ticket = C.ticket;
        else if (C.guestPass) body.who = C.guestPass;
        if (C.registration && C.registration.token) body.registration = C.registration.token;
        if (C.hasPasscode) body.passcode = $('mtPass').value.trim();
        if (prev && prev.peerId && prev.secret) body.rejoin = { peerId: prev.peerId, secret: prev.secret };
        const d = await Meet.api('join', body);
        // the host asked guests to join with their microphone off
        if (!isAdmin && d.room && d.room.settings && d.room.settings.muteOnEntry && M.micOn && d.role === 'guest') {
            await M.setMic(false).catch(() => null);
            refreshLocalButtons();
            Meet.toast('info', 'The host asked everyone to join muted. Press the mic button (or M) to talk.');
        }
        Meet.me = Object.assign(Meet.me, { peerId: d.peerId, secret: d.secret, role: d.role, status: d.status, name, headline });
        Meet.save();
        if (d.room) Meet.room = Object.assign({}, Meet.room, d.room);
        applyGuestLimits();
        if (d.ice) Meet.rtc.setIce(d.ice);
        Meet.seed(d);
        Meet.emit('joined', d); // meet-engine (the room's connection now), meet-webinar (my place)
        if (d.scene) S.apply(d.scene);
        M.publishStreams();
        Meet.setMeta({ mic: M.micOn, cam: M.camOn, hand: false });
        Meet.startPolling();
        if (d.status === 'in') enterRoom();
        else if (d.status === 'waiting') {
            $('mtLobbyTitle').textContent = (d.room && d.room.title) || C.title;
            screen('mtLobby');
        }
    }

    Meet.on('status', (status, before) => {
        if (status === 'in' && before !== 'in') {
            enterRoom();
            return;
        }
        if (status === 'gone' || status === 'removed' || status === 'denied' || status === 'ended' || status === 'left') {
            const what = Meet.webinar ? 'webinar' : 'meeting';
            const texts = {
                removed: ['You were removed', 'A host removed you from this ' + what + '.'],
                denied: ['You were not let in', 'A host declined your request to join.'],
                ended: ['The ' + what + ' has ended', Meet.endMessage || (Meet.webinar && !Meet.isHost() ? 'Thanks for joining!' : 'The host ended the ' + what + ' for everyone. Thanks for joining!')],
                left: ['You left the ' + what, Meet.endMessage || ''],
                gone: ['You are no longer in the ' + what, 'Join again to continue.'],
            }[status];
            // the host's webinar time ran out, or their free minutes did while they talked: what to do next, from here
            if (status === 'ended' && Meet.endMessage && isAdmin && C.webinarTimeUrl && /webinar time/i.test(Meet.endMessage)) {
                $('mtEndUpgrade').href = C.webinarTimeUrl;
                $('mtEndUpgrade').innerHTML = '<i class="bx bx-time-five"></i>Buy webinar time';
                show('mtEndUpgrade', true);
            } else if (isAdmin && C.upgradeUrl && Meet.minutesUsedUp && Meet.minutesUsedUp()) {
                $('mtEndUpgrade').href = C.upgradeUrl;
                show('mtEndUpgrade', true);
            }
            finish(texts[0], texts[1], status !== 'removed' && status !== 'denied');
        }
    });

    // ------------------------------------------------------------------
    // The meeting
    // ------------------------------------------------------------------

    let entered = false, joinedAt = 0;
    function enterRoom() {
        if (entered) return;
        entered = true;
        joinedAt = Date.now();
        cancelAnimationFrame(pre.raf);
        screen('mtRoom');
        document.body.classList.toggle('mt-is-host', Meet.isHost());
        document.body.classList.toggle('mt-can-record', canRecord());
        document.body.classList.toggle('mt-can-live', Meet.live.mine() && Meet.live.supported());
        $('mtTitle').textContent = Meet.room.title || C.title || 'Meeting';
        const big = canRecord();
        const dims = S.stageSize(big ? 1080 : 720); // in the shape the Studio chose (landscape, portrait, square...)
        S.mount($('mtStage'), dims.w, dims.h);
        fitStage();
        renderReactMenu();
        renderSfxMenu();
        renderPeople();
        renderMe();
        if (Meet.isHost()) renderStudio();
        openSide(window.innerWidth >= 1200 ? 'chat' : null);
        refreshLocalButtons();
        if (canRecord()) checkLeftovers();
        // TURN credentials expire: fetch fresh ones now and then
        setInterval(() => Meet.api('ice', null, 'GET').then((ice) => Meet.emit('ice', ice)).catch(() => null), 4 * 3600 * 1000); // meet-engine: for direct connections
        // the host's page keeps its sign-in and CSRF token fresh through a long meeting (the recording's last word to the server, library uploads)
        if (isAdmin && C.csrfUrl) {
            setInterval(() => fetch(C.csrfUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then((r) => r.json()).then((d) => d && d.token && document.querySelector('meta[name="csrf-token"]').setAttribute('content', d.token)).catch(() => null), 20 * 60 * 1000);
        }
        if (Meet.canSpeak()) Meet.toast('success', 'You are in. Share the invite link to bring people in.', '');
        else Meet.toast('info', 'You’re in the audience. Chat, react, or raise your hand to ask to speak.');
        const preLobby = $('mtPreLobby');
        if (isAdmin && preLobby && preLobby.checked !== !!((Meet.room && Meet.room.settings) || C.settings || {}).lobby) setLobby(preLobby.checked);
        refreshLobby();
    }

    function fitStage() {
        const wrap = $('mtStageWrap'), box = $('mtStageBox');
        const w = wrap.clientWidth - 16, h = wrap.clientHeight - 16;
        const aw = S.W || 16, ah = S.H || 9; // the stage's own shape: a portrait stage stands up in the middle
        // the Studio's margin while editing (meet-studio.js): a share of the stage on each side ("Outside"), plus pixels (the rulers)
        const pad = (document.body.dataset.mtPad || '0,0').split(',').map(Number), pf = pad[0] || 0, pm = pad[1] || 0;
        const s = Math.max(0.0005, Math.min((w - 2 * pm) / (aw * (1 + 2 * pf)), (h - 2 * pm) / (ah * (1 + 2 * pf))));
        box.style.width = Math.floor(s * aw) + 'px';
        box.style.height = Math.floor(s * ah) + 'px';
        document.body.classList.toggle('mt-stage-tall', ah > aw * 1.05);
    }
    window.addEventListener('resize', fitStage);
    Meet.on('stage-size', () => requestAnimationFrame(fitStage));
    if (window.ResizeObserver) new ResizeObserver(fitStage).observe($('mtStageWrap'));

    // the clock, people count, REC badge
    setInterval(() => {
        if (!entered) return;
        const since = Meet.epochMs ? (Meet.now() - Meet.epochMs) / 1000 : (Date.now() - joinedAt) / 1000;
        $('mtClock').textContent = Meet.fmt(since);
        $('mtCount').textContent = Meet.headcount();
        const Rec = Meet.recorder;
        const recOn = Rec.state === 'recording' || Rec.state === 'paused' || Meet.recordingOn;
        show('mtRecBadge', recOn);
        $('mtRecBadge').classList.toggle('mt-paused', Rec.state === 'paused');
        $('mtRecTime').textContent = Rec.state === 'recording' || Rec.state === 'paused' ? Meet.fmt(Rec.elapsed()) : '';
        const rb = $('mtRecBtn');
        rb.classList.toggle('mt-recording', Rec.state === 'recording' || Rec.state === 'paused');
        rb.classList.toggle('mt-paused', Rec.state === 'paused');
        rb.querySelector('span').textContent = Rec.state === 'recording' || Rec.state === 'paused' ? Meet.fmt(Rec.elapsed()) : 'Record';
        const ri = rb.querySelector('i');
        const icon = Rec.state === 'paused' ? 'bx bx-pause-circle' : 'bx bx-radio-circle-marked';
        if (ri && ri.className !== icon) ri.className = icon;
        const tip = Rec.state === 'recording' ? 'Pause or stop the recording' : Rec.state === 'paused' ? 'Paused: resume or stop the recording' : 'Record this meeting';
        if (rb.title !== tip) rb.title = tip;
        const recEl = $('mtRecElapsed');
        if (recEl) recEl.textContent = Meet.fmt(Rec.elapsed());
        const fpsEl = $('mtRecFps');
        if (fpsEl && Rec.state === 'recording') {
            const fps = S.fps || 0;
            fpsEl.textContent = fps ? fps + ' fps' : '';
            fpsEl.className = fps && fps < 18 ? 'text-warning' : 'text-secondary';
            if (fps && fps < 12 && Rec.elapsed() > 8 && !lowFpsTold) {
                lowFpsTold = true;
                Meet.toast('warning', 'This computer is drawing the recording at only ' + fps + ' frames a second. Close other apps, or record in 720p next time (Studio > Record).');
            }
        }
    }, 500);
    let lowFpsTold = false;
    let toldRecording = false;
    Meet.on('recording', (on) => {
        if (on && !toldRecording && Meet.recorder.state === 'idle') {
            toldRecording = true;
            Meet.toast('warning', 'This ' + (Meet.webinar ? 'webinar' : 'meeting') + ' is being recorded.', 'REC');
        }
    });
    Meet.on('room', (room, was) => {
        $('mtTitle').textContent = room.title || C.title;
        show('mtLockBadge', !!room.locked);
        refreshLobby();
        if (!!room.locked !== !!was.locked && entered) {
            renderPeople();
            if (Meet.isHost()) Meet.toast('info', room.locked ? 'The ' + (Meet.webinar ? 'webinar' : 'meeting') + ' is locked: nobody new can join until a host unlocks it.' : 'Unlocked: people can join again.');
        }
        if (JSON.stringify(room.settings) !== JSON.stringify(was.settings)) {
            renderPeople();
            renderSfxMenu();
            applyGuestLimits();
            fillChatTo();
        }
    });
    // breakout rooms opened, closed or someone moved: the People list shows who is where
    Meet.on('breakout', () => {
        if (entered) renderPeople();
    });
    // a host unlocks from the badge too
    $('mtLockBadge').onclick = async () => {
        if (!Meet.isHost()) return;
        if (!(await Meet.ask({ title: 'Unlock the ' + (Meet.webinar ? 'webinar' : 'meeting') + '?', body: 'People with the link can join again.', ok: 'Unlock' }))) return;
        api('host', { action: 'unlock' }).then(() => Meet.pollSoon()).catch(() => null);
    };
    Meet.on('offline', () => show('mtNetBadge', true));
    Meet.on('online', () => show('mtNetBadge', false));
    Meet.on('role', () => {
        document.body.classList.toggle('mt-is-host', Meet.isHost());
        renderPeople();
        if (Meet.isHost()) renderStudio();
        Meet.toast('info', Meet.isHost() ? 'You are now a co-host.' : 'You are no longer a co-host.');
    });

    $('mtCopyLink').onclick = () => {
        const url = C.joinUrl || location.origin + location.pathname;
        (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(() => Meet.toast('success', 'Invite link copied: ' + url))
            .catch(() => Meet.ask({ title: 'Copy the invite link', body: 'Select the link and copy it, then send it to the people you are inviting.', input: { value: url, readonly: true }, ok: 'Done', cancel: false }));
    };

    // ------------------------------------------------------------------
    // The limits: a countdown in the last 5 minutes (toasts at 5 and 1), also
    // when the host's webinar time ran out (what is left of it: meet-engine)
    // ------------------------------------------------------------------

    const limitTold = new Set();
    let limitState = null;
    Meet.on('limit', (limit) => {
        limitState = limit ? Object.assign({}, limit, { seenAt: Date.now() }) : null;
        if (limit) {
            const mins = limit.left > 60 ? 5 : 1;
            const key = limit.reason + ':' + mins;
            if (!limitTold.has(key)) {
                limitTold.add(key);
                Meet.toast('warning', limit.message + ' (' + (mins === 5 ? 'about 5 minutes' : 'less than a minute') + ' left)', mins === 5 ? 'Ending soon' : 'Ending in a minute');
            }
        }
        renderLimit();
    });
    function renderLimit() {
        const box = $('mtLimit');
        if (!box) return;
        if (!limitState || finished) {
            show(box, false);
            return;
        }
        const left = Math.max(0, Math.round((limitState.endsAt - Meet.now()) / 1000));
        box.innerHTML = '<i class="bx bx-time-five"></i><span>' + esc(limitState.message) + '</span><b>' + Meet.fmt(left) + '</b>'
            + (isAdmin && C.webinarTimeUrl && limitState.reason === 'webinarTime' ? '<a href="' + esc(C.webinarTimeUrl) + '" target="_blank" rel="noopener">Buy webinar time</a>' : '');
        box.classList.toggle('mt-limit-urgent', left <= 60);
        show(box, true);
    }
    setInterval(renderLimit, 1000);

    // ------------------------------------------------------------------
    // The bar
    // ------------------------------------------------------------------

    $('mtMic').onclick = toggleMic;
    $('mtCam').onclick = toggleCam;
    $('mtBgBtn').onclick = () => openSide('me');
    $('mtFxBtn').onclick = () => {
        openSide('me');
        const el = qs('#mtMe [data-me-fx]');
        if (el) el.scrollIntoView({ block: 'start', behavior: 'smooth' });
    };
    // phones (iPhone, Android) cannot share their screen from a browser: no Share button there
    show('mtShare', !!(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia));
    $('mtShare').onclick = async () => {
        if (!Meet.isHost() && (Meet.room.settings || {}).guestsScreen === false) {
            Meet.toast('info', 'The host turned screen sharing off for guests.');
            return;
        }
        const mine = M.screens.filter((s) => s.kind === 'screen');
        // a computer can also show a phone (meet-phone.js: an Android phone on a USB cable, an iPhone through QuickTime)
        const phone = !!(Meet.phone && Meet.phone.offer());
        if (mine.length || phone) {
            const choices = [];
            if (mine.length) choices.push({ value: 'stop', label: 'Stop sharing', cls: 'btn-outline-light' });
            if (phone) choices.push({ value: 'phone', label: Meet.phone.mirror ? 'My phone (showing)' : 'My phone', cls: 'btn-outline-light' });
            choices.push({ value: 'more', label: mine.length ? 'Share another screen' : 'Screen, window or tab', cls: 'btn-primary' });
            const pick = await Meet.ask({
                title: mine.length ? 'You are already sharing' : 'What do you want to show?',
                body: mine.length ? 'Share another screen too, show your phone, or stop sharing what is on the stage?' : 'A screen, a window or a browser tab, or your phone’s screen over a USB cable.',
                choices,
            });
            if (pick === 'stop') mine.forEach((s) => M.stopScreen(s.id));
            if (pick === 'phone') return Meet.phone.open();
            if (pick !== 'more') return;
        }
        try {
            await M.startScreen();
        } catch (e) {
            if (e && e.name !== 'NotAllowedError') Meet.toast('error', 'Sharing did not start: ' + e.message);
        }
    };
    $('mtHand').onclick = () => setHand(!Meet.meta().hand);
    function setHand(on) {
        if (on && !Meet.may('guestsHand')) {
            Meet.toast('info', Meet.notAllowed.guestsHand);
            return;
        }
        if (Meet.webinarHand && Meet.webinarHand(on)) return; // a webinar's audience: the host's list of hands
        Meet.setMeta({ hand: on });
        refreshLocalButtons();
        if (on) Meet.rtc.broadcast({ t: 'react', e: '✋', name: Meet.me.name });
    }
    $('mtChatBtn').onclick = () => toggleSide('chat');
    $('mtPeopleBtn').onclick = () => toggleSide('people');
    $('mtPeopleChip').onclick = () => toggleSide('people');
    $('mtStudioBtn').onclick = () => toggleSide('studio');
    $('mtSideClose').onclick = () => openSide(null);
    $('mtRecBtn').onclick = () => recordToggle();
    $('mtLiveBtn').onclick = () => {
        if (Meet.live.running()) {
            Meet.live.askStop();
            return;
        }
        openStudioSec('live');
    };
    qsa('#mtTabs [data-tab]').forEach((b) => (b.onclick = () => openSide(b.dataset.tab)));

    let sideTab = null;
    Meet.sideTab = () => sideTab;
    function openSide(tab) {
        sideTab = tab;
        show('mtSide', !!tab);
        document.body.classList.toggle('mt-side-open', !!tab);
        qsa('#mtTabs [data-tab]').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
        qsa('.mt-pane').forEach((p) => (p.hidden = p.dataset.pane !== tab));
        $('mtChatBtn').classList.toggle('mt-on', tab === 'chat');
        $('mtPeopleBtn').classList.toggle('mt-on', tab === 'people');
        $('mtStudioBtn').classList.toggle('mt-on', tab === 'studio');
        if (tab === 'chat') {
            unread = 0;
            updateUnread();
            const list = $('mtChatList');
            list.scrollTop = list.scrollHeight;
            if (window.innerWidth > 800) setTimeout(() => $('mtChatInput').focus(), 50);
        }
        if (tab === 'me') renderMe();
        if (tab === 'studio') renderStudio();
        if (tab === 'people' && Meet.webinar && Meet.isHost()) Meet.pollSoon(); // the audience's names
        setTimeout(fitStage, 0);
        Meet.emit('side', tab); // the Rooms and Notes tabs draw themselves (meet-breakout, meet-notes)
        const active = tab && document.querySelector('#mtTabs [data-tab="' + tab + '"]');
        if (active) active.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
    // more tabs than fit: the strip scrolls sideways (the mouse wheel too), with a fade on the side there is more
    const tabStrip = $('mtTabs');
    function tabFades() {
        tabStrip.classList.toggle('mt-tabs-more', tabStrip.scrollWidth - tabStrip.clientWidth - tabStrip.scrollLeft > 2);
        tabStrip.classList.toggle('mt-tabs-less', tabStrip.scrollLeft > 2);
    }
    tabStrip.addEventListener('scroll', tabFades, { passive: true });
    tabStrip.addEventListener('wheel', (e) => {
        if (Math.abs(e.deltaY) <= Math.abs(e.deltaX) || tabStrip.scrollWidth <= tabStrip.clientWidth) return;
        tabStrip.scrollLeft += e.deltaY;
        e.preventDefault();
    }, { passive: false });
    if (window.ResizeObserver) new ResizeObserver(tabFades).observe(tabStrip);
    new MutationObserver(tabFades).observe(tabStrip, { subtree: true, attributes: true, attributeFilter: ['hidden', 'class'] });
    const toggleSide = (tab) => openSide(sideTab === tab ? null : tab);
    Meet.openSide = openSide;
    Meet.sideTab = () => sideTab;

    // leaving
    $('mtLeave').onclick = (e) => {
        if (Meet.isHost()) {
            const menu = bootstrap.Dropdown.getOrCreateInstance($('mtLeave'));
            menu.toggle();
            e.stopPropagation();
            return;
        }
        leave(false);
    };
    qsa('#mtLeaveMenu [data-leave]').forEach((b) => (b.onclick = () => leave(b.dataset.leave === 'all')));

    async function leave(all) {
        const Rec = Meet.recorder;
        if (Rec.state === 'recording' || Rec.state === 'paused') {
            if (!(await Meet.ask({ title: 'Stop the recording and leave?', body: stoppingNote(Rec), ok: 'Stop and leave', danger: true }))) return;
            await Rec.stop();
        }
        if (Meet.live.state === 'live') {
            if (!(await Meet.ask({ title: 'Stop the live video and leave?', body: 'It ends on every platform when you leave.', ok: 'Stop and leave', danger: true }))) return;
            await Meet.live.stop();
        }
        const what = Meet.webinar ? 'webinar' : 'meeting';
        if (all) {
            if (!(await Meet.ask({ title: 'End the ' + what + ' for everyone?', body: Meet.webinar ? 'The audience sees your last seconds, then the webinar closes for everyone.' : 'Everyone in the room leaves and the call closes.', ok: 'End ' + what, danger: true }))) return;
            if (Meet.cast) await Meet.cast.quit(true);
            await Meet.api('host', { action: 'end' }).catch((e) => Meet.toast('error', e.message));
        } else if (Meet.cast && Meet.cast.running()) {
            if (!(await Meet.ask({ title: 'Leave the webinar?', body: 'The audience waits and sees “Back in a moment” until you return. To finish for good, choose “End the webinar for everyone”.', ok: 'Leave for now', danger: true }))) return;
        }
        if (Meet.cast) await Meet.cast.quit(false);
        await Meet.api('leave', {}).catch(() => null);
        finish(all ? 'You ended the ' + what : 'You left the ' + what, '', true);
    }

    let finished = false;
    function finish(title, text, canRejoin) {
        if (finished) return;
        finished = true;
        Meet.stopPolling();
        if (Meet.cast) Meet.cast.quit(Meet.me.status === 'ended', Meet.endMessage); // it ended by itself: the audience gets what is left first
        Meet.rtc.closeAll();
        M.screens.slice().forEach((s) => M.stopScreen(s.id));
        if (Meet.recorder.state === 'recording' || Meet.recorder.state === 'paused') Meet.recorder.stop();
        if (Meet.live.running()) Meet.live.quit();
        M.setCam(false).catch(() => null);
        M.setMic(false).catch(() => null);
        if (M.micStream) M.micStream.getTracks().forEach((t) => t.stop());
        M.micStream = null;
        M.micTrack = null;
        if (Meet.music.el) Meet.music.el.pause();
        if (Meet.yt && Meet.yt.stop) Meet.yt.stop(); // music and sound effects from YouTube play in YouTube's own player
        Meet.applyMedia([]);
        $('mtEndTitle').textContent = title;
        $('mtEndText').textContent = (text || '') + (Meet.recorder.saving ? (text ? ' ' : '') + KEEP_TAB_OPEN : '');
        show('mtRejoin', !!canRejoin);
        show('mtLimit', false);
        if (isAdmin && C.rec && C.rec.recordingsUrl) {
            const a = $('mtEndRecordings');
            a.href = C.rec.recordingsUrl;
            show(a, true);
        }
        if (isAdmin && C.roomsUrl) {
            $('mtEndRooms').href = C.roomsUrl;
            show('mtEndRooms', true);
        }
        screen('mtEnd');
        // the recording's state (saving into the folder, saved, or kept in the browser) shows under the end screen's text
        if (Meet.recorder.saving || $('mtEndSaving').innerHTML) show('mtEndSaving', true);
        Meet.emit('left-room'); // a recording waiting for the host's Google Drive or Dropbox goes now (meet-cloud.js)
    }
    $('mtRejoin').onclick = () => location.reload();
    $('mtLobbyLeave').onclick = async () => {
        await Meet.api('leave', {}).catch(() => null);
        Meet.forget();
        finish('You left', 'You were not let in yet.', true);
    };
    window.addEventListener('pagehide', () => {
        if (!Meet.me.peerId || finished) return;
        try {
            navigator.sendBeacon(C.api.leave, new Blob([JSON.stringify({ peer: Meet.me.peerId, secret: Meet.me.secret })], { type: 'text/plain' }));
        } catch (e) { /* the server notices by itself */ }
    });

    // keyboard: M mic, V camera, H hand, C chat, P picture
    document.addEventListener('keydown', (e) => {
        if (!entered || finished || e.ctrlKey || e.metaKey || e.altKey) return;
        const tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable) return;
        const k = e.key.toLowerCase();
        if (k === 'm') toggleMic();
        else if (k === 'v') toggleCam();
        else if (k === 'h') setHand(!Meet.meta().hand);
        else if (k === 'c') toggleSide('chat');
        else if (k === 'p') snapStage();
        else return;
        e.preventDefault();
    });

    // ------------------------------------------------------------------
    // Pictures (meet-snap.js), saved on this computer: the stage (or the
    // webinar's video I watch), a person on it (hosts, from its menu), my
    // camera (before joining, and in Me)
    // ------------------------------------------------------------------

    const Snap = window.MeetlySnap;
    /** My camera as the others see it (its background, beauty and filters; not mirrored), or null when it is off. */
    function myCamera() {
        const src = M.camOn && M.camRaw ? (M.proc.active() ? M.proc.out : M.proc.video) : null;
        return src && (src.videoWidth || src.width > 2) ? src : null;
    }
    /** Where a picture on the stage is on the screen (for the flash). */
    function onScreen(hit) {
        const b = S.canvas.getBoundingClientRect(), [x, y, w, h] = hit.rect;
        return { left: b.left + x / S.W * b.width, top: b.top + y / S.H * b.height, width: w / S.W * b.width, height: h / S.H * b.height };
    }
    function snap(src, opts) {
        if (!Snap) return;
        // in the room its card shows over the stage's top left, clear of the panel on the right and the bar
        Snap.take(src, Object.assign({ place: entered ? 'top-left' : 'bottom' }, opts)).catch((e) => Meet.toast('error', e.message));
    }
    /** Picture: what I see in the middle, the stage, or the webinar's video while I watch it. */
    function snapStage() {
        const watching = Meet.watch && Meet.watch.active;
        const src = watching ? Meet.watch.picture() : S.canvas;
        if (!src) return Meet.toast('info', Meet.ios ? 'On an iPhone, take a screenshot instead: press the side button and volume up together.' : 'The video isn’t showing yet. Try again in a moment.');
        snap(src, { name: C.title || (Meet.webinar ? 'Webinar' : 'Meeting'), flash: $('mtStageBox') });
    }
    function snapPerson(key) {
        const hit = S.hitboxes.slice().reverse().find((h) => h.key === key);
        if (!hit) return Meet.toast('info', 'That picture isn’t on the stage now.');
        snap(S.canvas, { name: hit.name || C.title || 'Picture', crop: hit.rect, flash: onScreen(hit) });
    }
    function snapMe(flashOn) {
        const src = myCamera();
        if (!src) return Meet.toast('info', 'Turn your camera on first.');
        const mine = entered && S.hitboxes.slice().reverse().find((h) => h.key === Meet.me.peerId && h.kind === 'cam');
        snap(src, { name: Meet.me.name || $('mtName').value.trim() || 'Me', flash: mine ? onScreen(mine) : flashOn });
    }
    $('mtSnapBtn').onclick = snapStage;
    $('mtPreSnap').onclick = () => snapMe(qs('.mt-preview-box'));
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-snap-me]');
        if (b) snapMe($('mtStageBox'));
    });

    // ------------------------------------------------------------------
    // Data channel messages and server events
    // ------------------------------------------------------------------

    const roleOf = (peerId) => {
        const p = Meet.people.get(peerId);
        return p ? p.role : 'guest';
    };
    Meet.on('dc', (msg, from) => {
        if (!msg || !msg.t) return;
        const fromHost = roleOf(from) === 'host' || roleOf(from) === 'cohost';
        if (msg.t === 'chat' && msg.m && !msg.m.to) addChat(msg.m); // private messages come from the server only
        else if (msg.t === 'sfx' && (fromHost || (Meet.room.settings || {}).guestsSfx)) {
            // (a sound the board now has as a file plays from the file, even when someone with the
            // page from before still sends its YouTube clip)
            if (msg.yt && Meet.yt && !(Meet.sfxUrl && Meet.sfxUrl(msg.key))) {
                Meet.yt.sfx({ yt: msg.yt, s: msg.s, e: msg.e, title: msg.title });
                if (msg.name) flashSfx(msg.name);
            } else {
                playSfxLocal(msg.key || (msg.url ? { url: msg.url } : null), msg.name);
            }
        }
        else if (msg.t === 'react' && msg.e && (fromHost || (Meet.room.settings || {}).guestsReact !== false)) S.react(Meet.emoji ? Meet.emoji.clip(msg.e) : Array.from(String(msg.e)).slice(0, 10).join(''), msg.name); // one emoji, a long sequence kept whole
        else if (msg.t === 'scene' && fromHost && msg.scene && msg.v > Meet.sceneVersion()) {
            Meet.bumpSceneVersion(msg.v);
            S.apply(msg.scene);
        }
    });
    Meet.on('scene', (scene) => S.apply(scene));
    Meet.on('signal', (s) => {
        if (s.kind !== 'event' || !s.data) return;
        const type = s.data.type;
        if (type === 'mute' && M.micOn) {
            M.setMic(false).then(refreshLocalButtons);
            Meet.toast('info', 'A host muted your microphone. Press M to talk again.');
        } else if (type === 'removed') {
            Meet.me.status = 'removed';
            Meet.emit('status', 'removed', 'in');
        }
    });
    Meet.on('autoplay-blocked', () => show('mtUnlock', true));
    qs('#mtUnlock button').onclick = () => {
        Meet.audio.resume();
        Meet.rtc.peers.forEach((p) => p.audio && p.audio.play().catch(() => null));
        show('mtUnlock', false);
    };

    // ------------------------------------------------------------------
    // Chat
    // ------------------------------------------------------------------

    const chatSeen = new Set();
    let unread = 0, unreadPrivate = 0;
    function linkify(text) {
        return esc(text).replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)"'])/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
    }

    // banned words (the owner's, Settings > Chat, and this room's own, Comments > Banned words): covered
    // with asterisks in the chat; the server covers them too, this page does it for what comes straight in
    let bannedKey = null, bannedRe = null;
    function bannedPattern() {
        const so = (S.scene && S.scene.social) || {};
        const words = (C.bannedWords || []).concat(Array.isArray(so.banned) ? so.banned : []).map((w) => String(w).toLowerCase().trim()).filter(Boolean);
        const key = words.join('\n');
        if (key === bannedKey) return bannedRe;
        bannedKey = key;
        const parts = Array.from(new Set(words)).sort((a, b) => b.length - a.length).map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/ /g, '\\s+'));
        try {
            bannedRe = parts.length ? new RegExp('(?<![\\p{L}\\p{N}])(?:' + parts.join('|') + ')(?![\\p{L}\\p{N}])', 'giu') : null;
        } catch (e) {
            bannedRe = parts.length ? new RegExp('\\b(?:' + parts.join('|') + ')\\b', 'gi') : null; // an older browser
        }
        return bannedRe;
    }
    /** $text with the banned words covered: "****". */
    Meet.maskBanned = function (text) {
        const re = bannedPattern();
        return re ? String(text).replace(re, (w) => '*'.repeat(Math.max(3, Array.from(w).length))) : String(text);
    };

    // private messages: who I may write to privately, and who wrote to me (a webinar's audience is not in
    // Meet.people, so the people I wrote with privately are kept here)
    const contacts = new Map(); // peerId -> {name, host}
    const hostRole = (p) => !!p && (p.role === 'host' || p.role === 'cohost');
    function mayWriteTo(peerId, host) {
        if (Meet.isHost() || host) return true;
        return !Meet.webinar && Meet.may('guestsPrivate');
    }
    function fillChatTo() {
        const sel = $('mtChatTo'), row = $('mtChatToRow');
        if (!sel || !row) return;
        const cur = sel.value;
        const list = new Map();
        Meet.people.forEach((p) => {
            if (p.peerId !== Meet.me.peerId && p.name && mayWriteTo(p.peerId, hostRole(p))) list.set(p.peerId, { name: p.name, host: hostRole(p) });
        });
        contacts.forEach((c, id) => {
            if (!list.has(id) && id !== Meet.me.peerId && mayWriteTo(id, c.host)) list.set(id, c);
        });
        const sorted = Array.from(list.entries()).sort((a, b) => (b[1].host - a[1].host) || a[1].name.localeCompare(b[1].name));
        sel.innerHTML = '<option value="">Everyone</option>' + sorted.map(([id, c]) => '<option value="' + esc(id) + '">' + esc(c.name) + (c.host ? ' (host)' : '') + '</option>').join('');
        sel.value = cur && list.has(cur) ? cur : '';
        if (cur && !list.has(cur) && Meet.me.status === 'in') Meet.toast('info', 'Your private chat ended: that person left, or the host turned private messages off.');
        row.hidden = !sorted.length;
        chatToChanged();
    }
    function chatToChanged() {
        const sel = $('mtChatTo');
        const to = sel ? sel.value : '';
        const name = to && sel.selectedOptions[0] ? sel.selectedOptions[0].textContent.replace(/ \(host\)$/, '') : '';
        $('mtChatForm').classList.toggle('is-private', !!to);
        $('mtChatToRow').classList.toggle('is-private', !!to);
        $('mtChatInput').placeholder = to ? 'Private to ' + name : 'Message everyone';
    }
    if ($('mtChatTo')) $('mtChatTo').addEventListener('change', () => {
        chatToChanged();
        $('mtChatInput').focus();
    });
    let peopleTo = '';
    Meet.on('people', (people) => {
        const sig = Array.from(people.values(), (p) => p.peerId + p.name + p.role).join('|');
        if (sig === peopleTo) return;
        peopleTo = sig;
        fillChatTo();
    });
    Meet.on('role', fillChatTo);
    Meet.on('joined', () => setTimeout(fillChatTo, 0));
    /** Write privately to someone (Reply on a private message, or a person's menu). */
    Meet.chatTo = function (peerId, name) {
        if (!peerId || peerId === Meet.me.peerId) return;
        const p = Meet.people.get(peerId);
        if (!contacts.has(peerId)) contacts.set(peerId, { name: name || (p && p.name) || 'Someone', host: hostRole(p) });
        fillChatTo();
        $('mtChatTo').value = peerId;
        chatToChanged();
        openSide('chat');
    };

    function addChat(m) {
        const key = m.uid || ('id' + m.id);
        if (chatSeen.has(key)) return;
        const mine = m.peerId === Meet.me.peerId;
        const priv = !!m.to;
        if (priv && !mine && m.to !== Meet.me.peerId) return; // not mine to read (the server never sends it: belt and braces)
        chatSeen.add(key);
        const list = $('mtChatList');
        const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 60;
        const el = document.createElement('div');
        if (m.kind === 'system') {
            el.className = 'mt-msg-sys';
            el.textContent = m.body;
        } else {
            el.className = 'mt-msg' + (mine ? ' mt-mine' : '') + (priv ? ' mt-msg-private' : '');
            const time = m.at ? new Date(m.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '';
            const file = m.kind === 'file';
            const body = m.kind === 'chat' ? Meet.maskBanned(m.body) : m.body;
            if (m.kind === 'broadcast') el.className += ' mt-msg-broadcast'; // a host's message to every breakout room
            // a comment from the live video on Facebook or YouTube (the host let them into the chat)
            const from = m.kind === 'social' ? ({ youtube: ['bxl-youtube', 'YouTube'], facebook: ['bxl-facebook-circle', 'Facebook'] })[m.source] || ['bx-broadcast', 'the live video'] : null;
            if (from) el.className += ' mt-msg-social mt-from-' + esc(m.source || 'live');
            if (priv) {
                const other = mine ? m.to : m.peerId, p = Meet.people.get(other);
                // in a webinar only hosts write privately to the audience
                const host = hostRole(p) || (contacts.get(other) || {}).host === true || (!mine && !!Meet.webinar && !Meet.isHost());
                contacts.set(other, { name: mine ? (m.toName || (p && p.name) || 'Someone') : m.name, host });
            }
            const privTag = priv ? '<span class="mt-msg-priv"><i class="bx bx-lock-alt"></i>' + (mine ? 'Private to ' + esc(m.toName || (contacts.get(m.to) || {}).name || 'them') : 'Private to you') + '</span>' : '';
            el.innerHTML = '<div class="mt-msg-head">' + (from ? '<i class="bx ' + from[0] + '" title="On ' + from[1] + '"></i>' : '') + '<strong>' + esc(mine ? 'You' : m.name) + '</strong><span>' + esc(time) + '</span>'
                + (Meet.isHost() && !file && !priv ? '<button type="button" class="mt-pin" title="Show this message on the stage" data-pin=\'' + esc(JSON.stringify({ name: m.name, body })) + '\'><i class="bx bx-pin"></i></button>' : '')
                + (priv && !mine ? '<button type="button" class="mt-reply" data-chat-reply="' + esc(m.peerId) + '" data-name="' + esc(m.name) + '" title="Reply privately"><i class="bx bx-reply"></i>Reply</button>' : '')
                + '</div>' + (priv ? '<div class="mt-msg-privtag">' + privTag + '</div>' : '') + (m.kind === 'broadcast' ? '<div class="mt-msg-privtag"><span class="mt-msg-priv"><i class="bx bx-grid-alt"></i>To every room</span></div>' : '') + (file ? fileCard(m) : '<div class="mt-msg-body' + (Meet.emoji && Meet.emoji.only(body, 3) ? ' mt-msg-big' : '') + '">' + linkify(body) + '</div>');
        }
        list.appendChild(el);
        if (atBottom || mine) list.scrollTop = list.scrollHeight;
        if (priv) fillChatTo();
        if (sideTab !== 'chat' && m.kind !== 'system' && !mine) {
            unread++;
            if (priv) unreadPrivate++;
            updateUnread();
        }
    }
    function updateUnread() {
        if (!unread) unreadPrivate = 0;
        $('mtChatCount').textContent = unread > 9 ? '9+' : unread;
        show('mtChatCount', unread > 0);
        show('mtChatDot', unread > 0);
        // a private message waiting: the count and the dot turn purple, with a lock
        $('mtChatCount').classList.toggle('is-private', unreadPrivate > 0);
        $('mtChatDot').classList.toggle('is-private', unreadPrivate > 0);
        $('mtChatBtn').title = unreadPrivate > 0 ? 'Chat: a private message for you' : 'Chat';
    }
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-chat-reply]');
        if (b) Meet.chatTo(b.dataset.chatReply, b.dataset.name);
    });
    Meet.on('chat', (m) => addChat(m));

    // ------------------------------------------------------------------
    // Files in the chat: up to 25 MB each, kept in the host's library (they
    // count toward the host's storage); everyone gets a download link
    // ------------------------------------------------------------------

    const FILE_MAX = 25 * 1024 * 1024;
    /** A link from this site only (a data-channel message could carry anything). */
    function sameSite(url) {
        try {
            const u = new URL(String(url || ''), location.href);
            return u.origin === location.origin && /^https?:$/.test(u.protocol) ? u.href : null;
        } catch (e) {
            return null;
        }
    }
    function fileIcon(f) {
        const mime = String(f.mime || ''), name = String(f.name || '').toLowerCase();
        if (mime.indexOf('image/') === 0) return 'bx-image';
        if (mime === 'application/pdf' || name.endsWith('.pdf')) return 'bxs-file-pdf';
        if (mime.indexOf('video/') === 0) return 'bx-movie';
        if (mime.indexOf('audio/') === 0) return 'bx-music';
        if (/\.(zip|rar|7z|gz|tar)$/.test(name)) return 'bx-archive';
        if (/\.(xlsx?|csv|ods)$/.test(name)) return 'bx-spreadsheet';
        return 'bx-file';
    }
    function fileCard(m) {
        const f = m.file || { name: m.body, removed: true };
        const url = f.removed ? null : sameSite(f.url);
        if (!url) return '<div class="mt-file mt-file-gone"><i class="bx bx-file"></i><span class="mt-file-meta"><strong>' + esc(f.name || m.body || 'File') + '</strong><small>No longer available</small></span></div>';
        return '<a class="mt-file" href="' + esc(url) + '" download="' + esc(f.name || 'file') + '" target="_blank" rel="noopener" title="Download ' + esc(f.name || '') + '">'
            + '<i class="bx ' + fileIcon(f) + '"></i><span class="mt-file-meta"><strong>' + esc(f.name || 'File') + '</strong><small>' + esc(f.sizeLabel || '') + '</small></span><i class="bx bx-download"></i></a>'
            + (f.image ? '<a href="' + esc(url) + '" target="_blank" rel="noopener"><img class="mt-file-img" src="' + esc(url) + '" alt="' + esc(f.name || 'Shared picture') + '" loading="lazy"></a>' : '');
    }
    function canShareFiles() {
        if (Meet.isHost()) return true;
        const st = Meet.room.settings || {};
        return st.guestsChat !== false && st.guestsFiles !== false;
    }
    function refreshAttach() {
        show('mtAttach', canShareFiles());
    }
    Meet.on('room', refreshAttach);
    Meet.on('role', refreshAttach);

    let uploading = false;
    function shareFile(file) {
        if (!file) return;
        if (!canShareFiles()) {
            Meet.toast('info', 'The host turned file sharing off for guests.');
            return;
        }
        if (uploading) {
            Meet.toast('info', 'One file at a time: wait for this one to finish.');
            return;
        }
        if (file.size > FILE_MAX) {
            Meet.toast('warning', 'That file is too big: the most you can share is 25 MB.');
            return;
        }
        if (!file.size) {
            Meet.toast('warning', 'That file is empty.');
            return;
        }
        const box = $('mtUpload');
        box.innerHTML = '<div class="mt-upload-name"><strong>' + esc(file.name) + '</strong><span id="mtUploadPct">0%</span></div><div class="progress"><div class="progress-bar" id="mtUploadBar" style="width:0%"></div></div>';
        show('mtUpload', true);
        uploading = true;
        const uid = Meet.uid('f');
        const form = new FormData();
        form.append('file', file, file.name);
        form.append('uid', uid);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', C.api.fileUpload);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Meet-Peer', Meet.me.peerId || '');
        xhr.setRequestHeader('X-Meet-Secret', Meet.me.secret || '');
        xhr.upload.onprogress = (e) => {
            if (!e.lengthComputable) return;
            const pct = Math.round((e.loaded / e.total) * 100);
            const bar = $('mtUploadBar'), label = $('mtUploadPct');
            if (bar) bar.style.width = pct + '%';
            if (label) label.textContent = pct + '%';
        };
        const done = () => {
            uploading = false;
            show('mtUpload', false);
        };
        xhr.onerror = () => {
            done();
            Meet.toast('error', 'The file did not upload. Check your connection and try again.');
        };
        xhr.onload = () => {
            done();
            let d = null;
            try {
                d = JSON.parse(xhr.responseText);
            } catch (e) {
                d = null;
            }
            if (xhr.status === 413 && !(d && d.message)) {
                Meet.toast('warning', 'That file is too big to share here.');
                return;
            }
            if (xhr.status >= 400 || !d || d.success === false || !d.data || !d.data.message) {
                Meet.toast('error', (d && d.message) || 'The file did not upload. Try again in a moment.');
                return;
            }
            const m = d.data.message;
            addChat(m);
            Meet.rtc.broadcast({ t: 'chat', m });
        };
        xhr.send(form);
    }
    $('mtFileInput').addEventListener('change', (e) => {
        const f = e.target.files && e.target.files[0];
        e.target.value = '';
        shareFile(f);
    });
    const chatList = $('mtChatList');
    chatList.addEventListener('dragover', (e) => {
        if (!e.dataTransfer || Array.from(e.dataTransfer.types || []).indexOf('Files') < 0) return;
        e.preventDefault();
        chatList.classList.add('mt-drop');
    });
    chatList.addEventListener('dragleave', () => chatList.classList.remove('mt-drop'));
    chatList.addEventListener('drop', (e) => {
        chatList.classList.remove('mt-drop');
        const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
        if (!f) return;
        e.preventDefault();
        shareFile(f);
    });

    $('mtChatForm').onsubmit = (e) => {
        e.preventDefault();
        const body = $('mtChatInput').value.trim();
        if (!body) return;
        if (!Meet.isHost() && (Meet.room.settings || {}).guestsChat === false) {
            Meet.toast('info', 'The host turned the chat off for guests.');
            return;
        }
        const sel = $('mtChatTo');
        const to = sel && sel.value ? sel.value : null;
        if (to && !Meet.people.has(to) && !contacts.has(to)) {
            Meet.toast('info', 'That person has left: pick someone else, or Everyone.');
            return;
        }
        $('mtChatInput').value = '';
        const m = { uid: Meet.uid('c'), peerId: Meet.me.peerId, name: Meet.me.name, body: Meet.maskBanned(body.slice(0, 2000)), kind: 'chat', at: Meet.now() };
        if (to) {
            // private: only through the server, which hands it to that one person (never over the data channels)
            const c = contacts.get(to), p = Meet.people.get(to);
            Object.assign(m, { to, toName: (p && p.name) || (c && c.name) || '' });
            addChat(m);
            Meet.api('chat', { body: m.body, uid: m.uid, to })
                .then(() => {
                    Meet.pollSoon();
                    // a webinar's audience hears from the feed that there is news for them
                    if (Meet.webinar && Meet.isHost() && !Meet.people.has(to) && Meet.cast) {
                        if (Meet.cast.mine()) Meet.cast.wake(to);
                        else Meet.rtc.broadcast({ t: 'wake', peerId: to });
                    }
                })
                .catch((err) => Meet.toast('error', 'Not sent: ' + err.message));
            return;
        }
        addChat(m);
        Meet.rtc.broadcast({ t: 'chat', m });
        Meet.api('chat', { body: m.body, uid: m.uid })
            .then((d) => (d && d.product ? Meet.emit('product-offer', d.product) : null)) // a product's code: its link, at the side
            .catch((err) => Meet.toast('error', 'Not sent to everyone: ' + err.message));
    };
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-pin]');
        if (!b) return;
        const m = JSON.parse(b.dataset.pin);
        editScene((sc) => {
            sc.chatPin = { name: m.name, body: String(m.body).slice(0, 240), start: Meet.stageT() };
        });
        Meet.toast('success', 'Shown on the stage. Clear it in Studio > Text.');
    });

    // ------------------------------------------------------------------
    // Scene edits (hosts): applied here at once, sent to everyone over the
    // data channels, and saved so latecomers get it
    // ------------------------------------------------------------------

    const clean = (scene) => JSON.parse(JSON.stringify(scene, (k, v) => (k.charAt(0) === '_' ? undefined : v)));
    let saveTimer = null, pendingScene = null, pendingV = 0;
    function editScene(fn) {
        if (!Meet.isHost()) return;
        if (Meet.breakout && Meet.breakout.inRoom()) return; // a breakout room's stage is a plain grid: the scene is the main room's
        const sc = clean(S.scene);
        fn(sc);
        S.prune(sc);
        const v = Meet.sceneVersion() + 1;
        Meet.bumpSceneVersion(v);
        S.apply(sc);
        // the Studio's scenes (meet-scenes.js) send a small patch when they can
        if (Meet.scenes) Meet.scenes.broadcast(v, sc);
        else Meet.rtc.broadcast({ t: 'scene', v, scene: sc });
        pendingScene = sc;
        pendingV = v;
        clearTimeout(saveTimer);
        saveTimer = setTimeout(saveScene, 250);
    }
    Meet.editScene = editScene;

    /**
     * The Studio's per-scene sections (layout and look, effects, music,
     * screens and media, banner) change the scene being edited in the Studio
     * panel: the live one, or the one in the preview (meet-scenes.js keeps a
     * scene's own settings in scene.st until it goes live).
     */
    function lookId() {
        const s = Meet.studio && Meet.studio.edited ? Meet.studio.edited() : null;
        return s ? s.id : null;
    }
    function lookIsLive() {
        const id = lookId();
        return !Meet.scenes || !id || Meet.scenes.isLive(S.scene, id);
    }
    /** How the edited scene looks (read only). */
    function lookView() {
        const id = lookId();
        return Meet.scenes && id ? Meet.scenes.viewOf(id) : S.scene;
    }
    /** An edit of the edited scene's own settings: fn(target, live), target being the stage (live) or the scene's own. */
    function editLook(fn) {
        const id = lookId();
        editScene((sc) => {
            const SCN = Meet.scenes;
            if (!SCN || !id || SCN.isLive(sc, id)) return fn(sc, true);
            const st = SCN.lookOf(sc, id);
            if (!st) return;
            fn(st, false);
            SCN.settleLook(st);
        });
    }
    Meet.editLook = editLook;
    Meet.lookView = lookView;
    async function saveScene() {
        const sc = pendingScene, v = pendingV;
        pendingScene = null;
        if (!sc) return;
        try {
            // v: the server stores the same version the data channels carried (a missed patch is then fetched by the poll)
            const d = await Meet.api('scene', { scene: sc, v });
            if (d.sceneVersion > Meet.sceneVersion()) {
                Meet.bumpSceneVersion(d.sceneVersion);
                if (Meet.scenes) Meet.scenes.broadcast(d.sceneVersion, sc);
                else Meet.rtc.broadcast({ t: 'scene', v: d.sceneVersion, scene: sc });
            }
        } catch (e) {
            Meet.toast('error', 'The stage change was not saved: ' + e.message);
        }
    }

    // ------------------------------------------------------------------
    // Reactions and sound effects
    // ------------------------------------------------------------------

    const REACTIONS = ['👏', '❤️', '😂', '🎉', '👍', '😮', '🔥', '🙌', '💯', '🤯', '🙏', '☕'];
    function renderReactMenu() {
        $('mtReactMenu').innerHTML = '<div class="mt-react-grid">' + REACTIONS.map((r) => '<button type="button" data-react="' + r + '">' + r + '</button>').join('') + '</div>'
            + '<button type="button" class="mt-react-more" data-react-more><i class="bx bx-smile"></i>More emojis</button>';
    }
    function sendReaction(em) {
        if (!Meet.may('guestsReact')) {
            Meet.toast('info', Meet.notAllowed.guestsReact);
            return;
        }
        S.react(em, Meet.me.name);
        Meet.rtc.broadcast({ t: 'react', e: em, name: Meet.me.name });
    }
    // reactions turned off: the menu does not open, the button says why
    document.addEventListener('click', (e) => {
        if (!e.target.closest('#mtReactBtn') || Meet.may('guestsReact')) return;
        e.preventDefault();
        e.stopPropagation();
        Meet.toast('info', Meet.notAllowed.guestsReact);
    }, true);
    document.addEventListener('click', (e) => {
        if (e.target.closest('[data-react-more]') && Meet.emoji) {
            // any emoji as a reaction: the full picker (meet-emoji.js) opens over the React button
            const btn = $('mtReactBtn');
            bootstrap.Dropdown.getOrCreateInstance(btn).hide();
            Meet.emoji.open(btn, sendReaction, { title: 'Send a reaction', align: 'center' });
            return;
        }
        const b = e.target.closest('[data-react]');
        if (!b) return;
        sendReaction(b.dataset.react);
    });

    /**
     * Each sound's picture on the board: a Boxicons glyph on a round tile of its own colour. Emoji looked
     * different on every computer (some came out as empty boxes or odd squares), and the basic sounds
     * all shared one speaker.
     */
    const SFX_LOOK = {
        applause: ['bxs-hand', '#f59e0b'], applause2: ['bxs-like', '#fbbf24'], cheer: ['bxs-party', '#ec4899'], wow: ['bxs-shocked', '#8b5cf6'], aww: ['bxs-donate-heart', '#f472b6'],
        laugh: ['bxs-laugh', '#facc15'], omg: ['bxs-dizzy', '#fb7185'], omg2: ['bxs-upside-down', '#f97316'], faah: ['bxs-tired', '#a3a3a3'],
        omaewa: ['bxs-skull', '#e5e7eb'], xfiles: ['bxs-ghost', '#4ade80'],
        drumroll: ['bx-equalizer', '#ef4444'], rimshot: ['bxs-wink-smile', '#f97316'], tada: ['bxs-star', '#eab308'], fanfare: ['bxs-crown', '#f59e0b'], gong: ['bxs-bell-ring', '#d97706'],
        bell: ['bxs-bell', '#dc2626'], suspense: ['bxs-hide', '#6366f1'], whoosh: ['bx-wind', '#38bdf8'], sparkle: ['bxs-magic-wand', '#a855f7'],
        correct: ['bxs-check-circle', '#22c55e'], wrong: ['bxs-x-circle', '#ef4444'], levelup: ['bxs-up-arrow-circle', '#10b981'], coin: ['bxs-coin', '#eab308'],
        countdown: ['bxs-timer', '#0ea5e9'], timesup: ['bxs-alarm', '#f43f5e'],
        airhorn: ['bxs-megaphone', '#f97316'], sadtrombone: ['bxs-sad', '#64748b'], boing: ['bx-ball', '#84cc16'], crickets: ['bxs-bug', '#65a30d'],
        cashregister: ['bxs-dollar-circle', '#16a34a'], recordscratch: ['bxs-disc', '#7c3aed'], kiss: ['bxs-happy-heart-eyes', '#e11d48'], heartbeat: ['bx-pulse', '#ef4444'],
        pop: ['bx-radio-circle', '#a78bfa'], bubble: ['bxs-circle', '#60a5fa'], swell: ['bx-trending-up', '#34d399'], ding: ['bxs-bell', '#fbbf24'],
        chime: ['bxs-bell-ring', '#c084fc'], click: ['bx-pointer', '#94a3b8'], boom: ['bxs-bolt', '#f97316'], tick: ['bx-time', '#38bdf8'],
    };
    const sfxIcon = (key, fallback) => {
        const [bx, c] = SFX_LOOK[key] || fallback || ['bxs-volume-full', '#f0ad00'];
        return '<b class="mt-sfx-ic" style="--c:' + c + '"><i class="bx ' + bx + '"></i></b>';
    };
    function sfxList() {
        const out = [];
        const own = Meet.SFX || {};
        for (const k of Object.keys(own)) out.push({ key: k, label: own[k].label, group: own[k].group || 'fun' });
        if (window.Studio && Studio.SFX) for (const k of Object.keys(Studio.SFX)) if (!own[k]) out.push({ key: k, label: Studio.SFX[k].label, group: 'basic' });
        return out;
    }
    function customSfx() {
        try {
            return JSON.parse(localStorage.getItem('meet:sfx') || '[]');
        } catch (e) {
            return [];
        }
    }
    function sfxButtons(compact) {
        const list = sfxList();
        const custom = customSfx();
        const heads = Object.assign({ react: 'Reactions', show: 'Show', game: 'Game show', fun: 'Fun', basic: 'Basic' }, Meet.SFX_GROUPS || {});
        const fromYt = (s) => !!(Meet.SFX && Meet.SFX[s.key] && Meet.SFX[s.key].yt);
        const btn = (s) => '<button type="button" class="mt-sfx" data-sfx="' + esc(s.key) + '" title="' + esc(s.label + (fromYt(s) ? ' (plays from YouTube: everyone here hears it; it is not in the recording or the live video)' : '')) + '">' + sfxIcon(s.key)
            + '<span>' + esc(s.label) + '</span>' + (fromYt(s) ? '<i class="bx bxl-youtube mt-sfx-ytmark" aria-label="from YouTube"></i>' : '') + '</button>';
        let html = '';
        for (const g of Array.from(new Set(list.map((s) => s.group)))) {
            const label = heads[g] && typeof heads[g] === 'object' ? heads[g].label : heads[g] || g;
            html += '<div class="mt-sfx-head">' + esc(label) + '</div><div class="mt-sfx-grid">' + list.filter((s) => s.group === g).map(btn).join('') + '</div>';
        }
        if (custom.length) {
            html += '<div class="mt-sfx-head">My sounds</div><div class="mt-sfx-grid">' + custom.map((s, i) => '<button type="button" class="mt-sfx" ' + (s.yt ? 'data-sfx-yt="' + i + '"' : 'data-sfx-url="' + esc(s.url) + '"') + ' title="' + esc(s.title) + '">' + sfxIcon('', s.yt ? ['bxl-youtube', '#ff0033'] : ['bxs-music', '#f0ad00']) + '<span>' + esc(s.title) + '</span>' + (compact ? '' : '<i class="bx bx-x mt-sfx-del" data-sfx-del="' + i + '" title="Remove"></i>') + '</button>').join('') + '</div>';
        }
        return html;
    }
    /** A volume slider (kind: sfx | sfxRec | music); every copy on the page moves together. */
    function volSlider(kind, label, hint) {
        const v = Math.round(Meet.audio.volume(kind) * 100);
        return '<div class="mt-vol"><label class="form-label small d-flex justify-content-between mb-0"><span><i class="bx ' + (kind === 'sfxRec' ? 'bx-radio-circle-marked' : v ? 'bx-volume-low' : 'bx-volume-mute') + '"></i> ' + esc(label) + '</span><span data-vol-val="' + kind + '">' + v + '%</span></label>'
            + '<input type="range" class="form-range" min="0" max="100" step="5" value="' + v + '" data-vol="' + kind + '">' + (hint ? '<div class="mt-vol-hint">' + esc(hint) + '</div>' : '') + '</div>';
    }
    document.addEventListener('input', (e) => {
        const kind = e.target.dataset && e.target.dataset.vol;
        if (!kind) return;
        const v = Number(e.target.value);
        Meet.audio.setVolume(kind, v / 100);
        qsa('[data-vol="' + kind + '"]').forEach((el) => el !== e.target && (el.value = v));
        qsa('[data-vol-val="' + kind + '"]').forEach((el) => (el.textContent = v + '%'));
    });
    // a short preview so the new level can be heard (sound effects only, at most every 0.6 s)
    let volPreviewAt = 0;
    document.addEventListener('change', (e) => {
        const kind = e.target.dataset && e.target.dataset.vol;
        if (kind !== 'sfx' || Date.now() - volPreviewAt < 600) return;
        volPreviewAt = Date.now();
        Meet.audio.playSfx('pop', 1);
    });
    /** "1:05", "65" or "1:02:05" as seconds (NaN when it is none of those). */
    function clockSeconds(text) {
        const parts = String(text || '').trim().split(':');
        if (!parts[0] || parts.length > 3 || parts.some((x) => !/^\d+(\.\d+)?$/.test(x))) return NaN;
        return parts.reduce((sum, x) => sum * 60 + Number(x), 0);
    }
    /** A part of a YouTube video as a sound on the board (kept in this browser, like the other own sounds). */
    function addYoutubeSfx() {
        const link = ($('mtSfxYt') || {}).value || '';
        const id = Meet.yt && Meet.yt.parse(link);
        if (!id) {
            Meet.toast('error', 'That does not look like a YouTube link.');
            return;
        }
        let from = clockSeconds(($('mtSfxYtS') || {}).value || '0');
        let to = clockSeconds(($('mtSfxYtE') || {}).value || '');
        if (!isFinite(from)) from = Meet.yt.startOf(link);
        if (!isFinite(to) || to <= from) to = from + 8;
        to = Math.min(to, from + 60);
        const list = customSfx();
        list.push({ title: (($('mtSfxYtN') || {}).value || '').trim().slice(0, 40) || 'YouTube sound', yt: id, s: from, e: to });
        localStorage.setItem('meet:sfx', JSON.stringify(list.slice(-24)));
        renderSfxMenu();
        renderStudio();
        Meet.toast('success', 'Added to your sound board.');
    }
    function renderSfxMenu() {
        const menu = $('mtSfxMenu');
        if (!sfxAllowed()) {
            menu.innerHTML = '<div class="p-2">' + volSlider('sfx', 'Volume (just for you)') + '</div><div class="px-3 pb-2 small text-secondary">The host turned sound effects off for guests.</div>';
            return;
        }
        menu.innerHTML = volSlider('sfx', 'Volume (just for you)') + '<div class="mt-menu-head">Play for everyone</div>' + sfxButtons(true);
    }
    function playSfxLocal(key, name) {
        if (!key) return;
        Meet.audio.playSfx(key, 0.9);
        if (name) flashSfx(name);
    }
    let flashTimer = null;
    function flashSfx(name) {
        const b = $('mtSfxBtn');
        b.classList.add('mt-flash');
        b.title = name + ' played a sound';
        clearTimeout(flashTimer);
        flashTimer = setTimeout(() => b.classList.remove('mt-flash'), 700);
    }
    document.addEventListener('click', (e) => {
        const del = e.target.closest('[data-sfx-del]');
        if (del) {
            e.stopPropagation();
            const list = customSfx();
            list.splice(Number(del.dataset.sfxDel), 1);
            localStorage.setItem('meet:sfx', JSON.stringify(list));
            renderSfxMenu();
            renderStudio();
            return;
        }
        if (e.target.closest('[data-sfx-yt-add]')) {
            addYoutubeSfx();
            return;
        }
        const yb = e.target.closest('[data-sfx-yt]');
        if (yb && entered && sfxAllowed() && Meet.yt) {
            const x = customSfx()[Number(yb.dataset.sfxYt)];
            if (!x || !Meet.yt.isId(x.yt)) return;
            Meet.yt.sfx({ yt: x.yt, s: x.s, e: x.e, title: x.title });
            Meet.rtc.broadcast({ t: 'sfx', yt: x.yt, s: x.s, e: x.e, title: String(x.title || '').slice(0, 40), name: Meet.me.name });
            return;
        }
        const b = e.target.closest('[data-sfx], [data-sfx-url]');
        if (!b || !entered) return;
        if (!sfxAllowed()) return;
        const key = b.dataset.sfx || null, url = b.dataset.sfxUrl || null;
        const def = key && Meet.SFX && Meet.SFX[key];
        if (def && def.yt) {
            // a reaction from YouTube: everyone's YouTube player plays that part of the video
            if (!Meet.yt) return;
            const x = { yt: def.yt.id, s: def.yt.s, e: def.yt.e, title: def.label };
            Meet.yt.sfx(x);
            Meet.rtc.broadcast(Object.assign({ t: 'sfx', key, name: Meet.me.name }, x));
            return;
        }
        Meet.audio.playSfx(key || { url }, 0.9);
        Meet.rtc.broadcast({ t: 'sfx', key, url, name: Meet.me.name });
    });

    // ------------------------------------------------------------------
    // People (and the hosts' controls)
    // ------------------------------------------------------------------

    function personActions(p, self) {
        if (!Meet.isHost()) {
            // anyone can fix their own name (unless the host turned that off); write privately to a host, or to a guest when allowed
            if (self) return Meet.may('guestsRename') ? '<button class="mt-icon-btn" type="button" data-person="rename" data-peer="' + esc(p.peerId) + '" title="Change your name"><i class="bx bx-edit-alt"></i></button>' : '';
            return mayWriteTo(p.peerId, hostRole(p)) ? '<button class="mt-icon-btn" type="button" data-person="private" data-peer="' + esc(p.peerId) + '" title="Write privately to ' + esc(p.name) + '"><i class="bx bx-message-rounded-dots"></i></button>' : '';
        }
        const sc = S.scene;
        const key = p.peerId;
        const hidden = (sc.hidden || []).includes(key);
        const lower = sc.lower && sc.lower[key] && !sc.lower[key].end;
        const items = p.watching ? [] : [ // a webinar's audience has nothing on the stage
            ['rename', self ? 'Change my name' : 'Rename', 'bx-edit-alt'],
            ['spotlight', sc.spotlight === key ? 'Stop spotlight' : 'Spotlight', 'bx-target-lock'],
            ['stage', hidden ? 'Put on stage' : 'Take off stage', hidden ? 'bx-show' : 'bx-hide'],
            ['lower', lower ? 'Hide name on screen' : 'Show name on screen', 'bx-id-card'],
        ];
        if (!self) {
            items.unshift(['private', 'Write privately', 'bx-message-rounded-dots']);
            if (!p.watching) items.push(['mute', 'Mute', 'bx-microphone-off']);
            if (C.isOwner || Meet.me.role === 'host') items.push([p.role === 'cohost' ? 'uncohost' : 'cohost', p.role === 'cohost' ? 'Remove co-host' : 'Make co-host', 'bx-crown']);
            items.push(['remove', 'Remove from the ' + (Meet.webinar ? 'webinar' : 'meeting'), 'bx-user-x']);
        }
        return '<div class="dropdown"><button class="mt-icon-btn" type="button" data-bs-toggle="dropdown" title="More"><i class="bx bx-dots-vertical-rounded"></i></button><div class="dropdown-menu dropdown-menu-end">'
            + items.map(([a, label, icon]) => '<button class="dropdown-item' + (a === 'remove' ? ' text-danger' : '') + '" type="button" data-person="' + esc(a) + '" data-peer="' + esc(key) + '"><i class="bx ' + icon + ' me-2"></i>' + esc(label) + '</button>').join('')
            + '</div></div>';
    }
    function renderPeople() {
        const box = $('mtPeople');
        if (!box || !entered) return;
        const me = Meet.me.peerId;
        const people = Array.from(Meet.people.values()).sort((a, b) => (a.peerId === me ? -1 : b.peerId === me ? 1 : (a.joinedAt || 0) - (b.joinedAt || 0)));
        let html = '';
        if (Meet.isHost() && Meet.waiting.length) {
            html += '<div class="mt-sec-title">Waiting to join (' + Meet.waiting.length + ')<button class="btn btn-sm btn-success ms-auto" type="button" data-host="admitAll">Admit all</button></div>';
            html += Meet.waiting.map((w) => '<div class="mt-person mt-waiting"><span class="mt-ava" style="background:' + Meet.colorFor(w.peerId) + '">' + esc(Meet.initials(w.name)) + '</span><div class="mt-pname"><strong>' + esc(w.name) + '</strong><small>' + esc(w.headline || 'Guest') + '</small></div>'
                + '<button class="btn btn-sm btn-success" type="button" data-host="admit" data-peer="' + esc(w.peerId) + '">Admit</button><button class="btn btn-sm btn-outline-light ms-1" type="button" data-host="deny" data-peer="' + esc(w.peerId) + '">Deny</button></div>').join('');
        }
        const webinar = Meet.webinarPeople ? Meet.webinarPeople(people, personActions) : null; // Hosts · On stage · Raised hands · Audience
        if (webinar !== null) html += webinar;
        else html += '<div class="mt-sec-title">In the meeting (' + people.length + ')' + (Meet.isHost() ? '<button class="btn btn-sm btn-outline-light ms-auto" type="button" data-host="' + (Meet.room.locked ? 'unlock' : 'lock') + '" title="' + (Meet.room.locked ? 'Let people join again' : 'Nobody new can join until you unlock it') + '"><i class="bx ' + (Meet.room.locked ? 'bxs-lock-alt' : 'bx-lock-open-alt') + '"></i> ' + (Meet.room.locked ? 'Unlock' : 'Lock') + '</button><button class="btn btn-sm btn-outline-light" type="button" data-host="muteAll"><i class="bx bx-microphone-off"></i> Mute all</button>' : '') + '</div>';
        for (const p of webinar !== null ? [] : people) {
            const self = p.peerId === me;
            const meta = self ? Meet.meta() : p.meta || {};
            const roleBadge = p.role === 'host' ? '<span class="badge bg-primary">Host</span>' : p.role === 'cohost' ? '<span class="badge bg-info text-white">Co-host</span>' : '';
            const icons = (meta.hand ? '<span title="Hand raised">✋</span>' : '') + '<i class="bx ' + (meta.mic === false ? 'bx-microphone-off text-danger' : 'bx-microphone') + '"></i><i class="bx ' + (meta.cam === false ? 'bx-video-off text-danger' : 'bx-video') + '"></i>' + (meta.sharing ? '<i class="bx bx-desktop text-success" title="Sharing"></i>' : '') + (meta.sharing && meta.ctl ? '<i class="bx bx-pointer text-warning" title="' + esc((Meet.people.get(meta.ctl) || {}).name || 'Someone') + ' is controlling this screen"></i>' : '') + (meta.rec ? '<i class="bx bxs-circle text-danger" title="Recording"></i>' : '');
            html += '<div class="mt-person"><span class="mt-ava" style="background:' + Meet.colorFor(p.peerId) + '">' + esc(Meet.initials(p.name)) + '</span><div class="mt-pname"><strong>' + esc(p.name) + (self ? ' (you)' : '') + ' ' + roleBadge + (Meet.breakout ? Meet.breakout.badge(p.peerId) : '') + '</strong><small>' + esc(p.headline || '') + '</small></div><div class="mt-picons">' + icons + '</div>' + personActions(p, self) + '</div>';
        }
        if (Meet.isHost()) {
            const st = Meet.room.settings || {};
            const sw = (key, label) => '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSet_' + key + '" data-setting="' + key + '"' + (st[key] ? ' checked' : '') + '><label class="form-check-label" for="mtSet_' + key + '">' + label + '</label></div>';
            // what guests may do, in groups: Joining · Talking & video · Chat · Sharing
            const group = (title, items) => '<div class="mt-set-group"><div class="mt-set-title">' + title + '</div>' + items + '</div>';
            const onStage = Meet.webinar ? ' on the stage' : '';
            html += '<div class="mt-sec-title mt-2">Room</div><div class="mt-settings">'
                + group('Joining', '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSetLock" data-lock="1"' + (Meet.room.locked ? ' checked' : '') + '><label class="form-check-label" for="mtSetLock">Lock the ' + (Meet.webinar ? 'webinar' : 'meeting') + ' (nobody new can join)</label></div>'
                    + sw('lobby', 'Guests wait until a host lets them in') + (Meet.webinar ? '' : sw('muteOnEntry', 'Guests join with their microphone off')) + sw('guestsRename', 'Guests can change their name'))
                + group('Talking & video', sw('guestsUnmute', 'Guests' + onStage + ' can turn their microphone on') + sw('guestsCamera', 'Guests' + onStage + ' can turn their camera on')
                    + sw('guestsHand', 'Guests can raise their hand') + sw('guestsReact', 'Guests can send reactions') + sw('guestsSfx', 'Guests can play sound effects'))
                + group('Chat', sw('guestsChat', 'Guests can chat') + (Meet.webinar ? '' : sw('guestsPrivate', 'Guests can write privately to each other')) + sw('guestsFiles', 'Guests can share files in the chat') + sw('guestsAsk', 'Guests can ask the hosts questions (Q&A)'))
                + group('Sharing', sw('guestsScreen', 'Guests' + onStage + ' can share their screen') + sw('guestsControl', 'Guests can ask to control a shared screen') + sw('guestsDraw', 'Guests can draw on the whiteboard'))
                + '</div>';
        }
        box.innerHTML = html;
        $('mtWaitBadge').textContent = Meet.waiting.length;
        show('mtWaitBadge', Meet.isHost() && Meet.waiting.length > 0);
        $('mtWaitCount').textContent = Meet.waiting.length;
        show('mtWaitCount', Meet.isHost() && Meet.waiting.length > 0);
    }
    let peopleSig = '';
    Meet.on('people', (people) => {
        const sig = JSON.stringify(Array.from(people.values()).map((p) => [p.peerId, p.name, p.role, p.meta && p.meta.mic, p.meta && p.meta.cam, p.meta && p.meta.hand, p.meta && p.meta.sharing, p.meta && p.meta.ctl, p.meta && p.meta.rec, p.stage, p.hand, p.speaker]));
        if (sig !== peopleSig) {
            const before = peopleSig ? JSON.parse(peopleSig) : [];
            peopleSig = sig;
            renderPeople();
            // a raised hand gets noticed
            if (Meet.isHost()) {
                for (const p of people.values()) {
                    const was = before.find((x) => x[0] === p.peerId);
                    if (p.meta && p.meta.hand && was && !was[5] && p.peerId !== Meet.me.peerId) Meet.toast('info', p.name + ' raised a hand ✋');
                }
            }
        }
    });
    Meet.on('meta', () => entered && renderPeople());
    Meet.on('audience', () => sideTab === 'people' && renderPeople()); // a webinar's line and audience (meet-webinar)
    Meet.on('waiting', (list) => {
        renderPeople();
        renderKnock();
        if (Meet.isHost() && list.length) Meet.audio.playSfx('ding', 0.4);
    });

    // --- the waiting room: a switch in the top bar, and a card when someone knocks (hosts)

    /** Turns the waiting room on or off for this meeting (hosts). */
    function setLobby(on) {
        return api('host', { action: 'settings', settings: { lobby: !!on } }).then(() => {
            Meet.room.settings = Object.assign({}, Meet.room.settings || {}, { lobby: !!on });
            refreshLobby();
            renderPeople();
            Meet.toast('success', on ? 'Waiting room on: guests wait until a host lets them in.' : 'Waiting room off: guests join right away.');
            Meet.pollSoon();
        }).catch((err) => Meet.toast('error', err.message || 'That did not work. Try again.'));
    }
    function refreshLobby() {
        const chip = $('mtLobbyChip');
        if (!chip) return;
        const on = !!((Meet.room && Meet.room.settings) || {}).lobby;
        show('mtLobbyChip', entered && Meet.isHost());
        chip.classList.toggle('is-on', on);
        chip.setAttribute('aria-pressed', on ? 'true' : 'false');
        $('mtLobbyState').textContent = on ? 'On' : 'Off';
    }
    Meet.on('role', refreshLobby);
    let knockSeen = '';
    function renderKnock() {
        const box = $('mtKnock');
        if (!box) return;
        const list = Meet.isHost() && entered ? Meet.waiting : [];
        const sig = list.map((w) => w.peerId).join(',');
        if (!list.length || sig === knockSeen) {
            if (!list.length) knockSeen = '';
            box.hidden = !list.length || sig === knockSeen;
            return;
        }
        const shown = list.slice(-3).reverse();
        box.innerHTML = '<div class="mt-knock-head"><i class="bx bx-door-open"></i><strong>' + (list.length === 1 ? 'Someone wants to join' : list.length + ' people want to join') + '</strong><button type="button" class="mt-icon-btn ms-auto" data-knock-close="1" aria-label="Later"><i class="bx bx-x"></i></button></div>'
            + shown.map((w) => '<div class="mt-knock-row"><span class="mt-ava" style="background:' + Meet.colorFor(w.peerId) + '">' + esc(Meet.initials(w.name)) + '</span><div class="mt-pname"><strong>' + esc(w.name) + '</strong><small>' + esc(w.headline || 'Guest') + '</small></div>'
                + '<button class="btn btn-sm btn-success" type="button" data-host="admit" data-peer="' + esc(w.peerId) + '">Admit</button><button class="btn btn-sm btn-outline-light" type="button" data-host="deny" data-peer="' + esc(w.peerId) + '">Deny</button></div>').join('')
            + (list.length > 1 ? '<div class="mt-knock-foot">' + (list.length > 3 ? '<span>and ' + (list.length - 3) + ' more</span>' : '') + '<button class="btn btn-sm btn-success ms-auto" type="button" data-host="admitAll">Admit all ' + list.length + '</button></div>' : '');
        box.hidden = false;
    }
    document.addEventListener('click', (e) => {
        if (e.target.closest('#mtLobbyChip')) {
            setLobby(!((Meet.room && Meet.room.settings) || {}).lobby);
        } else if (e.target.closest('[data-knock-close]')) {
            knockSeen = Meet.waiting.map((w) => w.peerId).join(',');
            $('mtKnock').hidden = true;
        }
    });
    Meet.on('scene-applied', () => {
        if (entered) {
            renderPeople();
            refreshStudioState();
        }
    });
    // the Studio panel switched the scene being edited: the per-scene sections show that scene's
    Meet.on('studio-edited', () => {
        if (entered) refreshStudioState();
    });

    document.addEventListener('click', async (e) => {
        const h = e.target.closest('[data-host]');
        if (h) {
            const action = h.dataset.host;
            if (action === 'muteAll' && !(await Meet.ask({ title: 'Mute everyone else?', body: 'They can turn their microphones back on.', ok: 'Mute all' }))) return;
            await api('host', { action, peerId: h.dataset.peer || null }).catch(() => null);
            Meet.pollSoon();
            return;
        }
        const b = e.target.closest('[data-person]');
        if (!b) return;
        personAction(b.dataset.person, b.dataset.peer);
    });
    function personAction(action, key) {
        const t = Meet.stageT();
        if (action === 'rename') {
            openRename(key);
            return;
        }
        if (action === 'private') {
            Meet.chatTo(key, Meet.personName ? Meet.personName(key) : '');
            return;
        }
        if (action === 'picture') {
            snapPerson(key);
            return;
        }
        if (action === 'circle') {
            const hit = S.hitboxes.slice().reverse().find((h) => h.key === key);
            if (hit && Meet.arrange) Meet.arrange.circle(hit, !hit.circle);
            return;
        }
        if (action === 'spotlight') {
            editScene((sc) => {
                sc.spotlight = sc.spotlight === key ? null : key;
                if (sc.spotlight && (sc.layout === 'auto' || sc.layout === 'grid' || sc.layout === 'side')) sc.layout = 'speaker';
            });
        } else if (action === 'stage') {
            editScene((sc) => {
                sc.hidden = sc.hidden || [];
                const i = sc.hidden.indexOf(key);
                if (i >= 0) sc.hidden.splice(i, 1);
                else sc.hidden.push(key);
            });
        } else if (action === 'lower') {
            const p = Meet.people.get(key) || (key === Meet.me.peerId ? { name: Meet.me.name, headline: Meet.me.headline } : null);
            editScene((sc) => {
                sc.lower = sc.lower || {};
                const cur = sc.lower[key];
                if (cur && !cur.end) cur.end = t + 0.5;
                else sc.lower[key] = { name: p ? p.name : '', title: p ? p.headline || '' : '', start: t };
            });
        } else if (['mute', 'remove', 'cohost', 'uncohost'].includes(action)) {
            const run = () => api('host', { action, peerId: key }).then(() => {
                Meet.pollSoon();
                // a webinar's audience hears from the feed that there is news for them
                if (Meet.webinar && !Meet.people.has(key)) {
                    if (Meet.cast.mine()) Meet.cast.wake(key);
                    else Meet.rtc.broadcast({ t: 'wake', peerId: key });
                }
            }).catch(() => null);
            if (action !== 'remove') return run();
            Meet.ask({ title: 'Remove ' + (Meet.personName(key) || 'this person') + ' from the ' + (Meet.webinar ? 'webinar' : 'meeting') + '?', body: 'They leave ' + (Meet.webinar ? 'it' : 'the call') + ' right away.', ok: 'Remove', danger: true }).then((yes) => yes && run());
        }
    }
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (el.dataset && el.dataset.setting) {
            const settings = {};
            settings[el.dataset.setting] = el.checked;
            api('host', { action: 'settings', settings }).then(() => Meet.pollSoon()).catch(() => (el.checked = !el.checked));
        } else if (el.dataset && el.dataset.lock) {
            api('host', { action: el.checked ? 'lock' : 'unlock' }).then(() => Meet.pollSoon()).catch(() => (el.checked = !el.checked));
        }
    });

    // renaming: my own name (anyone), or someone else's (hosts and co-hosts)
    function openRename(peerId) {
        const self = peerId === Meet.me.peerId;
        if (!self && !Meet.isHost()) return;
        if (self && !Meet.may('guestsRename')) {
            Meet.toast('info', Meet.notAllowed.guestsRename);
            return;
        }
        const p = self ? { name: Meet.me.name, headline: Meet.me.headline } : Meet.people.get(peerId);
        if (!p) {
            Meet.toast('info', 'That person has left the meeting.');
            return;
        }
        $('mtRenameTitle').textContent = self ? 'Change your name' : 'Rename ' + p.name;
        $('mtRenamePeer').value = peerId;
        $('mtRenameName').value = p.name || '';
        $('mtRenameHeadline').value = p.headline || '';
        const modal = bootstrap.Modal.getOrCreateInstance($('mtRenameModal'));
        modal.show();
        setTimeout(() => $('mtRenameName').select(), 250);
    }
    Meet.openRename = openRename;
    $('mtRenameForm').onsubmit = async (e) => {
        e.preventDefault();
        const peerId = $('mtRenamePeer').value;
        const name = $('mtRenameName').value.trim();
        const headline = $('mtRenameHeadline').value.trim();
        if (!name) {
            $('mtRenameName').focus();
            return;
        }
        const btn = $('mtRenameSave');
        btn.disabled = true;
        try {
            if (peerId === Meet.me.peerId) {
                await Meet.api('profile', { name, headline });
                Meet.me.name = name;
                Meet.me.headline = headline;
                Meet.save();
                try {
                    localStorage.setItem('meet:name', name);
                    localStorage.setItem('meet:headline', headline);
                } catch (err) { /* not kept */ }
                Meet.emit('me-renamed', Meet.me);
            } else {
                await Meet.api('host', { action: 'renamePerson', peerId, name, headline });
                const p = Meet.people.get(peerId);
                if (p) {
                    p.name = name;
                    p.headline = headline;
                }
                renderPeople();
            }
            bootstrap.Modal.getOrCreateInstance($('mtRenameModal')).hide();
            Meet.toast('success', 'Name saved.');
            Meet.pollSoon();
        } catch (err) {
            Meet.toast('error', err.message);
        } finally {
            btn.disabled = false;
        }
    };
    Meet.on('me-renamed', () => {
        renderMe();
        renderPeople();
    });

    // clicking a picture on the stage (hosts): its menu
    $('mtStage').addEventListener('click', (e) => {
        const menu = $('mtTileMenu');
        if (!Meet.isHost()) return;
        const hit = S.hit(e.clientX, e.clientY);
        if (!hit) {
            Meet.sheet(menu, false);
            return;
        }
        const isCam = hit.kind === 'cam';
        const sc = S.scene;
        const items = hit.kind === 'slides' ? [] : [['spotlight', sc.spotlight === hit.key ? 'Stop spotlight' : 'Spotlight', 'bx-target-lock'], ['stage', 'Take off stage', 'bx-hide']];
        if (isCam) {
            const lower = sc.lower && sc.lower[hit.key] && !sc.lower[hit.key].end;
            items.unshift(['rename', hit.key === Meet.me.peerId ? 'Change my name' : 'Rename', 'bx-edit-alt']);
            items.push(['lower', lower ? 'Hide name on screen' : 'Show name on screen', 'bx-id-card']);
            if (hit.key !== Meet.me.peerId) items.push(['mute', 'Mute', 'bx-microphone-off']);
        }
        // a camera the host moves (Free, or an extra camera): a circle, or back to a rectangle (meet-arrange.js)
        if (hit.free && S.canCircle(hit) && Meet.arrange) items.push(['circle', hit.circle ? 'Make it a rectangle' : 'Make it a circle', hit.circle ? 'bx-rectangle' : 'bx-circle']);
        items.push(['picture', 'Take a picture', 'bx-camera']);
        menu.innerHTML = '<h6 class="dropdown-header">' + esc(hit.name || '') + '</h6>' + items.map(([a, l, i]) => '<button class="dropdown-item" type="button" data-person="' + a + '" data-peer="' + esc(hit.key) + '"><i class="bx ' + i + ' me-2"></i>' + esc(l) + '</button>').join('')
            + (Meet.expand && Meet.expand.can(hit) ? '<button class="dropdown-item" type="button" data-expand="' + esc(hit.key) + '"><i class="bx bx-expand me-2"></i>Expand (only you)</button>' : '');
        Meet.sheet(menu, true);
        e.stopPropagation();
    });
    // a choice, or a click on the dimmed room around it, closes it
    document.addEventListener('click', (e) => {
        const menu = $('mtTileMenu');
        if (menu.contains(e.target) && !Meet.besideSheet(menu, e) && !e.target.closest('button')) return;
        Meet.sheet(menu, false);
    });

    // ------------------------------------------------------------------
    // Me: background, look, devices
    // ------------------------------------------------------------------

    function renderMe(onlyDevices) {
        const box = $('mtMe');
        if (!box) return;
        const d = M.devices;
        const opts = (list, cur, label) => '<option value="">Default ' + label + '</option>' + list.map((x, i) => '<option value="' + esc(x.deviceId) + '"' + (x.deviceId === cur ? ' selected' : '') + '>' + esc(x.label || label + ' ' + (i + 1)) + '</option>').join('');
        const devices = '<div class="mt-sec-title">Devices</div>'
            + '<label class="form-label small">Microphone</label><select class="form-select form-select-sm mb-2" data-dev="mic">' + opts(d.mics, M.prefs.micId, 'microphone') + '</select>'
            + '<label class="form-label small">Camera</label><select class="form-select form-select-sm mb-2" data-dev="cam">' + opts(d.cams, M.prefs.camId, 'camera') + '</select>'
            + (d.spks.length ? '<label class="form-label small">Speaker</label><select class="form-select form-select-sm mb-2" data-dev="spk">' + opts(d.spks, M.prefs.spkId, 'speaker') + '</select>' : '')
            + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtNoise"' + (M.prefs.noise ? ' checked' : '') + '><label class="form-check-label" for="mtNoise">Noise suppression</label></div>'
            + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtHearFx"' + (M.prefs.hearFx !== false ? ' checked' : '') + '><label class="form-check-label" for="mtHearFx">Hear music and sound effects</label></div>'
            + '<div class="mt-sec-title mt-2">Volume (just for you)</div>' + volSlider('sfx', 'Sound effects') + volSlider('music', 'Music');
        if (onlyDevices) {
            const slot = qs('[data-me-devices]', box);
            if (slot) slot.innerHTML = devices;
            return;
        }
        box.innerHTML = '<div class="mt-me-who"><span class="mt-ava" style="background:' + Meet.colorFor(Meet.me.peerId) + '">' + esc(Meet.initials(Meet.me.name)) + '</span><div class="flex-grow-1"><strong>' + esc(Meet.me.name) + '</strong><small>' + esc(Meet.me.headline || '') + '</small></div>'
            + '<button class="btn btn-sm btn-outline-light" type="button" data-person="rename" data-peer="' + esc(Meet.me.peerId) + '"><i class="bx bx-edit-alt me-1"></i>Edit</button></div>'
            + '<button class="btn btn-sm btn-outline-light w-100 mb-3" type="button" data-snap-me><i class="bx bx-camera me-1"></i>Take a picture of me</button>'
            + '<div class="mt-sec-title" data-me-look>Beauty</div>' + lookControls()
            + '<div class="mt-sec-title mt-2">Background</div><div class="mt-bgpicker"></div>'
            + '<div class="mt-sec-title mt-2" data-me-fx>Fun filters</div><div class="mt-fxpicker"></div>'
            + '<div data-me-devices>' + devices + '</div>'
            + '<div class="mt-sec-title">Shortcuts</div><div class="small text-secondary">M mic · V camera · H hand · C chat · P picture</div>';
        renderBgPicker(qs('.mt-bgpicker', box));
        renderFxPicker(qs('.mt-fxpicker', box));
    }
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (el.dataset && el.dataset.dev) {
            const v = el.value;
            const fn = el.dataset.dev === 'mic' ? M.switchMic : el.dataset.dev === 'cam' ? M.switchCam : M.setSpeaker;
            fn(v).catch((err) => Meet.toast('error', err.message));
        } else if (el.id === 'mtNoise') {
            M.setNoise(el.checked).catch((err) => Meet.toast('error', err.message));
        } else if (el.id === 'mtHearFx') {
            M.prefs.hearFx = el.checked;
            M.savePrefs();
            Meet.audio.setHearEffects(el.checked);
        }
    });

    // Beauty (before joining and in Me): skin smoothing (meet-beauty.js) and brightening
    let beautyLoading = false, beautyErrAt = 0;
    function lookControls() {
        const ok = !!(Meet.beauty && Meet.beauty.supported());
        const slider = (kind, label, value, note, disabled) => {
            const pc = Math.round((value || 0) * 100);
            return '<label class="form-label small d-flex justify-content-between mb-0"><span>' + esc(label) + '</span><span data-look-val="' + kind + '">' + pc + '%</span></label>'
                + '<input type="range" class="form-range" min="0" max="100" value="' + pc + '" data-look="' + kind + '" aria-label="' + esc(label) + '"' + (disabled ? ' disabled' : '') + '>'
                + '<div class="mt-look-note">' + esc(note) + '</div>';
        };
        return '<div class="mt-look">'
            + slider('smooth', 'Smooth skin', M.prefs.smooth, ok ? 'Softens pimples, spots and redness. Your eyes, lips and hair stay sharp.' : 'Skin smoothing needs a browser with WebGL 2.', !ok)
            + slider('light', 'Brighten', M.prefs.light, 'Lifts a dim room.')
            + '<div class="mt-bgstatus mt-beautystatus"' + (beautyLoading ? '' : ' hidden') + '><i class="bx bx-loader-alt bx-spin"></i> Starting face tracking…</div></div>';
    }
    document.addEventListener('input', (e) => {
        const kind = e.target.dataset && e.target.dataset.look;
        if (!kind) return;
        const value = e.target.value;
        if (kind === 'light') {
            M.setLight(Number(value) / 100);
        } else {
            M.setSmooth(Number(value) / 100).catch((err) => {
                if (Date.now() - beautyErrAt > 4000) Meet.toast('error', err.message);
                beautyErrAt = Date.now();
                qsa('[data-look="smooth"]').forEach((el) => (el.value = 0));
                qsa('[data-look-val="smooth"]').forEach((el) => (el.textContent = '0%'));
            });
        }
        qsa('[data-look="' + kind + '"]').forEach((el) => {
            if (el !== e.target) el.value = value;
        });
        qsa('[data-look-val="' + kind + '"]').forEach((el) => (el.textContent = value + '%'));
    });
    Meet.on('beauty-loading', (on) => {
        beautyLoading = on;
        qsa('.mt-beautystatus').forEach((el) => (el.hidden = !on));
    });

    // ------------------------------------------------------------------
    // Studio (hosts): layouts, occasions, effects, sounds, music, media, text, recording
    // ------------------------------------------------------------------

    const LAYOUTS = [
        ['auto', 'Auto', 'bx-customize'], ['grid', 'Grid', 'bx-grid-alt'], ['side', 'Side by side', 'bx-columns'], ['speaker', 'Speaker', 'bx-user-voice'],
        ['solo', 'Solo', 'bx-user'], ['screen', 'Screen + people', 'bx-dock-right'], ['pip', 'Screen + bubble', 'bx-window'], ['free', 'Free (drag)', 'bx-move'],
    ];
    Meet.LAYOUTS = LAYOUTS; // the Studio's scene designer shows them too (meet-studio.js "People layout")
    const openSecs = new Set(['layout']);
    /**
     * The Studio's sections in groups (the row of buttons at its top), with the words its search finds them by.
     * Layout, effects, music, media and the banner belong to the scene (meet-scenes.js); the rest to the whole meeting.
     */
    const STUDIO_GROUPS = [['all', 'All', 'bx-grid-alt'], ['look', 'Look', 'bx-palette'], ['media', 'Media & sound', 'bx-music'], ['screen', 'Text & cards', 'bx-text'], ['sell', 'Sell', 'bx-shopping-bag'], ['out', 'Live & record', 'bx-broadcast']];
    const SEC_GROUP = { layout: 'look', occasion: 'look', music: 'media', media: 'media', sounds: 'media', banner: 'screen', cards: 'screen', text: 'screen', cta: 'screen', sponsors: 'screen', products: 'sell', live: 'out', record: 'out', polls: 'screen', qa: 'screen' };
    const SEC_WORDS = {
        layout: 'layout grid speaker side solo free drag backdrop background picture theme colours name tags logo',
        occasion: 'birthday christmas holiday party confetti snow hearts balloons frame greeting effects falling floating',
        music: 'song youtube library background audio',
        media: 'screen share second camera phone video picture image slides upload library',
        sounds: 'sound effects applause laugh drum volume youtube',
        banner: 'ticker bar text headline bottom',
        polls: 'poll quiz vote survey answer question leaderboard results',
        qa: 'q&a questions ask audience answer screen',
        cards: 'starting soon be right back thanks title countdown full screen',
        text: 'names timer hot seat pinned chat message',
        cta: 'call to action subscribe like follow comment share bell logo',
        sponsors: 'logos sponsor partners',
        products: 'sell shop price link code buy shopee lazada',
        live: 'stream facebook youtube tiktok rtmp broadcast comments',
        record: 'recording video save mp4 computer drive dropbox',
    };
    const SCENE_SECS = new Set(['layout', 'occasion', 'music', 'media', 'banner']);
    let studioGroup = localStorage.getItem('meet:sgroup') || 'all', studioFind = '';
    function sec(key, title, icon, body) {
        return '<details class="mt-sec" data-sec="' + key + '" data-group="' + (SEC_GROUP[key] || 'screen') + '" data-words="' + esc((title + ' ' + (SEC_WORDS[key] || '')).toLowerCase()) + '"' + (openSecs.has(key) ? ' open' : '') + '>'
            + '<summary><i class="bx ' + icon + '"></i> ' + title + (SCENE_SECS.has(key) ? '<em class="mt-sec-tag" title="Each scene keeps its own">scene</em>' : '') + '</summary><div class="mt-sec-body">' + body + '</div></details>';
    }
    /** The sections of the chosen group, or the ones the search finds (one found: it opens). */
    function applyStudioFilter() {
        const box = $('mtStudio');
        if (!box) return;
        const words = studioFind.trim().toLowerCase().split(/\s+/).filter(Boolean);
        const found = [];
        qsa('details.mt-sec', box).forEach((d) => {
            const on = words.length ? words.every((w) => d.dataset.words.includes(w)) : studioGroup === 'all' || d.dataset.group === studioGroup;
            d.hidden = !on;
            if (on) found.push(d);
        });
        if (words.length && found.length === 1) found[0].open = true;
        qsa('[data-sgroup]', box).forEach((b) => b.setAttribute('aria-pressed', String(!words.length && b.dataset.sgroup === studioGroup)));
        show('mtStudioNone', !found.length);
        const head = $('mtLookFor');
        if (head) head.hidden = !found.some((d) => SCENE_SECS.has(d.dataset.sec));
    }
    /** Opens a Studio section from anywhere: the side panel, its group, the section, in view. */
    function openStudioSec(key) {
        openSecs.add(key);
        if (sideTab !== 'studio') openSide('studio');
        const d = qs('#mtStudio details[data-sec="' + key + '"]');
        if (!d) return;
        if (d.hidden) {
            studioFind = '';
            studioGroup = d.dataset.group;
            const f = $('mtStudioFind');
            if (f) f.value = '';
            applyStudioFilter();
        }
        d.open = true;
        d.scrollIntoView({ block: 'start' });
    }
    Meet.openStudioSec = openStudioSec;
    document.addEventListener('input', (e) => {
        if (e.target.id !== 'mtStudioFind') return;
        studioFind = e.target.value;
        applyStudioFilter();
    });
    document.addEventListener('click', (e) => {
        const g = e.target.closest && e.target.closest('[data-sgroup]');
        if (!g) return;
        studioGroup = g.dataset.sgroup;
        studioFind = '';
        const f = $('mtStudioFind');
        if (f) f.value = '';
        try {
            localStorage.setItem('meet:sgroup', studioGroup);
        } catch (err) { /* not kept */ }
        applyStudioFilter();
    });

    // --- "On screen now": everything showing, each with its own off switch

    function onAirItems() {
        const sc = S.scene, t = Meet.stageT(), out = [];
        if (sc.card) out.push(['card', 'Full-screen card', 'bx-slideshow']);
        if (sc.banner && sc.banner.text) out.push(['banner', 'Banner', 'bx-news']);
        if (sc.timer && sc.timer.until) out.push(['timer', 'Timer', 'bx-timer']);
        if (sc.chatPin) out.push(['chatPin', 'Pinned chat', 'bx-pin']);
        const p = sc.product;
        if (p && p.id && !p.out && !(p.until && t > p.until)) out.push(['product', p.name || 'Product', 'bx-shopping-bag']);
        const c = sc.comment;
        if (c && c.body && !c.out && !(c.until && t > c.until)) out.push(['comment', 'Comment' + (c.name ? ' · ' + c.name : ''), 'bx-comment-detail']);
        if (R && sc.sponsor && R.end(sc.sponsor) > t) out.push(['sponsor', 'Sponsor', 'bx-award']);
        const fx = R ? (sc.overlays || []).filter((it) => R.end(it) > t + 0.2).length : 0;
        if (fx) out.push(['fx', fx === 1 ? '1 effect' : fx + ' effects', 'bx-party']);
        if (sc.music) out.push(['music', 'Music', 'bx-music']);
        return out;
    }
    function renderOnAir() {
        const el = $('mtOnAir');
        if (!el) return;
        const items = onAirItems();
        const sig = JSON.stringify(items);
        if (el.dataset.sig === sig) return;
        el.dataset.sig = sig;
        el.hidden = !items.length;
        el.innerHTML = '<div class="mt-onair-h"><span class="mt-recdot"></span> On screen now' + (items.filter(([k]) => k !== 'music').length > 1 ? '<button type="button" class="mt-onair-all" data-onair-off="all">Clear the screen</button>' : '') + '</div>'
            + '<div class="mt-onair-list">' + items.map(([k, l, i]) => '<button type="button" class="mt-onair-chip" data-onair-off="' + k + '" title="' + (k === 'music' ? 'Stop the music' : 'Take it off the screen') + '"><i class="bx ' + i + '"></i><span>' + esc(l) + '</span><i class="bx bx-x"></i></button>').join('') + '</div>';
    }
    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-onair-off]');
        if (!b || !Meet.isHost()) return;
        const k = b.dataset.onairOff, all = k === 'all';
        if ((all || k === 'sponsor') && Meet.sponsors && S.scene.sponsor) Meet.sponsors.hide();
        if (k === 'sponsor') return;
        editScene((sc) => {
            const t = Math.round(Meet.stageT() * 100) / 100;
            if (k === 'music') sc.music = null;
            if (all || k === 'card') sc.card = null;
            if (all || k === 'banner') sc.banner = null;
            if (all || k === 'timer') sc.timer = null;
            if (all || k === 'chatPin') sc.chatPin = null;
            if ((all || k === 'product') && sc.product && !sc.product.out) sc.product.out = t;
            if ((all || k === 'comment') && sc.comment && !sc.comment.out) sc.comment.out = t;
            if (all || k === 'fx') S.endItems(sc, () => true);
        });
    });
    // things that go by themselves (a product or a comment for some seconds): the list follows
    setInterval(() => {
        if (sideTab === 'studio') renderOnAir();
    }, 1500);
    document.addEventListener('toggle', (e) => {
        const d = e.target;
        if (!d.classList || !d.classList.contains('mt-sec')) return;
        if (d.open) openSecs.add(d.dataset.sec);
        else openSecs.delete(d.dataset.sec);
    }, true);

    function renderStudio() {
        const box = $('mtStudio');
        if (!box || !Meet.isHost() || !entered) return;
        if (box.contains(document.activeElement) && document.activeElement.tagName === 'INPUT' && (document.activeElement.type === 'text' || document.activeElement.type === 'search')) return; // typing
        const sc = S.scene;
        const themes = C.themes || [];
        const bgs = Meet.BACKGROUNDS || {};
        // layout
        // the layouts: on a computer they are in the scene designer above (Sources & layers > People layout), so only on phones here
        let layout = '<div class="mt-lay-phone"><label class="form-label small">Layout</label><div class="mt-layouts">' + LAYOUTS.map(([k, l, i]) => '<button type="button" class="mt-lay" data-layout="' + k + '"><i class="bx ' + i + '"></i><span>' + l + '</span></button>').join('') + '</div>';
        layout += '<div class="mt-freebox" id="mtFreeBox" hidden><div class="mt-note"><i class="bx bx-move"></i> Drag a picture on the stage to move it. Drag a corner or an edge to resize it into any shape (hold Shift to keep its shape): the camera fills it and the rest is trimmed. The round button on a camera (or a click on it) makes it a circle. Everyone sees it, and so does the recording.</div>'
            + '<button type="button" class="btn btn-sm btn-outline-light mt-1" data-free-reset="1"><i class="bx bx-reset"></i> Put everyone back in place</button></div></div>';
        // the shadow under the pictures: on a computer it is in the scene designer too (Sources & layers)
        layout += '<div class="mt-lay-phone"><label class="form-label small mt-2">Shadow under the pictures</label><div class="mt-shd-row" role="group" aria-label="The shadow under each person’s and screen’s picture">' + S.shadowButtons(sc.shadow, 'data-look-shadow') + '</div></div>';
        layout += '<div class="row g-2 mt-1"><div class="col-6"><label class="form-label small">Backdrop</label><select class="form-select form-select-sm" data-scene-sel="backdrop"><option value="brand">Brand colours</option><option value="dark">Dark</option><option value="light">Light</option>'
            + (canPicture() ? '<option value="img">My picture…</option>' : '')
            + Object.keys(bgs).map((k) => '<option value="bg:' + esc(k) + '">' + esc(bgs[k].label) + '</option>').join('') + '</select></div>'
            + '<div class="col-6"><label class="form-label small">Look (theme)</label><select class="form-select form-select-sm" data-scene-sel="themeId">' + themes.map((t) => '<option value="' + t.id + '">' + esc(t.name) + '</option>').join('') + '</select></div></div>';
        // the backdrop's own picture: uploaded right here (or from the library); its preview and Darken while it is on
        if (canPicture()) {
            layout += '<div class="mt-bgimg" id="mtBgImg"><div class="mt-bgimg-pic" id="mtBgImgPic" hidden></div><div class="d-flex flex-wrap gap-1">'
                + '<label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> <span id="mtBgUpLabel">Upload a backdrop picture</span><input type="file" id="mtBgUpload" accept="image/jpeg,image/png,image/webp,image/gif" hidden></label>'
                + '<button class="btn btn-sm btn-outline-light" type="button" data-bg-lib="1"><i class="bx bx-images"></i> From library</button></div>'
                + '<div id="mtBgDimBox" hidden><label class="form-label small d-flex justify-content-between mt-1 mb-0">Darken <span id="mtBgDimVal"></span></label><input type="range" class="form-range" min="0" max="80" step="5" id="mtBgDim"></div></div>'
                + '<div id="mtBgResults" class="mt-results"></div>';
        }
        layout += '<div class="mt-switches"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-scene-bool="names" id="mtScNames"><label class="form-check-label" for="mtScNames">Name tags on pictures</label></div>'
            + (C.brand && C.brand.logoUrl ? '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-scene-bool="logo" id="mtScLogo"><label class="form-check-label" for="mtScLogo">Company logo</label></div>' : '') + '</div>';

        // occasions and effects
        let occ = '';
        if (R && R.OCCASIONS) {
            const sorted = R.occasionsSorted('soon').slice(0, 14);
            const anyDay = R.OCCASIONS.filter((o) => !o.when && !o.next);
            occ += '<label class="form-label small">Occasion pack (frame + falling things + greeting)</label><div class="input-group input-group-sm mb-2"><select class="form-select" id="mtOccSel">'
                + '<optgroup label="Coming up">' + sorted.map(({ o, w }) => '<option value="' + esc(o.key) + '">' + esc(o.name) + (w ? ' · ' + esc(w.text) : '') + '</option>').join('') + '</optgroup>'
                + '<optgroup label="Any day">' + anyDay.map((o) => '<option value="' + esc(o.key) + '">' + esc(o.name) + '</option>').join('') + '</optgroup>'
                + '</select><button class="btn btn-primary" type="button" data-occ="all">Apply</button><button class="btn btn-outline-light" type="button" data-occ="greet" title="Only the greeting">Greet</button></div><div class="mt-note" id="mtOccNote"></div>';
            // the falling things, in folds by situation (Funny faces, Food, Christmas & cold...)
            const fx = Object.keys(R.FX).filter((k) => R.FX[k].group === 'particles');
            const sits = R.SITUATIONS || {};
            const bySit = {};
            for (const k of fx) {
                const s = sits[R.FX[k].sit] ? R.FX[k].sit : '';
                (bySit[s] = bySit[s] || []).push(k);
            }
            occ += '<label class="form-label small mt-2">Falling & floating things</label><div class="mt-fxsits">' + [...Object.keys(sits), ''].filter((s) => bySit[s]).map((s) => '<details class="mt-fxsit"><summary>' + esc(s ? sits[s] : 'More') + ' <span class="mt-fxsit-n" data-fxsit-n></span></summary><div class="mt-chips">'
                + bySit[s].map((k) => '<button type="button" class="mt-chip2" data-fx="' + esc(k) + '">' + esc(R.FX[k].label) + '</button>').join('') + '</div></details>').join('') + '</div>';
            occ += '<label class="form-label small mt-2">Animated frame</label><select class="form-select form-select-sm" id="mtFrameSel"><option value="">No frame</option>'
                + Object.keys(R.FRAME_CATS).map((cat) => '<optgroup label="' + esc(R.FRAME_CATS[cat]) + '">' + Object.values(R.FRAMES).filter((f) => f.cat === cat).map((f) => '<option value="' + esc(f.key) + '">' + esc(f.label) + '</option>').join('') + '</optgroup>').join('') + '</select>';
            occ += '<button class="btn btn-sm btn-outline-danger w-100 mt-2" type="button" data-clear-fx="1"><i class="bx bx-eraser"></i> Clear all effects</button>';
        } else {
            occ = '<div class="small text-secondary">Effects need the Studio compositor, which did not load.</div>';
        }

        // sounds
        const sounds = volSlider('sfx', 'Volume (what you hear)')
            + (canRecord() ? volSlider('sfxRec', 'Level in the recording', 'How loud the sound effects are in the saved video.') : '')
            + sfxButtons(false)
            + (canPicture() ? '<div class="mt-sfx-head">Made in the Sound editor</div><div class="mt-sfx-grid" id="mtMySounds"><div class="small text-secondary">Loading…</div></div>' : '')
            + (isAdmin && Studio.routes && Studio.routes.soundEditor ? '<a class="btn btn-sm btn-outline-light w-100 mt-2" href="' + esc(Studio.routes.soundEditor) + '" target="_blank" rel="noopener"><i class="bx bx-equalizer"></i> Make your own sound</a>' : '')
            + '<label class="form-label small mt-2 mb-1"><i class="bx bxl-youtube"></i> A sound from YouTube</label><input class="form-control form-control-sm mb-1" id="mtSfxYt" placeholder="Paste a YouTube link" autocomplete="off">'
            + '<div class="input-group input-group-sm mb-1"><span class="input-group-text">From</span><input class="form-control" id="mtSfxYtS" placeholder="0:00" value="0:00" inputmode="numeric"><span class="input-group-text">to</span><input class="form-control" id="mtSfxYtE" placeholder="0:08" value="0:08" inputmode="numeric"></div>'
            + '<div class="input-group input-group-sm"><input class="form-control" id="mtSfxYtN" placeholder="Its name on the board" maxlength="40"><button class="btn btn-outline-light" type="button" data-sfx-yt-add="1"><i class="bx bx-plus"></i> Add</button></div>'
            + '<div class="small text-secondary mt-1">At most a minute. Everyone hears it from YouTube; it is not in the recording. Sounds marked <i class="bx bxl-youtube"></i> on the board play from YouTube too.</div>'
            + (isAdmin && Studio.routes && Studio.routes.musicSearch ? '<div class="input-group input-group-sm mt-2"><input class="form-control" id="mtSfxQ" placeholder="Find more sounds (e.g. laugh, wow, applause)"><button class="btn btn-outline-light" type="button" id="mtSfxFind"><i class="bx bx-search"></i></button></div><div id="mtSfxResults" class="mt-results"></div>' : '');

        // music
        let music = '<div id="mtNowPlaying"></div>'
            + '<div class="input-group input-group-sm mt-2"><span class="input-group-text"><i class="bx bxl-youtube"></i></span><input class="form-control" id="mtMusicYt" placeholder="Paste a YouTube link" autocomplete="off"><button class="btn btn-outline-light" type="button" data-music-yt="1">Play</button></div>';
        if (isAdmin && Studio.routes && Studio.routes.library) {
            music += '<div class="d-flex flex-wrap gap-1 mt-2"><button class="btn btn-sm btn-outline-light" type="button" data-music-lib="1"><i class="bx bx-library"></i> From my library</button>'
                + '<label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> Upload a song<input type="file" id="mtMusicUpload" accept="audio/*" hidden></label></div>'
                + '<div class="small text-secondary mt-1">Use music you have the rights to. It plays for everyone and goes into the recording.</div><div id="mtMusicResults" class="mt-results"></div>';
        } else {
            music += '<div class="small text-secondary mt-2">Songs from a library are for the room’s owner; a YouTube link works for any host.</div>';
        }

        // media
        let media = '<div class="d-flex flex-wrap gap-1"><button class="btn btn-sm btn-outline-light" type="button" data-media="screen"><i class="bx bx-desktop"></i> Another screen</button>'
            + '<button class="btn btn-sm btn-outline-light" type="button" data-media="cam2"><i class="bx bx-camera"></i> Second camera</button>'
            + (Meet.phone && Meet.phone.offer() ? '<button class="btn btn-sm btn-outline-light" type="button" data-media="phone"><i class="bx bx-mobile"></i> My phone</button>' : '');
        if (isAdmin && Studio.routes && Studio.routes.library) {
            media += '<button class="btn btn-sm btn-outline-light" type="button" data-media="library"><i class="bx bx-images"></i> From library</button>'
                + '<label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> Upload<input type="file" id="mtMediaUpload" accept="image/*,video/*" hidden></label>'
                + '<button class="btn btn-sm btn-outline-light" type="button" data-slides-present="look"><i class="bx bx-slideshow"></i> Slides</button>'
                + (Meet.C.decks && Meet.C.decks.list ? '<button class="btn btn-sm btn-outline-light" type="button" data-deck-present="look"><i class="bx bx-carousel"></i> Deck</button>' : '');
        }
        media += '</div><div id="mtMediaResults" class="mt-results"></div><div id="mtMediaList" class="mt-2"></div>';

        // text
        const bOpts = (list, id, key) => '<select class="form-select form-select-sm" id="' + id + '" data-banner-set="' + key + '">' + list.map(([k, l]) => '<option value="' + k + '">' + esc(l) + '</option>').join('') + '</select>';
        const banner = '<input class="form-control form-control-sm mb-1" id="mtBannerText" maxlength="160" placeholder="e.g. Friday Tech Talks · Episode 12 · Join us live!">'
            + '<div class="row g-1 mb-1">'
            + '<div class="col-5"><input class="form-control form-control-sm" id="mtBannerTag" maxlength="16" placeholder="Tag, e.g. LIVE" title="A short label in its own box at the start (optional)"></div>'
            + '<div class="col-7"><select class="form-select form-select-sm" id="mtBannerMode" data-banner-set="mode"><option value="bar">Bar (stays still)</option><option value="ticker">Ticker (scrolls)</option></select></div>'
            + '<div class="col-6"><label class="form-label small mb-0" for="mtBannerStyle">Look</label>' + bOpts(S.BANNER_STYLES || [], 'mtBannerStyle', 'style') + '</div>'
            + '<div class="col-6"><label class="form-label small mb-0" for="mtBannerAnim">Comes in</label>' + bOpts(S.BANNER_ANIMS || [], 'mtBannerAnim', 'anim') + '</div>'
            + '<div class="col-6"><label class="form-label small mb-0" for="mtBannerLoop">While showing</label>' + bOpts(S.BANNER_LOOPS || [], 'mtBannerLoop', 'loop') + '</div>'
            + '<div class="col-6" id="mtBannerSpeedBox"><label class="form-label small mb-0" for="mtBannerSpeed">Ticker speed</label><select class="form-select form-select-sm" id="mtBannerSpeed" data-banner-set="speed"><option value="s">Slow</option><option value="m" selected>Normal</option><option value="f">Fast</option></select></div>'
            + '</div>'
            + '<div class="d-flex gap-1"><button class="btn btn-sm btn-primary flex-fill" type="button" data-banner="show"><i class="bx bx-play"></i> Show</button><button class="btn btn-sm btn-outline-light flex-fill" type="button" data-banner="hide"><i class="bx bx-exit"></i> Hide</button></div>'
            + '<div class="small text-secondary mt-1">It leaves the same way it came in. The look, effect and speed change at once while it shows.</div>';
        const cards = cardDesigner();
        let text = '<button class="btn btn-sm btn-outline-light w-100 mb-2" type="button" data-names-all="1"><i class="bx bx-id-card"></i> Show everyone’s name for 8 seconds</button>'
            + '<label class="form-label small">Hot-seat timer</label><div class="input-group input-group-sm mb-1"><input class="form-control" id="mtTimerLabel" placeholder="Label (e.g. Ana’s hot seat)" maxlength="40"><input class="form-control" id="mtTimerMin" type="number" min="1" max="180" value="10" style="max-width:70px"><span class="input-group-text">min</span></div>'
            + '<div class="d-flex gap-1 mb-2"><button class="btn btn-sm btn-primary" type="button" data-timer="start">Start</button><button class="btn btn-sm btn-outline-light" type="button" data-timer="add">+1 min</button><button class="btn btn-sm btn-outline-light" type="button" data-timer="stop">Stop</button></div>'
            + '<button class="btn btn-sm btn-outline-light w-100" type="button" data-chatpin-clear="1"><i class="bx bx-pin"></i> Clear the pinned chat message</button>'
            + '<div class="small text-secondary mt-1">Pin a chat message with the <i class="bx bx-pin"></i> next to it in Chat.</div>';

        // recording
        let rec = '';
        if (canRecord()) {
            const q = localStorage.getItem('meet:quality') || '1080';
            rec = '<div class="mt-recbox"><div class="mt-recstate" id="mtRecState"></div>'
                + '<div class="input-group input-group-sm mt-2"><span class="input-group-text">Quality</span><select class="form-select" id="mtRecQuality"><option value="1080"' + (q === '1080' ? ' selected' : '') + '>1080p (YouTube)</option><option value="720"' + (q === '720' ? ' selected' : '') + '>720p (lighter computer)</option></select></div>'
                + '<div class="d-flex gap-1 mt-2">'
                + '<button class="btn btn-danger btn-sm flex-fill" type="button" data-rec="start"><i class="bx bx-radio-circle-marked"></i> Start recording</button>'
                + '<button class="btn btn-outline-light btn-sm" type="button" data-rec="pause"><i class="bx bx-pause"></i> Pause</button>'
                + '<button class="btn btn-outline-light btn-sm" type="button" data-rec="stop"><i class="bx bx-stop"></i> Stop</button></div>'
                + '<div class="small text-secondary mt-2">Records the stage with every voice, music and sound effect. Before it starts you choose a folder on this computer: it is written there as it records, and the finished MP4 is saved there when you stop (the browser keeps a copy too while it records, safe if the tab closes). Recordings stay on your computer: nothing is uploaded. Long ones are fine; the disk needs about twice the recording’s size free while it is saved.' + (C.watermark ? ' On the Free plan the video carries a small “Made with LemonJuice” mark.' : '') + '</div>'
                + '<div id="mtRecProgress" class="mt-2"></div><div id="mtCloud" class="mt-cloud-list mt-2"></div><div id="mtLeftovers" class="mt-2"></div></div>';
        } else if (isAdmin) {
            rec = '<div class="small text-secondary">Recording needs Chrome or Edge on a computer.</div>';
        } else {
            rec = '<div class="small text-secondary">Only the host can record (it is saved on their computer).</div>';
        }

        // the scene's own settings first (they follow the scene being edited), then the room's
        box.innerHTML = '<div class="mt-onair" id="mtOnAir" hidden></div>'
            + '<div class="mt-studio-nav"><label class="mt-studio-find"><i class="bx bx-search"></i><input type="search" id="mtStudioFind" placeholder="Find a tool: timer, music, logo…" aria-label="Find a Studio tool" autocomplete="off" value="' + esc(studioFind) + '"></label>'
            + '<div class="mt-studio-tabs" role="group" aria-label="Studio tools">' + STUDIO_GROUPS.filter(([k]) => k !== 'sell' || Meet.products).map(([k, l, i]) => '<button type="button" data-sgroup="' + k + '" aria-pressed="false"><i class="bx ' + i + '"></i> ' + l + '</button>').join('') + '</div></div>'
            + '<div class="mt-studio-group" id="mtLookFor"></div>'
            + sec('layout', 'Backdrop & look', 'bx-palette', layout)
            + sec('occasion', 'Occasions & effects', 'bx-party', occ)
            + sec('music', 'Background music', 'bx-music', music)
            + sec('media', 'Screens & media', 'bx-images', media)
            + sec('banner', 'Banner', 'bx-news', banner)
            + sec('sounds', 'Sound effects', 'bx-volume-full', sounds)
            + sec('cards', 'Full-screen cards', 'bx-slideshow', cards)
            + sec('text', 'Names, timer & pinned chat', 'bx-text', text)
            + (Meet.cta ? sec('cta', 'Calls to action', 'bx-bell-plus', Meet.cta.panel()) : '')
            + (Meet.sponsors ? sec('sponsors', 'Sponsors', 'bx-award', Meet.sponsors.panel()) : '')
            + (Meet.products ? sec('products', 'Products', 'bx-shopping-bag', Meet.products.panel()) : '')
            + (Meet.polls ? sec('polls', 'Polls & quizzes', 'bx-bar-chart-alt-2', Meet.polls.panel()) + sec('qa', 'Questions (Q&A)', 'bx-message-square-dots', Meet.polls.qaPanel()) : '')
            + (Meet.live.mine() ? sec('live', 'Go live', 'bx-broadcast', Meet.live.panel()) : '')
            + sec('record', 'Record', 'bx-radio-circle-marked', rec)
            + '<div class="mt-studio-none small text-secondary" id="mtStudioNone" hidden>Nothing matches. Try another word, or pick a group above.</div>';
        applyStudioFilter();
        refreshStudioState();
        fillMySounds();
        renderLeftovers();
        if (Meet.cloud) Meet.cloud.render(); // recordings on their way to Google Drive or Dropbox (meet-cloud.js)
    }

    // --- full-screen cards: what they say, what they show and their design (kept in this browser for next time)

    const CARD_KINDS = [['starting', 'Starting soon'], ['brb', 'Be right back'], ['ending', 'Thanks for watching'], ['title', 'Title card']];
    const CARD_PARTS = [['logo', 'Logo'], ['brand', 'Brand name'], ['title', 'Title'], ['sub', 'Subtitle'], ['count', 'Countdown'], ['date', 'Date & time'], ['web', 'Footer line']];
    const cardPrefs = (function () {
        try {
            return Object.assign({ kind: 'starting', d: 'aurora', min: 5, sh: {}, titles: {}, subs: {} }, JSON.parse(localStorage.getItem('meet:card') || '{}'));
        } catch (e) {
            return { kind: 'starting', d: 'aurora', min: 5, sh: {}, titles: {}, subs: {} };
        }
    })();
    function saveCardPrefs() {
        try {
            localStorage.setItem('meet:card', JSON.stringify(cardPrefs));
        } catch (e) { /* not kept */ }
    }
    function cardDesigner() {
        const designs = S.CARD_DESIGNS || { aurora: 'Aurora' };
        return '<div class="mt-seg mt-cardkinds" role="group" aria-label="Which card">' + CARD_KINDS.map(([k, l]) => '<button type="button" data-card-kind="' + k + '">' + esc(l) + '</button>').join('') + '</div>'
            + '<div class="row g-2 mt-1"><div class="col-6"><label class="form-label small">Design</label><select class="form-select form-select-sm" id="mtCardD" data-card-f="d">' + Object.keys(designs).map((k) => '<option value="' + k + '">' + esc(designs[k]) + '</option>').join('') + '</select></div>'
            + '<div class="col-6"><label class="form-label small">Countdown</label><div class="input-group input-group-sm"><input class="form-control" id="mtCardMin" data-card-f="min" type="number" min="0" max="120"><span class="input-group-text">min</span></div></div></div>'
            + '<label class="form-label small mt-2">Title</label><input class="form-control form-control-sm" id="mtCardTitle" data-card-f="title" maxlength="120">'
            + '<label class="form-label small mt-2">Subtitle</label><input class="form-control form-control-sm" id="mtCardSub" data-card-f="sub" maxlength="160">'
            + '<label class="form-label small mt-2">Footer line</label><input class="form-control form-control-sm" id="mtCardWeb" data-card-f="web" maxlength="100" placeholder="e.g. yourbrand.com · @yourbrand">'
            + '<label class="form-label small mt-2">Show</label><div class="mt-cardparts">' + CARD_PARTS.map(([k, l]) => '<label class="form-check"><input class="form-check-input" type="checkbox" data-card-sh="' + k + '"><span class="form-check-label">' + esc(l) + '</span></label>').join('') + '</div>'
            + (canPicture() ? '<div class="mt-cardimg" id="mtCardImg"><div class="mt-bgimg-pic" id="mtCardImgPic"></div><div class="d-flex flex-wrap gap-1 mt-1"><label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> Picture<input type="file" id="mtCardUpload" accept="image/*" hidden></label>'
                + '<button class="btn btn-sm btn-outline-light" type="button" data-card-img-lib="1"><i class="bx bx-images"></i> From library</button><button class="btn btn-sm btn-outline-light" type="button" data-card-img-clear="1" title="No picture"><i class="bx bx-x"></i></button></div>'
                + '<div class="small text-secondary mt-1">For the Photo and Split designs.</div></div><div id="mtCardResults" class="mt-results"></div>' : '')
            + '<div class="d-flex gap-1 mt-2"><button class="btn btn-sm btn-primary flex-fill" type="button" data-card-show="1"><i class="bx bx-slideshow"></i> Show the card</button><button class="btn btn-sm btn-outline-danger" type="button" data-card="">Hide card</button></div>'
            + '<div class="small text-secondary mt-1" id="mtCardNote"></div>';
    }
    /** The card to show (key: which one), from the designer's settings. */
    function buildCard(key, keepFrom) {
        const p = cardPrefs, def = (S.CARDS || {})[key] || {};
        const sh = {};
        for (const [k] of CARD_PARTS) {
            const on = p.sh[k] !== undefined ? !!p.sh[k] : !!(S.CARD_SHOW || {})[k];
            if (on !== !!(S.CARD_SHOW || {})[k]) sh[k] = on ? 1 : 0;
        }
        const card = { key, title: String(p.titles[key] || (key === 'title' ? Meet.room.title || C.title || '' : '')).slice(0, 120), start: Meet.stageT() };
        if (p.subs[key]) card.sub = String(p.subs[key]).slice(0, 160);
        if (p.d && p.d !== 'aurora') card.d = p.d;
        if (Object.keys(sh).length) card.sh = sh;
        if (p.web) card.web = String(p.web).slice(0, 100);
        if (p.img && p.img.src) card.img = Object.assign({}, p.img);
        const min = Number(p.min) || 0;
        const counts = p.sh.count !== undefined ? !!p.sh.count : true;
        card.until = key === 'starting' && counts && min > 0 ? Math.round(Meet.now() + min * 60000) : null;
        if (def.title === undefined) card.key = 'title';
        if (keepFrom) {
            card.start = keepFrom.start;
            if (keepFrom.key === key && !cardMinChanged) card.until = keepFrom.until;
        }
        return card;
    }
    let cardMinChanged = false, cardTimer = null;
    /** A card on the stage takes the designer's changes at once. */
    function updateLiveCard() {
        if (!S.scene.card) return;
        clearTimeout(cardTimer);
        cardTimer = setTimeout(() => {
            editScene((sc) => sc.card && (sc.card = buildCard(sc.card.key, sc.card)));
            cardMinChanged = false;
        }, 350);
    }
    function refreshCardForm() {
        const kind = cardPrefs.kind, def = (S.CARDS || {})[kind] || {};
        qsa('[data-card-kind]').forEach((b) => b.classList.toggle('active', b.dataset.cardKind === kind));
        const set = (id, v) => {
            const el = $(id);
            if (el && document.activeElement !== el) el.value = v;
        };
        set('mtCardD', cardPrefs.d || 'aurora');
        set('mtCardMin', cardPrefs.min === undefined ? 5 : cardPrefs.min);
        set('mtCardTitle', cardPrefs.titles[kind] || '');
        set('mtCardSub', cardPrefs.subs[kind] || '');
        set('mtCardWeb', cardPrefs.web || '');
        const ti = $('mtCardTitle'), su = $('mtCardSub');
        if (ti) ti.placeholder = def.title || Meet.room.title || C.title || 'Your title';
        if (su) su.placeholder = def.sub || 'A line under the title';
        qsa('[data-card-sh]').forEach((c) => (c.checked = cardPrefs.sh[c.dataset.cardSh] !== undefined ? !!cardPrefs.sh[c.dataset.cardSh] : !!(S.CARD_SHOW || {})[c.dataset.cardSh]));
        const pic = $('mtCardImgPic');
        const src = cardPrefs.img && cardPrefs.img.src;
        if (pic && pic.dataset.src !== (src || '')) {
            pic.dataset.src = src || '';
            pic.innerHTML = src ? '<img src="' + esc(src) + '" alt="">' : '<span class="small text-secondary">No picture</span>';
        }
        const note = $('mtCardNote');
        const live = S.scene.card;
        if (note) note.innerHTML = live ? '<i class="bx bx-broadcast"></i> On the stage: ' + esc(((CARD_KINDS.find(([k]) => k === live.key) || [])[1]) || 'a card') + '. Changes here show at once.' : '';
        const showBtn = document.querySelector('[data-card-show]');
        if (showBtn) showBtn.innerHTML = '<i class="bx bx-slideshow"></i> ' + (live && live.key === kind ? 'Show it again' : 'Show “' + esc(((CARD_KINDS.find(([k]) => k === kind) || [])[1]) || 'card') + '”');
    }
    document.addEventListener('input', (e) => {
        const f = e.target.dataset && e.target.dataset.cardF;
        if (!f) return;
        const v = e.target.value;
        if (f === 'title') cardPrefs.titles[cardPrefs.kind] = v;
        else if (f === 'sub') cardPrefs.subs[cardPrefs.kind] = v;
        else if (f === 'min') {
            cardPrefs.min = Math.max(0, Math.min(120, Number(v) || 0));
            cardMinChanged = true;
        } else cardPrefs[f] = v;
        saveCardPrefs();
        if (!S.scene.card || S.scene.card.key === cardPrefs.kind || f === 'd' || f === 'web') updateLiveCard();
    });
    document.addEventListener('change', (e) => {
        const k = e.target.dataset && e.target.dataset.cardSh;
        if (k) {
            cardPrefs.sh[k] = e.target.checked ? 1 : 0;
            saveCardPrefs();
            updateLiveCard();
        } else if (e.target.id === 'mtCardUpload' && e.target.files && e.target.files[0]) {
            uploadCardPicture(e.target.files[0]);
            e.target.value = '';
        }
    });
    document.addEventListener('click', (e) => {
        if (!e.target.closest('[data-card-show]')) return;
        const kind = cardPrefs.kind;
        cardMinChanged = false;
        editScene((sc) => (sc.card = buildCard(kind, null)));
    });
    async function uploadCardPicture(file) {
        const out = $('mtCardResults');
        if (!out || !/^image\//.test(file.type)) return;
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '…</div>';
        try {
            const m = await Studio.upload(file, { name: file.name, source: 'upload' });
            const link = await linkFor(m.id);
            cardPrefs.img = { src: link.url, mid: Number(m.id) || undefined };
            saveCardPrefs();
            refreshCardForm();
            updateLiveCard();
            out.innerHTML = '';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }

    function refreshStudioState() {
        const box = $('mtStudio');
        if (!box || !box.innerHTML) return;
        const sc = lookView();
        renderOnAir();
        const head = $('mtLookFor');
        if (head) {
            const SCN = Meet.scenes, id = lookId();
            const many = SCN && SCN.has(S.scene) && SCN.list(S.scene).length > 1;
            const s = many ? SCN.byId(S.scene, id) : null;
            head.innerHTML = s ? '<i class="bx bx-collection"></i> For the scene <strong>' + esc(s.n || 'Scene') + '</strong>' + (lookIsLive() ? '<em class="mt-pro-badge is-live">Live</em>' : '<em class="mt-pro-badge is-pv">Preview</em>')
                : '<i class="bx bx-collection"></i> For this scene';
            head.title = 'The sections marked “scene” (layout, look, effects, music, media and the banner) belong to each scene. Pick a scene in Studio mode to change its own.';
        }
        const bgBox = $('mtBgImg');
        if (bgBox) {
            const isImg = sc.backdrop === 'img';
            const pic = $('mtBgImgPic');
            if (pic) pic.hidden = !isImg;
            const dimBox = $('mtBgDimBox');
            if (dimBox) dimBox.hidden = !isImg;
            const upLabel = $('mtBgUpLabel');
            if (upLabel) upLabel.textContent = isImg ? 'Another picture' : 'Upload a backdrop picture';
            const src = sc.bgImg && sc.bgImg.src;
            if (pic && pic.dataset.src !== (src || '')) {
                pic.dataset.src = src || '';
                pic.innerHTML = src ? '<img src="' + esc(src) + '" alt="">' : '<span class="small text-secondary">No picture yet</span>';
            }
            const dim = Math.round(((sc.bgImg && sc.bgImg.dim) || 0) * 100);
            const dimEl = $('mtBgDim');
            if (dimEl && document.activeElement !== dimEl) dimEl.value = dim;
            const dv = $('mtBgDimVal');
            if (dv) dv.textContent = dim + '%';
        }
        qsa('[data-layout]', box).forEach((b) => b.classList.toggle('active', (sc.layout || 'auto') === b.dataset.layout));
        qsa('[data-look-shadow]', box).forEach((b) => {
            const on = S.shadowKey(sc.shadow) === b.dataset.lookShadow;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', String(on));
        });
        const freeBox = $('mtFreeBox');
        if (freeBox) freeBox.hidden = sc.layout !== 'free';
        qsa('[data-scene-sel]', box).forEach((s) => {
            const v = sc[s.dataset.sceneSel];
            if (document.activeElement !== s) s.value = v === null || v === undefined ? (s.dataset.sceneSel === 'themeId' ? String(C.themeId || '') : 'brand') : String(v);
        });
        qsa('[data-scene-bool]', box).forEach((c) => (c.checked = sc[c.dataset.sceneBool] !== false && !!(sc[c.dataset.sceneBool] || c.dataset.sceneBool === 'names')));
        const activeFx = new Set();
        for (const it of sc.overlays || []) if (it.type === 'fx' && !it.pack && R && R.end(it) > Meet.stageT() + 0.2) Object.keys(it.fx || {}).forEach((k) => activeFx.add(k));
        qsa('[data-fx]', box).forEach((b) => b.classList.toggle('active', activeFx.has(b.dataset.fx)));
        qsa('details.mt-fxsit', box).forEach((d) => {
            const on = d.querySelectorAll('[data-fx].active').length;
            const n = d.querySelector('[data-fxsit-n]');
            if (n) n.textContent = on ? on + ' on' : '';
        });
        const fr = (sc.overlays || []).find((it) => it.type === 'frame' && !it.pack && R && R.end(it) > Meet.stageT() + 0.2);
        const fs = $('mtFrameSel');
        if (fs && document.activeElement !== fs) fs.value = fr ? fr.frame.key : '';
        const packs = Array.from(new Set((sc.overlays || []).filter((it) => it.pack && R && R.end(it) > Meet.stageT() + 0.2 && it.type !== 'text' && it.type !== 'sticker').map((it) => it.pack)));
        const note = $('mtOccNote');
        if (note) note.innerHTML = packs.length ? 'On now: ' + packs.map((k) => {
            const o = R.occasion(k);
            return '<span class="badge bg-info text-white me-1">' + esc(o ? o.name : k) + ' <i class="bx bx-x" role="button" data-occ-off="' + esc(k) + '"></i></span>';
        }).join('') : '';
        const occSel = $('mtOccSel');
        if (occSel && R) {
            const o = R.occasion(occSel.value);
            if (o && o.note && note) note.innerHTML += '<div class="small text-secondary mt-1"><i class="bx bx-info-circle"></i> ' + esc(o.note) + '</div>';
        }
        const bt = $('mtBannerText');
        if (bt && document.activeElement !== bt) {
            const b = sc.banner && sc.banner.out == null ? sc.banner : null;
            const keep = (id, v) => {
                const el = $(id);
                if (el && document.activeElement !== el && v != null) el.value = v;
            };
            if (b) {
                bt.value = b.text || '';
                keep('mtBannerTag', b.tag || '');
                keep('mtBannerMode', b.mode || 'bar');
                keep('mtBannerStyle', b.style || 'solid');
                keep('mtBannerAnim', b.anim || 'rise');
                keep('mtBannerLoop', b.loop || 'none');
                keep('mtBannerSpeed', b.speed || 'm');
            }
            const sb = $('mtBannerSpeedBox');
            if (sb) sb.hidden = ($('mtBannerMode') || {}).value !== 'ticker';
        }
        renderNowPlaying();
        renderMediaList();
        refreshCardForm();
        renderRecState();
        if (Meet.sponsors) Meet.sponsors.refresh();
        if (Meet.cta) Meet.cta.refresh();
    }

    document.addEventListener('change', (e) => {
        const el = e.target;
        if (el.dataset && el.dataset.bannerSet) {
            // the banner on screen takes a new look, effect, speed or mode at once (a new entrance waits for Show)
            const key = el.dataset.bannerSet, val = el.value;
            if (key === 'mode') {
                const sb = $('mtBannerSpeedBox');
                if (sb) sb.hidden = val !== 'ticker';
            }
            if (key !== 'anim') editLook((sc) => {
                if (sc.banner && sc.banner.text && sc.banner.out == null) sc.banner[key] = val;
            });
            return;
        }
        if (el.dataset && el.dataset.sceneSel) {
            const key = el.dataset.sceneSel, val = el.value;
            if (key === 'backdrop' && val === 'img' && !(lookView().bgImg && lookView().bgImg.src)) {
                el.value = lookView().backdrop || 'brand';
                backdropPicker();
                return;
            }
            editLook((sc) => (sc[key] = key === 'themeId' ? Number(val) || null : val));
        } else if (el.dataset && el.dataset.sceneBool) {
            const key = el.dataset.sceneBool, val = el.checked;
            editLook((sc) => (sc[key] = val));
        } else if (el.id === 'mtFrameSel') {
            const key = el.value;
            editLook((sc) => {
                S.endItems(sc, (it) => it.type === 'frame' && !it.pack);
                if (key) sc.overlays.push({ id: Meet.uid('f'), type: 'frame', start: Meet.stageT(), in: 0, out: 1e6, speed: 1, frame: { key }, opacity: 1, fadeIn: 0.8, fadeOut: 0.8 });
            });
        } else if (el.id === 'mtOccSel') {
            refreshStudioState();
        } else if (el.id === 'mtBgUpload' && el.files && el.files[0]) {
            uploadBackdrop(el.files[0]);
            el.value = '';
        } else if (el.id === 'mtMediaUpload' && el.files && el.files[0]) {
            uploadMedia(el.files[0]);
            el.value = '';
        } else if (el.id === 'mtMusicUpload' && el.files && el.files[0]) {
            uploadMusic(el.files[0]);
            el.value = '';
        }
    });

    document.addEventListener('click', async (e) => {
        const t = e.target;
        const lay = t.closest('[data-layout]');
        if (lay) {
            const was = lookView().layout;
            editLook((sc) => (sc.layout = lay.dataset.layout));
            if (lay.dataset.layout === 'free' && was !== 'free') Meet.toast('info', 'Drag pictures on the stage to move them; drag a corner or an edge to resize them into any shape.');
            return;
        }
        if (t.closest('[data-free-reset]')) {
            editLook((sc) => delete sc.free);
            return;
        }
        const shd = t.closest('[data-look-shadow]');
        if (shd) {
            const k = S.shadowKey(shd.dataset.lookShadow);
            editLook((sc) => (k === 'faint' ? delete sc.shadow : (sc.shadow = k)));
            return;
        }
        const occ = t.closest('[data-occ]');
        if (occ) {
            const key = $('mtOccSel').value;
            const greetOnly = occ.dataset.occ === 'greet';
            editLook((sc) => {
                if (!greetOnly) S.endItems(sc, (it) => !!it.pack && (it.type === 'fx' || it.type === 'frame'));
                sc.overlays.push(...S.occasionItems(key, greetOnly ? { frame: false, fx: false } : {}));
            });
            return;
        }
        const off = t.closest('[data-occ-off]');
        if (off) {
            editLook((sc) => S.endItems(sc, (it) => it.pack === off.dataset.occOff));
            return;
        }
        const fx = t.closest('[data-fx]');
        if (fx) {
            const key = fx.dataset.fx;
            editLook((sc) => {
                const now = Meet.stageT();
                const on = (sc.overlays || []).some((it) => it.type === 'fx' && !it.pack && it.fx && it.fx[key] && R.end(it) > now + 0.2);
                if (on) S.endItems(sc, (it) => it.type === 'fx' && !it.pack && it.fx && it.fx[key]);
                else sc.overlays.push({ id: Meet.uid('x'), type: 'fx', start: now, in: 0, out: 1e6, speed: 1, fx: { [key]: R.FX[key].def || 0.6 }, fadeIn: 1, fadeOut: 1 });
            });
            return;
        }
        if (t.closest('[data-clear-fx]')) {
            editLook((sc) => S.endItems(sc, () => true));
            return;
        }
        const card = t.closest('[data-card]');
        if (card) {
            const key = card.dataset.card;
            editScene((sc) => (sc.card = key ? buildCard(key, null) : null));
            return;
        }
        const ck = t.closest('[data-card-kind]');
        if (ck) {
            cardPrefs.kind = ck.dataset.cardKind;
            saveCardPrefs();
            refreshCardForm();
            return;
        }
        if (t.closest('[data-card-img-lib]')) {
            libraryPicker('cardimg');
            return;
        }
        if (t.closest('[data-card-img-clear]')) {
            delete cardPrefs.img;
            saveCardPrefs();
            refreshCardForm();
            updateLiveCard();
            return;
        }
        const ban = t.closest('[data-banner]');
        if (ban) {
            const text = ($('mtBannerText').value || '').trim();
            const val = (id, def) => (($(id) || {}).value || def);
            if (ban.dataset.banner === 'show' && text) {
                editLook((sc) => (sc.banner = {
                    text: text.slice(0, 160), tag: String(val('mtBannerTag', '')).trim().slice(0, 16), mode: val('mtBannerMode', 'bar'),
                    style: val('mtBannerStyle', 'solid'), anim: val('mtBannerAnim', 'rise'), loop: val('mtBannerLoop', 'none'), speed: val('mtBannerSpeed', 'm'),
                    start: Meet.stageT(),
                }));
                return;
            }
            // Hide: it leaves the way it came in, then the scene drops it
            const leaving = Meet.stageT();
            editLook((sc) => {
                if (sc.banner && sc.banner.text && sc.banner.out == null) sc.banner.out = leaving;
                else sc.banner = null;
            });
            setTimeout(() => editLook((sc) => {
                if (sc.banner && sc.banner.out != null && sc.banner.out <= leaving + 0.01) sc.banner = null;
            }), 650);
            return;
        }
        const tm = t.closest('[data-timer]');
        if (tm) {
            const a = tm.dataset.timer;
            editScene((sc) => {
                if (a === 'stop') sc.timer = null;
                else if (a === 'add' && sc.timer) sc.timer.until = Math.max(sc.timer.until, Math.round(Meet.now())) + 60000;
                else if (a === 'start') {
                    const min = Math.max(1, Number($('mtTimerMin').value) || 10);
                    sc.timer = { label: ($('mtTimerLabel').value || '').trim().slice(0, 40), until: Math.round(Meet.now() + min * 60000), dur: min * 60 };
                }
            });
            return;
        }
        if (t.closest('[data-chatpin-clear]')) {
            editScene((sc) => (sc.chatPin = null));
            return;
        }
        if (t.closest('[data-names-all]')) {
            const now = Meet.stageT();
            editScene((sc) => {
                sc.lower = sc.lower || {};
                for (const p of Meet.people.values()) sc.lower[p.peerId] = { name: p.name, title: p.headline || '', start: now, end: now + 8 };
            });
            return;
        }
        const md = t.closest('[data-media]');
        if (md) {
            const a = md.dataset.media;
            if (a === 'screen') M.startScreen().catch((err) => err && err.name !== 'NotAllowedError' && Meet.toast('error', err.message));
            else if (a === 'cam2') pickSecondCamera();
            else if (a === 'phone' && Meet.phone) Meet.phone.open();
            else if (a === 'library') libraryPicker('media');
            return;
        }
        const mctl = t.closest('[data-mctl]');
        if (mctl) {
            mediaControl(mctl.dataset.mctl, mctl.dataset.id);
            return;
        }
        const r = t.closest('[data-rec]');
        if (r) {
            const a = r.dataset.rec;
            if (a === 'start') recordStart();
            else if (a === 'pause') Meet.recorder.pause();
            else if (a === 'stop') recordStop();
            return;
        }
        const mu = t.closest('[data-music]');
        if (mu) {
            musicControl(mu.dataset.music);
            return;
        }
        if (t.closest('[data-bg-lib]')) {
            libraryPicker('backdrop');
            return;
        }
        if (t.closest('[data-music-yt]')) {
            musicFromYoutube();
            return;
        }
        if (t.closest('[data-music-lib]')) {
            libraryPicker('music');
            return;
        }
        const pick = t.closest('[data-pick]');
        if (pick) {
            pickResult(JSON.parse(pick.dataset.pick), pick);
            return;
        }
        const prev = t.closest('[data-preview]');
        if (prev) {
            previewAudio(prev.dataset.preview, prev);
            return;
        }
        const lo = t.closest('[data-leftover]');
        if (lo) leftoverAction(lo.dataset.leftover, Number(lo.dataset.id));
        if (t.id === 'mtSfxFind') search('sfx');
        if (t.id === 'mtMusicFind') search('music');
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        if (e.target.id === 'mtMusicYt') {
            e.preventDefault();
            musicFromYoutube();
        } else if (e.target.id === 'mtSfxQ') {
            e.preventDefault();
            search('sfx');
        } else if (e.target.id === 'mtMusicQ') {
            e.preventDefault();
            search('music');
        }
    });

    // --- music, sounds and media from the owner's library (the host)

    let previewEl = null;
    function previewAudio(url, btn) {
        if (previewEl && previewEl.src === url && !previewEl.paused) {
            previewEl.pause();
            btn.innerHTML = '<i class="bx bx-play"></i>';
            return;
        }
        if (previewEl) previewEl.pause();
        qsa('[data-preview]').forEach((b) => (b.innerHTML = '<i class="bx bx-play"></i>'));
        previewEl = new Audio(url);
        previewEl.volume = 0.6;
        previewEl.play().catch(() => Meet.toast('error', 'That preview did not play.'));
        btn.innerHTML = '<i class="bx bx-pause"></i>';
        previewEl.onended = () => (btn.innerHTML = '<i class="bx bx-play"></i>');
    }
    async function search(kind) {
        const q = ($(kind === 'sfx' ? 'mtSfxQ' : 'mtMusicQ').value || '').trim();
        const out = $(kind === 'sfx' ? 'mtSfxResults' : 'mtMusicResults');
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Searching the free library…</div>';
        try {
            const res = await Studio.get(Studio.routes.musicSearch, { q, category: kind === 'sfx' ? 'sfx' : 'music' });
            const rows = (res.data && res.data.results) || [];
            out.innerHTML = rows.length ? rows.map((r) => '<div class="mt-result"><button type="button" class="mt-icon-btn" data-preview="' + esc(r.previewUrl) + '" title="Listen (only you)"><i class="bx bx-play"></i></button><div class="mt-rtext"><strong>' + esc(r.title) + '</strong><small>' + esc((r.creator || '') + (r.duration ? ' · ' + Meet.fmt(r.duration) : '') + ' · ' + r.licenseLabel) + '</small></div>'
                + '<button type="button" class="btn btn-sm btn-primary" data-pick=\'' + esc(JSON.stringify({ kind, openverseId: r.id, title: r.title, credit: r.needsCredit ? r.attribution : '' })) + '\'>' + (kind === 'sfx' ? 'Add' : 'Play') + '</button></div>').join('')
                : '<div class="small text-secondary p-2">Nothing found. Try other words.</div>';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    async function libraryPicker(kind) {
        const out = $(kind === 'music' ? 'mtMusicResults' : kind === 'backdrop' ? 'mtBgResults' : kind === 'cardimg' ? 'mtCardResults' : 'mtMediaResults');
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Loading your library…</div>';
        try {
            const params = { per: 40 };
            if (kind === 'music') params.kind = 'audio';
            if (kind === 'backdrop' || kind === 'cardimg') params.kind = 'image';
            const res = await Studio.get(Studio.routes.library, params);
            let rows = (res.data || []).filter((m) => m.status === 'ready' && (kind === 'music' ? m.kind === 'audio' : kind === 'backdrop' || kind === 'cardimg' ? m.kind === 'image' : m.kind === 'image' || m.kind === 'video'));
            out.innerHTML = rows.length ? rows.map((m) => '<div class="mt-result">' + (m.thumb ? '<img src="' + esc(m.thumb) + '" alt="">' : '<i class="bx ' + (m.kind === 'audio' ? 'bx-music' : m.kind === 'video' ? 'bx-movie' : 'bx-image') + ' mt-rico"></i>') + '<div class="mt-rtext"><strong>' + esc(m.name) + '</strong><small>' + esc(m.sourceLabel + (m.duration ? ' · ' + Meet.fmt(m.duration) : '')) + '</small></div>'
                + '<button type="button" class="btn btn-sm btn-primary" data-pick=\'' + esc(JSON.stringify({ kind: kind === 'music' || kind === 'backdrop' || kind === 'cardimg' ? kind : 'media', mediaId: m.id, title: m.name, credit: m.attribution || '' })) + '\'>' + (kind === 'music' ? 'Play' : kind === 'backdrop' || kind === 'cardimg' ? 'Use' : 'Add') + '</button></div>').join('')
                : '<div class="small text-secondary p-2">Nothing in your library yet.</div>';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    async function linkFor(mediaId) {
        const res = await Studio.get(C.rec.mediaLink, { id: mediaId });
        return res.data;
    }

    // The owner's sounds made in the sound editor (the library's source "sound"), on the Studio's sound board.
    // They play like the board's own sounds: through the mixer (so into the recording) and, by a link that works
    // for 12 hours, for everyone in the room.
    let mySounds = null, mySoundsAt = 0;
    const mySoundLinks = new Map();
    async function fillMySounds() {
        const box = $('mtMySounds');
        if (!box) return;
        if (!mySounds || Date.now() - mySoundsAt > 60000) {
            try {
                const res = await Studio.get(Studio.routes.library, { kind: 'audio', source: 'sound', per: 60 });
                mySounds = (res && res.data) || [];
            } catch (e) {
                mySounds = mySounds || [];
            }
            mySoundsAt = Date.now();
        }
        const el = $('mtMySounds');
        if (!el) return;
        el.innerHTML = mySounds.length
            ? mySounds.map((m) => '<button type="button" class="mt-sfx" data-my-sound="' + esc(m.id) + '" title="' + esc(m.name) + '">' + sfxIcon('', ['bx-equalizer', '#f0ad00']) + '<span>' + esc(String(m.name || '').replace(/\.[a-z0-9]{2,4}$/i, '')) + '</span></button>').join('')
            : '<div class="small text-secondary" style="grid-column:1/-1">None yet. Make one in the sound editor and press Save to My sounds.</div>';
    }
    document.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-my-sound]');
        if (!b || !entered || !sfxAllowed()) return;
        const id = b.dataset.mySound;
        try {
            let link = mySoundLinks.get(id);
            if (!link || Date.now() - link.at > 11 * 3600 * 1000) {
                link = { url: (await linkFor(id)).url, at: Date.now() };
                mySoundLinks.set(id, link);
            }
            Meet.audio.playSfx({ url: link.url }, 0.9);
            Meet.rtc.broadcast({ t: 'sfx', key: null, url: link.url, name: Meet.me.name });
        } catch (err) {
            Meet.toast('error', err.message || 'That sound could not be played.');
        }
    });
    async function pickResult(p, btn) {
        btn.disabled = true;
        const label = btn.textContent;
        btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i>';
        try {
            let mediaId = p.mediaId;
            if (!mediaId && p.openverseId) {
                const imp = await Studio.api('POST', Studio.routes.musicImport, { openverseId: p.openverseId });
                mediaId = imp.data.id;
            }
            const link = await linkFor(mediaId);
            if (p.kind === 'sfx') {
                const list = customSfx();
                list.push({ title: p.title.slice(0, 40), url: link.url });
                localStorage.setItem('meet:sfx', JSON.stringify(list.slice(-24)));
                renderSfxMenu();
                renderStudio();
                Meet.toast('success', 'Added to your sound board. The link works for 12 hours; add it again for a later meeting.');
            } else if (p.kind === 'cardimg') {
                cardPrefs.img = { src: link.url, mid: Number(mediaId) || undefined };
                saveCardPrefs();
                refreshCardForm();
                updateLiveCard();
                const out = $('mtCardResults');
                if (out) out.innerHTML = '';
            } else if (p.kind === 'backdrop') {
                setBackdropPicture(link, mediaId);
                const out = $('mtBgResults');
                if (out) out.innerHTML = '';
            } else if (p.kind === 'music') {
                playMusic({ url: link.url, mid: Number(mediaId) || undefined, title: p.title, credit: p.credit || '' });
            } else {
                addMediaToScene(link, p.title, mediaId);
            }
        } catch (err) {
            Meet.toast('error', err.message);
        } finally {
            btn.disabled = false;
            btn.textContent = label;
        }
    }
    /** New music for the edited scene (its volume, ducking, "every scene" and "start over" kept from the music it replaces). */
    function playMusic(m) {
        editLook((sc) => {
            const was = sc.music || {};
            sc.music = Object.assign({ startedAt: Meet.stageT(), volume: was.volume || 0.35, loop: true, duck: was.duck !== false }, was.all ? { all: 1 } : {}, was.fs ? { fs: 1 } : {}, m);
            for (const k of Object.keys(sc.music)) if (sc.music[k] === undefined) delete sc.music[k];
        });
    }
    Meet.playMusic = playMusic;
    /** The edited scene's backdrop becomes a picture from the library. */
    function setBackdropPicture(link, mid) {
        editLook((sc) => {
            sc.backdrop = 'img';
            sc.bgImg = { src: link.url, mid: Number(mid) || undefined, dim: (sc.bgImg && sc.bgImg.dim) || 0 };
            if (!sc.bgImg.mid) delete sc.bgImg.mid;
        });
    }
    function backdropPicker() {
        libraryPicker('backdrop');
    }
    /**
     * A big photo brought down to what the stage needs (it still covers
     * 2560 × 1440), as a JPEG: quicker to send, to load for everyone and to
     * draw on every frame of the recording. A small one goes as it is.
     */
    async function fitBackdrop(file) {
        if (!window.createImageBitmap || file.type === 'image/gif') return file;
        const bmp = await createImageBitmap(file);
        const k = Math.min(1, Math.max(2560 / bmp.width, 1440 / bmp.height));
        if (k >= 1 && file.size <= 3 * 1024 * 1024) {
            bmp.close();
            return file;
        }
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(bmp.width * k));
        c.height = Math.max(1, Math.round(bmp.height * k));
        const g = c.getContext('2d');
        g.fillStyle = '#000';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(bmp, 0, 0, c.width, c.height);
        bmp.close();
        const blob = await new Promise((done) => c.toBlob(done, 'image/jpeg', 0.9));
        return blob ? new File([blob], file.name.replace(/\.[a-z0-9]+$/i, '') + '.jpg', { type: 'image/jpeg' }) : file;
    }
    async function uploadBackdrop(file) {
        const out = $('mtBgResults');
        if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
            Meet.toast('error', 'Pick a picture (JPG, PNG or WebP).');
            return;
        }
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '… <span id="mtBgPct">0%</span></div>';
        try {
            file = await fitBackdrop(file).catch(() => file);
            const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (pct) => {
                const el = $('mtBgPct');
                if (el) el.textContent = Math.round(pct * 100) + '%';
            });
            setBackdropPicture(await linkFor(m.id), m.id);
            out.innerHTML = '';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    let dimTimer = null;
    document.addEventListener('input', (e) => {
        if (e.target.id !== 'mtBgDim') return;
        const v = Number(e.target.value) / 100;
        const dv = $('mtBgDimVal');
        if (dv) dv.textContent = Math.round(v * 100) + '%';
        clearTimeout(dimTimer);
        dimTimer = setTimeout(() => editLook((sc) => sc.bgImg && (sc.bgImg.dim = v)), 200);
    });
    function addMediaToScene(link, title, mid) {
        editLook((sc) => {
            sc.media = (sc.media || []).concat([Object.assign({ id: Meet.uid('m'), kind: link.kind === 'image' ? 'image' : 'video', url: link.url, name: title || link.name || 'Media', startedAt: Meet.stageT(), volume: 1, loop: false, onStage: true }, mid ? { mid: Number(mid) } : {})]);
            if (sc.layout === 'auto' || sc.layout === 'grid') sc.layout = 'screen';
        });
    }
    async function uploadMedia(file) {
        const out = $('mtMediaResults');
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '… <span id="mtUpPct">0%</span></div>';
        try {
            const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (p) => {
                const el = $('mtUpPct');
                if (el) el.textContent = Math.round(p * 100) + '%';
            });
            addMediaToScene(await linkFor(m.id), file.name, m.id);
            out.innerHTML = '';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    async function uploadMusic(file) {
        const out = $('mtMusicResults');
        out.innerHTML = '<div class="small text-secondary p-2"><i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '… <span id="mtMusicPct">0%</span></div>';
        try {
            const m = await Studio.upload(file, { kind: 'audio', name: file.name, source: 'upload' }, (p) => {
                const el = $('mtMusicPct');
                if (el) el.textContent = Math.round(p * 100) + '%';
            });
            const link = await linkFor(m.id);
            const title = file.name.replace(/\.[a-z0-9]+$/i, '');
            playMusic({ url: link.url, mid: Number(m.id) || undefined, title, credit: '' });
            out.innerHTML = '';
        } catch (err) {
            out.innerHTML = '<div class="small text-danger p-2">' + esc(err.message) + '</div>';
        }
    }
    function renderMediaList() {
        const box = $('mtMediaList');
        if (!box) return;
        const list = lookView().media || [];
        const mine = M.screens;
        box.innerHTML = mine.map((s) => '<div class="mt-result"><i class="bx ' + (s.kind === 'cam2' ? 'bx-camera' : s.phone ? 'bx-mobile' : 'bx-desktop') + ' mt-rico"></i><div class="mt-rtext"><strong>' + esc(s.label) + '</strong><small>' + (s.phone ? 'Your phone, live' : 'Yours, live') + '</small></div><button class="btn btn-sm btn-outline-danger" type="button" data-mctl="unshare" data-id="' + esc(s.id) + '">Stop</button></div>').join('')
            + list.map((m) => {
                if (m.kind === 'slides' && Meet.slides) return Meet.slides.mediaRow(m);
                const paused = m.pausedAt !== undefined && m.pausedAt !== null;
                return '<div class="mt-result"><i class="bx ' + (m.kind === 'image' ? 'bx-image' : 'bx-movie') + ' mt-rico"></i><div class="mt-rtext"><strong>' + esc(m.name) + '</strong><small>' + (m.kind === 'video' ? (paused ? 'Paused' : 'Playing') : 'Picture') + '</small></div>'
                    + (m.kind === 'video' ? '<button class="mt-icon-btn" type="button" data-mctl="' + (paused ? 'play' : 'pause') + '" data-id="' + esc(m.id) + '"><i class="bx ' + (paused ? 'bx-play' : 'bx-pause') + '"></i></button><button class="mt-icon-btn" type="button" data-mctl="restart" data-id="' + esc(m.id) + '" title="From the start"><i class="bx bx-revision"></i></button>' : '')
                    + '<button class="mt-icon-btn" type="button" data-mctl="remove" data-id="' + esc(m.id) + '" title="Remove"><i class="bx bx-trash"></i></button></div>';
            }).join('');
    }
    Meet.on('local-screens', () => renderMediaList());
    function mediaControl(a, id) {
        if (a === 'unshare') {
            M.stopScreen(id);
            return;
        }
        editLook((sc) => {
            const m = (sc.media || []).find((x) => x.id === id);
            if (!m) return;
            const t = Meet.stageT();
            if (a === 'remove') sc.media = sc.media.filter((x) => x.id !== id);
            else if (a === 'pause' && (m.pausedAt === undefined || m.pausedAt === null)) m.pausedAt = t;
            else if (a === 'play' && m.pausedAt !== undefined && m.pausedAt !== null) {
                m.startedAt = t - (m.pausedAt - m.startedAt);
                m.pausedAt = null;
            } else if (a === 'restart') {
                m.startedAt = t;
                m.pausedAt = null;
            }
        });
    }
    async function pickSecondCamera() {
        await M.listDevices();
        const cams = M.devices.cams;
        if (cams.length < 2) {
            Meet.toast('info', 'Only one camera is connected. Plug in another (or a capture card) and try again.');
            return;
        }
        const cur = M.camRaw && M.camRaw.getVideoTracks()[0] ? M.camRaw.getVideoTracks()[0].getSettings().deviceId : M.prefs.camId;
        const other = cams.find((c) => c.deviceId !== cur) || cams[1];
        const id = await Meet.ask({ title: 'Add a second camera', select: { label: 'Which camera?', options: cams.map((c, i) => [c.deviceId, c.label || 'Camera ' + (i + 1)]), value: other.deviceId }, ok: 'Add camera' });
        if (id === null) return;
        const pickCam = cams.find((c) => c.deviceId === id) || other;
        M.startExtraCam(pickCam.deviceId).catch((err) => Meet.toast('error', M.friendly(err, 'camera').message));
    }
    /** Where the edited scene's music is ({pos, dur} seconds; dur 0 while unknown). */
    function musicPos(m) {
        const paused = m.pausedAt !== undefined && m.pausedAt !== null;
        let pos = (paused ? m.pausedAt : Meet.stageT()) - (Number(m.startedAt) || 0);
        let dur = Number(m.dur) || 0;
        if (lookIsLive()) {
            if (m.yt && Meet.yt) dur = Meet.yt.duration() || dur;
            else if (Meet.music.el && Meet.music.cur && Meet.music.cur.url === m.url && isFinite(Meet.music.el.duration)) dur = Meet.music.el.duration || dur;
        }
        if (dur > 0) pos = m.loop !== false ? ((pos % dur) + dur) % dur : Math.min(pos, dur);
        return { pos: Math.max(0, pos), dur };
    }
    function renderNowPlaying() {
        const box = $('mtNowPlaying');
        if (!box) return;
        const m = lookView().music;
        if (!m) {
            box.innerHTML = '<div class="small text-secondary">No music in this scene.</div>';
            return;
        }
        const paused = m.pausedAt !== undefined && m.pausedAt !== null;
        const live = lookIsLive();
        const { pos, dur } = musicPos(m);
        const vol = Math.round((m.volume === undefined ? 0.35 : m.volume) * 100);
        const sub = m.yt ? 'From YouTube' + (live ? '' : ' · plays when this scene is live') : m.credit ? 'Credit: ' + m.credit : live ? 'Playing for everyone' : 'Plays when this scene is live';
        box.innerHTML = '<div class="mt-now"><i class="bx ' + (m.yt ? 'bxl-youtube' : 'bx-music') + '"></i><div class="mt-rtext"><strong>' + esc(m.title || 'Music') + '</strong><small>' + esc(sub) + '</small></div>'
            + '<button class="mt-icon-btn" type="button" data-music="restart" title="From the start"><i class="bx bx-skip-previous"></i></button>'
            + '<button class="mt-icon-btn" type="button" data-music="' + (paused ? 'play' : 'pause') + '" title="' + (paused ? 'Play' : 'Pause') + '"><i class="bx ' + (paused ? 'bx-play' : 'bx-pause') + '"></i></button>'
            + '<button class="mt-icon-btn" type="button" data-music="stop" title="Stop and remove"><i class="bx bx-stop"></i></button></div>'
            + '<div class="mt-seek"><span id="mtMusicCur">' + Meet.fmt(Math.floor(pos)) + '</span><input type="range" class="form-range" id="mtMusicSeek" min="0" max="' + Math.max(1, Math.round(dur)) + '" step="1" value="' + Math.round(pos) + '"' + (dur ? '' : ' disabled') + ' aria-label="Position in the track"><span id="mtMusicDur">' + (dur ? Meet.fmt(Math.round(dur)) : '–:––') + '</span></div>'
            + '<label class="form-label small d-flex justify-content-between mt-1">Volume <span>' + vol + '%</span></label><input type="range" class="form-range" min="0" max="100" value="' + vol + '" id="mtMusicVol">'
            + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtMusicDuck"' + (m.duck !== false ? ' checked' : '') + '><label class="form-check-label" for="mtMusicDuck">Lower the music while people talk</label></div>'
            + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtMusicLoop"' + (m.loop !== false ? ' checked' : '') + '><label class="form-check-label" for="mtMusicLoop">Repeat</label></div>'
            + (Meet.scenes && Meet.scenes.has(S.scene) && Meet.scenes.list(S.scene).length > 1 ? '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtMusicAll"' + (m.all ? ' checked' : '') + '><label class="form-check-label" for="mtMusicAll">Keep playing in scenes without music of their own</label></div>'
                + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtMusicFs"' + (m.fs ? ' checked' : '') + '><label class="form-check-label" for="mtMusicFs">Start over each time this scene comes on</label></div>' : '')
            + (m.yt ? '<div class="small text-secondary mt-1"><i class="bx bx-info-circle"></i> Everyone hears it from YouTube in a small player in the corner. YouTube sound can’t be recorded, so it is not in the recording.</div>' : '');
    }
    // the position moves along while the Studio is open (not while the host drags it)
    let seeking = false;
    setInterval(() => {
        const seek = $('mtMusicSeek');
        if (!seek || seeking) return;
        const m = lookView().music;
        if (!m) return;
        const { pos, dur } = musicPos(m);
        if (dur && seek.disabled) {
            renderNowPlaying();
            return;
        }
        seek.value = Math.round(pos);
        const cur = $('mtMusicCur');
        if (cur) cur.textContent = Meet.fmt(Math.floor(pos));
    }, 500);
    document.addEventListener('pointerdown', (e) => {
        if (e.target.id === 'mtMusicSeek') seeking = true;
    });
    document.addEventListener('pointerup', () => setTimeout(() => (seeking = false), 50));
    function musicControl(a, at) {
        editLook((sc) => {
            const m = sc.music;
            if (!m) return;
            const t = Meet.stageT();
            const paused = m.pausedAt !== undefined && m.pausedAt !== null;
            delete m.ap;
            if (a === 'stop') sc.music = null;
            else if (a === 'pause' && !paused) m.pausedAt = t;
            else if (a === 'play' && paused) {
                m.startedAt = t - (m.pausedAt - m.startedAt);
                m.pausedAt = null;
            } else if (a === 'restart' || a === 'seek') {
                const pos = a === 'restart' ? 0 : Math.max(0, Number(at) || 0);
                if (paused) m.startedAt = m.pausedAt - pos;
                else m.startedAt = t - pos;
            }
        });
    }
    let volTimer = null;
    document.addEventListener('input', (e) => {
        if (e.target.id === 'mtMusicSeek') {
            const cur = $('mtMusicCur');
            if (cur) cur.textContent = Meet.fmt(Math.floor(Number(e.target.value) || 0));
            return;
        }
        if (e.target.id !== 'mtMusicVol') return;
        const v = Number(e.target.value) / 100;
        if (lookIsLive()) {
            Meet.music.volume = v;
            if (Meet.audio.music) Meet.audio.music.gain.value = v;
        }
        clearTimeout(volTimer);
        volTimer = setTimeout(() => editLook((sc) => sc.music && (sc.music.volume = v)), 300);
    });
    document.addEventListener('change', (e) => {
        const id = e.target.id;
        if (id === 'mtMusicSeek') {
            seeking = false;
            musicControl('seek', Number(e.target.value));
        } else if (id === 'mtMusicDuck' || id === 'mtMusicLoop' || id === 'mtMusicAll' || id === 'mtMusicFs') {
            const on = e.target.checked;
            editLook((sc) => {
                if (!sc.music) return;
                if (id === 'mtMusicDuck') sc.music.duck = on;
                else if (id === 'mtMusicLoop') sc.music.loop = on;
                else if (id === 'mtMusicFs') {
                    if (on) sc.music.fs = 1;
                    else delete sc.music.fs;
                } else if (on) sc.music.all = 1;
                else delete sc.music.all;
            });
        }
    });
    /** Music from a YouTube link (the Background music section). */
    function musicFromYoutube() {
        const input = $('mtMusicYt');
        const text = input ? input.value.trim() : '';
        const id = Meet.yt && Meet.yt.parse(text);
        if (!id) {
            Meet.toast('error', 'That does not look like a YouTube link. Copy it from the address bar or the Share button.');
            return;
        }
        const start = Meet.yt.startOf(text);
        playMusic({ yt: id, title: 'YouTube', startedAt: Meet.stageT() - start, s0: start > 0 ? start : undefined });
        input.value = '';
    }

    // --- recording

    /**
     * Where the recording is saved, asked before it starts (Chrome and Edge):
     * the folder used last time (the browser may ask again for permission),
     * or one picked now. Resolves with the folder, or null when the host
     * stops there.
     */
    async function recordingFolder(intro) {
        const F = Meet.recorder.folder;
        let saved = await F.saved();
        for (;;) {
            const choice = await Meet.ask({
                title: 'Start recording?',
                body: intro + '\n\n' + (saved
                    ? 'It is saved on this computer, in your folder “' + saved.name + '”: written there as it records, and the finished MP4 when you stop.'
                    : 'First choose a folder on this computer for it (Videos, say). It is written there as it records, and the finished MP4 is saved there when you stop.'),
                choices: saved
                    ? [{ value: 'other', label: 'Choose another folder', cls: 'btn-outline-light' }, { value: 'same', label: 'Start recording', cls: 'btn-danger' }]
                    : [{ value: 'choose', label: 'Choose a folder and start', cls: 'btn-danger' }],
            });
            if (!choice) return null;
            try {
                if (choice === 'same') return await F.use(saved);
                const dir = await F.choose();
                if (dir) return dir;
            } catch (e) {
                saved = choice === 'same' ? null : saved;
                await Meet.ask({ title: 'Choose another folder', body: e.message + '\n\nPick a folder of your own, like Videos or Documents (not a system folder).', ok: 'OK', cancel: false });
            }
        }
    }
    async function recordStart() {
        if (!canRecord()) return;
        const people = Meet.headcount() - 1;
        const intro = 'Everyone' + (people ? ' (' + people + ' other' + (people > 1 ? 's' : '') + ')' : '') + ' will see a REC sign. Keep this tab open while recording; you can use other windows.';
        let folder = null;
        if (Meet.recorder.folder.supported()) {
            folder = await recordingFolder(intro);
            if (!folder) return;
        } else if (!(await Meet.ask({ title: 'Start recording?', body: intro + '\n\nThis browser cannot save into a folder of your choice, so a copy is downloaded (to your Downloads) as soon as you stop. For a folder of your own, record in Chrome or Edge.', ok: 'Start recording' }))) {
            return;
        }
        try {
            const quality = ($('mtRecQuality') || {}).value || localStorage.getItem('meet:quality') || '1080';
            try {
                localStorage.setItem('meet:quality', quality);
            } catch (e) { /* not kept */ }
            await Meet.recorder.start({ quality, folder });
            Meet.toast('success', 'Recording' + (folder ? ' into “' + folder.name + '”' : '') + '. Everyone sees the REC sign.');
            Meet.audio.playSfx('ding', 0.3);
        } catch (e) {
            Meet.toast('error', e.message, 'Recording did not start');
        }
        renderRecState();
    }
    async function recordStop() {
        const Rec = Meet.recorder;
        if (Rec.state !== 'recording' && Rec.state !== 'paused') return;
        if (!(await Meet.ask({ title: 'Stop the recording?', body: stoppingNote(Rec), ok: 'Stop recording', danger: true }))) return;
        await Rec.stop();
        renderRecState();
    }
    /** What happens at Stop: saved into the folder (keep the tab open meanwhile), or downloaded. */
    function stoppingNote(Rec) {
        const kind = /vp8/i.test((Rec.info && Rec.info.mime) || '') ? 'WebM' : 'MP4'; // Firefox's VP8 stays a WebM (meet-recorder.js)
        return Rec.info && Rec.info.folder
            ? 'The finished ' + kind + ' is saved in your folder “' + Rec.info.folder.name + '”. Keep this tab open until it says Saved (a long recording takes a minute or two).'
            : 'The finished ' + kind + ' is downloaded to this computer.';
    }
    /** The bar's Record button: starts a recording; while one runs it asks Pause (Resume) or Stop, never stopping at once. */
    function recordToggle() {
        const Rec = Meet.recorder;
        if (Rec.state === 'recording' || Rec.state === 'paused') recordMenu();
        else recordStart();
    }
    async function recordMenu() {
        const Rec = Meet.recorder;
        const paused = Rec.state === 'paused';
        const pick = await Meet.ask({
            title: paused ? 'The recording is paused' : 'Pause or stop the recording?',
            body: (paused ? 'Resume to carry on in the same video, or stop to save it.' : 'Pause to leave a part out: when you resume, it carries on in the same video. Stop to save the video.')
                + '\n\nWhen you stop: ' + stoppingNote(Rec).replace(/^The/, 'the'),
            cancel: paused ? 'Stay paused' : 'Keep recording',
            choices: [
                { value: 'stop', label: 'Stop and save', cls: 'btn-outline-danger' },
                { value: 'pause', label: paused ? 'Resume' : 'Pause', cls: 'btn-primary' },
            ],
        });
        if (pick === 'pause') {
            // the state may have changed while the window was open (the Studio's buttons)
            if (Rec.state === (paused ? 'paused' : 'recording')) Rec.pause();
            if (Rec.state === 'paused') Meet.toast('info', 'Recording paused. Press the button again to resume or stop.');
            renderRecState();
        } else if (pick === 'stop' && (Rec.state === 'recording' || Rec.state === 'paused')) {
            await Rec.stop();
            renderRecState();
        }
    }
    function renderRecState() {
        const el = $('mtRecState');
        if (!el) return;
        const Rec = Meet.recorder;
        const st = Rec.state;
        const into = (st === 'recording' || st === 'paused') && Rec.info && Rec.info.folder ? '<div class="small text-secondary mt-1"><i class="bx bx-folder"></i> Saving into “' + esc(Rec.info.folder.name) + '”</div>' : '';
        el.innerHTML = (st === 'recording' ? '<span class="mt-recdot"></span> Recording <b id="mtRecElapsed">' + Meet.fmt(Rec.elapsed()) + '</b> <small class="text-secondary" id="mtRecFps"></small>' + (Rec.inMemory ? ' <span class="badge bg-warning text-dark">in memory</span>' : '')
            : st === 'paused' ? '<i class="bx bx-pause-circle"></i> Paused at <b id="mtRecElapsed">' + Meet.fmt(Rec.elapsed()) + '</b>'
                : st === 'starting' || st === 'stopping' ? '<i class="bx bx-loader-alt bx-spin"></i> ' + (st === 'starting' ? 'Starting…' : 'Stopping…')
                    : '<i class="bx bx-radio-circle"></i> Not recording') + into;
        qsa('[data-rec]').forEach((b) => {
            const a = b.dataset.rec;
            b.disabled = a === 'start' ? st !== 'idle' : st !== 'recording' && st !== 'paused';
            if (a === 'pause') b.innerHTML = st === 'paused' ? '<i class="bx bx-play"></i> Resume' : '<i class="bx bx-pause"></i> Pause';
        });
    }
    Meet.on('rec-state', () => {
        renderRecState();
        refreshLocalButtons();
    });
    /**
     * For a recording that is not in a folder yet: Save to folder (Chrome,
     * Edge) / Download / Discard. One whose file is in the folder but not
     * finished (the tab closed while it was saved): Finish saving / Not on
     * this list (the file stays).
     */
    function leftoverButtons(info) {
        const id = info.id;
        const btn = (a, cls, icon, label) => '<button class="btn btn-sm ' + cls + '" type="button" data-leftover="' + a + '" data-id="' + id + '">' + (icon ? '<i class="bx ' + icon + '"></i> ' : '') + esc(label) + '</button>';
        if (info.offloaded) return '<div class="d-flex flex-wrap gap-1 mt-2">' + btn('save', 'btn-primary', 'bx-folder', 'Finish saving') + btn('forget', 'btn-outline-light', '', 'Not on this list') + '</div>';
        return '<div class="d-flex flex-wrap gap-1 mt-2">'
            + (Meet.recorder.folder.supported() ? btn('save', 'btn-primary', 'bx-folder', 'Save to folder') : '')
            + btn('download', 'btn-outline-light', 'bx-download', info.downloaded ? 'Download again' : 'Download')
            + btn('discard', 'btn-outline-danger', '', info.downloaded ? 'Remove from this browser' : 'Discard')
            + '</div>';
    }
    /** Where a recording is: its folder and file, the file made while recording, downloaded, or only in the browser. */
    function whereSaved(info) {
        const F = info.folder;
        if (F && F.saved) return 'Saved in your folder “' + F.name + '” as “' + F.file + '”';
        if (info.offloaded && F) return 'Recorded into your folder “' + F.name + '”, not finished';
        if (info.downloaded) return 'Downloaded (see your Downloads); a copy is kept in this browser';
        return 'Kept in this browser only, not in a folder';
    }
    /**
     * A recording's state after Stop: saving the MP4 % → copying % → saved in
     * the folder (or downloaded), or kept in the browser with the reason
     * (with Save to folder, Download, Discard where the list below is not
     * shown: the end screen).
     */
    function recProgressHtml(phase, p, info, withButtons) {
        const pct = Math.round(p * 100);
        if (phase === 'saved') {
            return '<div class="alert alert-success py-2 small mb-0"><i class="bx bx-check-circle"></i> <strong>Saved.</strong> ' + esc(whereSaved(info)) + '.</div>';
        }
        if (phase === 'downloaded' || phase === 'kept') {
            // in Studio > Record the list below shows it, with its buttons
            if (!withButtons) return '';
            const F = info.folder;
            return phase === 'kept' && F
                ? '<div class="alert alert-danger py-2 small mb-0"><i class="bx bx-error"></i> <strong>Not saved in your folder “' + esc(F.name) + '”.</strong> ' + esc(F.error || '') + ' The recording is safe in this browser: save it to a folder or download it.' + leftoverButtons(info) + '</div>'
                : '<div class="alert alert-secondary py-2 small mb-0"><i class="bx bx-download"></i> <strong>' + esc(whereSaved(info)) + '.</strong>' + leftoverButtons(info) + '</div>';
        }
        if (phase === 'folder' && p >= 1) return '';
        return '<div class="small">' + esc(Meet.recorder.label(phase)) + '… ' + pct + '%</div><div class="progress mt-1" style="height:6px"><div class="progress-bar" style="width:' + pct + '%"></div></div>';
    }
    const KEEP_TAB_OPEN = 'Keep this tab open while the recording is saved on this computer.';
    Meet.on('rec-progress', ({ phase, p, info }) => {
        const html = recProgressHtml(phase, p, info, false);
        const box = $('mtRecProgress');
        if (box && (html || phase !== 'folder')) box.innerHTML = html;
        const end = $('mtEndSaving');
        if (end && (html || phase !== 'folder')) {
            end.innerHTML = recProgressHtml(phase, p, info, true);
            show(end, !!end.innerHTML);
        }
        const settled = phase === 'saved' || phase === 'downloaded' || phase === 'kept';
        if (settled) {
            const endText = $('mtEndText');
            if (endText && !Meet.recorder.saving) endText.textContent = endText.textContent.replace(KEEP_TAB_OPEN, '').trim();
            renderLeftovers();
        }
        if (phase === 'saved') Meet.toast('success', 'The recording is saved in your folder “' + info.folder.name + '” as “' + info.folder.file + '”.', 'Saved');
        if (phase === 'kept' && info.folder) Meet.toast('error', (info.folder.error ? info.folder.error.replace(/\.?$/, '. ') : '') + 'It is kept in this browser: save it to a folder or download it from Studio > Record.', 'Not saved in your folder');
    });

    let leftovers = [];
    async function checkLeftovers() {
        leftovers = await Meet.recorder.leftovers();
        renderLeftovers();
        if (leftovers.some((l) => !l.info.downloaded)) Meet.toast('warning', 'A recording from an earlier meeting is not saved in a folder yet. Open Studio > Record to save it to a folder, download or discard it.', 'Not saved yet');
    }
    function renderLeftovers() {
        const box = $('mtLeftovers');
        if (!box) return;
        Meet.recorder.leftovers().then((list) => {
            leftovers = list;
            box.innerHTML = (list.length ? '<div class="small text-secondary">Not saved in a folder yet:</div>' : '')
                + list.map((l) => '<div class="mt-leftover"><div><strong>' + esc(l.info.title) + '</strong><small>' + (l.bytes ? Studio.bytes(l.bytes) : '') + (l.info.durationMs ? ' · ' + Meet.fmt(l.info.durationMs / 1000) : '')
                    + (l.inMemory ? ' · only in this tab’s memory: download it before closing the tab' : '') + '</small>'
                    + '<small class="' + (l.info.downloaded ? 'text-secondary' : 'text-warning') + '"><i class="bx ' + (l.info.downloaded ? 'bx-download' : 'bx-error') + '"></i> ' + esc(whereSaved(l.info)) + '</small>'
                    + (l.info.folder && l.info.folder.error ? '<small class="text-danger">' + esc(l.info.folder.error) + '</small>' : '') + '</div>'
                    + leftoverButtons(l.info) + '</div>').join('');
        }).catch(() => null);
    }
    async function leftoverAction(a, id) {
        let l = leftovers.find((x) => x.info.id === id);
        if (!l) l = (await Meet.recorder.leftovers()).find((x) => x.info.id === id);
        if (!l) return;
        if (a === 'save') {
            // its progress and the result show in Studio > Record and on the end screen
            try {
                await Meet.recorder.saveToFolder(l.info);
            } catch (e) {
                Meet.toast('error', e.message, 'Not saved in a folder');
            }
            renderLeftovers();
        } else if (a === 'forget') {
            if (!(await Meet.ask({ title: 'Take it off this list?', body: 'What was recorded stays in your folder “' + l.info.folder.name + '”' + (l.info.folder.raw ? ' as “' + l.info.folder.raw + '”' : '') + '; it just stops showing here.', ok: 'Take it off the list' }))) return;
            await Meet.recorder.forget(l.info);
            renderLeftovers();
        } else if (a === 'download') {
            try {
                await Meet.recorder.download(l.info);
            } catch (e) {
                Meet.toast('error', e.message, 'Not downloaded');
            }
            renderLeftovers();
        } else if (a === 'discard') {
            const body = l.info.downloaded
                ? 'It is deleted from this browser. Check that the downloaded copy is in your Downloads first: this cannot be undone.'
                : 'It is not saved anywhere else, so it is deleted for good. This cannot be undone.';
            if (!(await Meet.ask({ title: l.info.downloaded ? 'Remove it from this browser?' : 'Discard this recording?', body, ok: l.info.downloaded ? 'Remove' : 'Discard', danger: true }))) return;
            await Meet.recorder.discard(l.info);
            const end = $('mtEndSaving');
            if (end && end.querySelector('[data-leftover][data-id="' + id + '"]')) end.innerHTML = '<div class="small text-secondary">' + (l.info.downloaded ? 'Removed from this browser.' : 'The recording was discarded.') + '</div>';
            renderLeftovers();
        }
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    // Opened inside Messenger / Facebook / Instagram...: those built-in browsers usually refuse the camera and mic
    function inAppNote() {
        const link = C.joinUrl || location.origin + location.pathname;
        const chrome = 'intent://' + location.host + location.pathname + '#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=' + encodeURIComponent(link) + ';end';
        const box = document.createElement('div');
        box.className = 'mt-inapp';
        box.innerHTML = '<div class="mt-inapp-title"><i class="bx bx-error-circle"></i> Open this in ' + (Meet.ios ? 'Safari' : 'Chrome') + ' to use your camera and mic</div>'
            + '<p>You opened the link inside an app (like Messenger or Facebook). Its built-in browser blocks the camera and microphone.</p>'
            + (Meet.android
                ? '<a class="btn btn-light btn-sm" href="' + esc(chrome) + '"><i class="bx bxl-chrome me-1"></i>Open in Chrome</a> '
                : '<p class="mb-2"><b>Tap ••• (or the share icon) at the top or bottom → "Open in Safari" / "Open in browser".</b></p>')
            + '<button type="button" class="btn btn-outline-light btn-sm" id="mtCopyJoin"><i class="bx bx-copy me-1"></i>Copy the link</button>';
        const form = qs('.mt-pre-form');
        form.insertBefore(box, form.firstChild);
        $('mtCopyJoin').onclick = () => (navigator.clipboard ? navigator.clipboard.writeText(link) : Promise.reject())
            .then(() => Meet.toast('success', 'Link copied. Paste it in ' + (Meet.ios ? 'Safari' : 'Chrome') + '.'))
            .catch(() => Meet.ask({ title: 'Copy this link', body: 'Copy it and open it in your browser.', input: { value: link, readonly: true }, ok: 'Done', cancel: false }));
    }
    if (Meet.inApp) inAppNote();

    // phones start the sound only after a tap: the first tap anywhere wakes it (and any voice already waiting)
    const wake = () => {
        try {
            Meet.audio.resume();
        } catch (e) { /* no sound engine */ }
        Meet.rtc.peers.forEach((p) => p.audio && p.audio.paused && p.audio.play().catch(() => null));
    };
    document.addEventListener('touchend', wake, { passive: true });
    document.addEventListener('click', wake);

    if (!Meet.canCall && Meet.audienceFirst) {
        // a webinar's audience only watches and chats: that works without video calls (meet-webinar.js says so)
        try {
            Meet.audio.init();
        } catch (e) { /* no sound engine: the video still plays */ }
    } else if (!Meet.canCall) {
        $('mtPreNote').innerHTML = '<div class="text-warning"><i class="bx bx-error"></i> ' + (Meet.inApp
            ? 'This app\'s built-in browser cannot join video meetings. Open the link in ' + (Meet.ios ? 'Safari' : 'Chrome') + ' (see above).'
            : 'This browser cannot join video meetings. Use Chrome, Edge, Firefox or Safari (up to date).') + '</div>';
        $('mtJoinBtn').disabled = true;
    } else {
        // a sound engine problem must never stop the camera and microphone from starting
        try {
            Meet.audio.init();
            Meet.audio.setHearEffects(M.prefs.hearFx !== false);
        } catch (e) {
            console.warn('Meet: the sound engine did not start', e);
        }
        if (!Meet.audienceFirst) startPreview(); // a webinar's audience joins with just a name (meet-webinar.js)
    }
    screen('mtPre');
})();
