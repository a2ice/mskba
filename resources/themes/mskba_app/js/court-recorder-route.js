import {Vector3} from 'three';
const V=(x=0,z=0)=>new Vector3(x,0,z);
const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
const mod=(v,n)=>(v%n+n)%n;
export function recorderRing(cfg,radius=.315,lane=null){
 const limit=cfg.indoor||cfg.fence?Math.max(.045,.65-(cfg.indoor?.09:.035)-radius-.035):.55;
 const offset=lane===null?(cfg.indoor||cfg.fence?Math.min(.28,limit):.36):clamp(lane,.045,limit);
 const x=cfg.L/2+offset,z=cfg.W/2+offset;
 const corners=[V(-x,-z),V(x,-z),V(x,z),V(-x,z)];
 const lengths=[2*x,2*z,2*x,2*z],starts=[0,2*x,2*x+2*z,4*x+2*z],total=4*(x+z);
 function at(s){
  s=mod(s,total);
  const i=starts.findLastIndex(v=>v<=s);
  return corners[i].clone().lerp(corners[(i+1)%4],(s-starts[i])/lengths[i]);
 }
 function entry(p){
  const choices=[V(clamp(p.x,-x,x),-z),V(x,clamp(p.z,-z,z)),V(clamp(p.x,-x,x),z),V(-x,clamp(p.z,-z,z))].map((point,i)=>({
   point,s:mod(starts[i]+corners[i].distanceTo(point),total),side:i,distance:Math.hypot(point.x-p.x,point.z-p.z)
  }));
  // A point already outside the playing lines may only enter the ring
  // from its own side. Never cross the court to reach another side.
  const outside=[p.z<=-cfg.W/2,p.x>=cfg.L/2,p.z>=cfg.W/2,p.x<=-cfg.L/2];
  return choices.filter(c=>!outside.some(Boolean)||outside[c.side]).sort((a,b)=>a.distance-b.distance);
 }
 function arc(from,to,direction){
  const distance=mod((to-from)*direction,total),out=[];
  for(const s of starts){const d=mod((s-from)*direction,total);if(d>1e-6&&d<distance-1e-6)out.push({d,point:at(s)});}
  out.sort((a,b)=>a.d-b.d);
  return [...out.map(p=>p.point),at(to)];
 }
 return {at,entry,arc,total,offset};
}
export function outsideCourt(point,cfg){return Math.abs(point.x)>=cfg.L/2||Math.abs(point.z)>=cfg.W/2;}
export function courtSafeSegment(from,to,cfg){
 if(!outsideCourt(from,cfg))return true; // initial escape from an interior resting spot
 const hx=cfg.L/2,hz=cfg.W/2;
 // Clip against the open interior; an outside segment may touch, but not enter it.
 let enter=0,exit=1;
 for(const [a,b,h] of [[from.x,to.x,hx],[from.z,to.z,hz]]){
  const d=b-a;
  if(Math.abs(d)<1e-9){if(Math.abs(a)>=h-1e-8)return true;continue;}
  const t1=(-h-a)/d,t2=(h-a)/d;
  enter=Math.max(enter,Math.min(t1,t2));exit=Math.min(exit,Math.max(t1,t2));
 }
 return exit<=enter+1e-8;
}
export function recorderBodyTravel(from,dir,distance,radius,obstacles){
 for(const p of obstacles){
  if(p.visible===false||p.hasActor===false)continue;
  const dx=p.feet.x-from.x,dz=p.feet.z-from.z;
  const spacing=clamp(radius+(p.collisionRadius??.315),.53,.84);
  const dot=dx*dir.x+dz*dir.z,sq=spacing**2-dx**2-dz**2+dot**2;
  if(dot<=0||sq<0)continue;
  distance=Math.min(distance,Math.max(0,dot-Math.sqrt(sq)));
 }
 return distance;
}

// Bound route planning to a small set of lanes, both directions, and nearby targets.
// The callback checks whole segments, not merely the next movement step.
export function planRecorderRoute(cfg,radius,from,focus,clearSegment,clearView,blocked=[],preferred=1){
 const lanes=[recorderRing(cfg,radius),recorderRing(cfg,radius,.06),recorderRing(cfg,radius,.18),recorderRing(cfg,radius,.50)];
 let best=null,score=Infinity;
 for(const ring of lanes){
  for(const entry of ring.entry(from)){
   if(!clearSegment(from,entry.point))continue;
   for(const direction of [preferred,-preferred]){
    for(const distance of [2.4,4.8,7.2,9.6]){
     const route=[entry.point,...ring.arc(entry.s,entry.s+direction*distance,direction)];
     const target=route.at(-1);
     if(blocked.some(p=>p.distanceToSquared(target)<.64)||!clearView(target,focus))continue;
     let prev=from,length=0,ok=true;
     for(const point of route){if(!clearSegment(prev,point)){ok=false;break;}length+=prev.distanceTo(point);prev=point;}
     if(!ok)continue;
     const cost=length*.22+Math.abs(target.distanceTo(focus)-5)+(direction===preferred?0:.15);
     if(cost<score){score=cost;best=route;}
    }
   }
  }
 }
 return best??[];
}
