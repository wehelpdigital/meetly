/*
 * Meetly: recordings sent to the host's own Google Drive or Dropbox, from
 * this browser. Meetly never holds the video: the server (CloudSave) only
 * opens the upload and checks the result.
 *
 *   MeetlyCloud.send(file, opts)   one file: start → the pieces straight to Google or Dropbox → done.
 *                                  opts: url (the recording's recordings.cloud), api(url, body) → the
 *                                  answer's data, name, onProgress(0..1). Resolves with the recording's
 *                                  cloud state; rejects with a message for people.
 *
 * YouTube (a video from the editor, VideoEditorController::youtube) is the
 * same resumable upload as Google Drive: its start says kind google, where
 * YouTube, and the finished answer is the video, whose id is sent as fileId.
 *
 * A Facebook Page (VideoEditorController::facebook) says kind relay: the
 * Page's token stays on the server, so each piece goes to Meetly
 * (opts.piece({start}, blob) → {start, end}: the bytes Facebook wants next),
 * which passes it straight on to Facebook and keeps none of it.
 *
 * Google: a resumable upload the server opened for this page's address;
 * 16 MB pieces (PUT, Content-Range), 308 = send more (Range says how much
 * arrived), 200/201 = the file. After a dropped connection it asks how much
 * arrived ("bytes *\/total") and carries on from there; an upload Google
 * refuses or let expire starts again once.
 * Dropbox: an upload session (start, append_v2, finish) with a short
 * write-only token; a wrong offset is corrected from Dropbox's answer, and a
 * token that ran out is replaced (step token).
 *
 * In the meeting room (Meet.C.cloud, the host's, with saving switched on):
 * each recording, once saved on this computer (meet-recorder.js emits
 * rec-file), is sent. While other people are still in the meeting it waits
 * until the meeting ends (or Send now), so the call keeps its bandwidth.
 * Studio > Record and the end screen show how it is going, and the tab warns
 * before it closes with a recording not sent yet. One that did not make it is
 * sent later from the Recordings page (the host picks the file).
 */
(function () {
    'use strict';

    const CHUNK = 16 * 1024 * 1024; // a multiple of 256 KB (Google) and of 4 MB (Dropbox)
    const WAITS = [1, 2, 4, 8, 15, 30, 30, 30];
    const sleep = (s) => new Promise((resolve) => setTimeout(resolve, s * 1000));
    const passing = (status) => status === 0 || status === 429 || status >= 500;

    /** One request with upload progress (fetch has none): resolves with the request whatever its status, rejects when the connection drops. */
    function request(method, url, headers, body, onSent) {
        return new Promise((resolve, reject) => {
            const x = new XMLHttpRequest();
            x.open(method, url);
            Object.keys(headers || {}).forEach((k) => x.setRequestHeader(k, headers[k]));
            if (onSent && x.upload) x.upload.onprogress = (e) => onSent(e.loaded);
            x.onload = () => resolve(x);
            x.onerror = x.ontimeout = x.onabort = () => reject(Object.assign(new Error('The connection dropped while sending.'), { network: true }));
            x.send(body === undefined ? null : body);
        });
    }
    function json(x) {
        try {
            return JSON.parse(x.responseText || 'null');
        } catch (e) {
            return null;
        }
    }
    /** The first value under key anywhere in o (Dropbox nests correct_offset). */
    function dig(o, key) {
        if (!o || typeof o !== 'object') return undefined;
        if (key in o) return o[key];
        for (const k of Object.keys(o)) {
            const v = dig(o[k], key);
            if (v !== undefined) return v;
        }
        return undefined;
    }

    // ------------------------------------------------------------------
    // Google Drive
    // ------------------------------------------------------------------

    async function toGoogle(file, start, sent) {
        const total = file.size;
        const where = start.where || 'Google Drive', what = start.where ? 'the video' : 'the recording';
        let at = 0;
        let tries = 0;
        /** What Google's answer means: {file} all there, {at} send from here, {retry} try again soon. */
        const answer = (x, end) => {
            if (x.status === 200 || x.status === 201) return { file: json(x) || {} };
            if (x.status === 308) {
                const range = /-(\d+)\s*$/.exec(x.getResponseHeader('Range') || '');
                return { at: range ? Number(range[1]) + 1 : end };
            }
            const j = json(x);
            const why = JSON.stringify((j && j.error) || '');
            if (passing(x.status) || (x.status === 403 && /rateLimitExceeded/i.test(why))) return { retry: true };
            if (/storageQuotaExceeded/.test(why)) throw new Error('Your Google Drive is full. Make room in it, then send the recording again.');
            if (/uploadLimitExceeded/.test(why)) throw new Error('This channel has uploaded as many videos as YouTube allows for today. Try again tomorrow.');
            if (/quotaExceeded/.test(why)) throw new Error('Your Google project has used up what YouTube allows for today. Try again tomorrow.');
            // Google's rule: after any other refusal this upload is over, and a new one starts from the beginning
            throw Object.assign(new Error(where + ' refused ' + what + ' (' + x.status + (j && j.error && j.error.message ? ': ' + j.error.message : '') + ').'), { expired: true });
        };
        const ask = async (headers, from, end) => {
            try {
                return answer(await request('PUT', start.url, headers, end > from ? file.slice(from, end) : undefined, end > from ? (n) => sent(from + n) : null), end);
            } catch (e) {
                if (e.network) return { retry: true };
                throw e;
            }
        };
        for (;;) {
            const end = Math.min(total, at + CHUNK);
            let got = await ask({ 'Content-Range': 'bytes ' + at + '-' + (end - 1) + '/' + total }, at, end);
            while (got.retry) {
                if (tries >= WAITS.length) throw new Error(where + ' could not be reached for a while. Check the internet connection.');
                await sleep(WAITS[tries++]);
                got = await ask({ 'Content-Range': 'bytes */' + total }, 0, 0); // how much arrived
                if (got.at === 0 && at > 0) got = { at }; // no Range read: carry on where we were
            }
            if (got.file) {
                sent(total);
                return got.file;
            }
            tries = 0;
            at = Math.min(total, got.at);
            sent(at);
        }
    }

    // ------------------------------------------------------------------
    // Dropbox
    // ------------------------------------------------------------------

    /** Dropbox-API-Arg is a header: JSON with everything past ASCII escaped. */
    const header = (o) => JSON.stringify(o).replace(/[\u007f-\uffff]/g, (c) => '\\u' + ('0000' + c.charCodeAt(0).toString(16)).slice(-4));

    async function toDropbox(file, start, newToken, sent) {
        const total = file.size;
        let token = start.token;
        let at = 0;
        let session = null;
        let tries = 0;
        for (;;) {
            const finishing = !!session && total - at <= CHUNK;
            const end = Math.min(total, at + CHUNK);
            const path = !session ? 'upload_session/start' : finishing ? 'upload_session/finish' : 'upload_session/append_v2';
            const arg = !session ? { close: false }
                : finishing ? { cursor: { session_id: session, offset: at }, commit: { path: start.path, mode: 'add', autorename: true, mute: false } }
                    : { cursor: { session_id: session, offset: at }, close: false };
            const from = at;
            let x = null;
            try {
                x = await request('POST', 'https://content.dropboxapi.com/2/files/' + path,
                    { Authorization: 'Bearer ' + token, 'Dropbox-API-Arg': header(arg), 'Content-Type': 'application/octet-stream' },
                    file.slice(from, end), (n) => sent(from + n));
            } catch (e) {
                if (!e.network) throw e;
            }
            const j = x ? json(x) : null;
            if (x && x.status === 200) {
                tries = 0;
                if (!session) session = j && j.session_id;
                if (finishing) {
                    sent(total);
                    return j || {};
                }
                at = end;
                sent(at);
                continue;
            }
            const summary = String((j && j.error_summary) || '');
            if (x && x.status === 409 && /incorrect_offset/.test(summary) && typeof dig(j, 'correct_offset') === 'number') {
                at = dig(j, 'correct_offset'); // it had more (or less) than we thought
                continue;
            }
            if (x && x.status === 401 && tries < WAITS.length) {
                tries++;
                token = await newToken(); // the short token ran out
                continue;
            }
            if (x && x.status === 409 && /insufficient_space/.test(summary)) throw new Error('Your Dropbox is full. Make room in it, then send the recording again.');
            if (x && !passing(x.status)) throw new Error('Dropbox refused the recording (' + x.status + (summary ? ': ' + summary : '') + ').');
            if (tries >= WAITS.length) throw new Error('Dropbox could not be reached for a while. Check the internet connection.');
            await sleep(WAITS[tries++]);
        }
    }

    // ------------------------------------------------------------------
    // Through Meetly (a Facebook Page)
    // ------------------------------------------------------------------

    async function toMeetly(file, start, piece, sent) {
        if (typeof piece !== 'function') throw new Error('This page can’t send the video there.');
        const total = file.size, most = start.piece || 4 * 1024 * 1024;
        let at = Number(start.start) || 0, want = Number(start.end) || 0, tries = 0, stuck = 0;
        while (at < total) {
            const end = Math.min(total, at + most, want > at ? want : total);
            let next;
            try {
                next = await piece({ start: at }, file.slice(at, end));
            } catch (e) {
                // Meetly's own "no" (a 4xx) is the answer; a dropped connection or a busy moment is tried again
                if (e.status && e.status < 500 && e.status !== 429) throw Object.assign(e, { fromMeetly: true });
                if (tries >= WAITS.length) throw new Error('Facebook could not be reached for a while. Check the internet connection.');
                await sleep(WAITS[tries++]);
                continue;
            }
            tries = 0;
            const from = Number(next && next.start);
            if (!Number.isFinite(from) || (from <= at && from < total)) {
                if (++stuck > 3) throw new Error('Facebook stopped taking the video. Try again in a moment.');
            } else {
                stuck = 0;
            }
            if (Number.isFinite(from) && from >= 0) at = from;
            want = Number(next && next.end) || 0;
            sent(Math.min(at, total));
        }
        sent(total);
        return {};
    }

    // ------------------------------------------------------------------

    const Cloud = window.MeetlyCloud = {};

    Cloud.send = async function (file, opts) {
        if (!file || !file.size) throw new Error('The recording’s file is empty.');
        const api = (body) => opts.api(opts.url, body).catch((e) => {
            e.fromMeetly = true; // Meetly's answer: the server has the reason already
            throw e;
        });
        const sent = (n) => opts.onProgress && opts.onProgress(Math.min(1, n / file.size));
        const begin = () => api({ step: 'start', bytes: file.size, name: opts.name || file.name });
        let start = await begin();
        try {
            let reported = null;
            for (let round = 0; !reported; round++) {
                try {
                    if (start.kind === 'google') {
                        const f = await toGoogle(file, start, sent);
                        reported = { fileId: f.id };
                    } else if (start.kind === 'relay') {
                        reported = await toMeetly(file, start, opts.piece, sent);
                    } else {
                        const f = await toDropbox(file, start, () => api({ step: 'token' }).then((t) => t.token), sent);
                        reported = { id: f.id, path: f.path_display || f.path_lower, size: f.size };
                    }
                } catch (e) {
                    if (!e.expired || round) throw e;
                    start = await begin(); // a new upload, from the start
                }
            }
            return (await api(Object.assign({ step: 'done' }, reported))).cloud;
        } catch (e) {
            if (!e.fromMeetly) api({ step: 'failed', error: String(e.message || e).slice(0, 400) }).catch(() => null);
            throw e;
        }
    };

    // ------------------------------------------------------------------
    // In the meeting room
    // ------------------------------------------------------------------

    const Meet = window.Meet;
    if (!Meet || !Meet.C || !Meet.C.cloud) return;
    const cfg = Meet.C.cloud;
    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const jobs = []; // {id, title, file, name, state: waiting | sending | saved | failed, p, now, url, error}
    let left = false;
    let busy = false;

    Meet.cloud = { jobs, render };

    Meet.on('rec-file', ({ info, file, name }) => {
        if (!cfg.auto || !file || !info || !info.id || jobs.some((j) => j.id === info.id)) return;
        jobs.push({ id: info.id, title: info.title || 'Recording', file, name, state: 'waiting', p: 0 });
        pump();
    });
    Meet.on('left-room', () => {
        left = true;
        pump();
    });
    Meet.on('rec-state', () => render());
    // the others may have left by now
    setInterval(() => jobs.some((j) => j.state === 'waiting') && pump(), 15000);

    /** The next recording goes once nobody else is in (or the host left, or pressed Send now). */
    function pump() {
        render();
        if (busy) return;
        const job = jobs.find((j) => j.state === 'waiting' && (j.now || left || Meet.headcount() <= 1));
        if (job) send(job);
    }

    async function send(job) {
        busy = true;
        job.state = 'sending';
        job.p = 0;
        render();
        try {
            const cloud = await Cloud.send(job.file, {
                url: cfg.url.replace('__ID__', encodeURIComponent(job.id)),
                api: (url, body) => window.Studio.api('POST', url, body).then((r) => r.data),
                name: job.name,
                onProgress: (p) => {
                    job.p = p;
                    renderSoon();
                },
            });
            job.state = 'saved';
            job.url = cloud && cloud.url;
            Meet.toast('success', '“' + job.title + '” is saved to ' + cfg.name + '.', 'Saved to ' + cfg.name);
        } catch (e) {
            job.state = 'failed';
            job.error = e.message;
            Meet.toast('error', e.message + ' The recording is safe on this computer: send it later from Recordings.', 'Not saved to ' + cfg.name);
        }
        busy = false;
        pump();
    }

    function html() {
        return jobs.map((j) => {
            const t = '“' + esc(j.title) + '”';
            if (j.state === 'waiting') {
                return '<div class="mt-cloud"><i class="bx bx-cloud-upload"></i> ' + t + ' goes to ' + esc(cfg.name) + ' when the meeting ends. '
                    + '<button type="button" class="btn btn-sm btn-outline-light" data-cloud-now="' + j.id + '">Send now</button></div>';
            }
            if (j.state === 'sending') {
                const pct = Math.round(j.p * 100);
                return '<div class="mt-cloud"><div class="small">Sending ' + t + ' to ' + esc(cfg.name) + '… ' + pct + '%</div>'
                    + '<div class="progress mt-1" style="height:6px"><div class="progress-bar" style="width:' + pct + '%"></div></div></div>';
            }
            if (j.state === 'saved') {
                return '<div class="alert alert-success py-2 small mb-0"><i class="bx bx-check-circle"></i> ' + t + ' is saved to ' + esc(cfg.name) + '.'
                    + (j.url ? ' <a href="' + esc(j.url) + '" target="_blank" rel="noopener">Open it</a>' : '') + '</div>';
            }
            return '<div class="alert alert-danger py-2 small mb-0"><i class="bx bx-error"></i> ' + t + ' was not saved to ' + esc(cfg.name) + '. ' + esc(j.error)
                + ' <button type="button" class="btn btn-sm btn-outline-light" data-cloud-again="' + j.id + '">Try again</button></div>';
        }).join('');
    }
    function render() {
        const out = html();
        const panel = document.getElementById('mtCloud');
        if (panel) panel.innerHTML = out;
        const end = document.getElementById('mtEndCloud');
        if (end) {
            end.innerHTML = out;
            end.hidden = !out;
        }
    }
    let soon = 0;
    function renderSoon() {
        if (soon) return;
        soon = requestAnimationFrame(() => {
            soon = 0;
            render();
        });
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-cloud-now], [data-cloud-again]');
        if (!b) return;
        const id = Number(b.dataset.cloudNow || b.dataset.cloudAgain);
        const job = jobs.find((j) => j.id === id);
        if (!job || job.state === 'sending' || job.state === 'saved') return;
        job.state = 'waiting';
        job.now = true;
        pump();
    });

    window.addEventListener('beforeunload', (e) => {
        if (!jobs.some((j) => j.state === 'waiting' || j.state === 'sending')) return;
        e.preventDefault();
        e.returnValue = 'A recording is not in your ' + cfg.name + ' yet.';
    });
})();
