import { addDays } from '../venue-rental-search-logic.js';

// Date-only values represent the schedule's local calendar, not the browser timezone.
const DATE = /^\d{4}-\d{2}-\d{2}$/;
const DAY_MS = 86400000;
export function isScheduleDate(value) {
    if (typeof value !== 'string' || !DATE.test(value)) return false;
    const date = new Date(value + 'T00:00:00Z');
    return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

const weekday = date => new Date(date + 'T00:00:00Z').getUTCDay();
const weekend = date => [0, 6].includes(weekday(date));
export function weekStart(date) {
    if (!isScheduleDate(date)) throw new RangeError('Invalid schedule date');
    return addDays(date, -((weekday(date) + 6) % 7));
}

export function scheduleDates({ from, to }, maxDays = 93) {
    if (!isScheduleDate(from) || !isScheduleDate(to) || from > to) {
        throw new RangeError('Invalid schedule date range');
    }
    const length = (Date.parse(to + 'T00:00:00Z') - Date.parse(from + 'T00:00:00Z')) / DAY_MS + 1;
    if (!Number.isInteger(maxDays) || maxDays < 1 || length > maxDays) {
        throw new RangeError('Schedule display range exceeds configured limit');
    }
    return Array.from({ length }, (_, i) => addDays(from, i));
}

// The browse horizon is separate from the number of columns/request.
export function calendarBounds(from, to) {
    scheduleDates({from,to},366);
    return {from,to};
}

export function calendarWindow(from, to, wanted, size = 9) {
    const bounds = calendarBounds(from,to);
    if (!isScheduleDate(wanted) || wanted < bounds.from || wanted > bounds.to ||
        !Number.isInteger(size) || size < 1 || size > 9) throw new RangeError('Invalid calendar window');
    const end = addDays(wanted,size-1);
    return {from:wanted,to:end < to ? end : to};
}

export function weekColumns(dates) {
    const groups = [];
    for (const date of dates) {
        const start = weekStart(date);
        let group = groups.at(-1);
        if (!group || group.start !== start) {
            group = { start, end: addDays(start, 6), dates: [] };
            groups.push(group);
        }
        group.dates.push(date);
    }
    return groups;
}

export function clockMinutes(value) {
    if (typeof value !== 'string' || !/^\d{2}:\d{2}$/.test(value)) throw new RangeError('Invalid schedule time');
    const [hour, minute] = value.split(':').map(Number);
    if (hour > 24 || minute > 59 || (hour === 24 && minute !== 0)) throw new RangeError('Invalid schedule time');
    return hour * 60 + minute;
}

export function scheduleRows(step, { from = '00:00', to = '24:00' } = {}) {
    if (!Number.isInteger(step) || step < 1 || 1440 % step !== 0) throw new RangeError('Invalid schedule step');
    const lower = clockMinutes(from), upper = clockMinutes(to);
    if (lower >= upper) throw new RangeError('Invalid schedule time range');
    const start = Math.ceil(lower / step) * step;
    const end = Math.floor(upper / step) * step;
    // Never return partial or outside-range cells.
    return Array.from({ length: Math.max(0, (end - start) / step) }, (_, i) => ({
        start: start + i * step, end: start + (i + 1) * step,
    }));
}

export function selectionDates(dates, selection, scope = 'slot', effect = 'week') {
    if (!selection || !dates.includes(selection.day)) return [];
    const { day, fromDay, toDay } = selection;
    if (scope === 'slot') {
        if (!isScheduleDate(fromDay) || !isScheduleDate(toDay) || fromDay > toDay) return [];
        return dates.filter(date => date >= fromDay && date <= toDay);
    }
    if (!['week', 'period'].includes(effect)) throw new RangeError('Invalid schedule selection effect');
    const period = effect === 'period' ? dates : dates.filter(date => weekStart(date) === weekStart(day));
    switch (scope) {
    case 'column': return effect === 'period' ? period.filter(date => weekday(date) === weekday(day)) : [day];
    case 'weekday': return period.filter(date => weekday(date) === weekday(day));
    case 'workday': return weekend(day) ? [] : period.filter(date => !weekend(date));
    case 'weekend': return weekend(day) ? period.filter(weekend) : [];
    case 'week': return period;
    default: throw new RangeError('Invalid schedule selection scope');
    }
}

// This only computes UI selection. The server decides availability, authorization,
// protected slots, pricing and whether any change may be persisted.
export function selectionSlots(dates, rows, selection, scope = 'slot', effect = 'week') {
    if (!selection) return [];
    const targetDates = selectionDates(dates, selection, scope, effect);
    const targetRows = scope === 'column' ? rows : rows.filter(row => row.start >= selection.start && row.end <= selection.end);
    return targetDates.flatMap(date => targetRows.map(row => ({ date, start: row.start, end: row.end })));
}

// Keep the window stable while the visitor chooses slots on another visible day.
export function studioWindow(from,to,wanted,previous=null,size=31){
    const bounds=calendarBounds(from,to);
    if(!Number.isInteger(size)||size<1||size>31)throw new RangeError('Invalid window size');
    if(!isScheduleDate(wanted)||wanted<from||wanted>to)throw new RangeError('Invalid calendar date');
    if(previous&&previous.from>=bounds.from&&previous.to<=bounds.to&&wanted>=previous.from&&wanted<=previous.to){
        scheduleDates(previous,size);return {...previous};
    }
    const offset=Math.floor((Date.parse(wanted+'T00:00:00Z')-Date.parse(from+'T00:00:00Z'))/DAY_MS);
    const anchor=addDays(from,Math.floor(offset/size)*size);
    const end=addDays(anchor,size-1);
    return {from:anchor,to:end<to?end:to};
}
export function shiftStudioWindow(bounds,range,offset,size=31){
    if(!Number.isInteger(size)||size<1||size>31)throw new RangeError('Invalid window size');
    scheduleDates(range,size);
    if(![-1,1].includes(offset))throw new RangeError('Invalid window direction');
    const wanted=offset<0?addDays(range.from,-size):addDays(range.to,1);
    return wanted<bounds.from?(range.from>bounds.from?bounds.from:null):wanted>bounds.to?null:wanted;
}

// Fixed-height row window for dense public grids. Keep generous overscan
// for fast scrolling; spacer rows preserve the complete scroll geometry.
export function studioRowWindow(total,scrollTop,height,rowHeight,overscan=10){
    if(!Number.isInteger(total)||total<0||!Number.isFinite(rowHeight)||rowHeight<=0)throw new RangeError('Invalid row window');
    const first=Math.min(total,Math.max(0,Math.floor(Math.max(0,scrollTop)/rowHeight)));
    const from=Math.max(0,first-overscan);
    const to=Math.min(total,Math.max(from,first+Math.ceil(Math.max(0,height)/rowHeight)+overscan));
    return {from,to,top:from*rowHeight,bottom:(total-to)*rowHeight};
}

// Prime a small group of visible days around the selected date, not the entire month.
export function initialCalendarWindow(range,wanted,size=4){
    const dates=scheduleDates(range,31);
    const index=dates.indexOf(wanted);
    if(index<0||!Number.isInteger(size)||size<1||size>9)throw new RangeError('Invalid initial calendar window');
    const start=Math.max(0,Math.min(index,dates.length-size));
    return {from:dates[start],to:dates[Math.min(start+size-1,dates.length-1)]};
}
