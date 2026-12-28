import {courtAccentLights} from './court-accent-lights.js';
import {addInformationTable} from './court-statistic.js';
import {addCourtLeaflets} from './court-leaflets.js';
import {drawEventBanner} from './court-event-banner.js';
import {batchCourtBoxes} from './court-graphics.js';
import {setPortalView,createRoomLighting} from './court-room-light.js';
import {createAdjacentArea} from './court-adjacent-area.js';
import {seatTypeFor,rollLength,seatColorFor,createMatRoll,chairLayout} from './court-seating.js';
import {addProtectionNets} from './court-protection-net.js';
import {isLockerType,lockerKey,lockerObservable,completeDoorSwing} from './court-lockers.js';
import {photoProfile,createPhotoGate,flipPhotoRows,encodePhotoCanvas} from './court-photo.js';
import {createFramePacer,createPracticePacer,graphicsProfile,createPerfStats,courtContextOptions,DEFAULT_GRAPHICS_MODE} from './court-performance.js';
import {createCourtDiagnostics,createGpuTimer} from './court-diagnostics.js';
import {replayClips} from './court-replay-clips.js';
import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';
import { materials } from './court-materials.js';
import { createCourtBalls } from './court-ball-game.js';
import {lockerBenchLayout,layoutWallOpenings,freeWallCenter} from './court-wall-layout.js';

// Geometry adapted from preview/1245-venue-court-scene (7486f0bb).
export function mountCourtScene(root, readConfig, isPinned, {compact=false,play=false,players=[],courtId=null,networkEnabled=false,replayOnly=false,recording=null,phone=false,loop=false}={}) {
 const stage = root.querySelector('[data-stage]');
 const status = root.querySelector('[data-scene-status]');
 const fallback = root.querySelector('[data-fallback]');
 const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
 const mobile=matchMedia('(pointer: coarse)').matches;
 const perfKey='mskba:court:graphics:v1';
 let quality=DEFAULT_GRAPHICS_MODE,showPerf=false;
 try{const saved=JSON.parse(localStorage.getItem(perfKey)||'{}');if(['auto','eco','medium','high','max'].includes(saved.mode))quality=saved.mode;showPerf=saved.show===true;}catch{}
 const graphicsExperiment=play&&!replayOnly&&root.dataset.courtLocalExperiment==='1';
 let profile=graphicsProfile(quality,mobile,graphicsExperiment),adaptiveScale=1,slowSamples=0,goodSamples=0,lastAdapt=0;
 const pacer=createFramePacer(),stats=createPerfStats(),diagnostics=createCourtDiagnostics();
 let gpuTimer=null,lastDiagnosticSample=-Infinity;
 const photoGate=createPhotoGate();let photoTarget=null,photoPixels=null,photoCanvas=null,photoContext=null,photoImage=null;
 const perfLabel=document.createElement('output');
 perfLabel.className='court-perf-label';perfLabel.hidden=!play||!showPerf;
 if(play)stage.append(perfLabel);
 const contextFor=mode=>courtContextOptions(mode,mobile,graphicsExperiment,play);
 const initialContext=contextFor(quality);
 let settingsSaved=true;
 function contextState(){
  const target=contextFor(quality);
  return {
   settingsSaved,
   requestedPowerPreference:initialContext.powerPreference,
   targetPowerPreference:target.powerPreference,
   requestedAntialias:initialContext.antialias,
   targetAntialias:target.antialias,
   restartRequired:initialContext.antialias!==target.antialias||initialContext.powerPreference!==target.powerPreference
  };
 }
 let renderer;
 try { renderer = new THREE.WebGLRenderer({...initialContext,alpha:true}); } catch { status.textContent='3D недоступно на этом устройстве'; }
 if (renderer) {
 renderer.setPixelRatio(1); // fit() sizes the drawing buffer in physical pixels.
 renderer.shadowMap.enabled=profile.shadows??true; renderer.shadowMap.type=THREE.PCFSoftShadowMap;
 if(play)renderer.shadowMap.autoUpdate=false;
 renderer.outputColorSpace=THREE.SRGBColorSpace;
 renderer.toneMapping=THREE.ACESFilmicToneMapping; renderer.toneMappingExposure=1.25;
 renderer.domElement.tabIndex=0;
 renderer.domElement.setAttribute('aria-label','Интерактивная модель площадки. Стрелки поворачивают модель.');
 renderer.domElement.style.touchAction='pan-y';
 stage.prepend(renderer.domElement);
 const scene = new THREE.Scene();
 const accents=courtAccentLights(scene);
 const outdoorSky=new THREE.Color(0xb8dcf8);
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
 sun.position.set(-15,28,12); sun.castShadow=profile.shadows??true;
 Object.assign(sun.shadow.camera,{left:-30,right:30,top:30,bottom:-30,near:1,far:90});
 sun.shadow.mapSize.set(1024,1024); sun.shadow.normalBias=.035; scene.add(sun);
 const fill=new THREE.DirectionalLight(0xbad7ff,.9); fill.position.set(12,9,-14); scene.add(fill);
 const platform=new THREE.Group(); scene.add(platform);
 let ballGame=null,albumViewing=false,albumClose=null;
 let hoopNets=[],courtDoors=[],ceilingGroup=null,roomGroups=[],portalViews=[],scoreboardDisplay=null;
 let staticBatches={sourceBoxes:0,batches:0,savedCalls:0};
 const roomFrustum=new THREE.Frustum(),roomMatrix=new THREE.Matrix4();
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
  hoop.age=0;hoop.dx=THREE.MathUtils.clamp(velocity.x*.034,-.22,.22);hoop.dz=THREE.MathUtils.clamp(velocity.z*.034,-.22,.22);
  hoop.speed=Math.max(2,Math.abs(velocity.y));
  hoop.power=THREE.MathUtils.clamp(Math.abs(velocity.y)/6,.7,1.45);
  if(kind==='dunk')impactHoop(index,9,'dunk',velocity);
  else impactHoop(index,Math.abs(velocity.y)*.28,'rim',velocity);
  request();
 };
 const ropeMatrix=new THREE.Object3D(),ropeA=new THREE.Vector3(),ropeB=new THREE.Vector3(),ropeAxis=new THREE.Vector3(0,1,0),ropeDelta=new THREE.Vector3();
 const updateRope=hoop=>{
  if(!hoop.rope)return;
  const attr=hoop.mesh.geometry.attributes.position;
  for(let i=0;i<attr.count;i+=2){
   ropeA.fromBufferAttribute(attr,i);ropeB.fromBufferAttribute(attr,i+1);ropeDelta.subVectors(ropeB,ropeA);
   const length=ropeDelta.length();
   ropeMatrix.position.copy(ropeA).addScaledVector(ropeDelta,.5);
   ropeMatrix.quaternion.setFromUnitVectors(ropeAxis,ropeDelta.normalize());
   ropeMatrix.scale.set(1,length,1);ropeMatrix.updateMatrix();
   hoop.rope.setMatrixAt(i/2,ropeMatrix.matrix);
  }
  hoop.rope.instanceMatrix.needsUpdate=true;
 };
 const updateNets=dt=>{
  let active=false;
  for(const hoop of hoopNets){
   if(!hoop)continue;
   const kg=reduce||hoop.training?0:ballGame?.rimLoad?.(hoop.x)||0;
   const load=THREE.MathUtils.clamp((kg-45)/105,0,1);
   if(kg)hoop.active=true;
   if(graphicsExperiment&&!hoop.active&&!hoop.dirty&&hoop.age===null)continue;
   if(hoop.active){
    let remaining=Math.min(.15,dt/1000);
    while(remaining>1e-7){
     const step=Math.min(1/240,remaining);remaining-=step;
     hoop.load=Math.max(0,hoop.load-step);
     const target=kg?-.15-.095*load:hoop.load>0?-.22:0;
     const tilt=kg?-THREE.MathUtils.degToRad(hoop.floor?2+3*load:1+2*load):0;
     hoop.boardV+=((tilt-hoop.tilt)*180-hoop.boardV*13)*step;
     hoop.tilt=THREE.MathUtils.clamp(hoop.tilt+hoop.boardV*step,-THREE.MathUtils.degToRad(hoop.floor?5:3),.035);
     hoop.v+=((target-hoop.angle)*360-hoop.v*13)*step;
     hoop.angle=THREE.MathUtils.clamp(hoop.angle+hoop.v*step,-.27,.065);
    }
    if(!kg&&!hoop.load&&Math.abs(hoop.angle)<.00025&&Math.abs(hoop.v)<.005&&Math.abs(hoop.tilt)<.0001&&Math.abs(hoop.boardV)<.002){
     hoop.angle=hoop.v=hoop.tilt=hoop.boardV=0;hoop.active=false;
    }
    hoop.rig.rotation.z=hoop.tilt*hoop.inside;
   }
   const a=hoop.angle,rotation=a*hoop.inside;
   const c=Math.cos(rotation),s=Math.sin(rotation);
   // Ring centre moves along the hinge arc, not vertically through its mounting.
   hoop.ring.position.set(hoop.pivot+(hoop.x-hoop.pivot)*c,3.05+(hoop.x-hoop.pivot)*s,0);
   hoop.ring.quaternion.copy(hoop.base).premultiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0,0,1),rotation));
   hoop.arm.rotation.z=rotation;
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
      // The ball reaches the narrow lower opening shortly after crossing the rim.
      const arrival=(3.05-rest[j+1])/(hoop.speed||6);
      const burst=Math.exp(-Math.pow((t-arrival)/.045,2));
      const flare=(.055*burst+.018*wave)*weight*(hoop.chain?.65:1);
      const px=rest[j]+weight*hoop.dx*wave+x/.105*flare;
      const py=rest[j+1]-weight*(.145*burst+.07*wave)*(hoop.chain?.55:1);
      const pz=z+weight*hoop.dz*wave+z/.105*flare;
      attr.setXYZ(i,hoop.pivot+(px-hoop.pivot)*c-(py-3.05)*s,3.05+(px-hoop.pivot)*s+(py-3.05)*c,pz);
     }
     attr.needsUpdate=true;updateRope(hoop);
    }
    if(t>=2.1)hoop.age=null;
   }
   hoop.dirty=hoop.active||hoop.age!==null;
   if(hoop.dirty)active=true;
  }
  return active;
 };
 let tickLid=null,model=null, walls=[], frame=0, visible=true, disposed=false, animUntil=0;
 let bufferWidth=0,bufferHeight=0,bounds=null;
 const getPerformance=()=>({mode:quality,show:showPerf,...contextState(),...stats.snapshot,scale:adaptiveScale,buffer:[bufferWidth,bufferHeight],diagnosticsRunning:diagnostics.enabled});
 const practice=createPracticePacer();
 let frameReasons={};
 const diagnosticReport=()=>({...diagnostics.report(),frameReasons:{...frameReasons},...contextState(),quality,buffer:[bufferWidth,bufferHeight],targetFps:profile.fps||null,gpuAvailable:gpuTimer?.available??false});
 let lastReport=null;
 function controlDiagnostics(action){
  if(action==='start'){frameReasons={};gpuTimer?.dispose();diagnostics.start();gpuTimer=createGpuTimer(renderer.getContext(),ms=>diagnostics.gpu(ms));lastDiagnosticSample=-Infinity;lastReport=null;request();return true;}
  if(action==='stop'){if(diagnostics.enabled){diagnostics.stop();lastReport=diagnosticReport();gpuTimer?.dispose();gpuTimer=null;}return lastReport;}
  return lastReport??(diagnostics.enabled?diagnosticReport():null);
 }
 function setPerformance(mode,show=showPerf){
  if(!['auto','eco','medium','high','max'].includes(mode))return false;
  accents.configure(mode,model,play);
  ballGame?.setFaceMode(mode);
  practice.reset();quality=mode;showPerf=!!show;profile=graphicsProfile(mode,mobile,graphicsExperiment);adaptiveScale=1;slowSamples=goodSamples=0;pacer.reset();stats.reset();
  if(graphicsExperiment){
   renderer.shadowMap.enabled=sun.castShadow=profile.shadows;renderer.shadowMap.needsUpdate=true;
   // Anisotropy is mutable; MSAA belongs to the WebGL context created at page load.
   for(const texture of [...textures.values(),...bannerTextures]){
    const next=Math.min(profile.anisotropy,renderer.capabilities.getMaxAnisotropy());
    if(texture.anisotropy!==next){texture.anisotropy=next;texture.needsUpdate=true;}
   }
  }
  perfLabel.hidden=!showPerf||!play;
  try{localStorage.setItem(perfKey,JSON.stringify({mode:quality,show:showPerf}));settingsSaved=true;}catch{settingsSaved=false;}
  request();return true;
 }
 const boundsCenter=new THREE.Vector3(),cameraCenter=new THREE.Vector3();
 const mat=(color,roughness=.7,metalness=0)=>new THREE.MeshStandardMaterial({color,roughness,metalness});
 // Painted markings are matte color swatches, not reflective flooring.
 const markingMat=color=>new THREE.MeshBasicMaterial({color,toneMapped:false});
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),m); a.position.set(x,y,z); a.castShadow=true;a.receiveShadow=true;a.userData.staticBoxCandidate=true;g.add(a);return a;};
 // One hinged leaf per configured opening. Its geometry and collision
 // share the same local coordinate system, including mirrored walls.
 const addDoor=(group,opening,sign,bottomMat,topMat,split,fenceMat=null,frameMat=null)=>{
  if(!opening)return;
  const w=opening.right-opening.left,h=opening.height,thickness=fenceMat?.055:.10;
  const pivot=new THREE.Group();pivot.name='court-door';pivot.position.x=opening.left;group.add(pivot);
  const absent=opening.hasDoor===false;
  pivot.userData.doorLeaf={width:w,height:h,thickness,sign,swingSign:sign,open:absent,target:absent,progress:absent?1:0,handleTime:1,absent};
  const panel=(lo,hi,material)=>{if(hi-lo>.005)addBox(pivot,w-.016,hi-lo,thickness,w/2,(hi+lo)/2,0,material);};
  if(!absent&&fenceMat){
   if(opening.doorColor){fenceMat=fenceMat.clone();fenceMat.color.set(opening.doorColor);frameMat=frameMat.clone();frameMat.color.set(opening.doorColor);}
   const points=[];
   for(let x=.12;x<w;x+=.16)points.push(x,.05,0,x,h-.05,0);
   for(let y=.12;y<h;y+=.16)points.push(.035,y,0,w-.035,y,0);
   const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(points,3));
   pivot.add(new THREE.LineSegments(geo,fenceMat));
   for(const x of [.025,w-.025])addBox(pivot,.05,h,.055,x,h/2,0,frameMat);
   for(const y of [.025,h-.025])addBox(pivot,w,.05,.055,w/2,y,0,frameMat);
  }else if(!absent){
   const leafMat=bottomMat.clone();if(opening.doorColor)leafMat.color.set(opening.doorColor);else leafMat.color.multiplyScalar(.90);
   panel(.008,h-.008,leafMat);
  }
  const signConfig=opening.sign;
  if(signConfig&&['icon','text','both','hours'].includes(signConfig.mode)){
   const canvas=document.createElement('canvas');canvas.width=768;canvas.height=512;
   const ctx=canvas.getContext('2d');
   if(ctx){
    ctx.fillStyle='#f6f7f9';ctx.fillRect(0,0,768,512);
    ctx.strokeStyle='#253344';ctx.lineWidth=12;ctx.strokeRect(12,12,744,488);
    ctx.fillStyle='#253344';ctx.textAlign='center';ctx.textBaseline='middle';
    const icon={entrance:'↪',exit:'↗',passage:'↔',men:'♂',women:'♀',locker:'▤',toilet:'WC',storage:'▣',schedule:'▦',info:'ⓘ'}[signConfig.icon]||'ⓘ';
    const hours=signConfig.mode==='hours';
    const iconOnly=signConfig.mode==='icon',withIcon=!hours&&signConfig.mode!=='text';
    if(withIcon){ctx.font='bold '+(iconOnly?270:116)+'px sans-serif';ctx.fillText(icon,384,iconOnly?256:92);}
    if(!iconOnly){
     const content=hours?(signConfig.text||'График работы\nЗаполняется автоматически'):String(signConfig.text||'');
     const maxFont=Math.max(12,Math.min(72,Number(signConfig.fontSize)||28))*2;
     const font=hours?Math.min(maxFont,Math.floor(410/(Math.max(1,content.split('\n').length)*1.14))):maxFont;
     ctx.font='600 '+font+'px sans-serif';
     const lines=[];
     for(const paragraph of content.split(/\n/)){
      let line='';
      for(const word of paragraph.split(/\s+/)){
       const next=line?line+' '+word:word;
       if(line&&ctx.measureText(next).width>680){lines.push(line);line=word;}else line=next;
      }
      lines.push(line);
     }
     const start=withIcon?180:32,step=font*1.14,max=Math.max(1,Math.floor((480-start)/step));
     const shown=lines.slice(0,max);
     if(lines.length>max)shown[max-1]=shown[max-1]+'…';
     shown.forEach((line,i)=>ctx.fillText(line,384,start+(480-start-shown.length*step)/2+(i+.5)*step,680));
    }
    const texture=new THREE.CanvasTexture(canvas);texture.colorSpace=THREE.SRGBColorSpace;bannerTextures.add(texture);
    const material=new THREE.MeshBasicMaterial({map:texture,toneMapped:false});
    const width=Math.min(w*.82,.78),height=width*2/3,y=Math.min(h-height/2-.06,h*.76);
    for(const face of [-1,1]){
     const plate=new THREE.Mesh(new THREE.PlaneGeometry(width,height),material);plate.name='door-sign';plate.position.set(absent?w+width/2+.12:w/2,absent?Math.min(h,1.65):y,face*(absent?.10:thickness/2+.009));plate.rotation.y=face<0?Math.PI:0;pivot.add(plate);
    }
   }
  }
  if(absent)return;
  const handleMat=mat(0x9ca6ad,.28,.8),hx=Math.max(w*.65,w-.14),hy=Math.min(1.05,h*.6);
  const handle=new THREE.Group();handle.name='door-handle';handle.position.set(hx,hy,0);pivot.add(handle);
  for(const z of [-1,1]){
   addBox(pivot,.075,.105,.025,hx,hy,z*(thickness/2+.012),handleMat);
   addBox(handle,.035,.035,.07,0,0,z*(thickness/2+.035),handleMat);
   addBox(handle,Math.min(.13,w*.3),.028,.028,-Math.min(.065,w*.15),0,z*(thickness/2+.07),handleMat);
  }
  courtDoors.push(pivot);
 };
 const updateDoors=dt=>{
  let active=false;
  for(const pivot of courtDoors){
   const d=pivot.userData.doorLeaf,step=dt/1000;
   if(graphicsExperiment&&d.handleTime===1&&d.progress===(d.target?1:0))continue;
   d.handleTime=Math.min(1,d.handleTime+(reduce?1:step/.30));
   pivot.getObjectByName('door-handle').rotation.z=Math.sin(Math.PI*d.handleTime)*Math.PI/4;
   if(d.handleTime>=.35){
    const target=d.target?1:0;
    let next=!target&&d.closeSpeed&&!reduce?Math.max(0,d.progress-step*d.closeSpeed):
     THREE.MathUtils.lerp(d.progress,target,reduce?1:Math.min(1,step*9));
    if(Math.abs(next-target)<.002)next=target;
    const angle=(d.swingSign??d.sign)*next*Math.PI/2;
    if(next!==d.progress&&ballGame?.doorBlocked(pivot,angle)){
     if(d.handleTime<1)active=true;
     continue;
    }
    d.progress=next;pivot.rotation.y=angle;
    if(!next||target)d.closeSpeed=0;
    d.open=d.progress>.90;
    if(completeDoorSwing(d))active=true;
    pivot.updateWorldMatrix(true,true);
   }
   if(d.handleTime<1||d.progress!==(d.target?1:0))active=true;
  }
  return active;
 };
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
 const clear=()=>{if(!model)return;platform.remove(model);const gs=new Set(),ms=new Set(Object.values(colorMaterials));colorMaterials={};model.traverse(o=>{if(o.geometry)gs.add(o.geometry);if(o.material)ms.add(o.material);if(o.isInstancedMesh)o.dispose();});gs.forEach(g=>g.dispose());ms.forEach(m=>m.dispose());bannerTextures.forEach(t=>t.dispose());bannerTextures.clear();walls=[];};
 const textures=new Map();
 const pendingSceneAssets=new Set();let firstRender=false,resolveReady;
 const ready=new Promise(resolve=>{resolveReady=resolve;});
 const trackAsset=()=>{const token={};pendingSceneAssets.add(token);return ()=>{pendingSceneAssets.delete(token);request();};};
 function checkReady(){
  if(!firstRender||pendingSceneAssets.size||!resolveReady)return;
  if(play&&root.hasAttribute('data-court-game-id')&&(!root.classList.contains('is-expanded')||ballGame?.assetsLoading))return;
  const resolve=resolveReady;resolveReady=null;resolve();
 }
 const textureFor=(id,L,W)=>{
  const spec=materials[id]||materials.other;
  let texture=textures.get(spec.id);
  if(!texture){const done=trackAsset();texture=new THREE.TextureLoader().load(spec.url,()=>{done();request();},undefined,()=>{done();status.textContent='Не удалось загрузить текстуру '+id;});texture.colorSpace=THREE.SRGBColorSpace;texture.wrapS=texture.wrapT=THREE.RepeatWrapping;texture.magFilter=THREE.LinearFilter;texture.minFilter=THREE.LinearMipmapLinearFilter;texture.anisotropy=Math.min(profile.anisotropy??16,renderer.capabilities.getMaxAnisotropy());textures.set(spec.id,texture);}
  texture.repeat.set((L+.5)/spec.repeat_m[0],(W+.5)/spec.repeat_m[1]);
  return texture;
 };
 const bar=(g,a,b,width,m)=>{const p=new THREE.Vector3(...a),q=new THREE.Vector3(...b),v=q.clone().sub(p);const mesh=addBox(g,width,v.length(),width,...p.add(q).multiplyScalar(.5).toArray(),m);mesh.quaternion.setFromUnitVectors(new THREE.Vector3(0,1,0),v.normalize());return mesh;};
 const disk=(g,x,z,r,m)=>{const mesh=new THREE.Mesh(new THREE.CircleGeometry(r,64),m);mesh.rotation.x=-Math.PI/2;mesh.position.set(x,.002,z);mesh.receiveShadow=true;g.add(mesh);};
 const surfaces={rubber:[0x365f68,0xd78b50],parquet:[0xc79561,0xaf6939],sports_pvc:[0x557ca0,0x446585],asphalt:[0x515b61,0x6a7378],concrete:[0x8d999c,0x6a7d85],acrylic:[0x4c7663,0xc17b4b],rubber_crumb:[0x80584c,0xb47552],other:[0x617580,0x9b775e]};
 // Keep the drawing buffer stable during scroll. Only a genuine width change
 // reallocates it, and that resize is immediately followed by render in the same RAF.
 const gl=renderer.getContext();
 const diagnosticFrustum=new THREE.Frustum(),diagnosticMatrix=new THREE.Matrix4(),diagnosticSphere=new THREE.Sphere(new THREE.Vector3(),1);
 const maxBufferSide=Math.min(renderer.capabilities.maxTextureSize,gl.getParameter(gl.MAX_RENDERBUFFER_SIZE),4096);
 const fit=(w=Math.max(1,stage.clientWidth),h=Math.max(1,stage.clientHeight))=>{
  if(!bounds)return;

  // Match the actual stage, including fullscreen. Cap physical pixels, not CSS width.
  const dpr=Math.min(window.devicePixelRatio||1,play?profile.dpr:2);
  const maxSide=maxBufferSide;
  const scale=Math.min(dpr,maxSide/w,maxSide/h,Math.sqrt((play?profile.pixels:6000000)/(w*h)))*(play?adaptiveScale:1);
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
 const request=()=>{if(!frame&&!disposed&&visible&&!document.hidden&&!albumViewing)frame=requestAnimationFrame(draw);};
 const inputEvents=new AbortController();
 function wakePractice(){
  if(quality==='eco'&&practice.wake()){pacer.reset();request();}
 }
 if(graphicsExperiment){
  const flags={capture:true,passive:true,signal:inputEvents.signal};
  for(const name of ['pointerdown','pointermove','pointerup','pointercancel','wheel','click'])root.addEventListener(name,wakePractice,flags);
  for(const name of ['keydown','keyup'])window.addEventListener(name,wakePractice,flags);
 }
 function suspendFrame(){
  practice.reset();
  if(frame){cancelAnimationFrame(frame);frame=0;}
  lastTime=0;pacer.reset();stats.reset();ballGame?.resetPerformanceClock();if(diagnostics.enabled){gpuTimer?.dispose();}
 }
 function updateScoreboard(){
  if(!scoreboardDisplay)return;
  const {ctx,texture}=scoreboardDisplay;
  const score=ballGame?.scoreboardState?.()??{own:0,rival:0,mode:'ЗАЛ'};
  const key=JSON.stringify(score);if(scoreboardDisplay.key===key)return;scoreboardDisplay.key=key;
  ctx.fillStyle='#10141a';ctx.fillRect(0,0,768,384);
  ctx.strokeStyle='#5e6570';ctx.lineWidth=7;ctx.strokeRect(7,7,754,370);
  ctx.textAlign='center';ctx.textBaseline='middle';
  ctx.font='600 35px sans-serif';ctx.fillStyle='#c9d0d5';ctx.fillText(score.mode,384,44,700);
  ctx.font='600 33px sans-serif';ctx.fillText('ХОЗЯЕВА',204,108);ctx.fillText('ГОСТИ',564,108);
  ctx.fillStyle='#ff613c';ctx.font='bold 176px monospace';ctx.fillText(String(score.own).padStart(2,'0'),204,236,300);
  ctx.fillStyle='#ffc45c';ctx.fillText(String(score.rival).padStart(2,'0'),564,236,300);
  ctx.fillStyle='#7d8790';ctx.font='600 64px monospace';ctx.fillText(':',384,222);
  texture.needsUpdate=true;
 }
 function draw(t){frame=0;if(!visible||disposed||document.hidden||albumViewing)return;
  const idle=graphicsExperiment&&quality==='eco'&&practice.resting;
  if((play||compact)&&!pacer.accept(t,play?(idle?15:profile.fps):30)){request();return;}
  diagnostics.beginFrame();const frameMark=diagnostics.begin();
  if(camera.zoom!==1&&!root.classList.contains("is-expanded"))resetZoom();
  const auto=camera.zoom===1&&!ballGame?.perspective&&isPinned()&&!reduce&&!interacting&&!hovering&&!focused&&!ballGame?.active()&&!ballGame?.touched()&&t>=touchResume;
  const elapsed=lastTime?t-lastTime:0;
  const physicsDt=Math.min(100,elapsed);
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
  const doorMoving=updateDoors(physicsDt);
  diagnostics.end('scenePrepMs',frameMark);
  const simStart=performance.now();
  accents.tick(physicsDt/1000);

  const playing=ballGame?.update(physicsDt,{width,height});
  const lidMoving=tickLid?.(physicsDt/1000);
  updateScoreboard();
  const simCost=performance.now()-simStart;
  const netMark=diagnostics.begin();const flexing=model?.userData.updateProtection?.(physicsDt);const netMoving=updateNets(physicsDt)||flexing;diagnostics.end('netsMs',netMark);
  const drawStart=performance.now();
  const viewCamera=ballGame?.camera(width,height)??camera;
  const immersive=!!ballGame?.perspective;
  if(ceilingGroup)ceilingGroup.visible=immersive;
  for(const entry of portalViews)if(setPortalView(entry,immersive))renderer.shadowMap.needsUpdate=true;
  const observedLockers=new Set();
  if(immersive&&roomGroups.length&&root.dataset.courtLocalExperiment==='1'){
   viewCamera.updateMatrixWorld();
   roomMatrix.multiplyMatrices(viewCamera.projectionMatrix,viewCamera.matrixWorldInverse);
   roomFrustum.setFromProjectionMatrix(roomMatrix);
   for(const room of roomGroups){
    room.visible=lockerObservable(room,roomFrustum,ballGame?.viewerFeet,immersive);
    if(room.visible&&room.userData.lockerRoom)observedLockers.add(room.userData.lockerRoom.key);
   }
  }else for(const room of roomGroups)room.visible=immersive;
  ballGame?.observeLockers(observedLockers);
  if(immersive&&!ceilingGroup)scene.background=outdoorSky;
  else scene.background=null;
  const poseMark=diagnostics.begin();ballGame?.present(viewCamera,{mode:quality,height:bufferHeight,enabled:graphicsExperiment});diagnostics.end('visiblePoseMs',poseMark);
  const mainRenderMark=diagnostics.begin();
  if(diagnostics.enabled)gpuTimer?.begin(t);
  try{renderer.render(scene,viewCamera);}finally{if(diagnostics.enabled)gpuTimer?.end();}
  diagnostics.end('mainRenderSubmitMs',mainRenderMark);
  if(diagnostics.enabled&&t-lastDiagnosticSample>=1000){
   lastDiagnosticSample=t;
   diagnosticMatrix.multiplyMatrices(viewCamera.projectionMatrix,viewCamera.matrixWorldInverse);
   diagnosticFrustum.setFromProjectionMatrix(diagnosticMatrix);
   const info=renderer.info,renderInfo=info.render;
   diagnostics.sample({...(ballGame?.diagnosticsSample(diagnosticFrustum,diagnosticSphere)??{}),effectiveFpsLimit:idle?15:profile.fps,staticSourceBoxes:staticBatches.sourceBoxes,staticBatches:staticBatches.batches,staticSavedCalls:staticBatches.savedCalls,antialias:!!renderer.getContext().getContextAttributes()?.antialias,shadows:renderer.shadowMap.enabled,anisotropy:profile.anisotropy??16,drawCalls:renderInfo.calls,triangles:renderInfo.triangles,lines:renderInfo.lines,points:renderInfo.points,geometries:info.memory.geometries,textures:info.memory.textures,programs:info.programs?.length??0,bufferWidth,bufferHeight,pixels:bufferWidth*bufferHeight,scale:adaptiveScale,actorStepsPerFrame:ballGame?.performanceCounters.actorSteps??0,actorCallsPerFrame:ballGame?.performanceCounters.actorCalls??0,ballCallsPerFrame:ballGame?.performanceCounters.ballCalls??0});
  }
  firstRender=true;checkReady();
  if(resolveReady&&root.classList.contains('is-expanded'))request();
  const drawCost=performance.now()-drawStart;
  if(play){
   stats.record(elapsed,simCost,drawCost,ballGame?.performanceCounters);
   if(quality==='auto'&&elapsed>0&&t-lastAdapt>=1000){
    lastAdapt=t;const sample=stats.snapshot,budget=1000/profile.fps;
    if(sample.fps>0&&sample.fps<profile.fps*.84){slowSamples++;goodSamples=0;}
    else if(sample.fps>=profile.fps*.97&&sample.simulationMs+sample.renderMs<budget*.55){goodSamples++;slowSamples=0;}
    else{slowSamples=goodSamples=0;}
    if(slowSamples>=2){adaptiveScale=Math.max(.65,adaptiveScale*.85);slowSamples=0;}
    if(goodSamples>=6){adaptiveScale=Math.min(1,adaptiveScale*1.1);goodSamples=0;}
   }
   if(showPerf){
    const sample=stats.snapshot;
    const label=sample.fps+' FPS · CPU '+(sample.simulationMs+sample.renderMs).toFixed(1)+' мс · '+bufferWidth+'×'+bufferHeight+' · '+sample.actorSteps+' Гц';
    if(perfLabel.textContent!==label)perfLabel.textContent=label;
   }
  }
  if(graphicsExperiment&&(quality==='eco'||diagnostics.enabled)){
   const state=ballGame?.frameActivity()??'quiet';
   const cameraMoving=interacting||changing||fade||auto;
   const active=lidMoving||cameraMoving||doorMoving||netMoving||state==='action'||state==='game'||state==='session';
   if(quality==='eco'){
    practice.observe(t,active);
    if(idle!==practice.resting){pacer.reset();pacer.accept(t,practice.resting?15:profile.fps);}
   }
   if(diagnostics.enabled){
    const reason=doorMoving?'door':netMoving?'net':auto?'auto':cameraMoving?'camera':state;
    frameReasons[reason]=(frameReasons[reason]??0)+1;
    if(idle)frameReasons.idleFrames=(frameReasons.idleFrames??0)+1;
   }
  }
  diagnostics.frame(elapsed);
  fallback.hidden=true;
  if(lidMoving||playing||doorMoving||netMoving||changing||fade||auto||(isPinned()&&!reduce&&t<touchResume))request();else{lastTime=0;pacer.reset();}
 }
 function rebuild(){
  const cfg=readConfig();
  if(!cfg.valid)return;
  clear(); hoopNets=[];courtDoors=[];ceilingGroup=null;roomGroups=[];portalViews=[];scoreboardDisplay=null; model=new THREE.Group();platform.add(model);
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
    texture.anisotropy=Math.min(profile.anisotropy??16,renderer.capabilities.getMaxAnisotropy());
    texture.minFilter=THREE.LinearMipmapLinearFilter;texture.magFilter=THREE.LinearFilter;
    bannerTextures.add(texture);
    const mesh=new THREE.Mesh(new THREE.PlaneGeometry(span,span),new THREE.MeshBasicMaterial({map:texture,transparent:true,depthWrite:false,alphaTest:.005,toneMapped:false}));
    mesh.rotation.x=-Math.PI/2;mesh.position.y=.003;mesh.renderOrder=-1;mesh.name='court-center-logo';model.add(mesh);
    if(logo.url){
     const img=new Image(),done=trackAsset();img.addEventListener('load',done,{once:true});img.addEventListener('error',done,{once:true});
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
  const buildBasket=(model,edge,side,hoopX,ft,keyW,radius,mount,training=false,wallInside=0)=>{
   const inside=-side;
   const colliderStart=model.children.length;
   const stand=edge+side*.37, boardX=hoopX+side*.42;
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
   const boardStart=model.children.length;
   addBox(model,.08,1.05,1.8,boardX,3.58,0,glass).name='backboard';
   // Shooter's target: 59 x 45 cm outline, facing the playing area.
   const targetX=boardX-side*.044;
   for(const y of [3.10,3.50])addBox(model,.006,.05,.59,targetX,y,0,backboardTarget).name='backboard-target';
   for(const z of [-.27,.27])addBox(model,.006,.35,.05,targetX,3.30,z,backboardTarget).name='backboard-target';
   for(const zz of [-.9,.9])addBox(model,.1,1.08,.04,boardX,3.58,zz,metal);
   for(const yy of [3.05,4.11])addBox(model,.1,.04,1.8,boardX,yy,0,metal);
   for(const object of model.children.slice(colliderStart))if(object.geometry?.type==='BoxGeometry'&&object.name!=='backboard-target')object.userData.ballCollider=true;
   const ring=new THREE.Mesh(new THREE.TorusGeometry(.23,.025,10,40),orange);ring.userData.ballRim=true;ring.userData.ballScoring={freeThrowX:ft,keyHalfWidth:keyW/2,threePointRadius:radius,inside:training?wallInside:inside,sideHoop:training};ring.rotation.x=Math.PI/2;ring.position.set(hoopX,3.05,0);ring.castShadow=true;model.add(ring);
   // The mounting plate reaches the backboard face; the moving arm and
   // ring share the breakaway hinge, so no visible gap appears on impact.
   const hingeX=hoopX+side*.36;
   const plate=addBox(model,.045,.18,.27,boardX-side*.052,3.05,0,orange);
   plate.name='rim-mount';plate.userData.ballCollider=true;
   const arm=new THREE.Group();arm.name='rim-bracket';arm.position.set(hingeX,3.05,0);model.add(arm);
   const bracket=addBox(arm,.15,.075,.16,-side*.065,-.012,0,orange);
   bracket.name='rim-bracket';bracket.userData.ballCollider=true;
   const hoop={ring,arm,base:ring.quaternion.clone(),x:hoopX,pivot:hingeX,inside,angle:0,v:0,load:0,active:false,dirty:false,mesh:null,age:null,dx:0,dz:0,power:1};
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
       const y=3.012-j*.074,r=.222-j*.028;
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
     // Alternating knots form diamonds rather than straight full-length cords.
     const rows=[.23,.20,.153,.115,.105],count=16,step=Math.PI*2/count;
     const knot=(row,i)=>{const a=(i+(row%2)*.5)*step,r=rows[row];return [hoopX+Math.cos(a)*r,3.05-row*.37/(rows.length-1),Math.sin(a)*r];};
     for(let row=0;row<rows.length-1;row++)for(let i=0;i<count;i++){
      p.push(...knot(row,i),...knot(row+1,i),...knot(row,i),...knot(row+1,i+(row%2?1:-1)));
     }
     for(let i=0;i<count;i++)p.push(...knot(rows.length-1,i),...knot(rows.length-1,i+1));
    }
    const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(p,3));
    if(chain)geo.setAttribute('color',new THREE.Float32BufferAttribute(colors,3));
    const mesh=new THREE.LineSegments(geo,nmat);geo.attributes.position.setUsage(THREE.DynamicDrawUsage);
    mesh.name='basket-net';mesh.userData.netType=chain?'metal':'rope';model.add(mesh);
    Object.assign(hoop,{mesh,rest:geo.attributes.position.array.slice(),chain});
    if(!chain){
     // 4.5 mm radius = 9 mm cord, 1.5× the 6 mm nominal rope.
     nmat.visible=false;
     const rope=new THREE.InstancedMesh(new THREE.CylinderGeometry(.0045,.0045,1,5),mat(0xf4f0e2,.9),p.length/6);
     rope.name='basket-net-rope';rope.frustumCulled=false;rope.instanceMatrix.setUsage(THREE.DynamicDrawUsage);
     model.add(rope);hoop.rope=rope;updateRope(hoop);
    }
   }
   // The glass, target, plate, hinged bracket and net share the board pivot.
   const rig=new THREE.Group(),assembly=new THREE.Group();
   rig.position.set(boardX,3.05,0);assembly.position.copy(rig.position).negate();
   for(const part of model.children.slice(boardStart)){
    if(part.userData.ballCollider)part.userData.flexBoard=true;
    assembly.add(part);
   }
   rig.add(assembly);model.add(rig);
   Object.assign(hoop,{rig,training,tilt:0,boardV:0,floor:!indoor||!['wall','ceiling'].includes(mount)});
  };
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
   buildBasket(model,edge,side,hoopX,ft,keyW,radius,cfg.mount);
  }
  if(indoor)for(const sign of [1,-1]){
   const setting=cfg.sideHoops?.['long_'+(sign===1?1:2)];
   const count=Number(setting?.count);if(![2,3].includes(count))continue;
   for(let i=0;i<count;i++){
    const custom=setting.positions?.[i];
    const p=custom==null||custom===''?(i+.5)/count:THREE.MathUtils.clamp(Number(custom)/100,0,1);
    const group=new THREE.Group();group.name='side-hoop';group.position.x=-sign*(p-.5)*Math.max(0,L-1.8);
    group.rotation.y=-sign*Math.PI/2;model.add(group);
    const edge=W/2,hoopX=edge-Math.min(1.575,W*.2);
    buildBasket(group,edge,1,hoopX,edge-Math.min(5.8,W*.42),keyW,6.75,'wall',true,-sign);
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
  const openingsFor=(wallId,len,height,sign)=>{
   const candidates=[...(cfg.entrance?[{...cfg.entrance,primary:true,type:cfg.entrance.type||'exit'}]:[]),...(indoor?cfg.passages||[]:[])];
   return layoutWallOpenings(candidates.filter(source=>source.wall===wallId&&source.type!=='none'),len,height,sign);
  };
  const makeEntryBackdrop=(portal,e)=>{
    if(!['exit','passage'].includes(e.type))return null;
    const backdrop=createAdjacentArea(e,e.adjacent,indoor);
    if(!backdrop)return null;
    const wall=portal.parent;
    backdrop.position.copy(wall.position);backdrop.rotation.copy(wall.rotation);model.add(backdrop);
    return backdrop;
  };
 const makeRoom=(wall,opening,sign,portal)=>{
   const width=opening.roomWidth,depth=opening.roomDepth,mid=(opening.left+opening.right)/2;
   const height=Math.max(2.45,opening.height+.12);
   const room=new THREE.Group();room.name='court-interior';room.userData.room=true;room.position.copy(wall.position);room.rotation.copy(wall.rotation);model.add(room);roomGroups.push(room);
   room.userData.roomOpening=opening;room.courtPortal=portal;
   if(isLockerType(opening.type)){
    const key=lockerKey(wall.name,opening);room.userData.lockerRoom={...opening,key};room.courtPortal=portal;portal.userData.lockerKey=key;
   }
   const finish=mat(0xe4e3de),floorMat=mat(0xc9ccca),furniture=mat(0xa6a9ae),wood=mat(0x9f7753);
   const add=(w,h,d,x,y,z,material,obstacle=true)=>{
    const mesh=addBox(room,w,h,d,x,y,sign*z,material);mesh.userData.ballCollider=true;mesh.userData.bodyWall=obstacle;return mesh;
   };
   add(width,.12,depth,mid,-.06,depth/2,floorMat,false);
   add(width,height,.14,mid,height/2,depth-.07,finish);
   for(const side of [-1,1])add(.14,height,depth,mid+side*(width/2-.07),height/2,depth/2,finish);
   const roof=add(width,.12,depth,mid,height+.06,depth/2,finish,false);roof.castShadow=false;
   const light=add(.85,.045,.30,mid,height-.05,depth*.5,new THREE.MeshBasicMaterial({color:0xfff8e6}),false);light.castShadow=false;
   if(opening.type.startsWith('locker_')){
    const count=Math.max(1,Math.floor((width-.25)/.53));
    for(let i=0;i<count;i++){
     const px=mid+(i-(count-1)/2)*.53;
     add(.49,1.77,.45,px,.90,depth-.32,furniture).userData.lockerFurniture=true;
     add(.025,.12,.028,px+.16,1.04,depth-.56,mat(0x343b40),false);
    }
    if(width>=2.1)for(const side of [-1,1]){
     const px=mid+side*(width/2-.38);
     const bench=lockerBenchLayout(opening);
     const seat=add(.42,.12,bench.length,px,.48,bench.center,wood);seat.userData.lockerFurniture=true;seat.userData.lockerSeat=true;
     for(const z of [bench.start+.125,bench.start+bench.length-.125])add(.12,.42,.12,px,.21,z,furniture).userData.lockerFurniture=true;
    }
   }else if(opening.type==='toilet'){
    const white=mat(0xfafafa,.3);
    add(.36,.40,.48,mid,.20,depth-.74,white);
    const bowl=new THREE.Mesh(new THREE.SphereGeometry(.28,18,12),white);bowl.scale.set(.79,.43,1.2);bowl.position.set(mid,.44,sign*(depth-.76));room.add(bowl);
    add(.45,.48,.18,mid,.69,depth-.24,white);
    add(.48,.16,.40,mid+width*.29,.83,depth-1.6,white);
    add(.12,.75,.12,mid+width*.29,.375,depth-1.6,furniture);
   }else{
    for(let level=0;level<4;level++){
     add(width-.5,.07,.45,mid,.25+level*.53,depth-.36,furniture);
     if(level<3)for(const side of [-1,1])add(.42,.34,.32,mid+side*.37,.45+level*.53,depth-.37,wood);
    }
   }
   // The front face of the room uses the same local light as its other
   // surfaces, without covering the actual doorway or adding colliders.
   const lining=(l,r,b,t)=>{if(r-l>.005&&t-b>.005){const m=addBox(room,r-l,t-b,.012,(l+r)/2,(b+t)/2,sign*.096,finish);m.castShadow=false;}};
   lining(mid-width/2,opening.left,0,height);lining(opening.right,mid+width/2,0,height);lining(opening.left,opening.right,opening.height,height);
   // Mount the switch on the inside side wall, clear of the door swing.
   const sx=mid+width/2-.155,sy=Math.min(1.25,height-.25),sd=Math.min(1.1,depth*.45);
   const plate=addBox(room,.035,.15,.11,sx,sy,sign*sd,new THREE.MeshBasicMaterial({color:0xbfc4c6}));
   plate.name='room-light-switch';plate.castShadow=false;plate.userData.staticBoxCandidate=false;
   const lever=addBox(room,.025,.075,.05,sx-.027,sy,sign*sd,new THREE.MeshBasicMaterial({color:0xefe9d9}));
   lever.name='room-light-toggle';lever.castShadow=false;lever.userData.staticBoxCandidate=false;
   portal.roomLighting=createRoomLighting(room,opening,light,plate,lever);
   room.visible=false;
  };
  if(indoor){
   const frameM=mat(0x647b85), pane=new THREE.MeshStandardMaterial({color:0x9ec3d0,roughness:.22,metalness:.1,transparent:true,opacity:.76,depthWrite:false});
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const group=new THREE.Group();model.add(group);const len=axis==='x'?W+1:L+1;const pos=(axis==='x'?x:z)+.65;
    if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    const wallId=(axis==='z'?'long_':'end_')+(sign===1?'1':'2');
    group.name=wallId;
    const openings=openingsFor(wallId,len,ceiling,sign);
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
      if(hi<=lo)return;
      let cursor=left;
      for(const aperture of openings){
       if(lo>=aperture.height||right<=aperture.left||left>=aperture.right)continue;
       piece(cursor,Math.min(right,aperture.left),lo,hi,material);
       piece(Math.max(left,aperture.left),Math.min(right,aperture.right),Math.max(lo,aperture.height),hi,material);
       cursor=Math.max(cursor,aperture.right);
      }
      piece(cursor,right,lo,hi,material);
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
      if(openings.some(o=>o.height>bottom&&left<o.right&&right>o.left)){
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
    const obstacles=openings.map(o=>({left:o.left,right:o.right,bottom:0,top:o.height}));
    const scoreboard=cfg.scoreboard;
    if(scoreboard?.wall===wallId){
     const available=hasWindows?windowBottom:ceiling;
     const sw=Math.min(len-.1,Math.max(.3,scoreboard.width)),sh=Math.min(available,Math.max(.2,scoreboard.height));
     const bottom=THREE.MathUtils.clamp(scoreboard.bottom,0,Math.max(0,available-sh));
     const desired=-sign*(THREE.MathUtils.clamp(scoreboard.position,0,100)/100-.5)*(len-sw-.1);
     const sx=freeWallCenter(len-.1,sw,bottom,sh,desired,obstacles);
     if(sx!==null&&sh>0){
      const canvas=document.createElement('canvas');canvas.width=768;canvas.height=384;
      const ctx=canvas.getContext('2d');
      if(ctx){
       const texture=new THREE.CanvasTexture(canvas);texture.colorSpace=THREE.SRGBColorSpace;bannerTextures.add(texture);
       const housing=addBox(group,sw,sh,.12,sx,bottom+sh/2,-sign*.17,mat(0x171b21,.5));housing.name='court-scoreboard-case';
       const screen=new THREE.Mesh(new THREE.PlaneGeometry(sw*.96,sh*.94),new THREE.MeshBasicMaterial({map:texture,toneMapped:false}));
       screen.name='court-scoreboard';screen.position.set(sx,bottom+sh/2,-sign*.24);screen.rotation.y=sign===1?Math.PI:0;group.add(screen);
       scoreboardDisplay={ctx,texture,key:null};updateScoreboard();
       obstacles.push({left:sx-sw/2,right:sx+sw/2,bottom,top:bottom+sh});
      }
     }
    }
    const banner=cfg.banner;
    if(banner?.wall===wallId){
     const available=hasWindows?windowBottom:ceiling;
     const bw=Math.min(len-.1,Math.max(.1,banner.width||.1)),bh=Math.min(available,Math.max(.1,banner.height||.1));
     const explicit=banner.bottom!==null&&banner.bottom!==undefined;
     let bottom=explicit?THREE.MathUtils.clamp(Number(banner.bottom),0,Math.max(0,available-bh)):Math.max(0,(available-bh)/2);
     let bannerX=freeWallCenter(len-.1,bw,bottom,bh,0,obstacles);
     if(!explicit&&bannerX===null){
      for(const top of [...new Set(obstacles.map(o=>o.top))].sort((a,b)=>a-b)){
       if(top+bh>available)continue;
       const candidate=freeWallCenter(len-.1,bw,top,bh,0,obstacles);
       if(candidate!==null){bottom=top;bannerX=candidate;break;}
      }
     }
     const bannerY=bottom+bh/2;
     if(bw>0&&bh>0&&bannerX!==null){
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
       }else if(banner.mode==='event'){
        drawEventBanner(ctx,cw,ch,banner.event,banner.textColor,banner.hasMore);
       }else if(banner.url){
        const img=new Image(),done=trackAsset();img.addEventListener('load',done,{once:true});img.addEventListener('error',done,{once:true});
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
       mesh.name='court-banner';if(banner.mode==='event')mesh.userData.eventBanner=banner.event?.id??null;group.add(mesh);
      }
     }
    }
    if(cfg.wallPads)for(let a=-len/2+.6;a<len/2-.3;a+=1.2){if(!openings.some(o=>a+.575>o.left&&a-.575<o.right))addBox(group,1.15,1.65,.24,a,.9,-sign*.10,mat(0x426b91));}
    group.traverse(o=>{if(o.geometry?.type==='BoxGeometry')o.userData.ballCollider=true;});
    for(const aperture of openings){
     const portal=new THREE.Group();portal.name=wallId;portal.userData.entrance=aperture;group.add(portal);
     addDoor(portal,aperture,sign,bottomMat,topMat,split);
     // A flat dark opening, at the rear face of the wall, instead of an
     // external corridor or room. Keep the actual leaf and signs in front.
     const cover=new THREE.Mesh(new THREE.PlaneGeometry(aperture.right-aperture.left,aperture.height),new THREE.MeshBasicMaterial({color:0x15181c,side:THREE.DoubleSide,toneMapped:false}));
     cover.name='court-overview-aperture';cover.position.set((aperture.left+aperture.right)/2,aperture.height/2,sign*.089);group.add(cover);
     if(aperture.roomWidth)makeRoom(group,aperture,sign,portal);
     const backdrop=aperture.roomWidth?null:makeEntryBackdrop(portal,aperture);
      const entry={portal,cover,keepCover:!aperture.roomWidth&&!backdrop,backdrop,
       showOverview:!!backdrop?.userData.adjacentOverview};
     portalViews.push(entry);setPortalView(entry,false);
    }
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  } else if(fence){
   const meshMat=new THREE.LineBasicMaterial({color:0x7d969c,transparent:true,opacity:.45});
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const len=axis==='x'?W:L, pos=(axis==='x'?x:z)+.65; const group=new THREE.Group();model.add(group);if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    const wallId=(axis==='z'?'long_':'end_')+(sign===1?'1':'2');
    group.name=wallId;
    const opening=openingsFor(wallId,len,2.6,sign)[0];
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
    addDoor(group,opening,sign,null,null,0,meshMat,metal);
    if(opening){
     const backdrop=createAdjacentArea(opening,opening.adjacent,false);
     if(backdrop){
      backdrop.position.copy(group.position);backdrop.rotation.copy(group.rotation);model.add(backdrop);
      const entry={portal:null,cover:null,backdrop,showOverview:!!backdrop.userData.adjacentOverview};
      portalViews.push(entry);setPortalView(entry,false);
     }
    }
    // Outdoor fence gates are real openings in every view.
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  }
  if(lights&&!indoor){const lamp=mat(0xfff4d0,.3);lamp.emissive.set(0xffdca0);lamp.emissiveIntensity=.65;for(const s of [-1,1])for(const a of [-1,1]){addBox(model,.12,5.2,.12,a*x*.8,2.6,s*(z+.55),metal).name='outdoor-light-pole';addBox(model,.65,.2,.3,a*x*.8,5.15,s*(z+.55),lamp).name='outdoor-light';}}
  if(indoor){
   ceilingGroup=new THREE.Group();ceilingGroup.name='court-ceiling';model.add(ceilingGroup);
   const roof=addBox(ceilingGroup,L+1.3,.12,W+1.3,0,ceiling+.06,0,mat(0xd6d9db));
   roof.castShadow=false;roof.userData.ballCollider=true;
   if(lights){
    const fixture=mat(0xd9dfe5,.45);
    const lit=new THREE.MeshBasicMaterial({color:0xfff8e6});
    const rows=Math.max(2,Math.min(6,Math.ceil(L/5)));
    for(let i=0;i<rows;i++)for(const side of [-1,1]){
     const px=(i+.5)*L/rows-L/2,pz=side*W*.25;
     const housing=addBox(ceilingGroup,1.3,.12,.32,px,ceiling-.08,pz,fixture);housing.castShadow=false;
     const panel=addBox(ceilingGroup,1.2,.025,.27,px,ceiling-.15,pz,lit);panel.castShadow=false;
    }
   }
   ceilingGroup.visible=false;
  }
  if(bench){
   const materials=new Map();
   const seatingMaterials=type=>{
    if(!materials.has(type)){
     const color=seatColorFor(cfg,type);
     const wood=mat(color,.65),frame=mat(cfg.seatColorMode==='single'?color:(cfg.seatFrameColor||(type==='chair'?'#171717':'#b9c0c5')),.4,.3);
     if(type==='roll'){wood.vertexColors=true;frame.dispose();}
     materials.set(type,{wood,frame});
    }
    return materials.get(type);
   };
   const position=cfg.benchPosition||'long';
   const seat=(cx,cz,length,short,type=seatTypeFor(cfg),available=length,setting={})=>{
    const chair=type==='chair',{wood,frame}=seatingMaterials(type);
    // Keep room for shoulders and arms above the existing bench.
    if(indoor||fence){
     const clearance=indoor&&cfg.wallPads?.34:.18;
     if(short)cx-=Math.sign(cx)*clearance;else cz-=Math.sign(cz)*clearance;
    }
    if(type==='roll'){
     const roll=createMatRoll(rollLength(W,available),short,wood);
     roll.position.set(cx,.26,cz);model.add(roll);return;
    }
    const colliderStart=model.children.length;
    if(chair){
     const inward=short?-Math.sign(cx):-Math.sign(cz);
     for(const offset of chairLayout(setting,available)){
      const px=cx+(short?0:offset),pz=cz+(short?offset:0);
      const seat=addBox(model,.44,.065,.44,px,.46,pz,wood);
      seat.name='bench-seat';seat.userData.orientation=short?'short':'long';seat.userData.chair=true;
      for(const a of [-1,1])for(const b of [-1,1])addBox(model,.035,.43,.035,px+a*.17,.215,pz+b*.17,frame);
      for(const a of [-1,1]){
       addBox(model,.035,.39,.035,px+(short?-inward*.19:a*.17),.66,pz+(short?a*.17:-inward*.19),frame);
      }
      addBox(model,short?.055:.44,.25,short?.44:.055,px+(short?-inward*.19:0),.78,pz+(short?0:-inward*.19),wood);
     }
     for(const object of model.children.slice(colliderStart))object.userData.ballCollider=true;
     return;
    }
    const mesh=addBox(model,short?.42:length,.12,short?length:.42,cx,.49,cz,wood);
    mesh.name='bench-seat';mesh.userData.orientation=short?'short':'long';
    const supports=Math.max(2,Math.ceil(length/1.8)+1);
    for(let i=0;i<supports;i++){
     const offset=-length/2+.18+(length-.36)*i/(supports-1);
     addBox(model,short?.32:.10,.43,short?.10:.32,cx+(short?0:offset),.215,cz+(short?offset:0),frame);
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
     for(const offset of offsets)seat(short?sign*(x+.39):offset,short?offset:sign*(z+.39),length,short,seatTypeFor(cfg,side),Math.max(.4,short?W/2-.6:span/(count===2?2:1)-.4),setting);
    }
   }else if(position==='long'||position==='both'){
    const length=Math.max(.4,Math.min(W*.75,(half?L:L/2)-.4));
    for(const cx of (half?[0]:[-L/4,L/4]))seat(cx,z+.39,length,false,seatTypeFor(cfg),Math.max(.4,(half?L:L/2)-.4));
   }
   if(!cfg.benchSides&&(/^short_end_[12]_(left|right)$/.test(position))){
    const side=position.includes('_1_')?1:-1;
    const cz=(position.endsWith('_left')?-side:side)*W/4;
    seat(side*(x+.39),cz,Math.max(.4,Math.min(W*.35,W/2-.6)),true,seatTypeFor(cfg),Math.max(.4,W/2-.6));
   }
   if(!cfg.benchSides&&(/^short_end_[12]$/.test(position))){
    const side=position==='short_end_1'?1:-1;
    const length=Math.max(.4,Math.min(W*.35,W/2-.6));
    for(const cz of [-W/4,W/4])seat(side*(x+.39),cz,length,true,seatTypeFor(cfg),Math.max(.4,W/2-.6));
   }
   if(!cfg.benchSides&&(position==='short'||position==='both')){
    // Keep the central hoop support clear: a bench to each side of the hoop.
    const length=Math.max(.4,Math.min(W*.35,W/2-.6));
    for(const side of (half?[1]:[-1,1]))for(const cz of [-W/4,W/4])seat(side*(x+.39),cz,length,true,seatTypeFor(cfg),Math.max(.4,W/2-.6));
   }
  }
  addProtectionNets(model,cfg,ceiling);
  const informationTable=addInformationTable(model,cfg,addBox,mat);
  tickLid=informationTable?.getObjectByName('court-desk-laptop')?.tickLid;
  accents.configure(quality,model,play);
  addCourtLeaflets(informationTable,cfg,bannerTextures);
  model.updateMatrixWorld(true);
  const box=new THREE.Box3();
  for(const child of model.children){
   if(!child.userData.room)box.expandByObject(child);
   else if(child.userData.adjacentOverview===true)for(const part of child.children)if(part.name!=='adjacent-street-sky')box.expandByObject(part);
  }
  bounds=box.getSize(new THREE.Vector3());
  box.getCenter(boundsCenter);
  ballGame?.rebuild(cfg,model);
  staticBatches=graphicsExperiment?batchCourtBoxes([model,...walls.map(w=>w.group),...roomGroups,ceilingGroup,...model.children.filter(o=>o.name==='side-hoop')]):{sourceBoxes:0,batches:0,savedCalls:0};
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
 const io=new IntersectionObserver(entries=>{visible=entries[0].isIntersecting;if(visible)request();else suspendFrame();});io.observe(root);
 const onVisibility=()=>{if(document.hidden)suspendFrame();else request();};
 document.addEventListener('visibilitychange',onVisibility);
 const dispose=()=>{if(disposed)return;accents.dispose();inputEvents.abort();albumClose?.();removeEventListener('pagehide',onPageHide);document.removeEventListener('visibilitychange',onVisibility);gpuTimer?.dispose();diagnostics.stop();photoGate.dispose();if(!photoGate.busy)releasePhotoResources();perfLabel.remove();stage.removeEventListener("wheel",wheel);ballGame?.dispose();textures.forEach(t=>t.dispose());disposed=true;cancelAnimationFrame(frame);ro.disconnect();io.disconnect();orbit.dispose();clear();renderer.dispose();};
 const onPageHide=e=>{if(!e.persisted)dispose();};addEventListener('pagehide',onPageHide,{once:true});
 renderer.domElement.addEventListener('webglcontextlost',e=>{e.preventDefault();status.textContent='3D временно недоступно';fallback.hidden=false;renderer.domElement.hidden=true;dispose();});
 // One shared render target and readback buffer per scene, resized only
 // between captures. No separate renderer or continuously active phone camera.
 const photoLens=new THREE.PerspectiveCamera(54,3/4,.035,120);
 const photoViewport=new THREE.Vector4(),photoScissor=new THREE.Vector4(),photoLook=new THREE.Vector3();
 const photoIndoorSky=new THREE.Color(0xdbe4ec),photoOutdoorSky=new THREE.Color(0xb8dcf8);
 function releasePhotoResources(){
  photoTarget?.dispose();photoTarget=photoPixels=photoCanvas=photoContext=photoImage=null;
 }
 function preparePhoto(w,h){
  if(!photoTarget){photoTarget=new THREE.WebGLRenderTarget(w,h,{depthBuffer:true});photoTarget.texture.colorSpace=renderer.outputColorSpace;}
  else if(photoTarget.width!==w||photoTarget.height!==h)photoTarget.setSize(w,h);
  if(!photoPixels||photoPixels.length!==w*h*4)photoPixels=new Uint8Array(w*h*4);
  if(!photoCanvas){photoCanvas=document.createElement('canvas');photoContext=photoCanvas.getContext('2d',{alpha:false});}
  if(!photoImage||photoImage.width!==w||photoImage.height!==h){
   photoCanvas.width=w;photoCanvas.height=h;photoImage=photoContext.createImageData(w,h);
  }
 }
 function phonePhoto({position,direction,selfie=false}){
  const {width:w,height:h,interval}=photoProfile(quality);
  if(!phonePhoto.canCapture())return null;
  const pending=photoGate.run(interval,async()=>{
   const started=diagnostics.begin(),session=diagnostics.session;
   let renderMs=0,submitMs=0,readWaitMs=0,canvasMs=0,encodeWaitMs=0,success=false;
   const now=()=>performance.now();
   try{
    const submitStart=now();preparePhoto(w,h);
    photoLens.aspect=w/h;photoLens.fov=selfie?86:54;photoLens.updateProjectionMatrix();
    photoLens.position.copy(position).addScaledVector(direction,.085);
    photoLens.lookAt(photoLook.copy(photoLens.position).add(direction));photoLens.updateMatrixWorld();
    const previous=renderer.getRenderTarget(),viewport=renderer.getViewport(photoViewport),scissor=renderer.getScissor(photoScissor),scissorTest=renderer.getScissorTest();
    const visibility=[],background=scene.background;
    const show=(o,value)=>{if(o&&o.visible!==value){visibility.push([o,o.visible]);o.visible=value;}};
    let readback,readStart,restoreActors=()=>{};
    try{
     restoreActors=ballGame?.preparePhoto(photoLens)??restoreActors;
     for(const wall of walls)show(wall.group,true);
     show(ceilingGroup,true);for(const room of roomGroups)show(room,true);
     for(const entry of portalViews){show(entry.portal,true);show(entry.cover,!entry.backdrop&&!!entry.keepCover);show(entry.backdrop,true);show(entry.backdrop?.getObjectByName('adjacent-street-sky'),true);}
     scene.traverse(o=>{if(o.userData.gameOverlay)show(o,false);});
     scene.background=readConfig().indoor?photoIndoorSky:photoOutdoorSky;
     renderer.setRenderTarget(photoTarget);renderer.setScissorTest(false);
     const renderStart=now();renderer.render(scene,photoLens);renderMs=now()-renderStart;
     readStart=now();
     readback=renderer.readRenderTargetPixelsAsync(photoTarget,0,0,w,h,photoPixels);
    }finally{
     renderer.setRenderTarget(previous);renderer.setViewport(viewport);renderer.setScissor(scissor);renderer.setScissorTest(scissorTest);
     scene.background=background;for(let i=visibility.length-1;i>=0;i--){const [o,value]=visibility[i];o.visible=value;}restoreActors();
    }
    submitMs=now()-submitStart;
    const pixels=await readback;readWaitMs=now()-readStart;
    if(disposed||!pixels)return null;
    const canvasStart=now();flipPhotoRows(pixels,photoImage.data,w,h);photoContext.putImageData(photoImage,0,0);canvasMs=now()-canvasStart;
    const encodeStart=now();const blob=await encodePhotoCanvas(photoCanvas);encodeWaitMs=now()-encodeStart;
    if(disposed)return null;
    success=true;return blob;
   }finally{
    if(started!==null&&session===diagnostics.session)diagnostics.photo(success,{photoTotalMs:now()-started,photoRenderSubmitMs:renderMs,photoSubmitCpuMs:submitMs,photoReadbackWaitMs:readWaitMs,photoCanvasCpuMs:canvasMs,photoEncodeWaitMs:encodeWaitMs});
   }
  });
  return pending?.finally(()=>{if(disposed)releasePhotoResources();})??null;
 }
 phonePhoto.shutter=accents.shutter;
 phonePhoto.canCapture=()=>!disposed&&visible&&!document.hidden&&!albumViewing&&typeof renderer.readRenderTargetPixelsAsync==='function'&&photoGate.canStart(photoProfile(quality).interval);
 function openReplay(recording,phoneView,clips=null){
  if(albumViewing||!recording?.frames?.length)return;
  albumViewing=true;suspendFrame();
  const overlay=document.createElement('section');overlay.className='court-replay-overlay';overlay.setAttribute('role','dialog');overlay.setAttribute('aria-modal','true');overlay.setAttribute('aria-label',clips?'Шортсы':phoneView?'Запись с телефона':'Повтор активности');if(clips)overlay.classList.add('court-shorts-overlay');
  const top=document.createElement('div');top.className='court-replay-header';
  const label=document.createElement('strong');label.textContent=phoneView?'Запись с телефона':'Общий ракурс';
  const close=document.createElement('button');close.type='button';close.className='app-court-live-button';close.textContent='×';close.setAttribute('aria-label','Закрыть повтор');top.append(label,close);
  const modelRoot=document.createElement('figure');modelRoot.className='app-venue-court-scene court-replay-model';
  const viewport=document.createElement('div');viewport.dataset.stage='';viewport.className='app-venue-court-scene__stage';
  const placeholder=document.createElement('span');placeholder.dataset.fallback='';placeholder.textContent='Загрузка повтора…';viewport.append(placeholder);
  const info=document.createElement('span');info.dataset.sceneStatus='';info.hidden=true;modelRoot.append(viewport,info);
  const controls=document.createElement('div');controls.className='court-replay-controls';
  const pause=document.createElement('button');pause.type='button';pause.className='app-court-live-button';pause.textContent='Пауза';
  const slider=document.createElement('input');slider.type='range';slider.min='0';slider.max=String(recording.frames.at(-1).t-recording.frames[0].t);slider.step='50';slider.value='0';slider.setAttribute('aria-label','Позиция записи');
  const elapsed=document.createElement('span');elapsed.textContent='0:00';controls.append(pause,slider,elapsed);
  overlay.append(top,modelRoot,controls);stage.append(overlay);
  let player=null,clipIndex=0;
  function showClip(index){
   clipIndex=index;
   const source=clips?{...recording,frames:clips[index].frames}:recording;
   if(clips)label.textContent='Шортсы '+(index+1)+' / '+clips.length+' · '+(clips[index].selfie?'Селфи':'Игра');
   slider.max=String(source.frames.at(-1).t-source.frames[0].t);slider.value='0';
   if(player)player.setRecording(source,{phone:phoneView,loop:!!clips});
   else player=mountCourtScene(modelRoot,readConfig,()=>false,{compact:true,play:true,courtId,replayOnly:true,recording:source,phone:phoneView,loop:!!clips});
   player?.setView(1);
   if(clips){prev.disabled=index===0;next.disabled=index===clips.length-1;}
  }
  const prev=document.createElement('button'),next=document.createElement('button');
  if(!clips){
   const available=replayClips(recording);
   if(available.length){
    const shorts=document.createElement('button');shorts.type='button';shorts.className='app-court-live-button court-shorts-open';
    shorts.textContent='Шортсы · '+available.length;
    shorts.addEventListener('click',()=>{albumClose?.();openReplay(recording,true,available);});
    top.insertBefore(shorts,close);
   }
  }

  if(clips){
   for(const [button,text,delta] of [[prev,'↑',-1],[next,'↓',1]]){
    button.type='button';button.className='app-court-live-button court-shorts-nav';button.textContent=text;button.setAttribute('aria-label',delta<0?'Предыдущий клип':'Следующий клип');
    button.addEventListener('click',()=>go(delta));top.insertBefore(button,close);
   }
   let start=null;
   modelRoot.addEventListener('pointerdown',e=>{start={x:e.clientX,y:e.clientY,id:e.pointerId};modelRoot.setPointerCapture?.(e.pointerId);});
   modelRoot.addEventListener('pointercancel',()=>start=null);
   modelRoot.addEventListener('pointerup',e=>{if(!start||start.id!==e.pointerId)return;const dx=e.clientX-start.x,dy=e.clientY-start.y;start=null;if(Math.max(Math.abs(dx),Math.abs(dy))>45)go((Math.abs(dy)>Math.abs(dx)?dy:dx)<0?1:-1);});
  }
  function go(delta){const n=clipIndex+delta;if(clips&&n>=0&&n<clips.length)showClip(n);}
  showClip(0);
  let uiFrame=0;
  const onEscape=e=>{if(e.key==='Escape'){e.preventDefault();e.stopImmediatePropagation();albumClose?.();}else if(clips&&['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(e.key)&&e.target!==slider){e.preventDefault();e.stopImmediatePropagation();go(['ArrowDown','ArrowRight'].includes(e.key)?1:-1);}};
  function updateControls(){
   if(!albumViewing)return;
   if(player){
    const t=player.replayTime??0;slider.value=String(t);
    const seconds=Math.floor(t/1000);elapsed.textContent=Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
    pause.textContent=player.replayPaused?'Продолжить':'Пауза';
   }
   uiFrame=requestAnimationFrame(updateControls);
  }
  albumClose=()=>{
   albumViewing=false;cancelAnimationFrame(uiFrame);window.removeEventListener('keydown',onEscape,true);
   player?.dispose();overlay.remove();albumClose=null;lastTime=0;pacer.reset();request();
  };
  close.addEventListener('click',albumClose);
  pause.addEventListener('click',()=>{if(player){if(player.replayPaused&&player.replayTime>=Number(slider.max))player.replaySeek(0);player.replayPause(!player.replayPaused);}});
  slider.addEventListener('input',()=>player?.replaySeek(Number(slider.value)));
  window.addEventListener('keydown',onEscape,true);close.focus();player?.setView(1);updateControls();request();
 }
 if(play)ballGame=createCourtBalls({stage,root,scene,camera,orbit,request,reduce,onScore:swayNet,onHoopContact:impactHoop,players,courtId,phonePhoto,networkEnabled,replayOnly,openReplay,getPerformance,setPerformance,diagnostics,controlDiagnostics,entryReady:()=>!resolveReady});
 rebuild();if(replayOnly&&recording)ballGame?.setReplay(recording,{phone,loop});status.textContent=play?'Потяните игрока к мячу · касание выбранного игрока переключает ведение и бросок · коснитесь площадки для поворота':'Интерактивный предпросмотр';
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
  const benches=[],windows=[],wallPanels=[],banners=[],entrances=[],scoreboards=[],roomLights=[];let outdoorLights=0,boards=0;
  model?.traverse(o=>{
   if(o.userData.entrance)entrances.push({wall:o.name,...o.userData.entrance});
   if(o.roomLighting)roomLights.push({type:o.userData.entrance.type,enabled:o.roomLighting.enabled});
   if(o.name==='bench-seat')benches.push({type:o.userData.seatType??(o.userData.chair?'chair':'bench'),length:o.userData.seatLength??(o.userData.orientation==='short'?o.geometry.parameters.depth:o.geometry.parameters.width),x:o.position.x,z:o.position.z,orientation:o.userData.orientation});
   if(o.name==='window-pane')windows.push({wall:o.parent.name,top:o.position.y+o.geometry.parameters.height/2,opacity:o.material.opacity,transparent:o.material.transparent});
   if(o.name==='wall-panel')wallPanels.push({wall:o.parent.name,bottom:o.position.y-o.geometry.parameters.height/2,top:o.position.y+o.geometry.parameters.height/2,color:'#'+o.material.color.getHexString()});
   if(o.name==='court-scoreboard-case')scoreboards.push({wall:o.parent.name,bottom:o.position.y-o.geometry.parameters.height/2});
   if(o.name==='court-banner')banners.push({eventId:o.userData.eventBanner??null,wall:o.parent.name,bottom:o.position.y-o.geometry.parameters.height/2,width:o.geometry.parameters.width,height:o.geometry.parameters.height,textureVersion:o.material.map.version,transparent:o.material.transparent,depthWrite:o.material.depthWrite});
   if(o.name==='outdoor-light')outdoorLights++;
   if(o.name==='backboard')boards++;
  });
  return {leaflets:model?.children.find(o=>o.name==='court-information-table')?.courtLeaflets?.map(s=>s.item.id)??[],informationTable:model?.children.find(o=>o.name==='court-information-table')?.userData.informationTable??null,cameraHeight:camera.top-camera.bottom,azimuth:orbit.getAzimuthalAngle(),floorUnlit:colorMaterials.surfaceColor?.isMeshBasicMaterial===true,markingSegments:model?.children.filter(o=>!o.userData.staticRenderBatch&&[colorMaterials.lineColor,colorMaterials.threePointColor,colorMaterials.keyLineColor,colorMaterials.innerMarkingColor].includes(o.material)).reduce((n,o)=>n+(o.userData.markingSegments||1),0)||0,benches,windows,wallPanels,banners,entrances,roomLights,portalViews:portalViews.map(e=>({portal:!!e.portal?.visible,cover:!!e.cover?.visible,backdrop:!!e.backdrop?.visible})),scoreboards,outdoorLights,boards,lighting:[hemi.intensity,sun.intensity,fill.intensity],hasTexture:!!colorMaterials.surfaceColor?.map};
 };
 return {get guest(){return ballGame?.guest;},rebuild, request, dispose, setView, setColor,ready,syncGameView:()=>ballGame?.syncGameView(),getPerformance,setPerformance,setRecording:(source,settings)=>{ballGame?.setReplay(source,settings);request();}, get replayTime(){return ballGame?.replayTime??0;},get replayPaused(){return ballGame?.replayPaused??true;},replaySeek:t=>ballGame?.replaySeek(t),replayPause:value=>ballGame?.replayPause(value),inspect, inspectBall:()=>ballGame?.inspect(),inspectBalls:()=>ballGame?.inspectAll(),inspectPlayers:()=>ballGame?.inspectPlayers(),inspectStatistic:()=>ballGame?.inspectStatistic(),inspectNets:()=>hoopNets.map(n=>n?{type:n.mesh?(n.chain?'metal':'rope'):null,moving:n.age!==null||n.active,age:n.age,boardDegrees:THREE.MathUtils.radToDeg(n.tilt),rimDrop:3.05-n.ring.position.y,displacement:n.mesh?Math.max(...n.mesh.geometry.attributes.position.array.map((x,i)=>Math.abs(x-n.rest[i]))):0}:null), getColor:name=>colorMaterials[name]?.color.getHexString(), getModelId:()=>model?.uuid};
 }
 return null;
}
