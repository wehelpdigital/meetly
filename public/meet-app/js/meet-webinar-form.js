/*
 * The Webinars page's "Schedule a webinar" form (resources/views/meet/webinars.blade.php): x-data="webinarForm(config)".
 *
 * Besides the shared fields, a webinar is Live or a Pre-recorded video. A pre-recorded one plays one of the owner's
 * library videos at the set time: picked from the list, or uploaded right here (studio-core.js Studio.upload, in
 * chunks, counted toward the storage). The video's length (read in this browser when the library doesn't know it)
 * is the webinar's length, and goes to the server with the form, which checks it again.
 *
 * config: {blank, form, time {left, pack, price, maxPacks, buyUrl}, planPeople, openOnLoad,
 *          recorded {allowed, videos [{id, name, seconds, size, thumb, url, date}], used, cap, maxSeconds, mimes, storageUrl}}
 *
 * Classic script (no build step), loaded before Alpine starts.
 */
(function () {
    'use strict';

    /** How long a video is, read from its file (null when it can't be). */
    function readLength(url) {
        return new Promise((resolve) => {
            const v = document.createElement('video');
            let settled = false;
            const done = (seconds) => {
                if (settled) return;
                settled = true;
                v.removeAttribute('src');
                v.load();
                resolve(seconds);
            };
            v.preload = 'metadata';
            v.muted = true;
            v.onloadedmetadata = () => done(isFinite(v.duration) && v.duration > 0 ? v.duration : null);
            v.onerror = () => done(null);
            setTimeout(() => done(null), 15000);
            v.src = url;
        });
    }

    window.webinarForm = function (config) {
        return {
            blank: config.blank,
            form: config.form,
            time: config.time,
            planPeople: config.planPeople,
            rec: config.recorded,
            dated: true,
            picking: false,
            /** {name, progress 0..1} while a video goes up */
            upload: null,
            videoError: '',
            tooBig: false,

            init() {
                this.dated = !!(this.form.date || this.form.time) || this.isRecorded;
                this.picking = this.isRecorded && !this.form.videoMediaId;
                if (config.openOnLoad) this.$nextTick(() => this.show(config.openOnLoad === 'new' ? 'new' : 'keep'));
                // a pre-recorded webinar always has its time
                this.$watch('form.webinarKind', (kind) => {
                    if (kind === 'recorded') {
                        this.dated = true;
                        if (!this.form.date || !this.form.time) {
                            this.form.date = this.form.date || this.blank.date;
                            this.form.time = this.form.time || this.blank.time;
                        }
                        this.picking = !this.form.videoMediaId;
                    }
                });
            },

            show(which) {
                if (which === 'new') this.form = JSON.parse(JSON.stringify(this.blank));
                else if (which && typeof which === 'object') this.form = JSON.parse(JSON.stringify(which));
                this.form.webinarKind = this.form.webinarKind || 'live';
                this.dated = !!(this.form.date || this.form.time) || this.isRecorded;
                this.picking = this.isRecorded && !this.form.videoMediaId;
                if (which !== 'keep') {
                    this.videoError = '';
                    this.tooBig = false;
                }
                this.$dispatch('open-modal', 'meeting-form');
            },

            length(min) {
                const h = Math.floor(min / 60), m = Math.round(min % 60);
                if (!h) return m + ' min';
                return m ? h + ' hr ' + m + ' min' : h + (h === 1 ? ' hour' : ' hours');
            },
            /** An amount in the buyer's currency (time.symbol: ₱, or US$ outside the Philippines): 150 → "₱150", 9.98 → "US$9.98". */
            peso(n) {
                n = Math.round(Number(n) * 100) / 100;
                return (this.time?.symbol || '₱') + n.toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
            },
            /** 75 → "1:15", 3725 → "1:02:05" */
            clock(seconds) {
                seconds = Math.max(0, Math.round(Number(seconds) || 0));
                const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
                return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
            },
            bytes(n) {
                n = Number(n) || 0;
                const units = ['B', 'KB', 'MB', 'GB', 'TB'];
                let i = 0;
                while (n >= 1024 && i < units.length - 1) {
                    n /= 1024;
                    i++;
                }
                return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + units[i];
            },

            get isRecorded() {
                return this.form.webinarKind === 'recorded';
            },
            /** The minutes it runs: the planned length, or the video's. */
            get minutes() {
                return this.isRecorded ? Math.ceil((Number(this.form.videoSeconds) || 0) / 60) : Number(this.form.duration);
            },
            get uses() {
                return this.form.maxPeople > this.planPeople ? this.minutes : 0;
            },
            get short() {
                return Math.max(0, this.uses - this.time.left);
            },
            get packs() {
                return Math.min(this.time.maxPacks, Math.max(1, Math.ceil(this.short / this.time.pack)));
            },
            get left() {
                return Math.max(0, this.rec.cap - this.rec.used);
            },
            get chosen() {
                return this.rec.videos.find((v) => v.id === Number(this.form.videoMediaId)) || null;
            },

            /** Too long for a webinar: says so. */
            tooLong(seconds) {
                if (seconds <= this.rec.maxSeconds) return false;
                this.videoError = 'That video runs ' + this.clock(seconds) + ': a webinar can run up to ' + this.length(this.rec.maxSeconds / 60) + '. Pick a shorter one.';
                return true;
            },

            use(video, seconds) {
                this.form.videoMediaId = video.id;
                this.form.videoSeconds = Math.ceil(seconds);
                this.form.videoName = video.name;
                this.picking = false;
            },

            async pick(video) {
                this.videoError = '';
                this.tooBig = false;
                let seconds = Number(video.seconds) || 0;
                if (!seconds && video.url) seconds = (await readLength(video.url)) || 0;
                if (!seconds) {
                    this.videoError = 'LemonJuice could not read how long that video is. Try another one, or upload it again as an MP4.';
                    return;
                }
                video.seconds = seconds;
                if (!this.tooLong(seconds)) this.use(video, seconds);
            },

            async chooseFile(event) {
                const file = event.target.files && event.target.files[0];
                event.target.value = '';
                if (!file || this.upload) return;
                this.videoError = '';
                this.tooBig = false;
                const type = (file.type || '').toLowerCase();
                const byName = /\.(mp4|m4v)$/i.test(file.name) ? 'video/mp4' : (/\.mov$/i.test(file.name) ? 'video/quicktime' : '');
                if (!this.rec.mimes.includes(type) && !byName) {
                    this.videoError = 'Upload an MP4 video: it plays on every phone (WebM and MKV videos don’t play on iPhones).';
                    return;
                }
                if (file.size > this.left) {
                    this.tooBig = true;
                    this.videoError = 'This video is ' + this.bytes(file.size) + ', and your storage has ' + this.bytes(this.left) + ' left. Delete old files, or add more storage.';
                    return;
                }
                // a file the computer gives no type to goes up as what its name says
                const blob = this.rec.mimes.includes(type) ? file : new File([file], file.name, { type: byName });
                let info = {};
                try {
                    info = await window.Studio.probe(blob, file.name);
                } catch (e) {
                    info = {};
                }
                if (!info.duration) {
                    this.videoError = 'This browser can’t play that video, so your audience may not either. Save it as an MP4 (H.264) and try again.';
                    return;
                }
                if (this.tooLong(info.duration)) return;

                this.upload = { name: file.name, progress: 0 };
                try {
                    const media = await window.Studio.upload(blob, {
                        kind: 'video', name: file.name, source: 'upload',
                        width: info.width || null, height: info.height || null, duration: info.duration, thumb: info.thumb || null,
                    }, (p) => {
                        if (this.upload) this.upload.progress = p;
                    });
                    const video = {
                        id: Number(media.id), name: media.name || file.name, seconds: info.duration,
                        size: media.sizeLabel || this.bytes(file.size), thumb: media.thumb || null, url: media.url || null, date: 'Just now',
                    };
                    this.rec.videos.unshift(video);
                    this.rec.used += file.size;
                    this.use(video, info.duration);
                    if (window.Meetly) window.Meetly.toast('Video uploaded to your library');
                } catch (e) {
                    this.tooBig = e.status === 413;
                    this.videoError = (e && e.message) || 'The upload did not finish. Try again.';
                } finally {
                    this.upload = null;
                }
            },

            /** Saving while the video still goes up would save the webinar without it. */
            holdWhileUploading(event) {
                if (!this.upload) return;
                event.preventDefault();
                if (window.Meetly) window.Meetly.toast('Wait for the video to finish uploading, then save.', 'warning');
            },
        };
    };
})();
