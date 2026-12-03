import { renderCatalogCount } from './catalog-count-value.js';

// Only preview the number of matches; applying the actual GET form remains explicit.
// FormData includes the toolbar search associated through the HTML form attribute.
for (const form of document.querySelectorAll('form[data-catalog-preview-endpoint]')) {
    const value = form.querySelector('[data-catalog-preview-value]');
    if (!value) continue;
    let timer, controller, revision = 0;
    const publish = text => {
        renderCatalogCount(value, text);
        form.dispatchEvent(new CustomEvent('mskba:catalog-preview-count', {
            bubbles: true, detail: { value: text },
        }));
    };
    const endpoint = () => {
        const url = new URL(form.dataset.catalogPreviewEndpoint || form.action, location.href);
        for (const [key, field] of new FormData(form)) {
            if (typeof field === 'string' && field !== '' && !['page', 'fragment', 'view', 'sort'].includes(key)) {
                url.searchParams.append(key, field);
            }
        }
        url.searchParams.set('fragment', 'count');
        return url;
    };
    let last = endpoint().href;
    const schedule = () => {
        // Wait until sibling change handlers have synchronized dependent fields.
        clearTimeout(timer);
        timer = setTimeout(async () => {
            const url = endpoint();
            if (url.href === last && !controller) return;
            last = url.href;
            controller?.abort();
            const request = new AbortController();
            controller = request;
            const token = ++revision;
            publish('…');
            try {
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: request.signal,
                    cache: 'no-store',
                });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const result = await response.json();
                if (!Number.isSafeInteger(result.total) || result.total < 0) throw new Error('Invalid count');
                if (token === revision && !request.signal.aborted) publish(String(result.total));
            } catch (error) {
                if (token === revision && !request.signal.aborted) {
                    publish('—');
                    last = null; // allow retry on the next change
                }
            } finally {
                if (controller === request) controller = null;
            }
        }, 350);
        if (controller) {
            ++revision;
            controller.abort();
            controller = null;
            last = null;
        }
    };
    document.addEventListener('input', event => {
        if (event.target?.form === form && (event.target.name || event.target.type === 'range')) schedule();
    });
    document.addEventListener('change', event => {
        if (event.target?.form === form && (event.target.name || event.target.type === 'range')) schedule();
    });
    form.addEventListener('mskba:catalog-filter-changed', schedule);
    form.addEventListener('reset', schedule);
    form.addEventListener('mskba:catalog-preview-reset', event => {
        clearTimeout(timer);
        ++revision;
        controller?.abort();
        controller = null;
        last = endpoint().href;
        publish(String(event.detail.total));
    });
    form.addEventListener('submit', () => {
        clearTimeout(timer);
        ++revision;
        controller?.abort();
    });
}
