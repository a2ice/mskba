import {photoCaption} from './court-photo-captions.js';
import * as T from 'three';
import {createAthlete} from './court-athlete.js';

const V=(...xyz)=>new T.Vector3(...xyz);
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
export function createCourtBench(scene,request){
    const group=new T.Group();scene.add(group);
    const actors=new Map();
    let seats=[],wallSpots=[],perimeter=[],hoops=[],footprints=[],bounds=null,humanSeat=null;
    const photos=[];let serial=0,photoJob=null;
    function clear(){
        for(const actor of actors.values()){releaseBall(actor);actor.model.dispose();}
        actors.clear();humanSeat=null;photoJob=null;
    }
    function remove(id){
        const actor=actors.get(id);
        if(!actor)return;
        releaseBall(actor);actor.model.dispose();actors.delete(id);
    }
    function rebuild(cfg,model){
        clear();seats=[];wallSpots=[];perimeter=[];hoops=[];footprints=[];bounds=cfg;
        model.updateMatrixWorld(true);
        model.traverse(o=>{
            if(o.userData.ballRim)hoops.push(o.getWorldPosition(V()));
            if(o.name!=='bench-seat'||!o.isMesh)return;
            footprints.push(new T.Box3().setFromObject(o));
            const center=o.getWorldPosition(V()),short=o.userData.orientation==='short';
            const inward=short?V(-Math.sign(center.x)||1,0,0):V(0,0,-Math.sign(center.z)||1);
            const length=short?o.geometry.parameters.depth:o.geometry.parameters.width;
            const count=Math.floor(length/.84);
            for(let i=0;i<count;i++){
                const offset=(i-(count-1)/2)*.84;
                const point=center.clone().add(short?V(0,0,offset):V(offset,0,0)).setY(0);
                seats.push({point,inward,top:center.y+o.geometry.parameters.height/2});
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
        const others=[...actors.values()].filter(b=>b!==a);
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
    function send(player,build,style,config){
        if(!player)return false;
        remove(player.id);
        const occupied=new Set([...actors.values()].map(a=>a.seat));if(humanSeat)occupied.add(humanSeat);
        const available=seats.filter(s=>!occupied.has(s)).sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet));
        const walkers=[...actors.values()].filter(a=>a.seat.wall).length;
        const wander=available.length&&walkers<Math.max(1,Math.floor((actors.size+1)/3))&&Math.random()<.25;
        const seat=(wander?freeWall(null,false,player.feet):available[0])??available[0]??freeWall(null,false,player.feet);
        if(!seat)return false;
        const model=createAthlete(group,player.id,['#e98a32','#428eea','#48aa6d','#bc4545','#428eea','#bc4545'][player.id-1]??'#428eea',request);
        model.configure(build,style);model.setNumber(player.number??String(player.id).padStart(2,"0"));model.feet.copy(player.feet);model.orient(V(Math.sin(player.heading),0,Math.cos(player.heading)));
        const actor={id:player.id,name:config?.name??config?.teamConfig?.name,config,model,seat,speed:0,velocity:V(),routeTime:0,route:V(),phase:'walk',sit:0,rest:0,phone:0,talk:0,headYaw:0,clock:0,delay:random(1.8,5.8),kind:'watch',target:null,flash:0,phoneYaw:0,phonePitch:0,nudge:0,blocked:0,nudgeTime:0,nudgeCooldown:0,waypoint:null,avoidSide:player.id%2?1:-1};
        actor.pauseBeforeSit=Math.random()<.4?random(2,8):0;actor.relocate=random(9,24);actor.patrol=[];actors.set(player.id,actor);
        request();return true;
    }
    function collisionBoxes(){return footprints;}
    function nearSeat(player){
        if(!player||player.onBench||player.carrying||player.locked||player.jumping)return null;
        const occupied=new Set([...actors.values()].map(a=>a.seat));
        return seats.filter(s=>!occupied.has(s)&&s!==humanSeat&&s.point.distanceTo(player.feet)<1.22&&player.feet.clone().sub(s.point).dot(s.inward)>.28)
            .sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet))[0]??null;
    }
    function reserveSeat(player){
        const seat=nearSeat(player);
        if(!seat)return null;
        humanSeat=seat;request();return seat;
    }
    function reserveJump(player,dir){
        if(humanSeat)return null;
        const occupied=new Set([...actors.values()].map(a=>a.seat));
        let best=Infinity;
        for(const seat of seats){
            if(occupied.has(seat)||seat.inward.dot(dir)>-.56)continue;
            const delta=seat.point.clone().sub(player.feet);
            const along=delta.dot(dir);
            if(along<.28||along>2.45)continue;
            const miss=delta.addScaledVector(dir,-along).length();
            if(miss<.48&&miss<best){best=miss;humanSeat=seat;}
        }
        return humanSeat;
    }
    function releaseSeat(){humanSeat=null;request();}
    function setAction(a,kind,time){
        a.kind=kind;a.delay=time;a.clock=0;a.target=null;a.photoSubject=null;a.expression=null;a.selfieGesture=kind==='selfie'?photoGesture():null;
        if(kind==='selfie')a.expression=['smile','grin','surprise','serious'][Math.floor(Math.random()*4)];
        // A gesture belongs to a single conversational turn, not every frame.
        // Most exchanges use just the head and gaze.
        a.gesture=(kind==='talk'||kind==='reply')&&Math.random()<.35;
        a.gestureAt=random(.35,.8);a.gestureDuration=random(.55,1.15);

    }
    function choose(a){
        const n=Math.random();
        const neighbors=[...actors.values()].filter(b=>b!==a&&['seated','wall','wait-seat'].includes(b.phase)&&!b.ball&&!b.returnGoal&&b.seat.point.distanceTo(a.seat.point)<1.9);
        if(n<.25)setAction(a,'watch',random(3,8));
        else if(n<.43)setAction(a,'rest',random(2.5,6.5));
        else if(n<.60){
            if(!neighbors.length){setAction(a,'scroll',random(4,8));return;}
            const b=neighbors[Math.floor(Math.random()*neighbors.length)];
            setAction(a,'talk',random(1.5,3.8));a.target=b;
            if(b.kind==='watch'&&Math.random()<.66){setAction(b,'reply',random(2.5,4.2));b.target=a;}
        }else if(n<.75)setAction(a,'scroll',random(4,9));
        else if(n<.85&&neighbors.length){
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
        const inside=p=>!bounds||Math.abs(p.x)<bounds.L/2+.5&&Math.abs(p.z)<bounds.W/2+.5;
        const delta=goal.clone().sub(feet),distance=delta.length();
        if(a.patrol?.length&&!a.returnGoal&&!a.ballGoal&&(distance<.22||distance<1.6&&!safe(goal))){
            a.patrol.shift();a.routeTime=0;a.waypoint=null;return;
        }
        if(distance<.045&&safe(goal)){
            if(a.ballGoal){a.velocity.setScalar(0);model.walk(V(),0,dt);return;}
            feet.copy(goal);a.speed=0;a.velocity.setScalar(0);model.walk(V(),0,dt);
            if(a.returnGoal){
                const finish=a.finishReturn;a.finishReturn=null;
                if(finish?.(feet.clone(),model.heading)===false){a.returnGoal=null;a.phase='walk';a.routeTime=0;}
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
        const pathClear=(v,range)=>inside(feet.clone().addScaledVector(v,range))&&safe(feet.clone().addScaledVector(v,range))&&benchTravel(feet,v,range,collisionBoxes())>=range-.003;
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
        a.ball=null;a.ballKind=null;if(!kick)a.kick=0;
    }
    function receive(player,point,velocity){
        if(player.footPass&&point.y<.34&&velocity.length()<12){
            const a=[...actors.values()].filter(b=>walkingRest(b)&&!b.ball&&b.model.feet.distanceTo(point.clone().setY(0))<.64&&b.model.feet.distanceToSquared(point)>.025)
                .sort((x,y)=>x.model.feet.distanceToSquared(point)-y.model.feet.distanceToSquared(point))[0];
            if(a&&chooseGroundAction(a,player,point,true))return true;
        }
        for(const a of actors.values()){
            if(!['seated','wall','wait-seat'].includes(a.phase)||a.ball||a.returnGoal)continue;
            const local=point.clone().sub(a.model.feet);
            const front=local.dot(a.seat.inward),side=Math.abs(local.dot(V(-a.seat.inward.z,0,a.seat.inward.x)));
            if(front<.12||front>.85||side>.48||point.y<.34||point.y>1.57||velocity.dot(a.seat.inward)>1)continue;
            a.ball=player;a.ballClock=0;a.ballKind=['dribble','spin','kick'][Math.floor(Math.random()*3)];
            a.rest=a.phone=a.talk=0;a.kind='watch';a.delay=3;request();return true;
        }
        return false;
    }
    function returnPlayer(id,finish){
        const a=actors.get(id);
        if(!a||a.returnGoal)return false;
        releaseBall(a);
        a.returnGoal=a.seat.point.clone().addScaledVector(a.seat.inward,1.45);
        a.finishReturn=finish;a.patrol=[];a.receiveWait=0;a.ballGoal=a.ballInterest=null;a.resumePhase=null;a.groundPoint=null;a.phase=a.sit>.02?'stand':'walk';
        a.rest=a.phone=a.talk=a.kick=a.scroll=a.show=a.headDown=a.gestureWeight=0;a.waypoint=null;a.routeTime=0;a.velocity.setScalar(0);
        return true;
    }
    const gestures=['thumb','horns','victory'];
    const photoGesture=()=>gestures[Math.floor(Math.random()*gestures.length)];
    const canPose=b=>b&&!b.ball&&!b.returnGoal&&['seated','wall','wait-seat','walk'].includes(b.phase)&&b.phone<.12&&!['photo','video','selfie'].includes(b.kind);
    function poseSubject(b,from){
        if(!canPose(b))return;
        setAction(b,'watch',2.5);
        b.rest=b.headDown=b.talk=b.gestureWeight=0;
        b.photoExpression='smile';b.photoExpressionTime=2.1;
        b.photoGesture=photoGesture();b.poseFrom=from.clone();b.poseTime=2.1;
    }
    function update(dt,watch,players=[],eligible=()=>true,nameFor=id=>'Игрок '+id){
        if(!actors.size)return false;
        for(const a of actors.values()){
            const {model,seat}=a;
            a.receiveWait=Math.max(0,(a.receiveWait??0)-dt);
            inspectLooseBall(a,dt,players,eligible);
            if(a.receiveWait&&!a.returnGoal&&walkingRest(a)){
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
                if(a.phase==='wall'&&!a.config?.temporary&&!a.ball&&!a.returnGoal&&a.kind!=='photo'&&a.kind!=='video'&&a.kind!=='selfie'){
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
                    a.delay-=dt;a.clock+=dt;
                    if(a.phase!=='walk'&&a.delay<=0&&!a.ball&&!(a.poseTime>0))choose(a);
                    const shutter=(a.kind==='photo'||a.kind==='selfie')&&a.clock>=1.35&&a.clock-dt<1.35;
                    if(shutter)a.flash=.105;
                    a.shutter=shutter;
                    a.flash=Math.max(0,a.flash-dt);
                    const look=a.target&&actors.has(a.target.id)?a.target.model.feet:watch;
                    const yaw=look?T.MathUtils.clamp(wrap(angle(look.clone().sub(model.feet))-angle(seat.inward)),-1.45,1.45):0;
                    const filmingNow=a.kind==='photo'||a.kind==='video'||a.kind==='selfie';
                    if(filmingNow&&!a.photoSubject){
                        const subjects=players.filter(p=>p.visible&&p.hasActor!==false&&p.feet.distanceTo(model.feet)>1.3&&p.feet.clone().sub(model.feet).normalize().dot(seat.inward)>.15);
                        const neighbors=[...actors.values()].filter(b=>b!==a&&canPose(b)&&b.model.feet.distanceTo(model.feet)>1.05&&b.model.feet.distanceTo(model.feet)<10);
                        if(a.kind==='selfie'){
                            const neighbor=neighbors.filter(b=>b.model.feet.distanceTo(model.feet)<2.1&&!b.returnGoal)[0];
                            a.photoSubject={selfie:true,neighbor:neighbor&&Math.random()<.45?neighbor:null};
                            if(a.photoSubject.neighbor)poseSubject(a.photoSubject.neighbor,model.feet);
                        }
                        else if(neighbors.length&&Math.random()<.47){const b=neighbors[Math.floor(Math.random()*neighbors.length)];a.photoSubject={spectator:b};poseSubject(b,model.feet);}
                        else if(seat.hoop)a.photoSubject={point:seat.hoop.clone(),hoop:true};
                        else if(subjects.length&&Math.random()<.55){const p=subjects[Math.floor(Math.random()*subjects.length)];a.photoSubject={actor:p};p.poseForPhoto?.(photoGesture(),model.feet);}
                        else {
                            const points=hoops.filter(h=>h.clone().sub(model.feet).setY(0).normalize().dot(seat.inward)>.15);
                            const hoop=points.length&&Math.random()<.7; a.photoSubject={point:hoop?points[Math.floor(Math.random()*points.length)].clone():V(0,1.15,0),hoop:!!hoop};
                        }
                    }
                    const subject=a.photoSubject?.actor;
                    const other=a.photoSubject?.spectator;
                    const friend=a.photoSubject?.neighbor;
                    const face=model.feet.clone().setY((model.height??1.85)*(a.sit>.5?.62:.94));
                    let target=filmingNow?(subject?.visible?subject.feet.clone().setY((subject.height??1.85)*.78+(subject.lift??0)):other&&actors.has(other.id)?other.model.feet.clone().setY(other.sit>.5?1.15:other.model.height*.84):a.photoSubject?.point?.clone()??V(0,1.15,0)):watch?.clone().setY(1.45);
                    if(a.kind==='selfie'){
                        target=face;
                        if(friend&&actors.has(friend.id))target.lerp(friend.model.feet.clone().setY(friend.sit>.5?1.17:friend.model.height*.92),.30);
                    }
                    a.photoTarget=target?.clone();
                    if(target){
                        const delta=target.sub(model.feet);
                        a.phoneYaw=smooth(a.phoneYaw,wrap(angle(delta)-angle(seat.inward)),dt);
                        a.phonePitch=smooth(a.phonePitch,Math.atan2(delta.y-seat.top-.53,Math.hypot(delta.x,delta.z)),dt);
                    }
                    const scrolling=a.kind==='scroll',showing=a.kind==='show';
                    a.scroll=smooth(a.scroll??0,scrolling?1:0,dt);
                    a.show=smooth(a.show??0,showing?1:0,dt);
                    a.showSide=a.target?Math.sign(a.target.model.feet.clone().sub(model.feet).dot(V(seat.inward.z,0,-seat.inward.x)))||1:1;
                    a.headDown=smooth(a.headDown??0,scrolling?.58:showing||a.kind==='look-phone'?.32:0,dt);
                    a.headYaw=smooth(a.headYaw,a.kind==='rest'||scrolling?0:yaw,dt);
                    a.rest=smooth(a.rest,a.kind==='rest'&&!seat.wall?1:0,dt);
                    a.phone=smooth(a.phone,filmingNow||scrolling||showing?1:0,dt);
                    a.talk=smooth(a.talk,a.kind==='talk'||a.kind==='reply'&&a.clock>1?1:0,dt);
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
            const phoneAllowed=['wall','seated','wait-seat'].includes(a.phase)&&!a.ball&&!a.returnGoal;
            if(!phoneAllowed){
                a.phone=a.scroll=a.show=a.flash=0;a.shutter=false;a.photoTarget=null;
            }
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
                        a.kick=T.MathUtils.clamp((t-.75)/.22,0,1);
                        prop=V(-.15,.12,.43);
                    }
                }else if(kind==='ground-pickup'){
                    const ground=a.groundPoint.clone().sub(model.feet).applyAxisAngle(V(0,1,0),-model.heading);
                    pickupBend=Math.sin(Math.PI*T.MathUtils.clamp(t/1.18,0,1))**2;
                    const raise=T.MathUtils.smoothstep(t,.52,1.18);
                    prop=ground.clone().lerp(V(-.27,1.52,.36),raise);
                    if(t>=1.18){a.ballKind='spin';a.ballClock=0;}
                }else if(kind==='spin'){
                    prop=V(-.27,seat.wall?1.52:1.25,.36);
                }else{
                    const phase=(t/.55)%1;
                    prop=V(-.31,.12+.66*4*phase*(1-phase),.49);
                }
                const world=prop.clone().applyAxisAngle(V(0,1,0),model.heading).add(model.feet);
                a.ball.positionBench(world,kind==='spin'?t*2:t*.4,kind==='spin');
                if(kind==='kick'&&t>=(a.groundPoint?.55:.97)){releaseBall(a,true);a.phase='kick-follow';a.kick=1;prop=null;}
                else if(t>5){releaseBall(a);a.delay=2;if(a.resumePhase)resumeWalk(a);}
            }
            model.tick(dt);
            model.render(dt,false,false,false,0,true,{standing:seat.wall&&a.phase==='wall'||a.phase==='wait-seat'?1:0,wallLean:seat.wall&&!seat.hoop&&bounds?.indoor&&a.phase==='wall'?1:0,sit:a.sit,hip:(seat.top+.10)/(model.height/1.85),rest:a.rest,headYaw:poseYaw,photoGesture:posing?a.photoGesture:phoneAllowed&&a.kind==='selfie'?a.selfieGesture:null,photoGestureWeight:posing?Math.min(1,a.poseTime*4):phoneAllowed&&a.kind==='selfie'?a.phone:0,phone:a.phone,phoneYaw:a.phoneYaw,phonePitch:a.phonePitch,scroll:a.scroll??0,showPhone:a.show??0,showSide:a.showSide??1,headDown:a.headDown??0,talk:a.talk,talkGesture:a.gestureWeight??0,talkSide:a.gestureSide??1,flash:a.flash/.105,nudge:a.nudge,photoTarget:phoneAllowed&&['photo','video','selfie'].includes(a.kind)?a.photoTarget:null,selfie:phoneAllowed&&a.kind==='selfie',expression:phoneAllowed&&a.kind==='selfie'?a.expression:a.photoExpressionTime>0?a.photoExpression:null,ballProp:prop,ballKind:a.ballKind,pickupBend,kickPoint:kickPoint??(a.groundPoint&&a.phase==='kick-follow'?a.groundPoint.clone().sub(model.feet).applyAxisAngle(V(0,1,0),-model.heading):null),kick:a.kick??0});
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
    return {rebuild,send,remove,clear,update,receive,returnPlayer,nearSeat,reserveSeat,reserveJump,releaseSeat,collisionBoxes,
        frames(){return [...actors.values()].map(a=>({
            id:a.id,number:a.model.number,athlete:a.model.snapshot(),motion:[...a.model.motion(),0,0],
            pose:[a.sit,(a.seat.top+.10)/(a.model.height/1.85),a.seat.wall&&!a.seat.hoop&&bounds?.indoor&&a.phase==='wall'?1:0,a.phone,a.headYaw,a.phoneYaw,a.phonePitch,a.rest,a.scroll??0,a.talk,a.headDown??0].map(n=>Math.round((n||0)*1000)/1000),
        }));},
        setLocal(){},
        setName(id,name){const a=actors.get(id);if(a){a.name=name;a.config={...a.config,name,teamConfig:a.config?.teamConfig?{...a.config.teamConfig,name}:null};}},
        get roster(){return [...actors.values()].map(a=>({id:a.id,name:a.name,config:a.config,returning:!!a.returnGoal,seated:a.phase==='seated',resting:['seated','wall','wait-seat'].includes(a.phase),standing:a.phase==='wall'||a.phase==='wait-seat',holding:!!a.ball}));},
        get hasBall(){return [...actors.values()].some(a=>!!a.ball);},
        target(id){const a=actors.get(id);return a&&['seated','wall','wait-seat'].includes(a.phase)&&!a.ball?a.model.feet.clone().addScaledVector(a.seat.inward,.4).setY(1.15):null;},
        get photos(){return photos;},
        takePhoto(capture,players){
            if(!photoJob)return false;
            const job=photoJob;photoJob=null;
            if(!capture)return false;
            const restore=players.filter(p=>p.visible).map(p=>p.revealForPhoto?.()).filter(Boolean);
            try{
                const src=capture(job);
                if(!src)return false;
                photos.unshift({id:++serial,bot:job.bot,author:job.author,caption:job.caption,kind:job.kind,src,time:Date.now()});
                if(photos.length>10)photos.pop();
                return true;
            }catch{return false;}finally{restore.forEach(fn=>fn());}
        },
        get active(){return actors.size>0;},dispose(){clear();scene.remove(group);}};
}
