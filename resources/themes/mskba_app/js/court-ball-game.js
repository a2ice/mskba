import {energyFactor as fatigueFactor,pushCost,impactCost} from './court-energy.js';
import {createAggression} from './court-aggression.js';
import {recoverAtRate} from './court-recovery.js';
import {warmupLooks,randomBotBuild} from './court-outfit.js';
import {createGuide} from './court-guide.js';
import {createCourtStatistic,STATISTIC_ID} from './court-statistic.js';
import {cylinderDistance} from './court-seating.js';
import {guestSkills} from './court-duel.js';
import {createIndependentPractice} from './court-independent-practice.js';
import {aimRoomLight,nearRoomLight} from './court-room-light.js';
import {allocateLockerGuests,lockerLabel,openAway} from './court-lockers.js';
import {doorStep,pushDistance,closeByPush} from './court-door-motion.js';
import {arrivalEntryPlan,arrivalDoorReady,requestArrivalDoor} from './court-arrival-entry.mjs';
import {createCourtVisibility,quietTrainingArea} from './court-visibility.js';
import {FORCED_REST_TARGET,recoverEnergy} from './court-recovery.js';
import {isCourtGameActive,courtGameHash,courtViewFromHash} from './court-game-url.js';
import {passImpact} from './court-pass-impact.mjs';
import {relativeNormalSpeed,createFinishRun,actorHitDistance,createActorTap,warmupJumpMetres,finishStride} from './court-gameplay-06a.mjs';
import {createRunShoveTracker,runShoveStrength} from './court-run-shove.mjs';
import {pickExercise,rollSeconds,HOP_PERIOD,extraWarmupValue} from './court-warmup-extra.js';
import {mergeBotChanges,organizeMembers,createTeammateProgress} from './court-team-roster.js';
import {selectBehindReceiver,behindPassPlan,behindSide,behindReleaseTime} from './court-directed-pass.js';
import {createSimulationClock,advanceLocalBalls,collideLocalBalls} from './court-performance.js';
import {createCourtView} from './court-view.js';
import {createCourtBench,benchTravel} from './court-bench.js';
import {bodyContactRadius,createContact,createDuel,crossStroke,runningFinish} from './court-duel.js';
import {ability,dunkPlan,layupFlight,guestJump,runningFinishPower} from './court-finishes.js';
import {createAthlete,catchInReach,dunkForward} from './court-athlete.js';
import * as THREE from 'three';
import {passSpeed,longPassLaunch,passElevation,assistedVelocity,dribbleSpeed,intendedTarget,shotProfile,attemptProfile,behindRim,overBoardFlight} from './court-game-rules.js';
import {createCourtPlayerPanel} from './court-game-players.js';
import {createCourtLive} from './court-game-live.js';
import {createBallPlayback} from './court-game-playback.js';

const R = .12, G = 9.81, STEP = 1/240, LIMIT = 70;
const defaultAtlas = '/images/court-ball-16.webp';


// Camera-relative aim in either direction. The maximum
// unobstructed ground-to-ground range at 60 degrees is 2/3 court length.
function groundDirection(dx,dy,camera) {
    const right=new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld,0);
    right.y=0;right.normalize();
    const forward=camera.getWorldDirection(new THREE.Vector3());
    const elevation=Math.max(.2,Math.abs(forward.y)); forward.y=0;forward.normalize();
    const direction=right.multiplyScalar(dx).addScaledVector(forward,-dy/elevation);
    return direction.normalize();
}
export function shotVelocity(dx,dy,camera,length) {
    const direction=groundDirection(dx,dy,camera);
    if(direction.lengthSq()<1e-8)return direction;
    const power=Math.min(1,Math.hypot(dx,dy)/LIMIT);
    const range=length*2/3*power*power;
    // Solve the range equation from the actual resting ball height.
    const angle=Math.PI/3; const speed=Math.sqrt(G*range/Math.sin(2*angle));
    direction.normalize().multiplyScalar(speed*Math.cos(angle));
    direction.y=speed*Math.sin(angle);
    return direction;
}

import {pointsForShot} from './court-game-rules.js';
export {pointsForShot};

export function createCourtBall({stage,scene,camera,orbit,request,reduce,visibility=null,trainingSleep=()=>false,onScore=()=>{},onHoopContact=()=>{},onShot=()=>{},atlasUrl=defaultAtlas,ballId=1,getSkills=()=>null,startAttempt=()=>null,teamRim=()=>null,sharedBall=()=>false,dualBalls=()=>false,canShoot:matchCanShoot=()=>true,canClaim=()=>true,teamBallMode=()=>false,practiceSpare=()=>false,competitive=()=>false,timeoutActive=()=>false,inboundFor=()=>false,mayPass=()=>true,onPassReleased=()=>{},independentFree=()=>false,independentPickup=()=>false,onIndependentCatch=()=>{},casualPass=()=>false,ambientAllowed=()=>false,visitDesk=()=>null,catchDesk=()=>false,catchBench=()=>false,hitRecorder=()=>false,benchBoxes=()=>[],pickBall=()=>{},portrait=()=>null,portraitFallback=()=>null,entryReady=()=>true,peers=()=>[],contactPeers=peers,friendlyContact=()=>false,onBlocked=()=>{},isBot=()=>false,isRemoteControlled=()=>false,menu=()=>{},closeView=()=>false,overview=()=>!closeView(),exit=()=>{},isSelected=()=>true,onBlur=()=>{},onSelect=()=>{},onGameplay=()=>{},onAimChange=active=>{orbit.enabled=!active;}}) {
    const accent=['#e98a32','#428eea','#48aa6d','#bc4545'][ballId-1]||'#e98a32';
    const group=new THREE.Group();scene.add(group);
    const athlete=createAthlete(group,ballId,accent,request,visibility);
    let independentReserve=false,practiceTarget=null,practiceSleeping=false,replyPass=false;
    let energy=100,restTarget=0,forcedRest=false,arrival=null,inactiveHold=null,longPass=null,shove=null,fall=null,reaction=null,shoveCooldown=0;
    const aggression=createAggression();
    const energyFactor=()=>fatigueFactor(energy);
    const effectiveSkills=()=>{const skills=getSkills();return skills?Object.fromEntries(Object.entries(skills).map(([k,v])=>[k,typeof v==='number'?v*energyFactor():v])):null;};
    let actorEnabled=true,seatState=null,alley=null,alleyTarget=null,retreat=null,spareBall=false,footPass=false,fingerSpin=false;
    const canShoot=()=>!timeoutActive()&&(spareBall||matchCanShoot());
    const canReceive=p=>!timeoutActive()&&!p.leaving&&p.hasActor&&(spareBall?(p.id===1||practiceSpare()&&canClaim(p.id)):!p.spareBall&&canClaim(p.id));
    const feet=athlete.feet,contact=createContact(ballId,athlete,contactPeers,constrain,{friendly:(a,b)=>!a?.spectator&&!b?.spectator&&friendlyContact(a,b),onBlocked:other=>{if(!other.spectator)onBlocked(player,other);}});
    const layupDirection=new THREE.Vector3();
    let layupTravel=0;
    let parked=false,defending=false,guardPoint=null,drive=null,lastFinish=null,lastDunk=null,remotePush=[0,0],idleTime=0;
    let runningTime=0,stoppedByContact=false,defenseAge=0,defenseFrame=-1;
    let bodyWalls=[],door=null,doorLeaf=null,doorCollider=null,passages=[],ballRoomVolumes=[],headingLock=null,swipe=0,recovery=0,exitPending=false,blocked=false;
    const tmpDoor=new THREE.Vector3(),jumpIntent=new THREE.Vector3();
    const bodyRadius=()=>bodyContactRadius(athlete.physicalWidth);
    const idleDelay=()=>3+Math.random()*4;
    const runShove=createRunShoveTracker();
    let groundedExercises=0;
    let ambient=null,idleWarmTime=0,idleWarmDelay=idleDelay(),lastExercise=null,ambientAvoid=null,ambientAvoidTime=0;
    let attentionPoint=null,attentionTime=0,attentionYaw=0;
    function contextAttention(point){
        if(!point){attentionPoint=null;attentionTime=0;return;}
        if(!attentionPoint){attentionTime=0;stopAmbient();player.guard(null);player.stop();}
        attentionPoint=point.clone();
    }
    function tickAttention(dt){
        if(!attentionPoint){attentionYaw*=Math.exp(-dt*10);athlete.attentionYaw=attentionYaw;return false;}
        if(!player.contextIdle){contextAttention(null);return false;}
        attentionTime+=dt;
        const direction=attentionPoint.clone().sub(feet).setY(0);
        if(direction.lengthSq()<.002)return false;
        if(attentionTime>=.75&&!turnAway&&warmupClearance(direction.normalize(),.72)>=.70)athlete.face(direction,dt);
        const angle=Math.atan2(direction.x,direction.z)-athlete.heading;
        const target=THREE.MathUtils.clamp(Math.atan2(Math.sin(angle),Math.cos(angle)),-1.35,1.35);
        attentionYaw+=(target-attentionYaw)*(1-Math.exp(-dt*12));athlete.attentionYaw=attentionYaw;
        return true;
    }
    function nextExercise(){
        const {kind,remaining}=pickExercise(isBot(),lastExercise,Math.random,groundedExercises>0);lastExercise=kind;
        athlete.warmup(0);
        const duration=kind==='head-roll'?2*rollSeconds+.5+Math.random()*.5:
            kind==='toe-hops'?(2+Math.floor(Math.random()*4))*HOP_PERIOD:kind==='fatigue-stretch'?3.2:kind==='idle'?1.5+Math.random()*5:2+Math.random()*2;
        ambient={kind,time:0,duration,started:false,remaining};
    }
    const ambientEligible=()=>ambientAllowed(player)&&actorEnabled&&controllable&&!arrival&&!seatState&&!restTarget&&!fall&&!shove&&!reaction&&!held&&!dribbling&&!inactiveHold&&!longPass&&!athlete.busy&&(!athlete.jumping||ambient?.kind==='jump')&&!athlete.feint&&!aim&&!defending&&!swipe&&!drive&&!alley&&!retreat&&!openingKick&&!photoPose&&!leafletPose&&!athlete.supported;
    function stopAmbient(reset=true){
        if(ambient){ambient.visit?.end();ambient=null;athlete.warmup(0);}
        if(reset){idleWarmTime=0;idleWarmDelay=idleDelay();}
    }
    function ambientTravel(dir,distance){
        // No intentional shove during arrival or warm-up. Check the same
        // physical walls, door and swept player bodies as normal movement.
        return bodyTravel(dir,distance,false);
    }
    function ambientWalk(goal,dt,avoid=true,speed=1.35){
        const delta=goal.clone().sub(feet).setY(0),distance=delta.length();
        if(distance<.10){athlete.walk(new THREE.Vector3(),0,dt);return true;}
        const dir=delta.normalize(),step=Math.min(distance,dt*speed);
        let travel=ambientTravel(dir,step);
        ambientAvoidTime=Math.max(0,ambientAvoidTime-dt);
        if(avoid&&distance>.22&&ambientAvoidTime>0){
            if(ambientAvoid){dir.copy(ambientAvoid);travel=ambientTravel(dir,step);}
            else if(travel<step*.8)travel=0;
        }else if(avoid&&travel<step*.30){
            ambientAvoid=null;ambientAvoidTime=.65;
            for(const angle of [Math.PI/4,Math.PI/2,-Math.PI/4,-Math.PI/2].map(a=>a*(ballId%2?1:-1))){
                const side=dir.clone().applyAxisAngle(new THREE.Vector3(0,1,0),angle);
                const end=feet.clone().addScaledVector(side,step);
                if(constrain(end).distanceToSquared(feet)<step*step*.8)continue;
                const allowed=ambientTravel(side,step);
                if(allowed>step*.65){ambientAvoid=side;dir.copy(side);travel=allowed;break;}
            }
            if(!ambientAvoid)travel=0;
        }
        athlete.walk(dir,travel,dt);constrain(feet);return false;
    }
    function chatWith(other,reply,duration){
        if(!isBot()||!ambientEligible()||!other?.visible||other.feet.distanceTo(feet)>2.1)return false;
        if(ambient?.visit||ambient?.kind==='chat')return false;
        ambient={kind:'chat',partner:other.id,reply,time:0,duration,gesture:Math.random()<.35,gestureAt:.35+Math.random()*.45,gestureLength:.55+Math.random()*.6};
        athlete.warmup(0);request();return true;
    }
    function chooseAmbient(){
        if(isBot()&&ambientEligible()){
            const neighbors=peers().filter(p=>p!==player&&p.ai&&p.visible&&p.warming&&p.feet.distanceTo(feet)>.65&&p.feet.distanceTo(feet)<2.1);
            const roll=Math.random();
            const visit=roll<.20?visitDesk(player):null;
            if(visit){
                ambient={kind:'desk',visit,time:0,duration:12};
                athlete.warmup(0);return;
            }
            if(roll<.42&&neighbors.length){
                const other=neighbors[Math.floor(Math.random()*neighbors.length)],duration=3.5+Math.random()*3;
                if(other.chatWith(player,true,duration)&&chatWith(other,false,duration))return;
            }
            if(roll<.67&&cfg){
                const angle=Math.random()*Math.PI*2,distance=1.5+Math.random()*3;
                const goal=constrain(feet.clone().add(new THREE.Vector3(Math.cos(angle)*distance,0,Math.sin(angle)*distance)));
                if(goal.distanceTo(feet)>1){ambient={kind:'walk',goal,time:0,duration:3+Math.random()*3};athlete.warmup(0);return;}
            }
        }
        nextExercise();
    }
    // Static geometry only. A teammate is not a wall, even when very close.
    function warmupClearance(dir,range){
        const end=constrain(feet.clone().addScaledVector(dir,range));
        return Math.min(end.sub(feet).dot(dir),staticTravel(dir,range));
    }
    let escapeTime=0,escapeDir=null,blockedFor=0;
    let turnAway=null,probeDelay=0,stillSeconds=0,waitingRoll=false;
    const stillAt=new THREE.Vector3();
    function warmupPosture(dt){
        if(waitingRoll&&(!isBot()||!ambientAllowed(player)||!restTarget&&!attentionPoint&&!contact.waiting)){
            if(athlete.warmupTime>=15&&ambient?.kind!=='head-roll')athlete.warmup(0);
            waitingRoll=false;stillSeconds=0;
        }
        if(!isBot())return;
        if(!ambientAllowed(player)||!actorEnabled||!controllable||held||dribbling||fall||shove||reaction||aim||athlete.busy||photoPose||leafletPose||defending){
            turnAway=null;stillSeconds=probeDelay=0;return;
        }
        const moved=stillAt.distanceToSquared(feet)>.04**2;
        if(moved)stillAt.copy(feet);
        const exercising=ambient&&!['idle','walk','chat'].includes(ambient.kind);
        stillSeconds=moved||exercising||athlete.jumping?0:stillSeconds+dt;
        // Keep recovery and attention intact; only animate the head during long waits.
        if(stillSeconds>=7.5){
            if(ambientEligible()&&!attentionPoint&&!contact.waiting){
                player.stop();player.guard(null);
                ambient={kind:'head-roll',time:0,duration:2*rollSeconds+.5+Math.random()*.5};
                lastExercise=ambient.kind;stillSeconds=0;athlete.warmup(0);
            }else{
                waitingRoll=true;
                const time=stillSeconds-7.5,duration=2*rollSeconds+.75;
                athlete.warmup(extraWarmupValue('head-roll',time,duration));
                if(time>=duration){athlete.warmup(0);stillSeconds=0;waitingRoll=false;}
            }
        }
        if(moved||athlete.jumping){turnAway=null;probeDelay=.15;blockedFor=0;return;}
        if(ambient?.visit){turnAway=null;blockedFor=0;return;}
        if(arrival||departure||seatState||escapeTime>0)return;
        blockedFor+=dt;
        if(doorRoute&&blockedFor<2)return;
        probeDelay-=dt;
        if(!turnAway&&probeDelay<=0){
            probeDelay=.35;
            const front=new THREE.Vector3(Math.sin(athlete.heading),0,Math.cos(athlete.heading));
            if(warmupClearance(front,.72)<.70){
                let best=-Infinity;
                for(const angle of [Math.PI,Math.PI*.75,-Math.PI*.75,Math.PI/2,-Math.PI/2]){
                    const dir=front.clone().applyAxisAngle(new THREE.Vector3(0,1,0),angle);
                    const gap=warmupClearance(dir,1.4);
                    if(gap>best+.01){best=gap;turnAway=dir;}
                }
                if(best>.48&&!attentionPoint&&!restTarget&&!contact.waiting){
                    escapeTime=Math.min(.70,(best-.12)/1.7);escapeDir=turnAway.clone();
                    doorRoute=null;blockedFor=0;player.guard(null);stopAmbient();
                }else if(ambient?.kind==='walk')nextExercise();
                if(guardPoint&&!contact.waiting)player.guard(null);
            }
        }
        if(turnAway){
            athlete.face(turnAway,dt);
            if(turnAway.x*Math.sin(athlete.heading)+turnAway.z*Math.cos(athlete.heading)>.999){turnAway=null;probeDelay=.5;}
        }
    }
    function tickAmbient(dt,engaged=false){
        if(tickAttention(dt)){stopAmbient(false);return;}
        if(engaged||!ambientEligible()){if(ambient||idleWarmTime)stopAmbient();return;}
        if(!ambient){
            idleWarmTime+=dt;
            if(!isBot()&&idleWarmTime<idleWarmDelay)return;
            nextExercise();
        }
        const a=ambient;a.time+=dt;
        if(a.visit){
            const v=a.visit;
            if(!v.valid()||a.time>=a.duration){stopAmbient();nextExercise();return;}
            if(a.kind==='desk'){
                const delta=v.goal.clone().sub(feet).setY(0),d=delta.length();
                if(d>.32){
                    const dir=delta.normalize(),step=Math.min(d,dt*1.5);
                    const allowed=ambientTravel(dir,step);
                    a.blocked=allowed<step*.7?(a.blocked??0)+dt:0;
                    if(a.blocked>1){stopAmbient();nextExercise();return;}
                    athlete.walk(dir,allowed,dt);constrain(feet);return;
                }
                Object.assign(a,{kind:'chat',time:0,duration:4.5+Math.random()*2,gesture:true,gestureAt:.4,gestureLength:.9});
            }
            athlete.face(v.point.clone().sub(feet).setY(0).normalize(),dt);
            v.listen(a.time>=a.duration*.48);
            return;
        }
        if(a.kind==='walk'){
            const delta=a.goal.clone().sub(feet).setY(0),distance=delta.length();
            if(distance<.10||a.time>=a.duration){chooseAmbient();return;}
            const dir=delta.normalize(),step=Math.min(distance,dt*1.35);
            if(handleBotDoor(dir,dt))return;
            if(warmupClearance(dir,.22)<.20){nextExercise();return;}
            // Warm-up strolls do not need competitive path finding. Stop
            // against a body, then resume only when a clear step is available.
            const allowed=ambientTravel(dir,step);
            if(allowed<step*.85){a.blocked=(a.blocked??0)+dt;a.clear=0;}
            else if(a.blocked){a.clear=(a.clear??0)+dt;if(a.clear>=.22)a.blocked=0;}
            athlete.walk(dir,a.blocked?0:allowed,dt);
            if(a.blocked>1.8){ambient={kind:'idle',time:0,duration:1.2+Math.random()*1.8};athlete.warmup(0);}
        }else if(a.kind==='chat'){
            const other=peers().find(p=>p.id===a.partner&&p.visible&&p.warming);
            if(!other||other.feet.distanceTo(feet)>2.4||a.time>=a.duration){chooseAmbient();return;}
            const toward=other.feet.clone().sub(feet).setY(0).normalize();
            if(!turnAway&&warmupClearance(toward,.72)>=.70)athlete.face(toward,dt);
        }else if(a.kind==='jump'){
            if(!isBot()){nextExercise();return;}
            if(a.remaining&&(!athlete.jumping||a.started&&athlete.landing)){
                player.stop();momentum.setScalar(0);athlete.warmup(7);
                athlete.jump(false,0,warmupJumpMetres(athlete.jumpCm)*100,a.started);
                a.started=true;a.remaining--;
            }else if(!a.remaining&&!athlete.jumping){
                athlete.warmup(0);chooseAmbient();
            }
        }else{
            const phase=THREE.MathUtils.clamp(a.time/a.duration,0,1);
            const value=a.kind==='left'?phase*2.99:a.kind==='right'?3+phase*2.99:a.kind==='bend'?9+phase*1.49:a.kind==='side'?10.5+phase*1.49:extraWarmupValue(a.kind,a.time,a.duration);
            athlete.warmup(value);
            if(a.time>=a.duration){
                if(groundedExercises&&a.kind!=='idle')groundedExercises--;
                if(isBot())chooseAmbient();else nextExercise();
            }
        }
    }
    let huddle=null,departure=null;
    function prepareHuddle(){
        stopAmbient();releaseInactive();player.stop();player.guard(null);reaction=null;
        if(fall||shove)return;
        longPass=null;pendingShot=drive=alley=alleyTarget=retreat=null;
        athlete.drop();athlete.signalPass(false);
        if(held||dribbling){held=true;dribbling=false;}
    }
    function huddlePose(){
        if(!huddle?.goal||feet.distanceTo(huddle.goal)>.23||fall||shove)return null;
        return {standing:1,talk:huddle.talk??0,talkGesture:huddle.gesture??0,talkSide:huddle.side??1};
    }
    function tickHuddle(dt){
        const h=huddle;
        energy=recoverEnergy(energy,dt,forcedRest);
        if(restTarget&&energy>=restTarget){restTarget=0;forcedRest=false;}
        if(h.goal&&!restTarget&&!athlete.jumping){
            if(feet.distanceTo(h.goal)>.15)ambientWalk(h.goal,dt,true,3.35);
            else{athlete.walk(new THREE.Vector3(),0,dt);if(h.look)athlete.face(h.look.clone().sub(feet).setY(0));}
        }else athlete.walk(new THREE.Vector3(),0,dt);
        athlete.tick(dt);
        if(held||dribbling){athlete.carry(pos,false,0);vel.set(0,0,0);}
    }
    function ambientPose(){
        if(ambient?.kind!=='chat')return null;
        const a=ambient,turn=a.reply?a.time-a.duration*.48:a.time;
        const talking=turn>=0&&(a.reply||a.time<a.duration*.48);
        const t=turn-a.gestureAt;
        return {standing:1,talk:talking?1:0,talkGesture:talking&&a.gesture&&t>=0&&t<a.gestureLength?Math.min(1,t*5,(a.gestureLength-t)*5):0,talkSide:ballId%2?1:-1};
    }
    function openDoorPassage(point,margin=bodyRadius()){
        if(athlete.lift>.12||isBot()&&arrival?.phase!=='door'&&departure?.phase!=='exit')return null;
        for(const portal of passages){
            const {group,leaf,opening:e}=portal,d=leaf?.userData.doorLeaf;
            if(isBot()&&group!==(arrival?.portal?.group??door)||!d?.open||!d.target||e.roomWidth&&!closeView()&&!isBot()||e.type==='passage'&&!e.targetUrl)continue;
            const p=group.worldToLocal(point.clone()),clearance=Math.min(margin,(e.right-e.left)*.45);
            if(p.x>=e.left+clearance-.008&&p.x<=e.right-clearance+.008&&Math.abs(p.z)<2.1)return portal;
        }
        return null;
    }
    function inRoom(point){
        if(isBot()&&!arrival?.portal?.opening.roomWidth||!closeView()&&!isBot())return null;
        for(const portal of passages){
            const e=portal.opening;
            if(!e.roomWidth||isBot()&&portal!==arrival?.portal)continue;
            const local=portal.group.worldToLocal(point.clone());
            const mid=(e.left+e.right)/2,depth=local.z*e.outward;
            if(depth>=0&&depth<=e.roomDepth&&Math.abs(local.x-mid)<=e.roomWidth/2)return portal;
        }
        return null;
    }
    function ballInRoom(point){return ballRoomVolumes.some(r=>r.bounds.containsPoint(point));}
    // Only consult the cached room bounds once the ball crosses the former
    // hall boundary; closed doors and furniture still use existing colliders.
    function reflectExitBall(settled){
        for(const {portal,bounds} of ballRoomVolumes){
            const e=portal.opening;
            if((e.type!=='exit'&&e.type!=='passage')||e.roomWidth||!bounds.containsPoint(pos))continue;
            const d=portal.leaf?.userData.doorLeaf;
            if(d&&!d.absent&&d.progress<.85)continue;
            const p=local.copy(pos).applyMatrix4(portal.ballInverse),depth=p.z*e.outward;
            if(depth<=.015||p.y>e.height-R||p.x<e.left-R||p.x>e.right+R)continue;
            const outward=vel.dot(normal.set(0,0,e.outward).transformDirection(portal.group.matrixWorld));
            if(!settled&&(depth<.27||outward<=0))continue;
            // Real continuous flight: only velocity changes, never position.
            const target=closest.set((e.left+e.right)/2,0,-e.outward*1.25);
            target.sub(p).setY(0);
            const distance=target.length();
            const speed=THREE.MathUtils.clamp(Math.max(4.5,distance*3.4,vel.length()*.68),4.5,9);
            target.normalize().transformDirection(portal.group.matrixWorld);
            vel.copy(target).multiplyScalar(speed);
            vel.y=Math.max(.85,Math.min(1.7,distance*.9));
            finishAttempt(false);bankPlan=null;passFlight=null;passing=false;footPass=true;
            return true;
        }
        return false;
    }
    function ballEscaped(point){
        if(point.y>Math.max(30,cfg.ceiling||0)+5)return true;
        return (Math.abs(point.x)>cfg.L/2+1.6||Math.abs(point.z)>cfg.W/2+1.6)&&!ballInRoom(point);
    }
    function roomAim(dir,origin=feet){
        if(!cfg||!ballRoomVolumes.length||!dir?.lengthSq())return false;
        if(ballInRoom(origin.clone().setY(.2)))return true;
        for(const {portal} of ballRoomVolumes){
            if(!portal.opening.roomWidth)continue;
            const e=portal.opening,localOrigin=origin.clone().applyMatrix4(portal.ballInverse),localDir=dir.clone().transformDirection(portal.ballInverse);
            if(localDir.z*e.outward<=1e-5)continue;
            const t=-localOrigin.z/localDir.z,x=localOrigin.x+t*localDir.x;
            if(t>0&&x>e.left+R&&x<e.right-R)return true;
        }
        return false;
    }
    function constrain(end){
        if(!cfg)return end;
        const radius=bodyRadius(),enclosed=cfg.indoor||cfg.fence;
        const edge=enclosed?.65-(cfg.indoor?.09:.035)-radius-.015:benchBoxes().length?.45:-.34;
        const inboundEdge=!enclosed&&(inboundFor(ballId)||Math.abs(feet.x)>cfg.L/2)?Math.max(edge,.24):edge;
        let xMin=-cfg.L/2-inboundEdge,xMax=cfg.L/2+inboundEdge,zMin=-cfg.W/2-edge,zMax=cfg.W/2+edge;
        const room=inRoom(end);
        if(room&&(inRoom(feet)===room||openDoorPassage(end)===room||openDoorPassage(feet)===room))return end;
        const passage=openDoorPassage(end);
        if(passage){
            const {group,opening:e}=passage,local=group.worldToLocal(end.clone());
            const outside=group.localToWorld(new THREE.Vector3(local.x,0,e.outward*.50));
            const axis=group.name.startsWith('end_')?'x':'z';
            if(axis==='x'){xMin=Math.min(xMin,outside.x);xMax=Math.max(xMax,outside.x);}
            else{zMin=Math.min(zMin,outside.z);zMax=Math.max(zMax,outside.z);}
        }
        end.x=THREE.MathUtils.clamp(end.x,xMin,xMax);end.z=THREE.MathUtils.clamp(end.z,zMin,zMax);
        return end;
    }
    function staticTravel(dir,distance){
        const obstructing=benchBoxes().filter(b=>athlete.lift<b.max.y-.008);
        distance=benchTravel(feet,dir,distance,obstructing);
        const passingDoor=openDoorPassage(feet)||openDoorPassage(feet.clone().addScaledVector(dir,distance));
        // A tall player ducks through the aperture; only its own lintel is ignored.
        const wallBodies=bodyWalls.filter(b=>b.min.y<athlete.lift+athlete.height&&b.max.y>athlete.lift&&!(passingDoor&&b.min.y>=passingDoor.opening.height-.01));
        const margin=passingDoor?Math.min(bodyRadius(),(passingDoor.opening.right-passingDoor.opening.left)*.45):bodyRadius();
        distance=benchTravel(feet,dir,distance,wallBodies,margin);
        for(const portal of passages){
            const collider=portal.collider;if(!collider)continue;
            const from=feet.clone().applyMatrix4(collider.inverse);
            const direction=dir.clone().transformDirection(collider.inverse);
            distance=benchTravel(from,direction,distance,[collider.bounds],portal===passingDoor?margin:bodyRadius());
        }
        return distance;
    }
    function benchUnder(){
        return benchBoxes().find(b=>feet.x>=b.min.x&&feet.x<=b.max.x&&feet.z>=b.min.z&&feet.z<=b.max.z);
    }
    function beginArrival(order=0,gender=null,roomKey=null,from=null,done=null){
        if(!cfg)return;
        energy=100;restTarget=0;forcedRest=false;
        const angle=(ballId-2)*2.39996323;
        const spread=2.3+.16*(ballId-2);
        const goal=new THREE.Vector3(Math.cos(angle)*spread,0,Math.sin(angle)*spread);
        const lockerType=gender==='female'?'locker_women':gender==='male'?'locker_men':null;
        const lockers=passages.filter(p=>(p.opening.type===lockerType||p.opening.type==='locker_shared')&&p.leaf);
        const portal=passages.find(p=>roomKey&&p.group.userData.lockerKey===roomKey)??(lockers.length&&Math.random()<.65?lockers[order%lockers.length]:null)??passages.find(p=>p.group===door)??null;
        const entry=portal?.group,leaf=portal?.leaf,e=portal?.opening;
        const depth=e?.roomWidth?Math.min(1.35,.85+order*.2):.85+order*.83;
        const middle=e?THREE.MathUtils.lerp(e.left,e.right,.57):0;
        const start=leaf?entry.localToWorld(new THREE.Vector3(middle,0,e.outward*depth)):new THREE.Vector3(-cfg.L/2+.4,0,(ballId%3-1)*1.2);
        const inside=leaf?entry.localToWorld(new THREE.Vector3(middle,0,-e.outward*.98)):start.clone();
        stopAmbient();
        const occupied=point=>peers().some(p=>p!==player&&p.visible&&p.feet.distanceToSquared(point)<.83**2);
        if(from)start.copy(from);
        else if(leaf){
            const outward=start.clone().sub(inside).setY(0).normalize();
            for(let i=0;i<(e.roomWidth?1:17)&&occupied(start);i++)start.addScaledVector(outward,e.roomWidth?.25:.88);
        }else{
            for(let i=0;i<17&&occupied(start);i++){
                start.z+=.88;
                if(start.z>cfg.W/2-.6){start.z=-cfg.W/2+.6;start.x+=.88;}
            }
        }
        feet.copy(start).setY(0);inside.y=0;constrain(goal);athlete.face(inside.clone().sub(feet).normalize());
        arrival={phase:leaf?'door':'walk',wait:order*.9,reopen:0,inside,goal,warmup:0,portal,done};
        request();
    }
    function beginWarmup(){stopAmbient();arrival=null;nextExercise();request();}
    function outsideOverview(){
        if(!cfg||!overview()||arrival?.human)return false;
        const margin=.65;
        return Math.abs(feet.x)>cfg.L/2+margin||Math.abs(feet.z)>cfg.W/2+margin;
    }
    function beginDeparture(done){
        stopAmbient();releaseInactive();player.stop();player.guard(null);clearPhysicalAction();
        arrival=huddle=null;restTarget=0;forcedRest=false;athlete.drop();athlete.warmup(0);contact.reset();
        const d=doorLeaf?.userData.doorLeaf;
        let inside,outside;
        if(d){
            const e=door.userData.entrance,x=THREE.MathUtils.lerp(e.left,e.right,.57);
            inside=door.localToWorld(new THREE.Vector3(x,0,-d.sign*Math.max(1.95,d.width+.75)));
            outside=door.localToWorld(new THREE.Vector3(x,0,d.sign*1.05));
        }else{
            // No fabricated hole in a wall: end at a lawful edge of the
            // model. On an open court the actor can walk off the floor.
            const x=feet.x>=0?1:-1,z=feet.z>=0?1:-1;
            const alongX=cfg.L/2-Math.abs(feet.x)<cfg.W/2-Math.abs(feet.z);
            inside=alongX?new THREE.Vector3(x*(cfg.L/2-.65),0,THREE.MathUtils.clamp(feet.z,-cfg.W/2+.9,cfg.W/2-.9)):new THREE.Vector3(THREE.MathUtils.clamp(feet.x,-cfg.L/2+.9,cfg.L/2-.9),0,z*(cfg.W/2-.65));
            outside=inside.clone();
            if(!cfg.indoor&&!cfg.fence){if(alongX)outside.x=x*(cfg.L/2+1.05);else outside.z=z*(cfg.W/2+1.05);}
        }
        const alreadyOutside=d&&door.worldToLocal(feet.clone()).z*d.sign>.12;
        if(alreadyOutside&&door.worldToLocal(feet.clone()).z*d.sign>=1.05){done?.();request();return;}
        departure={inside,outside,phase:alreadyOutside?'exit':'approach',time:0,done,blocked:0};
        request();
    }
    function tickDeparture(dt){
        const a=departure;
        const d=doorLeaf?.userData.doorLeaf;
        if(d&&!a.started){
            const others=peers().filter(p=>p!==player&&p.leaving);
            const first=[player,...others].sort((p,q)=>p.feet.distanceToSquared(a.inside)-q.feet.distanceToSquared(a.inside)||p.id-q.id)[0];
            // A narrow doorway admits only one departing player at a time.
            // Waiting players do not consume their departure timeout.
            const leader=others.find(p=>p.departureStarted);
            if(leader||first!==player){
                // Yield away from the head of the queue, not into the wall.
                // This also resolves initial close/overlapping positions.
                const ahead=leader??first,away=feet.clone().sub(ahead.feet).setY(0);
                if(away.length()<1.45){
                    if(away.lengthSq()<1e-6)away.set(ballId%2?1:-1,0,0);
                    away.normalize();
                    const choices=[0,Math.PI/4,-Math.PI/4,Math.PI/2,-Math.PI/2].map(angle=>{
                        const dir=away.clone().applyAxisAngle(new THREE.Vector3(0,1,0),angle);
                        const step=1.35*dt;
                        const end=feet.clone().addScaledVector(dir,step);
                        if(constrain(end.clone()).distanceToSquared(end)>.00001)return {dir,travel:0,rank:0};
                        const travel=ambientTravel(dir,step);
                        return {dir,travel,rank:travel*(1+dir.dot(away)*.2)};
                    }).sort((a,b)=>b.rank-a.rank);
                    athlete.walk(choices[0].dir,choices[0].travel,dt);
                }else athlete.walk(new THREE.Vector3(),0,dt);
                athlete.tick(dt);return;
            }
            a.started=true;
        }
        a.time+=dt;
        const finish=()=>{departure=null;a.done?.();request();};
        if(a.time>55){finish();return;}
        if(a.phase==='approach'){
            if(feet.distanceTo(a.inside)<.15)a.phase='exit';
            else{
                const before=feet.clone();ambientWalk(a.inside,dt,true,2.1);athlete.tick(dt);
                a.blocked=feet.distanceToSquared(before)<1e-8?a.blocked+dt:0;
                // Do not teleport through furniture or a closed wall.
                if(a.blocked>8||a.time>45)finish();
                return;
            }
        }
        if(d){
            if(!d.target){openAway(d,door.worldToLocal(feet.clone()).z);request();}
            if(!d.open||d.progress<.995){athlete.walk(new THREE.Vector3(),0,dt);athlete.tick(dt);return;}
        }
        const delta=a.outside.clone().sub(feet).setY(0),distance=delta.length();
        if(distance<.08){finish();return;}
        const dir=delta.normalize();
        let travel=ambientTravel(dir,Math.min(distance,dt*1.7));
        if(travel<.001&&d){
            const local=door.worldToLocal(feet.clone()),e=door.userData.entrance,x=THREE.MathUtils.lerp(e.left,e.right,.57);
            const lateral=door.localToWorld(new THREE.Vector3(x,0,local.z)).sub(feet).setY(0);
            if(lateral.length()>.025){dir.copy(lateral.normalize());travel=ambientTravel(dir,Math.min(dt*1.2,Math.abs(x-local.x)));}
        }
        a.blocked=travel<.001?a.blocked+dt:0;
        athlete.walk(dir,travel,dt);athlete.tick(dt);
        if(a.blocked>8||a.time>55)finish();
    }
    function releaseInactive(){
        if(!inactiveHold)return;
        const {source}=inactiveHold;inactiveHold=null;
        if(!source.benchHolding)return;
        const point=new THREE.Vector3();athlete.carry(point,false,0);
        const delta=source.feet.clone().sub(feet).setY(0),range=delta.length(),dir=range>.3?delta.normalize():new THREE.Vector3(Math.sin(athlete.heading),0,Math.cos(athlete.heading));
        const time=THREE.MathUtils.clamp(range/7,.32,1.15);
        const velocity=dir.clone().multiplyScalar(Math.max(2,range/time));
        velocity.y=(1.15-point.y+.5*G*time*time)/time;
        athlete.pushPass();source.releaseBench(point,velocity);request();
    }
    function tickInactive(dt){
        const hold=inactiveHold;
        if(!hold.source.benchHolding){inactiveHold=null;return;}
        hold.time+=dt;
        athlete.tick(dt);
        const point=new THREE.Vector3();athlete.carry(point,false,0);
        hold.source.positionBench(point,0);
        if(hold.time>=1.15||!casualPass(player))releaseInactive();
    }
    function tickArrival(dt){
        const a=arrival,arrivalDoor=a.portal?.group,arrivalLeaf=a.portal?.leaf;
        if(a.human&&!entryReady())return;
        if(a.wait>0){a.wait-=dt;return;}
        // The player begins the existing entry cut-scene outside the portal.
        // Pull first, then approach. Push after two ordinary walking steps.
        if(a.human&&a.entry&&(a.phase==='entry-open'||a.phase==='entry-approach')){
            const d=arrivalLeaf?.userData.doorLeaf;
            if(a.phase==='entry-open'){
                requestArrivalDoor(d,a.entry,openAway);
                if(!arrivalDoorReady(d)){athlete.walk(new THREE.Vector3(),0,dt);athlete.tick(dt);return;}
                a.opened=true;a.phase='entry-approach';
            }
            const delta=a.approach.clone().sub(feet).setY(0),distance=delta.length();
            if(distance<.08){
                a.phase='door';a.reopen=0;
                // Existing door phase manages obstruction and entrance walk.
                if(d&&!d.target)requestArrivalDoor(d,a.entry,openAway);
                return;
            }
            // On the push approach release the handle on the second step;
            // staticTravel and doorBlocked still own all collision checks.
            if(!a.entry.pull&&distance<.30&&d&&!d.target){requestArrivalDoor(d,a.entry,openAway);a.opened=true;}
            if(a.entry.pull&&!arrivalDoorReady(d)){
                requestArrivalDoor(d,a.entry,openAway);athlete.walk(new THREE.Vector3(),0,dt);athlete.tick(dt);return;
            }
            const dir=delta.normalize(),travel=ambientTravel(dir,Math.min(distance,dt*1.7));
            athlete.walk(dir,travel,dt);athlete.tick(dt);return;
        }
        if(a.phase==='door'){
            const d=arrivalLeaf?.userData.doorLeaf;
            if(d&&!d.target){
                a.reopen+=dt;
                if(a.reopen>=(a.opened?2.7:0)){
                     if(a.human&&a.entry)requestArrivalDoor(d,a.entry,openAway);
                     else openAway(d,arrivalDoor.worldToLocal(feet.clone()).z);
                     a.reopen=0;a.opened=true;
                 }
                athlete.walk(new THREE.Vector3(),0,dt);return;
            }
            if(d&&(!d.open||d.progress<.995)){a.opened=true;return;}
            a.opened=true;a.reopen=0;
        }
        if(a.phase==='door'||a.phase==='walk'){
            const goal=a.phase==='door'?a.inside:a.goal,delta=goal.clone().sub(feet).setY(0),distance=delta.length();
            if(distance<.08){
                if(a.phase==='door'){a.phase='walk';return;}
                arrival=null;stopAmbient();if(!a.human)nextExercise();a.done?.();request();return;
            }
            const dir=delta.normalize();
            let travel=ambientTravel(dir,Math.min(distance,dt*1.7));
            // An opening with a narrow leaf requires a slightly off-centre
            // path away from the hinge. Do not bounce the actor against the jamb.
            if(a.phase==='door'&&travel<.001){
                a.blocked=(a.blocked??0)+dt;
                if(a.blocked>.5&&arrivalLeaf?.userData.doorLeaf.open){
                    const local=arrivalDoor.worldToLocal(feet.clone());
                    const e=arrivalDoor.userData.entrance,desired=THREE.MathUtils.lerp(e.left,e.right,.57);
                    const lateral=arrivalDoor.localToWorld(new THREE.Vector3(desired,0,local.z)).sub(feet).setY(0);
                    if(lateral.length()>.025){dir.copy(lateral.normalize());travel=ambientTravel(dir,Math.min(dt*1.1,Math.abs(desired-local.x)));}
                }
            }else a.blocked=0;
            if(a.phase==='walk'&&travel<.001){
                for(const angle of [Math.PI/4,-Math.PI/4,Math.PI/2,-Math.PI/2]){
                    const side=dir.clone().applyAxisAngle(new THREE.Vector3(0,1,0),angle);
                    const step=ambientTravel(side,Math.min(distance,dt*1.7));
                    if(step>.001){dir.copy(side);travel=step;break;}
                }
            }
            athlete.walk(dir,travel,dt);athlete.tick(dt);
            return;
        }
        arrival=null;stopAmbient();nextExercise();request();
    }
    function nearbyPortal(ray,selected=null){
        if(!controllable||isBot()||arrival||player.carrying||athlete.jumping||athlete.busy||seatState)return null;
        let nearest=null,best=Infinity;
        for(const portal of passages){
            const {group,leaf,opening:e}=portal;
            const d=leaf?.userData.doorLeaf;
            if(!portal.collider||d.absent||d.target||d.progress>0||e.roomWidth&&!closeView()||selected&&portal!==selected)continue;
            const point=group.worldToLocal(feet.clone());
            const handle=leaf.getObjectByName('door-handle')?.getWorldPosition(new THREE.Vector3());
            const distance=handle?Math.hypot(feet.x-handle.x,feet.z-handle.z):Infinity;
            const near=Math.abs(point.z)<1.15&&point.x>=e.left-.4&&point.x<=e.right+.4;
            if(!near&&distance>=.95)continue;
            if(selected)return portal;
            const {inverse,bounds}=portal.collider;
            const hit=ray.clone().applyMatrix4(inverse).intersectBox(bounds,new THREE.Vector3());
            if(!hit)continue;
            const depth=leaf.localToWorld(hit).distanceTo(ray.origin);
            if(depth<best){nearest=portal;best=depth;}
        }
        return nearest;
    }
    function openDoor(portal){
        if(!portal||!nearbyPortal(null,portal))return false;
        openAway(portal.leaf.userData.doorLeaf,portal.group.worldToLocal(feet.clone()).z);
        movement.setScalar(0);moveLeft=0;request();return true;
    }
    function pushedDoor(dir,limit){
        let best=null;
        for(const {leaf,collider} of passages){
            if(!collider||!leaf.userData.doorLeaf.open)continue;
            const distance=pushDistance(leaf.userData.doorLeaf,feet.clone().applyMatrix4(collider.inverse),dir.clone().transformDirection(collider.inverse));
            if(distance<limit){best=leaf;limit=distance;}
        }
        return best;
    }
    let doorRoute=null;
    function handleBotDoor(dir,dt){
        if(!isBot()||player.carrying||player.locked||athlete.jumping){doorRoute=null;return false;}
        if(!doorRoute){
            for(const {leaf,collider} of passages){
                if(!collider||!leaf.userData.doorLeaf.open||!leaf.userData.doorLeaf.target)continue;
                const from=feet.clone().applyMatrix4(collider.inverse),toward=dir.clone().transformDirection(collider.inverse);
                const gap=benchTravel(from,toward,.38,[collider.bounds],bodyRadius());
                if(gap>=.38||staticTravel(dir,.38)<gap-.01)continue;
                doorRoute={leaf,time:0};break;
            }
        }
        if(!doorRoute)return false;
        const {leaf}=doorRoute,d=leaf.userData.doorLeaf;
        doorRoute.time+=dt;
        if(!d.target||!d.open||doorRoute.time>3){doorRoute=null;return false;}
        const local=leaf.worldToLocal(feet.clone());
        const step=doorStep(d,local.x,local.z,bodyRadius());
        const aim=step??{x:THREE.MathUtils.clamp(local.x,.1,d.width-.08),z:0};
        const delta=leaf.localToWorld(new THREE.Vector3(aim.x,0,aim.z)).sub(feet).setY(0);
        const length=delta.length();delta.normalize();
        if(!step){
            if(beginShove(delta,.62)){shove.door=leaf;doorRoute=null;return true;}
            return false;
        }
        const travel=bodyTravel(delta,Math.min(length,1.6*dt));
        movement.setScalar(0);moveLeft=0;
        athlete.walk(delta,travel,dt);constrain(feet);return true;
    }
    // A pickup stance is a reachable floor position, not the ball's centre.
    // The feet never enter an inflated bench footprint during the reach.
    function legalStance(point){
        return constrain(point.clone()).distanceToSquared(point)<1e-8&&
            !benchBoxes().some(b=>point.x>b.min.x-.30&&point.x<b.max.x+.30&&point.z>b.min.z-.30&&point.z<b.max.z+.30);
    }
    function pickupReach(point){
        const edge=Math.abs(point.x)>cfg.L/2-.65||Math.abs(point.z)>cfg.W/2-.65;
        const under=benchBoxes().some(b=>point.x>b.min.x-.10&&point.x<b.max.x+.10&&point.z>b.min.z-.10&&point.z<b.max.z+.10);
        return (edge||under) ? .88 : .597;
    }
    function canPickGround(point){
        return !!cfg&&point.y<=R+.025&&legalStance(feet)&&feet.distanceTo(point.clone().setY(0))<=pickupReach(point);
    }
    function approachForBall(point){
        const ground=point.clone().setY(0),reach=pickupReach(point);
        if(legalStance(ground))return ground;
        const candidates=[];
        for(const radius of [reach-.035,reach*.72,reach*.42]){
            for(let i=0;i<32;i++){
                const angle=i*Math.PI/16;
                const at=constrain(ground.clone().add(new THREE.Vector3(Math.cos(angle)*radius,0,Math.sin(angle)*radius)));
                if(!legalStance(at)||at.distanceTo(ground)>reach-.008)continue;
                const delta=at.clone().sub(feet),length=delta.length();
                const direct=length<.001||benchTravel(feet,delta.normalize(),length,benchBoxes())>=length-.004;
                candidates.push({at,rank:length+(direct?0:3)});
            }
        }
        return candidates.sort((a,b)=>a.rank-b.rank)[0]?.at??null;
    }
    function recoverGround(){
        if(!player.loose||!cfg||pos.y>R+.025||ballInRoom(pos))return false;
        // Only a genuinely unreachable resting ball is put back on the
        // nearest free floor. No score, possession or player is teleported.
        if(approachForBall(pos))return false;
        const ground=pos.clone().setY(0),candidates=[];
        for(let radius=.2;radius<=3.5&&!candidates.length;radius+=.2)for(let i=0;i<32;i++){
            const angle=i*Math.PI/16,at=constrain(ground.clone().add(new THREE.Vector3(Math.cos(angle)*radius,0,Math.sin(angle)*radius)));
            if(legalStance(at))candidates.push(at);
        }
        const at=candidates.sort((a,b)=>a.distanceToSquared(ground)-b.distanceToSquared(ground))[0];
        if(!at)return false;
        pos.copy(at).setY(R);vel.setScalar(0);request();return true;
    }
    function bodyTravel(dir,distance,manual=false){return contact.travel(dir,staticTravel(dir,distance),cfg,manual);}
    function checkExit(){
        if(exitPending||isBot())return;
        const portal=openDoorPassage(feet);
        if(!portal||portal.opening.roomWidth)return;
        const point=portal.group.worldToLocal(tmpDoor.copy(feet));
        if(point.z*portal.opening.outward>=-.04){
            exitPending=true;moveLeft=0;movement.setScalar(0);exit(portal.opening);
        }
    }
    let lastSlope=1,transferLock=0;
    const momentum=new THREE.Vector3();
    let shotQuality=null,passing=false,passFlight=null;
    const beginPassFlight=()=>{passFlight={source:player,victims:new Set(),reply:replyPass};replyPass=false;};
    const movement=new THREE.Vector3(),desired=new THREE.Vector3();
    let netLanding=null;
    let botGoal=null,botSpeed=0,avoidSide=0,avoidTime=0,avoidDir=null,avoidGoal=null;
    // Human controls and AI goals feed the same acceleration, braking and
    // gait controller. The AI supplies intent, not a velocity override.
    function moveWithIntent(motion,dir,dt,top){
        if(stoppedByContact&&motion.lengthSq()&&moveDirection.dot(motion)>.95){
            // Preserve a held movement request without re-accelerating
            // into a stationary screen every simulation tick.
            if(bodyTravel(motion,.055,true)<.018){movement.setScalar(0);moveLeft=0;return;}
        }
        stoppedByContact=false;
        const fatigue=Math.max(0,runningTime-3-(getSkills()?.stamina??5)*.8);
        const alignment=motion.dot(dir);
        const targetSpeed=top*energyFactor()/(1+.035*fatigue)*(alignment<0?.69:.79+.21*alignment);
        const braking=!motion.lengthSq()||movement.dot(motion)<0;
        desired.copy(motion).multiplyScalar(targetSpeed).sub(movement).clampLength(0,dt*(braking?22:14));
        movement.add(desired);
        if(movement.lengthSq()<.001){movement.setScalar(0);moveLeft=0;stoppedByContact=false;return;}

        if(held&&!inboundFor(ballId)&&!athlete.gathering&&!athlete.passFake&&!athlete.receiving&&motion.lengthSq())toggleDribble();
        moveSpeed=movement.length();
        destination.copy(feet).addScaledVector(movement,1/moveSpeed);
        constrain(destination);moveDirection.subVectors(destination,feet);
        moveLeft=moveDirection.length();moveDirection.normalize();
    }
    function steerBot(dt){
        if(escapeTime>0&&!athlete.busy&&!athlete.jumping&&!fall&&!shove&&!reaction&&!restTarget&&!arrival&&!departure&&!attentionPoint&&ambientAllowed(player)){
            escapeTime-=dt;
            stopAmbient();
            moveWithIntent(escapeDir,escapeDir,dt,1.7);
            return;
        }
        if(athlete.jumping||restTarget||longPass||shove||fall)return;
        if(athlete.busy||athlete.feint||returnTransfer||aim||contact.stagger){movement.setScalar(0);moveLeft=0;return;}
        if(finishRun.state.rim){botGoal=finishRun.state.rim.center.clone().setY(0);botSpeed=Math.max(moveSpeed,botSpeed,2.7);}
        const motion=botGoal?botGoal.clone().sub(feet):new THREE.Vector3();
        const distance=motion.length();
        if(distance<.03)motion.setScalar(0);else motion.normalize();
        if(motion.lengthSq()&&distance>.15){
            if(handleBotDoor(motion,dt))return;
            const obstacles=contactPeers().filter(p=>p.id!==ballId&&p.visible);
            const clearance=p=>bodyRadius()+(p.collisionRadius??.315)+.045;
            const clear=(direction,range)=>{
                const end=constrain(feet.clone().addScaledVector(direction,range));
                const step=end.sub(feet),length=step.length();
                if(staticTravel(direction,range)<range-.004)return false;
                if(length<.025)return false;
                step.divideScalar(length);
                return obstacles.every(p=>{
                    const delta=p.feet.clone().sub(feet),d=delta.length();
                    const along=THREE.MathUtils.clamp(delta.dot(step),0,length);
                    const gap=delta.addScaledVector(step,-along).length();
                    return gap>=Math.min(clearance(p),d)-.002;
                });
            };
            const probe=Math.min(distance,1.20);
            // At contact distance a rival or teammate occupies a real
            // screen. Wait in place and let the contact policy decide.
            const close=obstacles.find(p=>{
                const delta=p.feet.clone().sub(feet).setY(0),range=delta.length();
                return range<=clearance(p)+.10&&delta.dot(motion)>.12&&Math.abs(delta.x*motion.z-delta.z*motion.x)<clearance(p)-.08;
            });
            if(close&&contact.travel(motion,.18,cfg,true)<.16){
                avoidDir=null;avoidTime=0;motion.setScalar(0);movement.setScalar(0);moveLeft=0;
            }else{
                if(avoidGoal&&botGoal.distanceToSquared(avoidGoal)>2.25){avoidTime=0;avoidDir=null;}
                avoidTime=Math.max(0,avoidTime-dt);
                const blocked=!clear(motion,probe);
                if(avoidTime>0&&avoidDir){
                    if(clear(avoidDir,Math.min(.24,probe)))motion.copy(avoidDir);
                    else{motion.setScalar(0);movement.setScalar(0);moveLeft=0;}
                }else if(avoidTime>0&&blocked){motion.setScalar(0);movement.setScalar(0);moveLeft=0;}
                else if(blocked){
                    const side=avoidSide||(ballId%2?1:-1);
                    const choices=[.65,1.1,1.57,2.1].flatMap(a=>[a*side,-a*side]);
                    const route=choices.map(a=>({a,dir:motion.clone().applyAxisAngle(new THREE.Vector3(0,1,0),a)}))
                        .find(c=>clear(c.dir,Math.min(.65,probe)));
                    avoidGoal=botGoal.clone();avoidTime=.72;
                    if(route){avoidDir=route.dir.clone();motion.copy(route.dir);avoidSide=Math.sign(route.a);}
                    else{avoidDir=null;motion.setScalar(0);movement.setScalar(0);moveLeft=0;}
                }else{avoidSide=0;avoidDir=null;avoidTime=0;}
            }
        }else{avoidSide=0;avoidTime=0;avoidDir=null;avoidGoal=null;}
        const dir=guardPoint?guardPoint.clone().sub(feet).setY(0).normalize():motion.clone();
        if(!dir.lengthSq())dir.set(Math.sin(athlete.heading),0,Math.cos(athlete.heading));
        // Slow within stopping distance, just as a human releases movement.
        const top=Math.min(botSpeed,Math.sqrt(2*22*distance));
        moveWithIntent(motion,dir,dt,top);
        if(botGoal&&moveLeft>distance&&movement.dot(motion)>0){destination.copy(botGoal);moveLeft=distance;}
    }

    let pendingShot=null,roomThrow=false,remoteAthlete=false,benchHeld=false,photoPose=null,leafletPose=null,openingKick=null,kickFollow=0,remoteRest=null,remoteReplayPose=null;
    let atlasLoading=true;const atlasReady=()=>{atlasLoading=false;request();};
    const texture=new THREE.TextureLoader().load(atlasUrl,atlasReady,undefined,atlasReady);
    texture.colorSpace=THREE.SRGBColorSpace;
    texture.repeat.set(.25,.25);texture.offset.set(0,.75);
    texture.magFilter=THREE.LinearFilter;texture.minFilter=THREE.LinearFilter;
    texture.generateMipmaps=false;
    const sprite=new THREE.Sprite(new THREE.SpriteMaterial({map:texture,transparent:true,alphaTest:.02,depthTest:true,depthWrite:true,toneMapped:false}));
    sprite.scale.setScalar(R*2);if(ballId===3)sprite.material.color.set(0x9bffc8);group.add(sprite);
    const shadow=new THREE.Mesh(new THREE.CircleGeometry(R*1.25,24),new THREE.MeshBasicMaterial({color:0x151515,transparent:true,opacity:.22,depthWrite:false}));
    shadow.rotation.x=-Math.PI/2;group.add(shadow);
    const guide=new THREE.Line(new THREE.BufferGeometry(),new THREE.LineDashedMaterial({color:0x36b96b,dashSize:.24,gapSize:.18,transparent:true,opacity:.95,depthTest:false}));
    guide.renderOrder=10;guide.userData.gameOverlay=true;guide.visible=false;group.add(guide);
    const aimRim=new THREE.Mesh(new THREE.TorusGeometry(.23,.034,8,40),new THREE.MeshBasicMaterial({color:0x50e88c,transparent:true,opacity:.78,depthWrite:false,toneMapped:false}));
    aimRim.rotation.x=Math.PI/2;aimRim.userData.gameOverlay=true;aimRim.visible=false;group.add(aimRim);
    const target=document.createElement('button');
    target.type='button';target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');
    target.className='app-court-ball-target';target.dataset.ballId=String(ballId);
    Object.assign(target.style,{position:'absolute',zIndex:'2',padding:'0',border:'0',background:'transparent',borderRadius:'50%',touchAction:'none',cursor:'grab',transform:'translate(-50%,-50%)'});
    stage.append(target);
    const loadingAvatar=document.createElement('div');
    loadingAvatar.className='court-avatar-loading';loadingAvatar.hidden=true;
    loadingAvatar.setAttribute('role','status');
    loadingAvatar.innerHTML='<span class="court-avatar-portrait"><svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="12" r="8" fill="currentColor"/><path d="M9 43v-7a15 15 0 0 1 30 0v7z" fill="currentColor"/></svg><img alt="" hidden></span><span>Загрузка игрока…</span><progress aria-label="Загрузка аватара"></progress>';
    stage.append(loadingAvatar);
    const loadingImage=loadingAvatar.querySelector('img');
    let portraitUrl=null;
    loadingImage.addEventListener('load',()=>{loadingImage.hidden=false;});
    loadingImage.addEventListener('error',()=>{
        loadingImage.hidden=true;
        const fallback=portraitFallback();
        if(fallback&&loadingImage.getAttribute('src')!==fallback)loadingImage.src=fallback;
    });
    const ballTarget=document.createElement('button');
    ballTarget.type='button';ballTarget.className='app-court-loose-ball-target';
    ballTarget.setAttribute('aria-label','Подобрать мяч');
    Object.assign(ballTarget.style,{position:'absolute',zIndex:'3',width:'28px',height:'28px',border:'0',padding:'0',background:'transparent',borderRadius:'50%',transform:'translate(-50%,-50%)',cursor:'pointer',touchAction:'manipulation'});
    ballTarget.hidden=true;stage.append(ballTarget);
    ballTarget.addEventListener('pointerdown',e=>e.stopPropagation());
    ballTarget.addEventListener('click',e=>{e.stopPropagation();pickBall(player);});

    const vector=document.createElement('span');
    Object.assign(vector.style,{position:'absolute',height:'2px',background:'#36b96b',borderRadius:'2px',transformOrigin:'0 50%',pointerEvents:'none',zIndex:'3',display:'none'});
    stage.append(vector);
    const hint=document.createElement('span');
    hint.className='app-court-ball-hint';
    hint.setAttribute('aria-hidden','true');
    Object.assign(hint.style,{position:'absolute',zIndex:'3',pointerEvents:'none',color:accent,width:'18px',height:'22px',lineHeight:'0',transform:'translate(-50%,-100%)'});
    hint.innerHTML='<svg viewBox="0 0 18 22" width="18" height="22" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2v17M3.5 13.5 9 19l5.5-5.5"/></svg>';
    stage.append(hint);
    const hintMotion=reduce||!hint.animate?null:hint.animate([{transform:'translate(-50%,-125%)'},{transform:'translate(-50%,-100%)'},{transform:'translate(-50%,-125%)'}],{duration:1800,iterations:Infinity,easing:'ease-in-out'});
    let hintTimer=null,hintReady=true,everTouched=false,dribbling=false,held=false,dribbleTime=0,moveLeft=0,moveSpeed=2.28;
    const destination=new THREE.Vector3(), moveDirection=new THREE.Vector3();
    function hideHint(){
        clearTimeout(hintTimer);hintReady=false;hint.hidden=true;hintMotion?.pause();
    }
    function scheduleHint(){
        hideHint();
        hintTimer=setTimeout(()=>{if(!disposed){hintReady=true;request();}},2000);
    }
    function selectBall(){if(!controllable||isRemoteControlled())return;if(isBot()){menu();return;}everTouched=true;onSelect();request();}
    function touchBall(){selectBall();hideHint();}
    function toggleDribble(){
        if(inboundFor(ballId)||!dribbling&&!held)return;
        dribbling=!dribbling;held=!dribbling;moveLeft=0;dribbleTime=0;
        athlete.carry(pos,dribbling,0);
        target.setAttribute('aria-label',dribbling?'Ведение. Потяните игрока для движения, коснитесь для прицеливания':'Прицеливание. Потяните игрока для броска, коснитесь для ведения');
        request();
    }
    const hud=document.createElement('div');
    hud.className='app-court-ball-hud';hud.dataset.ballId=String(ballId);
    Object.assign(hud.style,{position:'absolute',left:'6px',bottom:ballId===1?'5px':'30px',zIndex:'2',display:'flex',gap:'5px',alignItems:'center',fontSize:'10px',lineHeight:'1.2'});
    const score=document.createElement('button');score.type='button';score.setAttribute('aria-live','polite');
    Object.assign(score.style,{background:'rgba(25,30,35,.76)',color:'#fff',border:'0',cursor:'pointer',borderRadius:'5px',padding:'3px 6px',font:'inherit'});
    const reset=document.createElement('button');reset.type='button';reset.textContent='↺';reset.title='Вернуть мяч '+ballId;reset.setAttribute('aria-label',reset.title);
    Object.assign(reset.style,{background:'rgba(25,30,35,.76)',color:'#fff',border:'0',borderRadius:'5px',padding:'3px 7px',cursor:'pointer',touchAction:'manipulation'});
    Object.assign(hud.style,{padding:'2px',gap:'2px',borderRadius:'7px',border:'1px solid transparent',boxSizing:'border-box',cursor:'pointer'});
    hud.style.bottom=ballId===1?'5px':'34px';
    const energyText=document.createElement('span');energyText.style.cssText='color:#fff;background:rgba(25,30,35,.76);border-radius:5px;padding:3px 6px;white-space:nowrap';
    hud.append(score,energyText,reset);stage.append(hud);
    hud.addEventListener('click',selectBall);
    score.addEventListener('click',e=>{e.stopPropagation();selectBall();});
    const pos=new THREE.Vector3(),vel=new THREE.Vector3(),prev=new THREE.Vector3(),home=new THREE.Vector3(),shotOrigin=new THREE.Vector3();
    let cfg=null, boxes=[],rings=[], aim=null, flying=false, disposed=false, points=0, elapsed=0, accumulator=0, spin=0, lastScore=-1;
    let controllable=true,visibleBall=true,remote=null,remoteSeq=-1;
    const playback=createBallPlayback();let playbackActive=false,resetSerial=0;
    let remoteTrack=null,remoteSweep=null,remoteHit=false;
    function clearRemoteContact(){remoteTrack=null;remoteSweep=null;remoteHit=false;}
    const local=new THREE.Vector3(),closest=new THREE.Vector3(),normal=new THREE.Vector3(),projected=new THREE.Vector3();
    const ballIcon=document.createElement('span');
    Object.assign(ballIcon.style,{display:'inline-block',width:'12px',height:'12px',verticalAlign:'middle',marginRight:'4px',backgroundImage:'url("'+atlasUrl+'")',backgroundSize:'48px 48px',backgroundPosition:'0 0'});
    let trainingMap=texture,trainingIcon=ballIcon.style.backgroundImage;
    const scoreValue=document.createElement('span');
    score.append(ballIcon,scoreValue);score.setAttribute('aria-label','Счёт мяча '+ballId);
    function displayScore(){scoreValue.textContent=String(points);}
    displayScore();
    function cancelAim(){
        const captured=aim;aim=null;
        if(captured){if(target.hasPointerCapture(captured.id))target.releasePointerCapture(captured.id);onAimChange(false);}guide.visible=false;aimRim.visible=false;vector.style.display='none';target.style.cursor='grab';
    }
    function clearPhysicalAction(){
        runShove.reset();
        shove=fall=reaction=null;shoveCooldown=0;aggression.reset();
    }
    function physicalPose(){
        if(fall){
            const f=fall,down=THREE.MathUtils.clamp(f.time/f.drop,0,1),up=THREE.MathUtils.clamp((f.time-f.drop-f.wait)/(f.total-f.drop-f.wait),0,1);
            // The skeleton absorbs the impact through the pelvis, knees and
            // hands, with a different supported recovery for each direction.
            return {fallPhase:down+up,fallFront:f.front?1:-1,fallSide:f.side,fallHeight:f.air,fallX:0,fallZ:0,fallRecover:up,fallLegs:!!f.legs,groundFlinch:Math.max(0,(f.flinchUntil??0)-f.time)*2,expression:down<.8?'surprise':'serious'};
        }
        if(shove){
            const q=shove,extension=q.time<.18?THREE.MathUtils.smoothstep(q.time,0,.18):1-THREE.MathUtils.smoothstep(q.time,.22,.52);
            return {shove:extension,shoveStrength:q.strength,shoveHand:q.hand,expression:reaction?.kind==='revenge'?'angry':'serious'};
        }
        if(reaction?.kind==='ground-conflict'&&reaction.animation>0)return {kick:Math.sin(Math.PI*reaction.animation/.65),expression:'angry'};
        return reaction?.kind==='revenge'||reaction?.anger?{expression:'angry'}:null;
    }
    function beginShove(dir,strength=.5){
        if(!controllable||!actorEnabled||player.carrying||player.locked||player.jumping||shoveCooldown>0||energy<5||!dir?.lengthSq())return false;
        strength=THREE.MathUtils.clamp(Number(strength)||0,0,1);
        if(!isBot()){
            const heading=dir.clone().setY(0).normalize();
            const target=peers().filter(p=>p!==player&&p.visible&&!p.seated&&!p.fallen&&!p.leaving).map(p=>{const delta=p.feet.clone().sub(feet).setY(0);return {p,delta,distance:delta.length(),alignment:delta.clone().normalize().dot(heading)};}).filter(q=>q.distance<1.65&&q.alignment>.48).sort((a,b)=>a.distance-b.distance)[0];
            if(target)strength=runShoveStrength(runShove,strength,target.delta);
        }
        runShove.reset();
        stopAmbient();player.stop();player.guard(null);athlete.signalPass(false);athlete.face(dir);
        shove={dir:dir.clone().setY(0).normalize(),strength,time:0,hit:false,hand:Math.random()<.5?-1:1,revenge:reaction?.kind==='revenge'};
        energy=Math.max(0,energy-pushCost(strength));
        shoveCooldown=.9;request();return true;
    }
    function receiveShove(source,dir,strength,ballImpact=null){
        if(departure||!controllable||!actorEnabled||fall||seatState||!player.visible)return false;
        const impact=THREE.MathUtils.clamp(strength,0,1),air=Math.max(0,athlete.lift);
        const falls=ballImpact?!!ballImpact.fall:impact>=.80||air>.10&&impact>=.38||impact>.50&&Math.random()<(impact-.50)*1.6;
        stopAmbient();releaseInactive();arrival=null;shove=null;player.stop();player.guard(null);athlete.signalPass(false);
        if(falls){
            energy=Math.max(0,energy-(ballImpact?10+20*impact:impactCost(impact,true)));if(!ballImpact)source.spendPushEnergy?.(3);
            if(held||dribbling||athlete.picking){
                passing=true;receiveImpact(dir.clone().multiplyScalar(1.2+impact*2).setY(1.1),new THREE.Vector3());transferLock=.85;
            }
            pendingShot=drive=alley=alleyTarget=retreat=longPass=null;athlete.drop();athlete.leaveSupport();
            const local=dir.clone().applyAxisAngle(new THREE.Vector3(0,1,0),-athlete.heading);
            const front=local.z>=0,side=THREE.MathUtils.clamp(local.x,-.85,.85);
            const rise=1.05+1.85*(1-energy/100),drop=Math.max(front?.66:.73,air>0?Math.sqrt(2*air/G)+.26:0),wait=.42+.55*(1-energy/100);
            fall={time:0,drop,wait,total:drop+wait+rise,front,side,dir:dir.clone(),air,vy:air>0?.5:0,speed:.7+impact*1.6,legs:ballImpact?.fallStyle==='buckled-legs'};
            if(isBot()){
                const tired=energy<25;
                const level=ballImpact?aggression.level:aggression.hit(true);
                reaction=level>=5?{kind:'revenge',target:source.id,wait:tired,remaining:aggression.remaining,force:impact}:null;
                if(tired){restTarget=Math.max(FORCED_REST_TARGET,restTarget);forcedRest=true;}
            }
        }else{
            energy=Math.max(0,energy-(ballImpact?4+12*impact:impactCost(impact)));
            const distance=.08+.52*impact;
            constrain(feet.addScaledVector(dir,bodyTravel(dir,distance,false)));
            if(isBot()){const level=ballImpact?aggression.level:aggression.hit(false);if(level>=5&&!ballImpact)reaction={kind:'revenge',target:source.id,wait:energy<=10,remaining:aggression.remaining,force:impact};else if(Math.random()<.55)reaction={kind:'avoid',target:source.id,remaining:2+Math.random()*4};}
        }
        if(ballImpact&&isBot()&&ballImpact.anger){if(!reaction)reaction={kind:'avoid',target:source.id,remaining:4};reaction.anger=true;}
        request();return true;
    }
    function tickPhysical(dt){
        if(fall){
            const f=fall;f.time+=dt;
            if(f.air>0){f.vy-=G*dt;f.air=Math.max(0,f.air+f.vy*dt);}
            if(f.time<f.drop){
                const travel=bodyTravel(f.dir,f.speed*dt*(1-f.time/f.drop),false);
                constrain(feet.addScaledVector(f.dir,travel));
            }
            if(f.time>=f.total&&!f.air){fall=null;if(energy<=10){forcedRest=true;restTarget=Math.max(FORCED_REST_TARGET,restTarget);}}
        }else if(shove){
            const q=shove;q.time+=dt;
            if(!q.hit&&q.time>=.18){
                q.hit=true;
                const target=peers().filter(p=>p!==player&&p.visible&&!p.seated&&!p.fallen).map(p=>{
                    const delta=p.feet.clone().sub(feet).setY(0),distance=delta.length();
                    return {p,distance,facing:delta.normalize().dot(q.dir)};
                }).filter(a=>a.distance<=1.22&&a.facing>.48&&Math.abs(a.p.lift-athlete.lift)<1.25).sort((a,b)=>a.distance-b.distance)[0];
                const leaf=pushedDoor(q.dir,q.door?Infinity:target?.distance??Infinity);
                if(leaf&&(!q.door||q.door===leaf)){closeByPush(leaf.userData.doorLeaf,q.strength);request();}
                else if(!q.door&&target)target.p.receiveShove?.(player,q.dir,q.strength);
                if(q.revenge){if(aggression.level>=11&&target?.p.fallen)reaction={kind:"ground-conflict",target:target.p.id,remaining:2};else reaction=null;}
            }
            if(q.time>=.52)shove=null;
        }
        request();
    }
    function updateReaction(dt){
        shoveCooldown=Math.max(0,shoveCooldown-dt);aggression.tick(dt);
        if(!reaction||fall||shove)return false;
        const r=reaction,target=peers().find(p=>p.id===r.target&&p.visible);
        if(!target){reaction=null;return false;}
        if(r.kind==='revenge'&&(aggression.level<5||aggression.remaining<=0)){reaction=null;player.guard(null);return false;}
        if(r.wait&&energy<FORCED_REST_TARGET){player.guard(null);return true;}
        if(r.wait){r.wait=false;}
        if(r.kind==="ground-conflict"){r.remaining-=dt;if(r.remaining<=0||!target.fallen||aggression.level<11){reaction=null;player.guard(null);return false;}if(player.locked||player.jumping||energy<=10)return false;const delta=target.feet.clone().sub(feet).setY(0);if(delta.length()>.95){player.guard(target.feet.clone().addScaledVector(delta.normalize(),-.8),target.feet,2);return true;}player.stop();player.guard(null);athlete.face(delta.normalize());if(!r.started){r.started=true;r.animation=.65;energy=Math.max(0,energy-5);}r.animation=Math.max(0,(r.animation??0)-dt);if(!r.hit&&r.animation<=.325){r.hit=true;target.groundReaction?.();}if(r.animation<=0){reaction=null;player.guard(null);}return true;}
        if(r.kind==='revenge')r.remaining=aggression.remaining;else r.remaining-=dt;
        if(r.remaining<=0){reaction=null;player.guard(null);return false;}
        if(player.carrying||player.locked||player.jumping)return false;
        const delta=target.feet.clone().sub(feet).setY(0),distance=delta.length(),dir=delta.normalize();
        if(r.kind==='revenge'){
            if(target.fallen){player.guard(null);return true;}
            if(energy<=10){r.wait=true;player.guard(null);return true;}
            if(distance<=1.12&&Math.abs(target.lift-athlete.lift)<1.25){beginShove(dir,aggression.level>=8?Math.max(.8,r.force??.8):r.force??.5);return true;}
            player.guard(target.feet.clone().addScaledVector(dir,-.93),target.feet,4.2);
        }else{
            const goal=feet.clone().addScaledVector(dir,-3.3);
            player.guard(goal,goal,3.8);
        }
        return true;
    }
    function retrieve(){netPanel=null;netTime=0;escapeTime=blockedFor=0;finishRun.reset();roomThrow=false;
        contextAttention(null);attentionYaw=athlete.attentionYaw=0;
        passFlight=null;
        huddle=null;clearPhysicalAction();
        stopAmbient();longPass=null;athlete.cancelLongPass();openingKick=null;kickFollow=0;remoteRest=null;arrival=null;athlete.warmup(0);
        alley=alleyTarget=retreat=null;
        if(seatState){seatState.onExit?.();seatState=null;}benchHeld=false;footPass=fingerSpin=false;
        passing=false;movement.setScalar(0);shotQuality=null;stoppedByContact=exitPending=blocked=false;runningTime=defenseAge=0;defenseFrame=-1;swipe=recovery=0;headingLock=null;drive=null;lastFinish=null;lastDunk=null;contact.reset();guardPoint=botGoal=null;botSpeed=0;defending=false;transferLock=idleTime=0;
        finishAttempt(false);resetSerial++;bankPlan=null;cancelAim();flying=false;dribbling=false;held=false;target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');moveLeft=0;pendingShot=null;remoteAthlete=false;if(cfg)athlete.reset(home,cfg);vel.set(0,0,0);pos.copy(home);elapsed=0;accumulator=0;spin=0;lastScore=-1;if(everTouched)scheduleHint();request();
    }
    reset.addEventListener('click',e=>{e?.stopPropagation();if(controllable){selectBall();retrieve();}});
    let netZones=[];
    function rebuild(config,model){
        netZones=[];
        doorRoute=null;
        cfg=config;door=doorLeaf=doorCollider=null;passages=[];ballRoomVolumes=[];bodyWalls=[];model.updateMatrixWorld(true);boxes=[];rings=[];
        const addCollider=(o,bounds,dynamic=false)=>{
            const box={kind:o.name,lidImpact:o.userData.lidImpact,netImpact:o.userData.netImpact,cylinder:o.userData.ballCylinder??null,roomSurface:!!o.parent?.userData.room,source:dynamic?o:null,center:o.getWorldPosition(new THREE.Vector3()),bounds,inverse:o.matrixWorld.clone().invert(),rotation:new THREE.Matrix3().setFromMatrix4(o.matrixWorld),worldBounds:bounds.clone().applyMatrix4(o.matrixWorld).expandByScalar(R)};
            if(box.kind==='court-protection-net')netZones.push(box.worldBounds);
            boxes.push(box);return box;
        };
        model.traverse(o=>{
            if(o.userData.lidBounds)addCollider(o,o.userData.lidBounds);
            if(o.userData.entrance)passages.push({group:o,opening:o.userData.entrance,leaf:null,collider:null});
            if(o.userData.doorLeaf){
                const portal=passages.find(p=>p.group===o.parent);
                if(portal){
                    portal.leaf=o;
                    const {width,height,thickness,absent}=o.userData.doorLeaf;
                    if(!absent)portal.collider=addCollider(o,new THREE.Box3(new THREE.Vector3(0,0,-thickness/2),new THREE.Vector3(width,height,thickness/2)),true);
                }
            }
            if(o.userData.ballFence){const {length,height,opening}=o.userData.ballFence;const piece=(l,r,b,t)=>{if(r>l&&t>b){const bounds=new THREE.Box3(new THREE.Vector3(l,b,-.035),new THREE.Vector3(r,t,.035));addCollider(o,bounds);bodyWalls.push(bounds.clone().applyMatrix4(o.matrixWorld));}};if(opening){piece(-length/2,opening.left,0,height);piece(opening.right,length/2,0,height);piece(opening.left,opening.right,opening.height,height);}else piece(-length/2,length/2,0,height);}
            if(o.userData.ballRim){
                const center=o.getWorldPosition(new THREE.Vector3());
                const inside=center.x<0?1:-1;
                const scoring={...o.userData.ballScoring??{
                    inside,freeThrowX:-inside*(config.L/2-Math.min(5.8,config.L*.42)),
                    keyHalfWidth:Math.min(4.9,config.W*.48)/2,
                    threePointRadius:Math.min(6.75,config.W*.44,config.L*(config.half?.82:.40))
                },zoneBoundary:Math.min(config.L/2-.035,(config.innerMarkingLength||18)/2)/3};
                if(scoring.sideHoop)scoring.ringZ=center.z;
                rings.push({center,scoring});
            }
            if(!o.userData.ballCollider||!o.isMesh||o.geometry.type!=='BoxGeometry'&&!o.userData.ballCylinder)return;
            o.geometry.computeBoundingBox();
            addCollider(o,o.geometry.boundingBox.clone(),o.name==='rim-bracket'||!!o.userData.flexBoard);
            if(o.userData.bodyWall||/^(long|end)_[12]$/.test(o.parent?.name??''))
                bodyWalls.push(o.geometry.boundingBox.clone().applyMatrix4(o.matrixWorld));
        });
        for(const portal of passages){
            const e=portal.opening;
            if(!e.roomWidth&&e.type!=='exit'&&e.type!=='passage')continue;
            const half=e.roomWidth?e.roomWidth/2:(e.right-e.left)/2+.15,mid=(e.left+e.right)/2,depth=e.roomDepth??2.3,height=e.roomWidth?Math.max(2.45,e.height+.12):e.height+.2;
            portal.ballInverse=portal.group.matrixWorld.clone().invert();
            const bounds=new THREE.Box3(new THREE.Vector3(mid-half,0,Math.min(0,e.outward*depth)),new THREE.Vector3(mid+half,height,Math.max(0,e.outward*depth))).applyMatrix4(portal.group.matrixWorld).expandByScalar(R+.04);
            ballRoomVolumes.push({portal,bounds});
        }
        const fromCourt=typeof location!=='undefined'?new URLSearchParams(location.search).get('from_court'):null;
        const primary=(fromCourt&&passages.find(p=>String(p.opening.targetCourtId)===fromCourt))||passages.find(p=>p.opening.primary)||passages.find(p=>p.opening.type==='exit')||passages.find(p=>p.opening.type==='passage'&&p.opening.targetUrl)||null;
        door=primary?.group??null;doorLeaf=primary?.leaf??null;doorCollider=primary?.collider??null;
        // Start on the playing surface, slightly off centre.
        home.set(config.half?config.L*.14:0,R,([1,-1,0,1.7,-1.8,2.4,-1][ballId-1]??0)*Math.min(config.W*.13,2));
        retrieve();
    }
    let lastShot=null,bankPlan=null,attempt=null,lastLayup=null;
    function finishAttempt(made,ring=null,scoring=null){
        if(!attempt)return;
        const current=attempt;attempt=null;
        const profile=ring?shotProfile(shotOrigin,ring,scoring,cfg.L,null):current.profile;
        current.record({kind:profile.key,aimedKind:current.profile.key,cap:Math.round(profile.maximum*1000),made});
    }
    function prepareShot(dx,dy){
        const raw=shotVelocity(dx,dy,camera,cfg.L);
        if(raw.length()<.45||!canShoot())return;
        athlete.face(raw);
        lastFinish=null;drive=null;roomThrow=false;pendingShot=raw;
        athlete.startShot();
        request();
    }
    const finishRun=createFinishRun();
    function armFinish(dir,preferDunk,length=55,ms=120){
        if(clearNet())return false;
        if(!dribbling||held||athlete.jumping||athlete.busy||restTarget||!canShoot()||ms>285||length<24)return false;
        const ring=basket(dir);
        if(!ring||ring.center.clone().sub(feet).setY(0).normalize().dot(dir)<.72)return false;
        if(isBot()&&behindRim(feet,ring)>.42)return false;
        if(!finishRun.arm(ring,{preferDunk}))return false;
        if(isBot()){botGoal=ring.center.clone().setY(0);botSpeed=Math.max(moveSpeed,botSpeed,2.7);guardPoint=ring.center;}
        return true;
    }
    function beginRunningFinish(strength=0){
        if(!controllable||!canShoot()||restTarget||seatState||athlete.busy||athlete.jumping||aim||(!held&&!dribbling)||stoppedByContact||contact.stagger||contact.waiting||moveLeft<=0||movement.length()<2.35)return false;
        const course=movement.clone().setY(0).normalize(),ring=basket(course);
        if(!ring)return false;
        const delta=ring.center.clone().sub(feet).setY(0),range=delta.length();
        if(range<3||range>6||delta.clone().normalize().dot(course)<.72)return false;
        closeShot({kind:1,dir:delta.normalize(),ring,from:feet.clone(),travel:range-.85,runSpeed:movement.length(),userDrive:true,power:0});
        if(!drive?.userDrive)return false;
        setRunningFinishPower(strength);return true;
    }
    function setRunningFinishPower(strength){
        if(!drive?.userDrive)return false;
        const plan=runningFinishPower(player.dunkTier(drive.ring.center.y),strength,drive.hand);
        if(plan.kind===2&&athlete.promoteRunningFinish(plan.hand,1)){
            drive.kind=2;drive.power=plan.power;lastFinish='dunk';lastDunk=plan;
        }else if(drive.kind===1)drive.power=plan.power;
        return true;
    }
    function closeShot(info){
        if(!canShoot())return;
        const distance=info.from.clone().sub(info.ring.center).setY(0).length();
        const hand=(info.ring.scoring.sideHoop?info.from.x-info.ring.center.x:info.from.z-info.ring.center.z)*info.ring.scoring.inside>0?1:-1;
        const candidate=info.kind===2?dunkPlan(player.dunkTier(info.ring.center.y),info.runSpeed?2.75:distance,hand):null;
        const plan=candidate&&info.runSpeed?{...candidate,style:'two-step',turn:0,hang:0}:candidate;
        if(!plan){
            const bank=!info.ring.scoring.sideHoop&&info.dir.dot(new THREE.Vector3(-info.ring.scoring.inside,0,0))<Math.cos(Math.PI/12)-1e-8;
            info={...info,kind:1,travel:Math.max(0,distance-(info.userDrive ? .85 : 1.24)),bank,hand};
        }
        finishRun.reset();passing=false;roomThrow=false;drive=info;lastFinish=plan?'dunk':'layup';
        moveLeft=0;movement.setScalar(0);held=true;dribbling=false;
        const variant=plan?.hand??hand;
        const style=plan?.style??(lastLayup?.style==='floater'?'extended':'floater');
        if(!plan)lastLayup={hand:variant,style,bank:info.bank};
        lastDunk=plan;
        layupDirection.copy(info.dir);layupTravel=info.travel;
        athlete.face(info.dir);
        athlete.startShot(info.kind,false,info.ring.center.y,variant,style,1,pos.clone(),{...plan,...(info.runSpeed?{...finishStride(info.travel,info.runSpeed),forward:.75}:{}),travel:info.travel,distance,jump:player.jumpCm});
        pendingShot=info.dir.clone();
        request();
    }
    // A bot moves past the inner edge of all stacked panels before shooting.
    function netExit(){
        if(!netZones.length||!isBot()||!player.carrying)return null;
        const sign=Math.sign(feet.x);
        let edge=Infinity;
        for(const b of netZones){
            if(feet.z<b.min.z-.22||feet.z>b.max.z+.22||b.max.y<1.6)continue;
            if(sign*b.min.x<=0||sign*b.max.x<=0)continue;
            edge=Math.min(edge,Math.abs(b.min.x),Math.abs(b.max.x));
        }
        if(Math.abs(feet.x)<edge-.32)return null;
        return feet.clone().setX(sign*Math.max(0,edge-.92)).setY(0);
    }
    function clearNet(){
        const goal=netExit();
        if(!goal)return false;
        finishRun.reset();player.guard(goal,goal,3.55);return true;
    }
    function activeRings(){const target=spareBall?null:teamRim();return rings.filter(r=>r.scoring.sideHoop?!competitive():!target||r.center.distanceToSquared(target)<.01);}
    function basket(dir=null,mainOnly=false){
        let best=null,rank=-Infinity;
        for(const entry of activeRings()){
            if(mainOnly&&entry.scoring.sideHoop)continue;
            const to=entry.center.clone().sub(feet).setY(0);
            const range=to.length(),score=dir?to.normalize().dot(dir)-range*.001:-to.lengthSq();
            if(score>rank){rank=score;best=entry;}
        }
        return best;
    }
    function pass(dir,strength=.5,distance=null,elevation=null,bounce=false,behind=false,aimPoint=null,ready=null){
        if(ready&&!ready())return false;
        alleyTarget=null;
        if(timeoutActive()||restTarget||seatState||retreat||alley||longPass||!controllable||(!held&&!dribbling)||athlete.busy||aim||!mayPass(player))return false;
        strength=THREE.MathUtils.clamp(Number(strength)||0,0,1);
        if(behind)return directedBehindPass(null);
        if(strength>.70&&!bounce){
            const direction=dir.clone().setY(0).normalize();
            if(!direction.lengthSq())return false;
            held=true;dribbling=false;player.stop();player.guard(null);athlete.face(direction);athlete.gather(-1);
            const hand=athlete.side<0?-1:1;
            const point=aimPoint?.isVector3&&[aimPoint.x,aimPoint.y,aimPoint.z].every(Number.isFinite)?aimPoint.clone():distance!=null?feet.clone().addScaledVector(direction,distance).setY(1.22):null;
            longPass={dir:direction,strength,point,elevation,hand,time:0,hold:.20+Math.random()*.30,ready};
            athlete.windPass(hand,.001);request();return true;
        }
        const speed=bounce&&distance!=null?THREE.MathUtils.clamp((distance-.42)/.76,3.8,12):passSpeed(strength);
        const time=distance==null ? .32+.54*strength : THREE.MathUtils.clamp((distance-.42)/speed,.15,1.25);
        athlete.face(dir);athlete.pushPass();
        pos.copy(feet).addScaledVector(dir,.42).setY(athlete.height*.68+athlete.lift);
        const velocity=dir.clone().multiplyScalar(speed);
        if(bounce&&distance!=null&&distance>2){
            // Solve the floor contact time against the same .64 restitution
            // used by step(), rather than using one fixed downward angle.
            const total=Math.max(.16,(distance-.42-.32)/speed);
            let error=Infinity;
            for(let i=12;i<=82;i++){
                const t=total*i/100;
                const y=(R-pos.y+.5*G*t*t)/t;
                const after=total-t;
                const atCatch=R+.64*(G*t-y)*after-.5*G*after*after;
                const cost=Math.abs(atCatch-1.10)+Math.max(0,Math.abs(y)-9)*.3;
                if(cost<error){error=cost;velocity.y=y;}
            }
        }else if(elevation==null)velocity.y=(1.22-pos.y)/time+.5*G*time;
        else{velocity.multiplyScalar(Math.cos(elevation));velocity.y=speed*Math.sin(elevation);}
        lastShot=null;pendingShot=drive=null;passing=true;footPass=false;blocked=false;
        movement.setScalar(0);
        receiveImpact(velocity,new THREE.Vector3());beginPassFlight();onPassReleased(player);return true;
    }
    function tickLongPass(dt){
        const p=longPass;
        if(!p)return;
        if(!held||parked){longPass=null;athlete.cancelLongPass();return;}
        p.time+=dt;
        if(p.behind){
            athlete.carry(pos,false,0);
            if(p.time+1e-6<behindReleaseTime)return;
            longPass=null;
            if(!mayPass(player)||timeoutActive()||p.receiver&&!validBehindTarget(p.receiver,p.side)){
                athlete.cancelLongPass();return;
            }
            const plan=behindPassPlan(player,p.receiver??p.target,p.side,{passSpeed,release:pos.clone()});
            if(!plan){athlete.cancelLongPass();return;}
            lastShot=null;pendingShot=drive=alleyTarget=null;passing=true;footPass=false;blocked=false;
            const v=plan.velocity;
            receiveImpact(new THREE.Vector3(v.x,v.y,v.z),new THREE.Vector3());beginPassFlight();onPassReleased(player);
            return;
        }
        const swingStart=.18+p.hold,releaseAt=swingStart+.14;
        const phase=p.time<.18?.30*p.time/.18:p.time<swingStart?.30:.30+.37*THREE.MathUtils.clamp((p.time-swingStart)/.14,0,1);
        athlete.windPass(p.hand,Math.max(.001,phase));athlete.carry(pos,false,0);
        if(p.time+1e-6<releaseAt)return;
        if(p.ready&&!p.ready()){longPass=null;athlete.cancelLongPass();return;}
        longPass=null;
        const speed=passSpeed(p.strength);
        let direction=p.dir.clone(),horizontal=speed*Math.cos(p.elevation??.18),vertical=speed*Math.sin(p.elevation??.18);
        if(p.point){
            const delta=p.point.clone().sub(pos),rise=delta.y;delta.y=0;
            const range=delta.length();
            if(range>.12&&delta.dot(p.dir)>.08){
                const plan=longPassLaunch(range,rise,p.strength);
                direction=delta.normalize();horizontal=plan.horizontal;vertical=plan.vertical;
            }
        }
        const velocity=direction.multiplyScalar(horizontal);velocity.y=vertical;
        lastShot=null;pendingShot=drive=null;passing=true;footPass=false;blocked=false;
        athlete.releaseLongPass();receiveImpact(velocity,new THREE.Vector3());beginPassFlight();onPassReleased(player);
    }
    function validBehindTarget(receiver,side){
        return !receiver.visitingDesk&&!receiver.performingFeint&&selectBehindReceiver(player,[receiver],side)===receiver;
    }
    function directedBehindPass(receiver){
        if(timeoutActive()||!controllable||!player.carrying||player.locked||player.jumping||player.performingFeint||!mayPass(player))return false;
        const side=behindSide(player);
        if(receiver&&!validBehindTarget(receiver,side))return false;
        if(!receiver&&isBot())return false;
        const target=receiver?null:{feet:feet.clone().addScaledVector(new THREE.Vector3(Math.cos(athlete.heading),0,-Math.sin(athlete.heading)),side*5)};
        player.stop();player.guard(null);stopAmbient();held=true;dribbling=false;athlete.gather(-1);
        longPass={behind:true,time:0,receiver,target,side};
        athlete.startBehind(pos);request();return true;
    }
    function lobTo(receiver,plan){
        if(!player.carrying||player.locked||player.jumping||!mayPass(player)||!receiver.prepareAlley(plan))return false;
        const dir=plan.target.clone().sub(feet).setY(0).normalize();
        athlete.face(dir);athlete.pushPass();
        pos.copy(feet).addScaledVector(dir,.42).setY(athlete.height*.68+athlete.lift);
        const velocity=plan.target.clone().sub(pos).divideScalar(plan.time);
        velocity.y+=.5*G*plan.time;
        passing=true;blocked=false;lastShot=null;pendingShot=drive=null;
        movement.setScalar(0);receiveImpact(velocity,new THREE.Vector3());
        alleyTarget=receiver.id;footPass=false;return true;
    }
    const highArcShots=new WeakMap();
    function shoot(dir,pitch,quality=null,strength=null,afterStep=false){
        if(restTarget||seatState||!canShoot()||!controllable||(!held&&!dribbling)||athlete.busy||aim)return;
        if(clearNet())return;
        const ring=basket(dir);
        if(!isBot()&&!competitive()&&roomAim(dir)){
            finishRun.reset();passing=false;movement.setScalar(0);moveLeft=0;dribbling=false;held=true;lastFinish=null;drive=null;shotQuality=null;
            athlete.face(dir);
            const elevation=THREE.MathUtils.clamp(.38+(Number(pitch)||0),-.20,1.20),speed=passSpeed(THREE.MathUtils.clamp(strength??.48,0,1));
            const raw=dir.clone().setY(0).normalize().multiplyScalar(speed*Math.cos(elevation));raw.y=speed*Math.sin(elevation);
            athlete.startShot(0,false,3.05,0,'shot',-1,null,{mid:true,charge:(strength??0)*1.25,jump:player.jumpCm});
            roomThrow=true;pendingShot=raw;request();return;
        }
        if(!ring)return;
        roomThrow=false;
        const behind=isBot()&&behindRim(feet,ring)>.42;
        // Make room for the shooting hand before releasing next to the glass.
        if(behind&&!afterStep&&!athlete.jumping&&behindRim(feet,ring)<1.24){
            const back=new THREE.Vector3();back[ring.scoring.sideHoop?'z':'x']=-ring.scoring.inside;
            player.stop();player.guard(null);held=true;dribbling=false;athlete.face(dir);
            retreat={ring,back,phase:'step',elapsed:0,quality,length:1.34-behindRim(feet,ring)};
            request();return;
        }
        if(!isBot()&&beginRunningFinish(strength??0))return;
        if(armFinish(dir,true)){shotQuality=quality;return;}
        finishRun.reset();passing=false;movement.setScalar(0);shotQuality=quality;
        athlete.face(dir);moveLeft=0;dribbling=false;held=true;lastFinish=null;
        const mid=pointsForShot(feet,ring.center.x,ring.scoring)===2;
        const quick=athlete.jumping;
        athlete.startShot(0,quick,ring.center.y,0,'shot',-1,null,{mid:true,charge:(strength??0)*1.25,jump:player.jumpCm});
        const origin=athlete.release();
        const to=ring.center.clone().sub(origin);
        const horizontal=Math.max(.2,to.dot(dir));
        // Elevation shapes the arc. A horizontal aiming error still misses the hoop.
        const time=mid?THREE.MathUtils.clamp(.60+.067*horizontal+.13*pitch,.68,1.19)
            :THREE.MathUtils.clamp(.75+.068*horizontal+.24*pitch,.7,1.95);
        // The middle band reaches the hoop. Outside it the ball physically
        // falls short or travels long before the accuracy calculation.
        const power=strength==null?1:1+Math.min(0,strength-.44)*1.25+Math.max(0,strength-.56)*.82;
        pendingShot=dir.clone().multiplyScalar(horizontal*power/time);
        if(behind)highArcShots.set(pendingShot,ring);
        // Correct only the lateral offset from the shooting shoulder.
        if(!quick)pendingShot.addScaledVector(new THREE.Vector3(dir.z,0,-dir.x),.078/time);
        pendingShot.y=(to.y+.5*G*time*time)/time;
        if(quick)launch();
        request();
    }
    function launch(){
        if(isBot())groundedExercises=2;
        passFlight=null;
        const raw=pendingShot,freeRoom=roomThrow&&!drive;pendingShot=null;roomThrow=false;blocked=false;footPass=false;
        pos.copy(athlete.release());
        shotOrigin.copy(drive?.from??feet);
        if(drive){
            const to=drive.ring.center.clone().sub(pos);
            if(drive.kind===2){
                // Release from the real animated grip above the rim. A blocked
                // approach does not teleport the ball to the cylinder.
                const drop=Math.max(0,-to.y),speed=3.8+(drive.userDrive?(drive.power??0)*2.2:0);
                const duration=Math.max(.045,(Math.sqrt(speed*speed+2*G*drop)-speed)/G);
                raw.copy(to).setY(0).divideScalar(duration).clampLength(0,1.1);
                raw.y=-speed;
            }else{
                const duration=.58;
                raw.copy(drive.dir).multiplyScalar(Math.max(0,to.dot(drive.dir))/duration);
                raw.y=(to.y+.5*G*duration**2)/duration;
            }
        }
        bankPlan=null;
        const skills=effectiveSkills();
        const quality=shotQuality;shotQuality=null;
        const highArcRing=highArcShots.get(raw);
        const lob=highArcRing&&isBot()&&!drive&&!freeRoom&&overBoardFlight(pos,highArcRing,shotOrigin,cfg.L,skills,quality,G);
        let velocity;
        if(lob){
            velocity=lob.velocity;raw.copy(velocity);lastShot=lob.shot;
        }else if(drive?.kind===2){
            // The ball is already above the hoop. Keep its downward velocity.
            const {center,scoring}=drive.ring;
            const index=rings.indexOf(drive.ring);
            if(index>=0&&pos.y>=center.y&&pos.y-center.y<.45&&pos.clone().setY(center.y).distanceTo(center)<.25)
                onHoopContact(index,9,'dunk',raw.clone());
            const profile=shotProfile(shotOrigin,center,scoring,cfg.L,skills,quality);
            const qualified=pos.y>center.y+.15&&!!intendedTarget(pos,raw,[drive.ring],G);
            velocity=raw.clone();
            // A clean downward finish depends on rim clearance and contact.
            lastShot={...profile,qualified,success:qualified,probability:qualified?1:0};
        }else if(drive?.kind===1){
            const flight=layupFlight(pos,drive);
            velocity=flight.velocity;raw.copy(velocity);bankPlan=flight.bank;
            lastShot={...shotProfile(shotOrigin,drive.ring.center,drive.ring.scoring,cfg.L,null),
                qualified:true,probability:.9,roll:flight.roll,success:flight.success,target:bankPlan?'board':'rim'};
        }else if(freeRoom){velocity=raw.clone();lastShot=null;}else velocity=assistedVelocity(pos,raw,rings,cfg.L,skills,Math.random,G,result=>{lastShot=result;bankPlan=result.bank??null;},shotOrigin,quality);
        if(drive){
            const opponent=peers().find(p=>p.id!==ballId&&p.visible&&p.blocking&&Math.hypot(p.feet.x-pos.x,p.feet.z-pos.z)<.75&&pos.y<=p.height+p.lift+.38);
            if(opponent){blocked=true;bankPlan=null;velocity.multiplyScalar(-.35);velocity.y=-1.6;if(lastShot){lastShot.blocked=true;lastShot.success=false;}}
        }
        drive=null;
        onShot();const record=spareBall&&competitive()?null:startAttempt(),profile=freeRoom?null:attemptProfile(pos,raw,rings,cfg.L,shotOrigin);
        attempt=record&&profile?{record,profile}:null;
        hideHint();held=false;vel.copy(velocity);flying=true;elapsed=0;accumulator=0;lastScore=-1;
        target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');
        request();
    }
    function clamped(e){
        const dx=e.clientX-aim.x,dy=e.clientY-aim.y;
        const scale=!held?1:Math.min(1,LIMIT/Math.max(.001,Math.hypot(dx,dy)));
        return [dx*scale,dy*scale];
    }
    function pickupTarget(){
        if(benchHeld||seatState||alley||retreat)return null;
        if(dualBalls()&&!held&&!dribbling){
            return peers().filter(p=>p.loose).sort((a,b)=>a.ball.distanceToSquared(feet)-b.ball.distanceToSquared(feet))[0]?.ball??null;
        }
        if(sharedBall()&&(ballId===1||practiceSpare())&&!held&&!dribbling){
            return peers().filter(p=>p.loose&&(p.spareBall||canClaim(ballId))).sort((a,b)=>a.ball.distanceToSquared(feet)-b.ball.distanceToSquared(feet))[0]?.ball??null;
        }
        if(!canClaim(ballId))return null;
        if(parked)return peers().find(p=>p.loose&&!p.spareBall)?.ball;
        return !flying&&!dribbling&&!held?pos:null;
    }
    function walkDestination(dx,dy,start=aim){
        // A drag begins at the torso, while the loose ball lies on the floor.
        const point=pickupTarget();
        if(start&&point){
            const rect=stage.getBoundingClientRect(),ball=point.clone().project(camera);
            if(Math.hypot(start.x+dx-rect.left-(1+ball.x)*rect.width/2,start.y+dy-rect.top-(1-ball.y)*rect.height/2)<20)
                return point.clone().setY(0);
        }
        const scale=(camera.top-camera.bottom)/(camera.zoom||1)/Math.max(1,stage.clientHeight);
        const right=new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld,0);
        right.y=0;right.normalize();
        const forward=camera.getWorldDirection(new THREE.Vector3());
        const elevation=Math.max(.2,Math.abs(forward.y));forward.y=0;forward.normalize();
        const end=feet.clone().addScaledVector(right,dx*scale).addScaledVector(forward,-dy*scale/elevation);
        return constrain(end);
    }
    function trace(dx,dy){
        vector.style.background=held?'#36b96b':'#e88025';
        if(held){
        const v=shotVelocity(dx,dy,camera,cfg.L);
        if(v.lengthSq()>0)athlete.face(v);
        const origin=athlete.release();
        const skills=getSkills();
        const intended=skills&&Math.hypot(dx,dy)>=5?intendedTarget(origin,v,rings,G):null;
        const profile=intended?shotProfile(feet,intended.entry.center,intended.entry.scoring,cfg.L,skills):null;
        aimRim.visible=!!profile&&Number(skills[profile.key])===10;
        if(aimRim.visible)aimRim.position.copy(intended.entry.center);
        const samples=[];
        for(let i=0;i<80;i++){
            const t=i*.035;
            const p=origin.clone().addScaledVector(v,t);p.y-=G*t*t/2;
            if(p.y<R-1e-5)break;
            samples.push(p);
        }
        guide.geometry.dispose();guide.geometry=new THREE.BufferGeometry().setFromPoints(samples);
        guide.computeLineDistances();guide.visible=samples.length>1;
        }else{
            guide.visible=false;aimRim.visible=false;
            const start=feet.clone().project(camera),end=walkDestination(dx,dy).project(camera);
            dx=(end.x-start.x)*stage.clientWidth/2;dy=(start.y-end.y)*stage.clientHeight/2;
        }
        vector.style.display=Math.hypot(dx,dy)>2?'block':'none';
        vector.style.width=Math.hypot(dx,dy)+'px';
        vector.style.transform='rotate('+Math.atan2(dy,dx)+'rad)';
        request();
    }
    let returnTransfer=null;
    function feint(kind){
        if(!controllable||athlete.busy||athlete.jumping||athlete.gathering||aim||athlete.feint||returnTransfer||!kind)return false;
        if(held)toggleDribble();
        if(!dribbling)return false;
        if(Math.abs(kind)===2&&isBot()){
            const paired=Math.random()<.35;
            const leg=Math.random()<.5?-1:1;
            athlete.fake(2*leg);
            if(paired)returnTransfer={leg:-leg,hand:-athlete.side,delay:.1+.4*Math.random(),waiting:false};
        }else{
            const leg=moveLeft>0?lastSlope:-athlete.side;
            athlete.fake(Math.abs(kind)===2?2*leg:kind);
        }
        idleTime=0;request();return true;
    }
    function tickReturnTransfer(dt){
        const next=returnTransfer;
        if(!next)return;
        if(!isBot()||!dribbling||player.locked||athlete.jumping||athlete.gathering||athlete.passFake){returnTransfer=null;return;}
        if(athlete.feint)return;
        // The first transfer switches hands on its last frame. Start the gap there.
        if(athlete.side!==next.hand){returnTransfer=null;return;}
        if(!next.waiting){next.waiting=true;return;}
        next.delay-=dt;
        if(next.delay>1e-8)return;
        returnTransfer=null;
        athlete.fake(2*next.leg);
        idleTime=0;request();
    }
    function cross(start,x,y){
        return crossStroke(start.x-start.cx,start.y-start.cy,x-start.x,y-start.y,performance.now()-start.started);
    }
    function gestureStart(e){
        const r=stage.getBoundingClientRect();
        return {x:e.clientX,y:e.clientY,cx:r.left+parseFloat(target.style.left),
            cy:r.top+parseFloat(target.style.top),started:performance.now()};
    }
    target.addEventListener('pointerdown',e=>{
        // On narrow screens the two minimum-size touch targets often overlap.
        let nearest=player,best=player.hitDistance(e);
        for(const peer of peers()){
            const distance=peer.hitDistance(e);
            if(distance<best){nearest=peer;best=distance;}
        }
        if(Number.isFinite(best)&&!nearest.ai)nearest.begin(e);
    });
    function begin(e){
        if(departure||seatState||restTarget||arrival||timeoutActive()&&!isBot())return;
        if(!actorEnabled||!controllable||isRemoteControlled()||!cfg||aim||e.button!==0)return;
        if(isBot())return;
        if(closeView()||athlete.busy||orbit.enabled===false)return;
        e.preventDefault();e.stopPropagation();
        onGameplay();const selected=isSelected();touchBall();idleTime=0;guardPoint=null;defending=false;
        aim={...gestureStart(e),selected,id:e.pointerId,dx:0,dy:0,maxDrag:0};
        onAimChange(true);target.setPointerCapture(e.pointerId);target.style.cursor='grabbing';request();
    }
    target.addEventListener('pointermove',e=>{
        if(aim?.id!==e.pointerId)return;
        e.preventDefault();e.stopPropagation();
        [aim.dx,aim.dy]=clamped(e);aim.maxDrag=Math.max(aim.maxDrag,Math.hypot(aim.dx,aim.dy));aim.traceDirty=true;request();
    });
    target.addEventListener('pointerup',e=>{
        if(aim?.id!==e.pointerId)return;
        e.preventDefault();e.stopPropagation();
        const [dx,dy]=clamped(e);
        const tap=Math.max(aim.maxDrag,Math.hypot(dx,dy))<5&&performance.now()-aim.started<450;
        const gesture=aim,wasSelected=aim.selected;
        cancelAim();
        if(tap){
            if(wasSelected){moveLeft=0;toggleDribble();}
        }else if(Math.hypot(dx,dy)>=5){
            if(held)prepareShot(dx,dy);
            else if(!(wasSelected&&feint(cross(gesture,e.clientX,e.clientY)))){
                const dir=groundDirection(dx,dy,camera),length=Math.hypot(dx,dy);
                if(!armFinish(dir,length>=48,length,performance.now()-gesture.started))move(dx,dy,gesture);
            }
        }
        scheduleHint();request();
    });
    function move(dx,dy,gesture){
        if(Math.abs(dx)>2)lastSlope=Math.sign(dx);
        idleTime=0;
        destination.copy(walkDestination(dx,dy,gesture));
        moveDirection.subVectors(destination,feet);
        moveLeft=moveDirection.length();moveDirection.normalize();
        const start=feet.clone().project(camera);
        const screenDistance=point=>Math.hypot((point.x-start.x)*stage.clientWidth/2,(point.y-start.y)*stage.clientHeight/2);
        const maxVector=Math.max(...[-1,1].flatMap(a=>[-1,1].map(b=>screenDistance(new THREE.Vector3(a*(cfg.L/2-.6),0,b*(cfg.W/2-.6)).project(camera)))));
        moveSpeed=dribbleSpeed(screenDistance(destination.clone().project(camera)),maxVector,getSkills()?.speed)*energyFactor();
    }
    for(const event of ['pointercancel','lostpointercapture'])target.addEventListener(event,e=>{if(aim?.id===e.pointerId){cancelAim();scheduleHint();request();}});
    target.addEventListener('keydown',e=>{
        if(!actorEnabled||!controllable||!cfg||aim)return;
        if(isBot()){if(e.key==='Enter'||e.key===' '){e.preventDefault();menu();}return;}
        if(closeView()||athlete.busy)return;
        const arrows={ArrowLeft:[-24,0],ArrowRight:[24,0],ArrowUp:[0,-24],ArrowDown:[0,24]};
        if(arrows[e.key]&&!held){e.preventDefault();touchBall();move(...arrows[e.key]);request();}
        if(e.key===' '||e.key==='Enter'||e.key.toLowerCase()==='d'){
            e.preventDefault();touchBall();
            if(held&&e.key!=='d')prepareShot(0,-50);else toggleDribble();
        }
        if(e.key==='Escape'){e.preventDefault();target.blur();onBlur();}
    });
    function reflect(n,restitution=.68){
        const dot=vel.dot(n);if(dot<0)vel.addScaledVector(n,-(1+restitution)*dot);
    }
    let deskCooldown=0;
    let netPanel=null,netTime=0,netTouch=null,netRetry=0;
    const netHits=new Set();
    function nudgeNet(){
        for(const actor of peers()){
            if(!actor.jumping){netHits.delete(actor.id);continue;}
            if(!actor.blocking||!actor.visible||netHits.has(actor.id)||actor.lift<.08||
                actor.height+actor.lift+.48<pos.y||Math.hypot(actor.feet.x-pos.x,actor.feet.z-pos.z)>.94)continue;
            netHits.add(actor.id);
            netPanel.netImpact?.(pos,new THREE.Vector3(0,-1,0),3.6);
            const b=netPanel.worldBounds;
            const low=b.min.z,high=b.max.z;
            const open=low< -cfg.W/2-.16?1:high>cfg.W/2+.16?-1:pos.z-low<high-pos.z?-1:1;
            const left=open>0?high-pos.z:pos.z-low;
            // Each impulse advances by up to 75 cm along the horizontal rope.
            netRetry=.33;
            vel.set(0,1.15,open*2.35);
            if(left<.78){netPanel=null;netTime=0;netRetry=.48;vel.z=open*3.1;}
            request();return;
        }
    }
    function collideBox(box){
        if(!box.worldBounds.containsPoint(pos))return false;
        local.copy(pos).applyMatrix4(box.inverse);
        let distance;
        if(box.cylinder){
            distance=cylinderDistance(local,box.cylinder.radius,box.cylinder.half,normal,closest);
            if(distance>=R)return false;
        }else{
        box.bounds.clampPoint(local,closest);
        normal.copy(local).sub(closest);
        distance=normal.length();
        if(distance>=R)return false;
        if(distance<1e-8){
            const b=box.bounds;
            const faces=[local.x-b.min.x,b.max.x-local.x,local.y-b.min.y,b.max.y-local.y,local.z-b.min.z,b.max.z-local.z];
            const index=faces.indexOf(Math.min(...faces));
            normal.set(0,0,0);normal.setComponent(Math.floor(index/2),index%2?1:-1);
            distance=-faces[index];
        } else normal.divideScalar(distance);
        }
        normal.applyMatrix3(box.rotation).normalize();
        pos.addScaledVector(normal,R-distance+.0001);
        if(box.kind==='court-protection-net'&&normal.y>.64)netTouch=box;
        const impact=-vel.dot(normal),plan=bankPlan;
        if(box.lidImpact){
            deskCooldown=.32;
            if(impact>.15)box.lidImpact(normal,impact,pos);
        }
        if(impact>.7)box.netImpact?.(pos,normal,impact);
        if(plan&&box.kind==='backboard'&&Math.abs(box.center.x-plan.x)<.6&&normal.x*plan.inside>.9&&vel.dot(normal)<0){
            bankPlan=null;
            // Redirect only after an actual rebound from the front face.
            const time=.30;
            const targetZ=plan.z+(plan.success?0:plan.missSide*.60);
            vel.set((plan.x-pos.x)/time,(plan.y-pos.y+.5*G*time*time)/time,(targetZ-pos.z)/time);
            if(lastShot)lastShot.boardContact=true;
        }else{if(plan&&vel.dot(normal)<0)bankPlan=null;reflect(normal,box.kind==='court-protection-net'?.28:.68);if(box.kind==='court-protection-net'&&impact>0)vel.multiplyScalar(.82);}
        const supported=box.roomSurface&&normal.y>.65;
        if(supported&&impact>=0&&impact<.55){vel.y=0;vel.x*=.975;vel.z*=.975;}
        if(box.kind==='backboard'&&impact>.04){
            const index=rings.findIndex(r=>Math.hypot(r.center.x-box.center.x,r.center.z-box.center.z)<.65);
            if(index>=0)onHoopContact(index,Math.min(16,impact)*.55,'board',vel.clone());
        }
        return supported;
    }
    function collideRing({center:ring,scoring},index){
        const dx=pos.x-ring.x,dz=pos.z-ring.z,rad=Math.hypot(dx,dz);
        const near=local.set(ring.x+(rad>1e-8?dx/rad*.23:.23),ring.y,ring.z+(rad>1e-8?dz/rad*.23:0));
        normal.copy(pos).sub(near);
        const distance=normal.length();
        if(distance<R+.025&&distance>1e-8){
            normal.divideScalar(distance);pos.addScaledVector(normal,R+.025-distance+.0001);
            const impact=-vel.dot(normal);
            if(impact>.04){
                bankPlan=null;onHoopContact(index,impact,'rim',vel.clone());
            }
            reflect(normal,.72);
            return;
        }
        if(canShoot()&&activeRings().some(r=>r.center===ring)&&!passing&&lastScore!==index&&vel.y<0&&prev.y>ring.y&&pos.y<=ring.y){
            const t=(prev.y-ring.y)/(prev.y-pos.y);
            const x=THREE.MathUtils.lerp(prev.x,pos.x,t)-ring.x,z=THREE.MathUtils.lerp(prev.z,pos.z,t)-ring.z;
            if(Math.hypot(x,z)<.23-.025-R){lastScore=index;
                if(!blocked&&lastDunk?.hang&&lastFinish==='dunk')athlete.gripRim(lastDunk.hang);
                const earned=scoring.sideHoop?0:pointsForShot(shotOrigin,ring.x,scoring);if(!spareBall||!competitive())points+=earned;displayScore();finishAttempt(true,ring,scoring);onScore(index,vel.clone(),earned,lastFinish==='dunk'||lastFinish==='alley-oop'?'dunk':'shot');}
        }
    }
    function step(){
        if(netPanel){
            if(netRetry>0){
                const dt=Math.min(netRetry,STEP);
                pos.z+=vel.z*dt;pos.y+=vel.y*dt;vel.y-=2*1.15*dt/.33;
                netRetry-=dt;
                if(netRetry<=0)vel.setScalar(0);
            }else nudgeNet();
            return;
        }
        deskCooldown=Math.max(0,deskCooldown-STEP);
        netTouch=null;netRetry=Math.max(0,netRetry-STEP);
        prev.copy(pos);pos.addScaledVector(vel,STEP);pos.y-=.5*G*STEP*STEP;vel.y-=G*STEP;
        if(!blocked&&vel.y>0&&pos.y>1.3){
            for(const other of peers()){
                if(other.id===ballId||!other.visible||!other.blocking||pos.y>other.height+other.lift+.38)continue;
                const hand=other.feet.clone().setY(pos.y);
                if(hand.distanceTo(pos)>.92)continue;
                blocked=true;bankPlan=null;vel.multiplyScalar(-.44);vel.y=-1.4;break;
            }
        }
        if(hitRecorder(passFlight,prev,pos,vel)){
            vel.multiplyScalar(-.45);bankPlan=null;passFlight=null;
        }
        if(passing&&(!footPass||elapsed>.18)&&(!teamBallMode()||spareBall||casualPass(null))&&catchBench(player,pos,vel)){
            finishAttempt(false);flying=passing=held=dribbling=false;benchHeld=true;footPass=false;vel.setScalar(0);hideHint();return;
        }
        if(passing&&!alleyTarget&&elapsed>.12){
            for(const other of peers()){
                if(other===player||!other.visible||!other.local||!casualPass(other)||passFlight&&vel.length()>passSpeed(.8))continue;
                if(!other.receiveInactive?.(player,pos,vel))continue;
                finishAttempt(false);flying=passing=held=dribbling=false;benchHeld=true;footPass=false;vel.setScalar(0);hideHint();return;
            }
        }
        if(passing&&alleyTarget){
            const other=peers().find(p=>p.id===alleyTarget);
            if(other?.visible&&(spareBall?canReceive(other):canClaim(other.id))&&other.alleyReach(pos)&&
                (dualBalls()?other.ballAvailable||independentFree()&&other.parked:sharedBall()&&other.parked)){
                const point=pos.clone();
                finishAttempt(false);bankPlan=null;alleyTarget=null;
                if(dualBalls()){if(!player.exchangeFreeBall(other))return;}
                else if(spareBall){if(!player.exchangeSpare(other))return;}
                else player.park(true,true);
                other.finishAlley(point);return;
            }
        }
        // Hands can intercept the ball before the body capsule. Only the
        // local shared-ball simulation may transfer to another player slot.
        for(const other of peers()){
            if(!other.visible||!canReceive(other)||!other.local||other.locked||other.carrying||other.blocking||other.jumping&&!other.catching||
                (other.id===ballId?elapsed<.30||transferLock:spareBall?!other.parked&&!other.ballAvailable:dualBalls()?!(other.ballAvailable||independentFree()&&other.parked):!sharedBall()||!other.parked))continue;
            if(other.catching&&pos.distanceToSquared(other.feet.clone().setY(other.height+other.lift))<4)
                other.trackCatch(pos);
            const rolling=other.ai&&pos.y<.45&&Math.abs(vel.y)<2&&vel.length()<5&&
                other.feet.distanceTo(pos.clone().setY(0))<.55;
            if(!rolling&&!catchInReach(pos,vel,other.feet,other.heading,other.height,other.lift,other.catching))continue;
            const point=pos.clone();
            if(dualBalls()&&other.id!==ballId&&!other.ballAvailable&&!(independentFree()&&other.parked))continue;
            const receivedFlight=passing?passFlight:null;
            finishAttempt(false);bankPlan=null;alleyTarget=null;
            if(other.id===ballId){
                flying=passing=dribbling=false;passFlight=null;footPass=false;held=true;vel.setScalar(0);if(!isBot()){moveLeft=0;movement.setScalar(0);}
                athlete.receiveCatch(point);hideHint();request();
            }else if(spareBall){
                if(!player.exchangeSpare(other))continue;
                other.catchBall(point);
            }else if(dualBalls()){
                if(!player.exchangeFreeBall(other))continue;
                other.catchBall(point);
                if(receivedFlight&&independentFree())onIndependentCatch(other,receivedFlight.source,receivedFlight);
            }else{
                player.park(true,true);other.catchBall(point);
            }
            return;
        }

        // Local catch transfers possession; online ownership stays unchanged.
        for(const other of peers()){
            if(!other.visible||other.id===ballId&&elapsed<.18)continue;
            const bottom=other.lift+.24,top=other.lift+other.height-.16;
            const center=other.feet.clone().setY(THREE.MathUtils.clamp(pos.y,bottom,top));
            const n=pos.clone().sub(center),distance=n.length(),radius=.28+R;
            if(distance>=radius)continue;
            if(distance<1e-6)n.copy(vel).negate().normalize();else n.divideScalar(distance);
            if(!n.lengthSq())n.set(1,0,0);
            if(passing&&passFlight&&other!==passFlight.source&&!passFlight.victims.has(other.id)&&!other.fallen&&!other.seated&&vel.dot(n)<0){
                const hit=passImpact({kind:'pass',contact:true,force:vel.length()/passSpeed(1),normalSpeed:relativeNormalSpeed(vel,null,n),heading:other.heading,incoming:vel,height:other.height,localY:Math.max(0,pos.y-other.lift)});
                if(hit?.reaction){passFlight.victims.add(other.id);const dir=vel.clone().setY(0).normalize();other.receiveShove?.(passFlight.source,dir,hit.force,hit);}
            }
            pos.addScaledVector(n,radius-distance+.001);reflect(n,.52);bankPlan=null;
        }
        let supported=false;
        for(const box of boxes)if(collideBox(box))supported=true;
        // The real table and lid get first contact, before a seated catch.
        if(!deskCooldown&&catchDesk(player,pos,vel)){
            finishAttempt(false);flying=passing=held=dribbling=false;benchHeld=true;
            passFlight=alleyTarget=bankPlan=null;footPass=false;vel.setScalar(0);hideHint();return;
        }
        if(netTouch&&netRetry<=0&&vel.length()<.85){
            netTime+=STEP;
            if(netTime>.24){
                netPanel=netTouch;netHits.clear();vel.setScalar(0);finishAttempt(false);
                passing=false;passFlight=bankPlan=null;blocked=true;return;
            }
        }else netTime=Math.max(0,netTime-STEP*.25);
        for(let i=0;i<rings.length;i++)collideRing(rings[i],i);
        if(pos.y<R){
            pos.y=R;
            if(vel.y<0)vel.y=Math.abs(vel.y)*(footPass?.28:.64);
            if(vel.y<.35)vel.y=0;
            const friction=footPass?Math.exp(-STEP*1.10):.975;
            vel.x*=friction;vel.z*=friction;
        }
        if(pos.y<=R+.005&&vel.y===0){const friction=footPass?Math.exp(-STEP*.45):.986;vel.x*=friction;vel.z*=friction;}
        elapsed+=STEP;spin+=vel.length()*STEP/(2*Math.PI*R);
        const settled=(pos.y<=R+.01||supported&&vel.y===0)&&vel.length()<.12;
        if(reflectExitBall(settled))return;
        if(elapsed>16&&attempt)finishAttempt(false);
        if(settled){
            if(pos.y<=R+.01)pos.y=R;
            finishAttempt(false);alleyTarget=null;flying=false;footPass=false;vel.set(0,0,0);scheduleHint();
        }
        if(ballEscaped(pos))retrieve();
    }
    // Only skip the expensive stationary actor step. A moving or interacting
    // actor always executes the original simulation, including ball physics.
    function sleepStep(seconds){
        if(!trainingSleep(player)||!actorEnabled||!controllable||!isBot()||!parked||!athlete.canSleep())return false;
        if(flying||held||dribbling||benchHeld||inactiveHold||longPass||pendingShot||arrival||departure||huddle||seatState||alley||alleyTarget||retreat||drive||openingKick||kickFollow||fall||shove||reaction||photoPose||attentionPoint||aim||defending||swipe||recovery||transferLock||contact.stagger||contact.waiting||contact.recovering||contact.blocker||athlete.busy||athlete.moving||athlete.jumping||athlete.supported||athlete.supportMoving||athlete.gathering||athlete.receiving||athlete.callingPass||athlete.passFake||moveLeft||movement.lengthSq()||jumpIntent.lengthSq()||botGoal||guardPoint||headingLock)return false;
        if(restTarget){
            if(ambient||energy<=10&&!forcedRest)return false;
        }else{
            if(energy<=10||!ambient||!ambientEligible()||!['idle','left','right','bend','side','torso-back','fatigue-stretch'].includes(ambient.kind)||ambient.time+seconds>=ambient.duration)return false;
        }
        if(!quietTrainingArea(feet,contactPeers(),player))return false;
        if(restTarget){
            energy=recoverEnergy(energy,seconds,forcedRest||energy<FORCED_REST_TARGET);
            if(energy>=restTarget){restTarget=0;forcedRest=false;}
            athlete.exhausted(!!restTarget);
        }else{
            energy=recoverAtRate(energy,seconds,.37);
            athlete.exhausted(false);
            tickAmbient(seconds);
        }
        warmupPosture(seconds);
        athlete.pressure(false,false,seconds);athlete.tick(seconds);
        idleTime+=seconds;runningTime=Math.max(0,runningTime-seconds*2);
        athlete.noteSleep();
        return true;
    }
    function update(dt,viewport,physicsOnly=false,phase="all"){
        if(!cfg||disposed)return false;
        if(!visibleBall)return false;
        if(phase==='actor'){practiceSleeping=sleepStep(Math.min(.1,dt/1000));if(practiceSleeping)return;}
        if(phase==='all'||phase==='actor')for(const box of boxes)if(box.source){
            const o=box.source;
            if(o.userData.flexBoard){
                const tilt=o.parent.parent.rotation.z;
                if((box.tilt??0)===tilt)continue;
                box.tilt=tilt;
            }
            o.updateWorldMatrix(true,false);
            box.center.setFromMatrixPosition(o.matrixWorld);
            box.inverse.copy(o.matrixWorld).invert();box.rotation.setFromMatrix4(o.matrixWorld);
            box.worldBounds.copy(box.bounds).applyMatrix4(o.matrixWorld).expandByScalar(R);
        }
        if(!physicsOnly&&aim?.traceDirty){aim.traceDirty=false;trace(aim.dx,aim.dy);}
        if(phase!=='render'&&phase!=='ball')remoteSweep=null;
        if(phase==='all'&&!controllable){
            const sample=playback.advance(dt);
            playbackActive=!!sample?.active;
            if(sample){
                const {a,b,t}=sample;
                remoteAthlete=athlete.replay(a,b,t);
                energy=THREE.MathUtils.lerp(a.energy??100,b.energy??a.energy??100,t);
                restTarget=a.energyResting?100:0;forcedRest=!!a.energyForced;
                athlete.exhausted(!!restTarget&&!a.held&&!a.dribbling);
                remoteRest=a.rest? a.rest.map((n,i)=>THREE.MathUtils.lerp(n,b.rest?.[i]??n,t)):null;
                if(defenseFrame!==a.sequence){defenseFrame=a.sequence;defenseAge=0;}
                else defenseAge+=dt/1000;
                swipe=Math.max(0,Number(a.defense?.[1]||0)-defenseAge);
                remotePush=a.motion?.slice(8,10).map(Number)??[0,0];
                dribbleTime=THREE.MathUtils.lerp(a.dribbleClock??0,b.dribbleClock??0,t);
                // Interpolate every recorded point, not just network snapshots.
                pos.fromArray(a.position).lerp(local.fromArray(b.position),t);
                spin=THREE.MathUtils.lerp(a.spin,b.spin,t);
                // Recreate the same bounce cycle between samples, including floor contact.
                if(!a.motion?.[4]&&!b.motion?.[4]&&a.dribbling&&b.dribbling&&a.resetSerial===b.resetSerial&&Number.isFinite(a.dribbleClock)&&Number.isFinite(b.dribbleClock)&&b.dribbleClock>=a.dribbleClock){
                    const phase=(THREE.MathUtils.lerp(a.dribbleClock,b.dribbleClock,t)/.48+.5)%1;
                    const amplitude=.93-.14*(a.motion?.[0]??0)-.16*(a.motion?.[1]??0);
                    pos.y=R+amplitude*(athlete.height/1.85)*4*phase*(1-phase);
                }
                flying=a.flying;dribbling=a.dribbling;held=a.held;
                vel.fromArray(a.velocity);
                // Only genuine advancing flight samples can cause an impact.
                // Never sweep over a reset, initial placement or a replay gap.
                const clock=THREE.MathUtils.lerp(a.time,b.time,t);
                const old=remoteTrack;
                if(!old||old.serial!==a.resetSerial||!a.flying)remoteHit=false;
                const seconds=old?(clock-old.clock)/1000:0;
                if(old&&old.serial===a.resetSerial&&old.flying&&seconds>0&&seconds<=.16&&!remoteHit){
                    const delta=pos.clone().sub(old.position);
                    if(delta.lengthSq()>1e-8&&delta.length()<=25*seconds+.05){
                        remoteSweep={from:old.position,to:pos.clone(),velocity:delta.multiplyScalar(1/seconds)};
                    }
                }
                remoteTrack={position:pos.clone(),clock,serial:a.resetSerial,flying:a.flying};
                if(a.score!==points){
                    if(a.score>points&&a.ring!=null)onScore(a.ring,vel.clone(),a.score-points);
                    points=a.score;displayScore();
                }
            }else if(remote){
                clearRemoteContact();
                const alpha=1-Math.exp(-Math.max(0,dt)/65);
                pos.lerp(remote.position,alpha);
                spin=remote.spin;
            }
        }
        if((phase==='all'||phase==='actor')&&controllable&&!actorEnabled)transferLock=Math.max(0,transferLock-dt/1000);
        if((phase==='all'||phase==='ball')&&controllable&&flying){
            accumulator+=Math.min(.15,dt/1000);
            while(accumulator>=STEP&&flying){accumulator-=STEP;step();}
        }
        if(phase==='ball')return;
        if(phase!=='render'){
        if(controllable&&actorEnabled&&departure){tickDeparture(Math.min(.1,dt/1000));}
        else if(controllable&&actorEnabled&&(fall||shove)){
            athlete.walk(new THREE.Vector3(),0,Math.min(.1,dt/1000));athlete.tick(Math.min(.1,dt/1000));tickPhysical(Math.min(.1,dt/1000));
        }else if(controllable&&actorEnabled&&longPass){
            stopAmbient();const seconds=Math.min(.1,dt/1000);energy=Math.max(0,energy-seconds*(20/60));
            athlete.walk(new THREE.Vector3(),0,seconds);athlete.tick(seconds);tickLongPass(seconds);
        }
        else if(controllable&&actorEnabled&&huddle&&!seatState&&!arrival){tickHuddle(Math.min(.1,dt/1000));}
        else if(controllable&&actorEnabled&&inactiveHold){stopAmbient();tickInactive(Math.min(.1,dt/1000));}
        else if(controllable&&actorEnabled&&arrival){tickArrival(Math.min(.1,dt/1000));}
        else if(controllable&&actorEnabled&&seatState){
            stopAmbient();
            const seconds=Math.min(.1,dt/1000),state=seatState;
            energy=recoverEnergy(energy,seconds,forcedRest);
            if(energy>=restTarget){restTarget=0;forcedRest=false;}
            athlete.exhausted(false);
            athlete.walk(new THREE.Vector3(),0,seconds);athlete.tick(seconds);
            state.progress=THREE.MathUtils.clamp(state.progress+(state.stand?-1:1)*seconds/.58,0,1);
            const t=state.progress*state.progress*(3-2*state.progress);
            feet.copy(state.approach).lerp(state.seat.point,t);
            if(state.stand&&!state.progress){seatState=null;(state.done??state.onExit)?.();}
        }else if(controllable&&actorEnabled){
            const seconds=Math.min(.1,dt/1000);
            const picking=athlete.picking;
            const engaged=moveLeft>.02||movement.lengthSq()>.02||athlete.jumping||athlete.busy||defending||dribbling||swipe>0||!!drive;
            if(energy<=10){forcedRest=true;restTarget=Math.max(FORCED_REST_TARGET,restTarget);}
            if(restTarget&&!athlete.jumping&&!athlete.busy){
                moveLeft=0;movement.setScalar(0);jumpIntent.setScalar(0);botGoal=guardPoint=null;defending=false;athlete.signalPass(false);athlete.gather(-1);cancelAim();
                if(held||dribbling){
                    held=dribbling=false;passing=true;flying=true;elapsed=accumulator=0;vel.set(0,0,0);
                    bankPlan=null;lastScore=-1;finishAttempt(false);
                }
                energy=recoverEnergy(energy,seconds,forcedRest||energy<FORCED_REST_TARGET&&isBot());
                if(energy>=restTarget){restTarget=0;forcedRest=false;}
            }else if(engaged)energy=Math.max(0,energy-seconds*(20/60));
            else energy=recoverAtRate(energy,seconds,held?.20:.37);
            athlete.exhausted(!!restTarget&&!held&&!athlete.busy&&!athlete.jumping);
            transferLock=Math.max(0,transferLock-seconds);
            swipe=Math.max(0,swipe-seconds);recovery=Math.max(0,recovery-seconds);
            const beforeContact=feet.clone();
            contact.tick(seconds,cfg,held||dribbling,defending||swipe>0);
            const recoil=feet.clone().sub(beforeContact),length=recoil.length();
            if(length){recoil.divideScalar(length);feet.copy(beforeContact).addScaledVector(recoil,staticTravel(recoil,length));}
            if((held||dribbling)&&!aim&&!athlete.busy){
                for(const other of peers()){
                    if(other.local||!other.visible||!other.stealing||other.feet.distanceTo(feet)>1.4)continue;
                    const away=feet.clone().sub(other.feet).normalize();
                    if(away.dot(new THREE.Vector3(Math.sin(other.heading),0,Math.cos(other.heading)))>.15){
                        player.knock(away.multiplyScalar(2.6));break;
                    }
                }
            }
            kickFollow=Math.max(0,kickFollow-seconds);
            if(openingKick){
                const k=openingKick;k.time+=seconds;
                movement.setScalar(0);moveLeft=0;
                if(k.time>=.55){
                    openingKick=null;kickFollow=.25;athlete.face(k.dir);
                    pos.copy(feet).addScaledVector(k.dir,.5).setY(R);
                    passing=footPass=true;lastShot=null;pendingShot=drive=null;
                    receiveImpact(k.dir.clone().multiplyScalar(THREE.MathUtils.clamp(k.distance*1.65+1.3,3,11)).setY(.16),new THREE.Vector3());
                }
            }
            if(retreat){
                const state=retreat;
                if(!player.carrying||!canShoot()){retreat=null;}
                else if(state.phase==='step'){
                    const old=state.elapsed;state.elapsed=Math.min(.32,old+seconds);
                    const f=t=>THREE.MathUtils.smoothstep(t,0,.32);
                    const length=(f(state.elapsed)-f(old))*(state.length??1.12);
                    const dest=constrain(feet.clone().addScaledVector(state.back,length));
                    const travel=bodyTravel(state.back,feet.distanceTo(dest));
                    athlete.walk(state.back,travel,seconds);athlete.face(state.ring.center.clone().sub(feet));
                    if(state.elapsed>=.32){
                        state.phase='jump';athlete.jump(false,0);momentum.setScalar(0);
                    }
                }else if(athlete.lift>=.43||!athlete.jumping){
                    retreat=null;
                    const dir=state.ring.center.clone().sub(feet).setY(0).normalize();
                    shoot(dir,0,state.quality,.50,true);lastFinish='step-back';
                }
            }
            if(alley&&!alley.started){
                alley.delay-=seconds;
                const to=alley.ring.center.clone().sub(feet).setY(0),distance=to.length();
                if(alley.delay<=0){
                    if(distance<.55||distance>2.65||player.carrying||!canShoot()){alley=null;}
                    else{
                        const dir=to.normalize();
                        drive={kind:2,dir,travel:distance-dunkForward,ring:alley.ring,from:feet.clone()};
                        alley.started=true;lastFinish=null;moveLeft=0;movement.setScalar(0);
                        athlete.face(dir);athlete.signalPass(false);athlete.startShot(2,false,drive.ring.center.y,0,"alley");lastDunk={hand:0,style:"alley"};
                    }
                }else{
                    const dir=to.normalize();
                    moveWithIntent(dir,dir,seconds,alley.speed);
                }
            }
            if(drive){
                const advance=athlete.advance(seconds)*drive.travel;
                const allowed=bodyTravel(drive.dir,advance);
                if(drive.runSpeed&&advance>.001&&allowed<advance*.75&&athlete.lift<.05){
                    pendingShot=drive=null;athlete.drop();held=true;dribbling=false;
                }else if(drive)constrain(feet.addScaledVector(drive.dir,allowed));
            }else if(layupTravel>0){
                const distance=athlete.layupDescent(seconds)*layupTravel;
                if(distance>0)constrain(feet.addScaledVector(layupDirection,bodyTravel(layupDirection,distance)));
                else layupTravel=0;
            }
            const beforeLift=athlete.lift;
            if(athlete.jumping){
                const travel=bodyTravel(momentum,Math.min(moveSpeed*seconds*athlete.jumpMotion,netLanding?feet.distanceTo(netLanding):Infinity));
                constrain(feet.addScaledVector(momentum,travel));
            }
            if(athlete.callingPass){
                const all=peers();
                const source=all.find(p=>p.carrying&&!p.spareBall)
                    ??all.find(p=>p.airborne&&!p.spareBall)
                    ??all.find(p=>!p.parked&&!p.spareBall);
                if(source)athlete.facePassHand(source.ball);
            }
            athlete.tick(seconds);
            tickReturnTransfer(seconds);
            if(!athlete.jumping)netLanding=null;
            const landingBench=benchUnder();
            if(landingBench&&athlete.descending&&beforeLift>landingBench.max.y+.001&&athlete.lift<=landingBench.max.y+.002){
                netLanding=null;athlete.landOn(landingBench.max.y);momentum.setScalar(0);movement.setScalar(0);moveLeft=0;stoppedByContact=false;
            }
            if(pendingShot&&!athlete.preparing)launch();
            if(alley?.started&&!athlete.preparing){if(!pendingShot&&!held)drive=null;alley=null;}

            if(picking&&!athlete.picking){
                passing=dribbling=false;held=true;dribbleTime=0;
                target.setAttribute('aria-label','Мяч в руках. Потяните игрока для броска, коснитесь для ведения');
            }
            if(isBot()&&!alley&&!retreat&&!openingKick){if(flying)athlete.resumeRun();steerBot(seconds);}
            const canWalk=!restTarget&&!athlete.jumping&&(!aim||dribbling&&moveLeft>0)&&!athlete.busy&&!contact.stagger&&!contact.waiting;
            let travel=canWalk?Math.min(moveLeft,moveSpeed*seconds):0;
            if(travel>0){
                moveDirection.subVectors(destination,feet).normalize();
                moveLeft=destination.distanceTo(feet);
                travel=Math.min(travel,moveLeft);
                const point=pickupTarget();
                if(point&&pickupReach(point)<.60)travel=athlete.stopAtBall(point,moveDirection,travel);
                const allowed=bodyTravel(moveDirection,travel,true);
                if(allowed<travel&&!contact.waiting){
                    moveLeft=0;movement.setScalar(0);
                    if(headingLock)stoppedByContact=true;
                }
                travel=allowed;
                moveLeft=Math.max(0,moveLeft-travel);
                spin+=dribbling?travel/(2*Math.PI*R):0;
            }
            runShove.advance(seconds,moveDirection.x*travel,moveDirection.z*travel,{eligible:!isBot()&&!restTarget&&!athlete.jumping&&!athlete.busy&&!aim&&!held&&!dribbling&&!fall&&!shove,blocked:stoppedByContact||!!contact.waiting});
            if(travel||ambient?.kind!=='walk')athlete.walk(moveDirection,travel,seconds);
            constrain(feet);
            const finish=finishRun.tick({feet,dribbling,held,jumping:athlete.jumping,busy:athlete.busy,blocked:stoppedByContact||!!contact.waiting},seconds);
            if(finish.phase==='gather'&&canShoot()){
                const dir=finish.rim.center.clone().sub(feet).setY(0).normalize();
                const kind=finish.preferDunk&&player.dunkTier(finish.rim.center.y)>0?2:1;
                closeShot({kind,dir,ring:finish.rim,from:feet.clone(),travel:Math.max(0,finish.range-(kind===2?.75:1.24)),runSpeed:finish.speed});
            }
            if(athlete.supported&&!benchUnder()&&!athlete.jumping)athlete.leaveSupport();
            runningTime=THREE.MathUtils.clamp(runningTime+(travel&&moveSpeed>3?seconds:-seconds*2),0,15);
            if(!defending&&!isBot()&&(travel>0||moveLeft>0))checkExit();
            if(headingLock&&!athlete.busy)athlete.orient(headingLock);
            if(guardPoint&&!athlete.busy&&!turnAway)athlete.face(guardPoint.clone().sub(feet),seconds);
            idleTime=travel||athlete.feint||aim?0:idleTime+seconds;
            tickAmbient(seconds,!!((engaged&&ambient?.kind!=='jump')||travel||picking||athlete.picking||held||dribbling||jumpIntent.lengthSq()||athlete.supportMoving||athlete.receiving||athlete.gathering||athlete.passFake||player.callingPass||benchHeld));
            warmupPosture(seconds);
            if(!benchHeld&&dualBalls()&&player.ballAvailable&&!athlete.busy&&!athlete.jumping&&!aim&&(!independentFree()||!isBot())){
                const free=peers().filter(p=>p!==player&&p.loose&&p.ball.y<=R+.01&&canPickGround(p.ball))
                    .sort((a,b)=>a.ball.distanceToSquared(feet)-b.ball.distanceToSquared(feet))[0];
                if(free&&(flying||free.ball.distanceToSquared(feet)<pos.distanceToSquared(feet)))free.exchangeFreeBall(player);
            }
            if(independentFree()&&parked&&actorEnabled&&!restTarget&&!athlete.busy&&!athlete.jumping&&!aim&&!inactiveHold&&!arrival&&!departure&&!seatState){
                const free=peers().filter(p=>p!==player&&p.loose&&p.ball.y<=R+.01&&independentPickup(p,player,practiceTarget)&&canPickGround(p.ball))
                    .sort((a,b)=>a.ball.distanceToSquared(feet)-b.ball.distanceToSquared(feet))[0];
                if(free&&free.handoffBall(player,false)&&athlete.collect(pos,pickupReach(pos))){moveLeft=0;hideHint();}
            }
            if(sharedBall()&&(ballId===1||practiceSpare())&&!restTarget&&!benchHeld&&!held&&!dribbling&&!athlete.busy&&!athlete.jumping&&!aim&&!spareBall){
                const free=peers().find(p=>p.spareBall&&p.loose&&canPickGround(p.ball));
                if(free&&(parked||!flying&&free.ball.distanceToSquared(feet)<pos.distanceToSquared(feet))){
                    if(free.exchangeSpare(player)&&canPickGround(pos)&&athlete.collect(pos,pickupReach(pos))){moveLeft=0;hideHint();}
                }
            }
            if(actorEnabled&&!restTarget&&!benchHeld&&(spareBall?(ballId===1||practiceSpare()):canClaim(ballId))&&!parked&&!athlete.jumping&&!athlete.busy&&!flying&&!held&&!dribbling&&!aim&&!transferLock&&pos.y<=R+.01&&(!independentFree()||!isBot()||independentPickup(player,player,practiceTarget))&&canPickGround(pos)&&athlete.collect(pos,pickupReach(pos))){
                moveLeft=0;hideHint();
            }
            if(dribbling&&!aim)dribbleTime+=seconds*athlete.tempo;
            if(held||dribbling||athlete.picking){
                if(openingKick){const k=openingKick;pos.copy(k.from).lerp(feet.clone().addScaledVector(k.dir,.5).setY(R),THREE.MathUtils.smoothstep(k.time,0,.33));}
                else athlete.carry(pos,dribbling,dribbleTime);
                vel.set(0,0,0);
                for(const box of boxes)collideBox(box);
            }
        }
        }
        if(physicsOnly)return;
        if(photoPose){photoPose.time-=dt/1000;if(photoPose.time<=0||player.carrying||player.locked||player.jumping||moveLeft>.15)photoPose=null;}
        athlete.render(dt/1000,controllable&&isSelected(),dribbling,held||!!inactiveHold,dribbleTime,actorEnabled&&(controllable||remoteAthlete)&&!outsideOverview(),
            controllable&&leafletPose?{leafletPoint:leafletPose.point,leafletWeight:leafletPose.weight,leafletLift:leafletPose.lift,pickupBend:leafletPose.bend}:!controllable&&(remoteRest||remoteReplayPose)?{...(remoteRest?Object.fromEntries(['sit','hip','wallLean','phone','headYaw','phoneYaw','phonePitch','rest','scroll','talk','headDown'].map((key,i)=>[key,remoteRest[i]])):{}),...remoteReplayPose}:seatState?{sit:seatState.progress,hip:(seatState.seat.top+.10)/(athlete.height/1.85)}:openingKick||kickFollow?{standing:1,kick:openingKick?THREE.MathUtils.smoothstep(openingKick.time,.30,.55):kickFollow/.25,kickPoint:new THREE.Vector3(0,R,.5),ballProp:openingKick&&openingKick.time<.33?pos.clone().sub(feet).applyAxisAngle(new THREE.Vector3(0,1,0),-athlete.heading):null,ballKind:'ground-pickup',pickupBend:openingKick&&openingKick.time<.33?.32*Math.sin(Math.PI*openingKick.time/.33):0}:photoPose?{standing:1,expression:'smile',photoGesture:photoPose.gesture,photoGestureWeight:Math.min(1,photoPose.time*4),headYaw:photoPose.yaw}:(physicalPose()??huddlePose()??ambientPose()));
        loadingAvatar.hidden=!actorEnabled||!athlete.loading||!visibleBall||!controllable||isBot();
        if(!loadingAvatar.hidden){
            const url=portrait();
            if(url!==portraitUrl){portraitUrl=url;loadingImage.hidden=true;if(url)loadingImage.src=url;else loadingImage.removeAttribute('src');}
        }
        const frame=reduce?0:Math.floor(spin*16)%16;
        if(!parked)sprite.material.map.offset.set((frame%4)/4,(3-Math.floor(frame/4))/4);
        sprite.position.copy(pos);sprite.position.y=Math.max(R+.008,sprite.position.y);
        sprite.material.rotation=benchHeld&&fingerSpin?Math.PI/2:0;
        sprite.visible=!parked;
        shadow.position.set(pos.x,.009,pos.z);shadow.scale.setScalar(Math.max(.5,1-pos.y*.06));
        shadow.material.opacity=.23/(1+pos.y*.25);
        // Spectators see the pose but cannot control it.
        if(!controllable)return playbackActive||!!remote&&pos.distanceToSquared(remote.position)>.000001;
        const width=viewport?.width??stage.clientWidth,height=viewport?.height??stage.clientHeight;
        // A stable touch target spans the torso and feet even when the ball is elsewhere.
        projected.copy(feet).setY(.92+athlete.lift).project(camera);
        const x=(projected.x+1)*width/2,y=(1-projected.y)*height/2;
        const scale=height*(camera.zoom||1)/(camera.top-camera.bottom);
        const hit=Math.max(40,.65*scale+16),targetHeight=Math.max(44,1.85*scale+12);
        target.style.width=hit+'px';target.style.height=targetHeight+'px';
        target.style.left=x+'px';target.style.top=y+'px';target.style.borderRadius='999px';
        const selected=isSelected();
        const energyLabel='⚡ '+Math.round(energy)+'%';if(energyText.textContent!==energyLabel)energyText.textContent=energyLabel;
        hud.style.borderColor=selected?accent:'transparent';
        hud.style.background=selected?accent+'33':'transparent';
        score.setAttribute('aria-pressed',String(selected));
        vector.style.left=x+'px';vector.style.top=y+'px';
        target.style.pointerEvents=athlete.busy?'none':'auto';target.tabIndex=athlete.busy||!actorEnabled?-1:0;
        target.hidden=!!departure||outsideOverview()||isRemoteControlled()||!!seatState||!actorEnabled||!aim&&(Math.abs(projected.x)>1||Math.abs(projected.y)>1);
        if(closeView()||isBot()){
            hint.hidden=true;
            if(closeView())target.hidden=true;
            target.tabIndex=target.hidden?-1:0;
            if(isBot()){target.style.pointerEvents='none';target.setAttribute('aria-label','Действия бота');}
        }
        projected.copy(pos).project(camera);
        const bx=(projected.x+1)*width/2,by=(1-projected.y)*height/2;
        const ballOnScreen=Math.abs(projected.x)<=1&&Math.abs(projected.y)<=1;
        const loose=!benchHeld&&!parked&&!dribbling&&!held&&!athlete.picking&&!flying;
        const showHint=!closeView()&&hintReady&&loose&&ballOnScreen;
        if(hint.hidden===showHint){hint.hidden=!showHint;if(showHint)hintMotion?.play();else hintMotion?.pause();}
        hint.style.left=bx+'px';hint.style.top=(by-Math.max(4,R*scale)-3)+'px';
        ballTarget.hidden=closeView()||!ballOnScreen||!loose||!dualBalls()&&!teamBallMode();
        ballTarget.style.left=bx+'px';ballTarget.style.top=by+'px';
        return !!longPass||!!inactiveHold||!!arrival||!!ambient||actorEnabled&&ambientAllowed(player)||!!seatState&&(seatState.stand||seatState.progress<1)||flying||actorEnabled&&(ambientAllowed(player)||!!ambient||energy<100||dribbling&&!aim||moveLeft>0||athlete.busy||athlete.moving||athlete.supportMoving||contact.stagger||transferLock>0||swipe>0||recovery>0);
    }
    function setMode(control,visible){
        if(!control||!visible)returnTransfer=null;
        if(!visible||!control){headingLock=null;finishRun.reset();}
        clearRemoteContact();
        if(controllable&&!control){attempt=null;cancelAim();moveLeft=0;}
        if(control&&!controllable){pendingShot=null;remote=null;remoteSeq=-1;playback.clear();playbackActive=false;}
        controllable=control;visibleBall=visible;group.visible=visible;hud.hidden=!visible;
        if(!visible||!control)loadingAvatar.hidden=true;
        // Inline display was set on the original HUD; hidden must override it.
        hud.style.display=visible&&control&&ballId!==7&&!isRemoteControlled()?'flex':'none';
        score.disabled=!control;reset.disabled=!control||isBot()||parked;
        reset.hidden=!!isBot();
        if(!visible||!control){ballTarget.hidden=true;target.hidden=true;hint.hidden=true;hintMotion?.pause();hud.style.borderColor='transparent';hud.style.background='transparent';score.setAttribute('aria-pressed','false');}
        request();
    }
    function applyRemoteBatch(frames){
        const fresh=frames.filter(frame=>frame.sequence>remoteSeq);
        if(!fresh.length)return;
        if(!fresh.every(frame=>Number.isFinite(frame.time))){applyRemote(fresh.at(-1));return;}
        if(remoteSeq<0){const first=fresh[0];pos.fromArray(first.position);spin=first.spin;points=first.score;displayScore();}
        remote=null;remoteSeq=fresh.at(-1).sequence;
        playback.push(fresh);request();
    }
    function applyRemote(state,immediate=false){
        if(!immediate&&Number.isFinite(state.time)){applyRemoteBatch([state]);return;}
        if(!immediate&&state.sequence<=remoteSeq)return;
        if(immediate||!Number.isFinite(state.time)){playback.clear();playbackActive=false;clearRemoteContact();}
        if(immediate||remoteSeq<0)pos.fromArray(state.position);
        if(!immediate&&state.score>points&&state.ring!=null)onScore(state.ring,new THREE.Vector3(...state.velocity),state.score-points);
        remoteAthlete=athlete.replay(state);energy=state.energy??100;restTarget=state.energyResting?100:0;forcedRest=!!state.energyForced;
        athlete.exhausted(!!restTarget&&!state.held&&!state.dribbling);remoteRest=state.rest??null;swipe=Number(state.defense?.[1]||0);remotePush=state.motion?.slice(8,10).map(Number)??[0,0];dribbleTime=state.dribbleClock??0;remoteSeq=state.sequence;remote={position:new THREE.Vector3(...state.position),spin:state.spin};
        points=state.score;flying=state.flying;dribbling=state.dribbling;held=state.held;
        vel.fromArray(state.velocity);spin=state.spin;displayScore();request();
    }
    function applyReplay(a,b,t,animate=false,hidePhone=false){
        remote=null;remoteReplayPose=null;remoteRest=null;
        if(!a)return;
        const f=a.frame,g=b?.frame??f;
        if(f.resetSerial!==g.resetSerial)t=0;
        remoteAthlete=athlete.replay(f,g,t);
        energy=THREE.MathUtils.lerp(f.energy??100,g.energy??100,t);
        restTarget=f.energyResting?100:0;forcedRest=!!f.energyForced;
        athlete.exhausted(!!restTarget&&!f.held&&!f.dribbling);
        remoteRest=a.rest?a.rest.map((n,i)=>THREE.MathUtils.lerp(n,b?.rest?.[i]??n,t)):null;
        if(a.pose){
            remoteReplayPose={...a.pose};
            for(const key of ['fallX','fallZ','fallHeight','fallRecover','fallPhase','fallSide','shove','photoGestureWeight','phoneCall','phoneAside'])remoteReplayPose[key]=THREE.MathUtils.lerp(a.pose[key]??0,key==='fallPhase'&&a.pose.fallFront&&!b?.pose?.fallFront?2:b?.pose?.[key]??0,t);
            if(a.pose.photoTarget)remoteReplayPose.photoTarget=new THREE.Vector3(...a.pose.photoTarget).lerp(new THREE.Vector3(...(b?.pose?.photoTarget??a.pose.photoTarget)),t);
        }
        if(hidePhone)remoteReplayPose={...remoteReplayPose,hidePhone:true};
        pos.fromArray(f.position).lerp(new THREE.Vector3(...g.position),t);
        vel.fromArray(f.velocity);spin=THREE.MathUtils.lerp(f.spin,g.spin,t);
        dribbleTime=THREE.MathUtils.lerp(f.dribbleClock??0,g.dribbleClock??0,t);
        flying=f.flying;dribbling=f.dribbling;held=f.held;
        if(animate&&f.score>points&&f.ring!=null)onScore(f.ring,vel.clone(),f.score-points);
        points=f.score;displayScore();
    }
    function resetLocal(clearScore=false){finishRun.reset();remoteReplayPose=null;
        returnTransfer=null;
        attempt=null;
        remote=null;remoteSeq=-1;playback.clear();playbackActive=false;clearRemoteContact();if(clearScore){points=0;energy=100;restTarget=0;forcedRest=false;displayScore();}
        retrieve();
    }
    function collisionBody(){
        if(benchHeld||parked||!visibleBall||!controllable||held||athlete.picking||aim&&dribbling)return null;
        let velocity=vel;
        if(dribbling){
            velocity=new THREE.Vector3();
            if(moveLeft>0)velocity.copy(moveDirection).setY(0).normalize().multiplyScalar(moveSpeed);
            const phase=(dribbleTime/.48+.5)%1;
            velocity.y=athlete.bounceHeight*4*(1-2*phase)*athlete.tempo/.48;
        }
        return {position:pos,velocity,moving:flying||dribbling};
    }
    function stationaryBody(){
        if(!controllable||!visibleBall||flying||held||dribbling&&(aim||moveLeft>1e-5))return null;
        const body=collisionBody();
        return body?{position:body.position.clone(),velocity:body.velocity.clone()}:null;
    }
    function consumeRemoteImpact(){remoteHit=true;remoteSweep=null;}
    function receiveImpact(impulse,incoming){
        if(!controllable||!visibleBall)return;
        bankPlan=null;dribbling=false;held=false;moveLeft=0;
        if(!flying){target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');shotOrigin.copy(pos);elapsed=0;accumulator=0;lastScore=-1;flying=true;hideHint();}
        vel.copy(incoming).add(impulse);request();
    }
    function snapshot(){return {ballId,warmup:athlete.warmupTime,energy:Math.round(energy*100)/100,energyResting:!!restTarget,energyForced:forcedRest,lift:Number(athlete.lift.toFixed(3)),quickRelease:athlete.quickRelease,gesture:athlete.gesture(),defense:[athlete.blocking,swipe].map(n=>Math.round(n*1000)/1000),motion:[...athlete.motion(),...contact.impulse,...athlete.finishFrame()],athlete:athlete.snapshot(),position:pos.toArray(),velocity:vel.toArray(),flying,dribbling,held,spin,score:points,ring:lastScore<0?null:lastScore,resetSerial,dribbleClock:dribbleTime};}
    function dispose(){
        if(disposed)return;disposed=true;cancelAim();scene.remove(group);athlete.dispose();
        clearTimeout(hintTimer);hintMotion?.cancel();hint.remove();target.remove();vector.remove();hud.remove();loadingAvatar.remove();ballTarget.remove();texture.dispose();sprite.material.dispose();
        shadow.geometry.dispose();shadow.material.dispose();guide.geometry.dispose();guide.material.dispose();aimRim.geometry.dispose();aimRim.material.dispose();
    }
    const player={
        id:ballId,feet,ball:pos,begin,
        visitFace:dir=>athlete.face(dir),
        visitDoor(id){
            const entry=id?passages.find(p=>Number(p.opening.targetCourtId)===id):passages.find(p=>p.opening.type==='exit')??passages.find(p=>p.group===door);
            if(!entry)return null;
            const {left,right}=entry.opening;
            return entry.group.localToWorld(new THREE.Vector3((left+right)/2,0,0)).setY(0);
        },
        visitOpening:id=>passages.find(p=>Number(p.opening.targetCourtId)===id)?.opening,
        hitDistance(e){
            if(!actorEnabled||!controllable||isRemoteControlled()||target.hidden||athlete.busy&&!isBot())return Infinity;
            return actorHitDistance(e.clientX,e.clientY,target.getBoundingClientRect?.());
        },
        get lift(){return athlete.lift;},
        get jumping(){return athlete.jumping;},
        get energy(){return energy;},get energyResting(){return !!restTarget;},get arriving(){return !!arrival;},get entering(){return !!arrival?.human;},get interiorBounds(){const room=inRoom(feet);if(!room)return null;const e=room.opening,m=(e.left+e.right)/2,a=room.group.localToWorld(new THREE.Vector3(m-e.roomWidth/2,0,0)),b=room.group.localToWorld(new THREE.Vector3(m+e.roomWidth/2,0,e.outward*e.roomDepth));return {minX:Math.min(a.x,b.x),maxX:Math.max(a.x,b.x),minZ:Math.min(a.z,b.z),maxZ:Math.max(a.z,b.z)};},get leaving(){return !!departure;},get departureStarted(){return !!departure?.started;},get overviewHidden(){return outsideOverview();},beginArrival,beginWarmup,beginDeparture,
        clearNet,
        get baskets(){return rings.filter(r=>!r.scoring.sideHoop);},get trainingBaskets(){return activeRings();},
        get courtBounds(){return cfg?{L:cfg.L,W:cfg.W}:null;},
        inboundSpot(rim){
            if(!cfg||!rim)return null;
            const sign=Math.sign(rim.x)||1,x=sign*(cfg.L/2+.18);
            const choices=[-2.5,2.5,-1.7,1.7,-3.5,3.5].map(z=>new THREE.Vector3(x,0,THREE.MathUtils.clamp(z,-cfg.W/2+.7,cfg.W/2-.7)))
                .map(p=>constrain(p)).filter(p=>sign*p.x>cfg.L/2+.004&&legalStance(p));
            return choices.sort((a,b)=>a.distanceToSquared(feet)-b.distanceToSquared(feet))[0]??null;
        },
        get behindBaseline(){return !!cfg&&Math.abs(feet.x)>cfg.L/2+.004;},
        get longPassPending(){return !!longPass;},
        receiveInactive(source,point,velocity){
            if(!isBot()||restTarget||inactiveHold||seatState||!parked||arrival&&arrival.phase!=='warmup'||athlete.busy)return false;
            const delta=point.clone().sub(feet);
            if(Math.hypot(delta.x,delta.z)>.92||delta.y<.45||delta.y>athlete.height*.97)return false;
            if(velocity.dot(delta.clone().setY(0))>.2)return false;
            stopAmbient();athlete.warmup(0);athlete.face(delta.setY(0).normalize());athlete.receiveCatch(point);
            inactiveHold={source,time:0};request();return true;
        },
        get independentReserve(){return independentReserve;},setIndependentReserve(value){independentReserve=!!value;},
        get visitingDesk(){return !!ambient?.visit;},get practiceSleeping(){return practiceSleeping;},get attending(){return !!attentionPoint;},
        approachingBall(point){
            if(this.carrying||this.arriving||!this.movingIntent)return false;
            const delta=point.clone().sub(feet).setY(0),distance=delta.length();
            if(distance>12||distance<.01)return false;
            // Direct drag/tap destination, or movement towards the ball.
            return moveLeft>.025&&destination.distanceTo(point.clone().setY(0))<1.25||
                delta.normalize().dot(moveDirection)>.87&&moveLeft>.025;
        },
        practicePass(dir,strength,distance,reply){replyPass=!!reply;const ok=pass(dir,strength,distance);if(!ok)replyPass=false;return ok;},
        practiceRetrieve(source){
            if(!source||this.carrying||this.locked)return false;
            practiceTarget=source;this.interruptWarmup();
            this.guard(approachForBall(source.ball)??source.ball,source.ball,3.35);return true;
        },
        clearPracticeTarget(stop=true){if(!practiceTarget)return;practiceTarget=null;if(stop){this.guard(null);this.stop();}},
        get warming(){return arrival?.phase==='warmup'||!!ambient;},
        get warmupKind(){return arrival?.phase==='warmup'?'warmup':ambient?['left','right','bend','side','jump','toe-hops','torso-back','fatigue-stretch','head-roll'].includes(ambient.kind)?'warmup':ambient.kind:null;},get warmupExercise(){return ambient?.kind??null;},chatWith,prepareHuddle,
        setHuddle(value){huddle=value;if(!value){player.stop();player.guard(null);}},
        finishActivity(){
            huddle=null;clearPhysicalAction();stopAmbient();releaseInactive();player.stop();player.guard(null);
            this.park(true);this.setSpare(false);athlete.drop();athlete.warmup(0);points=0;displayScore();
        },
        interruptWarmup(){stopAmbient();if(arrival?.phase==='warmup'){arrival=null;athlete.warmup(0);}request();},
        setEnergy(value){energy=THREE.MathUtils.clamp(Number(value)||0,0,100);restTarget=0;forcedRest=false;},
        restEnergy(target){if(!isBot()||this.carrying||athlete.busy||athlete.jumping)return false;
            target=THREE.MathUtils.clamp(target,FORCED_REST_TARGET,100);
            if(energy>=target){if(!forcedRest)restTarget=0;return false;}
            restTarget=forcedRest?Math.max(FORCED_REST_TARGET,target):target;request();return true;
        },
        get energyForced(){return forcedRest;},
        toggleRest(){
            if(!controllable||isBot()||arrival||seatState||athlete.busy||athlete.jumping||this.carrying)return false;
            if(restTarget){
                if(forcedRest&&energy<FORCED_REST_TARGET)return false;
                restTarget=0;forcedRest=false;athlete.exhausted(false);
            }else{
                if(energy>=99.99)return false;
                this.stop();athlete.signalPass(false);athlete.gather(-1);restTarget=100;
            }
            request();return true;
        },
        doorTarget:nearbyPortal,openDoor,
        get contextIdle(){return this.visible&&isBot()&&parked&&!arrival&&!departure&&!held&&!dribbling&&!athlete.busy&&!athlete.jumping&&!inactiveHold&&!fall&&!shove;},
        contextAttention,
        faceLeaflet(dir){athlete.orient(dir);},
        setLeafletPose(pose){leafletPose=pose;},
        leafletGrip:athlete.leafletGrip,
        placeActor(point,heading){feet.copy(point).setY(0);constrain(feet);athlete.orient(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading)));request();},
        leaveInterior(){const room=inRoom(feet);if(!room)return;const e=room.opening;feet.copy(room.group.localToWorld(new THREE.Vector3((e.left+e.right)/2,0,-e.outward*1.1)));constrain(feet);request();},
        spawnWarmup(index){
            if(!cfg)return;
            const angle=index*2.094+Math.random()*.35,spread=Math.min(3.2,cfg.L*.22,cfg.W*.28);
            feet.set(Math.cos(angle)*spread,0,Math.sin(angle)*spread);
            constrain(feet);athlete.face(new THREE.Vector3(-feet.x,0,-feet.z));this.park(true);beginWarmup();request();
        },
        spawnAtEntrance(){
            if(!cfg)return false;
            if(!door){feet.set(0,0,0);athlete.face(new THREE.Vector3(1,0,0));request();return true;}
            const e=door.userData.entrance,sign=e.outward,midpoint=(e.left+e.right)/2;
            const portal=passages.find(p=>p.group===door);
            if(!portal)return false;
            const entry=arrivalEntryPlan(e,portal.leaf?.userData.doorLeaf,athlete.physicalWidth);
            const start=door.localToWorld(new THREE.Vector3(entry.stageX,0,sign*entry.startDepth));
            const approach=door.localToWorld(new THREE.Vector3(entry.stageX,0,sign*entry.thresholdDepth));
            const inside=door.localToWorld(new THREE.Vector3(midpoint,0,-sign*.85));
            const goal=door.localToWorld(new THREE.Vector3(midpoint,0,-sign*Math.min(4.65,(door.name.startsWith('end_')?cfg.L:cfg.W)*.35)));
            player.stop();stopAmbient();feet.copy(start).setY(0);
            athlete.orient(inside.clone().sub(start).setY(0).normalize());
            arrival={human:true,phase:entry.firstPhase,wait:.45,reopen:0,inside,goal,portal,entry,approach};
            request();return true;
        },
        roomAim,
        roomLightTarget(ray){
            if(!controllable||isBot()||arrival||!closeView()||athlete.jumping)return null;
            const state=inRoom(feet)?.group.roomLighting;
            return aimRoomLight(state,feet,ray)?state:null;
        },
        toggleRoomLight(state){
            if(!controllable||isBot()||arrival||!closeView()||inRoom(feet)?.group.roomLighting!==state||!nearRoomLight(state,feet))return false;
            state.toggle();request();return true;
        },
        get underBasket(){return rings.some(({center})=>Math.hypot(center.x-feet.x,center.z-feet.z)<=2.0);},
        get catching(){return athlete.catching&&this.underBasket;},
        trackCatch:athlete.trackCatch,
        get flightAge(){return elapsed;},
        get ballVelocity(){return vel;},
        catchBall(point){
            this.park(false);finishAttempt(false);bankPlan=null;passFlight=null;flying=passing=dribbling=false;held=true;
            if(!isBot()){movement.setScalar(0);moveLeft=0;}vel.setScalar(0);idleTime=0;
            pos.copy(point);athlete.receiveCatch(point);hideHint();request();
        },
        gather(seconds){
            if(seconds>=0&&dribbling){
                const ring=basket(headingLock??moveDirection);
                const to=ring?.center.clone().sub(feet).setY(0);
                if(finishRun.state.runTime>=.22&&to&&to.length()<=6.1&&to.length()>=3&&to.normalize().dot(moveDirection)>=.72)return;
                held=true;dribbling=false;finishRun.reset();
            }
            const ring=seconds>=0?basket(headingLock??null):null;
            athlete.gather(seconds,!!ring,player.jumpCm);
        },
        mountNetSeat(target){
            if(!isBot()||this.jumping||this.carrying||feet.distanceTo(target)>1.05)return false;
            this.interruptWarmup();this.guard(null);this.stop();
            jumpIntent.copy(target).sub(feet).setY(0).normalize();
            const ok=this.jump();
            jumpIntent.setScalar(0);
            if(ok)netLanding=target.clone();
            return !!ok;
        },
        jump(){
            netLanding=null;
            if(restTarget||inboundFor(ballId)||!controllable||aim||athlete.busy||athlete.jumping||athlete.blocking||contact.stagger)return;
            const moving=moveLeft>0;
            const speed=moving?moveSpeed:jumpIntent.lengthSq()?3.2*energyFactor():0;
            momentum.copy(moving?moveDirection:jumpIntent).multiplyScalar(speed>0?1:0);
            moveSpeed=speed;stoppedByContact=false;
            moveLeft=0;
            if(dribbling){held=true;dribbling=false;}
            athlete.jump(!this.carrying&&this.underBasket,speed,this.jumpCm);request();return true;
        },
        overheadMove(dir){
            if(!controllable||aim||athlete.busy||athlete.jumping||held)return;
            const d={left:[-24,0],right:[24,0],forward:[0,-24],back:[0,24]}[dir];
            if(d){touchBall();move(...d);}
        },
        shoot,pass,basket,feint,beginRunningFinish,setRunningFinishPower,
        kickOpening(dir,distance){
            if(!isBot()||!this.carrying||this.locked||this.jumping||openingKick)return false;
            this.guard(null);athlete.face(dir);movement.setScalar(0);moveLeft=0;held=true;dribbling=false;
            openingKick={dir:dir.clone(),distance,time:0,from:pos.clone()};return true;
        },
        fakePass(side){
            if(!controllable||!this.carrying||this.locked||athlete.feint||athlete.passFake||athlete.jumping)return;
            held=true;dribbling=false;moveLeft=0;movement.setScalar(0);
            athlete.fakePass(side);request();return true;
        },
        get passFake(){return athlete.passFake;},
        jumpForThree(dir){
            const rim=basket(dir);
            return rim&&pointsForShot(feet,rim.center.x,rim.scoring)===3&&this.jump();
        },
        finishAtRim(dir,dunk){
            if(!canShoot()||!this.carrying||this.locked||athlete.jumping)return false;
            return armFinish(dir,dunk);
        },
        get passing(){return passing&&flying;},
        get performingFeint(){return athlete.feint||athlete.passFake||!!returnTransfer;},
        configure:athlete.configure,eyes:athlete.eyes,eyePosition:athlete.eyePosition,
        setNumber:athlete.setNumber,get number(){return athlete.number;},get fixedNumber(){return athlete.fixedNumber;},get numberLocked(){return athlete.numberLocked;},
        poseForPhoto(gesture,from){
            if(!isBot()||this.carrying||this.locked||this.jumping||moveLeft>.15)return;
            const delta=from.clone().sub(feet),yaw=Math.atan2(delta.x,delta.z)-athlete.heading;
            photoPose={gesture,time:2.1,yaw:THREE.MathUtils.clamp(Math.atan2(Math.sin(yaw),Math.cos(yaw)),-1.35,1.35)};
        },
        signalPass(value){
            athlete.signalPass(value);
            if(value){
                const all=peers(),source=all.find(p=>p.carrying&&!p.spareBall)??all.find(p=>p.airborne&&!p.spareBall);
                if(source)athlete.facePassHand(source.ball);
            }
        },
        get callingPass(){return athlete.callingPass;},
        get alleyActive(){return !!alley;},
        stepBack(dir,quality=null){
            if(!canShoot()||!player.carrying||player.locked||player.jumping||athlete.feint)return false;
            const ring=basket(dir);if(!ring)return false;
            const back=feet.clone().sub(ring.center).setY(0).normalize();
            if(!back.lengthSq())return false;
            movement.setScalar(0);moveLeft=0;headingLock=null;guardPoint=botGoal=null;botSpeed=0;
            dribbling=false;held=true;athlete.face(back.clone().negate());
            retreat={ring,back,phase:'step',elapsed:0,quality};request();return true;
        },

        lobTo,
        prepareAlley(plan){
            if(player.carrying||player.locked||player.jumping||!canShoot()||player.dunkTier(plan.ring.center.y)<3)return false;
            alley={...plan,started:false};guardPoint=null;headingLock=null;return true;
        },
        alleyReach(point){
            if(!alley?.started||athlete.shotTime<athlete.peak-.17||!athlete.preparing||!drive)return false;
            const grip=new THREE.Vector3();athlete.carry(grip,false,0);
            return point.distanceTo(grip)<.36;
        },
        finishAlley(point){
            if(!alley?.started||!drive)return;
            player.park(false);flying=passing=dribbling=false;held=true;vel.setScalar(0);pos.copy(point);
            roomThrow=false;pendingShot=drive.dir.clone();lastFinish='alley-oop';shotQuality=null;hideHint();request();
        },

        revealForPhoto:athlete.revealForPhoto,
        nudgeAside(dir,distance){
            if(seatState||alley||!actorEnabled||!controllable||athlete.jumping||athlete.busy)return false;
            const before=feet.clone();
            constrain(feet.addScaledVector(dir,staticTravel(dir,distance)));
            if(moveLeft>0){moveDirection.subVectors(destination,feet);moveLeft=moveDirection.length();moveDirection.normalize();}
            request();return before.distanceToSquared(feet)>1e-8;
        },
        get seated(){return !!seatState;},
        get seatDrop(){return seatState?Math.max(0,1.011*athlete.height/1.85-seatState.seat.top-.10)*seatState.progress:0;},
        sitOn(seat,onExit){
            if(seatState||!actorEnabled||!controllable||this.carrying||this.locked||athlete.jumping||athlete.lift>.05)return false;
            this.stop();athlete.orient(seat.inward);athlete.drop();
            const approach=seat.point.clone().addScaledVector(seat.inward,.66);
            seatState={seat,onExit,approach:feet.clone(),progress:0,stand:false,exit:constrain(approach)};
            request();return true;
        },
        standUp(done){
            if(!seatState||seatState.stand)return false;
            seatState.approach.copy(seatState.exit);seatState.stand=true;seatState.done=done;request();return true;
        },
        cancelSeat(){seatState?.onExit?.();seatState=null;},
        get benchHolding(){return benchHeld;},
        get footPass(){return footPass;},
        claimBench(){
            if(!this.loose||!controllable||aim)return false;
            finishAttempt(false);alleyTarget=null;benchHeld=true;footPass=fingerSpin=false;
            flying=passing=held=dribbling=false;vel.setScalar(0);hideHint();request();return true;
        },
        positionBench(point,rotation,vertical=false){if(benchHeld){pos.copy(point);spin=rotation;fingerSpin=vertical;request();}},
        releaseBench(point,velocity,foot=false){
            if(!benchHeld)return;
            benchHeld=fingerSpin=false;footPass=foot;pos.copy(point);passing=true;
            receiveImpact(velocity,new THREE.Vector3());transferLock=.4;
        },
        directedBehindPass,
        get runningVelocity(){return moveLeft>0?moveDirection.clone().multiplyScalar(moveSpeed):new THREE.Vector3();},
        setActor(value){if(actorEnabled!==value){actorEnabled=value;if(!value){departure=huddle=null;clearPhysicalAction();stopAmbient();releaseInactive();arrival=null;athlete.warmup(0);athlete.dispose();moveLeft=0;movement.setScalar(0);}}},
        get ballAvailable(){return !benchHeld&&visibleBall&&!parked&&!held&&!dribbling&&!athlete.picking&&!pendingShot;},
        get hasActor(){return actorEnabled;},
        get assetsLoading(){return visibleBall&&(atlasLoading||actorEnabled&&athlete.loading);},
        get sceneVisible(){return visibleBall;},
        get needsFullRate(){
            return visibleBall&&!!(flying||dribbling||pendingShot||longPass||aim||arrival||departure||
                fall||shove||reaction||alley||retreat||openingKick||transferLock||swipe||
                seatState&&(seatState.stand||seatState.progress<1)||
                actorEnabled&&(athlete.jumping||athlete.supportMoving||athlete.busy||moveLeft>0||movement.lengthSq()>.025));
        },
        get seatPose(){return seatState?[seatState.progress,(seatState.seat.top+.10)/(athlete.height/1.85),0,0,0,0,0,0,0,0,0]:null;},get striped(){return sprite.material.map===peers()[1]?.map||sprite.material.map===peers()[6]?.map;},
        goToBall(point){if(timeoutActive()||!actorEnabled||!controllable||athlete.busy||this.carrying||forcedRest&&energy<FORCED_REST_TARGET)return;if(restTarget){restTarget=0;forcedRest=false;athlete.exhausted(false);}destination.copy(approachForBall(point)??point).setY(0);constrain(destination);moveDirection.subVectors(destination,feet);moveLeft=moveDirection.length();moveDirection.normalize();moveSpeed=3.25;request();},
        canPickGround,approachForBall,recoverGround,
        get spareBall(){return spareBall;},
        setSpare(value){spareBall=value;},
        freeState(){return {independentReserve,spareBall,footPass,passFlight,point:pos.clone(),velocity:vel.clone(),origin:shotOrigin.clone(),flying,passing,elapsed,accumulator,spin,lastScore,bankPlan,attempt,lastShot,blocked,map:trainingMap,icon:trainingIcon};},
        setFreeState(state){
            pos.copy(state.point);vel.copy(state.velocity);shotOrigin.copy(state.origin);
            ({flying,passing,elapsed,accumulator,spin,lastScore,bankPlan,attempt,lastShot,blocked,independentReserve=false,spareBall=false,footPass=false,passFlight=null}=state);
            trainingMap=sprite.material.map=state.map;trainingIcon=ballIcon.style.backgroundImage=state.icon;
            sprite.position.copy(pos);sprite.position.y=Math.max(R+.008,sprite.position.y);scheduleHint();
        },
        placeBall(point=null,reserve=false){
            this.park(true);this.setSpare(reserve);this.resetTrainingMap();
            this.park(false);pos.copy(point??home);pos.y=Math.max(R,pos.y);
            resetSerial++;lastScore=-1;request();
        },
        dropBallTo(other){
            if(parked||!other?.parked)return false;
            const state=this.freeState();
            // The departing player releases the ball; it remains on the
            // court, with the same primary/reserve identity and texture.
            state.point.y=R;state.velocity.setScalar(0);state.flying=false;state.passing=false;
            state.elapsed=state.accumulator=0;state.attempt=state.bankPlan=null;state.lastScore=-1;
            this.park(true);this.setSpare(false);
            other.placeBall(state.point,state.spareBall);other.setFreeState(state);
            return true;
        },
        handoffBall(other,controlled){
            if(parked||!other.parked)return false;
            const state=this.freeState();const point=state.point.clone();
            this.park(true);this.setSpare(false);
            other.park(false);other.setFreeState(state);other.take(point,controlled);
            return true;
        },
        exchangeSpare(other){
            if(!sharedBall()||this.benchHolding||other.benchHolding||this.carrying||other.carrying||!this.spareBall&&!other.spareBall||!this.spareBall&&!this.parked&&this.airborne||!other.spareBall&&!other.parked&&other.airborne)return false;
            if(this.parked||other.parked){
                const source=this.parked?other:this,target=this.parked?this:other;
                if(source.parked)return false;
                const state=source.freeState();
                source.park(true,true);source.setSpare(false);target.park(false);target.setFreeState(state);
            }else{
                const source=this.freeState(),destination=other.freeState();
                this.setFreeState(destination);other.setFreeState(source);
            }
            return true;
        },
        exchangeFreeBall(other){
            if(!dualBalls()||!this.ballAvailable)return false;
            if(independentFree()&&other.parked)return this.handoffBall(other,false);
            if(!other.ballAvailable)return false;
            const source=this.freeState(),destination=other.freeState();
            this.setFreeState(destination);other.setFreeState(source);return true;
        },
        resetTrainingMap(){trainingMap=sprite.material.map=texture;trainingIcon=ballIcon.style.backgroundImage='url("'+atlasUrl+'")';},
        shareMap(from){
            const map=from?.map??(dualBalls()||teamBallMode()&&(ballId===1||ballId===7)?trainingMap:texture);
            if(sprite.material.map!==map){sprite.material.map=map;ballIcon.style.backgroundImage=from?'url("'+defaultAtlas+'")':(dualBalls()||teamBallMode()&&(ballId===1||ballId===7))?trainingIcon:'url("'+atlasUrl+'")';}
        },
        get map(){return texture;},
        get jumpCm(){return getSkills()?.jump??athlete.jumpCm;},
        dunkTier(rim){return ability(athlete.height,this.jumpCm,rim);},
        get rimLoad(){return athlete.rimLoad;},
        get height(){return athlete.height;},get bodyWidth(){return athlete.widthScale;},get collisionRadius(){return bodyRadius();},get movingIntent(){return movement.lengthSq()>.025||moveLeft>.025;},get replayStyle(){return athlete.replayStyle;},get ambientReplayPose(){return physicalPose()??huddlePose()??ambientPose();},
        get shotTime(){return athlete.shotTime;},
        get preparing(){return athlete.preparing;},
        get blocking(){return athlete.blocking>(controllable?0:defenseAge);},
        get stealing(){return swipe>0;},
        get airborne(){return flying;},
        get caughtInNet(){return !!netPanel&&flying&&!parked;},
        raiseHands(){athlete.block();},
        get handling(){return (getSkills()?.handling??5)*energyFactor();},
        get reachRadius(){return 1.15+.05*(getSkills()?.defense??5)*energyFactor();},
        block(){if(recovery||!this.jump())return;athlete.block();recovery=1.14-.04*(getSkills()?.defense??5);},
        reach(){if(restTarget||recovery||athlete.busy)return false;swipe=.36;recovery=.86;return true;},
        stop(){finishRun.reset();movement.setScalar(0);jumpIntent.setScalar(0);cancelAim();headingLock=null;moveLeft=0;stoppedByContact=false;},
        steer(motion,dir,dt,walk){
            if(arrival||departure||huddle||fall||shove||seatState||alley||retreat||!cfg||!controllable||aim||restTarget&&(!motion.lengthSq()||forcedRest&&energy<FORCED_REST_TARGET))return;
            if(restTarget&&motion.lengthSq()){restTarget=0;forcedRest=false;athlete.exhausted(false);}
            if(!motion.lengthSq()&&finishRun.state.armed)finishRun.reset();
            if(motion.lengthSq())stopAmbient();headingLock=dir;jumpIntent.copy(motion);
            if(athlete.jumping)return;
            if(athlete.busy||contact.stagger){movement.setScalar(0);return;}
            moveWithIntent(motion,dir,dt,walk?1.65:3.7+.17*(getSkills()?.speed??5));
        },
        get recovering(){return contact.recovering;},
        get local(){return controllable;},
        get ai(){return isBot();},
        get visible(){return actorEnabled&&visibleBall&&(controllable||remoteAthlete);},
        get heading(){return athlete.heading;},get side(){return athlete.side;},
        get carrying(){return !parked&&(dribbling||held);},
        get impulse(){return controllable?contact.impulse:remotePush;},
        get parked(){return parked;},
        groundReaction(){if(!fall)return;fall.flinchUntil=fall.time+.5;energy=Math.max(0,energy-5);request();},get individualScore(){return points;},get aggression(){return aggression.level;},configureAggression(base,bonus){aggression.configure(base,bonus);},get fallen(){return !!fall;},get shoving(){return !!shove;},get reacting(){return !!reaction;},beginShove,receiveShove,updateReaction,spendPushEnergy(value){energy=Math.max(0,energy-value);},
        get locked(){return !!departure||!!fall||!!shove||!!longPass||!!inactiveHold||!!arrival||!!restTarget||!!openingKick|| !!seatState||!!alley||!!retreat||!!aim||athlete.busy||contact.stagger;},
        get idle(){return idleTime>.15&&!athlete.feint&&!moveLeft;},
        get loose(){return !benchHeld&&visibleBall&&!parked&&!flying&&!held&&!dribbling&&!athlete.picking&&!transferLock;},
        yieldTo(dir,bounds){if(this.ai&&!this.locked&&!this.carrying){moveLeft=0;movement.setScalar(0);return contact.recoil(dir,bounds);}return false;},
        guard(goal,point,speed=3.55,defense=false){
            botGoal=goal?constrain(goal.clone().setY(0)):null;
            botSpeed=goal?speed:0;guardPoint=goal?point:null;defending=!!goal&&defense;
        },
        park(value,preservePose=false){
            if(value)returnTransfer=null;
            if(value&&!parked){
                independentReserve=false;replyPass=false;practiceTarget=null;
                longPass=null;athlete.cancelLongPass();openingKick=null;kickFollow=0;
                alley=alleyTarget=retreat=null;benchHeld=false;footPass=fingerSpin=false;passing=false;passFlight=null;movement.setScalar(0);cancelAim();finishAttempt(false);flying=held=dribbling=false;pendingShot=drive=null;
                if(!preservePose)athlete.drop();moveLeft=0;vel.set(0,0,0);hideHint();
            }
            if(value){netPanel=null;netTime=0;}
            parked=value;sprite.visible=shadow.visible=!value;
            reset.disabled=value||!controllable||isBot();
        },
        restore(){this.park(false);retrieve();},
        take(point,controlled){
            returnTransfer=null;
            this.park(false);moveLeft=0;vel.set(0,0,0);idleTime=0;
            if(controlled){held=true;dribbling=false;athlete.carry(pos,false,0);}
            else pos.copy(point);
        },
        knock(impulse){
            returnTransfer=null;
            transferLock=.65;idleTime=0;
            receiveImpact(impulse,new THREE.Vector3(0,1.35,0));
        },
        startCross(e){
            if(!controllable||!dribbling||!isSelected()||athlete.feint)return null;
            const start=gestureStart(e);
            if(Math.hypot(start.x-start.cx,start.y-start.cy)>65)return null;
            return end=>feint(cross(start,end.clientX,end.clientY));
        },
    };
    return {player,hud,select:selectBall,rebuild,update,dispose,setMode,setPlaybackDelay:playback.setDelay,applyRemote,applyRemoteBatch,applyReplay,resetLocal,snapshot,collisionBody,stationaryBody,remoteSweep:()=>remoteSweep,consumeRemoteImpact,receiveImpact,score:()=>points,active:()=>visibleBall&&(!!departure||!!huddle||!!fall||!!shove||!!reaction||!!longPass||!!inactiveHold||!!arrival||!!alley||!!retreat||!!seatState&&(seatState.stand||seatState.progress<1)||playbackActive||flying||actorEnabled&&(ambientAllowed(player)||!!ambient||energy<100||athlete.jumping||athlete.supportMoving||!!aim||dribbling||moveLeft>0||athlete.busy)),aiming:()=>!!aim,touched:()=>everTouched,
        inspect:()=>({ballId,visible:visibleBall,controllable,blocked,height:athlete.height,actorEnabled,atlas:trainingIcon,parked,defending,lastFinish,lastDunk,lastLayup,energy,restTarget,motion:athlete.motion(),athlete:athlete.snapshot(),held,selected:isSelected(),position:pos.toArray(),velocity:vel.toArray(),flying,aiming:!!aim,dribbling,touched:everTouched,moveLeft,moveSpeed,lastShot,aimTarget:aimRim.visible?aimRim.position.toArray():null,score:points,colliders:boxes.length,rings:rings.length})};
}

export function createCourtBalls(options) {
    // Face quality is a scene preference, not the screen-space body LOD.
    const faceMode={enabled:options.getPerformance?.().mode!=='eco',listeners:new Set()};
    const visibility=options.root?.dataset.courtLocalExperiment==='1'&&!options.replayOnly?createCourtVisibility():null;
    const trainingSleep=(p=null)=>!!visibility&&!gameState&&!replay&&!duel.timeout&&!duel.opening&&!duel.checking&&!duel.inbound&&
        (!duel.mode||duel.mode==='partner'||duel.training)&&(!duel.started||duel.mode==='partner'||duel.training)&&(!p||p!==controlled);
    const independent=createIndependentPractice();
    const aiming=new Set(),ambientGuests=new Map(),lockerGuests=new Map();let layoutReady=false,selected=-1,panel=null,controller=null,gameState=null;
    const hostedMembers=new Map(),remoteCommands=new Map();let guestProxy=null,guestProxyId=null;
    let pendingCross=null,view=null,controlled=null;
    const independentFree=()=>!gameState&&(!duel.mode||duel.training)&&!replay&&!!options.root?.classList.contains('is-expanded')&&isCourtGameActive();
    let replay=null,replayTime=0,replayIndex=0,replayPaused=false,replayPhone=false,replayLoop=true,replayPrevious=-1;
    const replayLens=new THREE.PerspectiveCamera(54,1,.035,120),replayStyleKeys=new Map();
    function setReplay(recording,{phone=false,loop=true}={}){
        replay=recording?.frames?.length>1?recording:null;replayTime=0;replayIndex=0;replayPrevious=-1;replayPaused=false;replayPhone=phone;replayLoop=loop;
        replayStyleKeys.clear();
        if(replay){
            controlled=null;view?.assign(null);panel?.setLive(null,false);
            balls.forEach(b=>{b.resetLocal(true);b.player.setActor(false);b.setMode(false,false);});
            options.request();
        }else if(!options.replayOnly){modeKey=null;setLive(null);}
    }
    function resetForGame(){
        replay=null;replayStyleKeys.clear();independent.reset();duel.configure(null);bench.clear();ambientGuests.clear();lockerGuests.clear();wasExpanded=false;modeKey=null;ballLayout=null;
        balls.forEach(b=>b.resetLocal(true));setLive(null);
    }
    function replayFrame(dt,viewport){
        const frames=replay.frames,first=frames[0].t,last=frames.at(-1).t;
        if(!replayPaused)replayTime+=Math.max(0,dt);
        if(replayTime>last-first){if(replayLoop){replayTime=0;replayIndex=0;replayPrevious=-1;}else{replayTime=last-first;replayPaused=true;}}
        const time=first+replayTime;
        while(replayIndex+1<frames.length&&frames[replayIndex+1].t<=time)replayIndex++;
        while(replayIndex>0&&frames[replayIndex].t>time)replayIndex--;
        const a=frames[replayIndex],b=frames[Math.min(replayIndex+1,frames.length-1)],t=a===b?0:THREE.MathUtils.clamp((time-a.t)/(b.t-a.t),0,1);
        const slots=new Map(a.slots.map(s=>[s.frame.ballId,s])),next=new Map(b.slots.map(s=>[s.frame.ballId,s]));
        for(const ball of balls){
            const id=ball.player.id,s=slots.get(id);
            if(!s){if(replayStyleKeys.has(id)){replayStyleKeys.delete(id);ball.player.setActor(false);ball.setMode(false,false);}continue;}
            const ownAppearance=id===1&&replay.ownerAppearance?replay.ownerAppearance:null;
            const key=JSON.stringify([s.actor,s.number,s.height,s.width,s.uniform,s.style,ownAppearance]);
            const old=replayStyleKeys.get(id);
            if(old!==key){
                replayStyleKeys.set(id,key);
                ball.player.setActor(s.actor);ball.player.configure({height:s.height,width:s.width},{uniform_kit:s.uniform,...s.style,...ownAppearance});
                if(s.actor)ball.player.setNumber(s.number);
                if(old===undefined)ball.setMode(false,true);
            }
            if(ball.player.parked!==s.parked)ball.player.park(s.parked,true);
            ball.player.shareMap(players[s.striped?1:0]);
            ball.applyReplay(s,next.get(id),t,replayPrevious>=0&&replayIndex>=replayPrevious,replayPhone&&id===replay.recorder);
            ball.update(0,viewport);
        }
        replayPrevious=replayIndex;
        if(replayPhone){
            const c=a.camera,d=b.camera,blend=c.selfie===d.selfie&&c.clip===d.clip?t:0;
            const direction=new THREE.Vector3(...c.direction).lerp(new THREE.Vector3(...d.direction),blend).normalize();
            replayLens.position.fromArray(c.position).lerp(new THREE.Vector3(...d.position),blend).addScaledVector(direction,c.wide?0:c.selfie?.22:.085);
            replayLens.fov=c.selfie?110:60;replayLens.aspect=Math.max(.1,viewport.width/Math.max(1,viewport.height));
            replayLens.lookAt(replayLens.position.clone().add(direction));replayLens.updateProjectionMatrix();replayLens.updateMatrixWorld();
        }
        return !replayPaused;
    }
    function replaySeek(ms){if(!replay)return;replayTime=THREE.MathUtils.clamp(ms,0,replay.frames.at(-1).t-replay.frames[0].t);replayPrevious=-1;options.request();}
    function captureScene(){
        const resting=new Map(bench.frames().map(s=>[s.id,s]));
        const slots=balls.filter(b=>b.player.sceneVisible||resting.has(b.player.id)).map(b=>{
            const p=b.player,frame=b.snapshot(),rest=resting.get(p.id),config=duel.roster.find(c=>c.id===p.id);
            if(rest){frame.athlete=rest.athlete;frame.motion=rest.motion;frame.lift=0;frame.defense=[0,0];frame.gesture=[0,1,0];frame.warmup=0;frame.held=false;frame.dribbling=false;frame.flying=false;}
            const pose=rest?.extra??p.ambientReplayPose;
            const restPose=rest?.pose??p.seatPose??(pose?.talk?[0,1.011,0,0,0,0,0,0,0,pose.talk,0]:null);
            return {actor:!!rest||p.hasActor,parked:!!rest||p.parked||!p.sceneVisible,striped:p.striped,number:rest?.number||p.number||'01',
                height:rest?.height??p.height/1.85,width:rest?.width??p.bodyWidth,uniform:rest?.uniform??(['mskba_light','city_night'].includes(config?.uniform)?config.uniform:'street_black'),
                style:rest?.style??p.replayStyle,rest:restPose,pose:pose??null,frame};
        });
        return {slots,camera:bench.recordingCamera(),score:duel.mode==='team'?[duel.teamScore.own,duel.teamScore.rival]:null};
    }
    let transferring=false;
    const exit=opening=>{
        if(transferring||guest.doorReached())return;
        if(opening?.type==='passage'&&opening.targetUrl){
            const url=new URL(opening.targetUrl,location.origin);
            if(url.origin!==location.origin)return;
            transferring=true;
            const layer=document.createElement('div');layer.className='app-loading-layer';
            layer.setAttribute('role','status');layer.setAttribute('aria-live','polite');
            layer.innerHTML='<div class="app-loading-layer__content"><span class="app-loading-layer__ball" aria-hidden="true"></span><div class="app-loading-layer__title">Переходим в другой зал</div><p class="app-loading-layer__status">Загружаем площадку…</p></div>';
            (options.root?.closest('dialog[open]')||document.body).append(layer);
            url.hash='';
            const visit=options.root?.courtVisit;
            if(visit)options.root.dispatchEvent(new CustomEvent('court:exit',{detail:{via:'court',to:opening.targetCourtId}}));
            const navigate=()=>requestAnimationFrame(()=>requestAnimationFrame(()=>location.assign(url.href)));
            if(visit)Promise.race([visit.flush(),new Promise(resolve=>setTimeout(resolve,1500))]).then(navigate);
            else navigate();
        }else{
            options.root?.courtVisit?.exit('court_page');
            options.root?.closest('dialog[open]')?.close();
        }
    };

    const clearSelection=()=>{
        if(aiming.size)return;
        selected=-1;options.request();
    };
    const surface=options.orbit.domElement;
    let overviewTap=null;
    const tapEvent=e=>({pointerId:e.pointerId,clientX:e.clientX,clientY:e.clientY,time:performance.now()});
    function cancelOverview(){overviewTap?.tap.cancel();overviewTap=null;}
    function moveOverview(e){if(overviewTap&&!overviewTap.tap.move(tapEvent(e)))cancelOverview();}
    function outside(e){
        if(view?.mode||e.isPrimary===false||e.button!==0){cancelOverview();return;}
        const candidates=players.filter(p=>p.visible&&p.ai).map(p=>({p,d:p.hitDistance(e)})).filter(a=>Number.isFinite(a.d)).sort((a,b)=>a.d-b.d);
        overviewTap=candidates.length?{id:candidates[0].p.id,tap:createActorTap(tapEvent(e))}:null;
        pendingCross=null;
        const test=balls[selected]?.player.startCross(e);
        if(test)pendingCross={test,index:selected,id:e.pointerId,view:options.camera.position.clone()};
        clearSelection();
    }
    function endCross(e){
        const candidate=overviewTap;overviewTap=null;
        const saved=pendingCross;pendingCross=null;
        if(saved&&saved.id===e.pointerId&&saved.test(e)){
            selected=saved.index;
            options.camera.position.copy(saved.view);options.orbit.update?.();options.request();
            return;
        }
        if(candidate?.tap.finish(tapEvent(e))&&!view?.mode&&Number.isFinite(players[candidate.id-1]?.hitDistance(e)))controller?.botMenu(candidate.id);
    }
    surface?.addEventListener('pointerdown',outside,true);
    surface?.addEventListener('pointerup',endCross,true);
    surface?.addEventListener('pointermove',moveOverview,true);surface?.addEventListener('pointercancel',cancelOverview,true);
    const atlases=[defaultAtlas,'/images/court-ball-striped-16.webp'];if(options.courtId){atlases.push(defaultAtlas,defaultAtlas,defaultAtlas,defaultAtlas,'/images/court-ball-striped-16.webp');for(let id=8;id<=17;id++)atlases.push(defaultAtlas);}
    const balls=atlases.map((atlasUrl,index)=>
        createCourtBall({...options,visibility,trainingSleep,independentFree,
            independentPickup:(source,target,assigned)=>target.id===1||duel.training&&duel.isBot(target.id)&&source===target||ambientGuests.has(target.id)&&assigned===source&&source.loose,
            onIndependentCatch:(target,source,flight)=>{if(ambientGuests.has(target.id))independent.caught(target,source,flight);},
            visitDesk:p=>ambientGuests.has(p.id)&&!guest.locked&&!duel.started&&!duel.training?statistic.invite(p,players[0]):null,
            onGameplay:()=>{controller?.collapseForPlay();players[index]?.interruptWarmup();},ambientAllowed:p=>!!options.root?.classList.contains('is-expanded')&&isCourtGameActive()&&(ambientGuests.has(p.id)?!gameState&&!duel.started&&!duel.opening:p.ai?!gameState&&duel.mode==='team'&&(duel.training?duel.trainingIdle(p.id):!duel.started&&!duel.opening||duel.paused):p===controlled||hostedMembers.has(p.id)),peers:()=>players,contactPeers:()=>[...players,...bench.collisionActors()],friendlyContact:(a,b)=>duel.friendlyContact(a,b),onBlocked:(a,b)=>duel.contactResponse(a,b),teamRim:()=>duel.training?null:duel.targetRim(players[index])??(gameState?.match?.rim?new THREE.Vector3(...gameState.match.rim):null),casualPass:p=>!gameState&&duel.mode==='team'&&(!duel.training&&!duel.started&&!duel.opening||(!duel.training&&p?.warming||duel.training&&p&&duel.trainingIdle(p.id))||duel.paused),sharedBall:()=>!!duel.mode&&duel.mode!=='partner',dualBalls:()=>!gameState&&(!duel.mode||duel.mode==='partner'||duel.training),canShoot:()=>index!==6&&duel.canShoot(index+1),canClaim:id=>id!==7&&(ambientGuests.has(id)?independentFree():duel.canClaim(id)),teamBallMode:()=>!gameState&&duel.mode==='team',inboundFor:id=>duel.inbound?.id===id&&duel.inbound.phase!=='flight',mayPass:p=>p.spareBall||duel.mayPass(p),practiceSpare:()=>duel.training,timeoutActive:()=>duel.timeoutRunning(),competitive:()=>!!duel.mode&&duel.mode!=='partner'&&!duel.training,onPassReleased:p=>{if(!p.spareBall)duel.passReleased(p);},hitRecorder:(flight,previous,point,velocity)=>!gameState&&bench.hitRecorder(flight,previous,point,velocity),catchDesk:(player,point,velocity)=>!gameState&&!duel.timeout&&!duel.checking&&statistic.receive(player,point,velocity),catchBench:(player,point,velocity)=>!gameState&&!duel.timeout&&!duel.checking&&bench.receive(player,point,velocity),benchBoxes:()=>bench.collisionBoxes(),portrait:()=>appearance?.loadingPortrait||local?.avatar||appearance?.image,portraitFallback:()=>local?.avatar||appearance?.image,pickBall:p=>{controller?.collapseForPlay();(controlled??players[0])?.goToBall(p.ball);},atlasUrl,ballId:index+1,exit,
            onShot:()=>{if(!players[index]?.spareBall)duel.openingShot(index+1);},
            onScore:(ring,vel,earned,kind)=>{if(earned>0&&!players[index]?.spareBall)duel.recordScore(index+1,earned,ring);options.onScore?.(ring,vel,earned,kind);},
            closeView:()=>view?.mode,overview:()=>!view?.mode&&!replayPhone,isBot:()=>duel.isBot(index+1)||ambientGuests.has(index+1),isRemoteControlled:()=>hostedMembers.has(index+1),menu:()=>controller?.botMenu(index+1),
            getSkills:()=>{const p=duel.roster.find(c=>c.id===index+1),guest=ambientGuests.get(index+1);return guest?{...guestSkills(guest.level,guest.jump),...guest.skills}:p?.virtualMember?teamProgress.skills(p):duel.isBot(index+1)||hostedMembers.has(index+1)?duel.skillsFor(index+1):panel?.skills(index)??null;},
            startAttempt:()=>{if(ambientGuests.has(index+1))return null;const p=duel.roster.find(c=>c.id===index+1);return p?.virtualMember?teamProgress.recorder(p):duel.isBot(index+1)||hostedMembers.has(index+1)?null:panel?.shotRecorder(index);},
            isSelected:()=>selected===index,onBlur:clearSelection,
            onSelect:()=>{
                selected=index;panel?.select(index);
                if(!gameState&&(!duel.mode||duel.mode==='partner')&&index===1&&!duel.isBot(2))(controlled??players[0])?.goToBall(players[index].ball);
                options.request();
            },
            onAimChange:active=>{
                if(active)aiming.add(index);else aiming.delete(index);
                options.orbit.enabled=!view?.mode&&aiming.size===0;
            }}));
    const players=balls.map(b=>b.player),duel=createDuel(players,options.request);
    players.slice(1).forEach(p=>p.setActor(false));
    const bench=createCourtBench(options.scene,options.request,visibility,trainingSleep);
    const statistic=createCourtStatistic(options.scene,options.request,visibility,faceMode);
    let leaflets=[];
    let rescue=null,rescueDelay=0;
    function recoverNet(dt){
        const stuck=players.find(p=>p.caughtInNet);
        if(!stuck||gameState||duel.started||duel.opening||guest.locked){
            if(rescue)rescue.bot.guard(null);
            rescue=null;rescueDelay=0;return;
        }
        const distance=p=>Math.hypot(p.feet.x-stuck.ball.x,p.feet.z-stuck.ball.z);
        const reach=p=>p.height+p.jumpCm/100+.48;
        const support=p=>bench.netSupport(stuck.ball,p.jumpCm/100,reach(p));
        const available=p=>p&&p.ai&&p.visible&&!p.carrying&&!p.attending&&!p.seated&&!p.leaving&&!p.arriving&&!p.energyResting&&(reach(p)>=stuck.ball.y||support(p));
        if(rescue&&!available(rescue.bot)){rescue.bot.guard(null);rescue=null;}
        if(!rescue){
            if((rescueDelay-=dt)>0)return;
            const bot=players.filter(available).sort((a,b)=>distance(a)-distance(b))[0];
            if(!bot){rescueDelay=1;return;}
            bot.interruptWarmup();
            rescue={bot,wait:0,stay:Math.random()<.9,shot:false};
        }
        const p=rescue.bot;
        if(p.jumping)return;
        if(rescue.shot&&!rescue.stay){p.guard(null);rescue=null;rescueDelay=4;return;}
        const pad=support(p);
        if(pad&&p.lift<pad.height-.02&&(distance(p)>.79||reach(p)<stuck.ball.y)){
            if(p.feet.distanceTo(pad.base)>.19)p.guard(pad.base,stuck.ball,3.8);
            else p.mountNetSeat(pad.top);
            if((rescue.wait+=dt)>8){p.guard(null);rescue=null;rescueDelay=1;}
            return;
        }
        if(distance(p)>(p.lift>.1?.89:.79)){
            p.guard(stuck.ball,stuck.ball,3.8);
            if((rescue.wait+=dt)>7){p.guard(null);rescue=null;rescueDelay=2;}
        }else{
            rescue.wait=0;p.guard(null);p.stop();
            if(p.jump()){p.raiseHands();rescue.shot=true;}
        }
    }
    let benchKey="",temporaryRest=null,restStarted=false,substitution=null;
    const departures=new Map();
    const local=options.players?.[0];
    let appearance=local?.appearance;
    const guest=createGuide({...options,finishExit:()=>exit(),botName:id=>duel.nameFor(id)},()=>controlled??players[0],players,yaw=>view?.guestLook(yaw));
    const updates=new AbortController();
    options.root?.addEventListener?.('court:guide',e=>{e.detail.guide=statistic.guideActor();},{signal:updates.signal});
    options.root?.addEventListener?.('court:guide-reset',()=>statistic.resetGuide(),{signal:updates.signal});
    options.root?.addEventListener?.('court:resolve-door',e=>{
        const entry=players[0]?.visitOpening(e.detail.id);
        if(!entry?.targetUrl)return;
        e.detail.point=players[0].visitDoor(e.detail.id);
        e.detail.go=()=>exit(entry);
    },{signal:updates.signal});

    let teamList=[],teamMembers=[],chosenTeam=null,teamsLoaded=false,teamLoading=false,teamRevision=0;
    let progressStorage=null;try{progressStorage=globalThis.localStorage;}catch{}
    const teamProgress=createTeammateProgress(local?.id??'guest',progressStorage);
    const teamAppearance=base=>chosenTeam?{...base,kit:chosenTeam.kit??null,uniform_kit:'street_black',fixedNumber:chosenTeam.number??null,useKitNumber:false}:base;
    const reserveMembers=()=>{const used=new Set([...duel.roster,...bench.roster.map(a=>a.config?.teamConfig)].filter(Boolean).map(c=>c.memberId));return teamMembers.filter(p=>!used.has(p.memberId));};
    const teamPicker=()=>({teams:teamList,team:chosenTeam,loading:teamLoading,reserve:reserveMembers(),locked:!!(duel.started||duel.opening||duel.roster.length||bench.roster.length)});
    async function teamRequest(query){
        const r=await fetch('/court-games/'+options.courtId+'?'+query,{credentials:'same-origin',cache:'no-store',signal:updates.signal,headers:{Accept:'application/json'}});
        if(!r.ok)throw new Error('Team roster unavailable ('+r.status+')');
        return r.json();
    }
    async function loadTeams(){
        if(!local?.id||!options.courtId||teamsLoaded||teamLoading)return;
        teamsLoaded=true;teamLoading=true;
        try{const data=await teamRequest('teams=1');teamList=Array.isArray(data.teams)?data.teams:[];}catch{teamList=[];}
        finally{teamLoading=false;controller?.benchChanged();options.request();}
    }
    async function selectRealTeam(id){
        if(teamPicker().locked||teamLoading)return false;
        const token=++teamRevision;teamLoading=true;controller?.benchChanged();
        try{
            const data=id?await teamRequest('rosterTeam='+Number(id)):null;
            if(token!==teamRevision||updates.signal.aborted)return false;
            if(data&&(!data.team||Number(data.team.id)!==Number(id)||!Array.isArray(data.members)))return false;
            chosenTeam=data?.team??null;teamMembers=organizeMembers(data?.members,chosenTeam,local?.id);
            appearance=teamAppearance(local?.appearance);
            if(chosenTeam)duel.setTeamName('own',chosenTeam.name);else if(local?.teamName)duel.setTeamName('own',local.teamName);
            controlled?.configure(local?.build,appearance);modeKey=null;setLive(null);
            return true;
        }finally{teamLoading=false;controller?.benchChanged();options.request();}
    }
    let revision=0;
    async function refreshAppearance(){
        const current=++revision;
        try{
            const response=await fetch('/court-games/'+options.courtId+'?appearance=1',{
                credentials:'same-origin',cache:'no-store',signal:updates.signal,headers:{Accept:'application/json'},
            });
            if(!response.ok)return;
            const data=await response.json();
            if(current!==revision||updates.signal.aborted||data.id!==local.id||!data.appearance)return;
            if(JSON.stringify(data.appearance.faceInputs)===JSON.stringify(local.appearance.faceInputs)&&data.appearance.image===local.appearance.image&&data.appearance.generationId===local.appearance.generationId&&data.appearance.loadingPortrait===local.appearance.loadingPortrait&&data.appearance.fixedNumber===local.appearance.fixedNumber)return;
            local.appearance=data.appearance;appearance=teamAppearance(data.appearance);
            controlled?.configure(local.build,appearance);

            if(duel.mode==='team'){modeKey=null;setLive(null);}
            panel?.resetKit();
            options.request();
        }catch{ /* Keep the current player when the owner session is unavailable. */ }
    }
    if(options.root?.dataset.courtLocalExperiment!=='1'&&appearance&&options.courtId){
        window.addEventListener('storage',e=>{
            if(e.key==='mskba:primary-avatar-changed')refreshAppearance();
        },{signal:updates.signal});
        window.addEventListener('pageshow',e=>{if(e.persisted)refreshAppearance();},{signal:updates.signal});
        window.addEventListener('focus',refreshAppearance,{signal:updates.signal});
    }
    if(local)panel=createCourtPlayerPanel(options.stage,options.players,balls,options.request,options.courtId,kit=>{
        if(!controlled||chosenTeam)return;
        appearance=kit===local.appearance.kit?local.appearance:{...local.appearance,kit,fixedNumber:null,useKitNumber:!!kit};
        controlled.configure(local.build,appearance);

        if(duel.mode==='team'){modeKey=null;setLive(null);}
        options.request();
    },{localExperiment:options.root?.dataset.courtLocalExperiment==='1'});
    const botStyles=new Map();
    // Alternate the two short-haired male faces within a visit. A roster slot
    // retains its face on the bench, in the locker room and after a kit edit.
    const faceOffset=Math.floor(Math.random()*2);
    const practiceBot={botHead:true,faceMode,gender:'male',hairstyle:'male_short',skin_tone:'light'};
    function botAppearance(config,current){
        const same=config.team==='own'&&config.uniform==='same';
        const source=same?current:null;
        const botHead=!config.virtualMember&&!config.memberId&&!hostedMembers.has(config.id);
        const key=JSON.stringify([botHead,config.court_color,config.court_top,config.court_shirt,config.court_number,config.court_shorts,config.memberId,config.gender,config.chest_volume,config.appearance,config.uniform,config.number,config.skin_tone,config.hair_color,config.hairstyle,config.headwear,config.facial_hair,source?.kit,source?.image,source?.uniform_kit]);
        const cached=botStyles.get(config.id);
        if(cached?.key===key)return cached.style;
        const style=same?{uniform_kit:source?.uniform_kit||'street_black',kit:source?.kit,uniformImage:!source?.kit?source?.image:null,gameNumber:config.number}:
            {uniform_kit:config.uniform};
        Object.assign(style,{court_color:config.court_color,court_top:config.court_top,court_shirt:config.court_shirt,court_number:config.court_number,court_shorts:config.court_shorts,gender:config.gender??config.appearance?.gender??'male',skin_tone:config.skin_tone,hair_color:config.hair_color,hairstyle:config.hairstyle,headwear:config.headwear,facial_hair:config.facial_hair,chest_volume:config.chest_volume??'medium'});
        if(config.virtualMember){
            Object.assign(style,config.appearance,{gameNumber:config.number,fixedNumber:config.number,useKitNumber:false,uniformImage:null,kit:chosenTeam?.kit??config.appearance?.kit??null});
            if(config.appearance?.portrait){try{const u=new URL(config.appearance.portrait,location.origin);if(u.origin===location.origin)style.faceInputs={front:u.href};}catch{}}
        }
        if(botHead)Object.assign(style,{botHead:true,faceMode,faceVariant:(config.id+faceOffset)%(config.gender==='female'?3:2)});
        botStyles.set(config.id,{key,style});return style;
    }
    let modeKey=null;
    function botBuild(config){
        if(config?.virtualMember&&config.build)return {...config.build,jump:config.jump,weight:config.weight,height:config.height/185};
        return config?{jump:config.jump,weight:config.weight,height:config.height/185,width:THREE.MathUtils.clamp(Math.sqrt(config.weight/80)*({slim:.94,athletic:1.04,stocky:1.08}[config.body]??1),.7,1.45)}:null;
    }
    function sendToBench(p,reserve=false){
        const config=duel.roster.find(c=>c.id===p.id);
        return bench.send(p,botBuild(config),config?botAppearance(config,appearance):practiceBot,{mode:duel.mode,level:duel.level,teamConfig:config,teamSize:duel.teamSize,name:duel.nameFor(p.id),energy:p.energy,reserve});
    }
    function returnRestingBot(){
        const rest=temporaryRest;
        if(!rest||rest.returning)return false;
        rest.returning=bench.returnPlayer(rest.id,(point,heading)=>{
            if(temporaryRest!==rest||!duel.resumeBot(rest.id))return false;
            const p=players[rest.id-1];
            p.feet.copy(point);p.guard(point,point.clone().add(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading))),0);
            temporaryRest=null;controller?.benchChanged();options.request();return true;
        });
        return rest.returning;
    }
    function updateTemporaryRest(dt){
        if(duel.mode!=='team'||gameState){
            if(temporaryRest){bench.remove(temporaryRest.id);temporaryRest=null;}
            restStarted=false;return;
        }
        const seated=!!controlled?.seated;
        if(!seated)restStarted=false;
        if(temporaryRest){
            const rest=temporaryRest;
            const entry=bench.roster.find(a=>a.id===rest.id);
            if(!entry||!duel.isResting(rest.id)){duel.resumeBot(rest.id);temporaryRest=null;return;}
            if(entry.resting&&!rest.returning)rest.remaining-=dt;
            if((!seated||rest.remaining<=0)&&!rest.returning)returnRestingBot();
            return;
        }
        if(!seated||restStarted||duel.checking||!duel.started)return;
        const active=duel.activeBots(),rivals=active.filter(p=>duel.teamOf(p)==='rival');
        if(!active.some(p=>duel.teamOf(p)==='own')||rivals.length<2)return;
        const p=rivals.filter(p=>p.parked&&!p.locked&&!p.jumping&&!p.performingFeint)
            .sort((a,b)=>a.feet.distanceToSquared(controlled.feet)-b.feet.distanceToSquared(controlled.feet))[0];
        if(!p)return;
        const config=duel.roster.find(c=>c.id===p.id);
        if(!bench.send(p,botBuild(config),botAppearance(config,appearance),{mode:'team',level:config.level,teamConfig:config,temporary:true,name:duel.nameFor(p.id)}))return;
        if(!duel.restBot(p.id)){bench.remove(p.id);return;}
        temporaryRest={id:p.id,remaining:10+Math.random()*20,returning:false};restStarted=true;
        controller?.benchChanged();options.request();
    }
    function startLeaving(id,point,heading,config=null){
        const b=balls[id-1],p=b?.player;if(!p)return false;
        const entry=departures.get(id);if(!entry)return false;
        entry.walking=true;
        if(config){p.configure(botBuild(config),botAppearance(config,appearance));p.setNumber(config.number??duel.numberFor(id));}
        p.setActor(true);b.setMode(true,true);p.feet.copy(point);
        p.guard(point,point.clone().add(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading))),0);
        p.beginDeparture(()=>{
            departures.delete(id);p.setActor(false);
            // In ordinary practice slot 2 is the second physical ball.
            b.setMode(!p.parked,!p.parked);controller?.benchChanged();options.request();
        });
        return true;
    }
    function dismissBot(id){
        if(id===1||id===7||departures.has(id)||duel.isRemote(id))return false;
        if(lockerGuests.has(id)){const g=lockerGuests.get(id);if(g.pending||bench.recorderId===id)return false;bench.remove(id);lockerGuests.delete(id);controller?.benchChanged();options.request();return true;}
        const p=players[id-1],saved=bench.roster.find(a=>a.id===id),guest=ambientGuests.get(id),config=duel.roster.find(c=>c.id===id)??saved?.config?.teamConfig??guest;
        if(!p||!saved&&!duel.isBot(id)&&!guest)return false;
        if(guest){
            const point=p.feet.clone(),heading=p.heading;
            ambientGuests.delete(id);departures.set(id,{walking:true});modeKey=null;setLive(null);
            return startLeaving(id,point,heading,guest);
        }
        if(saved){
            if(saved.recording)return false;
            if(duel.roster.some(c=>c.id===id)&&!duel.removeBot(id))return false;
            if(temporaryRest?.id===id){temporaryRest=null;restStarted=false;}
            if(substitution?.incoming===id){substitution=null;duel.setPaused(false);}
            departures.set(id,{walking:false});
            const ok=bench.returnPlayer(id,(point,heading)=>startLeaving(id,point,heading,config),true);
            if(!ok){departures.delete(id);return false;}
            setLive(null);return true;
        }
        const point=p.feet.clone(),heading=p.heading;
        if(duel.mode==='team'){
            if(!duel.removeBot(id))return false;
            departures.set(id,{walking:true});
            // Keep the existing actor/build while roster is reconciled.
            setLive(null);
        }else{
            duel.configure(null);setLive(null);
            departures.set(id,{walking:true});
        }
        return startLeaving(id,point,heading,config);
    }
    const contextConfig=id=>id==null?null:ambientGuests.get(id)??lockerGuests.get(id)?.config??(!duel.roster.some(c=>c.id===id)?bench.roster.find(a=>a.id===id)?.config?.teamConfig??null:null);
    function contextChanged(){modeKey=null;setLive(null);controller?.benchChanged();options.request();}
    function lockerRoster(){
        return bench.lockerRooms.map(room=>({key:room.key,name:lockerLabel(room.type),people:[...lockerGuests.values()].filter(g=>g.roomKey===room.key).map(g=>({id:g.config.id,name:g.config.name,active:bench.hasActor(g.config.id),returning:!!g.pending}))}));
    }
    function observeLockers(keys){
        let changed=false;
        for(const [id,g] of lockerGuests){
            if(g.pending)continue;
            const visible=keys.has(g.roomKey),active=bench.hasActor(id);
            if(visible&&!active){
                if(g.tried)continue;
                g.tried=true;
                const c=g.config;
                changed=bench.sendLocker(id,g.roomKey,botBuild(c),botAppearance(c,appearance),{mode:'team',teamSize:duel.teamSize,teamConfig:c,name:c.name,reserve:true,ambient:true},g.saved)||changed;
            }else if(!visible){
                g.tried=false;
                if(active){g.saved=bench.suspendLocker(id);changed=true;}
            }
        }
        if(changed){controller?.benchChanged();options.request();}
    }
    function summonLocker(id,join=null){
        const g=lockerGuests.get(id);if(!g||g.pending||gameState||duel.started||duel.opening||controlled?.seated)return false;
        const c=g.config,p=players[id-1],active=bench.hasActor(id);
        if(bench.recorderId===id)return false;
        if(join){
            if(duel.mode&&duel.mode!=='team')return false;
            if(duel.mode!=='team'){duel.configure('team');duel.setTeamSize(join.size??2);}
            if(join.size&&!duel.setTeamSize(join.size))return false;
            const own=duel.roster.filter(c=>c.team==='own').length+1,rival=duel.roster.filter(c=>c.team==='rival').length;
            const training=join.training||duel.training;
            const side=join.team??(training?(own<=rival?'own':'rival'):(own<duel.teamSize&&(own<=rival||rival>=duel.teamSize)?'own':'rival'));
            if(!training&&(side==='own'?own:rival)>=duel.teamSize||!duel.addBot({...c,id,team:side},[],training))return false;
            if(active&&!duel.restBot(id)){duel.removeBot(id);return false;}
            if(training)duel.startTraining();
        }
        g.pending=true;
        const complete=(point,heading,energy)=>{
            lockerGuests.delete(id);
            if(join){if(active)duel.resumeBot(id);if(join.training)duel.startTraining();}
            else ambientGuests.set(id,c);
            contextChanged();
            p.beginArrival(0,c.gender,g.roomKey,point??null);
            p.setEnergy(energy??g.saved?.energy??100);
            return true;
        };
        if(active){
            if(!bench.returnPlayer(id,complete)){g.pending=false;if(join)duel.removeBot(id);return false;}
            contextChanged();return true;
        }
        return complete(null,null,g.saved?.energy??100);
    }
    function joinContext({id,size,training=false},point=null,heading=null,energy=null){
        if(duel.started||duel.opening||gameState||controlled?.seated||duel.mode&&duel.mode!=='team')return false;
        const config=contextConfig(id)??duel.roster.find(c=>c.id===id);
        if(!config)return false;
        training=training||duel.training;
        const p=players[id-1],humanPoint=controlled.feet.clone(),humanHeading=controlled.heading;
        if(duel.mode!=='team'){duel.configure('team');duel.setTeamSize(size??2);}
        if(size&&!duel.setTeamSize(size))return false;
        if(!duel.roster.some(c=>c.id===id)){
            const own=duel.roster.filter(c=>c.team==='own').length+1,rival=duel.roster.filter(c=>c.team==='rival').length;
            const side=training?(own<=rival?'own':'rival'):(own<duel.teamSize&&(own<=rival||rival>=duel.teamSize)?'own':'rival');
            const at=point??p.feet.clone(),face=heading??p.heading;
            if(!duel.addBot({...config,id,team:side},[],training))return false;
            if(training)p.clearPracticeTarget();
            ambientGuests.delete(id);bench.remove(id);
            if(training)duel.startTraining();
            contextChanged();controlled.placeActor(humanPoint,humanHeading);p.placeActor(at,face);
            if(energy!=null)p.setEnergy(energy);
            if(!training)p.beginWarmup();else p.interruptWarmup();
        }else{
            const current=duel.roster.find(c=>c.id===id);
            if(size===1&&current?.team==='own'&&!duel.roster.some(c=>c.team==='rival')){
                if(!duel.addBot({...current,team:'rival'}))return false;
            }
            if(training&&!duel.startTraining())return false;
            contextChanged();
        }
        return true;
    }
    const bot=(mode,level)=>{
        if(gameState||!controlled||hostedMembers.size&&mode!=='team-start')return false;
        const previousMode=duel.mode;
        if(mode==='context-update'||mode==='team-update'){
            const old=mode==='team-update'?duel.roster.find(c=>c.id===level.id):contextConfig(level.id);
            if(!old)return false;
            const config=mergeBotChanges(old,level,guestSkills(old.level??1).mid);
            const guest=lockerGuests.get(level.id);
            if(guest){
                const room=bench.lockerRooms.find(r=>r.key===guest.roomKey);
                if(guest.pending||room&&room.type!=='locker_shared'&&config.gender!==guest.config.gender)return false;
            }
            if(level.number!==undefined){
                config.number=duel.setNumber(level.id,level.number);
                if(!config.number)return false;
            }
            if(level.name!==undefined)config.name=duel.setName(level.id,level.name,config.gender??config.appearance?.gender,!!config.virtualMember);
            if(mode==='team-update'){
                Object.assign(old,config);
                setLive(null);controller?.benchChanged();return true;
            }
            if(guest){guest.config=config;if(bench.hasActor(level.id))bench.updateConfig(level.id,botBuild(config),botAppearance(config,appearance),config);controller?.benchChanged();options.request();}
            else if(ambientGuests.has(level.id)){ambientGuests.set(level.id,config);contextChanged();}
            else{bench.updateConfig(level.id,botBuild(config),botAppearance(config,appearance),config);controller?.benchChanged();options.request();}
            return true;
        }
        if(mode==='context-bench'){
            const config=ambientGuests.get(level),p=players[level-1];
            if(!config||!p?.contextIdle||!bench.hasFreeSeat)return false;
            if(!bench.send(p,botBuild(config),botAppearance(config,appearance),{mode:'team',teamSize:duel.teamSize,teamConfig:config,name:config.name,reserve:true,ambient:true}))return false;
            ambientGuests.delete(level);contextChanged();return true;
        }
        if(mode==='locker-summon')return summonLocker(Number(level));
        if(mode==='context-warmup'){
            if(lockerGuests.has(level))return summonLocker(level);
            const saved=bench.roster.find(a=>a.id===level),config=contextConfig(level);
            if(!saved||!config||saved.returning||saved.recording)return false;
            return bench.returnPlayer(level,(point,heading,energy)=>{
                ambientGuests.set(level,config);contextChanged();
                const p=players[level-1];p.placeActor(point,heading);p.setEnergy(energy??saved.energy??100);p.park(true);p.beginWarmup();return true;
            });
        }
        if(mode==='context-join'){
            if(lockerGuests.has(level.id))return summonLocker(level.id,level);
            const saved=bench.roster.find(a=>a.id===level.id);
            if(saved&&!duel.roster.some(c=>c.id===level.id)){
                if(saved.returning||saved.recording||duel.started||duel.opening||duel.mode&&duel.mode!=='team')return false;
                const config=contextConfig(level.id);if(!config)return false;
                // Keep the seat actor until the existing walk-off animation completes.
                if(duel.mode!=='team'&&!level.training){const at=controlled.feet.clone(),h=controlled.heading;duel.configure('team');duel.setTeamSize(level.size??2);contextChanged();controlled.placeActor(at,h);}
                else if(level.size&&!duel.setTeamSize(level.size))return false;
                const ok=bench.returnPlayer(level.id,(point,heading,energy)=>{
                    if(duel.started||duel.opening||gameState||controlled?.seated)return false;
                    ambientGuests.set(level.id,config);
                    const ok=joinContext({...level,size:null},point,heading,energy);
                    if(!ok)ambientGuests.delete(level.id);
                    return ok;
                });
                contextChanged();return ok;
            }
            return joinContext(level);
        }
        if(mode==='dismiss'||mode==='dismiss-all'){
            const ids=mode==='dismiss'?[Number(level)]:[...new Set([...duel.activeBots().map(p=>p.id),...ambientGuests.keys(),...lockerGuests.keys(),...bench.roster.map(a=>a.id)])];
            if(ids.some(id=>bench.recorderId===id))return false;
            let ok=true;for(const id of ids)if(!departures.has(id)&&!dismissBot(id))ok=false;
            controller?.benchChanged();options.request();return ok;
        }
        if(departures.has(2)&&['partner','full','defense'].includes(mode))return false;
        if(departures.size&&duel.mode!=='team'&&['roster-open','team'].includes(mode))return false;
        if(mode==='my-team')return selectRealTeam(level);
        if(mode==='reserve-swap'){
            const incoming=reserveMembers().find(p=>p.memberId===level.incoming),old=duel.roster.find(p=>p.id===level.outgoing&&p.team==='own');
            const player=old&&players[old.id-1];
            if(!incoming||!old||!player||!player.parked||player.carrying||player.arriving||duel.opening||duel.inbound||duel.isRemote(old.id)||substitution)return false;
            if(!duel.addBot({...incoming,id:old.id}))return false;
            player.setEnergy(100);modeKey=null;setLive(null);controller?.benchChanged();options.request();return true;
        }
        if(mode==='roster-open'){
            if(duel.mode!=='team'){duel.configure('team');duel.setTeamSize(3);balls[0].resetLocal(true);players[0].park(false);setLive(null);}
            return true;
        }
        if(mode==='team-size'){if(!duel.setTeamSize(level))return false;setLive(null);return true;}
        if(mode==='team-training'){const alreadyTraining=duel.training;if(!duel.startTraining())return false;if(!alreadyTraining)for(const p of duel.activeBots())p.interruptWarmup();setLive(null);controller?.benchChanged();options.request();return true;}
        if(mode==='team-random'){
            const old=new Set(duel.roster.map(c=>c.id));
            if(duel.roster.length+bench.roster.filter(a=>!duel.roster.some(c=>c.id===a.id)).length>=15)return false;
            const excluded=[...bench.roster.map(a=>a.id),...departures.keys(),...ambientGuests.keys(),...lockerGuests.keys()];
            if(chosenTeam&&!duel.started&&!duel.opening){
                for(const member of reserveMembers()){
                    if(duel.roster.filter(c=>c.team==='own').length>=duel.teamSize-1)break;
                    if(!duel.addBot(member,excluded))break;
                }
            }
            const reused=new Set();
            if(bench.lockerRooms.length){
                for(const side of ['own','rival']){
                    const capacity=duel.teamSize-(side==='own'?1:0);
                    while(duel.roster.filter(c=>c.team===side).length<capacity){
                        const entry=[...ambientGuests].find(([id])=>!reused.has(id));
                        if(entry){const [id,c]=entry,p=players[id-1],point=p.feet.clone(),heading=p.heading,energy=p.energy;if(!duel.addBot({...c,id,team:side}))break;ambientGuests.delete(id);contextChanged();p.placeActor(point,heading);p.setEnergy(energy);p.beginWarmup();reused.add(id);continue;}
                        const g=[...lockerGuests.values()].find(g=>!g.pending&&!reused.has(g.config.id));
                        if(!g||!summonLocker(g.config.id,{team:side}))break;reused.add(g.config.id);
                    }
                }
            }
            if(!duel.randomRoster(excluded))return false;
            for(const config of duel.roster)if(!lockerGuests.get(config.id)?.pending)bench.remove(config.id);
            setLive(null);
            duel.roster.filter(c=>!old.has(c.id)&&!reused.has(c.id)).forEach((c,i)=>players[c.id-1].beginArrival(i,c.appearance?.gender??c.gender??'male'));
            controller?.benchChanged();return true;
        }
        if(mode==='team-start'){
            if(Array.isArray(level)){
                const keep=new Set(level);
                if(keep.size!==duel.teamSize*2-1||duel.roster.filter(c=>keep.has(c.id)&&c.team==='own').length!==duel.teamSize-1||[...keep].some(id=>!duel.roster.some(c=>c.id===id)||players[id-1].arriving))return false;
                for(const c of duel.roster.filter(c=>!keep.has(c.id))){
                    if(!sendToBench(players[c.id-1],true)){setLive(null);controller?.benchChanged();return false;}
                    duel.removeBot(c.id);
                }
                modeKey=null;setLive(null);
            }
            if((duel.training||controlled.spareBall)&&duel.roster.length===duel.teamSize*2-1&&duel.roster.filter(c=>c.team==='own').length===duel.teamSize-1&&!controlled.seated&&!duel.roster.some(c=>players[c.id-1].arriving)){
                for(const p of players){p.park(true);p.setSpare(false);}
                players[0].placeBall(controlled.feet.clone().add(new THREE.Vector3(.55,.12,0)));
                players[6].placeBall(null,true);
            }
            if(duel.startMatch()){setLive(null);controller?.benchChanged();options.request();}
            return duel.opening!==null;
        }
        if(mode==='bot-name'){
            const old=contextConfig(level.id),name=duel.setName(level.id,level.name,old?.gender);
            if(name){if(ambientGuests.has(level.id))ambientGuests.set(level.id,{...old,name});if(lockerGuests.has(level.id))lockerGuests.get(level.id).config={...old,name};bench.setName(level.id,name);controller?.benchChanged();}
            return !!name;
        }
        if(mode==='number'){
            if(players[0].numberLocked)return false;
            const result=duel.setNumber(1,level);
            if(result){players[0].setNumber(result);controller?.benchChanged();options.request();}
            return !!result;
        }
        if(mode==='bench-pass'){
            const point=bench.target(level);
            if(!point||!controlled.carrying||duel.checking)return;
            const delta=point.clone().sub(controlled.feet).setY(0),distance=delta.length();
            if(distance>.65)controlled.pass(delta.normalize(),THREE.MathUtils.clamp((distance/1.05-5.5)/10,.48,1),distance);
            return;
        }
        if(mode==='bench-substitute'){
            const {incoming,outgoing}=level;
            if(!duel.started||substitution||incoming===outgoing||duel.isRemote(outgoing))return false;
            const saved=bench.roster.find(a=>a.id===incoming),old=duel.roster.find(c=>c.id===outgoing);
            if(!saved||saved.returning||!old||saved.config?.teamConfig?.team!==old.team||players[outgoing-1].arriving)return false;
            if(!sendToBench(players[outgoing-1],true))return false;
            substitution={incoming,outgoing};duel.setPaused(true);duel.removeBot(outgoing);modeKey=null;setLive(null);
            for(const p of duel.activeBots())if(!p.energyResting&&!p.carrying&&!p.arriving)p.beginWarmup();
            const ok=bench.returnPlayer(incoming,(point,heading,energy)=>{
                if(!duel.addBot(saved.config.teamConfig)){substitution=null;duel.setPaused(false);return false;}
                modeKey=null;setLive(null);
                const p=players[incoming-1];p.feet.copy(point);p.setEnergy(energy??saved.energy??100);p.guard(point,point.clone().add(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading))),0);p.beginWarmup();
                controller?.benchChanged();options.request();return true;
            });
            if(!ok){substitution=null;duel.setPaused(false);return false;}
            controller?.benchChanged();options.request();return true;
        }
        if(mode==='bench-single'){
            if(duel.mode==='team')return bot('team-remove',level);
            if(level===2&&duel.mode)return bot(null);
            return false;
        }
        if(mode==='bench-return'){
            if(lockerGuests.has(level))return summonLocker(level);
            if(temporaryRest?.id===level)return returnRestingBot();
            const saved=bench.roster.find(a=>a.id===level);
            if(!saved||saved.returning||saved.recording)return false;
            const config=saved.config;
            if(duel.mode&&duel.mode!==config.mode)return false;
            const returning=bench.returnPlayer(level,(point,heading,energy)=>{
                if(duel.mode&&duel.mode!==config.mode)return false;
                if(config.mode==='team'){
                    if(duel.mode!=='team'){duel.configure('team');duel.setTeamSize(config.teamSize??2);balls[0].resetLocal(true);players[0].park(false);}
                    if(!duel.addBot(config.teamConfig))return false;
                }else duel.configure(config.mode,config.level);
                setLive(null);
                const player=players[level-1];player.feet.copy(point);player.setEnergy(energy??saved.energy??100);
                if(!duel.started&&!duel.opening)player.beginWarmup();
                player.guard(point,point.clone().add(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading))),0);
                controller?.benchChanged();options.request();return true;
            });
            controller?.benchChanged();options.request();return returning;
        }
        if(mode==='team-end'){
            if(!duel.finishMatch())return false;
            substitution=null;restStarted=false;
            bench.releaseHeldBalls();
            for(const p of players)p.finishActivity();
            players[0].placeBall();players[6].placeBall(null,true);
            setLive(null);controller?.benchChanged();options.request();return true;
        }
        if(mode==='team-name')return duel.setTeamName(level.side,level.name);
        if(mode==='team-timeout'){
            const ok=duel.requestTimeout('own');
            if(ok){controller?.benchChanged();options.request();}
            return ok;
        }
        if(mode==='team-bench-all'){
            if(duel.mode!=='team')return false;
            let ok=true;
            for(const p of [...duel.activeBots()]){
                if(!sendToBench(p,true)){ok=false;continue;}
                if(!duel.removeBot(p.id)){bench.remove(p.id);ok=false;}
            }
            if(temporaryRest){duel.removeBot(temporaryRest.id);temporaryRest=null;restStarted=false;}
            setLive(null);controller?.benchChanged();options.request();return ok;
        }
        if(mode==='team-add'){
            const existing=new Set(duel.roster.map(c=>c.id));
            if(!level.id&&duel.roster.length+bench.roster.filter(a=>!duel.roster.some(c=>c.id===a.id)).length>=15)return false;
            if(!duel.addBot(level,[...bench.roster.map(a=>a.id),...departures.keys(),...ambientGuests.keys(),...lockerGuests.keys()]))return false;
            const id=level.id??duel.roster.find(c=>!existing.has(c.id))?.id;
            bench.remove(id);
            setLive(null);if(!existing.has(id))players[id-1].beginArrival(duel.roster.filter(c=>c.id!==id&&players[c.id-1].arriving).length,level.appearance?.gender??level.gender??'male');
            controller?.benchChanged();return true;
        }else if(mode==='team-remove'){
            if(temporaryRest?.id===level){temporaryRest=null;duel.removeBot(level);setLive(null);controller?.benchChanged();return true;}
            const p=players[level-1];if(!duel.roster.some(c=>c.id===level)||!sendToBench(p,true))return false;
            if(!duel.removeBot(level)){bench.remove(level);return false;}
        }else{
            if(!mode&&previousMode)duel.activeBots().forEach(p=>sendToBench(p));
            if(temporaryRest&&mode!==previousMode){bench.remove(temporaryRest.id);temporaryRest=null;restStarted=false;}
            const starting=mode==='team'&&previousMode!=='team';
            duel.configure(mode,level);
            if(starting)duel.setTeamSize([1,2,3,5].includes(level)?level:2);
            if(starting){balls[0].resetLocal(true);players[0].park(false);}
            if(mode&&mode!=='partner'&&previousMode==='partner'){balls[0].resetLocal(false);players[0].park(false);players[1].park(true);}
            if(mode&&mode!=='team')bench.remove(2);
            if(previousMode&&!mode){players[1].park(false);balls[1].resetLocal(false);}
        }
        setLive(null);controller?.benchChanged();return true;
    };
    function action(type,dir,pitch,quality,strength,aimPoint=null){
        if(!controlled)return;
        controller?.collapseForPlay();
        if(gameState?.remoteControl){
            controller?.guestAction(type,dir,pitch,quality,strength);return;
        }
        return performAction(controlled,type,dir,pitch,quality,strength,aimPoint);
    }
    function performAction(actor,type,dir,pitch,quality,strength,aimPoint=null){
        if(!actor||actor.arriving||duel.timeout&&!gameState)return;
        actor.interruptWarmup?.();
        if(duel.inbound&&!actor.spareBall&&['shot','drive-start','stepBack','fakePass','feint','steal','block'].includes(type))return;
        if(duel.paused&&!gameState&&!actor.spareBall&&!["jump","rest","seat","defend","pass","behindPass","directedBehindPass"].includes(type))return;
        if(type==='seat'){
            if(gameState||actor!==players[0])return;
            if(actor.seated)actor.standUp(()=>bench.releaseSeat());
            else{
                const seat=bench.reserveSeat(actor);
                if(seat&&!actor.sitOn(seat,()=>bench.releaseSeat()))bench.releaseSeat();
            }
            return;
        }
        if(type==='rest'){actor.toggleRest();return;}
        if(actor.seated)return;
        if(type==='requestPass'){
            actor.signalPass(!!quality&&!actor.carrying);
            if(independentFree()&&!duel.training&&actor===controlled)independent.requestPass(!!quality);
            else if(!gameState)duel.requestPass(!!quality,actor);
            return;
        }
        if(type==='push'){if(!actor.carrying&&dir?.lengthSq())actor.beginShove(dir,strength);return;}
        if(type==='jump'){
            if(actor.jump()&&players.some(p=>p.caughtInNet&&Math.hypot(p.ball.x-actor.feet.x,p.ball.z-actor.feet.z)<1.15))actor.raiseHands();
            return;
        }
        if(type==='fakePass'){actor.fakePass(quality===1?1:-1);return;}
        if(type==='directedBehindPass'){
            if(gameState||duel.checking&&!actor.spareBall||!actor.carrying)return;
            const side=behindSide(actor),teamOnly=duel.mode==='team'&&!duel.training&&duel.started;
            if(!teamOnly&&!duel.training&&duel.mode&&duel.mode!=='team'&&duel.mode!=='partner')return;
            const receiver=selectBehindReceiver(actor,players,side,{teamOnly,teamOf:p=>duel.teamOf(p)});
            actor.directedBehindPass(receiver);return;
        }
        if(type==='feint'){if([2,-2,3,-3,4,-4].includes(quality))actor.feint(quality);return;}
        if(type==='stepBack'){if(dir?.lengthSq())actor.stepBack(dir,quality==null?null:THREE.MathUtils.clamp(quality,0,1));return;}
        if(type==='drive-start')return actor.beginRunningFinish?.(0)??false;
        if(type==='shot'){if(dir?.lengthSq())actor.shoot(dir,pitch??0,quality==null?null:THREE.MathUtils.clamp(quality,0,1),strength);return;}
        if(type==='pass'||type==='behindPass'){
            if(!dir?.lengthSq())return;
            const behind=type==='behindPass';
            if(actor.spareBall)actor.pass(dir,strength,null,pitch,false,behind,aimPoint);
            else if(duel.checking)duel.sendCheck(actor);
            else if(!behind&&!gameState&&!duel.inbound&&(strength??0)<=.70&&pitch==null&&duel.tryLob(actor,dir)){}
            else actor.pass(dir,strength,null,pitch,false,behind,aimPoint);
            return;
        }
        if(type==='defend'){
            const rivals=players.filter(p=>p!==actor&&p.visible&&(duel.mode!=='team'||duel.training||duel.teamOf(p)!==duel.teamOf(actor))&&(p.carrying||p.airborne||p.preparing));
            const distance=p=>actor.feet.distanceToSquared(p.feet);
            const nearest=rivals.sort((a,b)=>distance(a)-distance(b))[0];
            if(!nearest)return;
            type=nearest.preparing||nearest.airborne||nearest.lift>.05?'block':'steal';
        }
        if(actor.carrying)return;
        if(type==='block'){
            if(quality===1){
                const facing=new THREE.Vector3(Math.sin(actor.heading),0,Math.cos(actor.heading));
                const target=players.some(p=>p!==actor&&p.visible&&(duel.mode!=='team'||duel.teamOf(p)!==duel.teamOf(actor))&&(p.preparing||p.airborne||p.carrying)&&p.feet.distanceTo(actor.feet)<3&&p.feet.clone().sub(actor.feet).setY(0).normalize().dot(facing)>.25);
                if(!target)return;
            }
            actor.block();
        }
        else if(type==='steal'&&players.some(p=>p!==actor&&p.visible&&(duel.mode!=='team'||duel.teamOf(p)!==duel.teamOf(actor))&&p.carrying&&p.feet.distanceTo(actor.feet)<=actor.reachRadius)&&actor.reach())duel.steal(actor);
    }
    function setHosted(members){
        const next=new Map(members.map(p=>[p.ballId,p.membership]));
        let changed=next.size!==hostedMembers.size;
        for(const [id,membership] of hostedMembers){
            if(next.get(id)===membership)continue;
            changed=true;remoteCommands.delete(id);
            const p=players[id-1];p?.stop();p?.gather(-1);p?.signalPass(false);duel.requestPass(false,p);
        }
        for(const [id,membership] of next)if(hostedMembers.get(id)!==membership)changed=true;
        if(!changed)return;
        hostedMembers.clear();for(const [id,membership] of next)hostedMembers.set(id,membership);
        duel.setRemotePlayers([...hostedMembers.keys()]);
        modeKey=null;options.request();
    }
    function receiveControl(packet){
        if(hostedMembers.get(packet.ballId)!==packet.membership)return;
        const previous=remoteCommands.get(packet.ballId);
        if(previous&&packet.sequence<=previous.sequence)return;
        remoteCommands.set(packet.ballId,{...packet,at:performance.now(),stopped:false,actions:[...(previous?.actions??[]),...(packet.actions??[])].slice(-16),previousCall:previous?.previousCall??false});
        options.request();
    }
    const inputVector=a=>new THREE.Vector3(Number(a?.[0])||0,0,Number(a?.[1])||0).clampLength(0,1);
    function applyRemoteControls(dt){
        let active=false;
        for(const [id,state] of remoteCommands){
            const p=players[id-1];if(!p||!hostedMembers.has(id))continue;
            if(performance.now()-state.at>700){
                if(!state.stopped){state.stopped=true;p.stop();p.gather(-1);p.signalPass(false);duel.requestPass(false,p);}
                state.actions=[];state.previousCall=false;continue;
            }
            const dir=inputVector(state.heading);
            if(!dir.lengthSq())dir.set(Math.sin(p.heading),0,Math.cos(p.heading));
            const motion=inputVector(state.motion);
            p.steer(motion,dir.normalize(),dt,!!state.walk);
            if(state.gather>=0&&p.carrying&&!p.locked)p.gather(state.gather);
            else p.gather(-1);
            if(state.previousCall!==state.call){performAction(p,'requestPass',null,null,state.call);state.previousCall=state.call;}
            for(const a of state.actions.splice(0)){
                const aim=inputVector(a.dir);
                performAction(p,a.type,aim.lengthSq()?aim.normalize():dir,a.pitch,a.quality,a.strength??undefined);
            }
            if(motion.lengthSq()||state.gather>=0||state.call)active=true;
        }
        return active;
    }
    function remoteViewPlayer(id){
        if(!id){guestProxy=guestProxyId=null;return null;}
        if(guestProxyId===id)return guestProxy;
        const actual=players[id-1];if(!actual)return null;
        guestProxyId=id;
        guestProxy=new Proxy(actual,{get(target,key){
            if(key==='steer')return (motion,dir,dt,walk)=>controller?.guestMove(motion,dir,walk);
            if(key==='stop')return ()=>controller?.guestStop();
            if(key==='gather')return value=>controller?.guestGather(value);
            if(key==='signalPass')return value=>controller?.guestCall(value);
            if(key==='feint')return kind=>controller?.guestAction('feint',null,null,kind);
            if(key==='overheadMove')return ()=>{};
            const value=Reflect.get(target,key,target);return typeof value==='function'?value.bind(target):value;
        }});
        return guestProxy;
    }
    let trainingActive=false,spareMode=false,ballLayout=null,wasExpanded=false;
    function setLive(state){
        const previous=gameState;gameState=state;if(!layoutReady)return;
        const wasTraining=trainingActive;
        const expanded=options.root?.classList.contains('is-expanded')&&isCourtGameActive();
        const entering=expanded&&!wasExpanded;wasExpanded=expanded;
        const own=state?.ownBall;
        if(!expanded||state||duel.mode&&duel.mode!=='team')ambientGuests.clear();
        if(!expanded||state)lockerGuests.clear();
        if(entering&&!state&&!duel.mode&&!hostedMembers.size){
            const placements=visibility&&bench.lockerRooms.length?allocateLockerGuests(bench.lockerRooms):Array.from({length:1+Math.floor(Math.random()*3)},(_,i)=>({id:8+i,gender:Math.random()<.35?'female':'male',roomKey:null}));
            const nextLook=warmupLooks();
            for(const {id,gender,roomKey} of placements){
                const {height,body,weight}=randomBotBuild(gender);
                const config={id,gender,team:'own',level:Math.random()<.5?3:4,height,
                    weight,jump:guestJump(height,gender),body,
                    name:duel.setName(id,'',gender),number:duel.numberFor(id),...nextLook(gender)};
                if(roomKey)lockerGuests.set(id,{config,roomKey,saved:null,pending:false});else ambientGuests.set(id,config);
            }
        }
        if(expanded&&!state&&!teamsLoaded&&!teamLoading)loadTeams();
        if(duel.mode&&(state||!expanded))duel.configure(null);
        if(state||!expanded){teamRevision++;departures.clear();controlled?.cancelSeat();bench.clear();temporaryRest=null;restStarted=false;substitution=null;duel.setPaused(false);}
        bench.setLocal(expanded&&!state);
        const key=JSON.stringify([expanded,state?.id,own,state?.remoteControl,state?.hosted,state?.capacity,state?.players.map(p=>[p.ballId,p.membership,p.build,p.actor,p.parked,p.striped,p.number]),duel.mode,duel.teamSize,duel.training,duel.roster,[...ambientGuests]]);
        if(key===modeKey)return;modeKey=key;
        trainingActive=!!expanded&&!state&&(!duel.mode||duel.mode==='partner'||duel.training);
        if(trainingActive&&!wasTraining){
            for(const b of balls.slice(0,2)){b.player.park(false);b.resetLocal(false);b.player.resetTrainingMap();}
        }
        const nextSpare=!!expanded&&!state&&!!duel.mode&&duel.mode!=='partner'&&!duel.training;
        // Free and joint practice share the same two live balls and actor slots.
        const layout=!expanded||state?null:duel.training?'ambient-practice':duel.mode==='team'?'team':nextSpare?'duel':duel.mode==='partner'?'practice':'ambient-practice';
        if(layout!==ballLayout){
            ballLayout=layout;independent.reset();
            for(const p of players){p.clearPracticeTarget();p.setSpare(false);p.setIndependentReserve(false);p.resetTrainingMap();}
            if(layout){
                const second=nextSpare?6:1;
                // Keep exactly two physical balls, regardless of roster size.
                for(let i=0;i<balls.length;i++){
                    if(i===0||i===second){balls[i].resetLocal(false);players[i].park(false);}
                    else players[i].park(true);
                }
                players[second].setSpare(nextSpare);
                if(layout==='ambient-practice')players[second].setIndependentReserve(true);
            }
        }
        if(layout==='ambient-practice'){
            for(const p of players.slice(7))if(!ambientGuests.has(p.id)&&!duel.isBot(p.id)&&!p.parked&&p.sceneVisible){
                const neutral=players[1].parked?players[1]:players[0].parked?players[0]:null;
                if(neutral)p.dropBallTo(neutral);
            }
        }
        spareMode=nextSpare;
        selected=-1;pendingCross=null;
        controlled=expanded?(state?.remoteControl?remoteViewPlayer(state.remoteControl):state?players[own-1]:players[0]):null;
        if(!state?.remoteControl)remoteViewPlayer(null);
        if(options.root?.dataset.courtLocalExperiment!=='1'&&controlled&&local?.appearance&&!previous&&!state)refreshAppearance();
        if(entering&&!state)controlled?.spawnAtEntrance();
        view?.assign(controlled,!!state?.remoteControl);
        players.forEach(p=>{if(state||p.parked)p.shareMap((duel.isBot(p.id)||hostedMembers.has(p.id))&&duel.mode!=='partner'?players[0]:null);});
        balls.forEach((ball,index)=>{
            const id=index+1,member=state?.players.find(p=>p.ballId===id);
            if(expanded&&!state&&departures.get(id)?.walking){
                ball.setMode(true,true);return;
            }
            const visible=state?!!member:expanded&&(index===0||trainingActive&&index===1||spareMode&&id===7||duel.isBot(id)||ambientGuests.has(id)||hostedMembers.has(id));
            const control=visible&&expanded&&(!state||own===id);
            if(!state&&(previous||!expanded))ball.resetLocal(!!previous);
            const actor=index!==6&&(state?!!member&&(member.actor??true):index===0||(duel.isBot(id)||ambientGuests.has(id)||hostedMembers.has(id))&&!duel.isResting(id));
            const owner=(control&&!state&&index===0)||member?.own;
            const config=duel.roster.find(p=>p.id===id)??ambientGuests.get(id);
            const build=config?botBuild(config):owner?local?.build:member?.build;
            const look=owner?appearance:config?botAppearance(config,appearance):!state&&duel.isBot(id)?practiceBot:null;
            ball.player.setActor(actor);ball.player.configure(build,look);ball.setPlaybackDelay(state?.hosted?180:420);
            if(actor&&!state)ball.player.setNumber(duel.numberFor(id));
            if(state?.activity&&member){
                ball.player.park(!!member.parked,true);
                ball.player.shareMap(players[member.striped?1:0]);
                if(actor)ball.player.setNumber(member.number);
            }else if(layout!=='ambient-practice'){
                if(ambientGuests.has(id))ball.player.park(true);
                else if(visible&&(state||!duel.mode||duel.mode==='partner'))ball.player.park(false);
            }
            ball.setMode(control,visible);
        });
        if(entering&&!state){
            for(const [id,config] of [...ambientGuests]){
                const p=players[id-1];
                p.spawnWarmup(id-8);
                if(!bench.lockerRooms.length&&bench.hasFreeSeat&&Math.random()<.5&&bench.send(p,botBuild(config),botAppearance(config,appearance),{mode:'team',teamSize:2,teamConfig:config,name:config.name,reserve:true,ambient:true,autoReturn:18+Math.random()*17})){
                    ambientGuests.delete(id);p.setActor(false);balls[id-1].setMode(false,false);
                }
            }
            controller?.benchChanged();
        }
        panel?.setLive(state,expanded);
    }
    if(options.courtId&&!options.replayOnly){
        if(options.players?.[0]?.teamName)duel.setTeamName('own',options.players[0].teamName);
        let attentionId=null;
        view=createCourtView({...options,viewerGender:()=>local?.appearance?.gender??local?.gender,onDecision:()=>statistic.typeAnswer(),onGameplay:()=>controller?.collapseForPlay(),
            toggleMenu:()=>controller?.toggleMenu(),closeMenu:()=>controller?.closeMenu(),menuOpen:()=>!!controller?.menuOpen,
            getLeaflets:()=>!gameState&&!duel.mode&&!replay?leaflets:[],
            attention:(id,point)=>{if(point){const viewer=controlled??players[0];point=point.clone();point.y=(viewer.feet?.y??0)+(viewer.height??1.85)*.92+(viewer.lift??0);}statistic.attention(id,point);if(attentionId!==id&&attentionId!=null)players[attentionId-1]?.contextAttention(null);attentionId=id;if(id!=null)players[id-1]?.contextAttention(point);bench.attention(id,point);}
        },action,()=>gameState||duel.started||duel.opening?[]:[
            ...players.filter(p=>ambientGuests.has(p.id)?p.visible&&!p.leaving&&!p.arriving:!duel.training&&p.contextIdle&&duel.isBot(p.id)),...bench.pickActors(),...(!duel.training&&statistic.target?[statistic.target]:[])
        ],id=>controller?.botMenu(id),players);
        controller=createCourtLive({...options,bot,duel,contextConfig,onMenuOpen:()=>view?.suspend(),viewer:options.players?.[0]??null,balls,setLive,teamPicker,photos:()=>bench.photos,lockerRoster,benchRoster:()=>bench.roster,benchCanPass:()=>!!controlled?.carrying&&!duel.checking,restingFrames:()=>bench.frames(),setHosted,receiveControl,setReplay,resetForGame,captureScene,startRecorder:id=>bench.startRecording(id),stopRecorder:()=>bench.stopRecording(),recorderId:()=>bench.recorderId});
        setLive(null);
    }

    const contactNormal=new THREE.Vector3(),simulationClock=createSimulationClock();
    let decisionDebt=0,perfCounters={actorSteps:0,actorCalls:0,ballCalls:0};
    function collideBalls(){return collideLocalBalls(balls,contactNormal,R);}
    function advanceLocal(dt,viewport){
        const result=advanceLocalBalls(balls,simulationClock,dt,viewport,collideBalls,slice=>!guest.locked&&view?.stepInput(slice/1000),options.diagnostics);
        perfCounters=result.counts;return result.active;
    }
    // The target's owner alone applies the impulse and publishes the resulting
    // motion through the existing frame stream. No cross-owner state writes,
    // extra HTTP commands or competing simulations of the same ball.
    function collideOnline(target,before){
        const after=target?.stationaryBody();
        if(!before||!after)return false;
        for(const source of balls){
            if(source===target)continue;
            const sweep=source.remoteSweep();
            if(!sweep)continue;
            const relative=before.position.clone().sub(sweep.from);
            const travel=after.position.clone().sub(before.position).sub(sweep.to.clone().sub(sweep.from));
            const aa=travel.lengthSq(),bb=relative.dot(travel),cc=relative.lengthSq()-4*R*R;
            if(aa<1e-10||bb>=0)continue;
            const discriminant=bb*bb-aa*cc;
            if(discriminant<0)continue;
            const t=cc<=0?0:(-bb-Math.sqrt(discriminant))/aa;
            if(t<0||t>1)continue;
            contactNormal.copy(relative).addScaledVector(travel,t);
            if(contactNormal.lengthSq()<1e-10)continue;
            contactNormal.normalize();
            const incoming=before.velocity.clone().lerp(after.velocity,t);
            const approach=sweep.velocity.dot(contactNormal)-incoming.dot(contactNormal);
            if(approach<=.15)continue;
            const impulse=contactNormal.clone().multiplyScalar(Math.min(18,approach*(1+.78)/2));
            target.receiveImpact(impulse,incoming);
            source.consumeRemoteImpact();
            return true;
        }
        return false;
    }
    return {
        rebuild:(...args)=>{controlled?.cancelSeat();balls.forEach(ball=>ball.rebuild(...args));bench.rebuild(...args);statistic.rebuild(...args);leaflets=args[1].children.find(o=>o.name==='court-information-table')?.courtLeaflets??[];for(const g of lockerGuests.values())g.tried=false;view?.rebuild(args[0]);if(!layoutReady){layoutReady=true;modeKey=null;if(!options.replayOnly)setLive(gameState);}},
        get perspective(){return !!(replay&&replayPhone)||!!controlled?.entering||!!view?.mode;},
        get viewerFeet(){return controlled?.feet;},observeLockers,
        syncGameView(){view?.syncHash();},
        setFaceMode(mode){
            const enabled=mode!=='eco';
            if(faceMode.enabled===enabled)return;
            faceMode.enabled=enabled;
            for(const refresh of faceMode.listeners)refresh();
        },
        scoreboardState(){
            if(replay){const frame=replay.frames[replayIndex];return {own:frame?.score?.[0]??0,rival:frame?.score?.[1]??0,mode:'ПОВТОР'};}
            if(gameState?.match)return {own:gameState.match.score?.[0]??0,rival:gameState.match.score?.[1]??0,mode:'ИГРА'};
            if(duel.mode==='team')return {own:duel.teamScore.own,rival:duel.teamScore.rival,mode:duel.training?'ТРЕНИРОВКА':duel.started?'ИГРА':'СОСТАВ'};
            return {own:balls[0].score(),rival:duel.mode&&duel.mode!=='partner'?balls[1].score():0,mode:duel.mode&&duel.mode!=='partner'?'ИГРА':'ТРЕНИРОВКА'};
        },
        get assetsLoading(){return (options.root?.dataset.courtLocalExperiment==='1'&&teamLoading)||players.some(p=>p.assetsLoading)||bench.assetsLoading||statistic.assetsLoading;},
        doorBlocked(pivot,angle){
            const d=pivot.userData.doorLeaf;
            const distance=(point,rotation)=>{
                const x=point.x*Math.cos(rotation)-point.z*Math.sin(rotation);
                const z=point.x*Math.sin(rotation)+point.z*Math.cos(rotation);
                return Math.hypot(x-THREE.MathUtils.clamp(x,0,d.width),z-THREE.MathUtils.clamp(z,-d.thickness/2,d.thickness/2));
            };
            for(const p of [...players,...bench.collisionActors()]){
                if(!p.visible||p.lift>d.height)continue;
                const point=pivot.parent.worldToLocal(p.feet.clone()).sub(pivot.position);
                const old=distance(point,pivot.rotation.y);
                // Sweep the leaf, not just its final position (also reduced motion).
                const slices=Math.max(1,Math.ceil(Math.abs(angle-pivot.rotation.y)/.055));
                for(let i=1;i<=slices;i++){
                    const gap=distance(point,THREE.MathUtils.lerp(pivot.rotation.y,angle,i/slices));
                    if(gap<.28&&gap<old-.001)return true;
                }
            }
            return false;
        },
        camera:(width,height)=>replay&&replayPhone?replayLens:view?.frame(width,height),
        setReplay,replaySeek,replayPause(value){replayPaused=!!value;options.request();},get replayTime(){return replayTime;},get replayPaused(){return replayPaused;},
        get replayPhone(){return !!replay&&replayPhone;},
        present(camera,graphics){visibility?.present(camera,graphics);},
        preparePhoto(camera){return visibility?.preparePhoto(camera)??(()=>{});},
        update:(dt,viewport)=>{
            visibility?.beginFrame();
            if(replay)return replayFrame(dt,viewport);
            if(options.replayOnly)return false;
            const diag=options.diagnostics;
            const seconds=Math.min(.1,dt/1000);
            let mark=diag?.begin()??null;
            let active=!guest.locked&&view?.tick(seconds,!!gameState?.remoteControl||!!duel.mode&&duel.mode!=='partner'&&players.some(p=>p!==controlled&&p.visible&&(duel.mode!=='team'||duel.teamOf(p)!=='own')&&(p.carrying||p.airborne)),!!gameState?.remoteControl||!gameState&&(duel.canRequestPass||independentFree()&&[...ambientGuests.keys()].some(id=>players[id-1]?.carrying)),!gameState&&controlled?(controlled.seated?'stand':bench.nearSeat(controlled)?'sit':null):null,!!duel.timeout,!gameState)||false;
            // Do not exchange the reserve back while the human is approaching
            // it, picking it up, or preparing a throw. Only return a spent
            // ball to its neutral slot when it is on the floor and out of reach.
            if(spareMode&&!duel.timeout&&!duel.training&&controlled?.spareBall&&controlled.loose&&!controlled.locked&&!controlled.jumping&&controlled.ball.distanceTo(controlled.feet)>1.65){
                const extra=players[6];
                if(extra&&!controlled.parked)controlled.exchangeSpare(extra);
            }
            if(hostedMembers.size&&applyRemoteControls(seconds))active=true;
            if(!duel.paused&&!duel.timeout)updateTemporaryRest(seconds);
            if(controlled&&!gameState&&!duel.started&&!duel.opening&&!duel.timeout&&!guest.locked){
                for(const a of bench.roster){
                    if(!a.config?.autoReturn||!a.resting||a.recording||a.holding||a.returning||a.phoneCall)continue;
                    a.config.autoReturn-=seconds;
                    if(a.config.autoReturn<=0)a.config.autoReturn=bot('context-warmup',a.id)?0:2;
                }
            }
            if(!duel.timeout&&(duel.opening||duel.started&&!duel.paused))
                for(const p of duel.activeBots())if(p.warming)p.interruptWarmup();
            if(substitution&&duel.roster.some(c=>c.id===substitution.incoming)&&!players[substitution.incoming-1].arriving){substitution=null;duel.setPaused(false);controller?.benchChanged();}
            diag?.end('inputAndRulesMs',mark);mark=diag?.begin()??null;
            if(!substitution&&(!bench.hasBall||duel.mode==='team'||duel.mode==='partner'&&players[1]?.carrying)&&(duel.timeout||!controlled?.seated||duel.mode==='partner'||duel.mode==='team'&&duel.activeBots().some(p=>duel.teamOf(p)==='own'))){
                decisionDebt=Math.min(.1,decisionDebt+seconds);
                const critical=!!gameState||duel.mode!=='team'||duel.timeout||duel.opening||duel.inbound||duel.checking||duel.training||duel.paused||!duel.started||
                    players.some(p=>p.visible&&(p.jumping||p.airborne||p.longPassPending||p.locked))||!players.some(p=>p.visible&&p.carrying&&!p.spareBall);
                if(critical||decisionDebt>=1/15-1e-6){
                    const elapsed=decisionDebt;decisionDebt=0;if(duel.update(elapsed))active=true;
                }else if(duel.mode)active=true;
            }else decisionDebt=0;
            if(independentFree()){
                if(independent.update(seconds,[...ambientGuests.keys()].map(id=>players[id-1]),players))active=true;
            }else independent.reset();
            if(!duel.timeout)for(const p of players)if(p.visible&&!p.leaving&&p.updateReaction(seconds))active=true;
            diag?.end('tacticsAndReactionsMs',mark);mark=diag?.begin()??null;
            recoverNet(seconds);
            if(guest.update(seconds))active=true;
            if(statistic.update(seconds,!gameState&&!options.replayOnly&&!!controlled&&!!options.root?.classList.contains('is-expanded')))active=true;
            if(bench.update(seconds,controlled?.feet??players[0].feet,players,p=>!gameState&&(!duel.mode||duel.mode==='partner'||p.spareBall),id=>id===1?(options.players?.[0]?.name||'Игрок'):duel.nameFor(id)))active=true;
            diag?.end('spectatorsMs',mark);mark=diag?.begin()??null;
            const key=JSON.stringify([bench.roster.map(a=>[a.id,a.returning,a.seated,a.standing,a.holding]),!!controlled?.carrying,duel.checking,duel.started,duel.opening,duel.timeout?.side??null]);
            if(key!==benchKey){benchKey=key;controller?.benchChanged();}
            diag?.end('benchUiMs',mark);
            const own=gameState?.ownBall?balls[gameState.ownBall-1]:null;
            const before=own?.stationaryBody();
            if(!gameState){if(advanceLocal(dt,viewport))active=true;}
            else{simulationClock.reset();perfCounters={actorSteps:0,actorCalls:0,ballCalls:0};for(const ball of balls)if(ball.update(dt,viewport))active=true;}
            if(own&&collideOnline(own,before)){own.update(0,viewport);active=true;}
            mark=diag?.begin()??null;
            bench.takePhoto(options.phonePhoto,players,()=>controller?.photosChanged());
            diag?.end('photoAndAlbumMs',mark);mark=diag?.begin()??null;
            view?.score(balls,gameState?.match?{mode:'team',inbound:gameState.match.inbound??null,teamScore:{own:gameState.match?.score?.[0]??0,rival:gameState.match?.score?.[1]??0}}:duel);
            controller?.capture();diag?.end('hudMs',mark);return active;
        },
        diagnosticsSample(frustum,sphere){
            let actors=0,inFrustum=0,airborne=0,activeSlots=0;
            for(const p of players){
                if(p.sceneVisible)activeSlots++;
                if(p.airborne)airborne++;
                if(!p.visible)continue;
                actors++;sphere.center.copy(p.feet);sphere.center.y+=p.height*.5+p.lift;
                sphere.radius=Math.max(.65,p.height*.65);
                if(frustum.intersectsSphere(sphere))inFrustum++;
            }
            const spectators=bench.diagnosticsSample(frustum,sphere);
            return {...visibility?.counts,actors,actorsInFrustum:inFrustum,spectators:spectators.count,spectatorsInFrustum:spectators.inFrustum,lockerDormant:[...lockerGuests.keys()].filter(id=>!bench.hasActor(id)).length,lockerActive:[...lockerGuests.keys()].filter(id=>bench.hasActor(id)).length,activeSlots,airborne,mode:duel.mode??'free',training:!!duel.training,matchStarted:!!duel.started,teamSize:duel.teamSize??0};
        },
        bot,action,guest,get performanceCounters(){return {...perfCounters};},
        resetPerformanceClock(){simulationClock.reset();decisionDebt=0;},
        dispose:()=>{visibility?.dispose();updates.abort();surface?.removeEventListener("pointerdown",outside,true);surface?.removeEventListener("pointerup",endCross,true);surface?.removeEventListener('pointermove',moveOverview,true);surface?.removeEventListener('pointercancel',cancelOverview,true);view?.dispose();controller?.dispose();statistic.dispose();bench.dispose();balls.forEach(ball=>ball.dispose());panel?.dispose();},
        frameActivity(){
            if(replay||gameState||hostedMembers.size)return 'session';
            if(duel.mode||duel.started||duel.training||duel.opening||duel.timeout)return 'game';
            if(players.some(p=>p.needsFullRate))return 'action';
            if(bench.active)return 'bench';
            return balls.some(b=>b.active())?'ambient':'quiet';
        },
        inspectStatistic:()=>statistic.target?{id:STATISTIC_ID,context:statistic.target.context,feet:statistic.target.feet.toArray()}:null,
        inspectPlayers:()=>panel?.inspect()??[],
        active:()=>!!replay&&!replayPaused||bench.active||balls.some(ball=>ball.active()),
        aiming:()=>!!view?.mode||aiming.size>0,
        touched:()=>balls.some(ball=>ball.touched()),
        inspect:()=>balls[0].inspect(),
        rimLoad:x=>players.reduce((kg,p)=>p.visible&&p.rimLoad&&Math.hypot(p.feet.x-x,p.feet.z)<.75?Math.max(kg,p.rimLoad):kg,0),
        inspectAll:()=>balls.map(ball=>ball.inspect()),
    };
}
