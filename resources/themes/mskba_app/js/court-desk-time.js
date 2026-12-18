export function queryFor(info, form) {
    const {date, until, start, end, scope} = form;
    if (!date || date < info.today) throw Error('Выбери сегодняшнюю или будущую дату.');
    if (until && (until < date || Date.parse(until)-Date.parse(date)>8*86400000))
        throw Error('Выбери период от одного до девяти дней.');
    if (end && !start) throw Error('Укажи время начала.');
    if (end && end<=start && end!=='00:00') throw Error('Конец интервала должен быть позже начала.');
    if (!Object.hasOwn(info.scopes,scope)) throw Error('Выбери доступную часть зала.');
    // Fetch full days, including slots which overlap the requested window only partially.
    return new URLSearchParams({date, venue_court_id:info.court, scope,
        search_until:until||date, search_from_time:'00:00', search_to_time:'23:59'});
}

const statusNames={booked:'Занято',unavailable:'Недоступно',requestable:'По запросу',unknown:'Нужно уточнить'};
function label(day,slot){
    const stale=day.freshness_mode==='interval' ? slot.stale!==false
        : day.stale || ['failed','updating'].includes(day.refresh_state);
    if(stale)return statusNames.unknown;
    if(slot.status!=='available')return statusNames[slot.status]??statusNames.unknown;
    if(day.occupancy_requires_confirmation)return statusNames.unknown;
    return slot.selectable?'Свободно':'Свободно по графику, онлайн-бронирование недоступно';
}

export function periods(day,{start,end}){
    const from=start||'00:00', to=!end||end==='00:00'?'24:00':end;
    const point=start&&!end;
    const result=[];
    function append(a,b,status) {
        const last=result.at(-1);
        if(last?.end===a && last.status===status)last.end=b;
        else result.push({start:a,end:b,status});
    }
    let cursor=from;
    for(const slot of day.slots){
        const a=slot.starts_at.slice(0,5), raw=slot.ends_at.slice(0,5), b=raw==='00:00'?'24:00':raw;
        if(b<=from || a>=to)continue;
        if(point){
            if(a<=from && from<b)append(a,b,label(day,slot));
            break;
        }
        if(a>cursor)append(cursor,a,'Нет данных');
        const left=a<cursor?cursor:a, right=b>to?to:b;
        if(left<right){append(left,right,label(day,slot));cursor=right;}
    }
    if(!point && cursor<to)append(cursor,to,'Нет данных');
    return result;
}
