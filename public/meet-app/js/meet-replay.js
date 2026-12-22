/*
 * Meetly meeting room: a pre-recorded webinar, on the pages of the people on the stage (the owner, co-hosts).
 *
 * Its audience watches the owner's library video by itself, at the set time (meet-watch.js Replay; the server
 * writes what they read: App\Services\Meet\RecordedWebinars). Nobody has to be here, and nothing is sent from
 * here: the owner's page only follows along, with the chat and the people.
 *
 *   - the bar over the stage says when the video plays, how far it is and how many watch (Meet.replay.panel,
 *     drawn by meet-cast.js)
 *   - the owner's page puts the video on the stage while it plays, in step with the audience (a scene media
 *     item: the stage draws it, so Record and Go live take it in too). "Hide from stage" takes it off for
 *     this run; the Studio's own media list can too
 *   - nobody raises a hand: there is no stage to come up to
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const rec = C.webinar && C.webinar.recorded;
    if (!rec) return;

    document.body.classList.add('mt-recorded');

    /** The media item's id in the scene: one per room, so every tab of the owner keeps the same one. */
    const ID = 'recorded-video';
    const mine = !!(C.ticket && rec.url);
    let hidden = false, placed = false, layoutBefore = null;

    /** soon | live | ended, by the clock. */
    function state() {
        const t = (Meet.now() - rec.startAt) / 1000;
        return t < 0 ? 'soon' : t >= rec.duration ? 'ended' : 'live';
    }
    const place = (u) => {
        try {
            return new URL(u, location.href).pathname;
        } catch (e) {
            return String(u || '');
        }
    };
    const item = () => ((S.scene && S.scene.media) || []).find((m) => m && m.id === ID) || null;

    // ------------------------------------------------------------------
    // The owner's stage: the video, in step with the audience
    // ------------------------------------------------------------------

    function show() {
        Meet.editScene((sc) => {
            const startedAt = (rec.startAt - Meet.epochMs) / 1000;
            const others = (sc.media || []).filter((m) => m && m.id !== ID);
            sc.media = others.concat([{ id: ID, kind: 'video', url: rec.url, name: rec.name || 'The webinar’s video', startedAt, volume: 1, loop: false, onStage: true, mid: rec.mediaId }]);
            if (sc.layout === 'auto' || sc.layout === 'grid') {
                layoutBefore = sc.layout;
                sc.layout = 'screen';
            }
        });
        placed = true;
    }
    function takeOff() {
        Meet.editScene((sc) => {
            sc.media = (sc.media || []).filter((m) => m && m.id !== ID);
            if (layoutBefore && sc.layout === 'screen' && !sc.media.length) sc.layout = layoutBefore;
        });
        placed = false;
        layoutBefore = null;
    }

    function tick() {
        if (!mine || Meet.me.status !== 'in' || !Meet.isHost() || !S.scene || !Meet.epochMs || (Meet.watch && Meet.watch.active)) return;
        const on = item();
        if (state() !== 'live') {
            if (on) takeOff();
            return;
        }
        // it was on the stage and someone took it off there (the Studio's media list): it stays off
        if (placed && !on) {
            hidden = true;
            placed = false;
        }
        if (hidden) {
            if (on) takeOff();
            return;
        }
        const startedAt = (rec.startAt - Meet.epochMs) / 1000;
        if (!on || Math.abs((on.startedAt || 0) - startedAt) > 0.5 || place(on.url) !== place(rec.url)) {
            show(); // its place in time moves with the stage clock (everyone left and came back), and its address
        } else {
            placed = true;
        }
    }
    setInterval(tick, 2000);
    Meet.on('joined', () => setTimeout(tick, 1500));
    Meet.on('epoch', () => setTimeout(tick, 0));

    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-replay]');
        if (!b) return;
        hidden = b.dataset.replay === 'hide';
        tick(); // the bar is drawn again within a second
    });

    // ------------------------------------------------------------------
    // The bar over the stage (meet-cast.js draws it)
    // ------------------------------------------------------------------

    const at = (ms) => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    Meet.replay = {
        state,
        /** n: how many watch; people(n): "1 person" | "5 people". */
        panel(n, people) {
            const st = state();
            if (st === 'live') {
                if (Meet.cast) Meet.cast.startedAt = rec.startAt; // the bar's clock: how far the video is
                const button = mine && Meet.isHost()
                    ? (hidden || !item()
                        ? '<button type="button" class="btn btn-sm btn-outline-light" data-replay="show"><i class="bx bx-show"></i> Show on stage</button>'
                        : '<button type="button" class="btn btn-sm btn-outline-light" data-replay="hide" title="Only for the people on the stage: the audience goes on watching"><i class="bx bx-hide"></i> Hide from stage</button>')
                    : '';
                return '<span class="mt-air"><i class="bx bx-broadcast"></i> ON AIR <b data-cast-clock></b></span><span class="mt-cast-text">of ' + Meet.fmt(rec.duration) + ' · pre-recorded video · ' + people(n) + ' watching</span>' + button;
            }
            if (st === 'ended') return '<span class="mt-cast-text"><b>The video has ended.</b> Thanks to everyone who watched.</span>';
            const left = (rec.startAt - Meet.now()) / 1000;
            const day = new Date(rec.startAt), today = day.toDateString() === new Date().toDateString();
            const when = today ? 'at ' + at(rec.startAt) : day.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }) + ', ' + at(rec.startAt);
            return '<span class="mt-cast-text"><b>Pre-recorded video.</b> It plays by itself ' + when + (left < 86400 ? ' (in ' + Meet.fmt(left) + ')' : '')
                + ', for everyone at the same moment. ' + (n ? people(n) + (n === 1 ? ' is' : ' are') + ' waiting.' : 'Nobody is waiting yet.') + '</span>';
        },
    };
})();
