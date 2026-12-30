/*
 * Meetly video editor: AI clips (Studio.AiClips), the timeline bar's "AI clips".
 *
 * The AI reads the whole video and picks the parts that work as short videos of
 * their own, for YouTube Shorts, Instagram or Facebook Reels, TikTok or a length
 * of the person's own, then each is saved tall (or square, or as the video is),
 * with the bumpers of Auto cut before and after it.
 *
 *   1 hear   what is said is heard on this computer (studio-whisper.js, Whisper in a worker):
 *            the edit's sound, 28 s at most at a time, cut at pauses (Parts.listen), the quiet
 *            skipped. The words are kept in this browser for the edit (Store kv 'aiwords:…'),
 *            so asking again hears nothing twice. The sound never leaves the computer.
 *   2 look   a small picture every 30 s (Export.stills)
 *   3 ask    about 4 minutes at a time, the words with their times and those pictures go to
 *            Meetly (editor.ai-clips, step window), which asks the AI (Claude, then Gemini);
 *            while it reads one part, the next is being heard. Then all the clips found go
 *            back once more (step pick): the best of them, with a title and a caption each. For
 *            every good clip (count ALL), they go back 8 at a time, in the order of the video.
 *   4 frame  saved in another shape with "Everyone in view": each clip's stretch is looked at for
 *            the people's boxes (Studio.AutoFrame.editPlan, on this computer, no AI credits), and
 *            the boxes are arranged to fill the new shape (Studio.Reframe)
 *   5 save   each clip snapped to the pauses; the person nudges its ends, keeps the speaker
 *            in view, plays it with its bumpers, and every ticked one is saved as an MP4 of its
 *            own into a folder (Parts.folder), with their titles and captions in a text file.
 *   6 write  "Write captions": the AI writes each clip's caption and hashtags again, in the tone,
 *            voice, goal, length, emojis and language chosen (STYLE, kept in this browser), from
 *            what it understood of the clip (step captions, CAPTIONS_AT_ONCE at a time)
 *   7 post   "Post them one by one": each saved clip with its title and caption, and where it
 *            goes and when (ui.sendOn: YouTube, Facebook, Google Drive or Dropbox; Schedule in
 *            DS AXIS for admins); the next clip starts a day after the last one scheduled.
 *
 * How the AI runs is the person's choice (Settings › AI, C.aiClips.mode): LemonJuice's AI and its AI
 * credits (1 a minute of video read, 1 for every 5 captions; the plan's each month, then bought ones),
 * their own Claude or Gemini key, or the AI on their computer (meet-localai.js: Ollama or LM Studio;
 * the server answers {ask} and this browser asks it, then sends the same step again with its answer).
 * Admins use LemonJuice's AI without a limit. Paid plans only; the edit is not changed.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, Store, Export: X, Parts: P, esc } = Studio;
    const { st, ui, C, ic } = E;
    const clamp = Studio.clamp;
    const A = Studio.AiClips = {};
    const KEY = 'meetly.editor.aiclips';
    const HZ = 16000; // what Whisper hears
    const PIECE = 28; // s: Whisper hears 30 s at a time
    const EVERY = 30; // s between the pictures the AI looks at
    const MARGIN = 1; // s kept free under a platform's limit
    /** How long each clip may be: [shortest, longest] s. */
    const LENGTHS = [[15, 30], [20, 60], [45, 90], [60, 180], [120, 300], [180, 600]];
    const ALL = 0; // the count that keeps every clip good enough to post (AiClipFinder::ALL_CLIPS)
    const COUNTS = [3, 5, 8, 12, ALL];
    const AT_ONCE = 8; // clips the AI weighs in one pick when every good one is kept (AiClipFinder::ALL_AT_ONCE)
    const GOOD = 60; // the AI's score of a good clip: kept when the AI could not weigh it
    const SHARED = 0.25; // of the shorter clip, what two kept clips may share: neighbours meet at a pause, or share a line
    const LANGS = [['', 'Find out'], ['en', 'English'], ['tl', 'Filipino']];
    const FILLS = [['people', 'Everyone in view'], ['follow', 'Follow the speaker'], ['middle', 'Crop the middle'], ['blur', 'Whole picture, blurred edges']];
    const AF = () => (Studio.AutoFrame && Studio.Reframe ? Studio.AutoFrame : null);

    const LINE_MOST = 240; // characters in one line sent to the AI: a longer one is split, its time shared out

    const conf = () => C.aiClips || { plan: false, ready: false, mode: 'credits', cap: 0, month: 0, bought: 0, left: 0, renews: '', window: 240, perCaptions: 5, canBuy: false };

    /** How captions are written (AiClipFinder::CAPTION_STYLE): [key, heading, [[value, label, small]]]. */
    const STYLE = [
        ['tone', 'Tone', [['friendly', 'Friendly'], ['professional', 'Professional'], ['funny', 'Funny'], ['bold', 'Bold'], ['inspiring', 'Inspiring'], ['calm', 'Calm']]],
        ['voice', 'Written as', [['i', 'As me', '“I”'], ['we', 'As us', '“we”: a team or a show'], ['brand', 'As the page', 'a brand, to the viewer']]],
        ['goal', 'What it should do', [['views', 'Get it watched'], ['comments', 'Get comments'], ['follows', 'Get follows'], ['click', 'Get link clicks'], ['teach', 'Teach something'], ['sell', 'Sell, gently']]],
        ['length', 'Length', [['short', 'Short', 'one line'], ['medium', 'Medium', '1–2 sentences'], ['long', 'Long', 'a short paragraph']]],
        ['emojis', 'Emojis', [['none', 'No emojis'], ['few', 'A few emojis'], ['many', 'Many emojis']]],
        ['hashtags', 'Hashtags', [['none', 'No hashtags'], ['few', 'A few hashtags', '2–4'], ['many', 'Many hashtags', '6–10']]],
    ];
    const STYLE_DEFAULTS = { tone: 'friendly', voice: 'i', goal: 'views', length: 'medium', emojis: 'few', hashtags: 'few', language: '', extra: '' }; // AiClipFinder::CAPTION_DEFAULTS
    const STYLE_KEY = 'meetly.editor.captions';
    const CAPTIONS_AT_ONCE = 10; // AiClipFinder::CAPTIONS_AT_ONCE

    const credits = (n) => Number(n || 0).toLocaleString('en-PH') + (n === 1 ? ' AI credit' : ' AI credits');
    /** The credits captions for n clips use: CAPTIONS_AT_ONCE at a time, 1 for every perCaptions clips of each (AiCredits::forCaptions). */
    const captionCredits = (n, per) => {
        let all = 0;
        for (let i = 0; i < n; i += CAPTIONS_AT_ONCE) all += Math.max(1, Math.ceil(Math.min(CAPTIONS_AT_ONCE, n - i) / (per || 5)));
        return all;
    };
    /** The AI on this computer has its model chosen, in this browser (Settings › AI). */
    const localReady = () => !!(window.MeetlyLocalAI && window.MeetlyLocalAI.get().model);
    /** Not enough AI credits for need (LemonJuice's AI only). */
    const short = (cf, need) => cf.mode === 'credits' && need > cf.left;
    /**
     * What it uses, in the words of how this person's AI runs (Settings › AI): "<what> uses 13 AI credits<note>. You have …",
     * with where to buy more or change it.
     */
    function costLine(cf, need, what, note) {
        const links = [];
        if (cf.mode === 'credits' && cf.canBuy && C.routes.aiCredits) links.push('<a href="' + esc(C.routes.aiCredits) + '" target="_blank" rel="noopener">Buy more AI credits</a>');
        if (cf.mode !== 'admin' && C.routes.aiSettings) links.push('<a href="' + esc(C.routes.aiSettings) + '" target="_blank" rel="noopener">How the AI runs</a>');
        const more = links.length ? ' ' + links.join(' · ') : '';
        if (cf.mode === 'own') return what + ' uses your own AI key, so no AI credits.' + more;
        if (cf.mode === 'local') return what + ' uses the AI on your computer, so no AI credits. Keep it running until it is done.' + more;
        if (cf.mode === 'admin') return what + ' uses LemonJuice’s own AI (you are an admin): no limit.';
        const have = cf.left > 0 ? '<b>' + credits(cf.left) + '</b> left' : '<b>no AI credits</b> left';
        const split = cf.bought > 0 ? ' (' + cf.month + ' of your plan’s ' + cf.cap + ' this month, ' + cf.bought + ' bought)' : '';
        return what + ' uses <b>' + credits(need) + '</b>' + (note || '') + '. You have ' + have + split + (cf.renews ? '; your plan’s ' + cf.cap + ' come back on ' + esc(cf.renews) : '') + '.' + more;
    }

    /** The same words three times or more in a row (Whisper lost its way in noise or music): once. */
    const unloop = (text) => text.replace(/(\S.{0,58}?)(?:[\s,.;:!?-]+\1){2,}/gu, '$1');
    const tenth = (s) => Math.round(s * 10) / 10;

    /**
     * One heard line as lines of LINE_MOST characters at most, split between words, each with its share of
     * the time (by its length): [[start, end, words]]. Lines heard before (kept on this computer) go through
     * it too.
     */
    function fitLine(a, b, words) {
        const text = unloop(String(words || '').replace(/\s+/g, ' ').trim());
        if (!text) return [];
        if (text.length <= LINE_MOST) return [[a, b, text]];
        const parts = [];
        let now = '';
        for (const w of text.split(' ')) {
            if (now && now.length + 1 + w.length > LINE_MOST) {
                parts.push(now);
                now = w;
            } else now = now ? now + ' ' + w : w;
        }
        if (now) parts.push(now);
        // a run without spaces (some scripts) is cut where it must be
        const pieces = parts.flatMap((x) => (x.length > LINE_MOST ? x.match(new RegExp('.{1,' + LINE_MOST + '}', 'gu')) : [x]));
        const chars = pieces.reduce((n, x) => n + x.length, 0);
        let at = a;
        return pieces.map((x) => {
            const to = at + (b - a) * x.length / chars;
            const line = [tenth(at), tenth(to), x];
            at = to;
            return line;
        });
    }
    const fitLines = (lines) => lines.flatMap((l) => (Array.isArray(l) ? fitLine(Number(l[0]) || 0, Number(l[1]) || 0, l[2]) : []));
    A.fitLines = fitLines;
    const stored = (key) => {
        try {
            return JSON.parse(localStorage.getItem(key)) || {};
        } catch (e) {
            return {};
        }
    };
    const prefs = () => stored(KEY);
    /** What Stop sets (aborted), with the signal a question to the AI on this computer stops by. */
    function newStopper() {
        const ctl = new AbortController();
        let stopped = false;
        return {
            get aborted() {
                return stopped;
            },
            set aborted(on) {
                if (on && !stopped) {
                    stopped = true;
                    ctl.abort();
                }
            },
            signal: ctl.signal,
        };
    }

    // ------------------------------------------------------------------
    // Hearing: Whisper in a worker
    // ------------------------------------------------------------------

    let worker = null, ready = false, asks = 0;
    const waiting = new Map(), loadWatch = new Set();
    function listener() {
        if (worker) return worker;
        worker = new Worker(Studio.whisperUrl, { type: 'module' });
        ready = false;
        worker.onmessage = (e) => {
            const m = e.data || {};
            if (m.type === 'loading' || m.type === 'ready') {
                if (m.type === 'ready') ready = true;
                loadWatch.forEach((fn) => fn(m));
                return;
            }
            if (m.type === 'heard' || m.type === 'error') {
                const w = m.id !== undefined ? waiting.get(m.id) : null;
                if (w) {
                    waiting.delete(m.id);
                    return m.type === 'heard' ? w.done(m.chunks) : w.fail(new Error(m.message));
                }
                if (m.type === 'error') loadWatch.forEach((fn) => fn(m));
            }
        };
        worker.onerror = (e) => {
            const err = new Error('The listener stopped: ' + (e.message || 'this browser could not run it') + '.');
            waiting.forEach((w) => w.fail(err));
            waiting.clear();
            loadWatch.forEach((fn) => fn({ type: 'error', message: err.message }));
            stopListener();
        };
        worker.postMessage({ type: 'load', lib: Studio.transformersUrl });
        return worker;
    }
    function stopListener() {
        if (worker) worker.terminate();
        worker = null;
        ready = false;
        const err = new Error('Stopped');
        waiting.forEach((w) => w.fail(err));
        waiting.clear();
    }
    /** Resolves when the model is loaded; say({ loaded, total }) while it downloads. */
    function whenReady(say, signal) {
        listener();
        if (ready) return Promise.resolve();
        return new Promise((done, fail) => {
            const watch = (m) => {
                if (signal.aborted) return;
                if (m.type === 'loading') return say(m);
                loadWatch.delete(watch);
                if (m.type === 'ready') done();
                else fail(new Error(m.message || 'The listener could not be made ready.'));
            };
            loadWatch.add(watch);
        });
    }
    function hearPiece(audio, language) {
        const w = listener(), id = ++asks;
        return new Promise((done, fail) => {
            waiting.set(id, { done, fail });
            w.postMessage({ type: 'hear', id, audio, language, lib: Studio.transformersUrl }, [audio.buffer]);
        });
    }

    /** Where to hear: stretches where someone talks, 28 s at most, cut at its pauses. talk: Parts.listen. */
    function piecesOf(talk, L) {
        const n = talk.n, step = P.STEP, out = [];
        if (!talk.any) {
            for (let a = 0; a < L; a += PIECE) out.push({ a, b: Math.min(L, a + PIECE) });
            return out;
        }
        // talking, with gaps under 1.2 s closed
        const spans = [];
        let a = -1, quiet = 0;
        for (let i = 0; i <= n; i++) {
            const loud = i < n && talk.loud[i];
            if (loud) {
                if (a < 0) a = i;
                quiet = 0;
            } else if (a >= 0 && (++quiet * step > 1.2 || i === n)) {
                spans.push([Math.max(0, a * step - 0.3), Math.min(L, (i - quiet + 1) * step + 0.3)]);
                a = -1;
                quiet = 0;
            }
        }
        for (let [s, z] of spans) {
            while (z - s > PIECE) {
                // the longest pause between 12 and 28 s in, the later the better
                let cut = s + PIECE, best = -1;
                for (const p of talk.pauses) {
                    if (p.at < s + 12 || p.at > s + PIECE) continue;
                    const v = p.q + (p.at - s) / PIECE / 4;
                    if (v > best) {
                        best = v;
                        cut = p.at;
                    }
                }
                out.push({ a: s, b: cut });
                s = cut;
            }
            if (z - s > 0.4) out.push({ a: s, b: z });
        }
        return out;
    }

    /** The edit's sound, from 0 on, as 16 kHz mono, a stretch at a time and in order. */
    function soundReader(project, L, signal) {
        const gen = Studio.Sound.mix(project, { from: 0, to: L, step: 10, signal });
        const RATE = Studio.Sound.RATE || 48000, k = RATE / HZ;
        let chunks = [], heardTo = 0, over = false;
        const mono = (b) => {
            const n = Math.floor(b.length / k), out = new Float32Array(n), ch = [];
            for (let c = 0; c < b.numberOfChannels; c++) ch.push(b.getChannelData(c));
            const w = Math.max(1, Math.round(k));
            for (let i = 0; i < n; i++) {
                const p = Math.floor(i * k);
                let sum = 0, cnt = 0;
                for (const d of ch) {
                    for (let j = 0; j < w && p + j < d.length; j++, cnt++) sum += d[p + j];
                }
                out[i] = cnt ? sum / cnt : 0;
            }
            return out;
        };
        return {
            /** Samples of [a, b] s (later stretches only: what is before b is let go). */
            async take(a, b) {
                while (!over && heardTo < b) {
                    const got = await gen.next();
                    if (got.done || signal.aborted) {
                        over = true;
                        break;
                    }
                    const d = mono(got.value);
                    chunks.push({ t: heardTo, d });
                    heardTo += d.length / HZ;
                }
                const i0 = Math.round(a * HZ), i1 = Math.round(b * HZ), out = new Float32Array(Math.max(0, i1 - i0));
                for (const c of chunks) {
                    const c0 = Math.round(c.t * HZ), c1 = c0 + c.d.length;
                    const s = Math.max(i0, c0), z = Math.min(i1, c1);
                    if (z > s) out.set(c.d.subarray(s - c0, z - c0), s - i0);
                }
                chunks = chunks.filter((c) => c.t + c.d.length / HZ > b);
                return out;
            },
            async close() {
                if (gen.return) await gen.return().catch(() => null);
            },
        };
    }

    // ------------------------------------------------------------------
    // The pictures, the fingerprint, the server
    // ------------------------------------------------------------------

    const base64 = (blob) => new Promise((done, fail) => {
        const r = new FileReader();
        r.onload = () => done(String(r.result).split(',')[1] || '');
        r.onerror = () => fail(r.error);
        r.readAsDataURL(blob);
    });

    /** What tells this edit from others: its files, cuts and length (the same edit read again costs no minutes). */
    async function fingerprint(project, L) {
        const parts = [project.width, project.height, project.fps, Math.round(L * 10)];
        for (const track of project.tracks) {
            for (const item of track.items) {
                if (item.type !== 'video' && item.type !== 'audio') continue;
                const m = M.items.get(item.mediaId) || {};
                parts.push([item.type, m.name || '', m.size || 0, Math.round((m.duration || 0) * 10), Math.round(item.start * 100), Math.round(item.in * 100), Math.round(item.out * 100), item.speed || 1, item.muted ? 1 : 0]);
            }
        }
        const bytes = new TextEncoder().encode(JSON.stringify(parts));
        const hash = await crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(hash)).map((b) => b.toString(16).padStart(2, '0')).join('');
    }

    /**
     * One step to editor.ai-clips; tries again when the AI did not answer in time. With the AI on this computer the
     * server first says what to ask it ({ask}): it is asked here, and the same step goes again with its answer.
     */
    async function ask(body, signal, tries) {
        for (let n = 0; ; n++) {
            try {
                const got = (await Studio.api('POST', C.routes.aiClips, body)).data;
                if (!got || !got.ask) return got;
                if (!window.MeetlyLocalAI) throw new Error('Reload the editor to use the AI on your computer.');
                const answer = await window.MeetlyLocalAI.ask(got.ask, signal && signal.signal);
                if (signal && signal.aborted) throw new X.Stop('Stopped');
                return (await Studio.api('POST', C.routes.aiClips, Object.assign({}, body, { answer }))).data;
            } catch (e) {
                if (signal && signal.aborted) throw new X.Stop('Stopped');
                if (e.status === 503 && e.data && e.data.again && n < (tries === undefined ? 1 : tries)) {
                    await new Promise((r) => setTimeout(r, 1200 * (n + 1)));
                    continue;
                }
                throw e;
            }
        }
    }

    // ------------------------------------------------------------------
    // Clips: snapped to the pauses
    // ------------------------------------------------------------------

    /** The ends of a clip moved into the quiet nearby: just before the first words, just after the last. */
    function snap(c, talk, L, most) {
        let a = c.start, b = c.end;
        if (talk && talk.any) {
            const before = talk.pauses.filter((p) => p.b >= a - 1.5 && p.b <= a + 0.8).sort((x, y) => Math.abs(x.b - a) - Math.abs(y.b - a))[0];
            if (before) a = Math.max(before.a, before.b - 0.15);
            const after = talk.pauses.filter((p) => p.a >= b - 0.8 && p.a <= b + 1.5).sort((x, y) => Math.abs(x.a - b) - Math.abs(y.a - b))[0];
            if (after) b = Math.min(after.b, after.a + 0.25);
        }
        a = clamp(a, 0, L);
        b = clamp(b, a + 1, L);
        if (b - a > most) b = a + most;
        return Object.assign({}, c, { start: Math.round(a * 100) / 100, end: Math.round(b * 100) / 100 });
    }

    /** Clips found twice (in the overlap of two parts): the better one stays. */
    function dedupe(list) {
        const out = [];
        for (const c of list.slice().sort((x, y) => y.score - x.score)) {
            const twin = out.find((o) => Math.min(o.end, c.end) - Math.max(o.start, c.start) > 0.7 * Math.min(o.end - o.start, c.end - c.start));
            if (!twin) out.push(c);
        }
        return out.sort((x, y) => x.start - y.start);
    }

    /** Without the AI's last word: the best by score that do not overlap. */
    function bestOf(list, count) {
        const out = [];
        for (const c of list.slice().sort((x, y) => y.score - x.score)) {
            if (out.length >= count) break;
            if (!out.some((o) => c.start < o.end && o.start < c.end)) out.push(c);
        }
        return out;
    }

    /** Every good clip, in the order of the video: of two that show much the same moment, the better one stays. */
    function apart(list) {
        const out = [];
        for (const c of list.slice().sort((x, y) => y.score - x.score)) {
            if (!out.some((o) => Math.min(o.end, c.end) - Math.max(o.start, c.start) > SHARED * Math.min(o.end - o.start, c.end - c.start))) out.push(c);
        }
        return out.sort((x, y) => x.start - y.start);
    }

    /** 15–30 s, 20 s – 1 min, 45 s – 1:30, 1–3 min. */
    const spanName = ([a, b]) => {
        const one = (s) => (s < 60 ? s + ' s' : s % 60 ? Studio.time(s) : s / 60 + ' min');
        if (b < 60) return a + '–' + b + ' s';
        if (a >= 60 && !(a % 60) && !(b % 60)) return a / 60 + '–' + b / 60 + ' min';
        return one(a) + ' – ' + one(b);
    };

    const saysOf = (lines, a, b, most) => lines.filter((l) => l[0] >= a - 0.3 && l[1] <= b + 0.3).map((l) => l[2]).join(' ').slice(0, most || 600);

    // ------------------------------------------------------------------
    // The window
    // ------------------------------------------------------------------

    let busy = false;
    A.busy = () => busy;

    A.open = async function () {
        if (E.voice && (E.voice.state === 'counting' || E.voice.state === 'recording' || E.voice.state === 'saving')) return ui.toast('info', 'First stop recording your voice.');
        if (P.busy() || busy) return;
        E.pause();
        E.commit();
        const L = E.length();
        if (!(L > 0)) return ui.toast('info', 'Open a video first.');
        const c = conf();
        if (!c.plan) {
            return ui.dialog('<h2>' + ic('sparkles') + ' AI clips</h2><p>The AI watches your whole video and picks the moments that work as Shorts, Reels or TikToks, ready to save, tall, with your bumpers.</p>'
                + '<p class="ed-hint">' + ic('info') + '<span>AI clips come with a paid plan. On ' + esc(C.plan || 'your plan') + ', try <b>Auto cut</b>: it cuts the video into parts at its pauses.</span></p>'
                + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Not now</button>' + (C.routes.billing ? '<a class="ed-btn is-main" href="' + esc(C.routes.billing) + '" target="_blank" rel="noopener">' + ic('sparkles') + 'See the plans</a>' : '') + '</div>');
        }
        const gone = Array.from(M.items.values()).filter((m) => m.missing && E.usedMedia().has(m.id));
        if (gone.length) return ui.toast('error', 'First find the missing file “' + gone[0].name + '” (Media, on the left).');
        const no = X.missing();
        if (no) return ui.dialog('<h2>Not in this browser</h2><p>' + esc(no) + '</p><div class="ed-acts"><button type="button" class="ed-btn is-main" data-close>OK</button></div>');
        if (typeof Worker !== 'function' || !window.crypto || !crypto.subtle) return ui.toast('error', 'This browser can’t hear the video here. Use the latest Chrome, Edge or Firefox.');
        await P.folder.saved();

        const was = prefs();
        let quality = was.quality;
        try {
            quality = quality || JSON.parse(localStorage.getItem('meetly.editor.save') || '{}').quality;
        } catch (e) { /* the default */ }
        const o = {
            kind: P.PLATFORMS[was.kind] ? was.kind : 'shorts', len: Number.isInteger(was.len) ? was.len : 1, count: COUNTS.includes(was.count) ? was.count : 5,
            lang: LANGS.some((l) => l[0] === was.lang) ? was.lang : '', shape: ['tall', 'square', 'same'].includes(was.shape) ? was.shape : 'tall',
            fill: FILLS.some((f) => f[0] === was.fill) && (was.fill !== 'people' || AF()) ? was.fill : AF() ? 'people' : 'follow', quality: X.QUALITY[quality] ? quality : 'good', name: X.cleanName(st.name || 'Video'),
        };
        const keepPrefs = () => {
            try {
                localStorage.setItem(KEY, JSON.stringify({ kind: o.kind, len: o.len, count: o.count, lang: o.lang, shape: o.shape, fill: o.fill, quality: o.quality }));
            } catch (e) { /* asked again next time */ }
        };
        // the bumpers: Auto cut's, kept with the edit
        const last = (await Store.get('kv', 'bumperPick').catch(() => null)) || null;
        const pick = Object.assign({ intro: null, outro: 'same' }, st.p.parts || (last && M.items.has(last.intro) ? last : {}));
        const B = P.bumper;
        const intro = () => (B.usable(M.items.get(pick.intro)) ? M.items.get(pick.intro) : null);
        const outro = () => (pick.outro === 'same' ? intro() : B.usable(M.items.get(pick.outro)) ? M.items.get(pick.outro) : null);
        const bumpers = () => B.lengthOf(intro()) + B.lengthOf(outro());
        const keepPick = () => {
            st.p.parts = { intro: pick.intro || null, outro: pick.outro === 'same' ? 'same' : pick.outro || null };
            Store.put('kv', 'bumperPick', st.p.parts).catch(() => null);
            E.dirty();
        };
        const most = () => (o.kind === 'own' ? 600 : P.PLATFORMS[o.kind].most);
        /** The lengths that fit where the clips go: their longest within the platform's limit, room for the shortest with the bumpers. */
        const lengths = () => LENGTHS.filter((l) => l[1] <= most() && l[0] + 5 <= most() - bumpers() - MARGIN);
        const range = () => {
            const list = lengths(), l = list[clamp(o.len, 0, Math.max(0, list.length - 1))] || [10, Math.max(15, most() - bumpers() - MARGIN)];
            return [l[0], Math.floor(Math.min(l[1], most() - bumpers() - (o.kind === 'own' ? 0 : MARGIN)))];
        };
        // the shape the clips are saved in, and how the picture fills it
        const out = () => {
            const W = st.p.width, H = st.p.height, s = Math.min(W, H) >= 1000 ? 1080 : 720;
            if (o.shape === 'tall' && H < W * 1.5) return { w: s, h: Math.round((s * 16) / 9 / 2) * 2 };
            if (o.shape === 'square' && Math.abs(W - H) > 4) return { w: s, h: s };
            const own = X.sizes(W, H).find((z) => Math.min(z.w, z.h) <= 1080) || X.sizes(W, H)[0];
            return { w: own.w, h: own.h };
        };
        const reshaped = () => {
            const z = out();
            return Math.abs(z.w / z.h - st.p.width / st.p.height) > 0.01;
        };
        const people = () => o.fill === 'people' && !!AF() && reshaped();
        const fitOf = (clip) => (!reshaped() ? {} : o.fill === 'people' ? (clip.plan ? { fit: 'reframe', plan: clip.plan, look: AF().LOOK() } : { fit: 'blur' })
            : o.fill === 'blur' ? { fit: 'blur' } : { fit: 'cover', x: o.fill === 'follow' ? clip.focus : 0.5 });
        /** Puts a picture into the new shape, as the clip will be saved (t: its time in the edit, for Everyone in view). */
        const paint = (g, src, sw, sh, W, H, f, t) => {
            if (f.fit === 'reframe') Studio.Reframe.draw(g, src, sw, sh, Studio.Reframe.partAt(f.plan, t), W, H, f.look);
            else X.place(g, src, W, H, f.fit, f.x);
        };
        /** A clip's people looked at (again when its ends moved past what was looked at): Everyone in view. */
        const framing = new Map();
        const frameClip = (c, signal, onProgress) => {
            if (!people() || AF().covers(c.plan, c.start, c.end)) return Promise.resolve(c.plan);
            if (framing.has(c)) return framing.get(c);
            const job = AF().editPlan(c.start, c.end, { signal, onProgress }).then((plan) => {
                c.plan = plan;
                return plan;
            }, (e) => {
                if (e instanceof X.Stop || e instanceof Studio.Reframe.Stop) throw e;
                console.warn('AI clips: Everyone in view could not look at this clip', e);
                return null;
            }).finally(() => framing.delete(c));
            framing.set(c, job);
            return job;
        };

        let talk = null, run = null, lines = null, stills = [], found = [], clips = [], stopper = null, used = null;
        const listen = async (signal) => {
            for (;;) {
                talk = P.listen(st.p, L);
                if (talk.ready || signal.aborted) return talk;
                await new Promise((r) => setTimeout(r, 300));
            }
        };

        await ui.dialog('<div id="edAiBox"></div>', (d, close) => {
            d.classList.add('is-parts', 'is-aiclips');
            const box = d.querySelector('#edAiBox');
            const q = (sel) => box.querySelector(sel);
            const seg = (g, list, on) => '<div class="ed-seg" data-g="' + g + '">' + list.map(([v, l, small]) => '<button type="button" data-v="' + esc(String(v)) + '" class="' + (String(v) === String(on) ? 'is-on' : '') + '">' + l + (small ? '<small>' + small + '</small>' : '') + '</button>').join('') + '</div>';
            const bumpCard = (which) => {
                const m = which === 'intro' ? intro() : outro(), same = which === 'outro' && pick.outro === 'same';
                const note = which === 'outro' && same ? (m ? 'Same as before · ' + Studio.time(B.lengthOf(m)) : 'Same as before: none') : m ? Studio.time(B.lengthOf(m)) : 'None';
                return '<div class="ed-bump"><button type="button" class="ed-bumpcard" data-a="bump-' + which + '"><i class="pic"' + (m && m.thumb ? ' style="background-image:url(&quot;' + esc(m.thumb) + '&quot;)"' : '') + '>' + (m && m.thumb ? '' : ic(m ? 'film' : 'plus')) + '</i>'
                    + '<span><b>' + (which === 'intro' ? 'Before each clip' : 'After each clip') + '</b><small>' + esc(m && !same ? m.name + ' · ' : '') + esc(note) + '</small></span></button>'
                    + (m && !same ? '<button type="button" class="ed-t" data-a="nobump-' + which + '" title="No bumper ' + (which === 'intro' ? 'before' : 'after') + ' each clip" aria-label="No bumper">' + ic('x') + '</button>' : '') + '</div>';
            };
            const shapeName = () => {
                const z = out();
                return z.w + ' × ' + z.h;
            };

            // ---- 1 the choices

            const form = () => {
                const cf = conf(), plat = P.PLATFORMS[o.kind], [lo, hi] = range(), minutes = Math.ceil(L / 60);
                const W = st.p.width, H = st.p.height, tall = H > W * 1.05;
                const list = lengths();
                o.len = clamp(o.len, 0, Math.max(0, list.length - 1));
                box.innerHTML = '<h2>' + ic('sparkles') + ' AI clips</h2><p>The AI reads your whole video and picks the moments that work as short videos of their own: a strong start, a complete thought, the right length for where they go. You check them, then each is saved as a video of its own, with your bumpers.</p>'
                    + (!cf.ready ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>LemonJuice’s AI is not available just now. Try again later' + (cf.mode === 'credits' && C.routes.aiSettings ? ', or use your own AI key or the AI on your computer (<a href="' + esc(C.routes.aiSettings) + '" target="_blank" rel="noopener">Settings › AI</a>)' : '') + '.</span></p>' : '')
                    + '<h3>Where the clips go</h3>' + seg('kind', Object.entries(P.PLATFORMS).map(([k, x]) => [k, ic(x.icon) + '<span>' + esc(x.label) + '</span>', x.most ? 'up to ' + Studio.time(x.most) : 'up to 10:00']), o.kind).replace('class="ed-seg"', 'class="ed-seg ed-plats"')
                    + '<h3>How long each clip</h3>' + (list.length ? seg('len', list.map((l, i) => [i, spanName(l)]), o.len) : '<p class="ed-warn">' + ic('triangle-alert') + '<span>The bumpers leave no room for a clip here: choose shorter bumpers.</span></p>')
                    + (list.length && L < lo ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>This video is shorter than one clip of ' + lo + ' s: choose shorter clips.</span></p>' : '')
                    + '<p class="ed-hint">' + ic('info') + '<span>' + esc(plat.hint) + (bumpers() ? ' Each clip is ' + lo + ' to ' + hi + ' s, so that with its bumpers it stays within ' + Studio.time(most()) + '.' : '') + '</span></p>'
                    + '<div class="ed-aicols"><div><h3>How many clips</h3>' + seg('count', COUNTS.map((n) => [n, n === ALL ? 'All good ones' : 'Up to ' + n]), o.count)
                    + (o.count === ALL ? '<p class="ed-hint">' + ic('info') + '<span>The AI keeps every clip good enough to post, however many there are, in the order they come in the video. A long video can give many.</span></p>' : '') + '</div>'
                    + '<div><h3>Spoken in</h3>' + seg('lang', LANGS, o.lang) + '</div></div>'
                    + '<h3>The shape</h3>' + seg('shape', [['tall', ic('smartphone') + 'Tall', '9:16'], ['square', ic('square') + 'Square', '1:1'], ['same', ic('monitor') + 'As the video', W + ' × ' + H]], o.shape)
                    + (reshaped() ? '<div class="ed-seg" data-g="fill" style="margin-top:8px">' + FILLS.map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (o.fill === v ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div>'
                        + '<p class="ed-hint">' + ic('info') + '<span>' + (o.fill === 'people' ? 'Every person stays in view: each one’s box in a call is found and the boxes are arranged to fill the shape, cropped cleanly around the faces; one person is followed by their face; bumpers and slides are cut out whole. This is done on your computer and uses no AI credits.' : o.fill === 'follow' ? 'The AI looks at the pictures and keeps the person talking in view; you can move it for each clip.' : o.fill === 'middle' ? 'The middle of the picture stays; its sides are cut off.' : 'All of the picture shows, small, on a blurred copy of itself.') + ' Saved as ' + shapeName() + '.</span></p>'
                        : (o.shape !== 'same' && tall ? '<p class="ed-hint">' + ic('info') + '<span>Your video is tall already: it stays as it is.</span></p>' : ''))
                    + '<h3>Bumpers</h3><div class="ed-bumps">' + bumpCard('intro') + bumpCard('outro') + '</div>'
                    + '<div class="ed-aiuse">' + ic('sparkles') + '<span>' + costLine(cf, minutes, 'This video is ' + Studio.time(L) + ': reading it', ' (one a minute, or none when this edit was read before this month)') + '</span></div>'
                    + (short(cf, minutes) ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>Not enough AI credits for this video. Buy more, or use your own AI key or the AI on your computer (Settings › AI), then press Find clips.</span></p>' : '')
                    + (cf.mode === 'local' && !localReady() ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>First choose the AI on your computer and its model, in this browser: ' + (C.routes.aiSettings ? '<a href="' + esc(C.routes.aiSettings) + '" target="_blank" rel="noopener">Settings › AI</a>' : 'Settings › AI') + '. Then press Find clips.</span></p>' : '')
                    + '<p class="ed-hint">' + ic('lock') + '<span>What is said is heard here, on your computer. ' + (cf.mode === 'local' ? 'Only the words go to the AI on your computer (LemonJuice writes the questions); no pictures are sent.' : 'Only the words and a few small pictures go to the AI.') + ' The video itself never leaves your computer. The first time, the listener (about 80 MB) is downloaded once and kept in this browser.</span></p>'
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="find"' + (!cf.ready || !list.length || L < lo || short(cf, minutes) ? ' disabled' : '') + '>' + ic('sparkles') + '<span>Find clips</span></button></div>';
            };

            // ---- 2 the work: hear, look, ask, choose

            const STEPS = [['ready', 'Getting the listener ready'], ['look', 'Looking at the video'], ['hear', 'Hearing what is said'], ['ask', 'The AI reads it'], ['pick', 'Choosing the best clips'], ['frame', 'Keeping everyone in view']];
            const state = {};
            const working = () => {
                box.innerHTML = '<h2>' + ic('sparkles') + ' Finding clips</h2><ol class="ed-steps">' + STEPS.filter(([k]) => k !== 'frame' || people()).map(([k, l]) => '<li data-s="' + k + '">' + ic('circle') + '<b>' + (k === 'pick' && o.count === ALL ? 'Keeping the good clips' : l) + '</b><small></small></li>').join('') + '</ol>'
                    + '<div class="ed-bar"><i></i></div><p class="ed-hint">' + ic('info') + '<span>Keep this tab open. You can work in other windows meanwhile. The video stays on your computer.</span></p>'
                    + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
            };
            const mark = (k, how, note) => {
                state[k] = how;
                const li = q('[data-s="' + k + '"]');
                if (!li) return;
                li.className = 'is-' + how;
                const icon = how === 'done' ? 'circle-check' : how === 'now' ? 'loader-circle' : how === 'skip' ? 'circle-check' : 'circle';
                li.querySelector('.ic').outerHTML = ic(icon, how === 'now' ? 'spin' : '');
                if (note !== undefined) li.querySelector('small').textContent = note;
            };
            const bar = (p) => {
                const el = q('.ed-bar i');
                if (el) el.style.width = Math.round(clamp(p, 0, 1) * 100) + '%';
                document.title = Math.round(clamp(p, 0, 1) * 100) + '% · AI clips · ' + st.name;
            };

            const find = async () => {
                if (conf().mode === 'local' && !localReady()) {
                    form();
                    return ui.toast('error', 'First choose the AI on your computer and its model in Settings › AI.');
                }
                const signal = (stopper = newStopper());
                const [lo, hi] = range();
                busy = true;
                working();
                const progress = { ready: 0, look: 0, hear: 0, ask: 0, pick: 0, frame: 0 };
                const framed = people();
                const total = () => bar((progress.ready * 0.08 + progress.look * 0.1 + progress.hear * 0.55 + progress.ask * 0.17 + progress.pick * 0.1) * (framed ? 0.9 : 1) + (framed ? progress.frame * 0.1 : 0));
                try {
                    // the listener loads while the run starts and the pictures are taken
                    const subject = await fingerprint(st.p, L);
                    const cacheKey = 'aiwords:' + subject + ':' + o.lang;
                    const kept = await Store.get('kv', cacheKey).catch(() => null);
                    lines = kept && Array.isArray(kept.lines) ? fitLines(kept.lines) : null;
                    let loading = null;
                    if (lines) mark('ready', 'skip', 'Heard before: not needed');
                    else {
                        mark('ready', 'now', ready ? '' : 'About 80 MB, only the first time');
                        loading = whenReady((m) => {
                            if (m.total > 0) {
                                progress.ready = m.loaded / m.total;
                                mark('ready', 'now', Studio.bytes(m.loaded) + ' of ' + Studio.bytes(m.total) + ' · only the first time');
                                total();
                            }
                        }, signal).then(() => {
                            progress.ready = 1;
                            mark('ready', 'done', 'Ready');
                            total();
                        });
                        loading.catch(() => null);
                    }
                    const started = await ask({ step: 'start', seconds: Math.round(L * 100) / 100, subject, platform: o.kind, min: lo, max: hi, count: o.count, language: o.lang }, signal, 1);
                    run = started.run;
                    const mode = started.mode || conf().mode;
                    used = { mode, minutes: started.minutes, left: Math.max(0, started.left - (mode === 'credits' ? started.minutes : 0)), cap: started.cap, renews: started.renews };

                    // pictures
                    mark('look', 'now');
                    const times = [];
                    for (let t = Math.min(EVERY / 2, L / 2); t < L; t += EVERY) times.push(t);
                    stills = (await X.stills(st.p, ui.exportEnv(), times, {
                        width: 448, signal,
                        onProgress(n, of) {
                            progress.look = n / of;
                            mark('look', 'now', n + ' of ' + of + ' pictures');
                            total();
                        },
                    })).map((s) => Object.assign(s, { url: URL.createObjectURL(s.blob) }));
                    mark('look', 'done', stills.length + ' pictures');
                    if (signal.aborted) throw new X.Stop('Stopped');

                    // the parts the AI reads, overlapping by a clip's length
                    const win = conf().window || 240, lap = Math.min(hi, 120), windows = [];
                    for (let a = 0; a < L; a += win) {
                        const b = Math.min(L, a + win + lap);
                        windows.push({ from: a, to: b });
                        if (b >= L) break;
                    }
                    found = [];
                    let sent = 0, asking = null, heardTo = lines ? L : 0, skipped = 0;
                    const readWindow = async (w) => {
                        const mine = lines.filter((l) => l[0] >= w.from - 0.5 && l[1] <= w.to + 0.5);
                        const pics = [];
                        // the AI on this computer reads only the words
                        const seen = conf().mode === 'local' ? [] : stills.filter((s) => s.t >= w.from && s.t <= w.to), every = Math.max(1, Math.ceil(seen.length / 8));
                        for (const s of seen.filter((x, i) => i % every === 0)) pics.push({ t: Math.round(s.t * 10) / 10, jpeg: await base64(s.blob) });
                        try {
                            const got = await ask({ step: 'window', run, from: w.from, to: w.to, lines: mine, pictures: pics }, signal);
                            for (const c of got.clips || []) found.push(Object.assign(snap(c, talk, L, hi), { id: found.length }));
                        } catch (e) {
                            if (e instanceof X.Stop || signal.aborted || e.status !== 503) throw e;
                            skipped++;
                        }
                    };
                    let failure = null;
                    const pump = () => {
                        if (asking || failure || sent >= windows.length || signal.aborted) return;
                        const w = windows[sent];
                        if (heardTo < w.to - 0.05) return;
                        sent++;
                        mark('ask', 'now', 'Part ' + sent + ' of ' + windows.length);
                        asking = readWindow(w).catch((e) => (failure = e)).then(() => {
                            asking = null;
                            progress.ask = Math.min(1, sent / windows.length);
                            total();
                            pump();
                        });
                    };

                    mark('hear', 'now', 'Finding where people talk');
                    talk = await listen(signal);
                    if (!lines) {
                        await loading;
                        mark('hear', 'now', '');
                        const pieces = piecesOf(talk, L), heard = [];
                        const all = pieces.reduce((n, p) => n + p.b - p.a, 0) || 1;
                        let done = 0;
                        const sound = soundReader(st.p, L, signal);
                        try {
                            for (const p of pieces) {
                                if (signal.aborted) throw new X.Stop('Stopped');
                                if (failure) throw failure;
                                const audio = await sound.take(p.a, p.b);
                                const chunks = audio.length > HZ * 0.3 ? await hearPiece(audio, o.lang) : [];
                                for (const ch of chunks) heard.push(...fitLine(tenth(p.a + ch.a), tenth(p.a + ch.b), ch.text));
                                done += p.b - p.a;
                                heardTo = p.b;
                                lines = heard;
                                progress.hear = done / all;
                                mark('hear', 'now', Studio.time(p.b) + ' of ' + Studio.time(L));
                                total();
                                pump();
                            }
                        } finally {
                            await sound.close();
                        }
                        heardTo = L;
                        lines = heard;
                        Store.put('kv', cacheKey, { lines, at: Date.now() }).catch(() => null);
                        mark('hear', 'done', lines.length ? lines.length + ' lines heard' : 'Nobody heard talking');
                    } else mark('hear', 'skip', 'Heard before: ' + lines.length + ' lines');
                    progress.hear = 1;
                    pump();
                    while (asking || (sent < windows.length && !failure)) {
                        if (signal.aborted) throw new X.Stop('Stopped');
                        await (asking || new Promise((r) => setTimeout(r, 100)));
                        pump();
                    }
                    if (failure) throw failure;
                    mark('ask', 'done', windows.length + (windows.length === 1 ? ' part' : ' parts') + (skipped ? ', ' + skipped + ' not read' : ''));

                    // the best of them
                    const list = dedupe(found);
                    mark('pick', 'now', list.length + ' clips found');
                    let chosen = [];
                    if (list.length) {
                        const best = list.length > 120 ? list.slice().sort((x, y) => y.score - x.score).slice(0, 120) : list;
                        /** The AI's pick of some clips, with its titles and captions; null when it gave no answer. */
                        const weigh = async (some) => {
                            try {
                                const got = await ask({ step: 'pick', run, candidates: some.map((c) => ({ id: c.id, start: c.start, end: c.end, score: c.score, title: c.title, hook: c.hook || '', why: c.why || '', says: saysOf(lines, c.start, c.end) })) }, signal);
                                return (got.clips || []).map((p) => {
                                    const c = some.find((x) => x.id === p.id);
                                    return c ? Object.assign({}, c, { title: p.title || c.title, caption: p.caption || '', why: p.why || c.why }) : null;
                                }).filter(Boolean);
                            } catch (e) {
                                if (e instanceof X.Stop || signal.aborted) throw e;
                                console.warn('AI clips: chosen by score instead', e);
                                return null;
                            }
                        };
                        if (o.count === ALL) {
                            // a few at a time, in the order of the video, two asked at once: each answer comes inside the request limit
                            const inOrder = best.slice().sort((x, y) => x.start - y.start), groups = [];
                            for (let i = 0; i < inOrder.length; i += AT_ONCE) groups.push(inOrder.slice(i, i + AT_ONCE));
                            let next = 0, weighed = 0;
                            const lane = async () => {
                                while (next < groups.length) {
                                    if (signal.aborted) throw new X.Stop('Stopped');
                                    const some = groups[next++];
                                    const got = await weigh(some);
                                    chosen.push(...(got || some.filter((c) => c.score >= GOOD).map((c) => Object.assign({ caption: '' }, c))));
                                    weighed++;
                                    progress.pick = weighed / groups.length;
                                    mark('pick', 'now', list.length + ' clips found · ' + Math.min(list.length, weighed * AT_ONCE) + ' weighed');
                                    total();
                                }
                            };
                            await Promise.all([lane(), lane()]);
                            // clips of neighbouring groups may overlap
                            chosen = apart(chosen);
                        } else chosen = (await weigh(best)) || [];
                        if (!chosen.length) chosen = bestOf(list, o.count === ALL ? 3 : o.count).map((c) => Object.assign({ caption: '' }, c));
                    }
                    clips = chosen.map((c) => Object.assign(c, { keep: true, x: c.focus === undefined ? 0.5 : c.focus }));
                    progress.pick = 1;
                    total();
                    mark('pick', 'done');
                    // everyone in view: each clip's people found, on this computer
                    if (framed && clips.length) {
                        mark('frame', 'now');
                        const all = clips.reduce((n, c) => n + c.end - c.start, 0) || 1;
                        let seen = 0;
                        for (const c of clips) {
                            await frameClip(c, signal, (n, of) => {
                                progress.frame = (seen + (c.end - c.start) * (n / of)) / all;
                                mark('frame', 'now', Math.round(progress.frame * 100) + '%');
                                total();
                            });
                            if (signal.aborted) throw new X.Stop('Stopped');
                            seen += c.end - c.start;
                        }
                        progress.frame = 1;
                        const most = Math.max(0, ...clips.map((c) => Studio.Reframe.count(c.plan)));
                        mark('frame', 'done', most ? (most === 1 ? 'One person' : most + ' people') + ' kept in view' : 'Shown whole on a blur');
                        total();
                    }
                    busy = false;
                    document.title = st.name + ' · Video editor';
                    if (used && used.mode === 'credits') refreshCredits();
                    showClips();
                } catch (e) {
                    busy = false;
                    document.title = st.name + ' · Video editor';
                    if (e instanceof X.Stop || signal.aborted) {
                        stopListener();
                        return form();
                    }
                    console.error('AI clips', e);
                    box.innerHTML = '<div class="ed-done">' + ic('triangle-alert') + '<h2>No clips this time</h2><p>' + esc(e.message || 'Something went wrong.') + '</p></div>'
                        + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Close</button><button type="button" class="ed-btn is-main" data-a="back">' + ic('repeat') + 'Try again</button></div>';
                }
            };

            // ---- 3 the clips: watch, nudge, keep the speaker in view, save

            const view = { me: 0, k: -1, at: 0 };
            let raf = 0, sel = 0;
            const stillAt = (t) => stills.reduce((best, s) => (!best || Math.abs(s.t - t) < Math.abs(best.t - t) ? s : best), null);
            const thumbs = new Map();
            const drawThumb = async (cv, clip) => {
                const s = stillAt(clip.start + Math.min(4, (clip.end - clip.start) / 3));
                if (!s) return;
                let img = thumbs.get(s.url);
                if (!img) {
                    img = new Image();
                    img.src = s.url;
                    thumbs.set(s.url, img);
                }
                if (!img.complete) await new Promise((r) => (img.onload = img.onerror = r));
                const g = cv.getContext('2d'), f = fitOf(clip);
                g.fillStyle = '#000';
                g.fillRect(0, 0, cv.width, cv.height);
                paint(g, img, img.naturalWidth, img.naturalHeight, cv.width, cv.height, f, s.t);
            };
            const kept = () => clips.filter((c) => c.keep);
            /** What finding them used. */
            const usedLine = () => {
                if (!used) return '';
                if (used.mode === 'own') return ' Your own AI key found them: no AI credits used.';
                if (used.mode === 'local') return ' The AI on your computer found them: no AI credits used.';
                if (used.mode !== 'credits') return '';
                return used.minutes ? ' This used ' + credits(used.minutes) + ' (' + credits(used.left) + ' left).' : ' This edit was read before this month, so it used no AI credits.';
            };
            /** The AI credits left, from Meetly (after a run's first answer took them). */
            const refreshCredits = () => Studio.api('POST', C.routes.aiClips, { step: 'status' }).then((x) => {
                if (x && x.data) C.aiClips = x.data;
            }).catch(() => null);
            const lenOf = (c) => c.end - c.start;
            const card = (c, k) => '<li class="ed-aiclip' + (k === sel ? ' is-sel' : '') + (c.keep ? '' : ' is-off') + '" data-k="' + k + '">'
                + '<button type="button" class="pic" data-pick="' + k + '" style="aspect-ratio:' + out().w + ' / ' + out().h + '" title="Watch it here"><canvas width="' + Math.round((120 * out().w) / out().h) + '" height="120"></canvas><b>' + (k + 1) + '</b></button>'
                + '<div class="txt"><div class="top"><label class="ed-check" title="Save this clip"><input type="checkbox" data-keep="' + k + '"' + (c.keep ? ' checked' : '') + '></label>'
                + '<input class="ed-in" data-title="' + k + '" maxlength="80" value="' + esc(c.title) + '" aria-label="Its title (the file’s name)"><span class="score" title="How well the AI thinks it holds viewers">' + c.score + '</span></div>'
                + (c.why ? '<p class="why">' + ic('sparkles') + esc(c.why) + '</p>' : '')
                + '<div class="ends"><span>Starts</span><button type="button" class="ed-t" data-n="' + k + ':a:-1" title="Start a moment earlier" aria-label="Start earlier">' + ic('minus') + '</button><b data-at="' + k + ':a">' + Studio.time(c.start, true) + '</b><button type="button" class="ed-t" data-n="' + k + ':a:1" title="Start a moment later" aria-label="Start later">' + ic('plus') + '</button>'
                + '<span>ends</span><button type="button" class="ed-t" data-n="' + k + ':b:-1" title="End a moment earlier" aria-label="End earlier">' + ic('minus') + '</button><b data-at="' + k + ':b">' + Studio.time(c.end, true) + '</b><button type="button" class="ed-t" data-n="' + k + ':b:1" title="End a moment later" aria-label="End later">' + ic('plus') + '</button>'
                + '<small data-len="' + k + '">' + Studio.time(lenOf(c) + bumpers()) + (bumpers() ? ' with bumpers' : '') + '</small><button type="button" class="ed-t" data-play="' + k + '" title="Play it, with its bumpers">' + ic('play') + '</button></div>'
                + (reshaped() && (o.fill === 'follow' || o.fill === 'middle') ? '<label class="ed-slide ed-inview">Keep in view<input type="range" data-x="' + k + '" min="0" max="1000" value="' + Math.round(c.x * 1000) + '" aria-label="What stays in view across the picture"></label>' : '')
                + '<div class="cap"><textarea class="ed-in" data-caption="' + k + '" rows="2" maxlength="2200" placeholder="A caption for the post" aria-label="A caption for the post">' + esc(c.caption || '') + '</textarea>'
                + '<span class="tools"><button type="button" class="ed-t" data-copy="' + k + '" title="Copy the title, caption and hashtags" aria-label="Copy">' + ic('copy') + '</button><button type="button" class="ed-t" data-recap="' + k + '" title="Write this caption again with AI, in your caption style" aria-label="Write it again">' + ic('sparkles') + '</button></span></div>'
                + '<input class="ed-in ed-tags" data-tags="' + k + '" maxlength="400" value="' + esc(c.tags || '') + '" placeholder="#hashtags" aria-label="Hashtags">'
                + '</div></li>';
            const showClips = () => {
                stopPlay();
                cancelAnimationFrame(raf);
                if (!clips.length) {
                    box.innerHTML = '<div class="ed-done">' + ic('info') + '<h2>No good clips found</h2><p>' + (lines && lines.length ? 'The AI found no part that works on its own at this length. Try other lengths, or another platform.' : 'Nobody was heard talking in this video, and AI clips go by what is said. Try Auto cut instead.') + '</p></div>'
                        + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Close</button><button type="button" class="ed-btn is-main" data-a="back">' + ic('repeat') + 'Other choices</button></div>';
                    return;
                }
                sel = clamp(sel, 0, clips.length - 1);
                const z = out(), picH = 380, picW = Math.round(Math.min(430, (picH * z.w) / z.h));
                const folder = P.folder.now();
                box.innerHTML = '<h2>' + ic('sparkles') + ' ' + clips.length + (clips.length === 1 ? ' clip' : ' clips') + ' for ' + esc(P.PLATFORMS[o.kind].label) + '</h2>'
                    + '<p>' + (o.count === ALL ? 'In the order they come in the video.' : 'Best first.') + ' Watch each one, move its start or end if you like, and untick any you don’t want.' + usedLine() + '</p>'
                    + '<div class="ed-cutview ed-aiview" style="grid-template-columns:' + picW + 'px minmax(0,1fr)"><div class="ed-cutpic" style="--pw:' + picW + 'px"><div class="pic" style="aspect-ratio:' + z.w + ' / ' + z.h + '">'
                    + '<canvas id="edAiPic" width="' + picW * 2 + '" height="' + Math.round((picW * 2 * z.h) / z.w) + '" aria-label="The clip"></canvas><video id="edAiBump" playsinline hidden></video><span class="tag" id="edAiTag" hidden></span></div>'
                    + '<div class="ed-cutbar"><button type="button" class="ed-btn is-small" data-a="play" id="edAiPlay">' + ic('play') + '<span>Play</span></button><span id="edAiNow"></span></div></div>'
                    + '<div class="ed-cutside"><ol class="ed-ailist" id="edAiList">' + clips.map(card).join('') + '</ol></div></div>'
                    + '<h3>Captions</h3><div class="ed-capbar"><span>' + ic('sparkles') + '<span><b>' + esc(styleName()) + '</b><small>Choose how the AI writes them: tone, voice, goal and more. It writes each again with hashtags; you can change every word.</small></span></span>'
                    + '<button type="button" class="ed-btn is-small" data-a="captions">' + ic('pencil') + '<span>Write captions</span></button></div>'
                    + '<h3>Saving</h3><div class="ed-seg" data-g="quality">' + Object.entries(X.QUALITY).map(([k, x]) => '<button type="button" data-v="' + k + '" class="' + (o.quality === k ? 'is-on' : '') + '">' + x.label + '<small>' + z.w + ' × ' + z.h + '</small></button>').join('') + '</div>'
                    + '<div class="ed-where">' + ic('folder') + '<span>' + (P.folder.can ? (folder ? 'The folder “<b>' + esc(folder.name) + '</b>”' : '<b>Choose the folder</b> the clips go in') : 'Your <b>Downloads</b>, one clip after another') + '</span>' + (P.folder.can ? '<button type="button" class="ed-btn is-small" data-a="folder">' + (folder ? 'Another folder' : 'Choose a folder') + '</button>' : '') + '</div>'
                    + '<p class="ed-hint">Each clip is named by its title; the titles and captions go in a text file beside them. Your edit stays as it is.</p>'
                    + (C.watermark ? '<p class="ed-hint">' + ic('info') + '<span>On the ' + esc(C.plan) + ' plan, saved videos carry a small “Made with LemonJuice” mark.' + (C.routes.upgrade ? ' <a href="' + esc(C.routes.upgrade) + '" target="_blank" rel="noopener">Upgrade to remove it</a>.' : '') + '</span></p>' : '')
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-a="back">' + ic('chevron-left') + 'Other choices</button><span class="sp"></span><button type="button" class="ed-btn" data-close>Close</button><button type="button" class="ed-btn is-main" data-a="save" id="edAiGo">' + ic('download') + '<span></span></button></div>';
                box.querySelectorAll('.ed-aiclip').forEach((li) => drawThumb(li.querySelector('canvas'), clips[Number(li.getAttribute('data-k'))]));
                counted();
                choose(sel, true);
                raf = requestAnimationFrame(tick);
            };
            const counted = () => {
                const go = q('#edAiGo'), n = kept().length;
                if (!go) return;
                go.disabled = !n;
                go.querySelector('span').textContent = n ? 'Save ' + n + (n === 1 ? ' clip' : ' clips') : 'Tick a clip to save';
            };
            const choose = (k, quiet) => {
                sel = k;
                box.querySelectorAll('.ed-aiclip').forEach((li) => li.classList.toggle('is-sel', Number(li.getAttribute('data-k')) === k));
                if (!quiet) stopPlay();
                const c = clips[k];
                if (c && !st.playing) E.seek(c.start + Math.min(1.5, lenOf(c) / 3));
            };
            const tick = () => {
                raf = requestAnimationFrame(tick);
                const pic = q('#edAiPic');
                if (!pic) return;
                const v = q('#edAiBump');
                const c = clips[view.k >= 0 ? view.k : sel];
                if ((!v || v.hidden) && c) {
                    const g = pic.getContext('2d'), f = fitOf(c);
                    try {
                        g.fillStyle = '#000';
                        g.fillRect(0, 0, pic.width, pic.height);
                        const cv = E.canvas();
                        paint(g, cv, cv.width, cv.height, pic.width, pic.height, f, st.time);
                    } catch (e) { /* not drawn yet */ }
                }
                const now = q('#edAiNow');
                if (now && c) {
                    const t = clamp(st.time - c.start, 0, lenOf(c));
                    now.textContent = 'Clip ' + ((view.k >= 0 ? view.k : sel) + 1) + ' · ' + Studio.time(t) + ' of ' + Studio.time(lenOf(c));
                }
            };
            const playMark = () => {
                const playing = view.k >= 0;
                box.querySelectorAll('[data-play]').forEach((el) => {
                    const on = Number(el.getAttribute('data-play')) === view.k;
                    el.classList.toggle('is-on', on);
                    el.innerHTML = ic(on ? 'pause' : 'play');
                });
                const p = q('#edAiPlay');
                if (p) p.innerHTML = ic(playing ? 'pause' : 'play') + '<span>' + (playing ? 'Pause' : 'Play') + '</span>';
            };
            const stopPlay = () => {
                view.me++;
                view.k = -1;
                const v = q('#edAiBump'), tag = q('#edAiTag');
                if (v && !v.hidden) {
                    v.pause();
                    v.hidden = true;
                }
                if (tag) tag.hidden = true;
                E.pause();
                playMark();
            };
            const playTo = (a, z, me) => new Promise((done) => {
                E.seek(a);
                E.play(z);
                const wait = () => (view.me !== me || !st.playing ? done() : setTimeout(wait, 60));
                setTimeout(wait, 60);
            });
            const bumpPlay = (m, me, say) => new Promise((done) => {
                const v = q('#edAiBump'), tag = q('#edAiTag');
                if (!v || !M.has(m.id)) return done();
                let over = false, watch = 0;
                const end = () => {
                    if (over) return;
                    over = true;
                    clearInterval(watch);
                    v.onended = v.onerror = null;
                    v.pause();
                    v.hidden = true;
                    if (tag) tag.hidden = true;
                    done();
                };
                const z = out(), fits = m.width && m.height && Math.abs(m.width / m.height - z.w / z.h) <= 0.02;
                v.classList.toggle('is-cover', !!fits);
                if (v.getAttribute('data-id') !== m.id) {
                    v.src = M.url(m.id);
                    v.setAttribute('data-id', m.id);
                }
                v.hidden = false;
                if (tag) {
                    tag.textContent = say;
                    tag.hidden = false;
                }
                const stopAt = B.lengthOf(m);
                watch = setInterval(() => {
                    if (view.me !== me || !v.isConnected || v.currentTime >= stopAt - 0.04) end();
                }, 50);
                v.onended = v.onerror = end;
                v.currentTime = 0;
                v.play().catch(end);
            });
            const playClip = async (k) => {
                stopPlay();
                choose(k, true);
                const me = ++view.me, c = clips[k], first = intro(), after = outro();
                view.k = k;
                playMark();
                if (first) await bumpPlay(first, me, 'Bumper before the clip');
                if (view.me === me) await playTo(c.start, c.end, me);
                if (view.me === me && after) await bumpPlay(after, me, 'Bumper after the clip');
                if (view.me !== me) return;
                view.k = -1;
                playMark();
            };
            /** A clip's start (a) or end (b), a second on or back, into the quiet when there is some near. */
            const nudge = (k, end, dir) => {
                const c = clips[k], [, hi] = range();
                let t = (end ? c.end : c.start) + dir;
                const near = talk && talk.any ? talk.pauses.map((p) => (end ? Math.min(p.b, p.a + 0.25) : Math.max(p.a, p.b - 0.15))).filter((x) => Math.abs(x - t) < 0.6).sort((x, y) => Math.abs(x - t) - Math.abs(y - t))[0] : undefined;
                if (near !== undefined) t = near;
                if (end) c.end = Math.round(clamp(t, c.start + 3, Math.min(L, c.start + hi)) * 100) / 100;
                else c.start = Math.round(clamp(t, Math.max(0, c.end - hi), c.end - 3) * 100) / 100;
                box.querySelector('[data-at="' + k + ':a"]').textContent = Studio.time(c.start, true);
                box.querySelector('[data-at="' + k + ':b"]').textContent = Studio.time(c.end, true);
                box.querySelector('[data-len="' + k + '"]').textContent = Studio.time(lenOf(c) + bumpers()) + (bumpers() ? ' with bumpers' : '');
                if (people() && !AF().covers(c.plan, c.start, c.end)) {
                    frameClip(c).then(() => {
                        const li = box.querySelector('.ed-aiclip[data-k="' + k + '"]');
                        if (li) drawThumb(li.querySelector('canvas'), c);
                    }).catch(() => null);
                }
                stopPlay();
                choose(k, true);
                E.seek(end ? Math.max(c.start, c.end - 2.5) : c.start);
                if (end) setTimeout(() => playTo(Math.max(c.start, c.end - 2.5), c.end, view.me), 30);
            };

            // ---- 4 saving

            const done = [];
            let saved = null; // the last save: { list, lens, failed, stopped, place }
            const save = async () => {
                stopPlay();
                cancelAnimationFrame(raf);
                keepPrefs();
                let target = null;
                if (P.folder.can) {
                    let folder = P.folder.now() || (await P.folder.choose());
                    if (!folder) return (raf = requestAnimationFrame(tick));
                    if (!(await ui.allowed(folder, 'readwrite'))) {
                        raf = requestAnimationFrame(tick);
                        return ui.toast('error', 'The browser did not let LemonJuice write in “' + folder.name + '”. Choose the folder again, or allow it.');
                    }
                    target = { dir: folder };
                }
                const first = intro(), last = outro();
                for (const m of [first, last]) {
                    if (m && !M.has(m.id)) {
                        raf = requestAnimationFrame(tick);
                        return ui.toast('error', 'First find the bumper “' + m.name + '” (Media, on the left).');
                    }
                }
                const list = kept(), z = out(), env = ui.exportEnv();
                // other clips than last time: none of them is saved yet
                if (!saved || saved.list.length !== list.length || saved.list.some((c, k) => c !== list[k])) done.length = 0;
                if (people() && list.some((c) => !AF().covers(c.plan, c.start, c.end))) {
                    box.innerHTML = '<h2>Saving the clips</h2><p role="status">' + ic('loader-circle', 'spin') + ' Keeping everyone in view…</p>';
                    for (const c of list) await frameClip(c).catch(() => null);
                }
                const project = JSON.parse(JSON.stringify(st.p));
                const shaped = { width: z.w, height: z.h, fps: project.fps, themeId: project.themeId };
                const base = X.cleanName(o.name);
                const lens = list.map((c) => lenOf(c) + B.lengthOf(first) + B.lengthOf(last));
                const all = lens.reduce((x, y) => x + y, 0);
                const signal = (stopper = { aborted: false });
                busy = E.busy = true;
                E.dropPlayers();
                box.innerHTML = '<h2>Saving the clips</h2><div class="ed-bar"><i></i></div><p id="edAiPct" role="status">Getting ready…</p><ol class="ed-partlist is-saving" id="edAiDone"></ol><p class="ed-hint">Keep this tab open. You can work in other windows meanwhile.</p><div class="ed-acts"><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
                const barEl = q('.ed-bar i'), pct = q('#edAiPct'), doneList = q('#edAiDone');
                const row = (k, s) => '<li class="is-' + s + '">' + (s === 'done' ? ic('circle-check') : s === 'now' ? ic('loader-circle', 'spin') : ic('film')) + '<b>' + esc(done[k] ? done[k].name : (k + 1) + ' · ' + list[k].title) + '</b><small>' + Studio.time(lens[k]) + (done[k] ? ' · ' + Studio.bytes(done[k].file.size) : '') + '</small></li>';
                const rows = (now) => (doneList.innerHTML = list.map((c, k) => row(k, done[k] ? 'done' : k === now ? 'now' : 'wait')).join(''));
                let failed = null, stopped = false;
                for (let k = 0; k < list.length; k++) {
                    if (done[k]) continue;
                    rows(k);
                    const c = list[k], before = lens.slice(0, k).reduce((x, y) => x + y, 0);
                    const pieces = [];
                    if (first) pieces.push({ project: B.edit(first, shaped), from: 0, to: B.lengthOf(first) });
                    pieces.push(Object.assign({ project, from: c.start, to: c.end, soft: true }, fitOf(c)));
                    if (last) pieces.push({ project: B.edit(last, shaped), from: 0, to: B.lengthOf(last) });
                    try {
                        const got = await X.video(project, env, {
                            pieces, width: z.w, height: z.h, quality: o.quality, name: X.cleanName(base + ' - ' + (k + 1) + ' ' + (c.title || 'Clip')), target, signal, mark: !!C.watermark,
                            onProgress(x) {
                                const p = (before + (x.p || 0) * lens[k]) / all, left = x.speed > 0 ? (all - before - (x.p || 0) * lens[k]) / x.speed : 0;
                                barEl.style.width = Math.round(p * 100) + '%';
                                document.title = Math.round(p * 100) + '% · ' + st.name;
                                pct.textContent = 'Clip ' + (k + 1) + ' of ' + list.length + (x.p > 0 ? ' · ' + Math.round(p * 100) + '%' + (left > 1 ? ', about ' + ui.human(left) + ' left' : '') : ' · getting ready…');
                            },
                        });
                        if (!got.handle) Studio.download(got.file, got.name);
                        done[k] = got;
                    } catch (e) {
                        if (e instanceof X.Stop) stopped = true;
                        else {
                            console.error('Studio: a clip was not made', e);
                            failed = e.message || 'The clip could not be made.';
                        }
                        break;
                    }
                }
                // the titles and captions, beside the clips
                if (done.some(Boolean)) {
                    const text = list.map((c, k) => (k + 1) + '. ' + c.title + '  (' + Studio.time(c.start) + ' – ' + Studio.time(c.end) + ' of the video)\n' + (c.caption ? c.caption + '\n' : '') + (c.tags ? c.tags + '\n' : '') + (done[k] ? 'File: ' + done[k].name + '\n' : '')).join('\n');
                    await X.put(new Blob([text], { type: 'text/plain' }), base + ' - AI clips', 'txt', target).catch(() => null);
                }
                busy = E.busy = false;
                document.title = st.name + ' · Video editor';
                E.sync();
                E.redraw();
                saved = { list, lens, failed, stopped, place: target ? 'the folder “' + esc(target.dir.name) + '”' : 'your Downloads' };
                savedView();
            };
            const savedView = () => {
                const { list, lens, failed, stopped, place } = saved;
                const count = done.filter(Boolean).length, whole = count === list.length;
                box.innerHTML = '<div class="ed-done">' + ic(whole ? 'circle-check' : 'triangle-alert') + '<h2>' + (whole ? (list.length === 1 ? 'It’s saved' : 'All ' + list.length + ' clips are saved') : stopped ? 'Stopped' : 'A clip was not saved') + '</h2>'
                    + '<p>' + (whole ? 'In ' + place + ', with a text file of their titles and captions.' : count ? count + ' of ' + list.length + ' clips are in ' + place + '.' : 'Nothing was saved.') + '</p></div>'
                    + (failed ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(failed) + '</span></p>' : '')
                    + '<ol class="ed-partlist is-saving">' + list.map((c, k) => '<li class="is-' + (done[k] ? 'done' : 'wait') + '">' + ic(done[k] ? 'circle-check' : 'film') + '<b>' + esc(done[k] ? done[k].name : (k + 1) + ' · ' + c.title) + '</b><small>' + Studio.time(lens[k]) + (done[k] ? ' · ' + Studio.bytes(done[k].file.size) : ' · not saved') + '</small></li>').join('') + '</ol>'
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-a="list">' + ic('chevron-left') + 'Back to the clips</button>' + (whole ? '' : '<button type="button" class="ed-btn" data-a="save">' + ic('repeat') + (count ? 'Save the rest' : 'Try again') + '</button>') + '<span class="sp"></span>'
                    + (count ? '<button type="button" class="ed-btn" data-close>Done</button><button type="button" class="ed-btn is-main" data-a="post" autofocus title="Each clip with its caption: where it goes and when">' + ic('send') + 'Post them one by one</button>' : '<button type="button" class="ed-btn is-main" data-close autofocus>Done</button>') + '</div>'
                    + (count ? '<p class="ed-hint">' + ic('calendar-clock') + '<span>Post or schedule each clip on YouTube or Facebook' + (C.axis ? ', or schedule it in DS AXIS' : '') + ', with its title and caption. Each one scheduled shows in your ' + (C.routes.posts ? '<a href="' + esc(C.routes.posts) + '" target="_blank" rel="noopener">post calendar</a>' : 'post calendar') + '.</span></p>' : '');
            };

            // ---- 6 captions: the AI writes them again in the style chosen, from what it understood of each clip

            const style = Object.assign({}, STYLE_DEFAULTS, stored(STYLE_KEY));
            for (const [k, , choices] of STYLE) if (!choices.some(([v]) => v === style[k])) style[k] = STYLE_DEFAULTS[k];
            if (!LANGS.some(([v]) => v === style.language)) style.language = '';
            style.extra = String(style.extra || '').slice(0, 300);
            const keepStyle = () => {
                try {
                    localStorage.setItem(STYLE_KEY, JSON.stringify(style));
                } catch (e) { /* asked again next time */ }
            };
            /** Friendly · As me · Get it watched · Medium · A few emojis · A few hashtags */
            const styleName = () => STYLE.map(([k, , choices]) => (choices.find(([v]) => v === style[k]) || choices[0])[1]).join(' · ') + (style.language ? ' · ' + (LANGS.find(([v]) => v === style.language) || ['', ''])[1] : '');
            /** The clip's caption and hashtags, as they go with the post (or as changed for it). */
            const postText = (c) => (c.post !== undefined ? c.post : [c.caption, c.tags].filter(Boolean).join('\n\n'));
            /** The captions of these clips, CAPTIONS_AT_ONCE at a time, in the style chosen. Resolves with how many were written. */
            const writeCaptions = async (list, signal, onProgress) => {
                let written = 0;
                for (let i = 0; i < list.length; i += CAPTIONS_AT_ONCE) {
                    if (signal.aborted) throw new X.Stop('Stopped');
                    const some = list.slice(i, i + CAPTIONS_AT_ONCE);
                    const got = await ask({
                        step: 'captions', platform: o.kind, style,
                        clips: some.map((c) => ({ id: c.id, title: (c.title || 'Clip').slice(0, 200), why: (c.why || '').slice(0, 400), says: saysOf(lines || [], c.start, c.end, 3000), caption: (c.caption || '').slice(0, 2200) })),
                    }, signal, 1);
                    if (got && got.ai) C.aiClips = got.ai;
                    for (const x of (got && got.captions) || []) {
                        const c = some.find((y) => y.id === x.id);
                        if (!c) continue;
                        c.caption = x.caption || '';
                        c.tags = (x.hashtags || []).join(' ');
                        delete c.post;
                        written++;
                    }
                    if (onProgress) onProgress(Math.min(list.length, i + some.length), list.length);
                }
                return written;
            };
            /** How the captions are written: the choices, then Write. Resolves true to write them. */
            const captionWindow = (list) => ui.dialog('<div id="edCapBox"></div>', (d2, close2) => {
                const cb = d2.querySelector('#edCapBox');
                const draw = () => {
                    const cf = conf(), need = captionCredits(list.length, cf.perCaptions);
                    cb.innerHTML = '<h2>' + ic('sparkles') + ' Write the captions</h2><p>For ' + (list.length === 1 ? 'this clip' : 'the ' + list.length + ' clips') + ' on ' + esc(P.PLATFORMS[o.kind].label) + '. The AI writes each from what it understood of it: what is said and why it works. You can change every word after.</p>'
                        + STYLE.map(([k, head, choices]) => '<h3>' + head + '</h3>' + seg('st-' + k, choices, style[k])).join('')
                        + '<h3>Written in</h3>' + seg('st-language', LANGS.map(([v, l]) => [v, v ? l : 'As spoken']), style.language)
                        + '<h3>Anything else (optional)</h3><input class="ed-in" data-extra maxlength="300" value="' + esc(style.extra) + '" placeholder="Such as: say the show’s name, or end with “Link in bio”" aria-label="Anything else the captions should do">'
                        + '<div class="ed-aiuse">' + ic('sparkles') + '<span>' + costLine(cf, need, 'Writing them', ' (1 for every ' + (cf.perCaptions || 5) + ' clips)') + '</span></div>'
                        + (short(cf, need) ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>Not enough AI credits for these captions.</span></p>' : '')
                        + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-go' + (short(cf, need) ? ' disabled' : '') + '>' + ic('sparkles') + '<span>Write ' + (list.length === 1 ? 'the caption' : list.length + ' captions') + '</span></button></div>';
                };
                draw();
                d2.classList.add('is-captions');
                d2.addEventListener('click', (e) => {
                    const g = e.target.closest('[data-g] [data-v]');
                    if (g) {
                        style[g.closest('[data-g]').getAttribute('data-g').slice(3)] = g.getAttribute('data-v');
                        keepStyle();
                        g.parentNode.querySelectorAll('[data-v]').forEach((b) => b.classList.toggle('is-on', b === g));
                        return;
                    }
                    if (e.target.closest('[data-go]')) close2(true);
                });
                d2.addEventListener('input', (e) => {
                    if (!e.target.hasAttribute('data-extra')) return;
                    style.extra = e.target.value.slice(0, 300);
                    keepStyle();
                });
            });
            /** The captions written for these clips, the button saying how far it is; then put where they show. */
            const runCaptions = async (list, button, after) => {
                if (busy) return;
                if (conf().mode === 'local' && !localReady()) return ui.toast('error', 'First choose the AI on your computer and its model in Settings › AI.');
                const label = button && button.querySelector('span'), was = label ? label.textContent : '';
                const signal = (stopper = newStopper());
                busy = true;
                if (button) {
                    button.disabled = true;
                    if (label) label.textContent = 'Writing…';
                }
                try {
                    const written = await writeCaptions(list, signal, (n, of) => label && of > 1 && (label.textContent = 'Writing ' + n + ' of ' + of + '…'));
                    if (after) after();
                    ui.toast(written ? 'success' : 'info', written ? (written === 1 ? 'The caption is written.' : written + ' captions are written.') + ' Check them, and change any word you like.' : 'The AI wrote no captions this time. Try again.');
                } catch (e) {
                    if (!(e instanceof X.Stop) && !signal.aborted) ui.toast('error', e.message || 'The captions could not be written.');
                } finally {
                    busy = false;
                    if (button && button.isConnected) {
                        button.disabled = false;
                        if (label) label.textContent = was;
                    }
                }
            };
            /** The clips' captions and hashtags shown again in the list. */
            const showCaptions = (list) => list.forEach((c) => {
                const k = clips.indexOf(c), t = q('[data-caption="' + k + '"]'), h = q('[data-tags="' + k + '"]');
                if (t) t.value = c.caption || '';
                if (h) h.value = c.tags || '';
            });

            // ---- 7 posting: one saved clip after another, with its title and caption, where it goes and when

            let postAt = 0, postUrl = null, nextAt = null; // nextAt: the next clip's "Later", a day after the last one scheduled
            const wentTo = new Map(); // clip → where it went: ['YouTube · Sat, Jan 3, 9:00 AM']
            const PLACES = { youtube: 'YouTube', facebook: 'Facebook', axis: 'DS AXIS' };
            // datetime-local in Philippine time, a day on; and said as a person would
            const dayAfter = (at) => new Date(Date.parse(at.slice(0, 16) + ':00Z') + 864e5).toISOString().slice(0, 16);
            const whenName = (at) => (at ? new Date(Date.parse(at.slice(0, 16) + ':00Z')).toLocaleString('en-PH', { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : 'now');
            const readyToPost = () => saved.list.map((c, k) => (done[k] ? k : -1)).filter((k) => k >= 0);
            const postView = (pos) => {
                stopPlay();
                cancelAnimationFrame(raf);
                const ready = readyToPost();
                if (!ready.length) return savedView();
                postAt = pos = clamp(pos, 0, ready.length - 1);
                const k = ready[pos], c = saved.list[k], got = done[k], z = out(), last = pos === ready.length - 1;
                const next = ui.sendOn(got, {
                    title: () => c.title, text: () => postText(c), at: () => nextAt, shrink: false,
                    busy: (on) => (busy = on),
                    sent: (where, at) => {
                        if (at) nextAt = dayAfter(at);
                        wentTo.set(c, (wentTo.get(c) || []).concat(PLACES[where] + ' · ' + (at ? whenName(at) : 'now')));
                        const ul = q('#edWent');
                        if (ul) ul.outerHTML = went(c);
                    },
                });
                const went = (x) => '<ul class="ed-went" id="edWent">' + (wentTo.get(x) || []).map((w) => '<li>' + ic('circle-check') + esc(w) + '</li>').join('') + '</ul>';
                const col = z.h > z.w * 1.2 ? '240px' : z.h >= z.w * 0.9 ? '300px' : 'minmax(0, 1fr)';
                box.innerHTML = '<h2>' + ic('send') + ' Post clip ' + (pos + 1) + ' of ' + ready.length + '</h2>'
                    + '<p>Check its title and caption, then choose where it goes and when. ' + (nextAt ? 'It starts a day after the last one you scheduled. ' : '') + 'Each one scheduled shows in your post calendar.</p>'
                    + '<div class="ed-postview" style="grid-template-columns:' + col + ' minmax(0, 1fr)"><div class="ed-postpic" style="aspect-ratio:' + z.w + ' / ' + z.h + '"><video controls playsinline preload="auto"></video></div><div class="ed-postside">'
                    + '<label class="ed-row">Title<input class="ed-in" data-ptitle maxlength="100" value="' + esc(c.title || '') + '"></label>'
                    + '<div class="ed-row is-tall"><span class="ed-ptop"><label for="edPostText">Caption</label><button type="button" class="ed-btn is-small" data-a="post-recap" title="Write it again with AI, in your caption style">' + ic('sparkles') + '<span>Write it again</span></button></span>'
                    + '<textarea id="edPostText" data-ptext rows="5" maxlength="2200">' + esc(postText(c)) + '</textarea></div>'
                    + went(c) + next.forms + next.buttons + '</div></div>'
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-a="post-prev"' + (pos ? '' : ' disabled') + '>' + ic('chevron-left') + 'Previous</button>'
                    + (C.routes.posts ? '<a class="ed-btn" href="' + esc(C.routes.posts) + '" target="_blank" rel="noopener">' + ic('calendar-clock') + 'Post calendar</a>' : '')
                    + '<span class="sp"></span><button type="button" class="ed-btn" data-a="saved">The saved clips</button><button type="button" class="ed-btn is-main" data-a="' + (last ? 'saved' : 'post-next') + '">' + (last ? ic('check') + 'Done' : 'Next clip' + ic('chevron-right')) + '</button></div>';
                if (postUrl) URL.revokeObjectURL(postUrl);
                postUrl = URL.createObjectURL(got.file);
                q('.ed-postpic video').src = postUrl;
                next.wire(box);
            };

            // ---- what is clicked and typed

            d.addEventListener('click', async (e) => {
                const g = e.target.closest('[data-g] [data-v]'), a = e.target.closest('[data-a]');
                const pl = e.target.closest('[data-play]'), pk = e.target.closest('[data-pick]'), nu = e.target.closest('[data-n]'), cp = e.target.closest('[data-copy]'), rc = e.target.closest('[data-recap]');
                if (pl) {
                    const k = Number(pl.getAttribute('data-play'));
                    return view.k === k ? stopPlay() : playClip(k);
                }
                if (pk) return choose(Number(pk.getAttribute('data-pick')));
                if (nu) {
                    const [k, end, dir] = nu.getAttribute('data-n').split(':');
                    return nudge(Number(k), end === 'b', Number(dir));
                }
                if (cp) {
                    const c = clips[Number(cp.getAttribute('data-copy'))];
                    try {
                        await navigator.clipboard.writeText(c.title + (postText(c) ? '\n\n' + postText(c) : ''));
                        ui.toast('success', 'The title, caption and hashtags are copied.');
                    } catch (err) {
                        ui.toast('error', 'The browser did not let LemonJuice copy it.');
                    }
                    return;
                }
                if (rc) {
                    const c = clips[Number(rc.getAttribute('data-recap'))];
                    return runCaptions([c], rc, () => showCaptions([c]));
                }
                if (g) {
                    const k = g.closest('[data-g]').getAttribute('data-g'), v = g.getAttribute('data-v');
                    if (k === 'kind') o.kind = v;
                    if (k === 'len') o.len = Number(v);
                    if (k === 'count') o.count = Number(v);
                    if (k === 'lang') o.lang = v;
                    if (k === 'shape') o.shape = v;
                    if (k === 'fill') o.fill = v;
                    if (k === 'quality') {
                        o.quality = v;
                        keepPrefs();
                        box.querySelectorAll('[data-g="quality"] [data-v]').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-v') === v));
                        return;
                    }
                    keepPrefs();
                    return form();
                }
                const k = a && a.getAttribute('data-a');
                if (!k) return;
                if (k === 'find') return find();
                if (k === 'stop' && stopper) {
                    stopper.aborted = true;
                    a.disabled = true;
                    a.textContent = 'Stopping…';
                    return;
                }
                if (k === 'back') {
                    stopPlay();
                    cancelAnimationFrame(raf);
                    return form();
                }
                if (k === 'list') return showClips();
                if (k === 'captions') {
                    const list = kept().length ? kept() : clips;
                    if (busy) return;
                    const go = await captionWindow(list);
                    const name = q('.ed-capbar b');
                    if (name) name.textContent = styleName();
                    if (!go) return;
                    return runCaptions(list, q('[data-a="captions"]'), () => showCaptions(list));
                }
                if (k === 'post' || k === 'post-prev' || k === 'post-next' || k === 'saved') {
                    if (busy) return ui.toast('info', 'Wait until it is sent.');
                    if (k === 'saved') return savedView();
                    return postView(k === 'post' ? 0 : postAt + (k === 'post-next' ? 1 : -1));
                }
                if (k === 'post-recap') {
                    const c = saved.list[readyToPost()[postAt]];
                    return runCaptions([c], a, () => {
                        const t = q('[data-ptext]');
                        if (t) t.value = postText(c);
                    });
                }
                if (k === 'play') return view.k >= 0 ? stopPlay() : playClip(sel);
                if (k === 'save') return save();
                if (k === 'folder') {
                    await P.folder.choose();
                    return showClips();
                }
                if (k === 'bump-intro' || k === 'bump-outro') {
                    const which = k.slice(5);
                    const v = await B.choose(which, which === 'intro' ? pick.intro : pick.outro);
                    if (v === null) return;
                    pick[which] = v || null;
                    if (v && v !== 'same') await B.remember(v);
                    keepPick();
                    return form();
                }
                if (k === 'nobump-intro' || k === 'nobump-outro') {
                    pick[k.slice(7)] = null;
                    keepPick();
                    return form();
                }
            });
            d.addEventListener('input', (e) => {
                const t = e.target;
                if (t.hasAttribute('data-title')) clips[Number(t.getAttribute('data-title'))].title = t.value.slice(0, 80);
                if (t.hasAttribute('data-caption')) {
                    const c = clips[Number(t.getAttribute('data-caption'))];
                    c.caption = t.value.slice(0, 2200);
                    delete c.post;
                }
                if (t.hasAttribute('data-tags')) {
                    const c = clips[Number(t.getAttribute('data-tags'))];
                    c.tags = t.value.slice(0, 400);
                    delete c.post;
                }
                if (t.hasAttribute('data-ptitle')) saved.list[readyToPost()[postAt]].title = t.value.slice(0, 100);
                if (t.hasAttribute('data-ptext')) saved.list[readyToPost()[postAt]].post = t.value.slice(0, 2200);
                if (t.hasAttribute('data-x')) {
                    const k = Number(t.getAttribute('data-x'));
                    clips[k].x = Number(t.value) / 1000;
                    if (sel !== k) choose(k, true);
                    const li = box.querySelector('.ed-aiclip[data-k="' + k + '"]');
                    if (li) drawThumb(li.querySelector('canvas'), clips[k]);
                }
            });
            d.addEventListener('change', (e) => {
                const t = e.target;
                if (t.hasAttribute('data-keep')) {
                    const k = Number(t.getAttribute('data-keep'));
                    clips[k].keep = t.checked;
                    t.closest('.ed-aiclip').classList.toggle('is-off', !t.checked);
                    counted();
                }
            });
            d.addEventListener('close', () => {
                if (stopper) stopper.aborted = true;
                cancelAnimationFrame(raf);
                stopPlay();
                for (const s of stills) URL.revokeObjectURL(s.url);
                if (postUrl) URL.revokeObjectURL(postUrl);
                if (busy) stopListener();
                busy = false;
            });
            form();
        }, { wide: true, stay: () => busy });
    };
})();
