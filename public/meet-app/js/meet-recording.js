/*
 * Meetly: one recording after the meeting (window.MeetRec). Port of DS
 * AXIS's meet-recording.js, without jQuery / Bootstrap.
 *
 * The page (resources/views/recordings/show.blade.php): the player, rename,
 * downloads (original / edited copy), the transcript (speakers, search,
 * click a line to seek, copy), the AI summary (Summarize: overview, key
 * points, decisions, action items with owners, chapters, quotes, tags; the
 * recording is transcribed first when it has no transcript), highlight clips
 * (play, edit, add one from the player, find them with AI, save one as its
 * own video), the edited copy and the share page. Statuses refresh every 5 s
 * while the recording is still saving or a transcript / AI pass / summary is
 * on its way (TranscribeRecording / FindClips / SummarizeRecording, or
 * recordings:run). Nothing is transcribed or sent to AI unless a button here
 * is pressed. A recording that is not uploaded (status local) says it is on
 * the computer that recorded it, and how to upload it from the meeting room.
 *
 * The plan shows here as it is enforced on the server: a transcript uses
 * the plan's AI minutes, AI clips and summaries come with Starter and up;
 * the server's 402 answers carry an upgrade link.
 *
 * "Save as video", all in this browser:
 *   1. cut [start, end] out of the ORIGINAL with Mediabunny, reading the file
 *      by HTTP ranges (UrlSource, same origin), into an H.264/AAC MP4 (the AAC
 *      encoder extension when the browser has none);
 *   2. Studio.upload it to the library (source "clip"; size, length, thumb);
 *   3. POST recordings.clips.action made {mediaId}: the clip now has a file
 *      to play and download (deleting the clip deletes the file).
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const M = window.MeetRec = window.MeetRec || {};
    const C = window.MEET_REC || null;

    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    // ------------------------------------------------------------------
    // Times
    // ------------------------------------------------------------------

    M.fmt = (sec, tenths) => (Studio.time ? Studio.time(sec, tenths) : String(sec));

    /** A chapter time as YouTube lists it: "00:00", "04:05", "1:02:03". */
    M.stamp = function (sec) {
        sec = Math.max(0, Math.floor(Number(sec) || 0));
        const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        const two = (n) => String(n).padStart(2, '0');
        return h ? h + ':' + two(m) + ':' + two(s) : two(m) + ':' + two(s);
    };

    /** "1:02.5", "62.5", "1:01:02" → seconds (null when it is not a time). */
    M.parseTime = function (v) {
        v = String(v === null || v === undefined ? '' : v).trim().replace(',', '.');
        if (!v) return null;
        if (/^\d+(\.\d+)?$/.test(v)) return Number(v);
        const m = /^(?:(\d+):)?(\d{1,3}):(\d{1,2}(?:\.\d+)?)$/.exec(v);
        if (!m) return null;
        return Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]);
    };

    // ------------------------------------------------------------------
    // Cutting (Mediabunny, in this browser)
    // ------------------------------------------------------------------

    let aacReady = null;
    async function ensureAac(MB, channels, rate) {
        let ok = false;
        try {
            ok = await MB.canEncodeAudio('aac', { numberOfChannels: channels || 2, sampleRate: rate || 48000 });
        } catch (e) {
            ok = false;
        }
        if (ok) return;
        if (!aacReady) {
            aacReady = import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => m.registerAacEncoder());
        }
        await aacReady;
    }

    const read = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);

    /** A link to the same file on this page's origin (a canvas and fetch need same origin). */
    M.sameOrigin = function (url) {
        try {
            const u = new URL(url, location.href);
            return u.origin === location.origin ? u.href : u.pathname + u.search;
        } catch (e) {
            return url;
        }
    };

    /** A clip's video bitrate by its size: ~3.5 Mbps at 720p, ~6 Mbps at 1080p (as the editor's copy). */
    M.videoBitrate = function (width, height) {
        const px = (width || 1280) * (height || 720), p720 = 1280 * 720, p1080 = 1920 * 1080;
        if (px >= p1080) return Math.round(6000000 * Math.min(1.6, px / p1080));
        if (px >= p720) return Math.round(3500000 + 2500000 * (px - p720) / (p1080 - p720));
        return Math.round(Math.max(1000000, 3500000 * px / p720));
    };

    /**
     * [start, end] of the file at `url` as an H.264/AAC MP4, read by HTTP ranges.
     * Resolves {buffer, width, height, duration}.
     */
    M.cut = async function (url, start, end, onProgress) {
        if (Studio.canExport && !Studio.canExport()) {
            throw new Error('This browser cannot make videos. Use Google Chrome or Microsoft Edge (version 110 or newer).');
        }
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const vt = await input.getPrimaryVideoTrack();
            if (!vt) throw new Error('The recording has no picture to cut a clip from.');
            const at = await input.getPrimaryAudioTrack();
            if (at) await ensureAac(MB, await read(at, 'getNumberOfChannels', 'numberOfChannels'), await read(at, 'getSampleRate', 'sampleRate'));
            const width = await read(vt, 'getDisplayWidth', 'displayWidth');
            const height = await read(vt, 'getDisplayHeight', 'displayHeight');
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            // the editor's rates (~3.5 Mbps at 720p, ~6 at 1080p): Mediabunny's "high" made a 6 s 720p clip 13 MB
            const options = { input, output, trim: { start, end }, video: { codec: 'avc', bitrate: M.videoBitrate(width, height), forceTranscode: true } };
            if (at) options.audio = { codec: 'aac', bitrate: 128000 };
            const conversion = await MB.Conversion.init(options);
            if (!conversion.isValid) {
                const why = (conversion.discardedTracks || []).map((d) => d.reason).join(', ');
                throw new Error('This recording could not be cut into an MP4 here' + (why ? ' (' + why + ')' : '') + '.');
            }
            if (onProgress) conversion.onProgress = (p) => onProgress(clamp(Number(p) || 0, 0, 1));
            await conversion.execute();
            return { buffer: output.target.buffer, width, height, duration: end - start };
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    if (!C) return;

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    if (C.studio) {
        Studio.routes = Object.assign({}, Studio.routes || {}, C.studio.routes || {});
        Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
        Studio.aacEncoderUrl = C.studio.aacEncoderUrl;
        if (C.studio.csrfUrl) Studio.csrfUrl = C.studio.csrfUrl;
    }
    // Meetly's toasts, not toastr
    Studio.toast = function (type, message) {
        if (window.Meetly) window.Meetly.toast(message, type === 'error' || type === 'warning' ? 'error' : 'success');
    };

    const esc = Studio.esc;
    const $ = (sel, root) => (root || document).querySelector(sel);
    const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));
    const video = $('#mrVideo');
    const st = { d: null, editing: new Set(), making: null, preview: null, q: '', poll: null, userScrollAt: 0, nowLine: -1, adding: false };
    const busy = (s) => s === 'queued' || s === 'running';

    /** A Lucide icon (the page's <template id="ico-NAME">) as markup. */
    function ico(name, cls) {
        const t = document.getElementById('ico-' + name);
        if (!t) return '';
        const html = t.innerHTML.trim();
        return cls ? html.replace('class="mr-ico', 'class="mr-ico ' + cls) : html;
    }

    function toast(type, msg) {
        Studio.toast(type, msg);
    }

    async function copy(text, what) {
        if (window.Meetly) return window.Meetly.copy(String(text || ''), (what || 'Text') + ' copied');
        try {
            await navigator.clipboard.writeText(String(text || ''));
        } catch (e) { /* nothing more to try */ }
    }

    /** The confirm dialog; onYes may throw (its message is shown, the dialog stays). */
    function confirmAsk(title, text, button, onYes) {
        const dlg = $('#mrConfirm');
        $('#mrConfirmTitle').textContent = title;
        $('#mrConfirmText').textContent = text;
        const old = $('#mrConfirmGo');
        const go = old.cloneNode(true);
        old.replaceWith(go);
        go.textContent = button || 'Delete';
        go.addEventListener('click', async () => {
            go.disabled = true;
            go.innerHTML = ico('loader-circle', 'mr-spin-ico') + ' Working…';
            try {
                await onYes();
                dlg.close();
            } catch (e) {
                toast('error', e.message);
            } finally {
                go.disabled = false;
                go.textContent = button || 'Delete';
            }
        });
        if (dlg.showModal) dlg.showModal();
        else dlg.setAttribute('open', '');
    }

    const post = (url, body) => Studio.api('POST', url, body);
    const act = (action, extra) => post(C.routes.action, Object.assign({ action }, extra || {}));
    const clipUrl = (id) => C.routes.clipAction.replace(/\/0\/action$/, '/' + Number(id) + '/action');

    /** "*word*" → bold-highlighted, the rest escaped. */
    const stars = (s) => esc(s).replace(/\*([^*]+)\*/g, '<b>$1</b>');

    /** A note box: kind info | warn | error | upgrade | setup. */
    function note(kind, html) {
        const icon = { info: 'info', warn: 'triangle-alert', error: 'circle-alert', upgrade: 'crown', setup: 'settings', busy: 'loader-circle' }[kind] || 'info';
        return '<div class="mr-note mr-note-' + kind + '">' + ico(icon, kind === 'busy' ? 'mr-spin-ico' : '') + '<div>' + html + '</div></div>';
    }

    const upgradeLink = (label) => ' <a class="mr-link" href="' + esc(C.routes.upgrade) + '">' + esc(label || 'See plans') + ' ' + ico('arrow-up-right') + '</a>';

    /** An action's error: a 402 (the plan) shows an upgrade note where it happened. */
    function failed(e, where) {
        toast('error', e.message);
        if (e.status === 402 && where) {
            const box = $(where);
            if (box) box.innerHTML = note('upgrade', esc(e.message) + upgradeLink('Upgrade'));
        }
    }

    // ---------------- loading / refreshing ----------------

    async function load(first) {
        let res;
        try {
            res = await Studio.get(C.routes.data);
        } catch (e) {
            if (first) $('#mrTranscript').innerHTML = '<div class="mr-empty"><p class="mr-err">' + esc(e.message) + '</p></div>';
            schedulePoll(true);
            return;
        }
        const before = st.d;
        first = first || !before; // the first answer that came through sets the page up
        const d = st.d = res.data;
        if (first) setupPlayer();
        syncVideo();
        renderHead();
        renderStatus();
        renderTranscriptNote();
        const tKey = (x) => (x ? x.recording.transcriptStatus + '|' + x.transcript.length + '|' + (x.transcript.length ? x.transcript[x.transcript.length - 1].e : '') : '');
        if (first || tKey(before) !== tKey(d)) renderTranscript();
        const cKey = (x) => (x ? x.recording.aiStatus + '|' + JSON.stringify(x.clips) + '|' + !!x.video : '');
        // an open edit form keeps what is being typed: the list catches up after Save or Cancel
        if (first || (cKey(before) !== cKey(d) && !st.editing.size)) renderClips();
        const nKey = (x) => (x ? [x.recording.aiStatus, x.recording.summaryStatus, x.recording.summaryError, x.recording.transcriptStatus, x.recording.state, JSON.stringify(x.notes), x.transcript.length].join('|') : '');
        if (first || nKey(before) !== nKey(d)) renderNotes();
        if (first || !before.video !== !d.video) renderShare();
        const eKey = (x) => (x ? JSON.stringify([x.editedMedia, x.episodeUsesEdit, x.editedAt, x.edit && x.edit.updatedAt]) : '');
        if (first || eKey(before) !== eKey(d)) renderEdited();
        if (first && location.hash === '#edited') {
            const card = $('#mrEditedCard');
            if (card) {
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('is-new');
                setTimeout(() => card.classList.remove('is-new'), 2600);
            }
        }
        schedulePoll();
    }

    function schedulePoll(force) {
        clearTimeout(st.poll);
        const r = st.d && st.d.recording;
        if (force || (r && (busy(r.transcriptStatus) || busy(r.aiStatus) || busy(r.summaryStatus) || r.state === 'recording' || r.state === 'uploading'))) {
            st.poll = setTimeout(() => load(false), 5000);
        }
    }

    // ---------------- player ----------------

    /** The video into the player once it is in the library (a recording still uploading gets it later). */
    function syncVideo() {
        const d = st.d;
        if (d.video && !video.getAttribute('src')) {
            video.src = M.sameOrigin(d.video.url);
            if (d.video.thumb) video.poster = d.video.thumb;
        }
    }

    function setupPlayer() {
        video.addEventListener('timeupdate', onTime);
        video.addEventListener('pause', () => {
            if (st.preview) {
                st.preview = null;
                $$('.mr-clip.is-playing').forEach((el) => el.classList.remove('is-playing'));
            }
        });
        const box = $('#mrTranscript');
        box.addEventListener('wheel', () => (st.userScrollAt = Date.now()), { passive: true });
        box.addEventListener('touchmove', () => (st.userScrollAt = Date.now()), { passive: true });
    }

    function seek(t, play) {
        if (!st.d || !st.d.video) {
            toast('warning', 'The video is not in your library yet.');
            return;
        }
        video.currentTime = Math.max(0, Number(t) || 0);
        if (play) {
            const p = video.play();
            if (p && p.catch) p.catch(() => null);
        }
    }

    function onTime() {
        const t = video.currentTime;
        if (st.preview && t >= st.preview.end) {
            video.pause();
            st.preview = null;
            $$('.mr-clip.is-playing').forEach((el) => el.classList.remove('is-playing'));
        }
        // the line being said
        const tr = (st.d && st.d.transcript) || [];
        let lo = 0, hi = tr.length - 1, at = -1;
        while (lo <= hi) {
            const mid = (lo + hi) >> 1;
            if (tr[mid].s <= t + 0.05) {
                at = mid;
                lo = mid + 1;
            } else hi = mid - 1;
        }
        if (at !== st.nowLine) {
            st.nowLine = at;
            const box = $('#mrTranscript .mr-transcript');
            if (!box) return;
            $$('.mr-line.is-now', box).forEach((el) => el.classList.remove('is-now'));
            const el = at >= 0 ? box.querySelector('.mr-line[data-i="' + at + '"]') : null;
            if (el) {
                el.classList.add('is-now');
                if (!video.paused && Date.now() - st.userScrollAt > 5000) {
                    const top = el.offsetTop - box.offsetTop;
                    if (top < box.scrollTop || top > box.scrollTop + box.clientHeight - el.offsetHeight) box.scrollTop = top - box.clientHeight / 3;
                }
            }
        }
    }

    // ---------------- head and statuses ----------------

    const lengthOf = () => (st.d.recording.durationMs || (st.d.video && st.d.video.durationMs) || 0) / 1000;

    function renderHead() {
        const d = st.d, r = d.recording;
        const title = $('#mrTitle');
        if (!title.querySelector('input')) title.textContent = r.title || 'Untitled recording';
        document.title = (r.title || 'Recording') + ' · Meetly';
        const bits = [];
        if (r.date) bits.push(esc(r.date));
        if (lengthOf()) bits.push(esc(M.fmt(lengthOf())));
        if (d.room) bits.push(ico('video') + ' ' + esc(d.room.title));
        if (d.video && d.video.sizeBytes) bits.push(esc(Studio.bytes(d.video.sizeBytes)));
        $('#mrMeta').innerHTML = bits.join(' <span class="mr-dot">·</span> ');

        const dl = $('#mrDownloadBtn');
        dl.disabled = !d.video;
        if (d.video) {
            $('#mrDownloadOriginal').href = d.video.downloadUrl;
            $('#mrDownloadOriginalInfo').textContent = [M.fmt(d.video.durationMs / 1000 || lengthOf()), Studio.bytes(d.video.sizeBytes)].join(' · ');
        }
        const ed = $('#mrDownloadEdited');
        ed.hidden = !d.editedMedia;
        if (d.editedMedia) {
            ed.href = d.editedMedia.downloadUrl;
            $('#mrDownloadEditedInfo').textContent = [M.fmt(d.editedMedia.durationMs / 1000), Studio.bytes(d.editedMedia.sizeBytes)].join(' · ');
        }
        const editCopy = $('#mrEditCopy');
        editCopy.classList.toggle('is-disabled', !d.video);
        editCopy.setAttribute('aria-disabled', d.video ? 'false' : 'true');

        const hasT = d.transcript.length > 0;
        const saving = r.state === 'recording' || r.state === 'uploading';
        // nothing to transcribe yet: not uploaded (still on the host's computer), and no saved captions
        const noSource = !d.video && !d.audio && !d.ai.hasCaptions;
        const tb = $('#mrTranscribe');
        tb.disabled = busy(r.transcriptStatus) || saving || noSource;
        tb.querySelector('span').textContent = busy(r.transcriptStatus) ? 'Transcribing…' : (hasT ? 'Transcribe again' : 'Transcribe');
        $('#mrCopyTranscript').disabled = !hasT;

        const ai = d.ai;
        const fc = $('#mrFindClips');
        fc.disabled = busy(r.aiStatus) || !hasT || (ai.aiClips && !ai.text);
        fc.title = !ai.aiClips ? 'AI highlights come with the Starter plan and up' : (!ai.text ? 'AI highlights need setup' : (!hasT ? 'Make the transcript first.' : ''));
        fc.innerHTML = ico(ai.aiClips ? 'sparkles' : 'crown') + ' ' + (busy(r.aiStatus) ? 'AI working…' : 'Find clips with AI');
        const nb = $('#mrNotesBtn');
        nb.disabled = busy(r.summaryStatus) || (ai.aiClips && !ai.text) || (!hasT && (saving || noSource));
        nb.title = !ai.aiClips ? 'AI summaries come with the Starter plan and up' : (!ai.text ? 'AI summaries need setup' : (!hasT ? 'The recording is transcribed first' : ''));
        nb.innerHTML = (busy(r.summaryStatus) ? ico('loader-circle', 'mr-spin-ico') : ico(ai.aiClips ? 'sparkles' : 'crown'))
            + ' <span>' + (busy(r.summaryStatus) ? 'Summarizing…' : (d.notes ? 'Summarize again' : 'Summarize')) + '</span>';
        $('#mrAddClip').disabled = !d.video;
    }

    const SOURCE = { openai: 'OpenAI', gemini: 'Google Gemini', captions: 'the captions saved during the meeting' };

    function renderStatus() {
        const d = st.d, r = d.recording;
        const out = [];
        if (r.state === 'recording' || r.state === 'uploading') {
            out.push(note('busy', r.state === 'recording'
                ? 'This meeting is still being recorded. The video shows up here once the host stops recording and uploads it.'
                : 'This recording is being saved and uploaded from the host’s browser. Keep that tab open until it finishes.'));
        } else if (r.state === 'local') {
            const room = d.room && d.room.url ? ' <a class="mr-link" href="' + esc(d.room.url) + '">Open the meeting room ' + ico('arrow-up-right') + '</a>' : '';
            out.push(note('warn', '<strong>Not uploaded.</strong> This recording is saved on the computer that recorded it, not in your library yet.'
                + (r.error ? ' ' + esc(r.error) : '')
                + ' To upload it (or download it), open the meeting room on that computer, in the same browser, and go to Studio › Record.' + room));
        } else if (r.state === 'failed') {
            out.push(note('error', '<strong>The recording did not finish saving.</strong> ' + esc(r.error || '')));
        }
        if (busy(r.transcriptStatus)) {
            out.push(note('busy', r.transcriptStatus === 'queued' ? 'The transcript is queued; it starts within a minute or two…' : 'Making the transcript with ' + esc(SOURCE[d.ai.transcribe] || 'AI') + '…'));
        } else if (r.transcriptStatus === 'failed') {
            out.push(note('error', '<strong>Transcript failed.</strong> ' + esc(r.transcriptError || '') + (/upgrade/i.test(r.transcriptError || '') ? upgradeLink('Upgrade') : '')));
        }
        if (busy(r.aiStatus)) {
            out.push(note('busy', r.aiStatus === 'queued' ? 'The AI will read the transcript within a minute or two…' : 'The AI is reading the transcript for highlight clips and notes…'));
        } else if (r.aiStatus === 'failed' && r.aiError) {
            out.push(note('warn', esc(r.aiError) + (/Starter plan/i.test(r.aiError) ? upgradeLink('Upgrade') : '')));
        }
        $('#mrStatus').innerHTML = out.join('');
    }

    /** What a transcript will cost on the plan, and what to do when it can't be an AI one. */
    function renderTranscriptNote() {
        const d = st.d, ai = d.ai, t = ai.transcription, r = d.recording;
        let html = '';
        if (busy(r.transcriptStatus)) {
            html = '';
        } else if (!ai.configured) {
            html = note('setup', '<strong>AI transcripts need setup.</strong> No transcription key is configured on Meetly yet.'
                + (ai.hasCaptions ? ' Until then, Transcribe uses the captions saved during this meeting.' : ''));
        } else if (!t.enough) {
            html = note('upgrade', 'This recording needs <strong>' + t.needed + ' AI minute' + (t.needed === 1 ? '' : 's') + '</strong>, and your ' + esc(ai.plan) + ' plan has '
                + (t.left > 0 ? '<strong>' + t.left + '</strong>' : 'none') + ' left this month.'
                + (ai.hasCaptions ? ' Transcribe still works from the captions saved during this meeting.' : '') + upgradeLink('Get more minutes'));
        } else if (!d.transcript.length || r.transcriptSource === 'captions') {
            html = '<p class="mr-hint">' + ico('clock') + ' Uses about ' + t.needed + ' of your ' + t.left + ' AI transcription minute' + (t.left === 1 ? '' : 's') + ' left this month.</p>';
        }
        $('#mrTranscriptNote').innerHTML = html;
    }

    // ---------------- transcript ----------------

    function highlight(text, q) {
        const safe = esc(text);
        if (!q) return safe;
        const needle = esc(q).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return safe.replace(new RegExp(needle, 'gi'), (m) => '<mark>' + m + '</mark>');
    }

    /** A speaker's colour (the same name keeps its colour). */
    const speakerTone = {};
    function toneOf(name) {
        if (!name) return 0;
        if (!(name in speakerTone)) speakerTone[name] = Object.keys(speakerTone).length % 6;
        return speakerTone[name];
    }

    function renderTranscript() {
        const d = st.d, r = d.recording;
        const box = $('#mrTranscript');
        if (!d.transcript.length) {
            let html;
            if (busy(r.transcriptStatus)) {
                html = '<span class="mr-spin"></span><p class="mr-empty-title">The transcript is on its way.</p><p class="mr-empty-text">This page updates by itself.</p>';
            } else if (r.transcriptStatus === 'failed') {
                html = ico('circle-alert', 'mr-empty-ico is-bad') + '<p class="mr-empty-title">The transcript could not be made.</p><p class="mr-empty-text">' + esc(r.transcriptError || '') + '</p>';
            } else {
                const how = d.ai.configured ? (d.ai.transcription.enough ? SOURCE[d.ai.transcribe] : SOURCE.captions) : SOURCE.captions;
                html = ico('file-text', 'mr-empty-ico') + '<p class="mr-empty-title">No transcript yet.</p><p class="mr-empty-text">'
                    + (d.video || d.audio || d.ai.hasCaptions ? 'Press Transcribe (it uses ' + esc(how) + '), or Summarize: it is transcribed first.'
                        : (r.state === 'local' ? 'It can be made once the recording is uploaded from the computer that recorded it.' : 'It can be made once the video is saved.')) + '</p>';
            }
            box.innerHTML = '<div class="mr-empty">' + html + '</div>';
            return;
        }
        const q = st.q.toLowerCase();
        let shown = 0;
        let lastSpeaker = null;
        const lines = d.transcript.map((seg, i) => {
            if (q && !String(seg.text || '').toLowerCase().includes(q) && !String(seg.speaker || '').toLowerCase().includes(q)) return '';
            shown++;
            const who = seg.speaker && (seg.speaker !== lastSpeaker || q)
                ? '<span class="mr-who mr-tone-' + toneOf(seg.speaker) + '">' + highlight(seg.speaker, q) + '</span>' : '';
            lastSpeaker = seg.speaker || null;
            return '<button type="button" class="mr-line" data-i="' + i + '" data-t="' + Number(seg.s) + '"><span class="mr-t">' + esc(M.fmt(seg.s)) + '</span><span class="mr-say">'
                + who + highlight(seg.text || '', q) + '</span></button>';
        }).join('');
        const approx = d.transcript.some((s) => s.approx);
        const src = r.transcriptSource
            ? '<p class="mr-hint mt">' + (r.transcriptSource === 'captions' ? 'From the captions saved during the meeting' : 'Made with ' + esc(SOURCE[r.transcriptSource] || r.transcriptSource))
                + ' · ' + d.transcript.length + ' lines' + (approx ? ' · times are approximate' : '') + '</p>'
            : '';
        box.innerHTML = shown
            ? '<div class="mr-transcript">' + lines + '</div>' + src
            : '<div class="mr-empty"><p class="mr-empty-title">Nothing matches “' + esc(st.q) + '”.</p></div>';
        st.nowLine = -1;
        onTime();
    }

    function transcriptText() {
        return (st.d.transcript || []).map((s) => '[' + M.fmt(s.s) + '] ' + (s.speaker ? s.speaker + ': ' : '') + s.text).join('\n');
    }

    // ---------------- clips ----------------

    function scoreClass(n) {
        if (n === null || n === undefined) return 'is-none';
        return n >= 8 ? 'is-top' : n >= 6 ? 'is-good' : n >= 4 ? 'is-ok' : 'is-low';
    }

    const MAKE_AFTER_SAVE = 'Save or cancel the changes to this clip first';

    /** Its "Save as video" button follows the edit form: the video is cut at the saved times. */
    function makeButtonFor(row, editing) {
        const btn = row.querySelector('[data-act="make"]');
        if (!btn) return;
        const canMake = !!(st.d.video && (!Studio.canExport || Studio.canExport()));
        btn.disabled = editing || !canMake || !!st.making;
        btn.title = !canMake ? 'Needs the video, and Chrome or Edge' : editing ? MAKE_AFTER_SAVE : 'Cut it into its own video, in this browser, and save it to your library';
    }

    function clipHtml(c) {
        const len = Math.round(c.endSec - c.startSec);
        const tags = [];
        tags.push(c.source === 'ai' ? '<span class="mr-tag is-ai">' + ico('sparkles') + ' AI pick</span>' : '<span class="mr-tag">Yours</span>');
        if (c.file) tags.push('<span class="mr-tag is-saved">' + ico('check') + ' Saved as video</span>');
        const postText = [c.caption, c.hashtags].filter(Boolean).join('\n\n');
        const canMake = !!(st.d.video && (!Studio.canExport || Studio.canExport()));
        const making = st.making === c.id;
        const editing = st.editing.has(c.id);
        return '<article class="mr-clip" data-id="' + c.id + '">'
            + '<div class="mr-clip-row">'
            + '<div class="mr-score ' + scoreClass(c.score) + '" title="How well it should hold a viewer (AI, 1-10)">' + (c.score === null || c.score === undefined ? ico('scissors') : esc(c.score)) + '</div>'
            + '<div class="mr-clip-body">'
            + '<div class="mr-clip-head"><strong>' + esc(c.title || 'Untitled clip') + '</strong>' + tags.join('') + '</div>'
            + (c.hook ? '<p class="mr-hook">“' + stars(c.hook) + '”</p>' : '')
            + '<p class="mr-hint">' + ico('clock') + ' ' + esc(M.fmt(c.startSec, true)) + ' – ' + esc(M.fmt(c.endSec, true)) + ' · ' + len + ' s</p>'
            + (c.reason ? '<p class="mr-hint">' + ico('lightbulb') + ' ' + esc(c.reason) + '</p>' : '')
            + (postText ? '<details class="mr-details"><summary>Post caption &amp; hashtags</summary><div class="mr-post">' + esc(postText) + '</div>'
                + '<button type="button" class="btn btn-ghost btn-sm" data-act="copy">' + ico('copy') + ' Copy caption</button></details>' : '')
            + '<div class="mr-actions">'
            + '<button type="button" class="btn btn-light btn-sm" data-act="preview">' + ico('play') + ' Play</button>'
            + (c.file
                ? '<a class="btn btn-primary btn-sm" href="' + esc(c.file.downloadUrl) + '">' + ico('download') + ' Download</a>'
                : '<button type="button" class="btn btn-primary btn-sm" data-act="make"' + (canMake && !st.making && !editing ? '' : ' disabled') + ' title="'
                    + (!canMake ? 'Needs the video, and Chrome or Edge' : editing ? MAKE_AFTER_SAVE : 'Cut it into its own video, in this browser, and save it to your library') + '">'
                    + (making ? ico('loader-circle', 'mr-spin-ico') + ' Saving…' : ico('scissors') + ' Save as video') + '</button>')
            + '<button type="button" class="btn btn-ghost btn-sm" data-act="edit">' + ico('pencil') + ' Edit</button>'
            + '<button type="button" class="btn btn-ghost btn-sm mr-danger" data-act="delete" aria-label="Remove this clip" title="Remove this clip">' + ico('trash-2') + '</button>'
            + '</div>'
            + '<div class="mr-progress' + (making ? '' : ' is-hidden') + '"><div class="mr-bar"><span style="width:0%"></span></div><p class="mr-hint mr-lbl">Starting…</p></div>'
            + editForm(c)
            + '</div></div></article>';
    }

    function editForm(c) {
        const open = st.editing.has(c.id);
        return '<form class="mr-edit' + (open ? '' : ' is-hidden') + '" novalidate>'
            + '<div class="mr-grid">'
            + '<label><span class="field-label">Start</span><span class="mr-input-row"><input class="field" name="startSec" value="' + esc(M.fmt(c.startSec, true)) + '" inputmode="decimal">'
            + '<button type="button" class="btn btn-light btn-sm" data-act="from-player" data-field="startSec" title="Where the player is">Now</button></span></label>'
            + '<label><span class="field-label">End</span><span class="mr-input-row"><input class="field" name="endSec" value="' + esc(M.fmt(c.endSec, true)) + '" inputmode="decimal">'
            + '<button type="button" class="btn btn-light btn-sm" data-act="from-player" data-field="endSec" title="Where the player is">Now</button></span></label>'
            + '<label class="mr-wide"><span class="field-label">Title</span><input class="field" name="title" maxlength="150" value="' + esc(c.title || '') + '"></label>'
            + '<label class="mr-wide"><span class="field-label">Hook <span class="mr-hint-inline">(the first line people see; *stars* highlight a word)</span></span><input class="field" name="hook" maxlength="200" value="' + esc(c.hook || '') + '"></label>'
            + '<label class="mr-wide"><span class="field-label">Post caption</span><textarea class="field" name="caption" rows="3" maxlength="5000">' + esc(c.caption || '') + '</textarea></label>'
            + '<label class="mr-wide"><span class="field-label">Hashtags</span><input class="field" name="hashtags" maxlength="255" value="' + esc(c.hashtags || '') + '"></label>'
            + '</div>'
            + '<div class="mr-actions"><button type="submit" class="btn btn-primary btn-sm">' + ico('save') + ' Save</button><button type="button" class="btn btn-light btn-sm" data-act="cancel">Cancel</button>'
            + (c.file ? '<span class="mr-hint">Changing the times deletes its saved video.</span>' : (c.source === 'ai' ? '<span class="mr-hint">An edited pick stays when the AI looks again.</span>' : '')) + '</div>'
            + '</form>';
    }

    function sortedClips() {
        return (st.d.clips || []).slice().sort((a, b) => {
            const sa = a.score === null || a.score === undefined ? -1 : a.score;
            const sb = b.score === null || b.score === undefined ? -1 : b.score;
            return sb - sa || a.startSec - b.startSec;
        });
    }

    function renderClips() {
        const d = st.d, r = d.recording, ai = d.ai;
        if (st.making) return; // the row being saved keeps its progress; the list catches up after
        let top = '';
        if (!ai.aiClips) {
            top = note('upgrade', '<strong>AI highlights come with the Starter plan and up.</strong> The AI picks the moments worth sharing, with a hook and a caption. You can still add clips by hand.' + upgradeLink('Upgrade'));
        } else if (!ai.text) {
            top = note('setup', '<strong>AI highlights need setup.</strong> No AI key is configured on Meetly yet. You can still add clips by hand.');
        } else if (busy(r.aiStatus)) {
            top = note('busy', 'The AI is looking for moments worth sharing…');
        }
        $('#mrClipsNote').innerHTML = top;
        const clips = sortedClips();
        if (!clips.length) {
            const why = !d.video ? 'Clips can be made once the video is saved.'
                : !d.transcript.length ? 'Make the transcript first, then let the AI find moments (20 to 75 seconds) worth sharing, or play the recording and press Add clip from here.'
                    : (!ai.aiClips || !ai.text) ? 'Play the recording and press Add clip from here.'
                        : 'Press Find clips with AI, or play the recording and press Add clip from here.';
            $('#mrClips').innerHTML = '<div class="mr-empty">' + ico('film', 'mr-empty-ico') + '<p class="mr-empty-title">No clips yet.</p><p class="mr-empty-text">' + esc(why) + '</p></div>';
            return;
        }
        $('#mrClips').innerHTML = clips.map(clipHtml).join('');
    }

    const clipById = (id) => (st.d.clips || []).find((c) => c.id === Number(id));

    function replaceClip(row) {
        const list = st.d.clips || (st.d.clips = []);
        const i = list.findIndex((c) => c.id === row.id);
        if (i >= 0) list[i] = row;
        else list.push(row);
    }

    /** "Save as video": cut the clip out of the original here, upload it, link it to the clip. */
    async function makeClip(clip, row) {
        if (st.editing.has(clip.id)) {
            toast('warning', MAKE_AFTER_SAVE + '.');
            return;
        }
        st.making = clip.id;
        $$('[data-act="make"]').forEach((b) => (b.disabled = true));
        const btn = row.querySelector('[data-act="make"]');
        if (btn) btn.innerHTML = ico('loader-circle', 'mr-spin-ico') + ' Saving…';
        const prog = row.querySelector('.mr-progress');
        prog.classList.remove('is-hidden');
        const step = (label, f) => {
            prog.querySelector('.mr-bar span').style.width = Math.round(clamp(f, 0, 1) * 100) + '%';
            prog.querySelector('.mr-lbl').textContent = label;
        };
        try {
            step('Cutting the clip in this browser…', 0.02);
            const cut = await M.cut(M.sameOrigin(st.d.video.url), clip.startSec, clip.endSec, (p) => step('Cutting the clip… ' + Math.round(p * 100) + '%', p * 0.7));
            const blob = new Blob([cut.buffer], { type: 'video/mp4' });
            const name = String(clip.title || 'Clip at ' + M.fmt(clip.startSec)).replace(/[\\/:*?"<>|]+/g, ' ').trim().slice(0, 120) + '.mp4';
            step('Saving it to your library…', 0.72);
            const media = await Studio.upload(blob, { kind: 'video', name, source: 'clip', meta: { recordingId: C.id } }, (p) => step('Saving it to your library… ' + Math.round(p * 100) + '%', 0.72 + p * 0.26));
            const res = await post(clipUrl(clip.id), { action: 'made', mediaId: media.id });
            replaceClip(res.data);
            step('Done', 1);
            toast('success', 'The clip is saved in your library.');
        } catch (e) {
            toast('error', e.message || 'The clip could not be saved.');
        } finally {
            st.making = null;
            renderClips();
            refreshList();
        }
    }

    async function saveClip(id, form) {
        const f = new FormData(form);
        const start = M.parseTime(f.get('startSec'));
        const end = M.parseTime(f.get('endSec'));
        if (start === null || end === null) {
            toast('warning', 'Write the times like 12:03.5 (minutes:seconds).');
            return;
        }
        const res = await post(C.routes.clipSave, {
            id: id || null, startSec: start, endSec: end,
            title: f.get('title'), hook: f.get('hook'), caption: f.get('caption'), hashtags: f.get('hashtags'),
        });
        replaceClip(res.data);
        st.editing.delete(Number(id));
        toast('success', res.message || 'Saved');
        renderClips();
    }

    /** The data again (sizes, the edited copy) without waiting for the next poll. */
    function refreshList() {
        load(false);
    }

    // ---------------- AI summary (the AI notes) ----------------

    /** The summary's own status (queued, transcribing first, writing, failed) above what is there. */
    function summaryState() {
        const d = st.d, r = d.recording;
        if (busy(r.summaryStatus)) {
            return note('busy', busy(r.transcriptStatus) || !d.transcript.length
                ? 'Transcribing the recording first, then the AI writes the summary. This page updates by itself.'
                : (r.summaryStatus === 'queued' ? 'The AI will write the summary within a minute or two…' : 'The AI is writing the summary…'));
        }
        if (r.summaryStatus === 'failed' && r.summaryError) {
            return note('error', '<strong>No summary.</strong> ' + esc(r.summaryError) + (/Starter plan|upgrade/i.test(r.summaryError) ? upgradeLink('Upgrade') : ''));
        }
        return '';
    }

    function renderNotes() {
        const d = st.d, n = d.notes, ai = d.ai;
        const top = summaryState();
        if (!n) {
            let msg;
            if (top) {
                $('#mrNotes').innerHTML = top;
                return;
            } else if (busy(d.recording.aiStatus)) {
                msg = '<span class="mr-spin"></span><p class="mr-empty-title">The AI is writing them.</p>';
            } else if (!ai.aiClips) {
                $('#mrNotes').innerHTML = note('upgrade', '<strong>AI summaries come with the Starter plan and up:</strong> a short overview, key points, decisions and action items with who does them, plus chapters you can click and quotes.' + upgradeLink('Upgrade'));
                return;
            } else if (!ai.text) {
                $('#mrNotes').innerHTML = note('setup', '<strong>AI summaries need setup.</strong> No AI key is configured on Meetly yet.');
                return;
            } else {
                msg = ico('sparkles', 'mr-empty-ico') + '<p class="mr-empty-title">No summary yet.</p><p class="mr-empty-text">'
                    + 'Press Summarize for a short overview, key points, decisions and action items' + (d.transcript.length ? '.' : ' (the recording is transcribed first).') + '</p>';
            }
            $('#mrNotes').innerHTML = '<div class="mr-empty">' + msg + '</div>';
            return;
        }
        const copyBtn = (what, label) => '<button type="button" class="mr-mini" data-copy="' + what + '">' + ico('copy') + (label || 'Copy') + '</button>';
        const head = (title, extra) => '<div class="mr-sec"><span>' + title + '</span><span class="mr-sec-tools">' + (extra || '') + '</span></div>';
        let html = top;
        if (n.summary) html += head('Overview', copyBtn('summary')) + '<p class="mr-notes-text">' + esc(n.summary) + '</p>';
        if (n.takeaways && n.takeaways.length) html += head('Key points', copyBtn('takeaways')) + '<ul class="mr-list">' + n.takeaways.map((t) => '<li>' + esc(t) + '</li>').join('') + '</ul>';
        if (n.decisions && n.decisions.length) html += head('Decisions', copyBtn('decisions')) + '<ul class="mr-list">' + n.decisions.map((t) => '<li>' + esc(t) + '</li>').join('') + '</ul>';
        if (n.actions && n.actions.length) {
            html += head('Action items', copyBtn('actions')) + '<ul class="mr-list">' + n.actions.map((a) => '<li>' + esc(a.task)
                + (a.owner || a.due ? ' <span class="mr-hint">(' + [a.owner ? esc(a.owner) : '', a.due ? 'by ' + esc(a.due) : ''].filter(Boolean).join(', ') + ')</span>' : '') + '</li>').join('') + '</ul>';
        }
        if (n.chapters && n.chapters.length) {
            html += head('Chapters', copyBtn('chapters')) + '<div class="mr-chapters">' + n.chapters.map((c) => '<button type="button" class="mr-chapter" data-t="' + Number(c.t) + '"><span class="mr-t">'
                + esc(M.fmt(c.t)) + '</span><span>' + esc(c.title) + '</span></button>').join('') + '</div>';
        }
        if (n.quotes && n.quotes.length) {
            html += head('Quotes') + n.quotes.map((q) => '<blockquote class="mr-quote"><p>“' + esc(q.text) + '”</p><footer>'
                + esc(q.speaker || '') + (q.t !== null && q.t !== undefined ? ' · <a href="#" class="mr-seek" data-t="' + Number(q.t) + '">' + esc(M.fmt(q.t)) + '</a>' : '') + '</footer></blockquote>').join('');
        }
        if (n.title) {
            html += head('Title', copyBtn('title') + '<button type="button" class="mr-mini" id="mrUseTitle">' + ico('pencil') + 'Use it</button>')
                + '<p class="mr-notes-title">' + esc(n.title) + '</p>';
        }
        if (n.description) {
            html += '<details class="mr-details">' + '<summary>Video description (YouTube)</summary>' + '<pre class="mr-pre">' + esc(n.description) + '</pre>' + copyBtn('description', 'Copy description') + '</details>';
        }
        if (n.tags && n.tags.length) html += head('Tags', copyBtn('tags')) + '<div class="mr-tags">' + n.tags.map((t) => '<span class="mr-tag">' + esc(t) + '</span>').join('') + '</div>';
        html += '<div class="mr-sec-end">' + copyBtn('all', 'Copy everything') + '</div>';
        $('#mrNotes').innerHTML = html;
    }

    function notesText(what) {
        const n = st.d.notes || {};
        const chapters = (n.chapters || []).map((c) => M.stamp(c.t) + ' ' + c.title).join('\n');
        const bullets = (list) => (list || []).map((t) => '• ' + t).join('\n');
        const actions = (n.actions || []).map((a) => '• ' + a.task + (a.owner || a.due ? ' (' + [a.owner, a.due ? 'by ' + a.due : ''].filter(Boolean).join(', ') + ')' : '')).join('\n');
        switch (what) {
            case 'title': return n.title || '';
            case 'summary': return n.summary || '';
            case 'description': return n.description || '';
            case 'chapters': return chapters;
            case 'takeaways': return bullets(n.takeaways);
            case 'decisions': return bullets(n.decisions);
            case 'actions': return actions;
            case 'tags': return (n.tags || []).join(', ');
            default:
                return [
                    n.title, n.summary,
                    (n.takeaways || []).length ? 'Key points\n' + bullets(n.takeaways) : '',
                    (n.decisions || []).length ? 'Decisions\n' + bullets(n.decisions) : '',
                    actions ? 'Action items\n' + actions : '',
                    chapters ? 'Chapters\n' + chapters : '',
                    (n.tags || []).join(', '),
                ].filter(Boolean).join('\n\n');
        }
    }

    // ---------------- share page ----------------

    function renderShare() {
        const r = st.d.recording;
        const sw = $('#mrShare');
        sw.checked = !!r.isPublic;
        sw.disabled = !st.d.video;
        if (!r.isPublic || !r.publicUrl) {
            $('#mrShareInfo').innerHTML = '<p class="mr-hint">' + ico('lock') + ' ' + (st.d.video
                ? 'Private. Only you can see this recording.'
                : 'Sharing can be turned on once the video is saved.') + '</p>';
            return;
        }
        $('#mrShareInfo').innerHTML =
            '<label class="field-label" for="mrShareUrl">Link</label>'
            + '<div class="mr-input-row"><input class="field" id="mrShareUrl" readonly value="' + esc(r.publicUrl) + '">'
            + '<button type="button" class="btn btn-primary btn-sm" data-copy-text="' + esc(r.publicUrl) + '" data-what="Link">' + ico('copy') + ' Copy</button>'
            + '<a class="btn btn-light btn-sm" href="' + esc(r.publicUrl) + '" target="_blank" rel="noopener" aria-label="Open the share page">' + ico('external-link') + '</a></div>'
            + '<div class="mr-switch-row"><label class="mr-switch"><input type="checkbox" id="mrIndexable" role="switch"' + (r.isIndexable ? ' checked' : '') + '><span aria-hidden="true"></span></label>'
            + '<label for="mrIndexable"><span class="mr-switch-title">Show in search engines</span><span class="mr-hint">' + (r.isIndexable
                ? 'Google and others may list this page.'
                : 'Off: only people with the link find it (the page tells search engines not to list it).') + '</span></label></div>'
            + '<details class="mr-details"><summary>Embed on a website</summary>'
            + '<textarea class="field mr-embed" rows="3" readonly aria-label="Embed code">' + esc(r.embed || '') + '</textarea>'
            + '<button type="button" class="btn btn-ghost btn-sm" data-copy-text="' + esc(r.embed || '') + '" data-what="Embed code">' + ico('copy') + ' Copy embed code</button></details>';
    }

    // ---------------- the edited copy ----------------

    function editCounts(edit) {
        if (!edit) return '';
        const n = (list) => (list || []).length;
        const bits = [];
        const pieces = edit.pieces || [];
        if (n(edit.cuts)) bits.push(n(edit.cuts) + ' part' + (n(edit.cuts) === 1 ? '' : 's') + ' cut');
        if (pieces.some((p, i) => i > 0 && p.s < pieces[i - 1].s)) bits.push('pieces moved');
        if (n(edit.mutes)) bits.push(n(edit.mutes) + ' muted');
        if (n(edit.blurs)) bits.push(n(edit.blurs) + ' blur' + (n(edit.blurs) === 1 ? '' : 's'));
        return bits.join(', ');
    }

    function renderEdited() {
        const d = st.d, m = d.editedMedia;
        const again = $('#mrEditAgain');
        again.querySelector('span').textContent = m || editCounts(d.edit) ? 'Edit again' : 'Edit a copy';
        if (!m) {
            const counts = editCounts(d.edit);
            $('#mrEdited').innerHTML = counts
                ? '<p class="mr-notes-text">' + ico('pencil') + ' An edit is in progress (' + esc(counts) + ').</p><p class="mr-hint">Open it and press Make the copy to get a video you can download or share.</p>'
                : '<p class="mr-hint">Split it into pieces, cut or move them, mute or blur parts. The original stays as it is.</p>';
            return;
        }
        const bits = [];
        if (d.editedAt) bits.push('Made ' + esc(d.editedAt));
        if (m.durationMs) bits.push(esc(M.fmt(m.durationMs / 1000)) + (lengthOf() ? ' (was ' + esc(M.fmt(lengthOf())) + ')' : ''));
        if (m.sizeBytes) bits.push(esc(Studio.bytes(m.sizeBytes)));
        const counts = editCounts(d.edit);
        $('#mrEdited').innerHTML =
            '<div class="mr-player is-small"><video controls playsinline preload="none"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' src="' + esc(M.sameOrigin(m.url)) + '"></video></div>'
            + '<p class="mr-hint mt">' + bits.join(' · ') + (counts ? '<br>' + esc(counts) : '') + '</p>'
            + '<div class="mr-actions">'
            + '<a class="btn btn-light btn-sm" href="' + esc(m.downloadUrl) + '">' + ico('download') + ' Download</a>'
            + '<button type="button" class="btn btn-ghost btn-sm mr-danger" id="mrDropEdit">' + ico('trash-2') + ' Delete the copy</button>'
            + '</div>'
            + '<div class="mr-switch-row"><label class="mr-switch"><input type="checkbox" id="mrUseEdit" role="switch"' + (d.episodeUsesEdit ? ' checked' : '') + '><span aria-hidden="true"></span></label>'
            + '<label for="mrUseEdit"><span class="mr-switch-title">Use this copy on the share page</span><span class="mr-hint">'
            + (d.episodeUsesEdit ? 'The share page plays the copy; its chapters and transcript follow the edit.' : 'The share page plays the original.') + '</span></label></div>';
    }

    // ---------------- events ----------------

    $('#mrEdited').addEventListener('change', async (e) => {
        if (e.target.id !== 'mrUseEdit') return;
        const sw = e.target, on = sw.checked;
        sw.disabled = true;
        try {
            const res = await act('useEdit', { on: on ? 1 : 0 });
            st.d.episodeUsesEdit = !!res.data.episodeUsesEdit;
            renderEdited();
            toast('success', res.message);
        } catch (x) {
            sw.checked = !on;
            sw.disabled = false;
            toast('error', x.message);
        }
    });

    $('#mrEdited').addEventListener('click', (e) => {
        if (!e.target.closest('#mrDropEdit')) return;
        confirmAsk('Delete the edited copy', 'Delete the edited copy? Its file is removed from your library (freeing the space). The original is not touched, and your edit stays so you can make the copy again.', 'Delete', async () => {
            const res = await act('dropEdit');
            Object.assign(st.d, { editedMedia: res.data.editedMedia, editedAt: res.data.editedAt, episodeUsesEdit: res.data.episodeUsesEdit, edit: res.data.edit });
            renderEdited();
            renderHead();
            toast('success', res.message);
        });
    });

    $('#mrTranscript').addEventListener('click', (e) => {
        const line = e.target.closest('.mr-line');
        if (line) seek(line.dataset.t, true);
    });

    $('#mrSearch').addEventListener('input', function () {
        st.q = String(this.value || '').trim();
        renderTranscript();
    });

    $('#mrCopyTranscript').addEventListener('click', () => copy(transcriptText(), 'Transcript'));

    $('#mrTranscribe').addEventListener('click', async function () {
        this.disabled = true;
        try {
            const res = await act('transcribe');
            toast('success', res.message);
            await load(false);
        } catch (e) {
            failed(e, '#mrTranscriptNote');
            this.disabled = false;
        }
    });

    $('#mrFindClips').addEventListener('click', async function () {
        if (st.d && !st.d.ai.aiClips) {
            $('#mrClipsNote').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        this.disabled = true;
        try {
            const res = await act('findClips');
            toast('success', res.message);
            await load(false);
        } catch (e) {
            failed(e, '#mrClipsNote');
            this.disabled = false;
        }
    });

    $('#mrNotesBtn').addEventListener('click', async function () {
        this.disabled = true;
        this.innerHTML = ico('loader-circle', 'mr-spin-ico') + ' <span>Summarizing…</span>';
        try {
            const res = await act('summarize');
            toast('success', res.message);
            await load(false);
        } catch (e) {
            failed(e, '#mrNotes');
        } finally {
            renderHead();
        }
    });

    $('#mrAddClip').addEventListener('click', async () => {
        if (st.adding) return;
        const total = lengthOf();
        const start = Math.max(0, Math.round(video.currentTime * 10) / 10);
        const end = Math.min(total || start + 30, start + 30);
        if (end - start < 1) {
            toast('warning', 'Move the player to where the clip should start.');
            return;
        }
        st.adding = true;
        try {
            const res = await post(C.routes.clipSave, { startSec: start, endSec: end, title: 'Clip at ' + M.fmt(start) });
            replaceClip(res.data);
            st.editing.add(res.data.id);
            renderClips();
            const el = document.querySelector('.mr-clip[data-id="' + res.data.id + '"]');
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            toast('success', 'Clip added. Set its end and words, then save it as a video.');
        } catch (e) {
            toast('error', e.message);
        } finally {
            st.adding = false;
        }
    });

    $('#mrClips').addEventListener('click', (e) => {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const row = btn.closest('.mr-clip');
        const clip = row && clipById(row.dataset.id);
        if (!clip) return;
        const name = btn.dataset.act;
        if (name === 'preview') {
            st.preview = { id: clip.id, end: clip.endSec };
            $$('.mr-clip.is-playing').forEach((el) => el.classList.remove('is-playing'));
            row.classList.add('is-playing');
            seek(clip.startSec, true);
            if (video.getBoundingClientRect().top < 0) video.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else if (name === 'make') {
            if (!st.making) makeClip(clip, row);
        } else if (name === 'edit') {
            st.editing.add(clip.id);
            row.querySelector('.mr-edit').classList.remove('is-hidden');
            makeButtonFor(row, true);
        } else if (name === 'cancel') {
            st.editing.delete(clip.id);
            makeButtonFor(row, false);
            const form = row.querySelector('.mr-edit');
            const fresh = document.createElement('div');
            fresh.innerHTML = editForm(clip);
            form.replaceWith(fresh.firstChild);
        } else if (name === 'from-player') {
            e.preventDefault();
            row.querySelector('input[name="' + btn.dataset.field + '"]').value = M.fmt(video.currentTime, true);
        } else if (name === 'copy') {
            copy([clip.caption, clip.hashtags].filter(Boolean).join('\n\n'), 'Caption');
        } else if (name === 'delete') {
            confirmAsk('Remove clip', 'Remove “' + (clip.title || 'this clip') + '”?' + (clip.file ? ' Its saved video is deleted from your library too.' : ''), 'Remove', async () => {
                await post(clipUrl(clip.id), { action: 'delete' });
                st.d.clips = st.d.clips.filter((c) => c.id !== clip.id);
                st.editing.delete(clip.id);
                renderClips();
                toast('success', 'Clip removed.');
            });
        }
    });

    $('#mrClips').addEventListener('submit', async (e) => {
        const form = e.target.closest('.mr-edit');
        if (!form) return;
        e.preventDefault();
        const id = Number(form.closest('.mr-clip').dataset.id);
        const b = form.querySelector('[type="submit"]');
        b.disabled = true;
        try {
            await saveClip(id, form);
        } catch (x) {
            toast('error', x.message);
            b.disabled = false;
        }
    });

    $('#mrNotes').addEventListener('click', async (e) => {
        const c = e.target.closest('[data-copy]');
        if (c) {
            const what = c.dataset.copy;
            copy(notesText(what), { all: 'Summary', summary: 'Overview', takeaways: 'Key points', actions: 'Action items' }[what] || what.charAt(0).toUpperCase() + what.slice(1));
            return;
        }
        const t = e.target.closest('.mr-chapter, .mr-seek');
        if (t) {
            e.preventDefault();
            seek(t.dataset.t, true);
            if (video.getBoundingClientRect().top < 0) video.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        if (e.target.closest('#mrUseTitle')) {
            const title = String((st.d.notes || {}).title || '').trim();
            if (!title) return;
            try {
                await act('rename', { title });
                st.d.recording.title = title;
                renderHead();
                toast('success', 'Renamed.');
            } catch (x) {
                toast('error', x.message);
            }
        }
    });

    $('#mrShareInfo').addEventListener('click', (e) => {
        const b = e.target.closest('[data-copy-text]');
        if (b) copy(b.getAttribute('data-copy-text'), b.dataset.what);
    });

    $('#mrShareInfo').addEventListener('change', async (e) => {
        if (e.target.id !== 'mrIndexable') return;
        const sw = e.target, on = sw.checked;
        sw.disabled = true;
        try {
            const res = await act('indexable', { on: on ? 1 : 0 });
            Object.assign(st.d.recording, res.data);
            renderShare();
            toast('success', res.message);
        } catch (x) {
            sw.checked = !on;
            sw.disabled = false;
            toast('error', x.message);
        }
    });

    $('#mrShare').addEventListener('change', async function () {
        const on = this.checked;
        this.disabled = true;
        try {
            const res = await act(on ? 'share' : 'unshare');
            Object.assign(st.d.recording, res.data);
            renderShare();
            toast('success', res.message);
        } catch (e) {
            this.checked = !on;
            toast('error', e.message);
        } finally {
            this.disabled = !st.d.video;
        }
    });

    $('#mrShareJump').addEventListener('click', () => {
        const card = $('#mrShareCard');
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        card.classList.add('is-new');
        setTimeout(() => card.classList.remove('is-new'), 2000);
    });

    $('#mrEditCopy').addEventListener('click', (e) => {
        if (st.d && !st.d.video) {
            e.preventDefault();
            toast('warning', 'The video is not saved yet, so there is nothing to edit.');
        }
    });

    $('#mrRename').addEventListener('click', () => {
        const title = $('#mrTitle');
        if (title.querySelector('input') || !st.d) return;
        const current = st.d.recording.title || '';
        title.innerHTML = '<form class="mr-input-row"><input class="field" maxlength="150" aria-label="Title" required><button class="btn btn-primary btn-sm" type="submit">Save</button><button class="btn btn-light btn-sm" type="button">Cancel</button></form>';
        const form = title.querySelector('form');
        const input = form.querySelector('input');
        input.value = current;
        input.focus();
        input.select();
        form.querySelector('button[type="button"]').addEventListener('click', () => (title.textContent = current));
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') title.textContent = current;
        });
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const value = String(input.value || '').trim();
            try {
                await act('rename', { title: value });
                st.d.recording.title = value;
                title.textContent = value;
                document.title = value + ' · Meetly';
                toast('success', 'Renamed.');
            } catch (x) {
                toast('error', x.message);
            }
        });
    });

    $('#mrDelete').addEventListener('click', () => {
        if (!st.d) return;
        confirmAsk('Delete recording', 'Delete “' + (st.d.recording.title || 'this recording') + '”? Its video, audio, edited copy, saved clips, transcript and share page are deleted for good, and the space is freed.', 'Delete', async () => {
            const res = await act('delete');
            toast('success', res.message);
            window.location.href = (res.data && res.data.redirect) || C.routes.list;
        });
    });

    window.addEventListener('beforeunload', (e) => {
        if (st.making) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    load(true);
})();
