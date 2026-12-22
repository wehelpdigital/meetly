/*
 * Meetly meeting room: MediaPipe's models in a worker (window.Meet.vision).
 *
 *   Meet.vision.supported()           true when this browser can run them in a worker
 *   Meet.vision.open(task, opts)      task 'seg' (the selfie segmenter, for backgrounds) or 'faces' (the face
 *                                     landmarker, for face filters and skin smoothing); opts: {bundle, wasm,
 *                                     model, w, h, delegate?} (w×h: the size of the frames it will get;
 *                                     delegate: 'CPU', the default, or 'GPU'). Loads the model
 *                                     in a worker of its own and has it look twice, so it is ready; resolves
 *                                     with a model, rejects when a worker cannot run it (then the page runs it
 *                                     itself, as before)
 *   model.look(frame, ts)             frame: an ImageBitmap (given away). Resolves with
 *                                     {mask: Float32Array, w, h} (seg) or {faces: [Float32Array x0,y0,x1,y1...]}
 *                                     (faces, 0..1 of the frame), or null when that frame could not be read
 *   model.busy()                      true while a look is on its way
 *   model.dead                        true once the worker stopped (a lost graphics card): load it again
 *   model.delegate                    'GPU' or 'CPU'
 *
 * Why: a model's first look on the graphics card builds its shaders, and that
 * froze the page for a second and a half (the stage, the self view and, with
 * another effect already on, the picture the others get). In a worker on the
 * processor (CPU, XNNPACK) nothing is built and nothing waits: measured, the
 * page never missed a frame, and a look took 4 to 8 ms there. On the graphics
 * card, even from a worker, the building still held up the page's frames for
 * 0.3 to 0.6 s (one GPU process for the whole browser), hence the processor.
 * Every look leaves the page's own time to the stage too. The answer comes
 * back a frame later, which the mask smoothing and the face tracking (they
 * carry on at the speed things move) already allow for.
 *
 * The worker is a classic one made from the function below (MediaPipe loads
 * its wasm with importScripts, which a module worker does not have), and
 * imports the same tasks-vision bundle from the CDN as the page did.
 *
 * Classic script (no build step).
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};

    /** The worker. It runs on its own, so it uses nothing from this file. */
    function worker() {
        let task = null, kind = '', last = 0;
        const stamp = (ts) => {
            last = ts > last ? ts : last + 1;
            return last;
        };
        function run(img, ts) {
            if (kind === 'seg') {
                let out = null;
                task.segmentForVideo(img, stamp(ts), (res) => {
                    const m = res && res.confidenceMasks && res.confidenceMasks[0];
                    if (m) out = { mask: new Float32Array(m.getAsFloat32Array()), w: m.width, h: m.height };
                });
                return out;
            }
            const res = task.detectForVideo(img, stamp(ts));
            return {
                faces: ((res && res.faceLandmarks) || []).map((lm) => {
                    const f = new Float32Array(lm.length * 2);
                    for (let i = 0; i < lm.length; i++) {
                        f[i * 2] = lm[i].x;
                        f[i * 2 + 1] = lm[i].y;
                    }
                    return f;
                }),
            };
        }
        self.onmessage = async (e) => {
            const d = e.data;
            if (d.t === 'init') {
                try {
                    const vision = await import(d.bundle);
                    const files = await vision.FilesetResolver.forVisionTasks(d.wasm);
                    const make = (delegate) => (d.task === 'seg'
                        ? vision.ImageSegmenter.createFromOptions(files, {
                            baseOptions: { modelAssetPath: d.model, delegate },
                            runningMode: 'VIDEO', outputCategoryMask: false, outputConfidenceMasks: true,
                        })
                        : vision.FaceLandmarker.createFromOptions(files, {
                            baseOptions: { modelAssetPath: d.model, delegate },
                            runningMode: 'VIDEO', numFaces: 3,
                            outputFaceBlendshapes: false, outputFacialTransformationMatrixes: false,
                        }));
                    let delegate = d.delegate === 'GPU' ? 'GPU' : 'CPU';
                    try {
                        task = await make(delegate);
                    } catch (err) {
                        delegate = delegate === 'GPU' ? 'CPU' : 'GPU';
                        task = await make(delegate);
                    }
                    kind = d.task;
                    // the first looks build what the graphics card needs: here, not on a live frame
                    const c = new OffscreenCanvas(d.w || 320, d.h || 180), g = c.getContext('2d');
                    g.fillStyle = '#808080';
                    g.fillRect(0, 0, c.width, c.height);
                    for (let i = 1; i <= 2; i++) run(c, i);
                    self.postMessage({ t: 'ready', delegate });
                } catch (err) {
                    self.postMessage({ t: 'error', message: String((err && err.message) || err) });
                }
                return;
            }
            if (d.t === 'look') {
                let out = null;
                try {
                    out = task ? run(d.frame, d.ts) : null;
                } catch (err) {
                    out = null; // a bad frame: the next one is looked at
                }
                if (d.frame && d.frame.close) d.frame.close();
                const give = out ? (out.mask ? [out.mask.buffer] : out.faces.map((f) => f.buffer)) : [];
                self.postMessage(Object.assign({ t: 'seen', id: d.id }, out || { none: true }), give);
            }
        };
    }

    let url = null;
    const supported = () => typeof Worker === 'function' && typeof OffscreenCanvas === 'function' && typeof createImageBitmap === 'function'
        && typeof OffscreenCanvas.prototype.getContext === 'function';

    function open(task, opts) {
        if (!supported()) return Promise.reject(new Error('This browser cannot run the model in a worker.'));
        let w;
        try {
            url = url || URL.createObjectURL(new Blob(['(' + worker.toString() + ')();'], { type: 'text/javascript' }));
            w = new Worker(url);
        } catch (e) {
            return Promise.reject(e);
        }
        const waiting = new Map();
        let n = 0;
        const model = {
            delegate: '',
            dead: false,
            busy: () => waiting.size > 0,
            look(frame, ts) {
                if (model.dead) {
                    if (frame && frame.close) frame.close();
                    return Promise.resolve(null);
                }
                return new Promise((res) => {
                    const id = ++n;
                    waiting.set(id, res);
                    w.postMessage({ t: 'look', id, ts, frame }, [frame]);
                });
            },
            close() {
                model.dead = true;
                w.terminate();
                for (const res of waiting.values()) res(null);
                waiting.clear();
            },
        };
        return new Promise((resolve, reject) => {
            let started = false;
            const stop = (err) => {
                clearTimeout(timer);
                model.close();
                if (!started) reject(err);
            };
            // a slow line can take a while for the model files; after this, the page runs it itself
            const timer = setTimeout(() => stop(new Error('The model did not start in time.')), 90000);
            w.onerror = (e) => {
                e.preventDefault();
                stop(new Error(e.message || 'The model\'s worker stopped.'));
            };
            w.onmessage = (e) => {
                const d = e.data;
                if (d.t === 'seen') {
                    const res = waiting.get(d.id);
                    waiting.delete(d.id);
                    if (res) res(d.none ? null : d);
                } else if (d.t === 'ready') {
                    clearTimeout(timer);
                    started = true;
                    model.delegate = d.delegate;
                    resolve(model);
                } else if (d.t === 'error') {
                    stop(new Error(d.message));
                }
            };
            w.postMessage(Object.assign({ t: 'init', task }, opts));
        });
    }

    Meet.vision = { supported, open };
})();
