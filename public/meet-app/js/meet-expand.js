/*
 * Meetly meeting room: "Expand" (window.Meet.expand). Anyone can blow up a
 * shared screen, a presentation or a picture / clip on the stage to fill
 * their own screen, to read what is presented. It is only theirs: the stage,
 * the scene and the recording stay as they are for everyone else.
 *
 * Point at one on the stage (a tap on a phone) and an Expand button shows on
 * its corner; a host also finds "Expand" in the picture's menu. The view
 * goes full screen when the browser allows it, else it fills the window.
 * A screen share plays its own live video; a deck draws the current slide at
 * the size of the screen and follows the presenter's slide changes.
 * Esc, the Close button or leaving full screen closes it. A Free plan's
 * meeting shows its "Made with LemonJuice" mark here too, as on the stage
 * (C.watermark, which a webinar on webinar time turns off).
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet && Meet.stage;
    const stageEl = document.getElementById('mtStage');
    const boxEl = document.getElementById('mtStageBox');
    if (!S || !stageEl || !boxEl) return;

    const X = Meet.expand = {};
    let cur = null; // the open view: {key, src, fs, el}

    /** Can this picture on the stage (a hitbox, meet-stage.js S.hit) be expanded? */
    X.can = function (hit) {
        if (!hit || !hit.key) return false;
        if (hit.kind === 'screen') return hit.key !== 'board';
        if (hit.kind === 'slides' || hit.kind === 'deck') return true;
        if (hit.kind === 'media') return !!(Meet.mediaEls && Meet.mediaEls.has(hit.key.slice(6)));
        return false;
    };

    /** What a key shows: {type: 'video'|'draw'|'slides', name, alive(), ...} or null. */
    function sourceFor(key, opts) {
        key = String(key || '');
        if (key.indexOf('slides:') === 0) return slidesSource(key, opts);
        if (key.indexOf('deck:') === 0) {
            // a deck made in Meetly (meet-decks.js): drawn here every frame, with its animations
            const v = Meet.decks && Meet.decks.view(key, opts);
            return v ? { type: 'deck', name: v.name(), view: v, alive: v.alive, gone: 'The deck is no longer on the stage.' } : null;
        }
        if (key.indexOf('media:') === 0) {
            const id = key.slice(6);
            const e = Meet.mediaEls && Meet.mediaEls.get(id);
            if (!e) return null;
            if (e.kind === 'slides') return slidesSource(key, opts);
            return {
                type: 'draw',
                name: (e.m && e.m.name) || 'Media',
                el: () => (Meet.mediaEls.get(id) || {}).el || null,
                alive: () => Meet.mediaEls.has(id),
                gone: 'That picture is no longer on the stage.',
            };
        }
        if (key.indexOf('screen:') === 0) {
            const s = S.sources({ all: true }).find((x) => x.key === key);
            const stream = s && s.el && s.el.srcObject;
            if (!stream) return null;
            const live = () => stream.active !== false && stream.getVideoTracks().some((t) => t.readyState !== 'ended');
            return {
                type: 'video',
                name: s.name || 'Screen share',
                stream,
                alive: () => live() && S.sources({ all: true }).some((x) => x.key === key),
                gone: 'The screen share ended.',
            };
        }
        return null;
    }
    function slidesSource(key, opts) {
        const v = Meet.slides && Meet.slides.view(key, opts);
        if (!v) return null;
        return { type: 'slides', name: v.name(), view: v, alive: v.alive, gone: 'The slides are no longer on the stage.' };
    }

    // ------------------------------------------------------------------
    // The view
    // ------------------------------------------------------------------

    let viewEl = null, videoEl = null, canvasEl = null, nameEl = null, navEl = null, posEl = null;
    /** The LemonJuice mark (public/brand/lemonjuice-mark.svg) and its words, bottom right. */
    const MARK = '<div class="mt-expand-mark" aria-hidden="true"><svg viewBox="0 0 64 64"><defs>'
        + '<linearGradient id="mtExpandMarkT" x1="8" y1="4" x2="56" y2="60" gradientUnits="userSpaceOnUse"><stop stop-color="#40C057"/><stop offset=".55" stop-color="#2F9E44"/><stop offset="1" stop-color="#278A3B"/></linearGradient>'
        + '<linearGradient id="mtExpandMarkJ" x1="0" y1="27" x2="0" y2="56" gradientUnits="userSpaceOnUse"><stop stop-color="#FFE066"/><stop offset="1" stop-color="#FAB005"/></linearGradient></defs>'
        + '<rect width="64" height="64" rx="18" fill="url(#mtExpandMarkT)"/><path d="M23.5 20 19.3 6.5" stroke="#FFFDF5" stroke-width="4.6" stroke-linecap="round"/>'
        + '<path d="M14.5 18h33l-3.3 34.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="#FFFDF5"/><path d="M15.4 28q7.7-2.6 15.6 0t15.6 0l-2.4 24.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="url(#mtExpandMarkJ)"/><circle cx="25" cy="45" r="2.1" fill="#FFFDF5"/><circle cx="34" cy="38" r="1.5" fill="#FFFDF5"/>'
        + '<path d="M14.5 18h33l-3.3 34.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="none" stroke="#1C1D16" stroke-width="3.4" stroke-linejoin="round"/>'
        + '<circle cx="47.5" cy="17.5" r="11.4" fill="#1C1D16"/><circle cx="47.5" cy="17.5" r="9.6" fill="#FFFDF0"/><circle cx="47.5" cy="17.5" r="7.9" fill="#FFD43B"/>'
        + '<path d="M47.5 17.5V9.8M47.5 17.5l6.7 3.9M47.5 17.5l-6.7 3.9M47.5 17.5l6.7-3.9M47.5 17.5l-6.7-3.9M47.5 17.5v7.7" fill="none" stroke="#FFFDF0" stroke-width="1.7" stroke-linecap="round"/></svg>Made with LemonJuice</div>';

    function ensureView() {
        if (viewEl) return viewEl;
        viewEl = document.createElement('div');
        viewEl.className = 'mt-expand';
        viewEl.hidden = true;
        viewEl.tabIndex = -1;
        viewEl.setAttribute('role', 'dialog');
        viewEl.setAttribute('aria-modal', 'true');
        viewEl.setAttribute('aria-label', 'Expanded view');
        viewEl.innerHTML = '<div class="mt-expand-top"><strong class="mt-expand-name"></strong><span class="mt-expand-only"><i class="bx bx-show"></i> Only you see this</span>'
            + '<button type="button" class="mt-expand-close" data-x="close" title="Close (Esc)"><i class="bx bx-exit-fullscreen"></i><span>Close</span></button></div>'
            + '<div class="mt-expand-body"><video class="mt-expand-video" muted playsinline autoplay hidden></video><canvas class="mt-expand-canvas" hidden></canvas>'
            + MARK + '</div>'
            + '<div class="mt-expand-nav" hidden><button type="button" data-x="prev" title="Previous slide (←)" aria-label="Previous slide"><i class="bx bx-chevron-left"></i></button>'
            + '<span class="mt-expand-pos" aria-live="polite"></span>'
            + '<button type="button" data-x="next" title="Next slide (→)" aria-label="Next slide"><i class="bx bx-chevron-right"></i></button></div>';
        document.body.appendChild(viewEl);
        videoEl = viewEl.querySelector('video');
        canvasEl = viewEl.querySelector('canvas');
        nameEl = viewEl.querySelector('.mt-expand-name');
        navEl = viewEl.querySelector('.mt-expand-nav');
        posEl = viewEl.querySelector('.mt-expand-pos');
        viewEl.addEventListener('click', (e) => {
            const b = e.target.closest('[data-x]');
            if (!b || !cur) return;
            const a = b.dataset.x;
            if (a === 'close') X.close();
            else if ((a === 'prev' || a === 'next') && cur.src.view) cur.src.view.flip(a === 'next' ? 1 : -1);
        });
        return viewEl;
    }

    /** Opens key's view ('screen:…', 'media:…', 'slides:…'). opts.anyScene: a deck of a scene not on air (the Studio). */
    X.open = function (key, opts) {
        const src = sourceFor(key, opts);
        if (!src) {
            Meet.toast('info', 'That is not on the stage right now.');
            return;
        }
        X.close();
        const el = ensureView();
        cur = { key, src, fs: false, sig: '' };
        nameEl.textContent = src.name;
        el.classList.toggle('is-slides', src.type === 'slides' || src.type === 'deck');
        videoEl.hidden = src.type !== 'video';
        canvasEl.hidden = src.type === 'video';
        if (src.type === 'video') {
            videoEl.srcObject = src.stream;
            videoEl.play().catch(() => null);
        }
        navEl.hidden = true;
        el.querySelector('.mt-expand-mark').hidden = !Meet.C.watermark;
        el.hidden = false;
        hideButton();
        const goFull = el.requestFullscreen || el.webkitRequestFullscreen;
        if (goFull) {
            try {
                const p = goFull.call(el);
                if (p && p.then) p.then(() => cur && (cur.fs = true)).catch(() => null);
                else cur.fs = true;
            } catch (e) { /* the window then */ }
        }
        el.focus({ preventScroll: true });
        cur.timer = setInterval(watch, 1000);
        cur.raf = requestAnimationFrame(frame);
    };
    X.close = function () {
        if (!cur) return;
        const was = cur;
        cur = null;
        cancelAnimationFrame(was.raf);
        clearInterval(was.timer);
        if (videoEl) {
            videoEl.pause();
            videoEl.srcObject = null;
        }
        if (viewEl) viewEl.hidden = true;
        const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
        if (fsEl && fsEl === viewEl) {
            const leave = document.exitFullscreen || document.webkitExitFullscreen;
            try {
                const p = leave.call(document);
                if (p && p.catch) p.catch(() => null);
            } catch (e) { /* already out */ }
        }
    };
    /** The open view, for meet-slides.js (its keys turn the slides shown here): {key, slides: view | null} or null. */
    X.current = () => (cur ? { key: cur.key, slides: cur.src.view || null } : null);

    function watch() {
        if (!cur) return;
        if (!cur.src.alive()) {
            const gone = cur.src.gone;
            X.close();
            Meet.toast('info', gone);
        }
    }
    function frame() {
        if (!cur) return;
        cur.raf = requestAnimationFrame(frame);
        const src = cur.src;
        if (src.type === 'video') return;
        const body = canvasEl.parentElement;
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        const w = Math.max(2, Math.round(body.clientWidth * dpr)), h = Math.max(2, Math.round(body.clientHeight * dpr));
        let resized = false;
        if (canvasEl.width !== w || canvasEl.height !== h) {
            canvasEl.width = w;
            canvasEl.height = h;
            resized = true;
        }
        const g = canvasEl.getContext('2d');
        if (src.type === 'deck') {
            g.clearRect(0, 0, w, h);
            if (!src.view.draw(g, w, h)) waiting(g, w, h);
            navSoon();
            return;
        }
        if (src.type === 'slides') {
            const sh = src.view.frame(w, h, performance.now());
            // a still slide is drawn once, not every frame
            const sig = sh && sh.cv ? (sh.prev ? 'fade' + sh.k : '') : 'wait';
            if (!resized && sh && sh.cv === cur.cv && sig === cur.sig) return navSoon();
            cur.cv = sh && sh.cv;
            cur.sig = sig;
            g.clearRect(0, 0, w, h);
            if (sh && sh.cv) Meet.slides.paint(g, sh, [0, 0, w, h], 'contain');
            else waiting(g, w, h);
            navSoon();
            return;
        }
        g.clearRect(0, 0, w, h);
        const el = src.el();
        if (el && S.ready(el)) S.drawFit(g, el, 0, 0, w, h, 'contain');
        else waiting(g, w, h);
    }
    function waiting(g, w, h) {
        g.fillStyle = 'rgba(255,255,255,.55)';
        g.font = '600 ' + Math.round(Math.min(w, h) * 0.035) + 'px "Plus Jakarta Sans", "Segoe UI", sans-serif';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText('Loading…', w / 2, h / 2);
    }
    let navAt = 0;
    function navSoon() {
        const now = performance.now();
        if (now - navAt < 200 || !cur || !cur.src.view) return;
        navAt = now;
        const v = cur.src.view;
        const pos = v.pos();
        if (posEl.textContent !== pos) posEl.textContent = pos;
        const name = v.name();
        if (nameEl.textContent !== name) nameEl.textContent = name;
        navEl.hidden = !pos;
        navEl.classList.toggle('is-viewer', !v.canFlip());
    }

    document.addEventListener('keydown', (e) => {
        if (cur && e.key === 'Escape') {
            e.preventDefault();
            X.close();
        }
    });
    const onFullscreen = () => {
        const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
        if (cur && cur.fs && fsEl !== viewEl) X.close(); // Esc in full screen leaves it: the view goes too
    };
    document.addEventListener('fullscreenchange', onFullscreen);
    document.addEventListener('webkitfullscreenchange', onFullscreen);

    // the host's picture menu (meet-ui.js) and other buttons: data-expand="key"
    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-expand]');
        if (b) X.open(b.dataset.expand);
    });

    // ------------------------------------------------------------------
    // The Expand button on the picture under the pointer
    // ------------------------------------------------------------------

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mt-expand-btn';
    btn.hidden = true;
    btn.title = 'Expand: only you see it bigger';
    btn.setAttribute('aria-label', 'Expand to full screen (only you see it)');
    btn.innerHTML = '<i class="bx bx-expand"></i><span>Expand</span>';
    boxEl.appendChild(btn);
    let btnKey = null, hideTimer = 0, holdUntil = 0, placedAt = 0;
    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        if (btnKey) X.open(btnKey);
    });

    /** Not while the view is open, a picture is dragged, or the Studio's preview / editing layer covers the stage. */
    function blocked() {
        if (cur || S.drag) return true;
        const layer = boxEl.querySelector('.mt-studio-layer');
        return !!(layer && !layer.hidden);
    }
    function hideButton() {
        clearTimeout(hideTimer);
        btn.hidden = true;
        btnKey = null;
        holdUntil = 0;
    }
    function hideSoon() {
        clearTimeout(hideTimer);
        hideTimer = setTimeout(hideButton, 250);
    }
    function place(hit) {
        const b = stageEl.getBoundingClientRect(), o = boxEl.getBoundingClientRect();
        const k = b.width / S.W;
        const [x, y, w, h] = hit.rect;
        if (w * k < 110 || h * k < 70) {
            hideButton();
            return false;
        }
        // in the free layout the corners resize the picture (meet-arrange.js): the button keeps clear of them
        const inset = 10 + (hit.free ? Math.max(14, Math.min(w, h) * k * 0.12) : 0);
        btn.style.left = Math.round(b.left - o.left + (x + w) * k - inset) + 'px';
        btn.style.top = Math.round(b.top - o.top + y * k + inset) + 'px';
        btn.classList.toggle('is-small', w * k < 260);
        placedAt = performance.now();
        return true;
    }
    /** The button on whatever is under (cx, cy); hold ms: a tap keeps it a while. */
    function pointAt(cx, cy, hold) {
        if (blocked()) {
            hideButton();
            return;
        }
        const hit = S.hit(cx, cy);
        if (!X.can(hit)) {
            if (hold) hideButton();
            else if (Date.now() > holdUntil) hideSoon();
            return;
        }
        clearTimeout(hideTimer);
        if (!place(hit)) return;
        btnKey = hit.key;
        btn.hidden = false;
        if (hold) {
            holdUntil = Date.now() + hold;
            hideTimer = setTimeout(hideButton, hold);
        }
    }
    stageEl.addEventListener('pointermove', (e) => {
        if (e.pointerType === 'mouse' && !e.buttons) pointAt(e.clientX, e.clientY, 0);
    });
    stageEl.addEventListener('pointerup', (e) => {
        if (e.pointerType !== 'mouse') pointAt(e.clientX, e.clientY, 4000);
    });
    boxEl.addEventListener('pointerleave', (e) => {
        if (e.pointerType === 'mouse') hideSoon();
    });
    // it follows its picture (a layout change, a scene switch) and goes with it
    Meet.on('rendered', () => {
        if (btn.hidden || performance.now() - placedAt < 120) return;
        const hit = !blocked() && btnKey ? S.hitboxes.slice().reverse().find((h) => h.key === btnKey) : null;
        if (!hit || !X.can(hit)) hideButton();
        else place(hit);
    });

})();
