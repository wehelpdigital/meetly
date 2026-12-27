/*
 * Meetly Studio compositor (ported from DS AXIS Studio): shared client code (window.Studio).
 *
 *   Studio.api(method, url, body)       JSON request with the CSRF token (retried once on 419)
 *   Studio.retry(fn)                    fn() again after 1, 2, 4, 8, 15, 30 s while it fails for a passing reason
 *   Studio.upload(blob, info, progress) chunked upload into the Studio library (retried, resumable)
 *   Studio.probe(blob)                  kind, size, duration and a thumbnail of a file
 *   Studio.fetchBlob(url, progress)     a file as a Blob, with download progress
 *   Studio.sfx(name, sampleRate)        a built-in sound effect as samples
 *   Studio.mediabunny()                 the video encoder/decoder library, loaded once
 *
 * Classic script (no build step): every Studio page loads it first.
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    Studio.esc = function (value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    };

    Studio.clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    Studio.uid = function (prefix) {
        return (prefix || 'i') + Math.random().toString(36).slice(2, 9) + Date.now().toString(36).slice(-4);
    };

    /** 75.4 → "1:15.4" (tenths when asked), 3725 → "1:02:05". */
    Studio.time = function (seconds, tenths) {
        seconds = Math.max(0, Number(seconds) || 0);
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        const s = Math.floor(seconds % 60);
        let out = (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
        if (tenths) {
            out += '.' + Math.floor((seconds * 10) % 10);
        }
        return out;
    };

    Studio.bytes = function (n) {
        n = Number(n) || 0;
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        while (n >= 1024 && i < units.length - 1) {
            n /= 1024;
            i++;
        }
        return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + units[i];
    };

    Studio.sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    Studio.toast = function (type, message, title) {
        if (window.toastr) {
            window.toastr[type](message, title || '');
        } else if (window.Meet && window.Meet.toast) {
            window.Meet.toast(type, message, title); // Meetly's room page has its own toasts
        } else {
            console[type === 'error' ? 'error' : 'log'](message);
        }
    };

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    function csrf() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    async function refreshCsrf() {
        try {
            // Meetly: the room page sets Studio.csrfUrl (route meet.csrf)
            const res = await fetch(Studio.csrfUrl || '/csrf-token', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await res.json();
            if (data && data.token) {
                document.querySelector('meta[name="csrf-token"]').setAttribute('content', data.token);
                return true;
            }
        } catch (e) { /* the retry below fails on its own */ }
        return false;
    }

    /** A JSON request; resolves with the JSON, rejects with an Error whose message is fit for the screen. */
    Studio.api = async function (method, url, body, options) {
        options = options || {};
        const send = () => {
            const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' };
            let payload;
            if (body instanceof Blob || body instanceof ArrayBuffer) {
                headers['Content-Type'] = 'application/octet-stream';
                payload = body;
            } else if (body !== undefined && body !== null && method !== 'GET') {
                headers['Content-Type'] = 'application/json';
                payload = JSON.stringify(body);
            }
            return fetch(url, { method, headers, body: payload, credentials: 'same-origin', signal: options.signal });
        };
        let res = await send();
        if (res.status === 419 && await refreshCsrf()) {
            res = await send();
        }
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (!res.ok || (data && data.success === false)) {
            let message = (data && (data.message || (data.errors && Object.values(data.errors)[0]))) || ('The server answered ' + res.status + '.');
            if (Array.isArray(message)) {
                message = message[0];
            }
            const err = new Error(message);
            err.status = res.status;
            err.data = data;
            throw err;
        }
        return data;
    };

    Studio.get = (url, params) => {
        const q = params ? '?' + new URLSearchParams(params).toString() : '';
        return Studio.api('GET', url + q);
    };

    // ------------------------------------------------------------------
    // Media: probing, thumbnails, downloads
    // ------------------------------------------------------------------

    Studio.kindOf = function (mime, name) {
        mime = String(mime || '');
        if (mime.startsWith('video/')) return 'video';
        if (mime.startsWith('image/')) return 'image';
        if (mime.startsWith('audio/')) return 'audio';
        const ext = String(name || '').split('.').pop().toLowerCase();
        if (['mp4', 'mov', 'webm', 'mkv', 'm4v'].includes(ext)) return 'video';
        if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) return 'image';
        if (['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'opus'].includes(ext)) return 'audio';
        return null;
    };

    function once(target, event, timeout) {
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                target.removeEventListener(event, ok);
                reject(new Error('Timed out waiting for ' + event));
            }, timeout || 15000);
            function ok(e) {
                clearTimeout(timer);
                target.removeEventListener(event, ok);
                resolve(e);
            }
            target.addEventListener(event, ok);
        });
    }
    Studio.once = once;

    /** A frame of a video/image as a small JPEG data URL. */
    Studio.snapshot = function (source, sw, sh, maxSide) {
        maxSide = maxSide || 480;
        const scale = Math.min(1, maxSide / Math.max(sw, sh));
        const c = document.createElement('canvas');
        c.width = Math.max(2, Math.round(sw * scale));
        c.height = Math.max(2, Math.round(sh * scale));
        c.getContext('2d').drawImage(source, 0, 0, c.width, c.height);
        try {
            return c.toDataURL('image/jpeg', 0.72);
        } catch (e) {
            return null;
        }
    };

    /**
     * What a file is: {kind, width, height, duration, thumb}. A MediaRecorder
     * WebM says its duration is Infinity until the end is sought once.
     */
    Studio.probe = async function (blob, name) {
        const kind = Studio.kindOf(blob.type, name || blob.name);
        const url = URL.createObjectURL(blob);
        try {
            if (kind === 'image') {
                const img = new Image();
                img.src = url;
                await img.decode();
                return { kind, width: img.naturalWidth, height: img.naturalHeight, duration: null, thumb: Studio.snapshot(img, img.naturalWidth, img.naturalHeight) };
            }
            if (kind === 'audio') {
                const a = document.createElement('audio');
                a.preload = 'metadata';
                a.src = url;
                await once(a, 'loadedmetadata');
                return { kind, width: null, height: null, duration: isFinite(a.duration) ? a.duration : null, thumb: null };
            }
            if (kind === 'video') {
                const v = document.createElement('video');
                v.preload = 'auto';
                v.muted = true;
                v.playsInline = true;
                v.src = url;
                await once(v, 'loadedmetadata');
                let duration = v.duration;
                if (!isFinite(duration)) {
                    v.currentTime = 1e7;
                    await once(v, 'durationchange', 8000).catch(() => null);
                    duration = isFinite(v.duration) ? v.duration : null;
                }
                const at = duration ? Math.min(0.8, duration / 3) : 0;
                v.currentTime = at;
                await once(v, 'seeked', 8000).catch(() => null);
                const thumb = v.videoWidth ? Studio.snapshot(v, v.videoWidth, v.videoHeight) : null;
                return { kind, width: v.videoWidth || null, height: v.videoHeight || null, duration, thumb };
            }
            return { kind: null };
        } finally {
            URL.revokeObjectURL(url);
        }
    };

    /** Bytes per piece when downloading a file (Studio.fetchBlob). */
    Studio.fetchPiece = 8 * 1024 * 1024;

    /**
     * Downloads a file into a Blob, reporting 0..1. In pieces (HTTP Range
     * requests): on the production bucket every byte passes through PHP, and
     * one long request for a whole video can be cut off half-way (Chrome then
     * says only "network error"). Each piece is a short request, retried when
     * the connection drops. A server that ignores Range (200) is read whole.
     */
    Studio.fetchBlob = async function (url, onProgress, signal) {
        const piece = Studio.fetchPiece;
        const get = async (from, to) => {
            for (let tries = 0; ; tries++) {
                try {
                    const res = await fetch(url, { credentials: 'same-origin', signal, headers: { Range: 'bytes=' + from + '-' + to } });
                    if (res.status !== 206 && res.status !== 200) {
                        const err = new Error('the server answered ' + res.status);
                        err.status = res.status;
                        throw err;
                    }
                    return { res, buf: await res.arrayBuffer() };
                } catch (e) {
                    const fatal = (signal && signal.aborted) || (e.status && e.status < 500 && e.status !== 429);
                    if (fatal || tries >= 3) {
                        throw new Error(e.status ? 'Could not load the file (' + e.message + ').' : 'The connection dropped while loading the file. Check the internet connection and try again.');
                    }
                    await Studio.sleep(800 * (tries + 1));
                }
            }
        };
        const first = await get(0, piece - 1);
        const type = first.res.headers.get('Content-Type') || '';
        if (first.res.status === 200) {
            onProgress && onProgress(1);
            return new Blob([first.buf], { type });
        }
        const total = Number(String(first.res.headers.get('Content-Range') || '').split('/')[1]) || first.buf.byteLength;
        const parts = [first.buf];
        let got = first.buf.byteLength;
        onProgress && onProgress(Math.min(1, got / total));
        while (got < total) {
            const next = await get(got, Math.min(total, got + piece) - 1);
            if (!next.buf.byteLength) throw new Error('Could not load the file (an empty piece came back).');
            parts.push(next.buf);
            got += next.buf.byteLength;
            onProgress && onProgress(Math.min(1, got / total));
        }
        return new Blob(parts, { type });
    };

    // ------------------------------------------------------------------
    // Chunked upload into the library
    // ------------------------------------------------------------------

    /** Pauses between tries of one request that failed for a reason that passes (ms). */
    Studio.uploadPauses = [1000, 2000, 4000, 8000, 15000, 30000];

    /** Worth another try: the connection dropped (no status), the server was busy (5xx, 429, 408), or the token was stale (419). */
    const passing = (e) => !e.status || e.status >= 500 || e.status === 429 || e.status === 408 || e.status === 419;

    /** fn() again after each pause while it fails for a reason that passes; the last error otherwise. */
    async function withRetries(fn, onRetry) {
        for (let tries = 0; ; tries++) {
            try {
                return await fn();
            } catch (e) {
                if (!passing(e) || tries >= Studio.uploadPauses.length) throw e;
                if (onRetry) onRetry(e, tries + 1);
                await Studio.sleep(Studio.uploadPauses[tries]);
            }
        }
    }

    Studio.retry = withRetries;

    /** An upload's failure, written for people: what happened, how far it got, what to do. */
    function uploadError(e, sent, total, resumable) {
        const at = total > 0 ? ' (at ' + Math.min(99, Math.floor(sent * 100 / total)) + '%)' : '';
        const again = resumable ? ' Then try again: it continues where it stopped.' : ' Then try again.';
        let message;
        if (!e.status) {
            message = 'The connection dropped while uploading' + at + '. Check the internet connection.' + again;
        } else if (e.status === 401 || e.status === 419) {
            message = 'Your LemonJuice sign-in expired while uploading' + at + '. Sign in again in another tab.' + again;
        } else if (e.status >= 500 || e.status === 429 || e.status === 408) {
            message = 'LemonJuice’s storage did not answer while uploading' + at + ' (' + String(e.message || e.status).replace(/\.$/, '') + '). Wait a minute.' + again;
        } else {
            return e; // the server's own words (the library is full, the file is too big...)
        }
        const err = new Error(message);
        err.status = e.status;
        err.data = e.data;
        return err;
    }

    /**
     * info: {kind?, name, source, projectId?, meta?, width?, height?, duration?, thumb?, resume?, onState?}
     * Resolves with the media row ({id, url, ...}).
     *
     * In chunks (the server's chunkSize: 5 MiB, 2 MiB on a local disk, small
     * enough to arrive within the host's request time limit). Each chunk, and
     * the finish, is tried again after 1, 2, 4, 8, 15 and 30 s when the
     * connection drops or the server is busy (a chunk that arrived cut short
     * too: 503); a 419 gets a fresh CSRF token first (Studio.api). The server
     * acknowledges a chunk it already has, so a try after a lost answer is
     * safe; one out of step is answered 409 with the chunk it expects, and
     * sending goes on from there. A stored file that is not whole (410
     * restart) is uploaded once more from the start. A failure says what
     * happened in words for people.
     *
     * info.resume: an object the caller keeps (the recorder keeps it on the
     * private disk) so a failed upload continues where it stopped instead of
     * starting over: {key, chunkSize, size, next, mediaId} is written into it
     * as the chunks go in (info.onState(resume) after each, to save it), and the
     * upload stays open on the server when it fails (one left alone for 24 hours
     * is thrown away by meet:prune; then it starts over). Without it, a failed
     * upload is aborted, as before.
     */
    Studio.upload = async function (blob, info, onProgress) {
        info = info || {};
        const routes = Studio.routes || {};
        const state = info.resume || null;
        const saveState = () => {
            if (state && info.onState) {
                try {
                    info.onState(state);
                } catch (e) { /* the caller's own trouble */ }
            }
        };
        let probe = {};
        if (info.width === undefined || info.duration === undefined || info.thumb === undefined) {
            try {
                probe = await Studio.probe(blob, info.name);
            } catch (e) {
                probe = {};
            }
        }
        const kind = info.kind || probe.kind || Studio.kindOf(blob.type, info.name);
        if (!kind) {
            throw new Error('This kind of file cannot be used here: ' + (info.name || blob.type));
        }
        const begin = async () => {
            const start = await withRetries(() => Studio.api('POST', routes.uploadStart, {
                kind,
                name: info.name || ('studio-' + kind),
                mime: blob.type || 'application/octet-stream',
                size: blob.size,
                source: info.source || 'upload',
                projectId: info.projectId || null,
                meta: info.meta || null,
            }));
            const up = { key: start.data.uploadKey, size: start.data.chunkSize, next: 0, mediaId: start.data.media ? start.data.media.id : null };
            if (state) {
                Object.assign(state, { key: up.key, chunkSize: up.size, size: blob.size, next: 0, mediaId: up.mediaId });
                saveState();
            }
            return up;
        };

        let up = null;
        let resumed = false;
        try {
            if (state && state.key && state.size === blob.size && state.chunkSize > 0) {
                up = { key: state.key, size: state.chunkSize, next: Math.max(0, state.next || 0), mediaId: state.mediaId || null };
                resumed = true;
            } else {
                if (state && state.key) {
                    Studio.api('POST', routes.uploadAbort, { key: state.key }).catch(() => null); // another file's: it goes
                }
                up = await begin();
            }
        } catch (e) {
            throw uploadError(e, 0, blob.size, false);
        }

        let resyncs = 0, restarted = false;
        /** Sends the chunks from up.next on; a 409 with the chunk the server expects goes on from there. */
        const sendChunks = async () => {
            const parts = Math.max(1, Math.ceil(blob.size / up.size));
            if (onProgress) onProgress(Math.min(1, up.next / parts));
            for (let i = up.next; i < parts; i++) {
                const piece = blob.slice(i * up.size, Math.min(blob.size, (i + 1) * up.size));
                try {
                    await withRetries(() => Studio.api('POST', routes.uploadChunk + '?key=' + encodeURIComponent(up.key) + '&index=' + i, piece));
                } catch (e) {
                    const expected = e.data && Number.isInteger(e.data.next) ? e.data.next : -1;
                    if (e.status === 409 && expected >= 0 && expected < parts && resyncs++ < 20) {
                        // the server has every chunk before `expected` (a lost answer, another try): on from there
                        i = expected - 1;
                        continue;
                    }
                    throw e;
                }
                up.next = i + 1;
                if (state) {
                    state.next = up.next;
                    saveState();
                }
                if (onProgress) onProgress((i + 1) / parts);
            }
        };
        let lost = false;
        const finish = () => withRetries(async () => {
            try {
                return await Studio.api('POST', routes.uploadFinish, {
                    key: up.key,
                    width: info.width !== undefined ? info.width : (probe.width || null),
                    height: info.height !== undefined ? info.height : (probe.height || null),
                    duration: info.duration !== undefined ? info.duration : (probe.duration || null),
                    thumb: info.thumb !== undefined ? info.thumb : (probe.thumb || null),
                });
            } catch (e) {
                if (!e.status) lost = true;
                // the first finish went through but its answer was lost: the file is in (the caller checks it)
                if (lost && e.status === 404 && up.mediaId) return { data: { id: up.mediaId, unconfirmed: true } };
                throw e;
            }
        });
        try {
            try {
                await sendChunks();
            } catch (e) {
                if (!(resumed && e.status === 404)) throw e;
                // the upload it continued is gone on the server (thrown away, or finished): once more from the start
                resumed = false;
                up = await begin();
                await sendChunks();
            }
            let done;
            try {
                done = await finish();
            } catch (e) {
                if (!(e.status === 410 && e.data && e.data.restart) || restarted) throw e;
                // the stored copy was not whole (thrown away on the server): once more from the start
                restarted = true;
                resumed = false;
                up = await begin();
                await sendChunks();
                lost = false;
                done = await finish();
            }
            if (state) {
                Object.assign(state, { key: null, next: 0 });
                saveState();
            }
            return done.data;
        } catch (e) {
            if (!state) Studio.api('POST', routes.uploadAbort, { key: up.key }).catch(() => null);
            throw uploadError(e, up.next * up.size, blob.size, !!state);
        }
    };

    Studio.download = function (blob, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 4000);
    };

    // ------------------------------------------------------------------
    // Built-in sound effects (synthesised: no file, no licence)
    // ------------------------------------------------------------------

    Studio.SFX = {
        pop: { label: 'Pop', seconds: 0.18 },
        bubble: { label: 'Bubble pop', seconds: 0.16 },
        swell: { label: 'Soft swell', seconds: 0.75 },
        ding: { label: 'Ding', seconds: 1.3 },
        chime: { label: 'Chime', seconds: 1.4 },
        whoosh: { label: 'Whoosh', seconds: 0.7 },
        click: { label: 'Click', seconds: 0.05 },
        boom: { label: 'Boom', seconds: 1.0 },
        tick: { label: 'Tick', seconds: 0.08 },
    };

    const sfxCache = new Map();

    /** A sound effect as one Float32Array of mono samples at `rate`. */
    Studio.sfx = function (name, rate) {
        const key = name + '@' + rate;
        if (sfxCache.has(key)) return sfxCache.get(key);
        const def = Studio.SFX[name];
        if (!def) return null;
        const n = Math.ceil(def.seconds * rate);
        const out = new Float32Array(n);
        const tau = Math.PI * 2;
        let seed = 12345;
        const noise = () => {
            seed = (seed * 1103515245 + 12345) & 0x7fffffff;
            return (seed / 0x3fffffff) - 1;
        };
        if (name === 'pop') {
            let phase = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 220 + 900 * Math.exp(-t * 40);
                phase += tau * f / rate;
                out[i] = Math.sin(phase) * Math.exp(-t * 28) * 0.9;
            }
        } else if (name === 'ding' || name === 'chime') {
            const notes = name === 'ding' ? [[1318.5, 0]] : [[987.8, 0], [1318.5, 0.16]];
            for (const [f, at] of notes) {
                for (let i = Math.floor(at * rate); i < n; i++) {
                    const t = i / rate - at;
                    const env = Math.exp(-t * 3.2) * Math.min(1, t * 400);
                    out[i] += (Math.sin(tau * f * t) * 0.55 + Math.sin(tau * f * 2.01 * t) * 0.2 + Math.sin(tau * f * 3.02 * t) * 0.08) * env * 0.7;
                }
            }
        } else if (name === 'whoosh') {
            // band-passed noise sweeping up then fading (state-variable filter)
            let low = 0, band = 0;
            for (let i = 0; i < n; i++) {
                const t = i / n;
                const fc = 300 + 3200 * Math.sin(Math.PI * t * 0.9);
                const f = 2 * Math.sin(Math.PI * fc / rate);
                const high = noise() - low - 0.7 * band;
                band += f * high;
                low += f * band;
                out[i] = band * Math.sin(Math.PI * t) * 0.6;
            }
        } else if (name === 'bubble') {
            // A bubble popping: a round tone whose pitch jumps up as it
            // bursts (about 420 Hz to 1.5 kHz in a few hundredths of a
            // second), a tiny click at the burst, gone in a blink.
            let phase = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 420 * (1 + 2.6 * (1 - Math.exp(-t * 30)));
                phase += tau * f / rate;
                const env = Math.min(1, t * 330) * Math.exp(-t * 28);
                const tone = Math.sin(phase) * 0.8 + Math.sin(phase * 2) * 0.12 * Math.exp(-t * 60);
                const tail = Math.min(1, (n - i) / (rate * 0.012)); // no click where it ends
                out[i] = (tone * env + noise() * 0.22 * Math.exp(-t * 900)) * tail;
            }
        } else if (name === 'swell') {
            // a soft airy lift (wide band of noise rising) that lands on a faint, high bell
            let low = 0, band = 0;
            const at = 0.42, bell = 1568;
            for (let i = 0; i < n; i++) {
                const t = i / n;
                const fc = 450 + 2300 * t;
                const f = 2 * Math.sin(Math.PI * fc / rate);
                const high = noise() - low - 0.95 * band;
                band += f * high;
                low += f * band;
                const s = i / rate;
                const air = band * Math.pow(Math.sin(Math.PI * Math.min(1, s / (at + 0.12))), 2) * 0.3;
                const ring = s >= at ? (Math.sin(tau * bell * (s - at)) * 0.7 + Math.sin(tau * bell * 2 * (s - at)) * 0.15) * Math.exp(-(s - at) * 9) * Math.min(1, (s - at) * 300) * 0.16 : 0;
                out[i] = air + ring;
            }
        } else if (name === 'click' || name === 'tick') {
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                out[i] = (name === 'tick' ? Math.sin(tau * 2400 * t) : noise()) * Math.exp(-t * (name === 'tick' ? 90 : 160)) * 0.7;
            }
        } else if (name === 'boom') {
            let phase = 0, low = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 40 + 110 * Math.exp(-t * 9);
                phase += tau * f / rate;
                low += 0.05 * (noise() - low);
                out[i] = (Math.sin(phase) * 0.9 + low * 1.6) * Math.exp(-t * 4.2) * 0.85;
            }
        }
        sfxCache.set(key, out);
        return out;
    };

    /** The effect as an AudioBuffer of `ctx` (an AudioContext or OfflineAudioContext). */
    Studio.sfxBuffer = function (ctx, name) {
        const samples = Studio.sfx(name, ctx.sampleRate);
        if (!samples) return null;
        const buf = ctx.createBuffer(1, samples.length, ctx.sampleRate);
        buf.copyToChannel(samples, 0);
        return buf;
    };

    // ------------------------------------------------------------------
    // Mediabunny (MP4 encode/decode in the browser, WebCodecs)
    // ------------------------------------------------------------------

    let bunny = null;
    Studio.mediabunny = function () {
        if (!bunny) {
            bunny = import(Studio.mediabunnyUrl || '/studio-app/vendor/mediabunny.min.js');
        }
        return bunny;
    };

    Studio.canExport = function () {
        return typeof window.VideoEncoder === 'function' && typeof window.AudioEncoder === 'function' && typeof window.OfflineAudioContext === 'function';
    };
})();
