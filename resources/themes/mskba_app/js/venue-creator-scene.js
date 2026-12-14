import * as THREE from 'three';
import {mountDoor} from './court-door.js';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';
import { materials } from './court-materials.js';
import { createCourtBalls } from './court-ball-game.js';

// Geometry adapted from preview/1245-venue-court-scene (7486f0bb).
export function mountCourtScene(root, readConfig, isPinned, {compact=false,play=false,players=[],courtId=null}={}) {
 const stage = root.querySelector('[data-stage]');
 const status = root.querySelector('[data-scene-status]');
 const fallback = root.querySelector('[data-fallback]');
 const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
 let renderer;
 try { renderer = new THREE.WebGLRenderer({antialias:true, alpha:true, powerPreference:play?'high-performance':'low-power'}); } catch { status.textContent='3D недоступно на этом устройстве'; }
 if (renderer) {
 renderer.setPixelRatio(1); // fit() sizes the drawing buffer in physical pixels.
 renderer.shadowMap.enabled=true; renderer.shadowMap.type=THREE.PCFSoftShadowMap;
 if(play)renderer.shadowMap.autoUpdate=false;
 renderer.outputColorSpace=THREE.SRGBColorSpace;
 renderer.toneMapping=THREE.ACESFilmicToneMapping; renderer.toneMappingExposure=1.25;
 renderer.domElement.tabIndex=0;
 renderer.domElement.setAttribute('aria-label','Интерактивная модель площадки. Стрелки поворачивают модель.');
 renderer.domElement.style.touchAction='pan-y';
 stage.prepend(renderer.domElement);
 const scene = new THREE.Scene();
 const camera=new THREE.OrthographicCamera(-24,24,14,-14,0.1,200);
 camera.position.set(...(compact?[13,9,40]:[33,25,30])); camera.lookAt(0,0,0);
 const orbit=new OrbitControls(camera,renderer.domElement);
 orbit.target.set(0,1.3,0);
 orbit.enablePan=false; orbit.enableZoom=false; orbit.enableDamping=!reduce; orbit.dampingFactor=.085;
 orbit.update();
 const startPolar=orbit.getPolarAngle();
 let viewPolar=startPolar;
 orbit.minPolarAngle=startPolar; orbit.maxPolarAngle=startPolar;
 orbit.saveState();
 let interacting=false, hovering=false, focused=false, lastTime=0, touchResume=0;
 orbit.addEventListener('start',()=>{interacting=true;request();});
 orbit.addEventListener('end',()=>{interacting=false;request();});
 const hemi=new THREE.HemisphereLight(0xf4f8ff,0x82919a,2.1); scene.add(hemi);
 const sun=new THREE.DirectionalLight(0xfff5e5,3.2);
 sun.position.set(-15,28,12); sun.castShadow=true;
 Object.assign(sun.shadow.camera,{left:-30,right:30,top:30,bottom:-30,near:1,far:90});
 sun.shadow.mapSize.set(1024,1024); sun.shadow.normalBias=.035; scene.add(sun);
 const fill=new THREE.DirectionalLight(0xbad7ff,.9); fill.position.set(12,9,-14); scene.add(fill);
 const platform=new THREE.Group(); scene.add(platform);
 let ballGame=null;
 let hoopNets=[];
 // The mounting plate is the hinge of a breakaway rim. The top
 // of the net follows the rim; the loose ends deform independently.
 const impactHoop=(index,strength,kind,velocity)=>{
  const hoop=hoopNets[index];if(!hoop||reduce)return;
  if(kind==='dunk'){
   hoop.load=.16;hoop.v=Math.min(hoop.v,-1.7);
  }else{
   hoop.v=Math.max(-1.6,hoop.v-Math.min(.85,.055*strength));
  }
  hoop.active=true;request();
 };
 const swayNet=(index,velocity,earned,kind)=>{
  const hoop=hoopNets[index];if(!hoop||reduce)return;
  hoop.age=0;hoop.fall=Math.abs(velocity.y);hoop.dx=THREE.MathUtils.clamp(velocity.x*.034,-.22,.22);hoop.dz=THREE.MathUtils.clamp(velocity.z*.034,-.22,.22);
  hoop.power=THREE.MathUtils.clamp(Math.abs(velocity.y)/6,.7,1.45);
  if(kind==='dunk')impactHoop(index,9,'dunk',velocity);
  else impactHoop(index,Math.abs(velocity.y)*.28,'rim',velocity);
  request();
 };
 const updateNets=dt=>{
  let active=false;
  for(const hoop of hoopNets){
   if(!hoop)continue;
   if(hoop.active){
    let remaining=Math.min(.15,dt/1000);
    while(remaining>1e-7){
     const step=Math.min(1/240,remaining);remaining-=step;
     hoop.load=Math.max(0,hoop.load-step);
     const target=hoop.load>0?-.22:0;
     hoop.v+=((target-hoop.angle)*360-hoop.v*13)*step;
     hoop.angle=THREE.MathUtils.clamp(hoop.angle+hoop.v*step,-.27,.065);
    }
    if(!hoop.load&&Math.abs(hoop.angle)<.00025&&Math.abs(hoop.v)<.005){hoop.angle=hoop.v=0;hoop.active=false;}
   }
   const a=hoop.angle,rotation=a*hoop.inside;
   const c=Math.cos(rotation),s=Math.sin(rotation);
   // Ring centre moves along the hinge arc, not vertically through its mounting.
   hoop.mount.rotation.z=rotation;
   hoop.ring.position.set(hoop.pivot+(hoop.x-hoop.pivot)*c,3.05+(hoop.x-hoop.pivot)*s,0);
   hoop.ring.quaternion.copy(hoop.base).premultiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0,0,1),rotation));
   if(hoop.mesh){
    const moving=hoop.age!==null;
    if(moving)hoop.age+=dt/1000;
    const t=moving?hoop.age:3,decay=t<2.1?Math.exp(-2.7*t):0;
    const attr=hoop.mesh.geometry.attributes.position,rest=hoop.rest;
    if(moving||hoop.active||hoop.dirty){
     for(let i=0;i<attr.count;i++){
      const j=i*3,weight=THREE.MathUtils.clamp((3.05-rest[j+1])/.37,0,1);
      const x=rest[j]-hoop.x,z=rest[j+2];
      const wave=Math.sin(t*(hoop.chain?22:17)-weight*1.6)*decay*hoop.power;
      const burst=Math.sin(Math.PI*THREE.MathUtils.clamp((t-weight*.08)/.25,0,1));
      const radius=Math.hypot(x,z)||.001,depth=(hoop.fall||0)*t+4.905*t*t;
      const contact=Math.exp(-(((depth-weight*.37)/.17)**2));
      const flare=(Math.max(0,.154-radius)*contact+.019*burst+.008*wave)*weight;
      const px=rest[j]+weight*hoop.dx*wave*.35+x/radius*flare;
      const py=rest[j+1]-weight*(.073*burst+.04*wave)*(hoop.chain?.55:1);
      const pz=z+weight*hoop.dz*wave*.35+z/radius*flare;
      attr.setXYZ(i,hoop.pivot+(px-hoop.pivot)*c-(py-3.05)*s,3.05+(px-hoop.pivot)*s+(py-3.05)*c,pz);
     }
     attr.needsUpdate=true;
    }
    if(t>=2.1)hoop.age=null;
   }
   hoop.dirty=hoop.active||hoop.age!==null;
   if(hoop.dirty)active=true;
  }
  return active;
 };
 let model=null, walls=[], frame=0, visible=true, disposed=false, animUntil=0;
 let bufferWidth=0,bufferHeight=0,bounds=null;
 const boundsCenter=new THREE.Vector3(),cameraCenter=new THREE.Vector3();
 const mat=(color,roughness=.7,metalness=0)=>new THREE.MeshStandardMaterial({color,roughness,metalness});
 // Painted markings are matte color swatches, not reflective flooring.
 const markingMat=color=>new THREE.MeshBasicMaterial({color,toneMapped:false});
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),m); a.position.set(x,y,z); a.castShadow=true;a.receiveShadow=true;g.add(a);return a;};
 const line=(g,points,m,width=.055)=>{
  const pieces=[];
  for(let i=1;i<points.length;i++){
   const a=new THREE.Vector3(...points[i-1]),b=new THREE.Vector3(...points[i]),v=b.clone().sub(a);
   if(v.length()<.001)continue;
   // Court markings are paint, not raised rails. Keep the existing
   // merged geometry, but use horizontal planes a few millimetres above the floor.
   const geo=new THREE.PlaneGeometry(v.length(),width);
   geo.rotateX(-Math.PI/2);geo.rotateY(-Math.atan2(v.z,v.x));geo.translate(...a.add(b).multiplyScalar(.5).toArray());pieces.push(geo);
  }
  if(!pieces.length)return;
  const geometry=pieces.length===1?pieces[0]:mergeGeometries(pieces);
  if(pieces.length>1)pieces.forEach(g=>g.dispose());
  if(geometry){const mesh=new THREE.Mesh(geometry,m);mesh.userData.markingSegments=pieces.length;g.add(mesh);}
 };
 const arc=(g,x,z,r,start,end,m,steps=64)=>line(g,Array.from({length:steps+1},(_,i)=>[x+Math.cos(start+(end-start)*i/steps)*r,.005,z+Math.sin(start+(end-start)*i/steps)*r]),m);
 let colorMaterials={};
 const bannerTextures=new Set();
 const clear=()=>{if(!model)return;platform.remove(model);const gs=new Set(),ms=new Set(Object.values(colorMaterials));colorMaterials={};model.traverse(o=>{if(o.geometry)gs.add(o.geometry);if(o.material)ms.add(o.material);});gs.forEach(g=>g.dispose());ms.forEach(m=>m.dispose());bannerTextures.forEach(t=>t.dispose());bannerTextures.clear();walls=[];};
 const textures=new Map();
 const textureFor=(id,L,W)=>{
  const spec=materials[id]||materials.other;
  let texture=textures.get(spec.id);
  if(!texture){texture=new THREE.TextureLoader().load(spec.url,request,undefined,()=>{status.textContent='Не удалось загрузить текстуру '+id;});texture.colorSpace=THREE.SRGBColorSpace;texture.wrapS=texture.wrapT=THREE.RepeatWrapping;texture.magFilter=THREE.LinearFilter;texture.minFilter=THREE.LinearMipmapLinearFilter;texture.anisotropy=Math.min(16,renderer.capabilities.getMaxAnisotropy());textures.set(spec.id,texture);}
  texture.repeat.set((L+.5)/spec.repeat_m[0],(W+.5)/spec.repeat_m[1]);
  return texture;
 };
 const bar=(g,a,b,width,m)=>{const p=new THREE.Vector3(...a),q=new THREE.Vector3(...b),v=q.clone().sub(p);const mesh=addBox(g,width,v.length(),width,...p.add(q).multiplyScalar(.5).toArray(),m);mesh.quaternion.setFromUnitVectors(new THREE.Vector3(0,1,0),v.normalize());return mesh;};
 const disk=(g,x,z,r,m)=>{const mesh=new THREE.Mesh(new THREE.CircleGeometry(r,64),m);mesh.rotation.x=-Math.PI/2;mesh.position.set(x,.002,z);mesh.receiveShadow=true;g.add(mesh);};
 const surfaces={rubber:[0x365f68,0xd78b50],parquet:[0xc79561,0xaf6939],sports_pvc:[0x557ca0,0x446585],asphalt:[0x515b61,0x6a7378],concrete:[0x8d999c,0x6a7d85],acrylic:[0x4c7663,0xc17b4b],rubber_crumb:[0x80584c,0xb47552],other:[0x617580,0x9b775e]};
 // Keep the drawing buffer stable during scroll. Only a genuine width change
 // reallocates it, and that resize is immediately followed by render in the same RAF.
 const gl=renderer.getContext();
 const maxBufferSide=Math.min(renderer.capabilities.maxTextureSize,gl.getParameter(gl.MAX_RENDERBUFFER_SIZE),4096);
 const fit=(w=Math.max(1,stage.clientWidth),h=Math.max(1,stage.clientHeight))=>{
  if(!bounds)return;

  // Match the actual stage, including fullscreen. Cap physical pixels, not CSS width.
  const dpr=Math.min(window.devicePixelRatio||1,2);
  const maxSide=maxBufferSide;
  const scale=Math.min(dpr,maxSide/w,maxSide/h,Math.sqrt((play?2500000:6000000)/(w*h)));
  const bw=Math.max(1,Math.round(w*scale)),bh=Math.max(1,Math.round(h*scale));
  if(bw!==bufferWidth||bh!==bufferHeight){
   renderer.setSize(bw,bh,false);bufferWidth=bw;bufferHeight=bh;
  }
  const aspect=w/h;
  const visibleHeight=1;
  const span=Math.hypot(bounds.x,bounds.z);
  const elevation=Math.max(0,Math.PI/2-viewPolar);
  const vertical=span*Math.sin(elevation)+bounds.y*1.15;
  let cameraHeight=Math.max(vertical*1.12/visibleHeight,span*1.08/aspect);
  camera.updateMatrixWorld();
  // Fit the complete rotation envelope, not the current azimuth. Scale is stable
  // until viewport, model dimensions or elevation change.
  if(compact)cameraHeight=Math.max((span*Math.sin(elevation)+bounds.y*Math.cos(elevation))*1.06,span*1.06/aspect);
  camera.left=-cameraHeight*aspect/2;camera.right=cameraHeight*aspect/2;
  // Center the projected court itself, not the low OrbitControls pivot.
  const centerY=cameraCenter.copy(boundsCenter).applyMatrix4(camera.matrixWorldInverse).y;
  camera.top=centerY+cameraHeight/2;camera.bottom=centerY-cameraHeight/2;camera.updateProjectionMatrix();
 };
 const request=()=>{if(!frame&&!disposed&&visible)frame=requestAnimationFrame(draw);};
 function draw(t){frame=0;if(!visible||disposed)return;
  if(camera.zoom!==1&&!root.classList.contains("is-expanded"))resetZoom();
  const auto=camera.zoom===1&&!ballGame?.perspective&&isPinned()&&!reduce&&!interacting&&!hovering&&!focused&&!ballGame?.active()&&!ballGame?.touched()&&t>=touchResume;
  const physicsDt=lastTime?Math.min(150,t-lastTime):0;
  const dt=Math.min(50,physicsDt);lastTime=t;
  if(auto&&dt){const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),dt*0.000075);camera.position.copy(orbit.target).add(p);}
  orbit.minPolarAngle=viewPolar; orbit.maxPolarAngle=viewPolar;
  const changing=ballGame?.aiming()?false:orbit.update(); const fade=animUntil>t&&!reduce;
  if(model){const y=fade?-.14*Math.pow((animUntil-t)/220,2):0;if(model.position.y!==y){model.position.y=y;renderer.shadowMap.needsUpdate=true;}}
  // Architectural cutaway: keep only walls facing away from the viewer.
  const c=camera.position.clone().sub(orbit.target);
  for(const w of walls){const visible=ballGame?.perspective||c.dot(w.normal)<0;if(w.group.visible!==visible){w.group.visible=visible;renderer.shadowMap.needsUpdate=true;}}
  const width=Math.max(1,stage.clientWidth),height=Math.max(1,stage.clientHeight);
  fit(width,height);
  const playing=ballGame?.update(physicsDt,{width,height});
  const netMoving=updateNets(physicsDt);
  renderer.render(scene,ballGame?.camera(width,height)??camera);
  fallback.hidden=true;
  if(playing||netMoving||changing||fade||auto||(isPinned()&&!reduce&&t<touchResume))request();else lastTime=0;
 }
 function rebuild(){
  const cfg=readConfig();
  if(!cfg.valid)return;
  clear(); hoopNets=[]; model=new THREE.Group();platform.add(model);
  const {L,W,half,indoor,net,fence,lights,bench}=cfg;
  // Indoor lighting is a lighting state, not suspended fixture geometry.
  const lightLevel=indoor && !lights ? .68 : 1;
  hemi.intensity=2.1*lightLevel;
  sun.intensity=3.2*lightLevel;
  fill.intensity=.9*lightLevel;
  const spec=materials[cfg.surface]||materials.other;
  const ceiling=Math.max(2,Math.min(30,cfg.ceiling||7.5));
  const marking=cfg.marking||"good";
  const base=mat(0x697b83), rim=mat(0xb7c5c6), floor=new THREE.MeshBasicMaterial({color:cfg.surfaceColor,toneMapped:false}), paint=markingMat(cfg.keyColor), center=markingMat(cfg.centerColor), white=markingMat(cfg.lineColor), metal=mat(cfg.mountColor,.35,.25), orange=mat(0xe57924,.45,.2);
  const threePointLine=markingMat(cfg.threePointColor||cfg.lineColor),keyLine=markingMat(cfg.keyLineColor||cfg.lineColor),innerLine=markingMat(cfg.innerMarkingColor||'#d63b35');
  const backboardTarget=markingMat(cfg.backboardTargetColor||'#ffffff');
  colorMaterials={backboardTargetColor:backboardTarget,surfaceColor:floor,lineColor:white,keyColor:paint,centerColor:center,mountColor:metal,threePointColor:threePointLine,keyLineColor:keyLine,innerMarkingColor:innerLine};
  floor.map=textureFor(cfg.surface,L,W);
  floor.color.multiplyScalar(indoor && !lights ? .85 : 1);
  const glass=cfg.board==='opaque'?mat(0xf5f3ed,.6):new THREE.MeshStandardMaterial({color:0xc2dce2,transparent:true,opacity:.76,roughness:.22});
  addBox(model,L+1.6,.65,W+1.6,0,-.55,0,base);
  addBox(model,L+1.6,.13,W+1.6,0,-.16,0,rim);
  addBox(model,L+.5,.12,W+.5,0,-.06,0,floor);
  const centerRadius=Math.min(1.8,W*.175);
  const centerCircle=half||marking==='none'?'none':(cfg.centerCircle??(marking==='good'?(cfg.centerFill?'filled':'outline'):'none'));
  const keyMarking=marking!=='none'&&(cfg.keyMarking??true);
  const threePoint=marking!=='none'&&(cfg.threePoint??marking==='good');
  if(centerCircle==='filled')disk(model,0,0,centerRadius,center);
  const logo=cfg.centerLogo;
  if(logo){
   const diameter=Math.min(Math.min(L,W),Math.max(.1,logo.diameter));
   const span=Math.min(Math.min(L,W),diameter*Math.max(1,logo.overflow?logo.scale:1)*Math.SQRT2);
   const canvas=document.createElement('canvas');canvas.width=canvas.height=Math.min(2048,renderer.capabilities.maxTextureSize);
   const ctx=canvas.getContext('2d');
   if(ctx){
    const c=canvas.width/2,r=diameter/span*c;
    ctx.imageSmoothingEnabled=true;ctx.imageSmoothingQuality='high';
    if(logo.backgroundMode==='solid'){ctx.fillStyle=logo.background;ctx.beginPath();ctx.arc(c,c,r,0,Math.PI*2);ctx.fill();}
    const texture=new THREE.CanvasTexture(canvas);texture.colorSpace=THREE.SRGBColorSpace;
    texture.anisotropy=Math.min(16,renderer.capabilities.getMaxAnisotropy());
    texture.minFilter=THREE.LinearMipmapLinearFilter;texture.magFilter=THREE.LinearFilter;
    bannerTextures.add(texture);
    const mesh=new THREE.Mesh(new THREE.PlaneGeometry(span,span),new THREE.MeshBasicMaterial({map:texture,transparent:true,depthWrite:false,alphaTest:.005,toneMapped:false}));
    mesh.rotation.x=-Math.PI/2;mesh.position.y=.003;mesh.renderOrder=-1;mesh.name='court-center-logo';model.add(mesh);
    if(logo.url){
     const img=new Image();
     img.onload=()=>{
      if(!bannerTextures.has(texture))return;
      ctx.save();
      if(!logo.overflow){ctx.beginPath();ctx.arc(c,c,r,0,Math.PI*2);ctx.clip();}
      ctx.translate(c,c);ctx.rotate(logo.rotation*Math.PI/180);
      const size=r*2*logo.scale,fit=size/Math.max(img.naturalWidth,img.naturalHeight);
      const w=img.naturalWidth*fit,h=img.naturalHeight*fit;
      ctx.drawImage(img,-w/2,-h/2,w,h);ctx.restore();texture.needsUpdate=true;request();
     };
     img.src=logo.url;
    }
   }
  }
  const x=L/2,z=W/2, keyD=Math.min(5.8,L*.42), keyW=Math.min(4.9,W*.48);
  for(const side of (half?[-1]:[-1,1])){
   const edge=side*x, inside=-side;
   if(keyMarking&&cfg.keyFill)addBox(model,keyD,.001,keyW,edge+inside*keyD/2,.0015,0,paint);
   if(keyMarking)line(model,[[edge,.005,-keyW/2],[edge+inside*keyD,.005,-keyW/2],[edge+inside*keyD,.005,keyW/2],[edge,.005,keyW/2]],keyLine);
   const ft=edge+inside*keyD;
   if(keyMarking&&(cfg.keyMarking!=null||marking==="good")){
    const r=Math.min(1.8,keyW*.42), outerStart=inside===1?-Math.PI/2:Math.PI/2;
    if(cfg.freeThrowInner==='dashed'){
     arc(model,ft,0,r,outerStart,outerStart+Math.PI,keyLine);
     const start=outerStart+Math.PI;
     for(let i=0;i<8;i++)arc(model,ft,0,r,start+i*Math.PI/8,start+(i+.55)*Math.PI/8,keyLine,4);
    }else arc(model,ft,0,r,0,Math.PI*2,keyLine);
   }
   const hoopX=edge+inside*Math.min(1.575,L*.13);
   const radius=Math.min(6.75,W*.44,L*(half?.82:.40));
   if(threePoint){
    arc(model,hoopX,0,radius,inside===1?-Math.PI/2:Math.PI/2,inside===1?Math.PI/2:3*Math.PI/2,threePointLine);
    for(const s of [-1,1])line(model,[[edge,.005,s*radius],[hoopX,.005,s*radius]],threePointLine);
   }
   const colliderStart=model.children.length;
   const stand=edge+side*.37, boardX=hoopX+side*.42;
   const mount=cfg.mount;
   const pad=cfg.padding?mat(0x29496b,.92):null;
   if(mount==='ceiling'&&indoor){
    const y=ceiling-.2;
    addBox(model,.23,.22,W+.8,boardX,y,0,metal);
    for(const zz of [-.65,.65]){bar(model,[boardX,y,zz],[boardX,4.0,zz],.11,metal);bar(model,[boardX+side*.9,y,zz],[boardX,3.9,zz],.075,metal);}
    addBox(model,1.9,.18,.18,boardX+side*.75,y,0,metal);
   }else if(mount==='wall'&&indoor){
    const anchor=edge+side*.56;
    for(const zz of [-.48,.48]){addBox(model,.14,.95,.20,anchor,3.85,zz,metal);bar(model,[anchor,3.85,zz],[boardX,3.85,zz],.12,metal);bar(model,[anchor,4.35,zz],[boardX,3.6,zz],.09,metal);}
   }else if(mount==='mobile'){
    addBox(model,1.45,.42,1.35,stand,.21,0,metal);
    bar(model,[stand,.42,0],[stand+side*.22,2.25,0],.22,metal);
    bar(model,[stand+side*.22,2.25,0],[boardX,3.83,0],.18,metal);
    if(pad)addBox(model,.56,1.75,.48,stand+side*.14,1.27,0,pad);
   }else{
    addBox(model,.16,3.95,.16,stand,1.975,0,metal);
    bar(model,[stand,3.75,0],[boardX,3.75,0],.13,metal);
    if(pad)addBox(model,.45,1.8,.45,stand,.9,0,pad);
   }
   addBox(model,.08,1.05,1.8,boardX,3.58,0,glass).name='backboard';
   // Shooter's target: 59 x 45 cm outline, facing the playing area.
   const targetX=boardX-side*.044;
   for(const y of [3.10,3.50])addBox(model,.006,.05,.59,targetX,y,0,backboardTarget).name='backboard-target';
   for(const z of [-.27,.27])addBox(model,.006,.35,.05,targetX,3.30,z,backboardTarget).name='backboard-target';
   for(const zz of [-.9,.9])addBox(model,.1,1.08,.04,boardX,3.58,zz,metal);
   for(const yy of [3.05,4.11])addBox(model,.1,.04,1.8,boardX,yy,0,metal);
   for(const object of model.children.slice(colliderStart))if(object.geometry?.type==='BoxGeometry'&&object.name!=='backboard-target')object.userData.ballCollider=true;
   const ring=new THREE.Mesh(new THREE.TorusGeometry(.23,.025,10,40),orange);ring.userData.ballRim=true;ring.userData.ballScoring={freeThrowX:ft,keyHalfWidth:keyW/2,threePointRadius:radius,inside};ring.rotation.x=Math.PI/2;ring.position.set(hoopX,3.05,0);ring.castShadow=true;model.add(ring);
   const hoop={ring,base:ring.quaternion.clone(),x:hoopX,pivot:hoopX-inside*.36,inside,angle:0,v:0,load:0,active:false,dirty:false,mesh:null,age:null,dx:0,dz:0,power:1};
   addBox(model,.045,.20,.26,hoop.pivot,3.10,0,orange).name='rim-plate';
   const bracket=new THREE.Group();bracket.name='rim-bracket';
   bracket.position.set(hoop.pivot,3.05,0);model.add(bracket);
   addBox(bracket,.145,.045,.13,inside*.072,0,0,orange);
   for(const side of [-1,1])bar(bracket,[0,.12,side*.091],[inside*.144,0,side*.048],.027,orange);
   hoop.mount=bracket;
   hoopNets.push(hoop);
   if(net){
    const chain=cfg.netType==='metal';
    const nmat=new THREE.LineBasicMaterial({color:chain?0xc1c8cc:0xf4f0e2,transparent:true,opacity:chain?1:.9,vertexColors:chain});
    const p=[],colors=[];
    if(chain){
     // Twelve tapered chains of interlocking oval links. Alternating
     // link planes make the metal construction distinguishable at close range.
     for(let i=0;i<12;i++){
      const a=i*Math.PI/6,radial=new THREE.Vector3(Math.cos(a),0,Math.sin(a)),tangent=new THREE.Vector3(-Math.sin(a),0,Math.cos(a));
      for(let j=0;j<5;j++){
       const y=3.012-j*.074,r=.222-j*.032;
       const axis=j%2?radial:tangent;
       const point=t=>[hoopX+radial.x*r+axis.x*.024*Math.cos(t),y+.041*Math.sin(t),radial.z*r+axis.z*.024*Math.cos(t)];
       for(let k=0;k<12;k++){
        p.push(...point(k*Math.PI/6),...point((k+1)*Math.PI/6));
        const shade=k<6?.95:.53;
        colors.push(shade,shade,shade,shade,shade,shade);
       }
      }
     }
    }else{
     const point=(i,j)=>{
      const a=i*Math.PI/8,t=j/6,r=.23-.144*(1-(1-t)**1.55);
      return [hoopX+Math.cos(a)*r,3.05-.37*t,Math.sin(a)*r];
     };
     for(let i=0;i<16;i++){
      for(let j=0;j<6;j++){
       const start=i+.5*(j%2);
       for(const q of [-.5,.5])p.push(...point(start,j),...point(start+q,j+1));
      }
      p.push(...point(i,6),...point(i+1,6));
     }
    }
    const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(p,3));
    if(chain)geo.setAttribute('color',new THREE.Float32BufferAttribute(colors,3));
    const mesh=new THREE.LineSegments(geo,nmat);geo.attributes.position.setUsage(THREE.DynamicDrawUsage);
    mesh.name='basket-net';mesh.userData.netType=chain?'metal':'rope';model.add(mesh);
    Object.assign(hoop,{mesh,rest:geo.attributes.position.array.slice(),chain});
   }
  }
  if(marking!=="none")line(model,[[-x,.005,-z],[x,.005,-z],[x,.005,z],[-x,.005,z],[-x,.005,-z]],white,.07);
  if(!half&&marking!=="none"&&(marking==="good"||cfg.keyMarking!=null||centerCircle!=="none")){
   // Omit the middle of the halfway stripe under a painted circle, keeping its outline.
   const logoRadius=logo?.backgroundMode==='solid'?Math.min(L,W,Math.max(.1,logo.diameter))/2:0;
   const gap=Math.min(z,Math.max(centerCircle!=='none'?centerRadius:0,logoRadius));
   if(gap>0){
    line(model,[[0,.005,-z],[0,.005,-gap]],white);
    line(model,[[0,.005,gap],[0,.005,z]],white);
   }else line(model,[[0,.005,-z],[0,.005,z]],white);
   if(centerCircle!=='none')arc(model,0,0,centerRadius,0,Math.PI*2,white);
  }
  if(marking!=='none'&&['rectangle','volleyball'].includes(cfg.innerMarking)){
   const a=Math.min(x-.035,Math.max(.4,(cfg.innerMarkingLength||18)/2)),b=Math.min(z-.035,Math.max(.4,(cfg.innerMarkingWidth||9)/2)),y=.007;
   line(model,[[-a,y,-b],[a,y,-b],[a,y,b],[-a,y,b],[-a,y,-b]],innerLine);
   if(cfg.innerMarking==='volleyball'){
    for(const xx of [-a/3,0,a/3])line(model,[[xx,y,-b],[xx,y,b]],innerLine);
   }
  }
  // Position along the available span, from left to right as viewed from inside.
  const entranceFor=(wallId,len,height,sign)=>{
   const entry=cfg.entrance?.wall?cfg.entrance:indoor?{wall:'long_2',position:10}:null;
   if(entry?.wall!==wallId)return null;
   const width=Math.min(Math.max(.1,len-.2),Math.max(.1,entry.width||1.2));
   const h=Math.min(height,Math.max(.1,entry.height||2.1));
   const p=Math.max(0,Math.min(100,Number(entry.position)||0))/100;
   const cx=-sign*(p-.5)*Math.max(0,len-width-.2);
   return {left:cx-width/2,right:cx+width/2,height:h};
  };
  if(indoor){
   const frameM=mat(0x647b85), pane=new THREE.MeshStandardMaterial({color:0x9ec3d0,roughness:.22,metalness:.1,transparent:true,opacity:.76,depthWrite:false});
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const group=new THREE.Group();model.add(group);const len=axis==='x'?W+1:L+1;const pos=(axis==='x'?x:z)+.65;
    if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    const wallId=(axis==='z'?'long_':'end_')+(sign===1?'1':'2');
    group.name=wallId;
    const opening=entranceFor(wallId,len,ceiling,sign);
    if(opening)group.userData.entrance=opening;
    const base=cfg.walls?.long_1||{mode:'single',bottomColor:cfg.wallColor};
    const own=cfg.walls?.[wallId];
    const spec=own&&own.mode!=='inherit'?own:base;
    const bottomMat=mat(spec.bottomColor||cfg.wallColor);
    const topMat=spec.mode==='two'?mat(spec.topColor||cfg.wallColor):bottomMat;
    const split=spec.mode==='two'?ceiling*Math.max(.01,Math.min(.99,Number(spec.bottomPercent)/100||.4)):ceiling;
    const wallBox=(width,height,cx,cy)=>{
     const bottom=cy-height/2,top=cy+height/2;
     const left=cx-width/2,right=cx+width/2;
     const piece=(l,r,b,t,material)=>{
      if(r-l>1e-5&&t-b>1e-5){const box=addBox(group,r-l,t-b,.18,(l+r)/2,(b+t)/2,0,material);box.name='wall-panel';}
     };
     const part=(lo,hi,material)=>{
      if(!opening||hi<=lo||lo>=opening.height||right<=opening.left||left>=opening.right){
       piece(left,right,lo,hi,material);return;
      }
      piece(left,Math.min(right,opening.left),lo,hi,material);
      piece(Math.max(left,opening.right),right,lo,hi,material);
      piece(Math.max(left,opening.left),Math.min(right,opening.right),Math.max(lo,opening.height),hi,material);
     };
     part(bottom,Math.min(top,split),bottomMat);
     part(Math.max(bottom,split),top,topMat);
    };
    const hasWindows=axis==='z'&&(cfg.windowSides?.[wallId]??cfg.windows);
    const windowBottom=Math.max(0,Math.min(ceiling-.3,cfg.windowSill??(ceiling*.85-Math.min(1.5,ceiling*.25))));
    const windowHeight=Math.max(.3,Math.min(ceiling-windowBottom,cfg.windowHeight??Math.min(1.5,ceiling*.25)));
    if(!hasWindows){
     wallBox(len,ceiling,0,ceiling/2);
    }else{
     // Window top edges sit 15% of hall height below the ceiling.
     // Build actual openings so the translucent panes have no opaque backing.
     const count=Math.max(1,Math.floor(len/4));
     const spacing=len/(count+1), width=Math.min(2.15,spacing*.7);
     const bottom=windowBottom,height=windowHeight,top=bottom+height;
     wallBox(len,bottom,0,bottom/2);
     wallBox(len,ceiling-top,0,(ceiling+top)/2);
     let cursor=-len/2;
     for(let i=1;i<=count;i++){
      const a=-len/2+spacing*i, left=a-width/2, right=a+width/2;
      if(left>cursor)wallBox(left-cursor,height,(left+cursor)/2,(top+bottom)/2);
      if(opening&&opening.height>bottom&&left<opening.right&&right>opening.left){
       wallBox(width,height,a,(top+bottom)/2);cursor=right;continue;
      }
      const f=.07, cy=(top+bottom)/2;
      for(const sign of [-1,1]){
       addBox(group,f,height,.24,a+sign*(width-f)/2,cy,0,frameM);
       addBox(group,width-2*f,f,.24,a,cy+sign*(height-f)/2,0,frameM);
      }
      const glassPane=addBox(group,width-2*f,height-2*f,.025,a,cy,0,pane);
      glassPane.name='window-pane';glassPane.castShadow=false;glassPane.receiveShadow=false;
      cursor=right;
     }
     if(cursor<len/2)wallBox(len/2-cursor,height,(len/2+cursor)/2,(top+bottom)/2);
    }
    const banner=cfg.banner;
    if(banner?.wall===wallId){
     const available=hasWindows?windowBottom:ceiling;
     const bw=Math.min(len-.1,Math.max(.1,banner.width||.1)),bh=Math.min(available,Math.max(.1,banner.height||.1));
     let bannerX=0,bannerY=available/2,placeBanner=true;
     if(opening&&bannerY-bh/2<opening.height&&-bw/2<opening.right&&bw/2>opening.left){
      if(opening.height+bh<=available)bannerY=opening.height+bh/2;
      else if(opening.left+len/2>=bw)bannerX=opening.left-bw/2;
      else if(len/2-opening.right>=bw)bannerX=opening.right+bw/2;
      else placeBanner=false;
     }
     if(bw>0&&bh>0&&placeBanner){
      const canvas=document.createElement('canvas'),ratio=bw/bh;
      canvas.width=Math.max(16,Math.round(1024*Math.min(1,ratio)));
      canvas.height=Math.max(16,Math.round(1024*Math.min(1,1/ratio)));
      const ctx=canvas.getContext('2d');
      if(ctx){
       const cw=canvas.width,ch=canvas.height;
       const transparent=banner.backgroundMode==='transparent';
       if(!transparent){ctx.fillStyle=banner.background||'#ffffff';ctx.fillRect(0,0,cw,ch);}
       const texture=new THREE.CanvasTexture(canvas);texture.colorSpace=THREE.SRGBColorSpace;
       bannerTextures.add(texture);
       if(banner.mode==='text'){
        ctx.fillStyle=banner.textColor;ctx.textAlign='center';ctx.textBaseline='middle';
        let size=Math.max(8,Math.floor(ch*.65));ctx.font='bold '+size+'px system-ui, sans-serif';
        while(size>8&&ctx.measureText(banner.text).width>cw*.9){size--;ctx.font='bold '+size+'px system-ui, sans-serif';}
        ctx.fillText(banner.text,cw/2,ch/2,cw*.9);
       }else if(banner.url){
        const img=new Image();
        img.onload=()=>{
         if(!bannerTextures.has(texture))return;
         const scale=Math.min(cw/img.naturalWidth,ch/img.naturalHeight);
         const w=img.naturalWidth*scale,h=img.naturalHeight*scale;
         ctx.drawImage(img,(cw-w)/2,(ch-h)/2,w,h);texture.needsUpdate=true;request();
        };
        img.src=banner.url;
       }
       const mesh=new THREE.Mesh(new THREE.PlaneGeometry(bw,bh),new THREE.MeshBasicMaterial({map:texture,transparent,depthWrite:!transparent,alphaTest:transparent?0.005:0}));
       mesh.position.set(bannerX,bannerY,-sign*.23);mesh.rotation.y=sign===1?Math.PI:0;
       mesh.name='court-banner';group.add(mesh);
      }
     }
    }
    if(cfg.wallPads)for(let a=-len/2+.6;a<len/2-.3;a+=1.2){if(!opening||a+.575<=opening.left||a-.575>=opening.right)addBox(group,1.15,1.65,.24,a,.9,-sign*.10,mat(0x426b91));}
    group.traverse(o=>{if(o.geometry?.type==='BoxGeometry')o.userData.ballCollider=true;});
    if(opening)mountDoor(group,sign,addBox,metal,{bottomMat,topMat,split});
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  } else if(fence){
   const meshMat=new THREE.LineBasicMaterial({color:0x7d969c,transparent:true,opacity:.45});
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const len=axis==='x'?W:L, pos=(axis==='x'?x:z)+.65; const group=new THREE.Group();model.add(group);if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    const wallId=(axis==='z'?'long_':'end_')+(sign===1?'1':'2');
    group.name=wallId;
    const opening=entranceFor(wallId,len,2.6,sign);
    if(opening)group.userData.entrance=opening;
    group.userData.ballFence={length:len,height:2.6,opening};
    group.traverse(o=>{if(o.geometry?.type==='BoxGeometry')o.userData.ballCollider=true;});
    const points=[];
    for(let u=-len/2;u<=len/2+.05;u+=.4){
     const bottom=opening&&u>opening.left&&u<opening.right?opening.height:0;
     if(bottom<2.6)points.push(u,bottom,0,u,2.6,0);
    }
    for(let y=.4;y<=2.6;y+=.4){
     if(opening&&y<opening.height)points.push(-len/2,y,0,opening.left,y,0,opening.right,y,0,len/2,y,0);
     else points.push(-len/2,y,0,len/2,y,0);
    }
    const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(points,3));group.add(new THREE.LineSegments(geo,meshMat));
    for(let u=-len/2;u<len/2+.01;u+=Math.max(1,len/4))if(!opening||u+.04<=opening.left||u-.04>=opening.right)addBox(group,.08,2.7,.08,u,1.35,0,metal);
    if(opening)for(const u of [opening.left-.04,opening.right+.04])addBox(group,.08,2.7,.08,u,1.35,0,metal);
    if(opening)mountDoor(group,sign,addBox,metal,{meshMat});
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  }
  if(lights&&!indoor){const lamp=mat(0xfff4d0,.3);lamp.emissive.set(0xffdca0);lamp.emissiveIntensity=.65;for(const s of [-1,1])for(const a of [-1,1]){addBox(model,.12,5.2,.12,a*x*.8,2.6,s*(z+.55),metal).name='outdoor-light-pole';addBox(model,.65,.2,.3,a*x*.8,5.15,s*(z+.55),lamp).name='outdoor-light';}}
  if(bench){
   const wood=mat(0x9f7753,.65);
   const position=cfg.benchPosition||'long';
   const seat=(cx,cz,length,short)=>{
    const side=(short?'end_':'long_')+((short?cx:cz)>0?'1':'2');
    const opening=walls.find(w=>w.group.name===side)?.group.userData.entrance;
    if(opening){
     const u=short?-cz:cx,lo=u-length/2,hi=u+length/2;
     if(hi>opening.left-.449&&lo<opening.right+.449){
      for(const [a,b] of [[lo,opening.left-.45],[opening.right+.45,hi]]){
       if(b-a>.72)seat(short?cx:(a+b)/2,short?-(a+b)/2:cz,b-a,short);
      }
      return;
     }
    }
    const colliderStart=model.children.length;
    const mesh=addBox(model,short?.42:length,.12,short?length:.42,cx,.49,cz,wood);
    mesh.name='bench-seat';mesh.userData.orientation=short?'short':'long';
    const supports=Math.max(2,Math.ceil(length/1.8)+1);
    for(let i=0;i<supports;i++){
     const offset=-length/2+.18+(length-.36)*i/(supports-1);
     addBox(model,short?.32:.10,.43,short?.10:.32,cx+(short?0:offset),.215,cz+(short?offset:0),metal);
    }
    for(const object of model.children.slice(colliderStart))object.userData.ballCollider=true;
   };
   if(cfg.benchSides){
    for(const side of ['long_1','long_2','end_1','end_2']){
     const setting=cfg.benchSides[side];if(!setting?.enabled)continue;
     const short=side.startsWith('end_'),sign=side.endsWith('_1')?1:-1,count=Number(setting.count)===2?2:1;
     const span=short?W:L;
     const length=Math.max(.4,Math.min(short?W*.35:W*.75,short?W/2-.6:span/(count===2?2:1)-.4));
     const oldRight=position==='short_end_'+side.slice(-1)+'_right';
     const offsets=count===2?[-span/4,span/4]:[short?(oldRight?sign:-sign)*span/4:0];
     for(const offset of offsets)seat(short?sign*(x+.39):offset,short?offset:sign*(z+.39),length,short);
    }
   }else if(position==='long'||position==='both'){
    const length=Math.max(.4,Math.min(W*.75,(half?L:L/2)-.4));
    for(const cx of (half?[0]:[-L/4,L/4]))seat(cx,z+.39,length,false);
   }
   if(!cfg.benchSides&&(/^short_end_[12]_(left|right)$/.test(position))){
    const side=position.includes('_1_')?1:-1;
    const cz=(position.endsWith('_left')?-side:side)*W/4;
    seat(side*(x+.39),cz,Math.max(.4,Math.min(W*.35,W/2-.6)),true);
   }
   if(!cfg.benchSides&&(/^short_end_[12]$/.test(position))){
    const side=position==='short_end_1'?1:-1;
    const length=Math.max(.4,Math.min(W*.35,W/2-.6));
    for(const cz of [-W/4,W/4])seat(side*(x+.39),cz,length,true);
   }
   if(!cfg.benchSides&&(position==='short'||position==='both')){
    // Keep the central hoop support clear: a bench to each side of the hoop.
    const length=Math.max(.4,Math.min(W*.35,W/2-.6));
    for(const side of (half?[1]:[-1,1]))for(const cz of [-W/4,W/4])seat(side*(x+.39),cz,length,true);
   }
  }
  const box=new THREE.Box3().setFromObject(model);
  bounds=box.getSize(new THREE.Vector3());
  box.getCenter(boundsCenter);
  ballGame?.rebuild(cfg,model);
  renderer.shadowMap.needsUpdate=true;animUntil=performance.now()+220;request();
 }
 orbit.addEventListener('change',request);
 renderer.domElement.addEventListener('pointerenter',e=>{if(e.pointerType!=='touch')hovering=true;});
 renderer.domElement.addEventListener('pointerleave',()=>{hovering=false;request();});
 renderer.domElement.addEventListener('focus',()=>{focused=renderer.domElement.matches(':focus-visible');});
 renderer.domElement.addEventListener('blur',()=>{focused=false;request();});
 const rotate=dir=>{const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),dir*Math.PI/12);camera.position.copy(orbit.target).add(p);orbit.update();request();};
 renderer.domElement.addEventListener('keydown',e=>{if(!ballGame?.perspective&&(e.key==='ArrowLeft'||e.key==='ArrowRight')){e.preventDefault();rotate(e.key==='ArrowLeft'?-1:1);}});
 // The orthographic frustum is fitted every frame. Keep the zoom anchor
 // in viewport fractions so a resize cannot move the court out of reach.
 const touches=new Map();
 let anchorX=0,anchorY=0;
 function resetZoom(){
  camera.zoom=1;anchorX=anchorY=0;
  camera.clearViewOffset();request();
 }
 function zoomAt(x,y,factor,dx=0,dy=0){
  const rect=renderer.domElement.getBoundingClientRect();
  const old=camera.zoom,next=THREE.MathUtils.clamp(old*factor,1,6);
  if(next===1){resetZoom();return;}
  const limit=(next-1)/2;
  const offset=(prev,pos,delta,size)=>THREE.MathUtils.clamp(
   (prev+pos/size-.5)*next/old-(pos+delta)/size+.5,-limit,limit);
  anchorX=offset(anchorX,x-rect.left,dx,rect.width);
  anchorY=offset(anchorY,y-rect.top,dy,rect.height);
  camera.zoom=next;
  camera.setViewOffset(1,1,anchorX,anchorY,1,1);request();
 }
 const overview=()=>play&&root.classList.contains('is-expanded')&&!ballGame?.aiming();
 const wheel=e=>{
  if(!overview()||e.target.closest('button:not(.app-court-ball-target),input,select,.app-court-player-panel,.app-court-live-panel'))return;
  e.preventDefault();
  zoomAt(e.clientX,e.clientY,Math.exp(-e.deltaY*(e.deltaMode ? .08 : .0018)));
 };
 stage.addEventListener('wheel',wheel,{passive:false});
 renderer.domElement.addEventListener('dblclick',()=>{if(overview())resetZoom();});
 renderer.domElement.addEventListener('pointerdown',e=>{
  if(e.pointerType!=='touch'||ballGame?.aiming())return;
  touches.set(e.pointerId,e);interacting=true;orbit.enabled=false;
  if(overview())renderer.domElement.setPointerCapture(e.pointerId);
 },{capture:true});
 renderer.domElement.addEventListener('pointermove',e=>{
  const before=touches.get(e.pointerId);
  if(!before)return;
  const dx=e.clientX-before.clientX,dy=e.clientY-before.clientY;
  if(touches.size===2&&overview()){
   const other=[...touches.values()].find(p=>p.pointerId!==e.pointerId);
   const distance=p=>Math.max(1,Math.hypot(p.clientX-other.clientX,p.clientY-other.clientY));
   zoomAt((before.clientX+other.clientX)/2,(before.clientY+other.clientY)/2,distance(e)/distance(before),dx/2,dy/2);
  }else if(touches.size===1){
   if(Math.abs(dx)<=Math.abs(dy)||Math.abs(dx)<=5)return;
   const p=camera.position.clone().sub(orbit.target);
   p.applyAxisAngle(new THREE.Vector3(0,1,0),-dx*.009);camera.position.copy(orbit.target).add(p);orbit.update();request();
  }
  touches.set(e.pointerId,e);
 });
 for(const type of ['pointerup','pointercancel','lostpointercapture','pointerleave'])renderer.domElement.addEventListener(type,e=>{
  if(!touches.delete(e.pointerId)||touches.size)return;
  touchResume=performance.now()+900;interacting=false;if(!ballGame?.aiming())orbit.enabled=true;request();
 });
 // OrbitControls sets touch-action:none; restore vertical scrolling after construction.
 renderer.domElement.style.touchAction='pan-y';
 const ro=new ResizeObserver(request);ro.observe(stage);
 const io=new IntersectionObserver(entries=>{visible=entries[0].isIntersecting;if(visible)request();else if(frame){cancelAnimationFrame(frame);frame=0;}});io.observe(root);
 const dispose=()=>{if(disposed)return;stage.removeEventListener("wheel",wheel);ballGame?.dispose();textures.forEach(t=>t.dispose());disposed=true;cancelAnimationFrame(frame);ro.disconnect();io.disconnect();orbit.dispose();clear();renderer.dispose();};
 addEventListener('pagehide',e=>{if(!e.persisted)dispose();},{once:true});
 renderer.domElement.addEventListener('webglcontextlost',e=>{e.preventDefault();status.textContent='3D временно недоступно';fallback.hidden=false;renderer.domElement.hidden=true;dispose();});
 function phonePhoto({position,direction,selfie=false}){
  const w=540,h=720;
  const target=new THREE.WebGLRenderTarget(w,h,{depthBuffer:true});
  target.texture.colorSpace=renderer.outputColorSpace;
  const lens=new THREE.PerspectiveCamera(selfie?86:54,w/h,.035,120);
  lens.position.copy(position).addScaledVector(direction,.085);
  lens.lookAt(lens.position.clone().add(direction));lens.updateMatrixWorld();
  const previous=renderer.getRenderTarget(),viewport=renderer.getViewport(new THREE.Vector4()),scissor=renderer.getScissor(new THREE.Vector4()),scissorTest=renderer.getScissorTest();
  const wallStates=walls.map(w=>[w.group,w.group.visible]);
  const background=scene.background,overlayStates=[];
  scene.traverse(o=>{if(o.userData.gameOverlay)overlayStates.push([o,o.visible]);});
  try{
   for(const w of walls)w.group.visible=true;
   for(const [object] of overlayStates)object.visible=false;
   // The interactive canvas normally has a transparent CSS background.
   // JPEG has no alpha, so without an opaque sky those pixels turn black.
   scene.background=new THREE.Color(readConfig().indoor?0xdbe4ec:0xb8dcf8);
   renderer.setRenderTarget(target);renderer.setScissorTest(false);
   renderer.render(scene,lens);
   const pixels=new Uint8Array(w*h*4);renderer.readRenderTargetPixels(target,0,0,w,h,pixels);
   const canvas=document.createElement('canvas');canvas.width=w;canvas.height=h;
   const ctx=canvas.getContext('2d');const image=ctx.createImageData(w,h);
   for(let y=0;y<h;y++)image.data.set(pixels.subarray((h-y-1)*w*4,(h-y)*w*4),y*w*4);
   ctx.putImageData(image,0,0);return canvas.toDataURL('image/jpeg',.84);
  }finally{
   renderer.setRenderTarget(previous);renderer.setViewport(viewport);renderer.setScissor(scissor);renderer.setScissorTest(scissorTest);
   scene.background=background;overlayStates.forEach(([object,visible])=>object.visible=visible);
   wallStates.forEach(([group,visible])=>group.visible=visible);target.dispose();
  }
 }
 if(play)ballGame=createCourtBalls({stage,root,scene,camera,orbit,request,reduce,onScore:swayNet,onHoopContact:impactHoop,players,courtId,phonePhoto});
 rebuild();status.textContent=play?'Потяните игрока к мячу · касание выбранного игрока переключает ведение и бросок · коснитесь площадки для поворота':'Интерактивный предпросмотр';
 const setView=progress=>{
  const p=Math.max(0,Math.min(1,progress));
  viewPolar=THREE.MathUtils.lerp(startPolar,Math.PI/2-(compact?20:10)*Math.PI/180,p);
  request();
 };
 const setColor=(name,value)=>{
  const material=colorMaterials[name];
  if(material && /^#[0-9a-f]{6}$/i.test(value)){material.color.set(value);if(name==='surfaceColor'&&readConfig().indoor&&!readConfig().lights)material.color.multiplyScalar(.85);request();}
 };
 const inspect=()=>{
  const benches=[],windows=[],wallPanels=[],banners=[],entrances=[];let outdoorLights=0,boards=0;
  model?.traverse(o=>{
   if(o.userData.entrance)entrances.push({wall:o.name,...o.userData.entrance});
   if(o.name==='bench-seat')benches.push({length:o.userData.orientation==='short'?o.geometry.parameters.depth:o.geometry.parameters.width,x:o.position.x,z:o.position.z,orientation:o.userData.orientation});
   if(o.name==='window-pane')windows.push({wall:o.parent.name,top:o.position.y+o.geometry.parameters.height/2,opacity:o.material.opacity,transparent:o.material.transparent});
   if(o.name==='wall-panel')wallPanels.push({wall:o.parent.name,bottom:o.position.y-o.geometry.parameters.height/2,top:o.position.y+o.geometry.parameters.height/2,color:'#'+o.material.color.getHexString()});
   if(o.name==='court-banner')banners.push({wall:o.parent.name,width:o.geometry.parameters.width,height:o.geometry.parameters.height,textureVersion:o.material.map.version,transparent:o.material.transparent,depthWrite:o.material.depthWrite});
   if(o.name==='outdoor-light')outdoorLights++;
   if(o.name==='backboard')boards++;
  });
  return {cameraHeight:camera.top-camera.bottom,azimuth:orbit.getAzimuthalAngle(),floorUnlit:colorMaterials.surfaceColor?.isMeshBasicMaterial===true,markingSegments:model?.children.filter(o=>[colorMaterials.lineColor,colorMaterials.threePointColor,colorMaterials.keyLineColor,colorMaterials.innerMarkingColor].includes(o.material)).reduce((n,o)=>n+(o.userData.markingSegments||1),0)||0,benches,windows,wallPanels,banners,entrances,outdoorLights,boards,lighting:[hemi.intensity,sun.intensity,fill.intensity],hasTexture:!!colorMaterials.surfaceColor?.map};
 };
 return {rebuild, request, dispose, setView, setColor, inspect, inspectBall:()=>ballGame?.inspect(),inspectBalls:()=>ballGame?.inspectAll(),inspectPlayers:()=>ballGame?.inspectPlayers(),inspectNets:()=>hoopNets.map(n=>n?{type:n.mesh?(n.chain?'metal':'rope'):null,moving:n.age!==null||n.active,age:n.age,rimDrop:3.05-n.ring.position.y,displacement:n.mesh?Math.max(...n.mesh.geometry.attributes.position.array.map((x,i)=>Math.abs(x-n.rest[i]))):0}:null), getColor:name=>colorMaterials[name]?.color.getHexString(), getModelId:()=>model?.uuid};
 }
 return null;
}
