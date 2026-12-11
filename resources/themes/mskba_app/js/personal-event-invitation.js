// Addressed event invitations use the same endpoint as the HTML form.
const busy = new WeakSet();

function notify(message, failed = false, dialog = null) {
    window.dispatchEvent(new CustomEvent('mskba:action-toast', {
        detail: {message, failed, ...(dialog?.open ? {dialog} : {})},
    }));
}

function failureMessage(status, data) {
    const validation = Object.values(data?.errors || {}).flat().find(value => typeof value === 'string');
    if (status === 422 && validation) return validation;
    if (status === 401 || status === 419) return 'Сессия истекла. Обновите страницу и войдите снова.';
    if (status === 403 || status === 404) return 'Отправка приглашения этому пользователю сейчас недоступна.';
    if (status === 409) return /[а-яё]/i.test(data?.message || '') ? data.message : 'Приглашение уже отправлено или условия мероприятия изменились.';
    if (status === 429) return 'Слишком много запросов. Попробуйте позже.';
    return 'Не удалось отправить приглашение. Проверьте отправленные приглашения перед повторной попыткой.';
}

document.addEventListener('submit', async event => {
    const form = event.target.closest('form[data-personal-event-invite]');
    if (!form || event.defaultPrevented) return;
    event.preventDefault();
    if (busy.has(form)) return;
    const submit = form.querySelector('[data-entity-predictive-submit]');
    const input = form.querySelector('[data-entity-predictive-input]');
    const selected = form.querySelector('[data-entity-predictive-value]');
    if (!submit || submit.disabled || !selected?.value) return;

    const dialog = form.closest('dialog');
    const payload = new FormData(form);
    const enabled = [...form.querySelectorAll('input, select, button')].filter(control => !control.disabled);
    const label = submit.textContent;
    busy.add(form);
    enabled.forEach(control => { control.disabled = true; });
    submit.setAttribute('aria-busy', 'true');
    submit.textContent = 'Отправляем…';

    let sent = false;
    let message;
    try {
        const response = await fetch(form.action, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            body: payload,
        });
        const data = await response.json().catch(() => null);
        if (response.status !== 201 || typeof data?.invitation_id !== 'string') {
            throw new Error(failureMessage(response.status, data));
        }
        sent = true;
        message = data.message || 'Приглашение отправлено.';
    } catch (error) {
        message = error instanceof TypeError
            ? 'Не удалось подтвердить отправку. Проверьте отправленные приглашения перед повторной попыткой.'
            : error.message || 'Не удалось отправить приглашение.';
    } finally {
        enabled.forEach(control => { control.disabled = false; });
        submit.removeAttribute('aria-busy');
        submit.textContent = label;
        busy.delete(form);
    }

    if (sent) {
        if (input) {
            input.value = '';
            input.dispatchEvent(new Event('input', {bubbles: true}));
        }
        submit.disabled = true;
        if (dialog?.open) dialog.close();
        document.dispatchEvent(new CustomEvent('mskba:invitation-sent'));
        notify(message);
    } else {
        notify(message, true, dialog);
    }
});
