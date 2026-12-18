import {Box3,Vector3} from 'three';
const V=(...xyz)=>new Vector3(...xyz);
export const isLockerType=type=>['locker_men','locker_women','locker_shared'].includes(type);
export const lockerKey=(wall,e)=>wall+':'+e.type+':'+e.left.toFixed(3);
export const lockerLabel=type=>type==='locker_men'?'Мужская раздевалка':type==='locker_women'?'Женская раздевалка':'Общая раздевалка';
// Metadata only: no meshes, timers, simulation, or per-NPC animation state.
export function allocateLockerGuests(rooms,random=Math.random){
    if(!rooms.length)return [];
    const total=3+Math.min(2,Math.floor(random()*3)),hall=1+Math.min(1,Math.floor(random()*2));
    const occupancy=new Map();
    return Array.from({length:total},(_,i)=>{
        let gender=random()<.5?'female':'male',room=null;
        if(i>=hall){
            let candidates=rooms.filter(r=>r.type==='locker_shared'||r.type===(gender==='female'?'locker_women':'locker_men'));
            if(!candidates.length){
                gender=gender==='female'?'male':'female';
                candidates=rooms.filter(r=>r.type==='locker_shared'||r.type===(gender==='female'?'locker_women':'locker_men'));
            }
            room=candidates.slice().sort((a,b)=>(occupancy.get(a.key)||0)-(occupancy.get(b.key)||0))[0]??null;
            if(room)occupancy.set(room.key,(occupancy.get(room.key)||0)+1);
        }
        return {id:8+i,gender,roomKey:room?.key??null};
    });
}
// Hinge direction is independent from the portal's permanent outward normal.
// Closing first is necessary if an in-flight close is reopened from the other side.
export function openAway(state,localZ){
    if(!state||state.absent)return;
    if(state.target)return;
    const sign=Math.abs(localZ)<.025?state.sign:Math.sign(localZ);
    if(state.progress>.002&&(state.swingSign??state.sign)!==sign){state.pendingSwing=sign;return;}
    state.pendingSwing=null;state.swingSign=sign;state.target=true;state.handleTime=0;
}
export function completeDoorSwing(state){
    if(state.progress===0&&state.pendingSwing){
        state.swingSign=state.pendingSwing;state.pendingSwing=null;state.target=true;state.handleTime=0;return true;
    }
    return false;
}
export function describeLocker(room){
    const e=room.userData.lockerRoom,mid=(e.left+e.right)/2;
    const point=(x,depth)=>room.localToWorld(V(x,0,e.outward*depth));
    const vector=(x,z)=>V(x,0,z*e.outward).transformDirection(room.matrixWorld);
    const inside=(p,margin=0)=>{
        const local=room.worldToLocal(p.clone()),depth=local.z*e.outward;
        return Math.abs(local.x-mid)<=e.roomWidth/2-margin&&depth>=margin&&depth<=e.roomDepth-margin;
    };
    const furniture=[],seats=[],spots=[];
    room.traverse(o=>{
        if(!o.isMesh||!o.userData.lockerFurniture)return;
        furniture.push(new Box3().setFromObject(o));
        if(!o.userData.lockerSeat)return;
        const inward=vector(o.position.x<mid?1:-1,0),length=o.geometry.parameters.depth;
        const n=Math.max(1,Math.floor(length/.76));
        for(let i=0;i<n;i++){
            const p=room.localToWorld(V(o.position.x,0,o.position.z+(i-(n-1)/2)*.76));
            seats.push({point:p,inward:inward.clone(),top:o.position.y+o.geometry.parameters.height/2});
        }
    });
    // Candidate standing positions stay in the aisle and outside the fixtures.
    for(let depth=.54;depth<=e.roomDepth-.76;depth+=.72)for(let x=mid-e.roomWidth/2+.39;x<=mid+e.roomWidth/2-.38;x+=.70){
        const p=point(x,depth);
        if(depth<1&&Math.abs(x-mid)<.65)continue;
        // Never spawn a standing guest inside the inward door sweep.
        if(e.hasDoor!==false&&x>=e.left-.30&&Math.hypot(x-e.left,depth)<e.right-e.left+.35)continue;
        if(furniture.some(b=>b.clone().expandByScalar(.26).containsPoint(p.clone().setY(.5))))continue;
        const inward=point(mid,Math.min(e.roomDepth-.7,1.3)).sub(p).normalize();if(!inward.lengthSq())inward.copy(vector(0,-1));
        spots.push({point:p,inward,top:0,wall:true,roomStand:true});
    }
    const result={key:e.key,type:e.type,group:room,inside,furniture,seats,spots,entry:point(mid,.62),center:point(mid,Math.min(1.35,e.roomDepth/2))};
    for(const seat of [...seats,...spots])seat.room=result;
    return result;
}
export function lockerObservable(room,frustum,viewerFeet,immersive){
    if(!immersive)return false;
    const e=room.userData.roomOpening??room.userData.lockerRoom,portal=room.courtPortal;
    const local=viewerFeet&&room.worldToLocal(viewerFeet.clone()),mid=(e.left+e.right)/2;
    if(local&&Math.abs(local.x-mid)<=e.roomWidth/2&&local.z*e.outward>=0&&local.z*e.outward<=e.roomDepth)return true;
    const d=portal?.children.find(o=>o.userData.doorLeaf)?.userData.doorLeaf;
    if(!d||!d.absent&&d.progress<.24)return false;
    const box=new Box3(V(e.left,0,-.12),V(e.right,e.height,.12)).applyMatrix4(room.matrixWorld).expandByScalar(.15);
    return frustum.intersectsBox(box);
}
