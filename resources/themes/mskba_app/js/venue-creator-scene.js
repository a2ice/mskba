import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { materials } from './court-materials.js';

// Geometry adapted from preview/1245-venue-court-scene (7486f0bb).
export function mountCourtScene(root, readConfig, isPinned, {compact=false}={}) {
 const stage = root.querySelector('[data-stage]');
 const status = root.querySelector('[data-scene-status]');
 const fallback = root.querySelector('[data-fallback]');
 const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
 let renderer;
 try { renderer = new THREE.WebGLRenderer({antialias:true, alpha:true, powerPreference:'low-power'}); } catch { status.textContent='3D недоступно на этом устройстве'; }
 if (renderer) {
 renderer.setPixelRatio(1); // fit() sizes the drawing buffer in physical pixels.
 renderer.shadowMap.enabled=true; renderer.shadowMap.type=THREE.PCFSoftShadowMap;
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
 const shadow=new THREE.Mesh(new THREE.PlaneGeometry(90,90),new THREE.ShadowMaterial({opacity:.16}));
 shadow.rotation.x=-Math.PI/2; shadow.position.y=-1.85; shadow.receiveShadow=true; scene.add(shadow);
 let model=null, walls=[], frame=0, visible=true, disposed=false, animUntil=0;
 let bufferWidth=0,bufferHeight=0,bounds=null;
 const boundsCenter=new THREE.Vector3(),cameraCenter=new THREE.Vector3();
 const mat=(color,roughness=.7,metalness=0)=>new THREE.MeshStandardMaterial({color,roughness,metalness});
 // Painted markings are matte color swatches, not reflective flooring.
 const markingMat=color=>new THREE.MeshBasicMaterial({color,toneMapped:false});
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),m); a.position.set(x,y,z); a.castShadow=true;a.receiveShadow=true;g.add(a);return a;};
 const line=(g,points,m,width=.055)=>{for(let i=1;i<points.length;i++){const a=new THREE.Vector3(...points[i-1]),b=new THREE.Vector3(...points[i]),v=b.clone().sub(a); if(v.length()<.001)continue;const mesh=new THREE.Mesh(new THREE.BoxGeometry(v.length(),.012,width),m);mesh.position.copy(a.add(b).multiplyScalar(.5));mesh.rotation.y=-Math.atan2(v.z,v.x);g.add(mesh);}};
 const arc=(g,x,z,r,start,end,m,steps=64)=>line(g,Array.from({length:steps+1},(_,i)=>[x+Math.cos(start+(end-start)*i/steps)*r,.042,z+Math.sin(start+(end-start)*i/steps)*r]),m);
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
 const disk=(g,x,z,r,m)=>{const mesh=new THREE.Mesh(new THREE.CircleGeometry(r,64),m);mesh.rotation.x=-Math.PI/2;mesh.position.set(x,.023,z);mesh.receiveShadow=true;g.add(mesh);};
 const surfaces={rubber:[0x365f68,0xd78b50],parquet:[0xc79561,0xaf6939],sports_pvc:[0x557ca0,0x446585],asphalt:[0x515b61,0x6a7378],concrete:[0x8d999c,0x6a7d85],acrylic:[0x4c7663,0xc17b4b],rubber_crumb:[0x80584c,0xb47552],other:[0x617580,0x9b775e]};
 // Keep the drawing buffer stable during scroll. Only a genuine width change
 // reallocates it, and that resize is immediately followed by render in the same RAF.
 const gl=renderer.getContext();
 const maxBufferSide=Math.min(renderer.capabilities.maxTextureSize,gl.getParameter(gl.MAX_RENDERBUFFER_SIZE),4096);
 const fit=()=>{
  if(!bounds)return;
  const w=Math.max(1,stage.clientWidth),h=Math.max(1,stage.clientHeight);

  // Match the actual stage, including fullscreen. Cap physical pixels, not CSS width.
  const dpr=Math.min(window.devicePixelRatio||1,2);
  const maxSide=maxBufferSide;
  const scale=Math.min(dpr,maxSide/w,maxSide/h,Math.sqrt(6000000/(w*h)));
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
  const auto=isPinned()&&!reduce&&!interacting&&!hovering&&!focused&&t>=touchResume;
  const dt=lastTime?Math.min(50,t-lastTime):0;lastTime=t;
  if(auto&&dt){const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),dt*0.000075);camera.position.copy(orbit.target).add(p);}
  orbit.minPolarAngle=viewPolar; orbit.maxPolarAngle=viewPolar;
  const changing=orbit.update(); const fade=animUntil>t&&!reduce;
  if(model){model.position.y=fade?-.14*Math.pow((animUntil-t)/220,2):0;}
  // Architectural cutaway: keep only walls facing away from the viewer.
  const c=camera.position.clone().sub(orbit.target);
  for(const w of walls)w.group.visible=c.dot(w.normal)<0;
  fit();
  renderer.render(scene,camera);
  fallback.hidden=true;
  if(changing||fade||auto||(isPinned()&&!reduce&&t<touchResume))request();else lastTime=0;
 }
 function rebuild(){
  const cfg=readConfig();
  if(!cfg.valid)return;
  clear(); model=new THREE.Group();platform.add(model);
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
  colorMaterials={surfaceColor:floor,lineColor:white,keyColor:paint,centerColor:center,mountColor:metal,threePointColor:threePointLine,keyLineColor:keyLine,innerMarkingColor:innerLine};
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
    mesh.rotation.x=-Math.PI/2;mesh.position.y=.033;mesh.name='court-center-logo';model.add(mesh);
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
   if(keyMarking&&cfg.keyFill)addBox(model,keyD,.018,keyW,edge+inside*keyD/2,.012,0,paint);
   if(keyMarking)line(model,[[edge,.042,-keyW/2],[edge+inside*keyD,.042,-keyW/2],[edge+inside*keyD,.042,keyW/2],[edge,.042,keyW/2]],keyLine);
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
    for(const s of [-1,1])line(model,[[edge,.042,s*radius],[hoopX,.042,s*radius]],threePointLine);
   }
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
   for(const zz of [-.9,.9])addBox(model,.1,1.08,.04,boardX,3.58,zz,metal);
   for(const yy of [3.05,4.11])addBox(model,.1,.04,1.8,boardX,yy,0,metal);
   const ring=new THREE.Mesh(new THREE.TorusGeometry(.23,.025,10,40),orange);ring.rotation.x=Math.PI/2;ring.position.set(hoopX,3.05,0);ring.castShadow=true;model.add(ring);
   if(net){const nmat=new THREE.LineBasicMaterial({color:0xf4f0e2,transparent:true,opacity:.9});const p=[];for(let i=0;i<16;i++){const a=i*Math.PI/8,b=a+Math.PI/8;for(const q of [-1,1]){p.push(hoopX+Math.cos(a)*.23,3.05,Math.sin(a)*.23,hoopX+Math.cos(a+q*Math.PI/8)*.16,2.68,Math.sin(a+q*Math.PI/8)*.16);}p.push(hoopX+Math.cos(a)*.16,2.68,Math.sin(a)*.16,hoopX+Math.cos(b)*.16,2.68,Math.sin(b)*.16);}const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(p,3));model.add(new THREE.LineSegments(geo,nmat));}
  }
  if(marking!=="none")line(model,[[-x,.042,-z],[x,.042,-z],[x,.042,z],[-x,.042,z],[-x,.042,-z]],white,.07);
  if(!half&&marking!=="none"&&(marking==="good"||cfg.keyMarking!=null||centerCircle!=="none")){
   // Omit the middle of the halfway stripe under a painted circle, keeping its outline.
   const logoRadius=logo?.backgroundMode==='solid'?Math.min(L,W,Math.max(.1,logo.diameter))/2:0;
   const gap=Math.min(z,Math.max(centerCircle!=='none'?centerRadius:0,logoRadius));
   if(gap>0){
    line(model,[[0,.042,-z],[0,.042,-gap]],white);
    line(model,[[0,.042,gap],[0,.042,z]],white);
   }else line(model,[[0,.042,-z],[0,.042,z]],white);
   if(centerCircle!=='none')arc(model,0,0,centerRadius,0,Math.PI*2,white);
  }
  if(marking!=='none'&&['rectangle','volleyball'].includes(cfg.innerMarking)){
   const a=Math.min(x-.035,Math.max(.4,(cfg.innerMarkingLength||18)/2)),b=Math.min(z-.035,Math.max(.4,(cfg.innerMarkingWidth||9)/2)),y=.052;
   line(model,[[-a,y,-b],[a,y,-b],[a,y,b],[-a,y,b],[-a,y,-b]],innerLine);
   if(cfg.innerMarking==='volleyball'){
    for(const xx of [-a/3,0,a/3])line(model,[[xx,y,-b],[xx,y,b]],innerLine);
   }
  }
  // Position along the available span, from left to right as viewed from inside.
  const entranceFor=(wallId,len,height,sign)=>{
   if(cfg.entrance?.wall!==wallId)return null;
   const width=Math.min(Math.max(.1,len-.2),Math.max(.1,cfg.entrance.width||1.2));
   const h=Math.min(height,Math.max(.1,cfg.entrance.height||2.1));
   const p=Math.max(0,Math.min(100,Number(cfg.entrance.position)||0))/100;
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
    const hasWindows=axis==='z'&&cfg.windows;
    if(!hasWindows){
     wallBox(len,ceiling,0,ceiling/2);
    }else{
     // Window top edges sit 15% of hall height below the ceiling.
     // Build actual openings so the translucent panes have no opaque backing.
     const count=Math.max(1,Math.floor(len/4));
     const spacing=len/(count+1), width=Math.min(2.15,spacing*.7);
     const top=ceiling*.85, height=Math.min(1.5,ceiling*.25), bottom=top-height;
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
     const available=hasWindows?ceiling*.85-Math.min(1.5,ceiling*.25):ceiling;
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
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  }
  if(lights&&!indoor){const lamp=mat(0xfff4d0,.3);lamp.emissive.set(0xffdca0);lamp.emissiveIntensity=.65;for(const s of [-1,1])for(const a of [-1,1]){addBox(model,.12,5.2,.12,a*x*.8,2.6,s*(z+.55),metal).name='outdoor-light-pole';addBox(model,.65,.2,.3,a*x*.8,5.15,s*(z+.55),lamp).name='outdoor-light';}}
  if(bench){
   const wood=mat(0x9f7753,.65);
   const position=cfg.benchPosition||'long';
   const seat=(cx,cz,length,short)=>{
    const mesh=addBox(model,short?.42:length,.12,short?length:.42,cx,.49,cz,wood);
    mesh.name='bench-seat';mesh.userData.orientation=short?'short':'long';
    const supports=Math.max(2,Math.ceil(length/1.8)+1);
    for(let i=0;i<supports;i++){
     const offset=-length/2+.18+(length-.36)*i/(supports-1);
     addBox(model,short?.32:.10,.43,short?.10:.32,cx+(short?0:offset),.215,cz+(short?offset:0),metal);
    }
   };
   if(position==='long'||position==='both'){
    const length=Math.max(.4,Math.min(W*.75,(half?L:L/2)-.4));
    for(const cx of (half?[0]:[-L/4,L/4]))seat(cx,z+.39,length,false);
   }
   if(/^short_end_[12]_(left|right)$/.test(position)){
    const side=position.includes('_1_')?1:-1;
    const cz=(position.endsWith('_left')?-side:side)*W/4;
    seat(side*(x+.39),cz,Math.max(.4,Math.min(W*.35,W/2-.6)),true);
   }
   if(position==='short'||position==='both'){
    // Keep the central hoop support clear: a bench to each side of the hoop.
    const length=Math.max(.4,Math.min(W*.35,W/2-.6));
    for(const side of (half?[1]:[-1,1]))for(const cz of [-W/4,W/4])seat(side*(x+.39),cz,length,true);
   }
  }
  const box=new THREE.Box3().setFromObject(model);
  bounds=box.getSize(new THREE.Vector3());
  box.getCenter(boundsCenter);
  animUntil=performance.now()+220;request();
 }
 orbit.addEventListener('change',request);
 renderer.domElement.addEventListener('pointerenter',e=>{if(e.pointerType!=='touch')hovering=true;});
 renderer.domElement.addEventListener('pointerleave',()=>{hovering=false;request();});
 renderer.domElement.addEventListener('focus',()=>{focused=renderer.domElement.matches(':focus-visible');});
 renderer.domElement.addEventListener('blur',()=>{focused=false;request();});
 const rotate=dir=>{const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),dir*Math.PI/12);camera.position.copy(orbit.target).add(p);orbit.update();request();};
 renderer.domElement.addEventListener('keydown',e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();rotate(e.key==='ArrowLeft'?-1:1);}});
 // Touch input: allow page scrolling on vertical gestures, horizontal drag turns model.
 let touchStart=null;
 renderer.domElement.addEventListener('pointerdown',e=>{if(e.pointerType==='touch'){touchStart={x:e.clientX,y:e.clientY};interacting=true;orbit.enabled=false;}},{capture:true});
 renderer.domElement.addEventListener('pointermove',e=>{if(e.pointerType==='touch'&&touchStart){const dx=e.clientX-touchStart.x,dy=e.clientY-touchStart.y;if(Math.abs(dx)>Math.abs(dy)&&Math.abs(dx)>5){const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),-dx*.009);camera.position.copy(orbit.target).add(p);orbit.update();request();touchStart={x:e.clientX,y:e.clientY};}}});
 for(const type of ['pointerup','pointercancel','pointerleave'])renderer.domElement.addEventListener(type,e=>{if(e.pointerType==='touch')touchResume=performance.now()+900;touchStart=null;interacting=false;orbit.enabled=true;request();});
 // OrbitControls sets touch-action:none; restore vertical scrolling after construction.
 renderer.domElement.style.touchAction='pan-y';
 const ro=new ResizeObserver(request);ro.observe(stage);
 const io=new IntersectionObserver(entries=>{visible=entries[0].isIntersecting;if(visible)request();else if(frame){cancelAnimationFrame(frame);frame=0;}});io.observe(root);
 const dispose=()=>{textures.forEach(t=>t.dispose());disposed=true;cancelAnimationFrame(frame);ro.disconnect();io.disconnect();orbit.dispose();clear();shadow.geometry.dispose();shadow.material.dispose();renderer.dispose();};
 addEventListener('pagehide',e=>{if(!e.persisted)dispose();},{once:true});
 renderer.domElement.addEventListener('webglcontextlost',e=>{e.preventDefault();status.textContent='3D временно недоступно';fallback.hidden=false;renderer.domElement.hidden=true;dispose();});
 rebuild();status.textContent='Интерактивный предпросмотр';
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
  return {cameraHeight:camera.top-camera.bottom,azimuth:orbit.getAzimuthalAngle(),floorUnlit:colorMaterials.surfaceColor?.isMeshBasicMaterial===true,markingSegments:model?.children.filter(o=>[colorMaterials.lineColor,colorMaterials.threePointColor,colorMaterials.keyLineColor,colorMaterials.innerMarkingColor].includes(o.material)).length||0,benches,windows,wallPanels,banners,entrances,outdoorLights,boards,lighting:[hemi.intensity,sun.intensity,fill.intensity],hasTexture:!!colorMaterials.surfaceColor?.map};
 };
 return {rebuild, request, dispose, setView, setColor, inspect, getColor:name=>colorMaterials[name]?.color.getHexString(), getModelId:()=>model?.uuid};
 }
 return null;
}
