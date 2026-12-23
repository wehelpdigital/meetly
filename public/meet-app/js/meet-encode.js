/*
 * Meetly meeting room: the stage as compressed video and sound, made with
 * WebCodecs (H.264 and AAC; the same picture and mix as the recording). Used
 * by meet-live.js (sent to Facebook, YouTube... through Meetly Streamer) and
 * meet-cast.js (a webinar for its audience); both may run at once, each with
 * its own encoder, and next to a recording.
 *
 *   Meet.canEncode()             can this browser make live video at all (Chrome, Edge)
 *   Meet.canCast()               can it make a webinar's video (Chrome, Edge, Firefox, Safari)
 *   Meet.h264(size, kbps)        the settings for {w, h} at that bitrate, or null
 *   new Meet.StageEncoder(size)  size: {w, h, kbps}; then
 *     .ownSound = true           (before open) the subclass makes the sound itself: .rawSound(plane, n, rate, timestamp)
 *     .nativeSound()             does the browser make AAC itself
 *     .open()                    starts (throws when this computer can't)
 *     .picture(chunk, meta)      } each piece of video and sound, for the subclass to send;
 *     .sound(chunk, meta)        } times count from the same moment for both
 *     .full()                    true: skip pictures, what is made can't leave fast enough
 *     .onbroken(error)           it stopped by itself
 *     .rateTo(kbps)              a new bitrate, from the next keyframe
 *     .finish()                  hands out what is still inside, then closes
 *     .close()                   stops now
 *
 * Chrome and Edge read the stage's and the mix's tracks
 * (MediaStreamTrackProcessor). Firefox and Safari have no such reader: there
 * each picture is taken as the stage draws it (Meet.stage.drawn; the stage
 * keeps drawing in a background tab while a webinar is on), and the mix comes
 * through an audio worklet (Meet.audio.tap).
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const AUDIO_KBPS = 128;
    /** A keyframe about every 2 seconds. */
    const KEY_EVERY = 1980;

    /** The tracks can be read as they come (Chrome, Edge). */
    const readsTracks = () => 'MediaStreamTrackProcessor' in window && !!HTMLCanvasElement.prototype.captureStream;
    Meet.canEncode = () => 'VideoEncoder' in window && 'AudioEncoder' in window && readsTracks();
    /** A webinar's video: the tracks, or the stage as it is drawn and the mix through a worklet; AAC from the browser or from Mediabunny. */
    Meet.canCast = () => 'VideoEncoder' in window && 'VideoFrame' in window && (readsTracks() || ('AudioWorkletNode' in window && typeof WebAssembly === 'object'));

    /**
     * An H.264 profile this computer encodes at that size (hardware first), or
     * null. Browsers that refuse a constant bitrate or real-time mode get the
     * plainer settings. baseline: Baseline first (no reordered pictures:
     * Firefox's encoder reorders High and Main even in real-time mode).
     */
    Meet.h264 = async function (size, kbps, baseline) {
        const profiles = size.h > 720 ? ['avc1.640028', 'avc1.4d0028', 'avc1.42e028'] : ['avc1.64001f', 'avc1.4d001f', 'avc1.42e01f'];
        if (baseline) profiles.reverse();
        for (const extra of [{ bitrateMode: 'constant', latencyMode: 'realtime' }, { latencyMode: 'realtime' }, {}]) {
            for (const codec of profiles) {
                for (const hardwareAcceleration of ['prefer-hardware', 'no-preference']) {
                    const config = Object.assign({ codec, width: size.w, height: size.h, bitrate: kbps * 1000, framerate: 30, hardwareAcceleration, avc: { format: 'avc' } }, extra);
                    try {
                        if ((await VideoEncoder.isConfigSupported(config)).supported) return config;
                    } catch (e) { /* not this one */ }
                }
            }
        }
        return null;
    };

    /**
     * The encoder's avcC, put right where it is broken (Firefox's repeats each
     * parameter set's first byte): rebuilt from the SPS and PPS that the key
     * picture carries itself. meta as the encoder gave it, or a corrected copy.
     */
    function fixedAvc(chunk, meta) {
        const config = meta && meta.decoderConfig;
        if (!config || !config.description || !/^avc/.test(config.codec || '')) return meta;
        const d = config.description instanceof ArrayBuffer ? new Uint8Array(config.description) : new Uint8Array(config.description.buffer, config.description.byteOffset, config.description.byteLength);
        const spsLength = (d[6] << 8) | d[7];
        if (d[0] === 1 && (d[8] & 31) === 7 && d[9] === d[1] && d[11] === d[3] && 8 + spsLength <= d.length) return meta;
        const data = new Uint8Array(chunk.byteLength);
        chunk.copyTo(data);
        let sps = null, pps = null;
        for (let i = 0; i + 4 < data.length;) {
            const n = ((data[i] << 24) | (data[i + 1] << 16) | (data[i + 2] << 8) | data[i + 3]) >>> 0;
            const type = data[i + 4] & 31;
            if (type === 7 && !sps) sps = data.subarray(i + 4, i + 4 + n);
            if (type === 8 && !pps) pps = data.subarray(i + 4, i + 4 + n);
            i += 4 + n;
        }
        if (!sps || !pps) return meta;
        const avcc = new Uint8Array(11 + sps.length + pps.length);
        avcc.set([1, sps[1], sps[2], sps[3], 0xff, 0xe1, sps.length >> 8, sps.length & 255]);
        avcc.set(sps, 8);
        avcc.set([1, pps.length >> 8, pps.length & 255], 8 + sps.length);
        avcc.set(pps, 11 + sps.length);
        return Object.assign({}, meta, { decoderConfig: Object.assign({}, config, { description: avcc }) });
    }

    Meet.StageEncoder = class {
        constructor(size) {
            this.size = size;
            this.kbps = size.kbps;
            this.audioKbps = AUDIO_KBPS;
            this.stopped = false;
            this.lastKey = -1e9;
            /** true: a stage of another size (a 1080p recording, say) is scaled to mine; false: its pictures are skipped */
            this.scales = false;
        }

        /** Does the browser make AAC at the page's sample rate (else the subclass may: ownSound). */
        async nativeSound() {
            this.rate = Meet.audio.init().sampleRate;
            this.audioConfig = { codec: 'mp4a.40.2', sampleRate: this.rate, numberOfChannels: 2, bitrate: AUDIO_KBPS * 1000, aac: { format: 'aac' } };
            if (typeof AudioEncoder !== 'function') return false;
            return !!(await AudioEncoder.isConfigSupported(this.audioConfig).catch(() => ({ supported: false }))).supported;
        }

        /** Throws when this computer cannot make the picture or the sound. */
        async open() {
            const S = Meet.stage;
            this.rate = Meet.audio.init().sampleRate;
            this.videoConfig = await Meet.h264(this.size, this.kbps, !readsTracks());
            if (!this.videoConfig) throw new Error('This computer’s browser cannot make live video at this size. Try 720p, or update your browser.');
            if (!this.ownSound && !(await this.nativeSound())) throw new Error('This browser cannot make live sound (AAC). Use Chrome or Edge on Windows.');
            if (this.stopped) return;

            const broken = (e) => this.onbroken && this.onbroken(e);
            this.video = new VideoEncoder({ output: (chunk, meta) => this.picture(chunk, fixedAvc(chunk, meta)), error: broken });
            this.video.configure(this.videoConfig);
            if (!this.ownSound) {
                this.audio = new AudioEncoder({ output: (chunk, meta) => this.sound(chunk, meta), error: broken });
                this.audio.configure(this.audioConfig);
            }
            this.zero = performance.now();
            if (readsTracks()) {
                this.canvasTrack = S.canvas.captureStream(30).getVideoTracks()[0];
                this.audioTrack = Meet.audio.rec.stream.getAudioTracks()[0].clone();
                this.pump(new MediaStreamTrackProcessor({ track: this.canvasTrack }).readable.getReader(), (f) => this.frame(f));
                this.pump(new MediaStreamTrackProcessor({ track: this.audioTrack }).readable.getReader(), (d) => this.samples(d));
                return;
            }
            // Firefox, Safari: each picture as the stage draws it, the mix through a worklet
            this.onDrawn = () => !this.stopped && this.drawn();
            S.drawn.add(this.onDrawn);
            const tap = await Meet.audio.tap((plane, n, rate) => this.samplesIn(plane, n, rate));
            if (this.stopped) tap.stop();
            else this.tap = tap;
        }

        picture() {}
        sound() {}
        /** The sound, for a subclass that makes it itself (ownSound). */
        rawSound() {}
        full() {
            return false;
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

        /** A picture from the canvas's track. */
        frame(f) {
            try {
                this.encodePicture(f, f.displayWidth, f.displayHeight);
            } finally {
                f.close();
            }
        }

        /** The stage, just drawn (a browser without a track reader). */
        drawn() {
            const c = Meet.stage.canvas;
            try {
                this.encodePicture(c, c.width, c.height);
            } catch (e) {
                // once: the take starts again (meet-cast.js)
                if (!this.failed && !this.stopped && this.onbroken) this.onbroken(e);
                this.failed = true;
            }
        }

        encodePicture(src, width, height) {
            // no sound arrives (the browser holds the page's sound back until a click): silence, so the picture goes on
            if (this.ms() - (this.heard || 0) > 700) this.hush(this.ms() - (this.heard || 0) - 300);
            // an encoder that is behind skips a picture instead of piling them up; so does a full connection
            if (this.video.state !== 'configured' || this.video.encodeQueueSize > 4 || this.full()) return;
            const { w, h } = this.size;
            const fits = width === w && height === h;
            if (!fits && !this.scales) return; // the stage is changing size
            const now = this.ms();
            const key = now - this.lastKey >= KEY_EVERY;
            if (key) this.lastKey = now;
            const timestamp = Math.round(now * 1000);
            const mine = new VideoFrame(fits ? src : this.scaled(src), { timestamp });
            this.video.encode(mine, { keyFrame: key });
            mine.close();
        }

        scaled(f) {
            if (!this.small) {
                this.small = new OffscreenCanvas(this.size.w, this.size.h);
                this.pen = this.small.getContext('2d', { alpha: false });
                this.pen.imageSmoothingQuality = 'high';
            }
            this.pen.drawImage(f, 0, 0, this.size.w, this.size.h);
            return this.small;
        }

        /** Sound from the mix's track. */
        samples(d) {
            try {
                if (!this.soundOpen()) return;
                const n = d.numberOfFrames, plane = new Float32Array(n * 2);
                const left = plane.subarray(0, n), right = plane.subarray(n);
                d.copyTo(left, { planeIndex: 0, format: 'f32-planar' });
                if (d.numberOfChannels > 1) d.copyTo(right, { planeIndex: 1, format: 'f32-planar' });
                else right.set(left);
                this.samplesIn(plane, n, d.sampleRate);
            } finally {
                d.close();
            }
        }

        /** n frames of stereo (left, then right) that ended just now. */
        samplesIn(plane, n, sampleRate) {
            if (!this.soundOpen()) return;
            // by the number of samples, so the sound is seamless; put right when it drifts from this computer's clock
            const now = Math.max(0, this.ms() - n / sampleRate * 1000);
            if (this.heard === undefined) this.heard = now;
            if (now - this.heard > 250) this.hush(now - this.heard);
            else if (this.heard - now > 250) return; // ahead: these few samples are left out
            this.hear(plane, n, sampleRate);
        }

        soundOpen() {
            return this.ownSound ? !this.stopped : !!this.audio && this.audio.state === 'configured';
        }

        /** Silence in the place of sound that is missing. After a long gap (a computer that slept) the time jumps instead. */
        hush(ms) {
            if (!this.soundOpen()) return;
            if (this.heard === undefined) this.heard = 0;
            if (ms > 5000) {
                this.heard += ms;
                if (this.onjump) this.onjump(ms);
                return;
            }
            const n = Math.round(ms / 1000 * this.rate);
            if (n > 0) this.hear(new Float32Array(n * 2), n, this.rate);
        }

        hear(plane, n, sampleRate) {
            const timestamp = Math.round(this.heard * 1000);
            this.heard += n / sampleRate * 1000;
            if (this.ownSound) return this.rawSound(plane, n, sampleRate, timestamp);
            const mine = new AudioData({ format: 'f32-planar', sampleRate, numberOfFrames: n, numberOfChannels: 2, timestamp, data: plane });
            this.audio.encode(mine);
            mine.close();
        }

        /** A new picture bitrate (the same size), from the next keyframe. */
        rateTo(kbps) {
            if (this.stopped || kbps === this.kbps || !this.video || this.video.state !== 'configured') return;
            this.kbps = kbps;
            this.videoConfig = Object.assign({}, this.videoConfig, { bitrate: kbps * 1000 });
            this.video.configure(this.videoConfig);
            this.lastKey = -1e9;
        }

        async finish() {
            this.still();
            for (const e of [this.video, this.audio]) {
                try {
                    if (e && e.state === 'configured') await e.flush();
                } catch (err) { /* closed by its own error */ }
            }
            this.close();
        }

        /** No more pictures and sound go in. */
        still() {
            for (const t of [this.canvasTrack, this.audioTrack]) if (t) t.stop();
            if (this.onDrawn) Meet.stage.drawn.delete(this.onDrawn);
            if (this.tap) this.tap.stop();
            this.tap = null;
        }

        close() {
            this.stopped = true;
            this.still();
            for (const e of [this.video, this.audio]) {
                try {
                    if (e && e.state !== 'closed') e.close();
                } catch (err) { /* closed by its own error */ }
            }
        }
    };
})();
