// External claim selection is separate from quote/booking selection.
// A server-authorized capability is required; booked alone never grants it.
export function claimable(slot){
    return slot?.status==='booked'&&slot.stale===false&&(slot.externalClaimAllowed===true||slot.ownedRentalAllowed===true);
}
export function toggleExternalClaim(current,day,slot){
    if(!claimable(slot)||!day||day.date!==slot.date||!Number.isInteger(day.step)||day.step<1||
        day.slots.get(slot.start)!==slot||slot.start%day.step||slot.end-slot.start!==day.step)return current;
    const context={date:day.date,courtId:String(day.courtId),scope:day.scope||'whole'};
    if(current&&(current.date!==context.date||current.courtId!==context.courtId||current.scope!==context.scope))return current;
    if(slot.ownedRentalAllowed===true&&slot.groupKey){
        if(current)return current.owned&&current.groupKey===slot.groupKey?null:current;
        const group=[...day.slots.values()].filter(item=>item.groupKey===slot.groupKey&&item.ownedRentalAllowed===true).sort((a,b)=>a.start-b.start);
        const next={...context,start:group[0].start,end:group.at(-1).end,owned:true,groupKey:slot.groupKey};
        return externalClaimPayload(day,next)?next:current;
    }
    if(current?.owned||slot.externalClaimAllowed!==true)return current;
    let start=slot.start,end=slot.end;
    if(current){
        if(start===current.start&&end===current.end)return null;
        if(start===current.start){start=end;end=current.end;}
        else if(end===current.end){end=start;start=current.start;}
        else if(end===current.start){end=current.end;}
        else if(start===current.end){start=current.start;}
        else if(start>current.start&&end<current.end)return current;
        else return current;
    }
    const next={...context,start,end};
    return externalClaimPayload(day,next)?next:current;
}
export function externalClaimPayload(day,selection){
    if(!day||!selection||day.date!==selection.date||String(day.courtId)!==selection.courtId||
        (day.scope||'whole')!==selection.scope||!Number.isInteger(day.step)||day.step<1||1440%day.step||
        !Number.isInteger(selection.start)||!Number.isInteger(selection.end)||selection.start<0||
        selection.end>1440||selection.end<=selection.start||selection.start%day.step||selection.end%day.step)return null;
    for(let start=selection.start;start<selection.end;start+=day.step){
        const slot=day.slots.get(start);
        if(!claimable(slot)||slot.date!==day.date||slot.start!==start||slot.end!==start+day.step)return null;
        if(selection.owned ? slot.ownedRentalAllowed!==true||slot.groupKey!==selection.groupKey : slot.externalClaimAllowed!==true||slot.ownedRentalAllowed===true)return null;
    }
    const clock=n=>String(Math.floor(n/60)).padStart(2,'0')+':'+String(n%60).padStart(2,'0');
    return {venue_court_id:selection.courtId,date:selection.date,starts_at:selection.date+'T'+clock(selection.start),
        duration_minutes:selection.end-selection.start,scope:selection.scope,...(selection.owned?{own_booking:1}:{})};
}
export function externalClaimKeys(selection,step){
    if(!selection||!Number.isInteger(step)||step<1)return [];
    return Array.from({length:(selection.end-selection.start)/step},(_,i)=>selection.date+'|'+(selection.start+i*step));
}
