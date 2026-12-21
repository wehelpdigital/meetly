/*
 * Meetly video editor: colour (Studio.R.prep), loaded after studio-fx.js.
 *
 * A clip's picture is cropped and coloured here before the compositor draws
 * it: hand adjustments (item.adj, R.ADJ: exposure, contrast, highlights,
 * shadows, temperature...), the filters made of them (R.LOOKS with g), a
 * filter file of the user's own (item.lut: a .cube, R.CUBES), sharpening, and
 * a green screen taken out (item.key).
 *
 * All the colour maths becomes one 33 x 33 x 33 table (R.lutOf), so any number
 * of adjustments costs the same: the graphics card looks each pixel up in it
 * (WebGL 2), or this file does, slower, where there is none. The preview and
 * the finished video go through the same code.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const N = 33;

    /** The hand adjustments, all -1..1 (or 0..1) with 0 = as it was filmed. */
    R.ADJ = {
        exposure: { label: 'Exposure', group: 'light' },
        brightness: { label: 'Brightness', group: 'light' },
        contrast: { label: 'Contrast', group: 'light' },
        highlights: { label: 'Highlights', group: 'light' },
        shadows: { label: 'Shadows', group: 'light' },
        whites: { label: 'Whites', group: 'light' },
        blacks: { label: 'Blacks', group: 'light' },
        saturation: { label: 'Saturation', group: 'color' },
        vibrance: { label: 'Vibrance', group: 'color' },
        temp: { label: 'Warmth', group: 'color' },
        tint: { label: 'Tint', group: 'color' },
        hue: { label: 'Hue', group: 'color' },
        fade: { label: 'Fade', group: 'detail', min: 0 },
        sharpen: { label: 'Sharpen', group: 'detail', min: 0 },
    };
    R.ADJ_GROUPS = { light: 'Light', color: 'Colour', detail: 'Detail' };

    /** Filter files the user opened: id -> { size, data (Float32Array of r, g, b), lo, hi }. */
    R.CUBES = new Map();

    /** The text of a .cube file as { size, data, lo, hi }. Throws with a message for people. */
    R.parseCube = function (text) {
        let size = 0;
        const data = [];
        let lo = [0, 0, 0], hi = [1, 1, 1];
        for (const raw of String(text).split(/\r?\n/)) {
            const line = raw.trim();
            if (!line || line[0] === '#' || /^TITLE/i.test(line)) continue;
            const m = /^LUT_3D_SIZE\s+(\d+)/i.exec(line);
            if (m) {
                size = Number(m[1]);
                continue;
            }
            if (/^LUT_1D_SIZE/i.test(line)) throw new Error('This is a 1D filter file. The editor takes 3D .cube files.');
            const v = line.split(/\s+/);
            if (/^DOMAIN_MIN/i.test(line)) lo = v.slice(1, 4).map(Number);
            else if (/^DOMAIN_MAX/i.test(line)) hi = v.slice(1, 4).map(Number);
            else if (/^[-+.\d]/.test(line) && v.length >= 3) data.push(Number(v[0]), Number(v[1]), Number(v[2]));
        }
        if (size < 2 || size > 129 || data.length !== size * size * size * 3 || data.some((n) => !Number.isFinite(n))) {
            throw new Error('This filter file could not be read. It should be a 3D .cube file.');
        }
        return { size, data: new Float32Array(data), lo, hi };
    };

    function cubeAt(cube, r, g, b, out) {
        const n = cube.size, d = cube.data;
        const p = [r, g, b].map((v, i) => clamp((v - cube.lo[i]) / Math.max(1e-6, cube.hi[i] - cube.lo[i]), 0, 1) * (n - 1));
        const r0 = Math.floor(p[0]), g0 = Math.floor(p[1]), b0 = Math.floor(p[2]);
        const fr = p[0] - r0, fg = p[1] - g0, fb = p[2] - b0;
        const r1 = Math.min(n - 1, r0 + 1), g1 = Math.min(n - 1, g0 + 1), b1 = Math.min(n - 1, b0 + 1);
        for (let c = 0; c < 3; c++) {
            const at = (x, y, z) => d[(z * n * n + y * n + x) * 3 + c];
            const top = (at(r0, g0, b0) * (1 - fr) + at(r1, g0, b0) * fr) * (1 - fg) + (at(r0, g1, b0) * (1 - fr) + at(r1, g1, b0) * fr) * fg;
            const bot = (at(r0, g0, b1) * (1 - fr) + at(r1, g0, b1) * fr) * (1 - fg) + (at(r0, g1, b1) * (1 - fr) + at(r1, g1, b1) * fr) * fg;
            out[c] = top * (1 - fb) + bot * fb;
        }
    }

    const lum = (r, g, b) => 0.2126 * r + 0.7152 * g + 0.0722 * b;
    const smooth = (a, b, x) => {
        const q = clamp((x - a) / (b - a), 0, 1);
        return q * q * (3 - 2 * q);
    };
    function rgbOf(hex) {
        const n = parseInt(String(hex || '#808080').replace('#', '').slice(0, 6), 16) || 0;
        return [((n >> 16) & 255) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255];
    }

    /**
     * One colour (0..1) through a set of adjustments p: R.ADJ's keys, and for
     * filters also mono, sepia (0..1), split: { s, sa, h, ha } (a colour for
     * the shadows and one for the highlights, with how much of each).
     */
    function tone(c, p) {
        let r = c[0], g = c[1], b = c[2];
        if (p.exposure) {
            const k = Math.pow(2, p.exposure * 0.75);
            r *= k; g *= k; b *= k;
        }
        if (p.temp || p.tint) {
            const before = lum(r, g, b);
            r *= 1 + 0.22 * (p.temp || 0) + 0.06 * (p.tint || 0);
            g *= 1 + 0.03 * (p.temp || 0) - 0.13 * (p.tint || 0);
            b *= 1 - 0.24 * (p.temp || 0) + 0.06 * (p.tint || 0);
            const after = lum(r, g, b);
            if (after > 0.0001) {
                const k = before / after;
                r *= k; g *= k; b *= k;
            }
        }
        if (p.brightness) {
            const e = Math.pow(2, -p.brightness * 0.9);
            r = Math.pow(Math.max(0, r), e); g = Math.pow(Math.max(0, g), e); b = Math.pow(Math.max(0, b), e);
        }
        if (p.highlights || p.shadows || p.whites || p.blacks) {
            const L = clamp(lum(r, g, b), 0, 1);
            const hump = (x) => 1.9 * Math.sqrt(x) * Math.pow(1 - x, 3); // 0 at both ends, highest near the dark end
            let to = L + 0.42 * (p.shadows || 0) * hump(L) + 0.42 * (p.highlights || 0) * hump(1 - L);
            to += (p.whites || 0) * 0.22 * Math.pow(L, 3) + (p.blacks || 0) * 0.16 * Math.pow(1 - L, 5);
            to = Math.max(0, to);
            if (L > 0.02) {
                const k = to / L;
                r *= k; g *= k; b *= k;
            } else {
                r += to - L; g += to - L; b += to - L;
            }
        }
        if (p.contrast) {
            const k = p.contrast;
            const f = (x) => {
                if (k < 0) return 0.5 + (x - 0.5) * (1 + 0.7 * k);
                const v = clamp(x, 0, 1);
                const s = v < 0.5 ? 2 * v * v : 1 - 2 * (1 - v) * (1 - v);
                return 0.5 + (v + (s - v) * Math.min(1, k) - 0.5) * (1 + 0.25 * k);
            };
            r = f(r); g = f(g); b = f(b);
        }
        if (p.saturation || p.vibrance || p.mono) {
            const L = lum(r, g, b);
            const mx = Math.max(r, g, b), mn = Math.min(r, g, b);
            const now = mx > 0.001 ? (mx - mn) / mx : 0;
            let k = 1 + (p.saturation || 0) * (p.saturation > 0 ? 1.4 : 1);
            k *= 1 + (p.vibrance || 0) * (p.vibrance > 0 ? 1.3 * (1 - now) : 0.8 * (1 - 0.5 * now));
            k *= 1 - (p.mono || 0);
            r = L + (r - L) * k; g = L + (g - L) * k; b = L + (b - L) * k;
        }
        if (p.hue) {
            const a = p.hue * Math.PI, cs = Math.cos(a), sn = Math.sin(a);
            const y = 0.299 * r + 0.587 * g + 0.114 * b;
            const i = 0.596 * r - 0.274 * g - 0.322 * b, q = 0.211 * r - 0.523 * g + 0.312 * b;
            const i2 = i * cs - q * sn, q2 = i * sn + q * cs;
            r = y + 0.956 * i2 + 0.621 * q2; g = y - 0.272 * i2 - 0.647 * q2; b = y - 1.106 * i2 + 1.703 * q2;
        }
        if (p.sepia) {
            const sr = 0.393 * r + 0.769 * g + 0.189 * b, sg = 0.349 * r + 0.686 * g + 0.168 * b, sb = 0.272 * r + 0.534 * g + 0.131 * b;
            r += (sr - r) * p.sepia; g += (sg - g) * p.sepia; b += (sb - b) * p.sepia;
        }
        if (p.split) {
            const L = clamp(lum(r, g, b), 0, 1);
            const part = (hex, amount, w) => {
                if (!hex || !(amount > 0)) return;
                const t = rgbOf(hex), tl = lum(t[0], t[1], t[2]);
                const k = amount * w;
                r += (t[0] - tl) * k; g += (t[1] - tl) * k; b += (t[2] - tl) * k;
            };
            part(p.split.s, p.split.sa, 1 - smooth(0, 0.65, L));
            part(p.split.h, p.split.ha, smooth(0.35, 1, L));
        }
        if (p.fade) {
            const lift = 0.16 * p.fade, k = 1 - 0.24 * p.fade;
            r = r * k + lift; g = g * k + lift; b = b * k + lift;
        }
        c[0] = clamp(r, 0, 1); c[1] = clamp(g, 0, 1); c[2] = clamp(b, 0, 1);
        return c;
    }
    R.tone = tone;

    const zero = (p) => !p || !Object.keys(p).some((k) => k !== 'sharpen' && (typeof p[k] === 'object' ? p[k] : Number(p[k])));

    // ------------------------------------------------------------------
    // The table
    // ------------------------------------------------------------------

    const tables = new Map();
    /** The colour table of an item, or null when its colours stay as they are. */
    R.lutOf = function (item) {
        const look = R.LOOKS[item.look];
        const g = look && look.g ? look.g : null;
        const amount = item.lookAmount === undefined || item.lookAmount === null ? 1 : clamp(Number(item.lookAmount), 0, 1);
        const adj = zero(item.adj) ? null : item.adj;
        const cube = item.lut && R.CUBES.get(item.lut.id) ? item.lut : null;
        const cubeAmount = cube ? (cube.amount === undefined ? 1 : clamp(Number(cube.amount), 0, 1)) : 0;
        if (!adj && !(g && amount > 0) && !(cubeAmount > 0)) return null;
        const key = JSON.stringify([adj, g && amount > 0 ? [item.look, amount] : 0, cubeAmount > 0 ? [cube.id, cubeAmount] : 0]);
        const had = tables.get(key);
        if (had) return had;
        const data = new Float32Array(N * N * N * 4);
        const c = [0, 0, 0], before = [0, 0, 0], out = [0, 0, 0];
        const table = cubeAmount > 0 ? R.CUBES.get(cube.id) : null;
        let o = 0;
        for (let bi = 0; bi < N; bi++) {
            for (let gi = 0; gi < N; gi++) {
                for (let ri = 0; ri < N; ri++) {
                    c[0] = ri / (N - 1); c[1] = gi / (N - 1); c[2] = bi / (N - 1);
                    if (adj) tone(c, adj);
                    if (g && amount > 0) {
                        before[0] = c[0]; before[1] = c[1]; before[2] = c[2];
                        tone(c, g);
                        for (let i = 0; i < 3; i++) c[i] = before[i] + (c[i] - before[i]) * amount;
                    }
                    if (table) {
                        cubeAt(table, c[0], c[1], c[2], out);
                        for (let i = 0; i < 3; i++) c[i] += (out[i] - c[i]) * cubeAmount;
                    }
                    data[o++] = c[0]; data[o++] = c[1]; data[o++] = c[2]; data[o++] = 1;
                }
            }
        }
        const made = { key, data };
        if (tables.size > 60) tables.clear();
        tables.set(key, made);
        return made;
    };

    // ------------------------------------------------------------------
    // The graphics card
    // ------------------------------------------------------------------

    const VERT = '#version 300 es\nin vec2 p; out vec2 v; void main() { v = vec2(p.x * 0.5 + 0.5, 0.5 - p.y * 0.5); gl_Position = vec4(p, 0.0, 1.0); }';
    const FRAG = `#version 300 es
precision highp float; precision highp sampler3D;
uniform sampler2D src; uniform sampler3D lut;
uniform vec4 crop; uniform vec2 px; uniform float sharp; uniform float hasLut;
uniform vec4 key; uniform vec3 keyP;
in vec2 v; out vec4 o;
vec2 cc(vec3 c) { return vec2(-0.1687 * c.r - 0.3313 * c.g + 0.5 * c.b, 0.5 * c.r - 0.4187 * c.g - 0.0813 * c.b); }
void main() {
    vec2 uv = crop.xy + v * crop.zw;
    vec4 c = texture(src, uv);
    float a = c.a;
    if (sharp > 0.0) {
        vec3 n = (texture(src, uv + vec2(px.x, 0.0)).rgb + texture(src, uv - vec2(px.x, 0.0)).rgb + texture(src, uv + vec2(0.0, px.y)).rgb + texture(src, uv - vec2(0.0, px.y)).rgb) * 0.25;
        c.rgb = clamp(c.rgb + (c.rgb - n) * sharp * 2.6, 0.0, 1.0);
    }
    if (key.a > 0.5) {
        float d = distance(cc(c.rgb), cc(key.rgb));
        a *= smoothstep(keyP.x, keyP.x + keyP.y + 0.0001, d);
        float s = 1.0 - smoothstep(keyP.x, keyP.x + keyP.y + 0.05 + keyP.z * 0.35, d);
        float y = dot(c.rgb, vec3(0.2126, 0.7152, 0.0722));
        c.rgb = mix(c.rgb, vec3(y), s * keyP.z);
    }
    if (hasLut > 0.5) c.rgb = texture(lut, clamp(c.rgb, 0.0, 1.0) * ${((N - 1) / N).toFixed(8)} + ${(0.5 / N).toFixed(8)}).rgb;
    o = vec4(c.rgb * a, a);
}`;

    let gpu = null; // null: not tried, false: not there
    function openGpu() {
        if (R.noGpu) return false; // (tests: the slower way)
        if (gpu !== null) return gpu;
        gpu = false;
        try {
            const canvas = document.createElement('canvas');
            const gl = canvas.getContext('webgl2', { alpha: true, premultipliedAlpha: true, antialias: false, depth: false, stencil: false, powerPreference: 'high-performance' });
            if (!gl) return gpu;
            const shader = (type, code) => {
                const s = gl.createShader(type);
                gl.shaderSource(s, code);
                gl.compileShader(s);
                if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(s));
                return s;
            };
            const prog = gl.createProgram();
            gl.attachShader(prog, shader(gl.VERTEX_SHADER, VERT));
            gl.attachShader(prog, shader(gl.FRAGMENT_SHADER, FRAG));
            gl.linkProgram(prog);
            if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(prog));
            gl.useProgram(prog);
            const buf = gl.createBuffer();
            gl.bindBuffer(gl.ARRAY_BUFFER, buf);
            gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
            const at = gl.getAttribLocation(prog, 'p');
            gl.enableVertexAttribArray(at);
            gl.vertexAttribPointer(at, 2, gl.FLOAT, false, 0, 0);
            const u = {};
            ['src', 'lut', 'crop', 'px', 'sharp', 'hasLut', 'key', 'keyP'].forEach((k) => (u[k] = gl.getUniformLocation(prog, k)));
            const tex = gl.createTexture();
            gl.activeTexture(gl.TEXTURE0);
            gl.bindTexture(gl.TEXTURE_2D, tex);
            [[gl.TEXTURE_MIN_FILTER, gl.LINEAR], [gl.TEXTURE_MAG_FILTER, gl.LINEAR], [gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE], [gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE]]
                .forEach(([k, v]) => gl.texParameteri(gl.TEXTURE_2D, k, v));
            gl.uniform1i(u.src, 0);
            gl.uniform1i(u.lut, 1);
            gl.disable(gl.BLEND);
            // lost for a moment (the computer slept): try again on the next picture
            canvas.addEventListener('webglcontextlost', () => (gpu = null));
            gpu = { canvas, gl, u, tex, lut3: new Map() }; // lut3: a few tables stay on the card, by key
        } catch (e) {
            console.warn('Studio: colours are worked out without the graphics card', e);
            gpu = false;
        }
        return gpu;
    }

    function bindLut(G, table) {
        const gl = G.gl;
        gl.activeTexture(gl.TEXTURE1);
        let t = G.lut3.get(table.key);
        if (!t) {
            if (G.lut3.size > 12) {
                G.lut3.forEach((x) => gl.deleteTexture(x));
                G.lut3.clear();
            }
            t = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_3D, t);
            [[gl.TEXTURE_MIN_FILTER, gl.LINEAR], [gl.TEXTURE_MAG_FILTER, gl.LINEAR], [gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE], [gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE], [gl.TEXTURE_WRAP_R, gl.CLAMP_TO_EDGE]]
                .forEach(([k, v]) => gl.texParameteri(gl.TEXTURE_3D, k, v));
            gl.texImage3D(gl.TEXTURE_3D, 0, gl.RGBA16F, N, N, N, 0, gl.RGBA, gl.FLOAT, table.data);
            G.lut3.set(table.key, t);
        } else {
            gl.bindTexture(gl.TEXTURE_3D, t);
        }
        gl.activeTexture(gl.TEXTURE0);
    }

    // ------------------------------------------------------------------
    // Without it
    // ------------------------------------------------------------------

    let slow = null;
    function onCpu(src, job, w, h) {
        slow = slow || document.createElement('canvas');
        slow.width = w;
        slow.height = h;
        const g = slow.getContext('2d', { willReadFrequently: true });
        g.drawImage(src.el, job.x, job.y, job.w, job.h, 0, 0, w, h);
        const img = g.getImageData(0, 0, w, h), d = img.data;
        const from = job.sharp > 0 ? new Uint8ClampedArray(d) : null;
        const key = job.key ? rgbOf(job.key.color) : null;
        const chroma = (r, gg, b) => [-0.1687 * r - 0.3313 * gg + 0.5 * b, 0.5 * r - 0.4187 * gg - 0.0813 * b];
        const kc = key ? chroma(key[0], key[1], key[2]) : null;
        const t = job.lut ? job.lut.data : null;
        for (let y = 0, i = 0; y < h; y++) {
            for (let x = 0; x < w; x++, i += 4) {
                let r = d[i] / 255, gg = d[i + 1] / 255, b = d[i + 2] / 255;
                if (from) {
                    const l = i - (x > 0 ? 4 : 0), rr = i + (x < w - 1 ? 4 : 0), up = i - (y > 0 ? w * 4 : 0), dn = i + (y < h - 1 ? w * 4 : 0);
                    const s = job.sharp * 2.6;
                    r = clamp(r + (r - (from[l] + from[rr] + from[up] + from[dn]) / 1020) * s, 0, 1);
                    gg = clamp(gg + (gg - (from[l + 1] + from[rr + 1] + from[up + 1] + from[dn + 1]) / 1020) * s, 0, 1);
                    b = clamp(b + (b - (from[l + 2] + from[rr + 2] + from[up + 2] + from[dn + 2]) / 1020) * s, 0, 1);
                }
                if (kc) {
                    const c = chroma(r, gg, b), dist = Math.hypot(c[0] - kc[0], c[1] - kc[1]);
                    const { sim, soft, spill } = job.key;
                    d[i + 3] *= smooth(sim, sim + soft + 0.0001, dist);
                    const s = (1 - smooth(sim, sim + soft + 0.05 + spill * 0.35, dist)) * spill, L = lum(r, gg, b);
                    r += (L - r) * s; gg += (L - gg) * s; b += (L - b) * s;
                }
                if (t) {
                    const fr = r * (N - 1), fg = gg * (N - 1), fb = b * (N - 1);
                    const r0 = Math.min(N - 2, fr | 0), g0 = Math.min(N - 2, fg | 0), b0 = Math.min(N - 2, fb | 0);
                    const x1 = fr - r0, y1 = fg - g0, z1 = fb - b0;
                    const at = ((b0 * N + g0) * N + r0) * 4;
                    for (let c = 0; c < 3; c++) {
                        const q = at + c, o = q + N * N * 4;
                        const a0 = t[q] + (t[q + 4] - t[q]) * x1, a1 = t[q + N * 4] + (t[q + N * 4 + 4] - t[q + N * 4]) * x1;
                        const b2 = t[o] + (t[o + 4] - t[o]) * x1, b3 = t[o + N * 4] + (t[o + N * 4 + 4] - t[o + N * 4]) * x1;
                        const top = a0 + (a1 - a0) * y1, bot = b2 + (b3 - b2) * y1;
                        d[i + c] = (top + (bot - top) * z1) * 255;
                    }
                } else {
                    d[i] = r * 255; d[i + 1] = gg * 255; d[i + 2] = b * 255;
                }
            }
        }
        g.putImageData(img, 0, 0);
        return slow;
    }

    // ------------------------------------------------------------------
    // What the compositor calls
    // ------------------------------------------------------------------

    const side = (v) => clamp(Number(v) || 0, 0, 0.95);
    function cropOf(item) {
        const c = item.crop;
        if (!c) return null;
        const l = side(c.l), t = side(c.t), r = side(c.r), b = side(c.b);
        if (!l && !t && !r && !b) return null;
        return { x: l, y: t, w: Math.max(0.03, 1 - l - r), h: Math.max(0.03, 1 - t - b) };
    }
    R.cropOf = cropOf;

    /** The size of a source once it is cropped. */
    R.cropped = function (item, src) {
        const c = cropOf(item);
        return c ? { w: src.w * c.w, h: src.h * c.h } : src;
    };

    /**
     * The source an item is drawn from: itself, or a canvas with it cropped,
     * coloured, sharpened and its green screen taken out. The canvas is used
     * again by the next call: draw it at once.
     */
    R.prep = function (item, src) {
        const crop = cropOf(item);
        const lut = R.lutOf(item);
        const look = R.LOOKS[item.look];
        const sharp = clamp(Number((item.adj || {}).sharpen) || 0, 0, 1) + (look && look.g ? look.g.sharpen || 0 : 0);
        const key = item.key && item.key.on ? {
            color: item.key.color || '#00c853', sim: 0.02 + 0.4 * clamp(Number(item.key.sim === undefined ? 0.35 : item.key.sim), 0, 1),
            soft: 0.25 * clamp(Number(item.key.soft === undefined ? 0.3 : item.key.soft), 0, 1), spill: clamp(Number(item.key.spill === undefined ? 0.5 : item.key.spill), 0, 1),
        } : null;
        if (!crop && !lut && !(sharp > 0) && !key) return src;
        const x = crop ? crop.x : 0, y = crop ? crop.y : 0, cw = crop ? crop.w : 1, ch = crop ? crop.h : 1;
        // never bigger than the picture being made needs
        const most = R.current ? Math.max(R.current.width, R.current.height) * 1.5 : 1920;
        const k = Math.min(1, Math.max(480, most) / Math.max(src.w * cw, src.h * ch));
        const w = Math.max(1, Math.round(src.w * cw * k)), h = Math.max(1, Math.round(src.h * ch * k));
        const G = openGpu();
        if (G) {
            try {
                const { gl, u, canvas } = G;
                if (canvas.width !== w || canvas.height !== h) {
                    canvas.width = w;
                    canvas.height = h;
                }
                gl.viewport(0, 0, w, h);
                gl.activeTexture(gl.TEXTURE0);
                gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, src.el);
                if (lut) bindLut(G, lut);
                gl.uniform4f(u.crop, x, y, cw, ch);
                gl.uniform2f(u.px, 1 / src.w, 1 / src.h);
                gl.uniform1f(u.sharp, sharp);
                gl.uniform1f(u.hasLut, lut ? 1 : 0);
                const kc = key ? rgbOf(key.color) : [0, 0, 0];
                gl.uniform4f(u.key, kc[0], kc[1], kc[2], key ? 1 : 0);
                gl.uniform3f(u.keyP, key ? key.sim : 0, key ? key.soft : 0, key ? key.spill : 0);
                gl.drawArrays(gl.TRIANGLES, 0, 3);
                if (!gl.isContextLost()) return { el: canvas, w, h };
            } catch (e) {
                console.warn('Studio: the graphics card did not take this picture', e);
            }
        }
        return { el: onCpu(src, { x: x * src.w, y: y * src.h, w: cw * src.w, h: ch * src.h, lut, sharp, key }, w, h), w, h };
    };

    // ------------------------------------------------------------------
    // The filters (with the compositor's own R.LOOKS)
    // ------------------------------------------------------------------

    const look = (key, label, cat, g) => (R.LOOKS[key] = { label, cat, g });

    look('clean', 'Clean', 'natural', { contrast: 0.12, vibrance: 0.25, shadows: 0.2, highlights: -0.15, sharpen: 0.15 });
    look('crisp', 'Crisp', 'natural', { contrast: 0.25, saturation: 0.08, sharpen: 0.35 });
    look('daylight', 'Daylight', 'natural', { exposure: 0.15, temp: 0.12, shadows: 0.25, vibrance: 0.2 });
    look('soft', 'Soft light', 'natural', { contrast: -0.18, exposure: 0.12, highlights: -0.2, vibrance: 0.1, temp: 0.08 });
    look('lowlight', 'Brighten a dark room', 'natural', { exposure: 0.35, shadows: 0.55, blacks: 0.08, vibrance: 0.15 });
    look('office', 'Take out yellow light', 'natural', { temp: -0.35, tint: 0.06, vibrance: 0.12, exposure: 0.05 });
    look('bluefix', 'Take out blue light', 'natural', { temp: 0.35, vibrance: 0.1 });

    look('skin', 'Healthy skin', 'people', { temp: 0.12, tint: 0.05, vibrance: 0.22, shadows: 0.18, contrast: 0.05 });
    look('porcelain', 'Porcelain', 'people', { exposure: 0.18, saturation: -0.12, contrast: -0.08, highlights: 0.1, tint: 0.05 });
    look('peach', 'Peach', 'people', { exposure: 0.08, split: { s: '#c86a5a', sa: 0.12, h: '#ffc9a3', ha: 0.28 }, vibrance: 0.15 });
    look('rose', 'Rose', 'people', { tint: 0.22, exposure: 0.06, contrast: -0.05, split: { h: '#ffb0c4', ha: 0.22 } });
    look('portrait', 'Studio portrait', 'people', { contrast: 0.28, shadows: -0.1, vibrance: 0.12, temp: 0.06, sharpen: 0.2 });

    look('teal', 'Teal & orange', 'cinema', { contrast: 0.22, split: { s: '#0f7c86', sa: 0.5, h: '#ff9a4d', ha: 0.42 }, vibrance: 0.1 });
    look('blockbuster', 'Blockbuster', 'cinema', { contrast: 0.4, saturation: -0.08, split: { s: '#0a4a63', sa: 0.6, h: '#ffb066', ha: 0.35 }, blacks: -0.1 });
    look('nightcity', 'Night city', 'cinema', { exposure: -0.12, contrast: 0.3, temp: -0.3, split: { s: '#1a2a6c', sa: 0.55, h: '#7fd6ff', ha: 0.2 } });
    look('bleach', 'Bleached', 'cinema', { saturation: -0.5, contrast: 0.5, highlights: 0.1 });
    look('desert', 'Desert', 'cinema', { temp: 0.42, contrast: 0.18, saturation: -0.1, split: { s: '#6b3f1d', sa: 0.3, h: '#ffd08a', ha: 0.3 } });
    look('greencode', 'Green code', 'cinema', { tint: -0.4, contrast: 0.3, saturation: -0.25, split: { s: '#0b5d2a', sa: 0.45 } });
    look('scifi', 'Sci-fi', 'cinema', { contrast: 0.25, split: { s: '#4a1d8f', sa: 0.5, h: '#5ff2ff', ha: 0.35 } });
    look('silver', 'Silver screen', 'cinema', { mono: 0.7, contrast: 0.3, split: { s: '#25344d', sa: 0.25 } });

    look('warmfilm', 'Warm film', 'film', { contrast: 0.12, temp: 0.16, fade: 0.25, split: { s: '#5a4a1f', sa: 0.2, h: '#ffd28c', ha: 0.25 }, saturation: 0.08 });
    look('greenfilm', 'Green film', 'film', { contrast: 0.08, fade: 0.22, tint: -0.1, split: { s: '#1f5a4a', sa: 0.28, h: '#fff0d0', ha: 0.12 }, vibrance: 0.15 });
    look('portraitfilm', 'Portrait film', 'film', { exposure: 0.1, contrast: -0.06, temp: 0.12, fade: 0.18, vibrance: 0.12, highlights: -0.15 });
    look('expired', 'Expired film', 'film', { fade: 0.45, split: { s: '#5b2a7a', sa: 0.35, h: '#f7e29c', ha: 0.35 }, contrast: 0.1, saturation: -0.12 });
    look('lofi', 'Lo-fi', 'film', { contrast: 0.35, saturation: 0.3, fade: 0.12, blacks: -0.15 });
    look('disposable', 'Party camera', 'film', { exposure: 0.2, contrast: 0.32, temp: 0.12, saturation: 0.12, highlights: 0.2 });
    look('summer', 'Old summer', 'film', { temp: 0.32, fade: 0.38, saturation: 0.12, split: { h: '#ffb37a', ha: 0.3, s: '#7a3355', sa: 0.2 } });

    look('berry', 'Berry', 'mood', { tint: 0.32, contrast: 0.12, split: { s: '#4d1a5c', sa: 0.4, h: '#ffc2dc', ha: 0.2 } });
    look('ocean', 'Ocean', 'mood', { temp: -0.22, vibrance: 0.3, split: { s: '#083d77', sa: 0.35, h: '#b8f2ff', ha: 0.15 } });
    look('forest', 'Forest', 'mood', { tint: -0.18, contrast: 0.14, saturation: -0.05, split: { s: '#123d2b', sa: 0.35 } });
    look('autumn', 'Autumn', 'mood', { hue: -0.05, temp: 0.3, saturation: 0.15, contrast: 0.1, split: { s: '#5a2b12', sa: 0.25 } });
    look('winter', 'Winter', 'mood', { exposure: 0.12, temp: -0.28, saturation: -0.25, highlights: 0.1 });
    look('candle', 'Candlelight', 'mood', { exposure: -0.06, temp: 0.55, contrast: 0.12, split: { s: '#4a1f0a', sa: 0.35 } });
    look('dream', 'Dream', 'mood', { exposure: 0.15, contrast: -0.25, vibrance: 0.2, split: { s: '#7a6bd6', sa: 0.25, h: '#ffd9ef', ha: 0.25 }, fade: 0.2 });
    look('neon', 'Neon', 'mood', { contrast: 0.35, saturation: 0.45, split: { s: '#3a0ca3', sa: 0.45, h: '#ff4dd2', ha: 0.2 } });
    look('food', 'Food', 'mood', { exposure: 0.08, saturation: 0.18, temp: 0.16, contrast: 0.12, sharpen: 0.2 });

    look('bwsoft', 'Soft black & white', 'bw', { mono: 1, contrast: -0.05, exposure: 0.08 });
    look('bwhard', 'Strong black & white', 'bw', { mono: 1, contrast: 0.7 });
    look('bwfade', 'Faded black & white', 'bw', { mono: 1, fade: 0.55, contrast: 0.1 });
    look('bwblue', 'Blue-toned', 'bw', { mono: 1, contrast: 0.2, split: { s: '#1b2f57', sa: 0.45, h: '#dbe8ff', ha: 0.2 } });
    look('oldphoto', 'Old photograph', 'bw', { mono: 1, sepia: 0.75, fade: 0.35, contrast: 0.1 });
    look('halfcolor', 'Half colour', 'bw', { saturation: -0.55, contrast: 0.12 });

    // the compositor's own filters, sorted into the same groups
    const OWN = {
        natural: ['vivid', 'warm', 'cool', 'fresh', 'pop', 'highkey'], people: ['pastel', 'golden'],
        cinema: ['cinematic', 'drama', 'moody', 'lowkey'], film: ['vintage', 'fade', 'matte', 'retro', 'polaroid', 'sepia'],
        mood: ['sunset', 'arctic', 'cyber', 'brand', 'duo_brand', 'duo_purple', 'duo_blue'], bw: ['bw', 'noir'],
    };
    Object.keys(OWN).forEach((c) => OWN[c].forEach((k) => {
        if (R.LOOKS[k]) R.LOOKS[k].cat = c;
    }));
    R.LOOK_CATS = { natural: 'Natural', people: 'People', cinema: 'Cinema', film: 'Film', mood: 'Mood', bw: 'Black & white' };
})();
