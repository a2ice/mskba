import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';

const root = document.querySelector('[data-court-scene-demo]');
if (root) {
 const stage = root.querySelector('[data-stage]');
 const controlsForm = root.querySelector('[data-settings]');
 const read = key => controlsForm.querySelector('[name="'+key+'"]');
 const status = root.querySelector('[data-scene-status]');
 const summary = root.querySelector('[data-summary]');
 const fallback = root.querySelector('[data-fallback]');
 const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
 let renderer;
 try { renderer = new THREE.WebGLRenderer({antialias:true, alpha:true, powerPreference:'low-power'}); } catch { status.textContent='3D недоступно на этом устройстве'; }
 if (renderer) {
 renderer.setPixelRatio(Math.min(devicePixelRatio, 1.6));
 renderer.shadowMap.enabled=true; renderer.shadowMap.type=THREE.PCFSoftShadowMap;
 renderer.outputColorSpace=THREE.SRGBColorSpace;
 renderer.toneMapping=THREE.ACESFilmicToneMapping; renderer.toneMappingExposure=1.25;
 renderer.domElement.tabIndex=0;
 renderer.domElement.setAttribute('aria-label','Интерактивная модель площадки. Стрелки поворачивают модель.');
 renderer.domElement.style.touchAction='pan-y';
 stage.prepend(renderer.domElement);
 fallback.hidden=true;
 const scene = new THREE.Scene();
 const camera=new THREE.OrthographicCamera(-24,24,14,-14,0.1,200);
 camera.position.set(33,25,30); camera.lookAt(0,0,0);
 const orbit=new OrbitControls(camera,renderer.domElement);
 orbit.target.set(0,1.3,0);
 orbit.enablePan=false; orbit.enableZoom=false; orbit.enableDamping=!reduce; orbit.dampingFactor=.085;
 orbit.minPolarAngle=.38; orbit.maxPolarAngle=1.18;
 orbit.update(); orbit.saveState();
 const hemi=new THREE.HemisphereLight(0xf4f8ff,0x82919a,2.1); scene.add(hemi);
 const sun=new THREE.DirectionalLight(0xfff5e5,3.2);
 sun.position.set(-15,28,12); sun.castShadow=true;
 Object.assign(sun.shadow.camera,{left:-30,right:30,top:30,bottom:-30,near:1,far:90});
 sun.shadow.mapSize.set(1024,1024); sun.shadow.normalBias=.035; scene.add(sun);
 const fill=new THREE.DirectionalLight(0xbad7ff,.9); fill.position.set(12,9,-14); scene.add(fill);
 const platform=new THREE.Group(); scene.add(platform);
 const shadow=new THREE.Mesh(new THREE.PlaneGeometry(90,90),new THREE.ShadowMaterial({opacity:.16}));
 shadow.rotation.x=-Math.PI/2; shadow.position.y=-1.85; shadow.receiveShadow=true; scene.add(shadow);
 let model=null, walls=[], frame=0, visible=true, disposed=false, animUntil=0, lastFit=0;
 const mat=(color,roughness=.7,metalness=0)=>new THREE.MeshStandardMaterial({color,roughness,metalness});
 const addBox=(g,w,h,d,x,y,z,m)=>{const a=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),m); a.position.set(x,y,z); a.castShadow=true;a.receiveShadow=true;g.add(a);return a;};
 const line=(g,points,m,width=.055)=>{for(let i=1;i<points.length;i++){const a=new THREE.Vector3(...points[i-1]),b=new THREE.Vector3(...points[i]),v=b.clone().sub(a); if(v.length()<.001)continue;const mesh=new THREE.Mesh(new THREE.BoxGeometry(v.length(),.012,width),m);mesh.position.copy(a.add(b).multiplyScalar(.5));mesh.rotation.y=-Math.atan2(v.z,v.x);g.add(mesh);}};
 const arc=(g,x,z,r,start,end,m)=>line(g,Array.from({length:65},(_,i)=>[x+Math.cos(start+(end-start)*i/64)*r,.042,z+Math.sin(start+(end-start)*i/64)*r]),m);
 const clear=()=>{if(!model)return;platform.remove(model);const gs=new Set(),ms=new Set();model.traverse(o=>{if(o.geometry)gs.add(o.geometry);if(o.material)ms.add(o.material);});gs.forEach(g=>g.dispose());ms.forEach(m=>m.dispose());walls=[];};
 const surfaces={rubber:[0x365f68,0xd78b50],parquet:[0xc79561,0xaf6939],sports_pvc:[0x557ca0,0x446585],asphalt:[0x515b61,0x6a7378],concrete:[0x8d999c,0x6a7d85],acrylic:[0x4c7663,0xc17b4b],rubber_crumb:[0x80584c,0xb47552],other:[0x617580,0x9b775e]};
 const readConfig=()=>{
  const half=read('hoops').value==='1';
  const preset=read('dimensions').value;
  const known=preset!==''; let L=half?11:28,W=15;
  if(preset==='custom'){L=Number(read('length').value); W=Number(read('width').value);}
  else if(known){[L,W]=preset.split('x').map(Number);}
  const valid=Number.isFinite(L)&&Number.isFinite(W)&&L>=3&&W>=3&&L<=60&&W<=60&&(half||L>W);
  return {half,L,W,known,valid,indoor:read('environment').value==='indoor',surface:read('surface').value,net:read('net').checked,fence:read('fence').checked,lights:read('lights').checked,bench:read('bench').checked};
 };
 const fit=()=>{if(!model)return;const box=new THREE.Box3().setFromObject(model);const size=box.getSize(new THREE.Vector3()); const span=Math.max(size.x,size.z,12); const aspect=Math.max(.4,stage.clientWidth/Math.max(1,stage.clientHeight)); const h=Math.max(span*.76,span*1.35/aspect);camera.left=-h*aspect/2;camera.right=h*aspect/2;camera.top=h/2;camera.bottom=-h/2;camera.updateProjectionMatrix();renderer.setSize(stage.clientWidth,stage.clientHeight,false);};
 const request=()=>{if(!frame&&!disposed&&visible)frame=requestAnimationFrame(draw);};
 function draw(t){frame=0;if(!visible||disposed)return;const changing=orbit.update(); const fade=animUntil>t&&!reduce;
  if(model){model.position.y=fade?-.14*Math.pow((animUntil-t)/220,2):0;}
  // Architectural cutaway: keep only walls facing away from the viewer.
  const c=camera.position.clone().sub(orbit.target);
  for(const w of walls)w.group.visible=c.dot(w.normal)<0;
  renderer.render(scene,camera);
  if(changing||fade)request();
 }
 function rebuild(){
  const cfg=readConfig(); root.querySelector('[data-dimension-error]').hidden=cfg.valid;
  summary.textContent=(cfg.indoor?'Крытый зал':'Уличный корт')+' · '+(cfg.half?'1 кольцо':'2 кольца')+' · '+(cfg.known?(cfg.valid?cfg.L+' × '+cfg.W+' м':'Проверьте размеры'):'Размеры не указаны');
  if(!cfg.valid)return;
  clear(); model=new THREE.Group();platform.add(model);
  const {L,W,half,indoor,net,fence,lights,bench}=cfg;
  const palette=surfaces[cfg.surface]||surfaces.rubber;
  const base=mat(0x697b83), rim=mat(0xb7c5c6), floor=mat(palette[0],cfg.surface==='parquet'?.45:.87), paint=mat(palette[1]), white=mat(0xf3f4ea,.8), metal=mat(0x40525c,.35,.55), orange=mat(0xe57924,.45,.2);
  const glass=new THREE.MeshStandardMaterial({color:0xc2dce2,transparent:true,opacity:.76,roughness:.22});
  addBox(model,L+1.6,.65,W+1.6,0,-.55,0,base);
  addBox(model,L+1.6,.13,W+1.6,0,-.16,0,rim);
  addBox(model,L+.5,.12,W+.5,0,-.06,0,floor);
  if(cfg.surface==='parquet'){const plank=mat(0xd0a174,.5);for(let z=-W/2+.24;z<W/2;z+=.49)line(model,[[-L/2,.006,z],[L/2,.006,z]],plank,.018);}
  const x=L/2,z=W/2, keyD=Math.min(5.8,L*.42), keyW=Math.min(4.9,W*.48);
  for(const side of (half?[-1]:[-1,1])){
   const edge=side*x, inside=-side;
   addBox(model,keyD,.018,keyW,edge+inside*keyD/2,.012,0,paint);
   line(model,[[edge,.042,-keyW/2],[edge+inside*keyD,.042,-keyW/2],[edge+inside*keyD,.042,keyW/2],[edge,.042,keyW/2]],white);
   const ft=edge+inside*keyD;arc(model,ft,0,Math.min(1.8,keyW*.42),0,Math.PI*2,white);
   const hoopX=edge+inside*Math.min(1.575,L*.13);
   const radius=Math.min(6.75,W*.44,L*(half?.82:.40));
   arc(model,hoopX,0,radius,inside===1?-Math.PI/2:Math.PI/2,inside===1?Math.PI/2:3*Math.PI/2,white);
   for(const s of [-1,1])line(model,[[edge,.042,s*radius],[hoopX,.042,s*radius]],white);
   const stand=edge+side*.37;
   addBox(model,.13,3.95,.13,stand,1.975,0,metal);
   addBox(model,Math.abs(stand-hoopX)+.2,.12,.12,(stand+hoopX)/2,3.75,0,metal);
   const boardX=hoopX+side*.42;
   addBox(model,.08,1.05,1.8,boardX,3.58,0,glass);
   for(const zz of [-.9,.9])addBox(model,.1,1.08,.04,boardX,3.58,zz,metal);
   for(const yy of [3.05,4.11])addBox(model,.1,.04,1.8,boardX,yy,0,metal);
   const ring=new THREE.Mesh(new THREE.TorusGeometry(.23,.025,10,40),orange);ring.rotation.x=Math.PI/2;ring.position.set(hoopX,3.05,0);ring.castShadow=true;model.add(ring);
   if(net){const nmat=new THREE.LineBasicMaterial({color:0xf4f0e2,transparent:true,opacity:.9});const p=[];for(let i=0;i<16;i++){const a=i*Math.PI/8,b=a+Math.PI/8;for(const q of [-1,1]){p.push(hoopX+Math.cos(a)*.23,3.05,Math.sin(a)*.23,hoopX+Math.cos(a+q*Math.PI/8)*.16,2.68,Math.sin(a+q*Math.PI/8)*.16);}p.push(hoopX+Math.cos(a)*.16,2.68,Math.sin(a)*.16,hoopX+Math.cos(b)*.16,2.68,Math.sin(b)*.16);}const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(p,3));model.add(new THREE.LineSegments(geo,nmat));}
  }
  line(model,[[-x,.042,-z],[x,.042,-z],[x,.042,z],[-x,.042,z],[-x,.042,-z]],white,.07);
  if(!half){line(model,[[0,.042,-z],[0,.042,z]],white);arc(model,0,0,Math.min(1.8,z*.35),0,Math.PI*2,white);}
  if(indoor){
   const wm=mat(0xb9c6c7), frameM=mat(0x647b85), pane=mat(0x9ec3d0,.22,.1);
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const group=new THREE.Group();model.add(group);const len=axis==='x'?W+1:L+1;const pos=(axis==='x'?x:z)+.65;
    if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    addBox(group,len,5.5,.18,0,2.75,0,wm);
    for(let i=1;i<=Math.max(1,Math.floor(len/4));i++){const a=-len/2+len*i/(Math.max(1,Math.floor(len/4))+1);addBox(group,2.15,1.5,.24,a,3.8,0,frameM);addBox(group,1.98,1.32,.27,a,3.8,0,pane);}
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  } else if(fence){
   const meshMat=new THREE.LineBasicMaterial({color:0x7d969c,transparent:true,opacity:.45});
   for(const axis of ['x','z'])for(const sign of [-1,1]){
    const len=axis==='x'?W:L, pos=(axis==='x'?x:z)+.65; const group=new THREE.Group();model.add(group);if(axis==='x'){group.position.x=sign*pos;group.rotation.y=Math.PI/2;}else group.position.z=sign*pos;
    const points=[];for(let u=-len/2;u<=len/2+.05;u+=.4)points.push(u,0,0,u,2.6,0);for(let y=.4;y<=2.6;y+=.4)points.push(-len/2,y,0,len/2,y,0);
    const geo=new THREE.BufferGeometry();geo.setAttribute('position',new THREE.Float32BufferAttribute(points,3));group.add(new THREE.LineSegments(geo,meshMat));for(let u=-len/2;u<len/2+.01;u+=Math.max(1,len/4))addBox(group,.08,2.7,.08,u,1.35,0,metal);
    walls.push({group,normal:axis==='x'?new THREE.Vector3(sign,0,0):new THREE.Vector3(0,0,sign)});
   }
  }
  if(lights){const lamp=mat(0xfff4d0,.3);lamp.emissive.set(0xffdca0);lamp.emissiveIntensity=.65;for(const s of [-1,1]){if(indoor){addBox(model,L*.65,.12,.2,0,5.6,s*W*.27,lamp);}else for(const a of [-1,1]){addBox(model,.12,5.2,.12,a*x*.8,2.6,s*(z+.55),metal);addBox(model,.65,.2,.3,a*x*.8,5.15,s*(z+.55),lamp);}}}
  if(bench){const wood=mat(0x9f7753);addBox(model,Math.min(3,L*.25),.12,.42,0,.49,z+.35,wood);for(const a of [-1,1])addBox(model,.1,.49,.32,a*.8,.245,z+.35,metal);}
  fit();animUntil=performance.now()+220;request();
 }
 function presets(){const half=read('hoops').value==='1', sel=read('dimensions'),old=sel.value;const rows=half?[['11x15','11 × 15 м — 3×3'],['14x15','14 × 15 м — половина']]:[['28x15','28 × 15 м — FIBA'],['26x14','26 × 14 м'],['24x13','24 × 13 м'],['22x12','22 × 12 м'],['20x10','20 × 10 м']];sel.replaceChildren(...[['','Не указано'],...rows,['custom','Свой размер']].map(([value,label])=>new Option(label,value)));sel.value=[...sel.options].some(o=>o.value===old)?old:'';}
 controlsForm.addEventListener('change',e=>{if(e.target.name==='hoops')presets();root.querySelector('[data-custom]').hidden=read('dimensions').value!=='custom';if(e.target.name==='environment')root.querySelector('[data-fence-option]').hidden=read('environment').value==='indoor';rebuild();});
 controlsForm.addEventListener('input',e=>{if(['length','width'].includes(e.target.name))rebuild();});
 orbit.addEventListener('change',request);
 root.querySelector('[data-reset]').addEventListener('click',()=>{orbit.reset();fit();request();});
 const rotate=dir=>{const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),dir*Math.PI/12);camera.position.copy(orbit.target).add(p);orbit.update();request();};
 renderer.domElement.addEventListener('keydown',e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();rotate(e.key==='ArrowLeft'?-1:1);}});
 // Touch input: allow page scrolling on vertical gestures, horizontal drag turns model.
 let touchStart=null;
 renderer.domElement.addEventListener('pointerdown',e=>{if(e.pointerType==='touch'){touchStart={x:e.clientX,y:e.clientY};orbit.enabled=false;}},{capture:true});
 renderer.domElement.addEventListener('pointermove',e=>{if(e.pointerType==='touch'&&touchStart){const dx=e.clientX-touchStart.x,dy=e.clientY-touchStart.y;if(Math.abs(dx)>Math.abs(dy)&&Math.abs(dx)>5){const p=camera.position.clone().sub(orbit.target);p.applyAxisAngle(new THREE.Vector3(0,1,0),-dx*.009);camera.position.copy(orbit.target).add(p);orbit.update();request();touchStart={x:e.clientX,y:e.clientY};}}});
 for(const type of ['pointerup','pointercancel','pointerleave'])renderer.domElement.addEventListener(type,()=>{touchStart=null;orbit.enabled=true;});
 // OrbitControls sets touch-action:none; restore vertical scrolling after construction.
 renderer.domElement.style.touchAction='pan-y';
 const ro=new ResizeObserver(()=>{fit();request();});ro.observe(stage);
 const io=new IntersectionObserver(entries=>{visible=entries[0].isIntersecting;if(visible)request();else if(frame){cancelAnimationFrame(frame);frame=0;}});io.observe(stage);
 const dispose=()=>{disposed=true;cancelAnimationFrame(frame);ro.disconnect();io.disconnect();orbit.dispose();clear();shadow.geometry.dispose();shadow.material.dispose();renderer.dispose();};
 addEventListener('pagehide',e=>{if(!e.persisted)dispose();},{once:true});
 renderer.domElement.addEventListener('webglcontextlost',e=>{e.preventDefault();status.textContent='3D временно недоступно';fallback.hidden=false;renderer.domElement.hidden=true;});
 presets();read('dimensions').value='28x15';rebuild();status.textContent='Интерактивный предпросмотр';
 }
}

