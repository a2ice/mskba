import {CylinderGeometry,Mesh,Color} from 'three';
const TYPES=['bench','chair','roll'];
export function seatTypeFor(config,side){
    const type=config.benchSides?.[side]?.type;
    return TYPES.includes(type)?type:TYPES.includes(config.seatType)?config.seatType:'bench';
}
// Spacing is clear edge-to-edge distance, not centre distance.
export function chairLayout(setting={},available=Infinity){
    const count=Math.max(1,Math.min(5,Math.round(Number(setting.chair_count)||3)));
    const width=.44,requested=Math.max(.10,Math.min(1,Number(setting.chair_spacing)||.20));
    const fits=Math.max(1,Math.min(count,Math.floor((available+.10)/(width+.10)+1e-8)));
    const gap=fits>1?Math.max(.10,Math.min(requested,(available-fits*width)/(fits-1))):requested;
    return Array.from({length:fits},(_,i)=>(i-(fits-1)/2)*(width+gap));
}
// Roll is 125% of a short-side bench, within its allotted span.
export function rollLength(width,available){return Math.max(.4,Math.min(width*.35*1.25,available));}
export function seatColorFor(config,type){
    return type==='roll'?(config.rollColor||'#66757c'):(config.seatColor||(type==='chair'?'#171717':'#9f7753'));
}
export function createMatRoll(length,short,material){
    const radius=.26;
    // One static mesh. Two dark strap bands are vertex colors, not draw calls.
    const geometry=new CylinderGeometry(radius,radius,length,20,20);
    const positions=geometry.attributes.position;
    const colors=new Float32Array(positions.count*3),shade=new Color();
    for(let i=0;i<positions.count;i++){
        const f=positions.getY(i)/length;
        shade.setScalar(Math.abs(Math.abs(f)-.30)<.052?.48:1);
        colors.set([shade.r,shade.g,shade.b],i*3);
    }
    geometry.setAttribute('color',new positions.constructor(colors,3));
    const mesh=new Mesh(geometry,material);
    if(short)mesh.rotation.x=Math.PI/2;else mesh.rotation.z=Math.PI/2;
    mesh.name='bench-seat';mesh.castShadow=mesh.receiveShadow=true;
    mesh.userData={orientation:short?'short':'long',seatType:'roll',seatLength:length,seatTop:2*radius,ballCollider:true,ballCylinder:{radius,half:length/2}};
    return mesh;
}
// Closest point / outward normal against the finite cylinder along local Y.
// Return signed distance; this also resolves a ball starting inside the roll.
export function cylinderDistance(point,radius,half,normal,closest){
    const radial=Math.hypot(point.x,point.z),r=radial>1e-10?radius/radial:0;
    closest.set(radial>radius?point.x*r:point.x,Math.max(-half,Math.min(half,point.y)),radial>radius?point.z*r:point.z);
    normal.copy(point).sub(closest);
    const distance=normal.length();
    if(distance>1e-10){normal.divideScalar(distance);return distance;}
    const side=radius-radial,cap=half-Math.abs(point.y);
    if(side<cap){normal.set(radial>1e-10?point.x/radial:1,0,radial>1e-10?point.z/radial:0);return -side;}
    normal.set(0,point.y<0?-1:1,0);return -cap;
}
