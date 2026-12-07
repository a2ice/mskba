import test from 'node:test';
import assert from 'node:assert/strict';
import {projectDayDialog} from '../../resources/themes/mskba_app/js/schedule-studio/day-dialog-context.js';
import {eligibleRuns,eligibleInquiryRuns,summarizeRental} from '../../resources/themes/mskba_app/js/venue-rental-search-logic.js';

const date='2026-12-07', range={from:date,to:date,fromTime:'00:00',toTime:'23:59'};
const raw=(starts_at,ends_at,status='available',extra={})=>({starts_at,ends_at,status,selectable:status==='available',price_minor:175000,...extra});
const day=(slots,extra={})=>({date,venue_court_id:42,step_minutes:30,minimum_minutes:60,maximum_minutes:180,booking_enabled:true,slots,...extra});

test('view only disables both selection paths and occupied event actions without dropping geometry or prices',()=>{
    const input=day([raw('18:00','18:30'),raw('18:30','19:00','unknown',{inquiry_allowed:true}),raw('19:00','19:30','booked',{booking_group:{key:'a',event:{public:true,title:'Игра',participation:{can_join:true}}}})]);
    const result=projectDayDialog(input,{readOnly:true,allowInquiry:true});
    assert.equal(result.slots.size,3);
    for(const slot of result.slots.values()){assert.equal(slot.selectable,false);assert.equal(slot.inquiryAllowed,false);assert.equal(slot.event,null);}
    assert.equal(result.slots.get(1080).priceMinor,175000);
    assert.equal(result.slots.get(1110).status,'unknown');
    assert.equal(input.slots[0].selectable,true);
});
test('price preview and event-first retain only selectable confirmed slots, never an inquiry action',()=>{
    const input=day([raw('18:00','18:30'),raw('18:30','19:00','unknown',{inquiry_allowed:true})]);
    const result=projectDayDialog(input,{allowInquiry:false,showOccupiedDetails:false});
    assert.equal(result.slots.get(1080).selectable,true);
    assert.equal(result.slots.get(1110).selectable,false);
    assert.equal(result.slots.get(1110).inquiryAllowed,false);
});
test('mixed confirmed and unknown contiguous run is inquiry-eligible but not direct-bookable',()=>{
    const slots=[raw('18:00','18:30'),raw('18:30','19:00','unknown',{inquiry_allowed:true}),raw('19:00','19:30','booked')];
    const input=day(slots);
    assert.deepEqual(eligibleRuns(input,range),[]);
    assert.deepEqual(eligibleInquiryRuns(input,range),slots.slice(0,2));
    assert.match(summarizeRental([input],range),/уточнить аренду/);
});
test('inquiry runs respect server permissions, closures, dates, gaps and minimum duration',()=>{
    const unknown=raw('18:00','18:30','unknown',{inquiry_allowed:true});
    for(const blocked of [raw('18:30','19:00','booked',{inquiry_allowed:true}),raw('18:30','19:00','unavailable',{inquiry_allowed:true}),raw('18:30','19:00','unknown'),raw('19:00','19:30','unknown',{inquiry_allowed:true})]){
        assert.deepEqual(eligibleInquiryRuns(day([unknown,blocked]),range),[]);
    }
    const input=day([unknown,raw('18:30','19:00','unknown',{inquiry_allowed:true})]);
    assert.equal(eligibleInquiryRuns(input,range).length,2);
    assert.deepEqual(eligibleInquiryRuns(input,{...range,toTime:'18:30'}),[]);
    assert.deepEqual(eligibleInquiryRuns({...input,booking_enabled:false},range),[]);
    assert.deepEqual(eligibleInquiryRuns({...input,price_preview_only:true},range),[]);
    assert.deepEqual(eligibleInquiryRuns({...input,maximum_minutes:30},range),[]);
});
test('stale cells only become inquiry-eligible with explicit server permission',()=>{
    const slots=[raw('18:00','18:30','available',{stale:false}),raw('18:30','19:00','available',{stale:true,inquiry_allowed:true})];
    const input=day(slots,{stale:true,freshness_mode:'interval'});
    assert.deepEqual(eligibleRuns(input,range),[]);
    assert.deepEqual(eligibleInquiryRuns(input,range),slots);
    const projected=projectDayDialog(input,{allowInquiry:true});
    assert.equal(projected.slots.get(1080).selectable,true);
    assert.equal(projected.slots.get(1110).selectable,false);
    assert.equal(projected.slots.get(1110).inquiryAllowed,true);
    assert.deepEqual(eligibleInquiryRuns({...input,slots:[slots[0],{...slots[1],inquiry_allowed:false}]},range),[]);
});
