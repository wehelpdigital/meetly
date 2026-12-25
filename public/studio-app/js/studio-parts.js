/*
 * Meetly video editor: Auto cut (Studio.Parts), the timeline bar's "Auto cut",
 * or "In parts" in the Save video window.
 *
 * The finished video is cut into parts at pauses, each short enough for where
 * it goes: YouTube Shorts, Instagram or Facebook Reels, TikTok, or a length of
 * the person's own. A bumper (a short video from the edit's files or from the
 * computer) can play before and after every part, and its length counts in the
 * limit. Then the parts are saved one after another, each as an MP4 of its
 * own, into a folder on the computer (Chrome and Edge; other browsers download
 * each one). The edit itself is not changed, and nothing is uploaded.
 *
 *   PLATFORMS          the lengths to choose from (their limits, December 2026)
 *   listen(p, length)  where people talk in the edit, and its pauses
 *   plan(o)            where the cuts go: at pauses, as even as possible, never over the limit
 *   open()             the window: choose, look the parts over (drag a cut, hear it), save
 *
 * The edit keeps its bumpers (project.parts = { intro: media id | null, outro: media id | 'same' | null });
 * this browser remembers the last ones (Store kv 'bumpers'), to offer them in other edits.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, Store, Export: X, esc } = Studio;
    const { st, ui, C, ic } = E;
    const clamp = Studio.clamp;
    const P = Studio.Parts = {};
    const KEY = 'meetly.editor.parts';
    const canFolder = typeof window.showDirectoryPicker === 'function' && window.isSecureContext;
    const STEP = 0.05; // s: one spot of the talk map
    const MARGIN = 1; // s kept free under a platform's limit
    const LONGEST_BUMPER = 120; // s: longer videos are not offered as bumpers
    const REMEMBER = 6; // bumpers remembered for other edits

    P.STEP = STEP;
    P.PLATFORMS = {
        own: { label: 'Your own length', icon: 'scissors-line-dashed', hint: 'Each part is at most this long, with its bumpers.' },
        shorts: { label: 'YouTube Shorts', icon: 'youtube', most: 180, tall: true, hint: 'YouTube makes it a Short when it is 3 minutes at most and tall or square.' },
        instagram: { label: 'Instagram Reels', icon: 'instagram', most: 180, tall: true, hint: 'Instagram takes longer reels too, but shows those over 3 minutes to fewer new people.' },
        facebook: { label: 'Facebook Reels', icon: 'facebook', most: 90, tall: true, hint: 'Facebook’s own app takes longer reels, but 90 seconds is what every app and posting tool can send as a reel.' },
        tiktok: { label: 'TikTok', icon: 'smartphone', most: 600, tall: true, hint: 'Most accounts can post 10 minutes. If the TikTok app offers yours less, choose Your own length.' },
    };
    /** Your own length: at most this many seconds. */
    P.OWN = [15, 30, 45, 60, 90, 120, 150, 180, 240, 300, 420, 600, 900, 1200, 1800];

    // ------------------------------------------------------------------
    // Where people talk
    // ------------------------------------------------------------------

    /** Is this someone talking (a video's own sound, a recorded voice, a detached sound), not music? */
    const speaking = (item, track) => {
        const m = M.items.get(item.mediaId);
        if (!m || !m.hasAudio || m.missing || item.muted || track.muted || Number(item.volume === undefined ? 1 : item.volume) <= 0) return false;
        if (item.type === 'video') return !track.hidden;
        return item.type === 'audio' && (item.role === 'voice' || !!item.from);
    };

    /**
     * Where people talk in the edit, a STEP at a time: { ready, progress, failed, any, n,
     * loud (1 where someone talks), level (how loud, 0..255, for the picture), pauses }.
     * pauses: [{ a, b, at (where a cut goes: its middle), q (0..1, how good a place: longer is better) }],
     * in order; where two main clips meet in quiet counts too, and with no talking at all they are the places.
     */
    P.listen = function (project, length) {
        const list = [];
        for (const track of project.tracks) for (const item of track.items) if (speaking(item, track)) list.push(item);
        const n = Math.max(1, Math.ceil(length / STEP));
        const out = { ready: true, progress: 1, failed: false, any: false, n, loud: new Uint8Array(n), level: new Uint8Array(n), pauses: [] };
        let got = 0;
        for (const item of list) {
            const p = M.peaks(item.mediaId);
            if (!p) continue;
            if (!p.done) {
                out.ready = false;
                got += p.progress || 0;
            } else got += 1;
        }
        if (!out.ready) {
            out.progress = list.length ? got / list.length : 1;
            return out;
        }
        const raw = new Uint8Array(n);
        for (const item of list) {
            const p = M.peaks(item.mediaId);
            if (!p || p.failed) {
                out.failed = true;
                continue;
            }
            const f0 = Math.max(0, Math.floor(item.in / M.BUCKET)), f1 = Math.min(p.data.length, Math.ceil(item.out / M.BUCKET));
            if (f1 - f0 < 5) continue;
            out.any = true;
            // what counts as quiet in this file (as Cut silences has it): a noisy room still has pauses
            const count = new Uint32Array(256);
            for (let i = f0; i < f1; i++) count[p.data[i]]++;
            const share = (s) => {
                let k = (f1 - f0) * s;
                for (let v = 0; v < 256; v++) if ((k -= count[v]) <= 0) return v;
                return 255;
            };
            const low = share(0.08), high = Math.max(low + 8, share(0.92)), limit = low + (high - low) * 0.2;
            const speed = item.speed || 1, vol = item.volume === undefined ? 1 : Number(item.volume);
            const i0 = Math.max(0, Math.floor(item.start / STEP)), i1 = Math.min(n, Math.ceil(R.end(item) / STEP));
            for (let i = i0; i < i1; i++) {
                const s0 = item.in + (i * STEP - item.start) * speed;
                const a = clamp(Math.floor(s0 / M.BUCKET), f0, f1 - 1), b = clamp(Math.ceil((s0 + STEP * speed) / M.BUCKET), a + 1, f1);
                let top = 0;
                for (let j = a; j < b; j++) if (p.data[j] > top) top = p.data[j];
                if (top > limit) raw[i] = 1;
                out.level[i] = Math.max(out.level[i], Math.min(255, Math.round(top * vol)));
            }
        }
        // a click of one spot does not end a pause
        for (let i = 0; i < n; i++) out.loud[i] = raw[i] && (raw[i - 1] || raw[i + 1]) ? 1 : 0;
        let a = -1;
        for (let i = 0; i <= n; i++) {
            if (i < n && !out.loud[i]) {
                if (a < 0) a = i;
                continue;
            }
            if (a >= 0) {
                const len = (i - a) * STEP;
                if (out.any && len >= 0.2 && a > 0 && i < n) out.pauses.push({ a: a * STEP, b: i * STEP, at: ((a + i) / 2) * STEP, q: clamp((len - 0.15) / 0.85, 0.05, 1) });
                a = -1;
            }
        }
        // where two main clips meet (after Cut silences, the pauses are short)
        const main = project.tracks.find((t) => t.type === 'main');
        const joins = [];
        for (const item of main ? main.items.slice(0, -1) : []) {
            const t = R.end(item), i = Math.round(t / STEP);
            if (t < 1 || t > length - 1 || out.pauses.some((p) => t >= p.a - 0.05 && t <= p.b + 0.05)) continue;
            if (!out.loud[i - 2] && !out.loud[i - 1] && !out.loud[i] && !out.loud[i + 1]) joins.push({ a: t, b: t, at: t, q: out.any ? 0.6 : 0.5 });
        }
        if (joins.length) out.pauses = out.pauses.concat(joins).sort((x, y) => x.at - y.at);
        return out;
    };

    /** Is someone talking at t? */
    const talkingAt = (talk, t) => {
        const i = Math.floor(t / STEP);
        return !!(talk.loud[i] || talk.loud[i - 1]);
    };

    /**
     * Where the cuts go. o: { length (the edit's), most (s of the edit one part may hold), even (as even as
     * possible, else each as long as allowed), count (that many parts, when it can be), talk (listen()) }.
     * Returns { cuts: [t], rough: [someone may be talking there] }, or null when no part can be short enough.
     */
    P.plan = function (o) {
        const L = o.length, most = o.most, talk = o.talk;
        if (!(most > 0) || !(L > 0)) return null;
        const least = Math.min(5, most / 4);
        const fewest = Math.max(1, Math.ceil(L / most - 1e-9));
        const tol = Math.max(3, most * 0.08);
        // with no pause in reach: the nearest quiet moment
        const quietNear = (target, lo, hi) => {
            const c = Math.round(target / STEP);
            for (let d = 0; d * STEP <= Math.max(target - lo, hi - target); d++) {
                for (const i of [c - d, c + d]) {
                    const t = i * STEP;
                    if (t >= lo && t <= hi && !talk.loud[i] && !talk.loud[i - 1]) return t;
                }
            }
            return target;
        };
        // the best pause between lo and hi, near target (none: null)
        const pauseNear = (target, lo, hi, below) => {
            let best = null, score = -Infinity;
            for (const p of talk.pauses) {
                if (p.at < lo || p.at > hi) continue;
                const s = p.q - (below ? target - p.at : Math.abs(p.at - target)) / tol;
                if (s > score) {
                    score = s;
                    best = p;
                }
            }
            return best;
        };
        const tryCount = (count) => {
            const cuts = [], rough = [];
            let prev = 0;
            for (let k = 1; k < count; k++) {
                const left = count - k;
                const lo = Math.max(prev + least, L - left * most), hi = Math.min(prev + most, L - left * least);
                if (lo > hi + 1e-6) return null;
                const target = prev + (L - prev) / (left + 1);
                const best = pauseNear(target, lo, hi, false);
                const at = best ? best.at : quietNear(clamp(target, lo, hi), lo, hi);
                cuts.push(at);
                rough.push(!best && talkingAt(talk, at));
                prev = at;
            }
            return L - prev > most + 1e-6 ? null : { cuts, rough };
        };
        const roughs = (x) => x.rough.filter(Boolean).length;
        if (!o.even) {
            // each as long as it can be: the last good pause before the limit, again and again
            const cuts = [], rough = [];
            let prev = 0;
            while (L - prev > most + 1e-6 && cuts.length < 999) {
                const hi = Math.min(prev + most, L - least), lo = Math.min(hi, prev + Math.max(least, most * 0.6));
                const best = pauseNear(hi, lo, hi, true);
                const at = best ? best.at : quietNear(hi, lo, hi);
                cuts.push(at);
                rough.push(!best && talkingAt(talk, at));
                prev = at;
            }
            return { cuts, rough };
        }
        if (o.count) {
            const asked = tryCount(clamp(o.count, fewest, P.mostParts(L, most)));
            if (asked) return asked;
        }
        // the fewest parts that fit; a few more when that puts every cut in a pause
        let out = null;
        const top = Math.min(P.mostParts(L, most), fewest + Math.max(3, Math.ceil(fewest * 0.1)));
        for (let count = fewest; count <= top; count++) {
            const x = tryCount(count);
            if (!x) continue;
            if (!out || roughs(x) < roughs(out)) out = x;
            if (!roughs(out)) break;
        }
        return out;
    };
    P.fewestParts = (L, most) => Math.max(1, Math.ceil(L / most - 1e-9));
    P.mostParts = (L, most) => Math.max(P.fewestParts(L, most), Math.min(99, Math.floor(L / Math.max(3, Math.min(5, most / 4)))));

    // ------------------------------------------------------------------
    // Bumpers
    // ------------------------------------------------------------------

    const lengthOf = (m) => (m ? Number(m.pictureEnd || m.duration) || 0 : 0);
    const usable = (m) => !!m && m.kind === 'video' && !m.missing && lengthOf(m) > 0.3;

    /** A bumper as an edit of its own, in the shape and frame rate of the edit (blurred edges when its shape differs). */
    function bumperEdit(m, project) {
        const fits = m.width && m.height && Math.abs(m.width / m.height - project.width / project.height) <= 0.02;
        return {
            version: 1, width: project.width, height: project.height, fps: project.fps, background: '#000000', masterVolume: 1, markers: [], themeId: project.themeId, link: true,
            tracks: [{ id: 't_main', type: 'main', name: 'Main video', items: [{ id: 'bump_' + m.id, type: 'video', mediaId: m.id, start: 0, in: 0, out: lengthOf(m), speed: 1, volume: 1, fit: fits ? 'cover' : 'blur', zoom: 1, panX: 0.5, panY: 0.5 }] }],
        };
    }

    async function remembered() {
        const ids = (await Store.get('kv', 'bumpers').catch(() => null)) || [];
        return Array.isArray(ids) ? ids : [];
    }
    async function remember(id) {
        const ids = (await remembered()).filter((x) => x !== id);
        await Store.put('kv', 'bumpers', [id].concat(ids).slice(0, REMEMBER)).catch(() => null);
    }

    /** A bumper the browser remembers from another edit, into this one. Resolves with its media, or null. */
    async function bringBack(id) {
        await M.load([id]);
        let m = M.items.get(id);
        if (m && m.missing === 'permission') {
            await M.allow();
            m = M.items.get(id);
        }
        if (!usable(m)) {
            if (m && m.name && m.name !== 'A missing file') ui.toast('error', '“' + m.name + '” is not where it was. Choose it from your computer again.');
            return null;
        }
        ui.media();
        E.dirty();
        return m;
    }

    /** A video from the computer, into the edit's files. Resolves with its media, or null. */
    async function fromComputer(say) {
        const list = await M.pick('video', false);
        if (!list.length) return null;
        const { file, handle } = list[0];
        if (say) say.innerHTML = ic('loader-circle', 'spin') + ' Opening ' + esc(file.name) + '…';
        try {
            const m = await M.add(file, handle);
            if (m.kind !== 'video') throw new Error('“' + file.name + '” is not a video.');
            ui.media();
            E.dirty();
            return m;
        } catch (e) {
            ui.toast('error', e.message);
            return null;
        } finally {
            if (say) say.innerHTML = '';
        }
    }

    /** A choice in the window of bumpers: a video (m), or no video with a label of its own. */
    const tile = (m, value, on, own) => '<button type="button" class="ed-bumptile' + (on ? ' is-on' : '') + '" data-bump="' + esc(value) + '"><i class="pic"' + (m && m.thumb ? ' style="background-image:url(&quot;' + esc(m.thumb) + '&quot;)"' : '') + '>' + (m && m.thumb ? '' : ic(m ? 'film' : own.icon)) + '</i>'
        + '<b>' + esc(m ? m.name : own.label) + '</b><small>' + esc(m ? Studio.time(lengthOf(m)) : own.note) + '</small></button>';

    /** The window of bumpers to choose from. Resolves with a media id, 'same', '' (none), or null (closed). */
    async function chooseBumper(which, now) {
        const old = [];
        for (const id of await remembered()) {
            if (M.items.has(id)) continue;
            const row = await Store.get('media', id).catch(() => null);
            if (row && row.kind === 'video' && lengthOf(row) <= LONGEST_BUMPER) old.push(row);
        }
        const own = Array.from(M.items.values()).filter((m) => usable(m) && lengthOf(m) <= LONGEST_BUMPER).sort((a, b) => lengthOf(a) - lengthOf(b));
        const end = which === 'outro';
        return ui.dialog('<h2>' + (end ? 'The bumper after each part' : 'The bumper before each part') + '</h2><p>A short video, like your logo or an intro. Its length counts in each part’s limit.</p>'
            + '<div class="ed-bumps-pick">' + (end ? tile(null, 'same', now === 'same', { icon: 'repeat', label: 'Same as before', note: 'The one before each part' }) : '') + tile(null, '', !now, { icon: 'x', label: 'None', note: 'No bumper' })
            + own.map((m) => tile(m, m.id, now === m.id)).join('') + '</div>'
            + (old.length ? '<h3>Used in other edits</h3><div class="ed-bumps-pick">' + old.map((m) => tile(m, 'old:' + m.id, false)).join('') + '</div>' : '')
            + (!own.length && !old.length ? '<p class="ed-hint">' + ic('info') + 'No short videos in this edit yet: choose one from your computer.</p>' : '')
            + '<p class="ed-found" data-say role="status" hidden></p>'
            + '<div class="ed-acts"><button type="button" class="ed-btn" data-file>' + ic('upload') + 'A video from your computer…</button><span class="sp"></span><button type="button" class="ed-btn" data-close>Cancel</button></div>', (d, close) => {
            const say = d.querySelector('[data-say]');
            d.addEventListener('click', async (e) => {
                const b = e.target.closest('[data-bump]');
                if (b) {
                    const v = b.getAttribute('data-bump');
                    if (!v.startsWith('old:')) return close(v);
                    say.hidden = false;
                    say.innerHTML = ic('loader-circle', 'spin') + ' Opening it…';
                    const m = await bringBack(v.slice(4));
                    say.hidden = true;
                    if (m) close(m.id);
                    return;
                }
                if (e.target.closest('[data-file]')) {
                    say.hidden = false;
                    const m = await fromComputer(say);
                    say.hidden = true;
                    if (m) close(m.id);
                }
            });
        }, { wide: true });
    }

    // ------------------------------------------------------------------
    // The window
    // ------------------------------------------------------------------

    function prefs() {
        try {
            return JSON.parse(localStorage.getItem(KEY)) || {};
        } catch (e) {
            return {};
        }
    }

    let folder; // the folder's handle; null: Downloads
    async function savedFolder() {
        if (folder === undefined) folder = canFolder ? (await Store.get('kv', 'partsFolder').catch(() => null)) || (await ui.folderNow()) || null : null;
        return folder;
    }
    async function chooseFolder() {
        try {
            const dir = await window.showDirectoryPicker(Object.assign({ id: 'meetly-parts', mode: 'readwrite' }, folder ? { startIn: folder } : { startIn: 'videos' }));
            folder = dir;
            await Store.put('kv', 'partsFolder', dir).catch(() => null);
        } catch (e) {
            if (e.name !== 'AbortError') ui.toast('error', 'This folder can’t be used: ' + e.message);
        }
        return folder;
    }

    let busy = false;
    P.busy = () => busy;

    P.open = async function () {
        if (E.voice && (E.voice.state === 'counting' || E.voice.state === 'recording' || E.voice.state === 'saving')) return ui.toast('info', 'First stop recording your voice.');
        E.pause();
        E.commit();
        if (!(E.length() > 0)) return ui.toast('info', 'Open a video first.');
        const gone = Array.from(M.items.values()).filter((m) => m.missing && E.usedMedia().has(m.id));
        if (gone.length) return ui.toast('error', 'First find the missing file “' + gone[0].name + '” (Media, on the left).');
        const no = X.missing();
        if (no) return ui.dialog('<h2>Not in this browser</h2><p>' + esc(no) + '</p><div class="ed-acts"><button type="button" class="ed-btn is-main" data-close>OK</button></div>');
        await savedFolder();

        const was = prefs();
        let quality = was.quality;
        try {
            quality = quality || JSON.parse(localStorage.getItem('meetly.editor.save') || '{}').quality;
        } catch (e) { /* the default */ }
        const o = {
            kind: P.PLATFORMS[was.kind] ? was.kind : 'own', own: P.OWN.includes(was.own) ? was.own : 180, even: was.even !== false, count: 0,
            size: 0, quality: X.QUALITY[quality] ? quality : 'good', name: ui.fileName(),
        };
        // the edit's bumpers; after an undo took them away, the last ones chosen when they are among its files
        const last = (await Store.get('kv', 'bumperPick').catch(() => null)) || null;
        const pick = Object.assign({ intro: null, outro: 'same' }, st.p.parts || (last && M.items.has(last.intro) ? last : {}));
        const L = () => E.length();
        let talk = null, plan = null, hand = false, timer = null, stopper = null, peek = null;

        const intro = () => (usable(M.items.get(pick.intro)) ? M.items.get(pick.intro) : null);
        const outro = () => (pick.outro === 'same' ? intro() : usable(M.items.get(pick.outro)) ? M.items.get(pick.outro) : null);
        const limit = () => (o.kind === 'own' ? o.own : P.PLATFORMS[o.kind].most);
        const bumpers = () => lengthOf(intro()) + lengthOf(outro());
        /** Seconds of the edit one part has room for. */
        const room = () => limit() - bumpers() - (o.kind === 'own' ? 0 : MARGIN);
        const bounds = () => (plan ? [0].concat(plan.cuts, [L()]) : [0, L()]);

        const replan = () => {
            hand = false;
            // the edit does not change while the window is open: once heard, it is heard
            if (!talk || !talk.ready) talk = P.listen(st.p, L());
            plan = talk.ready ? P.plan({ length: L(), most: room(), even: o.even, count: o.count, talk }) : null;
        };
        const keepPrefs = () => {
            try {
                localStorage.setItem(KEY, JSON.stringify({ kind: o.kind, own: o.own, even: o.even, quality: o.quality }));
            } catch (e) { /* asked again next time */ }
        };
        const keepPick = () => {
            st.p.parts = { intro: pick.intro || null, outro: pick.outro === 'same' ? 'same' : pick.outro || null };
            Store.put('kv', 'bumperPick', st.p.parts).catch(() => null);
            E.dirty();
        };

        await ui.dialog('<div id="edPartsBox"></div>', (d, close) => {
            d.classList.add('is-parts');
            const box = d.querySelector('#edPartsBox');
            const q = (sel) => box.querySelector(sel);

            const bumpCard = (which) => {
                const m = which === 'intro' ? intro() : outro(), same = which === 'outro' && pick.outro === 'same';
                const note = which === 'outro' && same ? (m ? 'Same as before · ' + Studio.time(lengthOf(m)) : 'Same as before: none') : m ? Studio.time(lengthOf(m)) : 'None';
                return '<div class="ed-bump"><button type="button" class="ed-bumpcard" data-a="bump-' + which + '"><i class="pic"' + (m && m.thumb ? ' style="background-image:url(&quot;' + esc(m.thumb) + '&quot;)"' : '') + '>' + (m && m.thumb ? '' : ic(m ? 'film' : 'plus')) + '</i>'
                    + '<span><b>' + (which === 'intro' ? 'Before each part' : 'After each part') + '</b><small>' + esc(m && !same ? m.name + ' · ' : '') + esc(note) + '</small></span></button>'
                    + (m && !same ? '<button type="button" class="ed-t" data-a="nobump-' + which + '" title="No bumper ' + (which === 'intro' ? 'before' : 'after') + ' each part" aria-label="No bumper ' + (which === 'intro' ? 'before' : 'after') + ' each part">' + ic('x') + '</button>' : '') + '</div>';
            };

            const form = () => {
                const plat = P.PLATFORMS[o.kind], sizes = X.sizes(st.p.width, st.p.height), s = sizes[o.size] || sizes[0];
                const wide = st.p.width > st.p.height * 1.05;
                const count = bounds().length - 1, own = P.OWN.indexOf(o.own);
                box.innerHTML = '<h2>Auto cut and bumpers</h2><p>Cuts the video into parts at pauses, puts your bumper before and after each part, and saves every part as a video of its own.</p>'
                    + '<h3>Where the parts go</h3><div class="ed-seg ed-plats" data-g="kind">' + Object.entries(P.PLATFORMS).map(([k, x]) => '<button type="button" data-v="' + k + '" class="' + (o.kind === k ? 'is-on' : '') + '">' + ic(x.icon) + '<span>' + esc(x.label) + '</span><small>' + (x.most ? 'up to ' + Studio.time(x.most) : 'at most ' + Studio.time(o.own)) + '</small></button>').join('') + '</div>'
                    + (o.kind === 'own' ? '<label class="ed-slide">Each part at most<output>' + Studio.time(o.own) + '</output><input type="range" id="edPartsOwn" min="0" max="' + (P.OWN.length - 1) + '" step="1" value="' + own + '"></label>' : '')
                    + '<p class="ed-hint">' + ic('info') + esc(plat.hint) + '</p>'
                    + (plat.tall && wide ? '<p class="ed-warn">' + ic('smartphone') + '<span>Reels are tall, and this video is wide: on a phone it shows small, with bars. <button type="button" class="ed-btn is-small" data-a="tall">Make the video tall</button></span></p>' : '')
                    + '<h3>Bumpers</h3><div class="ed-bumps">' + bumpCard('intro') + bumpCard('outro') + '</div>'
                    + '<h3>The parts</h3><div class="ed-seg" data-g="even"><button type="button" data-v="1" class="' + (o.even ? 'is-on' : '') + '">Even parts</button><button type="button" data-v="" class="' + (o.even ? '' : 'is-on') + '">Each as long as it can be</button></div>'
                    + '<div class="ed-strip"><canvas id="edPartsStrip" width="1400" height="120" aria-label="The video and where it is cut"></canvas><canvas id="edPartsPeek" class="ed-peek" width="320" height="180" hidden></canvas></div>'
                    + '<div class="ed-found" id="edPartsSay" role="status"></div>'
                    + (o.even && plan && P.mostParts(L(), room()) > P.fewestParts(L(), room()) ? '<div class="ed-partcount"><span>Parts</span><button type="button" class="ed-t" data-a="fewer" title="Fewer, longer parts" aria-label="Fewer parts"' + (count <= P.fewestParts(L(), room()) ? ' disabled' : '') + '>' + ic('minus') + '</button><b>' + count + '</b><button type="button" class="ed-t" data-a="more" title="More, shorter parts" aria-label="More parts"' + (count >= P.mostParts(L(), room()) ? ' disabled' : '') + '>' + ic('plus') + '</button>' + (o.count || hand ? '<button type="button" class="ed-btn is-small" data-a="auto">' + ic('rotate-ccw') + 'As it was found</button>' : '') + '</div>' : '')
                    + '<ol class="ed-partlist" id="edPartsList"></ol>'
                    + '<h3>Saving</h3><label class="ed-row">Name<input class="ed-in" id="edPartsName" maxlength="100" value="' + esc(o.name) + '"></label>'
                    + '<div class="ed-seg" data-g="size">' + sizes.map((z, i) => '<button type="button" data-v="' + i + '" class="' + (o.size === i ? 'is-on' : '') + '">' + X.sizeName(z.w, z.h) + '<small>' + z.w + ' × ' + z.h + '</small></button>').join('') + '</div>'
                    + '<div class="ed-seg" data-g="quality">' + Object.entries(X.QUALITY).map(([k, x]) => '<button type="button" data-v="' + k + '" class="' + (o.quality === k ? 'is-on' : '') + '">' + x.label + '<small>about ' + Studio.bytes(X.bytes(s.w, s.h, st.p.fps, k, Math.min(limit(), L() + bumpers()))) + ' a part</small></button>').join('') + '</div>'
                    + '<div class="ed-where">' + ic('folder') + '<span>' + (canFolder ? (folder ? 'The folder “<b>' + esc(folder.name) + '</b>”' : '<b>Choose the folder</b> the parts go in') : 'Your <b>Downloads</b>, one part after another') + '</span>' + (canFolder ? '<button type="button" class="ed-btn is-small" data-a="folder">' + (folder ? 'Another folder' : 'Choose a folder') + '</button>' : '') + '</div>'
                    + '<p class="ed-hint">Each part is named “' + esc(X.cleanName(o.name)) + ' - Part 1 of ' + count + '” and so on. Your edit stays as it is.' + (canFolder ? '' : ' The browser may ask to allow several downloads.') + '</p>'
                    + (C.watermark ? '<p class="ed-hint">' + ic('info') + '<span>On the ' + esc(C.plan) + ' plan, saved videos carry a small “Made with Meetly” mark.' + (C.routes.upgrade ? ' <a href="' + esc(C.routes.upgrade) + '" target="_blank" rel="noopener">Upgrade to remove it</a>.' : '') + '</span></p>' : '')
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="go" id="edPartsGo">' + ic('download') + '<span>Save the parts</span></button></div>';
                const r = q('#edPartsOwn');
                if (r) {
                    r.oninput = () => {
                        o.own = P.OWN[Number(r.value)];
                        r.parentNode.querySelector('output').textContent = Studio.time(o.own);
                        const own = box.querySelector('[data-g="kind"] [data-v="own"] small');
                        if (own) own.textContent = 'at most ' + Studio.time(o.own);
                        o.count = 0;
                        replan();
                        shown();
                    };
                    r.onchange = () => {
                        keepPrefs();
                        form();
                    };
                }
                q('#edPartsName').oninput = (e) => {
                    o.name = e.target.value;
                };
                wireStrip();
                shown();
                // the strip is as wide as the window once it shows
                requestAnimationFrame(paint);
            };

            /** The plan: the line under the strip, the list of parts and the Save button. */
            const shown = () => {
                clearTimeout(timer);
                const say = q('#edPartsSay'), list = q('#edPartsList'), go = q('#edPartsGo');
                if (!say) return;
                paint();
                if (room() < 5) {
                    say.innerHTML = ic('triangle-alert') + ' The bumpers take ' + Studio.time(bumpers()) + ' of the ' + Studio.time(limit()) + ' a part may last: there is no room left for the video. Choose shorter bumpers or a longer limit.';
                    list.innerHTML = '';
                    go.disabled = true;
                    return;
                }
                if (!talk || !talk.ready) {
                    say.innerHTML = ic('loader-circle', 'spin') + ' Listening for the pauses… ' + Math.round(((talk && talk.progress) || 0) * 100) + '%';
                    list.innerHTML = '';
                    go.disabled = true;
                    timer = setTimeout(() => {
                        replan();
                        if (talk.ready) form();
                        else shown();
                    }, 400);
                    return;
                }
                if (!plan) {
                    say.innerHTML = ic('triangle-alert') + ' These parts can’t be made short enough. Choose a longer limit.';
                    list.innerHTML = '';
                    go.disabled = true;
                    return;
                }
                const b = bounds(), n = b.length - 1, bump = bumpers(), rough = plan.rough.filter(Boolean).length;
                const lens = b.slice(1).map((t, i) => t - b[i] + bump);
                const span = n > 1 ? Studio.time(Math.min(...lens)) + (Math.round(Math.min(...lens)) === Math.round(Math.max(...lens)) ? '' : ' to ' + Studio.time(Math.max(...lens))) : Studio.time(lens[0]);
                say.innerHTML = n === 1 ? '<b>The whole video fits in one part</b> (' + span + (bump ? ' with the bumpers' : '') + ').'
                    : '<b>' + n + ' parts</b> of ' + span + (bump ? ' each, with the bumpers' : ' each') + '. '
                    + (!talk.any ? (talk.failed ? 'The sound of this video could not be read' : 'There is no talking to find pauses in') + ': the parts are cut where the clips meet, or at even times.' : rough ? (rough === 1 ? 'One cut is' : rough + ' cuts are') + ' where someone may be talking (no pause near): hear it, or drag it on the line above.' : 'Every cut is in a pause. Drag a cut on the line above to move it.');
                list.innerHTML = lens.map((len, i) => '<li' + (plan.rough[i] ? ' class="is-rough"' : '') + '><b>Part ' + (i + 1) + '</b><span>' + Studio.time(b[i]) + ' – ' + Studio.time(b[i + 1]) + '</span><small>' + Studio.time(len) + (bump ? ' with the bumpers' : '') + '</small>'
                    + (i < n - 1 ? (plan.rough[i] ? '<em>' + ic('triangle-alert') + 'May cut a word</em>' : '') + '<button type="button" class="ed-btn is-small" data-hear="' + i + '" title="Hear how part ' + (i + 1) + ' ends and part ' + (i + 2) + ' starts">' + ic('play') + 'Hear the cut</button>' : '') + '</li>').join('');
                go.disabled = false;
                go.querySelector('span').textContent = n === 1 ? 'Save it' : 'Save the ' + n + ' parts';
            };

            /** The strip: the sound of the edit, the parts in turn, and the cuts (drag them). */
            const paint = () => {
                const c = q('#edPartsStrip');
                if (!c) return;
                const w = Math.max(200, Math.round(c.clientWidth * (window.devicePixelRatio || 1))), h = Math.round(84 * (window.devicePixelRatio || 1));
                if (c.width !== w || c.height !== h) {
                    c.width = w;
                    c.height = h;
                }
                const g = c.getContext('2d'), len = L(), b = bounds(), k = w / Math.max(0.001, len), top = h * 0.24;
                g.clearRect(0, 0, w, h);
                for (let i = 0; i < b.length - 1; i++) {
                    g.fillStyle = i % 2 ? 'rgba(139,120,255,.16)' : 'rgba(139,120,255,.28)';
                    g.fillRect(b[i] * k, top, (b[i + 1] - b[i]) * k, h - top);
                    g.fillStyle = '#e8eaf6';
                    g.font = '600 ' + Math.round(h * 0.15) + 'px "Plus Jakarta Sans", system-ui, sans-serif';
                    g.textBaseline = 'middle';
                    g.textAlign = 'center';
                    if ((b[i + 1] - b[i]) * k > 30) g.fillText(String(i + 1), ((b[i] + b[i + 1]) / 2) * k, top / 2);
                }
                if (talk && talk.ready) {
                    g.fillStyle = '#7dd3fc';
                    const per = talk.n / w;
                    for (let x = 0; x < w; x++) {
                        let most = 0;
                        for (let i = Math.floor(x * per), e = Math.max(i + 1, Math.floor((x + 1) * per)); i < e && i < talk.n; i++) if (talk.level[i] > most) most = talk.level[i];
                        const bar = Math.max(1, (most / 255) * (h - top) * 0.9);
                        g.fillRect(x, top + (h - top - bar) / 2, 1, bar);
                    }
                }
                if (!plan) return;
                plan.cuts.forEach((t, i) => {
                    const x = Math.round(t * k);
                    g.fillStyle = plan.rough[i] ? '#fbbf24' : '#ffffff';
                    g.fillRect(x - 1, top - 4, 2, h - top + 4);
                    g.beginPath();
                    g.arc(x, top - 4, Math.max(5, h * 0.07), 0, Math.PI * 2);
                    g.fill();
                });
            };

            /** Dragging a cut: it stays between its neighbours and under the limit, and sticks to a pause near it. */
            const wireStrip = () => {
                const c = q('#edPartsStrip');
                if (!c) return;
                const timeAt = (e) => ((e.clientX - c.getBoundingClientRect().left) / c.clientWidth) * L();
                const near = (e) => {
                    if (!plan) return -1;
                    const t = timeAt(e), px = L() / c.clientWidth;
                    let best = -1, d = 10 * px;
                    plan.cuts.forEach((x, i) => {
                        if (Math.abs(x - t) < d) {
                            d = Math.abs(x - t);
                            best = i;
                        }
                    });
                    return best;
                };
                c.onpointermove = (e) => {
                    if (!c.hasPointerCapture(e.pointerId)) c.style.cursor = near(e) >= 0 ? 'ew-resize' : '';
                };
                c.onpointerdown = (e) => {
                    const i = near(e);
                    if (i < 0) return;
                    e.preventDefault();
                    c.setPointerCapture(e.pointerId);
                    const most = room(), px = L() / c.clientWidth;
                    const move = (ev) => {
                        const b = bounds(), prev = b[i], next = b[i + 2];
                        const lo = Math.max(prev + 1, next - most), hi = Math.min(next - 1, prev + most);
                        if (lo > hi) return;
                        let t = clamp(timeAt(ev), lo, hi), stuck = false;
                        let best = 8 * px;
                        for (const p of talk.pauses) {
                            if (p.at >= lo && p.at <= hi && Math.abs(p.at - t) < best) {
                                best = Math.abs(p.at - t);
                                t = p.at;
                                stuck = true;
                            }
                        }
                        plan.cuts[i] = t;
                        plan.rough[i] = !stuck && talkingAt(talk, t);
                        hand = true;
                        shown();
                    };
                    c.onpointermove = move;
                    c.onpointerup = c.onpointercancel = () => {
                        c.onpointerup = c.onpointercancel = null;
                        wireStrip();
                        form();
                    };
                };
            };

            /** Hear a cut: the end of one part, a breath, the start of the next (with the picture small beside it). */
            let heard = 0;
            const hear = async (i) => {
                const t = plan.cuts[i], me = ++heard;
                const pv = q('#edPartsPeek');
                const playTo = (a, b) => new Promise((done) => {
                    E.seek(a);
                    E.play(b);
                    const wait = () => (heard !== me || !st.playing ? done() : setTimeout(wait, 60));
                    setTimeout(wait, 60);
                });
                if (pv) {
                    pv.hidden = false;
                    cancelAnimationFrame(peek);
                    const g = pv.getContext('2d'), src = E.canvas();
                    pv.height = Math.round((pv.width * st.p.height) / st.p.width);
                    const draw = () => {
                        if (heard !== me) return;
                        try {
                            g.drawImage(src, 0, 0, pv.width, pv.height);
                        } catch (e) { /* not drawn yet */ }
                        peek = requestAnimationFrame(draw);
                    };
                    draw();
                }
                await playTo(Math.max(0, t - 3), t);
                if (heard !== me) return;
                await Studio.sleep(500);
                if (heard !== me) return;
                await playTo(t, Math.min(L(), t + 2));
                if (heard !== me) return;
                heard++;
                cancelAnimationFrame(peek);
                if (pv) pv.hidden = true;
            };
            const quiet = () => {
                heard++;
                cancelAnimationFrame(peek);
                E.pause();
            };

            /** Saving every part, one after another. from: the first part to save (the others are there already). */
            const done = [];
            const run = async (from) => {
                quiet();
                o.name = (q('#edPartsName') ? q('#edPartsName').value : o.name).trim() || ui.fileName();
                keepPrefs();
                let target = null;
                if (canFolder) {
                    if (!folder) await chooseFolder();
                    if (!folder) return;
                    if (!(await ui.allowed(folder, 'readwrite'))) return ui.toast('error', 'The browser did not let Meetly write in “' + folder.name + '”. Choose the folder again, or allow it.');
                    target = { dir: folder };
                }
                const first = intro(), last = outro();
                for (const m of [first, last]) if (m && !M.has(m.id)) return ui.toast('error', 'First find the bumper “' + m.name + '” (Media, on the left).');
                const project = JSON.parse(JSON.stringify(st.p)), env = ui.exportEnv();
                const b = bounds(), n = b.length - 1, sizes = X.sizes(project.width, project.height), s = sizes[o.size] || sizes[0];
                const base = X.cleanName(o.name);
                const lens = b.slice(1).map((t, i) => t - b[i] + lengthOf(first) + lengthOf(last));
                const all = lens.reduce((x, y) => x + y, 0);
                const signal = (stopper = { aborted: false });
                busy = E.busy = true;
                E.dropPlayers();
                box.innerHTML = '<h2>Saving the parts</h2><div class="ed-bar"><i></i></div><p id="edPartsPct" role="status">Getting ready…</p><ol class="ed-partlist is-saving" id="edPartsDone"></ol><p class="ed-hint">Keep this tab open. You can work in other windows meanwhile.</p><div class="ed-acts"><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
                const bar = q('.ed-bar i'), pct = q('#edPartsPct'), saved = q('#edPartsDone');
                const row = (k, state, got) => '<li class="is-' + state + '">' + (state === 'done' ? ic('circle-check') : state === 'now' ? ic('loader-circle', 'spin') : ic('film')) + '<b>' + esc(got ? got.name : 'Part ' + (k + 1)) + '</b><small>' + Studio.time(lens[k]) + (got ? ' · ' + Studio.bytes(got.file.size) : '') + '</small></li>';
                const rows = (now) => (saved.innerHTML = lens.map((x, k) => row(k, done[k] ? 'done' : k === now ? 'now' : 'wait', done[k])).join(''));
                let failed = null, stopped = false;
                for (let k = from; k < n; k++) {
                    if (done[k]) continue;
                    rows(k);
                    const before = lens.slice(0, k).reduce((x, y) => x + y, 0);
                    const pieces = [];
                    if (first) pieces.push({ project: bumperEdit(first, project), from: 0, to: lengthOf(first) });
                    pieces.push({ project, from: b[k], to: b[k + 1], soft: n > 1 });
                    if (last) pieces.push({ project: bumperEdit(last, project), from: 0, to: lengthOf(last) });
                    try {
                        const got = await X.video(project, env, {
                            pieces, width: s.w, height: s.h, quality: o.quality, name: X.cleanName(base + (n > 1 ? ' - Part ' + (k + 1) + ' of ' + n : '')), target, signal, mark: !!C.watermark,
                            onProgress(x) {
                                const p = (before + (x.p || 0) * lens[k]) / all, left = x.speed > 0 ? (all - before - (x.p || 0) * lens[k]) / x.speed : 0;
                                bar.style.width = Math.round(p * 100) + '%';
                                document.title = Math.round(p * 100) + '% · ' + st.name;
                                pct.textContent = 'Part ' + (k + 1) + ' of ' + n + (x.p > 0 ? ' · ' + Math.round(p * 100) + '%' + (left > 1 ? ', about ' + ui.human(left) + ' left' : '') : ' · getting ready…');
                            },
                        });
                        if (!got.handle) Studio.download(got.file, got.name);
                        done[k] = got;
                    } catch (e) {
                        if (e instanceof X.Stop) stopped = true;
                        else {
                            console.error('Studio: a part was not made', e);
                            failed = e.message || 'The part could not be made.';
                        }
                        break;
                    }
                }
                busy = E.busy = false;
                document.title = st.name + ' · Video editor';
                E.sync();
                E.redraw();
                result(n, lens, target, failed, stopped);
            };

            const result = (n, lens, target, failed, stopped) => {
                const count = done.filter(Boolean).length, all = count === n;
                const where = target ? 'the folder “' + esc(target.dir.name) + '”' : 'your Downloads';
                box.innerHTML = '<div class="ed-done">' + ic(all ? 'circle-check' : 'triangle-alert') + '<h2>' + (all ? (n === 1 ? 'It’s saved' : 'All ' + n + ' parts are saved') : stopped ? 'Stopped' : 'A part was not saved') + '</h2>'
                    + '<p>' + (all ? 'In ' + where + '.' : count ? count + ' of ' + n + ' parts are in ' + where + '.' : 'Nothing was saved.') + '</p></div>'
                    + (failed ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(failed) + '</span></p>' : '')
                    + '<ol class="ed-partlist is-saving">' + lens.map((x, k) => '<li class="is-' + (done[k] ? 'done' : 'wait') + '">' + ic(done[k] ? 'circle-check' : 'film') + '<b>' + esc(done[k] ? done[k].name : 'Part ' + (k + 1)) + '</b><small>' + Studio.time(x) + (done[k] ? ' · ' + Studio.bytes(done[k].file.size) : ' · not saved') + '</small></li>').join('') + '</ol>'
                    + '<div class="ed-acts">' + (all ? '' : '<button type="button" class="ed-btn" data-a="rest">' + ic('repeat') + (count ? 'Save the rest' : 'Try again') + '</button>') + '<span class="sp"></span><button type="button" class="ed-btn is-main" data-close autofocus>Done</button></div>';
            };

            d.addEventListener('click', async (e) => {
                const g = e.target.closest('[data-g] [data-v]'), a = e.target.closest('[data-a]'), h = e.target.closest('[data-hear]');
                if (h) return hear(Number(h.getAttribute('data-hear')));
                if (g) {
                    quiet();
                    const k = g.closest('[data-g]').getAttribute('data-g'), v = g.getAttribute('data-v');
                    if (k === 'kind') o.kind = v;
                    if (k === 'even') o.even = !!v;
                    if (k === 'size') o.size = Number(v);
                    if (k === 'quality') o.quality = v;
                    if (k === 'kind' || k === 'even') {
                        o.count = 0;
                        replan();
                    }
                    keepPrefs();
                    return form();
                }
                const k = a && a.getAttribute('data-a');
                if (!k) return;
                if (k === 'tall') {
                    const s = Math.min(st.p.width, st.p.height);
                    E.resize(Math.round(s / 2) * 2, Math.round((s * 16) / 9 / 2) * 2);
                    o.size = 0;
                    ui.toast('success', 'The video is tall now. To fill the frame, select a clip and press Fill, then slide the picture.');
                    return form();
                }
                if (k === 'bump-intro' || k === 'bump-outro') {
                    const which = k.slice(5);
                    quiet();
                    const v = await chooseBumper(which, which === 'intro' ? pick.intro : pick.outro);
                    if (v === null) return;
                    pick[which] = v || null;
                    if (v && v !== 'same') await remember(v);
                    keepPick();
                    o.count = 0;
                    replan();
                    return form();
                }
                if (k === 'nobump-intro' || k === 'nobump-outro') {
                    pick[k.slice(7)] = null;
                    keepPick();
                    o.count = 0;
                    replan();
                    return form();
                }
                if (k === 'fewer' || k === 'more') {
                    const now = bounds().length - 1;
                    o.count = clamp(now + (k === 'more' ? 1 : -1), P.fewestParts(L(), room()), P.mostParts(L(), room()));
                    replan();
                    return form();
                }
                if (k === 'auto') {
                    o.count = 0;
                    replan();
                    return form();
                }
                if (k === 'folder') {
                    await chooseFolder();
                    return form();
                }
                if (k === 'go') return run(0);
                if (k === 'rest') return run(0);
                if (k === 'stop' && stopper) {
                    stopper.aborted = true;
                    a.disabled = true;
                    a.textContent = 'Stopping…';
                }
            });
            d.addEventListener('close', () => {
                clearTimeout(timer);
                quiet();
            });
            replan();
            form();
        }, { wide: true, stay: () => busy });
    };
})();
