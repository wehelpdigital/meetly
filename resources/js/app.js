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
 */
const Meetly = {
    toast(message, type = 'success') {
        window.dispatchEvent(new CustomEvent('toast', { detail: { message, type } }));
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

window.Meetly = Meetly;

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
