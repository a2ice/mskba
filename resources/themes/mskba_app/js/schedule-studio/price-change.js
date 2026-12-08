// Compare only authoritative per-slot amounts for the same selected times.
export function reconcileSlotPrices(previous, latest, indexes) {
    const byTime=new Map(latest.map(slot=>[slot.starts_at,slot]));
    const changed=[];
    const selected=new Set(indexes);
    const slots=previous.map((slot,index)=>{
        const fresh=byTime.get(slot.starts_at);
        if(!selected.has(index)||!fresh||fresh.ends_at!==slot.ends_at||
            !Number.isSafeInteger(fresh.price_minor)||fresh.price_minor<0||
            !Number.isSafeInteger(slot.price_minor)||slot.price_minor<0||
            fresh.price_minor===slot.price_minor)return slot;
        changed.push(slot.starts_at);
        return {...slot,price_minor:fresh.price_minor,previous_price_minor:slot.previous_price_minor??slot.price_minor};
    });
    return {slots,changed};
}
