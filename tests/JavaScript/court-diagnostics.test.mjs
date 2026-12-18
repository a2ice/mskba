import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createCourtDiagnostics,createGpuTimer} from '../../resources/themes/mskba_app/js/court-diagnostics.js';
import {createSimulationClock,advanceLocalBalls,createPracticePacer,createFramePacer} from '../../resources/themes/mskba_app/js/court-performance.js';
test('disabled diagnostics do not read the clock in frame path',()=>{
 let calls=0;const d=createCourtDiagnostics(()=>{calls++;return 0;});
 d.beginFrame();const t=d.begin();d.end('x',t);d.frame(16);d.sample({drawCalls:100});d.photo(true,{photoTotalMs:50});d.gpu(2);
 assert.equal(calls,0);assert.equal(d.enabled,false);
});
test('aggregates exclusive phase timings, frame CPU, photo stalls and samples',()=>{
 let now=0;const d=createCourtDiagnostics(()=>now);d.start();
 for(let i=0;i<60;i++){
  d.beginFrame();let t=d.begin();now+=2;d.end('physicsMs',t);t=d.begin();now+=3;d.end('actorVisualMs',t);
  d.frame(1000/30);now+=1000/30-5;
 }
 d.photo(true,{photoReadbackMs:12,photoTotalMs:20});
 d.photo(false,{photoTotalMs:4});d.sample({drawCalls:100,mode:'free'});d.sample({drawCalls:200,mode:'team'});
 d.gpu(4);d.stop();const r=d.report();
 assert.equal(r.frames,60);assert.equal(r.fps,30);assert.equal(r.activeSeconds,2);assert.equal(r.metrics.physicsMs.mean,2);
 assert.equal(r.metrics.actorVisualMs.mean,3);assert.equal(r.metrics.frameCpuMs.mean,5);assert.equal(r.metrics.frameIntervalMs.p95UpperMs,40);
 assert.equal(r.photos,2);assert.equal(r.photoFailures,1);assert.equal(r.metrics.photoReadbackMs.mean,12);
 assert.equal(r.sampleSummary.drawCalls.mean,150);assert.equal(r.last.mode,'team');assert.equal(r.metrics.gpuMainMs.mean,4);
 d.start();assert.equal(d.report().frames,0);assert.deepEqual(d.report().metrics,{});
});
test('GPU timer never reads unfinished result, one pending query, drops disjoint',()=>{
 const seen=[],events=[];let ready=false,disjoint=false;
 const gl={QUERY_RESULT_AVAILABLE:1,QUERY_RESULT:2,
 getExtension:()=>({GPU_DISJOINT_EXT:3,TIME_ELAPSED_EXT:4}),createQuery:()=>({}),beginQuery:()=>events.push('begin'),endQuery:()=>events.push('end'),deleteQuery:()=>events.push('delete'),getParameter:()=>disjoint,
 getQueryParameter:(_,kind)=>{if(kind===1)return ready;assert.equal(ready,true);events.push('read');return 5000000;}};
 const t=createGpuTimer(gl,n=>seen.push(n));
 t.begin(0);t.end();t.begin(250);t.begin(500);assert.deepEqual(events,['begin','end']);
 ready=true;t.begin(750);t.end();assert.deepEqual(seen,[5]);disjoint=true;t.begin(1000);assert.deepEqual(seen,[5]);t.dispose();
 assert.equal(events.filter(x=>x==='read').length,1);
});
test('unsupported GPU timer degrades without calling query methods',()=>{
 const t=createGpuTimer({getExtension:()=>null},()=>assert.fail('unexpected GPU sample'));assert.equal(t.available,false);
 t.begin(0);t.end();t.dispose();
});
test('instrumented fixed-step engine preserves update order and counters',()=>{
 function run(diagnostics){
  const events=[];const a={player:{sceneVisible:true,airborne:true},collisionBody:()=>null,update:(dt,v,p,phase)=>{events.push([dt,phase]);return false;},active:()=>true};
  const r=advanceLocalBalls([a],createSimulationClock(),1000/30,{},()=>{},()=>events.push('input'),diagnostics);
  return {events,r};
 }
 const d=createCourtDiagnostics();d.start();assert.deepEqual(run(d),run(null));assert.deepEqual(run(d).r.counts,{actorSteps:2,actorCalls:2,ballCalls:2});
});

test('eco idle cuts draws without losing clock steps and wakes on first input',()=>{
 const idle=createPracticePacer(),pacer=createFramePacer(),clock=createSimulationClock();
 let frames=0,steps=0,last=0;
 for(let i=0;i<=480;i++){
  const t=i*1000/60;
  if(!pacer.accept(t,idle.resting?15:30))continue;
  if(t>4000)frames++;
  clock.advance(t-last,()=>steps++);last=t;
  const was=idle.resting;idle.observe(t,false);
  if(was!==idle.resting){pacer.reset();pacer.accept(t,15);}
 }
 assert.equal(frames,60);assert.equal(steps,480);
 assert.equal(idle.wake(),true);pacer.reset();
 assert.equal(pacer.accept(8016,30),true);
 assert.equal(idle.wake(),false);
 for(let i=0;i<20;i++){
  idle.observe(0,false);idle.observe(4000,false);assert.equal(idle.resting,true);
  idle.observe(4050,true);assert.equal(idle.resting,false);
  idle.observe(12000,true);assert.equal(idle.resting,false);idle.reset();
 }
});
