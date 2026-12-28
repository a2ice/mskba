import {Box3,Vector3} from 'three';
const V=(...xyz)=>new Vector3(...xyz);
export const roomLightDefault=type=>type!=='storage';
// Render-only cutaway: the real door, opening and sign stay visible.
// A flat dark aperture proxy replaces the external volume in overview;
// neither the proxy nor visibility affects collision.
export function setPortalView(entry,immersive){
    let changed=false;
    const showBackdrop=!!entry.backdrop&&(!!immersive||!!entry.showOverview);
    const sky=entry.backdrop?.getObjectByName?.('adjacent-street-sky');
    for(const [object,visible] of [[entry.portal,true],[entry.cover,!showBackdrop&&(!immersive||!!entry.keepCover)],[entry.backdrop,showBackdrop],[sky,!!immersive]]){
        if(object&&object.visible!==visible){object.visible=visible;changed=true;}
    }
    return changed;
}
export function roomContains(room,feet){
    const e=room.userData.roomOpening??room.userData.lockerRoom;
    if(!e||!feet)return false;
    const p=room.worldToLocal(feet.clone()),mid=(e.left+e.right)/2;
    return p.z*e.outward>=.02&&p.z*e.outward<=e.roomDepth&&Math.abs(p.x-mid)<=e.roomWidth/2;
}
export function createRoomLighting(room,opening,lamp,plate,lever){
    // Materials belong to this room only. No extra light sources or new
    // shadow maps, and no per-frame material updates. Batches share materials.
    const originals=new Map();
    room.traverse(o=>{
        if(!o.isMesh||o===lamp||o===plate||o===lever)return;
        for(const m of Array.isArray(o.material)?o.material:[o.material])
            if(m?.color&&!originals.has(m))originals.set(m,m.color.clone());
    });
    let enabled=null;
    const state={
        room,plate,lever,
        get enabled(){return enabled;},
        set(value){
            value=!!value;if(enabled===value)return false;enabled=value;
            for(const [m,color] of originals)m.color.copy(color).multiplyScalar(value?1:.018);
            lamp.material.color.setHex(value?0xfff8e6:0x151719);
            plate.material.color.setHex(value?0xbfc4c6:0x363c40);
            lever.material.color.setHex(value?0xefe9d9:0x929f87);
            lever.rotation.x=value?.20:-.20;
            return true;
        },
        toggle(){return state.set(!enabled);}
    };
    state.set(roomLightDefault(opening.type));return state;
}
export function nearRoomLight(state,feet){
    if(!state||!roomContains(state.room,feet))return false;
    const at=state.plate.getWorldPosition(V());
    return Math.hypot(feet.x-at.x,feet.z-at.z)<=1.65;
}
export function aimRoomLight(state,feet,ray){
    if(!ray||!nearRoomLight(state,feet))return false;
    const box=new Box3().setFromObject(state.plate).expandByScalar(.065);
    const hit=ray.intersectBox(box,V());
    if(!hit)return false;
    return hit.distanceTo(ray.origin)<=4.8;
}
