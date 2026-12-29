/*
 * Meetly meeting room: background music and sound effects from YouTube
 * (window.Meet.yt). A host pastes a YouTube link; every browser plays it
 * with YouTube's own player (the IFrame Player API), in time with the stage
 * clock like the room's other music:
 *
 *   scene.music = {yt: video id, title, startedAt, pausedAt?, volume, loop, duck, all?, fs?, s0?, dur?}
 *   sound effect (data message) = {t: 'sfx', yt, s: start seconds, e: end seconds, name}
 *
 * YouTube's terms ask for its player to stay visible (at least 200 x 200
 * pixels), so it shows as a small card in the corner while something plays,
 * where each person can mute it for themselves. Its sound comes straight
 * from YouTube, not through the room's mixer, so it is not in recordings.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const clamp = Meet.clamp;
    const A = Meet.audio;
    const Y = Meet.yt = {};
    const ID = /^[A-Za-z0-9_-]{11}$/;
    const isPaused = (m) => m.pausedAt !== undefined && m.pausedAt !== null;
    let gone = false; // this person left, or the meeting ended: nothing from YouTube plays any more

    /** The video id in a YouTube link (watch, youtu.be, shorts, embed, live, music), or null. */
    Y.parse = function (text) {
        const s = String(text || '').trim();
        if (ID.test(s)) return s;
        let u;
        try {
            u = new URL(/^[a-z]+:\/\//i.test(s) ? s : 'https://' + s);
        } catch (e) {
            return null;
        }
        const host = u.hostname.toLowerCase().replace(/^(www|m|music)\./, '');
        let id = null;
        if (host === 'youtu.be') {
            id = u.pathname.split('/')[1] || null;
        } else if (host === 'youtube.com' || host === 'youtube-nocookie.com') {
            id = u.searchParams.get('v');
            const m = /^\/(?:embed|shorts|live|v)\/([^/?#]+)/.exec(u.pathname);
            if (!id && m) id = m[1];
        }
        return id && ID.test(id) ? id : null;
    };
    /** Where a link starts (?t=90, ?t=1m30s, &start=90), in seconds. */
    Y.startOf = function (text) {
        let u;
        try {
            u = new URL(/^[a-z]+:\/\//i.test(text) ? text : 'https://' + text);
        } catch (e) {
            return 0;
        }
        const t = u.searchParams.get('t') || u.searchParams.get('start') || '';
        if (/^\d+$/.test(t)) return Number(t);
        const m = /^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/.exec(t);
        return m ? (Number(m[1]) || 0) * 3600 + (Number(m[2]) || 0) * 60 + (Number(m[3]) || 0) : 0;
    };
    Y.isId = (id) => ID.test(String(id || ''));

    // ------------------------------------------------------------------
    // YouTube's player script, loaded on first use
    // ------------------------------------------------------------------

    let apiReady = null;
    function api() {
        if (window.YT && window.YT.Player) return Promise.resolve(window.YT);
        if (apiReady) return apiReady;
        apiReady = new Promise((resolve, reject) => {
            const before = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = function () {
                if (typeof before === 'function') before();
                resolve(window.YT);
            };
            const s = document.createElement('script');
            s.src = 'https://www.youtube.com/iframe_api';
            s.async = true;
            s.onerror = () => {
                apiReady = null;
                reject(new Error('YouTube could not be reached.'));
            };
            document.head.appendChild(s);
        });
        return apiReady;
    }

    // ------------------------------------------------------------------
    // The corner cards (YouTube's player stays visible while it plays)
    // ------------------------------------------------------------------

    function dock() {
        let d = document.getElementById('mtYtDock');
        if (!d) {
            d = document.createElement('div');
            d.id = 'mtYtDock';
            d.className = 'mt-yt-dock';
            document.body.appendChild(d);
        }
        return d;
    }
    function card(kind) {
        const box = document.createElement('div');
        box.className = 'mt-yt-card';
        box.hidden = true;
        box.innerHTML = '<div class="mt-yt-head"><i class="bx ' + (kind === 'music' ? 'bxl-youtube' : 'bx-volume-full') + '"></i><span class="mt-yt-title"></span>'
            + '<button type="button" class="mt-yt-btn" data-yt-play hidden title="Start the sound (your browser asked for a click)"><i class="bx bx-play"></i></button>'
            + '<button type="button" class="mt-yt-btn" data-yt-mute title="Mute for me"><i class="bx bx-volume-full"></i></button></div>'
            + '<div class="mt-yt-player"><div></div></div>';
        dock().appendChild(box);
        return box;
    }
    function setTitle(p, text) {
        const el = p.card.querySelector('.mt-yt-title');
        if (el && el.textContent !== text) el.textContent = text;
    }
    /** A player in its card: {card, player, ready, mutedByMe}. */
    function makePlayer(kind) {
        const p = { kind, card: card(kind), player: null, ready: false, mutedByMe: false, starting: null };
        p.card.addEventListener('click', (e) => {
            if (e.target.closest('[data-yt-mute]')) {
                p.mutedByMe = !p.mutedByMe;
                e.target.closest('[data-yt-mute]').innerHTML = '<i class="bx ' + (p.mutedByMe ? 'bx-volume-mute' : 'bx-volume-full') + '"></i>';
                volume(p);
            } else if (e.target.closest('[data-yt-play]') && p.ready) {
                p.player.playVideo();
                e.target.closest('[data-yt-play]').hidden = true;
            }
        });
        return p;
    }
    function build(p, videoId, start, end) {
        return api().then((YT) => new Promise((resolve) => {
            if (p.player) {
                resolve(p);
                return;
            }
            p.player = new YT.Player(p.card.querySelector('.mt-yt-player > div'), {
                width: 240, height: 200, videoId,
                playerVars: Object.assign({ autoplay: 1, controls: 0, disablekb: 1, fs: 0, modestbranding: 1, playsinline: 1, rel: 0, start: Math.floor(start || 0) }, end ? { end: Math.ceil(end) } : {}),
                events: {
                    onReady: () => {
                        p.ready = true;
                        resolve(p);
                    },
                    onStateChange: (e) => onState(p, e.data),
                    onError: (e) => failed(p, e && e.data),
                },
            });
        }));
    }
    /**
     * YouTube would not play it (2: a bad link, 5: this browser can't play it,
     * 100: gone, 101 / 150: its owner allows it on YouTube only): the card
     * goes away, and the host hears why (once per video).
     */
    const told = new Set();
    function failed(p, code) {
        const id = p.kind === 'music' ? mus.cur && mus.cur.yt : sfx.id;
        p.failed = id || true;
        hide(p);
        if (!Meet.isHost() || told.has(id)) return;
        told.add(id);
        const why = code === 100 ? 'it was removed or made private' : code === 101 || code === 150 ? 'its owner allows it on YouTube only' : code === 5 ? 'this browser can’t play it' : 'the link is not right';
        Meet.toast('error', 'That YouTube video can’t play in the meeting: ' + why + '. Try another one.');
    }
    function hide(p) {
        p.card.hidden = true;
        if (p.ready) p.player.pauseVideo();
    }
    /** What a person hears: the host's level, ducked while people talk, this browser's music or sound level, "mute for me". */
    function volume(p) {
        if (!p.ready) return;
        const out = A.out ? A.out.gain.value : 1;
        let v;
        if (p.kind === 'music') {
            const m = mus.cur || {};
            const duck = m.duck !== false && Meet.levels && Meet.levels.speaking && Meet.levels.speaking.size ? 0.4 : 1;
            v = clamp(m.volume === undefined ? 0.35 : Number(m.volume), 0, 1) * duck * A.volume('music');
        } else {
            v = A.volume('sfx') * 1.6;
        }
        v = p.mutedByMe || !out ? 0 : Math.round(clamp(v, 0, 1) * 100);
        if (p.vol !== v) {
            p.vol = v;
            p.player.setVolume(v);
            if (v && p.player.isMuted()) p.player.unMute();
        }
    }

    // ------------------------------------------------------------------
    // Music: the room's track, on the stage clock
    // ------------------------------------------------------------------

    const mus = { p: null, cur: null, named: new Set() };
    /** The room's music when it comes from YouTube, else null (meet-media.js Meet.music.apply). */
    Y.music = function (m) {
        mus.cur = !gone && m && Y.isId(m.yt) ? m : null;
        if (!mus.cur) {
            if (mus.p) hide(mus.p);
            return;
        }
        if (!mus.p) mus.p = makePlayer('music');
        setTitle(mus.p, m.title || 'YouTube');
        mus.p.card.hidden = mus.p.failed === m.yt;
        if (!mus.p.player) build(mus.p, m.yt, target(m, 0)).then(sync).catch((e) => Meet.toast('error', e.message));
        else sync();
    };
    /** Where the track should be now (seconds), from the stage clock. */
    function target(m, dur) {
        let t = (isPaused(m) ? m.pausedAt : Meet.stageT()) - (Number(m.startedAt) || 0);
        if (dur > 0) t = m.loop !== false ? ((t % dur) + dur) % dur : Math.min(t, dur);
        return Math.max(0, t);
    }
    Y.duration = () => (mus.p && mus.p.ready ? mus.p.player.getDuration() || 0 : 0);
    function sync() {
        const m = mus.cur, p = mus.p;
        if (!m || !p || !p.ready) return;
        if (p.failed === m.yt) return;
        const pl = p.player;
        // music that starts with its scene (music.fs) waits for the moment the scene appears
        const wait = isPaused(m) ? 0 : (Number(m.startedAt) || 0) + (m.fs ? Number(m.s0) || 0 : 0) - Meet.stageT();
        if (wait > 0.15 && wait < 35) {
            if (pl.getPlayerState() === 1) pl.pauseVideo();
            clearTimeout(mus.wait);
            mus.wait = setTimeout(sync, wait * 1000 + 20);
            return;
        }
        const data = pl.getVideoData ? pl.getVideoData() : null;
        const dur = pl.getDuration() || 0;
        const t = target(m, dur);
        if (data && data.video_id && data.video_id !== m.yt) {
            pl.loadVideoById({ videoId: m.yt, startSeconds: t });
            return;
        }
        nameIt(m, data, dur);
        const paused = isPaused(m);
        const over = m.loop === false && dur > 0 && t >= dur - 0.3;
        const st = pl.getPlayerState();
        if (Math.abs((pl.getCurrentTime() || 0) - t) > 1.5 && !over) pl.seekTo(t, true);
        if ((paused || over) && st === 1) pl.pauseVideo();
        if (!paused && !over && st !== 1 && st !== 3) {
            pl.playVideo();
            // a browser that wants a click first: the card asks for it
            if (!p.starting) p.starting = setTimeout(() => {
                p.starting = null;
                const b = p.card.querySelector('[data-yt-play]');
                if (b && mus.cur && !isPaused(mus.cur) && pl.getPlayerState() !== 1) b.hidden = false;
            }, 2500);
        }
        volume(p);
    }
    /** The host's browser fills in the title and length once YouTube says them. */
    function nameIt(m, data, dur) {
        if (!Meet.isHost() || !Meet.editScene || mus.named.has(m.yt) || !data || !data.title) return;
        mus.named.add(m.yt);
        if (m.title && m.dur) return;
        Meet.editScene((sc) => {
            if (!sc.music || sc.music.yt !== m.yt) return;
            if (!sc.music.title || sc.music.title === 'YouTube') sc.music.title = String(data.title).slice(0, 120);
            if (!sc.music.dur && dur > 0) sc.music.dur = Math.round(dur);
        });
    }
    function onState(p, state) {
        if (state === 1) {
            const b = p.card.querySelector('[data-yt-play]');
            if (b) b.hidden = true;
        }
        if (p.kind === 'music') {
            if (state === 0 && mus.cur && mus.cur.loop !== false) sync();
            return;
        }
        if (state === 0) setTimeout(() => hide(p), 600);
    }
    setInterval(sync, 1000);
    setInterval(() => {
        if (mus.p && mus.cur) volume(mus.p);
    }, 250);

    // ------------------------------------------------------------------
    // Sound effects: a part of a video, once, for everyone
    // ------------------------------------------------------------------

    const sfx = { p: null, timer: null, id: null };
    /** Plays a sound effect from YouTube: {yt, s: start seconds, e: end seconds, title}. */
    Y.sfx = function (x) {
        if (gone || !x || !Y.isId(x.yt)) return;
        const s = Math.max(0, Number(x.s) || 0);
        const e = Math.min(s + 60, Number(x.e) > s ? Number(x.e) : s + 15);
        if (!sfx.p) sfx.p = makePlayer('sfx');
        const p = sfx.p;
        sfx.id = x.yt;
        p.failed = null;
        setTitle(p, x.title || 'Sound effect');
        p.card.hidden = false;
        const go = () => {
            p.vol = -1;
            volume(p);
            p.player.loadVideoById({ videoId: x.yt, startSeconds: s, endSeconds: e });
        };
        if (!p.player) build(p, x.yt, s, e).then(go).catch((err) => Meet.toast('error', err.message));
        else if (p.ready) go();
        clearTimeout(sfx.timer);
        sfx.timer = setTimeout(() => hide(p), (e - s + 4) * 1000);
    };

    // ------------------------------------------------------------------
    // Leaving: the music and sound effects stop with the meeting (the end screen stays quiet)
    // ------------------------------------------------------------------

    /** Stops every YouTube player of the room for good: they go, with their cards (meet-ui.js, leaving). */
    Y.stop = function () {
        gone = true;
        mus.cur = null;
        clearTimeout(sfx.timer);
        for (const p of [mus.p, sfx.p]) {
            if (!p) continue;
            clearTimeout(p.starting);
            try {
                if (p.ready) p.player.stopVideo();
                if (p.player && p.player.destroy) p.player.destroy();
            } catch (e) { /* already gone */ }
            p.card.remove();
        }
        mus.p = sfx.p = null;
    };
})();
