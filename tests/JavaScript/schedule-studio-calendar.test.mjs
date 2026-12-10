import test from 'node:test';
import assert from 'node:assert/strict';
import {
    scheduleDates, weekColumns, scheduleRows, selectionDates, selectionSlots,
} from '../../resources/themes/mskba_app/js/schedule-studio/calendar.js';

test('fixed inclusive range crosses month/year without browser timezone effects', () => {
    assert.deepEqual(scheduleDates({from:'2026-12-30',to:'2027-01-02'}), [
        '2026-12-30','2026-12-31','2027-01-01','2027-01-02',
    ]);
    assert.throws(() => scheduleDates({from:'2026-02-30',to:'2026-03-01'}), RangeError);
    assert.throws(() => scheduleDates({from:'2026-12-01',to:'2026-12-05'}, 4), RangeError);
    assert.throws(() => scheduleDates({from:'2026-12-02',to:'2026-12-01'}), RangeError);
});

test('weeks start Monday and preserve the exact visible date columns', () => {
    const dates = scheduleDates({from:'2026-12-05',to:'2026-12-09'});
    const groups = weekColumns(dates);
    assert.deepEqual(groups.map(g => g.start), ['2026-11-30','2026-12-07']);
    assert.deepEqual(groups.flatMap(g => g.dates), dates);
});

test('time range contains only complete cells and allows 24:00', () => {
    assert.deepEqual(scheduleRows(30,{from:'09:15',to:'10:45'}), [{start:570,end:600},{start:600,end:630}]);
    assert.deepEqual(scheduleRows(60,{from:'23:00',to:'24:00'}), [{start:1380,end:1440}]);
    assert.equal(scheduleRows(15).length,96);
    assert.deepEqual(scheduleRows(30,{from:'10:05',to:'10:20'}),[]);
    assert.throws(() => scheduleRows(30,{from:'24:01',to:'24:00'}), RangeError);
});

const dates = scheduleDates({from:'2026-12-01',to:'2026-12-31'});
const rows = scheduleRows(30,{from:'09:00',to:'22:00'});
const selection = {day:'2026-12-07',fromDay:'2026-12-07',toDay:'2026-12-07',start:1080,end:1260};

test('weekday recurrence never leaves displayed range', () => {
    assert.deepEqual(selectionDates(dates,selection,'weekday','period'), [
        '2026-12-07','2026-12-14','2026-12-21','2026-12-28',
    ]);
    assert.equal(selectionSlots(dates,rows,selection,'workday','period').length,23*6);
    assert.equal(selectionSlots(dates,rows,selection,'week','week').length,7*6);
});

test('full column respects configured visible hours, including repeated columns', () => {
    assert.equal(selectionSlots(dates,rows,selection,'column','week').length,26);
    assert.equal(selectionSlots(dates,rows,selection,'column','period').length,4*26);
    assert.equal(selectionSlots(dates,rows,selection,'column','period')[0].start,540);
});

test('cross-day selection clipped to the rendered interval', () => {
    const visible = scheduleDates({from:'2026-12-07',to:'2026-12-08'});
    const result = selectionSlots(visible,rows,{...selection,fromDay:'2026-12-06',toDay:'2026-12-10',start:480,end:1380});
    assert.equal(result.length,2*26);
    assert.equal(result.at(-1).end,1320);
    assert.deepEqual(selectionSlots(visible,rows,{...selection,day:'2026-12-10'}),[]);
});

test('weekend/weekday scope follows active column', () => {
    assert.deepEqual(selectionDates(dates,selection,'weekend','period'),[]);
    const saturday = {...selection,day:'2026-12-12'};
    assert.equal(selectionDates(dates,saturday,'weekend','period').length,8);
    assert.deepEqual(selectionDates(dates,saturday,'workday','period'),[]);
});


test('browse horizon supports later dates without enlarging a request beyond nine days',async()=>{
    const {calendarBounds,calendarWindow}=await import('../../resources/themes/mskba_app/js/schedule-studio/calendar.js');
    assert.deepEqual(calendarWindow('2026-12-07','2027-03-07','2027-02-01'),{from:'2027-02-01',to:'2027-02-09'});
    assert.deepEqual(calendarWindow('2026-12-07','2027-03-07','2027-03-06'),{from:'2027-03-06',to:'2027-03-07'});
    assert.throws(()=>calendarWindow('2026-12-07','2027-03-07','2027-03-08'));
    assert.throws(()=>calendarWindow('2026-12-07','2027-03-07','2027-02-30'));
    assert.throws(()=>calendarBounds('2026-12-07','2028-12-07'));
    assert.throws(()=>calendarWindow('2026-12-07','2027-03-07','2027-02-01',10));
});

test('studio windows keep a selected date visible, shift without gaps, and stop at policy horizon',async()=>{
    const {studioWindow,shiftStudioWindow}=await import('../../resources/themes/mskba_app/js/schedule-studio/calendar.js');
    const bounds={from:'2026-12-08',to:'2027-03-03'};
    const range=studioWindow(bounds.from,bounds.to,'2026-12-10');
    assert.deepEqual(range,{from:'2026-12-08',to:'2027-01-07'});
    assert.deepEqual(studioWindow(bounds.from,bounds.to,'2026-12-15',range),range);
    assert.equal(shiftStudioWindow(bounds,range,-1),null);
    const next=studioWindow(bounds.from,bounds.to,shiftStudioWindow(bounds,range,1));
    assert.deepEqual(next,{from:'2027-01-08',to:'2027-02-07'});
    assert.equal(shiftStudioWindow(bounds,next,-1),bounds.from);
    assert.throws(()=>studioWindow(bounds.from,bounds.to,'2027-03-04'));
});

test('dense public row window keeps full scroll geometry and bounded overscan',async()=>{
    const {studioRowWindow}=await import('../../resources/themes/mskba_app/js/schedule-studio/calendar.js');
    assert.deepEqual(studioRowWindow(288,0,518,37),{from:0,to:24,top:0,bottom:9768});
    const middle=studioRowWindow(288,3700,518,37);
    assert.deepEqual(middle,{from:90,to:124,top:3330,bottom:6068});
    const end=studioRowWindow(288,10138,518,37);
    assert.equal(end.to,288);assert.equal(end.bottom,0);
    for(const window of [middle,end])assert.equal(window.top+(window.to-window.from)*37+window.bottom,288*37);
    assert.throws(()=>studioRowWindow(288,0,500,0));
});

test('single-day calendar stays on exactly one date and moves by one day',async()=>{
    const {studioWindow,shiftStudioWindow}=await import('../../resources/themes/mskba_app/js/schedule-studio/calendar.js');
    const bounds={from:'2026-12-10',to:'2027-01-20'};
    const range=studioWindow(bounds.from,bounds.to,'2026-12-13',null,1);
    assert.deepEqual(range,{from:'2026-12-13',to:'2026-12-13'});
    assert.equal(shiftStudioWindow(bounds,range,-1,1),'2026-12-12');
    assert.equal(shiftStudioWindow(bounds,range,1,1),'2026-12-14');
    const first=studioWindow(bounds.from,bounds.to,bounds.from,null,1);
    assert.equal(shiftStudioWindow(bounds,first,-1,1),null);
    const last=studioWindow(bounds.from,bounds.to,bounds.to,null,1);
    assert.equal(shiftStudioWindow(bounds,last,1,1),null);
});

test('initial calendar batches contain the preferred date and the nearest visible days',async()=>{
    const {initialCalendarWindow}=await import('../../resources/themes/mskba_app/js/schedule-studio/calendar.js');
    const range={from:'2026-12-10',to:'2027-01-09'};
    assert.deepEqual(initialCalendarWindow(range,'2026-12-13'),{from:'2026-12-13',to:'2026-12-16'});
    assert.deepEqual(initialCalendarWindow(range,'2027-01-09'),{from:'2027-01-06',to:'2027-01-09'});
    assert.deepEqual(initialCalendarWindow({from:'2026-12-10',to:'2026-12-10'},'2026-12-10'),{from:'2026-12-10',to:'2026-12-10'});
});
