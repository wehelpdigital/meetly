#!/usr/bin/env node
/**
 * Renders public/favicon.ico (16, 32 and 48 px PNGs in one ICO) from the SVG mark.
 * (The PNG icons and og-image in public/brand were rendered with the marketing pages.)
 *
 *   QA_CHROME=<path to chrome-headless-shell> node qa/brand-assets.mjs
 */
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = (p) => path.join(root, 'public', p);
const mark = fs.readFileSync(pub('brand/meetly-mark.svg'), 'utf8');

const browser = await chromium.launch(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {});
const page = await browser.newPage({ deviceScaleFactor: 1 });

async function svgPng(svg, size) {
    await page.setViewportSize({ width: size, height: size });
    await page.setContent(`<html><body style="margin:0;background:transparent">${svg.replace('<svg ', `<svg width="${size}" height="${size}" `)}</body></html>`);
    return page.screenshot({ omitBackground: true, clip: { x: 0, y: 0, width: size, height: size } });
}

const sizes = [16, 32, 48];
const pngs = [];
for (const s of sizes) pngs.push(await svgPng(mark, s));
const header = Buffer.alloc(6 + 16 * pngs.length);
header.writeUInt16LE(0, 0);
header.writeUInt16LE(1, 2);
header.writeUInt16LE(pngs.length, 4);
let offset = header.length;
pngs.forEach((png, i) => {
    const e = 6 + i * 16;
    header.writeUInt8(sizes[i], e);
    header.writeUInt8(sizes[i], e + 1);
    header.writeUInt16LE(1, e + 4);
    header.writeUInt16LE(32, e + 6);
    header.writeUInt32LE(png.length, e + 8);
    header.writeUInt32LE(offset, e + 12);
    offset += png.length;
});
fs.writeFileSync(pub('favicon.ico'), Buffer.concat([header, ...pngs]));

await browser.close();
console.log('favicon.ico written.');
