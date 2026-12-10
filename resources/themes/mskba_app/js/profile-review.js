// Drafts in moderation mode are never sent through the direct profile PATCH.
export function initProfileReview(form) {
    const apply = form.querySelector('[data-profile-change-request-open]')
        || form.closest('dialog')?.querySelector('[data-profile-change-request-open]');
    const dialog = document.querySelector('[data-profile-change-request-dialog]');
    const request = dialog?.querySelector('form');
    const summary = dialog?.querySelector('[data-profile-review-summary]');
    if (!apply || !dialog || !request || !summary) return;

    const fields = [...form.querySelectorAll('[data-inline-profile-field]')].map(node => ({
        name: node.dataset.fieldName,
        label: node.dataset.fieldLabel,
        saved: node.dataset.savedValue || '',
        input: node.querySelector('[data-inline-profile-input]'),
    })).filter(field => field.input);
    const value = field => field.input.value.trim();
    const dirty = field => value(field) !== field.saved;
    const gender = fields.find(field => field.name === 'gender');
    const reason = request.elements.namedItem('reason');
    let reasonEdited = reason?.hasAttribute('data-profile-review-reason-restored');
    reason?.addEventListener('input', () => { reasonEdited = true; });
    function display(field, raw) {
        if (!raw) return 'Не указано';
        if (field.input.tagName === 'SELECT') {
            return [...field.input.options].find(option => option.value === raw)?.textContent.trim() || raw;
        }
        if (field.input.type === 'date') return raw.split('-').reverse().join('.');
        return raw;
    }
    function refresh() {
        apply.disabled = !fields.some(dirty);
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!form.reportValidity() || !fields.some(dirty)) return;
        summary.replaceChildren();
        for (const field of fields) {
            const next = value(field);
            request.elements.namedItem(field.name).value = next;
            if (!dirty(field)) continue;
            const row = document.createElement('div');
            row.className = 'app-profile__review-row';
            const label = document.createElement('strong');
            label.textContent = field.label;
            const values = document.createElement('div');
            const before = document.createElement('span');
            before.className = 'app-profile__review-before';
            before.textContent = display(field, field.saved);
            const arrow = document.createElement('span');
            arrow.textContent = ' → ';
            arrow.setAttribute('aria-hidden', 'true');
            const after = document.createElement('span');
            after.className = 'app-profile__review-after';
            after.textContent = display(field, next);
            values.append(before, arrow, after);
            row.append(label, values);
            summary.append(row);
        }
        if (reason && !reasonEdited) {
            reason.value = gender && (gender.saved === 'female' || value(gender) === 'female')
                ? 'ошиблась, с кем не бывает'
                : 'ошибся, с кем не бывает';
        }
        dialog.showModal();
        dialog.querySelector('textarea')?.focus({preventScroll:true});
    });
    dialog.querySelectorAll('[data-profile-change-request-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', () => apply.focus({preventScroll:true}));
    request.addEventListener('submit', event => {
        if (!fields.some(dirty) || !request.reportValidity()) {
            event.preventDefault();
            return;
        }
        dialog.querySelector('button[type=submit]')?.setAttribute('disabled', '');
    });
    refresh();
}
