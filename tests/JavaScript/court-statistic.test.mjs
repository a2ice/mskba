import {test} from 'node:test';
import assert from 'node:assert/strict';
import * as T from 'three';
import {informationTableCenter,addInformationTable,createCourtStatistic,STATISTIC_ID} from '../../resources/themes/mskba_app/js/court-statistic.js';
import {createPlayer} from '../../resources/themes/mskba_app/js/court-player-model.js';
import {createMatRoll} from '../../resources/themes/mskba_app/js/court-seating.js';
import {createStatisticDialog,statisticActions} from '../../resources/themes/mskba_app/js/court-statistic-dialog.js';

function layout(wallName='long_1',statistic=true){
 const model=new T.Group(),wall=new T.Group();
 wall.name=wallName;
 const short=wallName.startsWith('end_'),sign=wallName.endsWith('_1')?1:-1;
 if(short){wall.position.x=sign*14.65;wall.rotation.y=Math.PI/2;}else wall.position.z=sign*8.15;
 model.add(wall);
 const cfg={indoor:true,L:28,W:15,informationTable:{wall:wallName,position:50,statistic,gender:'female',context:'event'}};
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new T.Mesh(new T.BoxGeometry(w,h,d),m);a.position.set(x,y,z);g.add(a);return a;};
 return {model,wall,cfg,addBox,mat:color=>new T.MeshBasicMaterial({color})};
}
test('table position respects obstacles and never covers an exit',()=>{
 assert.equal(informationTableCenter(16,50,1,[]),0);
 const at=informationTableCenter(16,50,1,[{left:-1,right:1,bottom:0,top:2}]);
 assert(Math.abs(at)>1.77);
 assert.equal(informationTableCenter(16,50,1,[{left:-8,right:8,bottom:0,top:2}]),null);
});
test('table and statistic chair use physical boxes, with chair behind desk on every wall',()=>{
 for(const wall of ['long_1','long_2','end_1','end_2']){
  const f=layout(wall);const group=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(group);
  f.model.updateMatrixWorld(true);
  const furniture=group.children.filter(g=>g.userData.courtTableObstacle);
  assert.equal(furniture.length,2);
  assert(furniture.every(g=>g.userData.courtTableObstacle&&g.children.every(o=>o.userData.ballCollider)));
  const [desk,chair]=furniture.map(g=>new T.Box3().setFromObject(g));
  assert(!desk.intersectsBox(chair));
  const seat=group.localToWorld(new T.Vector3(...group.userData.statisticSeat.point));
  const inward=new T.Vector3(...group.userData.statisticSeat.inward).transformDirection(group.matrixWorld);
  assert(desk.getCenter(new T.Vector3()).sub(seat).dot(inward)>.6);
  assert(inward.dot(seat.clone().setY(0))<0);
 }
});
test('existing bench and aperture are reserved, desk-only does not create statistic chair',()=>{
 const f=layout('long_1',false);
 const portal=new T.Group();portal.userData.entrance={left:-1,right:1,hasDoor:true};f.wall.add(portal);
 const bench=f.addBox(f.model,2,.5,.5,5,.25,7.9,f.mat(0xffffff));bench.name='bench-seat';
 const g=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(g);
 assert(Math.abs(g.userData.informationTable.center)>3.8);
 assert.equal(g.children.length,1);assert(!g.userData.statisticSeat);
});
test('Basketpoint: two long benches and three overhead hoops leave the center available',()=>{
 const f=layout('long_2');f.cfg.mount='wall';
 for(const x of [-7,7]){
  const bench=f.addBox(f.model,11.25,.12,.42,x,.49,-7.71,f.mat(0xffffff));bench.name='bench-seat';
 }
 for(const x of [-8.73,0,8.73]){
  const rim=new T.Group();rim.position.set(x,3.05,-5.925);rim.userData.ballRim=true;rim.userData.ballScoring={sideHoop:true};f.model.add(rim);
 }
 const g=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(g);
 assert.equal(g.userData.informationTable.center,0);assert.equal(g.userData.informationTable.offset,0);
});
test('table and statistic stay at the chosen wall position but clear benches, chairs and rolls',()=>{
 for(const wall of ['long_1','long_2','end_1','end_2'])for(const kind of ['bench','chair','roll'])for(const statistic of [true,false]){
  const f=layout(wall,statistic);f.cfg.informationTable.position=25;f.cfg.mount='wall';
  const sign=wall.endsWith('_1')?1:-1,short=wall.startsWith('end_');
  const center=informationTableCenter((short?15:28)+1,25,sign);
  const local=new T.Vector3(center,.26,-sign*.45);f.wall.updateMatrixWorld(true);
  const point=f.wall.localToWorld(local);
  let seat;
  if(kind==='roll'){seat=createMatRoll(4,short,f.mat(0xffffff));seat.position.copy(point);f.model.add(seat);}
  else {const size=kind==='bench'?4:.44;seat=f.addBox(f.model,short?.44:size,.12,short?size:.44,point.x,.46,point.z,f.mat(0xffffff));seat.name='bench-seat';}
  const group=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(group);
  assert.equal(group.userData.informationTable.center,center);
  f.model.updateMatrixWorld(true);
  const bounds=new T.Box3().setFromObject(seat),furniture=new T.Box3().setFromObject(group);
  assert(!bounds.intersectsBox(furniture),wall+' '+kind+' '+statistic);
  const inward=new T.Vector3(0,0,-sign).transformDirection(f.wall.matrixWorld);
  const axis=short?'x':'z',gap=inward[axis]>0?furniture.min[axis]-bounds.max[axis]:bounds.min[axis]-furniture.max[axis];
  assert(gap>=.249,wall+' '+kind+' '+gap);
  if(statistic)assert(group.userData.informationTable.offset>0);
 }
});
test('response options distinguish initial, changed, and closed decisions',()=>{
 assert.deepEqual(statisticActions({open:true,answer:null}),['left','tentative','confirmed']);
 assert.deepEqual(statisticActions({open:true,answer:'tentative'}),['left','confirmed']);
 assert.deepEqual(statisticActions({open:false,answer:'confirmed'}),[]);
});
class Element{
 constructor(tag='div'){this.tag=tag;this.children=[];this.hidden=false;this.disabled=false;this.textContent='';this.listeners={};this.style={};}
 append(x){this.children.push(x);}setAttribute(){}removeAttribute(){}addEventListener(e,fn){this.listeners[e]=fn;}replaceChildren(){this.children=[];}remove(){}
 find(text){if(this.textContent===text)return this;for(const c of this.children){const found=c.find(text);if(found)return found;}return null;}
 click(){if(!this.disabled)this.listeners.click?.();}
 getContext(){return new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});}
}
globalThis.document={createElement:tag=>new Element(tag),createElementNS:(_,tag)=>new Element(tag),querySelector:()=>({content:'test-csrf'})};
globalThis.window={addEventListener(){},removeEventListener(){}};
globalThis.location=new URL('https://dev.mskba.ru/venues/26/courts/13/3d');
const item={id:5,title:'Тренировка',time:'20.12.2026 · 18:00–20:00',court:'Зал 2',text:'Тренировка в 18:00.',open:true,answer:null,participationUrl:'/events/5/participants/me',onboardingUrl:'/events/5/contextual-action'};
const wait=()=>new Promise(r=>setImmediate(r));
test('actual dialog calls server once on interaction, saves actual response, closes on looking away',async()=>{
 const root=new Element(),calls=[];
 const dialog=createStatisticDialog(root,()=>{},{fetcher:async(url,opts)=>{calls.push({url,opts});return {ok:true,json:async()=>opts.method?{status:'confirmed'}:{context:'event',ready:true,events:[{...item}]}}}});
 assert.equal(calls.length,0);
 await dialog.open('Наталья');assert.equal(calls.length,1);assert(root.find('Наталья (статист):'));
 root.find('Решил пойти').click();await wait();
 assert.equal(calls.length,2);assert.equal(calls[1].opts.method,'PATCH');
 assert.equal(JSON.parse(calls[1].opts.body).status,'confirmed');
 assert(root.find('Ответ сохранён: «Решил пойти».'));assert(!root.find('Решил пойти'));
 assert(root.find('Не пойду'));assert(root.find('Надо подумать'));
 assert(!root.find('Передумал'));
 dialog.observe(null);assert(!dialog.active);
});
test('guest uses standard contextual onboarding; selection of events and leave cancels request',async()=>{
 const root=new Element(),calls=[],nav=[];
 const dialog=createStatisticDialog(root,()=>{},{navigate:u=>nav.push(u),fetcher:async(url,opts)=>{calls.push({url,opts});return {ok:true,json:async()=>opts.method?{url:'/contextual-action/test-token'}:{context:'event',ready:false,events:[item,{...item,id:6,title:'Игра'}]}}}});
 await dialog.open();root.find('Тренировка · '+item.time+' · Зал 2').click();
 root.find('Надо подумать').click();await wait();
 assert.equal(calls[1].opts.method,'POST');
 assert.deepEqual(JSON.parse(calls[1].opts.body),{kind:'event_rsvp',status:'tentative'});
 assert.deepEqual(nav,['https://dev.mskba.ru/contextual-action/test-token']);
 dialog.close();assert(calls[0].opts.signal.aborted);
});
test('statistic is an independent fixed model, not instantiated until active',()=>{
 const f=layout();const g=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(g);
 const scene=new T.Group(),stat=createCourtStatistic(scene,()=>{});
 try{
  stat.rebuild(f.cfg,f.model);assert(stat.exists);assert.equal(stat.target,null);
  stat.update(.1,false);assert.equal(scene.children.length,0);
  stat.update(.1,true);assert.equal(stat.target.id,STATISTIC_ID);assert(stat.target.statistic);assert(stat.target.name);const name=stat.target.name;stat.rebuild(f.cfg,f.model);stat.update(.1,true);assert.equal(stat.target.name,name);
  stat.attention(STATISTIC_ID,new T.Vector3(0,0,6));stat.update(.1,true);
  stat.update(.1,false);assert.equal(stat.target,null);assert.equal(scene.children.length,0);
 }finally{stat.dispose();}
});

test('statistic uses configured model size, skin and hair; female model never renders a legacy beard',()=>{
 const f=layout();Object.assign(f.cfg.informationTable,{height:202,weight:100,skin_tone:'deep',hair_color:'blond',hairstyle:'female_short',facial_hair:'full_beard'});
 const table=addInformationTable(f.model,f.cfg,f.addBox,f.mat);assert(table);
 const scene=new T.Group(),stat=createCourtStatistic(scene,()=>{});
 try{
  stat.rebuild(f.cfg,f.model);stat.update(.1,true);
  assert(Math.abs(stat.target.height-2.02*.65)<1e-8);
  const colors=new Set();scene.traverse(o=>{if(o.isMesh)o.material?.color&&colors.add(o.material.color.getHexString());});
  assert(colors.has('512b21'));assert(colors.has('c89c68'));
 }finally{stat.dispose();}
 const models=[];
 try{
  for(const gender of ['female','male'])for(const facial_hair of ['none','full_beard']){
   const p=createPlayer(5,'#ffffff',{gender,facial_hair,hairstyle:gender==='female'?'female_short':'male_short'});
   models.push(p);let count=0;p.root.traverse(o=>{if(o.isMesh)count++;});p.count=count;
  }
  assert.equal(models[0].count,models[1].count);
  assert(models[3].count>models[2].count);
 }finally{for(const p of models)p.root.traverse(o=>{o.geometry?.dispose();o.material?.dispose();});}
});

test('previous RSVP directly opens alternative responses and changes it without intermediate prompts',async()=>{
 const root=new Element(),calls=[];
 const dialog=createStatisticDialog(root,()=>{},{fetcher:async(url,opts)=>{
  calls.push(opts);return {ok:true,json:async()=>opts.method?{status:'left'}:{context:'event',ready:true,events:[{...item,answer:'confirmed'}]}};
 }});
 await dialog.open('Наталья');
 assert(root.find('Наталья (статист):'));
 assert(root.find('Неужели передумал насчет мероприятия?'));
 assert(root.find('Не пойду')&&root.find('Надо подумать')&&!root.find('Решил пойти'));
 assert(!root.find('Передумал'));
 root.find('Не пойду').click();await wait();
 assert.equal(JSON.parse(calls[1].body).status,'left');
 assert(root.find('Ответ сохранён: «Не пойду».'));
 assert(!root.find('Не пойду')&&root.find('Надо подумать')&&root.find('Решил пойти'));
 dialog.close();
});

test('headwear follows the head, with the bill behind and the pom close to the left temple',()=>{
 for(const [headwear,name] of [['cap','cap-visor'],['santa','santa-pom'],['none',null]]){
  const p=createPlayer(5,'#fff',{headwear,gender:'male',hairstyle:'male_curls'});
  try{
   if(!name){assert(!p.root.getObjectByName('cap-visor')&&!p.root.getObjectByName('santa-pom'));continue;}
   const part=p.root.getObjectByName(name);assert(part);
   part.geometry.computeBoundingBox();
   if(headwear==='cap')assert(part.geometry.boundingBox.min.z*part.scale.z+part.position.z<-.20);
   else{
    const angle=Math.atan2(part.position.x,part.position.z);
    assert(angle>.55&&angle<.78&&part.position.y-part.scale.y>.12);
    assert(Math.hypot(part.position.x,part.position.z)<.16);
    for(const headYaw of [-.7,0,.7])for(const phoneCall of [0,.25,.5,.75,1]){
     p.pose({time:1,ball:null,spectator:{sit:1,hip:.58,headYaw,phone:1,phoneCall,talk:1}});
     p.root.updateMatrixWorld(true);
     const center=p.phone.worldToLocal(part.getWorldPosition(new T.Vector3()));
     p.phone.geometry.computeBoundingBox();
     assert(p.phone.geometry.boundingBox.distanceToPoint(center)>part.scale.y);
    }
   }
   for(const o of part.parent.children)if(o.isMesh){
    assert(o.geometry.attributes.position.array.every(Number.isFinite));
    assert(!o.isInstancedMesh);
   }
  }finally{p.root.traverse(o=>{o.geometry?.dispose();o.material?.dispose();});}
 }
});
test('seated statistic receives and changes headwear on scene rebuild',()=>{
 for(const [headwear,name] of [['cap','cap-visor'],['santa','santa-pom']]){
  const f=layout();f.cfg.informationTable.headwear=headwear;
  addInformationTable(f.model,f.cfg,f.addBox,f.mat);
  const scene=new T.Group(),stat=createCourtStatistic(scene,()=>{});
  try{stat.rebuild(f.cfg,f.model);stat.update(.1,true);assert(scene.getObjectByName(name));}
  finally{stat.dispose();}
 }
});
test('a single warmup visitor can speak and yields when the player approaches',()=>{
 const f=layout();const table=addInformationTable(f.model,f.cfg,f.addBox,f.mat);
 const stat=createCourtStatistic(new T.Group(),()=>{});
 try{
  stat.rebuild(f.cfg,f.model);stat.update(.1,true);
  const bot={parked:true,visible:true,feet:new T.Vector3(0,0,0)},human={visible:true,feet:new T.Vector3(5,0,0)};
  const visit=stat.invite(bot,human);assert(visit?.valid());
  assert.equal(stat.invite(bot,human),null);
  bot.feet.copy(visit.goal);visit.listen(true);stat.update(.1,true);
  human.feet.copy(visit.goal);assert(!visit.valid());stat.update(.1,true);
  assert(!stat.invite(bot,human));
 }finally{stat.dispose();}
});
test('female RSVP and all three choices trigger the desk action immediately',async()=>{
 for(const [status,label] of [['confirmed','Решила пойти'],['left','Не пойду'],['tentative','Надо подумать']]){
  const root=new Element(),actions=[];
  const dialog=createStatisticDialog(root,()=>{},{viewerGender:()=>'female',onDecision:s=>actions.push(s),fetcher:async(url,opts)=>({ok:true,json:async()=>opts.method?{status}:{context:'event',ready:true,events:[{...item,answer:status==='confirmed'?'left':'confirmed'}]}})});
  await dialog.open('Полина');assert(root.find('Неужели передумала насчет мероприятия?'));
  root.find(label).click();assert.deepEqual(actions,[status]);await wait();dialog.dispose();
 }
});
test('laptop faces the seated operator on each wall and has no lights',()=>{
 for(const wall of ['long_1','long_2','end_1','end_2']){
  const f=layout(wall);const table=addInformationTable(f.model,f.cfg,f.addBox,f.mat);
  const laptop=table.getObjectByName('court-desk-laptop'),seat=table.userData.statisticSeat;
  assert(laptop.isInstancedMesh);
  assert.equal(laptop.position.x,seat.point[0]);
  assert(new T.Vector3(0,0,1).applyQuaternion(laptop.quaternion).dot(new T.Vector3(...seat.inward))>.99);
  table.traverse(o=>assert(!o.isLight));
  const stat=createCourtStatistic(new T.Group(),()=>{});
  stat.rebuild(f.cfg,f.model);stat.update(.1,true);stat.attention(STATISTIC_ID,new T.Vector3());
  stat.typeAnswer();for(let i=0;i<25;i++)stat.update(.05,true);stat.dispose();
 }
});
import {courtAccentLights} from '../../resources/themes/mskba_app/js/court-accent-lights.js';
test('only max has a desk light and a shared phone light; switching removes both',()=>{
 const f=layout(),scene=new T.Scene();scene.add(f.model);addInformationTable(f.model,f.cfg,f.addBox,f.mat);
 const fx=courtAccentLights(scene),job={position:new T.Vector3(),direction:new T.Vector3(0,0,1)};
 const lights=()=>scene.getObjectsByProperty('isPointLight',true);
 for(const mode of ['medium','max','max','high','auto','max','eco']){
  fx.configure(mode,f.model);fx.shutter(job);
  assert.equal(lights().length,mode==='max'?2:0);
  if(mode==='max'){
   const flash=scene.getObjectByName('court-phone-flash');assert.equal(flash.intensity,7);
   fx.tick(.11);assert.equal(flash.intensity,0);
   assert(scene.getObjectByName('court-laptop-glow').intensity>0);
  }
 }
 fx.dispose();assert.equal(lights().length,0);
});
