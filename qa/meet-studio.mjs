#!/usr/bin/env node
/**
 * Meetly Studio QA (Playwright): scenes, sources, the stage editor, Fade
 * switching, the audio mixer and a short recording, in a standard room with
 * a host and one guest (fake camera and microphone).
 *
 *   - the host opens Studio: Scenes, Sources & layers and Audio mixer show;
 *   - scene 1: the People box resized by dragging its handle on the stage, a
 *     text, an uploaded PNG logo, the host's camera, a colour block and the timer;
 *   - scene 2 (built in Studio mode's preview): People box, the guest's camera,
 *     the logo from the library, a text and a lower third; Go live with a 1 s Fade;
 *   - the guest's stage matches the host's (same scene, same picture places,
 *     the same moment of the fade; both stages saved as PNGs);
 *   - edits reach the guest as small patches ('scenep');
 *   - mixer: the mic fader moves the mic meter (0% silences it, 150% is louder),
 *     the recording mix meter moves;
 *   - a short recording (720p) is saved on this computer, then uploaded when asked;
 *   - the Studio panel on a phone-sized screen (scene switching works there);
 *   - no console errors.
 *
 *   php artisan serve --host=127.0.0.1 --port=8024
 *   node qa/meet-studio.mjs [--base=http://127.0.0.1:8024] [--login=demo@meetly.test:password] [--out=storage/app/qa/studio]
 *
 * Writes <out>/report.json and screenshots; exit code 1 when a check failed.
 * QA_CHROME=<path to chrome> uses that browser instead of Playwright's own.
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.match(/^--([^=]+)=?(.*)$/)).filter(Boolean).map((m) => [m[1], m[2] === '' ? '1' : m[2]]));
const base = (args.base || 'http://127.0.0.1:8024').replace(/\/$/, '');
const [email, password] = (args.login || 'demo@meetly.test:password').split(':');
const out = path.resolve(args.out || 'storage/app/qa/studio');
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
function writeTestPicture(file, tint) {
    if (fs.existsSync(file)) return file;
    const W = 640, H = 360, frames = 60;
    const fd = fs.openSync(file, 'w');
    fs.writeSync(fd, `YUV4MPEG2 W${W} H${H} F15:1 Ip A1:1 C420jpeg\n`);
    for (let f = 0; f < frames; f++) {
        const y = Buffer.alloc(W * H);
        for (let r = 0; r < H; r++) for (let c = 0; c < W; c++) y[r * W + c] = (c + r + f * 8) % 256 > 128 ? 170 : 70;
        const x = Math.round((f / frames) * (W - 120));
        for (let r = 120; r < 240; r++) for (let c = x; c < x + 120; c++) y[r * W + c] = 235;
        const u = Buffer.alloc((W / 2) * (H / 2), tint[0]);
        const v = Buffer.alloc((W / 2) * (H / 2), tint[1]);
        fs.writeSync(fd, 'FRAME\n');
        fs.writeSync(fd, y);
        fs.writeSync(fd, u);
        fs.writeSync(fd, v);
    }
    fs.closeSync(fd);
    return file;
}

const browsers = [];
async function launch(camera) {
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
const environmentNoise = /^The AudioContext encountered an error from the audio device or the WebAudio renderer\.$/;
async function open(label, camera, options) {
    const browser = await launch(camera);
    const context = await browser.newContext({ ...options, permissions: ['camera', 'microphone'] });
    const page = await context.newPage();
    const errors = [], warnings = [], noise = [];
    page.on('console', (m) => {
        const text = m.text();
        // a stale public/hot file sends the site's own pages to a Vite dev server that is not running
        const viteNoise = /:5173\//.test((m.location() || {}).url || '');
        if (m.type() === 'error') (environmentNoise.test(text) || viteNoise ? noise : errors).push(text);
        else if (m.type() === 'warning' && text.startsWith('Meet:')) warnings.push(text);
    });
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('response', (r) => {
        if (r.status() >= 500 && r.url().startsWith(base)) errors.push(`HTTP ${r.status()} ${r.url()}`);
    });
    return { label, context, page, errors, warnings, noise };
}
async function shot(who, name) {
    await who.page.screenshot({ path: path.join(out, `${name}.png`) });
}
/** The stage canvas itself (what is recorded), as a PNG. */
async function stagePng(who, name) {
    const b64 = await who.page.evaluate(() => window.Meet.stage.canvas.toDataURL('image/png').split(',')[1]);
    fs.writeFileSync(path.join(out, `${name}.png`), Buffer.from(b64, 'base64'));
}
/** A 96x54 copy of the stage's pixels (to compare two browsers' stages). */
async function stagePixels(page) {
    return page.evaluate(() => {
        const c = document.createElement('canvas');
        c.width = 96;
        c.height = 54;
        const g = c.getContext('2d');
        g.drawImage(window.Meet.stage.canvas, 0, 0, 96, 54);
        return Array.from(g.getImageData(0, 0, 96, 54).data);
    });
}
function pixelDiff(a, b) {
    let sum = 0, n = 0;
    for (let i = 0; i < a.length; i += 4) {
        sum += Math.abs(a[i] - b[i]) + Math.abs(a[i + 1] - b[i + 1]) + Math.abs(a[i + 2] - b[i + 2]);
        n += 3;
    }
    return Math.round((sum / n) * 10) / 10;
}
async function logIn(page) {
    for (let attempt = 1; ; attempt++) {
        await page.goto(base + '/login', { waitUntil: 'networkidle' });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', password);
        const ok = await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 20000 }), page.click('button[type="submit"]')]).then(() => true, () => false);
        if (ok) return;
        if (attempt >= 3) throw new Error('Could not log in as ' + email);
    }
}
const scene = (page) => page.evaluate(() => {
    const sc = window.Meet.stage.scene;
    return { live: sc.live, tr: sc.tr || null, scenes: (sc.scenes || []).map((s) => ({ id: s.id, n: s.n, items: (s.items || []).map((i) => ({ id: i.id, t: i.t, x: i.x, y: i.y, w: i.w, h: i.h, who: i.who })) })) };
});
/** Sets a field of the selected source in the Studio panel, as typing would. */
async function setProp(page, key, value) {
    await page.waitForSelector(`#mtProProps [data-pro-f="${key}"]`, { timeout: 5000 });
    await page.$eval(`#mtProProps [data-pro-f="${key}"]`, (el, v) => {
        el.focus();
        if (el.type === 'checkbox') el.checked = v === 'true';
        else el.value = v;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        el.blur();
    }, String(value));
    await page.waitForTimeout(120);
}
async function setBox(page, x, y, w, h) {
    await setProp(page, 'x', x);
    await setProp(page, 'y', y);
    await setProp(page, 'w', w);
    await setProp(page, 'h', h);
}
async function addSource(page, type) {
    const before = await page.evaluate(() => window.Meet.studio.sel);
    await page.click(`#mtProSrcHead [data-pro="add"][data-t="${type}"]`);
    await page.waitForFunction((b) => window.Meet.studio.sel && window.Meet.studio.sel !== b, before, { timeout: 8000 });
    await page.waitForSelector('#mtProProps .mt-pro-props', { timeout: 5000 });
}
async function meterMax(page, key, ms) {
    return page.evaluate(async ([k, ms]) => {
        let mx = 0;
        const until = performance.now() + ms;
        while (performance.now() < until) {
            mx = Math.max(mx, window.Meet.mixer.meter(k));
            await new Promise((r) => setTimeout(r, 30));
        }
        return Math.round(mx * 1000) / 1000;
    }, [key, ms]);
}
/** The mic meter against the mic's own level (before the fader), sampled together while the fake mic beeps: their ratio is the fader. */
async function micRatio(page, ms) {
    return page.evaluate(async (ms) => {
        const ratios = [];
        let mx = 0;
        const until = performance.now() + ms;
        while (performance.now() < until) {
            const raw = window.Meet.levels.level.get('me') || 0, m = window.Meet.mixer.meter('mic');
            mx = Math.max(mx, m);
            if (raw > 0.05 && raw < 0.6) ratios.push(m / raw);
            await new Promise((r) => setTimeout(r, 20));
        }
        ratios.sort((a, b) => a - b);
        const gain = window.Meet.levels.meters.get('me');
        return { max: Math.round(mx * 1000) / 1000, ratio: ratios.length ? Math.round(ratios[Math.floor(ratios.length / 2)] * 100) / 100 : null, samples: ratios.length, recGain: gain && gain.gain ? Math.round(gain.gain.gain.value * 100) / 100 : null };
    }, ms);
}
async function setFader(page, key, pct) {
    await page.$eval(`[data-pro-fader="${key}"]`, (el, v) => {
        el.value = v;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }, String(pct));
}

const host = await open('host', writeTestPicture(path.join(out, 'fake-camera-host.y4m'), [100, 150]), { viewport: { width: 1500, height: 900 } });
const guest = await open('guest', writeTestPicture(path.join(out, 'fake-camera-guest.y4m'), [160, 90]), { viewport: { width: 1280, height: 800 } });
const everyone = [host, guest];

try {
    // --- the host starts a meeting, the guest joins -----------------------------------
    await logIn(host.page);
    await host.page.goto(base + '/meetings', { waitUntil: 'networkidle' });
    await Promise.all([
        host.page.waitForURL(/\/m\/[a-z0-9]+$/, { timeout: 20000 }),
        host.page.locator('form[action$="/meetings/instant"] button[type="submit"]').first().click(),
    ]);
    const roomUrl = host.page.url();
    await host.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await host.page.click('#mtJoinBtn');
    await host.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    check('host is in the room', true, { roomUrl });

    await guest.page.goto(roomUrl, { waitUntil: 'domcontentloaded' });
    await guest.page.waitForSelector('#mtJoinBtn:not([disabled])', { timeout: 20000 });
    await guest.page.fill('#mtName', 'Gina Guest');
    await guest.page.click('#mtJoinBtn');
    await guest.page.waitForSelector('#mtRoom:not([hidden])', { state: 'visible', timeout: 20000 });
    await guest.page.evaluate(() => {
        window.__dc = {};
        window.Meet.on('dc', (m) => {
            if (m && m.t) window.__dc[m.t] = (window.__dc[m.t] || 0) + 1;
        });
    });
    const connected = await host.page.waitForFunction(() => [...window.Meet.rtc.peers.values()].some((p) => p.pc && p.pc.connectionState === 'connected'), null, { timeout: 45000 }).then(() => true, () => false);
    check('host and guest are connected', connected);
    await host.page.waitForTimeout(2500);
    const fpsOf = (page) => page.evaluate(async () => {
        const out = [];
        for (let i = 0; i < 6; i++) {
            await new Promise((r) => setTimeout(r, 500));
            out.push(window.Meet.stage.fps);
        }
        return out;
    });
    note('host stage frames per second, classic stage (before any scene)', { fps: await fpsOf(host.page) });
    const ids = {
        host: await host.page.evaluate(() => window.Meet.me.peerId),
        guest: await guest.page.evaluate(() => window.Meet.me.peerId),
    };

    // --- the Studio panel -----------------------------------------------------------------
    await host.page.click('#mtStudioBtn');
    await host.page.waitForSelector('#mtStudioPro:not([hidden]) #mtProScenes .mt-pro-scene', { timeout: 10000 });
    const sections = await host.page.evaluate(() => ['mtProScenes', 'mtProSources', 'mtProMixer'].map((id) => !!document.getElementById(id)));
    check('Studio shows Scenes, Sources & layers and Audio mixer', sections.every(Boolean), { sections });
    await shot(host, '01-studio-panel-host');

    // --- scene 1: People box (dragged on the stage), text, logo, camera, colour, timer ----------
    await host.page.click('[data-pro="edit-toggle"]');
    await host.page.waitForSelector('.mt-studio-layer.is-editing', { state: 'visible', timeout: 5000 });
    const ed = await host.page.locator('.mt-studio-layer .mt-ed').boundingBox();
    await host.page.mouse.click(ed.x + ed.width * 0.4, ed.y + ed.height * 0.5); // selects the People box
    await host.page.waitForFunction(() => window.Meet.studio.sel === 'people', null, { timeout: 5000 });
    await host.page.mouse.move(ed.x + ed.width - 3, ed.y + ed.height * 0.5);
    await host.page.mouse.down();
    await host.page.mouse.move(ed.x + ed.width * 0.85, ed.y + ed.height * 0.5, { steps: 6 });
    await host.page.mouse.move(ed.x + ed.width * 0.69, ed.y + ed.height * 0.52, { steps: 6 });
    await host.page.mouse.up();
    await host.page.waitForTimeout(400);
    let st = await scene(host.page);
    const people1 = st.scenes[0] && st.scenes[0].items.find((i) => i.t === 'people');
    check('dragging the People box’s handle on the stage resizes it', people1 && people1.w > 0.6 && people1.w < 0.75 && people1.x === 0, people1);

    await addSource(host.page, 'text');
    await host.page.fill('#mtProProps [data-pro-f="tx"]', 'Welcome to the Studio');
    await host.page.waitForTimeout(200);
    await setBox(host.page, 1340, 90, 540, 220);
    await setProp(host.page, 's', 6);
    await setProp(host.page, 'bgOn', true);

    await host.page.click('#mtProSrcHead [data-pro="add"][data-t="img"]');
    await host.page.waitForSelector('#mtProPick [data-pro-upload]', { state: 'attached', timeout: 8000 });
    const logo = await host.page.evaluate(() => {
        const c = document.createElement('canvas');
        c.width = 480;
        c.height = 160;
        const g = c.getContext('2d');
        g.fillStyle = '#6E5BFF';
        g.beginPath();
        g.roundRect(8, 8, 144, 144, 34);
        g.fill();
        g.fillStyle = '#FF5C4D';
        g.beginPath();
        g.arc(124, 40, 16, 0, Math.PI * 2);
        g.fill();
        g.fillStyle = '#ffffff';
        g.font = 'bold 96px sans-serif';
        g.fillText('m', 38, 116);
        g.font = 'bold 72px sans-serif';
        g.fillText('QA Co.', 172, 108);
        return c.toDataURL('image/png').split(',')[1];
    });
    await host.page.setInputFiles('#mtProPick [data-pro-upload]', { name: 'qa-logo.png', mimeType: 'image/png', buffer: Buffer.from(logo, 'base64') });
    const logoAdded = await host.page.waitForFunction(() => (window.Meet.stage.scene.scenes || []).some((s) => s.items.some((i) => i.t === 'img' && i.mid)), null, { timeout: 60000 }).then(() => true, () => false);
    check('an uploaded PNG logo becomes an image source', logoAdded, logoAdded ? null : { pick: await host.page.locator('#mtProPick').innerText().catch(() => '') });
    if (logoAdded) await setBox(host.page, 1440, 900, 420, 140);

    await addSource(host.page, 'cam');
    await setProp(host.page, 'who', ids.host);
    await setBox(host.page, 1340, 360, 540, 304);
    await addSource(host.page, 'color');
    await setBox(host.page, 0, 1010, 1920, 70);
    await addSource(host.page, 'timer');
    await host.page.waitForTimeout(800);
    st = await scene(host.page);
    const s1 = st.scenes[0];
    check('scene 1 has a People box, text, image, camera, colour block and timer', s1 && ['people', 'text', 'img', 'cam', 'color', 'timer'].every((t) => s1.items.some((i) => i.t === t)), s1 && s1.items.map((i) => i.t));
    await shot(host, '02-scene1-editing-host');
    await host.page.click('[data-pro="edit-toggle"]');
    await host.page.waitForTimeout(1500);
    await shot(host, '03-scene1-host');
    await shot(guest, '03-scene1-guest');
    const g1 = await scene(guest.page);
    check('the guest has scene 1 with the same sources', g1.scenes.length === 1 && JSON.stringify(g1.scenes[0].items) === JSON.stringify(s1.items), { guestItems: g1.scenes[0] && g1.scenes[0].items.length });

    // --- scene 2, built in Studio mode's preview ------------------------------------------
    await host.page.click('[data-pro="scene-add"]');
    await host.page.waitForFunction(() => (window.Meet.stage.scene.scenes || []).length === 2 && window.Meet.studio.editId === window.Meet.stage.scene.scenes[1].id, null, { timeout: 8000 });
    st = await scene(host.page);
    const s2id = st.scenes[1].id;
    const pvShown = await host.page.waitForSelector('.mt-studio-layer .mt-pv', { state: 'visible', timeout: 5000 }).then(() => true, () => false);
    check('a new scene opens in Studio mode’s preview (not on air)', st.live === st.scenes[0].id && pvShown, { live: st.live, pvShown });
    await host.page.click(`[data-pro="scene-menu"][data-id="${s2id}"]`);
    await host.page.click(`[data-pro="scene-rename"][data-id="${s2id}"]`);
    await host.page.fill('[data-pro-ask] input', 'Interview');
    await host.page.press('[data-pro-ask] input', 'Enter');
    await host.page.waitForFunction((id) => window.Meet.stage.scene.scenes.find((s) => s.id === id).n === 'Interview', s2id, { timeout: 5000 });

    await host.page.click('[data-pro="edit-toggle"]');
    await host.page.click('#mtProLayers [data-pro="sel"]');
    await setBox(host.page, 0, 0, 960, 1080);
    await addSource(host.page, 'cam');
    await setProp(host.page, 'who', ids.guest);
    await setBox(host.page, 960, 0, 960, 1080);
    await setProp(host.page, 'fit', 'cover');
    await host.page.click('#mtProSrcHead [data-pro="add"][data-t="img"]');
    await host.page.waitForSelector('#mtProPick [data-pro="pick"]', { timeout: 20000 });
    await host.page.click('#mtProPick [data-pro="pick"]');
    await host.page.waitForFunction((id) => window.Meet.stage.scene.scenes.find((s) => s.id === id).items.some((i) => i.t === 'img'), s2id, { timeout: 20000 });
    await setBox(host.page, 40, 40, 300, 100);
    await addSource(host.page, 'text');
    await host.page.fill('#mtProProps [data-pro-f="tx"]', 'Live Q&A');
    await setBox(host.page, 1240, 40, 640, 120);
    await host.page.click('#mtProProps [data-pro="align"][data-k="r"]');
    await addSource(host.page, 'lower');
    await setProp(host.page, 'ti', 'Gina Guest');
    await setProp(host.page, 'sub', 'Our guest today');
    await setBox(host.page, 1000, 820, 760, 180);
    await host.page.click('[data-pro="edit-toggle"]');
    await host.page.waitForTimeout(1200);
    await shot(host, '04-scene2-preview-host');
    st = await scene(host.page);
    const s2 = st.scenes.find((s) => s.id === s2id);
    check('scene 2 has a People box, the guest’s camera, image, text and lower third', ['people', 'cam', 'img', 'text', 'lower'].every((t) => s2.items.some((i) => i.t === t)), s2.items.map((i) => i.t));
    check('scene 2 is still not on air while it is built', st.live === st.scenes[0].id);

    // --- Go live with a 1 s Fade: both stages at the same moment ----------------------------
    await host.page.selectOption('[data-pro-dur]', '1');
    await host.page.click('.mt-pv-go');
    const tr = await host.page.waitForFunction((id) => window.Meet.stage.scene.live === id && window.Meet.stage.scene.tr, s2id, { timeout: 5000 }).then((h) => h.jsonValue(), () => null);
    check('Go live starts a Fade to scene 2', tr && tr.k === 'fade' && tr.d === 1, tr);
    const gotTr = await guest.page.waitForFunction((id) => window.Meet.stage.scene.live === id, s2id, { timeout: 5000 }).then(() => true, () => false);
    check('the guest switches to scene 2 before the fade starts', gotTr);
    const atMid = async (who) => who.page.evaluate(async () => {
        const tr = window.Meet.stage.scene.tr;
        const mid = tr.at + tr.d / 2;
        while (window.Meet.stageT() < mid) await new Promise((r) => requestAnimationFrame(r));
        await new Promise((r) => requestAnimationFrame(r));
        return { t: window.Meet.stageT(), mid };
    });
    const [hm, gm] = await Promise.all([atMid(host), atMid(guest)]);
    await Promise.all([stagePng(host, '05-mid-fade-stage-host'), stagePng(guest, '05-mid-fade-stage-guest')]);
    const [hp, gp] = await Promise.all([stagePixels(host.page), stagePixels(guest.page)]);
    note('mid-fade: both stages drawn at the fade’s middle (stage clock)', { host: hm, guest: gm, pixelDiff: pixelDiff(hp, gp) });
    const skew = await Promise.all(everyone.map((w) => w.page.evaluate(() => window.Meet.stageT() - Date.now() / 1000)));
    check('host and guest share the stage clock (switch timing)', Math.abs(skew[0] - skew[1]) < 0.25, { skewSeconds: Math.round((skew[0] - skew[1]) * 1000) / 1000 });
    await host.page.waitForTimeout(1800);
    await Promise.all([stagePng(host, '06-scene2-stage-host'), stagePng(guest, '06-scene2-stage-guest')]);
    await shot(host, '06-scene2-page-host');
    await shot(guest, '06-scene2-page-guest');
    const places = await Promise.all(everyone.map((w) => w.page.evaluate(() => JSON.stringify(window.Meet.stage.targets))));
    check('the guest’s stage places every picture where the host’s does', places[0] === places[1], { host: JSON.parse(places[0]), guest: JSON.parse(places[1]) });
    const [hp2, gp2] = await Promise.all([stagePixels(host.page), stagePixels(guest.page)]);
    const diff2 = pixelDiff(hp2, gp2);
    check('the guest’s stage looks like the host’s (pixel difference of the two stages)', diff2 < 30, { meanDiff: diff2 });
    const dc = await guest.page.evaluate(() => window.__dc);
    check('edits reach the guest as small patches', (dc.scenep || 0) > 5, dc);

    // --- a video clip from the library, with sound, into the preview, then live with a Cut ---------
    const clip = await host.page.evaluate(async () => {
        const c = document.createElement('canvas');
        c.width = 320;
        c.height = 180;
        const g = c.getContext('2d');
        const ac = new AudioContext();
        const osc = ac.createOscillator();
        osc.frequency.value = 440;
        const dest = ac.createMediaStreamDestination();
        osc.connect(dest);
        osc.start();
        const stream = c.captureStream(15);
        stream.addTrack(dest.stream.getAudioTracks()[0]);
        const mr = new MediaRecorder(stream, { mimeType: 'video/webm;codecs=vp8,opus' });
        const parts = [];
        mr.ondataavailable = (e) => e.data.size && parts.push(e.data);
        let f = 0;
        const iv = setInterval(() => {
            g.fillStyle = 'hsl(' + ((f * 12) % 360) + ',70%,50%)';
            g.fillRect(0, 0, 320, 180);
            g.fillStyle = '#fff';
            g.font = 'bold 48px sans-serif';
            g.fillText('CLIP ' + f, 40, 110);
            f++;
        }, 66);
        mr.start();
        await new Promise((r) => setTimeout(r, 3000));
        await new Promise((r) => {
            mr.onstop = r;
            mr.stop();
        });
        clearInterval(iv);
        osc.stop();
        ac.close();
        const buf = new Uint8Array(await new Blob(parts, { type: 'video/webm' }).arrayBuffer());
        let bin = '';
        for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
        return btoa(bin);
    });
    await host.page.click('[data-pro="edit-toggle"]');
    await host.page.click('#mtProSrcHead [data-pro="add"][data-t="video"]');
    await host.page.waitForSelector('#mtProPick [data-pro-upload]', { state: 'attached', timeout: 8000 });
    await host.page.setInputFiles('#mtProPick [data-pro-upload]', { name: 'qa-clip.webm', mimeType: 'video/webm', buffer: Buffer.from(clip, 'base64') });
    const clipAdded = await host.page.waitForFunction(() => (window.Meet.stage.scene.scenes || []).some((s) => s.items.some((i) => i.t === 'video' && i.mid)), null, { timeout: 90000 }).then(() => true, () => false);
    check('an uploaded video clip becomes a clip source (in the preview)', clipAdded, clipAdded ? null : { pick: await host.page.locator('#mtProPick').innerText().catch(() => '') });
    if (clipAdded) {
        await setBox(host.page, 600, 300, 720, 405);
        await host.page.click('[data-pro="edit-toggle"]');
        const silentInPreview = await meterMax(host.page, 'clips', 1500);
        await host.page.click('[data-pro="tr"][data-k="cut"]');
        await host.page.click('.mt-pv-go');
        await host.page.waitForTimeout(1500);
        const clipsLive = await meterMax(host.page, 'clips', 2500);
        check('the clip is silent in the preview and heard (Video clips meter) once live', silentInPreview < 0.01 && clipsLive > 0.01, { silentInPreview, clipsLive });
        const guestClip = await guest.page.waitForFunction(() => [...document.querySelectorAll('video')].some((v) => /\/media\/public\//.test(v.currentSrc) && v.readyState >= 2 && !v.paused), null, { timeout: 15000 }).then(() => true, () => false);
        check('the guest plays the clip too', guestClip);
        await host.page.waitForTimeout(800);
        await Promise.all([stagePng(host, '06b-clip-stage-host'), stagePng(guest, '06b-clip-stage-guest')]);
        await host.page.click('[data-pro="tr"][data-k="fade"]');
    }

    // --- performance with the sources on the stage ----------------------------------------------
    await host.page.click('[data-pro="scene-live"], [data-pro="scene-pick"]').catch(() => null);
    const fps = await host.page.evaluate(async () => {
        const out = [];
        for (let i = 0; i < 6; i++) {
            await new Promise((r) => setTimeout(r, 500));
            out.push(window.Meet.stage.fps);
        }
        return out;
    });
    note('host stage frames per second (scene 1 live: 7 sources incl. a playing clip; scene 2 in the preview)', { fps });
    await host.page.click('[data-pro-studio]');
    note('host stage frames per second (scene 1 live, Studio mode off)', { fps: await fpsOf(host.page) });
    await host.page.click('[data-pro-studio]');

    // --- the audio mixer --------------------------------------------------------------------------
    await host.page.evaluate(() => {
        const d = document.querySelector('[data-pro-sec="mixer"]');
        if (d && !d.open) d.open = true;
    });
    await host.page.waitForSelector('[data-pro-fader="mic"]', { timeout: 5000 });
    await host.page.waitForTimeout(600);
    const mic100 = await micRatio(host.page, 3000);
    await setFader(host.page, 'mic', 0);
    await host.page.waitForTimeout(300);
    const mic0 = await micRatio(host.page, 2500);
    await setFader(host.page, 'mic', 150);
    await host.page.waitForTimeout(300);
    const mic150 = await micRatio(host.page, 3000);
    const meterStyle = await host.page.$eval('[data-mx-meter="mic"]', (el) => el.style.clipPath);
    await setFader(host.page, 'mic', 100);
    check('the mic fader moves the mic meter (0% silent, 150% louder) and the recording gain', mic100.max > 0.01 && mic0.max === 0 && mic150.ratio > 1.3 && mic100.ratio > 0.9 && mic100.ratio < 1.1 && mic150.recGain === 1.5 && mic0.recGain === 0, { mic100, mic0, mic150, meterStyle });
    const master = await meterMax(host.page, 'master', 2500);
    const guestCh = await meterMax(host.page, ids.guest, 2500);
    check('the recording mix meter moves', master > 0.005, { master, guestChannel: guestCh });
    const routed = await host.page.evaluate(() => ({ routed: window.Meet.mixer.routed, sending: !!window.Meet.media.micTrack, live: window.Meet.media.micTrack && window.Meet.media.micTrack.readyState }));
    const audioIn = async () => guest.page.evaluate(async () => {
        let bytes = 0;
        for (const p of window.Meet.rtc.peers.values()) (await p.pc.getStats()).forEach((r) => r.type === 'inbound-rtp' && r.kind === 'audio' && (bytes += r.bytesReceived || 0));
        return bytes;
    });
    const a1 = await audioIn();
    await guest.page.waitForTimeout(1500);
    const a2 = await audioIn();
    check('after the mixer takes over the mic, the guest still hears the host', a2 > a1, { ...routed, bytes: [a1, a2] });
    await host.page.evaluate(() => document.querySelector('[data-pro-sec="mixer"]').scrollIntoView());
    await shot(host, '07-mixer-host');

    // --- a short recording saves -----------------------------------------------------------------
    const canRecord = await host.page.evaluate(() => window.Meet.recorder.available());
    if (!canRecord) {
        note('recording is not available in this browser', {});
    } else {
        await host.page.evaluate(() => {
            window.__saved = null;
            window.Meet.on('rec-saved', (info) => (window.__saved = { id: info.id, video: info.uploaded && info.uploaded.video }));
            return window.Meet.recorder.start({ quality: '720' });
        });
        await host.page.waitForTimeout(1500);
        await stagePng(host, '08-recording-stage-frame');
        const watermark = await host.page.evaluate(() => !!window.Meet.C.watermark);
        await host.page.keyboard.press('Escape');
        await host.page.evaluate(() => document.activeElement && document.activeElement.blur());
        await host.page.keyboard.press('Shift+Digit1'); // a switch to scene 1 while recording
        await host.page.waitForTimeout(2500);
        await host.page.evaluate(() => window.Meet.recorder.stop());
        // it is saved on this computer first; the host then chooses to upload it
        const asked = await host.page.waitForSelector('#mtAsk.show button[data-ask-value="upload"]', { timeout: 60000 }).then(() => true, () => false);
        check('stopping asks whether to upload the recording', asked);
        if (asked) await host.page.click('#mtAsk button[data-ask-value="upload"]');
        const saved = await host.page.waitForFunction(() => window.__saved, null, { timeout: 120000 }).then((h) => h.jsonValue(), () => null);
        check('a short recording saves', !!(saved && saved.video), { saved, freePlanMark: watermark });
    }

    // --- the Studio panel on a phone-sized screen -------------------------------------------------
    await host.page.setViewportSize({ width: 412, height: 880 });
    await host.page.waitForTimeout(900);
    if (!(await host.page.locator('#mtProScenes').isVisible().catch(() => false))) {
        await host.page.click('#mtStudioBtn').catch(() => null);
        await host.page.waitForTimeout(600);
    }
    await host.page.evaluate(() => document.getElementById('mtStudioPro').scrollIntoView());
    const phone = await host.page.evaluate(() => ({ sources: !!document.getElementById('mtProSources'), note: (document.querySelector('#mtProScenes .mt-pro-note') || {}).textContent || '', layer: !document.querySelector('.mt-studio-layer') || document.querySelector('.mt-studio-layer').hidden }));
    check('on a phone the Studio panel switches scenes (editing stays on computers)', !phone.sources && /computer/.test(phone.note) && phone.layer, phone);
    await shot(host, '09-studio-phone-host');
    const before = (await scene(host.page)).live;
    const target = (await scene(host.page)).scenes.find((s) => s.id !== before).id;
    await host.page.click(`[data-pro="scene-pick"][data-id="${target}"]`);
    const switched = await guest.page.waitForFunction((id) => window.Meet.stage.scene.live === id, target, { timeout: 6000 }).then(() => true, () => false);
    check('tapping a scene on the phone puts it live for everyone', switched);
    await host.page.waitForTimeout(1200);
    await shot(host, '10-phone-after-switch-host');

    // --- console --------------------------------------------------------------------------------
    for (const who of everyone) {
        check(`${who.label}: no console errors`, who.errors.length === 0, who.errors.length ? who.errors.slice(0, 8) : null);
        if (who.noise.length) note(`${who.label}: console errors from the machine's fake devices`, who.noise.slice(0, 3));
        if (who.warnings.length) note(`${who.label}: Meet warnings`, who.warnings.slice(0, 6));
    }
} catch (e) {
    check('run finished without an exception', false, { error: String(e && e.stack ? e.stack : e) });
    for (const who of everyone) await shot(who, 'zz-failure-' + who.label).catch(() => null);
    for (const who of everyone) if (who.errors.length) note(`${who.label}: console errors`, who.errors.slice(0, 8));
} finally {
    fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify({ base, at: new Date().toISOString(), results, errors: Object.fromEntries(everyone.map((w) => [w.label, w.errors])) }, null, 2));
    for (const b of browsers) await b.close().catch(() => null);
}

console.log(problems.length ? `\n${problems.length} check(s) failed.` : '\nAll checks passed.');
process.exit(problems.length ? 1 : 0);
