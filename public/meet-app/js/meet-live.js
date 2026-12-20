/*
 * Meetly meeting room: going live on Facebook, YouTube, TikTok and other
 * platforms (the room's owner, paid plans; Chrome and Edge on a computer).
 *
 * A browser cannot speak RTMP, so Meetly Streamer, a small Windows app on the
 * host's computer (resources/streamer), does. This page encodes the stage
 * once (H.264 and AAC with WebCodecs: the same picture and mix as the
 * recording) and hands it to the app over a WebSocket on 127.0.0.1; the app
 * sends it on to every platform.
 *
 *   1. GET  C.live.url            is the app started, and where can this account go live
 *   2. ws://127.0.0.1:{port}/     "hello": the app is open on THIS computer (asked before anything is made)
 *   3. POST C.live.url            the live video is made on each platform → a one-time ticket
 *   4. ws://127.0.0.1:{port}/live?ticket=…   the app trades the ticket with Meetly for the servers
 *                                 and keys (they never pass through this page), then says "ready"
 *   5. "config" (JSON: size, rates, the decoders' configurations as base64), then binary frames:
 *        1 byte   1 a video keyframe, 2 another video frame, 3 sound
 *        4 bytes  when, in ms since the start (big endian)
 *        the rest one H.264 access unit (AVCC) or AAC frame
 *      The app answers "stats" every second: {targets: [{id, status, behindMs, error}]}
 *   6. the socket closes → POST C.live.url/{id}/stop (the app tells Meetly too, whoever is first)
 *
 * When a platform falls behind (a slow upload), the picture's bitrate is
 * lowered, and raised again when it has kept up for a while. Recording at the
 * same time works: the stage keeps drawing in the background until both are over.
 *
 * Everyone in the room sees a LIVE badge with the platforms (poll: `live`).
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const L = C.live || null;
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);

    const Live = Meet.live = { state: 'off', stream: null, targets: [], startedPerf: 0, onAir: null };
    const ICONS = { facebook: 'bxl-facebook-circle', youtube: 'bxl-youtube', tiktok: 'bxl-tiktok', custom: 'bx-broadcast' };
    const SIZES = { 720: { w: 1280, h: 720, kbps: 3500 }, 1080: { w: 1920, h: 1080, kbps: 5500 } };
    const AUDIO_KBPS = 128;
    const LOWEST_KBPS = 900;

    Live.mine = () => !!L;
    const windows = (navigator.userAgentData && navigator.userAgentData.platform === 'Windows') || /Windows NT/.test(navigator.userAgent);
    Live.supported = () => windows && 'VideoEncoder' in window && 'AudioEncoder' in window && 'MediaStreamTrackProcessor' in window && !!HTMLCanvasElement.prototype.captureStream;
    Live.running = () => Live.state === 'starting' || Live.state === 'live' || Live.state === 'stopping';
    Live.elapsed = () => (Live.startedPerf ? (performance.now() - Live.startedPerf) / 1000 : 0);

    function setState(state) {
        Live.state = state;
        Meet.emit('live-state', state);
        render();
        badge();
    }

    // ------------------------------------------------------------------
    // Meetly Streamer, on this computer
    // ------------------------------------------------------------------

    const APP_AWAY = 'Meetly Streamer isn’t answering on this computer. Open it here, press Start and try again.';
    const BLOCKED = 'Your browser keeps Meetly away from the apps on this device, so it can’t reach Meetly Streamer. Click the icon at the left of the address bar, allow access to apps on this device (or the local network), and try again.';

    /** May this page reach an app on this computer? Chrome and Edge ask the host the first time: granted | prompt | denied. */
    async function reach() {
        for (const name of ['loopback-network', 'local-network-access']) {
            try {
                return (await navigator.permissions.query({ name })).state;
            } catch (e) { /* this version calls it something else, or does not ask */ }
        }
        return 'granted';
    }

    /** Opens a socket to the app; resolves with it and its first message (hello, ready or error). */
    function dial(port, ticket) {
        return new Promise((resolve, reject) => {
            let ws, done = false;
            const fail = (message) => {
                if (done) return;
                done = true;
                clearTimeout(timer);
                try {
                    if (ws) ws.close();
                } catch (e) { /* never opened */ }
                reject(new Error(message));
            };
            // the browser may be asking the host for permission meanwhile: give them time
            const timer = setTimeout(() => fail(APP_AWAY), 60000);
            try {
                ws = new WebSocket('ws://127.0.0.1:' + port + '/live' + (ticket ? '?ticket=' + encodeURIComponent(ticket) : ''));
            } catch (e) {
                fail(APP_AWAY);
                return;
            }
            ws.binaryType = 'arraybuffer';
            ws.onerror = () => reach().then((state) => fail(state === 'denied' ? BLOCKED : APP_AWAY));
            ws.onclose = () => setTimeout(() => fail('Meetly Streamer closed the connection. Press Start in it and try again.'), 500); // an error says more
            ws.onmessage = (e) => {
                let m = null;
                try {
                    m = JSON.parse(e.data);
                } catch (err) { /* not ours */ }
                if (!m || done) return;
                if (m.type === 'error') {
                    fail(m.message || 'Meetly Streamer could not start the live video.');
                    return;
                }
                done = true;
                clearTimeout(timer);
                ws.onerror = ws.onclose = ws.onmessage = null;
                resolve({ ws, message: m });
            };
        });
    }

    // ------------------------------------------------------------------
    // Encoding the stage
    // ------------------------------------------------------------------

    const b64 = (buf) => {
        const b = buf instanceof ArrayBuffer ? new Uint8Array(buf) : new Uint8Array(buf.buffer, buf.byteOffset, buf.byteLength);
        let s = '';
        for (let i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
        return btoa(s);
    };

    /** An H.264 profile this computer encodes at that size (hardware first), or null. */
    async function videoSettings(size, kbps) {
        for (const codec of size.h > 720 ? ['avc1.640028', 'avc1.4d0028', 'avc1.42e028'] : ['avc1.64001f', 'avc1.4d001f', 'avc1.42e01f']) {
            for (const hardwareAcceleration of ['prefer-hardware', 'no-preference']) {
                const config = {
                    codec, width: size.w, height: size.h, bitrate: kbps * 1000, framerate: 30, hardwareAcceleration,
                    bitrateMode: 'constant', latencyMode: 'realtime', avc: { format: 'avc' },
                };
                try {
                    if ((await VideoEncoder.isConfigSupported(config)).supported) return config;
                } catch (e) { /* not this one */ }
            }
        }
        return null;
    }

    class Feed {
        constructor(ws, size) {
            this.ws = ws;
            this.size = size;
            this.kbps = size.kbps;
            this.avc = null;
            this.aac = null;
            this.sent = null;
            this.stopped = false;
            this.lastKey = -1e9;
            this.problem = null;
        }

        /** Throws when this computer cannot make the picture or the sound. */
        async open() {
            const S = Meet.stage;
            const track = Meet.audio.rec.stream.getAudioTracks()[0];
            this.rate = Meet.audio.ctx.sampleRate;
            this.videoConfig = await videoSettings(this.size, this.kbps);
            if (!this.videoConfig) throw new Error('This computer’s browser cannot make live video at this size. Try 720p, or update Chrome or Edge.');
            this.audioConfig = { codec: 'mp4a.40.2', sampleRate: this.rate, numberOfChannels: 2, bitrate: AUDIO_KBPS * 1000, aac: { format: 'aac' } };
            const sound = await AudioEncoder.isConfigSupported(this.audioConfig).catch(() => ({ supported: false }));
            if (!sound.supported) throw new Error('This browser cannot make live sound (AAC). Use Chrome or Edge on Windows.');

            const broken = (e) => {
                this.problem = e;
                this.onbroken && this.onbroken(e);
            };
            this.video = new VideoEncoder({ output: (chunk, meta) => this.picture(chunk, meta), error: broken });
            this.video.configure(this.videoConfig);
            this.audio = new AudioEncoder({ output: (chunk, meta) => this.sound(chunk, meta), error: broken });
            this.audio.configure(this.audioConfig);
            this.zero = performance.now();
            this.canvasTrack = S.canvas.captureStream(30).getVideoTracks()[0];
            this.audioTrack = track.clone();
            this.pump(new MediaStreamTrackProcessor({ track: this.canvasTrack }).readable.getReader(), (f) => this.frame(f));
            this.pump(new MediaStreamTrackProcessor({ track: this.audioTrack }).readable.getReader(), (d) => this.samples(d));
        }

        async pump(reader, take) {
            try {
                for (;;) {
                    const { value, done } = await reader.read();
                    if (done || this.stopped) {
                        if (value) value.close();
                        break;
                    }
                    take(value);
                }
            } catch (e) {
                if (!this.stopped && this.onbroken) this.onbroken(e);
            }
            reader.cancel().catch(() => null);
        }

        /** Both timelines count from the same moment on this computer's clock, whatever clock the tracks use. */
        ms() {
            return performance.now() - this.zero;
        }

        frame(f) {
            try {
                // an encoder that is behind skips a picture instead of piling them up; so does a full socket
                if (this.video.state !== 'configured' || this.video.encodeQueueSize > 4 || this.ws.bufferedAmount > 8e6) return;
                if (f.displayWidth !== this.size.w || f.displayHeight !== this.size.h) return; // the stage is changing size
                const now = this.ms();
                const key = now - this.lastKey >= 1980;
                if (key) this.lastKey = now;
                const mine = new VideoFrame(f, { timestamp: Math.round(now * 1000) });
                this.video.encode(mine, { keyFrame: key });
                mine.close();
            } finally {
                f.close();
            }
        }

        samples(d) {
            try {
                if (this.audio.state !== 'configured') return;
                // by the number of samples, so the sound is seamless; put right when the two drift apart (a computer that slept)
                const now = this.ms() - d.duration / 1000;
                if (this.heard === undefined || Math.abs(this.heard - now) > 250) this.heard = Math.max(0, now);
                const n = d.numberOfFrames, plane = new Float32Array(n * 2);
                const left = plane.subarray(0, n), right = plane.subarray(n);
                d.copyTo(left, { planeIndex: 0, format: 'f32-planar' });
                if (d.numberOfChannels > 1) d.copyTo(right, { planeIndex: 1, format: 'f32-planar' });
                else right.set(left);
                const mine = new AudioData({ format: 'f32-planar', sampleRate: d.sampleRate, numberOfFrames: n, numberOfChannels: 2, timestamp: Math.round(this.heard * 1000), data: plane });
                this.heard += n / d.sampleRate * 1000;
                this.audio.encode(mine);
                mine.close();
            } finally {
                d.close();
            }
        }

        picture(chunk, meta) {
            const fresh = meta && meta.decoderConfig && meta.decoderConfig.description;
            if (fresh) this.avc = b64(fresh);
            this.send(chunk.type === 'key' ? 1 : 2, chunk);
        }

        sound(chunk, meta) {
            const fresh = meta && meta.decoderConfig && meta.decoderConfig.description;
            if (fresh) this.aac = b64(fresh);
            this.send(3, chunk);
        }

        send(kind, chunk) {
            if (this.stopped || this.ws.readyState !== 1 || !this.avc || !this.aac) return;
            const config = this.avc + this.aac;
            if (config !== this.sent) {
                // the app starts every platform on a keyframe, with the configuration it was made with
                if (kind !== 1) {
                    if (!this.sent) {
                        if (kind === 2) this.lastKey = -1e9; // the sound was not ready for the first one: another soon
                        return;
                    }
                } else {
                    this.sent = config;
                    this.ws.send(JSON.stringify({
                        type: 'config', width: this.size.w, height: this.size.h, fps: 30, videoKbps: this.kbps, audioKbps: AUDIO_KBPS,
                        sampleRate: this.rate, channels: 2, avc: this.avc, aac: this.aac,
                    }));
                }
            }
            const out = new Uint8Array(5 + chunk.byteLength);
            out[0] = kind;
            new DataView(out.buffer).setUint32(1, Math.max(0, Math.round(chunk.timestamp / 1000)));
            chunk.copyTo(out.subarray(5));
            this.ws.send(out);
        }

        /** A new picture bitrate (the same size), from the next keyframe. */
        rateTo(kbps) {
            if (this.stopped || kbps === this.kbps || this.video.state !== 'configured') return;
            this.kbps = kbps;
            this.videoConfig = Object.assign({}, this.videoConfig, { bitrate: kbps * 1000 });
            this.video.configure(this.videoConfig);
            this.lastKey = -1e9;
        }

        close() {
            this.stopped = true;
            for (const t of [this.canvasTrack, this.audioTrack]) if (t) t.stop();
            for (const e of [this.video, this.audio]) {
                try {
                    if (e && e.state !== 'closed') e.close();
                } catch (err) { /* closed by its own error */ }
            }
        }
    }

    // ------------------------------------------------------------------
    // Start and stop
    // ------------------------------------------------------------------

    let ws = null, feed = null, wake = null, calm = 0, leaving = false;

    async function keepAwake() {
        if (!Live.running()) {
            if (wake) wake.release().catch(() => null);
            wake = null;
        } else if (!wake && navigator.wakeLock && document.visibilityState === 'visible') {
            try {
                const lock = await navigator.wakeLock.request('screen');
                lock.addEventListener('release', () => {
                    if (wake === lock) wake = null;
                });
                wake = lock;
                if (!Live.running()) keepAwake();
            } catch (e) { /* a battery saver */ }
        }
    }
    document.addEventListener('visibilitychange', keepAwake);

    /** The recording and the live video share the stage: it goes back to normal when both are over. */
    const recording = () => ['starting', 'recording', 'paused', 'stopping'].includes(Meet.recorder.state);

    /** o: {title, description, privacy, forKids, destinations: [ids], keys, quality} */
    Live.start = async function (o) {
        if (Live.running()) return;
        Live.ending = null;
        Live.stream = null;
        Live.targets = [];
        setState('starting');
        try {
            if (!Live.supported()) throw new Error('Going live works in Chrome or Edge on a Windows computer.');
            await setup();
            if (!setupData || !setupData.app.ready) throw new Error('Open Meetly Streamer on this computer and press Start first.');
            if ((await reach()) === 'prompt') Meet.toast('info', 'Your browser asks to let Meetly reach apps on this device. That is Meetly Streamer: choose Allow.', 'Choose Allow');
            const hello = await dial(setupData.app.port);
            hello.ws.close();

            Meet.audio.resume();
            const S = Meet.stage;
            // a running recording keeps its size: the live video takes the same one
            const size = recording() ? { w: S.W, h: S.H, kbps: SIZES[S.H > 720 ? 1080 : 720].kbps } : SIZES[o.quality] || SIZES[720];
            if (!(await videoSettings(size, size.kbps))) throw new Error('This computer’s browser cannot make live video at this size. Try 720p, or update Chrome or Edge.');

            const begun = (await Studio.api('POST', L.url, Object.assign({ code: C.code }, o))).data;
            Live.stream = begun.stream;
            Live.targets = begun.stream.targets;
            if (!begun.ticket) {
                throw new Error(begun.stream.targets.map((t) => t.name + ': ' + t.error).join(' ') || 'No platform could be started.');
            }
            const app = await dial(begun.port, begun.ticket);
            ws = app.ws;
            ws.onmessage = (e) => {
                try {
                    if (typeof e.data === 'string') hear(JSON.parse(e.data));
                } catch (err) { /* not ours */ }
            };
            ws.onclose = () => over(Live.ending || 'Meetly Streamer closed the connection, so the live video ended.');
            if (!recording()) S.resize(size.w, size.h);
            S.start(true); // keep drawing in a background tab
            feed = new Feed(ws, size);
            feed.onbroken = (e) => {
                console.error('Meet: the live video’s encoder stopped', e);
                over('This computer could not go on making the live video (' + ((e && e.message) || e) + ').');
            };
            await feed.open();
            Live.startedPerf = performance.now();
            calm = 0;
            Meet.setMeta({ live: true }); // everyone sends the host their best picture, as for a recording
            setState('live');
            keepAwake();
            if (leaving) {
                await Live.stop();
                return;
            }
            const failed = Live.targets.filter((t) => t.status === 'failed');
            if (failed.length) Meet.toast('warning', failed.map((t) => t.name + ': ' + t.error).join(' '), 'Not everywhere');
        } catch (e) {
            await end();
            throw e;
        }
    };

    function hear(m) {
        if (m.type !== 'stats' || !Array.isArray(m.targets)) return;
        let behind = 0, trying = 0;
        for (const s of m.targets) {
            const t = Live.targets.find((x) => x.id === s.id);
            if (!t) continue;
            if (s.status !== t.status) {
                if (s.status === 'failed') Meet.toast('error', s.error || 'It stopped taking the live video.', t.name);
                else if (s.status === 'live' && t.status !== 'live') Meet.toast('success', t.name + ' is receiving your live video.', 'Live');
            }
            t.status = s.status;
            t.error = s.error || null;
            t.behindMs = s.behindMs;
            if (s.status === 'live') behind = Math.max(behind, s.behindMs || 0);
            if (s.status !== 'failed' && s.status !== 'ended') trying++;
        }
        if (!trying && Live.state === 'live') {
            Live.stop('No platform is taking the live video any more: ' + Live.targets.filter((t) => t.error).map((t) => t.name + ': ' + t.error).join(' '));
            return;
        }
        adapt(behind);
        renderTargets();
    }

    /** The bitrate follows the slowest platform's upload: down at once, up again slowly. */
    function adapt(behind) {
        if (!feed) return;
        if (behind > 1500) {
            calm = 0;
            if (feed.kbps > LOWEST_KBPS && performance.now() - (feed.changed || 0) > 5000) { // 5 s for the last change to show
                feed.changed = performance.now();
                feed.rateTo(Math.max(LOWEST_KBPS, Math.round(feed.kbps * 0.7)));
                if (!Live.toldSlow) {
                    Live.toldSlow = true;
                    Meet.toast('warning', 'Your upload is slow, so the live picture is a little less sharp for now. Closing other uploads helps.', 'Slow internet');
                }
            }
        } else if (behind < 300) {
            if (++calm >= 45 && feed.kbps < feed.size.kbps) {
                calm = 0;
                feed.changed = performance.now();
                feed.rateTo(Math.min(feed.size.kbps, Math.round(feed.kbps * 1.25)));
            }
        }
    }

    /** The host leaves the room (or it ended): the live video ends too. */
    Live.quit = function () {
        leaving = true;
        return Live.stop();
    };

    /** Ends the live video everywhere. */
    Live.stop = async function (why) {
        if (Live.state !== 'live') return;
        Live.ending = why || '';
        setState('stopping');
        const socket = ws;
        if (feed) feed.close();
        // the app sends what is left, says goodbye to each platform, tells Meetly and then closes
        await new Promise((resolve) => {
            if (!socket || socket.readyState !== 1) return resolve();
            const late = setTimeout(resolve, 8000);
            socket.onclose = () => {
                clearTimeout(late);
                resolve();
            };
            socket.send(JSON.stringify({ type: 'stop' }));
            return undefined;
        });
        await end();
        if (why) Meet.toast('error', why, 'The live video ended');
        else Meet.toast('success', 'The live video has ended on every platform.', 'Live video');
    };

    /** It ended by itself (the app closed, the encoder stopped). */
    function over(why) {
        if (Live.state !== 'live' && Live.state !== 'starting') return;
        if (Live.state === 'starting') return; // Live.start() reports it
        setState('stopping');
        end().then(() => Meet.toast('error', why, 'The live video ended'));
    }

    async function end() {
        if (feed) feed.close();
        feed = null;
        if (ws) {
            ws.onclose = ws.onmessage = null;
            try {
                ws.close();
            } catch (e) { /* closed */ }
        }
        ws = null;
        Live.startedPerf = 0;
        Live.toldSlow = false;
        if (!recording()) Meet.stage.start(false);
        if (Meet.meta().live) Meet.setMeta({ live: false });
        const stream = Live.stream;
        if (stream) {
            try {
                const row = (await Studio.retry(() => Studio.api('POST', L.url + '/' + stream.id + '/stop', {}))).data;
                Live.targets = row.targets;
            } catch (e) { /* the app told Meetly, or meet:prune ends it */ }
        }
        setState('off');
        keepAwake();
    }

    window.addEventListener('beforeunload', (e) => {
        if (!Live.running()) return undefined;
        e.preventDefault();
        e.returnValue = 'You are live: closing this tab ends the live video.';
        return e.returnValue;
    });

    // ------------------------------------------------------------------
    // Studio › Go live
    // ------------------------------------------------------------------

    let setupData = null, loading = null, loadError = null;
    const form = (function () {
        const base = { on: {}, title: '', description: '', privacy: 'public', forKids: false, quality: '720', server: {}, key: {} };
        try {
            const saved = JSON.parse(localStorage.getItem('meet:live') || '{}');
            return Object.assign(base, { on: saved.on || {}, privacy: saved.privacy || 'public', quality: saved.quality || '720' });
        } catch (e) {
            return base;
        }
    })();
    function remember() {
        try {
            localStorage.setItem('meet:live', JSON.stringify({ on: form.on, privacy: form.privacy, quality: form.quality }));
        } catch (e) { /* not kept */ }
    }

    /** What the account can use now (asked when the section opens, and before starting). */
    function setup() {
        if (!loading) {
            loading = Studio.api('GET', L.url).then((r) => {
                setupData = r.data;
                loadError = null;
            }).catch((e) => {
                loadError = e.message;
            }).finally(() => {
                loading = null;
                render();
            });
        }
        return loading;
    }

    const platforms = () => (setupData ? setupData.destinations : []);
    const chosen = () => platforms().filter((d) => form.on[d.id]);

    function targetRow(t) {
        const label = { connecting: 'Connecting…', live: (t.behindMs || 0) > 2500 ? 'Live, but your internet is slow' : 'Live', retrying: 'Connecting again…', failed: t.error || 'Stopped', ended: 'Ended' }[t.status] || t.status;
        return '<div class="mt-live-target is-' + esc(t.status) + '"><i class="bx ' + (ICONS[t.platform] || ICONS.custom) + '"></i><span><b>' + esc(t.name) + '</b><small>' + esc(label) + '</small></span>'
            + (t.watchUrl && t.status !== 'failed' ? '<a class="btn btn-sm btn-outline-light" href="' + esc(t.watchUrl) + '" target="_blank" rel="noopener" title="Open it on ' + esc(t.name) + '"><i class="bx bx-link-external"></i></a>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-live="copy" data-url="' + esc(t.watchUrl) + '" title="Copy its link"><i class="bx bx-copy"></i></button>' : '') + '</div>';
    }

    function appRow() {
        const a = setupData.app;
        if (a.ready) return '<div class="mt-live-app is-ready"><i class="bx bx-check-circle"></i><span>Meetly Streamer is ready' + (a.device ? ' on ' + esc(a.device) : '') + '.</span></div>';
        return '<div class="mt-live-app"><i class="bx bx-desktop"></i><span>' + (a.connected
            ? '<b>Open Meetly Streamer on this computer and press Start.</b> This page notices by itself.'
            : '<b>First, set up Meetly Streamer</b>, the small Windows app that sends your video to the platforms.')
            + '</span><a class="btn btn-sm btn-outline-light" href="' + esc(L.settingsUrl) + '" target="_blank" rel="noopener">' + (a.connected ? 'Help' : 'Set it up') + '</a></div>';
    }

    /** The section's body (meet-ui.js puts it in the Studio). */
    function panel() {
        if (!L.allowed) {
            return '<div class="small text-secondary mb-2">Send this meeting live to your Facebook Page, YouTube channel, TikTok and more, all at once. It comes with the ' + esc(L.planName) + ' plan.</div>'
                + '<a class="btn btn-sm btn-primary w-100" href="' + esc(C.upgradeUrl || L.settingsUrl) + '" target="_blank" rel="noopener"><i class="bx bx-rocket"></i> Upgrade to ' + esc(L.planName) + '</a>';
        }
        if (Live.state === 'live' || Live.state === 'stopping') {
            return '<div class="mt-recstate"><span class="mt-recdot"></span> Live <b id="mtLiveElapsed">' + Meet.fmt(Live.elapsed()) + '</b></div>'
                + '<div id="mtLiveTargets" class="mt-live-targets">' + Live.targets.map(targetRow).join('') + '</div>'
                + '<button type="button" class="btn btn-danger btn-sm w-100 mt-2" data-live="stop"' + (Live.state === 'stopping' ? ' disabled' : '') + '><i class="bx bx-stop"></i> ' + (Live.state === 'stopping' ? 'Ending…' : 'Stop the live video') + '</button>'
                + '<div class="small text-secondary mt-2">Keep this tab and Meetly Streamer open. You can use other windows. Viewers are some seconds behind you.</div>';
        }
        if (!Live.supported()) return '<div class="small text-secondary">Going live needs Chrome or Edge on a Windows computer.</div>';
        if (!setupData) {
            return loadError ? '<div class="small text-secondary mb-2">' + esc(loadError) + '</div><button type="button" class="btn btn-sm btn-outline-light w-100" data-live="retry">Try again</button>'
                : '<div class="small text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Checking…</div>';
        }
        const list = platforms();
        let h = appRow();
        if (!list.length) {
            return h + '<div class="small text-secondary my-2">Then add where you go live: a Facebook Page, a YouTube channel, TikTok or another platform.</div>'
                + '<a class="btn btn-sm btn-primary w-100" href="' + esc(L.settingsUrl) + '" target="_blank" rel="noopener"><i class="bx bx-plus"></i> Add a platform</a>';
        }
        const busy = Live.state === 'starting';
        h += '<div class="mt-live-list">' + list.map((d) => {
            const on = !!form.on[d.id];
            return '<label class="mt-live-place"><input type="checkbox" class="form-check-input" data-live-on="' + d.id + '"' + (on ? ' checked' : '') + '><i class="bx ' + (ICONS[d.platform] || ICONS.custom) + '"></i><span><b>' + esc(d.name) + '</b><small' + (d.error ? ' class="text-warning"' : '') + '>'
                + esc(d.error || (d.askKey ? 'Paste today’s key' : d.kind === 'key' ? d.platformName + ' · stream key' : d.platformName)) + '</small></span></label>'
                + (on && d.askKey ? '<div class="mt-live-key"><input class="form-control form-control-sm" data-live-server="' + d.id + '" value="' + esc(form.server[d.id] !== undefined ? form.server[d.id] : d.server || '') + '" placeholder="Server URL (rtmp://…)" aria-label="' + esc(d.name) + ' server URL" maxlength="500" autocomplete="off" spellcheck="false">'
                    + '<input class="form-control form-control-sm" type="password" data-live-key="' + d.id + '" value="' + esc(form.key[d.id] || '') + '" placeholder="Stream key" aria-label="' + esc(d.name) + ' stream key" maxlength="1000" autocomplete="new-password">'
                    + '<small class="text-secondary">From TikTok’s own LIVE page. It is new for every LIVE.</small></div>' : '');
        }).join('') + '</div>';
        const accounts = chosen().some((d) => d.kind === 'account');
        h += '<label class="form-label small mt-2" for="mtLiveTitle">Title</label><input class="form-control form-control-sm" id="mtLiveTitle" data-live-field="title" maxlength="100" value="' + esc(form.title || Meet.room.title || '') + '">';
        if (accounts) {
            h += '<label class="form-label small mt-2" for="mtLiveText">Description</label><textarea class="form-control form-control-sm" id="mtLiveText" data-live-field="description" rows="2" maxlength="4000" placeholder="Optional">' + esc(form.description) + '</textarea>';
        }
        if (chosen().some((d) => d.privacy)) {
            h += '<div class="input-group input-group-sm mt-2"><label class="input-group-text" for="mtLivePrivacy">On YouTube</label><select class="form-select" id="mtLivePrivacy" data-live-field="privacy">'
                + [['public', 'Public'], ['unlisted', 'Unlisted (only with the link)'], ['private', 'Private (only you)']].map(([v, l]) => '<option value="' + v + '"' + (form.privacy === v ? ' selected' : '') + '>' + l + '</option>').join('') + '</select></div>'
                + '<label class="form-check mt-2 small"><input type="checkbox" class="form-check-input" data-live-field="forKids"' + (form.forKids ? ' checked' : '') + '> <span class="form-check-label">This video is made for kids (YouTube asks)</span></label>';
        }
        h += '<div class="input-group input-group-sm mt-2"><label class="input-group-text" for="mtLiveQuality">Quality</label><select class="form-select" id="mtLiveQuality" data-live-field="quality"' + (recording() ? ' disabled' : '') + '>'
            + '<option value="720"' + (form.quality === '720' ? ' selected' : '') + '>720p (about 4 Mbps upload each)</option><option value="1080"' + (form.quality === '1080' ? ' selected' : '') + '>1080p (about 6 Mbps upload each)</option></select></div>'
            + '<button type="button" class="btn btn-danger btn-sm w-100 mt-2" data-live="start"' + (busy || !setupData.app.ready || !chosen().length ? ' disabled' : '') + '>'
            + (busy ? '<i class="bx bx-loader-alt bx-spin"></i> Starting…' : '<i class="bx bx-broadcast"></i> Go live' + (chosen().length > 1 ? ' on ' + chosen().length + ' places' : '')) + '</button>'
            + '<div class="small text-secondary mt-2">Viewers get the stage with every voice, music and effect, as a recording does. <a href="' + esc(L.settingsUrl) + '" target="_blank" rel="noopener">Platforms and the app</a></div>';
        return h;
    }

    const body = () => document.querySelector('#mtStudio details[data-sec="live"] .mt-sec-body');
    const opened = () => {
        const b = body();
        return !!b && b.parentElement.open && b.offsetParent !== null;
    };
    const typing = (el) => !!el && (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || (el.tagName === 'INPUT' && el.type !== 'checkbox'));
    let shown = null;
    function render(force) {
        const b = L && body();
        if (!b) return;
        const a = document.activeElement;
        if (!force && b.contains(a) && typing(a)) return;
        const html = panel();
        if (html === shown && b.childElementCount) return;
        b.innerHTML = shown = html;
    }
    function renderTargets() {
        const el = $('mtLiveTargets');
        if (!el) return;
        const html = Live.targets.map(targetRow).join('');
        if (html !== el.dataset.sig) {
            el.innerHTML = html;
            el.dataset.sig = html;
        }
    }

    async function go() {
        const places = chosen();
        const people = Math.max(0, Meet.people.size - 1);
        if (!places.length) return;
        const keys = {};
        for (const d of places.filter((p) => p.askKey)) {
            const server = (form.server[d.id] !== undefined ? form.server[d.id] : d.server || '').trim(), key = (form.key[d.id] || '').trim();
            if (!server || !key) {
                Meet.toast('warning', 'Paste the server URL and stream key from TikTok’s LIVE page.', d.name);
                return;
            }
            keys[d.id] = { server, key };
        }
        const title = (form.title || Meet.room.title || '').trim();
        if (!title) {
            Meet.toast('warning', 'Give the live video a title.');
            return;
        }
        if (!(await Meet.ask({
            title: 'Go live now?',
            body: 'Your stage goes live on ' + places.map((d) => d.name + (d.kind === 'account' ? ' (' + d.platformName + ')' : '')).join(', ') + '.'
                + '\n\n' + (people ? 'The ' + people + ' other ' + (people > 1 ? 'people' : 'person') + ' here will see a LIVE sign. ' : '') + 'Whoever is on the stage is seen and heard by your viewers.',
            ok: 'Go live', danger: true,
        }))) return;
        remember();
        try {
            await Live.start({
                title: title.slice(0, 100), description: form.description.trim(), privacy: form.privacy, forKids: form.forKids, quality: form.quality,
                destinations: places.map((d) => d.id), keys,
            });
            Object.keys(form.key).forEach((k) => delete form.key[k]); // TikTok's is used up
        } catch (e) {
            Meet.toast('error', e.message, 'You are not live');
            await setup();
        }
    }

    async function askStop() {
        if (Live.state !== 'live') return;
        if (await Meet.ask({ title: 'Stop the live video?', body: 'It ends on every platform. Your meeting goes on.', ok: 'Stop the live video', danger: true })) await Live.stop();
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-live]');
        if (!b || !L) return;
        const a = b.dataset.live;
        if (a === 'start') go();
        else if (a === 'stop') askStop();
        else if (a === 'retry') {
            loadError = null;
            setup();
            render(true);
        } else if (a === 'copy') {
            navigator.clipboard.writeText(b.dataset.url).then(() => Meet.toast('success', 'Link copied.'), () => Meet.toast('error', 'The link could not be copied.'));
        }
    });
    document.addEventListener('input', (e) => {
        const d = e.target.dataset || {};
        if (d.liveServer) form.server[d.liveServer] = e.target.value;
        else if (d.liveKey) form.key[d.liveKey] = e.target.value;
        else if (d.liveField && e.target.type !== 'checkbox') form[d.liveField] = e.target.value;
    });
    document.addEventListener('change', (e) => {
        const d = e.target.dataset || {};
        if (d.liveOn) {
            if (e.target.checked && setupData && chosen().length >= setupData.max) {
                e.target.checked = false;
                Meet.toast('warning', 'You can go live on up to ' + setupData.max + ' places at once.');
                return;
            }
            if (e.target.checked) form.on[d.liveOn] = 1;
            else delete form.on[d.liveOn];
            remember();
            render(true);
        } else if (d.liveField === 'forKids') {
            form.forKids = e.target.checked;
        } else if (d.liveField) {
            remember();
        }
    });
    // opened: what can be used now; while the app is not ready (or nothing is added yet), looked at again every few seconds
    document.addEventListener('toggle', (e) => {
        if (L && L.allowed && e.target.dataset && e.target.dataset.sec === 'live' && e.target.open && !Live.running()) setup();
    }, true);
    if (L && L.allowed) {
        setInterval(() => {
            if (!Live.running() && opened() && document.visibilityState === 'visible' && (!setupData || !setupData.app.ready || !setupData.destinations.length)) setup();
        }, 5000);
        window.addEventListener('focus', () => {
            if (!Live.running() && opened()) setup(); // back from the settings page
        });
    }

    // ------------------------------------------------------------------
    // The LIVE badge (everyone) and the bar's button (the owner)
    // ------------------------------------------------------------------

    let told = false;
    function badge() {
        const el = $('mtLiveBadge');
        if (!el) return;
        const on = Live.state === 'live' || !!Live.onAir;
        el.hidden = !on;
        if (on) {
            const names = Live.state === 'live' ? Live.targets.filter((t) => t.status !== 'failed' && t.status !== 'ended').map((t) => t.name) : Live.onAir.on;
            el.title = names.length ? 'Live on ' + names.join(', ') : 'Live on other platforms';
        }
        const b = $('mtLiveBtn');
        if (b) {
            b.classList.toggle('mt-recording', Live.state === 'live');
            b.querySelector('span').textContent = Live.state === 'live' ? Meet.fmt(Live.elapsed()) : Live.state === 'starting' ? 'Starting…' : Live.state === 'stopping' ? 'Ending…' : 'Go live';
        }
        const t = $('mtLiveElapsed');
        if (t) t.textContent = Meet.fmt(Live.elapsed());
    }
    setInterval(() => (Live.state === 'live' ? badge() : null), 500);
    Meet.on('on-air', (air) => {
        Live.onAir = air;
        badge();
        if (air && !told && !Live.running()) {
            told = true;
            Meet.toast('warning', 'This meeting is live' + (air.on.length ? ' on ' + air.on.join(', ') : '') + '. People outside it can watch.', 'LIVE');
        }
        if (!air) told = false;
    });

    Live.panel = panel;
    Live.askStop = askStop;
})();
