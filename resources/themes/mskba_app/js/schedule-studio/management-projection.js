import {scheduleDates, scheduleRows, selectionSlots} from './calendar.js';

const statuses = new Set(['available','booked','requestable','unknown','unavailable']);
const levels = new Set(['venue','court','mixed']);
const sources = new Set(['manual','configured','unknown']);
export const slotKey = slot => slot.date+'|'+slot.start;
export function projectManagement(payload, expected) {
    if (String(payload?.venue_id)!==String(expected.venueId) ||
        String(payload?.court_id??'')!==String(expected.courtId??'') ||
        payload.from!==expected.from || payload.to!==expected.to ||
        !Number.isInteger(payload.step) || payload.step<5 || payload.step>240 ||
        1440%payload.step!==0 || !Array.isArray(payload.days) ||
        !/^[a-f0-9]{64}$/.test(payload.version??'')) throw new Error('Некорректный ответ расписания');
    const dates=scheduleDates(expected,31), rows=scheduleRows(payload.step);
    const days=new Map();
    const permissions={hours:payload.permissions?.hours===true,prices:payload.permissions?.prices===true,occupancy:payload.permissions?.occupancy===true};
    const exponent=payload.currency_exponent;
    const currency=permissions.prices && /^[A-Z]{3}$/.test(payload.currency??'') &&
        Number.isInteger(exponent) && exponent>=0 && exponent<=3 ? payload.currency : null;
    if(permissions.prices&&!currency)throw new Error('Некорректная валюта расписания');
    if(payload.days.length!==dates.length)throw new Error('Неполный ответ расписания');
    for (let d=0;d<dates.length;d++){
        const rawDay=payload.days[d],date=dates[d];
        if(rawDay.date!==date||rawDay.slots?.length!==rows.length)throw new Error('Неполный день');
        const slots=new Map();
        for(let i=0;i<rows.length;i++){
            const row=rows[i],raw=rawDay.slots[i];
            if(raw.start!==row.start||raw.end!==row.end||!statuses.has(raw.status))throw new Error('Некорректная геометрия расписания');
            const tariffs={};
            if(currency)for(const scope of ['whole','half']){
                const item=raw.tariffs?.[scope];
                if(!item||!Number.isSafeInteger(item.minor)||item.minor<0)throw new Error('Некорректная цена');
                tariffs[scope]={minor:item.minor,level:levels.has(item.level)?item.level:null,source:sources.has(item.source)?item.source:'unknown',rule:typeof item.rule==='string'?item.rule:''};
            }
            slots.set(row.start,{date,...row,status:raw.status,stale:false,
                priceMinor:tariffs.whole?.minor??null,tariffs,selectable:true,event:null,
                groupKey:expected.courtId!=null&&raw.status==='booked'&&raw.protected===true&&raw.protection==='booking'&&typeof raw.booking_group_key==='string'&&/^[a-f0-9]{24}$/.test(raw.booking_group_key)?date+':'+raw.booking_group_key:null,
                inquiryCount:payload.inquiry_counts_available===true&&Number.isSafeInteger(raw.inquiry_count)&&raw.inquiry_count>=0&&raw.inquiry_count<=2000?raw.inquiry_count:null,
                courtContext:expected.courtId!=null,
                hoursOpen:typeof raw.hours_open==='boolean'?raw.hours_open:null,
                hoursLevel:levels.has(raw.hours_level)?raw.hours_level:null,
                hoursSource:sources.has(raw.hours_source)?raw.hours_source:'unknown',
                hoursOverride:['open','closed','mixed'].includes(raw.hours_override)?raw.hours_override:null,
                hoursEditable:raw.hours_editable===true,
                hoursOpenAllowed:raw.hours_open_allowed===true,
                externalStatus:statuses.has(raw.external_status)?raw.external_status:null,
                externalStale:raw.external_stale===true,
                occupancyStatus:['available','booked','unknown'].includes(raw.occupancy_status)?raw.occupancy_status:null,
                occupancySource:['manual','integration'].includes(raw.occupancy_source)?raw.occupancy_source:'unknown',
                occupancyObservedAt:typeof raw.occupancy_observed_at==='string'&&Number.isFinite(Date.parse(raw.occupancy_observed_at))?raw.occupancy_observed_at:null,
                occupancyEditable:raw.occupancy_editable===true,
                occupancyFreeAllowed:raw.occupancy_free_allowed===true,
                protected:raw.protected!==false,
                protection:raw.protection==='booking'?'booking':raw.protection==='external'?'external':null,
            });
        }
        days.set(date,{date,step:payload.step,slots});
    }
    const integration=payload.integration&&typeof payload.integration.provider==='string'?{
        provider:payload.integration.provider,from:payload.integration.first_date,to:payload.integration.last_date,
        observedAt:payload.integration.observed_at,stale:payload.integration.stale===true,previewAllowed:payload.integration_preview_allowed===true,
    }:null;
    return {days,dates,step:payload.step,version:payload.version,permissions,currency,
        exponent:currency?exponent:2,timezone:payload.timezone,integration,
        minimum:payload.minimum_minutes,maximum:payload.maximum_minutes,sharedHoursProtected:payload.shared_hours_protected===true,
        occupancyEvidenceRequired:payload.occupancy_evidence_required===true,requestsAllowed:payload.requests_allowed===true,externalRecordsAllowed:payload.external_records_allowed===true};
}

// Only a draft plan; the backend must recompute scope/protection and version.
export function planManagementSelection(model,timeRange,selection,scope,effect,action="price",operation="closed"){
    if(!model||!selection)return {selected:[],eligible:[],protected:[]};
    const selected=selectionSlots(model.dates,scheduleRows(model.step,timeRange),selection,scope,effect)
        .map(row=>model.days.get(row.date)?.slots.get(row.start)).filter(Boolean);
    const eligible=slot=>action==='occupancy'?model.permissions.occupancy&&slot.occupancyEditable&&(operation!=='available'||slot.occupancyFreeAllowed):!slot.protected && (action!=='hours'||(slot.hoursEditable&&(operation!=='open'||slot.hoursOpenAllowed)));
    return {selected,eligible:selected.filter(eligible),protected:selected.filter(slot=>!eligible(slot))};
}
