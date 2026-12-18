import test from 'node:test';
import assert from 'node:assert/strict';
import {presentation,pickGuide,routeAfter,courtRoute,mountGuest} from '../../resources/themes/mskba_app/js/court-guest.js';
import {createGuide} from '../../resources/themes/mskba_app/js/court-guide.js';

test('strict warning, last 15 seconds, no negative values',()=>{
    assert.deepEqual(presentation(30000),{label:'0:30',red:false,large:false});
    assert.equal(presentation(29999).red,true);
    assert.equal(presentation(15001).large,false);
    assert.equal(presentation(15000).large,true);
    assert.equal(presentation(-1).label,'0:00');
});
test('prefer statistician then idle then any visible bot',()=>{
    const busy={visible:true,locked:true},idle={visible:true,idle:true},stat={visible:true,statistician:true};
    assert.equal(pickGuide([busy,idle,stat]),stat);
    assert.equal(pickGuide([busy,idle]),idle);
    assert.equal(pickGuide([busy]),busy);
    assert.equal(pickGuide([]),null);
});
test('collapse loops',()=>assert.deepEqual(routeAfter([1,2,3],3,1),[1]));
test('3 to 2 with exhausted time, then 1 with available time',async()=>{
    const store=new Map();
    const storage={getItem:k=>store.get(k),setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)};
    function open(id,ms){
        const root=new EventTarget();
        courtRoute(root,id,storage);
        const fire=(type,detail)=>{root.dispatchEvent(new CustomEvent('court:'+type,{detail}));return detail;};
        fire('state',{guest:true,ms});
        root.addEventListener('court:resolve-door',e=>Object.assign(e.detail,{point:e.detail.id,go:()=>{}}));
        return fire;
    }
    open(1,60000)('exit',{via:'court',to:2});
    open(2,45000)('exit',{via:'court',to:3});
    const third=open(3,0);
    assert.equal(third('transit',{}).skip,false);
    const door=third('destination',{});
    assert.equal(door.point,2);
    await door.exit();
    const second=open(2,0);
    assert.equal(second('transit',{}).skip,true);
    await second('destination',{}).exit();
    assert.equal(open(1,18000)('transit',{}).skip,false);
});
test('chase releases player on pause, expiry and decline start escort',()=>{
    const trace=[];
    class Element extends EventTarget{
        style={};dataset={};children=[];
        append(...nodes){this.children.push(...nodes);}
        setAttribute(){} show(){} remove(){} querySelector(){return null;}
    }
    globalThis.document={createElement:()=>new Element()};
    globalThis.location={pathname:'/court',search:''};
    const root=new Element();
    const guest={caught:()=>false,transit:()=>false};
    for(const key of ['chase','freeze','reset','leave'])guest[key]=()=>{trace.push(key);};
    const stop=mountGuest(root,{}, {guest});
    const state=(ms,paused=false)=>root.dispatchEvent(new CustomEvent('court:state',{detail:{guest:true,ms,paused,returnAt:'21:02'}}));
    try{
        state(14500);
        state(14000,true);
        state(14000);
        state(0);
        const dialog=root.children.at(-1);
        dialog.children[2].children[1].onclick();
        assert.match(dialog.children[1].textContent,/21:02/);
        assert.deepEqual(trace,['chase','reset','chase','freeze','leave']);
    }finally{stop();}
});
test('no bots and no door still offers an exit',()=>{
    let exits=0;
    const player={cancelSeat(){},stop(){},visitDoor(){return null;}};
    const guide=createGuide({root:new EventTarget(),request(){},finishExit(){exits++;}},()=>player,[],()=>{});
    guide.chase();
    assert.equal(guide.caught(),false);
    guide.freeze();
    guide.leave();
    guide.update(.01);
    assert.equal(exits,1);
});
