import * as THREE from 'three';

export const ADJACENT_FENCE_POSITIONS = ['front','left','right','sides','three_sides'];
const finite=(v,fallback,min,max)=>{
    if(v===null||v===undefined||v==='')return fallback;
    const n=Number(v);
    return Number.isFinite(n)?Math.min(max,Math.max(min,n)):fallback;
};
const bool=(v,fallback=false)=>v===undefined||v===null||v===''?fallback:v===true||v===1||v==='1'||v==='true';

// Per-opening visual settings. Existing functional rooms retain their own geometry.
export function adjacentSettings(raw,indoor=true) {
    const s=raw&&typeof raw==='object'?raw:{};
    const mode=['room','outdoor','none'].includes(s.mode)?s.mode:(indoor?'room':'outdoor');
    return {
        mode,
        showOverview:bool(s.showOverview),
        fence:mode==='outdoor'&&bool(s.fence,true),
        fenceOffset:finite(s.fenceOffset,4,2,12),
        fenceHeight:finite(s.fenceHeight,2.5,2,3),
        fencePosition:ADJACENT_FENCE_POSITIONS.includes(s.fencePosition)?s.fencePosition:'front',
    };
}

// Positions are expressed in the opening's wall-local coordinates. "Left" and
// "right" are as viewed from the hall towards the adjoining area; outward=±1.
export function planAdjacentArea(opening,raw,indoor=true) {
    const settings=adjacentSettings(raw,indoor);
    if(settings.mode==='none')return null;
    const sign=opening.outward===-1?-1:1;
    const left=Number(opening.left),right=Number(opening.right);
    if(!Number.isFinite(left)||!Number.isFinite(right)||right<=left)return null;
    const mid=(left+right)/2,doorWidth=right-left;
    const available=finite(opening.adjacentWidth,Math.max(6,doorWidth+1.15),doorWidth,60);
    const width=Math.max(doorWidth+.2,Math.min(Math.max(settings.mode==='outdoor'?6:3,doorWidth+1.15),available));
    const height=Math.max(2.45,finite(opening.height,2.1,.1,10)+.25);
    // A wide pull leaf and the two-step walk-in both fit inside the visual zone.
    const roomDepth=Math.max(3.15,doorWidth+.55);
    if(settings.mode==='room')return {...settings,mid,sign,width,height,depth:roomDepth,fences:[]};
    const sideFence=['left','right','sides','three_sides'].includes(settings.fencePosition);
    const streetWidth=Math.max(width,doorWidth+.7,sideFence&&settings.fence?2*settings.fenceOffset+.45:0);
    const depth=Math.max(5.5,roomDepth,settings.fence?settings.fenceOffset+1:0);
    const f=[];
    if(settings.fence){
        const {fencePosition:position,fenceOffset:offset}=settings;
        if(['front','three_sides'].includes(position))f.push({side:'front',x1:mid-streetWidth/2,x2:mid+streetWidth/2,z1:sign*offset,z2:sign*offset});
        for(const [side,s] of [['left',1],['right',-1]]){
            if(position!==side&&position!=='sides'&&position!=='three_sides')continue;
            const x=mid+sign*s*offset;
            f.push({side,x1:x,x2:x,z1:sign*.12,z2:sign*(position==='three_sides'?offset:depth-.2)});
        }
    }
    return {...settings,mid,sign,width:streetWidth,height,depth,fences:f};
}

export function createAdjacentArea(opening,raw,indoor=true) {
    const plan=planAdjacentArea(opening,raw,indoor);
    if(!plan)return null;
    const {mid,sign,width,height,depth}=plan;
    const group=new THREE.Group();
    group.name='court-adjacent-'+plan.mode;
    // Keep architectural fit unchanged unless the administrator opts in.
    group.userData.room=true;
    group.userData.adjacentOverview=plan.showOverview;
    group.userData.adjacentArea=plan;
    const material=(color)=>new THREE.MeshBasicMaterial({color,toneMapped:false});
    const box=(name,w,h,d,x,y,z,mat,collider=false,wall=false)=>{
        const mesh=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),mat);
        mesh.name=name;mesh.position.set(x,y,z);
        if(collider)mesh.userData.ballCollider=true;
        if(wall)mesh.userData.bodyWall=true;
        // The small static backdrop never adds lights or extra shadow maps.
        mesh.castShadow=false;mesh.receiveShadow=false;
        group.add(mesh);return mesh;
    };
    if(plan.mode==='room'){
        const floor=material(0x9ca4a7),walls=material(0x92999a),back=material(0x848c90),roof=material(0xb5b9b8);
        box('adjacent-room-floor',width,.10,depth,mid,-.05,sign*depth/2,floor,true);
        box('adjacent-room-back',width,height,.10,mid,height/2,sign*(depth-.05),back,true,true);
        for(const side of [-1,1])box('adjacent-room-side',.10,height,depth,mid+side*(width/2-.05),height/2,sign*depth/2,walls,true,true);
        box('adjacent-room-ceiling',width,.08,depth,mid,height+.04,sign*depth/2,roof,true);
        // No shelves, furniture or animated objects.
    }else{
        const ground=material(0x9b9f99),paving=material(0xbac0be),verge=material(0x879777);
        // Shallow bounded exterior, with an open, low-cost sky backdrop and a
        // short paved approach. Ground does not expand the hall play bounds.
        box('adjacent-street-ground',width,.10,depth,mid,-.055,sign*depth/2,ground,true);
        const pathWidth=Math.min(width,Math.max(1.65,opening.right-opening.left+.5));
        box('adjacent-street-walkway',pathWidth,.014,depth,mid,-.003,sign*depth/2,paving);
        const vergeWidth=(width-pathWidth)/2;
        if(vergeWidth>.24)for(const side of [-1,1])box('adjacent-street-verge',vergeWidth-.08,.018,depth,mid+side*(pathWidth/2+vergeWidth/2),-.009,sign*depth/2,verge);
        if(indoor){
            const skyW=Math.min(36,Math.max(width+4,depth*2+2)),skyH=Math.max(6,height,plan.fenceHeight+1.5);
            const skyGeo=new THREE.PlaneGeometry(skyW,skyH);
            const upper=new THREE.Color(0x9bc6e0),horizon=new THREE.Color(0xdbe7ed),color=[];
            const pos=skyGeo.attributes.position;
            for(let i=0;i<pos.count;i++)color.push(...(pos.getY(i)>0?upper:horizon).toArray());
            skyGeo.setAttribute('color',new THREE.Float32BufferAttribute(color,3));
            const sky=new THREE.Mesh(skyGeo,new THREE.MeshBasicMaterial({vertexColors:true,side:THREE.DoubleSide,toneMapped:false}));
            sky.name='adjacent-street-sky';sky.position.set(mid,skyH/2,sign*(depth-.01));group.add(sky);
        }
        if(plan.fences.length){
            const posts=material(0x626e71),meshMaterial=new THREE.LineBasicMaterial({color:0x5d7278,transparent:true,opacity:.8});
            const points=[];
            for(const f of plan.fences){
                const dx=f.x2-f.x1,dz=f.z2-f.z1,length=Math.hypot(dx,dz);
                if(length<.1)continue;
                const H=plan.fenceHeight;
                const sample=t=>[f.x1+dx*t,f.z1+dz*t];
                const panelCount=Math.max(1,Math.ceil(length/2));
                for(let i=0;i<=panelCount;i++){
                    const [x,z]=sample(i/panelCount);
                    box('adjacent-fence-post',.08,H,.08,x,H/2,z,posts);
                }
                // A single line-segment mesh represents all fence wires, even
                // for three sides. Static and render-only, not a game wall.
                const cols=Math.max(1,Math.ceil(length/.25));
                for(let i=0;i<=cols;i++){
                    const [x,z]=sample(i/cols);points.push(x,.07,z,x,H,z);
                }
                const rows=Math.max(1,Math.ceil(H/.25));
                for(let i=0;i<=rows;i++){
                    const y=.07+(H-.07)*i/rows;points.push(f.x1,y,f.z1,f.x2,y,f.z2);
                }
                const top=box('adjacent-fence-top',Math.max(length,.08),.045,.045,(f.x1+f.x2)/2,H-.025,(f.z1+f.z2)/2,posts);
                top.rotation.y=-Math.atan2(dz,dx);
            }
            const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(points,3));
            const wire=new THREE.LineSegments(geo,meshMaterial);wire.name='adjacent-fence-mesh';group.add(wire);
        }
    }
    return group;
}
