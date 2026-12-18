import assert from 'node:assert/strict';
import {test} from 'node:test';
import {Group,Mesh,BoxGeometry,MeshBasicMaterial,Vector3,Box3,Matrix4,PerspectiveCamera,OrthographicCamera} from 'three';
import {batchCourtBoxes,playerDetail} from '../../resources/themes/mskba_app/js/court-graphics.js';
import {graphicsProfile,courtContextOptions} from '../../resources/themes/mskba_app/js/court-performance.js';
import {createPlayer} from '../../resources/themes/mskba_app/js/court-player-model.js';
import {createAthlete} from '../../resources/themes/mskba_app/js/court-athlete.js';
import {createCourtVisibility} from '../../resources/themes/mskba_app/js/court-visibility.js';
import {createAppearanceCache} from '../../resources/themes/mskba_app/js/court-appearance.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
globalThis.document={createElement:()=>({getContext(){return ctx;}})};
const V=(...xyz)=>new Vector3(...xyz);
function complexity(root){
 let calls=0,triangles=0;
 root.traverseVisible(o=>{if(o.isMesh&&o.material.visible){calls++;triangles+=(o.geometry.index?.count??o.geometry.attributes.position.count)/3*(o.isInstancedMesh?o.count:1);}});
 return {calls,triangles};
}
test('static arena instances preserve source colliders, exact world bounds and material; moving and transparent pieces stay separate',()=>{
 const scene=new Group(),wall=new Group();scene.add(wall);wall.rotation.y=.72;wall.position.set(1,0,2);
 const mat=new MeshBasicMaterial({color:0xffffff});
 function piece(x,y,w,h,material=mat){const o=new Mesh(new BoxGeometry(w,h,.18),material);o.position.set(x,y,0);o.userData.staticBoxCandidate=true;o.userData.ballCollider=true;wall.add(o);return o;}
 const a=piece(2,1.5,2,3),b=piece(-3,2,1,4),moving=piece(0,1,.5,2);moving.userData.flexBoard=true;
 const glass=piece(0,3,1,1,new MeshBasicMaterial({transparent:true,opacity:.5}));
 scene.updateMatrixWorld(true);const before=[a,b].map(o=>new Box3().setFromObject(o));
 assert.deepEqual(batchCourtBoxes([wall]),{sourceBoxes:2,batches:1,savedCalls:1});
 scene.updateMatrixWorld(true);
 const batch=wall.children.find(o=>o.isInstancedMesh);
 for(const [i,o] of [a,b].entries()){
  assert(!o.visible);assert(o.userData.ballCollider);assert.equal(o.geometry.type,'BoxGeometry');assert.equal(o.parent,wall);
  const local=new Matrix4();batch.getMatrixAt(i,local);local.premultiply(batch.matrixWorld);
  const world=new Box3(V(-.5,-.5,-.5),V(.5,.5,.5)).applyMatrix4(local);
  assert(world.min.distanceTo(before[i].min)<1e-6&&world.max.distanceTo(before[i].max)<1e-6);
 }
 assert(moving.visible&&glass.visible);assert.equal(batch.material,mat);assert.equal(complexity(scene).calls,3);
});
test('mobile profiles cut pixels and MSAA; original non-experiment profiles stay intact',()=>{
 assert.deepEqual(graphicsProfile('auto',true),{fps:30,dpr:1.25,pixels:950000});
 const auto=graphicsProfile('auto',true,true),eco=graphicsProfile('eco',true,true),high=graphicsProfile('high',true,true);
 assert(auto.pixels<950000&&eco.pixels<auto.pixels&&auto.dpr===1);
 assert(!eco.antialias&&!auto.antialias&&high.antialias);
 assert(!eco.shadows&&!auto.shadows&&high.shadows);
 assert.deepEqual([eco.anisotropy,auto.anisotropy,high.anisotropy],[2,4,16]);
});
test('head roll keeps the neck ring inside the jersey at both detail levels',()=>{
 const figure={skin:'#ad7655',hair:'#332211',eye:.5,jaw:.9,chin:.7,draw(){}};
 const m=createPlayer(3,'#428eea',{gameNumber:'03'},{figure},true);
 let head;m.root.traverse(o=>{if(o.isGroup&&o.position.y===.619)head=o;});
 for(const detail of ['full','low']){
  m.setDetail(detail);
  const pos=head.children.find(o=>o.visible&&o.isMesh).geometry.attributes.position;
  const collar=[];
  for(let i=0;i<pos.count;i++)if(pos.getY(i)<-.055)collar.push([i,V().fromBufferAttribute(pos,i).add(head.position)]);
  assert(collar.length>10);
  for(const warmupTime of [15.125,15.4,15.56,15.74,16,0]){
   m.pose({time:1,ball:V(0,1,.4),warmupTime});head.updateMatrix();
   if(warmupTime===15.125)assert(head.rotation.y>.45);
   for(const [i,rest] of collar)assert(V().fromBufferAttribute(pos,i).applyMatrix4(head.matrix).distanceTo(rest)<1e-6);
  }
 }
});
test('LOD reduces actual triangles and preserves full-detail form and exact prop/finger transform',()=>{
 const figure={skin:'#ad7655',hair:'#332211',eye:.5,jaw:.9,chin:.7,draw(){}};
 const standard=createPlayer(3,'#428eea',{gameNumber:'03'},{figure},false);
 const optimized=createPlayer(3,'#428eea',{gameNumber:'03'},{figure},true);
 const pose={time:1,ball:V(0,1,.4),spectator:{phone:1,selfie:true,expression:'smile'}};
 for(const m of [standard,optimized]){m.pose(pose);m.root.updateMatrixWorld(true);}
 const base=complexity(standard.root),full=complexity(optimized.root);
 assert(full.calls<base.calls);assert.equal(full.triangles,base.triangles);
 const phone=optimized.phone.getWorldPosition(V()),finger=optimized.spinTip();
 optimized.setDetail('low');const low=complexity(optimized.root);
 assert(low.triangles<full.triangles*.7,JSON.stringify({full,low}));
 optimized.root.updateMatrixWorld(true);
 assert(phone.distanceTo(optimized.phone.getWorldPosition(V()))<1e-9);
 assert(finger.distanceTo(optimized.spinTip())<1e-9);
 optimized.setDetail('full');assert.deepEqual(complexity(optimized.root),full);
 console.log('Model complexity:',JSON.stringify({base,full,low}));
 optimized.releaseGraphics();
});
test('screen-space detail and separate photo camera restore LOD without modifying logical actor',()=>{
 const camera=new PerspectiveCamera(65,1.5,.035,120);camera.position.set(0,1.8,0);camera.lookAt(0,1.3,-10);camera.updateMatrixWorld();
 assert.equal(playerDetail(camera,V(0,1,-1),.24,450,'auto'),'full');
 assert.equal(playerDetail(camera,V(0,1,-20),.24,450,'auto'),'low');
 const ortho=new OrthographicCamera(-16,16,9,-9,.1,100);ortho.position.set(0,2,10);ortho.lookAt(0,1,0);ortho.updateMatrixWorld();
 assert.equal(playerDetail(ortho,V(),.24,450,'eco'),'low');
 const vis=createCourtVisibility(),parent=new Group(),actor=createAthlete(parent,2,'#428eea',()=>{},vis);
 try{
  actor.feet.set(0,0,-12);vis.beginFrame();actor.render(.016,false,false,false,0,true);
  vis.present(camera,{enabled:true,mode:'eco',height:450});
  assert.equal(vis.counts.lowDetailActors,1);
  const low=complexity(parent),state=actor.snapshot();
  const restore=vis.preparePhoto(camera);const full=complexity(parent);
  assert(full.triangles>low.triangles);
  restore();assert.deepEqual(complexity(parent),low);assert.deepEqual(actor.snapshot(),state);
  actor.eyes(true);vis.present(camera,{enabled:true,mode:'eco',height:450});
  assert.equal(vis.counts.fullDetailActors,1);
 }finally{actor.dispose();vis.dispose();}
});
test('appearance cache uses explicit version, is bounded and does not reuse unversioned assets',async()=>{
 let loads=0;const cache=createAppearanceCache(1,async url=>({url,n:++loads})),signal=new AbortController().signal;
 const a=await cache.photo('/avatar','v1',signal);
 assert.equal(await cache.photo('/avatar','v1',signal),a);
 assert.notEqual(await cache.photo('/avatar','v2',signal),a);
 assert.notEqual(await cache.photo('/avatar','v1',signal),a);
 assert.notEqual(await cache.photo('/avatar',null,signal),await cache.photo('/avatar',null,signal));
 cache.clear();assert.notEqual(await cache.photo('/avatar','v1',signal),a);
 const abort=new AbortController();abort.abort();assert.equal(await cache.photo('/avatar','v1',abort.signal),null);
});

test('eco requests low power on desktop and mobile without changing legacy, preview or high profiles',()=>{
 for(const mobile of [false,true]){
  assert.deepEqual(courtContextOptions('eco',mobile,true,true),{powerPreference:'low-power',antialias:false});
  assert.equal(courtContextOptions('auto',mobile,true,true).powerPreference,mobile?'low-power':'high-performance');
  assert.equal(courtContextOptions('medium',mobile,true,true).powerPreference,'low-power');
  for(const mode of ['high','max'])assert.deepEqual(courtContextOptions(mode,mobile,true,true),{powerPreference:'high-performance',antialias:true});
  assert.deepEqual(courtContextOptions('eco',mobile,false,true),{powerPreference:'high-performance',antialias:true});
  assert.equal(courtContextOptions('auto',mobile,false,false).powerPreference,'low-power');
 }
});
