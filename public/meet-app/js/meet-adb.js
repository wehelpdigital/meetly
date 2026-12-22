/*
 * Meetly meeting room: talking to an Android phone over a USB cable
 * (window.Meet.adb), for meet-phone.js (showing the phone's screen).
 *
 * The browser's WebUSB (Chrome and Edge on a computer) opens the phone's
 * USB debugging interface (class ff, subclass 42, protocol 01) and speaks
 * ADB to it:
 *   - the handshake (CNXN) and the phone's permission (AUTH): the phone asks
 *     "Allow USB debugging?" for this page's key;
 *   - streams to services on the phone (OPEN, then WRTE / OKAY both ways,
 *     CLSE): exec:<command> (its output), shell:<command> (a process that
 *     ends when the stream is closed), sync: (sending a file) and
 *     localabstract:<name> (a socket an app listens on).
 *
 * Every message is a 24-byte header (command, two arguments, the payload's
 * length and byte sum, the command xor ffffffff), all little-endian, then
 * the payload. Over USB the header and the payload are separate transfers.
 *
 * The key lives in this page only: it is made on the first connection and
 * never stored, so nothing kept in the browser can reach a phone without
 * someone tapping Allow on it ("Always allow" lasts until the page closes).
 *
 *   Meet.adb.supported()               WebUSB on a secure page
 *   Meet.adb.known()                   phones this site may already open → [USBDevice]
 *   Meet.adb.pick()                    the browser's list → USBDevice (NotFoundError when cancelled)
 *   Meet.adb.connect(device, {onAuth}) → AdbConnection (onAuth: the phone is asking)
 *   conn.model, conn.banner, conn.maxData, conn.closed (a promise)
 *   conn.open(service)                 → AdbStream {read() → bytes | null at the end, write(bytes), close()}
 *   conn.exec(command)                 → its output (text)
 *   conn.push(path, bytes, mode)       sends a file
 *   conn.close()
 *   new Meet.adb.Reader(stream).exactly(n) → the next n bytes
 */
(function (root) {
    'use strict';

    const Meet = root.Meet = root.Meet || {};
    const ADB = Meet.adb = {};

    const CMD = { CNXN: 0x4e584e43, AUTH: 0x48545541, OPEN: 0x4e45504f, OKAY: 0x59414b4f, CLSE: 0x45534c43, WRTE: 0x45545257 };
    const VERSION = 0x01000001;
    const MAX_DATA = 256 * 1024;     // the most we take in one message (the phone says its own)
    const AUTH_TOKEN = 1, AUTH_SIGNATURE = 2, AUTH_RSAPUBLICKEY = 3;
    const FILTER = { classCode: 0xff, subclassCode: 0x42, protocolCode: 0x01 };
    const enc = new TextEncoder();
    const dec = new TextDecoder();
    ADB.CMD = CMD;

    // inside a frame on another website (the host's "Put it on your website") USB is not allowed: no phone by cable there
    const usbAllowed = () => {
        const policy = root.document && (root.document.permissionsPolicy || root.document.featurePolicy);
        return !policy || typeof policy.allowsFeature !== 'function' || policy.allowsFeature('usb');
    };
    ADB.supported = () => !!(root.navigator && root.navigator.usb && root.isSecureContext !== false && usbAllowed());

    function concat(...parts) {
        let n = 0;
        for (const p of parts) n += p.length;
        const out = new Uint8Array(n);
        let o = 0;
        for (const p of parts) {
            out.set(p, o);
            o += p.length;
        }
        return out;
    }
    ADB.concat = concat;

    /** A message: its 24-byte header and its payload. */
    function message(cmd, a0, a1, data) {
        data = data || new Uint8Array(0);
        const head = new Uint8Array(24);
        const v = new DataView(head.buffer);
        let sum = 0;
        for (let i = 0; i < data.length; i++) sum += data[i];
        v.setUint32(0, cmd, true);
        v.setUint32(4, a0 >>> 0, true);
        v.setUint32(8, a1 >>> 0, true);
        v.setUint32(12, data.length, true);
        v.setUint32(16, sum >>> 0, true);
        v.setUint32(20, (cmd ^ 0xffffffff) >>> 0, true);
        return { head, data };
    }
    ADB.message = message;

    /** The header's fields, or null when these 24 bytes are not a header. */
    function header(h) {
        const v = new DataView(h.buffer, h.byteOffset, 24);
        const cmd = v.getUint32(0, true);
        if (((cmd ^ 0xffffffff) >>> 0) !== v.getUint32(20, true)) return null;
        return { cmd, a0: v.getUint32(4, true), a1: v.getUint32(8, true), len: v.getUint32(12, true) };
    }
    ADB.header = header;

    // ------------------------------------------------------------------
    // The key: RSA-2048, made with the browser's crypto. The phone wants a
    // signature of its 20-byte token as if the token were a SHA-1 digest
    // (PKCS #1 v1.5), which WebCrypto can't make (it hashes first), so the
    // signing is done here with the key's numbers.
    // ------------------------------------------------------------------

    const SHA1_INFO = new Uint8Array([0x30, 0x21, 0x30, 0x09, 0x06, 0x05, 0x2b, 0x0e, 0x03, 0x02, 0x1a, 0x05, 0x00, 0x04, 0x14]);

    function b64urlBytes(s) {
        const b = atob(String(s).replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4));
        const out = new Uint8Array(b.length);
        for (let i = 0; i < b.length; i++) out[i] = b.charCodeAt(i);
        return out;
    }
    function bytesBig(bytes) {
        let hex = '';
        for (const x of bytes) hex += x.toString(16).padStart(2, '0');
        return hex ? BigInt('0x' + hex) : 0n;
    }
    /** n as `size` big-endian bytes. */
    function bigBytes(n, size) {
        const out = new Uint8Array(size);
        for (let i = size - 1; i >= 0; i--) {
            out[i] = Number(n & 0xffn);
            n >>= 8n;
        }
        return out;
    }
    function modPow(b, e, m) {
        let r = 1n;
        b %= m;
        while (e > 0n) {
            if (e & 1n) r = (r * b) % m;
            b = (b * b) % m;
            e >>= 1n;
        }
        return r;
    }
    function modInverse(a, m) {
        let [r0, r1] = [((a % m) + m) % m, m];
        let [s0, s1] = [1n, 0n];
        while (r1 !== 0n) {
            const q = r0 / r1;
            [r0, r1] = [r1, r0 - q * r1];
            [s0, s1] = [s1, s0 - q * s1];
        }
        return ((s0 % m) + m) % m;
    }

    let keyMade = null;
    /** This page's key (made once): {n, e, d, p, q, dp, dq, qi} as BigInts, accepted: the phone took it. */
    ADB.key = function () {
        if (!keyMade) {
            keyMade = (async () => {
                const pair = await root.crypto.subtle.generateKey({ name: 'RSASSA-PKCS1-v1_5', modulusLength: 2048, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-1' }, true, ['sign', 'verify']);
                const jwk = await root.crypto.subtle.exportKey('jwk', pair.privateKey);
                const k = { accepted: false };
                for (const f of ['n', 'e', 'd', 'p', 'q', 'dp', 'dq', 'qi']) k[f] = bytesBig(b64urlBytes(jwk[f]));
                return k;
            })();
            keyMade.catch(() => (keyMade = null));
        }
        return keyMade;
    };

    /** The signature the phone checks: token as a SHA-1 digest, PKCS #1 v1.5, 256 bytes. */
    ADB.sign = function (key, token) {
        const tail = concat(SHA1_INFO, token);
        const em = new Uint8Array(256);
        em[1] = 0x01;
        em.fill(0xff, 2, 256 - tail.length - 1);
        em.set(tail, 256 - tail.length);
        const m = bytesBig(em);
        // the Chinese remainder theorem: four times quicker than m^d mod n
        const m1 = modPow(m % key.p, key.dp, key.p);
        const m2 = modPow(m % key.q, key.dq, key.q);
        const h = (key.qi * (((m1 - m2) % key.p) + key.p)) % key.p;
        return bigBytes(m2 + h * key.q, 256);
    };

    /**
     * The public key as the phone stores it: little-endian words (64, the
     * Montgomery -1/n[0] mod 2^32), the modulus and R^2 mod n (R = 2^2048) as
     * little-endian bytes, the exponent; in base64, then " name" and a NUL.
     */
    ADB.publicKey = function (key, name) {
        const buf = new Uint8Array(524);
        const v = new DataView(buf.buffer);
        const r32 = 1n << 32n;
        v.setUint32(0, 64, true);
        v.setUint32(4, Number((r32 - modInverse(key.n % r32, r32)) % r32), true);
        buf.set(bigBytes(key.n, 256).reverse(), 8);
        buf.set(bigBytes((1n << 4096n) % key.n, 256).reverse(), 264);
        v.setUint32(520, Number(key.e), true);
        let bin = '';
        for (const x of buf) bin += String.fromCharCode(x);
        return enc.encode(btoa(bin) + ' ' + (name || 'meetly@browser') + '\0');
    };

    // ------------------------------------------------------------------
    // USB
    // ------------------------------------------------------------------

    /** The phone's USB debugging interface on this device: {conf, itf, alt} or null. */
    function adbInterface(device) {
        for (const conf of device.configurations || []) {
            for (const itf of conf.interfaces || []) {
                for (const alt of itf.alternates || []) {
                    if (alt.interfaceClass === FILTER.classCode && alt.interfaceSubclass === FILTER.subclassCode && alt.interfaceProtocol === FILTER.protocolCode) return { conf, itf, alt };
                }
            }
        }
        return null;
    }
    ADB.isPhone = (device) => !!adbInterface(device);

    ADB.known = async function () {
        if (!ADB.supported()) return [];
        try {
            return (await root.navigator.usb.getDevices()).filter((d) => adbInterface(d));
        } catch (e) {
            return [];
        }
    };
    ADB.pick = () => root.navigator.usb.requestDevice({ filters: [FILTER] });

    /** The USB side: whole transfers in and out of the interface's two bulk endpoints. */
    class UsbTransport {
        constructor(device) {
            this.device = device;
            this.closed = false;
        }
        async open() {
            const d = this.device;
            const found = adbInterface(d);
            if (!found) throw Object.assign(new Error('This device has no USB debugging connection.'), { code: 'not-adb' });
            if (!d.opened) await d.open();
            if (!d.configuration || d.configuration.configurationValue !== found.conf.configurationValue) await d.selectConfiguration(found.conf.configurationValue);
            this.itf = found.itf.interfaceNumber;
            await d.claimInterface(this.itf);
            if (found.itf.alternates.length > 1) await d.selectAlternateInterface(this.itf, found.alt.alternateSetting);
            for (const ep of found.alt.endpoints) {
                if (ep.type !== 'bulk') continue;
                if (ep.direction === 'in') this.inEp = ep.endpointNumber;
                else {
                    this.outEp = ep.endpointNumber;
                    this.outPacket = ep.packetSize || 512;
                }
            }
            if (!this.inEp || !this.outEp) throw new Error('The phone’s USB debugging connection has no way in or out.');
        }
        async write(bytes) {
            await this.device.transferOut(this.outEp, bytes);
            // a transfer that fills its last packet needs an empty one to end it
            if (bytes.length && bytes.length % this.outPacket === 0) await this.device.transferOut(this.outEp, new Uint8Array(0));
        }
        async read(n) {
            const out = new Uint8Array(n);
            let got = 0;
            while (got < n) {
                const r = await this.device.transferIn(this.inEp, n - got);
                if (r.status === 'stall') {
                    await this.device.clearHalt('in', this.inEp);
                    continue;
                }
                if (r.status !== 'ok') throw new Error('USB read failed (' + r.status + ')');
                const v = new Uint8Array(r.data.buffer, r.data.byteOffset, r.data.byteLength);
                out.set(v.subarray(0, n - got), got);
                got += v.length;
            }
            return out;
        }
        async close() {
            if (this.closed) return;
            this.closed = true;
            try {
                if (this.itf !== undefined) await this.device.releaseInterface(this.itf);
            } catch (e) { /* already gone */ }
            try {
                await this.device.close();
            } catch (e) { /* already gone */ }
        }
    }

    // ------------------------------------------------------------------
    // The connection and its streams
    // ------------------------------------------------------------------

    class AdbStream {
        constructor(conn, local) {
            this.conn = conn;
            this.local = local;
            this.remote = 0;
            this.chunks = [];
            this.waiting = [];
            this.ended = false;
            this.okay = null;
            this.writes = Promise.resolve();
            this.opened = new Promise((resolve, reject) => {
                this.openOk = resolve;
                this.openFail = reject;
            });
        }
        onOkay(remote) {
            if (!this.remote) {
                this.remote = remote;
                this.openOk(this);
                return;
            }
            if (this.okay) {
                const ok = this.okay;
                this.okay = null;
                ok.resolve();
            }
        }
        onData(data) {
            this.conn.send(CMD.OKAY, this.local, this.remote).catch(() => null);
            const w = this.waiting.shift();
            if (w) w(data);
            else this.chunks.push(data);
        }
        onClose() {
            if (this.ended) return;
            this.ended = true;
            this.conn.streams.delete(this.local);
            if (!this.remote) this.openFail(Object.assign(new Error('The phone refused the connection.'), { code: 'refused' }));
            if (this.okay) this.okay.reject(new Error('The connection closed.'));
            this.okay = null;
            this.waiting.splice(0).forEach((w) => w(null));
        }
        /** The next bytes, or null once the stream has ended. */
        read() {
            if (this.chunks.length) return Promise.resolve(this.chunks.shift());
            if (this.ended) return Promise.resolve(null);
            return new Promise((resolve) => this.waiting.push(resolve));
        }
        /** Sends bytes in messages the phone takes, each after the phone said OKAY to the one before. */
        write(bytes) {
            const run = this.writes.then(async () => {
                const max = this.conn.maxData;
                let i = 0;
                do {
                    if (this.ended) throw new Error('The connection closed.');
                    const wait = new Promise((resolve, reject) => (this.okay = { resolve, reject }));
                    wait.catch(() => null);
                    await this.conn.send(CMD.WRTE, this.local, this.remote, bytes.subarray(i, i + max));
                    await wait;
                    i += max;
                } while (i < bytes.length);
            });
            this.writes = run.catch(() => null);
            return run;
        }
        close() {
            if (this.ended) return;
            if (this.remote) this.conn.send(CMD.CLSE, this.local, this.remote).catch(() => null);
            this.onClose();
        }
    }

    /** Reads exact amounts from a stream. */
    class Reader {
        constructor(stream) {
            this.s = stream;
            this.buf = new Uint8Array(0);
            this.at = 0;
        }
        async exactly(n) {
            while (this.buf.length - this.at < n) {
                const chunk = await this.s.read();
                if (!chunk) throw Object.assign(new Error('The phone closed the connection.'), { code: 'ended' });
                this.buf = concat(this.buf.subarray(this.at), chunk);
                this.at = 0;
            }
            const out = this.buf.slice(this.at, this.at + n);
            this.at += n;
            return out;
        }
    }
    ADB.Reader = Reader;

    class AdbConnection {
        constructor(transport) {
            this.t = transport;
            this.streams = new Map();
            this.nextId = 1;
            this.maxData = 4096;
            this.queue = Promise.resolve();
            this.dead = null;
            this.closed = new Promise((resolve) => (this.onClosed = resolve));
        }
        /** Sends one message (one at a time: the header and its payload stay together). */
        send(cmd, a0, a1, data) {
            if (this.dead) return Promise.reject(this.dead);
            const m = message(cmd, a0, a1, data);
            const run = this.queue.then(async () => {
                await this.t.write(m.head);
                if (m.data.length) await this.t.write(m.data);
            });
            this.queue = run.catch(() => null);
            return run;
        }
        async receive() {
            const h = header(await this.t.read(24));
            if (!h) throw new Error('The phone sent something that isn’t ADB.');
            const data = h.len ? await this.t.read(h.len) : new Uint8Array(0);
            return { cmd: h.cmd, a0: h.a0, a1: h.a1, data };
        }
        async handshake(opts) {
            await this.send(CMD.CNXN, VERSION, MAX_DATA, enc.encode('host::\0'));
            let asked = false, signed = false;
            for (;;) {
                const m = await this.receive();
                if (m.cmd === CMD.CNXN) {
                    this.version = m.a0;
                    this.maxData = Math.max(256, Math.min(m.a1 || 4096, MAX_DATA));
                    this.banner = dec.decode(m.data).replace(/\0+$/, '');
                    const model = /ro\.product\.model=([^;]*)/.exec(this.banner);
                    this.model = model ? model[1] : '';
                    if (this.key) this.key.accepted = true;
                    return;
                }
                if (m.cmd !== CMD.AUTH || m.a0 !== AUTH_TOKEN) continue; // left over from an earlier connection
                this.key = this.key || await ADB.key();
                if (this.key.accepted && !signed) {
                    signed = true;
                    await this.send(CMD.AUTH, AUTH_SIGNATURE, 0, ADB.sign(this.key, m.data));
                    continue;
                }
                if (asked) continue; // the phone is still asking
                asked = true;
                if (opts.onAuth) opts.onAuth();
                await this.send(CMD.AUTH, AUTH_RSAPUBLICKEY, 0, ADB.publicKey(this.key, opts.name));
            }
        }
        run() {
            (async () => {
                for (;;) {
                    const m = await this.receive();
                    const s = this.streams.get(m.a1);
                    if (m.cmd === CMD.OKAY) {
                        if (s) s.onOkay(m.a0);
                    } else if (m.cmd === CMD.WRTE) {
                        if (s) s.onData(m.data);
                        else this.send(CMD.CLSE, m.a1, m.a0).catch(() => null);
                    } else if (m.cmd === CMD.CLSE) {
                        if (s) s.onClose();
                    } else if (m.cmd === CMD.CNXN || m.cmd === CMD.AUTH) {
                        throw new Error('The phone restarted its USB debugging.');
                    }
                }
            })().catch((e) => this.fail(e));
        }
        fail(e) {
            if (this.dead) return;
            this.dead = e || new Error('The phone disconnected.');
            this.streams.forEach((s) => s.onClose());
            this.streams.clear();
            this.t.close().catch(() => null);
            this.onClosed(this.dead);
        }
        /**
         * Closes every stream on the phone first (a process started with
         * shell: ends with its stream), then lets go of the USB interface.
         */
        async close() {
            if (this.dead) return;
            for (const s of Array.from(this.streams.values())) s.close();
            await Promise.race([this.queue, new Promise((resolve) => setTimeout(resolve, 800))]);
            this.fail(Object.assign(new Error('Closed.'), { code: 'closed' }));
        }
        /** A stream to a service on the phone (rejects when the phone refuses it). */
        async open(service) {
            if (this.dead) throw this.dead;
            const s = new AdbStream(this, this.nextId++);
            this.streams.set(s.local, s);
            await this.send(CMD.OPEN, s.local, 0, enc.encode(service + '\0'));
            return s.opened;
        }
        /** A command's whole output. */
        async exec(command) {
            const s = await this.open('exec:' + command);
            const parts = [];
            for (let c = await s.read(); c; c = await s.read()) parts.push(c);
            return dec.decode(concat(...parts));
        }
        /** Sends a file (sync protocol: SEND path,mode, DATA ≤ 64 KB, DONE mtime → OKAY or FAIL reason). */
        async push(path, bytes, mode) {
            const s = await this.open('sync:');
            const r = new Reader(s);
            const req = (id, n) => {
                const b = new Uint8Array(8);
                b.set(enc.encode(id));
                new DataView(b.buffer).setUint32(4, n >>> 0, true);
                return b;
            };
            try {
                const spec = enc.encode(path + ',' + (mode || 0o100644));
                await s.write(concat(req('SEND', spec.length), spec));
                for (let i = 0; i < bytes.length; i += 65536) {
                    const part = bytes.subarray(i, i + 65536);
                    await s.write(concat(req('DATA', part.length), part));
                }
                await s.write(req('DONE', Math.floor(Date.now() / 1000)));
                const res = await r.exactly(8);
                const id = dec.decode(res.subarray(0, 4));
                const n = new DataView(res.buffer, res.byteOffset).getUint32(4, true);
                if (id === 'FAIL') throw new Error('The phone could not save the file: ' + dec.decode(await r.exactly(n)));
                if (id !== 'OKAY') throw new Error('The phone answered the file oddly (' + id + ').');
                await s.write(req('QUIT', 0)).catch(() => null);
            } finally {
                s.close();
            }
        }
    }

    /**
     * Opens the phone and shakes hands (the phone may ask its person first).
     * opts: {onAuth(), name: shown on the phone's question, signal: an AbortSignal that gives up}.
     */
    ADB.connect = async function (device, opts) {
        opts = opts || {};
        const t = device && typeof device.transferIn === 'function' ? new UsbTransport(device) : device;
        const stop = () => t.close().catch(() => null);
        if (opts.signal) {
            if (opts.signal.aborted) throw Object.assign(new Error('Cancelled.'), { code: 'cancelled' });
            opts.signal.addEventListener('abort', stop);
        }
        const conn = new AdbConnection(t);
        try {
            if (t.open) await t.open();
            await conn.handshake(opts);
        } catch (e) {
            stop();
            throw opts.signal && opts.signal.aborted ? Object.assign(new Error('Cancelled.'), { code: 'cancelled' }) : e;
        } finally {
            if (opts.signal) opts.signal.removeEventListener('abort', stop);
        }
        conn.run();
        return conn;
    };
})(typeof window !== 'undefined' ? window : globalThis);
