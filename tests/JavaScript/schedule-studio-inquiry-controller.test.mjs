import test from 'node:test';
import assert from 'node:assert/strict';
import {mountInquiryDrawer} from '../../resources/themes/mskba_app/js/schedule-studio/inquiry-drawer.js';

const node=()=>({hidden:false,inert:false,disabled:false,value:'',textContent:'',children:[],listeners:new Map(),
    addEventListener(type,fn){this.listeners.set(type,fn);},setAttribute(){},removeAttribute(){},
    append(child){this.children.push(child);},replaceChildren(){this.children=[];},focus(){this.focused=true;}});
function fixture(t,initialMode){
    let mode=initialMode,fail=false,assigned=null;
    const calls=[],keys=['form','send','login','back','retry','result','status','selection','account-note','contacts','manager-name','contact-list'];
    const controls=Object.fromEntries(keys.map(key=>[key,node()]));
    const note=node(),grid=node(),trigger=node(),panel=node(),dialog=node(),booking=node();
    controls.form.elements={namedItem:()=>note};controls.form.reportValidity=()=>true;
    panel.querySelector=s=>controls[s.slice('[data-inquiry-'.length,-1)];
    dialog.querySelector=()=>panel;dialog.children=[grid,booking,panel];dialog.classList={add(){},remove(){}};dialog.open=true;
    booking.dataset={preRequestPrepareUrl:'/prepare',preRequestStageUrl:'/stage',preRequestUrl:'/store'};
    booking.querySelector=()=>({value:'csrf'});
    const previousDocument=globalThis.document,previousLocation=globalThis.location;
    globalThis.document={createElement:()=>node()};
    globalThis.location={href:'https://dev.mskba.ru/venues/test',assign:url=>{assigned=url;}};
    t.after(()=>{globalThis.document=previousDocument;globalThis.location=previousLocation;});
    t.mock.method(globalThis,'fetch',async (url,options)=>{
        calls.push({url:new URL(url),body:options.body});
        if(new URL(url).pathname==='/prepare')return Response.json({mode,venue_name:'Площадка',court_name:'Зал',public_manager:{name:'Менеджер',contacts:[{href:'mailto:public@example.com',value:'public@example.com'},{href:'javascript:alert(1)',value:'bad'}]}});
        if(fail){fail=false;throw Error('network');}
        return Response.json({url:mode==='ready'?'/account/venue-pre-requests/123':'/register/token'},{status:mode==='ready'?201:200});
    });
    const drawer=mountInquiryDrawer(dialog,booking,trigger),payload={venue_court_id:'42',starts_at:'2026-12-07T18:00',duration_minutes:'60',scope:'whole'};
    return {drawer,payload,controls,note,grid,trigger,calls,failNext(){fail=true;},setMode(value){mode=value;},assigned:()=>assigned,
        async open(p=payload){assert.equal(drawer.open(p,'18:00–19:00'),true);await new Promise(r=>setImmediate(r));},
        async send(value='send'){await controls.form.listeners.get('submit')({preventDefault(){},submitter:{value}});}};
}
test('ready inquiry remains in drawer; uncertain retry uses original text and key',async t=>{
    const f=fixture(t,'ready');await f.open();assert.equal(f.grid.inert,true);
    assert.equal(f.controls['contact-list'].children.length,1);assert.equal(f.calls.length,1);
    f.note.value='Мой вопрос';f.failNext();await f.send();assert.equal(f.note.readOnly,true);
    const first=f.calls[1].body;assert.equal(first.get('note'),'Мой вопрос');assert.equal(first.get('inline_inquiry'),'1');
    await f.send();assert.equal(f.calls[2].body.get('idempotency_key'),first.get('idempotency_key'));
    assert.equal(f.controls.result.hidden,false);assert.equal(f.assigned(),null);
    f.drawer.close();assert.equal(f.grid.inert,false);assert.equal(f.trigger.focused,true);
    await f.open();assert.equal(f.controls.result.hidden,false);assert.equal(f.calls.length,3);
});
test('guest question is preserved on back and POSTed before registration navigation',async t=>{
    const f=fixture(t,'guest');await f.open();assert.equal(f.controls.login.hidden,false);
    f.note.value='Гостевой вопрос';f.drawer.close();await f.open();assert.equal(f.note.value,'Гостевой вопрос');
    assert.equal(f.calls.filter(call=>call.body).length,0);await f.send();
    const post=f.calls.at(-1);assert.equal(post.url.pathname,'/stage');assert.equal(post.body.get('viewer'),'guest');
    assert.equal(post.body.get('next'),'register');assert.equal(post.body.get('note'),'Гостевой вопрос');
    assert.equal(post.url.search,'');assert.equal(f.assigned(),'https://dev.mskba.ru/register/token');
});
