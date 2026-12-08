// Independent client for the manager's booking drawer. Laravel remains authoritative.
const candidates = new Map([['requested', ['accept', 'reject']], ['held', ['confirm', 'cancel']], ['confirmed', ['cancel']]]);
const labels = {accept:'Принять заявку', reject:'Отклонить заявку', confirm:'Подтвердить аренду', cancel:'Отменить аренду'};
const reasons = {BOOKING_FORBIDDEN:'Нет полномочий', EXTERNAL_HOLD_REQUIRED:'Сначала подтвердите внешний резерв', STATUS_NOT_REQUESTED:'Заявка уже рассмотрена', STATUS_NOT_HELD:'Нет действующего резерва', HOLD_EXPIRED:'Срок удержания истёк', PAYMENT_NOT_CONFIRMED:'Не подтверждена оплата', CANCELLATION_UNAVAILABLE:'Отмена недоступна', PROPOSAL_NOT_ACCEPTED:'Сначала клиент должен принять предложение'};
const versionValid = value => Number.isSafeInteger(value) && value >= 1;
const uuidValid = value => typeof value === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(value);

export function bookingActions(details, {manager = false} = {}) {
    if (!manager || !details) return [];
    return (candidates.get(details.status) || []).map(action => {
        const state = details.actions?.[action], allowed = state?.allowed === true;
        return {action, label:labels[action], allowed, reason:allowed ? null : reasons[state?.reason] || 'Действие недоступно',
            destructive:action === 'reject' || action === 'cancel',
            warning:action === 'cancel' && details.status === 'confirmed'
                ? 'Отмена может отменить связанное мероприятие и его игры. Проверьте последствия и условия аренды.' : null};
    });
}

export class BookingRequestError extends Error {
    constructor(message, {status = 0, code = null, uncertain = false} = {}) {
        super(message); this.name = 'BookingRequestError'; this.status = status; this.code = code; this.uncertain = uncertain;
    }
}

export function createBookingDrawerClient({bookingId, urls, csrf, baseUrl, fetcher = globalThis.fetch, uuid = () => globalThis.crypto.randomUUID()}) {
    if (typeof bookingId !== 'string' || !bookingId) throw new Error('Не указана аренда');
    // URLs and manager/write capabilities must come from an individually authorized server projection.
    const commands = new WeakSet(), messages = new WeakSet();
    const endpoint = value => {
        if (typeof value !== 'string' || !value.trim()) throw new Error('Адрес действия недоступен');
        const base = new URL(baseUrl), url = new URL(value, base);
        if (!['http:', 'https:'].includes(url.protocol) || url.origin !== base.origin || url.username || url.password || url.hash)
            throw new Error('Недопустимый адрес действия');
        return url;
    };
    const validate = data => {
        if (data?.booking_id !== bookingId || !versionValid(data.version) || typeof data.status !== 'string')
            throw new Error('Некорректные данные аренды');
        return data;
    };
    const newKey = () => { const key = uuid(); if (!uuidValid(key)) throw new Error('Некорректный идентификатор операции'); return key; };
    async function request(value, {method = 'GET', body, key, signal} = {}) {
        const url = endpoint(value), headers = {Accept:'application/json'}, mutation = method === 'POST';
        if (mutation) {
            if (typeof csrf !== 'string' || !csrf) throw new Error('Сессия устарела. Обновите страницу.');
            Object.assign(headers, {'Content-Type':'application/json', 'X-CSRF-TOKEN':csrf});
            if (key) headers['Idempotency-Key'] = key;
        }
        let response, data;
        try { response = await fetcher(url, {method, headers, credentials:'same-origin', cache:'no-store', redirect:'error', signal,
            ...(body === undefined ? {} : {body:JSON.stringify(body)})}); }
        catch (error) { if (!mutation && signal?.aborted) throw error; throw new BookingRequestError('Нет ответа сервера', {uncertain:mutation}); }
        try { data = await response.json(); }
        catch { throw new BookingRequestError('Некорректный ответ сервера', {status:response.status, uncertain:mutation && (response.ok || response.status >= 500)}); }
        if (!response.ok) {
            const message = ({401:'Необходимо войти в аккаунт',403:'Недостаточно прав',409:'Состояние аренды изменилось. Обновите данные.',419:'Сессия устарела',422:'Проверьте введённые данные',429:'Слишком много запросов'})[response.status] || 'Действие не выполнено';
            throw new BookingRequestError(message, {status:response.status, code:typeof data?.code === 'string' ? data.code : null, uncertain:mutation && response.status >= 500});
        }
        return data;
    }
    return {
        load:async ({signal} = {}) => validate(await request(urls.status, {signal})),
        prepare(details, action, {manager = false, reason = ''} = {}) {
            validate(details);
            if (!bookingActions(details, {manager}).some(item => item.action === action && item.allowed)) throw new Error('Действие недоступно. Обновите заявку.');
            const destructive = ['reject', 'cancel'].includes(action), value = typeof reason === 'string' ? reason.trim() : '';
            if (destructive && (!value || Array.from(value).length > 2000)) throw new Error('Укажите причину (до 2000 символов)');
            endpoint(urls.actions?.[action]);
            const command = Object.freeze({action, key:newKey(), body:Object.freeze({version:details.version, ...(destructive ? {reason:value} : {})})});
            commands.add(command); return command;
        },
        // Never retry automatically. On uncertain outcome refresh first; retain the exact key for an explicit retry.
        async execute(command) {
            if (!commands.has(command)) throw new Error('Некорректная команда аренды');
            const result = await request(urls.actions[command.action], {method:'POST', body:command.body, key:command.key});
            try { return validate(result); } catch { throw new BookingRequestError('Результат операции требует повторной проверки', {uncertain:true}); }
        },
        async loadConversation({signal, beforeId} = {}) {
            const url = endpoint(urls.conversation?.index);
            if (beforeId !== undefined) {
                if (!Number.isSafeInteger(beforeId) || beforeId < 1) throw new Error('Некорректная страница переписки');
                url.searchParams.set('before_id', String(beforeId));
            }
            const data = await request(url.href, {signal});
            if (!Array.isArray(data?.messages)) throw new Error('Некорректный ответ переписки');
            return data;
        },
        prepareMessage(body, {canWrite = false} = {}) {
            if (!canWrite) throw new Error('Переписка недоступна для записи');
            endpoint(urls.conversation?.store);
            const value = typeof body === 'string' ? body.trim() : '';
            if (!value || Array.from(value).length > 4000) throw new Error('Введите сообщение (до 4000 символов)');
            const message = Object.freeze({client_id:newKey(), body:value});
            messages.add(message); return message;
        },
        async sendMessage(message) {
            if (!messages.has(message)) throw new Error('Некорректное сообщение');
            const data = await request(urls.conversation.store, {method:'POST', body:message});
            if (typeof data?.message_id !== 'string') throw new BookingRequestError('Результат отправки требует проверки', {uncertain:true});
            return data;
        },
    };
}
