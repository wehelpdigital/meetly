/*
 * Meetly meeting room: products (window.Meet.products; paid plans). The
 * room's owner shows one of their products on the stage, with its picture,
 * price, a few words, its code and its short link: everyone sees it, it is
 * in the recording and the live video, and people in the meeting can click
 * it (a webinar's audience gets a clickable spot over the video). Clicks go
 * through /go/{token}, which counts them with who clicked.
 *
 * Anyone who types a product's code in the chat gets its card at the side of
 * their page (the chat's answer brings it: 'product-offer'); a comment on
 * Facebook or YouTube gets the link back on the platform (the server).
 *
 * The products themselves are the account's (/products): added and changed
 * here in Studio › Products, or before the meeting starts (the lobby's
 * "Products to show"). C.products: {list, store, one, page, upgradeUrl} for the owner.
 *
 * The room's stage JSON (meet-stage.js) gains:
 *
 *   product: {id, name, price, desc, code, img, url, short, at (stage time it came in), out (it went out),
 *             until (it goes by itself), style: card|banner|tag, look, anim, pos, size}   one at a time
 *   productLook: {style, look, anim, pos, size, dur}                                         the host's choices for the next one
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const O = Meet.onscreen;
    if (!S || !O) return;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const cfg = C.products || null;

    const P = Meet.products = { list: [], paid: false, loaded: false, max: 100 };
    const STYLES = [['card', 'Card'], ['banner', 'Banner across the bottom'], ['tag', 'Small tag']];
    const DURS = [[0, 'Until I hide it'], [10, '10 seconds'], [15, '15 seconds'], [20, '20 seconds'], [30, '30 seconds'], [60, '1 minute']];
    const DEFAULT_LOOK = { style: 'card', look: 'light', anim: 'slide', pos: 'br', size: 'm', dur: 0 };

    const lookOf = () => Object.assign({}, DEFAULT_LOOK, S.scene.productLook || {});
    const shown = () => {
        const p = S.scene.product;
        return p && p.id && !p.out && !(p.until && Meet.stageT() > p.until) ? p : null;
    };

    // ------------------------------------------------------------------
    // Drawing (design pixels: a 720-high stage, scaled)
    // ------------------------------------------------------------------

    function layout(g, p, k) {
        const style = p.style || 'card';
        const hasImg = !!p.img;
        if (style === 'banner') {
            const w = Math.min(S.W * 0.86 / k, 1040), h = 108;
            return { style, w, h, img: hasImg ? { x: 14, y: 14, d: 80 } : null, tx: hasImg ? 110 : 28 };
        }
        if (style === 'tag') {
            g.font = S.font(800, 22);
            const nameW = Math.min(300, g.measureText(String(p.name || '')).width);
            g.font = S.font(800, 18);
            const priceW = p.price ? g.measureText(String(p.price)).width + 26 : 0;
            const w = (hasImg ? 92 : 24) + Math.max(nameW, priceW + (p.code ? 120 : 0)) + 28;
            return { style, w: Math.max(220, w), h: 92, img: hasImg ? { x: 12, y: 12, d: 68 } : null, tx: hasImg ? 92 : 24 };
        }
        // a card: its words in rows (name, price, a few words, the code, the link), as tall as they need
        const w = 540, tx = hasImg ? 196 : 26, maxW = w - tx - 20;
        g.font = S.font(800, 27);
        const lines = O.wrap(g, p.name, maxW, 2);
        const rows = [];
        let y = 16;
        lines.forEach((text) => {
            rows.push({ kind: 'name', text, y: y + 30 });
            y += 32;
        });
        y += 6;
        if (p.price) {
            rows.push({ kind: 'price', y });
            y += 42;
        }
        if (p.desc) {
            g.font = S.font(500, 17);
            rows.push({ kind: 'desc', text: O.fit(g, p.desc, maxW), y: y + 14 });
            y += 28;
        }
        if (p.code) {
            rows.push({ kind: 'code', y: y + 2 });
            y += 40;
        }
        if (p.short) {
            rows.push({ kind: 'link', y: y + 8 });
            y += 24;
        }
        const h = Math.max(hasImg ? 196 : 120, y + 14);
        return { style: 'card', w, h, rows, img: hasImg ? { x: 16, y: Math.round((h - 164) / 2), d: 164 } : null, tx };
    }

    function linkIcon(g, x, y, s, colour) {
        g.save();
        g.strokeStyle = colour;
        g.lineWidth = Math.max(1.5, s * 0.14);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        g.beginPath();
        g.moveTo(x + s * 0.35, y + s * 0.1);
        g.lineTo(x + s * 0.9, y + s * 0.1);
        g.lineTo(x + s * 0.9, y + s * 0.65);
        g.moveTo(x + s * 0.9, y + s * 0.1);
        g.lineTo(x + s * 0.3, y + s * 0.7);
        g.moveTo(x + s * 0.55, y + s * 0.95);
        g.lineTo(x + s * 0.1, y + s * 0.95);
        g.lineTo(x + s * 0.1, y + s * 0.5);
        g.stroke();
        g.restore();
    }

    /** One product's card at (0, 0) in design pixels. */
    function drawBody(g, p, L, Pal, local) {
        O.panel(g, L.w, L.h, L.style === 'tag' ? 18 : 22, Pal);
        O.sheen(g, L.w, L.h, local);
        if (L.img) {
            const img = O.picture(p.img);
            g.save();
            S.rr(g, L.img.x, L.img.y, L.img.d, L.img.d, L.style === 'banner' ? L.img.d / 2 : 14);
            g.clip();
            if (img) S.drawFit(g, img, L.img.x, L.img.y, L.img.d, L.img.d, 'cover');
            else {
                g.fillStyle = Pal.soft;
                g.fillRect(L.img.x, L.img.y, L.img.d, L.img.d);
            }
            g.restore();
        }
        const tx = L.tx, right = L.w - 20, maxW = right - tx;
        g.textAlign = 'left';
        g.textBaseline = 'alphabetic';
        if (L.style === 'tag') {
            g.font = S.font(800, 22);
            g.fillStyle = Pal.ink;
            g.fillText(O.fit(g, p.name, maxW), tx, 40);
            let x = tx;
            if (p.price) x += O.pill(g, x, 52, 28, String(p.price), Pal.pill, Pal.onPill, S.font(800, 17)) + 8;
            if (p.code) O.pill(g, x, 52, 28, 'Comment ' + p.code, Pal.soft, Pal.ink, S.font(700, 15));
            return;
        }
        if (L.style === 'banner') {
            g.font = S.font(800, 30);
            g.fillStyle = Pal.ink;
            const nameMax = maxW * 0.58;
            const name = O.fit(g, p.name, nameMax);
            g.fillText(name, tx, 48);
            let x = tx + g.measureText(name).width + 14;
            if (p.price) O.pill(g, Math.min(x, tx + nameMax + 14), 24, 34, String(p.price), Pal.pill, Pal.onPill, S.font(800, 20));
            g.font = S.font(500, 18);
            g.fillStyle = Pal.sub;
            g.fillText(O.fit(g, p.desc || '', maxW * 0.62), tx, 82);
            // the code and the link on the right
            g.textAlign = 'right';
            if (p.code) {
                g.font = S.font(800, 22);
                const t = 'Comment ' + p.code;
                const w = g.measureText(t).width + 30;
                S.rr(g, right - w, 18, w, 38, 19);
                g.fillStyle = Pal.tag;
                g.fill();
                g.fillStyle = Pal.onTag;
                g.textBaseline = 'middle';
                g.fillText(t, right - 15, 38);
                g.textBaseline = 'alphabetic';
            }
            g.font = S.font(700, 16);
            g.fillStyle = Pal.sub;
            g.fillText(O.fit(g, p.short || '', maxW * 0.36), right - 22, 86);
            linkIcon(g, right - 16, 72, 16, Pal.sub);
            return;
        }
        // a card: the rows its layout made
        for (const r of L.rows) {
            g.textAlign = 'left';
            g.textBaseline = 'alphabetic';
            if (r.kind === 'name') {
                g.font = S.font(800, 27);
                g.fillStyle = Pal.ink;
                g.fillText(r.text, tx, r.y);
            } else if (r.kind === 'price') {
                O.pill(g, tx, r.y, 34, String(p.price), Pal.pill, Pal.onPill, S.font(800, 20));
            } else if (r.kind === 'desc') {
                g.font = S.font(500, 17);
                g.fillStyle = Pal.sub;
                g.fillText(r.text, tx, r.y);
            } else if (r.kind === 'code') {
                g.font = S.font(800, 16);
                O.pill(g, tx, r.y, 30, O.fit(g, 'Comment ' + p.code + ' for the link', maxW - 28), Pal.tag, Pal.onTag, S.font(800, 16));
            } else if (r.kind === 'link') {
                linkIcon(g, tx, r.y, 14, Pal.sub);
                g.font = S.font(700, 15);
                g.fillStyle = Pal.sub;
                g.textBaseline = 'middle';
                g.fillText(O.fit(g, p.short, maxW - 22), tx + 22, r.y + 7);
            }
        }
    }

    let lastBox = null;
    S.drawProduct = function (g, t) {
        const p = S.scene.product;
        S.productHit = null;
        if (!p || !p.id || !(t >= (Number(p.at) || 0) - 0.05)) return;
        const end = p.out ? Number(p.out) : p.until ? Number(p.until) : 0;
        if (end && t > end + 0.6) return;
        const unit = S.H / 720, k = unit * (O.SCALE[p.size] || 1);
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        const L = layout(g, p, k);
        const pos = O.POS.some(([v]) => v === p.pos) ? p.pos : 'br';
        const wPx = L.w * k, hPx = L.h * k;
        const at = O.place(L.style === 'banner' ? (pos.charAt(0) === 't' ? 'tc' : pos === 'c' ? 'c' : 'bc') : pos, wPx, hPx, unit);
        const local = t - (Number(p.at) || 0);
        const enter = clamp(local / 0.65, 0, 1), leave = end ? clamp((t - end) / 0.5, 0, 1) : 0;
        const m = O.motion(p.anim || 'slide', pos, enter, leave);
        g.globalAlpha = m.alpha;
        g.translate(at.x + wPx / 2 + m.dx * wPx, at.y + hPx / 2 + m.dy * hPx);
        g.scale(k * m.sx, k * m.sy);
        g.translate(-L.w / 2, -L.h / 2);
        drawBody(g, p, L, O.palette(p.look), local);
        g.restore();
        if (enter >= 1 && !leave) {
            S.productHit = { x: at.x, y: at.y, w: wPx, h: hPx, url: p.url, id: p.id };
            const box = [at.x / S.W, at.y / S.H, wPx / S.W, hPx / S.H].map((v) => Math.round(v * 1000) / 1000);
            if (!lastBox || box.join() !== lastBox.join()) {
                lastBox = box;
                Meet.emit('product-box'); // a webinar's audience gets the new place (meet-cast.js)
            }
        }
    };

    // ------------------------------------------------------------------
    // Clicking it: everyone in the meeting (the stage is drawn in every browser)
    // ------------------------------------------------------------------

    const withWho = (url, source) => {
        try {
            const u = new URL(url, location.href);
            u.searchParams.set('s', source);
            u.searchParams.set('r', C.code);
            if (Meet.me && Meet.me.peerId) u.searchParams.set('p', Meet.me.peerId);
            return u.toString();
        } catch (e) {
            return url;
        }
    };
    function onProduct(e) {
        const h = S.productHit;
        if (!h || !S.canvas) return false;
        const b = S.canvas.getBoundingClientRect();
        const x = (e.clientX - b.left) / b.width * S.W, y = (e.clientY - b.top) / b.height * S.H;
        return x >= h.x && x <= h.x + h.w && y >= h.y && y <= h.y + h.h ? h : null;
    }
    function hookStage() {
        const el = document.getElementById('mtStage');
        if (!el || el.dataset.products) return;
        el.dataset.products = '1';
        el.addEventListener('pointerdown', (e) => {
            if (onProduct(e)) e.stopImmediatePropagation(); // not a drag, not a tile's menu
        }, true);
        el.addEventListener('click', (e) => {
            const h = onProduct(e);
            if (!h) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            window.open(withWho(h.url, 'stage'), '_blank', 'noopener');
        }, true);
        el.addEventListener('pointermove', (e) => {
            el.style.cursor = onProduct(e) ? 'pointer' : '';
        });
    }
    hookStage();
    Meet.on('rendered', () => (S.productHit ? hookStage() : null));

    // ------------------------------------------------------------------
    // A webinar's audience: a clickable spot over the video, as late as the video is
    // ------------------------------------------------------------------

    /** What the webinar's feed tells the audience (meet-cast.js): where the card is and when it came. */
    P.feed = function () {
        const p = S.scene.product;
        if (!p || !p.id || !lastBox) return null;
        const t = Meet.stageT(), toMs = (s) => Math.round(Meet.now() - (t - s) * 1000);
        const end = p.out || p.until || 0;
        return { id: p.id, url: p.url, name: p.name, rect: lastBox, from: toMs(Number(p.at) + 0.65), to: end ? toMs(Number(end)) : null };
    };
    let spot = null;
    function watchSpot() {
        const W = Meet.watch;
        const box = document.getElementById('mtWatch');
        const f = W && W.active && W.feed ? W.feed.product : null;
        const video = box && box.querySelector('video');
        if (!f || !video || !video.videoWidth) {
            if (spot) spot.hidden = true;
            return;
        }
        // the video is some seconds behind the stage: what is ahead in its buffer, plus the time a piece takes to arrive
        let behind = 4;
        try {
            if (video.buffered.length) behind = clamp(video.buffered.end(video.buffered.length - 1) - video.currentTime + 2.5, 2, 30);
        } catch (e) { /* not known yet */ }
        const now = Meet.now() - behind * 1000;
        const on = now >= f.from && (!f.to || now < f.to);
        if (!spot) {
            spot = document.createElement('a');
            spot.className = 'mt-product-spot';
            spot.target = '_blank';
            spot.rel = 'noopener';
            spot.innerHTML = '<span><i class="bx bx-link-external"></i> Open</span>';
            box.appendChild(spot);
        }
        spot.hidden = !on;
        if (!on) return;
        // where the picture is inside the player (it keeps its shape: bars around it)
        const vb = video.getBoundingClientRect(), bb = box.getBoundingClientRect();
        const k = Math.min(vb.width / video.videoWidth, vb.height / video.videoHeight);
        const w = video.videoWidth * k, h = video.videoHeight * k;
        const x0 = vb.left - bb.left + (vb.width - w) / 2, y0 = vb.top - bb.top + (vb.height - h) / 2;
        const [rx, ry, rw, rh] = f.rect;
        Object.assign(spot.style, { left: x0 + rx * w + 'px', top: y0 + ry * h + 'px', width: rw * w + 'px', height: rh * h + 'px' });
        spot.href = withWho(f.url, 'watch');
        spot.title = 'Open ' + (f.name || 'the product') + ' in a new tab';
    }
    if (C.webinar) setInterval(watchSpot, 400);

    // ------------------------------------------------------------------
    // Someone typed a code in the chat: its card at the side of their page
    // ------------------------------------------------------------------

    let offerTimer = null;
    Meet.on('product-offer', (p) => {
        if (!p || !p.url) return;
        let el = document.getElementById('mtOffer');
        if (!el) {
            el = document.createElement('aside');
            el.id = 'mtOffer';
            el.className = 'mt-offer';
            el.setAttribute('role', 'status');
            document.body.appendChild(el);
        }
        el.innerHTML = '<button type="button" class="mt-offer-x" aria-label="Close"><i class="bx bx-x"></i></button>'
            + (p.image ? '<img src="' + esc(p.image) + '" alt="">' : '<span class="mt-offer-ic"><i class="bx bx-shopping-bag"></i></span>')
            + '<div class="mt-offer-txt"><small>Here’s your link</small><b>' + esc(p.name) + '</b>' + (p.price ? '<span class="mt-offer-price">' + esc(p.price) + '</span>' : '')
            + (p.description ? '<p>' + esc(p.description) + '</p>' : '')
            + '<a class="btn btn-primary btn-sm" href="' + esc(p.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> Open it</a></div>';
        el.querySelector('.mt-offer-x').onclick = () => el.classList.remove('is-on');
        requestAnimationFrame(() => el.classList.add('is-on'));
        clearTimeout(offerTimer);
        offerTimer = setTimeout(() => el.classList.remove('is-on'), 45000);
    });

    // ------------------------------------------------------------------
    // The owner's products: loaded, shown, hidden, added and changed
    // ------------------------------------------------------------------

    async function load() {
        if (!cfg || !window.Studio) return;
        try {
            const d = (await Studio.api('GET', cfg.list)).data;
            P.list = d.products || [];
            P.paid = !!d.paid;
            P.max = d.max || 100;
        } catch (e) {
            P.error = e.message;
        }
        P.loaded = true;
        render(true);
    }

    function show(id) {
        const p = P.list.find((x) => x.id === Number(id));
        if (!p || !Meet.editScene) return;
        const look = lookOf();
        Meet.editScene((sc) => {
            const t = Meet.stageT();
            sc.product = {
                id: p.id, name: String(p.name).slice(0, 120), price: p.price ? String(p.price).slice(0, 40) : '', desc: p.description ? String(p.description).slice(0, 300) : '',
                code: p.code || '', img: p.image || '', url: p.url, short: p.short || '',
                at: Math.round((t + 0.15) * 100) / 100, until: look.dur ? Math.round((t + 0.15 + look.dur) * 100) / 100 : 0,
                style: look.style, look: look.look, anim: look.anim, pos: look.pos, size: look.size,
            };
        });
    }
    function hide() {
        if (!S.scene.product) return;
        Meet.editScene((sc) => {
            if (sc.product && !sc.product.out) sc.product.out = Math.round(Meet.stageT() * 100) / 100;
        });
    }
    function setLook(key, value) {
        Meet.editScene((sc) => {
            sc.productLook = Object.assign({}, DEFAULT_LOOK, sc.productLook || {}, { [key]: key === 'dur' ? Number(value) || 0 : String(value) });
            // the one on screen takes the new look at once
            if (sc.product && !sc.product.out && key !== 'dur') sc.product[key] = String(value);
        });
    }

    // --- the editor: a picture made small in the browser, then sent with the rest

    let editing = null; // {id|null, name, price, description, link, code, preview, image, removeImage}
    let busy = false;
    async function smallPicture(file) {
        const bmp = await createImageBitmap(file);
        const k = Math.min(1, 800 / Math.max(bmp.width, bmp.height));
        const cv = document.createElement('canvas');
        cv.width = Math.max(1, Math.round(bmp.width * k));
        cv.height = Math.max(1, Math.round(bmp.height * k));
        cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
        bmp.close();
        let url = cv.toDataURL(file.type === 'image/png' ? 'image/png' : 'image/jpeg', 0.86);
        if (url.length > 1900000) url = cv.toDataURL('image/jpeg', 0.8);
        return url;
    }
    function edit(id) {
        const p = id ? P.list.find((x) => x.id === Number(id)) : null;
        editing = p
            ? { id: p.id, name: p.name, price: p.price || '', description: p.description || '', link: p.link, code: p.code || '', preview: p.image, image: null, removeImage: false }
            : { id: null, name: '', price: '', description: '', link: '', code: '', preview: null, image: null, removeImage: false };
        render(true);
        setTimeout(() => {
            const el = document.querySelector('[data-prod-f="name"]');
            if (el) el.focus();
        }, 30);
    }
    async function save() {
        if (!editing || busy) return;
        busy = true;
        render(true);
        try {
            const body = { name: editing.name, price: editing.price, description: editing.description, link: editing.link, code: editing.code, image: editing.image, removeImage: editing.removeImage };
            const d = (await Studio.api(editing.id ? 'PUT' : 'POST', editing.id ? cfg.one + '/' + editing.id : cfg.store, body)).data;
            const i = P.list.findIndex((x) => x.id === d.id);
            if (i >= 0) P.list.splice(i, 1, d);
            else P.list.push(d);
            editing = null;
            Meet.toast('success', 'Product saved.');
            // the one on screen gets its new words and picture
            const on = S.scene.product;
            if (on && on.id === d.id && !on.out) {
                Meet.editScene((sc) => Object.assign(sc.product, { name: d.name, price: d.price || '', desc: d.description || '', code: d.code || '', img: d.image || '', url: d.url, short: d.short }));
            }
        } catch (e) {
            Meet.toast('error', e.message, 'Not saved');
        } finally {
            busy = false;
            render(true);
        }
    }
    async function remove(id) {
        const p = P.list.find((x) => x.id === Number(id));
        if (!p) return;
        if (!(await Meet.ask({ title: 'Delete “' + p.name + '”?', body: 'Its code stops working. Its clicks stay in your reports.', ok: 'Delete', danger: true }))) return;
        try {
            await Studio.api('DELETE', cfg.one + '/' + p.id);
            P.list = P.list.filter((x) => x.id !== p.id);
            if (S.scene.product && S.scene.product.id === p.id) hide();
            editing = null;
            render(true);
        } catch (e) {
            Meet.toast('error', e.message);
        }
    }

    // ------------------------------------------------------------------
    // The panel: Studio › Products, and the lobby's "Products to show"
    // ------------------------------------------------------------------

    const sel = (key, label, list, cur) => '<div class="col-6"><label class="form-label small" for="mtProd' + key + '">' + label + '</label><select class="form-select form-select-sm" id="mtProd' + key + '" data-prod-look="' + key + '">' + O.opts(list, cur) + '</select></div>';
    function editorHtml() {
        const e = editing;
        const f = (key, label, ph, max, type) => '<label class="form-label small mt-2" for="mtProdF' + key + '">' + label + '</label><input class="form-control form-control-sm" id="mtProdF' + key + '" data-prod-f="' + key + '"' + (type ? ' type="' + type + '"' : '') + ' maxlength="' + max + '" value="' + esc(e[key] || '') + '" placeholder="' + esc(ph) + '">';
        return '<div class="mt-prod-ed">'
            + '<div class="mt-prod-pic">' + (e.preview ? '<img src="' + esc(e.preview) + '" alt="">' : '<i class="bx bx-image"></i>') + '<div>'
            + '<label class="btn btn-sm btn-outline-light mb-0"><i class="bx bx-upload"></i> ' + (e.preview ? 'Change the picture' : 'Add a picture') + '<input type="file" data-prod-pic="1" accept="image/png,image/jpeg,image/webp" hidden></label>'
            + (e.preview ? ' <button type="button" class="btn btn-sm btn-outline-light" data-prod="nopic">Remove it</button>' : '') + '</div></div>'
            + f('name', 'Name', 'e.g. Running shoes', 120)
            + '<div class="row g-2"><div class="col-6">' + f('price', 'Price', 'e.g. ₱1,299', 40) + '</div><div class="col-6">' + f('code', 'Code (optional)', 'e.g. SHOES1', 20) + '</div></div>'
            + '<div class="small text-secondary mt-1">Whoever types the code in the chat, or in a Facebook or YouTube comment, gets the link.</div>'
            + f('description', 'A few words (optional)', 'e.g. Light, comfy, 5 colours', 300)
            + f('link', 'Link to buy it', 'https://shopee.ph/…', 1000, 'url')
            + '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-primary flex-fill" data-prod="save"' + (busy ? ' disabled' : '') + '>' + (busy ? '<i class="bx bx-loader-alt bx-spin"></i> Saving…' : '<i class="bx bx-check"></i> Save') + '</button>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-prod="cancel">Cancel</button>'
            + (e.id ? '<button type="button" class="btn btn-sm btn-outline-danger" data-prod-del="' + e.id + '" title="Delete it"><i class="bx bx-trash"></i></button>' : '') + '</div></div>';
    }
    function row(p, on) {
        return '<div class="mt-prod' + (on ? ' is-on' : '') + '">'
            + (p.image ? '<img src="' + esc(p.image) + '" alt="">' : '<span class="mt-prod-noimg"><i class="bx bx-shopping-bag"></i></span>')
            + '<button type="button" class="mt-prod-main" data-prod-edit="' + p.id + '" title="Change it"><b>' + esc(p.name) + '</b><small>' + esc([p.price, p.code ? 'Code ' + p.code : '', p.clicks ? p.clicks + (p.clicks === 1 ? ' click' : ' clicks') : ''].filter(Boolean).join(' · ')) + '</small></button>'
            + (on ? '<button type="button" class="btn btn-sm btn-danger" data-prod="hide"><i class="bx bx-hide"></i> Hide</button>'
                : '<button type="button" class="btn btn-sm btn-primary" data-prod-show="' + p.id + '"' + (Meet.me.status === 'in' ? '' : ' disabled title="Join first"') + '><i class="bx bx-show"></i> Show</button>') + '</div>';
    }
    /** The body (inside: the Studio's section; lobby: the box before joining). */
    function panel(where) {
        if (!cfg) {
            const p = shown();
            return '<div class="small text-secondary">Products are the room owner’s.' + (p ? '</div><div class="mt-prod is-on mt-2"><span class="mt-prod-noimg"><i class="bx bx-shopping-bag"></i></span><span class="mt-prod-main"><b>' + esc(p.name) + '</b><small>On screen now</small></span><button type="button" class="btn btn-sm btn-danger" data-prod="hide">Hide</button></div>' : '</div>');
        }
        if (!P.loaded) return '<div class="small text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading your products…</div>';
        if (!P.paid) {
            return '<div class="mt-note"><i class="bx bx-shopping-bag"></i> Show what you sell, with its price and a link people can click. People who type its code in the chat or a Facebook or YouTube comment get the link. <b>On the Starter plan.</b></div>'
                + '<a class="btn btn-sm btn-primary w-100 mt-2" href="' + esc(cfg.upgradeUrl) + '" target="_blank" rel="noopener"><i class="bx bx-rocket"></i> See the plans</a>';
        }
        if (editing) return editorHtml();
        const on = shown(), look = lookOf();
        let h = where === 'lobby'
            ? '<div class="small text-secondary mb-2">Optional: get them ready now, then show one during the meeting from <b>Studio › Products</b>.</div>'
            : '<div class="small text-secondary mb-2">Show one on the screen: everyone sees it, it is in the recording and the live video, and people here can click it.</div>';
        h += '<div class="mt-prod-list">' + (P.list.length ? P.list.map((p) => row(p, on && on.id === p.id)).join('') : '<div class="small text-secondary">No products yet.</div>') + '</div>'
            + '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-prod="add"' + (P.list.length >= P.max ? ' disabled' : '') + '><i class="bx bx-plus"></i> Add a product</button>'
            + '<a class="btn btn-sm btn-outline-light" href="' + esc(cfg.page) + '" target="_blank" rel="noopener" title="All your products, with their clicks"><i class="bx bx-list-ul"></i></a></div>';
        if (where !== 'lobby') {
            h += '<details class="mt-prod-looks mt-2"' + (lookOpen ? ' open' : '') + '><summary class="small">How it looks: ' + esc((STYLES.find(([v]) => v === look.style) || STYLES[0])[1]) + ', ' + esc((O.ANIMS.find(([v]) => v === look.anim) || O.ANIMS[0])[1].toLowerCase()) + '</summary><div class="row g-2 mt-1">'
                + sel('style', 'Style', STYLES, look.style) + sel('look', 'Colours', O.LOOKS, look.look)
                + sel('anim', 'Comes in', O.ANIMS, look.anim) + sel('pos', 'Where', O.POS, look.pos)
                + sel('size', 'Size', O.SIZES, look.size) + sel('dur', 'Stays', DURS, look.dur) + '</div></details>';
        }
        return h;
    }
    let lookOpen = false;
    document.addEventListener('toggle', (e) => {
        if (e.target.classList && e.target.classList.contains('mt-prod-looks')) lookOpen = e.target.open;
    }, true);

    const bodies = () => Array.from(document.querySelectorAll('#mtStudio details[data-sec="products"] .mt-sec-body, #mtPreProductsBody'));
    let sig = '';
    function render(force) {
        const s = JSON.stringify([P.loaded, P.paid, P.list, editing && editing.id, editing && editing.preview, busy, S.scene.product, S.scene.productLook, Meet.me.status]);
        if (!force && s === sig) return;
        for (const b of bodies()) {
            const a = document.activeElement;
            if (!force && b.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'SELECT')) continue;
            b.innerHTML = panel(b.id === 'mtPreProductsBody' ? 'lobby' : 'studio');
        }
        sig = s;
        lobby();
    }
    P.panel = () => panel('studio');
    P.refresh = () => render(false);
    P.isOn = () => !!shown();
    P.hide = hide;
    // a product came or went (from any host): a webinar's audience hears of it at once (meet-cast.js)
    let productSig = '';
    Meet.on('scene-applied', () => {
        const p = S.scene.product;
        const s = p ? [p.id, p.at, p.out || 0, p.until || 0, p.url].join('|') : '';
        if (s !== productSig) {
            productSig = s;
            if (!s) lastBox = null;
            Meet.emit('product-shown');
        }
        render(false);
    });

    /** Before joining (the owner): "Products to show", folded until opened. */
    function lobby() {
        const form = document.querySelector('#mtPre .mt-pre-form');
        if (!cfg || !form) return;
        let box = document.getElementById('mtPreProducts');
        if (!box) {
            box = document.createElement('details');
            box.id = 'mtPreProducts';
            box.className = 'mt-pre-products';
            box.innerHTML = '<summary><i class="bx bx-shopping-bag"></i> <span>Products to show</span> <em class="mt-hint">optional</em></summary><div id="mtPreProductsBody"></div>';
            const code = form.querySelector('.mt-pre-code');
            form.insertBefore(box, code || null);
            box.addEventListener('toggle', () => {
                if (box.open && !P.loaded) load();
                else render(true);
            });
        }
        const n = P.list.length;
        box.querySelector('summary span').textContent = P.loaded && n ? 'Products to show (' + n + ' ready)' : 'Products to show';
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-prod], [data-prod-show], [data-prod-edit], [data-prod-del]');
        if (!b) return;
        const d = b.dataset;
        if (d.prodShow) show(d.prodShow);
        else if (d.prodEdit) edit(d.prodEdit);
        else if (d.prodDel) remove(d.prodDel);
        else if (d.prod === 'hide') hide();
        else if (d.prod === 'add') edit(null);
        else if (d.prod === 'cancel') {
            editing = null;
            render(true);
        } else if (d.prod === 'save') save();
        else if (d.prod === 'nopic' && editing) {
            editing.preview = null;
            editing.image = null;
            editing.removeImage = true;
            render(true);
        }
    });
    document.addEventListener('input', (e) => {
        const k = e.target.dataset && e.target.dataset.prodF;
        if (k && editing) editing[k] = e.target.value;
    });
    document.addEventListener('change', async (e) => {
        const d = e.target.dataset || {};
        if (d.prodLook) setLook(d.prodLook, e.target.value);
        else if (d.prodPic && editing && e.target.files && e.target.files[0]) {
            const file = e.target.files[0];
            e.target.value = '';
            try {
                editing.image = editing.preview = await smallPicture(file);
                editing.removeImage = false;
                render(true);
            } catch (err) {
                Meet.toast('error', 'That picture could not be opened. Try a JPG or PNG.');
            }
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && e.target.dataset && e.target.dataset.prodF) {
            e.preventDefault();
            save();
        }
    });

    // the Studio's section opens: the list (once); the lobby box is there from the start
    document.addEventListener('toggle', (e) => {
        if (e.target.dataset && e.target.dataset.sec === 'products' && e.target.open) {
            if (!P.loaded) load();
            else render(true);
        }
    }, true);
    if (cfg) {
        lobby();
        if (!C.webinar || C.isOwner) setTimeout(load, 1500); // after the page settled
    }
})();
