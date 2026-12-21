/*
 * Meetly meeting room: how I am connected, and (for hosts) the time the
 * room uses up.
 *
 * Up to 10 people talk browser to browser (meet-rtc.js, Meet.engines.p2p). A
 * webinar's audience is connected to nobody: it plays the broadcast
 * (meet-watch.js, Meet.engines.watch). The server tells each person which one
 * they are on; when a guest comes up to the stage or steps down, the page
 * follows on its next poll (Meet.room.engine), in place: no reload, chat and
 * the scene carry on. The old engine stops first, then the new one starts
 * with my current mic, camera and screens; my meta says which one I am on
 * (eng), so pages on direct connections only connect to each other.
 *
 * Time (hosts only, from the poll's "meter"): a chip in the top bar with
 *   webinar time   in a webinar that may hold more people than the owner's
 *                  plan: the time left, a toast at 10 minutes left and when it
 *                  runs out (the webinar then ends after 5 minutes unless
 *                  more is bought under Billing)
 *   free minutes   on a plan with a monthly limit, once an hour or less is
 *                  left; a meeting that is going on when they run out can
 *                  finish
 *
 *   Meet.engine.name           'p2p' | 'watch'
 *   Meet.engine.use(name)      switch now (the poll calls it)
 *   Meet.minutesUsedUp()       did the month's free minutes run out while I was here
 *   events: 'engine' (name, before)
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const engines = Meet.engines || {};
    const E = Meet.engine = { name: null, busy: false };

    // ------------------------------------------------------------------
    // Switching
    // ------------------------------------------------------------------

    const nameOf = (name) => (engines[name] ? name : 'p2p');
    const pick = (name) => engines[nameOf(name)] || Meet.rtc;

    /** Before joining: the engine the page was served with (nothing connects until I am in). */
    E.name = nameOf(C.engine);
    Meet.rtc = pick(E.name);
    if (Meet.rtc && Meet.rtc.start) Meet.rtc.start();

    let wanted = null;
    E.use = async function (name) {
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
        Meet.setMeta({ eng: name });
        try {
            if (to.start) to.start();
        } catch (e) {
            console.warn('Meet: the new connection did not start', e);
            Meet.toast('error', 'The video did not reconnect. Reload the page if you can’t see or hear the others.');
        }
        Meet.emit('engine', name, before);
        E.busy = false;
        if (wanted && wanted !== E.name) E.use(wanted); // moved again meanwhile
    };

    // joined: my engine now (it may have changed since the page loaded), and fresh TURN details for direct connections
    Meet.on('joined', (d) => {
        if (d.ice && engines.p2p) engines.p2p.setIce(d.ice);
        Meet.setMeta({ eng: E.name });
        const now = d.room && d.room.engine;
        if (now && nameOf(now) !== E.name) E.use(now);
    });
    // every poll: follow the server
    Meet.on('room', (room) => {
        if (room && room.engine && nameOf(room.engine) !== E.name) E.use(room.engine);
    });
    // TURN details expire: fresh ones for direct connections now and then (meet-ui asks)
    Meet.on('ice', (ice) => engines.p2p && engines.p2p.setIce(ice));

    // ------------------------------------------------------------------
    // Webinar time and free minutes (hosts)
    // ------------------------------------------------------------------

    const LOW = 10;           // minutes of webinar time left: say so
    const SHOW_MINUTES = 60;  // free minutes left: show them from here on
    const LOW_MINUTES = 15;

    let chip = null, meter = null, ending = null;
    const told = new Set();
    const once = (key, fn) => {
        if (told.has(key)) return;
        told.add(key);
        fn();
    };

    function duration(minutes) {
        minutes = Math.max(0, Math.floor(minutes || 0));
        if (minutes < 60) return minutes + ' minute' + (minutes === 1 ? '' : 's');
        const h = Math.floor(minutes / 60), m = minutes % 60;
        return h + ' hour' + (h === 1 ? '' : 's') + (m ? ' ' + m + ' min' : '');
    }

    /** What the chip says: {text, title, tone: ''|'low'|'out', url} or null. */
    function chipFor() {
        const w = meter && meter.webinar, f = meter && meter.minutes;
        if (w) {
            const what = 'Webinar time is used while you are on air with more than ' + w.size + ' people in. Practising off air is free.';
            if (ending) return { text: 'Webinar time used up · ends in ' + Meet.fmt(Math.max(0, Math.round((ending - Meet.now()) / 1000))), title: 'Buy webinar time to keep this webinar going.', tone: 'out', url: C.webinarTimeUrl };
            return {
                text: w.left ? duration(w.left) + ' of webinar time' : 'No webinar time',
                title: w.left ? what : what + ' Until you buy some, this webinar holds ' + w.size + ' people.',
                tone: w.left <= LOW ? 'low' : '',
                url: C.webinarTimeUrl,
            };
        }
        if (f && f.left <= SHOW_MINUTES) {
            return {
                text: f.left ? duration(f.left) + ' free this month' : 'Free minutes used up',
                title: f.left ? 'Your free meeting time left this month. It starts again on ' + f.renews + '.' : 'This meeting can go on until you end it. Your free minutes start again on ' + f.renews + '.',
                tone: f.left <= LOW_MINUTES ? 'low' : '',
                url: C.upgradeUrl,
            };
        }
        return null;
    }

    function render() {
        const bar = document.querySelector('.mt-top-right');
        if (!bar) return;
        const now = Meet.isHost() ? chipFor() : null;
        if (!now) {
            if (chip) chip.hidden = true;
            return;
        }
        if (!chip) {
            chip = document.createElement(now.url ? 'a' : 'span'); // a co-host has no address: only the owner can buy
            chip.className = 'mt-chip mt-timeleft';
            chip.id = 'mtTimeLeft';
            if (now.url) {
                chip.target = '_blank';
                chip.rel = 'noopener';
            }
            chip.innerHTML = '<i class="bx bx-time-five"></i> <span></span>';
            bar.insertBefore(chip, bar.firstChild);
        }
        if (now.url) chip.href = now.url;
        chip.querySelector('span').textContent = now.text;
        chip.title = now.title;
        chip.classList.toggle('is-low', now.tone === 'low');
        chip.classList.toggle('is-out', now.tone === 'out');
        chip.hidden = false;
    }

    function tell() {
        const w = meter && meter.webinar, f = meter && meter.minutes;
        if (w && w.spending && w.left > 0 && w.left <= LOW) {
            once('low', () => Meet.toast('warning', 'About ' + duration(w.left) + ' of webinar time left. Buy more under Billing to keep going.', 'Webinar time running low'));
        }
        if (ending) {
            once('out', () => Meet.toast('error', 'Your webinar time is used up. The webinar ends in 5 minutes unless you buy more under Billing.', 'Webinar time used up'));
        } else if (w && w.left > 0 && told.has('out')) {
            told.delete('out');
            told.delete('low');
            Meet.toast('success', 'Webinar time added: the webinar goes on.');
        }
        if (f && f.left > 0 && f.left <= LOW_MINUTES) {
            once('minutes-low', () => Meet.toast('info', 'About ' + duration(f.left) + ' of free meeting time left this month. If it runs out, this meeting can still finish.', 'Free minutes running low'));
        }
        if (f && f.left === 0) {
            once('minutes-out', () => Meet.toast('warning', 'Your free meeting time for this month is used up. You can finish this meeting; the next one needs Starter, or waits until ' + f.renews + '.', 'Free minutes used up'));
        }
    }
    Meet.minutesUsedUp = () => !!(meter && meter.minutes && meter.minutes.left === 0);

    Meet.on('limit', (limit, m) => {
        meter = m || null;
        ending = limit && limit.reason === 'webinarTime' ? limit.endsAt : null;
        if (Meet.isHost()) tell();
        render();
    });
    Meet.on('role', render);
    setInterval(() => ending && render(), 1000);
})();
