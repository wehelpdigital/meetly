/*
 * Meetly deck editor: the panels and windows (E.panels), and the small DOM
 * helpers the page uses (E.dom). deck-editor-ui.js puts them on the page.
 *
 *   inspector(box)   the "Edit" tab: what the selected things look like, where they are, their effects
 *                    and how they come in
 *   slide(box)       the "Slide" tab: its background, its transition, every slide at once
 *   layers(box)      the "Layers" tab: what is on the slide, top first; show, hide, lock, order
 *   library(kind)    the ready-made slides: 200 layouts and 200 templates, by kind, with a search
 *   icons(onPick)    every Lucide icon, with a search
 *   shapes(anchor, onPick), help(), dialog(title, body), popover(anchor, body, title)
 */
(function () {
    'use strict';

    const D = window.MeetlyDeck, L = D.library, E = window.DeckEditor;
    const ICONS = window.DECK_ICONS || {};
    const R = Math.round;
    const clamp = D.clamp;

    // ------------------------------------------------------------------
    // DOM helpers
    // ------------------------------------------------------------------

    /** h('div.a.b', {on: {click}, text, html, style, ...attributes}, ...children) */
    function h(tag, props, ...kids) {
        const parts = tag.split('.');
        const el = document.createElement(parts[0] || 'div');
        if (parts.length > 1) el.className = parts.slice(1).join(' ');
        const p = props || {};
        for (const k of Object.keys(p)) {
            const v = p[k];
            if (v === undefined || v === null || v === false) continue;
            if (k === 'on') Object.keys(v).forEach((ev) => el.addEventListener(ev, v[ev]));
            else if (k === 'style' && typeof v === 'object') Object.assign(el.style, v);
            else if (k === 'html') el.innerHTML = v;
            else if (k === 'text') el.textContent = v;
            else if (k === 'cls') el.className += (el.className ? ' ' : '') + v;
            else if (['value', 'checked', 'disabled', 'hidden', 'selected', 'min', 'max', 'step', 'title', 'type', 'placeholder', 'tabIndex'].indexOf(k) >= 0) el[k] = v;
            else el.setAttribute(k, v === true ? '' : v);
        }
        kids.flat(4).forEach((c) => {
            if (c === null || c === undefined || c === false) return;
            el.append(c.nodeType ? c : document.createTextNode(String(c)));
        });
        return el;
    }
    /** A Lucide icon (the editor's own buttons). */
    function ic(name, cls) {
        const t = document.createElement('template');
        t.innerHTML = '<svg class="ic' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || '') + '</svg>';
        return t.content.firstChild;
    }
    /** A drawing from the icon library (already plain shapes, checked by the server). */
    function iconSvg(svg, cls) {
        const t = document.createElement('template');
        t.innerHTML = '<svg class="' + (cls || 'ic') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + svg + '</svg>';
        return t.content.firstChild;
    }
    const btn = (icon, label, onClick, cls, title) => h('button.dk-btn' + (cls ? '.' + cls : ''), { type: 'button', on: { click: onClick }, title: title || null }, icon ? ic(icon) : null, label ? h('span', { text: label }) : null);
    const tool = (icon, label, onClick, title) => h('button.dk-t', { type: 'button', on: { click: onClick }, title: title || label, 'aria-label': title || label }, ic(icon), label ? h('span', { text: label }) : null);

    E.dom = { h, ic, iconSvg, btn, tool };

    // ------------------------------------------------------------------
    // Controls (each change goes to E.set on the selected elements)
    // ------------------------------------------------------------------

    const row = (label, ...control) => h('label.dk-row', null, h('span', { text: label }), ...control);
    const sec = (title, ...kids) => h('section.dk-sec', null, h('h3', { text: title }), ...kids);

    /** A colour field; none: a "no colour" switch next to it. */
    function colour(value, onInput, none) {
        const safe = /^#[0-9a-f]{6}$/i.test(value || '') ? value : toHex(value) || '#000000';
        const input = h('input', { type: 'color', value: safe, on: { input: () => onInput(input.value) } });
        if (!none) return input;
        const off = !value || value === 'none';
        const box = h('span.dk-colour', null, input);
        const cb = h('input', { type: 'checkbox', checked: !off, title: 'Use a colour', on: { change: () => onInput(cb.checked ? input.value : null) } });
        input.disabled = off;
        cb.addEventListener('change', () => (input.disabled = !cb.checked));
        box.prepend(cb);
        return box;
    }
    function toHex(c) {
        if (!c || typeof c !== 'string') return null;
        const m = c.match(/^rgba?\((\d+),\s*(\d+),\s*(\d+)/);
        if (m) return '#' + [m[1], m[2], m[3]].map((n) => (+n).toString(16).padStart(2, '0')).join('');
        if (/^#[0-9a-f]{3}$/i.test(c)) return '#' + c.slice(1).split('').map((x) => x + x).join('');
        return null;
    }
    function range(label, value, min, max, step, onInput, fmt) {
        const out = h('output', { text: (fmt || String)(value) });
        const input = h('input', {
            type: 'range', min, max, step, value,
            on: { input: () => { out.textContent = (fmt || String)(Number(input.value)); onInput(Number(input.value)); } },
        });
        return h('label.dk-slide', null, h('span', { text: label }), out, input);
    }
    function select(options, value, onChange, cls) {
        const s = h('select' + (cls ? '.' + cls : ''), { on: { change: () => onChange(s.value) } },
            options.map(([v, label, style]) => h('option', { value: v, text: label, style: style || null })));
        s.value = String(value);
        return s;
    }
    function seg(options, value, onChange, title) {
        const wrap = h('div.dk-seg', { role: 'group', 'aria-label': title || null });
        options.forEach(([v, label, icon]) => {
            const b = h('button', {
                type: 'button', title: label, 'aria-label': label, 'aria-pressed': String(String(v) === String(value)),
                cls: String(v) === String(value) ? 'is-on' : '',
                on: {
                    click: () => {
                        wrap.querySelectorAll('button').forEach((x) => { x.classList.remove('is-on'); x.setAttribute('aria-pressed', 'false'); });
                        b.classList.add('is-on');
                        b.setAttribute('aria-pressed', 'true');
                        onChange(v);
                    },
                },
            }, icon ? ic(icon) : h('span', { text: label }));
            wrap.append(b);
        });
        return wrap;
    }
    function check(label, on, onChange) {
        const cb = h('input', { type: 'checkbox', checked: !!on, on: { change: () => onChange(cb.checked) } });
        return h('label.dk-check', null, cb, h('span', { text: label }));
    }
    function number(value, onChange, opts) {
        const o = opts || {};
        const input = h('input.dk-num', { type: 'number', value: R(value * 10) / 10, step: o.step || 1, on: { change: () => { const v = Number(input.value); if (Number.isFinite(v)) onChange(v); } } });
        if (o.label) input.setAttribute('aria-label', o.label);
        return input;
    }
    E.dom.controls = { row, sec, colour, range, select, seg, check, number };

    const set = (key, value) => E.set(key, value);
    const u = () => E.u();
    const px = (v) => R(v) + ' px';
    const pct = (v) => R(v * 100) + '%';
    const sec1 = (v) => (R(v * 10) / 10) + ' s';

    const TYPE_NAMES = { text: 'Text', img: 'Picture', shape: 'Shape', line: 'Line', emoji: 'Emoji', icon: 'Icon', table: 'Table', chart: 'Chart' };
    const TYPE_ICONS = { text: 'type', img: 'image', shape: 'shapes', line: 'minus', emoji: 'smile', icon: 'star', table: 'table', chart: 'chart-column' };
    E.typeName = (el) => (el.t === 'img' && el.gif ? 'GIF' : TYPE_NAMES[el.t] || 'Item');
    E.typeIcon = (el) => (el.t === 'img' && el.gif ? 'image-play' : TYPE_ICONS[el.t] || 'square');
    E.labelOf = (el) => {
        if (el.t === 'text') return String(el.tx || '').split('\n')[0].slice(0, 40) || 'Text';
        if (el.t === 'emoji') return 'Emoji ' + (el.ch || '');
        if (el.t === 'icon') return 'Icon · ' + String(el.name || '').replace(/-/g, ' ');
        if (el.t === 'shape') return (D.SHAPES[el.sh] || {}).label || 'Shape';
        if (el.t === 'img' && !el.src) return 'Picture place';
        return E.typeName(el);
    };

    const fonts = () => (E.cfg.fonts && E.cfg.fonts.length ? E.cfg.fonts : D.FONTS);
    const fontSelect = (value, onChange) => select(fonts().map((f) => [f, f, 'font-family:"' + f + '"']), value || 'Plus Jakarta Sans', (f) => {
        D.ensureFont(f, 400, false);
        D.ensureFont(f, 700, false);
        onChange(f);
    }, 'dk-font');

    // ------------------------------------------------------------------
    // The "Edit" tab
    // ------------------------------------------------------------------

    const pos = {}; // the position fields, kept up to date while dragging
    E.panels = {};

    E.panels.syncPosition = function () {
        const el = E.one();
        if (!el || !pos.x) return;
        const put = (input, v) => {
            if (document.activeElement !== input) input.value = R(v);
        };
        put(pos.x, el.x);
        put(pos.y, el.y);
        put(pos.w, el.w);
        put(pos.h, el.h);
        put(pos.r, el.r || 0);
    };

    E.panels.inspector = function (box) {
        box.textContent = '';
        Object.keys(pos).forEach((k) => delete pos[k]);
        const els = E.selected();
        if (!els.length) return box.append(nothingSelected());
        if (els.length > 1) return box.append(many(els));
        const el = els[0];
        const head = h('div.dk-ihead', null,
            h('span.dk-itype', null, ic(E.typeIcon(el)), h('b', { text: E.typeName(el) })),
            h('span.sp'),
            tool(el.lock ? 'lock' : 'lock-open', '', () => { E.set('lock', el.lock ? undefined : 1); E.emit('select'); }, el.lock ? 'Unlock it' : 'Lock it (it cannot be moved)'),
            tool(el.hide ? 'eye-off' : 'eye', '', () => { E.set('hide', el.hide ? undefined : 1); E.emit('select'); }, el.hide ? 'Show it' : 'Hide it while presenting'),
            tool('copy-plus', '', () => E.duplicate(), 'Make a copy (Ctrl+D)'),
            tool('trash-2', '', () => E.remove(), 'Delete (Delete key)'));
        box.append(head);
        const body = ({ text: textPanel, img: picturePanel, shape: shapePanel, line: linePanel, emoji: emojiPanel, icon: iconPanel, table: tablePanel, chart: chartPanel }[el.t] || (() => null))(el);
        if (body) box.append(body);
        box.append(positionPanel(el), effectsPanel(el), motionPanel(el), arrangePanel());
    };

    function nothingSelected() {
        return h('div.dk-empty', null,
            ic('wand-sparkles', 'is-big'),
            h('p', null, h('b', { text: 'Click something on the slide to change it.' })),
            h('p', { text: 'Add words, pictures, GIFs, shapes, emojis and icons from the bar above the slide. The Slide tab changes its background and how it comes in.' }),
            h('div.dk-two', null,
                btn('layout-template', 'Ready-made slides', () => E.panels.library('layouts')),
                btn('paintbrush', 'Background', () => E.emit('tab', { tab: 'slide' }))),
            h('p.dk-hint', null, ic('keyboard'), 'Press ', h('kbd', { text: '?' }), ' for the keyboard shortcuts.'));
    }

    function many(els) {
        return h('div', null,
            h('div.dk-ihead', null, h('span.dk-itype', null, ic('layers'), h('b', { text: els.length + ' selected' })), h('span.sp'),
                tool('copy-plus', '', () => E.duplicate(), 'Make copies'), tool('trash-2', '', () => E.remove(), 'Delete them')),
            sec('Line them up',
                h('div.dk-align', null,
                    tool('align-start-vertical', '', () => E.align('l'), 'Left edges'), tool('align-center-vertical', '', () => E.align('c'), 'Middles, across'),
                    tool('align-end-vertical', '', () => E.align('r'), 'Right edges'), tool('align-start-horizontal', '', () => E.align('t'), 'Tops'),
                    tool('align-center-horizontal', '', () => E.align('m'), 'Middles, up and down'), tool('align-end-horizontal', '', () => E.align('b'), 'Bottoms')),
                h('div.dk-two', null,
                    btn('align-horizontal-distribute-center', 'Space across', () => E.align('h'), 'is-small'),
                    btn('align-vertical-distribute-center', 'Space up and down', () => E.align('v'), 'is-small'))),
            sec('See-through', range('Opacity', els[0].o === undefined ? 1 : els[0].o, 0, 1, 0.01, (v) => set('o', v >= 1 ? undefined : v), pct)),
            arrangePanel());
    }

    function textPanel(el) {
        const fs = el.fs || 48;
        const words = h('textarea.dk-words', { rows: 3, value: el.tx || '', placeholder: 'Type the words', on: { input: () => set('tx', words.value) } });
        return h('div', null,
            sec('Words', words, h('p.dk-hint', { text: 'Or double-click the words on the slide.' })),
            sec('Letters',
                fontSelect(el.f, (f) => set('f', f)),
                h('div.dk-line', null,
                    number(fs, (v) => set('fs', clamp(v, 4, 1200)), { label: 'Size' }),
                    select([[300, 'Light'], [400, 'Regular'], [500, 'Medium'], [600, 'Semi-bold'], [700, 'Bold'], [800, 'Extra bold'], [900, 'Black']], el.fw || 400, (v) => set('fw', Number(v))),
                    colour(el.c || '#0f1024', (c) => set('c', c))),
                h('div.dk-line', null,
                    toggle('bold', 'Bold', (el.fw || 400) >= 700, (on) => set('fw', on ? 700 : 400)),
                    toggle('italic', 'Italic', el.it, (on) => set('it', on ? 1 : undefined)),
                    toggle('underline', 'Underline', el.u, (on) => set('u', on ? 1 : undefined)),
                    toggle('strikethrough', 'Strike through', el.s, (on) => set('s', on ? 1 : undefined)),
                    h('span.sp'),
                    seg([['l', 'Left', 'text-align-start'], ['c', 'Middle', 'text-align-center'], ['r', 'Right', 'text-align-end']], el.al || 'l', (v) => set('al', v), 'Line up')),
                h('div.dk-line', null,
                    seg([['', 'No list', 'minus'], ['b', 'Bullets', 'list'], ['n', 'Numbers', 'list-ordered']], el.list || '', (v) => set('list', v || undefined), 'List'),
                    h('span.sp'),
                    seg([['t', 'Top', 'align-start-horizontal'], ['m', 'Middle', 'align-center-horizontal'], ['b', 'Bottom', 'align-end-horizontal']], el.va || 't', (v) => set('va', v), 'Up and down')),
                row('Capitals', select([['', 'As typed'], ['u', 'ALL CAPITALS'], ['l', 'all small']], el.cs || '', (v) => set('cs', v || undefined))),
                range('Size', fs, R(8 * u()), R(320 * u()), 1, (v) => set('fs', v), px),
                range('Line height', el.lh || 1.22, 0.7, 2.6, 0.02, (v) => set('lh', v), (v) => v.toFixed(2)),
                range('Letter spacing', el.ls || 0, -10, 60, 0.5, (v) => set('ls', v || undefined), px)),
            sec('Colour',
                check('Two-colour fade', !!el.c2, (on) => { set('c2', on ? (el.c2 || '#ff5c4d') : undefined); E.emit('select'); }),
                el.c2 ? row('Fades to', colour(el.c2, (c) => set('c2', c))) : null,
                el.c2 ? range('Direction', el.gang === undefined ? 90 : el.gang, 0, 360, 5, (v) => set('gang', v), (v) => v + '°') : null,
                row('Outline', colour(el.st || null, (c) => set('st', c || undefined), true)),
                el.st ? range('Outline width', el.sw || 2, 0, R(24 * u()) || 24, 0.5, (v) => set('sw', v), px) : null),
            sec('Box',
                row('Fill behind', colour(el.bg || null, (c) => set('bg', c || undefined), true)),
                range('Space inside', el.pad === undefined ? (el.bg ? R(fs * 0.35) : 0) : el.pad, 0, R(120 * u()) || 120, 1, (v) => set('pad', v), px),
                range('Round corners', el.rad || 0, 0, R(200 * u()) || 200, 1, (v) => set('rad', v || undefined), px),
                check('Make the words smaller to fit the box', el.fit === 'shrink', (on) => { E.set('fit', on ? 'shrink' : undefined); E.set('ah', on ? 0 : undefined); })));
    }
    function toggle(icon, label, on, onChange) {
        const b = h('button.dk-t' + (on ? '.is-on' : ''), {
            type: 'button', title: label, 'aria-label': label, 'aria-pressed': String(!!on),
            on: { click: () => { const now = !b.classList.contains('is-on'); b.classList.toggle('is-on', now); b.setAttribute('aria-pressed', String(now)); onChange(now); } },
        }, ic(icon));
        return b;
    }

    function picturePanel(el) {
        const filters = h('div.dk-filters');
        Object.keys(D.FILTERS).forEach((k) => {
            const b = h('button' + ((el.flt || 'none') === k ? '.is-on' : ''), {
                type: 'button', title: D.FILTERS[k][0],
                on: { click: () => { set('flt', k === 'none' ? undefined : k); filters.querySelectorAll('button').forEach((x) => x.classList.toggle('is-on', x === b)); } },
            }, filterThumb(el, k), h('span', { text: D.FILTERS[k][0] }));
            filters.append(b);
        });
        return h('div', null,
            sec(el.gif ? 'GIF' : 'Picture',
                el.src ? null : h('p.dk-hint', { text: 'This is a place for a picture. Choose one from your computer.' }),
                h('div.dk-two', null,
                    btn('upload', el.src ? 'Replace it' : 'Choose a picture', () => E.emit('pick-picture', { el }), 'is-main'),
                    E.cfg.brand && E.cfg.brand.logo ? btn('badge-check', 'Your logo', () => E.fillPicture(el, { src: E.cfg.brand.logo }), null, 'Put your logo here') : null),
                row('Fit', seg([['cover', 'Fill the box'], ['contain', 'Whole picture'], ['fill', 'Stretch']], el.fit || 'cover', (v) => set('fit', v))),
                row('Shape', select([['', 'Rectangle']].concat(Object.keys(D.SHAPES).filter((k) => k !== 'rect' && !D.SHAPES[k].hidden).map((k) => [k, D.SHAPES[k].label])), el.mask || '', (v) => set('mask', v || undefined))),
                range('Round corners', el.rad || 0, 0, R(Math.min(el.w, el.h) / 2), 1, (v) => set('rad', v || undefined), px),
                row('Border', colour(el.bc || null, (c) => set('bc', c || undefined), true)),
                el.bc ? range('Border width', el.bw || R(6 * u()), 0, R(40 * u()) || 40, 1, (v) => set('bw', v), px) : null),
            sec('Filter', filters));
    }
    function filterThumb(el, k) {
        const c = h('canvas', { width: 64, height: 40 });
        const pic = el.src ? D.picture(el.src, 0) : null;
        const g = c.getContext('2d');
        if (pic) {
            if (D.FILTERS[k][1]) g.filter = D.FILTERS[k][1];
            D.drawFit(g, pic.el, pic.w, pic.h, 0, 0, 64, 40, 'cover');
        } else {
            g.fillStyle = '#2a2e57';
            g.fillRect(0, 0, 64, 40);
        }
        return c;
    }

    function shapePanel(el) {
        return h('div', null,
            sec('Shape',
                h('button.dk-btn.is-wide', { type: 'button', on: { click: (e) => E.panels.shapes(e.currentTarget, (key) => { set('sh', key); E.emit('select'); }) } }, shapeThumb(el.sh || 'rect', 28, null, el), h('span', { text: ((D.SHAPES[el.sh] || D.SHAPES.rect).label) + ' · change it' })),
                row('Fill', colour(el.c === 'none' ? null : el.c || '#6e5bff', (c) => set('c', c || 'none'), true)),
                check('Two-colour fade', !!el.c2, (on) => { set('c2', on ? (el.c2 || '#ff5c4d') : undefined); E.emit('select'); }),
                el.c2 ? row('Fades to', colour(el.c2, (c) => set('c2', c))) : null,
                el.c2 ? range('Direction', el.gang === undefined ? 135 : el.gang, 0, 360, 5, (v) => set('gang', v), (v) => v + '°') : null,
                (el.sh || 'rect') === 'rect' ? range('Round corners', el.rad || 0, 0, R(Math.min(el.w, el.h) / 2), 1, (v) => set('rad', v || undefined), px) : null),
            sec('Outline',
                row('Colour', colour(el.st || null, (c) => set('st', c || undefined), true)),
                range('Width', el.sw || 0, 0, R(60 * u()) || 60, 1, (v) => set('sw', v || undefined), px),
                row('Style', seg([['', 'Solid'], ['dash', 'Dashes'], ['dot', 'Dots']], el.dash || '', (v) => set('dash', v || undefined)))));
    }
    function shapeThumb(key, size, col, el) {
        const c = h('canvas.dk-shape', { width: size * 2, height: size * 2, style: { width: size + 'px', height: size + 'px' } });
        const g = c.getContext('2d');
        g.scale(2, 2);
        g.translate(size * 0.1, size * 0.1);
        D.shapePath(g, key, size * 0.8, size * 0.8, { rad: size * 0.1, pts: el && el.pts });
        g.fillStyle = col || '#8b78ff';
        g.fill((D.SHAPES[key] || {}).eo ? 'evenodd' : 'nonzero');
        return c;
    }
    E.dom.shapeThumb = shapeThumb;

    const ENDS = [['none', 'None'], ['arrow', 'Arrow'], ['tri', 'Triangle'], ['dot', 'Dot'], ['bar', 'Bar']];
    function linePanel(el) {
        return sec('Line',
            row('Colour', colour(el.c || '#0f1024', (c) => set('c', c))),
            range('Width', el.sw || 6, 1, R(60 * u()) || 60, 1, (v) => set('sw', v), px),
            row('Style', seg([['', 'Solid'], ['dash', 'Dashes'], ['dot', 'Dots']], el.dash || '', (v) => set('dash', v || undefined))),
            row('Start', select(ENDS, el.a1 || 'none', (v) => set('a1', v === 'none' ? undefined : v))),
            row('End', select(ENDS, el.a2 || 'none', (v) => set('a2', v === 'none' ? undefined : v))),
            h('p.dk-hint', { text: 'Turn it with the round handle to point it anywhere.' }));
    }

    function emojiPanel(el) {
        return sec('Emoji',
            h('div.dk-bigemoji', { text: el.ch || '🙂' }),
            btn('smile', 'Change the emoji', (e) => {
                const anchor = e.currentTarget;
                if (window.Meet && Meet.emoji) Meet.emoji.open(anchor, (ch) => { set('ch', ch); E.emit('select'); }, { keepOpen: false, title: 'Change the emoji' });
            }, 'is-wide'));
    }
    function iconPanel(el) {
        return sec('Icon',
            h('div.dk-bigicon', { style: { color: el.c || '#ffffff' } }, el.svg ? iconSvg(el.svg, 'dk-bigsvg') : null),
            btn('star', 'Change the icon', () => E.panels.icons((name, svg) => { E.set('name', name); E.set('svg', svg); E.emit('select'); }), 'is-wide'),
            row('Colour', colour(el.c || '#0f1024', (c) => set('c', c))),
            range('Line width', el.sw || 2, 0.5, 4, 0.25, (v) => set('sw', v), (v) => v.toFixed(2)));
    }

    function tablePanel(el) {
        const rows = (Array.isArray(el.rows) ? el.rows : [['', '']]).map((r) => (Array.isArray(r) ? r.slice() : []));
        const nc = Math.max(1, ...rows.map((r) => r.length));
        rows.forEach((r) => { while (r.length < nc) r.push(''); });
        const put = (list) => { E.set('rows', list); E.emit('select'); };
        const grid = h('div.dk-grid', { style: { gridTemplateColumns: 'repeat(' + nc + ', minmax(0, 1fr))' } });
        rows.forEach((r, ri) => r.forEach((v, ci) => {
            const input = h('input', { value: v, 'aria-label': 'Row ' + (ri + 1) + ', column ' + (ci + 1), on: { input: () => { const list = (E.one().rows || rows).map((x) => x.slice()); list[ri][ci] = input.value; E.set('rows', list); } } });
            grid.append(input);
        }));
        return h('div', null,
            sec('Table', grid,
                h('div.dk-two', null,
                    btn('plus', 'Row', () => rows.length < 20 && put(rows.concat([new Array(nc).fill('')])), 'is-small'),
                    btn('plus', 'Column', () => nc < 10 && put(rows.map((r) => r.concat(['']))), 'is-small')),
                h('div.dk-two', null,
                    btn('minus', 'Row', () => rows.length > 1 && put(rows.slice(0, -1)), 'is-small'),
                    btn('minus', 'Column', () => nc > 1 && put(rows.map((r) => r.slice(0, -1))), 'is-small'))),
            sec('Look',
                check('The first row is a header', !!el.hdr, (on) => set('hdr', on ? 1 : undefined)),
                fontSelect(el.f, (f) => set('f', f)),
                range('Letter size', el.fs || R(30 * u()), R(10 * u()) || 10, R(90 * u()) || 90, 1, (v) => set('fs', v), px),
                row('Words', colour(el.c || '#0f1024', (c) => set('c', c))),
                row('Header fill', colour(el.hc || '#6e5bff', (c) => set('hc', c))),
                row('Header words', colour(el.hcc || '#ffffff', (c) => set('hcc', c))),
                row('Every other row', colour(el.zc || null, (c) => set('zc', c || undefined), true)),
                row('Lines', colour(el.bc || null, (c) => set('bc', c || undefined), true)),
                row('Line up', seg([['l', 'Left', 'text-align-start'], ['c', 'Middle', 'text-align-center'], ['r', 'Right', 'text-align-end']], el.al || 'l', (v) => set('al', v)))));
    }

    const PAL = ['#6e5bff', '#ff5c4d', '#22c55e', '#f59e0b', '#06b6d4', '#ec4899', '#8b5cf6', '#14b8a6'];
    function chartPanel(el) {
        const data = (Array.isArray(el.data) ? el.data : []).map((d) => ({ l: String(d.l || ''), v: Number(d.v) || 0 }));
        const put = (list, redraw) => { E.set('data', list); if (redraw) E.emit('select'); };
        const list = h('div.dk-data');
        data.forEach((d, i) => {
            const label = h('input', { value: d.l, 'aria-label': 'Name ' + (i + 1), on: { input: () => { const now = (E.one().data || data).map((x) => Object.assign({}, x)); now[i].l = label.value; put(now); } } });
            const value = h('input', { type: 'number', value: d.v, 'aria-label': 'Number ' + (i + 1), on: { input: () => { const now = (E.one().data || data).map((x) => Object.assign({}, x)); now[i].v = Number(value.value) || 0; put(now); } } });
            list.append(h('div.dk-datarow', null, label, value, tool('x', '', () => data.length > 1 && put(data.filter((x, j) => j !== i), true), 'Take it out')));
        });
        const pal = Array.isArray(el.pal) && el.pal.length ? el.pal.slice() : PAL.slice();
        const pals = h('div.dk-line');
        const colours = el.kind === 'line' || el.kind === 'area' ? 1 : Math.min(8, Math.max(1, data.length));
        while (pal.length < colours) pal.push(PAL[pal.length % PAL.length]);
        pal.slice(0, colours).forEach((c, i) => {
            pals.append(colour(c, (v) => { const now = (E.one().pal || pal).slice(); now[i] = v; E.set('pal', now); }));
        });
        return h('div', null,
            sec('Chart',
                seg(Object.keys(D.CHARTS).map((k) => [k, D.CHARTS[k]]), el.kind || 'col', (v) => { set('kind', v); E.emit('select'); }, 'Kind'),
                list,
                data.length < 24 ? btn('plus', 'Add a bar', () => put(data.concat([{ l: 'New', v: 10 }]), true), 'is-small') : null),
            sec('Look',
                h('p.dk-hint', { text: 'Colours' }), pals,
                check('Show the numbers', el.val !== 0, (on) => set('val', on ? 1 : 0)),
                check('Lines behind', !!el.grid, (on) => set('grid', on ? 1 : undefined)),
                fontSelect(el.f, (f) => set('f', f)),
                range('Letter size', el.fs || R(26 * u()), R(10 * u()) || 10, R(70 * u()) || 70, 1, (v) => set('fs', v), px),
                row('Words', colour(el.c || '#0f1024', (c) => set('c', c)))));
    }

    function positionPanel(el) {
        const field = (key, label, min) => {
            const input = number(E.get(el, key) || 0, (v) => {
                if (el.lock) return;
                const val = min !== undefined ? Math.max(min, v) : v;
                E.set(key, key === 'r' ? ((val % 360) + 360) % 360 : val);
                if (key === 'w' && el.t === 'text') E.panels.syncPosition();
            }, { label });
            pos[key] = input;
            return h('label.dk-pos', null, h('span', { text: label }), input);
        };
        return sec('Place and size',
            h('div.dk-posgrid', null, field('x', 'X'), field('y', 'Y'), field('w', 'W', 4), field('h', 'H', 4), field('r', 'Turn')),
            range('Opacity', el.o === undefined ? 1 : el.o, 0, 1, 0.01, (v) => set('o', v >= 1 ? undefined : v), pct),
            h('div.dk-line', null,
                toggle('flip-horizontal-2', 'Mirror left to right', el.fh, (on) => set('fh', on ? 1 : undefined)),
                toggle('flip-vertical-2', 'Flip upside down', el.fv, (on) => set('fv', on ? 1 : undefined)),
                h('span.sp'),
                tool('align-center-vertical', '', () => E.align('c'), 'Middle of the slide, across'),
                tool('align-center-horizontal', '', () => E.align('m'), 'Middle of the slide, up and down')));
    }

    function effectsPanel(el) {
        const fx = el.fx || {};
        const k = u();
        return sec('Effects',
            check('Shadow', !!(fx.sh && fx.sh.c), (on) => { E.set('fx.sh', on ? { c: 'rgba(0,0,0,0.35)', b: R(30 * k), x: 0, y: R(14 * k) } : undefined); E.set('fx.gl', undefined); E.emit('select'); }),
            fx.sh && fx.sh.c ? h('div.dk-sub', null,
                row('Colour', colour(toHex(fx.sh.c) || '#000000', (c) => set('fx.sh.c', D.hexA(c, 0.45)))),
                range('Softness', fx.sh.b || 20, 0, R(120 * k) || 120, 1, (v) => set('fx.sh.b', v), px),
                range('Down', fx.sh.y === undefined ? 10 : fx.sh.y, R(-80 * k), R(80 * k) || 80, 1, (v) => set('fx.sh.y', v), px),
                range('Across', fx.sh.x || 0, R(-80 * k), R(80 * k) || 80, 1, (v) => set('fx.sh.x', v), px)) : null,
            check('Glow', !!(fx.gl && fx.gl.c), (on) => { E.set('fx.gl', on ? { c: '#8b78ff', b: R(40 * k) } : undefined); E.set('fx.sh', undefined); E.emit('select'); }),
            fx.gl && fx.gl.c ? h('div.dk-sub', null,
                row('Colour', colour(toHex(fx.gl.c) || '#8b78ff', (c) => set('fx.gl.c', c))),
                range('Size', fx.gl.b || 30, 2, R(160 * k) || 160, 1, (v) => set('fx.gl.b', v), px)) : null,
            range('Blur', fx.bl || 0, 0, R(40 * k) || 40, 0.5, (v) => set('fx.bl', v || undefined), px));
    }

    function motionPanel(el) {
        const an = el.an || {}, lp = el.lp || {};
        const enter = Object.keys(D.ENTER).filter((key) => key !== 'type' || el.t === 'text').map((key) => [key, D.ENTER[key]]);
        return sec('Animation',
            row('Comes in', select(enter, an.t || 'none', (v) => { E.set('an', v === 'none' ? undefined : Object.assign({ d: 0.7, dl: 0 }, el.an || {}, { t: v })); E.emit('select'); E.emit('preview', { id: el.id }); })),
            an.t && an.t !== 'none' ? h('div.dk-sub', null,
                range('How long', an.d || 0.7, 0.1, 4, 0.1, (v) => set('an.d', v), sec1),
                range('Wait first', an.dl || 0, 0, 10, 0.1, (v) => set('an.dl', v), sec1),
                btn('play', 'Play it', () => E.emit('preview', { id: el.id }), 'is-small')) : null,
            row('While it shows', select(Object.keys(D.LOOPS).map((key) => [key, D.LOOPS[key]]), lp.t || 'none', (v) => { E.set('lp', v === 'none' ? undefined : { t: v, s: lp.s || 1 }); E.emit('select'); })),
            lp.t && lp.t !== 'none' ? range('Speed', lp.s || 1, 0.2, 4, 0.1, (v) => set('lp.s', v), (v) => v.toFixed(1) + '×') : null);
    }

    function arrangePanel() {
        return sec('Order',
            h('div.dk-line', null,
                btn('bring-to-front', 'Front', () => E.order('front'), 'is-small', 'In front of everything (Ctrl+Shift+])'),
                btn('arrow-up', '', () => E.order('up'), 'is-small', 'One step forward (Ctrl+])'),
                btn('arrow-down', '', () => E.order('down'), 'is-small', 'One step back (Ctrl+[)'),
                btn('send-to-back', 'Back', () => E.order('back'), 'is-small', 'Behind everything (Ctrl+Shift+[)')));
    }

    // ------------------------------------------------------------------
    // The "Slide" tab
    // ------------------------------------------------------------------

    /** A small picture of a background: the middle of the slide-sized drawing at its true proportions, in a 16:10 swatch. */
    function bgThumb(bg, w) {
        const W = E.deck.w, H = E.deck.h;
        const cw = (w || 64) * 2, ch = R(cw * 10 / 16);
        const c = h('canvas', { width: cw, height: ch });
        const g = c.getContext('2d');
        const k = Math.max(cw / W, ch / H);
        g.translate((cw - W * k) / 2, (ch - H * k) / 2);
        g.scale(k, k);
        try {
            D.drawBackground(g, bg, W, H, { time: 2 });
        } catch (e) {
            // a background that could not be drawn yet (its picture is loading)
        }
        return c;
    }

    const BG_KINDS = [['color', 'Colour'], ['grad', 'Fade'], ['img', 'Picture'], ['pat', 'Pattern'], ['anim', 'Moving']];

    E.panels.slide = function (box) {
        box.textContent = '';
        const slide = E.slide();
        const bg = slide.bg || { t: 'color', c: '#ffffff' };
        const kind = bg.t || 'color';
        const put = (next, all) => {
            E.setBg(next, all);
            E.panels.slide(box);
        };
        const tweak = (key, value) => {
            E.edit((d, s) => {
                s.bg = Object.assign({}, s.bg || bg);
                if (value === undefined || value === null) delete s.bg[key];
                else s.bg[key] = value;
            }, 'bg:' + key, {});
        };
        const swatches = (list) => {
            const wrap = h('div.dk-swatches');
            list.forEach((b) => wrap.append(h('button', { type: 'button', title: 'Use this background', on: { click: () => put(Object.assign({}, b, kind === b.t ? keepExtras(bg) : {})) } }, bgThumb(b, 52))));
            return wrap;
        };
        const tabs = seg(BG_KINDS, kind, (v) => {
            if (v === kind) return;
            const base = L.baseColour(bg);
            const startWith = {
                color: { t: 'color', c: /^#/.test(base) ? base : '#ffffff' },
                grad: L.BACKGROUNDS.gradients[0],
                img: { t: 'img', c: '#0f1024', fit: 'cover', dim: 0 },
                pat: L.BACKGROUNDS.patterns[0],
                anim: L.BACKGROUNDS.animated[0],
            }[v];
            put(JSON.parse(JSON.stringify(startWith)));
            if (v === 'img') E.emit('pick-background');
        }, 'Background');

        const parts = [];
        if (kind === 'color') {
            parts.push(row('Colour', colour(bg.c || '#ffffff', (c) => tweak('c', c))), swatches(L.BACKGROUNDS.colors.concat(L.BACKGROUNDS.brand.filter((b) => b.t === 'color'))));
        } else if (kind === 'grad') {
            parts.push(
                row('From', colour(bg.c || '#6e5bff', (c) => tweak('c', c))),
                row('To', colour(bg.c2 || '#ff5c4d', (c) => tweak('c2', c))),
                row('Third colour', colour(bg.c3 || null, (c) => tweak('c3', c || undefined), true)),
                range('Direction', bg.ang === undefined ? 135 : bg.ang, 0, 360, 5, (v) => tweak('ang', v), (v) => v + '°'),
                check('Round, from the middle', !!bg.rad, (on) => tweak('rad', on ? 1 : undefined)),
                swatches(L.BACKGROUNDS.gradients.concat(L.BACKGROUNDS.brand.filter((b) => b.t === 'grad'))));
        } else if (kind === 'img') {
            parts.push(
                btn('upload', bg.src ? 'Replace the picture' : 'Choose a picture', () => E.emit('pick-background'), 'is-wide is-main'),
                row('Fit', seg([['cover', 'Fill the slide'], ['contain', 'Whole picture']], bg.fit || 'cover', (v) => tweak('fit', v))),
                range('Darker', bg.dim || 0, 0, 0.85, 0.01, (v) => tweak('dim', v || undefined), pct),
                range('Blur', bg.blur || 0, 0, 40, 0.5, (v) => tweak('blur', v || undefined), px),
                row('Colour around it', colour(bg.c || '#0f1024', (c) => tweak('c', c))));
        } else if (kind === 'pat') {
            parts.push(
                row('Background', colour(bg.c || '#ffffff', (c) => tweak('c', c))),
                row('Pattern', colour(bg.pc || '#e5e7f2', (c) => tweak('pc', c))),
                range('Size', bg.sc || 1, 0.3, 4, 0.05, (v) => tweak('sc', v), (v) => v.toFixed(2) + '×'),
                swatches(L.BACKGROUNDS.patterns));
        } else if (kind === 'anim') {
            parts.push(
                row('Kind', select(Object.keys(D.ANIMATED).map((k) => [k, D.ANIMATED[k]]), bg.a || 'aurora', (v) => tweak('a', v))),
                row('Background', colour(bg.c || '#0b0d22', (c) => tweak('c', c))),
                row('Colour 1', colour(bg.c2 || '#6e5bff', (c) => tweak('c2', c))),
                row('Colour 2', colour(bg.c3 || '#ff5c4d', (c) => tweak('c3', c))),
                swatches(L.BACKGROUNDS.animated),
                h('p.dk-hint', { text: 'A moving background moves in meetings, webinars and videos too.' }));
        }
        const tr = slide.tr || { t: 'none', d: 0.7 };
        box.append(
            sec('Background', tabs, ...parts,
                range('Dark edges', bg.vig || 0, 0, 1, 0.02, (v) => tweak('vig', v || undefined), pct),
                range('Film grain', bg.grain || 0, 0, 1, 0.02, (v) => tweak('grain', v || undefined), pct),
                btn('copy', 'Use on every slide', () => { E.setBg(E.slide().bg, true); E.emit('status', { ok: 'Every slide has this background now.' }); }, 'is-wide')),
            sec('How it comes in',
                row('Transition', select(Object.keys(D.TRANSITIONS).map((k) => [k, D.TRANSITIONS[k]]), tr.t || 'none', (v) => { E.setTransition(v === 'none' ? null : { t: v, d: tr.d || 0.7 }); E.panels.slide(box); if (v !== 'none') E.emit('preview-transition'); })),
                tr.t && tr.t !== 'none' ? range('How long', tr.d || 0.7, 0.1, 3, 0.05, (v) => E.setTransition({ t: tr.t, d: v }), sec1) : null,
                h('div.dk-two', null,
                    btn('play', 'Play it', () => E.emit('preview-transition'), 'is-small', 'See this slide come in'),
                    btn('copy', 'Every slide', () => { E.setTransition(E.slide().tr || null, true); E.emit('status', { ok: 'Every slide comes in like this now.' }); }, 'is-small', 'Use this transition on every slide'))),
            sec('This slide',
                h('div.dk-two', null,
                    btn('layout-template', 'Change its layout', () => E.panels.library('layouts', true), 'is-small'),
                    btn('copy-plus', 'Copy the slide', () => E.dupSlide(), 'is-small'))));
    };
    function keepExtras(bg) {
        const out = {};
        ['vig', 'grain'].forEach((k) => { if (bg[k]) out[k] = bg[k]; });
        return out;
    }

    // ------------------------------------------------------------------
    // The "Layers" tab
    // ------------------------------------------------------------------

    E.panels.layers = function (box) {
        box.textContent = '';
        const els = E.els().slice().reverse();
        if (!els.length) {
            box.append(h('div.dk-empty', null, ic('layers', 'is-big'), h('p', { text: 'Nothing on this slide yet.' })));
            return;
        }
        const list = h('ol.dk-layers', { 'aria-label': 'On this slide, top first' });
        els.forEach((el, n) => {
            const on = E.sel.indexOf(el.id) >= 0;
            const item = h('li' + (on ? '.is-on' : '') + (el.hide ? '.is-hidden' : ''), {
                draggable: 'true', 'data-id': el.id,
                on: {
                    click: (e) => { if (e.target.closest('button')) return; E.select([el.id], e.shiftKey || e.ctrlKey || e.metaKey); },
                    dragstart: (e) => { e.dataTransfer.setData('text/x-deck-layer', el.id); e.dataTransfer.effectAllowed = 'move'; },
                    dragover: (e) => { if (e.dataTransfer.types.indexOf('text/x-deck-layer') >= 0) { e.preventDefault(); item.classList.add('is-drop'); } },
                    dragleave: () => item.classList.remove('is-drop'),
                    drop: (e) => {
                        e.preventDefault();
                        item.classList.remove('is-drop');
                        const id = e.dataTransfer.getData('text/x-deck-layer');
                        if (!id || id === el.id) return;
                        E.edit((d, s) => {
                            const from = s.els.findIndex((x) => x.id === id);
                            const [moved] = s.els.splice(from, 1);
                            const to = s.els.findIndex((x) => x.id === el.id);
                            s.els.splice(to + 1, 0, moved);
                        });
                    },
                },
            },
            ic('grip-vertical', 'dk-grip'),
            ic(E.typeIcon(el)),
            h('span.dk-lname', { text: E.labelOf(el) }),
            tool(el.hide ? 'eye-off' : 'eye', '', () => E.set('hide', el.hide ? undefined : 1, [el]), el.hide ? 'Show it' : 'Hide it while presenting'),
            tool(el.lock ? 'lock' : 'lock-open', '', () => E.set('lock', el.lock ? undefined : 1, [el]), el.lock ? 'Unlock' : 'Lock'));
            item.title = (n === 0 ? 'On top · ' : '') + 'Drag to change the order';
            list.append(item);
        });
        box.append(list, h('p.dk-hint', { text: 'Top of the list is in front. Drag a row to move it forward or back.' }));
    };

    // ------------------------------------------------------------------
    // Windows and popovers
    // ------------------------------------------------------------------

    let openDialog = null;
    /** A window over the page; answers {close, body}. */
    E.panels.dialog = function (title, body, opts) {
        const o = opts || {};
        if (openDialog) openDialog.close();
        const back = h('div.dk-dlgback', { on: { mousedown: (e) => { if (e.target === back) close(); } } });
        const win = h('div.dk-dlg' + (o.wide ? '.is-wide' : ''), { role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
            h('header', null, h('h2', { text: title }), o.head || null, h('span.sp'), tool('x', '', () => close(), 'Close (Esc)')),
            h('div.dk-dlgbody', null, body));
        back.append(win);
        document.body.append(back);
        const keys = (e) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                close();
            }
        };
        document.addEventListener('keydown', keys, true);
        const before = document.activeElement;
        function close() {
            back.remove();
            document.removeEventListener('keydown', keys, true);
            if (openDialog === api) openDialog = null;
            if (o.onClose) o.onClose();
            if (before && before.focus) before.focus();
        }
        const api = { close, win, body };
        openDialog = api;
        setTimeout(() => { const f = win.querySelector('input, button:not([aria-label="Close (Esc)"])'); if (f) f.focus(); }, 30);
        return api;
    };
    E.panels.isOpen = () => !!openDialog || !!openPop;

    /**
     * A menu or a picker (the slide's menu, Add words, Shapes…): never a box hanging off its button, but a window
     * of its choices in the middle over the dimmed editor, a sheet from the bottom on a phone. Esc, its X or a
     * click beside it closes it.
     */
    let openPop = null;
    E.panels.popover = function (anchor, body, title) {
        if (openPop) openPop.close();
        const back = h('div.dk-popback');
        const pop = h('div.dk-pop', { role: 'dialog', 'aria-modal': 'true', 'aria-label': title || 'Choose' },
            h('header.dk-pophead', null, h('h2', { text: title || 'Choose' }), tool('x', '', () => close(), 'Close (Esc)')),
            h('div.dk-popbody', null, body));
        document.body.append(back, pop);
        const before = document.activeElement;
        const away = (e) => { if (!pop.contains(e.target)) close(); };
        const keys = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
        setTimeout(() => document.addEventListener('mousedown', away), 0);
        document.addEventListener('keydown', keys, true);
        setTimeout(() => { const first = pop.querySelector('.dk-popbody button:not(:disabled), .dk-popbody input'); if (first && openPop === api) first.focus({ preventScroll: true }); }, 0);
        function close() {
            pop.remove();
            back.remove();
            document.removeEventListener('mousedown', away);
            document.removeEventListener('keydown', keys, true);
            if (openPop === api) openPop = null;
            if (before && before.isConnected && before.focus && before !== document.body) before.focus({ preventScroll: true });
        }
        const api = { close, pop };
        openPop = api;
        return api;
    };

    E.panels.shapes = function (anchor, onPick) {
        const grid = h('div.dk-shapes');
        let pop = null;
        Object.keys(D.SHAPES).filter((key) => !D.SHAPES[key].hidden).forEach((key) => grid.append(h('button', { type: 'button', title: D.SHAPES[key].label, 'aria-label': D.SHAPES[key].label, on: { click: () => { pop.close(); onPick(key); } } }, shapeThumb(key, 34))));
        pop = E.panels.popover(anchor, grid, 'Shapes');
    };

    // ---------- the ready-made slides ----------

    let lists = null;
    const libraryLists = () => lists || (lists = { layouts: L.layouts(E.deck.w, E.deck.h), templates: L.templates(E.deck.w, E.deck.h) });

    E.panels.library = function (kind, replace) {
        const all = libraryLists();
        let tab = kind === 'templates' ? 'templates' : 'layouts', cat = '', q = '', swap = !!replace;
        const shape = E.deck.w / E.deck.h;
        // the cards take the deck's shape (a very wide or very tall one shows whole inside a framed card)
        const grid = h('div.dk-lib' + (shape < 0.8 ? '.is-tall' : shape <= 1.25 ? '.is-even' : ''));
        grid.style.setProperty('--dk-ar', String(Math.max(9 / 16, Math.min(21 / 9, shape))));
        grid.style.setProperty('--dk-pic', String(shape));
        const count = h('span.dk-count');
        const cats = h('div.dk-chips');
        const search = h('input.dk-in', { type: 'search', placeholder: 'Find: title, quote, team, chart…', on: { input: () => { q = search.value.trim().toLowerCase(); fill(); } } });
        const swapBox = check('Change this slide (instead of adding a new one)', swap, (on) => { swap = on; });
        const tabs = seg([['layouts', 'Layouts · in this slide’s colours'], ['templates', 'Templates · with their own look']], tab, (v) => { tab = v; cat = ''; drawCats(); fill(); }, 'Kind');
        const io = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => entries.forEach((en) => {
            if (en.isIntersecting && en.target.dkDraw) {
                en.target.dkDraw();
                en.target.dkDraw = null;
                io.unobserve(en.target);
            }
        }), { root: null, rootMargin: '200px' }) : null;
        function drawCats() {
            cats.textContent = '';
            [['', 'All']].concat(L.CATEGORIES.filter((c) => all[tab].some((x) => x.cat === c)).map((c) => [c, c])).forEach(([v, label]) => {
                cats.append(h('button' + (cat === v ? '.is-on' : ''), { type: 'button', on: { click: () => { cat = v; drawCats(); fill(); } } }, label));
            });
        }
        const look = L.styleOf(E.slide(), E.deck.w, E.deck.h);
        const bg = E.slide().bg;
        function fill() {
            grid.textContent = '';
            const items = all[tab].filter((x) => (!cat || x.cat === cat) && (!q || (x.name + ' ' + x.cat).toLowerCase().indexOf(q) >= 0));
            count.textContent = items.length + (items.length === 1 ? ' slide' : ' slides');
            // drawn at about twice the card's size on screen, in the deck's own shape
            const k = 440 / Math.max(E.deck.w, E.deck.h);
            items.forEach((item) => {
                const c = h('canvas', { width: Math.max(2, R(E.deck.w * k)), height: Math.max(2, R(E.deck.h * k)) });
                const card = h('button.dk-libcard', { type: 'button', title: item.name, on: { click: () => { dlg.close(); if (tab === 'layouts') E.useLayout(item, swap); else E.useTemplate(item, swap); } } },
                    h('span.dk-libpic', null, c), h('span.dk-libname', { text: item.name }));
                c.dkDraw = () => {
                    const slide = tab === 'layouts' ? { bg, els: item.make(look) } : item.make();
                    const deck = { w: E.deck.w, h: E.deck.h, doc: { slides: [slide] } };
                    c.dkPaint = () => {
                        const g = c.getContext('2d');
                        g.clearRect(0, 0, c.width, c.height);
                        D.drawSlide(g, deck, 0, [0, 0, c.width, c.height], { time: 1, edit: true });
                    };
                    c.dkPaint();
                };
                if (io) io.observe(c);
                else c.dkDraw();
                grid.append(card);
            });
        }
        // a font or a picture arrived: the drawn cards again
        let again = 0;
        const redraw = () => {
            if (again) return;
            again = requestAnimationFrame(() => {
                again = 0;
                grid.querySelectorAll('canvas').forEach((c) => c.dkPaint && c.dkPaint());
            });
        };
        D.onChange(redraw);
        const dlg = E.panels.dialog('Ready-made slides', h('div', null,
            h('div.dk-libtop', null, tabs, search),
            h('div.dk-libbar', null, cats, h('span.sp'), count),
            swapBox, grid), { wide: true, onClose: () => { D.offChange(redraw); if (io) io.disconnect(); } });
        drawCats();
        fill();
    };

    // ---------- icons ----------

    let iconList = null, iconLoad = null;
    function loadIcons() {
        if (iconList) return Promise.resolve(iconList);
        if (!iconLoad) {
            iconLoad = fetch(E.cfg.routes.icons, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then((r) => (r.ok ? r.json() : Promise.reject(new Error('The icons did not load.'))))
                .then((j) => (iconList = j.data || {}))
                .catch((e) => { iconLoad = null; throw e; });
        }
        return iconLoad;
    }
    const ICON_PICKS = ['heart', 'star', 'check', 'circle-check', 'rocket', 'lightbulb', 'target', 'trophy', 'users', 'user', 'phone', 'mail', 'map-pin', 'calendar', 'clock', 'shopping-cart',
        'gift', 'credit-card', 'wallet', 'chart-line', 'trending-up', 'shield-check', 'thumbs-up', 'sparkles', 'zap', 'flame', 'globe', 'house', 'camera', 'video', 'mic', 'music',
        'book-open', 'graduation-cap', 'briefcase', 'handshake', 'megaphone', 'message-circle', 'bell', 'leaf', 'sun', 'moon', 'coffee', 'utensils', 'car', 'plane', 'arrow-right', 'party-popper'];

    E.panels.icons = function (onPick) {
        const grid = h('div.dk-icons');
        const note = h('p.dk-hint', { text: 'Loading the icons…' });
        const search = h('input.dk-in', { type: 'search', placeholder: 'Find an icon: heart, phone, money…', on: { input: () => fill() } });
        const dlg = E.panels.dialog('Icons', h('div', null, search, note, grid), { wide: true });
        function fill() {
            if (!iconList) return;
            const q = search.value.trim().toLowerCase().replace(/\s+/g, '-');
            const names = Object.keys(iconList);
            const found = q ? names.filter((n) => n.indexOf(q) >= 0) : ICON_PICKS.filter((n) => iconList[n]).concat(names.filter((n) => ICON_PICKS.indexOf(n) < 0));
            grid.textContent = '';
            found.slice(0, 280).forEach((name) => grid.append(h('button', { type: 'button', title: name.replace(/-/g, ' '), 'aria-label': name.replace(/-/g, ' '), on: { click: () => { dlg.close(); onPick(name, iconList[name]); } } }, iconSvg(iconList[name], 'dk-isvg'))));
            note.textContent = found.length ? (found.length > 280 ? 'Showing 280 of ' + found.length + '. Type to find the one you want.' : found.length + (found.length === 1 ? ' icon' : ' icons')) : 'No icon has that name. Try another word.';
        }
        loadIcons().then(fill).catch((e) => { note.textContent = e.message; });
    };

    // ---------- keyboard shortcuts ----------

    E.panels.help = function () {
        const keys = [
            ['Ctrl + Z', 'Undo'], ['Ctrl + Y  or  Ctrl + Shift + Z', 'Redo'], ['Ctrl + C / X / V', 'Copy, cut, paste'], ['Ctrl + D', 'Make a copy'],
            ['Delete', 'Delete what is selected'], ['Arrow keys', 'Move it a little (with Shift: more)'], ['Ctrl + A', 'Select everything on the slide'],
            ['Ctrl + ]  /  Ctrl + [', 'Forward / back one step'], ['Ctrl + Shift + ]  /  [', 'In front of / behind everything'], ['Enter', 'Change the words of a text'],
            ['Esc', 'Select nothing'], ['Shift while dragging', 'Keep its shape, or turn it in steps'], ['Alt while dragging', 'No lining up'],
            ['Page Up / Page Down', 'The slide before / after'], ['Ctrl + M', 'A new slide'], ['Ctrl + S', 'Save now'], ['F5  or  Ctrl + Enter', 'Present from this slide'],
            ['While presenting: → Space / ←', 'Next / back'], ['While presenting: N', 'Your notes and the next slide'], ['While presenting: Esc', 'Stop'],
        ];
        E.panels.dialog('Keyboard shortcuts', h('table.dk-keys', null, h('tbody', null, keys.map(([k, what]) => h('tr', null, h('td', null, h('kbd', { text: k })), h('td', { text: what }))))));
    };
})();
