const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');
const confirmed=slot=>slot?.status==='available'&&slot.selectable===true&&slot.stale===false;
export const quoteSlotAllowed=slot=>confirmed(slot)||!!slot&&['available','requestable','unknown'].includes(slot.status)&&slot.inquiryAllowed===true;

// Work only with the latest projected day, not with a clicked object's claims.
export function toggleQuoteSlot(day, selected, minute) {
    const slot=day?.slots.get(minute);
    if(!day?.bookingEnabled||!quoteSlotAllowed(slot)||!Number.isInteger(day.step)||day.step<1||!Number.isInteger(day.maximum)||day.maximum<day.step)return selected;
    const current=selected.filter(start=>quoteSlotAllowed(day.slots.get(start))).sort((a,b)=>a-b);
    if(current.includes(minute)){
        if(current.length===1)return [];
        if(minute===current[0])return current.slice(1);
        if(minute===current.at(-1))return current.slice(0,-1);
        return [minute];
    }
    const next=minute===current[0]-day.step?[minute,...current]:minute===current.at(-1)+day.step?[...current,minute]:[minute];
    return next.length*day.step<=day.maximum?next:[minute];
}
export function quoteSelection(day, selected) {
    if(!day?.bookingEnabled||!Number.isInteger(day.step)||day.step<1||!Number.isInteger(day.minimum)||!Number.isInteger(day.maximum)||day.minimum<1||day.maximum<day.minimum||!selected.length)return null;
    const starts=[...selected].sort((a,b)=>a-b);
    if(starts.some(start=>!Number.isInteger(start)||start<0||start+day.step>1440))return null;
    if(starts.length*day.step<day.minimum||starts.length*day.step>day.maximum)return null;
    const slots=starts.map(start=>day.slots.get(start));
    if(slots.some((slot,i)=>!quoteSlotAllowed(slot)||slot.date!==day.date||slot.start!==starts[i]||slot.end-slot.start!==day.step||(i>0&&slots[i-1].end!==slot.start)))return null;
    const inquiry=slots.some(slot=>!confirmed(slot));
    const start=clock(starts[0]);
    return {courtId:String(day.courtId),date:day.date,startsAt:day.date+'T'+start,duration:starts.length*day.step,inquiry};
}

// A move keeps the contracted duration; a click chooses the start of the
// complete confirmed-free interval, never an inquiry or a rounded duration.
export function fixedQuoteRange(day, start, duration) {
    if(!Number.isInteger(start)||!Number.isInteger(duration)||duration<1||duration>1440||
        !Number.isInteger(day?.step)||day.step<1||duration%day.step||start%day.step||
        start<0||start+duration>1440)return [];
    const candidate=Array.from({length:duration/day.step},(_,i)=>start+i*day.step);
    const result=quoteSelection(day,candidate);
    return result&&!result.inquiry&&result.duration===duration?candidate:[];
}
