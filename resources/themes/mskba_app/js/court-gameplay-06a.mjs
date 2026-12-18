const clamp=(v,lo,hi)=>Math.max(lo,Math.min(hi,v));
const finite=Number.isFinite;
const xz=v=>v&&finite(v.x)&&finite(v.z);
const distance=(a,b)=>Math.hypot(a.x-b.x,a.z-b.z);
const norm=v=>{const n=Math.hypot(v.x,v.z);return n>1e-8?{x:v.x/n,z:v.z/n}:null;};
const direction=(a,b)=>norm({x:b.x-a.x,z:b.z-a.z});
const dot=(a,b)=>a.x*b.x+a.z*b.z;
export function relativeNormalSpeed(ballVelocity,bodyVelocity,normal){
    const xyz=['x','y','z'];
    if(!ballVelocity||!normal||xyz.some(k=>!finite(ballVelocity[k])||!finite(normal[k])||bodyVelocity&&!finite(bodyVelocity[k])))return 0;
    const n=Math.hypot(normal.x,normal.y,normal.z);
    return n<1e-8?0:Math.max(0,-xyz.reduce((s,k)=>s+(ballVelocity[k]-(bodyVelocity?.[k]??0))*normal[k],0)/n);
}
export const FINISH_RUN=Object.freeze({requestRange:6,minSpeed:2.35,alignment:.72,continuousSeconds:.22,continuousMetres:.55,gatherMaxRange:5.8,gatherMinRange:2.85,maxArmSeconds:1.8});
export function createFinishRun(){
    const c=FINISH_RUN;let last=null,runTime=0,runDistance=0,armed=null;
    const reset=()=>{last=null;runTime=runDistance=0;armed=null;};
    const aligned=rim=>!!(last?.course&&xz(rim?.center)&&direction(last.feet,rim.center)&&dot(last.course,direction(last.feet,rim.center))>=c.alignment);
    function tick(sample,dt){
        if(!sample?.dribbling||sample.held||sample.blocked||sample.jumping||sample.busy||!xz(sample.feet)||!finite(dt)||dt<=0||dt>.1){reset();return {phase:'idle'};}
        const old=last,feet={x:sample.feet.x,z:sample.feet.z};
        if(!old){last={feet,course:null};return {phase:'dribble'};}
        const d=distance(old.feet,feet),speed=d/dt,course=direction(old.feet,feet);
        last={feet,course};
        if(!course||speed<c.minSpeed||speed>12||old.course&&dot(course,old.course)<c.alignment){runTime=runDistance=0;armed=null;return {phase:'dribble'};}
        runTime+=dt;runDistance+=d;
        if(!armed)return {phase:'dribble',speed};
        armed.age+=dt;
        const range=distance(feet,armed.rim.center);
        if(armed.age>c.maxArmSeconds||!aligned(armed.rim)||range>c.requestRange+.15||range<c.gatherMinRange||range>armed.lastRange+.04){armed=null;return {phase:'dribble',speed};}
        armed.lastRange=range;
        const gatherAt=clamp(speed*.70+1.25,3.2,c.gatherMaxRange);
        if(range<=gatherAt){const out={phase:'gather',rim:armed.rim,preferDunk:armed.preferDunk,course,speed,range};reset();return out;}
        return {phase:'approach',rim:armed.rim,speed,range};
    }
    return {tick,reset,arm(rim,{preferDunk=false}={}){
        if(armed)return armed.rim===rim;
        if(!last||runTime+1e-9<c.continuousSeconds||runDistance+1e-9<c.continuousMetres||!aligned(rim))return false;
        const range=distance(last.feet,rim.center);
        if(range<3||range>c.requestRange)return false;
        armed={rim,preferDunk,age:0,lastRange:range};return true;
    },get state(){return {armed:!!armed,rim:armed?.rim??null,runTime,runDistance};}};
}
export function chooseTrainingRim(feet,rings,{previous=null,maxRange=18}={}){
    const candidates=rings.filter(r=>r&&xz(r.center)&&r.enabled!==false&&distance(feet,r.center)<=maxRange);
    if(candidates.includes(previous))return previous;
    return candidates.reduce((best,r)=>!best||distance(feet,r.center)<distance(feet,best.center)?r:best,null);
}
export function actorHitDistance(x,y,rect){
    if(!rect||![x,y,rect.left,rect.top,rect.width,rect.height].every(finite)||rect.width<=0||rect.height<=0)return Infinity;
    const dx=x-(rect.left+rect.width/2),dy=y-(rect.top+rect.height/2);
    return (dx/(rect.width/2))**2+(dy/(rect.height/2))**2>1?Infinity:Math.hypot(dx,dy);
}
export function createActorTap(start,{maxTravel=8,maxMs=350}={}){
    let cancelled=false;
    const move=e=>{if(e.pointerId!==start.pointerId)return false;if(Math.hypot(e.clientX-start.clientX,e.clientY-start.clientY)>maxTravel)cancelled=true;return !cancelled;};
    return {move,cancel(){cancelled=true;},finish(e){return !cancelled&&move(e)&&e.time>=start.time&&e.time-start.time<=maxMs;}};
}
export function warmupJumpMetres(maxJumpCm=85,random=Math.random){
    const max=finite(maxJumpCm)?clamp(maxJumpCm/100,.30,2):.85;
    return .30+(Math.min(.60,max)-.30)*clamp(random(),0,1);
}
// Both contact steps fit the actual incoming speed. The air phase covers
// the remaining distance continuously; no synthetic extra ground translation.
export function finishStride(total,speed){
    const ground=Math.min(total,clamp(total*.74,1.5,3.45));
    return {groundFraction:total>0?ground/total:1,takeoff:clamp(ground/Math.max(2.35,speed),.52,.78)};
}
