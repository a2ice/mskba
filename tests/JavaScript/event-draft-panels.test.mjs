import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {mountEventDraftPanels,mountDraftStartFields,draftQuickDate,draftDateTimePlaceholder} from '../../resources/js/event-draft-panels.js';

function fixture(withNav=false,saveOverride=null){
    const nodes=new Map();
    const previous={document:globalThis.document,window:globalThis.window,requestAnimationFrame:globalThis.requestAnimationFrame};
    globalThis.document={createElement(){const node={remove(){nodes.delete(node.id)}};return node;},getElementById:id=>nodes.get(id)};
    globalThis.window={matchMedia:()=>({matches:true}),addEventListener(){},innerHeight:800};
    globalThis.document.querySelector=()=>null;
    globalThis.requestAnimationFrame=fn=>fn();
    function node(){return {hidden:false,disabled:false,dataset:{},listeners:{},attributes:{},
        addEventListener(type,fn){this.listeners[type]=fn;},setAttribute(name,value){this.attributes[name]=value;},
        getAttribute(name){return this.attributes[name]??null;},removeAttribute(name){delete this.attributes[name];},
        scrollIntoView(){this.scrolled=true;},focus(){this.focused=true;}};}
    function makePanel(key,open){
        const panel={...node(),dataset:{draftPanel:key},open,getBoundingClientRect:()=>({top:200})};
        const field={...node(),name:key,value:'valid',checkValidity(){return this.value!=='invalid';},
            validationMessage:'Проверьте поле',matches(){return true;},closest(selector){return selector==='[hidden]'?null:{append(error){nodes.set(error.id,error);}};}};
        const saved={...node(),hidden:true},error={...node(),hidden:true},summary=node(),apply=node(),requestError={...node(),hidden:true},body=node();
        const map={'[data-draft-saved]':saved,'[data-draft-panel-error]':error,'[data-draft-summary]':summary,'[data-draft-apply]':apply,
            '[data-draft-request-error]':requestError,'.event-draft-panel__body':body};
        panel.querySelector=selector=>selector==='[data-draft-error-id]'?(field.dataset.draftErrorId?field:null):map[selector]??null;
        panel.querySelectorAll=()=>[field];
        return {panel,field,saved,error,summary,apply,requestError};
    }
    const parts=[makePanel('base',true),makePanel('schedule',false),makePanel('settings',false)];
    const publish=node(),globalError=node(),footer={...node(),getBoundingClientRect:()=>({top:700,bottom:750}),querySelector:selector=>selector==='[data-draft-publish]'?publish:globalError};
    const links=parts.map(p=>({...node(),dataset:{draftNavTarget:p.panel.dataset.draftPanel}}));
    const nav={...node(),querySelectorAll:()=>links,getBoundingClientRect:()=>({height:58,bottom:100}),scrollWidth:300,clientWidth:300};
    const root={...node(),style:{setProperty(){}},querySelector:selector=>selector==='[data-draft-footer]'?footer:selector==='[data-draft-nav]'&&withNav?nav:null,
        querySelectorAll:selector=>selector==='[data-draft-panel]'?parts.map(p=>p.panel):[...parts.map(p=>p.apply),publish]};
    const calls=[];
    mountEventDraftPanels(root,{saveSection:saveOverride|| (async p=>{calls.push(p.dataset.draftPanel);return {summary:'Saved'};}),publish:async()=>{calls.push('publish');return {};}});
    return {parts,publish,calls,links,restore(){Object.assign(globalThis,previous);}};
}
test('applying closes only current, opens next and removes saved state on change',async()=>{
    const f=fixture();
    try{
        const [first,second,third]=f.parts;
        third.panel.open=true;
        await first.apply.listeners.click();
        assert.equal(first.panel.open,false);
        assert.equal(second.panel.open,true);
        assert.equal(third.panel.open,true);
        assert.equal(first.saved.hidden,false);
        assert.equal(first.summary.textContent,'Saved');
        first.panel.open=true;
        first.field.value='changed';
        first.panel.listeners.input({target:first.field});
        assert.equal(first.saved.hidden,true);
        assert.equal(second.panel.open,true);
        assert.deepEqual(f.calls,['base']);
    }finally{f.restore();}
});
test('publish remains available, opens first invalid collapsed section and validates again',async()=>{
    const f=fixture();
    try{
        const [,second,third]=f.parts;
        second.field.value='invalid';third.field.value='invalid';
        await f.publish.listeners.click();
        assert.deepEqual(f.calls,[]);
        assert.equal(second.panel.open,true);
        assert.equal(second.field.focused,true);
        assert.equal(second.field.attributes['aria-invalid'],'true');
        assert.equal(third.error.hidden,false);
        assert.equal(f.publish.disabled,false);
        second.field.value='valid';second.panel.listeners.input({target:second.field});
        third.field.value='valid';third.panel.listeners.input({target:third.field});
        await f.publish.listeners.click();
        assert.deepEqual(f.calls,['publish']);
    }finally{f.restore();}
});

test('unified datetime supports a preliminary date without time and accepts calendar selections',()=>{
    const control=value=>({value,required:false,listeners:{},
        addEventListener(type,fn){(this.listeners[type]??=[]).push(fn);},
        dispatchEvent(event){for(const fn of this.listeners[event.type]??[])fn(event);}
    });
    const date=control(''),time=control(''),start=control('2026-12-01T19:00');
    const selectors={'[data-draft-date]':date,'[data-draft-time]':time,'[data-draft-start-value]':start};
    mountDraftStartFields({querySelector:()=>({querySelector:key=>selectors[key]})});
    assert.equal(date.value,'2026-12-01');assert.equal(time.value,'19:00');
    assert.equal(date.required,true);assert.equal(time.required,false);
    time.value='';time.dispatchEvent(new Event('input'));
    assert.equal(start.value,'2026-12-01');assert.equal(date.value,'2026-12-01');assert.equal(time.required,false);
    time.value='20:30';time.dispatchEvent(new Event('change'));
    assert.equal(start.value,'2026-12-01T20:30');
    start.value='2026-12-02T18:15';start.dispatchEvent(new Event('input'));
    assert.equal(date.value,'2026-12-02');assert.equal(time.value,'18:15');
    date.value='';date.dispatchEvent(new Event('input'));
    time.value='';time.dispatchEvent(new Event('input'));
    assert.equal(start.value,'');assert.equal(date.required,false);assert.equal(time.required,false);
});

test('navigation opens the selected panel without closing independent open panels',()=>{
    const f=fixture(true);
    try{
        const [first,second,third]=f.parts;
        third.panel.open=true;
        f.links[1].listeners.click({preventDefault(){}});
        assert.equal(first.panel.open,true);
        assert.equal(second.panel.open,true);
        assert.equal(third.panel.open,true);
        assert.equal(second.panel.scrolled,true);
        assert.deepEqual(f.calls,[]);
    }finally{f.restore();}
});

test('quick date switches at 23:30 in event timezone and handles month/year rollover',()=>{
    assert.deepEqual(draftQuickDate(new Date('2026-11-29T20:29:59Z'),'Europe/Moscow'),{date:'2026-11-29',label:'Сегодня'});
    assert.deepEqual(draftQuickDate(new Date('2026-11-29T20:30:00Z'),'Europe/Moscow'),{date:'2026-11-30',label:'Завтра'});
    assert.deepEqual(draftQuickDate(new Date('2026-11-29T21:00:00Z'),'Europe/Moscow'),{date:'2026-11-30',label:'Сегодня'});
    assert.deepEqual(draftQuickDate(new Date('2026-12-31T20:45:00Z'),'Europe/Moscow'),{date:'2027-01-01',label:'Завтра'});
    assert.deepEqual(draftQuickDate(new Date('2026-11-29T20:45:00Z'),'Asia/Yekaterinburg'),{date:'2026-11-30',label:'Сегодня'});
});

test('quick date leaves time untouched, syncs starts_at and focuses time',()=>{
    const control=value=>({value,required:false,listeners:{},
        addEventListener(type,fn){(this.listeners[type]??=[]).push(fn);},
        dispatchEvent(event){for(const fn of this.listeners[event.type]??[])fn(event);},
        focus(){this.focused=true;}
    });
    const date=control(''),time=control(''),start=control(''),button=control('');
    const selectors={'[data-draft-date]':date,'[data-draft-time]':time,'[data-draft-start-value]':start,'[data-draft-today]':button};
    let now=new Date('2026-11-29T20:29:00Z');
    mountDraftStartFields({querySelector:()=>({dataset:{draftTimezone:'Europe/Moscow'},querySelector:key=>selectors[key]})},{now:()=>now});
    assert.equal(button.textContent,'Сегодня');assert.equal(button.hidden,false);
    button.dispatchEvent(new Event('click'));
    assert.equal(date.value,'2026-11-29');assert.equal(time.value,'');assert.equal(start.value,'2026-11-29');assert.equal(time.required,false);assert.equal(time.focused,true);assert.equal(button.hidden,true);
    time.value='18:15';time.dispatchEvent(new Event('input'));
    date.value='';date.dispatchEvent(new Event('input'));
    now=new Date('2026-11-29T20:30:00Z');
    button.dispatchEvent(new Event('focus'));
    assert.equal(button.textContent,'Завтра');
    button.dispatchEvent(new Event('click'));
    assert.equal(date.value,'2026-11-30');assert.equal(time.value,'18:15');assert.equal(start.value,'2026-11-30T18:15');
});

test('failed save keeps section open, clears saved mark and shows safe diagnostic next to apply',async()=>{
    const error=new Error('Сессия истекла. Обновите страницу.');error.userFacing=true;
    const f=fixture(false,async()=>{throw error;});
    try{const first=f.parts[0];first.saved.hidden=false;await first.apply.listeners.click();
        assert.equal(first.panel.open,true);assert.equal(first.saved.hidden,true);
        assert.equal(first.requestError.hidden,false);assert.equal(first.requestError.textContent,error.message);
        assert.equal(first.apply.disabled,false);
    }finally{f.restore();}
});
test('unmapped validation error is visible in the section rather than only the global footer',async()=>{
    const f=fixture(false,async()=>({errors:{venue_court_id:['Выберите доступный зал.']}}));
    try{const first=f.parts[0];await first.apply.listeners.click();
        assert.equal(first.panel.open,true);assert.equal(first.requestError.textContent,'Выберите доступный зал.');
        assert.equal(first.requestError.hidden,false);
    }finally{f.restore();}
});

test('mapped save error opens its field and shows the same diagnostic beside apply',async()=>{
    const f=fixture(false,async()=>({errors:{base:['Проверьте название.'],section:['Ошибка секции.']}}));
    try{const first=f.parts[0];await first.apply.listeners.click();
        assert.equal(first.panel.open,true);assert.equal(first.field.focused,true);
        assert.equal(first.field.scrolled,true);assert.equal(first.field.attributes['aria-invalid'],'true');
        assert.equal(first.requestError.textContent,'Ошибка секции.');assert.equal(first.saved.hidden,true);
        first.field.value='corrected';first.panel.listeners.input({target:first.field});
        assert.equal(first.requestError.hidden,true);assert.equal(first.error.hidden,true);
    }finally{f.restore();}
});

test('date/time placeholder follows device timezone even when server timezone is UTC, without setting value',()=>{
    const previousTZ=process.env.TZ;
    try{
    process.env.TZ='Europe/Moscow';
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-11-29T20:30:00Z')),{date:'30.11.2026',time:'00:30'});
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-11-30T08:01:00Z')),{date:'30.11.2026',time:'12:01'});
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-12-31T20:30:00Z')),{date:'01.01.2027',time:'00:30'});
    const control=value=>({value,required:false,listeners:{},addEventListener(type,fn){(this.listeners[type]??=[]).push(fn);},dispatchEvent(event){for(const fn of this.listeners[event.type]??[])fn(event);}});
    const date=control(''),time=control(''),start=control('');
    const hint=()=>{const text={textContent:''};return {hidden:false,text,querySelector:()=>text};};
    const dateHint=hint(),timeHint=hint();
    const selectors={'[data-draft-date]':date,'[data-draft-time]':time,'[data-draft-start-value]':start,'[data-draft-date-placeholder]':dateHint,'[data-draft-time-placeholder]':timeHint};
    mountDraftStartFields({querySelector:()=>({dataset:{draftTimezone:'UTC'},querySelector:key=>selectors[key]})},{now:()=>new Date('2026-11-30T08:01:00Z')});
    assert.equal(start.value,'');assert.equal(date.value,'');assert.equal(time.value,'');
    assert.equal(dateHint.text.textContent,'30.11.2026');assert.equal(timeHint.text.textContent,'12:01');
    assert.equal(dateHint.hidden,false);assert.equal(timeHint.hidden,false);
    date.value='2026-12-02';date.dispatchEvent(new Event('input'));
    assert.equal(start.value,'2026-12-02');assert.equal(dateHint.hidden,true);assert.equal(timeHint.hidden,false);
    time.value='19:30';time.dispatchEvent(new Event('input'));
    assert.equal(start.value,'2026-12-02T19:30');assert.equal(timeHint.hidden,true);
    start.value='';start.dispatchEvent(new Event('input'));
    assert.equal(dateHint.hidden,false);assert.equal(timeHint.hidden,false);assert.equal(start.value,'');
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-11-30T08:43:00Z')),{date:'30.11.2026',time:'12:43'});
    process.env.TZ='Europe/Tallinn';
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-11-30T08:43:00Z')),{date:'30.11.2026',time:'11:43'});
    process.env.TZ='America/New_York';
    assert.deepEqual(draftDateTimePlaceholder(new Date('2026-11-30T03:30:00Z')),{date:'29.11.2026',time:'23:30'});
    }finally{if(previousTZ===undefined)delete process.env.TZ;else process.env.TZ=previousTZ;}
});

test('draft footer does not override global FAQ positioning',()=>{
    const source=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    assert.doesNotMatch(source('resources/js/event-draft-panels.js'),/draft-help-clearance|data-help-launcher/);
    assert.doesNotMatch(source('resources/views/components/event-draft-panel-styles.blade.php'),/draft-help-clearance|app-context-help-launcher/);
    assert.match(source('resources/themes/mskba_app/css/context-dialogs.css'),/bottom: var\(--app-help-bottom\)/);
});

test('reapplying an independent section skips the already applied next section',async()=>{
    const f=fixture();
    try{
        const [first,second,third]=f.parts;
        await first.apply.listeners.click();
        await second.apply.listeners.click();
        third.panel.open=false;
        first.panel.open=true;
        first.field.value='changed';
        first.panel.listeners.input({target:first.field});
        await first.apply.listeners.click();
        assert.equal(second.saved.hidden,false);
        assert.equal(second.panel.open,false);
        assert.equal(third.panel.open,true);
    }finally{f.restore();}
});
test('a server-invalidated section is reopened instead of skipped',async()=>{
    let invalidate=false;
    const f=fixture(false,async()=>({summary:'Saved',invalidated:invalidate?['schedule']:[]}));
    try{
        const [first,second,third]=f.parts;
        await first.apply.listeners.click();
        await second.apply.listeners.click();
        third.panel.open=false;
        invalidate=true;
        await first.apply.listeners.click();
        assert.equal(second.saved.hidden,true);
        assert.equal(second.panel.open,true);
    }finally{f.restore();}
});
