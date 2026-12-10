import {test} from 'node:test';
import assert from 'node:assert/strict';
// Run the venue description UI contract alongside the standard venue rental suite.
import './venue-description-lightbox.test.mjs';
import {readFileSync} from 'node:fs';
import {rentalDefaults, rangeSlots, eligibleRuns, summarizeRental, groupRentalSlots, searchHorizon, searchCourtRange, chooseRentalCourt} from '../../resources/themes/mskba_app/js/venue-rental-search-logic.js';
const date = '2026-11-20';
const slot = (starts_at, ends_at, status='available', selectable=status==='available') => ({starts_at,ends_at,status,selectable});
const day = (slots, overrides={}) => ({date,slots,step_minutes:30,minimum_minutes:60,maximum_minutes:180,booking_enabled:true,stale:false,...overrides});
const range = {from:date,to:date,fromTime:'00:00',toTime:'23:59'};
test('rental defaults are Moscow wall time, lead plus ten minutes and midnight rollover',()=>{
    assert.deepEqual(rentalDefaults(Date.parse('2026-11-20T10:00:00Z'),120,30,'Europe/Moscow'),{today:date,date,time:'15:10',maxDate:'2026-11-28'});
    assert.equal(rentalDefaults(Date.parse('2026-11-20T19:00:00Z'),120,30,'Europe/Moscow').date,'2026-11-21');
    assert.equal(rentalDefaults(Date.parse('2026-11-20T19:00:00Z'),120,30,'Europe/Moscow').time,'00:00');
    assert.equal(rentalDefaults(Date.parse('2026-11-20T20:40:00Z'),0,30,'Europe/Moscow').date,'2026-11-21');
    assert.equal(rentalDefaults(Date.parse('2026-11-20T10:00:30Z'),120,30,'Europe/Moscow').time,'15:11');
});
test('last slot up to midnight remains included; an explicit midnight end means start of day',()=>{
    const data=day([slot('23:00','23:30'),slot('23:30','24:00')]);
    assert.equal(rangeSlots(data,range).length,2);
    assert.equal(rangeSlots(data,{...range,toTime:'00:00'}).length,0);
    assert.equal(rangeSlots(data,{...range,fromTime:'23:15'}).length,1);
    assert.equal(eligibleRuns(data,{...range,fromTime:'23:15'}).length,0);
    assert.equal(eligibleRuns(data,range).length,2);
});
test('occupied runs collapse across unrelated booking keys, but unknown and gaps are separate',()=>{
    const slots=[slot('10:00','10:30'),slot('10:30','11:00','booked'),slot('11:00','11:30','booked'),slot('11:30','12:00','unknown'),slot('12:00','12:30','booked')];
    assert.deepEqual(groupRentalSlots(slots).map(x=>x.count),[1,2,1,1]);
    assert.equal(eligibleRuns(day(slots),range).length,0);
});
test('night and off-peak supply cannot trigger a prime-time congratulation',()=>{
    const night=day([slot('00:00','00:30'),slot('00:30','01:00'),slot('18:00','18:30','booked')]);
    assert.match(summarizeRental([night],range),/ночью|утром/);
    const off=day([slot('10:00','10:30'),slot('10:30','11:00'),slot('18:00','18:30','booked')]);
    assert.match(summarizeRental([off],range),/прайм-тайм/);
    const prime=day([slot('18:00','18:30'),slot('18:30','19:00')]);
    assert.match(summarizeRental([prime],range),/повезло/);
    assert.match(summarizeRental([day(prime.slots,{stale:true})],range),/не удалось подтвердить/i);
    const weekend=day([slot('10:00','10:30'),slot('10:30','11:00')],{date:'2026-11-21'});
    assert.match(summarizeRental([weekend],{...range,from:'2026-11-21',to:'2026-11-21'}),/повезло/);
});
test('rental CTA uses the new wizard even for one hall and preserves legacy quote',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const js=read('resources/themes/mskba_app/js/venue-rental-search.js');
    const view=read('resources/themes/mskba_app/views/pages/venues/partials/rental-day-dialog.blade.php');
    const wizard=read('resources/themes/mskba_app/views/pages/venues/partials/rental-search-dialog.blade.php');
    assert.match(js,/data-venue-rental-open/);
    assert.match(js,/back:\(\) => open\(false\)/);
    assert.match(read('resources/themes/mskba_app/views/pages/venues/show.blade.php'),/\$venue->selectedCourt\['id'\]/);
    assert.match(view,/data-rental-result-back/);
    assert.match(view,/route\('venues.rental.quote'/);
    assert.match(wizard,/mskba-wizard__progress/);
    assert.match(wizard,/data-rental-end-fields hidden/);
});

test('preferred calendar cards alone have compact inset and 90 percent typography',()=>{
    const css=readFileSync(new URL('../../resources/themes/mskba_app/css/venue-detail.css',import.meta.url),'utf8');
    assert.match(css,/\.app-venue-day-dialog__date-item\[data-rental-preference\]\s*\{[^}]*box-sizing:border-box;[^}]*padding:5px/s);
    assert.match(css,/\.app-venue-day-dialog__date-item\[data-rental-preference\]>\.app-venue-day-dialog__date\s*\{[^}]*min-height:51px;[^}]*font-size:90%/s);
    assert.match(css,/\[data-rental-preference\] \.app-venue-day-dialog__date-hours\s*\{\s*font-size:9\.9px;/s);
});

test('venue availability stays read-only and draft uses shared price calendar',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const funnel=read('resources/views/components/venue-play-funnel.blade.php');
    const quick=read('resources/themes/mskba_app/js/event-quick-create.js');
    const editor=read('resources/themes/mskba_app/js/event-draft-editor.js');
    const rental=read('resources/themes/mskba_app/js/venue-rental-search.js');
    const detail=read('resources/themes/mskba_app/js/venue-detail.js');
    assert.match(funnel,/data-venue-play-step="choice"/);
    assert.match(funnel,/data-venue-play-list-back/);
    assert.doesNotMatch(funnel,/data-venue-availability-open/);
    assert.match(funnel,/data-venue-favorite-footer/);
    assert.match(quick,/starts_at:starts.value\|\|null/);
    assert.match(editor,/new Option\('Любой зал',''\)/);
    assert.match(editor,/mountVenueDayBooking\(dayDialog,\{previewOnly:true\}\)/);
    assert.match(rental,/readOnly, courts:relevant/);
    assert.match(detail,/!rentalSearch\?\.readOnly && \(priceOnly \? !!response\?\.price_preview_enabled : !!response\?\.booking_enabled\)/);
    assert.match(detail,/bookingButton.hidden = !!rentalSearch.readOnly/);
});

test('compact event dialog has no wizard or mandatory venue and date, and never creates games',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const js=read('resources/themes/mskba_app/js/event-quick-create.js');
    const view=read('resources/views/components/event-quick-create.blade.php');
    const venue=read('resources/views/components/event-predictive-venue-field.blade.php');
    assert.match(view,/route\('events.drafts.store'\)/);
    assert.match(view,/name="title"[^>]*required[^>]*value="Игра"/);
    assert.match(view,/components.event-preliminary-datetime/);
    assert.doesNotMatch(view,/data-quick-step|data-quick-schedule-enabled|data-game-plan/);
    assert.doesNotMatch(venue,/type="search" required/);
    assert.match(js,/venue_id:venue.value\|\|null/);
    assert.match(js,/starts_at:starts.value\|\|null/);
    assert.match(js,/choices.length===1/);
    assert.doesNotMatch(js,/data.games|Date.now\(\)\+\(lead/);
});

test('unverified venue time can be requested without announcing confirmed availability',()=>{
    const data=day([slot('18:00','18:30','requestable',true),slot('18:30','19:00','requestable',true),slot('19:00','19:30','booked')],{occupancy_requires_confirmation:true});
    assert.equal(eligibleRuns(data,range).length,2);
    assert.match(summarizeRental([data],range),/Занятость уточняется/);
    assert.equal(eligibleRuns({...data,stale:true},range).length,0);
    assert.equal(eligibleRuns(day([slot('18:00','18:30','unknown',true),slot('18:30','19:00','unknown',true)]),range).length,0);
});

test('price preview reuses both rental dialogs and cannot submit a reservation',()=> {
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const template=read('resources/themes/mskba_app/views/pages/venues/partials/rental-day-dialog.blade.php');
    const quick=read('resources/themes/mskba_app/js/event-draft-editor.js');
    const detail=read('resources/themes/mskba_app/js/venue-detail.js');
    assert.match(template,/@if\(\$rentalPricePreview\)\s*<form method="dialog"/);
    assert.match(quick,/mountVenueDayBooking\(dayDialog,\{previewOnly:true\}\)/);
    assert.match(quick,/signalChange\(rentPrice\)/);
    assert.match(quick,/starts.value=selection.starts_at/);
    assert.match(quick,/court.value=String\(selection.venue_court_id\)/);
    assert.match(detail,/if \(previewOnly\) \{\s*event\.preventDefault\(\)/);
    assert.match(detail,/price_preview_only/);
    assert.doesNotMatch(detail,/button\.scrollIntoView/);
});

test('planning can select known intervals without booking permission; standard search cannot',()=>{
    const slots=[slot('18:00','18:30'),slot('18:30','19:00')];
    assert.equal(eligibleRuns(day(slots,{booking_enabled:false}),range).length,0);
    assert.equal(eligibleRuns(day(slots,{booking_enabled:false,price_preview_enabled:true}),range).length,2);
    assert.equal(eligibleRuns(day(slots,{booking_enabled:false,price_preview_enabled:true,stale:true}),range).length,0);
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const editor=read('resources/themes/mskba_app/js/event-draft-editor.js');
    const view=read('resources/views/components/event-draft-editor.blade.php');
    assert.match(view,/data-draft-schedule-preview hidden/);
    assert.match(editor,/if\(scheduleLink\)scheduleLink.hidden=!canPreview/);
    assert.match(editor,/if\(priceLink\)priceLink.hidden=!\(canPreview&&rentEnabled.value==='1'&&field\('is_paid'\).value==='1'\)/);
    assert.match(editor,/allowApply:!hasBooking/);
    assert.match(read('resources/themes/mskba_app/js/venue-rental-search.js'),/if \(onApplyPrice\) url.searchParams.set\('price_preview_only','1'\)/);
    assert.match(read('resources/themes/mskba_app/js/venue-detail.js'),/if \(previewOnly\) url.searchParams.set\('price_preview_only','1'\)/);
});

test('mixed freshness permits a contiguous confirmed run but not its stale neighbors',()=>{
    const slots=[{...slot('10:00','10:30'),stale:false},{...slot('10:30','11:00'),stale:false},
        {...slot('11:00','11:30'),stale:true},slot('11:30','12:00')];
    const data=day(slots,{stale:true,freshness_mode:'interval'});
    assert.deepEqual(eligibleRuns(data,range),slots.slice(0,2));
    assert.match(summarizeRental([data],range),/часть расписания/);
});


test('search dates follow court horizon and never query outside the selected hall',()=>{
    const fallback='2026-11-28';
    const courts=[{id:1,calendarMaxDate:'2026-12-07'},{id:2,calendarMaxDate:'2027-01-20'}];
    assert.equal(searchHorizon(courts,fallback),'2027-01-20');
    const criteria={from:'2026-12-05',to:'2026-12-12',fromTime:'12:00',toTime:'18:00'};
    assert.deepEqual(searchCourtRange(courts[0],criteria,fallback),{...criteria,to:'2026-12-07',toTime:'23:59'});
    assert.deepEqual(searchCourtRange(courts[1],criteria,fallback),criteria);
    assert.equal(searchCourtRange(courts[0],{...criteria,from:'2026-12-08'},fallback),null);
    assert.equal(searchCourtRange({id:3},criteria,fallback),null);
});

test('portal timezone comes from server, not browser or a fixed UTC+3 offset',()=>{
    const now=Date.parse('2026-11-20T21:00:00Z');
    assert.equal(rentalDefaults(now,0,30,'Europe/Moscow').today,'2026-11-21');
    assert.equal(rentalDefaults(now,0,30,'UTC').today,'2026-11-20');
    assert.equal(rentalDefaults(now,0,30,'UTC').time,'21:10');
    assert.throws(()=>rentalDefaults(now,0,30));
});

test('auto court selection ranks nearest verified contiguous start, ties by supplied court order',()=>{
    const hours=(start,end)=>[slot(start,end)];
    const early=day([...hours('13:00','13:30'),...hours('13:30','14:00')]);
    const later=day([slot('14:00','14:30'),slot('14:30','15:00')]);
    const preference={...range,fromTime:'13:00'};
    assert.deepEqual(chooseRentalCourt([{id:1,days:[later]},{id:2,days:[early]}],preference),{courtId:2,date,time:'13:00'});
    assert.deepEqual(chooseRentalCourt([{id:9,days:[early]},{id:2,days:[early]}],preference),{courtId:9,date,time:'13:00'});
});
test('auto selection ignores short, non-contiguous, stale, inquiry-only and price-only runs',()=>{
    const valid=day([slot('15:00','15:30'),slot('15:30','16:00')]);
    const early=[slot('13:00','13:30'),slot('13:30','14:00')];
    const candidates=[
        day([slot('13:00','13:30'),slot('14:00','14:30')]),
        day(early,{stale:true}),
        day(early,{refresh_state:'failed'}),
        day(early,{freshness_mode:'interval'}),
        day(early,{occupancy_requires_confirmation:true}),
        day(early.map(s=>({...s,status:'requestable'}))),
        day(early,{booking_enabled:false,price_preview_enabled:true}),
        day(early,{minimum_minutes:90}),
    ].map((data,index)=>({id:index+1,days:[data]}));
    assert.equal(chooseRentalCourt(candidates,range),null);
    assert.deepEqual(chooseRentalCourt([...candidates,{id:20,days:[valid]}],range),{courtId:20,date,time:'15:00'});
    assert.deepEqual(chooseRentalCourt([{id:1,days:[day(early.map(s=>({...s,stale:false})),{freshness_mode:'interval',stale:true})]}],range),{courtId:1,date,time:'13:00'});
});
test('auto selection falls forward across days only inside lookup bounds',()=>{
    const tomorrow='2026-11-21',later='2026-11-22';
    const free=[slot('07:00','07:30'),slot('07:30','08:00')];
    const candidates=[{id:1,days:[day(free,{date:later})]},{id:2,days:[day(free,{date:tomorrow})]}];
    assert.equal(chooseRentalCourt(candidates,range),null);
    assert.deepEqual(chooseRentalCourt(candidates,{...range,to:later,fromTime:'13:00'}),{courtId:2,date:tomorrow,time:'07:00'});
});

test('price-only search can select unknown contiguous intervals without changing booking availability',()=>{
    const slots=[slot('10:00','10:30','unknown',true),slot('10:30','11:00','unknown',true),slot('11:00','11:30','booked',true)];
    assert.equal(eligibleRuns(day(slots),range).length,0);
    assert.deepEqual(eligibleRuns(day(slots,{price_preview_enabled:true}),range),slots.slice(0,2));
    assert.equal(eligibleRuns(day(slots,{price_preview_enabled:true,stale:true}),range).length,0);
});
