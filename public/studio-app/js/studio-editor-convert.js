/*
 * Meetly video editor: Convert & optimize (Studio.Convert), the header's "Convert", a card on the start
 * screen, and "Make it smaller" once a video is saved.
 *
 * A video (or sound file) on this computer is made smaller or saved in another format by the same
 * converter as the Video converter page (public/studio-app/js/studio-convert.js, MeetlyConvert): a
 * window to choose the format, the size and quality (or a size it has to fit under), the picture's
 * size and the sound; then it is made into the folder the editor saves into (Chrome and Edge) or
 * downloaded. The edit is not changed, and nothing is uploaded.
 *
 *   open(file, o)   the window; file: a File (the video just saved), or none: the person picks one.
 *                   o: { preset } to start with (otherwise the last choices, localStorage meetly.editor.convert)
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, esc } = Studio;
    const { ui, ic } = E;
    const V = window.MeetlyConvert;
    const KEY = 'meetly.editor.convert';
    const Convert = (Studio.Convert = {});

    if (V) V.setup({ mediabunnyUrl: Studio.mediabunnyUrl, aacEncoderUrl: Studio.aacEncoderUrl });

    const remembered = () => {
        try {
            return JSON.parse(localStorage.getItem(KEY) || '{}');
        } catch (e) {
            return {};
        }
    };
    const seg = (group, list, on, cls) => '<div class="ed-seg' + (cls ? ' ' + cls : '') + '" data-g="' + group + '">' + list.map(([v, label, small]) => '<button type="button" data-v="' + esc(v) + '" class="' + (String(on) === String(v) ? 'is-on' : '') + '">' + esc(label) + (small ? '<small>' + esc(small) + '</small>' : '') + '</button>').join('') + '</div>';

    Convert.open = function (given, start) {
        if (!V) return ui.toast('error', 'The converter did not load. Reload the page.');
        E.pause();
        const was = remembered();
        const c = Object.assign({ format: 'mp4', preset: 'balanced', fitMb: 25, resolution: 0, fps: 0, sound: 'keep' }, was, start || {});
        if (!(c.format in V.FORMATS)) c.format = 'mp4';
        if (!(c.preset in V.PRESETS)) c.preset = 'balanced';
        c.fitMb = Math.max(1, Math.round(Number(c.fitMb) || 25));
        let file = null, info = null, reading = null, busy = false, signal = null, url = null;

        return ui.dialog('<div id="edConvBox" data-convert-window></div>', (d, close) => {
            const box = d.querySelector('#edConvBox');
            const remember = () => {
                try {
                    const { format, preset, fitMb, resolution, fps, sound } = c;
                    localStorage.setItem(KEY, JSON.stringify({ format, preset, fitMb, resolution, fps, sound }));
                } catch (e) { /* asked again next time */ }
            };
            const plan = () => (info ? V.plan(info, c) : null);
            const estimate = () => {
                const p = plan();
                if (!p) return '';
                if (p.error) return '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(p.error) + '</span></p>';
                return '<p class="ed-conv-est" data-convert-estimate>' + ic('arrow-right') + '<span><b>' + esc(p.ext.toUpperCase()) + '</b>, about <b>' + esc(V.bytes(p.bytes)) + '</b>' + (p.width ? ' (' + p.width + ' × ' + p.height + ')' : '') + ' · ' + esc(V.saved(info.size, p.bytes)) + '</span></p>'
                    + p.notes.map((n) => '<p class="ed-hint">' + esc(n) + '</p>').join('');
            };
            const fileRow = () => {
                if (reading) return '<div class="ed-where">' + ic('loader-circle', 'spin') + '<span>Reading “' + esc(file.name) + '”…</span></div>';
                if (!file) return '<button type="button" class="ed-conv-pick" data-a="pick">' + ic('folder-open') + '<b>Choose a video or sound file</b><small>MP4, MOV, WebM, MKV, M4A, MP3, WAV… You can drop it here too.</small></button>';
                return '<div class="ed-where">' + ic(info && !info.hasVideo ? 'audio-lines' : 'film') + '<span><b>' + esc(file.name) + '</b><br><small>' + esc(V.bytes(file.size) + (info ? ' · ' + V.describe(info) : '')) + '</small></span><button type="button" class="ed-btn is-small" data-a="pick">Another file</button></div>';
            };
            const form = () => {
                const audioOnly = V.FORMATS[c.format].kind === 'audio';
                const p = plan();
                box.innerHTML = '<h2>Convert &amp; optimize</h2><p>Make a video smaller, or save it in another format. It happens on this computer: your original stays as it is.</p>'
                    + fileRow()
                    + '<h3>Save as</h3>' + seg('format', ['mp4', 'webm', 'mov', 'mkv'].map((k) => [k, V.FORMATS[k].label, V.FORMATS[k].hint]), c.format)
                    + '<h3>Only the sound</h3>' + seg('format', ['m4a', 'ogg', 'wav'].map((k) => [k, V.FORMATS[k].label, V.FORMATS[k].hint]), c.format)
                    + '<h3>Size and quality</h3>' + seg('preset', Object.entries(V.PRESETS).map(([k, x]) => [k, x.label, x.hint]), c.preset, 'is-col')
                    + (c.preset === 'fit' ? '<div class="ed-chips ed-fit" data-g="fitMb">' + V.FIT_SIZES.map((mb) => '<button type="button" data-v="' + mb + '" class="' + (c.fitMb === mb ? 'is-on' : '') + '">' + mb + ' MB</button>').join('')
                        + '<label>At most <input type="number" class="ed-in" id="edConvMb" min="1" max="20000" step="1" value="' + c.fitMb + '" aria-label="At most this many MB"> MB</label></div>' : '')
                    + '<div class="ed-conv-more' + (audioOnly ? ' is-off' : '') + '"><h3>Picture size</h3>' + seg('resolution', V.RESOLUTIONS, c.resolution) + '<h3>Frame rate</h3>' + seg('fps', V.RATES, c.fps) + '</div>'
                    + '<h3>Sound</h3>' + seg('sound', V.SOUNDS, c.sound)
                    + '<div id="edConvEst">' + estimate() + '</div>'
                    + '<div class="ed-where">' + ic('folder') + '<span>' + (Convert.folder ? 'Into the folder “<b>' + esc(Convert.folder.name) + '</b>”' : 'Into your <b>Downloads</b>') + '</span>' + (ui.chooseFolder ? '<button type="button" class="ed-btn is-small" data-a="folder">' + (Convert.folder ? 'Another folder' : 'Choose a folder') + '</button>' : '') + '</div>'
                    + '<div class="ed-acts"><span class="sp"></span><button type="button" class="ed-btn" data-close>Cancel</button><button type="button" class="ed-btn is-main" data-a="go"' + (!p || p.error || reading ? ' disabled' : '') + ' data-convert-go>' + ic('wand-sparkles') + 'Convert</button></div>';
                const mb = box.querySelector('#edConvMb');
                if (mb) mb.oninput = () => {
                    c.fitMb = Math.max(1, Math.min(20000, Math.round(Number(mb.value) || 1)));
                    remember();
                    refresh();
                };
            };
            /** After the MB were typed: the estimate and the Convert button, without drawing the window again. */
            const refresh = () => {
                const p = plan(), go = box.querySelector('[data-a="go"]');
                box.querySelector('#edConvEst').innerHTML = estimate();
                if (go) go.disabled = !p || !!p.error;
                box.querySelectorAll('[data-g="fitMb"] [data-v]').forEach((b) => b.classList.toggle('is-on', Number(b.getAttribute('data-v')) === c.fitMb));
            };

            const take = async (f) => {
                if (!f) return;
                file = f;
                info = null;
                reading = V.probe(f);
                form();
                try {
                    const got = await reading;
                    if (file !== f) return;
                    if (!got.canRead) throw new Error('This browser can’t read the ' + (got.hasVideo ? 'video' : 'sound') + ' in this file (' + V.codecName(got.hasVideo ? got.videoCodec : got.audioCodec) + ').');
                    info = got;
                    if (!info.hasVideo && V.FORMATS[c.format].kind === 'video') c.format = 'm4a';
                } catch (e) {
                    ui.toast('error', e.message || 'This file can’t be read.');
                    file = null;
                }
                reading = null;
                form();
            };

            const run = async () => {
                const p = plan();
                if (!p || p.error || busy) return;
                let target = null;
                const dir = Convert.folder;
                if (dir) {
                    if (await ui.allowed(dir, 'readwrite')) target = { dir };
                    else return ui.toast('error', 'The browser did not let LemonJuice write in “' + dir.name + '”. Choose the folder again, or allow it.');
                }
                busy = true;
                signal = { aborted: false };
                box.innerHTML = '<h2>Converting “' + esc(file.name) + '”</h2><div class="ed-bar"><i></i></div><p id="edConvPct" role="status">Getting ready…</p><p class="ed-hint">Keep this tab open. You can work in other windows meanwhile.</p><div class="ed-acts"><button type="button" class="ed-btn" data-a="stop">Stop</button></div>';
                const bar = box.querySelector('.ed-bar i'), pct = box.querySelector('#edConvPct');
                try {
                    const got = await V.convert(file, Object.assign({}, c), {
                        info, target, signal,
                        onProgress(x) {
                            const n = Math.round((x.p || 0) * 100);
                            bar.style.width = n + '%';
                            pct.textContent = n + '%' + (x.left > 1 ? ', ' + V.left(x.left) : '') + (x.again ? ' · It came out too big: once more, a little smaller' : '');
                        },
                    });
                    if (!got.handle) V.download(got.file, got.name);
                    done(got);
                } catch (e) {
                    if (e instanceof V.Stop) ui.toast('info', 'Stopped. Nothing was saved.');
                    else {
                        console.error('Studio: not converted', e);
                        ui.toast('error', e.message || 'It could not be converted.');
                    }
                    form();
                }
                busy = false;
                signal = null;
            };
            const done = (got) => {
                const smaller = got.bytes < info.size;
                if (url) URL.revokeObjectURL(url);
                url = URL.createObjectURL(got.file);
                box.innerHTML = '<div class="ed-done" data-convert-done>' + ic('circle-check') + '<h2>It is converted</h2><p>“<b>' + esc(got.name) + '</b>” is in ' + (got.where ? 'the folder “' + esc(got.where) + '”' : 'your Downloads') + '.<br><small>'
                    + esc(V.bytes(info.size)) + ' → <b>' + esc(V.bytes(got.bytes)) + '</b> · <span class="' + (smaller ? 'ed-good' : '') + '">' + esc(V.saved(info.size, got.bytes)) + '</span>' + (got.width ? ' · ' + got.width + ' × ' + got.height : '') + '</small></p>'
                    + (got.over ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>It is still over ' + esc(V.bytes(got.plan.limit)) + ': choose a smaller size or a smaller picture, and convert it again.</span></p>' : '')
                    + (got.plan.kind === 'audio' || !info.hasVideo ? '<audio controls src="' + url + '"></audio>' : '<video controls playsinline src="' + url + '"></video>')
                    + '</div><div class="ed-acts"><button type="button" class="ed-btn" data-a="again">' + ic('repeat') + 'Convert again</button><button type="button" class="ed-btn" data-a="another">' + ic('folder-open') + 'Another file</button><span class="sp"></span><button type="button" class="ed-btn is-main" data-close autofocus>Done</button></div>';
            };

            d.addEventListener('close', () => {
                if (signal) signal.aborted = true;
                if (url) URL.revokeObjectURL(url);
            });
            d.addEventListener('click', async (e) => {
                const g = e.target.closest('[data-g] [data-v]'), a = e.target.closest('[data-a]');
                if (g && !busy) {
                    const k = g.closest('[data-g]').getAttribute('data-g'), v = g.getAttribute('data-v');
                    c[k] = ['fitMb', 'resolution', 'fps'].includes(k) ? Number(v) : v;
                    remember();
                    if (k === 'fitMb') {
                        const mb = box.querySelector('#edConvMb');
                        if (mb) mb.value = c.fitMb;
                        refresh();
                    } else form();
                }
                const k = a && a.getAttribute('data-a');
                if (k === 'pick' || k === 'another') {
                    const [f] = await V.pickFiles(true);
                    take(f);
                }
                if (k === 'folder') {
                    Convert.folder = await ui.chooseFolder();
                    form();
                }
                if (k === 'go') run();
                if (k === 'again') form();
                if (k === 'stop' && signal) {
                    signal.aborted = true;
                    a.disabled = true;
                    a.textContent = 'Stopping…';
                }
            });
            // a file dropped on the window is the one to convert (not a clip for the edit)
            d.addEventListener('dragover', (e) => {
                if (e.dataTransfer && e.dataTransfer.types.includes('Files')) e.preventDefault();
            });
            d.addEventListener('drop', (e) => {
                if (!e.dataTransfer || !e.dataTransfer.files.length) return;
                e.preventDefault();
                e.stopPropagation();
                if (!busy) take(e.dataTransfer.files[0]);
            });
            form();
            ui.folderNow().then((dir) => {
                Convert.folder = dir;
                if (!busy) form();
            });
            if (given) take(given);
        }, { wide: true, stay: () => busy });
    };
})();
