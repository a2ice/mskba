import test from 'node:test';
import assert from 'node:assert/strict';
import {projectRequestContext,loadRequestContext} from '../../resources/themes/mskba_app/js/schedule-studio/request-context.js';
const baseUrl='https://dev.mskba.ru/account',expected={venueId:1,courtId:2,date:'2026-12-14',start:600,end:660};
const time={starts_at:'2026-12-14T07:00:00Z',ends_at:'2026-12-14T08:00:00Z'};
const fixture=()=>({venue_id:1,court_id:2,date:expected.date,start:600,end:660,timezone:'Europe/Moscow',
    bookings:[{booking_id:'b1',court_id:2,...time,status:'requested',manager:true,can_write_conversation:true,
        details_url:'/booking/b1',urls:{status:'/booking/b1/status',actions:{accept:'/booking/b1/accept'},conversation:{index:'/dialog',store:'/messages'}},requester:'secret',payment:'secret'}],
    inquiries:[{inquiry_id:'i1',court_id:2,...time,details_url:'/inquiry/i1',note:'secret'}]});

test('private context preserves allowed capabilities and strips extra data',()=>{
    const result=projectRequestContext(fixture(),expected,baseUrl),row=result.bookings[0];
    assert.equal(row.urls.actions.accept,'/booking/b1/accept');assert.equal(row.can_write_conversation,true);
    assert.equal(result.inquiries.length,1);assert(!JSON.stringify(result).includes('secret'));
    const readOnly=fixture();readOnly.bookings[0].manager=false;readOnly.bookings[0].can_write_conversation=false;
    const view=projectRequestContext(readOnly,expected,baseUrl).bookings[0];
    assert.deepEqual(view.urls.actions,{});assert.deepEqual(view.urls.conversation,{index:'/dialog'});
});
test('wrong context, foreign court, duplicate records and unsafe URLs are rejected',()=>{
    assert.throws(()=>projectRequestContext(fixture(),{...expected,start:630},baseUrl));
    const foreign=fixture();foreign.bookings[0].court_id=3;assert.throws(()=>projectRequestContext(foreign,expected,baseUrl));
    const duplicate=fixture();duplicate.bookings.push(duplicate.bookings[0]);assert.throws(()=>projectRequestContext(duplicate,expected,baseUrl));
    const unsafe=fixture();unsafe.inquiries[0].details_url='https://other.example/';assert.throws(()=>projectRequestContext(unsafe,expected,baseUrl));
    unsafe.inquiries[0].details_url='https://dev.mskba.ru//other.example/';assert.throws(()=>projectRequestContext(unsafe,expected,baseUrl));
});
test('loader uses exact same-origin scope, no cache and handles revoked rights',async()=>{
    const requests=[];
    const options={endpoint:'/requests',expected,baseUrl,fetcher:async(url,opts)=>{requests.push({url,opts});return {ok:true,json:async()=>fixture()};}};
    await loadRequestContext(options);
    assert.equal(requests[0].url.searchParams.get('court_id'),'2');assert.equal(requests[0].url.searchParams.get('start'),'600');
    assert.equal(requests[0].opts.cache,'no-store');assert.equal(requests[0].opts.credentials,'same-origin');
    await assert.rejects(loadRequestContext({...options,fetcher:async()=>({ok:false,status:403})}),e=>e.status===403);
    await assert.rejects(loadRequestContext({...options,expected:{...expected,end:1441}}));assert.equal(requests.length,1);
});
