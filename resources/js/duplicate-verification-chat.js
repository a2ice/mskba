import '../css/duplicate-verification-chat.css';
import { subscribePrivate } from './realtime.js';

const labels = {
    pending: 'Ожидаем подтверждение',
    confirmed: 'Владение подтверждено',
    cancelled: 'Проверка отменена',
    exhausted: 'Попытки исчерпаны',
    expired: 'Срок подтверждения истёк',
    closed: 'Обсуждение завершено',
};
const active = new Map();

function attach(root) {
    if (active.has(root)) return;
    const history = root.querySelector('[data-duplicate-history]');
    const status = root.querySelector('[data-duplicate-status]');
    const secret = root.querySelector('[data-duplicate-secret]');
    const codePanel = root.querySelector('[data-duplicate-code]');
    const send = root.querySelector('[data-duplicate-send]');
    const confirm = root.querySelector('[data-duplicate-confirm]');
    const error = root.querySelector('[data-duplicate-error]');
    let busy = false;
    let queued = false;
    let first = true;
    let readable = false;
    let readBusy = false;
    let needsRead = true;
    let readRevision = 0;
    let signature = null;
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': root.dataset.csrf };
    const showError = text => { error.hidden = !text; error.textContent = text || ''; };
    const clear = () => {
        readable = false;
        secret.textContent = '';
        codePanel.hidden = true;
        history.replaceChildren();
        signature = null;
        send.hidden = true;
        confirm.hidden = true;
    };
    const acknowledge = async () => {
        if (!readable || !needsRead || readBusy || document.hidden || !document.hasFocus()) return;
        if (history.scrollHeight - history.scrollTop - history.clientHeight > 90) return;
        const revision = readRevision;
        readBusy = true;
        try {
            const response = await fetch(root.dataset.read, { method: 'PATCH', credentials: 'same-origin', headers });
            if (response.ok) {
                const data = await response.json();
                if (revision === readRevision) needsRead = false;
                document.dispatchEvent(new CustomEvent('notification:count-changed', { detail: { unread_count: data.unread_count } }));
            }
        } catch { /* Retry on the next refresh. */ }
        finally { readBusy = false; }
    };
    const refresh = async () => {
        if (!root.isConnected || document.hidden) return;
        if (busy) { queued = true; return; }
        busy = true;
        try {
            const response = await fetch(root.dataset.state, { credentials: 'same-origin', cache: 'no-store', headers });
            if (response.status === 401 || response.status === 403 || response.status === 404) {
                clear();
                status.textContent = 'Доступ к обсуждению недоступен.';
                return;
            }
            if (!response.ok) throw new Error('Не удалось обновить обсуждение.');
            const data = await response.json();
            if (!root.isConnected) return;
            readable = true;
            status.textContent = labels[data.status] || 'Обсуждение';
            secret.textContent = data.code || '';
            codePanel.hidden = !data.code;
            send.hidden = !data.can_send;
            confirm.hidden = !data.can_confirm;
            if (!data.can_confirm) confirm.reset();
            const nextSignature = JSON.stringify(data.entries.map(row => row.id));
            if (signature !== nextSignature) {
                signature = nextSignature;
                needsRead = true;
                readRevision++;
                const nearBottom = first || history.scrollHeight - history.scrollTop - history.clientHeight < 90;
                const top = history.scrollTop;
                const fragment = document.createDocumentFragment();
                for (const entry of data.entries) {
                    const article = document.createElement('article');
                    article.className = 'app-messages__bubble ' + (entry.system ? 'app-messages__bubble--system' : (entry.own ? 'app-messages__bubble--outgoing' : 'app-messages__bubble--incoming'));
                    const author = document.createElement('strong');
                    author.textContent = entry.sender;
                    const body = document.createElement('p');
                    body.style.whiteSpace = 'pre-wrap';
                    body.style.overflowWrap = 'anywhere';
                    body.textContent = entry.text;
                    const time = document.createElement('time');
                    time.dateTime = entry.at;
                    time.textContent = new Date(entry.at).toLocaleString('ru-RU', { dateStyle: 'short', timeStyle: 'short' });
                    article.append(author, body, time);
                    fragment.append(article);
                }
                history.replaceChildren(fragment);
                history.scrollTop = nearBottom ? history.scrollHeight : top;
            }
            first = false;
            void acknowledge();
        } catch {
            // Never retain an expired/unreachable secret in the client.
            secret.textContent = '';
            codePanel.hidden = true;
            showError('Не удалось обновить обсуждение. Повторим при восстановлении связи.');
        } finally {
            busy = false;
            if (queued) { queued = false; void refresh(); }
        }
    };
    const post = async (form, url, key) => {
        const input = form.elements.namedItem(key);
        const button = form.querySelector('button');
        const value = input.value.trim();
        if (!value || button.disabled) return;
        button.disabled = true;
        showError('');
        if (key === 'code') input.value = '';
        try {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { ...headers, 'Content-Type': 'application/json' },
                body: JSON.stringify({ [key]: value }),
            });
            if (!response.ok) throw new Error(response.status === 429 ? 'Слишком много попыток. Повтори позже.' : 'Не удалось отправить. Проверь доступ и введённые данные.');
            const data = await response.json();
            if (key === 'code' && !data.confirmed) showError('Код неверный или больше не действует.');
            else form.reset();
            await refresh();
        } catch (exception) { showError(exception.message); }
        finally { button.disabled = false; }
    };
    send.addEventListener('submit', event => { event.preventDefault(); void post(send, root.dataset.send, 'body'); });
    confirm.addEventListener('submit', event => { event.preventDefault(); void post(confirm, root.dataset.confirm, 'code'); });
    history.addEventListener('scroll', acknowledge, { passive: true });
    const onResume = () => {
        if (document.hidden) {
            secret.textContent = '';
            codePanel.hidden = true;
        } else {
            void refresh();
        }
    };
    const unsubscribe = subscribePrivate(root.dataset.channel, '.conversation.changed', () => { needsRead = true; readRevision++; void refresh(); });
    window.addEventListener('focus', onResume);
    window.addEventListener('mskba:realtime-state', onResume);
    document.addEventListener('visibilitychange', onResume);
    const interval = window.setInterval(onResume, 15000);
    active.set(root, () => {
        unsubscribe();
        window.clearInterval(interval);
        window.removeEventListener('focus', onResume);
        window.removeEventListener('mskba:realtime-state', onResume);
        document.removeEventListener('visibilitychange', onResume);
        history.removeEventListener('scroll', acknowledge);
        clear();
    });
    void refresh();
}

const mount = () => {
    for (const [root, dispose] of active) {
        if (!root.isConnected) { dispose(); active.delete(root); }
    }
    document.querySelectorAll('[data-duplicate-chat]').forEach(attach);
};
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
else mount();
document.addEventListener('livewire:navigated', mount);
window.addEventListener('pageshow', mount);
window.addEventListener('pagehide', () => { for (const dispose of active.values()) dispose(); active.clear(); });
