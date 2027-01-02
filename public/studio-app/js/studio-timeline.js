/*
 * Meetly video editor: the timeline (part of Studio.E).
 *
 * One row per track, the top row on top of the picture, the main video near
 * the bottom, sounds under it. Effects and filters are layers too, on rows of
 * their own; one made for a clip says so (a link), and a clip with a filter or
 * effects of its own (an older edit) shows them on it. Only the clips in view are drawn, each with its
 * pictures (Studio.Media.shot) and sound (Studio.Media.peaks) on a canvas as
 * wide as the part of it that is seen, so a two-hour recording cut into
 * hundreds of pieces stays quick.
 *
 * With Close gaps on (the default) main clips change places when dragged and
 * close up when one goes; with it off they move freely in time, and a gap
 * between them shows a button that closes it (E.closeGap).
 *
 *   E.renderTimeline(what)   everything, or with 'shots' | 'peaks' | 'files' only the clips' pictures
 *   E.setZoom(z, anchor)     pixels per second; E.fitTimeline(): the whole video in view
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M } = Studio;
    const st = E.st, ui = E.ui, clamp = Studio.clamp, esc = Studio.esc;
    // px, the names of the tracks (studio-editor.css --head). A phone keeps their buttons and leaves out the names
    // (studio-editor.css, max-width 560px), so the clips keep the width
    const narrow = matchMedia('(max-width: 560px)');
    let HEAD = 164;
    function headWidth() {
        HEAD = E.HEAD = narrow.matches ? 92 : 164;
        document.documentElement.style.setProperty('--head', HEAD + 'px');
    }
    headWidth();
    narrow.addEventListener('change', () => {
        headWidth();
        if (tl) render();
    });
    const RULER = 28;
    const MAXZ = 500;
    const DRAG_MEDIA = 'text/x-meetly-media', DRAG_ADD = 'text/x-meetly-add';
    E.DRAG_MEDIA = DRAG_MEDIA;
    E.DRAG_ADD = DRAG_ADD;

    E.ic = (name, cls) => '<svg class="ic' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ((window.STUDIO_ICONS || {})[name] || '') + '</svg>';
    const ic = E.ic;

    const ICONS = E.KIND_ICONS = { text: 'type', callout: 'megaphone', sticker: 'sticker', shape: 'shapes', fx: 'sparkles', filter: 'palette', frame: 'frame', deck: 'gallery-horizontal-end', pic: 'image', blur: 'scan-eye', main: 'clapperboard', audio: 'music' };
    const heightOf = (t) => (t.type === 'main' ? 68 : t.type === 'audio' ? 44 : t.kind === 'pic' ? 46 : 32);

    /** What an item is called. */
    E.nameOf = function (item) {
        const m = E.media(item);
        switch (item.type) {
        case 'text': return (item.text && String(item.text.body || item.text.label || '').replace(/\*/g, '').trim()) || 'Text';
        case 'sticker': return item.sticker && item.sticker.key === 'emoji' ? (item.sticker.char || item.sticker.emoji || item.sticker.text || 'Emoji') : ((R.STICKERS[(item.sticker || {}).key] || {}).label || 'Sticker');
        case 'shape': return (R.SHAPES[(item.shape || {}).key] || {}).label || 'Shape';
        case 'callout': return R.callouts ? R.callouts.nameOf(item.callout || {}) : 'Promo';
        case 'blur': return (R.layers.KINDS[(item.blur || {}).kind] || {}).label || 'Blur';
        case 'deck': return (item.deck && item.deck.name) || 'Deck';
        case 'frame': return ((R.FRAMES || {})[(item.frame || {}).key] || {}).label || 'Frame';
        case 'sfx': return (Studio.SFX[item.sfx] || {}).label || 'Sound';
        case 'fx': {
            const on = Object.keys(item.fx || {}).filter((k) => R.FX[k]);
            if (item.look && item.look !== 'none' && R.LOOKS[item.look]) return R.LOOKS[item.look].label + (on.length ? ' + ' + on.length : '');
            if (item.lut && item.lut.id) return ((E.cubes || []).find((c) => c.id === item.lut.id) || { name: 'Filter file' }).name + (on.length ? ' + ' + on.length : '');
            if (on.length) return R.FX[on[0]].label + (on.length > 1 ? ' + ' + (on.length - 1) : '');
            return item.adj ? 'Colours' : 'Effect';
        }
        default: return m ? m.name : 'Missing file';
        }
    };

    let tl = null, inner = null;
    let dragging = null; // while a clip is dragged: { swap, floating }

    /** Where a voice being recorded ends (studio-voice.js), so the lanes are long enough for it. */
    const voiceEnd = () => {
        const live = E.voice && E.voice.live();
        return live ? (live.start !== undefined ? live.start : live.want) + (live.seconds || 0) : 0;
    };
    const laneWidth = () => Math.max((tl ? tl.clientWidth : 900) - HEAD, (Math.max(E.length(), voiceEnd()) + Math.max(4, 200 / st.zoom)) * st.zoom);
    const X = (t) => t * st.zoom;

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    let frame = 0, wanted = null;
    /** Drawn once per frame, however often it is asked for. */
    E.renderTimeline = ui.timeline = function (what) {
        if (!tl) return;
        if (!what || wanted === 'all') wanted = 'all';
        else wanted = 'clips';
        if (!frame) {
            frame = requestAnimationFrame(() => {
                frame = 0;
                const w = wanted;
                wanted = null;
                if (w === 'all') render();
                else paintClips();
            });
        }
    };

    function render() {
        if (!st.p) return;
        const width = laneWidth(), left = tl.scrollLeft, top = tl.scrollTop;
        let html = '<div class="tl-row tl-rulerow"><div class="tl-head tl-corner">' + (E.length() > 0 ? '<span>' + Studio.time(E.length()) + '</span>' : '') + '</div><div class="tl-ruler" id="edRulerBox" style="width:' + width + 'px"><canvas id="edRuler" height="' + RULER + '"></canvas></div></div>';
        const V = E.voice, voiceOn = V && V.state !== 'idle', voiceRow = voiceOn ? V.track() : null;
        for (const track of st.p.tracks) {
            const main = track.type === 'main', kind = main ? 'main' : track.type === 'audio' ? 'audio' : track.kind;
            const btn = (act, on, a, b, titleOn, titleOff) => '<button type="button" class="tb' + (on ? ' on' : '') + '" data-tact="' + act + '" title="' + (on ? titleOn : titleOff) + '">' + ic(on ? a : b) + '</button>';
            const armed = voiceRow === track;
            html += '<div class="tl-row is-' + (kind || 'pic') + (track.locked ? ' is-locked' : '') + (armed ? ' is-armed' : '') + '" data-track="' + track.id + '" style="height:' + heightOf(track) + 'px">'
                + '<div class="tl-head"' + (track.type === 'overlay' ? ' data-grab title="Drag up or down: what is higher lies on top"' : '') + '>' + ic(ICONS[kind] || 'layers') + '<span class="nm" title="' + esc(track.name) + ' (double-click to rename)">' + esc(track.name) + '</span><span class="tbs">'
                + (track.type === 'audio' ? voiceButton(armed, 'tact', 'voice', 'Record your voice on this row') : '')
                + (track.type !== 'overlay' || track.kind === 'pic' ? btn('mute', track.muted, 'volume-x', 'volume-2', 'Unmute', 'Mute') : '')
                + (track.type !== 'audio' ? btn('hide', track.hidden, 'eye-off', 'eye', 'Show', 'Hide') : '')
                + btn('lock', track.locked, 'lock', 'lock-open', 'Unlock', 'Lock: nothing on it can be changed')
                + '</span></div><div class="tl-lane' + (track.hidden ? ' is-hidden' : '') + '" style="width:' + width + 'px"></div></div>';
        }
        // a new voice layer, ready for a recording (studio-voice.js)
        if (voiceOn && !voiceRow) {
            html += '<div class="tl-row is-audio is-armed is-ghost" data-ghost style="height:' + heightOf({ type: 'audio' }) + 'px"><div class="tl-head">' + ic('mic') + '<span class="nm">New voice layer</span><span class="tbs">'
                + voiceButton(true, 'vo', 'go', '') + (V.state === 'armed' ? '<button type="button" class="tb" data-vo="off" title="No new voice layer (Esc)">' + ic('x') + '</button>' : '') + '</span></div>'
                + '<div class="tl-lane" style="width:' + width + 'px">' + (V.state === 'armed' ? '<div class="tl-vohint"><i class="vo-dot"></i>Your voice goes on this new layer, from the red line. Press the red dot or R to record.</div>' : '') + '</div></div>';
        }
        html += '<div class="tl-foot"></div><div class="tl-range" id="edRangeBand" hidden></div><div class="tl-snap" id="edSnap" hidden></div><div class="tl-newrow" id="edNewRow" hidden><span>New layer</span></div><div class="tl-play" id="edPlayhead"><b></b></div>';
        inner.style.width = width + HEAD + 'px';
        inner.innerHTML = html;
        tl.scrollLeft = left;
        tl.scrollTop = top;
        fillClips();
        drawRuler();
        E.renderPlayhead();
        drawRange();
        paintVoice();
    }

    /** A sound row's microphone, or the new voice layer's button: ready (a red dot), recording (a square), or not yet (a microphone). */
    function voiceButton(armed, attr, act, idleTitle) {
        const V = E.voice;
        if (!V) return '';
        const state = armed ? V.state : 'idle';
        const title = state === 'armed' ? 'Start recording your voice here (R)' : state === 'counting' || state === 'recording' ? 'Stop recording (R)' : state === 'saving' ? 'Saving your voice…' : idleTitle;
        const face = state === 'armed' ? '<i class="vo-dot"></i>' : state === 'counting' || state === 'recording' ? ic('square') : state === 'saving' ? ic('loader-circle', 'spin') : ic('mic');
        return '<button type="button" class="tb tb-vo' + (state !== 'idle' ? ' on' : '') + '" data-' + attr + '="' + act + '" title="' + esc(title) + '" aria-label="' + esc(title) + '">' + face + '</button>';
    }

    /** The voice being recorded (studio-voice.js) grows on its row, with the levels of the voice. */
    function paintVoice() {
        const V = E.voice, live = V && V.state !== 'armed' && V.state !== 'idle' ? V.live() : null;
        let el = inner.querySelector('.tl-rec');
        const row = live ? (V.track() ? rowOf(V.track()) : inner.querySelector('.tl-row[data-ghost]')) : null;
        const lane = row && row.querySelector('.tl-lane');
        if (!lane) {
            if (el) el.remove();
            return;
        }
        if (!el || el.parentNode !== lane) {
            if (el) el.remove();
            el = document.createElement('div');
            el.className = 'tl-rec';
            el.innerHTML = '<canvas></canvas><div class="lb"><i class="vo-dot"></i><span></span></div>';
            lane.appendChild(el);
        }
        const start = live.start !== undefined ? live.start : live.want, secs = live.seconds || 0;
        const x = X(start), w = Math.max(4, X(secs));
        // longer than the lanes: they grow (laneWidth counts the recording)
        if (x + w + 30 > lane.offsetWidth) return render();
        el.style.left = x + 'px';
        el.style.width = w + 'px';
        el.classList.toggle('is-saving', V.state === 'saving');
        el.querySelector('span').textContent = V.state === 'counting' ? 'Starts here' : V.state === 'saving' ? 'Saving…' : 'Recording ' + Studio.time(secs);
        const c = el.querySelector('canvas'), dpr = Math.min(2, window.devicePixelRatio || 1), h = el.clientHeight;
        const a = Math.max(0, tl.scrollLeft - x - 40), b = Math.min(w, tl.scrollLeft + tl.clientWidth - x);
        if (b - a < 1 || !live.levels.length) {
            c.width = 1;
            return;
        }
        c.style.left = a + 'px';
        c.style.width = b - a + 'px';
        c.width = Math.max(1, Math.round((b - a) * dpr));
        c.height = Math.max(1, Math.round(h * dpr));
        const g = c.getContext('2d');
        g.scale(dpr, dpr);
        g.fillStyle = 'rgba(255,255,255,.7)';
        for (let px = 0; px < b - a; px += 2) {
            const t0 = (a + px) / st.zoom, t1 = (a + px + 2) / st.zoom;
            let top = 0;
            for (let i = Math.floor(t0 * V.PER_SECOND), e = Math.max(i + 1, Math.ceil(t1 * V.PER_SECOND)); i < e && i < live.levels.length; i++) top = Math.max(top, live.levels[i]);
            const bh = Math.max(1, Math.min(1, top * 1.6) * (h - 6));
            g.fillRect(px, (h - bh) / 2, 1.4, bh);
        }
        // the playhead stands still: the end of the recording stays in view
        if (V.state === 'recording' && !st.playing) {
            const end = x + w, view = tl.clientWidth - HEAD;
            if (end > tl.scrollLeft + view - 30) tl.scrollLeft = end - view + 120;
        }
    }
    E.paintVoice = paintVoice;

    let filled = { a: 0, b: 0 };
    /** The clips between the edges of what is seen (and a little beyond). */
    function fillClips() {
        const view = tl.clientWidth, extra = Math.max(300, view * 0.5);
        filled = { a: Math.max(0, tl.scrollLeft - extra), b: tl.scrollLeft + view + extra };
        const main = E.main();
        for (const track of st.p.tracks) {
            const row = rowOf(track);
            if (!row) continue;
            const lane = row.querySelector('.tl-lane');
            let html = '';
            track.items.forEach((item, i) => {
                const x = X(item.start), w = X(R.len(item));
                if (x > filled.b || x + w < filled.a) return;
                html += clipHtml(item, track, i);
            });
            if (!track.items.length && track === main) html = '<div class="tl-empty">' + ic('film') + ' Drop videos and photos here. They play one after another.</div>';
            if (track === main) {
                // a gap (Close gaps off): a button that closes it
                for (let i = 0; i < track.items.length; i++) {
                    const from = i ? R.end(track.items[i - 1]) : 0, to = track.items[i].start, x = X(from), w = X(to - from);
                    if (to - from < 0.01 || x > filled.b || x + w < filled.a) continue;
                    html += '<button type="button" class="tl-gap" data-gap="' + from + '" style="left:' + x + 'px;width:' + w + 'px" title="A gap of ' + esc(Studio.time(to - from, true)) + ': close it">' + (w > 22 ? ic('fold-horizontal') : '') + '</button>';
                }
                // on every cut: the transition there, or a small plus for one
                for (let i = 1; i < track.items.length; i++) {
                    const item = track.items[i], x = X(item.start);
                    if (x < filled.a || x > filled.b) continue;
                    if (item.start - R.end(track.items[i - 1]) > 0.01) continue;
                    if (X(R.len(item)) < 26 || X(R.len(track.items[i - 1])) < 26) continue;
                    const on = item.trans && item.trans.type && item.trans.type !== 'none' && R.TRANSITIONS[item.trans.type];
                    html += '<button type="button" class="tl-cut' + (on ? ' on' : '') + '" data-cut="' + item.id + '" style="left:' + x + 'px" title="' + (on ? 'Transition: ' + esc(on.label) : 'Add a transition here') + '">' + ic(on ? 'blend' : 'plus') + '</button>';
                }
            }
            lane.innerHTML = html;
        }
        paintClips();
    }

    const rowOf = (track) => inner.querySelector('.tl-row[data-track="' + track.id + '"]');

    function clipHtml(item, track) {
        const x = X(item.start), w = Math.max(3, X(R.len(item)));
        const media = item.mediaId ? E.media(item) : null;
        let cls = 'tl-clip k-' + item.type;
        if (item.id === st.sel) cls += ' is-sel';
        else if (st.also.has(item.id)) cls += ' is-also';
        if (media && media.missing) cls += ' is-missing';
        if (item.whole) cls += ' is-whole';
        if (item.type === 'fx' && E.isFilter(item)) cls += ' is-filter';
        if (item.muted) cls += ' is-muted';
        let html = '<div class="' + cls + '" data-item="' + item.id + '" style="left:' + x + 'px;width:' + w + 'px">';
        if (item.mediaId && w > 14) html += '<canvas data-paint></canvas>';
        if (w > 26) {
            const pre = (item.type === 'text' ? ic('type') : item.type === 'sfx' ? ic('bell') : item.type === 'audio' ? ic(item.role === 'voice' ? 'mic' : 'music') : item.type === 'video' || item.type === 'image' ? '' : ic(ICONS[item.type === 'fx' ? E.kindOf(item) : item.type]));
            html += '<div class="lb">' + pre + '<span>' + esc(E.nameOf(item)) + '</span>'
                + (item.type === 'fx' && item.on ? onClip(item) : '') + (item.type === 'video' || item.type === 'image' ? ownLook(item) : '')
                + (item.speed && item.speed !== 1 ? '<em>' + Math.round(item.speed * 100) / 100 + '×</em>' : '')
                + (item.muted ? '<em>' + ic('volume-x') + '</em>' : '') + (item.keys && item.keys.length ? '<em>' + ic('diamond') + '</em>' : '') + '</div>';
        }
        if (item.keys && w > 30) html += item.keys.map((k) => (k.t >= 0 && k.t <= R.len(item) ? '<i class="kf" style="left:' + X(k.t) + 'px"></i>' : '')).join('');
        if (w > 26) html += '<span class="hd l"></span><span class="hd r"></span>';
        return html + '</div>';
    }

    /** On an effect layer made for one clip: which. */
    function onClip(item) {
        const c = E.fxClip(item);
        return c ? '<em class="on" title="' + esc('Only on ' + E.nameOf(c.item)) + '">' + ic('link') + '</em>' : '';
    }
    /** On a clip: the filter and effects it has itself (the effects added to it now are layers over it). */
    function ownLook(item) {
        const look = item.lut && item.lut.id ? ((E.cubes || []).find((c) => c.id === item.lut.id) || { name: 'Filter file' }).name : item.look && item.look !== 'none' && R.LOOKS[item.look] ? R.LOOKS[item.look].label : '';
        const fx = Object.keys(item.fx || {}).filter((k) => R.FX[k] && Number(item.fx[k]) > 0).map((k) => R.FX[k].label);
        return (look ? '<em title="' + esc('Filter: ' + look) + '">' + ic('palette') + '</em>' : '') + (fx.length ? '<em title="' + esc('Effects: ' + fx.join(', ')) + '">' + ic('sparkles') + '</em>' : '');
    }

    /** The pictures and the sound of the clips on the screen. */
    function paintClips() {
        const dpr = Math.min(2, window.devicePixelRatio || 1), from = Math.max(0, tl.scrollLeft - 60), to = tl.scrollLeft + tl.clientWidth + 60;
        inner.querySelectorAll('.tl-clip canvas[data-paint]').forEach((c) => {
            const el = c.parentNode, f = E.find(el.getAttribute('data-item'));
            if (!f) return;
            const item = f.item, x0 = X(item.start), w0 = X(R.len(item));
            const a = Math.max(0, from - x0), b = Math.min(w0, to - x0);
            if (b - a < 2) return;
            const h = el.clientHeight, w = b - a;
            c.style.left = a + 'px';
            c.style.width = w + 'px';
            c.width = Math.max(1, Math.round(w * dpr));
            c.height = Math.max(1, Math.round(h * dpr));
            const g = c.getContext('2d');
            g.scale(dpr, dpr);
            const m = E.media(item);
            if (!m || m.missing) return;
            const speed = item.speed || 1;
            const sound = item.type === 'audio' || (item.type === 'video' && m.hasAudio);
            const ph = item.type === 'video' && sound && h > 50 ? h - 20 : h;
            if (item.type === 'video' || item.type === 'image') {
                const ar = m.width && m.height ? clamp(m.width / m.height, 0.4, 3) : 16 / 9;
                const tw = Math.max(20, ph * ar), gap = (tw / st.zoom) * speed;
                for (let n = Math.floor(a / tw); n * tw < b; n++) {
                    const x = n * tw - a;
                    let pic = null;
                    if (item.type === 'video') pic = M.shot(item.mediaId, item.in + ((n * tw + 2) / st.zoom) * speed, gap);
                    else {
                        const p = M.has(item.mediaId) ? M.pictureAt(item.mediaId, 0) : null;
                        pic = p ? p.el : null;
                    }
                    if (pic) {
                        g.save();
                        g.beginPath();
                        g.rect(x, 0, tw + 0.5, ph);
                        g.clip();
                        g.drawImage(pic, x, 0, tw, ph);
                        g.restore();
                    } else if (n * tw >= a - tw) {
                        g.fillStyle = n % 2 ? 'rgba(255,255,255,.05)' : 'rgba(255,255,255,.08)';
                        g.fillRect(x, 0, tw, ph);
                    }
                }
            }
            if (sound) {
                const p = M.peaks(item.mediaId);
                const y0 = item.type === 'video' ? ph : 0, wh = h - y0;
                if (item.type === 'video' && wh <= 0) return;
                const vh = wh > 0 ? wh : h;
                g.fillStyle = item.type === 'video' ? 'rgba(10,16,34,.55)' : 'transparent';
                if (item.type === 'video') g.fillRect(0, y0, w, vh);
                if (!p) return;
                g.fillStyle = item.type === 'video' ? 'rgba(125,211,252,.85)' : 'rgba(255,255,255,.62)';
                const vol = item.muted ? 0 : item.volume === undefined ? 1 : Number(item.volume), len = R.len(item);
                const step = 1 / dpr;
                for (let x = 0; x < w; x += step) {
                    const t = (a + x) / st.zoom, s0 = item.in + t * speed, s1 = s0 + (step / st.zoom) * speed;
                    let top = 0;
                    for (let i = Math.floor(s0 / M.BUCKET), e = Math.max(i + 1, Math.min(i + 400, Math.ceil(s1 / M.BUCKET))); i < e; i++) if (p.data[i] > top) top = p.data[i];
                    let k = vol;
                    if (item.fadeIn && t < item.fadeIn) k *= t / item.fadeIn;
                    if (item.fadeOut && len - t < item.fadeOut) k *= Math.max(0, (len - t) / item.fadeOut);
                    const bh = Math.max(1, Math.min(1, (top / 255) * k * 1.25) * (vh - 4));
                    g.fillRect(x, y0 + (vh - bh) / 2, step, bh);
                }
            }
        });
    }

    function drawRuler() {
        const c = document.getElementById('edRuler');
        if (!c) return;
        const dpr = window.devicePixelRatio || 1, w = Math.max(10, tl.clientWidth - HEAD), left = tl.scrollLeft;
        c.width = Math.round(w * dpr);
        c.height = Math.round(RULER * dpr);
        c.style.width = w + 'px';
        c.style.height = RULER + 'px';
        c.style.left = HEAD + 'px';
        const g = c.getContext('2d');
        g.scale(dpr, dpr);
        const steps = [0.1, 0.2, 0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600];
        const major = steps.find((s) => X(s) >= 74) || 3600;
        const minor = steps.slice().reverse().find((s) => s < major && X(s) >= 8 && Math.abs(major / s - Math.round(major / s)) < 1e-6) || major;
        g.strokeStyle = 'rgba(148,163,184,.45)';
        g.fillStyle = '#93a1b8';
        g.font = '10.5px system-ui, sans-serif';
        g.beginPath();
        for (let n = Math.floor(left / X(minor)); X(n * minor) <= left + w; n++) {
            const t = n * minor, x = Math.round(X(t) - left) + 0.5;
            const big = Math.abs(t / major - Math.round(t / major)) < 1e-6;
            g.moveTo(x, big ? 14 : 21);
            g.lineTo(x, RULER);
            if (big) g.fillText(Studio.time(t + 1e-6) + (major < 1 ? '.' + Math.round((t % 1) * 10) % 10 : ''), x + 4, 13);
        }
        g.stroke();
        // markers
        for (const m of st.p.markers || []) {
            const x = X(m.t) - left;
            if (x < -8 || x > w + 8) continue;
            g.fillStyle = '#fbbf24';
            g.beginPath();
            g.moveTo(x - 5, 2);
            g.lineTo(x + 5, 2);
            g.lineTo(x + 5, 10);
            g.lineTo(x, 15);
            g.lineTo(x - 5, 10);
            g.closePath();
            g.fill();
        }
    }

    function drawRange() {
        const el = document.getElementById('edRangeBand');
        if (!el) return;
        const r = st.range;
        el.hidden = !r;
        if (!r) return;
        el.style.left = HEAD + X(r.a) + 'px';
        el.style.width = Math.max(2, X(r.b - r.a)) + 'px';
        if (!el.firstChild) el.innerHTML = '<i class="gl" data-grip="a" title="Drag: where the part starts"></i><i class="gr" data-grip="b" title="Drag: where the part ends"></i>';
    }
    E.drawRange = drawRange;

    E.renderPlayhead = ui.playhead = function () {
        const ph = document.getElementById('edPlayhead');
        if (!ph) return;
        const x = X(st.time);
        ph.style.transform = 'translateX(' + (HEAD + x) + 'px)';
        if (st.playing) {
            const view = tl.clientWidth - HEAD;
            if (x - tl.scrollLeft > view - 50 || x < tl.scrollLeft) tl.scrollLeft = Math.max(0, x - 90);
        }
    };

    /** Scrolls so that the playhead is seen. */
    E.revealPlayhead = function () {
        const x = X(st.time), view = tl.clientWidth - HEAD;
        if (x < tl.scrollLeft + 10 || x > tl.scrollLeft + view - 30) tl.scrollLeft = Math.max(0, x - view / 2);
    };

    // ------------------------------------------------------------------
    // Zoom
    // ------------------------------------------------------------------

    const least = () => Math.min(20, Math.max(0.02, (tl.clientWidth - HEAD - 60) / Math.max(1, E.length()) * 0.6));
    E.setZoom = function (z, anchor) {
        const old = st.zoom, t = anchor === undefined ? st.time : anchor;
        st.zoom = clamp(z, least(), MAXZ);
        const viewX = t * old - tl.scrollLeft;
        const inView = viewX >= 0 && viewX <= tl.clientWidth - HEAD;
        inner.style.width = laneWidth() + HEAD + 'px';
        tl.scrollLeft = Math.max(0, t * st.zoom - (inView ? viewX : (tl.clientWidth - HEAD) / 2));
        render();
        const s = document.getElementById('edZoom');
        if (s) s.value = String(Math.round((Math.log(st.zoom / least()) / Math.log(MAXZ / least())) * 1000));
    };
    E.zoomSlide = (v) => E.setZoom(least() * Math.pow(MAXZ / least(), v / 1000));
    E.fitTimeline = function () {
        if (!tl || !st.p) return;
        const len = E.length();
        if (len > 0) E.setZoom((tl.clientWidth - HEAD - 60) / len, 0);
        tl.scrollLeft = 0;
        render();
    };

    // ------------------------------------------------------------------
    // Snapping
    // ------------------------------------------------------------------

    const timeAt = E.timeAt = function (e) {
        const r = tl.getBoundingClientRect();
        return Math.max(0, (e.clientX - r.left + tl.scrollLeft - HEAD) / st.zoom);
    };
    function snap(t, except, ev, noPlayhead) {
        if (!st.snap || (ev && ev.altKey)) return { t, hit: null };
        const tol = 8 / st.zoom;
        let best = null;
        const tryIt = (p) => {
            if (Math.abs(p - t) <= tol && (best === null || Math.abs(p - t) < Math.abs(best - t))) best = p;
        };
        tryIt(0);
        if (!noPlayhead) tryIt(st.time);
        for (const m of st.p.markers || []) tryIt(m.t);
        if (st.range) (tryIt(st.range.a), tryIt(st.range.b));
        for (const track of st.p.tracks) {
            for (const it of track.items) {
                if (except && except.has(it.id)) continue;
                tryIt(it.start);
                tryIt(R.end(it));
            }
        }
        return best === null ? { t, hit: null } : { t: best, hit: best };
    }
    function showSnap(t) {
        const el = document.getElementById('edSnap');
        if (!el) return;
        el.hidden = t === null || t === undefined;
        if (!el.hidden) el.style.left = HEAD + X(t) + 'px';
    }

    // ------------------------------------------------------------------
    // Dragging
    // ------------------------------------------------------------------

    /** Follows the pointer until it is let go; near the edges the timeline scrolls on. */
    function gesture(e, move, up) {
        tl.setPointerCapture(e.pointerId);
        let last = e, raf = 0, active = true;
        const edge = () => {
            raf = 0;
            if (!active) return;
            const r = tl.getBoundingClientRect();
            const dx = last.clientX > r.right - 40 ? last.clientX - (r.right - 40) : last.clientX < r.left + HEAD + 24 ? last.clientX - (r.left + HEAD + 24) : 0;
            if (dx && last !== e) {
                const was = tl.scrollLeft;
                tl.scrollLeft += clamp(dx, -40, 40) * 0.5;
                if (tl.scrollLeft !== was) move(last);
                raf = requestAnimationFrame(edge);
            }
        };
        const onMove = (ev) => {
            last = ev;
            move(ev);
            if (!raf) raf = requestAnimationFrame(edge);
        };
        const end = (ev) => {
            active = false;
            tl.removeEventListener('pointermove', onMove);
            tl.removeEventListener('pointerup', end);
            tl.removeEventListener('pointercancel', end);
            up(ev, ev.type === 'pointerup');
        };
        tl.addEventListener('pointermove', onMove);
        tl.addEventListener('pointerup', end);
        tl.addEventListener('pointercancel', end);
    }

    /** A finger on the timeline: fn runs when it taps; when it swipes, the browser scrolls the timeline (touch-action, studio-editor.css). */
    function onTap(e, fn) {
        tl.setPointerCapture(e.pointerId);
        const end = (ev) => {
            tl.removeEventListener('pointerup', end);
            tl.removeEventListener('pointercancel', end);
            if (ev.type === 'pointerup' && Math.hypot(ev.clientX - e.clientX, ev.clientY - e.clientY) < 12) fn(ev);
        };
        tl.addEventListener('pointerup', end);
        tl.addEventListener('pointercancel', end);
    }

    function scrub(e) {
        const was = st.playing;
        if (was) E.pause();
        const go = (ev) => {
            const s = snap(timeAt(ev), null, ev, true);
            E.seek(s.t);
        };
        go(e);
        gesture(e, go, () => null);
    }

    function dragRange(e, side) {
        const from = timeAt(e);
        gesture(e, (ev) => {
            const s = snap(timeAt(ev), null, ev);
            showSnap(s.hit);
            const t = clamp(s.t, 0, E.length());
            if (side === 'new') st.range = { a: Math.min(from, t), b: Math.max(from, t) };
            else if (side === 'a') st.range.a = Math.min(t, st.range.b - 0.1);
            else st.range.b = Math.max(t, st.range.a + 0.1);
            E.seek(side === 'new' ? t : st.range[side]);
            drawRange();
            ui.range();
        }, () => {
            showSnap(null);
            E.setRange(st.range);
        });
    }

    /** The row under the pointer: a track, or 'top' above all of them, or 'foot' below. */
    function rowAt(ev) {
        const r = tl.getBoundingClientRect();
        if (ev.clientY < r.top + RULER) return 'top';
        for (const row of inner.querySelectorAll('.tl-row[data-track]')) {
            const b = row.getBoundingClientRect();
            if (ev.clientY >= b.top && ev.clientY < b.bottom) return st.p.tracks.find((t) => t.id === row.getAttribute('data-track'));
        }
        const first = inner.querySelector('.tl-row[data-track]');
        return first && ev.clientY < first.getBoundingClientRect().top ? 'top' : 'foot';
    }
    function markRow(track) {
        inner.querySelectorAll('.tl-row.is-drop').forEach((r) => r.classList.remove('is-drop'));
        const nr = document.getElementById('edNewRow');
        if (nr) nr.hidden = track !== 'top';
        if (track && track.id && rowOf(track)) rowOf(track).classList.add('is-drop');
    }

    function clipDown(e, el) {
        const id = el.getAttribute('data-item');
        if (e.shiftKey || e.ctrlKey || e.metaKey) return E.select(id, 'toggle');
        const already = st.sel === id || st.also.has(id);
        if (!already) E.select(id);
        else if (!st.also.size) E.select(id);
        const found = E.find(id);
        if (!found) return;
        const handle = e.target.closest('.hd');
        if (found.track.locked) return;
        e.preventDefault();
        if (handle) return trim(e, found, handle.classList.contains('l') ? 'left' : 'right');
        moveClip(e, found);
    }

    function trim(e, found, side) {
        const { item, track } = found;
        const m = E.media(item), speed = item.speed || 1, timed = item.type === 'video' || item.type === 'audio';
        const o = { start: item.start, in: item.in, out: item.out }, t0 = timeAt(e), len0 = R.len(item);
        const except = new Set([item.id]);
        const others = track.items.filter((i) => i !== item);
        // main clips close up (Close gaps); otherwise a clip's edges stop at its neighbours
        const packed = track.type === 'main' && E.closing();
        const next = packed ? Infinity : Math.min(Infinity, ...others.filter((i) => i.start >= R.end(item) - 0.01).map((i) => i.start));
        const prev = packed ? -Infinity : Math.max(0, ...others.filter((i) => R.end(i) <= item.start + 0.01).map((i) => R.end(i)));
        let going = false;
        const was = st.time;
        gesture(e, (ev) => {
            const dt = timeAt(ev) - t0;
            if (!going) {
                if (Math.abs(X(dt)) < 3) return;
                going = true;
                E.begin();
                delete item.whole;
            }
            let shown;
            if (side === 'right') {
                const s = snap(o.start + len0 + dt, except, ev);
                showSnap(s.hit);
                let end = Math.min(s.t, next);
                let out = o.in + (end - o.start) * speed;
                if (timed && m && m.duration) out = Math.min(out, m.duration);
                item.out = Math.max(o.in + E.MIN * speed, out);
                shown = R.end(item) - 0.02;
            } else {
                const s = snap(o.start + dt, except, ev);
                showSnap(s.hit);
                let d = Math.max(s.t, prev) - o.start;
                d = Math.min(d, len0 - E.MIN);
                if (timed) {
                    d = Math.max(d, -o.in / speed);
                    item.in = Math.max(0, o.in + d * speed);
                } else {
                    item.in = 0;
                    item.out = o.out - d;
                }
                if (!packed) item.start = o.start + d;
                else {
                    // its picture as it will be at the new start
                    item.start = o.start;
                }
                shown = item.start;
            }
            // the picture at the edge being pulled, so one sees where it is cut
            if (track.type !== 'audio') st.time = clamp(shown, 0, Math.max(shown, E.length()));
            render();
            E.sync();
            E.redraw();
            tip(ev, Studio.time(R.len(item), true));
        }, () => {
            showSnap(null);
            tip(null);
            if (!going) return;
            if (!packed || side === 'right') st.time = was;
            E.commit();
        });
    }

    function moveClip(e, found) {
        const { item } = found;
        let track = found.track;
        const t0 = timeAt(e), o = item.start, main = E.main(), isPic = item.type === 'video' || item.type === 'image';
        // main clips change places (Close gaps), or move in time (gaps kept)
        const swap = track.type === 'main' && E.closing();
        const group = E.picked().filter((f) => f.track.type !== 'main' && !f.track.locked && f.item !== item).map((f) => ({ item: f.item, start: f.item.start }));
        const except = new Set([item.id, ...group.map((g) => g.item.id)]);
        const lowest = -Math.min(o, ...group.map((g) => g.start));
        let going = false, target = null, start = o, y0 = e.clientY, homeTop = 0, last = e;
        gesture(e, (ev) => {
            last = ev;
            const dt = timeAt(ev) - t0;
            if (!going) {
                if (Math.abs(X(dt)) < 4 && Math.abs(ev.clientY - y0) < 6) return;
                going = true;
                E.begin();
                homeTop = rowOf(track).offsetTop;
                inner.classList.add('is-dragging');
            }
            const el = inner.querySelector('.tl-clip[data-item="' + item.id + '"]');
            const over = rowAt(ev);
            target = null;
            if (group.length === 0) {
                if (over === 'top' && item.type !== 'audio' && item.type !== 'sfx') target = 'top';
                else if (over && over.id && over !== track && E.accepts(over, item)) target = over;
            }
            markRow(target);
            start = Math.max(0, o + Math.max(dt, lowest));
            if (swap) {
                // main clips change places; the line shows where it goes
                if (!target) {
                    const list = main.items.filter((i) => i !== item), t = timeAt(ev);
                    let at = list.findIndex((i) => t < i.start + R.len(i) / 2);
                    if (at < 0) at = list.length;
                    showSnap(at < list.length ? list[at].start : R.end(list[list.length - 1] || item));
                } else showSnap(null);
                start = Math.max(0, o + dt);
            } else {
                const a = snap(start, except, ev), b = snap(start + R.len(item), except, ev);
                if (a.hit !== null) start = a.t;
                else if (b.hit !== null) start = Math.max(0, b.t - R.len(item));
                showSnap(a.hit !== null ? a.hit : b.hit);
            }
            const shift = start - o;
            if (el) {
                el.classList.add('is-drag');
                const y = target === 'top' ? RULER - homeTop - 12 : target ? rowOf(target).offsetTop - homeTop : 0;
                el.style.transform = 'translate(' + X(swap ? dt : shift) + 'px,' + y + 'px)';
            }
            for (const g of group) {
                const ge = inner.querySelector('.tl-clip[data-item="' + g.item.id + '"]');
                if (ge) ge.style.transform = 'translateX(' + X(shift) + 'px)';
            }
            tip(ev, Studio.time(start, true));
        }, (ev, ok) => {
            showSnap(null);
            markRow(null);
            tip(null);
            inner.classList.remove('is-dragging');
            if (!going) {
                if (ok && st.also.size) E.select(item.id);
                return;
            }
            if (!ok) return E.cancel();
            const drop = timeAt(last);
            if (track.type === 'main') {
                if (target) {
                    const to = target === 'top' ? newTop('pic') : target;
                    E.lift(item, snap(Math.max(0, start), except, last).t, to);
                    ui.toast('info', 'It lies on top of the video now. Move and resize it on the picture.');
                } else if (swap) {
                    main.items.splice(main.items.indexOf(item), 1);
                    let at = main.items.findIndex((i) => drop < i.start + R.len(i) / 2);
                    if (at < 0) at = main.items.length;
                    main.items.splice(at, 0, item);
                } else {
                    // where it was let go; one it lands on goes along after it
                    main.items.splice(main.items.indexOf(item), 1);
                    const mid = start + R.len(item) / 2;
                    let at = main.items.findIndex((i) => mid < i.start + R.len(i) / 2);
                    if (at < 0) at = main.items.length;
                    item.start = start;
                    main.items.splice(at, 0, item);
                }
                return E.commit();
            }
            const shift = start - o;
            if (target && target.type === 'main') {
                if (isPic) E.lower(item, track, drop);
                return E.commit();
            }
            if (item.whole && shift > 0.01) delete item.whole;
            for (const g of group) {
                g.item.start = Math.max(0, g.start + shift);
                if (g.item.whole) delete g.item.whole;
            }
            item.start = start;
            track.items.splice(track.items.indexOf(item), 1);
            if (target === 'top') track = newTop(E.kindOf(item));
            else if (target) track = target;
            E.settle(item, track);
            // the others moved with it: those that now lie on something else on their track get one of their own
            for (const g of group) {
                const f = E.find(g.item.id);
                if (f && f.track.items.some((x) => E.overlaps(x, g.item))) {
                    f.track.items.splice(f.track.items.indexOf(g.item), 1);
                    E.settle(g.item, f.track);
                }
            }
            E.commit();
        });
    }
    function newTop(kind) {
        const t = E.newTrack(kind);
        st.p.tracks.unshift(t);
        return t;
    }

    function dragTrack(e, row) {
        const id = row.getAttribute('data-track');
        let going = false, to = null;
        const y0 = e.clientY, layers = st.p.tracks.filter((t) => t.type === 'overlay');
        gesture(e, (ev) => {
            if (!going && Math.abs(ev.clientY - y0) < 5) return;
            going = true;
            row.classList.add('is-moving');
            row.style.transform = 'translateY(' + (ev.clientY - y0) + 'px)';
            to = layers.length;
            for (let i = 0; i < layers.length; i++) {
                const r = rowOf(layers[i]);
                if (r === row) continue;
                const b = r.getBoundingClientRect();
                if (ev.clientY < b.top + b.height / 2) {
                    to = i;
                    break;
                }
            }
            inner.querySelectorAll('.tl-row.is-before').forEach((r) => r.classList.remove('is-before'));
            const next = to < layers.length ? layers[to] : E.main();
            rowOf(next).classList.add('is-before');
        }, (ev, ok) => {
            inner.querySelectorAll('.tl-row.is-before').forEach((r) => r.classList.remove('is-before'));
            row.classList.remove('is-moving');
            row.style.transform = '';
            if (going && ok && to !== null) E.moveTrack(id, to < layers.length ? st.p.tracks.indexOf(layers[to]) : st.p.tracks.indexOf(E.main()));
        });
    }

    let tipEl = null;
    /** A small note at the pointer (the time, or how long a clip is). */
    function tip(ev, text) {
        if (!tipEl) {
            tipEl = document.createElement('div');
            tipEl.className = 'tl-tip';
            document.body.appendChild(tipEl);
        }
        tipEl.hidden = !ev;
        if (ev) {
            tipEl.textContent = text;
            tipEl.style.transform = 'translate(' + (ev.clientX + 14) + 'px,' + (ev.clientY - 30) + 'px)';
        }
    }

    // ------------------------------------------------------------------
    // Starting
    // ------------------------------------------------------------------

    E.initTimeline = function () {
        tl = document.getElementById('edTl');
        inner = document.createElement('div');
        inner.className = 'tl-in';
        tl.appendChild(inner);

        tl.addEventListener('pointerdown', (e) => {
            if (e.button !== 0 || !st.p) return;
            const grip = e.target.closest('[data-grip]');
            if (grip) return dragRange(e, grip.getAttribute('data-grip'));
            if (e.target.closest('button')) return;
            const head = e.target.closest('.tl-head');
            if (head) {
                if (head.hasAttribute('data-grab')) dragTrack(e, head.closest('.tl-row'));
                return;
            }
            const clip = e.target.closest('.tl-clip');
            if (clip) {
                // a finger picks a clip with a tap and then moves it; swiping over one scrolls the timeline
                const id = clip.getAttribute('data-item');
                if (e.pointerType === 'touch' && st.sel !== id && !st.also.has(id)) return onTap(e, () => E.select(id));
                return clipDown(e, clip);
            }
            const r = tl.getBoundingClientRect();
            if (e.clientX > r.left + tl.clientWidth || e.clientY > r.top + tl.clientHeight) return; // the scrollbars
            if (e.shiftKey) return dragRange(e, 'new');
            // a finger puts the playhead where it taps (the ruler scrubs as it moves); a swipe scrolls the timeline
            if (e.pointerType === 'touch' && !e.target.closest('.tl-ruler')) {
                return onTap(e, (ev) => {
                    if (st.sel) E.select(null);
                    E.seek(snap(timeAt(ev), null, ev, true).t);
                });
            }
            if (!e.target.closest('.tl-ruler') && st.sel) E.select(null);
            scrub(e);
        });

        tl.addEventListener('click', (e) => {
            const gap = e.target.closest('[data-gap]');
            if (gap) return E.closeGap(Number(gap.getAttribute('data-gap')));
            const cutBtn = e.target.closest('[data-cut]');
            if (cutBtn) {
                E.select(cutBtn.getAttribute('data-cut'));
                const f = E.selected();
                if (f) E.seek(f.item.start);
                if (ui.transitions) ui.transitions();
                return;
            }
            // the new voice layer: record or stop, or no new layer
            const vo = e.target.closest('[data-vo]');
            if (vo && E.voice) return vo.getAttribute('data-vo') === 'off' ? E.voice.disarm() : E.voice.toggle();
            const btn = e.target.closest('[data-tact]');
            if (!btn) return;
            const track = st.p.tracks.find((t) => t.id === btn.closest('[data-track]').getAttribute('data-track'));
            if (track && btn.getAttribute('data-tact') === 'voice' && E.voice) {
                // a sound row's microphone: this row gets the recording; pressed again, it records (or stops)
                const V = E.voice;
                if (V.state !== 'idle' && V.target === track.id) return V.toggle();
                V.arm(track.id);
                if (V.state === 'armed' && ui.voicePanel) ui.voicePanel();
                return;
            }
            const key = { mute: 'muted', hide: 'hidden', lock: 'locked' }[btn.getAttribute('data-tact')];
            if (track && key) E.change(() => (track[key] = !track[key]));
        });

        tl.addEventListener('dblclick', async (e) => {
            const nm = e.target.closest('.tl-head .nm');
            const row = e.target.closest('.tl-row[data-track]');
            const track = row && st.p.tracks.find((t) => t.id === row.getAttribute('data-track'));
            if (nm && track) {
                const name = await ui.ask({ title: 'Name of this row', value: track.name, ok: 'Rename', max: 40 });
                if (name && name.trim()) E.change(() => (track.name = name.trim().slice(0, 40)));
                return;
            }
            const clip = e.target.closest('.tl-clip');
            const f = clip && E.find(clip.getAttribute('data-item'));
            if (f && f.item.type === 'text' && ui.focusText) ui.focusText();
        });

        tl.addEventListener('contextmenu', (e) => {
            const clip = e.target.closest('.tl-clip');
            if (!clip || !ui.menu) return;
            e.preventDefault();
            const id = clip.getAttribute('data-item');
            if (st.sel !== id && !st.also.has(id)) E.select(id);
            ui.menu();
        });

        tl.addEventListener('wheel', (e) => {
            if (e.ctrlKey || e.metaKey) {
                e.preventDefault();
                E.setZoom(st.zoom * (e.deltaY < 0 ? 1.18 : 1 / 1.18), timeAt(e));
            } else if (e.shiftKey && !e.deltaX) {
                e.preventDefault();
                tl.scrollLeft += e.deltaY;
            }
        }, { passive: false });

        let waiting = 0, lastLeft = 0;
        tl.addEventListener('scroll', () => {
            if (waiting || !st.p) return;
            waiting = requestAnimationFrame(() => {
                waiting = 0;
                if (tl.scrollLeft === lastLeft) return;
                lastLeft = tl.scrollLeft;
                drawRuler();
                if (!dragging && !inner.classList.contains('is-dragging') && (tl.scrollLeft < filled.a + 60 || tl.scrollLeft + tl.clientWidth > filled.b - 60)) fillClips();
                else paintClips();
            });
        }, { passive: true });

        // things dragged in from the panels, and files from the computer
        const known = (dt) => dt && (dt.types.includes(DRAG_MEDIA) || dt.types.includes(DRAG_ADD) || dt.types.includes('Files'));
        tl.addEventListener('dragover', (e) => {
            if (!known(e.dataTransfer)) return;
            e.preventDefault();
            e.stopPropagation();
            e.dataTransfer.dropEffect = 'copy';
            const over = rowAt(e), kind = ui.dragKind || null;
            markRow(over === 'foot' ? null : over && over.id && kind && !E.accepts(over, { type: kind }) ? null : over);
            const t = timeAt(e);
            showSnap(over && over.type === 'main' && (!kind || kind === 'video' || kind === 'image') && E.main().items.length ? edgeAt(t) : snap(t, null, e).t);
        });
        tl.addEventListener('dragleave', (e) => {
            if (!tl.contains(e.relatedTarget)) (markRow(null), showSnap(null));
        });
        tl.addEventListener('drop', (e) => {
            if (!known(e.dataTransfer)) return;
            e.preventDefault();
            e.stopPropagation();
            markRow(null);
            showSnap(null);
            const over = rowAt(e), t = timeAt(e), at = snap(t, null, e).t;
            const id = e.dataTransfer.getData(DRAG_MEDIA), add = e.dataTransfer.getData(DRAG_ADD);
            if (add) return ui.add(add, { time: at, track: over && over.id ? over : null, clip: clipAt(e) });
            const place = (m) => {
                const probe = { type: m.kind }, onTrack = over && over.id && E.accepts(over, probe) ? over : null;
                if (m.kind !== 'audio' && onTrack && onTrack.type === 'main') return { time: t };
                if (m.kind !== 'audio') return { overlay: E.main().items.length > 0, time: at, track: onTrack || undefined };
                return { time: at, track: onTrack || undefined };
            };
            if (id) {
                const m = M.items.get(id);
                if (m) E.addMedia(id, place(m));
                return;
            }
            const files = M.dropped(e.dataTransfer);
            ui.files(files, place);
        });

        new ResizeObserver(() => st.p && render()).observe(tl);
        if (E.voice) {
            E.voice.on('change', () => st.p && render());
            E.voice.on('tick', () => st.p && paintVoice());
        }
    };
    const edgeAt = (t) => {
        const list = E.main().items, i = E.indexAt(t);
        return i < list.length ? list[i].start : R.end(list[list.length - 1]);
    };
    function clipAt(e) {
        const el = e.target.closest && e.target.closest('.tl-clip');
        return el ? E.find(el.getAttribute('data-item')) : null;
    }
})();
