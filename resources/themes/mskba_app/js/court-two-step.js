const clamp=(v,a=0,b=1)=>Math.min(b,Math.max(a,v));
const lerp=(a,b,t)=>a+(b-a)*t;
const smooth=t=>{t=clamp(t);return t*t*(3-2*t);};
export const FIRST_CONTACT=.39, RIGHT_PUSH=.55, SECOND_CONTACT=.84;
// A long low bound onto the right foot, a quick transfer, then vertical drive.
export function boundHeight(time,takeoff){
 const start=time<takeoff*FIRST_CONTACT?0:RIGHT_PUSH*takeoff;
 const end=time<takeoff*FIRST_CONTACT?FIRST_CONTACT*takeoff:SECOND_CONTACT*takeoff;
 return time>start&&time<end?4.905*(time-start)*(end-time):0;
}
export function twoStepState(time,takeoff,apex,landing,plant=1){
 if(![time,takeoff,apex,landing].every(Number.isFinite)||time<0||takeoff<=0||apex<=takeoff||landing<=apex||time>=landing)return null;
 plant=plant===1?1:-1;
 const phase=time<takeoff?'ground':'air',t=phase==='ground'?clamp(time/takeoff):clamp((time-takeoff)/(landing-takeoff));
 return {phase,t,contacts:phase==='air'?2:Number(t>=FIRST_CONTACT)+Number(t>=SECOND_CONTACT),plant,first:-plant,airRise:smooth((time-takeoff)/Math.min(.20,apex-takeoff)),airLand:smooth((time-apex)/(landing-apex))};
}
export function twoStepFoot(state,side,groundTravel=2){
 if(!state||![1,-1].includes(side))return null;
 const {phase,t,plant,first,airRise,airLand}=state;
 // +Z is forward, -X is the player's right. Counter the body's forward
 // motion during each support interval, then drive the free knee up once.
 const travel=Math.max(0,groundTravel);
 const reach=Math.min(.32,.095*travel),trail=reach-(RIGHT_PUSH-FIRST_CONTACT)*travel;
 const plantZ=Math.min(.33,(1-SECOND_CONTACT)*travel*.58);
 const toeOff=plantZ-(1-SECOND_CONTACT)*travel;
 let y=.095,z=0,pitch=0;
 if(phase==='ground'){
  if(side===first){
    if(t<FIRST_CONTACT){
     const u=t/FIRST_CONTACT;
    z=lerp(.06,reach,smooth(u))+.10*Math.sin(Math.PI*u);
     y+=.13*(1-smooth(u))+.075*Math.sin(Math.PI*u);pitch=.24*(1-smooth(u))-.09*Math.sin(Math.PI*u);
      }else if(t<RIGHT_PUSH)z=reach-travel*(t-FIRST_CONTACT);
      else{
    const flight=clamp((t-RIGHT_PUSH)/(SECOND_CONTACT-RIGHT_PUSH));
    const push=smooth((t-SECOND_CONTACT)/(1-SECOND_CONTACT));
    z=lerp(trail,.18,push)-.12*Math.sin(Math.PI*flight);
    y+=.16*smooth(flight*2)+.14*push;pitch=.43*smooth(flight*2);
    }
  }else{
    // The trailing left leg swings through once, then pushes immediately.
    if(t<SECOND_CONTACT){
     const u=t/SECOND_CONTACT;
     z=lerp(-.30,plantZ,smooth((u-.24)/.76))-.10*Math.sin(Math.PI*u);
     y+=.20*Math.sin(Math.PI*u);pitch=.42*(1-smooth(u));
    }else z=plantZ-travel*(t-SECOND_CONTACT);
  }
 }else{
    const free=side===first,startY=free?.395:.095,startZ=free?.18:toeOff;
  y=lerp(lerp(startY,free?.44:.18,airRise),.095,airLand);
  z=lerp(lerp(startZ,free?.32:-.24,airRise),0,airLand);
    pitch=lerp(lerp(free?.43:0,free?.55:.24,airRise),0,airLand);
 }
 return {x:side*.105,y,z,pitch};
}
