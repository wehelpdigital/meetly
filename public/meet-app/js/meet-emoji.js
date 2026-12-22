/**
 * Meetly meeting room: the emoji picker (Meet.emoji). Every emoji in Unicode in the standard categories, with
 * search (names and keywords), "Recently used", a skin tone and the keyboard. Its data (meet-emoji-data.js, made
 * from Unicode's emoji-test.txt) loads the first time the picker opens; emojis this device cannot draw yet (newer
 * than its emoji font, or country flags on Windows) are left out.
 *
 *   Meet.emoji.open(anchorEl, onPick, {title, keepOpen, returnFocus})  opens it (a window in the middle of the screen)
 *   Meet.emoji.toggle(anchorEl, onPick, opts)   the same, or closes it when it is open from anchorEl
 *   Meet.emoji.close()
 *   Meet.emoji.only(text, max)   true when the text is nothing but 1..max emojis (the chat shows those bigger)
 *   Meet.emoji.clip(text)        the first emoji of a text (a reaction), whole even when it is a long sequence
 *
 * onPick(emoji) gets the emoji with the chosen skin tone. A click keeps the picker open (keepOpen, the default) so
 * a few can be picked in a row; Enter in the search picks the first match and closes it. Esc and a click outside
 * close it. The chat form's smiley button (#mtEmojiBtn) is wired here: a pick goes in at the caret of
 * #mtChatInput.
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const esc = Meet.esc || ((v) => String(v).replace(/[&<>"']/g, (c) => '&#' + c.charCodeAt(0) + ';'));
    const SELF = (document.currentScript && document.currentScript.src) || '';

    const CATS = [
        ['recent', 'Recently used', 'bx-time-five'],
        ['smileys', 'Smileys & emotion', 'bx-smile'],
        ['people', 'People & body', 'bx-user'],
        ['nature', 'Animals & nature', 'bx-leaf'],
        ['food', 'Food & drink', 'bx-bowl-hot'],
        ['travel', 'Travel & places', 'bx-car'],
        ['activities', 'Activities', 'bx-football'],
        ['objects', 'Objects', 'bx-bulb'],
        ['symbols', 'Symbols', 'bx-heart'],
        ['flags', 'Flags', 'bx-flag'],
    ];
    const TONES = ['', '\u{1F3FB}', '\u{1F3FC}', '\u{1F3FD}', '\u{1F3FE}', '\u{1F3FF}'];
    const TONE_NAMES = ['No skin tone', 'Light skin tone', 'Medium-light skin tone', 'Medium skin tone', 'Medium-dark skin tone', 'Dark skin tone'];
    const TONE_RE = /[\u{1F3FB}-\u{1F3FF}]/gu;
    const FLAG_RE = /[\u{1F1E6}-\u{1F1FF}\u{E0020}-\u{E007F}]/u;
    const RECENT_KEY = 'meet:emoji-recent', TONE_KEY = 'meet:emoji-tone', RECENT_MAX = 24;
    const ROW_H = 40, CELL_W = 40, MAX_RESULTS = 300;
    const EMOJI_FONT = '"Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", "Twemoji Mozilla", "Android Emoji", sans-serif';

    const store = {
        get(key, fallback) {
            try {
                const v = JSON.parse(localStorage.getItem(key));
                return v === null || v === undefined ? fallback : v;
            } catch (e) {
                return fallback;
            }
        },
        set(key, v) {
            try {
                localStorage.setItem(key, JSON.stringify(v));
            } catch (e) {
                // private mode or full: the picker still works, it just does not remember
            }
        },
    };

    // ------------------------------------------------------------------
    // Text helpers (also used by the chat and the reactions)
    // ------------------------------------------------------------------

    const segmenter = typeof Intl !== 'undefined' && Intl.Segmenter ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null;
    const PICTO_RE = /\p{Extended_Pictographic}|\p{Regional_Indicator}|\u20E3/u;

    /** True when text is nothing but 1..max emojis (spaces between them are fine). */
    function only(text, max) {
        const s = String(text || '').replace(/\s+/g, '');
        if (!s || s.length > 200 || !segmenter) return false;
        let n = 0;
        for (const part of segmenter.segment(s)) {
            if (++n > (max || 3) || !PICTO_RE.test(part.segment)) return false;
        }
        return n > 0;
    }
    /** The first emoji of a text (a reaction from the data channel), never cut in the middle of a sequence. */
    function clip(text) {
        const s = String(text || '');
        if (!segmenter) return Array.from(s).slice(0, 10).join('');
        const first = segmenter.segment(s)[Symbol.iterator]().next().value;
        return first ? Array.from(first.segment).slice(0, 20).join('') : '';
    }

    // ------------------------------------------------------------------
    // What this device can draw: one sample emoji per Unicode emoji version
    // (newest first) and a flag. A colour emoji keeps its own colours
    // whatever the fill colour; a missing one is a box in the fill colour,
    // and a sequence the font cannot join is drawn as several emojis.
    // ------------------------------------------------------------------

    let probe = null, probeW = 0;
    function canDraw(e) {
        if (!probe) {
            const c = document.createElement('canvas');
            c.width = c.height = 32;
            probe = c.getContext('2d', { willReadFrequently: true });
            probe.font = '24px ' + EMOJI_FONT;
            probe.textBaseline = 'top';
            probeW = probe.measureText('\u{1F600}').width;
        }
        if (!probeW || probe.measureText(e).width > probeW * 1.45) return false;
        const draw = (colour) => {
            probe.clearRect(0, 0, 32, 32);
            probe.fillStyle = colour;
            probe.fillText(e, 0, 2);
            return probe.getImageData(0, 0, 32, 32).data;
        };
        const a = draw('#f00'), b = draw('#00f');
        let seen = 0;
        for (let i = 0; i < a.length; i += 4) {
            if (a[i + 3] < 40) continue;
            seen++;
            if (Math.abs(a[i] - b[i]) > 64 || Math.abs(a[i + 2] - b[i + 2]) > 64) return false;
        }
        return seen > 8;
    }
    function deviceSupport(raw) {
        const all = { maxV: raw.v.length - 1, flags: true };
        try {
            // a browser that blurs canvas reads (anti-fingerprinting) cannot be asked: show up to Emoji 15.0
            if (!canDraw('\u{1F600}')) return { maxV: Math.max(0, raw.v.indexOf('15.0')), flags: true };
            let maxV = 0;
            for (let i = raw.v.length - 1; i >= 0; i--) {
                if (parseFloat(raw.v[i]) < 11 || canDraw(raw.s[i])) {
                    maxV = i;
                    break;
                }
            }
            return { maxV, flags: canDraw('\u{1F1F5}\u{1F1ED}') };
        } catch (e) {
            return all;
        }
    }

    // ------------------------------------------------------------------
    // Data: loaded on first open (its URL is in <meta name="meet-emoji-data">)
    // ------------------------------------------------------------------

    let DB = null, dataPromise = null;
    function dataUrl() {
        const meta = document.querySelector('meta[name="meet-emoji-data"]');
        if (meta && meta.content) return meta.content;
        return SELF.replace(/meet-emoji\.js(\?[^#]*)?$/, 'meet-emoji-data.js');
    }
    function loadData() {
        if (DB) return Promise.resolve(DB);
        if (!dataPromise) {
            dataPromise = new Promise((resolve, reject) => {
                if (Meet.emojiData) return resolve(Meet.emojiData);
                const s = document.createElement('script');
                s.src = dataUrl();
                s.async = true;
                s.onload = () => (Meet.emojiData ? resolve(Meet.emojiData) : reject(new Error('empty')));
                s.onerror = () => {
                    s.remove();
                    reject(new Error('The emojis did not load.'));
                };
                document.head.appendChild(s);
            }).then((raw) => (DB = parse(raw))).catch((err) => {
                dataPromise = null; // try again on the next open
                throw err;
            });
        }
        return dataPromise;
    }
    const norm = (s) => ' ' + String(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036F]/g, '').replace(/[\u2019']/g, '').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
    function parse(raw) {
        const can = deviceSupport(raw);
        const all = [], byKey = new Map(), cats = {};
        for (const [id, str] of raw.g) {
            const list = cats[id] = [];
            for (const line of str.split('~')) {
                const f = line.split('|');
                if (parseInt(f[3], 36) > can.maxV || (!can.flags && FLAG_RE.test(f[0]))) continue;
                // name and k: the words with a space before and after each, for whole-word and word-start matches
                const rec = { i: all.length, e: f[0], n: f[1], name: norm(f[1]) + ' ', k: norm(f[1] + ' ' + f[2].replace(/;/g, ' ')) + ' ' };
                if (f[4] && parseInt(f[4].charAt(0), 36) <= can.maxV) rec.t = f[4].slice(1) || 1;
                all.push(rec);
                list.push(rec);
                byKey.set(rec.e.replace(/\uFE0F/g, ''), rec);
            }
        }
        return { all, byKey, cats };
    }
    /** The emoji with a skin tone (1..5) when it takes one. */
    function toned(rec, tone) {
        if (!tone || !rec.t) return rec.e;
        if (rec.t !== 1) return rec.t.replace(/\u{1F3FB}/gu, TONES[tone]);
        const cps = Array.from(rec.e);
        const first = cps.shift();
        if (cps[0] === '\uFE0F') cps.shift();
        return first + TONES[tone] + cps.join('');
    }
    const recOf = (e) => (DB ? DB.byKey.get(e.replace(TONE_RE, '').replace(/\uFE0F/g, '')) : null);
    const label = (s) => s.charAt(0).toUpperCase() + s.slice(1);

    // ------------------------------------------------------------------
    // The picker
    // ------------------------------------------------------------------

    const touch = () => !!Meet.mobile || (window.matchMedia && matchMedia('(hover: none) and (pointer: coarse)').matches);
    let el = null, ui = null, io = null;
    const st = { open: false, anchor: null, onPick: null, opts: {}, tone: Math.min(5, Math.max(0, parseInt(store.get(TONE_KEY, 0), 10) || 0)), cols: 8, query: '', justClosed: null };

    function build() {
        el = document.createElement('div');
        el.className = 'mt-emoji';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-label', 'Emojis');
        el.hidden = true;
        el.innerHTML = '<div class="mt-emo-top">'
            + '<label class="mt-emo-search"><i class="bx bx-search" aria-hidden="true"></i><input type="search" class="mt-emo-q" placeholder="Search emojis" aria-label="Search emojis" autocomplete="off" enterkeyhint="done" spellcheck="false"></label>'
            + '<button type="button" class="mt-emo-tone" aria-haspopup="true" aria-expanded="false"></button>'
            + '<div class="mt-emo-tones" role="radiogroup" aria-label="Skin tone" hidden>'
            + TONES.map((t, i) => '<button type="button" role="radio" data-tone="' + i + '" title="' + TONE_NAMES[i] + '" aria-label="' + TONE_NAMES[i] + '">\u270B' + t + '</button>').join('')
            + '</div></div>'
            + '<nav class="mt-emo-tabs" aria-label="Emoji categories">'
            + CATS.map(([id, name, icon]) => '<button type="button" data-cat="' + id + '" title="' + esc(name) + '" aria-label="' + esc(name) + '"><i class="bx ' + icon + '" aria-hidden="true"></i></button>').join('')
            + '</nav>'
            + '<div class="mt-emo-list" tabindex="-1"><div class="mt-emo-secs"></div><div class="mt-emo-results" hidden></div></div>'
            + '<div class="mt-emo-foot" aria-hidden="true"><span class="mt-emo-big"></span><span class="mt-emo-name"></span></div>';
        document.body.appendChild(el);
        ui = {
            q: el.querySelector('.mt-emo-q'),
            tone: el.querySelector('.mt-emo-tone'),
            tones: el.querySelector('.mt-emo-tones'),
            tabs: el.querySelector('.mt-emo-tabs'),
            list: el.querySelector('.mt-emo-list'),
            secs: el.querySelector('.mt-emo-secs'),
            results: el.querySelector('.mt-emo-results'),
            big: el.querySelector('.mt-emo-big'),
            name: el.querySelector('.mt-emo-name'),
        };
        showTone();

        el.addEventListener('click', onClick);
        el.addEventListener('keydown', onKey);
        el.addEventListener('pointerover', (e) => preview(e.target.closest('.mt-emo')));
        el.addEventListener('focusin', (e) => preview(e.target.closest('.mt-emo')));
        // keep the chat box's caret: clicking an emoji must not take the focus away from it first
        el.addEventListener('mousedown', (e) => {
            if (e.target.closest('.mt-emo, .mt-emo-tabs button, .mt-emo-tones button') && document.activeElement !== ui.q) e.preventDefault();
        });
        let queued = 0;
        ui.q.addEventListener('input', () => {
            cancelAnimationFrame(queued);
            queued = requestAnimationFrame(search);
        });
        let ticking = false;
        ui.list.addEventListener('scroll', () => {
            if (ticking) return;
            ticking = true;
            requestAnimationFrame(() => {
                ticking = false;
                markTab();
            });
        }, { passive: true });
        if ('IntersectionObserver' in window) {
            io = new IntersectionObserver((entries) => {
                for (const en of entries) if (en.isIntersecting) fill(en.target);
            }, { root: ui.list, rootMargin: '320px 0px' });
        }
    }

    function showTone() {
        ui.tone.textContent = '\u270B' + TONES[st.tone];
        ui.tone.title = 'Skin tone: ' + TONE_NAMES[st.tone].replace(' skin tone', '').toLowerCase();
        ui.tone.setAttribute('aria-label', ui.tone.title);
        ui.tones.querySelectorAll('[data-tone]').forEach((b) => b.setAttribute('aria-checked', String(+b.dataset.tone === st.tone)));
    }
    function setTone(t) {
        st.tone = t;
        store.set(TONE_KEY, t);
        showTone();
        toggleTones(false);
        if (!DB) return;
        el.querySelectorAll('.mt-emo[data-t]').forEach((b) => (b.textContent = toned(DB.all[+b.dataset.i], t)));
    }
    function toggleTones(open) {
        ui.tones.hidden = !open;
        ui.tone.setAttribute('aria-expanded', String(open));
        if (open) {
            const cur = ui.tones.querySelector('[aria-checked="true"]');
            if (cur) cur.focus();
        }
    }

    // tabindex -1: Tab does not walk through ~1,900 buttons; the arrow keys move between them (Down from the search)
    const btnHtml = (rec) => '<button type="button" class="mt-emo" tabindex="-1" data-i="' + rec.i + '"' + (rec.t ? ' data-t' : '') + ' aria-label="' + esc(rec.n) + '">' + toned(rec, st.tone) + '</button>';
    const recentHtml = (e) => {
        const rec = recOf(e);
        return '<button type="button" class="mt-emo" tabindex="-1" aria-label="' + esc(rec ? rec.n : e) + '">' + esc(e) + '</button>';
    };
    function recents() {
        const list = store.get(RECENT_KEY, []);
        return Array.isArray(list) ? list.filter((e) => typeof e === 'string' && e && recOf(e)).slice(0, RECENT_MAX) : [];
    }
    function remember(e) {
        const list = store.get(RECENT_KEY, []);
        store.set(RECENT_KEY, [e].concat((Array.isArray(list) ? list : []).filter((x) => x !== e)).slice(0, RECENT_MAX));
    }

    /** The categories, each a grid that is drawn when it scrolls near (its height is set beforehand). */
    function render() {
        if (io) io.disconnect();
        const rec = recents();
        let html = '';
        for (const [id, name] of CATS) {
            const n = id === 'recent' ? rec.length : (DB.cats[id] || []).length;
            if (!n) continue;
            html += '<section class="mt-emo-sec" data-sec="' + id + '"><h6 class="mt-emo-h">' + esc(name) + '</h6>'
                + '<div class="mt-emo-grid" role="group" aria-label="' + esc(name) + '" data-n="' + n + '"></div></section>';
        }
        ui.secs.innerHTML = html;
        ui.tabs.querySelectorAll('[data-cat]').forEach((b) => (b.hidden = !ui.secs.querySelector('[data-sec="' + b.dataset.cat + '"]')));
        sizeGrids();
        const grids = ui.secs.querySelectorAll('.mt-emo-grid');
        grids.forEach((g, i) => {
            if (i < 2) fill(g);
            else if (io) io.observe(g);
            else fill(g);
        });
        markTab();
    }
    function sizeGrids() {
        ui.secs.querySelectorAll('.mt-emo-grid:not([data-done])').forEach((g) => (g.style.height = Math.ceil(+g.dataset.n / st.cols) * ROW_H + 'px'));
    }
    function fill(grid) {
        if (!grid || grid.dataset.done) return;
        grid.dataset.done = '1';
        if (io) io.unobserve(grid);
        const id = grid.parentElement.dataset.sec;
        grid.innerHTML = id === 'recent' ? recents().map(recentHtml).join('') : DB.cats[id].map(btnHtml).join('');
        grid.style.height = '';
    }
    function markTab() {
        if (!ui.results.hidden) return;
        const top = ui.list.scrollTop + 12;
        const atEnd = ui.list.scrollTop > 0 && ui.list.scrollTop + ui.list.clientHeight >= ui.list.scrollHeight - 2;
        let cur = null;
        for (const s of ui.secs.children) {
            // scrolled to the end: the last category (too short to reach the top) is the one shown
            if (atEnd || s.offsetTop - ui.secs.offsetTop <= top) cur = s.dataset.sec;
            else break;
        }
        ui.tabs.querySelectorAll('[data-cat]').forEach((b) => b.classList.toggle('mt-on', b.dataset.cat === cur));
    }
    function jump(id) {
        if (ui.q.value) {
            ui.q.value = '';
            search();
        }
        const sec = ui.secs.querySelector('[data-sec="' + id + '"]');
        if (!sec) return;
        fill(sec.querySelector('.mt-emo-grid'));
        ui.list.scrollTop = sec.offsetTop - ui.secs.offsetTop;
        markTab();
    }

    function search() {
        if (!DB) return;
        const q = norm(ui.q.value).trim();
        st.query = q;
        ui.results.hidden = !q;
        ui.secs.hidden = !!q;
        if (!q) {
            ui.results.innerHTML = '';
            markTab();
            return;
        }
        ui.tabs.querySelectorAll('.mt-on').forEach((b) => b.classList.remove('mt-on'));
        const words = q.split(' '), whole = ' ' + q + ' ';
        const hits = [];
        for (const rec of DB.all) {
            if (!words.every((w) => rec.k.indexOf(' ' + w) >= 0)) continue;
            // the best first: the name is the word(s), then a whole word or keyword ("lol"), then the name starts
            // with it, then a word of the name does, then a keyword does
            const score = rec.name.indexOf(whole) === 0 ? 0 : rec.k.indexOf(whole) >= 0 ? 1 : rec.name.indexOf(' ' + q) === 0 ? 2 : rec.name.indexOf(' ' + words[0]) >= 0 ? 3 : 4;
            hits.push([score, rec]);
        }
        hits.sort((a, b) => a[0] - b[0] || a[1].i - b[1].i);
        ui.list.scrollTop = 0;
        ui.results.innerHTML = hits.length
            ? '<h6 class="mt-emo-h">Search results</h6><div class="mt-emo-grid" role="group" aria-label="Search results">' + hits.slice(0, MAX_RESULTS).map((h) => btnHtml(h[1])).join('') + '</div>'
                + (hits.length > MAX_RESULTS ? '<p class="mt-emo-msg">Keep typing to see more.</p>' : '')
            : '<p class="mt-emo-msg">No emojis match \u201C' + esc(ui.q.value.trim()) + '\u201D.</p>';
        preview(ui.results.querySelector('.mt-emo'));
    }

    function preview(btn) {
        if (!btn || !el.contains(btn)) return;
        ui.big.textContent = btn.textContent;
        ui.name.textContent = label(btn.getAttribute('aria-label') || '');
    }
    function idlePreview() {
        ui.big.textContent = '\u270B' + TONES[st.tone];
        ui.name.textContent = st.opts.title || 'Pick an emoji';
    }

    function pick(btn, closeAfter) {
        const e = btn.textContent;
        if (!e) return;
        remember(e);
        const fn = st.onPick;
        if (closeAfter || st.opts.keepOpen === false) close(true);
        if (fn) fn(e);
    }

    function onClick(e) {
        const t = e.target;
        const emo = t.closest('.mt-emo');
        if (emo) return pick(emo, false);
        const tab = t.closest('[data-cat]');
        if (tab) return jump(tab.dataset.cat);
        const tone = t.closest('[data-tone]');
        if (tone) {
            setTone(+tone.dataset.tone);
            ui.tone.focus();
            return;
        }
        if (t.closest('.mt-emo-tone')) return toggleTones(ui.tones.hidden);
        if (t.closest('[data-emo-retry]')) return show();
        if (!t.closest('.mt-emo-tones')) toggleTones(false);
    }

    function gridAfter(grid, step) {
        if (grid.parentElement.parentElement !== ui.secs) return null; // search results: one grid
        let sec = grid.parentElement;
        while ((sec = step > 0 ? sec.nextElementSibling : sec.previousElementSibling)) {
            const g = sec.querySelector('.mt-emo-grid');
            if (g && g.dataset.n !== '0') {
                fill(g);
                return g;
            }
        }
        return null;
    }
    function moveFrom(btn, key) {
        const grid = btn.parentElement, items = grid.children, i = Array.prototype.indexOf.call(items, btn), cols = st.cols;
        if (key === 'ArrowRight') return items[i + 1] || (gridAfter(grid, 1) || {}).firstElementChild;
        if (key === 'ArrowLeft') return items[i - 1] || (gridAfter(grid, -1) || {}).lastElementChild;
        if (key === 'ArrowDown') {
            if (items[i + cols]) return items[i + cols];
            if (Math.floor(i / cols) < Math.floor((items.length - 1) / cols)) return items[items.length - 1];
            const g = gridAfter(grid, 1);
            return g ? g.children[Math.min(i % cols, g.children.length - 1)] : null;
        }
        if (key === 'ArrowUp') {
            if (i - cols >= 0) return items[i - cols];
            const g = gridAfter(grid, -1);
            if (!g) return ui.q;
            const n = g.children.length, start = Math.floor((n - 1) / cols) * cols;
            return g.children[Math.min(start + (i % cols), n - 1)];
        }
        return null;
    }
    function onKey(e) {
        const t = e.target;
        if (e.key === 'Escape') return; // the window handler closes it
        if (t === ui.q) {
            // typed or pasted a moment ago (the search waits for the next frame): search now
            if ((e.key === 'Enter' || e.key === 'ArrowDown') && DB && norm(ui.q.value).trim() !== st.query) search();
            if (e.key === 'Enter') {
                e.preventDefault();
                const first = st.query && el.querySelector('.mt-emo-results .mt-emo');
                if (first) pick(first, true);
            } else if (e.key === 'ArrowDown') {
                const first = el.querySelector((st.query ? '.mt-emo-results' : '.mt-emo-secs') + ' .mt-emo');
                if (first) {
                    e.preventDefault();
                    first.focus();
                }
            }
            e.stopPropagation(); // the room's shortcut keys (M, V, H, C) are for the room
            return;
        }
        const emo = t.closest && t.closest('.mt-emo');
        if (emo && /^Arrow/.test(e.key)) {
            const next = moveFrom(emo, e.key);
            if (next) {
                e.preventDefault();
                next.focus();
                if (next !== ui.q) next.scrollIntoView({ block: 'nearest' });
            }
        } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && e.key !== ' ') {
            ui.q.focus(); // typing on an emoji starts a search (the letter lands in the box)
        }
        e.stopPropagation();
    }
    function onWindowKey(e) {
        if (!st.open || e.key !== 'Escape') return;
        e.preventDefault();
        e.stopPropagation();
        if (!ui.tones.hidden) {
            toggleTones(false);
            ui.tone.focus();
            return;
        }
        close(true);
    }
    function onOutside(e) {
        // the dimmed page around it counts as the picker itself (its backdrop): there, by where it is
        const r = el.getBoundingClientRect();
        const beside = e.target === el && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom);
        if (!st.open || (el.contains(e.target) && !beside)) return;
        const hitAnchor = st.anchor && st.anchor.contains(e.target);
        st.justClosed = hitAnchor ? { anchor: st.anchor, at: performance.now() } : null;
        close(false);
    }
    let placing = 0;
    function onResize() {
        cancelAnimationFrame(placing);
        placing = requestAnimationFrame(() => st.open && place());
    }

    /**
     * Size and position: a window in the middle of the screen over the dimmed page, a sheet from the bottom on a
     * phone (above its keyboard), never a box hanging off its button. It is shown in the page's top layer (a
     * popover), so a menu it was opened from, a panel or full screen never covers it.
     */
    function place() {
        const a = st.anchor;
        if (!a || !a.isConnected) return close(false);
        const vv = window.visualViewport;
        const vw = window.innerWidth, vh = vv ? Math.min(window.innerHeight, vv.height + vv.offsetTop) : window.innerHeight;
        const phone = vw <= 640;
        const w = phone ? vw : Math.min(400, vw - 32);
        el.classList.toggle('is-sheet', phone);
        el.style.width = w + 'px';
        const cols = Math.max(5, Math.floor((ui.list.clientWidth - 12) / CELL_W));
        el.style.setProperty('--emo-cols', cols);
        if (cols !== st.cols) {
            st.cols = cols;
            if (DB) sizeGrids();
        }
        const h = phone ? Math.min(Math.round(vh * 0.7), 460) : Math.min(470, vh - 32);
        el.style.height = h + 'px';
        el.style.left = (phone ? 0 : Math.round((vw - w) / 2)) + 'px';
        el.style.top = (phone ? vh - h : Math.round((vh - h) / 2)) + 'px';
    }

    function show() {
        ui.list.scrollTop = 0;
        ui.q.value = '';
        st.query = '';
        ui.results.hidden = true;
        ui.results.innerHTML = '';
        ui.secs.hidden = false;
        if (DB) {
            render();
            return;
        }
        ui.secs.innerHTML = '<p class="mt-emo-msg"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i> Loading emojis\u2026</p>';
        loadData().then(() => st.open && (render(), place())).catch(() => {
            if (st.open) ui.secs.innerHTML = '<p class="mt-emo-msg">The emojis did not load. <button type="button" class="btn btn-outline-light btn-sm" data-emo-retry>Try again</button></p>';
        });
    }

    function open(anchor, onPick, opts) {
        if (!el) build();
        if (st.open) close(false);
        st.open = true;
        st.anchor = anchor;
        st.onPick = onPick;
        st.opts = opts || {};
        el.hidden = false;
        if (typeof el.showPopover === 'function') {
            if (!el.hasAttribute('popover')) el.setAttribute('popover', 'manual');
            if (!el.matches(':popover-open')) el.showPopover();
        }
        toggleTones(false);
        idlePreview();
        if (anchor) anchor.setAttribute('aria-expanded', 'true');
        place();
        show();
        place();
        window.addEventListener('keydown', onWindowKey, true);
        document.addEventListener('pointerdown', onOutside, true);
        window.addEventListener('resize', onResize);
        if (window.visualViewport) visualViewport.addEventListener('resize', onResize);
        // a phone would cover the picker with its keyboard: only a computer starts in the search box
        if (!touch()) setTimeout(() => st.open && ui.q.focus({ preventScroll: true }), 0);
        else ui.list.focus({ preventScroll: true });
    }
    function close(returnFocus) {
        if (!st.open) return;
        st.open = false;
        if (typeof el.hidePopover === 'function' && el.matches(':popover-open')) el.hidePopover();
        el.hidden = true;
        window.removeEventListener('keydown', onWindowKey, true);
        document.removeEventListener('pointerdown', onOutside, true);
        window.removeEventListener('resize', onResize);
        if (window.visualViewport) visualViewport.removeEventListener('resize', onResize);
        if (st.anchor) st.anchor.setAttribute('aria-expanded', 'false');
        const back = st.opts.returnFocus || st.anchor;
        if (returnFocus && back && back.isConnected && !touch()) back.focus({ preventScroll: true });
        st.onPick = null;
    }
    function toggle(anchor, onPick, opts) {
        if (st.open && st.anchor === anchor) return close(true);
        const jc = st.justClosed;
        st.justClosed = null;
        if (jc && jc.anchor === anchor && performance.now() - jc.at < 600) return; // that click closed it
        open(anchor, onPick, opts);
    }

    Meet.emoji = { open, close, toggle, only, clip, isOpen: () => st.open, load: loadData };

    // ------------------------------------------------------------------
    // The chat box: a pick goes in at the caret
    // ------------------------------------------------------------------

    function insertAtCaret(input, text) {
        const v = input.value;
        let a = input.selectionStart, b = input.selectionEnd;
        if (a === null || a === undefined) a = b = v.length;
        const max = input.maxLength > 0 ? input.maxLength : Infinity;
        if (v.length - (b - a) + text.length > max) {
            if (Meet.toast) Meet.toast('info', 'The message is as long as it can be.');
            return;
        }
        input.setRangeText(text, a, b, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
        if (!touch()) input.focus({ preventScroll: true });
    }
    function wireChat() {
        const btn = document.getElementById('mtEmojiBtn'), input = document.getElementById('mtChatInput');
        if (!btn || !input) return;
        // the chat box keeps its caret (and a phone's keyboard does not jump) while the picker opens
        btn.addEventListener('mousedown', (e) => e.preventDefault());
        btn.addEventListener('click', () => {
            if (touch()) input.blur();
            toggle(btn, (e) => insertAtCaret(input, e), { title: 'Add to your message', returnFocus: input });
        });
        // warm the data up when the mouse comes near, so the first open is instant
        btn.addEventListener('pointerenter', () => loadData().catch(() => null), { once: true });
        const form = document.getElementById('mtChatForm');
        if (form) form.addEventListener('submit', () => close(false));
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', wireChat);
    else wireChat();
})();
