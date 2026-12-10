import {scheduleDates} from './calendar.js';

const statuses=new Set(['available','booked','unavailable','unknown','requestable']);
const projectValue=value=>{
    if(!value||!statuses.has(value.status)||!(value.price_minor===null||(Number.isSafeInteger(value.price_minor)&&value.price_minor>=0)))throw new Error('Некорректные данные источника');
    return {status:value.status,price:value.price_minor};
};
export function projectIntegrationPreview(data,expected){
    if(String(data?.venue_id)!==String(expected.venueId)||String(data?.court_id)!==String(expected.courtId)||
        data.scope!==expected.scope||data.step!==expected.step||typeof data.provider!=='string'||!data.provider.trim()||data.provider.length>64||(expected.provider&&data.provider!==expected.provider)||data.currency!=='RUB'||
        typeof data.apply_supported!=='boolean'||!Array.isArray(data.rows)||!Number.isFinite(Date.parse(data.observed_at)))throw new Error('Некорректный ответ интеграции');
    const dates=scheduleDates({from:data.from,to:data.to},7);
    const start=expected.scope==='cell'?expected.start:0,end=expected.scope==='cell'?expected.start+expected.step:1440;
    if(data.start!==start||data.end!==end||start%expected.step!==0||
        (expected.scope!=='coverage'&&(data.from!==expected.date||data.to!==expected.date))||
        (expected.scope==='coverage'&&(data.from!==data.coverage_from||data.to!==data.coverage_to))||
        data.rows.length!==dates.length*(end-start)/expected.step)throw new Error('Получены данные другого диапазона');
    let index=0;
    const rows=[];
    for(const date of dates)for(let minute=start;minute<end;minute+=expected.step){
        const row=data.rows[index++];
        if(row.date!==date||row.start!==minute||row.end!==minute+expected.step)throw new Error('Некорректная геометрия сравнения');
        rows.push({date,start:minute,end:row.end,current:projectValue(row.current),previous:projectValue(row.previous_source),incoming:projectValue(row.incoming),changed:row.changed===true,refreshNeeded:row.refresh_needed===true,protected:row.protected===true,protection:row.protection,eligible:row.eligible===true});
    }
    const eligible=rows.filter(row=>row.eligible);
    if(eligible.some(row=>(!row.changed&&!row.refreshNeeded)||row.protected||row.incoming.status==='unknown'||row.incoming.price==null)
        || data.apply_supported!==(eligible.length>0)
        || (data.eligible_count??0)!==eligible.length
        || (data.apply_supported&&!/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(data.preview_token??'')))throw new Error('Некорректный план применения');
    return {provider:data.provider,rows,eligibleCount:eligible.length,previewToken:data.apply_supported?data.preview_token:null,
        observedAt:data.observed_at,previousObservedAt:data.previous_observed_at,complete:data.complete===true,
        from:data.coverage_from,to:data.coverage_to,currentCurrency:data.current_currency};
}
