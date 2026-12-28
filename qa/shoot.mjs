#!/usr/bin/env node
/**
 * Meetly visual QA harness (Playwright).
 *
 * Visits routes on every device size and theme, saves full-page screenshots and
 * reports what is broken: HTTP errors, console errors, page errors, failed
 * same-origin requests, broken images, horizontal overflow (phones) and
 * elements wider than the viewport. Layout lint (warnings; problems with
 * --strict-layout=1): a box sticking out of / clipped by the box it sits in,
 * short labels cut off with an ellipsis, controls drawn over each other in the
 * same layer, and regions that scroll sideways at desktop width.
 *
 *   node qa/shoot.mjs --base=http://127.0.0.1:8000 --out=storage/app/qa/marketing \
 *        --route=/ --route=/pricing [--routes=qa/routes/marketing.json] \
 *        [--login=email@example.com:password] [--themes=light,dark] \
 *        [--devices=desktop,tablet,phone] [--wait=600] [--full=1] [--segment=8000]
 *
 * Writes <out>/report.json and <out>/report.md; screenshots are
 * <out>/<slug>__<device>__<theme>.png. Exit code 1 when any page has errors.
 * The look (light | dark | system) is the lj_theme cookie for guests and the account's own choice once signed in
 * (App\Support\Theme): each context sets the cookie and, after signing in, saves the theme on the account (POST /theme).
 *
 * Logins: entries of a --routes file may carry "login": "email:password" (shot signed in as that user) or
 * "login": null (shot as a guest); entries without the key, and every --route, use --login (guest when it is
 * not given). Each login gets its own browser context, so one run can mix guests, sellers and admins.
 * --route-logins=0 ignores the per-route keys (every route uses --login, as before). When the same path is
 * listed under two logins, the second one's files are named <slug>--as-<user>__<device>__<theme>.png.
 *
 * Long pages: a full-page shot taller than 16,000 CSS px is saved in vertical parts so nothing is cut off —
 * part 1 keeps the usual file name, the rest are <slug>__<device>__<theme>__part2.png, __part3.png, … Each part
 * is --segment device pixels tall at most (default 8000: 8,000 CSS px on desktop, 4,000 on phones).
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(
    process.argv.slice(2).reduce((acc, a) => {
        const m = a.match(/^--([^=]+)=?(.*)$/);
        if (!m) return acc;
        const [, k, v] = m;
        const existing = acc.find(([key]) => key === k);
        if (k === 'route') {
            if (existing) existing[1].push(v);
            else acc.push([k, [v]]);
        } else acc.push([k, v === '' ? '1' : v]);
        return acc;
    }, []),
);

const base = (args.base || 'http://127.0.0.1:8000').replace(/\/$/, '');
const out = path.resolve(args.out || 'storage/app/qa/run');
const themes = (args.themes || 'light').split(',').filter(Boolean);
const deviceNames = (args.devices || 'desktop,tablet,phone').split(',').filter(Boolean);
const waitMs = Number(args.wait || 600);
// --strict-layout=1 counts layout-lint findings (box sticking out / clipped, short labels cut off, overlapping
// controls, sideways-scrolling regions at desktop width) as problems; by default they are listed as warnings.
const strictLayout = args['strict-layout'] === '1';
// --menus=1 (default with --strict-layout=1): open every visible menu button (aria-haspopup="menu") after the
// screenshot and check the menu opens next to its button and on screen (owner report: ⋯ menus opened far away).
const checkMenus = args.menus ? args.menus === '1' : strictLayout;

/** Open each visible menu trigger and report menus that open away from their button or off screen. */
async function menuFindings(page) {
    const findings = [];
    let triggers;
    try {
        triggers = page.locator('[aria-haspopup="menu"]:visible');
    } catch {
        return findings;
    }
    const count = Math.min(await triggers.count().catch(() => 0), 8);
    for (let i = 0; i < count; i++) {
        try {
            const t = triggers.nth(i);
            await t.scrollIntoViewIfNeeded({ timeout: 2000 });
            const tb = await t.boundingBox();
            if (!tb) continue;
            await t.click({ timeout: 2000 });
            await page.waitForTimeout(350);
            const m = await page.evaluate(() => {
                const el = [...document.querySelectorAll('[popover]')].find((p) => p.matches(':popover-open'));
                if (!el) return null;
                const r = el.getBoundingClientRect();
                return { x: r.x, y: r.y, w: r.width, h: r.height, sheet: el.classList.contains('is-sheet'), vw: document.documentElement.clientWidth, vh: window.innerHeight };
            });
            const label = ((await t.getAttribute('aria-label')) || (await t.innerText().catch(() => '')) || 'menu').replace(/\s+/g, ' ').trim().slice(0, 40);
            if (m && !m.sheet) {
                const gapY = m.y >= tb.y + tb.height / 2 ? m.y - (tb.y + tb.height) : tb.y - (m.y + m.h);
                const gapX = Math.max(0, m.x - (tb.x + tb.width), tb.x - (m.x + m.w));
                if (gapY > 24 || gapY < -4 || gapX > 24) findings.push(`menu opens away from its button: "${label}" (${Math.round(gapX)}px sideways, ${Math.round(gapY)}px vertical)`);
                if (m.x < -1 || m.y < -1 || m.x + m.w > m.vw + 1 || m.y + m.h > m.vh + 1) findings.push(`menu goes off screen: "${label}"`);
            }
            await page.keyboard.press('Escape');
            await page.waitForTimeout(150);
        } catch {
            /* a trigger that navigates or disappears is not a menu problem */
        }
    }
    return [...new Set(findings)].slice(0, 6);
}
const fullPage = args.full !== '0';
// Chromium paints one screenshot bitmap up to ~16k px tall; taller full-page shots are saved in parts.
const SINGLE_SHOT_MAX = 16000;
const segmentDevicePx = Math.max(1000, Number(args.segment || 8000));
const routeLogins = args['route-logins'] !== '0';
const globalLogin = args.login || null;
// Git Bash (MSYS) rewrites a bare "/x" argument into "C:/Program Files/Git/x"; undo that, and accept "x" for "/x".
const normalisePath = (r) => {
    let p = String(r).replace(/^[A-Za-z]:\/Program Files\/Git/i, '');
    if (!p.startsWith('/')) p = '/' + p;
    return p;
};
/** @type {{path: string, login: string|null, name: string|null}[]} */
let routes = (args.route || []).map((p) => ({ path: p, login: globalLogin, name: null }));
if (args.routes) {
    const list = JSON.parse(fs.readFileSync(path.resolve(args.routes), 'utf8'));
    routes = routes.concat(list.map((r) => {
        if (typeof r === 'string') return { path: r, login: globalLogin, name: null };
        const own = routeLogins && Object.prototype.hasOwnProperty.call(r, 'login');
        return { path: r.path, login: own ? (r.login || null) : globalLogin, name: r.name || null };
    }));
}
if (!routes.length) routes = [{ path: '/', login: globalLogin, name: null }];
routes = routes.map((r) => ({ ...r, path: normalisePath(r.path) }));
// The same path under a second login gets its own file names (seller vs empty-state user).
const loginsByPath = new Map();
for (const r of routes) {
    const seen = loginsByPath.get(r.path) || [];
    if (!seen.includes(r.login)) seen.push(r.login);
    loginsByPath.set(r.path, seen);
    r.variant = seen.indexOf(r.login) === 0 ? '' : '--as-' + (r.login ? r.login.split(/[@:]/)[0] : 'guest').replace(/[^a-z0-9]+/gi, '-').slice(0, 24);
}

const DEVICES = {
    desktop: { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 },
    laptop: { viewport: { width: 1280, height: 800 }, deviceScaleFactor: 1 },
    // Opt-in (--devices=…,notebook): the 1024 px breakpoint where the desktop shell first appears.
    notebook: { viewport: { width: 1024, height: 768 }, deviceScaleFactor: 1 },
    tablet: { viewport: { width: 834, height: 1112 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
    phone: { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true },
    small: { viewport: { width: 360, height: 740 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true },
};

fs.mkdirSync(out, { recursive: true });
const slug = (p) => (p.replace(/^\//, '').replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'home').slice(0, 80);

const browser = await chromium.launch(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {});
const report = [];

async function newContext(device, theme, login) {
    const ctx = await browser.newContext({
        ...DEVICES[device],
        colorScheme: theme === 'dark' ? 'dark' : 'light',
        reducedMotion: 'reduce',
    });
    const host = new URL(base).hostname;
    await ctx.addCookies([{ name: 'lj_theme', value: theme, domain: host, path: '/', sameSite: 'Lax' }]);
    // Several agents edit Blade files while QA runs; Vite's HMR socket then reloads every open page mid-shot
    // ("Execution context was destroyed", ERR_ABORTED). QA pages never open the HMR socket (assets still load).
    await ctx.addInitScript(() => {
        const Native = window.WebSocket;
        const isHmr = (protocols) => protocols === 'vite-hmr' || (Array.isArray(protocols) && protocols.includes('vite-hmr'));
        function QaWebSocket(url, protocols) {
            if (isHmr(protocols)) {
                return { readyState: 0, url: String(url), protocol: 'vite-hmr', send() {}, close() {}, addEventListener() {}, removeEventListener() {}, dispatchEvent() { return true; } };
            }
            return protocols === undefined ? new Native(url) : new Native(url, protocols);
        }
        QaWebSocket.prototype = Native.prototype;
        Object.assign(QaWebSocket, { CONNECTING: 0, OPEN: 1, CLOSING: 2, CLOSED: 3 });
        window.WebSocket = QaWebSocket;
    });
    if (login) {
        const [email, ...rest] = login.split(':');
        const password = rest.join(':');
        const page = await ctx.newPage();
        await page.goto(base + '/login', { waitUntil: 'networkidle' });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', password);
        await Promise.all([
            page.waitForLoadState('networkidle'),
            page.locator('form button[type="submit"]').first().click(),
        ]);
        // the account's own choice wins over the cookie: save this run's look on it
        await page.evaluate(async (t) => {
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
            await fetch('/theme', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ theme: t }) });
        }, theme);
        await page.close();
    }
    return ctx;
}

/**
 * Save the screenshot: one full-page image, or — for a page taller than SINGLE_SHOT_MAX CSS px — consecutive
 * vertical parts (clipped full-page captures) so the whole page is on disk. Returns the saved paths in order.
 */
async function saveScreenshots(page, name, device, theme) {
    const first = path.join(out, `${name}__${device}__${theme}.png`);
    // Stale parts of an earlier, longer render of this page would read as part of this one.
    const stale = new RegExp(`^${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}__${device}__${theme}__part\\d+\\.png$`);
    for (const f of fs.readdirSync(out)) if (stale.test(f)) fs.rmSync(path.join(out, f), { force: true });
    const height = fullPage ? await page.evaluate(() => document.documentElement.scrollHeight).catch(() => 0) : 0;
    if (!fullPage || height < SINGLE_SHOT_MAX) {
        await page.screenshot({ path: first, fullPage });
        return [first];
    }
    const width = await page.evaluate(() => document.documentElement.clientWidth);
    const step = Math.floor(segmentDevicePx / (DEVICES[device].deviceScaleFactor || 1));
    const files = [];
    for (let y = 0, part = 1; y < height; y += step, part++) {
        const file = part === 1 ? first : path.join(out, `${name}__${device}__${theme}__part${part}.png`);
        await page.screenshot({ path: file, fullPage: true, clip: { x: 0, y, width, height: Math.min(step, height - y) } });
        files.push(file);
    }
    return files;
}

for (const device of deviceNames) {
    if (!DEVICES[device]) { console.error('Unknown device ' + device); continue; }
    for (const theme of themes) {
        // One context per login (guest = null), opened when its first route comes up, so routes keep their order.
        const contexts = new Map();
        for (const { path: route, login, name, variant } of routes) {
            if (!contexts.has(login)) contexts.set(login, await newContext(device, theme, login));
            const page = await contexts.get(login).newPage();
            const entry = { route, device, theme, status: null, errors: [], warnings: [] };
            if (name) entry.name = name;
            if (login !== globalLogin) entry.login = login ? login.split(':')[0] : 'guest';
            page.on('console', (msg) => {
                if (msg.type() === 'error') entry.errors.push('console: ' + msg.text().slice(0, 300));
            });
            page.on('pageerror', (err) => entry.errors.push('pageerror: ' + String(err.message || err).slice(0, 300)));
            page.on('response', (res) => {
                const url = res.url();
                if (url.startsWith(base) && res.status() >= 400 && !url.includes('/favicon')) {
                    entry.errors.push(`http ${res.status()}: ${url.replace(base, '')}`);
                }
            });
            page.on('requestfailed', (req) => {
                const url = req.url();
                if (url.startsWith(base)) entry.errors.push('failed: ' + url.replace(base, '') + ' ' + (req.failure()?.errorText || ''));
            });
            try {
                const res = await page.goto(base + route, { waitUntil: 'networkidle', timeout: 45000 });
                entry.status = res ? res.status() : null;
                await page.waitForTimeout(waitMs);
                // Scroll through the page so lazy sections (x-ui.lazy widgets, images) load, then back to the top.
                await page.evaluate(async () => {
                    const step = Math.max(200, Math.round(window.innerHeight * 0.8));
                    for (let y = 0; y < document.documentElement.scrollHeight; y += step) {
                        window.scrollTo(0, y);
                        await new Promise((r) => setTimeout(r, 120));
                    }
                    window.scrollTo(0, 0);
                }).catch(() => {});
                await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
                await page.waitForTimeout(250);
                const checks = await page.evaluate(() => {
                    const vw = document.documentElement.clientWidth;
                    const overflowX = document.documentElement.scrollWidth > vw + 1;
                    const wide = [];
                    if (overflowX) {
                        for (const el of document.querySelectorAll('body *')) {
                            const r = el.getBoundingClientRect();
                            if (r.right > vw + 1 && r.width > 0 && getComputedStyle(el).position !== 'fixed') {
                                wide.push((el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '')).slice(0, 120));
                                if (wide.length >= 5) break;
                            }
                        }
                    }
                    const brokenImages = [...document.images]
                        .filter((img) => img.complete && img.naturalWidth === 0 && img.getAttribute('src'))
                        .map((img) => img.getAttribute('src').slice(0, 160));

                    // Layout lint: defects a page-level overflow check cannot see (owner reports, 2026-11-09).
                    const layout = [];
                    const tag = (el) => (el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '')).slice(0, 70);
                    const words = (el) => (el.innerText || el.value || el.getAttribute('aria-label') || el.getAttribute('title') || '').trim().replace(/\s+/g, ' ').slice(0, 32);
                    // The part of an element the user can actually see: its box cut by every ancestor that clips
                    // (overflow other than visible — scrolling sidebars, carousels, cards with overflow hidden).
                    const shown = (el) => {
                        // Not rendered at all (inside a closed <details>, content-visibility, display:none ancestors).
                        if (el.checkVisibility && !el.checkVisibility()) return null;
                        const b = el.getBoundingClientRect();
                        if (b.width < 2 || b.height < 2) return null;
                        const cs = getComputedStyle(el);
                        if (cs.visibility === 'hidden' || Number(cs.opacity) === 0) return null;
                        let r = { left: b.left, right: b.right, top: b.top, bottom: b.bottom };
                        for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
                            const pc = getComputedStyle(p);
                            if (pc.overflowX === 'visible' && pc.overflowY === 'visible') continue;
                            const pr = p.getBoundingClientRect();
                            r = { left: Math.max(r.left, pr.left), right: Math.min(r.right, pr.right), top: Math.max(r.top, pr.top), bottom: Math.min(r.bottom, pr.bottom) };
                            if (r.right - r.left < 2 || r.bottom - r.top < 2) return null;
                        }
                        return { ...r, width: r.right - r.left, height: r.bottom - r.top };
                    };
                    // Positioned layers (sticky bars, fixed tab bars, absolute badges/popovers): stacking between layers is by
                    // design; overlap inside one layer, or a box leaving its box from the same layer, is a defect.
                    const layerCache = new Map();
                    const layerOf = (el) => {
                        if (layerCache.has(el)) return layerCache.get(el);
                        let layer = null;
                        for (let p = el; p && p !== document.body; p = p.parentElement) {
                            const pos = getComputedStyle(p).position;
                            if (pos === 'fixed' || pos === 'absolute' || pos === 'sticky') { layer = p; break; }
                        }
                        layerCache.set(el, layer);
                        return layer;
                    };
                    const floatsBetween = (el, stop) => {
                        for (let p = el; p && p !== stop; p = p.parentElement) {
                            const pos = getComputedStyle(p).position;
                            if (pos === 'fixed' || pos === 'absolute') return true;
                        }
                        return false;
                    };
                    const drawsBox = (el) => {
                        const cs = getComputedStyle(el);
                        if (cs.display === 'inline' || cs.display === 'contents') return false;
                        const bordered = parseFloat(cs.borderLeftWidth) > 0 && parseFloat(cs.borderRightWidth) > 0;
                        const filled = cs.backgroundColor !== 'rgba(0, 0, 0, 0)' && cs.backgroundColor !== 'transparent';
                        return bordered || filled || ['FORM', 'FIELDSET', 'MAIN', 'INPUT', 'SELECT', 'TEXTAREA', 'BUTTON', 'IMG'].includes(el.tagName);
                    };
                    const push = (kind, msg) => {
                        const n = layout.filter((m) => m.startsWith(kind)).length;
                        if (n < 6 && !layout.includes(kind + msg)) layout.push(kind + msg);
                    };
                    const all = [...document.querySelectorAll('body *')].slice(0, 6000);
                    // 1) A box that sticks out of the box it sits in (the /register fieldset bug), or is clipped by it.
                    for (const el of all) {
                        if (!drawsBox(el)) continue;
                        const r = shown(el);
                        if (!r) continue;
                        for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
                            const cs = getComputedStyle(p);
                            if (cs.overflowX === 'auto' || cs.overflowX === 'scroll') break; // a scroller: see 1b
                            if (!drawsBox(p)) continue;
                            if (floatsBetween(el, p)) break;
                            const pr = p.getBoundingClientRect();
                            const raw = el.getBoundingClientRect(); // unclipped, so a box cut off by its parent still counts
                            const out = Math.max(raw.right - pr.right, pr.left - raw.left);
                            if (out > 2) push(cs.overflowX === 'hidden' || cs.overflowX === 'clip' ? 'clipped by its box: ' : 'sticks out of its box: ', `${tag(el)} "${words(el)}" by ${Math.round(out)}px in ${tag(p)}`);
                            break;
                        }
                    }
                    // 1b) Regions that scroll sideways on a desktop-sized screen (a table whose last columns hide).
                    if (vw >= 1200) {
                        for (const el of all) {
                            const cs = getComputedStyle(el);
                            if ((cs.overflowX === 'auto' || cs.overflowX === 'scroll') && el.clientWidth > 300 && el.scrollWidth > el.clientWidth + 8 && shown(el)) {
                                push('scrolls sideways at desktop width: ', `${tag(el)} (${el.scrollWidth}px of content in ${el.clientWidth}px)`);
                            }
                        }
                    }
                    // 2) Short labels cut off with an ellipsis ("Today" → "T…").
                    for (const el of all) {
                        if (el.children.length > 2) continue;
                        const cs = getComputedStyle(el);
                        if (cs.textOverflow !== 'ellipsis' || el.scrollWidth <= el.clientWidth + 1 || !shown(el)) continue;
                        const t = (el.textContent || '').trim().replace(/\s+/g, ' ');
                        if (t && t.length <= 18) push('label cut off: ', `"${t}" in ${tag(el)}`);
                    }
                    // 3) Controls drawn over each other (the 1024 px top bar bug).
                    const controls = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, [role=button], [role=tab]')]
                        .map((el) => [el, shown(el)])
                        // Links flowing inside text (display: inline) wrap across lines, so their single bounding box
                        // spans both lines and "overlaps" neighbours that the text flow never actually overlaps.
                        .filter(([el, r]) => r && r.top < window.innerHeight * 3 && getComputedStyle(el).display !== 'inline');
                    for (let i = 0; i < controls.length; i++) {
                        for (let j = i + 1; j < controls.length; j++) {
                            const [a, ra] = controls[i];
                            const [b, rb] = controls[j];
                            if (a.contains(b) || b.contains(a) || layerOf(a) !== layerOf(b)) continue;
                            const w = Math.min(ra.right, rb.right) - Math.max(ra.left, rb.left);
                            const h = Math.min(ra.bottom, rb.bottom) - Math.max(ra.top, rb.top);
                            if (w <= 2 || h <= 2) continue;
                            const area = w * h;
                            if (area > 0.15 * Math.min(ra.width * ra.height, rb.width * rb.height)) push('overlapping controls: ', `${tag(a)} "${words(a)}" × ${tag(b)} "${words(b)}"`);
                        }
                    }

                    return {
                        title: document.title,
                        overflowX,
                        wide,
                        brokenImages,
                        layout,
                        height: document.documentElement.scrollHeight,
                        robots: document.querySelector('meta[name="robots"]')?.content || null,
                    };
                });
                entry.title = checks.title;
                entry.robots = checks.robots;
                if (entry.status && entry.status >= 400) entry.errors.push('page status ' + entry.status);
                if (checks.overflowX) entry.errors.push('horizontal overflow: ' + (checks.wide.join(' | ') || 'unknown element'));
                for (const src of checks.brokenImages) entry.errors.push('broken image: ' + src);
                for (const finding of checks.layout) (strictLayout ? entry.errors : entry.warnings).push('layout: ' + finding);
                const shots = await saveScreenshots(page, slug(route) + variant, device, theme);
                entry.screenshot = shots[0];
                if (shots.length > 1) entry.screenshots = shots;
                if (checkMenus && theme === themes[0]) {
                    for (const finding of await menuFindings(page)) (strictLayout ? entry.errors : entry.warnings).push('layout: ' + finding);
                }
            } catch (e) {
                entry.errors.push('exception: ' + String(e.message || e).split('\n')[0]);
            }
            report.push(entry);
            await page.close();
            const mark = entry.errors.length ? 'FAIL' : entry.warnings.length ? 'warn' : 'ok  ';
            const who = entry.login ? ` [${entry.login}]` : '';
            const parts = entry.screenshots ? ` (${entry.screenshots.length} parts)` : '';
            console.log(`${mark} ${device.padEnd(8)} ${theme.padEnd(5)} ${entry.status ?? '---'} ${route}${who}${parts}${entry.errors.length ? '  -> ' + entry.errors[0] : entry.warnings.length ? '  -> ' + entry.warnings[0] : ''}`);
        }
        for (const ctx of contexts.values()) await ctx.close();
    }
}

await browser.close();

fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report, null, 2));
const failing = report.filter((r) => r.errors.length);
const warned = report.filter((r) => r.warnings.length);
const split = report.filter((r) => r.screenshots);
const where = (r) => `${r.device}, ${r.theme}${r.login ? ', ' + r.login : ''}`;
const md = [
    `# QA run ${new Date().toISOString()}`,
    '',
    `Base: ${base} · routes: ${routes.length} · devices: ${deviceNames.join(', ')} · themes: ${themes.join(', ')}${strictLayout ? ' · strict layout' : ''}`,
    '',
    `**${failing.length} of ${report.length} page renders have problems.**`,
    '',
    ...failing.map((r) => `- \`${r.route}\` (${where(r)}): ${r.errors.join('; ')}`),
    ...(warned.length ? ['', `## Layout warnings (${warned.length} renders)`, '', ...warned.map((r) => `- \`${r.route}\` (${where(r)}): ${r.warnings.join('; ')}`)] : []),
    ...(split.length ? ['', `## Long pages saved in parts (${split.length} renders)`, '', ...split.map((r) => `- \`${r.route}\` (${where(r)}): ${r.screenshots.map((f) => path.basename(f)).join(', ')}`)] : []),
].join('\n');
fs.writeFileSync(path.join(out, 'report.md'), md + '\n');
console.log(`\n${failing.length}/${report.length} renders with problems${warned.length ? `, ${warned.length} with layout warnings` : ''}. Report: ${path.join(out, 'report.md')}`);
process.exit(failing.length ? 1 : 0);
