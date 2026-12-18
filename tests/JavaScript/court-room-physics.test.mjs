import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Group,Mesh,BoxGeometry,MeshBasicMaterial,Vector3 as V,OrthographicCamera} from 'three';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
import {randomBotName} from '../../resources/themes/mskba_app/js/court-photo-captions.js';
import {femaleTorsoRows,femaleChestOffset} from '../../resources/themes/mskba_app/js/court-team-roster.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
const cfg={L:28,W:15,indoor:true,fence:false};
function fixture({closed=false,surface=false,entry=false,passage=false,entryReady=()=>true}={}){
 const court=new Group(),wall=new Group(),portal=new Group(),room=new Group(),leaf=new Group(),scene=new Group();
 wall.name='long_1';wall.position.z=8.15;court.add(wall);portal.name='long_1';wall.add(portal);
 portal.userData.entrance={primary:entry,type:passage?'passage':entry?'exit':'locker_shared',left:-.75,right:.75,height:2.7,outward:1,...(!entry?{roomWidth:3,roomDepth:3.15}:{})};
 leaf.position.x=-.75;leaf.userData.doorLeaf={width:1.5,height:2.7,thickness:.1,sign:1,swingSign:1,open:!closed,target:!closed,progress:closed?0:1,absent:!closed,handleTime:1};portal.add(leaf);
 room.position.z=8.15;room.userData.room=true;court.add(room);
 function box(parent,w,h,d,x,y,z,body=true){const m=new Mesh(new BoxGeometry(w,h,d),new MeshBasicMaterial());m.position.set(x,y,z);m.userData.ballCollider=true;m.userData.bodyWall=body;parent.add(m);}
 box(wall,13.75,4,.18,-7.625,2,0);box(wall,13.75,4,.18,7.625,2,0);box(wall,1.5,1.3,.18,0,3.35,0);
 if(!entry){
  box(room,3,3,.14,0,1.5,3.08);box(room,.14,3,3.15,-1.43,1.5,1.575);box(room,.14,3,3.15,1.43,1.5,1.575);
  box(room,3,.12,3.15,0,-.06,1.575,false);box(room,3,.12,3.15,0,3.06,1.575,false);
  if(surface)box(room,2.4,1.75,.65,0,.875,2.62);
 }
 let ball;
 ball=createCourtBall({stage:new Element(),scene,camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[],entryReady,closeView:()=>true});
 ball.rebuild(cfg,court);ball.setMode(true,true);ball.player.setActor(entry);
 return {ball,p:ball.player,step:()=>ball.update(1000/60,{width:800,height:450},true,'ball'),actorStep:()=>ball.update(1000/60,{width:800,height:450},true,'actor')};
}
test('female names use their own pool, avoid duplicates and torso modestly projects forward',()=>{
 const used=[];for(let i=0;i<24;i++){const name=randomBotName(used,'female');assert(!used.includes(name));used.push(name);}
 assert(used.includes('Маша')&&used.includes('Катя'));
 assert(!used.includes(randomBotName([],'male')));
 const rows=femaleTorsoRows([[.26,.17,.12],[.4,.212,.143,.01]]);
 assert(rows.some(r=>r[0]===.365));assert.equal(femaleChestOffset(.365,.08,-1,'medium'),0);
 assert(femaleChestOffset(.365,.08,1,'medium')>.03&&femaleChestOffset(.365,.08,1,'medium')<.05);
});
test('ball passes the old escape limit, bounces off back wall without reset and can settle in room',()=>{
 const {ball,p,step}=fixture();
 try{
  p.placeBall(new V(0,.35,7.7));ball.receiveImpact(new V(0,0,6),new V());
  const serial=ball.snapshot().resetSerial;let furthest=-Infinity;
  for(let i=0;i<900;i++){step();furthest=Math.max(furthest,p.ball.z);if(!ball.inspect().flying)break;}
  assert(furthest>9.2&&furthest<11.18,furthest);
  assert(!ball.inspect().flying);assert.equal(ball.snapshot().resetSerial,serial,'a real rebound, never reset');
  p.placeBall(new V(0,.35,9.3));ball.receiveImpact(new V(0,0,.7),new V());
  for(let i=0;i<600;i++){step();if(!ball.inspect().flying)break;}
  assert(p.ball.z>9.3&&p.ball.z<11.2,p.ball.toArray());assert(!ball.inspect().flying);
  const old=p.ball.clone();assert.equal(p.recoverGround(),false);assert.equal(p.ball.distanceTo(old),0);
 }finally{ball.dispose();}
});
test('closed door blocks the same pass, no clipping into a room',()=>{
 const {ball,p,step}=fixture({closed:true});
 try{
  p.placeBall(new V(0,1.2,7.5));ball.receiveImpact(new V(0,0,5),new V());
  for(let i=0;i<90;i++){step();assert(p.ball.z<8.15,p.ball.toArray());}
 }finally{ball.dispose();}
});
test('ball can rest on cabinet/shelf and is not reset to floor by timeout or pickup recovery',()=>{
 const {ball,p,step}=fixture({surface:true});
 try{
  p.placeBall(new V(0,2.4,10.77));ball.receiveImpact(new V(0,-.5,0),new V());
  for(let i=0;i<1200;i++){step();if(!ball.inspect().flying)break;}
  assert(!ball.inspect().flying);assert(Math.abs(p.ball.y-1.87)<.003,p.ball.toArray());assert(p.ball.z>10.5);
  assert(!p.recoverGround());for(let i=0;i<120;i++)step();assert(Math.abs(p.ball.y-1.87)<.003);
 }finally{ball.dispose();}
});
test('entry waits for ready scene and actually walks 5–10 steps through the aperture, not teleporting',()=>{
 let ready=false;const {ball,p,actorStep}=fixture({entry:true,entryReady:()=>ready});
 try{
  p.spawnAtEntrance();const start=p.feet.clone();
  for(let i=0;i<180;i++)actorStep();assert(p.entering);assert(p.feet.distanceTo(start)<1e-8);
  ready=true;let length=0,previous=p.feet.clone();
  for(let i=0;i<900&&p.entering;i++){actorStep();const d=p.feet.distanceTo(previous);assert(d<.06,d);length+=d;previous.copy(p.feet);}
  assert(!p.entering);assert(length>=5.6&&length<=6.1,length);assert(p.feet.z<3.65&&p.feet.z>3.4,p.feet.toArray());
 }finally{ball.dispose();}
});
test('normal pass and free shot use the actual aperture and no hoop assistance',()=>{
 for(const method of ['pass','shoot']){
  const {ball,p,actorStep,step}=fixture();
  try{
   p.setActor(true);p.feet.set(0,0,6.65);p.take(p.feet.clone(),true);
   const dir=new V(0,0,1);assert(p.roomAim(dir));
   if(method==='pass')assert(p.pass(dir,.3,null,.15));else p.shoot(dir,-.1,null,.3);
   let furthest=-Infinity,launched=false;
   for(let i=0;i<600;i++){
    actorStep();step();const state=ball.inspect();
    if(state.flying){launched=true;furthest=Math.max(furthest,p.ball.z);}
    if(launched&&!state.flying)break;
   }
   assert(launched,method+' released');assert(furthest>8.6,method+' crossed opening: '+furthest);
  }finally{ball.dispose();}
 }
});
for(const passage of [true,false])test((passage?'passage':'exit')+' returns an outward rolling or nearly stopped ball on first reflection, without reset',()=>{
 for(const [z,speed] of [[7.99,6],[8.20,.06],[8.43,2]]){
  const {ball,p,step}=fixture({entry:true,passage});
  try{
   p.setActor(false);p.placeBall(new V(.12,.12,z));ball.receiveImpact(new V(0,0,speed),new V());
   const serial=ball.snapshot().resetSerial;
   let returned=false,furthest=z;
   for(let i=0;i<420;i++){
    step();furthest=Math.max(furthest,p.ball.z);
    if(p.ball.z<7.7){returned=true;break;}
   }
   assert(returned,'returned from '+z+' at '+speed+'; final '+p.ball.toArray());
   assert(furthest<8.6,'shallow reflection '+furthest);
   assert.equal(ball.snapshot().resetSerial,serial);
  }finally{ball.dispose();}
 }
});
test('closed exit still physically blocks the ball',()=>{
 const {ball,p,step}=fixture({entry:true,closed:true});
 try{
  p.setActor(false);p.placeBall(new V(0,1,7.5));ball.receiveImpact(new V(0,0,5),new V());
  for(let i=0;i<90;i++){step();assert(p.ball.z<8.15);}
 }finally{ball.dispose();}
});
test('both end-wall orientations return through a 1.5 m aperture with actual corridor floor and side colliders',()=>{
 for(const sign of [-1,1]){
  const court=new Group(),wall=new Group(),portal=new Group(),leaf=new Group(),corridor=new Group(),scene=new Group();
  wall.name='end_'+(sign===1?1:2);wall.position.x=sign*14.65;wall.rotation.y=Math.PI/2;court.add(wall);wall.add(portal);
  const mid=sign*3.99,left=mid-.75,right=mid+.75;
  portal.userData.entrance={primary:true,type:'exit',left,right,height:3,outward:sign};
  leaf.position.x=left;leaf.rotation.y=sign*Math.PI/2;leaf.userData.doorLeaf={width:1.5,height:3,thickness:.1,sign,swingSign:sign,open:true,target:true,progress:1,absent:false,handleTime:1};portal.add(leaf);
  corridor.userData.room=true;wall.add(corridor);
  function box(w,h,d,x,y,z){const m=new Mesh(new BoxGeometry(w,h,d),new MeshBasicMaterial());m.position.set(x,y,sign*z);m.userData.ballCollider=true;corridor.add(m);}
  box(1.8,3.2,.08,mid,1.5,2.3);
  for(const side of [-1,1])box(.10,3.12,2.3,mid+side*.795,1.5,1.15);
  box(1.6,.08,2.3,mid,-.04,1.15);box(1.6,.08,2.3,mid,3.03,1.15);
  const b=createCourtBall({stage:new Element(),scene,camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[],closeView:()=>true});
  try{
   b.rebuild(cfg,court);b.setMode(true,true);b.player.setActor(false);
   for(const [depth,speed] of [[-.16,6],[.05,.03],[1.9,.05]]){
    const p=b.player; p.placeBall(wall.localToWorld(new V(mid+.32,.12,sign*depth)));
    b.receiveImpact(new V(sign*speed,0,0),new V());
    const serial=b.snapshot().resetSerial;
    let returned=false;
    for(let i=0;i<600;i++){
     b.update(1000/60,{width:800,height:450},true,'ball');
     if(p.ball.x*sign<14.2){returned=true;break;}
    }
    assert(returned,'end '+sign+', depth '+depth+', final '+p.ball.toArray());
    assert.equal(b.snapshot().resetSerial,serial);
   }
  }finally{b.dispose();}
 }
});
