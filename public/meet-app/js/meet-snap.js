/*
 * Meetly: a picture of what a video or a canvas shows now (window.MeetlySnap), saved as a PNG in this browser's
 * Downloads. Nothing is uploaded. Used by the meeting room (the stage, a person on it, my camera before joining and
 * in Me, a webinar's video), the recording page's player and the Recordings list's player. The video editor saves
 * its own pictures, into its folder (studio-editor-ui.js), and flashes with flash().
 *
 *   MeetlySnap.grab(src, crop)   a canvas of what src shows now: a <video> (at its own size) or a <canvas>; crop:
 *                                [x, y, w, h] in src's pixels. Throws (a message for people) when there is no picture yet.
 *   MeetlySnap.take(src, opts)   grabs it, flashes over opts.flash (as flash()), saves it and shows it in a small card
 *                                with Copy and Share (where the browser can). opts: name (the file's, before the date
 *                                and time; stamp: false, without them), crop, place (where the card shows: 'top' at the top
 *                                right, below a page's top bar; 'top-left'; else at the bottom right). Resolves {name, blob}; rejects with a message for
 *                                people (nothing to show yet, or a video from elsewhere the browser won't let be read).
 *   MeetlySnap.clock(seconds)    a moment of a video for a file's name: "1.05", "1.02.05"
 *   MeetlySnap.flash(el)         a camera's flash over an element, or over a place on the screen ({left, top, width,
 *                                height})
 */
(function () {
    'use strict';

    if (window.MeetlySnap) return;

    const NOTHING = 'There is nothing to take a picture of yet.';

    function grab(src, crop) {
        const isVideo = typeof HTMLVideoElement !== 'undefined' && src instanceof HTMLVideoElement;
        const sw = src ? (isVideo ? src.videoWidth : src.width) : 0, sh = src ? (isVideo ? src.videoHeight : src.height) : 0;
        if (!sw || !sh || (isVideo && src.readyState < 2)) throw new Error(NOTHING);
        let [x, y, w, h] = crop || [0, 0, sw, sh];
        x = Math.max(0, Math.min(sw - 1, Math.round(x)));
        y = Math.max(0, Math.min(sh - 1, Math.round(y)));
        w = Math.max(1, Math.min(sw - x, Math.round(w)));
        h = Math.max(1, Math.min(sh - y, Math.round(h)));
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        c.getContext('2d').drawImage(src, x, y, w, h, 0, 0, w, h);
        return c;
    }

    /** Can this page read the picture? A video or picture from another website without its OK cannot be saved. */
    function readable(canvas) {
        try {
            canvas.getContext('2d').getImageData(0, 0, 1, 1);
            return true;
        } catch (e) {
            return false;
        }
    }

    function png(canvas) {
        return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('The picture could not be made.'))), 'image/png'));
    }

    const p2 = (n) => String(n).padStart(2, '0');
    function clock(seconds) {
        const t = Math.max(0, Math.floor(Number(seconds) || 0)), h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60);
        return (h ? h + '.' + p2(m) : m) + '.' + p2(t % 60);
    }

    /** "Weekly planning 2026-12-24 14.05.32.png": what it is, then when, so pictures never take each other's name. */
    function fileName(name, stamp) {
        const d = new Date(), p = p2;
        const what = String(name || 'Picture').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').replace(/\s+/g, ' ').trim().replace(/[. ]+$/, '').slice(0, 100) || 'Picture';
        if (stamp === false) return what + '.png';
        return what + ' ' + d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + '.' + p(d.getMinutes()) + '.' + p(d.getSeconds()) + '.png';
    }

    function download(blob, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 2000);
    }

    // ------------------------------------------------------------------
    // The flash and the card (styled here, so they look the same on every page)
    // ------------------------------------------------------------------

    let styled = false;
    function style() {
        if (styled) return;
        styled = true;
        const s = document.createElement('style');
        s.textContent = '.msnap-flash{position:fixed;z-index:2147483646;background:#fff;pointer-events:none;animation:msnap-flash .45s ease-out forwards}'
            + '@keyframes msnap-flash{0%{opacity:.92}100%{opacity:0}}'
            + '.msnap-card{position:fixed;right:16px;bottom:16px;z-index:2147483647;display:flex;align-items:center;gap:12px;box-sizing:border-box;width:min(360px,calc(100vw - 32px));padding:10px 36px 10px 10px;border-radius:16px;background:#1a1b14;color:#fff;box-shadow:0 18px 50px rgba(14,15,10,.45),0 0 0 1px rgba(255,255,255,.08);font:500 13px/1.35 "Outfit","Plus Jakarta Sans",system-ui,sans-serif;text-align:left;animation:msnap-in .22s ease-out}'
            + '.msnap-card.is-top,.msnap-card.is-top-left{top:72px;bottom:auto}.msnap-card.is-top-left{right:auto;left:16px}'
            + '.msnap-card img{display:block;width:112px;height:70px;flex:none;border-radius:10px;background:#000;object-fit:contain}'
            + '.msnap-body{display:flex;flex:1;flex-direction:column;gap:2px;min-width:0}'
            + '.msnap-body b{font-weight:800;font-size:13.5px}'
            + '.msnap-body span{overflow:hidden;color:rgba(255,255,255,.72);font-size:12px;text-overflow:ellipsis;white-space:nowrap}'
            + '.msnap-acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}'
            + '.msnap-card button{appearance:none;margin:0;border:0;font:inherit;cursor:pointer}'
            + '.msnap-acts button{padding:5px 11px;border-radius:9px;background:rgba(255,255,255,.13);color:#fff;font-size:12px;font-weight:700}'
            + '.msnap-acts button:hover{background:rgba(255,255,255,.24)}'
            + '.msnap-card .msnap-x{position:absolute;top:6px;right:6px;width:26px;height:26px;border-radius:8px;background:transparent;color:rgba(255,255,255,.72);font-size:20px;line-height:26px}'
            + '.msnap-card .msnap-x:hover{background:rgba(255,255,255,.13);color:#fff}'
            + '@keyframes msnap-in{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}'
            + '@media (prefers-reduced-motion: reduce){.msnap-flash{animation-duration:.2s}.msnap-card{animation:none}}';
        document.head.appendChild(s);
    }
    /** Where things over the page go: the element shown full screen, else the page. */
    const layer = () => document.fullscreenElement || document.webkitFullscreenElement || document.body;

    /** Over an element, or a place on the screen ({left, top, width, height}). */
    function flash(el) {
        if (!el) return;
        style();
        const r = el.getBoundingClientRect ? el.getBoundingClientRect() : el;
        if (!r.width || !r.height) return;
        const f = document.createElement('div');
        f.className = 'msnap-flash';
        f.setAttribute('aria-hidden', 'true');
        Object.assign(f.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
        layer().appendChild(f);
        f.addEventListener('animationend', () => f.remove());
        setTimeout(() => f.remove(), 1000);
    }

    let card = null;
    function closeCard() {
        if (!card) return;
        clearTimeout(card.timer);
        URL.revokeObjectURL(card.url);
        card.el.remove();
        card = null;
    }
    function showCard(blob, name, place) {
        closeCard();
        style();
        const url = URL.createObjectURL(blob);
        const el = document.createElement('div');
        el.className = 'msnap-card' + (place === 'top' || place === 'top-left' ? ' is-' + place : '');
        el.setAttribute('role', 'status');
        el.setAttribute('aria-live', 'polite');
        el.setAttribute('data-snap-card', '');
        el.innerHTML = '<img alt=""><div class="msnap-body"><b>Picture saved</b><span data-snap-where>In your Downloads</span><div class="msnap-acts"></div></div><button type="button" class="msnap-x" aria-label="Close" title="Close">×</button>';
        el.querySelector('img').src = url;
        el.querySelector('[data-snap-where]').title = name;
        const acts = el.querySelector('.msnap-acts');
        const where = el.querySelector('[data-snap-where]');
        const say = (text) => (where.textContent = text);
        const act = (label, fn) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = label;
            b.setAttribute('data-snap-' + label.toLowerCase(), '');
            b.onclick = fn;
            acts.appendChild(b);
        };
        if (navigator.clipboard && navigator.clipboard.write && window.ClipboardItem) {
            act('Copy', () => navigator.clipboard.write([new window.ClipboardItem({ 'image/png': blob })]).then(() => say('Copied: paste it anywhere'), () => say('This browser didn’t let it be copied')));
        }
        const file = typeof File === 'function' ? new File([blob], name, { type: 'image/png' }) : null;
        if (file && navigator.canShare && navigator.share && navigator.canShare({ files: [file] })) {
            act('Share', () => navigator.share({ files: [file], title: name }).catch(() => null));
        }
        el.querySelector('.msnap-x').onclick = closeCard;
        layer().appendChild(el);
        card = { el, url, timer: 0 };
        // it goes by itself after a while, not while the pointer is on it
        const later = () => {
            clearTimeout(card.timer);
            card.timer = setTimeout(closeCard, 7000);
        };
        el.addEventListener('pointerenter', () => card && clearTimeout(card.timer));
        el.addEventListener('pointerleave', () => card && later());
        later();
    }

    async function take(src, opts) {
        opts = opts || {};
        const canvas = grab(src, opts.crop);
        if (!readable(canvas)) throw new Error('This browser doesn’t let a picture be taken of this video.');
        flash(opts.flash);
        const blob = await png(canvas);
        const name = fileName(opts.name, opts.stamp);
        download(blob, name);
        showCard(blob, name, opts.place);
        return { name, blob };
    }

    window.MeetlySnap = { grab, take, flash, clock, fileName };
})();
