/*
 * Meetly meeting room: products (window.Meet.products; paid plans). The
 * room's owner shows one of their products on the stage, with its picture,
 * price (and the one before a discount, struck through, with a "−20%"
 * badge), a few words, its code and its button ("Buy now", the owner's
 * words): everyone sees it, it is in the recording and the live video, and
 * people in the meeting can click it (a webinar's audience gets a clickable
 * spot over the video). The link itself is never written on the screen: a
 * live video on Facebook or YouTube, where nobody can click, shows the code
 * to comment. Clicks go through /go/{token}, which counts them with who clicked.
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
 *   product: {id, name, price, was (the price before a discount, struck through), pct: 0|1 (the "−20%" badge),
 *             btn (the words on its button), desc, code, img, url, short, at (stage time it came in), out (it went out),
 *             until (it goes by itself), style: card|banner|tag, look, anim, pos, size,
 *             stock (how many are left, null: not counted), showStock: 0|1, stockAnim (O.BADGE_ANIMS),
 *             sale: {price, until (stage time), after: normal|hide} a limited-time price with its countdown,
 *             box: [x, y, w, h] the live scene's Product box when it came (a pre-recorded webinar's audience)}   one at a time
 *   productLook: {style, look, anim, pos, size, dur, showStock, stockAnim}                   the host's choices for the next one
 *
 * A scene may hold a Product box (Studio › Add a source › Product): the product shows in it, as big as it
 * allows, wherever the host dragged it; without one it takes its spot (pos). Its stock is the account's
 * (/products): the Studio's − and + buttons change it, and so can the Products page or another host (the owner's
 * page looks again every 15 seconds while a counted product is on the screen).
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
    const DEFAULT_LOOK = { style: 'card', look: 'light', anim: 'slide', pos: 'br', size: 'm', dur: 0, showStock: 1, stockAnim: 'pulse' };
    const STOCK_SHOW = [[1, 'Show how many are left'], [0, 'Don’t show it']];
    const SALE_MINS = [[1, '1 minute'], [2, '2 minutes'], [5, '5 minutes'], [10, '10 minutes'], [15, '15 minutes'], [20, '20 minutes'], [30, '30 minutes'], [45, '45 minutes'], [60, '1 hour'], [120, '2 hours']];
    const SALE_AFTER = [['normal', 'Back to the normal price'], ['hide', 'Take the card off']];

    const lookOf = () => Object.assign({}, DEFAULT_LOOK, S.scene.productLook || {});
    const shown = () => {
        const p = S.scene.product;
        const end = p && p.id ? endOf(p) : 0;
        return p && p.id && !(end && Meet.stageT() > end) ? p : null;
    };

    // ------------------------------------------------------------------
    // Drawing (design pixels: a 720-high stage, scaled)
    // ------------------------------------------------------------------

    /** The limited-time price at stage time t: {price, left (seconds), was (the normal price)}, or null. */
    function saleAt(p, t) {
        const s = p && p.sale;
        if (!s || !s.price) return null;
        const left = (Number(s.until) || 0) - t;
        return left > 0 ? { price: String(s.price), left, was: p.price ? String(p.price) : '' } : null;
    }
    P.saleAt = saleAt;
    /** When it leaves the screen by itself (0: it stays): its own time, or the end of a price that takes it off. */
    function endOf(p) {
        const ends = [Number(p.out) || 0, Number(p.until) || 0, p.sale && p.sale.after === 'hide' ? Number(p.sale.until) || 0 : 0].filter((v) => v > 0);
        return ends.length ? Math.min.apply(null, ends) : 0;
    }
    P.endOf = endOf;
    /** 09:58, or 1:02:03 for an hour and more. */
    function clock(sec) {
        sec = Math.max(0, Math.ceil(sec));
        const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
    }
    /** A price as written ("₱1,299") as a number, or null when it is not one (the way the server reads it: Product::amountOf). */
    function amount(text) {
        const d = String(text || '').replace(/,/g, '').replace(/[^0-9.]/g, '');
        return d !== '' && !isNaN(Number(d)) ? Number(d) : null;
    }
    P.amount = amount;
    /**
     * What the card says of the price: now, was (struck through: the price before the discount, or the normal one
     * while a limited-time price runs), off (the "−20%" badge; 0: none) and red (a price that is a deal).
     */
    function priceOf(p, sale) {
        const now = sale ? String(sale.price) : p.price ? String(p.price) : '';
        let was = sale ? String(p.was || p.price || '') : String(p.was || '');
        if (was === now) was = '';
        const a = amount(now), b = amount(was);
        const off = now && was && p.pct !== 0 && a !== null && b !== null && b > a ? Math.max(1, Math.round((b - a) / b * 100)) : 0;
        return { now, was: now ? was : '', off, red: !!(sale || (now && was)) };
    }
    P.priceOf = priceOf;
    const btnText = (p) => String((p && p.btn) || 'Buy now').slice(0, 24);
    const counted = (p) => p.stock !== null && p.stock !== undefined && p.stock !== '' && isFinite(Number(p.stock));
    const soldOut = (p) => counted(p) && Number(p.stock) <= 0;
    const stockText = (n) => (n <= 3 ? 'Only ' + n + ' left!' : n + ' left');
    const SALE_RED = '#e11d48';
    const OFF_BG = '#fde047', OFF_INK = '#0f1024';

    function layout(g, p, k, t) {
        const style = p.style || 'card';
        const hasImg = !!p.img;
        const sale = saleAt(p, t);
        const pr = priceOf(p, sale);
        if (style === 'banner') {
            const w = Math.min(S.W * 0.86 / k, 1040), h = 108;
            return { style, w, h, sale, pr, img: hasImg ? { x: 14, y: 14, d: 80 } : null, tx: hasImg ? 110 : 28 };
        }
        if (style === 'tag') {
            g.font = S.font(800, 22);
            const nameW = Math.min(300, g.measureText(String(p.name || '')).width);
            const btnW = p.url ? buyButton(g, 0, 0, 30, btnText(p), null, false) + 12 : 0;
            const priceW = pr.now ? priceRow(g, 0, 0, 28, pr, null, false) + 8 : 0;
            g.font = S.font(700, 15);
            const codeW = p.code ? g.measureText('Comment ' + p.code).width + 26 : 0;
            const w = (hasImg ? 92 : 24) + Math.max(nameW + btnW, priceW + codeW, sale ? 210 : 0) + 28;
            const h = sale ? 128 : 92;
            return { style, w: Math.max(220, w), h, sale, pr, img: hasImg ? { x: 12, y: Math.round((h - 68) / 2), d: 68 } : null, tx: hasImg ? 92 : 24 };
        }
        // a card: its words in rows (name, price, a few words, the code, the link), as tall as they need
        const w = 540, tx = hasImg ? 196 : 26, maxW = w - tx - 20;
        g.font = S.font(800, 27);
        const lines = O.wrap(g, p.name, maxW, 2);
        const rows = [];
        let y = counted(p) && !soldOut(p) && p.showStock !== 0 ? 22 : 16; // room for the "5 left" badge on the corner
        lines.forEach((text) => {
            rows.push({ kind: 'name', text, y: y + 30 });
            y += 32;
        });
        y += 6;
        if (pr.now) {
            rows.push({ kind: 'price', y });
            y += 42;
        }
        if (sale) {
            rows.push({ kind: 'count', y });
            y += 38;
        }
        if (p.desc && !sale) {
            g.font = S.font(500, 17);
            rows.push({ kind: 'desc', text: O.fit(g, p.desc, maxW), y: y + 14 });
            y += 28;
        }
        if (p.code) {
            rows.push({ kind: 'code', y: y + 2 });
            y += 40;
        }
        // its button (the link itself is never written: people click, or comment the code on a live video)
        if (p.url) {
            rows.push({ kind: 'button', y: y + 6 });
            y += 52;
        }
        const h = Math.max(hasImg ? 196 : 120, y + 14);
        return { style: 'card', w, h, sale, pr, rows, img: hasImg ? { x: 16, y: Math.round((h - 164) / 2), d: 164 } : null, tx };
    }

    function bagIcon(g, x, y, s, colour) {
        g.save();
        g.strokeStyle = colour;
        g.lineWidth = Math.max(1.5, s * 0.13);
        g.lineCap = 'round';
        g.lineJoin = 'round';
        S.rr(g, x + s * 0.1, y + s * 0.34, s * 0.8, s * 0.6, s * 0.12);
        g.stroke();
        g.beginPath();
        g.arc(x + s * 0.5, y + s * 0.34, s * 0.2, Math.PI, 0);
        g.stroke();
        g.restore();
    }
    /** The product's button ("Buy now" with a bag) at (x, y), h high, maxW wide at most: returns its width; paint false: only measures. */
    function buyButton(g, x, y, h, text, Pal, paint, maxW) {
        g.font = S.font(800, h * 0.47);
        const label = maxW ? O.fit(g, text, maxW - h * 1.45) : text;
        const w = g.measureText(label).width + h * 1.45;
        if (!paint) return w;
        const ink = O.inkOn(Pal.ink);
        g.save();
        g.shadowColor = 'rgba(0,0,0,.22)';
        g.shadowBlur = 8;
        g.shadowOffsetY = 2;
        S.rr(g, x, y, w, h, h * 0.3);
        g.fillStyle = Pal.ink;
        g.fill();
        g.restore();
        bagIcon(g, x + h * 0.36, y + h * 0.2, h * 0.56, ink);
        g.fillStyle = ink;
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(label, x + h * 1.03, y + h / 2 + 1);
        return w;
    }
    function clockIcon(g, cx, cy, r, colour, t) {
        g.save();
        g.strokeStyle = colour;
        g.lineWidth = Math.max(1.5, r * 0.22);
        g.lineCap = 'round';
        g.beginPath();
        g.arc(cx, cy, r, 0, Math.PI * 2);
        g.moveTo(cx, cy);
        const a = (t % 60) / 60 * Math.PI * 2 - Math.PI / 2; // the hand goes round once a minute
        g.lineTo(cx + Math.cos(a) * r * 0.7, cy + Math.sin(a) * r * 0.7);
        g.moveTo(cx, cy);
        g.lineTo(cx, cy - r * 0.5);
        g.stroke();
        g.restore();
    }
    /** The normal price, struck through, at (x, y) (its middle): returns its width. */
    function struck(g, x, y, text, colour, px) {
        g.font = S.font(700, px);
        g.fillStyle = colour;
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(text, x, y);
        const w = g.measureText(text).width;
        g.strokeStyle = colour;
        g.lineWidth = Math.max(1.5, px * 0.1);
        g.beginPath();
        g.moveTo(x - 2, y + 1);
        g.lineTo(x + w + 2, y - 1);
        g.stroke();
        return w;
    }
    /**
     * The price row at (x, y), h high: the price (red when it is a deal), the one before struck through and the
     * "−20%" badge. Returns how wide it is; paint false: only measures.
     */
    function priceRow(g, x, y, h, pr, Pal, paint) {
        if (!pr.now) return 0;
        const pf = S.font(800, h * 0.58), sf = S.font(700, h * 0.48), bf = S.font(900, h * 0.44), bh = Math.round(h * 0.76);
        const off = pr.off ? '−' + pr.off + '%' : '';
        if (!paint) {
            g.font = pf;
            let w = g.measureText(pr.now).width + h * 0.9;
            g.font = sf;
            if (pr.was) w += 10 + g.measureText(pr.was).width;
            g.font = bf;
            if (off) w += 8 + g.measureText(off).width + bh * 0.9;
            return w;
        }
        let w = O.pill(g, x, y, h, pr.now, pr.red ? SALE_RED : Pal.pill, pr.red ? '#ffffff' : Pal.onPill, pf);
        if (pr.was) w += 10 + struck(g, x + w + 10, y + h / 2, pr.was, Pal.sub, h * 0.48);
        if (off) w += 8 + O.pill(g, x + w + 8, y + (h - bh) / 2, bh, off, OFF_BG, OFF_INK, bf);
        return w;
    }
    /** "Ends in 09:58" with a clock: red and blinking in its last 10 seconds. */
    function countdown(g, x, y, h, L, Pal, t, maxW) {
        const left = L.sale.left;
        const last = left <= 10;
        const blink = last && Math.floor(t * 2) % 2 === 0;
        const text = 'Ends in ' + clock(left);
        g.font = S.font(800, h * 0.52);
        const w = Math.min(maxW || 1e4, g.measureText(text).width + h * 1.5);
        S.rr(g, x, y, w, h, h / 2);
        g.fillStyle = last ? (blink ? SALE_RED : '#9f1239') : Pal.soft;
        g.fill();
        const ink = last ? '#ffffff' : SALE_RED;
        clockIcon(g, x + h * 0.55, y + h / 2, h * 0.26, ink, t);
        g.fillStyle = ink;
        g.textAlign = 'left';
        g.textBaseline = 'middle';
        g.fillText(O.fit(g, text, w - h * 1.1), x + h * 0.98, y + h / 2 + 1);
        return w;
    }

    /** One product's card at (0, 0) in design pixels. */
    function drawBody(g, p, L, Pal, local, t) {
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
            const bw = p.url ? buyButton(g, 0, 0, 30, btnText(p), Pal, false, maxW * 0.5) : 0;
            g.font = S.font(800, 22);
            g.fillStyle = Pal.ink;
            g.textAlign = 'left';
            g.textBaseline = 'alphabetic';
            g.fillText(O.fit(g, p.name, maxW - (bw ? bw + 12 : 0)), tx, 40);
            if (bw) buyButton(g, right - bw, 15, 30, btnText(p), Pal, true, maxW * 0.5);
            let x = tx;
            if (L.pr.now) x += priceRow(g, x, 52, 28, L.pr, Pal, true) + 8;
            if (p.code && x + 100 < right) O.pill(g, x, 52, 28, 'Comment ' + p.code, Pal.soft, Pal.ink, S.font(700, 15));
            if (L.sale) countdown(g, tx, 88, 28, L, Pal, t, maxW);
            return;
        }
        if (L.style === 'banner') {
            // on the right: the code (for a live video, where nobody can click) above the button
            const bh = p.code ? 32 : 40;
            const bw = p.url ? buyButton(g, 0, 0, bh, btnText(p), Pal, false, maxW * 0.36) : 0;
            g.font = S.font(800, 22);
            const codeW = p.code ? g.measureText('Comment ' + p.code).width + 30 : 0;
            const pw = priceRow(g, 0, 0, 34, L.pr, Pal, false);
            g.font = S.font(800, 30);
            g.fillStyle = Pal.ink;
            g.textAlign = 'left';
            g.textBaseline = 'alphabetic';
            const nameMax = Math.max(120, Math.min(maxW * 0.58, maxW - Math.max(codeW, bw) - pw - 42));
            const name = O.fit(g, p.name, nameMax);
            g.fillText(name, tx, 48);
            const x = tx + g.measureText(name).width + 14;
            if (L.pr.now) priceRow(g, Math.min(x, tx + nameMax + 14), 24, 34, L.pr, Pal, true);
            if (L.sale) {
                countdown(g, tx, 62, 30, L, Pal, t, maxW * 0.6);
            } else {
                g.font = S.font(500, 18);
                g.fillStyle = Pal.sub;
                g.textAlign = 'left';
                g.textBaseline = 'alphabetic';
                g.fillText(O.fit(g, p.desc || '', maxW * 0.62), tx, 82);
            }
            g.textAlign = 'right';
            if (p.code) {
                g.font = S.font(800, 22);
                const tt = 'Comment ' + p.code;
                const w = g.measureText(tt).width + 30;
                S.rr(g, right - w, 18, w, 38, 19);
                g.fillStyle = Pal.tag;
                g.fill();
                g.fillStyle = Pal.onTag;
                g.textBaseline = 'middle';
                g.fillText(tt, right - 15, 38);
                g.textBaseline = 'alphabetic';
            }
            if (bw) buyButton(g, right - bw, p.code ? 64 : (L.h - bh) / 2, bh, btnText(p), Pal, true, maxW * 0.36);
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
                priceRow(g, tx, r.y, 34, L.pr, Pal, true);
            } else if (r.kind === 'count') {
                countdown(g, tx, r.y, 30, L, Pal, t, maxW);
            } else if (r.kind === 'desc') {
                g.font = S.font(500, 17);
                g.fillStyle = Pal.sub;
                g.fillText(r.text, tx, r.y);
            } else if (r.kind === 'code') {
                g.font = S.font(800, 16);
                O.pill(g, tx, r.y, 30, O.fit(g, 'Comment ' + p.code + ' for the link', maxW - 28), Pal.tag, Pal.onTag, S.font(800, 16));
            } else if (r.kind === 'button') {
                buyButton(g, tx, r.y, 40, btnText(p), Pal, true, maxW);
            }
        }
    }

    // --- how many are left: a badge on the corner, then "Sold out" across the card, in the animation picked

    const stockSeen = new Map(); // product id -> {n, at: stage time this browser saw it change}
    function stockLocal(p, t) {
        const n = soldOut(p) ? 0 : Number(p.stock);
        let s = stockSeen.get(p.id);
        if (!s || s.n !== n) {
            s = { n, at: s ? t : Math.max(t, (Number(p.at) || 0) + 0.65) };
            stockSeen.set(p.id, s);
            if (stockSeen.size > 40) stockSeen.delete(stockSeen.keys().next().value);
        }
        return t - Math.max(s.at, (Number(p.at) || 0) + 0.65);
    }
    function drawStock(g, p, L, Pal, t) {
        if (!counted(p) || p.showStock === 0) return;
        const local = stockLocal(p, t);
        if (local < 0) return;
        const m = O.badgeMotion(p.stockAnim || 'pulse', local);
        if (soldOut(p)) {
            // the card goes quiet, and a stamp across it
            g.save();
            S.rr(g, 0, 0, L.w, L.h, L.style === 'tag' ? 18 : 22);
            g.fillStyle = Pal.ink === '#ffffff' ? 'rgba(10,12,30,0.55)' : 'rgba(255,255,255,0.62)';
            g.globalAlpha *= clamp(local / 0.3, 0, 1);
            g.fill();
            g.restore();
            const fs = Math.min(L.h * 0.34, L.w * 0.13, 64);
            g.save();
            g.font = S.font(900, fs);
            const tw = g.measureText('SOLD OUT').width, bw = tw + fs * 0.9, bh = fs * 1.35;
            g.globalAlpha *= m.alpha;
            g.translate(L.w / 2 + m.dx * bw, L.h / 2 + m.dy * bh);
            g.rotate(-0.2 + m.rot);
            g.scale(m.sx, m.sy);
            if (m.hue) g.filter = 'hue-rotate(' + Math.round(m.hue) + 'deg)';
            if (m.glow) {
                g.shadowColor = 'rgba(225,29,72,' + (0.4 + 0.5 * m.glow).toFixed(2) + ')';
                g.shadowBlur = 10 + 24 * m.glow;
            }
            S.rr(g, -bw / 2, -bh / 2, bw, bh, bh * 0.18);
            g.fillStyle = 'rgba(255,255,255,0.92)';
            g.fill();
            g.shadowBlur = 0;
            g.lineWidth = Math.max(3, fs * 0.09);
            g.strokeStyle = SALE_RED;
            g.stroke();
            g.fillStyle = SALE_RED;
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText('SOLD OUT', 0, fs * 0.05);
            g.restore();
            return;
        }
        const n = Number(p.stock);
        const text = stockText(n);
        const h = L.style === 'banner' ? 30 : 32;
        g.save();
        g.font = S.font(800, h * 0.56);
        const w = g.measureText(text).width + h * 0.95;
        // on the top right corner, half over the edge
        const cx = L.w - w / 2 - (L.style === 'banner' ? 230 : 14), cy = L.style === 'banner' ? -h * 0.15 : -h * 0.22;
        g.globalAlpha *= m.alpha;
        g.translate(cx + m.dx * w, cy + m.dy * h);
        g.rotate(m.rot);
        g.scale(m.sx, m.sy);
        if (m.hue) g.filter = 'hue-rotate(' + Math.round(m.hue) + 'deg)';
        g.shadowColor = m.glow ? 'rgba(245,158,11,' + (0.45 + 0.5 * m.glow).toFixed(2) + ')' : 'rgba(0,0,0,.28)';
        g.shadowBlur = m.glow ? 12 + 22 * m.glow : 10;
        g.shadowOffsetY = m.glow ? 0 : 3;
        S.rr(g, -w / 2, -h / 2, w, h, h / 2);
        g.fillStyle = n <= 3 ? SALE_RED : '#f59e0b';
        g.fill();
        g.shadowBlur = 0;
        g.shadowOffsetY = 0;
        g.fillStyle = '#ffffff';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.fillText(text, 0, 1);
        g.restore();
    }

    // --- where it shows: a Product box the host put in the live scene (dragged in the Studio), else its spot

    /** The live scene's Product box, [x, y, w, h] fractions of the stage, or null. */
    function liveSlot() {
        const SC = Meet.scenes;
        if (!SC || !SC.has || !SC.has(S.scene)) return null;
        const live = SC.live();
        const it = live && (live.items || []).find((x) => x && x.t === 'product' && !x.hide);
        return it ? [it.x, it.y, it.w, it.h] : null;
    }
    P.liveSlot = liveSlot;
    /** The spot a box stands for, for the way it comes in (from the nearer side). */
    function posOfBox(b) {
        const cx = b[0] + b[2] / 2, cy = b[1] + b[3] / 2;
        return (cy < 0.5 ? 't' : 'b') + (cx < 0.4 ? 'l' : cx > 0.6 ? 'r' : 'c');
    }

    /**
     * Paints product p at stage time t: in its box (opts.box, stage pixels [x, y, w, h]) or its spot; opts.still:
     * no coming in or going out (the Studio's preview of a scene). Says where it is: {x, y, w, h, done} or null.
     */
    function paint(g, p, t, opts) {
        opts = opts || {};
        const end = endOf(p);
        if (!opts.still) {
            if (!(t >= (Number(p.at) || 0) - 0.05)) return null;
            if (end && t > end + 0.6) return null;
        }
        const unit = S.H / 720;
        let k = unit * (O.SCALE[p.size] || 1);
        const slotBox = opts.box || null;
        let L = layout(g, p, slotBox ? unit : k, t);
        let pos = O.POS.some(([v]) => v === p.pos) ? p.pos : 'br';
        let at;
        if (slotBox) {
            // as big as its box allows, in the middle of it
            k = clamp(Math.min(slotBox[2] / L.w, slotBox[3] / L.h), 0.15 * unit, 4 * unit);
            L = layout(g, p, k, t);
            k = clamp(Math.min(slotBox[2] / L.w, slotBox[3] / L.h), 0.15 * unit, 4 * unit);
            at = { x: slotBox[0] + (slotBox[2] - L.w * k) / 2, y: slotBox[1] + (slotBox[3] - L.h * k) / 2 };
            pos = posOfBox([slotBox[0] / S.W, slotBox[1] / S.H, slotBox[2] / S.W, slotBox[3] / S.H]);
        }
        const wPx = L.w * k, hPx = L.h * k;
        if (!at) at = O.place(L.style === 'banner' ? (pos.charAt(0) === 't' ? 'tc' : pos === 'c' ? 'c' : 'bc') : pos, wPx, hPx, unit);
        const local = opts.still ? 2 : t - (Number(p.at) || 0);
        const enter = opts.still ? 1 : clamp(local / 0.65, 0, 1), leave = !opts.still && end ? clamp((t - end) / 0.5, 0, 1) : 0;
        const m = O.motion(p.anim || 'slide', pos, enter, leave);
        g.save();
        g.globalAlpha *= m.alpha;
        g.translate(at.x + wPx / 2 + m.dx * wPx, at.y + hPx / 2 + m.dy * hPx);
        if (m.rot) g.rotate(m.rot);
        g.scale(k * m.sx, k * m.sy);
        g.translate(-L.w / 2, -L.h / 2);
        const Pal = O.palette(p.look);
        drawBody(g, p, L, Pal, local, t);
        drawStock(g, p, L, Pal, t);
        g.restore();
        return { x: at.x, y: at.y, w: wPx, h: hPx, done: enter >= 1 && !leave };
    }
    P.paint = paint;

    let lastBox = null;
    S.drawProduct = function (g, t) {
        const p = S.scene.product;
        S.productHit = null;
        if (!p || !p.id) return;
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        const slot = liveSlot() || (Array.isArray(p.box) && p.box.length === 4 ? p.box.map(Number) : null);
        const r = paint(g, p, t, slot ? { box: [slot[0] * S.W, slot[1] * S.H, slot[2] * S.W, slot[3] * S.H] } : null);
        g.restore();
        if (r && r.done) {
            S.productHit = { x: r.x, y: r.y, w: r.w, h: r.h, url: p.url, id: p.id };
            const box = [r.x / S.W, r.y / S.H, r.w / S.W, r.h / S.H].map((v) => Math.round(v * 1000) / 1000);
            if (!lastBox || box.join() !== lastBox.join()) {
                lastBox = box;
                Meet.emit('product-box'); // a webinar's audience gets the new place (meet-cast.js)
            }
        }
    };

    // --- the Studio: a Product box in a scene marks where the product shows (dragged and sized like any source)

    const SCN = Meet.scenes;
    if (SCN && SCN.register) {
        SCN.register('product', {
            label: 'Product',
            icon: 'bx-shopping-bag',
            add: true,
            waiting: 'the product you show appears here',
            defaults: () => ({ x: 0.6, y: 0.56, w: 0.37, h: 0.36 }),
            draw(g, it, box, ctx) {
                const p = shown();
                if (!p) {
                    ctx.f.missing.add(it.id);
                    return;
                }
                // the live stage draws it on top of everything (S.drawProduct); a scene's preview shows it here
                if (ctx.f.preview) paint(g, p, ctx.t, { box, still: true });
            },
        });
    }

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
        const end = endOf(p);
        return { id: p.id, url: p.url, name: p.name, btn: btnText(p), rect: lastBox, from: toMs(Number(p.at) + 0.65), to: end ? toMs(Number(end)) : null };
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
            spot.innerHTML = '<span><i class="bx bx-shopping-bag"></i> <b></b></span>';
            box.appendChild(spot);
        }
        const words = String(f.btn || 'Buy now');
        if (spot.querySelector('b').textContent !== words) spot.querySelector('b').textContent = words;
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
        spot.title = words + ': ' + (f.name || 'the product') + ' (opens in a new tab)';
        spot.setAttribute('aria-label', spot.title);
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
            + '<div class="mt-offer-txt"><small>Here it is</small><b>' + esc(p.name) + '</b>'
            + (p.price ? '<span class="mt-offer-price">' + esc(p.price) + (p.oldPrice ? ' <s>' + esc(p.oldPrice) + '</s>' : '') + (p.oldPrice && p.off ? ' <em class="mt-offer-off">−' + esc(p.off) + '%</em>' : '') + '</span>' : '')
            + (p.description ? '<p>' + esc(p.description) + '</p>' : '')
            + '<a class="btn btn-primary btn-sm" href="' + esc(p.url) + '" target="_blank" rel="noopener"><i class="bx bx-shopping-bag"></i> ' + esc(p.button || 'Buy now') + '</a></div>';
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

    const r2 = (v) => Math.round(v * 100) / 100;
    /** A limited-time price from the sale form: {price, until, after}, or null when it has no price. */
    function saleFrom(f, t) {
        const price = String((f && f.price) || '').trim().slice(0, 40);
        if (!price) return null;
        const mins = clamp(Number(f.mins) || 10, 1, 24 * 60);
        return { price, until: r2(t + 0.15 + mins * 60), after: f.after === 'hide' ? 'hide' : 'normal' };
    }
    /** On the screen, in the look picked; sale: the row's limited-time price form (optional). */
    function show(id, saleForm) {
        const p = P.list.find((x) => x.id === Number(id));
        if (!p || !Meet.editScene) return;
        const look = lookOf();
        const slot = liveSlot();
        Meet.editScene((sc) => {
            const t = Meet.stageT();
            sc.product = {
                id: p.id, name: String(p.name).slice(0, 120), price: p.price ? String(p.price).slice(0, 40) : '', desc: p.description ? String(p.description).slice(0, 300) : '',
                was: p.oldPrice ? String(p.oldPrice).slice(0, 40) : '', pct: p.showPercent === false ? 0 : 1, btn: String(p.button || 'Buy now').slice(0, 24),
                code: p.code || '', img: p.image || '', url: p.url, short: p.short || '',
                at: r2(t + 0.15), until: look.dur ? r2(t + 0.15 + look.dur) : 0,
                style: look.style, look: look.look, anim: look.anim, pos: look.pos, size: look.size,
                stock: p.stock === null || p.stock === undefined ? null : Number(p.stock), showStock: Number(look.showStock) ? 1 : 0, stockAnim: look.stockAnim,
            };
            const sale = saleFrom(saleForm, t);
            if (sale) sc.product.sale = sale;
            if (slot) sc.product.box = slot.map((v) => Math.round(v * 1000) / 1000);
        });
    }
    /** A limited-time price for the one on the screen now (or the end of it: f null). */
    function setSale(f) {
        Meet.editScene((sc) => {
            if (!sc.product || sc.product.out) return;
            const sale = f ? saleFrom(f, Meet.stageT()) : null;
            if (sale) sc.product.sale = sale;
            else delete sc.product.sale;
        });
    }
    /** How many are left, set on the account (the Studio's − and +): the card on the screen follows at once. */
    async function changeStock(id, change) {
        const p = P.list.find((x) => x.id === Number(id));
        if (!p || !cfg || stockBusy) return;
        stockBusy = true;
        try {
            const d = (await Studio.api('PUT', cfg.one + '/' + p.id + '/stock', { change })).data;
            Object.assign(p, d);
            followStock([d]);
            if (d.stock === 0) Meet.toast('info', p.name + ' is sold out.');
        } catch (e) {
            Meet.toast('error', e.message);
        } finally {
            stockBusy = false;
            render(true);
        }
    }
    let stockBusy = false;
    /** The account's stock, as now: the product on the screen shows the new count. */
    function followStock(list) {
        const on = S.scene.product;
        if (!on || on.out || !Meet.isHost()) return;
        const fresh = list.find((x) => x.id === on.id);
        if (!fresh) return;
        const n = fresh.stock === null || fresh.stock === undefined ? null : Number(fresh.stock);
        if (n !== (on.stock === undefined ? null : on.stock)) Meet.editScene((sc) => sc.product && sc.product.id === fresh.id && (sc.product.stock = n));
    }
    // while a counted product is on the screen, the owner's page looks at the stock again (it may be changed elsewhere)
    setInterval(async () => {
        const on = shown();
        if (!cfg || !P.loaded || !on || on.stock === null || on.stock === undefined || !Meet.isHost() || document.hidden || stockBusy) return;
        try {
            const d = (await Studio.api('GET', cfg.list)).data;
            P.list = d.products || P.list;
            followStock(P.list);
            render(false);
        } catch (e) { /* the next look */ }
    }, 15000);
    function hide() {
        if (!S.scene.product) return;
        Meet.editScene((sc) => {
            if (sc.product && !sc.product.out) sc.product.out = Math.round(Meet.stageT() * 100) / 100;
        });
    }
    function setLook(key, value) {
        const v = key === 'dur' || key === 'showStock' ? Number(value) || 0 : String(value);
        Meet.editScene((sc) => {
            sc.productLook = Object.assign({}, DEFAULT_LOOK, sc.productLook || {}, { [key]: v });
            // the one on screen takes the new look at once
            if (sc.product && !sc.product.out && key !== 'dur') sc.product[key] = v;
        });
    }

    // --- the editor: a picture made small in the browser, then sent with the rest

    let editing = null; // {id|null, name, price, oldPrice, showPercent, description, link, button, code, preview, image, removeImage}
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
            ? { id: p.id, name: p.name, price: p.price || '', oldPrice: p.oldPrice || '', showPercent: p.showPercent !== false, description: p.description || '', link: p.link, button: p.buttonText || '', code: p.code || '', preview: p.image, image: null, removeImage: false }
            : { id: null, name: '', price: '', oldPrice: '', showPercent: true, description: '', link: '', button: '', code: '', preview: null, image: null, removeImage: false };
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
            const body = {
                name: editing.name, price: editing.price, oldPrice: editing.oldPrice, showPercent: !!editing.showPercent, description: editing.description,
                link: editing.link, button: editing.button, code: editing.code, image: editing.image, removeImage: editing.removeImage,
            };
            const d = (await Studio.api(editing.id ? 'PUT' : 'POST', editing.id ? cfg.one + '/' + editing.id : cfg.store, body)).data;
            const i = P.list.findIndex((x) => x.id === d.id);
            if (i >= 0) P.list.splice(i, 1, d);
            else P.list.push(d);
            editing = null;
            Meet.toast('success', 'Product saved.');
            // the one on screen gets its new words and picture
            const on = S.scene.product;
            if (on && on.id === d.id && !on.out) {
                Meet.editScene((sc) => Object.assign(sc.product, {
                    name: d.name, price: d.price || '', was: d.oldPrice || '', pct: d.showPercent === false ? 0 : 1, btn: d.button || 'Buy now',
                    desc: d.description || '', code: d.code || '', img: d.image || '', url: d.url, short: d.short,
                }));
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
            + '<div class="row g-2"><div class="col-6">' + f('price', 'Price', 'e.g. ₱1,299', 40) + '</div><div class="col-6">' + f('oldPrice', 'Before the discount', 'Optional, e.g. ₱1,599', 40) + '</div></div>'
            + '<label class="form-check mt-1 mb-0"><input class="form-check-input" type="checkbox" data-prod-f="showPercent"' + (e.showPercent ? ' checked' : '') + '><span class="form-check-label small">With a discount, show how much it saves (like −20%)</span></label>'
            + '<div class="row g-2"><div class="col-6">' + f('code', 'Code (optional)', 'e.g. SHOES1', 20) + '</div><div class="col-6">' + f('button', 'Its button says', 'Buy now', 24) + '</div></div>'
            + '<div class="small text-secondary mt-1">People here click its button. Whoever types the code in the chat, or in a Facebook or YouTube comment, gets the link.</div>'
            + f('description', 'A few words (optional)', 'e.g. Light, comfy, 5 colours', 300)
            + f('link', 'Link to buy it (people never see it: the button opens it)', 'https://shopee.ph/…', 1000, 'url')
            + '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-primary flex-fill" data-prod="save"' + (busy ? ' disabled' : '') + '>' + (busy ? '<i class="bx bx-loader-alt bx-spin"></i> Saving…' : '<i class="bx bx-check"></i> Save') + '</button>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-prod="cancel">Cancel</button>'
            + (e.id ? '<button type="button" class="btn btn-sm btn-outline-danger" data-prod-del="' + e.id + '" title="Delete it"><i class="bx bx-trash"></i></button>' : '') + '</div></div>';
    }
    let saleOpen = null; // the product whose limited-time price form is open
    const saleForm = { price: '', mins: 10, after: 'normal' };
    function row(p, on, where) {
        const isCounted = p.stock !== null && p.stock !== undefined;
        const live = on ? shown() : null;
        const sale = live ? saleAt(live, Meet.stageT()) : null;
        const joined = Meet.me.status === 'in';
        let h = '<div class="mt-prod' + (on ? ' is-on' : '') + '">'
            + (p.image ? '<img src="' + esc(p.image) + '" alt="">' : '<span class="mt-prod-noimg"><i class="bx bx-shopping-bag"></i></span>')
            + '<button type="button" class="mt-prod-main" data-prod-edit="' + p.id + '" title="Change it"><b>' + esc(p.name) + '</b><small>' + esc([p.price && p.oldPrice ? p.price + ' (was ' + p.oldPrice + (p.off ? ', −' + p.off + '%' : '') + ')' : p.price, p.code ? 'Code ' + p.code : '', isCounted ? (Number(p.stock) === 0 ? 'Sold out' : p.stock + ' left') : '', p.clicks ? p.clicks + (p.clicks === 1 ? ' click' : ' clicks') : ''].filter(Boolean).join(' · ')) + '</small></button>'
            + (on ? '<button type="button" class="btn btn-sm btn-danger" data-prod="hide"><i class="bx bx-hide"></i> Hide</button>'
                : '<button type="button" class="btn btn-sm btn-primary" data-prod-show="' + p.id + '"' + (joined ? '' : ' disabled title="Join first"') + '><i class="bx bx-show"></i> Show</button>') + '</div>';
        if (where === 'lobby') return h;
        // under the row: how many are left (− and +), and a limited-time price
        h += '<div class="mt-prod-tools">';
        if (isCounted) {
            h += '<span class="mt-prod-stock' + (Number(p.stock) === 0 ? ' is-out' : '') + '" data-prod-left="' + p.id + '">' + (Number(p.stock) === 0 ? 'Sold out' : esc(p.stock) + ' left') + '</span>'
                + '<button type="button" class="mt-icon-btn" data-prod-stock="-1" data-id="' + p.id + '" title="One sold: one less left"' + (Number(p.stock) === 0 || stockBusy ? ' disabled' : '') + '><i class="bx bx-minus"></i></button>'
                + '<button type="button" class="mt-icon-btn" data-prod-stock="1" data-id="' + p.id + '" title="One more in stock"' + (stockBusy ? ' disabled' : '') + '><i class="bx bx-plus"></i></button>';
        }
        h += '<span class="mt-prod-gap"></span>';
        if (sale) {
            h += '<span class="mt-prod-sale-on"><i class="bx bx-time-five"></i> ' + esc(sale.price) + ' · <b data-prod-count="' + p.id + '">' + clock(sale.left) + '</b></span>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-prod="endsale" title="Back to the normal price now">End it</button>';
        } else {
            h += '<button type="button" class="btn btn-sm btn-outline-light" data-prod-sale="' + p.id + '"' + (saleOpen === p.id ? ' aria-expanded="true"' : '') + '><i class="bx bx-time-five"></i> Limited-time price</button>';
        }
        h += '</div>';
        if (saleOpen === p.id && !sale) {
            h += '<div class="mt-prod-sale">'
                + '<div class="row g-2"><div class="col-6"><label class="form-label small" for="mtSalePrice' + p.id + '">Sale price</label><input class="form-control form-control-sm" id="mtSalePrice' + p.id + '" data-prod-sale-f="price" maxlength="40" placeholder="e.g. ₱499" value="' + esc(saleForm.price) + '"></div>'
                + '<div class="col-6"><label class="form-label small" for="mtSaleMins' + p.id + '">For</label><select class="form-select form-select-sm" id="mtSaleMins' + p.id + '" data-prod-sale-f="mins">' + O.opts(SALE_MINS, saleForm.mins) + '</select></div>'
                + '<div class="col-12"><label class="form-label small" for="mtSaleAfter' + p.id + '">When the time is up</label><select class="form-select form-select-sm" id="mtSaleAfter' + p.id + '" data-prod-sale-f="after">' + O.opts(SALE_AFTER, saleForm.after) + '</select></div></div>'
                + '<div class="small text-secondary mt-1">The card shows this price, the normal one struck out, and a countdown everyone sees.</div>'
                + '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-primary flex-fill" data-prod-sale-go="' + p.id + '"' + (joined ? '' : ' disabled title="Join first"') + '><i class="bx bx-time-five"></i> ' + (on ? 'Start the price' : 'Show with this price') + '</button>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-prod="salecancel">Cancel</button></div></div>';
        }
        return h;
    }
    // the countdowns in the list go down every second (the panel is drawn again only when something changes)
    setInterval(() => {
        const els = document.querySelectorAll('[data-prod-count]');
        if (!els.length) return;
        const live = shown();
        let over = false;
        for (const el of els) {
            const sale = live && live.id === Number(el.dataset.prodCount) ? saleAt(live, Meet.stageT()) : null;
            if (sale) el.textContent = clock(sale.left);
            else over = true;
        }
        if (over) render(true); // the price ended: its row says so
    }, 1000);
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
        h += '<div class="mt-prod-list">' + (P.list.length ? P.list.map((p) => '<div class="mt-prod-item">' + row(p, on && on.id === p.id, where) + '</div>').join('') : '<div class="small text-secondary">No products yet.</div>') + '</div>'
            + '<div class="d-flex gap-1 mt-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-prod="add"' + (P.list.length >= P.max ? ' disabled' : '') + '><i class="bx bx-plus"></i> Add a product</button>'
            + (cfg.reports ? '<a class="btn btn-sm btn-outline-light" href="' + esc(cfg.reports) + '" target="_blank" rel="noopener" title="Who clicked and who typed a code in this meeting, with charts"><i class="bx bx-bar-chart-alt-2"></i> Reports</a>' : '')
            + '<a class="btn btn-sm btn-outline-light" href="' + esc(cfg.page) + '" target="_blank" rel="noopener" title="All your products, with their clicks"><i class="bx bx-list-ul"></i></a></div>';
        if (where !== 'lobby') {
            h += '<details class="mt-prod-looks mt-2"' + (lookOpen ? ' open' : '') + '><summary class="small">How it looks: ' + esc((STYLES.find(([v]) => v === look.style) || STYLES[0])[1]) + ', ' + esc((O.ANIMS.find(([v]) => v === look.anim) || O.ANIMS[0])[1].toLowerCase()) + '</summary><div class="row g-2 mt-1">'
                + sel('style', 'Style', STYLES, look.style) + sel('look', 'Colours', O.LOOKS, look.look)
                + sel('anim', 'Comes in', O.ANIMS, look.anim) + sel('pos', 'Where', O.POS, look.pos)
                + sel('size', 'Size', O.SIZES, look.size) + sel('dur', 'Stays', DURS, look.dur)
                + sel('showStock', 'How many are left', STOCK_SHOW, look.showStock) + sel('stockAnim', 'Its animation', O.BADGE_ANIMS, look.stockAnim) + '</div>'
                + '<div class="small text-secondary mt-2"><i class="bx bx-move"></i> To put it anywhere, add a <b>Product</b> box to a scene (Scenes › Add a source › Product) and drag it.</div></details>';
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
        const b = e.target.closest('[data-prod], [data-prod-show], [data-prod-edit], [data-prod-del], [data-prod-stock], [data-prod-sale], [data-prod-sale-go]');
        if (!b) return;
        const d = b.dataset;
        if (d.prodStock) changeStock(d.id, Number(d.prodStock));
        else if (d.prodSale) {
            saleOpen = saleOpen === Number(d.prodSale) ? null : Number(d.prodSale);
            render(true);
            setTimeout(() => {
                const el = document.getElementById('mtSalePrice' + d.prodSale);
                if (el) el.focus();
            }, 30);
        } else if (d.prodSaleGo) {
            if (!String(saleForm.price || '').trim()) {
                Meet.toast('info', 'Type the sale price first.');
                return;
            }
            const on = shown();
            if (on && on.id === Number(d.prodSaleGo)) setSale(saleForm);
            else show(d.prodSaleGo, saleForm);
            saleOpen = null;
            render(true);
        } else if (d.prod === 'endsale') {
            setSale(null);
        } else if (d.prod === 'salecancel') {
            saleOpen = null;
            render(true);
        } else if (d.prodShow) show(d.prodShow);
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
        if (k && editing) editing[k] = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
        const f = e.target.dataset && e.target.dataset.prodSaleF;
        if (f) saleForm[f] = f === 'mins' ? Number(e.target.value) || 10 : e.target.value;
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
