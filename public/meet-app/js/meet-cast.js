/*
 * Meetly meeting room: a webinar's broadcast, on the owner's page (Chrome,
 * Edge, Firefox or Safari on a computer; webinars only). Where the browser
 * makes no AAC itself (Firefox), Mediabunny's AAC encoder does (WebAssembly).
 *
 * The people on the stage are connected to each other as in any meeting. The
 * audience is not: this page makes one video of the stage (the same picture
 * and mix as a recording) and puts it into Meetly's storage in pieces of two
 * seconds, at addresses the server signs (App\Services\Meet\WebinarCast). The
 * audience's pages (meet-watch.js) read the pieces from there, about 4
 * seconds behind (an iPhone some more). However many watch, this computer
 * uploads it once.
 *
 *   1. open    the owner is in the webinar: feed.json says "starting soon"
 *   2. start   the owner presses Start: the encoder (meet-encode.js) → fragmented MP4
 *              (mediabunny) → init.mp4 and the pieces 0.m4s, 1.m4s… of this "take"
 *   3. feed.json is rewritten about every 2 seconds, after each piece: what is on, the
 *      newest pieces' addresses, the chat's last lines, who is on the stage, the line
 *      for it. list.m3u8 names the same pieces for Safari's own player.
 *   4. ended (for everyone) or paused (the owner stepped out; they can go on later)
 *
 * When the upload can't keep up, the picture's bitrate goes down (and up
 * again later); when it falls far behind, the broadcast jumps ahead with a
 * new take. The owner's page that reloads goes on by itself.
 *
 *   Meet.cast.state     off | soon | starting | live | stopping | paused | elsewhere | ended
 *   Meet.cast.running() is this page sending
 *   Meet.cast.finish('ended' | 'paused')   sends what is left, then tells the audience
 *   Meet.cast.quit(ended, message)         the same, and this page is done with it (the owner left)
 *   Meet.cast.wake(peerId)                 that viewer's page asks the server at once
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const $ = (id) => document.getElementById(id);

    const Cast = Meet.cast = { state: 'off', startedAt: null, onAir: false };
    /** This page is the owner's: the one that may send (a pre-recorded webinar plays by itself: meet-replay.js). */
    Cast.mine = () => !!(C.webinar && C.ticket && !C.webinar.recorded);
    Cast.supported = () => Meet.canCast() && !Meet.mobile && typeof OffscreenCanvas === 'function';
    Cast.running = () => Cast.state === 'starting' || Cast.state === 'live' || Cast.state === 'stopping';

    // 720p in the stage's shape (1280 x 720, or 720 x 1280 for a portrait stage), fixed when a take starts
    const SIZE = { w: 1280, h: 720, kbps: 1800 };
    const takeSize = () => (Meet.stage && Meet.stage.stageSize ? Object.assign({}, SIZE, Meet.stage.stageSize(720)) : SIZE);
    const LOWEST_KBPS = 450;
    /** Seconds of one piece at least (a keyframe comes every 2). */
    const PIECE_SECONDS = 1.5;
    /** Pieces the feed and the playlist name. */
    const LISTED = 8;
    /** Uploads at the same time. */
    const AT_ONCE = 3;

    const flagKey = 'meet:onair:' + C.code;
    /** This tab is on the air: kept through a reload. */
    function flag(on) {
        try {
            if (on === undefined) return sessionStorage.getItem(flagKey) === '1';
            if (on) sessionStorage.setItem(flagKey, '1');
            else sessionStorage.removeItem(flagKey);
        } catch (e) { /* private mode: after a reload the owner presses the button */ }
        return !!on;
    }

    /** Puts a file at a signed address. */
    async function put(url, body, type, ms) {
        const ctl = new AbortController();
        const late = setTimeout(() => ctl.abort(), ms || 20000);
        try {
            const r = await fetch(url, { method: 'PUT', body, headers: { 'Content-Type': type }, signal: ctl.signal, credentials: 'omit', cache: 'no-store' });
            if (!r.ok) throw Object.assign(new Error('The storage answered ' + r.status + '.'), { status: r.status });
        } finally {
            clearTimeout(late);
        }
    }

    // ------------------------------------------------------------------
    // One take: the encoder, the pieces and their uploads
    // ------------------------------------------------------------------

    function joined(...parts) {
        const out = new Uint8Array(parts.reduce((n, p) => n + p.byteLength, 0));
        let at = 0;
        for (const p of parts) {
            out.set(p, at);
            at += p.byteLength;
        }
        return out;
    }
    /** Mediabunny's own AAC encoder, for a browser that has none (Firefox). */
    let aac = null;
    function aacEncoder() {
        if (!aac) {
            aac = import((window.Studio && Studio.aacEncoderUrl) || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => m.registerAacEncoder()).catch((e) => {
                aac = null;
                throw e;
            });
        }
        return aac;
    }
    const copyOf = (b) => (b instanceof ArrayBuffer ? new Uint8Array(b) : new Uint8Array(b.buffer, b.byteOffset, b.byteLength)).slice();
    const same = (a, b) => a.byteLength === b.byteLength && a.every((v, i) => v === b[i]);

    class Take extends Meet.StageEncoder {
        /** d: what the server's "start" answered; kbps: the bitrate to begin with. */
        constructor(d, kbps) {
            super(takeSize());
            this.kbps = kbps;
            this.scales = true; // the stage may be 1080p: for the recording, or for Facebook and YouTube
            this.no = d.take;
            this.init = d.init;
            this.initUp = false;
            this.addresses = [];
            this.learn(d);
            this.made = 0;       // pieces made so far
            this.next = 0;       // the first one that is not up yet
            this.up = new Map(); // uploaded, but an earlier one is still on its way
            this.ready = [];     // [{n, dur, url}] up, without a gap: the feed names the last ones
            this.queue = [];
            this.active = 0;
            this.firstAt = null; // the first keyframe: the take's zero
            this.chain = Promise.resolve();
            this.soundChain = Promise.resolve(); // the sound Mediabunny encodes (ownSound)
            this.calm = 0;
            this.sent = [];      // [when, bytes] of the last uploads: how fast the connection really is
            this.changedAt = performance.now();
        }

        /** Addresses from the server: the next pieces', and fresh ones for the two files that are rewritten. */
        learn(d) {
            for (const p of d.pieces) this.addresses[p.n] = p;
            this.list = d.list;
            feed.url = d.feed;
            feed.urlAt = performance.now();
        }

        async open() {
            const MB = this.MB = await window.Studio.mediabunny();
            // the browser's own AAC (Chrome, Edge, Safari), else Mediabunny's
            this.ownSound = !(await this.nativeSound());
            if (this.ownSound) await aacEncoder();
            let ftyp = null, moof = null, at = 0;
            this.output = new MB.Output({
                target: new MB.NullTarget(),
                format: new MB.Mp4OutputFormat({
                    fastStart: 'fragmented', minimumFragmentDuration: PIECE_SECONDS,
                    onFtyp: (b) => (ftyp = b.slice()),
                    onMoov: (b) => this.sendInit(joined(ftyp, b)),
                    onMoof: (b, position, time) => {
                        moof = b.slice();
                        at = time;
                    },
                    onMdat: (b) => this.piece(joined(moof, b), at),
                }),
            });
            this.pictures = new MB.EncodedVideoPacketSource('avc');
            this.sounds = this.ownSound ? new MB.AudioSampleSource({ codec: 'aac', bitrate: this.audioKbps * 1000 }) : new MB.EncodedAudioPacketSource('aac');
            this.output.addVideoTrack(this.pictures);
            this.output.addAudioTrack(this.sounds);
            await this.output.start();
            await super.open();
        }

        full() {
            return this.waiting() > 14; // about half a minute waits to go up: no more until it moves
        }

        picture(chunk, meta) {
            const config = meta && meta.decoderConfig;
            if (config && config.description) {
                const now = copyOf(config.description);
                if (!this.videoMeta) {
                    this.videoMeta = meta;
                    this.settings = now;
                    this.codec = config.codec;
                } else if (!same(now, this.settings)) {
                    this.again('settings'); // the new bitrate came with new settings: players need a new take for those
                }
            }
            if (chunk.type === 'key') {
                if (this.firstAt === null) this.firstAt = chunk.timestamp;
                this.lastKeyAt = (chunk.timestamp - this.firstAt) / 1e6;
            }
            if (this.firstAt === null) return;
            // a picture lasts until the next one, so it goes in when that one is here
            const held = this.held;
            this.held = { chunk, meta: held ? undefined : this.videoMeta };
            if (held) this.mux(this.pictures, held, Math.max(0.001, (chunk.timestamp - held.chunk.timestamp) / 1e6));
        }

        sound(chunk, meta) {
            if (meta && meta.decoderConfig) this.audioMeta = this.audioMeta || meta;
            if (this.firstAt === null || chunk.timestamp < this.firstAt) return;
            this.mux(this.sounds, { chunk, meta: this.soundIn ? undefined : this.audioMeta });
            this.soundIn = true;
        }

        /** Sound for Mediabunny's encoder (ownSound), on the take's clock. */
        rawSound(plane, n, sampleRate, timestamp) {
            if (this.firstAt === null || timestamp < this.firstAt) return;
            const sample = new this.MB.AudioSample({ data: plane, format: 'f32-planar', numberOfChannels: 2, sampleRate, timestamp: (timestamp - this.firstAt) / 1e6 });
            this.soundChain = this.soundChain.then(() => this.sounds.add(sample)).catch((e) => !this.dropped && !this.stopped && this.onbroken(e)).finally(() => sample.close());
        }

        mux(into, { chunk, meta }, duration) {
            const times = { timestamp: (chunk.timestamp - this.firstAt) / 1e6 };
            if (duration !== undefined) times.duration = duration;
            const packet = this.MB.EncodedPacket.fromEncodedChunk(chunk).clone(times);
            this.chain = this.chain.then(() => into.add(packet, meta)).catch((e) => !this.dropped && this.onbroken(e));
        }

        async finish() {
            this.finishing = true;
            await super.finish();
            if (this.held) this.mux(this.pictures, this.held, 1 / 30);
            this.held = null;
            this.lastKeyAt = this.ms() / 1000;
            await this.chain;
            await this.soundChain;
            await this.output.finalize().catch((e) => console.warn('Meet: the last piece could not be made', e));
        }

        close() {
            super.close();
            // Mediabunny's sound encoder lets go of a take that is dropped or replaced (a finished one is finalized instead)
            if (this.ownSound && !this.finishing && this.output && !this.canceled) {
                this.canceled = true;
                this.output.cancel().catch(() => null);
            }
        }

        /** Nothing more of this take goes up. */
        drop() {
            this.dropped = true;
            this.queue = [];
            this.close();
        }

        async sendInit(b) {
            for (let i = 0; !this.dropped; i++) {
                try {
                    await put(this.init.put, b, 'video/mp4');
                    this.initUp = true;
                    this.settle();
                    return;
                } catch (e) {
                    if (i === 2) console.warn('Meet: the webinar’s first file does not go up', e);
                    await Meet.sleep(Math.min(4000, 400 * (i + 1)));
                }
            }
        }

        piece(b, at) {
            this.queue.push({ n: this.made++, b, dur: Math.max(0.1, Math.round((this.lastKeyAt - at) * 1000) / 1000) });
            this.send();
            if (this.addresses.length - this.made < 25 && !this.asking) {
                this.asking = true;
                this.more().finally(() => (this.asking = false));
            }
            this.adapt();
        }

        async more() {
            try {
                this.learn(await Meet.api('cast', { action: 'more', take: this.no, from: this.addresses.length }));
                this.send();
            } catch (e) {
                if (e.status === 409 && !this.stopped) lost();
                else await Meet.sleep(2500); // the next piece asks again
            }
        }

        send() {
            while (this.active < AT_ONCE && this.queue.length && this.addresses[this.queue[0].n] && !this.dropped) {
                this.active++;
                this.upload(this.queue.shift()).finally(() => {
                    this.active--;
                    this.send();
                });
            }
        }

        async upload(p) {
            const to = this.addresses[p.n];
            for (let i = 0; !this.dropped; i++) {
                try {
                    await put(to.put, p.b, 'video/mp4');
                    this.up.set(p.n, { n: p.n, dur: p.dur, url: to.get });
                    this.sent = this.sent.slice(-11).concat([[performance.now(), p.b.byteLength]]);
                    this.settle();
                    return;
                } catch (e) {
                    if (i === 2) console.warn('Meet: a piece of the webinar does not go up', e);
                    await Meet.sleep(Math.min(3000, 300 * Math.pow(2, i)));
                }
            }
        }

        /** What is up without a gap goes into the feed. */
        settle() {
            if (!this.initUp || this.dropped) return;
            const from = this.next;
            for (; this.up.has(this.next); this.next++) {
                this.ready.push(this.up.get(this.next));
                this.up.delete(this.next);
            }
            if (this.next === from) return;
            this.ready = this.ready.slice(-LISTED);
            this.onready();
        }

        /** Made, but not up yet. */
        waiting() {
            return this.made - this.next;
        }

        /** The bitrate follows the upload: down at once, up again slowly; far behind, the broadcast jumps ahead. */
        adapt() {
            const behind = this.waiting(), now = performance.now();
            if (behind > 8) {
                this.again('behind');
            } else if (behind > 2) {
                this.calm = 0;
                if (this.kbps > LOWEST_KBPS && now - this.changedAt > 5000) {
                    this.changedAt = now;
                    this.rateTo(Math.max(LOWEST_KBPS, Math.round(Math.min(this.kbps * 0.7, this.speed(now) * 0.75 - 130))));
                    if (!Cast.toldSlow) {
                        Cast.toldSlow = true;
                        Meet.toast('warning', 'Your upload is slow, so the audience gets a little less sharp picture for now. Closing other uploads helps.', 'Slow internet');
                    }
                }
            } else if (++this.calm >= 30 && this.kbps < SIZE.kbps) {
                this.calm = 0;
                this.changedAt = now;
                this.rateTo(Math.min(SIZE.kbps, Math.round(this.kbps * 1.25)));
            }
        }

        /** What went up in the last 8 seconds, in kbps (pieces are waiting, so the connection was busy all that time). */
        speed(now) {
            return this.sent.reduce((sum, [at, bytes]) => (now - at < 8000 ? sum + bytes : sum), 0) * 8 / 8000;
        }

        playlist(ended) {
            return ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-TARGETDURATION:3', '#EXT-X-MEDIA-SEQUENCE:' + this.ready[0].n, '#EXT-X-INDEPENDENT-SEGMENTS', '#EXT-X-MAP:URI="' + this.init.get + '"']
                .concat(this.ready.map((p) => '#EXTINF:' + p.dur.toFixed(3) + ',\n' + p.url)).concat(ended ? ['#EXT-X-ENDLIST'] : []).join('\n') + '\n';
        }
    }

    // ------------------------------------------------------------------
    // The feed: what the audience's pages read every couple of seconds
    // ------------------------------------------------------------------

    /** shown: the take the audience is on; next: a newer one that has no piece up yet. */
    let shown = null, next = null;
    const feed = { url: null, urlAt: 0, at: 0, busy: null, changed: false, minor: false, failed: 0 };
    const news = { hands: [], count: 0, chat: [], wake: [] };
    const OPEN = ['soon', 'paused', 'starting', 'live', 'stopping'];

    /** What the audience is told: "live" only once there is something to see. */
    function told() {
        if (Cast.state === 'ended') return 'ended';
        return Cast.state !== 'paused' && shown && shown.ready.length ? 'live' : Cast.startedAt ? 'paused' : 'soon';
    }

    function describe() {
        const t = shown && shown.ready.length ? shown : null;
        return {
            v: 1,
            at: Math.round(Meet.now()),
            state: told(),
            startedAt: Cast.startedAt,
            take: t && {
                no: t.no, type: 'video/mp4; codecs="' + t.codec + ', mp4a.40.2"', init: t.init.get, list: t.list.get,
                pieces: t.ready.map((p) => [p.n, p.dur, p.url]),
            },
            message: Cast.endMessage || null,
            count: news.count,
            people: Array.from(Meet.people.values(), (p) => ({
                peerId: p.peerId, name: p.name, headline: p.headline, role: p.role, stage: p.stage, joinedAt: p.joinedAt,
                meta: { mic: !!(p.meta && p.meta.mic), cam: !!(p.meta && p.meta.cam), sharing: !!(p.meta && p.meta.sharing) },
            })),
            hands: news.hands,
            wake: news.wake.filter((w) => Meet.now() - w[1] < 60000),
            chat: recentChat(),
            recording: ['recording', 'paused'].includes(Meet.recorder.state) || Meet.recordingOn,
            live: Meet.onAir,
            room: { title: Meet.room.title, locked: !!Meet.room.locked, settings: Meet.room.settings || {} },
            // the product on screen: where the audience can click it, and when (meet-products.js)
            product: Meet.products && Meet.products.feed ? Meet.products.feed() : null,
            // link buttons on the stage (meet-links.js): clickable spots over the video
            links: Meet.links && Meet.links.feed ? Meet.links.feed() : null,
            // decks on the stage (meet-decks.js): the audience can expand them, on the slide the video shows
            decks: Meet.decks && Meet.decks.feed ? Meet.decks.feed() : null,
            // the poll everyone answers (meet-polls.js): the audience's card to vote, and its results
            poll: Meet.polls ? Meet.polls.feed() : null,
        };
    }
    /** The chat's last lines, about 12 KB of them at most. */
    function recentChat() {
        const out = [];
        let size = 0;
        for (let i = news.chat.length - 1; i >= 0 && out.length < 30; i--) {
            size += JSON.stringify(news.chat[i]).length;
            if (size > 12000 && out.length) break;
            out.unshift(news.chat[i]);
        }
        return out;
    }

    /** Writes the feed (and the playlist, when it has something new) now. */
    function write() {
        feed.at = performance.now();
        feed.changed = feed.minor = false;
        const t = shown, ended = Cast.state === 'ended';
        const files = [put(feed.url.put, JSON.stringify(describe()), 'application/json', 8000)];
        if (t && t.ready.length && (ended || t.written !== t.next)) {
            t.written = t.next;
            files.push(put(t.list.put, t.playlist(ended), 'application/vnd.apple.mpegurl', 8000).catch(() => (t.written = -1)));
        }
        feed.busy = Promise.all(files).then(() => {
            feed.failed = 0;
        }, (e) => {
            feed.changed = true;
            if (++feed.failed === 4) console.warn('Meet: the webinar’s feed cannot be written', e);
            if (e.status === 403 || e.status === 401) feed.urlAt = -1e9; // the address is used up: a new one
        }).finally(() => {
            feed.busy = null;
        });
        return feed.busy;
    }

    /** Twice a second: is there something to tell the audience. (The storage takes one write a second per file.) */
    function tick() {
        if (!feed.url || feed.busy || !OPEN.includes(Cast.state)) return;
        // the address to write to works for 20 minutes; on the air the pieces' addresses bring a new one much sooner
        if (performance.now() - feed.urlAt > 10 * 60000 && !feed.asking) {
            feed.asking = true;
            Meet.api('cast', { action: 'open' }).then((d) => {
                feed.url = d.feed;
                feed.urlAt = performance.now();
            }).catch(() => Meet.sleep(5000)).finally(() => (feed.asking = false));
        }
        const since = performance.now() - feed.at;
        if (since > 9000 || (feed.changed && since > 1100) || (feed.minor && since > 3000)) write();
    }
    let ticker = null;

    function mark() {
        feed.changed = true;
    }
    Meet.on('chat', (m, from) => {
        if (from !== 'server' || m.to || news.chat.some((x) => x.id === m.id)) return; // a private message never goes to the audience's feed
        news.chat.push(m);
        if (news.chat.length > 40) news.chat.shift();
        mark();
    });
    const places = (people) => JSON.stringify(Array.from(people.values(), (p) => [p.peerId, p.name, p.stage, p.role]));
    const facts = (room) => JSON.stringify([room.title, room.settings, room.locked]);
    Meet.on('people', (now, was) => (places(now) !== places(was) ? mark() : (feed.minor = true)));
    Meet.on('room', (now, was) => facts(now) !== facts(was) && mark());
    Meet.on('rec-state', mark);
    Meet.on('poll-changed', mark);
    Meet.on('on-air', mark);
    Meet.on('product-shown', mark);
    Meet.on('product-box', mark);

    /** Someone in the audience has news at the server (removed, made co-host): their page asks at once. */
    Cast.wake = function (peerId) {
        news.wake.push([peerId, Math.round(Meet.now())]);
        news.wake = news.wake.slice(-50);
        mark();
    };
    Meet.on('dc', (msg, from) => {
        const p = Meet.people.get(from);
        if (msg && msg.t === 'wake' && p && p.role === 'cohost' && Cast.mine()) Cast.wake(String(msg.peerId || '').slice(0, 36));
    });

    // ------------------------------------------------------------------
    // Opening, starting, stopping
    // ------------------------------------------------------------------

    function setState(state) {
        Cast.state = state;
        mark();
        Meet.emit('cast-state', state);
        keepAwake();
        render();
    }

    async function open() {
        if (!Cast.mine() || Cast.state !== 'off' || ticker) return;
        ticker = Meet.ticker(2, tick);
        for (let i = 0; Meet.me.status === 'in'; i++) {
            try {
                const d = await Meet.api('cast', { action: 'open' });
                feed.url = d.feed;
                feed.urlAt = performance.now();
                Cast.startedAt = d.startedAt;
                if (d.state === 'live' && !d.mine) {
                    setState('elsewhere');
                    return;
                }
                setState(d.startedAt ? 'paused' : 'soon');
                // this very tab was on the air (a reload): it goes on by itself
                if (d.mine && flag() && Cast.supported()) await Cast.start().catch((e) => Meet.toast('error', e.message, 'You are not on air'));
                return;
            } catch (e) {
                if ([401, 403, 409].includes(e.status)) return;
                if (i === 1) Meet.toast('warning', 'The audience’s page could not be prepared yet. LemonJuice keeps trying.', 'Webinar');
                await Meet.sleep(Math.min(10000, 2000 * (i + 1)));
            }
        }
    }
    Meet.on('joined', (d) => d.status === 'in' && setTimeout(open, 0));

    let kbps = SIZE.kbps;
    async function begin() {
        const d = await Meet.api('cast', { action: 'start' });
        Cast.startedAt = d.startedAt;
        const t = new Take(d, kbps);
        t.onready = () => {
            if (next === t) {
                // the new take has its first piece: the audience moves over
                if (shown) shown.drop();
                shown = t;
                next = null;
            }
            mark();
            tick();
        };
        t.again = (why) => t === (next || shown) && retake(why);
        t.onjump = () => t.again('slept');
        t.onbroken = (e) => {
            console.error('Meet: the webinar’s encoder stopped', e);
            t.again('broken');
        };
        next = t;
        await t.open();
    }

    /** Starts over where the stage is now: after a computer that slept, an upload far behind, an encoder that stopped. */
    let retaking = false, retakes = [];
    async function retake(why) {
        if (retaking || Cast.state !== 'live') return;
        retaking = true;
        const now = performance.now(), old = next || shown;
        retakes = retakes.filter((t) => now - t < 60000).concat(now);
        kbps = why === 'behind' ? Math.max(LOWEST_KBPS, Math.round(old.kbps * 0.6)) : old.kbps;
        if (next) next.drop();
        next = null;
        old.close(); // what is up already stays in the feed until the new take is there
        try {
            if (retakes.length > 5) throw new Error(why === 'behind' ? 'Your internet is too slow to send the webinar right now.' : 'This computer could not go on making the webinar’s video.');
            for (let i = 0; Cast.state === 'live'; i++) {
                try {
                    await begin();
                    break;
                } catch (e) {
                    if (next) next.drop();
                    next = null;
                    if (e.status === 409 || i > 3) throw e;
                    await Meet.sleep(1500 * (i + 1));
                }
            }
        } catch (e) {
            retaking = false;
            await Cast.finish('paused');
            Meet.toast('error', e.message + ' The audience waits. Press “Go back on air” to try again.', 'You are off the air');
            return;
        }
        retaking = false;
    }

    /** The owner goes on the air: the audience sees and hears the stage. */
    Cast.start = async function () {
        if (Cast.running()) return;
        if (!Cast.supported()) throw new Error('A webinar is sent from a computer, in Chrome, Edge, Firefox or Safari (up to date). Open this page there.');
        const before = Cast.startedAt ? 'paused' : 'soon';
        setState('starting');
        Cast.toldSlow = false;
        retakes = [];
        kbps = SIZE.kbps;
        shown = null;
        try {
            Meet.audio.resume();
            Meet.stage.keepDrawing('cast', true); // in a background tab too
            await begin();
            Meet.setMeta({ cast: true }); // everyone on the stage sends this page a sharp picture
            flag(true);
            setState('live');
        } catch (e) {
            if (next) next.drop();
            next = null;
            Meet.stage.keepDrawing('cast', false);
            Meet.api('cast', { action: 'pause' }).catch(() => null);
            setState(before);
            throw e;
        }
    };

    /** Off the air, for good ('ended') or for now ('paused'). What is left goes first, so nobody misses the last words. */
    Cast.finish = async function (how, message) {
        if (!Cast.mine() || !OPEN.includes(Cast.state) || Cast.state === 'stopping') return;
        const sending = Cast.running();
        flag(false);
        if (message) Cast.endMessage = message;
        if (sending) {
            setState('stopping');
            const t = next || shown;
            if (t) {
                if (!t.stopped) await Promise.race([t.finish().catch(() => null), Meet.sleep(5000)]);
                for (let i = 0; i < 32 && t.waiting() > 0; i++) await Meet.sleep(250);
                t.close();
            }
            Meet.stage.keepDrawing('cast', false);
            if (Meet.meta().cast) Meet.setMeta({ cast: false });
        }
        setState(how);
        if (how === 'paused' && sending) Meet.api('cast', { action: 'pause' }).catch(() => null);
        // the last word gets through, also when a write is under way or fails once
        for (let i = 0; i < 4 && feed.url; i++) {
            if (feed.busy) await feed.busy;
            await Meet.sleep(Math.max(0, 1100 - (performance.now() - feed.at)));
            await write();
            if (!feed.failed) break;
        }
    };

    /** The owner leaves the room, or it ended: this page is done with the broadcast. */
    Cast.quit = async function (ended, message) {
        if (!ticker) return;
        await Cast.finish(ended ? 'ended' : 'paused', message);
        ticker.stop();
        ticker = null;
        feed.url = null;
        // nothing is kept; the audience is some seconds behind, so the files go a little later (or when a webinar is opened next)
        if (ended) setTimeout(() => Meet.api('cast', { action: 'clear' }).catch(() => null), 135000);
    };

    /** Another tab or computer took over: this page stops, and leaves the feed to the other one. */
    function lost() {
        for (const t of [next, shown]) if (t) t.drop();
        next = shown = null;
        flag(false);
        Meet.stage.keepDrawing('cast', false);
        if (Meet.meta().cast) Meet.setMeta({ cast: false });
        setState('elsewhere');
        Meet.toast('warning', 'This webinar is now sent from another tab or computer of yours.', 'Webinar');
    }

    let off = 0;
    Meet.on('poll', (d) => {
        if (d.audience) {
            const hands = (d.audience.queue || []).map((q) => [q.peerId, q.stage === 'audience' ? 'hand' : q.stage]);
            if (JSON.stringify(hands) !== JSON.stringify(news.hands)) {
                news.hands = hands;
                mark();
            }
            if (d.audience.count !== news.count) {
                news.count = d.audience.count;
                feed.minor = true;
            }
        }
        const c = d.cast;
        if (!c) return;
        Cast.onAir = c.state === 'live';
        if (c.startedAt) Cast.startedAt = c.startedAt;
        if (!Cast.mine()) return render();
        const theirs = c.state === 'live' && !c.mine;
        if (Cast.state === 'live' && !retaking) {
            const t = next || shown;
            if (t && (c.take > t.no || theirs)) lost();
            else if (t && c.take === t.no && c.state !== 'live') off++; // the server was told this page left (a laptop that slept)
            else off = 0;
            if (off >= 2) {
                off = 0;
                retake('resumed');
            }
        } else if (theirs && (Cast.state === 'soon' || Cast.state === 'paused')) {
            setState('elsewhere');
        } else if (Cast.state === 'elsewhere' && c.state !== 'live') {
            setState('paused');
        }
        return render();
    });

    // the screen stays on while the webinar is on the air
    let wake = null;
    async function keepAwake() {
        if (Cast.state !== 'live') {
            if (wake) wake.release().catch(() => null);
            wake = null;
        } else if (!wake && navigator.wakeLock && document.visibilityState === 'visible') {
            try {
                const lock = await navigator.wakeLock.request('screen');
                lock.addEventListener('release', () => {
                    if (wake === lock) wake = null;
                });
                wake = lock;
                if (Cast.state !== 'live') keepAwake();
            } catch (e) { /* a battery saver */ }
        }
    }
    document.addEventListener('visibilitychange', keepAwake);

    window.addEventListener('beforeunload', (e) => {
        if (!Cast.running()) return undefined;
        e.preventDefault();
        e.returnValue = 'Your webinar is on the air: closing this tab stops it for the audience.';
        return e.returnValue;
    });

    // ------------------------------------------------------------------
    // The bar over the stage: backstage or on the air, and how many watch
    // ------------------------------------------------------------------

    const people = (n) => n + (n === 1 ? ' person' : ' people');
    let drawn = '';
    function panel() {
        const n = Meet.watchers, mine = Cast.mine(), again = !!Cast.startedAt;
        if (C.webinar.recorded && Meet.replay) return Meet.replay.panel(n, people);
        // a phone's bar has no room for "Leave stage" (meet-webinar.js): a guest finds it here
        const down = Meet.isHost() ? '' : '<button type="button" class="btn btn-sm btn-outline-light mt-cast-down" data-stage="leave">Leave stage</button>';
        if (mine ? Cast.state === 'live' : Cast.onAir) {
            return '<span class="mt-air"><i class="bx bx-broadcast"></i> ON AIR <b data-cast-clock></b></span><span class="mt-cast-text">' + people(n) + ' watching</span>'
                + (mine ? '<button type="button" class="btn btn-sm btn-outline-light" data-cast="pause" title="The audience waits; everyone stays"><i class="bx bx-pause"></i> Take a break</button>' : down);
        }
        if (Cast.running()) return '<span class="mt-cast-text"><i class="bx bx-loader-alt bx-spin"></i> ' + (Cast.state === 'starting' ? 'Going on air…' : 'Sending the last seconds…') + '</span>';
        if (Cast.state === 'elsewhere') return '<span class="mt-cast-text">This webinar is sent from another tab or computer of yours.</span>'
            + (Cast.supported() ? '<button type="button" class="btn btn-sm btn-outline-light" data-cast="start">Send it from here</button>' : '');
        let h = '<span class="mt-cast-text"><b>' + (again ? 'Off the air.' : 'Backstage.') + '</b> The audience can’t see or hear you ' + (again ? 'right now' : 'yet') + '. '
            + (n ? people(n) + (n === 1 ? ' is' : ' are') + ' waiting.' : 'Nobody is waiting yet.') + '</span>';
        if (mine && Cast.supported()) h += '<button type="button" class="btn btn-sm btn-primary" data-cast="start"' + (Cast.state === 'off' ? ' disabled' : '') + '><i class="bx bx-broadcast"></i> ' + (again ? 'Go back on air' : 'Start the webinar') + '</button>';
        else if (mine) h += '<span class="mt-cast-text">To start it, open this page on a computer, in Chrome, Edge, Firefox or Safari.</span>';
        else h += down;
        return h;
    }
    function render() {
        const bar = $('mtCastBar');
        if (!bar) return;
        bar.hidden = Meet.me.status !== 'in' || !Meet.canSpeak();
        if (bar.hidden) return;
        const html = panel();
        if (html !== drawn) bar.innerHTML = drawn = html;
        const clock = bar.querySelector('[data-cast-clock]');
        bar.classList.toggle('is-live', !!clock);
        if (clock) clock.textContent = Cast.startedAt ? Meet.fmt((Meet.now() - Cast.startedAt) / 1000) : '';
    }
    setInterval(render, 1000);
    Meet.on('can-speak', render);

    document.addEventListener('click', async (e) => {
        const b = e.target.closest && e.target.closest('[data-cast]');
        if (!b || b.disabled) return;
        if (b.dataset.cast === 'start') {
            b.disabled = true;
            try {
                await Cast.start();
                Meet.toast('success', 'The audience sees and hears the stage, a few seconds behind you.', 'You’re on the air');
            } catch (err) {
                Meet.toast('error', err.message, 'You are not on air');
            }
            b.disabled = false;
        } else if (await Meet.ask({ title: 'Take a break?', body: 'The audience stays and sees “Back in a moment” until you go back on air. Meanwhile, only the people on the stage see and hear you.', ok: 'Take a break' })) {
            await Cast.finish('paused');
        }
    });
})();
