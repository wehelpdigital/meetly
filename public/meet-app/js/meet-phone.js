/*
 * Meetly meeting room: showing your phone's screen (window.Meet.phone).
 *
 * An Android phone on a USB cable: the browser opens its USB debugging
 * (meet-adb.js, WebUSB: Chrome and Edge on a computer), sends it a small
 * screen helper (vendor/scrcpy: the scrcpy server, Apache 2.0) and starts
 * it. The helper sends the screen as H.264 and, on Android 11 or newer, the
 * phone's sound as raw 48 kHz stereo; this page decodes the picture
 * (WebCodecs) onto a canvas and plays the sound through Web Audio. Both
 * become one of my screens (Meet.media.screens, kind 'screen', phone: 1),
 * so everyone sees it, scenes and the recording take it, and Expand works.
 *
 * The helper's protocol (scrcpy 5.1, "forward" tunnel: we connect to its
 * socket localabstract:scrcpy_<scid>), all numbers big-endian:
 *   video socket: a dummy byte, the phone's name (64 bytes), the codec
 *     ("h264"), then packets: a session packet (12 bytes, first bit set:
 *     width and height; a new one when the phone turns) or a media packet
 *     (8 bytes: flags config / key frame and the PTS, 4 bytes: size, then
 *     the data; the config packet holds the SPS and PPS);
 *   audio socket: the codec ("raw", or 0 when the phone can't share its
 *     sound), then media packets.
 * Closing the shell stream that started the helper stops it; it puts the
 * phone's settings back (stay awake while plugged in) by itself.
 *
 * An iPhone can't do this in a browser: on a Mac, QuickTime Player shows
 * its screen in a window (File › New Movie Recording, pick the iPhone),
 * and that window is shared as a phone. In a scene, a "Phone screen" source
 * draws someone's phone in a phone frame that fits its box, turning with it.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const ADB = Meet && Meet.adb;
    const M = Meet && Meet.media;
    const S = Meet && Meet.stage;
    const SC = Meet && Meet.scenes;
    if (!ADB || !M || !S) return;

    const SERVER = '5.1';
    const SERVER_PATH = '/data/local/tmp/meetly-scrcpy-' + SERVER + '.jar';
    const meta = document.querySelector('meta[name="meet-phone-server"]');
    const SERVER_URL = meta ? meta.content : '/meet-app/vendor/scrcpy/scrcpy-server-v' + SERVER + '.jar';
    const CODEC_H264 = 0x68323634;
    const CODEC_RAW = 0x00726177;
    const PREF = 'meet:phone';

    const PH = Meet.phone = { mirror: null };
    PH.supported = () => ADB.supported() && typeof window.VideoDecoder === 'function';
    /** A computer: a phone or a tablet can't take a phone on a cable. */
    PH.offer = () => !/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent) && !(/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
    const isMac = () => /Macintosh|Mac OS X/.test(navigator.userAgent) && !(navigator.maxTouchPoints > 1);

    function prefs() {
        try {
            return Object.assign({ sound: true, hear: true }, JSON.parse(localStorage.getItem(PREF) || '{}'));
        } catch (e) {
            return { sound: true, hear: true };
        }
    }
    function savePrefs(p) {
        try {
            localStorage.setItem(PREF, JSON.stringify(p));
        } catch (e) { /* not kept */ }
    }

    const u32 = (b, at) => ((b[at] << 24) | (b[at + 1] << 16) | (b[at + 2] << 8) | b[at + 3]) >>> 0;
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const fail = (message, code) => Object.assign(new Error(message), { code });

    let serverBytes = null;
    /** The helper's file (fetched once per visit). */
    function serverFile() {
        if (!serverBytes) {
            serverBytes = fetch(SERVER_URL, { credentials: 'same-origin' }).then((r) => {
                if (!r.ok) throw new Error('The phone helper could not be downloaded (' + r.status + ').');
                return r.arrayBuffer();
            }).then((b) => new Uint8Array(b));
            serverBytes.catch(() => (serverBytes = null));
        }
        return serverBytes;
    }

    /** "avc1.PPCCLL" from the first SPS of Annex B bytes (profile, constraints, level). */
    function avcCodec(bytes) {
        for (let i = 0; i + 6 < bytes.length; i++) {
            if (bytes[i] === 0 && bytes[i + 1] === 0 && bytes[i + 2] === 1 && (bytes[i + 3] & 0x1f) === 7) {
                const h = (x) => x.toString(16).padStart(2, '0');
                return 'avc1.' + h(bytes[i + 4]) + h(bytes[i + 5]) + h(bytes[i + 6]);
            }
        }
        return 'avc1.640028';
    }
    PH.avcCodec = avcCodec;

    // ------------------------------------------------------------------
    // One phone on the stage
    // ------------------------------------------------------------------

    class Mirror {
        constructor(conn, opts) {
            this.conn = conn;
            this.opts = opts || {};
            this.stopped = false;
            this.log = '';
            this.frames = 0;
            this.canvas = document.createElement('canvas');
            this.canvas.width = 2;
            this.canvas.height = 2;
            this.g = this.canvas.getContext('2d', { alpha: false });
            this.name = conn.model || 'Phone';
            this.size = [0, 0];
        }

        /** Sends the helper, starts it, connects to it; resolves once the first picture is in (or after a while). */
        async start() {
            const jar = await serverFile();
            await this.conn.push(SERVER_PATH, jar, 0o100644);
            const scid = (crypto.getRandomValues(new Uint32Array(1))[0] & 0x7fffffff).toString(16).padStart(8, '0');
            const sound = !!this.opts.sound;
            const args = [SERVER, 'scid=' + scid, 'log_level=info', 'tunnel_forward=true', 'control=false', 'video_codec=h264',
                'max_size=1920', 'max_fps=60', 'video_bit_rate=8000000', 'video_codec_options=i-frame-interval:int=3', 'stay_awake=true', 'audio=' + sound];
            if (sound) args.push('audio_codec=raw', 'audio_source=output');
            this.shell = await this.conn.open('shell:CLASSPATH=' + SERVER_PATH + ' app_process / com.genymobile.scrcpy.Server ' + args.join(' '));
            this.readLog();
            const socket = 'localabstract:scrcpy_' + scid;
            const video = await this.socket(socket);
            const audio = sound ? await this.socket(socket) : null;
            this.video = new ADB.Reader(video);
            // the first socket: a dummy byte, then the phone's name
            await this.video.exactly(1);
            const name = await this.video.exactly(64);
            const end = name.indexOf(0);
            const named = new TextDecoder().decode(name.subarray(0, end < 0 ? 64 : end)).trim();
            if (named) this.name = named;
            const codec = u32(await this.video.exactly(4), 0);
            if (codec !== CODEC_H264) throw fail('The phone could not start sharing its screen' + (codec === 1 ? ' (its video encoder refused).' : '.') + this.logTail(), 'helper');
            let withSound = false;
            if (audio) {
                this.audio = new ADB.Reader(audio);
                const id = await Promise.race([this.audio.exactly(4).then((b) => u32(b, 0)), wait(5000).then(() => -1)]);
                withSound = id === CODEC_RAW;
                if (!withSound) audio.close();
                this.noSound = !withSound;
            }
            const track = this.canvas.captureStream().getVideoTracks()[0];
            if ('contentHint' in track) track.contentHint = 'detail';
            const tracks = [track];
            if (withSound) tracks.push(this.makeSound());
            this.stream = new MediaStream(tracks);
            const first = new Promise((resolve) => (this.firstFrame = resolve));
            this.pumpVideo();
            if (withSound) this.pumpSound();
            await Promise.race([first, wait(6000)]);
            if (this.stopped) throw fail('Cancelled.', 'cancelled');
        }

        /** The helper's socket, once it listens (it takes a moment to start). */
        async socket(name) {
            for (let i = 0; i < 80; i++) {
                if (this.stopped) throw fail('Cancelled.', 'cancelled');
                if (this.shellEnded) break;
                try {
                    return await this.conn.open(name);
                } catch (e) {
                    if (e.code !== 'refused') throw e;
                }
                await wait(100);
            }
            throw fail('The phone’s screen helper did not start.' + this.logTail(), 'helper');
        }
        async readLog() {
            const text = new TextDecoder();
            for (let c = await this.shell.read(); c; c = await this.shell.read()) this.log = (this.log + text.decode(c, { stream: true })).slice(-4000);
            this.shellEnded = true;
            if (!this.stopped && this.stream) this.fail(fail('The phone’s screen helper stopped.' + this.logTail(), 'helper'));
        }
        logTail() {
            const lines = this.log.split(/\r?\n/).map((l) => l.trim()).filter((l) => /error|exception|fail|denied/i.test(l));
            return lines.length ? ' (' + lines.slice(-2).join(' ').replace(/^\[server\]\s*/i, '').slice(0, 300) + ')' : '';
        }

        async pumpVideo() {
            try {
                for (;;) {
                    const h = await this.video.exactly(12);
                    if (h[0] & 0x80) {
                        this.size = [u32(h, 4), u32(h, 8)];
                        continue;
                    }
                    const data = await this.video.exactly(u32(h, 8));
                    if (h[0] & 0x40) {
                        this.configure(data);
                        continue;
                    }
                    this.decode(data, !!(h[0] & 0x20), (u32(h, 0) & 0x1fffffff) * 4294967296 + u32(h, 4));
                }
            } catch (e) {
                this.fail(e);
            }
        }
        configure(cfg) {
            if (this.stopped) return;
            if (!this.decoder || this.decoder.state === 'closed') {
                this.decoder = new VideoDecoder({
                    output: (frame) => this.paint(frame),
                    error: (e) => this.fail(new Error('The phone’s picture could not be shown here (' + ((e && e.message) || e) + ').')),
                });
            } else {
                this.decoder.reset();
            }
            this.decoder.configure({ codec: avcCodec(cfg), optimizeForLatency: true });
            this.cfg = cfg;
            this.needKey = true;
        }
        decode(data, key, pts) {
            const d = this.decoder;
            if (this.stopped || !d || d.state !== 'configured') return;
            // a slow computer that fell behind waits for the next key frame
            if (d.decodeQueueSize > 24 && !key) this.needKey = true;
            if (this.needKey) {
                if (!key) return;
                this.needKey = false;
                data = ADB.concat(this.cfg, data);
            }
            d.decode(new EncodedVideoChunk({ type: key ? 'key' : 'delta', timestamp: pts, data }));
        }
        paint(frame) {
            if (!this.stopped) {
                const w = frame.displayWidth, h = frame.displayHeight;
                if (this.canvas.width !== w || this.canvas.height !== h) {
                    this.canvas.width = w;
                    this.canvas.height = h;
                }
                this.g.drawImage(frame, 0, 0, w, h);
                this.frames++;
                if (this.firstFrame) {
                    this.firstFrame();
                    this.firstFrame = null;
                }
            }
            frame.close();
        }

        /** The phone's sound: into a track for the meeting, and (when wanted) to my speakers. */
        makeSound() {
            const A = Meet.audio;
            const ctx = A.init();
            A.resume();
            this.ctx = ctx;
            this.dest = ctx.createMediaStreamDestination();
            this.gain = ctx.createGain();
            this.gain.connect(this.dest);
            this.hear = ctx.createGain();
            this.hear.gain.value = prefs().hear ? 1 : 0;
            this.gain.connect(this.hear).connect(A.out);
            this.at = 0;
            return this.dest.stream.getAudioTracks()[0];
        }
        async pumpSound() {
            try {
                for (;;) {
                    const h = await this.audio.exactly(12);
                    const data = await this.audio.exactly(u32(h, 8));
                    if (!(h[0] & 0x40)) this.play(data);
                }
            } catch (e) { /* the sound ended: the picture goes on */ }
        }
        /** 16-bit little-endian stereo at 48 kHz, played back to back with a small cushion. */
        play(pcm) {
            if (this.stopped || !this.ctx || pcm.length < 4) return;
            const n = pcm.length >> 2;
            const buf = this.ctx.createBuffer(2, n, 48000);
            const l = buf.getChannelData(0), r = buf.getChannelData(1);
            const v = new DataView(pcm.buffer, pcm.byteOffset, n * 4);
            for (let i = 0; i < n; i++) {
                l[i] = v.getInt16(i * 4, true) / 32768;
                r[i] = v.getInt16(i * 4 + 2, true) / 32768;
            }
            const src = this.ctx.createBufferSource();
            src.buffer = buf;
            src.connect(this.gain);
            const now = this.ctx.currentTime;
            if (this.at < now + 0.02 || this.at > now + 0.35) this.at = now + 0.08; // start, or catch up when it lags
            src.start(this.at);
            this.at += buf.duration;
        }
        setHear(on) {
            if (this.hear) this.hear.gain.setTargetAtTime(on ? 1 : 0, this.ctx.currentTime, 0.03);
        }

        fail(e) {
            if (this.stopped) return;
            this.stop();
            if (this.onEnd) this.onEnd(e);
        }
        stop() {
            if (this.stopped) return;
            this.stopped = true;
            try {
                if (this.decoder && this.decoder.state !== 'closed') this.decoder.close();
            } catch (e) { /* closed */ }
            if (this.stream) this.stream.getTracks().forEach((t) => t.stop());
            try {
                if (this.gain) this.gain.disconnect();
                if (this.hear) this.hear.disconnect();
            } catch (e) { /* gone */ }
            this.conn.close();
            if (this.firstFrame) this.firstFrame();
        }
    }

    // ------------------------------------------------------------------
    // Connecting, with a small card that says what is happening
    // ------------------------------------------------------------------

    let busy = null;
    let cardEl = null;
    const STEPS = {
        pick: ['bx-mobile', 'Pick your phone in the list', 'It must be plugged in and unlocked, with USB debugging on.'],
        open: ['bx-loader-alt bx-spin', 'Opening your phone…', ''],
        allow: ['bx-mobile-vibration', 'Tap “Allow” on your phone', 'Your phone asks “Allow USB debugging?”. Unlock it if you don’t see the question.'],
        start: ['bx-loader-alt bx-spin', 'Starting your phone’s screen…', 'This takes a few seconds.'],
    };
    function card(step, text) {
        if (!step) {
            if (cardEl) cardEl.hidden = true;
            return;
        }
        if (!cardEl) {
            cardEl = document.createElement('div');
            cardEl.className = 'mt-phone-card';
            cardEl.id = 'mtPhoneCard';
            cardEl.setAttribute('role', 'status');
            cardEl.setAttribute('aria-live', 'polite');
            document.body.appendChild(cardEl);
            cardEl.addEventListener('click', (e) => {
                const b = e.target.closest('[data-phone]');
                if (!b) return;
                if (b.dataset.phone === 'cancel' && busy) busy.abort();
                if (b.dataset.phone === 'retry') PH.open();
                if (b.dataset.phone === 'retry' || b.dataset.phone === 'close') card(null);
            });
        }
        const error = step === 'error';
        const [icon, title, hint] = error ? ['bx-error-circle', 'Your phone isn’t showing', text] : STEPS[step];
        cardEl.classList.toggle('is-error', error);
        cardEl.innerHTML = '<i class="bx ' + icon + '"></i><div class="mt-phone-card-text"><strong>' + Meet.esc(title) + '</strong>' + (hint ? '<span>' + Meet.esc(hint) + '</span>' : '') + '</div>'
            + (error ? '<button type="button" class="btn btn-sm btn-primary" data-phone="retry">Try again</button><button type="button" class="mt-icon-btn" data-phone="close" aria-label="Close"><i class="bx bx-x"></i></button>'
                : '<button type="button" class="btn btn-sm btn-outline-light" data-phone="cancel">Cancel</button>');
        cardEl.dataset.step = step;
        cardEl.hidden = false;
    }

    /** What went wrong, in words for the person holding the phone. */
    function explain(e) {
        const m = String((e && e.message) || e || '');
        if (e && e.name === 'SecurityError') {
            return /win/i.test(navigator.platform || navigator.userAgent)
                ? 'Windows didn’t let the browser open the phone. Install the Google USB Driver (or your phone maker’s USB driver), plug the phone in again and try again.'
                : 'The browser wasn’t allowed to open the phone. Plug it in again and try again.';
        }
        if ((e && (e.name === 'NetworkError' || e.name === 'InvalidStateError')) || /claim|busy|in use/i.test(m)) {
            return 'Another app is using your phone’s USB debugging (adb, Android Studio, scrcpy or a phone manager). Close it, or run “adb kill-server”, then try again.';
        }
        if (e && e.code === 'not-adb') return 'That device doesn’t have USB debugging on. Turn it on in the phone’s Developer options, then try again.';
        if (e && e.code === 'auth-timeout') return 'Your phone didn’t allow the connection. Unlock it, tap Allow when it asks “Allow USB debugging?”, then try again.';
        return m || 'Something went wrong.';
    }

    /** Connects to a phone and puts its screen on the stage. opts: {sound}. */
    PH.connect = async function (opts) {
        if (busy || PH.mirror) return;
        const ctl = new AbortController();
        busy = ctl;
        let authTimer = null;
        let mirror = null;
        try {
            card('pick');
            const known = await ADB.known();
            const device = known.length === 1 ? known[0] : await ADB.pick();
            if (ctl.signal.aborted) throw fail('Cancelled.', 'cancelled');
            card('open');
            const conn = await ADB.connect(device, {
                signal: ctl.signal,
                name: 'LemonJuice@' + location.hostname,
                onAuth: () => {
                    card('allow');
                    authTimer = setTimeout(() => {
                        ctl.timedOut = true;
                        ctl.abort();
                    }, 90000);
                },
            });
            clearTimeout(authTimer);
            card('start');
            mirror = new Mirror(conn, opts);
            ctl.signal.addEventListener('abort', () => mirror.stop());
            conn.closed.then((why) => mirror.fail(why));
            await mirror.start();
            publish(mirror, device);
            card(null);
            Meet.toast('success', mirror.name + ' is on the stage.' + (opts && opts.sound && mirror.noSound ? ' Its sound can’t be shared (that needs Android 11 or newer).' : ''), 'Your phone');
        } catch (e) {
            clearTimeout(authTimer);
            if (mirror) mirror.stop();
            if (ctl.timedOut) card('error', explain({ code: 'auth-timeout' }));
            else if ((e && e.name === 'NotFoundError') || (e && e.code === 'cancelled') || ctl.signal.aborted) card(null);
            else card('error', explain(e));
        } finally {
            busy = null;
        }
    };

    function publish(mirror, device) {
        const item = { id: mirror.stream.id, stream: mirror.stream, kind: 'screen', phone: 1, label: mirror.name, onStop: () => mirror.stop() };
        mirror.item = item;
        mirror.device = device;
        PH.mirror = mirror;
        mirror.onEnd = (e) => {
            M.stopScreen(item.id);
            if (e && e.code !== 'closed') Meet.toast('warning', 'Your phone stopped showing: ' + explain(e));
        };
        M.addScreen(item);
        Meet.emit('phone', mirror);
    }
    Meet.on('local-screens', (list) => {
        if (PH.mirror && !list.some((s) => s === PH.mirror.item)) {
            PH.mirror = null;
            Meet.emit('phone', null);
        }
    });
    if (navigator.usb && navigator.usb.addEventListener && Meet.adb && Meet.adb.supported()) {
        navigator.usb.addEventListener('disconnect', (e) => {
            if (PH.mirror && e.device === PH.mirror.device) PH.mirror.fail(fail('The phone was unplugged.', 'unplugged'));
        });
    }
    /** Hear the phone's sound on this computer (it is in the meeting either way). */
    PH.setHear = function (on) {
        const p = prefs();
        p.hear = !!on;
        savePrefs(p);
        if (PH.mirror) PH.mirror.setHear(!!on);
    };

    // ------------------------------------------------------------------
    // The questions: which phone, how to turn USB debugging on, iPhones
    // ------------------------------------------------------------------

    const ANDROID = '1. Turn on USB debugging (once): Settings › About phone › tap “Build number” 7 times, then Settings › System › Developer options › turn on “USB debugging”.\n'
        + '2. Plug the phone into this computer with a USB cable and unlock it.\n'
        + '3. Click Connect, pick your phone, then tap Allow on the phone.\n\n'
        + 'Close adb, Android Studio or scrcpy first if you use them: only one app at a time can talk to the phone.';

    /** Shows the steps and connects (or, when a phone is already showing, offers to stop it). */
    PH.open = async function () {
        if (PH.mirror) {
            const pick = await Meet.ask({ title: 'Your phone is on the stage', body: PH.mirror.name + ' is showing now.', choices: [{ value: 'stop', label: 'Stop showing it', cls: 'btn-danger' }], cancel: 'Keep it' });
            if (pick === 'stop' && PH.mirror) M.stopScreen(PH.mirror.item.id);
            return;
        }
        if (busy) return;
        if (!PH.supported()) {
            const pick = await Meet.ask({
                title: 'Show your phone',
                body: 'Showing an Android phone by USB cable works in Chrome or Microsoft Edge on a computer. Open this meeting in one of them to show your phone.',
                choices: [{ value: 'iphone', label: 'I have an iPhone', cls: 'btn-outline-light' }],
                cancel: 'OK',
            });
            if (pick === 'iphone') iphone();
            return;
        }
        const p = prefs();
        const check = { label: 'Include the phone’s sound', checked: p.sound, hint: 'Android 11 or newer. The phone goes quiet and its sound plays in the meeting.' };
        const pick = await Meet.ask({
            title: 'Show your Android phone',
            body: ANDROID,
            check,
            choices: [{ value: 'iphone', label: 'I have an iPhone', cls: 'btn-outline-light' }, { value: 'go', label: 'Connect', cls: 'btn-primary' }],
        });
        p.sound = !!check.checked;
        savePrefs(p);
        if (pick === 'iphone') return iphone();
        if (pick === 'go') PH.connect({ sound: p.sound });
    };

    async function iphone() {
        const mac = isMac();
        const pick = await Meet.ask({
            title: 'Show your iPhone',
            body: mac
                ? '1. Plug the iPhone into this Mac and unlock it.\n2. Open QuickTime Player and choose File › New Movie Recording.\n3. Click the small arrow next to the record button and pick your iPhone.\n\nThen click “Share the QuickTime window” and pick that window. It shows as your phone; in a scene, the Phone screen source puts it in a phone frame.'
                : 'Over a cable, an iPhone’s screen can only be shown from a Mac (with QuickTime Player).\n\nOn this computer, an app that mirrors the iPhone into a window (an AirPlay receiver) works too: open it, then share its window here as your phone.',
            choices: [{ value: 'share', label: mac ? 'Share the QuickTime window' : 'Share a window as my phone', cls: 'btn-primary' }],
        });
        if (pick !== 'share') return;
        try {
            await M.startScreen({ phone: 1, label: 'iPhone' });
        } catch (e) {
            if (e && e.name !== 'NotAllowedError') Meet.toast('error', 'Sharing did not start: ' + e.message);
        }
    }

    // ------------------------------------------------------------------
    // The scene source: someone's phone, in a phone frame that fits its box
    // ------------------------------------------------------------------

    function phonesOf(f, who) {
        if (!f.all) {
            f.all = S.sources({ all: true });
            f.byKey = new Map(f.all.map((s) => [s.key, s]));
        }
        return f.all.filter((s) => s.kind === 'screen' && s.phone && (!who || s.key.indexOf('screen:' + who + ':') === 0));
    }

    /** The screen (cropped) contained in the box with a frame around it: {outer, x, y, w, h, bz, r}. */
    function phoneRect(sw, sh, box, crop, frame) {
        let cw = sw, ch = sh;
        if (crop) {
            cw = sw * Math.max(0.02, 1 - (+crop[0] || 0) - (+crop[2] || 0));
            ch = sh * Math.max(0.02, 1 - (+crop[1] || 0) - (+crop[3] || 0));
        }
        const b = frame ? 0.045 : 0;
        const m = Math.min(cw, ch);
        const s = Math.min(box[2] / (cw + 2 * b * m), box[3] / (ch + 2 * b * m));
        const w = cw * s, h = ch * s, bz = b * m * s;
        const ox = box[0] + (box[2] - w - 2 * bz) / 2, oy = box[1] + (box[3] - h - 2 * bz) / 2;
        return { outer: [ox, oy, w + 2 * bz, h + 2 * bz], x: ox + bz, y: oy + bz, w, h, bz, r: Math.min(w, h) * 0.085 };
    }
    PH.phoneRect = phoneRect;

    function drawPhone(g, it, box, ctx) {
        const f = ctx.f;
        const src = phonesOf(f, it.who)[Number(it.i) || 0];
        const [sw, sh] = src && src.el ? S.dims(src.el) : [0, 0];
        if (!sw || !sh) {
            f.missing.add(it.id);
            return;
        }
        const frame = it.fr !== 0;
        const p = phoneRect(sw, sh, box, it.crop, frame);
        const [ox, oy, ow, oh] = p.outer;
        g.save();
        if (it.sh) {
            g.shadowColor = 'rgba(0,0,0,.5)';
            g.shadowBlur = Math.round(S.W / 55);
            g.shadowOffsetY = Math.round(S.W / 240);
        }
        S.rr(g, ox, oy, ow, oh, p.r + p.bz);
        g.fillStyle = frame ? '#0c0e13' : '#000';
        g.fill();
        g.restore();
        if (frame) {
            g.save();
            S.rr(g, ox + 0.5, oy + 0.5, ow - 1, oh - 1, p.r + p.bz);
            g.strokeStyle = 'rgba(255,255,255,.18)';
            g.lineWidth = Math.max(1, p.bz * 0.14);
            g.stroke();
            g.restore();
        }
        g.save();
        S.rr(g, p.x, p.y, p.w, p.h, p.r);
        g.clip();
        S.drawFit(g, src.el, p.x, p.y, p.w, p.h, 'contain', it.crop);
        g.restore();
        SC.noteDrawn(f, src, p.outer);
    }

    if (SC && SC.register) {
        SC.register('phone', {
            label: 'Phone screen',
            icon: 'bx-mobile',
            add: true,
            waiting: 'waiting for someone to show a phone',
            defaults: () => ({ x: 0.62, y: 0.04, w: 0.34, h: 0.92, sh: 1 }),
            draw: drawPhone,
            props(it, H) {
                const people = S.sources({ all: true }).filter((s) => s.kind === 'cam').map((s) => [s.key, s.self ? s.name + ' (you)' : s.name || 'Guest']);
                const opts = [['', 'Anyone’s']].concat(people);
                if (it.who && !people.some(([k]) => k === it.who)) opts.push([it.who, (it.nm || 'Someone') + ' (not here now)']);
                const c = it.crop || [0, 0, 0, 0];
                let h = H.select('who', 'Whose phone', it.who || '', opts) + H.num('i', 'Which one (1 = first)', (Number(it.i) || 0) + 1, 1, 9)
                    + H.check('fr', 'Phone frame', it.fr !== 0) + H.check('sh', 'Shadow', !!it.sh)
                    + '<div class="mt-pro-sub">Crop (% off each side)</div><div class="mt-pro-grid">' + H.num('crop0', 'Left', Math.round(c[0] * 100), 0, 45) + H.num('crop1', 'Top', Math.round(c[1] * 100), 0, 45) + H.num('crop2', 'Right', Math.round(c[2] * 100), 0, 45) + H.num('crop3', 'Bottom', Math.round(c[3] * 100), 0, 45) + '</div>'
                    + '<div class="mt-pro-note">The phone fits inside the box and turns with the phone.</div>';
                if (PH.offer()) h += '<button type="button" class="btn btn-sm btn-outline-light w-100 mt-2" data-pro="phone-show"><i class="bx bx-mobile"></i>' + (PH.mirror ? 'My phone is showing' : 'Show my phone') + '</button>';
                return h;
            },
            setField(it, key, raw, checked) {
                if (key !== 'fr') return;
                if (checked) delete it.fr;
                else it.fr = 0;
            },
            action(name) {
                if (name === 'phone-show') PH.open();
            },
        });
    }
    Meet.on('phone', () => {
        if (Meet.studio && Meet.studio.renderProps) Meet.studio.renderProps();
    });
})();
