#!/usr/bin/env node
/**
 * Writes resources/css/dark.css, the dark look of every themed page (App\Support\Theme), from the light colours:
 * the custom scales in resources/css/app.css (@theme) and Tailwind's own palettes (node_modules/tailwindcss/theme.css).
 *
 * How the dark look works, so 170 views follow it without a dark: class on each:
 *   - html.dark changes the colour variables the utilities read. ink turns over (text-ink-900 becomes near-white,
 *     bg-ink-50 a dark surface), cream becomes the dark page, the light tints of every palette (50–200) become dark
 *     tints and its dark shades (700–950, used for text on those tints) become light ones. The bright middle
 *     (300–600: buttons, dots, icons) stays.
 *   - bg-white and its see-through steps read --lj-white: white, or the dark surface in the dark look.
 *   - Parts that are dark or strongly coloured on purpose (the app's side menu, dark sections, lemon and green
 *     buttons, badges on solid colours) get the light values back, so their text stays as designed: any element
 *     with one of the RESTORE classes below, or class "stay-dark". "stay-light" does the same for a part that must
 *     stay light in both looks (a preview of a light guest page).
 *   - The see-through dark layers behind windows (bg-ink-950/60…) stay dark, and coloured text in the 600 shade
 *     (errors, links) takes a lighter shade that reads on dark.
 *
 *   node qa/dark-theme.mjs        (then npm run build)
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

/** --color-NAME-STEP values: the app's own scales win over Tailwind's. */
const light = {};
for (const src of [read('node_modules/tailwindcss/theme.css'), read('resources/css/app.css')]) {
    for (const m of src.matchAll(/--color-([a-z]+)-(\d+):\s*([^;]+);/g)) {
        (light[m[1]] ??= {})[m[2]] = m[3].trim();
    }
}
const cream = read('resources/css/app.css').match(/--color-cream:\s*([^;]+);/)[1].trim();

const PAGE = '#13140f';
const SURFACE = '#1c1d16';

/** ink turned over: steps chosen so text keeps at least 4.5:1 on the page and on surfaces */
const INK = {
    50: '#23241c',
    100: '#2e2f26',
    200: '#3d3e33',
    300: '#56564a',
    400: '#8f8d79',
    500: '#aaa894',
    600: '#c4c2ae',
    700: '#dad9ca',
    800: '#e9e8dd',
    900: '#f4f3ea',
    950: '#fbfaf4',
};

/** palettes the views use (others keep their light values) */
const PALETTES = ['lemon', 'brand', 'accent', 'red', 'amber', 'emerald', 'green', 'yellow', 'orange', 'sky', 'blue', 'pink', 'gray'];
const TINT = { 50: 13, 100: 19, 200: 30 };
const LIGHTEN = { 700: '300', 800: '200', 900: '100', 950: '50' };
/** text in these shades reads poorly on dark: it takes the 400 shade */
const TEXT_LIFT = ['600'];

/** Elements whose own colours are dark or strong on purpose: their part of the page keeps the light values. */
const RESTORE = [
    'stay-dark', 'stay-light', 'btn-primary', 'btn-leaf', 'btn-accent', 'btn-dark', 'btn-danger',
    'bg-ink-950', 'bg-ink-900', 'bg-ink-800', 'bg-gray-900', 'bg-gray-800', 'bg-gray-700', 'bg-black',
    'bg-lemon-300', 'bg-lemon-400', 'bg-lemon-500',
    'bg-brand-500', 'bg-brand-600', 'bg-brand-700', 'bg-brand-800', 'bg-brand-900',
    'bg-accent-400', 'bg-accent-500', 'bg-accent-600',
    'bg-red-500', 'bg-red-600', 'bg-red-700', 'bg-emerald-500', 'bg-emerald-600',
    'bg-amber-400', 'bg-amber-500', 'bg-yellow-300', 'bg-pink-500',
    'from-brand-500', 'from-brand-600', 'from-brand-700', 'from-brand-800', 'from-brand-900', 'from-accent-500', 'from-accent-700', 'from-lemon-300', 'from-lemon-400', 'from-ink-800',
];

/** see-through dark layers (behind windows, over pictures) that must stay dark */
const OVERLAY_STEPS = { 'ink-950': [60, 65, 70, 75, 80, 85, 90], 'ink-900': [5, 10, 20, 60, 70, 80, 90], black: [40, 50, 55, 60, 70, 80] };

/** bg-white steps: the solid ones are surfaces, the faint ones highlights on dark parts */
const WHITE_STEPS = [5, 6, 8, 10, 15, 20, 25, 30, 40, 50, 60, 70, 75, 80, 85, 90, 95];

const lines = [];
const out = (s = '') => lines.push(s);
const sel = (classes) => classes.map((c) => `[class~="${c}"]`).join(',\n');

out('/*');
out(' * The dark look (html.dark), written by qa/dark-theme.mjs: change that script, not this file.');
out(' * Light values come back inside .stay-dark and the classes listed under "keep the light values".');
out(' */');
out();
// --lj-page and --lj-surface are the page and card colours of the look, never given back inside the parts that keep
// the light values: a ring that must match the card or page around a coloured badge (ring-(--lj-surface)) uses them.
out(':root {');
out('    --lj-white: #fff;');
out(`    --lj-page: ${cream};`);
out('    --lj-surface: #fff;');
out('}');
out();

// ---- dark values -------------------------------------------------------------------------------
out('.dark {');
out('    color-scheme: dark;');
out(`    --lj-white: ${SURFACE};`);
out(`    --lj-page: ${PAGE};`);
out(`    --lj-surface: ${SURFACE};`);
out(`    --color-cream: ${PAGE};`);
for (const [step, value] of Object.entries(INK)) out(`    --color-ink-${step}: ${value};`);
for (const p of PALETTES) {
    const scale = light[p];
    if (!scale) continue;
    for (const [step, pct] of Object.entries(TINT)) out(`    --color-${p}-${step}: color-mix(in oklab, ${scale[500]} ${pct}%, ${SURFACE});`);
    for (const [step, from] of Object.entries(LIGHTEN)) out(`    --color-${p}-${step}: ${scale[from]};`);
}
out('}');
out();

// ---- light values back where the colours are dark or strong on purpose ---------------------------
out('/* keep the light values */');
out(`.dark :is(\n${sel(RESTORE)}\n),\n.dark .stay-dark {`);
out('    color-scheme: light;');
out('    --lj-white: #fff;');
out(`    --color-cream: ${cream};`);
for (const step of Object.keys(INK)) out(`    --color-ink-${step}: ${light.ink[step]};`);
for (const p of PALETTES) {
    const scale = light[p];
    if (!scale) continue;
    for (const step of [...Object.keys(TINT), ...Object.keys(LIGHTEN)]) out(`    --color-${p}-${step}: ${scale[step]};`);
}
out('}');
out();
out('/* a dark-on-purpose part (the side menu, dark sections) keeps its dark form controls and scrollbars */');
out(`.dark :is(${['stay-dark', 'bg-ink-950', 'bg-ink-900', 'bg-ink-800', 'bg-black'].map((c) => `[class~="${c}"]`).join(', ')}) {`);
out('    color-scheme: dark;');
out('}');
out();
out('@media print {');
out('    .dark {');
out('        color-scheme: light;');
out('        --lj-white: #fff;');
out(`        --lj-page: ${cream};`);
out('        --lj-surface: #fff;');
out(`        --color-cream: ${cream};`);
for (const step of Object.keys(INK)) out(`        --color-ink-${step}: ${light.ink[step]};`);
for (const p of PALETTES) {
    const scale = light[p];
    if (!scale) continue;
    for (const step of [...Object.keys(TINT), ...Object.keys(LIGHTEN)]) out(`        --color-${p}-${step}: ${scale[step]};`);
}
out('    }');
out('}');
out();

// ---- utilities that must not follow the swap ----------------------------------------------------------
// In the utilities layer, after Tailwind's own: an explicit dark: utility (html.dark, a little more specific) still wins.
out('@layer utilities {');
out('    /* white surfaces follow --lj-white (white, or the dark surface) */');
out('    .bg-white { background-color: var(--lj-white); }');
for (const n of WHITE_STEPS) out(`    .bg-white\\/${n} { background-color: color-mix(in oklab, var(--lj-white) ${n}%, transparent); }`);
for (const v of ['hover', 'focus']) {
    out(`    .${v}\\:bg-white:${v} { background-color: var(--lj-white); }`);
    for (const n of WHITE_STEPS) out(`    .${v}\\:bg-white\\/${n}:${v} { background-color: color-mix(in oklab, var(--lj-white) ${n}%, transparent); }`);
}
out('    .ring-white { --tw-ring-color: var(--lj-white); }');
out('    .from-white { --tw-gradient-from: var(--lj-white); }');
out('    .to-white { --tw-gradient-to: var(--lj-white); }');
out();
out('    /* see-through dark layers stay dark */');
const lightHex = { 'ink-950': light.ink[950], 'ink-900': light.ink[900], black: '#000' };
for (const [name, steps] of Object.entries(OVERLAY_STEPS)) {
    for (const n of steps) out(`    .dark .bg-${name}\\/${n} { background-color: color-mix(in oklab, ${lightHex[name]} ${n}%, transparent); }`);
}
out(`    .dark .hover\\:bg-ink-950:hover { background-color: ${light.ink[950]}; }`);
out();
out('    /* coloured text in the 600 shade takes the 400 shade on dark (errors, links, figures), outside the parts that keep the light values */');
const restoreWhere = RESTORE.map((c) => `[class~="${c}"]`).join(', ');
for (const p of PALETTES) {
    if (!light[p]) continue;
    for (const step of TEXT_LIFT) out(`    .dark .text-${p}-${step}:not(:where(${restoreWhere}) *) { color: ${light[p][400]}; }`);
}
out();
out('    /* shadows: darker, so cards still lift off the dark page */');
out('    .dark :is(.shadow-soft, .shadow-lift, .shadow-xs, .shadow-sm, .shadow, .shadow-md, .shadow-lg, .shadow-xl, .shadow-2xl) { --tw-shadow-color: rgb(0 0 0 / 0.5); }');
out('}');
out();

fs.writeFileSync(path.join(root, 'resources/css/dark.css'), lines.join('\n') + '\n');
console.log(`resources/css/dark.css: ${lines.length} lines`);
