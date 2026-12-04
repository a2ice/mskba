// Use the actual sticky header and menu behavior; fixture actions never navigate or invoke system APIs.
import '../../themes/mskba_app/js/header.js';
import '../../themes/mskba_app/js/context-bar.js';

const root = document.querySelector('[data-unified-header-fixture]');
root?.addEventListener('click', event => {
    const action = event.target.closest('a, [data-context-placeholder], [data-context-help], [data-app-context-share]');
    if (!action) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    root.querySelector('[data-fixture-feedback]').textContent = 'Действие: ' + (action.getAttribute('aria-label') || action.textContent.trim());
}, true);
