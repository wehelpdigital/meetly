#!/usr/bin/env node
/**
 * Meetly meeting-room QA (Playwright): a standard room, browsers connected
 * directly (meet-rtc.js, signalling over /api/meet/v1).
 *
 * Chromium with a fake camera and microphone. The camera is a small .y4m clip
 * this script writes into --out (Chromium's built-in fake camera stops after a
 * moment on some Windows machines; the app then says "Your camera stopped").
 * The host signs in, starts an
 * instant meeting from /meetings and joins; two guests join by the link (one
 * on a phone, portrait; one on a desktop, who comes in with the camera off
 * and turns it on inside: a track added to live connections). Checks, on every page:
 *   - everyone is connected to the two others and their video is playing
 *     (inbound video frames decoded and still increasing, the stage's
 *     <video> elements playing);
 *   - a chat message from the host reaches both guests, and a reply reaches the host;
 *   - the host's screen share starts and reaches a guest (getDisplayMedia; headless
 *     Chromium may refuse it: reported, not a failure, when the browser says no);
 *   - the Studio panel opens;
 *   - no console errors or page errors.
 * Screenshots (desktop and phone) go to --out; read them.
 *
 *   php artisan serve --host=127.0.0.1 --port=8102
 *   node qa/meet-p2p.mjs [--base=http://127.0.0.1:8102] [--login=demo@meetly.test:password]
 *                        [--out=storage/app/qa/meet-p2p] [--headed=1]
 *
 * Writes <out>/report.json; exit code 1 when a check failed. QA_CHROME=<path to chrome.exe> uses that
 * browser instead of Playwright's bundled one (as qa/shoot.mjs does).
 */
import { chromium, devices } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.match(/^--([^=]+)=?(.*)$/)).filter(Boolean).map((m) => [m[1], m[2] === '' ? '1' : m[2]]));
const base = (args.base || 'http://127.0.0.1:8102').replace(/\/$/, '');
const [email, password] = (args.login || 'demo@meetly.test:password').split(':');
const out = path.resolve(args.out || 'storage/app/qa/meet-p2p');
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

/** A moving test picture for the fake camera (YUV4MPEG2, 640x360, 4 s loop at 15 fps). */
function writeTestPicture(file) {
    if (fs.existsSync(file)) return file;
    const W = 640, H = 360, frames = 60;
    const fd = fs.openSync(file, 'w');
    fs.writeSync(fd, `YUV4MPEG2 W${W} H${H} F15:1 Ip A1:1 C420jpeg\n`);
    for (let f = 0; f < frames; f++) {
        const y = Buffer.alloc(W * H);
        for (let r = 0; r < H; r++) for (let c = 0; c < W; c++) y[r * W + c] = (c + r + f * 8) % 256 > 128 ? 170 : 70;
        const x = Math.round((f / frames) * (W - 120));
        for (let r = 120; r < 240; r++) for (let c = x; c < x + 120; c++) y[r * W + c] = 235;
        const u = Buffer.alloc((W / 2) * (H / 2), 100 + (f % 20));
        const v = Buffer.alloc((W / 2) * (H / 2), 150);
        fs.writeSync(fd, 'FRAME\n');
        fs.writeSync(fd, y);
        fs.writeSync(fd, u);
        fs.writeSync(fd, v);
    }
    fs.closeSync(fd);
    return file;
}

const camera = writeTestPicture(path.join(out, 'fake-camera.y4m'));
const browsers = [];

/**
 * One browser per person: a file-backed fake camera can be opened by one
 * browser process at a time (the others would get "camera off").
 */
async function launch() {
    const browser = await chromium.launch({
        ...(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {}),
        headless: args.headed !== '1',
        args: [
            '--use-fake-ui-for-media-stream',
            '--use-fake-device-for-media-stream',
            '--use-file-for-fake-video-capture=' + camera,
            '--auto-select-desktop-capture-source=Entire screen',
            '--autoplay-policy=no-user-gesture-required',
        ],
    });
    browsers.push(browser);
    return browser;
}

/** Opens the chat panel unless it is open already (wide screens open it on entering). */
async function openChat(who) {
    if (await who.page.locator('#mtChatInput').isVisible()) return;
    await who.page.$eval('#mtChatBtn', (b) => b.click());
    await who.page.waitForSelector('#mtChatInput', { state: 'visible', timeout: 5000 });
}

/** Console errors from the test machine's fake devices, not from the page (listed, not failures). */
const environmentNoise = /^The AudioContext encountered an error from the audio device or the WebAudio renderer\.$/;

/** A browser context with its own console/page-error log. */
async function open(label, options) {
    const browser = await launch();
    const context = await browser.newContext({ ...options, permissions: ['camera', 'microphone'] });
    const page = await context.newPage();
    const errors = [];
    const warnings = [];
    const noise = [];
    page.on('console', (m) => {
        const text = m.text();
        if (m.type() === 'error') (environmentNoise.test(text) ? noise : errors).push(text);
        else if (m.type() === 'warning' && text.startsWith('Meet:')) warnings.push(text);
    });
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('response', (r) => {
        if (r.status() >= 500 && r.url().startsWith(base)) errors.push(`HTTP ${r.status()} ${r.url()}`);
    });
    return { label, context, page, errors, warnings, noise };
}

async function shot(who, name) {
    const file = path.join(out, `${name}.png`);
    await who.page.screenshot({ path: file });
    return file;
}

/** Each peer's connection state and decoded video frames, plus the stage's <video> elements. */
async function media(page) {
    return page.evaluate(async () => {
        const peers = [];
        for (const [id, p] of window.Meet.rtc.peers) {
            let frames = 0;
            let audioBytes = 0;
            let videoTracks = 0;
            const stats = await p.pc.getStats();
            stats.forEach((r) => {
                if (r.type === 'inbound-rtp' && r.kind === 'video') {
                    frames += r.framesDecoded || 0;
                    videoTracks++;
                }
                if (r.type === 'inbound-rtp' && r.kind === 'audio') audioBytes += r.bytesReceived || 0;
            });
            peers.push({
                id, state: p.pc.connectionState, signaling: p.pc.signalingState, frames, videoTracks, audioBytes, streams: p.streams.size,
                // what I send them: each transceiver's mid, direction and my track
                send: p.pc.getTransceivers().map((t) => [t.mid, t.currentDirection, t.sender.track ? t.sender.track.kind + ':' + t.sender.track.readyState : null].join(' ')),
            });
        }
        const videos = [...window.Meet.stage.videos.values()].map((v) => ({ ready: v.readyState, paused: v.paused, w: v.videoWidth, h: v.videoHeight }));
        return { peers, videos };
    });
}

/** Waits until this page is connected to `count` peers whose video frames keep coming. */
async function waitForVideo(who, count, timeoutMs = 45000) {
    const until = Date.now() + timeoutMs;
    let last = null;
    while (Date.now() < until) {
        const a = await media(who.page);
        const connected = a.peers.filter((p) => p.state === 'connected' && p.frames > 0);
        if (connected.length >= count) {
            await who.page.waitForTimeout(1500);
            const b = await media(who.page);
            const growing = b.peers.filter((p) => {
                const before = a.peers.find((x) => x.id === p.id);
                return p.state === 'connected' && before && p.frames > before.frames;
            });
            const playing = b.videos.filter((v) => v.ready >= 2 && !v.paused && v.w > 0);
            last = { peers: b.peers, playingVideos: playing.length, videos: b.videos.length };
            if (growing.length >= count && playing.length >= count) return { ok: true, ...last };
        } else {
            last = { peers: a.peers, videos: a.videos.length };
        }
        await who.page.waitForTimeout(1000);
    }
    return { ok: false, ...last };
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

const host = await open('host', { viewport: { width: 1366, height: 820 } });
const ana = await open('ana (phone)', { ...devices['Pixel 7'] });
const ben = await open('ben (desktop)', { viewport: { width: 1280, height: 800 } });
const everyone = [host, ana, ben];

try {
    // --- the host signs in and starts an instant meeting --------------------------------
    await logIn(host.page);
    await host.page.goto(base + '/meetings', { waitUntil: 'networkidle' });
    check('Meetings page opens for the signed-in host', /\/meetings/.test(host.page.url()));
    await shot(host, '01-meetings-desktop');

    await Promise.all([
        host.page.waitForURL(/\/m\/[a-z0-9]+$/, { timeout: 20000 }),
        host.page.locator('form[action$="/meetings/instant"] button[type="submit"]').first().click(),
    ]);
    const roomUrl = host.page.url();
    check('New meeting opens a room', /\/m\/[a-z0-9]{10}$/.test(roomUrl), { roomUrl });
    await host.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await shot(host, '02-prejoin-host-desktop');
    await host.page.click('#mtJoinBtn');
    await host.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });

    // --- two guests join by the link ----------------------------------------------------
    await ana.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await ana.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await shot(ana, '03-prejoin-guest-phone');
    await ana.page.fill('#mtName', 'Ana Cruz');
    await ana.page.click('#mtJoinBtn');
    await ana.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    // Ben comes in with his camera off and turns it on once connected (a new track on live connections)
    await ben.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await ben.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await ben.page.waitForFunction(() => window.Meet.media.camOn, null, { timeout: 60000 });
    await ben.page.click('#mtPreCam');
    await ben.page.waitForFunction(() => !window.Meet.media.camOn, null, { timeout: 5000 });
    await ben.page.fill('#mtName', 'Ben Reyes');
    await ben.page.click('#mtJoinBtn');
    await ben.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    const benIn = await ben.page
        .waitForFunction(() => [...window.Meet.rtc.peers.values()].filter((p) => p.pc.connectionState === 'connected').length >= 2, null, { timeout: 45000 })
        .then(() => true, () => false);
    check('ben (camera off): connected to the two others', benIn);
    await ben.page.waitForTimeout(1500);
    await ben.page.click('#mtCam');
    await ben.page.waitForFunction(() => window.Meet.media.camOn, null, { timeout: 60000 });

    // --- everyone sees the two others ---------------------------------------------------
    for (const who of everyone) {
        const own = await who.page.evaluate(() => ({ cam: window.Meet.media.camOn, mic: window.Meet.media.micOn }));
        check(`${who.label}: own camera and microphone are on`, own.cam && own.mic, own);
    }
    for (const who of everyone) {
        const r = await waitForVideo(who, 2);
        check(`${who.label}: connected to 2 people, their video playing`, r.ok, r.ok ? r : { ...r, warnings: who.warnings.slice(-10) });
    }
    await host.page.waitForTimeout(1200);
    await shot(host, '04-room-host-desktop');
    await shot(ana, '05-room-guest-phone');
    await shot(ben, '06-room-guest-desktop');

    // --- chat -----------------------------------------------------------------------------
    await openChat(host);
    await host.page.fill('#mtChatInput', 'Hello from the host 👋');
    await host.page.press('#mtChatInput', 'Enter');
    for (const who of [ana, ben]) {
        await openChat(who);
        const got = await who.page.locator('#mtChatList', { hasText: 'Hello from the host' }).waitFor({ timeout: 15000 }).then(() => true, () => false);
        check(`${who.label}: the host's chat message arrives`, got);
    }
    await ben.page.fill('#mtChatInput', 'Hi! Ben here.');
    await ben.page.press('#mtChatInput', 'Enter');
    const reply = await host.page.locator('#mtChatList', { hasText: 'Ben here' }).waitFor({ timeout: 15000 }).then(() => true, () => false);
    check('host: a guest’s reply arrives', reply);
    await ana.page.waitForTimeout(500);
    await shot(ana, '07-chat-guest-phone');
    await shot(host, '08-chat-host-desktop');

    // --- screen share -----------------------------------------------------------------------
    const streamsBefore = await ben.page.evaluate(() => [...window.Meet.rtc.peers.values()].reduce((n, p) => n + p.streams.size, 0));
    const shareError = await host.page.evaluate(async () => {
        try {
            await window.Meet.media.startScreen();
            return null;
        } catch (e) {
            return (e && (e.name + ': ' + e.message)) || 'failed';
        }
    });
    if (shareError) {
        note('host: screen share (getDisplayMedia) refused by this browser', { error: shareError });
    } else {
        const arrived = await ben.page
            .waitForFunction((n) => [...window.Meet.rtc.peers.values()].reduce((s, p) => s + p.streams.size, 0) > n, streamsBefore, { timeout: 20000 })
            .then(() => true, () => false);
        check('ben: the host’s screen share arrives', arrived);
        await ben.page.waitForTimeout(1500);
        await shot(ben, '09-screen-share-guest-desktop');
        await host.page.evaluate(() => window.Meet.media.screens.slice().forEach((s) => window.Meet.media.stopScreen(s.id)));
    }

    // --- the Studio panel ------------------------------------------------------------------
    await host.page.click('#mtStudioBtn');
    const studio = await host.page.locator('#mtStudio').isVisible().catch(() => false);
    check('host: the Studio panel opens', studio);
    await host.page.waitForTimeout(600);
    await shot(host, '10-studio-host-desktop');

    // --- console ---------------------------------------------------------------------------
    await host.page.waitForTimeout(1500);
    for (const who of everyone) {
        check(`${who.label}: no console errors`, who.errors.length === 0, who.errors.length ? who.errors.slice(0, 8) : null);
        if (who.noise.length) note(`${who.label}: console errors from the machine's fake devices`, who.noise.slice(0, 3));
        if (who.warnings.length) note(`${who.label}: Meet warnings`, who.warnings.slice(0, 6));
    }
} catch (e) {
    check('run finished without an exception', false, { error: String(e && e.stack ? e.stack : e) });
    for (const who of everyone) await shot(who, 'zz-failure-' + who.label.replace(/\W+/g, '-')).catch(() => null);
} finally {
    fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify({ base, at: new Date().toISOString(), results, errors: Object.fromEntries(everyone.map((w) => [w.label, w.errors])) }, null, 2));
    for (const b of browsers) await b.close().catch(() => null);
}

console.log(problems.length ? `\n${problems.length} check(s) failed.` : '\nAll checks passed.');
process.exit(problems.length ? 1 : 0);
