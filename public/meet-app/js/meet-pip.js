/*
 * LemonJuice meeting room: the mini window (Meet.pip).
 *
 * The meeting keeps playing in a small window that floats over every other
 * tab and app, so people can read a document or share another window and
 * still see who talks. Its Mini window chip in the top bar opens it; in
 * Chrome and Edge it also opens by itself when the tab is left while the
 * camera or microphone is on (the browser's own "automatic picture-in-
 * picture", Media Session's enterpictureinpicture).
 *
 *   Chrome, Edge (Document Picture-in-Picture): a small page of its own with
 *       the stage and buttons for the microphone, the camera, a raised hand
 *       and going back to the meeting. It draws the stage canvas (meet-stage),
 *       which keeps drawing while the tab is in the background
 *       (S.keepDrawing); a webinar's audience gets its video and what is
 *       drawn over it (Meet.watch.media()).
 *   Safari: the stage as a picture-in-picture video (no buttons).
 *   Firefox: neither, so there is no chip (Firefox has its own button on videos).
 *
 *   Meet.pip.open() / close() / isOpen()
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const S = Meet.stage;
    const docPip = 'documentPictureInPicture' in window;
    const videoPip = !docPip && !!document.pictureInPictureEnabled && !!(HTMLCanvasElement.prototype.captureStream);
    const P = Meet.pip = { supported: docPip || videoPip, win: null, video: null };

    const $ = (id) => document.getElementById(id);
    const chip = $('mtPipBtn');

    /** What the mini window shows: the stage, or (a webinar's audience) the video it watches. */
    function sources() {
        const w = Meet.watch && Meet.watch.active && Meet.watch.media ? Meet.watch.media() : null;
        if (w && w.video) return w;
        return S && S.canvas ? { canvas: S.canvas } : null;
    }

    const CSS = `
        :root { color-scheme: dark; }
        html, body { margin: 0; height: 100%; background: #0e0f0a; color: #fff; font: 600 13px/1.2 Outfit, system-ui, sans-serif; overflow: hidden; }
        .pip { display: flex; flex-direction: column; height: 100%; }
        .pip-view { flex: 1; min-height: 0; display: grid; place-items: center; }
        canvas { max-width: 100%; max-height: 100%; display: block; }
        .pip-bar { display: flex; gap: 6px; justify-content: center; padding: 6px; background: #17180f; }
        button { appearance: none; border: 0; border-radius: 999px; min-width: 40px; height: 36px; padding: 0 12px; display: inline-flex; align-items: center; justify-content: center; gap: 6px;
                 background: rgba(255, 255, 255, .1); color: #fff; font: inherit; cursor: pointer; }
        button:hover { background: rgba(255, 255, 255, .18); }
        button.off { background: #ff5c4d; }
        button.on { background: #ffd43b; color: #1c1d16; }
        button.back { background: #ffd43b; color: #1c1d16; }
        button[hidden] { display: none; }
        svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
        .note { position: absolute; left: 8px; top: 8px; padding: 3px 8px; border-radius: 6px; background: rgba(0, 0, 0, .6); font-size: 12px; }
        .note[hidden] { display: none; }
        @media (max-width: 260px) { .pip-bar .label { display: none; } }
    `;
    // small line icons (the boxicons font is not in the mini window)
    const ICON = {
        mic: '<svg viewBox="0 0 24 24"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>',
        micOff: '<svg viewBox="0 0 24 24"><path d="M3 3l18 18M9 9v2a3 3 0 0 0 5 2.2M15 9.3V6a3 3 0 0 0-5.7-1.3M5 11a7 7 0 0 0 11.5 5.4M19 11a7 7 0 0 1-.6 2.9M12 18v3"/></svg>',
        cam: '<svg viewBox="0 0 24 24"><rect x="3" y="6" width="13" height="12" rx="2"/><path d="M16 10l5-3v10l-5-3z"/></svg>',
        camOff: '<svg viewBox="0 0 24 24"><path d="M3 3l18 18M16 16v1a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h2M10 6h5a1 1 0 0 1 1 1v3l5-3v10"/></svg>',
        hand: '<svg viewBox="0 0 24 24"><path d="M8 13V5a1.5 1.5 0 0 1 3 0v6M11 11V4a1.5 1.5 0 0 1 3 0v7M14 11V5.5a1.5 1.5 0 0 1 3 0V14a7 7 0 0 1-7 7h-.5A6.5 6.5 0 0 1 4 16.5L3 13a1.5 1.5 0 0 1 2.7-1.2L8 15"/></svg>',
        back: '<svg viewBox="0 0 24 24"><path d="M15 3h6v6M21 3l-8 8M10 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/></svg>',
    };

    let raf = 0, sync = 0;

    /** Opens the mini window (a click, or the browser asking as the tab is left). */
    P.open = async function () {
        if (P.isOpen() || Meet.me.status !== 'in') return;
        if (!sources()) return;
        try {
            if (docPip) await openDocument();
            else if (videoPip) await openVideo();
        } catch (e) {
            if (e && e.name !== 'NotAllowedError') Meet.toast('warning', 'The mini window could not open here: ' + (e.message || e.name));
        }
    };
    P.close = function () {
        if (P.win) {
            try {
                P.win.close();
            } catch (e) { /* already closed */ }
        }
        if (P.video && document.pictureInPictureElement === P.video) document.exitPictureInPicture().catch(() => null);
    };
    P.isOpen = () => !!P.win || (!!P.video && document.pictureInPictureElement === P.video);

    async function openDocument() {
        const src = sources();
        const ratio = src.canvas ? src.canvas.width / Math.max(1, src.canvas.height) : (src.video.videoWidth || 16) / Math.max(1, src.video.videoHeight || 9);
        const width = ratio >= 1 ? 400 : 260;
        const win = await window.documentPictureInPicture.requestWindow({ width, height: Math.round(width / ratio) + 48 });
        P.win = win;
        const d = win.document;
        const style = d.createElement('style');
        style.textContent = CSS;
        d.head.appendChild(style);
        d.title = (Meet.room && Meet.room.title) || 'Meeting';
        const audience = !src.canvas;
        d.body.innerHTML = '<div class="pip"><div class="pip-view"><canvas aria-label="The meeting"></canvas><span class="note" hidden></span></div><div class="pip-bar">'
            + (audience ? '' : '<button type="button" data-do="mic" aria-label="Microphone"></button><button type="button" data-do="cam" aria-label="Camera"></button><button type="button" data-do="hand" aria-label="Raise your hand" title="Raise your hand">' + ICON.hand + '</button>')
            + '<button type="button" class="back" data-do="back" title="Back to the meeting">' + ICON.back + '<span class="label">Back</span></button></div></div>';
        const cv = d.querySelector('canvas');
        const g = cv.getContext('2d', { alpha: false });
        d.body.addEventListener('click', (e) => {
            const b = e.target.closest('[data-do]');
            if (!b) return;
            const what = b.dataset.do;
            if (what === 'back') {
                window.focus();
                P.close();
                return;
            }
            const main = $(what === 'mic' ? 'mtMic' : what === 'cam' ? 'mtCam' : 'mtHand');
            if (main) main.click();
            setTimeout(paintButtons, 120);
        });
        const paintButtons = () => {
            if (!P.win) return;
            const M = Meet.media;
            const mic = d.querySelector('[data-do="mic"]'), cam = d.querySelector('[data-do="cam"]'), hand = d.querySelector('[data-do="hand"]');
            if (mic) {
                mic.innerHTML = M.micOn ? ICON.mic : ICON.micOff;
                mic.className = M.micOn ? '' : 'off';
                mic.title = M.micOn ? 'Turn your microphone off' : 'Turn your microphone on';
            }
            if (cam) {
                cam.innerHTML = M.camOn ? ICON.cam : ICON.camOff;
                cam.className = M.camOn ? '' : 'off';
                cam.title = M.camOn ? 'Turn your camera off' : 'Turn your camera on';
            }
            if (hand) {
                hand.className = Meet.meta().hand ? 'on' : '';
                hand.hidden = !Meet.may('guestsHand');
            }
        };
        paintButtons();
        sync = setInterval(paintButtons, 700);
        S.keepDrawing('pip', true);
        const draw = () => {
            if (!P.win) return;
            const now = sources();
            const from = now && (now.canvas || now.video);
            const fw = now ? (now.canvas ? now.canvas.width : now.video.videoWidth) : 0;
            const fh = now ? (now.canvas ? now.canvas.height : now.video.videoHeight) : 0;
            if (from && fw && fh) {
                const box = d.querySelector('.pip-view');
                const bw = Math.max(1, box.clientWidth), bh = Math.max(1, box.clientHeight);
                const scale = Math.min(bw / fw, bh / fh);
                const w = Math.max(2, Math.round(fw * scale * (win.devicePixelRatio || 1))), h = Math.max(2, Math.round(fh * scale * (win.devicePixelRatio || 1)));
                if (cv.width !== w || cv.height !== h) {
                    cv.width = w;
                    cv.height = h;
                    cv.style.width = Math.round(fw * scale) + 'px';
                    cv.style.height = Math.round(fh * scale) + 'px';
                }
                g.drawImage(from, 0, 0, w, h);
                if (now.over && !now.over.hidden) g.drawImage(now.over, 0, 0, w, h);
            }
            raf = win.requestAnimationFrame(draw);
        };
        draw();
        win.addEventListener('pagehide', () => {
            if (raf) win.cancelAnimationFrame(raf);
            clearInterval(sync);
            raf = 0;
            P.win = null;
            S.keepDrawing('pip', false);
            paintChip();
        });
        paintChip();
    }

    async function openVideo() {
        const src = sources();
        if (!src.canvas) {
            // a webinar's audience in Safari: its own video goes into the mini window
            src.video.disablePictureInPicture = false;
            src.video.removeAttribute('disablepictureinpicture');
            await src.video.requestPictureInPicture();
            P.video = src.video;
        } else {
            if (!P.video) {
                P.video = document.createElement('video');
                P.video.muted = true;
                P.video.playsInline = true;
                P.video.setAttribute('playsinline', '');
                P.video.addEventListener('leavepictureinpicture', () => {
                    S.keepDrawing('pip', false);
                    paintChip();
                });
                Meet.pool(P.video);
            }
            P.video.srcObject = src.canvas.captureStream(24);
            S.keepDrawing('pip', true);
            await P.video.play().catch(() => null);
            await P.video.requestPictureInPicture();
        }
        paintChip();
    }

    function paintChip() {
        if (!chip) return;
        chip.classList.toggle('mt-on', P.isOpen());
        chip.setAttribute('aria-pressed', P.isOpen() ? 'true' : 'false');
    }

    if (chip) {
        chip.hidden = !P.supported;
        chip.onclick = () => (P.isOpen() ? P.close() : P.open());
    }

    // the browser opens it by itself when the tab is left during a call (Chrome, Edge)
    if (docPip && navigator.mediaSession && navigator.mediaSession.setActionHandler) {
        try {
            navigator.mediaSession.setActionHandler('enterpictureinpicture', () => P.open());
        } catch (e) { /* this browser has no such action */ }
    }

    Meet.on('status', (status) => {
        if (status !== 'in') P.close();
    });
})();
