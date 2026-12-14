import * as THREE from 'three';
import {benchTravel} from './court-bench.js';

export function mountDoor(group,sign,addBox,metal,{meshMat,bottomMat,topMat,split}){
    const {left,right,height:h}=group.userData.entrance,w=right-left;
    const leaf=new THREE.Group();
    group.add(leaf);leaf.name='court-door';leaf.position.x=left;
    if(meshMat){
        const points=[];
        for(let x=.4;x<w;x+=.4)points.push(x,0,0,x,h,0);
        for(let y=.4;y<h;y+=.4)points.push(0,y,0,w,y,0);
        const geo=new THREE.BufferGeometry();
        geo.setAttribute('position',new THREE.Float32BufferAttribute(points,3));
        leaf.add(new THREE.LineSegments(geo,meshMat));
    }else{
        const y=Math.min(split,h);
        addBox(leaf,w-.02,y,.072,w/2,y/2,0,bottomMat);
        if(h>y)addBox(leaf,w-.02,h-y,.072,w/2,(h+y)/2,0,topMat);
    }
    const trim=meshMat?.05:.018;
    for(const x of [trim/2,w-trim/2])addBox(leaf,trim,h,.082,x,h/2,0,metal);
    for(const y of [trim/2,h-trim/2])addBox(leaf,w,trim,.082,w/2,y,0,metal);
    const latch=w-Math.min(.12,w*.15),level=Math.min(1.02,h*.6);
    addBox(leaf,.055,.16,.11,latch,level,0,metal);
    addBox(leaf,.034,.034,.22,latch,level,0,metal);
    for(const side of [-1,1])addBox(leaf,.16,.032,.035,latch-.06,level,.105*side,metal);

    const bounds=new THREE.Box3(new THREE.Vector3(0,0,-.041),new THREE.Vector3(w,h,.041));
    const collider={kind:'door',bounds,inverse:new THREE.Matrix4(),rotation:new THREE.Matrix3(),worldBounds:new THREE.Box3()};
    let progress=0,open=false;
    function rotate(value){
        leaf.rotation.y=sign*value*Math.PI/2;
        leaf.updateWorldMatrix(true,false);
        collider.inverse.copy(leaf.matrixWorld).invert();
        collider.rotation.setFromMatrix4(leaf.matrixWorld);
        collider.worldBounds.copy(bounds).applyMatrix4(leaf.matrixWorld).expandByScalar(.13);
    }
    rotate(0);
    const local=feet=>feet.clone().applyMatrix4(collider.inverse);
    group.courtDoor={
        collider,get open(){return open;},get clear(){return open&&progress===1;},
        near(feet){return bounds.distanceToPoint(local(feet))<1.65;},
        travel(feet,dir,d){return benchTravel(local(feet),dir.clone().transformDirection(collider.inverse),d,[bounds]);},
        setOpen(value){open=value;},
        advance(dt,players){
            const target=Number(open);
            if(progress===target)return false;
            let remaining=Math.min(.12,dt/1000)/.42;
            while(remaining>0&&progress!==target){
                const step=Math.min(remaining,.03/w,Math.abs(target-progress));
                const next=progress+Math.sign(target-progress)*step;
                rotate(next);
                // Stop against a standing player and resume when the arc clears.
                if(players.some(p=>p.visible&&bounds.distanceToPoint(local(p.feet))<.275)){
                    rotate(progress);return true;
                }
                progress=next;remaining-=step;
            }
            return true;
        }
    };
}
