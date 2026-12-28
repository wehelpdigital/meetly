{{-- The comments of a meeting's live video in a window of their own (MeetCommentsController@window), for a second
     screen: Facebook and YouTube comments read from the server, the meeting's own chat from the meeting's tab in the same
     browser (BroadcastChannel "meetly-comments-{code}"), big and easy to read. "Show on screen" asks that tab to put one
     on the stage (meet-comments.js); it needs the meeting open in this browser. No Vite: it stands on its own. --}}
@php($v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path))
<!DOCTYPE html>
<html lang="en-PH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0e0f0a">
    <title>Comments · {{ $room->title }}</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link href="https://fonts.bunny.net/css?family=outfit:400,600,700,800&display=swap" rel="stylesheet">
    <link href="{{ $v('meet-app/vendor/boxicons/boxicons.min.css') }}" rel="stylesheet">
    <style>
        :root { color-scheme: dark; --size: 20px; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Outfit', 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', sans-serif; background: #0e0f0a; color: #f4f3ea; }
        header { position: sticky; top: 0; z-index: 2; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 16px; background: rgba(14, 15, 10, .94); border-bottom: 1px solid #34352a; backdrop-filter: blur(10px); }
        header h1 { margin: 0; font-size: 16px; font-weight: 800; flex: 1; min-width: 160px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 999px; background: #25261c; font-size: 13px; font-weight: 700; }
        .pill.live { background: #e11d48; }
        .tools { display: flex; gap: 6px; flex-wrap: wrap; }
        button { font: inherit; cursor: pointer; border: 0; border-radius: 10px; padding: 7px 11px; background: #25261c; color: inherit; font-size: 13px; font-weight: 700; }
        button:hover { background: #34352a; }
        button[aria-pressed="true"] { background: #ffd43b; color: #1c1d16; }
        main { padding: 12px 16px 80px; }
        .note { margin: 0 0 10px; padding: 10px 12px; border-radius: 12px; background: #2a1d12; color: #fcd9a6; font-size: 14px; }
        .c { display: flex; gap: 12px; align-items: flex-start; padding: 12px; margin-bottom: 8px; border-radius: 16px; background: #1c1d15; }
        .c.hidden-word { opacity: .45; }
        .c img, .c .av { width: calc(var(--size) * 2); height: calc(var(--size) * 2); border-radius: 50%; flex: none; object-fit: cover; background: #34352a; display: grid; place-items: center; font-weight: 800; }
        .c .who { font-size: calc(var(--size) * .7); font-weight: 800; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .c .who i { font-size: calc(var(--size) * .85); }
        .c .who small { font-weight: 600; opacity: .6; }
        .c .txt { font-size: var(--size); line-height: 1.35; margin-top: 2px; overflow-wrap: anywhere; }
        .c .tag { font-size: 11px; font-weight: 800; padding: 2px 7px; border-radius: 6px; background: #4a3f12; color: #ffe066; }
        .c .tag.warn { background: #7a2a2a; }
        .c .act { margin-left: auto; flex: none; }
        .yt { color: #ff4d4d; } .fb { color: #4d8dff; } .mt { color: #ffd43b; }
        .empty { text-align: center; opacity: .6; padding: 40px 10px; font-size: 16px; }
        .viewers { display: flex; gap: 6px; flex-wrap: wrap; }
    </style>
</head>
<body>
    <header>
        <h1><i class="bx bx-comment-detail"></i> {{ $room->title }}</h1>
        <span class="pill" id="state">Not live</span>
        <span class="viewers" id="viewers"></span>
        <div class="tools">
            <button type="button" data-f="all" aria-pressed="true">All</button>
            <button type="button" data-f="youtube"><i class="bx bxl-youtube"></i></button>
            <button type="button" data-f="facebook"><i class="bx bxl-facebook-circle"></i></button>
            <button type="button" data-f="meetly" title="The meeting’s chat"><i class="bx bx-chat"></i></button>
            <button type="button" id="smaller" aria-label="Smaller text">A−</button>
            <button type="button" id="bigger" aria-label="Bigger text">A+</button>
            <button type="button" id="follow" aria-pressed="true" title="Keep the newest in view"><i class="bx bx-down-arrow-alt"></i></button>
        </div>
    </header>
    <main>
        <div id="notes"></div>
        <div id="list"></div>
        <div class="empty" id="empty">Comments from Facebook and YouTube show here while you are live, with the meeting’s own chat (keep the meeting open in this browser).</div>
    </main>
    <script>
        (function () {
            'use strict';
            const URL_ = @js(route('meet.comments', $room->code));
            const channel = 'BroadcastChannel' in window ? new BroadcastChannel(@js('meetly-comments-'.$room->code)) : null;
            const ICON = { youtube: 'bx bxl-youtube yt', facebook: 'bx bxl-facebook-circle fb', meetly: 'bx bx-chat mt' };
            const items = new Map();
            let after = 0, filter = 'all', follow = true, size = Number(localStorage.getItem('meet:cwSize')) || 20, shown = null;
            const $ = (id) => document.getElementById(id);
            const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            document.documentElement.style.setProperty('--size', size + 'px');

            function row(c) {
                const time = c.at ? new Date(c.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '';
                const pic = c.picture ? '<img src="' + esc(c.picture) + '" alt="" referrerpolicy="no-referrer">' : '<span class="av">' + esc((c.name || '?').charAt(0).toUpperCase()) + '</span>';
                const on = shown === c.key;
                return '<div class="c' + (c.hidden ? ' hidden-word' : '') + '" data-src="' + c.source + '">' + pic + '<div style="min-width:0;flex:1"><div class="who"><i class="' + ICON[c.source] + '"></i>' + esc(c.name) + ' <small>' + esc(time) + '</small>'
                    + (c.hidden ? '<span class="tag warn">Hidden: banned word</span>' : '') + (c.code ? '<span class="tag">Asked for ' + esc(c.code) + (c.sent === 'dm' ? ' · link sent privately' : c.sent === 'reply' ? ' · link sent' : '') + '</span>' : '')
                    + '</div><div class="txt">' + esc(c.body) + '</div></div>'
                    + (c.hidden || !channel ? '' : '<button type="button" class="act" data-show="' + esc(c.key) + '" aria-pressed="' + on + '">' + (on ? '<i class="bx bx-hide"></i> Hide' : '<i class="bx bx-show"></i> Show on screen') + '</button>') + '</div>';
            }
            function render() {
                const list = Array.from(items.values()).filter((c) => filter === 'all' || c.source === filter).sort((a, b) => (a.at || 0) - (b.at || 0)).slice(-300);
                $('list').innerHTML = list.map(row).join('');
                $('empty').hidden = list.length > 0;
                if (follow) window.scrollTo(0, document.body.scrollHeight);
            }
            function add(c) {
                if (!items.has(c.key)) items.set(c.key, c);
            }

            async function load() {
                try {
                    const res = await fetch(URL_ + '?after=' + after, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    const data = (await res.json()).data;
                    if (!data) return;
                    for (const c of data.comments) {
                        after = Math.max(after, c.id);
                        add(Object.assign({ key: 's' + c.id, source: c.platform }, c));
                    }
                    const live = data.stream && data.stream.status === 'live';
                    $('state').textContent = live ? 'LIVE' : data.stream ? 'Ended' : 'Not live';
                    $('state').classList.toggle('live', live);
                    $('viewers').innerHTML = data.viewers.map((v) => '<span class="pill"><i class="' + ICON[v.platform] + '"></i>' + v.now + ' watching</span>').join('');
                    $('notes').innerHTML = data.problems.map((p) => '<p class="note"><i class="bx bx-error"></i> ' + esc(p) + '</p>').join('');
                    if (data.comments.length) render();
                } catch (e) { /* offline for a moment: next time */ }
            }
            setInterval(load, 4000);
            load();

            if (channel) {
                channel.onmessage = (e) => {
                    const m = e.data || {};
                    if (m.type === 'chat' && m.message) {
                        add({ key: 'm' + m.message.id, source: 'meetly', name: m.message.name, body: m.message.body, at: m.message.at, hidden: !!m.message.hidden });
                        render();
                    } else if (m.type === 'shown') {
                        shown = m.key || null;
                        render();
                    }
                };
                channel.postMessage({ type: 'hello' });
            }
            document.addEventListener('click', (e) => {
                const b = e.target.closest('button');
                if (!b) return;
                if (b.dataset.f) {
                    filter = b.dataset.f;
                    document.querySelectorAll('[data-f]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
                    render();
                } else if (b.dataset.show && channel) {
                    const c = items.get(b.dataset.show);
                    channel.postMessage(shown === b.dataset.show ? { type: 'hide' } : { type: 'show', comment: { key: c.key, source: c.source, name: c.name, body: c.body, picture: c.picture || null } });
                } else if (b.id === 'smaller' || b.id === 'bigger') {
                    size = Math.max(14, Math.min(44, size + (b.id === 'bigger' ? 2 : -2)));
                    localStorage.setItem('meet:cwSize', String(size));
                    document.documentElement.style.setProperty('--size', size + 'px');
                } else if (b.id === 'follow') {
                    follow = !follow;
                    b.setAttribute('aria-pressed', String(follow));
                    if (follow) render();
                }
            });
        })();
    </script>
</body>
</html>
