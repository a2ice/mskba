import {test} from 'node:test';
import assert from 'node:assert/strict';
import {Vector3 as V} from 'three';
import {FORCED_REST_TARGET,recoverEnergy,gaitAdvance,gaitTarget,phoneSegmentHit} from '../../resources/themes/mskba_app/js/court-recovery.js';
import {planRecorderRoute,courtSafeSegment,outsideCourt} from '../../resources/themes/mskba_app/js/court-recorder-route.js';
import {benchTravel} from '../../resources/themes/mskba_app/js/court-bench.js';
test('forced recovery reaches 50 in the old 10-second recovery window, normal rest is unchanged',()=>{
 let e=10;for(let i=0;i<600;i++)e=recoverEnergy(e,1/60,true);
 assert(Math.abs(e-FORCED_REST_TARGET)<1e-8);
 assert.equal(recoverEnergy(10,10,false),25);
 assert.equal(recoverEnergy(99,2,true),100);
});
test('slow gait foot displacement remains proportional to distance',()=>{
 for(const speed of [.12,.3,.8,1.6,4]){
   const gait=gaitTarget(speed),m=speed/60,phase=gaitAdvance(m,1.34,1,gait);
   assert(gait>=.35);assert(Math.abs(phase*1.34*gait-m)<1e-9);
 }
 assert.equal(gaitTarget(0),0);assert.equal(gaitAdvance(0,1.34,1,0),0);
});
test('swept phone contact catches fast crossing and rejects a nearby miss',()=>{
 const center=new V(0,1.4,0);
 assert(phoneSegmentHit(new V(-1,1.4,0),new V(1,1.4,0),center));
 assert(!phoneSegmentHit(new V(-1,1.4,.4),new V(1,1.4,.4),center));
});
test('recorder rejects blocked destination, reroutes around obstacle, and waits if no view',()=>{
 const cfg={L:28,W:15,indoor:false},from=new V(0,0,7.86),focus=new V(0,1,2);
 const wall={min:new V(1,0,7.5),max:new V(3,3,8.2)};
 const clear=(a,b)=>{const dir=b.clone().sub(a).setY(0),d=dir.length();return courtSafeSegment(a,b,cfg)&&(d<.005||benchTravel(a,dir.normalize(),d,[wall],.2)>=d-.005);};
 const view=(a,b)=>a.x<0;
 const route=planRecorderRoute(cfg,.315,from,focus,clear,view,[],1);
 assert(route.length);assert(route.at(-1).x<0);
 let prev=from;for(const p of route){assert(outsideCourt(p,cfg));assert(clear(prev,p));prev=p;}
 assert.deepEqual(planRecorderRoute(cfg,.315,from,focus,clear,()=>false),[]);
});
