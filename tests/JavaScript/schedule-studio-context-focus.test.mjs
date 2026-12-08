import test from 'node:test';
import assert from 'node:assert/strict';
import {readScheduleFocus,resolveScheduleFocus} from '../../resources/themes/mskba_app/js/schedule-studio/context-focus.js';

const date='2026-12-14', targets=[{id:'',label:'Площадка'},{id:'42',label:'Зал'}];
const valid='?court=42&focus_date='+date+'&focus_start=600&focus_end=660';
const focus={courtId:'42',date,start:600,end:660};
const slot=start=>({date,start,end:start+30,protected:true});
const grid={dates:[date],step:30,days:new Map([[date,{slots:new Map([600,630,660].map(start=>[start,slot(start)]))}]])};

test('context preserves the authorized court and exact date and minute bounds',()=>{
    assert.deepEqual(readScheduleFocus(valid,targets),focus);
    assert.deepEqual(readScheduleFocus(valid.replace('court=42&',''),targets),{...focus,courtId:''});
    assert.deepEqual(readScheduleFocus(valid.replace('focus_start=600&focus_end=660','focus_start=1410&focus_end=1440'),targets),{...focus,start:1410,end:1440});
});
test('unavailable targets never become another court or a venue-wide selection',()=>{
    assert.equal(readScheduleFocus(valid,[targets[0]]),null);
    assert.equal(readScheduleFocus(valid.replace('court=42&',''),[targets[1]]),null);
    assert.equal(readScheduleFocus(valid.replace('court=42','court=43'),targets),null);
});
test('malformed dates or bounds do not initiate an automatic selection',()=>{
    for(const search of [valid.replace(date,'2026-02-30'),valid.replace('600','-1'),valid.replace('660','1441'),valid.replace('660','600'),valid.replace('600','6e2'),valid.replace('&focus_end=660',''),''])assert.equal(readScheduleFocus(search,targets),null);
});
test('focus selects exactly the existing cells including protected cells for inspection',()=>{
    const match=resolveScheduleFocus(grid,focus);
    assert.deepEqual(match.selection,{day:date,fromDay:date,toDay:date,start:600,end:660});
    assert.equal(match.first,grid.days.get(date).slots.get(600));
    assert.equal(match.last,grid.days.get(date).slots.get(630));
    assert.equal(match.first.protected,true);
});
test('unaligned, incomplete, or different-day grids never silently enlarge a range',()=>{
    assert.equal(resolveScheduleFocus(grid,{...focus,start:610}),null);
    assert.equal(resolveScheduleFocus(grid,{...focus,end:650}),null);
    assert.equal(resolveScheduleFocus(grid,{...focus,date:'2026-12-15'}),null);
    assert.equal(resolveScheduleFocus({...grid,dates:[date,'2026-12-15']},focus),null);
    assert.equal(resolveScheduleFocus({...grid,days:new Map([[date,{slots:new Map([[600,slot(600)]])}]])},focus),null);
});
