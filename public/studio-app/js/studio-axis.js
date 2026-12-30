/*
 * LemonJuice video editor: "Schedule in DS AXIS" in "Your video is ready", for LemonJuice admins only
 * (C.axis = { url }: AxisStudioController, POST /editor/axis with a step).
 *
 * The finished video goes from this computer into DS AXIS Studio, piece by piece through LemonJuice (which
 * keeps none of it), in the chunk size DS AXIS asks for. Then it is scheduled with the Scheduler's own save
 * there: the accounts of every company, a title and caption, each platform's options (a Facebook Reel or a
 * regular video, Instagram's feed, YouTube's title and who can watch, TikTok's settings, Pinterest's pin) and
 * when (now, a time, the AI's best time or day, priority, or a draft). DS AXIS checks it as its composer does
 * and answers in its own words. "Open it in the Scheduler" leaves the video in Studio for the composer there.
 * The video is sent once a window: scheduling again (after a refusal) uses the same file.
 *
 *   Studio.Axis.open(say, ctx)   say: the element the form fills; ctx: { url, got: {file, name, seconds,
 *                                width, height}, busy(on) (keeps the window open while it sends), and for AI
 *                                clips' Post them one by one: title, caption, at (a time to start "At a time I
 *                                pick" at, datetime-local) and sent(at) (scheduled: at its time, null for now) }
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const { E, esc } = Studio;
    const { ui, ic } = E;
    const KEY = 'meetly.editor.axis';
    const Axis = (Studio.Axis = {});

    const remembered = () => {
        try {
            return JSON.parse(localStorage.getItem(KEY) || '{}');
        } catch (e) {
            return {};
        }
    };
    const remember = (v) => {
        try {
            localStorage.setItem(KEY, JSON.stringify(v));
        } catch (e) { /* asked again next time */ }
    };
    // a time in the Philippines (UTC+8, no summer time), as datetime-local wants it: the Scheduler's clock
    const phTime = (minutes) => new Date(Date.now() + (8 * 60 + minutes) * 60000).toISOString().slice(0, 16);
    const wait = (ms) => new Promise((r) => setTimeout(r, ms));
    const clock = (s) => (s >= 3600 ? Math.floor(s / 3600) + ' h ' : '') + (s % 3600 >= 60 ? Math.floor((s % 3600) / 60) + ' min' : '') + (s % 60 && s < 600 ? ' ' + (s % 60) + ' s' : '');

    const WHEN = [
        ['now', 'Post now', 'Post now'],
        ['later', 'At a time I pick', 'Schedule'],
        ['auto', 'Best time (AI)', 'Schedule'],
        ['autoday', 'Best day and time (AI)', 'Schedule'],
        ['priority', 'Priority (nearest AI time)', 'Schedule'],
        ['draft', 'Save as a draft in Studio', 'Save the draft'],
    ];

    /** Each kind of account's own options, as the Scheduler's composer asks them (studio-scheduler.js optHtml there). */
    const kindOf = (a) => (a.platform === 'tiktok' && a.via === 'extension' ? 'tiktok-ext' : a.platform);
    const KINDS = {
        facebook: 'Facebook Page', instagram: 'Instagram', youtube: 'YouTube', tiktok: 'TikTok', 'tiktok-ext': 'TikTok (Sharer extension)',
        linkedin: 'LinkedIn', linkedin_page: 'LinkedIn Page', pinterest: 'Pinterest', fbprofile: 'Facebook profile',
    };
    const check = (k, label, on) => '<label class="ed-check"><input type="checkbox" data-o="' + k + '"' + (on ? ' checked' : '') + '> ' + label + '</label>';
    const radios = (k, list, on) => '<span class="ed-when">' + list.map(([v, label]) => '<label class="ed-check"><input type="radio" name="edAx_' + k + '" data-o="' + k + '" value="' + v + '"' + (on === v ? ' checked' : '') + '> ' + label + '</label>').join('') + '</span>';
    const select = (k, label, list, on) => '<label class="ed-row">' + label + '<select data-o="' + k + '">' + list.map(([v, l]) => '<option value="' + v + '"' + (on === v ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select></label>';
    const text = (k, label, max, value, hint) => '<label class="ed-row">' + label + '<input data-o="' + k + '" maxlength="' + max + '" value="' + esc(value || '') + '" placeholder="' + esc(hint || 'Optional') + '"></label>';

    function optionsHtml(kind, o, seconds) {
        switch (kind) {
            case 'facebook': {
                const reel = seconds <= 90;
                return '<div class="ed-row">Post it as' + radios('as', reel ? [['reel', 'Reel (up to 90 s)'], ['video', 'Regular video']] : [['video', 'Regular video']], reel ? o.as || 'reel' : 'video') + '</div>'
                    + (reel ? '' : '<p class="ed-hint">' + ic('info') + '<span>Longer than 90 seconds, so it goes as a regular video (a Reel is 90 s at most).</span></p>');
            }
            case 'instagram':
                return check('shareToFeed', 'Also show the Reel in the main feed', o.shareToFeed !== false);
            case 'youtube':
                return text('title', 'Video title', 100, o.title, 'The caption’s first line if empty')
                    + select('privacy', 'Who can watch', [['public', 'Everyone (public)'], ['unlisted', 'Anyone with the link (unlisted)'], ['private', 'Only me (private)']], o.privacy || 'public')
                    + check('madeForKids', 'Made for kids', !!o.madeForKids) + check('aiGenerated', 'Contains AI-made or altered realistic content', !!o.aiGenerated)
                    + '<p class="ed-hint">Vertical videos up to 3 minutes show as Shorts.</p>';
            case 'tiktok':
                return '<div class="ed-row">On TikTok' + radios('mode', [['direct', 'Post it'], ['inbox', 'Send to my TikTok drafts']], o.mode || 'direct') + '</div>'
                    + '<div data-direct' + (o.mode === 'inbox' ? ' hidden' : '') + '>'
                    + select('privacy', 'Who can see it', [['', 'Choose…'], ['PUBLIC_TO_EVERYONE', 'Everyone'], ['MUTUAL_FOLLOW_FRIENDS', 'Friends'], ['FOLLOWER_OF_CREATOR', 'Followers'], ['SELF_ONLY', 'Only me']], o.privacy || '')
                    + check('allowComment', 'Allow comments', o.disableComment === false) + check('allowDuet', 'Allow Duet', o.disableDuet === false) + check('allowStitch', 'Allow Stitch', o.disableStitch === false)
                    + check('aiGenerated', 'AI-generated content', !!o.aiGenerated)
                    + '<label class="ed-check"><input type="checkbox" data-o="consent"' + (o.consent ? ' checked' : '') + '> <span>By posting, I agree to TikTok’s <a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener">Music Usage Confirmation</a>.</span></label>'
                    + '<p class="ed-hint">Until TikTok audits the app, it can only post “Only me” videos.</p></div>'
                    + '<p class="ed-hint" data-inbox' + (o.mode === 'inbox' ? '' : ' hidden') + '>TikTok sends it to your inbox; you finish the post in the TikTok app.</p>';
            case 'tiktok-ext':
                return select('privacy', 'Who can watch', [['PUBLIC_TO_EVERYONE', 'Everyone'], ['MUTUAL_FOLLOW_FRIENDS', 'Friends'], ['SELF_ONLY', 'Only me']], o.privacy || 'PUBLIC_TO_EVERYONE')
                    + check('allowComment', 'Allow comments', o.disableComment !== true) + check('allowDuet', 'Allow Duet', o.disableDuet !== true) + check('allowStitch', 'Allow Stitch', o.disableStitch !== true)
                    + check('aiGenerated', 'AI-generated content', !!o.aiGenerated)
                    + '<p class="ed-hint">Posted by the DS AXIS Sharer extension on tiktok.com, in your Chrome signed in to TikTok.</p>';
            case 'linkedin':
            case 'linkedin_page':
                return text('title', 'Video title', 150, o.title);
            case 'pinterest':
                return text('title', 'Pin title', 100, o.title, 'The caption’s first line if empty')
                    + text('link', 'Link the pin opens', 500, o.link, 'The caption’s first link, else the website')
                    + text('alt', 'Description for screen readers', 500, o.alt)
                    + '<p class="ed-hint">The caption is the pin’s description (500 characters).</p>';
            case 'fbprofile':
                return '<p class="ed-hint">Posted on your own Facebook profile by the DS AXIS Sharer extension in your Chrome, at the time you pick.</p>';
            default:
                return '';
        }
    }

    /** The options a kind's block holds, in the Scheduler's names (allow* become disable*). */
    function readOptions(box) {
        const o = {};
        box.querySelectorAll('[data-o]').forEach((el) => {
            const k = el.getAttribute('data-o');
            if (el.type === 'radio') {
                if (el.checked) o[k] = el.value;
            } else if (el.type === 'checkbox') {
                if (k === 'allowComment') o.disableComment = !el.checked;
                else if (k === 'allowDuet') o.disableDuet = !el.checked;
                else if (k === 'allowStitch') o.disableStitch = !el.checked;
                else o[k] = el.checked;
            } else if (el.value.trim() !== '' || k === 'privacy') {
                o[k] = el.value.trim();
            }
        });
        if (o.mode === 'inbox') ['privacy', 'disableComment', 'disableDuet', 'disableStitch', 'consent'].forEach((k) => delete o[k]);
        return o;
    }

    /** A picture of the video for Studio's library (a frame a second in, or a third of a short one). */
    function frame(file) {
        return new Promise((resolve) => {
            const v = document.createElement('video'), url = URL.createObjectURL(file);
            const done = (pic) => {
                clearTimeout(timer);
                URL.revokeObjectURL(url);
                v.removeAttribute('src');
                resolve(pic);
            };
            const timer = setTimeout(() => done(null), 6000);
            v.muted = true;
            v.preload = 'auto';
            v.onloadedmetadata = () => (v.currentTime = Math.min(1, (v.duration || 0) / 3));
            v.onseeked = () => {
                try {
                    const w = Math.min(480, v.videoWidth || 480), h = Math.round(w * ((v.videoHeight || 270) / (v.videoWidth || 480)));
                    const c = document.createElement('canvas');
                    c.width = w;
                    c.height = h;
                    c.getContext('2d').drawImage(v, 0, 0, w, h);
                    done(c.toDataURL('image/jpeg', 0.8));
                } catch (e) {
                    done(null);
                }
            };
            v.onerror = () => done(null);
            v.src = url;
        });
    }

    /** The video into Studio: started, its chunks (each tried again a few times), finished. Resolves with it there. */
    async function send(ctx, onProgress) {
        const { file, name } = ctx.got;
        const mime = file.type || (/\.webm$/i.test(name) ? 'video/webm' : /\.mov$/i.test(name) ? 'video/quicktime' : 'video/mp4');
        const started = (await Studio.api('POST', ctx.url, { step: 'start', name, mime, size: file.size })).data;
        const key = started.uploadKey, size = Number(started.chunkSize) || 5 * 1048576, parts = Math.ceil(file.size / size);
        try {
            for (let i = 0; i < parts; i++) {
                const piece = file.slice(i * size, Math.min(file.size, (i + 1) * size));
                for (let tries = 1; ; tries++) {
                    try {
                        await Studio.api('POST', ctx.url + '?' + new URLSearchParams({ step: 'piece', key, index: i }), piece);
                        break;
                    } catch (e) {
                        if (tries >= 4 || (e.status && e.status < 500 && e.status !== 429)) throw e;
                        await wait(1500 * tries);
                    }
                }
                onProgress((i + 1) / parts);
            }
            const thumb = await frame(file);
            return (await Studio.api('POST', ctx.url, { step: 'finish', key, width: ctx.got.width || 0, height: ctx.got.height || 0, duration: ctx.got.seconds || 0, thumb })).data;
        } catch (e) {
            Studio.api('POST', ctx.url, { step: 'abort', key }).catch(() => {});
            throw e;
        }
    }

    Axis.open = async function (say, ctx) {
        const seconds = Math.round(Number(ctx.got.seconds) || 0);
        let info = null, media = null;
        say.innerHTML = '<p class="ed-hint">' + ic('loader-circle', 'spin') + '<span>Asking DS AXIS where it can go…</span></p>';
        try {
            info = (await Studio.api('POST', ctx.url, { step: 'accounts' })).data;
        } catch (e) {
            say.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(e.message) + ' <button type="button" class="ed-btn is-small" data-a="ax-again">' + ic('repeat') + 'Try again</button></span></p>';
            say.querySelector('[data-a="ax-again"]').onclick = () => Axis.open(say, ctx);
            return;
        }
        const last = remembered();
        const platforms = info.platforms || {};
        const brands = (info.brands || []).filter((b) => b.accounts && b.accounts.length);
        const tooBig = info.maxBytes && ctx.got.file.size > info.maxBytes;
        /** Why an account can't take this video ('' = it can). */
        const why = (a) => {
            const p = platforms[a.platform] || {};
            if (a.status !== 'connected') return 'sign in again in Studio › Settings';
            if (p.maxSeconds && seconds > p.maxSeconds) return 'takes videos up to ' + clock(p.maxSeconds).trim();
            return '';
        };
        const picked = new Set((last.accounts || []).filter((id) => brands.some((b) => b.accounts.some((a) => a.id === id && !why(a)))));
        const optsOf = Object.assign({}, last.options || {});
        const title = (ctx.title || String(ctx.got.name || '').replace(/\.(mp4|webm|mov|m4v)$/i, '')).slice(0, 150);
        // a time given (the next clip, a day after the last): at that time; else as the last time
        const when = ctx.at ? 'later' : WHEN.some(([v]) => v === last.when) ? last.when : 'later';

        say.innerHTML = '<div class="ed-tube ed-axis"><h3>' + ic('calendar-clock') + ' Schedule in DS AXIS</h3>'
            + '<p class="ed-hint">Into the Studio of <b>' + esc(info.owner.name || info.owner.email) + '</b>, then out the way the Scheduler posts.</p>'
            + (tooBig ? '<p class="ed-warn">' + ic('triangle-alert') + '<span>This video is bigger than Studio takes (' + esc(Studio.bytes(info.maxBytes)) + '). Press Make it smaller first.</span></p>' : '')
            + '<div data-form>'
            + '<h4>Where it goes</h4>'
            + (brands.length ? brands.map((b) => '<div class="co"><b>' + esc(b.name) + '</b>' + b.accounts.map((a) => {
                const no = why(a);
                return '<label class="ed-check' + (no ? ' is-off' : '') + '"><input type="checkbox" data-acc="' + a.id + '"' + (picked.has(a.id) ? ' checked' : '') + (no ? ' disabled' : '') + '> <span>'
                    + esc((platforms[a.platform] || {}).label || a.platform) + ': ' + esc(a.name) + (no ? ' <small>(' + esc(no) + ')</small>' : '') + '</span></label>';
            }).join('') + '</div>').join('')
                : '<p class="ed-warn">' + ic('info') + '<span>No account that takes videos is connected in DS AXIS Studio yet. <a href="' + esc(info.settings) + '" target="_blank" rel="noopener">Connect one in Studio › Settings</a>, or open it in the Scheduler below.</span></p>')
            + '<label class="ed-row">Title<input data-f="title" maxlength="150" value="' + esc(title) + '" placeholder="Optional"></label>'
            + '<label class="ed-row is-tall"><span class="ed-axcap">Caption <small data-count></small></span><textarea data-f="caption" rows="4" placeholder="What people read with it">' + esc(ctx.caption || '') + '</textarea></label>'
            + '<div data-opts></div>'
            + '<div class="ed-row">When<span class="ed-when">' + WHEN.map(([v, label]) => '<label class="ed-check"><input type="radio" name="edAxWhen" value="' + v + '"' + (v === when ? ' checked' : '') + '> ' + label + '</label>').join('')
            + '<input type="datetime-local" data-f="at" value="' + (ctx.at || phTime(60)) + '" min="' + phTime(3) + '"' + (when === 'later' ? '' : ' hidden') + ' aria-label="Date and time, Philippine time"></span></div>'
            + '<p class="ed-hint" data-at-hint' + (when === 'later' ? '' : ' hidden') + '>' + ic('calendar-clock') + '<span>Philippine time, as the Scheduler keeps it.</span></p>'
            + '<p class="ed-hint">' + ic('info') + '<span>The video goes to DS AXIS through LemonJuice, piece by piece. LemonJuice keeps none of it. For group shares, its own files for each platform or reels in parts, open it in the Scheduler.</span></p>'
            + '<div data-said></div>'
            + '<div class="ed-acts"><button type="button" class="ed-btn" data-a="ax-open">Open it in the Scheduler instead</button><span class="sp"></span><button type="button" class="ed-btn is-main" data-a="ax-go">' + ic('send') + '<span></span></button></div>'
            + '</div><div data-progress></div></div>';
        say.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

        const box = say.querySelector('.ed-axis'), form = box.querySelector('[data-form]'), prog = box.querySelector('[data-progress]'), said = box.querySelector('[data-said]');
        const accounts = new Map(brands.flatMap((b) => b.accounts.map((a) => [a.id, a])));
        const chosen = () => [...form.querySelectorAll('[data-acc]:checked')].map((el) => accounts.get(Number(el.getAttribute('data-acc')))).filter(Boolean);
        const whenNow = () => form.querySelector('input[name="edAxWhen"]:checked').value;
        const caption = form.querySelector('[data-f="caption"]');

        /** The picked kinds' option blocks (kept as they were when a kind stays picked). */
        const renderOptions = () => {
            const holder = form.querySelector('[data-opts]');
            holder.querySelectorAll('[data-kind]').forEach((el) => (optsOf[el.getAttribute('data-kind')] = readOptions(el)));
            const kinds = [...new Set(chosen().map(kindOf))].filter((k) => optionsHtml(k, {}, seconds) !== '');
            holder.innerHTML = kinds.map((k) => '<div class="opt" data-kind="' + k + '"><h4>' + esc(KINDS[k] || k) + '</h4>' + optionsHtml(k, optsOf[k] || {}, seconds) + '</div>').join('');
            const tt = holder.querySelector('[data-kind="tiktok"]');
            if (tt) tt.querySelectorAll('input[data-o="mode"]').forEach((r) => (r.onchange = () => {
                tt.querySelector('[data-direct]').hidden = r.value === 'inbox';
                tt.querySelector('[data-inbox]').hidden = r.value !== 'inbox';
            }));
            count();
        };
        const count = () => {
            const max = Math.min(...chosen().map((a) => (platforms[a.platform] || {}).captionMax || Infinity));
            const el = form.querySelector('[data-count]'), n = caption.value.length;
            el.textContent = isFinite(max) ? n + ' / ' + max : n ? String(n) : '';
            el.classList.toggle('is-over', isFinite(max) && n > max);
        };
        const label = () => (form.querySelector('[data-a="ax-go"] span').textContent = (WHEN.find(([v]) => v === whenNow()) || WHEN[1])[2]);
        form.querySelectorAll('[data-acc]').forEach((el) => (el.onchange = renderOptions));
        caption.oninput = count;
        form.querySelectorAll('input[name="edAxWhen"]').forEach((r) => (r.onchange = () => {
            form.querySelector('[data-f="at"]').hidden = form.querySelector('[data-at-hint]').hidden = whenNow() !== 'later';
            label();
        }));
        renderOptions();
        label();

        const warn = (message) => (said.innerHTML = '<p class="ed-warn">' + ic('triangle-alert') + '<span>' + esc(message) + '</span></p>');
        /** The video in Studio (sent once this window), with a bar while it goes. */
        const ensure = async (what) => {
            if (media) return media;
            form.hidden = true;
            ctx.busy(true);
            prog.innerHTML = '<div class="ed-bar"><i></i></div><p>Sending it to DS AXIS… Keep this tab open.</p>';
            try {
                media = await send(ctx, (p) => (prog.querySelector('i').style.width = Math.round(p * 100) + '%'));
                prog.innerHTML = '<p class="ed-hint">' + ic('loader-circle', 'spin') + '<span>' + esc(what) + '</span></p>';
                return media;
            } finally {
                ctx.busy(false);
            }
        };
        const back = (message) => {
            prog.innerHTML = '';
            form.hidden = false;
            if (message) warn(message);
        };

        form.querySelector('[data-a="ax-open"]').onclick = async () => {
            if (tooBig) return warn('This video is bigger than Studio takes. Press Make it smaller first.');
            said.innerHTML = '';
            try {
                const m = await ensure('In Studio.');
                prog.innerHTML = '<p class="ed-ok">' + ic('check') + '<span>It’s in DS AXIS Studio, first in the Scheduler’s list. <a href="' + esc(m.composer) + '" target="_blank" rel="noopener">Open it in the Scheduler</a> to post it with every option there.</span></p>';
            } catch (e) {
                back(e.message + ' The video is safe on this computer.');
            }
        };
        form.querySelector('[data-a="ax-go"]').onclick = async () => {
            said.innerHTML = '';
            const list = chosen();
            if (tooBig) return warn('This video is bigger than Studio takes. Press Make it smaller first.');
            if (!list.length) return warn('Tick at least one account to post to.');
            const w = whenNow(), at = form.querySelector('[data-f="at"]').value;
            if (w === 'later' && !at) return warn('Pick the date and time it goes out.');
            const kinds = {};
            form.querySelectorAll('[data-kind]').forEach((el) => (kinds[el.getAttribute('data-kind')] = optsOf[el.getAttribute('data-kind')] = readOptions(el)));
            const post = {
                step: 'schedule',
                title: form.querySelector('[data-f="title"]').value.trim(),
                caption: caption.value.trim(),
                when: w,
                scheduledAt: w === 'later' ? at.replace('T', ' ') : null,
                targets: list.map((a) => ({ accountId: a.id, options: kinds[kindOf(a)] || {} })),
            };
            remember({ accounts: list.map((a) => a.id), when: w, options: optsOf });
            try {
                const m = await ensure('Scheduling it…');
                post.mediaId = m.id;
                ctx.busy(true);
                const res = await Studio.api('POST', ctx.url, post);
                const d = res.data || {};
                prog.innerHTML = '<p class="ed-ok">' + ic('calendar-clock') + '<span>' + esc(d.message || res.message || 'Done.') + ' <a href="' + esc(d.url) + '" target="_blank" rel="noopener">' + (w === 'draft' ? 'Finish it in Studio' : 'See it in the Scheduler') + '</a></span></p>';
                ui.toast('success', w === 'draft' ? 'Saved to Drafts in DS AXIS Studio' : 'Scheduled in DS AXIS');
                if (ctx.sent && w !== 'draft') ctx.sent(w === 'later' ? at : null);
            } catch (e) {
                // the Scheduler's own words for what stops it: change the choices and press again (the video stays sent)
                back(e.message + (media ? '' : ' The video is safe on this computer.'));
            } finally {
                ctx.busy(false);
            }
        };
    };
})();
