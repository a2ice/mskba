const visibilityKey = 'mskba:help-hidden:v1';
const help = document.querySelector('[data-context-help-dialog]');
const launcher = document.querySelector('[data-help-launcher]');
const restore = document.querySelector('[data-help-restore]');
const hide = help?.querySelector('[data-help-hide]');
const confirm = document.querySelector('[data-help-hide-confirm]');
const authenticated = help?.dataset.helpAuthenticated === '1';
let visible = help?.dataset.helpVisible !== '0';
if (!authenticated) {
    try { visible = localStorage.getItem(visibilityKey) !== '1'; } catch { /* Storage unavailable. */ }
}
function render() {
    if (launcher) launcher.hidden = !visible;
    if (restore) restore.hidden = visible;
    if (hide) hide.hidden = !visible;
}
render();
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
