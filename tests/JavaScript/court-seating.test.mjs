import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Group,MeshStandardMaterial,Vector3 as V,Box3,OrthographicCamera} from 'three';
import {seatTypeFor,rollLength,seatColorFor,createMatRoll,cylinderDistance} from '../../resources/themes/mskba_app/js/court-seating.js';
import {createCourtBench} from '../../resources/themes/mskba_app/js/court-bench.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
test('mixed wall seating preserves legacy and inherited settings',()=>{
 const cfg={seatType:'chair',benchSides:{long_1:{type:'bench'},long_2:{type:'chair'},end_1:{type:'roll'},end_2:{type:'inherit'}}};
 assert.deepEqual(['long_1','long_2','end_1','end_2'].map(s=>seatTypeFor(cfg,s)),['bench','chair','roll','chair']);
 assert.equal(seatTypeFor({seatType:'chair'},'long_1'),'chair');assert.equal(seatTypeFor({},'end_1'),'bench');
 assert(Math.abs(rollLength(15,9)-6.5625)<1e-8);assert.equal(rollLength(15,3),3);
});
test('roll is a single mesh with correct length, round section and seat metadata on both wall axes',()=>{
 for(const short of [false,true]){
  const m=createMatRoll(4,short,new MeshStandardMaterial({vertexColors:true}));m.position.y=.26;m.updateMatrixWorld(true);
  const size=new Box3().setFromObject(m).getSize(new V());
  assert(Math.abs(size.y-.52)<1e-6);assert(Math.abs((short?size.z:size.x)-4)<1e-6);
  assert(Math.abs((short?size.x:size.z)-.52)<1e-6);assert.equal(m.children.length,0);
  assert.equal(m.userData.seatTop,.52);assert.equal(m.userData.seatLength,4);assert(m.geometry.attributes.color);
 }
});
test('cylindrical collision has radial, cap and corner normals and signed interior distance',()=>{
 const n=new V(),c=new V(),r=.26,h=2;
 assert(Math.abs(cylinderDistance(new V(.36,0,0),r,h,n,c)-.1)<1e-8);assert.deepEqual(n.toArray(),[1,0,0]);
 assert(Math.abs(cylinderDistance(new V(0,2.1,0),r,h,n,c)-.1)<1e-8);assert.deepEqual(n.toArray(),[0,1,0]);
 assert(Math.abs(cylinderDistance(new V(.36,2.1,0),r,h,n,c)-Math.sqrt(.02))<1e-8);assert(n.x>.7&&n.y>.7);
 assert.equal(cylinderDistance(new V(),r,h,n,c),-.26);
});
test('real bench system uses roll as resting seats, and ball rebounds off actual cylinder',()=>{
 const scene=new Group(),court=new Group(),roll=createMatRoll(4,false,new MeshStandardMaterial({vertexColors:true}));
 roll.position.set(0,.26,7.2);court.add(roll);
 const cfg={L:28,W:15,indoor:true,fence:false};
 const bench=createCourtBench(scene,()=>{});bench.rebuild(cfg,court);
 try{
  assert(bench.hasFreeSeat);assert.equal(bench.collisionBoxes().length,1);
  assert(bench.send({id:3,feet:new V(0,0,6),heading:0,number:'03',energy:100},null,null,{name:'Bot',reserve:true}));
  for(let i=0;i<1200&&!bench.roster[0]?.seated;i++)bench.update(1/60,new V(),[]);
  assert(bench.roster[0]?.seated);
 }finally{bench.dispose();}
 const ball=createCourtBall({stage:new Element(),scene:new Group(),camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[]});
 try{
  ball.rebuild(cfg,court);ball.setMode(true,true);ball.player.setActor(false);
  ball.player.placeBall(new V(0,.6,6.45));ball.receiveImpact(new V(0,0,4),new V());
  let furthest=-Infinity;
  for(let i=0;i<110;i++){ball.update(1000/60,{width:800,height:450},true,'ball');furthest=Math.max(furthest,ball.player.ball.z);}
  assert(furthest>6.7&&furthest<7.2,furthest);assert(ball.player.ball.z<furthest-.15,'ball rebounded');
 }finally{ball.dispose();}
});

test('roll color is independent of bench and chair color, with a stable default',()=>{
 const cfg={seatColor:'#ab1234',rollColor:'#123456'};
 assert.equal(seatColorFor(cfg,'roll'),'#123456');
 assert.equal(seatColorFor(cfg,'bench'),'#ab1234');
 assert.equal(seatColorFor(cfg,'chair'),'#ab1234');
 assert.equal(seatColorFor({seatColor:'#ab1234'},'roll'),'#66757c');
});
