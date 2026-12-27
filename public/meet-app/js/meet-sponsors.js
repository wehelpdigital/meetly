/*
 * Meetly meeting room: sponsors (window.Meet.sponsors). A host uploads the
 * sponsors' logos once (they go to the owner's Meetly library and stay with
 * the room), then shows one on the stage with a click, and takes it off with
 * another, each with an animation of their choosing (Studio's own entrances
 * and exits: pop, bounce, slide, spin, flip, circle reveal...). "Show all"
 * takes turns through every logo until hidden.
 *
 * The room's stage JSON (meet-stage.js) gains:
 *
 *   sponsors:   [{id, n: name, mid: library id, src}]   the logos, 12 at most
 *   sponsorSet: {enter, exit, loop, pos: br|bl|tr|tl|center|bottom, size: s|m|l,
 *                card: bool, cardColor: #rrggbb (the card's colour, white by default), label, burst: bool, every: seconds}   how the next one shows
 *   sponsor:    {ids: [logo ids], start, in, out, speed, enter: {type, dur}, exit: {type, dur},
 *                loop, pos, size, card, cardColor, label, burst, every}     on the stage now (a Studio item
 *                for R.anim: hiding sets out, so the exit plays and it then drops off)
 *
 * Everyone draws it from the scene on the room's stage clock, so it moves the
 * same for all and shows in the recording.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const R = window.Studio && Studio.R;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const $ = (id) => document.getElementById(id);
    if (!S) return;

    const MAX = 12;
    const ENTERS = ['pop', 'bounce', 'drop', 'slide-left', 'slide-right', 'slide-up', 'zoom', 'punch', 'spin', 'roll', 'tumble', 'swing', 'flip', 'flip-v', 'elastic', 'jelly', 'stretch', 'iris', 'wipe', 'blinds', 'blur', 'flash', 'glitch', 'float', 'fade'];
    const EXITS = ['fade', 'pop', 'zoom', 'punch', 'drop', 'slide-left', 'slide-right', 'slide-down', 'slide-up', 'spin', 'roll', 'tumble', 'swing', 'flip', 'flip-v', 'stretch', 'iris', 'wipe', 'blinds', 'blur', 'flash', 'glitch', 'float', 'grow'];
    const LOOPS = ['none', 'float', 'breathe', 'pulse', 'shine', 'sway', 'wiggle', 'bounce', 'heartbeat', 'tada'];
    const POS = [['br', 'Bottom right'], ['bl', 'Bottom left'], ['tr', 'Top right'], ['tl', 'Top left'], ['bottom', 'Bottom centre'], ['center', 'Centre, big']];
    const SIZES = { s: 0.13, m: 0.19, l: 0.27 };
    const DEF = { enter: 'pop', exit: 'fade', loop: 'float', pos: 'br', size: 'm', card: true, cardColor: '#ffffff', label: 'Sponsored by', burst: true, every: 8 };
    const hex = (v) => (/^#[0-9a-f]{6}$/i.test(String(v || '')) ? String(v).toLowerCase() : '#ffffff');
    /** How light a colour is (0 black … 1 white). */
    function lightness(c) {
        const n = parseInt(hex(c).slice(1), 16);
        const lin = (v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
        return 0.2126 * lin((n >> 16 & 255) / 255) + 0.7152 * lin((n >> 8 & 255) / 255) + 0.0722 * lin((n & 255) / 255);
    }
    const label = (dict, k) => (R && R[dict] && R[dict][k]) || k;

    const set = () => Object.assign({}, DEF, S.scene.sponsorSet || {});
    const logos = () => (Array.isArray(S.scene.sponsors) ? S.scene.sponsors : []);
    const on = () => {
        const sp = S.scene.sponsor;
        return sp && R && R.end(sp) > Meet.stageT() + 0.05 && sp.out > 1e5 ? sp : null;
    };

    // ------------------------------------------------------------------
    // On the stage
    // ------------------------------------------------------------------

    const images = new Map();
    function imageOf(logo) {
        if (!logo || !logo.src) return null;
        let img = images.get(logo.src);
        if (!img) {
            img = new Image();
            img.crossOrigin = 'anonymous'; // a logo without CORS stays out instead of breaking the recording
            img.decoding = 'async';
            img.src = logo.src;
            images.set(logo.src, img);
            if (images.size > 40) images.delete(images.keys().next().value);
        }
        return img.complete && img.naturalWidth ? img : null;
    }
    const hash = (n) => {
        const x = Math.sin(n * 127.1 + 311.7) * 43758.5453;
        return x - Math.floor(x);
    };
    /** Confetti thrown out from behind the logo as it arrives (the same for everyone: from the stage clock). */
    function confetti(g, cx, cy, local, size) {
        if (local < 0 || local > 1.6) return;
        const cols = ['#ff4d6d', '#ffd60a', '#3a86ff', '#06d6a0', '#ff8fab', '#8338ec', '#ffffff'];
        g.save();
        for (let i = 0; i < 46; i++) {
            const a = hash(i + 1) * Math.PI * 2, v = size * (1.1 + hash(i + 2) * 1.6);
            const tt = local, k = 1 - Math.exp(-tt * 3);
            const x = cx + Math.cos(a) * v * k, y = cy + Math.sin(a) * v * k + tt * tt * size * 0.9;
            g.globalAlpha = Math.max(0, 1 - tt / 1.6);
            g.translate(x, y);
            g.rotate(tt * (4 + hash(i + 3) * 8) + i);
            g.scale(Math.cos(tt * 9 + i), 1);
            g.fillStyle = cols[i % cols.length];
            const r = size * 0.05 * (0.7 + hash(i + 4) * 0.6);
            g.fillRect(-r, -r * 0.6, r * 2, r * 1.2);
            g.setTransform(1, 0, 0, 1, 0, 0);
        }
        g.restore();
    }

    /** One logo as a Studio item (enter, loop, exit) at its spot. */
    function drawOne(g, it, logo, t) {
        const img = imageOf(logo);
        if (!img || !R) return;
        const W = S.W, H = S.H;
        const a = R.anim(it, t, W, H);
        if (a.alpha <= 0.002) return;
        const big = it.pos === 'center';
        const size = (SIZES[it.size] || SIZES.m) * (big ? 1.9 : 1);
        const iw = img.naturalWidth, ih = img.naturalHeight;
        let bw = W * size, bh = bw * ih / iw;
        const maxH = H * size * (big ? 0.8 : 0.95);
        if (bh > maxH) {
            bh = maxH;
            bw = bh * iw / ih;
        }
        const text = String(it.label || '').trim();
        const px = Math.max(10, H * (big ? 0.03 : 0.021));
        const pad = it.card ? Math.round(Math.min(bw, bh) * 0.12 + H * 0.014) : 0;
        g.save();
        g.font = S.font(800, px);
        const tw = text ? g.measureText(text.toUpperCase()).width : 0;
        g.restore();
        const cw = Math.max(bw, tw) + pad * 2, lh = text ? px * 1.7 : 0, ch = bh + pad * 2 + lh;
        const m = H * 0.04, low = S.scene.banner && S.scene.banner.text ? H * 0.095 : 0;
        const cx = it.pos === 'bl' || it.pos === 'tl' ? m + cw / 2 : it.pos === 'br' || it.pos === 'tr' ? W - m - cw / 2 : W / 2;
        const cy = it.pos === 'tl' || it.pos === 'tr' ? m + ch / 2 : it.pos === 'center' ? H / 2 : H - m - low - ch / 2;
        const theme = S.theme().colors || {};
        if (it.burst) confetti(g, cx, cy, t - it.start, Math.max(cw, ch));
        g.save();
        g.globalAlpha *= a.alpha;
        R.withAnim(g, a, cx, cy);
        R.revealClip(g, a, -cw / 2, -ch / 2, cw, ch);
        const fx = [];
        if (a.blur > 0.3) fx.push('blur(' + a.blur.toFixed(1) + 'px)');
        if (a.bright > 0.01) fx.push('brightness(' + (1 + a.bright).toFixed(2) + ')');
        g.filter = fx.length ? fx.join(' ') : 'none';
        if (it.card) {
            g.save();
            g.shadowColor = 'rgba(0,0,0,.35)';
            g.shadowBlur = H * 0.025;
            g.shadowOffsetY = H * 0.006;
            S.rr(g, -cw / 2, -ch / 2, cw, ch, Math.min(cw, ch) * 0.14);
            g.fillStyle = hex(it.cardColor);
            g.fill();
            g.restore();
        }
        let y = -ch / 2 + pad;
        if (text) {
            g.save();
            g.font = S.font(800, px);
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            if (!it.card) {
                g.shadowColor = 'rgba(0,0,0,.6)';
                g.shadowBlur = px * 0.5;
            }
            // on a light card the words take the theme's colour; on a dark or bright one, white or ink, whichever reads
            const card = hex(it.cardColor), light = lightness(card);
            g.fillStyle = !it.card ? '#ffffff' : light > 0.75 ? (lightness(theme.primary) < 0.4 ? theme.primary : '#1c1d16') : light > 0.4 ? '#1c1d16' : '#ffffff';
            g.fillText(text.toUpperCase(), 0, y + px * 0.55, cw - pad);
            g.restore();
            y += lh;
        }
        g.save();
        if (!it.card) {
            g.shadowColor = 'rgba(0,0,0,.45)';
            g.shadowBlur = H * 0.02;
        }
        g.drawImage(img, -bw / 2, y, bw, bh);
        g.restore();
        g.restore();
    }

    /** The stage's frame (meet-stage.js S.render): the sponsor on screen, or each one in turn. */
    S.drawSponsor = function (g, t) {
        const sp = S.scene.sponsor;
        if (!sp || !R || !Array.isArray(sp.ids) || !sp.ids.length) return;
        if (t > R.end(sp) + 0.05) return;
        const byId = new Map(logos().map((l) => [l.id, l]));
        const list = sp.ids.map((id) => byId.get(id)).filter(Boolean);
        if (!list.length) return;
        if (list.length === 1) {
            drawOne(g, sp, list[0], t);
            return;
        }
        // taking turns: each logo gets its own entrance and exit; hiding ends the one showing
        const every = clamp(Number(sp.every) || 8, 3, 60);
        const local = Math.max(0, t - sp.start), i = Math.floor(local / every);
        const segStart = sp.start + i * every;
        const hideAt = R.end(sp);
        const seg = Object.assign({}, sp, { start: segStart, in: 0, out: Math.min(every, hideAt - segStart), burst: sp.burst && i === 0 });
        drawOne(g, seg, list[i % list.length], t);
    };

    // ------------------------------------------------------------------
    // Showing and hiding (hosts)
    // ------------------------------------------------------------------

    function show(ids) {
        const o = set();
        const t = Meet.stageT();
        Meet.editScene((sc) => {
            sc.sponsor = {
                ids, start: t + 0.05, in: 0, out: 1e6, speed: 1,
                enter: { type: o.enter, dur: 0.9 }, exit: { type: o.exit, dur: 0.7 },
                loop: o.loop && o.loop !== 'none' ? { type: o.loop, speed: 1, amount: 0.8 } : undefined,
                pos: o.pos, size: o.size, card: !!o.card, cardColor: hex(o.cardColor), label: String(o.label || '').slice(0, 40), burst: !!o.burst, every: o.every,
            };
        });
    }
    function hide() {
        if (!on()) return;
        Meet.editScene((sc) => {
            const sp = sc.sponsor;
            if (!sp) return;
            const t = Meet.stageT();
            let end = t + ((sp.exit && sp.exit.dur) || 0.7);
            // taking turns: the logo on screen leaves now, with its exit
            sp.out = Math.max(0.1, end - sp.start);
        });
    }

    // ------------------------------------------------------------------
    // Logos: upload to the library, renew their links, remove
    // ------------------------------------------------------------------

    const canUpload = () => !!(C.ticket && window.Studio && Studio.upload && C.rec && C.rec.mediaLink);
    async function linkFor(mid) {
        const res = await Studio.get(C.rec.mediaLink, { id: mid });
        return res && res.data ? res.data : null;
    }
    async function upload(files) {
        const note = $('mtSpNote');
        for (const file of Array.from(files || []).slice(0, MAX)) {
            if (logos().length >= MAX) {
                Meet.toast('info', 'A room keeps ' + MAX + ' sponsor logos at most. Remove one first.');
                break;
            }
            if (!/^image\//.test(file.type)) {
                Meet.toast('error', file.name + ' is not a picture. Use a PNG, JPG or WebP logo.');
                continue;
            }
            if (note) note.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '… <span id="mtSpPct">0%</span>';
            try {
                const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (p) => {
                    const el = $('mtSpPct');
                    if (el) el.textContent = Math.round(p * 100) + '%';
                });
                const link = await linkFor(m.id);
                if (!link || !link.url) throw new Error('The logo was saved, but its link did not come back. Try again.');
                const name = file.name.replace(/\.[a-z0-9]+$/i, '').replace(/[-_]+/g, ' ').replace(/(^|\s)([a-z])/g, (all, sp, c) => sp + c.toUpperCase()).trim().slice(0, 60) || 'Sponsor';
                Meet.editScene((sc) => {
                    sc.sponsors = Array.isArray(sc.sponsors) ? sc.sponsors : [];
                    sc.sponsors.push({ id: Meet.uid('sp'), n: name, mid: m.id, src: link.url });
                });
            } catch (err) {
                Meet.toast('error', err.message || 'The logo could not be uploaded.');
            }
        }
        if (note) note.textContent = '';
    }
    async function remove(id) {
        const logo = logos().find((l) => l.id === id);
        if (!logo) return;
        const yes = await Meet.ask({ title: 'Remove ' + (logo.n || 'this sponsor') + '?', body: 'The logo leaves this room’s list. It stays in your LemonJuice library.', ok: 'Remove', danger: true });
        if (!yes) return;
        Meet.editScene((sc) => {
            sc.sponsors = (sc.sponsors || []).filter((l) => l.id !== id);
            if (sc.sponsor && Array.isArray(sc.sponsor.ids)) {
                sc.sponsor.ids = sc.sponsor.ids.filter((x) => x !== id);
                if (!sc.sponsor.ids.length) delete sc.sponsor;
            }
        });
    }
    const expiresOf = (url) => {
        const m = /[?&]expires=(\d+)/.exec(String(url || ''));
        return m ? Number(m[1]) * 1000 : 0;
    };
    let renewing = false;
    /** Library links run out after a while: the owner's browser swaps in fresh ones (before showing, and every 10 minutes). */
    async function renew() {
        if (renewing || !canUpload() || !Meet.isHost()) return;
        const soon = Date.now() + 60 * 60 * 1000;
        const stale = logos().filter((l) => l.mid && (!expiresOf(l.src) || expiresOf(l.src) < soon));
        if (!stale.length) return;
        renewing = true;
        try {
            const fresh = new Map();
            for (const l of stale) {
                try {
                    const link = await linkFor(l.mid);
                    if (link && link.url) fresh.set(l.id, link.url);
                } catch (e) { /* gone from the library: left as it is */ }
            }
            if (fresh.size) Meet.editScene((sc) => (sc.sponsors || []).forEach((l) => fresh.has(l.id) && (l.src = fresh.get(l.id))));
        } finally {
            renewing = false;
        }
    }
    setInterval(renew, 10 * 60 * 1000);

    // ------------------------------------------------------------------
    // The Studio panel's "Sponsors" section (meet-ui.js puts it in)
    // ------------------------------------------------------------------

    const SWATCHES = ['#ffffff', '#0f1024', '#f5f1e8', '#ffc928', '#6e5bff', '#ff5c4d', '#18b884', '#1f6feb'];
    function setCardColor(c) {
        c = hex(c);
        Meet.editScene((sc) => {
            sc.sponsorSet = Object.assign({}, DEF, sc.sponsorSet || {});
            sc.sponsorSet.cardColor = c;
            if (sc.sponsor) sc.sponsor.cardColor = c; // the one on screen changes colour at once
        });
        const input = $('mtSpCardColor');
        if (input) input.value = c;
        document.querySelectorAll('[data-sp-swatch]').forEach((b) => b.classList.toggle('is-on', b.dataset.spSwatch === c));
        document.querySelectorAll('#mtSpGrid .mt-sp-logo').forEach((el) => (el.style.background = set().card ? c : '#3e3f33'));
    }
    const opt = (list, cur, dict) => list.map((k) => '<option value="' + esc(k) + '"' + (k === cur ? ' selected' : '') + '>' + esc(dict ? label(dict, k) : k) + '</option>').join('');
    function panel() {
        const o = set();
        const list = logos();
        let h = '<div class="mt-sp-grid" id="mtSpGrid">' + list.map((l) => '<div class="mt-sp-tile" data-sp-id="' + esc(l.id) + '">'
            + '<div class="mt-sp-logo" style="background:' + esc(o.card ? hex(o.cardColor) : '#3e3f33') + '"><img src="' + esc(l.src) + '" alt="' + esc(l.n || 'Sponsor') + '" crossorigin="anonymous" loading="lazy"></div>'
            + '<div class="mt-sp-name" title="' + esc(l.n || '') + '">' + esc(l.n || 'Sponsor') + '</div>'
            + '<div class="mt-sp-acts"><button type="button" class="btn btn-sm btn-primary" data-sp-show="' + esc(l.id) + '"><i class="bx bx-play"></i> Show</button>'
            + '<button type="button" class="mt-icon-btn" data-sp-remove="' + esc(l.id) + '" title="Remove from this room" aria-label="Remove ' + esc(l.n || 'sponsor') + '"><i class="bx bx-trash"></i></button></div></div>').join('')
            + (canUpload() && list.length < MAX ? '<label class="mt-sp-tile mt-sp-add"><i class="bx bx-image-add"></i><span>Add logo</span><input type="file" id="mtSpUpload" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" multiple hidden></label>' : '')
            + '</div>';
        if (!list.length) h += '<div class="small text-secondary mt-1">' + (canUpload() ? 'Add your sponsors’ logos (PNG with a clear background looks best). They stay with this room.' : 'The meeting’s owner adds sponsor logos.') + '</div>';
        h += '<div class="mt-sp-note small text-secondary" id="mtSpNote"></div>';
        h += '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-danger flex-fill" data-sp-hide="1"><i class="bx bx-exit"></i> Hide sponsor</button>'
            + (list.length > 1 ? '<button type="button" class="btn btn-sm btn-outline-light flex-fill" data-sp-all="1"><i class="bx bx-repeat"></i> Show all in turn</button>' : '') + '</div>';
        h += '<div class="mt-sp-live small mt-1" id="mtSpLive"></div>';
        h += '<div class="row g-2 mt-1">'
            + '<div class="col-6"><label class="form-label small" for="mtSpEnter">Comes in</label><select class="form-select form-select-sm" id="mtSpEnter" data-sp-set="enter">' + opt(ENTERS, o.enter, 'ENTER') + '</select></div>'
            + '<div class="col-6"><label class="form-label small" for="mtSpExit">Goes out</label><select class="form-select form-select-sm" id="mtSpExit" data-sp-set="exit">' + opt(EXITS, o.exit, 'EXIT') + '</select></div>'
            + '<div class="col-6"><label class="form-label small" for="mtSpLoop">While showing</label><select class="form-select form-select-sm" id="mtSpLoop" data-sp-set="loop">' + opt(LOOPS, o.loop, 'LOOPS') + '</select></div>'
            + '<div class="col-6"><label class="form-label small" for="mtSpPos">Where</label><select class="form-select form-select-sm" id="mtSpPos" data-sp-set="pos">' + POS.map(([k, l]) => '<option value="' + k + '"' + (k === o.pos ? ' selected' : '') + '>' + l + '</option>').join('') + '</select></div>'
            + '<div class="col-6"><label class="form-label small" for="mtSpSize">Size</label><select class="form-select form-select-sm" id="mtSpSize" data-sp-set="size"><option value="s"' + (o.size === 's' ? ' selected' : '') + '>Small</option><option value="m"' + (o.size === 'm' ? ' selected' : '') + '>Medium</option><option value="l"' + (o.size === 'l' ? ' selected' : '') + '>Large</option></select></div>'
            + '<div class="col-6"><label class="form-label small" for="mtSpEvery">In turn, each for</label><select class="form-select form-select-sm" id="mtSpEvery" data-sp-set="every">' + [5, 8, 12, 20, 30].map((s) => '<option value="' + s + '"' + (Number(o.every) === s ? ' selected' : '') + '>' + s + ' seconds</option>').join('') + '</select></div>'
            + '<div class="col-12"><label class="form-label small" for="mtSpLabel">Words above the logo</label><input class="form-control form-control-sm" id="mtSpLabel" data-sp-set="label" maxlength="40" value="' + esc(o.label || '') + '" placeholder="e.g. Sponsored by, Thanks to, Powered by"></div>'
            + '</div>'
            + '<div class="mt-switches mt-1"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSpCard" data-sp-set="card"' + (o.card ? ' checked' : '') + '><label class="form-check-label" for="mtSpCard">Card behind the logo</label></div>'
            + '<div class="mt-sp-cardrow"><label class="mt-sp-colour" title="Pick any colour"><input type="color" id="mtSpCardColor" data-sp-set="cardColor" value="' + esc(hex(o.cardColor)) + '" aria-label="The card’s colour"><span>Card colour</span></label>'
            + '<span class="mt-sp-swatches">' + SWATCHES.map((c) => '<button type="button" class="mt-sp-swatch' + (hex(o.cardColor) === c ? ' is-on' : '') + '" data-sp-swatch="' + c + '" style="background:' + c + '" title="' + c + '" aria-label="Card colour ' + c + '"></button>').join('') + '</span></div>'
            + '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="mtSpBurst" data-sp-set="burst"' + (o.burst ? ' checked' : '') + '><label class="form-check-label" for="mtSpBurst">Confetti as it comes in</label></div></div>'
            + '<div class="small text-secondary mt-1">The card’s colour changes at once; the other choices apply the next time you show a sponsor.</div>';
        return h;
    }
    let shownSig = null;
    function refresh() {
        // a logo added or removed (here or by another host): the section is drawn again
        const body = document.querySelector('#mtStudio details[data-sec="sponsors"] .mt-sec-body');
        const sig = JSON.stringify(logos().map((l) => [l.id, l.n, l.src]));
        if (body && sig !== shownSig && !(body.contains(document.activeElement) && document.activeElement.type === 'text')) {
            if (shownSig !== null) body.innerHTML = panel();
            shownSig = sig;
        }
        const sp = on();
        const ids = new Set(sp ? sp.ids : []);
        document.querySelectorAll('#mtSpGrid [data-sp-id]').forEach((el) => el.classList.toggle('is-on', ids.has(el.dataset.spId)));
        const hideBtn = document.querySelector('[data-sp-hide]');
        if (hideBtn) hideBtn.disabled = !sp;
        const live = $('mtSpLive');
        if (live) {
            const names = logos().filter((l) => ids.has(l.id)).map((l) => l.n || 'Sponsor');
            live.innerHTML = sp ? '<span class="badge bg-danger me-1">On screen</span>' + esc(names.length > 1 ? names.length + ' sponsors in turn' : names[0] || '') : '';
        }
    }

    document.addEventListener('click', (e) => {
        const t = e.target;
        const showBtn = t.closest('[data-sp-show]');
        if (showBtn) {
            const id = showBtn.dataset.spShow;
            renew().finally(() => show([id]));
            return;
        }
        if (t.closest('[data-sp-all]')) {
            renew().finally(() => show(logos().map((l) => l.id)));
            return;
        }
        if (t.closest('[data-sp-hide]')) {
            hide();
            return;
        }
        const sw = t.closest('[data-sp-swatch]');
        if (sw) {
            setCardColor(sw.dataset.spSwatch);
            return;
        }
        const rm = t.closest('[data-sp-remove]');
        if (rm) remove(rm.dataset.spRemove);
    });
    document.addEventListener('change', (e) => {
        const el = e.target;
        if (el.id === 'mtSpUpload') {
            upload(el.files);
            el.value = '';
            return;
        }
        if (!el.dataset || !el.dataset.spSet) return;
        const key = el.dataset.spSet;
        if (key === 'cardColor') {
            setCardColor(el.value);
            return;
        }
        const val = el.type === 'checkbox' ? el.checked : key === 'every' ? Number(el.value) : el.value;
        Meet.editScene((sc) => {
            sc.sponsorSet = Object.assign({}, DEF, sc.sponsorSet || {});
            sc.sponsorSet[key] = key === 'label' ? String(val).slice(0, 40) : val;
        });
    });
    Meet.on('scene-applied', refresh);
    setInterval(refresh, 1000);

    Meet.sponsors = { panel, refresh, show, hide };
})();
