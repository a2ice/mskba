import { clockMinutes, scheduleDates } from './calendar.js';

const statuses = new Set(['available', 'booked', 'requestable', 'unknown', 'unavailable']);
const finiteInteger = value => Number.isSafeInteger(value) && value >= 0;
const text = value => typeof value === 'string' ? value : '';
const count = value => finiteInteger(value) ? value : null;

// Only the existing public event contract is exposed to the grid. Private event
// summaries, renter identity, internal notes and booking URLs are not copied.
function publicEvent(event) {
    if (event?.public !== true) return null;
    return {
        title: text(event.title), description: text(event.description), type: text(event.type),
        status: text(event.status), url: text(event.url),
        confirmedCount: count(event.confirmed_count), maxParticipants: count(event.max_participants),
        canJoin: event.participation?.can_join === true,
        canTentative: event.participation?.can_tentative === true,
        participationState: text(event.participation?.state),
    };
}

export function projectPublicDay(payload, expectedDate, expectedCourtId, expectedScope = null, expectedTimezone = null) {
    if (payload?.date !== expectedDate || String(payload.venue_court_id) !== String(expectedCourtId)
        || (expectedScope !== null && payload.scope !== expectedScope)
        || (expectedTimezone !== null && payload.timezone !== expectedTimezone)
        || !Number.isInteger(payload.step_minutes) || payload.step_minutes < 1
        || 1440 % payload.step_minutes !== 0 || !Array.isArray(payload.slots)) {
        throw new Error('Invalid public schedule response');
    }
    const step = payload.step_minutes;
    const stale = payload.stale === true || ['failed', 'updating'].includes(payload.refresh_state);
    const slots = new Map();
    for (const raw of payload.slots) {
        const start = clockMinutes(raw.starts_at);
        const end = raw.ends_at === '00:00' && start > 0 ? 1440 : clockMinutes(raw.ends_at);
        if (start % step !== 0 || end - start !== step || slots.has(start)) throw new Error('Invalid slot geometry');
        const status = statuses.has(raw.status) ? raw.status : 'unknown';
        const cellStale = payload.freshness_mode==='interval' ? raw.stale!==false : stale;
        const event = status === 'booked' ? publicEvent(raw.booking_group?.event) : null;
        const key = status === 'booked' ? text(raw.booking_group?.key) : '';
        const price = finiteInteger(raw.price_minor) ? raw.price_minor : null;
        slots.set(start, {
            date: expectedDate, start, end, status, stale:cellStale, priceMinor: price,
            selectable: !cellStale && raw.selectable === true && ['available', 'requestable'].includes(status),
            inquiryAllowed: raw.inquiry_allowed === true && ['available','requestable','unknown'].includes(raw.status),
            groupKey: key ? expectedDate + ':' + key : null, event,
        });
    }
    return {
        date: expectedDate, courtId: expectedCourtId, scope: payload.scope ?? 'whole', courtName: text(payload.venue_court_name),
        step, minimum: count(payload.minimum_minutes), maximum: count(payload.maximum_minutes),
        bookingEnabled: payload.booking_enabled === true, pricePreviewEnabled: payload.price_preview_enabled === true,
        stale, refreshState: text(payload.refresh_state), slots,
    };
}
export function cellCategory(slot) {
    if (!slot) return 'unknown';
    if (slot.status === 'booked') return 'busy';
    if (slot.stale) return 'unknown';
    return slot.status === 'available' ? 'free' : slot.status === 'requestable' ? 'request'
        : slot.status === 'unavailable' ? 'closed' : 'unknown';
}
export const isJoinable = slot => slot?.status === 'booked' && slot.event?.canJoin === true;
export function matchesVisibility(slot, filter) {
    return filter === 'all' || (filter === 'clarify' ? slot?.inquiryAllowed === true : filter === 'join' ? isJoinable(slot) : cellCategory(slot) === filter);
}
export function cellAt(day, row) {
    // Different steps/missing coverage must never be shown as free.
    if (!day || day.step !== row.end - row.start) return null;
    return day.slots.get(row.start) || null;
}

// Keep the existing nine-day public server horizon. A failed day stays unknown,
// rather than turning a failed request into an empty/free calendar.
export async function loadPublicDays({ dayUrl, courtId, dateRange, signal, pricePreviewOnly = false, scope = null, timezone = null, fetcher = globalThis.fetch, baseUrl = globalThis.location?.href }) {
    const dates = scheduleDates(dateRange, 9);
    const endpoint = new URL(dayUrl, baseUrl);
    const origin = new URL(baseUrl).origin;
    if (endpoint.origin !== origin || !['http:', 'https:'].includes(endpoint.protocol)) throw new Error('Invalid schedule endpoint');
    const days = new Map(), errors = new Map();
    let next = 0;
    async function worker() {
        while (next < dates.length) {
            if (signal?.aborted) throw signal.reason;
            const date = dates[next++];
            const url = new URL(endpoint);
            url.searchParams.set('date', date);
            url.searchParams.set('venue_court_id', String(courtId));
            if (pricePreviewOnly) url.searchParams.set('price_preview_only', '1');
            if (scope !== null) url.searchParams.set('scope', scope);
            try {
                const response = await fetcher(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                days.set(date, projectPublicDay(await response.json(), date, courtId, scope, timezone));
            } catch (error) {
                if (signal?.aborted) throw signal.reason ?? error;
                errors.set(date, 'Не удалось загрузить расписание');
            }
        }
    }
    await Promise.all([worker(), worker()]);
    return {days, errors};
}
