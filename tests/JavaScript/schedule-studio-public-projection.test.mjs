import test from 'node:test';
import assert from 'node:assert/strict';
import {projectPublicDay, cellCategory, cellAt, isJoinable, matchesVisibility, loadPublicDays, loadCalendarDays, rememberPublicCalendarDay, readCachedCalendarDay} from '../../resources/themes/mskba_app/js/schedule-studio/public-projection.js';

const date='2026-12-07', court=42;
const payload=(slots,extra={})=>({date,venue_court_id:court,step_minutes:30,minimum_minutes:60,maximum_minutes:480,booking_enabled:true,slots,...extra});
const raw=(start='18:00',end='18:30',status='available',extra={})=>({starts_at:start,ends_at:end,status,selectable:true,price_minor:350000,...extra});

test('public event whitelist, no renter/private event leakage, server can_join',()=>{
    const result=projectPublicDay(payload([
        raw('18:00','18:30','booked',{booking_group:{key:'a',requester_login:'private',request_url:'/private',event:{public:false,title:'secret'}}}),
        raw('18:30','19:00','booked',{booking_group:{key:'b',event:{public:true,title:'Игра',participation:{can_join:true,state:'open'},organizer_user_id:999,internal_comment:'secret'}}}),
        raw('19:00','19:30','booked',{booking_group:{key:'c',event:{public:true,title:'Полная игра',participation:{can_join:false,state:'full'}}}}),
    ]),date,court);
    const privateSlot=result.slots.get(1080);
    assert.equal(privateSlot.event,null);
    assert.equal(privateSlot.selectable,false);
    assert(!JSON.stringify(privateSlot).includes('secret'));
    assert(!JSON.stringify(privateSlot).includes('private'));
    const open=result.slots.get(1110);
    assert(isJoinable(open));assert(matchesVisibility(open,'busy'));assert(matchesVisibility(open,'join'));
    assert.equal(open.groupKey,date+':b');assert(!('organizer_user_id' in open.event));assert(!('internal_comment' in open.event));
    assert(!isJoinable(result.slots.get(1140)));
});

test('requestable, unknown, stale and missing never count as free',()=>{
    const result=projectPublicDay(payload([raw(),raw('18:30','19:00','requestable'),raw('19:00','19:30','unknown'),raw('19:30','20:00','unavailable')]),date,court);
    assert.equal(cellCategory(result.slots.get(1080)),'free');
    assert.equal(cellCategory(result.slots.get(1110)),'request');
    assert(!matchesVisibility(result.slots.get(1110),'free'));
    assert.equal(cellCategory(result.slots.get(1140)),'unknown');
    assert.equal(cellCategory(result.slots.get(1170)),'closed');
    assert.equal(cellCategory(cellAt(result,{start:1200,end:1230})),'unknown');
    assert.equal(cellAt(result,{start:1080,end:1095}),null);
    const stale=projectPublicDay(payload([raw()],{stale:true}),date,court);
    assert.equal(cellCategory(stale.slots.get(1080)),'unknown');
    assert.equal(stale.slots.get(1080).selectable,false);
});

test('projection validates exact court, date, slot geometry and midnight',()=>{
    assert.throws(()=>projectPublicDay(payload([]),date,43));
    assert.throws(()=>projectPublicDay(payload([]),'2026-12-08',court));
    assert.throws(()=>projectPublicDay(payload([raw('18:15','18:45')]),date,court));
    assert.throws(()=>projectPublicDay(payload([raw(),raw()]),date,court));
    const result=projectPublicDay(payload([raw('23:30','00:00')]),date,court);
    assert.equal(result.slots.get(1410).end,1440);
});

test('month uses bounded batches and cache expires after five minutes',async()=>{
    let active=0,peak=0,calls=0,time=0;
    const cache=new Map();
    const fetcher=async url=>{
        calls++;active++;peak=Math.max(active,peak);
        const first=url.searchParams.get('date'),last=url.searchParams.get('calendar_until');
        assert.equal(url.searchParams.get('venue_court_id'),'42');
        assert.equal(url.searchParams.get('price_preview_only'),'1');
        const dates=[];for(let t=Date.parse(first);t<=Date.parse(last);t+=86400000)dates.push(new Date(t).toISOString().slice(0,10));
        assert(dates.length<=9);
        await new Promise(resolve=>setTimeout(resolve,5));active--;
        return {ok:true,json:async()=>({venue_court_id:court,scope:'whole',days:dates.filter(d=>d!=='2026-12-08').map(d=>payload([raw()],{date:d,scope:'whole',display_cache_seconds:300}))})};
    };
    const args={dayUrl:'/venues/1/schedule/day',courtId:court,dateRange:{from:date,to:'2027-01-06'},baseUrl:'https://dev.mskba.ru/venues/test',fetcher,pricePreviewOnly:true,cache,now:()=>time};
    const result=await loadPublicDays(args);
    assert.equal(result.days.size,30);assert.equal(result.errors.size,1);assert.equal(peak,2);assert.equal(calls,4);
    assert(!result.days.has('2026-12-08'));
    time=1000;await loadPublicDays(args);assert.equal(calls,5);
    time=301000;await loadPublicDays(args);assert.equal(calls,9);
    await assert.rejects(loadPublicDays({...args,dateRange:{from:date,to:'2027-01-07'}}),RangeError);
    await assert.rejects(loadPublicDays({...args,dayUrl:'https://other.example/day'}));
});

test('abort propagates rather than reporting cancelled requests as missing data',async()=>{
    const controller=new AbortController();controller.abort(new Error('cancelled'));
    await assert.rejects(loadPublicDays({dayUrl:'/day',courtId:court,dateRange:{from:date,to:date},baseUrl:'https://dev.mskba.ru',signal:controller.signal,fetcher:()=>{throw new Error('unexpected')}}),/cancelled/);
});

test('inquiry capability is independent of booking and never inferred for missing or blocked data',()=>{
    const result=projectPublicDay(payload([
        raw('18:00','18:30','unknown',{selectable:false,inquiry_allowed:true,price_minor:null}),
        raw('18:30','19:00','booked',{inquiry_allowed:true}),
        raw('19:00','19:30','unavailable',{inquiry_allowed:true}),
        raw('19:30','20:00','available',{selectable:false,inquiry_allowed:true,price_minor:null}),
        raw('20:00','20:30','unknown',{selectable:false}),
    ],{stale:true}),date,court);
    assert(matchesVisibility(result.slots.get(1080),'clarify'));
    assert(!result.slots.get(1080).selectable);
    assert(!matchesVisibility(result.slots.get(1080),'free'));
    assert(!matchesVisibility(result.slots.get(1110),'clarify'));
    assert(!matchesVisibility(result.slots.get(1140),'clarify'));
    assert(matchesVisibility(result.slots.get(1170),'clarify'));
    assert(!matchesVisibility(result.slots.get(1200),'clarify'));
    assert(!matchesVisibility(null,'clarify'));
});

test('composite snapshot exposes only explicitly fresh source cells for booking',()=>{
    const result=projectPublicDay(payload([
        raw('18:00','18:30','available',{stale:false}),
        raw('18:30','19:00','available',{stale:true,inquiry_allowed:true}),
        raw('19:00','19:30','available'),
        raw('19:30','20:00','booked',{stale:true}),
    ],{stale:true,freshness_mode:'interval',refresh_state:'failed'}),date,court);
    assert(result.slots.get(1080).selectable);
    assert(matchesVisibility(result.slots.get(1080),'free'));
    assert(!result.slots.get(1110).selectable);
    assert(matchesVisibility(result.slots.get(1110),'clarify'));
    assert(!matchesVisibility(result.slots.get(1140),'free'));
    assert(!result.slots.get(1140).selectable);
    assert(matchesVisibility(result.slots.get(1170),'busy'));
});

test('half picker rejects a whole or other half projection including a missing scope',async()=>{
    assert.throws(()=>projectPublicDay(payload([raw()]),date,court,'half_b'));
    assert.throws(()=>projectPublicDay(payload([raw()],{scope:'whole'}),date,court,'half_b'));
    assert.throws(()=>projectPublicDay(payload([raw()],{scope:'half_a'}),date,court,'half_b'));
    const result=await loadPublicDays({dayUrl:'/day',courtId:court,scope:'half_b',dateRange:{from:date,to:date},
        baseUrl:'https://dev.mskba.ru',fetcher:async url=>{
            assert.equal(url.searchParams.get('scope'),'half_b');
            return {ok:true,json:async()=>({venue_court_id:court,scope:'half_b',days:[payload([raw()],{scope:'half_b'})]})};
        }});
    assert.equal(result.days.get(date).scope,'half_b');
    assert.equal(result.errors.size,0);
});

test('initial day is reused by warm opening without caching owner permissions or private details',()=>{
    const cache=new Map(),options={dayUrl:'/venues/1/schedule/day',courtId:court,date,scope:'whole',timezone:'Europe/Moscow',baseUrl:'https://dev.mskba.ru/'};
    const input=payload([raw('18:00','18:30','booked',{booking_group:{key:'group',request_url:'/private',requester_login:'secret',event:{public:false,title:'secret'}}})],{scope:'whole',timezone:'Europe/Moscow',display_cache_seconds:300,price_preview:{total_minor:1}});
    rememberPublicCalendarDay(options,input,{cache,started:0,now:()=>1});
    const cached=readCachedCalendarDay(options,{cache,now:()=>1000});
    assert(cached);assert.equal(cached.price_preview,undefined);
    assert.deepEqual(cached.slots[0].booking_group,{key:'group',event:null});
    assert.equal(readCachedCalendarDay({...options,courtId:999},{cache,now:()=>1000}),null);
    assert.equal(readCachedCalendarDay({...options,pricePreviewOnly:true},{cache,now:()=>1000}),null);
    assert.equal(readCachedCalendarDay(options,{cache,now:()=>300000}),null);
});

test('private claim details bypass the public cache and cannot leak into public day projection',async()=>{
    const cache=new Map();
    const claim={starts_at:'18:00',ends_at:'18:30',status:'pending',label:'На рассмотрении',mine:true,conversation_url:'/private/claim'};
    const data=payload([raw('18:00','18:30','booked',{external_claim_allowed:true})],{scope:'whole',display_cache_seconds:300,external_claims:[claim]});
    let calls=0;
    const args={dayUrl:'/day',courtId:court,dateRange:{from:date,to:date},baseUrl:'https://dev.mskba.ru',cache,now:()=>1,fetcher:async url=>{
        calls++;
        return {ok:true,json:async()=>({venue_court_id:court,scope:'whole',days:[data]})};
    }};
    const privateResult=await loadCalendarDays({...args,privateClaims:true});
    assert.equal(privateResult.days.get(date).external_claims[0].status,'pending');
    assert.equal(cache.size,0);
    const {projectDayDialog}=await import('../../resources/themes/mskba_app/js/schedule-studio/day-dialog-context.js');
    assert.equal(projectDayDialog(data).slots.get(1080).ownClaim.status,'pending');
    assert.equal(projectDayDialog(data).slots.get(1080).externalClaimAllowed,false);
    assert.deepEqual(projectDayDialog(data,{readOnly:true}).slots.get(1080).claims,[]);
    const publicResult=await loadCalendarDays(args);
    assert(!JSON.stringify(publicResult.days.get(date)).includes('/private/claim'));
    assert(!JSON.stringify([...cache]).includes('/private/claim'));
    assert(!JSON.stringify([...projectPublicDay(data,date,court).slots]).includes('/private/claim'));
    await loadCalendarDays({...args,privateClaims:true});
    assert.equal(calls,3);
});

test('unknown priced slots stay unknown and selectable only in price preview',()=>{
    const slots=[raw('18:00','18:30','unknown'),raw('18:30','19:00','unknown',{selectable:false}),raw('19:00','19:30','unknown',{price_minor:null}),raw('19:30','20:00','booked')];
    const normal=projectPublicDay(payload(slots),date,court);
    const preview=projectPublicDay(payload(slots,{price_preview_enabled:true}),date,court);
    assert.equal(normal.slots.get(1080).selectable,false);
    assert.equal(preview.slots.get(1080).selectable,true);
    assert.equal(cellCategory(preview.slots.get(1080)),'unknown');
    assert(!matchesVisibility(preview.slots.get(1080),'free'));
    for(const minute of [1110,1140,1170])assert.equal(preview.slots.get(minute).selectable,false);
    assert.equal(projectPublicDay(payload(slots,{price_preview_enabled:true,stale:true}),date,court).slots.get(1080).selectable,false);
});

test('isolated private display cache reuses short-lived authorized day data without mixing public results',async()=>{
    const cache=new Map(),privateCache=new Map();
    let time=1000,calls=0;
    const claim={starts_at:'18:00',ends_at:'18:30',status:'pending',label:'Pending',mine:true,conversation_url:'/private/claim',comment:'secret'};
    const data=payload([raw('18:00','18:30','booked',{owned_rental_allowed:true,booking_group:{key:'g',request_url:'/private/booking'}})],{scope:'whole',display_cache_seconds:300,external_claims:[claim]});
    const args={dayUrl:'/day',courtId:court,dateRange:{from:date,to:date},baseUrl:'https://dev.mskba.ru',cache,privateCache,now:()=>time,fetcher:async url=>{
        calls++;
        return {ok:true,json:async()=>({venue_court_id:court,scope:'whole',days:[data]})};
    }};
    await loadCalendarDays({...args,privateClaims:true});
    const warm=await loadCalendarDays({...args,privateClaims:true});
    assert.equal(calls,1);
    assert.equal(warm.days.get(date).slots[0].owned_rental_allowed,true);
    assert.equal(warm.days.get(date).external_claims[0].conversation_url,'/private/claim');
    assert.equal(warm.days.get(date).external_claims[0].comment,undefined);
    assert.equal(warm.days.get(date).slots[0].booking_group.request_url,undefined);
    assert.equal(cache.size,0);
    await loadCalendarDays(args);
    assert.equal(calls,2);
    assert(!JSON.stringify([...cache]).includes('/private/'));
    time+=60001;
    await loadCalendarDays({...args,privateClaims:true});
    assert.equal(calls,3);
});
