import fs from 'node:fs';
import assert from 'node:assert/strict';
import {arrivalEntryPlan,arrivalDoorReady,requestArrivalDoor} from '../../resources/themes/mskba_app/js/court-arrival-entry.mjs';
const source=fs.readFileSync(new URL('../../resources/themes/mskba_app/js/court-ball-game.js',import.meta.url),'utf8');
const tick=source.slice(source.indexOf('    function tickArrival(dt){'),source.indexOf('    function nearbyPortal(',source.indexOf('    function tickArrival(dt){')));
const spawn=source.slice(source.indexOf('        spawnAtEntrance(){'),source.indexOf('        roomAim,',source.indexOf('        spawnAtEntrance(){')));
assert.match(tick,/entry-open/); assert.match(spawn,/arrivalEntryPlan/);
class V {
 constructor(x=0,y=0,z=0){Object.assign(this,{x,y,z});}
 clone(){return new V(this.x,this.y,this.z)}
 set(x,y,z){Object.assign(this,{x,y,z});return this}
 setY(y){this.y=y;return this}
 copy(v){return this.set(v.x,v.y,v.z)}
 sub(v){this.x-=v.x;this.y-=v.y;this.z-=v.z;return this}
 addScaledVector(v,k){this.x+=v.x*k;this.y+=v.y*k;this.z+=v.z*k;return this}
 length(){return Math.hypot(this.x,this.y,this.z)}
 normalize(){const l=this.length();if(l){this.x/=l;this.y/=l;this.z/=l;}return this}
 applyAxisAngle(){return this}
}
const run=new Function('arrivalEntryPlan','arrivalDoorReady','requestArrivalDoor','V','assert','outward','direction','absent','blocked',`
const THREE={Vector3:V,MathUtils:{lerp:(x,y,t)=>x+(y-x)*t}};
let tickTime=0,arrival=null,firstMove=null,firstOpen=null,events=[],entryStart=null,completed=false;
const feet=new V(),cfg={L:28,W:15};
const leafState={width:1.2,sign:outward,swingSign:outward,open:absent,target:absent,progress:absent?1:0,absent};
const opening={left:-.6,right:.6,outward,doorSwing:direction};
const door={name:'long_1',userData:{entrance:opening},localToWorld:v=>v,worldToLocal:v=>v};
const portal={group:door,opening,leaf:{userData:{doorLeaf:leafState}}},passages=[portal];
const athlete={physicalWidth:1,orient(){},walk(dir,travel){if(travel>1e-8){firstMove??=tickTime;feet.addScaledVector(dir,travel);events.push({t:tickTime,depth:feet.z*outward});}},tick(){}};
const player={stop(){}};
function request(){}
function stopAmbient(){completed=true}
function nextExercise(){throw Error('Human must not warm up')}
function entryReady(){return true}
function openAway(d,z){assert.equal(Math.sign(z),direction==='outward'?-outward:outward);if(d.target||d.absent)return;firstOpen??=tickTime;d.swingSign=Math.sign(z);d.target=true;}
function ambientTravel(dir,travel){
 const depth=feet.z*outward,newDepth=(feet.z+dir.z*travel)*outward;
 if(blocked&&tickTime<3)return 0;
 // The actual collision layer is respected. Simulate a closed leaf at z=0.
 if(!leafState.open&&depth>0&&newDepth<.31)return Math.max(0,depth-.31);
 return travel;
}
${tick}
const handler={${spawn} roomAim:null};
handler.spawnAtEntrance();entryStart=feet.z*outward;completed=false;
for(let i=0;i<2000&&arrival;i++){
 tickTime=i*.02;
 if(leafState.target&&!leafState.open){leafState.progress=Math.min(1,leafState.progress+.035);leafState.open=leafState.progress>=.995;}
 tickArrival(.02);
}
return {firstMove,firstOpen,entryStart,completed,events,feet:feet.z*outward};
`);
for(const outward of [-1,1]) for(const direction of ['inward','outward']){
 const p=arrivalEntryPlan({outward,left:-.6,right:.6,doorSwing:direction},{sign:outward,swingSign:outward},1);
 assert.equal(p.pull,direction==='outward');assert.equal(p.firstPhase,p.pull?'entry-open':'entry-approach');
 assert.ok(Math.abs((p.startDepth-p.thresholdDepth)-1.34)<1e-9);
 const r=run(arrivalEntryPlan,arrivalDoorReady,requestArrivalDoor,V,assert,outward,direction,false,false);
 assert.equal(r.completed,true);assert.ok(r.entryStart>1.8);assert.ok(r.feet<-4.5);
 assert.ok(direction==='outward'?r.firstOpen<r.firstMove:r.firstMove<r.firstOpen);
 assert.ok(r.events.every((e,i)=>i===0||e.depth<=r.events[i-1].depth+1e-9));
 console.log('PASS',outward,direction,'first open',r.firstOpen,'first movement',r.firstMove,'completed',r.feet.toFixed(2));
}
const empty=run(arrivalEntryPlan,arrivalDoorReady,requestArrivalDoor,V,assert,1,'inward',true,false);
assert.equal(empty.firstOpen,null);assert.equal(empty.completed,true);
const delayed=run(arrivalEntryPlan,arrivalDoorReady,requestArrivalDoor,V,assert,1,'inward',false,true);
assert.ok(delayed.firstMove>=3&&delayed.firstOpen>3);assert.equal(delayed.completed,true);
const wide=arrivalEntryPlan({outward:1,left:-3,right:3,doorSwing:'outward'},{sign:1,swingSign:1},1);
assert.ok(Math.hypot(wide.stageX+3,wide.startDepth)>6.34);
console.log('PASS absent leaf, obstruction delay, wide pull sweep');
