// Shared screen controller; feature code supplies the status and retry action.
export function createLoadingLayer(root) {
    const title = root.querySelector('[data-loading-title]');
    const status = root.querySelector('[data-loading-status]');
    const spinner = root.querySelector('[data-loading-spinner]');
    const errorIcon = root.querySelector('[data-loading-error-icon]');
    const actions = root.querySelector('[data-loading-actions]');
    const fallback = root.querySelector('[data-loading-fallback]');
    const retry = root.querySelector('[data-loading-retry]');
    return {
        show(message, heading = 'Открываем MSKBA') {
            root.hidden = false;
            root.dataset.loadingState = 'loading';
            title.textContent = heading;
            status.textContent = message;
            spinner.hidden = false;
            errorIcon.hidden = true;
            actions.hidden = true;
        },
        error(message, { allowFallback = false } = {}) {
            root.hidden = false;
            root.dataset.loadingState = 'error';
            title.textContent = 'Не удалось подключиться';
            status.textContent = message;
            spinner.hidden = true;
            errorIcon.hidden = false;
            actions.hidden = false;
            if (fallback) fallback.hidden = !allowFallback;
            retry?.focus({ preventScroll: true });
        },
        onRetry(callback) { retry?.addEventListener('click', callback); },
        hide() { root.hidden = true; },
    };
}
