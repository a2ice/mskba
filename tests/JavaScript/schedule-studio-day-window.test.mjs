import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {scheduleDates} from '../../resources/themes/mskba_app/js/schedule-studio/calendar.js';
import {projectDayDialog} from '../../resources/themes/mskba_app/js/schedule-studio/day-dialog-context.js';
import {groupDayBookingSlots} from '../../resources/themes/mskba_app/js/venue-day-booking-groups.js';

const source=readFileSync(new URL('../../resources/themes/mskba_app/js/schedule-studio/day-dialog-grid.js',import.meta.url),'utf8')
    .replace(/^import .*;\s*$/gm,'').replace('export function mountDayDialogGrid','function mountDayDialogGrid');
const from='2026-12-08',to='2026-12-10',next='2026-12-09';
const makeDay=(date,overrides={})=>({date,venue_court_id:42,scope:'whole',timezone:'Europe/Moscow',step_minutes:30,minimum_minutes:60,maximum_minutes:180,booking_enabled:true,
    slots:[{starts_at:'10:00',ends_at:'10:30',status:'available',selectable:true,price_minor:100000}],...overrides});
function mount(loadDay,{initial=makeDay(from),compact=false,singleDay=false}={}){
    const raw=initial,legacy={hidden:false},children=[legacy],host={querySelector:()=>null,remove(){children.splice(children.indexOf(this),1);}}, classes=new Set();
    const grid={children,append(node){children.push(node);},classList:{add:key=>classes.add(key),remove:key=>classes.delete(key)}};
    const selected=[],other=[],occupied=[];let render;
    const context={document:{createElement:()=>host},scheduleDates,projectDayDialog,groupDayBookingSlots,ScheduleStudio:{},shallowReactive:x=>x,h:(_component,props)=>props,
        createApp(component){render=component.setup();return {config:{},mount(){},unmount(){}};},queueMicrotask,requestAnimationFrame:()=>{},
        grid,raw,loadDay,compact,singleDay,onOccupied:(time,date)=>occupied.push({time,date}),onSelect:index=>selected.push(index),onOtherDate:(slot,intent)=>other.push({date:slot.date,intent})};
    const api=runInNewContext(source+'\nmountDayDialogGrid(grid,raw,{range:{from:"2026-12-08",to:singleDay?"2026-12-08":"2026-12-10"},navigation:{from:"2026-12-08",to:"2026-12-30"},loadDay,compact,singleDay,onOccupied,onSelect,onOtherDate})',context);
    return {api,render:()=>render(),selected,other,occupied,legacy,classes};
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));

test('public dialog keeps weekday headers and routes another day to the authoritative day controller',async()=>{
    const page=mount(async date=>makeDay(date));await tick();
    const props=page.render();
    assert.equal(props.layout,'dialog');
    assert.equal(props.showDayHeaders,true);assert.equal(props.showLegend,true);
    assert.equal(props.dateRange.from,from);assert.equal(props.dateRange.to,to);
    assert.equal(props.days.size,3);assert.equal(page.legacy.hidden,true);
    props.onSelectSlot(props.days.get(from).slots.get(600));
    props.onSelectSlot(props.days.get(next).slots.get(600));
    assert.deepEqual(page.selected,[0]);
    assert.deepEqual(page.other,[{date:next,intent:'select'}]);
    page.api.updateSelection([0]);assert.equal(page.render().selectedStarts[0],from+'|600');
    assert.equal(page.render().selectionInfo.date,from);
    assert.equal(page.api.activateDate(next).date,next);
    page.api.updateSelection([0]);assert.equal(page.render().selectedStarts[0],next+'|600');
    assert.equal(page.render().activeDate,next);assert.equal(page.render().selectionInfo.time,'10:00–10:30');
    page.render().onSelectSlot(page.render().days.get(next).slots.get(600));assert.deepEqual(page.selected,[0,0]);
    assert.equal(page.api.activateDate('2026-12-30'),null);
    page.api.updateSelection([]);assert.equal(page.render().selectionInfo,null);
    page.api.dispose();assert.equal(page.legacy.hidden,false);assert.equal(page.classes.has('has-schedule-studio'),false);
});
test('neighboring responses with another court or scope remain unknown and nonselectable',async()=>{
    const page=mount(async date=>makeDay(date,date===next?{venue_court_id:999}:{scope:'half_a'}));await tick();
    assert.equal(page.render().days.size,1);
    assert.equal(page.render().errors.size,2);
    assert.equal(page.render().pendingDates.length,0);
    page.api.dispose();
});

test('cached booked cells require a detailed read before opening owner or event actions',async()=>{
    const initial=makeDay(from,{slots:[{starts_at:'10:00',ends_at:'10:30',status:'booked',selectable:false,booking_group:{key:'g'}}]});
    const page=mount(async date=>makeDay(date),{initial,compact:true});await tick();
    page.render().onOpenEvent(page.render().days.get(from).slots.get(600));
    assert.deepEqual(page.other,[{date:from,intent:'occupied'}]);
    assert.deepEqual(page.occupied,[]);
    assert.throws(()=>page.api.replaceDay({...initial,scope:'half_a'}));
    page.api.replaceDay(initial);
    page.render().onOpenEvent(page.render().days.get(from).slots.get(600));
    assert.deepEqual(page.occupied,[{time:'10:00',date:from}]);
    page.api.dispose();
});

test('drawer displays immediate sum, authoritative total and failed verification without altering selection',async()=>{
    const initial=makeDay(from,{slots:[
        {starts_at:'10:00',ends_at:'10:30',status:'available',selectable:true,price_minor:181500},
        {starts_at:'10:30',ends_at:'11:00',status:'available',selectable:true,price_minor:181500},
        {starts_at:'11:00',ends_at:'11:30',status:'unknown',selectable:false,inquiry_allowed:true,price_minor:null},
    ]});
    const page=mount(async date=>makeDay(date),{initial});
    page.api.updateSelection([0]);assert.equal(page.render().selectionInfo.totalMinor,181500);
    assert.equal(page.render().selectionInfo.priceState,'estimate');
    page.api.updateSelection([0,1],{priceState:'checking'});
    assert.equal(page.render().selectionInfo.totalMinor,363000);
    page.api.updatePrice({totalMinor:350000,priceState:'confirmed',status:'Доступность проверена'});
    assert.equal(page.render().selectionInfo.totalMinor,350000);assert.equal(page.render().selectionInfo.priceState,'confirmed');
    assert.equal(page.render().selectedStarts.length,2);
    page.api.updateSelection([0,1],{priceState:'checking'});
    page.api.updatePrice({priceState:'error',status:'Доступность не подтверждена'});
    assert.equal(page.render().selectionInfo.totalMinor,363000);assert.equal(page.render().selectionInfo.priceState,'error');
    page.api.updateSelection([2],{priceState:'inquiry'});
    assert.equal(page.render().selectionInfo.totalMinor,null);
    page.api.updateSelection([0],{free:true});assert.equal(page.render().selectionInfo.totalMinor,0);
    page.api.updateSelection([]);page.api.updatePrice({totalMinor:100000,priceState:'confirmed'});
    assert.equal(page.render().selectionInfo,null);page.api.dispose();
});

test('single-day dialog does not load neighboring dates and preserves slot actions',async()=>{
    const requests=[];
    const page=mount(async date=>{requests.push(date);return makeDay(date);},{singleDay:true});
    await tick();
    const props=page.render();
    assert.equal(props.singleDay,true);
    assert.equal(props.dateRange.from,from);
    assert.equal(props.dateRange.to,from);
    assert.equal(props.days.size,1);
    assert.equal(props.pendingDates.length,0);
    assert.deepEqual(requests,[]);
    props.onSelectSlot(props.days.get(from).slots.get(600));
    assert.deepEqual(page.selected,[0]);
    page.api.dispose();
});
