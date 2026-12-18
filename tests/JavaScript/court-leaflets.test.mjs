import {test} from 'node:test';
import assert from 'node:assert/strict';
import * as T from 'three';
import {addInformationTable} from '../../resources/themes/mskba_app/js/court-statistic.js';
import {createAthlete} from '../../resources/themes/mskba_app/js/court-athlete.js';
import {addCourtLeaflets,aimedLeaflet,createLeafletReader,drawLeaflet,leafletLines} from '../../resources/themes/mskba_app/js/court-leaflets.js';
const V=(...xyz)=>new T.Vector3(...xyz);
class Element{
 constructor(){this.children=[];this.hidden=false;this.listeners={};this.style={};this.textContent='';}
 append(e){this.children.push(e)}setAttribute(){}addEventListener(e,fn){this.listeners[e]=fn}replaceChildren(){this.children=[]}remove(){}
 getContext(){return new Proxy({measureText:t=>({width:String(t).length*18}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})})}
}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};
globalThis.window={addEventListener(){},removeEventListener(){}};
const events=Array.from({length:6},(_,i)=>({id:String(i+1),kind:'event',title:'Тренировка '+(i+1),time:'20.12.2026 · 18:00–20:00',court:'Зал 2',text:''}));
function fixture(wallName='long_1',items=events){
 const model=new T.Group(),wall=new T.Group(),textures=new Set(),scene=new T.Scene();
 scene.add(model);wall.name=wallName;
 const short=wallName.startsWith('end_'),sign=wallName.endsWith('_1')?1:-1;
 if(short){wall.position.x=sign*14.65;wall.rotation.y=Math.PI/2}else wall.position.z=sign*8.15;
 model.add(wall);const cfg={indoor:true,L:28,W:15,informationTable:{wall:wallName,position:50,statistic:false,leaflets:items}};
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new T.Mesh(new T.BoxGeometry(w,h,d),m);a.position.set(x,y,z);g.add(a);return a;};
 const table=addInformationTable(model,cfg,addBox,c=>new T.MeshBasicMaterial({color:c}));
 const sheets=addCourtLeaflets(table,cfg,textures);
 return {scene,model,table,sheets,textures,sign,short,dispose(){scene.traverse(o=>{o.geometry?.dispose();o.material?.dispose()});textures.forEach(t=>t.dispose())}};
}
test('one distinct stack per event across four walls, with overflow in the reader',()=>{
 for(const wall of ['long_1','long_2','end_1','end_2'])for(const count of [1,2,4,5,6,9,10,12]){
  const items=Array.from({length:count},(_,i)=>({...events[0],id:String(i+1)}));
  const f=fixture(wall,items);try{
   assert.equal(f.sheets.length,Math.min(count,10));
   assert.equal(f.textures.size,f.sheets.length);
   assert.equal(f.sheets[0].items.length,count);
   assert.equal(f.table.getObjectByName('court-leaflet-edges').count,6*f.sheets.length);
   for(const [i,s] of f.sheets.entries()){
    assert.equal(s.item.id,items[i].id);
    assert(s.point.y>.80&&!s.mesh.userData.ballCollider);
    assert.equal(s.copy.material.map,s.mesh.material.map);assert(!s.copy.visible);
    const local=f.table.worldToLocal(s.point.clone());
    assert(Math.abs(local.x-f.table.userData.informationTable.center)+.106<.675);
    assert(Math.abs(Math.abs(local.z)-1.19)+.15<.31);
    assert(f.sheets.slice(0,i).every(other=>!s.box.intersectsBox(other.box)));
    const feet=f.table.localToWorld(new T.Vector3(local.x,0,-f.sign*1.95));
    const eye=feet.clone().setY(1.7);
    assert.equal(aimedLeaflet(f.sheets,new T.Ray(eye,s.point.clone().sub(eye).normalize()),feet)?.item.id,s.item.id);
   }
  }finally{f.dispose()}
 }
 const f=fixture('long_1',[]);assert.equal(f.sheets.length,0);assert.equal(f.textures.size,0);f.dispose();
});
test('reticle requires nearby physical sheet, not merely a table',()=>{
 const f=fixture();try{
  const sheet=f.sheets[0],feet=sheet.edge.clone().setY(0).add(V(0,0,-.55)),eye=feet.clone().setY(1.70);
  const ray=new T.Ray(eye,sheet.point.clone().sub(eye).normalize());
  assert.equal(aimedLeaflet(f.sheets,ray,feet),sheet);
  assert.equal(aimedLeaflet(f.sheets,ray,feet.clone().add(V(0,0,-4))),null);
  sheet.mesh.visible=false;assert.equal(aimedLeaflet(f.sheets,ray,feet),null);
 }finally{f.dispose()}
});
test('reader moves a real single-hand grip, hides sheet while held and restores on close',()=>{
 const f=fixture('long_1',[events[0]]),stage=new Element(),sheet=f.sheets[0];
 const athlete=createAthlete(f.scene,1,'#ffffff',()=>{});
 athlete.configure({height:1,width:1,weight:80},{gender:'male',uniform_kit:'street_black'});
 athlete.feet.copy(sheet.edge).setY(0).add(V(0,0,-.50));
 let pose=null;
 const p={feet:athlete.feet,height:athlete.height,carrying:false,locked:false,jumping:false,stop(){},faceLeaflet(dir){athlete.orient(dir)},setLeafletPose(v){pose=v},leafletGrip:athlete.leafletGrip};
 const reader=createLeafletReader(stage,f.scene,()=>{},()=>reader.close());
 const cam=new T.PerspectiveCamera(76,1,.045,160);cam.position.copy(p.feet).setY(1.73);cam.lookAt(sheet.point);
 try{
  assert(reader.open(sheet,p));
  for(let i=0;i<80;i++){reader.tick(1/60);athlete.render(1/60,false,false,false,0,true,{leafletPoint:pose.point,leafletWeight:pose.weight,leafletLift:pose.lift,pickupBend:pose.bend});reader.present(cam);}
  const held=f.scene.getObjectByName('court-held-leaflet');assert(held?.visible);assert(!sheet.mesh.visible);
  assert(sheet.copy.visible);assert.equal(sheet.copy.material.map,held.material.map);
  assert(!reader.open(sheet,p));
  const eye=p.feet.clone().setY(1.7);
  assert.equal(aimedLeaflet(f.sheets,new T.Ray(eye,sheet.point.clone().sub(eye).normalize()),p.feet),null);
  for(const aspect of [0.46,0.5,589/984,0.68,1.78]){
   cam.aspect=aspect;cam.updateProjectionMatrix();cam.position.copy(p.feet).setY(p.height-.12).add(V(0,0,.09));
   cam.lookAt(reader.lookTarget);cam.updateMatrixWorld();reader.present(cam);
   const xs=[-.105,.105].flatMap(x=>[-.1485,.1485].map(y=>held.localToWorld(V(x,y,0)).project(cam).x));
   const l=Math.min(...xs),r=Math.max(...xs);
   assert((Math.min(1,r)-Math.max(-1,l))/(r-l)>=.90,'visible leaflet width at aspect '+aspect);
  }
  const grip=athlete.leafletGrip(),anchor=held.localToWorld(V(-.21/2+.050,-.297/2+.070,0));
  assert(anchor.distanceTo(grip.point)<.001,'paper follows actual pinch');
  assert(grip.point.y>1.10&&grip.point.y<1.75,'readable grip height '+grip.point.y);
  assert(grip.normal.dot(cam.position.clone().sub(grip.point).normalize())>.70,'printed side faces player');
  const hand=f.scene.getObjectByName('player-hand-left'),thumb=hand.getObjectByName('player-thumb-left');
  assert(hand&&thumb);f.scene.updateMatrixWorld(true);
  let thumbFront=0,otherFront=0,behind=0;
  hand.traverse(mesh=>{
   if(!mesh.isMesh)return;
   const positions=mesh.geometry.attributes.position;
   for(let i=0;i<positions.count;i++){
    const v=held.worldToLocal(mesh.localToWorld(new T.Vector3().fromBufferAttribute(positions,i)));
    if(Math.abs(v.x)>.105||Math.abs(v.y)>.1485)continue;
    if(v.z>.002){if(mesh===thumb)thumbFront++;else otherFront++;}
    if(v.z<-.002&&mesh!==thumb)behind++;
   }
  });
  assert(thumbFront>15,'thumb pad is on front face');
  assert.equal(otherFront,0,'no palm or fingers punch through paper');
  assert(behind>50,'palm and fingers support reverse side');
  assert(reader.close());assert(!sheet.copy.visible);assert.equal(pose,null);assert(sheet.mesh.visible);assert(!f.scene.getObjectByName('court-held-leaflet'));
 }finally{reader.dispose();athlete.dispose();f.dispose()}
});
test('no text is invented, long content is clipped on the printed page but retained for reading',()=>{
 const item={id:'custom',kind:'text',title:'Длинный заголовок '.repeat(30),text:'Подробный текст '.repeat(100)};
 const calls=[];const ctx={measureText:t=>({width:t.length*20}),fillRect(){},fillText:(...a)=>calls.push(a)};
 drawLeaflet(ctx,item);assert(calls.every(c=>c[2]<=724));assert.equal(leafletLines(item)[1],item.text);
 assert.deepEqual(leafletLines(events[0]),[events[0].title,events[0].time,events[0].court]);
});
test('the first close click returns the leaflet, then normal exit works again',()=>{
 const f=fixture('long_1',[events[0]]),sheet=f.sheets[0],stage=new Element();
 const exit=new EventTarget();
 let label='Закрыть полноэкранный просмотр',exits=0,returns=0;
 exit.getAttribute=()=>label;exit.setAttribute=(_,v)=>{label=v};
 stage.closest=()=>({querySelector:()=>exit});
 const player={feet:sheet.edge.clone().setY(0).add(V(0,0,-.5)),height:1.85,stop(){},faceLeaflet(){},setLeafletPose(){}};
 const reader=createLeafletReader(stage,f.scene,()=>{},()=>{returns++;reader.close()});
 const click=()=>exit.dispatchEvent(new Event('click',{cancelable:true}));
 try{
  assert(reader.open(sheet,player));
  exit.addEventListener('click',()=>{exits++});
  for(let i=0;i<6;i++)reader.tick(.1);
  assert(!sheet.mesh.visible);
  assert.equal(click(),false);
  assert.equal(exits,0);assert.equal(returns,1);assert(!reader.active);assert(sheet.mesh.visible);
  assert.equal(label,'Закрыть полноэкранный просмотр');
  click();assert.equal(exits,1);
  assert(reader.open(sheet,player));
  stage.children[0].children[0].children[1].listeners.click();
  click();assert.equal(exits,2);assert.equal(returns,2);
 }finally{reader.dispose();f.dispose()}
});
