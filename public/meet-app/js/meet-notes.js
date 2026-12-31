/*
 * LemonJuice meeting room: AI notes (Meet.notes).
 *
 * A host turns AI notes on (the Notes tab, a paid plan's feature). While they
 * are on, every page writes down what its own person says with the browser's
 * speech recognition (Chrome, Edge and Safari; the browser's own speech
 * service turns the voice into words) and sends the lines to the server
 * (/notes say: App\Services\Meet\MeetNotes keeps them with the run of the
 * meeting). Only while the microphone is on; anyone can leave themselves out
 * (the Notes badge at the top). Firefox has no speech recognition, so people
 * on it are not written down: they are told so.
 *
 * Hosts see what is written down as it comes (the Notes tab) and can have the
 * owner's AI make the notes so far: a summary, the topics, decisions, things
 * to do and open questions. Long meetings are made in steps (each part, then
 * the whole), one request after another; when the owner's AI is the one on
 * their computer (Settings › AI), this page asks it (meet-localai.js) and
 * sends the answer back. The notes and what was said stay on the meeting's
 * page afterwards (AI notes).
 *
 *   Meet.notes.state     {on, lang, since} from every poll (Meet.room.notes)
 *   Meet.notes.listening is this page writing down its person right now
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    if (!C.api || !C.api.notes) return;
    const cfg = C.aiNotes || {};
    const esc = Meet.esc;
    const $ = (id) => document.getElementById(id);
    const Rec = window.SpeechRecognition || window.webkitSpeechRecognition || null;
    const SPEECH = cfg.speech || { 'en-PH': 'English (Philippines)' };
    const WRITE_IN = cfg.writeIn || { '': 'the language most of the meeting was in' };
    const outKey = 'meetly.notes.out.' + (C.code || '');

    const N = Meet.notes = { state: { on: false, lang: 'en-PH', since: null }, listening: false, supported: !!Rec };
    let leftOut = false;
    try { leftOut = sessionStorage.getItem(outKey) === '1'; } catch (e) { /* private window */ }

    // ------------------------------------------------------------------
    // Writing down what I say
    // ------------------------------------------------------------------

    let rec = null, recLang = '', restartTimer = 0, backoff = 400, blocked = false, toldUnsupported = false;
    let starts = {};
    const queue = [];
    let sending = false, sendTimer = 0;

    function micOn() {
        const M = Meet.media;
        return !!(M && M.micOn && M.micRaw && M.micRaw.readyState === 'live');
    }
    const wanted = () => N.state.on && !leftOut && !blocked && Meet.me.status === 'in' && micOn();

    function listen() {
        clearTimeout(restartTimer);
        const want = wanted();
        if (!want || !Rec) {
            if (want && !Rec && !toldUnsupported) {
                toldUnsupported = true;
                Meet.toast('info', 'This browser can’t write down what you say, so you are not in the meeting’s AI notes. Chrome, Edge and Safari can.', 'AI notes');
            }
            stop();
            return;
        }
        if (rec && recLang === N.state.lang) return;
        stop();
        recLang = N.state.lang;
        const r = rec = new Rec();
        r.lang = recLang;
        r.continuous = true;
        r.interimResults = true;
        r.maxAlternatives = 1;
        starts = {};
        r.onresult = (e) => {
            if (rec !== r) return;
            for (let i = e.resultIndex; i < e.results.length; i++) {
                const res = e.results[i];
                if (!(i in starts)) starts[i] = Meet.now() - 1200;
                if (!res.isFinal) continue;
                const text = String((res[0] && res[0].transcript) || '').replace(/\s+/g, ' ').trim();
                if (text) add(text, starts[i], Meet.now());
                starts[i] = Infinity; // written down; never again
            }
        };
        r.onerror = (e) => {
            if (rec !== r) return;
            if (e.error === 'not-allowed' || e.error === 'service-not-allowed') {
                blocked = true;
                Meet.toast('warning', 'Your browser did not let LemonJuice write down what you say, so you are not in the meeting’s AI notes.', 'AI notes');
            } else if (e.error === 'language-not-supported') {
                blocked = true;
                Meet.toast('warning', 'Your browser can’t write down ' + (SPEECH[recLang] || recLang) + ', so you are not in the meeting’s AI notes.', 'AI notes');
            } else if (e.error === 'network') {
                backoff = Math.min(30000, backoff * 2);
            }
        };
        r.onstart = () => {
            if (rec === r) backoff = 400;
        };
        r.onend = () => {
            if (rec !== r) return;
            rec = null;
            N.listening = false;
            if (wanted()) restartTimer = setTimeout(listen, backoff);
            else paintBadge();
        };
        try {
            // the microphone picked in the meeting, where the browser takes one (else its default microphone)
            r.start(Meet.media && Meet.media.micRaw ? Meet.media.micRaw : undefined);
        } catch (err) {
            try {
                r.start();
            } catch (err2) {
                rec = null;
                restartTimer = setTimeout(listen, 3000);
                return;
            }
        }
        N.listening = true;
        paintBadge();
    }

    function stop() {
        clearTimeout(restartTimer);
        const r = rec;
        rec = null;
        N.listening = false;
        if (r) {
            r.onend = null;
            try { r.stop(); } catch (e) { /* already stopped */ }
        }
    }

    function add(text, start, end) {
        queue.push({ text: text.slice(0, 1000), start: Math.round(Math.min(start, end)), end: Math.round(end) });
        if (queue.length > 300) queue.splice(0, queue.length - 300);
        clearTimeout(sendTimer);
        sendTimer = setTimeout(send, queue.length >= 10 ? 0 : 3000);
    }

    async function send() {
        if (sending || !queue.length) return;
        sending = true;
        const lines = queue.splice(0, 30);
        try {
            const d = await Meet.api('notes', { action: 'say', lines, lang: recLang });
            if (d.notes) take(d.notes);
        } catch (err) {
            // the connection dropped: try these again soon
            if (err.status !== 403 && err.status !== 401) queue.unshift(...lines);
            sendTimer = setTimeout(send, 5000);
        } finally {
            sending = false;
        }
        if (queue.length) sendTimer = setTimeout(send, 500);
    }

    // ------------------------------------------------------------------
    // The room's notes (every poll), the badge at the top
    // ------------------------------------------------------------------

    let told = false;
    /** Everyone is told once when the notes are on (when they come in, or when a host turns them on). */
    function tell() {
        if (!N.state.on) {
            told = false;
            return;
        }
        if (told || Meet.me.status !== 'in') return;
        told = true;
        Meet.toast('info', 'What people say is written down for the meeting’s notes. Press Notes at the top to leave yourself out.', 'AI notes are on');
    }
    function take(st) {
        st = st || { on: false, lang: 'en-PH', since: null };
        const before = N.state;
        N.state = { on: !!st.on, lang: st.lang || 'en-PH', since: st.since || null };
        tell();
        if (before.on !== N.state.on || before.lang !== N.state.lang) {
            listen();
            if (Meet.sideTab && Meet.sideTab() === 'notes') render();
        }
        paintBadge();
        paintTab();
    }
    Meet.on('room', (room) => {
        if (room && 'notes' in room) take(room.notes); // a webinar's feed may not carry them
    });
    Meet.on('local-state', listen);
    Meet.on('status', (status) => {
        if (status !== 'in') return stop();
        tell();
        listen();
    });

    function paintBadge() {
        const b = $('mtNotesBadge');
        if (!b) return;
        b.hidden = !N.state.on;
        const off = leftOut || blocked || !Rec;
        b.classList.toggle('is-out', off);
        b.title = off ? 'AI notes are on, but what you say is not written down' : 'AI notes are on: what people say is written down for the meeting’s notes';
    }
    const badge = $('mtNotesBadge');
    if (badge) {
        badge.onclick = async () => {
            if (Meet.isHost() && cfg.allowed && Meet.openSide) return Meet.openSide('notes');
            const why = !Rec ? 'This browser can’t write down what you say, so you are not in them.'
                : blocked ? 'Your browser did not let LemonJuice write down what you say, so you are not in them.'
                    : leftOut ? 'You left yourself out: what you say is not written down.'
                        : 'While your microphone is on, your browser turns what you say into words (its speech service does this) and sends them for the host’s notes of this meeting.';
            const choice = await Meet.ask({
                title: 'AI notes are on',
                body: 'The host is keeping notes of this meeting with AI.\n\n' + why,
                choices: !Rec || blocked ? [{ value: 'ok', label: 'OK', cls: 'btn-primary' }]
                    : [{ value: leftOut ? 'in' : 'out', label: leftOut ? 'Write down what I say' : 'Leave me out', cls: 'btn-primary' }],
                cancel: !Rec || blocked ? false : 'Close',
            });
            if (choice !== 'in' && choice !== 'out') return;
            leftOut = choice === 'out';
            try { sessionStorage.setItem(outKey, leftOut ? '1' : '0'); } catch (e) { /* private window */ }
            listen();
            paintBadge();
            Meet.toast('success', leftOut ? 'What you say is not written down any more.' : 'What you say is written down again.');
        };
    }

    // ------------------------------------------------------------------
    // The Notes tab (hosts, when the owner's plan has the AI features)
    // ------------------------------------------------------------------

    const pane = $('mtNotes');
    let lines = [], lastId = 0, count = 0, linesTimer = 0, loading = false;
    let made = null, making = false, progress = '', writeIn = '';
    let chosenLang = '';

    function paintTab() {
        const tab = document.querySelector('#mtTabs [data-tab="notes"]');
        const show = Meet.isHost() && !!cfg.allowed;
        if (tab) tab.parentElement.hidden = !show;
        if (!show && Meet.sideTab && Meet.sideTab() === 'notes') Meet.openSide(null);
    }
    Meet.on('role', () => {
        paintTab();
        listen();
    });

    const api = (action, body) => Meet.api('notes', Object.assign({ action }, body || {}));
    const opt = (map, value) => Object.entries(map).map(([v, l]) => '<option value="' + esc(v) + '"' + (v === value ? ' selected' : '') + '>' + esc(l.charAt(0).toUpperCase() + l.slice(1)) + '</option>').join('');
    const clock = (ms) => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    function notesHtml(n) {
        const list = (title, items) => (items && items.length ? '<h6>' + esc(title) + '</h6><ul>' + items.map((x) => '<li>' + esc(x) + '</li>').join('') + '</ul>' : '');
        return '<div class="mt-notes-made">'
            + (n.title ? '<h5>' + esc(n.title) + '</h5>' : '')
            + (n.summary ? '<p>' + esc(n.summary) + '</p>' : '')
            + (n.topics || []).map((t) => '<h6>' + esc(t.title) + '</h6>' + (t.points.length ? '<ul>' + t.points.map((p) => '<li>' + esc(p) + '</li>').join('') + '</ul>' : '')).join('')
            + list('Decisions', n.decisions)
            + list('To do', (n.actions || []).map((a) => a.task + (a.who || a.when ? ' (' + [a.who, a.when].filter(Boolean).join(', ') + ')' : '')))
            + list('Open questions', n.questions)
            + '</div>';
    }

    function notesText(n) {
        const out = [];
        if (n.title) out.push(n.title, '');
        if (n.summary) out.push(n.summary, '');
        for (const t of n.topics || []) out.push(t.title, ...t.points.map((p) => '  - ' + p), '');
        const sec = (title, items) => items && items.length && out.push(title, ...items.map((x) => '  - ' + x), '');
        sec('Decisions', n.decisions);
        sec('To do', (n.actions || []).map((a) => a.task + (a.who || a.when ? ' (' + [a.who, a.when].filter(Boolean).join(', ') + ')' : '')));
        sec('Open questions', n.questions);
        return out.join('\n').trim() + '\n';
    }

    function linesHtml() {
        if (!lines.length) return '<div class="mt-notes-empty">' + (N.state.on ? 'Nothing yet: what people say shows here as it is written down.' : 'Turn on AI notes and what people say shows here.') + '</div>';
        return lines.map((l) => '<div class="mt-notes-line"><span>' + esc(clock(l.at)) + '</span><b>' + esc(l.name) + '</b> ' + esc(l.text) + '</div>').join('');
    }

    function render() {
        if (!pane || !Meet.isHost() || !cfg.allowed) return;
        const st = N.state;
        const lang = chosenLang || st.lang;
        const list = pane.querySelector('.mt-notes-lines');
        const atBottom = !list || list.scrollTop + list.clientHeight >= list.scrollHeight - 8;
        let html = '<div class="mt-notes-status' + (st.on ? ' is-on' : '') + '"><i class="bx bx-notepad"></i><span>' + (st.on ? 'On since ' + esc(clock(st.since || Meet.now())) + ' · ' + count + ' line' + (count === 1 ? '' : 's') + ' written down' : 'AI notes are off') + '</span></div>'
            + '<label class="form-label" for="mtNotesLang">What people speak</label><select class="form-select form-select-sm" id="mtNotesLang" data-notes-lang>' + opt(SPEECH, lang) + '</select>'
            + (st.on
                ? '<button type="button" class="btn btn-outline-light w-100 mt-2" data-notes-act="off"><i class="bx bx-stop-circle"></i>Turn off AI notes</button>'
                : '<button type="button" class="btn btn-primary w-100 mt-2" data-notes-act="on"><i class="bx bx-microphone"></i>Turn on AI notes</button>')
            + '<p class="mt-notes-hint">Each person’s browser writes down what they say while their microphone is on (Chrome, Edge and Safari; the browser’s speech service does it). Everyone sees that the notes are on and can leave themselves out.</p>'
            + '<div class="mt-sec-title">What was said</div><div class="mt-notes-lines" aria-live="off">' + linesHtml() + '</div>'
            + '<div class="mt-sec-title">The notes</div>'
            + '<label class="form-label" for="mtNotesWrite">Write them in</label><select class="form-select form-select-sm" id="mtNotesWrite" data-notes-write>' + opt(WRITE_IN, writeIn) + '</select>'
            + '<button type="button" class="btn btn-primary w-100 mt-2" data-notes-act="make"' + (making || !count ? ' disabled' : '') + '><i class="bx bx-bot"></i>' + (making ? esc(progress || 'Writing the notes…') : made ? 'Make them again with what was said since' : 'Make the notes so far') + '</button>'
            + '<p class="mt-notes-hint">' + (cfg.local ? 'Your AI is the one on your computer (Settings › AI): it must be running on the computer that makes them.' : 'With LemonJuice’s AI: 1 AI credit for every ' + esc(cfg.perCredit || 10) + ' minutes of talk. Making them again only costs the new minutes.') + '</p>'
            + (made ? notesHtml(made) + '<button type="button" class="btn btn-outline-light w-100 mt-2" data-notes-act="copy"><i class="bx bx-copy"></i>Copy the notes</button>' : '')
            + '<p class="mt-notes-hint">After the meeting, the notes and what was said are on the meeting’s page (AI notes), to make again, download or delete.</p>';
        pane.innerHTML = html;
        const after = pane.querySelector('.mt-notes-lines');
        if (after && atBottom) after.scrollTop = after.scrollHeight;
    }

    async function loadLines(full) {
        if (loading || !Meet.isHost() || !cfg.allowed) return;
        loading = true;
        try {
            const d = await api('lines', { after: full ? 0 : lastId });
            if (full) lines = [];
            for (const l of d.lines || []) {
                if (l.id > lastId) lastId = l.id;
                lines.push(l);
            }
            if (lines.length > 400) lines = lines.slice(-400);
            const changed = count !== d.count || (d.lines || []).length;
            count = d.count || 0;
            if (full && !made) {
                const g = await api('get');
                if (g.notes) made = g.notes;
            }
            if (changed || full) render();
        } catch (e) {
            /* tried again in a moment */
        } finally {
            loading = false;
        }
    }

    function watchLines(on) {
        clearInterval(linesTimer);
        linesTimer = 0;
        if (on) {
            loadLines(true);
            linesTimer = setInterval(() => loadLines(false), 5000);
        }
    }
    Meet.on('side', (tab) => {
        watchLines(tab === 'notes');
        if (tab === 'notes') render();
    });

    async function makeNotes() {
        if (making) return;
        making = true;
        progress = 'Reading what was said…';
        render();
        let step = { step: 'start', part: 0 }, answer = null, credits = 0;
        try {
            for (let guard = 0; guard < 80; guard++) {
                const d = await api('make', { step: step.step, part: step.part || 0, writeIn, answer });
                if (d.ask) {
                    if (!window.MeetlyLocalAI) throw new Error('Reload the page to use the AI on your computer.');
                    progress = 'The AI on your computer is writing…';
                    render();
                    answer = await window.MeetlyLocalAI.ask(d.ask);
                    continue;
                }
                answer = null;
                credits += d.credits || 0;
                if (d.notes) {
                    made = d.notes;
                    Meet.toast('success', credits ? 'The notes are ready (' + credits + ' AI credit' + (credits === 1 ? '' : 's') + ').' : 'The notes are ready.', 'AI notes');
                    break;
                }
                if (!d.next) break;
                step = d.next;
                progress = step.step === 'final' ? 'Putting the notes together…' : 'Reading part ' + ((step.part || 0) + 1) + '…';
                render();
            }
        } catch (err) {
            Meet.toast('error', err.message || 'The notes could not be made just now.', 'AI notes');
        } finally {
            making = false;
            progress = '';
            render();
        }
    }

    if (pane) {
        pane.addEventListener('click', async (e) => {
            const act = e.target.closest('[data-notes-act]');
            if (!act) return;
            const what = act.dataset.notesAct;
            if (what === 'on') {
                const ok = await Meet.ask({
                    title: 'Turn on AI notes?',
                    body: 'Everyone’s browser writes down what they say while their microphone is on, for this meeting’s notes. Everyone sees that the notes are on, and anyone can leave themselves out.\n\nThe browser’s speech service (Google’s in Chrome, Microsoft’s in Edge, Apple’s in Safari) turns the voices into words.',
                    ok: 'Turn on',
                });
                if (!ok) return;
                act.disabled = true;
                return api('on', { lang: chosenLang || N.state.lang }).then((d) => {
                    take(d.notes);
                    Meet.pollSoon && Meet.pollSoon();
                }).catch((err) => {
                    act.disabled = false;
                    Meet.toast('error', err.message);
                });
            }
            if (what === 'off') {
                act.disabled = true;
                return api('off').then((d) => {
                    take(d.notes);
                    Meet.pollSoon && Meet.pollSoon();
                }).catch((err) => {
                    act.disabled = false;
                    Meet.toast('error', err.message);
                });
            }
            if (what === 'make') return makeNotes();
            if (what === 'copy' && made) {
                try {
                    await navigator.clipboard.writeText(notesText(made));
                    Meet.toast('success', 'The notes are copied.');
                } catch (err) {
                    Meet.toast('error', 'They could not be copied here. They are on the meeting’s page afterwards.');
                }
            }
        });
        pane.addEventListener('change', (e) => {
            const el = e.target;
            if (el.matches('[data-notes-write]')) {
                writeIn = el.value;
                return;
            }
            if (el.matches('[data-notes-lang]')) {
                chosenLang = el.value;
                if (N.state.on) {
                    api('on', { lang: chosenLang }).then((d) => {
                        take(d.notes);
                        Meet.toast('success', 'Everyone is now written down in ' + (SPEECH[chosenLang] || chosenLang) + '.');
                    }).catch((err) => Meet.toast('error', err.message));
                }
            }
        });
    }

    take(C.room && C.room.notes ? C.room.notes : null);
    paintTab();
})();
