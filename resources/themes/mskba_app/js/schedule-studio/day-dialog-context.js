import { projectPublicDay } from './public-projection.js';

// The caller provides the already filtered server payload. This adapter can
// only narrow actions; it never grants a booking or inquiry capability.
export function projectDayDialog(payload, {readOnly=false, allowInquiry=false, showOccupiedDetails=true,allowOwnedRental=false}={}) {
    const day=projectPublicDay(payload,payload.date,payload.venue_court_id);
    const privateClaims=readOnly?[]:(Array.isArray(payload.external_claims)?payload.external_claims:[]);
    const minute=value=>typeof value==='string'&&/^([01]\d|2[0-4]):[0-5]\d$/.test(value)?Number(value.slice(0,2))*60+Number(value.slice(3)):NaN;
    const valid=privateClaims.filter(item=>['pending','confirmed','rejected','blocked','cancelled'].includes(item?.status)&&typeof item.label==='string'&&minute(item.ends_at)>minute(item.starts_at));
    const ownedStarts=new Set(allowOwnedRental?payload.slots.filter(raw=>raw.owned_rental_allowed===true).map(raw=>minute(raw.starts_at)):[]);
    for(const [start,slot] of day.slots){
        const claims=valid.filter(item=>minute(item.starts_at)<slot.end&&minute(item.ends_at)>slot.start)
            .map(item=>({status:item.status,label:item.label,mine:item.mine===true,url:typeof item.conversation_url==='string'?item.conversation_url:''}));
        const mine=claims.find(item=>item.mine&&['pending','confirmed','blocked'].includes(item.status));
        day.slots.set(start,{
            ...slot,
            selectable:!readOnly&&slot.selectable,
            inquiryAllowed:!readOnly&&allowInquiry&&slot.inquiryAllowed,
            externalClaimAllowed:!readOnly&&!mine&&slot.externalClaimAllowed,
            ownedRentalAllowed:!readOnly&&allowOwnedRental&&ownedStarts.has(start)&&!!slot.groupKey,
            claims,ownClaim:mine||null,
            event:showOccupiedDetails&&!readOnly?slot.event:null,
        });
    }
    return day;
}
