/*
 * Meetly meeting room: polls, quizzes and questions (window.Meet.polls).
 *
 * Hosts run polls from Studio › Polls & quizzes: a question with 2 to 6
 * answers, one or several to pick, a quiz with its right answer(s), a time
 * limit. Launched, everyone else gets a card to answer (a webinar's audience
 * too); the server keeps one answer each (App\Services\Meet\MeetPolls). The
 * host sees the results come in, and chooses: put the poll on the screen
 * (it is drawn on the stage, so it is in the recording and the live video),
 * share the results with everyone, close it, show a quiz's right answer, and
 * show the quizzes' leaderboard.
 *
 * Questions (Q&A): anyone can send the hosts a question from the chat side
 * (while settings.guestsAsk is on); nobody votes on them. The hosts see them
 * in Studio › Questions (Q&A) and pick the one to show on the screen.
 *
 * A Studio scene can place both (sources "Poll" and "Question": SC.register);
 * otherwise the poll sits on the right and the question at the bottom left.
 *
 * The room's stage JSON (meet-stage.js) gains, written by the host's page:
 *
 *   poll: {id, q, o: [answers], m?: 1 several, z?: 1 quiz, st: open|closed, ends?: when the time is up (ms, Meet.now),
 *          n: answers so far, res?: 1 results for everyone + c: [counts], ok?: [right answers] once shown,
 *          scr?: 1 on the stage, at: stage seconds it came on, out?: when it went off,
 *          board?: {rows: [[name, right]], of: quizzes}  the leaderboard instead of a question}
 *   qa:   {id, name, text, at, out?}  the question on the screen
 *
 * A webinar's audience gets the poll in its feed (meet-cast.js: Meet.polls.feed(), meet-watch.js: 'watch-feed').
 */
(function () {
    'use strict';

    const Meet = window.Meet;
    const C = Meet.C;
    const S = Meet.stage;
    const SC = Meet.scenes;
    const O = Meet.onscreen;
    if (!S || !O || !C.api || !C.api.polls) return;
    const esc = Meet.esc;
    const clamp = Meet.clamp;
    const $ = (id) => document.getElementById(id);

    const LETTERS = 'ABCDEF';
    const MAX_OPTIONS = 6;
    const LIMITS = [[0, 'No time limit'], [15, '15 seconds'], [30, '30 seconds'], [45, '45 seconds'], [60, '1 minute'], [90, '1½ minutes'], [120, '2 minutes'], [180, '3 minutes'], [300, '5 minutes'], [600, '10 minutes']];

    const PL = Meet.polls = { list: [], openId: null, live: null, questions: [], waiting: 0 };

    const inRoom = () => Meet.me && Meet.me.status === 'in';
    /** The poll everyone sees: the stage's in a meeting, the feed's for a webinar's audience. */
    function shared() {
        const W = Meet.watch;
        if (W && W.active) return (W.feed && W.feed.poll) || null;
        return S.scene.poll || null;
    }
    /** What the webinar's feed carries (meet-cast.js). */
    PL.feed = () => S.scene.poll || null;

    // ------------------------------------------------------------------
    // My answers: kept in this browser, so the card remembers them after a reload
    // ------------------------------------------------------------------

    const store = 'meet:polls:' + (C.code || '');
    const mine = (function () {
        try {
            return JSON.parse(localStorage.getItem(store) || '{}') || {};
        } catch (e) {
            return {};
        }
    })();
    function remember(id, choices) {
        mine[id] = choices;
        const keys = Object.keys(mine);
        if (keys.length > 200) delete mine[keys[0]];
        try {
            localStorage.setItem(store, JSON.stringify(mine));
        } catch (e) { /* not kept */ }
    }

    const timeLeft = (ends) => Math.max(0, Math.ceil((ends - Meet.now()) / 1000));
    const clock = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');

    // ------------------------------------------------------------------
    // The host: the polls, launching, the results, sharing them
    // ------------------------------------------------------------------

    let loaded = false, loading = null, driving = null, resultsAt = 0, closing = 0, focus = null;
    const blank = () => ({ id: null, question: '', options: ['', ''], multi: false, quiz: false, hosts: !!prefs.hosts, correct: [], seconds: 0 });
    let form = null, showAnswers = false;

    async function call(action, extra) {
        const d = await Meet.api('polls', Object.assign({ action }, extra || {}));
        if (d.polls) {
            PL.list = d.polls;
            PL.openId = d.openId || null;
        }
        if (d.poll) {
            PL.live = d.poll;
            const i = PL.list.findIndex((p) => p.id === d.poll.id);
            if (i >= 0) PL.list[i] = Object.assign({}, PL.list[i], d.poll);
        }
        return d;
    }
    function load() {
        if (loading || !inRoom() || !Meet.isHost()) return loading;
        loading = call('list').then(() => {
            loaded = true;
            if (PL.openId && (!PL.live || PL.live.id !== PL.openId)) PL.live = PL.list.find((p) => p.id === PL.openId) || null;
            renderPanel();
        }).catch((e) => Meet.toast('danger', e.message)).finally(() => {
            loading = null;
        });
        return loading;
    }
    const fail = (e) => Meet.toast('danger', e.message || 'That did not work. Try again.');

    /** Puts poll $p (the host's view of it) into the stage JSON for everyone, with $look: {scr, res}. */
    function share(p, look) {
        if (!p || !Meet.editScene) return;
        look = look || {};
        Meet.editScene((sc) => {
            const prev = sc.poll && sc.poll.id === p.id ? sc.poll : null;
            const t = Math.round(Meet.stageT() * 100) / 100;
            const o = { id: p.id, q: p.question, o: p.options, st: p.status === 'open' ? 'open' : 'closed', n: p.voters || 0 };
            if (p.multi) o.m = 1;
            if (p.quiz) o.z = 1;
            if (p.hostsAnswer) o.h = 1; // the hosts get the card too
            if (p.status === 'open' && p.endsAt) o.ends = p.endsAt;
            const res = look.res !== undefined ? look.res : prev ? !!prev.res : false;
            if (res) {
                o.res = 1;
                o.c = p.counts;
            }
            if (p.revealed && p.correct) o.ok = p.correct;
            const wasOn = prev && prev.scr && !prev.out;
            const scr = look.scr !== undefined ? look.scr : prev ? wasOn : prefs.scr;
            if (scr) {
                o.scr = 1;
                o.at = wasOn ? prev.at : t;
            } else if (wasOn) {
                o.scr = 1; // it leaves the stage the way it came
                o.at = prev.at;
                o.out = t;
            }
            sc.poll = o;
        });
        Meet.emit('poll-changed');
    }
    /** Takes the poll (or the leaderboard) off everyone's screen. */
    function unshare() {
        const cur = S.scene.poll;
        if (!cur) return;
        const t = Math.round(Meet.stageT() * 100) / 100;
        Meet.editScene((sc) => {
            if (sc.poll && sc.poll.scr && !sc.poll.out) sc.poll = Object.assign({}, sc.poll, { out: t, st: 'closed', gone: 1 });
            else sc.poll = null;
        });
        Meet.emit('poll-changed');
        setTimeout(() => {
            if (S.scene.poll && S.scene.poll.gone && Meet.isHost()) {
                Meet.editScene((sc) => (sc.poll = null));
                Meet.emit('poll-changed');
            }
        }, 700);
    }
    const prefs = (function () {
        try {
            return Object.assign({ scr: true }, JSON.parse(localStorage.getItem('meet:pollprefs') || '{}'));
        } catch (e) {
            return { scr: true };
        }
    })();
    function savePrefs() {
        try {
            localStorage.setItem('meet:pollprefs', JSON.stringify(prefs));
        } catch (e) { /* not kept */ }
    }

    async function launch(id) {
        try {
            const d = await call('launch', { id });
            driving = focus = d.poll.id;
            showAnswers = false;
            share(d.poll, { res: false, scr: prefs.scr });
            renderPanel();
            Meet.toast('success', 'The poll is open: everyone can answer now.');
        } catch (e) {
            fail(e);
        }
    }
    async function act(action, id) {
        try {
            const d = await call(action, { id });
            if (action === 'close' || action === 'reveal') {
                if (S.scene.poll && S.scene.poll.id === id) share(d.poll, action === 'reveal' ? { res: true } : {});
                if (action === 'close') PL.openId = null;
            }
            if (action === 'delete') {
                if (S.scene.poll && S.scene.poll.id === id) unshare();
                if (PL.live && PL.live.id === id) PL.live = null;
            }
            renderPanel();
        } catch (e) {
            fail(e);
        }
    }
    async function showBoard() {
        try {
            const d = await call('board');
            if (!d.quizzes) {
                Meet.toast('info', 'Run a quiz first: the leaderboard counts right answers.');
                return;
            }
            const t = Math.round(Meet.stageT() * 100) / 100;
            Meet.editScene((sc) => {
                sc.poll = { id: 'board-' + Date.now().toString(36), board: { rows: d.rows.map((r) => [r.name, r.right]), of: d.quizzes }, st: 'closed', n: 0, scr: 1, at: t };
            });
            Meet.emit('poll-changed');
            renderPanel();
        } catch (e) {
            fail(e);
        }
    }
    async function saveForm(andLaunch) {
        const f = form;
        if (!f) return;
        const options = f.options.map((o) => o.trim());
        const keep = options.map((o, i) => (o ? i : -1)).filter((i) => i >= 0);
        if (!f.question.trim()) return Meet.toast('warning', 'Write the question first.');
        if (keep.length < 2) return Meet.toast('warning', 'Give at least two answers to choose from.');
        if (f.quiz && !f.correct.some((i) => options[i])) return Meet.toast('warning', 'Pick the right answer for the quiz.');
        try {
            const d = await call('save', { poll: { id: f.id, question: f.question, options, multi: f.multi, quiz: f.quiz, hosts: f.hosts, correct: f.correct, seconds: f.seconds } });
            if (!f.id) {
                prefs.hosts = !!f.hosts; // the next new poll starts the same way
                savePrefs();
            }
            form = null;
            if (andLaunch) await launch(d.poll.id);
            else renderPanel();
        } catch (e) {
            fail(e);
        }
    }

    // the results while a poll is open: every 2 seconds; everyone's screen follows when the host shares them
    setInterval(() => {
        if (!inRoom() || !Meet.isHost() || !loaded) return;
        const open = PL.openId;
        const cur = S.scene.poll;
        // the time ran out: the host who launched it closes it
        if (open && PL.live && PL.live.id === open && PL.live.endsAt && Meet.now() > PL.live.endsAt + 1200 && driving === open && Date.now() - closing > 5000) {
            closing = Date.now();
            act('close', open);
            return;
        }
        const want = open || (PL.live && cur && cur.id === PL.live.id && PL.live.status === 'open' ? PL.live.id : null);
        if (!want || performance.now() - resultsAt < 2000) {
            tickPanel();
            return;
        }
        resultsAt = performance.now();
        Meet.api('polls', { action: 'results', id: want }).then((d) => {
            const before = PL.live ? JSON.stringify([PL.live.counts, PL.live.voters, PL.live.status]) : '';
            PL.live = d.poll;
            if (d.poll.status !== 'open' && PL.openId === d.poll.id) PL.openId = null;
            const i = PL.list.findIndex((p) => p.id === d.poll.id);
            if (i >= 0) PL.list[i] = Object.assign({}, PL.list[i], d.poll);
            const changed = before !== JSON.stringify([d.poll.counts, d.poll.voters, d.poll.status]);
            const sc = S.scene.poll;
            if (changed && sc && sc.id === d.poll.id && (driving === d.poll.id || !driving) && (sc.scr || sc.res || d.poll.status !== 'open')) share(d.poll);
            if (changed || showAnswers) renderPanel();
        }).catch(() => null);
    }, 500);

    // ------------------------------------------------------------------
    // The host's panel: Studio › Polls & quizzes
    // ------------------------------------------------------------------

    PL.panel = function () {
        if (!loaded) setTimeout(load, 0);
        return '<div id="mtPolls" class="mt-pl">' + panelBody() + '</div>';
    };
    function panelBox() {
        return $('mtPolls');
    }
    let panelStale = false;
    function renderPanel() {
        const box = panelBox();
        if (!box) return;
        const a = document.activeElement;
        if (a && box.contains(a) && /INPUT|TEXTAREA|SELECT/.test(a.tagName) && a.type !== 'checkbox' && a.type !== 'radio') {
            panelStale = true;
            return;
        }
        panelStale = false;
        box.innerHTML = panelBody();
    }
    function tickPanel() {
        const el = document.querySelector('#mtPolls [data-pl-time]');
        if (!el || !PL.live) return;
        el.textContent = timeText(PL.live);
    }
    function timeText(p) {
        if (p.status === 'open' && p.endsAt) {
            const s = timeLeft(p.endsAt);
            return s > 0 ? clock(s) + ' left' : 'Time is up';
        }
        return p.status === 'open' ? 'Open' : p.status === 'closed' ? 'Closed' : '';
    }
    function bars(p, withRight) {
        const total = p.voters || 0;
        return p.options.map((o, i) => {
            const n = (p.counts || [])[i] || 0, pc = total ? Math.round(n / total * 100) : 0;
            const right = withRight && p.quiz && (p.correct || []).includes(i);
            return '<div class="mt-pl-bar' + (right ? ' is-right' : '') + '"><i style="width:' + pc + '%"></i><span class="mt-pl-l">' + LETTERS[i] + '</span><em>' + esc(o) + '</em><b>' + n + ' · ' + pc + '%</b></div>';
        }).join('');
    }
    function panelBody() {
        if (!loaded) return '<div class="small text-secondary">Loading the polls…</div>';
        let h = '';
        const live = PL.live && (PL.live.status === 'open' || PL.live.id === focus || (S.scene.poll && S.scene.poll.id === PL.live.id)) ? PL.live : null;
        const sc = S.scene.poll;
        if (live) {
            const on = !!(sc && sc.id === live.id);
            const scr = on && sc.scr && !sc.out, res = on && !!sc.res;
            h += '<div class="mt-pl-live' + (live.status === 'open' ? ' is-open' : '') + '">'
                + '<div class="mt-pl-head"><span class="mt-pl-kind">' + (live.quiz ? 'Quiz' : 'Poll') + '</span><span class="mt-pl-time" data-pl-time>' + esc(timeText(live)) + '</span></div>'
                + '<p class="mt-pl-q">' + esc(live.question) + '</p>' + bars(live, true)
                + '<div class="mt-pl-meta">' + live.voters + ' ' + (live.voters === 1 ? 'answer' : 'answers') + (live.answers && showAnswers ? '' : ' · <button type="button" class="mt-linkbtn" data-pl="who" data-id="' + live.id + '">Who answered what</button>') + '</div>'
                + (live.answers && showAnswers ? '<div class="mt-pl-who">' + (live.answers.length ? live.answers.map((a) => '<div><b>' + esc(a.name) + '</b> ' + esc(a.choices.map((n) => LETTERS[n]).join(', ')) + (live.quiz ? (a.correct ? ' <i class="bx bx-check text-success"></i>' : ' <i class="bx bx-x text-danger"></i>') : '') + '</div>').join('') : '<div class="text-secondary">Nobody yet.</div>') + '</div>' : '')
                + '<label class="form-check form-switch mt-pl-sw"><input class="form-check-input" type="checkbox" data-pl="scr" data-id="' + live.id + '"' + (scr ? ' checked' : '') + '><span class="form-check-label">On the screen (in the recording and live video)</span></label>'
                + '<label class="form-check form-switch mt-pl-sw"><input class="form-check-input" type="checkbox" data-pl="res" data-id="' + live.id + '"' + (res ? ' checked' : '') + '><span class="form-check-label">Show the results to everyone</span></label>'
                + '<div class="mt-pl-acts">'
                + (live.status === 'open' ? '<button type="button" class="btn btn-sm btn-outline-light" data-pl="close" data-id="' + live.id + '"><i class="bx bx-stop-circle"></i>Close poll</button>' : '')
                + (live.quiz && !live.revealed ? '<button type="button" class="btn btn-sm btn-success" data-pl="reveal" data-id="' + live.id + '"><i class="bx bx-check-circle"></i>Show the right answer</button>' : '')
                + (on ? '<button type="button" class="btn btn-sm btn-outline-light" data-pl="off"><i class="bx bx-hide"></i>Take it off</button>' : '')
                + (!on && live.status !== 'open' ? '<button type="button" class="btn btn-sm btn-link" data-pl="done">Done</button>' : '')
                + '</div></div>';
        } else if (sc && sc.board) {
            h += '<div class="mt-pl-live"><div class="mt-pl-head"><span class="mt-pl-kind">Leaderboard</span></div><div class="mt-pl-acts"><button type="button" class="btn btn-sm btn-outline-light" data-pl="off"><i class="bx bx-hide"></i>Take it off</button></div></div>';
        }
        if (form) h += formHtml();
        else h += '<div class="mt-pl-top"><button type="button" class="btn btn-sm btn-primary" data-pl="new"><i class="bx bx-plus"></i>New poll</button>'
            + (PL.list.some((p) => p.quiz && p.status !== 'draft') ? '<button type="button" class="btn btn-sm btn-outline-light" data-pl="board"><i class="bx bx-trophy"></i>Leaderboard</button>' : '') + '</div>';
        const drafts = PL.list.filter((p) => p.status === 'draft'), ran = PL.list.filter((p) => p.status !== 'draft' && !(live && p.id === live.id));
        if (drafts.length) {
            h += '<div class="mt-pl-sub">Ready to launch</div>' + drafts.map((p) => row(p, '<button type="button" class="btn btn-sm btn-primary" data-pl="launch" data-id="' + p.id + '"><i class="bx bx-play"></i>Launch</button>'
                + '<button type="button" class="mt-icon-btn" data-pl="edit" data-id="' + p.id + '" title="Edit" aria-label="Edit"><i class="bx bx-pencil"></i></button>'
                + '<button type="button" class="mt-icon-btn" data-pl="delete" data-id="' + p.id + '" title="Delete" aria-label="Delete"><i class="bx bx-trash"></i></button>')).join('');
        } else if (!form && !live) {
            h += '<p class="small text-secondary mt-2 mb-0">Ask everyone a question and see the answers come in. Polls you prepare on the meeting’s page show here too.</p>';
        }
        if (ran.length) {
            h += '<div class="mt-pl-sub">Earlier</div>' + ran.slice(0, 12).map((p) => row(p, '<button type="button" class="btn btn-sm btn-outline-light" data-pl="results" data-id="' + p.id + '" title="Look at the results again">Results</button>'
                + '<button type="button" class="mt-icon-btn" data-pl="launch" data-id="' + p.id + '" title="Ask it again" aria-label="Ask it again"><i class="bx bx-revision"></i></button>'
                + '<button type="button" class="mt-icon-btn" data-pl="delete" data-id="' + p.id + '" title="Delete" aria-label="Delete"><i class="bx bx-trash"></i></button>', true)).join('');
        }
        return h;
    }
    function row(p, buttons, ran) {
        return '<div class="mt-pl-row"><div class="mt-pl-rowtext"><b>' + esc(p.question) + '</b><small>' + (p.quiz ? 'Quiz' : 'Poll') + ' · ' + p.options.length + ' answers' + (ran ? ' · ' + p.voters + ' answered' : '') + (p.seconds ? ' · ' + (LIMITS.find(([s]) => s === p.seconds) || [0, p.seconds + ' s'])[1] : '') + '</small></div><div class="mt-pl-rowacts">' + buttons + '</div></div>';
    }
    function formHtml() {
        const f = form;
        return '<div class="mt-pl-form">'
            + '<label class="form-label small" for="mtPlQ">Question</label><input class="form-control form-control-sm" id="mtPlQ" data-pl-f="question" maxlength="300" placeholder="e.g. Which topic should we cover next?" value="' + esc(f.question) + '">'
            + '<div class="form-label small mt-2">Answers' + (f.quiz ? ' <span class="mt-hint">· tick the right one' + (f.multi ? 's' : '') + '</span>' : '') + '</div>'
            + f.options.map((o, i) => '<div class="mt-pl-opt">' + (f.quiz ? '<input type="' + (f.multi ? 'checkbox' : 'radio') + '" class="form-check-input" name="mtPlRight" data-pl-f="right" data-i="' + i + '"' + (f.correct.includes(i) ? ' checked' : '') + ' title="The right answer" aria-label="Answer ' + LETTERS[i] + ' is right">' : '<span class="mt-pl-l">' + LETTERS[i] + '</span>')
                + '<input class="form-control form-control-sm" data-pl-f="option" data-i="' + i + '" maxlength="120" placeholder="Answer ' + LETTERS[i] + '" value="' + esc(o) + '">'
                + (f.options.length > 2 ? '<button type="button" class="mt-icon-btn" data-pl="rm-opt" data-i="' + i + '" title="Remove" aria-label="Remove answer ' + LETTERS[i] + '"><i class="bx bx-x"></i></button>' : '') + '</div>').join('')
            + (f.options.length < MAX_OPTIONS ? '<button type="button" class="mt-linkbtn mt-pl-add" data-pl="add-opt"><i class="bx bx-plus"></i> Add an answer</button>' : '')
            + '<label class="form-check mt-2"><input class="form-check-input" type="checkbox" data-pl-f="multi"' + (f.multi ? ' checked' : '') + '><span class="form-check-label">People can pick more than one</span></label>'
            + '<label class="form-check"><input class="form-check-input" type="checkbox" data-pl-f="quiz"' + (f.quiz ? ' checked' : '') + '><span class="form-check-label">It’s a quiz (has a right answer)</span></label>'
            + '<label class="form-check"><input class="form-check-input" type="checkbox" data-pl-f="hosts"' + (f.hosts ? ' checked' : '') + '><span class="form-check-label">Hosts can answer too <span class="mt-hint">· you and your co-hosts, once each</span></span></label>'
            + '<label class="form-label small mt-2" for="mtPlTime">Time to answer</label><select class="form-select form-select-sm" id="mtPlTime" data-pl-f="seconds">' + LIMITS.map(([s, l]) => '<option value="' + s + '"' + (s === f.seconds ? ' selected' : '') + '>' + l + '</option>').join('') + '</select>'
            + '<div class="mt-pl-acts mt-2"><button type="button" class="btn btn-sm btn-primary" data-pl="save-launch"><i class="bx bx-play"></i>Save and launch</button><button type="button" class="btn btn-sm btn-outline-light" data-pl="save">Save for later</button><button type="button" class="btn btn-sm btn-link" data-pl="cancel">Cancel</button></div>'
            + '</div>';
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-pl]');
        if (!b || !b.closest('#mtPolls') || b.matches('input')) return;
        const id = Number(b.dataset.id) || null;
        switch (b.dataset.pl) {
            case 'new':
                form = blank();
                renderPanel();
                setTimeout(() => $('mtPlQ') && $('mtPlQ').focus(), 0);
                break;
            case 'edit': {
                const p = PL.list.find((x) => x.id === id);
                if (!p) return;
                form = { id: p.id, question: p.question, options: p.options.slice(), multi: p.multi, quiz: p.quiz, hosts: !!p.hostsAnswer, correct: (p.correct || []).slice(), seconds: p.seconds || 0 };
                renderPanel();
                break;
            }
            case 'cancel':
                form = null;
                renderPanel();
                break;
            case 'add-opt':
                if (form && form.options.length < MAX_OPTIONS) form.options.push('');
                renderPanel();
                break;
            case 'rm-opt': {
                const i = Number(b.dataset.i);
                if (!form || form.options.length <= 2) return;
                form.options.splice(i, 1);
                form.correct = form.correct.filter((n) => n !== i).map((n) => (n > i ? n - 1 : n));
                renderPanel();
                break;
            }
            case 'save':
                saveForm(false);
                break;
            case 'save-launch':
                saveForm(true);
                break;
            case 'launch':
                launch(id);
                break;
            case 'close':
            case 'reveal':
                act(b.dataset.pl, id);
                break;
            case 'delete':
                Meet.ask ? Meet.ask({ title: 'Delete this poll?', body: 'Its answers go too.', ok: 'Delete' }).then((ok) => ok && act('delete', id)) : act('delete', id);
                break;
            case 'results':
                call('results', { id }).then((d) => {
                    PL.live = d.poll;
                    focus = d.poll.id;
                    showAnswers = true;
                    renderPanel();
                }).catch(fail);
                break;
            case 'done':
                focus = null;
                showAnswers = false;
                renderPanel();
                break;
            case 'who':
                showAnswers = true;
                call('results', { id }).then(renderPanel).catch(fail);
                break;
            case 'board':
                showBoard();
                break;
            case 'off':
                unshare();
                setTimeout(renderPanel, 50);
                break;
        }
    });
    document.addEventListener('change', (e) => {
        const t = e.target;
        if (!t.closest || !t.closest('#mtPolls')) return;
        if (t.dataset.pl === 'scr' || t.dataset.pl === 'res') {
            const p = PL.live;
            if (!p) return;
            if (t.dataset.pl === 'scr') {
                prefs.scr = t.checked;
                savePrefs();
            }
            driving = p.id;
            share(p, { [t.dataset.pl]: t.checked });
            renderPanel();
            return;
        }
        if (!form || !t.dataset.plF) return;
        const k = t.dataset.plF;
        if (k === 'multi' || k === 'quiz') {
            form[k] = t.checked;
            if (k === 'multi' && !t.checked) form.correct = form.correct.slice(0, 1);
            renderPanel();
        } else if (k === 'hosts') {
            form.hosts = t.checked;
        } else if (k === 'right') {
            const i = Number(t.dataset.i);
            if (!form.multi) form.correct = t.checked ? [i] : [];
            else form.correct = t.checked ? Array.from(new Set(form.correct.concat(i))) : form.correct.filter((n) => n !== i);
        } else if (k === 'seconds') {
            form.seconds = Number(t.value) || 0;
        }
    });
    document.addEventListener('input', (e) => {
        const t = e.target;
        if (!form || !t.dataset || !t.dataset.plF || !t.closest('#mtPolls')) return;
        if (t.dataset.plF === 'question') form.question = t.value;
        if (t.dataset.plF === 'option') form.options[Number(t.dataset.i)] = t.value;
    });
    document.addEventListener('focusout', (e) => {
        if ((panelStale && e.target.closest && e.target.closest('#mtPolls')) || (qaStale && e.target.closest && e.target.closest('#mtQa'))) {
            setTimeout(() => {
                if (panelStale) renderPanel();
                if (qaStale) renderQa();
            }, 0);
        }
    });

    // ------------------------------------------------------------------
    // Everyone else: the card to answer, then the results and the right answer
    // ------------------------------------------------------------------

    let card = null, picked = [], cardKey = '', closedFor = '', small = false, sending = false;
    function cardEl() {
        if (card) return card;
        card = document.createElement('div');
        card.className = 'mt-pollcard';
        card.id = 'mtPollCard';
        card.setAttribute('role', 'region');
        card.setAttribute('aria-label', 'Poll');
        card.hidden = true;
        document.body.appendChild(card);
        card.addEventListener('click', onCard);
        return card;
    }
    function renderCard(force) {
        const p = shared();
        const el = cardEl();
        // the hosts see it only for a poll they answer too (never the leaderboard: theirs is the Studio panel)
        if (!p || !inRoom() || (Meet.isHost() && (!p.h || p.board)) || p.gone) {
            el.hidden = true;
            if (!p) picked = [];
            return;
        }
        const answered = mine[p.id];
        const key = [p.id, p.st, p.res ? 1 : 0, (p.c || []).join(','), (p.ok || []).join(','), answered ? 1 : 0, small ? 1 : 0, p.n].join('|');
        if (closedFor && closedFor === p.id + '|' + p.st + '|' + (p.ok ? 1 : 0) + '|' + (p.res ? 1 : 0)) {
            el.hidden = true;
            return;
        }
        if (key !== cardKey || force) {
            cardKey = key;
            el.innerHTML = cardHtml(p, answered);
        }
        el.hidden = false;
        const time = el.querySelector('[data-pc-time]');
        if (time) time.textContent = p.st === 'open' && p.ends ? (timeLeft(p.ends) > 0 ? clock(timeLeft(p.ends)) : 'Time is up') : p.st === 'open' ? '' : 'Closed';
    }
    function cardHtml(p, answered) {
        const head = (label, icon) => '<div class="mt-pc-head"><span class="mt-pc-kind"><i class="bx ' + icon + '"></i>' + label + '</span><span class="mt-pc-time" data-pc-time></span>'
            + '<button type="button" class="mt-icon-btn" data-pc="small" title="' + (small ? 'Open' : 'Make smaller') + '" aria-label="' + (small ? 'Open the poll' : 'Make the poll smaller') + '"><i class="bx ' + (small ? 'bx-chevron-up' : 'bx-chevron-down') + '"></i></button>'
            + '<button type="button" class="mt-icon-btn" data-pc="close" title="Close" aria-label="Close"><i class="bx bx-x"></i></button></div>';
        if (p.board) {
            const rows = (p.board.rows || []);
            const mineRight = Object.keys(mine).length ? myScore() : null;
            return head('Leaderboard', 'bx-trophy') + (small ? '' : '<div class="mt-pc-body"><ol class="mt-pc-board">' + (rows.length ? rows.map((r, i) => '<li><span>' + (i + 1) + '</span><b>' + esc(r[0]) + '</b><em>' + r[1] + ' / ' + p.board.of + '</em></li>').join('') : '<li class="text-secondary">No answers yet.</li>') + '</ol>'
                + (mineRight !== null ? '<p class="mt-pc-note">You got ' + mineRight + ' right.</p>' : '') + '</div>');
        }
        const label = p.z ? 'Quiz' : 'Poll', icon = p.z ? 'bx-brain' : 'bx-bar-chart-alt-2';
        if (small) return head(label + (p.st === 'open' && !answered ? ' · answer now' : ''), icon);
        let body = '<p class="mt-pc-q">' + esc(p.q) + '</p>';
        const open = p.st === 'open';
        if (open && !answered) {
            body += (p.m ? '<p class="mt-pc-note">Pick all that apply.</p>' : '')
                + '<div class="mt-pc-opts">' + p.o.map((o, i) => '<button type="button" class="mt-pc-opt' + (picked.includes(i) ? ' is-picked' : '') + '" data-pc-opt="' + i + '" aria-pressed="' + picked.includes(i) + '"><span class="mt-pc-l">' + LETTERS[i] + '</span><em>' + esc(o) + '</em>' + (p.m ? '<i class="bx ' + (picked.includes(i) ? 'bxs-check-square' : 'bx-square') + '"></i>' : '') + '</button>').join('') + '</div>'
                + '<button type="button" class="btn btn-primary btn-sm w-100 mt-2" data-pc="send"' + (picked.length && !sending ? '' : ' disabled') + '><i class="bx bx-send"></i>Send my answer</button>';
        } else {
            const total = p.n || 0;
            body += '<div class="mt-pc-opts">' + p.o.map((o, i) => {
                const n = p.res && p.c ? p.c[i] || 0 : null, pc = n !== null && total ? Math.round(n / total * 100) : 0;
                const right = p.ok && p.ok.includes(i), me = answered && answered.includes(i);
                return '<div class="mt-pc-res' + (right ? ' is-right' : '') + (me ? ' is-mine' : '') + '">' + (n !== null ? '<i style="width:' + pc + '%"></i>' : '') + '<span class="mt-pc-l">' + LETTERS[i] + '</span><em>' + esc(o) + '</em>'
                    + (me ? '<small>your answer</small>' : '') + (right ? '<i class="bx bx-check"></i>' : '') + (n !== null ? '<b>' + pc + '%</b>' : '') + '</div>';
            }).join('') + '</div>';
            let note = '';
            if (p.ok && answered && answered.length) note = sameSet(answered, p.ok) ? '🎉 You got it right!' : 'Not this time. The right answer is ' + p.ok.map((i) => LETTERS[i]).join(', ') + '.';
            else if (p.ok) note = 'The right answer is ' + p.ok.map((i) => LETTERS[i]).join(', ') + '.';
            else if (answered && open) note = 'Thanks! Your answer is in.' + (p.res || Meet.isHost() ? '' : ' The host can share the results.');
            else if (answered) note = 'Thanks for answering.' + (p.res ? ' ' + total + ' ' + (total === 1 ? 'answer' : 'answers') + '.' : '');
            else note = 'This poll has closed.';
            body += '<p class="mt-pc-note">' + esc(note) + '</p>';
        }
        return head(label, icon) + '<div class="mt-pc-body">' + body + '</div>';
    }
    const sameSet = (a, b) => a.length === b.length && a.every((x) => b.includes(x));
    /** My right answers over the quizzes whose answer I have seen (this browser). */
    function myScore() {
        let n = 0;
        for (const id of Object.keys(seenRight)) if (mine[id] && sameSet(mine[id], seenRight[id])) n++;
        return n;
    }
    const seenRight = {};
    async function onCard(e) {
        const b = e.target.closest('[data-pc], [data-pc-opt]');
        if (!b) return;
        const p = shared();
        if (b.dataset.pcOpt !== undefined && p) {
            const i = Number(b.dataset.pcOpt);
            if (p.m) picked = picked.includes(i) ? picked.filter((x) => x !== i) : picked.concat(i);
            else picked = [i];
            renderCard(true);
            return;
        }
        if (b.dataset.pc === 'close' && p) {
            closedFor = p.id + '|' + p.st + '|' + (p.ok ? 1 : 0) + '|' + (p.res ? 1 : 0);
            card.hidden = true;
        } else if (b.dataset.pc === 'small') {
            small = !small;
            renderCard(true);
        } else if (b.dataset.pc === 'send' && p && picked.length && !sending) {
            sending = true;
            renderCard(true);
            try {
                await Meet.api('vote', { pollId: p.id, choices: picked.slice().sort() });
                remember(p.id, picked.slice().sort());
            } catch (err) {
                if (err.status === 409 && /already/.test(err.message)) remember(p.id, picked.slice().sort());
                Meet.toast(err.status === 409 ? 'info' : 'danger', err.message);
            } finally {
                sending = false;
                picked = [];
                renderCard(true);
            }
        }
    }
    let lastId = null;
    function onShared() {
        const p = shared();
        if (p && p.id !== lastId) {
            lastId = p.id;
            picked = [];
            small = false;
            closedFor = '';
        }
        if (p && p.ok && !p.board) seenRight[p.id] = p.ok;
        renderCard();
    }
    let panelKey = '';
    Meet.on('scene-applied', () => {
        onShared();
        if (Meet.isHost()) {
            // another host (or this one) changed what everyone sees: the panel's switches follow
            const sc = S.scene.poll;
            const key = sc ? [sc.id, sc.scr && !sc.out ? 1 : 0, sc.res ? 1 : 0, sc.st, sc.ok ? 1 : 0].join('|') : '';
            if (key !== panelKey) {
                panelKey = key;
                renderPanel();
            }
            qaSync();
        }
    });
    Meet.on('watch-feed', onShared);
    Meet.on('role', () => {
        renderCard(true);
        askBar();
        if (Meet.isHost()) load();
    });
    Meet.on('joined', () => {
        onShared();
        askBar();
        if (Meet.isHost()) load();
    });
    setInterval(() => {
        if (card && !card.hidden) renderCard();
    }, 1000);

    // ------------------------------------------------------------------
    // Questions: asking (everyone but the hosts, from the chat side)
    // ------------------------------------------------------------------

    let myQs = [], askOpen = false, myQsAt = 0;
    const canAsk = () => inRoom() && !Meet.isHost() && ((Meet.room && Meet.room.settings) || C.settings || {}).guestsAsk !== false;
    function askBar() {
        const pane = document.querySelector('.mt-pane[data-pane="chat"]');
        const formEl = $('mtChatForm');
        if (!pane || !formEl) return;
        let bar = $('mtQaAsk');
        if (!canAsk()) {
            if (bar) bar.hidden = true;
            return;
        }
        if (!bar) {
            bar = document.createElement('div');
            bar.id = 'mtQaAsk';
            bar.className = 'mt-qa-ask';
            pane.insertBefore(bar, formEl);
            bar.addEventListener('click', onAsk);
            bar.addEventListener('submit', (e) => {
                e.preventDefault();
                send();
            });
        }
        bar.hidden = false;
        renderAsk();
    }
    function renderAsk() {
        const bar = $('mtQaAsk');
        if (!bar) return;
        const status = (q) => (q.shown ? '<span class="mt-qa-st is-on">On the screen</span>' : q.status === 'answered' ? '<span class="mt-qa-st is-done"><i class="bx bx-check"></i>Answered</span>' : q.status === 'dismissed' ? '<span class="mt-qa-st">Seen</span>' : '<span class="mt-qa-st">Waiting</span>');
        const list = myQs.length ? '<div class="mt-qa-mine">' + myQs.slice(-5).reverse().map((q) => '<div><p>' + esc(q.body) + '</p>' + status(q) + '</div>').join('') + '</div>' : '';
        if (!askOpen) {
            bar.innerHTML = '<button type="button" class="mt-qa-btn" data-qa="open"><i class="bx bx-message-square-dots"></i><span>Ask the hosts a question</span>' + (myQs.length ? '<em>' + myQs.length + '</em>' : '') + '</button>';
            return;
        }
        bar.innerHTML = '<form class="mt-qa-form"><div class="mt-qa-formhead"><b><i class="bx bx-message-square-dots"></i> Ask the hosts</b><button type="button" class="mt-icon-btn" data-qa="close" aria-label="Close"><i class="bx bx-x"></i></button></div>'
            + '<textarea class="form-control form-control-sm" id="mtQaText" maxlength="500" rows="2" placeholder="Your question. The hosts pick which ones to answer."></textarea>'
            + '<div class="mt-qa-formfoot"><small class="text-secondary">Only the hosts see it, unless they show it on the screen.</small><button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-send"></i>Send</button></div></form>' + list;
    }
    function onAsk(e) {
        const b = e.target.closest('[data-qa]');
        if (!b) return;
        askOpen = b.dataset.qa === 'open';
        renderAsk();
        if (askOpen) {
            setTimeout(() => $('mtQaText') && $('mtQaText').focus(), 0);
            if (Date.now() - myQsAt > 20000) refreshMine();
        }
    }
    async function send() {
        const el = $('mtQaText');
        const body = el ? el.value.trim() : '';
        if (!body) return Meet.toast('warning', 'Type your question first.');
        try {
            const d = await Meet.api('ask', { body });
            myQs = d.questions || myQs;
            myQsAt = Date.now();
            Meet.toast('success', 'Your question was sent to the hosts.');
            askOpen = false;
            renderAsk();
        } catch (err) {
            Meet.toast('danger', err.message);
        }
    }
    function refreshMine() {
        myQsAt = Date.now();
        Meet.api('ask', { action: 'mine' }).then((d) => {
            const before = JSON.stringify(myQs);
            myQs = d.questions || [];
            if (before !== JSON.stringify(myQs)) renderAsk();
        }).catch(() => null);
    }
    // how my questions stand: every half minute while one waits
    setInterval(() => {
        if (canAsk() && myQs.some((q) => q.status === 'new') && Date.now() - myQsAt > 30000) refreshMine();
    }, 5000);
    Meet.on('room', () => askBar());

    // ------------------------------------------------------------------
    // Questions: the hosts' list (Studio › Questions (Q&A)) and the one on the screen
    // ------------------------------------------------------------------

    let qaLoaded = false, qaAt = 0, qaFilter = 'new', qaStale = false;
    const seenQs = new Set();
    PL.qaPanel = function () {
        if (!qaLoaded) setTimeout(loadQa, 0);
        return '<div id="mtQa" class="mt-qa">' + qaBody() + '</div>';
    };
    function loadQa() {
        if (!inRoom() || !Meet.isHost()) return Promise.resolve();
        qaAt = Date.now();
        return Meet.api('questions', { action: 'list' }).then(takeQa).catch(() => null);
    }
    function takeQa(d) {
        const first = !qaLoaded;
        qaLoaded = true;
        const before = JSON.stringify([PL.questions, PL.waiting]);
        PL.questions = d.questions || [];
        PL.waiting = d.waiting || 0;
        const fresh = PL.questions.filter((q) => q.status === 'new' && !seenQs.has(q.id));
        PL.questions.forEach((q) => seenQs.add(q.id));
        if (!first && fresh.length && !qaVisible()) Meet.toast('info', fresh.length === 1 ? fresh[0].name + ' asked: ' + fresh[0].body.slice(0, 80) : fresh.length + ' new questions in Studio › Questions (Q&A).', 'New question');
        if (before !== JSON.stringify([PL.questions, PL.waiting])) renderQa();
    }
    function qaVisible() {
        const d = document.querySelector('#mtStudio details[data-sec="qa"]');
        return !!(d && d.open && !d.hidden && Meet.sideTab && Meet.sideTab() === 'studio' && document.body.classList.contains('mt-side-open'));
    }
    setInterval(() => {
        if (!inRoom() || !Meet.isHost()) return;
        const gap = qaVisible() ? 5000 : 20000;
        if (Date.now() - qaAt > gap) loadQa();
    }, 2500);
    function renderQa() {
        const box = $('mtQa');
        if (!box) return;
        const a = document.activeElement;
        if (a && box.contains(a) && /INPUT|TEXTAREA|SELECT/.test(a.tagName)) {
            qaStale = true;
            return;
        }
        qaStale = false;
        box.innerHTML = qaBody();
        const sum = document.querySelector('#mtStudio details[data-sec="qa"] > summary');
        if (sum) {
            let tag = sum.querySelector('.mt-qa-count');
            if (!tag) {
                tag = document.createElement('em');
                tag.className = 'mt-qa-count';
                sum.appendChild(tag);
            }
            tag.textContent = PL.waiting || '';
            tag.hidden = !PL.waiting;
        }
    }
    function ago(ms) {
        const s = Math.max(0, Math.round((Meet.now() - ms) / 1000));
        return s < 60 ? 'just now' : s < 3600 ? Math.round(s / 60) + ' min ago' : Math.round(s / 3600) + ' h ago';
    }
    function qaBody() {
        if (!qaLoaded) return '<div class="small text-secondary">Loading the questions…</div>';
        const counts = { new: PL.questions.filter((q) => q.status === 'new').length, answered: PL.questions.filter((q) => q.status === 'answered').length };
        const list = PL.questions.filter((q) => (qaFilter === 'all' ? true : qaFilter === 'new' ? q.status === 'new' || q.shown : q.status === qaFilter));
        const onScreen = S.scene.qa && !S.scene.qa.out ? S.scene.qa.id : null;
        let h = '<div class="mt-seg mt-qa-seg" role="group" aria-label="Which questions">'
            + [['new', 'New (' + counts.new + ')'], ['answered', 'Answered (' + counts.answered + ')'], ['all', 'All']].map(([k, l]) => '<button type="button" data-qa-filter="' + k + '" class="' + (qaFilter === k ? 'active' : '') + '">' + l + '</button>').join('') + '</div>';
        if (onScreen) h += '<div class="mt-qa-now"><i class="bx bx-tv"></i><span>On the screen now</span><button type="button" class="btn btn-sm btn-outline-light" data-qa-act="hide">Take it off</button></div>';
        if (!list.length) {
            h += '<p class="small text-secondary mt-2 mb-0">' + (PL.questions.length ? 'Nothing here.' : 'No questions yet. Everyone else can ask from the chat side' + (((Meet.room && Meet.room.settings) || {}).guestsAsk === false ? ' once you let them (People › Room)' : '') + '.') + '</p>';
            return h;
        }
        h += list.map((q) => {
            const on = q.id === onScreen;
            return '<div class="mt-qa-item' + (on ? ' is-shown' : '') + (q.status !== 'new' ? ' is-' + q.status : '') + '"><div class="mt-qa-who"><span class="mt-qa-ava" style="background:' + Meet.colorFor(String(q.name)) + '">' + esc(String(q.name || '?').charAt(0).toUpperCase()) + '</span><b>' + esc(q.name) + '</b><small>' + ago(q.at) + '</small></div>'
                + '<p>' + esc(q.body) + '</p><div class="mt-qa-acts">'
                + (on ? '<button type="button" class="btn btn-sm btn-primary" data-qa-act="hide" data-id="' + q.id + '"><i class="bx bx-hide"></i>Take off the screen</button>' : '<button type="button" class="btn btn-sm btn-outline-light" data-qa-act="show" data-id="' + q.id + '"><i class="bx bx-tv"></i>Show on screen</button>')
                + (q.status === 'new' ? '<button type="button" class="btn btn-sm btn-outline-light" data-qa-act="answered" data-id="' + q.id + '"><i class="bx bx-check"></i>Answered</button><button type="button" class="mt-icon-btn" data-qa-act="dismiss" data-id="' + q.id + '" title="Dismiss" aria-label="Dismiss"><i class="bx bx-x"></i></button>'
                    : '<button type="button" class="btn btn-sm btn-link" data-qa-act="reopen" data-id="' + q.id + '">Back to new</button>')
                + '</div></div>';
        }).join('');
        return h;
    }
    /** The question $q on everyone's screen (null: the one there leaves). */
    function putOnScreen(q) {
        const t = Math.round(Meet.stageT() * 100) / 100;
        Meet.editScene((sc) => {
            if (q) sc.qa = { id: q.id, name: String(q.name || '').slice(0, 60), text: String(q.body || '').slice(0, 500), at: t };
            else if (sc.qa && !sc.qa.out) sc.qa = Object.assign({}, sc.qa, { out: t });
        });
        if (!q) {
            setTimeout(() => {
                if (S.scene.qa && S.scene.qa.out && Meet.isHost()) Meet.editScene((sc) => (sc.qa = null));
            }, 700);
        }
    }
    /** Another host showed or took off a question: the list follows. */
    let qaShownKey = '';
    function qaSync() {
        const k = S.scene.qa ? S.scene.qa.id + '|' + (S.scene.qa.out ? 1 : 0) : '';
        if (k !== qaShownKey) {
            qaShownKey = k;
            renderQa();
        }
    }
    document.addEventListener('click', async (e) => {
        const f = e.target.closest('[data-qa-filter]');
        if (f && f.closest('#mtQa')) {
            qaFilter = f.dataset.qaFilter;
            renderQa();
            return;
        }
        const b = e.target.closest('[data-qa-act]');
        if (!b || !b.closest('#mtQa')) return;
        const action = b.dataset.qaAct, id = Number(b.dataset.id) || null;
        try {
            const d = await Meet.api('questions', id ? { action, id } : { action });
            if (action === 'show' && d.question) putOnScreen(d.question);
            if (action === 'hide' || ((action === 'answered' || action === 'dismiss') && S.scene.qa && S.scene.qa.id === id)) putOnScreen(null);
            takeQa(d);
            renderQa();
        } catch (err) {
            fail(err);
        }
    });

    // ------------------------------------------------------------------
    // On the stage: the poll card and the question card (design pixels: a 720-high stage)
    // ------------------------------------------------------------------

    const eased = new Map(); // poll id -> the bars' widths on screen, gliding to the counts
    function pollLayout(g, p) {
        const w = 480, pad = 24, maxW = w - pad * 2;
        if (p.board) {
            const rows = (p.board.rows || []).slice(0, 8);
            return { w, pad, board: rows, h: 24 + 30 + 18 + 40 + Math.max(1, rows.length) * 44 + 18 };
        }
        g.font = S.font(800, 25);
        const lines = O.wrap(g, p.q, maxW, 3);
        const top = 24 + 30 + 14;
        const optTop = top + lines.length * 31 + 12;
        const rowH = 46, gap = 8;
        const h = optTop + p.o.length * (rowH + gap) - gap + 18 + 26 + 14;
        return { w, pad, lines, top, optTop, rowH, gap, h };
    }
    function drawPollBody(g, p, L, Pal, t) {
        O.panel(g, L.w, L.h, 22, Pal);
        const pad = L.pad;
        g.textAlign = 'left';
        g.textBaseline = 'alphabetic';
        const kind = p.board ? 'LEADERBOARD' : p.z ? 'QUIZ' : 'POLL';
        O.pill(g, pad, 22, 30, kind, Pal.pill, Pal.onPill, S.font(800, 15));
        // the time left, or how it stands
        g.font = S.font(700, 16);
        g.fillStyle = Pal.sub;
        g.textAlign = 'right';
        const status = p.board ? '' : p.st === 'open' ? (p.ends ? (timeLeft(p.ends) > 0 ? clock(timeLeft(p.ends)) + ' left' : 'Time is up') : 'Open now') : 'Closed';
        g.fillText(status, L.w - pad, 43);
        g.textAlign = 'left';
        if (p.board) {
            g.font = S.font(800, 25);
            g.fillStyle = Pal.ink;
            g.fillText('Quiz leaders', pad, 24 + 30 + 18 + 26);
            const y0 = 24 + 30 + 18 + 40;
            if (!L.board.length) {
                g.font = S.font(600, 18);
                g.fillStyle = Pal.sub;
                g.fillText('No answers yet', pad, y0 + 28);
            }
            L.board.forEach((r, i) => {
                const y = y0 + i * 44;
                S.rr(g, pad, y, L.w - pad * 2, 38, 12);
                g.fillStyle = i === 0 ? 'rgba(255,193,7,0.22)' : Pal.soft;
                g.fill();
                g.font = S.font(800, 17);
                g.fillStyle = Pal.ink;
                g.fillText(String(i + 1), pad + 14, y + 25);
                g.font = S.font(700, 18);
                g.fillText(O.fit(g, String(r[0]), L.w - pad * 2 - 120), pad + 44, y + 25);
                g.textAlign = 'right';
                g.font = S.font(800, 17);
                g.fillText(r[1] + ' / ' + p.board.of, L.w - pad - 14, y + 25);
                g.textAlign = 'left';
            });
            return;
        }
        g.font = S.font(800, 25);
        g.fillStyle = Pal.ink;
        L.lines.forEach((line, i) => g.fillText(line, pad, L.top + 24 + i * 31));
        // the answers, with bars gliding to the results once shared
        const total = p.n || 0;
        let shown = eased.get(p.id);
        if (!shown || shown.length !== p.o.length) {
            shown = p.o.map(() => 0);
            eased.set(p.id, shown);
            if (eased.size > 20) eased.delete(eased.keys().next().value);
        }
        const brand = (Meet.brandColors && Meet.brandColors().primary) || '#6e5bff';
        p.o.forEach((o, i) => {
            const y = L.optTop + i * (L.rowH + L.gap), x = pad, w = L.w - pad * 2;
            const target = p.res && p.c && total ? (p.c[i] || 0) / total : 0;
            shown[i] += (target - shown[i]) * 0.12;
            const right = p.ok && p.ok.includes(i);
            g.save();
            S.rr(g, x, y, w, L.rowH, 13);
            g.fillStyle = Pal.soft;
            g.fill();
            g.clip();
            if (p.res && shown[i] > 0.002) {
                g.fillStyle = right ? 'rgba(34,197,94,0.42)' : brand + '55';
                g.fillRect(x, y, w * shown[i], L.rowH);
            }
            g.restore();
            if (right) {
                g.save();
                S.rr(g, x + 1, y + 1, w - 2, L.rowH - 2, 12);
                g.strokeStyle = '#22c55e';
                g.lineWidth = 2.5;
                g.stroke();
                g.restore();
            }
            // the letter
            g.beginPath();
            g.arc(x + 25, y + L.rowH / 2, 14, 0, Math.PI * 2);
            g.fillStyle = right ? '#22c55e' : brand;
            g.fill();
            g.font = S.font(800, 15);
            g.fillStyle = '#ffffff';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(right ? '✓' : LETTERS[i], x + 25, y + L.rowH / 2 + 1);
            g.textAlign = 'left';
            g.font = S.font(600, 19);
            g.fillStyle = Pal.ink;
            const room = w - 52 - (p.res ? 70 : 14);
            g.fillText(O.fit(g, o, room), x + 50, y + L.rowH / 2 + 1);
            if (p.res) {
                g.textAlign = 'right';
                g.font = S.font(800, 18);
                g.fillText(Math.round(target * 100) + '%', x + w - 14, y + L.rowH / 2 + 1);
                g.textAlign = 'left';
            }
            g.textBaseline = 'alphabetic';
        });
        g.font = S.font(600, 16);
        g.fillStyle = Pal.sub;
        const foot = p.st === 'open' && !p.res ? 'Answer on your screen' + (total ? ' · ' + total + ' answered' : '') : total + ' ' + (total === 1 ? 'answer' : 'answers');
        g.fillText(foot, pad, L.h - 22);
    }
    /** The poll on the stage (in $box: a scene's source); says whether it drew. */
    S.drawPoll = function (g, t, box) {
        const p = S.scene.poll;
        if (!p || !p.scr || !(t >= (Number(p.at) || 0) - 0.05)) return false;
        const leave = p.out ? clamp((t - p.out) / 0.5, 0, 1) : 0;
        if (leave >= 1) return false;
        const unit = S.H / 720;
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        const L = pollLayout(g, p);
        let k = unit, x, y;
        if (box) {
            k = Math.min(box[2] / L.w, box[3] / L.h);
            x = box[0] + (box[2] - L.w * k) / 2;
            y = box[1] + (box[3] - L.h * k) / 2;
        } else {
            const m = 28 * unit, logoTop = S.scene.logo && Meet.brandColors && Meet.brandColors().logo ? S.H * 0.1 : 0;
            if (L.h * k > S.H - m * 2 - logoTop) k = (S.H - m * 2 - logoTop) / L.h;
            x = S.W - m - L.w * k;
            y = Math.max(m + logoTop, (S.H - L.h * k) / 2);
        }
        const enter = clamp((t - (Number(p.at) || 0)) / 0.6, 0, 1);
        const mo = O.motion('slide', 'cr', enter, leave);
        g.globalAlpha = mo.alpha;
        const wPx = L.w * k, hPx = L.h * k;
        g.translate(x + wPx / 2 + mo.dx * wPx, y + hPx / 2 + mo.dy * hPx);
        g.scale(k * mo.sx, k * mo.sy);
        g.translate(-L.w / 2, -L.h / 2);
        drawPollBody(g, p, L, O.palette('light'), t);
        g.restore();
        return true;
    };

    /** The question on the stage (in $box: a scene's source); says whether it drew. */
    S.drawQuestion = function (g, t, box) {
        const q = S.scene.qa;
        if (!q || !q.text || !(t >= (Number(q.at) || 0) - 0.05)) return false;
        const leave = q.out ? clamp((t - q.out) / 0.5, 0, 1) : 0;
        if (leave >= 1) return false;
        const unit = S.H / 720;
        g.save();
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.filter = 'none';
        const w = 640, pad = 24;
        g.font = S.font(700, 27);
        const lines = O.wrap(g, q.text, w - pad * 2 - 8, 4);
        const h = pad + 44 + 14 + lines.length * 35 + pad - 4;
        let k = unit, x, y;
        if (box) {
            k = Math.min(box[2] / w, box[3] / h);
            x = box[0] + (box[2] - w * k) / 2;
            y = box[1] + (box[3] - h * k) / 2;
        } else {
            if (w * k > S.W * 0.6) k = S.W * 0.6 / w;
            const at = O.place('bl', w * k, h * k, unit);
            x = at.x;
            y = at.y;
        }
        const enter = clamp((t - (Number(q.at) || 0)) / 0.6, 0, 1);
        const mo = O.motion('rise', 'bl', enter, leave);
        g.globalAlpha = mo.alpha;
        const wPx = w * k, hPx = h * k;
        g.translate(x + wPx / 2 + mo.dx * wPx, y + hPx / 2 + mo.dy * hPx);
        g.scale(k * mo.sx, k * mo.sy);
        g.translate(-w / 2, -h / 2);
        const Pal = O.palette('light');
        O.panel(g, w, h, 22, Pal);
        const brand = (Meet.brandColors && Meet.brandColors().primary) || '#6e5bff';
        g.fillStyle = brand;
        S.rr(g, 0, 0, 8, h, 4);
        g.fill();
        O.avatar(g, pad, pad, 44, null, q.name, Meet.colorFor ? Meet.colorFor(String(q.name)) : brand);
        g.textAlign = 'left';
        g.textBaseline = 'alphabetic';
        g.font = S.font(800, 19);
        g.fillStyle = Pal.ink;
        const name = O.fit(g, String(q.name || 'Someone'), w - pad * 2 - 200);
        g.fillText(name, pad + 58, pad + 20);
        g.font = S.font(600, 15);
        g.fillStyle = Pal.sub;
        g.fillText('asks', pad + 58, pad + 40);
        g.font = S.font(700, 27);
        g.fillStyle = Pal.ink;
        lines.forEach((line, i) => g.fillText(line, pad + 4, pad + 44 + 14 + 26 + i * 35));
        g.restore();
        return true;
    };

    // a Studio scene can place them (sources "Poll" and "Question")
    if (SC && SC.register) {
        SC.register('poll', {
            label: 'Poll', icon: 'bx-bar-chart-alt-2', add: true,
            waiting: 'shows a poll you put on the screen',
            defaults: () => ({ x: 0.6, y: 0.12, w: 0.36, h: 0.66 }),
            draw(g, it, box, ctx) {
                if (!S.drawPoll(g, ctx.t, box)) ctx.f.missing.add(it.id);
            },
        });
        SC.register('qa', {
            label: 'Question', icon: 'bx-message-square-dots', add: true,
            waiting: 'shows the question you pick',
            defaults: () => ({ x: 0.04, y: 0.6, w: 0.5, h: 0.27 }),
            draw(g, it, box, ctx) {
                if (!S.drawQuestion(g, ctx.t, box)) ctx.f.missing.add(it.id);
            },
        });
    }

    if (inRoom()) {
        askBar();
        onShared();
    }
})();
