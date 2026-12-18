import assert from 'node:assert/strict';
import {Group,Vector3 as V,OrthographicCamera,Mesh,BoxGeometry,MeshBasicMaterial} from 'three';
import {recorderRing,outsideCourt,courtSafeSegment,recorderBodyTravel} from '../../resources/themes/mskba_app/js/court-recorder-route.js';
import {createCourtBench} from '../../resources/themes/mskba_app/js/court-bench.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};

import {test} from 'node:test';
import {passSpeed} from '../../resources/themes/mskba_app/js/court-game-rules.js';
const cfg={L:28,W:15,indoor:false,fence:false};
function fixture(){
 const scene=new Group(),court=new Group(),seat=new Mesh(new BoxGeometry(4,.12,.42),new MeshBasicMaterial());
 seat.name='bench-seat';seat.userData.orientation='long';seat.position.set(0,.49,8.35);court.add(seat);
 const bench=createCourtBench(scene,()=>{});bench.rebuild(cfg,court);
 assert(bench.send({id:3,feet:new V(0,0,7.5),heading:0,number:'03',energy:100},null,null,{name:'Spectator',reserve:true}));
 for(let i=0;i<1200;i++){bench.update(1/60,new V(),[]);if(bench.roster[0]?.resting)break;}
 assert(bench.roster[0]?.resting);
 const phone=()=>{scene.updateMatrixWorld(true);let found;scene.traverse(o=>{if(o.name==='spectator-phone'&&o.visible)found=o;});return found?.getWorldPosition(new V());};
 return {scene,court,bench,phone};
}
test('ordinary seated phone user drops handset on either shot/pass contact, picks it up and resumes',()=>{
 const old=Math.random;Math.random=()=>.70;
 const {bench,phone}=fixture();
 try{
  for(let i=0;i<1200&&!phone();i++)bench.update(1/60,new V(),[]);
  for(let i=0;i<45;i++)bench.update(1/60,new V(),[]);
  const point=phone();assert(point,'ordinary spectator has phone');assert.equal(bench.recorderId,null);
  const from=point.clone().add(new V(-.3,0,0)),to=point.clone().add(new V(.02,0,0));
  assert(bench.hitRecorder(null,from,to,new V(4,0,0)));
  const initial=bench.frames()[0];assert(initial.extra.phoneDrop);assert(!initial.extra.fallPhase);
  assert(!bench.hitRecorder(null,from,to,new V(4,0,0)));
  for(let i=0;i<100;i++)bench.update(1/60,new V(),[]);
  assert(!bench.frames()[0].extra.phoneDrop,'picked up');assert(phone(),'returned to phone action');
  const next=phone(),flight={victims:new Set()};
  assert(bench.hitRecorder(flight,next.clone().add(new V(-.2,0,0)),next,new V(passSpeed(1)*1.1,0,0)));
  assert(flight.victims.has(3));assert(bench.frames()[0].extra.phoneDrop);
  bench.update(1/60,new V(),[]);assert(bench.frames()[0].extra.fallPhase>0);
  for(let i=0;i<260;i++)bench.update(1/60,new V(),[]);
  assert(!bench.frames()[0].extra.phoneDrop,'recovered after strong hit');assert(phone());
 }finally{bench.dispose();Math.random=old;}
});
test('recorder remains outside lines and real player cannot walk through him',()=>{
 const {bench,court}=fixture();
 try{
  assert(bench.startRecording(3));
  let exited=false,clips=0,previous=0;
  for(let i=0;i<60*95;i++){
   bench.update(1/60,new V(1,0,1),[]);
   const p=bench.collisionActors()[0];assert(p);
   if(outsideCourt(p.feet,cfg))exited=true;
   if(exited)assert(outsideCourt(p.feet,cfg));
   const c=bench.recordingCamera();if(c?.clip){assert(outsideCourt(p.feet,cfg));if(c.clip!==previous)clips++;}previous=c?.clip??0;
  }
  assert(exited&&clips>=3);
  const recorder=bench.collisionActors()[0];
  const ball=createCourtBall({stage:new Element(),scene:new Group(),camera:new OrthographicCamera(-10,10,10,-10),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[ball.player],contactPeers:()=>[ball.player,recorder],getSkills:()=>({speed:9})});
  try{
   ball.rebuild(cfg,court);ball.setMode(true,true);ball.player.setActor(true);ball.player.park(true);
   recorder.feet.set(0,0,7.3);ball.player.feet.set(0,0,5.3);
   for(let i=0;i<240;i++){ball.player.steer(new V(0,0,1),new V(0,0,1),1/60,false);ball.update(1000/60,{width:800,height:450},true);}
   const gap=ball.player.feet.distanceTo(recorder.feet);assert(gap>=.53&&gap<.90);
   // Test actual mandatory-rest actor step, not just the arithmetic helper.
   ball.player.setEnergy(10);
   for(let i=0;i<601;i++)ball.update(1000/60,{width:800,height:450},true);
   assert(ball.player.energy>=49.99&&ball.player.energy<50.2);assert(!ball.player.energyForced);
  }finally{ball.dispose();}
 }finally{bench.dispose();}
});

test('phone conversation pauses for attention, moves handset away, resumes and can be interrupted by a ball',()=>{
 const old=Math.random;Math.random=()=>.80;
 const {bench,phone}=fixture();
 const step=(n)=>{for(let i=0;i<n;i++)bench.update(1/60,new V(),[]);};
 try{
  for(let i=0;i<1200&&!bench.roster[0]?.phoneCall;i++)step(1);
  assert(bench.roster[0]?.phoneCall,'conversation chosen');
  step(75);assert(bench.frames()[0].extra.phoneCall>.99);
  const ear=phone();assert(ear);
  const focus=bench.pickActors()[0].feet.clone().add(new V(0,0,-1.2));
  bench.attention(3,focus);step(90);
  assert(bench.frames()[0].extra.phoneAside>.99);
  const aside=phone();assert(aside&&aside.distanceTo(ear)>.045&&aside.distanceTo(ear)<.65,'handset moved, not hidden');
  step(60*16);
  assert(bench.roster[0].phoneCall,'timer stops while distracted');
  bench.attention(null,null);step(90);
  assert(bench.roster[0].phoneCall,'continues after attention');
  assert(bench.frames()[0].extra.phoneAside<.001);
  const p=phone();assert(bench.hitRecorder(null,p.clone().add(new V(-.3,0,0)),p,new V(4,0,0)));
  assert(bench.frames()[0].extra.phoneDrop);
  step(100);assert(!bench.frames()[0].extra.phoneDrop);assert(bench.roster[0].phoneCall);
  Math.random=()=>.1;
  bench.attention(3,focus);step(30);bench.attention(null,null);step(120);
  assert(!bench.roster[0].phoneCall,'can finish the call instead of resuming');
 }finally{bench.dispose();Math.random=old;}
});
