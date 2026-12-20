/*
 * Meetly meeting room: which connection the room runs on, and the credits
 * it uses.
 *
 * The server decides (MeetRooms::balanceEngine): up to 10 people talk
 * browser to browser (meet-rtc.js, Meet.engines.p2p); when an 11th joins a
 * room whose host has credits, the room moves to LiveKit (meet-livekit.js,
 * Meet.engines.livekit); after 2 minutes back at 10 or fewer it moves back.
 * Every page follows on its next poll (Meet.room.engine), in place: no
 * reload, chat and the scene carry on, and a recording keeps
 * going (it records the stage and the sound mix, which the new connection
 * feeds again). The old engine stops first, then the new one starts with my
 * current mic, camera and screens; my meta says which one I am on (eng), so
 * pages on direct connections only connect to each other.
 *
 * Webinars stay browser to browser for the people on the stage (10 at most);
 * their audience is on the third engine, meet-watch.js (Meet.engines.watch),
 * which plays the broadcast instead of connecting to anyone. The server tells
 * each person which one they are on.
 *
 * If LiveKit cannot be loaded or reached, its card on the stage says so
 * (with Try again): the page never hangs half-way, and chat and the people
 * list keep working through the poll.
 *
 * Credits (rooms that may use them, hosts only, from the poll's "credits"):
 * a chip in the top bar with the credits left and, while they are being used,
 * about how many minutes that is at the room's size; a toast at 10 minutes left and
 * when they run out (the meeting then ends after 5 minutes unless more are
 * bought under Billing).
 *
 *   Meet.engine.name           'p2p' | 'livekit' | 'watch'
 *   Meet.engine.use(name)      switch now (the poll calls it)
 *   Meet.engine.loadLiveKit()  the LiveKit client (C.livekit.clientUrl), once
 *   events: 'engine' (name, before)
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const engines = Meet.engines || {};
    const E = Meet.engine = { name: null, busy: false };

    // ------------------------------------------------------------------
    // The LiveKit client, loaded when the room first needs it
    // ------------------------------------------------------------------

    let loading = null;
    E.loadLiveKit = function () {
        if (window.LivekitClient) return Promise.resolve(window.LivekitClient);
        if (!C.livekit || !C.livekit.clientUrl) return Promise.reject(new Error('This meeting can’t grow past ' + (C.freePeople || 10) + ' people.'));
        if (!loading) {
            loading = new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = C.livekit.clientUrl;
                s.async = true;
                s.onload = () => (window.LivekitClient ? resolve(window.LivekitClient) : reject(new Error('The video software for big meetings did not load.')));
                s.onerror = () => {
                    loading = null; // a later try loads it again
                    s.remove();
                    reject(new Error('The video software for big meetings did not load.'));
                };
                document.head.appendChild(s);
            });
        }
        return loading;
    };

    // ------------------------------------------------------------------
    // Switching
    // ------------------------------------------------------------------

    const nameOf = (name) => (engines[name] ? name : 'p2p');
    const pick = (name) => engines[nameOf(name)] || Meet.rtc;

    /** Before joining: the engine the page was served with (nothing connects until I am in). */
    E.name = nameOf(C.engine);
    Meet.rtc = pick(E.name);
    Meet.large = E.name === 'livekit';
    if (Meet.rtc && Meet.rtc.start) Meet.rtc.start();

    let wanted = null;
    E.use = async function (name, quiet) {
        name = nameOf(name);
        wanted = name;
        if (E.busy || name === E.name) return;
        E.busy = true;
        const before = E.name;
        const from = pick(before), to = pick(name);
        try {
            if (from && from.stop) await from.stop();
        } catch (e) {
            console.warn('Meet: the old connection did not close cleanly', e);
        }
        E.name = name;
        Meet.rtc = to;
        Meet.large = name === 'livekit';
        Meet.setMeta({ eng: name });
        try {
            if (to.start) to.start();
        } catch (e) {
            console.warn('Meet: the new connection did not start', e);
            Meet.toast('error', 'The video did not reconnect. Reload the page if you can’t see or hear the others.');
        }
        Meet.emit('engine', name, before);
        if (!quiet && entered() && name !== 'watch' && before !== 'watch') { // a webinar says so itself (meet-webinar)
            Meet.toast('info', name === 'livekit'
                ? 'More people joined, so Meetly moved this meeting to a stronger connection. The video may blink for a moment.'
                : 'The meeting got smaller, so Meetly moved it back to direct connections. The video may blink for a moment.');
        }
        E.busy = false;
        if (wanted && wanted !== E.name) E.use(wanted, quiet); // the room moved again meanwhile
    };
    const entered = () => document.body.classList.contains('mt-in-room');

    // joined: the room's engine now (it may have moved since the page loaded), and fresh TURN details for direct connections
    Meet.on('joined', (d) => {
        if (d.ice && engines.p2p) engines.p2p.setIce(d.ice);
        Meet.setMeta({ eng: E.name });
        const now = d.room && d.room.engine;
        if (now && nameOf(now) !== E.name) E.use(now, true);
    });
    // every poll: follow the server
    Meet.on('room', (room) => {
        if (room && room.engine && nameOf(room.engine) !== E.name) E.use(room.engine);
    });

    // ------------------------------------------------------------------
    // Credits (hosts of rooms that may use them)
    // ------------------------------------------------------------------

    let chip = null, credits = null, told = new Set();
    function renderCredits() {
        const bar = document.querySelector('.mt-top-right');
        if (!bar) return;
        if (!credits || !Meet.isHost()) {
            if (chip) chip.hidden = true;
            return;
        }
        if (!chip) {
            chip = document.createElement(C.creditsUrl ? 'a' : 'span');
            chip.className = 'mt-chip mt-credits';
            chip.id = 'mtCredits';
            if (C.creditsUrl) {
                chip.href = C.creditsUrl;
                chip.target = '_blank';
                chip.rel = 'noopener';
            }
            bar.insertBefore(chip, bar.firstChild);
        }
        const left = Number(credits.left || 0);
        const label = (left % 1 ? left.toFixed(1) : String(left)) + ' credit' + (left === 1 ? '' : 's');
        let text = label + ' left', title = Meet.webinar ? 'Credits pay for the audience of a webinar with more than ' + (C.freePeople || 10) + ' people: 1 credit for every ' + (C.webinar.viewersPerCredit || 10) + ' viewers an hour.'
            : 'Credits pay for meetings with more than ' + (C.freePeople || 10) + ' people.';
        if (credits.grace) {
            const secs = credits.graceEndsAt ? Math.max(0, Math.round((credits.graceEndsAt - Meet.now()) / 1000)) : 0;
            text = 'Out of credits · ends in ' + Meet.fmt(secs);
            title = 'Buy credits to keep this ' + (Meet.webinar ? 'webinar' : 'meeting') + ' going.';
        } else if (credits.large && credits.runwayMinutes !== null && credits.runwayMinutes !== undefined) {
            text = label + ' · about ' + duration(credits.runwayMinutes);
            title = 'About ' + duration(credits.runwayMinutes) + ' left with ' + credits.people + ' people here.';
        }
        chip.innerHTML = '<i class="bx bx-coin-stack"></i> <span></span>';
        chip.querySelector('span').textContent = text;
        chip.title = title + (C.creditsUrl ? ' Click to buy more.' : '');
        chip.classList.toggle('mt-credits-low', !!credits.warn && !credits.grace);
        chip.classList.toggle('mt-credits-out', !!credits.grace);
        chip.hidden = false;
    }
    function duration(minutes) {
        minutes = Math.max(0, Math.floor(minutes || 0));
        if (minutes < 60) return minutes + ' minute' + (minutes === 1 ? '' : 's');
        const h = Math.floor(minutes / 60), m = minutes % 60;
        return h + ' hour' + (h === 1 ? '' : 's') + (m ? ' ' + m + ' min' : '');
    }
    Meet.on('limit', (limit, c) => {
        const was = credits;
        credits = c || null;
        if (credits && Meet.isHost()) {
            if (credits.warn && !credits.grace && !told.has('low')) {
                told.add('low');
                Meet.toast('warning', 'About ' + duration(credits.runwayMinutes) + ' of credits left at this size. Buy more under Billing to keep going.', 'Credits running low');
            }
            if (credits.grace && !told.has('out')) {
                told.add('out');
                Meet.toast('error', 'Your credits have run out. The ' + (Meet.webinar ? 'webinar' : 'meeting') + ' ends in 5 minutes unless you buy more under Billing.', 'Out of credits');
            }
            if (was && was.grace && !credits.grace) {
                told.delete('out');
                told.delete('low');
                Meet.toast('success', 'Credits added: the ' + (Meet.webinar ? 'webinar' : 'meeting') + ' goes on.');
            }
        }
        renderCredits();
    });
    Meet.on('role', renderCredits);
    setInterval(() => credits && credits.grace && renderCredits(), 1000);

    // TURN details expire: fresh ones for direct connections now and then (meet-ui asks; LiveKit brings its own)
    Meet.on('ice', (ice) => engines.p2p && engines.p2p.setIce(ice));
})();
