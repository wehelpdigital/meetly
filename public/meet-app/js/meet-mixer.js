/*
 * Meetly meeting room: the Studio's audio mixer (window.Meet.mixer).
 *
 * Channels, each with a fader (0-150%), a mute and a live level:
 *
 *   mic       my microphone: what the others hear and the recording
 *   in:<id>   extra audio inputs (another mic, a mixer, an instrument): mixed
 *             with Web Audio into my outgoing voice (M.micTrack, which both
 *             meet-rtc and meet-livekit send) and into the recording
 *   screen    the sound of shared screens and tabs (mine and others')
 *   music     the room's background music
 *   clips     the Studio's video clips (meet-scenes.js)
 *   media     videos put on the stage from Screens & media
 *   sfx       sound effects
 *   <peerId>  each guest: what I hear of them and their level in the recording
 *             (the recording is made in my browser when I record)
 *   master    the recording's mix (meter only)
 *
 * My voice goes through the mixer only once it is needed (an extra input is
 * added, or the mic fader leaves 100%); until then the microphone track is
 * sent as it is. Levels of my own channels persist in this browser
 * (localStorage "meet:mixer"); a guest's level lasts this visit only.
 * Monitoring a guest tops out at 100% (a browser can't play a call louder);
 * above that only the recording gets louder.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const clamp = Meet.clamp;
    const A = Meet.audio;
    const M = Meet.media;
    const L = Meet.levels;
    const KEY = 'meet:mixer';
    const GUEST_KEY = 'meet:mixer:' + (C.code || '');
    const MAX = 1.5;

    function load(store, key, def) {
        try {
            return Object.assign(def, JSON.parse(store.getItem(key) || '{}'));
        } catch (e) {
            return def;
        }
    }
    const prefs = load(localStorage, KEY, { lv: {}, mu: {}, inputs: [] });
    prefs.lv = prefs.lv || {};
    prefs.mu = prefs.mu || {};
    prefs.inputs = Array.isArray(prefs.inputs) ? prefs.inputs.slice(0, 4) : [];
    const guests = load(sessionStorage, GUEST_KEY, { lv: {}, mu: {} });
    const isGuestKey = (k) => !/^(mic|screen|music|clips|media|sfx|master|in:.*)$/.test(k);

    const MX = Meet.mixer = { inputs: new Map(), routed: false };

    function save() {
        try {
            localStorage.setItem(KEY, JSON.stringify({ lv: prefs.lv, mu: prefs.mu, inputs: prefs.inputs }));
            sessionStorage.setItem(GUEST_KEY, JSON.stringify(guests));
        } catch (e) { /* not kept */ }
    }
    const store = (k) => (isGuestKey(k) ? guests : prefs);

    /** A channel's fader, 0..1.5 (1 = as it comes). */
    MX.level = function (k) {
        const v = store(k).lv[k];
        return v === undefined || v === null || isNaN(Number(v)) ? 1 : clamp(Number(v), 0, MAX);
    };
    MX.muted = (k) => !!store(k).mu[k];
    /** What a channel's gain is now (fader × mute). */
    const eff = (k) => (MX.muted(k) ? 0 : MX.level(k));

    /** The recording-path gain of a watched voice or screen (Meet.levels.watch asks). */
    MX.recGain = function (id) {
        if (id === 'me') return eff('mic');
        if (String(id).indexOf('screen:') === 0) return eff('screen');
        return eff(id);
    };

    MX.set = function (k, v) {
        store(k).lv[k] = Math.round(clamp(Number(v) || 0, 0, MAX) * 100) / 100;
        save();
        apply(k);
    };
    MX.mute = function (k, on) {
        if (k === 'mic') {
            // the mic's mute is the mic button
            M.setMic(!on).catch((e) => Meet.toast('error', e.message));
            return;
        }
        if (on) store(k).mu[k] = 1;
        else delete store(k).mu[k];
        save();
        apply(k);
    };

    // ------------------------------------------------------------------
    // Applying the faders to the sound engine
    // ------------------------------------------------------------------

    function ramp(param, v) {
        if (!param || !A.ctx) return;
        param.setTargetAtTime(v, A.ctx.currentTime, 0.03);
    }
    function remotePeers() {
        return (Meet.rtc && Meet.rtc.peers) || new Map();
    }
    /** The <audio> elements that play remote screens' sound for me (mesh: extraAudio; LiveKit: screens' audioEl). */
    function screenAudioEls() {
        const out = [];
        remotePeers().forEach((p) => {
            if (p.extraAudio) p.extraAudio.forEach((el) => out.push(el));
            if (p.screens && p.screens.forEach) p.screens.forEach((sc) => sc && sc.audioEl && out.push(sc.audioEl));
        });
        return out;
    }
    function apply(k) {
        if (!A.ctx) return;
        if (k === 'mic' || k === undefined) {
            const m = L.meters.get('me');
            if (m && m.gain) ramp(m.gain.gain, eff('mic'));
            if (send) ramp(send.micGain.gain, MX.level('mic'));
            if (k === 'mic' && MX.level('mic') !== 1) route();
        }
        if (k === 'screen' || k === undefined) {
            L.meters.forEach((m, id) => String(id).indexOf('screen:') === 0 && m.gain && ramp(m.gain.gain, eff('screen')));
            screenAudioEls().forEach((el) => (el.volume = clamp(eff('screen'), 0, 1)));
        }
        if ((k === 'music' || k === undefined) && A.musicMix) ramp(A.musicMix.gain, eff('music'));
        if ((k === 'clips' || k === undefined) && A.clips) ramp(A.clips.gain, eff('clips'));
        if ((k === 'media' || k === undefined) && A.media) ramp(A.media.gain, eff('media'));
        if ((k === 'sfx' || k === undefined) && A.sfx) ramp(A.sfx.gain, eff('sfx'));
        if (k !== undefined && String(k).indexOf('in:') === 0) {
            const inp = MX.inputs.get(k.slice(3));
            if (inp) ramp(inp.gain.gain, eff(k));
        }
        if (k === undefined || isGuestKey(k)) {
            remotePeers().forEach((p, id) => {
                if (k !== undefined && id !== k) return;
                const m = L.meters.get(id);
                if (m && m.gain) ramp(m.gain.gain, eff(id));
                if (p.audio) p.audio.volume = clamp(eff(id), 0, 1);
            });
        }
        if (k === undefined) MX.inputs.forEach((inp, id) => ramp(inp.gain.gain, eff('in:' + id)));
    }
    MX.applyAll = () => apply(undefined);
    Meet.on('audio-ready', () => setTimeout(() => apply(undefined), 0));
    Meet.on('level-watch', (id) => {
        if (id !== 'me' && String(id).indexOf('screen:') !== 0) apply(id);
        else if (String(id).indexOf('screen:') === 0) apply('screen');
    });
    Meet.on('remote-streams', (id) => {
        apply(id);
        apply('screen');
    });

    // ------------------------------------------------------------------
    // My outgoing voice: the microphone, or a mix with my extra inputs
    // ------------------------------------------------------------------

    let send = null; // {dest, micGain, micSrc, raw}
    function graph() {
        if (send) return send;
        A.init();
        const dest = A.ctx.createMediaStreamDestination();
        const micGain = A.ctx.createGain();
        micGain.gain.value = MX.level('mic');
        micGain.connect(dest);
        send = { dest, micGain, micSrc: null, raw: null };
        return send;
    }
    /** Turns the mix on (it stays on for this visit: swapping tracks back and forth would cut the voice). */
    function route() {
        if (MX.routed) return;
        MX.routed = true;
        graph();
        M.refreshSend();
    }
    /** meet-media asks: the track to send for this microphone track. */
    MX.sendTrack = function (raw) {
        if (!MX.routed) return raw;
        const g = graph();
        if (g.raw !== raw) {
            if (g.micSrc) {
                try {
                    g.micSrc.disconnect();
                } catch (e) { /* gone */ }
            }
            g.micSrc = raw ? A.ctx.createMediaStreamSource(new MediaStream([raw])) : null;
            if (g.micSrc) g.micSrc.connect(g.micGain);
            g.raw = raw;
        }
        return g.dest.stream.getAudioTracks()[0];
    };

    /** Adds an audio input (a device id): mixed into my voice and the recording. */
    MX.addInput = async function (deviceId, label) {
        if (!deviceId || MX.inputs.has(deviceId)) return MX.inputs.get(deviceId);
        if (MX.inputs.size >= 4) throw new Error('Four extra inputs at most.');
        A.init();
        A.resume();
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: { deviceId: { exact: deviceId }, echoCancellation: true, noiseSuppression: !!M.prefs.noise, autoGainControl: false },
            });
        } catch (e) {
            throw M.friendly(e, 'microphone');
        }
        const track = stream.getAudioTracks()[0];
        const src = A.ctx.createMediaStreamSource(stream);
        const gain = A.ctx.createGain();
        gain.gain.value = eff('in:' + deviceId);
        const an = A.ctx.createAnalyser();
        an.fftSize = 512;
        src.connect(gain);
        gain.connect(an);
        gain.connect(A.voices); // the recording
        const g = graph();
        gain.connect(g.dest);   // my voice
        const inp = { id: deviceId, label: label || (track && track.label) || 'Audio input', stream, track, src, gain, an, buf: new Float32Array(512) };
        MX.inputs.set(deviceId, inp);
        if (track) track.addEventListener('ended', () => MX.removeInput(deviceId, true));
        if (!prefs.inputs.some((x) => x.id === deviceId)) {
            prefs.inputs.push({ id: deviceId, label: inp.label });
            save();
        }
        route();
        Meet.emit('mixer-inputs');
        return inp;
    };
    MX.removeInput = function (deviceId, lost) {
        const inp = MX.inputs.get(deviceId);
        if (inp) {
            try {
                inp.src.disconnect();
                inp.gain.disconnect();
            } catch (e) { /* gone */ }
            inp.stream.getTracks().forEach((t) => t.stop());
            MX.inputs.delete(deviceId);
            if (lost) Meet.toast('warning', inp.label + ' stopped (unplugged?). Add it again in Studio > Audio mixer.');
        }
        if (!lost) {
            prefs.inputs = prefs.inputs.filter((x) => x.id !== deviceId);
            save();
        }
        Meet.emit('mixer-inputs');
    };
    /** Inputs added on an earlier visit come back (hosts on a computer, once in the room). */
    MX.restoreInputs = async function () {
        if (Meet.mobile || !prefs.inputs.length) return;
        await M.listDevices();
        for (const x of prefs.inputs.slice()) {
            if (!M.devices.mics.some((d) => d.deviceId === x.id)) continue;
            await MX.addInput(x.id, x.label).catch(() => null);
        }
    };
    MX.savedInputs = () => prefs.inputs.slice();
    Meet.on('status', (status) => {
        if (status === 'in') return;
        if (['ended', 'left', 'removed', 'denied', 'gone'].includes(status)) {
            MX.inputs.forEach((inp) => inp.stream.getTracks().forEach((t) => t.stop()));
        }
    });

    // ------------------------------------------------------------------
    // Levels for the meters (read only while the mixer is on screen)
    // ------------------------------------------------------------------

    const taps = new Map(); // bus key -> {an, buf}
    function tap(k, node) {
        if (!node || !A.ctx) return null;
        let t = taps.get(k);
        if (!t) {
            const an = A.ctx.createAnalyser();
            an.fftSize = 512;
            an.smoothingTimeConstant = 0.3;
            node.connect(an);
            t = { an, buf: new Float32Array(512), lv: 0 };
            taps.set(k, t);
        }
        return t;
    }
    function rms(an, buf) {
        an.getFloatTimeDomainData(buf);
        let sum = 0;
        for (let i = 0; i < buf.length; i++) sum += buf[i] * buf[i];
        return clamp(Math.sqrt(sum / buf.length) * 7, 0, 1);
    }
    const BUS = { music: () => A.musicMix, clips: () => A.clips, media: () => A.media, sfx: () => A.sfx, master: () => A.recIn };
    /** A channel's level now, 0..1 (after its fader). */
    MX.meter = function (k) {
        if (!A.ctx) return 0;
        if (BUS[k]) {
            const t = tap(k, BUS[k]());
            if (!t) return 0;
            t.lv = t.lv * 0.4 + rms(t.an, t.buf) * 0.6;
            return t.lv;
        }
        if (k.indexOf('in:') === 0) {
            const inp = MX.inputs.get(k.slice(3));
            return inp ? rms(inp.an, inp.buf) : 0;
        }
        if (k === 'mic') return M.micOn ? clamp((L.level.get('me') || 0) * MX.level('mic'), 0, 1) : 0;
        if (k === 'screen') {
            let mx = 0;
            L.level.forEach((v, id) => String(id).indexOf('screen:') === 0 && (mx = Math.max(mx, v)));
            return clamp(mx * eff('screen'), 0, 1);
        }
        return clamp((L.level.get(k) || 0) * eff(k), 0, 1);
    };

    /** The channels to show now: [{key, label, kind, icon}] (guests: the people whose voice I get). */
    MX.channels = function () {
        const out = [{ key: 'mic', label: 'My mic', kind: 'mine', icon: 'bx-microphone' }];
        MX.inputs.forEach((inp, id) => out.push({ key: 'in:' + id, label: inp.label, kind: 'input', icon: 'bx-plug' }));
        out.push({ key: 'screen', label: 'Screen & tab sound', kind: 'bus', icon: 'bx-desktop' });
        out.push({ key: 'music', label: 'Music', kind: 'bus', icon: 'bx-music' });
        out.push({ key: 'clips', label: 'Video clips', kind: 'bus', icon: 'bx-movie-play' });
        out.push({ key: 'media', label: 'Stage videos', kind: 'bus', icon: 'bx-images' });
        out.push({ key: 'sfx', label: 'Sound effects', kind: 'bus', icon: 'bx-volume-full' });
        remotePeers().forEach((p, id) => {
            const who = Meet.people.get(id);
            if (!p.audio && !L.meters.has(id)) return;
            out.push({ key: id, label: (who && who.name) || 'Guest', kind: 'guest', icon: 'bx-user-voice' });
        });
        return out;
    };
})();
