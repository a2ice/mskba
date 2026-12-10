import QRCode from 'qrcode';

function syncFields(fields) {
    const kind = fields.querySelector('[data-invite-link-kind]');
    const unit = fields.querySelector('[data-invite-expiry-unit]');
    const wrap = fields.querySelector('[data-invite-expiry-amount]');
    const input = wrap.querySelector('input');
    const desc = fields.querySelector('[data-invite-link-description]');
    if (desc && kind) desc.textContent = kind.value === 'shared'
        ? 'Для нескольких человек. Каждый открывает собственное персональное приглашение.'
        : 'Для одного человека. После подтверждённого ответа ссылка закрепляется за одним аккаунтом.';
    const unlimited = unit.value === 'until_closed';
    wrap.hidden = unlimited;
    input.disabled = unlimited;
    input.required = !unlimited;
    input.max = unit.value === 'hours' ? 720 : 30;
    if (Number(input.value) > Number(input.max)) input.value = input.max;
    fields.querySelector('[data-invite-expiry-label]').textContent = unit.value === 'hours' ? 'Количество часов' : 'Количество дней';
}

async function paintQR(root) {
    const input = root.querySelector('[data-invite-result-url]');
    const canvas = root.querySelector('[data-invite-qr]');
    if (!input?.value || !canvas) return;
    try {
        await QRCode.toCanvas(canvas, input.value, {width: 256, margin: 3, errorCorrectionLevel: 'M'});
        canvas.hidden = false;
    } catch {
        canvas.hidden = true;
        const status = root.querySelector('[data-invite-result-status]');
        if (status) status.textContent = 'QR-код не удалось сформировать. Скопируйте ссылку.';
    }
}

async function copy(url, status) {
    if (!url) return;
    try {
        await navigator.clipboard.writeText(url);
        if (status) status.textContent = 'Ссылка скопирована.';
    } catch {
        if (status) status.textContent = 'Не удалось скопировать автоматически. Откройте QR-код и выделите ссылку вручную.';
    }
}

export function initInvitationLinks(scope = document) {
    scope.querySelectorAll('[data-invite-link-fields]').forEach(fields => {
        syncFields(fields);
        fields.addEventListener('change', () => syncFields(fields));
    });
    scope.querySelectorAll('[data-invite-link-result]').forEach(root => {
        if (!root.hidden) void paintQR(root);
        const input = root.querySelector('[data-invite-result-url]');
        const status = root.querySelector('[data-invite-result-status]');
        root.querySelector('[data-invite-copy]')?.addEventListener('click', () => void copy(input.value, status));
        const share = root.querySelector('[data-invite-share]');
        if (share && navigator.share) {
            share.hidden = false;
            share.addEventListener('click', async () => {
                try { await navigator.share({url: input.value}); }
                catch (error) { if (error.name !== 'AbortError' && status) status.textContent = 'Не удалось поделиться ссылкой.'; }
            });
        }
        input?.addEventListener('click', () => input.select());
    });
    scope.querySelectorAll('[data-invite-link-create]').forEach(form => {
        const setup = form.querySelector('[data-invite-link-setup]');
        const result = form.querySelector('[data-invite-link-result]');
        const submit = form.querySelector('[data-invite-create-submit]');
        const another = form.querySelector('[data-invite-create-another]');
        const error = form.querySelector('[data-invite-link-error]');
        another.addEventListener('click', () => {
            setup.hidden = false; result.hidden = true; another.hidden = true; submit.hidden = false;
            result.querySelector('[data-invite-result-url]').value = '';
            error.hidden = true;
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submit.disabled || submit.hidden) return;
            submit.disabled = true; error.hidden = true;
            try {
                const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin',
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: new FormData(form)});
                const data = await response.json();
                if (!response.ok || !data.url) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Не удалось создать ссылку.');
                result.querySelector('[data-invite-result-title]').textContent = data.type === 'shared' ? 'Общая ссылка создана' : 'Индивидуальная ссылка создана';
                result.querySelector('[data-invite-result-url]').value = data.url;
                result.querySelector('[data-invite-result-status]').textContent = '';
                setup.hidden = true; result.hidden = false; another.hidden = false; submit.hidden = true;
                await paintQR(result);
            } catch (reason) {
                error.textContent = reason.message || 'Не удалось создать ссылку.'; error.hidden = false;
            } finally { submit.disabled = false; }
        });
    });
    scope.querySelectorAll('[data-invite-link-record]').forEach(record => {
        const result = record.querySelector('[data-invite-link-result]');
        const toggle = record.querySelector('[data-invite-show-qr]');
        const status = record.querySelector('[data-invite-copy-status]');
        record.querySelector('[data-invite-copy-url]')?.addEventListener('click', event => void copy(event.currentTarget.dataset.inviteCopyUrl, status));
        toggle?.addEventListener('click', () => {
            result.hidden = !result.hidden; toggle.setAttribute('aria-expanded', String(!result.hidden));
            if (!result.hidden) void paintQR(result);
        });
    });
    scope.querySelectorAll('[data-invite-revoke]').forEach(form => form.addEventListener('submit', event => {
        if (!window.confirm('Отозвать ссылку и незавершённые приглашения по ней?')) event.preventDefault();
    }));
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => initInvitationLinks(), {once:true});
else initInvitationLinks();
