// Private interval discovery; ordinary schedule data contains no request IDs.
const id = value => String(value ?? '');
const validId = value => typeof value === 'string' && value.length > 0 && value.length <= 128;
const validTime = value => typeof value === 'string' && Number.isFinite(Date.parse(value));
const isInteger = Number.isSafeInteger;

export function sameOriginPath(value, baseUrl) {
    if (typeof value !== 'string' || !value.trim()) throw new Error('Адрес недоступен');
    const base = new URL(baseUrl), url = new URL(value, base);
    if (!['http:', 'https:'].includes(url.protocol) || url.origin !== base.origin || url.username || url.password || url.hash || url.pathname.startsWith('//'))
        throw new Error('Недопустимый адрес');
    return url.pathname + url.search;
}

function normalizeRows(rows, key, map) {
    if (!Array.isArray(rows) || rows.length > 100) throw new Error('Некорректный список заявок');
    const seen = new Set();
    return rows.map(row => {
        if (!validId(row?.[key]) || seen.has(row[key]) || !validTime(row.starts_at) || !validTime(row.ends_at)
            || Date.parse(row.starts_at) >= Date.parse(row.ends_at)) throw new Error('Некорректный интервал заявки');
        seen.add(row[key]);
        return map(row);
    });
}

export function projectRequestContext(data, expected, baseUrl) {
    if (id(data?.venue_id) !== id(expected.venueId) || id(data?.court_id) !== id(expected.courtId)
        || data.date !== expected.date || data.start !== expected.start || data.end !== expected.end)
        throw new Error('Получены данные другого интервала');
    const timezone = data.timezone;
    if (typeof timezone !== 'string') throw new Error('Не указан часовой пояс');
    new Intl.DateTimeFormat('ru-RU', {timeZone:timezone});
    const path = value => sameOriginPath(value, baseUrl);
    const bookings = normalizeRows(data.bookings, 'booking_id', row => {
        if (row.court_id != null && expected.courtId != null && id(row.court_id) !== id(expected.courtId))
            throw new Error('Получены данные другого зала');
        const manager = row.manager === true, actions = {}, fallback = {};
        if (manager) for (const action of ['accept','reject','confirm','cancel']) {
            if (row.urls?.actions?.[action]) actions[action] = path(row.urls.actions[action]);
            if (typeof row.fallback_actions?.[action] === 'string') fallback[action] = row.fallback_actions[action];
        }
        const conversation = row.urls?.conversation?.index ? {index:path(row.urls.conversation.index)} : null;
        const canWrite = row.can_write_conversation === true && !!conversation && !!row.urls.conversation.store;
        if (canWrite) conversation.store = path(row.urls.conversation.store);
        return {booking_id:row.booking_id,court_id:row.court_id,scope:row.scope,starts_at:row.starts_at,ends_at:row.ends_at,
            status:row.status,status_label:row.status_label,channel:row.channel==='mskba'?'mskba':'unknown',manager,can_write_conversation:canWrite,
            fallback_actions:fallback,details_url:path(row.details_url),
            urls:{status:path(row.urls?.status),actions,conversation}};
    });
    const inquiries = normalizeRows(data.inquiries, 'inquiry_id', row => {
        if (expected.courtId != null && id(row.court_id) !== id(expected.courtId)) throw new Error('Получены данные другого зала');
        return {inquiry_id:row.inquiry_id,court_id:row.court_id,scope:row.scope,starts_at:row.starts_at,ends_at:row.ends_at,
            status:row.status,details_url:path(row.details_url)};
    });
    return {timezone,bookings,inquiries};
}

export async function loadRequestContext({endpoint, expected, baseUrl, fetcher = globalThis.fetch, signal}) {
    if (!isInteger(expected.start) || !isInteger(expected.end) || expected.start < 0 || expected.end > 1440
        || expected.start >= expected.end || !/^\d{4}-\d{2}-\d{2}$/.test(expected.date)) throw new Error('Некорректный интервал');
    const url = new URL(sameOriginPath(endpoint, baseUrl), baseUrl);
    url.searchParams.delete('court_id');
    if (expected.courtId != null && expected.courtId !== '') url.searchParams.set('court_id', String(expected.courtId));
    for (const key of ['date','start','end']) url.searchParams.set(key, String(expected[key]));
    const response = await fetcher(url, {credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'},signal});
    if (!response.ok) {
        const error = new Error(response.status === 403 ? 'Нет прав на просмотр заявок' : 'Не удалось получить заявки');
        error.status = response.status;
        throw error;
    }
    return projectRequestContext(await response.json(), expected, baseUrl);
}
