import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse';
import focus from '@alpinejs/focus';
import intersect from '@alpinejs/intersect';

Alpine.plugin(collapse);
Alpine.plugin(focus);
Alpine.plugin(intersect);

/**
 * Small helpers every page can use.
 *
 *   Meetly.toast('Copied!')                    a toast at the bottom of the screen
 *   Meetly.toast('Could not save', 'error')
 *   Meetly.copy(text, 'Link copied')           copy to the clipboard, then a toast
 *   Meetly.api('POST', url, body)              fetch with CSRF + JSON; throws {message, status, errors}
 *   await Meetly.confirm({ title, body, ok, danger })   our dialog instead of the browser's confirm(): true | false
 *   Meetly.theme.set('dark')                   light | dark | system: changes the look now, keeps it (cookie +
 *                                              the account) and fires 'theme-changed' on window
 *   Meetly.theme.isDark()                      whether the page looks dark right now (charts read their colours then)
 *
 * A form asks first with data-confirm="Delete this meeting?" (the dialog's title),
 * plus data-confirm-body, data-confirm-ok, data-confirm-cancel and data-confirm-tone="primary" (else the
 * button is red), and sends itself once the person agrees.
 */
const Meetly = {
    toast(message, type = 'success') {
        window.dispatchEvent(new CustomEvent('toast', { detail: { message, type } }));
    },

    confirm({ title = 'Are you sure?', body = '', ok = 'Yes', cancel = 'Cancel', danger = true } = {}) {
        return new Promise((resolve) => {
            window.dispatchEvent(new CustomEvent('confirm-dialog', { detail: { title, body, ok, cancel, danger, resolve } }));
        });
    },

    async copy(text, message = 'Copied to clipboard') {
        try {
            await navigator.clipboard.writeText(text);
        } catch (e) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            document.execCommand('copy');
            area.remove();
        }
        Meetly.toast(message);
    },

    async api(method, url, body = null) {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
        };
        const init = { method, headers, credentials: 'same-origin' };
        if (body instanceof FormData) {
            init.body = body;
        } else if (body !== null) {
            headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(body);
        }
        const response = await fetch(url, init);
        let data = null;
        try {
            data = await response.json();
        } catch (e) {
            data = null;
        }
        if (!response.ok) {
            const error = new Error(data?.message || 'Something went wrong. Please try again.');
            error.status = response.status;
            error.errors = data?.errors || null;
            throw error;
        }
        return data;
    },
};

/**
 * Light, dark or system (App\Support\Theme). <html data-theme> holds the choice and class "dark" the look; partials/head
 * turns a system page dark with the device before it is drawn. The lj_theme cookie keeps the choice on the public site
 * and the sign-in pages; POST /theme saves it on the account too.
 */
Meetly.theme = {
    CHOICES: ['light', 'dark', 'system'],
    current() {
        const choice = document.documentElement.getAttribute('data-theme');
        return Meetly.theme.CHOICES.includes(choice) ? choice : 'light';
    },
    isDark() {
        return document.documentElement.classList.contains('dark');
    },
    apply(choice) {
        const root = document.documentElement;
        const dark = choice === 'dark' || (choice === 'system' && window.matchMedia?.('(prefers-color-scheme: dark)').matches);
        root.setAttribute('data-theme', choice);
        root.classList.toggle('dark', !!dark);
        window.dispatchEvent(new CustomEvent('theme-changed', { detail: { theme: choice, dark: !!dark } }));
    },
    set(choice) {
        if (!Meetly.theme.CHOICES.includes(choice)) {
            return;
        }
        Meetly.theme.apply(choice);
        document.cookie = `lj_theme=${choice}; path=/; max-age=31536000; samesite=lax${location.protocol === 'https:' ? '; secure' : ''}`;
        Meetly.api('POST', '/theme', { theme: choice }).catch(() => {});
    },
};
window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', () => {
    if (Meetly.theme.current() === 'system') {
        Meetly.theme.apply('system');
    }
});

/**
 * Pages for a list a page keeps in Alpine (recordings, decks, products): spread ...Meetly.pages(12) into its data,
 * show pageSlice(list) instead of the whole list, put <x-ui.pager-local list="list" noun="deck" /> under it and
 * call firstPage() when its search or sort changes. A list that gets shorter keeps a page that still exists. Two
 * lists in one component each take a key: pageSlice(online, 'online'), <x-ui.pager-local key="online" …>.
 */
Meetly.pages = (perPage = 12) => ({
    pageNows: {},
    perPage,
    pageTotal(list) {
        return Math.max(1, Math.ceil((list?.length || 0) / this.perPage));
    },
    pageAt(list, key = 'list') {
        return Math.min(this.pageNows[key] || 1, this.pageTotal(list));
    },
    pageSlice(list, key = 'list') {
        const at = this.pageAt(list, key);
        return (list || []).slice((at - 1) * this.perPage, at * this.perPage);
    },
    pageRange(list, noun = 'item', nouns = 'items', key = 'list') {
        const total = list?.length || 0;
        const at = this.pageAt(list, key);
        return `${(at - 1) * this.perPage + 1}–${Math.min(total, at * this.perPage)} of ${total.toLocaleString()} ${total === 1 ? noun : nouns}`;
    },
    /** The first, the last and the pages beside this one; null for "…" (App\Support\LiveList::numbers does the same). */
    pageNumbers(list, key = 'list') {
        const last = this.pageTotal(list);
        const now = this.pageAt(list, key);
        if (last <= 7) {
            return Array.from({ length: last }, (_, i) => i + 1);
        }
        const from = Math.max(2, Math.min(now - 1, last - 4));
        const to = Math.min(last - 1, Math.max(now + 1, 5));
        const numbers = [1];
        if (from > 2) numbers.push(from === 3 ? 2 : null);
        for (let n = from; n <= to; n++) numbers.push(n);
        if (to < last - 1) numbers.push(to === last - 2 ? last - 1 : null);
        numbers.push(last);
        return numbers;
    },
    firstPage(key = 'list') {
        this.pageNows[key] = 1;
    },
    /** Turns the page, and brings the list's top (its [data-paged]) back into view when it is above the screen. */
    goPage(n, from = null, key = 'list') {
        this.pageNows[key] = Math.max(1, n);
        const top = from?.closest('[data-paged]');
        this.$nextTick(() => {
            if (top && top.getBoundingClientRect().top < 0) top.scrollIntoView({ block: 'start', behavior: 'smooth' });
        });
    },
});

window.Meetly = Meetly;

/**
 * A list that searches and turns its pages in place (App\Support\LiveList): Meetings, Webinars, Contacts…
 *
 *   <div x-data="liveList('rooms')">
 *       <form method="GET" data-live-form> <x-ui.list-search /> (filters) </form>
 *       <div data-live-region> @fragment('rooms') the list, <x-ui.pager :items="…" /> @endfragment </div>
 *   </div>
 *
 * Typing in the search waits a moment, any other change of the form loads at once (the window of a select sends
 * 'change' too), and a page link (data-page-link) loads its page and brings the list's top into view. Each asks the
 * address with the form's fields, for only the list (header X-Live-List), puts it in place and keeps the address
 * (history.replaceState): a reload or a shared link shows the same. Links marked data-keeps-query (a spreadsheet
 * of what is shown) follow the search. An answer that is not the list (signed out, an error) opens as a page.
 * Without the script the form and the links work as before.
 */
Alpine.data('liveList', (fragment) => {
    // the list's own element: a method called from a link inside it has that link as $el
    let root = null;
    return {
        busy: false,
        status: '',
        request: null,
        timer: null,
        init() {
            root = this.$el;
            const form = this.liveForm();
            const typing = (el) => el.matches?.('input[type="search"], input[type="text"]');
            if (form) {
                form.addEventListener('submit', (event) => {
                    event.preventDefault();
                    clearTimeout(this.timer);
                    this.loadList(this.formUrl());
                });
                form.addEventListener('input', (event) => {
                    if (!typing(event.target)) return;
                    clearTimeout(this.timer);
                    this.timer = setTimeout(() => this.loadList(this.formUrl()), 300);
                });
                form.addEventListener('change', (event) => {
                    if (typing(event.target)) return;
                    clearTimeout(this.timer);
                    this.loadList(this.formUrl());
                });
            }
            root.addEventListener('click', (event) => {
                const link = event.target.closest?.('a[data-page-link]');
                if (!link || !root.contains(link) || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                this.loadList(link.href, true);
            });
        },
        liveForm() {
            return root.querySelector('form[data-live-form]');
        },
        region() {
            return root.querySelector('[data-live-region]');
        },
        /** The address the form would go to: its action with its filled fields, back at the first page. */
        formUrl() {
            const form = this.liveForm();
            const url = new URL(form.getAttribute('action') || location.href, location.href);
            url.search = '';
            for (const [key, value] of new FormData(form)) {
                if (typeof value === 'string' && value.trim() !== '') url.searchParams.append(key, value);
            }
            return url;
        },
        clearSearch() {
            const box = this.liveForm()?.querySelector('[data-live-search]');
            if (box) box.value = '';
            this.loadList(this.formUrl());
        },
        async loadList(to, scroll = false) {
            const url = new URL(to, location.href);
            this.request?.abort();
            const request = (this.request = new AbortController());
            this.busy = true;
            try {
                const response = await fetch(url, { headers: { 'X-Live-List': fragment, Accept: 'text/html' }, credentials: 'same-origin', signal: request.signal });
                if (!response.ok || response.headers.get('X-Live-List') !== fragment) {
                    location.assign(url);
                    return;
                }
                const html = await response.text();
                if (request.signal.aborted) return;
                const region = this.region();
                region.innerHTML = html;
                history.replaceState(history.state, '', url);
                this.followQuery(url);
                this.status = [...region.querySelectorAll('[data-list-status]')].map((el) => el.textContent.trim()).filter(Boolean).join('. ');
                if (scroll && region.getBoundingClientRect().top < 0) region.scrollIntoView({ block: 'start', behavior: 'smooth' });
            } catch (error) {
                if (error.name !== 'AbortError') Meetly.toast('The list didn’t load. Please try again.', 'error');
            } finally {
                if (this.request === request) {
                    this.request = null;
                    this.busy = false;
                }
            }
        },
        /** Links that act on what the list shows take its search and filters (never its page). */
        followQuery(url) {
            const pages = new Set(['page', ...[...this.region().querySelectorAll('[data-page-name]')].map((el) => el.dataset.pageName)]);
            document.querySelectorAll('a[data-keeps-query]').forEach((link) => {
                const to = new URL(link.href, location.href);
                to.search = '';
                for (const [key, value] of url.searchParams) {
                    if (!pages.has(key)) to.searchParams.append(key, value);
                }
                link.href = to.toString();
            });
        },
    };
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.confirm || form.dataset.confirmed) {
        return;
    }
    event.preventDefault();
    const { confirm: title, confirmBody: body = '', confirmOk: ok = 'Yes', confirmCancel: cancel = 'Cancel', confirmTone: tone } = form.dataset;
    Meetly.confirm({ title, body, ok, cancel, danger: tone !== 'primary' }).then((agreed) => {
        if (!agreed) {
            return;
        }
        form.dataset.confirmed = '1';
        form.requestSubmit ? form.requestSubmit(event.submitter || undefined) : form.submit();
        delete form.dataset.confirmed;
    });
});

/** The confirm dialog (rendered once by <x-ui.confirm />), opened by Meetly.confirm(). */
Alpine.data('confirmDialog', () => ({
    open: false,
    title: '',
    body: '',
    ok: 'Yes',
    cancel: 'Cancel',
    danger: true,
    resolve: null,
    show(detail) {
        this.finish(false);
        Object.assign(this, detail, { open: true });
        this.$nextTick(() => this.$refs[this.danger ? 'cancelButton' : 'okButton']?.focus());
    },
    finish(agreed) {
        const resolve = this.resolve;
        this.resolve = null;
        this.open = false;
        if (resolve) {
            resolve(agreed);
        }
    },
}));

/** A Light / Dark / System choice (<x-ui.theme-picker />, the site's sun/moon button): `theme` follows the page. */
Alpine.data('themePicker', () => ({
    theme: Meetly.theme.current(),
    dark: Meetly.theme.isDark(),
    init() {
        window.addEventListener('theme-changed', (event) => {
            this.theme = event.detail.theme;
            this.dark = event.detail.dark;
        });
    },
    choose(choice) {
        Meetly.theme.set(choice);
    },
    /** the sun/moon button: the other look of the one showing now */
    flip() {
        Meetly.theme.set(this.dark ? 'light' : 'dark');
    },
}));

/** The toast stack (rendered once by <x-ui.toasts />). */
Alpine.data('toasts', () => ({
    items: [],
    push({ message, type = 'success' }) {
        const id = Date.now() + Math.random();
        this.items.push({ id, message, type });
        setTimeout(() => this.remove(id), type === 'error' || type === 'warning' ? 6000 : 3500);
    },
    remove(id) {
        this.items = this.items.filter((t) => t.id !== id);
    },
}));

/**
 * The website's blocks rise into place the first time they scroll into view: a .reveal block, and each child of a
 * .reveal-group (cards in a grid, a few at a time). Blocks already on screen when the page opens stay as they are, and
 * without this script, or for people who ask for less motion, everything simply shows.
 */
function revealOnScroll() {
    if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }
    const blocks = [...document.querySelectorAll('.reveal, .reveal-group > *')].filter((el) => el.getBoundingClientRect().top > window.innerHeight);
    if (!blocks.length) {
        return;
    }
    const arrived = (el) => {
        el.classList.remove('reveal-pending', 'is-revealed');
        el.style.removeProperty('transition-delay');
    };
    const observer = new IntersectionObserver((entries) => {
        entries.filter((entry) => entry.isIntersecting).forEach((entry, i) => {
            const el = entry.target;
            observer.unobserve(el);
            el.style.transitionDelay = `${Math.min(i, 5) * 80}ms`;
            el.addEventListener('transitionend', (event) => event.target === el && arrived(el));
            setTimeout(() => arrived(el), 1500);
            el.classList.add('is-revealed');
        });
    }, { rootMargin: '0px 0px -6% 0px', threshold: 0.1 });
    for (const el of blocks) {
        el.classList.add('reveal-pending');
        observer.observe(el);
    }
}
revealOnScroll();

window.Alpine = Alpine;
Alpine.start();
