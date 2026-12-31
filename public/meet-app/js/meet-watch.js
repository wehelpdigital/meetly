/*
 * Meetly meeting room: watching a webinar (its audience: guests who are not
 * on the stage).
 *
 * The other engine next to meet-rtc (Meet.engines.watch;
 * meet-engine.js starts and stops it as the server says). Nobody is connected
 * to anybody: the page plays the broadcast the owner's page puts into the
 * storage (meet-cast.js), some seconds behind. feed.json, read about every
 * 2 seconds, names the newest pieces and brings the chat, who is on the stage
 * and the line for it; the server is asked only every half minute (presence,
 * webinar time), or at once when the feed says there is news for me.
 *
 * The pieces go into the <video> through MediaSource; an iPhone, which has
 * none, plays the same pieces as HLS (list.m3u8). localStorage meet:hls = 1
 * forces that where the browser can do both.
 *
 * A pre-recorded webinar has no pieces: its feed (written by the server,
 * RecordedWebinars) names the video file itself, which plays from the storage
 * at the moment the clock says, the same for everyone (Replay). The product
 * and the comment the hosts put on the screen come in its feed too (onscreen),
 * and are drawn here over the video, as the stage draws them (Over), with the
 * product clickable; so are its auto-pilot's moments (cues, meet-autopilot.js),
 * by the video's own time.
 *
 *   Meet.watch.active        am I watching now
 *   Meet.watch.picture()     a canvas of what I watch now (its video and what is drawn over it), or null
 *   Meet.watch.media()       {video, over}: the video and the canvas drawn over it, for the mini window (meet-pip)
 *                            (also on an iPhone's playlist: the phone's own screenshot does it there)
 *   Meet.playOut(done)       (meet-core) the webinar ended at the server: true = wait, done() comes
 *                            once the rest has been seen
 *   my reactions             float over my video at once, and go to the stage a few at a time
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const $ = (id) => document.getElementById(id);
    const V = Meet.watch = { active: false, feed: null, over: false };
    if (!C.webinar) return;

    const rand = (a, b) => a + Math.random() * (b - a);

    // ------------------------------------------------------------------
    // What is on the page: the video, a screen over it, the sound and full-screen buttons
    // ------------------------------------------------------------------

    let ui = null, video = null;
    function build() {
        if (ui) return;
        ui = document.createElement('div');
        ui.className = 'mt-watch';
        ui.id = 'mtWatch';
        ui.hidden = true;
        ui.innerHTML = '<canvas class="mt-watch-still" aria-hidden="true"></canvas>'
            + '<video playsinline webkit-playsinline disablepictureinpicture aria-label="The webinar"></video>'
            + '<div class="mt-watch-floats" aria-hidden="true"></div>'
            + '<div class="mt-watch-screen" role="status"><i class="bx"></i><strong></strong><span></span></div>'
            + '<button type="button" class="btn btn-primary mt-watch-sound" hidden><i class="bx bx-volume-full"></i><b>Tap to turn on sound</b></button>'
            + '<div class="mt-watch-bar"><button type="button" class="mt-round" data-watch="mute" aria-label="Sound on or off"><i class="bx bx-volume-full"></i></button>'
            + (Meet.ios ? '' : '<input type="range" min="0" max="100" step="5" data-watch="volume" aria-label="Volume">')
            + '<span class="mt-watch-live" hidden><i></i>LIVE</span><button type="button" class="mt-round" data-watch="full" aria-label="Full screen" title="Full screen"><i class="bx bx-fullscreen"></i></button></div>';
        $('mtStageBox').appendChild(ui);
        video = ui.querySelector('video');
        video.volume = savedVolume();
        const slider = ui.querySelector('[data-watch="volume"]');
        if (slider) {
            slider.value = Math.round(video.volume * 100);
            slider.oninput = () => {
                video.volume = slider.value / 100;
                video.muted = video.volume === 0;
                hushed = false;
                try {
                    localStorage.setItem('meet:watchvol', String(video.volume));
                } catch (e) { /* not kept */ }
                sound();
            };
        }
        ui.querySelector('[data-watch="mute"]').onclick = () => {
            video.muted = !video.muted;
            if (!video.muted && video.volume === 0) video.volume = 1;
            if (slider) slider.value = Math.round(video.volume * 100);
            hushed = false;
            play();
            sound();
        };
        ui.querySelector('[data-watch="full"]').onclick = full;
        ui.querySelector('.mt-watch-sound').onclick = () => {
            hushed = false;
            video.muted = false;
            play();
            sound();
        };
        video.onvolumechange = sound;
    }
    function savedVolume() {
        try {
            const v = parseFloat(localStorage.getItem('meet:watchvol'));
            return v >= 0 && v <= 1 ? v : 1;
        } catch (e) {
            return 1;
        }
    }

    /** hushed: the browser plays it only without sound until a tap; blocked: not at all until a tap. */
    let hushed = false, blocked = false;
    function sound() {
        const off = video.muted || video.volume === 0;
        const b = ui.querySelector('[data-watch="mute"]');
        b.title = off ? 'Turn the sound on' : 'Mute';
        b.firstChild.className = 'bx ' + (off ? 'bx-volume-mute' : video.volume < 0.5 ? 'bx-volume-low' : 'bx-volume-full');
        const tap = ui.querySelector('.mt-watch-sound');
        tap.hidden = !(hushed || blocked);
        tap.querySelector('b').textContent = blocked ? 'Tap to go on watching' : 'Tap to turn on sound';
    }
    function play() {
        if (!player) return;
        const p = video.play();
        if (!p) return;
        p.then(() => {
            blocked = false;
            sound();
        }, (e) => {
            if (e.name !== 'NotAllowedError') return; // a new piece of the story: the next try
            if (!video.muted) {
                hushed = video.muted = true;
                play();
            } else {
                blocked = true;
            }
            sound();
        });
    }
    function full() {
        const box = $('mtStageBox');
        if (document.fullscreenElement) document.exitFullscreen();
        else if (box.requestFullscreen) box.requestFullscreen().catch(() => null);
        else if (video.webkitEnterFullscreen) video.webkitEnterFullscreen();
    }

    // pressing Join is the tap that lets this very element play with sound later (iPhones ask for one per element)
    if (Meet.audienceFirst) {
        $('mtJoinForm').addEventListener('submit', () => {
            build();
            video.load();
            video.play().catch(() => null);
        });
    }

    // ------------------------------------------------------------------
    // The players
    // ------------------------------------------------------------------

    /** Seconds of video that should always be waiting, at least; each hiccup asks for more. */
    const RESERVE = 2.2;

    /** MediaSource: pieces are fetched one after the other and appended. */
    class Pieces {
        constructor(take) {
            this.no = take.no;
            this.urls = new Map();
            this.todo = [];
            this.want = null;   // the next piece to fetch
            this.last = -1;     // the newest there is
            this.reserve = RESERVE;
            this.lows = [];
            this.stalls = 0;
            this.ms = new MediaSource();
            this.src = URL.createObjectURL(this.ms);
            video.src = this.src;
            this.ms.addEventListener('sourceopen', () => this.begin(take), { once: true });
        }

        async begin(take) {
            try {
                this.sb = this.ms.addSourceBuffer(take.type);
                this.sb.addEventListener('updateend', () => this.append());
                this.todo.push(await get(take.init));
                this.append();
                this.ready = true;
                this.pull();
            } catch (e) {
                this.fail(e);
            }
        }

        fail(e) {
            if (this.gone) return;
            console.warn('Meet: the webinar could not be played this way', e);
            this.failed = true;
        }

        sync(take) {
            for (const [n, dur, url] of take.pieces) this.urls.set(n, url);
            this.last = take.pieces[take.pieces.length - 1][0];
            // begin two pieces back; a page that fell far behind (a slow connection, a phone that slept) jumps ahead
            if (this.want === null || this.last - this.want > 5) this.want = take.pieces[Math.max(0, take.pieces.length - 2)][0];
            for (const n of this.urls.keys()) if (n < this.last - 40) this.urls.delete(n);
            this.pull();
        }

        async pull() {
            if (this.pulling || !this.ready) return;
            this.pulling = true;
            for (let tries = 0; !this.gone && !this.failed && this.urls.has(this.want);) {
                const n = this.want;
                try {
                    const b = await get(this.urls.get(n));
                    if (this.want === n) this.want = n + 1;
                    else if (n < this.want) continue; // it jumped ahead meanwhile
                    this.todo.push(b);
                    this.append();
                    tries = 0;
                } catch (e) {
                    if (++tries > 4 || e.status === 404) {
                        this.want = n + 1;
                        tries = 0;
                    } else {
                        await Meet.sleep(400 * tries);
                    }
                }
            }
            this.pulling = false;
        }

        append() {
            if (this.gone || !this.sb || this.sb.updating || this.ms.readyState !== 'open') return;
            try {
                const b = video.buffered;
                if (b.length && video.currentTime - b.start(0) > 40) {
                    this.sb.remove(0, video.currentTime - 15);
                    return;
                }
                if (b.length && !this.shown) {
                    this.shown = true;
                    video.currentTime = b.start(0) + 0.01;
                    play();
                }
                if (this.todo.length) this.sb.appendBuffer(this.todo[0]), this.todo.shift();
            } catch (e) {
                if (e.name === 'QuotaExceededError' && video.currentTime > 5) this.sb.remove(0, video.currentTime - 2);
                else this.fail(video.error || e);
            }
        }

        /** Seconds ready to play without a break. */
        ahead() {
            const b = video.buffered, t = video.currentTime;
            for (let i = 0; i < b.length; i++) if (t >= b.start(i) - 0.15 && t < b.end(i)) return b.end(i) - t;
            return 0;
        }
        dry() {
            return this.ahead() < 0.25 && !this.todo.length && !this.urls.has(this.want);
        }

        /** Four times a second: keeps a steady few seconds in hand, jumps over holes, catches up after a hiccup. */
        steer() {
            if (video.error) this.fail(video.error);
            if (!this.shown) return;
            const ahead = this.ahead(), b = video.buffered;
            if (ahead < 0.1) {
                for (let i = 0; i < b.length; i++) {
                    if (b.start(i) > video.currentTime && b.end(i) - b.start(i) > 0.3) {
                        video.currentTime = b.start(i) + 0.01; // a piece is missing: on to the next
                        return;
                    }
                }
                if (!this.stalled) {
                    this.stalled = true;
                    this.reserve = Math.min(6, this.reserve + 1);
                }
                video.playbackRate = 1;
                return;
            }
            this.stalled = false;
            this.lows.push(ahead);
            if (this.lows.length < 24) return;
            const low = Math.min(...this.lows.splice(0, 8), ...this.lows);
            if (low > this.reserve + 9) {
                video.currentTime = video.currentTime + low - this.reserve - 1;
                this.lows = [];
            } else {
                video.playbackRate = low > this.reserve + 1.2 ? 1.07 : low < this.reserve + 0.3 ? 1 : video.playbackRate;
            }
            this.reserve = Math.max(RESERVE, this.reserve - 0.02);
        }

        stop() {
            this.gone = true;
            URL.revokeObjectURL(this.src);
        }
    }

    /** The browser's own HLS player (iPhone). It starts once three pieces are there: with fewer, such players give up. */
    class Playlist {
        constructor(take) {
            this.no = take.no;
            this.movedAt = performance.now();
        }
        load() {
            this.loadedAt = this.movedAt = performance.now();
            this.at = -1;
            video.src = this.list;
            play();
        }
        sync(take) {
            const newest = take.pieces[take.pieces.length - 1][0];
            if (newest !== this.newest) this.freshAt = performance.now();
            this.newest = newest;
            this.list = take.list;
            if (!this.loadedAt && take.pieces.length > 2) this.load();
        }
        ahead() {
            return performance.now() - this.movedAt < 1500 ? 1 : 0;
        }
        dry() {
            return video.ended || performance.now() - this.movedAt > 2500;
        }
        steer() {
            if (!this.loadedAt) return;
            const now = performance.now();
            if (video.currentTime !== this.at) {
                this.at = video.currentTime;
                this.movedAt = now;
                this.shown = this.shown || video.readyState >= 2;
            }
            // pieces keep coming but the picture stands still: start it again at the newest
            const stuck = video.error ? now - this.loadedAt > 2500 : !video.paused && now - this.movedAt > 9000 && now - this.loadedAt > 9000;
            if (stuck && now - this.freshAt < 5000) this.load();
        }
        stop() { /* the next one, or close(), takes the element */ }
    }

    const hlsOnly = () => {
        try {
            return localStorage.getItem('meet:hls') === '1';
        } catch (e) {
            return false;
        }
    };
    let failures = 0;
    function make(take) {
        const hls = !!video.canPlayType('application/vnd.apple.mpegurl');
        const pieces = (failures < 3 || !hls) && 'MediaSource' in window && MediaSource.isTypeSupported(take.type);
        if (pieces && !(hls && hlsOnly())) return new Pieces(take);
        return hls ? new Playlist(take) : null;
    }

    async function get(url, json) {
        const ctl = new AbortController();
        const late = setTimeout(() => ctl.abort(), json ? 7000 : 15000);
        try {
            const r = await fetch(url, { signal: ctl.signal, credentials: 'omit', cache: json ? 'no-store' : 'default' });
            if (!r.ok) throw Object.assign(new Error('The storage answered ' + r.status + '.'), { status: r.status });
            return json ? await r.json() : new Uint8Array(await r.arrayBuffer());
        } finally {
            clearTimeout(late);
        }
    }

    // ------------------------------------------------------------------
    // A pre-recorded webinar: the video file itself, at the same moment for everyone
    // ------------------------------------------------------------------

    /** Seconds off the clock that are put right with a jump; less than that, by playing a little faster or slower. */
    const DRIFT = 2.5, NUDGE = 0.35;

    /**
     * The owner's library video, read straight from the storage (range requests: a phone fetches only what it
     * plays), at the moment the clock says: now − its start. Someone who comes late starts in the middle; a page
     * that fell behind (a stall, a phone that slept, a tab in the background) is put back in step. Its address
     * works for some hours: the feed always brings a newer one, taken when the old one is about to run out.
     */
    class Replay {
        constructor(rec) {
            this.no = 'recorded';
            this.rec = rec;
            this.fails = 0;
            this.load(rec);
        }
        load(rec) {
            this.url = rec.url;
            this.until = rec.until || 0;
            this.loadedAt = performance.now();
            this.seekAt = 0;
            this.at = -1;
            this.movedAt = 0;
            this.shown = false;
            video.playbackRate = 1;
            // hours before it starts, only its size and length; the picture from 2 minutes before
            video.preload = this.t() > -120 ? 'auto' : 'metadata';
            if (rec.poster) video.poster = rec.poster;
            // the storage lets this site read it (CORS), so a picture of it can be taken (Picture, meet-snap.js)
            video.crossOrigin = 'anonymous';
            video.src = rec.url;
        }
        /** Seconds into the video now (below 0: before it starts). */
        t() {
            return (Meet.now() - this.rec.startAt) / 1000;
        }
        state() {
            if (V.feed && V.feed.state === 'ended') return 'ended'; // ended early, for everyone
            return recordedState(this.rec);
        }
        sync(rec) {
            this.rec = rec;
            if (rec.url && rec.url !== this.url) this.fresh = rec;
        }
        ahead() {
            return performance.now() - this.movedAt < 1500 ? 1 : 0;
        }
        dry() {
            return this.state() !== 'live' || video.ended;
        }
        steer() {
            const now = performance.now(), state = this.state();
            if (video.error) return this.broke();
            // the address it plays from runs out soon: the newest one, at the same moment
            if (this.fresh && this.fresh.until > this.until + 60000 && this.until - Meet.now() < 20 * 60000) {
                const fresh = this.fresh;
                this.fresh = null;
                return this.load(fresh);
            }
            if (state !== 'live') {
                this.shown = false;
                if (!video.paused) video.pause();
                if (state === 'soon' && this.t() > -120 && video.preload !== 'auto') video.preload = 'auto';
                return undefined;
            }
            if (video.readyState < 1) return undefined; // how long it is: not known yet
            if (video.currentTime !== this.at) {
                this.at = video.currentTime;
                this.movedAt = now;
                this.shown = this.shown || video.readyState >= 2;
            }
            const t = this.t(), drift = video.currentTime - t;
            if (Math.abs(drift) > DRIFT && now - this.seekAt > 4000) {
                this.seekAt = now;
                video.playbackRate = 1;
                video.currentTime = Math.max(0, Math.min(this.rec.duration - 0.2, t + 0.3)); // a jump takes a moment
            } else if (Math.abs(drift) > NUDGE) {
                video.playbackRate = drift < 0 ? 1.06 : 0.95;
            } else if (video.playbackRate !== 1) {
                video.playbackRate = 1;
            }
            if (video.paused && !blocked && !document.hidden) play();
            return undefined;
        }
        /** The file did not play: once more (with the newest address), and a few failures in a row give up. */
        broke() {
            if (performance.now() - this.loadedAt < 4000) return;
            if (++this.fails > 3) {
                this.failed = true;
                return;
            }
            const rec = this.fresh || this.rec;
            this.fresh = null;
            this.load(rec);
        }
        stop() {
            this.gone = true;
            video.removeAttribute('poster');
            video.playbackRate = 1;
        }
    }

    /** soon | live | ended, by the clock, for {startAt (ms), duration (s)}. */
    function recordedState(rec) {
        const t = (Meet.now() - rec.startAt) / 1000;
        return t < 0 ? 'soon' : t >= rec.duration ? 'ended' : 'live';
    }

    /** A pre-recorded webinar's feed: its one player goes on, or is made again (another video, or after it broke). */
    function replay(rec) {
        if (!rec.url) return;
        C.webinar.startsAt = rec.startAt; // the owner may have moved it since this page opened
        if (player instanceof Replay && !player.failed && place(player.url) === place(rec.url)) {
            player.sync(rec);
            return;
        }
        if (player) {
            if (player.failed) failures++;
            player.stop();
        }
        coming = null;
        player = failures < 3 ? new Replay(rec) : null;
        unplayable = !player;
    }

    // ------------------------------------------------------------------
    // The take that plays
    // ------------------------------------------------------------------

    let player = null, coming = null, comingSince = 0, unplayable = false;
    function follow(f) {
        if (f.recorded) return replay(f.recorded);
        const take = f.take && f.take.pieces.length ? f.take : null;
        if (!take) return;
        if (player && player.no === take.no && !player.failed) {
            player.sync(take);
        } else if (player && !player.failed) {
            // the owner's page started over: what is still here plays first, then on to the new one
            if (!coming || coming.no !== take.no) comingSince = performance.now();
            coming = take;
        } else if (f.state === 'live' && Meet.now() - f.at < 30000) { // an older one: the host's page is gone
            swap(take);
        }
    }
    function swap(take) {
        if (player) {
            if (player.failed) failures++;
            keepStill();
            player.stop();
        }
        coming = null;
        player = make(take);
        unplayable = !player;
        if (player) player.sync(take);
    }
    /** The last picture stays while the next player starts. */
    function keepStill() {
        const still = ui.querySelector('canvas');
        if (!video.videoWidth) return;
        still.width = video.videoWidth;
        still.height = video.videoHeight;
        try {
            still.getContext('2d').drawImage(video, 0, 0);
        } catch (e) { /* not readable: black */ }
    }
    function close() {
        if (player) player.stop();
        player = coming = null;
        overlay(null);
        if (video) {
            video.removeAttribute('src');
            video.load();
        }
    }

    let stuckSince = 0;
    function steer() {
        if (!V.active) return;
        if (player) {
            player.steer();
            if (coming && (player.dry() || performance.now() - comingSince > 7000)) swap(coming);
            if (player && player.failed && V.feed && (V.feed.state === 'live' || V.feed.recorded)) follow(V.feed);
            // a phone call or the system paused it
            if (player && player.shown && video.paused && !video.ended && !blocked && !document.hidden) play();
        }
        const moving = player && player.shown && !player.dry() && player.ahead() > 0.1;
        stuckSince = moving ? 0 : stuckSince || performance.now();
        screen();
    }

    // ------------------------------------------------------------------
    // The screen over the video: soon, a break, a lost connection
    // ------------------------------------------------------------------

    let on = '';
    function screen() {
        const f = V.feed, age = f ? Meet.now() - f.at : Infinity;
        const stuck = stuckSince ? performance.now() - stuckSince : 0;
        let s = null;
        if (stuck > (player && player.shown ? 700 : 0)) {
            const at = C.webinar.startsAt, left = at ? at - Meet.now() : 0;
            // a pre-recorded webinar goes by the clock (its feed is written only when something changes)
            const rs = player instanceof Replay ? player.state() : C.webinar.recorded ? recordedState(C.webinar.recorded) : '';
            if ((f && f.state === 'ended') || rs === 'ended') {
                s = ['bx-check-circle', 'The webinar has ended', ''];
            } else if (unplayable) {
                s = ['bx-error', 'This browser can’t play the webinar', 'Open the link in Chrome, Edge or Safari.'];
            } else if (rs === 'live') {
                s = ['bx-loader-alt bx-spin', player && player.shown ? 'Catching up…' : 'Connecting…', stuck > 9000 ? 'Your internet may be slow. The webinar needs about 2 Mbps.' : ''];
            } else if (!rs && f && f.state === 'live' && age < 14000) {
                s = ['bx-loader-alt bx-spin', player && player.shown ? 'Catching up…' : 'Connecting…', stuck > 9000 ? 'Your internet may be slow. The webinar needs about 2 Mbps.' : ''];
            } else if (!rs && f && f.state === 'live') {
                s = ['bx-wifi-off', 'The host’s connection dropped', 'Stay here: the webinar goes on as soon as they are back.'];
            } else if (!rs && f && f.state === 'paused') {
                s = ['bx-coffee', 'Back in a moment', 'Stay here: the webinar goes on by itself.'];
            } else if (left > 60000) {
                const day = new Date(at), today = day.toDateString() === new Date().toDateString();
                s = ['bx-calendar', 'Starts ' + (today ? 'at ' : day.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' }) + ', ') + day.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }),
                    (left < 86400000 ? 'In ' + Meet.fmt(left / 1000) + '. ' : '') + 'This page starts by itself.'];
            } else {
                s = ['bx-time-five', 'The webinar starts soon', 'You’re in. This page starts by itself.'];
            }
        }
        const key = JSON.stringify(s);
        if (key !== on) {
            on = key;
            const el = ui.querySelector('.mt-watch-screen');
            el.hidden = !s;
            if (s) {
                el.querySelector('i').className = 'bx ' + s[0];
                el.querySelector('strong').textContent = s[1];
                el.querySelector('span').textContent = s[2];
            }
        }
        ui.querySelector('.mt-watch-live').hidden = !!s;
    }

    // ------------------------------------------------------------------
    // The feed
    // ------------------------------------------------------------------

    let url = null, run = 0, poke = null;
    const place = (u) => new URL(u, location.href).pathname;
    function address(cast) {
        if (!cast || !cast.url) return;
        const fresh = !url || place(url) !== place(cast.url);
        url = cast.url;
        if (fresh) {
            V.feed = null; // another run of the webinar
            if (poke) poke();
        }
    }
    const nap = (ms) => new Promise((resolve) => {
        const t = setTimeout(resolve, ms);
        poke = () => {
            clearTimeout(t);
            resolve();
        };
    });
    /** Until the next reading: the owner's page writes again about 2 seconds after the last time. */
    function pause(news) {
        const f = V.feed;
        if (!f) return rand(2500, 4000);
        if (f.state === 'ended') return rand(1200, 1800);
        if (f.state !== 'live') return rand(3500, 5000);
        const age = Meet.now() - f.at;
        if (age > 9000) return rand(2500, 3500);
        return news ? Meet.clamp(2150 + rand(0, 300) - age, 700, 2400) : rand(650, 950);
    }
    async function read() {
        const mine = ++run;
        while (V.active && mine === run) {
            let news = false;
            if (url) {
                try {
                    const f = await get(url, true);
                    if (!V.active || mine !== run) return;
                    news = !V.feed || f.at > V.feed.at;
                    if (news) hear(f);
                } catch (e) {
                    if (e.status === 401 || e.status === 403) ask(); // the address is used up: the server gives a new one
                }
            }
            await nap(pause(news));
        }
    }

    function hear(f) {
        V.feed = f;
        Meet.told({ audience: { count: f.count }, participants: f.people, recording: !!f.recording, live: f.live, room: f.room });
        for (const m of f.chat || []) Meet.emit('chat', m, 'feed');
        if (f.recorded) {
            hookOver();
            overlay(f.onscreen, f.cues);
        }
        const w = (f.wake || []).filter((x) => x[0] === Meet.me.peerId && x[1] > woken).pop();
        if (w) {
            woken = w[1];
            Meet.pollSoon();
        }
        myPlace(f);
        follow(f);
        screen();
        Meet.emit('watch-feed', f); // the poll to answer (meet-polls.js)
    }

    /** The line for the stage, as the feed has it, differs from what I know about myself: ask the server. */
    let woken = 0, asked = 0, askedAt = 0;
    function myPlace(f) {
        const me = (Meet.webinarState && Meet.webinarState.me) || {};
        const mine = me.stage === 'invited' || me.stage === 'next' ? me.stage : me.hand ? 'hand' : '';
        const row = (f.hands || []).find((h) => h[0] === Meet.me.peerId);
        if ((row ? row[1] : '') === mine) {
            asked = 0;
        } else if (f.at > (me.at || 0) + (row ? 0 : 4000)) {
            ask();
        }
    }
    function ask() {
        if (Date.now() - askedAt < Math.min(30000, 2500 * Math.pow(2, asked))) return;
        askedAt = Date.now();
        asked++;
        Meet.pollSoon();
    }

    /** How long until I ask the server again: the feed brings almost everything. */
    Meet.pollGap = function () {
        if (!V.active) return 0;
        const f = V.feed;
        if (f && f.state === 'ended') return rand(2500, 5000);
        if (!f) return rand(9000, 15000);
        if (f.recorded) return rand(27000, 34000); // its feed is old when nothing changed: nobody's connection dropped
        return Meet.now() - f.at > 25000 ? rand(12000, 18000) : rand(27000, 34000);
    };
    Meet.on('poll', (d) => {
        if (!V.active) return;
        address(d.cast);
        if (typeof d.present === 'number' && !V.feed) Meet.watchers = Math.max(0, d.present - Meet.people.size);
    });
    Meet.on('joined', (d) => address(d.cast));
    document.addEventListener('visibilitychange', () => !document.hidden && V.active && poke && poke());

    /** The server says it is over; my video is some seconds behind it: the end screen waits for the last words. */
    let ending = false;
    Meet.playOut = function (done) {
        if (!V.active || V.over || !player || !player.shown) return false;
        if (ending) return true;
        ending = true;
        const t0 = performance.now();
        const t = setInterval(() => {
            const waited = performance.now() - t0;
            const all = V.feed && V.feed.state === 'ended' && !coming && player && player.dry();
            if (!all && waited < 16000 && !(stuckSince && performance.now() - stuckSince > 5000)) return;
            clearInterval(t);
            V.over = true;
            done();
        }, 250);
        return true;
    };

    // ------------------------------------------------------------------
    // Reactions: at once over my video, then to the stage, a few at a time
    // ------------------------------------------------------------------

    let cheers = [], sentAt = 0, sendTimer = null;
    function sendCheers() {
        sendTimer = null;
        if (!cheers.length || !V.active) return;
        sentAt = Date.now();
        Meet.signal(null, 'event', { type: 'react', name: Meet.me.name, list: cheers.splice(0, 12) });
        cheers = [];
    }
    const react = S.react;
    S.react = function (emoji, name) {
        if (!V.active) return react(emoji, name);
        const el = document.createElement('span');
        el.textContent = emoji;
        el.style.left = rand(10, 86) + '%';
        ui.querySelector('.mt-watch-floats').appendChild(el);
        setTimeout(() => el.remove(), 3400);
        return undefined;
    };

    // ------------------------------------------------------------------
    // A pre-recorded webinar: the product and the comment the hosts show, and its auto-pilot's moments
    // (meet-autopilot.js), drawn over the video (a live webinar's pictures have them already: the stage
    // draws them before it is sent)
    // ------------------------------------------------------------------

    const Over = { canvas: null, g: null, on: null, cues: [], hit: null, raf: 0, first: new Map() };
    function overlay(on, cues) {
        Over.on = on && (on.product || on.comment) && on.epochMs ? on : null;
        Over.cues = Array.isArray(cues) ? cues : [];
        if ((Over.on || Over.cues.length) && !Over.raf && S.drawProduct) Over.raf = requestAnimationFrame(paintOver);
    }
    /** Seconds into the pre-recorded video, as its picture shows it now, or null. */
    function videoTime() {
        return player instanceof Replay && video && video.readyState >= 2 ? video.currentTime : null;
    }
    /** One that came while I was not here yet (or late in the feed): its entrance plays now, not seconds ago. */
    function late(item, id, t) {
        if (!item) return null;
        const key = id + ':' + item.at;
        if (!Over.first.has(key)) Over.first.set(key, Math.max(Number(item.at) || 0, t > (Number(item.at) || 0) + 0.7 ? t : 0));
        return Object.assign({}, item, { at: Over.first.get(key) });
    }
    function gone(item, t) {
        if (!item) return true;
        const end = Number(item.out) || Number(item.until) || 0;
        return !!end && t > end + 0.7;
    }
    function paintOver() {
        Over.raf = 0;
        const on = Over.on, cues = Over.cues, AP = Meet.autopilot;
        const t = on ? (Meet.now() - on.epochMs) / 1000 : 0;
        const vt = cues.length && AP ? videoTime() : null;
        const hosts = !!on && !(gone(on.product, t) && gone(on.comment, t));
        const cueing = vt !== null && AP.any(cues, vt);
        if (!V.active || !ui || !video || !video.videoWidth || (!hosts && !cueing)) {
            if (Over.canvas) Over.canvas.hidden = true;
            Over.hit = null;
            // nothing to draw now: looked at again in a while (the feed, the clock or the video may bring something)
            const next = vt !== null ? AP.nextIn(cues, vt) : Infinity;
            if (V.active && (on || cues.length)) Over.raf = requestAnimationFrame(() => setTimeout(paintOver, Math.max(0, Math.min(500, next * 1000 - 50))));
            return;
        }
        if (!Over.canvas) {
            Over.canvas = document.createElement('canvas');
            Over.canvas.className = 'mt-watch-over';
            Over.canvas.setAttribute('aria-hidden', 'true');
            Over.g = Over.canvas.getContext('2d');
            video.after(Over.canvas);
        }
        if (Over.canvas.width !== S.W || Over.canvas.height !== S.H) {
            Over.canvas.width = S.W;
            Over.canvas.height = S.H;
        }
        // where the picture is inside the player (it keeps its shape: bars around it)
        const vb = video.getBoundingClientRect(), bb = ui.getBoundingClientRect();
        const k = Math.min(vb.width / video.videoWidth, vb.height / video.videoHeight);
        const w = video.videoWidth * k, h = video.videoHeight * k;
        Object.assign(Over.canvas.style, { left: (vb.left - bb.left + (vb.width - w) / 2) + 'px', top: (vb.top - bb.top + (vb.height - h) / 2) + 'px', width: w + 'px', height: h + 'px' });
        Over.canvas.hidden = false;
        const g = Over.g, keep = S.scene, hitBefore = S.productHit;
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, S.W, S.H);
        let hit = null;
        if (hosts) {
            S.scene = Object.assign({}, keep, { product: late(on.product, on.product && on.product.id, t), comment: late(on.comment, on.comment && on.comment.key, t) });
            try {
                S.drawProduct(g, t);
                hit = S.productHit;
                if (S.drawComment) S.drawComment(g, t);
            } catch (e) {
                hit = null;
            } finally {
                S.scene = keep;
                S.productHit = hitBefore;
            }
        }
        // the auto-pilot's, by the video's own time (a host's own product, shown as well, stays the one to click)
        if (cueing) {
            const cueHit = AP.draw(g, vt, cues);
            if (!hit) hit = cueHit;
        }
        Over.hit = hit;
        Over.raf = requestAnimationFrame(paintOver);
    }
    /** A picture of what I watch now (meet-snap.js): the video, with what is drawn over it; null before it plays. */
    V.picture = function () {
        if (!video || !video.videoWidth || video.readyState < 2 || !window.MeetlySnap) return null;
        if (player instanceof Playlist && !video.crossOrigin) return null; // an iPhone's playlist: its pieces come from the storage, which the page may not copy
        const c = window.MeetlySnap.grab(video);
        if (Over.canvas && !Over.canvas.hidden) c.getContext('2d').drawImage(Over.canvas, 0, 0, c.width, c.height);
        return c;
    };

    /** What the mini window draws (meet-pip.js): the video and what is drawn over it, or null. */
    V.media = () => (video && video.videoWidth ? { video, over: Over.canvas } : null);

    /** The product under the pointer, in the stage's pixels, or null. */
    function overHit(e) {
        const h = Over.hit;
        if (!h || !Over.canvas || Over.canvas.hidden) return null;
        const b = Over.canvas.getBoundingClientRect();
        const x = (e.clientX - b.left) / b.width * S.W, y = (e.clientY - b.top) / b.height * S.H;
        return x >= h.x && x <= h.x + h.w && y >= h.y && y <= h.y + h.h ? h : null;
    }
    function openProduct(h) {
        let url = h.url;
        try {
            const u = new URL(h.url, location.href);
            u.searchParams.set('s', 'watch');
            u.searchParams.set('r', C.code);
            if (Meet.me && Meet.me.peerId) u.searchParams.set('p', Meet.me.peerId);
            url = u.toString();
        } catch (e) { /* as it is */ }
        window.open(url, '_blank', 'noopener');
    }
    function hookOver() {
        if (!ui || ui.dataset.over) return;
        ui.dataset.over = '1';
        ui.addEventListener('click', (e) => {
            const h = overHit(e);
            if (!h || !h.url) return;
            e.preventDefault();
            e.stopPropagation();
            openProduct(h);
        }, true);
        ui.addEventListener('pointermove', (e) => {
            ui.style.cursor = overHit(e) ? 'pointer' : '';
        });
    }

    // ------------------------------------------------------------------
    // The engine
    // ------------------------------------------------------------------

    let steering = null;
    const E = { engine: 'watch', peers: new Map(), setIce() {}, sendTo: () => false };
    E.start = function () {
        if (V.active) return;
        build();
        V.active = true;
        V.feed = null;
        document.body.classList.add('mt-watching');
        ui.hidden = false;
        S.sleep(true);
        Meet.music.apply(null); // the broadcast brings the stage's own music and videos
        Meet.applyMedia([]);
        stuckSince = performance.now();
        steering = setInterval(steer, 250);
        sound();
        screen();
        read();
    };
    E.closeAll = function () {
        V.active = false;
        run++;
        clearInterval(steering);
        close();
    };
    E.stop = function () {
        E.closeAll();
        if (document.fullscreenElement) document.exitFullscreen().catch(() => null);
        ui.hidden = true;
        document.body.classList.remove('mt-watching');
        Meet.watchers = 0;
        Meet.sceneAgain();
        S.sleep(false);
        return Promise.resolve();
    };
    E.broadcast = function (msg) {
        if (msg && msg.t === 'react') {
            cheers.push(msg.e);
            if (!sendTimer) sendTimer = setTimeout(sendCheers, Math.max(60, 5000 - (Date.now() - sentAt)));
        }
        return 0; // the chat goes through the server
    };
    Meet.engines.watch = E;
})();
