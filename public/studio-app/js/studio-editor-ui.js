/*
 * Meetly video editor: the page (window.STUDIO_EDITOR from resources/views/
 * recordings/edit.blade.php). The screen it starts with, the bars, windows,
 * the menu, the keyboard, and saving the finished video. The panels on the
 * left are studio-panels.js, the settings on the right studio-inspector.js.
 *
 * Nothing that is opened here is sent to Meetly: files are read where they
 * are, and the finished video is written on the person's computer (and, when
 * they ask for it, sent by this browser to their own Google Drive or Dropbox).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, Store, Panels: P, Export: X, esc } = Studio;
    const { st, ui, C, ic } = E;
    const $ = (id) => document.getElementById(id);
    const canFolder = typeof window.showDirectoryPicker === 'function' && window.isSecureContext;

    // ------------------------------------------------------------------
    // Windows, notes, the menu
    // ------------------------------------------------------------------

    ui.toast = function (type, text) {
        const box = $('edToasts');
        if (!box) return;
        const el = document.createElement('div');
        el.className = 'ed-toast is-' + type;
        el.innerHTML = ic({ success: 'check', error: 'circle-alert', warning: 'triangle-alert' }[type] || 'info') + '<span>' + esc(text) + '</span>';
        box.appendChild(el);
        while (box.children.length > 2) box.firstChild.remove();
        setTimeout(() => el.classList.add('is-gone'), type === 'error' ? 9000 : 4500);
        setTimeout(() => el.remove(), type === 'error' ? 9400 : 4900);
    };

    /** A window over the page. build(el, close) fills it; resolves with what close() was given. */
    ui.dialog = function (html, build, opts) {
        return new Promise((resolve) => {
            const d = document.createElement('dialog');
            d.className = 'ed-dlg' + (opts && opts.wide ? ' is-wide' : '');
            d.innerHTML = html;
            document.body.appendChild(d);
            let value = null;
            const close = (v) => {
                value = v === undefined ? null : v;
                d.close();
            };
            d.addEventListener('close', () => {
                d.remove();
                resolve(value);
            });
            d.addEventListener('cancel', (e) => {
                if (opts && opts.stay && opts.stay()) e.preventDefault();
            });
            d.addEventListener('click', (e) => {
                if (e.target.closest('[data-close]')) close(null);
            });
            d.addEventListener('keydown', (e) => e.stopPropagation());
            if (build) build(d, close);
            d.showModal();
            const first = d.querySelector('[autofocus]');
            if (first) first.focus();
        });
    };
    ui.confirm = (o) => ui.dialog('<h2>' + esc(o.title) + '</h2>' + (o.body ? '<p>' + esc(o.body) + '</p>' : '') + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>' + esc(o.no || 'Cancel') + '</button><button type="button" class="ed-btn ' + (o.danger ? 'is-red' : 'is-main') + '" data-yes autofocus>' + esc(o.ok || 'OK') + '</button></div>',
        (d, close) => (d.querySelector('[data-yes]').onclick = () => close(true))).then((v) => !!v);
    ui.ask = (o) => ui.dialog('<form method="dialog"><h2>' + esc(o.title) + '</h2><input class="ed-in" maxlength="' + (o.max || 100) + '" value="' + esc(o.value || '') + '" autofocus><div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="submit" class="ed-btn is-main">' + esc(o.ok || 'OK') + '</button></div></form>', (d, close) => {
        const i = d.querySelector('input');
        i.select();
        d.querySelector('form').onsubmit = (e) => {
            e.preventDefault();
            close(i.value);
        };
    });

    /** Waiting, over the whole page. */
    function wait(text) {
        const el = $('edWait');
        el.hidden = !text;
        if (text) el.innerHTML = '<div>' + ic('loader-circle', 'spin') + '<p>' + esc(text) + '</p></div>';
    }

    // A clip's menu (a right click on the timeline): a window of its choices in the middle over the dimmed
    // editor, like every menu in Meetly, never a list hanging where the click was. A click beside it, its X or
    // Esc closes it.
    let menuEl = null, menuBack = null;
    const closeMenu = () => {
        if (menuEl) menuEl.remove();
        if (menuBack) menuBack.remove();
        menuEl = menuBack = null;
    };
    ui.menu = function () {
        closeMenu();
        const f = E.selected();
        if (!f) return;
        const { item, track } = f, many = st.also.size > 0, pic = item.type === 'video' || item.type === 'image', m = E.media(item);
        const next = track.type === 'main' ? track.items[track.items.indexOf(item) + 1] : null;
        const list = [
            ['scissors', 'Cut here', 'S', () => E.split()], ['copy', 'Copy', 'Ctrl C', () => E.copy()], ['clipboard', 'Paste', 'Ctrl V', () => E.paste()], ['copy-plus', 'Duplicate', 'Ctrl D', () => E.duplicate()], null,
            !many && item.type !== 'sfx' && item.type !== 'audio' ? ['paintbrush', 'Copy its look', '', () => E.copyStyle()] : 0, E.canPasteStyle() ? ['paint-roller', 'Paste the look', '', () => E.pasteStyle()] : 0,
            !many && pic && track.type === 'main' ? ['layers', 'Put it on top of the video', '', () => E.toLayer()] : 0, !many && pic ? ['layers-plus', track.type === 'main' ? 'Put a copy on top of the video' : 'Put a copy on a new layer', 'Ctrl Shift D', () => E.copyToLayer()] : 0,
            !many && E.canCrop(f) ? ['crop', 'Crop it', 'Double-click', () => E.cropStart()] : 0, !many && pic && track.type === 'overlay' ? ['clapperboard', 'Make it part of the main video', '', () => E.toMain()] : 0,
            !many && track.type === 'overlay' && E.layerMoves(item, track).up ? ['bring-to-front', 'Bring forward', '', () => E.layerStep(-1)] : 0, !many && track.type === 'overlay' && E.layerMoves(item, track).down ? ['send-to-back', 'Send back', '', () => E.layerStep(1)] : 0,
            E.picked().some((x) => E.canDetach(x.item)) ? ['unplug', 'Detach audio', '', () => E.detach()] : 0,
            !many && E.detachedOf(item).clips.length && (item.type === 'audio' || E.detachedOf(item).sounds.length) ? ['link', 'Attach audio again', '', () => E.attach()] : 0,
            !many && next && next.start > R.end(item) + 0.01 ? ['fold-horizontal', 'Close the gap after it', '', () => E.closeGap(R.end(item))] : 0,
            !many && item.type === 'video' && track.type === 'main' ? ['snowflake', 'Freeze this moment (3 s)', '', () => E.freeze(3)] : 0,
            !many && item.type === 'video' && track.type === 'main' && Studio.AutoFrame ? ['sparkles', 'Auto reframe (everyone in view)', '', () => Studio.AutoFrame.open({ item })] : 0,
            !many && item.mediaId ? ['replace', 'Use another file here', '', () => ui.replace(item)] : 0, null, ['trash-2', 'Delete', 'Del', () => E.remove()],
        ].filter((x) => x !== 0);
        menuBack = document.createElement('div');
        menuBack.className = 'ed-menuback';
        menuEl = document.createElement('div');
        menuEl.className = 'ed-menu';
        menuEl.setAttribute('role', 'dialog');
        menuEl.setAttribute('aria-modal', 'true');
        menuEl.setAttribute('aria-label', many ? 'The picked clips' : 'This clip');
        menuEl.innerHTML = '<div class="ed-menuhead"><h2>' + (many ? 'The picked clips' : 'This clip') + '</h2><button type="button" class="ed-t" data-close aria-label="Close (Esc)" title="Close (Esc)">' + ic('x') + '</button></div>'
            + '<div class="ed-menubody" role="menu">' + list.map((i, n) => (i ? '<button type="button" role="menuitem" data-n="' + n + '">' + ic(i[0]) + '<span>' + esc(i[1]) + '</span><kbd>' + esc(i[2]) + '</kbd></button>' : '<hr>')).join('') + '</div>';
        document.body.append(menuBack, menuEl);
        menuEl.onclick = (e) => {
            if (e.target.closest('[data-close]')) return closeMenu();
            const b = e.target.closest('[data-n]');
            if (!b) return;
            closeMenu();
            list[Number(b.getAttribute('data-n'))][3]();
        };
        const first = menuEl.querySelector('[data-n]');
        if (first) first.focus({ preventScroll: true });
    };
    document.addEventListener('pointerdown', (e) => menuEl && !menuEl.contains(e.target) && closeMenu(), true);

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    // A phone or an upright tablet (the same test as studio-editor.css): the picture on top, the timeline under it
    // and the tabs at the bottom. A tab's panel, or the settings of what is picked, opens over the timeline as a
    // sheet, so the picture stays in view; its arrow (or the tab again) closes it.
    const stacked = matchMedia('(max-width: 760px), (max-width: 1100px) and (orientation: portrait)');
    let sheet = ''; // '', 'panel' or 'ins'
    function openSheet(which) {
        sheet = which || '';
        const ed = $('ed');
        ed.classList.toggle('is-sheet', !!sheet);
        ed.classList.toggle('is-sheet-panel', sheet === 'panel');
        ed.classList.toggle('is-sheet-ins', sheet === 'ins');
        $('edSetTab').classList.toggle('is-on', sheet === 'ins');
    }
    // a button in the settings that opens a panel (Filters, Music…) swaps the sheet for that panel
    ui.tabShown = () => {
        if (sheet === 'ins') openSheet('panel');
    };

    const btn = (id, icon, label, title, cls) => '<button type="button" id="' + id + '" class="' + (cls || 'ed-t') + '" title="' + esc(title || label) + '"' + (label ? '' : ' aria-label="' + esc(title) + '"') + '>' + ic(icon) + (label ? '<span>' + esc(label) + '</span>' : '') + '</button>';

    function build() {
        $('ed').innerHTML = '<header class="ed-top"><a class="ed-back" href="' + esc(C.routes.back) + '" title="Back to Recordings">' + ic('arrow-left') + '<span>Recordings</span></a>'
            + '<input id="edName" class="ed-name" maxlength="120" aria-label="Name of the video" spellcheck="false"><span id="edSaved" class="ed-saved" role="status"></span><span class="sp"></span>'
            + btn('edUndo', 'undo-2', '', 'Undo (Ctrl Z)') + btn('edRedo', 'redo-2', '', 'Redo (Ctrl Y)') + btn('edNew', 'folder-open', 'Open', 'Open another video or edit') + btn('edConvert', 'file-video', 'Convert', 'Convert & optimize: make a video on this computer smaller, or save it in another format') + btn('edHelp', 'circle-question-mark', 'Help', 'How it works, and the keys')
            + btn('edExport', 'download', 'Save video', 'Make the finished video', 'ed-btn is-main') + '</header>'
            + '<div class="ed-main"><nav class="ed-tabs" role="tablist" aria-label="Things to add"><button type="button" class="ed-settab" id="edSetTab" title="The settings of what is picked">' + ic('sliders-horizontal') + '<span>Settings</span></button>'
            + Object.entries(P.TABS).map(([k, [l, i]]) => '<button type="button" role="tab" data-tab="' + k + '">' + ic(i) + '<span>' + l + '</span></button>').join('') + '</nav>'
            + '<aside class="ed-panel" id="edPanel" aria-label="Things to add"></aside>'
            + '<section class="ed-mid"><div class="ed-stage" id="edStage"><div class="ed-box" id="edBox"><canvas id="edCanvas" width="1920" height="1080"></canvas><canvas id="edGuides"></canvas><div id="edHandles"></div></div><div id="edRead" class="ed-read" hidden></div><div id="edVoOver" class="ed-vo" hidden role="status"></div>'
            + '<div id="edCropBar" class="ed-cropbar" hidden>' + ic('crop') + '<span data-cropsay>Drag the edges to cut parts away. Drag inside to move the picture.</span><button type="button" class="ed-btn is-small" data-cropbar="whole">Whole picture</button><button type="button" class="ed-btn is-small is-main" data-cropbar="done">' + ic('check') + 'Done</button></div></div>'
            + '<div class="ed-transport"><span class="tc" id="edTime">0:00.0 / 0:00.0</span><span class="sp"></span>' + btn('edPrev', 'skip-back', '', 'To the last cut (↑)') + btn('edBack', 'chevron-left', '', 'One frame back (←)') + btn('edPlay', 'play', '', 'Play (Space)', 'ed-play') + btn('edFwd', 'chevron-right', '', 'One frame on (→)') + btn('edNext', 'skip-forward', '', 'To the next cut (↓)')
            + '<span class="sp"></span>' + btn('edBefore', 'square-split-horizontal', '', 'Hold: the video without filters and effects') + btn('edSnapPic', 'camera', 'Take a picture', 'Save the picture at the playhead (P)') + btn('edFull', 'maximize', '', 'Full screen (F)') + '</div></section>'
            + '<aside class="ed-ins" id="edIns" aria-label="Settings"></aside>'
            + '<div class="ed-sheetbar" id="edSheetBar"><i></i><button type="button" class="ed-t" id="edSheetClose" title="Close: the timeline again" aria-label="Close: the timeline again">' + ic('chevron-down') + '</button></div></div>'
            + '<div class="ed-split" id="edSplitBar" role="separator" aria-orientation="horizontal" title="Drag: more room for the timeline"></div>'
            + '<div class="ed-bottom" id="edBottom"><div class="ed-tools" id="edTools">' + btn('edCut', 'scissors', 'Cut', 'Cut at the playhead (S)') + btn('edDel', 'trash-2', 'Delete', 'Delete what is selected (Del)') + btn('edDup', 'copy-plus', 'Copy', 'Duplicate (Ctrl D)')
            + btn('edTrimL', 'arrow-left-to-line', '', 'Cut off everything before the playhead (Q)') + btn('edTrimR', 'arrow-right-to-line', '', 'Cut off everything after the playhead (W)') + btn('edDetach', 'unplug', 'Detach audio', 'Put the sound of the selected video clip on a row of its own, to move, cut or delete it apart from the picture') + btn('edVoice', 'mic', 'Record voice', 'Talk over the video: a new voice layer, recorded from the playhead (R)') + '<i class="bar"></i>'
            + btn('edMark', 'brackets', 'Mark a part', 'Mark a part of the video to cut out, keep, mute or save (I and O, or drag with Shift)') + btn('edSilence', 'audio-waveform', 'Cut silences', 'Find the quiet pauses and cut them out') + btn('edParts', 'scissors-line-dashed', 'Auto cut', 'Cut the video into parts at pauses (for Shorts, Reels or TikTok, or a length of your own), with a bumper before and after each, and save every part') + btn('edAiClips', 'sparkles', 'AI clips', 'The AI reads the whole video and picks the moments that work as Shorts, Reels or TikToks, each saved tall with your bumpers') + btn('edFlag', 'flag', '', 'Put a marker here (M)')
            + '<span class="sp"></span>' + btn('edGaps', 'fold-horizontal', 'Close gaps', 'On: when a part of the video is deleted or cut out, the clips after it move up. Off: they stay where they are and a gap is left') + btn('edLink', 'link', '', 'Layers and sounds move along when the video is cut') + btn('edMagnet', 'magnet', '', 'Stick to edges (hold Alt: not)') + '<i class="bar"></i>' + btn('edZoomOut', 'zoom-out', '', 'See more (−)') + '<input type="range" id="edZoom" min="0" max="1000" value="300" aria-label="Zoom of the timeline">' + btn('edZoomIn', 'zoom-in', '', 'See closer (+)') + btn('edFitTl', 'move-horizontal', 'All', 'The whole video in view (Shift Z)') + '</div>'
            + '<div class="ed-rangebar" id="edRange" hidden></div><div class="ed-tl" id="edTl"></div></div>'
            + '<div class="ed-start" id="edStart"></div><div class="ed-wait" id="edWait" hidden></div><div class="ed-drop" id="edDrop" hidden><div>' + ic('import') + '<p>Drop it here</p></div></div><div class="ed-toasts" id="edToasts" role="status" aria-live="polite"></div>';

        const click = (id, fn) => ($(id).onclick = fn);
        document.querySelectorAll('.ed-tabs [data-tab]').forEach((b) => (b.onclick = () => {
            const tab = b.getAttribute('data-tab');
            // under the picture a second tap on the open tab closes it, and the timeline shows again
            if (stacked.matches && sheet === 'panel' && P.tab === tab) return openSheet('');
            P.show(tab);
            if (stacked.matches) openSheet('panel');
        }));
        click('edSetTab', () => openSheet(sheet === 'ins' ? '' : 'ins'));
        click('edSheetClose', () => openSheet(''));
        click('edUndo', () => E.undo());
        click('edRedo', () => E.redo());
        click('edHelp', help);
        click('edNew', () => start(true));
        click('edConvert', () => Studio.Convert.open());
        click('edExport', () => exporting());
        click('edPlay', () => E.toggle());
        click('edBack', () => E.step(-1));
        click('edFwd', () => E.step(1));
        click('edPrev', () => E.jump(-1));
        click('edNext', () => E.jump(1));
        click('edFull', fullscreen);
        click('edSnapPic', () => picture());
        click('edCut', () => E.split());
        click('edDel', () => (E.picked().length ? E.remove() : ui.toast('info', 'Click something on the timeline first.')));
        click('edDup', () => (E.picked().length ? E.duplicate() : ui.toast('info', 'Click something on the timeline first.')));
        click('edTrimL', () => E.trimHere(-1));
        click('edTrimR', () => E.trimHere(1));
        click('edDetach', () => (attachable() ? E.attach() : E.detach()));
        click('edVoice', () => (E.voice.state === 'idle' ? voiceLayer() : E.voice.toggle()));
        E.voice.on('change', voiceShown);
        E.voice.on('tick', voiceShown);
        click('edGaps', () => {
            const on = !E.closing();
            E.setCloseGaps(on);
            ui.toast('info', on ? 'Close gaps: when you delete or cut out a part, the clips after it move up.' : 'Gaps stay: when you delete or cut out a part, the clips after it keep their places. Click a gap to close it.');
        });
        click('edMark', () => {
            if (st.range) return E.setRange(null);
            if (!(E.length() > 0)) return;
            const a = Math.min(st.time, Math.max(0, E.length() - 1));
            E.setRange({ a, b: Math.min(E.length(), a + Math.max(1, Math.min(10, E.length() / 5))) });
        });
        click('edSilence', () => ui.silences());
        click('edParts', () => Studio.Parts.open());
        click('edAiClips', () => Studio.AiClips.open());
        click('edFlag', () => E.addMarker());
        click('edLink', () => {
            const on = st.p.link === false;
            E.change(() => (st.p.link = on));
            ui.toast('info', on ? 'Linked: texts, layers and sounds move along when you cut the video.' : 'Not linked: texts, layers and sounds stay where they are when you cut the video.');
        });
        click('edMagnet', () => {
            st.snap = !st.snap;
            ui.transport(true);
        });
        click('edZoomIn', () => E.setZoom(st.zoom * 1.5));
        click('edZoomOut', () => E.setZoom(st.zoom / 1.5));
        click('edFitTl', () => E.fitTimeline());
        $('edZoom').oninput = (e) => E.zoomSlide(Number(e.target.value));
        $('edName').onchange = (e) => {
            st.name = e.target.value.trim() || 'My video';
            e.target.value = st.name;
            E.dirty();
        };
        const before = $('edBefore'), plain = (on) => {
            E.before = on ? without : null;
            E.redraw();
        };
        before.onpointerdown = () => plain(true);
        before.onpointerup = before.onpointerleave = () => plain(false);

        // more or less room for the timeline
        const bar = $('edSplitBar'), bottom = $('edBottom');
        const height = (h) => {
            bottom.style.height = Math.max(150, Math.min(innerHeight * 0.65, h)) + 'px';
        };
        height(Number(localStorage.getItem('meetly.editor.tl')) || Math.max(230, innerHeight * 0.32));
        bar.onpointerdown = (e) => {
            bar.setPointerCapture(e.pointerId);
            const y = e.clientY, h = bottom.offsetHeight;
            bar.onpointermove = (ev) => height(h + y - ev.clientY);
            bar.onpointerup = () => {
                bar.onpointermove = bar.onpointerup = null;
                try {
                    localStorage.setItem('meetly.editor.tl', bottom.offsetHeight);
                } catch (err) { /* this visit only */ }
            };
        };
    }

    // ------------------------------------------------------------------
    // A voice over the video (studio-voice.js)
    // ------------------------------------------------------------------

    /** A new voice layer, ready at the bottom of the timeline, with Sound › Record voice open. */
    function voiceLayer() {
        E.voice.arm(null);
        if (E.voice.state !== 'armed') return;
        ui.voicePanel();
        const tl = $('edTl');
        tl.scrollTop = tl.scrollHeight;
    }
    ui.voicePanel = () => {
        P.show('sound', 'voice');
        if (stacked.matches) openSheet('panel');
    };
    let voiceFace = '';
    /** The bar's button and the sign on the picture follow the recording. */
    function voiceShown() {
        const V = E.voice, s = V.state, live = V.live() || { count: 3, seconds: 0 }, b = $('edVoice'), over = $('edVoOver');
        const time = Studio.time(live.seconds || 0);
        const face = s === 'counting' || s === 'recording' ? ic('square') + '<span>Stop' + (s === 'recording' ? ' ' + time : '') + '</span>'
            : s === 'saving' ? ic('loader-circle', 'spin') + '<span>Saving…</span>'
                : s === 'armed' ? '<i class="vo-dot"></i><span>Start recording</span>' : ic('mic') + '<span>Record voice</span>';
        const sign = s === 'counting' ? '<b>' + live.count + '</b><span>Get ready to talk</span>'
            : s === 'recording' ? '<i class="ed-dot"></i><span>Recording ' + time + '</span><small>R or Esc to stop</small>'
                : s === 'saving' ? ic('loader-circle', 'spin') + '<span>Saving your voice…</span>' : '';
        if (face + sign + s === voiceFace) return;
        voiceFace = face + sign + s;
        b.innerHTML = face;
        b.title = s === 'armed' ? 'Start recording your voice at the playhead (R)' : s === 'counting' || s === 'recording' ? 'Stop recording (R or Esc)' : s === 'saving' ? 'Saving your voice' : 'Talk over the video: a new voice layer, recorded from the playhead (R)';
        b.classList.toggle('is-rec', s !== 'idle');
        b.disabled = s === 'saving';
        over.hidden = !sign;
        over.className = 'ed-vo is-' + s;
        over.innerHTML = sign;
    }

    /** The edit as it was filmed: no filters, colours or effects (to compare). */
    function without(p) {
        return Object.assign({}, p, {
            tracks: p.tracks.map((t) => Object.assign({}, t, {
                items: t.items.filter((i) => i.type !== 'fx').map((i) => (i.type === 'video' || i.type === 'image' ? Object.assign({}, i, { look: null, adj: null, lut: null, fx: null, filters: null }) : i)),
            })),
        });
    }

    function fullscreen() {
        if (document.fullscreenElement) document.exitFullscreen();
        else $('edStage').requestFullscreen().catch(() => null);
    }

    let shown = '';
    ui.transport = function (all) {
        $('edTime').textContent = Studio.time(st.time, true) + ' / ' + Studio.time(E.length(), true);
        const key = [st.playing, st.snap, st.p && st.p.link, st.p && st.p.closeGaps].join();
        if (key === shown && !all) return;
        shown = key;
        $('edPlay').innerHTML = ic(st.playing ? 'pause' : 'play');
        $('edPlay').title = st.playing ? 'Pause (Space)' : 'Play (Space)';
        $('edPlay').setAttribute('aria-label', $('edPlay').title);
        $('edMagnet').classList.toggle('is-on', st.snap);
        $('edLink').classList.toggle('is-on', !!st.p && st.p.link !== false);
        $('edLink').innerHTML = ic(st.p && st.p.link === false ? 'unlink' : 'link');
        $('edGaps').classList.toggle('is-on', E.closing());
        $('edGaps').setAttribute('aria-pressed', String(E.closing()));
        if (!st.playing) P.sync();
    };
    ui.top = function () {
        $('edUndo').disabled = !st.undo.length;
        $('edRedo').disabled = !st.redo.length;
        const has = E.length() > 0;
        ['edExport', 'edCut', 'edMark', 'edSilence', 'edParts', 'edAiClips', 'edPlay', 'edSnapPic', 'edFlag'].forEach((id) => ($(id).disabled = !has));
        const some = E.picked().length > 0;
        $('edDel').disabled = $('edDup').disabled = !some;
        // under the picture, the Settings tab shows that something is picked
        $('edSetTab').classList.toggle('has-sel', some);
        // Detach audio, or Attach audio for a clip whose sound was detached (or that sound)
        const back = attachable(), d = $('edDetach');
        d.disabled = !back && !E.picked().some((f) => E.canDetach(f.item));
        d.innerHTML = ic(back ? 'link' : 'unplug') + '<span>' + (back ? 'Attach audio' : 'Detach audio') + '</span>';
        d.title = back ? 'Put the sound back into its video clip' : 'Put the sound of the selected video clip on a row of its own, to move, cut or delete it apart from the picture';
        P.sync();
    };
    /** Is what is selected a clip whose sound was detached, or that sound (with its clip still there)? */
    function attachable() {
        const f = E.selected();
        if (!f || E.picked().some((x) => E.canDetach(x.item))) return false;
        const d = E.detachedOf(f.item);
        return d.clips.length > 0 && (f.item.type === 'audio' || d.sounds.length > 0);
    }
    ui.media = () => P.tab === 'media' && P.draw();
    ui.saved = function (state, e) {
        const el = $('edSaved');
        el.className = 'ed-saved is-' + state;
        el.innerHTML = state === 'saved' ? ic('check') + 'Edit kept on this computer' : state === 'error' ? ic('triangle-alert') + 'Not kept: ' + esc((e && e.message) || 'the browser is full') : '';
    };
    ui.range = function () {
        const el = $('edRange'), r = st.range;
        el.hidden = !r;
        $('edMark').classList.toggle('is-on', !!r);
        if (!r) return;
        if (!el.firstChild) {
            el.innerHTML = '<b></b><span></span>' + [['cut', 'scissors', 'Cut this out'], ['keep', 'crop', 'Keep only this'], ['mute', 'volume-x', 'Mute it'], ['blur', 'scan-eye', 'Blur a spot'], ['save', 'download', 'Save only this']].map(([k, i, l]) => '<button type="button" class="ed-t" data-r="' + k + '">' + ic(i) + '<span>' + l + '</span></button>').join('') + '<button type="button" class="ed-t" data-r="none" title="Unmark" aria-label="Unmark">' + ic('x') + '</button>';
            el.onclick = (e) => {
                const b = e.target.closest('[data-r]'), k = b && b.getAttribute('data-r'), q = st.range;
                if (!k || !q) return;
                if (k === 'cut') {
                    const n = E.cutOut([[q.a, q.b]]);
                    ui.toast('success', Studio.time(n, true) + ' cut out' + (E.closing() ? '' : ', and a gap is left (Close gaps is off)') + '. Ctrl Z brings it back.');
                } else if (k === 'keep') E.keepOnly(q.a, q.b);
                else if (k === 'mute') E.muteRange(q.a, q.b);
                else if (k === 'save') exporting(true);
                else if (k === 'blur') {
                    E.seek(q.a);
                    const it = E.addArea('blur');
                    E.change(() => {
                        it.start = q.a;
                        it.out = q.b - q.a;
                    });
                    ui.toast('info', 'Drag the box over what should not be seen.');
                } else E.setRange(null);
            };
        }
        el.firstChild.textContent = 'Marked';
        el.children[1].textContent = Studio.time(r.a, true) + ' to ' + Studio.time(r.b, true) + ' (' + Studio.time(r.b - r.a, true) + ')';
    };

    // ------------------------------------------------------------------
    // Opening files
    // ------------------------------------------------------------------

    /** Files into the edit. place(media) → where on the timeline (E.addMedia's options), or null: only into the list. */
    ui.files = async function (promise, place) {
        const files = (await promise) || [];
        if (!files.length) return;
        const got = [];
        for (const { file, handle } of files) {
            if (/\.(srt|vtt)$/i.test(file.name)) {
                await subtitles(file);
                continue;
            }
            wait('Opening ' + file.name + '…');
            try {
                got.push(await M.add(file, handle));
            } catch (e) {
                ui.toast('error', e.message);
            }
        }
        wait(null);
        ui.media();
        E.dirty();
        for (const m of got) {
            const empty = !E.main().items.length;
            const at = place ? place(m) : empty && m.kind !== 'audio' ? {} : null;
            if (at) E.addMedia(m.id, at);
        }
        if (got.length && !place && P.tab !== 'media') P.show('media');
        return got;
    };
    ui.pick = async function (kind, opts) {
        const list = await M.pick(kind, true);
        if (opts) return ui.files(list, (m) => (m.kind === 'audio' ? opts : null));
        return ui.files(list);
    };
    ui.relink = async function (id) {
        const m = M.items.get(id);
        if (!m) return;
        if (m.missing === 'permission') {
            await M.allow();
            if (!m.missing) return refreshed();
        }
        const [got] = await M.pick(m.kind, false);
        if (!got) return;
        wait('Opening ' + got.file.name + '…');
        try {
            let ok = await M.relink(id, got.file, got.handle);
            wait(null);
            if (!ok && (await ui.confirm({ title: 'Another file?', body: 'This edit used “' + m.name + '”. Use “' + got.file.name + '” in its place?', ok: 'Use it' }))) {
                wait('Opening ' + got.file.name + '…');
                ok = await M.relink(id, got.file, got.handle, true);
            }
            if (ok) refreshed();
        } catch (e) {
            ui.toast('error', e.message);
        }
        wait(null);
    };
    function refreshed() {
        E.dropPlayers();
        E.refresh();
        ui.media();
    }
    ui.replace = async function (item) {
        const [got] = await M.pick(item.type === 'audio' ? 'audio' : 'any', false);
        if (!got) return;
        wait('Opening ' + got.file.name + '…');
        try {
            const m = await M.add(got.file, got.handle);
            E.replace(item, m.id);
        } catch (e) {
            ui.toast('error', e.message);
        }
        wait(null);
        ui.media();
    };
    async function subtitles(file) {
        try {
            const n = E.addSubtitles(await file.text(), P.TEXTS.find((p) => p.name === 'Boxed caption'));
            ui.toast('success', n + ' subtitles are on the timeline. Change the look of one, copy it, select the others and paste the look.');
        } catch (e) {
            ui.toast('error', e.message);
        }
    }
    ui.subtitles = function () {
        const el = document.createElement('input');
        el.type = 'file';
        el.accept = '.srt,.vtt';
        el.onchange = () => el.files[0] && subtitles(el.files[0]);
        el.click();
    };
    ui.logo = async function () {
        try {
            wait('Getting your logo…');
            const res = await fetch(C.brand.logoUrl);
            if (!res.ok) throw new Error('Your logo could not be opened. Upload it again in Settings › Brand.');
            const blob = await res.blob();
            const ext = (blob.type.split('/')[1] || 'png').replace('svg+xml', 'svg').replace('jpeg', 'jpg');
            const m = await M.add(new File([blob], 'My logo.' + ext, { type: blob.type || 'image/png', lastModified: 1 }));
            wait(null);
            const item = E.addMedia(m.id, { overlay: true, time: 0 });
            E.change(() => {
                const w = Math.min(0.14, (0.14 * st.p.height * (m.width / m.height)) / st.p.width), h = (w * st.p.width * m.height) / m.width / st.p.height;
                Object.assign(item, { whole: true, out: Math.max(1, E.length()), radius: 0 });
                Object.assign(item.box, { w, x: 0.97 - w / 2, y: 0.04 * (st.p.width / st.p.height) + h / 2 });
            });
            ui.media();
        } catch (e) {
            wait(null);
            ui.toast('error', e.message);
        }
    };

    // ------------------------------------------------------------------
    // The first screen
    // ------------------------------------------------------------------

    /** What the meeting recorder kept in this browser: its folder, and each recording's file (meet-recorder.js). */
    function recorder(key) {
        return new Promise((resolve) => {
            const req = indexedDB.open('meetly-recorder', 1);
            req.onupgradeneeded = () => req.result.createObjectStore('kv');
            req.onerror = () => resolve(null);
            req.onsuccess = () => {
                const db = req.result;
                try {
                    const op = db.transaction('kv').objectStore('kv').get(key);
                    op.onsuccess = () => (db.close(), resolve(op.result || null));
                    op.onerror = () => (db.close(), resolve(null));
                } catch (e) {
                    db.close();
                    resolve(null);
                }
            };
        });
    }
    const allowed = ui.allowed = async (h, mode) => {
        try {
            return (await h.queryPermission({ mode })) === 'granted' || (await h.requestPermission({ mode })) === 'granted';
        } catch (e) {
            return false;
        }
    };

    async function begin(file, handle, about) {
        wait('Opening ' + file.name + '…');
        try {
            M.clear();
            const m = await M.add(file, handle);
            st.sized = false;
            E.open({ name: (about && about.title) || file.name.replace(/\.[^.]+$/, ''), recordingId: about ? about.id : null, project: E.blank() });
            opened();
            E.addMedia(m.id);
            st.undo = [];
            E.select(null);
            P.show('media');
            Store.persist();
            E.save();
        } catch (e) {
            ui.toast('error', e.message);
        }
        wait(null);
    }
    async function openRecording(rec) {
        const kept = await recorder('file-' + rec.id);
        if (kept && kept.handle && (await allowed(kept.handle, 'read'))) {
            try {
                return await begin(await kept.handle.getFile(), kept.handle, rec);
            } catch (e) { /* moved or deleted: it is picked instead */ }
        }
        const dir = await recorder('folder');
        ui.toast('info', 'Choose the file of “' + rec.title + '”' + (dir ? '. It was saved in “' + dir.name + '”.' : ' on this computer.'));
        const [got] = await M.pick('video', false, dir || undefined);
        if (got) begin(got.file, got.handle, rec);
    }
    async function openProject(id) {
        const row = await Store.get('projects', id).catch(() => null);
        if (!row) return ui.toast('error', 'This edit is not in this browser any more.');
        wait('Opening “' + row.name + '”…');
        M.clear();
        const waiting = await M.load(row.media || []);
        if (waiting.some((w) => w.needs === 'permission')) {
            wait('Your browser asks to open the files again: press Allow.');
            await M.allow();
        }
        st.sized = true;
        try {
            E.open(row);
        } catch (e) {
            wait(null);
            return ui.toast('error', 'This edit could not be opened: ' + e.message);
        }
        opened();
        P.show('media');
        wait(null);
        const missing = Array.from(M.items.values()).filter((m) => m.missing && E.usedMedia().has(m.id));
        if (missing.length) {
            await ui.dialog('<h2>' + (missing.length === 1 ? 'One file is missing' : missing.length + ' files are missing') + '</h2><p>Your edit is here, but the browser can’t find ' + (missing.length === 1 ? 'this file' : 'these files') + ' by itself. Show it where ' + (missing.length === 1 ? 'it is' : 'they are') + ':</p><div class="ed-list" id="edMissing"></div><div class="ed-acts"><button type="button" class="ed-btn is-main" data-close>Done</button></div>', (d) => {
                const list = () => (d.querySelector('#edMissing').innerHTML = missing.map((m) => '<button type="button" data-id="' + m.id + '"' + (m.missing ? '' : ' disabled') + '>' + ic(m.missing ? 'folder-search' : 'check') + '<span><b>' + esc(m.name) + '</b><small>' + (m.missing ? 'Choose this file' : 'Found') + '</small></span></button>').join(''));
                list();
                d.onclick = async (e) => {
                    const b = e.target.closest('[data-id]');
                    if (!b) return;
                    await ui.relink(b.getAttribute('data-id'));
                    list();
                };
            });
        }
    }
    function opened() {
        $('edStart').hidden = true;
        document.title = st.name + ' · Video editor';
        $('edName').value = st.name;
        ui.saved('');
        ui.transport(true);
    }

    async function start(again) {
        if (again && st.dirty) await E.save();
        E.pause();
        const el = $('edStart'), projects = await Store.projects(), recs = C.recordings || [], one = !again && C.recording;
        const kept = new Set();
        await Promise.all(recs.map(async (r) => (await recorder('file-' + r.id)) && kept.add(r.id)));
        const no = X.missing();
        el.hidden = false;
        el.innerHTML = '<div class="in">' + (st.p ? '<button type="button" class="ed-btn x" data-s="close">' + ic('x') + 'Back to my edit</button>' : '<a class="ed-back" href="' + esc(C.routes.back) + '">' + ic('arrow-left') + '<span>Recordings</span></a>')
            + '<h1>Video editor</h1><p class="lead">Cut your recordings, add titles, music, filters and layers. Everything happens on this computer: your videos are never uploaded.</p>'
            + (no ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(no) + '</span></p>' : '')
            + (one ? '<div class="one">' + ic('clapperboard') + '<span><b>' + esc(one.title) + '</b><small>' + esc([one.date, one.duration].filter(Boolean).join(' · ')) + '</small></span><button type="button" class="ed-btn is-main" data-s="rec" data-id="' + one.id + '">Edit this recording</button></div>' : '')
            + '<div class="cards"><button type="button" class="card' + (one ? '' : ' is-main') + '" data-s="file">' + ic('folder-open') + '<b>Open a video</b><small>Any MP4, MOV or WebM on this computer. You can drop it here too.</small></button>'
            + '<button type="button" class="card" data-s="blank">' + ic('square-plus') + '<b>Start empty</b><small>From photos, clips, titles and music</small></button>'
            + '<button type="button" class="card" data-s="convert">' + ic('file-video') + '<b>Convert &amp; optimize</b><small>Make a video smaller, or save it as MP4, WebM, MOV or only its sound</small></button></div>'
            + (projects.length ? '<h2>Go on with an edit</h2><div class="list">' + projects.slice(0, 24).map((p) => '<div class="row"><button type="button" data-s="project" data-id="' + esc(p.id) + '"><i' + (p.thumb ? ' style="background-image:url(&quot;' + esc(p.thumb) + '&quot;)"' : '') + '>' + (p.thumb ? '' : ic('film')) + '</i><span><b>' + esc(p.name) + '</b><small>' + Studio.time(p.seconds || 0) + ' · ' + esc(new Date(p.updated).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })) + '</small></span></button><button type="button" class="del" data-s="forget" data-id="' + esc(p.id) + '" data-name="' + esc(p.name) + '" title="Delete this edit" aria-label="Delete ' + esc(p.name) + '">' + ic('trash-2') + '</button></div>').join('') + '</div><p class="ed-hint">Edits are kept in this browser, on this device only.</p>' : '')
            + (recs.length ? '<h2>Your recordings</h2><div class="list">' + recs.map((r) => '<div class="row"><button type="button" data-s="rec" data-id="' + r.id + '"><i>' + ic('clapperboard') + '</i><span><b>' + esc(r.title) + '</b><small>' + esc([r.date, r.duration].filter(Boolean).join(' · ')) + (kept.has(r.id) ? ' · on this computer' : '') + '</small></span></button></div>').join('') + '</div>' : '') + '</div>';
        el.scrollTop = 0;
        el.onclick = async (e) => {
            const b = e.target.closest('[data-s]'), k = b && b.getAttribute('data-s'), id = b && b.getAttribute('data-id');
            if (!k) return;
            if (k === 'close') return opened();
            if (k === 'file') {
                const [got] = await M.pick('video', false);
                return got && begin(got.file, got.handle);
            }
            if (k === 'blank') {
                M.clear();
                st.sized = false;
                E.open({ name: 'My video', project: E.blank() });
                opened();
                return P.show('media');
            }
            if (k === 'convert') return Studio.Convert.open();
            if (k === 'rec') return openRecording([one, ...recs].find((r) => r && String(r.id) === id));
            if (k === 'project') return openProject(id);
            if (k === 'forget' && (await ui.confirm({ title: 'Delete the edit “' + b.getAttribute('data-name') + '”?', body: 'Only the edit goes. Your videos and the ones you saved stay on your computer.', ok: 'Delete', danger: true }))) {
                if (st.id === id) st.dirty = false;
                await Store.removeProject(id).catch(() => null);
                if (st.id === id) return location.reload();
                start(again);
            }
        };
    }

    // ------------------------------------------------------------------
    // Cutting silences
    // ------------------------------------------------------------------

    ui.silences = function () {
        const clips = E.main().items.filter((i) => i.type === 'video' && !i.muted && (E.media(i) || {}).hasAudio);
        if (!clips.length) return ui.toast('info', 'The main video has no sound to look for silences in.');
        E.pause();
        const o = { min: 0.8, pad: 0.15, level: 0.5 };
        let timer = null;
        return ui.dialog('<h2>Cut out silences</h2><p>Finds the pauses where nobody talks and cuts them all out at once.</p>'
            + '<label class="ed-slide">Cut pauses longer than<output></output><input type="range" data-o="min" min="0.3" max="4" step="0.1" value="0.8"></label>'
            + '<label class="ed-slide">Leave before and after words<output></output><input type="range" data-o="pad" min="0" max="0.6" step="0.05" value="0.15"></label>'
            + '<label class="ed-slide">What counts as quiet<output></output><input type="range" data-o="level" min="0" max="1" step="0.05" value="0.5"></label>'
            + '<div class="ed-found" id="edFound" role="status"></div><canvas id="edQuiet" width="880" height="90"></canvas>'
            + '<div class="ed-acts"><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-go disabled>' + ic('scissors') + 'Cut them out</button></div>', (d, close) => {
            let found = null;
            const go = d.querySelector('[data-go]');
            const say = { min: (v) => v.toFixed(1) + ' s', pad: (v) => v.toFixed(2) + ' s', level: (v) => (v < 0.35 ? 'Only real silence' : v > 0.65 ? 'Soft noises too' : 'Normal') };
            const look = () => {
                d.querySelectorAll('[data-o]').forEach((i) => {
                    o[i.getAttribute('data-o')] = Number(i.value);
                    i.parentNode.querySelector('output').textContent = say[i.getAttribute('data-o')](Number(i.value));
                });
                found = E.quietParts(o);
                const el = d.querySelector('#edFound');
                if (!found) {
                    const p = clips.map((i) => M.peaks(i.mediaId)).find((x) => x && !x.done);
                    if (p) {
                        el.innerHTML = ic('loader-circle', 'spin') + ' Listening to the video… ' + Math.round(p.progress * 100) + '%';
                        timer = setTimeout(look, 400);
                    } else el.textContent = 'The sound of this video could not be read.';
                    go.disabled = true;
                    return;
                }
                const gone = found.reduce((n, r) => n + r[1] - r[0], 0);
                go.disabled = !found.length;
                el.innerHTML = found.length ? '<b>' + found.length + (found.length === 1 ? ' pause' : ' pauses') + '</b>, ' + Studio.time(gone) + ' in all. The video gets ' + Studio.time(E.length() - gone) + ' long.' : 'No pauses like that. Try shorter pauses, or let soft noises count.';
                paint(d.querySelector('#edQuiet'));
            };
            const paint = (c) => {
                const g = c.getContext('2d'), len = E.length();
                g.clearRect(0, 0, c.width, c.height);
                g.fillStyle = 'rgba(239,68,68,.35)';
                for (const [a, b] of found) g.fillRect((a / len) * c.width, 0, Math.max(1, ((b - a) / len) * c.width), c.height);
                g.fillStyle = '#7dd3fc';
                for (const item of clips) {
                    const p = M.peaks(item.mediaId), x0 = (item.start / len) * c.width, x1 = (R.end(item) / len) * c.width, k = (item.out - item.in) / Math.max(1, x1 - x0) / M.BUCKET;
                    for (let x = 0; x < x1 - x0; x++) {
                        let top = 0;
                        const s = Math.floor(item.in / M.BUCKET + x * k);
                        for (let i = s, e = Math.max(s + 1, Math.min(s + 600, s + k)); i < e; i++) if (p.data[i] > top) top = p.data[i];
                        const h = Math.max(1, (top / 255) * c.height);
                        g.fillRect(x0 + x, (c.height - h) / 2, 1, h);
                    }
                }
            };
            d.querySelectorAll('[data-o]').forEach((i) => (i.oninput = () => {
                clearTimeout(timer);
                look();
            }));
            go.onclick = () => close(found);
            d.addEventListener('close', () => clearTimeout(timer));
            look();
        }).then((found) => {
            if (!found) return;
            const gone = E.cutOut(found, { close: true });
            ui.toast('success', found.length + (found.length === 1 ? ' pause' : ' pauses') + ' cut out: the video is ' + Studio.time(gone) + ' shorter. Ctrl Z brings them back.');
        });
    };

    // ------------------------------------------------------------------
    // Saving the video
    // ------------------------------------------------------------------

    let folder; // the folder's handle; null: Downloads
    async function savedFolder() {
        if (folder === undefined) folder = canFolder ? (await Store.get('kv', 'folder').catch(() => null)) || (await recorder('folder')) || null : null;
        return folder;
    }
    async function chooseFolder() {
        try {
            const dir = await window.showDirectoryPicker(Object.assign({ id: 'meetly-recordings', mode: 'readwrite' }, folder ? { startIn: folder } : { startIn: 'videos' }));
            folder = dir;
            await Store.put('kv', 'folder', dir).catch(() => null);
        } catch (e) {
            if (e.name !== 'AbortError') ui.toast('error', 'This folder can’t be used: ' + e.message);
        }
        return folder;
    }
    const env = () => ({ theme: E.theme, logo: E.logo, ready: E.assetsReady, length: E.length() });
    const fileName = () => X.cleanName(/edited/i.test(st.name) ? st.name : st.name + ' (edited)');
    // for Auto cut (studio-parts.js), which saves the same way
    ui.exportEnv = env;
    ui.fileName = fileName;
    ui.folderNow = savedFolder;
    ui.chooseFolder = chooseFolder;

    /** Take a picture: the finished video's picture at the playhead (its layers, filters and effects), into the folder. */
    async function picture() {
        const c = document.createElement('canvas');
        c.width = st.p.width;
        c.height = st.p.height;
        E.frame(c, Math.min(st.time, Math.max(0, E.length() - 0.001)));
        if (window.MeetlySnap) window.MeetlySnap.flash($('edBox'));
        const dir = await savedFolder();
        const target = dir && (await allowed(dir, 'readwrite')) ? { dir } : null;
        try {
            const got = await X.put(await X.picture(c, 'image/png'), X.cleanName(st.name + ' at ' + Studio.time(st.time).replace(/:/g, '.')), 'png', target);
            ui.toast('success', '“' + got.name + '” is in ' + (got.where ? 'the folder “' + got.where + '”.' : 'your Downloads.'));
        } catch (e) {
            ui.toast('error', e.message);
        }
    }

    /**
     * Where a saved video can go next ("Your video is ready", and AI clips' Post them one by one): buttons of one width,
     * two by two (Send to Google Drive or Dropbox, Upload to YouTube, Post to Facebook, Schedule in DS AXIS for admins,
     * Also put it online, Make it smaller), and the form each opens. Returns { forms, buttons }, the HTML to put in the
     * window (the forms above the buttons), and wire(box), called once they are in box.
     *
     * got: { file, name, seconds, width, height, format }. opts: { kind ('sound': none of them), title and text (the
     * post's title and its description or caption, each a string or a function read when a form opens), at() (the
     * "Later" time the forms start at, datetime-local in Philippine time; none, or a past one: Now), cloud (send it to
     * Google Drive or Dropbox at once), over and fitMb (Make it smaller fits it under fitMb MB), online and shrink
     * (false: not offered), busy(on) (the window stays open while it sends), sent(where, at) (it went up, or is
     * scheduled: 'youtube', 'facebook' or 'axis', at its time or null for now) }.
     */
    ui.sendOn = function (got, opts) {
        opts = opts || {};
        const video = opts.kind !== 'sound';
        const value = (x) => String((typeof x === 'function' ? x() : x) || '');
        // Google Drive or Dropbox: the connected one, or (when Meetly offers them) a way to connect one
        const drive = video && (C.drive || C.routes.connectCloud);
        const driveName = () => (C.drive ? C.drive.name : 'Google Drive or Dropbox');
        const tube = video && C.routes.youtube;
        const book = video && C.routes.facebook;
        const online = video && opts.online !== false && C.online && window.MeetlyOnline;
        // LemonJuice admins: into DS AXIS Studio and scheduled there (studio-axis.js)
        const axis = video && C.axis && Studio.Axis;
        const shrink = video && opts.shrink !== false && Studio.Convert;
        const busy = (on) => {
            E.busy = on;
            if (opts.busy) opts.busy(on);
        };
        const sent = (where, at) => opts.sent && opts.sent(where, at || null);
        // a time in the Philippines (UTC+8, no summer time), as datetime-local wants it
        const phTime = (minutes) => new Date(Date.now() + (8 * 60 + minutes) * 60000).toISOString().slice(0, 16);
        /** The "Later" time the forms start at, while it is still ahead; null: Now. */
        const pickAt = () => {
            const at = opts.at ? String(opts.at() || '').slice(0, 16) : '';
            return at && at > phTime(11) ? at : null;
        };
        const forms = '<div id="edSend"></div><div id="edTube"></div><div id="edFb"></div><div id="edAxis"></div><div id="edOnline"></div>';
        // where it can go next: buttons of one width, two by two
        const buttons = '<div class="ed-acts ed-sendon">' + (drive ? '<button type="button" class="ed-btn" data-a="send">' + ic('cloud-upload') + 'Send to ' + esc(driveName()) + '</button>' : '')
            + (tube ? '<button type="button" class="ed-btn" data-a="youtube" title="Upload it to your own YouTube channel">' + ic('youtube') + 'Upload to YouTube</button>' : '')
            + (book ? '<button type="button" class="ed-btn" data-a="facebook" title="Post it on your own Facebook Page, now or later">' + ic('facebook') + 'Post to Facebook</button>' : '')
            + (axis ? '<button type="button" class="ed-btn" data-a="axis" title="Into DS AXIS Studio, and scheduled with the Scheduler’s options (admins only)">' + ic('calendar-clock') + 'Schedule in DS AXIS</button>' : '')
            + (online ? '<button type="button" class="ed-btn" data-a="online" title="Upload it to your LemonJuice storage and get a link anyone can watch it at">' + ic('globe') + 'Also put it online</button>' : '')
            + (shrink ? '<button type="button" class="ed-btn" data-a="shrink" title="Convert & optimize: a smaller copy, or another format">' + ic('file-video') + 'Make it smaller</button>' : '')
            + '</div>';
        const wire = (box) => {
            const send = async () => {
                const b = box.querySelector('[data-a="send"]'), say = box.querySelector('#edSend');
                if (b) b.remove();
                busy(true);
                say.innerHTML = '<div class="ed-bar"><i></i></div><p>Sending to ' + esc(driveName()) + '… Keep this tab open.</p>';
                const upload = Studio.uid('up');
                try {
                    const cloud = await window.MeetlyCloud.send(got.file, {
                        url: C.routes.cloud, name: got.name, api: (url, body) => Studio.api('POST', url, Object.assign({ upload }, body)).then((x) => x.data),
                        onProgress: (p) => (say.querySelector('i').style.width = Math.round(p * 100) + '%'),
                    });
                    const where = (cloud && cloud.name) || driveName();
                    say.innerHTML = '<p class="ed-ok">' + ic('cloud-check') + 'Saved to ' + esc(where) + '. ' + (cloud && cloud.url ? '<a href="' + esc(cloud.url) + '" target="_blank" rel="noopener">Open it there</a>' : '') + '</p>';
                } catch (e) {
                    // nothing connected yet: connect one in Settings (another tab), then send from here
                    const unlinked = e.status === 409 && C.routes.connectCloud;
                    say.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(e.message) + (unlinked ? ' <a href="' + esc(C.routes.connectCloud) + '" target="_blank" rel="noopener">Open Settings</a>, then press Try again.' : ' The video is safe on this computer.')
                        + ' <button type="button" class="ed-btn is-small" data-a="send-again">' + ic('repeat') + 'Try again</button></span></p>';
                    say.querySelector('[data-a="send-again"]').onclick = send;
                }
                busy(false);
            };
            const b = box.querySelector('[data-a="send"]');
            if (b) b.onclick = send;
            if (C.drive && video && opts.cloud) send();
            // When it goes up (now, or later in Philippine time: UTC+8, no summer time) and its own picture, for YouTube and Facebook
            const whenRows = (id, hint) => {
                const at = pickAt();
                return '<div class="ed-row">When<span class="ed-when"><label class="ed-check"><input type="radio" name="' + id + 'When" value="now"' + (at ? '' : ' checked') + '> Now</label>'
                    + '<label class="ed-check"><input type="radio" name="' + id + 'When" value="later"' + (at ? ' checked' : '') + '> Later</label><input type="datetime-local" id="' + id + 'At" value="' + (at || phTime(60)) + '" min="' + phTime(11) + '"' + (at ? '' : ' hidden') + ' aria-label="Date and time, Philippine time"></span></div>'
                    + '<p class="ed-hint" id="' + id + 'AtHint"' + (at ? '' : ' hidden') + '>' + ic('calendar-clock') + '<span>' + hint + ' Philippine time.</span></p>';
            };
            const thumbRow = (id) => '<label class="ed-row">Thumbnail<input type="file" id="' + id + 'Pic" accept="image/jpeg,image/png" aria-label="Thumbnail picture (optional)"></label>';
            const later = (say, id) => say.querySelector('input[name="' + id + 'When"]:checked').value === 'later';
            const wireWhen = (say, id, changed) => {
                say.querySelectorAll('input[name="' + id + 'When"]').forEach((r) => (r.onchange = () => {
                    say.querySelector('#' + id + 'At').hidden = say.querySelector('#' + id + 'AtHint').hidden = !later(say, id);
                    if (changed) changed(later(say, id));
                }));
                if (changed && later(say, id)) changed(true);
            };
            /** The picked time, or null for now; false (and a toast) when it can't be used. */
            const pickedTime = (say, id) => {
                if (!later(say, id)) return null;
                const v = say.querySelector('#' + id + 'At').value;
                if (!v) {
                    ui.toast('error', 'Pick the date and time it goes up.');
                    return false;
                }
                return v + ':00+08:00';
            };
            const pickedPicture = (say, id) => {
                const f = say.querySelector('#' + id + 'Pic').files[0] || null;
                if (f && f.size > 2 * 1024 * 1024) {
                    ui.toast('error', 'The thumbnail can be 2 MB at most. Choose a smaller picture.');
                    return false;
                }
                return f;
            };
            /** After the video is up: its picture, with a line saying how that went. */
            const sendPicture = async (url, post, pic, say) => {
                if (!pic || !post) return;
                const line = document.createElement('p');
                line.className = 'ed-hint';
                line.innerHTML = ic('loader-circle') + '<span>Adding the thumbnail…</span>';
                say.appendChild(line);
                try {
                    await Studio.api('POST', url + '?' + new URLSearchParams({ step: 'thumbnail', post }), pic);
                    line.innerHTML = ic('check') + '<span>The thumbnail is on.</span>';
                } catch (e) {
                    line.className = 'ed-warn';
                    line.innerHTML = ic('triangle-alert') + '<span>' + esc(e.message) + '</span>';
                }
            };
            const calendarLink = () => (C.routes.posts ? ' · <a href="' + esc(C.routes.posts) + '" target="_blank" rel="noopener">Post calendar</a>' : '');
            /** Not connected yet: where to connect, and a button to look again (after connecting in another tab). */
            const connectFirst = (say, text, url, step, key, again) => {
                say.innerHTML = '<p class="ed-warn">' + ic('info') + '<span>' + text + ' <a href="' + esc(url) + '" target="_blank" rel="noopener">Open Settings</a>, then come back and press <button type="button" class="ed-btn is-small" data-a="look-again">' + ic('repeat') + 'It’s connected</button></span></p>';
                say.querySelector('[data-a="look-again"]').onclick = async (ev) => {
                    ev.target.disabled = true;
                    try {
                        C[key] = (await Studio.api('POST', C.routes[key], { step })).data || [];
                    } catch (er) {
                        ui.toast('error', er.message);
                    }
                    if (C[key] && C[key].length) again();
                    else {
                        ev.target.disabled = false;
                        ui.toast('info', 'Nothing is connected yet.');
                    }
                };
            };
            // YouTube: to a channel connected in Settings › Live streaming (any plan), with a title, who can watch, when, and a thumbnail
            const tubeForm = async () => {
                const say = box.querySelector('#edTube'), tb = box.querySelector('[data-a="youtube"]');
                if (tb) tb.remove();
                if (!C.youtube || !C.youtube.length) {
                    connectFirst(say, 'First connect your YouTube channel in Settings › Live streaming › YouTube (once; it works on every plan).', C.routes.connectYouTube, 'channels', 'youtube', tubeForm);
                    return;
                }
                let last = {};
                try {
                    last = JSON.parse(localStorage.getItem('meetly.editor.youtube') || '{}');
                } catch (er) { /* the defaults */ }
                const channels = C.youtube, pick = channels.some((c) => c.id === last.channel) ? last.channel : channels[0].id;
                const title = (value(opts.title) || String(got.name || '').replace(/\.(mp4|webm|m4a)$/i, '')).slice(0, 100);
                const who = [['private', 'Only me (private)'], ['unlisted', 'Anyone with the link (unlisted)'], ['public', 'Everyone (public)']];
                say.innerHTML = '<div class="ed-tube"><h3>' + ic('youtube') + ' Upload to YouTube</h3>'
                    + (channels.length > 1 ? '<label class="ed-row">Channel<select id="edTubeCh">' + channels.map((c) => '<option value="' + c.id + '"' + (c.id === pick ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') + '</select></label>'
                        : '<p class="ed-hint">To your channel “<b>' + esc(channels[0].name) + '</b>”.</p>')
                    + '<label class="ed-row">Title<input id="edTubeTitle" maxlength="100" value="' + esc(title) + '"></label>'
                    + '<label class="ed-row is-tall">Description<textarea id="edTubeText" maxlength="5000" rows="3" placeholder="Optional">' + esc(value(opts.text).slice(0, 5000)) + '</textarea></label>'
                    + whenRows('edTube', 'It stays private until then, and YouTube makes it public at that time,')
                    + '<label class="ed-row" id="edTubeWhoRow">Who can watch<select id="edTubeWho">' + who.map(([v, l]) => '<option value="' + v + '"' + ((last.privacy || 'private') === v ? ' selected' : '') + '>' + l + '</option>').join('') + '</select></label>'
                    + thumbRow('edTube')
                    + '<label class="ed-check"><input type="checkbox" id="edTubeKids"' + (last.forKids ? ' checked' : '') + '> It is made for kids (YouTube asks)</label>'
                    + (got.seconds > 15 * 60 ? '<p class="ed-hint">' + ic('info') + ' Longer than 15 minutes: YouTube takes it only from a channel with a verified phone number (youtube.com/verify).</p>' : '')
                    + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn is-main" data-a="yt-go">' + ic('cloud-upload') + '<span>Upload</span></button></div></div>';
                wireWhen(say, 'edTube', (on) => {
                    say.querySelector('#edTubeWhoRow').hidden = on;
                    say.querySelector('[data-a="yt-go"] span').textContent = on ? 'Upload and schedule' : 'Upload';
                });
                say.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                say.querySelector('[data-a="yt-go"]').onclick = () => {
                    const ch = say.querySelector('#edTubeCh');
                    const publishAt = pickedTime(say, 'edTube'), pic = pickedPicture(say, 'edTube');
                    if (publishAt === false || pic === false) return;
                    const video = {
                        channel: ch ? Number(ch.value) : channels[0].id,
                        title: say.querySelector('#edTubeTitle').value.trim() || title || 'Video',
                        description: say.querySelector('#edTubeText').value.trim(),
                        privacy: publishAt ? 'public' : say.querySelector('#edTubeWho').value,
                        forKids: say.querySelector('#edTubeKids').checked,
                        publishAt,
                    };
                    try {
                        localStorage.setItem('meetly.editor.youtube', JSON.stringify({ channel: video.channel, privacy: publishAt ? (last.privacy || 'private') : video.privacy, forKids: video.forKids }));
                    } catch (er) { /* asked again next time */ }
                    tubeSend(video, pic);
                };
            };
            const tubeSend = async (video, pic) => {
                const say = box.querySelector('#edTube');
                const watch = { private: 'only you can watch it', unlisted: 'anyone with the link can watch it', public: 'everyone can watch it' }[video.privacy];
                busy(true);
                say.innerHTML = '<div class="ed-bar"><i></i></div><p>Uploading to YouTube… Keep this tab open.</p>';
                const upload = Studio.uid('yt');
                try {
                    const tubeVideo = await window.MeetlyCloud.send(got.file, {
                        url: C.routes.youtube, name: got.name, api: (url, body) => Studio.api('POST', url, Object.assign({ upload }, video, body)).then((x) => x.data),
                        onProgress: (p) => (say.querySelector('i').style.width = Math.round(p * 100) + '%'),
                    });
                    say.innerHTML = '<p class="ed-ok">' + ic('youtube') + '<span>' + (tubeVideo.publishAt ? 'It’s on YouTube. It stays private until ' + esc(tubeVideo.publishAt) + ', then everyone can watch it.' : 'It’s on YouTube, and ' + watch + '.')
                        + ' <a href="' + esc(tubeVideo.url) + '" target="_blank" rel="noopener">Watch it</a> · <a href="' + esc(tubeVideo.studioUrl) + '" target="_blank" rel="noopener">Change it in YouTube Studio</a>' + calendarLink() + '<br><small>YouTube may take a few minutes to get it ready.</small></span></p>';
                    sent('youtube', video.publishAt);
                    await sendPicture(C.routes.youtube, tubeVideo.post, pic, say);
                } catch (e) {
                    say.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(e.message) + ' The video is safe on this computer. <button type="button" class="ed-btn is-small" data-a="yt-again">' + ic('repeat') + 'Try again</button></span></p>';
                    say.querySelector('[data-a="yt-again"]').onclick = () => tubeSend(video, pic);
                }
                busy(false);
            };
            const yb = box.querySelector('[data-a="youtube"]');
            if (yb) yb.onclick = tubeForm;
            // Facebook: to a Page connected in Settings › Live streaming (any plan), now or at a set time; the pieces pass through Meetly
            const fbForm = () => {
                const say = box.querySelector('#edFb'), fb = box.querySelector('[data-a="facebook"]');
                if (fb) fb.remove();
                if (!C.facebook || !C.facebook.length) {
                    connectFirst(say, 'First connect your Facebook Page in Settings › Live streaming › Facebook (once; posting works on every plan).', C.routes.connectFacebook, 'pages', 'facebook', fbForm);
                    return;
                }
                let last = {};
                try {
                    last = JSON.parse(localStorage.getItem('meetly.editor.facebook') || '{}');
                } catch (er) { /* the defaults */ }
                const pages = C.facebook, pick = pages.some((c) => c.id === last.page) ? last.page : pages[0].id;
                const title = (value(opts.title) || String(got.name || '').replace(/\.(mp4|webm|m4a)$/i, '')).slice(0, 150);
                say.innerHTML = '<div class="ed-tube is-fb"><h3>' + ic('facebook') + ' Post to Facebook</h3>'
                    + (pages.length > 1 ? '<label class="ed-row">Page<select id="edFbPage">' + pages.map((c) => '<option value="' + c.id + '"' + (c.id === pick ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') + '</select></label>'
                        : '<p class="ed-hint">On your Page “<b>' + esc(pages[0].name) + '</b>”.</p>')
                    + '<label class="ed-row">Title<input id="edFbTitle" maxlength="150" value="' + esc(title) + '"></label>'
                    + '<label class="ed-row is-tall">Description<textarea id="edFbText" maxlength="5000" rows="3" placeholder="What your followers read with it (optional)">' + esc(value(opts.text).slice(0, 5000)) + '</textarea></label>'
                    + whenRows('edFb', 'Facebook puts it on your Page at that time (10 minutes to 30 days from now),')
                    + thumbRow('edFb')
                    + '<p class="ed-hint">' + ic('info') + '<span>The video goes to Facebook through LemonJuice, piece by piece. LemonJuice keeps none of it.</span></p>'
                    + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn is-main" data-a="fb-go">' + ic('send') + '<span>Post</span></button></div></div>';
                wireWhen(say, 'edFb', (on) => (say.querySelector('[data-a="fb-go"] span').textContent = on ? 'Schedule' : 'Post'));
                say.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                say.querySelector('[data-a="fb-go"]').onclick = () => {
                    const pg = say.querySelector('#edFbPage');
                    const publishAt = pickedTime(say, 'edFb'), pic = pickedPicture(say, 'edFb');
                    if (publishAt === false || pic === false) return;
                    const video = {
                        page: pg ? Number(pg.value) : pages[0].id,
                        title: say.querySelector('#edFbTitle').value.trim() || title || 'Video',
                        description: say.querySelector('#edFbText').value.trim(),
                        publishAt,
                    };
                    try {
                        localStorage.setItem('meetly.editor.facebook', JSON.stringify({ page: video.page }));
                    } catch (er) { /* asked again next time */ }
                    fbSend(video, pic);
                };
            };
            const fbSend = async (video, pic) => {
                const say = box.querySelector('#edFb');
                busy(true);
                say.innerHTML = '<div class="ed-bar"><i></i></div><p>Posting to Facebook… Keep this tab open.</p>';
                const upload = Studio.uid('fb');
                try {
                    const fbVideo = await window.MeetlyCloud.send(got.file, {
                        url: C.routes.facebook, name: got.name,
                        api: (url, body) => Studio.api('POST', url, Object.assign({ upload }, video, body)).then((x) => x.data),
                        piece: (q, blob) => Studio.api('POST', C.routes.facebook + '?' + new URLSearchParams(Object.assign({ step: 'piece', upload }, q)), blob).then((x) => x.data),
                        onProgress: (p) => (say.querySelector('i').style.width = Math.round(p * 100) + '%'),
                    });
                    say.innerHTML = '<p class="ed-ok">' + ic('facebook') + '<span>' + (fbVideo.publishAt ? 'It’s scheduled: it goes up on “' + esc(fbVideo.name) + '” on ' + esc(fbVideo.publishAt) + '.' : 'It’s on your Page “' + esc(fbVideo.name) + '”.')
                        + ' <a href="' + esc(fbVideo.url) + '" target="_blank" rel="noopener">Open it</a>' + calendarLink() + '<br><small>Facebook may take a few minutes to get it ready.</small></span></p>';
                    sent('facebook', video.publishAt);
                    await sendPicture(C.routes.facebook, fbVideo.post, pic, say);
                } catch (e) {
                    say.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(e.message) + ' The video is safe on this computer. <button type="button" class="ed-btn is-small" data-a="fb-again">' + ic('repeat') + 'Try again</button></span></p>';
                    say.querySelector('[data-a="fb-again"]').onclick = () => fbSend(video, pic);
                }
                busy(false);
            };
            const fbb = box.querySelector('[data-a="facebook"]');
            if (fbb) fbb.onclick = fbForm;
            const axb = box.querySelector('[data-a="axis"]');
            if (axb) axb.onclick = () => {
                axb.remove();
                Studio.Axis.open(box.querySelector('#edAxis'), { url: C.axis.url, got, busy, title: value(opts.title), caption: value(opts.text), at: pickAt(), sent: (at) => sent('axis', at) });
            };
            // Also put it online: into the library (it counts toward the storage), with a link to share
            const putOnline = async () => {
                const ob = box.querySelector('[data-a="online"]'), say = box.querySelector('#edOnline');
                if (ob) ob.remove();
                busy(true);
                say.innerHTML = '<div class="ed-bar"><i></i></div><p>Putting it online… Keep this tab open.</p>';
                try {
                    const video = await window.MeetlyOnline.put(got.file, C.online, {
                        name: got.name, source: 'edit', onProgress: (p) => (say.querySelector('i').style.width = Math.round(p * 100) + '%'),
                    });
                    say.innerHTML = '<p class="ed-ok">' + ic('globe') + '<span>It’s online. <a href="' + esc(video.watchUrl) + '" target="_blank" rel="noopener">Watch it</a> · <button type="button" class="ed-btn is-small" data-a="copy-link">' + ic('link') + 'Copy the link</button> · <a href="' + esc(C.online.list) + '" target="_blank" rel="noopener">Embed it</a></span></p>';
                    say.querySelector('[data-a="copy-link"]').onclick = () => navigator.clipboard.writeText(video.watchUrl).then(() => ui.toast('success', 'Link copied'), () => ui.toast('error', 'Copy it from the address: ' + video.watchUrl));
                } catch (e) {
                    say.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(e.message) + (e.full ? ' <a href="' + esc(C.online.storageUrl) + '" target="_blank" rel="noopener">Add storage</a>' : '') + ' The video is safe on this computer.</span></p>';
                }
                busy(false);
            };
            const ob = box.querySelector('[data-a="online"]');
            if (ob) ob.onclick = putOnline;
            const sb = box.querySelector('[data-a="shrink"]');
            if (sb) sb.onclick = () => Studio.Convert.open(got.file, opts.over ? { preset: 'fit', fitMb: opts.fitMb, format: got.format || 'mp4' } : { preset: 'balanced' });
        };
        return { forms, buttons, wire };
    };

    async function exporting(part) {
        E.pause();
        E.commit();
        const gone = Array.from(M.items.values()).filter((m) => m.missing && E.usedMedia().has(m.id));
        if (gone.length) return ui.toast('error', 'First find the missing file “' + gone[0].name + '” (Media, on the left).');
        const no = X.missing();
        if (no) return ui.dialog('<h2>Not in this browser</h2><p>' + esc(no) + '</p><p>Your edit stays here. To go on in another browser, start again there with the same video.</p><div class="ed-acts"><button type="button" class="ed-btn is-main" data-close>OK</button></div>');
        await savedFolder();
        const sizes = X.sizes(st.p.width, st.p.height), range = st.range;
        // quality: a key of X.QUALITY, or 'fit' (at most fitMb MB); format: a key of X.FORMATS
        const o = Object.assign({ size: 0, quality: 'good', format: 'mp4', fitMb: 25, cloud: false }, JSON.parse(localStorage.getItem('meetly.editor.save') || '{}'), { size: 0, part: !!(part && range) });
        if (!X.QUALITY[o.quality] && o.quality !== 'fit') o.quality = 'good';
        if (!X.FORMATS[o.format]) o.format = 'mp4';
        o.fitMb = Math.max(1, Math.round(Number(o.fitMb) || 25));
        let stopper = null, busy = false;
        await ui.dialog('<div id="edSaveBox"></div>', (d, close) => {
            const box = d.querySelector('#edSaveBox');
            const span = () => (o.part && st.range ? st.range : { a: 0, b: E.length() });
            /** Fit under a size: the bitrates, or null when it is too long for that size. */
            const fitting = () => (o.quality === 'fit' ? X.fit(o.fitMb, span().b - span().a, Studio.Sound.any(st.p)) : null);
            const fitNote = () => {
                const fit = fitting(), s = sizes[o.size];
                if (!fit) return '<p class="ed-warn">' + ic('triangle-alert') + '<span>This is too long to fit in ' + o.fitMb + ' MB. Choose a bigger size, or save only a marked part.</span></p>';
                if (X.clear(fit.video, s.w, s.h, st.p.fps)) return '';
                const better = sizes.find((z) => X.clear(fit.video, z.w, z.h, st.p.fps));
                return '<p class="ed-hint">' + ic('info') + '<span>In ' + o.fitMb + ' MB the picture may look soft at ' + X.sizeName(s.w, s.h) + '.' + (better ? ' At <b>' + X.sizeName(better.w, better.h) + '</b> (Size, above) it stays clearer.' : ' A shorter part stays clearer.') + '</span></p>';
            };
            const hint = () => {
                const r = span(), s = sizes[o.size];
                return 'A new ' + X.FORMATS[o.format].label + ' is made (' + (o.quality === 'fit' ? 'at most ' + o.fitMb + ' MB' : 'about ' + Studio.bytes(X.bytes(s.w, s.h, st.p.fps, o.quality, r.b - r.a))) + '); your original stays as it is. Keep this tab open until it is done.';
            };
            /** After the MB were typed: the words and the Save button, without drawing the window again. */
            const fitChanged = () => {
                const n = box.querySelector('#edFitNote'), h = box.querySelector('#edSaveHint'), go = box.querySelector('[data-a="go"]'), chip = box.querySelector('[data-g="quality"] [data-v="fit"] small');
                if (n) n.innerHTML = fitNote();
                if (h) h.textContent = hint();
                if (go) go.disabled = o.quality === 'fit' && !fitting();
                if (chip) chip.textContent = 'at most ' + o.fitMb + ' MB';
                box.querySelectorAll('[data-g="fitMb"] [data-v]').forEach((b) => b.classList.toggle('is-on', Number(b.getAttribute('data-v')) === o.fitMb));
            };
            const form = () => {
                const r = span(), s = sizes[o.size];
                box.innerHTML = '<h2>Save the video</h2><label class="ed-row">Name<input class="ed-in" id="edOut" maxlength="120" value="' + esc(o.name || fileName()) + '"></label>'
                    + (range ? '<div class="ed-seg" data-g="part"><button type="button" data-v="" class="' + (o.part ? '' : 'is-on') + '">The whole video (' + Studio.time(E.length()) + ')</button><button type="button" data-v="1" class="' + (o.part ? 'is-on' : '') + '">Only the marked part (' + Studio.time(range.b - range.a) + ')</button></div>' : '')
                    + '<h3>Size</h3><div class="ed-seg" data-g="size">' + sizes.map((z, i) => '<button type="button" data-v="' + i + '" class="' + (o.size === i ? 'is-on' : '') + '">' + X.sizeName(z.w, z.h) + '<small>' + z.w + ' × ' + z.h + '</small></button>').join('') + '</div>'
                    + '<h3>File size</h3><div class="ed-seg" data-g="quality">' + ['best', 'good', 'small'].map((k) => '<button type="button" data-v="' + k + '" class="' + (o.quality === k ? 'is-on' : '') + '">' + X.QUALITY[k].label + '<small>about ' + Studio.bytes(X.bytes(s.w, s.h, st.p.fps, k, r.b - r.a)) + '</small></button>').join('')
                    + '<button type="button" data-v="fit" class="' + (o.quality === 'fit' ? 'is-on' : '') + '">Fit under a size<small>at most ' + o.fitMb + ' MB</small></button></div>'
                    + (o.quality === 'fit' ? '<div class="ed-chips ed-fit" data-g="fitMb">' + X.FIT_SIZES.map((mb) => '<button type="button" data-v="' + mb + '" class="' + (o.fitMb === mb ? 'is-on' : '') + '">' + mb + ' MB</button>').join('')
                        + '<label>At most <input type="number" class="ed-in" id="edFitMb" min="1" max="20000" step="1" value="' + o.fitMb + '" aria-label="At most this many MB"> MB</label></div><div id="edFitNote">' + fitNote() + '</div>' : '')
                    + '<h3>Format</h3><div class="ed-seg" data-g="format">' + Object.entries(X.FORMATS).map(([k, f]) => '<button type="button" data-v="' + k + '" class="' + (o.format === k ? 'is-on' : '') + '">' + f.label + '<small>' + esc(f.hint) + '</small></button>').join('') + '</div>'
                    + '<h3>Where</h3><div class="ed-where">' + ic('folder') + '<span>' + (folder ? 'The folder “<b>' + esc(folder.name) + '</b>”' : 'Your <b>Downloads</b>') + '</span>' + (canFolder ? '<button type="button" class="ed-btn is-small" data-a="folder">' + (folder ? 'Another folder' : 'Choose a folder') + '</button>' : '') + '</div>'
                    + (C.drive ? '<label class="ed-check"><input type="checkbox" id="edCloud"' + (o.cloud ? ' checked' : '') + '> Put a copy in my ' + esc(C.drive.name) + ' too</label>' : '')
                    + '<p class="ed-hint" id="edSaveHint">' + esc(hint()) + '</p>'
                    + (C.watermark ? '<p class="ed-hint" data-mark>' + ic('info') + '<span>On the ' + esc(C.plan) + ' plan, saved videos carry a small “Made with LemonJuice” mark.' + (C.routes.upgrade ? ' <a href="' + esc(C.routes.upgrade) + '" target="_blank" rel="noopener">Upgrade to remove it</a>.' : '') + '</span></p>' : '')
                    + '<div class="ed-acts"><button type="button" class="ed-btn" data-a="sound" title="An M4A with only the sound">' + ic('audio-lines') + 'Only the sound</button><button type="button" class="ed-btn" data-a="parts" title="Auto cut: parts for Shorts, Reels or TikTok, cut at pauses, with your bumper before and after each">' + ic('scissors-line-dashed') + 'In parts</button><button type="button" class="ed-btn" data-a="aiclips" title="AI clips: the AI picks the best moments for Shorts, Reels or TikTok, each saved tall with your bumpers">' + ic('sparkles') + 'AI clips</button><span class="sp"></span><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="go" autofocus' + (o.quality === 'fit' && !fitting() ? ' disabled' : '') + '>' + ic('download') + 'Save video</button></div>';
                const mb = box.querySelector('#edFitMb');
                if (mb) mb.oninput = () => {
                    o.fitMb = Math.max(1, Math.min(20000, Math.round(Number(mb.value) || 1)));
                    fitChanged();
                };
            };
            const keepForm = () => {
                const n = box.querySelector('#edOut'), c = box.querySelector('#edCloud');
                if (n) o.name = n.value;
                if (c) o.cloud = c.checked;
            };
            const run = async (kind) => {
                keepForm();
                try {
                    localStorage.setItem('meetly.editor.save', JSON.stringify({ quality: o.quality, format: o.format, fitMb: o.fitMb, cloud: o.cloud }));
                } catch (e) { /* asked again next time */ }
                const fit = kind === 'video' ? fitting() : null;
                if (kind === 'video' && o.quality === 'fit' && !fit) return ui.toast('error', 'This is too long to fit in ' + o.fitMb + ' MB. Choose a bigger size.');
                let target = null;
                if (folder) {
                    if (await allowed(folder, 'readwrite')) target = { dir: folder };
                    else return ui.toast('error', 'The browser did not let LemonJuice write in “' + folder.name + '”. Choose the folder again, or allow it.');
                }
                const r = span(), s = sizes[o.size], signal = (stopper = { aborted: false });
                busy = E.busy = true;
                E.dropPlayers();
                box.innerHTML = '<h2>' + (kind === 'sound' ? 'Saving the sound' : 'Making your video') + '</h2><div class="ed-bar"><i></i></div><p id="edPct" role="status">Getting ready…</p><p class="ed-hint">Keep this tab open. You can work in other windows meanwhile.</p><div class="ed-acts"><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
                const bar = box.querySelector('.ed-bar i'), pct = box.querySelector('#edPct');
                const opts = {
                    from: r.a, to: r.b, width: s.w, height: s.h, quality: X.QUALITY[o.quality] ? o.quality : 'good', name: X.cleanName(o.name || fileName()), target, signal, mark: !!C.watermark,
                    format: o.format, bitrate: fit ? fit.video : 0, audioBitrate: fit ? fit.audio : 0,
                    onProgress(x) {
                        const p = Math.round((x.p || 0) * 100);
                        bar.style.width = p + '%';
                        document.title = p + '% · ' + st.name;
                        pct.textContent = x.label && !(x.p > 0) ? x.label : p + '%' + (x.left > 1 ? ', about ' + human(x.left) + ' left' : '');
                    },
                };
                try {
                    const project = JSON.parse(JSON.stringify(st.p));
                    const got = kind === 'sound' ? await X.sound(project, env(), opts) : await X.video(project, env(), opts);
                    done(got, kind);
                } catch (e) {
                    if (e instanceof X.Stop) ui.toast('info', 'Stopped. Nothing was saved.');
                    else {
                        console.error('Studio: the video was not made', e);
                        ui.toast('error', e.message || 'The video could not be made.');
                    }
                    form();
                }
                busy = E.busy = false;
                document.title = st.name + ' · Video editor';
                E.sync();
                E.redraw();
            };
            const done = async (got, kind) => {
                if (!got.handle) Studio.download(got.file, got.name);
                // Fit under a size: some browsers' encoders (Firefox's) go over the bitrate asked
                const over = kind !== 'sound' && o.quality === 'fit' && got.file.size > o.fitMb * 1048576;
                const next = ui.sendOn(got, { kind, cloud: o.cloud, over, fitMb: o.fitMb, busy: (on) => (busy = on) });
                box.innerHTML = '<div class="ed-done">' + ic('circle-check') + '<h2>' + (kind === 'sound' ? 'The sound is saved' : 'Your video is ready') + '</h2><p>“<b>' + esc(got.name) + '</b>” is in ' + (got.where ? 'the folder “' + esc(got.where) + '”' : 'your Downloads') + '.<br><small>' + Studio.time(got.seconds) + ' · ' + Studio.bytes(got.file.size) + (got.width ? ' · ' + got.width + ' × ' + got.height : '') + '</small></p>'
                    + (over ? '<p class="ed-warn" data-over>' + ic('triangle-alert') + '<span>It came out a little over ' + o.fitMb + ' MB. Press <b>Make it smaller</b> to fit it under.</span></p>' : '')
                    + (kind === 'sound' ? '' : '<video controls playsinline></video>') + next.forms + '</div>'
                    // where it can go next, then Done on its own
                    + next.buttons + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn is-main" data-close autofocus>Done</button></div>';
                const v = box.querySelector('video');
                if (v) v.src = URL.createObjectURL(got.file);
                d.addEventListener('close', () => v && URL.revokeObjectURL(v.src));
                next.wire(box);
                E.save();
            };
            form();
            d.addEventListener('click', async (e) => {
                const g = e.target.closest('[data-g] [data-v]'), a = e.target.closest('[data-a]');
                if (g) {
                    const k = g.closest('[data-g]').getAttribute('data-g'), v = g.getAttribute('data-v');
                    keepForm();
                    o[k] = k === 'size' || k === 'fitMb' ? Number(v) : k === 'part' ? !!v : v;
                    if (k === 'fitMb') {
                        const mb = box.querySelector('#edFitMb');
                        if (mb) mb.value = o.fitMb;
                        fitChanged();
                    } else form();
                }
                const k = a && a.getAttribute('data-a');
                if (k === 'folder') {
                    keepForm();
                    await chooseFolder();
                    form();
                }
                if (k === 'go') run('video');
                if (k === 'sound') run('sound');
                if (k === 'parts' || k === 'aiclips') {
                    d.close();
                    setTimeout(() => (k === 'parts' ? Studio.Parts : Studio.AiClips).open(), 0);
                }
                if (k === 'stop' && stopper) {
                    stopper.aborted = true;
                    a.disabled = true;
                    a.textContent = 'Stopping…';
                }
            });
        }, { wide: true, stay: () => busy });
    }
    ui.exporting = exporting;
    const human = ui.human = (s) => (s < 90 ? Math.max(1, Math.round(s)) + ' seconds' : s < 5400 ? Math.round(s / 60) + ' minutes' : (s / 3600).toFixed(1) + ' hours');

    // ------------------------------------------------------------------
    // Help, the keyboard
    // ------------------------------------------------------------------

    function help() {
        const keys = [['Space', 'Play or pause'], ['S', 'Cut at the playhead'], ['Double-click', 'A picture or video: crop it (Enter or Esc when done)'], ['Delete', 'Delete what is selected'], ['Ctrl Z / Ctrl Y', 'Undo / redo'], ['Q / W', 'Cut off everything before / after the playhead'], ['I / O', 'Mark where a part starts / ends'], ['← →', 'One frame (with Shift: one second)'], ['↑ ↓', 'To the last / next cut'], ['Ctrl C, Ctrl V, Ctrl D', 'Copy, paste, duplicate'], ['Ctrl Shift D', 'A copy of the video or picture on a new layer over it'], ['Shift click', 'Select several'], ['M', 'Marker'], ['R', 'Record your voice at the playhead (R or Esc again: stop)'], ['+ − or Ctrl wheel', 'Zoom the timeline'], ['Shift Z', 'The whole video in view'], ['F', 'Full screen'], ['P', 'Take a picture (saved where your videos are saved)'], ['Alt while dragging', 'Without sticking to edges']];
        ui.dialog('<h2>How it works</h2><ol class="ed-how"><li><b>Open a video.</b> It lands on the bottom row of pictures, the <i>main video</i>. Clips there play one after another.</li>'
            + '<li><b>Cut.</b> Put the red line where you want and press <b>Cut</b>. Click the part you don’t want and press <b>Delete</b>: the rest closes up. Or pull the ends of a clip.</li>'
            + '<li><b>Add things on top.</b> Texts, stickers, pictures, a second video or a blur go on rows <i>above</i> the video. The higher the row, the more on top. Drag them on the picture to place them.</li>'
            + '<li><b>Change anything.</b> Click it, then use the settings on the right: colours, movement, sound.</li>'
            + '<li><b>Save video.</b> A new MP4 is made on your computer. The original is never changed.</li>'
            + '<li><b>Auto cut</b> (on the bar over the timeline) makes parts for Shorts, Reels or TikTok: cut at pauses, short enough for where they go, with your bumper before and after each, all saved in one folder.</li>'
            + '<li><b>AI clips</b> (beside it) lets the AI read the whole video and pick its best moments for Shorts, Reels or TikTok: a strong start, a complete thought, the right length. You check each one, then they are saved tall, with your bumpers. What is said is heard on your computer; only the words and a few small pictures go to the AI.</li></ol>'
            + '<h3>Keys</h3><dl class="ed-keys">' + keys.map(([k, t]) => '<dt><kbd>' + k + '</kbd></dt><dd>' + t + '</dd>').join('') + '</dl><div class="ed-acts"><button type="button" class="ed-btn is-main" data-close autofocus>Got it</button></div>', null, { wide: true });
    }

    function keys() {
        document.addEventListener('keydown', (e) => {
            const t = e.target, tag = t.tagName;
            if (!st.p || !$('edStart').hidden || document.querySelector('dialog[open]')) return;
            if (menuEl && e.key === 'Escape') return closeMenu();
            const typing = tag === 'TEXTAREA' || tag === 'SELECT' || (tag === 'INPUT' && !['range', 'checkbox', 'color', 'button'].includes(t.type));
            if (typing) {
                if (e.key === 'Escape') t.blur();
                return;
            }
            const mod = e.ctrlKey || e.metaKey, k = e.key.length === 1 ? e.key.toLowerCase() : e.key;
            const run = (fn) => {
                e.preventDefault();
                fn();
            };
            if (E.cropping() && (k === 'Escape' || k === 'Enter') && !mod) return run(E.cropDone);
            // a voice being recorded: Space, R or Esc stop it; Esc gives up a voice layer made ready
            const V = E.voice;
            if (!mod && (V.state === 'counting' || V.state === 'recording') && (k === ' ' || k === 'r' || k === 'Escape')) return run(V.stop);
            if (!mod && V.state === 'armed' && k === 'Escape') return run(V.disarm);
            if (mod) {
                if (k === 'z') return run(e.shiftKey ? E.redo : E.undo);
                if (k === 'y') return run(E.redo);
                if (k === 'd') return run(e.shiftKey ? E.copyToLayer : E.duplicate);
                if (k === 'c' && E.picked().length && !String(getSelection())) return run(E.copy);
                if (k === 'x' && E.picked().length) return run(() => (E.copy(), E.remove()));
                if (k === 'v') return run(E.paste);
                if (k === 'a') return run(E.selectAll);
                if (k === 's') return run(() => E.save().then(() => ui.toast('success', 'Your edit is kept on this computer. For the finished video, press Save video.')));
                return;
            }
            if (e.altKey) return;
            const f = E.selected();
            switch (k) {
            case ' ': return run(E.toggle);
            case 's': case 'b': return run(E.split);
            case 'q': return run(() => E.trimHere(-1));
            case 'w': return run(() => E.trimHere(1));
            case 'i': return run(() => E.mark('a'));
            case 'o': return run(() => E.mark('b'));
            case 'm': return run(E.addMarker);
            case 'r': return run(() => {
                if (V.state === 'idle') voiceLayer();
                V.start();
            });
            case 'f': return run(fullscreen);
            case 'p': return E.length() > 0 ? run(picture) : undefined;
            case 'z': return e.shiftKey ? run(E.fitTimeline) : undefined;
            case '+': case '=': return run(() => E.setZoom(st.zoom * 1.4));
            case '-': case '_': return run(() => E.setZoom(st.zoom / 1.4));
            case '?': return run(help);
            case 'Delete': case 'Backspace': return run(E.remove);
            case 'ArrowLeft': case 'ArrowRight': {
                if (tag === 'INPUT') return;
                const d = k === 'ArrowLeft' ? -1 : 1;
                return run(() => (E.step(e.shiftKey ? d * st.p.fps : d), E.revealPlayhead()));
            }
            case 'ArrowUp': case 'ArrowDown': return tag === 'INPUT' ? undefined : run(() => (E.jump(k === 'ArrowUp' ? -1 : 1), E.revealPlayhead()));
            case 'Home': return run(() => (E.seek(0), E.revealPlayhead()));
            case 'End': return run(() => (E.seek(E.length()), E.revealPlayhead()));
            case 'Escape': return f ? run(() => E.select(null)) : st.range ? run(() => E.setRange(null)) : undefined;
            }
        });
        // a space on a focused button plays the video, it does not press the button again
        document.addEventListener('keyup', (e) => {
            if (e.key === ' ' && e.target.tagName === 'BUTTON' && !e.target.closest('dialog, .ed-start')) e.preventDefault();
        });
    }

    /** Things from the panels dropped on the picture: they go where they were dropped, at the playhead. */
    function stageDrops() {
        const stage = $('edStage');
        const known = (dt) => dt && (dt.types.includes(E.DRAG_MEDIA) || dt.types.includes(E.DRAG_ADD));
        stage.addEventListener('dragover', (e) => {
            if (!known(e.dataTransfer)) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            stage.classList.add('is-drop');
        });
        stage.addEventListener('dragleave', (e) => !stage.contains(e.relatedTarget) && stage.classList.remove('is-drop'));
        stage.addEventListener('drop', (e) => {
            if (!known(e.dataTransfer)) return;
            e.preventDefault();
            stage.classList.remove('is-drop');
            const id = e.dataTransfer.getData(E.DRAG_MEDIA), add = e.dataTransfer.getData(E.DRAG_ADD), pt = E.point(e);
            const at = { x: Studio.clamp(pt.x / st.p.width, 0.05, 0.95), y: Studio.clamp(pt.y / st.p.height, 0.05, 0.95) };
            if (id) return E.addMedia(id, E.main().items.length ? { overlay: true, at } : {});
            const last = st.undo.length;
            P.use(add);
            const f = E.selected(), k = JSON.parse(add).k;
            if (['text', 'sticker', 'shape', 'area', 'callout'].includes(k) && f && f.item.box && st.undo.length > last) E.change(() => Object.assign(f.item.box, at));
        });
    }

    /** Files dropped anywhere on the page. */
    function drops() {
        stageDrops();
        const el = $('edDrop');
        let depth = 0;
        const files = (e) => e.dataTransfer && e.dataTransfer.types.includes('Files');
        window.addEventListener('dragenter', (e) => {
            if (!files(e) || document.querySelector('dialog[open]')) return;
            depth++;
            el.hidden = false;
        });
        window.addEventListener('dragleave', (e) => files(e) && --depth <= 0 && (depth = 0, (el.hidden = true)));
        window.addEventListener('dragover', (e) => files(e) && e.preventDefault());
        window.addEventListener('drop', () => {
            depth = 0;
            el.hidden = true;
        }, true);
        // (the timeline takes what is dropped on it itself)
        window.addEventListener('drop', async (e) => {
            if (!files(e)) return;
            e.preventDefault();
            const list = M.dropped(e.dataTransfer);
            if ($('edStart').hidden) return ui.files(list);
            const [got] = await list;
            if (got && M.kindOf(got.file) === 'video') return begin(got.file, got.handle);
            ui.toast('info', 'Drop a video to start.');
        });
    }

    // ------------------------------------------------------------------
    // Starting
    // ------------------------------------------------------------------

    function boot() {
        // phones too (studio-editor.css stacks the editor there; see `stacked` above)
        build();
        P.init($('edPanel'));
        E.init();
        E.initTimeline();
        Studio.Inspector.init($('edIns'));
        // what opens the settings or a panel from the timeline opens its sheet under the picture
        const focusText = ui.focusText, transitions = ui.transitions;
        ui.focusText = function () {
            if (stacked.matches) openSheet('ins');
            return focusText.apply(this, arguments);
        };
        if (transitions) {
            ui.transitions = function () {
                const out = transitions.apply(this, arguments);
                if (stacked.matches) openSheet('panel');
                return out;
            };
        }
        keys();
        drops();
        E.loadCubes();
        X.sweep(6);
        start(false);
    }
    ui.wait = wait;
    boot();
})();
