import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Group,Vector3 as V,OrthographicCamera} from 'three';
import {createDuel} from '../../resources/themes/mskba_app/js/court-duel.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
import {createIndependentPractice,humanBallPriority} from '../../resources/themes/mskba_app/js/court-independent-practice.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
function fixture(random=()=>.6){
 const court=new Group(),scene=new Group(),hoop=new Group();
 hoop.position.set(12.4,3.05,0);hoop.userData.ballRim=true;court.add(hoop);
 const cfg={L:28,W:15,indoor:true,fence:false};
 const players=[],balls=[],decision=createIndependentPractice({random}),received=[];
 let enabled=true;
 for(const id of [1,2,8,9]){
  const b=createCourtBall({stage:new Element(),scene,camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:id,peers:()=>players,dualBalls:()=>true,isBot:()=>id>=8,ambientAllowed:()=>false,independentFree:()=>enabled,independentPickup:(source,target,assigned)=>target.id===1||target.id>=8&&assigned===source&&source.loose,onIndependentCatch:(target,source,flight)=>{received.push([target.id,source.id,flight.reply]);if(target.id>=8)decision.caught(target,source,flight);}});
  balls.push(b);players.push(b.player);b.rebuild(cfg,court);b.setMode(true,true);b.player.setActor(id!==2);if(id>=8)b.player.park(true);
 }
 const [human,reserve,bot,mate]=players;
 human.placeActor(new V(-6,0,-4),0);human.take(human.feet.clone(),true);
 reserve.placeBall(new V(1,.125,0));reserve.setIndependentReserve(true);
 bot.placeActor(new V(-1,0,0),Math.PI/2);mate.placeActor(new V(-5,0,4),0);
 const frame=()=>{for(const b of balls)b.update(1000/60,{width:800,height:450},true,'actor');for(const b of balls)b.update(1000/60,{width:800,height:450},true,'ball');};
 return {players,balls,human,reserve,bot,mate,decision,received,frame,disable(){enabled=false;},count:()=>players.filter(p=>!p.parked).length,dispose:()=>balls.forEach(b=>b.dispose())};
}
test('real parked guest retrieves the existing reserve and shoots using court physics',()=>{
 const f=fixture();try{
  let picked=false,shot=false;
  for(let i=0;i<1800;i++){
   f.decision.update(1/60,[f.bot],f.players);f.frame();
   assert.equal(f.count(),2,'two physical balls');
   if(f.bot.carrying)picked=true;
   if(picked&&f.bot.airborne){shot=true;break;}
  }
  assert(picked,'guest collected reserve');assert(shot,'guest independently released a shot');
  assert(f.human.carrying);assert(f.reserve.parked);assert(f.bot.independentReserve);
 }finally{f.dispose();}
});
test('confirmed pass to parked warmup bot produces one reply, physical kick and no extra ball',()=>{
 let n=0;const f=fixture(()=>n++===0?.1:.99);try{
  f.human.placeActor(new V(-3,0,0),Math.PI/2);f.bot.placeActor(new V(0,0,0),-Math.PI/2);
  assert(f.human.pass(new V(1,0,0),.35,3));
  let got=false,kicked=false;
  for(let i=0;i<480;i++){
   f.frame();f.decision.update(1/60,[f.bot],f.players);assert.equal(f.count(),2);
   if(f.bot.carrying)got=true;
   if(got&&f.bot.airborne&&f.bot.footPass){kicked=true;break;}
  }
  assert(got,'actual catch');assert(kicked,'real foot pass');assert.equal(f.received.length,1);
  assert.equal(f.received[0][0],8);assert.equal(f.received[0][1],1);
  assert(!f.bot.independentReserve);
 }finally{f.dispose();}
});
test('an actual pass between guests transfers reserve without adding a third ball',()=>{
 const f=fixture();try{
  f.bot.placeActor(new V(0,0,0),Math.PI/2);f.mate.placeActor(new V(3,0,0),-Math.PI/2);
  assert(f.reserve.handoffBall(f.bot,true));
  assert(f.bot.practicePass(new V(1,0,0),.35,3,false));
  for(let i=0;i<180&&!f.mate.carrying;i++){f.frame();assert.equal(f.count(),2);}
  assert(f.mate.carrying);assert(f.bot.parked);assert(f.mate.independentReserve);assert(f.human.carrying);
 }finally{f.dispose();}
});
test('free-practice decisions never initiate a pass to the human and ignore response passes',()=>{
 const f=fixture(()=>.2);try{
  f.bot.placeActor(new V(0,0,0),Math.PI/2);assert(f.reserve.handoffBall(f.bot,true));
  f.human.park(true);f.mate.park(true);f.mate.placeActor(new V(4,0,0),-Math.PI/2);
  const target=[];
  f.bot.practicePass=(dir,strength,distance,reply)=>{target.push({dir:dir.toArray(),reply});return true;};
  f.decision.update(.1,[f.bot,f.mate],f.players);
  assert.equal(target.length,1);assert(target[0].dir[0]>.99);assert.equal(target[0].reply,false);
  assert.equal(f.decision.caught(f.bot,f.mate,{reply:true}),false);
  f.decision.reset();assert.equal(f.decision.state(8),undefined);
 }finally{f.dispose();}
});
test('a guest returns a received pass to the sender without starting a reply loop',()=>{
 let n=0;const f=fixture(()=>n++===0?.1:.2);
 try{
  f.human.placeActor(new V(-3,0,0),Math.PI/2);f.bot.placeActor(new V(0,0,0),-Math.PI/2);
  assert(f.human.pass(new V(1,0,0),.35,3));
  let got=false,replied=false;
  for(let i=0;i<600;i++){
   f.frame();f.decision.update(1/60,[f.bot],f.players);assert.equal(f.count(),2);
   if(f.bot.carrying)got=true;
   if(got&&f.human.carrying){replied=true;break;}
  }
  assert(got&&replied,'actual return catch');
  assert.deepEqual(f.received,[[8,1,false],[1,8,true]]);
 }finally{f.dispose();}
});
test('a sleeping guest does not wake to chase a ball or advance the decision timer',()=>{
 const f=fixture();try{
  Object.defineProperty(f.bot,'practiceSleeping',{value:true});
  for(let i=0;i<500;i++)f.decision.update(.1,[f.bot],f.players);
  assert.equal(f.decision.state(8),undefined);assert(f.bot.parked);assert(f.reserve.independentReserve);
 }finally{f.dispose();}
});
test('two guests can take both existing balls while the human is away',()=>{
 const f=fixture(()=>.6);try{
  f.human.placeBall(new V(-4,.12,3));f.human.placeActor(new V(-10,0,-6),0);
  f.mate.placeActor(new V(-4,0,2),0);
  let both=false;
  for(let i=0;i<900;i++){
   f.decision.update(1/60,[f.bot,f.mate],f.players);f.frame();
   assert.equal(f.count(),2);
   if(f.human.parked&&f.reserve.parked&&!f.bot.parked&&!f.mate.parked){both=true;break;}
  }
  assert(both,'both physical balls now occupy guest slots');assert(!f.human.carrying);
 }finally{f.dispose();}
});
test('a human near a ball or approaching it gets priority even if it is in a bot slot',()=>{
 const f=fixture(()=>.6);try{
  f.human.placeBall(new V(-3,.12,0));f.human.placeActor(new V(-3,0,1.3),0);
  assert(humanBallPriority(f.human,f.human.ball));
  f.human.placeActor(new V(-9,0,0),Math.PI/2);
  assert(!humanBallPriority(f.human,f.human.ball));
  f.human.goToBall(f.human.ball);assert(humanBallPriority(f.human,f.human.ball));
  assert(f.reserve.handoffBall(f.bot,false));
  f.bot.placeBall(new V(2,.12,0));
  f.human.placeActor(new V(2,0,1.1),0);
  assert(humanBallPriority(f.human,f.bot.ball));
  f.decision.update(.1,[f.bot],f.players);
  assert(!f.bot.carrying);assert.equal(f.count(),2);
 }finally{f.dispose();}
});
test('explicit request can receive a guest pass even when human slot contains a different free ball',()=>{
 const f=fixture(()=>.6);try{
  f.human.placeBall(new V(-8,.12,4));f.human.placeActor(new V(-3,0,0),Math.PI/2);
  f.bot.placeActor(new V(0,0,0),-Math.PI/2);assert(f.reserve.handoffBall(f.bot,true));
  f.decision.requestPass(true);
  for(let i=0;i<180&&!f.human.carrying;i++){f.decision.update(1/60,[f.bot],f.players);f.frame();assert.equal(f.count(),2);}
  assert(f.human.carrying,'human received explicitly requested pass');
  assert(f.received.some(r=>r[0]===1&&r[1]===8&&r[2]===true));
 }finally{f.dispose();}
});

test('joint practice accepts guests incrementally without restarting the other guest or losing either ball',()=>{
 const f=fixture(()=>.6),oldRandom=Math.random;Math.random=()=>.6;
 try{
  const {human,reserve,bot,mate}=f;
  const slots=Array.from({length:9},(_,i)=>f.players.find(p=>p.id===i+1)??{id:i+1,visible:false,sceneVisible:false,parked:true});
  const duel=createDuel(slots,()=>{});
  const config=id=>({id,team:'rival',height:185,weight:82,level:1,gender:'male'});
  assert(reserve.handoffBall(mate,true));assert.equal(f.count(),2);
  f.decision.update(.1,[bot,mate],f.players);
  const remainingPlan=f.decision.state(mate.id);
  const originalEnergy=mate.energy,originalBall=mate.ball.clone();
  duel.configure('team');
  assert(duel.addBot(config(bot.id),[],true));
  assert(duel.startTraining());
  assert.equal(duel.roster.length,1);assert(human.carrying);assert(mate.carrying);
  assert(mate.ball.equals(originalBall));assert.equal(mate.energy,originalEnergy);
  let shot=false;
  for(let i=0;i<600;i++){
   duel.update(1/60);
   f.decision.update(1/60,[mate],f.players);
   f.frame();
   assert.equal(f.count(),2);
   assert.equal(f.decision.state(mate.id),remainingPlan);
   if(mate.airborne){shot=true;break;}
  }
  assert(shot,'uninvited guest continues its previous individual practice');
  const ballBefore=mate.ball.clone(),feetBefore=mate.feet.clone(),energyBefore=mate.energy;
  assert(duel.addBot(config(mate.id),[],true));
  assert(duel.startTraining(),'already-active training accepts another member');
  assert.equal(duel.roster.length,2);assert(mate.airborne);
  assert(mate.ball.equals(ballBefore));assert(mate.feet.equals(feetBefore));assert.equal(mate.energy,energyBefore);
  assert.equal(f.count(),2);
  f.decision.update(.1,[],f.players);
  assert.equal(f.decision.state(mate.id),undefined,'joined actor no longer has the independent controller');
 }finally{Math.random=oldRandom;f.dispose();}
});
test('a guest already running wins the pickup against a bystander but cannot take a collected ball',()=>{
 for(const picked of [false,true]){
  const f=fixture();try{
   f.human.placeBall(new V(-6,.125,-4));
   f.decision.update(.1,[f.bot],f.players);
   assert.equal(f.decision.state(f.bot.id).chasing?.id,f.reserve.id);
   f.human.placeActor(new V(1,0,picked?.25:1.35),0);
   assert(humanBallPriority(f.human,f.reserve.ball));
   for(let i=0;i<190;i++){
    f.frame();f.decision.update(1/60,[f.bot],f.players);
    if(f.bot.carrying||f.human.carrying)break;
   }
   assert.equal(f.count(),2);
   assert(picked?f.human.carrying:f.bot.carrying);
  }finally{f.dispose();}
 }
});
test('a guest holding the ball directly under a rim steps into court and releases within ten seconds',()=>{
 for(const [x,z,offset,roll] of [[-12.4,0,0,.1],[12.4,0,.005,.6],[0,-6,0,.9],[0,6,-.005,.1]]){
  const f=fixture(()=>roll);
  try{
   const p=f.bot,ring=p.trainingBaskets[0],axis=z?'z':'x',inside=-Math.sign(x||z);
   ring.center.set(x,3.05,z);
   Object.assign(ring.scoring,{sideHoop:!!z,inside,ringZ:z});
   const start=new V(x,0,z);start[axis]+=offset;
   p.placeActor(start.clone(),0);assert(f.reserve.handoffBall(p,true));
   let moved=false;
   for(let i=0;i<600&&!p.airborne;i++){
    f.decision.update(1/60,[p],f.players);f.frame();
    if((p.feet[axis]-start[axis])*inside>.4)moved=true;
   }
   assert(moved,'must move away from the backboard');
   assert(p.airborne,'must release the ball');assert.equal(f.count(),2);
  }finally{f.dispose();}
 }
});
import {practiceBehindPass} from '../../resources/themes/mskba_app/js/court-independent-practice.js';
test('behind-the-back practice gathers, wraps and releases to the opposite side after a hand change',()=>{
 for(const cross of [false,true]){
  const f=fixture(),p=f.bot;
  try{
   p.placeActor(new V(),0);assert(f.reserve.handoffBall(p,true));
   if(cross){assert(p.feint(3));for(let i=0;i<38;i++)f.frame();}
   const hand=p.side;assert.equal(hand,cross?1:-1);
   f.mate.placeActor(new V(-hand*4,0,0),hand*Math.PI/2);
   assert(practiceBehindPass(p,[f.mate],()=>0));assert(p.locked);
   let behind=false,wide=false,prior=p.ball.clone();
   for(let i=0;i<21;i++){
    f.frame();assert(!p.airborne);assert(p.carrying);assert.equal(f.count(),2);
    assert(p.ball.distanceTo(prior)<.26,'no teleport from the hands to the release point');
    wide||=p.ball.x*hand>.36;behind||=p.ball.z<-.30;prior.copy(p.ball);
   }
   assert(wide&&behind);f.frame();assert(p.airborne);assert(p.ballVelocity.x*hand<0);
   for(let i=0;i<80&&!f.mate.carrying;i++)f.frame();
   assert(f.mate.carrying);assert.equal(f.count(),2);
  }finally{f.dispose();}
 }
});
test('a recipient who sits down during the wind-up cancels the release',()=>{
 const f=fixture(),p=f.bot;
 try{
  p.placeActor(new V(),0);assert(f.reserve.handoffBall(p,true));
  const target={id:81,feet:new V(4,0,0),visible:true,heading:0};
  assert(p.directedBehindPass(target));f.frame();target.seated=true;
  for(let i=0;i<45;i++)f.frame();
  assert(p.carrying&&!p.locked&&!p.airborne);assert.equal(f.count(),2);
 }finally{f.dispose();}
});
test('ball practice starts a controlled crossover once before pursuing a basket',()=>{
 for(const kind of [2,3]){
  const draws=[.6,.6,.6,.1,kind===2?.2:.8];
  const f=fixture(()=>draws.shift()??.6),p=f.bot;
  try{
   assert(f.reserve.handoffBall(p,true));
   f.decision.update(.1,[p],f.players);
   assert.equal(Math.abs(p.performingFeint),kind);
   for(let i=0;i<600&&!p.airborne;i++){f.decision.update(1/60,[p],f.players);f.frame();}
   assert(p.airborne);
  }finally{f.dispose();}
 }
});
