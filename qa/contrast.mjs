#!/usr/bin/env node
/**
 * Contrast audit (Playwright): can every piece of text and every icon be read, in the light and the dark look?
 *
 * For each page it notes every visible text node (its colour, size and weight, the opacity of everything around
 * it) and every icon drawn in currentColor, then hides all text and icons (color: transparent) and takes a picture
 * of the page, one screen at a time. The background behind each line of text is read from those pictures, so
 * gradients, photos, see-through layers and overlapping boxes all count as they really look. A line fails when
 * its contrast with the background (WCAG 2) is under 4.5:1, or 3:1 for large text (24 px, or 18.66 px bold) and
 * icons. Text inside aria-hidden parts, disabled controls and elements marked data-contrast-skip is left out.
 *
 *   node qa/contrast.mjs --base=http://127.0.0.1:8754 --out=<dir> --routes=qa/routes/theme.json \
 *        [--route=/pricing] [--login=email:password] [--themes=light,dark] [--devices=desktop,phone]
 *
 * Routes files hold [{ "path": "/", "login": null | "email:password", "name": "home", "open": "site-menu" }]; "open"
 * names an x-ui.modal window to open first (the phone menu, the account menu) and "js" runs in the page first
 * (Meetly.confirm({...}), Meetly.toast(...)), so what they show is measured. Writes <out>/contrast.json
 * and <out>/contrast.md; exit code 1 when anything fails. The look is set like qa/shoot.mjs does: the lj_theme
 * cookie, and POST /theme once signed in.
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = {};
for (const a of process.argv.slice(2)) {
    const m = a.match(/^--([^=]+)=?(.*)$/);
    if (!m) continue;
    if (m[1] === 'route' || m[1] === 'routes') (args[m[1]] ??= []).push(m[2]);
    else args[m[1]] = m[2] === '' ? '1' : m[2];
}
const base = (args.base || 'http://127.0.0.1:8754').replace(/\/$/, '');
const out = path.resolve(args.out || 'storage/app/qa/contrast');
const themes = (args.themes || 'light,dark').split(',').filter(Boolean);
const deviceNames = (args.devices || 'desktop,phone').split(',').filter(Boolean);
const DEVICES = {
    desktop: { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 },
    phone: { viewport: { width: 390, height: 844 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
};
fs.mkdirSync(out, { recursive: true });

const routes = [];
for (const file of args.routes || []) for (const r of JSON.parse(fs.readFileSync(file, 'utf8'))) routes.push(r);
for (const p of args.route || []) routes.push({ path: p, login: args.login ?? null });
if (!routes.length) routes.push({ path: '/', login: null });

const browser = await chromium.launch(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {});
const host = new URL(base).hostname;

async function context(device, theme, login) {
    const ctx = await browser.newContext({ ...DEVICES[device], colorScheme: theme === 'dark' ? 'dark' : 'light', reducedMotion: 'reduce' });
    await ctx.addCookies([{ name: 'lj_theme', value: theme, domain: host, path: '/', sameSite: 'Lax' }]);
    if (login) {
        const [email, ...rest] = login.split(':');
        const page = await ctx.newPage();
        await page.goto(base + '/login', { waitUntil: 'networkidle' });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', rest.join(':'));
        await Promise.all([page.waitForLoadState('networkidle'), page.locator('form button[type="submit"]').first().click()]);
        await page.evaluate(async (t) => {
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
            await fetch('/theme', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ theme: t }) });
        }, theme);
        await page.close();
    }
    return ctx;
}

/** In the page: every visible text node and icon, with its colour, size and an id on its element. */
function collect() {
    const parse = (c) => {
        const m = c.match(/rgba?\(([^)]+)\)/);
        if (!m) return null;
        const p = m[1].split(/[ ,/]+/).filter(Boolean).map(Number);
        return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1];
    };
    const opacityOf = (el) => {
        let o = 1;
        for (let e = el; e && e.nodeType === 1; e = e.parentElement) o *= Number(getComputedStyle(e).opacity);
        return o;
    };
    const skipped = (el) => el.closest('[aria-hidden="true"], [data-contrast-skip], [inert], :disabled, [aria-disabled="true"], .sr-only, noscript, template, script, style');
    const label = (el) => {
        const parts = [];
        for (let e = el; e && e.nodeType === 1 && parts.length < 4; e = e.parentElement) {
            let s = e.tagName.toLowerCase();
            if (e.id) s += '#' + e.id;
            const cls = (typeof e.className === 'string' ? e.className : e.getAttribute('class') || '').split(/\s+/).filter(Boolean).slice(0, 4);
            if (cls.length) s += '.' + cls.join('.');
            parts.unshift(s);
        }
        return parts.join(' > ');
    };
    const items = [];
    let n = 0;
    const tag = (el) => el.dataset.qaC || (el.dataset.qaC = String(++n));
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let t = walker.nextNode(); t; t = walker.nextNode()) {
        const text = t.nodeValue.replace(/\s+/g, ' ').trim();
        if (!text || !/[\p{L}\p{N}]/u.test(text)) continue;
        const el = t.parentElement;
        if (!el || skipped(el) || !el.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
        const cs = getComputedStyle(el);
        const fill = cs.webkitTextFillColor;
        if (fill && fill !== cs.color && parse(fill)?.[3] === 0) continue; // gradient text
        const color = parse(cs.color);
        if (!color) continue;
        const op = opacityOf(el);
        if (op < 0.15) continue;
        const size = parseFloat(cs.fontSize);
        const weight = Number(cs.fontWeight) || 400;
        items.push({ id: tag(el), node: items.length, kind: 'text', text: text.slice(0, 60), color: [color[0], color[1], color[2], color[3] * op], size, weight, large: size >= 24 || (size >= 18.66 && weight >= 700), where: label(el) });
    }
    for (const svg of document.querySelectorAll('svg')) {
        if (skipped(svg) || !svg.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
        const r = svg.getBoundingClientRect();
        if (r.width < 12 || r.height < 12 || r.width > 64) continue;
        const stroke = svg.getAttribute('stroke'), fillA = svg.getAttribute('fill');
        if (stroke !== 'currentColor' && fillA !== 'currentColor') continue;
        if (svg.closest('a, button') && svg.closest('a, button').textContent.trim()) continue; // the words beside it are checked
        const color = parse(getComputedStyle(svg).color);
        if (!color) continue;
        const op = opacityOf(svg);
        if (op < 0.15) continue;
        items.push({ id: tag(svg), kind: 'icon', text: '[icon ' + (svg.getAttribute('class') || '').split(' ').find((c) => c.startsWith('lucide')) + ']', color: [color[0], color[1], color[2], color[3] * op], size: r.width, weight: 400, large: true, where: label(svg.parentElement || svg) });
    }
    return items;
}

/**
 * In the page: where each item is on the current screen, as up to 15 points spread over each line of it where nothing
 * covers it (a sticky bar, a window, a card laid over it) and no scrolling box around it cuts it off. A line that is
 * mostly hidden is left for the screen where it is in sight.
 */
function boxes(items) {
    const vw = innerWidth, vh = innerHeight;
    const found = [];
    const clipOf = (el) => {
        let box = { left: 0, top: 0, right: vw, bottom: vh };
        for (let e = el.parentElement; e && e !== document.body; e = e.parentElement) {
            const cs = getComputedStyle(e);
            if (cs.overflowX === 'visible' && cs.overflowY === 'visible') continue;
            const r = e.getBoundingClientRect();
            box = { left: Math.max(box.left, r.left), top: Math.max(box.top, r.top), right: Math.min(box.right, r.right), bottom: Math.min(box.bottom, r.bottom) };
        }
        return box;
    };
    const byId = new Map();
    for (const it of items) (byId.get(it.id) || byId.set(it.id, []).get(it.id)).push(it);
    for (const [id, list] of byId) {
        const el = document.querySelector(`[data-qa-c="${id}"]`);
        if (!el) continue;
        const rects = [];
        if (list[0].kind === 'icon') rects.push(el.getBoundingClientRect());
        else {
            for (const child of el.childNodes) {
                if (child.nodeType !== 3 || !child.nodeValue.trim()) continue;
                const range = document.createRange();
                range.selectNodeContents(child);
                for (const r of range.getClientRects()) rects.push(r);
            }
        }
        const clip = clipOf(el);
        for (const r of rects) {
            const x = Math.max(r.left, clip.left), y = Math.max(r.top, clip.top);
            const w = Math.min(r.right, clip.right) - x, h = Math.min(r.bottom, clip.bottom) - y;
            if (w < 2 || h < 4 || w < r.width * 0.5 || h < r.height * 0.6) continue;
            const points = [];
            for (let i = 0; i < 5; i++) for (let j = 0; j < 3; j++) {
                const px = Math.min(vw - 1, x + (w * (i + 0.5)) / 5), py = Math.min(vh - 1, y + (h * (j + 0.5)) / 3);
                const top = document.elementFromPoint(px, py);
                if (top && (top === el || el.contains(top) || top.contains(el))) points.push([Math.round(px), Math.round(py)]);
            }
            if (points.length >= 10) found.push({ id, kind: list[0].kind, points }); // mostly in sight
        }
    }
    return found;
}

const lum = ([r, g, b]) => {
    const f = (v) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
};
const blend = (fg, bg) => [0, 1, 2].map((i) => fg[i] * fg[3] + bg[i] * (1 - fg[3]));
const ratio = (a, b) => {
    const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
    return (x + 0.05) / (y + 0.05);
};

/** Reads pixels from a screenshot in a blank page (no PNG library needed). */
const reader = await browser.newPage();
async function samples(png, list) {
    return reader.evaluate(async ({ data, list }) => {
        const img = new Image();
        img.src = 'data:image/png;base64,' + data;
        await img.decode();
        const c = document.createElement('canvas');
        c.width = img.width; c.height = img.height;
        const g = c.getContext('2d', { willReadFrequently: true });
        g.drawImage(img, 0, 0);
        return list.map((b) => b.points.map(([x, y]) => {
            const d = g.getImageData(Math.min(c.width - 1, x), Math.min(c.height - 1, y), 1, 1).data;
            return [d[0], d[1], d[2]];
        }));
    }, { data: png.toString('base64'), list });
}

const HIDE = `*, *::before, *::after { color: transparent !important; -webkit-text-fill-color: transparent !important; text-shadow: none !important; caret-color: transparent !important; text-decoration-color: transparent !important; }
input::placeholder, textarea::placeholder { color: transparent !important; } * { transition: none !important; animation: none !important; }`;

const results = [];
for (const device of deviceNames) {
    for (const theme of themes) {
        const contexts = new Map();
        for (const r of routes) {
            const login = r.login ?? null;
            if (!contexts.has(login)) contexts.set(login, await context(device, theme, login));
            const page = await contexts.get(login).newPage();
            const entry = { route: r.path + (r.open ? ' (' + r.open + ')' : '') + (r.js ? ' (' + (r.name || 'script') + ')' : ''), name: r.name || r.path, login, device, theme, checked: 0, fails: [] };
            try {
                const resp = await page.goto(base + r.path, { waitUntil: 'networkidle', timeout: 30000 });
                entry.status = resp?.status();
                await page.waitForTimeout(400);
                if (r.open) await page.evaluate((name) => window.dispatchEvent(new CustomEvent('open-modal', { detail: name })), r.open);
                if (r.js) await page.evaluate((code) => { new Function(code)(); }, r.js);
                if (r.open || r.js) await page.waitForTimeout(500);
                const items = await page.evaluate(collect);
                entry.checked = items.length;
                const style = await page.addStyleTag({ content: HIDE });
                const height = await page.evaluate(() => document.documentElement.scrollHeight);
                const vh = DEVICES[device].viewport.height;
                const worst = new Map();
                for (let y = 0; y < height; y += vh - 40) {
                    await page.evaluate((top) => window.scrollTo(0, top), y);
                    await page.waitForTimeout(120);
                    const list = await page.evaluate(boxes, items);
                    if (!list.length) continue;
                    const png = await page.screenshot();
                    const px = await samples(png, list);
                    list.forEach((b, k) => {
                        const it = items.find((i) => i.id === b.id);
                        const need = it.large ? 3 : 4.5;
                        const scores = px[k].map((bg) => ({ bg, c: ratio(blend(it.color, bg), bg) })).sort((p, q) => p.c - q.c);
                        const mid = scores[Math.floor(scores.length / 2)];
                        const prev = worst.get(b.id);
                        if (!prev || mid.c < prev.c) worst.set(b.id, { c: mid.c, bg: mid.bg, min: scores[0].c, need, it });
                    });
                    if (y + vh >= height) break;
                }
                await style.evaluate((s) => s.remove());
                for (const { c, bg, min, need, it } of worst.values()) {
                    if (c < need) {
                        const hex = (v) => '#' + v.slice(0, 3).map((x) => Math.round(x).toString(16).padStart(2, '0')).join('');
                        entry.fails.push({ ratio: Math.round(c * 100) / 100, min: Math.round(min * 100) / 100, need, kind: it.kind, text: it.text, fg: hex(it.color) + (it.color[3] < 1 ? `@${Math.round(it.color[3] * 100)}%` : ''), bg: hex(bg), size: it.size, where: it.where });
                    }
                }
                entry.fails.sort((a, b) => a.ratio - b.ratio);
            } catch (e) {
                entry.error = String(e.message || e).split('\n')[0];
            }
            await page.close();
            results.push(entry);
            console.log(`${entry.fails.length || entry.error ? '✗' : '✓'} ${device.padEnd(7)} ${theme.padEnd(5)} ${entry.status ?? '---'} ${entry.route}${login ? ' as ' + login.split(':')[0] : ''}  ${entry.error || `${entry.fails.length} fail / ${entry.checked}`}`);
        }
        for (const ctx of contexts.values()) await ctx.close();
    }
}
await browser.close();

fs.writeFileSync(path.join(out, 'contrast.json'), JSON.stringify(results, null, 2));
const md = ['# Contrast audit', '', `Base ${base} · ${routes.length} routes · ${deviceNames.join(', ')} · ${themes.join(', ')}`, ''];
for (const theme of themes) {
    const rows = results.filter((r) => r.theme === theme);
    md.push(`- **${theme}**: ${rows.reduce((s, r) => s + r.fails.length, 0)} failing lines on ${rows.filter((r) => r.fails.length).length} of ${rows.length} page views, ${rows.reduce((s, r) => s + r.checked, 0)} checked`);
}
md.push('');
for (const r of results.filter((x) => x.fails.length || x.error)) {
    md.push(`## ${r.route} · ${r.device} · ${r.theme}${r.login ? ' · ' + r.login.split(':')[0] : ''}`);
    if (r.error) md.push(`Error: ${r.error}`);
    for (const f of r.fails.slice(0, 40)) md.push(`- ${f.ratio}:1 (need ${f.need}) ${f.kind} "${f.text}" ${f.fg} on ${f.bg} · ${f.size}px · \`${f.where}\``);
    md.push('');
}
fs.writeFileSync(path.join(out, 'contrast.md'), md.join('\n'));
console.log(md.slice(0, 2 + themes.length + 2).join('\n'));
process.exit(results.some((r) => r.fails.length || r.error) ? 1 : 0);
