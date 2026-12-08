import test from 'node:test';
import assert from 'node:assert/strict';
import {inquiryPayload,sameOriginUrl,publicContactLink} from '../../resources/themes/mskba_app/js/schedule-studio/inquiry-selection.js';

const slot=(starts_at,ends_at,status='available',extra={})=>({starts_at,ends_at,status,selectable:status==='available',stale:false,inquiry_allowed:false,...extra});
const day=(slots,extra={})=>({date:'2026-12-07',venue_court_id:42,step_minutes:30,minimum_minutes:60,maximum_minutes:120,booking_enabled:true,slots,...extra});

test('mixed range produces a non-occupying inquiry payload with no price or booking data',()=>{
    const d=day([slot('18:00','18:30'),slot('18:30','19:00','unknown',{inquiry_allowed:true})]);
    assert.deepEqual(inquiryPayload(d,[0,1]),{venue_court_id:'42',starts_at:'2026-12-07T18:00',duration_minutes:'60',scope:'whole'});
    assert.equal(inquiryPayload(d,[0]),null);
    assert.equal(inquiryPayload(d,[1,0]),null);
    assert.equal(inquiryPayload(d,[1,1]),null);
    assert.equal(inquiryPayload(d,[0,2]),null);
});
test('confirmed time remains ordinary booking unless the venue requires clarification',()=>{
    const d=day([slot('18:00','18:30'),slot('18:30','19:00')]);
    assert.equal(inquiryPayload(d,[0,1]),null);
    assert.ok(inquiryPayload({...d,occupancy_requires_confirmation:true},[0,1]));
    assert.ok(inquiryPayload(day(d.slots.map(s=>({...s,status:'requestable',inquiry_allowed:true}))),[0,1]));
});
test('closed, booked, missing and stale cells without inquiry capability cannot be selected',()=>{
    for(const second of [slot('18:30','19:00','booked',{inquiry_allowed:true}),slot('18:30','19:00','unavailable',{inquiry_allowed:true}),slot('18:30','19:00','unknown'),slot('18:30','19:00','available',{stale:true}),slot('19:00','19:30','unknown',{inquiry_allowed:true})]){
        assert.equal(inquiryPayload(day([slot('18:00','18:30'),second],{freshness_mode:'interval'}),[0,1]),null);
    }
    const d=day([slot('18:00','18:30'),slot('18:30','19:00','available',{stale:true,inquiry_allowed:true})],{freshness_mode:'interval',stale:true});
    assert.ok(inquiryPayload(d,[0,1]));
});
test('invalid geometry, date, limits and viewing contexts fail closed; midnight is exclusive',()=>{
    const d=day([slot('23:00','23:30'),slot('23:30','00:00','unknown',{inquiry_allowed:true})]);
    assert.ok(inquiryPayload(d,[0,1]));
    for(const extra of [{date:'2026-02-30'},{booking_enabled:false},{price_preview_only:true},{maximum_minutes:30},{minimum_minutes:90},{venue_court_id:0},{step_minutes:35}]){
        assert.equal(inquiryPayload({...d,...extra},[0,1]),null);
    }
    assert.equal(inquiryPayload(day([slot('23:30','24:00'),slot('24:00','00:30','unknown',{inquiry_allowed:true})]),[0,1]),null);
});
test('navigation and contacts accept only safe destinations',()=>{
    const base='https://dev.mskba.ru/venues/test';
    assert.equal(sameOriginUrl('/account/venue-pre-requests/123',base)?.origin,'https://dev.mskba.ru');
    for(const value of ['https://other.example/','//other.example/','javascript:alert(1)','https://name@dev.mskba.ru/','',null])assert.equal(sameOriginUrl(value,base),null);
    assert.deepEqual(publicContactLink({href:'mailto:manager@example.com',value:'manager@example.com'}),{href:'mailto:manager@example.com',value:'manager@example.com'});
    assert.ok(publicContactLink({href:'tel:+79991234567',value:'+7 999 123 45 67'}));
    for(const href of ['javascript:alert(1)','https://example.com','mailto:manager@example.com?subject=test','tel:123;ext=4'])assert.equal(publicContactLink({href,value:'x'}),null);
});
