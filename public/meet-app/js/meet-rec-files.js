/*
 * Meetly: the Recordings page looks for each recording's file on this
 * computer (recordings are saved there and never uploaded) and shows a
 * picture of it. All of it happens in this browser: nothing is uploaded, and
 * the server is never told what is in the folder.
 *
 * What the meeting recorder keeps in this browser (meet-recorder.js,
 * IndexedDB "meetly-recorder"): the folder chosen last ("folder"), a
 * recording's folder while it is being saved ("dir-<id>") and, once it is
 * saved, its file ("file-<id>": {name, handle}; the video editor opens it from
 * there too). Recordings saved before the recorder kept their file are found
 * in the folder by the name the recorder gives them ("<title> 14.05.mp4", the
 * time it started) and the time the file was written; the file found is then
 * kept as file-<id>.
 *
 *   MeetlyRecFiles.supported        Chrome or Edge on a computer (File System Access)
 *   MeetlyRecFiles.lookAll(rows)    Map id → {state, name?, folder?, known?, size?, modified?}, for the
 *                                   rows saved on a computer (status local):
 *                                     found       its file is there
 *                                     missing     it is not (known: this browser kept that file, and it
 *                                                 was moved, renamed or deleted)
 *                                     permission  the browser asks before the page may look (folder: where)
 *   MeetlyRecFiles.picture(row)     a found file's picture: a JPEG data URL of a frame with something on
 *                                   it (not a black or empty one), kept in this browser for the next
 *                                   visit; null when the video cannot be read
 *   MeetlyRecFiles.kept(id)         the picture kept from before (shown while the browser asks)
 *   MeetlyRecFiles.asking()         what the browser asks about: [{name, count}], the most recordings first
 *   MeetlyRecFiles.allow()          with a click: the browser asks the person about the first of them
 *   MeetlyRecFiles.find(row)        with a click: the person shows where the file is (kept as file-<id>)
 *
 * For a page (the Recordings page, the dashboard's recent recordings):
 *   MeetlyRecFiles.check(rows, into, opts)   looks for the files, then makes their pictures one at a time;
 *                                            into[id] (the page's reactive object) says what is known of each:
 *                                            {state: checking | found | missing | permission, name, folder,
 *                                            known, thumb: a data URL, '' (none) or null (being made)}.
 *                                            opts: order (rows in the order they show: their pictures first),
 *                                            asking(list) (as soon as it is known)
 *   MeetlyRecFiles.pick(row, into)           Find it, and its picture; the file's name, or null
 *   MeetlyRecFiles.file(id)                  the File found for that recording (once check or pick found it), or
 *                                            null: what Put online uploads
 */
(function () {
    'use strict';

    const supported = typeof window.showDirectoryPicker === 'function' && typeof window.indexedDB !== 'undefined' && !!window.isSecureContext;
    const VIDEO = /\.(mp4|m4v|mov|webm|mkv)$/i;
    const TYPES = [{ description: 'Videos', accept: { 'video/*': ['.mp4', '.m4v', '.mov', '.webm', '.mkv'] } }];
    const files = new Map(); // id → the File found
    const asks = new Map(); // id → the handles the browser asks about for it
    let pending = []; // [{handle, ids}] (asking)

    // ------------------------------------------------------------------
    // What the recorder kept (IndexedDB)
    // ------------------------------------------------------------------

    function db() {
        return new Promise((resolve) => {
            let req;
            try {
                req = indexedDB.open('meetly-recorder', 1);
            } catch (e) {
                return resolve(null);
            }
            req.onupgradeneeded = () => req.result.createObjectStore('kv');
            req.onerror = req.onblocked = () => resolve(null);
            req.onsuccess = () => resolve(req.result);
        });
    }

    /** The values of the keys pick() wants, in one go: Map key → value. */
    async function read(pick) {
        const d = await db();
        const out = new Map();
        if (!d) return out;
        return new Promise((resolve) => {
            const done = () => {
                d.close();
                resolve(out);
            };
            try {
                const tx = d.transaction('kv');
                const store = tx.objectStore('kv');
                const keys = store.getAllKeys();
                keys.onsuccess = () => {
                    for (const key of keys.result) {
                        if (typeof key !== 'string' || !pick(key)) continue;
                        const got = store.get(key);
                        got.onsuccess = () => out.set(key, got.result);
                    }
                };
                tx.oncomplete = tx.onerror = tx.onabort = done;
            } catch (e) {
                done();
            }
        });
    }

    async function write(key, value) {
        const d = await db();
        if (!d) return;
        await new Promise((resolve) => {
            try {
                const tx = d.transaction('kv', 'readwrite');
                tx.objectStore('kv').put(value, key);
                tx.oncomplete = tx.onerror = tx.onabort = resolve;
            } catch (e) {
                resolve();
            }
        });
        d.close();
    }

    // ------------------------------------------------------------------
    // Looking for the files
    // ------------------------------------------------------------------

    async function granted(handle) {
        try {
            return (await handle.queryPermission({ mode: 'read' })) === 'granted';
        } catch (e) {
            return false;
        }
    }

    /** The same name the recorder gives a recording (meet-recorder.js cleanName). */
    function cleanName(s) {
        return String(s || '').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').replace(/\s+/g, ' ').trim().replace(/[. ]+$/, '').slice(0, 120) || 'Recording';
    }

    /** The file a handle (or a path in a folder) points at, or null when it is not there. */
    async function fileAt(handle, path) {
        try {
            if (!path) return await handle.getFile();
            let dir = handle;
            for (const part of path.slice(0, -1)) dir = await dir.getDirectoryHandle(part);
            return await (await dir.getFileHandle(path[path.length - 1])).getFile();
        } catch (e) {
            return null;
        }
    }

    /**
     * A recording's file in a folder, by its name ("<title> 14.05.mp4", or
     * "… (2).mp4") and the time it was written (from when it started to half a
     * day after it ended). The one whose name is the whole title comes first,
     * then the one written closest to its end.
     */
    async function search(list, row) {
        const p2 = (n) => String(n).padStart(2, '0');
        const start = (row.ts || 0) * 1000;
        if (!start) return null;
        const at = new Date(start);
        const hm = p2(at.getHours()) + '.' + p2(at.getMinutes());
        const base = cleanName(row.title) + ' ' + hm;
        const end = start + (row.durationMs || 0);
        let best = null;
        for (const entry of await list) {
            if (!VIDEO.test(entry.name)) continue;
            const stem = entry.name.replace(/\.[^.]+$/, '').replace(/ \(\d+\)$/, '');
            if (!stem.endsWith(' ' + hm)) continue;
            const file = await fileAt(entry.handle);
            if (!file || !file.size) continue;
            const t = file.lastModified;
            const near = t >= start - 120000 && t <= end + 12 * 3600000;
            const whole = stem === base;
            if (!near && !(whole && t >= start - 120000)) continue;
            const score = (near ? 0 : 2e12) + (whole ? 0 : 1e12) + Math.abs(t - end);
            if (!best || score < best.score) best = { score, name: entry.name, handle: entry.handle, file };
        }
        return best;
    }

    async function listing(dir) {
        const out = [];
        try {
            for await (const [name, handle] of dir.entries()) if (handle.kind === 'file') out.push({ name, handle });
        } catch (e) { /* the folder went, or the browser stopped the page reading it */ }
        return out;
    }

    function found(row, file, name, folder) {
        files.set(row.id, file);
        return { state: 'found', name, folder: folder || null, size: file.size, modified: file.lastModified };
    }

    /** Every recording saved on a computer: is its file here? */
    async function lookAll(rows) {
        const out = new Map();
        rows = (rows || []).filter((r) => r.status === 'local');
        if (!supported || !rows.length) return out;
        const kept = await read((k) => k === 'folder' || k.startsWith('dir-') || k.startsWith('file-'));
        // each folder once (the same folder can be kept under several keys)
        const folders = [];
        const one = async (h) => {
            if (!h || h.kind !== 'directory') return null;
            for (const f of folders) if (f.handle === h || (await f.handle.isSameEntry(h).catch(() => false))) return f;
            const f = { handle: h, list: null };
            folders.push(f);
            return f;
        };
        const last = await one(kept.get('folder'));
        const own = new Map();
        for (const r of rows) own.set(r.id, await one(kept.get('dir-' + r.id)));

        await Promise.all(rows.map(async (r) => {
            files.delete(r.id);
            asks.delete(r.id);
            const dirs = [own.get(r.id), last].filter((f, i, a) => f && a.indexOf(f) === i);
            const file = kept.get('file-' + r.id);
            try {
                // 1. the file the recorder (or the person) kept for it
                if (file && file.handle) {
                    if (await granted(file.handle)) {
                        const f = await fileAt(file.handle);
                        return out.set(r.id, f && f.size ? found(r, f, file.name || f.name) : { state: 'missing', known: true, name: file.name, folder: null });
                    }
                    let holder = null;
                    for (const d of dirs) {
                        const path = await d.handle.resolve(file.handle).catch(() => null);
                        if (path) {
                            holder = { d, path };
                            break;
                        }
                    }
                    if (holder && (await granted(holder.d.handle))) {
                        const f = await fileAt(holder.d.handle, holder.path);
                        return out.set(r.id, f && f.size ? found(r, f, file.name || f.name, holder.d.handle.name) : { state: 'missing', known: true, name: file.name, folder: holder.d.handle.name });
                    }
                    const ask = holder ? holder.d.handle : file.handle;
                    asks.set(r.id, [ask]);
                    return out.set(r.id, { state: 'permission', folder: ask.name });
                }
                // 2. in its folder, by its name and time
                const need = [];
                for (const d of dirs) {
                    if (!(await granted(d.handle))) {
                        need.push(d.handle);
                        continue;
                    }
                    d.list = d.list || listing(d.handle);
                    const hit = await search(d.list, r);
                    if (hit) {
                        await write('file-' + r.id, { name: hit.name, handle: hit.handle });
                        return out.set(r.id, found(r, hit.file, hit.name, d.handle.name));
                    }
                }
                if (need.length) {
                    asks.set(r.id, need);
                    return out.set(r.id, { state: 'permission', folder: need[0].name });
                }
                out.set(r.id, { state: 'missing', known: false, folder: dirs.length ? dirs[0].handle.name : null });
            } catch (e) {
                console.warn('Meetly: the file of recording ' + r.id + ' was not looked for', e);
                out.set(r.id, { state: 'missing', known: false, folder: null });
            }
        }));
        return out;
    }

    // ------------------------------------------------------------------
    // Pictures
    // ------------------------------------------------------------------

    function seek(video, t) {
        return new Promise((resolve) => {
            const done = (ok) => {
                clearTimeout(timer);
                video.removeEventListener('seeked', yes);
                video.removeEventListener('error', no);
                resolve(ok);
            };
            const yes = () => done(true);
            const no = () => done(false);
            const timer = setTimeout(no, 8000);
            video.addEventListener('seeked', yes);
            video.addEventListener('error', no);
            video.currentTime = t;
        });
    }

    /** The frame showing now: a 480-wide JPEG, and how much is on it (the spread of its brightness, 0 for one flat colour). */
    function snap(video) {
        const w = video.videoWidth;
        const h = video.videoHeight;
        if (!w || !h) return null;
        const small = document.createElement('canvas');
        small.width = 32;
        small.height = 18;
        const sc = small.getContext('2d', { willReadFrequently: true });
        sc.drawImage(video, 0, 0, 32, 18);
        const px = sc.getImageData(0, 0, 32, 18).data;
        let sum = 0;
        let sq = 0;
        const n = px.length / 4;
        for (let i = 0; i < px.length; i += 4) {
            const y = 0.2126 * px[i] + 0.7152 * px[i + 1] + 0.0722 * px[i + 2];
            sum += y;
            sq += y * y;
        }
        const mean = sum / n;
        const spread = Math.sqrt(Math.max(0, sq / n - mean * mean));
        const big = document.createElement('canvas');
        big.width = Math.min(480, w);
        big.height = Math.round((big.width * h) / w);
        big.getContext('2d').drawImage(video, 0, 0, big.width, big.height);
        return { url: big.toDataURL('image/jpeg', 0.78), spread, mean };
    }

    /** A picture of the video: a frame a fifth of the way in, else further on, that is not black or empty. */
    function frame(file, hint) {
        return new Promise((resolve) => {
            const video = document.createElement('video');
            const src = URL.createObjectURL(file);
            let best = null;
            let over = false;
            const end = () => {
                if (over) return;
                over = true;
                clearTimeout(timer);
                video.removeAttribute('src');
                video.load();
                URL.revokeObjectURL(src);
                resolve(best ? best.url : null);
            };
            const timer = setTimeout(end, 30000);
            video.muted = true;
            video.playsInline = true;
            video.preload = 'auto';
            video.onerror = end;
            video.onloadeddata = async () => {
                video.onloadeddata = null;
                const len = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : hint;
                const times = len > 0 ? [0.2, 0.5, 0.8, 0.35, 0.05].map((f) => Math.min(f * len, Math.max(0, len - 0.1))) : [0.5, 2, 0.05];
                for (const t of times) {
                    if (over || !(await seek(video, t))) continue;
                    const s = snap(video);
                    if (!s) continue;
                    if (!best || s.spread > best.spread) best = s;
                    if (s.spread >= 12 && s.mean > 12) break;
                }
                end();
            };
            video.src = src;
        });
    }

    async function kept(id) {
        const got = await read((k) => k === 'thumb-' + id);
        const t = got.get('thumb-' + id);
        return t && t.url ? t.url : null;
    }

    async function picture(row) {
        const file = files.get(row.id);
        if (!file) return null;
        const got = (await read((k) => k === 'thumb-' + row.id)).get('thumb-' + row.id);
        if (got && got.url && got.size === file.size && got.modified === file.lastModified) return got.url;
        const url = await frame(file, (row.durationMs || 0) / 1000);
        if (url) await write('thumb-' + row.id, { url, size: file.size, modified: file.lastModified });
        return url;
    }

    // ------------------------------------------------------------------
    // The browser asks; the person finds a file
    // ------------------------------------------------------------------

    async function asking() {
        const list = [];
        for (const [id, handles] of asks) {
            for (const h of handles) {
                let hit = null;
                for (const a of list) {
                    if (a.handle === h || (await a.handle.isSameEntry(h).catch(() => false))) {
                        hit = a;
                        break;
                    }
                }
                if (!hit) list.push((hit = { handle: h, ids: new Set() }));
                hit.ids.add(id);
            }
        }
        pending = list.sort((a, b) => b.ids.size - a.ids.size);
        return pending.map((a) => ({ name: a.handle.name, count: a.ids.size }));
    }

    /** Needs a click. true when the person allowed it. */
    async function allow() {
        const first = pending[0];
        if (!first) return true;
        try {
            return (await first.handle.requestPermission({ mode: 'read' })) === 'granted';
        } catch (e) {
            return false;
        }
    }

    /** Needs a click: the computer's file window. The file picked, or null when it was closed. */
    async function find(row) {
        if (typeof window.showOpenFilePicker !== 'function') return null;
        let handle;
        try {
            const folder = (await read((k) => k === 'folder')).get('folder');
            [handle] = await window.showOpenFilePicker(Object.assign({ id: 'meetly-recordings', types: TYPES }, folder ? { startIn: folder } : {}));
        } catch (e) {
            if (e && e.name === 'AbortError') return null;
            throw new Error('The file window did not open: ' + ((e && e.message) || 'the browser refused') + '.');
        }
        const file = await handle.getFile();
        await write('file-' + row.id, { name: file.name, handle });
        asks.delete(row.id);
        return found(row, file, file.name);
    }

    // ------------------------------------------------------------------
    // For a page
    // ------------------------------------------------------------------

    async function check(rows, into, opts) {
        opts = opts || {};
        rows = (rows || []).filter((r) => r.status === 'local');
        if (!supported || !rows.length) return;
        for (const r of rows) if (!into[r.id]) into[r.id] = { state: 'checking', thumb: null };
        const got = await lookAll(rows);
        for (const r of rows) {
            const g = got.get(r.id) || { state: 'missing', known: false };
            const old = into[r.id] || {};
            let thumb = null;
            if (g.state === 'found' && old.state === 'found' && old.size === g.size && old.modified === g.modified) thumb = old.thumb;
            else if (g.state === 'permission') thumb = old.thumb || (await kept(r.id)) || '';
            into[r.id] = Object.assign({}, g, { thumb });
        }
        if (opts.asking) opts.asking(await asking());
        for (const r of (opts.order || []).concat(rows)) {
            const f = into[r.id];
            if (!f || f.state !== 'found' || f.thumb !== null) continue;
            const url = await picture(r).catch(() => null);
            if (into[r.id] === f) f.thumb = url || '';
        }
    }

    async function pick(row, into) {
        const g = await find(row);
        if (!g) return null;
        into[row.id] = Object.assign({}, g, { thumb: null });
        const url = await picture(row).catch(() => null);
        if (into[row.id] && into[row.id].state === 'found') into[row.id].thumb = url || '';
        return g.name;
    }

    /** The File found on this computer for recording id (Put online sends it), or null. */
    const foundFile = (id) => files.get(id) || null;

    window.MeetlyRecFiles = { supported, lookAll, picture, kept, asking, allow, find, check, pick, file: foundFile };
})();
