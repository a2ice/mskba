import {behindSide,selectBehindReceiver} from './court-directed-pass.js';

export function practiceDribble(p,random=Math.random){
 if(random()>=.55)return false;
 const kind=random()<.62?2:3;
 if(!p.feint?.(kind*behindSide(p)))return false;
 p.guard(null);return true;
}
export function practiceBehindPass(p,mates,random=Math.random){
 if(!mates.length||random()>=.45)return false;
 const receiver=selectBehindReceiver(p,mates,behindSide(p),{maxRange:9});
 return !!receiver&&!!p.directedBehindPass?.(receiver);
}
// Local decision layer. All movement, possession and ball flight remain in
// createCourtBall. A reply is triggered only by a confirmed physical catch.
const ground=v=>v.clone().setY(0);
const ready=p=>p?.visible&&!p.performingFeint&&!p.visitingDesk&&!p.arriving&&!p.leaving&&!p.seated&&!p.locked&&!p.jumping&&!p.energyResting&&!p.attending&&!p.interiorBounds;
const canReceive=p=>ready(p)&&!p.carrying&&(p.parked||!p.ai&&p.ballAvailable&&!p.airborne);
const range=(a,b)=>Math.hypot(a.x-b.x,a.z-b.z);
// The human has a temporary claim based on actual position/input, not ball ID.
export function humanBallPriority(human,point){
 return !!human?.visible&&!human.carrying&&!human.seated&&
  (range(human.feet,point)<=1.5||human.approachingBall?.(point));
}
export function createIndependentPractice({random=Math.random}={}){
 const states=new Map();
 let debt=0,passRequest=0,passHeld=false;
 function requestPass(active){if(active&&!passHeld)passRequest=1.5;passHeld=!!active;if(!active)passRequest=0;}
 function enter(id){
  if(!states.has(id))states.set(id,{mode:random()<.45?'warmup':'practice',remaining:12+random()*23,plan:null,wait:0,reply:null});
  return states.get(id);
 }
 function caught(target,source,flight){
  if(!target||target===source||!flight||flight.reply||!target.carrying)return false;
  const s=enter(target.id);
  if(s.mode!=='warmup'&&source.ai)return false;
  s.reply={from:source.id,delay:.35+random()*.65};s.plan=null;return true;
 }
 function pass(p,target,reply=false){
  if(!canReceive(target))return false;
  const dir=ground(target.feet).sub(p.feet),distance=dir.length();
  if(distance<1.3||distance>10)return false;
  return p.practicePass(dir.normalize(),Math.max(.35,Math.min(.69,(distance/1.05-5.5)/10)),distance,reply);
 }
 function update(dt,guests,players){
  const ids=new Set(guests.map(p=>p.id));
  for(const id of states.keys())if(!ids.has(id))states.delete(id);
  if(!guests.length){debt=0;passRequest=0;return false;}
  debt+=Math.min(.1,Math.max(0,dt));
  if(debt<.1-1e-6)return false;
  dt=Math.min(.2,debt);debt=0;
  let moving=false;
  const claimed=new Set(),human=players[0];
  if(passRequest>0){
   passRequest=Math.max(0,passRequest-dt);
   if(canReceive(human)){
    const senders=guests.filter(p=>ready(p)&&p.carrying&&range(p.feet,human.feet)>1.3&&range(p.feet,human.feet)<10)
      .sort((a,b)=>range(a.feet,human.feet)-range(b.feet,human.feet));
    for(const p of senders){
     p.guard(null);p.stop();p.interruptWarmup();
     if(pass(p,human,true)){const s=enter(p.id);s.plan=null;s.reply=null;s.wait=1.2;passRequest=0;moving=true;break;}
    }
   }
  }
  for(const p of guests){
   if(!ready(p)||p.practiceSleeping)continue;
   const s=enter(p.id);
   s.wait=Math.max(0,s.wait-dt);
   if(s.reply){
    if(!p.carrying){s.reply=null;continue;}
    s.reply.delay-=dt;if(s.reply.delay>0)continue;
    const source=players.find(a=>a.id===s.reply.from);
    const candidates=[source,human].filter((a,i,all)=>canReceive(a)&&a!==p&&range(a.feet,p.feet)<10&&all.indexOf(a)===i);
    const n=random(),target=n<.48?candidates[0]:candidates.at(-1);
    p.guard(null);p.stop();p.interruptWarmup();
    if(!(n<.72&&target&&pass(p,target,true))){
     const dir=target?ground(target.feet).sub(p.feet):p.basket()?.center.clone().sub(p.feet).setY(0);
     if(dir?.lengthSq()>.01)p.kickOpening(dir.clone().normalize(),Math.min(7,dir.length()));
     else p.kickOpening(p.feet.clone().set(Math.sin(p.heading),0,Math.cos(p.heading)),3);
    }
    s.reply=null;s.wait=1.2;moving=true;continue;
   }
   if(s.wait>0)continue;
   if(!p.carrying){
    s.remaining-=dt;
    if(s.remaining<=0){s.mode=s.mode==='practice'?'warmup':'practice';s.remaining=12+random()*23;s.plan=null;}
    // Once a run has started, proximity alone cannot cancel it. A pickup,
    // pass or change of possession immediately ends the race.
    if(s.chasing&&(!s.chasing.loose||claimed.has(s.chasing.id)||(!p.parked&&p!==s.chasing)||range(p.feet,s.chasing.ball)>15))s.chasing=null;
    // Either physical ball may be collected. The slot is not ownership.
    const own=!p.parked;
    if((s.mode==='practice'||own||s.chasing)&&p.trainingBaskets.length){
     const candidates=s.chasing?[s.chasing]:players.filter(b=>b.loose&&!claimed.has(b.id)&&range(p.feet,b.ball)<15&&b.ball.y<.3&&
       (b===p||p.parked)&&!humanBallPriority(human,b.ball)).sort((a,b)=>range(p.feet,a.ball)-range(p.feet,b.ball));
     if(candidates.length){
      const b=candidates[0];claimed.add(b.id);s.chasing=p.practiceRetrieve(b)?b:null;moving=true;continue;
     }
     if(!p.parked&&p.airborne){p.practiceRetrieve(p);moving=true;continue;}
    }
    p.clearPracticeTarget();
    if(!p.warming&&p.parked)p.beginWarmup();
    s.plan=null;continue;
   }
   s.chasing=null;p.clearPracticeTarget(false);
   if(p.clearNet?.()){s.plan=null;moving=true;continue;}
   if(!s.plan){
    const mates=guests.filter(a=>a!==p&&canReceive(a)&&range(a.feet,p.feet)>1.3&&range(a.feet,p.feet)<10);
    if(practiceBehindPass(p,mates,random)){s.wait=1.1;moving=true;continue;}
    if(mates.length&&random()<.24){const mate=mates[Math.floor(random()*mates.length)];if(pass(p,mate)){s.wait=1.1;moving=true;continue;}}
    const ring=p.basket();if(!ring){p.guard(null);continue;}
    const n=random();s.plan={ring,kind:n<.35?'drive':n<.72?'mid':'three',age:0};
    if(practiceDribble(p,random)){moving=true;continue;}
   }
   const plan=s.plan,ring=plan.ring;
   if(!p.trainingBaskets.includes(ring)){s.plan=null;continue;}
   plan.age+=dt;
   const delta=ground(ring.center).sub(p.feet),distance=delta.length();
   // Directly under the hoop there is no horizontal aim vector. Keep the
   // attack clock running and step into the court, including at side hoops.
   const dir=delta.clone().normalize();
   if(distance<.6){
    dir.set(0,0,0);dir[ring.scoring.sideHoop?'z':'x']=-ring.scoring.inside;
    if(plan.age<7){
     const goal=ground(ring.center).addScaledVector(dir,-1.6);
     p.guard(goal,ring.center,3.55);moving=true;continue;
    }
   }
   const radius=plan.kind==='drive'?1.1:plan.kind==='mid'?4.1:(ring.scoring?.threePointRadius??6.75)+.65;
   if(plan.kind==='drive'&&distance<=6&&distance>=3&&plan.age>.22&&p.finishAtRim(dir,random()<.45)){s.plan=null;s.wait=.9;moving=true;continue;}
   if((plan.kind!=='drive'&&Math.abs(distance-radius)<.55&&plan.age>.45)||plan.age>=7||plan.kind==='drive'&&distance<2.1){
    p.guard(null);p.stop();p.shoot(dir,0);s.plan=null;s.wait=.9;moving=true;continue;
   }
   if(!plan.goal)plan.goal=ground(ring.center).addScaledVector(dir,-radius);
   p.guard(plan.goal,ring.center,3.55);moving=true;
  }
  return moving;
 }
 return {update,caught,requestPass,state:id=>states.get(id),reset(){states.clear();debt=0;passRequest=0;passHeld=false;}};
}
