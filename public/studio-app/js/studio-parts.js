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
 * Meetly chooses the cuts itself, on the computer: it listens for the pauses (no
 * service hears the video), and Choose again shows its other good ways to cut. The
 * person can move any cut, as far as the limit lets it, on a line they can zoom.
 *
 *   PLATFORMS          the lengths to choose from (their limits, December 2026)
 *   listen(p, length)  where people talk in the edit, and its pauses
 *   plan(o)            where the cuts go: at pauses, as even as possible, never over the limit
 *   choices(o)         the plan, then other good ways to cut (longest pauses, most even, more parts)
 *   labelled(p, b, …)  the edit with a moving "Part 1 of 5" at the start of each part (a look from Text)
 *   open()             the window: choose, watch the parts beside the line of cuts (drag a cut
 *                      inside its window, zoom the line, play a part with its bumpers), save
 *   bumper, folder     the bumpers and the folder, for AI clips (studio-aiclips.js) too
 *
 * The edit keeps its bumpers (project.parts = { intro: media id | null, outro: media id | 'same' | null });
 * this browser remembers the last ones (Store kv 'bumpers'), to offer them in other edits, and the
 * choices of the window (localStorage meetly.editor.parts, with the part number's look).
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
     * possible, else each as long as allowed), count (that many parts, when it can be), talk (listen()),
     * loose (optional: over 1, a longer pause counts for more than being near the even time; under 1, less) }.
     * Returns { cuts: [t], rough: [someone may be talking there] }, or null when no part can be short enough.
     */
    P.plan = function (o) {
        const L = o.length, most = o.most, talk = o.talk;
        if (!(most > 0) || !(L > 0)) return null;
        const least = Math.min(5, most / 4);
        const fewest = Math.max(1, Math.ceil(L / most - 1e-9));
        const tol = Math.max(3, most * 0.08) * (o.loose > 0 ? o.loose : 1);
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
    /**
     * Good ways to cut, for Choose again: the plan first, then the same at the longest pauses or nearest to even
     * (or the limit), and, for even parts Meetly counts itself, one or two more parts; none with more cuts where
     * someone may be talking, each different. One part (the whole video fits) has no other. Returns [{ cuts, rough, why }].
     */
    P.choices = function (o) {
        const best = P.plan(o);
        if (!best) return [];
        const roughs = (x) => x.rough.filter(Boolean).length, keyOf = (x) => x.cuts.map((t) => Math.round(t * 4)).join(',');
        const n = best.cuts.length + 1, top = P.mostParts(o.length, o.most);
        const ways = [[1, ''], [3, 'at the longest pauses'], [0.3, o.even ? 'nearest to even lengths' : 'as near the limit as can be']];
        // one part (the whole video fits): no other way; parts Meetly counts itself: one or two more too
        const counts = n < 2 ? [] : o.even && !o.count ? [n, n + 1, n + 2].filter((x) => x <= top) : [o.count || 0];
        const seen = new Set([keyOf(best)]), more = [];
        counts.forEach((count, c) => ways.forEach(([loose, how], w) => {
            const x = P.plan(Object.assign({}, o, { count, loose }));
            if (!x || seen.has(keyOf(x)) || roughs(x) > roughs(best)) return;
            seen.add(keyOf(x));
            const parts = x.cuts.length + 1;
            more.push(Object.assign(x, { why: [parts > n ? parts + ' shorter parts' : '', how].filter(Boolean).join(', ') || 'other pauses', rank: [roughs(x), c, w] }));
        }));
        more.sort((x, y) => x.rank[0] - y.rank[0] || x.rank[1] - y.rank[1] || x.rank[2] - y.rank[2]);
        return [Object.assign({ why: '' }, best)].concat(more.slice(0, 5).map(({ cuts, rough, why }) => ({ cuts, rough, why })));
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
    // The part number on each part
    // ------------------------------------------------------------------

    /** The words: Part 1, Part 1 of 5, 1/5 (the person's own word for "Part"). */
    P.WORDS = { n: (w, k) => w + ' ' + k, of: (w, k, N) => w + ' ' + k + ' of ' + N, slash: (w, k, N) => k + '/' + N };
    const AT = { top: [0.13, 0.15], middle: [0.45, 0.42], bottom: [0.84, 0.76] }; // where it goes: [in a wide video, in a tall one]
    const SIZES = { s: 0.75, m: 1, l: 1.3 };
    const LABEL = { on: false, look: 'Label', words: 'of', word: 'Part', at: 'top', when: 'start', size: 'm' };
    const FIRST = 4; // s: "the first seconds" of a part

    /** The looks a part number can have: the editor's own text looks (Text, on the left), but the speech bubble and the fact card. */
    const looks = () => ((Studio.Panels && Studio.Panels.TEXTS) || []).filter((p) => !p.group && p.variant !== 'bubble' && p.variant !== 'trivia');
    const lookOf = (name) => {
        const all = looks();
        return all.find((p) => p.name === name) || all.find((p) => p.name === LABEL.look) || all[0] || null;
    };
    /** Does the look colour a word in stars? Then the number stands out. */
    const colours = (p) => !!(p && ((p.text && p.text.hl) || (p.variant && p.variant !== 'free')));

    P.words = function (lab, k, N, hl) {
        const w = String(lab.word || '').replace(/\*/g, '').trim() || LABEL.word;
        return (P.WORDS[lab.words] || P.WORDS.of)(w, hl ? '*' + k + '*' : String(k), N);
    };
    const tidyLabel = (x) => {
        const lab = Object.assign({}, LABEL, x && typeof x === 'object' ? x : {});
        lab.on = !!lab.on;
        lab.word = String(lab.word || '').replace(/\*/g, '').slice(0, 30);
        if (!P.WORDS[lab.words]) lab.words = LABEL.words;
        if (!AT[lab.at]) lab.at = LABEL.at;
        if (lab.when !== 'all') lab.when = 'start';
        if (!SIZES[lab.size]) lab.size = LABEL.size;
        const p = lookOf(lab.look);
        lab.look = p ? p.name : LABEL.look;
        return lab;
    };

    /** Part k of N's number, from start for len seconds: a text layer as E.addText makes it, not put on the timeline. */
    function labelItem(lab, k, N, start, len, name) {
        const p = lookOf(lab.look);
        if (!p) return null;
        const at = AT[lab.at] || AT.top, tall = st.p.height > st.p.width;
        const item = E.addText(p, { quiet: true, time: start, len, at: { y: at[tall ? 1 : 0] } });
        item.id = 'partno_' + k;
        item.text.body = P.words(lab, k, N, colours(p));
        if (item.text.variant === 'lower') item.text.label = name || '';
        item.text.size = (Number(item.text.size) || 1) * SIZES[lab.size];
        return item;
    }

    /** The edit with every part's number on a text track over everything. b: where the parts start and end. */
    P.labelled = function (project, b, lab, name) {
        const N = b.length - 1;
        if (!lab.on || N < 2) return project;
        const items = [];
        for (let k = 0; k < N; k++) {
            const start = b[k] + Math.min(0.3, (b[k + 1] - b[k]) * 0.1);
            const left = b[k + 1] - start - 0.1; // gone just before the cut
            const len = lab.when === 'all' ? left : Math.min(FIRST, left);
            if (len < 0.8) continue;
            const item = labelItem(lab, k + 1, N, start, len, name);
            if (item) items.push(item);
        }
        return Object.assign({}, project, { tracks: [{ id: 't_partno', type: 'overlay', kind: 'text', name: 'Part numbers', items }].concat(project.tracks) });
    };

    /** A look's sample, as the Text panel shows it: big, in the middle of a small picture. */
    function sampleLabel(p, lab, N, name) {
        const v = p.variant || 'free';
        return {
            id: 'partno_look', type: 'text', start: 0, in: 0, out: 3.4, speed: 1, box: { x: 0.5, y: 0.5, w: v === 'lower' ? 0.7 : 0.92, rot: 0 },
            enter: p.enter || { type: 'fade', dur: 0.4 }, exit: { type: 'fade', dur: 0.4 }, tanim: p.tanim, loop: p.loop,
            text: Object.assign({ variant: v, themeId: st.p.themeId, label: v === 'lower' ? name || 'Your video' : '' }, p.text, { body: P.words(lab, 1, N, colours(p)), size: (v === 'free' ? 1.5 : 1.3) * ((p.text && p.text.size) || 1) }),
        };
    }
    function paintSample(c, item, t) {
        const g = c.getContext('2d'), W = 1280, H = Math.round((1280 * c.height) / c.width);
        g.setTransform(c.width / W, 0, 0, c.height / H, 0, 0);
        g.clearRect(0, 0, W, H);
        try {
            R.drawText(g, item, t, { width: W, height: H, themeId: st.p.themeId }, { theme: E.theme, logo: () => null, bounds: null });
        } catch (e) { /* only a preview */ }
        g.setTransform(1, 0, 0, 1, 0, 0);
    }

    /** The window of looks for the part number. Resolves with a look's name, or null. */
    function chooseLook(lab, N, name) {
        return ui.dialog('<h2>How the part number looks</h2><p>Point at a look to see it move.</p><div class="ed-looks">'
            + looks().map((p) => '<button type="button" class="ed-tile is-dark' + (p.name === lab.look ? ' is-on' : '') + '" data-look="' + esc(p.name) + '" title="' + esc(p.name) + '"><canvas width="240" height="135"></canvas><span>' + esc(p.name) + '</span></button>').join('')
            + '</div><div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn" data-close>Cancel</button></div>', (d, close) => {
            let raf = 0;
            d.querySelectorAll('[data-look]').forEach((el) => {
                const p = lookOf(el.getAttribute('data-look')), c = el.querySelector('canvas'), item = sampleLabel(p, lab, N, name);
                const still = () => paintSample(c, item, 1.9);
                still();
                if (p.text && p.text.font) E.loadFont(p.text.font).then(() => el.isConnected && still());
                el.onpointerenter = () => {
                    cancelAnimationFrame(raf);
                    const t0 = performance.now();
                    const run = (now) => {
                        paintSample(c, item, (Math.max(0, now - t0) / 1000) % 3.4);
                        raf = requestAnimationFrame(run);
                    };
                    raf = requestAnimationFrame(run);
                };
                el.onpointerleave = () => {
                    cancelAnimationFrame(raf);
                    still();
                };
            });
            d.addEventListener('click', (e) => {
                const b = e.target.closest('[data-look]');
                if (b) close(b.getAttribute('data-look'));
            });
            d.addEventListener('close', () => cancelAnimationFrame(raf));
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

    /** For AI clips (studio-aiclips.js): the bumpers, the folder and the talk map, as Auto cut has them. */
    P.bumper = { edit: bumperEdit, choose: chooseBumper, remember, usable, lengthOf };
    P.folder = { can: canFolder, saved: savedFolder, choose: chooseFolder, now: () => folder };
    P.talkingAt = talkingAt;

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
        const lab = tidyLabel(was.label);
        // the edit's bumpers; after an undo took them away, the last ones chosen when they are among its files
        const last = (await Store.get('kv', 'bumperPick').catch(() => null)) || null;
        const pick = Object.assign({ intro: null, outro: 'same' }, st.p.parts || (last && M.items.has(last.intro) ? last : {}));
        const L = () => E.length();
        let talk = null, plan = null, hand = false, timer = null, stopper = null;
        let choices = null, choice = 0; // Choose again: Meetly's other ways to cut, and which one shows
        const zoom = { span: 0, from: 0 }; // the line: s across (0: the whole video), from where

        const intro = () => (usable(M.items.get(pick.intro)) ? M.items.get(pick.intro) : null);
        const outro = () => (pick.outro === 'same' ? intro() : usable(M.items.get(pick.outro)) ? M.items.get(pick.outro) : null);
        const limit = () => (o.kind === 'own' ? o.own : P.PLATFORMS[o.kind].most);
        const bumpers = () => lengthOf(intro()) + lengthOf(outro());
        /** Seconds of the edit one part has room for. */
        const room = () => limit() - bumpers() - (o.kind === 'own' ? 0 : MARGIN);
        const bounds = () => (plan ? [0].concat(plan.cuts, [L()]) : [0, L()]);
        /** The part t is in. */
        const partAt = (t) => {
            const b = bounds();
            let k = 0;
            while (k < b.length - 2 && t >= b[k + 1] - 1e-3) k++;
            return k;
        };

        const replan = () => {
            hand = false;
            choices = null;
            choice = 0;
            // the edit does not change while the window is open: once heard, it is heard
            if (!talk || !talk.ready) talk = P.listen(st.p, L());
            plan = talk.ready ? P.plan({ length: L(), most: room(), even: o.even, count: o.count, talk }) : null;
        };
        const keepPrefs = () => {
            try {
                localStorage.setItem(KEY, JSON.stringify({ kind: o.kind, own: o.own, even: o.even, quality: o.quality, label: lab }));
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
            const seg = (g, list, on) => '<div class="ed-seg" data-g="' + g + '">' + list.map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (v === on ? 'is-on' : '') + '">' + esc(l) + '</button>').join('') + '</div>';

            const bumpCard = (which) => {
                const m = which === 'intro' ? intro() : outro(), same = which === 'outro' && pick.outro === 'same';
                const note = which === 'outro' && same ? (m ? 'Same as before · ' + Studio.time(lengthOf(m)) : 'Same as before: none') : m ? Studio.time(lengthOf(m)) : 'None';
                return '<div class="ed-bump"><button type="button" class="ed-bumpcard" data-a="bump-' + which + '"><i class="pic"' + (m && m.thumb ? ' style="background-image:url(&quot;' + esc(m.thumb) + '&quot;)"' : '') + '>' + (m && m.thumb ? '' : ic(m ? 'film' : 'plus')) + '</i>'
                    + '<span><b>' + (which === 'intro' ? 'Before each part' : 'After each part') + '</b><small>' + esc(m && !same ? m.name + ' · ' : '') + esc(note) + '</small></span></button>'
                    + (m && !same ? '<button type="button" class="ed-t" data-a="nobump-' + which + '" title="No bumper ' + (which === 'intro' ? 'before' : 'after') + ' each part" aria-label="No bumper ' + (which === 'intro' ? 'before' : 'after') + ' each part">' + ic('x') + '</button>' : '') + '</div>';
            };

            /** The part number: on or off, and how it looks, says, sits and lasts (the card shows it on the video, where it goes). */
            const numberForm = (N) => {
                const p = lookOf(lab.look), many = Math.max(2, N), side = 360 / Math.max(st.p.width, st.p.height);
                return '<h3>Part number</h3><label class="ed-check"><input type="checkbox" id="edPartsLabel"' + (lab.on ? ' checked' : '') + '> Show the part number on each part, as a moving text</label>'
                    + (!lab.on ? '' : '<div class="ed-labels"><button type="button" class="ed-lookcard" data-a="look" title="Choose how it looks"><canvas id="edPartsLook" width="' + Math.round(st.p.width * side) + '" height="' + Math.round(st.p.height * side) + '" aria-hidden="true"></canvas><span><b>' + esc(p ? p.name : '') + '</b><small>' + ic('palette') + 'Choose how it looks</small></span></button><div class="ed-labelopts">'
                        + seg('lwords', Object.keys(P.WORDS).map((k) => [k, P.words(Object.assign({}, lab, { words: k }), 1, many, false)]), lab.words)
                        + '<label class="ed-row">The word<input class="ed-in" id="edPartsWord" maxlength="30" value="' + esc(lab.word) + '" placeholder="Part"></label>'
                        + seg('lat', [['top', 'At the top'], ['middle', 'In the middle'], ['bottom', 'At the bottom']], lab.at)
                        + seg('lwhen', [['start', 'The first ' + FIRST + ' seconds'], ['all', 'The whole part']], lab.when)
                        + seg('lsize', [['s', 'Small'], ['m', 'Medium'], ['l', 'Big']], lab.size)
                        + '</div></div>' + (N < 2 ? '<p class="ed-hint">' + ic('info') + 'In one part there is no number to show.</p>' : ''));
            };

            let look = null; // the look card's number: part 1's, coming in again and again
            const form = () => {
                stopPlay();
                const plat = P.PLATFORMS[o.kind], sizes = X.sizes(st.p.width, st.p.height), s = sizes[o.size] || sizes[0];
                const wide = st.p.width > st.p.height * 1.05, tall = st.p.height > st.p.width * 1.05;
                const count = bounds().length - 1, own = P.OWN.indexOf(o.own);
                const counting = o.even && plan && P.mostParts(L(), room()) > P.fewestParts(L(), room()), chosen = !hand && !o.count;
                // the picture: about 270 px high (340 when tall), as wide as its shape makes it
                const picW = Math.round(Math.min(470, ((tall ? 340 : 270) * st.p.width) / st.p.height));
                box.innerHTML = '<h2>Auto cut and bumpers</h2><p>LemonJuice listens for the pauses and cuts the video there, into parts short enough for where they go. Your bumper plays before and after each part, and every part is saved as a video of its own.</p>'
                    + '<h3>Where the parts go</h3><div class="ed-seg ed-plats" data-g="kind">' + Object.entries(P.PLATFORMS).map(([k, x]) => '<button type="button" data-v="' + k + '" class="' + (o.kind === k ? 'is-on' : '') + '">' + ic(x.icon) + '<span>' + esc(x.label) + '</span><small>' + (x.most ? 'up to ' + Studio.time(x.most) : 'at most ' + Studio.time(o.own)) + '</small></button>').join('') + '</div>'
                    + (o.kind === 'own' ? '<label class="ed-slide">Each part at most<output>' + Studio.time(o.own) + '</output><input type="range" id="edPartsOwn" min="0" max="' + (P.OWN.length - 1) + '" step="1" value="' + own + '"></label>' : '')
                    + '<p class="ed-hint">' + ic('info') + esc(plat.hint) + '</p>'
                    + (plat.tall && wide ? '<p class="ed-warn">' + ic('smartphone') + '<span>Reels are tall, and this video is wide: on a phone it shows small, with bars. <button type="button" class="ed-btn is-small" data-a="tall">Make the video tall</button></span></p>' : '')
                    + '<h3>The parts</h3><div class="ed-seg" data-g="even"><button type="button" data-v="1" class="' + (o.even ? 'is-on' : '') + '">Even parts</button><button type="button" data-v="" class="' + (o.even ? '' : 'is-on') + '">Each as long as it can be</button></div>'
                    + '<div class="ed-cutview" style="grid-template-columns:' + picW + 'px minmax(0,1fr)"><div class="ed-cutpic" style="--pw:' + picW + 'px"><div class="pic" style="aspect-ratio:' + st.p.width + ' / ' + st.p.height + '">'
                    + '<canvas id="edPartsPic" width="' + picW * 2 + '" height="' + Math.round((picW * 2 * st.p.height) / st.p.width) + '" aria-label="The video where the line below is"></canvas><video id="edPartsBump" playsinline hidden></video><span class="tag" id="edPartsTag" hidden></span></div>'
                    + '<div class="ed-cutbar"><button type="button" class="ed-btn is-small" data-a="play" id="edPartsPlay" title="Play to the end of this part">' + ic('play') + '<span>Play</span></button><span id="edPartsNow"></span></div></div>'
                    + '<div class="ed-cutside"><ol class="ed-partlist" id="edPartsList"></ol></div></div>'
                    + '<div class="ed-strip"><canvas id="edPartsStrip" width="1400" height="120" aria-label="The video and where it is cut: drag a cut to move it, click to see a moment, Ctrl and the wheel to zoom"></canvas><div class="ed-striptip" id="edPartsTip" hidden></div></div>'
                    + '<div class="ed-stripzoom"><canvas id="edPartsNav" width="800" height="40" aria-label="The whole video: drag the light box to see another stretch"></canvas><small id="edPartsHint">' + ic('info') + 'Zoom in to place a cut closely: Ctrl and the wheel over the line, or double-click a part</small>'
                    + '<button type="button" class="ed-t" data-a="zoomout" title="See more of the video" aria-label="See more of the video">' + ic('zoom-out') + '</button><input type="range" id="edPartsZoom" min="0" max="1000" step="1" value="0" aria-label="Zoom of the line"><button type="button" class="ed-t" data-a="zoomin" title="See closer" aria-label="See closer">' + ic('zoom-in') + '</button>'
                    + '<button type="button" class="ed-t" data-a="zoomall" title="The whole video on the line">' + ic('move-horizontal') + 'All</button></div>'
                    + '<div class="ed-found" id="edPartsSay" role="status"></div>'
                    + (plan ? '<div class="ed-partcount">' + (counting ? '<span>Parts</span><button type="button" class="ed-t" data-a="fewer" title="Fewer, longer parts" aria-label="Fewer parts"' + (count <= P.fewestParts(L(), room()) ? ' disabled' : '') + '>' + ic('minus') + '</button><b>' + count + '</b><button type="button" class="ed-t" data-a="more" title="More, shorter parts" aria-label="More parts"' + (count >= P.mostParts(L(), room()) ? ' disabled' : '') + '>' + ic('plus') + '</button>' : '')
                        + '<span class="sp"></span>' + (chosen ? '<button type="button" class="ed-btn is-small ed-chosen" data-a="again" title="LemonJuice looks for another good way to cut it">' + ic('sparkles') + '<span>LemonJuice chose these cuts</span><small>' + (choices && choices.length > 1 ? 'Choice ' + (choice + 1) + ' of ' + choices.length + ' · ' : '') + 'Choose again</small></button>' : '<button type="button" class="ed-btn is-small" data-a="auto" title="LemonJuice finds the pauses again and puts the cuts there">' + ic('sparkles') + 'Let LemonJuice choose</button>') + '</div>' : '')
                    + '<h3>Bumpers</h3><div class="ed-bumps">' + bumpCard('intro') + bumpCard('outro') + '</div>'
                    + numberForm(count)
                    + '<h3>Saving</h3><label class="ed-row">Name<input class="ed-in" id="edPartsName" maxlength="100" value="' + esc(o.name) + '"></label>'
                    + '<div class="ed-seg" data-g="size">' + sizes.map((z, i) => '<button type="button" data-v="' + i + '" class="' + (o.size === i ? 'is-on' : '') + '">' + X.sizeName(z.w, z.h) + '<small>' + z.w + ' × ' + z.h + '</small></button>').join('') + '</div>'
                    + '<div class="ed-seg" data-g="quality">' + Object.entries(X.QUALITY).map(([k, x]) => '<button type="button" data-v="' + k + '" class="' + (o.quality === k ? 'is-on' : '') + '">' + x.label + '<small>about ' + Studio.bytes(X.bytes(s.w, s.h, st.p.fps, k, Math.min(limit(), L() + bumpers()))) + ' a part</small></button>').join('') + '</div>'
                    + '<div class="ed-where">' + ic('folder') + '<span>' + (canFolder ? (folder ? 'The folder “<b>' + esc(folder.name) + '</b>”' : '<b>Choose the folder</b> the parts go in') : 'Your <b>Downloads</b>, one part after another') + '</span>' + (canFolder ? '<button type="button" class="ed-btn is-small" data-a="folder">' + (folder ? 'Another folder' : 'Choose a folder') + '</button>' : '') + '</div>'
                    + '<p class="ed-hint">Each part is named “' + esc(X.cleanName(o.name)) + ' - Part 1 of ' + count + '” and so on. Your edit stays as it is.' + (canFolder ? '' : ' The browser may ask to allow several downloads.') + '</p>'
                    + (C.watermark ? '<p class="ed-hint">' + ic('info') + '<span>On the ' + esc(C.plan) + ' plan, saved videos carry a small “Made with LemonJuice” mark.' + (C.routes.upgrade ? ' <a href="' + esc(C.routes.upgrade) + '" target="_blank" rel="noopener">Upgrade to remove it</a>.' : '') + '</span></p>' : '')
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="go" id="edPartsGo">' + ic('download') + '<span>Save the parts</span></button></div>';
                const r = q('#edPartsOwn');
                if (r) {
                    r.oninput = () => {
                        o.own = P.OWN[Number(r.value)];
                        r.parentNode.querySelector('output').textContent = Studio.time(o.own);
                        const mine = box.querySelector('[data-g="kind"] [data-v="own"] small');
                        if (mine) mine.textContent = 'at most ' + Studio.time(o.own);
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
                const on = q('#edPartsLabel');
                on.onchange = () => {
                    lab.on = on.checked;
                    keepPrefs();
                    form();
                    showNumber();
                };
                const word = q('#edPartsWord');
                if (word) {
                    word.oninput = () => {
                        lab.word = word.value.replace(/\*/g, '').slice(0, 30);
                        keepPrefs();
                        box.querySelectorAll('[data-g="lwords"] [data-v]').forEach((el) => (el.textContent = P.words(Object.assign({}, lab, { words: el.getAttribute('data-v') }), 1, Math.max(2, count), false)));
                        look = labelItem(lab, 1, Math.max(2, count), 0, 3, o.name);
                    };
                }
                look = lab.on ? labelItem(lab, 1, Math.max(2, count), 0, 3, o.name) : null;
                const zs = q('#edPartsZoom');
                zs.oninput = () => {
                    stopPlay();
                    setView(L() * Math.pow(leastSpan() / L(), Number(zs.value) / 1000), undefined, undefined, true);
                };
                zoomShown();
                wireStrip();
                shown();
                drawnAt = NaN;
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
                    + (!talk.any ? (talk.failed ? 'The sound of this video could not be read' : 'There is no talking to find pauses in') + ': the parts are cut where the clips meet, or at even times.' : rough ? (rough === 1 ? 'One cut is' : rough + ' cuts are') + ' where someone may be talking (no pause near): play that part, or drag its cut on the line above.' : 'Every cut is in a pause. Drag a cut on the line above to move it: it goes no further than a part may last.')
                    + (!hand && choices && choice > 0 ? ' <span class="ed-why">' + ic('sparkles') + 'LemonJuice’s choice ' + (choice + 1) + ' of ' + choices.length + ': ' + esc(choices[choice].why) + '.</span>' : '');
                list.innerHTML = lens.map((len, i) => '<li data-part="' + i + '"' + (plan.rough[i] ? ' class="is-rough"' : '') + '><button type="button" class="ed-t" data-play="' + i + '" title="Play part ' + (i + 1) + (bump ? ', with its bumpers' : '') + '" aria-label="Play part ' + (i + 1) + '">' + ic('play') + '</button>'
                    + '<button type="button" class="ed-partgo" data-seek="' + i + '" title="See where part ' + (i + 1) + ' starts"><b>Part ' + (i + 1) + '</b><span>' + Studio.time(b[i]) + ' – ' + Studio.time(b[i + 1]) + '</span>' + (plan.rough[i] ? '<em>' + ic('triangle-alert') + 'May cut a word at its end</em>' : '') + '</button>'
                    + '<small' + (bump ? ' title="With the bumpers"' : '') + '>' + Studio.time(len) + '</small></li>').join('');
                go.disabled = false;
                go.querySelector('span').textContent = n === 1 ? 'Save it' : 'Save the ' + n + ' parts';
                mark();
                where(true);
            };

            // ---- the strip: the sound of the edit, the parts in turn, the cuts (drag them) and where the picture is

            let drag = null, hover = -1, wave = null, hatch = null;
            const RULER = 16, BAND = 84; // px of the strip: the time ruler under the parts
            // ---- zoom: the strip shows a stretch of the video, at the closest 4 s across
            const leastSpan = () => Math.min(L(), 4);
            const span = () => (zoom.span > 0 ? clamp(zoom.span, leastSpan(), L()) : L());
            const left = () => clamp(zoom.from, 0, Math.max(0, L() - span()));
            const zoomed = () => span() < L() - 1e-6;
            /** s across the strip, kept where `at` is (by default the playhead when it is seen, else the middle); frac: where at stays, 0..1. */
            const setView = (s, at, frac, fromSlider) => {
                const len = L(), old = span(), f0 = left();
                s = clamp(s, leastSpan(), len);
                if (at === undefined) at = st.time >= f0 && st.time <= f0 + old ? st.time : f0 + old / 2;
                if (frac === undefined) frac = clamp((at - f0) / old, 0, 1);
                zoom.span = s >= len - 1e-6 ? 0 : s;
                zoom.from = clamp(at - frac * s, 0, Math.max(0, len - s));
                zoomShown(fromSlider);
                paint();
            };
            /** The stretch from a to z, as the strip can show it: { s (across), f (from) }. */
            const spanOf = (a, z) => {
                const s = clamp(z - a, leastSpan(), L());
                return { s, f: clamp(a, 0, Math.max(0, L() - s)) };
            };
            const showSpan = (a, z) => {
                const { s, f } = spanOf(a, z);
                zoom.span = s >= L() - 1e-6 ? 0 : s;
                zoom.from = f;
                zoomShown();
                paint();
            };
            const panBy = (dt) => {
                zoom.from = clamp(left() + dt, 0, Math.max(0, L() - span()));
                paint();
            };
            const zoomShown = (fromSlider) => {
                const zs = q('#edPartsZoom'), nav = q('#edPartsNav'), hint = q('#edPartsHint');
                if (!zs) return;
                const most = L() / leastSpan(), now = L() / span(), on = zoomed();
                if (!fromSlider) zs.value = String(most > 1 ? Math.round((Math.log(now) / Math.log(most)) * 1000) : 0);
                zs.disabled = most <= 1.01;
                box.querySelector('[data-a="zoomin"]').disabled = span() <= leastSpan() + 1e-6;
                box.querySelector('[data-a="zoomout"]').disabled = box.querySelector('[data-a="zoomall"]').disabled = !on;
                nav.hidden = !on;
                hint.hidden = on;
            };
            /** The wheel over the strip or the overview: with Ctrl (or a pinch), zoom where the pointer is; sideways (or with Shift), move along. */
            const wheel = (e, c, overview) => {
                let dx = e.deltaX, dy = e.deltaY;
                if (e.deltaMode === 1) {
                    dx *= 33;
                    dy *= 33;
                }
                const r = c.getBoundingClientRect(), frac = clamp((e.clientX - r.left) / r.width, 0, 1);
                if (e.ctrlKey || e.metaKey) {
                    e.preventDefault();
                    const at = overview ? frac * L() : left() + frac * span();
                    setView(span() * clamp(Math.exp(dy * 0.01), 1 / 1.25, 1.25), at, overview ? undefined : frac);
                    return;
                }
                if (!zoomed()) return;
                const d = Math.abs(dx) > Math.abs(dy) ? dx : e.shiftKey || overview ? dy : 0;
                if (!d) return;
                e.preventDefault();
                panBy((d / r.width) * (overview ? L() * 0.25 : span()));
            };
            /** Where cut i may go: between its neighbours, and no part longer than it may last. */
            const windowOf = (i) => {
                const b = bounds(), most = room(), prev = b[i], next = b[i + 2];
                return { i, prev, next, lo: Math.max(prev + 1, next - most), hi: Math.min(next - 1, prev + most), loLimit: next - most >= prev + 1, hiLimit: prev + most <= next - 1, edge: null };
            };
            const waveOf = (w, h, top, f, s) => {
                const key = w + 'x' + h + ':' + (talk && talk.ready ? talk.n : 0) + ':' + f.toFixed(4) + ':' + s.toFixed(4);
                if (wave && wave.key === key) return wave.c;
                const c = wave && wave.c.width === w && wave.c.height === h ? wave.c : document.createElement('canvas');
                c.width = w;
                c.height = h;
                if (talk && talk.ready) {
                    const g = c.getContext('2d'), per = s / STEP / w, i0 = f / STEP;
                    g.fillStyle = '#7dd3fc';
                    for (let x = 0; x < w; x++) {
                        let most = 0;
                        for (let i = Math.floor(i0 + x * per), e = Math.max(i + 1, Math.floor(i0 + (x + 1) * per)); i < e && i < talk.n; i++) if (talk.level[i] > most) most = talk.level[i];
                        const bar = Math.max(1, (most / 255) * (h - top) * 0.9);
                        g.fillRect(x, top + (h - top - bar) / 2, 1, bar);
                    }
                }
                wave = { key, c };
                return c;
            };
            const hatched = (g) => {
                if (!hatch) {
                    hatch = document.createElement('canvas');
                    hatch.width = hatch.height = 10;
                    const x = hatch.getContext('2d');
                    x.fillStyle = 'rgba(8,9,22,.66)';
                    x.fillRect(0, 0, 10, 10);
                    x.strokeStyle = 'rgba(248,113,113,.8)';
                    x.lineWidth = 2.5;
                    x.beginPath();
                    x.moveTo(-2, 12);
                    x.lineTo(12, -2);
                    x.moveTo(8, 12);
                    x.lineTo(12, 8);
                    x.moveTo(-2, 2);
                    x.lineTo(2, -2);
                    x.stroke();
                }
                return g.createPattern(hatch, 'repeat');
            };
            const paint = () => {
                const c = q('#edPartsStrip');
                if (!c) return;
                const dpr = window.devicePixelRatio || 1;
                const w = Math.max(200, Math.round(c.clientWidth * dpr)), h = Math.round(BAND * dpr), full = Math.round((BAND + RULER) * dpr);
                if (c.width !== w || c.height !== full) {
                    c.width = w;
                    c.height = full;
                }
                const g = c.getContext('2d'), len = L(), b = bounds(), f = left(), s = span(), k = w / Math.max(0.001, s), top = h * 0.24, bump = bumpers();
                const X = (t) => (t - f) * k;
                g.clearRect(0, 0, w, full);
                g.font = '600 ' + Math.round(h * 0.14) + 'px "Plus Jakarta Sans", system-ui, sans-serif';
                g.textBaseline = 'middle';
                g.textAlign = 'center';
                for (let i = 0; i < b.length - 1; i++) {
                    const x = X(b[i]), wd = (b[i + 1] - b[i]) * k;
                    if (x > w || x + wd < 0) continue;
                    g.fillStyle = i % 2 ? 'rgba(255,224,102,.16)' : 'rgba(255,224,102,.28)';
                    g.fillRect(x, top, wd, h - top);
                    // its label in the middle of what is seen of it
                    const xa = Math.max(0, x), xb = Math.min(w, x + wd);
                    g.fillStyle = '#eeede2';
                    const label = xb - xa > 96 * dpr ? i + 1 + ' · ' + Studio.time(b[i + 1] - b[i] + bump) : xb - xa > 30 ? String(i + 1) : '';
                    if (label) g.fillText(label, (xa + xb) / 2, top / 2);
                }
                g.drawImage(waveOf(w, h, top, f, s), 0, 0);
                if (plan) {
                    // while a cut is moved (or pointed at): where it may go, and no further
                    const win = drag || (hover >= 0 && hover < plan.cuts.length ? windowOf(hover) : null);
                    if (win && win.lo <= win.hi) {
                        g.fillStyle = drag ? hatched(g) : 'rgba(8,9,22,.42)';
                        g.fillRect(X(win.prev), top, (win.lo - win.prev) * k, h - top);
                        g.fillRect(X(win.hi), top, (win.next - win.hi) * k, h - top);
                        for (const [t, side] of [[win.lo, 'lo'], [win.hi, 'hi']]) {
                            g.fillStyle = drag && drag.edge === side ? '#f87171' : drag ? '#ffd43b' : 'rgba(255,212,59,.6)';
                            g.fillRect(Math.round(X(t)) - dpr, top, 2 * dpr, h - top);
                        }
                        g.fillStyle = drag ? 'rgba(251,154,44,.9)' : 'rgba(251,154,44,.45)';
                        g.fillRect(X(win.lo), h - 3 * dpr, (win.hi - win.lo) * k, 3 * dpr);
                    }
                    plan.cuts.forEach((t, i) => {
                        const x = Math.round(X(t)), now = (drag && drag.i === i) || (!drag && hover === i);
                        if (x < -20 || x > w + 20) return;
                        g.fillStyle = drag && drag.i === i && drag.edge ? '#f87171' : plan.rough[i] ? '#fbbf24' : '#ffffff';
                        g.fillRect(x - (now ? 1.5 : 1) * dpr, top - 4, (now ? 3 : 2) * dpr, h - top + 4);
                        g.beginPath();
                        g.arc(x, top - 4, Math.max(5, h * (now ? 0.09 : 0.07)), 0, Math.PI * 2);
                        g.fill();
                    });
                }
                // the time ruler: a mark at least 64 px apart
                const every = [1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200].find((x) => x * k >= 64 * dpr) || 7200;
                g.font = '500 ' + Math.round(10 * dpr) + 'px "Plus Jakarta Sans", system-ui, sans-serif';
                g.textAlign = 'left';
                for (let t = Math.ceil(f / every - 1e-9) * every; t <= f + s + 1e-9; t += every) {
                    const x = Math.round(X(t));
                    g.fillStyle = 'rgba(232,234,246,.35)';
                    g.fillRect(x, h, dpr, 5 * dpr);
                    g.fillStyle = 'rgba(232,234,246,.6)';
                    if (x < w - 30 * dpr) g.fillText(Studio.time(t), x + 3 * dpr, h + RULER * 0.55 * dpr);
                }
                // where the picture above is
                const x = Math.round(X(Math.min(st.time, len)));
                g.fillStyle = '#f472b6';
                g.fillRect(x - dpr, top, 2 * dpr, h - top);
                g.beginPath();
                g.moveTo(x - 5 * dpr, top);
                g.lineTo(x + 5 * dpr, top);
                g.lineTo(x, top + 7 * dpr);
                g.fill();
                paintNav();
            };
            /** Under the strip, when zoomed: the whole video, and the light box of the stretch the strip shows. */
            const paintNav = () => {
                const c = q('#edPartsNav');
                if (!c || c.hidden) return;
                const dpr = window.devicePixelRatio || 1;
                const w = Math.max(100, Math.round(c.clientWidth * dpr)), h = Math.round(22 * dpr);
                if (c.width !== w || c.height !== h) {
                    c.width = w;
                    c.height = h;
                }
                const g = c.getContext('2d'), len = L(), b = bounds(), k = w / Math.max(0.001, len), a = left() * k, z = (left() + span()) * k;
                g.clearRect(0, 0, w, h);
                for (let i = 0; i < b.length - 1; i++) {
                    g.fillStyle = i % 2 ? 'rgba(255,224,102,.22)' : 'rgba(255,224,102,.4)';
                    g.fillRect(b[i] * k, 0, (b[i + 1] - b[i]) * k, h);
                }
                if (plan) {
                    g.fillStyle = '#ffffff';
                    for (const t of plan.cuts) g.fillRect(Math.round(t * k) - dpr / 2, 0, dpr, h);
                }
                g.fillStyle = '#f472b6';
                g.fillRect(Math.round(Math.min(st.time, len) * k) - dpr / 2, 0, 1.5 * dpr, h);
                g.fillStyle = 'rgba(8,9,22,.6)';
                g.fillRect(0, 0, a, h);
                g.fillRect(z, 0, w - z, h);
                g.strokeStyle = '#eeede2';
                g.lineWidth = 1.5 * dpr;
                g.strokeRect(a + dpr, dpr, Math.max(4 * dpr, z - a - 2 * dpr), h - 2 * dpr);
            };

            /** Over the strip, at cut i: its time, the two parts' lengths, and why it goes no further. */
            const tipAt = (i, t, edge) => {
                const tip = q('#edPartsTip'), c = q('#edPartsStrip');
                if (!tip || !c || !plan) return;
                const win = windowOf(i), bump = bumpers(), cap = Studio.time(limit());
                let why = 'Each part at most ' + cap + (bump ? ', with the bumpers' : '');
                if (edge === 'hi') why = win.hiLimit ? 'Part ' + (i + 1) + ' can’t be longer than ' + cap : 'Part ' + (i + 2) + ' needs at least a second';
                if (edge === 'lo') why = win.loLimit ? 'Part ' + (i + 2) + ' can’t be longer than ' + cap : 'Part ' + (i + 1) + ' needs at least a second';
                tip.innerHTML = '<b>' + Studio.time(t) + '</b><span>Part ' + (i + 1) + ' · ' + Studio.time(t - win.prev + bump) + '</span><span>Part ' + (i + 2) + ' · ' + Studio.time(win.next - t + bump) + '</span><small>' + (edge ? ic('triangle-alert') : '') + esc(why) + '</small>';
                tip.classList.toggle('is-bad', !!edge);
                tip.hidden = false;
                tip.style.left = clamp(((t - left()) / span()) * c.clientWidth, 130, Math.max(130, c.clientWidth - 130)) + 'px';
            };
            const untip = () => {
                const tip = q('#edPartsTip');
                if (tip) tip.hidden = true;
            };

            // the picture follows the pointer: a seek at most every 80 ms
            let seekTo = null, seekTimer = 0;
            const seekSoon = (t) => {
                seekTo = t;
                if (seekTimer) return;
                seekTimer = setTimeout(() => {
                    seekTimer = 0;
                    if (seekTo !== null) E.seek(seekTo);
                    seekTo = null;
                }, 80);
            };

            /** Dragging a cut: it stays inside its window (both parts no longer than allowed), and sticks to a pause near it. Elsewhere: the picture goes there. */
            const wireStrip = () => {
                const c = q('#edPartsStrip');
                if (!c) return;
                const timeAt = (e) => clamp(left() + ((e.clientX - c.getBoundingClientRect().left) / c.clientWidth) * span(), left(), left() + span());
                const near = (e) => {
                    if (!plan) return -1;
                    const t = timeAt(e), px = span() / c.clientWidth;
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
                    const i = near(e);
                    c.style.cursor = i >= 0 ? 'ew-resize' : 'pointer';
                    if (i !== hover) {
                        hover = i;
                        paint();
                    }
                    if (i >= 0) tipAt(i, plan.cuts[i], null);
                    else untip();
                };
                c.onpointerleave = () => {
                    if (drag) return;
                    hover = -1;
                    untip();
                    paint();
                };
                c.onwheel = (e) => wheel(e, c, false);
                // a double-click on a part: that part, closer; again: the whole video
                c.ondblclick = (e) => {
                    if (near(e) >= 0) return;
                    const b = bounds(), k = partAt(timeAt(e)), pad = Math.min(2, (b[k + 1] - b[k]) * 0.03), to = spanOf(b[k] - pad, b[k + 1] + pad);
                    if (zoomed() && Math.abs(left() - to.f) < 0.05 && Math.abs(span() - to.s) < 0.05) setView(L());
                    else showSpan(b[k] - pad, b[k + 1] + pad);
                };
                const nav = q('#edPartsNav');
                if (nav) {
                    nav.onwheel = (e) => wheel(e, nav, true);
                    nav.onpointerdown = (e) => {
                        e.preventDefault();
                        stopPlay();
                        nav.setPointerCapture(e.pointerId);
                        const at = (ev) => clamp((ev.clientX - nav.getBoundingClientRect().left) / nav.clientWidth, 0, 1) * L();
                        const t0 = at(e), inside = t0 >= left() && t0 <= left() + span(), grab = inside ? t0 - left() : span() / 2;
                        zoom.from = clamp(t0 - grab, 0, Math.max(0, L() - span()));
                        paint();
                        nav.onpointermove = (ev) => {
                            zoom.from = clamp(at(ev) - grab, 0, Math.max(0, L() - span()));
                            paint();
                        };
                        nav.onpointerup = nav.onpointercancel = () => {
                            nav.onpointermove = nav.onpointerup = nav.onpointercancel = null;
                        };
                    };
                }
                c.onpointerdown = (e) => {
                    e.preventDefault();
                    stopPlay();
                    c.setPointerCapture(e.pointerId);
                    const i = near(e);
                    if (i < 0) {
                        seekSoon(timeAt(e));
                        c.onpointermove = (ev) => seekSoon(timeAt(ev));
                        c.onpointerup = c.onpointercancel = () => {
                            c.onpointerup = c.onpointercancel = null;
                            wireStrip();
                        };
                        return;
                    }
                    const win = windowOf(i);
                    if (win.lo > win.hi) return;
                    drag = win;
                    // held near an edge of the strip while zoomed: the strip moves along, and the cut with it
                    let edge = 0, last = null;
                    const along = () => {
                        edge = 0;
                        if (!drag || !last || !zoomed()) return;
                        const r = c.getBoundingClientRect(), x = last.clientX - r.left, zone = 24;
                        const over = x < zone ? x - zone : x > r.width - zone ? x - (r.width - zone) : 0;
                        // no further than the cut may go, and a little past it: where it can't go is seen, hatched
                        if (!over || (over > 0 && left() + span() >= drag.hi + span() * 0.15) || (over < 0 && left() <= drag.lo - span() * 0.15)) return;
                        const was = left();
                        panBy((clamp(over, -60, 60) / r.width) * span() * 0.15);
                        if (left() !== was) move(last, true);
                        edge = requestAnimationFrame(along);
                    };
                    const move = (ev, again) => {
                        last = ev;
                        if (!again && !edge) edge = requestAnimationFrame(along);
                        const px = span() / c.clientWidth;
                        const raw = timeAt(ev);
                        let t = clamp(raw, win.lo, win.hi), stuck = false, best = 8 * px;
                        win.edge = raw < win.lo - px ? 'lo' : raw > win.hi + px ? 'hi' : null;
                        for (const p of talk.pauses) {
                            if (p.at >= win.lo && p.at <= win.hi && Math.abs(p.at - t) < best) {
                                best = Math.abs(p.at - t);
                                t = p.at;
                                stuck = true;
                            }
                        }
                        plan.cuts[i] = t;
                        plan.rough[i] = !stuck && talkingAt(talk, t);
                        hand = true;
                        shown();
                        tipAt(i, t, win.edge);
                        seekSoon(t);
                    };
                    paint();
                    tipAt(i, plan.cuts[i], null);
                    seekSoon(plan.cuts[i]);
                    c.onpointermove = move;
                    c.onpointerup = c.onpointercancel = () => {
                        c.onpointerup = c.onpointercancel = null;
                        cancelAnimationFrame(edge);
                        drag = null;
                        hover = -1;
                        untip();
                        form();
                        E.seek(plan.cuts[i]);
                    };
                };
            };

            // ---- the picture: the editor's own, copied; the part numbers drawn over it

            const view = { me: 0, part: null };
            let raf = 0, drawnAt = NaN, numbered = { key: '', p: null }, atPart = -1;
            /** The edit with its part numbers, while the plan stays as it is. */
            const numberedNow = () => {
                if (!lab.on || !plan) return st.p;
                const b = bounds();
                if (b.length < 3) return st.p;
                const key = b.join(',') + '|' + JSON.stringify(lab) + '|' + o.name + '|' + st.p.width + 'x' + st.p.height + '|' + st.p.themeId;
                if (numbered.key !== key || numbered.base !== st.p) numbered = { key, base: st.p, p: P.labelled(st.p, b, lab, o.name) };
                return numbered.p;
            };
            const numbers = (g, pic) => {
                const p = numberedNow();
                if (p === st.p) return;
                const W = st.p.width, H = st.p.height, t = st.time;
                g.setTransform(pic.width / W, 0, 0, pic.height / H, 0, 0);
                for (const item of p.tracks[0].items) {
                    if (!R.isActive(item, t)) continue;
                    try {
                        R.drawText(g, item, t, { width: W, height: H, themeId: st.p.themeId }, { theme: E.theme, logo: E.logo, bounds: null });
                    } catch (e) { /* only a preview */ }
                }
                g.setTransform(1, 0, 0, 1, 0, 0);
            };
            /** Which part the picture is in, under it and in the list. */
            const where = (again) => {
                const el = q('#edPartsNow');
                if (!el) return;
                const b = bounds(), n = b.length - 1, k = partAt(st.time);
                el.textContent = (n > 1 ? 'Part ' + (k + 1) + ' of ' + n + ' · ' : '') + Studio.time(st.time - b[k]) + ' of ' + Studio.time(b[k + 1] - b[k]);
                if (k === atPart && !again) return;
                atPart = k;
                const list = q('#edPartsList');
                if (!list) return;
                list.querySelectorAll(':scope > li').forEach((li, i) => li.classList.toggle('is-at', i === k));
                const li = list.children[k];
                if (li && (li.offsetTop < list.scrollTop || li.offsetTop + li.offsetHeight > list.scrollTop + list.clientHeight)) list.scrollTop = li.offsetTop - list.clientHeight / 2 + li.offsetHeight / 2;
            };
            const tick = () => {
                raf = requestAnimationFrame(tick);
                const pic = q('#edPartsPic');
                if (!pic) return;
                const v = q('#edPartsBump');
                if (!v || v.hidden) {
                    const g = pic.getContext('2d');
                    try {
                        g.drawImage(E.canvas(), 0, 0, pic.width, pic.height);
                    } catch (e) { /* not drawn yet */ }
                    numbers(g, pic);
                }
                if (st.time !== drawnAt) {
                    drawnAt = st.time;
                    if (zoomed() && !drag) {
                        const f = left(), s = span();
                        if (st.time < f || st.time > f + s) zoom.from = clamp(st.time - s * (view.part !== null || st.playing ? 0.05 : 0.5), 0, Math.max(0, L() - s));
                    }
                    paint();
                    where();
                }
                const lc = q('#edPartsLook');
                if (lc && look) {
                    const g = lc.getContext('2d'), W = st.p.width, H = st.p.height;
                    g.setTransform(1, 0, 0, 1, 0, 0);
                    try {
                        g.drawImage(E.canvas(), 0, 0, lc.width, lc.height);
                    } catch (e) { /* not drawn yet */ }
                    g.setTransform(lc.width / W, 0, 0, lc.height / H, 0, 0);
                    try {
                        R.drawText(g, look, (performance.now() / 1000) % 3.6, { width: W, height: H, themeId: st.p.themeId }, { theme: E.theme, logo: E.logo, bounds: null });
                    } catch (e) { /* only a preview */ }
                    g.setTransform(1, 0, 0, 1, 0, 0);
                }
            };
            /** Seeks to where the part number shows, when it is not seen now. */
            const showNumber = () => {
                if (!lab.on || !plan || bounds().length < 3) return;
                const b = bounds(), k = partAt(st.time), seen = lab.when === 'all' ? b[k + 1] - b[k] - 0.5 : FIRST - 0.4;
                if (!(st.time > b[k] + 1 && st.time < b[k] + seen)) E.seek(b[k] + Math.min(1.5, (b[k + 1] - b[k]) / 2));
            };

            // ---- playing: a part as it will be saved (its bumper, the part, its bumper), or on to the end of a part

            const mark = () => {
                const now = view.part;
                box.querySelectorAll('[data-play]').forEach((el) => {
                    const i = Number(el.getAttribute('data-play')), on = i === now;
                    if (el.classList.contains('is-on') === on) return;
                    el.classList.toggle('is-on', on);
                    el.innerHTML = ic(on ? 'pause' : 'play');
                    el.title = on ? 'Stop' : 'Play part ' + (i + 1) + (bumpers() ? ', with its bumpers' : '');
                });
                const p = q('#edPartsPlay'), playing = now !== null;
                if (p && p.classList.contains('is-on') !== playing) {
                    p.classList.toggle('is-on', playing);
                    p.innerHTML = ic(playing ? 'pause' : 'play') + '<span>' + (playing ? 'Pause' : 'Play') + '</span>';
                }
            };
            const stopPlay = () => {
                view.me++;
                view.part = null;
                const v = q('#edPartsBump'), tag = q('#edPartsTag');
                if (v && !v.hidden) {
                    v.pause();
                    v.hidden = true;
                }
                if (tag) tag.hidden = true;
                E.pause();
                mark();
            };
            const playTo = (a, z, me) => new Promise((done) => {
                E.seek(a);
                E.play(z);
                const wait = () => (view.me !== me || !st.playing ? done() : setTimeout(wait, 60));
                setTimeout(wait, 60);
            });
            /** A bumper over the picture, as it will play before or after the part. */
            const bumpPlay = (m, me, say) => new Promise((done) => {
                const v = q('#edPartsBump'), tag = q('#edPartsTag');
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
                const fits = m.width && m.height && Math.abs(m.width / m.height - st.p.width / st.p.height) <= 0.02;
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
                const stopAt = lengthOf(m);
                watch = setInterval(() => {
                    if (view.me !== me || !v.isConnected || v.currentTime >= stopAt - 0.04) end();
                }, 50);
                v.onended = v.onerror = end;
                v.currentTime = 0;
                v.play().catch(end);
            });
            const playPart = async (k) => {
                stopPlay();
                const me = ++view.me, b = bounds(), first = intro(), after = outro();
                view.part = k;
                mark();
                if (first) await bumpPlay(first, me, 'Bumper before part ' + (k + 1));
                if (view.me === me) await playTo(b[k], b[k + 1], me);
                if (view.me === me && after) await bumpPlay(after, me, 'Bumper after part ' + (k + 1));
                if (view.me !== me) return;
                view.part = null;
                mark();
            };
            const playOn = async () => {
                stopPlay();
                const from = st.time >= L() - 0.05 ? 0 : st.time, k = partAt(from), me = ++view.me;
                view.part = k;
                mark();
                await playTo(from, bounds()[k + 1], me);
                if (view.me !== me) return;
                view.part = null;
                mark();
            };

            /** Saving every part, one after another. from: the first part to save (the others are there already). */
            const done = [];
            const run = async (from) => {
                stopPlay();
                cancelAnimationFrame(raf);
                o.name = (q('#edPartsName') ? q('#edPartsName').value : o.name).trim() || ui.fileName();
                keepPrefs();
                let target = null;
                if (canFolder) {
                    if (!folder) await chooseFolder();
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
                const b = bounds(), n = b.length - 1;
                if (lab.on) {
                    const p = lookOf(lab.look);
                    if (p && p.text && p.text.font) await E.loadFont(p.text.font);
                }
                const project = JSON.parse(JSON.stringify(P.labelled(st.p, b, lab, o.name))), env = ui.exportEnv();
                const sizes = X.sizes(project.width, project.height), s = sizes[o.size] || sizes[0];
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
                const place = target ? 'the folder “' + esc(target.dir.name) + '”' : 'your Downloads';
                box.innerHTML = '<div class="ed-done">' + ic(all ? 'circle-check' : 'triangle-alert') + '<h2>' + (all ? (n === 1 ? 'It’s saved' : 'All ' + n + ' parts are saved') : stopped ? 'Stopped' : 'A part was not saved') + '</h2>'
                    + '<p>' + (all ? 'In ' + place + '.' : count ? count + ' of ' + n + ' parts are in ' + place + '.' : 'Nothing was saved.') + '</p></div>'
                    + (failed ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(failed) + '</span></p>' : '')
                    + '<ol class="ed-partlist is-saving">' + lens.map((x, k) => '<li class="is-' + (done[k] ? 'done' : 'wait') + '">' + ic(done[k] ? 'circle-check' : 'film') + '<b>' + esc(done[k] ? done[k].name : 'Part ' + (k + 1)) + '</b><small>' + Studio.time(x) + (done[k] ? ' · ' + Studio.bytes(done[k].file.size) : ' · not saved') + '</small></li>').join('') + '</ol>'
                    + '<div class="ed-acts">' + (all ? '' : '<button type="button" class="ed-btn" data-a="rest">' + ic('repeat') + (count ? 'Save the rest' : 'Try again') + '</button>') + '<span class="sp"></span><button type="button" class="ed-btn is-main" data-close autofocus>Done</button></div>';
            };

            d.addEventListener('click', async (e) => {
                const g = e.target.closest('[data-g] [data-v]'), a = e.target.closest('[data-a]'), pl = e.target.closest('[data-play]'), sk = e.target.closest('[data-seek]');
                if (pl) {
                    const i = Number(pl.getAttribute('data-play'));
                    return view.part === i ? stopPlay() : playPart(i);
                }
                if (sk) {
                    stopPlay();
                    return E.seek(bounds()[Number(sk.getAttribute('data-seek'))]);
                }
                if (g) {
                    const k = g.closest('[data-g]').getAttribute('data-g'), v = g.getAttribute('data-v');
                    if (k === 'kind') o.kind = v;
                    if (k === 'even') o.even = !!v;
                    if (k === 'size') o.size = Number(v);
                    if (k === 'quality') o.quality = v;
                    if (k === 'lwords') lab.words = v;
                    if (k === 'lat') lab.at = v;
                    if (k === 'lwhen') lab.when = v;
                    if (k === 'lsize') lab.size = v;
                    if (k === 'kind' || k === 'even') {
                        o.count = 0;
                        replan();
                    }
                    keepPrefs();
                    form();
                    if (k[0] === 'l') showNumber();
                    return;
                }
                const k = a && a.getAttribute('data-a');
                if (!k) return;
                if (k === 'play') return view.part !== null ? stopPlay() : playOn();
                if (k === 'look') {
                    stopPlay();
                    const v = await chooseLook(lab, Math.max(2, bounds().length - 1), o.name);
                    if (!v) return;
                    lab.look = v;
                    keepPrefs();
                    form();
                    return showNumber();
                }
                if (k === 'tall') {
                    const s = Math.min(st.p.width, st.p.height);
                    E.resize(Math.round(s / 2) * 2, Math.round((s * 16) / 9 / 2) * 2);
                    o.size = 0;
                    ui.toast('success', 'The video is tall now. To fill the frame, select a clip and press Fill, then slide the picture.');
                    return form();
                }
                if (k === 'bump-intro' || k === 'bump-outro') {
                    const which = k.slice(5);
                    stopPlay();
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
                if (k === 'again') {
                    stopPlay();
                    if (!choices) choices = P.choices({ length: L(), most: room(), even: o.even, count: o.count, talk });
                    if (choices.length < 2) return ui.toast('info', 'LemonJuice found no other good way to cut this video: these cuts are its best.');
                    choice = (choice + 1) % choices.length;
                    plan = { cuts: choices[choice].cuts.slice(), rough: choices[choice].rough.slice() };
                    hand = false;
                    form();
                    const strip = q('.ed-strip');
                    if (strip) {
                        strip.classList.remove('is-new');
                        void strip.offsetWidth;
                        strip.classList.add('is-new');
                    }
                    return;
                }
                if (k === 'zoomin' || k === 'zoomout') {
                    stopPlay();
                    return setView(span() * (k === 'zoomin' ? 1 / 1.6 : 1.6));
                }
                if (k === 'zoomall') return setView(L());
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
                clearTimeout(seekTimer);
                cancelAnimationFrame(raf);
                stopPlay();
            });
            replan();
            form();
            raf = requestAnimationFrame(tick);
        }, { wide: true, stay: () => busy });
    };
})();
