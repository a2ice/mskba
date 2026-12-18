// Local game rules; the same calculation can later be shared with a session authority.
// Preserve the chest-pass range; strong passes use a one-handed throw.
export const passSpeed=strength=>5.5+10*strength+Math.max(0,strength-.70)*22;
export const longPassStrength=range=>Math.min(1,Math.max(.74,.72+Math.max(0,range-9)*.016));
// A strong pass is a finite-speed ballistic throw, never a homing ball.
// Favor the flat branch of the projectile solution. Insufficient force
// produces a shorter pass, rather than a vertical lob or a teleport.
export function longPassLaunch(distance,rise,strength,gravity=9.81){
    const speed=passSpeed(Math.max(.70,Math.min(1,strength))),v2=speed*speed;
    const d=Math.max(.12,distance);
    const discriminant=v2*v2-gravity*(gravity*d*d+2*rise*v2);
    const angle=Math.max(-.55,Math.min(.54,Math.atan2(v2-Math.sqrt(Math.max(0,discriminant)),gravity*d)));
    return {horizontal:speed*Math.cos(angle),vertical:speed*Math.sin(angle),angle};
}

// Low trajectory through the aim point. If it is out of range, use the
// shallowest launch reaching the maximum height at that distance.
export function passElevation(distance,rise,strength,gravity=9.81){
    const v2=passSpeed(strength)**2;
    const discriminant=v2*v2-gravity*(gravity*distance*distance+2*rise*v2);
    return Math.atan2(v2-Math.sqrt(Math.max(0,discriminant)),gravity*distance);
}

// During live play the free-throw stripe is just paint. Use the same
// boundary for scoring, accuracy, animation and progress on misses.
function beyondArc(origin,ringX,z,{inside,threePointRadius,sideHoop,ringZ}){
    if(sideHoop)return Math.hypot(origin.x-ringX,origin.z-(ringZ??z))>threePointRadius+.0275;
    const forward=(origin.x-ringX)*inside;
    const distance=Math.hypot(Math.max(0,forward),origin.z-z);
    return distance>threePointRadius+.0275;
}
export function pointsForShot(origin,ringX,scoring){
    return beyondArc(origin,ringX,0,scoring)?3:2;
}
export function shotProfile(origin,ring,scoring,length,skills,quality=null) {
    const radius=scoring.threePointRadius;
    let key,zone=null,maximum;
    if(beyondArc(origin,ring.x,ring.z,scoring)){
        key='three';
        // Four longitudinal bands, mirrored for each basket. Corner threes
        // beside the basket belong to the nearest band, not the opposite half.
        const x=scoring.sideHoop?Math.hypot(origin.x-ring.x,origin.z-ring.z)-length/3:origin.x*scoring.inside,boundary=scoring.zoneBoundary??length/6;
        zone=x<-boundary?1:x<0?2:x<boundary?3:4;
        maximum=[.95,.90,.80,.70][zone-1];
    }else{
        key='mid';maximum=.95-.05*Math.min(1,Math.hypot(origin.x-ring.x,origin.z-ring.z)/Math.max(.01,radius));
    }
    const skill=skills?.[key];
    const base=skill==null?null:maximum*Math.max(0,Math.min(10,Number(skill)))/10;
    return {key,zone,maximum,probability:quality==null?base:(base??maximum)*quality};
}
// For a miss that did not touch the target, classify the basket toward
// which the player actually aimed. Do not silently drop inaccurate throws.
export function attemptProfile(origin,velocity,rings,length,stance=origin){
    const intended=intendedTarget(origin,velocity,rings);
    let entry=intended?.entry;
    if(!entry){
        let best=-Infinity;
        const speed=Math.hypot(velocity.x,velocity.z);
        for(const candidate of rings){
            const x=candidate.center.x-origin.x,z=candidate.center.z-origin.z;
            const distance=Math.hypot(x,z);
            const alignment=speed>1e-8&&distance>1e-8?(x*velocity.x+z*velocity.z)/(speed*distance):0;
            const rank=alignment-distance*.000001;
            if(rank>best){best=rank;entry=candidate;}
        }
    }
    return entry?shotProfile(stance,entry.center,entry.scoring,length,null):null;
}
export function dribbleSpeed(vectorLength,maxVectorLength,skill){
    const ratio=Math.max(0,Math.min(1,vectorLength/Math.max(1,maxVectorLength)));
    return 2.28*(1+ratio*(Number(skill)>5?3:1));
}

// Only a trajectory directed into the ring or the painted backboard target
// qualifies. A completely mis-aimed shot keeps its original velocity.
export function intendedTarget(origin,velocity,rings,gravity=9.81){
    let best=null;
    for(const entry of rings){
        const {center,scoring}=entry;
        const dy=center.y-origin.y,disc=velocity.y**2-2*gravity*dy;
        const hit=(time,kind)=>{if(time>0&&(!best||time<best.time))best={entry,time,kind};};
        if(disc>=0){
            const t=(velocity.y+Math.sqrt(disc))/gravity;
            if(t>0&&Math.hypot(origin.x+velocity.x*t-center.x,origin.z+velocity.z*t-center.z)<=.23)hit(t,'rim');
        }
        // A ball that grazes the torus is aimed at the rim too. Check the
        // swept ball volume, not just its centre at the descending plane.
        const rimRadius=.23, contactRadius=.12+.025;
        const horizontalSpeed2=velocity.x**2+velocity.z**2;
        if(horizontalSpeed2>1e-8){
            const ox=origin.x-center.x,oz=origin.z-center.z;
            const nearest=-(ox*velocity.x+oz*velocity.z)/horizontalSpeed2;
            const closest2=(ox+velocity.x*nearest)**2+(oz+velocity.z*nearest)**2;
            const reach=rimRadius+contactRadius;
            if(closest2<=reach**2){
                const window=Math.sqrt(Math.max(0,reach**2-closest2)/horizontalSpeed2);
                const from=Math.max(0,nearest-window),to=nearest+window;
                if(to>from){
                    const count=Math.max(1,Math.ceil((to-from)*480));
                    for(let i=0;i<=count;i++){
                        const t=from+(to-from)*i/count;
                        const radial=Math.hypot(ox+velocity.x*t,oz+velocity.z*t);
                        const y=origin.y+velocity.y*t-gravity*t*t/2-center.y;
                        if(Math.hypot(radial-rimRadius,y)<=contactRadius){hit(t,'rim');break;}
                    }
                }
            }
        }
        // Actual target is 59 x 45 cm, facing the playing area.
        if(!scoring.sideHoop&&velocity.x*scoring.inside<0){
            const boardX=center.x-scoring.inside*.376;
            const t=(boardX-origin.x)/velocity.x;
            const y=origin.y+velocity.y*t-gravity*t*t/2;
            if(t>0&&y>=3.075&&y<=3.525&&Math.abs(origin.z+velocity.z*t-center.z)<=.295)hit(t,'board');
        }
    }
    return best;
}

// Distance behind the rim along the normal of a main or side backboard.
export function behindRim(point,{center,scoring}){
    const axis=scoring.sideHoop?'z':'x';
    return (center[axis]-point[axis])*scoring.inside;
}
export function overBoardFlight(origin,ring,stance,length,skills,quality,gravity=9.81,random=Math.random){
    const {center,scoring}=ring,depth=behindRim(origin,ring);
    if(depth<=.59)return null;
    const profile=shotProfile(stance,center,scoring,length,skills,quality);
    const probability=(profile.probability??.45)*.55,roll=random(),success=roll<probability;
    const delta=center.clone().sub(origin);
    if(!success)delta[scoring.sideHoop?'x':'z']+=random()<.5?-.52:.52;
    // Board centre is 42 cm behind the rim. Cover its 5 cm frame and 12 cm
    // ball radius at both faces. The parabola is concave between these points.
    let time=1.55;
    for(const edge of [.59,.25]){
        const u=1-edge/depth;
        const rise=4.13+.12+.06-origin.y-delta.y*u;
        time=Math.max(time,Math.sqrt(2*Math.max(0,rise)/(gravity*u*(1-u))));
    }
    const velocity=delta.divideScalar(time);velocity.y+=gravity*time/2;
    return {velocity,shot:{...profile,qualified:true,probability,roll,success,target:'over-board'}};
}

export function assistedVelocity(origin,velocity,rings,length,skills,random=Math.random,gravity=9.81,report=()=>{},stance=origin,quality=null){
    const target=intendedTarget(origin,velocity,rings,gravity);
    if(!target){report({qualified:false,reason:'off_target'});return velocity;}
    const {center,scoring}=target.entry;
    const profile=shotProfile(stance,center,scoring,length,skills,quality);
    const {probability}=profile;
    if(probability===null){report({qualified:true,...profile,reason:'no_skill'});return velocity;}
    const roll=random(),success=roll<probability;
    if(target.kind==='board'){
        // Plan the incoming arc to the actual ball/board contact plane.
        // The rebound itself is applied only by the physical board collider.
        const x=center.x-scoring.inside*(.38-.12);
        const y=3.50;
        const z=center.z+Math.max(-.12,Math.min(.12,origin.z+velocity.z*target.time-center.z));
        const time=Math.max(target.time,Math.sqrt(2*Math.max(0,y-origin.y)/gravity)+.14);
        const bank={x:center.x,y:center.y,z:center.z,inside:scoring.inside,success,missSide:success?0:(random()<.5?-1:1)};
        report({qualified:true,...profile,target:target.kind,roll,success,bank});
        return velocity.clone().set((x-origin.x)/time,(y-origin.y+.5*gravity*time*time)/time,(z-origin.z)/time);
    }
    report({qualified:true,...profile,target:target.kind,roll,success});
    // Keep a physical trajectory: successful attempts get a clean descending
    // arc; misses are displaced sideways beyond the rim. Collisions still apply.
    let x=center.x-origin.x,z=center.z-origin.z;
    const distance=Math.hypot(x,z);
    if(distance<.05)return velocity;
    if(!success){
        const offset=(random()<.5?-1:1)*.52;
        x-=z/distance*offset;z+= (center.x-origin.x)/distance*offset;
    }
    const d=Math.hypot(x,z),h=center.y-origin.y;
    const tangent=Math.max(Math.sqrt(3),1.25+2*h/d);
    const time=Math.sqrt(2*(d*tangent-h)/gravity);
    if(!Number.isFinite(time)||time<=0)return velocity;
    return velocity.clone().set(x/time,d*tangent/time,z/time);
}
