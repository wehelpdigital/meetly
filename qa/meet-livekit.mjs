#!/usr/bin/env node
/**
 * OUT OF DATE since the dynamic engine (Meetly v2): rooms no longer pick LiveKit when they are
 * made; every run starts on direct connections and moves to LiveKit when an 11th person joins a
 * room that uses credits (meet-engine.js). This script needs reworking before it can pass again.
 *
 * Meetly large-room QA (Playwright): a LiveKit room whose server can't be
 * reached. Proves the page side of meet-livekit.js without a LiveKit server:
 *   - a Pro owner can make a large room when LiveKit is set up (the Schedule form);
 *   - the room page loads the LiveKit client (window.LivekitClient) and the
 *     LiveKit adapter (Meet.rtc.engine === 'livekit'), not the direct connections;
 *   - joining fetches an access token (/api/meet/v1/livekit-token) and, as the
 *     server doesn't answer, shows "We couldn’t connect the video" with a Try again
 *     button (after its own retries), on a desktop and a phone;
 *   - chat and the people list still work through the poll;
 *   - no page errors (console errors from the failed connection itself are listed, not failures).
 *
 * The server must run with LiveKit "configured" but pointing nowhere, e.g. (test values, not keys):
 *   LIVEKIT_URL=ws://127.0.0.1:7880 LIVEKIT_API_KEY=qa-key LIVEKIT_API_SECRET=qa-only-not-a-real-secret \
 *     php artisan serve --host=127.0.0.1 --port=8102 --no-reload
 *   node qa/meet-livekit.mjs [--base=http://127.0.0.1:8102] [--login=pro@meetly.test:password]
 *                            [--out=storage/app/qa/meet-livekit]
 * (A real `livekit-server --dev` on 7880 would connect instead: the script then reports "connected".)
 * QA_CHROME=<path to chrome.exe> uses that browser instead of Playwright's bundled one.
 */
import { chromium, devices } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.match(/^--([^=]+)=?(.*)$/)).filter(Boolean).map((m) => [m[1], m[2] === '' ? '1' : m[2]]));
const base = (args.base || 'http://127.0.0.1:8102').replace(/\/$/, '');
const [email, password] = (args.login || 'pro@meetly.test:password').split(':');
const out = path.resolve(args.out || 'storage/app/qa/meet-livekit');
fs.mkdirSync(out, { recursive: true });

const results = [];
const problems = [];
function check(name, ok, detail = null) {
    results.push({ name, ok: !!ok, detail });
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  ' + JSON.stringify(detail) : ''}`);
    if (!ok) problems.push(name);
}
function note(name, detail) {
    results.push({ name, ok: null, detail });
    console.log(`NOTE  ${name}  ${JSON.stringify(detail)}`);
}

const browser = await chromium.launch({
    ...(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {}),
    headless: args.headed !== '1',
    args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'],
});

/** Console errors caused by the unreachable LiveKit server itself (expected here). */
const connectionNoise = /websocket|livekit|7880|could not establish|signal connection|ERR_CONNECTION_REFUSED|Failed to load resource/i;

async function open(label, options) {
    const context = await browser.newContext({ ...options, permissions: ['camera', 'microphone'] });
    const page = await context.newPage();
    const errors = [];
    const expected = [];
    const tokenCalls = [];
    page.on('console', (m) => {
        if (m.type() !== 'error') return;
        (connectionNoise.test(m.text()) ? expected : errors).push(m.text());
    });
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('response', (r) => {
        if (r.url().includes('/api/meet/v1/livekit-token')) tokenCalls.push(r.status());
        if (r.status() >= 500 && r.url().startsWith(base)) errors.push(`HTTP ${r.status()} ${r.url()}`);
    });
    return { label, context, page, errors, expected, tokenCalls };
}

async function shot(who, name) {
    await who.page.screenshot({ path: path.join(out, `${name}.png`) });
}

/** Waits for the adapter to settle: 'failed' (the card is up and its retries are over) or 'connected'. */
async function settle(who, timeoutMs = 60000) {
    const until = Date.now() + timeoutMs;
    let state = null;
    while (Date.now() < until) {
        state = await who.page.evaluate(() => (window.Meet && window.Meet.rtc ? window.Meet.rtc.state : null));
        if (state === 'connected') return state;
        if (state === 'failed') {
            // the adapter retries twice on its own (2.5 s, 5 s): wait until it stops
            await who.page.waitForTimeout(9000);
            const again = await who.page.evaluate(() => window.Meet.rtc.state);
            if (again === 'failed') return again;
        }
        await who.page.waitForTimeout(1000);
    }
    return state;
}

/**
 * Signs in on /login (tries again when the page reloads under us: the Vite dev
 * server reloads pages when files change while the script runs).
 */
async function logIn(page) {
    for (let attempt = 1; ; attempt++) {
        await page.goto(base + '/login', { waitUntil: 'networkidle' });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', password);
        const ok = await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 20000 }), page.click('button[type="submit"]')]).then(() => true, () => false);
        if (ok) return;
        if (attempt >= 3) throw new Error('Could not log in as ' + email + ' (is the demo user seeded?)');
    }
}

const host = await open('host (desktop)', { viewport: { width: 1366, height: 820 } });
const guest = await open('guest (phone)', { ...devices['Pixel 7'] });

try {
    await logIn(host.page);

    // --- a large room from the Schedule form -------------------------------------------
    await host.page.goto(base + '/meetings', { waitUntil: 'networkidle' });
    const offer = await host.page.locator('text=Large rooms:').count();
    check('Meetings page offers large rooms (LiveKit set up, hours left)', offer > 0);
    await host.page.getByRole('button', { name: 'Schedule a meeting' }).first().click();
    await host.page.waitForSelector('#mf-title', { state: 'visible', timeout: 5000 });
    await host.page.fill('#mf-title', 'QA town hall');
    await host.page.check('input[name="engine"][value="livekit"]');
    await shot(host, '01-schedule-large-room');
    await Promise.all([host.page.waitForURL(/\/meetings/, { timeout: 20000 }), host.page.locator('form[action$="/meetings"] button[type="submit"]').last().click()]);
    await host.page.waitForLoadState('networkidle');
    const start = host.page.locator('a[href*="/m/"]', { hasText: 'Start' }).first();
    const roomUrl = new URL(await start.getAttribute('href'), base).href;
    check('The large room was created', /\/m\/[a-z0-9]{10}$/.test(roomUrl), { roomUrl });
    await shot(host, '02-meetings-with-large-room');

    // --- the room page loads LiveKit, not the direct connections ------------------------
    await host.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await host.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    const loaded = await host.page.evaluate(() => ({
        client: typeof window.LivekitClient === 'object' && typeof window.LivekitClient.Room === 'function',
        version: window.LivekitClient && window.LivekitClient.version,
        engine: window.Meet && window.Meet.rtc && window.Meet.rtc.engine,
        large: window.Meet && window.Meet.large,
        configured: window.MEET.livekit && window.MEET.livekit.configured,
    }));
    check('The LiveKit client and adapter are loaded', loaded.client && loaded.engine === 'livekit' && loaded.large === true && loaded.configured === true, loaded);
    await host.page.click('#mtJoinBtn');
    await host.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });

    await guest.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await guest.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await guest.page.fill('#mtName', 'Gina Lopez');
    await guest.page.click('#mtJoinBtn');
    await guest.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });

    for (const who of [host, guest]) {
        const state = await settle(who);
        if (state === 'connected') {
            note(`${who.label}: a LiveKit server answered on the configured URL and the room connected`, { state });
            continue;
        }
        const card = who.page.locator('.mt-lk-state.mt-lk-failed');
        const text = (await card.textContent().catch(() => '')) || '';
        check(`${who.label}: shows “couldn’t connect the video” with Try again`,
            state === 'failed' && (await card.isVisible()) && /couldn.t connect the video/i.test(text) && (await card.locator('[data-lk-retry]').isVisible()),
            { state, text: text.trim().replace(/\s+/g, ' ').slice(0, 200) });
        check(`${who.label}: the access token was handed out`, who.tokenCalls.includes(200), { tokenCalls: who.tokenCalls });
    }
    await shot(host, '03-large-room-failed-desktop');
    await shot(guest, '04-large-room-failed-phone');

    // --- Try again runs another attempt ------------------------------------------------
    const before = host.tokenCalls.length;
    await host.page.locator('[data-lk-retry]').click();
    await host.page.waitForTimeout(2500);
    check('host: Try again asks for a new token and tries again', host.tokenCalls.length > before, { before, after: host.tokenCalls.length });
    await settle(host, 30000);

    // --- the poll still carries chat and people -----------------------------------------
    const people = await host.page.evaluate(() => window.Meet.people ? window.Meet.people.size : null);
    check('host: the people list has both people', people === 2, { people });
    if (!(await host.page.locator('#mtChatInput').isVisible())) await host.page.$eval('#mtChatBtn', (b) => b.click());
    await host.page.fill('#mtChatInput', 'Can you read this?');
    await host.page.press('#mtChatInput', 'Enter');
    if (!(await guest.page.locator('#mtChatInput').isVisible())) await guest.page.$eval('#mtChatBtn', (b) => b.click());
    const chat = await guest.page.locator('#mtChatList', { hasText: 'Can you read this?' }).waitFor({ timeout: 15000 }).then(() => true, () => false);
    check('guest: chat still arrives without the large-room server', chat);
    await shot(guest, '05-large-room-chat-phone');

    for (const who of [host, guest]) {
        check(`${who.label}: no page errors`, who.errors.length === 0, who.errors.length ? who.errors.slice(0, 8) : null);
        if (who.expected.length) note(`${who.label}: console errors from the unreachable server (expected)`, who.expected.slice(0, 4).map((t) => t.slice(0, 120)));
    }

    // the host ends the meeting (the server-side DeleteRoom call fails quietly: nothing to reach)
    await host.page.evaluate(() => window.Meet.api('host', { action: 'end' }).catch(() => null));
} catch (e) {
    check('run finished without an exception', false, { error: String(e && e.stack ? e.stack : e) });
    for (const who of [host, guest]) await shot(who, 'zz-failure-' + who.label.replace(/\W+/g, '-')).catch(() => null);
} finally {
    fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify({ base, at: new Date().toISOString(), results }, null, 2));
    await browser.close();
}

console.log(problems.length ? `\n${problems.length} check(s) failed.` : '\nAll checks passed.');
process.exit(problems.length ? 1 : 0);
