/*
 * Meetly video editor: hears what is said, on the computer (AI clips, studio-aiclips.js).
 *
 * A module worker, so the page stays quick while it works. It runs Whisper
 * (onnx-community/whisper-base, about 80 MB, 8-bit) with Transformers.js
 * (AiClipFinder::LISTENER_LIBRARY, from jsDelivr), in WebAssembly. The model is
 * downloaded from Hugging Face the first time and kept in this browser's cache;
 * the sound never leaves the computer.
 *
 * Messages in:   { type: 'load', lib (the library's address) }
 *                { type: 'hear', id, audio (Float32Array, 16 kHz, mono, 30 s at most), language ('', 'en', 'tl') }
 * Messages out:  { type: 'loading', loaded, total }    while the model downloads (bytes)
 *                { type: 'ready' }
 *                { type: 'heard', id, chunks: [{ a, b, text }] }   seconds from the start of the audio
 *                { type: 'error', id?, message }
 */
const MODEL = 'onnx-community/whisper-base';
const LANGUAGES = { en: 'english', tl: 'tagalog' };

let asr = null;
let loading = null;

function load(lib) {
    if (!loading) {
        loading = (async () => {
            const T = await import(lib);
            T.env.allowLocalModels = false;
            T.env.useBrowserCache = true;
            const files = {};
            asr = await T.pipeline('automatic-speech-recognition', MODEL, {
                dtype: 'q8',
                device: 'wasm',
                progress_callback(p) {
                    if (p.status === 'progress_total') return self.postMessage({ type: 'loading', loaded: p.loaded || 0, total: p.total || 0 });
                    if (p.status !== 'progress' || !p.file) return;
                    files[p.file] = { loaded: p.loaded || 0, total: p.total || 0 };
                    const all = Object.values(files);
                    self.postMessage({ type: 'loading', loaded: all.reduce((n, f) => n + f.loaded, 0), total: all.reduce((n, f) => n + f.total, 0) });
                },
            });
            self.postMessage({ type: 'ready' });
        })();
        loading.catch((e) => {
            loading = null;
            self.postMessage({ type: 'error', message: 'The listener could not be made ready: ' + (e && e.message ? e.message : e) });
        });
    }
    return loading;
}

/** Whisper's own words for silence and noise, not anything said. */
const NOISE = /^[\s.,!?♪-]*$|^\s*[[(][^\])]*[\])]\s*$/;

async function hear(m) {
    await load(m.lib);
    const length = m.audio.length / 16000;
    const out = await asr(m.audio, {
        language: LANGUAGES[m.language] || null,
        task: 'transcribe',
        return_timestamps: true,
    });
    const chunks = [];
    for (const c of out.chunks || [{ timestamp: [0, length], text: out.text || '' }]) {
        const text = String(c.text || '').trim();
        if (!text || NOISE.test(text)) continue;
        const a = Math.max(0, Math.min(length, Number(c.timestamp && c.timestamp[0]) || 0));
        const z = c.timestamp && c.timestamp[1] !== null && c.timestamp[1] !== undefined ? Number(c.timestamp[1]) : length;
        const b = Math.max(a + 0.2, Math.min(length, z));
        // the same words again and again: Whisper lost its way in noise
        const last = chunks[chunks.length - 1];
        if (last && last.text === text && a - last.b < 1) continue;
        chunks.push({ a, b, text });
    }
    self.postMessage({ type: 'heard', id: m.id, chunks });
}

self.onmessage = (e) => {
    const m = e.data || {};
    if (m.type === 'load') return load(m.lib).catch(() => null);
    if (m.type === 'hear') {
        hear(m).catch((err) => self.postMessage({ type: 'error', id: m.id, message: 'Hearing it did not work: ' + (err && err.message ? err.message : err) }));
    }
};
