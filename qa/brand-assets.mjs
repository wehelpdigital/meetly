#!/usr/bin/env node
/**
 * Renders the LemonJuice.io brand files in public/ from the SVG mark (public/brand/lemonjuice-mark.svg):
 *   favicon.svg, favicon.ico (16, 32 and 48 px PNGs in one ICO), brand/lemonjuice-mark-192.png and -512.png,
 *   brand/lemonjuice-maskable-512.png (full bleed, the slice inside the safe zone), brand/apple-touch-icon.png,
 *   brand/lemonjuice-logo.png and -logo-white.png (mark + wordmark, 2x, for e-mails) and brand/og-image.png (1200 × 630).
 * The mark: a lemon-yellow squircle with a lemon slice a shade darker (#FAB005, rind #E67700), so the lemon shows on the yellow.
 * The wordmark is set in SALTED LEMONS (public/fonts/salted-lemons, one weight, 0.025em apart), as x-brand.logo is; the share
 * picture's headline in LEMON MILK Bold (public/fonts/lemon-milk, capitals), as the website's headings are; its last line in
 * Outfit, loaded from Bunny Fonts, so the machine needs the internet.
 *
 * The Windows Streamer keeps its own icon (resources/streamer/app.ico, used by resources/streamer/build.ps1): it is
 * written only with --streamer, and then the .exe must be built again and its download checked.
 *
 *   QA_CHROME=<path to chrome or chrome-headless-shell> node qa/brand-assets.mjs [--streamer]
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = (p) => path.join(root, 'public', p);
const mark = fs.readFileSync(pub('brand/lemonjuice-mark.svg'), 'utf8');
const sized = (svg, size) => svg.replace('<svg ', `<svg width="${size}" height="${size}" `);
/** The slice alone (no squircle), for icons that sit on a full yellow square. */
const inner = mark.replace(/<rect[^>]*\/>/, '').replace(/<defs>[\s\S]*?<\/defs>/, '');
const brandFont = fs.readFileSync(pub('fonts/salted-lemons/SaltedLemons-Regular.woff2')).toString('base64');
const headingFont = fs.readFileSync(pub('fonts/lemon-milk/LEMONMILK-Bold.woff2')).toString('base64');
const font = '<link rel="stylesheet" href="https://fonts.bunny.net/css?family=outfit:600,800">'
    + `<style>@font-face{font-family:"Salted Lemons";font-weight:400;src:url(data:font/woff2;base64,${brandFont}) format("woff2")}`
    + `@font-face{font-family:"Lemon Milk";font-weight:700;src:url(data:font/woff2;base64,${headingFont}) format("woff2")}</style>`;
/** The wordmark's words in SALTED LEMONS, as x-brand.logo draws them (0.5px apart at 20px). */
const words = (px, io) => `<span style="font:400 ${px}px/1 'Salted Lemons',sans-serif;letter-spacing:0.025em">LemonJuice<span style="color:${io}">.io</span></span>`;

const browser = await chromium.launch(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {});
const page = await browser.newPage({ deviceScaleFactor: 1 });

/** A PNG of html, width × height; width 'fit': as wide as the html's first element. */
async function shot(html, width, height, scale = 1, transparent = true) {
    const viewport = { width: width === 'fit' ? 1200 : width, height };
    if (scale === 1) await page.setViewportSize(viewport);
    const p = scale === 1 ? page : await browser.newPage({ deviceScaleFactor: scale, viewport });
    await p.setContent(`<html><head>${font}</head><body style="margin:0;background:transparent">${html}</body></html>`, { waitUntil: 'networkidle' });
    await p.evaluate(() => document.fonts.ready);
    if (width === 'fit') {
        width = Math.ceil(await p.evaluate(() => document.body.firstElementChild.getBoundingClientRect().width));
        await p.setViewportSize({ width, height });
    }
    const png = await p.screenshot({ omitBackground: transparent, clip: { x: 0, y: 0, width, height } });
    if (p !== page) await p.close();
    return png;
}

const write = (file, data) => {
    fs.writeFileSync(pub(file), data);
    console.log('wrote public/' + file);
};

/** PNG images of the mark at each size, in one ICO file (Windows reads PNG entries since Vista). */
async function ico(sizes) {
    const pngs = [];
    for (const s of sizes) pngs.push(await shot(sized(mark, s), s, s));
    const header = Buffer.alloc(6 + 16 * pngs.length);
    header.writeUInt16LE(0, 0);
    header.writeUInt16LE(1, 2);
    header.writeUInt16LE(pngs.length, 4);
    let offset = header.length;
    pngs.forEach((png, i) => {
        const e = 6 + 16 * i;
        header.writeUInt8(sizes[i] % 256, e); // 256 is written as 0
        header.writeUInt8(sizes[i] % 256, e + 1);
        header.writeUInt8(0, e + 2);
        header.writeUInt8(0, e + 3);
        header.writeUInt16LE(1, e + 4);
        header.writeUInt16LE(32, e + 6);
        header.writeUInt32LE(png.length, e + 8);
        header.writeUInt32LE(offset, e + 12);
        offset += png.length;
    });
    return Buffer.concat([header, ...pngs]);
}

// the mark itself
write('favicon.svg', mark);
write('brand/lemonjuice-mark-192.png', await shot(sized(mark, 192), 192, 192));
write('brand/lemonjuice-mark-512.png', await shot(sized(mark, 512), 512, 512));

// full-bleed icons: yellow to the edges, the slice small enough for any mask (maskable safe zone: the middle 80%)
const bleed = (size, k) => `<div style="width:${size}px;height:${size}px;background:linear-gradient(160deg,#FFE45C,#FFD43B 60%,#FCC419);display:grid;place-items:center">`
    + `<svg width="${Math.round(size * k)}" height="${Math.round(size * k)}" viewBox="4 4 56 56">${inner.replace(/^<svg[^>]*>|<\/svg>\s*$/g, '')}</svg></div>`;
write('brand/lemonjuice-maskable-512.png', await shot(bleed(512, 0.7), 512, 512, 1, false));
write('brand/apple-touch-icon.png', await shot(bleed(180, 0.86), 180, 180, 1, false));

// the logo for e-mails: mark + wordmark, twice the size it is shown at (48 px high, as wide as the words)
const logo = (text, io) => `<div style="display:inline-flex;align-items:center;gap:9px;padding:4px 2px;color:${text}">${sized(mark, 40)}${words(30, io)}</div>`;
write('brand/lemonjuice-logo.png', await shot(logo('#1C1D16', '#278A3B'), 'fit', 48, 2));
write('brand/lemonjuice-logo-white.png', await shot(logo('#FFFDF5', '#FFE15E'), 'fit', 48, 2));

// the picture shared links show (1200 × 630)
const slice = (size, x, y, rot, opacity) => `<svg style="position:absolute;left:${x}px;top:${y}px;transform:rotate(${rot}deg);opacity:${opacity}" width="${size}" height="${size}" viewBox="0 0 100 100">`
    + '<circle cx="50" cy="50" r="48" fill="#F59F00"/><circle cx="50" cy="50" r="44" fill="#FFFDF0"/><circle cx="50" cy="50" r="37" fill="#FFDD57"/>'
    + '<path d="M50 50V14M50 50l31.2 18M50 50l-31.2 18M50 50l31.2-18M50 50l-31.2-18M50 50v36" fill="none" stroke="#FFFDF0" stroke-width="3.6" stroke-linecap="round"/><circle cx="50" cy="50" r="5" fill="#FFFDF0"/></svg>';
const og = `<div style="position:relative;width:1200px;height:630px;overflow:hidden;background:#FFFDF5;font-family:Outfit,sans-serif">`
    + `<div style="position:absolute;inset:0;background:radial-gradient(circle at 85% 10%,#FFF6C4 0,transparent 45%),radial-gradient(circle at 10% 100%,#FFEC94 0,transparent 40%)"></div>`
    + slice(420, 930, -190, 14, 1) + slice(230, 990, 430, -18, 0.9) + slice(160, -50, 470, 10, 0.75)
    + `<div style="position:absolute;left:88px;top:92px;display:flex;align-items:center;gap:18px;color:#1C1D16">${sized(mark, 84)}${words(56, '#278A3B')}</div>`
    + `<div style="position:absolute;left:88px;top:236px;width:900px;font:700 54px/1.24 'Lemon Milk',sans-serif;text-transform:uppercase;color:#1C1D16">Don’t create a meeting.<br><span style="background:linear-gradient(transparent 58%,#FFE15E 58%,#FFE15E 92%,transparent 92%);padding:0 6px">Create everything.</span></div>`
    + `<div style="position:absolute;left:88px;top:420px;font-weight:600;font-size:28px;color:#555344">Meetings, webinars, live shows, videos, sounds and contacts</div></div>`;
write('brand/og-image.png', await shot(og, 1200, 630, 1, false));

// favicon.ico: 16, 32 and 48 px PNGs in one ICO
write('favicon.ico', await ico([16, 32, 48]));

// the Streamer's .exe icon (only on request): every size Windows asks for, from the taskbar to Explorer's large icons
if (process.argv.includes('--streamer')) {
    fs.writeFileSync(path.join(root, 'resources/streamer/app.ico'), await ico([16, 20, 24, 32, 40, 48, 64, 96, 128, 256]));
    console.log('wrote resources/streamer/app.ico (build the Streamer again: resources/streamer/build.ps1)');
}

await browser.close();
