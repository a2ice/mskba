import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Group,Mesh,BoxGeometry,MeshBasicMaterial,MeshStandardMaterial,Vector3 as V,Ray,OrthographicCamera} from 'three';
import {setPortalView,createRoomLighting,roomLightDefault,roomContains,aimRoomLight,nearRoomLight} from '../../resources/themes/mskba_app/js/court-room-light.js';
import {lockerObservable} from '../../resources/themes/mskba_app/js/court-lockers.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
function fixture(type='storage',sign=1,angle=0){
 const court=new Group(),wall=new Group(),portal=new Group(),room=new Group(),cover=new Group(),backdrop=new Group(),leaf=new Group();
 wall.name='long_1';wall.position.z=8.15;wall.rotation.y=angle;court.add(wall);wall.add(portal,cover);
 const opening={type,left:-.7,right:.7,height:2.1,roomWidth:3,roomDepth:3.15,outward:sign,hasDoor:true};
 portal.userData.entrance=opening;portal.name='long_1';
 leaf.position.x=opening.left;leaf.userData.doorLeaf={width:1.4,height:2.1,thickness:.1,sign,swingSign:sign,open:false,target:false,progress:0,absent:false,handleTime:1};portal.add(leaf);
 room.position.copy(wall.position);room.rotation.copy(wall.rotation);room.userData.room=true;room.userData.roomOpening=opening;room.courtPortal=portal;court.add(room,backdrop);
 const surfaceMaterial=new MeshStandardMaterial({color:0xc9ccca});
 const surface=new Mesh(new BoxGeometry(3,.12,3.15),surfaceMaterial);surface.position.set(0,-.06,sign*1.575);surface.userData.ballCollider=true;room.add(surface);
 const lamp=new Mesh(new BoxGeometry(.85,.045,.30),new MeshBasicMaterial({color:0xfff8e6}));lamp.position.set(0,2.4,sign*1.5);room.add(lamp);
 const plate=new Mesh(new BoxGeometry(.035,.15,.11),new MeshBasicMaterial({color:0xbfc4c6}));plate.position.set(1.345,1.25,sign*1.1);room.add(plate);
 const lever=new Mesh(new BoxGeometry(.025,.075,.05),new MeshBasicMaterial());lever.position.set(1.318,1.25,sign*1.1);room.add(lever);
 court.updateMatrixWorld(true);
 const original=surfaceMaterial.color.clone(),state=createRoomLighting(room,opening,lamp,plate,lever);portal.roomLighting=state;
 return {court,portal,cover,backdrop,room,leaf,opening,surface,surfaceMaterial,original,lamp,plate,lever,state};
}
test('overview retains portals and hides external volumes without changing physical door state',()=>{
 for(const type of ['exit','passage','locker_men','locker_women','locker_shared','toilet','storage']){
  const {portal,cover,backdrop,leaf}=fixture(type);
  const entry={portal,cover,backdrop};leaf.userData.doorLeaf.progress=.72;
  assert(setPortalView(entry,false));assert(portal.visible&&!backdrop.visible&&cover.visible);
  assert(!setPortalView(entry,false));
  assert(setPortalView(entry,true));assert(portal.visible&&backdrop.visible&&!cover.visible);
  assert.equal(leaf.userData.doorLeaf.progress,.72);
  assert(!cover.userData.ballCollider);
 }
});
test('passage stays dark in immersive view without any extra room or collider',()=>{
 const {portal,cover,leaf}=fixture('passage');
 const entry={portal,cover,keepCover:true,backdrop:null};
 setPortalView(entry,false);assert(cover.visible);
 leaf.userData.doorLeaf.progress=1;
 setPortalView(entry,true);assert(cover.visible&&portal.visible);
 assert(!cover.userData.ballCollider);assert.equal(leaf.userData.doorLeaf.progress,1);
});
test('storage is dark by default, other rooms lit; changing storage never changes another room',()=>{
 const storage=fixture(),locker=fixture('locker_women'),toilet=fixture('toilet');
 assert(!storage.state.enabled&&locker.state.enabled&&toilet.state.enabled);
 assert(!roomLightDefault('storage')&&roomLightDefault('locker_shared'));
 assert(storage.surfaceMaterial.color.r<storage.original.r*.02);
 assert.equal(storage.lamp.material.color.getHex(),0x151719);
 const before=locker.surfaceMaterial.color.clone();
 storage.state.toggle();assert(storage.state.enabled&&storage.surfaceMaterial.color.equals(storage.original));
 assert(locker.surfaceMaterial.color.equals(before));
 storage.state.toggle();const dark=storage.surfaceMaterial.color.clone();
 for(let i=0;i<100;i++){storage.state.toggle();storage.state.toggle();}
 assert(storage.surfaceMaterial.color.equals(dark));
});
test('switch is aimed from inside only, at walking distance, on rotated and mirrored walls',()=>{
 for(const sign of [-1,1])for(const angle of [0,Math.PI/2]){
  const {room,state,plate}=fixture('storage',sign,angle);
  const feet=room.localToWorld(new V(.45,0,sign*1.1));
  const eye=feet.clone().setY(1.65),target=plate.getWorldPosition(new V());
  const ray=new Ray(eye,target.clone().sub(eye).normalize());
  assert(roomContains(room,feet)&&nearRoomLight(state,feet)&&aimRoomLight(state,feet,ray));
  assert(!aimRoomLight(state,feet,new Ray(eye,ray.direction.clone().negate())));
  const outside=room.localToWorld(new V(.45,0,-sign*.25));
  assert(!aimRoomLight(state,outside,ray));assert(!nearRoomLight(state,room.localToWorld(new V(-1.3,0,sign*2.9))));
 }
});
test('unobserved room retains light state; closed door stops visibility, interior viewer can see it',()=>{
 const {room,state,leaf}=fixture(),frustum={intersectsBox:()=>true};
 const feet=room.localToWorld(new V(0,0,1.2));
 assert(!lockerObservable(room,frustum,new V(),true));
 assert(lockerObservable(room,frustum,feet,true));
 state.toggle();assert(!lockerObservable(room,frustum,feet,false));assert(state.enabled);
 leaf.userData.doorLeaf.progress=1;assert(lockerObservable(room,frustum,new V(),true));
});
test('real player can target and toggle a room light only from inside in a close view',()=>{
 const f=fixture(),scene=new Group(),cfg={L:28,W:15,indoor:true,fence:false};let close=true;
 const ball=createCourtBall({stage:new Element(),scene,camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[],closeView:()=>close});
 try{
  ball.rebuild(cfg,f.court);ball.setMode(true,true);ball.player.setActor(true);
  const p=ball.player;p.feet.copy(f.room.localToWorld(new V(.45,0,1.1)));
  const eye=p.feet.clone().setY(1.65),ray=new Ray(eye,f.plate.getWorldPosition(new V()).sub(eye).normalize());
  assert.equal(p.roomLightTarget(ray),f.state);
  assert(p.toggleRoomLight(f.state));assert(f.state.enabled);
  p.feet.copy(f.room.localToWorld(new V(.45,0,-.25)));
  assert.equal(p.roomLightTarget(ray),null);assert(!p.toggleRoomLight(f.state));
  p.feet.copy(f.room.localToWorld(new V(.45,0,1.1)));close=false;
  assert.equal(p.roomLightTarget(ray),null);assert(!p.toggleRoomLight(f.state));
 }finally{ball.dispose();}
});
