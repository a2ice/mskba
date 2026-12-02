const visibilityKey = 'mskba:help-hidden:v1';
const help = document.querySelector('[data-context-help-dialog]');
const launcher = document.querySelector('[data-help-launcher]');
const restore = document.querySelector('[data-help-restore]');
const hide = help?.querySelector('[data-help-hide]');
const confirm = document.querySelector('[data-help-hide-confirm]');
let authenticated = help?.dataset.helpAuthenticated === '1';
let syncing = false;
let visible = help?.dataset.helpVisible !== '0';
if (!authenticated) {
    try { visible = localStorage.getItem(visibilityKey) !== '1'; } catch { /* Storage unavailable. */ }
}
function render() {
    if (launcher) launcher.hidden = !visible;
    if (restore) restore.hidden = authenticated || visible;
    if (hide) hide.hidden = syncing || !visible;
    const accountText = confirm?.querySelector('[data-help-hide-account]');
    const guestText = confirm?.querySelector('[data-help-hide-guest]');
    if (accountText) accountText.hidden = !authenticated;
    if (guestText) guestText.hidden = authenticated;
}
render();
window.addEventListener('mskba:auth:success', () => {
    authenticated = true;
    syncing = true;
    render();
});
help?.addEventListener('mskba:help-preference', event => {
    authenticated = Boolean(event.detail.authenticated);
    if (authenticated) visible = event.detail.visible !== false;
    else {
        try { visible = localStorage.getItem(visibilityKey) !== '1'; } catch { visible = true; }
    }
    syncing = false;
    render();
});
restore?.addEventListener('click', () => {
    try { localStorage.removeItem(visibilityKey); } catch { /* Storage unavailable. */ }
    visible = true;
    render();
    launcher?.focus({ preventScroll: true });
});
hide?.addEventListener('click', () => {
    if (!confirm?.open) confirm?.showModal();
});
confirm?.querySelectorAll('[data-help-hide-cancel]').forEach(button => button.addEventListener('click', () => confirm.close()));
const apply = confirm?.querySelector('[data-help-hide-apply]');
const status = confirm?.querySelector('[data-help-hide-status]');
apply?.addEventListener('click', async () => {
    if (apply.disabled) return;
    apply.disabled = true;
    status.textContent = '';
    try {
        if (authenticated) {
            const response = await fetch(help.dataset.helpPreferenceUrl, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ show_help_launcher: false }),
            });
            if (!response.ok) throw Error('Could not save');
        } else {
            // Do not hide if this browser cannot persist the recovery state.
            localStorage.setItem(visibilityKey, '1');
        }
        visible = false;
        confirm.close();
        help.close();
        render();
        restore?.focus({ preventScroll: true });
    } catch {
        status.textContent = 'Не удалось сохранить настройку. Попробуйте ещё раз.';
    } finally {
        apply.disabled = false;
    }
});
