import {BoxGeometry,InstancedMesh,Matrix4,Vector3,Mesh} from 'three';
import {mergeGeometries} from 'three/addons/utils/BufferGeometryUtils.js';

// Original static boxes remain authoritative for collision, seats and editor
// inspection. Only the render representation is combined; parent transforms
// and per-face UVs are unchanged.
export function batchCourtBoxes(parents){
    let sourceBoxes=0,batches=0;
    const transform=new Matrix4(),scale=new Matrix4();
    for(const parent of new Set(parents.filter(Boolean))){
        const groups=new Map();
        for(const mesh of parent.children){
            if(!mesh.isMesh||mesh.isInstancedMesh||!mesh.userData.staticBoxCandidate||!mesh.visible||mesh.children.length||mesh.geometry.type!=='BoxGeometry'||mesh.userData.flexBoard||mesh.userData.ballRim||!mesh.material||Array.isArray(mesh.material)||mesh.material.transparent||mesh.material.opacity!==1)continue;
            const {widthSegments,heightSegments,depthSegments}=mesh.geometry.parameters;
            if(widthSegments!==1||heightSegments!==1||depthSegments!==1)continue;
            const key=[mesh.material.uuid,mesh.castShadow,mesh.receiveShadow,mesh.renderOrder,mesh.layers.mask].join(':');
            if(!groups.has(key))groups.set(key,[]);
            groups.get(key).push(mesh);
        }
        for(const sources of groups.values()){
            if(sources.length<2)continue;
            const first=sources[0],batch=new InstancedMesh(new BoxGeometry(1,1,1),first.material,sources.length);
            batch.castShadow=first.castShadow;batch.receiveShadow=first.receiveShadow;
            batch.renderOrder=first.renderOrder;batch.layers.mask=first.layers.mask;batch.userData.staticRenderBatch=true;
            sources.forEach((mesh,i)=>{
                const {width,height,depth}=mesh.geometry.parameters;
                mesh.updateMatrix();transform.copy(mesh.matrix).multiply(scale.makeScale(width,height,depth));batch.setMatrixAt(i,transform);
                mesh.visible=false;mesh.matrixAutoUpdate=false;
            });
            batch.instanceMatrix.needsUpdate=true;batch.computeBoundingBox();batch.computeBoundingSphere();
            batch.matrixAutoUpdate=false;parent.add(batch);
            sourceBoxes+=sources.length;batches++;
        }
    }
    return {sourceBoxes,batches,savedCalls:sourceBoxes-batches};
}

// Rigid, opaque pieces attached to the same animated bone can be merged.
// Never combine mutable facial features, skin joints, finger joints or props.
export function mergeRigidParts(parent,exclude,removed){
    const groups=new Map();
    for(const mesh of parent.children){
        if(!mesh.isMesh||mesh.isInstancedMesh||mesh.children.length||!mesh.visible||exclude.has(mesh)||!mesh.material||Array.isArray(mesh.material)||mesh.material.transparent||mesh.material.opacity!==1)continue;
        const g=mesh.geometry;
        const key=[mesh.material.uuid,!!g.index,mesh.castShadow,mesh.receiveShadow,mesh.renderOrder,mesh.layers.mask,...Object.entries(g.attributes).sort().map(([k,a])=>[k,a.itemSize,a.normalized,a.array.constructor.name].join(':'))].join('|');
        if(!groups.has(key))groups.set(key,[]);
        groups.get(key).push(mesh);
    }
    let saved=0;
    for(const meshes of groups.values()){
        if(meshes.length<2)continue;
        const parts=meshes.map(mesh=>{mesh.updateMatrix();return mesh.geometry.clone().applyMatrix4(mesh.matrix);});
        let geometry;
        try{geometry=mergeGeometries(parts,false);}finally{parts.forEach(p=>p.dispose());}
        if(!geometry)continue;
        const first=meshes[0],merged=new Mesh(geometry,first.material);
        merged.castShadow=first.castShadow;merged.receiveShadow=first.receiveShadow;
        merged.renderOrder=first.renderOrder;merged.layers.mask=first.layers.mask;
        merged.matrixAutoUpdate=false;
        for(const mesh of meshes){parent.remove(mesh);removed.add(mesh.geometry);}
        parent.add(merged);saved+=meshes.length-1;
    }
    return saved;
}
const local=new Vector3();
// Screen-space LOD is independent of the physics body and works for both
// overview and perspective cameras. Small hysteresis avoids boundary flicker.
export function playerDetail(camera,center,diameter,bufferHeight,mode='max',previous='full'){
    if(mode==='max'||!bufferHeight)return 'full';
    local.copy(center).applyMatrix4(camera.matrixWorldInverse);
    const depth=camera.isPerspectiveCamera?Math.max(.05,-local.z):1;
    const pixels=diameter*Math.abs(camera.projectionMatrix.elements[5])*bufferHeight/(2*depth);
    const overview=camera.isOrthographicCamera;
    const threshold=mode==='eco'?(overview?64:56):mode==='high'?23:mode==='medium'?(overview?44:28):(overview?46:34);
    return pixels>threshold*(previous==='low'?1.12:.88)?'full':'low';
}
