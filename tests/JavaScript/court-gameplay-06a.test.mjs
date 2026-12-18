import {test} from 'node:test';
import {twoStepState,twoStepFoot,FIRST_CONTACT,RIGHT_PUSH,SECOND_CONTACT,boundHeight} from '../../resources/themes/mskba_app/js/court-two-step.js';
import assert from 'node:assert/strict';
import {Group,BoxGeometry,Mesh,TorusGeometry,MeshBasicMaterial,Vector3 as V,OrthographicCamera} from 'three';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
import {passImpact} from '../../resources/themes/mskba_app/js/court-pass-impact.mjs';
import {createFinishRun,relativeNormalSpeed,chooseTrainingRim,actorHitDistance,createActorTap,warmupJumpMetres,finishStride} from '../../resources/themes/mskba_app/js/court-gameplay-06a.mjs';
import {runningFinishPower} from '../../resources/themes/mskba_app/js/court-finishes.js';
import {graphicsProfile,DEFAULT_GRAPHICS_MODE} from '../../resources/themes/mskba_app/js/court-performance.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
const sample=(x,z=0,extra={})=>({feet:new V(x,0,z),dribbling:true,...extra});
const rim={center:new V(0,3.05,0)};
test('running finish: long right stride, shorter left plant, right knee up without a third step',()=>{
 for(const speed of [2.5,4,7]){
  const {takeoff,groundFraction}=finishStride(3.4,speed),travel=3.4*groundFraction;
  const foot=(t,side)=>twoStepFoot(twoStepState(t*takeoff,takeoff,takeoff+.35,takeoff+.7),side,travel);
  const contacts=[],up=new Set();
  for(let i=0;i<=110;i++)for(const side of [-1,1]){
   const t=i/100,f=foot(t,side);
   if(f.y>.0951)up.add(side);else if(up.delete(side))contacts.push(side);
  }
  assert.deepEqual(contacts,[-1,1]);
  const world=(t,side)=>travel*t+foot(t,side).z;
  const right=world(FIRST_CONTACT,-1),left=world(SECOND_CONTACT,1);
  assert(right-world(0,1)>left-right && left>right);
  for(const [a,b,side] of [[FIRST_CONTACT,RIGHT_PUSH,-1],[SECOND_CONTACT,1,1]]){
   for(let i=0;i<=20;i++)assert(Math.abs(world(a+(b-a)*i/20,side)-world(a,side))<1e-6);
  }
  const firstPeak=boundHeight(FIRST_CONTACT*takeoff/2,takeoff);
  assert(firstPeak>boundHeight((RIGHT_PUSH+SECOND_CONTACT)*takeoff/2,takeoff)&&firstPeak<.13);
  for(const t of [0,FIRST_CONTACT,RIGHT_PUSH,SECOND_CONTACT,1])assert.equal(boundHeight(t*takeoff,takeoff),0);
  assert(foot(1,-1).y>.3&&foot(1,1).y<.1);
 }
});
function approach(run,start=6.4,speed=4){let x=start;run.tick(sample(x),1/60);for(let i=0;i<24;i++){x-=speed/60;run.tick(sample(x),1/60);}return x;}
test('actual pass rule: weak rear contact with legs does not fall, powerful exceptional hit still can',()=>{
 const hit={kind:'pass',contact:true,heading:0,incoming:{x:0,z:3},height:1.9,localY:.4,force:.3,normalSpeed:3};
 assert.equal(passImpact(hit).fall,false);assert.equal(passImpact(hit).reaction,false);
 assert.equal(passImpact({...hit,force:.6,normalSpeed:10}).fall,false);assert(passImpact({...hit,force:.6,normalSpeed:10}).reaction);
 assert(passImpact({...hit,force:.98,normalSpeed:19}).fall);
 assert.equal(relativeNormalSpeed(new V(4,0,0),null,new V(0,0,1)),0);
});
test('running finish requires actual continuous dribbling and cancels if blocked/stopped/turned',()=>{
 let run=createFinishRun(),x=approach(run);assert(run.arm(rim,{preferDunk:true}));
 let out;
 for(let i=0;i<90;i++){x-=4/60;out=run.tick(sample(x),1/60);if(out.phase==='gather')break;assert.equal(out.phase,'approach');}
 assert.equal(out.phase,'gather');assert(out.range>=3&&out.range<=6);
 for(const mutate of [x=>sample(x),x=>sample(x-.07,0,{blocked:true}),x=>sample(x+.07),x=>sample(x-2),x=>sample(x-.07,0,{held:true})]){
  run=createFinishRun();x=approach(run);assert(run.arm(rim));run.tick(mutate(x),1/60);assert(!run.state.armed);
 }
 run=createFinishRun();run.tick(sample(4.8),1/60);assert(!run.arm(rim));
});
test('screen hit test and pointer lifecycle reject distant points and swipes',()=>{
 const rect={left:100,top:100,width:40,height:80};assert.equal(actorHitDistance(120,140,rect),0);assert.equal(actorHitDistance(600,300,rect),Infinity);
 const start={pointerId:1,clientX:120,clientY:140,time:10},end={...start,time:180,clientX:124};
 assert(createActorTap(start).finish(end));assert(!createActorTap(start).finish({...end,pointerId:2}));
 const swipe=createActorTap(start);swipe.move({...end,clientX:140});assert(!swipe.finish(end));
});
test('medium profile and warm-up jump bounds',()=>{
 assert.equal(DEFAULT_GRAPHICS_MODE,'medium');assert.deepEqual(graphicsProfile(),graphicsProfile('medium',false,true));
 assert.deepEqual(graphicsProfile('medium',true,true),{fps:30,dpr:1.5,pixels:900000,antialias:true,anisotropy:8,shadows:false});
 for(const max of [30,45,60,85,200])for(const fraction of [0,.25,.5,.75,1]){
  const h=warmupJumpMetres(max,()=>fraction);assert(h>=.30&&h<=.60&&h<=max/100+1e-10);
 }
});
function fixture({isBot=false,warm=false,boxes=[],visitDesk,catchDesk}={}){
 const scene=new Group(),court=new Group(),camera=new OrthographicCamera(-16,16,9,-9);
 const mk=(x,z,side=false)=>{const ring=new Mesh(new TorusGeometry(.23,.025,8,24),new MeshBasicMaterial());ring.position.set(x,3.05,z);ring.userData.ballRim=true;ring.userData.ballScoring={inside:side?-1:1,sideHoop:side,threePointRadius:6.75,keyHalfWidth:2.45,freeThrowX:x-4};court.add(ring);};
 mk(0,0);mk(8,6,true);
 let ball,competitive=false;
 ball=createCourtBall({stage:new Element(),scene,camera,orbit:{enabled:true},request(){},reduce:true,ballId:1,visitDesk,catchDesk,benchBoxes:()=>boxes,ambientAllowed:()=>warm,peers:()=>[ball.player],isBot:()=>isBot,competitive:()=>competitive,getSkills:()=>({speed:9,jump:85})});
 ball.rebuild({L:28,W:15,indoor:false,fence:false},court);ball.setMode(true,true);ball.player.setActor(true);
 const p=ball.player,step=(moving=true)=>{if(!isBot)p.steer(moving?new V(-1,0,0):new V(),new V(-1,0,0),1/60,false);ball.update(1000/60,{width:800,height:450},true,'actor');ball.update(1000/60,{width:800,height:450},false,'ball');};
 return {ball,p,step,competitive:value=>competitive=value};
}
test('bot leg transfers: 35% pairs, both starting hands and legs, timed return only once',()=>{
 const {ball,p,step}=fixture({isBot:true}),original=Math.random;
 try{
  p.take(p.feet.clone(),true);
  const start=(roll,leg,gap)=>{
   const draws=[roll,leg,gap];Math.random=()=>draws.shift()??.5;
   try{assert(p.feint(2));}finally{Math.random=original;}
  };
  for(const gap of [0,.5,.9999])for(const leg of [.25,.75]){
   const hand=p.side,kind=leg<.5?-2:2;
   start(.3499,leg,gap);assert.equal(ball.snapshot().motion[4],kind);
   for(let i=0;i<35&&p.side===hand;i++)step(false);
   assert.equal(p.side,-hand);assert(p.performingFeint);assert(!p.feint(3));
   let frames=0;while(!ball.snapshot().motion[4]&&frames<32){step(false);frames++;}
   assert.equal(frames,Math.ceil(6+24*gap));assert.equal(ball.snapshot().motion[4],-kind);
   for(let i=0;i<65;i++)step(false);
   assert.equal(p.side,hand);assert(!p.performingFeint);
   start(.35,leg,0);assert.equal(ball.snapshot().motion[4],kind);
   for(let i=0;i<65;i++)step(false);
   assert.equal(p.side,-hand);assert(!p.performingFeint);
  }
  start(0,0,1);for(let i=0;i<32;i++)step(false);
  p.park(true);p.take(p.feet.clone(),true);assert(!p.performingFeint);
 }finally{ball.dispose();}
});
test('human leg transfer never schedules an automatic return',()=>{
 const {ball,p,step}=fixture(),original=Math.random;
 try{
  p.take(p.feet.clone(),true);const hand=p.side;Math.random=()=>0;
  assert(p.feint(2));for(let i=0;i<65;i++)step(false);
  assert.equal(p.side,-hand);assert(!p.performingFeint);
 }finally{Math.random=original;ball.dispose();}
});
test('real training ball allows side basket; match excludes it',()=>{
 const {ball,p,competitive}=fixture({isBot:true});
 try{p.feet.set(8,0,4);assert(p.basket().scoring.sideHoop);assert(chooseTrainingRim(p.feet,p.trainingBaskets).scoring.sideHoop);
 competitive(true);assert(!p.basket().scoring.sideHoop);assert(!p.trainingBaskets.some(r=>r.scoring.sideHoop));}finally{ball.dispose();}
});
test('real player keeps dribbling during running charge; gathers later and releases while moving',()=>{
 const {ball,p,step}=fixture();const old=Math.random;Math.random=()=>.1;
 try{
  p.feet.set(6.7,0,0);p.take(p.feet.clone(),true);
  assert(!p.finishAtRim(new V(-1,0,0),false),'standing player cannot gather two steps');
  for(let i=0;i<120&&p.feet.x>5;i++)step();
  assert(p.feet.x<=5&&p.feet.x>4.7);assert(ball.inspect().dribbling);
  p.gather(.04);assert(ball.inspect().dribbling,'running charge does not stop dribbling');p.gather(-1);
  assert(p.finishAtRim(new V(-1,0,0),false));
  let gathered=false,released=false,gatherX=null,previous=p.feet.x;
  for(let i=0;i<150;i++){
   step();const state=ball.inspect();
   assert(Math.abs(previous-p.feet.x)<.17,'no teleport');
   if(state.lastFinish==='layup'&&!gathered){gathered=true;gatherX=p.feet.x;assert(state.held&&!state.dribbling);}
   if(gathered&&state.flying){released=true;break;}
   previous=p.feet.x;
  }
  assert(gathered&&gatherX<=6&&gatherX>=3,'gather only within steps');assert(released,'ball released after gather');
  assert(p.feet.x<gatherX-.9,'two-step approach travels forward');
 }finally{Math.random=old;ball.dispose();}
});

test('running shot starts immediately for weak and powerful presses, using motion not the camera',()=>{
 for(const strength of [.05,.55,.95]){
  const {ball,p,step}=fixture();const old=Math.random;Math.random=()=>.1;
  try{
   p.feet.set(6.7,0,0);p.take(p.feet.clone(),true);
   assert(!p.beginRunningFinish(),'standing player cannot start running shot');
   for(let i=0;i<120&&p.feet.x>5;i++)step();
   const start=p.feet.x;assert(p.beginRunningFinish());assert(ball.inspect().held);assert.equal(ball.inspect().lastFinish,'layup');
   let contacts=0,airborne=false;
   const observe=()=>{
    if(p.lift>.005)airborne=true;
    if(airborne&&p.lift<.001){contacts++;airborne=false;}
   };
  for(let i=0;i<12;i++){
   const before=p.feet.x;step(false);observe();
   assert(before>p.feet.x,'no pause when gathering the ball');
  }
   p.setRunningFinishPower(strength);
   const tier=p.dunkTier(3.05),expected=runningFinishPower(tier,strength,1).kind===2?'dunk':'layup';
   assert.equal(ball.inspect().lastFinish,expected);
   let released=false,previous=p.feet.x;

    for(let i=0;i<120;i++){
     step(false);
     observe();
     if(!ball.inspect().flying)assert(previous>p.feet.x,'no pause on the way to the rim');
     assert(Math.abs(previous-p.feet.x)<.22,'no teleport or restart');previous=p.feet.x;
     if(ball.inspect().flying){released=true;break;}
    }
    assert.equal(contacts,2,'two distinct supports before takeoff');assert(p.lift>.2);
   assert(p.feet.x>=.45&&p.feet.x<=1.55);
   if(expected==='layup'){
    const releaseX=p.feet.x;
    for(let i=0;i<6;i++)step(false);
    assert(p.feet.x<releaseX-.03,'forward motion continues after ball release');
   }
   assert(released&&p.feet.x<start-1.5);
  }finally{Math.random=old;ball.dispose();}
 }
 assert.equal(runningFinishPower(0,1,1).kind,1);
 assert.equal(runningFinishPower(1,1,1).hand,1);
 assert.equal(runningFinishPower(3,1,1).hand,0);
});
test('net recovery requires a separate raised-hand jump per section',()=>{
 const {ball,p,step}=fixture();
 try{
  const court=new Group(),panel=new Mesh(new BoxGeometry(.96,.035,3.8),new MeshBasicMaterial());
  panel.name='court-protection-net';panel.userData.ballCollider=true;
  panel.position.set(5,2.38,0);court.add(panel);court.updateMatrixWorld(true);
  ball.rebuild({L:28,W:15,indoor:false,fence:false},court);
  p.feet.set(3,0,0);p.ball.set(5,2.65,.1);
  ball.receiveImpact(new V(),new V());
  for(let i=0;i<100;i++)step(false);
  assert(p.caughtInNet,'settles on the canopy');
  let jumps=0;
  while(p.caughtInNet&&jumps<5){
   const z=p.ball.z;
   p.feet.set(4.55,0,z);
   assert(p.jump());p.raiseHands();jumps++;
   for(let i=0;i<90;i++)step(false);
   if(p.caughtInNet)assert(p.ball.z-z>.6&&p.ball.z-z<.85);
  }
  assert(jumps>=2&&jumps<=4);assert(!p.caughtInNet);
 }finally{ball.dispose();}
});
import {createAthlete} from '../../resources/themes/mskba_app/js/court-athlete.js';
test('both layups keep balance arm down and behind; scoop palm faces up under the ball',()=>{
 for(const hand of [-1,1])for(const style of ['extended','floater']){
  const scene=new Group(),actor=createAthlete(scene,4,'#596');
  actor.configure({height:1,width:1},{gender:'male'});
  actor.startShot(1,false,3.05,hand,style,1,null,{jump:60,travel:3.6,distance:4.5,takeoff:.6});
  actor.tick(.6+Math.sqrt(1.2/9.81));
  actor.render(0,false,false,true,0,true);
  scene.updateMatrixWorld(true);
  const shoot=scene.getObjectByName('player-hand-'+(hand===-1?'right':'left'));
  const free=scene.getObjectByName('player-hand-'+(hand===-1?'left':'right'));
  const shoulder=scene.getObjectByName((hand===-1?'left':'right')+'-arm');
  const diff=free.getWorldPosition(new V()).sub(shoulder.getWorldPosition(new V()));
  assert(diff.y<-.32&&diff.z<-.16);
  if(style==='extended'){
   const palm=new V(0,-1,0).applyQuaternion(shoot.quaternion);
   const delta=actor.release().sub(shoot.getWorldPosition(new V()));
   assert(palm.y>.98&&delta.y>.09&&delta.y<.18&&Math.abs(delta.x)<.04);
  }
  actor.dispose();
 }
});
test('a warming bot facing a wall moves away or turns aside',()=>{
 const {ball,p,step}=fixture({isBot:true,warm:true});
 const old=Math.random;Math.random=()=>.25;
 try{
  p.park(true);p.feet.set(0,0,7.15);p.visitFace(new V(0,0,1));p.beginWarmup();
  for(let i=0;i<180;i++)step(false);
  assert(p.feet.z<6.78||Math.cos(p.heading)<.1);
 }finally{Math.random=old;ball.dispose();}
});
import {Box3} from 'three';
test('AI lands on bench, chair and mat before reaching above floor jump range',()=>{
 for(const [h,w] of [[.55,.42],[.4925,.44],[.52,.52]]){
  const box=new Box3(new V(5-w/2,0,-.22),new V(5+w/2,h,.22));
  const {p,ball,step}=fixture({isBot:true,boxes:[box]});
  try{
   p.feet.set(box.min.x-.44,0,0);
   assert(p.mountNetSeat(new V(5,0,0)));
   for(let i=0;i<75;i++)step(false);
   assert(Math.abs(p.lift-h)<.01,'height '+p.lift+' x '+p.feet.x);
   assert(Math.abs(p.feet.x-5)<.065);
   assert(p.jump());p.raiseHands();
   let peak=0;
   for(let i=0;i<70;i++){step(false);if(p.blocking)peak=Math.max(peak,p.lift);}
   assert(peak>h+.78);
  }finally{ball.dispose();}
 }
});
test('a high trapped ball only moves after climbing the seat and jumping again',()=>{
 const box=new Box3(new V(4.79,0,-1),new V(5.21,.55,1));
 const {ball,p,step}=fixture({isBot:true,boxes:[box]});
 try{
  const court=new Group(),panel=new Mesh(new BoxGeometry(.96,.035,3.8),new MeshBasicMaterial());
  const y=p.height+.85+.48+.16;
  panel.name='court-protection-net';panel.userData.ballCollider=true;panel.position.set(5,y,0);
  court.add(panel);ball.rebuild({L:28,W:15,indoor:false,fence:false},court);
  p.feet.set(4.35,0,0);p.ball.set(5,y+.3,.1);ball.receiveImpact(new V(),new V());
  const wait=()=>{for(let i=0;i<100;i++)step(false);};
  wait();assert(p.caughtInNet);
  assert(p.jump());p.raiseHands();wait();assert(Math.abs(p.ball.z-.1)<.01);
  assert(p.mountNetSeat(new V(5,0,0)));wait();assert(p.lift>.54);
  assert(p.jump());p.raiseHands();wait();assert(p.ball.z>.8);
 }finally{ball.dispose();}
});
test('a chat at the desk survives obstacle avoidance and lasts long enough to reply',()=>{
 const box=new Box3(new V(1.48,0,-.65),new V(2.1,.78,.65));
 let replied=false,ended=false,spoken=0;
 const visit={goal:new V(1.02,0,0),point:new V(2.5,0,0),valid:()=>!ended,
  listen:reply=>{replied||=reply;spoken++;},end:()=>{ended=true;}};
 const {p,ball,step}=fixture({isBot:true,warm:true,boxes:[box],visitDesk:()=>visit});
 const original=Math.random;
 try{
  Math.random=()=>.10;p.feet.set(0,0,0);p.park(true);p.beginWarmup();
  for(let i=0;i<1200&&!ended;i++)step(false);
  assert(replied&&ended&&spoken>=240,'conversation frames '+spoken);
 }finally{Math.random=original;ball.dispose();}
});
test('a bot leaves the projected protection net before shooting',()=>{
 const {ball,p,step}=fixture({isBot:true});
 try{
  const court=new Group(),panel=new Mesh(new BoxGeometry(1,.035,3),new MeshBasicMaterial());
  panel.name='court-protection-net';panel.userData.ballCollider=true;panel.position.set(6,2.52,0);court.add(panel);
  ball.rebuild({L:28,W:15,indoor:true},court);p.feet.set(6,0,0);p.take(p.feet.clone(),true);
  assert(p.clearNet());for(let i=0;i<65;i++)step(false);
  assert(p.carrying&&p.feet.x<5.2,'x='+p.feet.x);
  assert(!p.clearNet());
 }finally{ball.dispose();}
});
import {addInformationTable,createCourtStatistic} from '../../resources/themes/mskba_app/js/court-statistic.js';
test('the seat does not reduce release velocity for a shot, pass or long pass',()=>{
 for(const mode of ['shot','pass','long']){
  const speeds=[];
  for(const desk of [false,true]){
   const {ball,p,step}=fixture();
   try{
    const court=new Group(),ring=new Group();
    ring.position.set(10,3.05,2);ring.userData.ballRim=true;court.add(ring);
    if(desk)court.userData.statisticSeat={point:[7,0,0]};
    ball.rebuild({L:28,W:15,indoor:true},court);p.feet.set(0,0,0);p.take(p.feet.clone(),true);
    if(mode==='shot')p.shoot(new V(1,0,0),0,.8,1);
    else p.pass(new V(1,0,0),mode==='pass'?.65:1,7);
    for(let i=0;i<120&&!p.airborne;i++)step(false);
    assert(p.airborne);speeds.push(p.ballVelocity.length());
   }finally{ball.dispose();}
  }
  assert(Math.abs(speeds[0]-speeds[1])<.01,mode+' '+speeds);
 }
});
test('a direct hit rocks only the lid, a higher ball reaches the seated operator and is released',()=>{
 for(const high of [false,true]){
  const stat=createCourtStatistic(new Group(),()=>{});
  const {ball,p,step}=fixture({catchDesk:stat.receive});
  try{
   const court=new Group(),wall=new Group();wall.name='long_1';wall.position.z=8.15;court.add(wall);
   const cfg={L:28,W:15,indoor:true,informationTable:{wall:'long_1',position:50,statistic:true}};
   const table=addInformationTable(court,cfg,(g,w,h,d,x,y,z,m)=>{
    const o=new Mesh(new BoxGeometry(w,h,d),m);o.position.set(x,y,z);g.add(o);return o;
   },color=>new MeshBasicMaterial({color}));
   const laptop=table.getObjectByName('court-desk-laptop');
   const original=laptop.instanceMatrix.array.slice();
   ball.rebuild(cfg,court);stat.rebuild(cfg,court);stat.update(.02,true);
   p.ball.set(0,high?1.39:1.02,6.42);ball.receiveImpact(new V(0,0,9),new V());
   let held=false,rebounded=false;
   for(let i=0;i<10;i++){
    step(false);stat.update(1/60,true);laptop.tickLid(1/60);
    held||=p.benchHolding;rebounded||=p.ballVelocity.z<0;
   }
   assert.equal(held,high);assert.equal(rebounded,!high);
   if(high)assert.deepEqual(laptop.instanceMatrix.array,original);
   else assert.notDeepEqual(laptop.instanceMatrix.array,original);
   assert.deepEqual(laptop.instanceMatrix.array.slice(0,16),original.slice(0,16));
   for(let i=0;i<110;i++){stat.update(.05,true);laptop.tickLid(.05);}
   assert(!p.benchHolding);assert.deepEqual(laptop.instanceMatrix.array,original);
  }finally{stat.dispose();ball.dispose();}
 }
});
test('after a shot the first two completed stretches precede any warm-up jump',()=>{
 const {ball,p,step}=fixture({isBot:true,warm:true}),original=Math.random;
 try{
  p.feet.set(4,0,0);p.take(p.feet.clone(),true);p.shoot(new V(-1,0,0),0);
  for(let i=0;i<120&&!p.airborne;i++)step(false);
  assert(p.airborne);
  p.park(true);Math.random=()=>0;p.beginWarmup();
  assert.equal(p.warmupExercise,'left');
  p.interruptWarmup();p.beginWarmup();
  assert.equal(p.warmupExercise,'right');
  const kinds=[p.warmupExercise];
  for(let i=0;i<320&&kinds.length<3;i++){
   step(false);
   if(p.warmupExercise==="walk")p.beginWarmup();
   if(p.warmupExercise&&p.warmupExercise!==kinds.at(-1))kinds.push(p.warmupExercise);
  }
  assert.deepEqual(kinds,['right','left','jump']);
 }finally{Math.random=original;ball.dispose();}
});
