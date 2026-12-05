// The server owns the read marker; this only acknowledges the rendered tail.
export function bindRentalConversationRead({ form, end, doc, win, send, Observer }) {
    if (!form || !end || typeof Observer !== 'function') return;
    let visible = false;
    let pending = false;
    let done = false;
    let failed = false;
    const cleanup = () => {
        observer.disconnect();
        doc.removeEventListener('visibilitychange', acknowledge);
        win.removeEventListener('focus', acknowledge);
    };
    const acknowledge = async () => {
        if (done || failed || pending || !visible || doc.hidden || !doc.hasFocus()) return;
        pending = true;
        try {
            const response = await send(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
            });
            if (!response.ok || response.redirected) throw new Error('Read acknowledgement failed');
            done = true;
            cleanup();
        } catch {
            failed = true;
            form.hidden = false;
            cleanup();
        } finally {
            pending = false;
        }
    };
    const observer = new Observer(entries => {
        const entry = entries.find(item => item.target === end);
        if (!entry) return;
        visible = entry.isIntersecting && entry.intersectionRatio >= 1;
        void acknowledge();
    }, { threshold: 1 });
    observer.observe(end);
    doc.addEventListener('visibilitychange', acknowledge);
    win.addEventListener('focus', acknowledge);
    form.hidden = true;
}

if (typeof document !== 'undefined') {
    const start = () => bindRentalConversationRead({
        form: document.querySelector('[data-rental-read-form]'),
        end: document.querySelector('[data-rental-read-end]'),
        doc: document,
        win: window,
        send: window.fetch.bind(window),
        Observer: window.IntersectionObserver,
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
    else start();
}
