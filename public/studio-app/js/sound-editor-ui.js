/*
 * LemonJuice sound editor: the page (window.SOUND_EDITOR from resources/views/sounds/editor.blade.php).
 * The start screen (projects kept in this browser), the bars, the timeline (one canvas for the waves, the
 * track heads beside it), the side panel (Effects, Create, Record, Clip), the windows (Save, Save to My
 * sounds, My sounds, the microphone, help) and the keyboard. The project itself is sound-editor.js.
 *
 * No dropdowns: every choice is a row of buttons or opens as a window.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = window.SoundDSP;
    const S = window.SoundEditor;
    const st = S.st;
    const C = window.SOUND_EDITOR || { routes: {} };
    const ICONS = window.SOUND_ICONS || {};
    const RATE = S.RATE;
    const esc = Studio.esc;
    const $ = (id) => document.getElementById(id);
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const ic = (name, cls) => '<svg class="ic' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || '') + '</svg>';
    const TH = 104; // a track's height (px)
    const BAR = 17; // a clip's top bar, where it is dragged
    const MINZ = 1.5, MAXZ = 24000; // pixels a second
    const COLORS = [['#ffd43b', '#fff3b0'], ['#38bdf8', '#c7ecfd'], ['#a78bfa', '#e1dafe'], ['#fb923c', '#fed7aa'], ['#34d399', '#c2f5df'], ['#f472b6', '#fbd0e8']];
    const ui = {};
    let dirty = true;
    const need = () => { dirty = true; };

    /** 75.25 → "1:15.25" */
    function fmt(t, d) {
        d = d === undefined ? 2 : d;
        const k = Math.pow(10, d);
        t = Math.round(Math.max(0, t) * k) / k;
        const m = Math.floor(t / 60), s = t - m * 60;
        return m + ':' + (s < 10 ? '0' : '') + s.toFixed(d);
    }
    const secs = (t) => (t < 10 ? t.toFixed(2) : t < 60 ? t.toFixed(1) : fmt(t, 0)) + (t < 60 ? ' s' : '');
    const dbText = (g) => { const v = D.gainToDb(g); return !isFinite(v) ? '−∞ dB' : (v > 0.05 ? '+' : '') + v.toFixed(1) + ' dB'; };
    function rgba(hex, a) {
        const n = parseInt(hex.slice(1), 16);
        return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    }
    const safeName = (n) => String(n || '').replace(/[\\/:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 100) || 'sound';

    // ------------------------------------------------------------------
    // Notes and windows
    // ------------------------------------------------------------------

    ui.toast = function (type, text) {
        const box = $('seToasts');
        if (!box) return;
        const el = document.createElement('div');
        el.className = 'se-toast is-' + type;
        el.innerHTML = ic({ success: 'circle-check', error: 'circle-alert', warning: 'triangle-alert' }[type] || 'info') + '<span>' + esc(text) + '</span>';
        box.appendChild(el);
        while (box.children.length > 3) box.firstChild.remove();
        setTimeout(() => el.classList.add('is-gone'), type === 'error' ? 9000 : 4500);
        setTimeout(() => el.remove(), type === 'error' ? 9400 : 4900);
    };
    Studio.toast = (type, message) => ui.toast(type === 'info' ? 'info' : type, message);

    /** A window over the page. build(el, close) fills it; resolves with what close() was given. */
    ui.dialog = function (html, build, opts) {
        return new Promise((resolve) => {
            const d = document.createElement('dialog');
            d.className = 'se-dlg' + (opts && opts.wide ? ' is-wide' : '');
            d.innerHTML = html;
            document.body.appendChild(d);
            let value = null;
            const close = (v) => {
                value = v === undefined ? null : v;
                d.close();
            };
            d.addEventListener('close', () => {
                d.remove();
                if (opts && opts.onclose) opts.onclose();
                resolve(value);
            });
            d.addEventListener('cancel', (e) => { if (opts && opts.stay && opts.stay()) e.preventDefault(); });
            d.addEventListener('click', (e) => {
                if (e.target.closest('[data-close]')) close(null);
                else if (e.target === d && !(opts && opts.stay && opts.stay())) close(null); // a click beside it
            });
            d.addEventListener('keydown', (e) => e.stopPropagation());
            if (build) build(d, close);
            d.showModal();
            const first = d.querySelector('[autofocus]');
            if (first) first.focus();
        });
    };
    const head = (title) => '<div class="se-dhead"><h2>' + esc(title) + '</h2><button type="button" class="se-t" data-close aria-label="Close (Esc)" title="Close (Esc)">' + ic('x') + '</button></div>';
    ui.confirm = (o) => ui.dialog(head(o.title) + (o.body ? '<p>' + esc(o.body) + '</p>' : '') + '<div class="se-acts"><button type="button" class="se-btn" data-close>' + esc(o.no || 'Cancel') + '</button><button type="button" class="se-btn ' + (o.danger ? 'is-red' : 'is-main') + '" data-yes autofocus>' + esc(o.ok || 'OK') + '</button></div>',
        (d, close) => (d.querySelector('[data-yes]').onclick = () => close(true))).then((v) => !!v);
    ui.ask = (o) => ui.dialog('<form method="dialog">' + head(o.title) + (o.body ? '<p>' + esc(o.body) + '</p>' : '') + '<input class="se-in" type="' + (o.type || 'text') + '" maxlength="' + (o.max || 120) + '" value="' + esc(o.value || '') + '"' + (o.step ? ' step="' + o.step + '" min="' + o.min + '" max="' + o.maxValue + '"' : '') + ' autofocus><div class="se-acts"><button type="button" class="se-btn" data-close>Cancel</button><button type="submit" class="se-btn is-main">' + esc(o.ok || 'OK') + '</button></div></form>', (d, close) => {
        const i = d.querySelector('input');
        i.select();
        d.querySelector('form').onsubmit = (e) => {
            e.preventDefault();
            close(i.value);
        };
    });
    /** A window of choices (a list of buttons): resolves with the value of the one pressed. */
    ui.choose = (title, list, current) => ui.dialog(head(title) + '<div class="se-choices">' + list.map((x, i) => '<button type="button" data-i="' + i + '" class="' + (x.value === current ? 'is-on' : '') + '">' + (x.icon ? ic(x.icon) : '') + '<span>' + esc(x.label) + (x.note ? '<small>' + esc(x.note) + '</small>' : '') + '</span>' + (x.value === current ? ic('check') : '') + '</button>').join('') + '</div>', (d, close) => {
        d.querySelector('.se-choices').onclick = (e) => {
            const b = e.target.closest('[data-i]');
            if (b) close(list[Number(b.getAttribute('data-i'))].value);
        };
    });

    /** Waiting, over the whole page. */
    function wait(text) {
        const el = $('seWait');
        el.hidden = !text;
        if (text) el.innerHTML = '<div>' + ic('loader-circle', 'spin') + '<p>' + esc(text) + '</p></div>';
    }
    async function busy(text, fn) {
        wait(text);
        await Studio.sleep(30);
        try {
            return await fn();
        } catch (e) {
            console.error(e);
            ui.toast('error', e && e.message ? e.message : String(e));
            return null;
        } finally {
            wait(null);
        }
    }

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    // a phone, or a tablet held upright (sound-editor.css, the same test): the timeline fills the screen and a tab's
    // panel opens over it as a sheet
    const stacked = matchMedia('(max-width: 760px), (max-width: 1100px) and (orientation: portrait)');
    let sheet = false;
    function openSheet(on) {
        sheet = !!on;
        $('se').classList.toggle('is-sheet', sheet);
    }

    const btn = (id, icon, label, title, cls) => '<button type="button" id="' + id + '" class="' + (cls || 'se-t') + '" title="' + esc(title || label) + '"' + (label ? '' : ' aria-label="' + esc(title) + '"') + '>' + ic(icon) + (label ? '<span>' + esc(label) + '</span>' : '') + '</button>';

    function build() {
        $('se').innerHTML = '<header class="se-top">' + btn('seProjects', 'audio-lines', 'Sounds', 'Your sounds on this device, or a new one', 'se-t se-home')
            + '<input id="seName" class="se-name" maxlength="120" aria-label="Name of the sound" spellcheck="false"><span id="seSaved" class="se-saved" role="status"></span><span class="sp"></span>'
            + btn('seUndo', 'undo-2', '', 'Undo (Ctrl Z)') + btn('seRedo', 'redo-2', '', 'Redo (Ctrl Y)') + '<i class="bar"></i>'
            + btn('seOpen', 'folder-open', 'Open', 'Add a sound or video from your computer') + btn('seLib', 'library', 'My sounds', 'The sounds saved to your LemonJuice library') + btn('seHelp', 'info', 'Help', 'How it works, and the keys')
            + btn('seToLib', 'upload', 'Save to My sounds', 'Save it to your library, for the sound board in meetings and the video editor', 'se-btn') + btn('seExport', 'download', 'Save sound', 'Save it to your computer as a sound file', 'se-btn is-main') + '</header>'
            + '<div class="se-bar" id="seBar">'
            + btn('seHome', 'skip-back', '', 'To the start (Home)') + btn('sePlay', 'play', '', 'Play (Space)', 'se-play') + btn('seStop', 'square', '', 'Stop') + btn('seRec', 'circle', '', 'Record (R)', 'se-t se-recbtn') + btn('seLoop', 'repeat', '', 'Play the picked part again and again (L)')
            + '<span class="se-time" id="seTime">0:00.00</span><span class="se-selinfo" id="seSelInfo"></span><i class="bar"></i>'
            + btn('seCut', 'scissors', '', 'Cut (Ctrl X)') + btn('seCopy', 'copy', '', 'Copy (Ctrl C)') + btn('sePaste', 'clipboard-paste', '', 'Paste at the playhead (Ctrl V)') + btn('seDel', 'trash-2', '', 'Delete (Del)') + '<i class="bar"></i>'
            + btn('seSplit', 'square-split-horizontal', 'Split', 'Cut the clip in two at the playhead (S)') + btn('seDup', 'copy-plus', '', 'Duplicate (Ctrl D)') + btn('seKeep', 'maximize-2', 'Keep only', 'Keep only the picked part (Ctrl T)') + btn('seSilence', 'volume-x', 'Silence', 'Make the picked part silent (Ctrl L)') + btn('seInsert', 'move-horizontal', '', 'Insert silence at the playhead')
            + '<span class="sp"></span>' + btn('seSnap', 'magnet', '', 'Stick to edges when dragging') + btn('seZoomOut', 'zoom-out', '', 'See more (−)') + '<input type="range" id="seZoom" min="0" max="1000" value="400" aria-label="Zoom">' + btn('seZoomIn', 'zoom-in', '', 'See closer (+)') + btn('seFit', 'move-horizontal', 'All', 'The whole sound in view')
            + '<i class="bar"></i><label class="se-master" title="Master volume">' + ic('volume-2') + '<input type="range" id="seMaster" min="-36" max="12" step="0.5" value="0" aria-label="Master volume"><span class="se-mmeter" aria-hidden="true"><i id="seML"></i><i id="seMR"></i></span></label></div>'
            + '<div class="se-main"><section class="se-tl" aria-label="Timeline">'
            + '<div class="se-rulerrow"><div class="se-corner">' + btn('seAddTrack', 'plus', 'Track', 'Add an empty track', 'se-t is-small') + '</div><canvas id="seRuler" height="30"></canvas></div>'
            + '<div class="se-tracks" id="seTracks"><div class="se-heads" id="seHeads"></div><div class="se-lanes" id="seLanes"><canvas id="seWave"></canvas></div></div>'
            + '<div class="se-hbar" id="seHbar"><div class="se-thumb" id="seThumb"></div></div></section>'
            + '<aside class="se-side"><div class="se-sheetbar"><i></i>' + btn('seSheetClose', 'chevron-down', '', 'Close: the timeline again') + '</div><nav class="se-tabs" role="tablist">' + Object.entries(TABS).map(([k, [l, i]]) => '<button type="button" role="tab" data-tab="' + k + '">' + ic(i) + '<span>' + l + '</span></button>').join('') + '</nav><div class="se-sbody" id="seSide"></div></aside></div>'
            + '<div class="se-start" id="seStart" hidden></div><div class="se-wait" id="seWait" hidden></div><div class="se-count" id="seCount" hidden></div>'
            + '<div class="se-drop" id="seDrop" hidden><div>' + ic('upload') + '<p>Drop the sound or video here</p></div></div><div class="se-toasts" id="seToasts" role="status" aria-live="polite"></div>'
            + '<input type="file" id="seFile" hidden multiple accept="audio/*,video/*,.wav,.mp3,.m4a,.aac,.ogg,.oga,.opus,.flac,.webm,.mp4,.mov,.mkv">';

        const click = (id, fn) => ($(id).onclick = fn);
        click('seProjects', () => startScreen());
        click('seUndo', () => { const l = S.undo(); if (l) ui.toast('info', 'Undone: ' + l); });
        click('seRedo', () => { const l = S.redo(); if (l) ui.toast('info', 'Done again: ' + l); });
        click('seOpen', () => $('seFile').click());
        click('seLib', () => library());
        click('seHelp', () => help());
        click('seToLib', () => toLibrary());
        click('seExport', () => exportWindow());
        click('seHome', () => { if (st.playing) S.stop(true); st.head = 0; st.scroll = 0; need(); });
        click('sePlay', () => togglePlay());
        click('seStop', () => stopAll());
        click('seRec', () => toggleRecord());
        click('seLoop', () => { st.loop = !st.loop; refresh(); if (st.playing && !st.playing.preview) togglePlay(true); });
        click('seCut', () => act('cut'));
        click('seCopy', () => act('copy'));
        click('sePaste', () => act('paste'));
        click('seDel', () => act('del'));
        click('seSplit', () => act('split'));
        click('seDup', () => act('duplicate'));
        click('seKeep', () => act('keepOnly'));
        click('seSilence', () => act('silence'));
        click('seInsert', () => insertSilence());
        click('seSnap', () => { st.snap = !st.snap; refresh(); });
        click('seZoomIn', () => zoomTo(st.zoom * 1.6));
        click('seZoomOut', () => zoomTo(st.zoom / 1.6));
        click('seFit', () => fit());
        click('seAddTrack', () => { S.addTrack(); });
        $('seZoom').oninput = (e) => zoomTo(MINZ * Math.pow(MAXZ / MINZ, Number(e.target.value) / 1000));
        const m = $('seMaster');
        let mBefore = null;
        m.onpointerdown = m.onfocus = () => { mBefore = S.snapshot(); };
        m.oninput = () => { st.p.master = D.dbToGain(Number(m.value)); S.liveMaster(); m.title = 'Master volume: ' + dbText(st.p.master); };
        m.onchange = () => { if (mBefore) S.pushUndo(mBefore, 'Master volume', true); mBefore = null; };
        m.ondblclick = () => { const b = S.snapshot(); st.p.master = 1; m.value = 0; S.liveMaster(); S.pushUndo(b, 'Master volume', true); };
        const name = $('seName');
        name.onchange = () => S.rename(name.value);
        name.onkeydown = (e) => { if (e.key === 'Enter') name.blur(); e.stopPropagation(); };
        $('seFile').onchange = (e) => {
            const files = [...e.target.files];
            e.target.value = '';
            if (files.length) importFiles(files);
        };
        document.querySelectorAll('.se-tabs [data-tab]').forEach((b) => (b.onclick = () => {
            const k = b.getAttribute('data-tab');
            if (stacked.matches && sheet && tab === k && !view) return openSheet(false); // the open tab again: closed
            showTab(k);
            if (stacked.matches) openSheet(true);
        }));
        click('seSheetClose', () => openSheet(false));
    }

    /** Edit buttons (and keys) through one place: a note when there is nothing to do it to. */
    function act(name) {
        if (st.rec) return;
        const why = {
            cut: 'Pick a part (drag across a track) or a clip to cut.', copy: 'Pick a part or a clip to copy.', paste: 'Copy something first.',
            del: 'Pick a part or a clip to delete.', split: 'Put the playhead on a clip to split it there.', duplicate: 'Pick a part or a clip to duplicate.',
            keepOnly: 'Pick the part to keep (drag across it).', silence: 'Pick the part to make silent (drag across it).',
        };
        const r = S[name]();
        if (r === false) ui.toast('warning', why[name]);
        else if (name === 'copy') ui.toast('success', 'Copied. Put the playhead where it goes and press Ctrl V.');
        changed();
    }

    async function insertSilence() {
        const v = await ui.ask({ title: 'Insert silence', body: 'Seconds of silence at the playhead (' + fmt(st.head) + '). What comes after it moves on.', value: '1', type: 'number', step: 0.1, min: 0.01, maxValue: 600, ok: 'Insert' });
        if (v === null) return;
        S.insertSilence(Number(v));
        changed();
    }

    // ------------------------------------------------------------------
    // Playing and recording
    // ------------------------------------------------------------------

    function togglePlay(again) {
        if (st.rec) return toggleRecord();
        if (st.playing && !again) {
            if (st.playing.preview) S.stop();
            else S.pause();
            return;
        }
        if (S.isEmpty()) return ui.toast('info', 'There is no sound yet: open a file, record, or make one under Create.');
        if (S.hasRange()) {
            // the picked part: from the playhead when it is inside it (and not looping), else from its start
            const { a, b } = st.sel;
            const from = !st.loop && st.head > a + 0.01 && st.head < b - 0.02 ? st.head : a;
            S.play({ from, to: b, loop: st.loop, back: a });
        } else {
            S.play({ from: st.head });
        }
        need();
    }
    function stopAll() {
        if (st.rec) return toggleRecord();
        if (st.playing) S.stop();
        else { st.head = 0; st.scroll = 0; }
        need();
    }

    const REC_KEY = 'lj:sound-editor:rec';
    const recOpts = Object.assign({ device: '', deviceLabel: '', echo: false, noise: false, gain: false, countIn: true, along: true }, (() => { try { return JSON.parse(localStorage.getItem(REC_KEY)) || {}; } catch (e) { return {}; } })());
    const saveRecOpts = () => { try { localStorage.setItem(REC_KEY, JSON.stringify(recOpts)); } catch (e) { /* private mode */ } };
    const micOpts = () => ({ device: recOpts.device, echo: recOpts.echo, noise: recOpts.noise, gain: recOpts.gain });

    async function toggleRecord() {
        if (st.recSaving) return;
        if (st.rec) {
            const clip = await S.stopRecord();
            if (clip) ui.toast('success', 'Recorded ' + secs(clip.len) + ' onto “' + S.trackOfClip(clip.id).name + '”.');
            changed();
            return;
        }
        if (!st.p) return;
        if (st.playing) S.stop(true);
        try {
            await S.openMic(micOpts());
        } catch (e) {
            ui.toast('error', e.message);
            return;
        }
        if (tab !== 'rec') showTab('rec');
        const count = $('seCount');
        count.hidden = true;
        try {
            await S.record({
                countIn: recOpts.countIn, along: recOpts.along,
                onCount: (n) => { count.hidden = !n; count.textContent = n || ''; if (n) { count.classList.remove('is-pop'); void count.offsetWidth; count.classList.add('is-pop'); } },
            });
        } catch (e) {
            ui.toast('error', e.message);
        }
        count.hidden = true;
        renderSide();
        need();
    }

    // ------------------------------------------------------------------
    // The timeline
    // ------------------------------------------------------------------

    let W = 600, VH = 300, dpr = 1;
    const X = (t) => (t - st.scroll) * st.zoom;
    const timeAt = (x) => st.scroll + x / st.zoom;
    const viewSecs = () => W / st.zoom;
    const span = () => Math.max(S.length() + viewSecs() * 0.5, viewSecs(), 10);
    function clampScroll() {
        st.scroll = clamp(st.scroll, 0, Math.max(0, span() - viewSecs()));
    }
    function zoomTo(z, anchorX) {
        const ax = anchorX === undefined ? (st.playing || X(st.head) >= 0 && X(st.head) <= W ? clamp(X(S.position()), 0, W) : W / 2) : anchorX;
        const t = timeAt(ax);
        st.zoom = clamp(z, MINZ, MAXZ);
        st.scroll = Math.max(0, t - ax / st.zoom);
        clampScroll();
        $('seZoom').value = Math.round(1000 * Math.log(st.zoom / MINZ) / Math.log(MAXZ / MINZ));
        need();
    }
    function fit() {
        const len = S.length() || 10;
        st.zoom = clamp((W - 30) / len, MINZ, MAXZ);
        st.scroll = 0;
        zoomTo(st.zoom, 0);
    }

    function sizeCanvases() {
        const tracksEl = $('seTracks');
        dpr = window.devicePixelRatio || 1;
        W = Math.max(100, $('seLanes').clientWidth);
        VH = Math.max(100, tracksEl.clientHeight);
        const wave = $('seWave'), ruler = $('seRuler');
        wave.width = Math.round(W * dpr);
        wave.height = Math.round(VH * dpr);
        wave.style.width = W + 'px';
        wave.style.height = VH + 'px';
        ruler.width = Math.round(W * dpr);
        ruler.height = Math.round(30 * dpr);
        ruler.style.width = W + 'px';
        $('seLanes').style.height = Math.max(VH, S.tracks().length * TH + TH) + 'px';
        need();
    }

    function tickStep() {
        const steps = [0.001, 0.002, 0.005, 0.01, 0.02, 0.05, 0.1, 0.2, 0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 1200];
        for (const s of steps) if (s * st.zoom >= 80) return s;
        return 1800;
    }
    const tickLabel = (t, step) => (step < 0.01 ? fmt(t, 3) : step < 0.1 ? fmt(t, 2) : step < 1 ? fmt(t, 1) : fmt(t, 0));

    function drawRuler() {
        const cv = $('seRuler'), g = cv.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        g.clearRect(0, 0, W, 30);
        g.fillStyle = '#1a1b14';
        g.fillRect(0, 0, W, 30);
        if (S.hasRange()) {
            g.fillStyle = st.loop ? 'rgba(251,154,44,.30)' : 'rgba(255,224,102,.22)';
            g.fillRect(X(st.sel.a), 0, X(st.sel.b) - X(st.sel.a), 30);
        }
        const step = tickStep(), minor = step / (String(step)[0] === '2' ? 4 : 5);
        const t0 = Math.floor(st.scroll / minor) * minor;
        g.strokeStyle = '#4a4b3c';
        g.fillStyle = '#b5b29d';
        g.font = '600 11px Outfit, system-ui, sans-serif';
        g.textBaseline = 'top';
        g.beginPath();
        for (let t = t0; X(t) < W + 1; t += minor) {
            const x = Math.round(X(t)) + 0.5;
            const big = Math.abs(t / step - Math.round(t / step)) < 1e-6;
            g.moveTo(x, big ? 14 : 22);
            g.lineTo(x, 30);
            if (big && t >= -1e-9) g.fillText(tickLabel(Math.max(0, t), step), x + 4, 4);
        }
        g.stroke();
        const ph = st.rec ? st.rec.at + S.recSeconds() : S.position();
        const x = X(ph);
        if (x >= -6 && x <= W + 6) {
            g.fillStyle = st.rec ? '#ef4444' : '#ffe066';
            g.beginPath();
            g.moveTo(x - 6, 18);
            g.lineTo(x + 6, 18);
            g.lineTo(x, 30);
            g.closePath();
            g.fill();
        }
    }

    function drawClip(g, tr, ti, c, y) {
        const x0 = X(c.start), x1 = X(S.end(c));
        if (x1 < -2 || x0 > W + 2) return;
        const col = COLORS[ti % COLORS.length];
        const picked = st.pick === c.id;
        const top = y + 3, h = TH - 6, w = x1 - x0;
        g.save();
        g.beginPath();
        g.roundRect ? g.roundRect(x0, top, w, h, 6) : g.rect(x0, top, w, h);
        g.fillStyle = rgba(col[0], 0.13);
        g.fill();
        g.clip();
        g.fillStyle = rgba(col[0], picked ? 0.6 : 0.3);
        g.fillRect(x0, top, w, BAR);
        // the wave
        const b = S.buf(c.buf);
        const f = S.fadesOf(tr, c);
        if (b) {
            const mid = top + BAR + (h - BAR) / 2, amp = (h - BAR) / 2 - 3;
            const spp = RATE / st.zoom;
            let level = null;
            for (const L of b.peaks) if (L.size <= spp) level = L;
            g.fillStyle = col[1];
            const xa = Math.max(0, Math.floor(x0)), xb = Math.min(W, Math.ceil(x1));
            const ch = b.pcm.ch, n = ch[0].length;
            for (let x = xa; x < xb; x++) {
                const l0 = timeAt(x) - c.start, l1 = l0 + 1 / st.zoom;
                if (l1 <= 0 || l0 >= c.len) continue;
                const s0 = (c.off + Math.max(0, l0)) * RATE, s1 = (c.off + Math.min(c.len, l1)) * RATE;
                let lo = 0, hi = 0;
                if (level) {
                    const i0 = Math.floor(s0 / level.size), i1 = Math.max(i0 + 1, Math.ceil(s1 / level.size));
                    for (let i = i0; i < i1 && i < level.lo.length; i++) {
                        if (level.lo[i] < lo) lo = level.lo[i];
                        if (level.hi[i] > hi) hi = level.hi[i];
                    }
                } else {
                    const i1 = Math.min(n, Math.ceil(s1));
                    for (const a of ch) {
                        for (let i = Math.floor(s0); i < i1; i++) {
                            const v = a[i];
                            if (v < lo) lo = v;
                            if (v > hi) hi = v;
                        }
                    }
                }
                const gn = S.gainAt(c, f, clamp((l0 + l1) / 2, 0, c.len));
                const yt = mid - Math.min(1, hi * gn) * amp, yb = mid - Math.max(-1, lo * gn) * amp;
                g.fillRect(x, yt, 1, Math.max(1, yb - yt));
            }
            g.fillStyle = rgba(col[1], 0.35);
            g.fillRect(Math.max(0, x0), Math.round(mid), Math.min(W, x1) - Math.max(0, x0), 1);
            // the fades, as lines from the corners
            g.strokeStyle = 'rgba(255,255,255,.55)';
            g.lineWidth = 1;
            if (f.fin > 0.001) { g.beginPath(); g.moveTo(x0, top + h); g.lineTo(X(c.start + f.fin), top + BAR); g.stroke(); }
            if (f.fout > 0.001) { g.beginPath(); g.moveTo(X(S.end(c) - f.fout), top + BAR); g.lineTo(x1, top + h); g.stroke(); }
        }
        // the name
        if (w > 28) {
            g.fillStyle = picked ? '#1c1d16' : '#eeede2';
            g.font = '650 11px Outfit, system-ui, sans-serif';
            g.textBaseline = 'middle';
            const label = c.name + (Math.abs((c.gain || 1) - 1) > 0.001 ? ' · ' + dbText(c.gain) : '');
            g.fillText(label, Math.max(x0, 0) + 6, top + BAR / 2 + 0.5, Math.max(10, Math.min(x1, W) - Math.max(x0, 0) - 12));
        }
        g.restore();
        // fade handles
        if (w > 30) {
            g.fillStyle = '#eeede2';
            const hx = fadeHandles(c);
            g.fillRect(hx.fi - 4, top + BAR + 2, 8, 8);
            g.fillRect(hx.fo - 4, top + BAR + 2, 8, 8);
        }
        g.lineWidth = picked ? 2 : 1;
        g.strokeStyle = picked ? '#ffe066' : rgba(col[0], 0.55);
        g.beginPath();
        g.roundRect ? g.roundRect(x0 + 0.5, top + 0.5, w - 1, h - 1, 6) : g.rect(x0 + 0.5, top + 0.5, w - 1, h - 1);
        g.stroke();
    }
    const fadeHandles = (c) => {
        const x0 = X(c.start), x1 = X(S.end(c));
        return { fi: clamp(X(c.start + (c.fin || 0)), x0 + 5, x1 - 5), fo: clamp(X(S.end(c) - (c.fout || 0)), x0 + 5, x1 - 5) };
    };

    let snapLine = null;
    function draw() {
        const cv = $('seWave'), g = cv.getContext('2d');
        const sy = $('seTracks').scrollTop;
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        g.clearRect(0, 0, W, VH);
        const tracks = S.tracks();
        // lanes
        tracks.forEach((tr, i) => {
            const y = i * TH - sy;
            if (y > VH || y + TH < 0) return;
            g.fillStyle = tr.id === st.focus ? '#1e1f17' : (i % 2 ? '#16170f' : '#141510');
            g.fillRect(0, y, W, TH);
            g.fillStyle = '#2a2b21';
            g.fillRect(0, y + TH - 1, W, 1);
        });
        // grid
        const step = tickStep();
        g.fillStyle = 'rgba(255,255,255,.035)';
        for (let t = Math.floor(st.scroll / step) * step; X(t) < W; t += step) g.fillRect(Math.round(X(t)), 0, 1, Math.min(VH, tracks.length * TH - sy));
        // the picked part
        if (S.hasRange()) {
            const xa = X(st.sel.a), xb = X(st.sel.b);
            st.sel.tracks.forEach((id) => {
                const i = tracks.findIndex((t) => t.id === id);
                if (i < 0) return;
                const y = i * TH - sy;
                g.fillStyle = st.loop ? 'rgba(251,154,44,.18)' : 'rgba(255,224,102,.14)';
                g.fillRect(xa, y, xb - xa, TH - 1);
            });
        }
        // clips
        tracks.forEach((tr, i) => {
            const y = i * TH - sy;
            if (y > VH || y + TH < 0) return;
            tr.clips.forEach((c) => drawClip(g, tr, i, c, y));
        });
        // the part being recorded
        if (st.rec && st.rec.track) {
            const i = tracks.findIndex((t) => t.id === st.rec.track);
            if (i >= 0) {
                const y = i * TH - sy, top = y + 3, h = TH - 6;
                const x0 = X(st.rec.at), x1 = X(st.rec.at + S.recSeconds());
                g.fillStyle = 'rgba(239,68,68,.18)';
                g.fillRect(x0, top, Math.max(2, x1 - x0), h);
                g.fillStyle = '#fca5a5';
                const mid = top + h / 2, amp = h / 2 - 4, per = 1024 / st.rec.rate, pk = st.rec.peaks;
                for (let k = 0; k < pk.length; k += 2) {
                    const x = X(st.rec.at + (k / 2) * per);
                    if (x < -1 || x > W) continue;
                    const yt = mid - Math.min(1, pk[k + 1]) * amp, yb = mid - Math.max(-1, pk[k]) * amp;
                    g.fillRect(x, yt, Math.max(1, per * st.zoom), Math.max(1, yb - yt));
                }
            }
        }
        if (S.isEmpty() && !st.rec) {
            g.fillStyle = '#8a8772';
            g.font = '600 13px Outfit, system-ui, sans-serif';
            g.textBaseline = 'middle';
            g.fillText('Drop a sound or video here, press R to record, or make a sound under Create.', 18, TH / 2 - sy);
        }
        if (snapLine !== null) {
            g.fillStyle = 'rgba(255,224,102,.8)';
            g.fillRect(Math.round(X(snapLine)), 0, 1, VH);
        }
        // the playhead
        const ph = st.rec ? st.rec.at + S.recSeconds() : S.position();
        const px = X(ph);
        if (px >= -1 && px <= W + 1) {
            g.fillStyle = st.rec ? '#ef4444' : '#ffe066';
            g.fillRect(Math.round(px) - 0.5, 0, 1.5, VH);
        }
        drawRuler();
        drawBar();
    }

    function drawBar() {
        const total = span(), vs = viewSecs();
        const bar = $('seHbar'), thumb = $('seThumb');
        const bw = bar.clientWidth;
        const tw = Math.max(30, bw * Math.min(1, vs / total));
        thumb.style.width = tw + 'px';
        thumb.style.transform = 'translateX(' + ((bw - tw) * (total - vs > 0 ? st.scroll / (total - vs) : 0)) + 'px)';
    }

    /** Keeps the playhead in view while it plays. */
    function follow() {
        const pos = st.rec ? st.rec.at + S.recSeconds() : S.position();
        const x = X(pos);
        if (x > W - 12 || x < 0) {
            st.scroll = Math.max(0, pos - viewSecs() * 0.05);
            clampScroll();
        }
    }

    // pointer on the lanes
    let drag = null;
    function lanePoint(e) {
        const r = $('seLanes').getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    }
    function hit(e) {
        const p = lanePoint(e);
        const edge = e.pointerType === 'touch' ? 12 : 5, fade = e.pointerType === 'touch' ? 12 : 6; // a finger is wider
        const ti = Math.floor(p.y / TH), tr = S.tracks()[ti] || null;
        const yIn = p.y - ti * TH - 3;
        let clip = null, zone = null;
        if (tr) {
            for (let i = tr.clips.length - 1; i >= 0; i--) {
                const c = tr.clips[i], x0 = X(c.start), x1 = X(S.end(c)), w = x1 - x0;
                if (p.x < x0 - 3 || p.x > x1 + 3 || yIn < 0 || yIn > TH - 6) continue;
                if (w > 30 && yIn > BAR && yIn < BAR + 13) {
                    const hx = fadeHandles(c);
                    if (Math.abs(p.x - hx.fi) <= fade) { clip = c; zone = 'fi'; break; }
                    if (Math.abs(p.x - hx.fo) <= fade) { clip = c; zone = 'fo'; break; }
                }
                if (w > 14 && Math.abs(p.x - x0) <= edge) { clip = c; zone = 'l'; break; }
                if (w > 14 && Math.abs(p.x - x1) <= edge) { clip = c; zone = 'r'; break; }
                if (p.x >= x0 && p.x <= x1) { clip = c; zone = yIn <= BAR ? 'bar' : 'body'; break; }
            }
        }
        return { p, ti, tr, clip, zone, t: Math.max(0, timeAt(p.x)) };
    }
    const CURSORS = { l: 'ew-resize', r: 'ew-resize', fi: 'col-resize', fo: 'col-resize', bar: 'grab', body: 'text' };

    // fingers on the lanes: one swipes along (and up and down) or moves the clip picked, two zoom
    const touches = new Map();
    let pinch = null;
    function startPinch() {
        if (drag && drag.before && drag.kind !== 'sel' && drag.kind !== 'pan') { S.tidyAll(); S.pushUndo(drag.before, 'Move the clip'); }
        drag = null;
        snapLine = null;
        const [a, b] = [...touches.values()];
        pinch = { d: Math.hypot(a.x - b.x, a.y - b.y) || 1, z: st.zoom };
        changed();
    }
    function movePinch() {
        const [a, b] = [...touches.values()];
        const r = $('seLanes').getBoundingClientRect();
        zoomTo(pinch.z * (Math.hypot(a.x - b.x, a.y - b.y) || 1) / pinch.d, clamp((a.x + b.x) / 2 - r.left, 0, W));
    }

    function laneDown(e) {
        if (e.button !== 0 || st.rec) return;
        const touch = e.pointerType === 'touch';
        if (touch) {
            touches.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (touches.size === 2) return startPinch();
            if (touches.size > 2) return;
        }
        const h = hit(e);
        const wave = $('seWave');
        wave.setPointerCapture(e.pointerId);
        if (touch && !(h.clip && h.clip.id === st.pick)) {
            // a finger anywhere but on the clip picked: a swipe scrolls, a tap puts the playhead there and picks
            drag = { kind: 'pan', id: e.pointerId, x0: e.clientX, y0: e.clientY, s0: st.scroll, top0: $('seTracks').scrollTop, moved: false, clip: h.clip, tr: h.tr };
            return;
        }
        if (touch && h.zone === 'body') h.zone = 'bar'; // the picked clip moves from anywhere on it
        if (h.tr) st.focus = h.tr.id;
        const before = S.snapshot();
        if (h.clip && (h.zone === 'l' || h.zone === 'r' || h.zone === 'fi' || h.zone === 'fo')) {
            st.pick = h.clip.id;
            drag = { kind: h.zone, clip: h.clip, before };
        } else if (h.clip && h.zone === 'bar') {
            st.pick = h.clip.id;
            st.sel = null;
            drag = { kind: 'move', clip: h.clip, before, t0: h.t, start0: h.clip.start, x0: h.p.x, y0: h.p.y, moved: false };
        } else {
            const anchor = e.shiftKey && st.sel ? (Math.abs(h.t - st.sel.a) < Math.abs(h.t - st.sel.b) ? st.sel.b : st.sel.a) : S.snapTime(h.t);
            drag = { kind: 'sel', anchor, ti: e.shiftKey && st.sel ? S.tracks().findIndex((t) => t.id === st.sel.tracks[0]) : clamp(h.ti, 0, S.tracks().length - 1), x0: h.p.x, y0: h.p.y, moved: !!e.shiftKey, clip: h.clip };
            if (e.shiftKey) laneMove(e);
        }
        changed(true);
    }
    function laneMove(e) {
        if (e.pointerType === 'touch' && touches.has(e.pointerId)) {
            touches.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (pinch) return movePinch();
        }
        if (drag && drag.kind === 'pan') {
            if (e.pointerId !== drag.id) return;
            const dx = e.clientX - drag.x0, dy = e.clientY - drag.y0;
            if (!drag.moved && Math.hypot(dx, dy) < 8) return;
            drag.moved = true;
            st.scroll = drag.s0 - dx / st.zoom;
            clampScroll();
            $('seTracks').scrollTop = drag.top0 - dy;
            need();
            return;
        }
        if (!drag) {
            if (st.rec) return;
            const h = hit(e);
            $('seWave').style.cursor = h.clip ? CURSORS[h.zone] : (h.tr ? 'text' : 'default');
            return;
        }
        const h = hit(e);
        const tracks = S.tracks();
        if (h.p.x > W - 16) { st.scroll += (h.p.x - W + 16) / st.zoom * 0.6; clampScroll(); }
        else if (h.p.x < 16 && st.scroll > 0) { st.scroll = Math.max(0, st.scroll - (16 - h.p.x) / st.zoom * 0.6); }
        snapLine = null;
        const t = Math.max(0, timeAt(h.p.x));
        const c = drag.clip;
        if (drag.kind === 'l' || drag.kind === 'r') {
            const s = S.snapTime(t, c.id);
            if (s !== t) snapLine = s;
            S.trimClip(c, drag.kind, s);
        } else if (drag.kind === 'fi') {
            c.fin = clamp(t - c.start, 0, c.len - (c.fout || 0));
        } else if (drag.kind === 'fo') {
            c.fout = clamp(S.end(c) - t, 0, c.len - (c.fin || 0));
        } else if (drag.kind === 'move') {
            if (!drag.moved && Math.abs(h.p.x - drag.x0) < 3 && Math.abs(h.p.y - drag.y0) < 3) return;
            drag.moved = true;
            let s = Math.max(0, drag.start0 + (t - drag.t0));
            const a = S.snapTime(s, c.id), b = S.snapTime(s + c.len, c.id) - c.len;
            if (a !== s && (b === s || Math.abs(a - s) <= Math.abs(b - s))) { snapLine = a; s = a; } else if (b !== s) { snapLine = b + c.len; s = Math.max(0, b); }
            c.start = s;
            const to = tracks[clamp(Math.floor(h.p.y / TH), 0, tracks.length - 1)];
            const from = S.trackOfClip(c.id);
            if (to && from && to !== from) {
                from.clips = from.clips.filter((x) => x.id !== c.id);
                to.clips.push(c);
                st.focus = to.id;
            }
            $('seWave').style.cursor = 'grabbing';
        } else if (drag.kind === 'sel') {
            if (!drag.moved && Math.abs(h.p.x - drag.x0) < 3 && Math.abs(h.p.y - drag.y0) < 3) return;
            drag.moved = true;
            const s = S.snapTime(t);
            const a = Math.min(drag.anchor, s), b = Math.max(drag.anchor, s);
            const i0 = Math.min(drag.ti, clamp(h.ti, 0, tracks.length - 1)), i1 = Math.max(drag.ti, clamp(h.ti, 0, tracks.length - 1));
            st.sel = b - a > 0.0005 ? { a, b, tracks: tracks.slice(i0, i1 + 1).map((x) => x.id) } : null;
            st.pick = null;
            if (st.sel) st.head = a;
            changed(true);
        }
        need();
    }
    function laneUp(e) {
        if (e.pointerType === 'touch') {
            touches.delete(e.pointerId);
            if (pinch) {
                if (!touches.size) pinch = null;
                return;
            }
        }
        if (!drag) return;
        const d = drag;
        if (d.kind === 'pan') {
            if (e.pointerId !== d.id) return;
            drag = null;
            if (!d.moved && e.type !== 'pointercancel') {
                // a tap: the playhead goes there, the clip under it is picked
                st.sel = null;
                st.pick = d.clip ? d.clip.id : null;
                if (d.tr) st.focus = d.tr.id;
                st.head = S.snapTime(Math.max(0, timeAt(lanePoint(e).x)));
                if (st.playing && !st.playing.preview) S.play({ from: st.head });
            }
            changed();
            return;
        }
        drag = null;
        snapLine = null;
        $('seWave').style.cursor = '';
        if (d.kind === 'sel') {
            if (!d.moved) {
                // a click: the playhead goes there, the clip under it is picked
                const h = hit(e);
                st.sel = null;
                st.pick = d.clip ? d.clip.id : null;
                st.head = S.snapTime(h.t);
                if (st.playing && !st.playing.preview) S.play({ from: st.head });
            }
        } else {
            S.tidyAll();
            const label = { l: 'Trim', r: 'Trim', fi: 'Fade in', fo: 'Fade out', move: 'Move the clip' }[d.kind];
            S.pushUndo(d.before, label);
        }
        changed();
    }

    function rulerDown(e) {
        if (e.button !== 0 || st.rec) return;
        const r = $('seRuler').getBoundingClientRect();
        const x0 = e.clientX - r.left, t0 = Math.max(0, timeAt(x0));
        $('seRuler').setPointerCapture(e.pointerId);
        let moved = false;
        const move = (ev) => {
            const x = ev.clientX - r.left;
            if (!moved && Math.abs(x - x0) < 3) return;
            moved = true;
            const t = Math.max(0, timeAt(x));
            const a = Math.min(t0, t), b = Math.max(t0, t);
            st.sel = b - a > 0.0005 ? { a, b, tracks: S.tracks().map((x2) => x2.id) } : null;
            st.head = a;
            changed(true);
        };
        const up = () => {
            $('seRuler').onpointermove = $('seRuler').onpointerup = null;
            if (!moved) {
                st.head = t0;
                if (st.playing && !st.playing.preview) S.play({ from: t0 });
            }
            changed();
        };
        $('seRuler').onpointermove = move;
        $('seRuler').onpointerup = up;
    }

    function wheel(e) {
        const r = $('seLanes').getBoundingClientRect();
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            zoomTo(st.zoom * Math.pow(1.0018, -e.deltaY), clamp(e.clientX - r.left, 0, W));
        } else if (e.shiftKey || Math.abs(e.deltaX) > Math.abs(e.deltaY)) {
            e.preventDefault();
            st.scroll += (e.shiftKey ? e.deltaY || e.deltaX : e.deltaX) / st.zoom;
            clampScroll();
            need();
        }
    }

    function barDown(e) {
        const bar = $('seHbar'), thumb = $('seThumb');
        const total = span(), vs = viewSecs(), bw = bar.clientWidth, tw = thumb.offsetWidth;
        const rect = bar.getBoundingClientRect();
        const per = (total - vs) / Math.max(1, bw - tw);
        if (e.target !== thumb) {
            st.scroll = ((e.clientX - rect.left) - tw / 2) * per;
            clampScroll();
            need();
        }
        const x0 = e.clientX, s0 = st.scroll;
        bar.setPointerCapture(e.pointerId);
        bar.onpointermove = (ev) => { st.scroll = s0 + (ev.clientX - x0) * per; clampScroll(); need(); };
        bar.onpointerup = () => { bar.onpointermove = bar.onpointerup = null; };
    }

    // ------------------------------------------------------------------
    // Track heads
    // ------------------------------------------------------------------

    function renderHeads() {
        const el = $('seHeads');
        el.innerHTML = S.tracks().map((t, i) => {
            const col = COLORS[i % COLORS.length][0];
            const vol = clamp(D.gainToDb(t.vol), -36, 12);
            return '<div class="se-head' + (t.id === st.focus ? ' is-focus' : '') + '" data-t="' + t.id + '" style="--tc:' + col + '">'
                + '<div class="se-hrow"><button type="button" class="se-tname" data-act="name" title="Rename">' + esc(t.name) + '</button>'
                + '<button type="button" class="se-ms' + (t.mute ? ' is-on' : '') + '" data-act="mute" title="Mute">M</button><button type="button" class="se-ms is-solo' + (t.solo ? ' is-on' : '') + '" data-act="solo" title="Solo: hear only this track">S</button>'
                + '<button type="button" class="se-t is-tiny" data-act="menu" title="More for this track" aria-label="More for this track">' + ic('settings-2') + '</button></div>'
                + '<label class="se-hrow" title="Track volume (double-click: 0 dB)">' + ic('volume-2') + '<input type="range" data-k="vol" min="-36" max="12" step="0.5" value="' + vol + '"><output>' + (vol > 0.05 ? '+' : '') + vol.toFixed(1) + '</output></label>'
                + '<label class="se-hrow" title="Left and right (double-click: middle)">' + ic('move-horizontal') + '<input type="range" data-k="pan" min="-1" max="1" step="0.05" value="' + (t.pan || 0) + '"><output>' + panText(t.pan) + '</output></label>'
                + '<span class="se-tmeter"><i data-meter="' + t.id + '"></i></span></div>';
        }).join('') + '<button type="button" class="se-addrow" id="seAddRow">' + ic('plus') + '<span>Add a track</span></button>';
        $('seAddRow').onclick = () => S.addTrack();
        $('seLanes').style.height = Math.max(VH, S.tracks().length * TH + TH) + 'px';
    }
    const panText = (p) => (Math.abs(p || 0) < 0.025 ? 'C' : (p < 0 ? 'L' : 'R') + Math.round(Math.abs(p) * 100));

    function headEvents() {
        const el = $('seHeads');
        let before = null;
        const trOf = (e) => { const h = e.target.closest('[data-t]'); return h ? S.track(h.getAttribute('data-t')) : null; };
        el.addEventListener('click', async (e) => {
            const tr = trOf(e);
            if (!tr) return;
            if (st.focus !== tr.id) {
                st.focus = tr.id;
                el.querySelectorAll('.se-head').forEach((h) => h.classList.toggle('is-focus', h.getAttribute('data-t') === tr.id));
                need();
            }
            const a = e.target.closest('[data-act]');
            if (!a) return;
            const what = a.getAttribute('data-act');
            if (what === 'mute' || what === 'solo') {
                S.toggleTrack(tr.id, what);
            } else if (what === 'name') {
                const v = await ui.ask({ title: 'Name of the track', value: tr.name, max: 60, ok: 'Rename' });
                if (v !== null && v.trim()) S.edit('Rename the track', () => { tr.name = v.trim().slice(0, 60); });
            } else if (what === 'menu') {
                trackMenu(tr);
            }
        });
        el.addEventListener('pointerdown', (e) => { if (e.target.matches('input[type=range]')) before = S.snapshot(); });
        el.addEventListener('input', (e) => {
            const i = e.target, tr = trOf(e), k = i.getAttribute('data-k');
            if (!tr || !k) return;
            if (!before) before = S.snapshot();
            const v = Number(i.value);
            if (k === 'vol') { tr.vol = v <= -36 ? 0 : D.dbToGain(v); i.nextElementSibling.textContent = (v > 0.05 ? '+' : '') + v.toFixed(1); }
            else { tr.pan = v; i.nextElementSibling.textContent = panText(v); }
            S.liveTracks();
        });
        el.addEventListener('change', (e) => {
            const tr = trOf(e), k = e.target.getAttribute('data-k');
            if (!tr || !k || !before) return;
            S.pushUndo(before, k === 'vol' ? 'Track volume' : 'Left and right', true);
            before = null;
        });
        el.addEventListener('dblclick', (e) => {
            const i = e.target.closest('input[type=range]'), tr = trOf(e);
            if (!i || !tr) return;
            S.edit(i.getAttribute('data-k') === 'vol' ? 'Track volume' : 'Left and right', () => { if (i.getAttribute('data-k') === 'vol') tr.vol = 1; else tr.pan = 0; }, true);
            S.liveTracks();
        });
    }

    async function trackMenu(tr) {
        const list = S.tracks(), i = list.indexOf(tr);
        const v = await ui.choose(tr.name, [
            { value: 'name', icon: 'pencil', label: 'Rename' },
            i > 0 ? { value: 'up', icon: 'chevron-left', label: 'Move up' } : null,
            i < list.length - 1 ? { value: 'down', icon: 'chevron-right', label: 'Move down' } : null,
            { value: 'dup', icon: 'copy-plus', label: 'Duplicate the track' },
            { value: 'all', icon: 'move-horizontal', label: 'Pick all of this track' },
            { value: 'del', icon: 'trash-2', label: 'Delete the track' },
        ].filter(Boolean));
        if (v === 'name') {
            const n = await ui.ask({ title: 'Name of the track', value: tr.name, max: 60, ok: 'Rename' });
            if (n !== null && n.trim()) S.edit('Rename the track', () => { tr.name = n.trim().slice(0, 60); });
        } else if (v === 'up' || v === 'down') {
            S.moveTrack(tr.id, v === 'up' ? -1 : 1);
        } else if (v === 'dup') {
            S.edit('Duplicate the track', () => {
                const copy = JSON.parse(JSON.stringify(tr));
                copy.id = Studio.uid('t');
                copy.name = (tr.name + ' copy').slice(0, 60);
                copy.clips.forEach((c) => (c.id = Studio.uid('c')));
                list.splice(list.indexOf(tr) + 1, 0, copy);
            });
        } else if (v === 'all') {
            const len = tr.clips.reduce((m, c) => Math.max(m, S.end(c)), 0);
            if (len) st.sel = { a: 0, b: len, tracks: [tr.id] };
            changed();
        } else if (v === 'del') {
            if (!tr.clips.length || await ui.confirm({ title: 'Delete “' + tr.name + '”?', body: 'Its clips go too. Undo (Ctrl Z) brings it back.', ok: 'Delete', danger: true })) S.removeTrack(tr.id);
        }
        changed();
    }

    // ------------------------------------------------------------------
    // The side panel
    // ------------------------------------------------------------------

    const TABS = { fx: ['Effects', 'wand-sparkles'], make: ['Create', 'sparkles'], rec: ['Record', 'mic'], clip: ['Clip', 'layers'] };
    const FX_GROUPS = [['Volume', ['gain', 'normalize', 'fadein', 'fadeout', 'compress']], ['Clean up', ['denoise', 'eq', 'filter']], ['Time and pitch', ['speed', 'pitch', 'reverse']], ['Space', ['echo', 'reverb']], ['Fun', ['voice']]];
    let tab = 'fx', view = null;
    const vals = {};

    function showTab(k, v) {
        if (k !== 'rec' && !st.rec) S.closeMic(); // the browser's microphone light goes off
        tab = k;
        view = v || null;
        if (synthRec) stopSynthRec();
        renderSide();
    }

    function defaultOf(p) {
        switch (p[2]) {
            case 'range': return p[6];
            case 'choice': case 'preset': case 'sfx': return p[4];
            case 'check': case 'text': return p[3];
            default: return null;
        }
    }
    function valsFor(kind, key) {
        const defs = (kind === 'fx' ? D.FX : D.GEN)[key].params;
        if (!vals[kind + key]) vals[kind + key] = Object.fromEntries(defs.map((p) => [p[0], defaultOf(p)]));
        return vals[kind + key];
    }
    function showVal(v, p) {
        const unit = p[7];
        if (unit === 'dB') return (v > 0.05 ? '+' : '') + Number(v).toFixed(p[5] < 1 ? 1 : 0) + ' dB';
        if (unit === 'Hz') return v >= 1000 ? (v / 1000).toFixed(v >= 10000 ? 1 : 2) + ' kHz' : Math.round(v) + ' Hz';
        if (unit === 's') return Number(v).toFixed(v < 1 ? 2 : 1) + ' s';
        if (unit === '×') return Number(v).toFixed(2) + '×';
        if (unit === 'semitones') return (v > 0 ? '+' : '') + v + (Math.abs(v) === 1 ? ' semitone' : ' semitones');
        if (p[4] <= 1 && p[5] < 1) return Math.round(v * 100) + '%';
        return String(v);
    }
    const toPos = (v, p) => (p[8] === 'log' ? Math.round(1000 * Math.log(v / p[3]) / Math.log(p[4] / p[3])) : v);
    const fromPos = (x, p) => (p[8] === 'log' ? Math.round(p[3] * Math.pow(p[4] / p[3], x / 1000)) : Number(x));

    function paramsHtml(kind, key) {
        const o = valsFor(kind, key);
        const defs = (kind === 'fx' ? D.FX : D.GEN)[key].params;
        return defs.map((p) => {
            const [k, label, type] = p, v = o[k];
            if (type === 'range') {
                const log = p[8] === 'log';
                return '<label class="se-p"><span>' + esc(label) + '</span><output data-out="' + k + '">' + esc(showVal(v, p)) + '</output><input type="range" data-k="' + k + '" min="' + (log ? 0 : p[3]) + '" max="' + (log ? 1000 : p[4]) + '" step="' + (log ? 1 : p[5]) + '" value="' + toPos(v, p) + '"></label>';
            }
            if (type === 'choice') {
                return '<div class="se-p"><span>' + esc(label) + '</span><div class="se-seg" data-k="' + k + '">' + Object.entries(p[3]).map(([val, l]) => '<button type="button" data-v="' + esc(val) + '" class="' + (val === v ? 'is-on' : '') + '">' + esc(l) + '</button>').join('') + '</div></div>';
            }
            if (type === 'check') {
                return '<label class="se-switch"><input type="checkbox" data-k="' + k + '"' + (v ? ' checked' : '') + '><i></i><span>' + esc(label) + '</span></label>';
            }
            if (type === 'preset' || type === 'sfx') {
                return '<div class="se-p"><span>' + esc(label) + '</span><div class="se-chips" data-k="' + k + '" data-kind="' + type + '">' + Object.entries(p[3]).map(([val, d]) => '<button type="button" data-v="' + esc(val) + '" class="' + (val === v ? 'is-on' : '') + '">' + esc(d.label) + '</button>').join('') + '</div></div>';
            }
            if (type === 'text') {
                return '<label class="se-p"><span>' + esc(label) + '</span><input class="se-in" data-k="' + k + '" value="' + esc(v) + '" maxlength="40"></label>';
            }
            if (type === 'learn') {
                return '<div class="se-learn"><button type="button" class="se-btn is-wide" data-learn>' + ic('ear') + '<span>Learn the noise from the picked part</span></button><p id="seNoise">' + (st.noise ? 'Learned from ' + secs(st.noise.seconds) + ' of noise. Now pick what to clean.' : 'Not learned yet: pick a moment of only noise first.') + '</p></div>';
            }
            return '';
        }).join('');
    }

    function wireParams(box, kind, key, onChange) {
        const o = valsFor(kind, key);
        const defs = (kind === 'fx' ? D.FX : D.GEN)[key].params;
        const def = (k) => defs.find((p) => p[0] === k);
        box.addEventListener('input', (e) => {
            const k = e.target.getAttribute('data-k');
            if (!k) return;
            const p = def(k);
            if (p[2] === 'range') {
                o[k] = fromPos(e.target.value, p);
                const out = box.querySelector('[data-out="' + k + '"]');
                if (out) out.textContent = showVal(o[k], p);
                if (key === 'eq' && (k === 'bass' || k === 'mid' || k === 'treble')) {
                    o.preset = 'custom';
                    box.querySelectorAll('[data-k="preset"] button').forEach((b) => b.classList.remove('is-on'));
                }
            } else if (p[2] === 'text') {
                o[k] = e.target.value;
            }
            if (onChange) onChange();
        });
        box.addEventListener('change', (e) => {
            const k = e.target.getAttribute('data-k');
            if (k && e.target.type === 'checkbox') o[k] = e.target.checked;
        });
        box.addEventListener('click', async (e) => {
            const b = e.target.closest('[data-v]');
            if (b) {
                const wrap = b.parentElement, k = wrap.getAttribute('data-k');
                o[k] = b.getAttribute('data-v');
                wrap.querySelectorAll('button').forEach((x) => x.classList.toggle('is-on', x === b));
                if (wrap.getAttribute('data-kind') === 'preset') {
                    const pre = D.EQ_PRESETS[o[k]];
                    ['bass', 'mid', 'treble'].forEach((x) => {
                        o[x] = pre[x];
                        const i = box.querySelector('[data-k="' + x + '"]');
                        if (i) { i.value = o[x]; box.querySelector('[data-out="' + x + '"]').textContent = showVal(o[x], def(x)); }
                    });
                }
                if (wrap.getAttribute('data-kind') === 'sfx') hearGen(key);
                return;
            }
            if (e.target.closest('[data-learn]')) {
                const r = await busy('Listening to the noise…', () => S.learnNoise());
                if (r) {
                    $('seNoise').textContent = 'Learned from ' + secs(r.seconds) + ' of noise. Now pick what to clean (or the whole track) and press Apply.';
                    ui.toast('success', 'Noise learned.');
                }
            }
        });
    }

    function targetText() {
        const t = S.target();
        if (!t) return '<b>Nothing picked yet.</b> Drag across a track to pick a part, or click a clip.';
        if (t.kind === 'clip') return 'On the clip <b>' + esc(t.clip.name) + '</b> (' + secs(t.clip.len) + ')';
        return 'On ' + fmt(t.a) + '–' + fmt(t.b) + ' (' + secs(t.b - t.a) + ') of ' + (t.tracks.length === 1 ? '<b>' + esc(t.tracks[0].name) + '</b>' : t.tracks.length + ' tracks');
    }

    function renderSide() {
        document.querySelectorAll('.se-tabs [data-tab]').forEach((b) => {
            b.classList.toggle('is-on', b.getAttribute('data-tab') === tab);
            b.setAttribute('aria-selected', b.getAttribute('data-tab') === tab ? 'true' : 'false');
        });
        const box = $('seSide');
        const fresh = box.cloneNode(false); // no listeners from the last view
        box.replaceWith(fresh);
        if (tab === 'fx') (view ? fxView : fxList)(fresh);
        else if (tab === 'make') (view ? makeView : makeList)(fresh);
        else if (tab === 'rec') recView(fresh);
        else clipView(fresh);
    }

    function fxList(box) {
        box.innerHTML = '<p class="se-target" data-target>' + targetText() + '</p>' + FX_GROUPS.map(([title, keys]) => '<h3>' + esc(title) + '</h3><div class="se-grid">' + keys.map((k) => '<button type="button" class="se-tile" data-fx="' + k + '">' + ic(D.FX[k].icon) + '<span>' + esc(D.FX[k].label) + '</span></button>').join('') + '</div>').join('')
            + '<p class="se-note">Every effect can be heard first (Preview) and taken back (Ctrl Z).</p>';
        box.onclick = (e) => { const b = e.target.closest('[data-fx]'); if (b) showTab('fx', b.getAttribute('data-fx')); };
    }

    function backRow(label) {
        return '<button type="button" class="se-backrow" data-back>' + ic('chevron-left') + '<span>' + esc(label) + '</span></button>';
    }

    function fxView(box) {
        const fx = D.FX[view];
        box.innerHTML = backRow('All effects') + '<h3 class="se-vh">' + ic(fx.icon) + esc(fx.label) + '</h3><p class="se-about">' + esc(fx.about) + '</p><p class="se-target" data-target>' + targetText() + '</p>'
            + '<div class="se-params">' + paramsHtml('fx', view) + '</div>'
            + '<div class="se-acts is-side"><button type="button" class="se-btn" data-prev>' + ic('play') + '<span>Preview</span></button><button type="button" class="se-btn" data-orig title="Hear it as it is now">' + ic('ear') + '<span>Before</span></button><button type="button" class="se-btn is-main" data-apply>' + ic('check') + '<span>Apply</span></button></div>';
        box.querySelector('[data-back]').onclick = () => showTab('fx');
        wireParams(box.querySelector('.se-params'), 'fx', view);
        box.querySelector('[data-prev]').onclick = () => previewFx(view, false);
        box.querySelector('[data-orig]').onclick = () => previewFx(view, true);
        box.querySelector('[data-apply]').onclick = () => applyFx(view);
        refreshPreviewButtons();
    }

    async function previewFx(key, original) {
        if (st.playing && st.playing.preview) {
            S.stop();
            return;
        }
        const t = S.target();
        if (!t) return ui.toast('warning', 'First pick a part (drag across a track) or click a clip.');
        const fx = D.FX[key], o = valsFor('fx', key);
        const out = await busy(original ? 'Getting it ready…' : 'Trying ' + fx.label.toLowerCase() + '…', async () => {
            let p = await S.targetPcm(t, 15);
            if (original) return p;
            const tail = fx.tail ? Math.min(4, fx.tail(o)) : 0;
            if (tail) p = D.concat([p, D.pcm(RATE, p.ch.length, tail * RATE)], RATE, p.ch.length);
            return fx.run(p, o);
        });
        if (!out) return;
        S.preview(out, () => refreshPreviewButtons());
        refreshPreviewButtons(original ? 'orig' : 'prev');
    }
    function refreshPreviewButtons(which) {
        const on = st.playing && st.playing.preview;
        document.querySelectorAll('[data-prev],[data-orig],[data-hear]').forEach((b) => {
            const mine = on && (which ? b.hasAttribute('data-' + which) : b.classList.contains('is-playing'));
            b.classList.toggle('is-playing', !!mine);
            const i = b.querySelector('.ic');
            if (i && b.hasAttribute('data-prev')) i.outerHTML = ic(mine ? 'square' : 'play');
        });
    }

    async function applyFx(key) {
        const t = S.target();
        if (!t) return ui.toast('warning', 'First pick a part (drag across a track) or click a clip.');
        const fx = D.FX[key];
        const ok = await busy(fx.label + '…', async () => { await S.applyFx(key, valsFor('fx', key), t); return true; });
        if (ok) ui.toast('success', fx.label + ' done. Ctrl Z takes it back.');
        changed();
    }

    const MAKE = [['tone', 'Tone'], ['noise', 'Noise'], ['beeps', 'Beeps'], ['countdown', 'Countdown'], ['dtmf', 'Phone tones'], ['sfx', 'Sound effects']];
    function makeList(box) {
        box.innerHTML = '<p class="se-about">A new sound goes onto the picked track at the playhead (' + fmt(st.head) + '), or onto a new track if something is there.</p>'
            + '<h3>Make</h3><div class="se-grid">' + MAKE.map(([k]) => '<button type="button" class="se-tile" data-gen="' + k + '">' + ic(D.GEN[k].icon) + '<span>' + esc(D.GEN[k].label) + '</span></button>').join('')
            + '<button type="button" class="se-tile" data-gen="synth">' + ic('piano') + '<span>Synth</span></button><button type="button" class="se-tile" data-gen="board">' + ic('drum') + '<span>Sound board</span></button></div>'
            + '<h3>Silence</h3><button type="button" class="se-btn is-wide" data-silence>' + ic('move-horizontal') + '<span>Insert silence at the playhead</span></button>';
        box.onclick = (e) => {
            const b = e.target.closest('[data-gen]');
            if (b) showTab('make', b.getAttribute('data-gen'));
            if (e.target.closest('[data-silence]')) insertSilence();
        };
    }

    function makeView(box) {
        if (view === 'synth') return synthView(box);
        if (view === 'board') return boardView(box);
        const g = D.GEN[view];
        box.innerHTML = backRow('All makers') + '<h3 class="se-vh">' + ic(g.icon) + esc(g.label) + '</h3><p class="se-about">' + esc(g.about) + '</p>'
            + '<div class="se-params">' + paramsHtml('gen', view) + '</div>'
            + '<div class="se-acts is-side"><button type="button" class="se-btn" data-hear>' + ic('play') + '<span>Hear it</span></button><button type="button" class="se-btn is-main" data-add>' + ic('plus') + '<span>Add at the playhead</span></button></div>';
        box.querySelector('[data-back]').onclick = () => showTab('make');
        wireParams(box.querySelector('.se-params'), 'gen', view);
        box.querySelector('[data-hear]').onclick = () => hearGen(view);
        box.querySelector('[data-add]').onclick = () => addGen(view);
    }
    async function hearGen(key) {
        if (st.playing && st.playing.preview) S.stop(true);
        try {
            const p = await D.GEN[key].make(valsFor('gen', key), RATE);
            S.preview(p, () => refreshPreviewButtons());
            refreshPreviewButtons('hear');
        } catch (e) {
            ui.toast('error', e.message);
        }
    }
    async function addGen(key) {
        const g = D.GEN[key], o = valsFor('gen', key);
        const p = await busy('Making it…', () => g.make(o, RATE));
        if (!p) return;
        const name = key === 'sfx' ? D.SFX_PRESETS[o.preset].label : key === 'tone' ? g.label + ' ' + Math.round(o.freq) + ' Hz' : key === 'noise' ? o.color[0].toUpperCase() + o.color.slice(1) + ' noise' : g.label;
        placed(S.place(p, name));
    }
    function placed(clip) {
        const tr = S.trackOfClip(clip.id);
        ui.toast('success', '“' + clip.name + '” added at ' + fmt(clip.start) + ' on ' + tr.name + '.');
        const x = X(clip.start);
        if (x < 0 || x > W - 40) { st.scroll = Math.max(0, clip.start - viewSecs() * 0.1); clampScroll(); }
        changed();
    }

    // the synth
    const KEYMAP = 'awsedftgyhujkolp;';
    let synthOpts = { preset: 'piano', vol: -6, octave: 4 };
    let synthRec = null, synthTake = null;
    const synthSound = () => Object.assign({}, D.SYNTH_PRESETS[synthOpts.preset], { vol: synthOpts.vol });
    function synthView(box) {
        const base = 12 * (synthOpts.octave + 1);
        const whites = [], blacks = [];
        let wi = 0;
        for (let m = base; m <= base + 24; m++) {
            const n = m % 12, black = [1, 3, 6, 8, 10].includes(n);
            const key = KEYMAP[m - base] || '';
            if (black) blacks.push('<button type="button" class="se-key is-black" data-m="' + m + '" style="left:calc(' + (wi * 100 / 15) + '% - 2.2%)"><small>' + esc(key.toUpperCase()) + '</small></button>');
            else { whites.push('<button type="button" class="se-key" data-m="' + m + '"><small>' + esc(key.toUpperCase()) + '</small>' + (n === 0 ? '<b>C' + (Math.floor(m / 12) - 1) + '</b>' : '') + '</button>'); wi++; }
        }
        box.innerHTML = backRow('All makers') + '<h3 class="se-vh">' + ic('piano') + 'Synth</h3><p class="se-about">Play notes with the mouse or your keyboard (A W S E D F T G Y H U J K…). Press Record to keep what you play.</p>'
            + '<div class="se-p"><span>Sound</span><div class="se-chips" data-syn="preset">' + Object.entries(D.SYNTH_PRESETS).map(([k, d]) => '<button type="button" data-v="' + k + '" class="' + (k === synthOpts.preset ? 'is-on' : '') + '">' + esc(d.label) + '</button>').join('') + '</div></div>'
            + '<label class="se-p"><span>Volume</span><output data-out="vol">' + synthOpts.vol + ' dB</output><input type="range" data-syn="vol" min="-30" max="0" step="1" value="' + synthOpts.vol + '"></label>'
            + '<div class="se-p is-row"><span>Octave</span><button type="button" class="se-t" data-oct="-1" aria-label="Lower">' + ic('minus') + '</button><b>' + synthOpts.octave + '</b><button type="button" class="se-t" data-oct="1" aria-label="Higher">' + ic('plus') + '</button></div>'
            + '<div class="se-keys" id="seKeys">' + whites.join('') + blacks.join('') + '</div>'
            + '<div class="se-acts is-side">' + (synthRec ? '<button type="button" class="se-btn is-stop" data-srec>' + ic('square') + '<span>Stop</span></button>' : '<button type="button" class="se-btn" data-srec>' + ic('circle') + '<span>Record what I play</span></button>') + '</div>'
            + (synthTake ? '<p class="se-note">' + synthTake.length + ' notes, ' + secs(synthTake.reduce((m, n) => Math.max(m, n.at + n.dur), 0)) + '.</p><div class="se-acts is-side"><button type="button" class="se-btn" data-stake="hear">' + ic('play') + '<span>Hear it</span></button><button type="button" class="se-btn is-main" data-stake="add">' + ic('plus') + '<span>Add at the playhead</span></button></div>' : '');
        box.querySelector('[data-back]').onclick = () => showTab('make');
        box.addEventListener('input', (e) => {
            if (e.target.getAttribute('data-syn') === 'vol') { synthOpts.vol = Number(e.target.value); box.querySelector('[data-out="vol"]').textContent = synthOpts.vol + ' dB'; }
        });
        box.addEventListener('click', async (e) => {
            const pre = e.target.closest('[data-syn="preset"] [data-v]');
            if (pre) { synthOpts.preset = pre.getAttribute('data-v'); pre.parentElement.querySelectorAll('button').forEach((b) => b.classList.toggle('is-on', b === pre)); return; }
            const oct = e.target.closest('[data-oct]');
            if (oct) { synthOpts.octave = clamp(synthOpts.octave + Number(oct.getAttribute('data-oct')), 1, 7); renderSide(); return; }
            if (e.target.closest('[data-srec]')) { if (synthRec) stopSynthRec(); else { synthRec = { t0: S.now(), open: new Map(), notes: [] }; S.ctx(); renderSide(); } return; }
            const tk = e.target.closest('[data-stake]');
            if (tk && synthTake) {
                const p = await busy('Playing it…', () => D.renderNotes(synthTake, synthSound(), RATE));
                if (!p) return;
                if (tk.getAttribute('data-stake') === 'hear') { S.preview(p); return; }
                placed(S.place(p, D.SYNTH_PRESETS[synthOpts.preset].label + ' tune'));
            }
        });
        const keys = box.querySelector('#seKeys');
        let downKey = null;
        keys.addEventListener('pointerdown', (e) => {
            const k = e.target.closest('[data-m]');
            if (!k) return;
            keys.setPointerCapture(e.pointerId);
            downKey = Number(k.getAttribute('data-m'));
            noteOn(downKey);
        });
        keys.addEventListener('pointermove', (e) => {
            if (downKey === null) return;
            const el = document.elementFromPoint(e.clientX, e.clientY), k = el && el.closest && el.closest('#seKeys [data-m]');
            const m = k ? Number(k.getAttribute('data-m')) : null;
            if (m !== downKey) { noteOff(downKey); downKey = m; if (m !== null) noteOn(m); }
        });
        const up = () => { if (downKey !== null) noteOff(downKey); downKey = null; };
        keys.addEventListener('pointerup', up);
        keys.addEventListener('pointercancel', up);
    }
    function noteOn(m) {
        S.noteOn(m, synthSound());
        const k = document.querySelector('#seKeys [data-m="' + m + '"]');
        if (k) k.classList.add('is-down');
        if (synthRec && !synthRec.open.has(m)) synthRec.open.set(m, S.now() - synthRec.t0);
    }
    function noteOff(m) {
        S.noteOff(m);
        const k = document.querySelector('#seKeys [data-m="' + m + '"]');
        if (k) k.classList.remove('is-down');
        if (synthRec && synthRec.open.has(m)) {
            const at = synthRec.open.get(m);
            synthRec.open.delete(m);
            synthRec.notes.push({ midi: m, at, dur: Math.max(0.05, S.now() - synthRec.t0 - at) });
        }
    }
    function stopSynthRec() {
        if (!synthRec) return;
        [...synthRec.open.keys()].forEach(noteOff);
        const notes = synthRec.notes;
        synthRec = null;
        if (notes.length) {
            const first = Math.min(...notes.map((n) => n.at));
            synthTake = notes.map((n) => Object.assign({}, n, { at: n.at - first }));
        }
        if (tab === 'make' && view === 'synth') renderSide();
    }
    const synthOpen = () => tab === 'make' && view === 'synth' && !document.querySelector('dialog[open]');

    // the meeting room's sound board
    function boardView(box) {
        const Meet = window.Meet || {};
        const groups = Meet.SFX_GROUPS || {};
        const all = Object.entries(Meet.SFX || {}).filter(([, d]) => !d.yt);
        box.innerHTML = backRow('All makers') + '<h3 class="se-vh">' + ic('drum') + 'Sound board</h3><p class="se-about">The sounds of the meeting room’s sound board, to use in your own. Click one to hear it, + to add it.</p>'
            + Object.entries(groups).map(([g, title]) => {
                const list = all.filter(([, d]) => d.group === g);
                return list.length ? '<h3>' + esc(title) + '</h3><div class="se-board">' + list.map(([k, d]) => '<div class="se-brow"><button type="button" data-bhear="' + k + '"><i>' + esc(d.icon) + '</i><span>' + esc(d.label) + '</span></button><button type="button" class="se-t is-tiny" data-badd="' + k + '" title="Add at the playhead" aria-label="Add ' + esc(d.label) + '">' + ic('plus') + '</button></div>').join('') + '</div>' : '';
            }).join('');
        box.querySelector('[data-back]').onclick = () => showTab('make');
        box.addEventListener('click', async (e) => {
            const h = e.target.closest('[data-bhear]'), a = e.target.closest('[data-badd]');
            const key = h ? h.getAttribute('data-bhear') : a ? a.getAttribute('data-badd') : null;
            if (!key) return;
            try {
                const p = await S.boardSound(key);
                if (h) S.preview(p);
                else placed(S.place(p, Meet.SFX[key].label));
            } catch (err) {
                ui.toast('error', err.message);
            }
        });
    }

    // recording
    function recView(box) {
        const r = st.rec;
        const sw = (k, label, note) => '<label class="se-switch"><input type="checkbox" data-ro="' + k + '"' + (recOpts[k] ? ' checked' : '') + (r ? ' disabled' : '') + '><i></i><span>' + esc(label) + (note ? '<small>' + esc(note) + '</small>' : '') + '</span></label>';
        box.innerHTML = '<h3 class="se-vh">' + ic('mic') + 'Record</h3><p class="se-about">It records at the playhead (' + fmt(st.head) + ') onto the picked track, or onto a new track when that one has sound after the playhead.</p>'
            + '<button type="button" class="se-pick" data-mic' + (r ? ' disabled' : '') + '>' + ic('mic') + '<span><small>Microphone</small>' + esc(recOpts.deviceLabel || 'The usual one') + '</span>' + ic('chevron-right') + '</button>'
            + '<div class="se-level" title="How loud the microphone is"><i id="seMicLevel"></i></div><p class="se-note" id="seMicNote">' + (S.mic.stream ? 'Talk: the bar shows how loud it is. Keep it out of the red.' : 'Test the microphone to see how loud it is.') + '</p>'
            + (S.mic.stream || r ? '' : '<button type="button" class="se-btn is-wide" data-test>' + ic('activity') + '<span>Test the microphone</span></button>')
            + sw('echo', 'Echo cancellation', 'On when sound plays from speakers, not headphones') + sw('noise', 'Noise suppression', 'Takes away fan and room noise') + sw('gain', 'Automatic volume')
            + sw('countIn', 'Count in 3, 2, 1') + sw('along', 'Play the other tracks while I record', 'Use headphones, so they are not recorded too')
            + (r ? '<div class="se-recnow"><b id="seRecTime">' + (r.counting ? 'Get ready…' : fmt(S.recSeconds(), 1)) + '</b><span>Recording</span></div><div class="se-acts is-side"><button type="button" class="se-btn" data-rcancel>' + ic('x') + '<span>Throw away</span></button><button type="button" class="se-btn is-stop" data-rstop>' + ic('square') + '<span>Stop (R)</span></button></div>'
                : '<button type="button" class="se-btn is-rec is-wide" data-rstart>' + ic('circle') + '<span>Record (R)</span></button>');
        box.addEventListener('change', async (e) => {
            const k = e.target.getAttribute('data-ro');
            if (!k) return;
            recOpts[k] = e.target.checked;
            saveRecOpts();
            if (S.mic.stream && ['echo', 'noise', 'gain'].includes(k)) {
                try { await S.openMic(micOpts()); } catch (err) { ui.toast('error', err.message); }
            }
        });
        box.addEventListener('click', async (e) => {
            if (e.target.closest('[data-mic]')) return micWindow();
            if (e.target.closest('[data-test]')) {
                try { await S.openMic(micOpts()); } catch (err) { ui.toast('error', err.message); }
                return renderSide();
            }
            if (e.target.closest('[data-rstart]') || e.target.closest('[data-rstop]')) return toggleRecord();
            if (e.target.closest('[data-rcancel]')) {
                await S.stopRecord(true);
                ui.toast('info', 'The recording was thrown away.');
                changed();
            }
        });
    }

    async function micWindow() {
        let list = await S.mics();
        if (!list.length || list.every((m) => /^Microphone \d+$/.test(m.label))) {
            try { await S.openMic(micOpts()); list = await S.mics(); } catch (e) { ui.toast('error', e.message); }
        }
        if (!list.length) return ui.toast('error', 'No microphone was found. Plug one in and try again.');
        const v = await ui.choose('Microphone', [{ value: '', label: 'The usual one', note: 'Whatever this device uses', icon: 'mic' }].concat(list.map((m) => ({ value: m.id, label: m.label, icon: 'mic' }))), recOpts.device);
        if (v === null) return;
        recOpts.device = v;
        recOpts.deviceLabel = v ? (list.find((m) => m.id === v) || {}).label || '' : '';
        saveRecOpts();
        if (S.mic.stream) { try { await S.openMic(micOpts()); } catch (e) { ui.toast('error', e.message); } }
        renderSide();
    }

    // the picked clip or part
    function clipView(box) {
        const c = st.pick && S.clip(st.pick);
        let html = '';
        if (S.hasRange()) {
            const { a, b } = st.sel;
            html += '<h3 class="se-vh">' + ic('move-horizontal') + 'The picked part</h3><p class="se-target">' + fmt(a) + '–' + fmt(b) + ' (' + secs(b - a) + ') on ' + (st.sel.tracks.length === 1 ? esc((S.track(st.sel.tracks[0]) || {}).name || '') : st.sel.tracks.length + ' tracks') + '</p>'
                + '<div class="se-grid is-2">' + [['cut', 'scissors', 'Cut'], ['copy', 'copy', 'Copy'], ['del', 'trash-2', 'Delete'], ['silence', 'volume-x', 'Silence'], ['keepOnly', 'maximize-2', 'Keep only'], ['duplicate', 'copy-plus', 'Duplicate']].map(([k, i, l]) => '<button type="button" class="se-tile is-row" data-do="' + k + '">' + ic(i) + '<span>' + l + '</span></button>').join('') + '</div>'
                + '<button type="button" class="se-btn is-wide" data-loop>' + ic('repeat') + '<span>' + (st.loop ? 'Stop playing it again and again' : 'Play it again and again') + '</span></button><button type="button" class="se-btn is-wide" data-savesel>' + ic('download') + '<span>Save only this part</span></button>';
        }
        if (c) {
            const tr = S.trackOfClip(c.id);
            const others = tr.clips.filter((x) => x.id !== c.id && x.start < c.start);
            html += '<h3 class="se-vh">' + ic('layers') + 'The clip</h3>'
                + '<label class="se-p"><span>Name</span><input class="se-in" data-cname value="' + esc(c.name) + '" maxlength="80"></label>'
                + '<p class="se-target">' + fmt(c.start) + '–' + fmt(S.end(c)) + ' (' + secs(c.len) + ') on ' + esc(tr.name) + '</p>'
                + '<label class="se-p"><span>Volume</span><output data-out="gain">' + dbText(c.gain) + '</output><input type="range" data-c="gain" min="-30" max="18" step="0.5" value="' + clamp(D.gainToDb(c.gain || 1), -30, 18) + '"></label>'
                + '<label class="se-p"><span>Fade in</span><output data-out="fin">' + secs(c.fin || 0) + '</output><input type="range" data-c="fin" min="0" max="' + Math.min(30, c.len).toFixed(2) + '" step="0.01" value="' + (c.fin || 0) + '"></label>'
                + '<label class="se-p"><span>Fade out</span><output data-out="fout">' + secs(c.fout || 0) + '</output><input type="range" data-c="fout" min="0" max="' + Math.min(30, c.len).toFixed(2) + '" step="0.01" value="' + (c.fout || 0) + '"></label>'
                + (others.length ? '<div class="se-p is-row"><span>Crossfade with the clip before</span><button type="button" class="se-btn is-small" data-xf="0.5">0.5 s</button><button type="button" class="se-btn is-small" data-xf="1">1 s</button><button type="button" class="se-btn is-small" data-xf="2">2 s</button></div>' : '')
                + '<div class="se-grid is-2">' + [['split', 'square-split-horizontal', 'Split at the playhead'], ['duplicate', 'copy-plus', 'Duplicate'], ['pickall', 'move-horizontal', 'Pick its length'], ['del', 'trash-2', 'Delete']].map(([k, i, l]) => '<button type="button" class="se-tile is-row" data-do="' + k + '">' + ic(i) + '<span>' + l + '</span></button>').join('') + '</div>'
                + '<p class="se-note">Drag its top bar to move it (onto another track too), its edges to trim it, the small squares to fade it. Effects work on the picked clip when no part is picked.</p>';
        }
        if (!html) html = '<h3 class="se-vh">' + ic('layers') + 'Clip</h3><p class="se-about">Click a clip to change its volume and fades, or drag across a track to pick a part.</p>';
        box.innerHTML = html;
        let before = null;
        box.addEventListener('pointerdown', (e) => { if (e.target.matches('[data-c]')) before = S.snapshot(); });
        box.addEventListener('input', (e) => {
            const k = e.target.getAttribute('data-c');
            if (!k || !c) return;
            if (!before) before = S.snapshot();
            const v = Number(e.target.value);
            if (k === 'gain') { c.gain = D.dbToGain(v); box.querySelector('[data-out="gain"]').textContent = dbText(c.gain); }
            else { c[k] = clamp(v, 0, c.len - (k === 'fin' ? c.fout || 0 : c.fin || 0)); box.querySelector('[data-out="' + k + '"]').textContent = secs(c[k]); }
            need();
        });
        box.addEventListener('change', (e) => {
            if (e.target.hasAttribute('data-cname') && c) {
                const v = e.target.value.trim().slice(0, 80);
                if (v) S.edit('Rename the clip', () => { c.name = v; });
                return;
            }
            if (e.target.getAttribute('data-c') && before) {
                S.pushUndo(before, { gain: 'Clip volume', fin: 'Fade in', fout: 'Fade out' }[e.target.getAttribute('data-c')]);
                before = null;
            }
        });
        box.addEventListener('click', (e) => {
            const d = e.target.closest('[data-do]');
            if (d) {
                const k = d.getAttribute('data-do');
                if (k === 'pickall' && c) { st.sel = { a: c.start, b: S.end(c), tracks: [S.trackOfClip(c.id).id] }; changed(); return; }
                if (k === 'del' && c && !S.hasRange()) { S.del(); changed(); return; }
                act(k);
                return;
            }
            const xf = e.target.closest('[data-xf]');
            if (xf && c) {
                const why = S.crossfade(c.id, Number(xf.getAttribute('data-xf')));
                if (why) ui.toast('warning', why);
                else ui.toast('success', 'The clips now fade into each other.');
                changed();
            }
            if (e.target.closest('[data-loop]')) { st.loop = !st.loop; refresh(); renderSide(); }
            if (e.target.closest('[data-savesel]')) exportWindow('sel');
        });
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    const canKinds = {};
    async function exportWindow(part) {
        if (S.isEmpty()) return ui.toast('info', 'There is no sound to save yet.');
        part = part === 'sel' && S.hasRange() ? 'sel' : 'all'; // the whole sound, unless asked for the picked part
        let fmtKey = 'wav', kbps = 160, mono = false, safe = true;
        try { fmtKey = localStorage.getItem('lj:sound-editor:fmt') || 'wav'; } catch (e) { /* private mode */ }
        if (!D.FORMATS[fmtKey]) fmtKey = 'wav';
        const html = head('Save the sound to your computer')
            + '<label class="se-p"><span>Name</span><input class="se-in" data-name value="' + esc(safeName(st.p.name)) + '" maxlength="100"></label>'
            + '<div class="se-p"><span>What</span><div class="se-seg" data-g="part"><button type="button" data-v="all">The whole sound (' + secs(S.length()) + ')</button><button type="button" data-v="sel"' + (S.hasRange() ? '' : ' disabled title="Pick a part first"') + '>Only the picked part' + (S.hasRange() ? ' (' + secs(st.sel.b - st.sel.a) + ')' : '') + '</button></div></div>'
            + '<div class="se-p"><span>Kind of file</span><div class="se-seg is-col" data-g="fmt">' + Object.entries(D.FORMATS).map(([k, f]) => '<button type="button" data-v="' + k + '"><b>' + f.label + '</b><small>' + esc(f.about) + '</small></button>').join('') + '</div></div>'
            + '<div class="se-p" data-kbps><span>Quality</span><div class="se-seg" data-g="kbps">' + [[96, 'Small'], [160, 'Good'], [256, 'Best']].map(([v, l]) => '<button type="button" data-v="' + v + '">' + l + ' <small>' + v + ' kbps</small></button>').join('') + '</div></div>'
            + '<div class="se-p"><span>Channels</span><div class="se-seg" data-g="mono"><button type="button" data-v="0">Stereo</button><button type="button" data-v="1">Mono</button></div></div>'
            + '<label class="se-switch"><input type="checkbox" data-safe checked><i></i><span>Keep it from crackling<small>Too loud somewhere? It is turned down just enough.</small></span></label>'
            + '<p class="se-note">MP3 is not offered: browsers can’t make MP3 files. M4A plays everywhere MP3 does.</p>'
            + '<div class="se-acts"><button type="button" class="se-btn" data-close>Cancel</button><button type="button" class="se-btn is-main" data-go>' + ic('download') + '<span>Save</span></button></div>';
        await ui.dialog(html, (d, close) => {
            const set = () => {
                d.querySelectorAll('[data-g]').forEach((g) => {
                    const v = { part, fmt: fmtKey, kbps: String(kbps), mono: mono ? '1' : '0' }[g.getAttribute('data-g')];
                    g.querySelectorAll('button').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-v') === v));
                });
                d.querySelector('[data-kbps]').hidden = fmtKey === 'wav';
            };
            set();
            Object.keys(D.FORMATS).forEach(async (k) => {
                if (canKinds[k] === undefined) canKinds[k] = await D.canEncode(k);
                const b = d.querySelector('[data-g="fmt"] [data-v="' + k + '"]');
                if (b && !canKinds[k]) { b.disabled = true; b.title = 'This browser can’t make this kind of file'; if (fmtKey === k) { fmtKey = 'wav'; set(); } }
            });
            d.addEventListener('click', (e) => {
                const b = e.target.closest('[data-g] [data-v]');
                if (b && !b.disabled) {
                    const g = b.parentElement.getAttribute('data-g'), v = b.getAttribute('data-v');
                    if (g === 'part') part = v;
                    if (g === 'fmt') fmtKey = v;
                    if (g === 'kbps') kbps = Number(v);
                    if (g === 'mono') mono = v === '1';
                    set();
                }
            });
            d.querySelector('[data-safe]').onchange = (e) => (safe = e.target.checked);
            d.querySelector('[data-go]').onclick = async () => {
                const name = safeName(d.querySelector('[data-name]').value);
                close(true);
                try { localStorage.setItem('lj:sound-editor:fmt', fmtKey); } catch (e) { /* private mode */ }
                const res = await busy('Making the ' + D.FORMATS[fmtKey].label + ' file…', async () => {
                    const r = await S.render(part, { mono, safe });
                    const out = await D.encode(r.pcm, fmtKey, kbps);
                    return Object.assign(out, { lowered: r.lowered });
                });
                if (!res) return;
                download(res.blob, name + '.' + res.ext);
                ui.toast('success', 'Saved “' + name + '.' + res.ext + '” (' + Studio.bytes(res.blob.size) + ')' + (res.lowered ? ', turned down a little so it doesn’t crackle.' : '.'));
            };
        });
    }

    function download(blob, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 5000);
    }

    async function toLibrary() {
        if (S.isEmpty()) return ui.toast('info', 'There is no sound to save yet.');
        let part = 'all';
        const used = C.storage ? C.storage.used : 0, cap = C.storage ? C.storage.cap : 0;
        const html = head('Save to My sounds')
            + '<p>It goes into your LemonJuice library, ready for the sound board in your meetings (Studio › Sounds) and the video editor’s Sounds.</p>'
            + '<label class="se-p"><span>Name</span><input class="se-in" data-name value="' + esc(st.p.name) + '" maxlength="100" autofocus></label>'
            + '<div class="se-p"><span>What</span><div class="se-seg" data-g="part"><button type="button" data-v="all">The whole sound (' + secs(S.length()) + ')</button><button type="button" data-v="sel"' + (S.hasRange() ? '' : ' disabled') + '>Only the picked part' + (S.hasRange() ? ' (' + secs(st.sel.b - st.sel.a) + ')' : '') + '</button></div></div>'
            + (S.length() > 60 && part === 'all' ? '<p class="se-note">' + ic('triangle-alert') + ' Sound board sounds are best short (a few seconds).</p>' : '')
            + (cap ? '<p class="se-note">Your library: ' + esc(Studio.bytes(used)) + ' of ' + esc(Studio.bytes(cap)) + ' used.</p>' : '')
            + '<div class="se-prog" hidden><i></i></div>'
            + '<div class="se-acts"><button type="button" class="se-btn" data-close>Cancel</button><button type="button" class="se-btn is-main" data-go>' + ic('upload') + '<span>Save to My sounds</span></button></div>';
        let sending = false;
        await ui.dialog(html, (d, close) => {
            const set = () => d.querySelectorAll('[data-g="part"] button').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-v') === part));
            set();
            d.querySelector('[data-g="part"]').onclick = (e) => { const b = e.target.closest('[data-v]'); if (b && !b.disabled) { part = b.getAttribute('data-v'); set(); } };
            d.querySelector('[data-go]').onclick = async () => {
                const name = (d.querySelector('[data-name]').value.trim() || st.p.name).slice(0, 100);
                const go = d.querySelector('[data-go]'), bar = d.querySelector('.se-prog');
                go.disabled = true;
                sending = true;
                bar.hidden = false;
                go.querySelector('span').textContent = 'Getting it ready…';
                try {
                    const r = await S.render(part, { safe: true });
                    let out;
                    try {
                        out = (await D.canEncode('m4a')) ? await D.encode(r.pcm, 'm4a', 160) : null;
                    } catch (e) {
                        out = null;
                    }
                    if (!out) out = await D.encode(r.pcm, 'wav');
                    go.querySelector('span').textContent = 'Sending…';
                    await Studio.upload(out.blob, { kind: 'audio', source: 'sound', name: name + '.' + out.ext, width: null, height: null, duration: Math.round(D.seconds(r.pcm) * 100) / 100, thumb: null },
                        (x) => { bar.firstChild.style.width = Math.round(x * 100) + '%'; });
                    if (C.storage) C.storage.used += out.blob.size;
                    sending = false;
                    close(true);
                    ui.toast('success', '“' + name + '” is in My sounds. Find it in Studio › Sounds during a meeting.');
                } catch (e) {
                    sending = false;
                    go.disabled = false;
                    bar.hidden = true;
                    go.querySelector('span').textContent = 'Try again';
                    ui.toast('error', e.message);
                }
            };
        }, { stay: () => sending });
    }

    async function library() {
        let rows = [];
        const player = new Audio();
        let playing = null;
        const list = () => (rows.length ? rows.map((r) => '<div class="se-lrow" data-id="' + r.id + '"><button type="button" class="se-t" data-lplay aria-label="Play ' + esc(r.name) + '">' + ic(playing === r.id ? 'pause' : 'play') + '</button><span class="se-lname"><b>' + esc(r.name) + '</b><small>' + (r.duration ? secs(r.duration) + ' · ' : '') + esc(r.sizeLabel || '') + '</small></span>'
            + '<button type="button" class="se-btn is-small" data-lopen>' + ic('plus') + '<span>Add here</span></button><button type="button" class="se-t" data-lren title="Rename" aria-label="Rename">' + ic('pencil') + '</button><button type="button" class="se-t" data-ldel title="Delete" aria-label="Delete">' + ic('trash-2') + '</button></div>').join('')
            : '<p class="se-note">Nothing here yet. Make a sound, then press Save to My sounds.</p>');
        await ui.dialog(head('My sounds') + '<p>Saved to your LemonJuice library. They are on the sound board in your meetings (Studio › Sounds). “Add here” puts one on the timeline at the playhead to edit.</p><div class="se-lib" id="seLibList"><p class="se-note">' + ic('loader-circle', 'spin') + ' Loading…</p></div>', (d, close) => {
            const box = d.querySelector('#seLibList');
            const paint = () => (box.innerHTML = list());
            Studio.get(C.routes.sounds).then((res) => { rows = (res && res.data) || []; paint(); }).catch((e) => { box.innerHTML = '<p class="se-note">' + esc(e.message) + '</p>'; });
            player.onended = () => { playing = null; paint(); };
            box.addEventListener('click', async (e) => {
                const row = e.target.closest('[data-id]');
                if (!row) return;
                const r = rows.find((x) => String(x.id) === row.getAttribute('data-id'));
                if (e.target.closest('[data-lplay]')) {
                    if (playing === r.id) { player.pause(); playing = null; } else { player.src = r.url; player.play().catch(() => null); playing = r.id; }
                    paint();
                } else if (e.target.closest('[data-lopen]')) {
                    player.pause();
                    close(true);
                    if (!st.p || !$('seStart').hidden) await S.create(r.name.replace(/\.[a-z0-9]{2,4}$/i, ''));
                    hideStart();
                    const wasEmpty = S.isEmpty();
                    const p = await busy('Opening “' + r.name + '”…', () => S.fetchSound(r.url, r.name));
                    if (p) placed(S.place(p, r.name.replace(/\.[a-z0-9]{2,4}$/i, ''), { trackName: r.name.replace(/\.[a-z0-9]{2,4}$/i, '') }));
                    if (wasEmpty) fit();
                } else if (e.target.closest('[data-lren]')) {
                    const v = await ui.ask({ title: 'Rename', value: r.name, max: 190, ok: 'Rename' });
                    if (v === null || !v.trim()) return;
                    try { await Studio.api('POST', C.routes.action, { id: r.id, action: 'rename', name: v.trim() }); r.name = v.trim(); paint(); } catch (err) { ui.toast('error', err.message); }
                } else if (e.target.closest('[data-ldel]')) {
                    if (!(await ui.confirm({ title: 'Delete “' + r.name + '”?', body: 'It leaves your library and the sound board. This can’t be undone.', ok: 'Delete', danger: true }))) return;
                    try { await Studio.api('POST', C.routes.action, { id: r.id, action: 'delete' }); rows = rows.filter((x) => x !== r); if (C.storage) C.storage.used = Math.max(0, C.storage.used - (r.size || 0)); paint(); } catch (err) { ui.toast('error', err.message); }
                }
            });
        }, { wide: true, onclose: () => player.pause() });
    }

    function help() {
        const keys = [['Space', 'Play / pause (the picked part, if there is one)'], ['R', 'Record, and stop'], ['S', 'Split the clip at the playhead'], ['Del', 'Delete the picked part or clip'], ['Ctrl Z / Ctrl Y', 'Undo / redo'],
            ['Ctrl C / X / V', 'Copy / cut / paste'], ['Ctrl D', 'Duplicate'], ['Ctrl A', 'Pick everything'], ['Ctrl T', 'Keep only the picked part'], ['Ctrl L', 'Silence the picked part'], ['L', 'Play the picked part again and again'],
            ['Home / End', 'To the start / the end'], ['← →', 'Move the playhead (Shift: a little)'], ['+ / −', 'Zoom in / out (Ctrl and the wheel too)'], ['Shift + wheel', 'Scroll along'], ['Esc', 'Pick nothing']];
        ui.dialog(head('How it works') + '<ul class="se-tips"><li><b>Pick a part:</b> drag across a track (over more tracks to pick them all). Shift-click to make it longer.</li><li><b>Move a clip:</b> drag its top bar, onto another track too. Drag its edges to trim it, the little squares to fade it in and out.</li><li><b>Effects</b> work on the picked part, or on the picked clip. Preview first; Ctrl Z takes anything back.</li><li>Where two clips on a track overlap, one fades into the other by itself.</li><li>Everything stays in this browser until you save it: <b>Save sound</b> to your computer, or <b>Save to My sounds</b> for meetings and the video editor.</li></ul>'
            + '<table class="se-keystable">' + keys.map(([k, v]) => '<tr><td><kbd>' + esc(k) + '</kbd></td><td>' + esc(v) + '</td></tr>').join('') + '</table>', null, { wide: true });
    }

    // ------------------------------------------------------------------
    // The start screen
    // ------------------------------------------------------------------

    async function startScreen() {
        if (st.rec) return;
        if (st.playing) S.stop(true);
        await S.flush().catch(() => null);
        const el = $('seStart');
        el.hidden = false;
        let list = [];
        try { list = await S.Store.list(); } catch (e) { list = []; }
        const big = (k, icon, title, note) => '<button type="button" class="se-big" data-start="' + k + '">' + ic(icon) + '<b>' + esc(title) + '</b><small>' + esc(note) + '</small></button>';
        el.innerHTML = '<div class="se-startin">' + (st.p ? '<button type="button" class="se-t se-startclose" data-start="back" title="Back to “' + esc(st.p.name) + '”">' + ic('x') + '</button>' : '')
            + '<h1>' + ic('audio-waveform') + 'Sound editor</h1><p class="se-lead">Record, open, make and edit sounds. They stay on this device until you save one.</p>'
            + '<div class="se-bigs">' + big('new', 'plus', 'New sound', 'Start with an empty track') + big('open', 'folder-open', 'Open a file', 'A sound, or the sound of a video') + big('rec', 'mic', 'Record', 'From your microphone')
            + big('make', 'sparkles', 'Create a sound', 'Tones, beeps, effects, a synth') + big('lib', 'library', 'My sounds', 'Saved to your library') + '</div>'
            + '<h2>On this device</h2>' + (list.length ? '<div class="se-projects">' + list.map((p) => '<div class="se-prow" data-p="' + esc(p.id) + '"><button type="button" class="se-popen" data-popen>' + ic('file-audio') + '<span><b>' + esc(p.name) + '</b><small>' + (p.seconds ? secs(p.seconds) + ' · ' : '') + p.tracks + (p.tracks === 1 ? ' track' : ' tracks') + ' · ' + esc(new Date(p.updated).toLocaleString()) + '</small></span></button><button type="button" class="se-t" data-pren title="Rename" aria-label="Rename">' + ic('pencil') + '</button><button type="button" class="se-t" data-pdel title="Delete" aria-label="Delete">' + ic('trash-2') + '</button></div>').join('') + '</div>'
                : '<p class="se-note">Nothing yet. Your sounds are kept here, in this browser, as you work.</p>')
            + '<p class="se-note">Kept in this browser only: clearing its data deletes them. Save the ones you want to keep.</p></div>';
        el.onclick = async (e) => {
            const s = e.target.closest('[data-start]');
            if (s) {
                const k = s.getAttribute('data-start');
                if (k === 'back') return hideStart();
                if (k === 'lib') return library();
                if (k === 'open') {
                    $('seFile').click();
                    return;
                }
                await S.create('My sound ' + (list.length + 1));
                hideStart();
                if (k === 'rec') showTab('rec');
                else if (k === 'make') showTab('make');
                else showTab('fx');
                if (stacked.matches) openSheet(k === 'rec' || k === 'make');
                return;
            }
            const row = e.target.closest('[data-p]');
            if (!row) return;
            const id = row.getAttribute('data-p'), p = list.find((x) => x.id === id);
            if (e.target.closest('[data-popen]')) {
                const ok = await busy('Opening “' + p.name + '”…', async () => { await S.open(id); return true; });
                if (ok) { hideStart(); fit(); }
            } else if (e.target.closest('[data-pren]')) {
                const v = await ui.ask({ title: 'Rename', value: p.name, max: 120, ok: 'Rename' });
                if (v === null || !v.trim()) return;
                await S.Store.rename(id, v.trim().slice(0, 120));
                if (st.p && st.p.id === id) st.p.name = v.trim().slice(0, 120);
                startScreen();
            } else if (e.target.closest('[data-pdel]')) {
                if (!(await ui.confirm({ title: 'Delete “' + p.name + '”?', body: 'It is deleted from this browser. This can’t be undone.', ok: 'Delete', danger: true }))) return;
                if (st.p && st.p.id === id) { S.stop(true); st.p = null; }
                await S.Store.remove(id);
                startScreen();
            }
        };
    }
    function hideStart() {
        $('seStart').hidden = true;
        changed();
        sizeCanvases();
    }

    async function importFiles(files) {
        if (st.rec) return;
        const fresh = !st.p || !$('seStart').hidden;
        if (fresh) await S.create('My sound');
        hideStart();
        const wasEmpty = S.isEmpty();
        for (const f of files) {
            wait('Opening “' + f.name + '”…');
            await Studio.sleep(20);
            try {
                const r = await S.importFile(f, (x) => wait('Opening “' + f.name + '”… ' + Math.round(x * 100) + '%'));
                if (r.cut) ui.toast('warning', 'Only the first ' + Math.round(D.MAX_SECONDS / 60) + ' minutes of “' + f.name + '” were opened.');
            } catch (e) {
                console.error(e);
                ui.toast('error', e.message || String(e));
            }
        }
        wait(null);
        if (wasEmpty) fit();
        changed();
    }

    // ------------------------------------------------------------------
    // Keeping it all up to date
    // ------------------------------------------------------------------

    function refresh() {
        if (!st.p) return;
        const range = S.hasRange(), pick = !!(st.pick && S.clip(st.pick));
        const dis = (id, off) => { const b = $(id); if (b) b.disabled = !!off; };
        dis('seUndo', !S.canUndo() || st.rec);
        dis('seRedo', !S.canRedo() || st.rec);
        dis('seCut', !(range || pick));
        dis('seCopy', !(range || pick));
        dis('sePaste', !st.clip);
        dis('seDel', !(range || pick));
        dis('seDup', !(range || pick));
        dis('seKeep', !range);
        dis('seSilence', !range);
        $('seLoop').classList.toggle('is-on', st.loop);
        $('seSnap').classList.toggle('is-on', st.snap);
        const playing = st.playing && !st.playing.preview;
        $('sePlay').innerHTML = ic(playing ? 'pause' : 'play');
        $('sePlay').title = playing ? 'Pause (Space)' : 'Play (Space)';
        $('seRec').classList.toggle('is-rec', !!st.rec);
        $('seRec').title = st.rec ? 'Stop recording (R)' : 'Record (R)';
        $('seSelInfo').textContent = range ? fmt(st.sel.a) + '–' + fmt(st.sel.b) + ' · ' + secs(st.sel.b - st.sel.a) : '';
        const name = $('seName');
        if (document.activeElement !== name) name.value = st.p.name;
        const m = $('seMaster');
        if (document.activeElement !== m) m.value = clamp(D.gainToDb(st.p.master), -36, 12);
        document.title = st.p.name + ' · Sound editor · LemonJuice';
        need();
    }

    /** After a change (selOnly: only what is picked changed, mid-drag): the bars, the panel, the timeline. */
    function changed(selOnly) {
        refresh();
        document.querySelectorAll('[data-target]').forEach((el) => (el.innerHTML = targetText()));
        if (!selOnly && tab === 'clip') renderSide();
    }

    S.on((kind, data) => {
        if (kind === 'edit' || kind === 'open') {
            renderHeads();
            $('seSaved').textContent = st.saved ? 'Saved in this browser' : 'Saving…';
            $('seSaved').className = 'se-saved';
            changed();
            if (kind === 'open') { $('seName').value = st.p.name; renderSide(); }
        } else if (kind === 'saved') {
            const el = $('seSaved');
            if (data && data.error) {
                el.textContent = 'Not saved: ' + (/quota/i.test(String(data.error.name || data.error.message)) ? 'this browser has no room left' : 'the browser refused');
                el.className = 'se-saved is-bad';
            } else {
                el.textContent = 'Saved in this browser';
                el.className = 'se-saved';
            }
        } else if (kind === 'play') {
            refresh();
            refreshPreviewButtons();
        } else if (kind === 'rec') {
            if (data && data.lost) { ui.toast('error', 'The microphone stopped.'); if (st.rec) toggleRecord(); }
            renderHeads();
            refresh();
            if (tab === 'rec') renderSide();
        }
    });

    function meters() {
        const lv = S.levels();
        const set = (el, v) => { if (el) { el.style.transform = 'scaleX(' + clamp(v, 0, 1).toFixed(3) + ')'; el.classList.toggle('is-hot', v > 0.98); } };
        const ease = (el, v) => { const old = Number(el.dataset.v || 0); const n = v > old ? v : old * 0.9; el.dataset.v = n; set(el, n); };
        ease($('seML'), lv.l);
        ease($('seMR'), lv.r);
        document.querySelectorAll('[data-meter]').forEach((el) => ease(el, lv.tracks.get(el.getAttribute('data-meter')) || 0));
        const ml = $('seMicLevel');
        if (ml) ease(ml, S.mic.stream ? S.micLevel() : 0);
    }

    let lastTime = '';
    function timeText() {
        const pos = st.rec ? st.rec.at + S.recSeconds() : S.position();
        const t = fmt(pos) + ' / ' + fmt(S.length());
        if (t !== lastTime) { $('seTime').textContent = t; lastTime = t; }
        const rt = $('seRecTime');
        if (rt && st.rec) rt.textContent = st.rec.counting ? 'Get ready…' : fmt(S.recSeconds(), 1);
    }

    function frame() {
        requestAnimationFrame(frame);
        if (!st.p) return;
        const live = st.playing || st.rec;
        if (live && !(st.playing && st.playing.preview) && !drag) follow();
        if (live || dirty) {
            draw();
            dirty = false;
        }
        meters();
        timeText();
    }

    // ------------------------------------------------------------------
    // Keys, dropping files
    // ------------------------------------------------------------------

    function keys() {
        document.addEventListener('keydown', (e) => {
            if (!st.p || !$('seStart').hidden || document.querySelector('dialog[open]')) return;
            const t = e.target;
            if (t && (t.matches('input:not([type=range]):not([type=checkbox]), textarea, [contenteditable]'))) return;
            const k = e.key.toLowerCase(), mod = e.ctrlKey || e.metaKey;
            if (t && t.matches('input[type=range]') && /^(arrow|home|end|page)/.test(k)) return; // the slider's own keys
            if (synthOpen() && !mod && !e.altKey) {
                const i = KEYMAP.indexOf(k);
                if (i >= 0) {
                    e.preventDefault();
                    if (!e.repeat) noteOn(12 * (synthOpts.octave + 1) + i);
                    return;
                }
            }
            if (st.rec && !(k === 'r' || k === ' ' || k === 'escape')) return;
            let done = true;
            if (k === ' ') togglePlay();
            else if (k === 'r' && !mod) toggleRecord();
            else if (k === 'escape') {
                if (st.rec) { S.stopRecord(true).then(() => changed()); }
                else if (st.playing && st.playing.preview) S.stop();
                else { st.sel = null; st.pick = null; changed(); }
            } else if ((k === 'delete' || k === 'backspace') && !mod) act('del');
            else if (mod && k === 'z' && !e.shiftKey) $('seUndo').click();
            else if (mod && (k === 'y' || (k === 'z' && e.shiftKey))) $('seRedo').click();
            else if (mod && k === 'c') act('copy');
            else if (mod && k === 'x') act('cut');
            else if (mod && k === 'v') act('paste');
            else if (mod && k === 'd') act('duplicate');
            else if (mod && k === 't') act('keepOnly');
            else if (mod && k === 'l') act('silence');
            else if (mod && k === 'a') { const len = S.length(); if (len) { st.sel = { a: 0, b: len, tracks: S.tracks().map((x) => x.id) }; st.pick = null; changed(); } }
            else if (k === 's' && !mod) act('split');
            else if (k === 'l' && !mod) $('seLoop').click();
            else if (k === 'home') { $('seHome').click(); }
            else if (k === 'end') { if (st.playing) S.stop(true); st.head = S.length(); st.scroll = Math.max(0, st.head - viewSecs() * 0.8); clampScroll(); need(); }
            else if (k === 'arrowleft' || k === 'arrowright') {
                if (st.playing) S.stop(true);
                st.head = Math.max(0, st.head + (k === 'arrowleft' ? -1 : 1) * (e.shiftKey ? 0.1 : 1));
                const x = X(st.head);
                if (x < 0 || x > W) { st.scroll = Math.max(0, st.head - viewSecs() / 2); clampScroll(); }
                need();
            } else if (!mod && (k === '+' || k === '=')) zoomTo(st.zoom * 1.6);
            else if (!mod && (k === '-' || k === '_')) zoomTo(st.zoom / 1.6);
            else done = false;
            if (done) e.preventDefault();
        });
        document.addEventListener('keyup', (e) => {
            if (e.key === ' ' && e.target && e.target.matches && e.target.matches('button') && !document.querySelector('dialog[open]')) e.preventDefault(); // Space plays, it doesn't press the button too
            if (!synthOpen()) return;
            const i = KEYMAP.indexOf(e.key.toLowerCase());
            if (i >= 0) noteOff(12 * (synthOpts.octave + 1) + i);
        });
    }

    function dropping() {
        let depth = 0;
        const hasFiles = (e) => e.dataTransfer && [...(e.dataTransfer.types || [])].includes('Files');
        document.addEventListener('dragenter', (e) => { if (!hasFiles(e)) return; e.preventDefault(); depth++; $('seDrop').hidden = false; });
        document.addEventListener('dragover', (e) => { if (hasFiles(e)) e.preventDefault(); });
        document.addEventListener('dragleave', (e) => { if (!hasFiles(e)) return; depth = Math.max(0, depth - 1); if (!depth) $('seDrop').hidden = true; });
        document.addEventListener('drop', (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            depth = 0;
            $('seDrop').hidden = true;
            const files = [...e.dataTransfer.files].filter((f) => /^(audio|video)\//.test(f.type) || /\.(wav|mp3|m4a|aac|ogg|oga|opus|flac|webm|mp4|mov|mkv)$/i.test(f.name));
            if (!files.length) return ui.toast('warning', 'Drop a sound file or a video.');
            importFiles(files);
        });
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    function boot() {
        if (typeof window.AudioContext !== 'function' || typeof window.OfflineAudioContext !== 'function' || !window.indexedDB) {
            $('se').innerHTML = '<div class="se-phone">' + ic('triangle-alert') + '<h1>This browser can’t edit sound</h1><p>Open LemonJuice in Chrome, Edge or Firefox.</p></div>';
            return;
        }
        build();
        renderSide();
        headEvents();
        const wave = $('seWave');
        wave.addEventListener('pointerdown', laneDown);
        wave.addEventListener('pointermove', laneMove);
        wave.addEventListener('pointerup', laneUp);
        wave.addEventListener('pointercancel', laneUp);
        wave.addEventListener('dblclick', (e) => {
            const h = hit(e);
            if (h.clip) { st.sel = { a: h.clip.start, b: S.end(h.clip), tracks: [h.tr.id] }; st.pick = h.clip.id; st.head = h.clip.start; changed(); }
        });
        wave.addEventListener('contextmenu', (e) => {
            const h = hit(e);
            if (!h.clip) return;
            e.preventDefault();
            st.pick = h.clip.id;
            st.sel = null;
            showTab('clip');
            if (stacked.matches) openSheet(true);
            changed();
        });
        $('seRuler').addEventListener('pointerdown', rulerDown);
        $('seLanes').addEventListener('wheel', wheel, { passive: false });
        $('seRuler').addEventListener('wheel', wheel, { passive: false });
        $('seHbar').addEventListener('pointerdown', barDown);
        $('seTracks').addEventListener('scroll', need, { passive: true });
        new ResizeObserver(() => sizeCanvases()).observe($('seTracks'));
        window.addEventListener('beforeunload', (e) => { if (st.rec) { e.preventDefault(); e.returnValue = ''; } });
        keys();
        dropping();
        if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => null);
        requestAnimationFrame(frame);
        startScreen();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
