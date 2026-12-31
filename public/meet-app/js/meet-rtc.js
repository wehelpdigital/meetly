/*
 * Meetly meeting room (ported from DS AXIS Meet): the browser-to-browser connections (a mesh: everyone is
 * connected to everyone, so no media server is needed; fine for a panel or
 * a team of up to about 8-10 cameras).
 *
 * Offers, answers and ICE candidates go through the server (Meet.signal /
 * the poll); once connected, sound, video and a data channel flow directly.
 * "Perfect negotiation" (one side polite, one impolite, by peerId) settles
 * offers that cross. The first offer comes from the impolite side only (the
 * polite one waits a few seconds for it): a first offer rolled back in a
 * crossing breaks the data channel's transport in Chrome ("Failed to start
 * SCTP transport"). If a description still fails, both sides start that
 * connection again ({reset} signal). A peer that reloads comes back with a
 * new instance id (every signal and its meta carry it), so its old
 * connection is dropped and a fresh one made.
 *
 *   Meet.rtc.peers           peerId -> Peer
 *   Meet.rtc.broadcast(msg)  to everyone's data channel (sound effects,
 *                            reactions, instant scene changes)
 *   Meet.rtc.reconcileNow(), unpark()   breakout rooms changed (meet-breakout.js): connect to my room's
 *                            people now, and let through the offers they sent while my page still had them
 *                            in another room
 *   events: 'remote-streams' (peerId), 'peer-state' (peerId, state), 'dc' (msg, peerId)
 *
 * One of two engines (Meet.engines.p2p; a webinar's audience is on the other,
 * meet-watch.js): meet-engine.js makes it Meet.rtc and calls start() / stop()
 * when I switch. Stopped, it keeps no connections and parks the offers that
 * arrive (replayed on start). It only connects to people whose meta says
 * they are on this engine too (meta.eng, set by meet-engine; none: an older
 * page, taken as p2p), so nobody waits for an offer from someone who has
 * not switched yet.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const R = { peers: new Map(), ice: null, engine: 'p2p', active: false };
    Meet.engines = Meet.engines || {};
    Meet.engines.p2p = R;
    if (!Meet.rtc) Meet.rtc = R;

    class Peer {
        constructor(id, inst) {
            this.id = id;
            this.inst = inst || null;
            this.polite = Meet.me.peerId < id;
            this.makingOffer = false;
            this.ignoreOffer = false;
            this.settingAnswer = false;
            this.pendingIce = [];
            this.streams = new Map(); // streamId -> MediaStream
            this.audio = null;        // <audio> playing their voice
            this.state = 'new';
            this.closed = false;
            this.disconnectedAt = 0;
            const pc = this.pc = new RTCPeerConnection({ iceServers: (R.ice && R.ice.iceServers) || [{ urls: 'stun:stun.l.google.com:19302' }], bundlePolicy: 'max-bundle' });
            this.dc = pc.createDataChannel('meet', { negotiated: true, id: 0 });
            this.dc.onmessage = (e) => {
                let msg = null;
                try {
                    msg = JSON.parse(e.data);
                } catch (err) {
                    return;
                }
                Meet.emit('dc', msg, this.id);
            };
            this.dc.onopen = () => {
                Meet.emit('dc-open', this.id);
                this.tune();
            };
            this.senders = { mic: null, cam: null, screens: new Map() };
            this.addLocal();

            pc.onnegotiationneeded = async () => {
                try {
                    this.makingOffer = true;
                    await pc.setLocalDescription();
                    Meet.signal(this.id, 'sdp', { d: pc.localDescription.toJSON(), t: this.inst });
                } catch (e) {
                    console.warn('Meet: offer failed', e);
                } finally {
                    this.makingOffer = false;
                }
            };
            let iceBatch = [], iceTimer = null;
            pc.onicecandidate = ({ candidate }) => {
                if (!candidate) return;
                iceBatch.push(candidate.toJSON());
                if (!iceTimer) {
                    iceTimer = setTimeout(() => {
                        Meet.signal(this.id, 'ice', { c: iceBatch, t: this.inst });
                        iceBatch = [];
                        iceTimer = null;
                    }, 120);
                }
            };
            pc.ontrack = (e) => {
                const stream = e.streams && e.streams[0] ? e.streams[0] : new MediaStream([e.track]);
                if (!this.streams.has(stream.id)) {
                    this.streams.set(stream.id, stream);
                    stream.addEventListener('removetrack', () => {
                        if (!stream.getTracks().length) this.streams.delete(stream.id);
                        this.onStreams();
                    });
                }
                e.track.addEventListener('ended', () => this.onStreams());
                e.track.addEventListener('unmute', () => this.onStreams());
                this.onStreams();
            };
            pc.onconnectionstatechange = () => {
                const s = pc.connectionState;
                this.state = s;
                Meet.emit('peer-state', this.id, s);
                if (s === 'connected') {
                    this.disconnectedAt = 0;
                    this.tune();
                } else if (s === 'failed') {
                    this.restart();
                } else if (s === 'disconnected') {
                    this.disconnectedAt = Date.now();
                    setTimeout(() => {
                        if (!this.closed && pc.connectionState === 'disconnected' && Date.now() - this.disconnectedAt >= 5000) this.restart();
                    }, 5200);
                }
            };
        }

        /** My microphone, camera and screens on this connection. */
        addLocal() {
            const m = Meet.media;
            if (m.micTrack) this.senders.mic = this.pc.addTrack(m.micTrack, m.camStream);
            const cam = m.camTrack();
            if (cam) this.senders.cam = this.pc.addTrack(cam, m.camStream);
            for (const s of m.screens) this.addScreen(s);
        }
        addScreen(s) {
            if (this.senders.screens.has(s.id)) return;
            const list = s.stream.getTracks().map((t) => this.pc.addTrack(t, s.stream));
            this.senders.screens.set(s.id, list);
        }
        /** The mic or camera changed (device, background, on/off): swap tracks without a new offer when possible. */
        updateLocal(tracks) {
            const m = Meet.media;
            for (const kind of ['mic', 'cam']) {
                const track = tracks[kind] || null;
                const sender = this.senders[kind];
                if (sender) {
                    if (sender.track !== track) sender.replaceTrack(track).catch(() => null);
                } else if (track) {
                    this.senders[kind] = this.pc.addTrack(track, m.camStream);
                }
            }
            this.tune();
        }
        updateScreens(screens) {
            const ids = new Set(screens.map((s) => s.id));
            for (const [id, list] of this.senders.screens) {
                if (!ids.has(id)) {
                    for (const sender of list) {
                        try {
                            this.pc.removeTrack(sender);
                        } catch (e) { /* closed */ }
                    }
                    this.senders.screens.delete(id);
                }
            }
            for (const s of screens) this.addScreen(s);
            this.tune();
        }

        async onSignal(s) {
            const pc = this.pc;
            const data = s.data || {};
            if (s.kind === 'sdp' && data.d) {
                const desc = data.d;
                const readyForOffer = !this.makingOffer && (pc.signalingState === 'stable' || this.settingAnswer);
                const collision = desc.type === 'offer' && !readyForOffer;
                this.ignoreOffer = !this.polite && collision;
                if (this.ignoreOffer) return;
                try {
                    this.settingAnswer = desc.type === 'answer';
                    await pc.setRemoteDescription(desc);
                    this.settingAnswer = false;
                    await this.flushIce();
                    if (desc.type === 'offer') {
                        await pc.setLocalDescription();
                        Meet.signal(this.id, 'sdp', { d: pc.localDescription.toJSON(), t: this.inst });
                    }
                } catch (e) {
                    this.settingAnswer = false;
                    console.warn('Meet: could not use the description', e);
                    // stuck half-way (e.g. a crossing that broke the data channel's transport): both sides start over
                    if (!this.closed && pc.signalingState !== 'stable') resetPeer(this.id, true);
                }
            } else if (s.kind === 'ice' && Array.isArray(data.c)) {
                for (const c of data.c) {
                    if (!pc.remoteDescription) {
                        this.pendingIce.push(c);
                        continue;
                    }
                    try {
                        await pc.addIceCandidate(c);
                    } catch (e) {
                        if (!this.ignoreOffer) console.debug('Meet: candidate refused', e.message);
                    }
                }
            }
        }
        async flushIce() {
            const list = this.pendingIce.splice(0);
            for (const c of list) {
                try {
                    await this.pc.addIceCandidate(c);
                } catch (e) { /* stale */ }
            }
        }
        restart() {
            if (this.closed) return;
            try {
                this.pc.restartIce();
            } catch (e) { /* older browser: the next state change tries again */ }
        }
        send(msg) {
            if (this.dc && this.dc.readyState === 'open') {
                try {
                    this.dc.send(typeof msg === 'string' ? msg : JSON.stringify(msg));
                    return true;
                } catch (e) {
                    return false;
                }
            }
            return false;
        }
        onStreams() {
            const voice = this.cam();
            const track = voice ? voice.getAudioTracks()[0] : null;
            if (track !== this.voiceTrack) {
                this.voiceTrack = track;
                if (!this.audio) {
                    this.audio = Meet.pool(new Audio()); // in the page: phones play it more reliably
                    this.audio.autoplay = true;
                    if (Meet.media.prefs.spkId && this.audio.setSinkId) this.audio.setSinkId(Meet.media.prefs.spkId).catch(() => null);
                }
                this.audio.srcObject = track ? new MediaStream([track]) : null;
                if (track) this.audio.play().catch(() => Meet.emit('autoplay-blocked'));
                Meet.levels.watch(this.id, track);
            }
            // screens' sound (a video played in a shared tab) into the recording and the level meters
            for (const [sid, st] of this.streams) {
                const kind = this.kindOf(sid);
                if (kind === 'screen') {
                    const at = st.getAudioTracks()[0];
                    const key = 'screen:' + this.id + ':' + sid;
                    if (at && !Meet.levels.meters.has(key)) {
                        Meet.levels.watch(key, at);
                        // heard through an <audio> too (WebRTC sound only plays from a media element)
                        const el = Meet.pool(new Audio());
                        el.srcObject = new MediaStream([at]);
                        el.play().catch(() => null);
                        (this.extraAudio = this.extraAudio || new Map()).set(key, el);
                    }
                }
            }
            Meet.emit('remote-streams', this.id);
        }
        kindOf(streamId) {
            const p = Meet.people.get(this.id);
            const s = p && p.meta && p.meta.streams ? p.meta.streams[streamId] : null;
            if (s && s.kind) return s.kind;
            // before their meta arrives: the stream with their voice is the camera
            const st = this.streams.get(streamId);
            return st && st.getAudioTracks().length && !(p && p.meta && p.meta.streams) ? 'cam' : 'unknown';
        }
        /** Their camera stream (voice + camera). */
        cam() {
            for (const [sid, st] of this.streams) if (this.kindOf(sid) === 'cam') return st;
            return null;
        }
        /** [{id, stream, kind, label}] of their screens and extra cameras. */
        extras() {
            const p = Meet.people.get(this.id);
            const out = [];
            for (const [sid, st] of this.streams) {
                const kind = this.kindOf(sid);
                if ((kind === 'screen' || kind === 'cam2') && st.getVideoTracks().some((t) => t.readyState === 'live')) {
                    const info = p && p.meta && p.meta.streams ? p.meta.streams[sid] : null;
                    out.push({ id: sid, stream: st, kind, label: info && info.label, phone: !!(info && info.phone) });
                }
            }
            return out;
        }
        /**
         * Bitrates: fewer people → more each. The recording host gets the best
         * picture (its stage is what the episode is made of), and so does the
         * one sending a webinar to its audience.
         */
        tune() {
            const n = Math.max(1, R.peers.size);
            const them = Meet.people.get(this.id);
            const toRecorder = !!(them && them.meta && (them.meta.rec || them.meta.live));
            let cam = n <= 1 ? 1500000 : n <= 3 ? 900000 : n <= 5 ? 600000 : 380000;
            let scale = n <= 5 ? 1 : 1.5;
            if (toRecorder) {
                cam = Math.max(cam, 1600000);
                scale = 1;
            } else if (them && them.meta && them.meta.cast) {
                // a webinar's broadcast is 720p: sharp enough for it, and up to 9 of these still fit the host's internet
                cam = Math.max(cam, n <= 4 ? 1200000 : 700000);
                scale = 1;
            }
            const screen = n <= 3 || toRecorder ? 2500000 : them && them.meta && them.meta.cast ? 1600000 : 1200000;
            for (const sender of this.pc.getSenders()) {
                if (!sender.track || sender.track.kind !== 'video') continue;
                const isScreen = sender !== this.senders.cam;
                const params = sender.getParameters();
                if (!params.encodings || !params.encodings.length) params.encodings = [{}];
                const e = params.encodings[0];
                const want = isScreen ? { maxBitrate: screen, maxFramerate: 15, scaleResolutionDownBy: 1 } : { maxBitrate: cam, maxFramerate: 30, scaleResolutionDownBy: scale };
                if (e.maxBitrate === want.maxBitrate && e.scaleResolutionDownBy === want.scaleResolutionDownBy) continue;
                Object.assign(e, want);
                if (isScreen) params.degradationPreference = 'maintain-resolution';
                sender.setParameters(params).catch(() => null);
            }
        }
        close() {
            this.closed = true;
            try {
                this.pc.close();
            } catch (e) { /* already */ }
            if (this.audio) {
                Meet.unpool(this.audio);
                this.audio = null;
            }
            if (this.extraAudio) this.extraAudio.forEach((el) => Meet.unpool(el));
            for (const key of Array.from(Meet.levels.meters.keys())) {
                if (key === this.id || key.indexOf('screen:' + this.id + ':') === 0) Meet.levels.unwatch(key);
            }
        }
    }
    R.Peer = Peer;

    function peerFor(id, inst) {
        let p = R.peers.get(id);
        if (p && inst && p.inst && p.inst !== inst) {
            // they reloaded: start over with their new page
            p.close();
            R.peers.delete(id);
            Meet.emit('peer-gone', id);
            p = null;
        }
        if (!p) {
            p = new Peer(id, inst);
            R.peers.set(id, p);
            Meet.emit('peer-new', id);
        } else if (inst && !p.inst) {
            p.inst = inst;
        }
        return p;
    }

    /** How long the polite side waits for the other's first offer before making one itself (ms). */
    const POLITE_WAIT = 6000;
    const firstSeen = new Map(); // peerId|instance -> when first seen in the room

    /**
     * Drops the connection to `id` and starts again: the impolite side makes
     * a fresh one at once (its offer comes first), the polite side waits for
     * it. `tell`: ask them to do the same.
     */
    function resetPeer(id, tell) {
        const old = R.peers.get(id);
        const them = Meet.people.get(id);
        const inst = (old && old.inst) || (them && them.meta && them.meta.inst) || null;
        if (old) {
            old.close();
            R.peers.delete(id);
            Meet.emit('peer-gone', id);
        }
        if (tell) Meet.signal(id, 'sdp', { reset: 1, t: inst });
        firstSeen.delete(id + '|' + inst);
        if (Meet.me.peerId > id && inst && Meet.people.has(id)) peerFor(id, inst);
    }
    R.reset = resetPeer;

    /**
     * Someone on the other engine (their page has not switched yet, or already has), or in another breakout
     * room than me (meet-breakout.js): no connection with them.
     */
    const elsewhere = (info, id) => !!(info && info.meta && info.meta.eng && info.meta.eng !== 'p2p') || !!(Meet.apart && Meet.apart(id));

    /** Keeps one connection per person in the room (called after every poll). */
    function reconcile(people) {
        if (!R.active || Meet.me.status !== 'in') return;
        for (const [id, info] of people) {
            if (id === Meet.me.peerId) continue;
            const inst = info.meta && info.meta.inst;
            if (elsewhere(info, id)) {
                const stale = R.peers.get(id);
                if (stale) {
                    stale.close();
                    R.peers.delete(id);
                    Meet.emit('peer-gone', id);
                }
                firstSeen.delete(id + '|' + inst);
                continue;
            }
            // perfect negotiation sorts out later offers that cross (renegotiation); the first one comes from one side
            const existing = R.peers.get(id);
            if (existing) {
                if (inst && existing.inst && existing.inst !== inst) {
                    // they reloaded: the old connection goes; the new one starts as with someone new
                    existing.close();
                    R.peers.delete(id);
                    Meet.emit('peer-gone', id);
                } else {
                    if (inst && !existing.inst) existing.inst = inst;
                    continue;
                }
            }
            if (!inst) continue; // they have not finished joining
            // the polite side lets the other make the first offer (its own would cross it), unless none comes
            if (Meet.me.peerId < id) {
                const since = firstSeen.get(id + '|' + inst) || Date.now();
                firstSeen.set(id + '|' + inst, since);
                if (Date.now() - since < POLITE_WAIT) continue;
            }
            const p = peerFor(id, inst);
            p.seenAt = Date.now();
        }
        const now = Date.now();
        for (const [id, p] of R.peers) {
            if (!people.has(id)) {
                p.goneSince = p.goneSince || now;
                if (now - p.goneSince > 6000) {
                    p.close();
                    R.peers.delete(id);
                    Meet.emit('peer-gone', id);
                }
            } else {
                p.goneSince = 0;
            }
        }
    }

    Meet.on('people', (people) => reconcile(people));
    /** Offers and candidates that came while stopped: replayed on start (at most 20 seconds old). */
    let parked = [];
    function onSignal(s) {
        if (s.kind === 'event') return; // meet-ui handles events (mute, removed...)
        if (s.kind !== 'sdp' && s.kind !== 'ice') return;
        if (Meet.me.status !== 'in' || s.from === Meet.me.peerId) return;
        if (!R.active) {
            parked.push({ s, at: Date.now() });
            if (parked.length > 300) parked = parked.slice(-300);
            return;
        }
        const inst = s.data && s.data.n;
        // meant for an earlier page of mine (before a reload): not for this one
        if (s.data && s.data.t && s.data.t !== Meet.instance) return;
        // from someone in another breakout room: kept a while, in case my page hears late that we are in the same one
        if (Meet.apart && Meet.apart(s.from)) {
            apartParked.push({ s, at: Date.now() });
            if (apartParked.length > 300) apartParked = apartParked.slice(-300);
            return;
        }
        if (s.kind === 'sdp' && s.data && s.data.reset) {
            resetPeer(s.from, false); // their side got stuck: start this connection again
            return;
        }
        const p = peerFor(s.from, inst);
        p.onSignal(s);
    }
    Meet.on('signal', onSignal);
    let apartParked = [];
    /** Breakout rooms changed: the offers that came from people now in my room go through (20 seconds at most). */
    R.unpark = function () {
        const now = Date.now();
        const ready = apartParked.filter((x) => now - x.at < 20000 && !(Meet.apart && Meet.apart(x.s.from)));
        apartParked = apartParked.filter((x) => now - x.at < 20000 && Meet.apart && Meet.apart(x.s.from));
        ready.forEach((x) => onSignal(x.s));
    };
    /** Connects and lets go now (breakout rooms changed), not at the next poll. */
    R.reconcileNow = () => reconcile(Meet.people);
    Meet.on('local-tracks', (tracks) => R.peers.forEach((p) => p.updateLocal(tracks)));
    Meet.on('local-screens', (screens) => R.peers.forEach((p) => p.updateScreens(screens)));
    Meet.on('speaker-device', (id) => R.peers.forEach((p) => {
        if (p.audio && p.audio.setSinkId) p.audio.setSinkId(id || '').catch(() => null);
    }));
    // a peer's meta changed (their stream kinds arrived, or they started recording): re-sort and re-tune
    Meet.on('people', (people, prev) => {
        for (const [id, info] of people) {
            const before = prev.get(id);
            if (!before || JSON.stringify(before.meta) !== JSON.stringify(info.meta)) {
                const p = R.peers.get(id);
                if (p) {
                    p.onStreams();
                    p.tune();
                }
            }
        }
    });

    R.broadcast = function (msg) {
        const s = JSON.stringify(msg);
        let n = 0;
        R.peers.forEach((p) => {
            if (p.send(s)) n++;
        });
        return n;
    };
    R.sendTo = (id, msg) => {
        const p = R.peers.get(id);
        return p ? p.send(msg) : false;
    };
    R.closeAll = function () {
        R.peers.forEach((p) => p.close());
        R.peers.clear();
    };
    /** Becomes the room's engine (meet-engine.js): connects to everyone on p2p, with my current mic, camera and screens. */
    R.start = function () {
        R.active = true;
        firstSeen.clear();
        const now = Date.now();
        const replay = parked.filter((x) => now - x.at < 20000 && Meet.people.has(x.s.from));
        parked = [];
        replay.forEach((x) => onSignal(x.s));
        reconcile(Meet.people);
    };
    /** Another engine takes over: every connection closes (their sound and level meters with it). */
    R.stop = function () {
        R.active = false;
        const ids = Array.from(R.peers.keys());
        R.closeAll();
        firstSeen.clear();
        parked = [];
        ids.forEach((id) => {
            Meet.emit('peer-gone', id);
            Meet.emit('remote-streams', id);
        });
        return Promise.resolve();
    };
    R.setIce = function (ice) {
        R.ice = ice;
        R.peers.forEach((p) => {
            try {
                p.pc.setConfiguration(Object.assign(p.pc.getConfiguration(), { iceServers: ice.iceServers }));
            } catch (e) { /* kept */ }
        });
    };
})();
