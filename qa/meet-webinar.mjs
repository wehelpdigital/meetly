#!/usr/bin/env node
/**
 * Meetly webinar QA (Playwright): a webinar on direct connections (meet-rtc.js),
 * its audience, raised hands and the stage (meet-webinar.js), and the
 * Meetings page's "Let more than 10 people in" estimate (credits).
 *
 * Chromium with a fake camera and microphone (a small .y4m clip written into
 * --out), one browser per person. The host (a Starter account with some
 * credits) opens /meetings, picks Webinar, tries the credits sliders (too big
 * for the balance: a "Buy N credits" link; then one that fits), saves it and
 * starts it. Two guests join by the link, one on a desktop and one on a
 * phone (portrait). Checks:
 *   - the audience's pre-join is just a name (no camera check), and the
 *     audience joins with the mic and camera off and can't turn them on;
 *   - the audience is not drawn on anyone's stage, and the audience's bar is
 *     chat, reactions, the hand and leave;
 *   - a raised hand shows in the host's People panel (Raised hands); the host
 *     invites, the guest accepts with the camera on and is heard and seen by
 *     the host; the host sends them back to the audience: mic and camera off,
 *     off the stage again;
 *   - the same for the phone guest (who steps down by themselves);
 *   - the open floor lets the audience turn on their mic, and closing it turns it off;
 *   - no console errors or page errors.
 * Screenshots go to --out; read them.
 *
 *   (a server on --base whose public/hot points at a stopped Vite dev server is fine:
 *    --assets=<a vite build outDir> serves those files in place of the dev server's)
 *   node qa/meet-webinar.mjs [--base=http://127.0.0.1:8022] [--login=starter@meetly.test:password]
 *                            [--out=storage/app/qa/meet-webinar/shots] [--assets=storage/app/qa/meet-webinar/build] [--headed=1]
 *
 * Writes <out>/report.json; exit code 1 when a check failed. QA_CHROME=<path to chrome.exe> uses that
 * browser instead of Playwright's bundled one.
 */
import { chromium, devices } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.match(/^--([^=]+)=?(.*)$/)).filter(Boolean).map((m) => [m[1], m[2] === '' ? '1' : m[2]]));
const base = (args.base || 'http://127.0.0.1:8022').replace(/\/$/, '');
const [email, password] = (args.login || 'starter@meetly.test:password').split(':');
const out = path.resolve(args.out || 'storage/app/qa/meet-webinar/shots');
const assets = args.assets ? path.resolve(args.assets) : null;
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
        fs.writeSync(fd, 'FRAME\n');
        fs.writeSync(fd, y);
        fs.writeSync(fd, Buffer.alloc((W / 2) * (H / 2), 100 + (f % 20)));
        fs.writeSync(fd, Buffer.alloc((W / 2) * (H / 2), 150));
    }
    fs.closeSync(fd);
    return file;
}
const camera = writeTestPicture(path.join(out, 'fake-camera.y4m'));
const browsers = [];

async function launch() {
    const browser = await chromium.launch({
        ...(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {}),
        headless: args.headed !== '1',
        args: [
            '--use-fake-ui-for-media-stream',
            '--use-fake-device-for-media-stream',
            '--use-file-for-fake-video-capture=' + camera,
            '--autoplay-policy=no-user-gesture-required',
        ],
    });
    browsers.push(browser);
    return browser;
}

/** The Vite dev server's files from a build folder (the layout points at http://[::1]:5173 while public/hot exists). */
async function serveBuiltAssets(context) {
    if (!assets) return;
    const dir = path.join(assets, 'assets');
    const files = fs.readdirSync(dir);
    const find = (re) => files.find((f) => re.test(f));
    const css = [find(/^fonts-.*\.css$/), find(/^app-.*\.css$/)].filter(Boolean).map((f) => fs.readFileSync(path.join(dir, f), 'utf8')).join('\n');
    const js = fs.readFileSync(path.join(dir, find(/^app-.*\.js$/)), 'utf8');
    await context.route(/^http:\/\/\[::1\]:5173\//, (route) => {
        const url = new URL(route.request().url());
        const name = path.basename(url.pathname);
        if (url.pathname === '/@vite/client') return route.fulfill({ status: 200, contentType: 'text/javascript', body: '' });
        if (url.pathname.endsWith('.css')) return route.fulfill({ status: 200, contentType: 'text/css', body: css });
        if (url.pathname.endsWith('/app.js')) return route.fulfill({ status: 200, contentType: 'text/javascript', body: js });
        if (files.includes(name)) return route.fulfill({ status: 200, path: path.join(dir, name) });
        return route.fulfill({ status: 404, body: '' });
    });
}

const environmentNoise = /^The AudioContext encountered an error from the audio device or the WebAudio renderer\.$/;

async function open(label, options) {
    const browser = await launch();
    const context = await browser.newContext({ ...options, permissions: ['camera', 'microphone'] });
    await serveBuiltAssets(context);
    const page = await context.newPage();
    const errors = [];
    const noise = [];
    page.on('console', (m) => {
        const text = m.text();
        if (m.type() === 'error') {
            // the made-up LiveKit address of the engine-switch check can't be reached, and a LiveKit retry
            // that fires just after the room moved back is answered 409 (handled: the page follows the poll)
            if (environmentNoise.test(text) || /Failed to load resource: the server responded with a status of (404|409)/.test(text) || /lk\.invalid|ERR_NAME_NOT_RESOLVED/.test(text)) noise.push(text.slice(0, 160));
            else errors.push(text);
        }
    });
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('response', (r) => {
        if (r.status() >= 500 && r.url().startsWith(base)) errors.push(`HTTP ${r.status()} ${r.url()}`);
    });
    return { label, context, page, errors, noise };
}

async function shot(who, name) {
    const file = path.join(out, `${name}.png`);
    await who.page.screenshot({ path: file });
    return path.relative(process.cwd(), file);
}

async function logIn(page) {
    await page.goto(base + '/login', { waitUntil: 'networkidle' });
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 20000 }), page.click('button[type="submit"]')]);
}

/** Sets a range input's value the way a drag does (Alpine listens to input). */
async function slide(page, selector, value) {
    await page.$eval(selector, (el, v) => {
        el.value = String(v);
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }, value);
}

/** Waits for a condition evaluated in the page (polls every 300 ms). */
async function until(who, fn, arg, timeoutMs = 15000) {
    const end = Date.now() + timeoutMs;
    let last = null;
    while (Date.now() < end) {
        last = await who.page.evaluate(fn, arg).catch((e) => ({ error: e.message }));
        if (last === true || (last && last.ok === true)) return { ok: true, last };
        await who.page.waitForTimeout(300);
    }
    return { ok: false, last };
}

/** My state in the room. */
const state = (who) => who.page.evaluate(() => ({
    peerId: window.Meet.me.peerId,
    canSpeak: window.Meet.canSpeak(),
    mic: window.Meet.media.micOn,
    cam: window.Meet.media.camOn,
    stage: window.Meet.webinarState && window.Meet.webinarState.me,
    audienceBar: document.body.classList.contains('mt-audience'),
    onStage: document.body.classList.contains('mt-on-stage'),
    engine: window.Meet.engine && window.Meet.engine.name,
    stageKeys: window.Meet.stage.sources().map((s) => s.key),
    visibleButtons: ['mtMic', 'mtCam', 'mtShare', 'mtRecBtn', 'mtCC', 'mtReactBtn', 'mtHand', 'mtChatBtn', 'mtLeave', 'mtPeopleBtn', 'mtStageLeave']
        .filter((id) => { const el = document.getElementById(id); return el && el.offsetParent !== null; }),
}));

/** Video frames the host decodes from one person (direct connection). */
const framesFrom = (who, peerId) => who.page.evaluate(async (id) => {
    const p = window.Meet.rtc.peers.get(id);
    if (!p || !p.pc) return { frames: 0, audio: 0, state: p ? p.state : 'none' };
    let frames = 0, audio = 0;
    (await p.pc.getStats()).forEach((r) => {
        if (r.type === 'inbound-rtp' && r.kind === 'video') frames += r.framesDecoded || 0;
        if (r.type === 'inbound-rtp' && r.kind === 'audio') audio += r.bytesReceived || 0;
    });
    return { frames, audio, state: p.pc.connectionState };
}, peerId);

/** Live tracks this page sends on its direct connections. */
const sending = (who) => who.page.evaluate(() => {
    let n = 0;
    window.Meet.rtc.peers.forEach((p) => p.pc && p.pc.getSenders().forEach((s) => s.track && s.track.readyState === 'live' && s.track.enabled && n++));
    return n;
});

const host = await open('host', { viewport: { width: 1366, height: 820 } });
const ana = await open('ana (desktop audience)', { viewport: { width: 1280, height: 800 } });
const ben = await open('ben (phone audience)', { ...devices['Pixel 7'] });
const everyone = [host, ana, ben];

try {
    // --- the host schedules a webinar on the Meetings page -------------------------------
    await logIn(host.page);
    await host.page.goto(base + '/meetings', { waitUntil: 'networkidle' });
    await host.page.locator('button:has-text("Schedule a meeting")').first().click();
    await host.page.waitForSelector('#mf-title', { state: 'visible', timeout: 10000 });
    await host.page.fill('#mf-title', 'QA webinar');
    await host.page.click('[data-mode="webinar"]');
    const creditsOn = await host.page.$eval('input[name="useCredits"]', (el) => el.checked);
    check('Picking Webinar turns on "Let more than 10 people in" (credits available)', creditsOn);
    if (!creditsOn) await host.page.check('input[name="useCredits"]');
    await host.page.waitForSelector('#mf-people', { state: 'visible' });
    await slide(host.page, '#mf-people', 60);
    await slide(host.page, '#mf-length', 240);
    await host.page.waitForTimeout(300);
    const buy = host.page.locator('[data-buy-credits]').first();
    const buyHref = (await buy.isVisible()) ? await buy.getAttribute('href') : null;
    const submitDisabled = await host.page.$eval('form:has(#mf-title) button[type="submit"]', (b) => b.disabled).catch(() => null);
    check('Too big for the balance: a "Buy N credits" link to Billing and no save', !!buyHref && /credits=\d+/.test(buyHref) && submitDisabled === true, { buyHref, submitDisabled });
    await host.page.locator('[data-credits-form]').scrollIntoViewIfNeeded();
    await shot(host, '01-meetings-estimate-too-big');
    await slide(host.page, '#mf-people', 20);
    await slide(host.page, '#mf-length', 120);
    await host.page.waitForTimeout(300);
    check('A size that fits the balance can be saved', !(await buy.isVisible()));
    await shot(host, '02-meetings-estimate-fits');
    await Promise.all([host.page.waitForURL(/\/meetings/, { timeout: 20000 }), host.page.locator('form:has(#mf-title) button[type="submit"]').click()]);
    await host.page.waitForLoadState('networkidle');
    await shot(host, '03-meetings-webinar-saved');
    const code = await host.page.locator('[data-room]').first().getAttribute('data-room');
    const roomUrl = base + '/m/' + code;
    check('The webinar is saved and listed', !!code && (await host.page.locator('[data-room="' + code + '"]').first().textContent()).includes('Webinar'), { roomUrl });

    // --- the host starts it --------------------------------------------------------------
    await host.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await host.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    check('The host gets the camera check before joining', await host.page.locator('#mtPreview').isVisible());
    await host.page.click('#mtJoinBtn');
    await host.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    const hostId = (await state(host)).peerId;

    // --- two guests join the audience with just a name -----------------------------------
    for (const [who, name, file] of [[ana, 'Ana Cruz', '04-prejoin-audience-desktop'], [ben, 'Ben Reyes', '05-prejoin-audience-phone']]) {
        await who.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
        await who.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
        const pre = await who.page.evaluate(() => ({
            preview: document.getElementById('mtPreview').offsetParent !== null,
            headline: document.getElementById('mtHeadline').offsetParent !== null,
            button: document.querySelector('#mtJoinBtn span').textContent,
            mic: window.Meet.media.micOn,
            cam: window.Meet.media.camOn,
        }));
        check(`${who.label}: pre-join is just a name (no camera check, mic and camera untouched)`, !pre.preview && !pre.headline && !pre.mic && !pre.cam && pre.button === 'Join the webinar', pre);
        await shot(who, file);
        await who.page.fill('#mtName', name);
        await who.page.click('#mtJoinBtn');
        await who.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    }
    const anaId = (await state(ana)).peerId;
    const benId = (await state(ben)).peerId;
    await host.page.waitForTimeout(2500);

    for (const who of [ana, ben]) {
        const s = await state(who);
        check(`${who.label}: in the audience, mic and camera off, audience bar`, s.audienceBar && !s.canSpeak && !s.mic && !s.cam && s.stage && s.stage.stage === 'audience', s);
        const bar = s.visibleButtons;
        check(`${who.label}: the bar is chat, reactions, hand and leave`, ['mtReactBtn', 'mtHand', 'mtChatBtn', 'mtLeave'].every((b) => bar.includes(b)) && !['mtMic', 'mtCam', 'mtShare', 'mtRecBtn'].some((b) => bar.includes(b)), bar);
        const refused = await who.page.evaluate(() => window.Meet.media.setMic(true).then(() => 'started', (e) => e.message));
        check(`${who.label}: the mic can't be turned on from the audience`, refused !== 'started' && !(await state(who)).mic, { refused });
        check(`${who.label}: sends nothing on its connections`, (await sending(who)) === 0);
        check(`${who.label}: is not on its own stage`, !s.stageKeys.includes(s.peerId), s.stageKeys);
    }
    const hostStage = await state(host);
    check('The host can talk and is on the stage; the audience is not', hostStage.canSpeak && hostStage.stageKeys.includes(hostId) && !hostStage.stageKeys.includes(anaId) && !hostStage.stageKeys.includes(benId), hostStage.stageKeys);
    check('Everyone is on direct connections (3 people)', hostStage.engine === 'p2p' && (await state(ana)).engine === 'p2p');
    const anaSees = await until(ana, (id) => window.Meet.stage.sources().some((s) => s.key === id), hostId);
    check('The audience sees the host on the stage', anaSees.ok);
    await shot(ana, '06-audience-desktop');
    await shot(ben, '07-audience-phone');

    // --- Ana raises her hand, the host invites her, she accepts with her camera ----------
    await ana.page.click('#mtHand');
    await host.page.click('#mtPeopleBtn');
    const handSeen = await until(host, (id) => !!document.querySelector('#mtPeople [data-stage="invite"][data-peer="' + id + '"].btn-primary'), anaId);
    const sections = await host.page.$$eval('#mtPeople .mt-sec-title', (els) => els.map((e) => e.textContent.trim()));
    check('The host sees Ana under Raised hands', handSeen.ok && sections.some((t) => /^Raised hands \(1\)/.test(t)), sections);
    check('People panel sections: Hosts · On stage · Raised hands · Audience', ['Hosts', 'On stage', 'Raised hands', 'Audience'].every((s) => sections.some((t) => t.startsWith(s))), sections);
    await shot(host, '08-host-people-raised-hand');
    await host.page.click('#mtPeople [data-stage="invite"][data-peer="' + anaId + '"]');
    const invited = await until(ana, () => !!document.querySelector('.mt-invite [data-invite="accept"]'));
    check('Ana gets the invitation', invited.ok);
    await shot(ana, '09-audience-invited');
    await ana.page.check('#mtInviteCam');
    await ana.page.click('.mt-invite [data-invite="accept"]');
    const onStage = await until(ana, () => window.Meet.canSpeak() && window.Meet.media.micOn && window.Meet.media.camOn && document.body.classList.contains('mt-on-stage'));
    check('Ana is on stage with her mic and camera on', onStage.ok, await state(ana));
    const heard = await until(host, async (id) => {
        const p = window.Meet.rtc.peers.get(id);
        if (!p) return false;
        let frames = 0, audio = 0;
        (await p.pc.getStats()).forEach((r) => {
            if (r.type === 'inbound-rtp' && r.kind === 'video') frames += r.framesDecoded || 0;
            if (r.type === 'inbound-rtp' && r.kind === 'audio') audio += r.bytesReceived || 0;
        });
        return { ok: frames > 10 && audio > 0 && window.Meet.stage.sources().some((s) => s.key === id), frames, audio };
    }, anaId, 30000);
    check('The host sees and hears Ana, and she is on the host\'s stage', heard.ok, heard.last);
    const benSeesAna = await until(ben, (id) => window.Meet.stage.sources().some((s) => s.key === id), anaId, 20000);
    check('The phone guest sees Ana on the stage', benSeesAna.ok);
    await host.page.waitForTimeout(1500);
    await shot(host, '10-host-ana-on-stage');
    await shot(ana, '11-ana-on-stage');

    // --- back to the audience -----------------------------------------------------------
    await host.page.click('#mtPeople [data-stage="back"][data-peer="' + anaId + '"]');
    const back = await until(ana, () => !window.Meet.canSpeak() && !window.Meet.media.micOn && !window.Meet.media.camOn && document.body.classList.contains('mt-audience'));
    check('Sent back: Ana\'s mic and camera go off and she has the audience bar again', back.ok, await state(ana));
    const offHostStage = await until(host, (id) => !window.Meet.stage.sources().some((s) => s.key === id), anaId);
    check('Ana is off the host\'s stage again', offHostStage.ok);
    check('Ana sends nothing any more', (await sending(ana)) === 0);
    await shot(ana, '12-ana-back-in-audience');

    // --- the phone guest: hand, invite, accept (mic only), steps down -------------------
    await ben.page.click('#mtHand');
    await until(host, (id) => !!document.querySelector('#mtPeople [data-stage="invite"][data-peer="' + id + '"].btn-primary'), benId);
    await host.page.click('#mtPeople [data-stage="invite"][data-peer="' + benId + '"]');
    const benInvited = await until(ben, () => !!document.querySelector('.mt-invite [data-invite="accept"]'));
    check('The phone guest gets the invitation', benInvited.ok);
    await shot(ben, '13-phone-invited');
    await ben.page.click('.mt-invite [data-invite="accept"]');
    const benOn = await until(ben, () => window.Meet.canSpeak() && window.Meet.media.micOn && !window.Meet.media.camOn);
    check('The phone guest is on stage with the mic on (camera left off)', benOn.ok, await state(ben));
    const benHeard = await until(host, async (id) => {
        const p = window.Meet.rtc.peers.get(id);
        if (!p) return false;
        let audio = 0;
        (await p.pc.getStats()).forEach((r) => r.type === 'inbound-rtp' && r.kind === 'audio' && (audio += r.bytesReceived || 0));
        return { ok: audio > 0 && window.Meet.stage.sources().some((s) => s.key === id), audio };
    }, benId, 30000);
    check('The host hears the phone guest and sees their tile', benHeard.ok, benHeard.last);
    await shot(ben, '14-phone-on-stage');
    await ben.page.click('#mtStageLeave');
    const benBack = await until(ben, () => !window.Meet.canSpeak() && !window.Meet.media.micOn && document.body.classList.contains('mt-audience'));
    check('The phone guest steps down by themselves', benBack.ok, await state(ben));

    // --- the open floor -------------------------------------------------------------------
    await host.page.check('#mtPeople [data-floor]');
    const floor = await until(ana, () => window.Meet.canSpeak() && !document.body.classList.contains('mt-audience'));
    check('Open floor: the audience may talk', floor.ok);
    const micOn = await ana.page.evaluate(() => window.Meet.media.setMic(true).then(() => window.Meet.media.micOn, (e) => e.message));
    check('Open floor: Ana turns her mic on', micOn === true, { micOn });
    await shot(ana, '15-open-floor');
    await host.page.uncheck('#mtPeople [data-floor]');
    const closed = await until(ana, () => !window.Meet.canSpeak() && !window.Meet.media.micOn);
    check('Closing the floor turns the audience\'s mic off', closed.ok, await state(ana));

    // --- the engine switch, with no LiveKit server (--db: the QA server's SQLite file) ----
    // The room is moved to LiveKit in the database (as an 11th person would): every page
    // follows on its next poll, loads the LiveKit client, can't reach the (made-up) server
    // and says so, with chat still working; moved back, the direct connections come back.
    if (args.db) {
        const { DatabaseSync } = await import('node:sqlite');
        const db = new DatabaseSync(path.resolve(args.db));
        const setEngine = (engine) => db.prepare("update meet_rooms set engine = ?, smallSince = null, engineAt = datetime('now') where code = ?").run(engine, code);
        const audioFrom = (who, id) => who.page.evaluate(async (peer) => {
            const p = window.Meet.rtc.peers && window.Meet.rtc.peers.get(peer);
            if (!p || !p.pc) return 0;
            let bytes = 0;
            (await p.pc.getStats()).forEach((r) => r.type === 'inbound-rtp' && r.kind === 'audio' && (bytes += r.bytesReceived || 0));
            return bytes;
        }, id);

        setEngine('livekit');
        for (const who of everyone) {
            const followed = await until(who, () => ({
                ok: window.Meet.engine.name === 'livekit' && !!window.LivekitClient && window.Meet.rtc.state === 'failed'
                    && /couldn.t connect the video/i.test((document.querySelector('.mt-lk-state') || {}).textContent || ''),
                engine: window.Meet.engine.name, lk: !!window.LivekitClient, state: window.Meet.rtc.state,
            }), null, 40000);
            check(`${who.label}: follows the room to LiveKit in place (client loaded on demand) and says it can't connect`, followed.ok, followed.last);
        }
        await shot(host, '16-switch-failed-host');
        await shot(ben, '17-switch-failed-phone');
        await host.page.evaluate(() => window.Meet.api('chat', { body: 'Still here while the video reconnects' }));
        const chatArrived = await until(ana, () => (document.getElementById('mtChatList').textContent || '').includes('Still here while the video reconnects'), null, 15000);
        check('Chat still works while the video can\'t connect', chatArrived.ok);

        setEngine('p2p');
        for (const who of everyone) {
            const back = await until(who, () => ({
                ok: window.Meet.engine.name === 'p2p' && window.Meet.rtc === window.Meet.engines.p2p && !!(window.Meet.meta().eng === 'p2p')
                    && ((document.querySelector('.mt-lk-state') || { hidden: true }).hidden),
                engine: window.Meet.engine.name,
            }), null, 20000);
            check(`${who.label}: follows the room back to direct connections`, back.ok, back.last);
        }
        const before = await audioFrom(ana, hostId);
        const reconnected = await until(ana, async (id) => {
            const p = window.Meet.rtc.peers.get(id);
            if (!p || p.pc.connectionState !== 'connected') return { ok: false, state: p ? p.pc.connectionState : 'none' };
            let bytes = 0;
            (await p.pc.getStats()).forEach((r) => r.type === 'inbound-rtp' && r.kind === 'audio' && (bytes += r.bytesReceived || 0));
            return { ok: bytes > 0, bytes };
        }, hostId, 30000);
        check('Back on direct connections, Ana hears the host again', reconnected.ok, { before, ...reconnected.last });
        const hostPeers = await until(host, () => {
            const states = Array.from(window.Meet.rtc.peers.values()).map((p) => p.pc.connectionState);
            return { ok: states.filter((st) => st === 'connected').length === 2, states };
        }, null, 30000);
        check('The host is connected to both guests again', hostPeers.ok, hostPeers.last);
        await shot(host, '18-switch-back-host');
        db.close();
    } else {
        note('Engine switch not tried', 'pass --db=<the QA server\'s SQLite file> to move the room to LiveKit and back');
    }

    for (const who of everyone) {
        check(`${who.label}: no console or page errors`, who.errors.length === 0, who.errors.slice(0, 5));
        if (who.noise.length) note(`${who.label}: environment noise`, who.noise.slice(0, 3));
    }
} catch (e) {
    check('The run finished without an exception', false, { error: e.message });
    for (const who of everyone) await shot(who, 'zz-failure-' + who.label.split(' ')[0]).catch(() => null);
} finally {
    fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify({ base, results, problems }, null, 2));
    for (const b of browsers) await b.close().catch(() => null);
}
console.log(problems.length ? `\n${problems.length} check(s) failed` : '\nAll checks passed');
process.exit(problems.length ? 1 : 0);
