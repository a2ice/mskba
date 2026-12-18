export const behindReleaseTime=.36;
export const behindDuration=behindReleaseTime+.20;
export const behindSide=passer=>passer.side<0?1:-1;
const clamp=(v,lo,hi)=>Math.max(lo,Math.min(hi,v));
const finite=v=>Number.isFinite(v);
const point=p=>p?.feet&&[p.feet.x,p.feet.z].every(finite);
const direction=heading=>({x:Math.sin(heading),z:Math.cos(heading)});
export function selectBehindReceiver(passer,players,side,{teamOnly=false,teamOf=()=>null,maxRange=12}={}){
 if(!point(passer)||!finite(passer.heading)||![1,-1].includes(side))return null;
 const f=direction(passer.heading),own=teamOnly?teamOf(passer):null;
 if(teamOnly&&own==null)return null;
 let best=null;
 for(const p of players){
  if(!p||p===passer||p.id===passer.id||!point(p)||!p.visible||p.hasActor===false||p.seated||p.leaving||p.arriving||p.locked||p.energyResting||p.carrying||p.jumping)continue;
  if(teamOnly&&teamOf(p)!==own)continue;
  const dx=p.feet.x-passer.feet.x,dz=p.feet.z-passer.feet.z,d=Math.hypot(dx,dz);
  if(d<1.05||d>maxRange)continue;
  const lateral=(dx*f.z-dz*f.x)*side/d;
  if(lateral<.22)continue;
  const toward=p.heading==null?0:(-dx*Math.sin(p.heading)-dz*Math.cos(p.heading))/d;
  const rank=2.2*lateral-.12*d+(p.callingPass?.85:0)+.22*Math.max(0,toward);
  if(!best||rank>best.rank||(rank===best.rank&&String(p.id)<String(best.receiver.id)))best={receiver:p,rank};
 }
 return best?.receiver??null;
}
export function behindReleasePoint(passer,side){
 const f=direction(passer.heading),x=passer.feet.x,z=passer.feet.z;
 return {x:x-.36*f.x+side*.10*f.z,y:passer.height*.54+(passer.lift??0),z:z-.36*f.z-side*.10*f.x};
}
export function behindPassPlan(passer,receiver,side,{gravity=9.81,passSpeed=()=>11,maxLead=.95,release=null}={}){
 if(!point(passer)||!point(receiver)||!finite(passer.height)||![1,-1].includes(side))return null;
 const origin=release??behindReleasePoint(passer,side),speed=passSpeed(.58);
 if(!finite(speed)||speed<=0)return null;
 let x=receiver.feet.x,z=receiver.feet.z;
 const vx=receiver.runningVelocity?.x??0,vz=receiver.runningVelocity?.z??0;
 let t=clamp(Math.hypot(x-origin.x,z-origin.z)/speed,.15,1.25);
 if(finite(vx)&&finite(vz)){
  const lead=clamp(t,.12,.48),size=Math.hypot(vx,vz)*lead,k=size>maxLead?maxLead/size:1;
  x+=vx*lead*k;z+=vz*lead*k;
 }
 const y=clamp((receiver.height??1.85)*.66,.82,1.55)+(receiver.lift??0);
 const dx=x-origin.x,dz=z-origin.z,distance=Math.hypot(dx,dz);
 if(distance<.12||!finite(y))return null;
 t=clamp(distance/speed,.15,1.25);
 const velocity={x:dx/t,y:(y-origin.y)/t+.5*gravity*t,z:dz/t};
 return {origin,target:{x,y,z},velocity,time:t,side,distance,dir:{x:dx/distance,y:0,z:dz/distance}};
}
