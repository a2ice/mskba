// UTC fields represent calendar dates only, not the user's device timezone.
const MINUTE = 60000;
const DAY = 86400000;
const dateOf = value => value.toISOString().slice(0, 10);
const clockOf = value => value.toISOString().slice(11, 16);
export const addDays = (date, count) => dateOf(new Date(Date.parse(date + 'T00:00:00Z') + count * DAY));
export function rentalDefaults(now, lead, step, timezone) {
    if (!timezone) throw new Error('Missing portal timezone');
    const format = new Intl.DateTimeFormat('en-GB', {timeZone:timezone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
    const wall = timestamp => {
        const parts = Object.fromEntries(format.formatToParts(new Date(timestamp)).map(p=>[p.type,p.value]));
        return new Date(Date.UTC(+parts.year,+parts.month-1,+parts.day,+parts.hour,+parts.minute));
    };
    const today = dateOf(wall(now));
    const earliest = wall(Math.ceil((now + (Math.max(0, lead) + 10) * MINUTE)/MINUTE)*MINUTE);
    const crossesDay = dateOf(wall(now + Math.max(1, step) * MINUTE)) !== today || dateOf(earliest) !== today;
    const date = crossesDay ? addDays(today, 1) : today;
    return {today, date, time: crossesDay ? '00:00' : clockOf(earliest), maxDate: addDays(today, 8)};
}
// The whole horizon can be browsed in bounded, explicit nine-day requests.
export function searchHorizon(courts, fallback) {
    return courts.reduce((max,court)=>typeof court.calendarMaxDate==='string'
        && /^\d{4}-\d{2}-\d{2}$/.test(court.calendarMaxDate)
        && court.calendarMaxDate>max ? court.calendarMaxDate : max, fallback);
}
export function searchCourtRange(court, criteria, fallback) {
    const max=court.calendarMaxDate||fallback;
    if(criteria.from>max)return null;
    return criteria.to>max ? {...criteria,to:max,toTime:'23:59'} : criteria;
}
const minute = time => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5));
const endMinute = time => time === '00:00' ? 1440 : minute(time);
const upperMinute = time => time === '23:59' ? 1440 : minute(time);
export function rangeSlots(data, range) {
    if (data.date < range.from || data.date > range.to) return [];
    const lo = data.date === range.from ? minute(range.fromTime) : 0;
    const hi = data.date === range.to ? upperMinute(range.toTime) : 1440;
    return data.slots.filter(slot => minute(slot.starts_at) >= lo && endMinute(slot.ends_at) <= hi);
}
export function eligibleRuns(data, range) {
    const slots = rangeSlots(data, range);
    const groups = [];
    let run = [];
    const flush = () => {
        if ((data.booking_enabled || data.price_preview_enabled) && (data.freshness_mode==='interval'||!data.stale) && run.length * data.step_minutes >= data.minimum_minutes
            && data.maximum_minutes >= data.minimum_minutes) groups.push(...run);
        run = [];
    };
    for (const slot of slots) {
        if (!slot.selectable || (data.freshness_mode==='interval'&&slot.stale!==false) || !(['available','requestable'].includes(slot.status) || (data.price_preview_enabled === true && slot.status === 'unknown'))) { flush(); continue; }
        if (run.length && run.at(-1).ends_at !== slot.starts_at) flush();
        run.push(slot);
    }
    flush();
    return groups;
}
// A question may span confirmed free and explicitly inquiry-eligible
// cells. Never infer inquiry permission from missing or closed slots.
export function eligibleInquiryRuns(data, range) {
    if (!data.booking_enabled || data.price_preview_only || data.maximum_minutes < data.minimum_minutes) return [];
    const result=[];
    let run=[];
    const fresh=slot=>data.freshness_mode==='interval' ? slot.stale===false : !data.stale&&!['failed','updating'].includes(data.refresh_state);
    const ordinary=slot=>slot.selectable===true&&fresh(slot)&&['available','requestable'].includes(slot.status);
    const inquiry=slot=>slot.inquiry_allowed===true&&['unknown','available','requestable'].includes(slot.status);
    const flush=()=>{
        if(run.length*data.step_minutes>=data.minimum_minutes && run.some(slot=>inquiry(slot)&&(!ordinary(slot)||slot.status==='requestable')))result.push(...run);
        run=[];
    };
    for(const slot of rangeSlots(data,range)){
        if(!ordinary(slot)&&!inquiry(slot)){flush();continue;}
        if(run.length&&run.at(-1).ends_at!==slot.starts_at)flush();
        run.push(slot);
    }
    flush();
    return result;
}
function prime(date, slot) {
    const weekend = [0, 6].includes(new Date(date + 'T00:00:00Z').getUTCDay());
    const from = weekend ? 600 : 1080, to = weekend ? 1260 : 1320;
    return minute(slot.starts_at) < to && endMinute(slot.ends_at) > from;
}
export function summarizeRental(days, range, incomplete = false) {
    const canClarify=days.some(day=>eligibleInquiryRuns(day,range).length>0);
    if (days.some(day => day.occupancy_requires_confirmation)) {
        return (canClarify || days.some(day => eligibleRuns(day, range).length))
            ? 'Можно отправить запрос на подходящее время. Занятость уточняется, время не резервируется.'
            : 'На выбранное время пока нет подходящих интервалов для запроса.';
    }
    let known = 0, available = 0, primeKnown = 0, primeFree = 0, nightFree = 0, unknown = false, booked = 0;
    for (const day of days) {
        const eligible = new Set(eligibleRuns(day, range));
        unknown ||= Boolean(day.stale || day.refresh_state === 'failed');
        for (const slot of rangeSlots(day, range)) {
            if (slot.status === 'unknown' || (day.freshness_mode==='interval'&&slot.stale!==false&&slot.status!=='booked')) { unknown = true; continue; }
            if (!['available', 'booked'].includes(slot.status)) continue;
            const minutes = day.step_minutes;
            const isPrime = prime(day.date, slot);
            known += minutes;
            if (isPrime) primeKnown += minutes;
            if (slot.status === 'booked') booked += minutes;
            if (!eligible.has(slot)) continue;
            available += minutes;
            if (isPrime) primeFree += minutes;
            if (minute(slot.starts_at) < 420 || minute(slot.starts_at) >= 1320) nightFree += minutes;
        }
    }
    if (!available) {
        if (canClarify) return 'Занятость пока не определена. Можно выбрать время и уточнить аренду у площадки.';
        if (unknown || incomplete) return 'Не удалось подтвердить свободное время. Попробуй изменить условия или повторить поиск.';
        if (!known) return 'На это время нет доступного расписания. Попробуй другие даты.';
        if (booked === known) return 'Ой, похоже, всё занято. Давай попробуем другое время?';
        return 'Не нашлось свободного времени, которое можно забронировать. Попробуй расширить поиск.';
    }
    if (unknown || incomplete) return 'Подходящее время есть, но часть расписания пока не удалось проверить.';
    if (nightFree / available >= .8) return 'Время есть, но в основном поздно ночью или рано утром.';
    if (primeFree === 0 && primeKnown > 0) return 'В прайм-тайм свободного времени нет, зато есть варианты в другое время.';
    if (primeFree === 0) return 'Есть варианты вне прайм-тайма. Посмотри, подходит ли тебе это время.';
    if (available / known >= .7 && primeFree / primeKnown >= .65) return 'Тебе повезло — даже в популярное время большой выбор!';
    if (available / known <= .2) return 'Свободных вариантов немного, но кое-что удалось найти.';
    if (primeFree / primeKnown <= .25) return 'Популярное время быстро разбирают, но подходящие варианты ещё есть.';
    return 'Неплохой выбор! Посмотри свободные интервалы и подбери удобное время.';
}
export function groupRentalSlots(slots) {
    const groups = [];
    for (const [index, slot] of slots.entries()) {
        const prev = groups.at(-1);
        if (slot.status === 'booked' && prev?.first.status === 'booked' && prev.last.ends_at === slot.starts_at) {
            prev.last = slot; prev.lastIndex = index; prev.count++;
        } else groups.push({first:slot,last:slot,firstIndex:index,lastIndex:index,count:1});
    }
    return groups;
}

// Auto-pick is stricter than inquiry/price preview: only verified free
// contiguous runs of at least the effective minimum duration qualify.
export function chooseRentalCourt(courts, range) {
    let best=null;
    for(const court of courts){
        for(const day of court.days||[]){
            if(!day.booking_enabled||day.occupancy_requires_confirmation||day.maximum_minutes<day.minimum_minutes)continue;
            const fresh=slot=>day.freshness_mode==='interval' ? slot.stale===false : !day.stale&&!['failed','updating'].includes(day.refresh_state);
            const slots=rangeSlots(day,range);
            let run=[];
            for(const slot of slots){
                if(slot.status!=='available'||slot.selectable!==true||!fresh(slot)){run=[];continue;}
                if(run.length&&run.at(-1).ends_at!==slot.starts_at)run=[];
                run.push(slot);
                if(run.length*day.step_minutes<day.minimum_minutes)continue;
                const start=run[0].starts_at,key=day.date+'T'+start;
                if(!best||key<best.key)best={courtId:court.id,date:day.date,time:start,key};
                break;
            }
        }
    }
    return best ? {courtId:best.courtId,date:best.date,time:best.time} : null;
}
