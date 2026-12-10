import {test} from 'node:test';
import assert from 'node:assert/strict';
import {toggleExternalClaim,externalClaimPayload,externalClaimKeys} from '../../resources/themes/mskba_app/js/schedule-studio/external-claim-selection.js';
const date='2026-12-13';
const cell=(start,overrides={})=>({date,start,end:start+30,status:'booked',stale:false,externalClaimAllowed:true,...overrides});
const day=(cells,overrides={})=>({date,courtId:1,scope:'whole',step:30,slots:new Map(cells.map(c=>[c.start,c])),...overrides});
test('occupied selection extends only through adjacent eligible cells, allows shrinking and clearing',()=>{
    const d=day([cell(780),cell(810),cell(840),cell(900)]);
    let selection=toggleExternalClaim(null,d,d.slots.get(810));
    selection=toggleExternalClaim(selection,d,d.slots.get(780));
    selection=toggleExternalClaim(selection,d,d.slots.get(840));
    assert.deepEqual(externalClaimPayload(d,selection),{venue_court_id:'1',date,starts_at:date+'T13:00',duration_minutes:90,scope:'whole'});
    assert.deepEqual(externalClaimKeys(selection,30),[date+'|780',date+'|810',date+'|840']);
    assert.equal(toggleExternalClaim(selection,d,d.slots.get(900)),selection);
    assert.equal(toggleExternalClaim(selection,d,d.slots.get(810)),selection);
    selection=toggleExternalClaim(selection,d,d.slots.get(840));
    selection=toggleExternalClaim(selection,d,d.slots.get(780));
    assert.equal(toggleExternalClaim(selection,d,d.slots.get(810)),null);
});
test('free, unknown, stale and busy without explicit authorization cannot be claimed',()=>{
    for(const override of [{status:'available'},{status:'unknown'},{status:'unavailable'},{stale:true},{stale:undefined},{externalClaimAllowed:false},{externalClaimAllowed:undefined}]){
        const d=day([cell(780,override)]);
        assert.equal(toggleExternalClaim(null,d,d.slots.get(780)),null);
    }
});
test('cross-court, scope, date, altered availability and gaps invalidate payload',()=>{
    const d=day([cell(780),cell(810)]);
    const selection=toggleExternalClaim(toggleExternalClaim(null,d,d.slots.get(780)),d,d.slots.get(810));
    assert.equal(externalClaimPayload({...d,courtId:2},selection),null);
    assert.equal(externalClaimPayload({...d,scope:'half_a'},selection),null);
    assert.equal(externalClaimPayload({...d,date:'2026-12-14'},selection),null);
    assert.equal(externalClaimPayload(day([cell(780)]),selection),null);
    assert.equal(externalClaimPayload(day([cell(780),cell(810,{stale:true})]),selection),null);
    assert.equal(externalClaimPayload(d,{...selection,end:845}),null);
    assert.equal(externalClaimPayload(d,{...selection,end:1470}),null);
});
test('end of day can be 24:00 without crossing into next date',()=>{
    const d=day([cell(1410)]);
    assert.equal(externalClaimPayload(d,toggleExternalClaim(null,d,d.slots.get(1410))).duration_minutes,30);
});

test('owned rental selects the whole verified group and cannot mix with external cells',()=>{
    const key=date+':own';
    const d=day([cell(780,{externalClaimAllowed:false,ownedRentalAllowed:true,groupKey:key}),cell(810,{externalClaimAllowed:false,ownedRentalAllowed:true,groupKey:key}),cell(840)]);
    const selected=toggleExternalClaim(null,d,d.slots.get(810));
    assert.deepEqual(externalClaimPayload(d,selected),{venue_court_id:'1',date,starts_at:date+'T13:00',duration_minutes:60,scope:'whole',own_booking:1});
    assert.equal(toggleExternalClaim(selected,d,d.slots.get(840)),selected);
    assert.equal(toggleExternalClaim(selected,d,d.slots.get(780)),null);
    const external=toggleExternalClaim(null,d,d.slots.get(840));
    assert.equal(toggleExternalClaim(external,d,d.slots.get(810)),external);
});
