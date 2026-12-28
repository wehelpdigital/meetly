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

window.Meetly = Meetly;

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

window.Alpine = Alpine;
Alpine.start();
