import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {calendarBounds,isScheduleDate,studioWindow} from '../../resources/themes/mskba_app/js/schedule-studio/calendar.js';
import {toggleQuoteSlot,quoteSelection,fixedQuoteRange} from '../../resources/themes/mskba_app/js/schedule-studio/quote-selection.js';

const source=readFileSync(new URL('../../resources/themes/mskba_app/js/schedule-studio/quote-calendar.js',import.meta.url),'utf8')
    .replace(/^import .*;\s*$/gm,'').replace('export function mountQuoteCalendar','function mountQuoteCalendar');
const dayDate='2026-12-07';
function element(value=''){
    return {value,disabled:false,hidden:false,listeners:{},addEventListener(type,fn){this.listeners[type]=fn;}};
}
function mount({reloadOnParameterChange=false}={}){
    const nodes=Object.fromEntries(['host','date','apply','status','retry'].map(name=>['[data-quote-calendar-'+name+']',element()]));
    const root={dataset:{timezone:'Europe/Moscow',from:dayDate,to:'2026-12-20',dayUrl:'/day'},querySelector:key=>nodes[key]};
    const court=element('42');court.selectedOptions=[{dataset:{calendarMaxDate:'2026-12-20'}}];
    const start=element(dayDate+'T10:00'),duration=element('60'),scope=element('half_a');
    const requests=[], applied=[];let render;
    const context={window:element(),AbortController,queueMicrotask,ScheduleStudio:{},shallowReactive:x=>x,h:(_component,props)=>props,
        createApp(component){render=component.setup();return {config:{},mount(){},unmount(){}};},
        calendarBounds,isScheduleDate,studioWindow,toggleQuoteSlot,quoteSelection,fixedQuoteRange,
        loadPublicDays:args=>new Promise(resolve=>requests.push({args,resolve})),
        root,court,start,duration,scope,reloadOnParameterChange,onApply:result=>applied.push(result)};
    const api=runInNewContext(source+'\nmountQuoteCalendar(root,{court,start,duration,scope,onApply,reloadOnParameterChange})',context);
    function resolve(index,scopeName,otherDate=null){
        const date=dayDate;
        const slots=new Map([600,630].map(start=>[start,{date,start,end:start+30,status:'available',selectable:true,stale:false}]));
        const days=new Map([[date,{date,courtId:'42',scope:scopeName,step:30,minimum:60,maximum:180,bookingEnabled:true,slots}]]);
        if(otherDate)days.set(otherDate,{...days.get(date),date:otherDate,slots:new Map([...slots].map(([key,slot])=>[key,{...slot,date:otherDate}]))});
        requests[index].resolve({days,errors:new Map()});
    }
    return {api,scope,court,requests,resolve,applied,retry:nodes['[data-quote-calendar-retry]'],apply:nodes['[data-quote-calendar-apply]'],render:()=>render(),start,duration};
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));

test('half selection ignores aborted old scope and never applies across scope changes',async()=>{
    const page=mount();
    assert(page.api.open());assert.equal(page.requests[0].args.scope,'half_a');
    page.scope.value='half_b';page.scope.listeners.change();
    assert(page.requests[0].args.signal.aborted);
    assert(page.api.open());assert.equal(page.requests[1].args.scope,'half_b');
    page.resolve(0,'half_a');await tick();
    assert(page.apply.disabled);
    page.resolve(1,'half_b');await tick();
    page.render().onSelectSlot({date:dayDate,start:600});
    page.render().onSelectSlot({date:dayDate,start:630});
    assert.equal(page.apply.disabled,false);
    page.scope.value='half_a';
    page.apply.listeners.click();
    assert.equal(page.applied.length,0);
    page.scope.value='half_b';
    page.apply.listeners.click();
    assert.equal(page.applied.length,1);
    assert.equal(page.start.value,dayDate+'T10:00');
    assert.equal(page.duration.value,'60');
});


test('selecting another date clears previous selection and applies the exact day and scope',async()=>{
    const page=mount(),other='2026-12-08';
    assert(page.api.open());
    assert.equal(page.requests[0].args.dateRange.to,'2026-12-20');
    page.resolve(0,'half_a',other);await tick();
    page.render().onSelectSlot({date:dayDate,start:600});
    page.render().onSelectSlot({date:other,start:630});
    assert.equal(page.apply.disabled,true);
    page.render().onSelectSlot({date:other,start:600});
    assert.equal(page.apply.disabled,false);
    page.apply.listeners.click();
    assert.equal(page.start.value,other+'T10:00');
    assert.equal(page.duration.value,'60');
    assert.equal(page.applied.length,1);
});


test('Rental calendar reloads changed scope in place and discards late results',async()=>{
    const page=mount({reloadOnParameterChange:true});
    assert(page.api.open());
    page.scope.value='half_b';page.scope.listeners.change();
    assert(page.requests[0].args.signal.aborted);
    assert(page.apply.disabled);
    await tick();
    assert.equal(page.requests.length,2);
    assert.equal(page.requests[1].args.scope,'half_b');
    page.resolve(0,'half_a');await tick();
    assert(page.apply.disabled);
    page.resolve(1,'half_b');await tick();
    page.render().onSelectSlot({date:dayDate,start:600});
    page.render().onSelectSlot({date:dayDate,start:630});
    assert.equal(page.apply.disabled,false);
    page.retry.listeners.click();
    assert.equal(page.requests[2].args.cache,null);
    assert(page.apply.disabled);
    page.apply.listeners.click();
    assert.equal(page.applied.length,0);
    page.resolve(2,'half_b');await tick();
    assert(page.apply.disabled);
});
