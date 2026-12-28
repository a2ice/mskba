// Local portal coordinates: +outward is outside. A positive THREE Y rotation
// puts a left-hinged leaf in -Z; swingSign === outward therefore pushes into hall.
const clamped=(v,l,h)=>Math.max(l,Math.min(h,v));
export function arrivalEntryPlan(opening,leaf,physicalWidth=1){
    const outward=opening.outward===-1?-1:1;
    const width=Math.max(.5,opening.right-opening.left);
    const fixed=Number(leaf?.fixedSwingSign);
    const configured=opening.doorSwing??opening.swingDirection;
    const swingSign=configured==='inward'?outward:configured==='outward'?-outward:
        (Math.abs(fixed)===1?fixed:Math.abs(leaf?.swingSign)===1?leaf.swingSign:outward);
    const hasDoor=!!leaf&&!leaf.absent;
    const pull=hasDoor&&swingSign!==outward;
    const stride=1.34*clamped(Number(physicalWidth)||1,.7,1.35);
    const thresholdDepth=.55;
    const midpoint=(opening.left+opening.right)/2;
    // Pulling a leaf requires the player to stand outside its swept arc. Use
    // the latch side for wide leaves; the inside destination is still midway.
    const stageX=pull?opening.left+Math.max(width/2,width-.34):midpoint;
    const arcDepth=pull?Math.sqrt(Math.max(0,(width+.34)**2-(stageX-opening.left)**2))+.04:0;
    const startDepth=Math.max(thresholdDepth+stride,arcDepth);
    return {outward,hasDoor,pull,swingSign,stageX,startDepth,thresholdDepth,
        firstPhase:pull?'entry-open':'entry-approach'};
}

export function arrivalDoorReady(leaf){
    return !leaf||leaf.absent||leaf.open&&leaf.progress>=.995&&leaf.target;
}

// Open toward the configured side through the same existing door controller.
// Passing the desired local side preserves the controller's pending-swing
// logic and lets doorBlocked() enforce the actual swept collision.
export function requestArrivalDoor(leaf,plan,openAway){
    if(!leaf||leaf.absent||leaf.target)return false;
    openAway(leaf,plan.swingSign);
    return true;
}
