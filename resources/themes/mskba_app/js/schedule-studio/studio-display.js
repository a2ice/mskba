import {scheduleDates,scheduleRows} from './calendar.js';
import {addDays} from '../venue-rental-search-logic.js';
export function readStudioDisplay(options={}){
    const layout=['full','embedded','compact'].includes(options?.layout)?options.layout:'full';
    const defaults={header:layout==='full',toolbar:layout==='full',navigation:layout!=='compact',venue:layout==='full',legend:layout!=='compact',prices:true,density:layout==='compact'?'compact':'normal'};
    for(const key of ['header','toolbar','navigation','venue','legend','prices'])if(typeof options?.[key]==='boolean')defaults[key]=options[key];
    if(['normal','compact'].includes(options?.density))defaults.density=options.density;
    return defaults;
}
export function moveScheduleMonth(range,offset){
    const dates=scheduleDates(range,31);
    if(!Number.isInteger(offset)||Math.abs(offset)>12)throw new RangeError('Invalid month shift');
    const day=new Date(dates[0]+'T00:00:00Z'),original=day.getUTCDate();
    day.setUTCDate(1);day.setUTCMonth(day.getUTCMonth()+offset);
    const last=new Date(Date.UTC(day.getUTCFullYear(),day.getUTCMonth()+1,0)).getUTCDate();
    day.setUTCDate(Math.min(original,last));
    const from=day.toISOString().slice(0,10);
    return {from,to:addDays(from,dates.length-1)};
}
export function readStudioContext(raw){
    const result={display:readStudioDisplay(raw?.display)};
    if(raw?.dateRange){scheduleDates(raw.dateRange,31);result.initialRange={...raw.dateRange};}
    if(raw?.timeRange){if(!scheduleRows(5,raw.timeRange).length)throw new RangeError("Empty time range");result.initialTimeRange={...raw.timeRange};}
    return result;
}
