/*
 * Meetly meeting room: big rooms on LiveKit (an SFU), in place of the
 * mesh in meet-rtc.js. Same interface, so the stage, the recorder and the
 * controls do not know which one runs (Meet.engines.livekit; meet-engine.js
 * makes it Meet.rtc and calls start() / stop() when the server moves the
 * room up past 10 people or back down; the client library is loaded then):
 *
 *   Meet.rtc.peers           peerId -> LkPeer {id, cam(), extras(), audio, send()}
 *   Meet.rtc.broadcast(msg)  to everyone (LiveKit data messages, topic "meet")
 *   Meet.rtc.sendTo(id, msg) to one person
 *   Meet.rtc.closeAll()      leave the LiveKit room
 *   Meet.rtc.setIce()        nothing to do (LiveKit brings its own ICE/TURN)
 *   events: 'remote-streams' (peerId), 'peer-new' / 'peer-gone' (peerId),
 *           'peer-state' (peerId, state), 'dc' (msg, peerId), 'lk-state' (state, message)
 *
 * How it runs (livekit-client 2.x, public/meet-app/vendor/livekit-client.umd.js,
 * window.LivekitClient):
 *   - once this person is in the room (the first poll with status "in"),
 *     the page asks /api/meet/v1/livekit-token for {url, token} (the server
 *     signs it; the host's carries roomAdmin) and connects;
 *   - identities are peerIds, so LiveKit participants match the poll's people;
 *   - my mic, camera (at most 540p, simulcast 180p/360p/540p) and screens are
 *     published as they change ('local-tracks' / 'local-screens'): a screen
 *     is named "screen:<stream id>" (an extra camera "cam2:<stream id>") so
 *     the others can match it with meta.streams;
 *   - adaptiveStream + dynacast: each remote video is also attached to a
 *     small hidden <video> sized like its tile on the stage (or hidden when
 *     it is not on the stage: more than C.livekit.maxTiles cameras), so the
 *     server sends each person only the quality they draw, and nothing for
 *     pictures nobody sees;
 *   - reactions, sound effects, captions, chat and instant scene changes go
 *     over data messages; the HTTP poll keeps presence, billing and the
 *     chat's history (meet-core polls slower in large rooms).
 * If LiveKit cannot be reached, the stage says so ("We couldn't connect the
 * video") with a Try again button; chat and the people list keep working
 * through the poll. A webinar's audience may not publish (its token says
 * so): its mic and camera stay off, and when the host brings someone on
 * stage the server changes their permission and the page publishes then.
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    let LK = window.LivekitClient || null; // loaded by meet-engine when the room moves to LiveKit
    const MAX_DATA = 15000; // bytes: bigger messages (a large scene) reach the others through the poll instead

    const R = { peers: new Map(), ice: null, engine: 'livekit', state: 'idle', room: null, active: false };
    Meet.engines = Meet.engines || {};
    Meet.engines.livekit = R;

    // ------------------------------------------------------------------
    // The connection's state, on the stage
    // ------------------------------------------------------------------

    let stateEl = null;
    function setState(state, message) {
        R.state = state;
        Meet.emit('lk-state', state, message || '');
        const box = document.getElementById('mtStageBox');
        if (!box) return;
        if (!stateEl) {
            stateEl = document.createElement('div');
            stateEl.className = 'mt-lk-state';
            stateEl.setAttribute('role', 'status');
            box.appendChild(stateEl);
        }
        if (state === 'connected' || state === 'idle' || state === 'closed') {
            stateEl.hidden = true;
            return;
        }
        stateEl.hidden = false;
        stateEl.classList.toggle('mt-lk-failed', state === 'failed');
        if (state === 'failed') {
            stateEl.innerHTML = '<div class="mt-lk-card"><i class="bx bx-error-circle"></i><strong>We couldn’t connect the video</strong>'
                + '<span>' + Meet.esc(message || 'The connection did not open.') + '</span>'
                + '<span class="mt-lk-hint">Chat and the people list still work. Check your internet, then try again.</span>'
                + '<button type="button" class="btn btn-primary btn-sm" data-lk-retry="1"><i class="bx bx-revision me-1"></i>Try again</button></div>';
        } else {
            stateEl.innerHTML = '<div class="mt-lk-pill"><i class="bx bx-loader-alt bx-spin"></i> ' + (state === 'reconnecting' ? 'Reconnecting the video…' : 'Connecting the video…') + '</div>';
        }
    }
    document.addEventListener('click', (e) => {
        if (R.active && e.target.closest && e.target.closest('[data-lk-retry]')) {
            retries = 0;
            start();
        }
    });

    // ------------------------------------------------------------------
    // Sizers: hidden <video>s, one per remote picture, as big as its tile
    // (LiveKit's adaptive stream picks the quality from them)
    // ------------------------------------------------------------------

    let sizerBox = null;
    function sizer() {
        if (!sizerBox) {
            sizerBox = document.createElement('div');
            sizerBox.id = 'mtLkSizers';
            sizerBox.setAttribute('aria-hidden', 'true');
            sizerBox.style.cssText = 'position:fixed;left:0;top:0;width:2px;height:2px;overflow:hidden;opacity:0.01;pointer-events:none;z-index:-1;';
            (document.body || document.documentElement).appendChild(sizerBox);
        }
        const v = document.createElement('video');
        v.muted = true;
        v.setAttribute('muted', '');
        v.playsInline = true;
        v.setAttribute('playsinline', '');
        v.autoplay = true;
        v.style.cssText = 'position:absolute;left:0;top:0;width:320px;height:180px;';
        sizerBox.appendChild(v);
        return v;
    }
    function sizeAll() {
        const S = Meet.stage;
        if (!S || !S.canvas || !R.peers.size) return;
        const cssW = S.canvas.clientWidth || S.W;
        const recording = Meet.recorder && (Meet.recorder.state === 'recording' || Meet.recorder.state === 'paused');
        const scale = recording ? 1 : cssW / S.W; // the recording draws at canvas size
        const boxes = new Map(S.hitboxes.map((h) => [h.key, h.rect]));
        R.peers.forEach((p) => {
            p.videos.forEach((v) => {
                const rect = boxes.get(v.key);
                if (!rect) {
                    v.el.style.display = 'none'; // off the stage: paused by the server
                    return;
                }
                const maxW = v.kind === 'cam' ? 960 : 1920, maxH = v.kind === 'cam' ? 540 : 1080;
                v.el.style.display = 'block';
                v.el.style.width = Math.max(32, Math.min(maxW, Math.round(rect[2] * scale))) + 'px';
                v.el.style.height = Math.max(18, Math.min(maxH, Math.round(rect[3] * scale))) + 'px';
            });
        });
    }
    setInterval(sizeAll, 700);

    // ------------------------------------------------------------------
    // One person in the LiveKit room
    // ------------------------------------------------------------------

    /** What a publication is, from its source and name: {slot: cam|voice|screen|screenAudio, sid (stream id)}. */
    function slotOf(pub) {
        const name = String(pub.trackName || '');
        const src = pub.source;
        const T = LK.Track.Source;
        if (name.indexOf('screen-audio:') === 0) return { slot: 'screenAudio', sid: name.slice(13), kind: 'screen' };
        if (name.indexOf('screen:') === 0) return { slot: 'screen', sid: name.slice(7), kind: 'screen' };
        if (name.indexOf('cam2:') === 0) return { slot: 'screen', sid: name.slice(5), kind: 'cam2' };
        if (src === T.Microphone) return { slot: 'voice' };
        if (src === T.Camera) return { slot: 'cam' };
        if (src === T.ScreenShare) return { slot: 'screen', sid: pub.trackSid, kind: 'screen' };
        if (src === T.ScreenShareAudio) return { slot: 'screenAudio', sid: pub.trackSid, kind: 'screen' };
        return null;
    }

    class LkPeer {
        constructor(id) {
            this.id = id;
            this.camStream = new MediaStream(); // their voice + camera, like the mesh's camera stream
            this.voice = null;                  // RemoteAudioTrack
            this.video = null;                  // RemoteVideoTrack (camera)
            this.screens = new Map();           // sid -> {kind, stream, video, audio, audioEl}
            this.videos = new Map();            // trackSid -> {el, key, kind, track}
            this.audio = null;                  // <audio> playing their voice
            this.state = 'connected';
        }
        attachVideo(track, key, kind) {
            const el = sizer();
            try {
                track.attach(el);
            } catch (e) { /* drawn anyway: the stage plays the track itself */ }
            this.videos.set(track.sid, { el, key, kind, track });
        }
        detachVideo(track) {
            const v = this.videos.get(track.sid);
            if (!v) return;
            try {
                track.detach(v.el);
            } catch (e) { /* gone */ }
            v.el.remove();
            this.videos.delete(track.sid);
        }
        setTrack(track, pub, on) {
            const what = slotOf(pub);
            if (!what) return;
            const mst = track ? track.mediaStreamTrack : null;
            if (what.slot === 'voice') {
                for (const t of this.camStream.getAudioTracks()) this.camStream.removeTrack(t);
                this.voice = on ? track : null;
                if (on && mst) this.camStream.addTrack(mst);
                this.playVoice(on ? mst : null);
            } else if (what.slot === 'cam') {
                for (const t of this.camStream.getVideoTracks()) this.camStream.removeTrack(t);
                if (this.video) this.detachVideo(this.video);
                this.video = on ? track : null;
                if (on && mst) {
                    this.camStream.addTrack(mst);
                    this.attachVideo(track, this.id, 'cam');
                }
            } else {
                let sc = this.screens.get(what.sid);
                if (!sc && on) {
                    sc = { kind: what.kind, stream: new MediaStream(), video: null, audio: null, audioEl: null };
                    this.screens.set(what.sid, sc);
                }
                if (!sc) return;
                if (what.slot === 'screen') {
                    for (const t of sc.stream.getVideoTracks()) sc.stream.removeTrack(t);
                    if (sc.video) this.detachVideo(sc.video);
                    sc.video = on ? track : null;
                    if (on && mst) {
                        sc.stream.addTrack(mst);
                        this.attachVideo(track, 'screen:' + this.id + ':' + what.sid, 'screen');
                    }
                } else {
                    for (const t of sc.stream.getAudioTracks()) sc.stream.removeTrack(t);
                    sc.audio = on ? track : null;
                    const key = 'screen:' + this.id + ':' + what.sid;
                    Meet.levels.unwatch(key);
                    if (sc.audioEl) {
                        Meet.unpool(sc.audioEl);
                        sc.audioEl = null;
                    }
                    if (on && mst) {
                        sc.stream.addTrack(mst);
                        Meet.levels.watch(key, mst); // into the recording and the level meters
                        sc.audioEl = Meet.pool(new Audio());
                        sc.audioEl.srcObject = new MediaStream([mst]);
                        sc.audioEl.play().catch(() => null);
                    }
                }
                if (!sc.video && !sc.audio) this.screens.delete(what.sid);
            }
            Meet.emit('remote-streams', this.id);
        }
        playVoice(mst) {
            if (!this.audio) {
                this.audio = Meet.pool(new Audio()); // in the page: phones play it more reliably
                this.audio.autoplay = true;
                if (Meet.media.prefs.spkId && this.audio.setSinkId) this.audio.setSinkId(Meet.media.prefs.spkId).catch(() => null);
            }
            this.audio.srcObject = mst ? new MediaStream([mst]) : null;
            if (mst) this.audio.play().catch(() => Meet.emit('autoplay-blocked'));
            Meet.levels.watch(this.id, mst); // the speaking ring, the active speaker and the recording's mix
        }
        /** Their camera stream (voice + camera), or null before anything arrives. */
        cam() {
            return this.camStream.getTracks().length ? this.camStream : null;
        }
        /** [{id, stream, kind, label}] of their screens and extra cameras. */
        extras() {
            const p = Meet.people.get(this.id);
            const out = [];
            for (const [sid, sc] of this.screens) {
                if (!sc.video || !sc.stream.getVideoTracks().some((t) => t.readyState === 'live')) continue;
                const info = p && p.meta && p.meta.streams ? p.meta.streams[sid] : null;
                out.push({ id: sid, stream: sc.stream, kind: (info && info.kind) || sc.kind, label: info && info.label });
            }
            return out;
        }
        send(msg) {
            return R.sendTo(this.id, msg);
        }
        close() {
            this.videos.forEach((v) => {
                try {
                    v.track.detach(v.el);
                } catch (e) { /* gone */ }
                v.el.remove();
            });
            this.videos.clear();
            if (this.audio) {
                Meet.unpool(this.audio);
                this.audio = null;
            }
            this.screens.forEach((sc) => sc.audioEl && Meet.unpool(sc.audioEl));
            this.screens.clear();
            for (const key of Array.from(Meet.levels.meters.keys())) {
                if (key === this.id || key.indexOf('screen:' + this.id + ':') === 0) Meet.levels.unwatch(key);
            }
        }
    }
    R.Peer = LkPeer;

    function peerFor(identity) {
        let p = R.peers.get(identity);
        if (!p) {
            p = new LkPeer(identity);
            R.peers.set(identity, p);
            Meet.emit('peer-new', identity);
            Meet.emit('peer-state', identity, 'connected');
        }
        return p;
    }
    function dropPeer(identity) {
        const p = R.peers.get(identity);
        if (!p) return;
        p.close();
        R.peers.delete(identity);
        Meet.emit('peer-gone', identity);
        Meet.emit('remote-streams', identity);
    }

    // ------------------------------------------------------------------
    // Connecting
    // ------------------------------------------------------------------

    let room = null, starting = false, closed = false, retries = 0, retryTimer = null;

    function roomOptions() {
        const P = LK.VideoPresets, SP = LK.ScreenSharePresets;
        return {
            // the host's tab keeps drawing (and recording) in the background
            adaptiveStream: { pauseVideoInBackground: !C.isOwner },
            dynacast: true,
            disconnectOnPageLeave: true,
            stopLocalTrackOnUnpublish: false, // meet-media owns the tracks (and turns the camera light off)
            publishDefaults: {
                simulcast: true,
                videoEncoding: P.h540.encoding,
                videoSimulcastLayers: [P.h180, P.h360],
                screenShareEncoding: SP.h1080fps15.encoding,
                dtx: true,
                red: true,
            },
            videoCaptureDefaults: { resolution: P.h540.resolution },
        };
    }

    async function start() {
        if (starting || closed || !R.active || Meet.me.status !== 'in') return;
        if (C.livekit && C.livekit.configured === false) {
            setState('failed', 'Big meetings are switched off on Meetly right now.');
            return;
        }
        starting = true;
        clearTimeout(retryTimer);
        setState(retries ? 'reconnecting' : 'connecting');
        try {
            LK = LK || window.LivekitClient || null;
            if (!LK && Meet.engine && Meet.engine.loadLiveKit) LK = await Meet.engine.loadLiveKit().catch(() => null);
            if (!LK) {
                const err = new Error('The video software for big meetings did not load. Check your internet, then try again.');
                err.status = 400; // no automatic retries: the button tries again
                throw err;
            }
            if (closed) return;
            if (room) {
                try {
                    await room.disconnect(false);
                } catch (e) { /* already */ }
                room = null;
            }
            const access = await Meet.api('livekitToken', {});
            if (closed) return;
            R.canPublish = access.canPublish !== false;
            room = R.room = new LK.Room(roomOptions());
            wire(room);
            await room.connect(access.url, access.token, { autoSubscribe: true });
            if (closed) {
                room.disconnect(false).catch(() => null);
                return;
            }
            retries = 0;
            local.mic = null;
            local.cam = null;
            local.screens.clear();
            room.remoteParticipants.forEach((rp) => {
                peerFor(rp.identity);
                rp.trackPublications.forEach((pub) => {
                    if (pub.track && pub.isSubscribed) peerFor(rp.identity).setTrack(pub.track, pub, true);
                });
            });
            setState('connected');
            if (!room.canPlaybackAudio) Meet.emit('autoplay-blocked');
            syncLocal();
        } catch (e) {
            console.warn('Meet: LiveKit did not answer', e);
            if (closed) return;
            if (e && e.status === 409) {
                // the room is back on direct connections: the next poll moves this page too
                setState('idle');
                Meet.pollSoon();
                return;
            }
            const msg = e && e.status ? e.message : 'The connection did not open (' + ((e && e.message) || 'no answer') + ').';
            retries++;
            if (room) room.disconnect(false).catch(() => null);
            room = R.room = null;
            R.peers.forEach((p, id) => dropPeer(id));
            setState('failed', msg);
            // a few tries on our own, then the button
            if (retries < 3 && !(e && e.status && e.status < 500)) retryTimer = setTimeout(() => start(), 2500 * retries);
        } finally {
            starting = false;
        }
    }

    function wire(rm) {
        const E = LK.RoomEvent;
        rm.on(E.ParticipantConnected, (rp) => peerFor(rp.identity));
        rm.on(E.ParticipantDisconnected, (rp) => dropPeer(rp.identity));
        rm.on(E.TrackSubscribed, (track, pub, rp) => peerFor(rp.identity).setTrack(track, pub, true));
        rm.on(E.TrackUnsubscribed, (track, pub, rp) => {
            const p = R.peers.get(rp.identity);
            if (p) p.setTrack(track, pub, false);
        });
        rm.on(E.TrackMuted, (pub, part) => part && part.identity !== Meet.me.peerId && Meet.emit('remote-streams', part.identity));
        rm.on(E.TrackUnmuted, (pub, part) => part && part.identity !== Meet.me.peerId && Meet.emit('remote-streams', part.identity));
        rm.on(E.DataReceived, (payload, rp, kind, topic, enc, identity) => {
            if (topic && topic !== 'meet') return;
            let msg = null;
            try {
                msg = JSON.parse(new TextDecoder().decode(payload));
            } catch (err) {
                return;
            }
            const from = (rp && rp.identity) || identity;
            if (from && from !== Meet.me.peerId) Meet.emit('dc', msg, from);
        });
        rm.on(E.AudioPlaybackStatusChanged, (playing) => !playing && Meet.emit('autoplay-blocked'));
        // a host brought me on stage (or sent me back): publish what I may
        rm.on(E.ParticipantPermissionsChanged, (prev, part) => {
            if (part && part !== rm.localParticipant) return;
            const perm = rm.localParticipant && rm.localParticipant.permissions;
            R.canPublish = !perm || perm.canPublish !== false;
            syncLocal();
        });
        rm.on(E.Reconnecting, () => setState('reconnecting'));
        rm.on(E.Reconnected, () => setState('connected'));
        rm.on(E.Disconnected, (reason) => {
            if (rm !== room || closed) return;
            R.peers.forEach((p, id) => dropPeer(id));
            const D = LK.DisconnectReason || {};
            if (reason === D.ROOM_DELETED || reason === D.PARTICIPANT_REMOVED) {
                setState('closed');
                Meet.pollSoon(); // the poll says why (ended, removed)
                return;
            }
            if (reason === D.DUPLICATE_IDENTITY) {
                setState('failed', 'You joined this meeting in another tab or device, so this one was disconnected.');
                return;
            }
            setState('failed', 'The video connection dropped.');
            retries++;
            if (retries < 4) retryTimer = setTimeout(() => start(), 2000 * retries);
        });
    }

    // ------------------------------------------------------------------
    // Publishing my mic, camera and screens (one change at a time)
    // ------------------------------------------------------------------

    const local = { mic: null, cam: null, screens: new Map() }; // slot -> {mst, pub}
    let queue = Promise.resolve();
    function syncLocal() {
        queue = queue.then(doSync).catch((e) => console.warn('Meet: publishing failed', e));
        return queue;
    }
    async function one(holder, key, mst, opts) {
        const lp = room.localParticipant;
        const cur = holder.get ? holder.get(key) : holder[key];
        const put = (v) => (holder.set ? (v ? holder.set(key, v) : holder.delete(key)) : (holder[key] = v));
        if (cur && cur.mst === mst) return;
        if (cur && mst && cur.pub && cur.pub.track) {
            await cur.pub.track.replaceTrack(mst, { userProvidedTrack: true }); // meet-media keeps owning (and stopping) it
            put({ mst, pub: cur.pub });
            return;
        }
        if (cur && cur.pub && cur.pub.track) await lp.unpublishTrack(cur.pub.track, false);
        put(null);
        if (mst && mst.readyState === 'live') put({ mst, pub: await lp.publishTrack(mst, opts) });
    }
    async function doSync() {
        if (!room || room.state !== 'connected') return;
        const M = Meet.media;
        const T = LK.Track.Source;
        const lp = room.localParticipant;
        // the server unpublished them (permission taken back): forget them, so they publish again when allowed
        const live = new Set(Array.from(lp.trackPublications.values()).map((pub) => pub.trackSid));
        for (const key of ['mic', 'cam']) if (local[key] && local[key].pub && !live.has(local[key].pub.trackSid)) local[key] = null;
        for (const [key, v] of Array.from(local.screens)) if (v && v.pub && !live.has(v.pub.trackSid)) local.screens.delete(key);
        // a webinar's audience: nothing to publish until a host brings them on stage
        const may = R.canPublish !== false && (!Meet.canSpeak || Meet.canSpeak());
        await one(local, 'mic', may ? M.micTrack || null : null, { source: T.Microphone, name: 'mic' });
        await one(local, 'cam', may ? M.camTrack() || null : null, { source: T.Camera, name: 'cam', simulcast: true });
        // screens and extra cameras: video (and a shared tab's sound)
        const want = new Map();
        for (const s of may ? M.screens : []) {
            const v = s.stream.getVideoTracks()[0];
            const a = s.stream.getAudioTracks()[0];
            if (v) want.set((s.kind === 'cam2' ? 'cam2:' : 'screen:') + s.id, { mst: v, opts: { source: s.kind === 'cam2' ? T.Unknown : T.ScreenShare, name: (s.kind === 'cam2' ? 'cam2:' : 'screen:') + s.id, simulcast: s.kind === 'cam2' } });
            if (a) want.set('screen-audio:' + s.id, { mst: a, opts: { source: T.ScreenShareAudio, name: 'screen-audio:' + s.id } });
        }
        for (const key of Array.from(local.screens.keys())) if (!want.has(key)) await one(local.screens, key, null);
        for (const [key, w] of want) await one(local.screens, key, w.mst, w.opts);
    }
    Meet.on('local-tracks', () => room && syncLocal());
    Meet.on('local-screens', () => room && syncLocal());
    Meet.on('can-speak', () => room && syncLocal());

    // ------------------------------------------------------------------
    // The interface the page uses
    // ------------------------------------------------------------------

    const enc = new TextEncoder();
    function publish(msg, to) {
        if (!room || room.state !== 'connected') return 0;
        const bytes = enc.encode(typeof msg === 'string' ? msg : JSON.stringify(msg));
        if (bytes.length > MAX_DATA) return 0;
        const parsed = typeof msg === 'string' ? null : msg;
        // live (not yet final) captions may drop; everything else must arrive
        const reliable = !(parsed && parsed.t === 'cap' && !parsed.final);
        const opts = { reliable, topic: 'meet' };
        if (to) opts.destinationIdentities = [to];
        room.localParticipant.publishData(bytes, opts).catch(() => null);
        return to ? 1 : room.remoteParticipants.size;
    }
    R.broadcast = (msg) => publish(msg, null);
    R.sendTo = (id, msg) => publish(msg, id) > 0;
    R.closeAll = function () {
        closed = true;
        clearTimeout(retryTimer);
        R.peers.forEach((p, id) => dropPeer(id));
        if (room) room.disconnect(false).catch(() => null);
        room = R.room = null;
        setState('closed');
    };
    /** Becomes the room's engine (meet-engine.js): connects once I am in the room, and publishes my mic, camera and screens. */
    R.start = function () {
        R.active = true;
        closed = false;
        retries = 0;
        start();
    };
    /** Direct connections take over: leave LiveKit (its sound and level meters go with each person). */
    R.stop = function () {
        R.active = false;
        closed = true;
        clearTimeout(retryTimer);
        R.peers.forEach((p, id) => dropPeer(id));
        const rm = room;
        room = R.room = null;
        local.mic = null;
        local.cam = null;
        local.screens.clear();
        setState('idle');
        return rm ? rm.disconnect(false).catch(() => null) : Promise.resolve();
    };
    R.setIce = function (ice) {
        R.ice = ice; // LiveKit hands out its own ICE servers
    };

    // in the room (the first poll that says so): connect; out of it: leave
    Meet.on('people', () => {
        if (R.active && Meet.me.status === 'in' && !room && !starting && !closed && R.state !== 'failed') start();
    });
    Meet.on('status', (status) => {
        if (status !== 'in' && status !== 'waiting' && room) R.closeAll();
    });
    Meet.on('speaker-device', (id) => R.peers.forEach((p) => {
        if (p.audio && p.audio.setSinkId) p.audio.setSinkId(id || '').catch(() => null);
    }));
    // tapping "turn on sound" also lets LiveKit play
    Meet.on('autoplay-blocked', () => {
        const unlock = () => {
            if (room) room.startAudio().catch(() => null);
            document.removeEventListener('click', unlock);
        };
        document.addEventListener('click', unlock);
    });

    // before joining: a room running on LiveKit right now that cannot connect says so at once
    if (C.engine === 'livekit' && C.livekit && C.livekit.configured === false) {
        document.addEventListener('DOMContentLoaded', () => {
            const note = document.getElementById('mtPreNote');
            if (note) {
                note.insertAdjacentHTML('beforeend', '<div class="text-warning mt-1"><i class="bx bx-error"></i> Big meetings are switched off on Meetly right now, so the video may not connect. Chat still works.</div>');
            }
        });
    }
})();
