import {phoneSegmentHit,recoverEnergy} from './court-recovery.js';
import {quietTrainingArea} from './court-visibility.js';
import {describeLocker} from './court-lockers.js';
import {createPhotoAlbum} from './court-photo.js';
import {recorderRing,outsideCourt,courtSafeSegment,recorderBodyTravel,planRecorderRoute} from './court-recorder-route.js';
import {passImpact} from './court-pass-impact.mjs';
import {passSpeed} from './court-game-rules.js';
import {photoCaption} from './court-photo-captions.js';
import * as T from 'three';
import {createAthlete} from './court-athlete.js';

const V=(...xyz)=>new T.Vector3(...xyz);
const seatedActions=['dribble','spin','kick','place'];
export function receiveSeatedBall(a,player,point,velocity,actions=seatedActions,maxFront=.85){
    if(a.ball||point.y<.34||point.y>1.57)return false;
    const {inward}=a.seat,feet=a.model.feet,dx=point.x-feet.x,dz=point.z-feet.z;
    const front=dx*inward.x+dz*inward.z,side=Math.abs(dz*inward.x-dx*inward.z);
    if(front<.12||front>maxFront||side>.48||velocity.dot(inward)>1)return false;
    a.ball=player;a.ballClock=0;a.ballKind=actions[Math.floor(Math.random()*actions.length)];
    a.rest=a.phone=a.talk=0;a.kind='watch';a.delay=3;return true;
}
export function seatedHandProp(a,t){
    if(a.ballKind==='spin')return V(-.27,a.seat.wall?1.52:1.25,.36);
    const target=a.ballPlace.target.clone().sub(a.model.feet).applyAxisAngle(V(0,1,0),-a.model.heading);
    return V(-.23,a.seat.wall?1.16:.92,.37).lerp(target,T.MathUtils.smoothstep(t,.12,1.3));
}
const angle=v=>Math.atan2(v.x,v.z);
const wrap=a=>Math.atan2(Math.sin(a),Math.cos(a));
const random=(a,b)=>a+Math.random()*(b-a);
const smooth=(a,b,dt)=>T.MathUtils.lerp(a,b,1-Math.exp(-dt*5));

// Horizontal swept body against the actual seat footprint, including
// real benches only. Starting inside permits an escape, not
// crossing the entire obstacle.
export function benchTravel(from,dir,distance,boxes,margin=.28){
    if(distance<=0)return 0;
    for(const box of boxes){
        const minX=box.min.x-margin,maxX=box.max.x+margin,minZ=box.min.z-margin,maxZ=box.max.z+margin;
        if(from.x>minX&&from.x<maxX&&from.z>minZ&&from.z<maxZ){
            const edges=[{gap:from.x-minX,out:-dir.x},{gap:maxX-from.x,out:dir.x},{gap:from.z-minZ,out:-dir.z},{gap:maxZ-from.z,out:dir.z}];
            const nearest=Math.min(...edges.map(e=>e.gap));
            if(edges.some(e=>e.gap<=nearest+.04&&e.out>1e-5))continue;
            return 0;
        }
        let enter=0,exit=distance;
        for(const [x,v,lo,hi] of [[from.x,dir.x,minX,maxX],[from.z,dir.z,minZ,maxZ]]){
            if(Math.abs(v)<1e-8){if(x<=lo||x>=hi){exit=-1;break;}continue;}
            const t1=(lo-x)/v,t2=(hi-x)/v;
            enter=Math.max(enter,Math.min(t1,t2));exit=Math.min(exit,Math.max(t1,t2));
        }
        if(exit>1e-6&&enter<=exit&&enter<distance)distance=Math.max(0,enter-.002);
    }
    return distance;
}
export function createCourtBench(scene,request,visibility=null,trainingSleep=()=>false){
    const group=new T.Group();scene.add(group);
    const actors=new Map(),lockerRooms=new Map();
    let seats=[],wallSpots=[],perimeter=[],hoops=[],footprints=[],recorderWalls=[],recorderDoors=[],bounds=null,humanSeat=null;
    const album=createPhotoAlbum(),photos=album.photos;let photoJob=null,recorderId=null;
    function startRecording(id){
        const a=actors.get(id);
        if(recorderId!==null||!a||a.attentionPoint||a.phoneDrop||!['seated','wall','wait-seat'].includes(a.phase)||a.ball||a.returnGoal)return false;
        // A shuffled seven/three deck guarantees the requested ratio for a full set.
        const modes=[true,true,true,true,true,true,true,false,false,false];
        for(let i=modes.length-1;i>0;i--){const j=Math.floor(Math.random()*(i+1));[modes[i],modes[j]]=[modes[j],modes[i]];}
        recorderId=id;a.recording={modes,count:0,clip:0,remaining:0,wait:0,selfie:false,baseSit:a.sit,stand:0,route:[],target:null,direction:Math.random()<.5?1:-1,roomOnly:!!a.seat.room};
        setAction(a,'video',99);a.poseTime=0;a.receiveWait=0;a.phone=1;
        a.velocity.setScalar(0);a.rest=a.talk=a.headDown=0;request();return true;
    }
    function stopRecording(){
        const a=actors.get(recorderId);recorderId=null;
        if(a){
            a.recording=null;setAction(a,'watch',2);a.photoTarget=null;a.phone=0;
            a.patrol=[];a.routeTime=0;a.waypoint=null;a.velocity.setScalar(0);
            if(a.sit<.95){a.sit=0;a.phase='walk';}
        }
        request();
    }
    function recordingFocus(players,watch){
        const candidates=players.filter(p=>p.visible&&p.hasActor!==false&&!p.leaving);
        const focus=candidates.slice().sort((a,b)=>interest(b)-interest(a))[0];
        function interest(p){return (p.fallen?9:0)+(p.shoving?8:0)+(p.jumping?7:0)+(p.airborne&&!p.spareBall?12:0)+(p.carrying&&!p.spareBall?6:0);}
        return focus?(focus.airborne&&!focus.spareBall?focus.ball.clone():focus.feet.clone().setY(focus.height*.74+(focus.lift??0))):watch?.clone().setY(1.3)??V(0,1.3,0);
    }
    const recorderRadius=a=>T.MathUtils.clamp(.35*a.model.physicalWidth,.25,.43);
    const recorderObstacles=(a,players)=>[...players.filter(p=>p.id!==a.id&&p.visible&&p.hasActor!==false),...[...actors.values()].filter(b=>b!==a).map(b=>({feet:b.model.feet,collisionRadius:recorderRadius(b)}))];
    function routeContext(a,players){
        const doors=recorderDoors.map(leaf=>{
            leaf.updateWorldMatrix(true,false);
            const {width,height,thickness}=leaf.userData.doorLeaf;
            return {inv:leaf.matrixWorld.clone().invert(),boxes:[new T.Box3(V(0,0,-thickness/2),V(width,height,thickness/2))]};
        });
        return {boxes:[...footprints,...recorderWalls],doors,obstacles:recorderObstacles(a,players)};
    }
    function recorderTravel(a,dir,distance,players,feet=a.model.feet,context=null){
        const radius=recorderRadius(a),end=feet.clone().addScaledVector(dir,distance);
        if(!courtSafeSegment(feet,end,bounds))return 0;
        const c=context??routeContext(a,players);
        let allowed=benchTravel(feet,dir,distance,c.boxes,radius);
        for(const door of c.doors)allowed=benchTravel(feet.clone().applyMatrix4(door.inv),dir.clone().transformDirection(door.inv),allowed,door.boxes,radius);
        return recorderBodyTravel(feet,dir,allowed,radius,c.obstacles);
    }
    function recorderEntry(a,ring,players){
        const choices=ring.entry(a.model.feet);
        return choices.find(c=>{
            const delta=c.point.clone().sub(a.model.feet).setY(0),d=delta.length();
            return d<.01||recorderTravel(a,delta.normalize(),d,players)>=d-.005;
        })??choices[0];
    }
    function recorderViewClear(from,focus,doors=null){
        // Horizontal wall/door occlusion at eye level, without checking every scene mesh.
        const delta=focus.clone().sub(from).setY(0),d=delta.length();
        if(d<.05)return false;
        const dir=delta.normalize();
        if(benchTravel(from,dir,d,recorderWalls,0)<d-.025)return false;
        if(doors){for(const door of doors)if(benchTravel(from.clone().applyMatrix4(door.inv),dir.clone().transformDirection(door.inv),d,door.boxes,0)<d-.025)return false;}
        else for(const leaf of recorderDoors){
            leaf.updateWorldMatrix(true,false);
            const {width,height,thickness}=leaf.userData.doorLeaf,inv=leaf.matrixWorld.clone().invert();
            if(benchTravel(from.clone().applyMatrix4(inv),dir.clone().transformDirection(inv),d,[new T.Box3(V(0,0,-thickness/2),V(width,height,thickness/2))],0)<d-.025)return false;
        }
        return true;
    }
    function recordingRoute(a,focus,players=[]){
        const r=a.recording,context=routeContext(a,players);
        const clear=(from,to)=>{
            const delta=to.clone().sub(from).setY(0),d=delta.length();
            return d<.005||recorderTravel(a,delta.normalize(),d,players,from,context)>=d-.005;
        };
        r.route=planRecorderRoute(bounds,recorderRadius(a),a.model.feet,focus,clear,(from,to)=>recorderViewClear(from,to,context.doors),r.blocked??[],r.direction);
        r.wait=0;r.retry=r.route.length?0:1.8;
    }
    function phoneRecoveryRoute(a,players){
        const d=a.recording.drop,ring=recorderRing(bounds,recorderRadius(a));
        const from=recorderEntry(a,ring,players),to=ring.entry(d.point)[0];
        if(!from||!to)return [];
        const cw=(to.s-from.s+ring.total)%ring.total,ccw=(from.s-to.s+ring.total)%ring.total;
        return [from.point,...ring.arc(from.s,to.s,cw<=ccw?1:-1)];
    }
    function followRecorderRoute(a,route,dt,players,speed){
        const m=a.model,goal=route[0];
        if(!goal){m.walk(V(),0,dt);return true;}
        const delta=goal.clone().sub(m.feet).setY(0),d=delta.length();
        if(d<.003){route.shift();m.walk(V(),0,dt);return !route.length;}
        const dir=delta.normalize(),step=Math.min(d,speed*dt),travel=recorderTravel(a,dir,step,players);
        m.walk(dir,travel,dt);
        if(d-travel<.003)route.shift();
        return !route.length;
    }
    function hitRecorder(flight,previous,point,velocity){
        const speed=velocity.length();
        if(speed<1.5||point.y<.12||point.y>2.5)return false;
        for(const a of actors.values()){
            const r=a.recording,m=a.model;
            if(r?.drop||a.phoneDrop||a.phone<.35||a.ball||a.returnGoal||flight?.victims.has(a.id)||Math.hypot(point.x-m.feet.x,point.z-m.feet.z)>1.3)continue;
            const pose=m.phonePose(a.kind==='selfie');
            if(!pose||!phoneSegmentHit(previous,point,pose.position,.23))continue;
            const hit=passImpact({kind:'pass',contact:true,force:speed/passSpeed(1),heading:m.heading,incoming:velocity,height:m.height,localY:Math.min(m.height,Math.max(0,point.y)),filming:true,phoneHeld:true});
            if(!hit?.dropPhone)continue;
            flight?.victims.add(a.id);
            const dir=velocity.clone().setY(0).normalize();
            // The fallen handset stays within reachable distance on the same side.
            const toward=a.sit>.1?a.seat.inward.clone():dir;
            const travel=a.seat.room?benchTravel(m.feet,toward,.45,a.seat.room.furniture,.04):r?recorderTravel(a,toward,.45,[]):benchTravel(m.feet,toward,.45,[...footprints,...recorderWalls],.04);
            const target=m.feet.clone().addScaledVector(toward,Math.max(0,travel)).setY(.018);
            const drop={point:target,time:0,fall:hit.fall,dir,phase:hit.fall?'fall':'walk',bend:0,kind:a.kind,delay:a.delay,baseSit:a.sit};
            if(r){r.drop=drop;r.clip=0;r.remaining=0;r.route=[];r.selfie=false;a.sit=0;r.stand=1;}
            else a.phoneDrop=drop;
            a.phone=a.scroll=a.show=a.flash=0;a.shutter=false;a.photoTarget=null;
            a.energy=Math.max(0,a.energy-(hit.fall?30:6+8*hit.force));request();return true;
        }
        return false;
    }
    function updatePhoneDrop(a,dt){
        const d=a.phoneDrop,m=a.model;d.time+=dt;
        a.phone=a.scroll=a.show=a.rest=a.talk=a.flash=0;a.shutter=false;a.photoTarget=null;
        m.walk(V(),0,dt);
        if(d.phase==='fall'){if(d.time>=2.7){d.phase='walk';d.time=0;}return;}
        if(d.phase==='walk'){d.phase='pickup';d.time=0;return;}
        d.bend=Math.sin(Math.PI*Math.min(1,d.time/.9));
        if(d.time>=.9){a.phoneDrop=null;setAction(a,d.kind,d.kind==='phone-call'?Math.max(.01,d.delay??0):Math.max(2,d.delay??2));a.phone=1;}
    }
    function droppedPose(a){
        const d=a.recording?.drop??a.phoneDrop;if(!d)return {};
        const pose={phoneDrop:d.point.toArray(),pickupBend:d.bend,expression:'angry'};
        if(d.phase==='fall'){pose.fallFront=1;pose.fallPhase=d.time<.72?d.time/.72:d.time<1.2?1:1+Math.min(1,(d.time-1.2)/1.5);pose.fallRecover=Math.max(0,pose.fallPhase-1);pose.fallLegs=false;}
        return pose;
    }
    function updateRecorder(a,dt,players,watch){
        const r=a.recording,m=a.model;
        if(r.roomOnly&&!r.drop){
            r.clip=1;r.selfie=false;r.target=watch?.clone().setY(1.35)??a.seat.room.center.clone().setY(1.35);
            m.walk(V(),0,dt);a.phone=1;a.headYaw=0;a.phoneYaw=0;a.phonePitch=0;a.photoTarget=r.target;
            return;
        }
        if(r.drop){
            const d=r.drop;d.time+=dt;a.phone=a.scroll=a.show=a.rest=a.talk=0;a.photoTarget=null;
            if(d.phase==='fall'){m.walk(V(),0,dt);if(d.time>=2.7){d.phase='walk';d.time=0;}return;}
            if(d.phase==='walk'){
                if(r.roomOnly||m.feet.distanceTo(d.point)<.65){d.phase='pickup';d.time=0;return;}
                if(!d.route?.length)d.route=phoneRecoveryRoute(a,players);
                followRecorderRoute(a,d.route,dt,players,1.7);
                return;
            }
            m.walk(V(),0,dt);d.bend=Math.sin(Math.PI*Math.min(1,d.time/.9));
            if(d.time>=.9){r.drop=null;a.phone=1;setAction(a,'video',99);if(!r.roomOnly)recordingRoute(a,r.target??watch??V(),players);}return;
        }
        const focus=recordingFocus(players,watch);
        if(!r.target)r.target=focus.clone();else r.target.lerp(focus,1-Math.exp(-dt*2.7));
        const rotate=dir=>{if(dir.lengthSq()<1e-6)return;const h=m.heading+T.MathUtils.clamp(wrap(angle(dir)-m.heading),-4.4*dt,4.4*dt);m.orient(V(Math.sin(h),0,Math.cos(h)));};
        a.rest=a.talk=a.scroll=a.show=a.headDown=a.flash=0;a.shutter=false;
        if(r.stand<1){
            r.stand=Math.min(1,r.stand+dt/0.75);a.sit=r.baseSit*(1-r.stand);
            if(r.baseSit>.02){const goal=a.seat.point.clone().addScaledVector(a.seat.inward,.70*(1-a.sit)),delta=goal.sub(m.feet).setY(0),d=delta.length();if(d>.001){const dir=delta.normalize();m.walk(dir,recorderTravel(a,dir,d,players),dt);}}
            m.walk(V(),0,dt);
            if(r.stand===1){a.sit=0;recordingRoute(a,r.target,players);}
            return;
        }
        a.sit=0;
        if(r.clip){
            r.remaining-=dt;r.viewCheck=(r.viewCheck??0)-dt;
            if(r.viewCheck<=0){r.viewCheck=1;if(!recorderViewClear(m.feet,r.target)){r.clip=0;r.selfie=false;recordingRoute(a,r.target,players);return;}}
            const face=r.target.clone().sub(m.feet).setY(0);
            if(r.selfie)face.negate();
            rotate(face);m.walk(V(),0,dt);
            if(r.remaining<=0){r.clip=0;r.selfie=false;setAction(a,'video',99);recordingRoute(a,r.target,players);}
        }else if(r.route.length){
            const before=m.feet.clone();
            followRecorderRoute(a,r.route,dt,players,3.15);
            r.wait=m.feet.distanceToSquared(before)>1e-8?0:r.wait+dt;
            // Do not film from inside the court. If blocked before reaching
            // the line, retry a clear exit. Outside, wait or film in place.
            if(r.wait>1.8){
                r.blocked=[...(r.blocked??[]),r.route[0]?.clone()].filter(Boolean).slice(-5);
                r.direction=-r.direction;recordingRoute(a,r.target,players);
                r.wait=0;
            }
        }else{
            if(r.retry>0){r.retry=Math.max(0,r.retry-dt);m.walk(V(),0,dt);return;}
            if(!outsideCourt(m.feet,bounds)||!recorderViewClear(m.feet,r.target)){recordingRoute(a,r.target,players);return;}
            if(r.count<10){
                const selfie=r.modes[r.count];
                const face=r.target.clone().sub(m.feet).setY(0).multiplyScalar(selfie?-1:1);
                rotate(face);m.walk(V(),0,dt);
                const ready=face.lengthSq()<1e-5||Math.abs(wrap(angle(face)-m.heading))<.18;
                if(ready){r.selfie=selfie;r.clip=++r.count;r.remaining=random(5.35,9.85);
                    setAction(a,selfie?'selfie':'video',99);a.expression=selfie?['grin','surprise','wink','smile'][Math.floor(Math.random()*4)]:null;}
            }else{
                r.selfie=false;setAction(a,'video',99);recordingRoute(a,r.target,players);
            }
        }
        a.phone=1;a.headYaw=0;a.phoneYaw=0;a.phonePitch=0;
        a.photoTarget=r.selfie?m.feet.clone().setY(m.height*.88):r.target.clone();
    }
    function recordingCamera(){
        const a=actors.get(recorderId),r=a?.recording;
        if(!r)return null;
        const m=a.model,feet=m.feet,forward=V(Math.sin(m.heading),0,Math.cos(m.heading));
        const selfie=!!r.clip&&r.selfie;
        const target=selfie?feet.clone().setY(m.height*(.69-.25*a.sit)):r.target?.clone()??V(0,1.3,0);
        // Virtual lens is in front of the handset, never behind its screen.
        const position=r.drop?r.drop.point.clone().setY(.09):feet.clone().setY(m.height*(.89-.29*a.sit)).addScaledVector(forward,selfie?1.32:.55);
        if(bounds?.indoor||bounds?.fence){
            position.x=T.MathUtils.clamp(position.x,-bounds.L/2-.52,bounds.L/2+.52);
            position.z=T.MathUtils.clamp(position.z,-bounds.W/2-.52,bounds.W/2+.52);
        }
        const direction=target.sub(position).normalize();
        if(direction.lengthSq()<.001)direction.copy(forward);
        return {position:position.toArray(),direction:direction.toArray(),selfie,clip:r.clip,operator:a.id,wide:true};
    }
    function clear(){
        for(const actor of actors.values()){releaseBall(actor);actor.model.dispose();}
        actors.clear();humanSeat=null;photoJob=null;recorderId=null;
    }
    function remove(id){
        const actor=actors.get(id);
        if(!actor)return;
        if(id===recorderId)stopRecording();releaseBall(actor);actor.model.dispose();actors.delete(id);
    }
    function rebuild(cfg,model){
        clear();lockerRooms.clear();seats=[];wallSpots=[];perimeter=[];hoops=[];footprints=[];recorderWalls=[];recorderDoors=[];bounds=cfg;
        model.updateMatrixWorld(true);
        model.traverse(o=>{
            if(o.userData.lockerRoom){const room=describeLocker(o);lockerRooms.set(room.key,room);}
            if(o.userData.doorLeaf&&!o.userData.doorLeaf.absent)recorderDoors.push(o);
            if(o.userData.ballFence){
                const {length,height,opening}=o.userData.ballFence;
                const piece=(l,r,b,t)=>{if(r>l&&t>b&&b<2.1)recorderWalls.push(new T.Box3(V(l,b,-.035),V(r,t,.035)).applyMatrix4(o.matrixWorld));};
                if(opening){piece(-length/2,opening.left,0,height);piece(opening.right,length/2,0,height);}else piece(-length/2,length/2,0,height);
            }
            if(o.userData.ballCollider&&o.isMesh&&o.geometry.type==='BoxGeometry'&&/^(long|end)_[12]$/.test(o.parent?.name??'')){
                o.geometry.computeBoundingBox();const box=o.geometry.boundingBox.clone().applyMatrix4(o.matrixWorld);if(box.min.y<1.85)recorderWalls.push(box);
            }
            if(o.userData.ballRim)hoops.push(o.getWorldPosition(V()));
            if(o.userData.courtTableObstacle)footprints.push(new T.Box3().setFromObject(o));
            if(o.name!=='bench-seat'||!o.isMesh)return;
            const footprint=new T.Box3().setFromObject(o);
            footprint.netSeat=o.userData.orientation==='short';
            footprints.push(footprint);
            const center=o.getWorldPosition(V()),short=o.userData.orientation==='short';
            const inward=short?V(-Math.sign(center.x)||1,0,0):V(0,0,-Math.sign(center.z)||1);
            const length=o.userData.seatLength??(short?o.geometry.parameters.depth:o.geometry.parameters.width);
            const count=o.userData.chair?1:Math.floor(length/.84);
            for(let i=0;i<count;i++){
                const offset=(i-(count-1)/2)*.84;
                const point=center.clone().add(short?V(0,0,offset):V(offset,0,0)).setY(0);
                seats.push({point,inward,top:o.userData.seatTop??center.y+o.geometry.parameters.height/2,seatMesh:o});
            }
        });
        // A closed walking loop follows all four sides of the actual
        // court. Rest stops and route points do not create any geometry.
        const x=Math.max(.4,cfg.L/2-.38),z=Math.max(.4,cfg.W/2-.38);
        const corners=[V(-x,0,-z),V(x,0,-z),V(x,0,z),V(-x,0,z)];
        const clearPoint=point=>!footprints.some(box=>box.clone().expandByScalar(.35).containsPoint(point.clone().setY(.5)));
        for(let edge=0;edge<4;edge++){
            const start=corners[edge],end=corners[(edge+1)%4];
            const count=Math.max(2,Math.ceil(start.distanceTo(end)/.95));
            const inward=[V(0,0,1),V(-1,0,0),V(0,0,-1),V(1,0,0)][edge];
            for(let j=0;j<count;j++){
                const point=start.clone().lerp(end,j/count);
                const index=perimeter.length;perimeter.push(point);
                if(clearPoint(point))wallSpots.push({point,inward,top:0,wall:true,edge,index});
            }
        }
        for(const hoop of hoops)for(const sign of [-1,1]){
            const point=hoop.clone().setY(0).add(V(0,0,sign*1.35));
            if(!clearPoint(point)||Math.abs(point.z)>z)continue;
            const index=nearestPerimeter(V(Math.sign(hoop.x)*x,0,point.z));
            wallSpots.push({point,inward:V(0,0,-sign),top:0,wall:true,hoop,index,edge:hoop.x>0?1:3});
        }
    }
    function nearestPerimeter(point){
        return perimeter.reduce((best,p,i)=>best<0||p.distanceToSquared(point)<perimeter[best].distanceToSquared(point)?i:best,-1);
    }
    function freeWall(a=null,regroup=false,from=null){
        if(a?.seat.room){
            const room=a.seat.room,others=[...actors.values()].filter(b=>b!==a&&b.seat.room===room);
            const available=room.spots.filter(s=>s!==a.seat&&others.every(b=>s.point.distanceToSquared(b.seat.point)>.72**2&&s.point.distanceToSquared(b.model.feet)>.65**2));
            return available.length?available[Math.floor(Math.random()*available.length)]:null;
        }
        const others=[...actors.values()].filter(b=>b!==a&&!b.seat.room);
        const occupied=new Set(others.map(b=>b.seat));
        const neighbor=others.find(b=>b.seat.wall&&!b.seat.hoop);
        const available=wallSpots.filter(s=>!occupied.has(s)&&s!==a?.seat&&others.every(b=>s.point.distanceToSquared(b.seat.point)>.78**2));
        if(!available.length)return null;
        const origin=from??a?.model.feet??V();
        if(a&&!regroup){
            const rimStops=available.filter(s=>s.hoop);
            if(rimStops.length&&Math.random()<.30)return rimStops[Math.floor(Math.random()*rimStops.length)];
            const far=available.filter(s=>!s.hoop&&s.point.distanceTo(origin)>Math.min(bounds.L*.48,8));
            const pool=far.length?far:available;
            return pool[Math.floor(Math.random()*pool.length)];
        }
        const target=neighbor&&(regroup||Math.random()<.85)?neighbor.seat.point:origin;
        return available.filter(s=>!s.hoop).sort((x,y)=>x.point.distanceToSquared(target)-y.point.distanceToSquared(target))[0]??available[0];
    }
    function startPatrol(a,next){
        if(a.seat.room){a.patrol=[];a.seat=next;a.phase='walk';a.routeTime=0;a.waypoint=null;a.velocity.setScalar(0);setAction(a,'watch',3);return;}
        const from=nearestPerimeter(a.model.feet),end=next.index;
        const n=perimeter.length;
        const cw=(end-from+n)%n,ccw=(from-end+n)%n;
        const direction=Math.random()<.25?(cw<=ccw?-1:1):(cw<=ccw?1:-1);
        const route=[];
        if(from>=0&&end>=0){
            if(a.model.feet.distanceTo(perimeter[from])>.22)route.push(perimeter[from]);
            for(let i=from,steps=0;i!==end&&steps<n;steps++){
                i=(i+direction+n)%n;
                // Keep every corner and each intermediate point, rather than
                // taking a shortcut across the court when changing sides.
                route.push(perimeter[i]);
            }
        }
        if(route.at(-1)?.distanceTo(next.point)<.04)route.pop();
        a.patrol=route;a.seat=next;a.phase='walk';a.routeTime=0;a.waypoint=null;a.velocity.setScalar(0);
        a.phone=a.scroll=a.show=a.rest=a.talk=a.gestureWeight=a.flash=0;a.shutter=false;
        setAction(a,'watch',3);
    }
    function send(player,build,style,config,room=null,saved=null){
        if(!player)return false;
        remove(player.id);
        const occupied=new Set([...actors.values()].map(a=>a.seat));if(humanSeat)occupied.add(humanSeat);
        const available=(room?room.seats:seats).filter(s=>!occupied.has(s)).sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet));
        const walkers=[...actors.values()].filter(a=>a.seat.wall).length;
        const wander=!config?.reserve&&available.length&&walkers<Math.max(1,Math.floor((actors.size+1)/3))&&Math.random()<.25;
        const roomSpots=room?.spots.filter(s=>!occupied.has(s)&&[...actors.values()].every(b=>b.seat.room!==room||s.point.distanceToSquared(b.seat.point)>.73**2))??[];
        const restored=room&&saved?.seat&&[...available,...roomSpots].find(s=>s.point.distanceToSquared(V(...saved.seat))<1e-6);
        const seat=room?(restored??available[0]??roomSpots[0]):(wander?freeWall(null,false,player.feet):available[0])??available[0]??freeWall(null,false,player.feet);
        if(!seat)return false;
        const model=createAthlete(group,player.id,['#e98a32','#428eea','#48aa6d','#bc4545','#428eea','#bc4545'][player.id-1]??'#428eea',request,visibility);
        model.configure(build,style);model.setNumber(player.number??String(player.id).padStart(2,"0"));model.feet.copy(player.feet);model.orient(V(Math.sin(player.heading),0,Math.cos(player.heading)));
        const actor={id:player.id,energy:player.energy??config?.energy??100,name:config?.name??config?.teamConfig?.name,config,model,seat,speed:0,velocity:V(),routeTime:0,route:V(),phase:'walk',sit:0,rest:0,phone:0,talk:0,headYaw:0,clock:0,delay:random(1.8,5.8),kind:'watch',target:null,flash:0,phoneYaw:0,phonePitch:0,nudge:0,blocked:0,nudgeTime:0,nudgeCooldown:0,waypoint:null,avoidSide:player.id%2?1:-1};
        actor.pauseBeforeSit=!config?.reserve&&Math.random()<.4?random(2,8):0;actor.relocate=random(9,24);actor.patrol=[];
        if(room){
            actor.phase=seat.wall?'wall':'seated';actor.sit=seat.wall?0:1;
            model.feet.copy(seat.point);model.orient(seat.inward);
            if(saved?.feet&&saved.phase==='walk'){
                const at=V(...saved.feet);if(room.inside(at,.28)){model.feet.copy(at);actor.phase='walk';actor.sit=0;model.orient(V(Math.sin(saved.heading),0,Math.cos(saved.heading)));}
            }
        }
        if(saved?.callRemaining>0)setAction(actor,'phone-call',saved.callRemaining);
        actors.set(player.id,actor);
        request();return true;
    }
    function sendLocker(id,key,build,style,config,saved=null){
        const room=lockerRooms.get(key);if(!room)return false;
        return send({id,feet:room.center,heading:0,number:config.teamConfig?.number,energy:saved?.energy??100},build,style,config,room,saved);
    }
    function suspendLocker(id){
        const a=actors.get(id);if(!a?.seat.room||a.returnGoal)return null;
        const saved={feet:a.model.feet.toArray(),heading:a.model.heading,energy:a.energy,seat:a.seat.point.toArray(),phase:a.phase,callRemaining:a.kind==='phone-call'&&!a.phoneDrop?Math.max(0,a.delay):0};
        remove(id);return saved;
    }
    // Approach from the court side. Tables and occupied seats are never launch pads.
    function netSupport(ball,jump,reach){
        let best=null,score=.87;
        for(const box of footprints){
            const h=box.max.y;
            if(!box.netSeat||jump<h+.035||h+reach<ball.y)continue;
            const x=(box.min.x+box.max.x)/2;
            if(Math.abs(x-ball.x)>score)continue;
            const center=T.MathUtils.clamp(ball.z,box.min.z+.13,box.max.z-.13);
            for(const offset of [0,.48,-.48,.72,-.72]){
                const z=center+offset,d=Math.hypot(x-ball.x,z-ball.z);
                if(d>=score||z<box.min.z+.1||z>box.max.z-.1)continue;
                const taken=s=>s&&Math.hypot(s.point.x-x,s.point.z-z)<.46;
                if(taken(humanSeat)||[...actors.values()].some(a=>taken(a.seat)))continue;
                const edge=x>0?box.min.x:box.max.x;
                best={top:V(x,0,z),base:V(edge-Math.sign(x)*.44,0,z),height:h};
                score=d;
            }
        }
        return best;
    }
    function collisionBoxes(){return footprints;}
    function collisionActors(){
        return [...actors.values()].filter(a=>a.seat.room||a.recording).map(a=>({id:a.id,feet:a.model.feet,lift:0,collisionRadius:recorderRadius(a),visible:true,local:false,ai:false,locked:true,movingIntent:false,impulse:[0,0],spectator:true}));
    }
    function nearSeat(player){
        if(!player||player.carrying||player.locked||player.jumping)return null;
        const occupied=new Set([...actors.values()].map(a=>a.seat));
        const local=[...lockerRooms.values()].find(r=>r.inside(player.feet));
        return (local?local.seats:seats).filter(s=>!occupied.has(s)&&s!==humanSeat&&s.point.distanceTo(player.feet)<1.22&&player.feet.clone().sub(s.point).dot(s.inward)>.28)
            .sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet))[0]??null;
    }
    function reserveSeat(player){
        const seat=nearSeat(player);
        if(!seat)return null;
        humanSeat=seat;request();return seat;
    }
    function releaseSeat(){humanSeat=null;request();}
    function setAction(a,kind,time){
        if(a.attentionPoint&&!a.recording&&['photo','video','selfie'].includes(kind)){kind='watch';time=2;}
        a.kind=kind;a.delay=time;a.clock=0;a.callPaused=false;a.target=null;a.photoSubject=null;a.expression=null;a.selfieGesture=kind==='selfie'?photoGesture():null;
        if(kind==='selfie')a.expression=['smile','grin','surprise','serious'][Math.floor(Math.random()*4)];
        // A gesture belongs to a single conversational turn, not every frame.
        // Most exchanges use just the head and gaze.
        a.gesture=(kind==='talk'||kind==='reply')&&Math.random()<.35;
        a.gestureAt=random(.35,.8);a.gestureDuration=random(.55,1.15);

    }
    function choose(a){
        const n=Math.random();
        const neighbors=[...actors.values()].filter(b=>b!==a&&b.kind!=='phone-call'&&b.seat.room===a.seat.room&&['seated','wall','wait-seat'].includes(b.phase)&&!b.ball&&!b.returnGoal&&b.seat.point.distanceTo(a.seat.point)<1.9);
        if(n<.25)setAction(a,'watch',random(3,8));
        else if(n<.43)setAction(a,'rest',random(2.5,6.5));
        else if(n<.60){
            if(!neighbors.length){setAction(a,'scroll',random(4,8));return;}
            const b=neighbors[Math.floor(Math.random()*neighbors.length)];
            setAction(a,'talk',random(1.5,3.8));a.target=b;
            if(b.kind==='watch'&&Math.random()<.66){setAction(b,'reply',random(2.5,4.2));b.target=a;}
        }else if(n<.75)setAction(a,'scroll',random(4,9));
        else if(n<.83)setAction(a,'phone-call',random(5,15));
        else if(n<.88&&neighbors.length){
            const b=neighbors[Math.floor(Math.random()*neighbors.length)];
            setAction(a,'show',random(3,5));a.target=b;
            if(Math.random()<.8){setAction(b,'look-phone',a.delay);b.target=a;}
        }else if(n<.91)setAction(a,'photo',random(2.5,4));
        else if(n<.97)setAction(a,'selfie',random(3,5));
        else setAction(a,'video',random(4,9));
    }
    const radius=.76;
    function walk(a,dt,players){
        const {model,seat}=a,feet=model.feet,goal=a.returnGoal??a.ballGoal??a.patrol?.[0]??seat.point.clone().addScaledVector(seat.inward,seat.wall?0:.64);
        const obstacles=[...players.filter(p=>p.visible),...Array.from(actors.values()).filter(b=>b!==a).map(b=>({feet:b.model.feet}))];
        const safe=p=>obstacles.every(o=>p.distanceToSquared(o.feet)>=radius*radius-1e-5||p.distanceToSquared(o.feet)>feet.distanceToSquared(o.feet)+1e-5);
        const inside=p=>seat.room?seat.room.inside(p,.28):!bounds||Math.abs(p.x)<bounds.L/2+.5&&Math.abs(p.z)<bounds.W/2+.5;
        const delta=goal.clone().sub(feet),distance=delta.length();
        if(a.patrol?.length&&!a.returnGoal&&!a.ballGoal&&(distance<.22||distance<1.6&&!safe(goal))){
            a.patrol.shift();a.routeTime=0;a.waypoint=null;return;
        }
        if(distance<.045&&safe(goal)){
            if(a.ballGoal){a.velocity.setScalar(0);model.walk(V(),0,dt);return;}
            feet.copy(goal);a.speed=0;a.velocity.setScalar(0);model.walk(V(),0,dt);
            if(a.returnGoal){
                const finish=a.finishReturn;a.finishReturn=null;
                if(finish?.(feet.clone(),model.heading,a.energy)===false){a.returnGoal=null;a.phase='walk';a.routeTime=0;}
                else remove(a.id);
            }
            else{
                a.phase=seat.wall?'wall':a.pauseBeforeSit>0?'wait-seat':'sit';a.clock=0;
                if(seat.wall){a.relocate=random(12,30);if(seat.hoop)setAction(a,'photo',random(3,5));else setAction(a,'watch',random(3,7));}
            }
            return;
        }
        const toward=delta.normalize();
        const blocker=obstacles.filter(o=>{
            const v=o.feet.clone().sub(feet),ahead=v.dot(toward);
            return ahead>=-.1&&ahead<1.6&&v.clone().addScaledVector(toward,-ahead).length()<radius+.14;
        }).sort((x,y)=>x.feet.distanceToSquared(feet)-y.feet.distanceToSquared(feet))[0];
        a.nudgeCooldown=Math.max(0,a.nudgeCooldown-dt);
        a.blocked=blocker?a.blocked+dt:Math.max(0,a.blocked-dt*2);
        // Keep a detour waypoint until it has actually been passed.
        if(a.waypoint&&(a.waypoint.distanceTo(feet)<.16||a.waypoint.clone().sub(feet).dot(toward)<-.28))a.waypoint=null;
        if(blocker&&!a.waypoint){
            const side=V(-toward.z,0,toward.x);
            a.waypoint=[a.avoidSide,-a.avoidSide].map(sign=>blocker.feet.clone().addScaledVector(side,sign*(radius+.32)).addScaledVector(toward,.35)).find(p=>inside(p)&&safe(p))??null;
        }
        let dir=a.waypoint?a.waypoint.clone().sub(feet).normalize():toward;
        const pathClear=(v,range)=>inside(feet.clone().addScaledVector(v,range))&&safe(feet.clone().addScaledVector(v,range))&&benchTravel(feet,v,range,seat.room?seat.room.furniture:collisionBoxes())>=range-.003;
        a.routeTime=Math.max(0,a.routeTime-dt);
        if(distance<.24&&!blocker){a.route.copy(toward);a.routeTime=0;}
        else if(!a.routeTime||!a.route.lengthSq()||!pathClear(a.route,.14)){
            const choices=[dir,...[.65,1.15,1.6,2.1,2.6].flatMap(t=>[t*a.avoidSide,-t*a.avoidSide]).map(t=>dir.clone().applyAxisAngle(V(0,1,0),t))];
            const next=choices.find(v=>pathClear(v,.30)&&pathClear(v,.12));
            a.route.copy(next??V());a.routeTime=.32;
        }
        const pushing=blocker&&a.blocked>1.3&&!a.nudgeCooldown&&blocker.nudgeAside&&blocker.feet.distanceTo(feet)<1.02;
        if(pushing){
            a.nudge=smooth(a.nudge,1,dt);a.nudgeTime+=dt;
            const face=blocker.feet.clone().sub(feet).normalize();
            model.orient(V(Math.sin(model.heading+T.MathUtils.clamp(wrap(angle(face)-model.heading),-3*dt,3*dt)),0,Math.cos(model.heading+T.MathUtils.clamp(wrap(angle(face)-model.heading),-3*dt,3*dt))));
            const side=V(-face.z,0,face.x).multiplyScalar(a.avoidSide);
            if(a.nudge>.4&&inside(blocker.feet.clone().addScaledVector(side,.1)))blocker.nudgeAside(side,.65*dt);
            a.route.setScalar(0);
            if(a.nudgeTime>.65){a.nudgeTime=0;a.nudgeCooldown=1.8;a.blocked=0;a.waypoint=null;a.routeTime=0;}
        }else{a.nudge=smooth(a.nudge,0,dt);a.nudgeTime=0;}
        const desired=a.route.clone().multiplyScalar(Math.min(1.45,Math.sqrt(4*distance)));
        a.velocity.add(desired.sub(a.velocity).clampLength(0,3.8*dt));
        const travel=Math.min(distance,a.velocity.length()*dt);
        const motion=a.velocity.clone().normalize();
        if(travel&&pathClear(motion,travel))model.walk(motion,travel,dt);
        else{a.velocity.multiplyScalar(Math.exp(-dt*12));model.walk(V(),0,dt);}
    }
    const walkingRest=a=>!a.returnGoal&&!a.config?.temporary&&['walk','wall','wait-seat'].includes(a.phase);
    function chooseGroundAction(a,player,point,fromPass=false){
        const direction=point.clone().sub(a.model.feet).setY(0);
        if(direction.lengthSq()<.001)return false;
        a.resumePhase=a.phase;a.phase='ball-play';a.ball=player;a.ballClock=0;
        a.groundPoint=point.clone();a.ballGoal=a.ballInterest=null;a.receiveWait=0;a.velocity.setScalar(0);
        a.model.orient(direction.normalize());a.rest=a.phone=a.talk=a.scroll=a.show=a.flash=0;
        a.ballKind=Math.random()<(fromPass?.54:.38)?'ground-pickup':'kick';
        a.kickTo=null;a.kick=0;
        if(a.ballKind==='kick'){
            const candidates=[...actors.values()].filter(b=>b!==a&&walkingRest(b)&&!b.ball&&!b.ballInterest)
                .map(b=>({b,delta:b.model.feet.clone().sub(point).setY(0)}))
                .filter(({delta})=>delta.length()>1.3&&delta.length()<7&&delta.clone().normalize().dot(direction)>.45)
                .sort((x,y)=>x.delta.lengthSq()-y.delta.lengthSq());
            if(candidates.length&&Math.random()<.72)a.kickTo=candidates[0].b;
        }
        request();return true;
    }
    function resumeWalk(a){
        if(!a.resumePhase)return;
        a.phase=a.resumePhase;a.resumePhase=null;a.groundPoint=null;a.kickTo=null;a.kick=0;
        a.ballCooldown=random(5,12);a.delay=2;a.routeTime=0;a.waypoint=null;
        setAction(a,'watch',3);
    }
    function inspectLooseBall(a,dt,players,eligible){
        a.ballCooldown=Math.max(0,(a.ballCooldown??0)-dt);
        if(a.receiveWait>0)return;
        if(!walkingRest(a)||a.ball){a.ballInterest=a.ballGoal=null;return;}
        if(a.ballInterest){
            const p=a.ballInterest;
            a.interestTime-=dt;
            if(!p.loose||!eligible(p)||a.interestTime<=0){a.ballInterest=a.ballGoal=null;a.ballCooldown=3;return;}
            const point=p.ball.clone().setY(0),delta=point.clone().sub(a.model.feet);
            if(delta.length()<.61&&delta.length()>.05&&p.claimBench?.()){
                chooseGroundAction(a,p,p.ball);return;
            }
            a.ballGoal=point.addScaledVector(delta.normalize(),-.51);
            return;
        }
        if(a.ballCooldown||a.phase!=='walk'||Math.random()>dt*.70)return;
        const reserved=new Set([...actors.values()].map(b=>b.ballInterest).filter(Boolean));
        const ball=players.filter(p=>p.loose&&eligible(p)&&!reserved.has(p)&&p.ball.y<.18&&p.ball.distanceTo(a.model.feet)<3.2)
            .sort((x,y)=>x.ball.distanceToSquared(a.model.feet)-y.ball.distanceToSquared(a.model.feet))[0];
        if(ball){a.ballInterest=ball;a.interestTime=5;}
    }
    function releaseBall(a,kick=false){
        if(!a.ball)return;
        const point=a.ball.ball.clone();
        let velocity=V();
        if(kick){
            if(a.kickTo&&actors.has(a.kickTo.id)&&walkingRest(a.kickTo)){
                const delta=a.kickTo.model.feet.clone().sub(point).setY(0);
                a.kickTo.receiveWait=2.8;a.kickTo.receivePoint=point.clone();a.kickTo.velocity.setScalar(0);
                a.kickTo.ballInterest=a.kickTo.ballGoal=null;
                velocity=delta.clone().normalize().multiplyScalar(T.MathUtils.clamp(delta.length()*1.55+1.3,3,11)).setY(.16);
            }else{
                const forward=a.groundPoint?V(Math.sin(a.model.heading),0,Math.cos(a.model.heading)):a.seat.inward.clone();
                velocity=forward.applyAxisAngle(V(0,1,0),random(-.75,.75)).multiplyScalar(random(2.5,11)).setY(Math.random()<.30?random(1.0,2.7):random(.10,.45));
            }
        }
        a.ball.releaseBench(point,velocity,kick);
        a.ball=null;a.ballKind=null;a.ballPlace=null;if(!kick)a.kick=0;
    }
    function receive(player,point,velocity){
        if(player.footPass&&point.y<.34&&velocity.length()<12){
            const a=[...actors.values()].filter(b=>!b.recording&&!b.phoneDrop&&walkingRest(b)&&!b.ball&&b.model.feet.distanceTo(point.clone().setY(0))<.64&&b.model.feet.distanceToSquared(point)>.025)
                .sort((x,y)=>x.model.feet.distanceToSquared(point)-y.model.feet.distanceToSquared(point))[0];
            if(a&&chooseGroundAction(a,player,point,true))return true;
        }
        for(const a of actors.values()){
            if(a.recording||a.phoneDrop||!['seated','wall','wait-seat'].includes(a.phase)||a.ball||a.returnGoal||a.seat.room&&!a.seat.room.inside(point))continue;
            if(receiveSeatedBall(a,player,point,velocity)){request();return true;}
        }
        return false;
    }
    function returnPlayer(id,finish,replace=false){
        if(id===recorderId)return false;
        const a=actors.get(id);
        if(!a||a.phoneDrop)return false;
        if(a.returnGoal){if(!replace)return false;a.finishReturn=finish;return true;}
        releaseBall(a);
        a.returnGoal=a.seat.room?a.seat.room.entry.clone():a.seat.point.clone().addScaledVector(a.seat.inward,1.45);
        a.finishReturn=finish;a.patrol=[];a.receiveWait=0;a.ballGoal=a.ballInterest=null;a.resumePhase=null;a.groundPoint=null;a.phase=a.sit>.02?'stand':'walk';
        a.rest=a.phone=a.talk=a.kick=a.scroll=a.show=a.headDown=a.gestureWeight=0;a.waypoint=null;a.routeTime=0;a.velocity.setScalar(0);
        return true;
    }
    const gestures=['thumb','horns','victory'];
    const photoGesture=()=>gestures[Math.floor(Math.random()*gestures.length)];
    const canPose=b=>b&&!b.phoneDrop&&!b.ball&&!b.returnGoal&&['seated','wall','wait-seat','walk'].includes(b.phase)&&b.phone<.12&&!['photo','video','selfie','phone-call'].includes(b.kind);
    function poseSubject(b,from){
        if(!canPose(b))return;
        setAction(b,'watch',2.5);
        b.rest=b.headDown=b.talk=b.gestureWeight=0;
        b.photoExpression='smile';b.photoExpressionTime=2.1;
        b.photoGesture=photoGesture();b.poseFrom=from.clone();b.poseTime=2.1;
    }
    function sleepSpectator(a,dt,watch,players){
        const {model,seat}=a;
        if(!trainingSleep()||!model.canSleep()||model.moving||!['seated','wall'].includes(a.phase)||!['watch','rest'].includes(a.kind)||a.delay<=dt||a.target||a.recording||a.phoneDrop||a.ball||a.returnGoal||a.receiveWait||a.ballInterest||a.ballGoal||a.attentionPoint||a.poseTime>0||a.photoExpressionTime>0||a.photoSubject||a.shutter||a.flash||a.phone>=.12)return false;
        const relocates=a.phase==='wall'&&!a.config?.temporary;
        if(relocates&&a.relocate<=dt)return false;
        if(!quietTrainingArea(model.feet,players)||watch&&model.feet.distanceToSquared(watch)<=16)return false;
        for(const other of actors.values()){
            if(other!==a&&(other.target===a||other.photoSubject?.spectator===a||other.photoSubject?.neighbor===a||other.kickTo===a))return false;
        }
        // Exact elapsed-time updates for the passive state, without route,
        // ball search, target allocation or gesture selection. The next
        // scheduled action, photo gesture or interaction uses the full path.
        a.ballCooldown=Math.max(0,(a.ballCooldown??0)-dt);
        if(relocates)a.relocate-=dt;
        a.delay-=dt;a.clock+=dt;
        model.orient(seat.inward);
        if(watch){
            const dx=watch.x-model.feet.x,dz=watch.z-model.feet.z;
            const direction=Math.atan2(dx,dz);
            a.headYaw=smooth(a.headYaw,a.kind==='rest'?0:T.MathUtils.clamp(wrap(direction-model.heading),-1.45,1.45),dt);
            a.phoneYaw=smooth(a.phoneYaw,wrap(direction-angle(seat.inward)),dt);
            a.phonePitch=smooth(a.phonePitch,Math.atan2(1.45-model.feet.y-seat.top-.53,Math.hypot(dx,dz)),dt);
        }else a.headYaw=smooth(a.headYaw,0,dt);
        a.rest=smooth(a.rest,a.kind==='rest'&&!seat.wall?1:0,dt);
        a.phone=smooth(a.phone,0,dt);a.talk=smooth(a.talk,0,dt);
        a.scroll=smooth(a.scroll??0,0,dt);a.show=smooth(a.show??0,0,dt);
        a.headDown=smooth(a.headDown??0,0,dt);a.gestureWeight=smooth(a.gestureWeight??0,0,dt);
        a.showSide=1;
        a.attentionYaw=(a.attentionYaw??0)*Math.exp(-dt*10);
        a.attentionBody=(a.attentionBody??0)*Math.exp(-dt*5);
        model.attentionBody=a.attentionBody;model.attentionYaw=a.attentionYaw;
        model.tick(dt);
        model.render(dt,false,false,false,0,true,{standing:a.phase==='wall'?1:0,wallLean:seat.wall&&!seat.hoop&&bounds?.indoor&&a.phase==='wall'?1:0,sit:a.sit,hip:(seat.top+.10)/(model.height/1.85),rest:a.rest,headYaw:a.headYaw,phone:a.phone,phoneYaw:a.phoneYaw,phonePitch:a.phonePitch,scroll:a.scroll,showPhone:a.show,showSide:1,headDown:a.headDown,talk:a.talk,talkGesture:a.gestureWeight,talkSide:a.gestureSide??1,nudge:a.nudge});
        model.noteSleep(true);return true;
    }
    function update(dt,watch,players=[],eligible=()=>true,nameFor=id=>'Игрок '+id){
        if(!actors.size)return false;
        for(const a of actors.values()){
            a.energy=recoverEnergy(a.energy,dt,a.energy<50);
            if(sleepSpectator(a,dt,watch,players))continue;
            const {model,seat}=a;
            const localWatch=seat.room?(watch&&seat.room.inside(watch)?watch:seat.room.center):watch;
            a.receiveWait=Math.max(0,(a.receiveWait??0)-dt);
            if(!a.recording&&!a.phoneDrop)inspectLooseBall(a,dt,players,p=>eligible(p)&&(!seat.room||seat.room.inside(p.ball)));
            if(a.phoneDrop){updatePhoneDrop(a,dt);}
            else if(a.recording){updateRecorder(a,dt,players,localWatch);}
            else if(a.receiveWait&&!a.returnGoal&&walkingRest(a)){
                model.walk(V(),0,dt);
                model.orient(a.receivePoint.clone().sub(model.feet).setY(0).normalize());
                a.phone=a.scroll=a.show=a.flash=0;a.shutter=false;
            }else if(a.phase==='ball-play'){
                model.walk(V(),0,dt);
                if(!a.ball)resumeWalk(a);
            }else if(a.phase==='walk'&&a.poseTime>0&&!a.ball&&!a.returnGoal){
                model.walk(V(),0,dt);
                if(a.poseFrom)model.orient(a.poseFrom.clone().sub(model.feet).setY(0).normalize());
            }else if(a.phase==='walk'){
                walk(a,dt,players);if(!actors.has(a.id))continue;
            }else if(a.phase==='kick-follow'){
                a.kick=Math.max(0,a.kick-dt/.26);
                if(!a.kick){if(a.resumePhase)resumeWalk(a);else a.phase=seat.wall?'wall':'sit';}
            }else if(a.phase==='stand'){
                a.sit=Math.max(0,a.sit-dt/.55);
                model.feet.copy(seat.point).addScaledVector(seat.inward,.64*(1-a.sit));
                if(!a.sit)a.phase='walk';
            }else{
                model.walk(V(),0,dt);
                model.orient(seat.inward);
                if(a.phase==='wait-seat'){
                    a.pauseBeforeSit-=dt;
                    if(a.pauseBeforeSit<=0)a.phase='sit';
                }
                if(a.phase==='wall'&&!a.recording&&!a.config?.temporary&&!a.ball&&!a.returnGoal&&a.kind!=='photo'&&a.kind!=='video'&&a.kind!=='selfie'&&a.kind!=='phone-call'){
                    a.relocate-=dt;
                    if(a.relocate<=0){
                        a.relocate=random(18,42);
                        const next=freeWall(a,Math.random()<.32);
                        if(next)startPatrol(a,next);
                    }
                }
                if(a.phase==='sit'){
                    a.sit=Math.min(1,a.sit+dt/.6);
                    model.feet.copy(seat.point).addScaledVector(seat.inward,.64*(1-a.sit));
                    if(a.sit>=1){a.phase='seated';a.clock=0;}
                }else{
                    if(a.kind==='phone-call'){
                        if(a.attentionPoint)a.callPaused=true;
                        else{
                            if(a.callPaused){a.callPaused=false;if(Math.random()<.35)setAction(a,'watch',random(3,8));}
                            if(a.kind==='phone-call'){a.delay-=dt;a.clock+=dt;}
                        }
                    }else{a.delay-=dt;a.clock+=dt;}
                    if(a.phase!=='walk'&&a.delay<=0&&!a.ball&&!(a.poseTime>0))choose(a);
                    const shutter=!a.recording&&(a.kind==='photo'||a.kind==='selfie')&&a.clock>=1.35&&a.clock-dt<1.35;
                    if(shutter)a.flash=.105;
                    a.shutter=shutter;
                    a.flash=Math.max(0,a.flash-dt);
                    const look=a.target&&actors.has(a.target.id)?a.target.model.feet:localWatch;
                    const yaw=a.recording?.selfie?-.18:look?T.MathUtils.clamp(wrap(angle(look.clone().sub(model.feet))-model.heading),-1.45,1.45):0;
                    const filmingNow=a.kind==='photo'||a.kind==='video'||a.kind==='selfie';
                    if(filmingNow&&!a.photoSubject){
                        const subjects=players.filter(p=>p.visible&&p.hasActor!==false&&(!seat.room||seat.room.inside(p.feet))&&p.feet.distanceTo(model.feet)>1.3&&p.feet.clone().sub(model.feet).normalize().dot(seat.inward)>.15);
                        const neighbors=[...actors.values()].filter(b=>b!==a&&b.seat.room===seat.room&&canPose(b)&&b.model.feet.distanceTo(model.feet)>1.05&&b.model.feet.distanceTo(model.feet)<10);
                        if(a.kind==='selfie'){
                            const neighbor=neighbors.filter(b=>b.model.feet.distanceTo(model.feet)<2.1&&!b.returnGoal)[0];
                            a.photoSubject={selfie:true,neighbor:neighbor&&Math.random()<.45?neighbor:null};
                            if(a.photoSubject.neighbor)poseSubject(a.photoSubject.neighbor,model.feet);
                        }
                        else if(neighbors.length&&Math.random()<.47){const b=neighbors[Math.floor(Math.random()*neighbors.length)];a.photoSubject={spectator:b};poseSubject(b,model.feet);}
                        else if(seat.hoop)a.photoSubject={point:seat.hoop.clone(),hoop:true};
                        else if(subjects.length&&Math.random()<.55){const p=subjects[Math.floor(Math.random()*subjects.length)];a.photoSubject={actor:p};p.poseForPhoto?.(photoGesture(),model.feet);}
                        else {
                            const points=(seat.room?[]:hoops).filter(h=>h.clone().sub(model.feet).setY(0).normalize().dot(seat.inward)>.15);
                            const hoop=points.length&&Math.random()<.7; a.photoSubject={point:hoop?points[Math.floor(Math.random()*points.length)].clone():seat.room?seat.room.center.clone().setY(1.15):V(0,1.15,0),hoop:!!hoop};
                        }
                    }
                    const subject=a.photoSubject?.actor;
                    const other=a.photoSubject?.spectator;
                    const friend=a.photoSubject?.neighbor;
                    const face=model.feet.clone().setY((model.height??1.85)*(.90-.26*a.sit));
                    let target=filmingNow?(subject?.visible?subject.feet.clone().setY((subject.height??1.85)*.78+(subject.lift??0)):other&&actors.has(other.id)?other.model.feet.clone().setY(other.sit>.5?1.15:other.model.height*.84):a.photoSubject?.point?.clone()??V(0,1.15,0)):localWatch?.clone().setY(1.45);
                    if(a.kind==='selfie'){
                        target=face;
                        if(friend&&actors.has(friend.id))target.lerp(friend.model.feet.clone().setY(friend.sit>.5?1.17:friend.model.height*.92),.30);
                    }
                    if(a.recording&&!a.recording.selfie&&!a.seat.room){
                        const focus=players.find(p=>p.visible&&p.carrying&&!p.spareBall)
                            ??players.find(p=>p.visible&&p.airborne&&!p.spareBall)
                            ??players.find(p=>p.visible&&p.carrying)
                            ??players.find(p=>p.visible&&p.airborne)
                            ??players.find(p=>p.visible&&p.hasActor);
                        const next=focus?(focus.airborne?focus.ball.clone():focus.feet.clone().setY(focus.height*.78+(focus.lift??0))):watch?.clone().setY(1.3)??V(0,1.3,0);
                        if(!a.recording.target)a.recording.target=next.clone();
                        else a.recording.target.lerp(next,1-Math.exp(-dt*5));
                        target=a.recording.target.clone();
                    }
                    a.photoTarget=target?.clone();
                    if(target){
                        const delta=target.sub(model.feet);
                        a.phoneYaw=smooth(a.phoneYaw,wrap(angle(delta)-angle(seat.inward)),dt);
                        a.phonePitch=smooth(a.phonePitch,Math.atan2(delta.y-seat.top-.53,Math.hypot(delta.x,delta.z)),dt);
                    }
                    const scrolling=a.kind==='scroll',showing=a.kind==='show',calling=a.kind==='phone-call';
                    a.scroll=smooth(a.scroll??0,scrolling?1:0,dt);
                    a.show=smooth(a.show??0,showing?1:0,dt);
                    a.showSide=a.target?Math.sign(a.target.model.feet.clone().sub(model.feet).dot(V(seat.inward.z,0,-seat.inward.x)))||1:1;
                    a.headDown=smooth(a.headDown??0,scrolling?.58:showing||a.kind==='look-phone'?.32:0,dt);
                    a.headYaw=smooth(a.headYaw,a.kind==='rest'||scrolling||calling?0:yaw,dt);
                    a.rest=smooth(a.rest,a.kind==='rest'&&!seat.wall?1:0,dt);
                    a.phone=smooth(a.phone,filmingNow||scrolling||showing||calling?1:0,dt);
                    a.talk=smooth(a.talk,a.kind==='talk'||a.kind==='reply'&&a.clock>1||calling&&!a.attentionPoint&&a.clock%3.1<1.8?1:0,dt);
                    const conversing=a.kind==='talk'||a.kind==='reply';
                    if(conversing&&a.target&&actors.has(a.target.id)){
                        // Local +X is the positive-side limb, irrespective of bench orientation.
                        const right=V(seat.inward.z,0,-seat.inward.x);
                        a.gestureSide=Math.sign(a.target.model.feet.clone().sub(model.feet).dot(right))||1;
                    }
                    const t=a.clock-a.gestureAt-(a.kind==='reply'?.7:0);
                    a.gestureWeight=smooth(a.gestureWeight??0,conversing&&a.gesture&&a.target&&t>=0&&t<a.gestureDuration?1:0,dt);

                }
            }
            const phoneAllowed=(!!a.recording||['wall','seated','wait-seat'].includes(a.phase))&&!a.ball&&!a.returnGoal;
            if(!phoneAllowed||a.phoneDrop){
                a.phone=a.scroll=a.show=a.flash=0;a.shutter=false;a.photoTarget=null;
            }
            const calling=phoneAllowed&&!a.phoneDrop&&!a.recording&&a.kind==='phone-call';
            a.callPose=smooth(a.callPose??0,calling?1:0,dt);
            a.callAside=smooth(a.callAside??0,calling&&a.attentionPoint?1:0,dt);
            if(a.photoExpressionTime>0)a.photoExpressionTime=Math.max(0,a.photoExpressionTime-dt);
            a.poseTime=Math.max(0,(a.poseTime??0)-dt);
            const posing=a.poseTime>0&&!a.ball&&!a.returnGoal&&a.phone<.12;
            const poseYaw=posing&&a.poseFrom?T.MathUtils.clamp(wrap(angle(a.poseFrom.clone().sub(model.feet))-model.heading),-1.35,1.35):a.headYaw;
            let prop=null,pickupBend=0,kickPoint=null;
            if(a.ball?.benchHolding===false){a.ball=null;a.ballKind=null;a.kick=0;if(a.resumePhase)resumeWalk(a);}
            if(a.ball){
                a.ballClock+=dt;
                const t=a.ballClock,kind=a.ballKind;
                a.rest=a.phone=a.talk=a.scroll=a.show=a.headDown=a.gestureWeight=0;a.flash=0;
                if(kind==='kick'){
                    if(a.groundPoint){
                        kickPoint=a.groundPoint.clone().sub(model.feet).applyAxisAngle(V(0,1,0),-model.heading);
                        a.kick=T.MathUtils.clamp((t-.22)/.31,0,1);
                        prop=kickPoint.clone();
                    }else{
                        a.sit=Math.max(0,a.sit-dt/.6);
                        if(!seat.wall)model.feet.copy(seat.point).addScaledVector(seat.inward,.64*(1-a.sit));
                        a.kick=T.MathUtils.clamp((t-.75)/.22,0,1);
                        prop=V(-.15,.12,.43);
                    }
                }else if(kind==='ground-pickup'){
                    const ground=a.groundPoint.clone().sub(model.feet).applyAxisAngle(V(0,1,0),-model.heading);
                    pickupBend=Math.sin(Math.PI*T.MathUtils.clamp(t/1.18,0,1))**2;
                    const raise=T.MathUtils.smoothstep(t,.52,1.18);
                    prop=ground.clone().lerp(V(-.27,1.52,.36),raise);
                    if(t>=1.18){a.ballKind='spin';a.ballClock=0;}
                }else if(kind==='place'){
                    if(!a.ballPlace){
                        const occupied=new Set([...actors.values()].map(b=>b.seat));if(humanSeat)occupied.add(humanSeat);
                        const side=V(-seat.inward.z,0,seat.inward.x);
                        const adjacent=seat.seatMesh&&seats.filter(s=>s.seatMesh===seat.seatMesh&&!occupied.has(s)&&s.point.distanceTo(seat.point)<.9)
                            .sort((x,y)=>x.point.clone().sub(seat.point).dot(side)-y.point.clone().sub(seat.point).dot(side))[0];
                        const floor=seat.point.clone().addScaledVector(seat.inward,seat.wall?.52:.83).addScaledVector(side,-.34).setY(.13);
                        const onSeat=adjacent&&Math.random()<.75;
                        const target=onSeat?seat.point.clone().lerp(adjacent.point,.72).setY(seat.top+.13):floor;
                        a.ballPlace={target,floor:!onSeat};
                    }
                    const progress=T.MathUtils.smoothstep(t,.12,1.3);
                    pickupBend=a.ballPlace.floor?progress*.85:0;
                    if(a.ballPlace.floor&&!seat.wall)a.rest=progress*.85;
                    prop=seatedHandProp(a,t);
                }else if(kind==='spin'){
                    prop=seatedHandProp(a,t);
                }else{
                    const phase=(t/.55)%1;
                    prop=V(-.31,.12+.66*4*phase*(1-phase),.49);
                }
                const world=prop.clone().applyAxisAngle(V(0,1,0),model.heading).add(model.feet);
                a.ball.positionBench(world,kind==='spin'?t*2:t*.4,kind==='spin');
                if(kind==='kick'&&t>=(a.groundPoint?.55:.97)){releaseBall(a,true);a.phase='kick-follow';a.kick=1;prop=null;}
                else if(kind==='place'&&t>=1.3){releaseBall(a);a.delay=2;prop=null;}
                else if(t>5){releaseBall(a);a.delay=2;if(a.resumePhase)resumeWalk(a);}
            }
            const filmingGaze=phoneAllowed&&['photo','video','selfie'].includes(a.kind)&&!a.phoneDrop;
            if(a.attentionPoint&&!a.ball&&!a.recording&&!a.returnGoal&&!filmingGaze){
                a.attentionTime=(a.attentionTime??0)+dt;
                const dir=a.attentionPoint.clone().sub(model.feet).setY(0);
                if(a.attentionTime>=.75&&a.sit<.1)model.face(dir.clone().normalize(),dt);
                const yaw=T.MathUtils.clamp(wrap(angle(dir)-model.heading),-1.35,1.35);
                a.attentionYaw=(a.attentionYaw??0)+(yaw-(a.attentionYaw??0))*(1-Math.exp(-dt*12));
            }else a.attentionYaw=(a.attentionYaw??0)*Math.exp(-dt*10);
            const torso=!filmingGaze&&a.attentionPoint&&a.sit>.1&&a.attentionTime>=.75?a.attentionYaw*.35:0;
            a.attentionBody=(a.attentionBody??0)+(torso-(a.attentionBody??0))*(1-Math.exp(-dt*5));
            model.attentionBody=a.attentionBody;model.attentionYaw=a.attentionYaw;
            model.tick(dt);
            model.render(dt,false,false,false,0,true,{standing:a.recording?1-a.sit:seat.wall&&a.phase==='wall'||a.phase==='wait-seat'?1:0,wallLean:!a.recording&&seat.wall&&!seat.hoop&&bounds?.indoor&&a.phase==='wall'?1:0,sit:a.sit,hip:(seat.top+.10)/(model.height/1.85),rest:a.rest,headYaw:filmingGaze||a.attentionPoint?0:poseYaw,gazePhone:filmingGaze,gazeTarget:!filmingGaze?a.attentionPoint:null,photoGesture:posing?a.photoGesture:phoneAllowed&&a.kind==='selfie'?a.selfieGesture:null,photoGestureWeight:posing?Math.min(1,a.poseTime*4):phoneAllowed&&a.kind==='selfie'?a.phone:0,phone:a.phone,phoneCall:a.callPose??0,phoneAside:a.callAside??0,phoneYaw:a.phoneYaw,phonePitch:a.phonePitch,scroll:a.scroll??0,showPhone:a.show??0,showSide:a.showSide??1,headDown:a.headDown??0,talk:a.talk,talkGesture:a.gestureWeight??0,talkSide:a.gestureSide??1,flash:a.flash/.105,nudge:a.nudge,photoTarget:phoneAllowed&&['photo','video','selfie'].includes(a.kind)?a.photoTarget:null,selfie:phoneAllowed&&a.kind==='selfie',expression:phoneAllowed&&a.kind==='selfie'?a.expression:a.photoExpressionTime>0?a.photoExpression:null,ballProp:prop,ballKind:a.ballKind,pickupBend,kickPoint:kickPoint??(a.groundPoint&&a.phase==='kick-follow'?a.groundPoint.clone().sub(model.feet).applyAxisAngle(V(0,1,0),-model.heading):null),kick:a.kick??0,...droppedPose(a)});
            if(a.ball&&a.ballKind==='spin'){const tip=model.spinTip();if(tip)a.ball.positionBench(tip.add(V(0,.12,0)),a.ballClock*2,true);}
            if(a.shutter){
                a.shutter=false;
                const pose=model.phonePose(a.kind==='selfie');
                if(pose&&!photoJob){
                    const subject=a.photoSubject??{},other=subject.spectator,player=subject.actor,friend=subject.neighbor;
                    const kind=a.kind==='selfie'?(friend&&actors.has(friend.id)?'group':'selfie'):other&&actors.has(other.id)?(other.phase==='walk'?'walk':other.sit>.5?'bench':'portrait'):player?.visible?'play':subject.hoop?'hoop':'court';
                    const name=kind==='group'||kind==='selfie'?nameFor(a.id):other&&actors.has(other.id)?nameFor(other.id):player?.visible?nameFor(player.id):nameFor(a.id);
                    photoJob={...pose,bot:a.id,selfie:a.kind==='selfie',caption:photoCaption(kind,name,friend?nameFor(friend.id):''),author:nameFor(a.id),kind};
                }
            }
        }
        return true;
    }
    return {rebuild,send,sendLocker,suspendLocker,get lockerRooms(){return [...lockerRooms.values()];},hasActor:id=>actors.has(id),remove,clear,update,receive,returnPlayer,nearSeat,reserveSeat,releaseSeat,netSupport,collisionBoxes,collisionActors,releaseHeldBalls(){for(const a of actors.values())releaseBall(a);},startRecording,stopRecording,recordingCamera,hitRecorder,get recorderId(){return recorderId;},
        frames(){return [...actors.values()].map(a=>({
            id:a.id,number:a.model.number,height:a.model.height/1.85,width:a.model.widthScale,style:a.model.replayStyle,uniform:['mskba_light','city_night'].includes(a.config?.teamConfig?.uniform)?a.config.teamConfig.uniform:'street_black',athlete:a.model.snapshot(),motion:[...a.model.motion(),0,0],
            extra:{phoneCall:a.callPose??0,phoneAside:a.callAside??0,standing:a.recording?1-a.sit:a.phase==='wall'||a.phase==='wait-seat'?1:0,selfie:a.kind==='selfie',expression:a.expression??'neutral',photoGesture:a.kind==='selfie'?a.selfieGesture:null,photoGestureWeight:a.kind==='selfie'?a.phone:0,talkGesture:a.gestureWeight??0,talkSide:a.gestureSide??1,photoTarget:a.kind==='phone-call'?null:a.photoTarget?.toArray()??null,...droppedPose(a)},
            pose:[a.sit,(a.seat.top+.10)/(a.model.height/1.85),!a.recording&&a.seat.wall&&!a.seat.hoop&&bounds?.indoor&&a.phase==='wall'?1:0,a.phone,a.headYaw,a.phoneYaw,a.phonePitch,a.rest,a.scroll??0,a.talk,a.headDown??0].map(n=>Math.round((n||0)*1000)/1000),
        }));},
        setLocal(){},
        setName(id,name){const a=actors.get(id);if(a){a.name=name;a.config={...a.config,name,teamConfig:a.config?.teamConfig?{...a.config.teamConfig,name}:null};}},
        pickActors(){return [...actors.values()].filter(a=>!a.ball&&!a.recording&&!a.returnGoal&&(['seated','wall','wait-seat'].includes(a.phase)||a.seat.room&&a.phase==='walk')).map(a=>({id:a.id,feet:a.model.feet,height:a.model.height*(1-.35*a.sit),heading:a.model.heading,lift:0}));},
        attention(id,point){for(const a of actors.values()){if(a.id===id&&point){if(!a.attentionPoint)a.attentionTime=0;a.attentionPoint=point.clone();}else{a.attentionPoint=null;a.attentionTime=0;}}},
        updateConfig(id,build,style,config){const a=actors.get(id);if(!a)return false;a.config={...a.config,teamConfig:config,name:config.name};a.name=config.name;a.model.configure(build,style);a.model.setNumber(config.number);request();return true;},
        get roster(){return [...actors.values()].map(a=>({id:a.id,name:a.name,energy:a.energy,config:a.config,roomKey:a.seat.room?.key??null,returning:!!a.returnGoal,seated:a.phase==='seated',resting:['seated','wall','wait-seat'].includes(a.phase),standing:a.phase==='wall'||a.phase==='wait-seat',holding:!!a.ball,recording:a.id===recorderId,phoneCall:a.kind==='phone-call'&&!a.phoneDrop}));},
        get assetsLoading(){return [...actors.values()].some(a=>a.model.loading);},
        get hasFreeSeat(){return seats.some(s=>s!==humanSeat&&![...actors.values()].some(a=>a.seat===s));},
        get hasBall(){return [...actors.values()].some(a=>!!a.ball);},
        target(id){const a=actors.get(id);return a&&['seated','wall','wait-seat'].includes(a.phase)&&!a.ball&&!a.recording?a.model.feet.clone().addScaledVector(a.seat.inward,.4).setY(1.15):null;},
        diagnosticsSample(frustum,sphere){
            let inFrustum=0;
            for(const a of actors.values()){
                sphere.center.copy(a.model.feet);sphere.center.y+=a.model.height*(1-.35*a.sit)*.5;
                sphere.radius=Math.max(.65,a.model.height*.65);
                if(frustum.intersectsSphere(sphere))inFrustum++;
            }
            return {count:actors.size,inFrustum};
        },
        get photos(){return photos;},
        takePhoto(capture,players,onSaved=()=>{}){
            if(!photoJob)return false;
            const job=photoJob;photoJob=null;
            capture?.shutter?.(job);
            if(!capture||!capture.canCapture?.())return false;
            const time=Date.now();
            const restore=[];
            try{
                if(!visibility)for(const p of players)if(p.visible){const fn=p.revealForPhoto?.();if(fn)restore.push(fn);}
                // capture submits the render/readback synchronously; do not hold
                // temporary character visibility while the GPU or JPEG is pending.
                const pending=capture(job);
                if(!pending)return false;
                Promise.resolve(pending).then(blob=>{if(album.add(job,blob,time))onSaved();}).catch(()=>{});
                return true;
            }catch{return false;}finally{restore.forEach(fn=>fn());}
        },
        get active(){return actors.size>0;},dispose(){clear();album.dispose();scene.remove(group);}};
}
