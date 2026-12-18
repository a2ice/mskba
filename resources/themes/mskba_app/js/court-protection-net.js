import {BoxGeometry,BufferGeometry,DoubleSide,Float32BufferAttribute,Group,Matrix4,Mesh,MeshBasicMaterial,Vector3} from "three";
const V=(...xyz)=>new Vector3(...xyz);
export const NET_CELL=.15, NET_ROPE=.0045;
// The 1.80 m backboard and its central wall/ceiling supports get 10 cm
// clearance on either side. The gap stays aligned with the actual board,
// never with the configurable centre of the net.
export const NET_BOARD_GAP=2.0;
const clamp=(v,lo,hi)=>Math.max(lo,Math.min(hi,v));
const number=(v,fallback)=>v===null||v===undefined||v===''||!Number.isFinite(Number(v))?fallback:Number(v);
// A continuous three-part screen: sloped top, gentler middle behind the
// board, and a nearly horizontal canopy over the seated spectators.
export function protectionNetLayout(cfg,ceiling){
 if(!cfg.indoor||ceiling<=2)return [];
 const panels=[],span=cfg.W+1;
 for(const sign of [1,-1]){
  const side='end_'+(sign===1?1:2);
  if(!cfg.protectionNets?.[side])continue;
  const settings=cfg.protectionNetSettings?.[side]??{};
  const width=span*clamp(number(settings.width_percent,75),10,100)/100;
  const center=sign*(clamp(number(settings.position_percent,50),0,100)/100-.5)*(span-width);
  const color=/^#[0-9a-f]{6}$/i.test(settings.color??'')?settings.color:'#50321f';
  const low=clamp(number(settings.bottom_meters,2.5),1.5,ceiling-.5);
  const high=Math.min(ceiling,low+clamp(number(settings.height_meters,ceiling-low),.5,30));
  const vertical=high-low;
  if(vertical<.5-1e-8)continue;
  const wall=sign*(cfg.L/2+.65);
  const boardDistance=.65+Math.min(1.575,cfg.L*.13)-.42;
  const shoulderDepth=Math.max(.35,Math.min(1.70,boardDistance-.10));
  const middleDepth=Math.max(.25,shoulderDepth*.62);
  const wallDepth=.12;
  const topDepth=high>4.35?Math.max(shoulderDepth,Math.min(4.5,cfg.L*.43)):shoulderDepth;
  const kneeY=low+Math.min(.15,vertical*.15);
  const shoulderY=clamp(Math.max(low+vertical*.35,4.25),kneeY+vertical*.15,high-vertical*.15);
  const left=center-width/2,right=center+width/2;
  const hasBoard=!cfg.half||sign===-1;
  const split=hasBoard&&['wall','ceiling'].includes(cfg.mount);
  const gap=NET_BOARD_GAP/2;
  // Intersect the configured net envelope with both sides of the real
  // opening. Shifted nets can occupy only one side, with no phantom panel.
  const ranges=split?[[left,Math.min(right,-gap)],[Math.max(left,gap),right]]:[[left,right]];
  for(const [a,b] of ranges){
   if(b-a<.02)continue;
   const mid=(a+b)/2;
   const points=[V(wall-sign*wallDepth,low,mid),V(wall-sign*middleDepth,kneeY,mid),
    V(wall-sign*shoulderDepth,shoulderY,mid),V(wall-sign*topDepth,high,mid)];
   for(let i=0;i<3;i++)panels.push({side,width:b-a,color,bottom:points[i],top:points[i+1]});
  }
 }
 return panels;
}
// Two halves of a quadratic fillet share the same position and tangent.
// The wider collision envelope stays planar and is shared by all balls.
function roundedRail(panels,i){
 const {bottom:a,top:b}=panels[i],length=a.distanceTo(b);
 const curves=[];
 for(const start of [true,false]){
  if(start?i%3===0:i%3===2)continue;
  const joint=start?a:b,from=start?panels[i-1].bottom:a,to=start?b:panels[i+1].top;
  const r=Math.min(.29,.32*joint.distanceTo(from),.32*joint.distanceTo(to));
  curves.push({start,r,joint,lo:joint.clone().lerp(from,r/joint.distanceTo(from)),hi:joint.clone().lerp(to,r/joint.distanceTo(to))});
 }
 return d=>{
  for(const {start,r,joint,lo,hi} of curves){
   const t=.5+.5*(start?d:d-length)/r;
   if(t>=0&&t<=1)return lo.clone().lerp(joint,t).lerp(joint.clone().lerp(hi,t),t);
  }
  return a.clone().lerp(b,d/length);
 };
}

// Indexed narrow strips. Only the local patch struck by a ball moves.
// No spring solver, timer, texture or per-rope scene objects.
function weave(panels,i,material,active){
 const {bottom,top,width}=panels[i],length=bottom.distanceTo(top),rail=roundedRail(panels,i);
 const points=[],indices=[];
 const across=Math.ceil(width/NET_CELL),rows=Math.ceil(length/NET_CELL);
 function strip(count,pair){
  for(let n=0;n<=count;n++){
   const k=points.length/3;
   pair(n/count);
   if(n)indices.push(k-2,k-1,k,k,k-1,k+1);
  }
 }
 const samples=[0,length];
 for(let d=.54;d<length;d+=.54)samples.push(d);
 for(const d of [.095,.19,.29]){
  if(d>=length*.45)continue;
  if(i%3)samples.push(d);
  if(i%3!==2)samples.push(length-d);
 }
 const path=samples.sort((a,b)=>a-b).map(rail);
 for(let c=0;c<=across;c++){
  const z=bottom.z+width*(c/across-.5);
  strip(path.length-1,t=>{
   const p=path[Math.round(t*(path.length-1))];
   points.push(p.x,p.y,z-NET_ROPE,p.x,p.y,z+NET_ROPE);
  });
 }
 for(let r=i%3?1:0;r<=rows;r++){
  const d=length*r/rows,a=rail(d-NET_ROPE),b=rail(d+NET_ROPE);
  strip(Math.ceil(width/.65),t=>{
   const z=bottom.z+width*(t-.5);
   points.push(a.x,a.y,z,b.x,b.y,z);
  });
 }
 const geo=new BufferGeometry(),position=new Float32BufferAttribute(points,3);
 geo.setAttribute('position',position);geo.setIndex(indices);geo.computeBoundingSphere();geo.boundingSphere.radius+=.13;
 const mesh=new Mesh(geo,material),rest=position.array.slice(),patch=[];
 let age=0;
 const delta=V();
 function update(dt){
  age+=dt;
  const t=Math.min(1,age/540),wave=Math.sin(t*Math.PI*2.35)*(1-t)**2*1.65;
  const xyz=position.array;
  for(let j=0;j<patch.length;j+=2){
   const k=patch[j],s=wave*patch[j+1];
   xyz[k]=rest[k]+delta.x*s;xyz[k+1]=rest[k+1]+delta.y*s;xyz[k+2]=rest[k+2]+delta.z*s;
  }
  position.needsUpdate=true;
  if(t===1){patch.length=0;active.delete(update);}
 }
 function hit(point,normal,speed){
  if(speed<.7)return;
  if(patch.length)update(540);
  for(let k=0;k<rest.length;k+=3){
   const q=((rest[k]-point.x)**2+(rest[k+1]-point.y)**2+(rest[k+2]-point.z)**2)/.81;
   if(q<1)patch.push(k,(1-q)**2);
  }
  if(!patch.length)return;
  age=0;delta.copy(normal).multiplyScalar(-Math.min(.125,.018*speed));active.add(update);
 }
 geo.computeBoundingBox();return {mesh,hit,bounds:geo.boundingBox};
}
export function addProtectionNets(model,cfg,ceiling){
 const panels=protectionNetLayout(cfg,ceiling);
 if(!panels.length)return [];
 const active=new Set(),materials=new Map(),colliderMaterial=new MeshBasicMaterial();
 model.userData.updateProtection=dt=>{
  if(!active.size)return false;
  for(const tick of active)tick(dt);
  return true;
 };
 const pieces=panels.map(({color},i)=>{
  if(!materials.has(color))materials.set(color,new MeshBasicMaterial({color,side:DoubleSide}));
  return weave(panels,i,materials.get(color),active);
 });
 return panels.map(({side,width,bottom,top},i)=>{
  const root=new Group();root.name='court-protection-net-panel';root.userData.protectionNetSide=side;
  const along=top.clone().sub(bottom),length=along.length(),xAxis=V(0,0,1),yAxis=along.normalize(),zAxis=xAxis.clone().cross(yAxis).normalize();
  const collider=new Mesh(new BoxGeometry(width,length,.035),colliderMaterial);
  collider.position.copy(bottom).lerp(top,.5);
  collider.quaternion.setFromRotationMatrix(new Matrix4().makeBasis(xAxis,yAxis,zAxis));
  collider.name='court-protection-net';collider.visible=false;collider.userData.ballCollider=true;
  collider.userData.netImpact=(point,normal,speed)=>{
   const at=model.worldToLocal(point.clone());
   const start=i-i%3;
   for(let j=start;j<start+3;j++)if(pieces[j].bounds.distanceToPoint(at)<.9)pieces[j].hit(at,normal,speed);
  };
  root.add(pieces[i].mesh,collider);model.add(root);return root;
 });
}
