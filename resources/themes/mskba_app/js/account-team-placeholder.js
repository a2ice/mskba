import {mountModalHelpTooltip} from '../../../js/components/modal-help-tooltip.js';
// Task 023: safe demo flow. Domain mutations remain disabled until approved.
const root = document.querySelector('[data-app-team-actions]');

if (root) {
    const placeholder = root.querySelector('[data-team-placeholder-dialog]');
    const placeholderHeading = placeholder?.querySelector('[data-team-placeholder-title]');
    const gate = root.querySelector('[data-team-registration-gate]');
    const gateHeading = gate?.querySelector('#team-registration-gate-title');
    const gateHelpTrigger = gate?.querySelector('[data-team-gate-help-trigger]');
    const gateTooltip = gate?.querySelector('[data-team-gate-tooltip]');

    let placeholderOpener = null;
    let placeholderOverflow = '';
    let gateOpener = null;
    let gateOverflow = '';
    let requestedAction = null;
    let gateHandoff = false;
    let resumeOpener = null;

    const isTeamAction = action => action === 'find' || action === 'create';

    function openPlaceholder(action, trigger = null) {
        if (!isTeamAction(action) || !placeholder || placeholder.open) return;
        placeholderOpener = trigger?.isConnected ? trigger : null;
        placeholderHeading.textContent = action === 'create' ? 'Создание команды' : 'Поиск команды';
        placeholderOverflow = document.body.style.overflow;
        placeholder.showModal();
        document.body.style.overflow = 'hidden';
        placeholder.querySelector('[data-team-placeholder-close]')?.focus({ preventScroll: true });
    }

    function restorePlaceholderFocus() {
        document.body.style.overflow = placeholderOverflow;
        placeholderOpener?.focus({ preventScroll: true });
        placeholderOpener = null;
    }

    placeholder?.querySelectorAll('[data-team-placeholder-close]').forEach(button => {
        button.addEventListener('click', () => {
            placeholder.close();
            restorePlaceholderFocus();
        });
    });
    // Native Escape also emits 'close'.
    placeholder?.addEventListener('close', restorePlaceholderFocus);

    const gateHelp = mountModalHelpTooltip(gate, gateHelpTrigger, gateTooltip);

    function openGate(action, trigger) {
        if (!gate || gate.open) return;
        requestedAction = action;
        gateOpener = trigger;
        gateHeading.textContent = action === 'create' ? 'Создание команды' : 'Поиск команды';
        if (gateTooltip) {
            gateTooltip.textContent = action === 'create'
                ? 'Всего один простой шаг и мы вернем тебя к созданию команды.'
                : 'Всего один простой шаг и мы вернем тебя к поиску команды.';
        }
        gateHelp.hide();
        gateOverflow = document.body.style.overflow;
        gate.showModal();
        document.body.style.overflow = 'hidden';
        gate.querySelector('[data-team-gate-cancel]')?.focus({ preventScroll: true });
    }

    function cancelGate() {
        if (!gate?.open) return;
        gate.close();
        gateHelp.hide();
        // Restore synchronously for the explicit Cancel / X controls.
        // Native Escape is handled by the 'close' listener below.
        document.body.style.overflow = gateOverflow;
        gateOpener?.focus({ preventScroll: true });
        gateOpener = null;
        requestedAction = null;
    }

    gate?.querySelectorAll('[data-team-gate-cancel]').forEach(button => {
        button.addEventListener('click', cancelGate);
    });

    gate?.addEventListener('close', () => {
        gateHelp.hide();
        if (gateHandoff) {
            gateHandoff = false;
            return;
        }
        document.body.style.overflow = gateOverflow;
        gateOpener?.focus({ preventScroll: true });
        gateOpener = null;
        requestedAction = null;
    });

    gate?.querySelector('[data-team-gate-confirm]')?.addEventListener('click', () => {
        if (!gate.open || !isTeamAction(requestedAction)) return;
        const action = requestedAction;
        const trigger = gateOpener;
        resumeOpener = trigger;
        gateHandoff = true;
        gate.close();
        document.body.style.overflow = gateOverflow;
        // Existing onboarding logic owns the finish-registration modal.
        // No search/create mutation is queued or replayed.
        window.dispatchEvent(new CustomEvent('mskba:onboarding-request-action', {
            detail: { action, trigger },
        }));
        gateOpener = null;
        requestedAction = null;
    });

    root.querySelectorAll('[data-team-placeholder-action]').forEach(button => {
        button.addEventListener('click', () => {
            const action = button.dataset.teamPlaceholderAction;
            if (!isTeamAction(action)) return;
            if (document.querySelector('[data-onboarding-pending]')) {
                openGate(action, button);
            } else {
                openPlaceholder(action, button);
            }
        });
    });

    window.addEventListener('mskba:onboarding-completed', event => {
        const action = event.detail?.action;
        if (!isTeamAction(action)) return;
        // Only the onboarding module can claim successful server confirmation.
        // The demo action remains a non-mutating placeholder.
        const trigger = resumeOpener?.isConnected
            ? resumeOpener
            : root.querySelector('[data-team-placeholder-action="' + action + '"]');
        resumeOpener = null;
        openPlaceholder(action, trigger);
    });
    window.addEventListener('mskba:onboarding-continuation-cancelled', () => {
        resumeOpener = null;
    });
}
