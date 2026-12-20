/*
 * Meetly meeting room: the stage as compressed video and sound, made with
 * WebCodecs (H.264 and AAC; the same picture and mix as the recording). Used
 * by meet-live.js (sent to Facebook, YouTube... through Meetly Streamer) and
 * meet-cast.js (a webinar for its audience); both may run at once, each with
 * its own encoder, and next to a recording.
 *
 *   Meet.canEncode()             can this browser make live video at all (Chrome, Edge)
 *   Meet.h264(size, kbps)        the settings for {w, h} at that bitrate, or null
 *   new Meet.StageEncoder(size)  size: {w, h, kbps}; then
 *     .open()                    starts (throws when this computer can't)
 *     .picture(chunk, meta)      } each piece of video and sound, for the subclass to send;
 *     .sound(chunk, meta)        } times count from the same moment for both
 *     .full()                    true: skip pictures, what is made can't leave fast enough
 *     .onbroken(error)           it stopped by itself
 *     .rateTo(kbps)              a new bitrate, from the next keyframe
 *     .finish()                  hands out what is still inside, then closes
 *     .close()                   stops now
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const AUDIO_KBPS = 128;
    /** A keyframe about every 2 seconds. */
    const KEY_EVERY = 1980;

    Meet.canEncode = () => 'VideoEncoder' in window && 'AudioEncoder' in window && 'MediaStreamTrackProcessor' in window && !!HTMLCanvasElement.prototype.captureStream;

    /** An H.264 profile this computer encodes at that size (hardware first), or null. */
    Meet.h264 = async function (size, kbps) {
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
    };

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

        /** Throws when this computer cannot make the picture or the sound. */
        async open() {
            const S = Meet.stage;
            this.rate = Meet.audio.ctx.sampleRate;
            this.videoConfig = await Meet.h264(this.size, this.kbps);
            if (!this.videoConfig) throw new Error('This computer’s browser cannot make live video at this size. Try 720p, or update Chrome or Edge.');
            this.audioConfig = { codec: 'mp4a.40.2', sampleRate: this.rate, numberOfChannels: 2, bitrate: AUDIO_KBPS * 1000, aac: { format: 'aac' } };
            const sound = await AudioEncoder.isConfigSupported(this.audioConfig).catch(() => ({ supported: false }));
            if (!sound.supported) throw new Error('This browser cannot make live sound (AAC). Use Chrome or Edge on Windows.');
            if (this.stopped) return;

            const broken = (e) => this.onbroken && this.onbroken(e);
            this.video = new VideoEncoder({ output: (chunk, meta) => this.picture(chunk, meta), error: broken });
            this.video.configure(this.videoConfig);
            this.audio = new AudioEncoder({ output: (chunk, meta) => this.sound(chunk, meta), error: broken });
            this.audio.configure(this.audioConfig);
            this.zero = performance.now();
            this.canvasTrack = S.canvas.captureStream(30).getVideoTracks()[0];
            this.audioTrack = Meet.audio.rec.stream.getAudioTracks()[0].clone();
            this.pump(new MediaStreamTrackProcessor({ track: this.canvasTrack }).readable.getReader(), (f) => this.frame(f));
            this.pump(new MediaStreamTrackProcessor({ track: this.audioTrack }).readable.getReader(), (d) => this.samples(d));
        }

        picture() {}
        sound() {}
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

        frame(f) {
            try {
                // no sound arrives (the browser holds the page's sound back until a click): silence, so the picture goes on
                if (this.ms() - (this.heard || 0) > 700) this.hush(this.ms() - (this.heard || 0) - 300);
                // an encoder that is behind skips a picture instead of piling them up; so does a full connection
                if (this.video.state !== 'configured' || this.video.encodeQueueSize > 4 || this.full()) return;
                const { w, h } = this.size;
                const fits = f.displayWidth === w && f.displayHeight === h;
                if (!fits && !this.scales) return; // the stage is changing size
                const now = this.ms();
                const key = now - this.lastKey >= KEY_EVERY;
                if (key) this.lastKey = now;
                const timestamp = Math.round(now * 1000);
                const mine = fits ? new VideoFrame(f, { timestamp }) : new VideoFrame(this.scaled(f), { timestamp });
                this.video.encode(mine, { keyFrame: key });
                mine.close();
            } finally {
                f.close();
            }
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

        samples(d) {
            try {
                if (this.audio.state !== 'configured') return;
                // by the number of samples, so the sound is seamless; put right when it drifts from this computer's clock
                const now = Math.max(0, this.ms() - d.duration / 1000);
                if (this.heard === undefined) this.heard = now;
                if (now - this.heard > 250) this.hush(now - this.heard);
                else if (this.heard - now > 250) return; // ahead: these few samples are left out
                const n = d.numberOfFrames, plane = new Float32Array(n * 2);
                const left = plane.subarray(0, n), right = plane.subarray(n);
                d.copyTo(left, { planeIndex: 0, format: 'f32-planar' });
                if (d.numberOfChannels > 1) d.copyTo(right, { planeIndex: 1, format: 'f32-planar' });
                else right.set(left);
                this.hear(plane, n, d.sampleRate);
            } finally {
                d.close();
            }
        }

        /** Silence in the place of sound that is missing. After a long gap (a computer that slept) the time jumps instead. */
        hush(ms) {
            if (this.audio.state !== 'configured') return;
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
            const mine = new AudioData({ format: 'f32-planar', sampleRate, numberOfFrames: n, numberOfChannels: 2, timestamp: Math.round(this.heard * 1000), data: plane });
            this.heard += n / sampleRate * 1000;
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
