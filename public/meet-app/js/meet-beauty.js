/*
 * Meetly meeting room: a beauty touch-up for my camera (window.Meet.beauty).
 *
 *   Meet.beauty.supported()   true when this browser can smooth skin (it needs WebGL 2)
 *   Meet.beauty.create()      a smoother for one camera, or null:
 *                             { apply(video, W, H, tracks, amount) → a canvas, or null for the plain camera; dead }
 *
 * Smooths the skin of every face the face tracker follows (Meet.filters.tracker()):
 * pimples, spots, blotches and redness fade while the eyes, brows, lips, nostrils
 * and hair stay sharp and the skin keeps its fine texture, so it looks like a good
 * day rather than a mask. One WebGL pass a frame: an edge-aware blur over the face's
 * skin only, leaning on that skin's wide average judged mostly on colour (a red spot
 * stands out from it, light and shade don't, so spots drop out), mixed in through a
 * soft mask drawn from the face's landmarks. A spot goes even when the slider is low;
 * the slider sets how far the rest of the skin smooths.
 *
 * The camera processor (meet-media.js) draws the result in place of the camera,
 * so the self view, the others and the recording all see the same face.
 *
 * Classic script (no build step).
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    // MediaPipe face mesh landmarks: the face's edge, what stays sharp, where the skin colour is read
    const OVAL = [10, 338, 297, 332, 284, 251, 389, 356, 454, 323, 361, 288, 397, 365, 379, 378, 400, 377, 152, 148, 176, 149, 150, 136, 172, 58, 132, 93, 234, 127, 162, 21, 54, 103, 67, 109];
    /** [landmarks, how far past the outline (× the eye distance), how much of it stays sharp] */
    const SHARP = [
        [[33, 246, 161, 160, 159, 158, 157, 173, 133, 155, 154, 153, 145, 144, 163, 7], 0.2, 1], // eyes and lashes
        [[263, 466, 388, 387, 386, 385, 384, 398, 362, 382, 381, 380, 374, 373, 390, 249], 0.2, 1],
        [[70, 63, 105, 66, 107, 55, 65, 52, 53, 46], 0.12, 1], // brows
        [[300, 293, 334, 296, 336, 285, 295, 282, 283, 276], 0.12, 1],
        [[61, 185, 40, 39, 37, 0, 267, 269, 270, 409, 291, 375, 321, 405, 314, 17, 84, 181, 91, 146], 0.07, 1], // lips
        [[129, 64, 98, 97, 2, 326, 327, 294, 358], 0.04, 0.5], // nostrils
    ];
    const PROBE = [50, 280, 151]; // both cheeks and the forehead

    const VERT = `#version 300 es
in vec2 aPos;
out vec2 vUv;
void main() {
    vUv = vec2(aPos.x * 0.5 + 0.5, 0.5 - aPos.y * 0.5);
    gl_Position = vec4(aPos, 0.0, 1.0);
}`;

    const FRAG = `#version 300 es
precision highp float;
uniform sampler2D uImg;   // the camera, with mipmaps
uniform sampler2D uMask;  // where the skin is (soft edged, a quarter of the size)
uniform vec2 uPx;         // one pixel in texture units
uniform float uR;         // the blur's reach in pixels: a little more than a spot on this face
uniform float uMeanLod;   // the mip level the wide average reads
uniform float uTapLod;    // the mip level each tap reads, so the taps leave no gaps
uniform float uAmt;       // how much, 0..1
uniform float uK1;        // 1/(2 sigma^2) around the skin's average, mostly on colour: a red spot stands out, a shadow doesn't
uniform float uK2;        // 1/(2 sigma^2) around this pixel: edges stay
uniform float uTex;       // how much of the fine texture comes back
uniform vec3 uSkin;       // this face's skin: luma, Cb, Cr
in vec2 vUv;
out vec4 outColor;
const int N = 32;                    // taps in the blur
const int M = 16;                    // taps in the wide average (over twice the reach)
const vec3 HUE = vec3(0.3, 3.0, 3.0); // how a difference counts: light and shade a little, colour a lot

vec3 ycc(vec3 c) {
    return vec3(dot(c, vec3(0.299, 0.587, 0.114)), dot(c, vec3(-0.168736, -0.331264, 0.5)), dot(c, vec3(0.5, -0.418688, -0.081312)));
}
/** How much a colour (luma, Cb, Cr) looks like this face's skin: its shade may vary with the light, its colour less. */
float skinLike(vec3 y) {
    vec2 dc = (y.yz - uSkin.yz) / 0.06;
    float dl = (y.x - uSkin.x) / 0.4;
    return exp(-0.5 * (dot(dc, dc) + dl * dl));
}

void main() {
    vec3 c0 = texture(uImg, vUv).rgb;
    float face = texture(uMask, vUv).r;
    float m = face * uAmt;
    if (m < 0.004) {
        outColor = vec4(c0, 1.0);
        return;
    }
    // the skin around here: a wide average of the face's skin only (not the hair, the eyes or
    // the room beyond), which a spot pulls only a little
    vec3 msum = c0 * 0.05;
    float mw = 0.05;
    for (int i = 0; i < M; i++) {
        float fi = float(i) + 0.5;
        float a = fi * 2.39996323;
        vec2 uv = vUv + vec2(cos(a), sin(a)) * sqrt(fi / float(M)) * uR * 2.0 * uPx;
        vec3 c = textureLod(uImg, uv, uMeanLod).rgb;
        float w = texture(uMask, uv).r * skinLike(ycc(c));
        msum += c * w;
        mw += w;
    }
    vec3 mean = msum / mw;
    // the blur takes the face's skin around this pixel that looks like that average (a spot doesn't)
    // and like this pixel (across an edge nothing does, so a frame or a nostril keeps its colour)
    vec3 ref = ycc(mix(c0, mean, 0.8));
    vec3 e0 = ycc(c0) - ref;
    float w0 = max(exp(-dot(e0 * e0, HUE) * uK1), 0.02);
    vec3 sum = c0 * w0;
    float ws = w0;
    for (int i = 0; i < N; i++) {
        float fi = float(i) + 0.5;
        float a = fi * 2.39996323 + 1.3;
        vec2 uv = vUv + vec2(cos(a), sin(a)) * sqrt(fi / float(N)) * uR * uPx;
        vec3 c = textureLod(uImg, uv, uTapLod).rgb;
        vec3 y = ycc(c);
        vec3 e1 = y - ref;
        vec3 d2 = c - c0;
        float w = texture(uMask, uv).r * skinLike(y) * exp(-dot(e1 * e1, HUE) * uK1 - dot(d2, d2) * uK2);
        sum += c * w;
        ws += w;
    }
    vec3 smoothed = sum / ws;
    // the skin's own fine grain comes back (but not a whitehead's sharp dot)
    vec3 fine = clamp(c0 - textureLod(uImg, vUv, 1.0).rgb, -0.035, 0.035);
    vec3 res = smoothed + fine * uTex;
    res += (1.0 - res) * 0.035 * uAmt;
    // less where it is much darker than the skin around it (a beard, a fringe, a nostril) or far from
    // the skin's colour; light and shade across the face don't count, and a red spot still counts as skin
    vec3 near = ycc(textureLod(uImg, vUv, uTapLod + 1.0).rgb);
    float dark = smoothstep(0.12, 0.3, ycc(mean).x - near.x);
    vec2 dc = (near.yz - uSkin.yz) / 0.1;
    float skin = mix(0.15, 1.0, (1.0 - dark) * exp(-0.5 * dot(dc, dc)));
    // the edges kept their own colour, so a big change here is a spot: spots go even when the
    // slider is low, while the rest of the skin smooths as far as the slider says
    float spot = smoothstep(0.04, 0.12, length(smoothed - c0)) * min(1.0, uAmt * 3.0) * 0.9;
    float k = clamp(max(m, face * spot) * skin, 0.0, 1.0);
    outColor = vec4(mix(c0, clamp(res, 0.0, 1.0), k), 1.0);
}`;

    // ------------------------------------------------------------------
    // WebGL helpers
    // ------------------------------------------------------------------

    function compile(gl, type, src) {
        const s = gl.createShader(type);
        gl.shaderSource(s, src);
        gl.compileShader(s);
        if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(s) || 'The skin shader did not compile.');
        return s;
    }
    function link(gl) {
        const p = gl.createProgram();
        gl.attachShader(p, compile(gl, gl.VERTEX_SHADER, VERT));
        gl.attachShader(p, compile(gl, gl.FRAGMENT_SHADER, FRAG));
        gl.linkProgram(p);
        if (!gl.getProgramParameter(p, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(p) || 'The skin shader did not link.');
        return p;
    }
    function texture(gl, mips) {
        const t = gl.createTexture();
        gl.bindTexture(gl.TEXTURE_2D, t);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, mips ? gl.LINEAR_MIPMAP_LINEAR : gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
        return t;
    }
    function canvas2d(read) {
        const c = document.createElement('canvas');
        return { c, g: c.getContext('2d', read ? { willReadFrequently: true } : undefined) };
    }
    function fit(cv, w, h) {
        if (cv.c.width !== w || cv.c.height !== h) {
            cv.c.width = w;
            cv.c.height = h;
        }
    }
    /** A closed path through landmarks (p: [x0, y0, x1, y1, ...] in camera pixels), scaled by sc. */
    function outline(g, p, ids, sc) {
        g.beginPath();
        ids.forEach((id, i) => {
            const x = p[id * 2] * sc, y = p[id * 2 + 1] * sc;
            if (i) g.lineTo(x, y);
            else g.moveTo(x, y);
        });
        g.closePath();
    }
    function median3(list, i) {
        const v = list.map((x) => x[i]).sort((a, b) => a - b);
        return v[Math.floor(v.length / 2)];
    }

    // ------------------------------------------------------------------
    // The smoother
    // ------------------------------------------------------------------

    let support = null, broken = 0; // after three failed or lost contexts, smoothing stays off on this page

    function supported() {
        if (support === null) {
            try {
                const gl = document.createElement('canvas').getContext('webgl2');
                support = !!gl;
                const lose = gl && gl.getExtension('WEBGL_lose_context');
                if (lose) lose.loseContext();
            } catch (e) {
                support = false;
            }
        }
        return support && broken < 3;
    }

    class Smoother {
        constructor() {
            this.c = document.createElement('canvas');
            const gl = this.gl = this.c.getContext('webgl2', { alpha: false, antialias: false, depth: false, stencil: false, premultipliedAlpha: false, preserveDrawingBuffer: false });
            if (!gl) throw new Error('WebGL 2 is not available.');
            this.dead = false;
            this.c.addEventListener('webglcontextlost', (e) => {
                e.preventDefault();
                this.dead = true;
                broken++;
            });
            this.prog = link(gl);
            this.u = {};
            for (const name of ['uImg', 'uMask', 'uPx', 'uR', 'uMeanLod', 'uTapLod', 'uAmt', 'uK1', 'uK2', 'uTex', 'uSkin']) this.u[name] = gl.getUniformLocation(this.prog, name);
            this.vao = gl.createVertexArray();
            gl.bindVertexArray(this.vao);
            gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
            gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]), gl.STATIC_DRAW);
            const loc = gl.getAttribLocation(this.prog, 'aPos');
            gl.enableVertexAttribArray(loc);
            gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
            this.img = texture(gl, true);
            this.mask = texture(gl, false);
            this.sharp = canvas2d(); // the mask's shapes
            this.soft = canvas2d();  // softened: what the shader reads
            this.probe = canvas2d(true);
            this.skin = null;
            this.ed = 0;   // the largest face's eye distance in camera pixels
            this.fade = 0; // eases in when a face appears, out when it goes
            this.n = 0;
        }

        /** The camera with each face's skin smoothed (amount 0..1), or null to send the camera as it is. */
        apply(video, W, H, tracks, amount) {
            if (this.dead) return null;
            const faces = (tracks || []).filter((tr) => tr.F && tr.pts && tr.miss <= 3);
            this.fade = clamp(this.fade + (faces.length ? 0.25 : -0.12), 0, 1);
            if (!this.fade) return null;
            if (faces.length) {
                this.drawMask(faces, W, H);
                if (!this.skin || ++this.n % 12 === 0) this.sampleSkin(video, faces, W, H);
            }
            if (!this.ed) return null;
            const gl = this.gl;
            if (this.c.width !== W || this.c.height !== H) {
                this.c.width = W;
                this.c.height = H;
            }
            gl.viewport(0, 0, W, H);
            gl.useProgram(this.prog);
            gl.bindVertexArray(this.vao);
            gl.activeTexture(gl.TEXTURE0);
            gl.bindTexture(gl.TEXTURE_2D, this.img);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, video);
            gl.generateMipmap(gl.TEXTURE_2D);
            gl.activeTexture(gl.TEXTURE1);
            gl.bindTexture(gl.TEXTURE_2D, this.mask);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, this.soft.c);
            const a = clamp(Number(amount) || 0, 0, 1), reach = this.ed * (0.12 + 0.08 * a);
            const s1 = 0.09, s2 = 0.15 + 0.1 * a, sk = this.skin || [0.6, -0.08, 0.08], u = this.u;
            gl.uniform1i(u.uImg, 0);
            gl.uniform1i(u.uMask, 1);
            gl.uniform2f(u.uPx, 1 / W, 1 / H);
            gl.uniform1f(u.uR, reach);
            // the average spans twice the reach, so even a big spot is only part of it
            gl.uniform1f(u.uMeanLod, clamp(Math.log2(reach) - 0.5, 1, 7));
            gl.uniform1f(u.uTapLod, clamp(Math.log2(reach * 0.3), 0, 4));
            // a gentle start: a third of the slider already shows, the far end still keeps a little of the real skin
            gl.uniform1f(u.uAmt, Math.min(0.92, 1 - (1 - a) * (1 - a)) * this.fade);
            gl.uniform1f(u.uK1, 1 / (2 * s1 * s1));
            gl.uniform1f(u.uK2, 1 / (2 * s2 * s2));
            gl.uniform1f(u.uTex, 0.6 - 0.25 * a);
            gl.uniform3f(u.uSkin, sk[0], sk[1], sk[2]);
            gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);
            return this.c;
        }

        /** White where the skin is, black over the eyes, brows, lips and nostrils, softened at the edges. */
        drawMask(faces, W, H) {
            const mw = Math.max(32, Math.round(W / 4)), mh = Math.max(18, Math.round(H / 4)), sc = mw / W;
            fit(this.sharp, mw, mh);
            fit(this.soft, mw, mh);
            const g = this.sharp.g;
            g.globalAlpha = 1;
            g.fillStyle = '#000';
            g.fillRect(0, 0, mw, mh);
            g.lineJoin = 'round';
            let ed = 0;
            for (const tr of faces) {
                const p = tr.pts, F = tr.F, e = F.s * 100 * sc;
                ed = Math.max(ed, F.s * 100);
                // the face's outline stops short of the hairline, so its upper half reaches a little higher
                const dx = -Math.sin(F.rot), dy = Math.cos(F.rot); // down the face
                g.beginPath();
                OVAL.forEach((id, i) => {
                    let x = p[id * 2], y = p[id * 2 + 1];
                    const h = (x - F.cx) * dx + (y - F.cy) * dy;
                    if (h < 0) {
                        x += dx * h * 0.3;
                        y += dy * h * 0.3;
                    }
                    if (i) g.lineTo(x * sc, y * sc);
                    else g.moveTo(x * sc, y * sc);
                });
                g.closePath();
                g.fillStyle = '#fff';
                g.fill();
                // kept off the face's own edge, where the skin meets the hair or the room
                g.strokeStyle = '#000';
                g.lineWidth = e * 0.18;
                g.stroke();
                for (const [ids, grow, keep] of SHARP) {
                    g.globalAlpha = keep;
                    outline(g, p, ids, sc);
                    g.fillStyle = '#000';
                    g.fill();
                    g.lineWidth = e * grow;
                    g.stroke();
                }
                g.globalAlpha = 1;
            }
            const s = this.soft.g;
            s.fillStyle = '#000';
            s.fillRect(0, 0, mw, mh);
            s.filter = 'blur(' + Math.max(0.5, ed * sc * 0.09).toFixed(1) + 'px)';
            s.drawImage(this.sharp.c, 0, 0);
            s.filter = 'none';
            this.ed = ed;
        }

        /** The largest face's skin colour from both cheeks and the forehead (the middle of the three, so a fringe or a shadow can't skew it). */
        sampleSkin(video, faces, W, H) {
            const tr = faces.reduce((a, b) => (b.F.s > a.F.s ? b : a));
            const pw = Math.max(32, Math.round(W / 4)), ph = Math.max(18, Math.round(H / 4)), sc = pw / W;
            fit(this.probe, pw, ph);
            const g = this.probe.g;
            try {
                g.drawImage(video, 0, 0, pw, ph);
                const found = [];
                for (const id of PROBE) {
                    const x = Math.round(tr.pts[id * 2] * sc), y = Math.round(tr.pts[id * 2 + 1] * sc);
                    if (x < 2 || y < 2 || x > pw - 3 || y > ph - 3) continue;
                    const d = g.getImageData(x - 2, y - 2, 5, 5).data;
                    let r = 0, gg = 0, b = 0;
                    for (let i = 0; i < d.length; i += 4) {
                        r += d[i];
                        gg += d[i + 1];
                        b += d[i + 2];
                    }
                    const n = (d.length / 4) * 255;
                    r /= n;
                    gg /= n;
                    b /= n;
                    found.push([0.299 * r + 0.587 * gg + 0.114 * b, -0.168736 * r - 0.331264 * gg + 0.5 * b, 0.5 * r - 0.418688 * gg - 0.081312 * b]);
                }
                if (!found.length) return;
                const s = [0, 1, 2].map((i) => median3(found, i));
                this.skin = this.skin ? this.skin.map((v, i) => v + (s[i] - v) * 0.4) : s;
            } catch (e) { /* keep the last colour */ }
        }
    }

    function create() {
        if (!supported()) return null;
        try {
            return new Smoother();
        } catch (e) {
            broken++;
            return null;
        }
    }

    Meet.beauty = { supported, create };
})();
