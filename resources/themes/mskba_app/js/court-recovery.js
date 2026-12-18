export const FORCED_REST_TARGET=50;
export const FORCED_REST_TRIGGER=10;
// 10 -> 50 in 10 s, matching the old 10 -> 25 at 1.5/s.
export function recoverEnergy(energy,dt,forced=false){
    return recoverAtRate(energy,dt,forced?2.9:.85);
}
// Keep the planted-foot displacement proportional to the actual gait amplitude.
export function gaitAdvance(metres,baseStride,width,gait){
    return Math.max(0,metres)/Math.max(.001,baseStride*width*Math.max(.35,gait));
}
export function gaitTarget(speed){
    return speed>0?Math.max(.35,Math.min(1,speed/1.6)):0;
}
// Squared distance from a finite swept segment to a point; no vector allocations.
export function phoneSegmentHit(from,to,point,radius=.23){
    const dx=to.x-from.x,dy=to.y-from.y,dz=to.z-from.z;
    const px=point.x-from.x,py=point.y-from.y,pz=point.z-from.z;
    const t=Math.max(0,Math.min(1,(px*dx+py*dy+pz*dz)/Math.max(1e-12,dx*dx+dy*dy+dz*dz)));
    return (px-dx*t)**2+(py-dy*t)**2+(pz-dz*t)**2<=radius**2;
}

export function recoverAtRate(energy,dt,rate){
    const k=Math.log(3)/100;
    return Math.min(100,-Math.log(Math.max(1/3,Math.exp(-k*energy)-k*rate*Math.max(0,dt)))/k);
}
