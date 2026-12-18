import assert from 'node:assert/strict';
import {Group,Vector3 as V,OrthographicCamera,PerspectiveCamera,Mesh,BoxGeometry,MeshBasicMaterial} from 'three';
import {recorderRing,outsideCourt,courtSafeSegment,recorderBodyTravel} from '../../resources/themes/mskba_app/js/court-recorder-route.js';
import {createCourtBench} from '../../resources/themes/mskba_app/js/court-bench.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};


import {test} from 'node:test';
import {createAthlete} from '../../resources/themes/mskba_app/js/court-athlete.js';
import {createCourtVisibility,quietTrainingArea} from '../../resources/themes/mskba_app/js/court-visibility.js';
function lens(x=0,z=0,targetX=0,targetZ=-10){
 const camera=new PerspectiveCamera(65,1.5,.035,120);
 camera.position.set(x,1.8,z);camera.lookAt(targetX,1.3,targetZ);camera.updateProjectionMatrix();camera.updateMatrixWorld();
 return camera;
}
function actor(visibility,id=1){
 const parent=new Group(),a=createAthlete(parent,id,'#428eea',()=>{},visibility);
 return {parent,a,root:()=>parent.children.find(n=>n.isGroup)};
}
test('real hidden actor advances physics and gait without evaluating visual poses; instant reentry',()=>{
 const vis=createCourtVisibility(),hidden=actor(vis),normal=actor(null),camera=lens();
 hidden.a.feet.set(0,0,9);normal.a.feet.copy(hidden.a.feet);
 try{
  for(let i=0;i<120;i++){
   vis.beginFrame();
   for(const a of [hidden.a,normal.a]){a.walk(new V(1,0,0),.02,1/60);a.tick(1/60);a.render(1/60,false,true,true,i/60,true);}
   vis.present(camera);
   assert.equal(vis.counts.visualSkipped,1);assert.equal(vis.counts.poseEvaluations,0);
   assert.equal(hidden.root().visible,false);
   const p=new V(),q=new V();hidden.a.carry(p,true,i/60);normal.a.carry(q,true,i/60);assert(p.distanceTo(q)<1e-10);
   assert.deepEqual(hidden.a.snapshot(),normal.a.snapshot());
  }
  const position=hidden.a.feet.clone();
  camera.lookAt(position.x,1,position.z);vis.present(camera);
  assert.equal(vis.counts.visualPresented,1);assert.equal(vis.counts.poseEvaluations,1);
  assert(hidden.root().visible);assert(Math.abs(hidden.root().position.x-position.x)<1e-9);
  assert(Math.abs(hidden.root().position.z-position.z)<1e-9);
 }finally{hidden.a.dispose();normal.a.dispose();}
});
test('photo camera materializes hidden actor only for shutter, restores visibility, does not re-run pose',()=>{
 const vis=createCourtVisibility(),front=actor(vis,1),back=actor(vis,2),camera=lens(),photo=lens(0,0,0,10);
 front.a.feet.set(0,0,-8);back.a.feet.set(0,0,8);
 try{
  vis.beginFrame();
  front.a.render(.016,false,false,false,0,true);back.a.render(.016,false,false,false,0,true);
  vis.present(camera);assert.equal(vis.counts.poseEvaluations,1);assert(front.root().visible);assert(!back.root().visible);
  const restore=vis.preparePhoto(photo);
  assert(!front.root().visible);assert(back.root().visible);assert.equal(vis.counts.photoPoseEvaluations,1);
  restore();assert(front.root().visible);assert(!back.root().visible);
  vis.present(photo);assert(!front.root().visible);assert(back.root().visible);
  assert.equal(vis.counts.poseEvaluations,2,'already evaluated for photo');
 }finally{front.a.dispose();back.a.dispose();}
});
test('first-person arms remain present; on-demand phone pose is current behind camera',()=>{
 const vis=createCourtVisibility(),person=actor(vis),camera=lens();
 try{
  person.a.feet.set(0,0,8);person.a.eyes(true);
  vis.beginFrame();person.a.render(.016,true,false,false,0,true);vis.present(camera);
  assert.equal(vis.counts.visualPresented,1);assert(person.root().visible);
  person.a.eyes(false);
  vis.beginFrame();person.a.render(.016,false,false,false,0,true,{standing:1,phone:1});
  vis.present(camera);assert(!person.root().visible);assert.equal(vis.counts.poseEvaluations,0);
  const p=person.a.phonePose();assert(p&&p.position.z>7);
  assert.equal(vis.counts.poseQueryEvaluations,1);person.a.phonePose();assert.equal(vis.counts.poseQueryEvaluations,1);
  vis.present(camera);assert(!person.root().visible);
  person.a.dispose();assert.equal(vis.counts.visualCandidates,0);
 }finally{person.a.dispose();}
});
test('visibility camera changes between staging and presentation without one-frame lag',()=>{
 const vis=createCourtVisibility(),calls=[],camera=lens();
 const a={firstPerson:()=>false,bounds:s=>{s.center.set(0,1,8);s.radius=.8;},present:v=>calls.push(v),photo:v=>{calls.push(v);return()=>calls.push('restored');}};
 vis.beginFrame();vis.stage(a);camera.lookAt(0,1,8);vis.present(camera);assert.deepEqual(calls,[true]);
 vis.beginFrame();vis.present(camera);assert.equal(vis.counts.visualCandidates,0);
});


const sleepCfg={L:28,W:15,indoor:false,fence:false};
test('stationary hidden training bot skips actor substeps, advances warmup and wakes for a pass',()=>{
 // Zero selects a high jump, which intentionally needs full physics.
 const old=Math.random;Math.random=()=>.1;
 const vis=createCourtVisibility(),camera=lens(),viewport={width:800,height:450};
 const blockers=[];
 let enabled=true;
 function make(sleep){
  const scene=new Group(),court=new Group(),ortho=new OrthographicCamera(-10,10,10,-10);
  let ball;
  ball=createCourtBall({stage:new Element(),scene,camera:ortho,orbit:{enabled:true},request(){},reduce:true,ballId:3,visibility:sleep?vis:null,trainingSleep:()=>sleep&&enabled,isBot:()=>true,ambientAllowed:()=>true,peers:()=>[ball.player,...blockers],getSkills:()=>({speed:9})});
  ball.rebuild(sleepCfg,court);ball.setMode(true,true);ball.player.setActor(true);ball.player.park(true);
  ball.player.feet.set(0,0,6);ball.player.setEnergy(70);ball.player.beginWarmup();
  return ball;
 }
 const bot=make(true),reference=make(false);
 const tick=()=>{
  vis.beginFrame();
  for(const ball of [bot,reference]){
   ball.update(1000/60,viewport,true,'actor');ball.update(1000/60,viewport,false,'render');
  }
  vis.present(camera);
 };
 try{
    assert.equal(bot.player.warmupExercise,'left');
    let slept=0;
  for(let i=0;i<60;i++){tick();slept+=vis.counts.sleepActorSteps;}
  assert(slept>=50,'hidden passive warm-up sleeps');
  assert.deepEqual(bot.player.feet.toArray(),reference.player.feet.toArray());
  assert(Math.abs(bot.player.energy-reference.player.energy)<1e-8);
  assert.equal(bot.player.warmupExercise,reference.player.warmupExercise);
  blockers.push({sceneVisible:true,visible:false,parked:true,callingPass:true});
  tick();assert.equal(vis.counts.sleepActorSteps,0,'requested pass wakes');
  blockers.pop();tick();assert.equal(vis.counts.sleepActorSteps,1);
  enabled=false;tick();assert.equal(vis.counts.sleepActorSteps,0,'match mode never sleeps');
  enabled=true;camera.lookAt(bot.player.feet.x,1,bot.player.feet.z);tick();
  assert.equal(vis.counts.visualPresented,1);tick();assert.equal(vis.counts.sleepActorSteps,0,'visible actor wakes');
 }finally{bot.dispose();reference.dispose();Math.random=old;}
});

test('hidden seated spectator preserves recovery, remains available for photos and wakes for live ball',()=>{
 const old=Math.random;Math.random=()=>.1;
 const vis=createCourtVisibility(),camera=lens(),photo=lens(0,0,0,10),watch=new V();
 const players=[];
 function make(sleep){
  const scene=new Group(),court=new Group(),seat=new Mesh(new BoxGeometry(4,.12,.42),new MeshBasicMaterial());
  seat.name='bench-seat';seat.userData.orientation='long';seat.position.set(0,.49,8.35);court.add(seat);
  const bench=createCourtBench(scene,()=>{},sleep?vis:null,()=>sleep);
  bench.rebuild(sleepCfg,court);
  assert(bench.send({id:3,feet:new V(0,0,7.5),heading:0,number:'03',energy:20},null,null,{name:'Spectator',reserve:true}));
  return bench;
 }
 const bench=make(true),reference=make(false);
 const tick=()=>{vis.beginFrame();bench.update(1/60,watch,players);reference.update(1/60,watch,players);vis.present(camera);};
 try{
  let slept=0;
  for(let i=0;i<480;i++){
   tick();slept+=vis.counts.sleepSpectatorUpdates;
   if(slept>20)break;
  }
  assert(slept>20,'seated passive actor sleeps');
  assert(Math.abs(bench.roster[0].energy-reference.roster[0].energy)<1e-8);
  assert.deepEqual(bench.frames()[0].athlete,reference.frames()[0].athlete);
  assert.equal(vis.counts.sleepingSpectators,1);
  const restore=vis.preparePhoto(photo);assert.equal(vis.counts.photoPoseEvaluations,1);restore();
  tick();assert.equal(vis.counts.sleepingSpectators,1,'photo does not replace main camera');
  players.push({sceneVisible:true,visible:false,parked:true,airborne:true});
  tick();assert.equal(vis.counts.sleepSpectatorUpdates,0,'flight wakes hidden spectator');
  players.pop();tick();assert.equal(vis.counts.sleepSpectatorUpdates,1);
  watch.copy(bench.pickActors()[0].feet);tick();assert.equal(vis.counts.sleepSpectatorUpdates,0,'approach wakes');
 }finally{bench.dispose();reference.dispose();Math.random=old;}
});

test('sleep guard includes visible actors, loose balls, started throws, passes and ignores inactive slots',()=>{
 const feet=new V(), far=new V(10,0,10);
 const slot={sceneVisible:true,visible:true,feet:far,ball:far,parked:false};
 assert(quietTrainingArea(feet,[slot]));
 for(const key of ['airborne','longPassPending','callingPass','preparing']){
  assert(!quietTrainingArea(feet,[{...slot,[key]:true}]),key);
  assert(quietTrainingArea(feet,[{...slot,sceneVisible:false,[key]:true}]),key);
 }
 assert(!quietTrainingArea(feet,[{...slot,feet:new V(1,0,1)}]));
 assert(!quietTrainingArea(feet,[{...slot,visible:false,ball:new V(1,.12,1)}]));
});
