/*
 * Meetly video editor: the settings on the right (Studio.Inspector) of what is
 * selected, in tabs (its own settings, Colour, Move, Sound). Fields are bound
 * by data-k: a path in the item ("text.size"), "pose.*" for where it is (goes
 * into the keyframe at the playhead when it has keyframes) or "@..." for ones
 * worked out here. Nothing selected: things to do with the whole video.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, R, Media: M, Sound: A, Panels: P, esc, clamp } = Studio;
    const { st, ui, C, ic } = E;
    const L = R.layers;
    const I = Studio.Inspector = {};
    let box = null, tab = 'main', shown = null;
    const closed = new Set(['Crop', 'More', 'Fine tuning', 'In the file', 'Remove a background']); // groups that start closed

    // ------------------------------------------------------------------
    // Fields
    // ------------------------------------------------------------------

    const get = (o, path) => path.split('.').reduce((v, k) => (v === undefined || v === null ? undefined : v[k]), o);
    function set(o, path, value) {
        const keys = path.split('.');
        for (const k of keys.slice(0, -1)) {
            if (typeof o[k] !== 'object' || o[k] === null) o[k] = {};
            o = o[k];
        }
        o[keys[keys.length - 1]] = value;
    }
    const FMT = {
        pct: (v) => Math.round(v * 100) + '%', plus: (v) => (v > 0 ? '+' : '') + Math.round(v * 100), s: (v) => Number(v).toFixed(2).replace(/0$/, '') + ' s', deg: (v) => Math.round(v) + '°', x: (v) => Number(v).toFixed(2).replace(/\.?0+$/, '') + '×', n: (v) => String(Math.round(v * 100) / 100),
    };
    const slide = (label, k, min, max, step, def, fmt) => '<label class="ed-slide" title="Double-click: back to normal">' + label + '<output></output><input type="range" data-k="' + k + '" data-def="' + def + '" data-fmt="' + (fmt || 'n') + '" min="' + min + '" max="' + max + '" step="' + step + '"></label>';
    const pick = (label, k, list, def) => '<label class="ed-row">' + label + '<select data-k="' + k + '" data-def="' + esc(def === undefined ? '' : def) + '">' + Object.entries(list).map(([v, l]) => '<option value="' + esc(v) + '">' + esc(typeof l === 'string' ? l : l.label) + '</option>').join('') + '</select></label>';
    const check = (label, k, def) => '<label class="ed-check"><input type="checkbox" data-k="' + k + '" data-def="' + (def ? 1 : '') + '"> ' + label + '</label>';
    const num = (label, k, min, max, step) => '<label class="ed-row">' + label + '<input type="number" data-k="' + k + '" min="' + min + '" max="' + max + '" step="' + (step || 0.1) + '"></label>';
    const color = (label, k, def) => '<label class="ed-row">' + label + '<input type="color" data-k="' + k + '" data-def="' + esc(def || '#ffffff') + '"></label>';
    const input = (label, k, max, def) => '<label class="ed-row is-tall">' + label + '<input data-k="' + k + '" maxlength="' + max + '" data-def="' + esc(def || '') + '"></label>';
    const seg = (label, k, list, def) => '<div class="ed-field">' + (label ? '<span>' + label + '</span>' : '') + '<div class="ed-seg" data-seg="' + k + '" data-def="' + def + '">' + Object.entries(list).map(([v, l]) => '<button type="button" data-v="' + v + '"' + (Array.isArray(l) ? ' title="' + l[1] + '" aria-label="' + l[1] + '">' + ic(l[0]) : '>' + l) + '</button>').join('') + '</div></div>';
    const act = (id, icon, label, cls, title) => '<button type="button" class="ed-btn ' + (cls || '') + '" data-act="' + id + '"' + (title ? ' title="' + esc(title) + '"' : '') + '>' + (icon ? ic(icon) : '') + label + '</button>';
    const group = (title, html, open) => '<details class="ed-grp" data-grp="' + esc(title) + '"' + ((open === undefined ? !closed.has(title) : open) ? ' open' : '') + '><summary>' + title + '</summary><div>' + html + '</div></details>';
    const hint = (t) => '<p class="ed-hint">' + t + '</p>';

    const isPic = (i) => i.type === 'video' || i.type === 'image';
    const names = (list) => Object.fromEntries(Object.entries(list).map(([k, v]) => [k, v.label || v]));

    // ------------------------------------------------------------------
    // What each kind of item has
    // ------------------------------------------------------------------

    function tabsOf(item, track) {
        const m = E.media(item), t = {};
        const own = { video: 'Clip', image: 'Photo', text: 'Text', callout: 'Promo', sticker: 'Sticker', shape: 'Shape', blur: 'Area', frame: 'Frame', deck: 'Deck', fx: 'Layer', audio: 'Sound', sfx: 'Sound' }[item.type];
        t.main = own;
        if (isPic(item) || item.type === 'fx') t.colour = 'Colour';
        if (!['audio', 'sfx', 'fx', 'frame'].includes(item.type)) t.move = 'Move';
        if (item.type === 'video' && m && m.hasAudio) t.sound = 'Sound';
        return t;
    }

    /** before: what goes first in a main clip's Fit group (its Crop it). */
    function place(item, main, before) {
        const turn = '<div class="ed-field"><span>Turn</span><div class="ed-turn"><button type="button" data-act="left" title="Turn left" aria-label="Turn left">' + ic('rotate-ccw') + '</button><input type="number" data-k="pose.rot" min="-180" max="180" step="1" aria-label="Angle in degrees"><button type="button" data-act="right" title="Turn right" aria-label="Turn right">' + ic('rotate-cw') + '</button>'
            + (item.type !== 'text' ? '<button type="button" data-flip="flipX" title="Mirror" aria-label="Mirror">' + ic('flip-horizontal-2') + '</button><button type="button" data-flip="flipY" title="Upside down" aria-label="Upside down">' + ic('flip-vertical-2') + '</button>' : '') + '</div></div>';
        if (main) {
            return group('Fit', (before || '') + seg('', 'fit', { cover: 'Fill', contain: 'Whole', blur: 'Blurred edges' }, 'cover') + slide('Zoom', 'pose.zoom', 0.2, 5, 0.01, 1, 'x') + slide('Left or right', 'pose.panX', 0, 1, 0.005, 0.5, 'pct') + slide('Up or down', 'pose.panY', 0, 1, 0.005, 0.5, 'pct') + turn);
        }
        return group('Place', '<div class="ed-field"><span>Put it</span><div class="ed-nine">' + ['nw', 'n', 'ne', 'w', 'c', 'e', 'sw', 's', 'se'].map((p) => '<button type="button" data-at="' + p + '" aria-label="' + p + '"></button>').join('') + '</div></div>'
            + slide('Size', 'pose.w', 0.02, 2, 0.005, 0.5, 'pct') + ('h' in (item.box || {}) && !isPic(item) ? slide('Height', 'pose.h', 0.01, 2, 0.005, 0.2, 'pct') : '') + turn + slide('See-through', 'pose.opacity', 0, 1, 0.01, 1, 'pct')
            + (isPic(item) && item.box.h > 0 ? act('shape-back', 'undo-2', 'Its own shape again', 'is-wide') : ''));
    }

    function timing(item, main) {
        const m = E.media(item), timed = item.type === 'video' || item.type === 'audio';
        return group('Time', (timed ? '<div class="ed-field"><span>Speed</span><div class="ed-seg" data-speed>' + [0.5, 1, 1.25, 1.5, 2, 4].map((v) => '<button type="button" data-v="' + v + '">' + v + '×</button>').join('') + '</div></div>' + slide('', '@speed', 0, 1, 0.005, 0.5, 'n')
                + (m && m.hasAudio && (item.speed || 1) !== 1 ? pick('Voices', 'pitch', { keep: 'Keep them natural', shift: 'Higher or lower with the speed' }, 'keep') : '') : '')
            + (main ? '' : num('Starts at (s)', 'start', 0, 86400)) + num('Lasts (s)', '@len', 0.1, 86400)
            + (item.type !== 'video' && !main && item.type !== 'sfx' ? check('As long as the video', 'whole') : ''))
            + (timed ? group('In the file', num('From (s)', 'in', 0, 86400) + num('To (s)', 'out', 0, 86400) + act('replace', 'replace', 'Use another file here', 'is-wide')) : item.type === 'image' ? act('replace', 'replace', 'Use another picture', 'is-wide') : '');
    }

    function layer(item, track) {
        if (track.type === 'main') return isPic(item) ? group('Layer', act('to-layer', 'layers', 'Put it on top of the video', 'is-wide') + act('copy-layer', 'layers-plus', 'Put a copy on top of the video', 'is-wide', 'The clip stays in the video, and a copy of it, just as big, goes on a new layer over it (Ctrl Shift D)') + hint('On top, it is a layer that you can move and resize on the picture. With a copy, the clip stays where it is.')) : '';
        if (track.type !== 'overlay') return '';
        const can = E.layerMoves(item, track);
        return group('Layer', '<div class="ed-two"><button type="button" class="ed-btn" data-act="up"' + (can.up ? '' : ' disabled') + '>' + ic('bring-to-front') + 'Forward</button><button type="button" class="ed-btn" data-act="down"' + (can.down ? '' : ' disabled') + '>' + ic('send-to-back') + 'Back</button></div>' + (isPic(item) ? act('copy-layer', 'layers-plus', 'Put a copy on a new layer', 'is-wide', 'A copy of it on a new layer right over it, at the same time (Ctrl Shift D)') + act('to-main', 'clapperboard', 'Make it part of the main video', 'is-wide') : ''));
    }

    const crop = () => group('Crop', hint('Easier: press Crop it above, or double-click the picture, and drag its edges.') + '<div class="ed-field"><span>Shape</span><div class="ed-seg" data-crop>' + [['0', 'Whole'], ['1', '1:1'], ['1.7778', '16:9'], ['0.5625', '9:16'], ['0.8', '4:5']].map(([v, l]) => '<button type="button" data-v="' + v + '">' + l + '</button>').join('') + '</div></div>'
        + ['l:Left', 'r:Right', 't:Top', 'b:Bottom'].map((x) => slide(x.slice(2), 'crop.' + x[0], 0, 0.9, 0.005, 0, 'pct')).join(''));

    const FONTS = () => Object.fromEntries([['', 'As the look'], ...(C.fonts || []).map((f) => [f, f])]);

    const OWN = {
        video: clip, image: clip,
        text(item, track) {
            const tx = item.text, v = tx.variant || 'free', free = v === 'free';
            let html = '<label class="ed-row is-tall">' + (v === 'lower' ? 'What they do' : 'Text') + '<textarea data-k="text.body" rows="3" maxlength="600"></textarea></label>'
                + (['lower', 'title', 'trivia'].includes(v) ? input(v === 'lower' ? 'Name' : 'Small line above', 'text.label', 80) : '') + (v === 'trivia' ? input('Answer (comes a little later)', 'text.answer', 200) + slide('Show the answer after', 'text.revealAt', 0, Math.max(1, Math.round(R.len(item))), 0.1, 2.5, 's') : '')
                + hint('Put *stars* around a word to give it the second colour.')
                + slide('Letter size', 'text.size', 0.2, 6, 0.05, 1, 'x');
            if (free) {
                html += pick('Font', 'text.font', FONTS(), '') + '<div class="ed-field"><span>Style</span><div class="ed-seg"><button type="button" data-tog="bold" title="Bold" aria-label="Bold">' + ic('bold') + '</button><button type="button" data-tog="italic" title="Slanted" aria-label="Slanted">' + ic('italic') + '</button><button type="button" data-tog="upper" title="Capitals" aria-label="Capitals">' + ic('case-upper') + '</button></div></div>';
            } else html += pick('Style', 'text.variant', R.VARIANTS) + pick('Look', 'text.themeId', Object.fromEntries(C.themes.map((t) => [t.id, t.name])));
            html += seg('Line up', 'text.align', { left: ['text-align-start', 'Left'], center: ['text-align-center', 'Middle'], right: ['text-align-end', 'Right'] }, v === 'lower' ? 'left' : 'center');
            const theme = E.theme(tx.themeId);
            if (free) {
                html = group('Text', html) + group('Colours', color('Letters', 'text.color', theme.colors.text) + color('Second colour (*stars*)', 'text.hl', theme.colors.accent)
                    + seg('Background', '@bg', { none: 'None', box: 'Box', lines: 'Per line' }, 'none') + (tx.bg && tx.bgA !== 0 ? color('Its colour', 'text.bg', '#000000') + slide('See-through', 'text.bgA', 0.05, 1, 0.01, 1, 'pct') + slide('Room around', 'text.pad', 0, 1.2, 0.01, 0.35, 'pct') + slide('Round corners', 'text.radius', 0, 1, 0.01, 0.2, 'pct') : ''))
                    + group('Outline and shadow', slide('Outline', 'text.strokeW', 0, 1, 0.01, 0, 'pct') + (tx.strokeW > 0 ? color('Outline colour', 'text.stroke', '#000000') : '')
                        + pick('Shadow', 'text.fxShadow', { none: 'None', soft: 'Soft', hard: 'Hard', glow: 'Glow' }, 'none') + (tx.fxShadow && tx.fxShadow !== 'none' ? color('Shadow colour', 'text.shadowColor', tx.fxShadow === 'glow' ? tx.color || '#ffffff' : '#000000') : ''))
                    + group('More', slide('Between letters', 'text.ls', -0.1, 0.6, 0.005, 0, 'pct') + slide('Between lines', 'text.lineHeight', 0.7, 2.5, 0.01, 1.2, 'x') + slide('Thickness', 'text.weight', 300, 900, 100, 800, 'n') + pick('Blend', 'blend', R.BLENDS, 'normal'));
            } else {
                html = group('Text', html + color('Letters', 'text.color', v === 'trivia' ? theme.colors.cardText : theme.colors.text) + act('free', 'paintbrush', 'Make my own style from it', 'is-wide', 'Choose the font, colours, outline and background yourself'))
                    + group('More', slide('Between lines', 'text.lineHeight', 0.8, 2.5, 0.01, R.lineHeightOf(item, theme), 'x') + pick('Blend', 'blend', R.BLENDS, 'normal'));
            }
            return html + place(item) + timing(item) + layer(item, track);
        },
        sticker(item, track) {
            const s = item.sticker || {}, def = R.STICKERS[s.key] || {}, cols = R.deco.stickerColors(s.key), words = def.text !== undefined || s.key === 'emoji';
            return group('Sticker', (words ? input(s.key === 'emoji' ? 'Emoji' : s.key === 'baybayin' ? 'Word (written in baybayin)' : 'Words', 'sticker.text', s.key === 'emoji' ? 16 : 40, def.text) : '')
                + (cols.length ? '<div class="ed-field"><span>Colours</span><div class="ed-cols">' + cols.map((c, i) => '<input type="color" data-k="sticker.colors.' + i + '" data-def="' + esc(c) + '" aria-label="Colour ' + (i + 1) + '">').join('') + '</div></div>' : '')
                + slide('Its own movement', 'sticker.speed', 0, 3, 0.05, 1, 'x') + check('White outline', 'outline') + check('Shadow', 'shadow')) + place(item) + timing(item) + layer(item, track);
        },
        shape(item, track) {
            const s = item.shape, def = R.SHAPES[s.key] || {}, timer = s.key === 'timer', prog = s.key === 'progress';
            return group('Shape', pick('Which', 'shape.key', names(R.SHAPES))
                + color(def.line ? 'Colour' : 'Fill', 'shape.fill', '#7c5cff') + check('Two colours', '@fill2') + (s.fill2 ? color('Second colour', 'shape.fill2', '#ff5c4d') : '')
                + (def.line || prog ? '' : check('Filled', 'shape.fillOn', true)) + (def.line || timer || prog ? '' : slide('See-through', 'shape.fillA', 0, 1, 0.01, 1, 'pct'))
                + slide(def.line ? 'Thickness' : 'Outline', 'shape.sw', def.line ? 2 : 0, 60, 1, def.line ? 12 : 0) + (!def.line && (s.sw > 0 || timer || prog) ? color(timer ? 'Numbers' : prog ? 'Behind it' : 'Outline colour', 'shape.stroke', '#ffffff') : '')
                + (['rect', 'progress', 'timer'].includes(s.key) ? slide('Round corners', 'shape.radius', 0, 1, 0.01, 0, 'pct') : '') + (def.line ? slide('Draws itself in', 'shape.drawIn', 0, 4, 0.05, 0, 's') : '')
                + (timer ? pick('Counts', '@down', { down: 'Down to 0:00', up: 'Up from 0:00' }, 'down') + pick('Font', 'shape.font', FONTS(), 'Poppins') : '') + check('Shadow', 'shape.shadow') + pick('Blend', 'blend', R.BLENDS, 'normal'))
                + place(item) + timing(item) + layer(item, track);
        },
        blur(item, track) {
            const b = item.blur;
            return group('Area', pick('What it does', 'blur.kind', names(L.KINDS)) + hint(L.KINDS[b.kind] ? L.KINDS[b.kind].hint + '.' : '')
                + seg('Shape', 'blur.shape', L.AREA_SHAPES, 'rect') + (b.kind === 'solid' ? '' : slide('Strength', 'blur.strength', 0, 1, 0.01, 0.6, 'pct')) + slide('Soft edges', 'blur.soft', 0, 1, 0.01, b.kind === 'spot' || b.kind === 'focus' ? 0.5 : 0, 'pct')
                + (['solid', 'spot', 'magnify'].includes(b.kind) ? color('Colour', 'blur.color', b.kind === 'solid' ? '#111827' : b.kind === 'spot' ? '#000000' : '#ffffff') : ''))
                + group('Does it move?', '<p class="ed-hint">Put the box on it and add a keyframe. Go on a little, move the box again: it glides along.</p>' + act('key', 'diamond', E.keyHere(item) ? 'Remove this keyframe' : 'Add a keyframe', 'is-wide')) + place(item) + timing(item) + layer(item, track);
        },
        callout(item, track) {
            const CO = R.callouts, c = item.callout || {}, K = CO && R.CALLOUT_KINDS[c.kind];
            if (!K) return place(item) + timing(item) + layer(item, track);
            // its words: an empty one is left out of the card
            const words = K.fields.map(([k, label, max, long]) => (long ? '<label class="ed-row is-tall">' + label + '<textarea data-k="callout.f.' + k + '" rows="3" maxlength="' + max + '" data-def=""></textarea></label>' : input(label, 'callout.f.' + k, max))).join('');
            const pics = Array.from(M.items.values()).filter((m) => m.kind === 'image' && !m.missing);
            const pic = K.pic ? pick(K.pic, 'callout.pic', Object.assign({ '': pics.length ? 'None' : 'None (open a picture in Media)' }, Object.fromEntries(pics.map((m) => [m.id, m.name]))), '') : '';
            const L = CO.lookOf(Object.assign({}, c, { font: null })); // the colours it is drawn in now
            const hex = (v, d) => [v, Array.isArray(v) ? v[0] : null].find((x) => typeof x === 'string' && /^#[0-9a-f]{6}$/i.test(x)) || d;
            const looks = '<div class="ed-promolooks" data-seg="@look" data-def="' + esc(R.CALLOUT_LOOKS[0].key) + '">' + R.CALLOUT_LOOKS.map((l) => '<button type="button" data-v="' + esc(l.key) + '" title="' + esc(l.label) + '" aria-label="' + esc(l.label) + '"><canvas width="240" height="96"></canvas><span>' + esc(l.label) + '</span></button>').join('') + '</div>';
            const own = c.col && Object.keys(c.col).length;
            const opt = (x) => {
                const [type, k, label] = x, key = 'callout.o.' + k, def = CO.defaultOf(x);
                if (type === 'check') return check(label, key, def);
                if (type === 'slide') return slide(label, key, x[3], x[4], x[5], def, x[7]);
                if (type === 'pick') return pick(label, key, x[3], def);
                if (type === 'seg') return seg(label, key, x[3], def);
                if (type === 'color') return color(label, key, def);
                return '';
            };
            return group(K.label, words + pic + act('watch', 'play', 'Watch it', 'is-wide'))
                + group('Look', looks + pick('Font', 'callout.font', FONTS(), '')
                    + color('Card', 'callout.col.bg', hex(L.bg, '#ffffff')) + color('Words', 'callout.col.fg', hex(L.fg, '#111111')) + color('Buttons and badges', 'callout.col.ac', hex(L.ac, '#ff0033'))
                    + (own ? act('co-col', 'undo-2', 'The look’s own colours', 'is-wide') : ''))
                + (K.opts.length ? group('What it does', K.opts.map(opt).join('')) : '')
                + place(item) + timing(item) + layer(item, track);
        },
        frame(item, track) {
            const f = item.frame || {}, cols = R.deco.frameColors(f.key);
            return group('Frame', pick('Which', 'frame.key', names(R.FRAMES))
                + (cols.length ? '<div class="ed-field"><span>Colours</span><div class="ed-cols">' + cols.map((c, i) => '<input type="color" data-k="frame.colors.' + i + '" data-def="' + esc(c) + '" aria-label="Colour ' + (i + 1) + '">').join('') + '</div></div>' : '')
                + slide('Its own movement', 'frame.speed', 0, 3, 0.05, 1, 'x') + slide('See-through', 'opacity', 0, 1, 0.01, 1, 'pct') + '<div class="ed-field"><span>Mirror</span><div class="ed-turn"><button type="button" data-flip="flipX" aria-label="Mirror" title="Mirror">' + ic('flip-horizontal-2') + '</button><button type="button" data-flip="flipY" aria-label="Upside down" title="Upside down">' + ic('flip-vertical-2') + '</button></div></div>'
                + slide('Fades in', 'fadeIn', 0, 5, 0.1, 0, 's') + slide('Fades out', 'fadeOut', 0, 5, 0.1, 0, 's')) + timing(item) + layer(item, track);
        },
        fx(item, track) {
            const clip = E.fxClip(item), filter = E.isFilter(item);
            return group(clip ? (filter ? 'Filter on a clip' : 'Effect on a clip') : 'Layer over the video', (clip ? '<div class="ed-now">' + ic('link') + '<b title="' + esc('Only on ' + E.nameOf(clip.item)) + '">Only on ' + esc(E.nameOf(clip.item)) + '</b>' + act('fxall', '', 'Everything', 'is-small', 'Change everything on the rows under it instead') + '</div>' : '')
                + slide('Strength', 'opacity', 0, 1, 0.01, 1, 'pct') + slide('Fades in', 'fadeIn', 0, 5, 0.1, 0, 's') + slide('Fades out', 'fadeOut', 0, 5, 0.1, 0, 's')
                + hint(clip ? 'It changes only that clip, while both are on. Move or stretch it on the timeline to change when.' : 'It changes everything on the rows under it. Texts on the rows above stay as they are.')
                + (!clip && E.clipUnder(item) ? act('fxclip', 'crosshair', 'Only on the clip under it', 'is-wide') : '')) + effectList(item) + timing(item) + layer(item, track);
        },
        audio: (item) => soundOf(item) + timing(item),
        sfx: (item) => soundOf(item) + timing(item),
    };

    function clip(item, track) {
        const main = track.type === 'main', m = E.media(item);
        const cropping = E.cropping() === item.id;
        const cropIt = act(cropping ? 'crop-off' : 'crop-on', cropping ? 'check' : 'crop', cropping ? 'Done cropping' : 'Crop it', 'is-wide' + (cropping ? ' is-main' : ''), 'Cut away the parts you do not want to show (or double-click it on the picture)');
        // Auto reframe (studio-autoframe.js): a reframed clip has no fit, zoom or crop of its own
        const auto = main && item.type === 'video' && Studio.AutoFrame ? Studio.AutoFrame.inspector(item) : '';
        return (main ? '' : group('Look', cropIt + pick('Cut to a shape', 'mask', Object.assign({ '': 'None' }, names(R.MASKS)), '') + slide('Round corners', 'radius', 0, 1, 0.01, 0, 'pct') + slide('Border', 'border.w', 0, 40, 1, 0) + (item.border && item.border.w > 0 ? color('Border colour', 'border.color', '#ffffff') : '') + check('Shadow', 'shadow') + pick('Blend', 'blend', R.BLENDS, 'normal')))
            + auto + (main && item.reframe ? '' : place(item, main, cropIt) + crop()) + timing(item, main)
            + (main && item.type === 'video' ? group('Do more', act('freeze', 'snowflake', 'Freeze this moment', 'is-wide', 'The picture at the playhead stands still for 3 seconds') + (m && m.hasAudio ? act('silences', 'audio-waveform', 'Cut out silences', 'is-wide') : '')) : '') + layer(item, track);
    }

    function effectList(item) {
        const on = Object.keys(item.fx || {}).filter((k) => R.FX[k] && Number(item.fx[k]) > 0);
        // a clip's effects are layers over it: one click selects one on the timeline
        const layers = isPic(item) ? E.fxOf(item).filter((l) => l.start < R.end(item) - 1e-3 && R.end(l) > item.start + 1e-3) : [];
        return group('Effects', on.map((k) => '<div class="ed-fxrow">' + slide(esc(R.FX[k].label), 'fx.' + k, 0.05, 1, 0.01, R.FX[k].def, 'pct') + '<button type="button" data-fxoff="' + k + '" title="Take it off" aria-label="Take ' + esc(R.FX[k].label) + ' off">' + ic('x') + '</button></div>').join('')
            + layers.map((l) => '<button type="button" class="ed-btn is-wide ed-fxlayer" data-pick="' + esc(l.id) + '" title="Select it on the timeline">' + ic('sparkles') + '<span>' + esc(E.nameOf(l)) + '</span>' + ic('chevron-right') + '</button>').join('')
            + (isPic(item) ? hint('An effect you add is a layer over this clip, on the timeline. Move or stretch it there to change when.') : '')
            + act('effects', 'plus', on.length || layers.length ? 'Another effect' : 'Add an effect', 'is-wide'));
    }

    function colour(item) {
        const cube = item.lut && item.lut.id ? E.cubes.find((c) => c.id === item.lut.id) : null, look = item.look && item.look !== 'none' ? R.LOOKS[item.look] : null;
        // a clip's filter is a layer over it (one of an older edit may still be on the clip itself)
        const layer = isPic(item) && !look && !cube ? E.fxOver(item).find(E.isFilter) : null;
        const filter = layer ? group('Filter', '<div class="ed-now">' + ic('palette') + '<b>' + esc(E.nameOf(layer)) + '</b>' + act('filters', '', 'Change', 'is-small') + '<button type="button" class="ed-btn is-small" data-pick="' + esc(layer.id) + '" title="Select it on the timeline: its strength, when it is on">' + ic('chevron-right') + '</button>' + act('nofilter', 'x', '', 'is-small', 'Take it off') + '</div>' + hint('The filter is a layer over this clip, on the timeline.'))
            : group('Filter', '<div class="ed-now">' + ic('palette') + '<b>' + esc(cube ? cube.name : look ? look.label : 'None') + '</b>' + act('filters', '', look || cube ? 'Change' : 'Choose', 'is-small') + (look || cube ? act('nofilter', 'x', '', 'is-small', 'Take it off') : '') + '</div>' + (cube ? slide('Strength', 'lut.amount', 0, 1, 0.01, 1, 'pct') : look ? slide('Strength', 'lookAmount', 0, 1, 0.01, 1, 'pct') : ''));
        return filter
            + Object.keys(R.ADJ_GROUPS).map((g) => group(R.ADJ_GROUPS[g], Object.keys(R.ADJ).filter((k) => R.ADJ[k].group === g).map((k) => slide(R.ADJ[k].label, 'adj.' + k, R.ADJ[k].min === undefined ? -1 : R.ADJ[k].min, 1, 0.01, 0, 'plus')).join('') + (g === 'detail' ? slide('Blur', 'filters.blur', 0, 30, 0.5, 0) : ''))).join('')
            + '<div class="ed-two">' + act('recolour', 'undo-2', 'Reset') + act('samecolour', 'copy', 'All clips') + '</div>'
            + (item.type === 'fx' ? '' : effectList(item) + group('Remove a background', check('Take one colour out (green screen)', 'key.on') + (item.key && item.key.on ? '<label class="ed-row">The colour<input type="color" data-k="key.color" data-def="#00c853"></label>' + act('eye', 'pipette', 'Pick it on the picture', 'is-wide') + slide('How much', 'key.sim', 0, 1, 0.01, 0.35, 'pct') + slide('Soft edges', 'key.soft', 0, 1, 0.01, 0.3, 'pct') + slide('Clean the edges', 'key.spill', 0, 1, 0.01, 0.5, 'pct') : hint('For a clip filmed in front of a green or blue screen. Put it on top of another video to see that one behind it.'))));
    }

    function move(item, track) {
        const main = track.type === 'main', sfx = Object.assign({ none: 'No sound' }, names(Studio.SFX));
        const n = (item.keys || []).length, here = E.keyHere(item);
        const letters = R.textAnimates(item), ta = item.tanim || {};
        const list = (o) => Object.fromEntries(Object.entries(o));
        return (isPic(item) ? group('Zoom in on something', hint('The picture glides closer at the playhead, stays, and glides back.') + '<div class="ed-two">' + act('zoom1', 'zoom-in', 'A little') + act('zoom2', 'zoom-in', 'Close') + '</div>') : '')
            + (letters ? group('Letters', pick('Come in', 'tanim.in', list(R.TEXT_IN), 'none') + (ta.in && ta.in !== 'none' ? slide('Takes', 'tanim.inDur', 0.2, 8, 0.05, 1, 's') : '') + pick('While it is there', 'tanim.loop', list(R.TEXT_LOOP), 'none') + (ta.loop && ta.loop !== 'none' ? slide('Speed', 'tanim.speed', 0.25, 3, 0.05, 1, 'x') + slide('Strength', 'tanim.amount', 0, 2, 0.05, 1, 'pct') : '') + pick('Go', 'tanim.out', list(R.TEXT_OUT), 'none') + (ta.out && ta.out !== 'none' ? slide('Takes', 'tanim.outDur', 0.2, 4, 0.05, 0.6, 's') : '')) : '')
            + group('Comes and goes', pick('Comes in', 'enter.type', R.ENTER, 'none') + (item.enter && item.enter.type && item.enter.type !== 'none' ? slide('Takes', 'enter.dur', 0.1, 4, 0.05, 0.5, 's') : '') + pick('Goes out', 'exit.type', R.EXIT, 'none') + (item.exit && item.exit.type && item.exit.type !== 'none' ? slide('Takes', 'exit.dur', 0.1, 4, 0.05, 0.4, 's') : '')
                + (main ? '' : pick('With a sound', 'sound', sfx, 'none')) + act('watch', 'play', 'Watch it', 'is-wide'))
            + group('While it is there', pick('Movement', 'loop.type', R.LOOPS, 'none') + (item.loop && item.loop.type && item.loop.type !== 'none' ? slide('Speed', 'loop.speed', 0.2, 3, 0.05, 1, 'x') + slide('Strength', 'loop.amount', 0, 2, 0.05, 1, 'pct') : '') + (isPic(item) ? pick('Slow camera', 'motion.type', R.MOTIONS, 'none') + (item.motion && item.motion.type && item.motion.type !== 'none' ? slide('Strength', 'motion.amount', 0, 1, 0.05, 0.5, 'pct') : '') : ''))
            + group('Keyframes', hint('Your own movement: add a keyframe, go on, move or resize it' + (main ? ' (Zoom, on the first tab)' : ' on the picture') + '. Each change at another moment makes a new one.')
                + act('key', 'diamond', here ? 'Remove this keyframe' : 'Add a keyframe', 'is-wide' + (here ? '' : ' is-main')) + (n ? '<div class="ed-two">' + act('key-prev', 'chevron-left', 'Last') + act('key-next', 'chevron-right', 'Next') + '</div>' + act('key-none', 'trash-2', 'Remove all ' + n, 'is-wide') : ''));
    }

    function soundOf(item) {
        const audio = item.type === 'audio', m = E.media(item), short = audio && m && item.role === 'music' && R.end(item) < E.length() - 1;
        return group('Loudness', slide('Volume', 'volume', 0, 2, 0.01, 1, 'pct') + check('Mute', 'muted') + (item.type !== 'sfx' ? slide('Fades in', 'fadeIn', 0, 10, 0.1, 0, 's') + slide('Fades out', 'fadeOut', 0, 10, 0.1, 0, 's') : ''))
            + (audio ? group('Music and voice', slide('Softer while people talk', 'duck', 0, 1, 0.01, 0, 'pct') + pick('This is', 'role', { music: 'Music', voice: 'A voice', sound: 'A sound' }, 'sound') + (short ? act('repeat', 'repeat', 'Repeat until the end', 'is-wide') : '')) : '')
            + (item.type !== 'sfx' ? group('Style', pick('Sounds like', 'voice', names(A.STYLES), 'none') + (A.STYLES[item.voice] && A.STYLES[item.voice].hint ? hint(A.STYLES[item.voice].hint + '.') : '')) : '')
            + (audio && item.from && E.detachedOf(item).clips.length ? group('Detached audio', hint('This is the sound of a video clip, on a row of its own: move it, cut it or delete it apart from the picture.') + act('attach', 'link', 'Attach it to its video again', 'is-wide')) : '')
            + (item.type === 'video' ? group('Do more', (E.canDetach(item) ? act('detach', 'unplug', 'Detach audio', 'is-wide') + hint('Its sound goes on a row of its own, to move, cut or delete apart from the picture.')
                : item.detached && E.detachedOf(item).sounds.length ? hint('Its sound is on a row of its own.') + act('attach', 'link', 'Attach audio again', 'is-wide') : '')
                + act('silences', 'audio-waveform', 'Cut out silences', 'is-wide') + act('samesound', 'copy', 'The same sound on all clips', 'is-wide')) : '');
    }

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    function nothing() {
        const has = E.length() > 0, main = E.main().items.length > 0;
        const job = (k, i, t, s, off) => '<button type="button" data-job="' + k + '"' + (off ? ' disabled' : '') + '>' + ic(i) + '<span><b>' + t + '</b><small>' + s + '</small></span></button>';
        box.innerHTML = '<div class="ed-ihead"><b>Your video</b></div><div class="ed-ibody"><div class="ed-list">'
            + job('silences', 'audio-waveform', 'Cut out silences', 'All the pauses, in one go', !main) + job('title', 'type', 'Add a title', 'At the playhead') + job('music', 'music', 'Add music', 'Softer while people talk')
            + job('blur', 'scan-eye', 'Hide something', 'Blur a name, a face or a number', !has) + job('look', 'palette', 'Better colours', 'Filters, light and warmth', !main) + job('voice', 'mic', 'Talk over it', 'Record your voice', !has) + job('tall', 'smartphone', 'Make it tall', 'For Reels, TikTok and Shorts') + job('parts', 'scissors-line-dashed', 'Auto cut into parts', 'Short enough for Reels and Shorts, with bumpers', !has) + job('aiclips', 'sparkles', 'AI clips', 'The AI picks the best moments for Shorts and Reels', !has) + '</div>'
            + '<div class="ed-facts"><span>Length<b>' + Studio.time(E.length(), true) + '</b></span><span>Size<b>' + st.p.width + ' × ' + st.p.height + '</b></span><span>Frames<b>' + st.p.fps + ' a second</b></span></div>'
            + '<label class="ed-slide">Loudness of everything<output></output><input type="range" id="edMaster" min="0" max="1.5" step="0.01" value="' + (st.p.masterVolume === undefined ? 1 : st.p.masterVolume) + '"></label>'
            + '<p class="ed-hint">Click anything on the timeline or on the picture to change it here.</p></div>';
        const r = box.querySelector('#edMaster'), o = box.querySelector('output');
        o.textContent = FMT.pct(r.value);
        r.oninput = () => (E.begin(), (st.p.masterVolume = Number(r.value)), (o.textContent = FMT.pct(r.value)), E.sync());
        r.onchange = () => E.commit({ inspector: false });
        box.querySelectorAll('[data-job]').forEach((b) => (b.onclick = () => ({
            silences: () => ui.silences(), parts: () => Studio.Parts.open(), aiclips: () => Studio.AiClips.open(), title: () => P.use({ k: 'text', v: P.TEXTS.findIndex((p) => p.name === 'Clean') }), music: () => P.show('sound', 'music'), voice: () => P.show('sound', 'voice'), look: () => P.show('filters'),
            blur: () => P.use({ k: 'area', v: 'blur' }),
            tall: () => {
                const s = Math.min(st.p.width, st.p.height);
                E.resize(Math.round((s * 1) / 2) * 2, Math.round((s * 16) / 9 / 2) * 2);
                if (P.tab === 'frame') P.draw();
                ui.toast('success', 'The video is tall now. Select a clip and press Fill to fill the frame, then slide the picture.');
            },
        })[b.getAttribute('data-job')]()));
    }

    function several(list) {
        const sound = list.some((f) => f.item.type === 'video' || f.item.type === 'audio');
        box.innerHTML = '<div class="ed-ihead"><b>' + list.length + ' things selected</b></div><div class="ed-ibody"><div class="ed-list"><button type="button" data-many="dup">' + ic('copy-plus') + '<span><b>Duplicate</b></span></button>' + (E.canPasteStyle() ? '<button type="button" data-many="paste">' + ic('paint-roller') + '<span><b>Paste the look</b></span></button>' : '')
            + (sound ? '<button type="button" data-many="mute">' + ic('volume-x') + '<span><b>Mute</b></span></button><button type="button" data-many="loud">' + ic('volume-2') + '<span><b>With sound</b></span></button>' : '') + '<button type="button" data-many="del">' + ic('trash-2') + '<span><b>Delete</b></span></button></div><p class="ed-hint">Drag one to move them all.</p></div>';
        const mute = (on) => E.change(() => list.forEach((f) => (f.item.type === 'video' || f.item.type === 'audio') && (f.item.muted = on)));
        box.querySelectorAll('[data-many]').forEach((b) => (b.onclick = () => ({ dup: E.duplicate, del: E.remove, paste: E.pasteStyle, mute: () => mute(true), loud: () => mute(false) })[b.getAttribute('data-many')]()));
    }

    I.draw = function () {
        if (!st.p) return;
        const list = E.picked();
        if (!list.length) {
            shown = null;
            return nothing();
        }
        if (list.length > 1) {
            shown = null;
            return several(list);
        }
        const { item, track } = list[0], tabs = tabsOf(item, track), scroll = shown === item.id ? (box.querySelector('.ed-ibody') || {}).scrollTop : 0;
        if (!tabs[tab]) tab = 'main';
        shown = item.id;
        const m = E.media(item);
        const body = m && m.missing ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>This file is not open.</span></p>' + act('find', 'folder-search', 'Find it', 'is-wide is-main')
            : tab === 'colour' ? colour(item) : tab === 'move' ? move(item, track) : tab === 'sound' ? soundOf(item) : OWN[item.type](item, track);
        box.innerHTML = '<div class="ed-ihead"><b title="' + esc(E.nameOf(item)) + '">' + esc(E.nameOf(item)) + '</b><button type="button" data-act="dup" title="Duplicate (Ctrl D)" aria-label="Duplicate">' + ic('copy-plus') + '</button><button type="button" data-act="del" title="Delete (Del)" aria-label="Delete">' + ic('trash-2') + '</button></div>'
            + (Object.keys(tabs).length > 1 ? '<div class="ed-subs" role="tablist">' + Object.entries(tabs).map(([k, l]) => '<button type="button" role="tab" data-itab="' + k + '"' + (tab === k ? ' class="is-on" aria-selected="true"' : '') + '>' + l + '</button>').join('') + '</div>' : '')
            + '<div class="ed-ibody">' + (track.locked ? '<p class="ed-warn">' + ic('lock') + '<span>This row is locked. Unlock it on the timeline to change it.</span></p>' : '') + '<fieldset' + (track.locked ? ' disabled' : '') + '>' + body + '</fieldset></div>';
        fill(item);
        if (item.type === 'callout') looksOf(item);
        box.querySelector('.ed-ibody').scrollTop = scroll || 0;
    };

    /** A promo card's 20 looks, each drawn with its own words (their fonts as they come). */
    function looksOf(item) {
        const CO = R.callouts, c = item.callout || {}, K = CO && R.CALLOUT_KINDS[c.kind], btns = box.querySelectorAll('.ed-promolooks [data-v]');
        if (!K || !btns.length) return;
        const paint = () => btns.forEach((b) => {
            const cv = b.querySelector('canvas');
            if (cv && cv.isConnected) CO.paint(cv.getContext('2d'), Object.assign({}, c, { look: b.getAttribute('data-v'), col: null, font: null }), cv.width, cv.height, K.still);
        });
        paint();
        const fams = new Set();
        R.CALLOUT_LOOKS.forEach((l) => CO.fonts({ kind: c.kind, look: l.key }).forEach((f) => fams.add(f)));
        Promise.all(Array.from(fams).map(E.loadFont)).then(paint);
    }

    // speed: 0.1x .. 10x on a slider with 1x in the middle
    const SPECIAL = {
        '@len': { get: (i) => Math.round(R.len(i) * 100) / 100, set(i, v, track) {
            v = Math.max(E.MIN, v || 0);
            const m = E.media(i);
            i.out = i.in + v * (i.speed || 1);
            if ((i.type === 'video' || i.type === 'audio') && m && m.duration) i.out = Math.min(i.out, m.duration);
            delete i.whole;
        } },
        '@speed': { get: (i) => 0.5 + Math.log10(i.speed || 1) / 2, set: (i, v) => (i.speed = Math.abs(v - 0.5) < 0.012 ? 1 : Math.round(clamp(Math.pow(10, (v - 0.5) * 2), 0.1, 10) * 100) / 100), out: (i) => FMT.x(i.speed || 1) },
        '@bg': { get: (i) => (!i.text.bg || i.text.bgA === 0 ? 'none' : i.text.bgMode === 'lines' ? 'lines' : 'box'), set(i, v) {
            if (v === 'none') return delete i.text.bg;
            i.text.bg = i.text.bg || '#1c1d16';
            if (i.text.bgA === 0) delete i.text.bgA;
            i.text.bgMode = v === 'lines' ? 'lines' : 'box';
        } },
        '@fill2': { get: (i) => !!i.shape.fill2, set: (i, v) => (v ? (i.shape.fill2 = '#ff5c4d') : delete i.shape.fill2) },
        '@down': { get: (i) => (i.shape.down === false ? 'up' : 'down'), set: (i, v) => (i.shape.down = v === 'down') },
        // a promo card's look: its own colours and font give way to the look's
        '@look': { get: (i) => i.callout.look, set(i, v) {
            i.callout.look = v;
            delete i.callout.col;
            delete i.callout.font;
            R.callouts.fonts(i.callout).forEach(E.loadFont);
        } },
    };
    const value = (item, k) => (SPECIAL[k] ? SPECIAL[k].get(item) : k.startsWith('pose.') ? E.poseNow(item)[k.slice(5)] : get(item, k));

    /** The fields' values (also while something is dragged on the picture). */
    function fill(item) {
        box.querySelectorAll('[data-k]').forEach((el) => {
            const k = el.getAttribute('data-k');
            let v = value(item, k);
            const def = el.getAttribute('data-def');
            if (v === undefined || v === null || v === '') v = el.type === 'checkbox' ? def === '1' : def;
            if (el.type === 'checkbox') el.checked = !!v;
            else if (document.activeElement !== el || el.type === 'range') {
                if (el.type === 'number') v = Math.round(Number(v || 0) * 100) / 100;
                if (el.type === 'color') v = /^#[0-9a-f]{6}$/i.test(v) ? v : def && /^#[0-9a-f]{6}$/i.test(def) ? def : '#ffffff';
                el.value = v === null ? '' : v;
            }
            write(el, item);
        });
        box.querySelectorAll('[data-seg]').forEach((s) => {
            const v = value(item, s.getAttribute('data-seg')) || s.getAttribute('data-def');
            s.querySelectorAll('[data-v]').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-v') === String(v)));
        });
        box.querySelectorAll('[data-speed] [data-v]').forEach((b) => b.classList.toggle('is-on', Number(b.getAttribute('data-v')) === (item.speed || 1)));
        box.querySelectorAll('[data-flip]').forEach((b) => b.classList.toggle('is-on', !!item[b.getAttribute('data-flip')]));
        box.querySelectorAll('[data-tog]').forEach((b) => {
            const t = b.getAttribute('data-tog'), tx = item.text || {};
            b.classList.toggle('is-on', t === 'bold' ? (Number(tx.weight) || 800) >= 600 : !!tx[t]);
        });
    }
    function write(el, item) {
        const o = el.type === 'range' ? el.parentNode.querySelector('output') : null;
        if (!o) return;
        const k = el.getAttribute('data-k');
        o.textContent = SPECIAL[k] && SPECIAL[k].out ? SPECIAL[k].out(item) : FMT[el.getAttribute('data-fmt')](Number(el.value));
    }

    ui.inspector = function (soft) {
        const f = E.selected();
        if (soft && f && shown === f.item.id) return fill(f.item);
        if (soft) return;
        I.draw();
    };
    ui.focusText = function () {
        tab = 'main';
        I.draw();
        const t = box.querySelector('[data-k="text.body"], [data-k="sticker.text"]');
        if (t) (t.focus(), t.select());
    };

    // fields that show or hide others
    const REDRAW = /^(text\.(variant|themeId|fxShadow)|@bg|@fill2|callout\.(col\.\w+|pic)|shape\.key|blur\.kind|frame\.key|(enter|exit|loop|motion)\.type|tanim\.(in|out|loop)|key\.on|voice|role)$/;

    function apply(el, item, last) {
        const k = el.getAttribute('data-k');
        let v = el.type === 'checkbox' ? el.checked : el.type === 'range' || el.type === 'number' ? Number(el.value) : el.value;
        if (el.type === 'number' && el.value === '' && !last) return;
        E.begin();
        if (SPECIAL[k]) SPECIAL[k].set(item, v);
        else if (k.startsWith('pose.')) {
            const p = k.slice(5), pose = E.poseNow(item);
            if (p === 'rot') v = E.normDeg(v);
            const next = { [p]: v };
            // the size: the height goes along, and so do a text's letters
            if (p === 'w' && pose.h > 0) next.h = (pose.h * v) / pose.w;
            E.setPose(item, next);
        } else if (k === 'in' || k === 'out') {
            const m = E.media(item), end = m && m.duration ? m.duration : Infinity;
            item[k] = k === 'in' ? clamp(v, 0, item.out - 0.1) : clamp(v, item.in + 0.1, end);
        } else if (k === 'start') {
            item.start = Math.max(0, v);
            delete item.whole;
        } else if (k === 'text.themeId') item.text.themeId = Number(v);
        else if (k === 'mask' && !v) delete item.mask;
        else if (k === 'text.font') {
            if (v) (item.text.font = v), E.loadFont(v);
            else delete item.text.font;
        } else {
            set(item, k, v);
            if (/\.colors\.\d$/.test(k)) {
                // the others keep theirs: a list without holes
                const o = item[k.split('.')[0]], list = item.type === 'frame' ? R.deco.frameColors(o.key) : R.deco.stickerColors(o.key);
                o.colors = Object.assign([], list, o.colors);
            }
        }
        if (k === 'enter.type' && !(item.enter.dur > 0)) item.enter.dur = 0.5;
        if (k === 'exit.type' && !(item.exit.dur > 0)) item.exit.dur = 0.4;
        if (k === 'loop.type') item.loop = Object.assign({ speed: 1, amount: 1 }, item.loop);
        if (k === 'motion.type') item.motion = Object.assign({ amount: 0.5 }, item.motion);
        if (/^tanim\./.test(k)) item.tanim = Object.assign({ inDur: 1, outDur: 0.6, speed: 1, amount: 1 }, item.tanim);
        if (k === 'tanim.in' && v === 'karaoke') item.tanim.inDur = Math.max(1, Math.round(R.len(item) * 7) / 10);
        if (k === 'frame.key') delete item.frame.colors;
        if (k === 'key.on' && v && !item.key.color) item.key.color = '#00c853';
        if (k === 'shape.key' && R.SHAPES[v] && R.SHAPES[v].line && !(item.shape.sw > 0)) item.shape.sw = 12;
        if (k === 'shape.font') E.loadFont(v || 'Poppins');
        if (k === 'callout.font' && v) E.loadFont(v);
        write(el, item);
        E.redraw();
        if (/^(volume|muted|voice|pitch|@speed|duck)$/.test(k)) E.sync();
    }

    function preview(item, k) {
        const len = R.len(item);
        if (k === 'enter.type' || k === 'loop.type' || k === 'motion.type' || k === 'tanim.in' || k === 'tanim.loop') P.playFor(item.start - (k === 'enter.type' ? 0.3 : 0), Math.min(k === 'motion.type' ? 5 : 2.6, len + 0.3));
        if (k === 'exit.type' || k === 'tanim.out') P.playFor(R.end(item) - 1.4, 1.7);
        if (k === 'sound' && item.sound !== 'none') E.playSfx(item.sound);
    }

    const ACTS = {
        dup: () => E.duplicate(), del: () => E.remove(), left: () => E.turn(-90), right: () => E.turn(90), up: () => E.layerStep(-1), down: () => E.layerStep(1), 'to-layer': () => E.toLayer(), 'copy-layer': () => E.copyToLayer(), 'to-main': () => E.toMain(), 'crop-on': () => E.cropStart(), 'crop-off': () => E.cropDone(),
        freeze: () => E.freeze(3), silences: () => ui.silences(), detach: () => E.detach(), attach: () => E.attach(), filters: () => P.show('filters'), effects: () => P.show('effects'),
        fxall: (i) => E.change(() => delete i.on),
        'co-col': (i) => E.change(() => delete i.callout.col),
        fxclip: (i) => {
            const c = E.clipUnder(i);
            if (c) E.change(() => (i.on = E.rootOf(c.item)));
        },
        replace: (i) => ui.replace(i), repeat: (i) => E.repeatSound(i), find: (i) => ui.relink(i.mediaId), key: (i) => E.toggleKey(i),
        'key-none': (i) => E.change(() => {
            const pose = E.poseNow(i);
            delete i.keys;
            E.setPose(i, pose);
        }),
        'key-prev': (i) => goKey(i, -1), 'key-next': (i) => goKey(i, 1),
        zoom1: (i) => zoom(i, 1.35), zoom2: (i) => zoom(i, 1.9),
        watch: (i) => P.playFor(i.start - 0.3, Math.min(R.len(i) + 0.6, 8)),
        nofilter: (i) => E.change(() => {
            // the clip's filter layers go; a layer that has nothing else goes too
            if (isPic(i)) E.fxOver(i).filter(E.isFilter).forEach((l) => E.dropLayer(l));
            delete i.look;
            delete i.lookAmount;
            delete i.lut;
            if (i.type === 'fx' && E.fxEmpty(i)) E.dropLayer(i);
        }),
        recolour: (i) => E.change(() => ['look', 'lookAmount', 'lut', 'adj', 'filters'].forEach((k) => delete i[k])),
        'shape-back': (i) => E.change(() => {
            delete i.box.h;
            (i.keys || []).forEach((k) => delete k.h);
        }),
        samecolour: (i) => {
            let n = 0;
            E.change(() => st.p.tracks.forEach((t) => t.items.forEach((o) => {
                if (!isPic(o) || o === i) return;
                n++;
                ['look', 'lookAmount', 'lut', 'adj'].forEach((k) => (i[k] === undefined ? delete o[k] : (o[k] = JSON.parse(JSON.stringify(i[k])))));
            })));
            ui.toast('success', n ? 'The same colours are on all ' + (n + 1) + ' clips.' : 'There is only this one.');
        },
        samesound: (i) => {
            E.change(() => E.main().items.forEach((o) => o !== i && o.type === 'video' && ['volume', 'muted', 'voice'].forEach((k) => (i[k] === undefined ? delete o[k] : (o[k] = i[k])))));
            ui.toast('success', 'Every clip of the main video has this volume and style now.');
        },
        free: (i) => E.change(() => {
            const t = E.theme(i.text.themeId), tx = i.text;
            Object.assign(tx, { variant: 'free', font: t.headingFont, color: tx.color || (tx.variant === 'trivia' || tx.variant === 'bubble' ? t.colors.cardText : t.colors.text), hl: t.colors.accent, weight: 800 });
            if (/caption|bubble|trivia/.test(tx.variant)) Object.assign(tx, { bg: t.colors.card, bgMode: 'box' });
            tx.fxShadow = tx.fxShadow || 'soft';
        }),
        eye: (i) => {
            ui.toast('info', 'Click the background on the picture.');
            document.getElementById('edBox').classList.add('is-eye');
            E.eyedrop = (pt) => {
                E.eyedrop = null;
                document.getElementById('edBox').classList.remove('is-eye');
                const c = document.createElement('canvas');
                c.width = st.p.width;
                c.height = st.p.height;
                const was = i.key.on;
                i.key.on = false;
                try {
                    E.frame(c, st.time);
                    const d = c.getContext('2d').getImageData(clamp(Math.round(pt.x), 0, c.width - 1), clamp(Math.round(pt.y), 0, c.height - 1), 1, 1).data;
                    E.change(() => {
                        i.key.on = true;
                        i.key.color = '#' + [0, 1, 2].map((n) => d[n].toString(16).padStart(2, '0')).join('');
                    });
                } finally {
                    i.key.on = was;
                }
            };
        },
    };
    function goKey(item, dir) {
        const t = st.time - item.start, k = item.keys.filter((x) => (dir > 0 ? x.t > t + 0.02 : x.t < t - 0.02)).sort((a, b) => (a.t - b.t) * dir)[0];
        if (k) E.seek(item.start + k.t);
    }
    function zoom(item, by) {
        if (st.time < item.start || st.time > R.end(item) - 1) E.seek(item.start + Math.min(1, R.len(item) / 3));
        E.zoomHere(item, by, 2.5);
        P.playFor(st.time - 0.2, 4.2);
    }

    /** For kinds of layers that bring their own settings (studio-decks.js): what each kind has, and the field makers. */
    I.extend = { OWN, SPECIAL, ACTS, parts: { group, slide, pick, check, num, color, act, hint, place, timing, layer } };

    I.init = function (el) {
        box = el;
        const current = () => (E.selected() || {}).item;
        const field = (e) => e.target.closest && e.target.closest('[data-k]');
        box.addEventListener('input', (e) => {
            const f = field(e), item = current();
            if (f && item && f.tagName !== 'SELECT' && f.type !== 'checkbox') apply(f, item);
        });
        box.addEventListener('change', (e) => {
            const f = field(e), item = current();
            const rfo = e.target.getAttribute && e.target.getAttribute('data-rf-o');
            if (rfo && item && Studio.AutoFrame) return Studio.AutoFrame.option(item, rfo, e.target.checked);
            if (!f || !item) return;
            const k = f.getAttribute('data-k');
            apply(f, item, true);
            const again = REDRAW.test(k) || f.tagName === 'SELECT' || f.type === 'checkbox' || f.type === 'number';
            E.commit({ inspector: again || (f.type === 'range' && /strokeW|border\.w|shape\.sw|@speed/.test(k)) });
            if (/^text\.(variant|themeId)$/.test(k)) E.fontsReady();
            // a promo card's looks show its new words (the field after it keeps the focus)
            if (/^callout\.f\./.test(k) && !again) looksOf(item);
            preview(item, k);
        });
        // a slider back to where it was
        box.addEventListener('dblclick', (e) => {
            const s = e.target.closest('.ed-slide'), f = s && s.querySelector('[data-k]'), item = current();
            if (!f || !item) return;
            f.value = f.getAttribute('data-def');
            apply(f, item, true);
            E.commit();
        });
        box.addEventListener('toggle', (e) => {
            const g = e.target.getAttribute && e.target.getAttribute('data-grp');
            if (g) closed[e.target.open ? 'delete' : 'add'](g);
        }, true);
        box.addEventListener('click', (e) => {
            const b = e.target.closest('button'), item = current();
            if (!b || !item) return;
            const at = (n) => b.getAttribute(n);
            if (at('data-itab')) {
                tab = at('data-itab');
                shown = null;
                return I.draw();
            }
            if (at('data-rf') && Studio.AutoFrame) return Studio.AutoFrame.act(item, at('data-rf'));
            if (at('data-act')) return ACTS[at('data-act')](item);
            if (at('data-pick')) return E.select(at('data-pick'));
            if (at('data-fxoff')) return E.change(() => {
                item.fx = Object.assign({}, item.fx);
                delete item.fx[at('data-fxoff')];
                // an effect layer with nothing left goes
                const f = item.type === 'fx' && E.fxEmpty(item) ? E.find(item.id) : null;
                if (f) f.track.items.splice(f.track.items.indexOf(f.item), 1);
            });
            if (at('data-flip')) return E.change(() => (item[at('data-flip')] = !item[at('data-flip')]));
            if (at('data-tog')) return E.change(() => {
                const t = at('data-tog');
                if (t === 'bold') item.text.weight = (Number(item.text.weight) || 800) >= 600 ? 400 : 800;
                else item.text[t] = !item.text[t];
            });
            if (at('data-at')) return E.change(() => {
                const b2 = E.bounds.get(item.id), p = at('data-at'), w = b2 ? b2.w / st.p.width : item.box.w, h = b2 ? b2.h / st.p.height : 0.2, mx = 0.04, my = 0.04 * (st.p.width / st.p.height);
                E.setPose(item, { x: p.includes('w') ? mx + w / 2 : p.includes('e') ? 1 - mx - w / 2 : 0.5, y: p.includes('n') ? my + h / 2 : p.includes('s') ? 1 - my - h / 2 : 0.5 });
            });
            if (!at('data-v')) return;
            const v = at('data-v');
            const sg = b.closest('[data-seg]');
            if (sg) return E.change(() => {
                const k = sg.getAttribute('data-seg');
                if (SPECIAL[k]) SPECIAL[k].set(item, v);
                else set(item, k, v);
            });
            if (b.closest('[data-speed]')) return E.setSpeed(item, Number(v)), I.draw();
            if (b.closest('[data-crop]')) return E.change(() => {
                const m = E.media(item), want = Number(v), own = m && m.width ? m.width / m.height : 16 / 9;
                if (!want) return delete item.crop;
                const x = want < own ? (1 - want / own) / 2 : 0, y = want > own ? (1 - own / want) / 2 : 0;
                item.crop = { l: x, r: x, t: y, b: y };
            });
        });
    };
})();
