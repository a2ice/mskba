export const RUN_SHOVE = Object.freeze({window:.36,minimumRun:.18,minimumSpeed:2.8,minimumAlignment:.78,contactGrace:.15,maxSpeed:9});
export function createRunShoveTracker(rules=RUN_SHOVE){
 let now=0,samples=[];
 function reset(){now=0;samples=[];}
 function advance(dt,dx,dz,{eligible=true,blocked=false}={}){
  if(!Number.isFinite(dt)||dt<=0)return;
  if(dt>.1||!eligible||![dx,dz].every(Number.isFinite)){reset();return;}
  now+=dt;
  const distance=Math.hypot(dx,dz),speed=distance/dt;
  if(speed>rules.maxSpeed){reset();return;}
  if(speed<.1&&!blocked){samples=[];return;}
  if(speed>=.1&&!(blocked&&speed<rules.minimumSpeed))samples.push({start:now-dt,end:now,x:dx,z:dz});
  samples=samples.filter(s=>s.end>now-rules.window);
 }
 function qualifies(dx,dz){
  const length=Math.hypot(dx,dz);
  if(!Number.isFinite(length)||length<1e-5||!samples.length)return false;
  const last=samples.at(-1);
  if(now-last.end>rules.contactGrace+1e-8)return false;
  const ux=dx/length,uz=dz/length;
  let duration=0,projected=0,travelled=0,end=last.end;
  for(let i=samples.length-1;i>=0;i--){
   const s=samples[i],d=Math.hypot(s.x,s.z);
   if(end-s.end>1e-5)break;
   const dot=s.x*ux+s.z*uz;
   if(dot/d<rules.minimumAlignment||dot/(s.end-s.start)<rules.minimumSpeed)break;
   const span=Math.max(0,s.end-Math.max(s.start,now-rules.window)),fraction=span/(s.end-s.start);
   duration+=span;projected+=dot*fraction;travelled+=d*fraction;end=s.start;
  }
  return duration+1e-8>=rules.minimumRun&&projected/duration+1e-8>=rules.minimumSpeed&&projected/travelled>=rules.minimumAlignment;
 }
 return {advance,qualifies,reset};
}
export function runShoveStrength(tracker,charged,targetDelta,eligible=true){
 const base=Math.min(1,Math.max(0,Number.isFinite(charged)?charged:0));
 return eligible&&tracker?.qualifies(targetDelta?.x,targetDelta?.z)?1:base;
}
