import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
const root=new URL('../../resources/themes/mskba_app/js/schedule-studio/',import.meta.url);
const searchSource=await readFile(new URL('../venue-rental-search-logic.js',root),'utf8');
const search='data:text/javascript;base64,'+Buffer.from(searchSource).toString('base64');
const calendarSource=(await readFile(new URL('calendar.js',root),'utf8')).replace("'../venue-rental-search-logic.js'",JSON.stringify(search));
const calendar='data:text/javascript;base64,'+Buffer.from(calendarSource).toString('base64');
const displaySource=(await readFile(new URL('studio-display.js',root),'utf8')).replace("'./calendar.js'",JSON.stringify(calendar)).replace("'../venue-rental-search-logic.js'",JSON.stringify(search));
const {readStudioDisplay,readStudioContext,moveScheduleMonth}=await import('data:text/javascript;base64,'+Buffer.from(displaySource).toString('base64'));
test('display presets and independent overrides do not change calendar geometry',()=>{
    assert.deepEqual(readStudioDisplay({layout:'compact',header:true,prices:false}),{header:true,toolbar:false,navigation:false,venue:false,legend:false,prices:false,density:'compact'});
    const result=readStudioContext({dateRange:{from:'2026-12-10',to:'2026-12-14'},timeRange:{from:'10:00',to:'14:30'},display:{layout:'embedded',toolbar:true}});
    assert.deepEqual(result.initialRange,{from:'2026-12-10',to:'2026-12-14'});
    assert.deepEqual(result.initialTimeRange,{from:'10:00',to:'14:30'});
    assert.equal(result.display.toolbar,true);
    assert.throws(()=>readStudioContext({timeRange:{from:'10:00',to:'09:00'}}));
    assert.throws(()=>readStudioContext({dateRange:{from:'2026-01-01',to:'2026-03-01'}}));
});
test('month navigation preserves bounded range length and clamps leap-day calendar',()=>{
    assert.deepEqual(moveScheduleMonth({from:'2026-01-31',to:'2026-02-06'},1),{from:'2026-02-28',to:'2026-03-06'});
    assert.deepEqual(moveScheduleMonth({from:'2028-03-31',to:'2028-04-02'},-1),{from:'2028-02-29',to:'2028-03-02'});
});
