import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Group,Vector3 as V,OrthographicCamera} from 'three';
import {chairLayout} from '../../resources/themes/mskba_app/js/court-seating.js';
import {addProtectionNets,protectionNetLayout,NET_BOARD_GAP} from '../../resources/themes/mskba_app/js/court-protection-net.js';
import {ability,guestJump} from '../../resources/themes/mskba_app/js/court-finishes.js';
import {guestSkills} from '../../resources/themes/mskba_app/js/court-duel.js';
import {createCourtBall} from '../../resources/themes/mskba_app/js/court-ball-game.js';
const ctx=new Proxy({measureText:()=>({width:20}),createLinearGradient:()=>({addColorStop(){}}),createRadialGradient:()=>({addColorStop(){}})},{get:(o,k)=>o[k]??(()=>{})});
class Element{constructor(){this.style={};this.dataset={};}append(){}addEventListener(){}removeEventListener(){}setAttribute(){}removeAttribute(){}querySelector(){return new Element();}remove(){}hasPointerCapture(){return false;}getContext(){return ctx;}}
globalThis.document={createElement:()=>new Element(),createElementNS:()=>new Element()};globalThis.window={addEventListener(){},removeEventListener(){}};
test('guest jump supports the full dunk tier at all generated male heights, with real zone skills',()=>{
 for(let h=180;h<=200;h++)for(const r of [0,.5,.999]){
  const jump=guestJump(h,'male',()=>r);assert.equal(ability(h/100,jump,3.05),4);
  assert.equal(guestSkills(3,jump).jump,jump);assert.equal(guestSkills(3,jump).three,7.5);assert.equal(guestSkills(4,jump).three,9);
 }
});
test('chair quantity, spacing and constrained fit',()=>{
 assert.deepEqual(chairLayout({chair_count:1},2),[0]);
 for(let count=2;count<=5;count++){
  const offsets=chairLayout({chair_count:count,chair_spacing:.5},10);
  assert.equal(offsets.length,count);assert(Math.abs(offsets[1]-offsets[0]-.94)<1e-8);
  assert(Math.abs(offsets[0]+offsets.at(-1))<1e-8);
 }
 assert.equal(chairLayout({chair_count:5,chair_spacing:1},2).length,3);
});
const cfg={L:28,W:15,indoor:true,protectionNets:{end_1:true,end_2:false}};
test('continuous 75% wide net has three connected sections behind the board',()=>{
 const panels=protectionNetLayout(cfg,7.5);assert.equal(panels.length,3);
 const [lower,middle,upper]=panels;
 for(const p of panels){assert.equal(p.width,12);assert.equal(p.color,'#50321f');}
 assert.equal(lower.bottom.y,2.5);assert.equal(upper.top.y,7.5);
 assert(Math.abs(upper.top.x-10.15)<1e-6);
 assert(middle.top.x>12.845,'middle rail behind the board');
 assert(lower.bottom.x>14.4,'canopy reaches almost to wall');
 assert.deepEqual(lower.top.toArray(),middle.bottom.toArray());
 assert.deepEqual(middle.top.toArray(),upper.bottom.toArray());
 const slope=p=>Math.abs(p.top.x-p.bottom.x)/(p.top.y-p.bottom.y);
 assert(slope(lower)>4&&slope(middle)>0&&slope(middle)<slope(upper));
 assert.equal(protectionNetLayout({...cfg,indoor:false},7.5).length,0);
 const model=new Group();const groups=addProtectionNets(model,cfg,7.5);assert.equal(groups.length,3);
 for(const g of groups){assert(g.children[0].isMesh&&g.children[0].geometry.index);assert(g.children[1].userData.ballCollider);assert(!g.children[1].visible);}
});
test('each end has independent color, height, width and wall position with ceiling bounds',()=>{
 const custom={...cfg,protectionNets:{end_1:true,end_2:true},protectionNetSettings:{
  end_1:{color:'#123456',bottom_meters:2.8,width_percent:50,height_meters:3.5,position_percent:100},
  end_2:{color:'#654321',bottom_meters:2,width_percent:25,height_meters:20,position_percent:100}
 }};
 const p=protectionNetLayout(custom,7.5);
 assert.equal(p.length,6);
 assert.equal(p[0].width,8);assert.equal(p[0].bottom.y,2.8);assert.equal(p[0].bottom.z,4);
 assert.equal(p[2].top.y,6.3);assert.equal(p[3].width,4);
 assert.equal(p[3].bottom.z,-6);assert.equal(p[5].top.y,7.5);
 const groups=addProtectionNets(new Group(),custom,7.5);
 assert.equal(groups[0].children[0].material.color.getHexString(),'123456');
 assert.equal(groups[3].children[0].material.color.getHexString(),'654321');
});
test('actual ball rebounds from net behind the hoop, while uncovered sides are open',()=>{
 const model=new Group();addProtectionNets(model,cfg,7.5);
 const ball=createCourtBall({stage:new Element(),scene:new Group(),camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[]});
 try{
  ball.rebuild(cfg,model);ball.setMode(true,true);ball.player.setActor(false);
  ball.player.placeBall(new V(11.5,3.3,0));ball.receiveImpact(new V(12,1,0),new V());
  let bounced=false;for(let i=0;i<60;i++){ball.update(1000/60,{width:800,height:450},true,'ball');if(ball.player.ballVelocity.x<0){bounced=true;break;}}
  assert(bounced,'ball reflected before reaching end wall');
  ball.player.placeBall(new V(14.20,3.8,4));ball.receiveImpact(new V(0,-5,0),new V());
  let canopyBounce=false;for(let i=0;i<30;i++){ball.update(1000/60,{width:800,height:450},true,'ball');if(ball.player.ballVelocity.y>0&&ball.player.ball.y>2.5){canopyBounce=true;break;}}
  assert(canopyBounce,'canopy protects the bench area from a falling ball');
  ball.player.placeBall(new V(11.5,3.3,6.6));ball.receiveImpact(new V(12,1,0),new V());
  for(let i=0;i<17;i++)ball.update(1000/60,{width:800,height:450},true,'ball');
  assert(ball.player.ball.x>13,'uncovered side does not stop ball');
 }finally{ball.dispose();}
});

test('wall and ceiling baskets divide the protective net around the actual board on both ends',()=>{
 for(const mount of ['wall','ceiling']){
  const custom={...cfg,mount,protectionNets:{end_1:true,end_2:true}};
  const panels=protectionNetLayout(custom,7.5);assert.equal(panels.length,12);
  for(const side of ['end_1','end_2']){
   const p=panels.filter(p=>p.side===side);
   assert.equal(p.length,6);
   for(const q of p){
    assert.equal(q.width,5);
    assert(Math.abs(q.bottom.z)-q.width/2>=NET_BOARD_GAP/2-1e-8);
   }
   for(const offset of [0,3]){
    assert.deepEqual(p[offset].top.toArray(),p[offset+1].bottom.toArray());
    assert.deepEqual(p[offset+1].top.toArray(),p[offset+2].bottom.toArray());
   }
  }
  const half=protectionNetLayout({...custom,half:true},7.5);
  assert.equal(half.filter(p=>p.side==='end_1').length,3);
  assert.equal(half.filter(p=>p.side==='end_2').length,6);
  const shifted=protectionNetLayout({...cfg,mount,protectionNetSettings:{end_1:{width_percent:25,position_percent:100}}},7.5);
  assert.equal(shifted.length,3);assert.equal(shifted[0].width,4);
  assert.equal(shifted[0].bottom.z,6);
 }
 assert.equal(protectionNetLayout({...cfg,mount:'mobile'},7.5).length,3);
 assert.equal(protectionNetLayout({...cfg,mount:'fixed'},7.5).length,3);
});
test('split net physics reflect from either wing and leave the centre opening unobstructed',()=>{
 const custom={...cfg,mount:'wall'},model=new Group();
 const groups=addProtectionNets(model,custom,7.5);assert.equal(groups.length,6);
 const ball=createCourtBall({stage:new Element(),scene:new Group(),camera:new OrthographicCamera(-16,16,9,-9),orbit:{enabled:true},request(){},reduce:true,ballId:1,peers:()=>[]});
 try{
  ball.rebuild(custom,model);ball.setMode(true,true);ball.player.setActor(false);
  for(const z of [-3,3]){
   ball.player.placeBall(new V(11.5,3.3,z));ball.receiveImpact(new V(12,1,0),new V());
   let bounced=false;for(let i=0;i<17;i++){ball.update(1000/60,{width:800,height:450},true,'ball');if(ball.player.ballVelocity.x<0){bounced=true;break;}}
   assert(bounced,'each protective wing reflects the ball');
  }
  ball.player.placeBall(new V(11.5,3.3,0));ball.receiveImpact(new V(12,1,0),new V());
  for(let i=0;i<17;i++)ball.update(1000/60,{width:800,height:450},true,'ball');
  assert(ball.player.ball.x>13,'real gap does not have any invisible net collider');
 }finally{ball.dispose();}
});

test('net flex crosses a rounded seam locally, then returns exactly to rest',()=>{
 const model=new Group(),panels=addProtectionNets(model,cfg,7.5);
 const attributes=panels.map(p=>p.children[0].geometry.attributes.position);
 const rest=attributes.map(a=>a.array.slice());
 assert.equal(model.userData.updateProtection(16),false);
 const joint=protectionNetLayout(cfg,7.5)[0].top;
 panels[0].children[1].userData.netImpact(joint,new V(0,1,0),9);
 assert(model.userData.updateProtection(90));
 for(const i of [0,1]){
  const a=attributes[i];
  assert(a.array.some((v,k)=>v<rest[i][k]-.04));
  for(let k=0;k<a.count;k++)if(Math.abs(a.getZ(k))>1)assert.equal(a.getY(k),rest[i][3*k+1]);
 }
 assert.deepEqual(attributes[2].array,rest[2]);
 model.userData.updateProtection(500);
 attributes.forEach((a,i)=>assert.deepEqual(a.array,rest[i]));
 assert.equal(model.userData.updateProtection(16),false);
});

import {createCourtBench} from '../../resources/themes/mskba_app/js/court-bench.js';
import {Mesh,BoxGeometry} from 'three';
test('net rescue uses free support and refuses occupied chair, table and unreachable jump',()=>{
 const bench=createCourtBench(new Group(),()=>{}),model=new Group();
 const chair=new Mesh(new BoxGeometry(.44,.06,.44));
 chair.name='bench-seat';chair.position.set(13.9,.46,0);chair.userData={chair:true,orientation:'short'};
 const table=new Mesh(new BoxGeometry(.55,.65,1));table.position.set(13.9,.325,2);table.userData.courtTableObstacle=true;
 model.add(chair,table);bench.rebuild(cfg,model);
 const at=new V(14,3.35,0);
 assert(bench.netSupport(at,.73,3));
 assert(!bench.netSupport(at,.36,3));
 assert(!bench.netSupport(new V(14,3.35,2),.9,3));
 assert(bench.reserveSeat({feet:new V(13.2,0,0)}));
 assert(!bench.netSupport(at,.73,3));
 bench.releaseSeat();assert(bench.netSupport(at,.73,3));
});
