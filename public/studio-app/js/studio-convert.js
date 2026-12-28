/*
 * LemonJuice video converter (window.MeetlyConvert): makes a video or sound file smaller, or changes its
 * format, in this browser with Mediabunny (WebCodecs). Nothing is uploaded: the file is read where it is
 * and the new one is written into a folder the person picks (Chrome and Edge) or downloaded.
 *
 * Used by the converter page (/converter, resources/views/recordings/converter.blade.php) and by the video
 * editor's Convert & optimize window (studio-editor-ui.js).
 *
 *   MeetlyConvert.setup({ mediabunnyUrl, aacEncoderUrl })  where the libraries are (the page's versioned files)
 *   MeetlyConvert.missing(kind)        words for people when this browser can't convert ('video' | 'audio'), or null
 *   MeetlyConvert.FORMATS, PRESETS, RESOLUTIONS, FIT_SIZES, SOUNDS, RATES
 *   MeetlyConvert.probe(file)          what is in it: { seconds, hasVideo, hasAudio, width, height, fps, videoCodec,
 *                                      audioCodec, channels, sampleRate, videoBitrate, audioBitrate, size }
 *   MeetlyConvert.plan(info, choice)   what would be made, before making it: { format, ext, kind, copyVideo, copyAudio,
 *                                      width, height, fps, videoBitrate, audioBitrate, channels, noSound, seconds,
 *                                      bytes (about how big), notes: [words], error: words | null }
 *   MeetlyConvert.convert(file, choice, opts)  makes it. opts: { target: { dir } | null, name, signal: { aborted },
 *                                      onProgress({ p, left, again }) } → { file, name, handle, where, bytes, seconds, width,
 *                                      height, over (Fit under a size: still bigger than asked, after a second try) }
 *   MeetlyConvert.pickFiles(one), pickFolder(), savedFolder(), allowed(dir), download(file, name)
 *   MeetlyConvert.bytes(n), time(s), cleanName(s), saved(before, after)
 *
 * choice: { format: 'mp4', preset: 'balanced', fitMb: 25, resolution: 0 (the short side: 1080, 720…; 0 = as it is),
 *           fps: 0 (30, 24; 0 = as it is), sound: 'keep' | 'mono' | 'low' | 'none', trim: { start, end } | null }
 */
(function () {
    'use strict';

    const C = (window.MeetlyConvert = {});
    const urls = { mediabunny: '/studio-app/vendor/mediabunny.min.js', aac: '/studio-app/vendor/mediabunny-aac-encoder.min.js' };
    let bunny = null, MB = null, aac = null;

    C.setup = function (o) {
        if (o && o.mediabunnyUrl) urls.mediabunny = o.mediabunnyUrl;
        if (o && o.aacEncoderUrl) urls.aac = o.aacEncoderUrl;
    };

    /** The library, loaded once (the editor's own copy when it is already there). */
    async function lib() {
        if (MB) return MB;
        if (!bunny) bunny = window.Studio && window.Studio.mediabunny ? window.Studio.mediabunny() : import(urls.mediabunny);
        MB = await bunny;
        return MB;
    }
    C.lib = lib;

    // ------------------------------------------------------------------
    // What can be made
    // ------------------------------------------------------------------

    C.FORMATS = {
        mp4: { label: 'MP4', hint: 'Best for sharing', ext: 'mp4', kind: 'video', mime: 'video/mp4', video: ['avc'], audio: ['aac'] },
        webm: { label: 'WebM', hint: 'Small, for websites', ext: 'webm', kind: 'video', mime: 'video/webm', video: ['vp9', 'vp8', 'av1'], audio: ['opus'] },
        mov: { label: 'MOV', hint: 'For Apple apps', ext: 'mov', kind: 'video', mime: 'video/quicktime', video: ['avc'], audio: ['aac'] },
        mkv: { label: 'MKV', hint: 'Keeps everything', ext: 'mkv', kind: 'video', mime: 'video/x-matroska', video: ['avc', 'vp9'], audio: ['aac', 'opus'] },
        m4a: { label: 'M4A', hint: 'Sound only', ext: 'm4a', kind: 'audio', mime: 'audio/mp4', audio: ['aac'] },
        ogg: { label: 'Ogg', hint: 'Sound only, small', ext: 'ogg', kind: 'audio', mime: 'audio/ogg', audio: ['opus'] },
        wav: { label: 'WAV', hint: 'Sound only, as it is', ext: 'wav', kind: 'audio', mime: 'audio/wav', audio: ['pcm-s16'] },
    };

    /** rate: megabits a second for 1080p at 30 frames; most: the short side it goes down to by itself; cap: at most this share of the original's bitrate. */
    C.PRESETS = {
        smallest: { label: 'Smallest file', hint: 'Up to 720p, for sending', rate: 0.9, audio: 64000, most: 720, cap: 0.55 },
        balanced: { label: 'Balanced', hint: 'Recommended: clear and much smaller', rate: 2.2, audio: 128000, most: 1080, cap: 0.8 },
        high: { label: 'High quality', hint: 'Looks like the original', rate: 5, audio: 192000, most: 0, cap: 1 },
        copy: { label: 'Same quality, new format', hint: 'Fastest: nothing is made again when it can be helped' },
        fit: { label: 'Fit under a size', hint: 'For apps with a size limit' },
    };
    C.RESOLUTIONS = [[0, 'As it is'], [1080, '1080p'], [720, '720p'], [480, '480p'], [360, '360p']];
    C.RATES = [[0, 'As it is'], [30, '30 fps'], [24, '24 fps']];
    C.SOUNDS = [['keep', 'Keep it'], ['mono', 'Mono'], ['low', 'Lower bitrate'], ['none', 'Remove the sound']];
    C.FIT_SIZES = [8, 16, 25, 50, 100];

    const MB_BYTES = 1024 * 1024;
    const even = (n) => Math.max(2, Math.round(n / 2) * 2);
    const rateFor = (mbps, w, h, fps) => Math.round(mbps * 1e6 * Math.pow(((w * h) / (1920 * 1080)) * Math.pow((fps || 30) / 30, 0.6), 0.82));

    C.missing = function (kind) {
        if (typeof window.AudioDecoder !== 'function' || (kind !== 'audio' && (typeof window.VideoDecoder !== 'function' || typeof window.VideoEncoder !== 'function'))) {
            return 'This browser can’t convert ' + (kind === 'audio' ? 'sound files' : 'videos') + '. Use Google Chrome or Microsoft Edge on a computer, or a recent Firefox.';
        }
        return null;
    };

    // ------------------------------------------------------------------
    // What is in a file
    // ------------------------------------------------------------------

    C.probe = async function (file) {
        const B = await lib();
        let input;
        try {
            input = new B.Input({ source: new B.BlobSource(file), formats: B.ALL_FORMATS });
            const [video, audio] = await Promise.all([input.getPrimaryVideoTrack(), input.getPrimaryAudioTrack()]);
            if (!video && !audio) throw new Error('There is no video or sound in “' + file.name + '”.');
            const seconds = await input.computeDuration();
            const info = { size: file.size, seconds, hasVideo: !!video, hasAudio: !!audio, width: 0, height: 0, fps: 0, videoCodec: null, audioCodec: null, channels: 0, sampleRate: 0, videoBitrate: 0, audioBitrate: 0, canRead: true };
            if (video) {
                info.width = video.displayWidth;
                info.height = video.displayHeight;
                info.videoCodec = video.codec;
                const stats = await video.computePacketStats(240).catch(() => null);
                if (stats) {
                    info.fps = Math.round(stats.averagePacketRate * 100) / 100;
                    info.videoBitrate = Math.round(stats.averageBitrate);
                }
                info.canRead = await video.canDecode().catch(() => false);
            }
            if (audio) {
                info.audioCodec = audio.codec;
                info.channels = audio.numberOfChannels;
                info.sampleRate = audio.sampleRate;
                const stats = await audio.computePacketStats(400).catch(() => null);
                if (stats) info.audioBitrate = Math.round(stats.averageBitrate);
                if (!video) info.canRead = await audio.canDecode().catch(() => false);
            }
            if (!info.videoBitrate && video && seconds > 0) info.videoBitrate = Math.max(0, Math.round((file.size * 8) / seconds - (info.audioBitrate || 0)));
            return info;
        } catch (e) {
            if (B.UnsupportedInputFormatError && e instanceof B.UnsupportedInputFormatError) throw new Error('“' + file.name + '” is not a video or sound file this browser can read.');
            throw e;
        } finally {
            if (input && input.dispose) input.dispose();
        }
    };

    // ------------------------------------------------------------------
    // What would be made
    // ------------------------------------------------------------------

    /** The codecs a format holds (Mediabunny's own list, once the library is there). */
    function holds(key, track, codec) {
        if (!codec || !MB) return false;
        const f = outputFormat(MB, key);
        const list = track === 'video' ? f.getSupportedVideoCodecs() : f.getSupportedAudioCodecs();
        return list.includes(codec);
    }

    /** A format for a file: sound only when there is no picture in it. */
    function formatFor(key, info) {
        if (info.hasVideo || C.FORMATS[key].kind === 'audio') return key;
        return key === 'webm' ? 'ogg' : 'm4a';
    }

    C.plan = function (info, choice) {
        const asked = choice.format in C.FORMATS ? choice.format : 'mp4';
        const key = formatFor(asked, info), f = C.FORMATS[key], p = C.PRESETS[choice.preset] ? choice.preset : 'balanced', P = C.PRESETS[p];
        const trim = choice.trim || null;
        const start = trim ? Math.max(0, Math.min(info.seconds, trim.start || 0)) : 0;
        const end = trim && trim.end > start ? Math.min(info.seconds, trim.end) : info.seconds;
        const seconds = Math.max(0, end - start);
        const out = { format: key, ext: f.ext, kind: f.kind, mime: f.mime, copyVideo: false, copyAudio: false, width: info.width, height: info.height, fps: 0, videoBitrate: 0, audioBitrate: 0, channels: 0, sampleRate: 0, noSound: false, seconds, start, end, bytes: 0, notes: [], error: null };
        if (key !== asked) out.notes.push('Only sound in this file: it is saved as ' + f.label + '.');
        if (seconds < 0.1) {
            out.error = 'Nothing is left to save: the start is after the end.';
            return out;
        }
        const video = f.kind === 'video' && info.hasVideo;
        const sound = info.hasAudio && choice.sound !== 'none';
        out.noSound = !sound;
        if (!video && !sound) {
            out.error = info.hasAudio ? 'With the sound removed, a sound file has nothing in it.' : 'This file has no sound to save.';
            return out;
        }
        if (!info.hasAudio && f.kind === 'audio') {
            out.error = 'This file has no sound to save.';
            return out;
        }

        // the picture's size and frame rate
        const short = Math.min(info.width, info.height) || 0;
        let target = Number(choice.resolution) || 0;
        if (!target && p !== 'copy' && p !== 'fit' && P.most && short > P.most) target = P.most;
        const srcFps = info.fps || 30;
        let fps = choice.fps && choice.fps < srcFps - 0.5 ? Number(choice.fps) : 0;
        if (p === 'fit' && !fps && srcFps > 31) fps = 30;
        const sizeAt = (s) => {
            if (!s || s >= short) return { w: even(info.width), h: even(info.height) };
            const k = s / short;
            return { w: even(info.width * k), h: even(info.height * k) };
        };
        let size = sizeAt(target);

        // the sound
        const lowSound = choice.sound === 'low' || choice.sound === 'mono';
        let abit = p === 'copy' || p === 'fit' ? (lowSound ? 64000 : 128000) : lowSound ? Math.min(64000, P.audio) : P.audio;
        if (info.audioBitrate > 0 && info.audioCodec && !/pcm/.test(info.audioCodec)) abit = Math.min(abit, Math.max(48000, info.audioBitrate));
        out.channels = choice.sound === 'mono' ? 1 : 0;
        if (key === 'ogg' || key === 'webm' || (key === 'mkv' && !holds(key, 'audio', info.audioCodec))) out.sampleRate = 48000;

        if (p === 'copy') {
            out.copyVideo = video && !target && !fps && holds(key, 'video', info.videoCodec);
            out.copyAudio = sound && choice.sound === 'keep' && holds(key, 'audio', info.audioCodec);
            if (video && !out.copyVideo) {
                if (!target && !fps) out.notes.push(f.label + ' can’t hold this video as it is, so the picture is made again in high quality.');
                out.videoBitrate = Math.round(Math.min(rateFor(C.PRESETS.high.rate, size.w, size.h, fps || srcFps), info.videoBitrate > 0 ? info.videoBitrate * 1.05 : Infinity));
            }
            if (sound && !out.copyAudio) out.audioBitrate = key === 'wav' ? 0 : abit;
        } else if (p === 'fit') {
            const mb = Math.max(1, Number(choice.fitMb) || 25);
            // squeeze: a second try, when the browser's encoder made the first one bigger than asked
            const perSec = (mb * MB_BYTES * 8 * 0.96 * Math.min(1, Number(choice.squeeze) || 1)) / seconds;
            out.limit = mb * MB_BYTES;
            if (!video) {
                if (key === 'wav') {
                    out.notes.push('WAV is not squeezed: its size depends only on its length. Choose M4A or Ogg to fit a size.');
                } else {
                    out.audioBitrate = Math.round(Math.min(320000, perSec - 2000));
                    if (out.audioBitrate < 24000) out.error = 'This is too long to fit in ' + mb + ' MB. Cut it shorter or choose a bigger size.';
                }
            } else {
                if (sound) {
                    if (perSec < 600000) abit = Math.min(abit, 64000);
                    if (perSec < 220000) {
                        abit = 32000;
                        out.channels = 1;
                    }
                    out.audioBitrate = key === 'wav' ? 0 : abit;
                }
                const vbit = Math.round(perSec - (sound ? abit : 0) - 8000);
                if (vbit < 60000) {
                    out.error = 'This is too long to fit in ' + mb + ' MB. Cut it shorter, remove the sound or choose a bigger size.';
                } else {
                    out.videoBitrate = vbit;
                    // a size the bits can keep clear (about 0.03 bits a pixel), unless one was chosen
                    if (!target) {
                        const f2 = fps || srcFps;
                        const fitting = [1080, 720, 480, 360, 240].filter((s) => s < short || s === 1080).find((s) => {
                            const z = sizeAt(s);
                            return vbit / (z.w * z.h * f2) >= 0.03;
                        });
                        const pick = fitting || 240;
                        if (pick < short) {
                            size = sizeAt(pick);
                            target = pick;
                            out.notes.push('Made ' + pick + 'p so the picture stays clear in ' + mb + ' MB.');
                        }
                    }
                }
            }
        } else {
            if (video) {
                let vbit = rateFor(P.rate, size.w, size.h, fps || srcFps);
                if (info.videoBitrate > 0) {
                    const share = Math.pow((size.w * size.h) / Math.max(1, info.width * info.height), 0.82);
                    vbit = Math.min(vbit, Math.round(info.videoBitrate * share * P.cap));
                }
                out.videoBitrate = Math.max(120000, vbit);
            }
            if (sound) out.audioBitrate = key === 'wav' ? 0 : abit;
        }

        out.width = video ? size.w : 0;
        out.height = video ? size.h : 0;
        out.fps = fps;
        if (target && video) out.resolution = target;

        // about how big
        const share = info.seconds > 0 ? seconds / info.seconds : 1;
        let bits = 0;
        if (video) bits += out.copyVideo ? info.videoBitrate * seconds : out.videoBitrate * seconds;
        if (sound) {
            if (key === 'wav') bits += (out.sampleRate || info.sampleRate || 48000) * (out.channels || info.channels || 2) * 16 * seconds;
            else bits += out.copyAudio ? (info.audioBitrate || 128000) * seconds : out.audioBitrate * seconds;
        }
        out.bytes = Math.round((bits / 8) * 1.015 + 4096);
        if (p === 'copy' && out.copyVideo && (out.copyAudio || !sound)) out.bytes = Math.round(info.size * share);
        if (video && out.videoBitrate && out.videoBitrate / (out.width * out.height * (fps || srcFps)) < 0.02 && p !== 'fit') out.notes.push('The picture may look soft at this size. A smaller size (fewer pixels) keeps it clearer.');
        return out;
    };

    // ------------------------------------------------------------------
    // Making it
    // ------------------------------------------------------------------

    function outputFormat(B, key) {
        switch (key) {
            case 'webm': return new B.WebMOutputFormat();
            case 'mov': return new B.MovOutputFormat({ fastStart: false });
            case 'mkv': return new B.MkvOutputFormat();
            case 'ogg': return new B.OggOutputFormat();
            case 'wav': return new B.WavOutputFormat();
            default: return new B.Mp4OutputFormat({ fastStart: false });
        }
    }

    async function audioCodec(B, key, plan, info) {
        const f = outputFormat(B, key);
        const list = C.FORMATS[key].audio.filter((c) => f.getSupportedAudioCodecs().includes(c));
        const o = { numberOfChannels: plan.channels || Math.min(2, info.channels || 2), sampleRate: plan.sampleRate || info.sampleRate || 48000, bitrate: plan.audioBitrate || 128000 };
        let got = await B.getFirstEncodableAudioCodec(list, o).catch(() => null);
        if (!got && list.includes('aac')) {
            // Firefox and Safari have no AAC encoder of their own: the helper (it shares this library through the page's import map)
            if (!aac) aac = import(urls.aac).then((m) => m.registerAacEncoder());
            await aac;
            got = await B.getFirstEncodableAudioCodec(list, o).catch(() => null);
        }
        return got;
    }

    /** A bitrate for the encoder: constant (a size to fit under) when the library can say so. */
    const rate = (B, bits, constant) => (constant && B.Quality ? new B.Quality({ bitrate: Math.round(bits), bitrateMode: 'constant' }) : Math.round(bits));

    const WHY = {
        undecodable_source_codec: 'this browser can’t read the {t} in this file',
        unknown_source_codec: 'the {t} in this file is in a form this browser doesn’t know',
        no_encodable_target_codec: 'this browser can’t make {t} for this format',
        cannot_copy: 'the {t} can’t be kept as it is in this format',
    };

    C.convert = async function (file, choice, opts) {
        opts = opts || {};
        const say = opts.onProgress || (() => {});
        const signal = opts.signal || { aborted: false };
        const B = await lib();
        const info = opts.info || (await C.probe(file));
        const plan = C.plan(info, choice);
        if (plan.error) throw new Error(plan.error);
        const no = C.missing(plan.kind === 'audio' || !info.hasVideo ? 'audio' : 'video');
        if (no) throw new Error(no);
        if (signal.aborted) throw new C.Stop();

        const video = plan.kind === 'video' && info.hasVideo;
        let vcodec = null, acodec = null;
        if (video && !plan.copyVideo) {
            const f = outputFormat(B, plan.format);
            const list = C.FORMATS[plan.format].video.filter((c) => f.getSupportedVideoCodecs().includes(c));
            vcodec = await B.getFirstEncodableVideoCodec(list, { width: plan.width, height: plan.height, bitrate: plan.videoBitrate }).catch(() => null);
            if (!vcodec) throw new Error('This browser can’t make ' + C.FORMATS[plan.format].label + ' video of ' + plan.width + ' × ' + plan.height + '. Choose MP4 or a smaller size.');
        }
        if (!plan.noSound && !plan.copyAudio) {
            acodec = await audioCodec(B, plan.format, plan, info);
            if (!acodec) throw new Error('This browser can’t make the sound for ' + C.FORMATS[plan.format].label + '. Choose another format.');
        }

        const base = C.cleanName(opts.name || C.nameFor(file.name, choice, plan));
        const out = await openFile(opts.target, base, plan.ext, plan.mime);
        const input = new B.Input({ source: new B.BlobSource(file), formats: B.ALL_FORMATS });
        const sink = streamTarget(B, out);
        const output = new B.Output({ format: outputFormat(B, plan.format), target: sink.target });
        const release = await awake();
        let conversion = null, finished = false;
        const watch = setInterval(() => {
            if (signal.aborted && conversion) conversion.cancel().catch(() => null);
        }, 150);
        try {
            const options = {
                input, output,
                // a size to fit under: a constant bitrate, which encoders keep closer to (Firefox's go far over a variable one)
                video: !video ? { discard: true } : plan.copyVideo ? {} : Object.assign({ codec: vcodec, bitrate: rate(B, plan.videoBitrate, !!plan.limit), forceTranscode: true, keyFrameInterval: 2 },
                    plan.width !== even(info.width) || plan.height !== even(info.height) || info.width % 2 || info.height % 2 ? { width: plan.width, height: plan.height, fit: 'fill' } : {},
                    plan.fps ? { frameRate: plan.fps } : {}),
                audio: plan.noSound ? { discard: true } : plan.copyAudio ? {} : Object.assign({ codec: acodec, forceTranscode: true },
                    acodec !== 'pcm-s16' ? { bitrate: rate(B, plan.audioBitrate || 128000, !!plan.limit) } : {},
                    plan.channels ? { numberOfChannels: plan.channels } : {},
                    plan.sampleRate && plan.sampleRate !== info.sampleRate ? { sampleRate: plan.sampleRate } : {}),
                showWarnings: false,
            };
            if (plan.start > 0 || plan.end < info.seconds - 0.01) options.trim = { start: plan.start, end: plan.end };
            conversion = await B.Conversion.init(options);
            if (!conversion.isValid) {
                const why = conversion.discardedTracks.map((d) => (WHY[d.reason] || 'the {t} could not be used').replace('{t}', d.track.isVideoTrack() ? 'video' : 'sound'));
                throw new Error('This file can’t be converted: ' + (why[0] || 'nothing in it can be used') + '.');
            }
            const started = performance.now();
            let told = 0;
            conversion.onProgress = (p) => {
                const at = performance.now();
                if (at - told < 200 && p < 1) return;
                told = at;
                const took = (at - started) / 1000;
                say({ p, left: p > 0.02 ? (took / p) * (1 - p) : null });
            };
            say({ p: 0, left: null });
            if (signal.aborted) throw new C.Stop();
            await conversion.execute();
            if (sink.error()) throw sink.error();
            const made = await out.close();
            finished = true;
            if (!made.size) throw new Error('The new file came out empty. Try again, or choose another format.');
            const got = { file: made, name: out.name, handle: out.handle, where: out.where, bytes: made.size, seconds: plan.seconds, width: plan.width, height: plan.height, plan, over: !!plan.limit && made.size > plan.limit };
            if (got.over && !choice.squeeze) {
                // some encoders (Firefox's) go over the bitrate asked: once more, with less
                const again = Object.assign({}, choice, { squeeze: (plan.limit / made.size) * 0.95 });
                if (!C.plan(info, again).error && !signal.aborted) {
                    await out.drop();
                    say({ p: 0, left: null, again: true });
                    return C.convert(file, again, Object.assign({}, opts, { info }));
                }
            }
            say({ p: 1, left: 0 });
            return got;
        } catch (e) {
            if (!finished) await out.drop();
            if (signal.aborted || (B.ConversionCanceledError && e instanceof B.ConversionCanceledError)) throw new C.Stop();
            throw sink.error() || writeError(e, out.where || 'this browser');
        } finally {
            clearInterval(watch);
            if (input.dispose) input.dispose();
            release();
        }
    };

    class Stop extends Error {
        constructor() {
            super('Stopped');
            this.name = 'Stop';
        }
    }
    C.Stop = Stop;

    /** "Talk (smaller)", "Talk" when only the format changes. */
    C.nameFor = function (name, choice, plan) {
        const base = String(name || 'Video').replace(/\.[a-z0-9]{2,4}$/i, '');
        const old = (String(name).match(/\.([a-z0-9]{2,4})$/i) || [])[1];
        if (choice.preset === 'copy' && old && old.toLowerCase() !== plan.ext) return base;
        return base + (choice.preset === 'copy' ? ' (converted)' : ' (smaller)');
    };

    // ------------------------------------------------------------------
    // Where the file goes
    // ------------------------------------------------------------------

    C.cleanName = (name) => String(name || '').replace(/[\x00-\x1F\x7F/\\:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').replace(/^[ .]+|[ .]+$/g, '').slice(0, 120) || 'Converted video';

    function writeError(e, where) {
        if (e && (e.name === 'QuotaExceededError' || /quota|space/i.test(e.message || ''))) return new Error('The disk is full: there is no room for the new file. Free some space, then try again.');
        if (e && e.name === 'NotAllowedError') return new Error('The browser did not let LemonJuice write in “' + where + '”. Choose the folder again.');
        return e;
    }

    async function freeName(dir, base, ext) {
        for (let n = 1; n < 500; n++) {
            const name = base + (n > 1 ? ' ' + n : '') + '.' + ext;
            try {
                await dir.getFileHandle(name);
            } catch (e) {
                if (e.name === 'NotFoundError') return name;
                if (e.name !== 'TypeMismatchError') throw e;
            }
        }
        return base + ' ' + Date.now() + '.' + ext;
    }

    // the browser's private disk, written by a worker (browsers without a folder picker)
    const DIR = 'meetly-converted';
    let worker = null, seq = 0;
    const waiting = new Map();
    function disk(op, name, buf, at) {
        if (!worker) {
            const src = [
                'const h = {};',
                'async function dir() { const r = await navigator.storage.getDirectory(); return r.getDirectoryHandle("' + DIR + '", { create: true }); }',
                'onmessage = async (e) => {',
                '  const { op, name, buf, at, id } = e.data;',
                '  try {',
                '    if (op === "open") { const fh = await (await dir()).getFileHandle(name, { create: true }); h[name] = await fh.createSyncAccessHandle(); h[name].truncate(0); }',
                '    else if (op === "write") { h[name].write(new Uint8Array(buf), { at }); }',
                '    else if (op === "close") { if (h[name]) { h[name].flush(); h[name].close(); delete h[name]; } }',
                '    postMessage({ id, ok: true });',
                '  } catch (err) { postMessage({ id, ok: false, error: String((err && err.message) || err), kind: err && err.name }); }',
                '};',
            ].join('\n');
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = (e) => {
                const w = waiting.get(e.data.id);
                if (!w) return;
                waiting.delete(e.data.id);
                if (e.data.ok) w.resolve();
                else w.reject(Object.assign(new Error(e.data.error), { name: e.data.kind || 'Error' }));
            };
        }
        const id = ++seq;
        return new Promise((resolve, reject) => {
            waiting.set(id, { resolve, reject });
            worker.postMessage({ op, name, id, at, buf }, buf ? [buf] : []);
        });
    }
    const privateDir = async () => (await navigator.storage.getDirectory()).getDirectoryHandle(DIR, { create: true });

    /** Files left on the private disk by a closed tab, older than 6 hours. */
    async function sweep() {
        try {
            const dir = await privateDir(), old = Date.now() - 6 * 3600000;
            for await (const [name, h] of dir.entries()) {
                try {
                    if (h.kind === 'file' && (await h.getFile()).lastModified < old) await dir.removeEntry(name);
                } catch (e) { /* still open in another tab */ }
            }
        } catch (e) { /* no private disk */ }
    }

    /** { name, handle, where, write(data, at), close() → File, drop() } */
    async function openFile(target, base, ext, mime) {
        if (target && target.dir) {
            const dir = target.dir, name = await freeName(dir, base, ext);
            const handle = await dir.getFileHandle(name, { create: true });
            const w = await handle.createWritable();
            return {
                name, handle, where: dir.name,
                write: (data, position) => w.write({ type: 'write', data, position }),
                async close() {
                    await w.close();
                    return handle.getFile();
                },
                async drop() {
                    await w.abort().catch(() => null);
                    await dir.removeEntry(name).catch(() => null);
                },
            };
        }
        const name = base + '.' + ext, own = Date.now() + '-' + Math.random().toString(36).slice(2, 7) + '.' + ext;
        sweep();
        try {
            await disk('open', own);
        } catch (e) {
            // no private disk (a private window): in memory
            let parts = new Uint8Array(1 << 22), size = 0;
            return {
                name, handle: null, where: null,
                async write(data, at) {
                    const end = at + data.byteLength;
                    if (end > parts.length) {
                        const more = new Uint8Array(Math.max(end, parts.length * 2));
                        more.set(parts.subarray(0, size));
                        parts = more;
                    }
                    parts.set(data, at);
                    size = Math.max(size, end);
                },
                close: async () => new File([parts.subarray(0, size)], name, { type: mime }),
                async drop() {
                    parts = null;
                },
            };
        }
        return {
            name, handle: null, where: null,
            write: (data, at) => disk('write', own, data.slice().buffer, at),
            async close() {
                await disk('close', own);
                const f = await (await (await privateDir()).getFileHandle(own)).getFile();
                return new File([f], name, { type: mime });
            },
            async drop() {
                await disk('close', own).catch(() => null);
                await (await privateDir()).removeEntry(own).catch(() => null);
            },
        };
    }

    function streamTarget(B, out) {
        let failed = null;
        const ws = new WritableStream({
            async write(c) {
                try {
                    await out.write(c.data, c.position);
                } catch (e) {
                    failed = writeError(e, out.where || 'this browser');
                    throw failed;
                }
            },
        });
        return { target: new B.StreamTarget(ws, { chunked: true, chunkSize: 8 * MB_BYTES }), error: () => failed };
    }

    async function awake() {
        try {
            const lock = await navigator.wakeLock.request('screen');
            return () => lock.release().catch(() => null);
        } catch (e) {
            return () => null;
        }
    }

    // ------------------------------------------------------------------
    // Files and folders
    // ------------------------------------------------------------------

    C.canFolder = typeof window.showDirectoryPicker === 'function' && !!window.isSecureContext;
    const ACCEPT = 'video/*,audio/*,.mkv,.mov,.m4a,.ogg,.opus,.wav,.flac,.mp3,.webm,.mp4,.m4v,.ts';

    /** Needs a click: files from the computer (several at once). Closing the picker leaves it waiting (nothing to do). */
    C.pickFiles = function (one) {
        return new Promise((resolve) => {
            const i = document.createElement('input');
            i.type = 'file';
            i.multiple = !one;
            i.accept = ACCEPT;
            i.onchange = () => resolve(Array.from(i.files || []));
            i.click();
        });
    };
    C.ACCEPT = ACCEPT;

    // the folder chosen last, kept in this browser (IndexedDB "meetly-convert")
    function kv(mode, fn) {
        return new Promise((resolve) => {
            let req;
            try {
                req = indexedDB.open('meetly-convert', 1);
            } catch (e) {
                return resolve(null);
            }
            req.onupgradeneeded = () => req.result.createObjectStore('kv');
            req.onerror = () => resolve(null);
            req.onsuccess = () => {
                try {
                    const tx = req.result.transaction('kv', mode);
                    const r = fn(tx.objectStore('kv'));
                    tx.oncomplete = () => resolve(r && 'result' in r ? r.result : null);
                    tx.onerror = () => resolve(null);
                } catch (e) {
                    resolve(null);
                }
            };
        });
    }
    C.savedFolder = async () => (C.canFolder ? (await kv('readonly', (s) => s.get('folder'))) || null : null);

    /** Needs a click: the computer's folder window. The folder's handle, or null. */
    C.pickFolder = async function (start) {
        try {
            const dir = await window.showDirectoryPicker(Object.assign({ id: 'meetly-converted', mode: 'readwrite' }, start ? { startIn: start } : { startIn: 'videos' }));
            await kv('readwrite', (s) => s.put(dir, 'folder'));
            return dir;
        } catch (e) {
            if (e.name !== 'AbortError') throw new Error('This folder can’t be used: ' + e.message);
            return null;
        }
    };

    /** true when this page may write in the folder (asks the person when it needs to: call it from a click). */
    C.allowed = async function (dir, mode) {
        mode = mode || 'readwrite';
        try {
            if ((await dir.queryPermission({ mode })) === 'granted') return true;
            return (await dir.requestPermission({ mode })) === 'granted';
        } catch (e) {
            return false;
        }
    };

    C.download = function (file, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(file);
        a.download = name || file.name;
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 60000);
    };

    // ------------------------------------------------------------------
    // Words
    // ------------------------------------------------------------------

    C.bytes = function (n) {
        n = Number(n) || 0;
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        while (n >= 1024 && i < units.length - 1) {
            n /= 1024;
            i++;
        }
        return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + units[i];
    };
    C.time = function (seconds) {
        seconds = Math.max(0, Math.round(Number(seconds) || 0));
        const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
    };
    /** "2 min left", "15 s left" */
    C.left = (s) => (s == null ? '' : s >= 90 ? Math.round(s / 60) + ' min left' : Math.max(1, Math.round(s)) + ' s left');
    /** "75% smaller", "12% bigger", "about the same size" */
    C.saved = function (before, after) {
        if (!before || !after) return '';
        const d = Math.round((1 - after / before) * 100);
        return d >= 1 ? d + '% smaller' : d <= -1 ? -d + '% bigger' : 'about the same size';
    };
    /** "1920 × 1080 · 30 fps · H.264 · 2:05" */
    const CODECS = { avc: 'H.264', hevc: 'H.265', vp8: 'VP8', vp9: 'VP9', av1: 'AV1', aac: 'AAC', opus: 'Opus', mp3: 'MP3', vorbis: 'Vorbis', flac: 'FLAC' };
    C.codecName = (c) => CODECS[c] || (c && /^pcm/.test(c) ? 'PCM' : c || '');
    C.describe = function (info) {
        const bits = [];
        if (info.hasVideo) bits.push(info.width + ' × ' + info.height, info.fps ? Math.round(info.fps) + ' fps' : '', C.codecName(info.videoCodec));
        if (info.hasAudio) bits.push((info.hasVideo ? '' : 'Sound · ') + C.codecName(info.audioCodec));
        bits.push(C.time(info.seconds));
        return bits.filter(Boolean).join(' · ');
    };
})();
