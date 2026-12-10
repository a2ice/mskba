import { subscribePrivate } from './realtime.js';
import { initInvitationLinks } from './event-invitation-links.js';
import { initInvitationRowHighlight } from './invitation-row-highlight.js';

const labels = {
    joined: 'Вступил', accepted: 'Принял', declined: 'Отклонил', revoked: 'Отозвано',
    expired: 'Истекло', interested: 'Подумает', existing_participant: 'Уже участник',
    existing_invitation: 'Есть приглашение', identified: 'Авторизован', registered: 'Зарегистрировался',
    onboarding: 'Вход / регистрация', pending: 'Ожидает ответа', viewed: 'Просмотр',
};
const headings = {visits: 'История переходов', invitations: 'Персональные приглашения', joined: 'Вступившие участники'};
const format = new Intl.DateTimeFormat('ru-RU', {day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit', timeZone:'Europe/Moscow'});

function date(value) {
    if (!value) return '—';
    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime()) ? '—' : format.format(parsed);
}

async function json(url) {
    const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
    if (!response.ok) {
        const error = new Error('Не удалось обновить историю.');
        error.status = response.status;
        throw error;
    }
    return response.json();
}

function cell(row, value) {
    const td = document.createElement('td');
    td.textContent = value ?? '—';
    row.append(td);
    return td;
}

function init(root) {
    const lists = root.querySelector('[data-invitation-workspace-lists]');
    const rowHighlight = initInvitationRowHighlight(root, lists);
    const status = root.querySelector('[data-invitation-workspace-status]');
    const readOnly = root.querySelector('[data-invitation-readonly]');
    const composer = root.querySelector('[data-invitation-workspace-composer]');
    const open = new Map();
    const requests = new WeakMap();
    let version = 0, pending = false, running = false, timer, lastHtml = null, stopped = false;
    const card = key => Array.from(lists.querySelectorAll('[data-invite-record-key]')).find(el => el.dataset.inviteRecordKey === key);

    function setExpanded(record, filter) {
        record.querySelector('[data-invite-history]').hidden = !filter;
        record.querySelectorAll('[data-history-filter]').forEach(button => button.setAttribute('aria-expanded', String(button.dataset.historyFilter === filter)));
    }

    async function load(key) {
        const selection = open.get(key), record = card(key);
        if (!selection || !record) return;
        const panel = record.querySelector('[data-invite-history]');
        const marker = {};
        requests.set(panel, marker);
        const current = () => panel.isConnected && requests.get(panel) === marker && open.get(key) === selection;
        panel.querySelector('[data-history-heading]').textContent = headings[selection.filter];
        const message = panel.querySelector('[data-history-status]');
        message.textContent = 'Обновление…';
        const url = new URL(panel.dataset.historyUrl, location.href);
        url.searchParams.set('filter', selection.filter);
        url.searchParams.set('page', selection.page);
        try {
            const data = await json(url);
            if (!current()) return;
            if (data.page > data.last_page) {
                open.set(key, {...selection, page: Math.max(1,data.last_page)});
                return load(key);
            }
            const rows = panel.querySelector('[data-history-rows]');
            rows.replaceChildren();
            data.rows.forEach((item, index) => {
                const tr = document.createElement('tr');
                cell(tr, (data.page - 1) * 25 + index + 1);
                const keyCell = cell(tr, item.key ? item.key.slice(0,8)+'…' : '—');
                if (item.key) {
                    const button = document.createElement('button');
                    button.type = 'button'; button.className = 'event-invite-history__key';
                    button.textContent = item.key.slice(0,8)+'…'; button.title = item.key;
                    button.setAttribute('aria-label', 'Ключ: '+item.key);
                    button.addEventListener('click', () => {
                        button.textContent = button.textContent === item.key ? item.key : item.key.slice(0,8)+'…';
                    });
                    keyCell.replaceChildren(button);
                }
                cell(tr, date(item.visited_at));
                cell(tr, date(item.issued_at));
                cell(tr, item.username || '—');
                const stage = cell(tr, labels[item.status] || '—');
                stage.dataset.historyStage = item.status;
                const stages = [['Начало входа',item.started_at],['Регистрация',item.registered_at],['Авторизация',item.identified_at]]
                    .filter(([,value]) => value).map(([name,value]) => name+': '+date(value));
                if (stages.length) stage.title = stages.join('\n');
                cell(tr, date(item.responded_at));
                rows.append(tr);
            });
            for (const [filter,count] of Object.entries(data.counts)) {
                const button = record.querySelector('[data-history-filter="'+filter+'"] strong');
                if (button) button.textContent = count;
            }
            panel.querySelector('[data-history-prev]').disabled = data.page <= 1;
            panel.querySelector('[data-history-next]').disabled = data.page >= data.last_page;
            panel.querySelector('[data-history-page]').textContent = data.page+' / '+data.last_page;
            message.textContent = data.total ? '' : 'Записей пока нет.';
        } catch (error) {
            if (!current()) return;
            panel.querySelector('[data-history-rows]').replaceChildren();
            message.textContent = error.status === 403 || error.status === 404 ? 'История недоступна.' : error.message;
        }
    }

    root.addEventListener('click', event => {
        const button = event.target.closest('button');
        const record = button?.closest('[data-invite-record-key]');
        if (!record) return;
        const key = record.dataset.inviteRecordKey;
        const old = open.get(key);
        if (button.hasAttribute('data-history-filter')) {
            const filter = button.dataset.historyFilter;
            if (old?.filter === filter) {
                open.delete(key); setExpanded(record, null);
            } else {
                open.set(key,{filter,page:1}); setExpanded(record,filter); void load(key);
            }
        } else if (button.hasAttribute('data-history-close')) {
            open.delete(key); setExpanded(record,null);
        } else if (old && (button.hasAttribute('data-history-prev') || button.hasAttribute('data-history-next'))) {
            open.set(key,{...old,page:Math.max(1,old.page+(button.hasAttribute('data-history-next')?1:-1))});
            void load(key);
        }
    });

    async function refresh() {
        if (stopped || document.hidden) return;
        if (running) { pending = true; return; }
        running = true;
        const requestVersion = ++version;
        try {
            const url = new URL(root.dataset.invitationWorkspaceUrl,location.href);
            const current = new URL(location.href);
            for (const key of ['page','shared_page','individual_page','query']) {
                if (current.searchParams.has(key)) url.searchParams.set(key,current.searchParams.get(key));
            }
            url.searchParams.set('workspace_state','1');
            const data = await json(url);
            if (stopped || requestVersion !== version) return;
            readOnly.hidden = !!data.can_create;
            if (composer) composer.hidden = !data.can_create;
            else if (data.can_create) {
                readOnly.hidden = false;
                const reload = document.createElement('a');
                reload.href = location.href; reload.textContent = 'Обновить страницу';
                readOnly.replaceChildren('Создание приглашений снова доступно. ', reload);
            } else {
                readOnly.textContent = 'Создание приглашений сейчас недоступно. История сохранена.';
            }
            // Do not replace active QR dialogs or filters on every heartbeat.
            if (lastHtml !== data.html) {
                const qr = [...lists.querySelectorAll('[data-invite-show-qr][aria-expanded="true"]')]
                    .map(el => el.closest('[data-invite-record-key]')?.dataset.inviteRecordKey).filter(Boolean);
                const active = document.activeElement?.closest('[data-invite-record-key]');
                const focusKey = active?.dataset.inviteRecordKey;
                const focusFilter = document.activeElement?.dataset.historyFilter;
                const template = document.createElement('template');
                template.innerHTML = data.html;
                lists.replaceChildren(template.content);
                rowHighlight.sync();
                lastHtml = data.html;
                initInvitationLinks(lists);
                for (const [key,selection] of open) {
                    const record = card(key);
                    if (record) setExpanded(record,selection.filter);
                    else open.delete(key);
                }
                for (const key of qr) card(key)?.querySelector('[data-invite-show-qr]')?.click();
                if (focusKey && focusFilter) card(focusKey)?.querySelector('[data-history-filter="'+focusFilter+'"]')?.focus({preventScroll:true});
            }
            status.textContent = '';
            // Bound concurrent requests when multiple histories are open.
            for (const key of open.keys()) {
                if (stopped) break;
                await load(key);
            }
        } catch (error) {
            if (error.status === 403 || error.status === 404 || error.status === 401) {
                stopped = true;
                lists.replaceChildren(); open.clear();
                if (composer) composer.hidden = true;
                status.textContent = 'Доступ к приглашениям прекращён.';
            } else {
                status.textContent = 'Не удалось обновить данные. Будет повторная попытка.';
            }
        } finally {
            running = false;
            if (pending) { pending = false; schedule(); }
        }
    }

    function schedule() {
        if (stopped) return;
        clearTimeout(timer);
        timer = setTimeout(() => void refresh(), 450);
    }
    const unsubscribe = subscribePrivate(root.dataset.invitationHistoryChannel,'.invitation.history.changed',schedule);
    document.addEventListener('mskba:invitation-revoked',schedule);
    document.addEventListener('mskba:invitation-sent',schedule);
    const onState = event => { if (event.detail.state === 'connected') schedule(); };
    const onVisible = () => { if (!document.hidden) schedule(); };
    window.addEventListener('mskba:realtime-state',onState);
    document.addEventListener('visibilitychange',onVisible);
    const fallback = setInterval(schedule,30000);
    window.addEventListener('pagehide',() => {
        stopped = true; clearTimeout(timer); clearInterval(fallback); unsubscribe(); rowHighlight.dispose();
        document.removeEventListener('mskba:invitation-revoked',schedule);
        document.removeEventListener('mskba:invitation-sent',schedule);
        window.removeEventListener('mskba:realtime-state',onState);
        document.removeEventListener('visibilitychange',onVisible);
    },{once:true});
    schedule();
}

function start() {
    document.querySelectorAll('[data-invitation-history-channel]').forEach(init);
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true});
else start();
