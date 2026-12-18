import test from 'node:test';
import assert from 'node:assert/strict';
import {Vector3} from 'three';
import {createPlayer} from '../../resources/themes/mskba_app/js/court-player-model.js';
import {outfit,warmupLooks,kitColors} from '../../resources/themes/mskba_app/js/court-outfit.js';

const calls=[];
globalThis.document={createElement:()=>({getContext:()=>({fillText(t){calls.push(t);}})})};
const model=style=>createPlayer(7,'#eee',style);
const matches=(p,name)=>p.root.getObjectsByProperty('name',name);
function bounds(mesh){
    mesh.geometry.computeBoundingBox();
    return mesh.geometry.boundingBox;
}
test('legacy defaults and three female profiles leave the back and male model unchanged',()=>{
    const depth=(gender,chest_volume)=>bounds(model({gender,chest_volume}).root.getObjectByName('court-top'));
    const [a,b,c]=['small','medium','large'].map(size=>depth('female',size));
    assert.ok(a.max.z<b.max.z && b.max.z<c.max.z);
    assert.equal(a.min.z,c.min.z);
    assert.equal(depth('male','large').max.z,depth('male','small').max.z);
    assert.equal(depth('female','full').max.z,c.max.z);
    assert.equal(depth().max.z,depth('male','medium').max.z);
});
test('numberless jerseys omit both number canvases while the assigned number still updates',()=>{
    calls.length=0;
    const p=model({court_number:'hide'});
    p.setNumber(45);
    assert.equal(calls.length,0);
    const q=model({court_number:'show',court_top:'under'});
    q.setNumber(45);
    assert.equal(calls.filter(s=>s==='45').length,2);
});
test('sleeves follow both arms, geometry stays finite in running and shot poses',()=>{
    for(const court_top of ['regular','loose','jersey','under']){
        for(const court_shirt of ['white','black']){
            const p=model({court_top,court_shirt,court_color:'teal',court_shorts:'long',gender:'female',chest_volume:'large'});
            const sleeves=matches(p,'court-sleeve');
            assert.equal(sleeves.length,court_top==='jersey'?0:2);
            const tee=['regular','loose'].includes(court_top);
            const color=tee?outfit({court_shirt}).fabric:'#087f83';
            assert.equal('#'+matches(p,'court-top')[0].material.color.getHexString(),color);
            for(const pose of [{},{run:1,walking:1,stride:.2},{gather:1,extend:1},{passSignal:1}]){
                p.pose({time:1,ball:new Vector3(.1,1.3,.3),...pose});
                p.root.updateMatrixWorld(true);
                for(const sleeve of sleeves)assert.ok(sleeve.matrixWorld.elements.every(Number.isFinite));
            }
            p.firstPerson(true);
            for(const sleeve of sleeves)assert.equal(sleeve.parent.visible,true);
            assert.equal(matches(p,'court-top')[0].visible,true);
            assert.equal(matches(p,'court-top')[0].parent.visible,false);
        }
    }
});
test('loose shirt adds ease and longer shorts move the trim with the hem',()=>{
    const width=top=>bounds(matches(model({court_top:top}),'court-top')[0]).max.x;
    assert.ok(width('loose')>width('regular'));
    const short=matches(model({}),'court-shorts')[0];
    const long=matches(model({court_shorts:'long'}),'court-shorts')[0];
    assert.ok(Math.abs((bounds(short).min.y-bounds(long).min.y)-.364*.15)<1e-6);
    assert.equal(bounds(short).max.y,bounds(long).max.y);
});
test('statistician editor keeps the nested form prefix, gender visibility and hat',async()=>{
    const {mountOutfitEditor}=await import('../../resources/themes/mskba_app/js/court-outfit.js');
    const original=globalThis.document;
    class Field extends EventTarget{
        children=[];dataset={};
        constructor(tag){super();this.tag=tag;}
        append(child){this.children.push(child);child.parent=this;}
        add(child){this.append(child);}
        closest(){return this.parent;}
        querySelectorAll(tag){return this.children.flatMap(n=>n.tag===tag?[n]:n.querySelectorAll(tag));}
        remove(){}
    }
    globalThis.document={createElement:t=>new Field(t)};
    globalThis.Option=class extends Field{constructor(t,v){super('option');this.value=v;}};
    try{
        const container=new Field('div'),gender=new Field('select');
        gender.value='female';
        let latest;
        const editor=mountOutfitEditor(container,{record:{hat:'santa',court_top:'under',chest_volume:'large'},
            prefix:'desk[actor]',gender,changed:value=>latest=value});
        const fields=container.querySelectorAll('select');
        const size=fields.find(n=>n.name==='desk[actor][chest_volume]');
        assert.equal(size.value,'large');
        assert.equal(editor.read().court_top,'under');
        gender.value='male';gender.dispatchEvent(new Event('change'));
        assert.ok(size.disabled);
        assert.equal(latest.hat,'santa');
        assert.equal(editor.read().chest_volume,undefined);
        editor.dispose();
    }finally{globalThis.document=original;delete globalThis.Option;}
});

test('warmup guests vary even for repeated random rolls and render the selected colors',()=>{
 for(const roll of [0,.45,.999]){
  const next=warmupLooks(()=>roll);
  const guests=['male','female','male','female','female'].map(gender=>({gender,...next(gender)}));
  assert.equal(new Set(guests.map(g=>g.uniform)).size,5);
  assert.equal(new Set(guests.slice(0,4).map(g=>g.court_top)).size,4);
  assert.notEqual(guests[0].hairstyle,guests[2].hairstyle);
  assert.notEqual(guests[1].hairstyle,guests[3].hairstyle);
  assert.notEqual(guests[3].hairstyle,guests[4].hairstyle);
  const tees=guests.slice(0,4).filter(g=>outfit(g).tee);
  assert.notEqual(tees[0].court_shirt,tees[1].court_shirt);
  for(const guest of guests){
   assert(guest.hairstyle.startsWith(guest.gender+'_'));
   if(guest.gender==='female')assert.equal(guest.facial_hair,'none');
   const style={...guest,uniform_kit:guest.uniform};
   const expected=outfit(style).tee?outfit(style).fabric:kitColors[guest.uniform];
   assert.equal('#'+matches(model(style),'court-top')[0].material.color.getHexString(),expected);
  }
 }
});
