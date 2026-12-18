export const energyFactor=e=>1-(1-Math.max(0,Math.min(100,e))/100)/1.5;
export const pushCost=(force,fall=false)=>2+8*force+(fall?3:0);
export const impactCost=(force,fall=false)=>3+12*force+(fall?7+8*force:0);
