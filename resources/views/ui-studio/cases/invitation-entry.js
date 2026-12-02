// Local UI Studio adapter only. No fetch, cookies, account credentials or persistence.
(() => {
    const root = document.querySelector('[data-invitation-candidate]');
    if (!root) return;
    let intent = 'accept';
    let authorized = root.dataset.initialState === 'authorized';
    let newAccount = root.dataset.initialState === 'new';
    const panels = [...root.querySelectorAll('[data-invitation-state]')];
    const mainHeading = root.querySelector('[data-invitation-heading]');
    const firstSteps = root.querySelector('[data-invitation-first-steps]');
    const note = root.querySelector('[data-invitation-preview-note]');
    const registration = root.querySelector('[data-invitation-demo-registration]');
    const show = (state, focus = true) => {
        if (state === 'normal' || state === 'guest' || state === 'authorized') {
            authorized = state === 'authorized';
            newAccount = false;
            intent = 'accept';
            state = 'entry';
        }
        if (state === 'accepted-new') { newAccount = true; state = 'accepted'; }
        if (state === 'maybe' && root.dataset.supportsMaybe !== '1') state = 'error';
        if (!panels.some(panel => panel.dataset.invitationState === state)) state = 'entry';
        panels.forEach(panel => { panel.hidden = panel.dataset.invitationState !== state; });
        firstSteps.hidden = state !== 'accepted' || !newAccount;
        note.hidden = true;
        const active = panels.find(panel => !panel.hidden);
        const resultHeading = active?.querySelector('[data-invitation-result-heading]');
        mainHeading.textContent = resultHeading?.textContent.trim() || 'Вы получили приглашение';
        root.querySelectorAll('[data-invitation-result-heading]').forEach(heading => { heading.hidden = true; });
        if (focus) (resultHeading ? mainHeading : (active?.querySelector('h2') || mainHeading)).focus();
    };
    const resume = () => show({accept:'accepted', decline:'declined', maybe:'maybe'}[intent] || 'error');
    root.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || !root.contains(button) || button.disabled) return;
        if (button.dataset.invitationIntent) {
            intent = button.dataset.invitationIntent;
            authorized ? resume() : show('account');
        } else if (button.dataset.invitationNext) {
            show(button.dataset.invitationNext);
        } else if (button.hasAttribute('data-invitation-demo-auth')) {
            authorized = true;
            newAccount = false;
            resume();
        } else if (button.hasAttribute('data-invitation-demo-register')) {
            const inputs = [...registration.querySelectorAll('input')];
            if (!inputs.every(input => input.reportValidity())) return;
            authorized = true;
            newAccount = true;
            resume();
            inputs.forEach(input => { if (input.type === 'checkbox') input.checked = false; else input.value = ''; });
        } else if (button.dataset.invitationPreviewAction) {
            note.textContent = button.dataset.invitationPreviewAction + ' — только демонстрация, переход не выполнен.';
            note.hidden = false;
        }
    });
    show(root.dataset.initialState || 'guest', false);
})();
