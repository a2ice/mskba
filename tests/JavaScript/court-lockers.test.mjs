import {test} from 'node:test';
import {Ray} from 'three';
import {overBoardFlight} from '../../resources/themes/mskba_app/js/court-game-rules.js';
import {pickExercise,headRoll,rollSeconds,extraWarmupValue} from '../../resources/themes/mskba_app/js/court-warmup-extra.js';
import assert from 'node:assert/strict';
import {Group,Mesh,BoxGeometry,MeshBasicMaterial,Vector3 as V,OrthographicCamera} from 'three';
import {allocateLockerGuests,openAway,completeDoorSwing,describeLocker,lockerObservable} from '../../resources/themes/mskba_app/js/court-lockers.js';
import {createCourtBench} from '../../resources/themes/mskba_app/js/court-bench.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
const cfg={L:28,W:15,indoor:true,fence:false};
function fixture(absent=false){
 const court=new Group(),portal=new Group(),leaf=new Group(),room=new Group();
 portal.name='long_1';portal.position.z=8.15;court.add(portal);
 portal.userData.entrance={primary:true,type:'exit',left:-.65,right:.65,height:2.1,outward:1};
 leaf.position.x=-.65;leaf.userData.doorLeaf={width:1.3,height:2.1,thickness:.1,sign:1,swingSign:1,open:absent,target:absent,progress:absent?1:0,absent,handleTime:1};portal.add(leaf);
 room.position.set(4,0,8.15);court.add(room);
 room.userData.lockerRoom={key:'shared',type:'locker_shared',left:-.65,right:.65,height:2.1,outward:1,roomWidth:3,roomDepth:3.15};room.courtPortal=portal;
 for(const x of [-1.12,1.12]){const m=new Mesh(new BoxGeometry(.42,.12,1.65),new MeshBasicMaterial());m.position.set(x,.48,1.3);m.userData.lockerFurniture=m.userData.lockerSeat=true;room.add(m);}
 court.updateMatrixWorld(true);
 return {court,portal,leaf,room,state:leaf.userData.doorLeaf};
}
test('3–5 guests total, 1–2 on court, gender-specific rooms always match',()=>{
 const rooms=[{key:'men',type:'locker_men'},{key:'women',type:'locker_women'}];
 for(let i=0;i<200;i++){
  const g=allocateLockerGuests(rooms);assert(g.length>=3&&g.length<=5);
  assert(g.filter(x=>!x.roomKey).length>=1&&g.filter(x=>!x.roomKey).length<=2);
  assert.equal(new Set(g.map(x=>x.id)).size,g.length);
  for(const x of g.filter(x=>x.roomKey))assert.equal(x.roomKey,x.gender==='female'?'women':'men');
 }
 const only=allocateLockerGuests([{key:'men',type:'locker_men'}],()=>.99);
 assert(only.filter(x=>x.roomKey).every(x=>x.gender==='male'));
 const shared=allocateLockerGuests([{key:'shared',type:'locker_shared'}],()=>.99);
 assert.equal(shared.length,5);assert.equal(shared.filter(x=>x.roomKey==='shared').length,3);
});
test('doors swing away from either side, finish closing before reversing',()=>{
 const d={sign:1,progress:0,target:false,handleTime:1};openAway(d,1);assert.equal(d.swingSign,1);assert(d.target);
 d.target=false;d.progress=.5;openAway(d,-1);assert.equal(d.pendingSwing,-1);assert(!d.target);
 d.progress=0;assert(completeDoorSwing(d));assert.equal(d.swingSign,-1);assert(d.target);
});
test('closed or offscreen locker has no reason to activate, open visible or occupied does',()=>{
 const {room,state}=fixture(),frustum={intersectsBox:()=>true};
 assert(!lockerObservable(room,frustum,new V(),true));
 state.progress=1;assert(lockerObservable(room,frustum,new V(),true));
 assert(!lockerObservable(room,{intersectsBox:()=>false},new V(),true));
 state.progress=0;assert(lockerObservable(room,frustum,new V(4,0,9),true));
 assert(!lockerObservable(room,frustum,new V(4,0,9),false));
});
test('actual bench locker actors created lazily, remain inside, and return to metadata-only state',()=>{
 const {court,room}=fixture(),scene=new Group(),bench=createCourtBench(scene,()=>{});
 bench.rebuild(cfg,court);const r=describeLocker(room);
 try{
  assert.equal(bench.roster.length,0);assert.equal(bench.collisionActors().length,0);
  for(let id=8;id<12;id++)assert(bench.sendLocker(id,'shared',null,null,{name:'Bot '+id,teamConfig:{number:String(id)}}));
  assert.equal(bench.roster.length,4);
  for(let i=0;i<2400;i++){
   bench.update(1/60,new V(4,0,9),[]);
   for(const a of bench.collisionActors())assert(r.inside(a.feet),a.feet.toArray());
  }
  const saved=bench.suspendLocker(8);assert(saved&&Array.isArray(saved.feet));assert(!bench.hasActor(8));assert.equal(bench.collisionActors().length,3);
  assert(bench.sendLocker(8,'shared',null,null,{name:'Bot 8'},saved));assert.equal(bench.roster.length,4);
 }finally{bench.dispose();}
});
for(const absent of [false,true])test('automatic entrance '+(absent?'without a door':'opens real leaf away')+', input locked until inside',()=>{
 const {court,leaf,state}=fixture(absent),scene=new Group();let ball;
 ball=createCourtBall({stage:new Element(),scene,camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[ball.player]});
 try{
  ball.rebuild(cfg,court);ball.setMode(true,true);ball.player.setActor(true);
  const p=ball.player;assert(p.spawnAtEntrance());assert(p.entering);assert(p.feet.z>8.15);
  for(let i=0;i<600&&p.entering;i++){
   if(!absent&&state.target){state.progress=1;state.open=true;leaf.rotation.y=state.swingSign*Math.PI/2;leaf.updateMatrixWorld(true);}
   p.steer(new V(1,0,0),new V(1,0,0),1/60,false);
   ball.update(1000/60,{width:800,height:450},true,'actor');
  }
  assert(!p.entering,'entry must complete');assert(p.feet.z<3.65&&p.feet.z>3.4,p.feet.toArray());assert(Math.abs(p.feet.x)<.1,p.feet.toArray());
  assert(state.open);if(!absent)assert.equal(state.swingSign,1);
 }finally{ball.dispose();}
});
test('warmup jump odds and reversible head roll',()=>{
 for(let i=0;i<100;i++){
  const random=()=>i/100;
  assert.notEqual(pickExercise(false,null,random).kind,'jump');
  assert.notEqual(pickExercise(true,'jump',random).kind,'jump');
  assert.equal(pickExercise(true,null,random).kind==='jump',i<5);
  const draws=[0,i/100];assert.equal(pickExercise(true,null,()=>draws.shift()).remaining,i<70?1:2);
 }
 const duration=2*rollSeconds+.75,pose=t=>headRoll(extraWarmupValue('head-roll',t,duration));
 assert.equal(pose(0).yaw,0);assert(pose(.4).yaw>.5);assert(pose(1.8).yaw<-.5);
 assert(pose(1.3).pitch<0);assert(pose(2.3).pitch>0);
 assert.deepEqual(pose(rollSeconds),pose(rollSeconds+.74));assert.deepEqual(pose(1.3),pose(duration-1.3));
});
function doorTrial(bot,run){
 const {court,leaf,state}=fixture();let ball;
 ball=createCourtBall({stage:new Element(),scene:new Group(),camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:false,isBot:()=>bot,peers:()=>[ball.player],ambientAllowed:()=>true});
 try{
  ball.rebuild(cfg,court);ball.setMode(true,true);const p=ball.player;p.setActor(true);p.park(true);
  run(p,leaf,state,()=>ball.update(1000/60,{width:800,height:450},true,'actor'),ball,court);
 }finally{ball.dispose();}
}
test('double jump rebounds on landing and cannot be selected again',()=>doorTrial(true,(p,leaf,d,tick)=>{
 const original=Math.random;
 try{
    // Idle delay, exercise selection, second jump.
    const draws=[.5,0,.9];Math.random=()=>draws.shift()??.5;p.beginWarmup();
  assert.equal(p.warmupExercise,'jump');
  let launches=0,air=false,gap=0;
  for(let i=0;i<210&&p.warmupExercise==='jump';i++){
   tick();const now=p.lift>.001;
   if(now&&!air)launches++;
   if(!now&&launches===1)gap++;
   air=now;
  }
  assert.equal(launches,2);assert(gap<=7);assert.notEqual(p.warmupExercise,'jump');
 }finally{Math.random=original;}
}));
test('only the aimed closed leaf opens; charged push closes faster',()=>{
 const speeds=[];
 for(const strength of [.12,1])doorTrial(false,(p,leaf,d,tick)=>{
  p.feet.set(0,0,7.2);const ray=new Ray(new V(0,1,7.2),new V(0,0,1));
  assert(!p.doorTarget(new Ray(ray.origin,new V(1,0,0))));
  const target=p.doorTarget(ray);assert(target);assert(p.openDoor(target));assert(!p.openDoor(target));
  d.swingSign=1;d.progress=1;d.open=true;leaf.rotation.y=Math.PI/2;leaf.updateMatrixWorld(true);
  p.feet.set(-1.15,0,7.2);assert(p.beginShove(new V(1,0,0),strength));
  for(let i=0;i<20;i++)tick();assert(!d.target);speeds.push(d.closeSpeed);
 });
 assert(speeds[1]>speeds[0]);
});
for(const side of [-1,1])test('bot pushes from outside, walking around tip when needed: '+side,()=>doorTrial(true,(p,leaf,d,tick)=>{
 d.target=d.open=true;d.progress=1;leaf.rotation.y=Math.PI/2;leaf.updateMatrixWorld(true);
 p.feet.set(-.65+side*.48,0,7.2);const goal=new V(-.65-side*2,0,7.2);
 let minZ=p.feet.z;
 for(let i=0;i<180&&d.target;i++){p.guard(goal,goal);tick();minZ=Math.min(minZ,p.feet.z);}
 assert(!d.target,'must close');assert.equal(minZ<6.6,side===1);
}));
test('warmup turns away from a closed door and wall; recovery still moves within 10 s',()=>doorTrial(true,(p,leaf,d,tick,ball)=>{
 p.feet.set(0,0,7.65);p.setEnergy(1);
 let moved=false;
 for(let i=0;i<590;i++){
  tick();if(i===80)assert(Math.cos(p.heading)<.1);
  if(ball.snapshot().warmup>=15)moved=true;
 }
 assert(moved);
}));
test('high arc clears both faces of main and side boards, with misses possible',()=>{
 for(const sideHoop of [false,true])for(const inside of [-1,1])for(const depth of [.86,1.1,1.65]){
  const ring={center:new V(0,3.05,0),scoring:{inside,sideHoop,threePointRadius:6.75,ringZ:0}};
  const axis=sideHoop?'z':'x',origin=new V(0,2.3,0);origin[axis]=-inside*depth;
  for(const roll of [0,.99]){
   const {velocity:v,shot}=overBoardFlight(origin,ring,origin,28,{mid:8},null,9.81,()=>roll);
   assert.equal(shot.success,roll===0);
   const t=-origin[axis]/v[axis];
   for(const edge of [.59,.25]){
    const s=t*(1-edge/depth);assert(origin.y+s*v.y-4.905*s*s>4.25);
   }
   const end=origin.clone().addScaledVector(v,t);end.y-=4.905*t*t;
   assert.equal(end.distanceTo(ring.center)<.01,shot.success);assert(v.y<9.81*t);
  }
 }
});
for(const start of [13.15,13.95])test('bot scores through physics over a real board from '+start,()=>doorTrial(true,(p,leaf,d,tick,ball,court)=>{
 const board=new Mesh(new BoxGeometry(.1,1.08,1.8),new MeshBasicMaterial());
 board.name='backboard';board.userData.ballCollider=true;board.position.set(12.845,3.59,0);court.add(board);
 const rim=new Group();rim.userData.ballRim=true;rim.position.set(12.425,3.05,0);court.add(rim);
 ball.rebuild(cfg,court);p.feet.set(start,0,0);p.catchBall(new V(start,1,0));
 const original=Math.random;
 try{
  Math.random=()=>.1;p.shoot(new V(-1,0,0),0);
  let peak=0;
  for(let i=0;i<240;i++){
   tick();ball.update(1000/60,{width:800,height:450},true,'ball');
   peak=Math.max(peak,p.ball.y);if(ball.snapshot().score)break;
  }
  assert(peak>4.25,'peak '+peak);assert.equal(ball.snapshot().score,2);
 }finally{Math.random=original;}
}));
test('seated locker guest walks to exit threshold before handoff',()=>{
 const {court,room}=fixture(),bench=createCourtBench(new Group(),()=>{});
 bench.rebuild(cfg,court);const r=describeLocker(room);
 try{
  for(let id=8;id<12;id++)assert(bench.sendLocker(id,'shared',null,null,{name:'Bot '+id,teamConfig:{number:String(id)}}));
  let arrived=null;assert(bench.returnPlayer(8,(point,heading,energy)=>{arrived=point;return true;}));
  for(let i=0;i<900&&!arrived;i++)bench.update(1/60,new V(),[]);
  assert(arrived,'must walk to doorway, not remain at bench');assert(arrived.distanceTo(r.entry)<.07);assert(!bench.hasActor(8));
 }finally{bench.dispose();}
});
