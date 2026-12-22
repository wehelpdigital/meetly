/*
 * Meetly: putting a video online (the Recordings page, a recording's page, the video editor's "Your video is
 * ready"). The file on this computer is uploaded into the library in chunks (studio-core.js Studio.upload; it
 * counts toward the storage), then gets its link (OnlineVideoController): /v/{token} to watch, /embed/v/{token}
 * for other websites.
 *
 *   MeetlyOnline.put(file, cfg, opts)   uploads it and puts it online: resolves with its row (toOnline: id, name,
 *                                       watchUrl, embedUrl, fileUrl, size, ...). cfg: the page's putOnline config
 *                                       {used, cap, store, destroy, storageUrl, routes, csrfUrl} (cfg.used goes up);
 *                                       opts: {name, source (record | edit | upload), meta, onProgress(0..1)}.
 *                                       A file that doesn't fit throws {status: 413, full: true, message}
 *   MeetlyOnline.remove(video, cfg)     deletes it (its links stop working, its space is free): the server's words
 *   MeetlyOnline.embed(video, size)     the <iframe> code: size 'responsive' (fits the page's width) or {width, height}
 *   MeetlyOnline.bytes(n)               "1.2 GB"
 *
 * Classic script (no build step); needs studio-core.js first.
 */
(function () {
    'use strict';

    const Studio = window.Studio;

    function bytes(n) {
        n = Number(n) || 0;
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let i = 0;
        while (n >= 1024 && i < units.length - 1) {
            n /= 1024;
            i++;
        }
        return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + units[i];
    }

    /** What doesn't fit, said plainly, with where to add more. */
    function full(size, left) {
        const e = new Error('This video is ' + bytes(size) + ', and your storage has ' + bytes(left) + ' left. Delete old files, or add more storage under Billing.');
        e.status = 413;
        e.full = true;
        return e;
    }

    async function put(file, cfg, opts) {
        opts = opts || {};
        const left = Math.max(0, cfg.cap - cfg.used);
        if (file.size > left) throw full(file.size, left);
        Studio.routes = Object.assign({}, Studio.routes || {}, cfg.routes);
        Studio.csrfUrl = cfg.csrfUrl;
        const name = opts.name || file.name || 'Video.mp4';
        // a file the computer gives no type to goes up as what its name says
        const type = file.type || (/\.webm$/i.test(name) ? 'video/webm' : /\.mov$/i.test(name) ? 'video/quicktime' : 'video/mp4');
        const blob = file.type ? file : new File([file], name, { type });
        let media;
        try {
            media = await Studio.upload(blob, { kind: 'video', name, source: opts.source || 'upload', meta: opts.meta || null }, opts.onProgress);
        } catch (e) {
            if (e.status === 413) e.full = true; // the server counted it again
            throw e;
        }
        const res = await Studio.api('POST', cfg.store, { media: media.id });
        cfg.used += file.size;
        return res.data;
    }

    async function remove(video, cfg) {
        const res = await Studio.api('DELETE', cfg.destroy.replace('__ID__', encodeURIComponent(video.id)));
        cfg.used = Math.max(0, cfg.used - (Number(video.size) || 0));
        return res.message;
    }

    const attr = (s) => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

    function embed(video, size) {
        const allow = ' allow="autoplay; fullscreen; picture-in-picture" allowfullscreen';
        const title = ' title="' + attr(String(video.name || 'Video').replace(/\.[a-z0-9]+$/i, '')) + '"';
        if (size && size !== 'responsive') {
            const w = Math.max(160, Math.min(3840, Math.round(Number(size.width) || 640)));
            const h = Math.max(90, Math.min(2160, Math.round(Number(size.height) || 360)));
            return '<iframe src="' + attr(video.embedUrl) + '" width="' + w + '" height="' + h + '"' + title + ' style="border:0"' + allow + '></iframe>';
        }
        // the frame keeps the video's own shape (16:9 when it isn't known)
        const ratio = video.width && video.height ? Math.round((video.height / video.width) * 10000) / 100 : 56.25;
        return '<div style="position:relative;padding-top:' + ratio + '%"><iframe src="' + attr(video.embedUrl) + '"' + title
            + ' style="position:absolute;inset:0;width:100%;height:100%;border:0"' + allow + '></iframe></div>';
    }

    window.MeetlyOnline = { put, remove, embed, bytes };
})();
