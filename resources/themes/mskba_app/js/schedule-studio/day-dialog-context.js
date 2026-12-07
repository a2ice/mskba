import { projectPublicDay } from './public-projection.js';

// The caller provides the already filtered server payload. This adapter can
// only narrow actions; it never grants a booking or inquiry capability.
export function projectDayDialog(payload, {readOnly=false, allowInquiry=false, showOccupiedDetails=true}={}) {
    const day=projectPublicDay(payload,payload.date,payload.venue_court_id);
    for(const [start,slot] of day.slots){
        day.slots.set(start,{
            ...slot,
            selectable:!readOnly&&slot.selectable,
            inquiryAllowed:!readOnly&&allowInquiry&&slot.inquiryAllowed,
            event:showOccupiedDetails&&!readOnly?slot.event:null,
        });
    }
    return day;
}
